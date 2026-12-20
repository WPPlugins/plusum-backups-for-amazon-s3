<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- 設定ファイルと作業フォルダは公開フォルダの外にあることが多く、WP_Filesystem では扱えない場所があるため直接扱う
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する

/**
 * 設定と作業フォルダ。
 *
 * 設定ファイル（S3 のキーを含む）と作業フォルダ（記録・控え・作業中のファイル）は、公開フォルダの外に置く
 * （Xserver: public_html と同じ階層の s3backup/、それ以外: ホームの下の s3backup/<公開フォルダの名前>/）。
 * 公開フォルダの外に書けないサーバーでは、uploads の下の推測されにくい名前のフォルダを守って使う。
 * キーをデータベースに入れないため、設定はこのファイルに書く。
 */
final class PZS3B_Config
{
    private const DEFAULTS = [
        'bucket' => '',
        'region' => 'ap-northeast-1',
        'prefix' => 'wpbackup/',
        'access_key' => '',
        'secret_key' => '',
        'exclude' => [], // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- バックアップに入れないフォルダの一覧（投稿の検索ではない）
        'keep' => 7,              // S3 に残す世代の数（0 なら消さない）
        'notify' => '',           // 失敗したときの知らせ先（空なら送らない）
        'credentials_file' => '', // キーを別に置くファイル（空ならホームの s3backup-credentials.json。複数のサイトで共用するとき）
        'key_policy' => 'any',    // 受け付けるキー: any（簡易版も可。強いキーは注意）/ restricted（このバケットだけの専用キーに限る）
        'schedule' => null,       // 管理画面で決めた予定（null なら決めていない）。class-schedule.php を参照
        'gzip_level' => 6,
        'keep_logs_days' => 90,
        'keep_rollbacks' => 3,    // 戻す前の控え（データベースと公開フォルダ一式）を残す数
        'step_seconds' => 0,      // Web から動くときの 1 回分の秒数（0 なら PHP の時間の制限から決める）
    ];

    /** @var array<string,mixed> */
    public array $c = [];
    public string $docroot = '';
    public string $base = '';
    public string $file = '';
    public bool $has_file = false;

    public static function load(bool $require_s3 = true): self
    {
        $self = new self();
        $self->docroot = rtrim(ABSPATH, '/');
        $self->base = self::default_base($self->docroot);
        if ((strpos($self->base . '/', $self->docroot . '/') === 0
            || preg_match('#/(www|public_html|htdocs|html)(/|$)#', $self->base)) && !$self->is_fallback()) {
            throw new RuntimeException('作業フォルダが Web から見える場所にあります: ' . $self->base);
        }
        $self->file = $self->base . '/config.json';
        $c = self::read_file($self->file, true); // JSON。2.0.x が書いた config.php があれば JSON に移して読む
        $self->has_file = $c !== null;
        $self->c = array_merge(self::DEFAULTS, $c ?? []);
        if (empty($self->c['access_key']) || empty($self->c['secret_key'])) {
            $k = self::read_file($self->credentials_path(), false); // サーバー共用のキー（旧 .php も読むが、ほかのサイトのために消さない）
            if (is_array($k)) {
                $self->c['access_key'] = (string) ($k['access_key'] ?? '');
                $self->c['secret_key'] = (string) ($k['secret_key'] ?? '');
            }
        }
        $prefix = trim((string) $self->c['prefix'], '/');
        $self->c['prefix'] = ($prefix === '' ? 'wpbackup' : $prefix) . '/';
        if ($require_s3) {
            $self->require_s3();
        }
        return $self;
    }

    /** 作業フォルダの場所。 */
    private static function default_base(string $docroot): string
    {
        if (defined('PZS3B_BASE')) {
            return rtrim((string) PZS3B_BASE, '/');
        }
        // 前に公開フォルダの外に置けず、uploads の下に置いたサイトは、そのまま使う
        $fallback = self::fallback_saved();
        if ($fallback !== null) {
            return $fallback;
        }
        $outside = self::outside_base($docroot);
        if ($outside !== null && self::writable_dir($outside)) {
            return $outside;
        }
        $made = self::make_fallback();
        if ($made !== null) {
            return $made;
        }
        if ($outside === null) {
            throw new RuntimeException('作業フォルダの場所が分かりません');
        }
        return $outside;
    }

    /** 公開フォルダの外の作業フォルダの場所（分からなければ null）。 */
    private static function outside_base(string $docroot): ?string
    {
        if (basename($docroot) === 'public_html') {
            return dirname($docroot) . '/s3backup';
        }
        $home = PZS3B_Util::home();
        return $home === '' ? null : $home . '/s3backup/' . basename($docroot);
    }

    /** そのフォルダに書けるか（なければ、いちばん近くにある親のフォルダに書けるか）。フォルダは作らない。 */
    private static function writable_dir(string $dir): bool
    {
        while (!@is_dir($dir)) {
            $up = dirname($dir);
            if ($up === $dir) {
                return false;
            }
            $dir = $up;
        }
        return @is_writable($dir);
    }

    private const FALLBACK_OPTION = 'pzs3b_work_dir';

    private static function fallback_saved(): ?string
    {
        $dir = (string) get_option(self::FALLBACK_OPTION, '');
        return ($dir !== '' && is_dir($dir)) ? $dir : null;
    }

    /**
     * uploads の下に、推測されにくい名前の作業フォルダを作り、Web から読めないようにする
     * （.htaccess で拒否し、index.php を置く。設定は JSON で、公開フォルダの外に置けないときの備え）。
     */
    public static function make_fallback(): ?string
    {
        $up = wp_upload_dir(null, false);
        if (!empty($up['error']) || empty($up['basedir'])) {
            return null;
        }
        $dir = rtrim((string) $up['basedir'], '/') . '/pz-s3-backup-' . strtolower(wp_generate_password(20, false));
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        $deny = "# Plusum Backups for Amazon S3: do not serve these files\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";
        file_put_contents($dir . '/.htaccess', $deny);
        file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        update_option(self::FALLBACK_OPTION, $dir, false);
        return $dir;
    }

    /** 作業フォルダが uploads の下の代わりの場所か。 */
    public function is_fallback(): bool
    {
        return self::fallback_saved() === $this->base;
    }

    /** 複数のサイトで共用するキーのファイル（ホームの直下） */
    public function credentials_path(): string
    {
        $f = (string) ($this->c['credentials_file'] ?? '');
        if ($f !== '') {
            return $f;
        }
        $home = PZS3B_Util::home();
        return ($home !== '' ? $home : dirname($this->docroot, 2)) . '/s3backup-credentials.json';
    }

    /**
     * 公開フォルダ（ABSPATH）の外にある wp-content / プラグイン / アップロードのフォルダ。
     * ふつうの構成ではどれも公開フォルダの中にあるので、空の配列を返す（新しい処理は何も動かない）。
     * 外に置いている構成だけ、それぞれを別のアーカイブ（ext-<名前>.tar.gz）にしてバックアップに含め、
     * 復元のときに元の場所へ戻す。入れ子になっているものは、いちばん外側だけを返す。
     *
     * @return array<int, array{label:string, path:string}>
     */
    public function extra_roots(): array
    {
        $root = self::norm((string) (realpath($this->docroot) ?: $this->docroot));
        $cands = [];
        if (defined('WP_CONTENT_DIR')) {
            $cands['wp-content'] = (string) WP_CONTENT_DIR;
        }
        if (defined('WP_PLUGIN_DIR')) {
            $cands['plugins'] = (string) WP_PLUGIN_DIR;
        }
        if (defined('WPMU_PLUGIN_DIR')) {
            $cands['mu-plugins'] = (string) WPMU_PLUGIN_DIR;
        }
        if (function_exists('wp_upload_dir')) {
            $up = wp_upload_dir(null, false);
            if (empty($up['error']) && !empty($up['basedir'])) {
                $cands['uploads'] = (string) $up['basedir'];
            }
        }
        // 公開フォルダの外にあって、実在するものだけ（場所は実体に解決してそろえる）
        $out = [];
        foreach ($cands as $label => $path) {
            $real = self::norm((string) (realpath($path) ?: $path));
            if ($real === '' || !is_dir($real)) {
                continue;
            }
            if (strpos($real . '/', $root . '/') === 0) {
                continue; // 公開フォルダの中（ふつうの構成）
            }
            $out[$label] = $real;
        }
        $out = array_unique($out); // 同じ場所を指すものは最初の名前だけ残す
        $base = self::norm($this->base);
        $roots = [];
        foreach ($out as $label => $path) {
            // 別の外部フォルダの中にあるもの（その親に含まれる）は除く
            $nested = false;
            foreach ($out as $other) {
                if ($other !== $path && strpos($path . '/', $other . '/') === 0) {
                    $nested = true;
                    break;
                }
            }
            if ($nested) {
                continue;
            }
            // 作業フォルダ（キーを含む）と重なるものは除く
            if ($base !== '' && (strpos($base . '/', $path . '/') === 0 || strpos($path . '/', $base . '/') === 0)) {
                continue;
            }
            $roots[] = ['label' => $label, 'path' => $path];
        }
        return $roots;
    }

    /** パスの区切りをそろえ、末尾の / を取る。 */
    private static function norm(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    public function s3_ready(): bool
    {
        foreach (['bucket', 'region', 'access_key', 'secret_key'] as $k) {
            if (empty($this->c[$k])) {
                return false;
            }
        }
        return true;
    }

    public function require_s3(): void
    {
        foreach (['bucket', 'region', 'access_key', 'secret_key'] as $k) {
            if (empty($this->c[$k])) {
                throw new RuntimeException("設定ファイルに {$k} がありません: {$this->file}");
            }
        }
    }

    public function s3(): PZS3B_S3
    {
        $this->require_s3();
        return new PZS3B_S3((string) $this->c['bucket'], (string) $this->c['region'], (string) $this->c['access_key'], (string) $this->c['secret_key']);
    }

    /** 作業フォルダの下のフォルダ（なければ作る）。 */
    public function dir(string $sub): string
    {
        PZS3B_Util::mkdir($this->base);
        @chmod($this->base, 0700);
        return PZS3B_Util::mkdir($this->base . '/' . $sub);
    }

    /**
     * 作業の鍵（バックアップ・復元の 1 回分が、同時に二つ動かないように）。
     *
     * @return resource
     */
    public function lock()
    {
        $fh = fopen($this->dir('state') . '/run.lock', 'c');
        if (!$fh) {
            throw new RuntimeException('ロックファイルを開けません');
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            throw new RuntimeException('別のバックアップか復元が実行中です。終わってからやり直してください。');
        }
        ftruncate($fh, 0);
        fwrite($fh, (string) getmypid());
        return $fh;
    }

    /** @param resource $fh */
    public function unlock($fh): void
    {
        if (is_resource($fh)) {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    public function is_locked(): bool
    {
        $file = $this->base . '/state/run.lock';
        if (!is_file($file)) {
            return false;
        }
        $fh = @fopen($file, 'r');
        if (!$fh) {
            return false;
        }
        $free = flock($fh, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($fh, LOCK_UN);
        }
        fclose($fh);
        return !$free;
    }

    public function read_status(): array
    {
        return PZS3B_Util::json_read($this->base . '/state/status.json') ?? [];
    }

    public function write_status(string $key, array $data): void
    {
        $file = $this->dir('state') . '/status.json';
        $all = PZS3B_Util::json_read($file) ?? [];
        $all[$key] = $data;
        PZS3B_Util::json_write($file, $all);
    }

    /**
     * 設定・共用キーのファイルを読む。新しい形は JSON。2.0.x が書いた PHP（`<?php return […];`）があれば、
     * $migrate のとき JSON に移して（元の .php は消して）返す。共用キーのファイルは $migrate=false で読み、消さない
     * （ほかのサイトが古い版でまだ .php を見ているかもしれないため）。
     *
     * @return array<string,mixed>|null
     */
    private static function read_file(string $path, bool $migrate): ?array
    {
        $data = PZS3B_Util::json_read($path);
        if ($data !== null) {
            return $data;
        }
        $php = substr($path, -5) === '.json' ? substr($path, 0, -5) . '.php' : $path;
        if (substr($php, -4) === '.php' && is_file($php)) {
            $old = @include $php;
            if (is_array($old)) {
                if ($migrate && substr($path, -5) === '.json') {
                    PZS3B_Util::json_write($path, $old);
                    @unlink($php);
                    if (function_exists('opcache_invalidate')) {
                        @opcache_invalidate($php, true);
                    }
                }
                return $old;
            }
        }
        return null;
    }

    /**
     * 設定ファイルの値の一部を書き換える（管理画面の設定、移転で置き場所を分けるときなど）。
     * $create なら、設定ファイルがなければ作る。共用のキーのファイルには触れない。値が null のものは消す。
     */
    public function save(array $changes, bool $create = false): void
    {
        if (!$this->has_file && !$create) {
            throw new RuntimeException('設定ファイルがありません: ' . $this->file);
        }
        if ($this->has_file) {
            $c = self::read_file($this->file, true) ?? [];
        } else {
            $c = [];
            PZS3B_Util::mkdir($this->base);
            @chmod($this->base, 0700);
        }
        $c = array_merge($c, $changes);
        $c = array_filter($c, static function ($v) {
            return $v !== null;
        });
        // 設定はデータ（JSON）として、権限 600 で作業フォルダ（公開フォルダの外、または uploads の守ったフォルダ）に書く
        $tmp = $this->file . '.new';
        $old = umask(077);
        try {
            PZS3B_Util::json_write($tmp, $c);
        } finally {
            umask($old);
        }
        if (!@rename($tmp, $this->file)) {
            @unlink($tmp);
            throw new RuntimeException('設定ファイルを書き換えられません: ' . $this->file);
        }
        $this->has_file = true;
        foreach ($changes as $k => $v) {
            $this->c[$k] = $v ?? (self::DEFAULTS[$k] ?? null);
        }
    }

    /** キーの出どころ: site（このサイトの設定ファイル）/ shared（サーバー共用のキーのファイル）/ ''（なし） */
    public function key_source(): string
    {
        if ($this->has_file) {
            $c = self::read_file($this->file, true);
            if (is_array($c) && !empty($c['access_key']) && !empty($c['secret_key'])) {
                return 'site';
            }
        }
        return (string) $this->c['access_key'] !== '' ? 'shared' : '';
    }
}
