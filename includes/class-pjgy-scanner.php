<?php
/**
 * Scan engine: installed plugins, themes and orphaned database tables.
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Collects everything the admin screens show. Read-only: nothing here changes the site.
 */
final class PJGY_Scanner {

	const OPTION        = 'pjgy_last_scan';
	const API_URL       = 'https://api.wordpress.org/plugins/info/1.2/';
	const THEME_API_URL = 'https://api.wordpress.org/themes/info/1.2/';
	const THEME_LOOKUP_CAP = 10; // New theme lookups per scan.

	/** Plugins whose main file name differs from their WordPress.org slug. */
	const WPORG_SLUGS = array(
		'hello.php' => 'hello-dolly',
	);
	const IGNORE_OPTION = 'pjgy_ignored';
	const RESUME_HOOK   = 'pjgy_resume_lookups';
	const RESUME_MAX    = 20;     // Background passes per hour, a safety stop.
	const LOOKUP_CAP    = 12;     // New WordPress.org lookups per scan, to keep a scan fast.
	const CACHE_SECONDS = 604800; // 7 days.

	/**
	 * True during a refresh: no WordPress.org requests are made, and a plugin or theme whose cached
	 * answer has expired keeps what the last scan found until the next full scan.
	 *
	 * @var bool
	 */
	private static $offline = false;

	/**
	 * The scan a refresh falls back on.
	 *
	 * @var array|null
	 */
	private static $previous = null;
	const OWNERSHIP_OPTION = 'pjgy_ownership';
	const KNOWN_OPTION     = 'pjgy_known_plugins';
	const KNOWN_MAX        = 300;
	const RECENT_WRITE     = 604800; // A table written to within 7 days may still be in use.

	/** @var array[]|null Table list cached for the current request. */
	private static $tables_cache = null;

	/** Words too generic to identify a plugin by their own. */
	const GENERIC_WORDS = array( 'wp', 'wordpress', 'plugin', 'plugins', 'the', 'easy', 'simple', 'contact', 'form', 'forms', 'seo', 'social', 'custom', 'pro', 'lite', 'free', 'by', 'for', 'and', 'my', 'smart', 'super', 'ultimate', 'advanced', 'woo' );

	/** Table-name prefixes of well-known plugins whose slug does not match their tables. */
	const TABLE_ALIASES = array(
		'woocommerce'               => array( 'wc', 'woocommerce', 'actionscheduler' ),
		'wordpress-seo'             => array( 'yoast' ),
		'wordpress-seo-premium'     => array( 'yoast' ),
		'elementor'                 => array( 'e' ),
		'elementor-pro'             => array( 'e' ),
		'wp-statistics'             => array( 'statistics' ),
		'wp-super-cache'            => array( 'wpsc' ),
		'litespeed-cache'           => array( 'litespeed' ),
		'redirection'               => array( 'redirection' ),
		'all-in-one-seo-pack'       => array( 'aioseo' ),
		'updraftplus'               => array( 'updraft' ),
		'really-simple-ssl'         => array( 'rsssl' ),
		// Wordfence names most tables with no separator after "wf" (wfconfig, wfhits); "wf*" matches those.
		'wordfence'                 => array( 'wf', 'wf*', 'wfls' ),
		'wordfence-login-security'  => array( 'wfls' ),
		'ninja-forms'               => array( 'nf3' ),
		'wp-mail-smtp'              => array( 'wpmailsmtp' ),
		'the-events-calendar'       => array( 'tec' ),
		'learndash'                 => array( 'learndash' ),
		'buddypress'                => array( 'bp' ),
		'bbpress'                   => array( 'bbp' ),
		'seo-by-rank-math'          => array( 'rank_math' ),
		'seo-by-rank-math-pro'      => array( 'rank_math' ),
		'google-analytics-for-wordpress' => array( 'monsterinsights' ),
		'amazon-s3-and-cloudfront'  => array( 'as3cf' ),
		'amazon-s3-and-cloudfront-pro' => array( 'as3cf' ),
		'translatepress-multilingual' => array( 'trp' ),
		'translatepress-personal'   => array( 'trp' ),
		'translatepress-business'   => array( 'trp' ),
		'translatepress-developer'  => array( 'trp' ),
		'forminator'                => array( 'frmt' ),
		'wp-smush-pro'              => array( 'smush' ),
		'wp-smushit'                => array( 'smush' ),
		'unlimited-elements-for-elementor' => array( 'addonlibrary', 'unlimited_elements' ),
		'wpmu-dev-seo'              => array( 'smartcrawl' ),
		'wp-defender'               => array( 'defender', 'wd' ),
		'wp-hummingbird'            => array( 'hummingbird' ),
		'wpforms-lite'              => array( 'wpforms' ),
		'jetpack'                   => array( 'jetpack' ),
		'groups'                    => array( 'groups' ),
		'affiliate-wp'              => array( 'affiliate_wp', 'affwp' ),
		'woocommerce-subscriptions' => array( 'wcs' ),
		'gravityforms'              => array( 'gf', 'rg' ),
		'sitepress-multilingual-cms' => array( 'icl', 'wpml' ),
		'wpml-string-translation'   => array( 'icl' ),
		'memberpress'               => array( 'mepr' ),
		'better-wp-security'        => array( 'itsec' ),
		'ithemes-security-pro'      => array( 'itsec' ),
		'ameliabooking'             => array( 'amelia' ),
		'fluent-crm'                => array( 'fc' ),
		'fluentcampaign-pro'        => array( 'fc' ),
		'fluentform'                => array( 'fluentform' ),
		'mailpoet'                  => array( 'mailpoet' ),
		'broken-link-checker'       => array( 'blc' ),
		'lifterlms'                 => array( 'lifterlms' ),
		'tutor'                     => array( 'tutor' ),
		'wp-rocket'                 => array( 'wpr' ),
		'formidable'                => array( 'frm' ),
		'easy-digital-downloads'    => array( 'edd' ),
		'ewww-image-optimizer'      => array( 'ewwwio' ),
		'wp-security-audit-log'     => array( 'wsal' ),
		'contact-form-cfdb7'        => array( 'db7' ),
		'paid-member-subscriptions' => array( 'pms' ),
	);

	/** Display names for the plugins in TABLE_ALIASES, used to name the likely owner of a leftover table. */
	const KNOWN_NAMES = array(
		'woocommerce'                    => 'WooCommerce',
		'wordpress-seo'                  => 'Yoast SEO',
		'elementor'                      => 'Elementor',
		'wp-statistics'                  => 'WP Statistics',
		'wp-super-cache'                 => 'WP Super Cache',
		'litespeed-cache'                => 'LiteSpeed Cache',
		'redirection'                    => 'Redirection',
		'all-in-one-seo-pack'            => 'All in One SEO',
		'updraftplus'                    => 'UpdraftPlus',
		'really-simple-ssl'              => 'Really Simple Security',
		'wordfence'                      => 'Wordfence',
		'ninja-forms'                    => 'Ninja Forms',
		'wp-mail-smtp'                   => 'WP Mail SMTP',
		'the-events-calendar'            => 'The Events Calendar',
		'learndash'                      => 'LearnDash',
		'buddypress'                     => 'BuddyPress',
		'bbpress'                        => 'bbPress',
		'seo-by-rank-math'               => 'Rank Math SEO',
		'google-analytics-for-wordpress' => 'MonsterInsights',
		'amazon-s3-and-cloudfront'       => 'WP Offload Media',
		'translatepress-multilingual'    => 'TranslatePress',
		'forminator'                     => 'Forminator',
		'wp-smushit'                     => 'Smush',
		'unlimited-elements-for-elementor' => 'Unlimited Elements for Elementor',
		'wpmu-dev-seo'                   => 'SmartCrawl',
		'wp-defender'                    => 'Defender',
		'wp-hummingbird'                 => 'Hummingbird',
		'wpforms-lite'                   => 'WPForms',
		'jetpack'                        => 'Jetpack',
		'groups'                         => 'Groups',
		'affiliate-wp'                   => 'AffiliateWP',
		'woocommerce-subscriptions'      => 'WooCommerce Subscriptions',
		'wordfence-login-security'       => 'Wordfence Login Security',
		'gravityforms'                   => 'Gravity Forms',
		'sitepress-multilingual-cms'     => 'WPML',
		'wpml-string-translation'        => 'WPML String Translation',
		'memberpress'                    => 'MemberPress',
		'better-wp-security'             => 'Solid Security',
		'ithemes-security-pro'           => 'Solid Security Pro',
		'ameliabooking'                  => 'Amelia',
		'fluent-crm'                     => 'FluentCRM',
		'fluentcampaign-pro'             => 'FluentCRM Pro',
		'fluentform'                     => 'Fluent Forms',
		'mailpoet'                       => 'MailPoet',
		'broken-link-checker'            => 'Broken Link Checker',
		'lifterlms'                      => 'LifterLMS',
		'tutor'                          => 'Tutor LMS',
		'wp-rocket'                      => 'WP Rocket',
		'formidable'                     => 'Formidable Forms',
		'easy-digital-downloads'         => 'Easy Digital Downloads',
		'ewww-image-optimizer'           => 'EWWW Image Optimizer',
		'wp-security-audit-log'          => 'WP Activity Log',
		'contact-form-cfdb7'             => 'Contact Form 7 Database Addon',
		'paid-member-subscriptions'      => 'Paid Member Subscriptions',
	);

	/** Core table names (without prefix). */
	const CORE_TABLES = array(
		'commentmeta', 'comments', 'links', 'options', 'postmeta', 'posts', 'term_relationships',
		'term_taxonomy', 'termmeta', 'terms', 'usermeta', 'users',
		'blogs', 'blogmeta', 'blog_versions', 'registration_log', 'signups', 'site', 'sitemeta',
	);

	/**
	 * Items the site owner chose to ignore.
	 *
	 * @param string $type plugin|table.
	 * @return string[]
	 */
	public static function ignored( $type ) {
		$all = get_option( self::IGNORE_OPTION, array() );
		return is_array( $all ) && isset( $all[ $type ] ) && is_array( $all[ $type ] ) ? array_values( $all[ $type ] ) : array();
	}

	/**
	 * Adds or removes an item from the ignore list.
	 *
	 * @param string $type plugin|table.
	 * @param string $key  Plugin file or table name.
	 * @param bool   $on   True to ignore, false to stop ignoring.
	 */
	public static function set_ignored( $type, $key, $on ) {
		$all = get_option( self::IGNORE_OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$cur = isset( $all[ $type ] ) && is_array( $all[ $type ] ) ? $all[ $type ] : array();
		$cur = $on ? array_merge( $cur, array( $key ) ) : array_diff( $cur, array( $key ) );

		$all[ $type ] = array_values( array_unique( $cur ) );
		update_option( self::IGNORE_OPTION, $all, false );
	}

	/**
	 * Ownership the site owner set by hand for leftover tables.
	 *
	 * @return array table => { state: in_use|leftover, owner: string, time: int, user: int }
	 */
	public static function ownership() {
		$all = get_option( self::OWNERSHIP_OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * Marks a table as in use, as a confirmed leftover, or back to automatic detection.
	 *
	 * @param string $table Table name.
	 * @param string $state in_use|leftover|'' (automatic).
	 * @param string $owner Plugin file, "other", or empty.
	 */
	public static function set_ownership( $table, $state, $owner = '' ) {
		$all = self::ownership();
		if ( '' === $state ) {
			unset( $all[ $table ] );
		} else {
			$all[ $table ] = array(
				'state' => 'in_use' === $state ? 'in_use' : 'leftover',
				'owner' => (string) $owner,
				'time'  => time(),
				'user'  => get_current_user_id(),
			);
		}
		update_option( self::OWNERSHIP_OPTION, $all, false );
	}

	/**
	 * Readable name of the owner the site owner chose for a table.
	 *
	 * @param string $owner Plugin file or "other".
	 * @return string
	 */
	public static function owner_label( $owner ) {
		if ( 'other' === $owner || '' === $owner ) {
			return __( 'Another application or custom code', 'persjay-graveyard' );
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		return isset( $plugins[ $owner ]['Name'] ) ? $plugins[ $owner ]['Name'] : $owner;
	}

	/**
	 * Plugins seen on this site in earlier scans, including ones removed since.
	 *
	 * @return array slug => { name, tokens, seen, gone }
	 */
	public static function known_plugins() {
		$known = get_option( self::KNOWN_OPTION, array() );
		return is_array( $known ) ? $known : array();
	}

	/**
	 * Remembers the installed plugins, so tables they leave behind can later be traced back to them.
	 *
	 * @param array $installed get_plugins() result.
	 */
	private static function remember_plugins( array $installed ) {
		$known = self::known_plugins();
		$now   = time();
		$here  = array();

		foreach ( $installed as $file => $data ) {
			if ( defined( 'PJGY_FILE' ) && plugin_basename( PJGY_FILE ) === $file ) {
				continue;
			}
			$slug          = self::slug_from_file( $file );
			$here[ $slug ] = true;
			$known[ $slug ] = array(
				'name'   => wp_strip_all_tags( (string) $data['Name'] ),
				'tokens' => self::tokens_for( $slug, $data ),
				'seen'   => $now,
				'gone'   => 0,
			);
		}
		foreach ( $known as $slug => $entry ) {
			if ( ! isset( $here[ $slug ] ) && empty( $entry['gone'] ) ) {
				$known[ $slug ]['gone'] = $now;
			}
		}

		if ( count( $known ) > self::KNOWN_MAX ) {
			uasort(
				$known,
				static function ( $a, $b ) {
					return (int) $b['seen'] <=> (int) $a['seen'];
				}
			);
			$known = array_slice( $known, 0, self::KNOWN_MAX, true );
		}

		update_option( self::KNOWN_OPTION, $known, false );
	}

	/**
	 * Registers the background pass that finishes WordPress.org lookups.
	 */
	public static function init() {
		add_action( self::RESUME_HOOK, array( __CLASS__, 'resume' ) );
	}

	/**
	 * Background pass: finishes the WordPress.org checks a scan could not fit in.
	 */
	public static function resume() {
		$last = self::last();
		if ( ! $last ) {
			self::run();
			return;
		}
		if ( ! empty( $last['pending'] ) ) {
			self::finish_pending();
		}
	}

	/**
	 * Lets the next background pass run even after the hourly safety stop was reached.
	 */
	public static function reset_resume_limit() {
		delete_transient( 'pjgy_resume_passes' );
	}

	/**
	 * Whether background checks stopped at the hourly safety limit.
	 *
	 * @return bool
	 */
	public static function resume_paused() {
		return (int) get_transient( 'pjgy_resume_passes' ) >= self::RESUME_MAX && ! wp_next_scheduled( self::RESUME_HOOK );
	}

	/**
	 * Checks the plugins that are still waiting for a WordPress.org lookup, without rescanning
	 * everything else, and saves the updated scan.
	 *
	 * @return array|null The updated scan, or null before the first scan.
	 */
	public static function finish_pending() {
		$before = self::last();
		if ( ! $before ) {
			return null;
		}
		if ( empty( $before['pending'] ) ) {
			return $before;
		}

		// One pass at a time, whether it comes from cron or the progress check on screen.
		if ( get_transient( 'pjgy_lookup_lock' ) ) {
			return $before;
		}
		set_transient( 'pjgy_lookup_lock', 1, 60 );

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed = get_plugins();
		$scan      = $before;
		$lookups   = 0;
		$failed    = 0;

		foreach ( $scan['plugins'] as $file => $entry ) {
			if ( 'pending' !== $entry['status'] ) {
				continue;
			}
			if ( ! isset( $installed[ $file ] ) ) {
				unset( $scan['plugins'][ $file ] );
				continue;
			}
			$data = $installed[ $file ];
			$info = self::lookup( self::wporg_slug( $file ), $lookups, $failed );
			if ( null !== $info ) {
				$entry['note']               = '';
				$scan['plugins'][ $file ] = self::apply_lookup( $entry, $info, $data['Name'], isset( $data['AuthorName'] ) ? $data['AuthorName'] : $data['Author'] );
			}
		}

		$scan['pending']       = self::count_pending( $scan['plugins'] );
		$scan['lookup_failed'] = $failed;
		$scan['last_pass']     = time();
		$scan['score']         = PJGY_Score::calculate( $scan );

		update_option( self::OPTION, $scan, false );
		delete_transient( 'pjgy_lookup_lock' );

		self::schedule_resume( $scan['pending'] );

		/** This action is documented in run(). */
		do_action( 'pjgy_scan_completed', $scan, $before );

		return $scan;
	}

	/**
	 * Number of plugins still waiting for a WordPress.org check.
	 *
	 * @param array $plugins Plugin entries.
	 * @return int
	 */
	private static function count_pending( array $plugins ) {
		$pending = 0;
		foreach ( $plugins as $plugin ) {
			if ( 'pending' === $plugin['status'] ) {
				++$pending;
			}
		}
		return $pending;
	}

	/**
	 * How far the WordPress.org checks of a scan have got.
	 *
	 * @param array $scan Scan.
	 * @return array { total:int, done:int, pending:int, failed:int, percent:int }
	 */
	public static function progress( array $scan ) {
		$total   = 0;
		$pending = 0;
		foreach ( $scan['plugins'] as $plugin ) {
			if ( in_array( $plugin['status'], array( 'ignored' ), true ) ) {
				continue;
			}
			++$total;
			if ( 'pending' === $plugin['status'] ) {
				++$pending;
			}
		}
		$done = $total - $pending;
		return array(
			'total'   => $total,
			'done'    => $done,
			'pending' => $pending,
			'failed'  => isset( $scan['lookup_failed'] ) ? (int) $scan['lookup_failed'] : 0,
			'percent' => $total ? (int) floor( 100 * $done / $total ) : 100,
		);
	}

	/**
	 * Queues another background pass while plugins are still waiting for a WordPress.org check.
	 *
	 * @param int $pending Plugins still unchecked.
	 */
	private static function schedule_resume( $pending ) {
		if ( $pending < 1 || wp_next_scheduled( self::RESUME_HOOK ) ) {
			return;
		}
		$passes = (int) get_transient( 'pjgy_resume_passes' );
		if ( $passes >= self::RESUME_MAX ) {
			return;
		}
		set_transient( 'pjgy_resume_passes', $passes + 1, HOUR_IN_SECONDS );
		wp_schedule_single_event( time() + 30, self::RESUME_HOOK );
	}

	/**
	 * Rescans the site without waiting on WordPress.org, for use straight after a cleanup or restore.
	 * Everything on the site is measured again; WordPress.org answers come from the cache or the
	 * last scan. It fires pjgy_scan_completed like a full scan.
	 *
	 * @return array
	 */
	public static function refresh() {
		self::$offline  = true;
		self::$previous = self::last();
		try {
			return self::run();
		} finally {
			self::$offline  = false;
			self::$previous = null;
		}
	}

	/**
	 * What the last scan found for a plugin or theme, for a refresh to fall back on.
	 *
	 * @param string   $kind   plugins or themes.
	 * @param string   $key    Plugin file or theme folder.
	 * @param string[] $fields Fields to copy.
	 * @return array|null
	 */
	private static function previous_lookup( $kind, $key, array $fields ) {
		$last = self::$previous;
		if ( ! is_array( $last ) || empty( $last[ $kind ][ $key ] ) || ! is_array( $last[ $kind ][ $key ] ) ) {
			return null;
		}
		$prev = $last[ $kind ][ $key ];
		if ( empty( $prev['status'] ) || in_array( $prev['status'], array( 'pending', 'ignored' ), true ) ) {
			return null;
		}
		return array_intersect_key( $prev, array_flip( $fields ) );
	}

	/**
	 * Runs a full scan and stores the result.
	 *
	 * @return array
	 */
	public static function run() {
		self::flush_table_cache();

		$previous = self::last();

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		self::remember_plugins( get_plugins() );

		$failed  = 0;
		$plugins = self::scan_plugins( $failed );
		$themes  = self::scan_themes();
		$orphans = self::find_orphan_tables();
		$pending = self::count_pending( $plugins );

		$scan = array(
			'time'          => time(),
			'plugins'       => $plugins,
			'themes'        => $themes,
			'orphans'       => $orphans,
			'pending'       => $pending,
			'lookup_failed' => $failed,
			'autoload'      => self::autoload_size(),
		);

		$scan['score'] = PJGY_Score::calculate( $scan );

		update_option( self::OPTION, $scan, false );

		self::schedule_resume( $pending );

		/**
		 * Fires after every scan.
		 *
		 * @param array      $scan     The new scan.
		 * @param array|null $previous The scan before it, if any.
		 */
		do_action( 'pjgy_scan_completed', $scan, $previous );

		return $scan;
	}

	/**
	 * Returns the last stored scan, or null.
	 *
	 * @return array|null
	 */
	public static function last() {
		$scan = get_option( self::OPTION );
		if ( ! is_array( $scan ) || ! isset( $scan['time'] ) ) {
			return null;
		}
		// Scans saved by earlier versions get the current score breakdown.
		if ( ! isset( $scan['score']['groups'] ) ) {
			$scan['score'] = PJGY_Score::calculate( $scan );
		}
		return $scan;
	}

	/**
	 * Size and number of the options WordPress loads on every page.
	 *
	 * @return array { bytes:int, count:int }
	 */
	public static function autoload_size() {
		global $wpdb;

		$values = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : array( 'yes' );
		$values = array_values( array_filter( array_map( 'strval', (array) $values ) ) );
		if ( ! $values ) {
			$values = array( 'yes' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)),0) AS b FROM {$wpdb->options} WHERE autoload IN (" . implode( ',', array_fill( 0, count( $values ), '%s' ) ) . ')', $values ), ARRAY_A );

		return array(
			'bytes' => $row ? (int) $row['b'] : 0,
			'count' => $row ? (int) $row['n'] : 0,
		);
	}

	/* ------------------------------------------------------------------ plugins */

	/**
	 * Lists installed plugins with status and size.
	 *
	 * @param int $failed Set to the number of WordPress.org lookups that did not get an answer.
	 * @return array[]
	 */
	private static function scan_plugins( &$failed = 0 ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$installed = get_plugins();
		$ignored   = self::ignored( 'plugin' );
		$lookups   = 0;
		$result    = array();

		foreach ( $installed as $file => $data ) {
			$slug           = self::slug_from_file( $file );
			$network_active = is_multisite() && is_plugin_active_for_network( $file );
			$active         = is_plugin_active( $file ) || $network_active;
			$update_uri     = isset( $data['UpdateURI'] ) ? trim( (string) $data['UpdateURI'] ) : '';
			$external       = '' !== $update_uri && ! preg_match( '#^https?://([a-z0-9-]+\.)*wordpress\.org(/|$)#i', $update_uri );

			$entry = array(
				'file'           => $file,
				'slug'           => $slug,
				'name'           => $data['Name'],
				'version'        => $data['Version'],
				'active'         => $active,
				'network_active' => $network_active,
				'size'           => self::path_size( WP_PLUGIN_DIR . '/' . ( '.' === dirname( $file ) ? $file : dirname( $file ) ) ),
				'status'         => 'unverified',
				'last_updated'   => null,
				'closed_date'    => '',
				'closed_reason'  => '',
				'note'           => '',
				'author'         => wp_strip_all_tags( (string) ( isset( $data['AuthorName'] ) && '' !== $data['AuthorName'] ? $data['AuthorName'] : $data['Author'] ) ),
				'match'          => '',
				'requires'       => self::requires_from( $data ),
				'required_by'    => array(),
			);

			if ( in_array( $file, $ignored, true ) ) {
				$entry['status'] = 'ignored';
				$entry['note']   = __( 'Ignored by you. It does not count towards the score.', 'persjay-graveyard' );
			} elseif ( defined( 'PJGY_FILE' ) && plugin_basename( PJGY_FILE ) === $file ) {
				$entry['status']  = 'ok';
				$entry['version'] = defined( 'PJGY_VERSION' ) ? PJGY_VERSION : $entry['version'];
			} elseif ( $external ) {
				$entry['status'] = 'vendor';
				$entry['note']   = __( 'Updates come from the vendor, not WordPress.org. Nothing to check here.', 'persjay-graveyard' );
			} else {
				$info = self::lookup( self::wporg_slug( $file ), $lookups, $failed );
				$prev = null === $info && self::$offline ? self::previous_lookup( 'plugins', $file, array( 'status', 'last_updated', 'closed_date', 'closed_reason', 'note', 'match', 'wporg_name' ) ) : null;
				if ( $prev ) {
					$entry = array_merge( $entry, $prev );
				} elseif ( null === $info ) {
					$entry['status'] = 'pending';
					$entry['note']   = __( 'Not checked yet. It finishes in the background, or scan again to continue.', 'persjay-graveyard' );
				} else {
					$entry = self::apply_lookup( $entry, $info, $data['Name'], isset( $data['AuthorName'] ) ? $data['AuthorName'] : $data['Author'] );
				}
			}

			$entry['autopsy'] = self::autopsy( $slug, $data );

			$result[ $file ] = $entry;
		}

		return self::link_dependencies( $result );
	}

	/**
	 * Plugin slugs listed in a plugin's "Requires Plugins" header (WordPress 6.5 and later).
	 *
	 * @param array $data Plugin header data.
	 * @return string[]
	 */
	public static function requires_from( array $data ) {
		if ( empty( $data['RequiresPlugins'] ) ) {
			return array();
		}
		$slugs = array_map( 'trim', explode( ',', strtolower( (string) $data['RequiresPlugins'] ) ) );
		return array_values( array_unique( array_filter( $slugs, static function ( $slug ) {
			return (bool) preg_match( '/^[a-z0-9-]+$/', $slug );
		} ) ) );
	}

	/**
	 * Fills in which installed plugins depend on each plugin, from declared dependencies,
	 * and which leftover-looking tables two installed plugins both match by name.
	 *
	 * @param array $plugins Plugin entries keyed by file.
	 * @return array
	 */
	private static function link_dependencies( array $plugins ) {
		$by_slug = array();
		foreach ( $plugins as $file => $plugin ) {
			$by_slug[ $plugin['slug'] ] = $file;
		}

		foreach ( $plugins as $file => $plugin ) {
			$plugins[ $file ]['requires_missing'] = array();
			foreach ( $plugin['requires'] as $slug ) {
				if ( isset( $by_slug[ $slug ] ) ) {
					$plugins[ $by_slug[ $slug ] ]['required_by'][] = $file;
				} else {
					$plugins[ $file ]['requires_missing'][] = $slug;
				}
			}
		}

		// Undeclared sharing: a table that the name rules attribute to more than one installed plugin.
		$table_owners = array();
		foreach ( $plugins as $file => $plugin ) {
			foreach ( $plugin['autopsy']['tables'] as $table ) {
				$table_owners[ $table['name'] ][] = $file;
			}
		}
		foreach ( $plugins as $file => $plugin ) {
			$shared = array();
			foreach ( $plugin['autopsy']['tables'] as $table ) {
				foreach ( $table_owners[ $table['name'] ] as $other ) {
					if ( $other !== $file ) {
						$shared[ $table['name'] ][] = $other;
					}
				}
			}
			$plugins[ $file ]['autopsy']['shared'] = $shared;
		}

		return $plugins;
	}

	/**
	 * Names of plugins, by file, for display.
	 *
	 * @param string[] $files Plugin files.
	 * @param array    $plugins Plugin entries from a scan.
	 * @return string[]
	 */
	public static function plugin_names( array $files, array $plugins ) {
		$names = array();
		foreach ( $files as $file ) {
			$names[] = isset( $plugins[ $file ]['name'] ) ? $plugins[ $file ]['name'] : $file;
		}
		return $names;
	}

	/**
	 * The slug a plugin is listed under on WordPress.org. Usually the folder name, but a few
	 * plugins are listed under a different name than their file (see WPORG_SLUGS).
	 *
	 * @param string $file Plugin file relative to the plugins directory.
	 * @return string
	 */
	public static function wporg_slug( $file ) {
		return isset( self::WPORG_SLUGS[ $file ] ) ? self::WPORG_SLUGS[ $file ] : self::slug_from_file( $file );
	}

	/**
	 * Turns a plugin file path into the folder-style slug WordPress.org uses.
	 *
	 * @param string $file Plugin file relative to the plugins directory.
	 * @return string
	 */
	public static function slug_from_file( $file ) {
		$dir = dirname( $file );
		return '.' === $dir ? basename( $file, '.php' ) : $dir;
	}

	/**
	 * Fetches (or reads from cache) a WordPress.org record. Returns null when a new lookup
	 * was needed but the cap was reached or the request failed.
	 *
	 * @param string $slug    Plugin slug.
	 * @param int    $lookups Number of live lookups already made in this scan.
	 * @param int    $failed  Incremented when WordPress.org does not answer.
	 * @return array|null
	 */
	private static function lookup( $slug, &$lookups, &$failed = 0 ) {
		$key    = 'pjgy_wporg3_' . md5( $slug );
		$cached = get_transient( $key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		if ( self::$offline || $lookups >= (int) apply_filters( 'pjgy_lookup_cap', self::LOOKUP_CAP ) ) {
			return null;
		}
		++$lookups;

		$url      = add_query_arg(
			array(
				'action'            => 'plugin_information',
				'request[slug]'     => $slug,
				'request[fields][sections]' => 0,
			),
			self::API_URL
		);
		$response = wp_remote_get( $url, self::request_args() );

		if ( is_wp_error( $response ) ) {
			++$failed;
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$body = is_array( $body ) ? $body : array();
		$info = null;

		if ( isset( $body['error'] ) && 'closed' === $body['error'] ) {
			$info = array(
				'state'  => 'closed',
				'name'   => isset( $body['name'] ) ? (string) $body['name'] : '',
				'author' => isset( $body['author'] ) ? wp_strip_all_tags( (string) $body['author'] ) : '',
				'date'   => isset( $body['closed_date'] ) ? (string) $body['closed_date'] : '',
				'reason' => isset( $body['reason_text'] ) ? (string) $body['reason_text'] : ( isset( $body['reason'] ) ? (string) $body['reason'] : '' ),
			);
		} elseif ( 404 === $code || isset( $body['error'] ) ) {
			$info = array( 'state' => 'not_found' );
		} elseif ( 200 === $code && isset( $body['slug'] ) ) {
			$updated = isset( $body['last_updated'] ) ? strtotime( (string) $body['last_updated'] ) : false;
			$info    = array(
				'state'        => 'open',
				'last_updated' => $updated ? $updated : null,
				'name'         => isset( $body['name'] ) ? (string) $body['name'] : '',
				'author'       => isset( $body['author'] ) ? wp_strip_all_tags( (string) $body['author'] ) : '',
			);
		}

		if ( null === $info ) {
			++$failed;
			return null; // Unexpected response: do not cache, try again next scan.
		}

		set_transient( $key, $info, (int) apply_filters( 'pjgy_cache_seconds', self::CACHE_SECONDS ) );

		return $info;
	}

	/**
	 * Merges a WordPress.org record into a plugin entry.
	 *
	 * @param array  $entry Plugin entry.
	 * @param array  $info  Lookup result.
	 * @param string $name  Installed plugin name.
	 * @return array
	 */
	private static function apply_lookup( array $entry, array $info, $name, $author = '' ) {
		$wporg_name   = isset( $info['name'] ) ? $info['name'] : '';
		$wporg_author = isset( $info['author'] ) ? $info['author'] : '';
		$same         = false;

		if ( 'not_found' !== $info['state'] ) {
			// A matching name is enough: plugins change owner, so the author alone must never disqualify them.
			// A partly matching name needs the author to match too, which separates premium look-alikes.
			$share = self::names_overlap( $name, $wporg_name );
			if ( self::names_compatible( $name, $wporg_name ) ) {
				$same           = true;
				$entry['match'] = 'name';
			} elseif ( $share >= 1 ) {
				$same           = true;
				$entry['match'] = 'words';
			} elseif ( $share >= 0.5 && '' !== trim( (string) $author ) && '' !== trim( (string) $wporg_author ) && self::authors_compatible( $author, $wporg_author ) ) {
				$same           = true;
				$entry['match'] = 'words_author';
			}
		}

		// A closure is a serious verdict: the full name must match (WordPress.org gives no author for closed plugins, so a premium look-alike is told apart by name alone).
		if ( 'closed' === $info['state'] ) {
			$same           = self::names_compatible( $name, $wporg_name ) && self::authors_compatible( $author, $wporg_author );
			$entry['match'] = $same ? 'name_author' : '';
		}
		$entry['wporg_name'] = $wporg_name;

		if ( 'not_found' === $info['state'] ) {
			$entry['status'] = 'vendor';
			$entry['note']   = __( 'Premium or custom plugin: it is not listed on WordPress.org, so there is nothing to check.', 'persjay-graveyard' );
			return $entry;
		}

		if ( ! $same ) {
			// Same folder name as a WordPress.org plugin, but a different plugin: never judge it by that listing.
			$entry['status'] = 'vendor';
			$entry['note']   = __( 'Premium or custom plugin. Its folder name matches a different WordPress.org plugin, so that listing was ignored.', 'persjay-graveyard' );
			return $entry;
		}

		if ( 'closed' === $info['state'] ) {
			$entry['status']        = 'closed';
			$entry['closed_date']   = $info['date'];
			$entry['closed_reason'] = $info['reason'];
			return $entry;
		}

		$entry['last_updated'] = $info['last_updated'];
		$years                 = (int) apply_filters( 'pjgy_abandoned_years', 2 );
		$limit                 = strtotime( '-' . max( 1, $years ) . ' years' );
		$entry['status']       = ( $info['last_updated'] && $info['last_updated'] < $limit ) ? 'abandoned' : 'ok';

		return $entry;
	}

	/**
	 * Share of the significant words of the shorter name that also appear in the other (0 to 1).
	 *
	 * @param string $a First name.
	 * @param string $b Second name.
	 * @return float
	 */
	private static function names_overlap( $a, $b ) {
		$words = static function ( $text ) {
			$text = preg_replace( '/[^a-z0-9 ]+/', ' ', strtolower( html_entity_decode( (string) $text ) ) );
			return array_values( array_unique( array_filter( explode( ' ', $text ), static function ( $w ) {
				return strlen( $w ) >= 4 && ! in_array( $w, array( 'plugin', 'wordpress', 'with', 'pro', 'premium', 'lite', 'free' ), true );
			} ) ) );
		};
		$wa = $words( $a );
		$wb = $words( $b );
		if ( ! $wa || ! $wb ) {
			return 0.0;
		}
		return count( array_intersect( $wa, $wb ) ) / min( count( $wa ), count( $wb ) );
	}

	/**
	 * Loose check that two author names refer to the same author. Unknown authors pass.
	 *
	 * @param string $a Installed plugin author.
	 * @param string $b WordPress.org author.
	 * @return bool
	 */
	private static function authors_compatible( $a, $b ) {
		$words = static function ( $text ) {
			$text = strtolower( wp_strip_all_tags( (string) $text ) );
			$text = preg_replace( '/[^a-z0-9 ]+/', ' ', $text );
			return array_values( array_filter( explode( ' ', $text ), static function ( $w ) {
				return strlen( $w ) >= 2 && ! in_array( $w, array( 'team', 'the', 'inc', 'ltd', 'llc', 'and', 'com', 'org', 'dev', 'wordpress', 'plugin', 'plugins', 'wp', 'by' ), true );
			} ) );
		};

		// A missing author on either side cannot contradict the other.
		if ( '' === trim( wp_strip_all_tags( (string) $a ) ) || '' === trim( wp_strip_all_tags( (string) $b ) ) ) {
			return true;
		}

		$wa = $words( $a );
		$wb = $words( $b );

		if ( ! $wa || ! $wb ) {
			return false;
		}

		$ja = implode( '', $wa );
		$jb = implode( '', $wb );
		if ( false !== strpos( $ja, $jb ) || false !== strpos( $jb, $ja ) ) {
			return true;
		}

		return (bool) array_intersect( $wa, $wb );
	}

	/**
	 * Loose check that two plugin names refer to the same plugin.
	 *
	 * @param string $a First name.
	 * @param string $b Second name.
	 * @return bool
	 */
	private static function names_compatible( $a, $b ) {
		$a = preg_replace( '/[^a-z0-9]/', '', strtolower( $a ) );
		$b = preg_replace( '/[^a-z0-9]/', '', strtolower( $b ) );

		if ( '' === $a || '' === $b ) {
			return true;
		}

		return false !== strpos( $a, $b ) || false !== strpos( $b, $a );
	}

	/* ------------------------------------------------------------------ autopsy */

	/**
	 * Name tokens used to recognise a plugin's tables, options and cron hooks.
	 *
	 * @param string $slug Plugin slug.
	 * @param array  $data Plugin header data.
	 * @return string[] Lower-case tokens using underscores.
	 */
	public static function tokens_for( $slug, array $data = array() ) {
		$tokens = array();
		$base   = strtolower( str_replace( '-', '_', $slug ) );

		$tokens[] = $base;
		if ( 0 === strpos( $base, 'wp_' ) ) {
			$tokens[] = substr( $base, 3 );
		}

		$first = strtok( $base, '_' );
		if ( $first && strlen( $first ) >= 4 && ! in_array( $first, self::GENERIC_WORDS, true ) ) {
			$tokens[] = $first;
		}

		if ( ! empty( $data['TextDomain'] ) ) {
			$tokens[] = strtolower( str_replace( '-', '_', $data['TextDomain'] ) );
		}

		// Slug without a trailing edition word, and the slug's own words and adjacent word pairs
		// ("seo-by-rank-math" -> "rank_math"). Extra tokens only make detection more cautious.
		$words = array_values( array_filter( explode( '_', $base ), static function ( $w ) {
			return '' !== $w && ! in_array( $w, self::GENERIC_WORDS, true );
		} ) );
		foreach ( $words as $i => $word ) {
			if ( strlen( $word ) >= 5 ) {
				$tokens[] = $word;
			}
			if ( isset( $words[ $i + 1 ] ) ) {
				$tokens[] = $word . '_' . $words[ $i + 1 ];
			}
		}
		// Initials of a slug with three or more words ("paid-member-subscriptions" -> "pms"). Many
		// plugins name their tables this way. Claiming them only ever hides tables, never offers one.
		$parts = array_values( array_filter( explode( '_', preg_replace( '/_(pro|lite|premium|free)$/', '', $base ) ) ) );
		if ( count( $parts ) >= 3 ) {
			$initials = '';
			foreach ( $parts as $part ) {
				$initials .= $part[0];
			}
			if ( strlen( $initials ) <= 6 ) {
				$tokens[] = $initials;
			}
		}

		$edition = preg_replace( '/_(pro|lite|premium|personal|business|developer|free)$/', '', $base );
		if ( $edition !== $base ) {
			$tokens[] = $edition;
			if ( 0 === strpos( $edition, 'wp_' ) ) {
				$tokens[] = substr( $edition, 3 );
			}
		}

		// First word of the plugin's display name ("MonsterInsights - Google Analytics ...").
		if ( ! empty( $data['Name'] ) ) {
			$name_word = strtolower( preg_replace( '/[^a-z0-9]/i', '', (string) strtok( $data['Name'], " -:\t" ) ) );
			if ( strlen( $name_word ) >= 5 && ! in_array( $name_word, self::GENERIC_WORDS, true ) ) {
				$tokens[] = $name_word;
			}
		}

		if ( isset( self::TABLE_ALIASES[ $slug ] ) ) {
			$tokens = array_merge( $tokens, self::TABLE_ALIASES[ $slug ] );
		}

		/**
		 * Lets other code add name tokens for a plugin.
		 *
		 * @param string[] $tokens Tokens.
		 * @param string   $slug   Plugin slug.
		 */
		$tokens = apply_filters( 'pjgy_plugin_tokens', $tokens, $slug );

		return array_values( array_unique( array_filter( $tokens ) ) );
	}

	/**
	 * Name prefixes safe enough to delete options by: the full slug and the text domain only.
	 * The loose "first word" token used for detection is left out on purpose.
	 *
	 * @param string $slug Plugin slug.
	 * @param array  $data Plugin header data.
	 * @return string[]
	 */
	public static function strict_tokens( $slug, array $data = array() ) {
		$base   = strtolower( str_replace( '-', '_', $slug ) );
		$tokens = array( $base );
		if ( 0 === strpos( $base, 'wp_' ) ) {
			$tokens[] = substr( $base, 3 );
		}
		if ( ! empty( $data['TextDomain'] ) ) {
			$tokens[] = strtolower( str_replace( '-', '_', $data['TextDomain'] ) );
		}
		$tokens = array_filter(
			array_unique( $tokens ),
			static function ( $t ) {
				return strlen( $t ) >= 5;
			}
		);
		return array_values( $tokens );
	}

	/**
	 * Does this table suffix (name without prefix) belong to a token?
	 *
	 * @param string $suffix Lower-case table suffix.
	 * @param string $token  Token.
	 * @return bool
	 */
	public static function suffix_matches( $suffix, $token ) {
		// "abc*" matches names glued straight onto "abc" with no further separator ("wfconfig"),
		// but not "abcx_y", which is the style other plugins use.
		if ( '*' === substr( $token, -1 ) ) {
			$base = substr( $token, 0, -1 );
			return '' !== $base && 0 === strpos( $suffix, $base ) && false === strpos( $suffix, '_' );
		}
		if ( $suffix === $token || 0 === strpos( $suffix, $token . '_' ) ) {
			return true;
		}

		// Allow "wpforms_entries" style names without a separator, for longer tokens only.
		return strlen( $token ) >= 6 && 0 === strpos( preg_replace( '/[^a-z0-9]/', '', $suffix ), preg_replace( '/[^a-z0-9]/', '', $token ) );
	}

	/**
	 * What a plugin keeps in the database and on disk besides its own folder.
	 *
	 * @param string $slug Plugin slug.
	 * @param array  $data Plugin header data.
	 * @return array
	 */
	private static function autopsy( $slug, array $data ) {
		global $wpdb;

		$tokens = array_filter(
			self::tokens_for( $slug, $data ),
			static function ( $t ) {
				return strlen( $t ) >= 4;
			}
		);

		$out = array(
			'tables'     => array(),
			'options'    => 0,
			'opt_bytes'  => 0,
			'transients' => 0,
			'cron'       => 0,
			'uploads'    => 0,
		);

		// Tables.
		foreach ( self::all_tables() as $table ) {
			if ( null === $table['suffix'] ) {
				continue;
			}
			foreach ( self::tokens_for( $slug, $data ) as $token ) {
				if ( self::suffix_matches( $table['suffix'], $token ) ) {
					$out['tables'][] = array(
						'name'  => $table['name'],
						'bytes' => $table['bytes'],
					);
					break;
				}
			}
		}

		// Options, transients, cron hooks.
		$opt_clauses = array();
		$trn_clauses = array();
		$cron_tokens = array();
		$args_opt    = array();
		$args_trn    = array();
		foreach ( $tokens as $token ) {
			$opt_clauses[] = 'option_name LIKE %s';
			$args_opt[]    = $wpdb->esc_like( $token . '_' ) . '%';
			$trn_clauses[] = 'option_name LIKE %s';
			$args_trn[]    = $wpdb->esc_like( '_transient_' . $token . '_' ) . '%';
			$cron_tokens[] = $token . '_';
		}

		if ( $opt_clauses ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)),0) AS b FROM {$wpdb->options} WHERE " . implode( ' OR ', array_fill( 0, count( $args_opt ), 'option_name LIKE %s' ) ), $args_opt ), ARRAY_A );
			if ( $row ) {
				$out['options']   = (int) $row['n'];
				$out['opt_bytes'] = (int) $row['b'];
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$out['transients'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE " . implode( ' OR ', array_fill( 0, count( $args_trn ), 'option_name LIKE %s' ) ), $args_trn ) );
		}

		$cron = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		if ( is_array( $cron ) ) {
			foreach ( $cron as $hooks ) {
				foreach ( array_keys( (array) $hooks ) as $hook ) {
					foreach ( $cron_tokens as $prefix ) {
						if ( 0 === strpos( $hook, $prefix ) ) {
							++$out['cron'];
							break;
						}
					}
				}
			}
		}

		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['basedir'] ) ) {
			$out['uploads'] = self::path_size( trailingslashit( $uploads['basedir'] ) . $slug );
		}

		return $out;
	}

	/* ------------------------------------------------------------------ themes */

	/**
	 * Lists themes and whether they are in use.
	 *
	 * @return array[]
	 */
	private static function scan_themes() {
		// Themes may have been removed or restored a moment ago; do not trust WordPress's cached list.
		wp_clean_themes_cache( false );

		$active  = array( get_stylesheet(), get_template() );
		$result  = array();
		$lookups = 0;
		$years   = (int) apply_filters( 'pjgy_abandoned_years', 2 );
		$limit   = strtotime( '-' . max( 1, $years ) . ' years' );

		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$parent = $theme->parent();
			$entry  = array(
				'slug'         => $stylesheet,
				'name'         => $theme->get( 'Name' ),
				'version'      => $theme->get( 'Version' ),
				'active'       => in_array( $stylesheet, $active, true ),
				'size'         => self::path_size( $theme->get_stylesheet_directory() ),
				'status'       => 'unverified',
				'last_updated' => null,
				'note'         => '',
				'parent'       => $parent ? $parent->get_stylesheet() : '',
				'parent_name'  => $parent ? $parent->get( 'Name' ) : '',
				'wporg_name'   => '',
			);

			$update_uri = trim( (string) $theme->get( 'UpdateURI' ) );
			if ( $parent ) {
				$entry['status'] = 'child';
				/* translators: %s: parent theme name */
				$entry['note'] = sprintf( __( 'Child theme of %s. Updates come through the parent theme.', 'persjay-graveyard' ), $entry['parent_name'] );
			} elseif ( '' !== $update_uri && ! preg_match( '#^https?://([a-z0-9-]+\.)*wordpress\.org(/|$)#i', $update_uri ) ) {
				$entry['status'] = 'vendor';
				$entry['note']   = __( 'Updates come from the vendor, not WordPress.org. Nothing to check here.', 'persjay-graveyard' );
			} else {
				$info = self::theme_lookup( $stylesheet, $lookups );
				$prev = null === $info && self::$offline ? self::previous_lookup( 'themes', $stylesheet, array( 'status', 'last_updated', 'note', 'wporg_name' ) ) : null;
				if ( $prev ) {
					$entry = array_merge( $entry, $prev );
				} elseif ( null === $info ) {
					$entry['note'] = __( 'Not checked yet. Scan again to finish checking themes.', 'persjay-graveyard' );
				} elseif ( 'open' !== $info['state'] || ! self::names_compatible( $entry['name'], $info['name'] ) ) {
					$entry['status'] = 'vendor';
					$entry['note']   = 'open' === $info['state']
						? __( 'Premium or custom theme. Its folder name matches a different WordPress.org theme, so that listing was ignored.', 'persjay-graveyard' )
						: __( 'Premium or custom theme: it is not listed on WordPress.org, so there is nothing to check.', 'persjay-graveyard' );
				} else {
					$entry['wporg_name']   = $info['name'];
					$entry['last_updated'] = $info['last_updated'];
					$entry['status']       = ( $info['last_updated'] && $info['last_updated'] < $limit ) ? 'abandoned' : 'ok';
				}
			}

			$result[ $stylesheet ] = $entry;
		}

		// A child theme shows its parent's maintenance status next to its own.
		foreach ( $result as $slug => $entry ) {
			if ( 'child' === $entry['status'] && isset( $result[ $entry['parent'] ] ) ) {
				$result[ $slug ]['parent_status'] = $result[ $entry['parent'] ]['status'];
			}
		}

		return $result;
	}

	/**
	 * Request settings for WordPress.org lookups. WordPress normally adds the site address to the
	 * user agent of outgoing requests; a plain one is used instead, so only the folder name is sent.
	 *
	 * @return array
	 */
	private static function request_args() {
		return array(
			'timeout'    => 8,
			'user-agent' => 'PersjayGraveyard/' . ( defined( 'PJGY_VERSION' ) ? PJGY_VERSION : '1' ),
		);
	}

	/**
	 * Fetches (or reads from cache) a theme's WordPress.org record. Returns null when a new
	 * lookup was needed but the cap was reached or the request failed.
	 *
	 * @param string $slug    Theme folder name.
	 * @param int    $lookups Live lookups already made in this scan.
	 * @return array|null { state: open|not_found, name, last_updated }
	 */
	private static function theme_lookup( $slug, &$lookups ) {
		$key    = 'pjgy_wporg_theme_' . md5( $slug );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( self::$offline || $lookups >= self::THEME_LOOKUP_CAP ) {
			return null;
		}
		++$lookups;

		$url      = add_query_arg(
			array(
				'action'                    => 'theme_information',
				'request[slug]'             => $slug,
				'request[fields][sections]' => 0,
			),
			self::THEME_API_URL
		);
		$response = wp_remote_get( $url, self::request_args() );
		if ( is_wp_error( $response ) ) {
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$body = is_array( $body ) ? $body : array();
		$info = null;

		if ( 200 === $code && isset( $body['slug'] ) ) {
			$updated = isset( $body['last_updated'] ) ? strtotime( (string) $body['last_updated'] ) : false;
			$info    = array(
				'state'        => 'open',
				'name'         => isset( $body['name'] ) ? (string) $body['name'] : '',
				'last_updated' => $updated ? $updated : null,
			);
		} elseif ( 404 === $code || isset( $body['error'] ) ) {
			$info = array(
				'state'        => 'not_found',
				'name'         => '',
				'last_updated' => null,
			);
		}

		if ( null === $info ) {
			return null;
		}
		set_transient( $key, $info, (int) apply_filters( 'pjgy_cache_seconds', self::CACHE_SECONDS ) );
		return $info;
	}

	/* ------------------------------------------------------------------ tables */

	/**
	 * All tables that use this site's prefix, with the part after the prefix.
	 * Core tables and tables of other WordPress installs in the same database get a null suffix.
	 *
	 * @return array[]
	 */
	public static function all_tables() {
		global $wpdb;

		if ( null !== self::$tables_cache ) {
			return self::$tables_cache;
		}

		$base = $wpdb->base_prefix;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $base ) . '%' ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();

		$names  = wp_list_pluck( $rows, 'Name' );
		$others = self::other_install_prefixes( $names, $base );
		$tables = array();

		// Update_time is in the database server's time zone: measure the offset once.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$db_now = $wpdb->get_var( 'SELECT NOW()' );
		$offset = $db_now ? strtotime( $db_now . ' UTC' ) - time() : 0;

		foreach ( $rows as $row ) {
			$name   = $row['Name'];
			$suffix = substr( $name, strlen( $base ) );

			if ( is_multisite() ) {
				$suffix = preg_replace( '/^\d+_/', '', $suffix );
			}

			$suffix_lc = strtolower( $suffix );
			$skip      = in_array( $suffix_lc, self::CORE_TABLES, true ) || in_array( $suffix_lc, array( 'pjgy_snapshot_data', 'pg_snapshot_data' ), true ); // Snapshot storage, current and pre-0.3.0.
			$skip      = $skip || ( class_exists( 'PJGY_Snapshots' ) && PJGY_Snapshots::is_temp_table( $name ) ); // A restore in progress.

			foreach ( $others as $other ) {
				if ( 0 === strpos( $name, $other ) ) {
					$skip = true;
					break;
				}
			}

			$tables[] = array(
				'name'   => $name,
				'suffix' => $skip ? null : $suffix_lc,
				'rows'   => isset( $row['Rows'] ) ? (int) $row['Rows'] : 0,
				'bytes'  => (int) ( isset( $row['Data_length'] ) ? $row['Data_length'] : 0 ) + (int) ( isset( $row['Index_length'] ) ? $row['Index_length'] : 0 ),
				// MySQL's last write time. Not every storage engine or server keeps it, so it may be null.
				'updated' => ! empty( $row['Update_time'] ) ? strtotime( $row['Update_time'] . ' UTC' ) - $offset : null,
			);
		}

		self::$tables_cache = $tables;

		return self::$tables_cache;
	}

	/**
	 * Forgets the table list, for use after tables were removed in the same request.
	 */
	public static function flush_table_cache() {
		self::$tables_cache = null;
	}

	/**
	 * Finds prefixes of other WordPress installs that share this database (for example a
	 * staging copy using "wp_staging_"), so their tables are never offered for deletion.
	 *
	 * @param string[] $names Table names.
	 * @param string   $base  This site's prefix.
	 * @return string[]
	 */
	private static function other_install_prefixes( array $names, $base ) {
		$prefixes = array();

		foreach ( $names as $name ) {
			if ( strlen( $name ) <= strlen( $base . 'options' ) || 'options' !== substr( $name, -7 ) ) {
				continue;
			}
			$prefix = substr( $name, 0, -7 );
			if ( $prefix === $base || 0 !== strpos( $prefix, $base ) ) {
				continue;
			}
			if ( in_array( $prefix . 'posts', $names, true ) ) {
				$prefixes[] = $prefix;
			}
		}

		return $prefixes;
	}

	/**
	 * Tables that no installed plugin (active, inactive or must-use) accounts for.
	 *
	 * @return array[] Each: name, rows, bytes, confidence (high|medium|low), reason.
	 */
	public static function find_orphan_tables() {
		global $wpdb;

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$claims = array();
		$owners = array(); // token => installed plugin name, to say what a table resembles.
		foreach ( get_plugins() as $file => $data ) {
			foreach ( self::tokens_for( self::slug_from_file( $file ), $data ) as $token ) {
				$claims[]           = $token;
				$owners[ $token ] = wp_strip_all_tags( (string) $data['Name'] );
			}
		}
		foreach ( get_mu_plugins() as $file => $data ) {
			foreach ( self::tokens_for( self::slug_from_file( $file ), $data ) as $token ) {
				$claims[]           = $token;
				$owners[ $token ] = wp_strip_all_tags( (string) $data['Name'] );
			}
		}
		// Themes can own tables too.
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$token            = strtolower( str_replace( '-', '_', $stylesheet ) );
			$claims[]         = $token;
			$owners[ $token ] = wp_strip_all_tags( (string) $theme->get( 'Name' ) );
		}

		/**
		 * Lets other code claim table-name tokens so matching tables are not reported as orphaned.
		 *
		 * @param string[] $claims Tokens.
		 */
		$claims = apply_filters( 'pjgy_table_claims', array_unique( $claims ) );

		$orphans   = array();
		$ignored   = self::ignored( 'table' );
		$ownership = self::ownership();
		$installed = array();
		foreach ( array_keys( get_plugins() ) as $file ) {
			$installed[ self::slug_from_file( $file ) ] = true;
		}

		// Plugins this site used to have, newest removal first.
		$former = array();
		foreach ( self::known_plugins() as $slug => $entry ) {
			if ( ! empty( $entry['gone'] ) && ! isset( $installed[ $slug ] ) ) {
				$former[ $slug ] = $entry;
			}
		}
		uasort(
			$former,
			static function ( $a, $b ) {
				return (int) $b['gone'] <=> (int) $a['gone'];
			}
		);

		// The start of each installed plugin's main file, to see which name prefixes it uses.
		$sources = array();
		foreach ( array_keys( get_plugins() ) as $file ) {
			$path = WP_PLUGIN_DIR . '/' . $file;
			if ( is_readable( $path ) ) {
				$sources[] = strtolower( substr( (string) PJGY_Snapshots::filesystem()->get_contents( $path ), 0, 65536 ) );
			}
		}

		foreach ( self::all_tables() as $table ) {
			if ( null === $table['suffix'] || in_array( $table['name'], $ignored, true ) ) {
				continue;
			}

			$mark = isset( $ownership[ $table['name'] ]['state'] ) ? $ownership[ $table['name'] ]['state'] : '';
			if ( 'in_use' === $mark ) {
				continue;
			}

			$claimed = false;
			foreach ( $claims as $token ) {
				if ( self::suffix_matches( $table['suffix'], $token ) ) {
					$claimed = true;
					break;
				}
			}

			// A plugin that mentions this table prefix in its own main file is an owner too.
			if ( ! $claimed ) {
				$first = strtok( $table['suffix'], '_' );
				if ( $first && strlen( $first ) >= 4 ) {
					foreach ( $sources as $source ) {
						if ( false !== strpos( $source, $first . '_' ) || false !== strpos( $source, '$' . $first ) ) {
							$claimed = true;
							break;
						}
					}
				}
			}
			// A claimed table is never offered for deletion, even if it was marked as a leftover by hand.
			if ( $claimed ) {
				continue;
			}

			$orphans[] = self::explain_table( $table, $claims, $owners, $former, isset( $ownership[ $table['name'] ] ) ? $ownership[ $table['name'] ] : null );
		}

		usort(
			$orphans,
			static function ( $a, $b ) {
				return $b['bytes'] <=> $a['bytes'];
			}
		);

		return $orphans;
	}

	/**
	 * Works out how sure we are that an unclaimed table is a leftover, who probably made it,
	 * what speaks for and against it, and what to do about it.
	 *
	 * @param array      $table  Entry from all_tables().
	 * @param string[]   $claims Name tokens of installed plugins, must-use plugins and themes.
	 * @param string[]   $owners token => installed plugin or theme name.
	 * @param array      $former Plugins removed from this site, newest first.
	 * @param array|null $mark   Ownership set by hand, if any.
	 * @return array Orphan entry.
	 */
	private static function explain_table( array $table, array $claims, array $owners, array $former, $mark ) {
		global $wpdb;

		$suffix       = $table['suffix'];
		$segment      = (string) strtok( $suffix, '_' );
		$plugin_style = false !== strpos( $suffix, '_' ) && strlen( $segment ) >= 4;
		$evidence     = array();
		$owner        = '';
		$owner_source = '';

		$add = static function ( $tone, $text ) use ( &$evidence ) {
			$evidence[] = array(
				'tone' => $tone,
				'text' => $text,
			);
		};

		// A plugin this site used to have, whose names match the table.
		$former_hit = null;
		foreach ( $former as $entry ) {
			foreach ( (array) $entry['tokens'] as $token ) {
				if ( strlen( $token ) >= 2 && self::suffix_matches( $suffix, $token ) ) {
					$former_hit = $entry;
					break 2;
				}
			}
		}

		// A well-known plugin that uses this prefix and is not installed.
		$known_hit = '';
		foreach ( self::TABLE_ALIASES as $slug => $prefixes ) {
			foreach ( $prefixes as $prefix ) {
				if ( self::suffix_matches( $suffix, $prefix ) ) {
					$known_hit = isset( self::KNOWN_NAMES[ $slug ] ) ? self::KNOWN_NAMES[ $slug ] : ucwords( str_replace( '-', ' ', $slug ) );
					break 2;
				}
			}
		}

		// An installed plugin with a similar name: the table may still be in use.
		$resembles = '';
		foreach ( $claims as $token ) {
			if ( '' !== $segment && strlen( $token ) >= 4 && ( 0 === strpos( $token, $segment ) || 0 === strpos( $segment, $token ) ) ) {
				$resembles = isset( $owners[ $token ] ) ? $owners[ $token ] : $token;
				break;
			}
		}

		// Options left with the same prefix.
		$opt_count  = 0;
		$opt_sample = array();
		if ( $plugin_style ) {
			$like = $wpdb->esc_like( $segment . '_' ) . '%';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$opt_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
			if ( $opt_count ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$opt_sample = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name LIMIT 2", $like ) );
			}
		}

		// Empty for real? The row count in table statistics is only an estimate.
		$empty = false;
		if ( 0 === (int) $table['rows'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$empty = null === $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $table['name'] ) );
		}

		$updated = isset( $table['updated'] ) ? $table['updated'] : null;
		$recent  = $updated && ( time() - $updated ) < self::RECENT_WRITE;

		// Confidence from the signs found.
		$confidence = $plugin_style ? 'medium' : 'low';
		if ( $former_hit || '' !== $known_hit ) {
			$confidence = $plugin_style ? 'high' : 'medium';
		} elseif ( $plugin_style && $opt_count > 0 ) {
			$confidence = 'high';
		}
		if ( ( '' !== $resembles || $recent ) && 'high' === $confidence ) {
			$confidence = 'medium';
		}

		// Evidence, strongest first.
		if ( $former_hit ) {
			$owner        = $former_hit['name'];
			$owner_source = 'former';
			$add(
				'for',
				sprintf(
					/* translators: 1: plugin name, 2: date */
					__( 'Its name matches %1$s, which was installed on this site until about %2$s.', 'persjay-graveyard' ),
					$former_hit['name'],
					wp_date( get_option( 'date_format' ), (int) $former_hit['gone'] )
				)
			);
		}
		if ( '' !== $known_hit ) {
			if ( '' === $owner ) {
				$owner        = $known_hit;
				$owner_source = 'known';
			}
			/* translators: %s: plugin name */
			$add( 'for', sprintf( __( 'This name prefix is used by %s, which is not installed.', 'persjay-graveyard' ), $known_hit ) );
		}
		/* translators: %s: name prefix, e.g. "abc_" */
		$add( 'for', sprintf( __( 'No installed plugin, must-use plugin or theme uses the name “%s”.', 'persjay-graveyard' ), '' !== $segment && $plugin_style ? $segment . '_' : $suffix ) );
		if ( $opt_count ) {
			$add(
				'for',
				sprintf(
					/* translators: 1: number of options, 2: prefix, 3: example option names */
					_n( '%1$d option also starts with “%2$s” (%3$s).', '%1$d options also start with “%2$s” (for example %3$s).', $opt_count, 'persjay-graveyard' ),
					$opt_count,
					$segment . '_',
					implode( ', ', $opt_sample )
				)
			);
		} elseif ( $plugin_style && '' === $owner ) {
			$add( 'against', __( 'No options share its name prefix, and no plugin it came from is known.', 'persjay-graveyard' ) );
		}
		if ( ! $plugin_style ) {
			$add( 'against', __( 'The name has no plugin-style prefix. It may belong to another application sharing this database.', 'persjay-graveyard' ) );
		}
		if ( '' !== $resembles ) {
			if ( '' === $owner ) {
				$owner        = $resembles;
				$owner_source = 'resembles';
			}
			/* translators: %s: installed plugin name */
			$add( 'against', sprintf( __( 'Its name resembles %s, which is installed. It may still be in use.', 'persjay-graveyard' ), $resembles ) );
		}
		if ( $recent ) {
			/* translators: %s: time, e.g. "2 hours" */
			$add( 'against', sprintf( __( 'The database reports it was written to %s ago, so something may still use it.', 'persjay-graveyard' ), human_time_diff( $updated, time() ) ) );
		} elseif ( $updated ) {
			/* translators: %s: time, e.g. "8 months" */
			$add( 'for', sprintf( __( 'Last written to %s ago.', 'persjay-graveyard' ), human_time_diff( $updated, time() ) ) );
		}
		if ( $empty ) {
			$add( 'for', __( 'It is empty, so deleting it loses no data.', 'persjay-graveyard' ) );
		}

		$marked = is_array( $mark ) && 'leftover' === $mark['state'];
		if ( $marked ) {
			$confidence = 'high';
			array_unshift(
				$evidence,
				array(
					'tone' => 'for',
					/* translators: %s: date */
					'text' => sprintf( __( 'You confirmed it is a leftover on %s.', 'persjay-graveyard' ), wp_date( get_option( 'date_format' ), (int) $mark['time'] ) ),
				)
			);
		}

		// What the confidence means, and what to do.
		$uncertainty = array(
			'high'   => __( 'Strong signs that it is left over.', 'persjay-graveyard' ),
			'medium' => __( 'Mixed signs. Check before deleting.', 'persjay-graveyard' ),
			'low'    => __( 'Weak signs. It may belong to something outside WordPress.', 'persjay-graveyard' ),
		);
		if ( $marked ) {
			$action = __( 'You confirmed it. Delete it; a snapshot is saved first.', 'persjay-graveyard' );
		} elseif ( $recent ) {
			$action = __( 'Leave it for now. It was written to recently. Find what writes to it, then mark it as in use or as a leftover.', 'persjay-graveyard' );
		} elseif ( 'high' === $confidence ) {
			$action = __( 'Safe to delete. A snapshot is saved first, so you can restore it.', 'persjay-graveyard' );
		} elseif ( 'resembles' === $owner_source ) {
			/* translators: %s: plugin name */
			$action = sprintf( __( 'Check whether %s still uses it. If it does, mark it as in use.', 'persjay-graveyard' ), $resembles );
		} elseif ( 'medium' === $confidence ) {
			$action = __( 'Check where it came from before deleting, then mark it as a leftover or as in use.', 'persjay-graveyard' );
		} else {
			$action = __( 'Leave it unless you know what created it.', 'persjay-graveyard' );
		}

		return array(
			'name'         => $table['name'],
			'rows'         => $table['rows'],
			'bytes'        => $table['bytes'],
			'confidence'   => $confidence,
			// Short summary, kept for the CLI, reports and older screens.
			'reason'       => $uncertainty[ $confidence ],
			'uncertainty'  => $uncertainty[ $confidence ],
			'evidence'     => $evidence,
			'owner'        => $owner,
			'owner_source' => $owner_source,
			'action'       => $action,
			'marked'       => $marked,
			'recent'       => (bool) $recent,
			'empty'        => (bool) $empty,
			'updated'      => $updated,
			'prefix'       => $segment,
		);
	}

	/* ------------------------------------------------------------------ helpers */

	/**
	 * Size of a file or folder in bytes (capped at 20,000 files so huge folders stay fast).
	 *
	 * @param string $path Absolute path.
	 * @return int
	 */
	public static function path_size( $path ) {
		if ( is_file( $path ) ) {
			return (int) filesize( $path );
		}
		if ( ! is_dir( $path ) ) {
			return 0;
		}

		$size  = 0;
		$count = 0;

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY
			);
			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$size += $file->getSize();
				}
				if ( ++$count >= 20000 ) {
					break;
				}
			}
		} catch ( Exception $e ) {
			return $size;
		}

		return (int) $size;
	}
}
