<?php
/**
 * Settings > Takumi Watchdog.
 *
 * One screen: what is wrong now, what every check found, what happened
 * lately, and the settings.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Admin {

	const SLUG = 'takumi-watchdog';
	const REPO = 'https://github.com/moriyama-dev/takumi-watchdog';

	const RESULT = 'tkwatchdog_result_';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . TKWATCHDOG_BASENAME, array( __CLASS__, 'action_links' ) );
		add_action( 'admin_post_tkwatchdog_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_tkwatchdog_check', array( __CLASS__, 'handle_check' ) );
		add_action( 'admin_post_tkwatchdog_test', array( __CLASS__, 'handle_test' ) );
	}

	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'options-general.php' ) );
	}

	public static function menu() {
		add_options_page(
			__( 'Takumi Watchdog', 'takumi-watchdog' ),
			__( 'Takumi Watchdog', 'takumi-watchdog' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'takumi-watchdog' ) . '</a>' );
		return $links;
	}

	public static function assets( $hook ) {
		if ( 'settings_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'tkwatchdog-admin', TKWATCHDOG_PLUGIN_URL . 'admin/css/admin.css', array(), TKWATCHDOG_VERSION );
	}

	// ------------------------------------------------------------------
	// Handlers.
	// ------------------------------------------------------------------

	private static function require_capability() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'takumi-watchdog' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * @param string     $notice Which message to show after the redirect.
	 * @param array|null $result Details for that message.
	 */
	private static function back( $notice, $result = null ) {
		if ( null !== $result ) {
			set_transient( self::RESULT . get_current_user_id(), $result, MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( self::url( array( 'notice' => $notice ) ) );
		exit;
	}

	public static function handle_save() {
		self::require_capability();
		check_admin_referer( 'tkwatchdog_save' );

		$input = array();
		foreach ( array( 'recipients', 'webhook_url', 'webhook_format', 'heartbeat_url', 'pages' ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				// Each field is validated for what it is in TKWatchdog_Settings::sanitize().
				$input[ $key ] = 'recipients' === $key || 'pages' === $key
					? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) )
					: sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}
		foreach ( array( 'reminder_days', 'slow_seconds', 'update_days' ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				$input[ $key ] = absint( wp_unslash( $_POST[ $key ] ) );
			}
		}
		foreach ( array( 'notify_resolved', 'heartbeat_pause', 'new_key' ) as $key ) {
			$input[ $key ] = ! empty( $_POST[ $key ] );
		}
		foreach ( array( 'shown', 'alert' ) as $key ) {
			$input[ $key ] = isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] )
				? array_map( 'sanitize_key', wp_unslash( $_POST[ $key ] ) )
				: array();
		}

		$rejected = TKWatchdog_Settings::save( $input );
		self::back( $rejected ? 'rejected' : 'saved', $rejected ? array( 'rejected' => $rejected ) : null );
	}

	public static function handle_check() {
		self::require_capability();
		check_admin_referer( 'tkwatchdog_check' );
		$result = TKWatchdog_Runner::run( null, 'manual', true );
		if ( null === $result ) {
			self::back( 'busy' );
		}
		self::back( 'checked', $result );
	}

	public static function handle_test() {
		self::require_capability();
		check_admin_referer( 'tkwatchdog_test' );
		self::back( 'tested', TKWatchdog_Notifier::test() );
	}

	// ------------------------------------------------------------------
	// The screen.
	// ------------------------------------------------------------------

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = TKWatchdog_Settings::all();
		$state    = TKWatchdog_Store::state();
		$checks   = TKWatchdog_Checks::all();
		$entries  = TKWatchdog_Store::checks();

		echo '<div class="wrap tkwatchdog">';
		echo '<h1>' . esc_html__( 'Takumi Watchdog', 'takumi-watchdog' ) . '</h1>';

		self::render_notice();
		self::render_status( $state, $checks, $entries );
		self::render_checks( $checks, $entries );
		self::render_history();
		self::render_settings( $settings, $state, $checks );
		self::render_feedback();

		echo '</div>';
	}

	private static function render_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only selects which message to show.
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		if ( '' === $notice ) {
			return;
		}
		$result = get_transient( self::RESULT . get_current_user_id() );
		delete_transient( self::RESULT . get_current_user_id() );
		$result = is_array( $result ) ? $result : array();

		$kind  = 'success';
		$lines = array();

		switch ( $notice ) {
			case 'saved':
				$lines[] = __( 'Settings saved.', 'takumi-watchdog' );
				break;

			case 'rejected':
				$kind   = 'warning';
				$names  = array(
					'recipients'    => __( 'one of the email addresses', 'takumi-watchdog' ),
					'webhook_url'   => __( 'the webhook address', 'takumi-watchdog' ),
					'heartbeat_url' => __( 'the heartbeat address', 'takumi-watchdog' ),
					'pages'         => __( 'one of the pages to check', 'takumi-watchdog' ),
				);
				$wrong  = array_intersect_key( $names, array_flip( isset( $result['rejected'] ) ? (array) $result['rejected'] : array() ) );
				$lines[] = $wrong
					? sprintf(
						/* translators: %s: list of settings */
						__( 'Settings saved, except for something that did not look right: %s. The previous value was kept.', 'takumi-watchdog' ),
						implode( ', ', $wrong )
					)
					: __( 'Settings saved, except for a value that did not look right.', 'takumi-watchdog' );
				break;

			case 'busy':
				$kind    = 'warning';
				$lines[] = __( 'The checks are running right now, started by the schedule. Reload this page in a moment.', 'takumi-watchdog' );
				break;

			case 'checked':
				$ran     = isset( $result['ran'] ) ? count( (array) $result['ran'] ) : 0;
				$left    = isset( $result['left'] ) ? count( (array) $result['left'] ) : 0;
				$lines[] = $left
					? sprintf(
						/* translators: 1: number of checks carried out, 2: number of checks left for later */
						__( '%1$d checks carried out. %2$d are left for the next run, to keep this one short.', 'takumi-watchdog' ),
						$ran, $left
					)
					: sprintf(
						/* translators: %d: number of checks */
						_n( '%d check carried out.', '%d checks carried out.', $ran, 'takumi-watchdog' ),
						$ran
					);
				if ( ! empty( $result['sent'] ) ) {
					$lines[] = __( 'What was found has been sent as an alert.', 'takumi-watchdog' );
				}
				break;

			case 'tested':
				$email = array_key_exists( 'email', $result ) ? $result['email'] : null;
				$hook  = array_key_exists( 'webhook', $result ) ? $result['webhook'] : null;
				if ( true === $email ) {
					/* translators: %s: list of email addresses */
					$lines[] = sprintf( __( 'Test email handed to the mail system for %s. Look in the inbox - and in the spam folder.', 'takumi-watchdog' ), implode( ', ', TKWatchdog_Settings::recipients() ) );
				} elseif ( null !== $email ) {
					$kind = 'error';
					/* translators: %s: error message */
					$lines[] = sprintf( __( 'The test email could not be sent: %s', 'takumi-watchdog' ), (string) $email );
				}
				if ( true === $hook ) {
					$lines[] = __( 'Test message delivered to the webhook.', 'takumi-watchdog' );
				} elseif ( null !== $hook ) {
					$kind = 'error';
					/* translators: %s: error message */
					$lines[] = sprintf( __( 'The webhook did not take the test message: %s', 'takumi-watchdog' ), (string) $hook );
				}
				break;
		}

		if ( ! $lines ) {
			return;
		}
		echo '<div class="notice notice-' . esc_attr( $kind ) . ' is-dismissible"><p>' . esc_html( implode( ' ', $lines ) ) . '</p></div>';
	}

	private static function when( $timestamp ) {
		return $timestamp ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp ) : '';
	}

	/**
	 * How long ago, in this plugin's own words.
	 *
	 * human_time_diff() answers in the language of the site. On a site whose
	 * language this plugin has no translation for, that gave half-translated
	 * lines such as "3分 ago".
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	private static function ago( $timestamp ) {
		$seconds = max( 0, time() - (int) $timestamp );

		if ( $seconds < MINUTE_IN_SECONDS ) {
			return __( 'just now', 'takumi-watchdog' );
		}
		if ( $seconds < HOUR_IN_SECONDS ) {
			$count = max( 1, (int) round( $seconds / MINUTE_IN_SECONDS ) );
			/* translators: %d: number of minutes */
			return sprintf( _n( '%d minute ago', '%d minutes ago', $count, 'takumi-watchdog' ), $count );
		}
		if ( $seconds < DAY_IN_SECONDS ) {
			$count = max( 1, (int) round( $seconds / HOUR_IN_SECONDS ) );
			/* translators: %d: number of hours */
			return sprintf( _n( '%d hour ago', '%d hours ago', $count, 'takumi-watchdog' ), $count );
		}
		$count = max( 1, (int) round( $seconds / DAY_IN_SECONDS ) );
		/* translators: %d: number of days */
		return sprintf( _n( '%d day ago', '%d days ago', $count, 'takumi-watchdog' ), $count );
	}

	/**
	 * @param array              $state   State.
	 * @param TKWatchdog_Check[] $checks  Checks.
	 * @param array[]            $entries What is remembered about them.
	 */
	private static function render_status( array $state, array $checks, array $entries ) {
		$critical = 0;
		$warning  = 0;
		$quiet    = 0;
		foreach ( $entries as $id => $entry ) {
			if ( ! isset( $checks[ $id ] ) || ! $entry['incident'] ) {
				continue;
			}
			if ( TKWatchdog_Settings::muted( $id ) ) {
				++$quiet;
			} elseif ( TKWatchdog_Check::CRITICAL === $entry['incident']['status'] ) {
				++$critical;
			} else {
				++$warning;
			}
		}

		if ( $critical ) {
			$class = 'critical';
			$total = $critical + $warning;
			/* translators: %d: number of problems */
			$text = sprintf( _n( '%d problem needs attention now', '%d problems need attention now', $total, 'takumi-watchdog' ), $total );
		} elseif ( $warning ) {
			$class = 'warning';
			/* translators: %d: number of problems */
			$text = sprintf( _n( '%d problem to look at', '%d problems to look at', $warning, 'takumi-watchdog' ), $warning );
		} elseif ( ! $entries ) {
			$class = 'unknown';
			$text  = __( 'The first checks are about to run', 'takumi-watchdog' );
		} else {
			$class = 'ok';
			$text  = __( 'No problem found', 'takumi-watchdog' );
		}

		echo '<div class="tkwatchdog-card">';
		echo '<p class="tkwatchdog-headline tkwatchdog-is-' . esc_attr( $class ) . '"><span class="tkwatchdog-dot" aria-hidden="true"></span>' . esc_html( $text ) . '</p>';

		$facts = array();
		if ( $state['tick'] && '' !== $state['source'] ) {
			$sources = array(
				'cron'     => __( 'started by WP-Cron', 'takumi-watchdog' ),
				'catch-up' => __( 'started by the plugin itself, because WP-Cron did not', 'takumi-watchdog' ),
				'inline'   => __( 'a short run at the end of a visit, because nothing else worked', 'takumi-watchdog' ),
				'manual'   => __( 'started by hand', 'takumi-watchdog' ),
				'cli'      => __( 'started from the command line', 'takumi-watchdog' ),
			);
			$how     = isset( $sources[ $state['source'] ] ) ? ' - ' . $sources[ $state['source'] ] : '';
			$facts[ __( 'Last run', 'takumi-watchdog' ) ] = self::when( $state['tick'] ) . ' (' . self::ago( $state['tick'] ) . ')' . $how;
		} else {
			$facts[ __( 'Last run', 'takumi-watchdog' ) ] = __( 'Not yet. The first one starts within a few minutes.', 'takumi-watchdog' );
		}
		$facts[ __( 'Alerts go to', 'takumi-watchdog' ) ] = implode( ', ', TKWatchdog_Settings::recipients() )
			. ( '' !== TKWatchdog_Settings::get( 'webhook_url' ) ? ' + ' . __( 'webhook', 'takumi-watchdog' ) : '' );
		if ( $quiet ) {
			$facts[ __( 'Not counted', 'takumi-watchdog' ) ] = sprintf(
				/* translators: %d: number of problems */
				_n( '%d finding of a check whose alerts are switched off', '%d findings of checks whose alerts are switched off', $quiet, 'takumi-watchdog' ),
				$quiet
			);
		}
		$waiting = count( TKWatchdog_Store::outbox() );
		if ( $waiting ) {
			$facts[ __( 'Waiting', 'takumi-watchdog' ) ] = sprintf(
				/* translators: %d: number of emails */
				_n( '%d alert could not be emailed and will be tried again', '%d alerts could not be emailed and will be tried again', $waiting, 'takumi-watchdog' ),
				$waiting
			);
		}
		if ( '' !== $state['hook_error'] ) {
			$facts[ __( 'Webhook', 'takumi-watchdog' ) ] = $state['hook_error'];
		}

		echo '<dl class="tkwatchdog-facts">';
		foreach ( $facts as $label => $value ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}
		echo '</dl>';

		echo '<p>';
		self::button_form( 'tkwatchdog_check', __( 'Check everything now', 'takumi-watchdog' ), 'primary' );
		self::button_form( 'tkwatchdog_test', __( 'Send a test alert', 'takumi-watchdog' ) );
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'The checks run by themselves every five minutes; the slower ones less often. Alerts are sent when a problem starts and when it ends, not in between.', 'takumi-watchdog' ) . '</p>';
		echo '</div>';
	}

	/**
	 * @param TKWatchdog_Check[] $checks  Checks.
	 * @param array[]            $entries What is remembered about them.
	 */
	private static function render_checks( array $checks, array $entries ) {
		echo '<div class="tkwatchdog-card">';
		echo '<h2>' . esc_html__( 'Checks', 'takumi-watchdog' ) . '</h2>';
		echo '<table class="widefat striped tkwatchdog-checks"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Check', 'takumi-watchdog' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Result', 'takumi-watchdog' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Checked', 'takumi-watchdog' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $checks as $id => $check ) {
			$entry  = isset( $entries[ $id ] ) ? $entries[ $id ] : TKWatchdog_Store::entry_defaults();
			$status = '' !== $entry['status'] ? $entry['status'] : TKWatchdog_Check::UNKNOWN;
			$muted  = TKWatchdog_Settings::muted( $id );
			$labels = array(
				TKWatchdog_Check::OK       => __( 'OK', 'takumi-watchdog' ),
				TKWatchdog_Check::WARNING  => __( 'Warning', 'takumi-watchdog' ),
				TKWatchdog_Check::CRITICAL => __( 'Critical', 'takumi-watchdog' ),
				TKWatchdog_Check::UNKNOWN  => __( 'Not checked yet', 'takumi-watchdog' ),
			);

			echo '<tr class="tkwatchdog-is-' . esc_attr( $status ) . '">';

			echo '<th scope="row"><strong>' . esc_html( $check->label() ) . '</strong>';
			if ( $muted ) {
				echo ' <span class="tkwatchdog-tag">' . esc_html__( 'alerts off', 'takumi-watchdog' ) . '</span>';
			}
			echo '<br><span class="description">' . esc_html( $check->description() ) . '</span></th>';

			echo '<td>';
			echo '<span class="tkwatchdog-status"><span class="tkwatchdog-dot" aria-hidden="true"></span>' . esc_html( $labels[ $status ] ) . '</span> ';
			if ( '' !== $entry['summary'] ) {
				echo esc_html( $entry['summary'] );
			}
			if ( $entry['incident'] ) {
				/* translators: %s: date and time */
				echo '<br><span class="description">' . esc_html( sprintf( __( 'Since %s', 'takumi-watchdog' ), self::when( $entry['incident']['since'] ) ) ) . '</span>';
			} elseif ( TKWatchdog_Check::OK !== $status && TKWatchdog_Check::UNKNOWN !== $status && $entry['streak'] > 0 ) {
				echo '<br><span class="description">' . esc_html__( 'Seen once. It counts as a problem if it is still there at the next check.', 'takumi-watchdog' ) . '</span>';
			}
			if ( '' !== $entry['note'] ) {
				echo '<br><span class="description">' . esc_html( $entry['note'] ) . '</span>';
			}
			if ( TKWatchdog_Check::OK !== $status && ( '' !== $entry['detail'] || '' !== $entry['action'] ) ) {
				echo '<details class="tkwatchdog-more"' . ( $entry['incident'] ? ' open' : '' ) . '><summary>' . esc_html__( 'Details and what to do', 'takumi-watchdog' ) . '</summary>';
				if ( '' !== $entry['detail'] ) {
					echo '<p class="tkwatchdog-detail">' . nl2br( esc_html( $entry['detail'] ) ) . '</p>';
				}
				if ( '' !== $entry['action'] ) {
					echo '<p><strong>' . esc_html__( 'What to do:', 'takumi-watchdog' ) . '</strong> ' . esc_html( $entry['action'] ) . '</p>';
				}
				echo '</details>';
			}
			echo '</td>';

			echo '<td class="tkwatchdog-when">' . ( $entry['checked'] ? esc_html( self::ago( $entry['checked'] ) ) : '&mdash;' ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '</div>';
	}

	private static function render_history() {
		$log = array_reverse( TKWatchdog_Store::recent_log( 15 ) );

		echo '<div class="tkwatchdog-card">';
		echo '<h2>' . esc_html__( 'Recent history', 'takumi-watchdog' ) . '</h2>';
		if ( ! $log ) {
			echo '<p>' . esc_html__( 'Nothing has happened yet.', 'takumi-watchdog' ) . '</p></div>';
			return;
		}

		$types = array(
			'opened'   => __( 'Problem', 'takumi-watchdog' ),
			'changed'  => __( 'Got worse', 'takumi-watchdog' ),
			'resolved' => __( 'Resolved', 'takumi-watchdog' ),
			'event'    => __( 'Change', 'takumi-watchdog' ),
		);

		echo '<table class="widefat striped tkwatchdog-history"><tbody>';
		foreach ( $log as $row ) {
			$type = isset( $types[ $row['type'] ] ) ? $row['type'] : 'event';
			echo '<tr class="tkwatchdog-log-' . esc_attr( $type ) . '">';
			echo '<td class="tkwatchdog-when">' . esc_html( self::when( $row['time'] ) ) . '</td>';
			echo '<td><span class="tkwatchdog-tag">' . esc_html( $types[ $type ] ) . '</span></td>';
			echo '<td>' . esc_html( $row['text'] ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '</div>';
	}

	/**
	 * @param array              $settings Settings.
	 * @param array              $state    State.
	 * @param TKWatchdog_Check[] $checks   Checks.
	 */
	private static function render_settings( array $settings, array $state, array $checks ) {
		$pages = array();
		foreach ( (array) $settings['pages'] as $page ) {
			$pages[] = $page['path'] . ( '' !== $page['text'] ? ' | ' . $page['text'] : '' );
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tkwatchdog_save' );
		echo '<input type="hidden" name="action" value="tkwatchdog_save">';

		// --- Alerts -----------------------------------------------------
		echo '<div class="tkwatchdog-card">';
		echo '<h2>' . esc_html__( 'Alerts', 'takumi-watchdog' ) . '</h2>';
		echo '<table class="form-table" role="presentation">';

		echo '<tr><th scope="row"><label for="tkwatchdog-recipients">' . esc_html__( 'Email addresses', 'takumi-watchdog' ) . '</label></th><td>';
		echo '<textarea id="tkwatchdog-recipients" name="recipients" rows="3" class="regular-text code">' . esc_textarea( implode( "\n", (array) $settings['recipients'] ) ) . '</textarea>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: number of addresses, 2: email address */
				__( 'One per line, up to %1$d. Leave empty to use the site\'s administration email address (%2$s).', 'takumi-watchdog' ),
				TKWatchdog_Settings::MAX_RECIPIENTS,
				(string) get_option( 'admin_email' )
			)
		) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="tkwatchdog-webhook">' . esc_html__( 'Webhook', 'takumi-watchdog' ) . '</label></th><td>';
		echo '<input type="url" id="tkwatchdog-webhook" name="webhook_url" value="' . esc_attr( $settings['webhook_url'] ) . '" class="large-text code" placeholder="https://">';
		echo '<p class="description">' . esc_html__( 'Optional. Every alert is also posted to this address: an incoming webhook of Slack, Discord or Google Chat, an ntfy topic, or a script of your own. It keeps working when the site cannot send email.', 'takumi-watchdog' ) . '</p>';
		echo '<p><label><input type="radio" name="webhook_format" value="' . esc_attr( TKWatchdog_Settings::FORMAT_JSON ) . '"' . checked( $settings['webhook_format'], TKWatchdog_Settings::FORMAT_JSON, false ) . '> ' . esc_html__( 'Send JSON (Slack, Discord, Google Chat and most others)', 'takumi-watchdog' ) . '</label><br>';
		echo '<label><input type="radio" name="webhook_format" value="' . esc_attr( TKWatchdog_Settings::FORMAT_TEXT ) . '"' . checked( $settings['webhook_format'], TKWatchdog_Settings::FORMAT_TEXT, false ) . '> ' . esc_html__( 'Send plain text (ntfy)', 'takumi-watchdog' ) . '</label></p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'When a problem ends', 'takumi-watchdog' ) . '</th><td>';
		echo '<label><input type="checkbox" name="notify_resolved" value="1"' . checked( ! empty( $settings['notify_resolved'] ), true, false ) . '> ' . esc_html__( 'Send a message that it is resolved', 'takumi-watchdog' ) . '</label>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="tkwatchdog-reminder">' . esc_html__( 'While a problem stays open', 'takumi-watchdog' ) . '</label></th><td>';
		echo '<input type="number" id="tkwatchdog-reminder" name="reminder_days" value="' . esc_attr( (string) (int) $settings['reminder_days'] ) . '" min="0" max="90" class="small-text"> ' . esc_html__( 'days between reminders', 'takumi-watchdog' );
		echo '<p class="description">' . esc_html__( '0 for no reminders.', 'takumi-watchdog' ) . '</p>';
		echo '</td></tr>';

		echo '</table></div>';

		// --- Checks -----------------------------------------------------
		echo '<div class="tkwatchdog-card">';
		echo '<h2>' . esc_html__( 'What to check', 'takumi-watchdog' ) . '</h2>';
		echo '<table class="form-table" role="presentation">';

		echo '<tr><th scope="row"><label for="tkwatchdog-pages">' . esc_html__( 'Pages besides the home page', 'takumi-watchdog' ) . '</label></th><td>';
		echo '<textarea id="tkwatchdog-pages" name="pages" rows="4" class="large-text code" placeholder="/contact/&#10;/shop/ | Add to cart">' . esc_textarea( implode( "\n", $pages ) ) . '</textarea>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %d: number of pages */
				__( 'One per line, up to %d: the path of a page that must keep working, such as the contact form or the checkout. To make sure the page shows what it should, add a vertical bar and a few words that are always on it.', 'takumi-watchdog' ),
				TKWatchdog_Settings::MAX_PAGES
			)
		) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="tkwatchdog-slow">' . esc_html__( 'Slow', 'takumi-watchdog' ) . '</label></th><td>';
		echo esc_html__( 'when the home page takes more than', 'takumi-watchdog' ) . ' <input type="number" id="tkwatchdog-slow" name="slow_seconds" value="' . esc_attr( (string) (int) $settings['slow_seconds'] ) . '" min="1" max="30" class="small-text"> ' . esc_html__( 'seconds, three times in a row', 'takumi-watchdog' );
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="tkwatchdog-updates">' . esc_html__( 'Updates', 'takumi-watchdog' ) . '</label></th><td>';
		echo esc_html__( 'are overdue after waiting', 'takumi-watchdog' ) . ' <input type="number" id="tkwatchdog-updates" name="update_days" value="' . esc_attr( (string) (int) $settings['update_days'] ) . '" min="0" max="365" class="small-text"> ' . esc_html__( 'days', 'takumi-watchdog' );
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Send alerts for', 'takumi-watchdog' ) . '</th><td><fieldset>';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Send alerts for', 'takumi-watchdog' ) . '</legend>';
		foreach ( $checks as $id => $check ) {
			echo '<input type="hidden" name="shown[]" value="' . esc_attr( $id ) . '">';
			echo '<label class="tkwatchdog-choice"><input type="checkbox" name="alert[]" value="' . esc_attr( $id ) . '"' . checked( ! TKWatchdog_Settings::muted( $id ), true, false ) . '> ' . esc_html( $check->label() ) . '</label>';
		}
		echo '<p class="description">' . esc_html__( 'A check without a tick is still carried out and shown above. It just does not send anything.', 'takumi-watchdog' ) . '</p>';
		echo '</fieldset></td></tr>';

		echo '</table></div>';

		// --- Outside monitoring ------------------------------------------
		echo '<div class="tkwatchdog-card">';
		echo '<h2>' . esc_html__( 'When the whole site is down', 'takumi-watchdog' ) . '</h2>';
		echo '<p>' . esc_html__( 'A plugin runs inside the site. When the server is off or the database is gone, the plugin is gone too and cannot send anything. For that case, something outside has to watch. Either of these two does it; neither is required.', 'takumi-watchdog' ) . '</p>';
		echo '<table class="form-table" role="presentation">';

		echo '<tr><th scope="row"><label for="tkwatchdog-heartbeat">' . esc_html__( 'Heartbeat', 'takumi-watchdog' ) . '</label></th><td>';
		echo '<input type="url" id="tkwatchdog-heartbeat" name="heartbeat_url" value="' . esc_attr( $settings['heartbeat_url'] ) . '" class="large-text code" placeholder="https://">';
		echo '<p class="description">' . esc_html__( 'Optional. The site requests this address after every run, about every five minutes. Use the "ping" address of a service that raises an alarm when the requests stop - Healthchecks.io, Uptime Kuma, Better Stack and others have one. Sites with few visitors miss beats; give the service a grace time of an hour, or use the status address below.', 'takumi-watchdog' ) . '</p>';
		echo '<p><label><input type="checkbox" name="heartbeat_pause" value="1"' . checked( ! empty( $settings['heartbeat_pause'] ), true, false ) . '> ' . esc_html__( 'Stop the heartbeat while a critical problem is open, so that the service raises its alarm for those too', 'takumi-watchdog' ) . '</label></p>';
		if ( '' !== $settings['heartbeat_url'] && $state['beat_time'] ) {
			if ( 'paused' === $state['beat_result'] ) {
				$beat = __( 'held back, because a critical problem is open', 'takumi-watchdog' );
			} elseif ( ctype_digit( (string) $state['beat_result'] ) ) {
				/* translators: %s: HTTP status code */
				$beat = sprintf( __( 'answered with HTTP %s', 'takumi-watchdog' ), $state['beat_result'] );
			} else {
				/* translators: %s: error message */
				$beat = sprintf( __( 'failed: %s', 'takumi-watchdog' ), $state['beat_result'] );
			}
			/* translators: 1: date and time, 2: what happened */
			echo '<p class="description">' . esc_html( sprintf( __( 'Last heartbeat: %1$s - %2$s', 'takumi-watchdog' ), self::when( $state['beat_time'] ), $beat ) ) . '</p>';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="tkwatchdog-status-url">' . esc_html__( 'Status address', 'takumi-watchdog' ) . '</label></th><td>';
		echo '<input type="text" id="tkwatchdog-status-url" readonly value="' . esc_attr( TKWatchdog_Heartbeat::status_url() ) . '" class="large-text code" onclick="this.select()">';
		echo '<p class="description">' . esc_html__( 'Give this address to an uptime monitor (UptimeRobot, Uptime Kuma and the like) instead of the home page. It answers with HTTP 200 while all is well, and with HTTP 503 while a critical problem is open. If the site is down, it does not answer at all - and the monitor tells you. Each request from the monitor also wakes the site, which keeps the checks running on a site with few visitors.', 'takumi-watchdog' ) . '</p>';
		echo '<p><label><input type="checkbox" name="new_key" value="1"> ' . esc_html__( 'Make a new key (the address above stops working)', 'takumi-watchdog' ) . '</label></p>';
		echo '</td></tr>';

		echo '</table></div>';

		submit_button( __( 'Save settings', 'takumi-watchdog' ) );
		echo '</form>';
	}

	private static function button_form( $action, $label, $type = 'secondary' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tkwatchdog-inline">';
		wp_nonce_field( $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}

	// ------------------------------------------------------------------
	// Feedback.
	// ------------------------------------------------------------------

	private static function render_feedback() {
		$env = self::environment_lines();

		$bug = implode(
			"\n",
			array_merge(
				array(
					'## ' . __( 'What happened?', 'takumi-watchdog' ),
					'',
					'',
					'## ' . __( 'What did you expect?', 'takumi-watchdog' ),
					'',
					'',
					'## ' . __( 'Environment', 'takumi-watchdog' ),
				),
				$env
			)
		);
		$request = implode(
			"\n",
			array_merge(
				array(
					'## ' . __( 'What would you like Takumi Watchdog to do?', 'takumi-watchdog' ),
					'',
					'',
					'## ' . __( 'Why would it help?', 'takumi-watchdog' ),
					'',
					'',
					'## ' . __( 'Environment', 'takumi-watchdog' ),
				),
				$env
			)
		);

		$report_url  = self::REPO . '/issues/new?labels=bug&body=' . rawurlencode( $bug );
		$request_url = self::REPO . '/issues/new?labels=enhancement&body=' . rawurlencode( $request );

		echo '<p class="tkwatchdog-feedback">';
		echo '<a href="' . esc_url( $report_url ) . '" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-warning" aria-hidden="true"></span> ' . esc_html__( 'Report a problem', 'takumi-watchdog' ) . '</a>';
		echo '<a href="' . esc_url( $request_url ) . '" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-lightbulb" aria-hidden="true"></span> ' . esc_html__( 'Send a request', 'takumi-watchdog' ) . '</a>';
		echo '<a href="' . esc_url( self::REPO ) . '" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-editor-code" aria-hidden="true"></span> GitHub</a>';
		echo '</p>';
	}

	/**
	 * What goes into a report by itself. Nothing that identifies the site:
	 * no address, no email, no results of the checks.
	 *
	 * @return string[]
	 */
	private static function environment_lines() {
		$toronto = new DateTimeImmutable( 'now', new DateTimeZone( 'America/Toronto' ) );

		return array(
			'- Takumi Watchdog: ' . TKWATCHDOG_VERSION,
			'- WordPress: ' . wp_get_wp_version(),
			'- PHP: ' . PHP_VERSION,
			'- ' . __( 'Language', 'takumi-watchdog' ) . ': ' . get_user_locale(),
			'- ' . __( 'Time', 'takumi-watchdog' ) . ': ' . $toronto->format( 'Y-m-d H:i T' ) . ' (America/Toronto)',
		);
	}
}
