<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する（記録と WP-CLI にはそのまま書く）

/**
 * バックアップの予定（WordPress の予約 WP-Cron）。
 *
 *   wp  … WordPress の予約。サイトにアクセスがあったときに動くので、時刻どおりに動かすには、
 *         サーバーの cron に「wp-cron.php を 15 分ごとに動かす 1 行」を登録してもらう（このプラグインは crontab を書き換えない）
 *   off … 自動では取らない
 *
 * 予定は設定ファイルに控える（停止すると WordPress の予約を外し、有効にすると戻す）。
 */
final class PZS3B_Schedule
{
    public const HOOK = 'pzs3b_scheduled_backup';
    private const CLI_CRON_OPTION = 'pzs3b_cli_cron';

    /** @return array{mode:string,freq:string,hour:int,minute:int,weekday:int} */
    public static function defaults(): array
    {
        return ['mode' => 'wp', 'freq' => 'daily', 'hour' => 3, 'minute' => 0, 'weekday' => 0];
    }

    /**
     * 画面から来た値を確かめる。
     *
     * @return array{values:array,errors:string[]}
     */
    public static function validate(array $in): array
    {
        $v = self::defaults();
        $errors = [];
        // 前の版の「サーバーの cron」（server）は、WordPress の予約（wp）に移す
        $v['mode'] = (string) ($in['mode'] ?? 'wp');
        if ($v['mode'] === 'server') {
            $v['mode'] = 'wp';
        }
        if (!in_array($v['mode'], ['wp', 'off'], true)) {
            $errors[] = __('The schedule method is not valid.', 'plusum-backups-for-amazon-s3');
        }
        $v['freq'] = (string) ($in['freq'] ?? 'daily');
        if (!in_array($v['freq'], ['daily', 'weekly'], true)) {
            $errors[] = __('The frequency is not valid.', 'plusum-backups-for-amazon-s3');
        }
        foreach (['hour' => 23, 'minute' => 59, 'weekday' => 6] as $k => $max) {
            $s = trim((string) ($in[$k] ?? '0'));
            if (!ctype_digit($s) || (int) $s > $max) {
                $errors[] = __('The time or day of the week is not valid.', 'plusum-backups-for-amazon-s3');
                break;
            }
            $v[$k] = (int) $s;
        }
        return ['values' => $v, 'errors' => $errors];
    }

    public static function describe(array $s): string
    {
        global $wp_locale;
        if (($s['mode'] ?? '') === 'off') {
            return __('Do not back up automatically', 'plusum-backups-for-amazon-s3');
        }
        $time = sprintf('%d:%02d', $s['hour'], $s['minute']);
        if ($s['freq'] === 'weekly') {
            $day = $wp_locale->get_weekday((int) $s['weekday']); // 曜日の名前は WordPress の訳を使う（0 = 日曜日）
            /* translators: 1: day of the week, 2: time such as 3:00 */
            $when = sprintf(__('Weekly on %1$s at %2$s', 'plusum-backups-for-amazon-s3'), $day, $time);
        } else {
            /* translators: %s: time such as 3:00 */
            $when = sprintf(__('Daily at %s', 'plusum-backups-for-amazon-s3'), $time);
        }
        return $when . __(' (WordPress schedule)', 'plusum-backups-for-amazon-s3');
    }

    /**
     * 予定を保存して、WordPress の予約に反映する。
     *
     * @return array{ok:bool,errors:string[],notes:string[]}
     */
    public static function save(PZS3B_Config $cfg, array $s): array
    {
        $r = ['ok' => true, 'errors' => [], 'notes' => []];
        $cfg->save(['schedule' => $s], true);
        self::wp_sync($s);
        if ($s['mode'] === 'wp') {
            $next = wp_next_scheduled(self::HOOK);
            /* translators: %s: date and time of the next run */
            $r['notes'][] = sprintf(__('Added to the WordPress schedule. The next run is around %s (it runs when the site gets a visit).', 'plusum-backups-for-amazon-s3'), $next ? wp_date('Y-m-d H:i', $next) : __('(unknown)', 'plusum-backups-for-amazon-s3'));
        }
        return $r;
    }

    /** WordPress の予約を、予定に合わせる（wp 以外なら外す）。 */
    public static function wp_sync(array $s): void
    {
        wp_clear_scheduled_hook(self::HOOK);
        if (($s['mode'] ?? '') !== 'wp') {
            return;
        }
        $tz = wp_timezone();
        $now = new DateTimeImmutable('now', $tz);
        $next = $now->setTime((int) $s['hour'], (int) $s['minute']);
        if ($s['freq'] === 'weekly') {
            $diff = ((int) $s['weekday'] - (int) $now->format('w') + 7) % 7;
            $next = $next->modify("+{$diff} days");
            if ($next <= $now) {
                $next = $next->modify('+7 days');
            }
        } elseif ($next <= $now) {
            $next = $next->modify('+1 day');
        }
        wp_schedule_event($next->getTimestamp(), $s['freq'] === 'weekly' ? 'weekly' : 'daily', self::HOOK);
    }

    /** WordPress の予約から呼ばれる: バックアップを始める（Web なら 1 回分進めて残りは裏で、コマンドの行なら最後まで）。 */
    public static function on_wp_cron(): void
    {
        try {
            $cfg = PZS3B_Config::load(true);
        } catch (Throwable $e) {
            return;
        }
        $s = $cfg->c['schedule'] ?? null;
        if (!is_array($s) || ($s['mode'] ?? '') !== 'wp') {
            wp_clear_scheduled_hook(self::HOOK); // 予定が変わっていたら外す
            return;
        }
        try {
            PZS3B_Job::begin($cfg, 'wpcron', false);
        } catch (Throwable $e) {
            // 別のバックアップが進んでいるときなど。次の予定でまた取る
        }
    }

    /**
     * 今の状態（画面に出す）。
     *
     * @return array{saved:?array,wp_next:?int}
     */
    public static function status(PZS3B_Config $cfg): array
    {
        return [
            'saved' => is_array($cfg->c['schedule'] ?? null) ? array_merge(self::defaults(), $cfg->c['schedule']) : null,
            'wp_next' => wp_next_scheduled(self::HOOK) ?: null,
        ];
    }

    /** プラグインを停止したとき: WordPress の予約を外す（予定は設定ファイルに残るので、有効にすると戻る）。 */
    public static function on_deactivate(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
        wp_unschedule_hook(PZS3B_Job::HOOK);
    }

    /** プラグインを有効にしたとき・版が変わったとき: 保存してある予定を WordPress の予約に戻す。 */
    public static function on_activate(): void
    {
        try {
            $cfg = PZS3B_Config::load(false);
            $s = $cfg->c['schedule'] ?? null;
            if (!is_array($s)) {
                return;
            }
            $s = array_merge(self::defaults(), $s);
            if ($s['mode'] === 'server') {
                // 前の版の「サーバーの cron」は、WordPress の予約に移す
                $s['mode'] = 'wp';
                $cfg->save(['schedule' => $s]);
            }
            self::wp_sync($s);
        } catch (Throwable $e) {
            // 有効化そのものは止めない
        }
    }

    /** 版が変わったら（ファイルを入れ替えただけで有効化の処理が動かなかったときも）、予定を戻す。 */
    public static function maybe_upgrade(): void
    {
        if (get_option('pzs3b_version') === PZS3B_VERSION) {
            return;
        }
        update_option('pzs3b_version', PZS3B_VERSION, true); // 毎回読むので、まとめて読み込まれる側に置く
        self::on_activate();
    }

    // ---------------------------------------------------------------------
    // サーバーの cron の案内（このプラグインは crontab を書き換えない）

    /** サーバーの cron に貼る 1 行（15 分ごとに WordPress の予約を動かす。コマンドの行なので時間の制限なし）。 */
    public static function cron_command(PZS3B_Config $cfg): string
    {
        return '*/15 * * * * ' . escapeshellarg(self::cli_php()) . ' ' . escapeshellarg(rtrim(ABSPATH, '/') . '/wp-cron.php') . ' > /dev/null 2>&1';
    }

    /** コマンドを登録できないとき（外部の cron サービスなど）に開いてもらう URL。 */
    public static function cron_url(): string
    {
        return site_url('wp-cron.php');
    }

    /** コマンドの行で使う PHP の場所。今このサイトを動かしている PHP（同じ版）を探す。分からなければ php。 */
    public static function cli_php(): string
    {
        $bin = (string) PHP_BINARY;
        if ($bin !== '') {
            if (PHP_SAPI === 'cli' && @is_executable($bin)) {
                return $bin;
            }
            // php-cgi・php-fpm の隣、または一つ上の bin（php-fpm は sbin にあることが多い）
            foreach ([dirname($bin) . '/php', dirname($bin, 2) . '/bin/php'] as $guess) {
                if ($guess !== $bin && @is_executable($guess)) {
                    return $guess;
                }
            }
        }
        return 'php';
    }

    /** wp-cron.php がコマンドの行から動いたことを控える（画面に「サーバーの cron から最後に動いた時刻」を出す）。 */
    public static function note_cli_cron(): void
    {
        if (time() - (int) get_option(self::CLI_CRON_OPTION, 0) > 60) {
            update_option(self::CLI_CRON_OPTION, time(), false);
        }
    }

    public static function last_cli_cron(): ?int
    {
        $t = (int) get_option(self::CLI_CRON_OPTION, 0);
        return $t > 0 ? $t : null;
    }
}
