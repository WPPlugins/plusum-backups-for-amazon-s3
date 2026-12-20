<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する（記録と WP-CLI にはそのまま書く）

/**
 * このサーバーで動くかの確認（管理画面の「動作の確認」）。
 * どれも読むだけで、何も書き換えない（作業フォルダに書けるかの確認で、小さなファイルを作ってすぐ消すだけ）。
 */
final class PZS3B_Check
{
    public const PING = 'pzs3b_ping';

    /** 自分への呼び出しの確かめ（admin-ajax）。決まった文字を返すだけ。 */
    public static function ping(): void
    {
        wp_die('pzs3b-pong');
    }

    /**
     * @return array<int, array{0:string,1:string,2:string}> 項目、結果（ok / warn / ng）、説明
     */
    public static function run(PZS3B_Config $cfg): array
    {
        $rows = [];
        $add = static function (string $label, string $st, string $detail) use (&$rows): void {
            $rows[] = [$label, $st, $detail];
        };

        // この版を確かめた範囲。それより新しい WordPress・PHP は「注意」にする（動かないとは限らないので、止めはしない）
        /* translators: 1: plugin version, 2: tested WordPress and PHP versions */
        $add(__('This version', 'plusum-backups-for-amazon-s3'), 'ok', sprintf(__('%1$s (tested with %2$s)', 'plusum-backups-for-amazon-s3'), PZS3B_VERSION, self::tested_label()));
        $wpv = (string) get_bloginfo('version');
        $add('WordPress', self::newer_than_tested($wpv, PZS3B_TESTED_WP) ? 'warn' : 'ok', $wpv . self::tested_note($wpv, PZS3B_TESTED_WP, 'WordPress'));
        [$st, $note] = self::php_state(PHP_VERSION);
        $add('PHP', $st, PHP_VERSION . $note);

        // 圧縮（zlib）と、回をまたいだ SHA-256 の計算
        $zlib = function_exists('deflate_init') && function_exists('inflate_init') && function_exists('inflate_get_read_len');
        $add(__('Compression (zlib)', 'plusum-backups-for-amazon-s3'), $zlib ? 'ok' : 'ng', $zlib ? __('Available', 'plusum-backups-for-amazon-s3') : __('Not available. The zlib extension of PHP is required', 'plusum-backups-for-amazon-s3'));
        $hash_ok = false;
        try {
            $ctx = hash_init('sha256');
            hash_update($ctx, 'a');
            $copy = unserialize(serialize($ctx), ['allowed_classes' => ['HashContext']]);
            hash_update($copy, 'b');
            $hash_ok = hash_final($copy) === hash('sha256', 'ab');
        } catch (Throwable $e) {
            $hash_ok = false;
        }
        $add(__('Checksums across steps', 'plusum-backups-for-amazon-s3'), $hash_ok ? 'ok' : 'ng', $hash_ok ? __('Available', 'plusum-backups-for-amazon-s3') : __('Not available on this PHP', 'plusum-backups-for-amazon-s3'));

        // メモリと時間の制限（Web から動くとき）
        $mem = (string) ini_get('memory_limit');
        $mem_mb = self::to_mb($mem);
        $add(__('PHP memory', 'plusum-backups-for-amazon-s3'), $mem_mb < 0 || $mem_mb >= 128 ? 'ok' : 'warn', ($mem === '-1' ? __('Unlimited', 'plusum-backups-for-amazon-s3') : $mem)
            . ($mem_mb >= 0 && $mem_mb < 128 ? __('. This is low; rows with very large values may not fit', 'plusum-backups-for-amazon-s3') : ''));
        $max = (int) ini_get('max_execution_time');
        $add(__('PHP time limit', 'plusum-backups-for-amazon-s3'), 'ok', ($max > 0
            /* translators: %d: number of seconds */
            ? sprintf(__('%d seconds', 'plusum-backups-for-amazon-s3'), $max)
            : __('None', 'plusum-backups-for-amazon-s3'))
            /* translators: %d: number of seconds */
            . sprintf(__('. Work from web pages is split into steps of %d seconds', 'plusum-backups-for-amazon-s3'), (int) PZS3B_Job::budget($cfg)));

        // 作業フォルダ
        $work = __('Work folder', 'plusum-backups-for-amazon-s3');
        try {
            $dir = $cfg->dir('state');
            $t = $dir . '/.write-test-' . getmypid();
            $ok = @file_put_contents($t, 'x') !== false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- 書けるかの確かめ
            wp_delete_file($t);
            $where = $cfg->is_fallback()
                ? __(' (under uploads, protected from the web; the server does not allow a folder outside the public folder)', 'plusum-backups-for-amazon-s3')
                : __(' (outside the public folder)', 'plusum-backups-for-amazon-s3');
            $add($work, $ok ? 'ok' : 'ng', $cfg->base . $where . ($ok ? '' : __('. Not writable', 'plusum-backups-for-amazon-s3')));
        } catch (Throwable $e) {
            $add($work, 'ng', $e->getMessage());
        }

        // バックアップの範囲。WordPress フォルダ（ABSPATH）を丸ごと入れる。wp-content・uploads・plugins を
        // その外に移しているサイト（まれ）は、それぞれ別のアーカイブにして一緒にバックアップする。
        $extra = $cfg->extra_roots();
        if ($extra) {
            $list = [];
            foreach ($extra as $e) {
                $list[] = $e['label'] . ' (' . $e['path'] . ')';
            }
            $add(
                __('Backup scope', 'plusum-backups-for-amazon-s3'),
                'ok',
                sprintf(
                    /* translators: 1: the WordPress folder path, 2: a list of folders outside it that are also included */
                    __('The WordPress folder (%1$s), and these folders outside it, which are also backed up: %2$s.', 'plusum-backups-for-amazon-s3'),
                    rtrim($cfg->docroot, '/'),
                    implode(', ', $list)
                )
            );
        }

        // 空き容量（バックアップは 1〜2 区切り分、戻すときは取り寄せたものと展開したものの分が要る）
        $space = __('Free space', 'plusum-backups-for-amazon-s3');
        $free = PZS3B_Util::free_space($cfg->base);
        $last = (float) ($cfg->read_status()['backup']['size'] ?? 0);
        if ($free === null) {
            $add($space, 'warn', __('Unknown', 'plusum-backups-for-amazon-s3'));
        } else {
            /* translators: %s: free space */
            $detail = sprintf(__('%s left', 'plusum-backups-for-amazon-s3'), PZS3B_Util::size($free));
            $enough = $last <= 0 || $free >= $last * 3 + 268435456;
            if ($last > 0) {
                $detail .= $enough
                    /* translators: %s: size of the last backup */
                    ? sprintf(__('. Enough to back up and to restore the last backup (%s)', 'plusum-backups-for-amazon-s3'), PZS3B_Util::size($last))
                    /* translators: %s: size of the last backup */
                    : sprintf(__('. Enough to back up. To restore, about three times the last backup (%s) is needed', 'plusum-backups-for-amazon-s3'), PZS3B_Util::size($last));
            }
            $add($space, $enough ? 'ok' : 'warn', $detail);
        }

        // S3
        $conn = __('S3 connection', 'plusum-backups-for-amazon-s3');
        if ($cfg->s3_ready()) {
            try {
                $cfg->s3()->list_objects((string) $cfg->c['prefix'], 1);
                /* translators: %s: s3://bucket/prefix/ */
                $add($conn, 'ok', sprintf(__('%s is readable', 'plusum-backups-for-amazon-s3'), 's3://' . $cfg->c['bucket'] . '/' . $cfg->c['prefix']));
            } catch (PZS3B_S3_Error $e) {
                $add($conn, 'ng', PZS3B_Settings::s3_message($e));
            } catch (Throwable $e) {
                $add($conn, 'ng', $e->getMessage() . __(' (outgoing connections may be blocked)', 'plusum-backups-for-amazon-s3'));
            }
            $ks = PZS3B_Settings::key_scope((string) $cfg->c['region'], (string) $cfg->c['access_key'], (string) $cfg->c['secret_key']);
            $strong = in_array($ks['scope'], ['admin', 's3all', 'root'], true);
            $restricted = ($cfg->c['key_policy'] ?? 'any') === 'restricted';
            $st = $ks['scope'] === 'limited' ? 'ok' : (($strong && $restricted) || $ks['scope'] === 'root' ? 'ng' : 'warn');
            $add(__('Key permissions', 'plusum-backups-for-amazon-s3'), $st, PZS3B_Settings::scope_label($ks['scope']) . ($ks['arn'] ? self::paren($ks['arn']) : '')
                . ($ks['scope'] === 'limited' ? __('. This is a best-effort estimate: AWS does not always reveal a key\'s full permissions, so a broadly privileged key can be reported as limited', 'plusum-backups-for-amazon-s3') : '')
                . ($strong && $restricted ? __('. A broadly privileged key is refused when it can be identified as such; replace it with a dedicated key', 'plusum-backups-for-amazon-s3') : '')
                . ($strong && !$restricted && $ks['scope'] !== 'root' ? __('. Usable as a simple key (a leaked key reaches widely, so a dedicated key is recommended)', 'plusum-backups-for-amazon-s3') : ''));
        } else {
            $add($conn, 'warn', __('Not set up yet (enter the bucket and key on the settings screen)', 'plusum-backups-for-amazon-s3'));
        }

        // 自分への呼び出し（小分けの続きを起こすのに使う）
        $r = wp_remote_post(admin_url('admin-ajax.php'), [
            'timeout' => 10,
            'sslverify' => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress 本体の名前
            'body' => ['action' => self::PING],
        ]);
        $loop_ok = !is_wp_error($r) && trim((string) wp_remote_retrieve_body($r)) === 'pzs3b-pong';
        $add(__('Requests to itself (loopback)', 'plusum-backups-for-amazon-s3'), $loop_ok ? 'ok' : 'warn', $loop_ok
            ? __('Work continues in the background right away', 'plusum-backups-for-amazon-s3')
            : __('Do not get through. Work continues from the WordPress schedule and while the admin screen is open; registering the server cron line on the settings screen is recommended', 'plusum-backups-for-amazon-s3')
                . (is_wp_error($r) ? self::paren($r->get_error_message()) : ''));

        // WordPress の予約とサーバーの cron
        $last_cli = PZS3B_Schedule::last_cli_cron();
        $disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        if ($last_cli !== null && time() - $last_cli < 3 * 3600) {
            /* translators: %s: date and time */
            $add(__('Schedule', 'plusum-backups-for-amazon-s3'), 'ok', sprintf(__('The server cron runs wp-cron.php (last %s)', 'plusum-backups-for-amazon-s3'), wp_date('Y-m-d H:i', $last_cli)));
        } elseif ($disabled) {
            $add(__('Schedule', 'plusum-backups-for-amazon-s3'), 'warn', __('DISABLE_WP_CRON is set, but wp-cron.php has not run from the server cron recently. Automatic backups do not run; register the line shown on the settings screen', 'plusum-backups-for-amazon-s3'));
        } else {
            $add(__('Schedule', 'plusum-backups-for-amazon-s3'), 'ok', __('Runs when the site gets a visit. To run on time, register the line shown on the settings screen in the server cron', 'plusum-backups-for-amazon-s3'));
        }
        return $rows;
    }

    /** 名前や数字のあとに付けるかっこ（日本語では全角の「（）」） */
    private static function paren(string $s): string
    {
        /* translators: %s: a value shown in parentheses after a name or number */
        return sprintf(_x(' (%s)', 'value in parentheses', 'plusum-backups-for-amazon-s3'), $s);
    }

    /** 確かめた WordPress と PHP（表示用） */
    public static function tested_label(): string
    {
        /* translators: 1: WordPress version, 2: PHP version */
        return sprintf(__('WordPress %1$s and PHP %2$s', 'plusum-backups-for-amazon-s3'), PZS3B_TESTED_WP, PZS3B_TESTED_PHP);
    }

    /**
     * 確かめた範囲より新しいかどうか。比べるのは「大きい版.小さい版」だけ（7.1.5 は 7.1 の範囲、7.2-beta1 は 7.2）。
     */
    public static function newer_than_tested(string $running, string $tested): bool
    {
        $m = [];
        if (!preg_match('/^(\d+)\.(\d+)/', $running, $m)) {
            return false;
        }
        return version_compare($m[1] . '.' . $m[2], $tested, '>');
    }

    /**
     * このサイトで、確かめた範囲より新しいもの。各画面の上の注意に使う。
     *
     * @return string[] 例 ['WordPress 7.2', 'PHP 8.4.1']
     */
    public static function beyond_tested(): array
    {
        $out = [];
        $wp = (string) get_bloginfo('version');
        if (self::newer_than_tested($wp, PZS3B_TESTED_WP)) {
            $out[] = 'WordPress ' . $wp;
        }
        if (self::newer_than_tested(PHP_VERSION, PZS3B_TESTED_PHP)) {
            $out[] = 'PHP ' . PHP_VERSION;
        }
        return $out;
    }

    /** @return array{0:string,1:string} PHP の結果と、説明に足す文 */
    private static function php_state(string $ver): array
    {
        if (version_compare($ver, '8.0', '<')) {
            return ['ng', __(' (8.0 or later is required)', 'plusum-backups-for-amazon-s3')];
        }
        $note = self::tested_note($ver, PZS3B_TESTED_PHP, 'PHP');
        return [$note === '' ? 'ok' : 'warn', $note];
    }

    /** 確かめた範囲より新しいときの説明（範囲の中なら空） */
    private static function tested_note(string $running, string $tested, string $name): string
    {
        if (!self::newer_than_tested($running, $tested)) {
            return '';
        }
        /* translators: 1: WordPress or PHP, 2: tested version */
        return sprintf(__('. This version has been tested up to %1$s %2$s. A newer version is recommended (if you keep using this one, check that "Back up now" succeeds)', 'plusum-backups-for-amazon-s3'), $name, $tested);
    }

    /** "128M" などを MB に（制限なしは -1） */
    private static function to_mb(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (float) $v;
        switch (strtoupper(substr($v, -1))) {
            case 'G':
                return (int) ($n * 1024);
            case 'M':
                return (int) $n;
            case 'K':
                return (int) ($n / 1024);
        }
        return (int) ($n / 1048576);
    }
}
