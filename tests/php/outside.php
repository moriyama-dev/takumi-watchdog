<?php
/**
 * The heartbeat, the status address, and what happens when WP-Cron does
 * not start the run.
 */
require __DIR__ . '/lib.php';

// A critical problem that web requests see too: the disk is nearly full.
function t_fire( $burning ) {
	t_flag( 'disk_free', $burning ? 100 * MB_IN_BYTES : null );
	t_run( array( 'disk' ) );
}

function t_get( $url ) {
	$response = wp_remote_get( $url, array( 'timeout' => 30 ) );
	t_refresh();
	return $response;
}

// --- The status address -------------------------------------------------------------
t_reset();
t_fire( false );
$url      = TKWatchdog_Heartbeat::status_url();
$response = t_get( $url );
$json     = json_decode( wp_remote_retrieve_body( $response ), true );
t_eq( 'status: answers 200 while all is well', wp_remote_retrieve_response_code( $response ), 200 );
t_eq( 'status: says ok', array( $json['status'], $json['problems'], $json['site'] ), array( 'ok', array(), home_url( '/' ) ) );
t_has( 'status: is not to be cached', wp_remote_retrieve_header( $response, 'cache-control' ), 'no-store' );
t_ok( 'status: has the age of the last run', is_int( $json['age'] ) && false === $json['stale'], wp_remote_retrieve_body( $response ) );

t_eq( 'status: a wrong key is refused', wp_remote_retrieve_response_code( t_get( add_query_arg( 'key', str_repeat( 'x', 32 ), $url ) ) ), 403 );
t_eq( 'status: no key is refused', wp_remote_retrieve_response_code( t_get( remove_query_arg( 'key', $url ) ) ), 400 );

t_fire( true );
$response = t_get( $url );
$json     = json_decode( wp_remote_retrieve_body( $response ), true );
t_eq( 'status: answers 503 while a critical problem is open', wp_remote_retrieve_response_code( $response ), 503 );
t_eq( 'status: and names it', array( $json['status'], $json['problems'][0]['check'], $json['problems'][0]['summary'] ), array( 'critical', 'disk', 'Only 100 MB of disk space left' ) );

t_settings( array( 'muted' => array( 'disk' ) ) );
t_run( array( 'disk' ) );
$response = t_get( $url );
t_eq( 'status: a check whose alerts are off does not count', wp_remote_retrieve_response_code( $response ), 200 );
t_settings( array( 'muted' => array() ) );
t_run( array( 'disk' ) );

TKWatchdog_Settings::save( array( 'new_key' => true ) );
t_eq( 'status: a new key locks the old address out', wp_remote_retrieve_response_code( t_get( $url ) ), 403 );
t_ok( 'status: and the new one works', $url !== TKWatchdog_Heartbeat::status_url() && 503 === wp_remote_retrieve_response_code( t_get( TKWatchdog_Heartbeat::status_url() ) ) );

// --- The heartbeat ----------------------------------------------------------------------
t_reset();
TKWatchdog_Heartbeat::beat();
t_eq( 'heartbeat: nothing is requested unless an address is set', count( t_http() ), 0 );
t_settings( array( 'heartbeat_url' => 'https://example.com/tkwd-beat/abc' ) );
TKWatchdog_Heartbeat::beat();
$beats = t_http( 'beat' );
t_eq( 'heartbeat: the address is requested', array( count( $beats ), $beats[0]['url'], $beats[0]['method'] ), array( 1, 'https://example.com/tkwd-beat/abc', 'GET' ) );
t_eq( 'heartbeat: nothing about the site goes with it', $beats[0]['body'], '' );
t_eq( 'heartbeat: the answer is remembered', t_state( 'beat_result' ), '200' );

t_flag( 'beat_error', 1 );
TKWatchdog_Heartbeat::beat();
t_has( 'heartbeat: so is a failure', t_state( 'beat_result' ), 'connection refused' );
t_flag( 'beat_error', null );

t_clear();
t_fire( true );
TKWatchdog_Heartbeat::beat();
t_eq( 'heartbeat: keeps going during a critical problem by default', count( t_http( 'beat' ) ), 1 );
t_clear();
t_settings( array( 'heartbeat_pause' => true ) );
TKWatchdog_Heartbeat::beat();
t_eq( 'heartbeat: is held back during a critical problem when asked', array( count( t_http( 'beat' ) ), t_state( 'beat_result' ) ), array( 0, 'paused' ) );
t_fire( false );
TKWatchdog_Heartbeat::beat();
t_eq( 'heartbeat: and resumes afterwards', count( t_http( 'beat' ) ), 1 );

// --- When WP-Cron does not start the run -------------------------------------------------
// (The test helper keeps WP-Cron from running anything.)
t_reset();
t_ok( 'schedule: the run is on WP-Cron\'s list, every five minutes', 'tkwatchdog_five_minutes' === wp_get_schedule( TKWatchdog_Scheduler::HOOK ) );

t_get( home_url( '/' ) );
t_eq( 'catch-up: nothing is suspected while the last run is recent', t_state( 'suspect' ), 0 );

tkwd_age( 20 * MINUTE_IN_SECONDS );
t_get( home_url( '/' ) );
t_ok( 'catch-up: a visit notices that the run is overdue', t_state( 'suspect' ) > 0 );
t_eq( 'catch-up: and gives WP-Cron a few minutes', t_state( 'kick' ), 0 );
t_get( home_url( '/' ) );
t_eq( 'catch-up: nothing happens during those minutes', t_state( 'kick' ), 0 );

tkwd_age( 6 * MINUTE_IN_SECONDS );
t_get( home_url( '/' ) );
$source = '';
for ( $i = 0; $i < 40 && 'catch-up' !== $source; $i++ ) {
	sleep( 1 );
	t_refresh();
	$source = t_state( 'source' );
}
t_eq( 'catch-up: then the plugin starts the run itself', $source, 'catch-up' );
t_ok( 'catch-up: the run is a full one', t_entry( 'pages' )['checked'] > 0 && t_entry( 'disk' )['checked'] > 0 );
t_eq( 'catch-up: suspicion and attempts are cleared', array( t_state( 'suspect' ), t_state( 'kick_fails' ), t_state( 'kick_hash' ) ), array( 0, 0, '' ) );
t_ok( 'catch-up: the time of the last run is now', t_state( 'tick' ) > time() - 60 );

$response = wp_remote_post(
	admin_url( 'admin-ajax.php' ),
	array(
		'timeout' => 20,
		'body'    => array(
			'action' => 'tkwatchdog_kick',
			'key'    => 'guessed',
		),
	)
);
t_eq( 'catch-up: nobody else can start a run that way', wp_remote_retrieve_response_code( $response ), 403 );

// The site cannot reach itself at all.
t_reset();
t_flag( 'kick_block', 1 );
tkwd_age( 20 * MINUTE_IN_SECONDS );
t_get( home_url( '/' ) );
tkwd_age( 6 * MINUTE_IN_SECONDS );
t_get( home_url( '/' ) );
t_eq( 'last resort: a first attempt that does not arrive', array( t_state( 'kick_fails' ), t_state( 'source' ) ), array( 1, '' ) );
tkwd_age( 6 * MINUTE_IN_SECONDS );
t_get( home_url( '/' ) );
t_eq( 'last resort: a second one', array( t_state( 'kick_fails' ), t_state( 'source' ) ), array( 2, '' ) );
tkwd_age( 6 * MINUTE_IN_SECONDS );
$response = t_get( home_url( '/' ) );
t_eq( 'last resort: the visitor still gets the page', wp_remote_retrieve_response_code( $response ), 200 );
t_eq( 'last resort: and a short run takes place at the end of that visit', t_state( 'source' ), 'inline' );
t_ok( 'last resort: with the quick checks', t_entry( 'disk' )['checked'] > 0 && t_entry( 'php_errors' )['checked'] > 0 );
t_eq( 'last resort: without the slow ones', array( t_entry( 'pages' )['checked'], t_entry( 'core_files' )['checked'] ), array( 0, 0 ) );
t_eq( 'last resort: WP-Cron was running an hour ago, so that is not a problem yet', t_entry( 'cron' )['status'], 'ok' );

t_get( home_url( '/' ) );
t_ok( 'last resort: no second run within minutes', t_state( 'tick' ) > time() - 60 && 'inline' === t_state( 'source' ) );
tkwd_age( 3 * HOUR_IN_SECONDS );
t_get( home_url( '/' ) );
t_ok( 'last resort: the next overdue run is not waited for; it happens with the next visit', t_state( 'tick' ) > time() - 60, (string) ( time() - t_state( 'tick' ) ) );
t_eq( 'last resort: WP-Cron has now been silent for hours - seen once', array( t_entry( 'cron' )['status'], t_entry( 'cron' )['incident'] ), array( 'warning', null ) );
tkwd_age( 20 * MINUTE_IN_SECONDS );
t_get( home_url( '/' ) );
$entry = t_entry( 'cron' );
t_ok( 'last resort: seen twice, "WP-Cron has not run" is an open problem', is_array( $entry['incident'] ), wp_json_encode( $entry ) . ' source=' . t_state( 'source' ) );
t_has( 'last resort: and an alert has gone out', (string) ( t_mail() ? t_mail()['subject'] : '' ), 'WP-Cron has not run for' );

t_reset();
