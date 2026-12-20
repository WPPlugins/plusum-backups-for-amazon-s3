<?php
/**
 * Plugin Name: Plusum Backups for Amazon S3
 * Description: Automatic WordPress backups to Amazon S3. Restore your site from the admin screen, or move it to another server or domain. Useful for recovering from failures and for setting up test sites.
 * Version: 2.3.1
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * Author: Plusum
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: plusum-backups-for-amazon-s3
 * Domain Path: /languages
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/includes/bootstrap.php';

// 画面の言葉。元は英語で、languages/ の訳（日本語など）をサイトかユーザーの言語に合わせて読む
add_action('init', static function (): void {
    load_plugin_textdomain('plusum-backups-for-amazon-s3', false, dirname(plugin_basename(__FILE__)) . '/languages'); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- プラグインに入れた日本語の訳を読むため
    PZS3B_Schedule::maybe_upgrade(); // 版が変わったら、保存してある予定を WordPress の予約に戻す
});

// 自動のバックアップ（WordPress の予約）
add_action(PZS3B_Schedule::HOOK, [PZS3B_Schedule::class, 'on_wp_cron']);
// 小分けに進めるバックアップ・復元の続き（自分への呼び出しと、それが届かないときの WordPress の予約）
add_action('wp_ajax_nopriv_' . PZS3B_Job::AJAX, [PZS3B_Job::class, 'ajax']);
add_action('wp_ajax_' . PZS3B_Job::AJAX, [PZS3B_Job::class, 'ajax']);
add_action(PZS3B_Job::HOOK, [PZS3B_Job::class, 'on_cron'], 10, 2);
// 自分への呼び出しが届くかの確かめ（動作の確認）
add_action('wp_ajax_nopriv_' . PZS3B_Check::PING, [PZS3B_Check::class, 'ping']);
add_action('wp_ajax_' . PZS3B_Check::PING, [PZS3B_Check::class, 'ping']);
// サーバーの cron から wp-cron.php が動いたことを控える（予定の画面に「最後に動いた時刻」を出す）
if (defined('DOING_CRON') && DOING_CRON && PHP_SAPI === 'cli') {
    add_action('init', [PZS3B_Schedule::class, 'note_cli_cron']);
}
// 停止したら WordPress の予約を外す（予定は設定ファイルに残り、有効にすると戻る）
register_deactivation_hook(__FILE__, [PZS3B_Schedule::class, 'on_deactivate']);
register_activation_hook(__FILE__, [PZS3B_Schedule::class, 'on_activate']);

if (is_admin()) {
    require_once __DIR__ . '/includes/class-admin.php';
    PZS3B_Admin::init();
}
