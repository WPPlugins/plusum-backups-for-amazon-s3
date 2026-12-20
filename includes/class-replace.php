<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する（記録と WP-CLI にはそのまま書く）

/**
 * データベースの中の文字の置き換え（移転で URL と公開フォルダの場所を変える。WP-CLI の search-replace の代わり）。
 *
 * シリアライズされた値は、unserialize せずに形を読んで、文字列の中身だけを置き換えて長さを数え直す
 * （クラスのオブジェクトが入っていても壊さない。入れ子になったシリアライズも置き換える。配列の見出しは変えない）。
 * 表は主キーの順に少しずつ読み、変わった行だけを主キーで書き直す。guid の列は変えない（WordPress の決まり）。
 *
 * step(&$state, $deadline) を、終わる（true を返す）まで何度でも呼ぶ。
 */
final class PZS3B_Replace
{
    private const BATCH = 300;

    /**
     * @param string[]                              $tables 置き換える表
     * @param array<int,array{from:string,to:string}> $pairs  置き換える組（上から順に）
     */
    public static function state(array $tables, array $pairs): array
    {
        return [
            'tables' => array_values($tables),
            'pairs' => array_values(array_map(static function ($p) {
                return ['from' => (string) $p['from'], 'to' => (string) $p['to']];
            }, $pairs)),
            'ti' => 0,
            'plan' => null,
            'last' => null,
            'rows' => 0,
            'warnings' => [],
            'done' => false,
        ];
    }

    public static function step(array &$s, float $deadline): bool
    {
        global $wpdb;
        if ($s['done']) {
            return true;
        }
        $suppress = $wpdb->suppress_errors(true);
        try {
            $progress = false;
            while (!$s['done']) {
                if ($progress && microtime(true) >= $deadline) {
                    break;
                }
                $progress = true;
                if ($s['ti'] >= count($s['tables'])) {
                    $s['done'] = true;
                    break;
                }
                $t = $s['tables'][$s['ti']];
                if ($s['plan'] === null) {
                    $s['plan'] = self::plan($t);
                    $s['last'] = null;
                    if ($s['plan']['skip'] !== '') {
                        $s['warnings'][] = $s['plan']['skip'];
                    }
                }
                if ($s['plan']['skip'] !== '' || !$s['plan']['cols'] || !self::batch($s, $t)) {
                    $s['ti']++;
                    $s['plan'] = null;
                }
            }
        } finally {
            $wpdb->suppress_errors($suppress);
        }
        return $s['done'];
    }

    /** 文字の列と主キーを調べる。主キーのない表は置き換えない（行を特定して書き直せないため）。 */
    private static function plan(string $t): array
    {
        global $wpdb;
        $cols = [];
        $pk = [];
        foreach ((array) $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i', $t), ARRAY_A) as $c) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $name = (string) $c['Field'];
            $type = strtolower((string) $c['Type']);
            if ($c['Key'] === 'PRI') {
                $pk[] = $name;
            }
            $extra = strtolower((string) ($c['Extra'] ?? ''));
            if (strpos($extra, 'generated') !== false || strpos($extra, 'persistent') !== false) {
                continue;
            }
            if ($name !== 'guid' && preg_match('/^(char|varchar|tinytext|text|mediumtext|longtext|json)\b/', $type)) {
                $cols[] = $name;
            }
        }
        $skip = '';
        if ($cols && !$pk) {
            $skip = sprintf('表 %s には主キーがないので、文字の置き換えをしていません', $t);
        }
        return ['cols' => $cols, 'pk' => $pk, 'skip' => $skip];
    }

    /** 一回分の行を読んで置き換える。この表が終わったら false。 */
    private static function batch(array &$s, string $t): bool
    {
        global $wpdb;
        $plan = $s['plan'];
        $sel = array_values(array_unique(array_merge($plan['pk'], $plan['cols'])));
        // どれかの文字の列に、置き換える文字が入っている行だけを読む
        $likes = [];
        $args = array_merge($sel, [$t]);
        foreach ($plan['cols'] as $c) {
            foreach ($s['pairs'] as $p) {
                $likes[] = '%i LIKE %s';
                $args[] = $c;
                $args[] = '%' . $wpdb->esc_like($p['from']) . '%';
            }
        }
        $pk_list = implode(', ', array_fill(0, count($plan['pk']), '%i'));
        $sql = 'SELECT ' . implode(', ', array_fill(0, count($sel), '%i')) . ' FROM %i WHERE (' . implode(' OR ', $likes) . ')';
        // 主キーの位置で前へ進む（書き直した行がまた条件に合っても、二度は読まない）
        if (is_array($s['last'] ?? null)) {
            $sql .= ' AND (' . $pk_list . ') > (' . implode(', ', array_fill(0, count($plan['pk']), '%s')) . ')';
            $args = array_merge($args, $plan['pk'], array_map('strval', $s['last']));
        }
        $sql .= ' ORDER BY ' . $pk_list . ' LIMIT %d';
        $args = array_merge($args, $plan['pk'], [self::BATCH]);
        $rows = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- 表と列の名前は %i、値は %s・%d で prepare している
        if ($wpdb->last_error !== '') {
            throw new RuntimeException(sprintf('Cannot read table %s: %s', $t, $wpdb->last_error));
        }
        if (!$rows) {
            $s['last'] = null;
            return false;
        }
        foreach ($rows as $row) {
            $s['last'] = array_map(static function ($k) use ($row) {
                return $row[$k];
            }, $plan['pk']);
            $set = [];
            foreach ($plan['cols'] as $c) {
                if ($row[$c] === null) {
                    continue;
                }
                $new = self::value((string) $row[$c], $s['pairs']);
                if ($new !== $row[$c]) {
                    $set[$c] = $new;
                }
            }
            if (!$set) {
                continue;
            }
            $where = [];
            foreach ($plan['pk'] as $k) {
                $where[$k] = $row[$k];
            }
            if ($wpdb->update($t, $set, $where) === false) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                throw new RuntimeException(sprintf('Cannot update table %s: %s', $t, $wpdb->last_error));
            }
            $s['rows']++;
        }
        if (count($rows) < self::BATCH) {
            $s['last'] = null;
            return false;
        }
        return true;
    }

    // ------------------------------------------------------------------ 値の置き換え

    /**
     * 一つの値を置き換える。シリアライズされた値なら形を保って中の文字列を置き換える
     * （形が読めないときは手を付けない。長さが合わなくなって壊れるのを避けるため）。
     *
     * @param array<int,array{from:string,to:string}> $pairs
     */
    public static function value(string $v, array $pairs): string
    {
        if (!self::has_any($v, $pairs)) {
            return $v;
        }
        if (self::looks_serialized($v)) {
            $pos = 0;
            $out = self::parse($v, $pos, $pairs);
            if ($out !== null && $pos === strlen($v)) {
                return $out;
            }
            return $v;
        }
        foreach ($pairs as $p) {
            $v = str_replace($p['from'], $p['to'], $v);
        }
        return $v;
    }

    private static function has_any(string $v, array $pairs): bool
    {
        foreach ($pairs as $p) {
            if ($p['from'] !== '' && strpos($v, $p['from']) !== false) {
                return true;
            }
        }
        return false;
    }

    private static function looks_serialized(string $v): bool
    {
        $v = trim($v);
        if ($v === 'N;') {
            return true;
        }
        return strlen($v) >= 4 && $v[1] === ':' && strpos('abdisOCrRE', $v[0]) !== false && in_array(substr($v, -1), [';', '}'], true);
    }

    /**
     * シリアライズの一つの値を読み、置き換えたものを返す（読めなければ null）。
     *
     * @param array<int,array{from:string,to:string}> $pairs
     */
    private static function parse(string $s, int &$pos, array $pairs, bool $is_key = false): ?string
    {
        $len = strlen($s);
        if ($pos >= $len) {
            return null;
        }
        $t = $s[$pos];
        if ($t === 'N') {
            if (substr($s, $pos, 2) !== 'N;') {
                return null;
            }
            $pos += 2;
            return 'N;';
        }
        if (($t === 'b' || $t === 'i' || $t === 'd' || $t === 'r' || $t === 'R') && ($s[$pos + 1] ?? '') === ':') {
            $end = strpos($s, ';', $pos);
            if ($end === false) {
                return null;
            }
            $out = substr($s, $pos, $end - $pos + 1);
            $pos = $end + 1;
            return $out;
        }
        if ($t === 's' && ($s[$pos + 1] ?? '') === ':') {
            $colon = strpos($s, ':', $pos + 2);
            if ($colon === false) {
                return null;
            }
            $n = substr($s, $pos + 2, $colon - $pos - 2);
            if (!ctype_digit($n) || ($s[$colon + 1] ?? '') !== '"') {
                return null;
            }
            $n = (int) $n;
            $start = $colon + 2;
            if ($start + $n + 2 > $len || substr($s, $start + $n, 2) !== '";') {
                return null;
            }
            $str = substr($s, $start, $n);
            $pos = $start + $n + 2;
            $new = $is_key ? $str : self::value($str, $pairs); // 中がシリアライズならそれも置き換える
            return 's:' . strlen($new) . ':"' . $new . '";';
        }
        if ($t === 'a' && ($s[$pos + 1] ?? '') === ':') {
            $colon = strpos($s, ':', $pos + 2);
            if ($colon === false || ($s[$colon + 1] ?? '') !== '{') {
                return null;
            }
            $n = substr($s, $pos + 2, $colon - $pos - 2);
            if (!ctype_digit($n)) {
                return null;
            }
            $pos = $colon + 2;
            $out = 'a:' . $n . ':{';
            for ($i = 0; $i < 2 * (int) $n; $i++) {
                $v = self::parse($s, $pos, $pairs, $i % 2 === 0);
                if ($v === null) {
                    return null;
                }
                $out .= $v;
            }
            if (($s[$pos] ?? '') !== '}') {
                return null;
            }
            $pos++;
            return $out . '}';
        }
        if (($t === 'O' || $t === 'C' || $t === 'E') && ($s[$pos + 1] ?? '') === ':') {
            // クラス名（O・C）や列挙の値（E）: 長さ:"名前"
            $colon = strpos($s, ':', $pos + 2);
            if ($colon === false) {
                return null;
            }
            $n = substr($s, $pos + 2, $colon - $pos - 2);
            if (!ctype_digit($n) || ($s[$colon + 1] ?? '') !== '"') {
                return null;
            }
            $name_end = $colon + 2 + (int) $n;
            if (($s[$name_end] ?? '') !== '"') {
                return null;
            }
            if ($t === 'E') {
                if (($s[$name_end + 1] ?? '') !== ';') {
                    return null;
                }
                $out = substr($s, $pos, $name_end + 2 - $pos);
                $pos = $name_end + 2;
                return $out;
            }
            $head = substr($s, $pos, $name_end + 2 - $pos); // O:5:"Class":
            $c2 = strpos($s, ':', $name_end + 2);
            if ($c2 === false || ($s[$c2 + 1] ?? '') !== '{') {
                return null;
            }
            $count = substr($s, $name_end + 2, $c2 - $name_end - 2);
            if (!ctype_digit($count)) {
                return null;
            }
            if ($t === 'C') {
                // 独自の形でシリアライズされたもの: 中身はそのまま
                $body_end = $c2 + 2 + (int) $count;
                if (($s[$body_end] ?? '') !== '}') {
                    return null;
                }
                $out = substr($s, $pos, $body_end + 1 - $pos);
                $pos = $body_end + 1;
                return $out;
            }
            $pos = $c2 + 2;
            $out = $head . $count . ':{';
            for ($i = 0; $i < 2 * (int) $count; $i++) {
                $v = self::parse($s, $pos, $pairs, $i % 2 === 0);
                if ($v === null) {
                    return null;
                }
                $out .= $v;
            }
            if (($s[$pos] ?? '') !== '}') {
                return null;
            }
            $pos++;
            return $out . '}';
        }
        return null;
    }
}
