<?php
/**
 * Plugin Name: Takumi Watchdog test helper
 * Description: Stands in for the outside world in the end-to-end tests. Development only; never part of the plugin.
 *
 * Everything is steered by one option, "tkwd_test", so that a test can set
 * a flag from WP-CLI and the next web request behaves accordingly.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

define( 'TKWD_MAIL_LOG', WP_CONTENT_DIR . '/tkwd-mail.log' );
define( 'TKWD_HTTP_LOG', WP_CONTENT_DIR . '/tkwd-http.log' );

/**
 * @param string $name    Flag.
 * @param mixed  $default Value when the flag is not set.
 * @return mixed
 */
function tkwd_flag( $name, $default = null ) {
	$flags = get_option( 'tkwd_test', array() );
	return is_array( $flags ) && array_key_exists( $name, $flags ) ? $flags[ $name ] : $default;
}

// ---------------------------------------------------------------------------
// Email: nothing leaves the machine. Sent mail goes to a file; on request,
// sending fails the way a broken SMTP setup does.
// ---------------------------------------------------------------------------

require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';

class TKWD_Test_Mailer extends WP_PHPMailer {

	public function send() {
		if ( tkwd_flag( 'mail_fail' ) ) {
			throw new PHPMailer\PHPMailer\Exception( 'SMTP Error: Could not authenticate (tkwd test).' );
		}
		$to = array();
		foreach ( $this->getToAddresses() as $address ) {
			$to[] = $address[0];
		}
		file_put_contents(
			TKWD_MAIL_LOG,
			wp_json_encode(
				array(
					'time'    => time(),
					'to'      => $to,
					'subject' => $this->Subject,
					'body'    => $this->Body,
				)
			) . "\n",
			FILE_APPEND | LOCK_EX
		);
		return true;
	}
}

$GLOBALS['phpmailer'] = new TKWD_Test_Mailer( true );

// The dev site lives on an IP address, which makes no valid sender address.
add_filter(
	'wp_mail_from',
	static function () {
		return 'wordpress@example.com';
	}
);

// ---------------------------------------------------------------------------
// Outgoing HTTP: the webhook, the heartbeat and WordPress.org's plugin
// directory are answered here. Requests to the site itself pass.
// ---------------------------------------------------------------------------

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$answer = static function ( $code, $body = '' ) {
			return array(
				'headers'  => array(),
				'body'     => $body,
				'response' => array(
					'code'    => $code,
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};

		if ( false !== strpos( $url, 'tkwd-' ) && false === strpos( $url, 'api.wordpress.org' ) ) {
			$kind = false !== strpos( $url, 'tkwd-beat' ) ? 'beat' : 'hook';
			file_put_contents(
				TKWD_HTTP_LOG,
				wp_json_encode(
					array(
						'time'   => time(),
						'kind'   => $kind,
						'url'    => $url,
						'method' => isset( $args['method'] ) ? $args['method'] : 'GET',
						'type'   => isset( $args['headers']['Content-Type'] ) ? $args['headers']['Content-Type'] : '',
						'body'   => isset( $args['body'] ) && is_string( $args['body'] ) ? $args['body'] : '',
					)
				) . "\n",
				FILE_APPEND | LOCK_EX
			);
			if ( tkwd_flag( $kind . '_error' ) ) {
				return new WP_Error( 'http_request_failed', 'tkwd: connection refused' );
			}
			return $answer( (int) tkwd_flag( $kind . '_code', 200 ) );
		}

		if ( false !== strpos( $url, 'api.wordpress.org/plugins/info/' ) ) {
			if ( tkwd_flag( 'dotorg_down' ) ) {
				return new WP_Error( 'http_request_failed', 'tkwd: WordPress.org is unreachable' );
			}
			$query = array();
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$slug = isset( $query['request']['slug'] ) ? $query['request']['slug'] : '';
			// Only the fixtures and the plugin itself are answered here.
			// Everything else is a real plugin and a real question.
			if ( 0 !== strpos( $slug, 'tkwd-' ) && 'takumi-watchdog' !== $slug ) {
				return $pre;
			}
			file_put_contents( TKWD_HTTP_LOG, wp_json_encode( array( 'time' => time(), 'kind' => 'dotorg', 'url' => $slug ) ) . "\n", FILE_APPEND | LOCK_EX );

			switch ( $slug ) {
				case 'tkwd-fixture-closed':
					$closed = tkwd_flag( 'closed_reason', 'Security Issue' );
					return $answer(
						200,
						wp_json_encode(
							array(
								'error'       => 'closed',
								'name'        => 'TKWD Fixture Closed',
								'slug'        => $slug,
								'closed'      => true,
								'closed_date' => '2026-01-30',
								'reason'      => 'security-issue',
								'reason_text' => $closed,
							)
						)
					);
				case 'tkwd-fixture-old':
					return $answer( 200, wp_json_encode( array( 'slug' => $slug, 'name' => 'TKWD Fixture Old', 'last_updated' => '2019-03-01 4:13am GMT' ) ) );
				case 'tkwd-fixture-crash':
					return $answer( 200, wp_json_encode( array( 'slug' => $slug, 'name' => 'TKWD Fixture Crash', 'last_updated' => gmdate( 'Y-m-d g:ia', time() - DAY_IN_SECONDS ) . ' GMT' ) ) );
				default:
					return $answer( 404, wp_json_encode( array( 'error' => 'Plugin not found.' ) ) );
			}
		}

		// The site cannot reach itself.
		if ( tkwd_flag( 'kick_block' ) && false !== strpos( $url, 'admin-ajax.php' ) && isset( $args['body']['action'] ) && 'tkwatchdog_kick' === $args['body']['action'] ) {
			return new WP_Error( 'http_request_failed', 'tkwd: loopback blocked' );
		}
		if ( tkwd_flag( 'loopback_block' ) && 0 === strpos( $url, home_url() ) ) {
			return new WP_Error( 'http_request_failed', 'tkwd: loopback blocked' );
		}

		return $pre;
	},
	10,
	3
);

// ---------------------------------------------------------------------------
// WP-Cron runs nothing unless a test asks for it, so that nothing happens
// between two steps of a test.
// ---------------------------------------------------------------------------

add_filter(
	'pre_get_ready_cron_jobs',
	static function ( $pre ) {
		return tkwd_flag( 'cron_on' ) ? $pre : array();
	}
);

// ---------------------------------------------------------------------------
// Pages that break on request.
// ---------------------------------------------------------------------------

add_action(
	'template_redirect',
	static function () {
		$mode = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['tkwd_page'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$mode = sanitize_key( wp_unslash( $_GET['tkwd_page'] ) );
			if ( 'flag' === $mode ) {
				$mode = (string) tkwd_flag( 'page', '' );
			}
		} elseif ( is_front_page() || is_home() ) {
			$mode = (string) tkwd_flag( 'home', '' );
		}

		switch ( $mode ) {
			case 'blank':
				exit;
			case 'error500':
				status_header( 500 );
				echo '<html><body><h1>Internal Server Error</h1><p>' . esc_html( str_repeat( 'The server encountered an internal error. ', 4 ) ) . '</p></body></html>';
				exit;
			case 'notfound':
				status_header( 404 );
				echo '<html><body><h1>Not Found</h1><p>' . esc_html( str_repeat( 'Nothing here. ', 10 ) ) . '</p></body></html>';
				exit;
			case 'phperror':
				echo '<html><body><p>' . esc_html( str_repeat( 'Some content before the error. ', 4 ) ) . '</p><br /><b>Fatal error</b>:  Uncaught Error: something broke in /var/www/html/wp-content/themes/x/functions.php:12</body></html>';
				exit;
			case 'slow':
				sleep( (int) tkwd_flag( 'slow_seconds', 2 ) );
				break;
		}
	},
	0
);

// ---------------------------------------------------------------------------
// Numbers the tests need to steer.
// ---------------------------------------------------------------------------

add_filter(
	'tkwatchdog_disk_free',
	static function ( $free ) {
		$fake = tkwd_flag( 'disk_free' );
		return null === $fake ? $free : (float) $fake;
	}
);

add_filter(
	'tkwatchdog_certificate_expires',
	static function ( $expires ) {
		$days = tkwd_flag( 'cert_days' );
		return null === $days ? $expires : time() + (int) round( (float) $days * DAY_IN_SECONDS );
	}
);

// The dev site logs errors on purpose, which Site Health calls critical.
// Out of the way, unless a test wants to see the real thing.
add_filter(
	'site_status_test_result',
	static function ( $result ) {
		if ( is_array( $result ) && isset( $result['test'] ) && 'is_in_debug_mode' === $result['test'] && ! tkwd_flag( 'health_real' ) ) {
			$result['status'] = 'good';
		}
		return $result;
	},
	5
);

add_filter(
	'site_status_tests',
	static function ( $tests ) {
		if ( tkwd_flag( 'health_fake' ) ) {
			$tests['direct']['tkwd_fake'] = array(
				'label' => 'TKWD fake test',
				'test'  => static function () {
					return array(
						'label'       => 'The flux capacitor is missing',
						'status'      => 'critical',
						'badge'       => array(
							'label' => 'Security',
							'color' => 'red',
						),
						'description' => '<p>Without a <strong>flux capacitor</strong> the site cannot travel through time.</p>',
						'actions'     => '',
						'test'        => 'tkwd_fake',
					);
				},
			);
		}
		// These talk to the network and take long; the tests do not need them.
		if ( ! tkwd_flag( 'health_real' ) ) {
			$tests['async'] = array();
			unset( $tests['direct']['background_updates'], $tests['direct']['page_cache'] );
		}
		return $tests;
	}
);

// Something other than WordPress applies the updates, the way update
// plugins and managed hosts arrange it: WordPress's own updater is told
// to leave plugins alone.
add_filter(
	'auto_update_plugin',
	static function ( $update ) {
		return tkwd_flag( 'updates_managed' ) ? false : $update;
	}
);

// ---------------------------------------------------------------------------
// Time: move everything the plugin remembers into the past.
// ---------------------------------------------------------------------------

/**
 * @param int $seconds How long ago everything that has happened so far is to have happened.
 */
function tkwd_age( $seconds ) {
	$seconds = (int) $seconds;
	$shift   = static function ( $value ) use ( $seconds ) {
		return $value ? (int) $value - $seconds : $value;
	};

	$state = get_option( 'tkwatchdog_state', array() );
	foreach ( array( 'tick', 'cron_tick', 'suspect', 'kick', 'beat_time', 'fatal_alert' ) as $key ) {
		if ( isset( $state[ $key ] ) ) {
			$state[ $key ] = $shift( $state[ $key ] );
		}
	}
	update_option( 'tkwatchdog_state', $state );

	$checks = get_option( 'tkwatchdog_checks', array() );
	foreach ( (array) $checks as $id => $entry ) {
		foreach ( array( 'checked', 'due', 'first_bad' ) as $key ) {
			if ( isset( $entry[ $key ] ) ) {
				$checks[ $id ][ $key ] = $shift( $entry[ $key ] );
			}
		}
		if ( ! empty( $entry['incident'] ) ) {
			foreach ( array( 'since', 'notified', 'reminded' ) as $key ) {
				if ( isset( $entry['incident'][ $key ] ) ) {
					$checks[ $id ]['incident'][ $key ] = $shift( $entry['incident'][ $key ] );
				}
			}
		}
	}
	update_option( 'tkwatchdog_checks', $checks );

	$fatals = get_option( 'tkwatchdog_fatals', array() );
	foreach ( (array) $fatals as $key => $row ) {
		$fatals[ $key ]['first'] = $shift( $row['first'] );
		$fatals[ $key ]['last']  = $shift( $row['last'] );
		$fatals[ $key ]['times'] = array_map( $shift, (array) $row['times'] );
	}
	update_option( 'tkwatchdog_fatals', $fatals );

	$mail = get_option( 'tkwatchdog_mail', array() );
	if ( is_array( $mail ) && $mail ) {
		$mail['ok'] = $shift( isset( $mail['ok'] ) ? $mail['ok'] : 0 );
		foreach ( isset( $mail['fails'] ) ? (array) $mail['fails'] : array() as $i => $fail ) {
			$mail['fails'][ $i ]['time'] = $shift( $fail['time'] );
		}
		update_option( 'tkwatchdog_mail', $mail );
	}

	$snapshot = get_option( 'tkwatchdog_snapshot', array() );
	if ( is_array( $snapshot ) && $snapshot ) {
		foreach ( isset( $snapshot['waiting'] ) ? (array) $snapshot['waiting'] : array() as $file => $row ) {
			$snapshot['waiting'][ $file ]['time'] = $shift( $row['time'] );
		}
		foreach ( isset( $snapshot['deliberate'] ) ? (array) $snapshot['deliberate'] : array() as $file => $at ) {
			$snapshot['deliberate'][ $file ] = $shift( $at );
		}
		update_option( 'tkwatchdog_snapshot', $snapshot );
	}

	$outbox = get_option( 'tkwatchdog_outbox', array() );
	foreach ( (array) $outbox as $i => $row ) {
		$outbox[ $i ]['time'] = $shift( $row['time'] );
	}
	update_option( 'tkwatchdog_outbox', $outbox );

	$updates = get_option( 'tkwatchdog_updates', array() );
	update_option( 'tkwatchdog_updates', array_map( $shift, (array) $updates ) );

	$health = get_option( 'tkwatchdog_site_health', array() );
	if ( is_array( $health ) && isset( $health['time'] ) ) {
		$health['time'] = $shift( $health['time'] );
		update_option( 'tkwatchdog_site_health', $health );
	}

	$directory = get_option( 'tkwatchdog_directory', array() );
	foreach ( (array) $directory as $slug => $row ) {
		$directory[ $slug ]['checked'] = $shift( $row['checked'] );
	}
	update_option( 'tkwatchdog_directory', $directory );
}
