<?php
/**
 * Is the site still able to send email?
 *
 * Reads what TKWatchdog_Mail wrote down. All WordPress can know is whether
 * the mail system accepted a message; whether it arrived in an inbox is
 * beyond what a site can see.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Email extends TKWatchdog_Check {

	const WINDOW = DAY_IN_SECONDS;

	public function id() {
		return 'email';
	}

	public function label() {
		return __( 'Email', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'The emails WordPress sends - password resets, orders, contact forms - are accepted by the mail system.', 'takumi-watchdog' );
	}

	public function interval() {
		return 10 * MINUTE_IN_SECONDS;
	}

	public function run() {
		$data  = TKWatchdog_Mail::data();
		$since = max( (int) $data['ok'], time() - self::WINDOW );
		$fails = array();
		foreach ( (array) $data['fails'] as $fail ) {
			if ( $fail['time'] > $since ) {
				$fails[] = $fail;
			}
		}

		if ( ! $fails ) {
			if ( $data['ok'] ) {
				/* translators: %s: date and time */
				return $this->ok( sprintf( __( 'The last email was accepted on %s.', 'takumi-watchdog' ), $this->when( (int) $data['ok'] ) ) );
			}
			return $this->ok( __( 'No email has failed.', 'takumi-watchdog' ) );
		}

		$last  = end( $fails );
		$lines = array(
			sprintf(
				/* translators: 1: number of emails, 2: date and time */
				_n( '%1$d email could not be sent. The last time was %2$s.', '%1$d emails in a row could not be sent. The last time was %2$s.', count( $fails ), 'takumi-watchdog' ),
				count( $fails ),
				$this->when( (int) $last['time'] )
			),
		);
		if ( '' !== $last['message'] ) {
			/* translators: %s: error message from the mail system */
			$lines[] = sprintf( __( 'The mail system said: %s', 'takumi-watchdog' ), $last['message'] );
		}
		$lines[] = __( 'While this lasts, password resets, order confirmations and contact form messages are not going out either. Alerts from Takumi Watchdog are kept and sent again once email works; the webhook, if you set one, is not affected.', 'takumi-watchdog' );

		return $this->problem(
			count( $fails ) >= 2 ? self::CRITICAL : self::WARNING,
			__( 'The site cannot send email', 'takumi-watchdog' ),
			implode( "\n", $lines ),
			__( 'Use "Send a test alert" on the Takumi Watchdog screen to try again. If it fails too, check the settings of your SMTP plugin - an expired password or API key is the usual cause - or ask your host whether outgoing mail is blocked.', 'takumi-watchdog' ),
			array( 'failing' ),
			array( 'failures' => count( $fails ) )
		);
	}
}
