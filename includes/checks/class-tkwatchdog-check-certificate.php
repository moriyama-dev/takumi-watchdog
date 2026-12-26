<?php
/**
 * Is the HTTPS certificate about to expire?
 *
 * Certificates are renewed automatically almost everywhere, a month before
 * they run out. So one that has two weeks left is one whose renewal has
 * been failing for a while - and when it runs out, browsers put a full
 * page warning in front of the site.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Certificate extends TKWatchdog_Check {

	const WARN_DAYS     = 14;
	const CRITICAL_DAYS = 3;

	public function id() {
		return 'certificate';
	}

	public function label() {
		return __( 'HTTPS certificate', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'The certificate behind the padlock in the browser is not about to expire.', 'takumi-watchdog' );
	}

	public function interval() {
		return 12 * HOUR_IN_SECONDS;
	}

	public function heavy() {
		return true;
	}

	public function run() {
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$port  = (int) wp_parse_url( home_url(), PHP_URL_PORT );
		$https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );

		/**
		 * Filters when the site's certificate expires.
		 *
		 * Return a Unix timestamp to skip reading the certificate - for a
		 * site whose certificate cannot be read from the server itself.
		 *
		 * @param int|null $expires Null to read the certificate.
		 * @param string   $host    Host name of the site.
		 */
		$expires = apply_filters( 'tkwatchdog_certificate_expires', null, $host );

		if ( null === $expires ) {
			if ( ! $https ) {
				return $this->ok( __( 'The site address does not use HTTPS, so there is no certificate to watch.', 'takumi-watchdog' ) );
			}
			$expires = $this->read( $host, $port ? $port : 443 );
			if ( is_string( $expires ) ) {
				return $this->unknown( $expires );
			}
		}

		$expires = (int) $expires;
		$left    = $expires - time();
		$days    = (int) floor( $left / DAY_IN_SECONDS );
		$date    = wp_date( get_option( 'date_format' ), $expires );
		$data    = array( 'expires' => $expires );
		$action  = __( 'Ask your host, or whoever set up HTTPS for the site, to renew the certificate. If it is renewed automatically (Let\'s Encrypt), the renewal is failing: the host\'s control panel usually says why.', 'takumi-watchdog' );

		if ( $left <= 0 ) {
			return $this->problem(
				self::CRITICAL,
				/* translators: %s: date */
				sprintf( __( 'The HTTPS certificate expired on %s', 'takumi-watchdog' ), $date ),
				__( 'Browsers show visitors a full-page security warning instead of the site.', 'takumi-watchdog' ),
				$action,
				array( 'expired' ),
				$data
			);
		}
		if ( $days <= self::WARN_DAYS ) {
			return $this->problem(
				$days <= self::CRITICAL_DAYS ? self::CRITICAL : self::WARNING,
				sprintf(
					/* translators: 1: number of days, 2: date */
					_n( 'The HTTPS certificate expires in %1$d day (%2$s)', 'The HTTPS certificate expires in %1$d days (%2$s)', max( 1, $days ), 'takumi-watchdog' ),
					max( 1, $days ),
					$date
				),
				__( 'After that day, browsers show visitors a full-page security warning instead of the site.', 'takumi-watchdog' ),
				$action,
				array( 'expiring' ),
				$data
			);
		}

		return $this->ok(
			/* translators: 1: date, 2: number of days */
			sprintf( __( 'Valid until %1$s (%2$d days).', 'takumi-watchdog' ), $date, $days ),
			$data
		);
	}

	/**
	 * Connect the way a browser would and read the date off the certificate.
	 * The certificate is not verified here: one that is already invalid is
	 * exactly the one whose date is wanted.
	 *
	 * @param string $host Host name.
	 * @param int    $port Port.
	 * @return int|string Unix time, or the reason it could not be read.
	 */
	private function read( $host, $port ) {
		if ( ! function_exists( 'stream_socket_client' ) || ! function_exists( 'openssl_x509_parse' ) ) {
			return __( 'This server\'s PHP cannot read certificates (the OpenSSL extension is missing).', 'takumi-watchdog' );
		}

		$context = stream_context_create(
			array(
				'ssl' => array(
					'capture_peer_cert' => true,
					'verify_peer'       => false,
					'verify_peer_name'  => false,
					'SNI_enabled'       => true,
					'peer_name'         => $host,
				),
			)
		);

		$errno  = 0;
		$errstr = '';
		$client = @stream_socket_client( 'ssl://' . $host . ':' . $port, $errno, $errstr, 6, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A refused connection is an answer, not an error to log.
		if ( ! $client ) {
			if ( '' === $errstr ) {
				// PHP gives no text when the other end answers but not with TLS.
				$errstr = $errno ? (string) $errno : __( 'the secure handshake failed', 'takumi-watchdog' );
			}
			/* translators: %s: error message */
			return sprintf( __( 'The server could not open an HTTPS connection to its own address (%s).', 'takumi-watchdog' ), $errstr );
		}

		$params = stream_context_get_params( $client );
		unset( $client );

		$cert = isset( $params['options']['ssl']['peer_certificate'] ) ? $params['options']['ssl']['peer_certificate'] : null;
		$info = $cert ? openssl_x509_parse( $cert ) : false;
		if ( ! is_array( $info ) || empty( $info['validTo_time_t'] ) ) {
			return __( 'The certificate could not be read.', 'takumi-watchdog' );
		}
		return (int) $info['validTo_time_t'];
	}
}
