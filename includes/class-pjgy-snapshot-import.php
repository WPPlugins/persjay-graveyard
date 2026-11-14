<?php
/**
 * Validates untrusted snapshot downloads before they enter snapshot storage.
 *
 * @package PersjayGraveyard
 */

defined( 'ABSPATH' ) || exit;

final class PJGY_Snapshot_Import {

	const MAX_BYTES = 209715200; // 200 MiB across ZIP, gzip and nested theme expansion.
	const MAX_FILE  = 67108864; // Bound individual allocations to 64 MiB.
	const MAX_FILES = 10000;

	/** Unpack only expected regular files into an empty private staging directory. */
	public static function unpack( $archive, $dir ) {
		$error = new WP_Error( 'pjgy_import_invalid', __( 'The ZIP is not a complete, supported Graveyard snapshot, or exceeds the import limits.', 'persjay-graveyard' ) );
		if ( ! class_exists( 'ZipArchive' ) || ! is_file( $archive ) || filesize( $archive ) > self::MAX_BYTES ) {
			return $error;
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive, ZipArchive::CHECKCONS ) ) {
			return $error;
		}
		$bytes = 0;
		try {
			$names = self::entries( $zip, $bytes );
			if ( false === $names || ! isset( $names['meta.json'] ) || $names['meta.json'] > MB_IN_BYTES ) {
				return $error;
			}
			$raw  = $zip->getFromName( 'meta.json', MB_IN_BYTES + 1 );
			$meta = is_string( $raw ) ? json_decode( $raw, true ) : null;
			if ( ! self::metadata( $meta ) ) {
				return $error;
			}
			global $wpdb;
			if ( untrailingslashit( $meta['site'] ) !== untrailingslashit( home_url() ) || $meta['prefix'] !== $wpdb->base_prefix ) {
				return new WP_Error( 'pjgy_import_site', __( 'This snapshot belongs to a different site or database table prefix. Import it on the original site.', 'persjay-graveyard' ) );
			}
			if ( ! empty( $meta['themes'] ) && ! current_user_can( 'install_themes' ) ) {
				return new WP_Error( 'pjgy_import_themes', __( 'Importing a snapshot containing theme code requires permission to install themes.', 'persjay-graveyard' ) );
			}
			$data = array();
			$ext = $meta['gz'] ? '.gz' : '';
			if ( isset( $meta['parts'] ) ) {
				for ( $i = 1; $i <= $meta['parts']; ++$i ) {
					$data[] = sprintf( 'data-%04d.ndjson%s', $i, $ext );
				}
			} else {
				$data[] = 'data.ndjson' . $ext;
			}
			$expected = array_merge( $data, array_map( static function ( $slug ) { return 'theme-' . $slug . '.zip'; }, $meta['themes'] ) );
			$allowed  = array_fill_keys( array_merge( $expected, array( 'meta.json', 'README.txt' ) ), true );
			if ( array_diff_key( $names, $allowed ) || array_diff( $expected, array_keys( $names ) ) ||
				( isset( $meta['hashes'] ) && ( array_diff_key( $meta['hashes'], array_flip( $expected ) ) || array_diff_key( array_flip( $expected ), $meta['hashes'] ) ) ) ) {
				return $error;
			}
			foreach ( $expected as $name ) {
				$contents = $zip->getFromName( $name );
				if ( ! is_string( $contents ) || strlen( $contents ) !== $names[ $name ] ||
					( isset( $meta['hashes'] ) && ! hash_equals( $meta['hashes'][ $name ], hash( 'sha256', $contents ) ) ) ||
					! PJGY_Snapshots::filesystem()->put_contents( $dir . '/' . $name, $contents, 0600 ) ) {
					return $error;
				}
			}
		} finally {
			$zip->close();
		}
		if ( ! self::data( $dir, $data, $meta, $bytes ) ) {
			return $error;
		}
		foreach ( $meta['themes'] as $slug ) {
			if ( ! self::theme( $dir . '/theme-' . $slug . '.zip', $slug, $bytes ) ) {
				return $error;
			}
		}
		// Ignore exported database file maps, byte totals, IDs and import timestamps.
		$meta = array_intersect_key( $meta, array_flip( array( 'created', 'label', 'tables', 'rows', 'gz', 'parts', 'table_rows', 'options', 'cron', 'themes', 'format', 'site', 'prefix', 'version' ) ) );
		$meta['hashes'] = array();
		foreach ( $expected as $name ) {
			$meta['hashes'][ $name ] = hash_file( 'sha256', $dir . '/' . $name );
		}
		return $meta;
	}

	/** Reject duplicates, encryption, symlinks and oversized entries before reading any data. */
	private static function entries( $zip, &$bytes ) {
		if ( $zip->numFiles < 1 || $zip->numFiles > self::MAX_FILES ) {
			return false;
		}
		$names = array();
		for ( $i = 0; $i < $zip->numFiles; ++$i ) {
			$entry = $zip->statIndex( $i );
			if ( ! $entry || isset( $names[ $entry['name'] ] ) || $entry['size'] < 0 || $entry['size'] > self::MAX_FILE || ! empty( $entry['encryption_method'] ) ) {
				return false;
			}
			$opsys = 0;
			$attrs = 0;
			if ( ! $zip->getExternalAttributesIndex( $i, $opsys, $attrs ) ) {
				return false;
			}
			$type = ( $attrs >> 16 ) & 0170000;
			if ( 3 === $opsys && ! in_array( $type, array( 0, 0100000, 0040000 ), true ) ) {
				return false;
			}
			$bytes += $entry['size'];
			if ( $bytes > self::MAX_BYTES ) {
				return false;
			}
			$names[ $entry['name'] ] = (int) $entry['size'];
		}
		return $names;
	}

	/** Current downloads and legacy single-data-file snapshots are supported. */
	private static function metadata( &$meta ) {
		if ( ! is_array( $meta ) || ! isset( $meta['created'], $meta['tables'], $meta['rows'], $meta['gz'], $meta['site'], $meta['prefix'] ) ||
			! is_int( $meta['created'] ) || $meta['created'] < 1 || $meta['created'] > time() + DAY_IN_SECONDS ||
			! is_int( $meta['rows'] ) || $meta['rows'] < 0 || ! is_bool( $meta['gz'] ) ||
			! is_string( $meta['site'] ) || ! is_string( $meta['prefix'] ) || ! is_array( $meta['tables'] ) ||
			( isset( $meta['format'] ) && ! in_array( $meta['format'], array( 1, 2 ), true ) ) ||
			( isset( $meta['parts'] ) && ( ! is_int( $meta['parts'] ) || $meta['parts'] < 0 || $meta['parts'] > 9999 ) ) ) {
			return false;
		}
		foreach ( $meta['tables'] as $table ) {
			if ( ! is_string( $table ) || ! preg_match( '/^[A-Za-z0-9_$-]{1,64}$/D', $table ) || 0 !== strpos( $table, $meta['prefix'] ) ) {
				return false;
			}
		}
		if ( count( array_unique( $meta['tables'] ) ) !== count( $meta['tables'] ) ) {
			return false;
		}
		$meta['themes'] = $meta['themes'] ?? array();
		if ( ! is_array( $meta['themes'] ) ) {
			return false;
		}
		foreach ( $meta['themes'] as $slug ) {
			if ( ! is_string( $slug ) || ! preg_match( '/^[A-Za-z0-9_-][A-Za-z0-9_.-]*$/D', $slug ) || false !== strpos( $slug, '..' ) ) {
				return false;
			}
		}
		if ( count( array_unique( $meta['themes'] ) ) !== count( $meta['themes'] ) ) {
			return false;
		}
		foreach ( array( 'options', 'cron' ) as $key ) {
			if ( isset( $meta[ $key ] ) && ( ! is_int( $meta[ $key ] ) || $meta[ $key ] < 0 ) ) {
				return false;
			}
		}
		if ( isset( $meta['hashes'] ) ) {
			if ( ! is_array( $meta['hashes'] ) ) {
				return false;
			}
			foreach ( $meta['hashes'] as $hash ) {
				if ( ! is_string( $hash ) || ! preg_match( '/^[a-f0-9]{64}$/D', $hash ) ) {
					return false;
				}
			}
		}
		if ( isset( $meta['table_rows'] ) ) {
			if ( ! is_array( $meta['table_rows'] ) || array_diff( $meta['tables'], array_keys( $meta['table_rows'] ) ) || array_diff( array_keys( $meta['table_rows'] ), $meta['tables'] ) ) {
				return false;
			}
			foreach ( $meta['table_rows'] as $count ) {
				if ( ! is_int( $count ) || $count < 0 ) {
					return false;
				}
			}
		}
		$meta['label'] = isset( $meta['label'] ) && is_string( $meta['label'] ) ? sanitize_text_field( $meta['label'] ) : '';
		$meta['version'] = isset( $meta['version'] ) && is_string( $meta['version'] ) ? sanitize_text_field( $meta['version'] ) : '';
		return true;
	}

	/** Validate records and counts without running SQL or scheduling tasks. */
	private static function data( $dir, $files, $meta, &$bytes ) {
		$rows = array_fill_keys( $meta['tables'], 0 );
		$creates = array();
		$options = 0;
		$cron = 0;
		foreach ( $files as $name ) {
			$raw = PJGY_Snapshots::filesystem()->get_contents( $dir . '/' . $name );
			if ( $meta['gz'] ) {
				$raw = function_exists( 'gzdecode' ) ? @gzdecode( $raw, min( self::MAX_FILE, self::MAX_BYTES - $bytes ) + 1 ) : false;
				if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_FILE ) {
					return false;
				}
				$bytes += strlen( $raw );
				if ( $bytes > self::MAX_BYTES ) {
					return false;
				}
			}
			if ( ! is_string( $raw ) ) {
				return false;
			}
			// Walk one line at a time without allocating a second array of the entire data file.
			$offset = 0;
			$length = strlen( $raw );
			while ( $offset < $length ) {
				$end = strpos( $raw, "\n", $offset );
				$end = false === $end ? $length : $end;
				$text = substr( $raw, $offset, $end - $offset );
				$offset = $end + 1;
				if ( '' === trim( $text ) ) {
					continue;
				}
				$line = json_decode( $text, true );
				if ( ! is_array( $line ) ) {
					return false;
				}
				if ( array( 'option' ) === array_keys( $line ) ) {
					$opt = $line['option'];
					if ( ! is_array( $opt ) || ! isset( $opt['option_name'] ) || ! is_string( $opt['option_name'] ) || '' === $opt['option_name'] || ! array_key_exists( 'option_value', $opt ) || ! self::value( $opt['option_value'] ) || ( isset( $opt['autoload'] ) && ! is_string( $opt['autoload'] ) ) || ! self::blog( $opt ) ) {
						return false;
					}
					++$options;
				} elseif ( array( 'cron' ) === array_keys( $line ) ) {
					$event = $line['cron'];
					if ( ! is_array( $event ) || ! isset( $event['hook'], $event['timestamp'], $event['args'] ) || ! is_string( $event['hook'] ) || '' === $event['hook'] || ! is_int( $event['timestamp'] ) || $event['timestamp'] < 1 || ! is_array( $event['args'] ) || ! self::blog( $event ) ||
						( ! empty( $event['schedule'] ) && ( ! is_string( $event['schedule'] ) || ! isset( $event['interval'] ) || ! is_int( $event['interval'] ) || $event['interval'] < 1 ) ) ) {
						return false;
					}
					++$cron;
				} elseif ( isset( $line['table'] ) && is_string( $line['table'] ) && array_key_exists( $line['table'], $rows ) && count( $line ) === 2 ) {
					$table = $line['table'];
					if ( isset( $line['create'] ) ) {
						if ( isset( $creates[ $table ] ) || ! self::definition( $line['create'], $table ) ) {
							return false;
						}
						$creates[ $table ] = true;
					} elseif ( isset( $creates[ $table ], $line['row'] ) && is_array( $line['row'] ) && $line['row'] ) {
						foreach ( $line['row'] as $column => $value ) {
							if ( ! is_string( $column ) || ! self::value( $value ) ) {
								return false;
							}
						}
						++$rows[ $table ];
					} else {
						return false;
					}
				} else {
					return false;
				}
			}
		}
		return count( $creates ) === count( $rows ) && $options === ( $meta['options'] ?? 0 ) && $cron === ( $meta['cron'] ?? 0 ) &&
			array_sum( $rows ) + $options + $cron + count( $meta['themes'] ) === $meta['rows'] &&
			( ! isset( $meta['table_rows'] ) || ! array_diff_assoc( $rows, $meta['table_rows'] ) );
	}

	private static function value( $value ) {
		return null === $value || is_scalar( $value ) || ( is_array( $value ) && array( 'b64' ) === array_keys( $value ) && is_string( $value['b64'] ) && false !== base64_decode( $value['b64'], true ) );
	}

	private static function blog( $record ) {
		return ! isset( $record['blog'] ) || ( is_int( $record['blog'] ) && ( 0 === $record['blog'] || get_current_blog_id() === $record['blog'] ) );
	}

	/** Limit uploaded SQL to a table definition; never allow CREATE ... SELECT or external paths. */
	private static function definition( $sql, $table ) {
		$start = 'CREATE TABLE `' . $table . '` (';
		if ( ! is_string( $sql ) || 0 !== strpos( $sql, $start ) ) {
			return false;
		}
		// Remove complete quoted strings/identifiers before checking executable SQL tokens.
		$plain = preg_replace( '/\x27(?:[^\x27\\\\]|\\\\.|\x27\x27)*\x27|"(?:[^"\\\\]|\\\\.|"")*"|`(?:[^`]|``)*`/s', '', $sql );
		return is_string( $plain ) && ! preg_match( '/[;\x00\x27"`#]|\/\*|--|\b(SELECT|LIKE|DIRECTORY|TABLESPACE|UNION|OUTFILE|INFILE|CONNECTION|FEDERATED)\b/i', $plain );
	}

	/** Inspect nested themes too; extraction happens only after a separate Restore action. */
	private static function theme( $path, $slug, &$bytes ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::CHECKCONS ) ) {
			return false;
		}
		try {
			$names = self::entries( $zip, $bytes );
			if ( false === $names ) {
				return false;
			}
			foreach ( $names as $name => $size ) {
				if ( 0 !== strpos( $name, $slug . '/' ) || false !== strpos( $name, '\\' ) || false !== strpos( $name, ':' ) || preg_match( '~(^|/)\.{1,2}(/|$)|//~', $name ) ) {
					return false;
				}
				if ( '/' !== substr( $name, -1 ) ) {
					$contents = $zip->getFromName( $name );
					if ( ! is_string( $contents ) || strlen( $contents ) !== $size ) {
						return false;
					}
				}
			}
			return true;
		} finally {
			$zip->close();
		}
	}
}
