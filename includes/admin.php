<?php
/**
 * Settings, test and log pages.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_post_openplug_mail_test', __NAMESPACE__ . '\\handle_test' );
add_action( 'admin_post_openplug_mail_waiting', __NAMESPACE__ . '\\handle_waiting' );
add_action( 'admin_post_openplug_mail_try_alert', __NAMESPACE__ . '\\handle_try_alert' );
add_action( 'admin_post_openplug_mail_forward', __NAMESPACE__ . '\\handle_forward' );
add_action( 'admin_post_openplug_mail_file', __NAMESPACE__ . '\\handle_file' );
add_action( 'admin_post_openplug_mail_report', __NAMESPACE__ . '\\handle_report' );
add_action( 'admin_post_openplug_mail_empty', __NAMESPACE__ . '\\handle_empty' );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue' );

/**
 * Loads the script of the page.
 */
function enqueue() {
	if ( settings()->is_here() ) {
		wp_enqueue_script( 'openplug-mail', plugins_url( 'assets/settings.js', __DIR__ ), array(), VERSION, true );
	}
}

/**
 * Cleans the name of the server: people paste it with protocol and port.
 *
 * @param mixed  $value Submitted value.
 * @param string $old   Previous value.
 * @return string
 */
function clean_host( $value, $old ) {
	$host = is_string( $value ) ? strtolower( trim( $value ) ) : '';
	$host = preg_replace( array( '#^[a-z]+://#', '#/.*$#', '#^([^:\[\]]+):\d+$#' ), array( '', '', '$1' ), $host );
	if ( '' === $host || preg_match( '/^(?:[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?|\[[0-9a-f:.]+\])$/', $host ) ) {
		return $host;
	}
	add_settings_error( 'openplug_mail', 'openplug_mail_host', __( 'This is not the name of a server. It looks like smtp.example.com.', 'openplug-mail' ) );
	return (string) $old;
}

/**
 * Cleans the address of the sender.
 *
 * @param mixed  $value Submitted value.
 * @param string $old   Previous value.
 * @return string
 */
function clean_sender( $value, $old ) {
	$email = is_string( $value ) ? trim( $value ) : '';
	if ( '' === $email || is_email( $email ) ) {
		return $email;
	}
	add_settings_error( 'openplug_mail', 'openplug_mail_sender', __( 'The address of the sender is not valid.', 'openplug-mail' ) );
	return (string) $old;
}

/**
 * Hands over a new password, which protect_password() encrypts before it is saved. An empty field
 * keeps the one there is.
 *
 * @param mixed  $value Submitted value.
 * @param string $old   Previous value, encrypted.
 * @return string
 */
function clean_password( $value, $old ) {
	$value = is_string( $value ) ? trim( $value ) : '';
	if ( preg_match( '/^[a-z]{4}(?: [a-z]{4}){3}$/', $value ) ) {
		$value = str_replace( ' ', '', $value ); // App passwords are shown in groups, for reading.
	}
	return '' === $value ? (string) $old : 'new:' . $value;
}

/**
 * Cleans the address of a chat. An empty field keeps the one there is.
 *
 * @param mixed  $value Submitted value.
 * @param string $old   Previous value, encrypted.
 * @return string
 */
function clean_alert_url( $value, $old ) {
	$url = is_string( $value ) ? esc_url_raw( trim( $value ), array( 'https' ) ) : '';
	if ( is_string( $value ) && '' !== trim( $value ) && '' === $url ) {
		add_settings_error( 'openplug_mail', 'openplug_mail_alert', __( 'The address of the chat has to start with https://', 'openplug-mail' ) );
	}
	return '' === $url ? (string) $old : 'new:' . $url;
}

/**
 * Cleans the token of a bot, in the same way.
 *
 * @param mixed  $value Submitted value.
 * @param string $old   Previous value, encrypted.
 * @return string
 */
function clean_alert_token( $value, $old ) {
	$token = is_string( $value ) ? trim( $value ) : '';
	if ( '' !== $token && ! preg_match( '/^\d+:[\w-]+$/', $token ) ) {
		add_settings_error( 'openplug_mail', 'openplug_mail_alert', __( 'This is not the token of a bot. It looks like 123456:ABC-def.', 'openplug-mail' ) );
		return (string) $old;
	}
	return '' === $token ? (string) $old : 'new:' . $token;
}

/**
 * Takes out of a section what wp-config.php fixes, and lists it in the text.
 *
 * @param array $section Section.
 * @return array
 */
function without_fixed( array $section ) {
	$fixed = array();
	foreach ( $section['fields'] as $key => $field ) {
		if ( fixed( $key ) ) {
			$shown = '';
			if ( 'password' !== $field['type'] ) { // Any of them: a token is a password too.
				$shown = 'checkbox' === $field['type'] ? ( value( $key ) ? __( 'yes', 'openplug-mail' ) : __( 'no', 'openplug-mail' ) ) : (string) value( $key );
				$shown = ': <code>' . esc_html( $shown ) . '</code>';
			}
			$fixed[] = esc_html( $field['label'] ) . $shown;
			unset( $section['fields'][ $key ] );
		} elseif ( isset( $field['when'] ) && fixed( key( $field['when'] ) ) ) {
			unset( $section['fields'][ $key ]['when'] ); // The setting it depends on is not on the page.
		}
	}
	if ( $fixed ) {
		$section['text'] = ( isset( $section['text'] ) ? $section['text'] . '</p><p>' : '' ) . esc_html__( 'Set in wp-config.php:', 'openplug-mail' ) . ' ' . implode( ', ', $fixed ) . '.';
	}
	return $section;
}

/**
 * Describes the settings page.
 *
 * @return array
 */
function settings_page() {
	$page = array(
		'name'       => 'OPMail',
		'title'      => __( 'Email', 'openplug-mail' ),
		'menu'       => __( 'Email', 'openplug-mail' ),
		'intro'      => esc_html__( 'Sends the email of WordPress through your own mail server, so it arrives, and keeps a list of what left.', 'openplug-mail' ),
		'capability' => capability(),
		'load'       => __NAMESPACE__ . '\\handle_log',
		'overview'   => __NAMESPACE__ . '\\overview',
		'setup'      => setup_steps(),
		'tabs'       => array(
			'log'      => array(
				'title'  => __( 'Messages', 'openplug-mail' ),
				'render' => __NAMESPACE__ . '\\render_log',
			),
			'test'     => array(
				'title'  => __( 'Test', 'openplug-mail' ),
				'render' => __NAMESPACE__ . '\\render_test',
			),
			'settings' => array(
				'title'    => __( 'Settings', 'openplug-mail' ),
				'before'   => static function () {
					render_microsoft();
					render_providers();
				},
				'sections' => array(
					array(
						'title'  => __( 'Mail server', 'openplug-mail' ),
						'text'   => __( 'Your mail provider lists these under SMTP. Without a server, WordPress sends as it always did.', 'openplug-mail' ),
						'fields' => array(
							'signin'     => array(
								'local'   => true, // Not for another site.
								'type'    => 'radio',
								'label'   => __( 'How to log in', 'openplug-mail' ),
								'options' => array(
									'password'  => __( 'With a username and a password', 'openplug-mail' ),
									'microsoft' => array( __( 'Sign in with Microsoft', 'openplug-mail' ), __( 'For Microsoft 365 and Outlook.com, which are turning passwords off. You prepare it once, in five minutes.', 'openplug-mail' ) ),
								),
							),
							'ms_client'  => array(
								'local'       => true, // Not for another site.
								'type'        => 'text',
								'label'       => __( 'Application (client) ID', 'openplug-mail' ),
								'placeholder' => '00000000-0000-0000-0000-000000000000',
								'help'        => __( 'Save the settings with this and the secret: the button to sign in then appears at the top, with the steps to get them.', 'openplug-mail' ),
								'when'        => array( 'signin' => array( 'microsoft' ) ),
							),
							'ms_tenant'  => array(
								'local' => true, // Not for another site.
								'type'  => 'text',
								'label' => __( 'Directory (tenant) ID', 'openplug-mail' ),
								'help'  => __( 'Empty only for an application open to every organization, or to personal accounts.', 'openplug-mail' ),
								'when'  => array( 'signin' => array( 'microsoft' ) ),
							),
							'ms_secret'  => array(
								'type'     => 'password',
								'label'    => __( 'Secret of the application', 'openplug-mail' ),
								'help'     => __( 'The column called Value, not the Secret ID. Stored encrypted.', 'openplug-mail' ),
								'sanitize' => __NAMESPACE__ . '\\clean_secret',
								'when'     => array( 'signin' => array( 'microsoft' ) ),
							),
							'ms_until'   => array(
								'local'       => true, // Not for another site.
								'type'        => 'text',
								'label'       => __( 'Last day of the secret', 'openplug-mail' ),
								'placeholder' => '2027-12-31',
								'help'        => __( 'Microsoft shows it next to the secret. We tell you a month before, so that email does not stop.', 'openplug-mail' ),
								'sanitize'    => __NAMESPACE__ . '\\clean_until',
								'when'        => array( 'signin' => array( 'microsoft' ) ),
							),
							'host'       => array(
								'local' => true, // Not for another site.
								'when'  => array( 'signin' => array( 'password' ) ),
								'type'        => 'text',
								'label'       => __( 'Server', 'openplug-mail' ),
								'placeholder' => 'smtp.example.com',
								'sanitize'    => __NAMESPACE__ . '\\clean_host',
							),
							'encryption' => array(
								'local' => true, // Not for another site.
								'when'  => array( 'signin' => array( 'password' ) ),
								'type'    => 'radio',
								'label'   => __( 'Encryption', 'openplug-mail' ),
								'options' => array(
									'tls'  => __( 'TLS, usually on port 587', 'openplug-mail' ),
									'ssl'  => __( 'SSL, usually on port 465', 'openplug-mail' ),
									'none' => array( __( 'None, usually on port 25', 'openplug-mail' ), __( 'Password and messages travel in the clear.', 'openplug-mail' ) ),
								),
							),
							'port'       => array(
								'local' => true, // Not for another site.
								'when'  => array( 'signin' => array( 'password' ) ),
								'type'  => 'number',
								'label' => __( 'Port', 'openplug-mail' ),
								'min'   => 1,
								'max'   => 65535,
							),
							'auth'       => array(
								'local' => true, // Not for another site.
								'when'  => array( 'signin' => array( 'password' ) ),
								'type'  => 'checkbox',
								'label' => __( 'Login', 'openplug-mail' ),
								'text'  => __( 'The server asks for a username and password', 'openplug-mail' ),
							),
							'user'       => array(
								'local' => true, // Not for another site.
								'type'  => 'text',
								'label' => __( 'Username', 'openplug-mail' ),
								'help'  => __( 'Usually the whole email address.', 'openplug-mail' ),
								'when'  => array( 'signin' => array( 'password' ), 'auth' => array( 1 ) ),
							),
							'password'   => array(
								'type'     => 'password',
								'label'    => __( 'Password', 'openplug-mail' ),
								'help'     => __( 'Stored encrypted. To keep it out of the database, define <code>OPENPLUG_MAIL_PASSWORD</code> in wp-config.php.', 'openplug-mail' ),
								'sanitize' => __NAMESPACE__ . '\\clean_password',
								'when'     => array( 'signin' => array( 'password' ), 'auth' => array( 1 ) ),
							),
						),
					),
					array(
						'title'  => __( 'Sender', 'openplug-mail' ),
						'text'   => __( 'Who the messages come from, for the people who get them.', 'openplug-mail' ),
						'fields' => array(
							'from_email' => array(
								'local' => true, // Not for another site.
								'type'     => 'email',
								'label'    => __( 'Address of the sender', 'openplug-mail' ),
								'help'     => __( 'Use one that belongs to the account above, or messages may land in spam.', 'openplug-mail' ),
								'sanitize' => __NAMESPACE__ . '\\clean_sender',
							),
							'from_name'  => array(
								'local' => true, // Not for another site.
								'type'  => 'text',
								'label' => __( 'Name of the sender', 'openplug-mail' ),
							),
							'force_from' => array(
								'type'  => 'checkbox',
								'label' => __( 'Always this sender', 'openplug-mail' ),
								'text'  => __( 'Use it also when another plugin sets its own', 'openplug-mail' ),
								'help'  => __( 'Answers still go to the address the other plugin had chosen.', 'openplug-mail' ),
							),
						),
					),
					array(
						'title'  => __( 'List of the messages', 'openplug-mail' ),
						'text'   => __( 'To see what left, what did not, and why.', 'openplug-mail' ),
						'fields' => array(
							'log'       => array(
								'type'  => 'checkbox',
								'label' => __( 'Keep the list', 'openplug-mail' ),
								'text'  => __( 'Write down every message', 'openplug-mail' ),
							),
							'keep_body' => array(
								'type'  => 'checkbox',
								'label' => __( 'Text of the messages', 'openplug-mail' ),
								'text'  => __( 'Keep the text too, so messages can be read and sent again', 'openplug-mail' ),
								'help'  => __( 'Every administrator will be able to read them. Without it, the text is kept only for messages that did not leave, until they do. Messages with a password, a code to log in or a link to choose a new password are left out when they can be recognized.', 'openplug-mail' ),
								'when'  => array( 'log' => array( 1 ) ),
							),
							'keep_files' => array(
								'type'  => 'checkbox',
								'label' => __( 'Attachments', 'openplug-mail' ),
								'text'  => __( 'Keep the attachments too, so messages can be sent again complete', 'openplug-mail' ),
								'help'  => __( 'Invoices and documents of your customers then stay on this site, in a closed folder, for the days here below. Up to 25 MB for each message. Without it, they are kept only for messages that did not leave, until they do.', 'openplug-mail' ),
								'when'  => array( 'log' => array( 1 ), 'keep_body' => array( 1 ) ),
							),
							'days'      => array(
								'type'  => 'number',
								'label' => __( 'Delete messages after', 'openplug-mail' ),
								'after' => __( 'days', 'openplug-mail' ),
								'help'  => __( '0: they stay for good. In any case the list keeps the last 100,000.', 'openplug-mail' ),
								'min'   => 0,
								'max'   => 3650,
								'when'  => array( 'log' => array( 1 ) ),
							),
						),
					),
					array(
						'id'     => 'quiet',
						'title'  => __( 'Messages of WordPress', 'openplug-mail' ),
						'text'   => __( 'What WordPress writes by itself. Fewer useless messages, and the useful ones get read.', 'openplug-mail' ),
						'fields' => array(
							'quiet' => array(
								'type'    => 'checks',
								'label'   => __( 'Do not send', 'openplug-mail' ),
								'options' => quiet_choices(),
								'help'    => __( 'These always leave, because somebody needs them to log in or to stay safe: a forgotten password, a new account, a changed address or password to its owner, an error that stops the site, requests about personal data.', 'openplug-mail' ),
							),
						),
					),
					array(
						'id'     => 'report',
						'title'  => __( 'Report', 'openplug-mail' ),
						'text'   => __( 'How many messages left and failed, by email. For you, or for your client: it has only the numbers of the site.', 'openplug-mail' ),
						'fields' => array(
							'report'    => array(
								'type'    => 'radio',
								'label'   => __( 'Send it', 'openplug-mail' ),
								'options' => array(
									'off'   => __( 'Never', 'openplug-mail' ),
									'week'  => __( 'Every week', 'openplug-mail' ),
									'month' => __( 'Every month', 'openplug-mail' ),
								),
							),
							'report_to' => array(
								'local'    => true, // Not for another site.
								'type'     => 'text',
								'label'    => __( 'Send the report to', 'openplug-mail' ),
								'help'     => __( 'One address, or more with a comma between them. Empty means who gets the messages of OpenPlugWP, written in Home. The first leaves at the next new week or month: from the Test tab you can send one now.', 'openplug-mail' ),
								'sanitize' => __NAMESPACE__ . '\\clean_report_to',
								'when'     => array( 'report' => array( 'week', 'month' ) ),
							),
						),
					),
					array(
						'id'     => 'background',
						'title'  => __( 'Faster pages, and new tries', 'openplug-mail' ),
						'text'   => __( 'For shops, forms with many visitors, and mail servers that are slow or often busy.', 'openplug-mail' ),
						'fields' => array(
							'background' => array(
								'type'  => 'checkbox',
								'label' => __( 'Send in the background', 'openplug-mail' ),
								'text'  => __( 'Show the page first, then send', 'openplug-mail' ),
								'help'  => __( 'If the server does not take a message, it is tried again after 5 minutes, 30 minutes, 2 hours and 8 hours. Until it leaves it is in the list, with its text. Messages to log in never wait. The other plugins are told that the message left, even if later it does not: look at the list, or turn on the alerts.', 'openplug-mail' ),
							),
						),
					),
					array(
						'id'     => 'alert',
						'title'  => __( 'If email stops, tell me', 'openplug-mail' ),
						'text'   => __( 'A message in your chat when email stops leaving, and one when it works again. Once a day the site also tries to log in to your mail server.', 'openplug-mail' ),
						'fields' => array(
							'alert'       => array(
								'local' => true, // Not for another site.
								'type'    => 'cards',
								'label'   => __( 'Tell me on', 'openplug-mail' ),
								'options' => array(
									'off'      => array( __( 'Nowhere', 'openplug-mail' ), __( 'You see it only in the dashboard.', 'openplug-mail' ) ),
									'telegram' => array( 'Telegram' ),
									'slack'    => array( 'Slack' ),
									'discord'  => array( 'Discord' ),
									'web'      => array( __( 'Another service', 'openplug-mail' ), __( 'Any address that takes JSON.', 'openplug-mail' ) ),
								),
							),
							'alert_url'   => array(
								'type'     => 'password',
								'label'    => __( 'Address of the chat', 'openplug-mail' ),
								'help'     => __( 'In Slack and Discord it is called "incoming webhook": you create it in the settings of the channel, and copy it here. Whoever has it can write there, so it is stored encrypted.', 'openplug-mail' ),
								'sanitize' => __NAMESPACE__ . '\\clean_alert_url',
								'when'     => array( 'alert' => array( 'slack', 'discord', 'web' ) ),
							),
							'alert_token' => array(
								'type'     => 'password',
								'label'    => __( 'Token of your bot', 'openplug-mail' ),
								'help'     => __( 'In Telegram write /newbot to @BotFather and follow it: at the end it gives you a token. Paste it here and save, then go to the Test tab: it tells you how to join.', 'openplug-mail' ),
								'sanitize' => __NAMESPACE__ . '\\clean_alert_token',
								'when'     => array( 'alert' => array( 'telegram' ) ),
							),
							'alert_chat'  => array(
								'local' => true, // Not for another site.
								'type'  => 'text',
								'label' => __( 'Number of the chat', 'openplug-mail' ),
								'help'  => __( 'Leave it empty: it is found from the Test tab.', 'openplug-mail' ),
								'when'  => array( 'alert' => array( 'telegram' ) ),
							),
						),
					),
					array(
						'id'     => 'second',
						'title'  => __( 'A second account', 'openplug-mail' ),
						'text'   => __( 'For when the first one does not work, or for the messages of another address.', 'openplug-mail' ),
						'closed' => 'off' === value( 'second' ),
						'fields' => array(
							'second'      => array(
								'local' => true, // Not for another site.
								'type'    => 'radio',
								'label'   => __( 'Use it', 'openplug-mail' ),
								'options' => array(
									'off'    => __( 'Never', 'openplug-mail' ),
									'fail'   => array( __( 'When the first one does not take a message', 'openplug-mail' ), __( 'Best with another provider, so that they do not stop together.', 'openplug-mail' ) ),
									'sender' => array( __( 'For the messages of its address', 'openplug-mail' ), __( 'Such as orders, when your shop writes from an address of its own.', 'openplug-mail' ) ),
								),
							),
							'from_email2' => array(
								'local' => true, // Not for another site.
								'type'     => 'email',
								'label'    => __( 'Its address', 'openplug-mail' ),
								'help'     => __( 'When it replaces the first one, messages leave with this address, and answers still go to the usual one.', 'openplug-mail' ),
								'sanitize' => __NAMESPACE__ . '\\clean_sender',
								'when'     => array( 'second' => array( 'fail', 'sender' ) ),
							),
							'host2'       => array(
								'local' => true, // Not for another site.
								'type'        => 'text',
								'label'       => __( 'Server', 'openplug-mail' ),
								'placeholder' => 'smtp.example.com',
								'sanitize'    => __NAMESPACE__ . '\\clean_host',
								'when'        => array( 'second' => array( 'fail', 'sender' ) ),
							),
							'encryption2' => array(
								'local' => true, // Not for another site.
								'type'    => 'radio',
								'label'   => __( 'Encryption', 'openplug-mail' ),
								'options' => array(
									'tls'  => __( 'TLS, usually on port 587', 'openplug-mail' ),
									'ssl'  => __( 'SSL, usually on port 465', 'openplug-mail' ),
									'none' => array( __( 'None, usually on port 25', 'openplug-mail' ), __( 'Password and messages travel in the clear.', 'openplug-mail' ) ),
								),
								'when'    => array( 'second' => array( 'fail', 'sender' ) ),
							),
							'port2'       => array(
								'local' => true, // Not for another site.
								'type'  => 'number',
								'label' => __( 'Port', 'openplug-mail' ),
								'min'   => 1,
								'max'   => 65535,
								'when'  => array( 'second' => array( 'fail', 'sender' ) ),
							),
							'user2'       => array(
								'local' => true, // Not for another site.
								'type'  => 'text',
								'label' => __( 'Username', 'openplug-mail' ),
								'help'  => __( 'Usually the whole email address.', 'openplug-mail' ),
								'when'  => array( 'second' => array( 'fail', 'sender' ) ),
							),
							'password2'   => array(
								'type'     => 'password',
								'label'    => __( 'Password', 'openplug-mail' ),
								'help'     => __( 'Stored encrypted, as the first one.', 'openplug-mail' ),
								'sanitize' => __NAMESPACE__ . '\\clean_password',
								'when'     => array( 'second' => array( 'fail', 'sender' ) ),
							),
						),
					),
					array(
						'id'     => 'hold',
						'title'  => __( 'Test mode', 'openplug-mail' ),
						'text'   => __( 'For copies of a site, so customers don’t get messages from it.', 'openplug-mail' ),
						'closed' => true,
						'fields' => array(
							'hold' => array(
								'local' => true, // Not for another site.
								'type'  => 'checkbox',
								'label' => __( 'Send nothing', 'openplug-mail' ),
								'text'  => __( 'Write messages in the list, with their text, instead of sending them', 'openplug-mail' ),
								'help'  => __( 'Only the test message leaves. You can also define <code>OPENPLUG_MAIL_HOLD</code> as true in the wp-config.php of the copy.', 'openplug-mail' ),
							),
						),
					),
				),
			),
		),
	);
	$page['tabs']['settings']['sections'] = array_map( __NAMESPACE__ . '\\without_fixed', $page['tabs']['settings']['sections'] );
	return $page;
}

/**
 * Prints the test form and the last result.
 */
function render_test() {
	$result = get_transient( 'openplug_mail_test_' . get_current_user_id() );
	delete_transient( 'openplug_mail_test_' . get_current_user_id() );

	settings()->open_panel( __( 'Send a test message', 'openplug-mail' ), __( 'It is sent like any other message of the site. If it fails, the reason appears here.', 'openplug-mail' ) );
	echo '<div class="openplug-body">';
	settings()->open_form( 'openplug_mail_test' );
	echo '<p><label for="openplug-to">' . esc_html__( 'Send it to', 'openplug-mail' ) . '</label><br><input type="email" required class="regular-text" id="openplug-to" name="to" value="' . esc_attr( wp_get_current_user()->user_email ) . '"> ';
	if ( second() ) {
		echo '<label class="screen-reader-text" for="openplug-account">' . esc_html__( 'Account', 'openplug-mail' ) . '</label><select id="openplug-account" name="account"><option value="1">' . esc_html__( 'First account', 'openplug-mail' ) . '</option><option value="2"' . selected( is_array( $result ) && ! empty( $result['account'] ) ? $result['account'] : 1, 2, false ) . '>' . esc_html__( 'Second account', 'openplug-mail' ) . '</option></select> ';
	}
	submit_button( __( 'Send test message', 'openplug-mail' ), 'primary', 'submit', false );
	echo '</p></form>';

	if ( is_array( $result ) && ! $result['ok'] ) {
		echo '<h3>' . esc_html__( 'What went wrong', 'openplug-mail' ) . '</h3><p>' . esc_html( explain( $result ) ) . '</p>';
		echo '<p><code>' . esc_html( $result['error'] ) . '</code></p>';
	}
	if ( is_array( $result ) && $result['taken'] ) {
		echo '<p><strong>' . esc_html__( 'The message did not go through your mail server: another plugin changes how email is sent.', 'openplug-mail' ) . '</strong></p>';
	}
	if ( is_array( $result ) && ! empty( $result['unsafe'] ) ) {
		echo '<p><strong>' . esc_html__( 'Another plugin, or the theme, turns off the check of the certificate of the server. Someone on the way could pretend to be your mail server, and read the password.', 'openplug-mail' ) . '</strong></p>';
	}
	if ( is_array( $result ) && $result['transcript'] ) {
		echo '<details><summary>' . esc_html__( 'Conversation with the server', 'openplug-mail' ) . '</summary><textarea class="large-text code" rows="16" readonly aria-label="' . esc_attr__( 'Conversation with the server', 'openplug-mail' ) . '">' . esc_textarea( $result['transcript'] ) . '</textarea></details>';
	}
	echo '</div>';
	settings()->close_panel();
	if ( 'off' !== value( 'alert' ) ) {
		settings()->open_panel( __( 'The message in your chat', 'openplug-mail' ), __( 'The one that tells you when email stops. Try it once, to be sure that it arrives.', 'openplug-mail' ) );
		echo '<div class="openplug-body">';
		settings()->open_form( 'openplug_mail_try_alert' );
		if ( 'telegram' === value( 'alert' ) && '' === (string) value( 'alert_chat' ) ) {
			/* translators: %s: a number. */
			echo '<p>' . wp_kses_post( sprintf( __( 'First tell the bot which chat is yours: open it in Telegram and write it %s. Then press the button.', 'openplug-mail' ), '<strong>' . esc_html( chat_code() ) . '</strong>' ) ) . '</p>';
		}
		submit_button( __( 'Send a trial to the chat', 'openplug-mail' ), 'secondary', 'submit', false );
		echo '</form></div>';
		settings()->close_panel();
	}
	if ( value( 'log' ) ) {
		settings()->open_panel( __( 'The report', 'openplug-mail' ), __( 'The one of the last days, with the graph. Look at it before your client gets it.', 'openplug-mail' ) );
		echo '<div class="openplug-body">';
		settings()->open_form( 'openplug_mail_report' );
		echo '<p><label for="openplug-report-to">' . esc_html__( 'Send it to', 'openplug-mail' ) . '</label><br><input type="email" required class="regular-text" id="openplug-report-to" name="to" value="' . esc_attr( wp_get_current_user()->user_email ) . '"> ';
		submit_button( __( 'Send the report now', 'openplug-mail' ), 'secondary', 'submit', false );
		echo '</p></form></div>';
		settings()->close_panel();
	}
	render_domain();
}

/**
 * Sends the report to one address, now.
 */
function handle_report() {
	settings()->verify( 'openplug_mail_report' );
	$to = isset( $_POST['to'] ) && is_string( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
	if ( ! is_email( $to ) ) {
		settings()->finish( 'test', __( 'This is not a valid address.', 'openplug-mail' ), 'error' );
	}
	/* translators: %s: email address. */
	send_report( array( $to ) ) ? settings()->finish( 'test', sprintf( __( 'Sent. Check the inbox of %s, and the spam folder too.', 'openplug-mail' ), $to ) ) : settings()->finish( 'test', __( 'The report was not sent. Send a test message to see why.', 'openplug-mail' ), 'error' );
}

/**
 * Sends one message of the list to another address.
 */
function handle_forward() {
	settings()->verify( 'openplug_mail_forward' );
	// phpcs:disable WordPress.Security.NonceVerification -- Checked by verify().
	$to  = isset( $_POST['to'] ) && is_string( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : '';
	$row = isset( $_POST['id'] ) && is_scalar( $_POST['id'] ) ? get_row( absint( $_POST['id'] ) ) : null;
	// phpcs:enable
	$args = $row ? array( 'view' => $row->id ) : array();
	if ( ! $row || '' === $row->body ) {
		settings()->finish( 'log', __( 'The text of this message was not kept, so it can’t be sent.', 'openplug-mail' ), 'error', $args );
	}
	if ( ! is_email( $to ) ) {
		settings()->finish( 'log', __( 'This is not a valid address.', 'openplug-mail' ), 'error', $args );
	}
	if ( value( 'hold' ) ) {
		settings()->finish( 'log', __( 'Test mode is on, so nothing was sent.', 'openplug-mail' ), 'error', $args );
	}
	$whole = files_complete( $row );
	if ( ! send_again( $row, $to ) ) {
		settings()->finish( 'log', __( 'The message was not sent. Send a test message to see why.', 'openplug-mail' ), 'error', $args );
	}
	/* translators: %s: email address. */
	settings()->finish( 'log', sprintf( __( 'Sent to %s.', 'openplug-mail' ), $to ) . ( $whole ? '' : ' ' . __( 'Its attachments were not kept, so it left without.', 'openplug-mail' ) ), $whole ? 'success' : 'warning', $args );
}

/**
 * Sends the test.
 */
function handle_test() {
	settings()->verify( 'openplug_mail_test' );
	$to = isset( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
	if ( ! is_email( $to ) ) {
		settings()->finish( 'test', __( 'This is not a valid address.', 'openplug-mail' ), 'error' );
	}
	$account = isset( $_POST['account'] ) && '2' === $_POST['account'] ? 2 : 1; // phpcs:ignore WordPress.Security.NonceVerification
	$result  = array( 'account' => $account ) + send_test( $to, $account );
	set_transient( 'openplug_mail_test_' . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS );
	if ( $result['ok'] && $result['taken'] ) {
		/* translators: %s: email address. */
		settings()->finish( 'test', sprintf( __( 'Another plugin took the message, and says that it left. Check the inbox of %s.', 'openplug-mail' ), $to ), 'warning' );
	}
	if ( $result['ok'] ) {
		/* translators: %s: email address. */
		settings()->finish( 'test', sprintf( __( 'Sent. Check the inbox of %s, and the spam folder too.', 'openplug-mail' ), $to ) );
	}
	settings()->finish( 'test', __( 'The test message was not sent.', 'openplug-mail' ), 'error' );
}

/**
 * Runs the actions of the log before the page is printed.
 */
function handle_log() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( isset( $_GET['tab'] ) && 'log' !== $_GET['tab'] ) {
		return;
	}
	require_once __DIR__ . '/table.php';
	$request = Table::bulk_request( capability() );
	if ( ! $request ) {
		return;
	}
	list( $action, $ids ) = $request;
	$args                 = status() ? array( 'status' => status() ) : array();
	$done                 = 0;
	if ( 'delete' === $action ) {
		foreach ( $ids as $id ) {
			$done += forget( 'id = %d', $id );
		}
		$done && History::way();
		/* translators: %s: number of messages. */
		settings()->finish( 'log', sprintf( _n( '%s message deleted from the list.', '%s messages deleted from the list.', $done, 'openplug-mail' ), number_format_i18n( $done ) ), 'success', $args );
	}
	if ( 'resend' !== $action ) {
		return;
	}
	if ( value( 'hold' ) ) {
		settings()->finish( 'log', __( 'Test mode is on, so nothing was sent.', 'openplug-mail' ), 'error', $args );
	}
	$files = false;
	$start = time();
	foreach ( $ids as $id ) {
		// A server that doesn't answer takes 20 seconds for each message.
		$row = time() - $start < 20 ? get_row( $id ) : null;
		$whole = $row && files_complete( $row );
		if ( $row && '' !== $row->body && send_again( $row ) ) {
			++$done;
			$files = $files || ! $whole;
		}
	}
	$failed = count( $ids ) - $done;
	/* translators: 1: messages sent, 2: messages not sent. */
	$text = sprintf( __( 'Sent again: %1$s. Not sent: %2$s.', 'openplug-mail' ), number_format_i18n( $done ), number_format_i18n( $failed ) );
	if ( $files ) {
		$text .= ' ' . __( 'Some attachments were not kept, so they were not sent.', 'openplug-mail' );
	}
	settings()->finish( 'log', $text, $failed || $files ? 'warning' : 'success', $args );
}

/**
 * Sends again what did not leave in the last week.
 */
function handle_waiting() {
	settings()->verify( 'openplug_mail_waiting' );
	$ids   = waiting();
	$start = time();
	$done  = 0;
	$tried = 0;
	foreach ( value( 'hold' ) ? array() : $ids as $id ) {
		// Enough for one click. If the server refuses the first ones, it refuses the others too.
		if ( time() - $start > 20 || ( ! $done && $tried > 2 ) ) {
			break;
		}
		$row = get_row( $id );
		++$tried;
		$done += $row && send_again( $row ) ? 1 : 0;
	}
	$left = count( $ids ) - $done;
	/* translators: %s: number of messages. */
	$text = sprintf( _n( '%s message sent.', '%s messages sent.', $done, 'openplug-mail' ), number_format_i18n( $done ) );
	/* translators: %s: number of messages. */
	$text .= $left ? ' ' . sprintf( _n( '%s is still waiting.', '%s are still waiting.', $left, 'openplug-mail' ), number_format_i18n( $left ) ) : '';
	settings()->finish( 'log', $text, $left ? 'warning' : 'success' );
}

/**
 * Tries the message to the chat.
 */
function handle_try_alert() {
	settings()->verify( 'openplug_mail_try_alert' );
	$error = 'telegram' === value( 'alert' ) && '' === (string) value( 'alert_chat' ) ? find_chat() : '';
	/* translators: %s: name of the site. */
	$error = $error ? $error : send_alert( sprintf( __( '%s: this is a trial. Here you will read when email stops, and when it works again.', 'openplug-mail' ), wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ) ), 'test' );
	settings()->finish( 'test', $error ? $error : __( 'Sent. Look in your chat.', 'openplug-mail' ), $error ? 'error' : 'success' );
}

/**
 * Empties the log.
 */
function handle_empty() {
	settings()->verify( 'openplug_mail_empty' );
	forget( '1 = 1' );
	History::way();
	settings()->finish( 'log', __( 'The list is empty.', 'openplug-mail' ) );
}

/**
 * Names of the results.
 *
 * @return array
 */
function statuses() {
	return array(
		'sent'   => __( 'Sent', 'openplug-mail' ),
		'failed' => __( 'Failed', 'openplug-mail' ),
		'resent' => __( 'Failed, then sent again', 'openplug-mail' ),
		'queued' => __( 'Waiting to leave', 'openplug-mail' ),
		'held'   => __( 'Not sent: test mode', 'openplug-mail' ),
	);
}

/**
 * Result the list is filtered by.
 *
 * @return string
 */
function status() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only filters a list.
	$status = isset( $_GET['status'] ) && is_string( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
	return isset( statuses()[ $status ] ) ? $status : '';
}

/**
 * Page that shows the text of a message, for an iframe. The text comes from outside, often from
 * whoever fills in a form: it can't run scripts, nor load anything from other servers, which
 * would tell them who reads it and when.
 *
 * @param object $row Row of the log.
 * @return string
 */
function preview( $row ) {
	$html = preg_match( '#^content-type\s*:\s*text/html#im', $row->headers );
	return '<meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src data:; style-src \'unsafe-inline\'"><meta http-equiv="x-dns-prefetch-control" content="off">'
		// A policy does not stop the browser from connecting ahead to a server named in a link element.
		. ( $html ? preg_replace( '/<(?=link)/i', '<x-', $row->body ) : '<pre style="white-space:pre-wrap;overflow-wrap:anywhere">' . escape_all( $row->body ) . '</pre>' );
}

/**
 * Escapes everything, also what looks escaped already. esc_html() and esc_attr() leave that as
 * it is, so a text could come out of the attribute as HTML.
 *
 * @param string $text Text.
 * @return string
 */
function escape_all( $text ) {
	return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

/**
 * Prints one message.
 *
 * @param object $row Row of the log.
 */
function render_message( $row ) {
	$body = '' === $row->body
		? esc_html__( 'Not kept. You choose it in the settings. Messages with a password, a code or a link that opens an account are left out, and so are those too long or for too many people.', 'openplug-mail' )
		: '<iframe sandbox="" title="' . esc_attr__( 'Message', 'openplug-mail' ) . '" style="width:100%;height:30rem;background:#fff" srcdoc="' . escape_all( preview( $row ) ) . '"></iframe>';
	$from  = origin_name( $row->source );
	$files = '' === $row->attachments ? '' : esc_html( str_replace( "\n", ', ', $row->attachments ) ) . '<p class="description">' . esc_html__( 'Only the names are kept. To keep the files too, there is a choice in the settings.', 'openplug-mail' ) . '</p>';
	$here  = kept_files( $row->files );
	if ( $here ) {
		$links = array();
		foreach ( $here as $number => $file ) {
			$links[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=openplug_mail_file&id=' . $row->id . '&file=' . $number ), 'openplug_mail_file_' . $row->id ) ) . '">' . esc_html( $file['name'] ) . '</a> <span class="description">' . esc_html( size_format( (int) filesize( $file['path'] ) ) ) . '</span>';
		}
		$files = implode( '<br>', $links );
	}
	echo '<p><a href="' . esc_url( settings()->url( 'log' ) ) . '">' . esc_html__( 'Back to the messages', 'openplug-mail' ) . '</a></p>';
	settings()->open_panel( $row->subject ? $row->subject : __( '(no subject)', 'openplug-mail' ) );
	echo '<table class="form-table" role="presentation">';
	foreach (
		array(
			__( 'To', 'openplug-mail' )          => esc_html( implode( ', ', recipients( $row ) ) ),
			__( 'Date', 'openplug-mail' )        => esc_html( local_time( $row->created ) ),
			__( 'Status', 'openplug-mail' )      => esc_html( isset( statuses()[ $row->status ] ) ? statuses()[ $row->status ] : $row->status ),
			__( 'What to do', 'openplug-mail' )  => 'failed' === $row->status ? esc_html( explain_error( $row->error ) ) : '',
			__( 'Next try', 'openplug-mail' )    => 'queued' === $row->status && $row->due ? esc_html( local_time( $row->due ) ) : '',
			__( 'Error', 'openplug-mail' )       => esc_html( $row->error ),
			__( 'Sent by', 'openplug-mail' )     => esc_html( $from ),
			__( 'Headers', 'openplug-mail' )     => nl2br( esc_html( $row->headers ) ),
			__( 'Attachments', 'openplug-mail' ) => $files,
			__( 'Message', 'openplug-mail' )     => $body,
		) as $label => $html
	) {
		if ( '' !== $html ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped above.
		}
	}
	echo '</table>';
	settings()->close_panel();
	if ( '' === $row->body || value( 'hold' ) ) {
		return;
	}
	settings()->open_panel( __( 'Send it to another address', 'openplug-mail' ), __( 'When the address was wrong, or for a copy. It goes only there, not to the people of before.', 'openplug-mail' ) );
	echo '<div class="openplug-body">';
	settings()->open_form( 'openplug_mail_forward' );
	echo '<input type="hidden" name="id" value="' . esc_attr( $row->id ) . '"><p><label for="openplug-forward-to">' . esc_html__( 'Address', 'openplug-mail' ) . '</label><br><input type="email" required class="regular-text" id="openplug-forward-to" name="to" value=""> ';
	submit_button( __( 'Send', 'openplug-mail' ), 'secondary', 'submit', false );
	echo '</p>' . ( files_complete( $row ) ? '' : '<p class="description">' . esc_html__( 'Its attachments were not kept, so it leaves without.', 'openplug-mail' ) . '</p>' ) . '</form></div>';
	settings()->close_panel();
}

/**
 * How email is, for the top of the page and for Home.
 *
 * @return array state, title, text, number, label, todo.
 */
function overview() {
	$problems = problems();
	$types    = wp_list_pluck( $problems, 'type' );
	$host     = trim( (string) value( 'host' ) );
	$counts   = value( 'log' ) ? last_days( 7 ) : array();
	$sent     = array_sum( wp_list_pluck( $counts, 0 ) );
	$now      = array(
		'state'  => 'good',
		'title'  => __( 'Email leaves through your mail server', 'openplug-mail' ),
		'text'   => '',
		'number' => value( 'log' ) ? number_format_i18n( $sent ) : '',
		'label'  => __( 'sent in 7 days', 'openplug-mail' ),
		'todo'   => array(),
	);
	if ( in_array( 'error', $types, true ) ) {
		$now['state'] = 'bad';
		$now['title'] = $problems[0]['name'];
	} elseif ( value( 'hold' ) ) {
		$now['state'] = 'warning';
		$now['title'] = __( 'Test mode is on: nothing is sent', 'openplug-mail' );
	} elseif ( '' === $host ) {
		$now['state'] = 'warning';
		$now['title'] = __( 'Email leaves from the web server', 'openplug-mail' );
		$now['text']  = __( 'Web servers are often not trusted, so messages may land in spam.', 'openplug-mail' );
		array_unshift(
			$problems,
			array(
				'type' => 'warning',
				'name' => __( 'Send through your own mailbox', 'openplug-mail' ),
				'text' => __( 'It takes your address and its password. Messages then arrive as the ones you write yourself.', 'openplug-mail' ),
				'url'  => settings()->url( '', array( 'setup' => 'address' ) ),
				'link' => __( 'Set it up', 'openplug-mail' ),
			)
		);
	} elseif ( in_array( 'warning', $types, true ) ) {
		$now['state'] = 'warning';
		$now['title'] = $problems[0]['name'];
	} elseif ( 'ours' !== route() ) {
		$now['state'] = 'warning';
		$now['title'] = __( 'Your mail server is not tested yet', 'openplug-mail' );
	}
	$domain = domain_state();
	if ( '' !== $host && $domain && $domain['fix'] ) {
		$problems[] = array(
			'type' => 'warning',
			'name' => __( 'Messages may land in spam', 'openplug-mail' ),
			/* translators: %s: names of DNS records, such as SPF. */
			'text' => sprintf( __( 'In your domain there is something to fix: %s.', 'openplug-mail' ), implode( ', ', $domain['fix'] ) ),
			'url'  => page_url( 'test' ),
			'link' => __( 'See what', 'openplug-mail' ),
		);
	}
	foreach ( $problems as $problem ) {
		$now['todo'][] = array(
			'state'  => isset( $problem['home'] ) ? $problem['home'] : ( 'error' === $problem['type'] ? 'bad' : ( 'minor' === $problem['type'] ? 'off' : 'warning' ) ),
			'title'  => isset( $problem['name'] ) ? $problem['name'] : $problem['text'],
			'text'   => isset( $problem['name'] ) ? $problem['text'] : '',
			'url'    => $problem['url'],
			'button' => $problem['link'],
		);
	}
	return $now;
}

/**
 * Says whether email leaves the site, what to do, and how the last month went.
 */
function render_status() {
	$now   = overview();
	$host  = trim( (string) value( 'host' ) );
	$first = $now['todo'] ? $now['todo'][0] : null;
	$week  = value( 'log' ) ? last_days( 7 ) : array();
	$count = function ( $place ) use ( $week ) {
		return value( 'log' ) ? number_format_i18n( array_sum( wp_list_pluck( $week, $place ) ) ) : __( 'Not recorded', 'openplug-mail' );
	};
	$main  = $first && 'good' !== $now['state'] ? $first : array(
		'url'    => settings()->url( 'test' ),
		'button' => __( 'Send a test message', 'openplug-mail' ),
	);
	settings()->status(
		$now['state'],
		$now['title'],
		esc_html( $first && 'good' !== $now['state'] ? ( $first['text'] ? $first['text'] : $first['title'] ) : __( 'If someone did not receive a message, look for it in the list below.', 'openplug-mail' ) ),
		array(
			__( 'Mail server', 'openplug-mail' )      => '' === $host ? __( 'None', 'openplug-mail' ) : $host,
			__( 'Sent in 7 days', 'openplug-mail' )   => $count( 0 ),
			__( 'Failed in 7 days', 'openplug-mail' ) => $count( 1 ),
		),
		function () use ( $main ) {
			echo '<a class="button button-primary" href="' . esc_url( $main['url'] ) . '">' . esc_html( $main['button'] ) . '</a>';
		}
	);
	settings()->todo( 'good' === $now['state'] ? $now['todo'] : array_slice( $now['todo'], 1 ) ); // The first one is above.
	$failing = failing();
	$waiting = value( 'hold' ) || ( $failing && 'mild' !== $failing['how'] ) ? 0 : count( waiting() );
	if ( $waiting ) {
		/* translators: %s: number of messages. */
		settings()->open_panel( sprintf( _n( '%s message from this week was not sent', '%s messages from this week were not sent', $waiting, 'openplug-mail' ), number_format_i18n( $waiting ) ), __( 'Email works again. Their text was kept, so you can send them now.', 'openplug-mail' ) );
		echo '<div class="openplug-body">';
		settings()->open_form( 'openplug_mail_waiting' );
		/* translators: %s: number of messages. */
		$ask = sprintf( _n( 'Send %s message again? It goes to the person who should have received it.', 'Send %s messages again? They go to the people who should have received them.', $waiting, 'openplug-mail' ), number_format_i18n( $waiting ) );
		echo '<button type="submit" class="button" data-openplug-confirm="' . esc_attr( $ask ) . '" data-openplug-yes="' . esc_attr__( 'Send', 'openplug-mail' ) . '">' . esc_html__( 'Send them now', 'openplug-mail' ) . '</button></form></div>';
		settings()->close_panel();
	}
	$month = value( 'log' ) ? last_days( 30 ) : array();
	if ( array_sum( array_map( 'array_sum', $month ) ) ) {
		$rows = array();
		foreach ( $month as $day => $numbers ) {
			$rows[ date_i18n( get_option( 'date_format' ), strtotime( $day ) ) ] = $numbers;
		}
		settings()->chart( __( 'Last 30 days', 'openplug-mail' ), array( __( 'Sent', 'openplug-mail' ), __( 'Failed', 'openplug-mail' ) ), $rows );
		$who = who_sends( 30 );
		if ( count( $who ) > 1 ) {
			$names = array();
			foreach ( $who as $name => $total ) {
				$names[] = '<strong>' . esc_html( $name ) . '</strong> ' . esc_html( number_format_i18n( $total ) );
			}
			echo '<p class="description">' . esc_html__( 'Who sends the most:', 'openplug-mail' ) . ' ' . implode( ', ', $names ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped above.
		}
	}
}

/**
 * The links that filter the list, with how many messages each has.
 *
 * @return string
 */
function status_pills() {
	global $wpdb;
	$counts = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', table() ), OBJECT_K ); // phpcs:ignore WordPress.DB
	$links  = array();
	foreach ( array( '' => __( 'All', 'openplug-mail' ) ) + statuses() as $status => $label ) {
		$total = '' === $status ? array_sum( wp_list_pluck( $counts, 'total' ) ) : ( isset( $counts[ $status ] ) ? $counts[ $status ]->total : 0 );
		if ( '' === $status || $total || status() === $status ) {
			$links[] = sprintf(
				'<li><a href="%s"%s>%s <span>%s</span></a>',
				esc_url( settings()->url( 'log', $status ? array( 'status' => $status ) : array() ) ),
				status() === $status ? ' aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $total ) )
			);
		}
	}
	return '<ul class="openplug-pills">' . implode( '</li>', $links ) . '</li></ul>';
}

/**
 * Prints the log, or one message.
 */
function render_log() {
	global $wpdb;
	require_once __DIR__ . '/table.php';

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$row = isset( $_GET['view'] ) && is_scalar( $_GET['view'] ) ? get_row( absint( $_GET['view'] ) ) : null;
	if ( $row ) {
		render_message( $row );
		return;
	}
	render_status();
	echo '<h2 class="openplug-list-title">' . esc_html__( 'Messages', 'openplug-mail' ) . '</h2>';
	if ( ! value( 'log' ) ) {
		/* translators: %s: address of the settings. */
		echo '<p>' . wp_kses_post( sprintf( __( 'New messages are not written down. <a href="%s">Turn the list on in the settings</a>', 'openplug-mail' ), esc_url( settings()->url( 'settings' ) ) ) ) . '</p>';
	}

	$url   = settings()->url( 'log', status() ? array( 'status' => status() ) : array() );
	$table = new Table(
		array(
			'table'    => table(),
			'url'      => $url,
			'where'    => status() ? $wpdb->prepare( 'status = %s', status() ) : '1=1',
			'columns'  => array(
				'subject'    => __( 'Subject', 'openplug-mail' ),
				'recipients' => __( 'To', 'openplug-mail' ),
				'status'     => __( 'Status', 'openplug-mail' ),
				'source'     => __( 'Sent by', 'openplug-mail' ),
				'created'    => __( 'Date', 'openplug-mail' ),
			),
			'sortable' => array( 'subject', 'status', 'source', 'created' ),
			'search'   => array( 'subject', 'recipients', 'error' ),
			'views'    => status_pills(),
			'order'    => 'created',
			'bulk'     => array(
				'resend' => __( 'Send again', 'openplug-mail' ),
				'delete' => __( 'Delete', 'openplug-mail' ),
			),
			'empty'    => __( 'Nothing yet. The messages of the site will be here, with what happened to each.', 'openplug-mail' ),
			'cell'     => function ( $row, $column ) use ( $url ) {
				if ( 'subject' === $column ) {
					$view    = settings()->url( 'log', array( 'view' => $row->id ) );
					$actions = array( 'view' => '<a href="' . esc_url( $view ) . '">' . esc_html__( 'View', 'openplug-mail' ) . '</a>' );
					if ( '' !== $row->body && ! value( 'hold' ) ) {
						$held              = 'held' === $row->status;
						$actions['resend'] = '<a data-openplug-confirm="' . ( $held ? esc_attr__( 'Send this message? It goes to the real recipients.', 'openplug-mail' ) : esc_attr__( 'Send this message again? It goes to the same people as before.', 'openplug-mail' ) ) . '" data-openplug-yes="' . ( $held ? esc_attr__( 'Send', 'openplug-mail' ) : esc_attr__( 'Send again', 'openplug-mail' ) ) . '" href="' . esc_url( Table::action_url( $url, 'resend', $row->id ) ) . '">' . ( 'held' === $row->status ? esc_html__( 'Send', 'openplug-mail' ) : esc_html__( 'Send again', 'openplug-mail' ) ) . '</a>';
					}
					$actions['delete'] = '<a class="submitdelete" data-openplug-confirm="' . esc_attr__( 'Delete this message from the list? It cannot be brought back.', 'openplug-mail' ) . '" data-openplug-yes="' . esc_attr__( 'Delete', 'openplug-mail' ) . '" href="' . esc_url( Table::action_url( $url, 'delete', $row->id ) ) . '">' . esc_html__( 'Delete', 'openplug-mail' ) . '</a>';
					return array( '<strong><a class="row-title" href="' . esc_url( $view ) . '">' . esc_html( $row->subject ? $row->subject : __( '(no subject)', 'openplug-mail' ) ) . '</a></strong>', $actions );
				}
				if ( 'recipients' === $column ) {
					return esc_html( implode( ', ', recipients( $row ) ) );
				}
				if ( 'source' === $column ) {
					return '' === $row->source ? '&mdash;' : esc_html( origin_name( $row->source ) );
				}
				if ( 'status' === $column ) {
					$label = esc_html( isset( statuses()[ $row->status ] ) ? statuses()[ $row->status ] : $row->status );
					$mood  = array(
						'sent'   => 'good',
						'failed' => 'bad',
					);
					$label = '<span class="openplug-mood openplug-' . ( isset( $mood[ $row->status ] ) ? $mood[ $row->status ] : 'off' ) . '">' . $label . '</span>';
					if ( 2 === (int) $row->account && 'sent' === $row->status ) {
						$label .= '<br><span class="description">' . esc_html__( 'Second account', 'openplug-mail' ) . '</span>';
					}
					if ( 'queued' === $row->status && (int) $row->tries ) {
						/* translators: 1: date, 2: what is wrong and what to do. */
						return $label . '<br><span class="description">' . esc_html( sprintf( __( 'Next try: %1$s. %2$s', 'openplug-mail' ), local_time( $row->due ), '' === $row->error ? '' : explain_error( $row->error ) ) ) . '</span>';
					}
					return 'failed' === $row->status ? $label . '<br>' . esc_html( explain_error( $row->error ) ) . '<details><summary>' . esc_html__( 'Details', 'openplug-mail' ) . '</summary><code>' . esc_html( $row->error ) . '</code></details>' : $label;
				}
				return 'created' === $column ? esc_html( local_time( $row->created ) ) : null;
			},
		)
	);
	$ask = array(
		'delete' => array( __( 'Delete the selected messages from the list? They cannot be brought back.', 'openplug-mail' ), __( 'Delete', 'openplug-mail' ) ),
		'resend' => array( __( 'Send the selected messages again? They go to the same people as before.', 'openplug-mail' ), __( 'Send again', 'openplug-mail' ) ),
	);
	echo '<div data-openplug-bulk="' . esc_attr( wp_json_encode( $ask ) ) . '">';
	$table->show();
	echo '</div>';

	settings()->open_panel( __( 'Empty the list', 'openplug-mail' ), __( 'Deletes every message from the list. What was sent stays sent.', 'openplug-mail' ), true );
	echo '<div class="openplug-body">';
	settings()->open_form( 'openplug_mail_empty' );
	echo '<button type="submit" class="button" data-openplug-confirm="' . esc_attr__( 'Delete every message from the list? They cannot be brought back.', 'openplug-mail' ) . '" data-openplug-yes="' . esc_attr__( 'Delete all messages', 'openplug-mail' ) . '">' . esc_html__( 'Empty the list', 'openplug-mail' ) . '</button></form></div>';
	settings()->close_panel( true );
}
