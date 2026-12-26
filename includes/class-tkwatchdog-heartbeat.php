<?php
/**
 * Two ways for something outside to notice when the site is gone.
 *
 * A plugin runs inside the site. When the site is down - the server off,
 * the database gone, PHP not starting - the plugin is down with it and
 * cannot say so. Only something outside can.
 *
 * 1. Heartbeat. After every run the plugin requests an address you give
 *    it. A service that expects those requests (Healthchecks, Uptime Kuma,
 *    Better Stack, a script of your own) raises the alarm when they stop.
 *
 * 2. Status address. A URL on this site, protected by a key, that answers
 *    with the current state. An uptime monitor that fetches it sees more
 *    than "the home page answered": it gets HTTP 503 while a critical
 *    problem is open.
 *
 * Neither needs an account with anybody in particular, and nothing is sent
 * anywhere unless an address has been entered.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Heartbeat {

	const REST_NAMESPACE = 'takumi-watchdog/v1';
	const REST_ROUTE     = '/status';

	/** The state counts as stale when the last run is older than this. */
	const STALE = 30 * MINUTE_IN_SECONDS;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	// ------------------------------------------------------------------
	// Heartbeat: the site calls out.
	// ------------------------------------------------------------------

	/**
	 * @param bool $quick Whether the run is squeezed into a visitor's request.
	 */
	public static function beat( $quick = false ) {
		$url = (string) TKWatchdog_Settings::get( 'heartbeat_url' );
		if ( '' === $url ) {
			return;
		}

		$state = TKWatchdog_Store::state();
		if ( TKWatchdog_Settings::get( 'heartbeat_pause' ) && $state['critical'] > 0 ) {
			// Staying silent is the message: the service at the other end
			// raises its alarm when the beats stop.
			TKWatchdog_Store::set_state(
				array(
					'beat_time'   => time(),
					'beat_result' => 'paused',
				)
			);
			return;
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => $quick ? 3 : 6,
				'redirection' => 2,
			)
		);

		TKWatchdog_Store::set_state(
			array(
				'beat_time'   => time(),
				'beat_result' => is_wp_error( $response )
					? mb_substr( $response->get_error_message(), 0, 200 )
					: (string) (int) wp_remote_retrieve_response_code( $response ),
			)
		);
	}

	// ------------------------------------------------------------------
	// Status address: the outside calls in.
	// ------------------------------------------------------------------

	/**
	 * @return string The address to give to an uptime monitor.
	 */
	public static function status_url() {
		return add_query_arg( 'key', TKWatchdog_Settings::status_key(), rest_url( self::REST_NAMESPACE . self::REST_ROUTE ) );
	}

	public static function register_route() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => array( __CLASS__, 'allowed' ),
				'args'                => array(
					'key' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * The key is the permission: the request comes from a monitoring
	 * service, which has no WordPress account.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public static function allowed( $request ) {
		$given = (string) $request->get_param( 'key' );
		$key   = TKWatchdog_Settings::status_key();
		if ( TKWatchdog_Settings::valid_key( $key ) && hash_equals( $key, $given ) ) {
			return true;
		}
		return new WP_Error( 'tkwatchdog_forbidden', __( 'The key is missing or wrong.', 'takumi-watchdog' ), array( 'status' => 403 ) );
	}

	/**
	 * @return WP_REST_Response
	 */
	public static function status() {
		$state    = TKWatchdog_Store::state();
		$checks   = TKWatchdog_Checks::all();
		$problems = array();
		foreach ( TKWatchdog_Store::checks() as $id => $entry ) {
			if ( ! $entry['incident'] || ! isset( $checks[ $id ] ) || TKWatchdog_Settings::muted( $id ) ) {
				continue;
			}
			$problems[] = array(
				'check'   => $id,
				'status'  => $entry['incident']['status'],
				'summary' => $entry['incident']['summary'],
				'since'   => gmdate( 'c', (int) $entry['incident']['since'] ),
			);
		}

		$status = 'ok';
		foreach ( $problems as $problem ) {
			if ( TKWatchdog_Check::CRITICAL === $problem['status'] ) {
				$status = TKWatchdog_Check::CRITICAL;
				break;
			}
			$status = TKWatchdog_Check::WARNING;
		}

		$age      = $state['tick'] ? time() - (int) $state['tick'] : null;
		$response = new WP_REST_Response(
			array(
				'status'   => $status,
				'site'     => home_url( '/' ),
				'checked'  => $state['tick'] ? gmdate( 'c', (int) $state['tick'] ) : null,
				'age'      => $age,
				// True when the checks have not run for a while, so that
				// "ok" may no longer be true.
				'stale'    => null === $age || $age > self::STALE,
				'problems' => $problems,
			),
			TKWatchdog_Check::CRITICAL === $status ? 503 : 200
		);
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}
}
