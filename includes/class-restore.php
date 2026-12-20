<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する（記録と WP-CLI にはそのまま書く）

/**
 * 戻す・移すの道具（流れそのものは class-restore-job.php）。
 * 控えの一覧、バックアップの置き場所の読み取り、移転の計画と置き換える組を作る。
 */
final class PZS3B_Restore
{
    /** @return array<int, array{name:string,meta:array,path:string}> 新しい順 */
    public static function points(PZS3B_Config $cfg): array
    {
        $out = [];
        foreach (glob($cfg->base . '/rollback/*/meta.json') ?: [] as $mf) {
            $m = PZS3B_Util::json_read($mf);
            if ($m) {
                $out[] = ['name' => basename(dirname($mf)), 'meta' => $m, 'path' => dirname($mf)];
            }
        }
        usort($out, static function ($a, $b) {
            return strcmp($b['name'], $a['name']);
        });
        return $out;
    }

    /**
     * 移転の計画（何も書き換えない）。管理画面の確認の画面と、移すときの両方で使う。
     *
     * errors は進められないもの、cautions は強く進めるときだけ進められるもの、notes は知らせるだけのもの。
     * targets には接続設定（パスワードを含む）が入るので、画面に出さないこと。
     *
     * @param array<string, array{rel:string,label:string,config:string}> $now 移転先にある WordPress（installs() の結果）
     * @return array{old_url:string,new_url:string,old_root:string,new_root:string,pairs:array,new_prefix:?string,
     *               targets:array<int,array{info:array,db:array}>,errors:string[],cautions:string[],notes:string[]}
     */
    public static function plan_migration(PZS3B_Config $cfg, PZS3B_Config $src, array $man, array $now, ?string $url): array
    {
        $plan = [
            'old_url' => rtrim((string) ($man['site'] ?? ''), '/'),
            'new_url' => '',
            'old_root' => rtrim((string) ($man['docroot'] ?? ''), '/'),
            'new_root' => $cfg->docroot,
            'pairs' => [],
            'new_prefix' => null,
            'targets' => [],
            'errors' => [],
            'cautions' => [],
            'notes' => [],
        ];
        if ($plan['old_url'] === '' || $plan['old_root'] === '') {
            $plan['errors'][] = 'このバックアップには、サイトの URL か公開フォルダの場所が記録されていません。';
            return $plan;
        }
        $plan['new_url'] = $url !== null ? rtrim($url, '/') : $plan['old_url'];
        $old_path = rtrim((string) wp_parse_url($plan['old_url'], PHP_URL_PATH), '/');
        $new_path = rtrim((string) wp_parse_url($plan['new_url'], PHP_URL_PATH), '/');
        if ($old_path !== $new_path) {
            $plan['cautions'][] = "URL のフォルダの部分が変わります（「{$old_path}/」→「{$new_path}/」）。.htaccess の書き換えが要るので、この移転には対応していません。";
        }
        if (!isset($now[''])) {
            $plan['errors'][] = "移転先（{$cfg->docroot}）に WordPress が見つかりません。先にサーバーの管理画面で WordPress を入れてください（データベースと wp-config.php を作るため）。";
            return $plan;
        }

        // 書き戻し先のデータベース: 移転先の WordPress のもの（表の接頭辞はバックアップのものに合わせる）
        foreach ((array) $man['databases'] as $d) {
            if ((string) $d['rel'] !== '') {
                $plan['notes'][] = sprintf('%s/ の WordPress のデータベースは移しません（このプラグインが入っている WordPress のものだけを移します）。', $d['rel']);
                continue;
            }
            try {
                $db = PZS3B_Util::parse_wp_config($now['']['config']);
            } catch (Throwable $e) {
                $plan['errors'][] = $e->getMessage();
                continue;
            }
            $fresh_prefix = $db['prefix'];
            $db['prefix'] = (string) $d['prefix'];
            if ($fresh_prefix !== $db['prefix']) {
                $plan['notes'][] = "移転先の表の接頭辞は {$fresh_prefix} ですが、バックアップの {$db['prefix']} に合わせます（{$fresh_prefix} の表は使われずに残ります）。";
            }
            $plan['targets'][] = ['info' => $d, 'db' => $db];
        }

        // 別のドメインに移すとき、このサイトの設定が元のサイトと同じ置き場所を指していたら、置き場所を分ける。
        // 同じ置き場所にバックアップを取ると、世代の数え方で元のサイトのバックアップが消えるため。
        // 分けた先（元のプレフィックスの下のドメイン名のフォルダ）は、元のサイトの一覧と世代の数え方には入らない。
        $new_host = strtolower((string) wp_parse_url($plan['new_url'], PHP_URL_HOST));
        $host_changed = strcasecmp((string) wp_parse_url($plan['old_url'], PHP_URL_HOST), $new_host) !== 0;
        if ($host_changed && $cfg->has_file
            && $cfg->c['bucket'] === $src->c['bucket'] && $cfg->c['prefix'] === $src->c['prefix']) {
            $plan['new_prefix'] = $src->c['prefix'] . $new_host . '/';
            $plan['notes'][] = "このサイトのバックアップの置き場所を s3://{$cfg->c['bucket']}/{$plan['new_prefix']} に変えます（元のサイトのバックアップと混ざらないように）。";
        } elseif ($host_changed && !$cfg->has_file) {
            $plan['notes'][] = 'このサイトでバックアップを取るときは、元のサイトとは別の置き場所（prefix）を設定してください。';
        }

        $plan['pairs'] = self::replace_pairs($plan['old_url'], $plan['new_url'], $plan['old_root'], $plan['new_root']);
        return $plan;
    }

    /** バックアップの置き場所（s3://バケット/プレフィックス/）を指す設定。$from が null なら、このサイトの設定のまま。 */
    public static function source_config(PZS3B_Config $cfg, ?string $from): PZS3B_Config
    {
        $src = clone $cfg;
        if ($from !== null) {
            [$src->c['bucket'], $src->c['prefix']] = self::parse_from($from);
        }
        return $src;
    }

    /** @return array{0:string,1:string} バケットとプレフィックス（末尾に /） */
    public static function parse_from(string $from): array
    {
        if (!preg_match('#^s3://([a-z0-9][a-z0-9.-]{1,61}[a-z0-9])(?:/(.*))?$#', trim($from), $m)) {
            throw new InvalidArgumentException('バックアップの置き場所は s3://バケット名/wpbackup/ の形で指定してください');
        }
        $p = trim($m[2] ?? '', '/');
        if ($p !== '' && (!preg_match('#^[A-Za-z0-9._/-]+$#', $p) || strpos($p, '..') !== false)) {
            throw new InvalidArgumentException('プレフィックスに使えない文字があります: ' . $p);
        }
        return [$m[1], ($p === '' ? 'wpbackup' : $p) . '/'];
    }

    /** S3 のバックアップの中身の一覧（manifest.json）。このプラグインの形式だけ。 */
    public static function fetch_manifest(PZS3B_Config $src, array $set): ?array
    {
        if (($set['type'] ?? '') !== 'own' || empty($set['objects']['manifest.json']['key'])) {
            return null;
        }
        $man = json_decode($src->s3()->get_string($set['objects']['manifest.json']['key']), true);
        return is_array($man) && ($man['format'] ?? '') === 'pz-s3-backup/1' ? $man : null;
    }

    /**
     * 公開フォルダの中の WordPress（見つからなければ空）。
     *
     * @return array<string, array{rel:string,label:string,config:string}>
     */
    public static function installs(string $docroot): array
    {
        $out = [];
        try {
            foreach (PZS3B_Util::find_wp_installs($docroot) as $wp) {
                $out[$wp['rel']] = $wp;
            }
        } catch (RuntimeException $e) {
            return [];
        }
        return $out;
    }

    /**
     * 置き換える組（データベースとファイルの中の URL と公開フォルダの場所）。
     * JSON の中では / が \/ になっているので、その形も入れる。URL は % で符号化した形（テーマの設定などにある）も入れる。
     * db_only の組はデータベースだけに使う（wp-config.php と .htaccess には使わない）。
     *
     * @return array<int, array{from:string,to:string,db_only:bool}>
     */
    private static function replace_pairs(string $old_url, string $new_url, string $old_root, string $new_root): array
    {
        $pairs = [];
        $add = static function (string $from, string $to, bool $encoded = false) use (&$pairs): void {
            if ($from === $to) {
                return;
            }
            $json_from = str_replace('/', '\\/', $from);
            $json_to = str_replace('/', '\\/', $to);
            $pairs[] = ['from' => $from, 'to' => $to, 'db_only' => false];
            $pairs[] = ['from' => $json_from, 'to' => $json_to, 'db_only' => true];
            if ($encoded) {
                $pairs[] = ['from' => rawurlencode($from), 'to' => rawurlencode($to), 'db_only' => true];
                $pairs[] = ['from' => rawurlencode($json_from), 'to' => rawurlencode($json_to), 'db_only' => true];
            }
        };
        if ($old_url !== $new_url) {
            $u = wp_parse_url($old_url);
            $host = strtolower((string) ($u['host'] ?? '')) . (isset($u['port']) ? ':' . $u['port'] : '');
            $path = rtrim((string) ($u['path'] ?? ''), '/');
            $hosts = [$host, strpos($host, 'www.') === 0 ? substr($host, 4) : 'www.' . $host];
            // 記録された URL を先に。続けて http / https と www のありなしの形
            $olds = [$old_url];
            foreach (['https', 'http'] as $scheme) {
                foreach ($hosts as $h) {
                    $olds[] = "{$scheme}://{$h}{$path}";
                }
            }
            foreach (array_values(array_unique($olds)) as $i => $o) {
                // 新しい URL に含まれる形は置き換えない（同じドメインで www を付け外しするときや、
                // 新しいドメインが古いものを含むときに、置き換えたあとの文字をもう一度置き換えてしまうため）
                if ($i === 0 ? strcasecmp($o, $new_url) !== 0 : stripos($new_url, $o) === false) {
                    $add($o, $new_url, true);
                }
            }
        }
        if ($old_root !== $new_root) {
            $add($old_root, $new_root);
        }
        return $pairs;
    }
}
