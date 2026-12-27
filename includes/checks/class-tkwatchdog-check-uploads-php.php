<?php
/**
 * Are there PHP files in the uploads folder?
 *
 * The uploads folder is for images and documents, and it is the one place
 * WordPress lets the web server write to freely. A script that got in
 * through a hole in a plugin usually lands here.
 *
 * Some plugins put PHP files of their own in the folder, so a finding is
 * a reason to look, not proof of a break-in. The index.php that plugins
 * leave behind to hide a folder's listing is not counted - but only when
 * it really does nothing: a small index.php that runs code is reported
 * like any other file.
 *
 * A large uploads folder is read a few top-level folders at a time.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Uploads_Php extends TKWatchdog_Check {

	const OPTION = 'tkwatchdog_scan';

	/** File names the web server may run as PHP. */
	const PATTERN = '/\.(php\d?|phtml|pht|phar)$/i';

	/** Seconds one run may spend reading folders. */
	const SECONDS = 5;

	/** Seconds one top-level folder may take before it is given up on. */
	const FOLDER_SECONDS = 8;

	const MAX_FOUND  = 200;
	const MAX_LISTED = 15;

	/** An index.php larger than this many bytes is never taken for a placeholder. */
	const PLACEHOLDER_BYTES = 4096;

	/** The only functions a placeholder index.php may call. */
	const PLACEHOLDER_CALLS = array( 'header', 'http_response_code', 'defined', 'true', 'false', 'null' );

	public function id() {
		return 'uploads_php';
	}

	public function label() {
		return __( 'Uploads folder', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'The uploads folder holds no PHP files. Scripts planted through a security hole usually end up there.', 'takumi-watchdog' );
	}

	public function interval() {
		return DAY_IN_SECONDS;
	}

	public function heavy() {
		return true;
	}

	public function run() {
		$uploads = wp_upload_dir( null, false );
		$base    = isset( $uploads['basedir'] ) ? untrailingslashit( (string) $uploads['basedir'] ) : '';
		if ( '' === $base || ! is_dir( $base ) ) {
			return $this->ok( __( 'There is no uploads folder yet.', 'takumi-watchdog' ) );
		}

		$all  = get_option( self::OPTION, array() );
		$all  = is_array( $all ) ? $all : array();
		$scan = isset( $all['uploads'] ) && is_array( $all['uploads'] ) ? $all['uploads'] : array();
		if ( ! isset( $scan['left'], $scan['found'], $scan['skipped'], $scan['total'] ) || ! is_array( $scan['left'] ) ) {
			$units = $this->units( $base );
			$scan  = array(
				'left'    => $units,
				'found'   => array(),
				'skipped' => array(),
				'total'   => count( $units ),
			);
		}

		/**
		 * Filters the paths inside the uploads folder where PHP files are expected.
		 *
		 * @param string[] $ignore Paths relative to the uploads folder, e.g. "some-plugin/cache/".
		 */
		$ignore = array_filter( array_map( 'strval', (array) apply_filters( 'tkwatchdog_uploads_php_ignore', array() ) ) );

		$deadline = min( TKWatchdog_Runner::deadline(), microtime( true ) + self::SECONDS );
		while ( $scan['left'] && microtime( true ) < $deadline && count( $scan['found'] ) < self::MAX_FOUND ) {
			$unit = array_shift( $scan['left'] );
			if ( ! $this->walk( $base, $unit, microtime( true ) + self::FOLDER_SECONDS, $ignore, $scan['found'] ) ) {
				$scan['skipped'][] = $unit;
			}
		}

		if ( $scan['left'] && count( $scan['found'] ) < self::MAX_FOUND ) {
			$all['uploads'] = $scan;
			update_option( self::OPTION, $all, false );
			$result = $this->unknown(
				sprintf(
					/* translators: 1: number of folders read, 2: number of folders in total */
					__( 'Still reading the uploads folder: %1$d of %2$d folders so far. It continues with the next run.', 'takumi-watchdog' ),
					$scan['total'] - count( $scan['left'] ),
					$scan['total']
				)
			);
			$result['again'] = 5 * MINUTE_IN_SECONDS;
			return $result;
		}

		unset( $all['uploads'] );
		update_option( self::OPTION, $all, false );

		$found   = array_values( array_unique( $scan['found'] ) );
		$skipped = array_filter( $scan['skipped'], 'strlen' );
		$note    = $skipped
			? ' ' . sprintf(
				/* translators: %s: list of folder names */
				__( 'Too large to read completely: %s.', 'takumi-watchdog' ),
				$this->list_some( $skipped, 3 )
			)
			: '';

		if ( ! $found ) {
			return $this->ok( __( 'No PHP file in the uploads folder.', 'takumi-watchdog' ) . $note );
		}

		$lines = array_slice( $found, 0, self::MAX_LISTED );
		if ( count( $found ) > self::MAX_LISTED ) {
			/* translators: %d: number of entries not listed */
			$lines[] = sprintf( __( '...and %d more.', 'takumi-watchdog' ), count( $found ) - self::MAX_LISTED );
		}
		$lines[] = __( 'The paths are relative to the uploads folder. That folder is meant for images and documents. Some plugins keep PHP files of their own there, but so do scripts planted through a security hole.', 'takumi-watchdog' ) . $note;

		return $this->problem(
			self::WARNING,
			/* translators: %d: number of files */
			sprintf( _n( '%d PHP file found in the uploads folder', '%d PHP files found in the uploads folder', count( $found ), 'takumi-watchdog' ), count( $found ) ),
			implode( "\n", $lines ),
			__( 'Look at where each file is and when it was changed. If it sits in a folder named after a plugin you use, it is probably that plugin\'s. If you cannot tell where it came from, do not open it in the browser: download it, have it looked at, and treat the site as broken into until you know.', 'takumi-watchdog' ),
			array_slice( $found, 0, 50 ),
			array( 'found' => count( $found ) )
		);
	}

	/**
	 * @param string $base Uploads folder.
	 * @return string[] The top-level folders, and an empty string for the
	 *                  files that lie directly in the uploads folder.
	 */
	private function units( $base ) {
		$units = array( '' );
		try {
			foreach ( new DirectoryIterator( $base ) as $entry ) {
				if ( $entry->isDir() && ! $entry->isDot() && ! $entry->isLink() ) {
					$units[] = $entry->getFilename();
				}
			}
		} catch ( Exception $e ) {
			unset( $e );
		}
		sort( $units );
		return $units;
	}

	/**
	 * @param string   $base     Uploads folder.
	 * @param string   $unit     Top-level folder, or an empty string for the files directly in the uploads folder.
	 * @param float    $deadline microtime( true ) after which the folder is given up on.
	 * @param string[] $ignore   Relative paths to leave out.
	 * @param string[] $found    Collects the relative paths of the PHP files.
	 * @return bool False when the folder could not be read to the end.
	 */
	private function walk( $base, $unit, $deadline, array $ignore, array &$found ) {
		try {
			if ( '' === $unit ) {
				$walker = new IteratorIterator( new FilesystemIterator( $base, FilesystemIterator::SKIP_DOTS ) );
			} else {
				$walker = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( $base . '/' . $unit, FilesystemIterator::SKIP_DOTS ),
					RecursiveIteratorIterator::LEAVES_ONLY,
					RecursiveIteratorIterator::CATCH_GET_CHILD
				);
			}

			$seen = 0;
			foreach ( $walker as $file ) {
				if ( 0 === ++$seen % 500 && microtime( true ) > $deadline ) {
					return false;
				}
				$name = $file->getFilename();
				if ( ! preg_match( self::PATTERN, $name ) || ! $file->isFile() ) {
					continue;
				}
				if ( 'index.php' === strtolower( $name ) && $this->is_placeholder( $file->getPathname(), (int) $file->getSize() ) ) {
					continue;
				}
				$relative = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( $base ) ) ), '/' );
				foreach ( $ignore as $prefix ) {
					if ( 0 === strpos( $relative, ltrim( $prefix, '/' ) ) ) {
						continue 2;
					}
				}
				$found[] = $relative;
				if ( count( $found ) >= self::MAX_FOUND ) {
					return true;
				}
			}
		} catch ( Exception $e ) {
			unset( $e );
			return false;
		}
		return true;
	}

	/**
	 * Is this index.php one of the placeholders that hide a folder's listing?
	 *
	 * "<?php // Silence is golden." is the best known one. Others send a
	 * "not found" header, or stop when WordPress is not loaded. What they
	 * have in common is that they cannot do anything else, and that is what
	 * is tested here: the file may hold comments, header(), exit and plain
	 * text values. A variable, an assignment, an include or any other
	 * function call means it is not a placeholder, however small it is.
	 * That includes a call whose name is not written out, such as
	 * $_SERVER['HTTP_X']( ... ) or 'system'( ... ): a bracket may only open
	 * after one of the allowed names.
	 *
	 * @param string $path Full path of the file.
	 * @param int    $size Its size in bytes.
	 * @return bool
	 */
	private function is_placeholder( $path, $size ) {
		if ( 0 === $size ) {
			return true;
		}
		if ( $size > self::PLACEHOLDER_BYTES || ! function_exists( 'token_get_all' ) || ! is_readable( $path ) ) {
			return false;
		}

		// The source without its comments. An empty answer means it could not be read.
		$code = php_strip_whitespace( $path );
		if ( '' === $code ) {
			return false;
		}

		$harmless = array( T_OPEN_TAG, T_CLOSE_TAG, T_EXIT, T_RETURN, T_IF, T_BOOLEAN_OR, T_BOOLEAN_AND, T_LOGICAL_OR, T_LOGICAL_AND, T_CONSTANT_ENCAPSED_STRING, T_LNUMBER );
		$may_open = array( T_EXIT, T_IF, T_BOOLEAN_OR, T_BOOLEAN_AND, T_LOGICAL_OR, T_LOGICAL_AND, T_STRING, '(', '!', '.', ',' );
		$previous = null;

		foreach ( token_get_all( $code ) as $token ) {
			$type = is_array( $token ) ? $token[0] : $token;
			if ( T_WHITESPACE === $type || T_COMMENT === $type || T_DOC_COMMENT === $type ) {
				continue;
			}

			if ( ! is_array( $token ) ) {
				if ( false === strpos( '();.,![]{}', $token ) ) {
					return false;
				}
				if ( '(' === $token && ! in_array( $previous, $may_open, true ) ) {
					return false;
				}
			} elseif ( T_STRING === $type ) {
				if ( ! in_array( strtolower( $token[1] ), self::PLACEHOLDER_CALLS, true ) ) {
					return false;
				}
			} elseif ( T_VARIABLE === $type ) {
				if ( '$_SERVER' !== $token[1] ) {
					return false;
				}
			} elseif ( T_INLINE_HTML === $type ) {
				if ( '' !== trim( $token[1] ) ) {
					return false;
				}
				continue;
			} elseif ( ! in_array( $type, $harmless, true ) ) {
				return false;
			}

			$previous = $type;
		}
		return true;
	}
}
