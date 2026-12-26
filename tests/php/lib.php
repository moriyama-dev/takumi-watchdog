<?php
/**
 * Shared by the test files, which run inside WordPress through
 * "wp eval-file". Every assertion prints one line; bin/dev-site.sh counts
 * them.
 *
 * @package TakumiWatchdog
 */

function t_out( $ok, $name, $detail = '' ) {
	$detail = str_replace( array( "\r", "\n", "\t" ), array( '', ' / ', ' ' ), (string) $detail );
	echo ( $ok ? "ok\t" : "FAIL\t" ) . $name . ( $ok || '' === $detail ? '' : "\t" . mb_substr( $detail, 0, 700 ) ) . "\n";
}

function t_ok( $name, $condition, $detail = '' ) {
	t_out( (bool) $condition, $name, $detail );
}

function t_eq( $name, $actual, $wanted ) {
	t_out( $actual === $wanted, $name, 'got ' . var_export( $actual, true ) . ', wanted ' . var_export( $wanted, true ) );
}

function t_has( $name, $haystack, $needle ) {
	t_out( false !== strpos( (string) $haystack, (string) $needle ), $name, "no '" . $needle . "' in: " . $haystack );
}

function t_lacks( $name, $haystack, $needle ) {
	t_out( false === strpos( (string) $haystack, (string) $needle ), $name, "found '" . $needle . "' in: " . $haystack );
}

function t_lines( $file ) {
	$out = array();
	if ( is_readable( $file ) ) {
		foreach ( file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
			$row = json_decode( $line, true );
			if ( is_array( $row ) ) {
				$out[] = $row;
			}
		}
	}
	return $out;
}

/** @return array[] The emails sent since t_clear(): to, subject, body. */
function t_mails() {
	return t_lines( TKWD_MAIL_LOG );
}

/** @return array|null The last email. */
function t_mail() {
	$mails = t_mails();
	return $mails ? end( $mails ) : null;
}

/** @return array[] The outgoing requests the helper answered: kind (hook, beat, dotorg), url, method, type, body. */
function t_http( $kind = null ) {
	$rows = t_lines( TKWD_HTTP_LOG );
	if ( null === $kind ) {
		return $rows;
	}
	return array_values(
		array_filter(
			$rows,
			static function ( $row ) use ( $kind ) {
				return $row['kind'] === $kind;
			}
		)
	);
}

function t_clear() {
	foreach ( array( TKWD_MAIL_LOG, TKWD_HTTP_LOG ) as $file ) {
		if ( file_exists( $file ) ) {
			unlink( $file );
		}
	}
}

function t_flag( $name, $value ) {
	$flags = get_option( 'tkwd_test', array() );
	$flags = is_array( $flags ) ? $flags : array();
	if ( null === $value ) {
		unset( $flags[ $name ] );
	} else {
		$flags[ $name ] = $value;
	}
	update_option( 'tkwd_test', $flags );
}

/** Back to a freshly activated plugin with default settings. */
function t_reset() {
	foreach ( TKWatchdog_Store::option_names() as $name ) {
		delete_option( $name );
	}
	delete_option( 'tkwd_test' );
	t_clear();
	wp_clear_scheduled_hook( TKWatchdog_Scheduler::HOOK );
	TKWatchdog_Settings::ensure_key();
	TKWatchdog_Events::snapshot();
	TKWatchdog_Scheduler::schedule();
}

function t_settings( array $changes ) {
	update_option( TKWatchdog_Settings::OPTION, array_merge( TKWatchdog_Settings::all(), $changes ) );
}

function t_run( $only = null, $source = 'cli', $force = false ) {
	return TKWatchdog_Runner::run( null === $only ? null : (array) $only, $source, $force );
}

function t_entry( $id ) {
	$all = TKWatchdog_Store::checks();
	return isset( $all[ $id ] ) ? $all[ $id ] : TKWatchdog_Store::entry_defaults();
}

function t_state( $key ) {
	$state = TKWatchdog_Store::state();
	return $state[ $key ];
}

function t_plugin( $slug, $active ) {
	if ( ! function_exists( 'activate_plugin' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$file = $slug . '/' . $slug . '.php';
	if ( $active ) {
		activate_plugin( $file );
	} else {
		deactivate_plugins( $file );
	}
}

/** After a web request changed what is stored: read it from the database again. */
function t_refresh() {
	wp_cache_flush();
}

/** @return array|null The last email whose subject contains the text. */
function t_mail_about( $text ) {
	foreach ( array_reverse( t_mails() ) as $mail ) {
		if ( false !== strpos( $mail['subject'], $text ) ) {
			return $mail;
		}
	}
	return null;
}
