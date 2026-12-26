<?php
/**
 * The list of checks.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Checks {

	/**
	 * In the order they are shown: what visitors notice first.
	 */
	const FILES = array(
		'pages',
		'response-time',
		'php-errors',
		'cron',
		'scheduled-posts',
		'email',
		'certificate',
		'disk',
		'theme',
		'updates',
		'closed-plugins',
		'abandoned-plugins',
		'core-files',
		'uploads-php',
		'search-visibility',
		'site-health',
	);

	/**
	 * @var TKWatchdog_Check[]|null
	 */
	private static $all;

	public static function init() {
		TKWatchdog_Check_Site_Health::listen();
	}

	/**
	 * @return TKWatchdog_Check[] Keyed by ID.
	 */
	public static function all() {
		if ( null !== self::$all ) {
			return self::$all;
		}

		$list = array();
		foreach ( self::FILES as $file ) {
			$class  = 'TKWatchdog_Check_' . str_replace( ' ', '_', ucwords( str_replace( '-', ' ', $file ) ) );
			$list[] = new $class();
		}

		/**
		 * Filters the checks the watchdog carries out.
		 *
		 * @param TKWatchdog_Check[] $list Check objects.
		 */
		$list = apply_filters( 'tkwatchdog_checks', $list );

		self::$all = array();
		foreach ( (array) $list as $check ) {
			if ( $check instanceof TKWatchdog_Check ) {
				self::$all[ $check->id() ] = $check;
			}
		}
		return self::$all;
	}

	/**
	 * @param string $id Check ID.
	 * @return TKWatchdog_Check|null
	 */
	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Load the class files. Called once, when the plugin is loaded.
	 */
	public static function load() {
		foreach ( self::FILES as $file ) {
			require_once TKWATCHDOG_PLUGIN_DIR . 'includes/checks/class-tkwatchdog-check-' . $file . '.php';
		}
	}
}
