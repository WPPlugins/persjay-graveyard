<?php
/**
 * The Persjay Graveyard Score: a 0-100 tidiness number with a short label.
 *
 * The score is split into two parts so it is clear what it measures:
 * - Maintenance: plugins that were closed on WordPress.org or have not been updated in years.
 * - Clutter: inactive plugins, extra inactive themes and leftover database tables.
 * Every deduction is listed with its rule, so the number can always be explained.
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

final class PJGY_Score {

	/**
	 * The rules: points lost per item, and the most a rule can take away.
	 *
	 * @return array[] key => { group, per, cap, level }
	 */
	public static function rules() {
		return array(
			'closed_active'      => array( 'group' => 'maintenance', 'per' => 15, 'cap' => 45, 'level' => 'critical' ),
			'closed_inactive'    => array( 'group' => 'maintenance', 'per' => 8, 'cap' => 24, 'level' => 'warning' ),
			'abandoned_active'   => array( 'group' => 'maintenance', 'per' => 5, 'cap' => 20, 'level' => 'warning' ),
			'abandoned_inactive' => array( 'group' => 'maintenance', 'per' => 3, 'cap' => 12, 'level' => 'notice' ),
			'theme_outdated'     => array( 'group' => 'maintenance', 'per' => 5, 'cap' => 5, 'level' => 'warning' ),
			'inactive'           => array( 'group' => 'clutter', 'per' => 2, 'cap' => 20, 'level' => 'notice' ),
			'tables_likely'      => array( 'group' => 'clutter', 'per' => 2, 'cap' => 20, 'level' => 'notice' ),
			'tables_possible'    => array( 'group' => 'clutter', 'per' => 1, 'cap' => 10, 'level' => 'notice' ),
			'themes'             => array( 'group' => 'clutter', 'per' => 1, 'cap' => 5, 'level' => 'notice' ),
		);
	}

	/**
	 * Calculates the score and the list of problems behind it.
	 *
	 * @param array $scan Scan result from PJGY_Scanner::run().
	 * @return array {
	 *     score:int, label:string, issues:array[], groups:array, uncounted:int, partial:bool
	 * } Issues are sorted worst first. Each issue lists its count, rule and the points it took.
	 */
	public static function calculate( array $scan ) {
		$plugins = isset( $scan['plugins'] ) ? $scan['plugins'] : array();
		$themes  = isset( $scan['themes'] ) ? $scan['themes'] : array();
		$orphans = isset( $scan['orphans'] ) ? $scan['orphans'] : array();

		$counts = array_fill_keys( array_keys( self::rules() ), 0 );

		foreach ( $plugins as $plugin ) {
			$active = ! empty( $plugin['active'] );

			if ( 'closed' === $plugin['status'] ) {
				++$counts[ $active ? 'closed_active' : 'closed_inactive' ];
			} elseif ( 'abandoned' === $plugin['status'] ) {
				++$counts[ $active ? 'abandoned_active' : 'abandoned_inactive' ];
			}

			if ( ! $active && 'ignored' !== $plugin['status'] ) {
				++$counts['inactive'];
			}
		}

		// Only tables with real signs of being left over cost points. Uncertain ones are listed, not counted.
		$uncounted = 0;
		foreach ( $orphans as $orphan ) {
			$confidence = isset( $orphan['confidence'] ) ? $orphan['confidence'] : 'medium';
			if ( 'high' === $confidence ) {
				++$counts['tables_likely'];
			} elseif ( 'medium' === $confidence ) {
				++$counts['tables_possible'];
			} else {
				++$uncounted;
			}
		}

		$inactive_themes = 0;
		foreach ( $themes as $theme ) {
			if ( empty( $theme['active'] ) ) {
				++$inactive_themes;
			} elseif ( isset( $theme['status'] ) && 'abandoned' === $theme['status'] ) {
				// The theme in use (or its parent) runs on every page, so outdated code matters.
				$counts['theme_outdated'] = 1;
			}
		}
		// Keeping one default theme as a fallback is good practice, so the first one is free.
		$counts['themes'] = max( 0, $inactive_themes - 1 );

		$texts  = self::texts( $counts );
		$groups = array(
			'maintenance' => 0,
			'clutter'     => 0,
		);
		$issues = array();

		foreach ( self::rules() as $key => $rule ) {
			$count = $counts[ $key ];
			if ( $count < 1 ) {
				continue;
			}
			$points                    = min( $rule['cap'], $count * $rule['per'] );
			$groups[ $rule['group'] ] += $points;

			$issues[] = array(
				'key'    => $key,
				'level'  => $rule['level'],
				'group'  => $rule['group'],
				'text'   => $texts[ $key ],
				'count'  => $count,
				'per'    => $rule['per'],
				'cap'    => $rule['cap'],
				'points' => $points,
				'capped' => $count * $rule['per'] > $rule['cap'],
				'weight' => $count * $rule['per'],
			);
		}

		$score = max( 0, min( 100, 100 - $groups['maintenance'] - $groups['clutter'] ) );

		usort(
			$issues,
			static function ( $a, $b ) {
				return $b['weight'] <=> $a['weight'];
			}
		);

		return array(
			'score'     => $score,
			'label'     => self::label( $score ),
			'issues'    => $issues,
			'groups'    => $groups,
			'uncounted' => $uncounted,
			'partial'   => ! empty( $scan['pending'] ),
		);
	}

	/**
	 * Sentence for each rule.
	 *
	 * @param int[] $c Counts by rule.
	 * @return string[]
	 */
	private static function texts( array $c ) {
		return array(
			/* translators: %d: Number of closed active plugins. */
			'closed_active'      => sprintf( _n( '%d active plugin was closed on WordPress.org and gets no more updates.', '%d active plugins were closed on WordPress.org and get no more updates.', $c['closed_active'], 'persjay-graveyard' ), $c['closed_active'] ),
			/* translators: %d: Number of closed inactive plugins. */
			'closed_inactive'    => sprintf( _n( '%d inactive plugin was closed on WordPress.org.', '%d inactive plugins were closed on WordPress.org.', $c['closed_inactive'], 'persjay-graveyard' ), $c['closed_inactive'] ),
			/* translators: %d: Number of abandoned active plugins. */
			'abandoned_active'   => sprintf( _n( '%d active plugin has not been updated in years.', '%d active plugins have not been updated in years.', $c['abandoned_active'], 'persjay-graveyard' ), $c['abandoned_active'] ),
			/* translators: %d: Number of abandoned inactive plugins. */
			'abandoned_inactive' => sprintf( _n( '%d inactive plugin has not been updated in years.', '%d inactive plugins have not been updated in years.', $c['abandoned_inactive'], 'persjay-graveyard' ), $c['abandoned_inactive'] ),
			'theme_outdated'     => __( 'The theme in use has not been updated on WordPress.org in years.', 'persjay-graveyard' ),
			/* translators: %d: Number of inactive plugins. */
			'inactive'           => sprintf( _n( '%d plugin is installed but inactive.', '%d plugins are installed but inactive.', $c['inactive'], 'persjay-graveyard' ), $c['inactive'] ),
			/* translators: %d: Number of tables. */
			'tables_likely'      => sprintf( _n( '%d database table is very likely left over from a removed plugin.', '%d database tables are very likely left over from removed plugins.', $c['tables_likely'], 'persjay-graveyard' ), $c['tables_likely'] ),
			/* translators: %d: Number of tables. */
			'tables_possible'    => sprintf( _n( '%d database table may be left over. Check it before deleting.', '%d database tables may be left over. Check them before deleting.', $c['tables_possible'], 'persjay-graveyard' ), $c['tables_possible'] ),
			/* translators: %d: Number of extra inactive themes. */
			'themes'             => sprintf( _n( '%d extra inactive theme is installed.', '%d extra inactive themes are installed.', $c['themes'], 'persjay-graveyard' ), $c['themes'] ),
		);
	}

	/**
	 * How one rule works, in words, for the score breakdown.
	 *
	 * @param array $issue Issue from calculate().
	 * @return string
	 */
	public static function rule_text( array $issue ) {
		if ( 'theme_outdated' === $issue['key'] ) {
			return __( '5 points, counted once. It runs on every page.', 'persjay-graveyard' );
		}
		$text = sprintf(
			/* translators: 1: points per item, 2: maximum points */
			_n( '%1$d point each, at most %2$d.', '%1$d points each, at most %2$d.', (int) $issue['per'], 'persjay-graveyard' ),
			$issue['per'],
			$issue['cap']
		);
		if ( 'inactive' === $issue['key'] ) {
			$text .= ' ' . __( 'Closed and abandoned plugins that are inactive count here as well.', 'persjay-graveyard' );
		} elseif ( 'themes' === $issue['key'] ) {
			$text .= ' ' . __( 'One inactive theme is kept free as a fallback.', 'persjay-graveyard' );
		}
		return $text;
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
