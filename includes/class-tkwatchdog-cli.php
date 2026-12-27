<?php
/**
 * WP-CLI: wp takumi-watchdog <command>
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_CLI' ) ) {
	return;
}

/**
 * Looks at what Takumi Watchdog found, and runs its checks.
 */
class TKWatchdog_CLI {

	/**
	 * Shows what every check found the last time it ran.
	 *
	 * The "checked" column is in the site's timezone, the one the settings
	 * screen uses, followed by its offset from UTC.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp takumi-watchdog status
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function status( $args, $assoc_args ) {
		$entries = TKWatchdog_Store::checks();
		$rows    = array();
		foreach ( TKWatchdog_Checks::all() as $id => $check ) {
			$entry  = isset( $entries[ $id ] ) ? $entries[ $id ] : TKWatchdog_Store::entry_defaults();
			$rows[] = array(
				'check'   => $id,
				'status'  => '' !== $entry['status'] ? $entry['status'] : 'unknown',
				'problem' => $entry['incident'] ? 'open' : '',
				'alerts'  => TKWatchdog_Settings::muted( $id ) ? 'off' : 'on',
				'checked' => $entry['checked'] ? wp_date( 'Y-m-d H:i:s P', (int) $entry['checked'] ) : '',
				'result'  => '' !== $entry['note'] ? $entry['note'] : $entry['summary'],
			);
		}
		WP_CLI\Utils\format_items(
			isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table',
			$rows,
			array( 'check', 'status', 'problem', 'alerts', 'checked', 'result' )
		);
	}

	/**
	 * Runs the checks now and sends alerts as usual.
	 *
	 * ## OPTIONS
	 *
	 * [<check>...]
	 * : Only these checks. Without it, every check runs.
	 *
	 * [--due]
	 * : Only the checks whose turn it is, as the schedule would.
	 *
	 * ## EXAMPLES
	 *
	 *     wp takumi-watchdog check
	 *     wp takumi-watchdog check pages certificate
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function check( $args, $assoc_args ) {
		$only = null;
		if ( $args ) {
			$unknown = array_diff( $args, array_keys( TKWatchdog_Checks::all() ) );
			if ( $unknown ) {
				WP_CLI::error( 'No such check: ' . implode( ', ', $unknown ) . '. There are: ' . implode( ', ', array_keys( TKWatchdog_Checks::all() ) ) );
			}
			$only = array_values( $args );
		}

		$result = TKWatchdog_Runner::run( $only, 'cli', null === $only && empty( $assoc_args['due'] ) );
		if ( null === $result ) {
			WP_CLI::error( 'The checks are running right now, started by something else. Try again in a moment.' );
		}

		WP_CLI::log( sprintf( 'Carried out: %s', $result['ran'] ? implode( ', ', $result['ran'] ) : 'none' ) );
		if ( $result['left'] ) {
			WP_CLI::log( sprintf( 'Left for the next run: %s', implode( ', ', $result['left'] ) ) );
		}
		WP_CLI::log( sprintf( 'Open problems: %d critical, %d warning', $result['critical'], $result['warning'] ) );
		if ( $result['sent'] ) {
			WP_CLI::log( 'An alert was sent.' );
		}
		if ( $result['critical'] ) {
			WP_CLI::halt( 2 );
		}
		WP_CLI::success( 'Done.' );
	}

	/**
	 * Sends a test alert by email and to the webhook.
	 *
	 * ## EXAMPLES
	 *
	 *     wp takumi-watchdog test
	 */
	public function test() {
		$result = TKWatchdog_Notifier::test();
		$failed = false;
		foreach ( array( 'email', 'webhook' ) as $channel ) {
			if ( null === $result[ $channel ] ) {
				WP_CLI::log( sprintf( '%s: not set up', $channel ) );
			} elseif ( true === $result[ $channel ] ) {
				WP_CLI::log( sprintf( '%s: sent', $channel ) );
			} else {
				$failed = true;
				WP_CLI::warning( sprintf( '%s: %s', $channel, $result[ $channel ] ) );
			}
		}
		if ( $failed ) {
			WP_CLI::halt( 1 );
		}
		WP_CLI::success( 'Done.' );
	}
}

WP_CLI::add_command( 'takumi-watchdog', 'TKWatchdog_CLI' );
