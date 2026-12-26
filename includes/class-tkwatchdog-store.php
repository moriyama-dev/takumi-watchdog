<?php
/**
 * What the plugin remembers between two runs.
 *
 * A handful of options. Only the small one that every request reads is
 * autoloaded.
 *
 * - tkwatchdog_state   when the checks last ran and how many problems are
 *                      open (autoloaded: the admin bar and the "has the
 *                      clock stopped?" test read it on every request)
 * - tkwatchdog_checks  the last result of each check and its open problem
 * - tkwatchdog_log     what happened, newest last
 * - tkwatchdog_events  one-off changes waiting to be sent
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Store {

	const STATE  = 'tkwatchdog_state';
	const CHECKS = 'tkwatchdog_checks';
	const LOG    = 'tkwatchdog_log';
	const EVENTS = 'tkwatchdog_events';
	const OUTBOX = 'tkwatchdog_outbox';

	const LOG_MAX    = 100;
	const EVENTS_MAX = 50;

	// ------------------------------------------------------------------
	// State.
	// ------------------------------------------------------------------

	public static function state_defaults() {
		return array(
			// When the checks last ran, whoever started them.
			'tick'        => 0,
			// When they were last started by WP-Cron itself.
			'cron_tick'   => 0,
			// What started the last run: cron, catch-up, inline, manual, cli.
			'source'      => '',
			// Since when a run has been overdue while requests kept arriving.
			'suspect'     => 0,
			'kick'        => 0,
			'kick_fails'  => 0,
			'kick_hash'   => '',
			// Open problems that are not muted.
			'critical'    => 0,
			'warning'     => 0,
			// The last heartbeat: time and HTTP status, or an error message.
			'beat_time'   => 0,
			'beat_result' => '',
			'hook_error'  => '',
			'fatal_alert' => 0,
			'in_flight'   => '',
		);
	}

	public static function state() {
		$saved = get_option( self::STATE, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::state_defaults() );
	}

	/**
	 * @param array $changes Keys to set.
	 */
	public static function set_state( array $changes ) {
		$state = array_merge( self::state(), $changes );
		update_option( self::STATE, $state, true );
		return $state;
	}

	// ------------------------------------------------------------------
	// Checks.
	// ------------------------------------------------------------------

	public static function entry_defaults() {
		return array(
			'status'    => '',
			'summary'   => '',
			'detail'    => '',
			'action'    => '',
			'items'     => array(),
			'data'      => array(),
			// Why the check could not be run last time, if it could not.
			'note'      => '',
			'checked'   => 0,
			// When the check is to run next.
			'due'       => 0,
			// Bad results in a row, and when the first of them came in.
			'streak'    => 0,
			'first_bad' => 0,
			// Good results in a row while a problem is open.
			'good'      => 0,
			'incident'  => null,
		);
	}

	/**
	 * @return array[] Keyed by check ID.
	 */
	public static function checks() {
		$saved = get_option( self::CHECKS, array() );
		$out   = array();
		foreach ( is_array( $saved ) ? $saved : array() as $id => $entry ) {
			if ( is_array( $entry ) ) {
				$out[ $id ] = array_merge( self::entry_defaults(), $entry );
			}
		}
		return $out;
	}

	public static function save_checks( array $checks ) {
		update_option( self::CHECKS, $checks, false );
	}

	// ------------------------------------------------------------------
	// Log.
	// ------------------------------------------------------------------

	/**
	 * @param string $type   opened, changed, resolved or event.
	 * @param string $check  Check ID, or an event code.
	 * @param string $status Severity at that moment.
	 * @param string $text   One line, already in the site's language.
	 */
	public static function log( $type, $check, $status, $text ) {
		$log   = self::recent_log( self::LOG_MAX );
		$log[] = array(
			'time'   => time(),
			'type'   => $type,
			'check'  => $check,
			'status' => $status,
			'text'   => $text,
		);
		update_option( self::LOG, array_slice( $log, -self::LOG_MAX ), false );
	}

	/**
	 * @param int $limit How many, counted from the newest.
	 * @return array[] Oldest first.
	 */
	public static function recent_log( $limit = 20 ) {
		$log = get_option( self::LOG, array() );
		return array_slice( is_array( $log ) ? $log : array(), -$limit );
	}

	// ------------------------------------------------------------------
	// Events: things that happened once, as opposed to a state that lasts.
	// ------------------------------------------------------------------

	/**
	 * @param string $code  What kind of change.
	 * @param string $text  One line, already in the site's language.
	 * @param bool   $alert Send it, or only keep it in the log.
	 * @param string $also  An email address that is to get this one message as well.
	 */
	public static function add_event( $code, $text, $alert, $also = '' ) {
		self::log( 'event', $code, $alert ? 'warning' : 'ok', $text );
		if ( ! $alert ) {
			return;
		}
		$events   = get_option( self::EVENTS, array() );
		$events   = is_array( $events ) ? $events : array();
		$events[] = array(
			'time' => time(),
			'code' => $code,
			'text' => $text,
			'also' => $also,
		);
		update_option( self::EVENTS, array_slice( $events, -self::EVENTS_MAX ), false );
	}

	/**
	 * The events that have not been sent yet. Taking them empties the list.
	 *
	 * @return array[]
	 */
	public static function take_events() {
		$events = get_option( self::EVENTS, array() );
		if ( ! is_array( $events ) || ! $events ) {
			return array();
		}
		update_option( self::EVENTS, array(), false );
		return $events;
	}

	// ------------------------------------------------------------------
	// Outbox: alerts that could not be emailed, kept to be tried again.
	// ------------------------------------------------------------------

	public static function outbox() {
		$box = get_option( self::OUTBOX, array() );
		return is_array( $box ) ? $box : array();
	}

	public static function save_outbox( array $box ) {
		update_option( self::OUTBOX, array_slice( $box, -5 ), false );
	}

	/**
	 * Forget the copies of the plugin's records that this request has in
	 * memory, so that the next read comes from the database.
	 *
	 * A run may start long after the request did - WP-Cron works through
	 * its list one task at a time - and another request may have finished
	 * a run in between.
	 */
	public static function refresh() {
		$names = array( self::CHECKS, self::LOG, self::EVENTS, self::OUTBOX );
		foreach ( $names as $name ) {
			wp_cache_delete( $name, 'options' );
		}
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && array_intersect_key( $missing, array_flip( $names ) ) ) {
			wp_cache_set( 'notoptions', array_diff_key( $missing, array_flip( $names ) ), 'options' );
		}
	}

	/**
	 * Every option this plugin creates. uninstall.php removes them all.
	 *
	 * @return string[]
	 */
	public static function option_names() {
		return array(
			TKWatchdog_Settings::OPTION,
			self::STATE,
			self::CHECKS,
			self::LOG,
			self::EVENTS,
			self::OUTBOX,
			TKWatchdog_Fatals::OPTION,
			TKWatchdog_Mail::OPTION,
			TKWatchdog_Events::SNAPSHOT,
			TKWatchdog_Directory::OPTION,
			'tkwatchdog_updates',
			'tkwatchdog_site_health',
			'tkwatchdog_scan',
			'tkwatchdog.lock',
		);
	}
}
