<?php
/**
 * Do the pages visitors see still come out right?
 *
 * The home page, plus up to five pages named in the settings, are fetched
 * the way a visitor who is not logged in would fetch them. A page fails
 * when it cannot be reached, answers with an error status, comes back
 * blank, shows a PHP error message, or lacks a text it is supposed to
 * contain.
 *
 * The request comes from the server itself. That says nothing about the
 * network between the server and its visitors - DNS, a firewall, a CDN.
 * For those, something outside has to look: see TKWatchdog_Heartbeat.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Pages extends TKWatchdog_Check {

	const HOME_TIMEOUT = 8;
	const PAGE_TIMEOUT = 6;

	/** Seconds after which no further page is fetched in the same run. */
	const BUDGET = 14;

	/**
	 * How long the home page took in this request, if it was fetched.
	 *
	 * @var float|null
	 */
	private static $home_seconds;

	public function id() {
		return 'pages';
	}

	public function label() {
		return __( 'Pages', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'The home page and the pages you list load for visitors, and are not blank or an error page.', 'takumi-watchdog' );
	}

	public function interval() {
		return 5 * MINUTE_IN_SECONDS;
	}

	/**
	 * A single failed request is often a restart or a deploy in progress.
	 */
	public function confirm() {
		return 2;
	}

	public function recover() {
		return 2;
	}

	public function heavy() {
		return true;
	}

	public function prepare() {
		self::$home_seconds = null;
	}

	/**
	 * @return float|null Seconds, or null when the home page was not fetched
	 *                    in this request or did not answer.
	 */
	public static function home_seconds() {
		return self::$home_seconds;
	}

	/**
	 * @param string $url     Address.
	 * @param int    $timeout Seconds.
	 * @return array|WP_Error
	 */
	public static function fetch( $url, $timeout ) {
		return wp_remote_get(
			$url,
			array(
				'timeout'     => $timeout,
				'redirection' => 5,
				'cookies'     => array(),
				'headers'     => array( 'Accept' => 'text/html,*/*;q=0.8' ),
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $url ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
			)
		);
	}

	public function run() {
		$targets = array_merge(
			array(
				array(
					'path' => '/',
					'text' => '',
				),
			),
			TKWatchdog_Settings::pages()
		);

		$started = microtime( true );
		$faults  = array();
		$reached = false;
		$checked = 0;

		foreach ( $targets as $index => $target ) {
			if ( $index > 0 && microtime( true ) - $started > self::BUDGET ) {
				break;
			}
			$home     = 0 === $index;
			$url      = home_url( $target['path'] );
			$before   = microtime( true );
			$response = self::fetch( $url, $home ? self::HOME_TIMEOUT : self::PAGE_TIMEOUT );
			$seconds  = microtime( true ) - $before;
			++$checked;

			if ( ! is_wp_error( $response ) ) {
				$reached = true;
				if ( $home ) {
					self::$home_seconds = $seconds;
				}
			}

			$fault = $this->judge( $response, $target['text'], $home ? self::HOME_TIMEOUT : self::PAGE_TIMEOUT );
			if ( $fault ) {
				$faults[] = array(
					'path' => $target['path'],
					'url'  => $url,
					'code' => $fault[0],
					'text' => $this->sentence( $home, $target['path'], $fault[1] ),
				);
			}
		}

		// Whether this site has ever managed to fetch one of its own pages.
		// Until it has, a failure to connect may only mean that the host
		// does not let a site talk to itself.
		$stored = TKWatchdog_Store::checks();
		$ever   = $reached || ! empty( $stored[ $this->id() ]['data']['reached'] );
		$data   = array(
			'reached' => $ever,
			'pages'   => $checked,
		);

		if ( ! $faults ) {
			return $this->ok(
				/* translators: %d: number of pages */
				sprintf( _n( '%d page loads.', '%d pages load.', $checked, 'takumi-watchdog' ), $checked ),
				$data
			);
		}

		$connection_only = ! array_filter(
			$faults,
			static function ( $fault ) {
				return ! in_array( $fault['code'], array( 'unreachable', 'timeout' ), true );
			}
		);

		$lines = array();
		$items = array();
		foreach ( $faults as $fault ) {
			$lines[] = $fault['text'] . ' - ' . $fault['url'];
			$items[] = $fault['path'] . '|' . $fault['code'];
		}

		if ( $connection_only && ! $ever ) {
			return $this->problem(
				self::WARNING,
				__( 'This site cannot open its own pages, so the pages are not being checked', 'takumi-watchdog' ),
				implode( "\n", $lines ) . "\n" . __( 'Visitors may be unaffected: some hosts do not let a site connect to itself. But then nothing on the inside can tell whether the pages load.', 'takumi-watchdog' ),
				__( 'Open the site from another device. If it loads, ask your host to allow loopback requests, and until then let an outside monitor read the status address shown in the settings.', 'takumi-watchdog' ),
				array( 'loopback' ),
				$data
			);
		}

		$summary = 1 === count( $faults )
			? $faults[0]['text']
			: sprintf(
				/* translators: %d: number of pages */
				__( '%d pages have a problem', 'takumi-watchdog' ),
				count( $faults )
			);

		return $this->problem(
			self::CRITICAL,
			$summary,
			implode( "\n", $lines ) . "\n" . __( 'This is what a visitor who is not logged in gets.', 'takumi-watchdog' ),
			$this->advice( $faults[0]['code'] ),
			$items,
			$data
		);
	}

	/**
	 * @param array|WP_Error $response What came back.
	 * @param string         $must     Text the page has to contain, or an empty string.
	 * @param int            $timeout  Seconds that were allowed.
	 * @return array|null Null when the page is fine; otherwise a code and
	 *                    the end of a sentence that starts with the page.
	 */
	private function judge( $response, $must, $timeout ) {
		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			if ( false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'timeout' ) ) {
				/* translators: %d: number of seconds */
				return array( 'timeout', sprintf( __( 'did not answer within %d seconds', 'takumi-watchdog' ), $timeout ) );
			}
			if ( false !== stripos( $message, 'redirect' ) ) {
				return array( 'redirects', __( 'redirects in a loop', 'takumi-watchdog' ) );
			}
			/* translators: %s: error message from the HTTP library */
			return array( 'unreachable', sprintf( __( 'could not be reached (%s)', 'takumi-watchdog' ), $message ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 429 === $status ) {
			// Something in front of the site is limiting how often the
			// server may ask. Not a fault of the page.
			return null;
		}
		if ( $status >= 400 ) {
			/* translators: %d: HTTP status code */
			return array( $status >= 500 ? 'http_5xx' : 'http_4xx', sprintf( __( 'answers with an error (HTTP %d)', 'takumi-watchdog' ), $status ) );
		}

		$body = (string) wp_remote_retrieve_body( $response );
		$type = (string) wp_remote_retrieve_header( $response, 'content-type' );
		$html = '' === $type || false !== stripos( $type, 'html' );

		if ( $html && strlen( trim( $body ) ) < 64 ) {
			return array( 'blank', __( 'is a blank page', 'takumi-watchdog' ) );
		}
		if ( $html && preg_match( '#<b>(Fatal error|Parse error)</b>:#', $body ) ) {
			return array( 'php_error', __( 'shows a PHP error message', 'takumi-watchdog' ) );
		}
		if ( '' !== $must && false === stripos( html_entity_decode( $body, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $must ) ) {
			/* translators: %s: a piece of text */
			return array( 'text_missing', sprintf( __( 'does not contain the text "%s"', 'takumi-watchdog' ), $must ) );
		}
		return null;
	}

	/**
	 * @param bool   $home  Whether it is the home page.
	 * @param string $path  Path of the page.
	 * @param string $fault What is wrong, as the end of a sentence.
	 * @return string
	 */
	private function sentence( $home, $path, $fault ) {
		if ( $home ) {
			/* translators: %s: what is wrong, e.g. "answers with an error (HTTP 500)" */
			return sprintf( __( 'The home page %s', 'takumi-watchdog' ), $fault );
		}
		/* translators: 1: path of a page, 2: what is wrong, e.g. "is a blank page" */
		return sprintf( __( 'The page %1$s %2$s', 'takumi-watchdog' ), $path, $fault );
	}

	/**
	 * @param string $code Kind of fault.
	 * @return string
	 */
	private function advice( $code ) {
		switch ( $code ) {
			case 'http_4xx':
				return __( 'Check that the page still exists and is published, and that no security rule or login requirement is blocking it.', 'takumi-watchdog' );
			case 'unreachable':
			case 'timeout':
			case 'redirects':
				return __( 'Open the page in a private browser window. If it does not load there either, the web server or the database is in trouble: contact your host.', 'takumi-watchdog' );
			case 'text_missing':
				return __( 'Open the page and look for the text. If the page was changed on purpose, change the text in the settings.', 'takumi-watchdog' );
			default:
				return __( 'Open the page in a private browser window to see what visitors see. If a plugin or the theme is the cause, "PHP errors" on the Takumi Watchdog screen names it; the full error is in your server\'s PHP error log.', 'takumi-watchdog' );
		}
	}
}
