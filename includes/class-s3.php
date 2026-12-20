<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する

class PZS3B_S3_Error extends RuntimeException
{
    public int $status;
    public string $s3code;

    public function __construct(int $status, string $s3code, string $message)
    {
        $this->status = $status;
        $this->s3code = $s3code;
        parent::__construct("S3 エラー（{$status} {$s3code}）: {$message}");
    }

    public function retryable(): bool
    {
        return $this->status >= 500 || in_array($this->s3code, ['RequestTimeout', 'SlowDown', 'InternalError', 'ServiceUnavailable'], true);
    }
}

class PZS3B_Net_Error extends RuntimeException
{
}

/**
 * Amazon S3 との通信（AWS 署名 v4。通信は WordPress の wp_remote_request）。使うのは次の操作だけ:
 * 置く（1 回 / 分割アップロード）、取る（全体 / 範囲）、一覧、存在確認、消す、期限付きダウンロード URL。
 * 消す操作は古い世代の片付けにだけ使う。バケットのバージョニングを有効にし、
 * IAM には s3:DeleteObjectVersion を付けないので、消しても中身は前の版として残る。
 */
final class PZS3B_S3
{
    private string $bucket;
    private string $region;
    private string $ak;
    private string $sk;
    private string $host;

    public function __construct(string $bucket, string $region, string $access_key, string $secret_key, ?string $host = null)
    {
        if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket)) {
            throw new InvalidArgumentException("バケット名が正しくありません: $bucket");
        }
        if (!preg_match('/^[a-z0-9-]+$/', $region)) {
            throw new InvalidArgumentException("リージョンが正しくありません: $region");
        }
        $this->bucket = $bucket;
        $this->region = $region;
        $this->ak = $access_key;
        $this->sk = $secret_key;
        $this->host = $host ?? self::endpoint($bucket, $region);
    }

    /** バケットの置き場所（仮想ホスト形式の S3 のエンドポイント）。 */
    private static function endpoint(string $bucket, string $region): string
    {
        return $bucket . '.s3.' . $region . '.amazonaws.com'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- 利用者自身の S3 バケットの API（バックアップを置く先）。画像やスクリプトを外に置くものではない
    }

    public function bucket(): string
    {
        return $this->bucket;
    }

    private function amz_date(): string
    {
        return gmdate('Ymd\THis\Z');
    }

    // ---------------------------------------------------------------------
    // 置く・取る

    public function put_string(string $key, string $body, string $type = 'application/octet-stream'): void
    {
        $this->retry(function () use ($key, $body, $type) {
            return $this->request('PUT', $key, [], ['content-type' => $type], ['body' => $body]);
        });
    }

    public function get_string(string $key): string
    {
        $r = $this->retry(function () use ($key) {
            return $this->request('GET', $key);
        });
        return $r['body'];
    }

    /** ファイルに取り寄せる。 */
    public function get_file(string $key, string $dest): void
    {
        $this->retry(function () use ($key, $dest) {
            return $this->request('GET', $key, [], [], ['out_file' => $dest]);
        });
    }

    /** オブジェクトの一部（$offset から $length バイト）を取り寄せる（小分けに取り寄せるため）。 */
    public function get_range(string $key, int $offset, int $length): string
    {
        $range = 'bytes=' . $offset . '-' . ($offset + $length - 1);
        $r = $this->retry(function () use ($key, $range) {
            return $this->request('GET', $key, [], ['range' => $range]);
        });
        return $r['body'];
    }

    /**
     * 消す。バージョニングが有効なバケットでは「削除マーカー」が付くだけで、
     * 中身は前の版として残る（ライフサイクル設定で後から片付く）。
     */
    public function delete_object(string $key): void
    {
        $this->retry(function () use ($key) {
            return $this->request('DELETE', $key);
        });
    }

    /** @return array{size:int,etag:string,modified:int}|null */
    public function head(string $key): ?array
    {
        try {
            $r = $this->retry(function () use ($key) {
                return $this->request('HEAD', $key);
            });
        } catch (PZS3B_S3_Error $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }
        return [
            'size' => (int) ($r['headers']['content-length'] ?? 0),
            'etag' => (string) ($r['headers']['etag'] ?? ''),
            'modified' => (int) strtotime((string) ($r['headers']['last-modified'] ?? '')),
        ];
    }

    /** @return array<int, array{key:string,size:int,modified:int}> */
    public function list_objects(string $prefix, int $limit = 0): array
    {
        $items = [];
        $token = null;
        do {
            $q = ['list-type' => '2', 'prefix' => $prefix, 'max-keys' => (string) ($limit > 0 ? min($limit, 1000) : 1000)];
            if ($token !== null) {
                $q['continuation-token'] = $token;
            }
            $r = $this->retry(function () use ($q) {
                return $this->request('GET', '', $q);
            });
            $x = self::xml($r['body']);
            foreach ($x->Contents as $c) {
                $items[] = [
                    'key' => (string) $c->Key,
                    'size' => (int) $c->Size,
                    'modified' => (int) strtotime((string) $c->LastModified),
                ];
            }
            $token = ((string) $x->IsTruncated === 'true') ? (string) $x->NextContinuationToken : null;
            if ($limit > 0 && count($items) >= $limit) {
                break;
            }
        } while ($token !== null && $token !== '');
        return $items;
    }

    /** 期限付きのダウンロード URL（既定 15 分）。 */
    public function presign_get(string $key, int $expires = 900, ?string $filename = null): string
    {
        $amzdate = $this->amz_date();
        $date = substr($amzdate, 0, 8);
        $scope = "$date/{$this->region}/s3/aws4_request";
        $q = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => "{$this->ak}/$scope",
            'X-Amz-Date' => $amzdate,
            'X-Amz-Expires' => (string) $expires,
            'X-Amz-SignedHeaders' => 'host',
        ];
        if ($filename !== null) {
            $q['response-content-disposition'] = 'attachment; filename="' . str_replace('"', '', $filename) . '"';
        }
        $path = self::enc_path($key);
        $creq = implode("\n", ['GET', $path, self::canon_query($q), "host:{$this->host}\n", 'host', 'UNSIGNED-PAYLOAD']);
        $sts = "AWS4-HMAC-SHA256\n$amzdate\n$scope\n" . hash('sha256', $creq);
        $sig = hash_hmac('sha256', $sts, $this->signing_key($date));
        return 'https://' . $this->host . $path . '?' . self::canon_query($q) . '&X-Amz-Signature=' . $sig;
    }

    // ---------------------------------------------------------------------
    // 分割アップロード（小分けに進めるバックアップから、1 部分ずつ呼ぶ）

    /** 分割アップロードを始めて、その ID を返す。 */
    public function mpu_start(string $key, string $type = 'application/octet-stream'): string
    {
        $r = $this->retry(function () use ($key, $type) {
            return $this->request('POST', $key, ['uploads' => ''], ['content-type' => $type], ['body' => '']);
        });
        $id = (string) self::xml($r['body'])->UploadId;
        if ($id === '') {
            throw new RuntimeException('Could not start the multipart upload.');
        }
        return $id;
    }

    /** 1 部分を送って ETag を返す（同じ番号で送り直すと上書きになる）。 */
    public function mpu_part(string $key, string $upload_id, int $n, string $data): string
    {
        $hash = hash('sha256', $data);
        $r = $this->retry(function () use ($key, $upload_id, $n, $data, $hash) {
            return $this->request('PUT', $key, ['partNumber' => (string) $n, 'uploadId' => $upload_id], [], ['body' => $data, 'payload_hash' => $hash]);
        });
        $etag = (string) ($r['headers']['etag'] ?? '');
        if ($etag === '') {
            throw new RuntimeException(sprintf('No ETag in the response for part %d.', $n));
        }
        return $etag;
    }

    /** @param array<int,string> $parts 番号 => ETag */
    public function mpu_complete(string $key, string $upload_id, array $parts): void
    {
        ksort($parts);
        $xml = '<CompleteMultipartUpload>';
        foreach ($parts as $n => $etag) {
            $xml .= '<Part><PartNumber>' . (int) $n . '</PartNumber><ETag>' . htmlspecialchars($etag, ENT_XML1) . '</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $r = $this->retry(function () use ($key, $upload_id, $xml) {
            return $this->request('POST', $key, ['uploadId' => $upload_id], ['content-type' => 'application/xml'], ['body' => $xml]);
        });
        // 完了の要求は 200 のまま本文にエラーを返すことがある
        if (strpos($r['body'], '<Error>') !== false) {
            $x = self::xml($r['body']);
            throw new PZS3B_S3_Error(200, (string) $x->Code, (string) $x->Message);
        }
    }

    /** 分割アップロードを中止する（失敗しても、途中の部分はライフサイクル設定で消える）。 */
    public function mpu_abort(string $key, string $upload_id): void
    {
        try {
            $this->request('DELETE', $key, ['uploadId' => $upload_id]);
        } catch (Throwable $e) {
            // 中止できなくても止めない
        }
    }

    // ---------------------------------------------------------------------
    // S3 のオブジェクト以外の問い合わせ（キーの持ち主・権限の確認）

    /**
     * このキーの持ち主（IAM の ARN）。STS GetCallerIdentity は権限がなくても呼べる。
     * キーの取り違え（管理者のキーを入れてしまうなど）を防ぐために使う。
     */
    public static function caller_arn(string $region, string $ak, string $sk): ?string
    {
        $host = "sts.$region.amazonaws.com"; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- AWS STS の API（キーの持ち主の確認）。画像やスクリプトを外に置くものではない
        $body = 'Action=GetCallerIdentity&Version=2011-06-15';
        $amzdate = gmdate('Ymd\THis\Z');
        $date = substr($amzdate, 0, 8);
        $headers = [
            'content-type' => 'application/x-www-form-urlencoded; charset=utf-8',
            'host' => $host,
            'x-amz-date' => $amzdate,
        ];
        ksort($headers, SORT_STRING);
        $canon = '';
        foreach ($headers as $k => $v) {
            $canon .= "$k:$v\n";
        }
        $signed = implode(';', array_keys($headers));
        $creq = "POST\n/\n\n" . $canon . "\n" . $signed . "\n" . hash('sha256', $body);
        $scope = "$date/$region/sts/aws4_request";
        $sts = "AWS4-HMAC-SHA256\n$amzdate\n$scope\n" . hash('sha256', $creq);
        $key = hash_hmac('sha256', $date, 'AWS4' . $sk, true);
        $key = hash_hmac('sha256', $region, $key, true);
        $key = hash_hmac('sha256', 'sts', $key, true);
        $key = hash_hmac('sha256', 'aws4_request', $key, true);
        $sig = hash_hmac('sha256', $sts, $key);
        [$status, $resp] = self::raw_request('POST', "https://$host/", [
            'Content-Type' => $headers['content-type'],
            'X-Amz-Date' => $amzdate,
            'Authorization' => "AWS4-HMAC-SHA256 Credential=$ak/$scope, SignedHeaders=$signed, Signature=$sig",
        ], $body);
        if ($status !== 200 || !preg_match('#<Arn>([^<]+)</Arn>#', $resp, $m)) {
            return null;
        }
        return html_entity_decode($m[1], ENT_XML1);
    }

    /**
     * 署名済みの要求を 1 回送る（STS・IAM・バケットの一覧など、S3 のオブジェクト以外の問い合わせ用）。
     *
     * @param array<string,string> $headers
     * @return array{0:int,1:string} 状態コードと本文（通信できなければ 0 と空）
     */
    public static function raw_request(string $method, string $url, array $headers, string $body = ''): array
    {
        $r = wp_remote_request($url, ['method' => $method, 'headers' => $headers, 'body' => $body, 'timeout' => 30, 'redirection' => 0]);
        if (is_wp_error($r)) {
            return [0, ''];
        }
        return [(int) wp_remote_retrieve_response_code($r), (string) wp_remote_retrieve_body($r)];
    }

    // ---------------------------------------------------------------------

    /**
     * 署名して wp_remote_request で 1 回送る。取り寄せ（out_file）は stream でファイルに直接書く。
     *
     * @param array<string,string> $query
     * @param array<string,string> $headers
     * @param array<string,mixed>  $opt body | out_file, payload_hash
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function request(string $method, string $key, array $query = [], array $headers = [], array $opt = []): array
    {
        $path = self::enc_path($key);
        $payload_hash = $opt['payload_hash'] ?? hash('sha256', isset($opt['body']) ? (string) $opt['body'] : '');
        $signed = $this->sign($method, $path, $query, $headers, $payload_hash);
        $url = 'https://' . $this->host . $path . ($query ? '?' . self::canon_query($query) : '');
        $args = [
            'method' => $method,
            'headers' => $signed,
            'timeout' => 600,
            'redirection' => 0,
            'decompress' => false,
            'user-agent' => 'pz-s3-backup/' . PZS3B_VERSION,
        ];
        if (isset($opt['body'])) {
            $args['body'] = (string) $opt['body'];
        }
        if (isset($opt['out_file'])) {
            $args['stream'] = true;
            $args['filename'] = (string) $opt['out_file'];
        }
        $r = wp_remote_request($url, $args);
        if (is_wp_error($r)) {
            if (isset($opt['out_file'])) {
                wp_delete_file((string) $opt['out_file']);
            }
            throw new PZS3B_Net_Error('S3 との通信に失敗しました: ' . $r->get_error_message());
        }
        $status = (int) wp_remote_retrieve_response_code($r);
        $resp_headers = [];
        foreach ((array) wp_remote_retrieve_headers($r)->getAll() as $k => $v) {
            $resp_headers[strtolower((string) $k)] = is_array($v) ? (string) end($v) : (string) $v;
        }
        $body = (string) wp_remote_retrieve_body($r);
        if (isset($opt['out_file'])) {
            $body = '';
            if ($status >= 300) {
                $body = (string) @file_get_contents((string) $opt['out_file'], false, null, 0, 65536); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 失敗の応答（XML）を読む
                wp_delete_file((string) $opt['out_file']);
            }
        }
        if ($status >= 300 || $status === 0) {
            throw self::error_from($status, $body);
        }
        return ['status' => $status, 'headers' => $resp_headers, 'body' => $body];
    }

    /** S3 の失敗の応答（XML）から例外を作る。 */
    private static function error_from(int $status, string $body): PZS3B_S3_Error
    {
        $code = '';
        $msg = 'HTTP ' . $status;
        if ($body !== '' && strpos($body, '<') !== false) {
            $x = @simplexml_load_string($body);
            if ($x) {
                $code = (string) $x->Code;
                $msg = (string) $x->Message;
            }
        } elseif ($status === 404) {
            $code = 'NotFound';
            $msg = 'ありません';
        } elseif ($status === 403) {
            $code = 'AccessDenied';
            $msg = '権限がありません';
        }
        return new PZS3B_S3_Error($status, $code, $msg);
    }

    /** @return mixed */
    private function retry(callable $fn, int $tries = 4)
    {
        for ($attempt = 1;; $attempt++) {
            try {
                return $fn();
            } catch (PZS3B_S3_Error $e) {
                if ($attempt >= $tries || !$e->retryable()) {
                    throw $e;
                }
            } catch (PZS3B_Net_Error $e) {
                if ($attempt >= $tries) {
                    throw $e;
                }
            }
            sleep(min(30, 2 ** $attempt));
        }
    }

    /** @return array<string,string> 送るヘッダー（小文字のキー） */
    private function sign(string $method, string $path, array $query, array $headers, string $payload_hash): array
    {
        $amzdate = $this->amz_date();
        $date = substr($amzdate, 0, 8);
        $h = [];
        foreach ($headers as $k => $v) {
            $h[strtolower($k)] = trim(preg_replace('/\s+/', ' ', (string) $v));
        }
        $h['host'] = $this->host;
        $h['x-amz-date'] = $amzdate;
        $h['x-amz-content-sha256'] = $payload_hash;
        ksort($h, SORT_STRING);
        $canon_headers = '';
        foreach ($h as $k => $v) {
            $canon_headers .= "$k:$v\n";
        }
        $signed_headers = implode(';', array_keys($h));
        $creq = implode("\n", [$method, $path, self::canon_query($query), $canon_headers, $signed_headers, $payload_hash]);
        $scope = "$date/{$this->region}/s3/aws4_request";
        $sts = "AWS4-HMAC-SHA256\n$amzdate\n$scope\n" . hash('sha256', $creq);
        $sig = hash_hmac('sha256', $sts, $this->signing_key($date));
        $h['authorization'] = "AWS4-HMAC-SHA256 Credential={$this->ak}/$scope, SignedHeaders=$signed_headers, Signature=$sig";
        unset($h['host']);
        return $h;
    }

    private function signing_key(string $date): string
    {
        $k = hash_hmac('sha256', $date, 'AWS4' . $this->sk, true);
        $k = hash_hmac('sha256', $this->region, $k, true);
        $k = hash_hmac('sha256', 's3', $k, true);
        return hash_hmac('sha256', 'aws4_request', $k, true);
    }

    private static function enc_path(string $key): string
    {
        return '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
    }

    private static function canon_query(array $q): string
    {
        $enc = [];
        foreach ($q as $k => $v) {
            $enc[rawurlencode((string) $k)] = rawurlencode((string) $v);
        }
        ksort($enc, SORT_STRING);
        $parts = [];
        foreach ($enc as $k => $v) {
            $parts[] = $k . '=' . $v;
        }
        return implode('&', $parts);
    }

    private static function xml(string $body): SimpleXMLElement
    {
        $x = @simplexml_load_string($body);
        if (!$x) {
            throw new RuntimeException('S3 の応答を読めません');
        }
        return $x;
    }
}
