<?php
/**
 * Changes that happen once and matter: a new administrator, a changed site
 * address, a plugin that switched itself off.
 *
 * A check describes a state that lasts until it is fixed. An event is
 * over the moment it has happened, so it is reported once and there is
 * never a "resolved" for it.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Events {

	const SNAPSHOT = 'tkwatchdog_snapshot';

	/** How long a deliberate change is remembered as deliberate. */
	const REMEMBER = DAY_IN_SECONDS;

	/** How long a plugin must stay inactive before that is reported. */
	const SETTLE = 240;

	public static function init() {
		add_action( 'user_register', array( __CLASS__, 'user_registered' ), 99 );
		add_action( 'set_user_role', array( __CLASS__, 'role_set' ), 10, 3 );
		add_action( 'add_user_role', array( __CLASS__, 'role_added' ), 10, 2 );

		add_action( 'update_option_admin_email', array( __CLASS__, 'admin_email_changed' ), 10, 2 );
		add_action( 'update_option_home', array( __CLASS__, 'address_changed' ), 10, 2 );
		add_action( 'update_option_siteurl', array( __CLASS__, 'address_changed' ), 10, 2 );

		add_action( 'deactivated_plugin', array( __CLASS__, 'plugin_deactivated' ) );
		add_action( 'deleted_plugin', array( __CLASS__, 'plugin_deactivated' ) );
		add_action( 'switch_theme', array( __CLASS__, 'theme_switched' ), 10, 3 );
	}

	// ------------------------------------------------------------------
	// Who did it.
	// ------------------------------------------------------------------

	/**
	 * A person at the controls: someone logged in, or at a command line.
	 *
	 * @return string Their name for the log, or an empty string when the
	 *                change was made by the site itself.
	 */
	private static function actor() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'WP-CLI';
		}
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		return ( $user && $user->exists() ) ? $user->user_login : '';
	}

	/**
	 * @param string $text  The sentence.
	 * @param string $actor Who did it, if anyone.
	 * @return string
	 */
	private static function by( $text, $actor ) {
		if ( '' === $actor ) {
			return $text;
		}
		/* translators: 1: what happened, 2: user name */
		return sprintf( __( '%1$s (by %2$s)', 'takumi-watchdog' ), $text, $actor );
	}

	// ------------------------------------------------------------------
	// Administrators.
	// ------------------------------------------------------------------

	/**
	 * Called once per request and user at most: creating an administrator
	 * fires user_register and set_user_role both.
	 *
	 * @param int $user_id User.
	 */
	private static function new_admin( $user_id ) {
		static $told = array();
		if ( isset( $told[ $user_id ] ) ) {
			return;
		}
		$told[ $user_id ] = true;

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		$actor = self::actor();
		// Somebody making themselves an administrator is the case to hear about.
		if ( $actor === $user->user_login ) {
			$actor = '';
		}
		TKWatchdog_Store::add_event(
			'new_admin',
			self::by(
				/* translators: %s: user name */
				sprintf( __( 'A new administrator: the account "%s" now has full control of this site.', 'takumi-watchdog' ), $user->user_login ),
				$actor
			),
			true
		);
	}

	public static function user_registered( $user_id ) {
		$user = get_userdata( $user_id );
		if ( $user && in_array( 'administrator', (array) $user->roles, true ) ) {
			self::new_admin( $user_id );
		}
	}

	public static function role_set( $user_id, $role, $old_roles ) {
		if ( 'administrator' === $role && ! in_array( 'administrator', (array) $old_roles, true ) ) {
			self::new_admin( $user_id );
		}
	}

	public static function role_added( $user_id, $role ) {
		if ( 'administrator' === $role ) {
			self::new_admin( $user_id );
		}
	}

	// ------------------------------------------------------------------
	// Site settings.
	// ------------------------------------------------------------------

	public static function admin_email_changed( $old, $new ) {
		if ( $old === $new ) {
			return;
		}
		TKWatchdog_Store::add_event(
			'admin_email',
			self::by(
				/* translators: 1: old email address, 2: new email address */
				sprintf( __( 'The administration email address of this site was changed from %1$s to %2$s.', 'takumi-watchdog' ), $old, $new ),
				self::actor()
			),
			true,
			// Alerts go to the administration address unless others are
			// listed. If this change was not the owner's doing, the new
			// address is the wrong place to announce it.
			is_email( $old ) ? (string) $old : ''
		);
	}

	public static function address_changed( $old, $new ) {
		if ( untrailingslashit( (string) $old ) === untrailingslashit( (string) $new ) ) {
			return;
		}
		static $told = array();
		if ( isset( $told[ $old . '>' . $new ] ) ) {
			return;
		}
		$told[ $old . '>' . $new ] = true;

		TKWatchdog_Store::add_event(
			'site_address',
			self::by(
				/* translators: 1: old address, 2: new address */
				sprintf( __( 'The address of this site was changed from %1$s to %2$s.', 'takumi-watchdog' ), $old, $new ),
				self::actor()
			),
			true
		);
	}

	public static function theme_switched( $new_name, $new_theme = null, $old_theme = null ) {
		$actor = self::actor();
		$old   = ( $old_theme instanceof WP_Theme ) ? $old_theme->get( 'Name' ) : '';
		if ( '' !== $actor ) {
			/* translators: 1: old theme, 2: new theme */
			TKWatchdog_Store::add_event( 'theme', self::by( sprintf( __( 'The theme was changed from %1$s to %2$s.', 'takumi-watchdog' ), $old, $new_name ), $actor ), false );
			return;
		}
		TKWatchdog_Store::add_event(
			'theme',
			/* translators: 1: old theme, 2: new theme */
			sprintf( __( 'The theme changed from %1$s to %2$s without anyone switching it. WordPress does this when the active theme is missing or broken.', 'takumi-watchdog' ), $old, $new_name ),
			true
		);
	}

	// ------------------------------------------------------------------
	// Plugins.
	// ------------------------------------------------------------------

	/**
	 * A person switched a plugin off or deleted it. Remembered so that the
	 * comparison in scan() does not report it as something that went wrong.
	 *
	 * @param string $plugin Plugin file, relative to the plugins folder.
	 */
	public static function plugin_deactivated( $plugin ) {
		// Nothing to remember about this plugin itself. Writing here would
		// also bring the option back after uninstall.php removed it, when
		// one WP-CLI command switches the plugin off and deletes it.
		if ( TKWATCHDOG_BASENAME === $plugin ) {
			return;
		}

		$actor = self::actor();
		if ( '' === $actor ) {
			return;
		}
		$snapshot                         = self::read();
		$snapshot['deliberate'][ $plugin ] = time();
		update_option( self::SNAPSHOT, $snapshot, false );
	}

	private static function read() {
		$saved = get_option( self::SNAPSHOT, array() );
		return wp_parse_args(
			is_array( $saved ) ? $saved : array(),
			array(
				'active'     => null,
				'missing'    => array(),
				'waiting'    => array(),
				'deliberate' => array(),
			)
		);
	}

	/**
	 * @return array<string,string> Plugin file => name, for the active plugins.
	 */
	private static function active_plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$known = get_plugins();
		$out   = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( is_string( $file ) && '' !== $file ) {
				$out[ $file ] = isset( $known[ $file ]['Name'] ) && '' !== $known[ $file ]['Name'] ? $known[ $file ]['Name'] : $file;
			}
		}
		return $out;
	}

	/**
	 * Remember which plugins are active now, without reporting anything.
	 */
	public static function snapshot() {
		$snapshot           = self::read();
		$snapshot['active'] = self::active_plugins();
		update_option( self::SNAPSHOT, $snapshot, false );
	}

	/**
	 * Compare the active plugins with the last time, and report the ones
	 * that stopped being active without a person doing it.
	 *
	 * WordPress switches a plugin off by itself when an update of it fails,
	 * and silently skips one whose files have gone. Neither is announced
	 * anywhere but on the Plugins screen, to whoever happens to open it.
	 */
	public static function scan() {
		$snapshot = self::read();
		$now      = self::active_plugins();
		$before   = $snapshot['active'];
		$time     = time();

		$snapshot['deliberate'] = array_filter(
			(array) $snapshot['deliberate'],
			static function ( $at ) use ( $time ) {
				return $at > $time - self::REMEMBER;
			}
		);

		// A plugin that has just stopped being active is not reported yet.
		// While a plugin is being updated from the dashboard, WordPress
		// switches it off and on again; only one that stays off is news.
		$waiting = (array) $snapshot['waiting'];
		foreach ( is_array( $before ) ? $before : array() as $file => $name ) {
			if ( ! isset( $now[ $file ] ) && ! isset( $waiting[ $file ] ) ) {
				$waiting[ $file ] = array(
					'name' => $name,
					'time' => $time,
				);
			}
		}

		foreach ( $waiting as $file => $row ) {
			if ( isset( $now[ $file ] ) ) {
				unset( $waiting[ $file ] );
				continue;
			}
			$name = $row['name'];
			$gone = ! file_exists( WP_PLUGIN_DIR . '/' . $file );

			if ( isset( $snapshot['deliberate'][ $file ] ) ) {
				TKWatchdog_Store::add_event(
					'plugin_off',
					$gone
						? sprintf(
							/* translators: %s: plugin name */
							__( 'The plugin %s was deleted.', 'takumi-watchdog' ),
							$name
						)
						: sprintf(
							/* translators: %s: plugin name */
							__( 'The plugin %s was deactivated.', 'takumi-watchdog' ),
							$name
						),
					false
				);
				unset( $waiting[ $file ] );
				continue;
			}
			if ( $time - (int) $row['time'] < self::SETTLE ) {
				continue;
			}
			TKWatchdog_Store::add_event(
				'plugin_off',
				$gone
					? sprintf(
						/* translators: %s: plugin name */
						__( 'The plugin %s is no longer active, and its files are gone. Nobody removed it from the dashboard.', 'takumi-watchdog' ),
						$name
					)
					: sprintf(
						/* translators: %s: plugin name */
						__( 'The plugin %s is no longer active, and nobody switched it off from the dashboard. WordPress deactivates a plugin by itself when an update of it fails.', 'takumi-watchdog' ),
						$name
					),
				true
			);
			unset( $waiting[ $file ] );
		}
		$snapshot['waiting'] = $waiting;

		// Listed as active, but the file is not there: WordPress skips it
		// without a word.
		$missing = array();
		foreach ( $now as $file => $name ) {
			if ( file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
				continue;
			}
			$missing[] = $file;
			if ( ! in_array( $file, (array) $snapshot['missing'], true ) ) {
				TKWatchdog_Store::add_event(
					'plugin_missing',
					/* translators: %s: plugin file */
					sprintf( __( 'The plugin %s is listed as active, but its files are missing, so it is not running.', 'takumi-watchdog' ), $name ),
					true
				);
			}
		}

		$snapshot['active']  = $now;
		$snapshot['missing'] = $missing;
		update_option( self::SNAPSHOT, $snapshot, false );
	}
}
