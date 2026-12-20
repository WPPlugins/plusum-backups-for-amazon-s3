<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する（記録と WP-CLI にはそのまま書く）

/**
 * データベースの書き出しと書き戻し（WordPress の接続 $wpdb だけを使う。区切って続けられる形）。
 *
 * 書き出す SQL は mysqldump と同じ形（DROP TABLE・CREATE TABLE・INSERT、最後に「-- Dump completed」）で、
 * mysql コマンドでも流し込める。書き戻しは mysqldump で作ったもの（今までのバックアップ）も読める。
 *
 * どちらも step(&$state, $deadline) を、終わる（true を返す）まで何度でも呼ぶ。
 */
final class PZS3B_Sql
{
    /** 1 つの INSERT 文の大きさの目安（mysqldump の既定と同じくらい） */
    private const STATEMENT_BYTES = 1000000;
    private const READ_CHUNK = 1048576;

    // ------------------------------------------------------------------ 書き出す

    /** 書き出す作業の始まりの状態。$prefix の表（BASE TABLE）だけを書き出す。 */
    public static function dump_state(string $out, ?string $prefix = null, int $level = 6): array
    {
        global $wpdb;
        $prefix ??= $wpdb->base_prefix;
        $tables = [];
        foreach ((array) $wpdb->get_results("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'", ARRAY_N) as $row) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if (strpos((string) $row[0], $prefix) === 0) {
                $tables[] = (string) $row[0];
            }
        }
        sort($tables);
        return [
            'out' => $out,
            'level' => $level,
            'prefix' => $prefix,
            'tables' => $tables,
            'ti' => 0,
            'phase' => 'head',
            'cols' => null,
            'key' => null,
            'order' => [],
            'last' => null,
            'offset' => 0,
            'batch' => 500,
            'rows' => 0,
            'gz' => [],
            'done' => false,
        ];
    }

    public static function dump_step(array &$s, float $deadline): bool
    {
        if ($s['done']) {
            return true;
        }
        global $wpdb;
        $gz = new PZS3B_GzWriter($s['out'], (int) $s['level'], $s['gz']);
        $session = self::session_begin();
        try {
            $progress = false;
            while (!$s['done']) {
                if ($progress && (microtime(true) >= $deadline || PZS3B_Tar::full($s, $gz))) {
                    break;
                }
                $progress = true;
                switch ($s['phase']) {
                    case 'head':
                        $gz->write(self::dump_head());
                        $s['phase'] = 'create';
                        break;
                    case 'create':
                        if ($s['ti'] >= count($s['tables'])) {
                            $gz->write(self::dump_foot());
                            $s['done'] = true;
                            break;
                        }
                        $t = $s['tables'][$s['ti']];
                        $gz->write(self::dump_create($t));
                        self::plan_rows($s, $t);
                        $s['phase'] = 'rows';
                        break;
                    case 'rows':
                        if (!self::dump_rows($s, $gz)) {
                            $s['ti']++;
                            $s['phase'] = 'create';
                        }
                        break;
                }
            }
        } finally {
            self::session_end($session);
            $s['gz'] = $gz->close();
        }
        return $s['done'];
    }

    private static function dump_head(): string
    {
        global $wpdb;
        return "-- Plusum Backups for Amazon S3 SQL dump\n"
            . '-- Server version: ' . self::one_line((string) $wpdb->db_server_info()) . "\n"
            . '-- Started: ' . gmdate('Y-m-d H:i:s') . " UTC\n\n"
            . "/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n"
            . "/*!40101 SET NAMES utf8mb4 */;\n"
            . "/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;\n"
            . "/*!40103 SET TIME_ZONE='+00:00' */;\n"
            . "/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;\n"
            . "/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;\n"
            . "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n"
            . "/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;\n\n";
    }

    private static function dump_foot(): string
    {
        return "/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;\n"
            . "/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n"
            . "/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;\n"
            . "/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;\n"
            . "/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\n"
            . "/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;\n\n"
            . '-- Dump completed on ' . gmdate('Y-m-d H:i:s') . "\n";
    }

    private static function dump_create(string $t): string
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', $t), ARRAY_N); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if (!is_array($row) || !isset($row[1])) {
            throw new RuntimeException(sprintf('Cannot read the structure of table %s: %s', $t, $wpdb->last_error));
        }
        $q = self::ident($t);
        return "--\n-- Table structure for table $q\n--\n\n"
            . "DROP TABLE IF EXISTS $q;\n"
            . rtrim((string) $row[1]) . ";\n\n"
            . "--\n-- Dumping data for table $q\n--\n\n";
    }

    /** 列（作られる列は除く）と、行の読み方（整数の主キーがあれば、それで順に読む）を決める。 */
    private static function plan_rows(array &$s, string $t): void
    {
        global $wpdb;
        $cols = [];
        $pk = [];
        foreach ((array) $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i', $t), ARRAY_A) as $c) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $extra = strtolower((string) ($c['Extra'] ?? ''));
            $type = strtolower((string) $c['Type']);
            if ($c['Key'] === 'PRI') {
                $pk[] = ['name' => (string) $c['Field'], 'type' => $type];
            }
            if (strpos($extra, 'generated') !== false || strpos($extra, 'persistent') !== false) {
                continue;
            }
            // BIT は数として読み書きする（WordPress の接続では 10 進の数字の文字列で返るため）。
            // バイナリ・空間データは 16 進で書く（mysqldump --hex-blob と同じ）
            if (preg_match('/^bit\b/', $type)) {
                $kind = 'bit';
            } elseif (preg_match('/^(tinyblob|blob|mediumblob|longblob|binary|varbinary|geometry|point|linestring|polygon|multipoint|multilinestring|multipolygon|geometrycollection)\b/', $type)) {
                $kind = 'hex';
            } else {
                $kind = 'text';
            }
            $cols[] = ['name' => (string) $c['Field'], 'kind' => $kind];
        }
        $s['cols'] = $cols;
        $s['key'] = (count($pk) === 1 && preg_match('/^(tinyint|smallint|mediumint|int|bigint)\b/', $pk[0]['type'])) ? $pk[0]['name'] : null;
        $s['order'] = $s['key'] === null ? array_column($pk, 'name') : [];
        $s['last'] = null;
        $s['offset'] = 0;
        // 一回に読む行の数は、平均の行の大きさから決める（1 行が大きい表でメモリを使いすぎないように）
        $info = $wpdb->get_row($wpdb->prepare('SELECT AVG_ROW_LENGTH, DATA_LENGTH, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $t), ARRAY_N); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $avg = 0;
        if (is_array($info)) {
            $avg = max((int) $info[0], intdiv((int) $info[1], max(1, (int) $info[2])));
        }
        $s['batch'] = max(1, min(2000, intdiv(2000000, max(200, $avg))));
    }

    /** 行を一回分読んで書く。この表が終わったら false。 */
    private static function dump_rows(array &$s, PZS3B_GzWriter $gz): bool
    {
        global $wpdb;
        $t = $s['tables'][$s['ti']];
        $cols = $s['cols'];
        if (!$cols) {
            return false;
        }
        $names = array_column($cols, 'name');
        $sql = 'SELECT ' . implode(', ', array_map(static function ($c) {
            return $c['kind'] === 'bit' ? '%i + 0' : '%i';
        }, $cols)) . ' FROM %i';
        $args = array_merge($names, [$t]);
        $limit = max(1, (int) $s['batch']);
        if ($s['key'] !== null) {
            if ($s['last'] !== null) {
                if (!preg_match('/^-?\d+$/', (string) $s['last'])) {
                    throw new RuntimeException(sprintf('Unexpected key value in table %s.', $t));
                }
                $sql .= ' WHERE %i > ' . $s['last'];
                $args[] = $s['key'];
            }
            $sql .= ' ORDER BY %i LIMIT %d';
            $args[] = $s['key'];
            $args[] = $limit;
        } else {
            if ($s['order']) {
                $sql .= ' ORDER BY ' . implode(', ', array_fill(0, count($s['order']), '%i'));
                $args = array_merge($args, $s['order']);
            }
            $sql .= ' LIMIT %d, %d';
            $args[] = (int) $s['offset'];
            $args[] = $limit;
        }
        $rows = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_N); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- 表と列の名前は %i、値は prepare で守り、数字だけの主キーの値を確かめてから入れている
        if ($wpdb->last_error !== '') {
            throw new RuntimeException(sprintf('Cannot read table %s: %s', $t, $wpdb->last_error));
        }
        if (!$rows) {
            return false;
        }
        $head = 'INSERT INTO ' . self::ident($t) . ' (' . implode(',', array_map([self::class, 'ident'], $names)) . ') VALUES ';
        $stmt = '';
        $bytes = 0;
        $key_index = $s['key'] === null ? null : array_search($s['key'], $names, true);
        foreach ($rows as $row) {
            $vals = [];
            foreach ($row as $i => $v) {
                if ($v === null) {
                    $vals[] = 'NULL';
                } elseif ($cols[$i]['kind'] === 'bit') {
                    if (!ctype_digit((string) $v)) {
                        throw new RuntimeException(sprintf('Unexpected BIT value in table %s.', $t));
                    }
                    $vals[] = (string) $v;
                } elseif ($cols[$i]['kind'] === 'hex') {
                    $vals[] = $v === '' ? "''" : '0x' . bin2hex($v);
                } else {
                    $vals[] = "'" . self::escape((string) $v) . "'";
                }
            }
            $tuple = '(' . implode(',', $vals) . ')';
            if ($stmt !== '' && strlen($stmt) + strlen($tuple) > self::STATEMENT_BYTES) {
                $gz->write($stmt . ";\n");
                $stmt = '';
            }
            $stmt .= ($stmt === '' ? $head : ',') . $tuple;
            $bytes += strlen($tuple);
            if ($key_index !== null && $key_index !== false) {
                $s['last'] = (string) $row[$key_index];
            }
        }
        if ($stmt !== '') {
            $gz->write($stmt . ";\n");
        }
        $n = count($rows);
        $s['rows'] += $n;
        $s['offset'] += $n;
        // 一回に読む行の数を、行の大きさに合わせて変える（メモリを使いすぎないように）
        if ($bytes > 4000000) {
            $s['batch'] = max(1, intdiv($limit, 2));
        } elseif ($bytes < 1000000 && $n === $limit) {
            $s['batch'] = min(5000, $limit * 2);
        }
        if ($n < $limit) {
            return false;
        }
        return true;
    }

    /** mysql_real_escape_string と同じ置き換え（utf8mb4 では \ を含む多バイト文字がないので安全）。 */
    public static function escape(string $v): string
    {
        return strtr($v, ["\\" => "\\\\", "\0" => "\\0", "\n" => "\\n", "\r" => "\\r", "'" => "\\'", '"' => '\\"', "\x1a" => "\\Z"]);
    }

    public static function ident(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private static function one_line(string $s): string
    {
        return preg_replace('/[\r\n]+/', ' ', $s);
    }

    // ------------------------------------------------------------------ 書き戻す

    /**
     * 書き戻す作業の始まりの状態。
     *
     * @param array{0:string,1:string}|null $rename 表の接頭辞の付け替え [元, 先]（一時の名前で入れるときなど）
     */
    public static function import_state(string $src, ?array $rename = null): array
    {
        return [
            'src' => $src,
            'rename' => $rename,
            'gz' => [],
            'statements' => 0,
            'skipped' => 0,
            'safe' => null,
            'drop_first' => null,
            'done' => false,
        ];
    }

    /**
     * 前の回が途中で落ちた（状態を保存できなかった）ときに呼ぶ。今の表の始まり（DROP TABLE）から
     * やり直すので、同じ行を二度入れて止まることがない。
     */
    public static function import_recover(array &$s): void
    {
        if (empty($s['safe'])) {
            $s['gz'] = [];
            return;
        }
        $s['gz'] = $s['safe']['gz'];
        $s['drop_first'] = $s['safe']['create'] ? $s['safe']['table'] : null;
    }

    public static function import_step(array &$s, float $deadline): bool
    {
        if ($s['done']) {
            return true;
        }
        global $wpdb;
        $r = new PZS3B_GzReader($s['src'], $s['gz']);
        $session = self::session_begin();
        $suppress = $wpdb->suppress_errors(true);
        $start = $r->tell(); // 次の文の始まり（展開後の位置）
        if (!empty($s['drop_first'])) {
            $t = (string) $s['drop_first'];
            if (!empty($s['rename'])) {
                $t = self::rename_name($t, (string) $s['rename'][0], (string) $s['rename'][1]);
            }
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $t)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $s['drop_first'] = null;
        }
        $buf = '';
        $scan = ['pos' => 0, 'state' => 'normal'];
        $progress = false;
        try {
            while (true) {
                if ($progress && microtime(true) >= $deadline) {
                    break;
                }
                $end = self::scan($buf, $scan, false);
                if ($end === null) {
                    $more = $r->read(self::READ_CHUNK);
                    if ($more !== '') {
                        $buf .= $more;
                        continue;
                    }
                    $end = self::scan($buf, $scan, true);
                    if ($end === null) {
                        // 終わり。残りが空白とコメントだけなら終わる
                        if (trim(self::strip_leading_comments($buf)) !== '') {
                            self::run_statement($s, $buf);
                        }
                        $start += strlen($buf);
                        $buf = '';
                        $s['done'] = true;
                        break;
                    }
                }
                $stmt = substr($buf, 0, $end);
                $buf = (string) substr($buf, $end + 1);
                self::mark_safe($s, $r, $stmt, $start);
                $start += $end + 1;
                $scan = ['pos' => 0, 'state' => 'normal'];
                self::run_statement($s, $stmt);
                $r->forget_before($start);
                $progress = true;
            }
            $s['gz'] = $r->checkpoint($start);
        } finally {
            $wpdb->suppress_errors($suppress);
            self::session_end($session);
            $r->close();
        }
        return $s['done'];
    }

    private static function run_statement(array &$s, string $stmt): void
    {
        global $wpdb;
        $body = trim(self::strip_leading_comments($stmt));
        if ($body === '') {
            return;
        }
        $core = $body;
        if (preg_match('#^/\*M?!\d*\s*(.*?)\s*\*/$#s', $body, $m)) {
            $core = $m[1];
        }
        // 接続の設定（SET）・表の鍵（LOCK）・索引の一時停止は、こちらで決めた設定で動かすので流さない
        if (preg_match('/^(SET\b|LOCK\s+TABLES\b|UNLOCK\s+TABLES\b)/i', $core)
            || preg_match('/^ALTER\s+TABLE\s+\S+\s+(DISABLE|ENABLE)\s+KEYS$/i', $core)
            || $core === '') {
            $s['skipped']++;
            return;
        }
        if (!empty($s['rename'])) {
            $body = self::rename_tables($body, (string) $s['rename'][0], (string) $s['rename'][1]);
        }
        $wpdb->check_current_query = false;
        $ok = $wpdb->query($body); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- 管理者が選んだバックアップの SQL を、そのまま流して書き戻す（復元そのもの）
        if (defined('SAVEQUERIES') && SAVEQUERIES) {
            $wpdb->queries = [];
        }
        if ($ok === false) {
            throw new RuntimeException(sprintf('The database returned an error: %s (statement: %s)', $wpdb->last_error, self::one_line(substr($body, 0, 200))));
        }
        $s['statements']++;
    }

    /** 表の始まり（DROP TABLE、DROP のない CREATE TABLE）なら、落ちたときのやり直しの位置として覚える。 */
    private static function mark_safe(array &$s, PZS3B_GzReader $r, string $stmt, int $at): void
    {
        $body = ltrim(self::strip_leading_comments($stmt));
        if (!preg_match('/^(DROP|CREATE)\s+TABLE\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?`((?:[^`]|``)+)`/i', $body, $m)) {
            return;
        }
        $table = str_replace('``', '`', $m[2]);
        $create = strtoupper($m[1]) === 'CREATE';
        if ($create && !empty($s['safe']) && !$s['safe']['create'] && $s['safe']['table'] === $table) {
            return; // 直前の DROP TABLE が、この表の始まり
        }
        $s['safe'] = ['gz' => $r->checkpoint($at), 'table' => $table, 'create' => $create];
    }

    public static function rename_name(string $table, string $from, string $to): string
    {
        return strpos($table, $from) === 0 ? $to . substr($table, strlen($from)) : $table;
    }

    /** 文の頭の表の名前の接頭辞を付け替える（DROP・CREATE・INSERT・ALTER・REPLACE と、外部キーの参照先）。 */
    public static function rename_tables(string $sql, string $from, string $to): string
    {
        $f = preg_quote($from, '/');
        $sql = preg_replace('/^((?:DROP\s+TABLE(?:\s+IF\s+EXISTS)?|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO|ALTER\s+TABLE)\s+`)' . $f . '/i', '${1}' . $to, $sql, 1);
        if (preg_match('/^CREATE\s+TABLE/i', $sql)) {
            // 外部キーの参照先と、外部キーの名前（InnoDB が付ける「表の名前_ibfk_1」。データベースの中で重ならないように）
            $sql = preg_replace('/(\b(?:REFERENCES|CONSTRAINT)\s+`)' . $f . '/i', '${1}' . $to, $sql);
        }
        return $sql;
    }

    /** 頭の空白と「--」「#」の行、ふつうの囲みコメントを除く（「/*!」で始まるものは SQL なので残す）。 */
    public static function strip_leading_comments(string $s): string
    {
        while (true) {
            $s = ltrim($s);
            if (strncmp($s, '--', 2) === 0 && (strlen($s) === 2 || ctype_space($s[2])) || strncmp($s, '#', 1) === 0) {
                $nl = strpos($s, "\n");
                $s = $nl === false ? '' : substr($s, $nl + 1);
                continue;
            }
            if (strncmp($s, '/*', 2) === 0 && strncmp($s, '/*!', 3) !== 0 && !preg_match('#^/\*M!\d#', $s)) {
                $close = strpos($s, '*/', 2);
                $s = $close === false ? '' : substr($s, $close + 2);
                continue;
            }
            if (preg_match('#^/\*M!999999\\\\- enable the sandbox mode \*/#', $s, $m)) {
                $s = substr($s, strlen($m[0]));
                continue;
            }
            return $s;
        }
    }

    /**
     * $buf の中で、文の終わりの ; の位置を探す（文字列・識別子・コメントの中の ; は数えない）。
     * 見つからなければ null（$scan に途中の状態を残すので、足してからまた呼ぶ）。
     */
    public static function scan(string $buf, array &$scan, bool $eof): ?int
    {
        $len = strlen($buf);
        $i = $scan['pos'];
        $st = $scan['state'];
        while ($i < $len) {
            switch ($st) {
                case 'normal':
                    $i += strcspn($buf, "'\"`;-#/", $i);
                    if ($i >= $len) {
                        break 2;
                    }
                    $c = $buf[$i];
                    if ($c === ';') {
                        $scan = ['pos' => $i, 'state' => 'normal'];
                        return $i;
                    }
                    if ($c === "'" || $c === '"' || $c === '`') {
                        $st = $c;
                        $i++;
                        break;
                    }
                    if ($c === '#') {
                        $st = 'line';
                        $i++;
                        break;
                    }
                    if ($i + 1 >= $len && !$eof) {
                        break 2; // 次の 1 文字を見ないと決められない
                    }
                    $n = $i + 1 < $len ? $buf[$i + 1] : '';
                    if ($c === '-' && $n === '-') {
                        if ($i + 2 >= $len && !$eof) {
                            break 2;
                        }
                        $n2 = $i + 2 < $len ? $buf[$i + 2] : "\n";
                        if (ctype_space($n2)) {
                            $st = 'line';
                            $i += 2;
                            break;
                        }
                    }
                    if ($c === '/' && $n === '*') {
                        $st = 'block';
                        $i += 2;
                        break;
                    }
                    $i++;
                    break;
                case 'line':
                    $nl = strpos($buf, "\n", $i);
                    if ($nl === false) {
                        $i = $len;
                        break 2;
                    }
                    $i = $nl + 1;
                    $st = 'normal';
                    break;
                case 'block':
                    $close = strpos($buf, '*/', $i);
                    if ($close === false) {
                        $i = max($i, $len - 1); // */ が境目で切れているかもしれない
                        break 2;
                    }
                    $i = $close + 2;
                    $st = 'normal';
                    break;
                default: // 引用符の中（' " `）
                    $i += strcspn($buf, $st . ($st === '`' ? '' : '\\'), $i);
                    if ($i >= $len) {
                        break 2;
                    }
                    if ($buf[$i] === '\\') {
                        if ($i + 1 >= $len && !$eof) {
                            break 2;
                        }
                        $i += 2;
                        break;
                    }
                    // 引用符。二つ続けば、引用符そのもの
                    if ($i + 1 >= $len && !$eof) {
                        break 2;
                    }
                    if ($i + 1 < $len && $buf[$i + 1] === $st) {
                        $i += 2;
                        break;
                    }
                    $st = 'normal';
                    $i++;
                    break;
            }
        }
        $scan = ['pos' => min($i, $len), 'state' => $st];
        return null;
    }

    // ------------------------------------------------------------------ 接続の設定

    /**
     * 作業のあいだだけ、接続の設定を mysqldump と同じにする（文字は utf8mb4、時刻は UTC、
     * 外部キーの確認をしない）。終わったら session_end() で元に戻す。
     */
    private static function session_begin(): array
    {
        global $wpdb;
        $old = $wpdb->get_row('SELECT @@SESSION.sql_mode, @@SESSION.time_zone, @@SESSION.foreign_key_checks, @@SESSION.unique_checks', ARRAY_N); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $collate = strpos((string) $wpdb->collate, 'utf8mb4_') === 0 ? (string) $wpdb->collate : 'utf8mb4_unicode_ci';
        $wpdb->set_charset($wpdb->dbh, 'utf8mb4', $collate);
        $wpdb->query("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', SESSION time_zone = '+00:00', SESSION foreign_key_checks = 0, SESSION unique_checks = 0"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return is_array($old) ? $old : [];
    }

    private static function session_end(array $old): void
    {
        global $wpdb;
        $wpdb->set_charset($wpdb->dbh);
        if (count($old) === 4) {
            $wpdb->query($wpdb->prepare('SET SESSION sql_mode = %s, SESSION time_zone = %s, SESSION foreign_key_checks = %d, SESSION unique_checks = %d', $old[0], $old[1], (int) $old[2], (int) $old[3])); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        }
    }
}
