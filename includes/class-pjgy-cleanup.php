<?php
/**
 * Deletes orphaned database tables, with checks that make a wrong table very hard to hit.
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

final class PJGY_Cleanup {

	/**
	 * Capability needed to delete tables. Tables are shared by the whole network on multisite.
	 *
	 * @return string
	 */
	public static function capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * Deletes the requested tables if, and only if, each one is currently reported as orphaned.
	 *
	 * Every table must be saved by a snapshot provider first, and nothing
	 * is deleted if saving fails.
	 *
	 * @param string[] $requested Table names chosen by the user.
	 * @return array|WP_Error { deleted:string[], skipped:string[], snapshot:string, bytes:int }
	 */
	public static function delete_tables( array $requested ) {
		global $wpdb;

		if ( ! current_user_can( self::capability() ) ) {
			return new WP_Error( 'pjgy_forbidden', __( 'You are not allowed to delete database tables.', 'persjay-graveyard' ) );
		}

		$requested = array_values( array_unique( array_map( 'strval', $requested ) ) );
		if ( ! $requested ) {
			return new WP_Error( 'pjgy_none', __( 'No tables were selected.', 'persjay-graveyard' ) );
		}

		// Never trust the posted names: only tables that are orphaned right now are allowed.
		PJGY_Scanner::flush_table_cache();
		$allowed = wp_list_pluck( PJGY_Scanner::find_orphan_tables(), 'name' );

		$to_delete = array_values( array_intersect( $requested, $allowed ) );
		$skipped   = array_values( array_diff( $requested, $to_delete ) );

		if ( ! $to_delete ) {
			return new WP_Error( 'pjgy_not_orphaned', __( 'None of the selected tables are reported as orphaned any more, so nothing was deleted. Scan again.', 'persjay-graveyard' ) );
		}

		$snapshot_id = '';

		/**
		 * Provides burial snapshots. Return an object with a create( array $tables, string $label ) method
		 * that returns a snapshot id string or a WP_Error.
		 *
		 * @param object|null $provider Snapshot provider.
		 */
		$provider = apply_filters( 'pjgy_snapshot_provider', null );
		if ( ! is_object( $provider ) || ! method_exists( $provider, 'create' ) ) {
			return new WP_Error( 'pjgy_snapshot_missing', __( 'Snapshots are unavailable, so nothing was deleted.', 'persjay-graveyard' ) );
		}
		// Checksums taken now are compared again right before each table is dropped, so a table
		// that changes after it was saved is kept instead of being deleted with newer data.
		$checksums = PJGY_Snapshots::checksums( $to_delete );
		if ( null === $checksums ) {
			return new WP_Error( 'pjgy_snapshot_failed', __( 'The selected tables could not be checked, so nothing was deleted.', 'persjay-graveyard' ) );
		}
		$snapshot = $provider->create( $to_delete, 'orphaned-tables' );
		if ( is_wp_error( $snapshot ) ) {
			return new WP_Error(
				'pjgy_snapshot_failed',
				sprintf(
					/* translators: %s: error message */
					__( 'The snapshot could not be saved, so nothing was deleted. %s', 'persjay-graveyard' ),
					$snapshot->get_error_message()
				)
			);
		}
		if ( ! is_string( $snapshot ) || '' === trim( $snapshot ) ) {
			return new WP_Error( 'pjgy_snapshot_failed', __( 'No valid snapshot was saved, so nothing was deleted.', 'persjay-graveyard' ) );
		}
		$snapshot_id = $snapshot;

		$sizes = array();
		foreach ( PJGY_Scanner::all_tables() as $info ) {
			$sizes[ $info['name'] ] = (int) $info['bytes'];
		}

		$deleted = array();
		$bytes   = 0;
		foreach ( $to_delete as $table ) {
			$now = PJGY_Snapshots::checksums( array( $table ) );
			if ( null === $now || $now[ $table ] !== $checksums[ $table ] ) {
				$skipped[] = $table;
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ok = $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			if ( false === $ok ) {
				$skipped[] = $table;
			} else {
				$deleted[] = $table;
				$bytes    += isset( $sizes[ $table ] ) ? $sizes[ $table ] : 0;
			}
		}

		PJGY_Scanner::flush_table_cache();

		/**
		 * Fires when something was removed or restored, for the activity log.
		 *
		 * @param string $action  Short code, e.g. tables_deleted.
		 * @param string $detail  Human readable detail.
		 * @param array  $context Extra data.
		 */
		do_action(
			'pjgy_event',
			'tables_deleted',
			implode( ', ', $deleted ),
			array(
				'snapshot' => $snapshot_id,
				'items'    => count( $deleted ),
				'bytes'    => $bytes,
			)
		);

		// Hand-set ownership of deleted tables is no longer needed.
		$ownership = PJGY_Scanner::ownership();
		foreach ( $deleted as $table ) {
			if ( isset( $ownership[ $table ] ) ) {
				PJGY_Scanner::set_ownership( $table, '' );
			}
		}

		return array(
			'deleted'  => $deleted,
			'skipped'  => $skipped,
			'snapshot' => $snapshot_id,
			'bytes'    => $bytes,
		);
	}
}
