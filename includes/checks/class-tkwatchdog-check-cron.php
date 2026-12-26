<?php
/**
 * Is WP-Cron running?
 *
 * Scheduled posts, update checks, backups and most plugins' background
 * work depend on WP-Cron. When it stops, nothing says so: things simply
 * stop happening.
 *
 * The watchdog's own five-minute run is the probe. As long as WP-Cron
 * starts it, WP-Cron works. When requests keep arriving and the run does
 * not happen, the plugin starts it by other means (see
 * TKWatchdog_Scheduler) - and this check then reports that it had to.
 *
 * A quiet site is not a broken one: WP-Cron only runs when somebody
 * visits. That is why the age of the last run alone means nothing here.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Cron extends TKWatchdog_Check {

	/** WP-Cron has to be this late before it counts. */
	const LATE = 2 * HOUR_IN_SECONDS + 10 * MINUTE_IN_SECONDS;

	public function id() {
		return 'cron';
	}

	public function label() {
		return __( 'Scheduled tasks', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'WP-Cron runs. Scheduled posts, update checks and most plugins\' background work depend on it.', 'takumi-watchdog' );
	}

	public function interval() {
		return 5 * MINUTE_IN_SECONDS;
	}

	public function confirm() {
		return 2;
	}

	public function run() {
		$source = TKWatchdog_Runner::source();
		$state  = TKWatchdog_Store::state();

		if ( 'cron' === $source ) {
			return $this->ok( __( 'WP-Cron is running.', 'takumi-watchdog' ) );
		}

		$last = (int) $state['cron_tick'];
		$late = time() - $last;
		if ( $late < self::LATE ) {
			return $this->ok(
				/* translators: %s: date and time */
				sprintf( __( 'WP-Cron last ran on %s.', 'takumi-watchdog' ), $this->when( $last ) )
			);
		}

		// Only a run that was started because WP-Cron failed to start it
		// proves anything. A run started by hand says nothing either way.
		if ( ! in_array( $source, array( 'catch-up', 'inline' ), true ) ) {
			return $this->unknown( __( 'WP-Cron has not run for a while. Whether it is broken, or the site was only quiet, shows with the next visits.', 'takumi-watchdog' ) );
		}

		$hours   = max( 1, (int) floor( $late / HOUR_IN_SECONDS ) );
		$overdue = $this->overdue();
		$lines   = array(
			sprintf(
				/* translators: %s: date and time */
				__( 'Last run started by WP-Cron: %s. Since then, visitors came but WP-Cron did not start. Takumi Watchdog is running its own checks by other means, but everything else that is scheduled is waiting.', 'takumi-watchdog' ),
				$this->when( $last )
			),
		);
		if ( $overdue ) {
			$lines[] = sprintf(
				/* translators: 1: number of tasks, 2: list of task names */
				_n( '%1$d task is overdue: %2$s', '%1$d tasks are overdue: %2$s', count( $overdue ), 'takumi-watchdog' ),
				count( $overdue ),
				$this->list_some( $overdue, 6 )
			);
		}

		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$action = __( 'WP-Cron is switched off in wp-config.php (DISABLE_WP_CRON), which is fine as long as the server calls wp-cron.php on a timer instead. That timer is not working, or runs less often than every two hours. Check the cron job in your hosting control panel.', 'takumi-watchdog' );
		} else {
			$action = __( 'Usually the site cannot send a request to itself: a firewall, a security plugin, password protection on the whole site, or a wrong DNS entry on the server. Ask your host to allow loopback requests, or have the server call wp-cron.php on a timer.', 'takumi-watchdog' );
		}

		return $this->problem(
			self::WARNING,
			/* translators: %d: number of hours */
			sprintf( _n( 'WP-Cron has not run for %d hour', 'WP-Cron has not run for %d hours', $hours, 'takumi-watchdog' ), $hours ),
			implode( "\n", $lines ),
			$action,
			array( 'stopped' ),
			array( 'overdue' => count( $overdue ) )
		);
	}

	/**
	 * @return string[] Hooks that should have run more than half an hour ago.
	 */
	private function overdue() {
		$limit = time() - 30 * MINUTE_IN_SECONDS;
		$hooks = array();
		foreach ( (array) _get_cron_array() as $timestamp => $events ) {
			if ( ! is_numeric( $timestamp ) || $timestamp > $limit ) {
				continue;
			}
			foreach ( (array) $events as $hook => $unused ) {
				if ( TKWatchdog_Scheduler::HOOK !== $hook ) {
					$hooks[ $hook ] = true;
				}
			}
		}
		return array_keys( $hooks );
	}
}
