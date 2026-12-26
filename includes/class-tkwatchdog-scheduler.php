<?php
/**
 * Starts a run every five minutes - and keeps doing so when WP-Cron fails.
 *
 * A monitor that depends on the very thing it is supposed to watch is not
 * much of a monitor. So:
 *
 * 1. Normally WP-Cron starts the run.
 * 2. Every request glances at when the last run was (one value that
 *    WordPress has in memory anyway). When a run is overdue and requests
 *    keep arriving, WP-Cron is evidently not doing its job, and the plugin
 *    sends itself a request that starts the run.
 * 3. When that request does not arrive either - the site cannot connect to
 *    itself - a short run takes place at the very end of a visitor's
 *    request, after the page has been sent. It leaves out the checks that
 *    take long. From then on this is how runs happen, every quarter of an
 *    hour, until one arrives by way of 1 or 2 again.
 *
 * A site nobody visits runs nothing, by any of the three. There, something
 * outside has to knock: see TKWatchdog_Heartbeat.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Scheduler {

	const HOOK     = 'tkwatchdog_tick';
	const SCHEDULE = 'tkwatchdog_five_minutes';
	const INTERVAL = 5 * MINUTE_IN_SECONDS;

	/** A run is overdue when the last one is older than this. */
	const OVERDUE = 15 * MINUTE_IN_SECONDS;

	/** How long WP-Cron gets to catch up by itself once that is noticed. */
	const GRACE = 5 * MINUTE_IN_SECONDS;

	/** At most one attempt to start a run by other means in this time. */
	const RETRY = 5 * MINUTE_IN_SECONDS;

	/** After this many self-requests without a run, fall back to step 3. */
	const KICKS = 2;

	const KICK_ACTION = 'tkwatchdog_kick';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- Five minutes is the point: a problem should not go unnoticed for an hour.
		add_action( self::HOOK, array( __CLASS__, 'tick' ) );
		add_action( 'init', array( __CLASS__, 'watch' ), 99 );
		add_action( 'wp_ajax_nopriv_' . self::KICK_ACTION, array( __CLASS__, 'handle_kick' ) );
		add_action( 'wp_ajax_' . self::KICK_ACTION, array( __CLASS__, 'handle_kick' ) );
	}

	/**
	 * @param array $schedules Cron schedules.
	 * @return array
	 */
	public static function add_schedule( $schedules ) {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => self::INTERVAL,
			'display'  => __( 'Every five minutes (Takumi Watchdog)', 'takumi-watchdog' ),
		);
		return $schedules;
	}

	public static function schedule() {
		// On activation init() has not run yet.
		if ( ! has_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) ) ) {
			add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- See init().
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		}

		// Count from now: a site is not overdue the moment the plugin is
		// switched on.
		$state = TKWatchdog_Store::state();
		if ( ! $state['tick'] ) {
			TKWatchdog_Store::set_state(
				array(
					'tick'      => time(),
					'cron_tick' => time(),
					'source'    => '',
				)
			);
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		TKWatchdog_Store::set_state(
			array(
				'tick'       => 0,
				'cron_tick'  => 0,
				'suspect'    => 0,
				'kick'       => 0,
				'kick_fails' => 0,
				'kick_hash'  => '',
			)
		);
	}

	/**
	 * The run WP-Cron starts.
	 */
	public static function tick() {
		TKWatchdog_Runner::run( null, wp_doing_cron() ? 'cron' : 'manual' );
	}

	// ------------------------------------------------------------------
	// When WP-Cron does not start it.
	// ------------------------------------------------------------------

	/**
	 * On every request: is a run overdue?
	 */
	public static function watch() {
		if ( wp_doing_cron() || wp_installing() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only tells the plugin's own self-request apart; the handler checks its key.
		if ( wp_doing_ajax() && isset( $_POST['action'] ) && self::KICK_ACTION === $_POST['action'] ) {
			return;
		}

		$state = TKWatchdog_Store::state();
		$now   = time();
		if ( $state['tick'] > $now - self::OVERDUE ) {
			return;
		}

		// The event may have been lost: some cleanup tools and migrations
		// wipe the list of scheduled events.
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( $now, self::SCHEDULE, self::HOOK );
		}

		if ( $state['kick_fails'] >= self::KICKS ) {
			// It is already known that the site cannot reach itself, so
			// neither WP-Cron nor a request of our own will start the run.
			// No point in waiting for either.
			if ( $state['kick'] <= $now - self::RETRY ) {
				TKWatchdog_Store::set_state( array( 'kick' => $now ) );
				add_action( 'shutdown', array( __CLASS__, 'run_inline' ), 1000 );
			}
			return;
		}

		if ( ! $state['suspect'] ) {
			// Seen for the first time. This request also wakes WP-Cron, so
			// on a quiet site the run is probably starting right now.
			TKWatchdog_Store::set_state( array( 'suspect' => $now ) );
			return;
		}
		if ( $state['suspect'] > $now - self::GRACE || $state['kick'] > $now - self::RETRY ) {
			return;
		}
		self::kick( $state, $now );
	}

	/**
	 * Ask this site, in a request of its own, to start a run.
	 *
	 * The request carries a key that is made up for this one occasion; the
	 * site keeps only a hash of it. Nobody else can start a run this way.
	 *
	 * @param array $state Current state.
	 * @param int   $now   Unix time.
	 */
	private static function kick( array $state, $now ) {
		$key = wp_generate_password( 32, false, false );
		TKWatchdog_Store::set_state(
			array(
				'kick'       => $now,
				'kick_fails' => (int) $state['kick_fails'] + 1,
				'kick_hash'  => wp_hash( $key ),
			)
		);

		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
				'body'      => array(
					'action' => self::KICK_ACTION,
					'key'    => $key,
				),
			)
		);
	}

	public static function handle_kick() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The request comes from the site itself and has no user; the one-time key below is what is verified.
		$key   = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		$state = TKWatchdog_Store::state();

		if ( '' === $key || '' === $state['kick_hash'] || ! hash_equals( $state['kick_hash'], wp_hash( $key ) ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		TKWatchdog_Store::set_state( array( 'kick_hash' => '' ) );

		ignore_user_abort( true );
		TKWatchdog_Runner::run( null, 'catch-up' );
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * Last resort: a short run after the visitor has been served.
	 */
	public static function run_inline() {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		ignore_user_abort( true );
		TKWatchdog_Runner::run( null, 'inline' );
	}
}
