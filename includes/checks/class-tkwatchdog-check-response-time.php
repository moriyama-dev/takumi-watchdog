<?php
/**
 * Has the site become slow?
 *
 * Measured from the server itself, so the number is the time WordPress
 * needs to produce the home page (or the page cache needs to hand it
 * over), without the network in between. One slow answer means nothing;
 * three in a row do.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Response_Time extends TKWatchdog_Check {

	public function id() {
		return 'response_time';
	}

	public function label() {
		return __( 'Speed', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'The server produces the home page within the time you set.', 'takumi-watchdog' );
	}

	public function interval() {
		return 5 * MINUTE_IN_SECONDS;
	}

	public function confirm() {
		return 3;
	}

	public function recover() {
		return 2;
	}

	public function heavy() {
		return true;
	}

	public function run() {
		$limit   = max( 1, (int) TKWatchdog_Settings::get( 'slow_seconds' ) );
		$seconds = TKWatchdog_Check_Pages::home_seconds();

		if ( null === $seconds ) {
			$before   = microtime( true );
			$response = TKWatchdog_Check_Pages::fetch( home_url( '/' ), TKWatchdog_Check_Pages::HOME_TIMEOUT );
			if ( is_wp_error( $response ) ) {
				return $this->unknown( __( 'The home page did not answer, so there is no time to report. See "Pages".', 'takumi-watchdog' ) );
			}
			$seconds = microtime( true ) - $before;
		}

		$shown = number_format_i18n( $seconds, 1 );
		$data  = array( 'seconds' => round( $seconds, 2 ) );

		if ( $seconds < 0.1 ) {
			// "0.0 seconds" would read as if nothing had been measured.
			return $this->ok( __( 'The home page took less than a tenth of a second.', 'takumi-watchdog' ), $data );
		}

		if ( $seconds <= $limit ) {
			/* translators: %s: number of seconds, e.g. 0.4 */
			return $this->ok( sprintf( __( 'The home page took %s seconds.', 'takumi-watchdog' ), $shown ), $data );
		}

		return $this->problem(
			self::WARNING,
			/* translators: 1: number of seconds, e.g. 7.2, 2: the limit in seconds */
			sprintf( __( 'The home page takes %1$s seconds to load (limit: %2$d)', 'takumi-watchdog' ), $shown, $limit ),
			__( 'Measured from the server itself, several times in a row. It is the time the server needs to produce the page, before any network delay is added.', 'takumi-watchdog' ),
			__( 'Usual causes: a plugin doing slow work on every page, a slow database, or a server short of memory or CPU. If the site uses a page cache, check that it is still switched on.', 'takumi-watchdog' ),
			array( 'slow' ),
			$data
		);
	}
}
