<?php
/**
 * The first steps: an address, its password, a message to yourself.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Describes the first steps. See Settings::render_setup().
 *
 * @return array
 */
function setup_steps() {
	if ( array_filter( array_map( __NAMESPACE__ . '\\fixed', array( 'signin', 'host', 'port', 'encryption', 'auth', 'user', 'password', 'from_email' ) ) ) ) {
		return array(); // Who writes the server in wp-config.php needs no guide.
	}
	return array(
		'address'  => array(
			'short'  => __( 'Your address', 'openplug-mail' ),
			'title'  => __( 'Which address should your site write from?', 'openplug-mail' ),
			'text'   => esc_html__( 'An address of your own domain is best, such as info@example.com. We use it to find your mail server.', 'openplug-mail' ),
			'fields' => array(
				'from_email' => array(
					'label'       => __( 'Email address', 'openplug-mail' ),
					'help'        => '',
					'placeholder' => 'info@' . preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
				),
				'from_name'  => array(
					'label'       => __( 'Name people see', 'openplug-mail' ),
					'placeholder' => wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ),
				),
			),
			'save'   => __NAMESPACE__ . '\\save_address',
			'draft'  => true, // The site goes on as before until the password is right.
		),
		'password' => array(
			'short'      => __( 'Its password', 'openplug-mail' ),
			'title'      => __( 'Its password', 'openplug-mail' ),
			'text'       => esc_html__( 'It is stored encrypted, on this site only.', 'openplug-mail' ),
			'fields'     => array( 'password' => array( 'help' => '', 'when' => null ) ),
			'before'     => __NAMESPACE__ . '\\render_found',
			'more'       => array(
				'host',
				'encryption',
				'port',
				'user' => array( 'when' => null ),
			),
			'more_title' => __( 'Server and username', 'openplug-mail' ),
			'open'       => static function () {
				return '' === trim( (string) settings()->draft( 'host' ) );
			},
			'save'       => __NAMESPACE__ . '\\save_password',
			'button'     => __( 'Check and go on', 'openplug-mail' ),
		),
		'try'      => array(
			'short'  => __( 'A test', 'openplug-mail' ),
			'title'  => __( 'Send yourself a message', 'openplug-mail' ),
			'text'   => esc_html__( 'The server accepted your password. One message to be sure that it arrives.', 'openplug-mail' ),
			'render' => static function () {
				echo '<p><label for="openplug-to"><strong>' . esc_html__( 'Send it to', 'openplug-mail' ) . '</strong></label><br><input type="email" class="regular-text" id="openplug-to" name="to" value="' . esc_attr( wp_get_current_user()->user_email ) . '" required></p>';
			},
			'save'   => __NAMESPACE__ . '\\save_try',
			'button' => __( 'Send the message', 'openplug-mail' ),
			'done'   => __( 'Sent. Look in your inbox, and in the spam folder too. From now on your site sends through your mailbox.', 'openplug-mail' ),
		),
	);
}

/**
 * Finds who holds the mailboxes of a domain: from the free ones we know, then from the DNS.
 *
 * @param string $domain Domain.
 * @return array|null One of providers(), or null.
 */
function recognize( $domain ) {
	$all = providers();
	foreach ( $all as $provider ) {
		if ( isset( $provider['domains'] ) && in_array( $domain, $provider['domains'], true ) ) {
			return $provider;
		}
	}

	/**
	 * Provides the names of the servers that receive the email of a domain, instead of asking the DNS.
	 *
	 * @param string[]|null $servers Names, or null to ask.
	 * @param string        $domain  Domain.
	 */
	$servers = apply_filters( 'openplug_mail_mx_records', null, $domain );
	if ( null === $servers && function_exists( 'dns_get_record' ) ) {
		$found   = @dns_get_record( $domain, DNS_MX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- A failed lookup is a warning.
		$servers = is_array( $found ) ? wp_list_pluck( $found, 'target' ) : array();
	}
	$marks = array(
		'aruba'     => 'aruba\.it',
		'fastmail'  => 'messagingengine\.com',
		'google'    => 'google\.com|googlemail\.com',
		'hostinger' => 'hostinger\.(?:com|io)',
		'icloud'    => 'icloud\.com',
		'ionos'     => 'ionos\.[a-z.]+|kundenserver\.de|1and1\.[a-z.]+',
		'microsoft' => 'mail\.protection\.outlook\.com|mx\.microsoft',
		'ovh'       => 'ovh\.(?:net|com)',
		'register'  => 'register\.it|securemail\.pro',
	);
	foreach ( (array) $servers as $server ) {
		foreach ( $marks as $id => $names ) {
			if ( preg_match( '/(?:^|\.)(?:' . $names . ')\.?$/i', (string) $server ) ) {
				return $all[ $id ];
			}
		}
	}
	return null;
}

/**
 * First step: finds the server from the address.
 *
 * @param array $values from_email and from_name.
 * @return array|\WP_Error
 */
function save_address( array $values ) {
	if ( ! is_email( $values['from_email'] ) ) {
		return new \WP_Error( 'address', __( 'Write an email address, such as info@example.com.', 'openplug-mail' ) );
	}
	$domain   = strtolower( substr( strrchr( $values['from_email'], '@' ), 1 ) );
	if ( preg_match( '/^(?:outlook|hotmail|live|msn)\.[a-z.]+$/', $domain ) ) {
		return new \WP_Error( 'address', __( 'Microsoft does not take a password for personal Outlook.com and Hotmail addresses. Skip these steps, and in the settings choose "Sign in with Microsoft". Or use an address of your own domain, which is better for a site.', 'openplug-mail' ) );
	}
	$provider = recognize( $domain );
	if ( '' === $values['from_name'] ) {
		$values['from_name'] = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	}
	$values['auth'] = 1;
	$values['user'] = $values['from_email'];
	if ( $provider ) {
		$values['host']       = $provider[1];
		$values['port']       = $provider[2];
		$values['encryption'] = $provider[3];
	} elseif ( settings()->draft( 'from_email' ) !== $values['from_email'] ) {
		$values['host'] = ''; // The server of the address before.
	}
	return $values;
}

/**
 * Says what was found from the address, before asking the password.
 */
function render_found() {
	$host = trim( (string) settings()->draft( 'host' ) );
	$name = '';
	$help = '';
	foreach ( providers() as $provider ) {
		if ( $provider[1] === $host ) {
			$name = $provider[0];
			$help = isset( $provider['app'] ) ? $provider['app'] : '';
		}
	}
	if ( '' === $host ) {
		echo '<p>' . esc_html__( 'We could not tell who holds this mailbox. Your mail provider lists the server under "SMTP" or "outgoing mail": write it here below.', 'openplug-mail' ) . '</p>';
		return;
	}
	/* translators: 1: email address, 2: name of a provider or of a server. */
	echo '<div class="openplug-found"><span class="openplug-mood openplug-good"></span><p>' . esc_html( sprintf( __( '%1$s seems to be at %2$s. The password goes only there.', 'openplug-mail' ), settings()->draft( 'user' ), $name ? $name : $host ) ) . '</p></div>';
	if ( 'smtp.office365.com' === $host ) {
		echo '<p>' . esc_html__( 'Microsoft is turning passwords off. It is better to sign in on their page: no password is kept here, and it goes on working.', 'openplug-mail' ) . ' <a href="' . esc_url( settings()->url( 'settings' ) ) . '">' . esc_html__( 'Choose "Sign in with Microsoft" in the settings', 'openplug-mail' ) . '</a></p><p>' . esc_html__( 'To try with the password anyway, write the one you read this mailbox with. Your administrator has to allow it: the setting is called SMTP AUTH.', 'openplug-mail' ) . '</p>';
	} elseif ( $help ) {
		echo '<p>' . esc_html__( 'Your usual password does not work here. You need an app password: a second password made only for this site. Create it in your account, then paste it below.', 'openplug-mail' ) . ' <a href="' . esc_url( $help ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Create an app password', 'openplug-mail' ) . '</a></p>';
		if ( 'smtp.gmail.com' === $host ) {
			render_guide( 'google' );
		}
	} else {
		echo '<p>' . esc_html__( 'Use the password you read this mailbox with.', 'openplug-mail' ) . '</p>';
	}
}

/**
 * Second step: logs in to the server, without sending anything.
 *
 * @param array $values password, host, encryption, port, user.
 * @return array|\WP_Error
 */
function save_password( array $values ) {
	foreach ( array( 'host', 'port', 'encryption', 'user' ) as $key ) {
		$values += array( $key => settings()->draft( $key ) );
	}
	if ( '' === $values['host'] ) {
		return new \WP_Error( 'host', __( 'Write the name of the mail server. It looks like smtp.example.com.', 'openplug-mail' ) );
	}
	$password = '';
	if ( 0 === strpos( (string) $values['password'], 'new:' ) ) {
		$password = substr( $values['password'], 4 );
	} elseif ( server( $values ) === server( array() ) ) {
		$password = (string) value( 'password' ); // The one saved goes only to the server it was saved for.
	}
	if ( '' === $password ) {
		return new \WP_Error( 'password', __( 'Write the password of the mailbox.', 'openplug-mail' ) );
	}
	$error = try_login( $values['host'], (int) $values['port'], $values['encryption'], $values['user'], $password );
	if ( '' !== $error ) {
		return new \WP_Error( 'login', explain_error( $error, true ) );
	}
	return $values;
}

/**
 * Third step: a real message.
 *
 * @return true|\WP_Error
 */
function save_try() {
	$to = isset( $_POST['to'] ) && is_string( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked by handle_setup().
	if ( ! is_email( $to ) ) {
		return new \WP_Error( 'to', __( 'This is not a valid address.', 'openplug-mail' ) );
	}
	$result = send_test( $to );
	if ( ! $result['ok'] ) {
		return new \WP_Error( 'send', explain( array( 'steps' => true ) + $result ) );
	}
	return $result['taken'] ? new \WP_Error( 'taken', __( 'The message left, but not through your mail server: another plugin changes how email is sent. Deactivate that one, then try again.', 'openplug-mail' ) ) : true;
}
