<?php
/**
 * Have updates been waiting too long?
 *
 * An update that arrived yesterday is not a problem. One that has been
 * sitting there for weeks is: most break-ins use holes that were fixed
 * long ago in a version nobody installed.
 *
 * WordPress does not record when it first offered an update, so this
 * check keeps that date itself.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Updates extends TKWatchdog_Check {

	const OPTION = 'tkwatchdog_updates';

	/** WordPress normally asks for updates twice a day. */
	const STALE = 3 * DAY_IN_SECONDS;

	public function id() {
		return 'updates';
	}

	public function label() {
		return __( 'Updates', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'No update of WordPress, a plugin or a theme has been waiting longer than the number of days you set.', 'takumi-watchdog' );
	}

	public function interval() {
		return 6 * HOUR_IN_SECONDS;
	}

	/**
	 * The list grows by itself; one message is enough.
	 */
	public function announces_new_items() {
		return false;
	}

	public function run() {
		$pending = $this->pending();
		$now     = time();

		$seen = get_option( self::OPTION, array() );
		$seen = is_array( $seen ) ? array_intersect_key( $seen, $pending ) : array();
		foreach ( $pending as $key => $unused ) {
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = $now;
			}
		}
		update_option( self::OPTION, $seen, false );

		$days  = max( 0, (int) TKWatchdog_Settings::get( 'update_days' ) );
		$limit = $now - $days * DAY_IN_SECONDS;
		$old   = array();
		foreach ( $pending as $key => $text ) {
			if ( $seen[ $key ] <= $limit ) {
				$old[ $key ] = sprintf(
					/* translators: 1: what is to be updated, e.g. "Plugin: Contact Form 1.2 -> 1.3", 2: date */
					__( '%1$s (waiting since %2$s)', 'takumi-watchdog' ),
					$text,
					wp_date( get_option( 'date_format' ), $seen[ $key ] )
				);
			}
		}

		$checked = $this->last_checked();
		$data    = array(
			'pending' => count( $pending ),
			'old'     => count( $old ),
		);

		if ( $checked && $checked < $now - self::STALE ) {
			return $this->problem(
				self::WARNING,
				sprintf(
					/* translators: %d: number of days */
					_n( 'WordPress has not checked for updates for %d day', 'WordPress has not checked for updates for %d days', (int) floor( ( $now - $checked ) / DAY_IN_SECONDS ), 'takumi-watchdog' ),
					(int) floor( ( $now - $checked ) / DAY_IN_SECONDS )
				),
				__( 'WordPress asks WordPress.org for new versions twice a day. It has stopped, so new versions - security fixes among them - go unnoticed.', 'takumi-watchdog' ),
				__( 'Open Dashboard > Updates and choose "Check again". If that fails, the server cannot reach WordPress.org, or WP-Cron is not running - see "Scheduled tasks".', 'takumi-watchdog' ),
				array( 'not_checking' ),
				$data
			);
		}

		if ( ! $old ) {
			if ( $pending ) {
				return $this->ok(
					/* translators: %d: number of updates */
					sprintf( _n( '%d update is waiting, not for long yet.', '%d updates are waiting, none for long yet.', count( $pending ), 'takumi-watchdog' ), count( $pending ) ),
					$data
				);
			}
			return $this->ok( __( 'Everything is up to date.', 'takumi-watchdog' ), $data );
		}

		return $this->problem(
			self::WARNING,
			sprintf(
				/* translators: 1: number of updates, 2: number of days */
				_n( '%1$d update has been waiting for more than %2$d days', '%1$d updates have been waiting for more than %2$d days', count( $old ), 'takumi-watchdog' ),
				count( $old ),
				$days
			),
			implode( "\n", array_slice( array_values( $old ), 0, 15 ) ),
			__( 'Install them from Dashboard > Updates, after making a backup. Updates close security holes; the longer they wait, the more likely the hole is being used somewhere.', 'takumi-watchdog' ),
			array_keys( $old ),
			$data
		);
	}

	/**
	 * @return array<string,string> Key => one line of text.
	 */
	private function pending() {
		$out = array();

		$core = get_site_transient( 'update_core' );
		if ( is_object( $core ) && ! empty( $core->updates ) && is_array( $core->updates ) ) {
			$current = wp_get_wp_version();
			foreach ( $core->updates as $update ) {
				if ( isset( $update->response, $update->version ) && 'upgrade' === $update->response && version_compare( $update->version, $current, '>' ) ) {
					/* translators: 1: installed version, 2: new version */
					$out[ 'core:' . $update->version ] = sprintf( __( 'WordPress %1$s -> %2$s', 'takumi-watchdog' ), $current, $update->version );
					break;
				}
			}
		}

		$plugins = get_site_transient( 'update_plugins' );
		if ( is_object( $plugins ) && ! empty( $plugins->response ) && is_array( $plugins->response ) ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$installed = get_plugins();
			foreach ( $plugins->response as $file => $update ) {
				if ( ! isset( $installed[ $file ] ) || empty( $update->new_version ) ) {
					continue;
				}
				$out[ 'plugin:' . $file . ':' . $update->new_version ] = sprintf(
					/* translators: 1: plugin name, 2: installed version, 3: new version */
					__( 'Plugin: %1$s %2$s -> %3$s', 'takumi-watchdog' ),
					$installed[ $file ]['Name'],
					$installed[ $file ]['Version'],
					$update->new_version
				);
			}
		}

		$themes = get_site_transient( 'update_themes' );
		if ( is_object( $themes ) && ! empty( $themes->response ) && is_array( $themes->response ) ) {
			foreach ( $themes->response as $stylesheet => $update ) {
				$theme = wp_get_theme( $stylesheet );
				if ( ! $theme->exists() || empty( $update['new_version'] ) ) {
					continue;
				}
				$out[ 'theme:' . $stylesheet . ':' . $update['new_version'] ] = sprintf(
					/* translators: 1: theme name, 2: installed version, 3: new version */
					__( 'Theme: %1$s %2$s -> %3$s', 'takumi-watchdog' ),
					$theme->get( 'Name' ),
					$theme->get( 'Version' ),
					$update['new_version']
				);
			}
		}

		return $out;
	}

	/**
	 * @return int When WordPress last asked for plugin updates; 0 if unknown.
	 */
	private function last_checked() {
		$plugins = get_site_transient( 'update_plugins' );
		return is_object( $plugins ) && ! empty( $plugins->last_checked ) ? (int) $plugins->last_checked : 0;
	}
}
