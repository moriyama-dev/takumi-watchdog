<?php
/**
 * PHP fatal errors: catching them, and keeping a short record.
 *
 * WordPress has a fatal error handler of its own, but it emails the
 * administrator only when the error happens on a protected page - the
 * dashboard, the login page. An error that breaks the public pages and
 * nothing else is shown to visitors and reported to nobody.
 *
 * This handler runs for every request. It only writes down what happened;
 * the "PHP errors" check turns the record into an alert. The one exception
 * is an error never seen before: the next scheduled run may never come if
 * the error has broken everything, so that one is reported on the spot.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Fatals {

	const OPTION = 'tkwatchdog_fatals';

	/** How many different errors are remembered. */
	const KEEP = 20;

	/** An error not seen for this long is forgotten. */
	const FORGET_AFTER = WEEK_IN_SECONDS;

	/** At most one on-the-spot alert in this many seconds. */
	const ALERT_EVERY = 900;

	/**
	 * Memory set aside so that the handler can still work after
	 * "Allowed memory size exhausted".
	 *
	 * @var string|null
	 */
	private static $reserve;

	public static function register() {
		self::$reserve = str_repeat( 'x', 32768 );
		register_shutdown_function( array( __CLASS__, 'handle' ) );
	}

	/**
	 * The error types WordPress itself treats as fatal.
	 *
	 * @return int[]
	 */
	private static function types() {
		return array( E_ERROR, E_PARSE, E_USER_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR );
	}

	public static function handle() {
		self::$reserve = null;

		$error = error_get_last();
		if ( ! is_array( $error ) || ! in_array( $error['type'], self::types(), true ) ) {
			return;
		}

		// WordPress loads a plugin or theme file in a sandbox to see whether
		// it breaks; an error there is the test working, not the site failing.
		if ( defined( 'WP_SANDBOX_SCRAPING' ) && WP_SANDBOX_SCRAPING ) {
			return;
		}
		// Someone at a command line sees the error themselves.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		if ( function_exists( 'wp_installing' ) && wp_installing() ) {
			return;
		}

		try {
			$new = self::record( $error );
			if ( $new ) {
				self::alert_now();
			}
		} catch ( Throwable $e ) {
			// A handler for broken requests must never make them worse.
			unset( $e );
		}
	}

	/**
	 * @param array $error As returned by error_get_last().
	 * @return bool Whether this error has not been seen before (or not for a day).
	 */
	private static function record( array $error ) {
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return false;
		}

		$file    = isset( $error['file'] ) ? (string) $error['file'] : '';
		$line    = isset( $error['line'] ) ? (int) $error['line'] : 0;
		$message = self::clean_message( isset( $error['message'] ) ? (string) $error['message'] : '' );

		// PHP ends the message of an uncaught exception with "in <file>:<line>".
		// The place is kept, and shown, on its own.
		$place = ' in ' . self::short_path( $file ) . ':' . $line;
		if ( strlen( $message ) > strlen( $place ) && substr( $message, -strlen( $place ) ) === $place ) {
			$message = substr( $message, 0, -strlen( $place ) );
		}

		$key = md5( $error['type'] . '|' . $file . '|' . $line . '|' . preg_replace( '/\d+/', '#', $message ) );
		$now = time();

		$all = self::all();
		$new = ! isset( $all[ $key ] ) || $all[ $key ]['last'] < $now - DAY_IN_SECONDS;

		if ( isset( $all[ $key ] ) ) {
			++$all[ $key ]['count'];
			$all[ $key ]['last']  = $now;
			$all[ $key ]['where'] = self::where();
			$all[ $key ]['times'] = array_slice( array_merge( (array) $all[ $key ]['times'], array( $now ) ), -10 );
		} else {
			$all[ $key ] = array(
				'message' => $message,
				'file'    => self::short_path( $file ),
				'line'    => $line,
				'source'  => self::source( $file ),
				'where'   => self::where(),
				'first'   => $now,
				'last'    => $now,
				'count'   => 1,
				'times'   => array( $now ),
			);
		}

		uasort(
			$all,
			static function ( $a, $b ) {
				return $b['last'] <=> $a['last'];
			}
		);
		$all = array_slice( $all, 0, self::KEEP, true );

		update_option( self::OPTION, $all, false );
		return $new;
	}

	/**
	 * Run the "PHP errors" check now, through the ordinary path, so that the
	 * usual rules about who is told what, and how often, still apply.
	 */
	private static function alert_now() {
		if ( ! class_exists( 'TKWatchdog_Runner' ) || ! function_exists( 'wp_remote_post' ) ) {
			return;
		}

		$state = TKWatchdog_Store::state();
		if ( $state['fatal_alert'] > time() - self::ALERT_EVERY ) {
			return;
		}
		TKWatchdog_Store::set_state( array( 'fatal_alert' => time() ) );

		// The error may have struck before WordPress loaded the functions
		// that send email. WordPress's own handler loads them the same way.
		if ( ! function_exists( 'wp_mail' ) ) {
			require_once ABSPATH . WPINC . '/pluggable.php';
		}

		TKWatchdog_Runner::run( array( 'php_errors' ), 'fatal' );
	}

	// ------------------------------------------------------------------
	// Reading the record.
	// ------------------------------------------------------------------

	/**
	 * @return array[] Keyed by a hash of the error, newest first.
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$out   = array();
		$limit = time() - self::FORGET_AFTER;
		foreach ( is_array( $saved ) ? $saved : array() as $key => $row ) {
			if ( is_array( $row ) && isset( $row['last'], $row['message'] ) && $row['last'] >= $limit ) {
				$out[ $key ] = wp_parse_args(
					$row,
					array(
						'file'   => '',
						'line'   => 0,
						'source' => array(
							'type' => 'other',
							'slug' => '',
						),
						'where'  => '',
						'first'  => $row['last'],
						'count'  => 1,
						'times'  => array( $row['last'] ),
					)
				);
			}
		}
		return $out;
	}

	/**
	 * @param int $seconds How far back to look.
	 * @return array[] The errors that happened in that time.
	 */
	public static function since( $seconds ) {
		$from = time() - $seconds;
		return array_filter(
			self::all(),
			static function ( $row ) use ( $from ) {
				return $row['last'] >= $from;
			}
		);
	}

	public static function clear() {
		delete_option( self::OPTION );
	}

	// ------------------------------------------------------------------
	// Describing an error.
	// ------------------------------------------------------------------

	/**
	 * The first line is the error; what follows an uncaught exception is a
	 * stack trace, which can carry arguments - passwords among them.
	 *
	 * @param string $message Raw message.
	 * @return string
	 */
	private static function clean_message( $message ) {
		$message = preg_split( '/\R/', $message )[0];
		$message = self::short_path( $message );
		return function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 300 ) : substr( $message, 0, 300 );
	}

	/**
	 * @param string $text A path, or text with paths in it.
	 * @return string The same without the part that leads up to the site.
	 */
	private static function short_path( $text ) {
		$text = str_replace( '\\', '/', $text );
		$root = str_replace( '\\', '/', ABSPATH );
		return str_replace( $root, '', $text );
	}

	/**
	 * Which part of the site the file belongs to.
	 *
	 * @param string $file Absolute path.
	 * @return array{type:string,slug:string}
	 */
	private static function source( $file ) {
		$file = str_replace( '\\', '/', $file );
		$dirs = array(
			'plugin'    => defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '',
			'mu-plugin' => defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '',
			'theme'     => defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/themes' : '',
		);
		foreach ( $dirs as $type => $dir ) {
			$dir = rtrim( str_replace( '\\', '/', $dir ), '/' ) . '/';
			if ( '/' !== $dir && 0 === strpos( $file, $dir ) ) {
				$rest = explode( '/', substr( $file, strlen( $dir ) ) );
				return array(
					'type' => $type,
					'slug' => preg_replace( '/\.php$/', '', $rest[0] ),
				);
			}
		}

		$root = str_replace( '\\', '/', ABSPATH );
		foreach ( array( 'wp-includes/', 'wp-admin/' ) as $core ) {
			if ( 0 === strpos( $file, $root . $core ) ) {
				return array(
					'type' => 'core',
					'slug' => '',
				);
			}
		}
		return array(
			'type' => 'other',
			'slug' => '',
		);
	}

	/**
	 * What kind of request was being served.
	 *
	 * @return string
	 */
	private static function where() {
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return 'cron';
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return 'ajax';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return 'admin';
		}
		return 'front';
	}
}
