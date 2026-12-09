<?php
/**
 * Burial snapshots: save tables before they are deleted, list them, restore them, expire them.
 *
 * Format: a folder per snapshot holding meta.json and data.ndjson(.gz). Each data line is JSON:
 *   {"table":"wp_x","create":"CREATE TABLE ..."}   one per table
 *   {"table":"wp_x","row":{"col":"value"|null|{"b64":"..."}}}
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

final class PJGY_Snapshots {

	const KEEP_DAYS = 30;
	const PINNED     = 'pjgy_pinned'; // Snapshot id => time pinned. Pinned snapshots never expire.
	const MAX_PINNED = 10;
	const BATCH     = 500;
	const PART_BYTES = 4194304; // Uncompressed bytes per data file.
	const VERIFIED   = 'pjgy_verified';
	const KEPT       = 'pjgy_snapshot_kept'; // Snapshot id => tables it saved that cleanup then kept.
	const RESTORE_LOCK  = 'pjgy_restore_lock';
	const RESTORE_STALE = 600;      // A restore lock not refreshed for this long belongs to a stopped request.
	const TEMP_PREFIX   = 'pjgyr_'; // Temporary tables a restore builds, then renames into place.
	const INSERT_ROWS   = 250;      // Rows per INSERT when restoring.
	const INSERT_BYTES  = 524288;   // Approximate value bytes per INSERT when restoring.

	/**
	 * Token of the restore running in this request, if any.
	 *
	 * @var string|null
	 */
	private static $restoring = null;

	/**
	 * Registers snapshots and recovery for every plan.
	 */
	public static function init() {
		add_filter( 'pjgy_snapshot_provider', array( __CLASS__, 'provider' ) );
		add_filter( 'pjgy_admin_tabs', array( __CLASS__, 'tabs' ) );
		add_action( 'pjgy_render_tab_snapshots', array( __CLASS__, 'render' ) );
		add_action( 'pjgy_render_tab_snapshot-settings', array( __CLASS__, 'render_settings' ) );
		add_action( 'admin_post_pjgy_snapshot_storage', array( __CLASS__, 'save_storage' ) );
		add_action( 'admin_post_pjgy_download_snapshot', array( __CLASS__, 'handle_download' ) );
		add_action( 'admin_post_pjgy_import_snapshot', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_pjgy_restore', array( __CLASS__, 'handle_restore' ) );
		add_action( 'admin_post_pjgy_delete_snapshot', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_pjgy_verify_snapshot', array( __CLASS__, 'handle_verify' ) );
		add_action( 'admin_post_pjgy_pin_snapshot', array( __CLASS__, 'handle_pin' ) );
		add_action( 'pjgy_purge_snapshots', array( __CLASS__, 'purge' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * Schedules the daily purge of expired snapshots.
	 *
	 * Runs on init, not plugins_loaded: scheduling fires the cron_schedules filter, and other
	 * plugins translate their schedule names there, which must not happen before init.
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( 'pjgy_purge_snapshots' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'pjgy_purge_snapshots' );
		}
	}

	/**
	 * Provides automatic snapshots on every plan.
	 *
	 * @param object|null $provider Current provider.
	 * @return object|null
	 */
	public static function provider( $provider ) {
		return new self();
	}

	/**
	 * Registers the Snapshots tab.
	 *
	 * @param string[] $tabs Tabs.
	 * @return string[]
	 */
	public static function tabs( $tabs ) {
		$tabs['snapshots'] = __( 'Snapshots', 'persjay-graveyard' );
		$tabs['snapshot-settings'] = __( 'Settings', 'persjay-graveyard' );
		return $tabs;
	}


	/* ------------------------------------------------------------------ files */

	/**
	 * Direct filesystem access for the private snapshot folders this plugin creates.
	 *
	 * @return WP_Filesystem_Direct
	 */
	public static function filesystem() {
		static $fs = null;
		if ( null === $fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$fs = new WP_Filesystem_Direct( null );
		}
		return $fs;
	}

	/**
	 * Buffers snapshot lines and saves them as numbered data files of about PART_BYTES each.
	 *
	 * @param string $dir Snapshot folder.
	 * @param bool   $gz  Compress each data file.
	 * @return array { write: callable, finish: callable, parts: callable }
	 */
	private static function data_writer( $dir, $gz ) {
		$state = (object) array(
			'buffer' => '',
			'parts'  => 0,
			'ok'     => true,
		);
		$flush = static function () use ( $state, $dir, $gz ) {
			if ( ! $state->ok || '' === $state->buffer ) {
				return $state->ok;
			}
			$payload   = $gz ? gzencode( $state->buffer, 6 ) : $state->buffer;
			$name      = sprintf( 'data-%04d.ndjson%s', $state->parts + 1, $gz ? '.gz' : '' );
			$state->ok = false !== $payload && self::filesystem()->put_contents( $dir . '/' . $name, $payload, 0600 );
			if ( $state->ok ) {
				++$state->parts;
			}
			$state->buffer = '';
			return $state->ok;
		};
		return array(
			'write'  => static function ( array $line ) use ( $state, $flush ) {
				$json = wp_json_encode( $line );
				if ( false === $json || ! $state->ok ) {
					return false;
				}
				$state->buffer .= $json . "\n";
				return strlen( $state->buffer ) < self::PART_BYTES || $flush();
			},
			'finish' => $flush,
			'parts'  => static function () use ( $state ) {
				return $state->parts;
			},
		);
	}

	/**
	 * Data file names of a snapshot, in order. Snapshots from before 0.3.0 have one file.
	 *
	 * @param array $meta Snapshot meta.
	 * @return string[]
	 */
	private static function data_files( array $meta ) {
		$ext = ! empty( $meta['gz'] ) ? '.gz' : '';
		if ( ! isset( $meta['parts'] ) ) {
			return array( 'data.ndjson' . $ext );
		}
		$files = array();
		for ( $i = 1; $i <= (int) $meta['parts']; ++$i ) {
			$files[] = sprintf( 'data-%04d.ndjson%s', $i, $ext );
		}
		return $files;
	}

	/**
	 * Lines of one data file, or null when it cannot be read.
	 *
	 * @param string $path File path.
	 * @param bool   $gz   Whether the file is compressed.
	 * @return string[]|null
	 */
	private static function read_lines( $path, $gz ) {
		$raw = is_file( $path ) ? self::filesystem()->get_contents( $path ) : false;
		if ( false === $raw ) {
			return null;
		}
		if ( $gz ) {
			$raw = gzdecode( $raw );
			if ( false === $raw ) {
				return null;
			}
		}
		return explode( "\n", $raw );
	}

	/* ------------------------------------------------------------------ consistency */

	/**
	 * Current checksum of each table, or null if one cannot be read.
	 *
	 * @param string[] $tables Table names.
	 * @return array|null table => checksum
	 */
	public static function checksums( array $tables ) {
		global $wpdb;
		$out = array();
		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$row = $wpdb->get_row( $wpdb->prepare( 'CHECKSUM TABLE %i', $table ), ARRAY_N );
			if ( ! $row || ! isset( $row[1] ) ) {
				return null;
			}
			$out[ $table ] = (string) $row[1];
		}
		return $out;
	}

	/**
	 * Columns that page through a table in a stable order: the primary key, or every column.
	 *
	 * @param string $table   Table name.
	 * @param bool   $primary Set to true when the columns are the primary key.
	 * @return string[]
	 */
	private static function order_columns( $table, &$primary = false ) {
		global $wpdb;
		$cols = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SHOW KEYS FROM %i WHERE Key_name = 'PRIMARY'", $table ), ARRAY_A ) as $key ) {
			$cols[ (int) $key['Seq_in_index'] ] = (string) $key['Column_name'];
		}
		ksort( $cols );
		$primary = (bool) $cols;
		if ( ! $cols ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$cols = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		}
		return array_values( array_map( 'strval', $cols ) );
	}

	/**
	 * The primary key values of a row, to read on from. Null when a value cannot be sent as text
	 * (binary keys); reading then continues by offset, which gives the same rows.
	 *
	 * @param array    $row   Row.
	 * @param string[] $order Primary key columns.
	 * @return string[]|null
	 */
	private static function key_after( array $row, array $order ) {
		$key = array();
		foreach ( $order as $col ) {
			if ( ! isset( $row[ $col ] ) || ! mb_check_encoding( (string) $row[ $col ], 'UTF-8' ) ) {
				return null;
			}
			$key[] = (string) $row[ $col ];
		}
		return $key;
	}

	/* ------------------------------------------------------------------ storage */

	/**
	 * Absolute path of the protected snapshot folder, created on first use.
	 *
	 * @return string|WP_Error
	 */
	public static function base_dir( $requested_root = null, $check_only = false ) {
		$docroot = ! empty( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) ) : false;
		$root    = defined( 'PJGY_SNAPSHOT_PRIVATE_ROOT' ) ? PJGY_SNAPSHOT_PRIVATE_ROOT : ( null === $requested_root ? get_option( 'pjgy_snapshot_private_root', '' ) : $requested_root );
		$root    = $root ?: ( $docroot ? dirname( $docroot ) : '' );
		$root    = $root ? realpath( $root ) : false;
		$error   = new WP_Error( 'pjgy_private_storage', __( 'Private snapshot storage is unavailable. Choose an existing writable directory outside all web roots in Persjay Graveyard Settings.', 'persjay-graveyard' ) );

		if ( ! $root || ! is_dir( $root ) ) {
			return $error;
		}

		// Include the database and site prefix so sites sharing a server stay separate.
		global $wpdb;
		$id  = hash( 'sha256', ABSPATH . '|' . DB_NAME . '|' . $wpdb->prefix );
		$dir = trailingslashit( $root ) . 'graveyard-private-' . $id;
		$uploads = wp_upload_dir( null, false );
		$upload_root = ! empty( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
		foreach ( array( $docroot, realpath( ABSPATH ), realpath( WP_CONTENT_DIR ), $upload_root ) as $public ) {
			if ( $public && 0 === strpos( strtolower( wp_normalize_path( $dir ) . '/' ), strtolower( trailingslashit( wp_normalize_path( $public ) ) ) ) ) {
				return $error;
			}
		}

		$key     = get_option( 'pjgy_dir_key' );
		$legacy  = is_string( $key ) && preg_match( '/^[a-z0-9]{16}$/D', $key ) && ! empty( $uploads['basedir'] )
			? trailingslashit( $uploads['basedir'] ) . 'graveyard-snapshots-' . $key
			: '';

		if ( is_link( $dir ) || ( $legacy && is_link( $legacy ) ) ) {
			return $error;
		}
		if ( $check_only ) {
			$target = file_exists( $dir ) ? $dir : $root;
			return is_dir( $target ) && is_readable( $target ) && wp_is_writable( $target ) ? $dir : $error;
		}
		if ( $legacy && is_dir( $legacy ) && glob( $legacy . '/*', GLOB_ONLYDIR ) ) {
			// Move the whole directory so existing IDs, metadata, and archives stay together.
			if ( ( file_exists( $dir ) || ! @rename( $legacy, $dir ) ) && is_dir( $legacy ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected -- Moves this plugin's own legacy snapshot folder to private storage.
				return new WP_Error( 'pjgy_snapshot_migration', __( 'Existing snapshots could not be moved to private storage. Ask your host to move the legacy snapshot directory to the private location before running cleanup.', 'persjay-graveyard' ) );
			}
		}
		// Check first: on many hosts the folder above the web root exists but is not writable, and mkdir() would warn.
		if ( ! is_dir( $dir ) && ( ! wp_is_writable( $root ) || ! mkdir( $dir, 0700 ) ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			return $error;
		}
		if ( ! is_readable( $dir ) || ! wp_is_writable( $dir ) ) {
			return $error;
		}

		return $dir;
	}

	/** Database rows contain archive chunks, with a manifest published last. */
	private static function storage_table() {
		global $wpdb;
		return $wpdb->prefix . 'pjgy_snapshot_data';
	}

	private static function database_mode( $prepare = false ) {
		$mode = get_option( 'pjgy_snapshot_storage', 'automatic' );
		if ( 'automatic' !== $mode ) {
			return 'files' !== $mode;
		}
		return ! class_exists( 'ZipArchive' ) || is_wp_error( self::base_dir( null, ! $prepare ) );
	}

	private static function staging_base() {
		$root = realpath( sys_get_temp_dir() );
		if ( $root ) {
			$path = trailingslashit( $root ) . 'graveyard-' . wp_generate_password( 32, false, false );
			$public_paths = array( ABSPATH, WP_CONTENT_DIR, wp_upload_dir( null, false )['basedir'] );
			if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) ) {
				$public_paths[] = sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) );
			}
			foreach ( $public_paths as $public ) {
				$public = $public ? realpath( $public ) : false;
				if ( $public && 0 === stripos( wp_normalize_path( $path ) . '/', trailingslashit( wp_normalize_path( $public ) ) ) ) {
					return new WP_Error( 'pjgy_stage', __( 'The server temporary directory is public. Configure a private PHP temporary directory.', 'persjay-graveyard' ) );
				}
			}
			if ( @mkdir( $path, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a private directory atomically with owner-only access.
				register_shutdown_function( static function () use ( $path ) {
					self::remove_dir( $path );
				} );
				return $path;
			}
		}
		return new WP_Error( 'pjgy_stage', __( 'Could not create private temporary snapshot storage.', 'persjay-graveyard' ) );
	}

	private static function save_database( $id, $dir, array $meta ) {
		global $wpdb;
		$table = self::storage_table();
		$error = new WP_Error( 'pjgy_database_snapshot', __( 'Could not verify the database snapshot. Cleanup stopped. Check database permissions and available storage.', 'persjay-graveyard' ) );
		if ( ! self::database_exists() ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			dbDelta(
				"CREATE TABLE {$table} (
  snapshot_id varchar(32) NOT NULL,
  filename varchar(255) NOT NULL,
  part int unsigned NOT NULL,
  payload mediumblob NOT NULL,
  PRIMARY KEY  (snapshot_id,part),
  KEY filename (filename(32))
) ENGINE=InnoDB {$charset_collate};"
			);
			if ( ! self::database_exists() ) {
				return $error;
			}
		}
		$lock = 'graveyard:' . md5( DB_NAME . '|' . $table );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locks and transactions keep a snapshot complete; they cannot be cached.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return $error;
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshot storage table owned by this plugin; it must be read fresh, so results are not cached.
			$used = $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(OCTET_LENGTH(payload)), 0) FROM %i', $table ) );
			if ( null === $used ) {
				return $error;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locks and transactions keep a snapshot complete; they cannot be cached.
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return $error;
			}
			$result = self::write_database( $id, $dir, $meta, 256 * 1024 * 1024 - (int) $used );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locks and transactions keep a snapshot complete; they cannot be cached.
			return false !== $wpdb->query( 'COMMIT' ) ? $result : $error;
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locks and transactions keep a snapshot complete; they cannot be cached.
			$wpdb->query( 'ROLLBACK' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Locks and transactions keep a snapshot complete; they cannot be cached.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function write_database( $id, $dir, array $meta, $remaining ) {
		global $wpdb;
		$table = self::storage_table();
		$error = new WP_Error( 'pjgy_database_snapshot', __( 'Could not save the complete database snapshot. Free space by deleting older snapshots or check database permissions.', 'persjay-graveyard' ) );
		$files = array();
		$bytes = 0;
		$part  = 0;
		foreach ( new FilesystemIterator( $dir ) as $file ) {
			$name = $file->getFilename();
			if ( 'meta.json' === $name ) {
				continue;
			}
			$cap      = min( $remaining, 64 * MB_IN_BYTES );
			$contents = $file->getSize() <= $cap ? self::filesystem()->get_contents( $file->getPathname() ) : false;
			if ( false === $contents ) {
				return $error;
			}
			$files[ $name ] = 0;
			$length         = strlen( $contents );
			for ( $offset = 0; $offset < $length; $offset += 65536 ) {
				$chunk  = substr( $contents, $offset, 65536 );
				$bytes += strlen( $chunk );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshot storage table owned by this plugin; it must be read fresh, so results are not cached.
				if ( $bytes > $cap || 1 !== $wpdb->insert( $table, array( 'snapshot_id' => $id, 'filename' => $name, 'part' => ++$part, 'payload' => $chunk ) ) ||
					$chunk !== $wpdb->get_var( $wpdb->prepare( 'SELECT payload FROM %i WHERE snapshot_id = %s AND part = %d', $table, $id, $part ) ) ) {
					return $error;
				}
				++$files[ $name ];
			}
			unset( $contents );
		}
		$meta['bytes'] = $bytes;
		$meta['files'] = $files;
		$manifest = wp_json_encode( $meta );
		if ( ! $part || count( $files ) !== iterator_count( new FilesystemIterator( $dir ) ) - 1 || ! $manifest || $bytes + strlen( $manifest ) > $remaining ||
			1 !== $wpdb->insert( $table, array( 'snapshot_id' => $id, 'filename' => '', 'part' => 0, 'payload' => $manifest ) ) || // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshot storage table owned by this plugin; it must be read fresh, so results are not cached.
			$manifest !== self::database_manifest( $id ) ) {
			return $error;
		}
		return $id;
	}

	private static function database_exists() {
		global $wpdb;
		$table = self::storage_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshot storage table owned by this plugin; it must be read fresh, so results are not cached.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	private static function database_manifest( $id ) {
		global $wpdb;
		$table = self::storage_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshot storage table owned by this plugin; it must be read fresh, so results are not cached.
		return $wpdb->get_var( $wpdb->prepare( 'SELECT payload FROM %i WHERE snapshot_id = %s AND part = 0', $table, $id ) );
	}

	private static function stage_database( $id, array $files ) {
		global $wpdb;
		$base = self::staging_base();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$table = self::storage_table();
		$dir   = $base . '/' . $id;
		$error = new WP_Error( 'pjgy_snapshot_read', __( 'Could not read the complete database snapshot.', 'persjay-graveyard' ) );
		if ( ! mkdir( $dir, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a private directory atomically with owner-only access.
			return $error;
		}
		$part = 0;
		foreach ( $files as $name => $count ) {
			if ( ! self::archive_entry( $name ) || $count < 0 ) {
				return $error;
			}
			$contents = '';
			for ( $index = 0; $index < $count; ++$index ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshot storage table owned by this plugin; it must be read fresh, so results are not cached.
				$chunk = $wpdb->get_var( $wpdb->prepare( 'SELECT payload FROM %i WHERE snapshot_id = %s AND filename = %s AND part = %d', $table, $id, $name, ++$part ) );
				if ( ! is_string( $chunk ) ) {
					return $error;
				}
				$contents .= $chunk;
			}
			if ( ! self::filesystem()->put_contents( $dir . '/' . $name, $contents, 0600 ) ) {
				return $error;
			}
			unset( $contents );
		}
		return $base;
	}

	private static function archive_entry( $name ) {
		return preg_match( '/^(data(-[0-9]{4})?[.]ndjson([.]gz)?|theme-[a-zA-Z0-9_.-]+[.]zip)$/D', $name );
	}

	/**
	 * SHA-256 of every data file and theme archive in a snapshot folder, recorded in the
	 * snapshot's meta so its integrity can be checked again later.
	 *
	 * @param string $dir Snapshot folder.
	 * @return string[] file name => hash
	 */
	private static function hash_files( $dir ) {
		$hashes = array();
		foreach ( new FilesystemIterator( $dir ) as $file ) {
			$name = $file->getFilename();
			if ( self::archive_entry( $name ) ) {
				$hashes[ $name ] = (string) hash_file( 'sha256', $file->getPathname() );
			}
		}
		ksort( $hashes );
		return $hashes;
	}

	private static function save_zip( $id, $dir ) {
		$error = new WP_Error( 'pjgy_snapshot_zip', __( 'Could not create and verify the private ZIP snapshot.', 'persjay-graveyard' ) );
		$zip = new ZipArchive();
		$archive = $dir . '/snapshot.zip';
		if ( true !== $zip->open( $archive, ZipArchive::CREATE | ZipArchive::EXCL ) ) {
			self::remove_dir( $dir );
			return $error;
		}
		$hashes = array();
		foreach ( new FilesystemIterator( $dir ) as $file ) {
			$name = $file->getFilename();
			if ( ! self::archive_entry( $name ) ) {
				continue;
			}
			$hashes[ $name ] = hash_file( 'sha256', $file->getPathname() );
			if ( ! $hashes[ $name ] || ! $zip->addFile( $file->getPathname(), $name ) ) {
				$zip->close();
				self::remove_dir( $dir );
				return $error;
			}
		}
		if ( ! $zip->close() || true !== $zip->open( $archive, ZipArchive::CHECKCONS ) ) {
			self::remove_dir( $dir );
			return $error;
		}
		foreach ( $hashes as $name => $expected ) {
			$stream = $zip->getStream( $name );
			$hash = hash_init( 'sha256' );
			if ( $stream ) {
				hash_update_stream( $hash, $stream );
				fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream snapshot data without loading the full archive into memory.
			}
			if ( ! $stream || $expected !== hash_final( $hash ) ) {
				$zip->close();
				self::remove_dir( $dir );
				return $error;
			}
		}
		$zip->close();
		foreach ( array_keys( $hashes ) as $name ) {
			wp_delete_file( $dir . '/' . $name );
		}
		return $id;
	}

	private static function stage_zip( $archive, $id ) {
		$base = self::staging_base();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$error = new WP_Error( 'pjgy_snapshot_zip', __( 'Could not read the private ZIP snapshot.', 'persjay-graveyard' ) );
		if ( ! class_exists( 'ZipArchive' ) || ! mkdir( $base . '/' . $id, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a private directory atomically with owner-only access.
			return $error;
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive, ZipArchive::CHECKCONS ) ) {
			return $error;
		}
		try {
			for ( $index = 0; $index < $zip->numFiles; ++$index ) {
				$entry = $zip->statIndex( $index );
				if ( ! $entry || ! self::archive_entry( $entry['name'] ) ) {
					return $error;
				}
				$target = $base . '/' . $id . '/' . $entry['name'];
				if ( file_exists( $target ) || ! $zip->extractTo( $base . '/' . $id, $entry['name'] ) || ! is_file( $target ) || (int) $entry['size'] !== (int) filesize( $target ) ) {
					return $error;
				}
			}
		} finally {
			$zip->close();
		}
		return $base;
	}

	public static function save_storage() {
		check_admin_referer( 'pjgy_snapshot_storage' );
		if ( ! current_user_can( PJGY_Cleanup::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to change snapshot storage.', 'persjay-graveyard' ), '', array( 'response' => 403 ) );
		}
		$mode = isset( $_POST['storage'] ) && is_string( $_POST['storage'] ) ? sanitize_key( wp_unslash( $_POST['storage'] ) ) : '';
		$checking = isset( $_POST['check_storage'] );
		if ( $checking ) {
			$mode = 'files';
		}
		if ( in_array( $mode, array( 'automatic', 'database', 'files' ), true ) ) {
			$root = isset( $_POST['private_root'] ) && is_string( $_POST['private_root'] ) ? sanitize_text_field( wp_unslash( $_POST['private_root'] ) ) : '';
			$previous_root = (string) get_option( 'pjgy_snapshot_private_root', '' );
			$location = 'files' === $mode ? self::base_dir( null, $checking ) : self::staging_base();
			if ( 'files' === $mode && ! defined( 'PJGY_SNAPSHOT_PRIVATE_ROOT' ) && $root !== $previous_root ) {
				$current = self::base_dir( null, $checking );
				if ( ( ! is_wp_error( $current ) && glob( $current . '/*/meta.json' ) ) || ( is_wp_error( $current ) && $previous_root ) ) {
					$location = new WP_Error( 'pjgy_snapshot_location', __( 'The current ZIP location may contain snapshots. Keep this location until those snapshots have been restored or expired.', 'persjay-graveyard' ) );
				} elseif ( '' !== $root && ( ! preg_match( '~^(?:/|[a-zA-Z]:[/\\\\])~', $root ) || false !== strpos( $root, chr( 0 ) ) || ! realpath( $root ) ) ) {
					$location = new WP_Error( 'pjgy_snapshot_location', __( 'That folder was not found. Use an existing server folder or leave the field blank to try the suggested location.', 'persjay-graveyard' ) );
				} else {
					$location = self::base_dir( $root, $checking );
				}
			}
			if ( 'files' === $mode && ! class_exists( 'ZipArchive' ) ) {
				$location = new WP_Error( 'pjgy_zip', __( 'Private ZIP storage requires the PHP ZIP extension.', 'persjay-graveyard' ) );
			}
			if ( is_wp_error( $location ) ) {
				self::flash( 'error', $location->get_error_message() . ' ' . __( 'You can use Database storage and download a ZIP from Snapshots.', 'persjay-graveyard' ) );
			} elseif ( $checking ) {
				self::flash( 'success', __( 'The folder passed the access check. Select Private ZIP files and save to use it.', 'persjay-graveyard' ) );
			} else {
				if ( 'files' === $mode && ! defined( 'PJGY_SNAPSHOT_PRIVATE_ROOT' ) ) {
					update_option( 'pjgy_snapshot_private_root', '' === $root ? '' : realpath( $root ), false );
				}
				update_option( 'pjgy_snapshot_storage', $mode, false );
				self::flash( 'success', __( 'Snapshot storage updated.', 'persjay-graveyard' ) );
			}
		}
		wp_safe_redirect( PJGY_Admin::page_url( 'snapshot-settings' ) );
		exit;
	}

	/**
	 * Saves the given tables. Returns the snapshot id, or a WP_Error (the caller then deletes nothing).
	 *
	 * @param string[] $tables Table names.
	 * @param string   $label  Short label.
	 * @return string|WP_Error
	 */
	public function create( array $tables, $label = '' ) {
		global $wpdb;

		self::raise_limits();
		$database = self::database_mode( true );
		if ( ! $database && ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'pjgy_zip', __( 'Private ZIP storage requires the PHP ZIP extension.', 'persjay-graveyard' ) );
		}
		$base = $database ? self::staging_base() : self::base_dir();
		if ( is_wp_error( $base ) ) {
			return $base;
		}

		$id  = gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 6, false, false ) );
		$dir = $base . '/' . $id;
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'pjgy_mkdir', __( 'Could not create the snapshot folder.', 'persjay-graveyard' ) );
		}

		$gz     = function_exists( 'gzencode' ) && function_exists( 'gzdecode' );
		$writer = self::data_writer( $dir, $gz );
		$write  = $writer['write'];

		$max_bytes = (int) apply_filters( 'pjgy_snapshot_max_bytes', 200 * MB_IN_BYTES );
		$written   = 0;
		$row_total = 0;
		$per_table = array();
		$error     = null;

		// Remember each table's checksum, then read all rows inside one consistent snapshot, in key order.
		$checksums = self::checksums( $tables );
		if ( null === $checksums ) {
			$error = new WP_Error( 'pjgy_read', __( 'Could not check the selected tables before saving them.', 'persjay-graveyard' ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$in_transaction = ! $error && false !== $wpdb->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT' );

		foreach ( ( $error ? array() : $tables ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Reads the table definition (SHOW CREATE TABLE); nothing is changed.
			$create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );
			if ( ! $create || empty( $create[1] ) ) {
				$error = new WP_Error( 'pjgy_create', sprintf( /* translators: %s: table */ __( 'Could not read the structure of %s.', 'persjay-graveyard' ), $table ) );
				break;
			}
			if ( false === $write( array( 'table' => $table, 'create' => $create[1] ) ) ) {
				$error = new WP_Error( 'pjgy_write', __( 'Could not write to the snapshot file.', 'persjay-graveyard' ) );
				break;
			}

			$primary    = false;
			$order      = self::order_columns( $table, $primary );
			if ( ! $order ) {
				$error = new WP_Error( 'pjgy_read', sprintf( /* translators: %s: table */ __( 'Could not read the rows of %s.', 'persjay-graveyard' ), $table ) );
				break;
			}
			$table_rows = 0;
			$offset     = 0;
			$after      = null; // Primary key of the last row read.
			do {
				// Pages after the first continue after the last key read, so every page costs the same
				// however deep it is. The table and every column are identifiers (%i), one per column.
				if ( null === $after ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
					$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY ' . implode( ',', array_fill( 0, count( $order ), '%i' ) ) . ' LIMIT %d OFFSET %d', array_merge( array( $table ), $order, array( self::BATCH, $offset ) ) ), ARRAY_A );
				} elseif ( 1 === count( $order ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i > %s ORDER BY %i LIMIT %d', $table, $order[0], $after[0], $order[0], self::BATCH ), ARRAY_A );
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
					$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE (' . implode( ',', array_fill( 0, count( $order ), '%i' ) ) . ') > (' . implode( ',', array_fill( 0, count( $order ), '%s' ) ) . ') ORDER BY ' . implode( ',', array_fill( 0, count( $order ), '%i' ) ) . ' LIMIT %d', array_merge( array( $table ), $order, $after, $order, array( self::BATCH ) ) ), ARRAY_A );
				}
				if ( null === $rows || '' !== $wpdb->last_error ) {
					$error = new WP_Error( 'pjgy_read', sprintf( /* translators: %s: table */ __( 'Could not read the rows of %s.', 'persjay-graveyard' ), $table ) );
					break 2;
				}
				foreach ( $rows as $row ) {
					$line = array( 'table' => $table, 'row' => self::encode_row( $row ) );
					if ( false === $write( $line ) ) {
						$error = new WP_Error( 'pjgy_write', __( 'Could not write to the snapshot file.', 'persjay-graveyard' ) );
						break 3;
					}
					++$row_total;
					++$table_rows;
					$written += strlen( implode( '', array_map( 'strval', $row ) ) );
					if ( $written > $max_bytes ) {
						$error = new WP_Error( 'pjgy_too_big', __( 'The selected tables are too large to snapshot.', 'persjay-graveyard' ) );
						break 3;
					}
				}
				$offset += self::BATCH;
				$after   = $primary && $rows ? self::key_after( end( $rows ), $order ) : null;
			} while ( count( $rows ) === self::BATCH );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) !== $table_rows ) {
				$error = new WP_Error( 'pjgy_changed', __( 'A selected table changed while it was being saved, so nothing was deleted. Try again.', 'persjay-graveyard' ) );
				break;
			}
			$per_table[ $table ] = $table_rows;
		}

		if ( $in_transaction ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( 'COMMIT' );
		}
		if ( ! $error && self::checksums( $tables ) !== $checksums ) {
			$error = new WP_Error( 'pjgy_changed', __( 'A selected table changed while it was being saved, so nothing was deleted. Try again.', 'persjay-graveyard' ) );
		}

		if ( ! $error && ! $writer['finish']() ) {
			$error = new WP_Error( 'pjgy_write', __( 'Could not finish the snapshot file.', 'persjay-graveyard' ) );
		}

		if ( $error ) {
			self::remove_dir( $dir );
			return $error;
		}

		$meta = array(
			'id'      => $id,
			'created' => time(),
			'label'   => sanitize_text_field( $label ),
			'tables'  => array_values( $tables ),
			'rows'    => $row_total,
			'gz'      => $gz,
			'parts'   => $writer['parts'](),
			'checksums' => $checksums,
			'table_rows' => $per_table,
			'hashes'  => self::hash_files( $dir ),
			'format'  => 2,
			'site'    => home_url(),
			'prefix'  => $wpdb->base_prefix,
			'version' => PJGY_VERSION,
		);
		$json = wp_json_encode( $meta );
		if ( false === $json || ! self::filesystem()->put_contents( $dir . '/meta.json', $json, 0600 ) ) {
			self::remove_dir( $dir );
			return new WP_Error( 'pjgy_write', __( 'Could not save snapshot metadata, so nothing was deleted.', 'persjay-graveyard' ) );
		}

		if ( $database ) {
			$result = self::save_database( $id, $dir, $meta );
			self::remove_dir( $dir );
			return $result;
		}
		return self::save_zip( $id, $dir );
	}

	/**
	 * Saves non-table data before it is removed: options, scheduled tasks and whole themes.
	 *
	 * @param array  $extras { options: string[] names, cron: array[] events, themes: string[] slugs }.
	 * @param string $label  Short label.
	 * @return string|WP_Error Snapshot id.
	 */
	public function create_extras( array $extras, $label = '' ) {
		global $wpdb;

		$names  = isset( $extras['options'] ) ? array_values( array_unique( array_map( 'strval', (array) $extras['options'] ) ) ) : array();
		$cron   = isset( $extras['cron'] ) ? array_values( (array) $extras['cron'] ) : array();
		$themes = isset( $extras['themes'] ) ? array_values( array_unique( array_map( 'strval', (array) $extras['themes'] ) ) ) : array();

		if ( ! $names && ! $cron && ! $themes ) {
			return new WP_Error( 'pjgy_empty', __( 'There is nothing to save.', 'persjay-graveyard' ) );
		}
		if ( $themes && ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'pjgy_zip', __( 'This server cannot create zip files, so themes cannot be saved before removal.', 'persjay-graveyard' ) );
		}

		$database = self::database_mode( true );
		if ( ! $database && ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'pjgy_zip', __( 'Private ZIP storage requires the PHP ZIP extension.', 'persjay-graveyard' ) );
		}
		$base = $database ? self::staging_base() : self::base_dir();
		if ( is_wp_error( $base ) ) {
			return $base;
		}

		$id  = gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 6, false, false ) );
		$dir = $base . '/' . $id;
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'pjgy_mkdir', __( 'Could not create the snapshot folder.', 'persjay-graveyard' ) );
		}

		$gz     = function_exists( 'gzencode' ) && function_exists( 'gzdecode' );
		$writer = self::data_writer( $dir, $gz );
		$write  = $writer['write'];

		$blog  = get_current_blog_id();
		$count = 0;
		$error = null;

		foreach ( array_chunk( $names, 200 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name IN (" . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', $chunk ), ARRAY_A );
			if ( null === $rows ) {
				$error = new WP_Error( 'pjgy_read', __( 'Could not read the options to save.', 'persjay-graveyard' ) );
				break;
			}
			foreach ( $rows as $row ) {
				if ( false === $write( array( 'option' => array_merge( array( 'blog' => $blog ), self::encode_row( $row ) ) ) ) ) {
					$error = new WP_Error( 'pjgy_write', __( 'Could not write to the snapshot file.', 'persjay-graveyard' ) );
					break 2;
				}
				++$count;
			}
		}

		if ( ! $error ) {
			foreach ( $cron as $event ) {
				$line = array(
					'blog'      => $blog,
					'hook'      => (string) $event['hook'],
					'timestamp' => (int) $event['timestamp'],
					'schedule'  => isset( $event['schedule'] ) ? $event['schedule'] : false,
					'interval'  => isset( $event['interval'] ) ? (int) $event['interval'] : 0,
					'args'      => isset( $event['args'] ) ? $event['args'] : array(),
				);
				if ( false === $write( array( 'cron' => $line ) ) ) {
					$error = new WP_Error( 'pjgy_write', __( 'Could not write to the snapshot file.', 'persjay-graveyard' ) );
					break;
				}
				++$count;
			}
		}

		if ( ! $error && ! $writer['finish']() ) {
			$error = new WP_Error( 'pjgy_write', __( 'Could not finish the snapshot file.', 'persjay-graveyard' ) );
		}

		if ( ! $error ) {
			foreach ( $themes as $slug ) {
				$error = self::zip_theme( $slug, $dir . '/theme-' . $slug . '.zip' );
				if ( $error ) {
					break;
				}
				++$count;
			}
		}

		if ( $error ) {
			self::remove_dir( $dir );
			return $error;
		}

		$meta = array(
			'id'      => $id,
			'created' => time(),
			'label'   => sanitize_text_field( $label ),
			'tables'  => array(),
			'options' => count( $names ),
			'cron'    => count( $cron ),
			'themes'  => $themes,
			'rows'    => $count,
			'gz'      => $gz,
			'parts'   => $writer['parts'](),
			'hashes'  => self::hash_files( $dir ),
			'format'  => 2,
			'site'    => home_url(),
			'prefix'  => $wpdb->base_prefix,
			'version' => PJGY_VERSION,
		);
		$json = wp_json_encode( $meta );
		if ( false === $json || ! self::filesystem()->put_contents( $dir . '/meta.json', $json, 0600 ) ) {
			self::remove_dir( $dir );
			return new WP_Error( 'pjgy_write', __( 'Could not save snapshot metadata, so nothing was deleted.', 'persjay-graveyard' ) );
		}

		if ( $database ) {
			$result = self::save_database( $id, $dir, $meta );
			self::remove_dir( $dir );
			return $result;
		}
		return self::save_zip( $id, $dir );
	}

	/**
	 * Zips one theme folder.
	 *
	 * @param string $slug Theme stylesheet (folder name).
	 * @param string $dest Zip path.
	 * @return WP_Error|null
	 */
	private static function zip_theme( $slug, $dest ) {
		if ( ! preg_match( '/^[A-Za-z0-9._-]+$/', $slug ) ) {
			return new WP_Error( 'pjgy_theme', __( 'Unexpected theme name.', 'persjay-graveyard' ) );
		}
		$theme = wp_get_theme( $slug );
		if ( ! $theme->exists() ) {
			return new WP_Error( 'pjgy_theme', __( 'That theme is not installed.', 'persjay-graveyard' ) );
		}
		$root = wp_normalize_path( $theme->get_stylesheet_directory() );

		$max = (int) apply_filters( 'pjgy_snapshot_max_bytes', 200 * MB_IN_BYTES );
		if ( PJGY_Scanner::path_size( $root ) > $max ) {
			return new WP_Error( 'pjgy_too_big', __( 'The theme is too large to save before removal.', 'persjay-graveyard' ) );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $dest, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'pjgy_zip', __( 'Could not create the theme zip.', 'persjay-graveyard' ) );
		}
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::LEAVES_ONLY );
		foreach ( $iterator as $item ) {
			if ( $item->isLink() || ! $item->isFile() ) {
				continue;
			}
			$path = wp_normalize_path( $item->getPathname() );
			$zip->addFile( $path, $slug . '/' . ltrim( substr( $path, strlen( $root ) ), '/' ) );
		}
		if ( ! $zip->close() ) {
			return new WP_Error( 'pjgy_zip', __( 'Could not finish the theme zip.', 'persjay-graveyard' ) );
		}
		return null;
	}

	/**
	 * Restores one saved option, unless it exists already.
	 *
	 * @param array $opt Saved option line.
	 * @return bool True when it was put back.
	 */
	private static function restore_option( array $opt ) {
		global $wpdb;

		if ( ! isset( $opt['option_name'], $opt['option_value'] ) ) {
			return false;
		}
		$switched = self::switch_to( isset( $opt['blog'] ) ? (int) $opt['blog'] : 0 );
		$value    = is_array( $opt['option_value'] ) && isset( $opt['option_value']['b64'] ) ? base64_decode( $opt['option_value']['b64'] ) : $opt['option_value']; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$name     = (string) $opt['option_name'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		$done   = false;
		if ( ! $exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$done = false !== $wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => $name,
					'option_value' => $value,
					'autoload'     => isset( $opt['autoload'] ) ? (string) $opt['autoload'] : 'no',
				)
			);
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( $name, 'options' );
		}
		if ( $switched ) {
			restore_current_blog();
		}
		return $done;
	}

	/**
	 * Puts a scheduled task back, unless the same one is queued.
	 *
	 * @param array $event Saved event.
	 * @return bool
	 */
	private static function restore_cron( array $event ) {
		if ( empty( $event['hook'] ) || empty( $event['timestamp'] ) ) {
			return false;
		}
		$switched = self::switch_to( isset( $event['blog'] ) ? (int) $event['blog'] : 0 );
		$args     = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
		$hook     = (string) $event['hook'];
		$key      = md5( serialize( $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$time     = max( (int) $event['timestamp'], time() + 60 );
		$cron     = _get_cron_array();
		$cron     = is_array( $cron ) ? $cron : array();
		$done     = false;

		$already = false;
		foreach ( $cron as $hooks ) {
			if ( isset( $hooks[ $hook ][ $key ] ) ) {
				$already = true;
				break;
			}
		}
		if ( ! $already ) {
			$cron[ $time ][ $hook ][ $key ] = array(
				'schedule' => ! empty( $event['schedule'] ) ? $event['schedule'] : false,
				'args'     => $args,
			);
			if ( ! empty( $event['schedule'] ) ) {
				$cron[ $time ][ $hook ][ $key ]['interval'] = (int) $event['interval'];
			}
			ksort( $cron );
			_set_cron_array( $cron );
			$done = true;
		}
		if ( $switched ) {
			restore_current_blog();
		}
		return $done;
	}

	/**
	 * Unzips a saved theme back into the themes folder, unless it exists.
	 *
	 * @param string $zip_path Zip file.
	 * @param string $slug     Theme folder name.
	 * @return bool|WP_Error
	 */
	private static function restore_theme( $zip_path, $slug ) {
		if ( ! preg_match( '/^[A-Za-z0-9._-]+$/', $slug ) || ! is_readable( $zip_path ) || ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'pjgy_theme', __( 'The saved theme cannot be restored.', 'persjay-graveyard' ) );
		}
		$root = get_theme_root();
		if ( file_exists( trailingslashit( $root ) . $slug ) ) {
			return false;
		}
		// Every entry must sit inside the theme's own folder.
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'pjgy_theme', __( 'The saved theme file is damaged.', 'persjay-graveyard' ) );
		}
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			if ( 0 !== strpos( $name, $slug . '/' ) || false !== strpos( $name, '..' ) ) {
				$zip->close();
				return new WP_Error( 'pjgy_theme', __( 'The saved theme file contains unexpected paths, so it was not restored.', 'persjay-graveyard' ) );
			}
		}
		$zip->close();

		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		$result = unzip_file( $zip_path, $root );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Switches to a blog when needed. Returns true when restore_current_blog() must follow.
	 *
	 * @param int $blog Blog id (0 = stay).
	 * @return bool
	 */
	private static function switch_to( $blog ) {
		if ( is_multisite() && $blog && get_current_blog_id() !== $blog && get_site( $blog ) ) {
			switch_to_blog( $blog );
			return true;
		}
		return false;
	}

	/**
	 * One-line description of what a snapshot holds.
	 *
	 * @param array $snap Snapshot meta.
	 * @return string
	 */
	public static function describe( array $snap ) {
		$parts = array();
		if ( ! empty( $snap['tables'] ) ) {
			$parts[] = implode( ', ', $snap['tables'] );
		}
		if ( ! empty( $snap['options'] ) ) {
			/* translators: %d: number of options */
			$parts[] = sprintf( _n( '%d saved option', '%d saved options', $snap['options'], 'persjay-graveyard' ), $snap['options'] );
		}
		if ( ! empty( $snap['cron'] ) ) {
			/* translators: %d: number of scheduled tasks */
			$parts[] = sprintf( _n( '%d scheduled task', '%d scheduled tasks', $snap['cron'], 'persjay-graveyard' ), $snap['cron'] );
		}
		if ( ! empty( $snap['themes'] ) ) {
			/* translators: %s: theme names */
			$parts[] = sprintf( __( 'theme: %s', 'persjay-graveyard' ), implode( ', ', $snap['themes'] ) );
		}
		return implode( '; ', $parts );
	}

	/**
	 * JSON-safe version of a row: NULL stays null, non-UTF-8 values are base64 wrapped.
	 *
	 * @param array $row Database row.
	 * @return array
	 */
	private static function encode_row( array $row ) {
		foreach ( $row as $col => $val ) {
			if ( null !== $val && ! mb_check_encoding( (string) $val, 'UTF-8' ) ) {
				$row[ $col ] = array( 'b64' => base64_encode( (string) $val ) );
			}
		}
		return $row;
	}

	/**
	 * Restores a snapshot. Refuses to touch a table that already exists.
	 *
	 * Tables are rebuilt under temporary names and moved into place together at the end, and
	 * options and scheduled tasks are only put back once every table is in. A restore that fails,
	 * or a request that is stopped part way (a PHP time limit), therefore leaves nothing half done:
	 * the temporary tables are dropped straight away, or by the next restore or daily purge.
	 *
	 * @param string $id Snapshot id.
	 * @return array|WP_Error { restored:string[], rows:int, extras:int, themes:string[], kept:string[] }
	 */
	public static function restore( $id ) {
		global $wpdb;

		$meta = self::meta( $id );
		if ( ! $meta ) {
			return new WP_Error( 'pjgy_missing', __( 'That snapshot no longer exists.', 'persjay-graveyard' ) );
		}
		if ( isset( $meta['imported'] ) && ! empty( $meta['themes'] ) && ! current_user_can( 'install_themes' ) ) {
			return new WP_Error( 'pjgy_import_themes', __( 'Restoring imported theme code requires permission to install themes.', 'persjay-graveyard' ) );
		}

		$base = isset( $meta['files'] ) ? self::stage_database( $id, $meta['files'] ) : self::base_dir();
		if ( is_wp_error( $base ) ) {
			return $base;
		}

		$meta['tables'] = isset( $meta['tables'] ) && is_array( $meta['tables'] ) ? array_values( array_map( 'strval', $meta['tables'] ) ) : array();

		// Tables must be new, and must belong to this site's prefix. Nothing is overwritten.
		// A table that cleanup saved but then kept, because it changed, is still here and is left alone.
		$kept   = self::kept( $id );
		$tables = array();
		$skip   = array();
		foreach ( $meta['tables'] as $table ) {
			if ( 0 !== strpos( $table, $wpdb->base_prefix ) ) {
				return new WP_Error( 'pjgy_prefix', __( 'This snapshot was made with a different table prefix and cannot be restored here.', 'persjay-graveyard' ) );
			}
			if ( self::table_exists( $table ) ) {
				if ( in_array( $table, $kept, true ) ) {
					$skip[] = $table;
					continue;
				}
				return new WP_Error( 'pjgy_exists', sprintf( /* translators: %s: table */ __( 'The table %s already exists, so nothing was restored.', 'persjay-graveyard' ), $table ) );
			}
			$tables[] = $table;
		}

		$archive = $base . '/' . $id . '/snapshot.zip';
		if ( is_file( $archive ) ) {
			$base = self::stage_zip( $archive, $id );
			if ( is_wp_error( $base ) ) {
				return $base;
			}
		}

		// One restore at a time. A lock left by a request that was stopped is cleared once it is stale.
		self::clear_stale_restore();
		$token = strtolower( wp_generate_password( 8, false, false ) );
		$lock  = array(
			'token'    => $token,
			'time'     => time(),
			'snapshot' => $id,
			'tables'   => array(),
		);
		if ( ! add_option( self::RESTORE_LOCK, $lock, '', false ) ) {
			return new WP_Error( 'pjgy_restore_busy', __( 'Another restore is still running. Try again in a few minutes.', 'persjay-graveyard' ) );
		}
		self::$restoring = $token;
		register_shutdown_function( array( __CLASS__, 'abandon_restore' ), $token );
		self::raise_limits();

		// Tables are rebuilt in file order, so a table may refer to one that is not back yet.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$fk_checks = $wpdb->get_var( 'SELECT @@SESSION.foreign_key_checks' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET SESSION foreign_key_checks = 0' );

		$gz     = ! empty( $meta['gz'] );
		$temp   = array(); // Real table name => temporary name.
		$extras = array(); // Option and scheduled task lines, put back once the tables are in.
		$rows   = 0;
		$batch  = null;
		$beat   = time();
		$error  = null;

		foreach ( self::data_files( $meta ) as $name ) {
			$lines = self::read_lines( $base . '/' . $id . '/' . $name, $gz );
			if ( null === $lines ) {
				$error = new WP_Error( 'pjgy_open', __( 'Could not open the snapshot file.', 'persjay-graveyard' ) );
				break;
			}
			foreach ( $lines as $raw ) {
				if ( '' === trim( $raw ) ) {
					continue;
				}
				$line = json_decode( $raw, true );
				if ( is_array( $line ) && ( ( isset( $line['option'] ) && is_array( $line['option'] ) ) || ( isset( $line['cron'] ) && is_array( $line['cron'] ) ) ) ) {
					$extras[] = $line;
					continue;
				}
				if ( ! is_array( $line ) || empty( $line['table'] ) || ! in_array( $line['table'], $meta['tables'], true ) ) {
					$error = new WP_Error( 'pjgy_corrupt', __( 'The snapshot file is damaged.', 'persjay-graveyard' ) );
					break 2;
				}
				if ( in_array( $line['table'], $skip, true ) ) {
					continue;
				}

				if ( isset( $line['create'] ) ) {
					// Only run a statement that creates exactly the table named in the snapshot.
					$expect = 'CREATE TABLE `' . str_replace( '`', '``', $line['table'] ) . '`';
					if ( ! is_string( $line['create'] ) || 0 !== strpos( $line['create'], $expect ) || isset( $temp[ $line['table'] ] ) ) {
						$error = new WP_Error( 'pjgy_corrupt', __( 'The snapshot file contains an unexpected statement, so it was not restored.', 'persjay-graveyard' ) );
						break 2;
					}
					if ( ! self::flush_rows( $batch, $rows ) ) {
						$error = self::insert_error( $batch );
						break 2;
					}
					$tmp              = $wpdb->base_prefix . self::TEMP_PREFIX . $token . '_' . count( $temp );
					$lock['tables'][] = $tmp;
					$lock['time']     = time();
					update_option( self::RESTORE_LOCK, $lock, false ); // Recorded first, so a stopped request can be cleaned up.
					// This is the table's own SHOW CREATE TABLE output saved in the snapshot. It was checked above to
					// create exactly the snapshotted table, which is renamed to a temporary name here, and wpdb runs a
					// single statement, so it cannot do more.
					$sql = 'CREATE TABLE `' . $tmp . '`' . substr( $line['create'], strlen( $expect ) );
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
					if ( false === $wpdb->query( $sql ) ) {
						$error = new WP_Error( 'pjgy_create', sprintf( /* translators: %s: table */ __( 'Could not recreate %s.', 'persjay-graveyard' ), $line['table'] ) );
						break 2;
					}
					$temp[ $line['table'] ] = $tmp;
				} elseif ( isset( $line['row'] ) && is_array( $line['row'] ) && $line['row'] && isset( $temp[ $line['table'] ] ) ) {
					$values = self::row_values( $line['row'] );
					if ( null === $values ) {
						$error = new WP_Error( 'pjgy_corrupt', __( 'The snapshot file is damaged.', 'persjay-graveyard' ) );
						break 2;
					}
					$cols = array_map( 'strval', array_keys( $line['row'] ) );
					if ( $batch && ( $batch['table'] !== $line['table'] || $batch['cols'] !== $cols || count( $batch['rows'] ) >= self::INSERT_ROWS || $batch['bytes'] >= self::INSERT_BYTES ) ) {
						if ( ! self::flush_rows( $batch, $rows ) ) {
							$error = self::insert_error( $batch );
							break 2;
						}
					}
					if ( ! $batch ) {
						$batch = array(
							'table' => $line['table'],
							'temp'  => $temp[ $line['table'] ],
							'cols'  => $cols,
							'rows'  => array(), // One entry per row.
							'args'  => array(),
							'bytes' => 0,
						);
					}
					$batch['rows'][] = 1;
					$batch['args']   = array_merge( $batch['args'], $values['args'] );
					$batch['bytes'] += $values['bytes'];
				} else {
					$error = new WP_Error( 'pjgy_corrupt', __( 'The snapshot file is damaged.', 'persjay-graveyard' ) );
					break 2;
				}

				// Keep the lock fresh while a long restore is still working.
				if ( time() - $beat >= 30 ) {
					$beat         = time();
					$lock['time'] = $beat;
					update_option( self::RESTORE_LOCK, $lock, false );
				}
			}
		}

		if ( ! $error && ! self::flush_rows( $batch, $rows ) ) {
			$error = self::insert_error( $batch );
		}

		// Check once more, then move every table into place in one statement, which is all or nothing.
		if ( ! $error && $temp ) {
			foreach ( array_keys( $temp ) as $table ) {
				if ( self::table_exists( $table ) ) {
					$error = new WP_Error( 'pjgy_exists', sprintf( /* translators: %s: table */ __( 'The table %s already exists, so nothing was restored.', 'persjay-graveyard' ), $table ) );
					break;
				}
			}
			if ( ! $error ) {
				$args = array();
				foreach ( $temp as $table => $tmp ) {
					$args[] = $tmp;
					$args[] = $table;
				}
				// One "%i TO %i" pair per table; every name is an identifier placeholder.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				if ( false === $wpdb->query( $wpdb->prepare( 'RENAME TABLE ' . implode( ', ', array_fill( 0, count( $temp ), '%i TO %i' ) ), $args ) ) ) {
					$error = new WP_Error( 'pjgy_rename', __( 'The tables could not be moved into place, so nothing was restored.', 'persjay-graveyard' ) );
				}
			}
		}

		if ( null !== $fk_checks ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( 'SET SESSION foreign_key_checks = %d', (int) $fk_checks ) );
		}

		if ( $error ) {
			// Leave nothing half restored.
			self::drop_temp_tables( $lock['tables'] );
			self::end_restore();
			return $error;
		}

		$extras_back = 0;
		foreach ( $extras as $line ) {
			if ( isset( $line['option'] ) ) {
				self::restore_option( $line['option'] ) && ++$extras_back;
			} else {
				self::restore_cron( $line['cron'] ) && ++$extras_back;
			}
		}
		self::end_restore();

		// Themes saved as zips.
		$themes_back = array();
		if ( ! empty( $meta['themes'] ) ) {
			foreach ( $meta['themes'] as $slug ) {
				$res = self::restore_theme( $base . '/' . $id . '/theme-' . $slug . '.zip', (string) $slug );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				if ( true === $res ) {
					$themes_back[] = $slug;
				}
			}
		}

		PJGY_Scanner::flush_table_cache();
		do_action( 'pjgy_event', 'snapshot_restored', $id, array() );

		return array(
			'restored' => array_keys( $temp ),
			'rows'     => $rows,
			'extras'   => $extras_back,
			'themes'   => $themes_back,
			'kept'     => $skip,
		);
	}

	/**
	 * Whether a table with exactly this name exists.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Values for one saved row, two per column for the fixed IF(%d,NULL,%s) placeholder:
	 * 1 and '' for NULL, otherwise 0 and the exact saved bytes (binary values decoded).
	 *
	 * @param array $row Saved row.
	 * @return array|null { args:array, bytes:int }, or null when a value is damaged.
	 */
	private static function row_values( array $row ) {
		$args  = array();
		$bytes = 0;
		foreach ( $row as $val ) {
			if ( null === $val ) {
				array_push( $args, 1, '' );
				continue;
			}
			if ( is_array( $val ) ) {
				$val = isset( $val['b64'] ) && is_string( $val['b64'] ) ? base64_decode( $val['b64'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				if ( false === $val ) {
					return null;
				}
			} elseif ( ! is_scalar( $val ) ) {
				return null;
			}
			array_push( $args, 0, (string) $val );
			$bytes += strlen( (string) $val );
		}
		return array(
			'args'  => $args,
			'bytes' => $bytes,
		);
	}

	/**
	 * Inserts a batch of rows with one statement and empties the batch.
	 *
	 * @param array|null $batch Pending rows, emptied on success.
	 * @param int        $rows  Rows restored so far.
	 * @return bool
	 */
	private static function flush_rows( &$batch, &$rows ) {
		global $wpdb;
		if ( ! $batch || ! $batch['rows'] ) {
			$batch = null;
			return true;
		}
		// Rows go back byte for byte as they were saved, and binary values are not text, so wpdb's
		// text check is skipped for this one query, as wpdb::insert() itself does after its checks.
		$wpdb->check_current_query = false;
		// One %i per column, and one IF(%d,NULL,%s) per value: a NULL flag, then the value.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$done = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (' . implode( ',', array_fill( 0, count( $batch['cols'] ), '%i' ) ) . ') VALUES ' . implode( ',', array_fill( 0, count( $batch['rows'] ), '(' . implode( ',', array_fill( 0, count( $batch['cols'] ), 'IF(%d,NULL,%s)' ) ) . ')' ) ), array_merge( array( $batch['temp'] ), $batch['cols'], $batch['args'] ) ) );
		$wpdb->check_current_query = true;
		if ( false === $done ) {
			return false;
		}
		$rows += count( $batch['rows'] );
		$batch = null;
		return true;
	}

	/**
	 * Error for rows that could not be inserted.
	 *
	 * @param array|null $batch The batch that failed.
	 * @return WP_Error
	 */
	private static function insert_error( $batch ) {
		$table = $batch ? $batch['table'] : '';
		return new WP_Error( 'pjgy_insert', sprintf( /* translators: %s: table */ __( 'Could not restore all rows of %s.', 'persjay-graveyard' ), $table ) );
	}

	/** Gives a restore or snapshot as much time and memory as the server allows. */
	private static function raise_limits() {
		wp_raise_memory_limit( 'admin' );
		if ( function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			@set_time_limit( 900 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Large restores need more than the default 30 seconds.
		}
	}

	/**
	 * Whether a table is one of the temporary tables a restore builds before moving them into place.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	public static function is_temp_table( $table ) {
		global $wpdb;
		return (bool) preg_match( '/^' . preg_quote( $wpdb->base_prefix . self::TEMP_PREFIX, '/' ) . '[a-z0-9]{8}_\d+$/D', (string) $table );
	}

	/**
	 * Drops temporary restore tables.
	 *
	 * @param string[] $tables Temporary table names.
	 */
	private static function drop_temp_tables( array $tables ) {
		global $wpdb;
		foreach ( $tables as $table ) {
			if ( self::is_temp_table( $table ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			}
		}
	}

	/** Releases the restore lock. */
	private static function end_restore() {
		self::$restoring = null;
		delete_option( self::RESTORE_LOCK );
	}

	/**
	 * Runs at the end of every request that started a restore. If the restore never finished,
	 * because PHP stopped the request, its temporary tables are dropped and the lock released.
	 *
	 * @param string $token Restore token.
	 */
	public static function abandon_restore( $token ) {
		if ( self::$restoring !== $token ) {
			return;
		}
		wp_cache_delete( self::RESTORE_LOCK, 'options' );
		$lock = get_option( self::RESTORE_LOCK );
		if ( is_array( $lock ) && isset( $lock['token'] ) && $lock['token'] === $token ) {
			self::drop_temp_tables( isset( $lock['tables'] ) ? (array) $lock['tables'] : array() );
			self::end_restore();
		}
	}

	/** Clears the lock and temporary tables of a restore that stopped and was never cleaned up. */
	public static function clear_stale_restore() {
		wp_cache_delete( self::RESTORE_LOCK, 'options' );
		$lock = get_option( self::RESTORE_LOCK );
		if ( false === $lock ) {
			return;
		}
		if ( is_array( $lock ) && isset( $lock['time'] ) && (int) $lock['time'] > time() - self::RESTORE_STALE ) {
			return;
		}
		self::drop_temp_tables( is_array( $lock ) && isset( $lock['tables'] ) ? (array) $lock['tables'] : array() );
		delete_option( self::RESTORE_LOCK );
	}

	/**
	 * Tables a snapshot saved that cleanup then kept, because they changed after they were saved.
	 *
	 * @param string $id Snapshot id.
	 * @return string[]
	 */
	public static function kept( $id ) {
		$all = get_option( self::KEPT, array() );
		return is_array( $all ) && isset( $all[ $id ] ) && is_array( $all[ $id ] ) ? array_values( array_map( 'strval', $all[ $id ] ) ) : array();
	}

	/**
	 * Records the tables a snapshot saved that were then kept on the site.
	 *
	 * @param string   $id     Snapshot id.
	 * @param string[] $tables Table names; empty forgets the snapshot.
	 */
	public static function set_kept( $id, array $tables ) {
		$all = get_option( self::KEPT, array() );
		$all = is_array( $all ) ? $all : array();
		if ( $tables ) {
			$all[ $id ] = array_values( $tables );
		} else {
			unset( $all[ $id ] );
		}
		update_option( self::KEPT, $all, false );
	}

	/**
	 * Reads a snapshot's meta file.
	 *
	 * @param string $id Snapshot id.
	 * @return array|null
	 */
	public static function meta( $id ) {
		if ( ! preg_match( '/^\d{8}-\d{6}-[a-z0-9]{6}$/', (string) $id ) ) {
			return null;
		}
		$stored = self::database_exists() ? self::database_manifest( $id ) : null;
		if ( is_string( $stored ) ) {
			$meta = json_decode( $stored, true );
			return is_array( $meta ) ? $meta : null;
		}
		$base = self::base_dir();
		if ( is_wp_error( $base ) ) {
			return null;
		}
		$path = $base . '/' . $id . '/meta.json';
		if ( ! is_readable( $path ) ) {
			return null;
		}
		$meta = json_decode( (string) self::filesystem()->get_contents( $path ), true );
		return is_array( $meta ) ? $meta : null;
	}

	/**
	 * All snapshots, newest first.
	 *
	 * @return array[]
	 */
	public static function all() {
		$base = self::base_dir();
		global $wpdb;
		$out = array();
		if ( self::database_exists() ) {
			$table = self::storage_table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshot storage table owned by this plugin; it must be read fresh, so results are not cached.
			foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT payload FROM %i WHERE part = 0', $table ) ) as $payload ) {
				$meta = json_decode( $payload, true );
				if ( is_array( $meta ) ) {
					$out[ $meta['id'] ] = $meta;
				}
			}
		}
		$dirs = is_wp_error( $base ) ? array() : (array) glob( $base . '/*', GLOB_ONLYDIR );
		foreach ( $dirs as $dir ) {
			if ( isset( $out[ basename( $dir ) ] ) ) {
				continue;
			}
			$meta = self::meta( basename( $dir ) );
			if ( $meta ) {
				$meta['bytes'] = PJGY_Scanner::path_size( $dir );
				$out[]         = $meta;
			}
		}

		usort(
			$out,
			static function ( $a, $b ) {
				return $b['created'] <=> $a['created'];
			}
		);

		return $out;
	}

	/**
	 * Deletes one snapshot folder.
	 *
	 * @param string $id Snapshot id.
	 * @return bool
	 */
	public static function delete( $id ) {
		$meta = self::meta( $id );
		if ( ! $meta ) {
			return false;
		}
		$verified = get_option( self::VERIFIED, array() );
		if ( is_array( $verified ) && isset( $verified[ $id ] ) ) {
			unset( $verified[ $id ] );
			update_option( self::VERIFIED, $verified, false );
		}
		if ( isset( $meta['files'] ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshot storage table owned by this plugin; it must be read fresh, so results are not cached.
			$done = (bool) $wpdb->delete( self::storage_table(), array( 'snapshot_id' => $id ) );
		} else {
			$base = self::base_dir();
			$done = ! is_wp_error( $base ) && self::remove_dir( $base . '/' . $id );
		}
		// The pin goes only once the snapshot is gone, so a failed delete leaves it protected.
		if ( $done ) {
			self::set_pinned( $id, false );
			if ( self::kept( $id ) ) {
				self::set_kept( $id, array() );
			}
		}
		return $done;
	}

	/**
	 * Returns the current retention period in days.
	 */
	public static function retention_days() {
		// Saved retention survives a downgrade so recovery copies do not expire early.
		$shared = is_multisite() ? (int) get_site_option( 'pjgy_snapshot_days', 0 ) : 0;
		$days = $shared ?: (int) get_option( 'pjgy_snapshot_days', self::KEEP_DAYS );
		return max( 1, (int) apply_filters( 'pjgy_keep_days', $days ) );
	}

	/** Removes snapshots past the configured retention period. */
	public static function purge() {
		self::clear_stale_restore();

		$days = self::retention_days();
		$cut  = time() - max( 1, $days ) * DAY_IN_SECONDS;

		$pinned = self::pinned();
		foreach ( self::all() as $snap ) {
			if ( isset( $pinned[ $snap['id'] ] ) ) {
				continue;
			}
			if ( ( $snap['imported'] ?? $snap['created'] ) < $cut ) {
				self::delete( $snap['id'] );
			}
		}
	}

	/* ------------------------------------------------------------------ pins */

	/**
	 * Pinned snapshots. Pins are honored on every plan, so a snapshot pinned during a paid plan
	 * or trial never expires early after a downgrade; only pinning new ones needs Pro.
	 *
	 * @return int[] Snapshot id => time pinned.
	 */
	public static function pinned() {
		$pins = get_option( self::PINNED, array() );
		return is_array( $pins ) ? $pins : array();
	}

	/**
	 * Is a snapshot pinned?
	 *
	 * @param string $id Snapshot id.
	 * @return bool
	 */
	public static function is_pinned( $id ) {
		return isset( self::pinned()[ (string) $id ] );
	}

	/**
	 * Can the current user pin new snapshots?
	 *
	 * @return bool
	 */
	public static function can_pin() {
		return current_user_can( PJGY_Cleanup::capability() ) && PJGY_Plans::can( 'full_cleanup' );
	}

	/**
	 * Most snapshots that can be pinned at once.
	 *
	 * @return int
	 */
	public static function max_pinned() {
		return max( 1, (int) apply_filters( 'pjgy_max_pinned_snapshots', self::MAX_PINNED ) );
	}

	/**
	 * Pins or unpins a snapshot.
	 *
	 * @param string $id Snapshot id.
	 * @param bool   $on Pin or unpin.
	 * @return true|WP_Error
	 */
	public static function set_pinned( $id, $on ) {
		$id   = (string) $id;
		$pins = self::pinned();
		if ( ! $on ) {
			if ( isset( $pins[ $id ] ) ) {
				unset( $pins[ $id ] );
				update_option( self::PINNED, $pins, false );
			}
			return true;
		}
		if ( isset( $pins[ $id ] ) ) {
			return true;
		}
		if ( ! self::meta( $id ) ) {
			return new WP_Error( 'pjgy_pin_missing', __( 'That snapshot no longer exists.', 'persjay-graveyard' ) );
		}
		// Count only pins whose snapshot still exists, so a removed one never blocks a new pin.
		$live = 0;
		foreach ( array_keys( $pins ) as $pin ) {
			if ( self::meta( (string) $pin ) ) {
				++$live;
			} else {
				unset( $pins[ $pin ] );
			}
		}
		if ( $live >= self::max_pinned() ) {
			return new WP_Error(
				'pjgy_pin_limit',
				/* translators: %d: number of snapshots */
				sprintf( _n( 'You can pin up to %d snapshot. Unpin one first.', 'You can pin up to %d snapshots. Unpin one first.', self::max_pinned(), 'persjay-graveyard' ), self::max_pinned() )
			);
		}
		$pins[ $id ] = time();
		update_option( self::PINNED, $pins, false );
		return true;
	}

	/** Handles the Pin and Unpin buttons. */
	public static function handle_pin() {
		check_admin_referer( 'pjgy_pin_snapshot' );
		if ( ! current_user_can( PJGY_Cleanup::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'persjay-graveyard' ), 403 );
		}
		$id = isset( $_POST['snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['snapshot'] ) ) : '';
		$on = isset( $_POST['pin'] ) && '1' === $_POST['pin'];

		if ( $on && ! self::can_pin() ) {
			self::flash( 'error', __( 'Pinning snapshots is part of Pro.', 'persjay-graveyard' ) );
		} else {
			$result = self::set_pinned( $id, $on );
			if ( is_wp_error( $result ) ) {
				self::flash( 'error', $result->get_error_message() );
			} else {
				self::flash( 'success', $on ? __( 'Snapshot pinned. It will not expire until you unpin it.', 'persjay-graveyard' ) : __( 'Snapshot unpinned. It now expires with the retention period.', 'persjay-graveyard' ) );
			}
		}
		wp_safe_redirect( PJGY_Admin::page_url( 'snapshots' ) );
		exit;
	}

	/**
	 * Recursively removes a folder inside the snapshot area.
	 *
	 * @param string $dir Folder path.
	 * @return bool
	 */
	private static function remove_dir( $dir ) {
		return ! is_dir( $dir ) || self::filesystem()->delete( $dir, true, 'd' );
	}

	/* ------------------------------------------------------------------ admin */

	/** Imports a downloaded ZIP as a new snapshot; never restores its contents. */
	public static function import_zip( $archive ) {
		if ( ! current_user_can( PJGY_Cleanup::capability() ) ) {
			return new WP_Error( 'pjgy_import_permission', __( 'You are not allowed to import snapshots.', 'persjay-graveyard' ) );
		}
		$stage = self::staging_base();
		if ( is_wp_error( $stage ) ) {
			return $stage;
		}
		require_once __DIR__ . '/class-pjgy-snapshot-import.php';
		try {
			$meta = PJGY_Snapshot_Import::unpack( $archive, $stage );
			if ( is_wp_error( $meta ) ) {
				return $meta;
			}
			// Never trust an exported ID or storage bookkeeping on upload.
			$meta['id']       = gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 6, false, false ) );
			$meta['imported'] = time();
			$id = $meta['id'];
			if ( self::meta( $id ) || ! self::filesystem()->put_contents( $stage . '/meta.json', wp_json_encode( $meta ), 0600 ) ) {
				return new WP_Error( 'pjgy_import_save', __( 'Could not save the imported snapshot. Please try again.', 'persjay-graveyard' ) );
			}
			if ( self::database_mode( true ) ) {
				$result = self::save_database( $id, $stage, $meta );
			} else {
				$base = self::base_dir();
				if ( is_wp_error( $base ) ) {
					return $base;
				}
				$result = self::save_zip( $id, $stage );
				if ( ! is_wp_error( $result ) ) {
					$target = $base . '/' . $id;
					if ( ! @mkdir( $target, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Reserve a new ID exclusively, without merging existing directories.
						return new WP_Error( 'pjgy_import_save', __( 'Could not create private storage for the imported snapshot.', 'persjay-graveyard' ) );
					}
					// Copy across filesystems, publishing metadata last so partial imports cannot be listed.
					if ( ! self::filesystem()->copy( $stage . '/snapshot.zip', $target . '/snapshot.zip', false, 0600 ) || ! self::filesystem()->copy( $stage . '/meta.json', $target . '/meta.json', false, 0600 ) ) {
						self::remove_dir( $target );
						$result = new WP_Error( 'pjgy_import_save', __( 'Could not save the imported snapshot in private storage.', 'persjay-graveyard' ) );
					}
				}
			}
			if ( ! is_wp_error( $result ) ) {
				$checked = self::verify( $id );
				if ( is_wp_error( $checked ) || ! $checked['ok'] ) {
					self::delete( $id );
					return new WP_Error( 'pjgy_import_verify', __( 'The imported copy could not be verified in storage, so it was removed. Please try again.', 'persjay-graveyard' ) );
				}
			}
			return $result;
		} finally {
			self::remove_dir( $stage );
		}
	}

	/** Handles the multipart upload without putting snapshot data in public uploads. */
	public static function handle_import() {
		check_admin_referer( 'pjgy_import_snapshot' );
		if ( ! current_user_can( PJGY_Cleanup::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to import snapshots.', 'persjay-graveyard' ), '', array( 'response' => 403 ) );
		}
		$upload = $_FILES['snapshot_zip'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the PHP upload record and archive below; no client filename is used as a path.
		if ( ! is_array( $upload ) || ! isset( $upload['error'], $upload['tmp_name'] ) || UPLOAD_ERR_OK !== $upload['error'] || ! is_string( $upload['tmp_name'] ) || ! is_uploaded_file( $upload['tmp_name'] ) ) {
			$result = new WP_Error( 'pjgy_import_upload', __( 'Choose a snapshot ZIP within the server upload limit and try again.', 'persjay-graveyard' ) );
		} else {
			$result = self::import_zip( $upload['tmp_name'] );
		}
		self::flash( is_wp_error( $result ) ? 'error' : 'success', is_wp_error( $result ) ? $result->get_error_message() : __( 'Snapshot imported and checked. Review its contents and Check details below, then choose Restore when ready. Nothing has been restored yet.', 'persjay-graveyard' ) );
		wp_safe_redirect( PJGY_Admin::page_url( 'snapshots' ) );
		exit;
	}

	/**
	 * Handles the Restore button.
	 */
	public static function handle_restore() {
		check_admin_referer( 'pjgy_restore' );
		if ( ! current_user_can( PJGY_Cleanup::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'persjay-graveyard' ), 403 );
		}

		$id     = isset( $_POST['snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['snapshot'] ) ) : '';
		$result = self::restore( $id );

		if ( is_wp_error( $result ) ) {
			self::flash( 'error', $result->get_error_message() );
		} else {
			self::flash(
				'success',
				self::restore_message( $result )
			);
			PJGY_Scanner::refresh();
		}

		wp_safe_redirect( PJGY_Admin::page_url( 'snapshots' ) );
		exit;
	}

	/**
	 * Text for a finished restore.
	 *
	 * @param array $result Result of restore().
	 * @return string
	 */
	private static function restore_message( array $result ) {
		$parts = array();
		if ( $result['restored'] ) {
			/* translators: 1: tables, 2: rows */
			$parts[] = sprintf( __( '%1$d tables with %2$d rows', 'persjay-graveyard' ), count( $result['restored'] ), $result['rows'] );
		}
		if ( ! empty( $result['extras'] ) ) {
			/* translators: %d: number of items */
			$parts[] = sprintf( __( '%d options and scheduled tasks', 'persjay-graveyard' ), $result['extras'] );
		}
		if ( ! empty( $result['themes'] ) ) {
			/* translators: %s: theme names */
			$parts[] = sprintf( __( 'themes: %s', 'persjay-graveyard' ), implode( ', ', $result['themes'] ) );
		}
		$kept = ! empty( $result['kept'] )
			/* translators: %s: table names */
			? ' ' . sprintf( __( 'Left alone, because they were never deleted: %s.', 'persjay-graveyard' ), implode( ', ', $result['kept'] ) )
			: '';
		if ( ! $parts ) {
			return __( 'Nothing needed restoring: everything in that snapshot is already back.', 'persjay-graveyard' ) . $kept;
		}
		/* translators: %s: list of what was restored */
		return sprintf( __( 'Restored %s.', 'persjay-graveyard' ), implode( '; ', $parts ) ) . $kept;
	}

	/**
	 * Handles the Delete button.
	 */
	public static function handle_download() {
		check_admin_referer( 'pjgy_download_snapshot' );
		if ( ! current_user_can( PJGY_Cleanup::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to download snapshots.', 'persjay-graveyard' ), '', array( 'response' => 403 ) );
		}
		$id = isset( $_POST['snapshot'] ) && is_string( $_POST['snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['snapshot'] ) ) : '';
		$file = self::export_zip( $id );
		if ( is_wp_error( $file ) ) {
			self::flash( 'error', $file->get_error_message() );
			wp_safe_redirect( PJGY_Admin::page_url( 'snapshots' ) );
			exit;
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="graveyard-' . $id . '.zip"' );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Stream snapshot data without loading the full archive into memory.
		exit;
	}

	private static function export_zip( $id ) {
		$meta = self::meta( $id );
		if ( ! $meta || ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'pjgy_export', __( 'ZIP downloads require an existing snapshot and the PHP ZIP extension.', 'persjay-graveyard' ) );
		}
		$source = isset( $meta['files'] ) ? self::stage_database( $id, $meta['files'] ) : self::base_dir();
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		if ( is_file( $source . '/' . $id . '/snapshot.zip' ) ) {
			$source = self::stage_zip( $source . '/' . $id . '/snapshot.zip', $id );
			if ( is_wp_error( $source ) ) {
				return $source;
			}
		}
		$stage = self::staging_base();
		if ( is_wp_error( $stage ) ) {
			return $stage;
		}
		$error = new WP_Error( 'pjgy_export', __( 'Could not prepare the snapshot ZIP for download.', 'persjay-graveyard' ) );
		$dir = $source . '/' . $id;
		// Snapshots since 0.3.0 hold numbered data files; older ones hold a single data file.
		$entries = self::data_files( $meta );
		foreach ( (array) ( $meta['themes'] ?? array() ) as $theme ) {
			$entries[] = 'theme-' . $theme . '.zip';
		}
		$zip = new ZipArchive();
		$file = $stage . '/snapshot.zip';
		if ( true !== $zip->open( $file, ZipArchive::CREATE | ZipArchive::EXCL ) ) {
			return $error;
		}
		$manifest = wp_json_encode( $meta );
		$ready = false !== $manifest && $zip->addFromString( 'meta.json', $manifest ) && $zip->addFromString( 'README.txt', self::export_readme( $meta ) );
		foreach ( $entries as $entry ) {
			if ( ! self::archive_entry( $entry ) || ! is_file( $dir . '/' . $entry ) || ! $zip->addFile( $dir . '/' . $entry, $entry ) ) {
				$ready = false;
				break;
			}
		}
		$closed = $zip->close();
		return $ready && $closed ? $file : $error;
	}

	/**
	 * Plain-text guide shipped inside every downloaded snapshot ZIP.
	 *
	 * @param array $meta Snapshot meta.
	 * @return string
	 */
	private static function export_readme( array $meta ) {
		$lines = array(
			'Persjay Graveyard snapshot ' . $meta['id'],
			'Saved: ' . gmdate( 'Y-m-d H:i', (int) $meta['created'] ) . ' UTC from ' . ( isset( $meta['site'] ) ? $meta['site'] : '' ),
			'',
			'Files',
			'- meta.json: what the snapshot holds, row counts and SHA-256 checksums of the data files.',
			'- data-NNNN.ndjson(.gz): one JSON object per line, in order. {"table","create"} holds a table definition,',
			'  {"table","row"} one row (values that are not UTF-8 are wrapped as {"b64": "..."}),',
			'  {"option"} a saved option and {"cron"} a scheduled task.',
			'- theme-*.zip: a removed theme folder.',
			'',
			'To recover this downloaded copy, use Persjay Graveyard > Snapshots > Import snapshot ZIP on the original site.',
			'Import validates and saves a new snapshot. Review its Check details, then choose Restore separately.',
			'Before relying on a snapshot, use Verify on the Snapshots screen. Test restores on a disposable copy of the site.',
			'Table snapshots only cover the tables listed in meta.json. They do not replace a full site backup.',
		);
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Checks that a snapshot is complete and restorable, without changing anything:
	 * the stored copy can be read, checksums match, every line is valid, every table has its
	 * definition and the expected number of rows, theme archives open, and a restore would not
	 * be blocked by an existing table.
	 *
	 * @param string $id Snapshot id.
	 * @return array|WP_Error { ok:bool, time:int, checks: array[] (state: pass|fail|warn|info, text) }
	 */
	public static function verify( $id ) {
		global $wpdb;

		$meta = self::meta( $id );
		if ( ! $meta ) {
			return new WP_Error( 'pjgy_missing', __( 'That snapshot no longer exists.', 'persjay-graveyard' ) );
		}

		$checks = array();
		$add    = static function ( $state, $text ) use ( &$checks ) {
			$checks[] = array(
				'state' => $state,
				'text'  => $text,
			);
		};
		$finish = static function () use ( &$checks, $id ) {
			$ok = true;
			foreach ( $checks as $check ) {
				if ( 'fail' === $check['state'] ) {
					$ok = false;
				}
			}
			$result = array(
				'ok'     => $ok,
				'time'   => time(),
				'checks' => $checks,
			);
			$all = get_option( self::VERIFIED, array() );
			$all = is_array( $all ) ? $all : array();
			$all[ $id ] = $result;
			update_option( self::VERIFIED, $all, false );
			return $result;
		};

		// 1. The stored copy can be read back in full.
		$base = isset( $meta['files'] ) ? self::stage_database( $id, $meta['files'] ) : self::base_dir();
		if ( ! is_wp_error( $base ) && is_file( $base . '/' . $id . '/snapshot.zip' ) ) {
			$base = self::stage_zip( $base . '/' . $id . '/snapshot.zip', $id );
		}
		if ( is_wp_error( $base ) ) {
			/* translators: %s: error message */
			$add( 'fail', sprintf( __( 'The stored copy could not be read: %s', 'persjay-graveyard' ), $base->get_error_message() ) );
			return $finish();
		}
		$add( 'pass', isset( $meta['files'] ) ? __( 'All stored parts were read back from the database.', 'persjay-graveyard' ) : __( 'The private ZIP opened and passed its consistency check.', 'persjay-graveyard' ) );
		$dir = $base . '/' . $id;

		// 2. Checksums recorded when the snapshot was made.
		if ( ! empty( $meta['hashes'] ) && is_array( $meta['hashes'] ) ) {
			$bad = array();
			foreach ( $meta['hashes'] as $name => $hash ) {
				if ( ! self::archive_entry( $name ) || ! is_file( $dir . '/' . $name ) || ! hash_equals( (string) $hash, (string) hash_file( 'sha256', $dir . '/' . $name ) ) ) {
					$bad[] = $name;
				}
			}
			$add(
				$bad ? 'fail' : 'pass',
				$bad
					/* translators: %s: file names */
					? sprintf( __( 'Checksums do not match for: %s.', 'persjay-graveyard' ), implode( ', ', $bad ) )
					/* translators: %d: number of files */
					: sprintf( _n( 'The SHA-256 checksum of %d file matches.', 'The SHA-256 checksums of all %d files match.', count( $meta['hashes'] ), 'persjay-graveyard' ), count( $meta['hashes'] ) )
			);
		} else {
			$add( 'info', __( 'This snapshot was made before checksums were recorded, so its content is checked line by line instead.', 'persjay-graveyard' ) );
		}

		// 3. Every line is valid, tables have definitions and the expected rows.
		$tables   = isset( $meta['tables'] ) ? (array) $meta['tables'] : array();
		$creates  = array();
		$rows     = array_fill_keys( $tables, 0 );
		$extras   = 0;
		$bad      = 0;
		$unread   = array();
		foreach ( self::data_files( $meta ) as $name ) {
			$lines = self::read_lines( $dir . '/' . $name, ! empty( $meta['gz'] ) );
			if ( null === $lines ) {
				$unread[] = $name;
				continue;
			}
			foreach ( $lines as $raw ) {
				if ( '' === trim( $raw ) ) {
					continue;
				}
				$line = json_decode( $raw, true );
				if ( ! is_array( $line ) ) {
					++$bad;
				} elseif ( isset( $line['option'] ) || isset( $line['cron'] ) ) {
					++$extras;
				} elseif ( empty( $line['table'] ) || ! in_array( $line['table'], $tables, true ) ) {
					++$bad;
				} elseif ( isset( $line['create'] ) ) {
					$expect = 'CREATE TABLE `' . str_replace( '`', '``', $line['table'] ) . '`';
					if ( 0 === strpos( (string) $line['create'], $expect ) ) {
						$creates[ $line['table'] ] = true;
					} else {
						++$bad;
					}
				} elseif ( isset( $line['row'] ) && is_array( $line['row'] ) ) {
					++$rows[ $line['table'] ];
				} else {
					++$bad;
				}
			}
		}
		if ( $unread ) {
			/* translators: %s: file names */
			$add( 'fail', sprintf( __( 'Data files are missing or cannot be decoded: %s.', 'persjay-graveyard' ), implode( ', ', $unread ) ) );
		}
		$add(
			$bad ? 'fail' : 'pass',
			$bad
				/* translators: %d: number of lines */
				? sprintf( _n( '%d data line is damaged or unexpected.', '%d data lines are damaged or unexpected.', $bad, 'persjay-graveyard' ), $bad )
				: __( 'Every data line is valid.', 'persjay-graveyard' )
		);

		foreach ( $tables as $table ) {
			if ( empty( $creates[ $table ] ) ) {
				/* translators: %s: table name */
				$add( 'fail', sprintf( __( 'The definition of %s is missing.', 'persjay-graveyard' ), $table ) );
			}
		}
		if ( $tables ) {
			$mismatch = array();
			if ( ! empty( $meta['table_rows'] ) && is_array( $meta['table_rows'] ) ) {
				foreach ( $meta['table_rows'] as $table => $expected ) {
					if ( ! isset( $rows[ $table ] ) || (int) $expected !== $rows[ $table ] ) {
						$mismatch[] = $table;
					}
				}
			} elseif ( array_sum( $rows ) !== (int) $meta['rows'] ) {
				$mismatch = $tables;
			}
			$add(
				$mismatch ? 'fail' : 'pass',
				$mismatch
					/* translators: %s: table names */
					? sprintf( __( 'Row counts do not match what was saved for: %s.', 'persjay-graveyard' ), implode( ', ', $mismatch ) )
					/* translators: 1: number of rows, 2: number of tables */
					: sprintf( __( 'All %1$s rows of %2$d tables are present.', 'persjay-graveyard' ), number_format_i18n( array_sum( $rows ) ), count( $tables ) )
			);
		}
		if ( ! empty( $meta['options'] ) || ! empty( $meta['cron'] ) ) {
			// "rows" counts every saved option and task, plus one per theme archive.
			$expected = (int) $meta['rows'] - count( isset( $meta['themes'] ) ? (array) $meta['themes'] : array() );
			$add(
				$extras !== $expected ? 'fail' : 'pass',
				/* translators: %d: number of items */
				sprintf( _n( '%d saved option or scheduled task is present.', '%d saved options and scheduled tasks are present.', $extras, 'persjay-graveyard' ), $extras )
			);
		}

		// 4. Theme archives open.
		foreach ( isset( $meta['themes'] ) ? (array) $meta['themes'] : array() as $slug ) {
			$zip  = class_exists( 'ZipArchive' ) ? new ZipArchive() : null;
			$path = $dir . '/theme-' . $slug . '.zip';
			$good = $zip && is_file( $path ) && true === $zip->open( $path, ZipArchive::CHECKCONS ) && $zip->numFiles > 0;
			if ( $zip && $good ) {
				$zip->close();
			}
			/* translators: %s: theme folder */
			$add( $good ? 'pass' : 'fail', sprintf( $good ? __( 'The archive of theme %s opens.', 'persjay-graveyard' ) : __( 'The archive of theme %s is missing or damaged.', 'persjay-graveyard' ), $slug ) );
		}

		// 5. Would a restore on this site go ahead?
		$kept = self::kept( $id );
		foreach ( $tables as $table ) {
			if ( 0 !== strpos( $table, $wpdb->base_prefix ) ) {
				$add( 'warn', __( 'It was made with a different table prefix, so it cannot be restored on this site.', 'persjay-graveyard' ) );
				break;
			}
			if ( self::table_exists( $table ) ) {
				$add(
					in_array( $table, $kept, true ) ? 'pass' : 'warn',
					in_array( $table, $kept, true )
						/* translators: %s: table name */
						? sprintf( __( 'The table %s was never deleted, so a restore leaves it alone.', 'persjay-graveyard' ), $table )
						/* translators: %s: table name */
						: sprintf( __( 'The table %s exists now. A restore would stop until it is renamed or deleted.', 'persjay-graveyard' ), $table )
				);
			}
		}

		return $finish();
	}

	/**
	 * Last verification result of a snapshot, if any.
	 *
	 * @param string $id Snapshot id.
	 * @return array|null
	 */
	public static function verification( $id ) {
		$all = get_option( self::VERIFIED, array() );
		return is_array( $all ) && isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/** Handles the Verify button. */
	public static function handle_verify() {
		check_admin_referer( 'pjgy_verify_snapshot' );
		if ( ! current_user_can( PJGY_Cleanup::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'persjay-graveyard' ), 403 );
		}

		$id     = isset( $_POST['snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['snapshot'] ) ) : '';
		$result = self::verify( $id );
		if ( is_wp_error( $result ) ) {
			self::flash( 'error', $result->get_error_message() );
		} elseif ( $result['ok'] ) {
			self::flash( 'success', __( 'Snapshot verified: it is complete and readable. See the Check column for details.', 'persjay-graveyard' ) );
		} else {
			self::flash( 'error', __( 'The snapshot failed verification. See the Check column for details, and keep a full site backup.', 'persjay-graveyard' ) );
		}

		wp_safe_redirect( PJGY_Admin::page_url( 'snapshots' ) );
		exit;
	}

	/**
	 * The Check cell of a snapshot row.
	 *
	 * @param string $id Snapshot id.
	 */
	private static function print_verification( $id ) {
		$result = self::verification( $id );
		if ( ! $result ) {
			echo '<span class="description">' . esc_html__( 'Not verified yet', 'persjay-graveyard' ) . '</span>';
			return;
		}
		$warns = 0;
		foreach ( $result['checks'] as $check ) {
			if ( 'warn' === $check['state'] ) {
				++$warns;
			}
		}
		$label = $result['ok']
			? ( $warns ? __( 'Passed, with notes', 'persjay-graveyard' ) : __( 'Passed', 'persjay-graveyard' ) )
			: __( 'Failed', 'persjay-graveyard' );
		echo '<details class="pjgy-why"><summary><span class="pjgy-badge pjgy-verify-' . esc_attr( $result['ok'] ? ( $warns ? 'warn' : 'pass' ) : 'fail' ) . '">' . esc_html( $label ) . '</span></summary>';
		echo '<ul class="pjgy-evidence">';
		$tones = array(
			'pass' => 'ok',
			'fail' => 'warn',
			'warn' => 'against',
			'info' => 'neutral',
		);
		foreach ( $result['checks'] as $check ) {
			echo '<li class="pjgy-ev-' . esc_attr( isset( $tones[ $check['state'] ] ) ? $tones[ $check['state'] ] : 'neutral' ) . '">' . esc_html( $check['text'] ) . '</li>';
		}
		echo '</ul></details>';
		/* translators: %s: time, e.g. "5 minutes" */
		echo '<small class="description">' . esc_html( sprintf( __( '%s ago', 'persjay-graveyard' ), human_time_diff( (int) $result['time'], time() ) ) ) . '</small>';
	}

	/** Handles the Delete button. */
	public static function handle_delete() {
		check_admin_referer( 'pjgy_delete_snapshot' );
		if ( ! current_user_can( PJGY_Cleanup::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'persjay-graveyard' ), 403 );
		}

		$id = isset( $_POST['snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['snapshot'] ) ) : '';
		self::flash( self::delete( $id ) ? 'success' : 'error', self::delete_message( $id ) );

		wp_safe_redirect( PJGY_Admin::page_url( 'snapshots' ) );
		exit;
	}

	/**
	 * Text for the Delete outcome.
	 *
	 * @param string $id Snapshot id.
	 * @return string
	 */
	private static function delete_message( $id ) {
		return self::meta( $id ) ? __( 'Could not delete that snapshot.', 'persjay-graveyard' ) : __( 'Snapshot deleted.', 'persjay-graveyard' );
	}

	/**
	 * One-time message shown by the free plugin's page (same transient it reads).
	 *
	 * @param string $type    success|error.
	 * @param string $message Text.
	 */
	private static function flash( $type, $message ) {
		set_transient( 'pjgy_flash_' . get_current_user_id(), array( $type, $message ), 300 );
	}

	/**
	 * The Snapshots tab.
	 */
	public static function render_settings() {

		echo '<div class="pjgy-card"><h2>' . esc_html__( 'Snapshot settings', 'persjay-graveyard' ) . '</h2>';
		if ( current_user_can( PJGY_Cleanup::capability() ) ) {
			echo '<form class="pjgy-storage-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="pjgy_snapshot_storage">';
			wp_nonce_field( 'pjgy_snapshot_storage' );
			echo '<div class="pjgy-storage-row"><label for="pjgy-storage">' . esc_html__( 'Storage for new snapshots', 'persjay-graveyard' ) . '</label> ';
			echo '<select name="storage" id="pjgy-storage">';
			$mode = get_option( 'pjgy_snapshot_storage', 'automatic' );
			echo '<option value="automatic"' . selected( $mode, 'automatic', false ) . '>' . esc_html__( 'Automatic (recommended)', 'persjay-graveyard' ) . '</option>';
			echo '<option value="database"' . selected( $mode, 'database', false ) . '>' . esc_html__( 'Database', 'persjay-graveyard' ) . '</option>';
			echo '<option value="files"' . selected( $mode, 'files', false ) . '>' . esc_html__( 'Private ZIP files (advanced)', 'persjay-graveyard' ) . '</option></select></div>';
			echo '<details><summary>' . esc_html__( 'Custom ZIP location (optional)', 'persjay-graveyard' ) . '</summary>';
			echo '<p><label for="pjgy-private-root">' . esc_html__( 'Private ZIP directory', 'persjay-graveyard' ) . '</label><br>';
			$managed = defined( 'PJGY_SNAPSHOT_PRIVATE_ROOT' );
			$root = $managed ? PJGY_SNAPSHOT_PRIVATE_ROOT : get_option( 'pjgy_snapshot_private_root', '' );
			echo '<input type="text" class="regular-text" id="pjgy-private-root" name="private_root" value="' . esc_attr( $root ) . '"' . disabled( $managed, true, false ) . '></p>';
			echo '<p class="description">' . esc_html__( 'For ZIP storage, enter an existing writable server directory outside all web roots. Leave blank to try the parent of the web root. Automatic uses private ZIP storage when available and uses the database otherwise.', 'persjay-graveyard' ) . '</p>';
			if ( $managed ) {
				echo '<p class="description">' . esc_html__( 'Your server configuration controls this directory.', 'persjay-graveyard' ) . '</p>';
			}
			echo '</details>';
			echo '<div class="pjgy-storage-row"><button class="button">' . esc_html__( 'Save storage', 'persjay-graveyard' ) . '</button> ';
			echo '<button class="button" name="check_storage" value="1">' . esc_html__( 'Check ZIP storage', 'persjay-graveyard' ) . '</button></div></form>';
		}

		echo '</div>';
		do_action( 'pjgy_snapshot_settings' );
	}

	public static function render() {
		$database = self::database_mode();
		$snaps    = self::all();
		$used     = 0;
		foreach ( $snaps as $snap ) {
			if ( isset( $snap['files'] ) ) {
				$used += $snap['bytes'];
			}
		}

		PJGY_Admin::intro(
			__( 'A snapshot is saved automatically before anything is deleted, so you can restore it.', 'persjay-graveyard' ),
			array(
				/* translators: %d: days */
				sprintf( __( 'Snapshots expire after %d days and are removed during scheduled cleanup.', 'persjay-graveyard' ), self::retention_days() ),
				self::can_pin() ? __( 'Pin a snapshot to keep it until you unpin it. Pinned snapshots still count toward database storage.', 'persjay-graveyard' ) : '',
				__( 'Database storage allows up to 64 MB per snapshot and 256 MB in total. Changing storage applies to new snapshots only.', 'persjay-graveyard' ),
				__( 'Verify reads a snapshot back without changing anything: the stored copy, checksums, every data line, row counts, theme archives, and whether a restore would be blocked.', 'persjay-graveyard' ),
				__( 'For full confidence, also test a restore on a disposable copy of the site.', 'persjay-graveyard' ),
				class_exists( 'ZipArchive' ) ? __( 'Keep downloaded ZIPs in a safe place. Import snapshot ZIP adds a downloaded copy back on this site, even after the original expires. Importing does not restore anything and starts a fresh retention period.', 'persjay-graveyard' ) : '',
				__( 'Snapshots only cover what was removed. They do not replace a full site backup.', 'persjay-graveyard' ),
			)
		);

		$facts = array(
			array(
				'label' => __( 'Saved to', 'persjay-graveyard' ),
				'value' => $database ? __( 'Database', 'persjay-graveyard' ) : __( 'Private ZIP files', 'persjay-graveyard' ),
				'url'   => PJGY_Admin::page_url( 'snapshot-settings' ),
				'link'  => __( 'Change', 'persjay-graveyard' ),
			),
		);
		if ( $database || $used ) {
			$facts[] = array(
				'label' => __( 'Database space used', 'persjay-graveyard' ),
				/* translators: %s: size used */
				'value' => sprintf( __( '%s of 256 MB', 'persjay-graveyard' ), size_format( $used ) ),
				'tone'  => $used > 200 * MB_IN_BYTES ? 'warn' : '',
			);
		}
		$facts[] = array(
			'label' => __( 'Kept for', 'persjay-graveyard' ),
			/* translators: %d: days */
			'value' => sprintf( _n( '%d day', '%d days', self::retention_days(), 'persjay-graveyard' ), self::retention_days() ),
		);
		$facts[] = array(
			'label' => __( 'Snapshots', 'persjay-graveyard' ),
			'value' => number_format_i18n( count( $snaps ) ),
		);
		$pins = self::pinned();
		$pin_count = count( array_intersect_key( $pins, array_flip( wp_list_pluck( $snaps, 'id' ) ) ) );
		if ( $pin_count ) {
			$facts[] = array(
				'label' => __( 'Pinned', 'persjay-graveyard' ),
				/* translators: 1: pinned snapshots, 2: limit */
				'value' => sprintf( __( '%1$s of %2$s', 'persjay-graveyard' ), number_format_i18n( $pin_count ), number_format_i18n( self::max_pinned() ) ),
			);
		}
		PJGY_Admin::facts( $facts );

		if ( current_user_can( PJGY_Cleanup::capability() ) ) {
			echo '<details class="pjgy-card pjgy-import"><summary>' . esc_html__( 'Import snapshot ZIP', 'persjay-graveyard' ) . '</summary>';
			if ( class_exists( 'ZipArchive' ) ) {
				echo '<p id="pjgy-import-help">' . esc_html__( 'Upload a ZIP downloaded from Graveyard on this site. It will be checked and added to this list. Review it before choosing Restore.', 'persjay-graveyard' ) . '</p>';
				echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				echo '<input type="hidden" name="action" value="pjgy_import_snapshot">';
				wp_nonce_field( 'pjgy_import_snapshot' );
				echo '<p><label for="pjgy-snapshot-zip">' . esc_html__( 'Snapshot ZIP', 'persjay-graveyard' ) . '</label> <input type="file" id="pjgy-snapshot-zip" name="snapshot_zip" accept=".zip,application/zip" aria-describedby="pjgy-import-help pjgy-import-limit" required></p>';
				/* translators: %s: maximum upload size */
				echo '<p class="description" id="pjgy-import-limit">' . esc_html( sprintf( __( 'Maximum ZIP upload: %s. Only import trusted snapshots; they may contain theme code and sensitive data.', 'persjay-graveyard' ), size_format( min( wp_max_upload_size(), 200 * MB_IN_BYTES ) ) ) ) . '</p>';
				echo '<p><button type="submit" class="button">' . esc_html__( 'Import snapshot ZIP', 'persjay-graveyard' ) . '</button></p></form>';
			} else {
				echo '<p>' . esc_html__( 'Snapshot ZIP import requires the PHP ZIP extension. Ask your host to enable it.', 'persjay-graveyard' ) . '</p>';
			}
			echo '</details>';
		}

		// Only a real problem gets a notice: ZIP storage chosen (or configured) but unusable.
		$private = self::base_dir();
		if ( is_wp_error( $private ) ) {
			if ( ! $database ) {
				echo '<div class="notice notice-warning inline pjgy-notice"><p>' . esc_html( $private->get_error_message() ) . '</p></div>';
			} elseif ( get_option( 'pjgy_snapshot_private_root' ) || defined( 'PJGY_SNAPSHOT_PRIVATE_ROOT' ) ) {
				echo '<p class="description">' . esc_html__( 'The private ZIP folder you set is not usable, so snapshots are saved to the database.', 'persjay-graveyard' ) . ' <a href="' . esc_url( PJGY_Admin::page_url( 'snapshot-settings' ) ) . '">' . esc_html__( 'Check the folder', 'persjay-graveyard' ) . '</a></p>';
			}
		}

		if ( ! $snaps ) {
			echo '<div class="pjgy-card"><p>' . esc_html__( 'No snapshots yet.', 'persjay-graveyard' ) . '</p></div>';
			return;
		}

		echo '<table class="widefat striped pjgy-table"><thead><tr>';
		foreach ( array( __( 'Saved', 'persjay-graveyard' ), __( 'Contents', 'persjay-graveyard' ), __( 'Items', 'persjay-graveyard' ), __( 'Storage', 'persjay-graveyard' ), __( 'Size', 'persjay-graveyard' ), __( 'Expires', 'persjay-graveyard' ), __( 'Check', 'persjay-graveyard' ), '' ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		$days    = self::retention_days();
		$can_pin = self::can_pin();
		foreach ( $snaps as $snap ) {
			echo '<tr>';
			echo '<td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $snap['created'] ) );
			if ( isset( $snap['imported'] ) ) {
				/* translators: %s: import date */
				echo '<br><span class="description">' . esc_html( sprintf( __( 'Imported %s', 'persjay-graveyard' ), wp_date( get_option( 'date_format' ), $snap['imported'] ) ) ) . '</span>';
			}
			echo '</td>';
			echo '<td>' . esc_html( self::describe( $snap ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( $snap['rows'] ) ) . '</td>';
			echo '<td>' . esc_html( isset( $snap['files'] ) ? __( 'Database', 'persjay-graveyard' ) : __( 'Private files', 'persjay-graveyard' ) ) . '</td>';
			echo '<td>' . esc_html( size_format( $snap['bytes'] ) ) . '</td>';
			$pinned = isset( $pins[ $snap['id'] ] );
			echo '<td>';
			if ( $pinned ) {
				echo '<span class="pjgy-badge pjgy-badge-pinned">' . esc_html__( 'Pinned', 'persjay-graveyard' ) . '</span><br><span class="description">' . esc_html__( 'Never expires', 'persjay-graveyard' ) . '</span><br>';
				self::row_button( 'pjgy_pin_snapshot', 'pjgy_pin_snapshot', $snap['id'], __( 'Unpin', 'persjay-graveyard' ), 'button-link pjgy-pin-toggle', array( 'pin' => '0' ) );
			} else {
				echo esc_html( wp_date( get_option( 'date_format' ), ( $snap['imported'] ?? $snap['created'] ) + $days * DAY_IN_SECONDS ) );
				if ( $can_pin ) {
					echo '<br>';
					self::row_button( 'pjgy_pin_snapshot', 'pjgy_pin_snapshot', $snap['id'], __( 'Pin to keep', 'persjay-graveyard' ), 'button-link pjgy-pin-toggle', array( 'pin' => '1' ) );
				}
			}
			echo '</td>';
			echo '<td>';
			self::print_verification( $snap['id'] );
			echo '</td>';
			echo '<td>';
			self::row_button( 'pjgy_restore', 'pjgy_restore', $snap['id'], __( 'Restore', 'persjay-graveyard' ), 'button button-primary' );
			echo ' ';
			self::row_button( 'pjgy_verify_snapshot', 'pjgy_verify_snapshot', $snap['id'], __( 'Verify', 'persjay-graveyard' ), 'button' );
			echo ' ';
			if ( class_exists( 'ZipArchive' ) ) {
				self::row_button( 'pjgy_download_snapshot', 'pjgy_download_snapshot', $snap['id'], __( 'Download ZIP', 'persjay-graveyard' ), 'button' );
				echo ' ';
			}
			self::row_button( 'pjgy_delete_snapshot', 'pjgy_delete_snapshot', $snap['id'], __( 'Delete', 'persjay-graveyard' ), 'button' );
			echo '</td></tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * A small POST form with one button.
	 *
	 * @param string $action Admin-post action.
	 * @param string $nonce  Nonce action.
	 * @param string $id     Snapshot id.
	 * @param string $label  Button text.
	 * @param string $class  Button classes.
	 * @param array  $extra  Extra hidden fields.
	 */
	private static function row_button( $action, $nonce, $id, $label, $class, array $extra = array() ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pjgy-inline">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		echo '<input type="hidden" name="snapshot" value="' . esc_attr( $id ) . '">';
		foreach ( $extra as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		wp_nonce_field( $nonce );
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}
}
