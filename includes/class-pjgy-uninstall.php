<?php
/**
 * Removes this plugin's settings and saved results when it is deleted.
 *
 * Runs from Freemius's after_uninstall action in the full edition and from uninstall.php in the
 * WordPress.org edition, where the plugin is not loaded, so this class depends on nothing else.
 *
 * Snapshot storage is kept on purpose: snapshots are recovery copies of deleted data, and the
 * storage settings (including the private folder key) are what find them again after reinstalling.
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

final class PJGY_Uninstall {

	/** Per-site options. */
	const OPTIONS = array(
		'pjgy_last_scan', 'pjgy_notice', 'pjgy_migrated', 'pjgy_schedule', 'pjgy_activity', 'pjgy_known_closed',
		'pjgy_alerts', 'pjgy_queue_rules', 'pjgy_seen', 'pjgy_queue', 'pjgy_rejected', 'pjgy_brand', 'pjgy_ignored',
		'pjgy_history', 'pjgy_history_monthly', 'pjgy_results', 'pjgy_ownership', 'pjgy_known_plugins',
		'pjgy_verified', 'pjgy_log_days', 'pjgy_pinned', 'pjgy_snapshot_kept', 'pjgy_restore_lock',
	);

	/** Scheduled events. */
	const HOOKS = array( 'pjgy_scheduled_scan', 'pjgy_alert_check', 'pjgy_purge_snapshots', 'pjgy_resume_lookups' );

	/**
	 * Cleans every site of the network, or the one site.
	 */
	public static function run() {
		if ( is_multisite() ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $blog_id ) {
				switch_to_blog( (int) $blog_id );
				self::site();
				restore_current_blog();
			}
			self::network();
		} else {
			self::site();
		}
	}

	/**
	 * Cleans the current site.
	 */
	private static function site() {
		global $wpdb;

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		foreach ( self::HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}

		$patterns = array( '_transient_pjgy_', '_transient_timeout_pjgy_', '_site_transient_pjgy_', '_site_transient_timeout_pjgy_' );
		foreach ( $patterns as $pattern ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup on uninstall.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $pattern ) . '%' ) );
		}
	}

	/**
	 * Cleans network-wide settings and cached values.
	 */
	private static function network() {
		global $wpdb;

		delete_site_option( 'pjgy_site_plan' );
		foreach ( array( '_site_transient_pjgy_', '_site_transient_timeout_pjgy_' ) as $pattern ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup on uninstall.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $pattern ) . '%' ) );
		}
	}
}
