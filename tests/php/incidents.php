<?php
/**
 * When is a message sent, and when not? Uses two checks whose result the
 * test dictates.
 */
require __DIR__ . '/lib.php';

class T_Fake_Check extends TKWatchdog_Check {
	public $name;
	public $confirm = 1;
	public $recover = 1;
	public $announce = true;
	public $result;

	public function __construct( $name ) {
		$this->name = $name;
		$this->good();
	}
	public function id() {
		return $this->name;
	}
	public function label() {
		return 'Fake ' . $this->name;
	}
	public function description() {
		return 'A check for the tests.';
	}
	public function interval() {
		return 300;
	}
	public function confirm() {
		return $this->confirm;
	}
	public function recover() {
		return $this->recover;
	}
	public function announces_new_items() {
		return $this->announce;
	}
	public function run() {
		if ( 'throw' === $this->result ) {
			throw new RuntimeException( 'kaboom' );
		}
		return $this->result;
	}
	public function good() {
		$this->result = $this->ok( 'All is well with ' . $this->name . '.' );
	}
	public function bad( $status, array $items = array( 'x' ) ) {
		$this->result = $this->problem( $status, 'The ' . $this->name . ' is on fire', 'Smoke was seen.', 'Fetch water.', $items );
	}
	public function dunno() {
		$this->result = $this->unknown( 'Could not look.' );
	}
}

$one = new T_Fake_Check( 'one' );
$two = new T_Fake_Check( 'two' );
add_filter(
	'tkwatchdog_checks',
	static function ( $list ) use ( $one, $two ) {
		$list[] = $one;
		$list[] = $two;
		return $list;
	}
);

$both = array( 'one', 'two' );

// --- A problem starts, gets worse, is brought up again, ends ----------------
t_reset();

t_run( $both );
t_eq( 'all well: no message', count( t_mails() ), 0 );
t_eq( 'all well: the result is kept', t_entry( 'one' )['summary'], 'All is well with one.' );

$one->bad( 'warning' );
$result = t_run( $both );
$mail   = t_mail();
t_eq( 'a problem starts: one message', count( t_mails() ), 1 );
t_eq( 'it goes to the administration address', $mail['to'], array( 'admin@example.com' ) );
t_eq( 'the subject says what is wrong', $mail['subject'], '[Watchdog dev] Problem: The one is on fire' );
t_has( 'the body has the severity', $mail['body'], '[WARNING] The one is on fire' );
t_has( 'the body says since when', $mail['body'], 'Since: ' );
t_has( 'the body has the detail', $mail['body'], 'Smoke was seen.' );
t_has( 'the body says what to do', $mail['body'], 'What to do: Fetch water.' );
t_has( 'the body links to the screen', $mail['body'], 'options-general.php?page=takumi-watchdog' );
t_eq( 'the run reports the message', $result['new'], 1 );
t_eq( 'the open problem is counted', array( t_state( 'critical' ), t_state( 'warning' ) ), array( 0, 1 ) );
t_ok( 'the problem is open', is_array( t_entry( 'one' )['incident'] ) );
t_eq( 'the history has it', end( TKWatchdog_Store::recent_log() )['type'], 'opened' );

t_run( $both );
t_run( $both );
t_eq( 'it stays: no second message', count( t_mails() ), 1 );

$one->bad( 'critical' );
t_run( $both );
t_eq( 'it gets worse: a message', count( t_mails() ), 2 );
t_eq( 'the subject says so', t_mail()['subject'], '[Watchdog dev] Getting worse: The one is on fire' );
t_has( 'the body says so', t_mail()['body'], "GOT WORSE\n" );
t_eq( 'it is counted as critical', array( t_state( 'critical' ), t_state( 'warning' ) ), array( 1, 0 ) );

$one->bad( 'warning' );
t_run( $both );
$one->bad( 'critical' );
t_run( $both );
t_eq( 'down to warning and up again: nothing new to say', count( t_mails() ), 2 );

tkwd_age( 6 * DAY_IN_SECONDS );
t_run( $both );
t_eq( 'six days later: still quiet', count( t_mails() ), 2 );
tkwd_age( DAY_IN_SECONDS + 60 );
t_run( $both );
t_eq( 'after seven days: a reminder', count( t_mails() ), 3 );
t_eq( 'the subject of the reminder', t_mail()['subject'], '[Watchdog dev] Still open: The one is on fire' );
t_run( $both );
t_eq( 'the reminder is not repeated at once', count( t_mails() ), 3 );

$one->good();
t_run( $both );
t_eq( 'it ends: a message', count( t_mails() ), 4 );
t_eq( 'the subject says resolved', t_mail()['subject'], '[Watchdog dev] Resolved: The one is on fire' );
t_has( 'the body says what is found now', t_mail()['body'], 'Now: All is well with one.' );
t_eq( 'nothing is open', array( t_state( 'critical' ), t_state( 'warning' ), t_entry( 'one' )['incident'] ), array( 0, 0, null ) );
t_run( $both );
t_eq( 'resolved is said once', count( t_mails() ), 4 );

// --- New items in an open problem -------------------------------------------
t_reset();
$one->bad( 'warning', array( 'a' ) );
t_run( $both );
$one->bad( 'warning', array( 'a', 'b' ) );
t_run( $both );
t_eq( 'something joins within the hour: no message yet', count( t_mails() ), 1 );
tkwd_age( HOUR_IN_SECONDS + 60 );
t_run( $both );
t_eq( 'an hour later it is reported', count( t_mails() ), 2 );
t_run( $both );
t_eq( 'and only once', count( t_mails() ), 2 );

$one->announce = false;
$one->bad( 'warning', array( 'a', 'b', 'c' ) );
tkwd_age( HOUR_IN_SECONDS + 60 );
t_run( $both );
t_eq( 'a check whose list grows by itself does not report additions', count( t_mails() ), 2 );
$one->announce = true;
$one->good();
t_run( $both );

// --- Confirm and recover -------------------------------------------------------
t_reset();
$one->confirm = 2;
$one->recover = 2;
$one->bad( 'critical' );
t_run( $both );
t_eq( 'needs two failures: nothing after the first', array( count( t_mails() ), t_entry( 'one' )['incident'], t_state( 'critical' ) ), array( 0, null, 0 ) );
t_eq( 'the first failure is remembered', t_entry( 'one' )['streak'], 1 );
$first = t_entry( 'one' )['first_bad'];
tkwd_age( 300 );
t_run( $both );
t_eq( 'a message after the second', count( t_mails() ), 1 );
t_eq( 'the problem dates from the first failure', t_entry( 'one' )['incident']['since'], $first - 300 );

$one->good();
t_run( $both );
t_ok( 'needs two passes: still open after the first', is_array( t_entry( 'one' )['incident'] ) );
$one->bad( 'critical' );
t_run( $both );
$one->good();
t_run( $both );
t_ok( 'a failure in between starts the count again', is_array( t_entry( 'one' )['incident'] ) );
t_run( $both );
t_eq( 'resolved after two passes in a row', array( t_entry( 'one' )['incident'], count( t_mails() ) ), array( null, 2 ) );

$one->bad( 'warning' );
t_run( $both );
$one->good();
t_run( $both );
t_eq( 'a single failure that goes away is never mentioned', array( count( t_mails() ), t_entry( 'one' )['streak'] ), array( 2, 0 ) );
$one->confirm = 1;
$one->recover = 1;

// --- Unknown, and a check that breaks ---------------------------------------------
t_reset();
$one->bad( 'warning' );
t_run( $both );
$one->dunno();
t_run( $both );
$entry = t_entry( 'one' );
t_eq( 'could not be checked: the problem stays as it was', array( $entry['status'], is_array( $entry['incident'] ), $entry['note'] ), array( 'warning', true, 'Could not look.' ) );
t_eq( 'and nothing is sent', count( t_mails() ), 1 );
$one->result = 'throw';
t_run( $both );
t_has( 'a check that throws is noted, not fatal', t_entry( 'one' )['note'], 'The check itself failed: kaboom' );
$one->good();
t_run( $both );
t_eq( 'after it passes the note is gone', t_entry( 'one' )['note'], '' );

// --- Alerts switched off for a check -----------------------------------------------
t_reset();
t_settings( array( 'muted' => array( 'one' ) ) );
$one->bad( 'critical' );
t_run( $both );
t_eq( 'alerts off: nothing sent', count( t_mails() ), 0 );
t_ok( 'but the problem is recorded', is_array( t_entry( 'one' )['incident'] ) );
t_eq( 'and not counted', t_state( 'critical' ), 0 );
t_settings( array( 'muted' => array() ) );
t_run( $both );
t_eq( 'alerts switched on while it is open: it is reported', count( t_mails() ), 1 );
t_eq( 'as a new problem', t_mail()['subject'], '[Watchdog dev] Problem: The one is on fire' );
t_eq( 'and counted', t_state( 'critical' ), 1 );
t_settings( array( 'muted' => array( 'one' ) ) );
$one->good();
t_run( $both );
t_eq( 'alerts off again: its end is not announced', count( t_mails() ), 1 );

// --- "Resolved" messages switched off ------------------------------------------------
t_reset();
t_settings( array( 'notify_resolved' => false ) );
$one->bad( 'warning' );
t_run( $both );
$one->good();
t_run( $both );
t_eq( 'no message when it ends, if not wanted', count( t_mails() ), 1 );
t_eq( 'the history still has it', end( TKWatchdog_Store::recent_log() )['type'], 'resolved' );

// --- Reminders switched off --------------------------------------------------------------
t_reset();
t_settings( array( 'reminder_days' => 0 ) );
$one->bad( 'warning' );
t_run( $both );
tkwd_age( 40 * DAY_IN_SECONDS );
t_run( $both );
t_eq( 'no reminder when set to 0', count( t_mails() ), 1 );
$one->good();
t_run( $both );

// --- Several things in one run -------------------------------------------------------------
t_reset();
t_settings( array( 'recipients' => array( 'a@example.com', 'b@example.com' ) ) );
$one->bad( 'warning' );
$two->bad( 'critical' );
t_run( $both );
t_eq( 'two problems in one run: one message', count( t_mails() ), 1 );
t_eq( 'to everybody listed', t_mail()['to'], array( 'a@example.com', 'b@example.com' ) );
t_eq( 'with a subject that counts', t_mail()['subject'], '[Watchdog dev] 2 problems need attention' );
t_has( 'and both in the body', t_mail()['body'], '[CRITICAL] The two is on fire' );
t_has( 'and both in the body (2)', t_mail()['body'], '[WARNING] The one is on fire' );

tkwd_age( 3 * DAY_IN_SECONDS );
$two->good();
t_run( $both );
t_eq( 'one of them ends', t_mail()['subject'], '[Watchdog dev] Resolved: The two is on fire' );
t_has( 'the message lists what is still open', t_mail()['body'], "OPEN PROBLEMS\n" );
t_has( 'the message lists what is still open (2)', t_mail()['body'], '- [WARNING] The one is on fire (since ' );
tkwd_age( 5 * DAY_IN_SECONDS );
t_run( $both );
t_eq( 'being listed there counts as a reminder', count( t_mails() ), 2 );
tkwd_age( 2 * DAY_IN_SECONDS + 60 );
t_run( $both );
t_eq( 'the next reminder comes seven days after that', t_mail()['subject'], '[Watchdog dev] Still open: The one is on fire' );
$one->good();
t_run( $both );

// --- Only one run at a time --------------------------------------------------------------------
t_reset();
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
WP_Upgrader::create_lock( 'tkwatchdog', 300 );
t_eq( 'a second run while one is in progress does nothing', t_run( $both ), null );
WP_Upgrader::release_lock( 'tkwatchdog' );
t_ok( 'and runs again afterwards', is_array( t_run( $both ) ) );

// --- Due times -----------------------------------------------------------------------------------
t_reset();
t_run( $both );
$due = t_entry( 'one' )['due'];
t_ok( 'the next turn is one interval away', abs( $due - time() - 300 ) < 5, (string) ( $due - time() ) );
$one->dunno();
t_run( $both );
t_ok( 'after "could not check" it is the same or sooner', t_entry( 'one' )['due'] <= time() + 300 );
$one->good();

// --- The webhook -----------------------------------------------------------------------------------
t_reset();
t_settings( array( 'webhook_url' => 'https://example.com/tkwd-hook' ) );
$one->bad( 'critical' );
$result = t_run( $both );
$hooks  = t_http( 'hook' );
t_eq( 'the webhook gets the alert too', count( $hooks ), 1 );
$json = json_decode( $hooks[0]['body'], true );
t_eq( 'as a POST with JSON', array( $hooks[0]['method'], $hooks[0]['type'] ), array( 'POST', 'application/json; charset=utf-8' ) );
t_has( 'with a text for chats', $json['text'], '[Watchdog dev] Problem: The one is on fire' );
t_has( 'that says what to do', $json['text'], 'What to do: Fetch water.' );
t_eq( 'and details for programs', array( $json['status'], $json['problems'][0]['check'], $json['problems'][0]['status'] ), array( 'critical', 'one', 'critical' ) );
t_eq( 'the run reports both channels', $result['sent'], array( 'email' => true, 'webhook' => true ) );

t_clear();
t_settings( array( 'webhook_url' => 'https://discord.com/api/webhooks/1/tkwd-test' ) );
$one->good();
t_run( $both );
$json = json_decode( t_http( 'hook' )[0]['body'], true );
t_eq( 'Discord gets "content" and nothing else', array_keys( $json ), array( 'content' ) );
t_has( 'with the news', $json['content'], 'Resolved: The one is on fire' );

t_clear();
t_settings( array( 'webhook_url' => 'https://hooks.slack.com/services/T0/B0/tkwd-test' ) );
$one->bad( 'warning' );
t_run( $both );
t_eq( 'Slack gets "text" and nothing else', array_keys( json_decode( t_http( 'hook' )[0]['body'], true ) ), array( 'text' ) );

t_clear();
t_settings(
	array(
		'webhook_url'    => 'https://example.com/tkwd-hook-ntfy',
		'webhook_format' => 'text',
	)
);
$one->good();
t_run( $both );
$hook = t_http( 'hook' )[0];
t_eq( 'plain text when asked for', $hook['type'], 'text/plain; charset=utf-8' );
t_has( 'with the news as the body', $hook['body'], '[Watchdog dev] Resolved: The one is on fire' );

t_clear();
t_flag( 'hook_code', 500 );
$one->bad( 'warning' );
$result = t_run( $both );
t_has( 'a webhook that refuses is reported', (string) $result['sent']['webhook'], 'HTTP 500' );
t_has( 'and remembered for the screen', t_state( 'hook_error' ), 'HTTP 500' );
t_flag( 'hook_code', null );
$one->good();
t_run( $both );
t_eq( 'and forgotten once it works again', t_state( 'hook_error' ), '' );

// --- Email that cannot be sent is kept ----------------------------------------------------------------
t_reset();
t_flag( 'mail_fail', 1 );
$one->bad( 'critical' );
$result = t_run( $both );
t_eq( 'email is down: nothing arrives', count( t_mails() ), 0 );
t_has( 'the run knows why', (string) $result['sent']['email'], 'Could not authenticate' );
t_eq( 'the message is kept', count( TKWatchdog_Store::outbox() ), 1 );
TKWatchdog_Notifier::retry();
t_eq( 'still down: still kept', array( count( t_mails() ), count( TKWatchdog_Store::outbox() ) ), array( 0, 1 ) );
t_flag( 'mail_fail', null );
tkwd_age( 3600 );
TKWatchdog_Notifier::retry();
t_eq( 'email works again: it is sent', array( count( t_mails() ), count( TKWatchdog_Store::outbox() ) ), array( 1, 0 ) );
t_has( 'with the original content', t_mail()['body'], '[CRITICAL] The one is on fire' );
t_has( 'and a note that it is late', t_mail()['body'], 'It could not be sent then' );

t_flag( 'mail_fail', 1 );
$one->good();
t_run( $both );
tkwd_age( 3 * DAY_IN_SECONDS );
t_flag( 'mail_fail', null );
TKWatchdog_Notifier::retry();
t_eq( 'a message older than two days is dropped, not sent late', array( count( t_mails() ), count( TKWatchdog_Store::outbox() ) ), array( 1, 0 ) );

// --- The test alert ------------------------------------------------------------------------------------------
t_reset();
t_settings( array( 'webhook_url' => 'https://example.com/tkwd-hook' ) );
$result = TKWatchdog_Notifier::test();
t_eq( 'the test alert goes out both ways', $result, array( 'email' => true, 'webhook' => true ) );
t_eq( 'with a subject that says test', t_mail()['subject'], '[Watchdog dev] Test alert from Takumi Watchdog' );
t_has( 'and a body that says nothing is wrong', t_mail()['body'], 'Nothing is wrong.' );
t_flag( 'mail_fail', 1 );
$result = TKWatchdog_Notifier::test();
t_has( 'a failing test alert says why', (string) $result['email'], 'Could not authenticate' );
t_eq( 'and is not kept for later', count( TKWatchdog_Store::outbox() ), 0 );

t_reset();
