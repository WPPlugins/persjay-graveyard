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
	const IGNORE_OPTION = 'pjgy_ignored';
	const RESUME_HOOK   = 'pjgy_resume_lookups';
	const RESUME_MAX    = 20;     // Background passes per hour, a safety stop.
	const LOOKUP_CAP    = 12;     // New WordPress.org lookups per scan, to keep a scan fast.
	const CACHE_SECONDS = 604800; // 7 days.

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
		'wordfence'                 => array( 'wf' ),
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
	 * Registers the background pass that finishes WordPress.org lookups.
	 */
	public static function init() {
		add_action( self::RESUME_HOOK, array( __CLASS__, 'resume' ) );
	}

	/**
	 * Background pass: continues a scan that stopped at the lookup cap.
	 */
	public static function resume() {
		$last = self::last();
		if ( $last && empty( $last['pending'] ) ) {
			return;
		}
		self::run();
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
	 * Runs a full scan and stores the result.
	 *
	 * @return array
	 */
	public static function run() {
		self::flush_table_cache();

		$previous = self::last();

		$plugins = self::scan_plugins();
		$themes  = self::scan_themes();
		$orphans = self::find_orphan_tables();

		$pending = 0;
		foreach ( $plugins as $plugin ) {
			if ( 'pending' === $plugin['status'] ) {
				++$pending;
			}
		}

		$scan = array(
			'time'    => time(),
			'plugins' => $plugins,
			'themes'  => $themes,
			'orphans' => $orphans,
			'pending' => $pending,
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
		return is_array( $scan ) && isset( $scan['time'] ) ? $scan : null;
	}

	/* ------------------------------------------------------------------ plugins */

	/**
	 * Lists installed plugins with status and size.
	 *
	 * @return array[]
	 */
	private static function scan_plugins() {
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
				$info = self::lookup( $slug, $lookups );
				if ( null === $info ) {
					$entry['status'] = 'pending';
					$entry['note']   = __( 'Not checked yet. It finishes in the background, or scan again to continue.', 'persjay-graveyard' );
				} else {
					$entry = self::apply_lookup( $entry, $info, $data['Name'], isset( $data['AuthorName'] ) ? $data['AuthorName'] : $data['Author'] );
				}
			}

			$entry['autopsy'] = self::autopsy( $slug, $data );

			$result[ $file ] = $entry;
		}

		return $result;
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
	 * @return array|null
	 */
	private static function lookup( $slug, &$lookups ) {
		$key    = 'pjgy_wporg3_' . md5( $slug );
		$cached = get_transient( $key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		if ( $lookups >= (int) apply_filters( 'pjgy_lookup_cap', self::LOOKUP_CAP ) ) {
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
		$response = wp_remote_get( $url, array( 'timeout' => 8 ) );

		if ( is_wp_error( $response ) ) {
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
			$same  = self::names_compatible( $name, $wporg_name )
				|| $share >= 1
				|| ( $share >= 0.5 && '' !== trim( (string) $author ) && '' !== trim( (string) $wporg_author ) && self::authors_compatible( $author, $wporg_author ) );
		}

		// A closure is a serious verdict: the full name must match (WordPress.org gives no author for closed plugins, so a premium look-alike is told apart by name alone).
		if ( 'closed' === $info['state'] ) {
			$same = self::names_compatible( $name, $wporg_name ) && self::authors_compatible( $author, $wporg_author );
		}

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
	 * Does this table suffix (name without prefix) belong to a token?
	 *
	 * @param string $suffix Lower-case table suffix.
	 * @param string $token  Token.
	 * @return bool
	 */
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

	public static function suffix_matches( $suffix, $token ) {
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

		$active = array( get_stylesheet(), get_template() );
		$result = array();

		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$result[ $stylesheet ] = array(
				'slug'    => $stylesheet,
				'name'    => $theme->get( 'Name' ),
				'version' => $theme->get( 'Version' ),
				'active'  => in_array( $stylesheet, $active, true ),
				'size'    => self::path_size( $theme->get_stylesheet_directory() ),
			);
		}

		return $result;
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

		foreach ( $rows as $row ) {
			$name   = $row['Name'];
			$suffix = substr( $name, strlen( $base ) );

			if ( is_multisite() ) {
				$suffix = preg_replace( '/^\d+_/', '', $suffix );
			}

			$suffix_lc = strtolower( $suffix );
			$skip      = in_array( $suffix_lc, self::CORE_TABLES, true ) || 'pjgy_snapshot_data' === $suffix_lc;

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
		foreach ( get_plugins() as $file => $data ) {
			foreach ( self::tokens_for( self::slug_from_file( $file ), $data ) as $token ) {
				$claims[] = $token;
			}
		}
		foreach ( get_mu_plugins() as $file => $data ) {
			foreach ( self::tokens_for( self::slug_from_file( $file ), $data ) as $token ) {
				$claims[] = $token;
			}
		}
		// Themes can own tables too.
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$claims[] = strtolower( str_replace( '-', '_', $stylesheet ) );
		}

		/**
		 * Lets other code claim table-name tokens so matching tables are not reported as orphaned.
		 *
		 * @param string[] $claims Tokens.
		 */
		$claims = apply_filters( 'pjgy_table_claims', array_unique( $claims ) );

		$orphans = array();
		$ignored = self::ignored( 'table' );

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
			if ( $claimed ) {
				continue;
			}

			$segment = strtok( $table['suffix'], '_' );
			$confidence = 'low';
			$reason     = __( 'Generic name with no plugin-style prefix. It may belong to another application sharing this database.', 'persjay-graveyard' );

			if ( false !== strpos( $table['suffix'], '_' ) && strlen( $segment ) >= 4 ) {
				$confidence = 'medium';
				$reason     = __( 'Plugin-style name, but no installed plugin matches it.', 'persjay-graveyard' );

				$like = $wpdb->esc_like( $segment . '_' ) . '%';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
				if ( $found > 0 ) {
					$confidence = 'high';
					$reason     = __( 'No installed plugin matches it, and options with the same name prefix are also left behind.', 'persjay-graveyard' );

					// A name that merely resembles an installed plugin is never high confidence.
					foreach ( $claims as $token ) {
						if ( strlen( $token ) >= 4 && ( 0 === strpos( $token, $segment ) || 0 === strpos( $segment, $token ) ) ) {
							$confidence = 'medium';
							$reason     = __( 'Its name resembles an installed plugin, so it may still be in use. Check before deleting.', 'persjay-graveyard' );
							break;
						}
					}
				}
			}

			$orphans[] = array(
				'name'       => $table['name'],
				'rows'       => $table['rows'],
				'bytes'      => $table['bytes'],
				'confidence' => $confidence,
				'reason'     => $reason,
			);
		}

		usort(
			$orphans,
			static function ( $a, $b ) {
				return $b['bytes'] <=> $a['bytes'];
			}
		);

		return $orphans;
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
