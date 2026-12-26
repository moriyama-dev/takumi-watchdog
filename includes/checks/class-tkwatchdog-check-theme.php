<?php
/**
 * Is the active theme still there, and complete?
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Theme extends TKWatchdog_Check {

	public function id() {
		return 'theme';
	}

	public function label() {
		return __( 'Theme', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'The active theme, and its parent theme if it has one, are installed and complete.', 'takumi-watchdog' );
	}

	public function interval() {
		return 15 * MINUTE_IN_SECONDS;
	}

	public function run() {
		$theme  = wp_get_theme();
		$errors = $theme->errors();

		if ( $theme->exists() && ! is_wp_error( $errors ) ) {
			/* translators: 1: theme name, 2: version number */
			return $this->ok( sprintf( __( '%1$s %2$s is in place.', 'takumi-watchdog' ), $theme->get( 'Name' ), $theme->get( 'Version' ) ) );
		}

		$reason = is_wp_error( $errors )
			? wp_strip_all_tags( $errors->get_error_message() )
			: __( 'The theme folder is missing.', 'takumi-watchdog' );

		return $this->problem(
			self::CRITICAL,
			/* translators: %s: theme folder name */
			sprintf( __( 'The active theme (%s) is broken or missing', 'takumi-watchdog' ), $theme->get_stylesheet() ),
			$reason . "\n" . __( 'Visitors get a blank page, or the site in a different design.', 'takumi-watchdog' ),
			__( 'Install the theme again, from a backup or from where you got it. If it is a child theme, its parent theme has to be installed too. Appearance > Themes shows what WordPress can find.', 'takumi-watchdog' ),
			array( $theme->get_stylesheet() )
		);
	}
}
