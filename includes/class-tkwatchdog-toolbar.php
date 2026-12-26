<?php
/**
 * A badge in the admin bar while a problem is open.
 *
 * Shown to administrators only, and only when there is something to show.
 * It reads one small value that WordPress has in memory anyway, so it
 * costs nothing on the pages where it does not appear.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Toolbar {

	public static function init() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'add_node' ), 90 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'style' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'style' ) );
	}

	/**
	 * @return array|null Counts, or null when nothing is to be shown.
	 */
	private static function counts() {
		if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		$state = TKWatchdog_Store::state();
		if ( $state['critical'] + $state['warning'] < 1 ) {
			return null;
		}
		return array(
			'critical' => (int) $state['critical'],
			'warning'  => (int) $state['warning'],
		);
	}

	public static function style() {
		if ( ! self::counts() ) {
			return;
		}
		wp_add_inline_style(
			'admin-bar',
			'#wpadminbar .tkwatchdog-bar>.ab-item{color:#fff}'
			. '#wpadminbar .tkwatchdog-bar--critical>.ab-item{background:#b32d2e}'
			. '#wpadminbar .tkwatchdog-bar--warning>.ab-item{background:#996800}'
			. '#wpadminbar .tkwatchdog-bar>.ab-item:hover,#wpadminbar .tkwatchdog-bar>.ab-item:focus{color:#fff;text-decoration:underline}'
		);
	}

	/**
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function add_node( $bar ) {
		$counts = self::counts();
		if ( ! $counts ) {
			return;
		}
		$total = $counts['critical'] + $counts['warning'];
		$bar->add_node(
			array(
				'id'    => 'tkwatchdog',
				'title' => esc_html(
					sprintf(
						/* translators: %d: number of problems */
						_n( 'Watchdog: %d problem', 'Watchdog: %d problems', $total, 'takumi-watchdog' ),
						$total
					)
				),
				'href'  => TKWatchdog_Notifier::screen_url(),
				'meta'  => array(
					'class' => 'tkwatchdog-bar tkwatchdog-bar--' . ( $counts['critical'] ? 'critical' : 'warning' ),
				),
			)
		);
	}
}
