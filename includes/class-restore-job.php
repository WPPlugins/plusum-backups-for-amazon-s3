<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する（記録と WP-CLI にはそのまま書く）
// phpcs:disable WordPress.WP.AlternativeFunctions -- 作業フォルダ（公開フォルダの外のことが多い）の大きなファイルを少しずつ読み書きする。WP_Filesystem は使えない場所があり、流して読み書きもできないため

/**
 * 戻す・移す・取り消す（PHP だけ。WordPress の中で、小分けに進める）。進め方は PZS3B_Job と同じ（kind = restore）。
 *
 * 流れ（戻す・移す）:
 *   fetch     S3 から 16MB ずつ取り寄せ、大きさと SHA-256 を manifest と照らす
 *   extract   ファイルを作業フォルダに展開する
 *   mprep     （移すとき）展開した wp-config.php を移転先のデータベースに向け、URL と場所を書き換える
 *   rbdump    今のデータベースを書き出して控える（取り消しに使う）
 *   import    バックアップのデータベースを、一時の名前の表（pzr_）に入れる。サイトは今のまま動く
 *   replace   （移すとき）一時の表の中の URL と場所を置き換える
 *   fix       一時の表で、このプラグインが有効のままになるようにする（移すときは検索エンジンの設定も）
 *   swapdb    表の名前を一度に入れ替える（今の表は消す。控えは rbdump のもの）
 *   swapfiles 公開フォルダを入れ替える（今のものは控えに移す。このプラグインは今の版を使う）
 * 取り消すときは、控えのデータベースを import → fix → swapdb し、控えのフォルダと入れ替える。
 */
final class PZS3B_Restore_Job
{
    private const CHUNK = 16777216;
    /** 一時の表の接頭辞（入れ替えるまでサイトは使わない）と、入れ替えで外した今の表の接頭辞 */
    public const TMP = 'pzr_';
    public const OLD = 'pzo_';

    // ------------------------------------------------------------------ 始める

    /**
     * 戻す・移すを始める。確かめて進められないときは例外（何も書き換えていない）。
     *
     * @param array{sub:string,id:string,only?:string,from?:?string,url?:?string,noindex?:bool,force?:bool,trigger?:string} $o
     */
    public static function start(PZS3B_Config $cfg, array $o): array
    {
        global $wpdb;
        $sub = $o['sub'] === 'migrate' ? 'migrate' : 'restore';
        $only = $sub === 'migrate' ? 'all' : (string) ($o['only'] ?? 'all');
        if (!in_array($only, ['all', 'db', 'files'], true)) {
            throw new InvalidArgumentException('only must be all, db or files.');
        }
        $force = !empty($o['force']);
        $from = $o['from'] ?? null;
        $src = PZS3B_Restore::source_config($cfg, $from);
        $src->require_s3();
        $lock = $cfg->lock();
        try {
            self::refuse_if_busy($cfg);
            $set = null;
            foreach (PZS3B_Catalog::s3_sets($src) as $s) {
                if ($s['id'] === $o['id'] && $s['type'] === 'own') {
                    $set = $s;
                }
            }
            if ($set === null) {
                throw new RuntimeException("バックアップが見つかりません: {$o['id']}");
            }
            if (!$set['complete']) {
                throw new RuntimeException("このバックアップは途中で終わっているので使えません: {$o['id']}");
            }
            $man = PZS3B_Restore::fetch_manifest($src, $set);
            if ($man === null) {
                throw new RuntimeException('manifest.json を読めません');
            }
            $do_db = $only !== 'files';
            $do_files = $only !== 'db';
            $warnings = [];
            $main = null;
            foreach ((array) $man['databases'] as $d) {
                if ((string) $d['rel'] === '') {
                    $main = $d;
                } elseif ($do_db) {
                    $warnings[] = sprintf('%s/ の WordPress のデータベースは戻しません（このプラグインが入っている WordPress のものだけを戻します）', $d['rel']);
                }
            }
            if ($do_db && $main === null) {
                throw new RuntimeException('このバックアップには、この WordPress のデータベースが入っていません');
            }
            if ($do_files && empty($man['files']['name'])) {
                throw new RuntimeException('このバックアップにはファイルが入っていません');
            }
            $prefix = $main !== null ? (string) $main['prefix'] : (string) $wpdb->base_prefix;
            $mig = null;
            if ($sub === 'migrate') {
                $plan = PZS3B_Restore::plan_migration($cfg, $src, $man, PZS3B_Restore::installs($cfg->docroot), $o['url'] ?? null);
                if ($plan['errors']) {
                    throw new RuntimeException(implode(' ', $plan['errors']));
                }
                if ($plan['cautions'] && !$force) {
                    throw new RuntimeException(implode(' ', $plan['cautions']));
                }
                $db = null;
                foreach ($plan['targets'] as $t) {
                    if ((string) $t['info']['rel'] === '') {
                        $db = $t['db'];
                    }
                }
                if ($db === null) {
                    throw new RuntimeException('移転先のデータベースが分かりません');
                }
                $mig = [
                    'old_url' => $plan['old_url'], 'new_url' => $plan['new_url'],
                    'old_root' => $plan['old_root'], 'new_root' => $plan['new_root'],
                    'pairs' => $plan['pairs'], 'new_prefix' => $plan['new_prefix'],
                    'noindex' => !empty($o['noindex']), 'db' => $db, 'notes' => $plan['notes'],
                ];
            } elseif ($do_db && !$do_files && $prefix !== (string) $wpdb->base_prefix) {
                throw new RuntimeException("表の接頭辞がバックアップ時と違います（今 {$wpdb->base_prefix} / バックアップ {$prefix}）。データベースだけを戻すことはできません。");
            }

            $ts = PZS3B_Util::now('Ymd-His');
            $work = PZS3B_Util::mkdir($cfg->dir('work') . "/restore-$ts");
            $dl = [];
            if ($do_db) {
                $dl[$main['name']] = self::dl_item($src, $set, $main);
            }
            if ($do_files) {
                $dl[$man['files']['name']] = self::dl_item($src, $set, $man['files']);
                // 公開フォルダの外のフォルダ（ext-*.tar.gz）。同じサーバーに戻すときだけ取り寄せて元の場所へ戻す。
                if ($sub === 'restore') {
                    foreach ((array) ($man['extras'] ?? []) as $ex) {
                        if (!empty($ex['name'])) {
                            $dl[$ex['name']] = self::dl_item($src, $set, $ex);
                        }
                    }
                } elseif ($sub === 'migrate') {
                    // 移転では、外のフォルダの場所は移転先と違うことがあるので自動では戻さない（手で配置してもらう）
                    foreach ((array) ($man['extras'] ?? []) as $ex) {
                        $warnings[] = sprintf('公開フォルダの外のフォルダ（%s: %s）は、移転先では自動で戻しません。必要ならバックアップから手で配置してください。', (string) ($ex['label'] ?? ''), (string) ($ex['path'] ?? ''));
                    }
                }
            }
            $j = [
                'kind' => 'restore',
                'sub' => $sub,
                'id' => $ts,
                'source' => $set['id'],
                'source_time' => (int) $set['time'],
                'trigger' => (string) ($o['trigger'] ?? 'admin'),
                'started' => time(),
                'touched' => time(),
                'attempts' => 0,
                'steps' => 0,
                'token' => bin2hex(random_bytes(16)),
                'work' => $work,
                'log' => $cfg->dir('logs') . "/{$sub}-$ts.log",
                'warnings' => $warnings,
                'cleanup' => [],
                'phase' => 'fetch',
                'src' => ['bucket' => (string) $src->c['bucket'], 'prefix' => (string) $src->c['prefix'], 'from' => $from],
                'only' => $only,
                'do_db' => $do_db,
                'do_files' => $do_files,
                'force' => $force,
                'man' => $man,
                'prefix' => $prefix,
                'dl' => $dl,
                'stage' => "$work/stage",
                'mig' => $mig,
                'rb' => $cfg->dir('rollback') . "/$ts",
                'sql' => null,
                'tar' => null,
                'rep' => null,
            ];
            self::save_job($cfg, $j);
            $log = new PZS3B_Log($j['log']);
            $log->info(sprintf('%s バックアップ %s（%s 時点）', $sub === 'migrate' ? '移します:' : '戻します:', $set['id'], PZS3B_Util::fmt_time((int) $set['time'])));
            if ($mig !== null) {
                $log->info("移転: {$mig['old_url']}（{$mig['old_root']}）→ {$mig['new_url']}（{$mig['new_root']}）");
                foreach ($mig['notes'] as $n) {
                    $log->info($n);
                }
            }
            foreach ($warnings as $w) {
                $log->warn($w);
            }
            self::status($cfg, $j, 'running');
            return $j;
        } finally {
            $cfg->unlock($lock);
        }
    }

    /** 復元の取り消しを始める（$point が null なら、まだ使っていないいちばん新しい控え）。 */
    public static function start_rollback(PZS3B_Config $cfg, ?string $point, string $trigger = 'admin'): array
    {
        global $wpdb;
        $lock = $cfg->lock();
        try {
            self::refuse_if_busy($cfg);
            $pt = null;
            foreach (PZS3B_Restore::points($cfg) as $p) {
                if (($point === null && empty($p['meta']['rolled_back'])) || $p['name'] === $point) {
                    $pt = $p;
                    break;
                }
            }
            if ($pt === null) {
                throw new RuntimeException($point === null ? '使える控えがありません' : "控えが見つかりません: $point");
            }
            if (!empty($pt['meta']['rolled_back'])) {
                throw new RuntimeException("この控えはすでに使って戻してあります（{$pt['meta']['rolled_back']}）");
            }
            $meta = $pt['meta'];
            $db = null;
            foreach ((array) $meta['databases'] as $d) {
                if ((string) $d['rel'] === '') {
                    $db = $d;
                }
            }
            $do_files = ($meta['moved'] ?? null) === 'public_html' && is_dir($pt['path'] . '/public_html');
            if ($db === null && !$do_files) {
                throw new RuntimeException('この控えには、戻せるものがありません');
            }
            $ts = PZS3B_Util::now('Ymd-His');
            $work = PZS3B_Util::mkdir($cfg->dir('work') . "/rollback-$ts");
            $j = [
                'kind' => 'restore',
                'sub' => 'rollback',
                'id' => $ts,
                'point' => $pt['name'],
                'source' => (string) ($meta['source'] ?? ''),
                'trigger' => $trigger,
                'started' => time(),
                'touched' => time(),
                'attempts' => 0,
                'steps' => 0,
                'token' => bin2hex(random_bytes(16)),
                'work' => $work,
                'log' => $cfg->dir('logs') . "/rollback-$ts.log",
                'warnings' => [],
                'cleanup' => [],
                'phase' => $db !== null ? 'import' : 'swapfiles',
                'do_db' => $db !== null,
                'do_files' => $do_files,
                'prefix' => (string) ($db['prefix'] ?? $wpdb->base_prefix),
                'db_file' => $db !== null ? $pt['path'] . '/' . $db['file'] : null,
                'rb' => $pt['path'],
                'mig' => null,
                'sql' => null,
            ];
            self::save_job($cfg, $j);
            (new PZS3B_Log($j['log']))->info("復元を取り消します（控え {$pt['name']}、{$meta['created']} の状態に戻します）");
            self::status($cfg, $j, 'running');
            return $j;
        } finally {
            $cfg->unlock($lock);
        }
    }

    private static function refuse_if_busy(PZS3B_Config $cfg): void
    {
        $old = PZS3B_Job::load($cfg);
        if ($old !== null) {
            throw new RuntimeException('別のバックアップか復元が進んでいます。終わってからやり直してください。');
        }
    }

    private static function save_job(PZS3B_Config $cfg, array $j): void
    {
        $f = $cfg->dir('state') . '/job.ser';
        if (file_put_contents($f . '.new', serialize($j), LOCK_EX) === false || !rename($f . '.new', $f)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename
            throw new RuntimeException('Cannot save the job state.');
        }
        @chmod($f, 0600); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
    }

    private static function dl_item(PZS3B_Config $src, array $set, array $info): array
    {
        return [
            'key' => $set['objects'][$info['name']]['key'] ?? ($src->c['prefix'] . $set['id'] . '/' . $info['name']),
            'size' => (int) $info['size'],
            'sha256' => (string) ($info['sha256'] ?? ''),
            'done' => 0,
            'hash' => serialize(hash_init('sha256')),
            'ok' => false,
        ];
    }

    // ------------------------------------------------------------------ 1 回分（PZS3B_Job::step から呼ばれる）

    /** 前の回が途中で落ちていたとき（状態を保存できなかったとき）の立て直し。 */
    public static function recover(array &$j): void
    {
        if ($j['phase'] === 'import' && is_array($j['sql'])) {
            PZS3B_Sql::import_recover($j['sql']);
        }
    }

    public static function advance(PZS3B_Config $cfg, array &$j, PZS3B_Log $log, float $deadline): void
    {
        switch ($j['phase']) {
            case 'fetch':
                if (self::fetch($cfg, $j, $deadline)) {
                    $log->info('取り寄せて、大きさと SHA-256 を確かめました');
                    $j['phase'] = $j['do_files'] ? 'extract' : 'rbdump';
                }
                return;

            case 'extract':
                if ($j['tar'] === null) {
                    PZS3B_Util::remove_tree($j['stage']);
                    $j['tar'] = PZS3B_Tar::unpack_state(self::dl_path($j, $j['man']['files']['name']), $j['stage'] . '/public_html');
                    $log->info('作業フォルダに展開しています');
                }
                if (!PZS3B_Tar::unpack_step($j['tar'], $deadline)) {
                    return;
                }
                foreach ($j['tar']['warnings'] as $w) {
                    $j['warnings'][] = $w;
                    $log->warn($w);
                }
                $log->info(sprintf('展開しました（%d 件）', $j['tar']['count']));
                $j['cleanup'][] = self::dl_path($j, $j['man']['files']['name']);
                $j['tar'] = null;
                if ($j['sub'] !== 'migrate') {
                    self::compare_config($cfg, $j);
                }
                if (self::extras_list($j)) {
                    $j['extra_x'] = 0;
                    $j['phase'] = 'extract_extras';
                } else {
                    $j['phase'] = $j['sub'] === 'migrate' ? 'mprep' : 'rbdump';
                }
                return;

            case 'extract_extras':
                $exs = self::extras_list($j);
                $i = (int) $j['extra_x'];
                $ex = $exs[$i];
                $name = (string) $ex['name'];
                if ($j['tar'] === null) {
                    $dir = $j['stage'] . '/' . self::ext_stage((string) $ex['label']);
                    PZS3B_Util::remove_tree($dir);
                    $j['tar'] = PZS3B_Tar::unpack_state(self::dl_path($j, $name), $dir);
                    $log->info('外のフォルダを展開しています（' . (string) $ex['label'] . '）');
                }
                if (!PZS3B_Tar::unpack_step($j['tar'], $deadline)) {
                    return;
                }
                foreach ($j['tar']['warnings'] as $w) {
                    $j['warnings'][] = $w;
                    $log->warn($w);
                }
                $log->info(sprintf('展開しました（%s、%d 件）', (string) $ex['label'], $j['tar']['count']));
                $j['cleanup'][] = self::dl_path($j, $name);
                $j['tar'] = null;
                if (isset($exs[$i + 1])) {
                    $j['extra_x'] = $i + 1;
                } else {
                    $j['phase'] = 'rbdump';
                }
                return;

            case 'mprep':
                self::migrate_prepare($j, $log);
                $j['phase'] = 'rbdump';
                return;

            case 'rbdump':
                if (!$j['do_db']) {
                    self::write_meta($j, []);
                    $j['phase'] = 'swapfiles';
                    return;
                }
                if ($j['sql'] === null) {
                    PZS3B_Util::mkdir($j['rb']);
                    $j['sql'] = PZS3B_Sql::dump_state($j['rb'] . '/db-main.sql.gz', $j['prefix']);
                    if (!$j['sql']['tables']) {
                        $log->warn('今のデータベースには、置き換える表がないので、控えは取りません');
                        self::write_meta($j, []);
                        $j['sql'] = null;
                        $j['phase'] = 'import';
                        return;
                    }
                    $log->info('今のデータベースを控えています（取り消しに使います）');
                }
                if (!PZS3B_Sql::dump_step($j['sql'], $deadline)) {
                    return;
                }
                self::write_meta($j, [[
                    'rel' => '', 'label' => 'main', 'file' => 'db-main.sql.gz',
                    'db_name' => defined('DB_NAME') ? DB_NAME : '', 'prefix' => $j['prefix'],
                ]]);
                $log->info('控えの場所: ' . $j['rb']);
                $j['sql'] = null;
                $j['phase'] = 'import';
                return;

            case 'import':
                if ($j['sql'] === null) {
                    self::drop_prefixed(self::TMP);
                    $file = $j['sub'] === 'rollback' ? $j['db_file'] : self::dl_path($j, $j['man']['databases'][self::main_index($j)]['name']);
                    $j['sql'] = PZS3B_Sql::import_state($file, [$j['prefix'], self::TMP]);
                    $log->info('データベースを一時の表に入れています（入れ終わるまで、サイトは今のまま動きます）');
                }
                if (!PZS3B_Sql::import_step($j['sql'], $deadline)) {
                    return;
                }
                $log->info(sprintf('一時の表に入れました（%d 文）', $j['sql']['statements']));
                $j['sql'] = null;
                $j['phase'] = ($j['sub'] === 'migrate' && $j['mig']['pairs']) ? 'replace' : 'fix';
                return;

            case 'replace':
                if ($j['rep'] === null) {
                    $j['rep'] = PZS3B_Replace::state(self::tables_with(self::TMP), $j['mig']['pairs']);
                    $log->info('データベースの中の URL と場所を置き換えています');
                }
                if (!PZS3B_Replace::step($j['rep'], $deadline)) {
                    return;
                }
                foreach ($j['rep']['warnings'] as $w) {
                    $j['warnings'][] = $w;
                    $log->warn($w);
                }
                $log->info(sprintf('置き換えました（%d 行）', $j['rep']['rows']));
                $j['rep'] = null;
                $j['phase'] = 'fix';
                return;

            case 'fix':
                self::fix_tables($j, $log);
                $j['phase'] = 'swapdb';
                return;

            case 'swapdb':
                self::swap_db($j, $log);
                $j['phase'] = $j['do_files'] ? 'swapfiles' : 'done';
                // 入れ替えた直後は、この回の WordPress が古い値を覚えているので、ここで区切る
                $j['yield'] = true;
                return;

            case 'swapfiles':
                self::swap_files($cfg, $j, $log);
                $j['phase'] = 'done';
                return;
        }
    }

    // ------------------------------------------------------------------ 取り寄せ

    private static function dl_path(array $j, string $name): string
    {
        // 名前は manifest（目録）由来。.. などで作業フォルダの外に書き出されないよう必ず確かめる。
        $rel = PZS3B_Util::safe_rel($name);
        if ($rel === null || $rel === '') {
            throw new RuntimeException('バックアップのファイル名が不正です: ' . $name);
        }
        return $j['work'] . '/' . $rel;
    }

    private static function main_index(array $j): int
    {
        foreach ($j['man']['databases'] as $i => $d) {
            if ((string) $d['rel'] === '') {
                return (int) $i;
            }
        }
        throw new RuntimeException('No main database in the backup.');
    }

    /**
     * 元の場所へ戻す「公開フォルダの外のフォルダ」の一覧（同じサーバーへ戻すときだけ。移転・取り消しでは空）。
     *
     * @return array<int, array{label:string,path:string,name:string}>
     */
    private static function extras_list(array $j): array
    {
        if (($j['sub'] ?? '') !== 'restore' || empty($j['do_files'])) {
            return [];
        }
        $out = [];
        foreach ((array) ($j['man']['extras'] ?? []) as $ex) {
            if (!empty($ex['name']) && !empty($ex['path'])) {
                $out[] = ['label' => (string) ($ex['label'] ?? ''), 'path' => (string) $ex['path'], 'name' => (string) $ex['name']];
            }
        }
        return $out;
    }

    /** ext-<名前> を安全なフォルダ名にする（細工された manifest 対策）。 */
    private static function ext_stage(string $label): string
    {
        return 'ext-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $label);
    }

    /** 16MB ずつ取り寄せる。全部そろって確かめられたら true。 */
    private static function fetch(PZS3B_Config $cfg, array &$j, float $deadline): bool
    {
        $src = clone $cfg;
        $src->c['bucket'] = $j['src']['bucket'];
        $src->c['prefix'] = $j['src']['prefix'];
        $s3 = $src->s3();
        $progress = false;
        foreach ($j['dl'] as $name => &$d) {
            if ($d['ok']) {
                continue;
            }
            $path = self::dl_path($j, $name);
            $fh = fopen($path, 'c'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 前の回の続きに足す
            if ($fh === false) {
                throw new RuntimeException("Cannot write $path.");
            }
            ftruncate($fh, $d['done']); // 落ちた回の書きかけを除く
            fseek($fh, $d['done']);
            $ctx = unserialize($d['hash'], ['allowed_classes' => ['HashContext']]);
            try {
                while ($d['done'] < $d['size']) {
                    if ($progress && microtime(true) >= $deadline) {
                        break;
                    }
                    $data = $s3->get_range($d['key'], $d['done'], min(self::CHUNK, $d['size'] - $d['done']));
                    if ($data === '') {
                        throw new RuntimeException("S3 から取り寄せられません: $name");
                    }
                    if (fwrite($fh, $data) !== strlen($data)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                        throw new RuntimeException("書き込めません（ディスクの空きが足りない可能性があります）: $path");
                    }
                    hash_update($ctx, $data);
                    $d['done'] += strlen($data);
                    $progress = true;
                }
            } finally {
                fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                $d['hash'] = serialize($ctx);
            }
            if ($d['done'] < $d['size']) {
                return false;
            }
            $sha = hash_final(unserialize($d['hash'], ['allowed_classes' => ['HashContext']]));
            if ((int) filesize($path) !== $d['size'] || ($d['sha256'] !== '' && $sha !== $d['sha256'])) {
                throw new RuntimeException("取り寄せたファイルが壊れているか、足りません: $name");
            }
            $d['ok'] = true;
        }
        unset($d);
        return true;
    }

    // ------------------------------------------------------------------ 確かめる・移転の準備

    /** ファイルも戻すとき、展開した wp-config.php の接続設定が今と同じか（違えば、強く進めるときだけ続ける）。 */
    private static function compare_config(PZS3B_Config $cfg, array $j): void
    {
        $new = $j['stage'] . '/public_html/wp-config.php';
        $now = PZS3B_Restore::installs($cfg->docroot);
        if (!isset($now['']) || !is_file($new)) {
            return;
        }
        $a = PZS3B_Util::parse_wp_config($now['']['config']);
        $b = PZS3B_Util::parse_wp_config($new);
        $diff = [];
        foreach (['name' => 'データベース名', 'user' => 'ユーザー', 'password' => 'パスワード', 'host' => 'ホスト', 'prefix' => '接頭辞'] as $k => $label) {
            if ($a[$k] !== $b[$k]) {
                $diff[] = $label;
            }
        }
        if ($diff && !$j['force']) {
            throw new RuntimeException('バックアップの wp-config.php の接続設定（' . implode('・', $diff) . '）が今と違います。戻すとサイトが開かなくなるおそれがあるので、止めました。');
        }
    }

    /** 移すとき: 展開した wp-config.php を移転先のデータベースに向け、wp-config.php と .htaccess の URL と場所を書き換える。 */
    private static function migrate_prepare(array &$j, PZS3B_Log $log): void
    {
        $base = $j['stage'] . '/public_html';
        $text_pairs = array_values(array_filter($j['mig']['pairs'], static function ($p) {
            return !$p['db_only'];
        }));
        foreach (['wp-config.php', '.htaccess'] as $name) {
            $f = "$base/$name";
            if ($text_pairs && is_file($f)) {
                $src = (string) file_get_contents($f); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                $out = str_replace(array_column($text_pairs, 'from'), array_column($text_pairs, 'to'), $src);
                if ($out !== $src) {
                    file_put_contents($f, $out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                    $log->info("URL と場所を書き換えました: $name");
                }
            }
        }
        $config = "$base/wp-config.php";
        $configReal = realpath($config);
        $baseReal = realpath($base);
        // 通常のファイルでない、または（親フォルダがリンクなどで）展開先の外に解決される wp-config.php
        // は、外のファイルを読み書きしてしまうため拒否する（細工された backup 対策）
        if (!is_file($config) || is_link($config) || $configReal === false || $baseReal === false
            || strpos($configReal . '/', $baseReal . '/') !== 0) {
            throw new RuntimeException('バックアップの wp-config.php が正しくありません（通常のファイルではありません）');
        }
        $db = $j['mig']['db'];
        $db['prefix'] = $j['prefix'];
        $text = PZS3B_Util::wp_config_set_db((string) file_get_contents($config), $db); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if (file_put_contents($config, $text) === false) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            throw new RuntimeException("書き込めません: $config");
        }
        $check = PZS3B_Util::parse_wp_config($config);
        foreach (['name', 'user', 'password', 'host', 'prefix'] as $k) {
            if ($check[$k] !== $db[$k]) {
                throw new RuntimeException("wp-config.php の接続設定を書き換えられませんでした（{$k}）");
            }
        }
        $log->info("wp-config.php を移転先のデータベース {$db['name']} に向けました");
    }

    private static function write_meta(array $j, array $databases): void
    {
        PZS3B_Util::mkdir($j['rb']);
        PZS3B_Util::json_write($j['rb'] . '/meta.json', [
            'created' => PZS3B_Util::now('c'),
            'source' => $j['source'],
            'source_type' => 'own',
            'engine' => 'php',
            'moved' => null,
            'carried' => [],
            'databases' => $databases,
            'rolled_back' => null,
        ]);
    }

    // ------------------------------------------------------------------ データベース

    /** @return string[] 接頭辞で始まる表 */
    private static function tables_with(string $prefix): array
    {
        global $wpdb;
        $out = [];
        foreach ((array) $wpdb->get_col("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'") as $t) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if (strpos((string) $t, $prefix) === 0) {
                $out[] = (string) $t;
            }
        }
        sort($out);
        return $out;
    }

    private static function drop_prefixed(string $prefix): void
    {
        global $wpdb;
        $tables = self::tables_with($prefix);
        if (!$tables) {
            return;
        }
        $wpdb->query('SET SESSION foreign_key_checks = 0'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        foreach ($tables as $t) {
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $t)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        }
        $wpdb->query('SET SESSION foreign_key_checks = 1'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }

    /** 一時の表を、入れ替えたあとに困らない形にする（このプラグインを有効に、移すときは検索エンジンの設定）。 */
    private static function fix_tables(array $j, PZS3B_Log $log): void
    {
        global $wpdb;
        $opt = self::TMP . 'options';
        if (!in_array($opt, self::tables_with(self::TMP), true)) {
            return;
        }
        $plugin = plugin_basename(PZS3B_DIR . '/pz-s3-backup.php');
        $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $opt, 'active_plugins')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $list = $raw === null ? [] : @unserialize((string) $raw, ['allowed_classes' => false]);
        if (is_array($list) && !in_array($plugin, $list, true)) {
            $list[] = $plugin;
            sort($list);
            $value = serialize(array_values($list));
            if ($raw === null) {
                $wpdb->insert($opt, ['option_name' => 'active_plugins', 'option_value' => $value, 'autoload' => 'yes']); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            } else {
                $wpdb->update($opt, ['option_value' => $value], ['option_name' => 'active_plugins']); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            }
            $log->info('戻したデータベースで、このプラグインを有効にしました');
        }
        // 戻したデータベースの WordPress の予約は、バックアップの時点のもの（自動のバックアップの予約がないこともある）。
        // 版の控えを消しておくと、入れ替えたあと最初に WordPress が動いたときに、設定ファイルの予定から予約を作り直す
        $wpdb->delete($opt, ['option_name' => 'pzs3b_version']); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ($j['sub'] === 'migrate') {
            // 古い URL や場所を覚えたキャッシュ（transient）は、置き換えでは直らないので消す
            $n = (int) $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $opt, $wpdb->esc_like('_transient_') . '%', $wpdb->esc_like('_site_transient_') . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $log->info("キャッシュ（transient）を消しました（{$n} 件）");
            if (!empty($j['mig']['noindex'])) {
                $wpdb->update($opt, ['option_value' => '0'], ['option_name' => 'blog_public']); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $log->info('検索エンジンに載せない設定にしました（管理画面の 設定 → 表示設定）');
            }
        }
    }

    /** 表の名前を一度に入れ替える（今の表は pzo_ にしてから消す）。 */
    private static function swap_db(array $j, PZS3B_Log $log): void
    {
        global $wpdb;
        $tmp = self::tables_with(self::TMP);
        if (!$tmp) {
            throw new RuntimeException('一時の表が見つかりません');
        }
        self::drop_prefixed(self::OLD);
        $parts = [];
        $old = [];
        foreach ($tmp as $t) {
            $live = $j['prefix'] . substr($t, strlen(self::TMP));
            $exists = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($live))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ($exists) {
                $o = self::OLD . substr($t, strlen(self::TMP));
                $parts[] = $wpdb->prepare('%i TO %i', $live, $o);
                $old[] = $o;
            }
            $parts[] = $wpdb->prepare('%i TO %i', $t, $live);
        }
        $wpdb->query('SET SESSION foreign_key_checks = 0'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $ok = $wpdb->query('RENAME TABLE ' . implode(', ', $parts)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 名前は prepare で守った
        if ($ok === false) {
            $wpdb->query('SET SESSION foreign_key_checks = 1'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            throw new RuntimeException('表の名前を入れ替えられませんでした: ' . $wpdb->last_error);
        }
        foreach ($old as $o) {
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $o)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        }
        $wpdb->query('SET SESSION foreign_key_checks = 1'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        wp_cache_flush();
        $log->info(sprintf('データベースを入れ替えました（%d 表）', count($tmp)));
    }

    // ------------------------------------------------------------------ ファイル

    private static function swap_files(PZS3B_Config $cfg, array &$j, PZS3B_Log $log): void
    {
        $root = rtrim($cfg->docroot, '/');
        $protect = strpos($cfg->base . '/', $root . '/') === 0 ? $cfg->base : null;
        if ($j['sub'] === 'rollback') {
            $meta = PZS3B_Util::json_read($j['rb'] . '/meta.json') ?? [];
            $keep = $j['rb'] . '/public_html.restored-' . $j['id'];
            self::keep_plugin_current($cfg, $j['rb'] . '/public_html', $log);
            $log->info('公開フォルダを、控えのものと入れ替えています');
            self::swap_tree($root, $j['rb'] . '/public_html', $keep, $protect);
            // 公開フォルダの外のフォルダも、控えのものに戻す
            foreach ((array) ($meta['extras'] ?? []) as $ex) {
                $from = $j['rb'] . '/' . self::ext_stage((string) ($ex['label'] ?? ''));
                $target = rtrim((string) ($ex['path'] ?? ''), '/');
                if ($target === '' || !is_dir($from)) {
                    continue;
                }
                $keepExt = $from . '.restored-' . $j['id'];
                $prot = strpos($cfg->base . '/', $target . '/') === 0 ? $cfg->base : null;
                $log->info('外のフォルダを、控えのものと入れ替えています（' . (string) ($ex['label'] ?? '') . '）: ' . $target);
                PZS3B_Util::mkdir(dirname($target), 0755);
                self::swap_tree($target, $from, $keepExt, $prot);
            }
            return;
        }
        $stage = $j['stage'] . '/public_html';
        if (!is_dir($stage)) {
            throw new RuntimeException('展開したフォルダがありません');
        }
        $keep = $j['rb'] . '/public_html';
        // このプラグインは今の版を使う（入れ替えの途中や後で、古い版や入っていない版が動かないように）
        self::keep_plugin_current($cfg, $stage, $log);
        if ($j['sub'] === 'migrate') {
            // サーバー固有の PHP の設定ファイル（Xserver の .user.ini には、セッションの保存先などの絶対パスがある）は移転先のものを使う
            foreach (['.user.ini', 'php.ini'] as $name) {
                if (is_file("$stage/$name")) {
                    PZS3B_Util::mkdir($j['rb'] . '/from-backup');
                    rename("$stage/$name", $j['rb'] . "/from-backup/$name"); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                }
                if (is_file("$root/$name")) {
                    if (is_link("$stage/$name")) {
                        @unlink("$stage/$name"); // 細工された backup が置いたリンク越しに外へ書かないよう、先に消す
                    }
                    copy("$root/$name", "$stage/$name");
                    $log->info("$name は移転先のものを使います");
                }
            }
        }
        $log->info('公開フォルダを入れ替えています');
        self::swap_tree($root, $stage, $keep, $protect);
        $meta = PZS3B_Util::json_read($j['rb'] . '/meta.json') ?? [];
        $meta['moved'] = 'public_html';
        $meta['carried'] = [];
        // バックアップに入れなかったもの（キャッシュなど）は、今までのものを戻す
        foreach ((array) ($j['man']['excludes'] ?? []) as $e) {
            if (strpbrk((string) $e, '*?[') !== false || strpos((string) $e, './') !== 0) {
                continue;
            }
            $rel = PZS3B_Util::safe_rel((string) $e); // .. を含む細工は弾く（サイトや控えの外へ移さない）
            if ($rel === null || $rel === '') {
                continue;
            }
            $from = "$keep/$rel";
            $to = "$root/$rel";
            // 親フォルダを実体に解決して、控え（$keep）とサイト（$root）の内側に収まるものだけ移す
            // （symlink の親フォルダで控えやサイトの外へ出るのを防ぐ）
            if ((file_exists($from) || is_link($from)) && !file_exists($to) && !is_link($to)
                && ($protect === null || strpos($protect . '/', $to . '/') !== 0)
                && PZS3B_Util::inside($keep, dirname($from)) && PZS3B_Util::inside($root, dirname($to))) {
                PZS3B_Util::mkdir(dirname($to), 0755);
                if (@rename($from, $to)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                    $meta['carried'][] = $rel;
                }
            }
        }
        // 公開フォルダの外のフォルダ（wp-content などを外に置いている構成）も、元の場所で入れ替える。
        // 今のものは控え（rollback）に移すので、取り消しで元に戻せる。
        $meta['extras'] = [];
        // 復元先は manifest の絶対パスではなく、今のサイトが実行時に解決する場所（extra_roots）から決める。
        // 対応する設定が無いラベルは戻さない（細工された目録が任意の場所を指すのを防ぐ）。
        $roots = [];
        foreach ($cfg->extra_roots() as $r) {
            $roots[$r['label']] = $r['path'];
        }
        foreach (self::extras_list($j) as $ex) {
            $stageExt = $j['stage'] . '/' . self::ext_stage($ex['label']);
            if (!is_dir($stageExt)) {
                continue;
            }
            if (!isset($roots[$ex['label']])) {
                $log->warn('外のフォルダ（' . $ex['label'] . '）は、今のサイトに対応する場所がないので戻しません。必要ならバックアップから手で配置してください。');
                continue;
            }
            $target = rtrim($roots[$ex['label']], '/');
            $keepExt = $j['rb'] . '/' . self::ext_stage($ex['label']);
            $prot = strpos($cfg->base . '/', $target . '/') === 0 ? $cfg->base : null;
            $log->info('外のフォルダを入れ替えています（' . $ex['label'] . '）: ' . $target);
            PZS3B_Util::mkdir(dirname($target), 0755);
            self::swap_tree($target, $stageExt, $keepExt, $prot);
            $meta['extras'][] = ['label' => $ex['label'], 'path' => $target];
        }
        PZS3B_Util::json_write($j['rb'] . '/meta.json', $meta);
        if ($j['sub'] === 'migrate' && !empty($j['mig']['new_prefix'])) {
            $cfg->save(['prefix' => $j['mig']['new_prefix']]);
            $log->info("このサイトのバックアップの置き場所を s3://{$cfg->c['bucket']}/{$j['mig']['new_prefix']} に変えました（元のサイトのバックアップと混ざらないように）");
        }
    }

    /**
     * 入れ替える前に、$dest_root（これから公開フォルダになるフォルダ）の中のこのプラグインの場所に、
     * 今動いている版を写す（前のものは消す）。プラグインが公開フォルダの外にあるときは何もしない。
     */
    private static function keep_plugin_current(PZS3B_Config $cfg, string $dest_root, PZS3B_Log $log): void
    {
        $root = rtrim($cfg->docroot, '/') . '/';
        if (strpos(PZS3B_DIR . '/', $root) !== 0) {
            return;
        }
        $rel = substr(PZS3B_DIR, strlen($root));
        $to = rtrim($dest_root, '/') . '/' . $rel;
        if (realpath($to) === realpath(PZS3B_DIR)) {
            return;
        }
        PZS3B_Util::remove_tree($to);
        PZS3B_Util::copy_tree(PZS3B_DIR, $to);
        $log->info('このプラグインは、今の版（' . PZS3B_VERSION . '）を使います');
    }

    /**
     * $live を $new と入れ替え、今のものは $keep に移す。$protect（作業フォルダ）が $live の中にあるときは、
     * その道筋のフォルダだけ中に入って、ほかのものを一つずつ入れ替える（作業フォルダは動かさない）。
     */
    public static function swap_tree(string $live, string $new, string $keep, ?string $protect): void
    {
        if (file_exists($keep)) {
            throw new RuntimeException("控えの場所がすでにあります: $keep");
        }
        if (!is_dir($new)) {
            throw new RuntimeException("入れ替えるフォルダがありません: $new");
        }
        if ($protect === null || strpos($protect . '/', $live . '/') !== 0) {
            if (is_link($live)) {
                throw new RuntimeException("シンボリックリンクは入れ替えられません: $live");
            }
            if (!file_exists($live)) {
                if (!PZS3B_Util::move($new, $live)) {
                    throw new RuntimeException("新しいフォルダを置けませんでした: $live");
                }
                return;
            }
            PZS3B_Util::mkdir(dirname($keep));
            if (!PZS3B_Util::move($live, $keep)) {
                throw new RuntimeException("今のフォルダを控えに移せません: $live");
            }
            if (!PZS3B_Util::move($new, $live)) {
                PZS3B_Util::move($keep, $live);
                throw new RuntimeException("新しいフォルダを置けませんでした（元に戻しました）: $live");
            }
            return;
        }
        // 作業フォルダがこの中にある: 中身を一つずつ入れ替える
        PZS3B_Util::mkdir($keep, 0755);
        $names = array_unique(array_merge(scandir($live) ?: [], scandir($new) ?: []));
        foreach ($names as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $l = "$live/$n";
            $s = "$new/$n";
            $k = "$keep/$n";
            if (strpos($protect . '/', $l . '/') === 0) {
                if ($l === $protect) {
                    continue; // 作業フォルダそのもの
                }
                if (!is_dir($s)) {
                    PZS3B_Util::mkdir($s, 0755);
                }
                self::swap_tree($l, $s, $k, $protect);
                continue;
            }
            if (file_exists($l) || is_link($l)) {
                if (!PZS3B_Util::move($l, $k)) {
                    throw new RuntimeException("控えに移せません: $l");
                }
            }
            if ((file_exists($s) || is_link($s)) && !PZS3B_Util::move($s, $l)) {
                throw new RuntimeException("置けません: $l");
            }
        }
    }

    // ------------------------------------------------------------------ 終わり

    public static function finish(PZS3B_Config $cfg, array $j, PZS3B_Log $log): void
    {
        if ($j['sub'] === 'rollback') {
            $meta = PZS3B_Util::json_read($j['rb'] . '/meta.json') ?? [];
            $meta['rolled_back'] = PZS3B_Util::now('c');
            PZS3B_Util::json_write($j['rb'] . '/meta.json', $meta);
            $log->info('復元する前の状態に戻しました。');
        } else {
            $log->info(($j['sub'] === 'migrate' ? '移し終わりました' : '戻し終わりました') . '。表示を確かめてください。');
        }
        self::status($cfg, $j, $j['warnings'] ? 'warning' : 'ok');
        @unlink($cfg->base . '/state/job.ser'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
        wp_unschedule_hook(PZS3B_Job::HOOK);
        PZS3B_Util::remove_tree($j['work']);
        self::prune_points($cfg, $log);
    }

    /** 戻す前の控え（データベースと公開フォルダ一式）は、新しいものから決まった数だけ残す（容量を使うため）。 */
    private static function prune_points(PZS3B_Config $cfg, PZS3B_Log $log): void
    {
        $keep = max(1, (int) ($cfg->c['keep_rollbacks'] ?? 3));
        foreach (array_slice(PZS3B_Restore::points($cfg), $keep) as $p) {
            try {
                PZS3B_Util::remove_tree($p['path']);
                $log->info("古い控えを消しました: {$p['name']}");
            } catch (Throwable $e) {
                $log->warn("古い控えを消せませんでした（{$p['name']}）: " . $e->getMessage());
            }
        }
    }

    /** 失敗・やめた: 一時の表と作業フォルダを片付け、記録を残す。入れ替えたあとなら、控えで取り消せる。 */
    public static function fail(PZS3B_Config $cfg, array $j, string $message): void
    {
        try {
            (new PZS3B_Log($j['log']))->error($message);
            if (in_array($j['phase'], ['fetch', 'extract', 'mprep', 'rbdump', 'import', 'replace', 'fix', 'swapdb'], true)) {
                self::drop_prefixed(self::TMP);
            }
        } catch (Throwable $e) {
            // 片付けの失敗では止めない
        }
        $j['error'] = $message;
        self::status($cfg, $j, 'error');
        @unlink($cfg->base . '/state/job.ser'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
        if (function_exists('wp_unschedule_hook')) {
            wp_unschedule_hook(PZS3B_Job::HOOK);
        }
        try {
            PZS3B_Util::remove_tree($j['work']);
        } catch (Throwable $e) {
            // 残っても次には影響しない
        }
    }

    /** 管理画面に出す状態（status.json の restore）。今までの作りと同じ項目に、進み具合を足す。 */
    public static function status(PZS3B_Config $cfg, array $j, string $result): void
    {
        $st = [
            'kind' => $j['sub'],
            'engine' => 'php',
            'started' => $j['started'],
            'source' => $j['source'] ?? '',
            'only' => $j['only'] ?? 'all',
            'trigger' => $j['trigger'],
            'log' => $j['log'],
            'result' => $result,
            'phase' => $j['phase'],
            'steps' => $j['steps'],
        ];
        if ($j['sub'] === 'migrate') {
            $st['from'] = $j['src']['from'] ?? null;
            $st['url'] = $j['mig']['new_url'] ?? null;
        }
        if ($j['sub'] === 'rollback') {
            $st['point'] = $j['point'];
        }
        if ($result !== 'running') {
            $st['finished'] = time();
            $st['warnings'] = array_slice($j['warnings'], 0, 20);
            if ($j['sub'] !== 'rollback') {
                $st['source_time'] = $j['source_time'] ?? 0;
                $st['rollback'] = is_file($j['rb'] . '/meta.json') ? basename($j['rb']) : null;
            }
        }
        if ($result === 'error') {
            $st['error'] = $j['error'] ?? '';
        }
        $cfg->write_status('restore', $st);
    }
}
