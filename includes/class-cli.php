<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput -- WP-CLI の画面（端末）に出す文で、HTML ではない

/**
 * Plusum Backups for Amazon S3 の WP-CLI のコマンド。どれも管理画面と同じ作り（小分けに進めるジョブ）で動く。
 * コマンドの行から動かすと、時間の制限がないので区切らずに最後まで進める。
 *
 * ## EXAMPLES
 *
 *     wp s3backup run
 *     wp s3backup list
 *     wp s3backup restore 20261126-030001
 *     wp s3backup migrate 20261126-030001 --from=s3://bucket/wpbackup/ --new-url=https://example.com
 *     wp s3backup rollback
 */
class PZS3B_CLI
{
    /**
     * バックアップを取って S3 に送ります。
     *
     * ## OPTIONS
     *
     * [--background]
     * : 始めるだけで、続きは裏で進めます（自分への呼び出しと WordPress の予約）。
     */
    public function run($args, $assoc)
    {
        try {
            $cfg = PZS3B_Config::load(true);
            $bg = self::flag($assoc, 'background');
            $j = PZS3B_Job::begin($cfg, 'cli', $bg);
            if ($bg) {
                WP_CLI::success("始めました（{$j['id']}）。続きは裏で進みます");
                return;
            }
            self::report($cfg, 'backup', $j['id']);
        } catch (Throwable $e) {
            WP_CLI::error($e->getMessage());
        }
    }

    /**
     * バックアップから戻します。戻す前に今の状態をサーバー内に控えるので、rollback で元に戻せます。
     *
     * ## OPTIONS
     *
     * <id>
     * : 戻すバックアップの ID（list で確かめる）。
     *
     * [--only=<what>]
     * : db（データベースだけ）か files（ファイルだけ）。
     *
     * [--force]
     * : wp-config.php の接続設定が今と違っても進めます。
     *
     * [--background]
     * : 始めるだけで、続きは裏で進めます。
     */
    public function restore($args, $assoc)
    {
        $this->start_restore($assoc, [
            'sub' => 'restore',
            'id' => (string) $args[0],
            'only' => (string) ($assoc['only'] ?? 'all'),
            'force' => self::flag($assoc, 'force'),
            'trigger' => 'cli',
        ]);
    }

    /**
     * 別のサーバーや別のドメインに移します（複製を作ります）。
     *
     * 移転先には先に WordPress とこのプラグインを入れておきます（データベースと wp-config.php を作るため）。
     * その接続設定を残したまま、バックアップのファイルとデータベースを入れ、URL や場所が変わるときは置き換えます。
     *
     * ## OPTIONS
     *
     * <id>
     * : 使うバックアップの ID。
     *
     * [--from=<s3url>]
     * : バックアップの置き場所（例 s3://bucket/wpbackup/）。省略するとこのサイトの設定のもの。
     *
     * [--new-url=<url>]
     * : 移転先のサイトの URL（例 https://example.com）。省略するとバックアップと同じ URL。WP-CLI では --url が全体の指定なので、この名前にしています。
     *
     * [--noindex]
     * : 検索エンジンに載せない設定にします（試験用の複製に）。
     *
     * [--force]
     * : 注意が出ても進めます。
     *
     * [--background]
     * : 始めるだけで、続きは裏で進めます。
     */
    public function migrate($args, $assoc)
    {
        $this->start_restore($assoc, [
            'sub' => 'migrate',
            'id' => (string) $args[0],
            'from' => isset($assoc['from']) ? (string) $assoc['from'] : null,
            'url' => isset($assoc['new-url']) ? (string) $assoc['new-url'] : null,
            'noindex' => self::flag($assoc, 'noindex'),
            'force' => self::flag($assoc, 'force'),
            'trigger' => 'cli',
        ]);
    }

    /**
     * 復元を取り消して、戻す前の状態にします。
     *
     * ## OPTIONS
     *
     * [<point>]
     * : 控えの名前（status で確かめる）。省略すると、まだ使っていないいちばん新しい控え。
     *
     * [--background]
     * : 始めるだけで、続きは裏で進めます。
     */
    public function rollback($args, $assoc)
    {
        $this->start_restore($assoc, ['sub' => 'rollback', 'point' => $args[0] ?? null, 'trigger' => 'cli']);
    }

    /**
     * 進んでいるバックアップ・復元を、この場で最後まで進めます。
     *
     * @subcommand continue
     */
    public function continue_($args, $assoc)
    {
        try {
            $cfg = PZS3B_Config::load(false);
            $j = PZS3B_Job::load($cfg);
            if ($j === null) {
                WP_CLI::log('進んでいるものはありません');
                return;
            }
            PZS3B_Job::continue_job($cfg, true);
            self::report($cfg, PZS3B_Job::is_restore($j) ? 'restore' : 'backup', (string) $j['id']);
        } catch (Throwable $e) {
            WP_CLI::error($e->getMessage());
        }
    }

    /**
     * 進んでいるバックアップ・復元をやめます（データベースを入れ替えたあとの復元はやめられません）。
     */
    public function stop($args, $assoc)
    {
        try {
            $r = PZS3B_Job::cancel(PZS3B_Config::load(false));
        } catch (Throwable $e) {
            WP_CLI::error($e->getMessage());
        }
        $msg = [
            'ok' => 'やめました',
            'none' => '進んでいるものはありません',
            'busy' => '今ちょうど処理をしています。数秒待ってから、もう一度やってください',
            'late' => 'データベースはもう入れ替わっているので、やめられません。まもなく終わります',
        ];
        WP_CLI::log($msg[$r] ?? $r);
    }

    /**
     * S3 にあるこのプラグインのバックアップのうち、古い世代を消します（バックアップの成功後にも自動で行います）。
     *
     * ## OPTIONS
     *
     * [--keep=<n>]
     * : 残す世代の数（省略すると設定の keep）。
     *
     * [--dry-run]
     * : 消さずに、消す予定のものだけを出します。
     */
    public function prune($args, $assoc)
    {
        $done = [];
        $dry = self::flag($assoc, 'dry-run');
        try {
            $cfg = PZS3B_Config::load(true);
            $keep = isset($assoc['keep']) ? (int) $assoc['keep'] : (int) $cfg->c['keep'];
            $lock = $cfg->lock();
            try {
                $log = new PZS3B_Log($dry ? null : $cfg->dir('logs') . '/prune-' . PZS3B_Util::now('Ymd-His') . '.log');
                $done = (new PZS3B_Backup($cfg))->prune($keep, $dry, $log);
            } finally {
                $cfg->unlock($lock);
            }
        } catch (Throwable $e) {
            WP_CLI::error($e->getMessage());
        }
        WP_CLI::success(($dry ? '消す予定: ' : '消しました: ') . count($done) . ' 件');
    }

    /**
     * S3 にあるバックアップの一覧を出します。
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table / json / csv
     *
     * @subcommand list
     */
    public function list_($args, $assoc)
    {
        try {
            $sets = PZS3B_Catalog::s3_sets(PZS3B_Config::load(true));
        } catch (Throwable $e) {
            WP_CLI::error($e->getMessage());
        }
        $rows = [];
        foreach ($sets as $s) {
            $rows[] = [
                'id' => $s['id'],
                'when' => PZS3B_Util::fmt_time((int) $s['time']),
                'size' => PZS3B_Util::size((float) $s['size']),
                'state' => $s['complete'] ? '使える' : '途中で終了',
            ];
        }
        \WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, ['id', 'when', 'size', 'state']);
    }

    /**
     * 設定・最後のバックアップ・進んでいるもの・復元の控えを出します。
     */
    public function status($args, $assoc)
    {
        try {
            $cfg = PZS3B_Config::load(false);
        } catch (Throwable $e) {
            WP_CLI::error($e->getMessage());
        }
        WP_CLI::log('設定ファイル: ' . $cfg->file . ($cfg->has_file ? '' : '（まだありません）'));
        WP_CLI::log('作業フォルダ: ' . $cfg->base);
        WP_CLI::log('置き場所: ' . ($cfg->s3_ready() ? 's3://' . $cfg->c['bucket'] . '/' . $cfg->c['prefix'] . '（' . $cfg->c['region'] . '）' : '（未設定）'));
        $sched = PZS3B_Schedule::status($cfg);
        WP_CLI::log('自動の予定: ' . ($sched['saved'] ? PZS3B_Schedule::describe($sched['saved']) : '（未設定）')
            . ($sched['wp_next'] ? '、次は ' . wp_date('Y-m-d H:i', $sched['wp_next']) : ''));
        $j = PZS3B_Job::load($cfg);
        WP_CLI::log('進んでいるもの: ' . ($j === null ? 'なし' : ((PZS3B_Job::is_restore($j) ? $j['sub'] : 'backup') . ' ' . $j['id'] . '（段階 ' . $j['phase'] . '）')));
        $st = $cfg->read_status();
        if (!empty($st['backup'])) {
            $b = $st['backup'];
            WP_CLI::log(sprintf(
                '最後のバックアップ: %s %s（%s）%s',
                $b['id'] ?? '',
                self::result_label((string) ($b['result'] ?? '')),
                isset($b['size']) ? PZS3B_Util::size((float) $b['size']) : '-',
                isset($b['error']) ? ' ' . $b['error'] : ''
            ));
        }
        $points = PZS3B_Restore::points($cfg);
        if ($points) {
            WP_CLI::log('復元前の控え（rollback で使う）:');
            foreach ($points as $p) {
                WP_CLI::log(sprintf('  %s  元: %s%s', $p['name'], $p['meta']['source'] ?? '', empty($p['meta']['rolled_back']) ? '' : '（使用済み）'));
            }
        }
    }

    /**
     * S3 につながるか確かめます（小さな確認用ファイルを置いて、読み戻します）。
     */
    public function test($args, $assoc)
    {
        try {
            $cfg = PZS3B_Config::load(true);
            $s3 = $cfg->s3();
            $n = count($s3->list_objects((string) $cfg->c['prefix'], 5));
            WP_CLI::log("一覧: できました（先頭 {$n} 件を確認）");
            $key = $cfg->c['prefix'] . '.connection-test';
            $body = 'pz-s3-backup ' . gmdate('c') . ' ' . bin2hex(random_bytes(4));
            $s3->put_string($key, $body, 'text/plain');
            WP_CLI::log('書き込み: できました');
            if ($s3->get_string($key) !== $body) {
                WP_CLI::error('読み戻した中身が一致しません');
            }
            WP_CLI::log('読み込み: できました');
            $arn = PZS3B_S3::caller_arn((string) $cfg->c['region'], (string) $cfg->c['access_key'], (string) $cfg->c['secret_key']);
            WP_CLI::log('キーの持ち主: ' . ($arn ?? '（確かめられませんでした）'));
        } catch (Throwable $e) {
            WP_CLI::error($e->getMessage());
        }
        WP_CLI::success('S3 につながりました');
    }

    // ---------------------------------------------------------------------

    private function start_restore(array $assoc, array $o): void
    {
        try {
            $cfg = PZS3B_Config::load(true);
            $bg = self::flag($assoc, 'background');
            $j = PZS3B_Job::begin_restore($cfg, $o, $bg);
            if ($bg) {
                WP_CLI::success("始めました（{$j['id']}）。続きは裏で進みます");
                return;
            }
            self::report($cfg, 'restore', $j['id']);
        } catch (Throwable $e) {
            WP_CLI::error($e->getMessage());
        }
    }

    /** 終わったあとの結果を出す（失敗なら止める）。 */
    private static function report(PZS3B_Config $cfg, string $key, string $id): void
    {
        $st = $cfg->read_status()[$key] ?? [];
        if (($st['result'] ?? '') === 'error') {
            WP_CLI::error('失敗しました: ' . ($st['error'] ?? ''));
        }
        if (($st['result'] ?? '') === 'running') {
            WP_CLI::warning("まだ進んでいます（{$id}）");
            return;
        }
        WP_CLI::success("終わりました（{$id}、" . self::result_label((string) ($st['result'] ?? '')) . '）');
    }

    private static function flag(array $assoc, string $name): bool
    {
        return (bool) \WP_CLI\Utils\get_flag_value($assoc, $name, false);
    }

    private static function result_label(string $r): string
    {
        return ['ok' => '成功', 'warning' => '成功（警告あり）', 'error' => '失敗', 'running' => '進行中'][$r] ?? $r;
    }
}
