<?php
/**
 * Sends through Microsoft 365 without a password: the person signs in on the page of Microsoft, with
 * an application of their own. Nothing of ours is in the middle.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_post_openplug_mail_microsoft', __NAMESPACE__ . '\\handle_microsoft' );
add_action( 'admin_post_openplug_mail_microsoft_leave', __NAMESPACE__ . '\\handle_microsoft_leave' );
add_action( 'admin_post', __NAMESPACE__ . '\\microsoft_back' );

// Only to send, and to know which mailbox it is. It can't read the messages.
const MICROSOFT_SCOPE = 'offline_access openid profile https://graph.microsoft.com/Mail.Send';

/**
 * Whether the first account signs in with Microsoft.
 *
 * @return bool
 */
function microsoft() {
	return 'microsoft' === value( 'signin' );
}

/**
 * Where Microsoft sends the person back. It allows no parameters in this address.
 *
 * @return string
 */
function microsoft_return() {
	return admin_url( 'admin-post.php' );
}

/**
 * What the keys kept here belong to: another application can't use them.
 *
 * @return string
 */
function microsoft_owner() {
	return 'microsoft|' . strtolower( trim( (string) value( 'ms_client' ) ) ) . '|' . microsoft_tenant();
}

/**
 * The organization, as Microsoft wants it in its addresses.
 *
 * @return string
 */
function microsoft_tenant() {
	$tenant = strtolower( trim( (string) value( 'ms_tenant' ) ) );
	return preg_match( '/^[a-z0-9.-]+$/', $tenant ) ? $tenant : 'common';
}

/**
 * The mailbox that is connected.
 *
 * @return array{email:string,time:int,error:string}|null
 */
function microsoft_account() {
	$kept = get_option( 'openplug_mail_microsoft' );
	return is_array( $kept ) && isset( $kept['owner'], $kept['refresh'] ) && md5( microsoft_owner() ) === $kept['owner'] ? $kept : null;
}

/**
 * Asks Microsoft for the keys.
 *
 * @param array $values What to send, besides who we are.
 * @return array|\WP_Error
 */
function ask_microsoft( array $values ) {
	$answer = wp_safe_remote_post(
		'https://login.microsoftonline.com/' . microsoft_tenant() . '/oauth2/v2.0/token',
		array(
			'timeout'     => 15,
			'redirection' => 0,
			'body'        => $values + array(
				'client_id'     => trim( (string) value( 'ms_client' ) ),
				'client_secret' => secret( 'ms_secret' ),
				'scope'         => MICROSOFT_SCOPE,
			),
		)
	);
	if ( is_wp_error( $answer ) ) {
		return new \WP_Error( 'microsoft_silent', 'Microsoft did not answer: ' . $answer->get_error_message() );
	}
	$found = json_decode( wp_remote_retrieve_body( $answer ), true );
	if ( is_array( $found ) && ! empty( $found['access_token'] ) && is_string( $found['access_token'] ) ) {
		return $found;
	}
	$code = is_array( $found ) && isset( $found['error'] ) ? text( $found['error'] ) : (string) wp_remote_retrieve_response_code( $answer );
	$more = is_array( $found ) && isset( $found['error_description'] ) ? strtok( text( $found['error_description'] ), "\r\n" ) : '';
	return new \WP_Error( 'microsoft_refused', valid_text( substr( 'Microsoft: ' . $code . ' ' . $more, 0, 500 ) ) );
}

/**
 * Keeps the keys Microsoft gave, encrypted.
 *
 * @param array $found Its answer.
 * @param array $kept  What there was.
 */
function keep_microsoft( array $found, array $kept = array() ) {
	$owner = microsoft_owner();
	$new   = array(
		'owner'  => md5( $owner ),
		'access' => encrypt( $found['access_token'], $owner ),
		'until'  => time() + ( isset( $found['expires_in'] ) ? (int) $found['expires_in'] : 3000 ),
		'error'  => '',
	);
	if ( ! empty( $found['refresh_token'] ) && is_string( $found['refresh_token'] ) ) {
		$new['refresh'] = encrypt( $found['refresh_token'], $owner );
	}
	update_option( 'openplug_mail_microsoft', array_merge( array( 'email' => '', 'time' => time() ), $kept, $new ), false );
}

/**
 * The key to send with, renewed when it is old.
 *
 * @param bool $renew Whether to renew it anyway.
 * @return string|\WP_Error
 */
function microsoft_key( $renew = false ) {
	$kept = microsoft_account();
	if ( ! $kept ) {
		return new \WP_Error( 'microsoft_missing', 'Microsoft: not signed in' );
	}
	$owner = microsoft_owner();
	if ( ! $renew && $kept['until'] > time() + 120 ) {
		$key = decrypt( $kept['access'], $owner );
		if ( '' !== $key ) {
			return $key;
		}
	}
	$refresh = decrypt( $kept['refresh'], $owner );
	if ( '' === $refresh ) {
		return new \WP_Error( 'microsoft_missing', 'Microsoft: not signed in' ); // The keys in wp-config.php changed.
	}
	$found = ask_microsoft(
		array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => $refresh,
		)
	);
	if ( is_wp_error( $found ) ) {
		if ( 'microsoft_refused' === $found->get_error_code() ) {
			$kept['error'] = $found->get_error_message();
			update_option( 'openplug_mail_microsoft', $kept, false );
		}
		return $found;
	}
	keep_microsoft( $found, $kept );
	return $found['access_token'];
}

/**
 * Hands a message to Microsoft.
 *
 * @param string $message The whole message, with its headers.
 * @return array{error:string,given:bool,code:string} given: it may have taken the message anyway.
 */
function give_to_microsoft( $message ) {
	$key = microsoft_key();
	for ( $try = 0; $try < 2; $try++ ) {
		if ( is_wp_error( $key ) ) {
			return array(
				'error' => $key->get_error_message(),
				'given' => false,
				'code'  => $key->get_error_code(),
			);
		}
		$answer = wp_safe_remote_post(
			'https://graph.microsoft.com/v1.0/me/sendMail',
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $key,
					'Content-Type'  => 'text/plain',
				),
				'body'        => base64_encode( $message ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- How Microsoft wants it.
			)
		);
		if ( is_wp_error( $answer ) ) {
			return array(
				'error' => 'Microsoft did not answer: ' . $answer->get_error_message(),
				// Without an answer nobody knows. When it was not even reached, we do.
				'given' => ! preg_match( '/resolve|connect to|refused|error (?:6|7|35)\b/i', $answer->get_error_message() ),
				'code'  => 'silent',
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $answer );
		if ( 401 === $code && ! $try ) {
			$key = microsoft_key( true );
			continue;
		}
		if ( $code >= 200 && $code < 300 ) {
			return array(
				'error' => '',
				'given' => true,
				'code'  => '',
			);
		}
		$found = json_decode( wp_remote_retrieve_body( $answer ), true );
		$name  = isset( $found['error']['code'] ) ? text( $found['error']['code'] ) : '';
		$said  = isset( $found['error']['message'] ) ? text( $found['error']['message'] ) : '';
		break;
	}
	return array(
		'error' => valid_text( substr( trim( 'Microsoft: ' . $code . ' ' . $name . ' ' . $said ), 0, 500 ) ),
		'given' => false,
		'code'  => $name,
	);
}

/**
 * Sends the person to the page of Microsoft.
 */
function handle_microsoft() {
	settings()->verify( 'openplug_mail_microsoft' );
	if ( '' === trim( (string) value( 'ms_client' ) ) || '' === secret( 'ms_secret' ) ) {
		settings()->finish( 'settings', __( 'First write the ID and the secret of your application, and save.', 'openplug-mail' ), 'error' );
	}
	$state = 'openplug-mail-' . wp_generate_password( 32, false );
	$proof = wp_generate_password( 64, false );
	set_transient( 'openplug_mail_state_' . get_current_user_id(), array( $state, $proof ), 15 * MINUTE_IN_SECONDS );
	$url = 'https://login.microsoftonline.com/' . microsoft_tenant() . '/oauth2/v2.0/authorize?' . http_build_query(
		array(
			'client_id'             => trim( (string) value( 'ms_client' ) ),
			'response_type'         => 'code',
			'redirect_uri'          => microsoft_return(),
			'response_mode'         => 'query',
			'scope'                 => MICROSOFT_SCOPE,
			'state'                 => $state,
			'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', $proof, true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- As the standard asks.
			'code_challenge_method' => 'S256',
			'prompt'                => 'select_account',
		) + array_filter( array( 'login_hint' => (string) value( 'from_email' ) ) ),
		'',
		'&',
		PHP_QUERY_RFC3986
	);
	wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- The page of Microsoft.
	exit;
}

/**
 * The person is back from Microsoft.
 */
function microsoft_back() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The state is a nonce, made for this person and used once.
	$state = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? wp_unslash( $_GET['state'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared.
	if ( 0 !== strpos( $state, 'openplug-mail-' ) ) {
		return;
	}
	$name = 'openplug_mail_state_' . get_current_user_id();
	$kept = get_transient( $name );
	delete_transient( $name );
	if ( ! current_user_can( capability() ) || ! is_array( $kept ) || ! hash_equals( $kept[0], $state ) ) {
		wp_die( esc_html__( 'This page is too old. Go back to the settings of the email, and press "Sign in with Microsoft" again.', 'openplug-mail' ), '', array( 'response' => 403 ) );
	}
	if ( empty( $_GET['code'] ) || ! is_string( $_GET['code'] ) ) {
		$said = isset( $_GET['error_description'] ) && is_string( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : '';
		$said = 'Microsoft: ' . ( isset( $_GET['error'] ) && is_string( $_GET['error'] ) ? sanitize_key( $_GET['error'] ) : '' ) . ' ' . substr( $said, 0, 400 );
		settings()->finish( 'settings', explain_error( $said, true ) . ' (' . esc_html( trim( $said ) ) . ')', 'error' );
	}
	$code = wp_unslash( $_GET['code'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- A key, sent back as it is.
	// phpcs:enable
	$found = ask_microsoft(
		array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'redirect_uri'  => microsoft_return(),
			'code_verifier' => $kept[1],
		)
	);
	if ( is_wp_error( $found ) ) {
		settings()->finish( 'settings', explain_error( $found->get_error_message(), true ) . ' (' . esc_html( $found->get_error_message() ) . ')', 'error' );
	}
	if ( empty( $found['refresh_token'] ) ) {
		settings()->finish( 'settings', __( 'Microsoft did not give a lasting permission. Sign in again, and accept everything it asks.', 'openplug-mail' ), 'error' );
	}
	// It came from Microsoft on a line of ours, so there is no signature to check: only the name is read.
	$parts = explode( '.', isset( $found['id_token'] ) ? text( $found['id_token'] ) : '' );
	$who   = isset( $parts[1] ) ? json_decode( (string) base64_decode( strtr( $parts[1], '-_', '+/' ) ), true ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	$email = '';
	foreach ( array( 'email', 'preferred_username', 'upn' ) as $key ) {
		$email = '' === $email && isset( $who[ $key ] ) && is_email( $who[ $key ] ) ? $who[ $key ] : $email;
	}
	keep_microsoft(
		$found,
		array(
			'email' => $email,
			'time'  => time(),
		)
	);
	if ( '' !== $email && '' === (string) value( 'from_email' ) && ! fixed( 'from_email' ) ) {
		settings()->update( array( 'from_email' => $email ) );
	}
	remember( '' );
	/* translators: %s: email address. */
	settings()->finish( 'test', sprintf( __( 'Connected as %s. Now send a test message.', 'openplug-mail' ), '' === $email ? 'Microsoft 365' : $email ) );
}

/**
 * Forgets the mailbox.
 */
function handle_microsoft_leave() {
	settings()->verify( 'openplug_mail_microsoft_leave' );
	delete_option( 'openplug_mail_microsoft' );
	settings()->finish( 'settings', __( 'Disconnected. To take the permission back on the side of Microsoft too, delete the application there.', 'openplug-mail' ) );
}

/**
 * Days left to the secret of the application, which Microsoft lets live two years at most.
 *
 * @return int|null Null when nobody wrote the date.
 */
function microsoft_days_left() {
	$until = (string) value( 'ms_until' );
	return preg_match( '/^\d{4}-\d\d-\d\d$/', $until ) ? (int) floor( ( strtotime( $until . ' UTC' ) - time() ) / DAY_IN_SECONDS ) : null;
}

/**
 * Cleans the date the secret ends.
 *
 * @param mixed  $value Submitted value.
 * @param string $old   Previous value.
 * @return string
 */
function clean_until( $value, $old ) {
	$value = is_string( $value ) ? trim( $value ) : '';
	if ( '' === $value ) {
		return '';
	}
	if ( preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $value, $part ) && checkdate( (int) $part[2], (int) $part[3], (int) $part[1] ) ) {
		return $value;
	}
	add_settings_error( 'openplug_mail', 'openplug_mail_until', __( 'Write the date as year-month-day, such as 2027-12-31.', 'openplug-mail' ) );
	return (string) $old;
}

/**
 * Hands over a new secret, encrypted before it is saved.
 *
 * @param mixed  $value Submitted value.
 * @param string $old   Previous value, encrypted.
 * @return string
 */
function clean_secret( $value, $old ) {
	$value = is_string( $value ) ? trim( $value ) : '';
	if ( preg_match( '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $value ) ) {
		add_settings_error( 'openplug_mail', 'openplug_mail_secret', __( 'This is the ID of the secret. Copy the other column, called Value: Microsoft shows it only once.', 'openplug-mail' ) );
		return (string) $old;
	}
	return '' === $value ? (string) $old : 'new:' . $value;
}

/**
 * What to do on the side of Microsoft, once.
 *
 * @return string[] Plain text.
 */
function microsoft_steps() {
	return array(
		__( 'Open entra.microsoft.com with the account that manages your organization. Go to Entra ID, App registrations, and press New registration.', 'openplug-mail' ),
		__( 'Give it a name, such as the one of your site. Under supported account types choose the first, only your organization.', 'openplug-mail' ),
		__( 'Under Redirect URI choose Web, and paste the address written here below. Press Register.', 'openplug-mail' ),
		__( 'Copy the Application (client) ID and the Directory (tenant) ID here in the settings.', 'openplug-mail' ),
		__( 'Go to Certificates & secrets, New client secret. Choose how long it lasts, press Add, and copy at once the Value, not the Secret ID. Write here its end date too, so that we tell you in time.', 'openplug-mail' ),
		__( 'Save the settings, then press Sign in with Microsoft, with the mailbox the site has to write from.', 'openplug-mail' ),
	);
}

/**
 * Prints the connection, and how to prepare it.
 */
function render_microsoft() {
	if ( ! microsoft() ) {
		return;
	}
	$kept  = microsoft_account();
	$ready = '' !== trim( (string) value( 'ms_client' ) ) && '' !== secret( 'ms_secret' );
	settings()->open_panel( __( 'Your Microsoft mailbox', 'openplug-mail' ), __( 'You sign in on the page of Microsoft. This site gets only the permission to send, and never sees your password nor your messages.', 'openplug-mail' ), false, 'openplug-group-microsoft' );
	echo '<div class="openplug-body">';
	if ( $kept && '' === $kept['error'] ) {
		/* translators: %s: email address. */
		echo '<p><span class="openplug-mood openplug-good">' . esc_html( sprintf( __( 'Connected as %s', 'openplug-mail' ), $kept['email'] ? $kept['email'] : 'Microsoft 365' ) ) . '</span></p>';
	} elseif ( $kept ) {
		echo '<p><span class="openplug-mood openplug-bad">' . esc_html__( 'Not connected any more', 'openplug-mail' ) . '</span></p><p>' . esc_html( explain_error( $kept['error'], true ) ) . '</p><p><code>' . esc_html( $kept['error'] ) . '</code></p>';
	}
	if ( $ready ) {
		settings()->open_form( 'openplug_mail_microsoft' );
		submit_button( $kept ? __( 'Sign in again', 'openplug-mail' ) : __( 'Sign in with Microsoft', 'openplug-mail' ), $kept && '' === $kept['error'] ? 'secondary' : 'primary', 'submit', false );
		echo '</form>';
	} else {
		echo '<p>' . esc_html__( 'Prepare it once, in five minutes: follow the steps here below, write the IDs and the secret in the settings and save. Then the button to sign in appears here.', 'openplug-mail' ) . '</p>';
	}
	if ( $kept ) {
		settings()->open_form( 'openplug_mail_microsoft_leave' );
		echo '<p><button type="submit" class="button-link button-link-delete" data-openplug-confirm="' . esc_attr__( 'Disconnect this mailbox? Email stops leaving until you sign in again.', 'openplug-mail' ) . '" data-openplug-yes="' . esc_attr__( 'Disconnect', 'openplug-mail' ) . '">' . esc_html__( 'Disconnect', 'openplug-mail' ) . '</button></p></form>';
	}
	echo '<details' . ( $ready ? '' : ' open' ) . '><summary>' . esc_html__( 'How to prepare it', 'openplug-mail' ) . '</summary>';
	render_guide( 'microsoft' );
	echo '<p>' . esc_html__( 'The address to paste under Redirect URI:', 'openplug-mail' ) . '</p><p>';
	settings()->copy( microsoft_return(), __( 'Copy the address', 'openplug-mail' ) );
	echo '</p>';
	if ( 0 !== strpos( microsoft_return(), 'https://' ) && 'localhost' !== wp_parse_url( microsoft_return(), PHP_URL_HOST ) ) {
		echo '<p><strong>' . esc_html__( 'Microsoft accepts only addresses that start with https. This site needs a certificate first: ask your hosting.', 'openplug-mail' ) . '</strong></p>';
	}
	echo '</details></div>';
	settings()->close_panel();
}
