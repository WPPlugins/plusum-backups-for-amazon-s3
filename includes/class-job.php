<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する（記録と WP-CLI にはそのまま書く）
// phpcs:disable WordPress.WP.AlternativeFunctions -- 作業フォルダ（公開フォルダの外のことが多い）の大きなファイルを少しずつ読み書きする。WP_Filesystem は使えない場所があり、流して読み書きもできないため

/**
 * 小分けに進めるバックアップ（PHP だけ。WordPress の中で動く）。
 *
 * 流れ: データベース → ファイル → manifest.json → 古い世代の片付け。
 * 出力は区切り（16MB ほど）ごとのファイルに書き、1 つずつ S3 の分割アップロードの 1 部分として送って消す
 * （gzip のまとまりは続けてつなげられるので、S3 では一つの .gz になる。サーバーに要る空きは 1〜2 区切りぶん）。
 * 1 回分（step）は時間か出力の大きさで区切り、状態を作業フォルダに保存して、次の回で続ける。
 * 次の回は、自分への呼び出し（admin-ajax）と WordPress の予約（WP-Cron）で起こす。
 * コマンドの行（WP-CLI・cron からの php wp-cron.php）から動くときは、区切らずに最後まで進める。
 */
final class PZS3B_Job
{
    public const AJAX = 'pzs3b_job';
    public const HOOK = 'pzs3b_job_continue';
    private const PART = 16777216;
    private const MAX_ATTEMPTS = 5;
    /** これだけ進まなければ止まったとみなして、新しく始められるようにする（秒） */
    private const STALE = 1800;

    // ------------------------------------------------------------------ 始める・続ける

    /**
     * バックアップを始める。$background なら最初の回から裏で進め（すぐ戻る）、そうでなければこの場で最後まで進める。
     *
     * @return array 始めたジョブ
     */
    public static function begin(PZS3B_Config $cfg, string $trigger, bool $background): array
    {
        $j = self::start($cfg, $trigger);
        if ($background) {
            self::kick($j);
        } else {
            self::continue_job($cfg); // コマンドの行なら最後まで、Web なら 1 回分進めて残りは裏で
        }
        return $j;
    }

    /**
     * 管理画面を開いているあいだのひと押し（ブラウザーからの問い合わせのついでに 1 回分進める）。
     * 自分への呼び出しが届かないサーバーでも、見ているあいだは進む。ほかの回が動いていれば何もしない。
     */
    public static function nudge(PZS3B_Config $cfg): void
    {
        $j = self::load($cfg);
        if ($j === null || $cfg->is_locked() || time() - (int) $j['touched'] < 3) {
            return;
        }
        self::continue_job($cfg);
    }

    /**
     * 進んでいるバックアップをやめる（管理画面の「やめる」）。
     *
     * @return string ok / none（ない）/ busy（今その回が動いているので、少し待ってから）
     */
    public static function cancel(PZS3B_Config $cfg): string
    {
        try {
            $lock = $cfg->lock();
        } catch (RuntimeException $e) {
            return 'busy';
        }
        try {
            $j = self::load($cfg);
            if ($j === null) {
                return 'none';
            }
            if (self::is_restore($j)) {
                // データベースを入れ替えたあとは、ファイルの入れ替えまで済ませる（途中でやめると、組み合わせが合わなくなる）
                if (in_array($j['phase'], ['swapfiles', 'done'], true)) {
                    return 'late';
                }
                PZS3B_Restore_Job::fail($cfg, $j, '管理画面でやめました');
                return 'ok';
            }
            self::fail($cfg, $j, '管理画面でやめました', false);
            return 'ok';
        } finally {
            $cfg->unlock($lock);
        }
    }

    /** 進んでいるジョブを続ける。$to_end ならこの場で最後まで、そうでなければ 1 回分進めて、残りは裏で。 */
    public static function continue_job(PZS3B_Config $cfg, bool $to_end = false): string
    {
        if ($to_end || PHP_SAPI === 'cli') {
            do {
                $r = self::step($cfg, 120.0);
            } while ($r === 'more');
            return $r;
        }
        $r = self::step($cfg, self::budget($cfg));
        if ($r === 'more') {
            $j = self::load($cfg);
            if ($j !== null) {
                self::kick($j);
            }
        }
        return $r;
    }

    /** Web から動くときの 1 回分の秒数（PHP の時間の制限より短く）。 */
    public static function budget(PZS3B_Config $cfg): float
    {
        $set = (float) ($cfg->c['step_seconds'] ?? 0);
        if ($set > 0) {
            return $set;
        }
        $max = (int) ini_get('max_execution_time');
        return (float) max(5, $max > 0 ? min(25, $max - 5) : 25);
    }

    /** 次の回を起こす：自分への呼び出し（すぐ）と、それが届かないときのための WordPress の予約（2 分後）。 */
    public static function kick(array $j): void
    {
        if (!function_exists('wp_schedule_single_event')) {
            return;
        }
        wp_unschedule_hook(self::HOOK);
        wp_schedule_single_event(time() + 120, self::HOOK, [(string) $j['id'], (int) $j['steps']]);
        wp_remote_post(admin_url('admin-ajax.php'), [
            'timeout' => 0.01,
            'blocking' => false,
            'sslverify' => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress 本体の名前
            'body' => ['action' => self::AJAX, 'id' => (string) $j['id'], 'token' => (string) $j['token']],
        ]);
    }

    /** 自分への呼び出し（admin-ajax）。ジョブごとの合言葉で確かめる。 */
    public static function ajax(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- ログインのない自分への呼び出しなので、nonce ではなくジョブごとの合言葉で確かめる
        $id = isset($_POST['id']) ? sanitize_text_field(wp_unslash($_POST['id'])) : '';
        $token = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        try {
            $cfg = PZS3B_Config::load(false);
            $j = self::load($cfg);
        } catch (Throwable $e) {
            wp_die('0', '', ['response' => 500]);
        }
        if ($j === null || $id !== (string) $j['id'] || !hash_equals((string) $j['token'], $token)) {
            wp_die('0', '', ['response' => 403]);
        }
        ignore_user_abort(true);
        self::continue_job($cfg);
        wp_die('1');
    }

    /** WordPress の予約から（自分への呼び出しが届かなかったときの続き）。 */
    public static function on_cron(string $id = '', int $n = 0): void
    {
        try {
            $cfg = PZS3B_Config::load(false);
            $j = self::load($cfg);
            if ($j !== null && $j['id'] === $id) {
                self::continue_job($cfg);
            }
        } catch (Throwable $e) {
            // 続きの起こし方の失敗では止めない（次の予約か呼び出しで続く）
        }
    }

    // ------------------------------------------------------------------ 状態

    public static function load(PZS3B_Config $cfg): ?array
    {
        $f = $cfg->base . '/state/job.ser';
        if (!is_file($f)) {
            return null;
        }
        $j = @unserialize((string) file_get_contents($f), ['allowed_classes' => false]); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        return is_array($j) ? $j : null;
    }

    private static function save(PZS3B_Config $cfg, array $j): void
    {
        $f = $cfg->dir('state') . '/job.ser';
        $tmp = $f . '.new';
        if (file_put_contents($tmp, serialize($j), LOCK_EX) === false || !rename($tmp, $f)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename
            throw new RuntimeException('Cannot save the job state.');
        }
        @chmod($f, 0600); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
    }

    private static function clear(PZS3B_Config $cfg): void
    {
        @unlink($cfg->base . '/state/job.ser'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
        if (function_exists('wp_unschedule_hook')) {
            wp_unschedule_hook(self::HOOK);
        }
    }

    // ------------------------------------------------------------------ 始める

    private static function start(PZS3B_Config $cfg, string $trigger): array
    {
        global $wpdb;
        $cfg->require_s3();
        $lock = $cfg->lock(); // 古い作りのバックアップ・復元が動いているときも、ここで止まる
        try {
            $old = self::load($cfg);
            if ($old !== null) {
                if (self::is_restore($old) || time() - (int) $old['touched'] < self::STALE) {
                    throw new RuntimeException('別のバックアップが進んでいます。終わってからやり直してください。');
                }
                self::fail($cfg, $old, '30 分以上進まなかったので、やめました');
            }
            $id = PZS3B_Util::now('Ymd-His');
            $work = PZS3B_Util::mkdir($cfg->dir('work') . "/job-$id");
            $info = PZS3B_Util::site_info($cfg->docroot);
            $j = [
                'id' => $id,
                'trigger' => $trigger,
                'started' => time(),
                'touched' => time(),
                'attempts' => 0,
                'steps' => 0,
                'token' => bin2hex(random_bytes(16)),
                'work' => $work,
                'phase' => 'db',
                'prefix' => $cfg->c['prefix'] . $id . '/',
                'log' => $cfg->dir('logs') . "/backup-$id.log",
                'warnings' => [],
                'cleanup' => [],
                'arts' => [],
                'files' => null,
                'manifest' => [
                    'format' => 'pz-s3-backup/1',
                    'engine' => 'php',
                    'id' => $id,
                    'created' => PZS3B_Util::now('c'),
                    'site' => $info['site'],
                    'docroot' => $cfg->docroot,
                    'plugin_version' => PZS3B_VERSION,
                    'wp_version' => $info['wp_version'],
                    'php_version' => PHP_VERSION,
                    'trigger' => $trigger,
                    'databases' => [],
                    'files' => null,
                    'extras' => [],
                    'excludes' => [],
                    'warnings' => [],
                ],
            ];
            $j['manifest']['excludes'] = self::excludes($cfg, $j);
            // 公開フォルダの外にある wp-content / プラグイン / アップロード（ふつうの構成では空）
            $j['extras'] = $cfg->extra_roots();
            $j['extra'] = null;
            $level = (int) $cfg->c['gzip_level'];
            $j['db'] = PZS3B_Sql::dump_state(self::seg($j, 'db-main.sql.gz', 1), (string) $wpdb->base_prefix, $level) + ['max_raw' => self::PART];
            $j['arts']['db-main.sql.gz'] = self::art($j, 'db-main.sql.gz');
            self::save($cfg, $j);
            $log = new PZS3B_Log($j['log']);
            $log->info("バックアップを始めます（{$id}、PHP の作り）");
            foreach ($j['extras'] as $ex) {
                $log->info(sprintf('公開フォルダの外のフォルダも含めます（%s）: %s', $ex['label'], $ex['path']));
            }
            foreach ($j['warnings'] as $w) {
                $log->warn($w);
            }
            self::status($cfg, $j, 'running');
            return $j;
        } finally {
            $cfg->unlock($lock);
        }
    }

    // ------------------------------------------------------------------ 1 回分

    /**
     * 1 回分進める。
     *
     * @return string done（終わった）/ more（続きがある）/ busy（ほかが動いている）/ none（ジョブがない）/ error
     */
    public static function step(PZS3B_Config $cfg, float $seconds): string
    {
        try {
            $lock = $cfg->lock();
        } catch (RuntimeException $e) {
            return 'busy';
        }
        $j = null;
        try {
            $j = self::load($cfg);
            if ($j === null) {
                return 'none';
            }
            $restore = self::is_restore($j);
            self::remove_files($j['cleanup']);
            $j['cleanup'] = [];
            if ($j['attempts'] > 0 && $restore) {
                PZS3B_Restore_Job::recover($j); // 前の回が途中で落ちていた
            }
            $j['attempts']++;
            if ($j['attempts'] > self::MAX_ATTEMPTS) {
                throw new RuntimeException('同じところで何度も止まったので、やめました（サーバーの時間やメモリの制限を確かめてください）');
            }
            self::save($cfg, $j); // 回数を先に残す（この回が途中で落ちても数えられるように）
            $deadline = microtime(true) + $seconds;
            $log = new PZS3B_Log($j['log']);
            $s3 = $restore ? null : $cfg->s3();
            $j['yield'] = false;
            do {
                if ($restore) {
                    PZS3B_Restore_Job::advance($cfg, $j, $log, $deadline);
                } else {
                    self::advance($cfg, $j, $s3, $log, $deadline);
                }
            } while ($j['phase'] !== 'done' && microtime(true) < $deadline && empty($j['yield']));

            $j['attempts'] = 0;
            $j['touched'] = time();
            $j['steps']++;
            if ($j['phase'] === 'done') {
                if ($restore) {
                    PZS3B_Restore_Job::finish($cfg, $j, $log);
                } else {
                    self::finish($cfg, $j, $log);
                }
                return 'done';
            }
            self::save($cfg, $j);
            self::remove_files($j['cleanup']); // 送った区切り・使い終わったものは、状態を保存してから消す
            if ($restore) {
                PZS3B_Restore_Job::status($cfg, $j, 'running');
            } else {
                self::status($cfg, $j, 'running');
            }
            return 'more';
        } catch (Throwable $e) {
            if ($j !== null) {
                if (self::is_restore($j)) {
                    PZS3B_Restore_Job::fail($cfg, $j, $e->getMessage());
                } else {
                    self::fail($cfg, $j, $e->getMessage());
                }
            }
            return 'error';
        } finally {
            $cfg->unlock($lock);
        }
    }

    /** 戻す・移す・取り消すのジョブか（それ以外はバックアップ）。 */
    public static function is_restore(array $j): bool
    {
        return ($j['kind'] ?? 'backup') === 'restore';
    }

    /** 戻す・移す・取り消すを始める。始めるだけで、続きは裏で（画面からも押す）。 */
    public static function begin_restore(PZS3B_Config $cfg, array $o, bool $background = true): array
    {
        $j = ($o['sub'] ?? '') === 'rollback'
            ? PZS3B_Restore_Job::start_rollback($cfg, $o['point'] ?? null, (string) ($o['trigger'] ?? 'admin'))
            : PZS3B_Restore_Job::start($cfg, $o);
        if ($background) {
            self::kick($j);
        } else {
            self::continue_job($cfg);
        }
        return $j;
    }

    /** 一区切りぶん進める（区切りを 1 つ送る、エンジンを 1 回動かす、次の段階に移る、のどれか）。 */
    private static function advance(PZS3B_Config $cfg, array &$j, PZS3B_S3 $s3, PZS3B_Log $log, float $deadline): void
    {
        switch ($j['phase']) {
            case 'db':
                if (!self::pump($j, $s3, 'db', 'db-main.sql.gz', $deadline)) {
                    return;
                }
                global $wpdb;
                $a = $j['arts']['db-main.sql.gz'];
                $j['manifest']['databases'][] = [
                    'label' => 'main',
                    'rel' => '',
                    'db_name' => defined('DB_NAME') ? DB_NAME : '',
                    'prefix' => (string) $wpdb->base_prefix,
                    'tables' => count($j['db']['tables']),
                    'name' => 'db-main.sql.gz',
                    'size' => $a['size'],
                    'sha256' => $a['sha256'],
                ];
                $log->info(sprintf('データベースを送りました: %d 表、%d 行、%s', count($j['db']['tables']), $j['db']['rows'], PZS3B_Util::size((float) $a['size'])));
                $j['db'] = null;
                $j['files'] = PZS3B_Tar::pack_state($cfg->docroot, self::seg($j, 'files.tar.gz', 1), $j['manifest']['excludes'], (int) $cfg->c['gzip_level'])
                    + ['max_raw' => self::PART];
                $j['arts']['files.tar.gz'] = self::art($j, 'files.tar.gz');
                $j['phase'] = 'files';
                $log->info('ファイルをまとめながら S3 へ送っています: ' . $cfg->docroot);
                return;

            case 'files':
                if (!self::pump($j, $s3, 'files', 'files.tar.gz', $deadline)) {
                    return;
                }
                $a = $j['arts']['files.tar.gz'];
                foreach ($j['files']['warnings'] as $w) {
                    $j['warnings'][] = $w;
                    $log->warn($w);
                }
                $j['manifest']['files'] = ['name' => 'files.tar.gz', 'entries' => $j['files']['count'], 'size' => $a['size'], 'sha256' => $a['sha256'], 'streamed' => true];
                $log->info(sprintf('ファイルを送りました: %d 件、%s', $j['files']['count'], PZS3B_Util::size((float) $a['size'])));
                $j['files'] = null;
                if (!empty($j['extras'])) {
                    self::begin_extra($cfg, $j, 0, $log);
                } else {
                    $j['phase'] = 'manifest';
                }
                return;

            case 'extras':
                $i = (int) $j['extra_i'];
                $ex = $j['extras'][$i];
                $name = 'ext-' . $ex['label'] . '.tar.gz';
                if (!self::pump($j, $s3, 'extra', $name, $deadline)) {
                    return;
                }
                $a = $j['arts'][$name];
                foreach ($j['extra']['warnings'] as $w) {
                    $j['warnings'][] = $w;
                    $log->warn($w);
                }
                $j['manifest']['extras'][] = [
                    'label' => $ex['label'],
                    'path' => $ex['path'],
                    'name' => $name,
                    'entries' => $j['extra']['count'],
                    'size' => $a['size'],
                    'sha256' => $a['sha256'],
                    'streamed' => true,
                ];
                $log->info(sprintf('外のフォルダを送りました（%s）: %d 件、%s', $ex['label'], $j['extra']['count'], PZS3B_Util::size((float) $a['size'])));
                $j['extra'] = null;
                if (isset($j['extras'][$i + 1])) {
                    self::begin_extra($cfg, $j, $i + 1, $log);
                } else {
                    $j['phase'] = 'manifest';
                }
                return;

            case 'manifest':
                $j['manifest']['warnings'] = $j['warnings'];
                $json = (string) wp_json_encode($j['manifest'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $s3->put_string($j['prefix'] . 'manifest.json', $json . "\n", 'application/json');
                $log->info('S3 に保存しました: s3://' . $s3->bucket() . '/' . $j['prefix']);
                $j['phase'] = 'prune';
                return;

            case 'prune':
                $j['pruned'] = [];
                $keep = (int) $cfg->c['keep'];
                if ($keep > 0) {
                    try {
                        $j['pruned'] = (new PZS3B_Backup($cfg))->prune($keep, false, $log, (string) $j['id'], $s3);
                    } catch (PZS3B_S3_Error $e) {
                        $w = $e->status === 403
                            ? '古い世代を消す権限がありません（IAM ポリシーに s3:DeleteObject が要ります）'
                            : '古い世代を消せませんでした: ' . $e->getMessage();
                        $j['warnings'][] = $w;
                        $log->warn($w);
                    } catch (Throwable $e) {
                        $j['warnings'][] = '古い世代を消せませんでした: ' . $e->getMessage();
                        $log->warn('古い世代を消せませんでした: ' . $e->getMessage());
                    }
                }
                $j['phase'] = 'done';
                return;
        }
    }

    /** 公開フォルダの外のフォルダ（$j['extras'][$i]）を、別のアーカイブ ext-<名前>.tar.gz としてまとめ始める。 */
    private static function begin_extra(PZS3B_Config $cfg, array &$j, int $i, PZS3B_Log $log): void
    {
        $ex = $j['extras'][$i];
        $name = 'ext-' . $ex['label'] . '.tar.gz';
        $j['extra'] = PZS3B_Tar::pack_state($ex['path'], self::seg($j, $name, 1), [], (int) $cfg->c['gzip_level'])
            + ['max_raw' => self::PART];
        $j['arts'][$name] = self::art($j, $name);
        $j['extra_i'] = $i;
        $j['phase'] = 'extras';
        $log->info('外のフォルダをまとめながら S3 へ送っています（' . $ex['label'] . '）: ' . $ex['path']);
    }

    /**
     * 一つの出力（db-main.sql.gz・files.tar.gz・ext-*.tar.gz）を進める。送り終わって S3 で確かめられたら true。
     */
    private static function pump(array &$j, PZS3B_S3 $s3, string $ek, string $name, float $deadline): bool
    {
        $a = &$j['arts'][$name];
        if ($a['queue']) {
            self::send_one($j, $a, $s3);
            return false;
        }
        if ($a['closed']) {
            self::finish_art($a, $s3);
            return true;
        }
        $st = &$j[$ek];
        $done = $ek === 'db' ? PZS3B_Sql::dump_step($st, $deadline) : PZS3B_Tar::pack_step($st, $deadline);
        $size = (int) ($st['gz']['raw'] ?? 0);
        if ($done) {
            if ($size > 0) {
                $a['queue'][] = $st['out'];
            } else {
                $j['cleanup'][] = $st['out'];
            }
            $a['closed'] = true;
        } elseif ($size >= self::PART) {
            // 区切りが大きくなったので送る列に入れ、次の区切りに書く
            $a['queue'][] = $st['out'];
            $a['seg']++;
            $st['out'] = self::seg($j, $name, $a['seg']);
            $st['gz'] = [];
        }
        return false;
    }

    /** 区切りを 1 つ送る。全体が 1 区切りなら、そのまま置く。それ以外は分割アップロードの 1 部分にする。 */
    private static function send_one(array &$j, array &$a, PZS3B_S3 $s3): void
    {
        $file = $a['queue'][0];
        $data = file_get_contents($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 区切り（16MB ほど）を 1 つ読む
        if ($data === false) {
            throw new RuntimeException(sprintf('Cannot read %s.', $file));
        }
        $ctx = unserialize($a['hash'], ['allowed_classes' => ['HashContext']]);
        hash_update($ctx, $data);
        if ($a['closed'] && count($a['queue']) === 1 && $a['upload'] === null) {
            $s3->put_string($a['key'], $data, 'application/gzip');
        } else {
            if ($a['upload'] === null) {
                $a['upload'] = $s3->mpu_start($a['key'], 'application/gzip');
            }
            $n = count($a['parts']) + 1;
            $a['parts'][$n] = $s3->mpu_part($a['key'], $a['upload'], $n, $data);
        }
        $a['size'] += strlen($data);
        $a['hash'] = serialize($ctx);
        array_shift($a['queue']);
        $j['cleanup'][] = $file;
    }

    /** 分割アップロードを完了し、S3 の大きさが送った大きさと同じか確かめる。 */
    private static function finish_art(array &$a, PZS3B_S3 $s3): void
    {
        if ($a['upload'] !== null && empty($a['completed'])) {
            try {
                $s3->mpu_complete($a['key'], $a['upload'], $a['parts']);
            } catch (PZS3B_S3_Error $e) {
                // 前の回で完了したが、状態を保存する前に落ちていた場合
                if ($e->s3code !== 'NoSuchUpload') {
                    throw $e;
                }
            }
            $a['completed'] = true;
        }
        $head = $s3->head($a['key']);
        if ($head === null || (int) $head['size'] !== (int) $a['size']) {
            throw new RuntimeException(sprintf('S3 に置いた %s の大きさが合いません（送った %d / S3 %s）', $a['name'], $a['size'], $head['size'] ?? 'なし'));
        }
        $a['sha256'] = hash_final(unserialize($a['hash'], ['allowed_classes' => ['HashContext']]));
    }

    // ------------------------------------------------------------------ 終わり

    private static function finish(PZS3B_Config $cfg, array $j, PZS3B_Log $log): void
    {
        $total = 0;
        foreach ($j['arts'] as $a) {
            $total += (int) $a['size'];
        }
        $log->info(sprintf('終わりました（合計 %s、%d 秒、%d 回に分けて）', PZS3B_Util::size((float) $total), time() - (int) $j['started'], (int) $j['steps']));
        $j['total'] = $total;
        self::status($cfg, $j, $j['warnings'] ? 'warning' : 'ok');
        self::clear($cfg);
        PZS3B_Util::remove_tree($j['work']);
        self::cleanup_logs($cfg);
    }

    /** 失敗：分割アップロードを中止し、作業ファイルを消し、記録と知らせを残す。 */
    private static function fail(PZS3B_Config $cfg, array $j, string $message, bool $notify = true): void
    {
        try {
            $log = new PZS3B_Log($j['log']);
            $log->error($message);
            $s3 = $cfg->s3();
            foreach ($j['arts'] as $a) {
                if (!empty($a['upload']) && empty($a['completed'])) {
                    $s3->mpu_abort($a['key'], $a['upload']);
                }
            }
        } catch (Throwable $e) {
            // 片付けの失敗では止めない
        }
        $j['error'] = $message;
        self::status($cfg, $j, 'error');
        self::clear($cfg);
        try {
            PZS3B_Util::remove_tree($j['work']);
        } catch (Throwable $e) {
            // 残っても次のバックアップには影響しない
        }
        $to = trim((string) $cfg->c['notify']);
        if ($notify && $to !== '') {
            $site = PZS3B_Util::site_info($cfg->docroot)['site'] ?: $cfg->docroot;
            PZS3B_Util::send_mail($to, '[S3バックアップ] 失敗しました: ' . $site,
                "S3 へのバックアップが失敗しました。\n\nサイト: $site\nバックアップ ID: {$j['id']}\n内容: $message\n記録: {$j['log']}\n");
        }
    }

    /** 管理画面に出す状態（status.json の backup）。今までの作りと同じ項目に、進み具合を足す。 */
    private static function status(PZS3B_Config $cfg, array $j, string $result): void
    {
        $size = 0;
        foreach ($j['arts'] as $a) {
            $size += (int) $a['size'];
        }
        $st = [
            'id' => $j['id'],
            'trigger' => $j['trigger'],
            'engine' => 'php',
            'local_only' => false,
            'started' => $j['started'],
            'log' => $j['log'],
            'result' => $result,
            'phase' => $j['phase'],
            'steps' => $j['steps'],
            'size' => $size,
            'where' => 's3://' . $cfg->c['bucket'] . '/' . $j['prefix'],
            'streamed' => true,
        ];
        if ($result !== 'running') {
            $st['finished'] = time();
            $st['warnings'] = array_slice($j['warnings'], 0, 20);
            $st['pruned'] = $j['pruned'] ?? [];
        }
        if ($result === 'error') {
            $st['error'] = $j['error'] ?? '';
        }
        $cfg->write_status('backup', $st);
    }

    // ------------------------------------------------------------------ 道具

    private static function seg(array $j, string $name, int $n): string
    {
        return sprintf('%s/%s.%04d', $j['work'], $name, $n);
    }

    private static function art(array $j, string $name): array
    {
        return [
            'name' => $name,
            'key' => $j['prefix'] . $name,
            'seg' => 1,
            'queue' => [],
            'upload' => null,
            'parts' => [],
            'size' => 0,
            'hash' => serialize(hash_init('sha256')),
            'closed' => false,
        ];
    }

    /**
     * まとめないもの（公開フォルダからの相対パス）。キャッシュなどと設定の除外に加えて、
     * 作業フォルダが公開フォルダの中にあれば（uploads の下の代わりの場所）、それも除く。
     */
    private static function excludes(PZS3B_Config $cfg, array &$j): array
    {
        $ex = [];
        try {
            $installs = PZS3B_Util::find_wp_installs($cfg->docroot);
        } catch (Throwable $e) {
            $installs = [['rel' => '']];
        }
        foreach ($installs as $wp) {
            $b = $wp['rel'] === '' ? '.' : './' . $wp['rel'];
            foreach (['cache', 'updraft', 'upgrade', 'upgrade-temp-backup'] as $d) {
                $ex[] = "$b/wp-content/$d";
            }
            if ($wp['rel'] !== '') {
                $j['warnings'][] = sprintf('%s/ の WordPress のデータベースは含みません（ファイルだけ）。そのサイトにもこのプラグインを入れてください', $wp['rel']);
            }
        }
        foreach ((array) $cfg->c['exclude'] as $e) {
            $e = trim((string) $e);
            if (strpos($e, './') === 0) {
                $e = substr($e, 2);
            }
            $e = trim($e, '/');
            if ($e === '' || strpos($e, '..') !== false) {
                continue;
            }
            $ex[] = './' . $e;
        }
        $root = rtrim($cfg->docroot, '/') . '/';
        if (strpos($cfg->base . '/', $root) === 0) {
            $ex[] = './' . substr($cfg->base, strlen($root));
        }
        return array_values(array_unique($ex));
    }

    /** @param string[] $files */
    private static function remove_files(array $files): void
    {
        foreach ($files as $f) {
            if (is_file($f)) {
                @unlink($f); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
            }
        }
    }

    private static function cleanup_logs(PZS3B_Config $cfg): void
    {
        $limit = time() - max(7, (int) $cfg->c['keep_logs_days']) * 86400;
        foreach (glob($cfg->base . '/logs/*.log') ?: [] as $f) {
            if (filemtime($f) < $limit) {
                @unlink($f); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
            }
        }
    }
}
