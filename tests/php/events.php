<?php
/**
 * Changes on the site that are reported once, when they happen.
 */
require __DIR__ . '/lib.php';

function t_send() {
	// Any run takes the waiting notices along.
	return t_run( array( 'theme' ) );
}

// --- A new administrator ------------------------------------------------------
t_reset();
$editor = wp_insert_user(
	array(
		'user_login' => 'tkwd_editor',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'tkwd_editor@example.com',
		'role'       => 'editor',
	)
);
t_send();
t_eq( 'a new editor is nobody\'s business', count( t_mails() ), 0 );

$admin = wp_insert_user(
	array(
		'user_login' => 'tkwd_boss',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'tkwd_boss@example.com',
		'role'       => 'administrator',
	)
);
t_send();
t_eq( 'a new administrator account is reported', count( t_mails() ), 1 );
t_has( 'in the subject', t_mail()['subject'], '[Watchdog dev] Notice: A new administrator: the account "tkwd_boss" now has full control of this site.' );
t_has( 'under its own heading', t_mail()['body'], "CHANGES ON THE SITE\n" );
t_has( 'with who did it', t_mail()['body'], '(by WP-CLI)' );
t_has( 'and a word for the case that it was meant', t_mail()['body'], 'there is nothing to do' );
t_send();
t_eq( 'once', count( t_mails() ), 1 );

( new WP_User( $editor ) )->set_role( 'administrator' );
t_send();
t_has( 'an existing account made administrator is reported too', t_mail()['subject'], 'the account "tkwd_editor" now has full control' );
t_eq( 'the history keeps these', end( TKWatchdog_Store::recent_log() )['type'], 'event' );

require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $editor );
wp_delete_user( $admin );

// --- Addresses ----------------------------------------------------------------------
t_reset();
update_option( 'admin_email', 'somebody-else@example.com' );
t_send();
update_option( 'admin_email', 'admin@example.com' );
// WordPress sends a notice of its own to the old address; ours is the one that says "Notice".
$mail = t_mail_about( 'Notice:' );
t_has( 'a changed administration address is reported', (string) $mail['subject'], 'The administration email address of this site was changed from admin@example.com to somebody-else@example.com.' );
$to = (array) $mail['to'];
sort( $to );
t_eq( 'to the old address as well as the new one', $to, array( 'admin@example.com', 'somebody-else@example.com' ) );
t_reset();

$home = get_option( 'home' );
update_option( 'home', 'http://elsewhere.example' );
update_option( 'home', $home );
t_send();
t_has( 'a changed site address is reported', t_mail()['body'], 'The address of this site was changed from ' . $home . ' to http://elsewhere.example' );

// --- Plugins that stop being active -----------------------------------------------------
t_reset();
t_plugin( 'tkwd-fixture-old', true );
t_plugin( 'tkwd-fixture-crash', true );
TKWatchdog_Events::scan();

t_plugin( 'tkwd-fixture-old', false );
TKWatchdog_Events::scan();
t_send();
t_eq( 'a plugin somebody deactivated is not an alert', count( t_mails() ), 0 );
t_eq( 'but it is in the history', end( TKWatchdog_Store::recent_log() )['text'], 'The plugin TKWD Fixture Old was deactivated.' );

// Gone from the list without anybody deactivating it: what WordPress does
// when an update fails.
$active = array_values( array_diff( (array) get_option( 'active_plugins' ), array( 'tkwd-fixture-crash/tkwd-fixture-crash.php' ) ) );
update_option( 'active_plugins', $active );
TKWatchdog_Events::scan();
t_send();
t_eq( 'a plugin that has just gone inactive is not reported yet', count( t_mails() ), 0 );
tkwd_age( 300 );
TKWatchdog_Events::scan();
t_send();
t_eq( 'one that stays inactive is', count( t_mails() ), 1 );
t_has( 'with what probably happened', t_mail()['body'], 'The plugin TKWD Fixture Crash is no longer active, and nobody switched it off from the dashboard.' );
TKWatchdog_Events::scan();
t_send();
t_eq( 'once', count( t_mails() ), 1 );

// Off and on again within minutes: an update from the dashboard.
t_reset();
t_plugin( 'tkwd-fixture-crash', true );
TKWatchdog_Events::scan();
$with    = (array) get_option( 'active_plugins' );
$without = array_values( array_diff( $with, array( 'tkwd-fixture-crash/tkwd-fixture-crash.php' ) ) );
update_option( 'active_plugins', $without );
TKWatchdog_Events::scan();
update_option( 'active_plugins', $with );
tkwd_age( 300 );
TKWatchdog_Events::scan();
t_send();
t_eq( 'a plugin that is back after a moment is never mentioned', array( count( t_mails() ), count( TKWatchdog_Store::recent_log() ) ), array( 0, 0 ) );

// Listed as active, files gone.
$ghost   = $with;
$ghost[] = 'tkwd-ghost/tkwd-ghost.php';
update_option( 'active_plugins', $ghost );
TKWatchdog_Events::scan();
t_send();
t_has( 'an active plugin whose files are missing is reported', t_mail()['body'], 'is listed as active, but its files are missing' );
TKWatchdog_Events::scan();
t_send();
t_eq( 'once', count( t_mails() ), 1 );
update_option( 'active_plugins', $with );
t_plugin( 'tkwd-fixture-crash', false );

t_reset();
