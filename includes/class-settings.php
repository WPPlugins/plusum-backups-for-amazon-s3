<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する（記録と WP-CLI にはそのまま書く）

/**
 * 管理画面からの設定（S3 の置き場所・世代の数・キー）の確かめと保存。画面の部分は class-admin.php。
 *
 * 設定もキーも、公開フォルダの外の設定ファイル（s3backup/config.php、権限 600）に書き、データベースには入れない。
 * キーは画面に出さない（保存後は末尾 4 文字だけ）。
 */
final class PZS3B_Settings
{
    /** 受け付けるキー（組織の方針） */
    public static function key_policies(): array
    {
        return [
            'any' => __('Also accept simple keys (keys of an IAM user you already have work too; a warning is shown if the permissions are strong)', 'plusum-backups-for-amazon-s3'),
            'restricted' => __('Accept only secure keys (only dedicated keys that can use just this bucket; for organizations that require dedicated IAM users)', 'plusum-backups-for-amazon-s3'),
        ];
    }

    /** キーの権限の範囲（key_scope の結果）の説明 */
    public static function scope_label(string $scope): string
    {
        $labels = [
            'root' => __('Root key of the AWS account (not usable)', 'plusum-backups-for-amazon-s3'),
            'admin' => __('Administrator level (can use the whole AWS account; a leak means the whole account is taken over)', 'plusum-backups-for-amazon-s3'),
            's3all' => __('All of S3 (can also read and delete other buckets)', 'plusum-backups-for-amazon-s3'),
            'limited' => __('Limited permissions (the checks found no access to other AWS services or to buckets it is not allowed to use)', 'plusum-backups-for-amazon-s3'),
            'unknown' => __('Could not be confirmed', 'plusum-backups-for-amazon-s3'),
        ];
        return $labels[$scope] ?? $labels['unknown'];
    }

    /**
     * 画面から来た値を確かめる。
     *
     * @return array{values:array<string,mixed>,errors:string[]}
     */
    public static function validate(array $in): array
    {
        $errors = [];
        $v = [];
        $bucket = strtolower(trim((string) ($in['bucket'] ?? '')));
        if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket)) {
            $errors[] = __('The bucket name is not valid (lowercase letters, digits, hyphens and dots; 3 to 63 characters).', 'plusum-backups-for-amazon-s3');
        }
        $v['bucket'] = $bucket;
        $region = strtolower(trim((string) ($in['region'] ?? '')));
        if (!preg_match('/^[a-z]{2}(-[a-z]+)+-\d$/', $region)) {
            $errors[] = __('The region is not valid (for example, ap-northeast-1).', 'plusum-backups-for-amazon-s3');
        }
        $v['region'] = $region;
        $prefix = trim(trim((string) ($in['prefix'] ?? 'wpbackup')), '/');
        if ($prefix === '' || !preg_match('#^[A-Za-z0-9._/-]+$#', $prefix) || strpos($prefix, '..') !== false) {
            $errors[] = __('The location (prefix) contains characters that cannot be used (only letters, digits, and . _ - /).', 'plusum-backups-for-amazon-s3');
        }
        $v['prefix'] = $prefix . '/';
        $keep = trim((string) ($in['keep'] ?? '7'));
        if (!ctype_digit($keep) || (int) $keep > 365) {
            $errors[] = __('Enter a number of backups to keep from 0 to 365 (0 keeps them all).', 'plusum-backups-for-amazon-s3');
        }
        $v['keep'] = (int) $keep;
        $notify = sanitize_email((string) ($in['notify'] ?? ''));
        if ($notify !== '' && !is_email($notify)) {
            $errors[] = __('The notification email address is not valid.', 'plusum-backups-for-amazon-s3');
        }
        $v['notify'] = $notify;
        $policy = (string) ($in['key_policy'] ?? 'any');
        if (!isset(self::key_policies()[$policy])) {
            $errors[] = __('The choice of keys to accept is not valid.', 'plusum-backups-for-amazon-s3');
        }
        $v['key_policy'] = $policy;
        return ['values' => $v, 'errors' => $errors];
    }

    /**
     * キーの権限の範囲を見分ける（読むだけの問い合わせを 3 つ送る）。
     *   root    … ルートのキー（ARN が :root で終わる）
     *   admin   … IAM の一覧が読める（管理者級）
     *   s3all   … アカウントの全部のバケットを一覧できる（AmazonS3FullAccess など）
     *   limited … どちらもできない（専用のキー）
     *   unknown … 持ち主を確かめられない（キーが違う、通信できないなど）
     *
     * @return array{scope:string,arn:?string}
     */
    public static function key_scope(string $region, string $ak, string $sk): array
    {
        $arn = PZS3B_S3::caller_arn($region, $ak, $sk);
        if ($arn === null) {
            return ['scope' => 'unknown', 'arn' => null];
        }
        if (substr($arn, -5) === ':root') {
            return ['scope' => 'root', 'arn' => $arn];
        }
        if (self::can_list_iam_users($ak, $sk)) {
            return ['scope' => 'admin', 'arn' => $arn];
        }
        if (self::can_list_all_buckets($region, $ak, $sk)) {
            return ['scope' => 's3all', 'arn' => $arn];
        }
        return ['scope' => 'limited', 'arn' => $arn];
    }

    /**
     * キーを確かめてから、このサイトの設定ファイルに保存する。
     * 確かめること: 形、S3 の一覧・書き込み・読み込み、キーの持ち主（ルートのキーは断る）、
     * 全部のバケットを一覧できる強い権限ではないか（強ければ注意を出す）。
     *
     * @return array{ok:bool,errors:string[],warnings:string[],arn:?string,scope:?string}
     */
    public static function save_keys(PZS3B_Config $cfg, string $ak, string $sk): array
    {
        $r = ['ok' => false, 'errors' => [], 'warnings' => [], 'arn' => null, 'scope' => null];
        $ak = trim($ak);
        $sk = trim($sk);
        if (!preg_match('/^(AKIA|ASIA)[A-Z0-9]{16}$/', $ak)) {
            $r['errors'][] = __('The access key ID has the wrong format (20 characters starting with AKIA).', 'plusum-backups-for-amazon-s3');
        }
        if (strlen($sk) !== 40) {
            $r['errors'][] = __('The secret access key is not 40 characters long.', 'plusum-backups-for-amazon-s3');
        }
        if (empty($cfg->c['bucket']) || empty($cfg->c['region'])) {
            $r['errors'][] = __('Save the bucket name and region first.', 'plusum-backups-for-amazon-s3');
        }
        if ($r['errors']) {
            return $r;
        }
        $ks = self::key_scope((string) $cfg->c['region'], $ak, $sk);
        $r['arn'] = $ks['arn'];
        $r['scope'] = $ks['scope'];
        if ($ks['scope'] === 'root') {
            $r['errors'][] = __('This is the root key of the AWS account. A root key cannot be limited, and if it leaks the whole account is taken over, so it cannot be used. Enter the key of an IAM user ("AWS setup" below).', 'plusum-backups-for-amazon-s3');
            return $r;
        }
        $strong = in_array($ks['scope'], ['admin', 's3all'], true);
        if ($strong && ($cfg->c['key_policy'] ?? 'any') === 'restricted') {
            /* translators: %s: permission scope of the key */
            $r['errors'][] = sprintf(__('Only secure keys are accepted. This key\'s permission scope is "%s", so it is refused. Enter the key of a dedicated IAM user that can use only this bucket (the secure version in "AWS setup" below).', 'plusum-backups-for-amazon-s3'), self::scope_label($ks['scope']));
            return $r;
        }
        try {
            $s3 = new PZS3B_S3((string) $cfg->c['bucket'], (string) $cfg->c['region'], $ak, $sk);
            $s3->list_objects((string) $cfg->c['prefix'], 1);
            $key = $cfg->c['prefix'] . '.connection-test';
            $body = 'pz-s3-backup ' . gmdate('c') . ' ' . bin2hex(random_bytes(4));
            $s3->put_string($key, $body, 'text/plain');
            if ($s3->get_string($key) !== $body) {
                $r['errors'][] = __('What was written could not be read back.', 'plusum-backups-for-amazon-s3');
                return $r;
            }
        } catch (PZS3B_S3_Error $e) {
            $r['errors'][] = self::s3_message($e);
            return $r;
        } catch (Throwable $e) {
            /* translators: %s: error message */
            $r['errors'][] = sprintf(__('Cannot connect to S3: %s', 'plusum-backups-for-amazon-s3'), $e->getMessage());
            return $r;
        }
        if ($ks['scope'] === 'admin') {
            $r['warnings'][] = __('This key is administrator level (it can use the whole AWS account). It works as a simple key, but if the site is taken over and the key is read, the whole account is taken over (for example, someone could start other servers and run up costs). We recommend switching at least to a user with S3-only permissions (AmazonS3FullAccess), and preferably to a dedicated key for just this bucket ("AWS setup" below).', 'plusum-backups-for-amazon-s3');
        } elseif ($ks['scope'] === 's3all') {
            $r['warnings'][] = __('This key can use all of S3 (simple). If the site is taken over and the key is read, other buckets can also be read or deleted. If your organization requires it, switch to a dedicated key that can use only this bucket (the secure version in "AWS setup" below).', 'plusum-backups-for-amazon-s3');
        }
        $cfg->save(['access_key' => $ak, 'secret_key' => $sk], true);
        $r['ok'] = true;
        return $r;
    }

    /** S3 のエラーを、直し方の分かる言葉にする。 */
    public static function s3_message(PZS3B_S3_Error $e): string
    {
        switch ($e->s3code) {
            case 'InvalidAccessKeyId':
                return __('AWS says the access key ID does not exist (a typo, or a deleted key).', 'plusum-backups-for-amazon-s3');
            case 'SignatureDoesNotMatch':
                return __('AWS says the secret access key does not match.', 'plusum-backups-for-amazon-s3');
            case 'NoSuchBucket':
                return __('The bucket was not found. Check the bucket name.', 'plusum-backups-for-amazon-s3');
            case 'PermanentRedirect':
            case 'AuthorizationHeaderMalformed':
                return __('The region seems to be wrong. Check the bucket\'s region.', 'plusum-backups-for-amazon-s3');
            case 'AccessDenied':
                return __('Access denied. Attach the policy from "AWS setup" below to the IAM user.', 'plusum-backups-for-amazon-s3');
        }
        /* translators: %s: error message from S3 */
        return sprintf(__('S3 error: %s', 'plusum-backups-for-amazon-s3'), $e->getMessage());
    }

    /** そのキーで、アカウントの全部のバケットを一覧できるか（強い権限の目安）。 */
    private static function can_list_all_buckets(string $region, string $ak, string $sk): bool
    {
        $host = "s3.$region.amazonaws.com"; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- 利用者自身の AWS の S3 の API（キーの権限の確認）。画像やスクリプトを外に置くものではない
        $amzdate = gmdate('Ymd\THis\Z');
        $date = substr($amzdate, 0, 8);
        $payload = hash('sha256', '');
        $canon = "host:$host\nx-amz-content-sha256:$payload\nx-amz-date:$amzdate\n";
        $signed = 'host;x-amz-content-sha256;x-amz-date';
        $creq = "GET\n/\n\n" . $canon . "\n" . $signed . "\n" . $payload;
        $scope = "$date/$region/s3/aws4_request";
        $sts = "AWS4-HMAC-SHA256\n$amzdate\n$scope\n" . hash('sha256', $creq);
        $k = hash_hmac('sha256', $date, 'AWS4' . $sk, true);
        $k = hash_hmac('sha256', $region, $k, true);
        $k = hash_hmac('sha256', 's3', $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        $sig = hash_hmac('sha256', $sts, $k);
        [$status, $resp] = PZS3B_S3::raw_request('GET', "https://$host/", [
            'x-amz-content-sha256' => $payload,
            'x-amz-date' => $amzdate,
            'Authorization' => "AWS4-HMAC-SHA256 Credential=$ak/$scope, SignedHeaders=$signed, Signature=$sig",
        ]);
        return $status === 200 && strpos($resp, '<ListAllMyBucketsResult') !== false;
    }

    /** そのキーで IAM のユーザーの一覧を読めるか（管理者級の目安。読むだけの問い合わせ）。 */
    private static function can_list_iam_users(string $ak, string $sk): bool
    {
        $host = 'iam.amazonaws.com'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- 利用者自身の AWS の IAM の API（キーの権限の確認）。画像やスクリプトを外に置くものではない
        $region = 'us-east-1';
        $body = 'Action=ListUsers&MaxItems=1&Version=2010-05-08';
        $ct = 'application/x-www-form-urlencoded; charset=utf-8';
        $amzdate = gmdate('Ymd\THis\Z');
        $date = substr($amzdate, 0, 8);
        $canon = "content-type:$ct\nhost:$host\nx-amz-date:$amzdate\n";
        $signed = 'content-type;host;x-amz-date';
        $creq = "POST\n/\n\n" . $canon . "\n" . $signed . "\n" . hash('sha256', $body);
        $scope = "$date/$region/iam/aws4_request";
        $sts = "AWS4-HMAC-SHA256\n$amzdate\n$scope\n" . hash('sha256', $creq);
        $k = hash_hmac('sha256', $date, 'AWS4' . $sk, true);
        $k = hash_hmac('sha256', $region, $k, true);
        $k = hash_hmac('sha256', 'iam', $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        $sig = hash_hmac('sha256', $sts, $k);
        [$status, $resp] = PZS3B_S3::raw_request('POST', "https://$host/", [
            'Content-Type' => $ct,
            'X-Amz-Date' => $amzdate,
            'Authorization' => "AWS4-HMAC-SHA256 Credential=$ak/$scope, SignedHeaders=$signed, Signature=$sig",
        ], $body);
        return $status === 200 && strpos($resp, '<ListUsersResult') !== false;
    }

    /** バックアップ専用の IAM ユーザーに付けるポリシー（このバケットのこの置き場所だけ）。 */
    public static function policy_json(string $bucket, string $prefix): string
    {
        $bucket = $bucket !== '' ? $bucket : __('bucket-name', 'plusum-backups-for-amazon-s3');
        $prefix = trim($prefix !== '' ? $prefix : 'wpbackup/', '/') . '/';
        $policy = [
            'Version' => '2012-10-17',
            'Statement' => [
                ['Sid' => 'ListBackups', 'Effect' => 'Allow', 'Action' => 's3:ListBucket', 'Resource' => "arn:aws:s3:::$bucket"],
                ['Sid' => 'ReadBackups', 'Effect' => 'Allow', 'Action' => 's3:GetObject', 'Resource' => "arn:aws:s3:::$bucket/*"],
                [
                    'Sid' => 'WriteBackups',
                    'Effect' => 'Allow',
                    'Action' => ['s3:PutObject', 's3:AbortMultipartUpload', 's3:ListMultipartUploadParts', 's3:DeleteObject'],
                    'Resource' => "arn:aws:s3:::$bucket/{$prefix}*",
                ],
            ],
        ];
        return (string) json_encode($policy, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** バケットに付けるライフサイクルルール（消したものと、途中で止まった分割アップロードの片付け）。 */
    public static function lifecycle_json(string $prefix): string
    {
        $prefix = trim($prefix !== '' ? $prefix : 'wpbackup/', '/') . '/';
        $rule = [
            'Rules' => [[
                'ID' => 'wpbackup-cleanup',
                'Filter' => ['Prefix' => $prefix],
                'Status' => 'Enabled',
                'NoncurrentVersionExpiration' => ['NoncurrentDays' => 14],
                'Expiration' => ['ExpiredObjectDeleteMarker' => true],
                'AbortIncompleteMultipartUpload' => ['DaysAfterInitiation' => 7],
            ]],
        ];
        return (string) json_encode($rule, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
}
