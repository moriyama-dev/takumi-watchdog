<?php
/**
 * Is there room left on the disk, and can WordPress write to it?
 *
 * A full disk does not announce itself. Uploads fail, updates stop half
 * way, the database refuses to save, and sessions break.
 *
 * On shared hosting the number PHP reports is often that of the whole
 * machine rather than of the account, so a quota that is nearly used up
 * can go unnoticed here. The second half of the check - can the uploads
 * folder be written to - catches the moment it bites.
 *
 * @package TakumiWatchdog
 */

defined( 'ABSPATH' ) || exit;

class TKWatchdog_Check_Disk extends TKWatchdog_Check {

	const CRITICAL_BYTES = 250 * MB_IN_BYTES;
	const WARNING_BYTES  = GB_IN_BYTES;

	public function id() {
		return 'disk';
	}

	public function label() {
		return __( 'Disk space', 'takumi-watchdog' );
	}

	public function description() {
		return __( 'The server has room left, and WordPress can write to the uploads folder.', 'takumi-watchdog' );
	}

	public function interval() {
		return HOUR_IN_SECONDS;
	}

	public function run() {
		$uploads = wp_upload_dir( null, false );
		$folder  = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';

		if ( ! empty( $uploads['error'] ) || ( '' !== $folder && is_dir( $folder ) && ! wp_is_writable( $folder ) ) ) {
			return $this->problem(
				self::CRITICAL,
				__( 'WordPress cannot write to the uploads folder', 'takumi-watchdog' ),
				__( 'Uploading images and files fails, and so does anything a plugin tries to save there.', 'takumi-watchdog' ),
				__( 'Either the disk or the account\'s quota is full, or the permissions of the folder were changed. Your host can tell which, and fix it.', 'takumi-watchdog' ),
				array( 'not_writable' )
			);
		}

		$free = null;
		if ( function_exists( 'disk_free_space' ) ) {
			$read = @disk_free_space( ABSPATH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not allowed on every host; then there is simply no number.
			$free = false === $read ? null : (float) $read;
		}

		/**
		 * Filters the free disk space the check works with.
		 *
		 * @param float|null $free Bytes, or null when PHP could not tell.
		 */
		$free = apply_filters( 'tkwatchdog_disk_free', $free );

		if ( null === $free ) {
			return $this->ok( __( 'The uploads folder is writable. This server does not tell PHP how much space is left.', 'takumi-watchdog' ) );
		}

		$free = (float) $free;
		$data = array( 'free' => $free );
		if ( $free >= self::WARNING_BYTES ) {
			/* translators: %s: amount of disk space, e.g. "12 GB" */
			return $this->ok( sprintf( __( '%s free.', 'takumi-watchdog' ), size_format( $free ) ), $data );
		}

		return $this->problem(
			$free < self::CRITICAL_BYTES ? self::CRITICAL : self::WARNING,
			/* translators: %s: amount of disk space, e.g. "180 MB" */
			sprintf( __( 'Only %s of disk space left', 'takumi-watchdog' ), size_format( $free ) ),
			__( 'When the disk is full, uploads fail, updates stop half way and the database can no longer save.', 'takumi-watchdog' ),
			__( 'Delete old backups, logs and cache files, or ask your host for more space. Backups kept on the same server are the most common cause.', 'takumi-watchdog' ),
			array( 'low' ),
			$data
		);
	}
}
