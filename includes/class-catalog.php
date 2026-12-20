<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する（記録と WP-CLI にはそのまま書く）

/**
 * S3 にあるバックアップの一覧（このプラグインの形式: <prefix><ID>/manifest.json ほか）。
 */
final class PZS3B_Catalog
{
    /**
     * @return array<int, array{id:string,type:string,time:int,size:int,complete:bool,modified:int,objects:array<string,array{key:string,size:int}>}>
     */
    public static function s3_sets(PZS3B_Config $cfg, ?PZS3B_S3 $s3 = null): array
    {
        $s3 = $s3 ?? $cfg->s3();
        $prefix = (string) $cfg->c['prefix'];
        $sets = [];
        foreach ($s3->list_objects($prefix) as $o) {
            $rest = substr($o['key'], strlen($prefix));
            $p = strpos($rest, '/');
            if ($p === false) {
                continue;
            }
            $id = substr($rest, 0, $p);
            $name = substr($rest, $p + 1);
            // ID の形のフォルダだけを数える（移転で分けた置き場所 <prefix><ドメイン>/ などは入れない）
            if (!preg_match('/^\d{8}-\d{6}$/', $id) || $name === '' || strpos($name, '/') !== false) {
                continue;
            }
            if (!isset($sets[$id])) {
                $sets[$id] = ['id' => $id, 'type' => 'own', 'time' => self::id_time($id), 'size' => 0, 'complete' => false, 'objects' => [], 'modified' => 0];
            }
            $sets[$id]['objects'][$name] = ['key' => $o['key'], 'size' => $o['size']];
            $sets[$id]['size'] += $o['size'];
            // S3 に置いた時刻（時間帯に左右されない。古い世代を消す順番に使う）
            $sets[$id]['modified'] = max($sets[$id]['modified'], (int) ($o['modified'] ?? 0));
            if ($name === 'manifest.json') {
                $sets[$id]['complete'] = true;
            }
        }
        $sets = array_values($sets);
        usort($sets, static function ($a, $b) {
            return $b['time'] <=> $a['time'];
        });
        return $sets;
    }

    public static function id_time(string $id): int
    {
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})$/', $id, $m)) {
            return 0;
        }
        try {
            return (new DateTimeImmutable("$m[1]-$m[2]-$m[3] $m[4]:$m[5]:$m[6]", PZS3B_Util::tz()))->getTimestamp();
        } catch (Exception $e) {
            return 0;
        }
    }
}
