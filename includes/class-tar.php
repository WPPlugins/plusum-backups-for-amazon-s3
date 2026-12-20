<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する（記録と WP-CLI にはそのまま書く）
// phpcs:disable WordPress.WP.AlternativeFunctions -- 作業フォルダ（公開フォルダの外のことが多い）の大きなファイルを少しずつ読み書きする。WP_Filesystem は使えない場所があり、流して読み書きもできないため

/**
 * tar.gz のまとめと展開（PHP だけ、区切って続けられる形）。
 *
 * 中身の形は GNU tar の「tar -C 公開フォルダ -cf - .」と同じ（./ で始まる名前、長い名前は
 * GNU の ././@LongLink）。GNU tar・bsdtar で作ったもの（POSIX の pax の長い名前も）も展開できる。
 *
 * どちらも step(&$state, $deadline) を、終わる（true を返す）まで何度でも呼ぶ。$state は
 * JSON にして保存し、次の回（別のリクエストでもよい）に渡す。
 */
final class PZS3B_Tar
{
    private const BLOCK = 512;
    private const CHUNK = 1048576;

    // ------------------------------------------------------------------ まとめる

    /**
     * まとめる作業の始まりの状態。
     *
     * @param string[] $excludes "./wp-content/cache" の形（公開フォルダからの相対パス。* ? も使える）
     */
    public static function pack_state(string $root, string $out, array $excludes = [], int $level = 6): array
    {
        $ex = [];
        foreach ($excludes as $e) {
            $e = trim(preg_replace('#^\./#', '', (string) $e), '/');
            if ($e !== '' && $e !== '.') {
                $ex[] = $e;
            }
        }
        return [
            'root' => rtrim($root, '/'),
            'out' => $out,
            'level' => $level,
            'excludes' => array_values(array_unique($ex)),
            'gz' => [],
            'started' => false,
            'stack' => [],
            'cur' => null,
            'count' => 0,
            'warnings' => [],
            'done' => false,
        ];
    }

    /** まとめる作業を $deadline（microtime）まで進める。終わったら true。 */
    public static function pack_step(array &$s, float $deadline): bool
    {
        if ($s['done']) {
            return true;
        }
        $gz = new PZS3B_GzWriter($s['out'], (int) $s['level'], $s['gz']);
        try {
            if (!$s['started']) {
                $st = @lstat($s['root']);
                if ($st === false || !is_dir($s['root'])) {
                    throw new RuntimeException(sprintf('Folder not found: %s', $s['root']));
                }
                $gz->write(self::header('./', '5', $st['mode'], 0, $st['mtime'], '', $st['uid'], $st['gid']));
                $s['count']++;
                $s['stack'][] = ['rel' => '', 'names' => self::listdir($s['root'], $s), 'i' => 0];
                $s['started'] = true;
            }
            $progress = false;
            while (true) {
                if ($progress && (microtime(true) >= $deadline || self::full($s, $gz))) {
                    break;
                }
                $progress = true;
                if ($s['cur'] !== null) {
                    self::pack_file_data($s, $gz, $deadline);
                    continue;
                }
                $n = count($s['stack']);
                if ($n === 0) {
                    $gz->write(str_repeat("\0", self::BLOCK * 2));
                    $s['done'] = true;
                    break;
                }
                $top = &$s['stack'][$n - 1];
                if ($top['i'] >= count($top['names'])) {
                    unset($top);
                    array_pop($s['stack']);
                    continue;
                }
                $name = $top['names'][$top['i']++];
                $rel = $top['rel'] === '' ? $name : $top['rel'] . '/' . $name;
                unset($top);
                if (self::excluded($rel, $s['excludes'])) {
                    continue;
                }
                self::pack_entry($s, $gz, $rel);
            }
        } finally {
            $s['gz'] = $gz->close();
        }
        return $s['done'];
    }

    private static function pack_entry(array &$s, PZS3B_GzWriter $gz, string $rel): void
    {
        $path = $s['root'] . '/' . $rel;
        $st = @lstat($path);
        if ($st === false) {
            $s['warnings'][] = sprintf('Vanished while working: ./%s', $rel);
            return;
        }
        $type = $st['mode'] & 0170000;
        if ($type === 0120000) { // シンボリックリンク
            $target = @readlink($path);
            if ($target === false) {
                $s['warnings'][] = sprintf('Cannot read the link, skipped: ./%s', $rel);
                return;
            }
            $gz->write(self::header('./' . $rel, '2', $st['mode'], 0, $st['mtime'], $target, $st['uid'], $st['gid']));
            $s['count']++;
        } elseif ($type === 0040000) { // フォルダ
            if (!is_readable($path) || !is_executable($path)) {
                $s['warnings'][] = sprintf('Cannot read, skipped: ./%s', $rel);
                return;
            }
            $gz->write(self::header('./' . $rel . '/', '5', $st['mode'], 0, $st['mtime'], '', $st['uid'], $st['gid']));
            $s['count']++;
            $s['stack'][] = ['rel' => $rel, 'names' => self::listdir($path, $s), 'i' => 0];
        } elseif ($type === 0100000) { // ふつうのファイル
            if (!is_readable($path)) {
                $s['warnings'][] = sprintf('Cannot read, skipped: ./%s', $rel);
                return;
            }
            $size = (int) $st['size'];
            $gz->write(self::header('./' . $rel, '0', $st['mode'], $size, $st['mtime'], '', $st['uid'], $st['gid']));
            $s['count']++;
            $s['cur'] = ['rel' => $rel, 'size' => $size, 'done' => 0];
            if ($size === 0) {
                $s['cur'] = null;
            }
        }
        // そのほか（FIFO・ソケットなど）は入れない（GNU tar も中身は入れない）
    }

    /** 今のファイルの中身を書く。時間が来たら途中でやめて、次の回に続きを書く。 */
    private static function pack_file_data(array &$s, PZS3B_GzWriter $gz, float $deadline): void
    {
        $cur = &$s['cur'];
        $path = $s['root'] . '/' . $cur['rel'];
        $fh = @fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 大きなファイルを少しずつ読むため
        $changed = false;
        if ($fh !== false && $cur['done'] > 0) {
            fseek($fh, $cur['done']);
        }
        while ($cur['done'] < $cur['size']) {
            $want = min(self::CHUNK, $cur['size'] - $cur['done']);
            $data = $fh === false ? '' : fread($fh, $want); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
            if ($data === false || $data === '') {
                // 途中で短くなった。宣言した大きさまで 0 で埋める（GNU tar と同じ）
                $data = str_repeat("\0", $want);
                $changed = true;
            }
            $gz->write($data);
            $cur['done'] += strlen($data);
            if ($cur['done'] < $cur['size'] && (microtime(true) >= $deadline || self::full($s, $gz))) {
                break;
            }
        }
        if ($fh !== false) {
            fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        }
        if ($changed || $fh === false) {
            $s['warnings'][] = sprintf('Changed while working (may be incomplete): ./%s', $cur['rel']);
        }
        if ($cur['done'] >= $cur['size']) {
            $pad = (self::BLOCK - $cur['size'] % self::BLOCK) % self::BLOCK;
            if ($pad > 0) {
                $gz->write(str_repeat("\0", $pad));
            }
            unset($cur);
            $s['cur'] = null;
        }
    }

    /** 出力のファイルが上限（max_raw。0 なら上限なし）に達したか。小分けに送るときの区切りに使う。 */
    public static function full(array $s, PZS3B_GzWriter $gz): bool
    {
        return !empty($s['max_raw']) && $gz->position()['raw'] >= (int) $s['max_raw'];
    }

    /** @return string[] */
    private static function listdir(string $dir, array &$s): array
    {
        $names = @scandir($dir, SCANDIR_SORT_ASCENDING);
        if ($names === false) {
            $s['warnings'][] = sprintf('Cannot list the folder: %s', $dir);
            return [];
        }
        return array_values(array_filter($names, static function ($n) {
            return $n !== '.' && $n !== '..';
        }));
    }

    public static function excluded(string $rel, array $excludes): bool
    {
        foreach ($excludes as $e) {
            if ($rel === $e || strncmp($rel, $e . '/', strlen($e) + 1) === 0) {
                return true;
            }
            if (strpbrk($e, '*?[') !== false && fnmatch($e, $rel)) {
                return true;
            }
        }
        return false;
    }

    /** tar の見出し（長い名前は GNU の ././@LongLink を前に付ける）。 */
    public static function header(string $name, string $type, int $mode, int $size, int $mtime, string $link = '', int $uid = 0, int $gid = 0): string
    {
        $out = '';
        if (strlen($name) > 100) {
            $out .= self::block('././@LongLink', 'L', 0, strlen($name) + 1, 0, '', 0, 0)
                . self::padded($name . "\0");
            $name = substr($name, 0, 100);
        }
        if (strlen($link) > 100) {
            $out .= self::block('././@LongLink', 'K', 0, strlen($link) + 1, 0, '', 0, 0)
                . self::padded($link . "\0");
            $link = substr($link, 0, 100);
        }
        return $out . self::block($name, $type, $mode & 07777, $size, $mtime, $link, $uid, $gid);
    }

    private static function block(string $name, string $type, int $mode, int $size, int $mtime, string $link, int $uid, int $gid): string
    {
        $h = str_pad($name, 100, "\0")
            . sprintf('%07o', $mode) . "\0"
            . self::num($uid, 8)
            . self::num($gid, 8)
            . self::num($size, 12)
            . self::num(max(0, $mtime), 12)
            . '        '
            . $type
            . str_pad($link, 100, "\0")
            . "ustar  \0"
            . str_repeat("\0", 32 + 32 + 8 + 8 + 155 + 12);
        $sum = 0;
        for ($i = 0; $i < self::BLOCK; $i++) {
            $sum += ord($h[$i]);
        }
        return substr_replace($h, sprintf('%06o', $sum) . "\0 ", 148, 8);
    }

    /** 数の欄。8 進で入らない大きさは GNU の 256 進（先頭のビットを立てる）。 */
    private static function num(int $v, int $len): string
    {
        if ($v < 0) {
            $v = 0;
        }
        if ($v < 8 ** ($len - 1)) {
            return sprintf('%0' . ($len - 1) . 'o', $v) . "\0";
        }
        $bytes = '';
        for ($i = 0; $i < $len; $i++) {
            $bytes = chr($v & 0xff) . $bytes;
            $v >>= 8;
        }
        return chr(ord($bytes[0]) | 0x80) . substr($bytes, 1);
    }

    private static function padded(string $data): string
    {
        $pad = (self::BLOCK - strlen($data) % self::BLOCK) % self::BLOCK;
        return $data . str_repeat("\0", $pad);
    }

    // ------------------------------------------------------------------ 展開する

    public static function unpack_state(string $src, string $dest): array
    {
        return [
            'src' => $src,
            'dest' => rtrim($dest, '/'),
            'gz' => [],
            'cur' => null,
            'count' => 0,
            'warnings' => [],
            'done' => false,
        ];
    }

    /** 展開を $deadline（microtime）まで進める。終わったら true。 */
    public static function unpack_step(array &$s, float $deadline): bool
    {
        if ($s['done']) {
            return true;
        }
        if (!is_dir($s['dest']) && !@mkdir($s['dest'], 0755, true)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
            throw new RuntimeException(sprintf('Cannot create the folder %s.', $s['dest']));
        }
        $base = realpath($s['dest']);
        $r = new PZS3B_GzReader($s['src'], $s['gz']);
        try {
            $progress = false;
            while (true) {
                if ($progress && microtime(true) >= $deadline) {
                    break;
                }
                $progress = true;
                if ($s['cur'] !== null) {
                    self::unpack_file_data($s, $r, $deadline);
                    continue;
                }
                $r->forget_before($r->tell());
                if (!self::unpack_entry($s, $r, (string) $base)) {
                    $s['done'] = true;
                    break;
                }
            }
            $s['gz'] = $r->checkpoint();
        } finally {
            $r->close();
        }
        return $s['done'];
    }

    /** 見出しを一つ読んで処理する。終わりの印なら false。 */
    private static function unpack_entry(array &$s, PZS3B_GzReader $r, string $base): bool
    {
        $long_name = null;
        $long_link = null;
        $pax = [];
        while (true) {
            if ($r->at_end()) {
                return false; // 終わりの印がなくても、ここで終わり
            }
            $h = $r->read_exact(self::BLOCK);
            if (trim($h, "\0") === '') {
                return false;
            }
            $f = self::parse($h);
            $pad = (self::BLOCK - $f['size'] % self::BLOCK) % self::BLOCK;
            if ($f['type'] === 'L' || $f['type'] === 'K') {
                $v = rtrim($r->read_exact($f['size']), "\0");
                $r->skip($pad);
                if ($f['type'] === 'L') {
                    $long_name = $v;
                } else {
                    $long_link = $v;
                }
                continue;
            }
            if ($f['type'] === 'x' || $f['type'] === 'g') {
                $data = $r->read_exact($f['size']);
                $r->skip($pad);
                if ($f['type'] === 'x') {
                    $pax = array_merge($pax, self::parse_pax($data));
                }
                continue;
            }
            break;
        }
        $name = $pax['path'] ?? $long_name ?? $f['name'];
        $link = $pax['linkpath'] ?? $long_link ?? $f['link'];
        $size = isset($pax['size']) ? (int) $pax['size'] : $f['size'];
        $mtime = isset($pax['mtime']) ? (int) $pax['mtime'] : $f['mtime'];
        $pad = (self::BLOCK - $size % self::BLOCK) % self::BLOCK;
        $type = $f['type'];
        $has_data = in_array($type, ['0', "\0", '7'], true) || !in_array($type, ['1', '2', '3', '4', '5', '6'], true);

        $rel = self::safe_rel($name);
        $s['count']++;
        if ($rel === null) {
            $s['warnings'][] = sprintf('Unsafe name, skipped: %s', $name);
            if ($has_data) {
                $r->skip($size + $pad);
            }
            return true;
        }
        if ($rel === '') {
            return true; // ./ そのもの
        }
        $path = $s['dest'] . '/' . $rel;
        if (!self::inside($base, dirname($path))) {
            $s['warnings'][] = sprintf('Outside the destination, skipped: %s', $name);
            if ($has_data) {
                $r->skip($size + $pad);
            }
            return true;
        }
        switch ($type) {
            case '5':
                if (!is_dir($path)) {
                    self::remove_if_not_dir($path);
                    if (!@mkdir($path, 0755, true)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
                        throw new RuntimeException(sprintf('Cannot create the folder %s.', $path));
                    }
                }
                @chmod($path, ($f['mode'] & 07777) | 0700); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
                return true;
            case '2':
                self::ensure_parent($path);
                self::remove_if_not_dir($path);
                if (!self::link_inside($rel, $link)) {
                    // 行き先が dest の外へ出るリンク（細工された backup）は作らない
                    $s['warnings'][] = sprintf('Unsafe link target, skipped: ./%s', $rel);
                    return true;
                }
                if (!@symlink($link, $path)) {
                    $s['warnings'][] = sprintf('Cannot create the link: ./%s', $rel);
                }
                return true;
            case '1':
                self::ensure_parent($path);
                $target_rel = self::safe_rel($link);
                $target = $target_rel === null ? null : $s['dest'] . '/' . $target_rel;
                self::remove_if_not_dir($path);
                // ハードリンクの行き先は、dest の中にある通常のファイルに限る（シンボリックリンク経由で外へ出させない）
                if ($target === null || is_link($target) || !is_file($target) || !self::inside($base, $target) || !@copy($target, $path)) {
                    $s['warnings'][] = sprintf('Cannot create the hard link: ./%s', $rel);
                } else {
                    self::finish_file(['path' => $path, 'mode' => $f['mode'] & 07777, 'mtime' => $mtime]);
                }
                return true;
            case '0':
            case "\0":
            case '7':
                self::ensure_parent($path);
                self::remove_if_not_dir($path);
                $s['cur'] = ['path' => $path, 'size' => $size, 'done' => 0, 'mode' => $f['mode'] & 07777, 'mtime' => $mtime];
                $fh = @fopen($path, 'wb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                if ($fh === false) {
                    throw new RuntimeException(sprintf('Cannot write %s.', $path));
                }
                fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                if ($size === 0) {
                    self::finish_file($s['cur']);
                    $s['cur'] = null;
                }
                return true;
            default:
                // 装置ファイルなどは作らない。中身があれば読み飛ばす
                if ($has_data && $size > 0) {
                    $r->skip($size + $pad);
                }
                return true;
        }
    }

    private static function unpack_file_data(array &$s, PZS3B_GzReader $r, float $deadline): void
    {
        $cur = &$s['cur'];
        $fh = @fopen($cur['path'], 'cb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 前の回の続きから書くため
        if ($fh === false) {
            throw new RuntimeException(sprintf('Cannot write %s.', $cur['path']));
        }
        ftruncate($fh, $cur['done']);
        fseek($fh, $cur['done']);
        try {
            while ($cur['done'] < $cur['size']) {
                $data = $r->read_exact(min(self::CHUNK, $cur['size'] - $cur['done']));
                for ($w = 0, $len = strlen($data); $w < $len;) {
                    $n = fwrite($fh, $w === 0 ? $data : substr($data, $w)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                    if ($n === false || $n === 0) {
                        throw new RuntimeException(sprintf('Cannot write %s (is the disk full?).', $cur['path']));
                    }
                    $w += $n;
                }
                $cur['done'] += strlen($data);
                if ($cur['done'] < $cur['size'] && microtime(true) >= $deadline) {
                    break;
                }
            }
        } finally {
            fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        }
        if ($cur['done'] >= $cur['size']) {
            $pad = (self::BLOCK - $cur['size'] % self::BLOCK) % self::BLOCK;
            $r->skip($pad);
            self::finish_file($cur);
            unset($cur);
            $s['cur'] = null;
        }
    }

    private static function finish_file(array $cur): void
    {
        @chmod($cur['path'], $cur['mode']); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
        @touch($cur['path'], $cur['mtime']); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
    }

    /** @return array{name:string,mode:int,size:int,mtime:int,type:string,link:string} */
    private static function parse(string $h): array
    {
        $sum = 0;
        $ssum = 0;
        for ($i = 0; $i < self::BLOCK; $i++) {
            $c = ($i >= 148 && $i < 156) ? 32 : ord($h[$i]);
            $sum += $c;
            $ssum += $c > 127 ? $c - 256 : $c;
        }
        $want = self::octal(substr($h, 148, 8));
        if ($want !== $sum && $want !== $ssum) {
            throw new RuntimeException('The archive is damaged (a header checksum does not match).');
        }
        $name = self::cstr(substr($h, 0, 100));
        $magic = substr($h, 257, 6);
        if ($magic === "ustar\0") { // POSIX: 名前の前半が prefix 欄にある
            $prefix = self::cstr(substr($h, 345, 155));
            if ($prefix !== '') {
                $name = $prefix . '/' . $name;
            }
        }
        return [
            'name' => $name,
            'mode' => self::octal(substr($h, 100, 8)),
            'size' => self::number(substr($h, 124, 12)),
            'mtime' => self::number(substr($h, 136, 12)),
            'type' => $h[156],
            'link' => self::cstr(substr($h, 157, 100)),
        ];
    }

    /** @return array<string,string> */
    private static function parse_pax(string $data): array
    {
        $out = [];
        $pos = 0;
        $len = strlen($data);
        while ($pos < $len) {
            $sp = strpos($data, ' ', $pos);
            if ($sp === false) {
                break;
            }
            $n = (int) substr($data, $pos, $sp - $pos);
            if ($n <= 0) {
                break;
            }
            $rec = substr($data, $sp + 1, $n - ($sp - $pos) - 2);
            $eq = strpos($rec, '=');
            if ($eq !== false) {
                $out[substr($rec, 0, $eq)] = substr($rec, $eq + 1);
            }
            $pos += $n;
        }
        return $out;
    }

    private static function cstr(string $s): string
    {
        $z = strpos($s, "\0");
        return $z === false ? $s : substr($s, 0, $z);
    }

    private static function octal(string $s): int
    {
        $s = trim(self::cstr($s), " \0");
        return $s === '' ? 0 : (int) octdec($s);
    }

    private static function number(string $s): int
    {
        if ((ord($s[0]) & 0x80) !== 0) { // GNU の 256 進
            $v = ord($s[0]) & 0x7f;
            for ($i = 1, $n = strlen($s); $i < $n; $i++) {
                $v = ($v << 8) | ord($s[$i]);
            }
            return $v;
        }
        return self::octal($s);
    }

    /** ./ や / を除いた相対パス。.. を含むなど危ないものは null。 */
    private static function safe_rel(string $name): ?string
    {
        $name = str_replace('\\', '/', $name);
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
     * シンボリックリンクの行き先が dest の中に収まるか（文字として確かめる。行き先はまだ無いことがある）。
     * 絶対パスや、.. で dest の上に出る行き先は拒否する。
     */
    private static function link_inside(string $rel, string $link): bool
    {
        if ($link === '' || $link[0] === '/' || preg_match('#^[A-Za-z]:#', $link) === 1) {
            return false;
        }
        $dir = dirname($rel);
        $parts = $dir === '.' ? [] : explode('/', $dir);
        foreach (explode('/', str_replace('\\', '/', $link)) as $p) {
            if ($p === '' || $p === '.') {
                continue;
            }
            if ($p === '..') {
                if (!$parts) {
                    return false;
                }
                array_pop($parts);
            } else {
                $parts[] = $p;
            }
        }
        return true;
    }

    /** $dir（なければ、ある所まで遡る）が展開先の中か。リンクをたどって外に出るのを防ぐ。 */
    private static function inside(string $base, string $dir): bool
    {
        while (!file_exists($dir) && !is_link($dir)) {
            $up = dirname($dir);
            if ($up === $dir) {
                return false;
            }
            $dir = $up;
        }
        $real = realpath($dir);
        return $real !== false && ($real === $base || strncmp($real, $base . '/', strlen($base) + 1) === 0);
    }

    private static function ensure_parent(string $path): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
            throw new RuntimeException(sprintf('Cannot create the folder %s.', $dir));
        }
    }

    /** ファイルやリンクがあれば消す（フォルダは残す）。 */
    private static function remove_if_not_dir(string $path): void
    {
        if (is_link($path) || (file_exists($path) && !is_dir($path))) {
            @unlink($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
        }
    }
}
