<?php
/**
 * Keeps count of the emails WordPress fails to send.
 *
 * WordPress reports a failed email to whatever called wp_mail(), and most
 * callers ignore the answer: a contact form says "thank you" and the message
 * is gone. The failure is announced on a hook, though, and this listens.
 *
 * Nothing about the emails themselves is kept - no addresses, no subjects,
 * no contents. Only when it happened and what the mail system said.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Mail {

	const OPTION = 'tkwatchdog_mail';

	/** How many failures are remembered. */
	const KEEP = 10;

	public static function init() {
		add_action( 'wp_mail_failed', array( __CLASS__, 'failed' ) );
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'succeeded' ) );
	}

	public static function data() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $saved ) ? $saved : array(),
			array(
				'ok'    => 0,
				'fails' => array(),
			)
		);
	}

	/**
	 * @param WP_Error $error What went wrong.
	 */
	public static function failed( $error ) {
		$data            = self::data();
		$data['fails'][] = array(
			'time'    => time(),
			'message' => is_wp_error( $error ) ? mb_substr( wp_strip_all_tags( $error->get_error_message() ), 0, 300 ) : '',
		);
		$data['fails']   = array_slice( $data['fails'], -self::KEEP );
		update_option( self::OPTION, $data, false );
	}

	/**
	 * "Succeeded" means the mail system accepted the message, not that it
	 * arrived. That is as far as WordPress can see.
	 *
	 * Written at most once a minute, and at once when it ends a run of
	 * failures: a site that sends a hundred emails in a row should not
	 * write to the database a hundred times for this.
	 */
	public static function succeeded() {
		$data = self::data();
		$last = $data['fails'] ? end( $data['fails'] ) : null;
		$now  = time();

		if ( $now - $data['ok'] < MINUTE_IN_SECONDS && ( ! $last || $last['time'] <= $data['ok'] ) ) {
			return;
		}
		$data['ok'] = $now;
		update_option( self::OPTION, $data, false );
	}

	/**
	 * @return string What the mail system said the last time it failed.
	 */
	public static function last_error() {
		$data = self::data();
		$last = $data['fails'] ? end( $data['fails'] ) : null;
		return $last ? (string) $last['message'] : '';
	}
}
