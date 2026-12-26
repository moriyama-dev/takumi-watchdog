<?php
/**
 * Has a plugin installed here been removed from WordPress.org?
 *
 * See TKWatchdog_Directory for why WordPress itself never mentions it.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Closed_Plugins extends TKWatchdog_Check {

	public function id() {
		return 'closed_plugins';
	}

	public function label() {
		return __( 'Closed plugins', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'No installed plugin has been closed on WordPress.org. A closed plugin gets no more updates, and WordPress does not tell you.', 'takumi-watchdog' );
	}

	public function interval() {
		return 12 * HOUR_IN_SECONDS;
	}

	public function heavy() {
		return true;
	}

	public function run() {
		$plugins = TKWatchdog_Directory::refresh( TKWatchdog_Runner::deadline() );
		$waiting = 0;
		$known   = 0;
		$closed  = array();
		foreach ( $plugins as $slug => $plugin ) {
			if ( '' === $plugin['state'] ) {
				++$waiting;
				continue;
			}
			++$known;
			if ( 'closed' === $plugin['state'] ) {
				$closed[ $slug ] = $plugin;
			}
		}

		if ( ! $closed ) {
			if ( ! $known && $waiting ) {
				return $this->unknown( __( 'WordPress.org could not be reached to ask about the plugins.', 'takumi-watchdog' ) );
			}
			$result = $this->ok(
				$waiting
					? sprintf(
						/* translators: 1: number of plugins looked up, 2: number of plugins installed */
						__( 'None closed among the %1$d of %2$d plugins looked up so far.', 'takumi-watchdog' ),
						$known, $known + $waiting
					)
					: sprintf(
						/* translators: %d: number of plugins */
						_n( '%d plugin looked up; not closed.', '%d plugins looked up; none is closed.', $known, 'takumi-watchdog' ),
						$known
					)
			);
			if ( $waiting ) {
				$result['again'] = 10 * MINUTE_IN_SECONDS;
			}
			return $result;
		}

		$lines    = array();
		$security = false;
		foreach ( $closed as $plugin ) {
			$line = $plugin['name'];
			if ( '' !== $plugin['closed_date'] && '' !== $plugin['reason'] ) {
				/* translators: 1: plugin name, 2: date, 3: reason given by WordPress.org, e.g. "Security Issue" */
				$line = sprintf( __( '%1$s - closed on %2$s. Reason given: %3$s', 'takumi-watchdog' ), $plugin['name'], $plugin['closed_date'], $plugin['reason'] );
			} elseif ( '' !== $plugin['closed_date'] ) {
				/* translators: 1: plugin name, 2: date */
				$line = sprintf( __( '%1$s - closed on %2$s', 'takumi-watchdog' ), $plugin['name'], $plugin['closed_date'] );
			}
			if ( ! $plugin['active'] ) {
				$line .= ' ' . __( '(installed, not active)', 'takumi-watchdog' );
			}
			if ( $plugin['active'] && false !== stripos( $plugin['reason'], 'security' ) ) {
				$security = true;
			}
			$lines[] = $line;
		}
		$lines[] = __( 'A closed plugin can no longer be downloaded from WordPress.org and gets no more updates. The Plugins screen keeps showing it as up to date.', 'takumi-watchdog' );

		$names = wp_list_pluck( $closed, 'name' );

		$result = $this->problem(
			$security ? self::CRITICAL : self::WARNING,
			1 === count( $closed )
				? sprintf(
					/* translators: %s: plugin name */
					__( 'The plugin %s has been closed on WordPress.org', 'takumi-watchdog' ),
					reset( $names )
				)
				: sprintf(
					/* translators: %d: number of plugins */
					__( '%d installed plugins have been closed on WordPress.org', 'takumi-watchdog' ),
					count( $closed )
				),
			implode( "\n", $lines ),
			$security
				? __( 'Deactivate and delete the plugin, and replace it with one that is still maintained. A plugin closed for a security issue has a known hole that will not be fixed here.', 'takumi-watchdog' )
				: __( 'Plan to replace the plugin with one that is still maintained. Plugins are closed for many reasons - the author asked, or the rules were broken - but in every case there will be no more fixes.', 'takumi-watchdog' ),
			array_keys( $closed )
		);
		if ( $waiting ) {
			$result['again'] = 10 * MINUTE_IN_SECONDS;
		}
		return $result;
	}
}
