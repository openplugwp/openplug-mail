<?php
/**
 * Keeps the attachments of the messages in the list, so that they can be sent again complete.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

// The most one message can bring here. Mail servers rarely take more.
const FILES_MOST = 25 * MB_IN_BYTES;

/**
 * The folder with the attachments. Its name can't be guessed, because not every server respects
 * the file that closes it.
 *
 * @param bool $make Whether to make it.
 * @return string Path, or empty.
 */
function files_folder( $make = false ) {
	$name = (string) get_option( 'openplug_mail_folder' );
	if ( ! preg_match( '/^openplug-mail-[A-Za-z0-9]{24}$/', $name ) ) {
		if ( ! $make ) {
			return '';
		}
		$name = 'openplug-mail-' . wp_generate_password( 24, false );
		update_option( 'openplug_mail_folder', $name, false );
	}
	$uploads = wp_upload_dir( null, false );
	$folder  = trailingslashit( $uploads['basedir'] ) . $name;
	if ( $make && ! is_dir( $folder ) ) {
		if ( ! wp_mkdir_p( $folder ) ) {
			return '';
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Two small files in our own folder.
		file_put_contents( $folder . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		file_put_contents( $folder . '/index.php', "<?php\n// Nothing to see.\n" );
		// phpcs:enable
	}
	return is_dir( $folder ) ? $folder : '';
}

/**
 * Files of a message, as WordPress takes them.
 *
 * @param array $mail Data from wp_mail().
 * @return array[] kind (attachments or embeds), key, name and path.
 */
function files_of( array $mail ) {
	$files = array();
	foreach ( array( 'attachments', 'embeds' ) as $kind ) {
		foreach ( split( isset( $mail[ $kind ] ) ? $mail[ $kind ] : array(), "\n" ) as $key => $path ) {
			$files[] = array(
				'kind' => $kind,
				'key'  => $key,
				'name' => 'attachments' === $kind && is_string( $key ) && '' !== $key ? str_replace( array( "\r", "\n" ), ' ', $key ) : wp_basename( $path ),
				'path' => $path,
			);
		}
	}
	return $files;
}

/**
 * Copies the files of a message here: who made them often deletes them right after.
 *
 * @param array $mail Data from wp_mail().
 * @return string|null What to write in the list, empty when there are none, null when they can't be kept.
 */
function keep_files( array $mail ) {
	$files = files_of( $mail );
	if ( ! $files ) {
		return '';
	}
	$total = 0;
	foreach ( $files as $file ) {
		if ( false !== strpos( $file['path'], '://' ) || ! is_file( $file['path'] ) || ! is_readable( $file['path'] ) ) {
			return null;
		}
		$total += (int) filesize( $file['path'] );
	}
	$folder = $total <= FILES_MOST ? files_folder( true ) : '';
	if ( '' === $folder ) {
		return null;
	}
	$kept = array();
	foreach ( $files as $file ) {
		$name = wp_generate_password( 40, false );
		if ( ! @copy( $file['path'], $folder . '/' . $name ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- A full disk is a warning.
			drop_files( (string) wp_json_encode( $kept ) );
			return null;
		}
		$kept[] = array(
			'kind' => $file['kind'],
			'key'  => $file['key'],
			'name' => valid_text( $file['name'] ),
			'file' => $name,
		);
	}
	return (string) wp_json_encode( $kept );
}

/**
 * The files kept for a message.
 *
 * @param string $kept What is written in the list.
 * @return array[] As in files_of(), only those that are still there.
 */
function kept_files( $kept ) {
	$files  = '' === (string) $kept ? array() : json_decode( $kept, true );
	$folder = $files ? files_folder() : '';
	$found  = array();
	foreach ( '' !== $folder && is_array( $files ) ? $files : array() as $file ) {
		if ( isset( $file['file'], $file['name'], $file['kind'], $file['key'] ) && preg_match( '/^[A-Za-z0-9]{40}$/', $file['file'] ) && is_file( $folder . '/' . $file['file'] ) ) {
			$found[] = array( 'path' => $folder . '/' . $file['file'] ) + $file;
		}
	}
	return $found;
}

/**
 * Whether everything a message had is here.
 *
 * @param object $row Row of the log.
 * @return bool
 */
function files_complete( $row ) {
	$files = '' === (string) $row->files ? array() : json_decode( $row->files, true );
	return '' === $row->attachments || ( $files && count( $files ) === count( kept_files( $row->files ) ) );
}

/**
 * The files of a message, ready for wp_mail().
 *
 * @param object $row  Row of the log.
 * @param string $kind attachments or embeds.
 * @return array Name => path.
 */
function files_to_send( $row, $kind ) {
	$ready = array();
	foreach ( kept_files( $row->files ) as $file ) {
		if ( $kind !== $file['kind'] ) {
			continue;
		}
		if ( 'embeds' === $kind ) {
			$ready[ $file['key'] ] = $file['path']; // The text names them by this.
			continue;
		}
		$name = $file['name'];
		for ( $i = 2; isset( $ready[ $name ] ); $i++ ) {
			$name = $i . '-' . $file['name'];
		}
		$ready[ $name . ( is_numeric( $name ) ? ' ' : '' ) ] = $file['path']; // A name of only digits would count as none.
	}
	return $ready;
}

/**
 * Deletes the files of a message.
 *
 * @param string $kept What is written in the list.
 */
function drop_files( $kept ) {
	foreach ( kept_files( $kept ) as $file ) {
		wp_delete_file( $file['path'] );
	}
}

/**
 * Deletes messages from the list, with their files.
 *
 * @param string $where  Condition, with the signs of prepare().
 * @param mixed  ...$values Its values.
 * @return int How many.
 */
function forget( $where, ...$values ) {
	global $wpdb;
	// phpcs:disable WordPress.DB -- The condition is written by us, and prepared here.
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT files FROM %i WHERE files <> '' AND $where", table(), ...$values ) ) as $kept ) {
		drop_files( $kept );
	}
	return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE $where", table(), ...$values ) );
	// phpcs:enable
}

/**
 * Hands one file of a message to who reads the list.
 */
function handle_file() {
	// phpcs:disable WordPress.Security.NonceVerification -- Checked here below.
	$id     = isset( $_GET['id'] ) && is_scalar( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
	$number = isset( $_GET['file'] ) && is_scalar( $_GET['file'] ) ? absint( $_GET['file'] ) : 0;
	// phpcs:enable
	check_admin_referer( 'openplug_mail_file_' . $id );
	if ( ! current_user_can( capability() ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'openplug-mail' ), '', array( 'response' => 403 ) );
	}
	$row   = get_row( $id );
	$files = $row ? kept_files( $row->files ) : array();
	if ( ! isset( $files[ $number ] ) ) {
		wp_die( esc_html__( 'This file is not here any more.', 'openplug-mail' ), '', array( 'response' => 404 ) );
	}
	while ( ob_get_level() ) {
		ob_end_clean();
	}
	nocache_headers();
	// Always as a file to save: opened in the page, it could act as the person who looks at it.
	header( 'Content-Type: application/octet-stream' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Length: ' . filesize( $files[ $number ]['path'] ) );
	header( "Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode( wp_basename( $files[ $number ]['name'] ) ) );
	readfile( $files[ $number ]['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit;
}
