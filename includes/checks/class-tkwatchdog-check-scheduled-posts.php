<?php
/**
 * Did a scheduled post miss its time?
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Scheduled_Posts extends TKWatchdog_Check {

	/** A post is late when it is this many seconds past its time. */
	const LATE = 10 * MINUTE_IN_SECONDS;

	public function id() {
		return 'scheduled_posts';
	}

	public function label() {
		return __( 'Scheduled posts', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'Posts and pages scheduled for a date were published when that date came.', 'takumi-watchdog' );
	}

	public function interval() {
		return 10 * MINUTE_IN_SECONDS;
	}

	public function run() {
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );

		$late = get_posts(
			array(
				'post_type'        => $types ? $types : array( 'post', 'page' ),
				'post_status'      => 'future',
				'posts_per_page'   => 20,
				'orderby'          => 'date',
				'order'            => 'ASC',
				'no_found_rows'    => true,
				'date_query'       => array(
					array(
						'column' => 'post_date_gmt',
						'before' => gmdate( 'Y-m-d H:i:s', time() - self::LATE ),
					),
				),
			)
		);

		if ( ! $late ) {
			return $this->ok( __( 'No scheduled post is late.', 'takumi-watchdog' ) );
		}

		$lines = array();
		$items = array();
		foreach ( $late as $post ) {
			$title   = '' !== $post->post_title ? $post->post_title : __( '(no title)', 'takumi-watchdog' );
			$lines[] = sprintf(
				/* translators: 1: post title, 2: date and time */
				__( '"%1$s" - scheduled for %2$s', 'takumi-watchdog' ),
				$title,
				$this->when( (int) get_post_timestamp( $post ) )
			);
			$items[] = (string) $post->ID;
		}

		return $this->problem(
			self::WARNING,
			/* translators: %d: number of posts */
			sprintf( _n( '%d scheduled post was not published on time', '%d scheduled posts were not published on time', count( $late ), 'takumi-watchdog' ), count( $late ) ),
			implode( "\n", $lines ),
			__( 'Open each post and publish it by hand. Posts miss their time when WP-Cron does not run at that moment - see "Scheduled tasks".', 'takumi-watchdog' ),
			$items
		);
	}
}
