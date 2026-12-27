<?php
/**
 * Every real check, against a site that is made to break in the way the
 * check looks for.
 */
require __DIR__ . '/lib.php';

global $wpdb;

function t_check( $id, $source = 'cli' ) {
	t_run( array( $id ), $source );
	return t_entry( $id );
}

// --- Pages ---------------------------------------------------------------------
t_reset();
$entry = t_check( 'pages' );
t_eq( 'pages: the home page loads', array( $entry['status'], $entry['summary'] ), array( 'ok', '1 page loads.' ) );

t_flag( 'home', 'error500' );
$entry = t_check( 'pages' );
t_eq( 'pages: one failure is not yet a problem', array( $entry['status'], $entry['incident'], count( t_mails() ) ), array( 'critical', null, 0 ) );
$entry = t_check( 'pages' );
t_ok( 'pages: two in a row are', is_array( $entry['incident'] ) );
t_eq( 'pages: HTTP 500 on the home page', t_mail()['subject'], '[Watchdog dev] Problem: The home page answers with an error (HTTP 500)' );
t_has( 'pages: the body names the address', t_mail()['body'], home_url( '/' ) );

t_flag( 'home', 'blank' );
$entry = t_check( 'pages' );
t_eq( 'pages: a blank home page', $entry['summary'], 'The home page is a blank page' );
t_flag( 'home', 'phperror' );
$entry = t_check( 'pages' );
t_eq( 'pages: a PHP error message on the home page', $entry['summary'], 'The home page shows a PHP error message' );

t_flag( 'home', null );
$entry = t_check( 'pages' );
t_ok( 'pages: one good answer does not end it', is_array( $entry['incident'] ) );
$entry = t_check( 'pages' );
t_eq( 'pages: two do', array( $entry['incident'], t_mail()['subject'] ), array( null, '[Watchdog dev] Resolved: The home page shows a PHP error message' ) );

t_reset();
list( $pages, $bad ) = TKWatchdog_Settings::parse_pages( "/?tkwd_page=flag | Watchdog dev\n" . home_url( '/?tkwd_page=ok' ) . "\nhttps://elsewhere.example/x\n../etc/passwd\n/" );
t_eq(
	'pages: the list is read, and what does not belong is dropped',
	array( $pages, $bad ),
	array(
		array(
			array(
				'path' => '/?tkwd_page=flag',
				'text' => 'Watchdog dev',
			),
			array(
				'path' => '/?tkwd_page=ok',
				'text' => '',
			),
		),
		true,
	)
);
t_settings( array( 'pages' => $pages ) );
$entry = t_check( 'pages' );
t_eq( 'pages: three pages load', $entry['summary'], '3 pages load.' );
t_flag( 'page', 'notfound' );
t_check( 'pages' );
$entry = t_check( 'pages' );
t_eq( 'pages: a listed page that is gone', $entry['summary'], 'The page /?tkwd_page=flag answers with an error (HTTP 404)' );
t_settings(
	array(
		'pages' => array(
			array(
				'path' => '/?tkwd_page=flag',
				'text' => 'zebra crossing',
			),
		),
	)
);
t_flag( 'page', null );
$entry = t_check( 'pages' );
t_eq( 'pages: a page without the text it must contain', $entry['summary'], 'The page /?tkwd_page=flag does not contain the text "zebra crossing"' );
t_flag( 'home', 'blank' );
$entry = t_check( 'pages' );
t_eq( 'pages: two pages failing', $entry['summary'], '2 pages have a problem' );

t_flag( 'home', null );
t_flag( 'loopback_block', 1 );
t_settings( array( 'pages' => array() ) );
t_check( 'pages' );
$entry = t_check( 'pages' );
t_eq( 'pages: unreachable, after having been reachable, is critical', $entry['status'], 'critical' );
t_has( 'pages: and says so', $entry['summary'], 'The home page could not be reached' );

t_reset();
t_flag( 'loopback_block', 1 );
t_check( 'pages' );
$entry = t_check( 'pages' );
t_eq( 'pages: a site that never could reach itself gets a warning instead', array( $entry['status'], $entry['summary'] ), array( 'warning', 'This site cannot open its own pages, so the pages are not being checked' ) );

// --- Speed ---------------------------------------------------------------------
t_reset();
t_settings( array( 'slow_seconds' => 1 ) );
$entry = t_check( 'response_time' );
t_eq( 'speed: fast enough', $entry['status'], 'ok' );
t_flag( 'home', 'slow' );
t_flag( 'slow_seconds', 2 );
t_check( 'response_time' );
$entry = t_check( 'response_time' );
t_eq( 'speed: slow twice is not yet a problem', array( $entry['status'], $entry['incident'] ), array( 'warning', null ) );
t_run( array( 'pages', 'response_time' ) );
$entry = t_entry( 'response_time' );
t_ok( 'speed: three times is', is_array( $entry['incident'] ) );
t_has( 'speed: with the time in the summary', $entry['summary'], 'seconds to load (limit: 1)' );
t_eq( 'speed: the pages check itself is content', t_entry( 'pages' )['status'], 'ok' );

// --- PHP errors ---------------------------------------------------------------
t_reset();
t_plugin( 'tkwd-fixture-crash', true );
$active = (array) get_option( 'active_plugins' );
t_eq( 'errors: the watchdog stays first when another plugin is activated', $active[0], 'takumi-watchdog/takumi-watchdog.php' );

$response = wp_remote_get( home_url( '/?tkwd_crash=alpha' ), array( 'timeout' => 20 ) );
t_eq( 'errors: the page dies', wp_remote_retrieve_response_code( $response ), 500 );
t_refresh();
$fatals = array_values( TKWatchdog_Fatals::all() );
t_eq( 'errors: the fatal error is written down', count( $fatals ), 1 );
t_has( 'errors: with its message', $fatals[0]['message'], 'tkwd test fatal alpha' );
t_eq( 'errors: the place is not repeated inside the message', false !== strpos( $fatals[0]['message'], 'tkwd-fixture-crash.php' ), false );
t_eq( 'errors: its place', $fatals[0]['file'], 'wp-content/plugins/tkwd-fixture-crash/tkwd-fixture-crash.php' );
t_eq( 'errors: and whose it is', $fatals[0]['source'], array( 'type' => 'plugin', 'slug' => 'tkwd-fixture-crash' ) );
t_eq( 'errors: the alert goes out at once, from the dying request', count( t_mails() ), 1 );
t_eq( 'errors: naming the plugin', t_mail()['subject'], '[Watchdog dev] Problem: PHP fatal error in the plugin TKWD Fixture Crash' );
t_has( 'errors: with file and line', t_mail()['body'], 'in wp-content/plugins/tkwd-fixture-crash/tkwd-fixture-crash.php:' );
t_has( 'errors: and where it happened', t_mail()['body'], 'on a public page' );

wp_remote_get( home_url( '/?tkwd_crash=alpha' ), array( 'timeout' => 20 ) );
t_refresh();
$fatals = array_values( TKWatchdog_Fatals::all() );
t_eq( 'errors: the same error again is counted, not listed twice', array( count( $fatals ), $fatals[0]['count'], count( t_mails() ) ), array( 1, 2, 1 ) );

wp_remote_get( home_url( '/?tkwd_crash_early=1' ), array( 'timeout' => 20 ) );
t_refresh();
t_eq( 'errors: an error while plugins are still loading is caught too', count( TKWatchdog_Fatals::all() ), 2 );
t_eq( 'errors: a second alert within minutes waits', count( t_mails() ), 1 );
tkwd_age( HOUR_IN_SECONDS + 60 );
$entry = t_check( 'php_errors' );
t_eq( 'errors: and goes out with a later run', array( count( t_mails() ), t_mail()['subject'] ), array( 2, '[Watchdog dev] Getting worse: 2 different PHP fatal errors in the last 24 hours' ) );
t_eq( 'errors: a few errors make a warning', $entry['status'], 'warning' );

for ( $i = 0; $i < 5; $i++ ) {
	wp_remote_get( home_url( '/?tkwd_crash=alpha' ), array( 'timeout' => 20 ) );
}
t_refresh();
$entry = t_check( 'php_errors' );
t_eq( 'errors: many within half an hour make it critical', $entry['status'], 'critical' );

tkwd_age( DAY_IN_SECONDS + 60 );
$entry = t_check( 'php_errors' );
t_eq( 'errors: a day without one ends it', array( $entry['status'], $entry['incident'] ), array( 'ok', null ) );
t_plugin( 'tkwd-fixture-crash', false );

// --- Scheduled tasks --------------------------------------------------------------
t_reset();
$entry = t_check( 'cron' );
t_eq( 'cron: recently run', $entry['status'], 'ok' );
TKWatchdog_Store::set_state( array( 'cron_tick' => time() - 5 * HOUR_IN_SECONDS ) );
$entry = t_check( 'cron' );
t_eq( 'cron: a run started by hand proves nothing', array( $entry['status'], $entry['note'] !== '' ), array( 'ok', true ) );
$entry = t_check( 'cron', 'catch-up' );
t_eq( 'cron: the plugin had to start the run itself - once', array( $entry['status'], $entry['incident'] ), array( 'warning', null ) );
$entry = t_check( 'cron', 'catch-up' );
t_ok( 'cron: twice is a problem', is_array( $entry['incident'] ) );
t_eq( 'cron: with the hours in the summary', $entry['summary'], 'WP-Cron has not run for 5 hours' );
t_has( 'cron: and advice about loopback requests', $entry['action'], 'loopback' );

// --- Scheduled posts ---------------------------------------------------------------
t_reset();
$post_id = wp_insert_post(
	array(
		'post_title'  => 'Tomorrow never came',
		'post_status' => 'future',
		'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
	)
);
$entry = t_check( 'scheduled_posts' );
t_eq( 'posts: a post scheduled for tomorrow is fine', $entry['status'], 'ok' );
$past = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
$wpdb->update( $wpdb->posts, array( 'post_date' => $past, 'post_date_gmt' => $past ), array( 'ID' => $post_id ) );
clean_post_cache( $post_id );
$entry = t_check( 'scheduled_posts' );
t_eq( 'posts: one that is an hour late is not', array( $entry['status'], $entry['summary'] ), array( 'warning', '1 scheduled post was not published on time' ) );
t_has( 'posts: the title is in the message', t_mail()['body'], '"Tomorrow never came" - scheduled for' );
wp_delete_post( $post_id, true );
$entry = t_check( 'scheduled_posts' );
t_eq( 'posts: fine again once it is gone', $entry['status'], 'ok' );

// --- Email -----------------------------------------------------------------------------
t_reset();
wp_mail( 'someone@example.com', 'Hello', 'A message from the site.' );
$entry = t_check( 'email' );
t_eq( 'email: accepted', $entry['status'], 'ok' );
t_has( 'email: with the time of the last one', $entry['summary'], 'The last email was accepted on' );
t_flag( 'mail_fail', 1 );
tkwd_age( 120 );
wp_mail( 'someone@example.com', 'Hello', 'A message from the site.' );
$entry = t_check( 'email' );
t_eq( 'email: one failure is a warning', array( $entry['status'], $entry['summary'] ), array( 'warning', 'The site cannot send email' ) );
t_has( 'email: with what the mail system said', $entry['detail'], 'Could not authenticate' );
t_eq( 'email: its own alert cannot be sent and is kept', count( TKWatchdog_Store::outbox() ), 1 );
$entry = t_check( 'email' );
t_eq( 'email: more failures make it critical', $entry['status'], 'critical' );
t_flag( 'mail_fail', null );
wp_mail( 'someone@example.com', 'Hello', 'A message from the site.' );
$entry = t_check( 'email' );
t_eq( 'email: one that goes through ends it', array( $entry['status'], $entry['incident'] ), array( 'ok', null ) );
t_ok( 'email: nothing about the addresses or the content is stored', false === strpos( wp_json_encode( TKWatchdog_Mail::data() ), 'someone@' ) );

// --- Certificate --------------------------------------------------------------------------
t_reset();
$entry = t_check( 'certificate' );
t_has( 'certificate: nothing to watch on a site without HTTPS', $entry['summary'], 'does not use HTTPS' );
t_flag( 'cert_days', 40.5 );
$entry = t_check( 'certificate' );
t_eq( 'certificate: forty days left is fine', array( $entry['status'], false !== strpos( $entry['summary'], '(40 days)' ) ), array( 'ok', true ) );
t_flag( 'cert_days', 10.5 );
$entry = t_check( 'certificate' );
t_eq( 'certificate: ten days left is a warning', $entry['status'], 'warning' );
t_has( 'certificate: with the days in the summary', $entry['summary'], 'expires in 10 days' );
t_flag( 'cert_days', 2.5 );
$entry = t_check( 'certificate' );
t_eq( 'certificate: two days left is critical', $entry['status'], 'critical' );
t_flag( 'cert_days', -1.5 );
$entry = t_check( 'certificate' );
t_has( 'certificate: expired', $entry['summary'], 'The HTTPS certificate expired on' );

// --- Disk -------------------------------------------------------------------------------------
t_reset();
$entry = t_check( 'disk' );
t_eq( 'disk: room enough', $entry['status'], 'ok' );
t_flag( 'disk_free', 600 * MB_IN_BYTES );
$entry = t_check( 'disk' );
t_eq( 'disk: under a gigabyte is a warning', array( $entry['status'], $entry['summary'] ), array( 'warning', 'Only 600 MB of disk space left' ) );
t_flag( 'disk_free', 100 * MB_IN_BYTES );
$entry = t_check( 'disk' );
t_eq( 'disk: under 250 MB is critical', $entry['status'], 'critical' );

// --- Theme -------------------------------------------------------------------------------------
t_reset();
$entry = t_check( 'theme' );
t_eq( 'theme: in place', $entry['status'], 'ok' );
$stylesheet = get_option( 'stylesheet' );
$template   = get_option( 'template' );
update_option( 'stylesheet', 'tkwd-no-such-theme' );
update_option( 'template', 'tkwd-no-such-theme' );
$entry = t_check( 'theme' );
update_option( 'stylesheet', $stylesheet );
update_option( 'template', $template );
t_eq( 'theme: a missing theme is critical', array( $entry['status'], $entry['summary'] ), array( 'critical', 'The active theme (tkwd-no-such-theme) is broken or missing' ) );
$entry = t_check( 'theme' );
t_eq( 'theme: fine again', $entry['status'], 'ok' );

// --- Updates -----------------------------------------------------------------------------------
t_reset();
$real = get_site_transient( 'update_plugins' );
$fake = (object) array(
	'last_checked' => time(),
	'response'     => array(
		'tkwd-fixture-old/tkwd-fixture-old.php' => (object) array(
			'slug'        => 'tkwd-fixture-old',
			'new_version' => '2.0.0',
		),
	),
);
set_site_transient( 'update_plugins', $fake );
$entry = t_check( 'updates' );
t_eq( 'updates: a fresh update is no problem', array( $entry['status'], $entry['summary'] ), array( 'ok', '1 update is waiting, not for long yet.' ) );
tkwd_age( 15 * DAY_IN_SECONDS );
$entry = t_check( 'updates' );
t_eq( 'updates: after more than 14 days it is', array( $entry['status'], $entry['summary'] ), array( 'warning', '1 update has been waiting for more than 14 days' ) );
t_has( 'updates: with name and versions', $entry['detail'], 'Plugin: TKWD Fixture Old 1.0.0 -> 2.0.0 (waiting since' );
$fake->response = array();
set_site_transient( 'update_plugins', $fake );
$entry = t_check( 'updates' );
t_eq( 'updates: installed, so resolved', array( $entry['status'], $entry['summary'] ), array( 'ok', 'Everything is up to date.' ) );
$fake->last_checked = time() - 5 * DAY_IN_SECONDS;
set_site_transient( 'update_plugins', $fake );
$entry = t_check( 'updates' );
t_eq( 'updates: WordPress no longer asking for updates', $entry['summary'], 'WordPress has not checked for updates for 5 days' );
if ( false === $real ) {
	delete_site_transient( 'update_plugins' );
} else {
	set_site_transient( 'update_plugins', $real );
}

// --- Closed and abandoned plugins ----------------------------------------------------------
t_reset();
t_flag( 'dotorg_down', 1 );
$entry = t_check( 'closed_plugins' );
t_eq( 'closed: WordPress.org unreachable is not a finding', array( $entry['status'], $entry['note'] ), array( '', 'WordPress.org could not be reached to ask about the plugins.' ) );
t_flag( 'dotorg_down', null );
$entry = t_check( 'closed_plugins' );
t_eq( 'closed: a closed plugin that is installed but inactive is a warning', array( $entry['status'], $entry['summary'] ), array( 'warning', 'The plugin TKWD Fixture Closed has been closed on WordPress.org' ) );
t_has( 'closed: with date and reason', $entry['detail'], 'TKWD Fixture Closed - closed on 2026-01-30. Reason given: Security Issue (installed, not active)' );
$asked = wp_list_pluck( t_http( 'dotorg' ), 'url' );
sort( $asked );
t_eq( 'closed: every plugin of the test site was looked up, once', $asked, array( 'takumi-watchdog', 'tkwd-fixture-closed', 'tkwd-fixture-crash', 'tkwd-fixture-old' ) );
t_clear();
t_check( 'closed_plugins' );
t_eq( 'closed: the answers are kept, not asked for again', count( t_http( 'dotorg' ) ), 0 );

t_plugin( 'tkwd-fixture-closed', true );
$entry = t_check( 'closed_plugins' );
t_eq( 'closed: active and closed for security is critical', $entry['status'], 'critical' );
t_eq( 'closed: and that is announced', t_mail()['subject'], '[Watchdog dev] Getting worse: The plugin TKWD Fixture Closed has been closed on WordPress.org' );
t_plugin( 'tkwd-fixture-closed', false );

t_plugin( 'tkwd-fixture-old', true );
t_clear();
$entry = t_check( 'abandoned_plugins' );
t_eq( 'abandoned: an active plugin last updated in 2019', array( $entry['status'], $entry['summary'] ), array( 'warning', '1 active plugin has not been updated for more than two years' ) );
t_ok( 'abandoned: recorded as a problem', is_array( $entry['incident'] ) );
t_eq( 'abandoned: but alerts for it are off unless switched on', count( t_mails() ), 0 );
t_plugin( 'tkwd-fixture-old', false );
$entry = t_check( 'abandoned_plugins' );
t_eq( 'abandoned: inactive plugins are not counted', $entry['status'], 'ok' );

// --- WordPress files ------------------------------------------------------------------------------
t_reset();
$entry = t_check( 'core_files' );
t_eq( 'core: untouched files match', $entry['status'], 'ok' );
t_has( 'core: with the count', $entry['summary'], 'files match WordPress ' . wp_get_wp_version() );
$victim = ABSPATH . 'wp-admin/credits.php';
$before = file_get_contents( $victim );
file_put_contents( $victim, $before . "\n// tkwd: one line too many\n" );
file_put_contents( ABSPATH . 'wp-includes/tkwd-extra.php', "<?php // tkwd: not part of WordPress\n" );
$entry = t_check( 'core_files' );
file_put_contents( $victim, $before );
unlink( ABSPATH . 'wp-includes/tkwd-extra.php' );
t_eq( 'core: an edited file and an added one are found', array( $entry['status'], $entry['summary'] ), array( 'warning', '2 files of WordPress itself are not the originals' ) );
t_has( 'core: the edited file is named', $entry['detail'], 'Changed: wp-admin/credits.php' );
t_has( 'core: the added file is named', $entry['detail'], 'Not part of WordPress: wp-includes/tkwd-extra.php' );
$entry = t_check( 'core_files' );
t_eq( 'core: fine again after putting them back', $entry['status'], 'ok' );

// --- Uploads folder -----------------------------------------------------------------------------------
t_reset();
$uploads = wp_upload_dir();
wp_mkdir_p( $uploads['basedir'] . '/2026/12' );
file_put_contents( $uploads['basedir'] . '/index.php', "<?php // Silence is golden.\n" );
file_put_contents( $uploads['basedir'] . '/2026/12/photo.jpg', 'not really a photo' );
$entry = t_check( 'uploads_php' );
t_eq( 'uploads: images and a one-line index.php are fine', array( $entry['status'], $entry['summary'] ), array( 'ok', 'No PHP file in the uploads folder.' ) );
// The placeholders plugins really leave behind: a header and nothing else, a guard, an empty file.
wp_mkdir_p( $uploads['basedir'] . '/tkwd-logs' );
wp_mkdir_p( $uploads['basedir'] . '/tkwd-cache' );
wp_mkdir_p( $uploads['basedir'] . '/tkwd-empty' );
file_put_contents( $uploads['basedir'] . '/tkwd-logs/index.php', "<?php\nheader( \$_SERVER['SERVER_PROTOCOL'] . ' 404 Not Found' );\nheader( 'Status: 404 Not Found' );\n" );
file_put_contents( $uploads['basedir'] . '/tkwd-cache/index.php', "<?php\n/**\n * Nothing to see here.\n */\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n" );
file_put_contents( $uploads['basedir'] . '/tkwd-empty/index.php', '' );
$entry = t_check( 'uploads_php' );
t_eq( 'uploads: an index.php that only sends a header, stops, or is empty is a placeholder too', array( $entry['status'], $entry['summary'] ), array( 'ok', 'No PHP file in the uploads folder.' ) );
// A file that small can still run whatever it is sent.
$tkwd_small = array(
	'runs what is posted to it'             => "<?php @eval(\$_POST['x']);",
	'includes another file after a comment' => "<?php // Silence is golden.\ninclude \$_SERVER['DOCUMENT_ROOT'] . '/x.jpg';\n",
	'builds a function name from pieces'    => "<?php \$f = 'sys' . 'tem'; \$f( 'id' );",
	'calls a function named by the request' => "<?php \$_SERVER['HTTP_A']( \$_SERVER['HTTP_B'] );",
	'calls a text value as a function'      => "<?php header( 'X: 1' ); 'system'( 'id' );",
	'prints something'                      => "<?php echo 'tkwd';",
);
foreach ( $tkwd_small as $tkwd_what => $tkwd_code ) {
	file_put_contents( $uploads['basedir'] . '/tkwd-logs/index.php', $tkwd_code );
	$entry = t_check( 'uploads_php' );
	t_eq( 'uploads: a small index.php is reported when it ' . $tkwd_what, array( $entry['status'], $entry['summary'] ), array( 'warning', '1 PHP file found in the uploads folder' ) );
}
t_has( 'uploads: and it is named', $entry['detail'], 'tkwd-logs/index.php' );
foreach ( array( 'tkwd-logs', 'tkwd-cache', 'tkwd-empty' ) as $tkwd_folder ) {
	unlink( $uploads['basedir'] . '/' . $tkwd_folder . '/index.php' );
	rmdir( $uploads['basedir'] . '/' . $tkwd_folder );
}
file_put_contents( $uploads['basedir'] . '/2026/12/photo.PHP', "<?php echo 'tkwd';\n" );
file_put_contents( $uploads['basedir'] . '/shell.phtml', "<?php echo 'tkwd';\n" );
$entry = t_check( 'uploads_php' );
t_eq( 'uploads: PHP files are found, whatever the spelling', array( $entry['status'], $entry['summary'] ), array( 'warning', '2 PHP files found in the uploads folder' ) );
t_has( 'uploads: with their paths', $entry['detail'], '2026/12/photo.PHP' );
add_filter(
	'tkwatchdog_uploads_php_ignore',
	static function () {
		return array( '2026/' );
	}
);
$entry = t_check( 'uploads_php' );
t_eq( 'uploads: a folder can be declared fine', $entry['summary'], '1 PHP file found in the uploads folder' );
unlink( $uploads['basedir'] . '/2026/12/photo.PHP' );
unlink( $uploads['basedir'] . '/shell.phtml' );
unlink( $uploads['basedir'] . '/index.php' );
$entry = t_check( 'uploads_php' );
t_eq( 'uploads: fine again', $entry['status'], 'ok' );

// --- Search engines ----------------------------------------------------------------------------------------
t_reset();
update_option( 'blog_public', '0' );
$entry = t_check( 'search_visibility' );
update_option( 'blog_public', '1' );
t_eq( 'search: asking search engines to stay away', array( $entry['status'], $entry['summary'] ), array( 'warning', 'The site asks search engines not to list it' ) );
$entry = t_check( 'search_visibility' );
t_eq( 'search: fine again', $entry['status'], 'ok' );

// --- Site Health ----------------------------------------------------------------------------------------------
t_reset();
wp_clear_scheduled_hook( 'wp_site_health_scheduled_check' );
$entry = t_check( 'site_health' );
t_eq( 'health: nothing known yet', array( $entry['status'], $entry['note'] ), array( '', 'Waiting for WordPress to finish its own tests. They run in the background.' ) );
t_ok( 'health: WordPress is asked to run its tests soon', wp_next_scheduled( 'wp_site_health_scheduled_check' ) <= time() + 60 );
do_action( 'wp_site_health_scheduled_check' );
$entry = t_check( 'site_health' );
t_eq( 'health: no critical issue', $entry['status'], 'ok' );
t_flag( 'health_fake', 1 );
do_action( 'wp_site_health_scheduled_check' );
$entry = t_check( 'site_health' );
t_eq( 'health: a critical issue is passed on', array( $entry['status'], $entry['summary'] ), array( 'warning', 'Site Health: The flux capacitor is missing' ) );
t_has( 'health: with its explanation, without the HTML', $entry['detail'], 'Without a flux capacitor the site cannot travel through time.' );
t_flag( 'health_fake', null );
do_action( 'wp_site_health_scheduled_check' );
$entry = t_check( 'site_health' );
t_eq( 'health: gone when WordPress no longer reports it', array( $entry['status'], $entry['incident'] ), array( 'ok', null ) );
// A plugin or the host applies the updates instead of WordPress. Site Health calls that critical.
t_flag( 'updates_managed', 1 );
do_action( 'wp_site_health_scheduled_check' );
$saved = get_option( 'tkwatchdog_site_health' );
t_ok( 'health: WordPress calls it critical when something else applies the updates', isset( $saved['critical']['plugin_theme_auto_updates'] ) );
$entry = t_check( 'site_health' );
t_eq( 'health: that is a choice and not a fault, so it is left out', array( $entry['status'], $entry['incident'] ), array( 'ok', null ) );
t_flag( 'updates_managed', null );
do_action( 'wp_site_health_scheduled_check' );

t_reset();
