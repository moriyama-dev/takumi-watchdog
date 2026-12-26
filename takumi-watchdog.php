<?php
/**
 * Plugin Name:       Takumi Watchdog
 * Plugin URI:        https://github.com/moriyama-dev/takumi-watchdog
 * Description:       Watches your site and tells you when something is wrong: pages that fail, PHP fatal errors, WP-Cron that has stopped, email that is not going out, an expiring certificate, changed core files and more. One alert per problem, one when it is fixed. No account needed.
 * Version:           0.1.0
 * Requires at least: 6.7
 * Requires PHP:      7.4
 * Author:            Yoshiro Moriyama (Takumi Web Services)
 * Author URI:        https://takumi.ca
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       takumi-watchdog
 * Domain Path:       /languages
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

define( 'TKWATCHDOG_VERSION', '0.1.0' );
define( 'TKWATCHDOG_PLUGIN_FILE', __FILE__ );
define( 'TKWATCHDOG_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'TKWATCHDOG_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'TKWATCHDOG_BASENAME', plugin_basename( __FILE__ ) );

require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-settings.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-store.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-fatals.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-mail.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-events.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-directory.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-check.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-checks.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-notifier.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-heartbeat.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-runner.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-scheduler.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-toolbar.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-admin.php';
require_once TKWATCHDOG_PLUGIN_DIR . 'includes/class-tkwatchdog-cli.php';
TKWatchdog_Checks::load();

// Registered while this file is being read, not on plugins_loaded. A fatal
// error in a plugin that is loaded after this one happens before
// plugins_loaded, and it is exactly the kind that takes a whole site down.
TKWatchdog_Fatals::register();

add_filter( 'pre_update_option_active_plugins', 'tkwatchdog_load_first' );

register_activation_hook( __FILE__, 'tkwatchdog_activate' );
register_deactivation_hook( __FILE__, 'tkwatchdog_deactivate' );

/**
 * Keep this plugin at the front of the list of active plugins.
 *
 * WordPress loads plugins in the order of that list. Only errors that happen
 * after this file has been read can be caught, so it has to be read first.
 * Nothing else about the order changes.
 *
 * @param mixed $plugins The list about to be saved.
 * @return mixed
 */
function tkwatchdog_load_first( $plugins ) {
	if ( ! is_array( $plugins ) ) {
		return $plugins;
	}
	$at = array_search( TKWATCHDOG_BASENAME, $plugins, true );
	if ( false === $at || 0 === $at ) {
		return $plugins;
	}
	unset( $plugins[ $at ] );
	array_unshift( $plugins, TKWATCHDOG_BASENAME );
	return array_values( $plugins );
}

/**
 * Activation.
 *
 * Version 0.x supports single sites only. On a network, who is told about
 * which site, and what is checked once for all of them, has not been worked
 * out yet.
 */
function tkwatchdog_activate() {
	if ( is_multisite() ) {
		deactivate_plugins( TKWATCHDOG_BASENAME );
		wp_die(
			esc_html__( 'Takumi Watchdog does not support multisite networks yet.', 'takumi-watchdog' ),
			esc_html__( 'Plugin activation failed', 'takumi-watchdog' ),
			array( 'back_link' => true )
		);
	}

	TKWatchdog_Settings::ensure_key();
	TKWatchdog_Events::snapshot();
	TKWatchdog_Scheduler::schedule();
}

/**
 * Deactivation: stop the clock. What has been recorded stays until the
 * plugin is deleted.
 */
function tkwatchdog_deactivate() {
	TKWatchdog_Scheduler::unschedule();
}

add_action( 'plugins_loaded', 'tkwatchdog_boot' );

/**
 * Wire everything up.
 */
function tkwatchdog_boot() {
	TKWatchdog_Mail::init();
	TKWatchdog_Events::init();
	TKWatchdog_Checks::init();
	TKWatchdog_Scheduler::init();
	TKWatchdog_Heartbeat::init();
	TKWatchdog_Toolbar::init();

	if ( is_admin() ) {
		TKWatchdog_Admin::init();
	}
}
