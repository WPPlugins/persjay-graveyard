<?php
/**
 * The Persjay Graveyard Score: a 0-100 tidiness number with a short label.
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

final class PJGY_Score {

	/**
	 * Calculates the score and the list of problems behind it.
	 *
	 * @param array $scan Scan result from PJGY_Scanner::run().
	 * @return array { score:int, label:string, issues:array[] } Issues are sorted worst first.
	 */
	public static function calculate( array $scan ) {
		$plugins = isset( $scan['plugins'] ) ? $scan['plugins'] : array();
		$themes  = isset( $scan['themes'] ) ? $scan['themes'] : array();
		$orphans = isset( $scan['orphans'] ) ? $scan['orphans'] : array();

		$buckets = array(
			'closed_active'     => 0,
			'closed_inactive'   => 0,
			'abandoned_active'  => 0,
			'abandoned_inactive' => 0,
			'inactive'          => 0,
		);

		foreach ( $plugins as $plugin ) {
			$active = ! empty( $plugin['active'] );

			if ( 'closed' === $plugin['status'] ) {
				++$buckets[ $active ? 'closed_active' : 'closed_inactive' ];
			} elseif ( 'abandoned' === $plugin['status'] ) {
				++$buckets[ $active ? 'abandoned_active' : 'abandoned_inactive' ];
			}

			if ( ! $active && 'ignored' !== $plugin['status'] ) {
				++$buckets['inactive'];
			}
		}

		$inactive_themes = 0;
		foreach ( $themes as $theme ) {
			if ( empty( $theme['active'] ) ) {
				++$inactive_themes;
			}
		}
		// Keeping one default theme as a fallback is good practice, so the first one is free.
		$inactive_themes = max( 0, $inactive_themes - 1 );

		$penalty = 0;
		$penalty += min( 45, $buckets['closed_active'] * 15 );
		$penalty += min( 24, $buckets['closed_inactive'] * 8 );
		$penalty += min( 20, $buckets['abandoned_active'] * 5 );
		$penalty += min( 12, $buckets['abandoned_inactive'] * 3 );
		$penalty += min( 20, $buckets['inactive'] * 2 );
		$penalty += min( 20, count( $orphans ) * 2 );
		$penalty += min( 5, $inactive_themes );

		$score = max( 0, min( 100, 100 - $penalty ) );

		$issues = array();
		self::issue( $issues, $buckets['closed_active'], 15, 'critical',
			/* translators: %d: Number of closed active plugins. */
			_n( '%d active plugin was closed on WordPress.org and gets no more updates.', '%d active plugins were closed on WordPress.org and get no more updates.', $buckets['closed_active'], 'persjay-graveyard' )
		);
		self::issue( $issues, $buckets['closed_inactive'], 8, 'warning',
			/* translators: %d: Number of closed inactive plugins. */
			_n( '%d inactive plugin was closed on WordPress.org.', '%d inactive plugins were closed on WordPress.org.', $buckets['closed_inactive'], 'persjay-graveyard' )
		);
		self::issue( $issues, $buckets['abandoned_active'], 5, 'warning',
			/* translators: %d: Number of abandoned active plugins. */
			_n( '%d active plugin has not been updated in years.', '%d active plugins have not been updated in years.', $buckets['abandoned_active'], 'persjay-graveyard' )
		);
		self::issue( $issues, $buckets['inactive'], 2, 'notice',
			/* translators: %d: Number of inactive plugins. */
			_n( '%d plugin is installed but inactive.', '%d plugins are installed but inactive.', $buckets['inactive'], 'persjay-graveyard' )
		);
		self::issue( $issues, count( $orphans ), 2, 'notice',
			/* translators: %d: Number of orphaned database tables. */
			_n( '%d database table is left over from a removed plugin.', '%d database tables are left over from removed plugins.', count( $orphans ), 'persjay-graveyard' )
		);
		self::issue( $issues, $inactive_themes, 1, 'notice',
			/* translators: %d: Number of extra inactive themes. */
			_n( '%d extra inactive theme is installed.', '%d extra inactive themes are installed.', $inactive_themes, 'persjay-graveyard' )
		);

		usort(
			$issues,
			static function ( $a, $b ) {
				return $b['weight'] <=> $a['weight'];
			}
		);

		return array(
			'score'  => $score,
			'label'  => self::label( $score ),
			'issues' => $issues,
		);
	}

	/**
	 * Adds an issue when its count is above zero.
	 *
	 * @param array  $issues   Issue list (by reference).
	 * @param int    $count    How many items.
	 * @param int    $per_item Points lost per item, used for sorting.
	 * @param string $level    critical|warning|notice.
	 * @param string $text     Sentence with a %d placeholder.
	 */
	private static function issue( array &$issues, $count, $per_item, $level, $text ) {
		if ( $count > 0 ) {
			$issues[] = array(
				'level'  => $level,
				'text'   => sprintf( $text, $count ),
				'weight' => $count * $per_item,
			);
		}
	}

	/**
	 * Short label for a score.
	 *
	 * @param int $score Score 0-100.
	 * @return string
	 */
	public static function label( $score ) {
		if ( $score >= 90 ) {
			return __( 'Spotless', 'persjay-graveyard' );
		}
		if ( $score >= 70 ) {
			return __( 'A little dusty', 'persjay-graveyard' );
		}
		if ( $score >= 40 ) {
			return __( 'Haunted', 'persjay-graveyard' );
		}
		return __( 'Full cemetery', 'persjay-graveyard' );
	}
}
