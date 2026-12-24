<?php
/**
 * What comes here from other plugins. The page that does it is in move.php.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * The mail server written in another plugin. Its password is never read: the person writes it again.
 *
 * @return array[] See sdk/INTERFACE.md.
 */
function moves() {
	$moves = array();
	$ready = '' !== trim( (string) value( 'host' ) ) || microsoft();
	foreach ( mail_plugins() as $id => $plugin ) {
		$found = $ready ? array() : their_server( $id );
		if ( $found ) {
			$moves[ $id ] = array(
				'name'   => $plugin[0],
				'files'  => $plugin[1],
				/* translators: %s: name of a mail server. */
				'what'   => sprintf( __( 'The mail server, %s', 'openplug-mail' ), $found['host'] ),
				'left'   => 1,
				'own'    => true,
				'said'   => __( 'Address, server and user are filled in. You write the password again: we don’t read it from other plugins.', 'openplug-mail' ),
				'url'    => wp_nonce_url( admin_url( 'admin-post.php?action=openplug_mail_take&from=' . $id ), 'openplug_mail_take' ),
				'button' => __( 'Write the password', 'openplug-mail' ),
			);
		} else {
			$moves += Move::same( array( $plugin[0] => $plugin[1] ), $ready ? __( 'OPMail already has its mail server. Turn the other one off, then send a test.', 'openplug-mail' ) : __( 'It sends with an account that needs signing in, which can’t be copied. Set up OPMail first, then turn it off.', 'openplug-mail' ) );
		}
	}
	return $moves;
}

/**
 * The plugins whose mail server can be read.
 *
 * @return array[] Name and main files, by ID.
 */
function mail_plugins() {
	return array(
		'wp-mail-smtp' => array( 'WP Mail SMTP', array( 'wp-mail-smtp/wp_mail_smtp.php', 'wp-mail-smtp-pro/wp_mail_smtp.php' ) ),
		'easy-wp-smtp' => array( 'Easy WP SMTP', array( 'easy-wp-smtp/easy-wp-smtp.php' ) ),
		'fluent-smtp'  => array( 'FluentSMTP', array( 'fluent-smtp/fluent-smtp.php' ) ),
		'post-smtp'    => array( 'Post SMTP', array( 'post-smtp/postman-smtp.php' ) ),
		'smtp-mailer'  => array( 'SMTP Mailer', array( 'smtp-mailer/main.php' ) ),
	);
}

/**
 * The server another plugin sends with.
 *
 * @param string $id See mail_plugins().
 * @return array Our settings, without the password. Empty when it has none, or sends in another way.
 */
function their_server( $id ) {
	$dig = static function ( $from, ...$path ) {
		foreach ( $path as $key ) {
			$from = is_array( $from ) && isset( $from[ $key ] ) ? $from[ $key ] : '';
		}
		return is_scalar( $from ) ? trim( (string) $from ) : '';
	};
	$all = array();
	if ( 'wp-mail-smtp' === $id || 'easy-wp-smtp' === $id ) {
		$from = get_option( 'wp-mail-smtp' === $id ? 'wp_mail_smtp' : 'easy_wp_smtp' );
		if ( 'smtp' === $dig( $from, 'mail', 'mailer' ) ) {
			$all = array( $dig( $from, 'smtp', 'host' ), $dig( $from, 'smtp', 'port' ), $dig( $from, 'smtp', 'encryption' ), $dig( $from, 'smtp', 'user' ), $dig( $from, 'mail', 'from_email' ), $dig( $from, 'mail', 'from_name' ) );
		} elseif ( 'easy-wp-smtp' === $id ) { // As it was before its version 2.
			$from = get_option( 'swpsmtp_options' );
			$all  = array( $dig( $from, 'smtp_settings', 'host' ), $dig( $from, 'smtp_settings', 'port' ), $dig( $from, 'smtp_settings', 'type_encryption' ), $dig( $from, 'smtp_settings', 'username' ), $dig( $from, 'from_email_field' ), $dig( $from, 'from_name_field' ) );
		}
	} elseif ( 'fluent-smtp' === $id ) {
		$from = get_option( 'fluentmail-settings' );
		$main = $dig( $from, 'misc', 'default_connection' );
		$one  = isset( $from['connections'][ $main ]['provider_settings'] ) ? $from['connections'][ $main ]['provider_settings'] : array();
		if ( 'smtp' === $dig( $one, 'provider' ) ) {
			$all = array( $dig( $one, 'host' ), $dig( $one, 'port' ), $dig( $one, 'encryption' ), $dig( $one, 'username' ), $dig( $one, 'sender_email' ), $dig( $one, 'sender_name' ) );
		}
	} elseif ( 'post-smtp' === $id ) {
		$from = get_option( 'postman_options' );
		if ( 'smtp' === $dig( $from, 'transport_type' ) && 'oauth2' !== $dig( $from, 'auth_type' ) ) {
			$all = array( $dig( $from, 'hostname' ), $dig( $from, 'port' ), $dig( $from, 'enc_type' ), $dig( $from, 'basic_auth_username' ), $dig( $from, 'sender_email' ), $dig( $from, 'sender_name' ) );
		}
	} elseif ( 'smtp-mailer' === $id ) {
		$from = get_option( 'smtp_mailer_options' );
		$all  = array( $dig( $from, 'smtp_host' ), $dig( $from, 'smtp_port' ), $dig( $from, 'type_of_encryption' ), $dig( $from, 'smtp_username' ), $dig( $from, 'from_email' ), $dig( $from, 'from_name' ) );
	}
	if ( ! $all || ! preg_match( '/^[a-z0-9.-]+$/i', $all[0] ) || 'localhost' === $all[0] ) {
		return array();
	}
	return array(
		'host'       => strtolower( $all[0] ),
		'port'       => (int) $all[1] ? (int) $all[1] : 587,
		'encryption' => in_array( strtolower( $all[2] ), array( 'tls', 'ssl' ), true ) ? strtolower( $all[2] ) : 'none',
		'user'       => sanitize_text_field( $all[3] ),
		'from_email' => (string) sanitize_email( $all[4] ),
		'from_name'  => sanitize_text_field( $all[5] ),
	);
}

add_action(
	'admin_post_openplug_mail_take',
	static function () {
		settings()->verify( 'openplug_mail_take' );
		$from  = isset( $_GET['from'] ) ? sanitize_key( $_GET['from'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
		$found = isset( mail_plugins()[ $from ] ) ? their_server( $from ) : array();
		if ( ! $found ) {
			settings()->finish( '', __( 'No mail server was found there. Nothing has changed.', 'openplug-mail' ), 'info' );
		}
		settings()->update( array( '_draft' => $found ) ); // The site sends as before until the password is right.
		settings()->finish( '', '', 'success', array( 'setup' => 'password' ) );
	}
);
