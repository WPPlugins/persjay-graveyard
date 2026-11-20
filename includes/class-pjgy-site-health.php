<?php
/**
 * Tools > Site Health: status checks and a debug information section built from the last scan.
 *
 * Every check only reads the saved scan, so opening Site Health never starts a scan or
 * calls WordPress.org. Autoloaded options are left to WordPress core, which has its own check.
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

final class PJGY_Site_Health {

	const STALE = 30 * DAY_IN_SECONDS; // A scan older than this is called out as old.

	/**
	 * Hooks into Site Health.
	 */
	public static function init() {
		add_filter( 'site_status_tests', array( __CLASS__, 'tests' ) );
		add_filter( 'debug_information', array( __CLASS__, 'debug' ) );
	}

	/**
	 * Registers the status checks. Nothing is added until a first scan exists.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public static function tests( $tests ) {
		if ( ! is_array( $tests ) || ! current_user_can( 'manage_options' ) || ! PJGY_Scanner::last() ) {
			return $tests;
		}
		$tests['direct']['pjgy_closed_plugins']    = array(
			'label' => __( 'Plugins closed on WordPress.org', 'persjay-graveyard' ),
			'test'  => array( __CLASS__, 'test_closed' ),
		);
		$tests['direct']['pjgy_abandoned_plugins'] = array(
			'label' => __( 'Plugins not updated in years', 'persjay-graveyard' ),
			'test'  => array( __CLASS__, 'test_abandoned' ),
		);
		$tests['direct']['pjgy_leftover_tables']   = array(
			'label' => __( 'Database tables left by removed plugins', 'persjay-graveyard' ),
			'test'  => array( __CLASS__, 'test_tables' ),
		);
		return $tests;
	}

	/**
	 * Plugin names from the last scan with a given status, split by active and inactive.
	 *
	 * @param array  $scan   Scan.
	 * @param string $status closed|abandoned.
	 * @return array { active: string[], inactive: string[] }
	 */
	private static function plugins_with( array $scan, $status ) {
		$out = array(
			'active'   => array(),
			'inactive' => array(),
		);
		foreach ( (array) ( $scan['plugins'] ?? array() ) as $plugin ) {
			if ( isset( $plugin['status'] ) && $status === $plugin['status'] ) {
				$out[ empty( $plugin['active'] ) ? 'inactive' : 'active' ][] = wp_strip_all_tags( (string) ( $plugin['name'] ?? '' ) );
			}
		}
		return $out;
	}

	/**
	 * Shared result shape.
	 *
	 * @param string $test        Test id.
	 * @param string $status      good|recommended|critical.
	 * @param string $label       Heading.
	 * @param string $description HTML paragraphs.
	 * @param string $badge       Badge label.
	 * @param string $tab         Graveyard tab to link to.
	 * @return array
	 */
	private static function result( $test, $status, $label, $description, $badge, $tab ) {
		$scan = PJGY_Scanner::last();
		if ( $scan && ( time() - (int) $scan['time'] ) > self::STALE ) {
			/* translators: %s: time since the scan, e.g. "2 months" */
			$description .= '<p>' . esc_html( sprintf( __( 'This is based on a scan from %s ago. Run a new scan for current results.', 'persjay-graveyard' ), human_time_diff( (int) $scan['time'], time() ) ) ) . '</p>';
		}
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => $badge,
				'color' => 'good' === $status ? 'blue' : ( 'critical' === $status ? 'red' : 'orange' ),
			),
			'description' => $description,
			'actions'     => 'good' === $status ? '' : sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( PJGY_Admin::page_url( $tab ) ),
				/* translators: %s: plugin name */
				esc_html( sprintf( __( 'Review in %s', 'persjay-graveyard' ), PJGY_Admin::brand() ) )
			),
			'test'        => $test,
		);
	}

	/**
	 * A list of names as an HTML paragraph.
	 *
	 * @param string[] $names Names.
	 * @return string
	 */
	private static function names( array $names ) {
		$names = array_slice( $names, 0, 10 );
		return '<p>' . esc_html( implode( ', ', $names ) ) . '</p>';
	}

	/**
	 * Closed plugins: critical when one is active, since closures are often for security reasons.
	 *
	 * @return array
	 */
	public static function test_closed() {
		$scan   = PJGY_Scanner::last();
		$closed = self::plugins_with( (array) $scan, 'closed' );
		$badge  = __( 'Security', 'persjay-graveyard' );

		if ( ! $closed['active'] && ! $closed['inactive'] ) {
			return self::result( 'pjgy_closed_plugins', 'good', __( 'No installed plugin has been closed on WordPress.org', 'persjay-graveyard' ), '<p>' . esc_html__( 'Plugins closed on WordPress.org get no more updates, sometimes because of an unfixed security problem.', 'persjay-graveyard' ) . '</p>', $badge, 'plugins' );
		}
		if ( $closed['active'] ) {
			$label = sprintf(
				/* translators: %d: number of plugins */
				_n( '%d active plugin was closed on WordPress.org', '%d active plugins were closed on WordPress.org', count( $closed['active'] ), 'persjay-graveyard' ),
				count( $closed['active'] )
			);
			$desc  = '<p>' . esc_html__( 'These plugins still run on your site but get no more updates. WordPress.org often closes plugins because of an unfixed security problem. Look for a maintained replacement.', 'persjay-graveyard' ) . '</p>' . self::names( $closed['active'] );
			if ( $closed['inactive'] ) {
				$desc .= '<p>' . esc_html__( 'Also closed, but inactive:', 'persjay-graveyard' ) . '</p>' . self::names( $closed['inactive'] );
			}
			return self::result( 'pjgy_closed_plugins', 'critical', $label, $desc, $badge, 'plugins' );
		}
		$label = sprintf(
			/* translators: %d: number of plugins */
			_n( '%d inactive plugin was closed on WordPress.org', '%d inactive plugins were closed on WordPress.org', count( $closed['inactive'] ), 'persjay-graveyard' ),
			count( $closed['inactive'] )
		);
		$desc = '<p>' . esc_html__( 'Inactive plugins do not run, but their files stay on the server. Delete closed plugins you no longer need.', 'persjay-graveyard' ) . '</p>' . self::names( $closed['inactive'] );
		return self::result( 'pjgy_closed_plugins', 'recommended', $label, $desc, $badge, 'plugins' );
	}

	/**
	 * Plugins with no WordPress.org update in years.
	 *
	 * @return array
	 */
	public static function test_abandoned() {
		$scan  = PJGY_Scanner::last();
		$old   = self::plugins_with( (array) $scan, 'abandoned' );
		$all   = array_merge( $old['active'], $old['inactive'] );
		$badge = __( 'Security', 'persjay-graveyard' );

		if ( ! $all ) {
			return self::result( 'pjgy_abandoned_plugins', 'good', __( 'Your WordPress.org plugins are still maintained', 'persjay-graveyard' ), '<p>' . esc_html__( 'No installed plugin from WordPress.org has gone years without an update.', 'persjay-graveyard' ) . '</p>', $badge, 'plugins' );
		}
		$label = sprintf(
			/* translators: %d: number of plugins */
			_n( '%d plugin has not been updated in years', '%d plugins have not been updated in years', count( $all ), 'persjay-graveyard' ),
			count( $all )
		);
		$desc = '<p>' . esc_html__( 'Plugins without updates for years may not work with newer versions of WordPress or PHP, and security problems may go unfixed.', 'persjay-graveyard' ) . '</p>' . self::names( $all );
		return self::result( 'pjgy_abandoned_plugins', 'recommended', $label, $desc, $badge, 'plugins' );
	}

	/**
	 * Leftover tables. Only tables with real signs of being left over count; uncertain ones do not.
	 *
	 * @return array
	 */
	public static function test_tables() {
		$scan  = PJGY_Scanner::last();
		$count = 0;
		$bytes = 0;
		foreach ( (array) ( $scan['orphans'] ?? array() ) as $orphan ) {
			if ( 'high' === ( $orphan['confidence'] ?? 'medium' ) ) {
				++$count;
				$bytes += (int) ( $orphan['bytes'] ?? 0 );
			}
		}
		$badge = __( 'Performance', 'persjay-graveyard' );

		if ( ! $count ) {
			return self::result( 'pjgy_leftover_tables', 'good', __( 'No database tables are clearly left over from removed plugins', 'persjay-graveyard' ), '<p>' . esc_html__( 'Tables that removed plugins leave behind take up space in every backup.', 'persjay-graveyard' ) . '</p>', $badge, 'tables' );
		}
		$label = sprintf(
			/* translators: 1: number of tables, 2: size */
			_n( '%1$d database table (%2$s) is very likely left over from a removed plugin', '%1$d database tables (%2$s) are very likely left over from removed plugins', $count, 'persjay-graveyard' ),
			$count,
			size_format( $bytes )
		);
		$desc = '<p>' . esc_html__( 'Leftover tables are not used, but they make the database and every backup larger. Check each one before deleting; a snapshot is saved first so you can restore it.', 'persjay-graveyard' ) . '</p>';
		return self::result( 'pjgy_leftover_tables', 'recommended', $label, $desc, $badge, 'tables' );
	}

	/**
	 * Section in Site Health > Info, also included when copying the site info to the clipboard.
	 *
	 * @param array $info Debug information sections.
	 * @return array
	 */
	public static function debug( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}
		$scan   = PJGY_Scanner::last();
		$fields = array(
			'version' => array(
				'label' => __( 'Version', 'persjay-graveyard' ),
				'value' => PJGY_VERSION,
			),
		);

		if ( ! $scan ) {
			$fields['last_scan'] = array(
				'label' => __( 'Last scan', 'persjay-graveyard' ),
				'value' => __( 'Not scanned yet', 'persjay-graveyard' ),
				'debug' => 'none',
			);
		} else {
			$counts = array(
				'closed_active'   => 0,
				'closed_inactive' => 0,
				'abandoned'       => 0,
				'inactive'        => 0,
			);
			foreach ( (array) $scan['plugins'] as $plugin ) {
				$active = ! empty( $plugin['active'] );
				if ( 'closed' === $plugin['status'] ) {
					++$counts[ $active ? 'closed_active' : 'closed_inactive' ];
				} elseif ( 'abandoned' === $plugin['status'] ) {
					++$counts['abandoned'];
				}
				if ( ! $active && 'ignored' !== $plugin['status'] ) {
					++$counts['inactive'];
				}
			}
			$tables = 0;
			$tbytes = 0;
			foreach ( (array) $scan['orphans'] as $orphan ) {
				++$tables;
				$tbytes += (int) $orphan['bytes'];
			}
			$themes = 0;
			foreach ( (array) $scan['themes'] as $theme ) {
				if ( empty( $theme['active'] ) ) {
					++$themes;
				}
			}

			$fields['last_scan']       = array(
				'label' => __( 'Last scan', 'persjay-graveyard' ),
				'value' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $scan['time'] ) . ( ! empty( $scan['pending'] ) ? ' (' . __( 'partial', 'persjay-graveyard' ) . ')' : '' ),
				'debug' => gmdate( 'c', (int) $scan['time'] ) . ( ! empty( $scan['pending'] ) ? ' partial' : '' ),
			);
			$fields['score']           = array(
				'label' => __( 'Graveyard Score', 'persjay-graveyard' ),
				'value' => sprintf( '%d / 100 (%s)', (int) $scan['score']['score'], $scan['score']['label'] ),
				'debug' => (int) $scan['score']['score'],
			);
			$fields['closed_active']   = array(
				'label' => __( 'Active plugins closed on WordPress.org', 'persjay-graveyard' ),
				'value' => $counts['closed_active'],
			);
			$fields['closed_inactive'] = array(
				'label' => __( 'Inactive plugins closed on WordPress.org', 'persjay-graveyard' ),
				'value' => $counts['closed_inactive'],
			);
			$fields['abandoned']       = array(
				'label' => __( 'Plugins not updated in years', 'persjay-graveyard' ),
				'value' => $counts['abandoned'],
			);
			$fields['inactive']        = array(
				'label' => __( 'Inactive plugins', 'persjay-graveyard' ),
				'value' => $counts['inactive'],
			);
			$fields['tables']          = array(
				'label' => __( 'Possible leftover tables', 'persjay-graveyard' ),
				'value' => sprintf( '%d (%s)', $tables, size_format( $tbytes ) ),
				'debug' => $tables . ' (' . $tbytes . ' bytes)',
			);
			$fields['themes']          = array(
				'label' => __( 'Inactive themes', 'persjay-graveyard' ),
				'value' => $themes,
			);
		}

		$fields['retention'] = array(
			'label' => __( 'Snapshot retention', 'persjay-graveyard' ),
			/* translators: %d: number of days */
			'value' => sprintf( _n( '%d day', '%d days', PJGY_Snapshots::retention_days(), 'persjay-graveyard' ), PJGY_Snapshots::retention_days() ),
			'debug' => PJGY_Snapshots::retention_days(),
		);
		$pinned = count( PJGY_Snapshots::pinned() );
		if ( $pinned ) {
			$fields['pinned'] = array(
				'label' => __( 'Pinned snapshots', 'persjay-graveyard' ),
				'value' => $pinned,
			);
		}

		$info['persjay-graveyard'] = array(
			'label'  => PJGY_Admin::brand(),
			'fields' => $fields,
		);
		return $info;
	}
}
