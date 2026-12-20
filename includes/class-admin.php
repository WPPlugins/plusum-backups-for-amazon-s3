<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.NonceVerification.Missing -- 受け付けの関数（handle_*）は、どれも最初に guard()（check_admin_referer と manage_options の確認）を通す。進み具合の問い合わせは check_ajax_referer で確かめる
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- $_GET は画面の切り替えとお知らせの種類を選ぶだけで、何も書き換えない
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する

/**
 * 管理画面（ツール → S3 バックアップ）。
 *
 * できること: 状態と一覧を見る、ダウンロード、今すぐバックアップ、この時点に戻す、移転として戻す（別のサイトの
 * バックアップをこのサイトに移す）、復元の取り消し。
 * 戻す・移す・取り消すは、確認の画面でドメイン名を打ち込んだときだけ動く。
 * 実際の処理は、この画面からサーバーの裏で bin/s3backup.php を起動して行う
 * （WordPress の外で動くので、途中でこの画面が使えなくなっても止まらない）。
 * 設定（置き場所・キー・予定）は「設定」の画面か SSH の setup で行い、公開フォルダの外の設定ファイルに書く（キーをデータベースに入れないため）。
 *
 * 画面の言葉は英語で書き、languages/pz-s3-backup-ja.po の訳で日本語にする（版 1.6.0〜）。
 */
final class PZS3B_Admin
{
    private const SLUG = 'plusum-backups-for-amazon-s3';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue_assets']);
        add_action('admin_post_pzs3b_run_now', [self::class, 'handle_run_now']);
        add_action('admin_post_pzs3b_restore', [self::class, 'handle_restore']);
        add_action('admin_post_pzs3b_rollback', [self::class, 'handle_rollback']);
        add_action('admin_post_pzs3b_save_settings', [self::class, 'handle_save_settings']);
        add_action('admin_post_pzs3b_save_keys', [self::class, 'handle_save_keys']);
        add_action('admin_post_pzs3b_save_schedule', [self::class, 'handle_save_schedule']);
        add_action('admin_post_pzs3b_job_cancel', [self::class, 'handle_job_cancel']);
        add_action('wp_ajax_pzs3b_tick', [self::class, 'ajax_tick']);
        // お知らせの種類（?pzs3b=…）は、表示したあと URL から外す（開き直しても同じお知らせが出ないように）
        add_filter('removable_query_args', static function ($args) {
            return array_merge((array) $args, ['pzs3b', 'pzs3b_lost']);
        });
    }

    // ---------------------------------------------------------------- 進んでいるバックアップ

    /**
     * 画面を開いているあいだ、ブラウザーから数秒ごとに呼ばれる: 進み具合を返し、そのついでに 1 回分進める
     * （自分への呼び出しが届かないサーバーでも、見ているあいだは進む）。
     */
    public static function ajax_tick(): void
    {
        check_ajax_referer('pzs3b_tick');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(null, 403);
        }
        try {
            $cfg = PZS3B_Config::load(false);
            $before = PZS3B_Job::load($cfg);
            PZS3B_Job::nudge($cfg);
            $running = PZS3B_Job::load($cfg) !== null;
            $restore = $before !== null && PZS3B_Job::is_restore($before);
            $b = $cfg->read_status()[$restore ? 'restore' : 'backup'] ?? [];
            wp_send_json_success(['running' => $running, 'text' => self::progress_text($b, $restore)]);
        } catch (Throwable $e) {
            wp_send_json_error(['text' => $e->getMessage()]);
        }
    }

    public static function handle_job_cancel(): void
    {
        self::guard('pzs3b_job_cancel');
        try {
            $r = PZS3B_Job::cancel(PZS3B_Config::load(false));
        } catch (Throwable $e) {
            $r = 'config';
        }
        $map = ['ok' => 'cancelled', 'busy' => 'cancel_busy', 'late' => 'cancel_late'];
        self::back($map[$r] ?? 'cancelled');
    }

    /** 進み具合の一行（段階・送った大きさ・回数）。 */
    private static function progress_text(array $b, bool $restore = false): string
    {
        $phases = [
            'db' => _x('Database', 'backup stage', 'plusum-backups-for-amazon-s3'),
            'files' => _x('Files', 'backup stage', 'plusum-backups-for-amazon-s3'),
            'manifest' => _x('Finishing', 'backup stage', 'plusum-backups-for-amazon-s3'),
            'prune' => _x('Finishing', 'backup stage', 'plusum-backups-for-amazon-s3'),
            'done' => _x('Finishing', 'backup stage', 'plusum-backups-for-amazon-s3'),
            'fetch' => _x('Downloading from S3', 'restore stage', 'plusum-backups-for-amazon-s3'),
            'extract' => _x('Extracting the files', 'restore stage', 'plusum-backups-for-amazon-s3'),
            'mprep' => _x('Preparing the move', 'restore stage', 'plusum-backups-for-amazon-s3'),
            'rbdump' => _x('Saving the current database (for undo)', 'restore stage', 'plusum-backups-for-amazon-s3'),
            'import' => _x('Loading the database (the site keeps running)', 'restore stage', 'plusum-backups-for-amazon-s3'),
            'replace' => _x('Replacing URLs and paths', 'restore stage', 'plusum-backups-for-amazon-s3'),
            'fix' => _x('Switching', 'restore stage', 'plusum-backups-for-amazon-s3'),
            'swapdb' => _x('Switching', 'restore stage', 'plusum-backups-for-amazon-s3'),
            'swapfiles' => _x('Switching', 'restore stage', 'plusum-backups-for-amazon-s3'),
        ];
        $phase = $phases[(string) ($b['phase'] ?? '')] ?? (string) ($b['phase'] ?? '');
        if ($restore) {
            /* translators: 1: current stage, 2: number of steps */
            return sprintf(__('Stage: %1$s / Steps: %2$d', 'plusum-backups-for-amazon-s3'), $phase, (int) ($b['steps'] ?? 0));
        }
        /* translators: 1: current stage such as Files, 2: size sent so far, 3: number of steps */
        return sprintf(__('Stage: %1$s / Sent: %2$s / Steps: %3$d', 'plusum-backups-for-amazon-s3'), $phase, PZS3B_Util::size((float) ($b['size'] ?? 0)), (int) ($b['steps'] ?? 0));
    }

    /** 進まないまま、この秒数がたったら「止まっているようです」と出す。 */
    private const STALL_SECONDS = 300;

    /**
     * 進んでいるバックアップ・復元の欄。画面の上に貼り付けて、下を見ているあいだも見えるようにする。
     * ブラウザーから数秒ごとに問い合わせて表示を更新し、終わったら「終わりました」のお知らせを付けて画面を開き直す。
     * 長く進まないときは、そのことを出す（「やめる」はいつでも出す）。
     */
    private static function section_job(PZS3B_Config $cfg, array $job): void
    {
        $restore = PZS3B_Job::is_restore($job);
        $lost = !empty($_GET['pzs3b_lost']); // 「開き直す」を押したあとか（表示の選択だけに使う）
        $b = $cfg->read_status()[$restore ? 'restore' : 'backup'] ?? [];
        $idle = time() - (int) ($job['touched'] ?? time());
        echo '<div id="pzs3b-job" class="notice notice-info" style="position:sticky;top:var(--wp-admin--admin-bar--height,32px);z-index:99;max-width:870px;box-shadow:0 2px 8px rgba(0,0,0,.15)">';
        if (!$restore) {
            /* translators: %s: backup ID */
            $title = sprintf(__('Backup in progress (%s).', 'plusum-backups-for-amazon-s3'), (string) $job['id']);
        } elseif ($job['sub'] === 'migrate') {
            /* translators: %s: backup ID */
            $title = sprintf(__('Migration in progress (moving the backup %s to this site).', 'plusum-backups-for-amazon-s3'), (string) $job['source']);
        } elseif ($job['sub'] === 'rollback') {
            $title = __('Undoing the restore is in progress.', 'plusum-backups-for-amazon-s3');
        } else {
            /* translators: %s: backup ID */
            $title = sprintf(__('Restore in progress (going back to the backup %s).', 'plusum-backups-for-amazon-s3'), (string) $job['source']);
        }
        printf(
            '<p style="font-size:14px"><span class="spinner is-active" style="float:none;margin:-3px 8px 0 0;vertical-align:middle"></span><strong>%s</strong></p>',
            esc_html($title)
        );
        printf(
            '<p id="pzs3b-progress" data-nonce="%s" data-done="%s" data-lost="%s" data-reopened="%s">%s</p>',
            esc_attr(wp_create_nonce('pzs3b_tick')),
            esc_url(self::url(['pzs3b' => $restore ? 'restore_done' : 'backup_done'])),
            esc_url(self::url(['pzs3b' => $restore ? 'restore_done' : 'backup_done', 'pzs3b_lost' => 1])),
            $lost ? '1' : '0',
            esc_html(self::progress_text($b, $restore))
        );
        echo '<p class="description">' . esc_html($restore
            ? __('While this screen is open, it is updated every few seconds and the work also moves forward from here. When it finishes, this screen is opened again with a notice at the top. You can close this screen; it continues in the background. When it finishes, you may need to log in again.', 'plusum-backups-for-amazon-s3')
            : __('While this screen is open, it is updated every few seconds and the backup also moves forward from here. When it finishes, this screen is opened again with a notice at the top. You can close this screen; it continues in the background.', 'plusum-backups-for-amazon-s3')) . '</p>';
        if ($idle > self::STALL_SECONDS) {
            /* translators: %d: minutes since the backup last moved forward */
            echo '<p><strong>' . esc_html(sprintf(__('It has not moved forward for %d minutes. It may have stopped.', 'plusum-backups-for-amazon-s3'), intdiv($idle, 60))) . '</strong></p>';
        }
        // 進み具合が読めなくなったとき（データベースが入れ替わってログインが切れたときなど）に出す
        printf(
            '<p id="pzs3b-lost" style="display:none"><strong>%s</strong> <a class="button button-small" href="%s">%s</a></p>',
            esc_html__('The progress could not be read. The login may have expired because the database was switched, or the connection was interrupted. Open this screen again to see the result.', 'plusum-backups-for-amazon-s3'),
            esc_url(self::url(['pzs3b' => $restore ? 'restore_done' : 'backup_done'])),
            esc_html__('Open again', 'plusum-backups-for-amazon-s3')
        );
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:4px 0 8px">';
        wp_nonce_field('pzs3b_job_cancel');
        echo '<input type="hidden" name="action" value="pzs3b_job_cancel">';
        submit_button($restore ? __('Stop', 'plusum-backups-for-amazon-s3') : __('Stop this backup', 'plusum-backups-for-amazon-s3'), 'secondary small', 'submit', false);
        echo '</form></div>';
        // 進み具合の問い合わせ（数秒ごと）と「開き直す」の制御は assets/admin.js が #pzs3b-progress の data-* を読んで行う。
    }

    /**
     * 「最後のバックアップ」「最後の復元」の結果の欄（文字と色）。
     * 「実行中」は、本当に進んでいるか（止まっているようか、途中で止まったか）を、進んでいるジョブから見分ける。
     *
     * @param array      $st      status.json の backup か restore
     * @param array|null $job     進んでいるジョブ（なければ null）
     * @param bool       $restore 復元の欄なら true
     * @return array{0:string,1:string} 文字と色
     */
    private static function result_label(array $st, ?array $job, bool $restore): array
    {
        $res = (string) ($st['result'] ?? '');
        if ($res === 'ok') {
            return [__('Succeeded', 'plusum-backups-for-amazon-s3'), '#007017'];
        }
        if ($res === 'warning') {
            return [__('Succeeded (with warnings)', 'plusum-backups-for-amazon-s3'), '#996800'];
        }
        if ($res === 'error') {
            return [__('Failed', 'plusum-backups-for-amazon-s3'), '#b32d2e'];
        }
        if ($res !== 'running') {
            return [__('Incomplete (still running, or it stopped)', 'plusum-backups-for-amazon-s3'), '#996800'];
        }
        if ($job === null || PZS3B_Job::is_restore($job) !== $restore) {
            return [__('Stopped midway', 'plusum-backups-for-amazon-s3'), '#b32d2e'];
        }
        $idle = time() - (int) ($job['touched'] ?? time());
        if ($idle > self::STALL_SECONDS) {
            /* translators: %d: minutes without progress */
            return [sprintf(__('Seems to have stopped (no progress for %d minutes)', 'plusum-backups-for-amazon-s3'), intdiv($idle, 60)), '#996800'];
        }
        return [__('In progress', 'plusum-backups-for-amazon-s3'), '#2271b1'];
    }

    /**
     * 終わったあと（画面が開き直されたとき）のお知らせ。目立つように、いちばん上に大きめの字で出す。
     * 結果は status.json から読む（まだ進んでいれば何も出さない。上の欄に進み具合が出る）。
     */
    private static function done_notice(PZS3B_Config $cfg, string $key): void
    {
        $restore = $key === 'restore_done';
        $st = $cfg->read_status()[$restore ? 'restore' : 'backup'] ?? null;
        $res = (string) ($st['result'] ?? '');
        if (!$st || !in_array($res, ['ok', 'warning', 'error'], true)) {
            return;
        }
        $lines = [];
        if ($restore) {
            $kind = (string) ($st['kind'] ?? 'restore');
            if ($res === 'error') {
                $type = 'error';
                $title = $kind === 'rollback' ? __('Undoing the restore failed.', 'plusum-backups-for-amazon-s3')
                    : ($kind === 'migrate' ? __('The migration failed.', 'plusum-backups-for-amazon-s3') : __('The restore failed.', 'plusum-backups-for-amazon-s3'));
                $lines[] = (string) ($st['error'] ?? '');
                $lines[] = __('See "Last restore" and "Latest log" below for details.', 'plusum-backups-for-amazon-s3');
            } else {
                $type = 'success';
                $undo = __('If something is wrong, you can go back to the state just before the restore with "Undo the restore…" below.', 'plusum-backups-for-amazon-s3');
                if ($kind === 'rollback') {
                    $title = __('Undoing the restore has finished.', 'plusum-backups-for-amazon-s3');
                    $lines[] = __('The site is back to the state just before the restore. Please check how the site looks.', 'plusum-backups-for-amazon-s3');
                } elseif ($kind === 'migrate') {
                    $title = __('The migration has finished.', 'plusum-backups-for-amazon-s3');
                    $lines[] = __('Please check how the site looks.', 'plusum-backups-for-amazon-s3');
                    $lines[] = $undo;
                } else {
                    $title = __('The restore has finished.', 'plusum-backups-for-amazon-s3');
                    $when = !empty($st['source_time']) ? PZS3B_Util::fmt_time((int) $st['source_time']) : '';
                    $lines[] = $when !== ''
                        /* translators: 1: date and time of the backup, 2: backup ID */
                        ? sprintf(__('The site is back to the state as of %1$s (backup %2$s). Please check how the site looks.', 'plusum-backups-for-amazon-s3'), $when, (string) ($st['source'] ?? ''))
                        : __('Please check how the site looks.', 'plusum-backups-for-amazon-s3');
                    $lines[] = $undo;
                }
            }
        } elseif ($res === 'error') {
            $type = 'error';
            $title = __('The backup failed.', 'plusum-backups-for-amazon-s3');
            $lines[] = (string) ($st['error'] ?? '');
        } else {
            $type = $res === 'warning' ? 'warning' : 'success';
            /* translators: %s: backup ID */
            $title = sprintf($res === 'warning' ? __('The backup has finished with warnings (%s).', 'plusum-backups-for-amazon-s3') : __('The backup has finished (%s).', 'plusum-backups-for-amazon-s3'), (string) ($st['id'] ?? ''));
            if (!empty($st['where'])) {
                /* translators: %s: s3://bucket/prefix/id/ */
                $lines[] = sprintf(__('Saved in %s.', 'plusum-backups-for-amazon-s3'), (string) $st['where']);
            }
        }
        printf('<div class="notice notice-%s is-dismissible" style="border-left-width:6px"><p style="font-size:15px"><strong>%s</strong></p>', esc_attr($type), esc_html($title));
        foreach (array_filter($lines) as $l) {
            printf('<p>%s</p>', esc_html($l));
        }
        echo '</div>';
    }

    // ---------------------------------------------------------------- 設定の保存

    public static function handle_save_settings(): void
    {
        self::guard('pzs3b_save_settings');
        $in = wp_unslash($_POST);
        $r = PZS3B_Settings::validate(is_array($in) ? $in : []);
        if ($r['errors']) {
            self::flash('error', __('Not saved.', 'plusum-backups-for-amazon-s3'), $r['errors']);
            self::back_to('settings');
        }
        try {
            $cfg = PZS3B_Config::load(false);
            $before = [(string) $cfg->c['bucket'], (string) $cfg->c['prefix']];
            $cfg->save($r['values'], true);
            $notes = [];
            if ($r['values']['key_policy'] === 'restricted' && (string) $cfg->c['access_key'] !== '') {
                $ks = PZS3B_Settings::key_scope((string) $cfg->c['region'], (string) $cfg->c['access_key'], (string) $cfg->c['secret_key']);
                if (in_array($ks['scope'], ['admin', 's3all', 'root'], true)) {
                    /* translators: %s: permission scope of the current key */
                    $notes[] = sprintf(__('You chose to accept only secure keys, but the current key\'s permission scope is "%s". Backups keep running with the current key, so please replace it with a dedicated key.', 'plusum-backups-for-amazon-s3'), PZS3B_Settings::scope_label($ks['scope']));
                }
            }
            if ($before[0] !== '' && $before !== [$r['values']['bucket'], $r['values']['prefix']]) {
                $notes[] = __('The backup location was changed. Backups in the previous location no longer appear in the list on this screen (you can see them with "Move from a backup in another location").', 'plusum-backups-for-amazon-s3');
            }
            self::flash('success', __('Settings saved.', 'plusum-backups-for-amazon-s3'), $notes);
        } catch (Throwable $e) {
            self::flash('error', __('Could not save.', 'plusum-backups-for-amazon-s3'), [$e->getMessage()]);
        }
        self::back_to('settings');
    }

    public static function handle_save_keys(): void
    {
        self::guard('pzs3b_save_keys');
        if (!is_ssl()) {
            self::flash('error', __('Keys can only be saved from a page opened over https.', 'plusum-backups-for-amazon-s3'), []);
            self::back_to('settings');
        }
        $ak = sanitize_text_field(wp_unslash($_POST['access_key'] ?? ''));
        $sk = trim(sanitize_text_field(wp_unslash($_POST['secret_key'] ?? ''))); // AWS のキーの文字（英数字と + /）は変わらない。画面にも記録にも出さない
        try {
            $cfg = PZS3B_Config::load(false);
            $r = PZS3B_Settings::save_keys($cfg, $ak, $sk);
        } catch (Throwable $e) {
            $r = ['ok' => false, 'errors' => [$e->getMessage()], 'warnings' => [], 'arn' => null];
        }
        if ($r['ok']) {
            $lines = array_merge([
                /* translators: %s: ARN of the key owner */
                sprintf(__('Key owner: %s', 'plusum-backups-for-amazon-s3'), $r['arn'] ?? __('(could not be confirmed)', 'plusum-backups-for-amazon-s3')),
                /* translators: %s: permission scope of the key */
                sprintf(__('Permission scope: %s', 'plusum-backups-for-amazon-s3'), PZS3B_Settings::scope_label((string) ($r['scope'] ?? 'unknown'))),
                __('Listing, writing and reading all worked.', 'plusum-backups-for-amazon-s3'),
            ], $r['warnings']);
            self::flash($r['warnings'] ? 'warning' : 'success', __('Key saved (in this site\'s settings file; it is not shown on screen).', 'plusum-backups-for-amazon-s3'), $lines);
        } else {
            /* translators: %s: ARN of the key owner */
            self::flash('error', __('Key not saved.', 'plusum-backups-for-amazon-s3'), array_merge($r['errors'], $r['arn'] ? [sprintf(__('Key owner: %s', 'plusum-backups-for-amazon-s3'), $r['arn'])] : []));
        }
        self::back_to('settings');
    }

    public static function handle_save_schedule(): void
    {
        self::guard('pzs3b_save_schedule');
        $in = wp_unslash($_POST);
        $v = PZS3B_Schedule::validate(is_array($in) ? $in : []);
        if ($v['errors']) {
            self::flash('error', __('Not saved.', 'plusum-backups-for-amazon-s3'), $v['errors']);
            self::back_to('settings');
        }
        try {
            $cfg = PZS3B_Config::load(false);
            if ($v['values']['mode'] !== 'off' && !$cfg->s3_ready()) {
                self::flash('error', __('Save the S3 location and key first.', 'plusum-backups-for-amazon-s3'), []);
                self::back_to('settings');
            }
            $r = PZS3B_Schedule::save($cfg, $v['values']);
            $lines = $r['notes'];
            self::flash($r['ok'] ? 'success' : 'error',
                /* translators: %s: the saved schedule */
                $r['ok'] ? sprintf(__('Schedule saved: %s', 'plusum-backups-for-amazon-s3'), PZS3B_Schedule::describe($v['values'])) : __('Could not apply the schedule.', 'plusum-backups-for-amazon-s3'),
                array_merge($lines, $r['errors']));
        } catch (Throwable $e) {
            self::flash('error', __('Could not save.', 'plusum-backups-for-amazon-s3'), [$e->getMessage()]);
        }
        self::back_to('settings');
    }

    /** 次に開いた画面に出すお知らせ（このユーザーだけ、1 分間） */
    private static function flash(string $type, string $title, array $lines): void
    {
        set_transient('pzs3b_flash_' . get_current_user_id(), ['type' => $type, 'title' => $title, 'lines' => array_values($lines)], 60);
    }

    private static function show_flash(): void
    {
        $k = 'pzs3b_flash_' . get_current_user_id();
        $f = get_transient($k);
        if (!is_array($f)) {
            return;
        }
        delete_transient($k);
        printf('<div class="notice notice-%s"><p><strong>%s</strong></p>', esc_attr((string) $f['type']), esc_html((string) $f['title']));
        if (!empty($f['lines'])) {
            echo '<ul style="list-style:disc;margin-left:20px">';
            foreach ((array) $f['lines'] as $l) {
                printf('<li>%s</li>', esc_html((string) $l));
            }
            echo '</ul>';
        }
        echo '</div>';
    }

    /** @return never */
    private static function back_to(string $view): void
    {
        wp_safe_redirect(self::url(['view' => $view]));
        exit;
    }

    public static function menu(): void
    {
        add_management_page(__('S3 Backup', 'plusum-backups-for-amazon-s3'), __('S3 Backup', 'plusum-backups-for-amazon-s3'), 'manage_options', self::SLUG, [self::class, 'page']);
    }

    /** このプラグインの画面だけで管理画面用のスクリプトを読み込む。 */
    public static function enqueue_assets(string $hook): void
    {
        if ($hook !== 'tools_page_' . self::SLUG) {
            return;
        }
        wp_enqueue_script('pzs3b-admin', plugins_url('assets/admin.js', PZS3B_DIR . '/pz-s3-backup.php'), [], PZS3B_VERSION, true);
    }

    // ---------------------------------------------------------------- 受け付け

    public static function handle_run_now(): void
    {
        self::guard('pzs3b_run_now');
        try {
            $cfg = PZS3B_Config::load(true);
        } catch (Throwable $e) {
            self::back('config');
        }
        if ($cfg->is_locked() || PZS3B_Job::load($cfg) !== null) {
            self::back('busy');
        }
        try {
            PZS3B_Job::begin($cfg, 'manual', true); // 始めるだけ。続きは裏で（この画面からも押す）
        } catch (Throwable $e) {
            self::flash('error', __('Could not start the backup.', 'plusum-backups-for-amazon-s3'), [$e->getMessage()]);
            self::back('');
        }
        self::back('job_started');
    }

    public static function handle_restore(): void
    {
        self::guard('pzs3b_restore');
        $id = sanitize_text_field(wp_unslash($_POST['id'] ?? ''));
        $mode = sanitize_key(wp_unslash($_POST['mode'] ?? 'all'));
        try {
            $from = self::from_param(sanitize_text_field(wp_unslash($_POST['from'] ?? '')));
        } catch (Throwable $e) {
            self::back('badreq');
        }
        if (!preg_match('/^\d{8}-\d{6}$/', $id) || !in_array($mode, ['all', 'db', 'files', 'migrate'], true)
            || ($from !== null && $mode !== 'migrate')) {
            self::back('badreq');
        }
        if (!self::domain_ok()) {
            self::back('mismatch', ['view' => 'restore', 'id' => $id] + ($from !== null ? ['from' => $from] : []));
        }
        if ($mode === 'migrate') {
            self::back(self::start_restore([
                'sub' => 'migrate', 'id' => $id, 'from' => $from, 'url' => self::new_url(),
                'noindex' => !empty($_POST['noindex']), 'trigger' => 'admin',
            ], 'migrate_started'));
        }
        self::back(self::start_restore(['sub' => 'restore', 'id' => $id, 'only' => $mode, 'trigger' => 'admin'], 'restore_started'));
    }

    /** 戻す・移す・取り消すを、小分けに進める作りで始める。お知らせの種類を返す（始められなければ理由を出す）。 */
    private static function start_restore(array $o, string $ok): string
    {
        try {
            $cfg = PZS3B_Config::load(false);
        } catch (Throwable $e) {
            return 'config';
        }
        if ($cfg->is_locked() || PZS3B_Job::load($cfg) !== null) {
            return 'busy';
        }
        try {
            PZS3B_Job::begin_restore($cfg, $o, true);
        } catch (Throwable $e) {
            self::flash('error', __('Could not start.', 'plusum-backups-for-amazon-s3'), [$e->getMessage()]);
            return '';
        }
        return $ok;
    }

    /** 画面から渡されたバックアップの置き場所（s3://バケット/プレフィックス/）。空なら null、正しくなければ例外。 */
    private static function from_param(string $raw): ?string
    {
        $s = trim($raw);
        if ($s === '') {
            return null;
        }
        if (strpos($s, 's3://') !== 0) {
            $s = 's3://' . ltrim($s, '/');
        }
        [$bucket, $prefix] = PZS3B_Restore::parse_from($s);
        return "s3://{$bucket}/{$prefix}";
    }

    /** 移転先として使う、このサイトの URL（https で開いているのに http で入っていれば https にする） */
    private static function new_url(): string
    {
        $home = untrailingslashit(home_url());
        if (is_ssl() && strpos($home, 'http://') === 0) {
            $home = 'https://' . substr($home, 7);
        }
        return $home;
    }

    public static function handle_rollback(): void
    {
        self::guard('pzs3b_rollback');
        $point = sanitize_text_field(wp_unslash($_POST['point'] ?? ''));
        if (!preg_match('/^\d{8}-\d{6}$/', $point)) {
            self::back('badreq');
        }
        if (!self::domain_ok()) {
            self::back('mismatch', ['view' => 'rollback', 'point' => $point]);
        }
        self::back(self::start_restore(['sub' => 'rollback', 'point' => $point, 'trigger' => 'admin'], 'rollback_started'));
    }

    private static function guard(string $action): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission.', 'plusum-backups-for-amazon-s3'), 403);
        }
        check_admin_referer($action);
    }

    private static function domain(): string
    {
        return strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
    }

    private static function domain_ok(): bool
    {
        $typed = strtolower(trim(sanitize_text_field(wp_unslash($_POST['confirm_domain'] ?? ''))));
        return $typed !== '' && $typed === self::domain();
    }

    /** @return never */
    private static function back(string $msg, array $extra = []): void
    {
        wp_safe_redirect(add_query_arg(array_merge(['page' => self::SLUG, 'pzs3b' => $msg], $extra), admin_url('tools.php')));
        exit;
    }

    private static function url(array $args = []): string
    {
        return add_query_arg(array_merge(['page' => self::SLUG], $args), admin_url('tools.php'));
    }

    /** バックアップの種類の名前 */
    private static function type_label(string $type): string
    {
        return $type === 'own' ? __('This plugin', 'plusum-backups-for-amazon-s3') : $type;
    }

    /** 並べるときの区切り（日本語では「、」） */
    private static function join(array $items): string
    {
        return implode(_x(', ', 'list separator', 'plusum-backups-for-amazon-s3'), $items);
    }

    /** 名前や数字のあとに付けるかっこ（日本語では全角の「（）」） */
    private static function paren(string $s): string
    {
        /* translators: %s: a value shown in parentheses after a name or number */
        return sprintf(_x(' (%s)', 'value in parentheses', 'plusum-backups-for-amazon-s3'), $s);
    }

    // ---------------------------------------------------------------- 画面

    public static function page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        echo '<div class="wrap"><h1>' . esc_html__('S3 Backup', 'plusum-backups-for-amazon-s3') . '</h1>';

        $notices = [
            'job_started' => ['success', __('The backup has started. You can follow its progress below.', 'plusum-backups-for-amazon-s3')],
            'cancelled' => ['success', __('It was stopped.', 'plusum-backups-for-amazon-s3')],
            'cancel_busy' => ['warning', __('It is working on a step right now. Wait a few seconds and try again.', 'plusum-backups-for-amazon-s3')],
            'cancel_late' => ['warning', __('The database has already been switched, so it cannot be stopped now. It will finish in a moment.', 'plusum-backups-for-amazon-s3')],
            'restore_started' => ['success', __('The restore has started. You can follow its progress below. The site keeps running until the final switch. You may need to log in again when it finishes.', 'plusum-backups-for-amazon-s3')],
            'rollback_started' => ['success', __('Undoing the restore has started. You can follow its progress below. You may need to log in again when it finishes.', 'plusum-backups-for-amazon-s3')],
            'migrate_started' => ['success', __('The migration has started. You can follow its progress below. When it finishes, you need to log in again with the user name and password of the original site (the login page address also becomes that of the original site). After logging in again, you can see the result in "Last restore" on this screen.', 'plusum-backups-for-amazon-s3')],
            'busy' => ['warning', __('A backup or restore is running now. Try again after it finishes.', 'plusum-backups-for-amazon-s3')],
            'mismatch' => ['error', __('The domain name did not match, so nothing was done.', 'plusum-backups-for-amazon-s3')],
            'badreq' => ['error', __('The request was not valid, so nothing was done.', 'plusum-backups-for-amazon-s3')],
            'config' => ['error', __('It cannot start because the settings file is incomplete.', 'plusum-backups-for-amazon-s3')],
        ];
        // 画面の切り替えとお知らせの種類（どちらも表示を選ぶだけで、何も書き換えない）
        $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 表示を切り替えるだけ
        $tabs = ['' => __('Status and backups', 'plusum-backups-for-amazon-s3'), 'settings' => __('Settings', 'plusum-backups-for-amazon-s3'), 'check' => __('Server check', 'plusum-backups-for-amazon-s3')];
        echo '<nav class="nav-tab-wrapper" style="margin-bottom:12px">';
        foreach ($tabs as $v => $label) {
            $active = $v === $view || ($v === '' && !isset($tabs[$view]));
            printf('<a href="%s" class="nav-tab%s">%s</a>', esc_url(self::url($v === '' ? [] : ['view' => $v])), $active ? ' nav-tab-active' : '', esc_html($label));
        }
        echo '</nav>';

        $key = isset($_GET['pzs3b']) ? sanitize_key(wp_unslash($_GET['pzs3b'])) : '';
        if (isset($notices[$key])) {
            printf('<div class="notice notice-%s"><p>%s</p></div>', esc_attr($notices[$key][0]), esc_html($notices[$key][1]));
        }
        self::show_flash();

        // 確かめた範囲より新しい WordPress・PHP のときは、どの画面でも上に知らせる（詳しくは「動作の確認」）
        $beyond = PZS3B_Check::beyond_tested();
        if ($beyond && $view !== 'check') {
            printf(
                '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
                /* translators: 1: plugin version, 2: tested WordPress and PHP versions, 3: versions on this site */
                esc_html(sprintf(__('This version (%1$s) has been tested up to %2$s. This site runs %3$s. A newer version is recommended.', 'plusum-backups-for-amazon-s3'),
                    PZS3B_VERSION, PZS3B_Check::tested_label(), implode(_x(' and ', 'between WordPress and PHP versions', 'plusum-backups-for-amazon-s3'), $beyond))),
                esc_url(self::url(['view' => 'check'])),
                esc_html__('Server check', 'plusum-backups-for-amazon-s3')
            );
        }

        try {
            $cfg = PZS3B_Config::load(false);
        } catch (Throwable $e) {
            printf('<div class="notice notice-error"><p>%s</p></div></div>', esc_html($e->getMessage()));
            return;
        }
        $job = PZS3B_Job::load($cfg);
        $running = $cfg->is_locked() || $job !== null;
        if (in_array($key, ['restore_done', 'backup_done'], true)) {
            self::done_notice($cfg, $key);
        }
        if ($view === 'settings') {
            self::view_settings($cfg);
            echo '</div>';
            return;
        }
        if ($view === 'check') {
            self::view_check($cfg);
            echo '</div>';
            return;
        }
        $from = null;
        try {
            $from = self::from_param(sanitize_text_field(wp_unslash($_GET['from'] ?? '')));
        } catch (Throwable $e) {
            printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($e->getMessage()));
            $view = '';
        }
        if ($view === 'restore' && !$running) {
            self::view_restore($cfg, sanitize_text_field(wp_unslash($_GET['id'] ?? '')), $from);
            echo '</div>';
            return;
        }
        if ($view === 'source' && $from !== null && !$running) {
            printf('<p><a href="%s">%s</a></p>', esc_url(self::url()), esc_html__('← Back', 'plusum-backups-for-amazon-s3'));
            self::section_list(PZS3B_Restore::source_config($cfg, $from), false, $from);
            echo '</div>';
            return;
        }
        if ($view === 'rollback' && !$running) {
            self::view_rollback($cfg, sanitize_text_field(wp_unslash($_GET['point'] ?? '')));
            echo '</div>';
            return;
        }

        if ($job !== null) {
            self::section_job($cfg, $job);
        } elseif ($running) {
            printf(
                '<div class="notice notice-info"><p><strong>%s</strong>%s</p></div>',
                esc_html__('A backup or restore is running now.', 'plusum-backups-for-amazon-s3'),
                esc_html__(' Buttons are hidden until it finishes. You can follow its progress in "Latest log" below.', 'plusum-backups-for-amazon-s3')
            );
        }
        // S3 の一覧は 1 回だけ取り寄せ、上のまとめと下の一覧の両方に使う
        $sets = null;
        $sets_error = null;
        if ($cfg->s3_ready()) {
            try {
                $sets = PZS3B_Catalog::s3_sets($cfg, $cfg->s3());
            } catch (Throwable $e) {
                $sets_error = $e;
            }
        }
        // ふだんの点検がひと目で済むよう、いちばん上に「最新のバックアップは無事か」をまとめる
        self::section_summary($cfg, $sets, $job);
        self::section_last($cfg, $running, $job);
        self::section_restore_status($cfg, $running, $job);
        if ($cfg->s3_ready()) {
            self::section_list($cfg, $running, null, $sets, $sets_error);
        }
        self::section_settings($cfg);
        if (!$running && (string) $cfg->c['access_key'] !== '') {
            self::section_other_source();
        }
        self::section_howto($cfg);
        self::section_log($cfg);
        echo '</div>';
    }

    /**
     * 戻す・移すの確認の画面。
     * バックアップのサイト（URL か公開フォルダの場所）がこのサイトと違えば、「移転として戻す」を勧める。
     * $from があるとき（ほかの置き場所のバックアップ）は、移転だけを選べる。
     */
    private static function view_restore(PZS3B_Config $cfg, string $id, ?string $from = null): void
    {
        printf('<p><a href="%s">%s</a></p>', esc_url($from !== null ? self::url(['view' => 'source', 'from' => $from]) : self::url()), esc_html__('← Back to the list', 'plusum-backups-for-amazon-s3'));
        $src = PZS3B_Restore::source_config($cfg, $from);
        if (!$src->s3_ready()) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('Backups cannot be read because S3 is not set up (no key).', 'plusum-backups-for-amazon-s3') . '</p></div>';
            return;
        }
        $set = null;
        $man = null;
        try {
            foreach (PZS3B_Catalog::s3_sets($src) as $s) {
                if ($s['id'] === $id) {
                    $set = $s;
                    break;
                }
            }
            if ($set && $set['complete']) {
                $man = PZS3B_Restore::fetch_manifest($src, $set);
            }
        } catch (Throwable $e) {
            printf('<div class="notice notice-error inline"><p>%s</p></div>', esc_html($e->getMessage()));
            return;
        }
        if (!$set || !$set['complete']) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('This backup was not found or did not finish, so it cannot be used.', 'plusum-backups-for-amazon-s3') . '</p></div>';
            return;
        }
        $when = PZS3B_Util::fmt_time((int) $set['time']);
        $new_url = self::new_url();
        $plan = null;
        $suggest = false;
        if ($man !== null) {
            $plan = PZS3B_Restore::plan_migration($cfg, $src, $man, PZS3B_Restore::installs($cfg->docroot), $new_url);
            $suggest = $from !== null
                || strcasecmp((string) wp_parse_url((string) ($man['site'] ?? ''), PHP_URL_HOST), (string) wp_parse_url($new_url, PHP_URL_HOST)) !== 0
                || rtrim((string) ($man['docroot'] ?? ''), '/') !== $cfg->docroot;
        }
        $can_migrate = $plan !== null && !$plan['errors'] && !$plan['cautions'];

        echo '<h2>' . esc_html($suggest ? __('Move the site in this backup to this site', 'plusum-backups-for-amazon-s3') : __('Restore to this point', 'plusum-backups-for-amazon-s3')) . '</h2>';
        echo '<table class="widefat striped" style="max-width:900px"><tbody>';
        printf('<tr><th style="width:200px">%s</th><td><strong>%s</strong></td></tr>', esc_html__('Backup time', 'plusum-backups-for-amazon-s3'), esc_html($when));
        printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Type', 'plusum-backups-for-amazon-s3'), esc_html(self::type_label($set['type'])));
        printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Size', 'plusum-backups-for-amazon-s3'), esc_html(PZS3B_Util::size((float) $set['size'])));
        if ($from !== null) {
            printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Location', 'plusum-backups-for-amazon-s3'), esc_html($from));
        }
        if ($man !== null) {
            printf('<tr><th>%s</th><td>%s<br><span class="description">%s</span></td></tr>', esc_html__('Site in the backup', 'plusum-backups-for-amazon-s3'), esc_html((string) ($man['site'] ?? '')), esc_html((string) ($man['docroot'] ?? '')));
            printf('<tr><th>%s</th><td>%s<br><span class="description">%s</span></td></tr>', esc_html__('This site', 'plusum-backups-for-amazon-s3'), esc_html($new_url), esc_html($cfg->docroot));
        }
        echo '</tbody></table>';

        // 注意の箱。勧めないほうの戻し方の説明は折りたたむ
        $box = static function (string $type, string $title, array $items, bool $folded = false): void {
            if (!$items) {
                return;
            }
            printf('<div class="notice notice-%s inline" style="max-width:870px">', esc_attr($type));
            printf($folded ? '<details><summary style="cursor:pointer;margin:.5em 0">%s</summary>' : '<p><strong>%s</strong></p>', esc_html($title));
            echo '<ul style="list-style:disc;margin-left:20px">';
            foreach ($items as $t) {
                printf('<li>%s</li>', esc_html($t));
            }
            echo $folded ? '</ul></details></div>' : '</ul></div>';
        };

        if ($plan !== null) {
            $items = [
                /* translators: 1: date and time of the backup, 2: URL of the site in the backup */
                sprintf(__('The current content of this site (posts, images, settings, users) will be replaced with the content of %2$s as of %1$s.', 'plusum-backups-for-amazon-s3'), $when, (string) ($man['site'] ?? '')),
                __('The database connection settings (wp-config.php) of this server are kept.', 'plusum-backups-for-amazon-s3'),
            ];
            if ($plan['old_url'] !== $plan['new_url']) {
                /* translators: 1: old URL, 2: new URL */
                $items[] = sprintf(__('URLs in the database will be changed from %1$s to %2$s (email addresses, such as the sender of contact forms, are not changed).', 'plusum-backups-for-amazon-s3'), $plan['old_url'], $plan['new_url']);
            }
            $items = array_merge($items, $plan['notes'], [
                __('When it finishes, you need to log in again with the user name and password of the original site. The login page address also becomes that of the original site (if it was changed with a plugin such as SiteGuard).', 'plusum-backups-for-amazon-s3'),
                __('Before moving, the current state is saved on the server. If something goes wrong, you can go back with "Undo the restore" on this screen.', 'plusum-backups-for-amazon-s3'),
            ]);
            $box($suggest ? 'warning' : 'info', __('When restoring as a migration', 'plusum-backups-for-amazon-s3'), $items, !$suggest);
            $box('error', __('Cannot restore as a migration', 'plusum-backups-for-amazon-s3'), array_merge($plan['errors'], $plan['cautions']));
        }
        if ($from === null) {
            $items = [
                /* translators: %s: date and time of the backup */
                sprintf(__('Changes made after %s (posts, images, settings, contact form records, etc.) will be lost.', 'plusum-backups-for-amazon-s3'), $when),
                __('The site keeps running while the backup is downloaded and loaded; it only switches over at the end.', 'plusum-backups-for-amazon-s3'),
                __('Login information also goes back to that point, so you may need to log in again afterwards.', 'plusum-backups-for-amazon-s3'),
                __('Before restoring, the current state is saved on the server. If something goes wrong, you can go back with "Undo the restore" on this screen.', 'plusum-backups-for-amazon-s3'),
            ];
            if ($suggest) {
                $items[] = __('This backup is from another site (or another location). Restoring it as the same site may fail because the connection settings differ. Usually, choose "Restore as a migration".', 'plusum-backups-for-amazon-s3');
            }
            $box($suggest ? 'info' : 'warning', __('When restoring as the same site', 'plusum-backups-for-amazon-s3'), $items, $suggest);
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('pzs3b_restore');
        echo '<input type="hidden" name="action" value="pzs3b_restore">';
        printf('<input type="hidden" name="id" value="%s">', esc_attr($id));
        if ($from !== null) {
            printf('<input type="hidden" name="from" value="%s">', esc_attr($from));
        }
        echo '<h3>' . esc_html__('How to restore', 'plusum-backups-for-amazon-s3') . '</h3><fieldset>';
        $choices = [];
        if ($plan !== null) {
            $choices['migrate'] = [__('Restore as a migration (keep this server\'s connection settings and adjust URLs and paths to this site)', 'plusum-backups-for-amazon-s3'), $can_migrate];
        }
        if ($from === null) {
            $choices['all'] = [__('Everything (the whole public folder and the database) — restore as the same site', 'plusum-backups-for-amazon-s3'), true];
            $choices['db'] = [__('Database only (posts, settings, etc.; image and plugin files stay as they are) — restore as the same site', 'plusum-backups-for-amazon-s3'), true];
            $choices['files'] = [__('Files only (the whole public folder; the database stays as it is) — restore as the same site', 'plusum-backups-for-amazon-s3'), true];
        }
        $checked = ($suggest && $can_migrate) || $from !== null ? 'migrate' : 'all';
        $any = false;
        foreach ($choices as $v => [$label, $enabled]) {
            $any = $any || $enabled;
            printf(
                '<label style="display:block;margin:6px 0%s"><input type="radio" name="mode" value="%s"%s%s> %s</label>',
                $enabled ? '' : ';color:#a7aaad',
                esc_attr($v),
                $v === $checked && $enabled ? ' checked' : '',
                $enabled ? '' : ' disabled',
                esc_html($label)
            );
        }
        echo '</fieldset>';
        if (!$any) {
            echo '</form>';
            return;
        }
        if ($plan !== null && $can_migrate) {
            echo '<p><label><input type="checkbox" name="noindex" value="1"> ' . esc_html__('When restoring as a migration, ask search engines not to index the site (for test copies)', 'plusum-backups-for-amazon-s3') . '</label></p>';
        }
        /* translators: %s: domain name of this site */
        printf('<h3>%s</h3><p>%s</p>', esc_html__('Confirm', 'plusum-backups-for-amazon-s3'), sprintf(esc_html__('To prevent mistakes, type the domain name of this site, %s.', 'plusum-backups-for-amazon-s3'), '<code>' . esc_html(self::domain()) . '</code>'));
        echo '<p><input type="text" name="confirm_domain" class="regular-text" autocomplete="off" required></p>';
        // ボタンには、選んだ戻し方で何が起きるかを書く（押すとすぐに始まる。もう一段の確認はない）
        $buttons = [
            /* translators: %s: date and time of the backup */
            'migrate' => sprintf(__('Overwrite this site and migrate (backup from %s)', 'plusum-backups-for-amazon-s3'), $when),
            /* translators: %s: date and time of the backup */
            'all' => sprintf(__('Overwrite this site and restore (backup from %s)', 'plusum-backups-for-amazon-s3'), $when),
            /* translators: %s: date and time of the backup */
            'db' => sprintf(__('Overwrite this site\'s database and restore (backup from %s)', 'plusum-backups-for-amazon-s3'), $when),
            /* translators: %s: date and time of the backup */
            'files' => sprintf(__('Overwrite this site\'s files and restore (backup from %s)', 'plusum-backups-for-amazon-s3'), $when),
        ];
        $first = $checked;
        if (empty($choices[$first][1])) {
            foreach ($choices as $v => [, $enabled]) {
                if ($enabled) {
                    $first = $v;
                    break;
                }
            }
        }
        printf('<p class="description">%s</p>', esc_html__('Clicking the button below starts at once. There is no further confirmation.', 'plusum-backups-for-amazon-s3'));
        submit_button($buttons[$first], 'primary', 'submit', true, ['id' => 'pzs3b-restore-submit', 'data-labels' => wp_json_encode(array_intersect_key($buttons, $choices))]);
        echo '</form>';
        // 選んだモードでボタンのラベルを切り替える処理は assets/admin.js（#pzs3b-restore-submit の data-labels を読む）。
        $cmds = [];
        if ($plan !== null) {
            $cmds[] = 'wp s3backup migrate ' . $id . ' --new-url=' . $new_url . ($from !== null ? ' --from=' . $from : '');
        }
        if ($from === null) {
            $cmds[] = 'wp s3backup restore ' . $id;
        }
        printf('<p class="description">%s <code>%s</code></p>', esc_html__('With WP-CLI:', 'plusum-backups-for-amazon-s3'), implode('</code><br><code>', array_map('esc_html', $cmds)));
    }

    /** 設定の画面: S3 の置き場所と世代、キー、予定、AWS の準備。 */
    private static function view_settings(PZS3B_Config $cfg): void
    {
        global $wp_locale;
        $c = $cfg->c;
        $field = static function (string $label, string $html, string $help = ''): void {
            printf('<tr><th style="width:220px"><label>%s</label></th><td>%s%s</td></tr>', esc_html($label), $html, $help !== '' ? '<p class="description">' . esc_html($help) . '</p>' : ''); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $html は、この関数を呼ぶ側で esc_attr・esc_html を通して組み立てたフォームの部品
        };
        $text = static function (string $name, string $value, string $extra = ''): string {
            return sprintf('<input type="text" name="%s" value="%s" class="regular-text" %s>', esc_attr($name), esc_attr($value), $extra);
        };

        // 1. 置き場所と世代
        echo '<h2>' . esc_html__('1. S3 location and backups to keep', 'plusum-backups-for-amazon-s3') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('pzs3b_save_settings');
        echo '<input type="hidden" name="action" value="pzs3b_save_settings">';
        echo '<table class="form-table" role="presentation"><tbody>';
        $field(__('Bucket name', 'plusum-backups-for-amazon-s3'), $text('bucket', (string) $c['bucket'], 'required autocomplete="off"'), __('The name of the bucket you created in AWS S3.', 'plusum-backups-for-amazon-s3'));
        $field(__('Region', 'plusum-backups-for-amazon-s3'), $text('region', (string) ($c['region'] ?: 'ap-northeast-1'), 'required'), __('Tokyo is ap-northeast-1, Osaka is ap-northeast-3.', 'plusum-backups-for-amazon-s3'));
        $field(__('Location (prefix)', 'plusum-backups-for-amazon-s3'), $text('prefix', rtrim((string) $c['prefix'], '/')), __('The name of the folder inside the bucket. Usually leave it as wpbackup. To keep several sites in one bucket, separate them like wpbackup/site-name.', 'plusum-backups-for-amazon-s3'));
        $field(__('Number of backups to keep', 'plusum-backups-for-amazon-s3'), sprintf('<input type="number" name="keep" value="%d" min="0" max="365" class="small-text"> %s', (int) $c['keep'], esc_html_x('backups', 'unit after the number to keep', 'plusum-backups-for-amazon-s3')), __('After a successful backup, older ones are deleted (0 keeps them all). With daily backups, 7 keeps one week.', 'plusum-backups-for-amazon-s3'));
        $field(__('Email on failure', 'plusum-backups-for-amazon-s3'), sprintf('<input type="email" name="notify" value="%s" class="regular-text">', esc_attr((string) $c['notify'])), __('Leave empty to send nothing.', 'plusum-backups-for-amazon-s3'));
        $opts = '';
        foreach (PZS3B_Settings::key_policies() as $v => $label) {
            $opts .= sprintf('<label style="display:block;margin:4px 0"><input type="radio" name="key_policy" value="%s"%s> %s</label>', esc_attr($v), (string) ($c['key_policy'] ?? 'any') === $v ? ' checked' : '', esc_html($label));
        }
        $field(__('Keys to accept', 'plusum-backups-for-amazon-s3'), $opts, __('See the table in "2. S3 keys" for the difference. "Secure only" refuses keys that look broadly privileged, as a best-effort check (AWS does not always reveal a key\'s full permissions, so a strong key may still be accepted if its scope cannot be determined). It does not remove the key you have now (it is checked when you replace it).', 'plusum-backups-for-amazon-s3'));
        echo '</tbody></table>';
        submit_button(__('Save location and backups to keep', 'plusum-backups-for-amazon-s3'));
        echo '</form>';

        // 2. キー
        echo '<h2>' . esc_html__('2. S3 keys', 'plusum-backups-for-amazon-s3') . '</h2>';
        echo '<p style="max-width:900px">' . esc_html__('Either way, you only enter two values, the "Access key ID" and the "Secret access key", and the plugin works the same. The difference is how far a key reaches if it leaks (if the site is taken over and the key is read).', 'plusum-backups-for-amazon-s3') . '</p>';
        printf('<table class="widefat striped" style="max-width:900px;margin-bottom:12px"><thead><tr><th style="width:120px"></th><th>%s</th><th>%s</th></tr></thead><tbody>', esc_html__('Key to use', 'plusum-backups-for-amazon-s3'), esc_html__('Reach if leaked', 'plusum-backups-for-amazon-s3'));
        $kinds = [
            [__('Simple', 'plusum-backups-for-amazon-s3'), __('A key of an IAM user you already have. Recommended: an IAM user with only the AWS-managed "AmazonS3FullAccess" attached (no JSON to paste)', 'plusum-backups-for-amazon-s3'), __('All S3 buckets (the whole AWS account for an administrator key)', 'plusum-backups-for-amazon-s3')],
            [__('Secure', 'plusum-backups-for-amazon-s3'), __('A key of a dedicated IAM user that can only use this location in this bucket (paste the JSON from "AWS setup" below). Choose this if your organization requires dedicated users', 'plusum-backups-for-amazon-s3'), __('Writing and deleting only in this backup location; listing and reading the whole bucket (to move backups between sites). It cannot delete permanently, so with versioning and the lifecycle rule below, deleted backups can be recovered for 14 days', 'plusum-backups-for-amazon-s3')],
            [__('Not accepted', 'plusum-backups-for-amazon-s3'), __('The root key of the AWS account', 'plusum-backups-for-amazon-s3'), __('Its permissions cannot be limited and the whole account could be taken over, so it is not accepted in either version', 'plusum-backups-for-amazon-s3')],
        ];
        foreach ($kinds as [$k, $what, $reach]) {
            printf('<tr><th>%s</th><td>%s</td><td>%s</td></tr>', esc_html($k), esc_html($what), esc_html($reach));
        }
        echo '</tbody></table>';
        echo '<p class="description" style="max-width:900px">' . esc_html__('One key can be shared by several sites, but then each site can also read the other sites\' backups that the key can reach. To keep sites apart, make one IAM user (and key) per site.', 'plusum-backups-for-amazon-s3') . '</p>';
        $src = $cfg->key_source();
        $ak = (string) $c['access_key'];
        echo '<table class="form-table" role="presentation"><tbody>';
        $now = $ak !== '' ? substr($ak, 0, 4) . str_repeat('*', 8) . substr($ak, -4) : __('Not set', 'plusum-backups-for-amazon-s3');
        /* translators: %s: path of the shared key file */
        $where = ['site' => __(' (this site\'s settings file)', 'plusum-backups-for-amazon-s3'), 'shared' => sprintf(__(' (key file shared on this server: %s)', 'plusum-backups-for-amazon-s3'), $cfg->credentials_path()), '' => ''][$src];
        $ks = $ak !== '' && (string) $c['region'] !== '' ? PZS3B_Settings::key_scope((string) $c['region'], $ak, (string) $c['secret_key']) : null;
        $info = esc_html($now . $where);
        if ($ks !== null) {
            /* translators: %s: ARN of the key owner */
            $info .= '<br><span class="description">' . esc_html(sprintf(__('Owner: %s', 'plusum-backups-for-amazon-s3'), $ks['arn'] ?? __('(could not be confirmed)', 'plusum-backups-for-amazon-s3'))) . '</span>';
            $color = $ks['scope'] === 'limited' ? '#007017' : ($ks['scope'] === 'unknown' ? '#50575e' : '#996800');
            /* translators: %s: permission scope of the key */
            $info .= sprintf('<br><span style="color:%s;font-weight:600">%s</span>', esc_attr($color), esc_html(sprintf(__('Permission scope: %s', 'plusum-backups-for-amazon-s3'), PZS3B_Settings::scope_label($ks['scope']))));
            if (in_array($ks['scope'], ['admin', 's3all', 'root'], true) && ($c['key_policy'] ?? 'any') === 'restricted') {
                $info .= '<br><span style="color:#b32d2e">' . esc_html__('This site accepts only secure keys. Replace this key with a dedicated key.', 'plusum-backups-for-amazon-s3') . '</span>';
            }
        }
        $field(__('Current key', 'plusum-backups-for-amazon-s3'), $info);
        echo '</tbody></table>';
        if (!is_ssl()) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('Keys can only be entered on a page opened over https. Open this page again with https://.', 'plusum-backups-for-amazon-s3') . '</p></div>';
        } else {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" autocomplete="off">';
            wp_nonce_field('pzs3b_save_keys');
            echo '<input type="hidden" name="action" value="pzs3b_save_keys">';
            echo '<table class="form-table" role="presentation"><tbody>';
            $field(__('Access key ID', 'plusum-backups-for-amazon-s3'), '<input type="text" name="access_key" class="regular-text" autocomplete="off" spellcheck="false" required>', __('20 characters starting with AKIA.', 'plusum-backups-for-amazon-s3'));
            $field(__('Secret access key', 'plusum-backups-for-amazon-s3'), '<input type="password" name="secret_key" class="regular-text" autocomplete="new-password" required>', __('40 characters. It is not shown on screen after saving.', 'plusum-backups-for-amazon-s3'));
            echo '</tbody></table>';
            echo '<p class="description" style="max-width:870px">'
                . esc_html__('Before saving, listing, writing and reading in S3 are tested, and the key owner and permission scope are shown. Root keys are not accepted. ', 'plusum-backups-for-amazon-s3')
                . (($c['key_policy'] ?? 'any') === 'restricted'
                    ? esc_html__('Because only secure keys are accepted, keys for all of S3 or with administrator rights are also refused. ', 'plusum-backups-for-amazon-s3')
                    : esc_html__('Keys for all of S3 or with administrator rights (simple) are accepted with a warning. ', 'plusum-backups-for-amazon-s3'))
                . esc_html__('Keys are saved in a settings file outside the public folder, not in the database.', 'plusum-backups-for-amazon-s3') . '</p>';
            submit_button(__('Check and save the key', 'plusum-backups-for-amazon-s3'));
            echo '</form>';
        }

        // 3. 予定
        echo '<h2>' . esc_html__('3. Automatic backup schedule', 'plusum-backups-for-amazon-s3') . '</h2>';
        echo '<p class="description" style="max-width:900px">' . esc_html__('Backups run from the WordPress schedule. The schedule lives inside WordPress, so it goes away together with the site. Deactivating this plugin removes it (it comes back when you activate it again).', 'plusum-backups-for-amazon-s3') . '</p>';
        $st = PZS3B_Schedule::status($cfg);
        $s = $st['saved'] ?? PZS3B_Schedule::defaults();
        if ($s['mode'] === 'server') {
            $s['mode'] = 'wp'; // 前の版の「サーバーの cron」は、WordPress の予約に移る
        }
        $last_cli = PZS3B_Schedule::last_cli_cron();
        echo '<table class="form-table" role="presentation"><tbody>';
        $now = $st['wp_next']
            /* translators: %s: date and time of the next scheduled run */
            ? esc_html(sprintf(__('WordPress schedule: next run %s', 'plusum-backups-for-amazon-s3'), wp_date('Y-m-d H:i', $st['wp_next'])))
            : esc_html__('Not in the WordPress schedule', 'plusum-backups-for-amazon-s3');
        $now .= '<br>' . esc_html($last_cli
            /* translators: %s: date and time */
            ? sprintf(__('Server cron (wp-cron.php): last ran %s', 'plusum-backups-for-amazon-s3'), wp_date('Y-m-d H:i', $last_cli))
            : __('Server cron (wp-cron.php): no runs seen yet', 'plusum-backups-for-amazon-s3'));
        $field(__('Current status', 'plusum-backups-for-amazon-s3'), $now);
        echo '</tbody></table>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('pzs3b_save_schedule');
        echo '<input type="hidden" name="action" value="pzs3b_save_schedule">';
        echo '<table class="form-table" role="presentation"><tbody>';
        $modes = [
            'wp' => __('Back up automatically (WordPress schedule)', 'plusum-backups-for-amazon-s3'),
            'off' => __('Do not back up automatically', 'plusum-backups-for-amazon-s3'),
        ];
        $html = '';
        foreach ($modes as $v => $label) {
            $html .= sprintf('<label style="display:block;margin:4px 0"><input type="radio" name="mode" value="%s"%s> %s</label>', esc_attr($v), $s['mode'] === $v ? ' checked' : '', esc_html($label));
        }
        $field(__('Method', 'plusum-backups-for-amazon-s3'), $html, __('The WordPress schedule runs when the site gets a visit, so the time may shift. To run it on time, register the line shown below in your server cron.', 'plusum-backups-for-amazon-s3'));
        $freq = sprintf('<label><input type="radio" name="freq" value="daily"%s> %s</label> &nbsp; <label><input type="radio" name="freq" value="weekly"%s> %s</label> ',
            $s['freq'] === 'daily' ? ' checked' : '', esc_html__('Daily', 'plusum-backups-for-amazon-s3'), $s['freq'] === 'weekly' ? ' checked' : '', esc_html__('Weekly', 'plusum-backups-for-amazon-s3'));
        $freq .= '<select name="weekday">';
        foreach (range(0, 6) as $i) {
            // 曜日の名前は WordPress の訳を使う（0 = 日曜日）
            $freq .= sprintf('<option value="%d"%s>%s</option>', $i, $s['weekday'] === $i ? ' selected' : '', esc_html($wp_locale->get_weekday($i)));
        }
        $freq .= '</select>' . esc_html__(' (weekly only)', 'plusum-backups-for-amazon-s3');
        $field(__('Frequency', 'plusum-backups-for-amazon-s3'), $freq);
        $time = '<select name="hour">';
        for ($h = 0; $h < 24; $h++) {
            $time .= sprintf('<option value="%d"%s>%d</option>', $h, $s['hour'] === $h ? ' selected' : '', $h);
        }
        $time .= '</select> ' . esc_html_x('h', 'hour, after the hour box', 'plusum-backups-for-amazon-s3') . ' <select name="minute">';
        foreach ([0, 10, 15, 20, 30, 40, 45, 50] as $m) {
            $time .= sprintf('<option value="%d"%s>%02d</option>', $m, $s['minute'] === $m ? ' selected' : '', $m);
        }
        if (!in_array($s['minute'], [0, 10, 15, 20, 30, 40, 45, 50], true)) {
            $time .= sprintf('<option value="%d" selected>%02d</option>', $s['minute'], $s['minute']);
        }
        $time .= '</select> ' . esc_html_x('min', 'minutes, after the minute box', 'plusum-backups-for-amazon-s3');
        // 時刻はサイトの時刻（WordPress の「タイムゾーン」）で決める（WordPress の予約もサイトの時刻で動く）
        /* translators: 1: site time zone such as Asia/Tokyo, 2: link text to the WordPress general settings */
        $help = sprintf(__('Set in the site time (%1$s; the time zone in %2$s).', 'plusum-backups-for-amazon-s3'), wp_timezone_string(), __('Settings → General', 'plusum-backups-for-amazon-s3'));
        $help .= __(' Late at night, when there are few visits, is recommended.', 'plusum-backups-for-amazon-s3');
        $field(__('Time', 'plusum-backups-for-amazon-s3'), $time, $help);
        echo '</tbody></table>';
        submit_button(__('Save schedule', 'plusum-backups-for-amazon-s3'));
        echo '</form>';

        // 時刻どおりに動かすための案内（このプラグインは crontab を書き換えない）
        echo '<h3>' . esc_html__('To run on time (recommended)', 'plusum-backups-for-amazon-s3') . '</h3>';
        echo '<p class="description" style="max-width:900px">' . esc_html__('Register the line below in the cron settings of your server control panel. It runs the WordPress schedule every 15 minutes, so backups start close to the set time, and because it runs from the command line, large sites are not cut off by the time limit of web pages.', 'plusum-backups-for-amazon-s3') . '</p>';
        printf('<p><input type="text" readonly class="large-text code" style="max-width:900px" value="%s" onclick="this.select()"></p>', esc_attr(PZS3B_Schedule::cron_command($cfg)));
        echo '<p class="description" style="max-width:900px">' . esc_html__('The PHP path differs by server; use the same PHP version as the site. If you cannot register a command, set an external cron service (such as cron-job.org) to open this URL every 15 minutes:', 'plusum-backups-for-amazon-s3') . '</p>';
        printf('<p><input type="text" readonly class="large-text code" style="max-width:900px" value="%s" onclick="this.select()"></p>', esc_attr(PZS3B_Schedule::cron_url()));
        echo '<p class="description" style="max-width:900px">' . esc_html__('When you delete the site, also delete this line from the server cron.', 'plusum-backups-for-amazon-s3') . '</p>';

        // 4. AWS の準備
        $bucket = (string) $c['bucket'];
        $prefix = (string) $c['prefix'];
        echo '<h2>' . esc_html__('4. AWS setup (first time only)', 'plusum-backups-for-amazon-s3') . '</h2>';
        $list = static function (array $steps): void {
            echo '<ol style="max-width:900px">';
            foreach ($steps as $t) {
                printf('<li>%s</li>', esc_html($t));
            }
            echo '</ol>';
        };
        echo '<h3>' . esc_html__('For both versions', 'plusum-backups-for-amazon-s3') . '</h3>';
        $list([
            __('Open S3 in the AWS console and create a bucket (choose the region; leave "Block all public access" on).', 'plusum-backups-for-amazon-s3'),
            __('Recommended: turn on "Bucket Versioning" in the bucket\'s "Properties" (deleted backups are kept as previous versions and can be recovered; with the lifecycle rule below, they are cleaned up after 14 days).', 'plusum-backups-for-amazon-s3'),
            __('Recommended: in the bucket\'s "Management", create a lifecycle rule with the content below (it cleans up deleted objects and uploads that stopped midway).', 'plusum-backups-for-amazon-s3'),
        ]);
        echo '<h3>' . esc_html__('Simple (start without pasting JSON)', 'plusum-backups-for-amazon-s3') . '</h3>';
        $list([
            __('Open IAM and create a user for backups with "Create user" (no console access needed). If you use the key of an IAM user you already have, you can skip this step (an administrator key is not recommended, because a leak would do a lot of damage).', 'plusum-backups-for-amazon-s3'),
            __('In "Set permissions", choose "Attach policies directly", find "AmazonS3FullAccess", check it and create the user (permission to use S3 only).', 'plusum-backups-for-amazon-s3'),
            __('In that user\'s "Security credentials", choose "Create access key" with the use case "Application running outside AWS". Enter the access key ID and secret access key shown into "2. S3 keys" above (the secret is shown only at this time).', 'plusum-backups-for-amazon-s3'),
        ]);
        echo '<h3>' . esc_html__('Secure (a dedicated key for this bucket only)', 'plusum-backups-for-amazon-s3') . '</h3>';
        $list([
            __('Open IAM and create a user just for this site (or this server) with "Create user" (no console access needed; create it without permissions).', 'plusum-backups-for-amazon-s3'),
            __('In that user\'s "Add permissions", choose "Create inline policy" and paste the policy below into "JSON" (writing and deleting only in this location, listing and reading the whole bucket; no permission to delete backups permanently).', 'plusum-backups-for-amazon-s3'),
            __('In that user\'s "Security credentials", choose "Create access key" with the use case "Application running outside AWS". Enter the key shown into "2. S3 keys" above.', 'plusum-backups-for-amazon-s3'),
            __('If your organization uses only dedicated keys, set "Keys to accept" in "1." above to "secure only" (keys that look broadly privileged are then refused, as a best-effort check — AWS does not always reveal a key\'s full permissions).', 'plusum-backups-for-amazon-s3'),
        ]);
        /* translators: %s: bucket and prefix, or a note that the name appears after saving */
        printf('<h3>%s</h3>', esc_html(sprintf(__('Policy for the secure IAM user (%s)', 'plusum-backups-for-amazon-s3'), $bucket !== '' ? 's3://' . $bucket . '/' . $prefix : __('the name appears once you save the bucket name', 'plusum-backups-for-amazon-s3'))));
        echo '<textarea readonly rows="22" class="large-text code" style="max-width:900px" onclick="this.select()">' . esc_textarea(PZS3B_Settings::policy_json($bucket, $prefix)) . '</textarea>';
        echo '<h3>' . esc_html__('Lifecycle rule (for reference; in the console, choose the same settings on screen)', 'plusum-backups-for-amazon-s3') . '</h3>';
        echo '<textarea readonly rows="14" class="large-text code" style="max-width:900px" onclick="this.select()">' . esc_textarea(PZS3B_Settings::lifecycle_json($prefix)) . '</textarea>';
        /* translators: %s: prefix such as wpbackup */
        echo '<p class="description" style="max-width:900px">' . sprintf(esc_html__('In the console: limit the scope to the prefix "%s/", and choose "Permanently delete noncurrent versions of objects" after 14 days and "Delete expired object delete markers or incomplete multipart uploads" (incomplete multipart uploads after 7 days).', 'plusum-backups-for-amazon-s3'), esc_html(rtrim($prefix !== '' ? $prefix : 'wpbackup/', '/'))) . '</p>';
    }

    /** 動作の確認の画面 */
    private static function view_check(PZS3B_Config $cfg): void
    {
        printf('<h2>%s</h2><p>%s</p>', esc_html__('Does it work on this server?', 'plusum-backups-for-amazon-s3'), esc_html__('This only reads; nothing is changed.', 'plusum-backups-for-amazon-s3'));
        $labels = ['ok' => ['OK', '#007017'], 'warn' => [__('Warning', 'plusum-backups-for-amazon-s3'), '#996800'], 'ng' => [__('Not usable', 'plusum-backups-for-amazon-s3'), '#b32d2e']];
        printf('<table class="widefat striped" style="max-width:1100px"><thead><tr><th style="width:220px">%s</th><th style="width:90px">%s</th><th>%s</th></tr></thead><tbody>', esc_html__('Item', 'plusum-backups-for-amazon-s3'), esc_html__('Result', 'plusum-backups-for-amazon-s3'), esc_html__('Details', 'plusum-backups-for-amazon-s3'));
        foreach (PZS3B_Check::run($cfg) as [$label, $st, $detail]) {
            printf('<tr><td>%s</td><td style="color:%s;font-weight:600">%s</td><td>%s</td></tr>', esc_html($label), esc_attr($labels[$st][1]), esc_html($labels[$st][0]), esc_html($detail));
        }
        echo '</tbody></table>';
    }

    /** ほかの置き場所（別のサイトのバックアップ）を見るための入力欄。 */
    private static function section_other_source(): void
    {
        echo '<h2>' . esc_html__('Move from a backup in another location', 'plusum-backups-for-amazon-s3') . '</h2>';
        echo '<p>' . esc_html__('You can move a backup of another site to this site (moving servers or domains, a temporary site during trouble, etc.). Only buckets that this server\'s key can read.', 'plusum-backups-for-amazon-s3') . '</p>';
        echo '<form method="get" action="' . esc_url(admin_url('tools.php')) . '">';
        printf('<input type="hidden" name="page" value="%s"><input type="hidden" name="view" value="source">', esc_attr(self::SLUG));
        printf('<code>s3://</code> <input type="text" name="from" class="regular-text" placeholder="%s" autocomplete="off" required> ', esc_attr(__('bucket-name', 'plusum-backups-for-amazon-s3') . '/wpbackup/'));
        submit_button(__('Show list', 'plusum-backups-for-amazon-s3'), 'secondary', '', false);
        echo '</form>';
    }

    private static function view_rollback(PZS3B_Config $cfg, string $point): void
    {
        printf('<p><a href="%s">%s</a></p>', esc_url(self::url()), esc_html__('← Back to the list', 'plusum-backups-for-amazon-s3'));
        $p = null;
        foreach (PZS3B_Restore::points($cfg) as $x) {
            if ($x['name'] === $point) {
                $p = $x;
                break;
            }
        }
        if (!$p || !empty($p['meta']['rolled_back'])) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('This saved state was not found or has already been used.', 'plusum-backups-for-amazon-s3') . '</p></div>';
            return;
        }
        $m = $p['meta'];
        echo '<h2>' . esc_html__('Undo the restore', 'plusum-backups-for-amazon-s3') . '</h2>';
        echo '<table class="widefat striped" style="max-width:900px"><tbody>';
        printf('<tr><th style="width:200px">%s</th><td>%s</td></tr>', esc_html__('Restored at', 'plusum-backups-for-amazon-s3'), esc_html(PZS3B_Util::fmt_time((int) strtotime((string) $m['created']))));
        printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('What was restored then', 'plusum-backups-for-amazon-s3'), esc_html((string) $m['source']));
        $what = [];
        foreach ((array) $m['databases'] as $d) {
            /* translators: %s: database name */
            $what[] = sprintf(__('Database %s', 'plusum-backups-for-amazon-s3'), $d['db_name']);
        }
        if (!empty($m['moved'])) {
            $what[] = $m['moved'] === 'public_html' ? __('The whole public folder', 'plusum-backups-for-amazon-s3') : 'wp-content';
        }
        printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('What will be put back', 'plusum-backups-for-amazon-s3'), esc_html(self::join($what)));
        echo '</tbody></table>';
        echo '<div class="notice notice-warning inline" style="max-width:870px"><p>'
            . esc_html__('This returns the site to the state just before the restore. Changes made after the restore (posts, settings, etc.) will be lost. You may need to log in again when it finishes.', 'plusum-backups-for-amazon-s3')
            . '</p></div>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('pzs3b_rollback');
        echo '<input type="hidden" name="action" value="pzs3b_rollback">';
        printf('<input type="hidden" name="point" value="%s">', esc_attr($point));
        /* translators: %s: domain name of this site */
        printf('<h3>%s</h3><p>%s</p>', esc_html__('Confirm', 'plusum-backups-for-amazon-s3'), sprintf(esc_html__('Type the domain name of this site, %s.', 'plusum-backups-for-amazon-s3'), '<code>' . esc_html(self::domain()) . '</code>'));
        echo '<p><input type="text" name="confirm_domain" class="regular-text" autocomplete="off" required></p>';
        submit_button(__('Go back to the state before the restore', 'plusum-backups-for-amazon-s3'), 'primary', 'submit', true);
        echo '</form>';
    }

    /** 自動で取る予定の説明 */
    private static function schedule_text(PZS3B_Config $cfg): string
    {
        $sched = is_array($cfg->c['schedule'] ?? null) ? array_merge(PZS3B_Schedule::defaults(), $cfg->c['schedule']) : null;
        return $sched !== null ? PZS3B_Schedule::describe($sched) : __('Not set (you can set it in "Settings")', 'plusum-backups-for-amazon-s3');
    }

    /**
     * いちばん上のまとめ: 最後のバックアップの結果、最後に成功した日時、自動の予定、S3 に残っている世代。
     *
     * @param array|null $sets S3 の一覧（取り寄せられなかったときは null）
     */
    private static function section_summary(PZS3B_Config $cfg, ?array $sets, ?array $job = null): void
    {
        $b = $cfg->read_status()['backup'] ?? null;
        $result = (string) ($b['result'] ?? '');
        $own = $sets === null ? [] : array_values(array_filter($sets, static function ($s) {
            return $s['type'] === 'own' && $s['complete'];
        }));
        $last_ok = $own ? max(array_column($own, 'time')) : 0;
        $keep = (int) $cfg->c['keep'];
        if (!$cfg->s3_ready()) {
            return; // つながっていないときは、設定の案内（下の「設定」）だけ
        }
        if (!$b) {
            [$type, $title] = ['info', __('No backup has been taken yet.', 'plusum-backups-for-amazon-s3')];
        } elseif ($result === 'error') {
            [$type, $title] = ['error', __('The last backup failed.', 'plusum-backups-for-amazon-s3')];
        } elseif ($result === 'running' && $job !== null && !PZS3B_Job::is_restore($job)) {
            [$type, $title] = ['info', __('A backup is running now.', 'plusum-backups-for-amazon-s3')];
        } elseif ($result === 'running') {
            [$type, $title] = ['warning', __('The last backup stopped midway.', 'plusum-backups-for-amazon-s3')];
        } elseif ($result === '') {
            [$type, $title] = ['warning', __('The last backup did not finish (it is still running, or it stopped).', 'plusum-backups-for-amazon-s3')];
        } elseif (time() - (int) ($b['started'] ?? 0) > 2 * 86400) {
            [$type, $title] = ['warning', __('More than 2 days have passed since the last backup.', 'plusum-backups-for-amazon-s3')];
        } else {
            [$type, $title] = ['success', $result === 'warning' ? __('The last backup succeeded (with warnings).', 'plusum-backups-for-amazon-s3') : __('The last backup succeeded.', 'plusum-backups-for-amazon-s3')];
        }
        $rows = [];
        if ($b) {
            $rows[__('Last backup', 'plusum-backups-for-amazon-s3')] = PZS3B_Util::fmt_time((int) ($b['started'] ?? 0));
        }
        $rows[__('Last successful backup in S3', 'plusum-backups-for-amazon-s3')] = $last_ok ? PZS3B_Util::fmt_time($last_ok) : ($sets === null ? __('Could not read the list', 'plusum-backups-for-amazon-s3') : __('None yet', 'plusum-backups-for-amazon-s3'));
        $rows[__('Automatic backups', 'plusum-backups-for-amazon-s3')] = self::schedule_text($cfg);
        if ($sets !== null) {
            $rows[__('Backups kept in S3', 'plusum-backups-for-amazon-s3')] = $keep > 0
                /* translators: 1: number of backups in S3, 2: number to keep */
                ? sprintf(__('%1$d (keeping %2$d)', 'plusum-backups-for-amazon-s3'), count($own), $keep)
                /* translators: %d: number of backups in S3 */
                : sprintf(__('%d (old ones are not deleted)', 'plusum-backups-for-amazon-s3'), count($own));
        }
        printf('<div class="notice notice-%s inline" style="max-width:870px;padding-bottom:8px"><p><strong>%s</strong></p><table role="presentation">', esc_attr($type), esc_html($title));
        foreach ($rows as $k => $v) {
            printf('<tr><th style="text-align:left;padding:2px 16px 2px 0;font-weight:600">%s</th><td style="padding:2px 0">%s</td></tr>', esc_html($k), esc_html($v));
        }
        echo '</table></div>';
    }

    private static function section_settings(PZS3B_Config $cfg): void
    {
        echo '<h2>' . esc_html__('Settings', 'plusum-backups-for-amazon-s3') . '</h2><table class="widefat striped" style="max-width:900px"><tbody>';
        $ak = (string) $cfg->c['access_key'];
        $rows = [
            __('Settings file', 'plusum-backups-for-amazon-s3') => $cfg->file . ($cfg->has_file ? '' : __(' (not created yet)', 'plusum-backups-for-amazon-s3')),
            __('Destination', 'plusum-backups-for-amazon-s3') => $cfg->s3_ready() ? 's3://' . $cfg->c['bucket'] . '/' . $cfg->c['prefix'] . self::paren((string) $cfg->c['region']) : __('Not set', 'plusum-backups-for-amazon-s3'),
            __('Access key', 'plusum-backups-for-amazon-s3') => $ak !== '' ? substr($ak, 0, 4) . str_repeat('*', 8) . substr($ak, -4) : __('Not set', 'plusum-backups-for-amazon-s3'),
            __('Backups to keep', 'plusum-backups-for-amazon-s3') => (int) $cfg->c['keep'] > 0
                /* translators: %d: number of backups to keep */
                ? sprintf(__('%d (older ones are deleted after a successful backup)', 'plusum-backups-for-amazon-s3'), (int) $cfg->c['keep'])
                : __('Not deleted (left to the S3 lifecycle rule)', 'plusum-backups-for-amazon-s3'),
            __('Notification on failure', 'plusum-backups-for-amazon-s3') => (string) $cfg->c['notify'] !== '' ? (string) $cfg->c['notify'] : __('Not sent', 'plusum-backups-for-amazon-s3'),
        ];
        $rows[__('Automatic backups', 'plusum-backups-for-amazon-s3')] = self::schedule_text($cfg);
        global $wpdb;
        /* translators: 1: database name, 2: table prefix */
        $rows[__('Databases', 'plusum-backups-for-amazon-s3')] = sprintf(__('%1$s (tables starting with %2$s)', 'plusum-backups-for-amazon-s3'), defined('DB_NAME') ? DB_NAME : '', $wpdb->base_prefix);
        /* translators: %s: path of the public folder */
        $rows[__('Files', 'plusum-backups-for-amazon-s3')] = sprintf(__('All of %s (except caches, etc.)', 'plusum-backups-for-amazon-s3'), $cfg->docroot);
        foreach ($rows as $k => $v) {
            printf('<tr><th style="width:200px">%s</th><td>%s</td></tr>', esc_html($k), esc_html($v));
        }
        echo '</tbody></table>';
        printf('<p><a class="button" href="%s">%s</a> <a class="button" href="%s">%s</a></p>', esc_url(self::url(['view' => 'settings'])), esc_html__('Change settings', 'plusum-backups-for-amazon-s3'), esc_url(self::url(['view' => 'check'])), esc_html__('Check whether it works on this server', 'plusum-backups-for-amazon-s3'));
        if (!$cfg->s3_ready()) {
            printf(
                '<div class="notice notice-info inline" style="max-width:870px"><p>%s</p></div>',
                esc_html__('Not connected to S3 yet. Enter the bucket and key in "Settings" (if this is your first time, start from "AWS setup" on the settings screen).', 'plusum-backups-for-amazon-s3')
            );
        }
    }

    private static function section_last(PZS3B_Config $cfg, bool $running, ?array $job = null): void
    {
        echo '<h2>' . esc_html__('Last backup', 'plusum-backups-for-amazon-s3') . '</h2>';
        $st = $cfg->read_status();
        $b = $st['backup'] ?? null;
        if ($b) {
            [$result, $color] = self::result_label($b, $job, false);
            echo '<table class="widefat striped" style="max-width:900px"><tbody>';
            printf('<tr><th style="width:200px">%s</th><td>%s</td></tr>', esc_html__('Date', 'plusum-backups-for-amazon-s3'), esc_html(PZS3B_Util::fmt_time((int) ($b['started'] ?? 0))));
            printf('<tr><th>%s</th><td style="color:%s;font-weight:600">%s</td></tr>', esc_html__('Result', 'plusum-backups-for-amazon-s3'), esc_attr($color), esc_html($result));
            if (isset($b['size'])) {
                printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Size', 'plusum-backups-for-amazon-s3'), esc_html(PZS3B_Util::size((float) $b['size'])));
            }
            if (isset($b['finished'], $b['started'])) {
                /* translators: %d: number of seconds */
                printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Time taken', 'plusum-backups-for-amazon-s3'), esc_html(sprintf(__('%d seconds', 'plusum-backups-for-amazon-s3'), (int) $b['finished'] - (int) $b['started'])));
            }
            if (!empty($b['where'])) {
                printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Destination', 'plusum-backups-for-amazon-s3'), esc_html($b['where']));
            }
            if (!empty($b['error'])) {
                printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Error', 'plusum-backups-for-amazon-s3'), esc_html($b['error']));
            }
            if (!empty($b['warnings'])) {
                printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Warnings', 'plusum-backups-for-amazon-s3'), implode('<br>', array_map('esc_html', $b['warnings'])));
            }
            echo '</tbody></table>';
            $age = time() - (int) ($b['started'] ?? 0);
            if (($b['result'] ?? '') !== 'error' && $age > 2 * 86400 && !$running) {
                echo '<div class="notice notice-warning inline"><p>' . esc_html__('More than 2 days have passed since the last backup. Please check the cron settings.', 'plusum-backups-for-amazon-s3') . '</p></div>';
            }
        } else {
            echo '<p>' . esc_html__('No records yet.', 'plusum-backups-for-amazon-s3') . '</p>';
        }
        if ($cfg->s3_ready() && !$running) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:12px">';
            wp_nonce_field('pzs3b_run_now');
            echo '<input type="hidden" name="action" value="pzs3b_run_now">';
            submit_button(__('Back up now', 'plusum-backups-for-amazon-s3'), 'primary', 'submit', false);
            $keep = (int) $cfg->c['keep'];
            printf('<p class="description">%s</p>', esc_html($keep > 0
                /* translators: %d: number of backups to keep */
                ? sprintf(__('After it succeeds, backups older than the newest %d are deleted from S3 (the same as the automatic backups).', 'plusum-backups-for-amazon-s3'), $keep)
                : __('Old backups are not deleted (left to the S3 lifecycle rule).', 'plusum-backups-for-amazon-s3')));
            echo '</form>';
        }
    }

    private static function section_restore_status(PZS3B_Config $cfg, bool $running, ?array $job = null): void
    {
        $st = $cfg->read_status()['restore'] ?? null;
        $unused = array_values(array_filter(PZS3B_Restore::points($cfg), static function ($p) {
            return empty($p['meta']['rolled_back']);
        }));
        if (!$st && !$unused) {
            return;
        }
        echo '<h2>' . esc_html__('Last restore', 'plusum-backups-for-amazon-s3') . '</h2>';
        if ($st) {
            [$label, $color] = self::result_label($st, $job, true);
            echo '<table class="widefat striped" style="max-width:900px"><tbody>';
            $kinds = ['rollback' => __('Undo the restore', 'plusum-backups-for-amazon-s3'), 'migrate' => __('Migration (from another site\'s backup)', 'plusum-backups-for-amazon-s3')];
            printf('<tr><th style="width:200px">%s</th><td>%s</td></tr>', esc_html__('Operation', 'plusum-backups-for-amazon-s3'), esc_html($kinds[$st['kind'] ?? ''] ?? __('Restore', 'plusum-backups-for-amazon-s3')));
            if (($st['kind'] ?? '') === 'migrate' && !empty($st['from'])) {
                printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Backup location', 'plusum-backups-for-amazon-s3'), esc_html((string) $st['from']));
            }
            if (($st['kind'] ?? '') === 'migrate' && !empty($st['url'])) {
                printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('URL moved to', 'plusum-backups-for-amazon-s3'), esc_html((string) $st['url']));
            }
            printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Date', 'plusum-backups-for-amazon-s3'), esc_html(PZS3B_Util::fmt_time((int) ($st['started'] ?? 0))));
            if (($st['kind'] ?? '') !== 'rollback') {
                $src = (string) ($st['source'] ?? '');
                if (!empty($st['source_time'])) {
                    /* translators: %s: date and time of the backup */
                    $src .= sprintf(__(' (as of %s)', 'plusum-backups-for-amazon-s3'), PZS3B_Util::fmt_time((int) $st['source_time']));
                }
                printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Restored from', 'plusum-backups-for-amazon-s3'), esc_html($src));
                $only = ['all' => __('Everything', 'plusum-backups-for-amazon-s3'), 'db' => __('Database only', 'plusum-backups-for-amazon-s3'), 'files' => __('Files only', 'plusum-backups-for-amazon-s3')][$st['only'] ?? 'all'] ?? '';
                printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Scope', 'plusum-backups-for-amazon-s3'), esc_html($only));
            }
            printf('<tr><th>%s</th><td style="color:%s;font-weight:600">%s</td></tr>', esc_html__('Result', 'plusum-backups-for-amazon-s3'), esc_attr($color), esc_html($label));
            if (!empty($st['error'])) {
                printf('<tr><th>%s</th><td>%s</td></tr>', esc_html__('Error', 'plusum-backups-for-amazon-s3'), esc_html($st['error']));
            }
            echo '</tbody></table>';
        }
        if ($unused && !$running) {
            $p = $unused[0];
            printf(
                '<p>%s <a class="button" href="%s">%s</a></p>',
                /* translators: %s: date and time of the restore */
                esc_html(sprintf(__('You can undo the restore made at %s and go back to the state just before it.', 'plusum-backups-for-amazon-s3'), PZS3B_Util::fmt_time((int) strtotime((string) $p['meta']['created'])))),
                esc_url(self::url(['view' => 'rollback', 'point' => $p['name']])),
                esc_html__('Undo the restore…', 'plusum-backups-for-amazon-s3')
            );
        }
        if ($unused) {
            printf(
                '<p class="description">%s</p>',
                /* translators: 1: folder on the server, 2: number of saved states, 3: number kept */
                esc_html(sprintf(__('There are %2$d saved states from before restores on the server (%1$s), and each one uses the space of one site. The newest %3$d are kept; older ones are deleted after the next restore.', 'plusum-backups-for-amazon-s3'), $cfg->base . '/rollback', count($unused), max(1, (int) $cfg->c['keep_rollbacks'])))
            );
        }
    }

    /** S3 のバックアップの一覧。$from があるときは、ほかの置き場所（$cfg はそこを指すもの）の一覧で、移転だけができる。 */
    private static function section_list(PZS3B_Config $cfg, bool $running, ?string $from = null, ?array $preloaded = null, ?Throwable $preload_error = null): void
    {
        if ($preload_error !== null) {
            echo '<h2>' . esc_html__('Backups in S3', 'plusum-backups-for-amazon-s3') . '</h2>';
            printf('<div class="notice notice-error inline"><p>%s</p></div>', esc_html($preload_error->getMessage()));
            return;
        }
        /* translators: %s: s3://bucket/prefix/ */
        echo '<h2>' . esc_html($from !== null ? sprintf(__('Backups in %s', 'plusum-backups-for-amazon-s3'), $from) : __('Backups in S3', 'plusum-backups-for-amazon-s3')) . '</h2>';
        if ($from !== null) {
            echo '<p>' . esc_html__('Clicking "Move to this site" opens a confirmation screen (nothing is moved just by clicking).', 'plusum-backups-for-amazon-s3') . '</p>';
        }
        try {
            $s3 = $cfg->s3();
            $sets = $preloaded ?? PZS3B_Catalog::s3_sets($cfg, $s3);
        } catch (Throwable $e) {
            printf('<div class="notice notice-error inline"><p>%s</p></div>', esc_html($e->getMessage()));
            return;
        }
        if (!$sets) {
            echo '<p>' . esc_html__('None yet.', 'plusum-backups-for-amazon-s3') . '</p>';
            return;
        }
        echo '<p>' . esc_html__('Download links work for 15 minutes only. ', 'plusum-backups-for-amazon-s3') . ($from === null ? esc_html__('Clicking "Restore to this point" opens a confirmation screen (nothing is restored just by clicking).', 'plusum-backups-for-amazon-s3') : '') . '</p>';
        printf('<table class="widefat striped" style="max-width:1200px"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th><th>%s</th></tr></thead><tbody>',
            esc_html__('Date', 'plusum-backups-for-amazon-s3'), esc_html__('Type', 'plusum-backups-for-amazon-s3'), esc_html__('Size', 'plusum-backups-for-amazon-s3'), esc_html_x('Files', 'column of the backup list', 'plusum-backups-for-amazon-s3'), esc_html_x('Restore', 'column of the backup list', 'plusum-backups-for-amazon-s3'));
        foreach (array_slice($sets, 0, 40) as $s) {
            $links = [];
            foreach ($s['objects'] as $name => $o) {
                if ($name === 'manifest.json') {
                    continue;
                }
                $base = basename($o['key']);
                $file = $s['type'] === 'own' ? $s['id'] . '-' . $base : $base;
                $links[] = sprintf(
                    '<a href="%s">%s</a>%s',
                    esc_url($s3->presign_get($o['key'], 900, $file)),
                    esc_html($base),
                    esc_html(self::paren(PZS3B_Util::size((float) $o['size'])))
                );
            }
            if (!$s['complete']) {
                $action = esc_html__('Unusable because it did not finish', 'plusum-backups-for-amazon-s3');
            } elseif ($running) {
                $action = esc_html__('Unavailable while running', 'plusum-backups-for-amazon-s3');
            } elseif ($from !== null) {
                $action = sprintf('<a class="button" href="%s">%s</a>', esc_url(self::url(['view' => 'restore', 'id' => $s['id'], 'from' => $from])), esc_html__('Move to this site…', 'plusum-backups-for-amazon-s3'));
            } else {
                $action = sprintf('<a class="button" href="%s">%s</a>', esc_url(self::url(['view' => 'restore', 'id' => $s['id']])), esc_html__('Restore to this point…', 'plusum-backups-for-amazon-s3'));
            }
            printf(
                '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_html(PZS3B_Util::fmt_time((int) $s['time'])),
                esc_html(self::type_label($s['type'])),
                esc_html(PZS3B_Util::size((float) $s['size'])),
                wp_kses_post(implode('<br>', $links)),
                wp_kses_post($action)
            );
        }
        echo '</tbody></table>';
    }

    private static function section_howto(PZS3B_Config $cfg): void
    {
        $bucket = __('bucket-name', 'plusum-backups-for-amazon-s3');
        printf('<h2>%s</h2><p>%s</p>', esc_html__('How to use (WP-CLI)', 'plusum-backups-for-amazon-s3'), esc_html__('The same work can be done from the command line. It runs without the time limit of web pages, so it suits large sites.', 'plusum-backups-for-amazon-s3'));
        echo '<table class="widefat striped" style="max-width:1200px"><tbody>';
        $rows = [
            __('Backup', 'plusum-backups-for-amazon-s3') => 'wp s3backup run',
            __('List', 'plusum-backups-for-amazon-s3') => 'wp s3backup list',
            __('Restore', 'plusum-backups-for-amazon-s3') => 'wp s3backup restore <id>',
            __('Migration (from another site)', 'plusum-backups-for-amazon-s3') => "wp s3backup migrate <id> --from=s3://$bucket/wpbackup/ --new-url=" . self::new_url(),
            __('Undo the restore', 'plusum-backups-for-amazon-s3') => 'wp s3backup rollback',
            __('Finish work that is running', 'plusum-backups-for-amazon-s3') => 'wp s3backup continue',
            __('Delete old backups', 'plusum-backups-for-amazon-s3') => 'wp s3backup prune --dry-run',
            __('Test the S3 connection', 'plusum-backups-for-amazon-s3') => 'wp s3backup test',
        ];
        foreach ($rows as $k => $v) {
            printf('<tr><th style="width:200px">%s</th><td><code>%s</code></td></tr>', esc_html($k), esc_html($v));
        }
        echo '</tbody></table>';
    }

    private static function section_log(PZS3B_Config $cfg): void
    {
        $logs = glob($cfg->base . '/logs/*.log') ?: [];
        if (!$logs) {
            return;
        }
        usort($logs, static function ($a, $b) {
            return filemtime($b) <=> filemtime($a);
        });
        $lines = @file($logs[0], FILE_IGNORE_NEW_LINES) ?: [];
        printf('<h2>%s</h2><p>%s</p>', esc_html__('Latest log', 'plusum-backups-for-amazon-s3'), esc_html($logs[0]));
        echo '<pre style="background:#f6f7f7;padding:12px;max-width:1200px;max-height:360px;overflow:auto">'
            . esc_html(implode("\n", array_slice($lines, -60))) . '</pre>';
    }
}
