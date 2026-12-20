<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- 作業フォルダ（公開フォルダの外のことが多い）の大きなファイルを少しずつ読み書きする。WP_Filesystem は使えない場所があり、流して読み書きもできないため

/**
 * 実行記録。ファイルに書き、WP-CLI から動いているときは画面にも出す。
 */
final class PZS3B_Log
{
    /** @var resource|null */
    private $fh = null;
    public string $file = '';
    /** @var string[] */
    public array $warnings = [];

    public function __construct(?string $file = null)
    {
        if ($file) {
            $this->file = $file;
            $old = umask(077);
            $this->fh = @fopen($file, 'ab') ?: null;
            umask($old);
        }
    }

    public function __destruct()
    {
        if ($this->fh) {
            fclose($this->fh);
        }
    }

    public function info(string $msg): void
    {
        $this->write('INFO', $msg);
        if (self::cli()) {
            WP_CLI::log($msg);
        }
    }

    public function warn(string $msg): void
    {
        $this->warnings[] = $msg;
        $this->write('WARN', $msg);
        if (self::cli()) {
            WP_CLI::warning($msg);
        }
    }

    public function error(string $msg): void
    {
        $this->write('ERROR', $msg);
    }

    private function write(string $level, string $msg): void
    {
        if ($this->fh) {
            fwrite($this->fh, sprintf("[%s] %s %s\n", PZS3B_Util::now('Y-m-d H:i:s'), $level, $msg));
        }
    }

    private static function cli(): bool
    {
        return defined('WP_CLI') && WP_CLI && class_exists('WP_CLI');
    }
}
