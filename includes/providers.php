<?php
/**
 * Server settings of common mail providers.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Providers. "spf" is what their customers usually have in the SPF record of the domain,
 * "app" is where an app password is made, "dkim" the usual names of the key that signs their messages, "domains" are the free addresses only they can send from.
 *
 * @return array[]
 */
function providers() {
	$mailbox = __( 'Username: your whole email address. Password: the one of the mailbox.', 'openplug-mail' );
	$app     = __( 'Username: your whole email address. Password: not the usual one, but an app password, which you create in the security settings of your account.', 'openplug-mail' );
	$keys    = __( 'Username and password: the SMTP credentials shown in your account. The sender has to be verified there first.', 'openplug-mail' );
	return array(
		'aruba'     => array( 'Aruba', 'smtps.aruba.it', 465, 'ssl', $mailbox, 'spf' => '_spf.aruba.it' ),
		'fastmail'  => array( 'Fastmail', 'smtp.fastmail.com', 465, 'ssl', $app, 'spf' => 'spf.messagingengine.com', 'dkim' => array( 'fm1' ), 'domains' => array( 'fastmail.com' ), 'app' => 'https://app.fastmail.com/settings/security/devicekeys' ),
		'google'    => array( 'Gmail, Google Workspace', 'smtp.gmail.com', 587, 'tls', $app . ' ' . __( 'Two-step verification has to be on.', 'openplug-mail' ), 'spf' => '_spf.google.com', 'dkim' => array( 'google' ), 'domains' => array( 'gmail.com', 'googlemail.com' ), 'app' => 'https://myaccount.google.com/apppasswords' ),
		'hostinger' => array( 'Hostinger', 'smtp.hostinger.com', 465, 'ssl', $mailbox, 'spf' => '_spf.mail.hostinger.com', 'dkim' => array( 'hostingermail-a', 'hostingermail-b' ) ),
		'icloud'    => array( 'iCloud', 'smtp.mail.me.com', 587, 'tls', $app, 'spf' => 'icloud.com', 'domains' => array( 'icloud.com', 'me.com', 'mac.com' ), 'app' => 'https://account.apple.com/' ),
		'ionos'     => array( 'IONOS', 'smtp.ionos.com', 465, 'ssl', $mailbox ),
		'libero'    => array( 'Libero', 'smtp.libero.it', 465, 'ssl', $mailbox, 'domains' => array( 'libero.it' ) ),
		'microsoft' => array( 'Microsoft 365', 'smtp.office365.com', 587, 'tls', __( 'Better without a password: under "How to log in" choose "Sign in with Microsoft". With a password it works only if your administrator allows SMTP AUTH, which Microsoft is turning off.', 'openplug-mail' ), 'spf' => 'spf.protection.outlook.com', 'dkim' => array( 'selector1', 'selector2' ), 'domains' => array( 'outlook.com', 'hotmail.com', 'live.com', 'msn.com' ) ),
		'ovh'       => array( 'OVHcloud', 'smtp.mail.ovh.net', 465, 'ssl', $mailbox, 'spf' => 'mx.ovh.com' ),
		'register'  => array( 'Register.it', 'authsmtp.securemail.pro', 465, 'ssl', $mailbox ),
		'yahoo'     => array( 'Yahoo', 'smtp.mail.yahoo.com', 465, 'ssl', $app, 'domains' => array( 'yahoo.com', 'yahoo.it' ), 'app' => 'https://login.yahoo.com/account/security' ),
		'brevo'     => array( 'Brevo', 'smtp-relay.brevo.com', 587, 'tls', $keys ),
		'mailgun'   => array( 'Mailgun', 'smtp.mailgun.org', 587, 'tls', $keys . ' ' . __( 'For the European region the host is smtp.eu.mailgun.org.', 'openplug-mail' ) ),
		'postmark'  => array( 'Postmark', 'smtp.postmarkapp.com', 587, 'tls', $keys ),
		'sendgrid'  => array( 'SendGrid', 'smtp.sendgrid.net', 587, 'tls', __( 'Username: the word apikey. Password: your API key. The sender has to be verified there first.', 'openplug-mail' ) ),
	);
}

/**
 * Prints the menu that fills in the fields. It needs JavaScript; without, the fields are there.
 */
function render_providers() {
	if ( fixed( 'host' ) || microsoft() ) {
		return;
	}
	echo '<div class="hide-if-no-js">';
	settings()->open_panel( __( 'Your mail provider', 'openplug-mail' ), __( 'Choose it, and the server here below is filled in. Then enter username and password.', 'openplug-mail' ) );
	echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="openplug-provider">' . esc_html__( 'Provider', 'openplug-mail' ) . '</label></th><td><select id="openplug-provider" aria-describedby="openplug-provider-help"><option value="">' . esc_html__( 'Another one', 'openplug-mail' ) . '</option>';
	foreach ( providers() as $id => $provider ) {
		printf(
			'<option value="%s" data-host="%s" data-port="%d" data-encryption="%s" data-help="%s"%s>%s</option>',
			esc_attr( $id ),
			esc_attr( $provider[1] ),
			(int) $provider[2],
			esc_attr( $provider[3] ),
			esc_attr( $provider[4] ),
			selected( $provider[1], strtolower( (string) value( 'host' ) ), false ),
			esc_html( $provider[0] )
		);
	}
	echo '</select><p class="description" id="openplug-provider-help" aria-live="polite"></p></td></tr></table>';
	echo '<div class="openplug-body" id="openplug-guide-google"' . ( 'smtp.gmail.com' === strtolower( (string) value( 'host' ) ) ? '' : ' hidden' ) . '>';
	render_guide( 'google' );
	echo '</div>';
	settings()->close_panel();
	echo '</div>';
}
