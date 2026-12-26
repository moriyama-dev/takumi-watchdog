<?php
/**
 * What WordPress.org says about the plugins installed here.
 *
 * WordPress asks WordPress.org whether a plugin has a new version. It does
 * not ask whether the plugin still exists. A plugin that was closed - for
 * a security hole nobody fixed, for instance - simply stops getting
 * updates, and nothing on the site says so.
 *
 * The answers are kept for a few days, and only a handful of plugins are
 * looked up per run, so a site with many plugins is spread over several.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Directory {

	const OPTION = 'tkwatchdog_directory';

	const API = 'https://api.wordpress.org/plugins/info/1.2/';

	/** Lookups per run. */
	const PER_RUN = 8;

	const KEEP_LISTED  = 3 * DAY_IN_SECONDS;
	const KEEP_UNKNOWN = 14 * DAY_IN_SECONDS;

	/**
	 * @return array<string,array> Slug => name, file, active.
	 */
	public static function installed() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = (array) get_option( 'active_plugins', array() );
		$out    = array();
		foreach ( get_plugins() as $file => $data ) {
			$slug = false !== strpos( $file, '/' ) ? dirname( $file ) : preg_replace( '/\.php$/', '', $file );
			if ( '' === $slug || isset( $out[ $slug ] ) ) {
				continue;
			}
			$out[ $slug ] = array(
				'name'   => '' !== $data['Name'] ? $data['Name'] : $slug,
				'file'   => $file,
				'active' => in_array( $file, $active, true ),
			);
		}
		return $out;
	}

	public static function cache() {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Look up the plugins whose answer is missing or old, as far as time
	 * allows, and return what is known about every installed plugin.
	 *
	 * @param float $deadline microtime( true ) after which no new request is started.
	 * @return array<string,array> Slug => name, file, active, plus state
	 *                             (listed, closed, unlisted or an empty
	 *                             string when not looked up yet) and, as
	 *                             far as known, closed_date, reason, updated.
	 */
	public static function refresh( $deadline ) {
		$installed = self::installed();
		$cache     = array_intersect_key( self::cache(), $installed );
		$now       = time();

		$stale = array();
		foreach ( $installed as $slug => $plugin ) {
			$entry = isset( $cache[ $slug ] ) ? $cache[ $slug ] : null;
			$keep  = ( $entry && 'unlisted' === $entry['state'] ) ? self::KEEP_UNKNOWN : self::KEEP_LISTED;
			if ( ! $entry || $entry['checked'] < $now - $keep ) {
				$stale[ $slug ] = $entry ? (int) $entry['checked'] : 0;
			}
		}
		asort( $stale );

		$done = 0;
		foreach ( array_keys( $stale ) as $slug ) {
			if ( $done >= self::PER_RUN || microtime( true ) > $deadline ) {
				break;
			}
			++$done;
			$answer = self::lookup( $slug );
			if ( $answer ) {
				$cache[ $slug ] = $answer;
			}
		}

		if ( $done ) {
			update_option( self::OPTION, $cache, false );
		}

		foreach ( $installed as $slug => $plugin ) {
			$installed[ $slug ] = array_merge(
				array(
					'state'       => '',
					'checked'     => 0,
					'closed_date' => '',
					'reason'      => '',
					'updated'     => 0,
				),
				isset( $cache[ $slug ] ) ? $cache[ $slug ] : array(),
				$plugin
			);
		}
		return $installed;
	}

	/**
	 * @param string $slug Plugin slug.
	 * @return array|null Null when WordPress.org could not be asked.
	 */
	private static function lookup( $slug ) {
		$url = add_query_arg(
			array(
				'action'  => 'plugin_information',
				'request' => array(
					'slug'   => $slug,
					'fields' => array(
						'sections'     => 0,
						'description'  => 0,
						'reviews'      => 0,
						'banners'      => 0,
						'icons'        => 0,
						'contributors' => 0,
						'tags'         => 0,
						'ratings'      => 0,
						'screenshots'  => 0,
						'versions'     => 0,
					),
				),
			),
			self::API
		);

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'    => 8,
				'user-agent' => 'WordPress/' . wp_get_wp_version() . '; ' . home_url( '/' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return null;
		}

		$entry = array(
			'state'       => 'listed',
			'checked'     => time(),
			'closed_date' => '',
			'reason'      => '',
			'updated'     => 0,
		);

		if ( ! empty( $data['closed'] ) || ( isset( $data['error'] ) && 'closed' === $data['error'] ) ) {
			$entry['state']       = 'closed';
			$entry['closed_date'] = isset( $data['closed_date'] ) ? sanitize_text_field( (string) $data['closed_date'] ) : '';
			$entry['reason']      = isset( $data['reason_text'] ) ? sanitize_text_field( (string) $data['reason_text'] ) : '';
			return $entry;
		}
		if ( isset( $data['error'] ) ) {
			// Not on WordPress.org: bought elsewhere, or written for this site.
			$entry['state'] = 'unlisted';
			return $entry;
		}
		if ( ! isset( $data['slug'] ) ) {
			return null;
		}
		if ( ! empty( $data['last_updated'] ) ) {
			$time             = strtotime( (string) $data['last_updated'] );
			$entry['updated'] = $time ? $time : 0;
		}
		return $entry;
	}
}
