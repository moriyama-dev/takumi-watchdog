<?php
/**
 * Does WordPress's own Site Health screen show a critical issue?
 *
 * WordPress tests a few dozen things about the server and the setup - the
 * database version, required PHP modules, the REST API, whether errors are
 * shown to visitors - and puts the result under Tools > Site Health, where
 * it waits for somebody to look. Plugins add tests of their own.
 *
 * WordPress runs those tests once a week in the background. This check
 * listens to that run, asks for one a day instead, and reports what came
 * out as critical. Nothing is tested twice: the tests that overlap with
 * the watchdog's own checks are left out.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Site_Health extends TKWatchdog_Check {

	const OPTION = 'tkwatchdog_site_health';

	/** The hook of WordPress's own weekly run. */
	const HOOK = 'wp_site_health_scheduled_check';

	const FRESH = 26 * HOUR_IN_SECONDS;

	/**
	 * Site Health tests the watchdog covers in its own way, or that report
	 * a choice rather than a fault.
	 *
	 * "plugin_theme_auto_updates" turns critical on every site where a plugin
	 * or the host applies the updates instead of WordPress: it only says
	 * that the "Enable auto-updates" links are still shown. Whether updates
	 * really arrive is what the Updates check watches.
	 */
	const SKIP = array(
		'scheduled_events',
		'loopback_requests',
		'page_cache',
		'wordpress_version',
		'plugin_version',
		'theme_version',
		'background_updates',
		'plugin_theme_auto_updates',
	);

	/**
	 * @var array|null Results gathered during the current run of the tests.
	 */
	private static $collected;

	public function id() {
		return 'site_health';
	}

	public function label() {
		return __( 'Site Health', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'WordPress\'s own tests under Tools > Site Health show no critical issue.', 'takumi-watchdog' );
	}

	public function interval() {
		return 6 * HOUR_IN_SECONDS;
	}

	// ------------------------------------------------------------------
	// Listening to WordPress's run.
	// ------------------------------------------------------------------

	public static function listen() {
		add_action( self::HOOK, array( __CLASS__, 'start' ), 1 );
		add_action( self::HOOK, array( __CLASS__, 'finish' ), 999 );
	}

	public static function start() {
		self::$collected = array();
		add_filter( 'site_status_test_result', array( __CLASS__, 'collect' ), 999 );
	}

	/**
	 * @param mixed $result The result of one test.
	 * @return mixed Unchanged.
	 */
	public static function collect( $result ) {
		if ( is_array( self::$collected ) && is_array( $result ) && isset( $result['status'], $result['test'] ) && 'critical' === $result['status'] ) {
			$text = isset( $result['description'] ) ? trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $result['description'] ) ) ) : '';
			self::$collected[ sanitize_key( $result['test'] ) ] = array(
				'label' => isset( $result['label'] ) ? wp_strip_all_tags( (string) $result['label'] ) : (string) $result['test'],
				'text'  => mb_strlen( $text ) > 300 ? mb_substr( $text, 0, 297 ) . '...' : $text,
			);
		}
		return $result;
	}

	public static function finish() {
		remove_filter( 'site_status_test_result', array( __CLASS__, 'collect' ), 999 );
		if ( is_array( self::$collected ) ) {
			update_option(
				self::OPTION,
				array(
					'time'     => time(),
					'critical' => self::$collected,
				),
				false
			);
		}
		self::$collected = null;
	}

	// ------------------------------------------------------------------
	// The check.
	// ------------------------------------------------------------------

	public function run() {
		$saved = get_option( self::OPTION, array() );
		$time  = is_array( $saved ) && isset( $saved['time'] ) ? (int) $saved['time'] : 0;

		if ( $time < time() - self::FRESH ) {
			// Ask WordPress to run its tests soon, in a request of their own.
			// They are too slow to run inside this one.
			if ( ! wp_next_scheduled( self::HOOK ) || wp_next_scheduled( self::HOOK ) > time() + HOUR_IN_SECONDS ) {
				wp_schedule_single_event( time(), self::HOOK );
			}
			if ( ! $time ) {
				$result          = $this->unknown( __( 'Waiting for WordPress to finish its own tests. They run in the background.', 'takumi-watchdog' ) );
				$result['again'] = 10 * MINUTE_IN_SECONDS;
				return $result;
			}
		}

		/**
		 * Filters the Site Health tests whose result the watchdog ignores.
		 *
		 * @param string[] $skip Test names, as WordPress knows them.
		 */
		$skip     = (array) apply_filters( 'tkwatchdog_site_health_skip', self::SKIP );
		$critical = array_diff_key( (array) $saved['critical'], array_flip( $skip ) );

		if ( ! $critical ) {
			return $this->ok(
				/* translators: %s: date and time */
				sprintf( __( 'No critical issue when WordPress last ran its tests, on %s.', 'takumi-watchdog' ), $this->when( $time ) )
			);
		}

		$lines = array();
		foreach ( $critical as $row ) {
			$lines[] = $row['label'];
			if ( '' !== $row['text'] ) {
				$lines[] = '  ' . $row['text'];
			}
		}

		$labels = wp_list_pluck( $critical, 'label' );

		return $this->problem(
			self::WARNING,
			1 === count( $critical )
				? sprintf(
					/* translators: %s: title of a Site Health test result */
					__( 'Site Health: %s', 'takumi-watchdog' ),
					reset( $labels )
				)
				: sprintf(
					/* translators: %d: number of issues */
					__( 'Site Health shows %d critical issues', 'takumi-watchdog' ),
					count( $critical )
				),
			implode( "\n", $lines ),
			__( 'Tools > Site Health explains each issue and what to do about it. Most of them are for your host to fix.', 'takumi-watchdog' ),
			array_keys( $critical )
		);
	}
}
