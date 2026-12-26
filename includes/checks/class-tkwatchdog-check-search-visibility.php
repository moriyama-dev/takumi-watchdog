<?php
/**
 * Is the site telling search engines to stay away?
 *
 * One checkbox under Settings > Reading. It is ticked while a site is
 * being built, and forgotten when the site goes live - or it arrives with
 * a copy of the staging site. Weeks later the site has vanished from
 * Google, and nothing on the site looks wrong.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Search_Visibility extends TKWatchdog_Check {

	public function id() {
		return 'search_visibility';
	}

	public function label() {
		return __( 'Search engines', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'The site is not asking search engines to leave it out of their results.', 'takumi-watchdog' );
	}

	public function interval() {
		return HOUR_IN_SECONDS;
	}

	public function run() {
		if ( '0' !== (string) get_option( 'blog_public' ) ) {
			return $this->ok( __( 'Search engines are allowed to list the site.', 'takumi-watchdog' ) );
		}

		if ( 'production' !== wp_get_environment_type() ) {
			return $this->ok( __( 'Search engines are asked to stay away, which is right for a site that is not the live one.', 'takumi-watchdog' ) );
		}

		return $this->problem(
			self::WARNING,
			__( 'The site asks search engines not to list it', 'takumi-watchdog' ),
			__( '"Discourage search engines from indexing this site" is ticked. Google and others follow that request, and the site drops out of their results within days or weeks.', 'takumi-watchdog' ),
			__( 'If the site is live, untick the box under Settings > Reading. If it is not meant to be found yet, switch off the alerts for this check.', 'takumi-watchdog' ),
			array( 'discouraged' )
		);
	}
}
