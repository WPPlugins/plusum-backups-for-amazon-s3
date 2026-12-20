<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する（記録と WP-CLI にはそのまま書く）

// phpcs:disable WordPress.WP.AlternativeFunctions -- バックアップの作業フォルダ（公開フォルダの外のことが多い）のファイルを直接扱う。WP_Filesystem は使えない場所があるため

/**
 * 小さな道具をまとめたもの（wp-config.php の読み取り、フォルダ操作、時刻、大きさの表示など）。
 */
final class PZS3B_Util
{
    /** このユーザーのホームフォルダ（分からなければ空）。 */
    public static function home(): string
    {
        if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $pw = @posix_getpwuid(posix_geteuid());
            if (is_array($pw) && !empty($pw['dir'])) {
                return rtrim((string) $pw['dir'], '/');
            }
        }
        $h = getenv('HOME');
        return $h ? rtrim((string) $h, '/') : '';
    }

    /**
     * 公開フォルダの中にある WordPress を探す（本体と、sub/ などに置いた別の WordPress）。
     *
     * @return array<int, array{rel:string,label:string,config:string}>
     */
    public static function find_wp_installs(string $docroot): array
    {
        $main = null;
        if (is_file("$docroot/wp-config.php")) {
            $main = "$docroot/wp-config.php";
        } elseif (is_file(dirname($docroot) . '/wp-config.php')) {
            $main = dirname($docroot) . '/wp-config.php';
        }
        if ($main === null) {
            throw new RuntimeException('wp-config.php が見つかりません');
        }
        $list = [['rel' => '', 'label' => 'main', 'config' => $main]];
        $found = array_merge(glob("$docroot/*/wp-config.php") ?: [], glob("$docroot/*/*/wp-config.php") ?: []);
        sort($found);
        foreach ($found as $file) {
            $dir = dirname($file);
            if (strpos($dir, '/wp-content') !== false || !is_file("$dir/wp-load.php")) {
                continue;
            }
            $rel = substr($dir, strlen($docroot) + 1);
            $list[] = [
                'rel' => $rel,
                'label' => preg_replace('/[^A-Za-z0-9_-]/', '_', $rel),
                'config' => $file,
            ];
        }
        return $list;
    }

    /**
     * wp-config.php からデータベースの接続情報を読む（ファイルは実行しない）。
     *
     * @return array{name:string,user:string,password:string,host:string,prefix:string,charset:string}
     */
    public static function parse_wp_config(string $file): array
    {
        $src = @file_get_contents($file);
        if ($src === false) {
            throw new RuntimeException("読めません: $file");
        }
        // コメントを取り除いてから探す（コメントアウトされた define を拾わないため）
        $code = '';
        foreach (token_get_all($src) as $t) {
            if (is_array($t)) {
                if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
                    continue;
                }
                $code .= $t[1];
            } else {
                $code .= $t;
            }
        }
        $str = '(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")';
        $get = function (string $name) use ($code, $str): ?string {
            if (preg_match('/define\s*\(\s*([\'"])' . $name . '\1\s*,\s*' . $str . '\s*\)/s', $code, $m)) {
                return self::php_string($m[2]);
            }
            return null;
        };
        $db = [
            'name' => $get('DB_NAME'),
            'user' => $get('DB_USER'),
            'password' => $get('DB_PASSWORD'),
            'host' => $get('DB_HOST') ?? 'localhost',
            'charset' => $get('DB_CHARSET') ?? 'utf8mb4',
            'prefix' => 'wp_',
        ];
        if (preg_match('/\$table_prefix\s*=\s*' . $str . '\s*;/', $code, $m)) {
            $db['prefix'] = self::php_string($m[1]);
        }
        if ($db['name'] === null || $db['user'] === null || $db['password'] === null) {
            throw new RuntimeException("データベースの設定を読み取れません: $file");
        }
        return $db;
    }

    /**
     * wp-config.php の中身の DB_NAME / DB_USER / DB_PASSWORD / DB_HOST と表の接頭辞を置き換える（移転用）。
     * ほかの設定はそのまま。
     */
    public static function wp_config_set_db(string $src, array $db): string
    {
        $str = '(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")';
        foreach (['DB_NAME' => 'name', 'DB_USER' => 'user', 'DB_PASSWORD' => 'password', 'DB_HOST' => 'host'] as $const => $key) {
            $lit = "'" . addcslashes((string) $db[$key], "\\'") . "'";
            $out = preg_replace_callback(
                '/(define\s*\(\s*([\'"])' . $const . '\2\s*,\s*)' . $str . '(\s*\))/s',
                static function (array $m) use ($lit): string {
                    return $m[1] . $lit . $m[4];
                },
                $src
            );
            if ($out === null) {
                throw new RuntimeException("wp-config.php の {$const} を書き換えられません");
            }
            $src = $out;
        }
        if (isset($db['prefix'])) {
            $lit = "'" . addcslashes((string) $db['prefix'], "\\'") . "'";
            $out = preg_replace_callback('/(\$table_prefix\s*=\s*)' . $str . '(\s*;)/', static function (array $m) use ($lit): string {
                return $m[1] . $lit . $m[3];
            }, $src, 1);
            if ($out !== null) {
                $src = $out;
            }
        }
        return $src;
    }

    private static function php_string(string $lit): string
    {
        $inner = substr($lit, 1, -1);
        if ($lit[0] === "'") {
            return preg_replace('/\\\\([\\\\\'])/', '$1', $inner);
        }
        return stripcslashes($inner);
    }

    /** $dir があるディスクの空き（バイト。分からなければ null）。 */
    public static function free_space(string $dir): ?float
    {
        $dir = is_dir($dir) ? $dir : dirname($dir);
        $free = function_exists('disk_free_space') ? @disk_free_space($dir) : false;
        return $free === false ? null : (float) $free;
    }

    public static function mkdir(string $dir, int $mode = 0700): string
    {
        if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new RuntimeException("フォルダを作れません: $dir");
        }
        return $dir;
    }

    /** フォルダを中身ごと消す（リンクはたどらずにリンクそのものを消す）。 */
    public static function remove_tree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        @chmod($dir, 0700);
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            self::remove_tree($dir . '/' . $name);
        }
        if (!@rmdir($dir) && is_dir($dir)) {
            throw new RuntimeException("消せません: $dir");
        }
    }

    /** フォルダを中身ごとコピーする（権限と日時を保つ。リンクはリンクとして写す）。 */
    public static function copy_tree(string $from, string $to): void
    {
        if (is_link($from)) {
            $target = readlink($from);
            if ($target === false || !@symlink($target, $to)) {
                throw new RuntimeException("写せません: $from");
            }
            return;
        }
        if (is_file($from)) {
            if (!@copy($from, $to)) {
                throw new RuntimeException("写せません: $from");
            }
            @chmod($to, fileperms($from) & 07777);
            @touch($to, (int) filemtime($from));
            return;
        }
        self::mkdir($to, fileperms($from) & 07777 ?: 0755);
        foreach (scandir($from) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::copy_tree("$from/$name", "$to/$name");
            }
        }
        @chmod($to, fileperms($from) & 07777);
    }

    /**
     * manifest など外から来た名前を、.. を含まない相対パスにする（危ないものは null）。
     * バックアップの目録に細工された名前で、作業フォルダやサイトの外へ書き出さないための確認に使う。
     */
    public static function safe_rel(string $name): ?string
    {
        $name = str_replace('\\', '/', $name);
        if (preg_match('#^[A-Za-z]:#', $name) === 1) {
            return null; // Windows のドライブ付き絶対パス
        }
        $parts = [];
        foreach (explode('/', $name) as $p) {
            if ($p === '' || $p === '.') {
                continue;
            }
            if ($p === '..') {
                return null;
            }
            $parts[] = $p;
        }
        return implode('/', $parts);
    }

    /**
     * $path（無ければ、ある所まで遡った親）を実体に解決し、$base の中に収まるか。
     * 途中のフォルダが symlink で外を指していても realpath で解決して弾くので、
     * manifest 由来のパスで控えやサイトの外へ書き出すのを防ぐのに使う。
     */
    public static function inside(string $base, string $path): bool
    {
        $base_real = realpath($base);
        if ($base_real === false) {
            return false;
        }
        $base_real = rtrim(str_replace('\\', '/', $base_real), '/');
        $p = $path;
        while (!file_exists($p) && !is_link($p)) { // 行き先はまだ無いことがあるので、ある所まで遡る
            $up = dirname($p);
            if ($up === $p) {
                return false;
            }
            $p = $up;
        }
        $real = realpath($p);
        if ($real === false) {
            return false;
        }
        $real = rtrim(str_replace('\\', '/', $real), '/');
        return $real === $base_real || strpos($real . '/', $base_real . '/') === 0;
    }

    /**
     * フォルダ・ファイルを移す。まず rename を試し、別ファイルシステム（EXDEV）や rename できない
     * 場所のときは、写してから元を消す（原子性は落ちるが、作業フォルダとサイトが別の FS でも動く）。
     */
    public static function move(string $from, string $to): bool
    {
        if (@rename($from, $to)) {
            return true;
        }
        try {
            self::copy_tree($from, $to);
        } catch (Throwable $e) {
            self::remove_tree($to); // 途中まで写した分を片付ける
            return false;
        }
        self::remove_tree($from);
        return true;
    }

    public static function size(float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }
        return ($i === 0 ? (string) (int) $bytes : number_format($bytes, $bytes >= 100 ? 0 : 1)) . ' ' . $units[$i];
    }

    /** サイトの時間帯（設定 → 一般 → タイムゾーン）。バックアップの ID・記録の時刻・画面の日時は、どれもこの時間帯で書く。 */
    public static function tz(): DateTimeZone
    {
        return wp_timezone();
    }

    public static function now(string $format): string
    {
        return wp_date($format);
    }

    public static function fmt_time(int $ts, string $format = 'Y-m-d H:i'): string
    {
        return (string) wp_date($format, $ts);
    }

    /** @return array{site:string,wp_version:string} サイトの URL と WordPress の版 */
    public static function site_info(string $docroot = ''): array
    {
        return ['site' => home_url(), 'wp_version' => (string) get_bloginfo('version')];
    }

    public static function send_mail(string $to, string $subject, string $body): void
    {
        wp_mail($to, $subject, $body);
    }

    public static function json_write(string $file, array $data): void
    {
        $json = wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || file_put_contents($file, $json . "\n", LOCK_EX) === false) {
            throw new RuntimeException("書き込めません: $file");
        }
        @chmod($file, 0600);
    }

    public static function json_read(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }
}
