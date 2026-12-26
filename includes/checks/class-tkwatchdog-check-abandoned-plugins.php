<?php
/**
 * Is a plugin installed here no longer being worked on?
 *
 * Alerts for this check are off until switched on: on many sites the
 * answer is yes for a plugin that does one small thing and has no reason
 * to change, and nobody needs an email about that.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Abandoned_Plugins extends TKWatchdog_Check {

	const YEARS = 2;

	public function id() {
		return 'abandoned_plugins';
	}

	public function label() {
		return __( 'Abandoned plugins', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'Every active plugin from WordPress.org has had an update in the last two years.', 'takumi-watchdog' );
	}

	public function interval() {
		return DAY_IN_SECONDS;
	}

	public function heavy() {
		return true;
	}

	public function announces_new_items() {
		return false;
	}

	public function run() {
		$plugins = TKWatchdog_Directory::refresh( TKWatchdog_Runner::deadline() );
		$limit   = time() - self::YEARS * YEAR_IN_SECONDS;
		$known   = 0;
		$waiting = 0;
		$old     = array();
		foreach ( $plugins as $slug => $plugin ) {
			if ( '' === $plugin['state'] ) {
				++$waiting;
				continue;
			}
			++$known;
			if ( 'listed' === $plugin['state'] && $plugin['active'] && $plugin['updated'] && $plugin['updated'] < $limit ) {
				$old[ $slug ] = $plugin;
			}
		}

		if ( ! $old ) {
			if ( ! $known && $waiting ) {
				return $this->unknown( __( 'WordPress.org could not be reached to ask about the plugins.', 'takumi-watchdog' ) );
			}
			$result = $this->ok( __( 'Every active plugin looked up so far has been updated in the last two years.', 'takumi-watchdog' ) );
			if ( $waiting ) {
				$result['again'] = 10 * MINUTE_IN_SECONDS;
			}
			return $result;
		}

		$lines = array();
		foreach ( $old as $plugin ) {
			/* translators: 1: plugin name, 2: date */
			$lines[] = sprintf( __( '%1$s - last updated on %2$s', 'takumi-watchdog' ), $plugin['name'], wp_date( get_option( 'date_format' ), $plugin['updated'] ) );
		}
		$lines[] = __( 'A plugin nobody works on is not tested with new versions of WordPress and PHP, and a security hole found in it may never be fixed.', 'takumi-watchdog' );

		return $this->problem(
			self::WARNING,
			sprintf(
				/* translators: %d: number of plugins */
				_n( '%d active plugin has not been updated for more than two years', '%d active plugins have not been updated for more than two years', count( $old ), 'takumi-watchdog' ),
				count( $old )
			),
			implode( "\n", $lines ),
			__( 'Nothing is wrong today. When you next work on the site, look for a maintained plugin that does the same job.', 'takumi-watchdog' ),
			array_keys( $old )
		);
	}
}
