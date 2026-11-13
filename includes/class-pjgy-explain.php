<?php
/**
 * Plain-language explanations for plugin findings: what the evidence is, how sure the
 * verdict is, and what to do next. Leftover tables get theirs from the scanner, which
 * needs the database to gather it.
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

final class PJGY_Explain {

	/**
	 * Explains one plugin entry.
	 *
	 * @param array $plugin  Plugin entry from a scan.
	 * @param array $plugins All plugin entries of the same scan, keyed by file.
	 * @return array { evidence: array[] (tone: warn|ok|neutral, text), certainty: string, action: string, urgent: bool }
	 */
	public static function plugin( array $plugin, array $plugins ) {
		$evidence = array();
		$add      = static function ( $tone, $text ) use ( &$evidence ) {
			$evidence[] = array(
				'tone' => $tone,
				'text' => $text,
			);
		};

		$status      = $plugin['status'];
		$active      = ! empty( $plugin['active'] );
		$match       = isset( $plugin['match'] ) ? $plugin['match'] : '';
		$listing     = isset( $plugin['wporg_name'] ) && '' !== $plugin['wporg_name'] ? $plugin['wporg_name'] : $plugin['name'];
		$required_by = isset( $plugin['required_by'] ) ? (array) $plugin['required_by'] : array();
		$active_deps = array();
		foreach ( $required_by as $file ) {
			if ( ! empty( $plugins[ $file ]['active'] ) ) {
				$active_deps[] = $file;
			}
		}
		$dep_names        = PJGY_Scanner::plugin_names( $required_by, $plugins );
		$active_dep_names = PJGY_Scanner::plugin_names( $active_deps, $plugins );

		// What WordPress.org says.
		if ( 'closed' === $status ) {
			$add(
				'warn',
				$plugin['closed_date']
					/* translators: %s: date */
					? sprintf( __( 'WordPress.org lists it as closed since %s.', 'persjay-graveyard' ), $plugin['closed_date'] )
					: __( 'WordPress.org lists it as closed.', 'persjay-graveyard' )
			);
			if ( '' !== $plugin['closed_reason'] ) {
				/* translators: %s: reason */
				$add( 'warn', sprintf( __( 'Reason given: %s.', 'persjay-graveyard' ), rtrim( $plugin['closed_reason'], '.' ) ) );
			}
		} elseif ( in_array( $status, array( 'abandoned', 'ok' ), true ) && $plugin['last_updated'] ) {
			$add(
				'abandoned' === $status ? 'warn' : 'ok',
				sprintf(
					/* translators: 1: date, 2: time span, e.g. "3 years" */
					__( 'Last updated on WordPress.org on %1$s (%2$s ago).', 'persjay-graveyard' ),
					wp_date( get_option( 'date_format' ), (int) $plugin['last_updated'] ),
					human_time_diff( (int) $plugin['last_updated'], time() )
				)
			);
		} elseif ( 'pending' === $status ) {
			$add( 'neutral', __( 'Not checked against WordPress.org yet.', 'persjay-graveyard' ) );
		} elseif ( in_array( $status, array( 'vendor', 'ignored' ), true ) && '' !== $plugin['note'] ) {
			$add( 'neutral', $plugin['note'] );
		}

		// How the installed plugin was matched to the WordPress.org listing.
		$matches = array(
			/* translators: %s: WordPress.org plugin name */
			'name'         => __( 'Its name matches the WordPress.org listing “%s”.', 'persjay-graveyard' ),
			/* translators: %s: WordPress.org plugin name */
			'name_author'  => __( 'Its name and author both match the WordPress.org listing “%s”.', 'persjay-graveyard' ),
			/* translators: %s: WordPress.org plugin name */
			'words'        => __( 'All the main words of its name match the WordPress.org listing “%s”.', 'persjay-graveyard' ),
			/* translators: %s: WordPress.org plugin name */
			'words_author' => __( 'Part of its name and its author match the WordPress.org listing “%s”.', 'persjay-graveyard' ),
		);
		if ( isset( $matches[ $match ] ) && in_array( $status, array( 'closed', 'abandoned', 'ok' ), true ) ) {
			$add( 'neutral', sprintf( $matches[ $match ], $listing ) );
		}

		// Declared dependencies.
		if ( $dep_names ) {
			/* translators: %s: plugin names */
			$add( 'neutral', sprintf( __( 'Required by: %s (declared in their plugin headers).', 'persjay-graveyard' ), implode( ', ', $dep_names ) ) );
		}
		if ( ! empty( $plugin['requires'] ) ) {
			/* translators: %s: plugin slugs */
			$add( 'neutral', sprintf( __( 'Requires: %s.', 'persjay-graveyard' ), implode( ', ', $plugin['requires'] ) ) );
		}
		if ( ! empty( $plugin['requires_missing'] ) ) {
			/* translators: %s: plugin slugs */
			$add( 'warn', sprintf( __( 'It needs %s, which is not installed.', 'persjay-graveyard' ), implode( ', ', $plugin['requires_missing'] ) ) );
		}

		// Data it may share with another installed plugin.
		if ( ! empty( $plugin['autopsy']['shared'] ) ) {
			$others = array();
			foreach ( $plugin['autopsy']['shared'] as $files ) {
				$others = array_merge( $others, $files );
			}
			$add(
				'neutral',
				sprintf(
					/* translators: %s: plugin names */
					__( 'Some of its database tables also match %s by name, so they may be shared. Cleanup leaves shared data alone.', 'persjay-graveyard' ),
					implode( ', ', array_unique( PJGY_Scanner::plugin_names( array_unique( $others ), $plugins ) ) )
				)
			);
		}

		// How sure the verdict is.
		$certainty = '';
		if ( 'closed' === $status ) {
			$certainty = __( 'Very sure. A closure is only reported when both the name and the author match.', 'persjay-graveyard' );
		} elseif ( 'abandoned' === $status ) {
			$certainty = in_array( $match, array( 'name', 'name_author' ), true )
				? __( 'Sure about the date. “Abandoned” is still a signal, not a verdict: some small plugins are simply finished.', 'persjay-graveyard' )
				: __( 'Fairly sure. The name only partly matches the listing, so check that it is the same plugin.', 'persjay-graveyard' );
		} elseif ( 'pending' === $status ) {
			$certainty = __( 'Unknown until the check finishes.', 'persjay-graveyard' );
		} elseif ( 'vendor' === $status ) {
			$certainty = __( 'Not checked: there is no public listing to compare with.', 'persjay-graveyard' );
		}

		// What to do.
		$action = '';
		$urgent = false;
		if ( 'closed' === $status && $active ) {
			$urgent = true;
			$action = __( 'Replace it soon. It gets no more updates, including security fixes.', 'persjay-graveyard' );
			if ( $dep_names ) {
				/* translators: %s: plugin names */
				$action .= ' ' . sprintf( __( 'Plan for %s, which depends on it.', 'persjay-graveyard' ), implode( ', ', $dep_names ) );
			}
		} elseif ( 'abandoned' === $status && $active ) {
			$action = __( 'Look for a maintained alternative when convenient. If it is small and still works, it may be fine.', 'persjay-graveyard' );
		} elseif ( ! $active && $active_dep_names ) {
			/* translators: %s: plugin names */
			$action = sprintf( __( 'Keep it: %s depends on it.', 'persjay-graveyard' ), implode( ', ', $active_dep_names ) );
		} elseif ( ! $active && $dep_names ) {
			/* translators: %s: plugin names */
			$action = sprintf( __( 'Delete it together with %s, which depends on it, or keep both.', 'persjay-graveyard' ), implode( ', ', $dep_names ) );
		} elseif ( ! $active && 'ignored' !== $status ) {
			$action = 'closed' === $status
				? __( 'Delete it. It is inactive and no longer maintained.', 'persjay-graveyard' )
				: __( 'Delete it if you no longer need it.', 'persjay-graveyard' );
		}

		return array(
			'evidence'  => $evidence,
			'certainty' => $certainty,
			'action'    => $action,
			'urgent'    => $urgent,
		);
	}

	/**
	 * Display labels for theme statuses.
	 *
	 * @return string[]
	 */
	public static function theme_labels() {
		return array(
			'ok'         => __( 'Maintained', 'persjay-graveyard' ),
			'abandoned'  => __( 'Not updated in years', 'persjay-graveyard' ),
			'vendor'     => __( 'Premium / vendor', 'persjay-graveyard' ),
			'child'      => __( 'Child theme', 'persjay-graveyard' ),
			'unverified' => __( 'Not checked yet', 'persjay-graveyard' ),
		);
	}

	/**
	 * Explains one theme entry.
	 *
	 * @param array $theme  Theme entry from a scan.
	 * @param array $themes All theme entries of the same scan, keyed by folder.
	 * @return array { evidence: array[], certainty: string, action: string, urgent: bool }
	 */
	public static function theme( array $theme, array $themes ) {
		$evidence = array();
		$add      = static function ( $tone, $text ) use ( &$evidence ) {
			$evidence[] = array(
				'tone' => $tone,
				'text' => $text,
			);
		};

		$status = isset( $theme['status'] ) ? $theme['status'] : 'unverified';
		$active = ! empty( $theme['active'] );
		$labels = self::theme_labels();

		if ( in_array( $status, array( 'ok', 'abandoned' ), true ) && ! empty( $theme['last_updated'] ) ) {
			$add(
				'abandoned' === $status ? 'warn' : 'ok',
				sprintf(
					/* translators: 1: date, 2: time span, e.g. "3 years" */
					__( 'Last updated on WordPress.org on %1$s (%2$s ago).', 'persjay-graveyard' ),
					wp_date( get_option( 'date_format' ), (int) $theme['last_updated'] ),
					human_time_diff( (int) $theme['last_updated'], time() )
				)
			);
			if ( ! empty( $theme['wporg_name'] ) ) {
				/* translators: %s: WordPress.org theme name */
				$add( 'neutral', sprintf( __( 'Its name matches the WordPress.org listing “%s”.', 'persjay-graveyard' ), $theme['wporg_name'] ) );
			}
		} elseif ( ! empty( $theme['note'] ) ) {
			$add( 'neutral', $theme['note'] );
		}

		$parent_status = isset( $theme['parent_status'] ) ? $theme['parent_status'] : '';
		if ( 'child' === $status && '' !== $parent_status && isset( $labels[ $parent_status ] ) ) {
			/* translators: 1: parent theme name, 2: status */
			$add( 'abandoned' === $parent_status ? 'warn' : 'neutral', sprintf( __( 'Parent theme %1$s: %2$s.', 'persjay-graveyard' ), $theme['parent_name'], $labels[ $parent_status ] ) );
		}

		// Is it the parent of another installed theme?
		$children = array();
		foreach ( $themes as $other ) {
			if ( isset( $other['parent'] ) && $other['parent'] === $theme['slug'] ) {
				$children[] = $other['name'];
			}
		}
		if ( $children ) {
			/* translators: %s: theme names */
			$add( 'neutral', sprintf( __( 'Parent of %s, so it is kept.', 'persjay-graveyard' ), implode( ', ', $children ) ) );
		}

		$certainty = '';
		if ( 'abandoned' === $status ) {
			$certainty = __( 'Sure about the date. An old theme may still work, but it misses fixes for newer versions of WordPress.', 'persjay-graveyard' );
		} elseif ( 'vendor' === $status ) {
			$certainty = __( 'Not checked: there is no public listing to compare with.', 'persjay-graveyard' );
		} elseif ( 'unverified' === $status ) {
			$certainty = __( 'Unknown until the check finishes.', 'persjay-graveyard' );
		}

		$action = '';
		if ( $active && 'abandoned' === $status ) {
			$action = __( 'Plan a move to a maintained theme. The theme in use runs on every page.', 'persjay-graveyard' );
		} elseif ( $active && 'child' === $status && 'abandoned' === $parent_status ) {
			/* translators: %s: parent theme name */
			$action = sprintf( __( 'Its parent %s has not been updated in years. Plan a move when convenient.', 'persjay-graveyard' ), $theme['parent_name'] );
		} elseif ( ! $active && ! $children && count( $themes ) <= 2 ) {
			$action = __( 'Keep it as a fallback, in case the theme in use stops working.', 'persjay-graveyard' );
		} elseif ( ! $active && ! $children ) {
			$action = __( 'Remove it if you no longer need it.', 'persjay-graveyard' );
		}

		return array(
			'evidence'  => $evidence,
			'certainty' => $certainty,
			'action'    => $action,
			'urgent'    => false,
		);
	}

	/**
	 * Prints an evidence list.
	 *
	 * @param array[] $evidence Each: tone (for|against|warn|ok|neutral), text.
	 */
	public static function print_evidence( array $evidence ) {
		if ( ! $evidence ) {
			return;
		}
		$labels = array(
			'for'     => __( 'Points to a leftover', 'persjay-graveyard' ),
			'against' => __( 'Reason for caution', 'persjay-graveyard' ),
			'warn'    => __( 'Problem', 'persjay-graveyard' ),
			'ok'      => __( 'Good sign', 'persjay-graveyard' ),
			'neutral' => __( 'Context', 'persjay-graveyard' ),
		);
		echo '<ul class="pjgy-evidence">';
		foreach ( $evidence as $item ) {
			$tone = isset( $labels[ $item['tone'] ] ) ? $item['tone'] : 'neutral';
			echo '<li class="pjgy-ev-' . esc_attr( $tone ) . '"><span class="screen-reader-text">' . esc_html( $labels[ $tone ] ) . ': </span>' . esc_html( $item['text'] ) . '</li>';
		}
		echo '</ul>';
	}
}
