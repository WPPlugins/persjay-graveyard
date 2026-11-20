<?php
/**
 * Scan history and cleanup results.
 *
 * Every scan leaves a small summary behind, so the next one can say what changed:
 * "two new leftover tables, one plugin became closed, autoloaded options grew by 300 KB".
 * Cleanups are logged with what they removed, so results can be reported in measured
 * terms (items, storage, autoloaded data) rather than promised speed.
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

final class PJGY_History {

	const OPTION      = 'pjgy_history';
	const RESULTS     = 'pjgy_results';
	const MAX         = 90;  // Scan summaries kept.
	const MONTHLY     = 'pjgy_history_monthly'; // Trend points of scans older than MAX, one per month.
	const MONTHS      = 36;  // Months of trend points kept.
	const MAX_RESULTS = 200; // Cleanup entries kept.
	const MERGE       = 300; // Scans this close together count as one.
	const AUTOLOAD_MIN_CHANGE = 10240; // Smaller autoload changes are noise.

	/**
	 * Hooks the recorder in.
	 */
	public static function init() {
		add_action( 'pjgy_scan_completed', array( __CLASS__, 'record' ), 20, 2 );
		add_action( 'pjgy_event', array( __CLASS__, 'on_event' ), 10, 3 );
	}

	/* ------------------------------------------------------------------ scans */

	/**
	 * Compact summary of a scan: only what is needed to compare scans later.
	 *
	 * @param array $scan Scan.
	 * @return array
	 */
	public static function summary( array $scan ) {
		$plugins = array();
		$reclaim = 0;
		foreach ( (array) $scan['plugins'] as $file => $plugin ) {
			$plugins[ $file ] = array(
				'name'   => $plugin['name'],
				'status' => $plugin['status'],
				'active' => ! empty( $plugin['active'] ),
			);
			if ( empty( $plugin['active'] ) ) {
				$reclaim += (int) $plugin['size'];
			}
		}

		$orphans = array();
		foreach ( (array) $scan['orphans'] as $orphan ) {
			$orphans[ $orphan['name'] ] = array(
				'bytes'      => (int) $orphan['bytes'],
				'confidence' => isset( $orphan['confidence'] ) ? $orphan['confidence'] : 'medium',
			);
			$reclaim += (int) $orphan['bytes'];
		}

		$themes = 0;
		foreach ( (array) $scan['themes'] as $theme ) {
			if ( empty( $theme['active'] ) ) {
				++$themes;
				$reclaim += (int) $theme['size'];
			}
		}

		$score = isset( $scan['score'] ) ? $scan['score'] : array();

		return array(
			'time'        => (int) $scan['time'],
			'score'       => isset( $score['score'] ) ? (int) $score['score'] : 0,
			'maintenance' => isset( $score['groups']['maintenance'] ) ? (int) $score['groups']['maintenance'] : null,
			'clutter'     => isset( $score['groups']['clutter'] ) ? (int) $score['groups']['clutter'] : null,
			'pending'     => isset( $scan['pending'] ) ? (int) $scan['pending'] : 0,
			'autoload'    => isset( $scan['autoload']['bytes'] ) ? (int) $scan['autoload']['bytes'] : null,
			'plugins'     => $plugins,
			'orphans'     => $orphans,
			'themes'      => $themes,
			'reclaim'     => $reclaim,
		);
	}

	/**
	 * Stored summaries, oldest first.
	 *
	 * @return array[]
	 */
	public static function all() {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? array_values( $all ) : array();
	}

	/**
	 * Saves a summary of a finished scan. A scan right after another one, or one that only
	 * finished the background checks of the last scan, replaces it rather than adding a row.
	 *
	 * @param array      $scan     New scan.
	 * @param array|null $previous Scan before it.
	 */
	public static function record( $scan, $previous = null ) {
		if ( ! is_array( $scan ) || empty( $scan['time'] ) ) {
			return;
		}
		unset( $previous );

		$all     = self::all();
		$summary = self::summary( $scan );
		$last    = $all ? $all[ count( $all ) - 1 ] : null;

		$gap = $last ? $summary['time'] - (int) $last['time'] : 0;
		if ( $last && ( $gap < self::MERGE || ( ! empty( $last['pending'] ) && $gap < DAY_IN_SECONDS ) ) ) {
			$all[ count( $all ) - 1 ] = $summary;
		} else {
			$all[] = $summary;
		}

		if ( count( $all ) > self::MAX ) {
			self::roll_up( array_slice( $all, 0, count( $all ) - self::MAX ) );
			$all = array_slice( $all, -self::MAX );
		}

		update_option( self::OPTION, $all, false );
	}

	/**
	 * Keeps the trend numbers of scans that fall out of the detailed history, one per month
	 * (the last scan of that month), so the trend charts can reach back further.
	 *
	 * @param array[] $dropped Summaries leaving the detailed history, oldest first.
	 */
	private static function roll_up( array $dropped ) {
		$months = get_option( self::MONTHLY, array() );
		$months = is_array( $months ) ? $months : array();
		foreach ( $dropped as $entry ) {
			if ( empty( $entry['time'] ) ) {
				continue;
			}
			$months[ gmdate( 'Y-m', (int) $entry['time'] ) ] = array(
				'time'     => (int) $entry['time'],
				'score'    => (int) $entry['score'],
				'autoload' => isset( $entry['autoload'] ) ? $entry['autoload'] : null,
				'reclaim'  => isset( $entry['reclaim'] ) ? (int) $entry['reclaim'] : 0,
			);
		}
		ksort( $months );
		if ( count( $months ) > self::MONTHS ) {
			$months = array_slice( $months, -self::MONTHS, null, true );
		}
		update_option( self::MONTHLY, $months, false );
	}

	/**
	 * Trend points, oldest first: monthly points of older scans, then every stored scan.
	 *
	 * @return array[] Each with time, score, autoload (int|null) and reclaim.
	 */
	public static function timeline() {
		$months = get_option( self::MONTHLY, array() );
		$out    = array();
		foreach ( is_array( $months ) ? $months : array() as $entry ) {
			$out[] = $entry;
		}
		foreach ( self::all() as $entry ) {
			$out[] = array(
				'time'     => (int) $entry['time'],
				'score'    => (int) $entry['score'],
				'autoload' => isset( $entry['autoload'] ) ? $entry['autoload'] : null,
				'reclaim'  => isset( $entry['reclaim'] ) ? (int) $entry['reclaim'] : 0,
			);
		}
		return $out;
	}

	/**
	 * The latest summary and the one before it.
	 *
	 * @return array { 0: array|null newer, 1: array|null older }
	 */
	public static function latest_pair() {
		$all = self::all();
		$n   = count( $all );
		return array(
			$n > 0 ? $all[ $n - 1 ] : null,
			$n > 1 ? $all[ $n - 2 ] : null,
		);
	}

	/**
	 * What changed between two scan summaries.
	 *
	 * @param array $new Newer summary.
	 * @param array $old Older summary.
	 * @return array[] Each: { kind, tone (good|bad|neutral), text }
	 */
	public static function diff( array $new, array $old ) {
		$items = array();
		$add   = static function ( $kind, $tone, $text ) use ( &$items ) {
			$items[] = array(
				'kind' => $kind,
				'tone' => $tone,
				'text' => $text,
			);
		};

		// Plugins that changed status, appeared or were removed.
		$names = static function ( array $list ) {
			return implode( ', ', array_slice( $list, 0, 5 ) ) . ( count( $list ) > 5 ? ', …' : '' );
		};
		$became = array(
			'closed'    => array(),
			'abandoned' => array(),
			'recovered' => array(),
		);
		$added   = array();
		$removed = array();

		foreach ( $new['plugins'] as $file => $plugin ) {
			if ( ! isset( $old['plugins'][ $file ] ) ) {
				$added[] = $plugin['name'];
				if ( in_array( $plugin['status'], array( 'closed', 'abandoned' ), true ) ) {
					$became[ $plugin['status'] ][] = $plugin['name'];
				}
				continue;
			}
			$was = $old['plugins'][ $file ]['status'];
			$now = $plugin['status'];
			if ( $was === $now ) {
				continue;
			}
			if ( in_array( $now, array( 'closed', 'abandoned' ), true ) ) {
				$became[ $now ][] = $plugin['name'];
			} elseif ( 'ok' === $now && in_array( $was, array( 'closed', 'abandoned' ), true ) ) {
				$became['recovered'][] = $plugin['name'];
			}
		}
		foreach ( $old['plugins'] as $file => $plugin ) {
			if ( ! isset( $new['plugins'][ $file ] ) ) {
				$removed[] = $plugin['name'];
			}
		}

		if ( $became['closed'] ) {
			/* translators: 1: number, 2: plugin names */
			$add( 'closed', 'bad', sprintf( _n( '%1$d plugin was closed on WordPress.org: %2$s.', '%1$d plugins were closed on WordPress.org: %2$s.', count( $became['closed'] ), 'persjay-graveyard' ), count( $became['closed'] ), $names( $became['closed'] ) ) );
		}
		if ( $became['abandoned'] ) {
			/* translators: 1: number, 2: plugin names */
			$add( 'abandoned', 'bad', sprintf( _n( '%1$d plugin now counts as abandoned: %2$s.', '%1$d plugins now count as abandoned: %2$s.', count( $became['abandoned'] ), 'persjay-graveyard' ), count( $became['abandoned'] ), $names( $became['abandoned'] ) ) );
		}
		if ( $became['recovered'] ) {
			/* translators: 1: number, 2: plugin names */
			$add( 'recovered', 'good', sprintf( _n( '%1$d plugin is maintained again: %2$s.', '%1$d plugins are maintained again: %2$s.', count( $became['recovered'] ), 'persjay-graveyard' ), count( $became['recovered'] ), $names( $became['recovered'] ) ) );
		}

		// Leftover tables.
		$new_tables  = array_diff_key( $new['orphans'], $old['orphans'] );
		$gone_tables = array_diff_key( $old['orphans'], $new['orphans'] );
		if ( $new_tables ) {
			$bytes = array_sum( wp_list_pluck( $new_tables, 'bytes' ) );
			/* translators: 1: number, 2: size, 3: table names */
			$add( 'tables_new', 'bad', sprintf( _n( '%1$d new leftover table (%2$s): %3$s.', '%1$d new leftover tables (%2$s): %3$s.', count( $new_tables ), 'persjay-graveyard' ), count( $new_tables ), size_format( $bytes ), $names( array_keys( $new_tables ) ) ) );
		}
		if ( $gone_tables ) {
			$bytes = array_sum( wp_list_pluck( $gone_tables, 'bytes' ) );
			/* translators: 1: number, 2: size */
			$add( 'tables_gone', 'good', sprintf( _n( '%1$d leftover table is no longer listed (%2$s).', '%1$d leftover tables are no longer listed (%2$s).', count( $gone_tables ), 'persjay-graveyard' ), count( $gone_tables ), size_format( $bytes ) ) );
		}

		// Autoloaded options.
		if ( null !== $new['autoload'] && null !== $old['autoload'] ) {
			$delta = $new['autoload'] - $old['autoload'];
			if ( abs( $delta ) >= self::AUTOLOAD_MIN_CHANGE ) {
				$add(
					'autoload',
					$delta > 0 ? 'bad' : 'good',
					$delta > 0
						/* translators: 1: size of change, 2: new total */
						? sprintf( __( 'Autoloaded options grew by %1$s (now %2$s).', 'persjay-graveyard' ), size_format( $delta, 1 ), size_format( $new['autoload'], 1 ) )
						/* translators: 1: size of change, 2: new total */
						: sprintf( __( 'Autoloaded options shrank by %1$s (now %2$s).', 'persjay-graveyard' ), size_format( -$delta, 1 ), size_format( $new['autoload'], 1 ) )
				);
			}
		}

		if ( $added ) {
			/* translators: 1: number, 2: plugin names */
			$add( 'installed', 'neutral', sprintf( _n( '%1$d plugin installed: %2$s.', '%1$d plugins installed: %2$s.', count( $added ), 'persjay-graveyard' ), count( $added ), $names( $added ) ) );
		}
		if ( $removed ) {
			/* translators: 1: number, 2: plugin names */
			$add( 'removed', 'neutral', sprintf( _n( '%1$d plugin removed: %2$s.', '%1$d plugins removed: %2$s.', count( $removed ), 'persjay-graveyard' ), count( $removed ), $names( $removed ) ) );
		}

		$delta = (int) $new['score'] - (int) $old['score'];
		if ( 0 !== $delta ) {
			$add(
				'score',
				$delta > 0 ? 'good' : 'bad',
				/* translators: 1: signed change, 2: new score */
				sprintf( __( 'Score %1$s, now %2$d.', 'persjay-graveyard' ), ( $delta > 0 ? '+' : '' ) . $delta, (int) $new['score'] )
			);
		}

		return $items;
	}

	/**
	 * Changes between two full scans (for emails and the activity log).
	 *
	 * @param array      $scan     Newer scan.
	 * @param array|null $previous Older scan.
	 * @return array[]
	 */
	public static function diff_scans( array $scan, $previous ) {
		if ( ! is_array( $previous ) || empty( $previous['time'] ) ) {
			return array();
		}
		return self::diff( self::summary( $scan ), self::summary( $previous ) );
	}

	/**
	 * The free "Since your last scan" card on the Overview.
	 */
	public static function render_since_last() {
		list( $new, $old ) = self::latest_pair();

		echo '<div class="pjgy-card pjgy-since">';
		echo '<h2>' . esc_html__( 'Since your last scan', 'persjay-graveyard' ) . '</h2>';
		if ( ! $new || ! $old ) {
			echo '<p class="description">' . esc_html__( 'Scan again another day to see what changed: new leftovers, plugins that were closed, and how much autoloaded data grew or shrank.', 'persjay-graveyard' ) . '</p></div>';
			return;
		}

		/* translators: %s: date and time */
		echo '<p class="description">' . esc_html( sprintf( __( 'Compared with the scan of %s.', 'persjay-graveyard' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $old['time'] ) ) ) . '</p>';
		$items = self::diff( $new, $old );
		if ( ! $items ) {
			echo '<p class="pjgy-tidy">' . esc_html__( 'Nothing changed.', 'persjay-graveyard' ) . '</p>';
		} else {
			self::print_items( $items );
		}
		if ( ! empty( $new['pending'] ) ) {
			echo '<p class="description">' . esc_html__( 'Some plugins are still being checked, so this list may grow.', 'persjay-graveyard' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Prints change items.
	 *
	 * @param array[] $items From diff().
	 */
	public static function print_items( array $items ) {
		echo '<ul class="pjgy-changes">';
		foreach ( $items as $item ) {
			echo '<li class="pjgy-change-' . esc_attr( $item['tone'] ) . '">' . esc_html( $item['text'] ) . '</li>';
		}
		echo '</ul>';
	}

	/* ------------------------------------------------------------------ cleanup results */

	/**
	 * Logs what a cleanup removed. Listens to the same events as the activity log.
	 *
	 * @param string $action  Event code.
	 * @param string $detail  Text.
	 * @param array  $context Extra data: items, bytes, autoload, snapshot.
	 */
	public static function on_event( $action, $detail = '', $context = array() ) {
		$kinds = array(
			'tables_deleted'    => 'tables',
			'leftovers_cleaned' => 'leftovers',
			'theme_removed'     => 'theme',
			'snapshot_restored' => 'restored',
		);
		if ( ! isset( $kinds[ $action ] ) ) {
			return;
		}
		$context = is_array( $context ) ? $context : array();
		if ( 'tables_deleted' === $action && empty( $context['items'] ) ) {
			return;
		}

		$all   = self::results();
		$all[] = array(
			'time'     => time(),
			'kind'     => $kinds[ $action ],
			'label'    => (string) $detail,
			'items'    => isset( $context['items'] ) ? (int) $context['items'] : 0,
			'bytes'    => isset( $context['bytes'] ) ? (int) $context['bytes'] : 0,
			'autoload' => isset( $context['autoload'] ) ? (int) $context['autoload'] : 0,
			'snapshot' => isset( $context['snapshot'] ) ? (string) $context['snapshot'] : '',
		);
		if ( count( $all ) > self::MAX_RESULTS ) {
			$all = array_slice( $all, -self::MAX_RESULTS );
		}
		update_option( self::RESULTS, $all, false );
	}

	/**
	 * Logged cleanups, oldest first.
	 *
	 * @return array[]
	 */
	public static function results() {
		$all = get_option( self::RESULTS, array() );
		return is_array( $all ) ? array_values( $all ) : array();
	}

	/**
	 * Totals of logged cleanups since a time.
	 *
	 * @param int $since Unix time, 0 for all.
	 * @return array { actions, items, bytes, autoload, restores, snapshots }
	 */
	public static function totals( $since = 0 ) {
		$out = array(
			'actions'   => 0,
			'items'     => 0,
			'bytes'     => 0,
			'autoload'  => 0,
			'restores'  => 0,
			'snapshots' => 0,
		);
		$ids = array();
		foreach ( self::results() as $entry ) {
			if ( $entry['time'] < $since ) {
				continue;
			}
			if ( 'restored' === $entry['kind'] ) {
				++$out['restores'];
				continue;
			}
			++$out['actions'];
			$out['items']    += $entry['items'];
			$out['bytes']    += $entry['bytes'];
			$out['autoload'] += $entry['autoload'];
			if ( '' !== $entry['snapshot'] ) {
				$ids[] = $entry['snapshot'];
			}
		}
		foreach ( array_unique( $ids ) as $id ) {
			if ( PJGY_Snapshots::meta( $id ) ) {
				++$out['snapshots'];
			}
		}
		return $out;
	}
}
