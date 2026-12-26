<?php
/**
 * Are WordPress's own files still the original ones?
 *
 * WordPress.org publishes a checksum of every file of every release.
 * A core file that differs was edited by somebody: a host applying a
 * patch, a developer taking a shortcut, or an intruder. A PHP file inside
 * wp-admin or wp-includes that is not part of the release at all has even
 * fewer innocent explanations.
 *
 * Reading two thousand files takes a moment on a slow disk, so the work
 * stops after a few seconds and picks up where it left off with the next
 * run.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Core_Files extends TKWatchdog_Check {

	const OPTION = 'tkwatchdog_scan';

	/** Seconds one run may spend comparing files. */
	const SECONDS = 5;

	/** Files that sites are free to change or delete. */
	const SKIP = array( 'wp-config-sample.php', 'readme.html', 'license.txt' );

	const MAX_LISTED = 30;

	public function id() {
		return 'core_files';
	}

	public function label() {
		return __( 'WordPress files', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'The files of WordPress itself are the original ones, and no PHP file has been added among them.', 'takumi-watchdog' );
	}

	public function interval() {
		return DAY_IN_SECONDS;
	}

	public function heavy() {
		return true;
	}

	public function run() {
		global $wp_local_package;

		$version = wp_get_wp_version();
		$locale  = ! empty( $wp_local_package ) ? (string) $wp_local_package : 'en_US';

		if ( ! function_exists( 'get_core_checksums' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		$sums = get_core_checksums( $version, $locale );
		if ( ! is_array( $sums ) || ! $sums ) {
			return $this->unknown(
				/* translators: %s: WordPress version */
				sprintf( __( 'WordPress.org has no list of the original files of version %s, or could not be reached.', 'takumi-watchdog' ), $version )
			);
		}

		$files = array();
		foreach ( array_keys( $sums ) as $file ) {
			if ( 0 !== strpos( $file, 'wp-content/' ) && ! in_array( $file, self::SKIP, true ) ) {
				$files[] = $file;
			}
		}

		$all  = get_option( self::OPTION, array() );
		$all  = is_array( $all ) ? $all : array();
		$scan = isset( $all['core'] ) && is_array( $all['core'] ) ? $all['core'] : array();
		if ( ! isset( $scan['version'], $scan['offset'], $scan['modified'] ) || $scan['version'] !== $version . '/' . $locale ) {
			$scan = array(
				'version'  => $version . '/' . $locale,
				'offset'   => 0,
				'modified' => array(),
			);
		}

		$deadline = min( TKWatchdog_Runner::deadline(), microtime( true ) + self::SECONDS );
		$total    = count( $files );
		$at       = (int) $scan['offset'];
		for ( ; $at < $total; $at++ ) {
			if ( 0 === $at % 20 && microtime( true ) > $deadline ) {
				break;
			}
			$path = ABSPATH . $files[ $at ];
			// A file that is not there cannot do harm, and WordPress would
			// stop with an error of its own if it needed it.
			if ( is_file( $path ) && is_readable( $path ) && md5_file( $path ) !== $sums[ $files[ $at ] ] ) {
				$scan['modified'][] = $files[ $at ];
			}
		}
		$scan['offset'] = $at;

		if ( $at < $total ) {
			$all['core'] = $scan;
			update_option( self::OPTION, $all, false );
			$result = $this->unknown(
				/* translators: 1: number of files compared, 2: number of files in total */
				sprintf( __( 'Still comparing: %1$d of %2$d files so far. It continues with the next run.', 'takumi-watchdog' ), $at, $total )
			);
			$result['again'] = 5 * MINUTE_IN_SECONDS;
			return $result;
		}

		unset( $all['core'] );
		update_option( self::OPTION, $all, false );

		$modified = (array) $scan['modified'];
		$added    = $this->added( $sums );

		if ( ! $modified && ! $added ) {
			return $this->ok(
				/* translators: 1: number of files, 2: WordPress version */
				sprintf( __( 'All %1$d files match WordPress %2$s.', 'takumi-watchdog' ), $total, $version ),
				array( 'files' => $total )
			);
		}

		$lines = array();
		$items = array();
		foreach ( $modified as $file ) {
			/* translators: %s: file path */
			$lines[] = sprintf( __( 'Changed: %s', 'takumi-watchdog' ), $file );
			$items[] = 'changed:' . $file;
		}
		foreach ( $added as $file ) {
			/* translators: %s: file path */
			$lines[] = sprintf( __( 'Not part of WordPress: %s', 'takumi-watchdog' ), $file );
			$items[] = 'added:' . $file;
		}
		$more = count( $lines ) - self::MAX_LISTED;
		if ( $more > 0 ) {
			$lines = array_slice( $lines, 0, self::MAX_LISTED );
			/* translators: %d: number of entries not listed */
			$lines[] = sprintf( __( '...and %d more.', 'takumi-watchdog' ), $more );
		}
		$lines[] = __( 'Nobody should need to edit these files. Hosts sometimes do; so do intruders, to keep a way back in.', 'takumi-watchdog' );

		$count = count( $modified ) + count( $added );

		return $this->problem(
			self::WARNING,
			/* translators: %d: number of files */
			sprintf( _n( '%d file of WordPress itself is not the original', '%d files of WordPress itself are not the originals', $count, 'takumi-watchdog' ), $count ),
			implode( "\n", $lines ),
			__( 'Dashboard > Updates > "Re-install" puts the original files back without touching your content, plugins or themes. Files that are not part of WordPress stay, so look at those yourself. If you did not make these changes and your host did not either, treat the site as broken into: change all passwords and ask for help.', 'takumi-watchdog' ),
			array_slice( $items, 0, self::MAX_LISTED ),
			array(
				'files'   => $total,
				'changed' => count( $modified ),
				'added'   => count( $added ),
			)
		);
	}

	/**
	 * @param array $sums File => checksum, for every file of the release.
	 * @return string[] PHP files inside wp-admin and wp-includes that the release does not contain.
	 */
	private function added( array $sums ) {
		$found = array();
		foreach ( array( 'wp-admin', 'wp-includes' ) as $folder ) {
			if ( ! is_dir( ABSPATH . $folder ) ) {
				continue;
			}
			try {
				$walker = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( ABSPATH . $folder, FilesystemIterator::SKIP_DOTS ),
					RecursiveIteratorIterator::LEAVES_ONLY,
					RecursiveIteratorIterator::CATCH_GET_CHILD
				);
				foreach ( $walker as $file ) {
					if ( ! preg_match( TKWatchdog_Check_Uploads_Php::PATTERN, $file->getFilename() ) ) {
						continue;
					}
					$relative = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( ABSPATH ) ) ), '/' );
					if ( ! isset( $sums[ $relative ] ) ) {
						$found[] = $relative;
						if ( count( $found ) > 200 ) {
							return $found;
						}
					}
				}
			} catch ( Exception $e ) {
				// A folder that cannot be read is skipped.
				unset( $e );
			}
		}
		return $found;
	}
}
