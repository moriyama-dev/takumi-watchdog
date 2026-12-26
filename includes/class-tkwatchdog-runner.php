<?php
/**
 * Runs the checks that are due and decides what is worth a message.
 *
 * The rules, per check:
 *
 * - A problem is opened after the check has failed as many times in a row
 *   as it asks for (confirm()). One message.
 * - While it is open, another message goes out only when it gets worse
 *   (warning to critical), or when something new joins it (one more page
 *   failing) - the latter at most once an hour.
 * - A problem that stays open is brought up again every few days, as the
 *   settings say.
 * - It is closed after the check has passed as often as it asks for
 *   (recover()). One message.
 * - A check that could not be carried out changes nothing.
 * - A check whose alerts are switched off is still carried out and shown
 *   on the screen. Nothing is sent for it.
 *
 * Everything found in one run goes out as one message.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Runner {

	/** Seconds a run may take before the remaining checks are left for the next one. */
	const BUDGET = 20;

	/** The same, when the run is squeezed in at the end of a visitor's request. */
	const INLINE_BUDGET = 4;

	/** Name of the lock; WordPress stores it in the option "tkwatchdog.lock". */
	const LOCK = 'tkwatchdog';

	/** Seconds after which a lock left behind by a run that died is ignored. */
	const LOCK_TIMEOUT = 300;

	/** At most one "something new joined" message per problem in this time. */
	const RENOTIFY = HOUR_IN_SECONDS;

	/**
	 * A check counts as due this many seconds early. Runs do not start on
	 * the second; without this, a check that is to run every five minutes
	 * would miss every other five-minute run by a moment.
	 */
	const SLACK = 90;

	/**
	 * @var string What started the run in progress.
	 */
	private static $source = '';

	/**
	 * @var float
	 */
	private static $deadline = 0.0;

	/**
	 * @var bool Whether this request holds the lock.
	 */
	private static $holding = false;

	/**
	 * @return string cron, catch-up, inline, manual, cli or fatal; empty outside a run.
	 */
	public static function source() {
		return self::$source;
	}

	/**
	 * @return float microtime( true ) after which a check should not start anything slow.
	 */
	public static function deadline() {
		return self::$deadline > 0 ? self::$deadline : microtime( true ) + 10;
	}

	/**
	 * @param string[]|null $only   IDs of the checks to run whether due or not; null for the ones that are due.
	 * @param string        $source What started the run.
	 * @param bool          $force  Run every check, due or not.
	 * @return array|null What happened, or null when another run is in progress.
	 */
	public static function run( $only = null, $source = 'cron', $force = false ) {
		// A fatal error inside a run arrives here while the lock is still
		// held by this very request.
		$nested = self::$holding;
		if ( ! $nested ) {
			if ( ! self::lock() ) {
				return null;
			}
			self::$holding = true;
			TKWatchdog_Store::refresh();
		}

		$switched = function_exists( 'switch_to_locale' ) && switch_to_locale( get_locale() );
		$before   = array( self::$source, self::$deadline );

		try {
			$out = self::work( $only, $source, $force );
		} finally {
			list( self::$source, self::$deadline ) = $before;
			if ( $switched ) {
				restore_previous_locale();
			}
			if ( ! $nested || 'fatal' === $source ) {
				self::unlock();
				self::$holding = false;
			}
		}
		return $out;
	}

	private static function lock() {
		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		return (bool) WP_Upgrader::create_lock( self::LOCK, self::LOCK_TIMEOUT );
	}

	private static function unlock() {
		if ( class_exists( 'WP_Upgrader' ) ) {
			WP_Upgrader::release_lock( self::LOCK );
		}
	}

	/**
	 * @param string[]|null $only   See run().
	 * @param string        $source See run().
	 * @param bool          $force  See run().
	 * @return array
	 */
	private static function work( $only, $source, $force ) {
		$fatal  = 'fatal' === $source;
		$inline = 'inline' === $source;
		$full   = null === $only && ! $fatal;
		$now    = time();

		self::$source   = $source;
		self::$deadline = microtime( true ) + ( $inline ? self::INLINE_BUDGET : self::BUDGET );

		$state   = TKWatchdog_Store::state();
		$checks  = TKWatchdog_Checks::all();
		$entries = array_intersect_key( TKWatchdog_Store::checks(), $checks );
		$crashed = $fatal ? '' : (string) $state['in_flight'];
		$changes = array(
			'new'       => array(),
			'changed'   => array(),
			'resolved'  => array(),
			'reminders' => array(),
		);
		$ran     = array();
		$left    = array();
		$marked  = false;

		// Alerts that could not be emailed earlier go first, so that they
		// arrive in the order things happened.
		if ( $full && ! $inline ) {
			TKWatchdog_Notifier::retry();
		}

		foreach ( $checks as $check ) {
			$check->prepare();
		}

		foreach ( $checks as $id => $check ) {
			$entry = isset( $entries[ $id ] ) ? $entries[ $id ] : TKWatchdog_Store::entry_defaults();

			$wanted = null === $only ? ( $force || $entry['due'] <= $now + self::SLACK ) : in_array( $id, $only, true );
			if ( ! $wanted || ( $inline && $check->heavy() ) ) {
				continue;
			}
			if ( ! $fatal && microtime( true ) > self::$deadline ) {
				$left[] = $id;
				continue;
			}
			if ( $id === $crashed && ! $force ) {
				// The run before this one died while this check was at
				// work. Let the others have their turn first.
				$entry['note'] = __( 'The previous run stopped in the middle of this check, so it was skipped once.', 'takumi-watchdog' );
				$entry['due']  = $now + min( $check->interval(), HOUR_IN_SECONDS );
				$entries[ $id ] = $entry;
				continue;
			}

			if ( $check->heavy() ) {
				TKWatchdog_Store::set_state( array( 'in_flight' => $id ) );
				$marked = true;
			}

			try {
				$result = $check->run();
			} catch ( Throwable $e ) {
				$result = array(
					'status'  => TKWatchdog_Check::UNKNOWN,
					/* translators: %s: error message */
					'summary' => sprintf( __( 'The check itself failed: %s', 'takumi-watchdog' ), $e->getMessage() ),
				);
			}

			$entries[ $id ] = self::apply( $check, $entry, (array) $result, $now, $changes );
			$ran[]          = $id;
		}

		TKWatchdog_Store::save_checks( $entries );

		if ( $full ) {
			TKWatchdog_Events::scan();
		}
		$events = $fatal ? array() : TKWatchdog_Store::take_events();

		// Count the open problems, and list them for the message.
		$open   = array();
		$counts = array(
			TKWatchdog_Check::CRITICAL => 0,
			TKWatchdog_Check::WARNING  => 0,
		);
		foreach ( $entries as $id => $entry ) {
			if ( ! $entry['incident'] || TKWatchdog_Settings::muted( $id ) ) {
				continue;
			}
			$status = TKWatchdog_Check::CRITICAL === $entry['incident']['status'] ? TKWatchdog_Check::CRITICAL : TKWatchdog_Check::WARNING;
			++$counts[ $status ];
			$open[ $id ] = self::describe( $checks[ $id ], $entry );
		}

		$change = array(
			'critical' => $counts[ TKWatchdog_Check::CRITICAL ],
			'warning'  => $counts[ TKWatchdog_Check::WARNING ],
		);
		if ( $marked || '' !== $crashed ) {
			$change['in_flight'] = '';
		}
		if ( $full ) {
			$change['tick']      = $now;
			$change['source']    = $source;
			$change['suspect']   = 0;
			$change['kick_hash'] = '';
			if ( 'cron' === $source ) {
				$change['cron_tick'] = $now;
			}
			// Only a run that arrived through a request of the site to
			// itself shows that such requests work.
			if ( 'cron' === $source || 'catch-up' === $source ) {
				$change['kick_fails'] = 0;
			}
		}
		TKWatchdog_Store::set_state( $change );

		if ( ! TKWatchdog_Settings::get( 'notify_resolved' ) ) {
			$changes['resolved'] = array();
		}

		$sent = null;
		if ( $changes['new'] || $changes['changed'] || $changes['resolved'] || $changes['reminders'] || $events ) {
			// Whatever the reason for the message, it lists everything
			// that is still open - which makes it a reminder for all of
			// them, so none needs one of its own for a while.
			$told = array();
			foreach ( array( 'new', 'changed', 'reminders' ) as $group ) {
				foreach ( $changes[ $group ] as $row ) {
					$told[ $row['id'] ] = true;
				}
			}
			$still = array_diff_key( $open, $told );
			$sent  = TKWatchdog_Notifier::send( $changes, $events, $still );

			if ( $still ) {
				$entries = TKWatchdog_Store::checks();
				foreach ( array_keys( $still ) as $id ) {
					if ( isset( $entries[ $id ]['incident'] ) && is_array( $entries[ $id ]['incident'] ) ) {
						$entries[ $id ]['incident']['reminded'] = $now;
					}
				}
				TKWatchdog_Store::save_checks( $entries );
			}
		}

		if ( $full ) {
			TKWatchdog_Heartbeat::beat( $inline );
		}

		return array(
			'ran'      => $ran,
			'left'     => $left,
			'new'      => count( $changes['new'] ),
			'changed'  => count( $changes['changed'] ),
			'resolved' => count( $changes['resolved'] ),
			'events'   => count( $events ),
			'sent'     => $sent,
			'critical' => $counts[ TKWatchdog_Check::CRITICAL ],
			'warning'  => $counts[ TKWatchdog_Check::WARNING ],
		);
	}

	/**
	 * Fold one result into what is remembered about the check.
	 *
	 * @param TKWatchdog_Check $check   The check.
	 * @param array            $entry   What was remembered.
	 * @param array            $result  What the check returned.
	 * @param int              $now     Unix time.
	 * @param array            $changes Collects what is worth a message.
	 * @return array The entry to remember.
	 */
	private static function apply( TKWatchdog_Check $check, array $entry, array $result, $now, array &$changes ) {
		$id     = $check->id();
		$result = array_merge(
			array(
				'status'  => TKWatchdog_Check::UNKNOWN,
				'summary' => '',
				'detail'  => '',
				'action'  => '',
				'items'   => array(),
				'data'    => array(),
			),
			$result
		);
		$status = $result['status'];

		$entry['checked'] = $now;

		if ( ! in_array( $status, array( TKWatchdog_Check::OK, TKWatchdog_Check::WARNING, TKWatchdog_Check::CRITICAL ), true ) ) {
			// Could not be carried out: try again sooner than usual, and
			// leave what is known as it is.
			$entry['note'] = (string) $result['summary'];
			$entry['due']  = $now + ( isset( $result['again'] ) ? max( 60, (int) $result['again'] ) : min( $check->interval(), 15 * MINUTE_IN_SECONDS ) );
			return $entry;
		}

		$entry['note']    = '';
		$entry['due']     = $now + ( isset( $result['again'] ) ? max( 60, (int) $result['again'] ) : $check->interval() );
		$entry['status']  = $status;
		$entry['summary'] = (string) $result['summary'];
		$entry['detail']  = (string) $result['detail'];
		$entry['action']  = (string) $result['action'];
		$entry['items']   = array_values( (array) $result['items'] );
		$entry['data']    = (array) $result['data'];

		$muted = TKWatchdog_Settings::muted( $id );

		if ( TKWatchdog_Check::OK === $status ) {
			$entry['streak']    = 0;
			$entry['first_bad'] = 0;
			if ( $entry['incident'] ) {
				++$entry['good'];
				if ( $entry['good'] >= $check->recover() ) {
					$incident = $entry['incident'];
					TKWatchdog_Store::log( 'resolved', $id, TKWatchdog_Check::OK, $incident['summary'] );
					if ( $incident['notified'] && ! $muted ) {
						$changes['resolved'][] = array(
							'id'      => $id,
							'label'   => $check->label(),
							'status'  => TKWatchdog_Check::OK,
							'summary' => $incident['summary'],
							'since'   => (int) $incident['since'],
							'detail'  => $entry['summary'],
							'action'  => '',
						);
					}
					$entry['incident'] = null;
					$entry['good']     = 0;
				}
			}
			return $entry;
		}

		// A warning or a critical result.
		$entry['good'] = 0;
		++$entry['streak'];
		if ( ! $entry['first_bad'] ) {
			$entry['first_bad'] = $now;
		}

		if ( ! $entry['incident'] ) {
			if ( $entry['streak'] < $check->confirm() ) {
				return $entry;
			}
			$entry['incident'] = array(
				'since'    => (int) $entry['first_bad'],
				'status'   => $status,
				'summary'  => $entry['summary'],
				// What the people who get the messages have been told so far.
				'told'     => '',
				'items'    => array(),
				'notified' => 0,
				'reminded' => 0,
			);
			TKWatchdog_Store::log( 'opened', $id, $status, $entry['summary'] );
		}

		$incident            = array_merge(
			array(
				'told'     => '',
				'items'    => array(),
				'notified' => 0,
				'reminded' => 0,
			),
			$entry['incident']
		);
		$incident['status']  = $status;
		$incident['summary'] = $entry['summary'];
		// Something that went away and comes back is news again.
		$incident['items'] = array_values( array_intersect( (array) $incident['items'], $entry['items'] ) );

		if ( $muted ) {
			$entry['incident'] = $incident;
			return $entry;
		}

		$worse = TKWatchdog_Check::CRITICAL === $status && TKWatchdog_Check::CRITICAL !== $incident['told'];
		$added = array_diff( $entry['items'], $incident['items'] );
		$days  = (int) TKWatchdog_Settings::get( 'reminder_days' );
		$group = '';

		if ( ! $incident['notified'] ) {
			$group = 'new';
		} elseif ( $worse || ( $added && $check->announces_new_items() && $incident['notified'] <= $now - self::RENOTIFY ) ) {
			$group = 'changed';
			TKWatchdog_Store::log( 'changed', $id, $status, $entry['summary'] );
		} elseif ( $days > 0 && max( $incident['notified'], $incident['reminded'] ) <= $now - $days * DAY_IN_SECONDS ) {
			$group = 'reminders';
		}

		if ( 'reminders' === $group ) {
			$incident['reminded'] = $now;
		} elseif ( '' !== $group ) {
			$incident['notified'] = $now;
			$incident['items']    = $entry['items'];
			if ( TKWatchdog_Check::CRITICAL === $status || '' === $incident['told'] ) {
				$incident['told'] = $status;
			}
		}

		$entry['incident'] = $incident;
		if ( '' !== $group ) {
			$changes[ $group ][] = self::describe( $check, $entry );
		}
		return $entry;
	}

	/**
	 * @param TKWatchdog_Check $check The check.
	 * @param array            $entry Its entry, with an open problem.
	 * @return array What the notifier needs to write about it.
	 */
	private static function describe( TKWatchdog_Check $check, array $entry ) {
		return array(
			'id'      => $check->id(),
			'label'   => $check->label(),
			'status'  => $entry['incident']['status'],
			'summary' => $entry['incident']['summary'],
			'since'   => (int) $entry['incident']['since'],
			'detail'  => $entry['detail'],
			'action'  => $entry['action'],
		);
	}
}
