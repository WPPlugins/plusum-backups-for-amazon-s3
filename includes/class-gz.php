<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する（記録と WP-CLI にはそのまま書く）
// phpcs:disable WordPress.WP.AlternativeFunctions -- 作業フォルダ（公開フォルダの外のことが多い）の大きなファイルを少しずつ読み書きする。WP_Filesystem は使えない場所があり、流して読み書きもできないため

/**
 * gzip の書き出し（PHP だけ、区切って続けられる形）。
 *
 * 1 回分（step）ごとに gzip のまとまり（member）を後ろに足す。gzip は複数のまとまりを続けて
 * 一つのファイルとして読めるので、gzip・tar コマンドや PZS3B_GzReader でそのまま開ける。
 * 前の回が途中で止まったときは、前の回の終わりまで切り詰めてから続ける。
 */
final class PZS3B_GzWriter
{
    /** @var resource */
    private $fh;
    /** @var DeflateContext|null */
    private $ctx = null;
    private int $level;
    private int $plain;

    /**
     * @param array{raw?:int,plain?:int} $at 前の回の終わり（position() の戻り値）。空なら新しく作る
     */
    public function __construct(string $path, int $level = 6, array $at = [])
    {
        $this->level = max(1, min(9, $level));
        $raw = (int) ($at['raw'] ?? 0);
        $this->plain = (int) ($at['plain'] ?? 0);
        $fh = fopen($path, $raw > 0 ? 'c' : 'w'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 大きなファイルを少しずつ書くため
        if ($fh === false) {
            throw new RuntimeException(sprintf('Cannot open %s for writing.', $path));
        }
        if ($raw > 0) {
            ftruncate($fh, $raw);
            fseek($fh, $raw);
        }
        $this->fh = $fh;
    }

    public function write(string $data): void
    {
        if ($data === '') {
            return;
        }
        if ($this->ctx === null) {
            $this->ctx = deflate_init(ZLIB_ENCODING_GZIP, ['level' => $this->level]);
        }
        $this->put(deflate_add($this->ctx, $data, ZLIB_NO_FLUSH));
        $this->plain += strlen($data);
    }

    /** 今のまとまりを閉じる。ここまでが次の回の続きの起点になる。 */
    public function end_member(): void
    {
        if ($this->ctx !== null) {
            $this->put(deflate_add($this->ctx, '', ZLIB_FINISH));
            $this->ctx = null;
        }
        fflush($this->fh);
    }

    /** @return array{raw:int,plain:int} */
    public function position(): array
    {
        return ['raw' => (int) ftell($this->fh), 'plain' => $this->plain];
    }

    /** まとまりを閉じてファイルを閉じ、位置を返す。 */
    public function close(): array
    {
        $this->end_member();
        $pos = $this->position();
        fclose($this->fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        return $pos;
    }

    private function put(string $bytes): void
    {
        for ($done = 0, $len = strlen($bytes); $done < $len;) {
            $n = fwrite($this->fh, $done === 0 ? $bytes : substr($bytes, $done)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
            if ($n === false || $n === 0) {
                throw new RuntimeException('Cannot write the file (is the disk full?).');
            }
            $done += $n;
        }
    }
}

/**
 * gzip の読み込み（PHP だけ、区切って続けられる形）。
 *
 * 複数のまとまりが続いたファイルも読める。続きを読むときは、その位置を含むまとまりの始まりから
 * 展開し直して進める（このプラグインが書いたものはまとまりが小さいので速い。gzip コマンドで
 * 作った一つのまとまりのファイルは、頭から展開し直す）。
 */
final class PZS3B_GzReader
{
    private const CHUNK = 1048576;

    /** @var resource */
    private $fh;
    /** @var InflateContext|null */
    private $ctx = null;
    private int $ctx_read = 0;      // 今のまとまりで展開に使った圧縮側の量
    private string $pending = '';   // 読んだが、まだ展開に渡していない圧縮データ
    private int $pending_raw;       // $pending の始まりの、ファイルの中の位置
    private string $buf = '';       // 展開したが、まだ渡していないデータ
    private int $buf_plain;         // $buf の始まりの、展開後の位置
    private bool $eof = false;
    /** @var array<int,array{0:int,1:int}> まとまりの始まり [圧縮側の位置, 展開後の位置] */
    private array $members = [];

    /**
     * @param array{member_raw?:int,member_plain?:int,plain?:int} $at checkpoint() の戻り値。空なら頭から
     */
    public function __construct(string $path, array $at = [])
    {
        $fh = fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 大きなファイルを少しずつ読むため
        if ($fh === false) {
            throw new RuntimeException(sprintf('Cannot open %s.', $path));
        }
        $this->fh = $fh;
        $raw = (int) ($at['member_raw'] ?? 0);
        $this->pending_raw = $raw;
        $this->buf_plain = (int) ($at['member_plain'] ?? 0);
        if ($raw > 0) {
            fseek($fh, $raw);
        }
        $skip = (int) ($at['plain'] ?? $this->buf_plain) - $this->buf_plain;
        if ($skip > 0) {
            $this->skip($skip);
        }
    }

    /** 展開後の、次に読む位置。 */
    public function tell(): int
    {
        return $this->buf_plain;
    }

    /** 最大 $n バイト読む。終わりでは短くなる（終わりなら空）。 */
    public function read(int $n): string
    {
        while (strlen($this->buf) < $n && !$this->eof) {
            $this->fill();
        }
        if (strlen($this->buf) <= $n) {
            $out = $this->buf;
            $this->buf = '';
        } else {
            $out = substr($this->buf, 0, $n);
            $this->buf = substr($this->buf, $n);
        }
        $this->buf_plain += strlen($out);
        return $out;
    }

    /** ちょうど $n バイト読む。足りなければ例外。 */
    public function read_exact(int $n): string
    {
        $out = $this->read($n);
        if (strlen($out) !== $n) {
            throw new RuntimeException('The archive ends unexpectedly (it may be incomplete).');
        }
        return $out;
    }

    public function skip(int $n): void
    {
        while ($n > 0) {
            $got = strlen($this->read(min($n, self::CHUNK)));
            if ($got === 0) {
                throw new RuntimeException('The archive ends unexpectedly (it may be incomplete).');
            }
            $n -= $got;
        }
    }

    public function at_end(): bool
    {
        while ($this->buf === '' && !$this->eof) {
            $this->fill();
        }
        return $this->buf === '' && $this->eof;
    }

    /**
     * 展開後の位置 $plain（既定は次に読む位置）から続きを読むための起点。
     *
     * @return array{member_raw:int,member_plain:int,plain:int}
     */
    public function checkpoint(?int $plain = null): array
    {
        $plain ??= $this->buf_plain;
        $best = [0, 0];
        foreach ($this->members as $m) {
            if ($m[1] <= $plain && $m[1] >= $best[1]) {
                $best = $m;
            }
        }
        return ['member_raw' => $best[0], 'member_plain' => $best[1], 'plain' => $plain];
    }

    /** $plain より前に始まったまとまりのうち、続きに要らないものを忘れる（多くなりすぎないように）。 */
    public function forget_before(int $plain): void
    {
        $keep = null;
        foreach ($this->members as $i => $m) {
            if ($m[1] <= $plain) {
                $keep = $i;
            }
        }
        if ($keep !== null && $keep > 0) {
            $this->members = array_values(array_slice($this->members, $keep, null, true));
        }
    }

    public function close(): void
    {
        fclose($this->fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    }

    private function fill(): void
    {
        if ($this->pending === '') {
            $chunk = fread($this->fh, self::CHUNK); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
            if ($chunk === false || $chunk === '') {
                if ($this->ctx !== null) {
                    throw new RuntimeException('The archive ends unexpectedly (it may be incomplete).');
                }
                $this->eof = true;
                return;
            }
            $this->pending = $chunk;
        }
        if ($this->ctx === null) {
            // 新しいまとまり。後ろに 0 が詰めてあるだけなら終わりとみなす（gzip コマンドと同じ）
            if (strlen($this->pending) < 2) {
                $more = fread($this->fh, self::CHUNK); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
                $this->pending .= ($more === false ? '' : $more);
            }
            if (strncmp($this->pending, "\x1f\x8b", 2) !== 0) {
                if (trim($this->pending, "\0") === '') {
                    $this->pending = '';
                    $this->eof = true;
                    return;
                }
                throw new RuntimeException('This is not a gzip file, or it is damaged.');
            }
            $this->ctx = inflate_init(ZLIB_ENCODING_GZIP);
            $this->ctx_read = 0;
            $this->members[] = [$this->pending_raw, $this->buf_plain + strlen($this->buf)];
        }
        $out = @inflate_add($this->ctx, $this->pending, ZLIB_SYNC_FLUSH);
        if ($out === false) {
            throw new RuntimeException('The gzip data is damaged.');
        }
        $this->buf .= $out;
        if (inflate_get_status($this->ctx) === ZLIB_STREAM_END) {
            $total = inflate_get_read_len($this->ctx);
            $used = $total - $this->ctx_read;
            $this->pending_raw += $used;
            $this->pending = (string) substr($this->pending, $used);
            $this->ctx = null;
        } else {
            $this->ctx_read = inflate_get_read_len($this->ctx);
            $this->pending_raw += strlen($this->pending);
            $this->pending = '';
        }
    }
}
