<?php
/**
 * Have there been PHP fatal errors?
 *
 * Reads what TKWatchdog_Fatals wrote down. A problem stays open while
 * errors keep happening and closes after 24 hours without one.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Php_Errors extends TKWatchdog_Check {

	const WINDOW = DAY_IN_SECONDS;

	/** This many errors within BURST_WINDOW make the problem critical. */
	const BURST        = 5;
	const BURST_WINDOW = 1800;

	public function id() {
		return 'php_errors';
	}

	public function label() {
		return __( 'PHP errors', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'No page has been stopped by a PHP fatal error - the kind that leaves visitors with an error page or a blank one.', 'takumi-watchdog' );
	}

	public function interval() {
		return 5 * MINUTE_IN_SECONDS;
	}

	public function run() {
		$rows = TKWatchdog_Fatals::since( self::WINDOW );
		if ( ! $rows ) {
			return $this->ok( __( 'No fatal error in the last 24 hours.', 'takumi-watchdog' ) );
		}

		$recent = 0;
		$from   = time() - self::BURST_WINDOW;
		foreach ( $rows as $row ) {
			foreach ( (array) $row['times'] as $time ) {
				if ( $time >= $from ) {
					++$recent;
				}
			}
		}

		$first = reset( $rows );
		$lines = array();
		foreach ( array_slice( $rows, 0, 3 ) as $row ) {
			$lines[] = $row['message'];
			$lines[] = sprintf(
				/* translators: 1: file and line, 2: how many times, 3: date and time, 4: kind of request */
				_n( '  in %1$s - %2$d time, last on %3$s, %4$s', '  in %1$s - %2$d times, last on %3$s, %4$s', $row['count'], 'takumi-watchdog' ),
				$row['file'] . ':' . $row['line'],
				$row['count'],
				$this->when( $row['last'] ),
				$this->where( $row['where'] )
			);
		}
		if ( count( $rows ) > 3 ) {
			/* translators: %d: number of entries not listed */
			$lines[] = sprintf( __( '...and %d more.', 'takumi-watchdog' ), count( $rows ) - 3 );
		}
		$lines[] = __( 'A fatal error stops the page that was being produced.', 'takumi-watchdog' );

		$summary = 1 === count( $rows )
			? $this->headline( $first['source'] )
			: sprintf(
				/* translators: %d: number of different errors */
				__( '%d different PHP fatal errors in the last 24 hours', 'takumi-watchdog' ),
				count( $rows )
			);

		return $this->problem(
			$recent >= self::BURST ? self::CRITICAL : self::WARNING,
			$summary,
			implode( "\n", $lines ),
			$this->advice( $first ),
			array_keys( $rows ),
			array( 'errors' => count( $rows ) )
		);
	}

	/**
	 * @param array $source Type and slug.
	 * @return string
	 */
	private function headline( $source ) {
		$name = $this->name( $source );
		switch ( $source['type'] ) {
			case 'plugin':
			case 'mu-plugin':
				/* translators: %s: plugin name */
				return sprintf( __( 'PHP fatal error in the plugin %s', 'takumi-watchdog' ), $name );
			case 'theme':
				/* translators: %s: theme name */
				return sprintf( __( 'PHP fatal error in the theme %s', 'takumi-watchdog' ), $name );
			case 'core':
				return __( 'PHP fatal error inside WordPress itself', 'takumi-watchdog' );
			default:
				return __( 'PHP fatal error', 'takumi-watchdog' );
		}
	}

	/**
	 * The name people know the plugin or theme by, when it can be found.
	 *
	 * @param array $source Type and slug.
	 * @return string
	 */
	private function name( $source ) {
		$slug = (string) $source['slug'];
		try {
			if ( 'plugin' === $source['type'] ) {
				$installed = TKWatchdog_Directory::installed();
				if ( isset( $installed[ $slug ] ) ) {
					return $installed[ $slug ]['name'];
				}
			} elseif ( 'theme' === $source['type'] ) {
				$theme = wp_get_theme( $slug );
				if ( $theme->exists() ) {
					return $theme->get( 'Name' );
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
		return $slug;
	}

	/**
	 * @param string $where Kind of request.
	 * @return string
	 */
	private function where( $where ) {
		switch ( $where ) {
			case 'admin':
				return __( 'in the dashboard', 'takumi-watchdog' );
			case 'cron':
				return __( 'in a scheduled task', 'takumi-watchdog' );
			case 'ajax':
			case 'rest':
				return __( 'in a background request', 'takumi-watchdog' );
			default:
				return __( 'on a public page', 'takumi-watchdog' );
		}
	}

	/**
	 * @param array $row The most recent error.
	 * @return string
	 */
	private function advice( $row ) {
		if ( false !== stripos( $row['message'], 'Allowed memory size' ) ) {
			return __( 'The site ran out of memory. Ask your host to raise the PHP memory limit, or find out which plugin needs so much.', 'takumi-watchdog' );
		}
		if ( false !== stripos( $row['message'], 'Maximum execution time' ) ) {
			return __( 'A request ran longer than the server allows. Something is slow - often a plugin waiting for another server, or a very large import or export.', 'takumi-watchdog' );
		}
		switch ( $row['source']['type'] ) {
			case 'plugin':
			case 'mu-plugin':
				return __( 'If the plugin was updated recently, go back to its previous version, or deactivate it until its author has fixed the error. The message above is what the author needs.', 'takumi-watchdog' );
			case 'theme':
				return __( 'If the theme was updated or edited recently, go back to the previous version. The message above is what its author needs.', 'takumi-watchdog' );
			default:
				return __( 'This usually comes from a plugin or theme that calls WordPress in a way that no longer works. The full error, with the chain of calls that led to it, is in your server\'s PHP error log.', 'takumi-watchdog' );
		}
	}
}
