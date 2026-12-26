<?php
/**
 * The run as WP-Cron starts it. In a file of its own, because being
 * "in WP-Cron" cannot be undone within a request.
 */
require __DIR__ . '/lib.php';

t_reset();
TKWatchdog_Store::set_state( array( 'cron_tick' => time() - 5 * HOUR_IN_SECONDS ) );
t_run( array( 'cron' ), 'catch-up' );
t_run( array( 'cron' ), 'catch-up' );
t_ok( 'cron: "WP-Cron has not run" is open', is_array( t_entry( 'cron' )['incident'] ) );

if ( ! defined( 'DOING_CRON' ) ) {
	define( 'DOING_CRON', true );
}
// Twenty seconds short of five minutes: runs do not start on the second,
// and a check that is due every five minutes must not miss its turn for it.
tkwd_age( 5 * MINUTE_IN_SECONDS - 20 );
do_action( TKWatchdog_Scheduler::HOOK );
t_eq( 'cron: a run started by WP-Cron is recorded as such', t_state( 'source' ), 'cron' );
t_ok( 'cron: with its time', t_state( 'cron_tick' ) > time() - 60 );
t_eq( 'cron: and ends the problem', array( t_entry( 'cron' )['status'], t_entry( 'cron' )['incident'] ), array( 'ok', null ) );
t_has( 'cron: with a message', substr( t_mail()['body'], (int) strpos( t_mail()['body'], "RESOLVED\n" ) ), 'WP-Cron has not run for 5 hours' );
t_ok( 'cron: every check has had its turn', count( TKWatchdog_Store::checks() ) === count( TKWatchdog_Checks::all() ) );

$before = t_entry( 'disk' )['checked'];
tkwd_age( 6 * MINUTE_IN_SECONDS );
do_action( TKWatchdog_Scheduler::HOOK );
t_eq( 'cron: five minutes later, a check that runs hourly is left alone', t_entry( 'disk' )['checked'], $before - 6 * MINUTE_IN_SECONDS );
t_ok( 'cron: one that runs every five minutes is carried out', t_entry( 'php_errors' )['checked'] > time() - 60 );

t_reset();
