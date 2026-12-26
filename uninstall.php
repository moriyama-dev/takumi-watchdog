<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Removes everything the plugin stored: its settings, what the checks
 * found, the history, and its entry in the list of scheduled events.
 *
 * @package TakumiWatchdog
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

wp_clear_scheduled_hook( 'tkwatchdog_tick' );

foreach (
	array(
		'tkwatchdog_settings',
		'tkwatchdog_state',
		'tkwatchdog_checks',
		'tkwatchdog_log',
		'tkwatchdog_events',
		'tkwatchdog_outbox',
		'tkwatchdog_fatals',
		'tkwatchdog_mail',
		'tkwatchdog_snapshot',
		'tkwatchdog_directory',
		'tkwatchdog_updates',
		'tkwatchdog_site_health',
		'tkwatchdog_scan',
		'tkwatchdog.lock',
	) as $tkwatchdog_option
) {
	delete_option( $tkwatchdog_option );
}
