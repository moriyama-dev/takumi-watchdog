<?php
/**
 * Writes the message and sends it: by email, and to a webhook if one is set.
 *
 * Plain text throughout. What is wrong, since when, what it means, and
 * what to do - in that order, so that the first lines are enough to decide
 * whether to drop everything.
 *
 * An email that could not be sent is kept and tried again with the next
 * runs. The webhook is not: chat services are either there or not, and a
 * late message there is worse than none.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Notifier {

	/** How often an email is tried before it is given up on. */
	const TRIES = 5;

	/** After this long, an email that still could not be sent is dropped. */
	const GIVE_UP = 2 * DAY_IN_SECONDS;

	// ------------------------------------------------------------------
	// Sending.
	// ------------------------------------------------------------------

	/**
	 * @param array   $changes new, changed, resolved, reminders: lists of problems as TKWatchdog_Runner describes them.
	 * @param array[] $events  One-off changes on the site.
	 * @param array[] $still   The other problems that are open.
	 * @return array email and webhook: true, false or an error message; null when not configured.
	 */
	public static function send( array $changes, array $events, array $still ) {
		$subject = self::subject( $changes, $events );
		$body    = self::body( $changes, $events, $still );

		$also = array();
		foreach ( $events as $event ) {
			if ( ! empty( $event['also'] ) && is_email( $event['also'] ) ) {
				$also[] = $event['also'];
			}
		}

		$email = self::mail( $subject, $body, true, $also );
		$hook  = self::webhook( $subject, self::short( $changes, $events ), self::payload( $changes, $events, $still ) );

		return array(
			'email'   => $email,
			'webhook' => $hook,
		);
	}

	/**
	 * A message that says nothing is wrong, to prove that messages arrive.
	 *
	 * @return array See send().
	 */
	public static function test() {
		$site = self::site_name();
		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] Test alert from Takumi Watchdog', 'takumi-watchdog' ), $site );
		$lines   = array(
			/* translators: %s: site address */
			sprintf( __( 'This is a test from Takumi Watchdog on %s.', 'takumi-watchdog' ), home_url( '/' ) ),
			'',
			__( 'Nothing is wrong. Somebody pressed "Send a test alert" to see whether alerts arrive - and this one did.', 'takumi-watchdog' ),
			'',
			__( 'Real alerts look like this one: plain text that says what is wrong, since when, and what to do about it.', 'takumi-watchdog' ),
		);
		$body    = implode( "\n", $lines ) . self::footer();

		return array(
			'email'   => self::mail( $subject, $body, false, array() ),
			'webhook' => self::webhook(
				$subject,
				__( 'Nothing is wrong. This is a test to see whether alerts arrive.', 'takumi-watchdog' ),
				array(
					'status'   => 'test',
					'problems' => array(),
					'resolved' => array(),
					'events'   => array(),
				)
			),
		);
	}

	/**
	 * Try the emails again that could not be sent earlier.
	 */
	public static function retry() {
		$box = TKWatchdog_Store::outbox();
		if ( ! $box ) {
			return;
		}
		$keep = array();
		foreach ( $box as $row ) {
			if ( ! isset( $row['subject'], $row['body'], $row['time'], $row['tries'] ) || $row['time'] < time() - self::GIVE_UP ) {
				continue;
			}
			$note = "\n\n" . sprintf(
				/* translators: %s: date and time */
				__( '(This message was written on %s. It could not be sent then, because the site was unable to send email.)', 'takumi-watchdog' ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $row['time'] )
			);
			if ( true === self::deliver( $row['subject'], $row['body'] . $note, isset( $row['also'] ) ? (array) $row['also'] : array() ) ) {
				continue;
			}
			++$row['tries'];
			if ( $row['tries'] < self::TRIES ) {
				$keep[] = $row;
			}
		}
		TKWatchdog_Store::save_outbox( $keep );
	}

	/**
	 * @param string   $subject Subject line.
	 * @param string   $body    Plain text.
	 * @param bool     $keep    Keep the message for another try when it cannot be sent.
	 * @param string[] $also    Addresses that get this message besides the usual ones.
	 * @return bool|string|null True when the mail system accepted it, an error message when not, null when there is nobody to send it to.
	 */
	private static function mail( $subject, $body, $keep, array $also ) {
		if ( ! TKWatchdog_Settings::recipients() && ! $also ) {
			return null;
		}
		$result = self::deliver( $subject, $body, $also );
		if ( true !== $result && $keep ) {
			$box   = TKWatchdog_Store::outbox();
			$box[] = array(
				'subject' => $subject,
				'body'    => $body,
				'also'    => $also,
				'time'    => time(),
				'tries'   => 1,
			);
			TKWatchdog_Store::save_outbox( $box );
		}
		return $result;
	}

	/**
	 * @param string   $subject Subject line.
	 * @param string   $body    Plain text.
	 * @param string[] $also    Addresses that get this message besides the usual ones.
	 * @return bool|string True, or what the mail system said.
	 */
	private static function deliver( $subject, $body, array $also = array() ) {
		$to = array_values( array_unique( array_merge( TKWatchdog_Settings::recipients(), array_filter( $also, 'is_email' ) ) ) );
		if ( ! $to || ! function_exists( 'wp_mail' ) ) {
			return __( 'There is nobody to send it to.', 'takumi-watchdog' );
		}
		try {
			$sent = wp_mail( $to, $subject, $body );
		} catch ( Throwable $e ) {
			return $e->getMessage();
		}
		if ( $sent ) {
			return true;
		}
		$error = TKWatchdog_Mail::last_error();
		return '' !== $error ? $error : __( 'The mail system refused the message.', 'takumi-watchdog' );
	}

	/**
	 * @param string $subject One line.
	 * @param string $text    A few lines.
	 * @param array  $payload Machine-readable details, for receivers that want them.
	 * @return bool|string|null True, an error message, or null when no webhook is set.
	 */
	private static function webhook( $subject, $text, array $payload ) {
		$url = (string) TKWatchdog_Settings::get( 'webhook_url' );
		if ( '' === $url ) {
			return null;
		}

		$message = $subject . "\n\n" . $text . "\n\n" . self::screen_url();
		$host    = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		if ( TKWatchdog_Settings::FORMAT_TEXT === TKWatchdog_Settings::get( 'webhook_format' ) ) {
			// For services that take the body as the message, such as ntfy.
			$args = array(
				'headers' => array( 'Content-Type' => 'text/plain; charset=utf-8' ),
				'body'    => $message,
			);
		} else {
			if ( false !== strpos( $host, 'discord' ) ) {
				$json = array( 'content' => mb_substr( $message, 0, 1900 ) );
			} elseif ( 'hooks.slack.com' === $host || 'chat.googleapis.com' === $host ) {
				// These refuse fields they do not know.
				$json = array( 'text' => $message );
			} else {
				$json = array_merge(
					array(
						'text'  => $message,
						'title' => $subject,
						'site'  => home_url( '/' ),
						'url'   => self::screen_url(),
					),
					$payload
				);
			}
			$args = array(
				'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'    => wp_json_encode( $json ),
			);
		}

		$args['timeout']     = 8;
		$args['redirection'] = 2;
		$response            = wp_safe_remote_post( $url, $args );

		if ( is_wp_error( $response ) ) {
			$error = $response->get_error_message();
		} else {
			$code  = (int) wp_remote_retrieve_response_code( $response );
			/* translators: %d: HTTP status code */
			$error = $code >= 200 && $code < 300 ? '' : sprintf( __( 'The webhook answered with HTTP %d.', 'takumi-watchdog' ), $code );
		}

		TKWatchdog_Store::set_state( array( 'hook_error' => '' === $error ? '' : wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) . ' - ' . $error ) );
		return '' === $error ? true : $error;
	}

	// ------------------------------------------------------------------
	// Writing.
	// ------------------------------------------------------------------

	private static function site_name() {
		$name = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		return '' !== trim( $name ) ? $name : (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	public static function screen_url() {
		return admin_url( 'options-general.php?page=takumi-watchdog' );
	}

	/**
	 * @param array   $changes See send().
	 * @param array[] $events  See send().
	 * @return string
	 */
	private static function subject( array $changes, array $events ) {
		$new      = $changes['new'];
		$changed  = $changes['changed'];
		$resolved = $changes['resolved'];
		$remind   = $changes['reminders'];

		if ( $new || $changed ) {
			$bad = array_merge( $new, $changed );
			if ( 1 === count( $bad ) ) {
				$text = $new
					? sprintf(
						/* translators: %s: what is wrong, in one sentence */
						__( 'Problem: %s', 'takumi-watchdog' ),
						$bad[0]['summary']
					)
					: sprintf(
						/* translators: %s: what is wrong, in one sentence */
						__( 'Getting worse: %s', 'takumi-watchdog' ),
						$bad[0]['summary']
					);
			} else {
				/* translators: %d: number of problems */
				$text = sprintf( __( '%d problems need attention', 'takumi-watchdog' ), count( $bad ) );
			}
		} elseif ( $events ) {
			$text = 1 === count( $events )
				? sprintf(
					/* translators: %s: what changed, in one sentence */
					__( 'Notice: %s', 'takumi-watchdog' ),
					$events[0]['text']
				)
				: sprintf(
					/* translators: %d: number of changes */
					__( '%d changes on the site', 'takumi-watchdog' ),
					count( $events )
				);
		} elseif ( $resolved ) {
			$text = 1 === count( $resolved )
				/* translators: %s: what was wrong, in one sentence */
				? sprintf( __( 'Resolved: %s', 'takumi-watchdog' ), $resolved[0]['summary'] )
				: sprintf(
					/* translators: %d: number of problems */
					__( '%d problems resolved', 'takumi-watchdog' ),
					count( $resolved )
				);
		} else {
			$text = 1 === count( $remind )
				/* translators: %s: what is wrong, in one sentence */
				? sprintf( __( 'Still open: %s', 'takumi-watchdog' ), $remind[0]['summary'] )
				: sprintf(
					/* translators: %d: number of problems */
					__( '%d problems are still open', 'takumi-watchdog' ),
					count( $remind )
				);
		}

		// Subject lines are cut by mail programs; keep the end from being lost in the middle of a word.
		$text = mb_strlen( $text ) > 140 ? mb_substr( $text, 0, 137 ) . '...' : $text;

		return '[' . self::site_name() . '] ' . $text;
	}

	/**
	 * @param array   $changes See send().
	 * @param array[] $events  See send().
	 * @param array[] $still   See send().
	 * @return string
	 */
	private static function body( array $changes, array $events, array $still ) {
		$parts = array();

		if ( $changes['new'] ) {
			$parts[] = self::heading( _n( 'New problem', 'New problems', count( $changes['new'] ), 'takumi-watchdog' ) ) . self::blocks( $changes['new'] );
		}
		if ( $changes['changed'] ) {
			$parts[] = self::heading( __( 'Got worse', 'takumi-watchdog' ) ) . self::blocks( $changes['changed'] );
		}
		if ( $events ) {
			$lines = array();
			foreach ( $events as $event ) {
				$lines[] = '- ' . self::when( $event['time'] ) . ': ' . $event['text'];
			}
			$parts[] = self::heading( __( 'Changes on the site', 'takumi-watchdog' ) ) . implode( "\n", $lines )
				. "\n\n" . __( 'If you or somebody you work with did this, there is nothing to do.', 'takumi-watchdog' );
		}
		if ( $changes['resolved'] ) {
			$blocks = array();
			foreach ( $changes['resolved'] as $row ) {
				$blocks[] = $row['summary'] . "\n"
					. sprintf(
						/* translators: 1: date and time, 2: date and time */
						__( 'From %1$s to %2$s.', 'takumi-watchdog' ),
						self::when( $row['since'] ), self::when( time() )
					)
					. ( '' !== $row['detail'] ? ' ' . sprintf(
						/* translators: %s: what the check found now, e.g. "3 pages load." */
						__( 'Now: %s', 'takumi-watchdog' ),
						$row['detail']
					) : '' );
			}
			$parts[] = self::heading( __( 'Resolved', 'takumi-watchdog' ) ) . implode( "\n\n", $blocks );
		}
		if ( $changes['reminders'] ) {
			$parts[] = self::heading( __( 'Still open', 'takumi-watchdog' ) ) . self::blocks( $changes['reminders'] );
		}
		if ( $still ) {
			$lines = array();
			foreach ( $still as $row ) {
				/* translators: 1: severity in capitals, 2: what is wrong, 3: date and time */
				$lines[] = '- ' . sprintf( __( '[%1$s] %2$s (since %3$s)', 'takumi-watchdog' ), self::severity( $row['status'] ), $row['summary'], self::when( $row['since'] ) );
			}
			$title   = $changes['reminders'] || $changes['new'] || $changes['changed']
				? __( 'Also open', 'takumi-watchdog' )
				: __( 'Open problems', 'takumi-watchdog' );
			$parts[] = self::heading( $title ) . implode( "\n", $lines );
		}

		/* translators: %s: site address */
		$intro = sprintf( __( 'Takumi Watchdog, watching %s', 'takumi-watchdog' ), home_url( '/' ) );

		return $intro . "\n\n" . implode( "\n\n\n", $parts ) . self::footer();
	}

	private static function heading( $text ) {
		$text = mb_strtoupper( $text );
		return $text . "\n" . str_repeat( '-', max( 3, mb_strlen( $text ) ) ) . "\n";
	}

	/**
	 * @param array[] $rows Problems.
	 * @return string
	 */
	private static function blocks( array $rows ) {
		$blocks = array();
		foreach ( $rows as $row ) {
			$lines = array(
				'[' . self::severity( $row['status'] ) . '] ' . $row['summary'],
				/* translators: %s: date and time */
				sprintf( __( 'Since: %s', 'takumi-watchdog' ), self::when( $row['since'] ) ),
			);
			if ( '' !== $row['detail'] ) {
				$lines[] = '';
				$lines[] = $row['detail'];
			}
			if ( '' !== $row['action'] ) {
				$lines[] = '';
				/* translators: %s: advice */
				$lines[] = sprintf( __( 'What to do: %s', 'takumi-watchdog' ), $row['action'] );
			}
			$blocks[] = implode( "\n", $lines );
		}
		return implode( "\n\n", $blocks );
	}

	private static function severity( $status ) {
		return TKWatchdog_Check::CRITICAL === $status ? __( 'CRITICAL', 'takumi-watchdog' ) : __( 'WARNING', 'takumi-watchdog' );
	}

	private static function when( $timestamp ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp );
	}

	private static function footer() {
		return "\n\n\n-- \n"
			. sprintf(
				/* translators: %s: address of the settings screen */
				__( 'All checks, and the settings for these messages: %s', 'takumi-watchdog' ),
				self::screen_url()
			) . "\n"
			. __( 'You are getting this because your address is listed for alerts in Takumi Watchdog on this site.', 'takumi-watchdog' ) . "\n";
	}

	/**
	 * The few lines that go to a chat.
	 *
	 * @param array   $changes See send().
	 * @param array[] $events  See send().
	 * @return string
	 */
	private static function short( array $changes, array $events ) {
		$lines = array();
		foreach ( array_merge( $changes['new'], $changes['changed'] ) as $row ) {
			$lines[] = '[' . self::severity( $row['status'] ) . '] ' . $row['summary'];
			if ( '' !== $row['action'] ) {
				/* translators: %s: advice */
				$lines[] = sprintf( __( 'What to do: %s', 'takumi-watchdog' ), $row['action'] );
			}
		}
		foreach ( $events as $event ) {
			$lines[] = $event['text'];
		}
		foreach ( $changes['resolved'] as $row ) {
			/* translators: %s: what was wrong, in one sentence */
			$lines[] = sprintf( __( 'Resolved: %s', 'takumi-watchdog' ), $row['summary'] );
		}
		foreach ( $changes['reminders'] as $row ) {
			/* translators: %s: what is wrong, in one sentence */
			$lines[] = sprintf( __( 'Still open: %s', 'takumi-watchdog' ), $row['summary'] );
		}
		return implode( "\n", $lines );
	}

	/**
	 * @param array   $changes See send().
	 * @param array[] $events  See send().
	 * @param array[] $still   See send().
	 * @return array
	 */
	private static function payload( array $changes, array $events, array $still ) {
		$problems = array();
		$worst    = 'ok';
		foreach ( array_merge( $changes['new'], $changes['changed'], $changes['reminders'], array_values( $still ) ) as $row ) {
			$problems[] = array(
				'check'   => $row['id'],
				'status'  => $row['status'],
				'summary' => $row['summary'],
				'since'   => gmdate( 'c', (int) $row['since'] ),
			);
			if ( TKWatchdog_Check::CRITICAL === $row['status'] ) {
				$worst = TKWatchdog_Check::CRITICAL;
			} elseif ( 'ok' === $worst ) {
				$worst = TKWatchdog_Check::WARNING;
			}
		}

		$resolved = array();
		foreach ( $changes['resolved'] as $row ) {
			$resolved[] = array(
				'check'   => $row['id'],
				'summary' => $row['summary'],
				'since'   => gmdate( 'c', (int) $row['since'] ),
			);
		}

		return array(
			'status'   => $worst,
			'problems' => $problems,
			'resolved' => $resolved,
			'events'   => array_values( wp_list_pluck( $events, 'text' ) ),
		);
	}
}
