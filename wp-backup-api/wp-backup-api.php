<?php
/**
 * Plugin Name:       WP Backup API
 * Description:       Sichere REST-API für remote gesteuerte Backups (z. B. n8n): Bearer-Schlüssel-Authentifizierung, Backups aus Datenbank und wp-content und SHA-256-Prüfsummen.
 * Version:           1.5.3
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Christian Hilgenberg
 * License:           MIT
 * Text Domain:       wp-backup-api
 *
 * @package WpBackupApi
 */

defined( 'ABSPATH' ) || exit;

define( 'WP_BACKUP_API_VERSION', '1.5.3' );
define( 'WP_BACKUP_API_PLUGIN_FILE', __FILE__ );
define( 'WP_BACKUP_API_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once WP_BACKUP_API_PLUGIN_DIR . 'includes/class-wp-backup-api-archiver.php';
require_once WP_BACKUP_API_PLUGIN_DIR . 'includes/class-wp-backup-api-package-writer.php';
require_once WP_BACKUP_API_PLUGIN_DIR . 'includes/class-wp-backup-api-package-backup.php';
require_once WP_BACKUP_API_PLUGIN_DIR . 'includes/class-wp-backup-api.php';
require_once WP_BACKUP_API_PLUGIN_DIR . 'includes/class-wp-backup-api-updater.php';

register_activation_hook(
	__FILE__,
	function () {
		try {
			( new WP_Backup_Api_Archiver() )->storage_dir();
		} catch ( Throwable $e ) {
			set_transient( 'wp_backup_api_activation_notice', $e->getMessage(), 60 );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		WP_Backup_Api::instance();
		( new WP_Backup_API_Updater() )->init();
	}
);
