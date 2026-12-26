<?php
/**
 * One thing the watchdog looks at.
 *
 * A check answers a single question about the site as it is right now and
 * returns one of four statuses:
 *
 * - ok        nothing to say
 * - warning   needs attention, but visitors are not affected yet
 * - critical  visitors are affected, or will be within days
 * - unknown   the check could not be carried out; says nothing either way
 *
 * A check never sends anything itself. TKWatchdog_Runner decides, from the
 * results over time, when a problem is opened, changed or resolved.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

abstract class TKWatchdog_Check {

	const OK       = 'ok';
	const WARNING  = 'warning';
	const CRITICAL = 'critical';
	const UNKNOWN  = 'unknown';

	/**
	 * @return string Lower case, underscores. Stored, so it must not change.
	 */
	abstract public function id();

	/**
	 * @return string Name shown on the settings screen.
	 */
	abstract public function label();

	/**
	 * @return string One sentence: what is watched.
	 */
	abstract public function description();

	/**
	 * @return array See ok(), problem() and unknown().
	 */
	abstract public function run();

	/**
	 * @return int Seconds between two runs.
	 */
	public function interval() {
		return HOUR_IN_SECONDS;
	}

	/**
	 * How many bad results in a row make a problem. More than one for the
	 * checks where a single failure is often a blip.
	 *
	 * @return int
	 */
	public function confirm() {
		return 1;
	}

	/**
	 * How many good results in a row end a problem.
	 *
	 * @return int
	 */
	public function recover() {
		return 1;
	}

	/**
	 * Whether the check connects to another server or reads many files.
	 * Such checks are left out when the run has to squeeze into the end of
	 * a visitor's request.
	 *
	 * @return bool
	 */
	public function heavy() {
		return false;
	}

	/**
	 * Whether a new entry in an open problem's list is worth another
	 * message ("one more page is failing"). Not for lists that grow by
	 * themselves, like updates that have been waiting too long.
	 *
	 * @return bool
	 */
	public function announces_new_items() {
		return true;
	}

	/**
	 * Called once at the start of every run, before any check is carried
	 * out. For checks that keep something from one call to the next.
	 */
	public function prepare() {
	}

	// ------------------------------------------------------------------
	// Results.
	// ------------------------------------------------------------------

	/**
	 * @param string $summary What was found, in one sentence.
	 * @param array  $data    Anything the screen may want to show.
	 * @return array
	 */
	protected function ok( $summary, array $data = array() ) {
		return array(
			'status'  => self::OK,
			'summary' => $summary,
			'detail'  => '',
			'action'  => '',
			'items'   => array(),
			'data'    => $data,
		);
	}

	/**
	 * @param string   $status  self::WARNING or self::CRITICAL.
	 * @param string   $summary What is wrong, in one sentence. Becomes the subject of the email.
	 * @param string   $detail  What it means and what was seen.
	 * @param string   $action  What to do about it.
	 * @param string[] $items   The things that are wrong, as stable keys: a new key in an open problem is reported again.
	 * @param array    $data    Anything the screen may want to show.
	 * @return array
	 */
	protected function problem( $status, $summary, $detail = '', $action = '', array $items = array(), array $data = array() ) {
		return array(
			'status'  => self::CRITICAL === $status ? self::CRITICAL : self::WARNING,
			'summary' => $summary,
			'detail'  => $detail,
			'action'  => $action,
			'items'   => array_values( array_unique( array_map( 'strval', $items ) ) ),
			'data'    => $data,
		);
	}

	/**
	 * @param string $why Why the check could not be carried out.
	 * @return array
	 */
	protected function unknown( $why ) {
		return array(
			'status'  => self::UNKNOWN,
			'summary' => $why,
			'detail'  => '',
			'action'  => '',
			'items'   => array(),
			'data'    => array(),
		);
	}

	// ------------------------------------------------------------------
	// Helpers shared by several checks.
	// ------------------------------------------------------------------

	/**
	 * @param string[] $names Things to list.
	 * @param int      $max   How many to spell out.
	 * @return string "a, b, c and 4 more"
	 */
	protected function list_some( array $names, $max = 5 ) {
		$names = array_values( $names );
		$shown = array_slice( $names, 0, $max );
		$rest  = count( $names ) - count( $shown );
		$text  = implode( ', ', $shown );
		if ( $rest > 0 ) {
			/* translators: 1: a list of names, 2: how many more there are */
			$text = sprintf( _n( '%1$s and %2$d more', '%1$s and %2$d more', $rest, 'takumi-watchdog' ), $text, $rest );
		}
		return $text;
	}

	/**
	 * @param int $timestamp Unix time.
	 * @return string Date and time in the site's timezone and format.
	 */
	protected function when( $timestamp ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}
}
