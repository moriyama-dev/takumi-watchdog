<?php
/**
 * Settings chosen by the administrator.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Settings {

	const OPTION = 'tkwatchdog_settings';

	const FORMAT_JSON = 'json';
	const FORMAT_TEXT = 'text';

	const MAX_RECIPIENTS = 5;
	const MAX_PAGES      = 5;

	public static function defaults() {
		return array(
			// Who is told. Empty means the site's administration email address.
			'recipients'      => array(),
			'webhook_url'     => '',
			'webhook_format'  => self::FORMAT_JSON,
			'notify_resolved' => true,
			'reminder_days'   => 7,

			// Outside monitoring.
			'heartbeat_url'   => '',
			'heartbeat_pause' => false,
			'status_key'      => '',

			// Checks.
			'pages'           => array(),
			'slow_seconds'    => 5,
			'update_days'     => 14,
			'muted'           => array( 'abandoned_plugins' ),
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * @return string[] Email addresses that alerts go to.
	 */
	public static function recipients() {
		$list = array_filter( (array) self::get( 'recipients' ), 'is_email' );
		if ( ! $list ) {
			$admin = get_option( 'admin_email' );
			$list  = is_email( $admin ) ? array( $admin ) : array();
		}
		return array_values( $list );
	}

	/**
	 * @param string $id Check ID.
	 * @return bool Whether problems found by this check are shown but not sent.
	 */
	public static function muted( $id ) {
		return in_array( $id, (array) self::get( 'muted' ), true );
	}

	/**
	 * Pages to watch besides the home page.
	 *
	 * @return array[] Each with 'path' and 'text' (which may be empty).
	 */
	public static function pages() {
		$out = array();
		foreach ( (array) self::get( 'pages' ) as $page ) {
			if ( is_array( $page ) && isset( $page['path'] ) && is_string( $page['path'] ) && '' !== $page['path'] ) {
				$out[] = array(
					'path' => $page['path'],
					'text' => isset( $page['text'] ) ? (string) $page['text'] : '',
				);
			}
		}
		return array_slice( $out, 0, self::MAX_PAGES );
	}

	public static function status_key() {
		return (string) self::get( 'status_key' );
	}

	/**
	 * The status address needs a key from the moment the plugin is active.
	 *
	 * @param bool $renew Replace the key that is there.
	 */
	public static function ensure_key( $renew = false ) {
		$all = self::all();
		if ( $renew || ! self::valid_key( $all['status_key'] ) ) {
			$all['status_key'] = wp_generate_password( 32, false, false );
			update_option( self::OPTION, $all );
		}
	}

	public static function valid_key( $key ) {
		return is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9]{24,64}$/', $key );
	}

	/**
	 * @param array $input   Raw input from the settings form, unslashed.
	 * @param array $current The settings as they are now.
	 * @return array{0:array,1:string[]} The clean settings, and the names of
	 *                                   the fields that were rejected.
	 */
	public static function sanitize( $input, array $current ) {
		$input    = is_array( $input ) ? $input : array();
		$clean    = wp_parse_args( $current, self::defaults() );
		$rejected = array();

		if ( isset( $input['recipients'] ) ) {
			$list = array();
			foreach ( preg_split( '/[\s,;]+/', sanitize_textarea_field( (string) $input['recipients'] ) ) as $address ) {
				if ( '' === $address ) {
					continue;
				}
				$address = sanitize_email( $address );
				if ( is_email( $address ) ) {
					$list[] = $address;
				} else {
					$rejected[] = 'recipients';
				}
			}
			$clean['recipients'] = array_slice( array_values( array_unique( $list ) ), 0, self::MAX_RECIPIENTS );
		}

		foreach ( array( 'webhook_url', 'heartbeat_url' ) as $key ) {
			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}
			$url = trim( (string) $input[ $key ] );
			if ( '' === $url ) {
				$clean[ $key ] = '';
				continue;
			}
			$url = esc_url_raw( $url, array( 'http', 'https' ) );
			if ( '' !== $url && wp_http_validate_url( $url ) ) {
				$clean[ $key ] = $url;
			} else {
				$rejected[] = $key;
			}
		}

		if ( isset( $input['webhook_format'] ) ) {
			$clean['webhook_format'] = self::FORMAT_TEXT === $input['webhook_format'] ? self::FORMAT_TEXT : self::FORMAT_JSON;
		}

		$clean['notify_resolved'] = ! empty( $input['notify_resolved'] );
		$clean['heartbeat_pause'] = ! empty( $input['heartbeat_pause'] );

		if ( isset( $input['reminder_days'] ) ) {
			$clean['reminder_days'] = min( 90, absint( $input['reminder_days'] ) );
		}
		if ( isset( $input['slow_seconds'] ) ) {
			$clean['slow_seconds'] = max( 1, min( 30, absint( $input['slow_seconds'] ) ) );
		}
		if ( isset( $input['update_days'] ) ) {
			$clean['update_days'] = min( 365, absint( $input['update_days'] ) );
		}

		if ( isset( $input['pages'] ) ) {
			list( $clean['pages'], $bad ) = self::parse_pages( (string) $input['pages'] );
			if ( $bad ) {
				$rejected[] = 'pages';
			}
		}

		// One checkbox per check, ticked for "send alerts". The form sends
		// the list of checks it showed, so that a check added later is not
		// muted just because it was not there to be ticked.
		if ( isset( $input['shown'] ) && is_array( $input['shown'] ) ) {
			$alert = isset( $input['alert'] ) && is_array( $input['alert'] ) ? array_map( 'sanitize_key', $input['alert'] ) : array();
			$muted = array_diff( (array) $clean['muted'], array_map( 'sanitize_key', $input['shown'] ) );
			foreach ( $input['shown'] as $id ) {
				$id = sanitize_key( $id );
				if ( '' !== $id && ! in_array( $id, $alert, true ) ) {
					$muted[] = $id;
				}
			}
			$clean['muted'] = array_values( array_unique( $muted ) );
		}

		if ( ! empty( $input['new_key'] ) || ! self::valid_key( $clean['status_key'] ) ) {
			$clean['status_key'] = wp_generate_password( 32, false, false );
		}

		return array( $clean, array_values( array_unique( $rejected ) ) );
	}

	/**
	 * One page per line: a path on this site, optionally followed by a
	 * vertical bar and a piece of text the page must contain.
	 *
	 *     /contact/
	 *     /shop/ | Add to cart
	 *
	 * @param string $text Contents of the textarea.
	 * @return array{0:array[],1:bool} The pages, and whether a line was dropped.
	 */
	public static function parse_pages( $text ) {
		$pages = array();
		$bad   = false;
		$home  = wp_parse_url( home_url( '/' ) );
		$base  = isset( $home['path'] ) ? untrailingslashit( $home['path'] ) : '';

		foreach ( preg_split( '/[\r\n]+/', $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$parts = explode( '|', $line, 2 );
			$path  = trim( $parts[0] );
			$must  = isset( $parts[1] ) ? sanitize_text_field( $parts[1] ) : '';

			// A full address of this site is accepted and cut down to its path.
			if ( preg_match( '#^https?://#i', $path ) ) {
				$url = wp_parse_url( $path );
				if ( ! $url || ! isset( $url['host'], $home['host'] ) || strtolower( $url['host'] ) !== strtolower( $home['host'] ) ) {
					$bad = true;
					continue;
				}
				$path = ( isset( $url['path'] ) ? $url['path'] : '/' ) . ( isset( $url['query'] ) ? '?' . $url['query'] : '' );
				if ( '' !== $base && 0 === strpos( $path, $base . '/' ) ) {
					$path = substr( $path, strlen( $base ) );
				}
			}

			if ( ! preg_match( '#^/[A-Za-z0-9_\-./%~?=&+,:@]*$#', $path ) || '/' === $path || false !== strpos( $path, '..' ) ) {
				$bad = true;
				continue;
			}
			$pages[ $path ] = array(
				'path' => $path,
				'text' => mb_substr( $must, 0, 200 ),
			);
		}

		if ( count( $pages ) > self::MAX_PAGES ) {
			$bad = true;
		}
		return array( array_slice( array_values( $pages ), 0, self::MAX_PAGES ), $bad );
	}

	/**
	 * @param array $input Raw input from the settings form, unslashed.
	 * @return string[] Names of the fields that were rejected.
	 */
	public static function save( array $input ) {
		list( $after, $rejected ) = self::sanitize( $input, self::all() );
		update_option( self::OPTION, $after );
		return $rejected;
	}
}
