<?php
/**
 * Plugin Name: TKWD Fixture Crash
 * Description: Test fixture. Stops with a fatal error when asked to.
 * Version: 1.0.0
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended
if ( isset( $_GET['tkwd_crash_early'] ) ) {
	throw new Error( 'tkwd test fatal early' );
}

add_action(
	'template_redirect',
	static function () {
		if ( isset( $_GET['tkwd_crash'] ) ) {
			throw new Error( 'tkwd test fatal ' . sanitize_key( wp_unslash( $_GET['tkwd_crash'] ) ) );
		}
	}
);
