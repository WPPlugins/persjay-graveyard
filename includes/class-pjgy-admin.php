<?php
/**
 * Admin screens under Persjay Graveyard.
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

final class PJGY_Admin {

	const SLUG = 'persjay-graveyard';

	/**
	 * Hooks everything the admin side needs.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_pjgy_scan', array( __CLASS__, 'handle_scan' ) );
		add_action( 'admin_post_pjgy_delete_tables', array( __CLASS__, 'handle_delete_tables' ) );
		add_action( 'admin_post_pjgy_ignore', array( __CLASS__, 'handle_ignore' ) );
		add_action( 'admin_post_pjgy_ignore_tables', array( __CLASS__, 'handle_ignore_tables' ) );
		add_action( 'admin_post_pjgy_mark_tables', array( __CLASS__, 'handle_mark_tables' ) );
		add_action( 'admin_post_pjgy_unmark_table', array( __CLASS__, 'handle_unmark_table' ) );
		add_action( 'admin_post_pjgy_retry_lookups', array( __CLASS__, 'handle_retry_lookups' ) );
		add_action( 'wp_ajax_pjgy_progress', array( __CLASS__, 'ajax_progress' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PJGY_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * URL of the main screen, optionally on a tab.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	public static function page_url( $tab = '' ) {
		$args = array( 'page' => self::SLUG );
		if ( $tab ) {
			$args['tab'] = $tab;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Adds the Tools menu entry.
	 */
	public static function menu() {
		add_menu_page(
			self::brand(),
			self::brand(),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' ),
			'dashicons-archive'
		);
	}

	/**
	 * Adds a link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Open', 'persjay-graveyard' ) . '</a>' );
		return $links;
	}

	/**
	 * Loads styles and script on our screen only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}

		wp_enqueue_style( 'pjgy-admin', PJGY_URL . 'assets/admin.css', array(), PJGY_VERSION );
		wp_enqueue_script( 'pjgy-admin', PJGY_URL . 'assets/admin.js', array(), PJGY_VERSION, true );
		wp_localize_script(
			'pjgy-admin',
			'pjgyAdmin',
			array(
				'confirm'  => __( 'Delete the selected tables? A snapshot must be saved first and will be available in Snapshots for recovery.', 'persjay-graveyard' ),
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'pjgy_progress' ),
				/* translators: 1: plugins checked, 2: plugins in total */
				'progress' => __( 'Checked %1$d of %2$d plugins against WordPress.org.', 'persjay-graveyard' ),
				'done'     => __( 'All plugins are checked. Updating the results…', 'persjay-graveyard' ),
			)
		);
	}

	/**
	 * Colour of the score ring on the dark header band.
	 *
	 * @param int $score Score 0-100.
	 * @return string
	 */
	public static function ring_color( $score ) {
		if ( $score >= 90 ) {
			return '#4ade80';
		}
		if ( $score >= 70 ) {
			return '#fbbf24';
		}
		if ( $score >= 40 ) {
			return '#fb923c';
		}
		return '#f87171';
	}

	/**
	 * The dark header band shown above every screen: product name, score ring and scan button.
	 *
	 * @param array|null $scan    Last scan, or null before the first scan.
	 * @param string     $actions Button HTML for the right-hand side.
	 * @param string     $suffix  Text after the product name, e.g. "Network".
	 * @param string     $note    Extra line under the score label.
	 */
	public static function hero( $scan, $actions = '', $suffix = '', $note = '' ) {
		$brand = self::brand();
		$title = $brand . ( '' !== $suffix ? ' ' . $suffix : '' );

		// Notices are moved by WordPress to just below the first heading, so keep one above the band.
		echo '<h1 class="pjgy-sr">' . esc_html( $title ) . '</h1>';
		echo '<header class="pjgy-hero">';
		$logo = self::logo_url();
		echo '<div class="pjgy-hero-brand">';
		if ( '' !== $logo ) {
			echo '<img class="pjgy-logo" src="' . esc_url( $logo ) . '" width="34" height="34" alt="">';
		}
		echo '<span class="pjgy-hero-name">' . esc_html( $title ) . '</span>';
		if ( self::is_default_brand() ) {
			echo '<span class="pjgy-hero-by">' . esc_html__( 'by Persjay Apps', 'persjay-graveyard' ) . '</span>';
		}
		echo '</div>';
		echo '<div class="pjgy-hero-main">';

		if ( $scan ) {
			$num   = (int) $scan['score']['score'];
			$circ  = 276.46;
			$off   = round( $circ * ( 1 - $num / 100 ), 2 );
			$color = self::ring_color( $num );
			echo '<div class="pjgy-ring" role="img" aria-label="' . esc_attr( sprintf( /* translators: %d: score */ __( 'Persjay Graveyard Score %d out of 100', 'persjay-graveyard' ), $num ) ) . '">';
			echo '<svg viewBox="0 0 100 100" width="116" height="116" aria-hidden="true"><circle class="pjgy-ring-bg" cx="50" cy="50" r="44"/><circle class="pjgy-ring-fg" cx="50" cy="50" r="44" style="stroke:' . esc_attr( $color ) . ';stroke-dashoffset:' . esc_attr( (string) $off ) . '"/></svg>';
			echo '<div class="pjgy-ring-num"><b>' . esc_html( (string) $num ) . '</b><small>/100</small></div></div>';
			echo '<div class="pjgy-hero-text"><div class="pjgy-hero-label">' . esc_html( $scan['score']['label'] ) . '</div>';
			echo '<div class="pjgy-hero-sub">' . esc_html( sprintf( /* translators: %s: time since the scan, e.g. "5 minutes" */ __( 'Last scan %s ago', 'persjay-graveyard' ), human_time_diff( $scan['time'], time() ) ) ) . '</div>';
			if ( '' !== $note ) {
				echo '<div class="pjgy-hero-sub">' . esc_html( $note ) . '</div>';
			}
			echo '</div>';
		} else {
			echo '<div class="pjgy-hero-text"><div class="pjgy-hero-label">' . esc_html__( 'No scan yet', 'persjay-graveyard' ) . '</div>';
			echo '<div class="pjgy-hero-sub">' . esc_html__( 'Run a scan to see your Persjay Graveyard Score.', 'persjay-graveyard' ) . '</div></div>';
		}

		if ( '' !== $actions ) {
			echo '<div class="pjgy-hero-actions">' . wp_kses( $actions, self::allowed_action_html() ) . '</div>';
		}
		echo '</div></header>';
	}

	/**
	 * Product name shown in menus and titles. The Agency plan can white-label it.
	 *
	 * @return string
	 */
	public static function brand() {
		return (string) apply_filters( 'pjgy_brand_name', __( 'Persjay Graveyard', 'persjay-graveyard' ) );
	}

	/**
	 * Whether the product shows under its own name (not white-labelled).
	 *
	 * @return bool
	 */
	public static function is_default_brand() {
		return __( 'Persjay Graveyard', 'persjay-graveyard' ) === self::brand();
	}

	/**
	 * Logo shown in the header band, the first-run screen and the dashboard widget.
	 * The Agency plan can swap it for the agency's own logo, or hide it.
	 *
	 * @return string Image URL, or an empty string for no logo.
	 */
	public static function logo_url() {
		return (string) apply_filters( 'pjgy_brand_logo', PJGY_URL . 'assets/img/logo.svg' );
	}

	/**
	 * Small coloured dot and label for the State column.
	 *
	 * @param string $label Text, e.g. "Active".
	 * @param bool   $on    Whether it is running.
	 * @return string Escaped HTML.
	 */
	private static function state_badge( $label, $on ) {
		return '<span class="pjgy-state ' . ( $on ? 'pjgy-state-on' : 'pjgy-state-off' ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Short introduction at the top of a tab: one lead sentence, with the details folded away.
	 *
	 * @param string   $lead One sentence that says what the tab shows.
	 * @param string[] $more Details shown under "How this works".
	 */
	public static function intro( $lead, array $more = array() ) {
		echo '<div class="pjgy-intro"><p class="pjgy-lead">' . esc_html( $lead ) . '</p>';
		$more = array_filter( $more );
		if ( $more ) {
			echo '<details class="pjgy-more"><summary>' . esc_html__( 'How this works', 'persjay-graveyard' ) . '</summary><ul>';
			foreach ( $more as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul></details>';
		}
		echo '</div>';
	}

	/**
	 * A row of small label / value facts, e.g. storage, space used, retention.
	 *
	 * @param array[] $facts Each: label, value, optional url + link (link text), optional tone (warn).
	 */
	public static function facts( array $facts ) {
		echo '<dl class="pjgy-facts">';
		foreach ( $facts as $fact ) {
			$tone = isset( $fact['tone'] ) ? ' pjgy-fact-' . $fact['tone'] : '';
			echo '<div class="pjgy-fact' . esc_attr( $tone ) . '"><dt>' . esc_html( $fact['label'] ) . '</dt><dd>' . esc_html( $fact['value'] );
			if ( ! empty( $fact['url'] ) ) {
				echo ' <a href="' . esc_url( $fact['url'] ) . '">' . esc_html( $fact['link'] ) . '</a>';
			}
			echo '</dd></div>';
		}
		echo '</dl>';
	}

	/**
	 * HTML allowed in row and header actions: links, notes, lists and the small forms built by button_form().
	 *
	 * @return array
	 */
	public static function allowed_action_html() {
		$common = array(
			'class' => true,
			'id'    => true,
			'title' => true,
		);
		return array(
			'a'       => $common + array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'span'    => $common,
			'strong'  => $common,
			'em'      => $common,
			'small'   => $common,
			'code'    => $common,
			'br'      => array(),
			'p'       => $common,
			'div'     => $common,
			'ul'      => $common,
			'li'      => $common,
			'details' => $common + array( 'open' => true ),
			'summary' => $common,
			'form'    => $common + array(
				'method'            => true,
				'action'            => true,
				'data-pjgy-confirm' => true,
			),
			'input'   => $common + array(
				'type'  => true,
				'name'  => true,
				'value' => true,
			),
			'button'  => $common + array(
				'type'     => true,
				'name'     => true,
				'value'    => true,
				'disabled' => true,
			),
		);
	}

	/**
	 * Prints a small POST form with one button (used by the paid add-on screens).
	 *
	 * @param string   $action  admin-post action, also the nonce action.
	 * @param string[] $fields  Hidden fields name => value.
	 * @param string   $label   Button text.
	 * @param string   $class   Button classes.
	 * @param string   $confirm Optional confirm() text.
	 */
	public static function button_form( $action, array $fields, $label, $class = 'button', $confirm = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pjgy-inline"';
		if ( '' !== $confirm ) {
			echo ' data-pjgy-confirm="' . esc_attr( $confirm ) . '"';
		}
		echo '>';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		wp_nonce_field( $action );
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * Where the "Upgrade" links point.
	 *
	 * @return string
	 */
	public static function upgrade_url() {
		$url = function_exists( 'pjgy_fs' ) ? pjgy_fs()->get_upgrade_url() : 'https://persjay.com/plugins/persjay-graveyard/';
		return (string) apply_filters( 'pjgy_upgrade_url', $url );
	}

	/* ------------------------------------------------------------------ actions */

	/**
	 * Runs a scan.
	 */
	public static function handle_scan() {
		check_admin_referer( 'pjgy_scan' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'persjay-graveyard' ), 403 );
		}

		$scan = PJGY_Scanner::run();

		self::flash( 'success', $scan['pending'] > 0
			? sprintf(
				/* translators: %d: number of plugins still to check */
				_n( 'Scan finished. %d plugin still needs a WordPress.org check: it is being checked in the background.', 'Scan finished. %d plugins still need a WordPress.org check: the rest are being checked in the background.', $scan['pending'], 'persjay-graveyard' ),
				$scan['pending']
			)
			: __( 'Scan finished.', 'persjay-graveyard' )
		);

		wp_safe_redirect( self::page_url( isset( $_POST['pjgy_tab'] ) ? sanitize_key( wp_unslash( $_POST['pjgy_tab'] ) ) : '' ) );
		exit;
	}

	/**
	 * Deletes the selected orphaned tables.
	 */
	public static function handle_delete_tables() {
		check_admin_referer( 'pjgy_delete_tables' );

		if ( ! current_user_can( PJGY_Cleanup::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'persjay-graveyard' ), 403 );
		}

		$confirm = isset( $_POST['pjgy_confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['pjgy_confirm'] ) ) : '';
		if ( 'DELETE' !== $confirm ) {
			self::flash( 'error', __( 'Nothing was deleted. Type DELETE to confirm.', 'persjay-graveyard' ) );
			wp_safe_redirect( self::page_url( 'tables' ) );
			exit;
		}

		$tables = isset( $_POST['pjgy_tables'] ) && is_array( $_POST['pjgy_tables'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['pjgy_tables'] ) )
			: array();

		$result = PJGY_Cleanup::delete_tables( $tables );

		if ( is_wp_error( $result ) ) {
			self::flash( 'error', $result->get_error_message() );
		} else {
			$msg = sprintf(
				/* translators: 1: number of tables, 2: size */
				_n( 'Deleted %1$d table (%2$s).', 'Deleted %1$d tables (%2$s).', count( $result['deleted'] ), 'persjay-graveyard' ),
				count( $result['deleted'] ),
				size_format( isset( $result['bytes'] ) ? $result['bytes'] : 0 )
			);
			if ( $result['snapshot'] ) {
				$msg .= ' ' . __( 'A snapshot was saved first, so you can restore them.', 'persjay-graveyard' );
			}
			$changed = isset( $result['changed'] ) ? $result['changed'] : array();
			$other   = array_diff( $result['skipped'], $changed );
			if ( $changed ) {
				$msg .= ' ' . sprintf(
					/* translators: %s: table names */
					__( 'Kept, because they changed after they were saved and may still be in use: %s. Scan again before deleting them.', 'persjay-graveyard' ),
					implode( ', ', $changed )
				);
			}
			if ( $other ) {
				$msg .= ' ' . sprintf(
					/* translators: %s: table names */
					__( 'Skipped: %s.', 'persjay-graveyard' ),
					implode( ', ', $other )
				);
			}
			self::flash( 'success', $msg );

			// Refresh the saved scan so the screens match reality. WordPress.org answers are reused,
			// so the page comes back without waiting on the network.
			PJGY_Scanner::refresh();
		}

		wp_safe_redirect( self::page_url( 'tables' ) );
		exit;
	}

	/**
	 * Ignores (or stops ignoring) one plugin.
	 */
	public static function handle_ignore() {
		check_admin_referer( 'pjgy_ignore' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'persjay-graveyard' ), 403 );
		}

		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		$key  = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		$on   = isset( $_POST['mode'] ) && 'add' === sanitize_key( wp_unslash( $_POST['mode'] ) );

		if ( 'plugin' === $type && ( isset( get_plugins()[ $key ] ) || ! $on ) ) {
			PJGY_Scanner::set_ignored( 'plugin', $key, $on );
		} elseif ( 'table' === $type && ! $on ) {
			PJGY_Scanner::set_ignored( 'table', $key, false );
		}

		PJGY_Scanner::run();
		self::flash( 'success', $on ? __( 'Ignored. It no longer counts towards the score.', 'persjay-graveyard' ) : __( 'No longer ignored.', 'persjay-graveyard' ) );
		wp_safe_redirect( self::page_url( isset( $_POST['pjgy_tab'] ) ? sanitize_key( wp_unslash( $_POST['pjgy_tab'] ) ) : '' ) );
		exit;
	}

	/**
	 * Ignores the selected orphaned tables.
	 */
	public static function handle_ignore_tables() {
		check_admin_referer( 'pjgy_ignore_tables', 'pjgy_ignore_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'persjay-graveyard' ), 403 );
		}

		$tables = isset( $_POST['pjgy_tables'] ) && is_array( $_POST['pjgy_tables'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['pjgy_tables'] ) )
			: array();

		$known = array();
		$scan  = PJGY_Scanner::last();
		foreach ( $scan && isset( $scan['orphans'] ) ? $scan['orphans'] : array() as $orphan ) {
			$known[] = $orphan['name'];
		}

		$count = 0;
		foreach ( $tables as $table ) {
			if ( in_array( $table, $known, true ) ) {
				PJGY_Scanner::set_ignored( 'table', $table, true );
				++$count;
			}
		}

		if ( $count ) {
			PJGY_Scanner::run();
			/* translators: %d: number of tables */
			self::flash( 'success', sprintf( _n( 'Ignoring %d table. It is no longer listed.', 'Ignoring %d tables. They are no longer listed.', $count, 'persjay-graveyard' ), $count ) );
		} else {
			self::flash( 'error', __( 'Nothing was selected.', 'persjay-graveyard' ) );
		}

		wp_safe_redirect( self::page_url( 'tables' ) );
		exit;
	}

	/**
	 * Saves the ownership chosen for leftover tables on the Orphaned tables tab.
	 */
	public static function handle_mark_tables() {
		check_admin_referer( 'pjgy_mark_tables', 'pjgy_mark_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'persjay-graveyard' ), 403 );
		}

		$posted = isset( $_POST['pjgy_owner'] ) && is_array( $_POST['pjgy_owner'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['pjgy_owner'] ) )
			: array();

		$known = array();
		$scan  = PJGY_Scanner::last();
		foreach ( $scan && isset( $scan['orphans'] ) ? $scan['orphans'] : array() as $orphan ) {
			$known[ $orphan['name'] ] = ! empty( $orphan['marked'] ) ? 'leftover' : '';
		}
		$plugins = get_plugins();

		$changed = 0;
		foreach ( $posted as $table => $value ) {
			$table = (string) $table;
			if ( ! isset( $known[ $table ] ) ) {
				continue;
			}
			if ( '' === $value || 'leftover' === $value ) {
				if ( $known[ $table ] !== $value ) {
					PJGY_Scanner::set_ownership( $table, $value );
					++$changed;
				}
			} elseif ( 0 === strpos( $value, 'in_use:' ) ) {
				$owner = substr( $value, 7 );
				if ( 'other' === $owner || isset( $plugins[ $owner ] ) ) {
					PJGY_Scanner::set_ownership( $table, 'in_use', $owner );
					++$changed;
				}
			}
		}

		if ( $changed ) {
			PJGY_Scanner::run();
			/* translators: %d: number of tables */
			self::flash( 'success', sprintf( _n( 'Saved ownership for %d table.', 'Saved ownership for %d tables.', $changed, 'persjay-graveyard' ), $changed ) );
		} else {
			self::flash( 'success', __( 'Nothing changed.', 'persjay-graveyard' ) );
		}

		wp_safe_redirect( self::page_url( 'tables' ) );
		exit;
	}

	/**
	 * Hands a table marked as in use back to automatic detection.
	 */
	public static function handle_unmark_table() {
		check_admin_referer( 'pjgy_unmark_table' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'persjay-graveyard' ), 403 );
		}

		$table = isset( $_POST['table'] ) ? sanitize_text_field( wp_unslash( $_POST['table'] ) ) : '';
		if ( isset( PJGY_Scanner::ownership()[ $table ] ) ) {
			PJGY_Scanner::set_ownership( $table, '' );
			PJGY_Scanner::run();
			self::flash( 'success', __( 'The table is checked automatically again.', 'persjay-graveyard' ) );
		}

		wp_safe_redirect( self::page_url( 'tables' ) );
		exit;
	}

	/**
	 * Retries the WordPress.org checks that are still pending, now.
	 */
	public static function handle_retry_lookups() {
		check_admin_referer( 'pjgy_retry_lookups' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'persjay-graveyard' ), 403 );
		}

		PJGY_Scanner::reset_resume_limit();
		delete_transient( 'pjgy_lookup_lock' );
		$scan = PJGY_Scanner::finish_pending();

		if ( $scan && $scan['pending'] > 0 ) {
			/* translators: %d: number of plugins */
			self::flash( 'success', sprintf( _n( 'Checked another batch. %d plugin is still waiting; checks continue in the background.', 'Checked another batch. %d plugins are still waiting; checks continue in the background.', $scan['pending'], 'persjay-graveyard' ), $scan['pending'] ) );
		} else {
			self::flash( 'success', __( 'All plugins are checked.', 'persjay-graveyard' ) );
		}

		wp_safe_redirect( self::page_url( isset( $_POST['pjgy_tab'] ) ? sanitize_key( wp_unslash( $_POST['pjgy_tab'] ) ) : '' ) );
		exit;
	}

	/**
	 * Progress of the WordPress.org checks, for the progress bar. Each call also runs one
	 * batch of pending checks, so progress continues while the screen is open.
	 */
	public static function ajax_progress() {
		check_ajax_referer( 'pjgy_progress', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}

		$scan = PJGY_Scanner::finish_pending();
		if ( ! $scan ) {
			wp_send_json_error();
		}

		wp_send_json_success( PJGY_Scanner::progress( $scan ) + array( 'score' => (int) $scan['score']['score'] ) );
	}

	/**
	 * Stores a one-time message for the next page load.
	 *
	 * @param string $type    success|error.
	 * @param string $message Text.
	 */
	public static function flash( $type, $message ) {
		set_transient( 'pjgy_flash_' . get_current_user_id(), array( $type, $message ), 300 );
	}

	/* ------------------------------------------------------------------ screens */

	/**
	 * Tabs, with room for the Pro add-on to add its own.
	 *
	 * @return string[] slug => label
	 */
	private static function tabs() {
		$tabs = array(
			'overview' => __( 'Overview', 'persjay-graveyard' ),
			'plugins'  => __( 'Plugins', 'persjay-graveyard' ),
			'themes'   => __( 'Themes', 'persjay-graveyard' ),
			'tables'   => __( 'Orphaned tables', 'persjay-graveyard' ),
		);

		/**
		 * Lets add-ons add tabs. Render them with the pjgy_render_tab_{slug} action.
		 *
		 * @param string[] $tabs Tabs.
		 */
		$tabs = apply_filters( 'pjgy_admin_tabs', $tabs );

		if ( ! isset( $tabs['snapshots'] ) ) {
			$tabs['snapshots'] = __( 'Snapshots', 'persjay-graveyard' );
		}
		if ( ! isset( $tabs['history'] ) ) {
			$tabs['history'] = __( 'History (Pro)', 'persjay-graveyard' );
		}
		if ( ! isset( $tabs['schedule'] ) ) {
			$tabs['schedule'] = __( 'Schedule (Pro)', 'persjay-graveyard' );
		}
		if ( isset( $tabs['snapshot-settings'] ) ) {
			$settings = $tabs['snapshot-settings'];
			unset( $tabs['snapshot-settings'] );
			$tabs['snapshot-settings'] = $settings;
		}

		return $tabs;
	}

	/**
	 * Prints the page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tabs = self::tabs();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}

		$scan = PJGY_Scanner::last();

		echo '<div class="wrap pjgy-wrap">';

		ob_start();
		if ( $scan ) {
			self::scan_button( __( 'Scan again', 'persjay-graveyard' ), 'overview' === $tab ? '' : $tab );
		}
		$actions = ob_get_clean();
		$note    = '';
		if ( $scan && $scan['pending'] > 0 ) {
			$progress = PJGY_Scanner::progress( $scan );
			$note     = sprintf(
				/* translators: 1: plugins checked, 2: plugins in total */
				__( 'Partial results: %1$d of %2$d plugins checked. The score may still change.', 'persjay-graveyard' ),
				$progress['done'],
				$progress['total']
			);
		}
		self::hero( $scan, $actions, '', $note );

		self::print_flash();

		echo '<nav class="pjgy-tabs" aria-label="' . esc_attr__( 'Persjay Graveyard sections', 'persjay-graveyard' ) . '">';
		foreach ( $tabs as $slug => $label ) {
			$pro = false;
			if ( false !== strpos( $label, '(Pro)' ) ) {
				$pro   = true;
				$label = trim( str_replace( '(Pro)', '', $label ) );
			}
			printf(
				'<a href="%s" class="nav-tab pjgy-tab%s"%s>%s%s</a>',
				esc_url( self::page_url( 'overview' === $slug ? '' : $slug ) ),
				$slug === $tab ? ' nav-tab-active pjgy-tab-active' : '',
				$slug === $tab ? ' aria-current="page"' : '',
				esc_html( $label ),
				$pro ? ' <span class="pjgy-pro">' . esc_html__( 'Pro', 'persjay-graveyard' ) . '</span>' : ''
			);
		}
		echo '</nav>';

		echo '<div class="pjgy-body">';

		if ( 'snapshots' === $tab ) {
			self::render_snapshots();
		} elseif ( 'schedule' === $tab && ! has_action( 'pjgy_render_tab_schedule' ) ) {
			self::render_locked(
				__( 'Scheduled scans are a Pro feature', 'persjay-graveyard' ),
				__( 'Pro scans your site on a daily, weekly or monthly schedule and emails you a short digest, so problems find you instead of the other way round.', 'persjay-graveyard' )
			);
		} elseif ( 'history' === $tab && ! has_action( 'pjgy_render_tab_history' ) ) {
			self::render_locked(
				__( 'History and cleanup results are a Pro feature', 'persjay-graveyard' ),
				__( 'Pro keeps a record of every scan: the score over time, what changed between scans, charts of autoloaded data and removable clutter over time, and what each cleanup removed, measured in items, storage and autoloaded data.', 'persjay-graveyard' )
			);
		} elseif ( has_action( 'pjgy_render_tab_' . $tab ) && ! in_array( $tab, array( 'overview', 'plugins', 'themes', 'tables' ), true ) ) {
			do_action( 'pjgy_render_tab_' . $tab, $scan );
		} elseif ( ! $scan ) {
			self::render_empty( $tab );
		} elseif ( 'plugins' === $tab ) {
			self::render_plugins( $scan );
		} elseif ( 'themes' === $tab ) {
			self::render_themes( $scan );
		} elseif ( 'tables' === $tab ) {
			self::render_tables( $scan );
		} else {
			self::render_overview( $scan );
		}

		echo '</div></div>';
	}

	/**
	 * Prints and clears the one-time message.
	 */
	private static function print_flash() {
		$key   = 'pjgy_flash_' . get_current_user_id();
		$flash = get_transient( $key );
		if ( ! is_array( $flash ) ) {
			return;
		}
		delete_transient( $key );

		printf(
			'<div class="notice notice-%s is-dismissible pjgy-notice"><p>%s</p></div>',
			'error' === $flash[0] ? 'error' : 'success',
			esc_html( $flash[1] )
		);
	}

	/**
	 * Prints the "Scan now" button.
	 *
	 * @param string $label Button text.
	 * @param string $tab   Tab to return to.
	 */
	private static function scan_button( $label, $tab = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pjgy-inline">';
		echo '<input type="hidden" name="action" value="pjgy_scan">';
		echo '<input type="hidden" name="pjgy_tab" value="' . esc_attr( $tab ) . '">';
		wp_nonce_field( 'pjgy_scan' );
		echo '<button type="submit" class="button button-primary">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * One number tile on the Overview.
	 *
	 * @param string $value   Big text.
	 * @param string $label   Name.
	 * @param string $caption Small line.
	 * @param string $tone    good|warn|plain.
	 */
	private static function stat( $value, $label, $caption, $tone ) {
		echo '<div class="pjgy-stat pjgy-stat-' . esc_attr( $tone ) . '"><div class="pjgy-stat-value">' . esc_html( $value ) . '</div><div class="pjgy-stat-label">' . esc_html( $label ) . '</div><div class="pjgy-stat-cap">' . esc_html( $caption ) . '</div></div>';
	}

	/**
	 * First-run screen.
	 *
	 * @param string $tab Current tab.
	 */
	private static function render_empty( $tab ) {
		echo '<div class="pjgy-card pjgy-empty">';
		$logo = self::logo_url();
		if ( '' !== $logo ) {
			echo '<img class="pjgy-empty-logo" src="' . esc_url( $logo ) . '" width="64" height="64" alt="">';
		}
		echo '<h2>' . esc_html__( 'Find out what your site is carrying', 'persjay-graveyard' ) . '</h2>';
		echo '<p>' . esc_html__( 'The scan lists inactive and abandoned plugins, unused themes and database tables left behind by plugins you removed. It only reads; nothing is changed.', 'persjay-graveyard' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'To check their status, plugin and theme folder names (nothing else) are sent to the WordPress.org plugin and theme APIs. Results are cached for 7 days.', 'persjay-graveyard' ) . '</p>';
		self::scan_button( __( 'Run first scan', 'persjay-graveyard' ), 'overview' === $tab ? '' : $tab );
		echo '</div>';
	}

	/**
	 * Overview tab.
	 *
	 * @param array $scan Scan result.
	 */
	private static function render_overview( array $scan ) {
		$score = $scan['score'];

		$reclaim = 0;
		foreach ( $scan['plugins'] as $plugin ) {
			if ( ! $plugin['active'] ) {
				$reclaim += $plugin['size'];
			}
		}
		foreach ( $scan['themes'] as $theme ) {
			if ( ! $theme['active'] ) {
				$reclaim += $theme['size'];
			}
		}
		foreach ( $scan['orphans'] as $orphan ) {
			$reclaim += $orphan['bytes'];
		}

		$inactive = 0;
		foreach ( $scan['plugins'] as $plugin ) {
			if ( ! $plugin['active'] ) {
				++$inactive;
			}
		}

		echo '<div class="pjgy-stats">';
		self::stat( (string) $inactive, __( 'Inactive plugins', 'persjay-graveyard' ), sprintf( /* translators: %d: number of plugins */ __( 'of %d installed', 'persjay-graveyard' ), count( $scan['plugins'] ) ), $inactive > 0 ? 'warn' : 'good' );
		self::stat( (string) count( $scan['orphans'] ), __( 'Leftover tables', 'persjay-graveyard' ), __( 'from removed plugins', 'persjay-graveyard' ), count( $scan['orphans'] ) > 0 ? 'warn' : 'good' );
		self::stat( $reclaim > 0 ? size_format( $reclaim ) : '0 B', __( 'Could be freed', 'persjay-graveyard' ), __( 'plugins, themes and tables', 'persjay-graveyard' ), 'plain' );
		if ( isset( $scan['autoload']['bytes'] ) ) {
			self::stat(
				size_format( $scan['autoload']['bytes'], 1 ),
				__( 'Autoloaded options', 'persjay-graveyard' ),
				/* translators: %d: number of options */
				sprintf( _n( '%d option loaded on every page', '%d options loaded on every page', $scan['autoload']['count'], 'persjay-graveyard' ), $scan['autoload']['count'] ),
				// WordPress Site Health flags more than 800 KB.
				$scan['autoload']['bytes'] > 800 * KB_IN_BYTES ? 'warn' : 'plain'
			);
		}
		echo '</div>';

		if ( $scan['pending'] > 0 ) {
			self::render_progress( $scan, '' );
		}

		self::render_breakdown( $scan );

		PJGY_History::render_since_last();
	}

	/**
	 * "What needs attention": every deduction, grouped into maintenance and clutter, with its rule.
	 *
	 * @param array $scan Scan result.
	 */
	private static function render_breakdown( array $scan ) {
		$score  = $scan['score'];
		$groups = isset( $score['groups'] ) ? $score['groups'] : array( 'maintenance' => 0, 'clutter' => 0 );

		echo '<div class="pjgy-card">';
		echo '<h2>' . esc_html__( 'What needs attention', 'persjay-graveyard' ) . '</h2>';

		echo '<div class="pjgy-groups">';
		$group_text = array(
			'maintenance' => array( __( 'Maintenance', 'persjay-graveyard' ), __( 'Closed or abandoned plugins: a security and support risk.', 'persjay-graveyard' ) ),
			'clutter'     => array( __( 'Clutter', 'persjay-graveyard' ), __( 'Inactive plugins, extra themes and leftover tables: storage and backup weight.', 'persjay-graveyard' ) ),
		);
		foreach ( $group_text as $key => $text ) {
			$points = (int) $groups[ $key ];
			echo '<div class="pjgy-group pjgy-group-' . esc_attr( $points ? 'hit' : 'clear' ) . '">';
			echo '<div class="pjgy-group-head"><strong>' . esc_html( $text[0] ) . '</strong> <span class="pjgy-points">' . esc_html( $points ? '−' . $points : '0' ) . '</span></div>';
			echo '<div class="pjgy-group-text">' . esc_html( $text[1] ) . '</div></div>';
		}
		echo '</div>';

		if ( empty( $score['issues'] ) ) {
			echo '<p class="pjgy-tidy">' . esc_html__( 'Nothing to bury. Your site is tidy.', 'persjay-graveyard' ) . '</p>';
		} else {
			echo '<ul class="pjgy-issues">';
			foreach ( $score['issues'] as $issue ) {
				echo '<li class="pjgy-' . esc_attr( $issue['level'] ) . '"><span class="pjgy-issue-text">' . esc_html( $issue['text'] ) . '</span>';
				if ( isset( $issue['points'] ) ) {
					echo ' <span class="pjgy-points">−' . esc_html( (string) $issue['points'] ) . '</span>';
					$rule = PJGY_Score::rule_text( $issue );
					if ( ! empty( $issue['capped'] ) ) {
						$rule .= ' ' . __( 'The maximum applies here.', 'persjay-graveyard' );
					}
					echo '<br><small class="description">' . esc_html( $rule ) . '</small>';
				}
				echo '</li>';
			}
			echo '</ul>';
		}

		if ( ! empty( $score['uncounted'] ) ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %d: number of tables */
					_n( '%d table with only weak signs of being left over is listed but costs no points.', '%d tables with only weak signs of being left over are listed but cost no points.', $score['uncounted'], 'persjay-graveyard' ),
					$score['uncounted']
				)
			) . '</p>';
		}
		/* translators: 1: maintenance points, 2: clutter points, 3: score */
		echo '<p class="description">' . esc_html( sprintf( __( 'How it adds up: 100 − %1$d maintenance − %2$d clutter = %3$d.', 'persjay-graveyard' ), $groups['maintenance'], $groups['clutter'], $score['score'] ) ) . '</p>';
		echo '</div>';
	}

	/**
	 * Progress of the WordPress.org checks, with a retry button. Updates itself while open.
	 *
	 * @param array  $scan Scan result.
	 * @param string $tab  Tab to return to after a retry.
	 */
	private static function render_progress( array $scan, $tab ) {
		$p = PJGY_Scanner::progress( $scan );

		echo '<div class="pjgy-card pjgy-progress" id="pjgy-progress" data-pending="' . esc_attr( (string) $p['pending'] ) . '">';
		echo '<h2>' . esc_html__( 'Checks in progress', 'persjay-graveyard' ) . '</h2>';
		echo '<div class="pjgy-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( (string) $p['percent'] ) . '"><span style="width:' . esc_attr( (string) $p['percent'] ) . '%"></span></div>';
		/* translators: 1: plugins checked, 2: plugins in total */
		echo '<p class="pjgy-progress-text">' . esc_html( sprintf( __( 'Checked %1$d of %2$d plugins against WordPress.org.', 'persjay-graveyard' ), $p['done'], $p['total'] ) ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Results below are partial: plugins that are not checked yet show as “Not checked yet” and do not affect the score. Checks continue in the background, and faster while this screen is open.', 'persjay-graveyard' ) . '</p>';
		if ( $p['failed'] > 0 ) {
			/* translators: %d: number of plugins */
			echo '<p class="description">' . esc_html( sprintf( _n( 'WordPress.org did not answer for %d plugin in the last batch. It is retried automatically.', 'WordPress.org did not answer for %d plugins in the last batch. They are retried automatically.', $p['failed'], 'persjay-graveyard' ), $p['failed'] ) ) . '</p>';
		}
		if ( PJGY_Scanner::resume_paused() ) {
			echo '<p class="description">' . esc_html__( 'Background checks paused after reaching their hourly limit.', 'persjay-graveyard' ) . '</p>';
		}
		self::button_form( 'pjgy_retry_lookups', array( 'pjgy_tab' => $tab ), __( 'Check the next batch now', 'persjay-graveyard' ), 'button' );
		echo '</div>';
	}

	/**
	 * Plugins tab.
	 *
	 * @param array $scan Scan result.
	 */
	private static function render_plugins( array $scan ) {
		$order = array(
			'closed'     => 0,
			'abandoned'  => 1,
			'pending'    => 2,
			'vendor'     => 3,
			'unverified' => 3,
			'ok'         => 4,
			'ignored'    => 5,
		);

		$plugins = $scan['plugins'];
		uasort(
			$plugins,
			static function ( $a, $b ) use ( $order ) {
				$ra = $order[ $a['status'] ] * 2 + ( $a['active'] ? 1 : 0 );
				$rb = $order[ $b['status'] ] * 2 + ( $b['active'] ? 1 : 0 );
				return $ra === $rb ? $b['size'] <=> $a['size'] : $ra <=> $rb;
			}
		);

		$labels = array(
			'closed'     => __( 'Closed', 'persjay-graveyard' ),
			'abandoned'  => __( 'Abandoned', 'persjay-graveyard' ),
			'ok'         => __( 'Maintained', 'persjay-graveyard' ),
			'vendor'     => __( 'Premium / vendor', 'persjay-graveyard' ),
			'ignored'    => __( 'Ignored', 'persjay-graveyard' ),
			'unverified' => __( 'Unverified', 'persjay-graveyard' ),
			'pending'    => __( 'Not checked yet', 'persjay-graveyard' ),
		);

		self::intro(
			__( 'Every installed plugin, worst first. Open “Why?” on a row to see the evidence and how sure the status is.', 'persjay-graveyard' ),
			array(
				__( 'Closed means WordPress.org closed the plugin. It gets no more updates, including security fixes.', 'persjay-graveyard' ),
				__( 'Abandoned means no update on WordPress.org for 2 years or more. It is a signal, not a verdict: some small plugins are simply finished.', 'persjay-graveyard' ),
				__( 'Premium and custom plugins are not listed on WordPress.org, so they are not checked.', 'persjay-graveyard' ),
				__( 'Only plugin and theme folder names are sent to the WordPress.org APIs, not your site address. Answers are kept for 7 days.', 'persjay-graveyard' ),
				__( 'Leftovers are matched by name, so some items may belong to a plugin with a similar name.', 'persjay-graveyard' ),
			)
		);

		if ( $scan['pending'] > 0 ) {
			self::render_progress( $scan, 'plugins' );
		}

		echo '<table class="widefat striped pjgy-table"><thead><tr>';
		foreach ( array( __( 'Plugin', 'persjay-graveyard' ), __( 'Status', 'persjay-graveyard' ), __( 'State', 'persjay-graveyard' ), __( 'Last update', 'persjay-graveyard' ), __( 'Size', 'persjay-graveyard' ), __( 'Leftovers (autopsy)', 'persjay-graveyard' ), __( 'Actions', 'persjay-graveyard' ) ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $plugins as $plugin ) {
			echo '<tr>';

			echo '<td><strong>' . esc_html( $plugin['name'] ) . '</strong><br><span class="description">' . esc_html( $plugin['version'] ) . '</span>';
			if ( ! empty( $plugin['required_by'] ) ) {
				/* translators: %s: plugin names */
				echo '<br><span class="pjgy-dep">' . esc_html( sprintf( __( 'Required by %s', 'persjay-graveyard' ), implode( ', ', PJGY_Scanner::plugin_names( $plugin['required_by'], $scan['plugins'] ) ) ) ) . '</span>';
			}
			echo '</td>';

			$explain = PJGY_Explain::plugin( $plugin, $scan['plugins'] );
			echo '<td><span class="pjgy-badge pjgy-badge-' . esc_attr( $plugin['status'] ) . '">' . esc_html( $labels[ $plugin['status'] ] ) . '</span>';
			if ( $plugin['note'] && ! in_array( $plugin['status'], array( 'vendor', 'ignored' ), true ) ) {
				echo '<br><span class="description">' . esc_html( $plugin['note'] ) . '</span>';
			}
			if ( '' !== $explain['action'] ) {
				echo '<div class="pjgy-next' . ( $explain['urgent'] ? ' pjgy-next-urgent' : '' ) . '"><strong>' . esc_html__( 'Next step:', 'persjay-graveyard' ) . '</strong> ' . esc_html( $explain['action'] ) . '</div>';
			}
			if ( $explain['evidence'] || '' !== $explain['certainty'] ) {
				echo '<details class="pjgy-why"><summary>' . esc_html__( 'Why?', 'persjay-graveyard' ) . '</summary>';
				PJGY_Explain::print_evidence( $explain['evidence'] );
				if ( '' !== $explain['certainty'] ) {
					echo '<p><strong>' . esc_html__( 'How sure:', 'persjay-graveyard' ) . '</strong> ' . esc_html( $explain['certainty'] ) . '</p>';
				}
				echo '</details>';
			}
			echo '</td>';

			echo '<td>' . wp_kses( self::state_badge( $plugin['active'] ? ( $plugin['network_active'] ? __( 'Network active', 'persjay-graveyard' ) : __( 'Active', 'persjay-graveyard' ) ) : __( 'Inactive', 'persjay-graveyard' ), (bool) $plugin['active'] ), self::allowed_action_html() ) . '</td>';

			echo '<td>' . ( $plugin['last_updated'] ? esc_html( wp_date( get_option( 'date_format' ), $plugin['last_updated'] ) ) : '&mdash;' ) . '</td>';

			echo '<td>' . esc_html( size_format( $plugin['size'] ) ) . '</td>';

			echo '<td>';
			self::print_autopsy( $plugin['autopsy'], $scan['plugins'] );
			echo '</td>';

			echo '<td>';
			/**
			 * Paid add-ons return buttons or notes for a plugin row (already escaped HTML).
			 *
			 * @param string $html   Existing HTML.
			 * @param array  $plugin Plugin entry from the scan.
			 */
			$actions  = (string) apply_filters( 'pjgy_plugin_actions', '', $plugin );
			$has_data = $plugin['autopsy']['options'] || $plugin['autopsy']['transients'] || $plugin['autopsy']['cron'];
			if ( '' !== $actions ) {
				echo wp_kses( $actions, self::allowed_action_html() );
			} elseif ( $plugin['active'] ) {
				echo '<span class="description">' . esc_html__( 'In use: nothing to clean', 'persjay-graveyard' ) . '</span>';
			} elseif ( ! has_filter( 'pjgy_plugin_actions' ) && $has_data ) {
				echo '<a class="button button-small" href="' . esc_url( self::upgrade_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Clean up (Pro)', 'persjay-graveyard' ) . '</a>';
			} else {
				echo '<span class="description">' . esc_html__( 'Nothing to clean', 'persjay-graveyard' ) . '</span>';
			}
			self::print_row_links( $plugin, $scan['plugins'] );
			if ( in_array( $plugin['status'], array( 'closed', 'abandoned', 'ignored' ), true ) && current_user_can( 'manage_options' ) ) {
				$is_ignored = 'ignored' === $plugin['status'];
				echo '<div class="pjgy-ignore">';
				self::button_form(
					'pjgy_ignore',
					array(
						'type'   => 'plugin',
						'key'    => $plugin['file'],
						'mode'   => $is_ignored ? 'remove' : 'add',
						'pjgy_tab' => 'plugins',
					),
					$is_ignored ? __( 'Stop ignoring', 'persjay-graveyard' ) : __( 'Ignore', 'persjay-graveyard' ),
					'button button-small'
				);
				echo '</div>';
			}
			echo '</td>';

			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Extra buttons under a plugin's actions: inspect its footprint (Pro) and, for an inactive
	 * plugin nothing active depends on, Delete through WordPress's own confirmation screen.
	 *
	 * @param array $plugin  Plugin entry.
	 * @param array $plugins All plugin entries of the scan.
	 */
	private static function print_row_links( array $plugin, array $plugins ) {
		$links = array();

		if ( class_exists( 'PJGY_Footprint' ) && PJGY_Plans::can( 'full_cleanup' ) ) {
			$links[] = '<a class="button button-small" href="' . esc_url( add_query_arg( 'pjgy_plugin', rawurlencode( $plugin['file'] ), self::page_url( 'footprint' ) ) ) . '">' . esc_html__( 'Inspect', 'persjay-graveyard' ) . '</a>';
		}

		$needed = false;
		foreach ( isset( $plugin['required_by'] ) ? (array) $plugin['required_by'] : array() as $file ) {
			if ( ! empty( $plugins[ $file ]['active'] ) ) {
				$needed = true;
			}
		}
		if ( ! $plugin['active'] && ! $needed && 'ignored' !== $plugin['status'] && current_user_can( 'delete_plugins' ) ) {
			// WordPress's own delete flow: it lists the files and asks for confirmation before anything is removed.
			$base    = is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' );
			$url     = wp_nonce_url(
				add_query_arg(
					array(
						'action'        => 'delete-selected',
						'checked[]'     => $plugin['file'],
						'plugin_status' => 'inactive',
					),
					$base
				),
				'bulk-plugins'
			);
			$links[] = '<a class="button button-small" href="' . esc_url( $url ) . '" title="' . esc_attr__( 'Opens the WordPress confirmation screen. Nothing is deleted until you confirm there.', 'persjay-graveyard' ) . '">' . esc_html__( 'Delete…', 'persjay-graveyard' ) . '</a>';
		}

		if ( $links ) {
			echo '<div class="pjgy-row-links">' . wp_kses( implode( ' ', $links ), self::allowed_action_html() ) . '</div>';
		}
	}

	/**
	 * Autopsy cell: a one-line summary that opens into the details.
	 *
	 * @param array $a       Autopsy data.
	 * @param array $plugins Plugin entries of the scan, to name plugins that share tables.
	 */
	private static function print_autopsy( array $a, array $plugins = array() ) {
		$table_bytes = 0;
		foreach ( $a['tables'] as $table ) {
			$table_bytes += $table['bytes'];
		}
		$total = $table_bytes + $a['opt_bytes'] + $a['uploads'];

		if ( ! $a['tables'] && ! $a['options'] && ! $a['transients'] && ! $a['cron'] && ! $a['uploads'] ) {
			echo '<span class="description">' . esc_html__( 'Nothing found', 'persjay-graveyard' ) . '</span>';
			return;
		}

		echo '<details><summary>' . esc_html( size_format( $total ) ) . '</summary><ul class="pjgy-autopsy">';
		if ( $a['tables'] ) {
			echo '<li>' . esc_html(
				sprintf(
					/* translators: 1: number of tables, 2: size */
					_n( '%1$d database table (%2$s)', '%1$d database tables (%2$s)', count( $a['tables'] ), 'persjay-graveyard' ),
					count( $a['tables'] ),
					size_format( $table_bytes )
				)
			) . '</li>';
		}
		if ( $a['options'] ) {
			echo '<li>' . esc_html(
				sprintf(
					/* translators: 1: number of options, 2: size */
					_n( '%1$d saved option (%2$s)', '%1$d saved options (%2$s)', $a['options'], 'persjay-graveyard' ),
					$a['options'],
					size_format( $a['opt_bytes'] )
				)
			) . '</li>';
		}
		if ( $a['transients'] ) {
			/* translators: %d: number of cached values */
			echo '<li>' . esc_html( sprintf( _n( '%d cached value (transient)', '%d cached values (transients)', $a['transients'], 'persjay-graveyard' ), $a['transients'] ) ) . '</li>';
		}
		if ( $a['cron'] ) {
			/* translators: %d: number of scheduled tasks */
			echo '<li>' . esc_html( sprintf( _n( '%d scheduled task', '%d scheduled tasks', $a['cron'], 'persjay-graveyard' ), $a['cron'] ) ) . '</li>';
		}
		if ( $a['uploads'] ) {
			/* translators: %s: size */
			echo '<li>' . esc_html( sprintf( __( 'Upload folder (%s)', 'persjay-graveyard' ), size_format( $a['uploads'] ) ) ) . '</li>';
		}
		if ( ! empty( $a['shared'] ) ) {
			foreach ( $a['shared'] as $table => $files ) {
				/* translators: 1: table name, 2: plugin names */
				echo '<li class="pjgy-shared">' . esc_html( sprintf( __( '%1$s also matches %2$s', 'persjay-graveyard' ), $table, implode( ', ', PJGY_Scanner::plugin_names( $files, $plugins ) ) ) ) . '</li>';
			}
		}
		echo '</ul>';
		echo '<p class="description">' . esc_html__( 'Matched by name, so some items may belong to a plugin with a similar name.', 'persjay-graveyard' ) . '</p>';
		echo '</details>';
	}

	/**
	 * Themes tab.
	 *
	 * @param array $scan Scan result.
	 */
	private static function render_themes( array $scan ) {
		$themes = $scan['themes'];
		uasort(
			$themes,
			static function ( $a, $b ) {
				return $a['active'] === $b['active'] ? $b['size'] <=> $a['size'] : ( $a['active'] ? 1 : -1 );
			}
		);

		self::intro(
			__( 'Inactive themes do not run on your pages, but they take up space, add to backups and can carry outdated code.', 'persjay-graveyard' ),
			array(
				__( 'One inactive theme is kept as a fallback, in case your active theme stops working. It does not count against the score.', 'persjay-graveyard' ),
				__( 'The parent of your active theme, and parents of other installed child themes, are always kept.', 'persjay-graveyard' ),
				__( 'Themes are checked against WordPress.org by folder name. “Not updated in years” means no update for 2 years or more. Premium and custom themes are not listed there, so they are not checked.', 'persjay-graveyard' ),
				__( 'A child theme gets its updates through its parent theme, so the parent’s status is what matters.', 'persjay-graveyard' ),
				__( 'Removed themes are saved to a snapshot first, so they can be restored.', 'persjay-graveyard' ),
			)
		);

		$labels = PJGY_Explain::theme_labels();

		echo '<table class="widefat striped pjgy-table"><thead><tr>';
		foreach ( array( __( 'Theme', 'persjay-graveyard' ), __( 'Status', 'persjay-graveyard' ), __( 'State', 'persjay-graveyard' ), __( 'Last update', 'persjay-graveyard' ), __( 'Size', 'persjay-graveyard' ), __( 'Actions', 'persjay-graveyard' ) ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $themes as $theme ) {
			$status = isset( $theme['status'], $labels[ $theme['status'] ] ) ? $theme['status'] : 'unverified';
			echo '<tr><td><strong>' . esc_html( $theme['name'] ) . '</strong><br><span class="description">' . esc_html( $theme['version'] ) . '</span>';
			if ( ! empty( $theme['parent_name'] ) ) {
				/* translators: %s: parent theme name */
				echo '<br><span class="pjgy-dep">' . esc_html( sprintf( __( 'Child of %s', 'persjay-graveyard' ), $theme['parent_name'] ) ) . '</span>';
			}
			echo '</td>';

			// Scans from before theme checks have no status yet.
			echo '<td>';
			if ( isset( $theme['status'] ) ) {
				$explain   = PJGY_Explain::theme( $theme, $scan['themes'] );
				$badge     = array(
					'ok'         => 'ok',
					'abandoned'  => 'abandoned',
					'vendor'     => 'vendor',
					'child'      => 'vendor',
					'unverified' => 'pending',
				);
				echo '<span class="pjgy-badge pjgy-badge-' . esc_attr( $badge[ $status ] ) . '">' . esc_html( $labels[ $status ] ) . '</span>';
				if ( '' !== $explain['action'] ) {
					echo '<div class="pjgy-next"><strong>' . esc_html__( 'Next step:', 'persjay-graveyard' ) . '</strong> ' . esc_html( $explain['action'] ) . '</div>';
				}
				if ( $explain['evidence'] || '' !== $explain['certainty'] ) {
					echo '<details class="pjgy-why"><summary>' . esc_html__( 'Why?', 'persjay-graveyard' ) . '</summary>';
					PJGY_Explain::print_evidence( $explain['evidence'] );
					if ( '' !== $explain['certainty'] ) {
						echo '<p><strong>' . esc_html__( 'How sure:', 'persjay-graveyard' ) . '</strong> ' . esc_html( $explain['certainty'] ) . '</p>';
					}
					echo '</details>';
				}
			} else {
				echo '<span class="description">' . esc_html__( 'Scan again to check', 'persjay-graveyard' ) . '</span>';
			}
			echo '</td>';

			echo '<td>' . wp_kses( self::state_badge( $theme['active'] ? __( 'In use', 'persjay-graveyard' ) : __( 'Inactive', 'persjay-graveyard' ), (bool) $theme['active'] ), self::allowed_action_html() ) . '</td>';
			echo '<td>' . ( ! empty( $theme['last_updated'] ) ? esc_html( wp_date( get_option( 'date_format' ), (int) $theme['last_updated'] ) ) : '&mdash;' ) . '</td>';
			echo '<td>' . esc_html( size_format( $theme['size'] ) ) . '</td>';

			$actions = (string) apply_filters( 'pjgy_theme_actions', '', $theme );
			echo '<td>';
			if ( '' !== $actions ) {
				echo wp_kses( $actions, self::allowed_action_html() );
			} elseif ( $theme['active'] ) {
				echo '<span class="description">' . esc_html__( 'In use', 'persjay-graveyard' ) . '</span>';
			} elseif ( ! has_filter( 'pjgy_theme_actions' ) ) {
				echo '<a class="button button-small" href="' . esc_url( self::upgrade_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Remove (Pro)', 'persjay-graveyard' ) . '</a>';
			}
			echo '</td></tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Orphaned tables tab.
	 *
	 * @param array $scan Scan result.
	 */
	private static function render_tables( array $scan ) {
		$orphans = $scan['orphans'];

		self::intro(
			__( 'Tables that use this site’s prefix, but that no installed plugin, theme or must-use plugin claims.', 'persjay-graveyard' ),
			array(
				__( 'Matching is by name, so each table gets a confidence level, its likely owner and the evidence behind it. Check before deleting.', 'persjay-graveyard' ),
				__( 'Use “Your decision” to confirm a leftover, or to mark a table as still in use so it leaves this list.', 'persjay-graveyard' ),
				__( 'A restorable snapshot is saved before deletion on every plan. If saving fails, nothing is deleted.', 'persjay-graveyard' ),
				__( 'Table snapshots only cover the selected tables. Keep a full site backup too.', 'persjay-graveyard' ),
			)
		);

		if ( ! $orphans ) {
			echo '<div class="pjgy-card"><p>' . esc_html__( 'No orphaned tables found.', 'persjay-graveyard' ) . '</p></div>';
			self::render_in_use_tables();
			self::render_ignored_tables();
			return;
		}

		$can_delete = current_user_can( PJGY_Cleanup::capability() );

		if ( $can_delete ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="pjgy-tables-form">';
			echo '<input type="hidden" name="action" value="pjgy_delete_tables">';
			wp_nonce_field( 'pjgy_delete_tables' );
			wp_nonce_field( 'pjgy_ignore_tables', 'pjgy_ignore_nonce', false );
		}

		$confidence = array(
			'high'   => __( 'High', 'persjay-graveyard' ),
			'medium' => __( 'Medium', 'persjay-graveyard' ),
			'low'    => __( 'Low', 'persjay-graveyard' ),
		);
		$sources = array(
			'former'    => __( 'Removed plugin', 'persjay-graveyard' ),
			'known'     => __( 'Known plugin, not installed', 'persjay-graveyard' ),
			'resembles' => __( 'Similar installed plugin', 'persjay-graveyard' ),
		);
		$plugins = get_plugins();

		echo '<table class="widefat striped pjgy-table pjgy-findings"><thead><tr>';
		if ( $can_delete ) {
			echo '<td class="check-column"></td>';
		}
		foreach ( array( __( 'Table', 'persjay-graveyard' ), __( 'Confidence', 'persjay-graveyard' ), __( 'Suspected owner', 'persjay-graveyard' ), __( 'Evidence and next step', 'persjay-graveyard' ), __( 'Your decision', 'persjay-graveyard' ) ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $orphans as $orphan ) {
			$level = isset( $confidence[ $orphan['confidence'] ] ) ? $orphan['confidence'] : 'medium';
			echo '<tr>';
			if ( $can_delete ) {
				echo '<th scope="row" class="check-column"><input type="checkbox" name="pjgy_tables[]" class="pjgy-table-check" data-confidence="' . esc_attr( $level ) . '" value="' . esc_attr( $orphan['name'] ) . '"></th>';
			}
			echo '<td><code>' . esc_html( $orphan['name'] ) . '</code><br><span class="description">' . esc_html(
				sprintf(
					/* translators: 1: number of rows, 2: size */
					_n( '%1$s row, %2$s', '%1$s rows, %2$s', (int) $orphan['rows'], 'persjay-graveyard' ),
					number_format_i18n( $orphan['rows'] ),
					size_format( $orphan['bytes'] )
				)
			) . '</span></td>';

			echo '<td><span class="pjgy-badge pjgy-conf-' . esc_attr( $level ) . '">' . esc_html( $confidence[ $level ] ) . '</span>';
			if ( ! empty( $orphan['marked'] ) ) {
				echo '<br><span class="pjgy-dep">' . esc_html__( 'Confirmed by you', 'persjay-graveyard' ) . '</span>';
			}
			echo '<br><small class="description">' . esc_html( isset( $orphan['uncertainty'] ) ? $orphan['uncertainty'] : $orphan['reason'] ) . '</small></td>';

			echo '<td>';
			if ( ! empty( $orphan['owner'] ) ) {
				echo '<strong>' . esc_html( $orphan['owner'] ) . '</strong>';
				if ( isset( $sources[ $orphan['owner_source'] ] ) ) {
					echo '<br><small class="description">' . esc_html( $sources[ $orphan['owner_source'] ] ) . '</small>';
				}
			} else {
				echo '<span class="description">' . esc_html__( 'Unknown', 'persjay-graveyard' ) . '</span>';
			}
			echo '</td>';

			echo '<td>';
			if ( ! empty( $orphan['action'] ) ) {
				echo '<div class="pjgy-next"><strong>' . esc_html__( 'Next step:', 'persjay-graveyard' ) . '</strong> ' . esc_html( $orphan['action'] ) . '</div>';
			}
			if ( ! empty( $orphan['evidence'] ) ) {
				echo '<details class="pjgy-why"><summary>' . esc_html__( 'Evidence', 'persjay-graveyard' ) . '</summary>';
				PJGY_Explain::print_evidence( $orphan['evidence'] );
				echo '</details>';
			} else {
				echo '<span class="description">' . esc_html( $orphan['reason'] ) . '</span>';
			}
			echo '</td>';

			echo '<td>';
			$current = ! empty( $orphan['marked'] ) ? 'leftover' : '';
			echo '<label class="screen-reader-text" for="pjgy-owner-' . esc_attr( md5( $orphan['name'] ) ) . '">' . esc_html__( 'Ownership', 'persjay-graveyard' ) . '</label>';
			echo '<select class="pjgy-owner" id="pjgy-owner-' . esc_attr( md5( $orphan['name'] ) ) . '" name="pjgy_owner[' . esc_attr( $orphan['name'] ) . ']"' . disabled( $can_delete, false, false ) . '>';
			echo '<option value=""' . selected( $current, '', false ) . '>' . esc_html__( 'Not sure (automatic)', 'persjay-graveyard' ) . '</option>';
			echo '<option value="leftover"' . selected( $current, 'leftover', false ) . '>' . esc_html__( 'Confirmed leftover', 'persjay-graveyard' ) . '</option>';
			echo '<optgroup label="' . esc_attr__( 'Still in use by', 'persjay-graveyard' ) . '">';
			echo '<option value="in_use:other">' . esc_html__( 'Another application or custom code', 'persjay-graveyard' ) . '</option>';
			foreach ( $plugins as $file => $data ) {
				echo '<option value="' . esc_attr( 'in_use:' . $file ) . '">' . esc_html( $data['Name'] ) . '</option>';
			}
			echo '</optgroup></select>';
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		if ( $can_delete ) {
			wp_nonce_field( 'pjgy_mark_tables', 'pjgy_mark_nonce', false );
			echo '<p class="pjgy-actions">';
			echo '<button type="submit" name="action" value="pjgy_mark_tables" class="button" id="pjgy-mark">' . esc_html__( 'Save decisions', 'persjay-graveyard' ) . '</button> ';
			echo '<span class="description">' . esc_html__( 'Tables marked as in use leave this list and stop counting towards the score. Confirmed leftovers count as high confidence.', 'persjay-graveyard' ) . '</span>';
			echo '</p>';
			echo '<p class="pjgy-actions">';
			echo '<button type="button" class="button" id="pjgy-select-high">' . esc_html__( 'Select high confidence', 'persjay-graveyard' ) . '</button> ';
			echo '<label for="pjgy-confirm">' . esc_html__( 'Type DELETE to confirm:', 'persjay-graveyard' ) . '</label> ';
			echo '<input type="text" id="pjgy-confirm" name="pjgy_confirm" autocomplete="off" size="10"> ';
			echo '<button type="submit" class="button button-primary" id="pjgy-delete" disabled>' . esc_html__( 'Delete selected tables', 'persjay-graveyard' ) . '</button> ';
			echo '<button type="submit" name="action" value="pjgy_ignore_tables" class="button" id="pjgy-ignore" disabled>' . esc_html__( 'Ignore selected tables', 'persjay-graveyard' ) . '</button>';
			echo '</p>';
			echo '<p class="pjgy-safety">' . esc_html__( 'A snapshot is saved first. If it cannot be saved, nothing is deleted.', 'persjay-graveyard' ) . '</p>';
			echo '</form>';
		} else {
			echo '<p class="description">' . esc_html__( 'Only a network administrator can delete tables or record decisions about them on a multisite network.', 'persjay-graveyard' ) . '</p>';
		}

		self::render_in_use_tables();
		self::render_ignored_tables();
	}

	/**
	 * Tables the owner marked as still in use, with a way to hand them back to automatic detection.
	 */
	private static function render_in_use_tables() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$existing = wp_list_pluck( PJGY_Scanner::all_tables(), 'name' );
		$rows     = array();
		foreach ( PJGY_Scanner::ownership() as $table => $mark ) {
			if ( 'in_use' === $mark['state'] && in_array( $table, $existing, true ) ) {
				$rows[ $table ] = $mark;
			}
		}
		if ( ! $rows ) {
			return;
		}

		echo '<div class="pjgy-card"><h2>' . esc_html__( 'Tables you marked as in use', 'persjay-graveyard' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'These are never listed as leftovers or offered for deletion.', 'persjay-graveyard' ) . '</p><ul class="pjgy-autopsy">';
		foreach ( $rows as $table => $mark ) {
			echo '<li><code>' . esc_html( $table ) . '</code> ';
			/* translators: %s: owner name */
			echo esc_html( sprintf( __( 'used by %s', 'persjay-graveyard' ), PJGY_Scanner::owner_label( $mark['owner'] ) ) ) . ' ';
			self::button_form( 'pjgy_unmark_table', array( 'table' => $table ), __( 'Check automatically again', 'persjay-graveyard' ), 'button button-small' );
			echo '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Lists tables the owner chose to ignore, with a way to bring them back.
	 */
	private static function render_ignored_tables() {
		$ignored = PJGY_Scanner::ignored( 'table' );
		if ( ! $ignored || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<div class="pjgy-card"><h2>' . esc_html__( 'Ignored tables', 'persjay-graveyard' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'These tables are hidden from the list above and never selected for deletion.', 'persjay-graveyard' ) . '</p><ul class="pjgy-autopsy">';
		foreach ( $ignored as $name ) {
			echo '<li><code>' . esc_html( $name ) . '</code> ';
			self::button_form(
				'pjgy_ignore',
				array(
					'type'   => 'table',
					'key'    => $name,
					'mode'   => 'remove',
					'pjgy_tab' => 'tables',
				),
				__( 'Stop ignoring', 'persjay-graveyard' ),
				'button button-small'
			);
			echo '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * A "this is a paid feature" card.
	 *
	 * @param string $title Heading.
	 * @param string $text  Explanation.
	 */
	private static function render_locked( $title, $text ) {
		echo '<div class="pjgy-card pjgy-locked">';
		echo '<h2>' . esc_html( $title ) . '</h2>';
		echo '<p>' . esc_html( $text ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( self::upgrade_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'See Pro', 'persjay-graveyard' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Renders recovery snapshots on every plan.
	 */
	private static function render_snapshots() {
		PJGY_Snapshots::render();
	}
}
