<?php
/**
 * Plugin Name:       Persjay Graveyard – Find Closed & Abandoned Plugins
 * Plugin URI:        https://persjay.com/plugins/persjay-graveyard/
 * Description:       Find dead, abandoned and leftover plugin clutter, see what it costs, and clean it up safely.
 * Version:           0.4.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Jaypee Peros
 * Author URI:        https://persjay.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       persjay-graveyard
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'PJGY_FILE' ) ) {
	register_activation_hook( __FILE__, static function () {
		wp_die( esc_html__( 'Deactivate the other edition of Persjay Graveyard before activating this one.', 'persjay-graveyard' ) );
	} );
	return;
}

define( 'PJGY_VERSION', '0.4.2' );
define( 'PJGY_FILE', __FILE__ );
define( 'PJGY_DIR', plugin_dir_path( __FILE__ ) );
define( 'PJGY_URL', plugin_dir_url( __FILE__ ) );

require_once PJGY_DIR . 'includes/class-pjgy-scanner.php';
require_once PJGY_DIR . 'includes/class-pjgy-plans.php';
require_once PJGY_DIR . 'includes/class-pjgy-score.php';
require_once PJGY_DIR . 'includes/class-pjgy-explain.php';
require_once PJGY_DIR . 'includes/class-pjgy-history.php';
require_once PJGY_DIR . 'includes/class-pjgy-cleanup.php';
require_once PJGY_DIR . 'includes/class-pjgy-snapshots.php';
require_once PJGY_DIR . 'includes/class-pjgy-widget.php';
require_once PJGY_DIR . 'includes/class-pjgy-admin.php';
require_once PJGY_DIR . 'includes/class-pjgy-site-health.php';

/**
 * Moves settings saved by versions before 0.3.0, which used the short "pg_" prefix,
 * to the "pjgy_" prefix. Runs once per site, in both editions: free installs of those
 * versions kept snapshots in the old table too.
 */
add_action(
	'plugins_loaded',
	static function () {
		if ( get_option( 'pjgy_migrated' ) ) {
			return;
		}
		global $wpdb;

		$names = array( 'last_scan', 'ignored', 'notice', 'schedule', 'activity', 'known_closed', 'alerts', 'queue_rules', 'seen', 'queue', 'rejected', 'brand', 'snapshot_days', 'snapshot_private_root', 'snapshot_storage', 'dir_key' );
		foreach ( $names as $name ) {
			$value = get_option( 'pg_' . $name, null );
			if ( null !== $value && null === get_option( 'pjgy_' . $name, null ) ) {
				update_option( 'pjgy_' . $name, $value, false );
			}
			delete_option( 'pg_' . $name );
		}
		foreach ( array( 'site_plan', 'snapshot_days' ) as $name ) {
			$value = get_site_option( 'pg_' . $name, null );
			if ( null !== $value && null === get_site_option( 'pjgy_' . $name, null ) ) {
				update_site_option( 'pjgy_' . $name, $value );
			}
			delete_site_option( 'pg_' . $name );
		}
		foreach ( array( 'pg_scheduled_scan', 'pg_alert_check', 'pg_purge_snapshots', 'pg_resume_lookups' ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}

		// Snapshots kept in the database move with their table.
		$old = $wpdb->prefix . 'pg_snapshot_data';
		$new = $wpdb->prefix . 'pjgy_snapshot_data';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$has_old = $old === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$has_new = $new === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $new ) ) );
		if ( $has_old && ! $has_new ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old, $new ) );
		}

		update_option( 'pjgy_migrated', PJGY_VERSION, false );
	},
	0
);

register_deactivation_hook(
	PJGY_FILE,
	static function () {
		foreach ( array( 'pjgy_scheduled_scan', 'pjgy_alert_check', 'pjgy_purge_snapshots' ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		PJGY_Scanner::init();
		PJGY_Admin::init();
		PJGY_Widget::init();
		PJGY_Snapshots::init();
		PJGY_History::init();
		PJGY_Site_Health::init();
	}
);
