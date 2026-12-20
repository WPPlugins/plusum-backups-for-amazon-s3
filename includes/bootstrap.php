<?php
/**
 * 読み込みの入口（pz-s3-backup.php から）。
 */
defined('ABSPATH') || exit;

if (defined('PZS3B_LOADED')) {
    return;
}
define('PZS3B_LOADED', true);
define('PZS3B_VERSION', '2.3.1');
// この版を確かめた WordPress と PHP（「大きい版.小さい版」）。版を出すときに、実際に確かめた環境に合わせて書き換える。
// これより新しい環境では、管理画面に注意を出す（止めはしない）。
define('PZS3B_TESTED_WP', '7.2');
define('PZS3B_TESTED_PHP', '8.3');
define('PZS3B_SLUG', 'plusum-backups-for-amazon-s3');
define('PZS3B_DIR', dirname(__DIR__));

require_once __DIR__ . '/class-util.php';
require_once __DIR__ . '/class-log.php';
require_once __DIR__ . '/class-config.php';
require_once __DIR__ . '/class-s3.php';
require_once __DIR__ . '/class-gz.php';
require_once __DIR__ . '/class-tar.php';
require_once __DIR__ . '/class-sql.php';
require_once __DIR__ . '/class-replace.php';
require_once __DIR__ . '/class-catalog.php';
require_once __DIR__ . '/class-backup.php';
require_once __DIR__ . '/class-restore.php';
require_once __DIR__ . '/class-job.php';
require_once __DIR__ . '/class-restore-job.php';
require_once __DIR__ . '/class-settings.php';
require_once __DIR__ . '/class-schedule.php';
require_once __DIR__ . '/class-check.php';

if (defined('WP_CLI') && WP_CLI) {
    require_once __DIR__ . '/class-cli.php';
    WP_CLI::add_command('s3backup', 'PZS3B_CLI');
}
