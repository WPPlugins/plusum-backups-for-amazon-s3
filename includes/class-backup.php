<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- 例外の文は、画面に出すところで esc_html する（記録と WP-CLI にはそのまま書く）

/**
 * S3 の古い世代の片付け（バックアップの流れそのものは class-job.php）。
 */
final class PZS3B_Backup
{
    private PZS3B_Config $cfg;

    public function __construct(PZS3B_Config $cfg)
    {
        $this->cfg = $cfg;
    }

    /**
     * S3 にあるこのプラグインのバックアップのうち、新しい $keep 世代より古いものを消す。
     * 途中で終わったもの（manifest.json がないもの）も消す。
     * 呼ぶ側でロックを取っておくこと（実行中のバックアップを途中のものと見なさないため）。
     *
     * @return string[] 消した（$dry_run なら消す予定の）id
     */
    public function prune(int $keep, bool $dry_run, PZS3B_Log $log, ?string $current = null, ?PZS3B_S3 $s3 = null): array
    {
        if ($keep < 1) {
            throw new InvalidArgumentException('残す世代は 1 以上にしてください');
        }
        $s3 = $s3 ?? $this->cfg->s3();
        $own = array_values(array_filter(PZS3B_Catalog::s3_sets($this->cfg, $s3), static function ($s) {
            return $s['type'] === 'own';
        }));
        // 新しい順。ID はサイトの時刻なので、サイトの時間帯を変えると前後することがある。S3 に置いた時刻で並べる
        usort($own, static function ($a, $b) {
            return [($b['modified'] ?? 0), $b['id']] <=> [($a['modified'] ?? 0), $a['id']];
        });

        $complete = 0;
        $targets = [];
        foreach ($own as $s) {
            if ($s['id'] === $current) {
                $complete++;
                continue;
            }
            if ($s['complete']) {
                $complete++;
                if ($complete > $keep) {
                    $targets[] = $s;
                }
            } elseif ($current === null || strcmp($s['id'], $current) < 0) {
                $targets[] = $s;
            }
        }

        $done = [];
        foreach ($targets as $s) {
            $what = $s['complete'] ? '古い世代' : '途中で終わったもの';
            $log->info(($dry_run ? '消す予定: ' : '古いものを消しています: ') . $s['id'] . '（' . $what . '、' . PZS3B_Util::size((float) $s['size']) . '）');
            if (!$dry_run) {
                // manifest.json を先に消して、途中で止まっても「使えるもの」に見えないようにする
                $names = array_keys($s['objects']);
                usort($names, static function ($a, $b) {
                    return ($b === 'manifest.json') <=> ($a === 'manifest.json');
                });
                foreach ($names as $name) {
                    $s3->delete_object($s['objects'][$name]['key']);
                }
            }
            $done[] = $s['id'];
        }
        $log->info(sprintf('S3 に残っているこのプラグインのバックアップ: %d 世代（残す数 %d）', min($complete, $keep), $keep));
        return $done;
    }
}
