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
				'confirm' => __( 'Delete the selected tables? A snapshot must be saved first and will be available in Snapshots for recovery.', 'persjay-graveyard' ),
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
				/* translators: %d: number of tables */
				_n( 'Deleted %d table.', 'Deleted %d tables.', count( $result['deleted'] ), 'persjay-graveyard' ),
				count( $result['deleted'] )
			);
			if ( $result['snapshot'] ) {
				$msg .= ' ' . __( 'A snapshot was saved first, so you can restore them.', 'persjay-graveyard' );
			}
			if ( $result['skipped'] ) {
				$msg .= ' ' . sprintf(
					/* translators: %s: table names */
					__( 'Skipped: %s.', 'persjay-graveyard' ),
					implode( ', ', $result['skipped'] )
				);
			}
			self::flash( 'success', $msg );

			// Refresh the saved scan so the screens match reality.
			PJGY_Scanner::run();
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
		self::hero( $scan, $actions );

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
		echo '<p class="description">' . esc_html__( 'To check plugin status, plugin folder names (nothing else) are sent to the WordPress.org plugin API. Results are cached for 7 days.', 'persjay-graveyard' ) . '</p>';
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
		echo '</div>';

		echo '<div class="pjgy-card">';
		echo '<h2>' . esc_html__( 'What needs attention', 'persjay-graveyard' ) . '</h2>';
		if ( empty( $score['issues'] ) ) {
			echo '<p class="pjgy-tidy">' . esc_html__( 'Nothing to bury. Your site is tidy.', 'persjay-graveyard' ) . '</p>';
		} else {
			echo '<ul class="pjgy-issues">';
			foreach ( $score['issues'] as $issue ) {
				echo '<li class="pjgy-' . esc_attr( $issue['level'] ) . '">' . esc_html( $issue['text'] ) . '</li>';
			}
			echo '</ul>';
		}
		if ( $scan['pending'] > 0 ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %d: number of plugins */
					_n( '%d plugin has not been checked against WordPress.org yet. It finishes automatically in the background.', '%d plugins have not been checked against WordPress.org yet. They finish automatically in the background.', $scan['pending'], 'persjay-graveyard' ),
					$scan['pending']
				)
			) . '</p>';
		}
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

		echo '<p class="description">' . esc_html__( 'Abandoned means no update on WordPress.org for 2 years or more. It is a signal, not a verdict: some small plugins are simply finished.', 'persjay-graveyard' ) . '</p>';

		echo '<table class="widefat striped pjgy-table"><thead><tr>';
		foreach ( array( __( 'Plugin', 'persjay-graveyard' ), __( 'Status', 'persjay-graveyard' ), __( 'State', 'persjay-graveyard' ), __( 'Last update', 'persjay-graveyard' ), __( 'Size', 'persjay-graveyard' ), __( 'Leftovers (autopsy)', 'persjay-graveyard' ), __( 'Actions', 'persjay-graveyard' ) ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $plugins as $plugin ) {
			echo '<tr>';

			echo '<td><strong>' . esc_html( $plugin['name'] ) . '</strong><br><span class="description">' . esc_html( $plugin['version'] ) . '</span></td>';

			echo '<td><span class="pjgy-badge pjgy-badge-' . esc_attr( $plugin['status'] ) . '">' . esc_html( $labels[ $plugin['status'] ] ) . '</span>';
			if ( 'closed' === $plugin['status'] && ( $plugin['closed_date'] || $plugin['closed_reason'] ) ) {
				echo '<br><span class="description">' . esc_html( trim( $plugin['closed_date'] . ' ' . $plugin['closed_reason'] ) ) . '</span>';
			}
			if ( $plugin['note'] ) {
				echo '<br><span class="description">' . esc_html( $plugin['note'] ) . '</span>';
			}
			echo '</td>';

			echo '<td>' . wp_kses( self::state_badge( $plugin['active'] ? ( $plugin['network_active'] ? __( 'Network active', 'persjay-graveyard' ) : __( 'Active', 'persjay-graveyard' ) ) : __( 'Inactive', 'persjay-graveyard' ), (bool) $plugin['active'] ), self::allowed_action_html() ) . '</td>';

			echo '<td>' . ( $plugin['last_updated'] ? esc_html( wp_date( get_option( 'date_format' ), $plugin['last_updated'] ) ) : '&mdash;' ) . '</td>';

			echo '<td>' . esc_html( size_format( $plugin['size'] ) ) . '</td>';

			echo '<td>';
			self::print_autopsy( $plugin['autopsy'] );
			echo '</td>';

			echo '<td>';
			/**
			 * Paid add-ons return buttons or notes for a plugin row (already escaped HTML).
			 *
			 * @param string $html   Existing HTML.
			 * @param array  $plugin Plugin entry from the scan.
			 */
			$actions = (string) apply_filters( 'pjgy_plugin_actions', '', $plugin );
			if ( '' !== $actions ) {
				echo wp_kses( $actions, self::allowed_action_html() );
			} elseif ( ! has_filter( 'pjgy_plugin_actions' ) && ! $plugin['active'] && ( $plugin['autopsy']['options'] || $plugin['autopsy']['cron'] ) ) {
				echo '<a href="' . esc_url( self::upgrade_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Clean up (Pro)', 'persjay-graveyard' ) . '</a>';
			}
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
	 * Autopsy cell: a one-line summary that opens into the details.
	 *
	 * @param array $a Autopsy data.
	 */
	private static function print_autopsy( array $a ) {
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
		echo '</ul></details>';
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

		echo '<p class="description">' . esc_html__( 'Inactive themes do not run on your pages, but they take up space, bulk up backups and can carry outdated code. Persjay Graveyard keeps a fallback theme installed so you have a backup if your active theme stops working.', 'persjay-graveyard' ) . '</p>';

		echo '<table class="widefat striped pjgy-table"><thead><tr>';
		foreach ( array( __( 'Theme', 'persjay-graveyard' ), __( 'State', 'persjay-graveyard' ), __( 'Size', 'persjay-graveyard' ), __( 'Actions', 'persjay-graveyard' ) ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $themes as $theme ) {
			echo '<tr><td><strong>' . esc_html( $theme['name'] ) . '</strong><br><span class="description">' . esc_html( $theme['version'] ) . '</span></td>';
			echo '<td>' . wp_kses( self::state_badge( $theme['active'] ? __( 'In use', 'persjay-graveyard' ) : __( 'Inactive', 'persjay-graveyard' ), (bool) $theme['active'] ), self::allowed_action_html() ) . '</td>';
			echo '<td>' . esc_html( size_format( $theme['size'] ) ) . '</td>';
			$actions = (string) apply_filters( 'pjgy_theme_actions', '', $theme );
			if ( '' !== $actions ) {
				echo '<td>' . wp_kses( $actions, self::allowed_action_html() ) . '</td>';
			} elseif ( ! has_filter( 'pjgy_theme_actions' ) && ! $theme['active'] ) {
				echo '<td><a href="' . esc_url( self::upgrade_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Remove (Pro)', 'persjay-graveyard' ) . '</a></td>';
			} else {
				echo '<td></td>';
			}
			echo '</tr>';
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

		echo '<p>' . esc_html__( 'These tables use this site\'s prefix but no installed plugin, theme or must-use plugin accounts for them. The match is based on names, so check each one before deleting.', 'persjay-graveyard' ) . '</p>';

		if ( ! $orphans ) {
			echo '<div class="pjgy-card"><p>' . esc_html__( 'No orphaned tables found.', 'persjay-graveyard' ) . '</p></div>';
			self::render_ignored_tables();
			return;
		}

		$can_delete = current_user_can( PJGY_Cleanup::capability() );
		echo '<div class="notice notice-info inline pjgy-notice"><p>' . esc_html__( 'A restorable table snapshot is saved before deletion on every plan. If saving fails, nothing is deleted. Keep a full site backup too: table snapshots only cover the selected tables.', 'persjay-graveyard' ) . '</p></div>';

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

		echo '<table class="widefat striped pjgy-table"><thead><tr>';
		if ( $can_delete ) {
			echo '<td class="check-column"></td>';
		}
		foreach ( array( __( 'Table', 'persjay-graveyard' ), __( 'Rows', 'persjay-graveyard' ), __( 'Size', 'persjay-graveyard' ), __( 'Confidence', 'persjay-graveyard' ), __( 'Why it is listed', 'persjay-graveyard' ) ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $orphans as $orphan ) {
			echo '<tr>';
			if ( $can_delete ) {
				echo '<th scope="row" class="check-column"><input type="checkbox" name="pjgy_tables[]" class="pjgy-table-check" data-confidence="' . esc_attr( $orphan['confidence'] ) . '" value="' . esc_attr( $orphan['name'] ) . '"></th>';
			}
			echo '<td><code>' . esc_html( $orphan['name'] ) . '</code></td>';
			echo '<td>' . esc_html( number_format_i18n( $orphan['rows'] ) ) . '</td>';
			echo '<td>' . esc_html( size_format( $orphan['bytes'] ) ) . '</td>';
			echo '<td><span class="pjgy-badge pjgy-conf-' . esc_attr( $orphan['confidence'] ) . '">' . esc_html( $confidence[ $orphan['confidence'] ] ) . '</span></td>';
			echo '<td>' . esc_html( $orphan['reason'] ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		if ( $can_delete ) {
			echo '<p class="pjgy-actions">';
			echo '<button type="button" class="button" id="pjgy-select-high">' . esc_html__( 'Select high confidence', 'persjay-graveyard' ) . '</button> ';
			echo '<label for="pjgy-confirm">' . esc_html__( 'Type DELETE to confirm:', 'persjay-graveyard' ) . '</label> ';
			echo '<input type="text" id="pjgy-confirm" name="pjgy_confirm" autocomplete="off" size="10"> ';
			echo '<button type="submit" class="button button-primary" id="pjgy-delete" disabled>' . esc_html__( 'Delete selected tables', 'persjay-graveyard' ) . '</button> ';
			echo '<button type="submit" name="action" value="pjgy_ignore_tables" class="button" id="pjgy-ignore" disabled>' . esc_html__( 'Ignore selected tables', 'persjay-graveyard' ) . '</button>';
			echo '</p>';
			echo '</form>';
		} else {
			echo '<p class="description">' . esc_html__( 'Only a network administrator can delete tables on a multisite network.', 'persjay-graveyard' ) . '</p>';
		}

		self::render_ignored_tables();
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
