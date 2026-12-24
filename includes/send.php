<?php
/**
 * Makes wp_mail() use the configured server.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

add_action( 'phpmailer_init', __NAMESPACE__ . '\\configure', 20 );
add_filter( 'wp_mail_from', __NAMESPACE__ . '\\from_email', 20 );
add_filter( 'wp_mail_from_name', __NAMESPACE__ . '\\from_name', 20 );
add_filter( 'pre_wp_mail', __NAMESPACE__ . '\\hold', 0, 2 );
add_action( 'phpmailer_init', __NAMESPACE__ . '\\note_type', PHP_INT_MAX );
add_filter( 'pre_update_option_openplug_mail', __NAMESPACE__ . '\\protect_password', 10, 2 );

/**
 * Points PHPMailer to the server. Without a host, WordPress sends as usual.
 *
 * WordPress uses the same mailer for every message of a request, so nothing may depend on
 * what the message before left in it.
 *
 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Mailer.
 */
function configure( $mailer ) {
	static $sender = '';

	// Whoever wrote the message loses the sender, not the answers.
	$original = noted();
	if ( value( 'force_from' ) && $original['from'] && $original['from'] !== $mailer->From && 0 !== strpos( $original['from'], 'wordpress@' ) && ! $mailer->getReplyToAddresses() ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		try {
			$mailer->addReplyTo( $original['from'], 'WordPress' === $original['name'] ? '' : $original['name'] );
		} catch ( \Exception $e ) {
			// Visitors write this address in forms. One that isn't valid can't get answers, and nothing else.
			unset( $e );
		}
	}

	account( 1 );
	refused( '' );
	if ( '' === trim( (string) value( 'host' ) ) ) {
		return;
	}
	$mailer->isSMTP();
	use_account( $mailer, choose_account( $mailer->From ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName
	// phpcs:disable WordPress.NamingConventions.ValidVariableName -- PHPMailer's own names.
	// Otherwise PHPMailer takes the name of the site from the request, which the visitor writes.
	$mailer->Hostname = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	if ( '' === $mailer->Sender || $sender === $mailer->Sender || value( 'force_from' ) ) {
		$mailer->Sender = $mailer->From;
		$sender         = $mailer->From;
	}
	// phpcs:enable
	slow( 'start' );
}

/**
 * Whether the server made a message wait for long during this request. The next ones wait less:
 * an order sends three or four, and the customer is there watching.
 *
 * @param string $event start of a message, or its failure.
 * @return bool
 */
function slow( $event = '' ) {
	static $start = 0;
	static $slow  = false;
	if ( 'start' === $event ) {
		$start = microtime( true );
	} elseif ( 'failed' === $event && $start ) {
		$slow  = $slow || microtime( true ) - $start > 10;
		$start = 0;
	}
	return $slow;
}

/**
 * Where the messages go, as far as it was seen: through our server with the settings of now,
 * or some other way, chosen by another plugin.
 *
 * @param string|null $seen What was seen, to remember it.
 * @return string ours, other, or empty when nothing left since the settings changed.
 */
function route( $seen = null ) {
	$ours  = md5( server( array() ) . '|' . value( 'auth' ) . '|' . value( 'user' ) . '|' . settings()->get( 'password' ) . ( microsoft() ? '|' . microsoft_owner() : '' ) );
	$saved = get_option( 'openplug_mail_route' );
	if ( null !== $seen ) {
		$new = 'ours' === $seen ? $ours : $seen;
		if ( $new !== $saved ) {
			update_option( 'openplug_mail_route', $new, false );
		}
		return $seen;
	}
	return $ours === $saved ? 'ours' : ( 'other' === $saved ? 'other' : '' );
}

/**
 * Whether the message that just left went through our server. The settings of the mailer are not
 * enough: another plugin can put a mailer of its own, which keeps them and sends elsewhere.
 *
 * @return bool
 */
function went_ours() {
	$mailer = isset( $GLOBALS['phpmailer'] ) ? $GLOBALS['phpmailer'] : null;
	return $mailer instanceof \PHPMailer\PHPMailer\PHPMailer && points_to_us( $mailer ) && ( 'microsoft' === $mailer->Mailer || null !== $mailer->getSMTPInstance()->getLastTransactionID() ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName
}

/**
 * Whether a mailer is set to our server, the one this message should leave with.
 *
 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Mailer.
 * @return bool
 */
function points_to_us( $mailer ) {
	$n = 2 === account() ? '2' : '';
	return ( 'smtp' === $mailer->Mailer || ( 'microsoft' === $mailer->Mailer && method_exists( $mailer, 'microsoftSend' ) ) ) && trim( (string) value( 'host' . $n ) ) === $mailer->Host && (int) value( 'port' . $n ) === (int) $mailer->Port; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
}

/**
 * Sender address. Changes only the WordPress default, unless it has to be forced.
 *
 * @param string $email Address chosen by whoever sends.
 * @return string
 */
function from_email( $email ) {
	noted( array( 'from' => (string) $email ) );
	$ours = (string) value( 'from_email' );
	if ( 'sender' === second() && strtolower( (string) value( 'from_email2' ) ) === strtolower( (string) $email ) ) {
		return $email; // The second account sends as itself.
	}
	return $ours && ( value( 'force_from' ) || 0 === strpos( $email, 'wordpress@' ) ) ? $ours : $email;
}

/**
 * Sender name, with the same rule.
 *
 * @param string $name Name chosen by whoever sends.
 * @return string
 */
function from_name( $name ) {
	noted( array( 'name' => (string) $name ) );
	$ours = (string) value( 'from_name' );
	return $ours && ( value( 'force_from' ) || 'WordPress' === $name ) ? $ours : $name;
}

/**
 * In test mode, writes the message in the log instead of sending it. Whoever sends it is told
 * that it left, so the site behaves as usual.
 *
 * @param bool|null $sent Answer of others, or null.
 * @param array     $mail Message.
 * @return bool|null
 */
function hold( $sent, $mail ) {
	if ( null !== $sent || ! value( 'hold' ) || mode()['test'] ) {
		return $sent;
	}
	ask_sender(); // WordPress asks who sends only later, and from_email() has to see the answer of others.
	write( $mail, 'held' );
	// Some plugins send from here, without looking whether somebody else already answered.
	remove_all_filters( 'pre_wp_mail' );
	add_filter( 'pre_wp_mail', __NAMESPACE__ . '\\hold', 0, 2 );
	add_filter( 'pre_wp_mail', __NAMESPACE__ . '\\put_aside', 3, 2 );
	add_filter( 'pre_wp_mail', __NAMESPACE__ . '\\prepare', 5 );
	return true;
}

/**
 * Kind of encryption, also when it is written by hand in wp-config.php. Anything unknown counts
 * as TLS: PHPMailer would take it as "none if the server doesn't offer it".
 *
 * @param mixed $name Name.
 * @return string tls, ssl or none.
 */
function encryption( $name ) {
	$name = is_string( $name ) ? strtolower( trim( $name ) ) : '';
	return in_array( $name, array( 'ssl', 'none' ), true ) ? $name : 'tls';
}

/**
 * The server a password is for: name, port and encryption.
 *
 * @param array  $values Settings.
 * @param string $n      Empty for the first account, 2 for the second.
 * @return string
 */
function server( array $values, $n = '' ) {
	$values = array_merge( settings()->get(), $values );
	$parts  = array();
	foreach ( array( 'host', 'port', 'encryption' ) as $key ) {
		$parts[ $key ] = fixed( $key . $n ) ? value( $key . $n ) : $values[ $key . $n ];
	}
	return strtolower( trim( (string) $parts['host'] ) ) . '|' . (int) $parts['port'] . '|' . encryption( $parts['encryption'] );
}

/**
 * Encrypts a new password for its server, and deletes the stored one when the server changes.
 * Otherwise, whoever gets into the dashboard could point the plugin to a server of theirs, and
 * receive it.
 *
 * @param mixed $values New settings.
 * @param mixed $old    Old settings.
 * @return mixed
 */
function protect_password( $values, $old ) {
	if ( ! is_array( $values ) ) {
		return $values;
	}
	foreach ( array( '', '2' ) as $n ) {
		$key = 'password' . $n;
		if ( empty( $values[ $key ] ) || ! is_string( $values[ $key ] ) ) {
			continue;
		}
		if ( 0 === strpos( $values[ $key ], 'new:' ) ) {
			$values[ $key ] = encrypt( substr( $values[ $key ], 4 ), server( $values, $n ) );
		} elseif ( is_array( $old ) && ! empty( $old[ $key ] ) && server( $values, $n ) !== server( $old, $n ) ) {
			$values[ $key ] = '';
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error( 'openplug_mail', 'openplug_mail_password', __( 'Settings saved. The server changed, so the password saved for the old one was deleted. Enter the password again.', 'openplug-mail' ), 'warning' );
			}
		}
	}
	foreach ( array( 'alert_url', 'alert_token', 'ms_secret' ) as $key ) {
		if ( isset( $values[ $key ] ) && is_string( $values[ $key ] ) && 0 === strpos( $values[ $key ], 'new:' ) ) {
			$values[ $key ] = encrypt( substr( $values[ $key ], 4 ), 'alert' );
		}
	}
	return $values;
}

/**
 * Key that protects the password in the database, derived from wp-config.php. It is different for
 * each server: a password copied from a backup opens only for the server it was saved for.
 *
 * @param string $server See server().
 * @return string
 */
function secret_key( $server ) {
	return sodium_crypto_generichash( wp_salt( 'secure_auth' ) . 'openplug-mail|' . $server, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
}

/**
 * Encrypts the password before it is stored.
 *
 * @param string $text   Password.
 * @param string $server See server().
 * @return string
 */
function encrypt( $text, $server ) {
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	return 'v2:' . base64_encode( $nonce . sodium_crypto_secretbox( $text, $nonce, secret_key( $server ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
}

/**
 * Reads the stored password. Empty if the keys in wp-config.php have changed.
 *
 * @param string $stored Stored value.
 * @param string $server See server().
 * @return string
 */
function decrypt( $stored, $server ) {
	if ( 0 !== strpos( (string) $stored, 'v2:' ) ) {
		return '';
	}
	$raw = base64_decode( substr( $stored, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
		return '';
	}
	$text = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), secret_key( $server ) );
	return false === $text ? '' : $text;
}

/**
 * Whether there is a password that can't be read any more: the keys or the server in
 * wp-config.php changed, often because the site moved.
 *
 * @return bool
 */
function password_lost() {
	$stored = settings()->get( 'password' );
	return ! microsoft() && ! fixed( 'password' ) && $stored && value( 'auth' ) && value( 'host' ) && '' === decrypt( $stored, server( array() ) );
}

/**
 * Whether the keys that protect the password are in the database too. WordPress puts them there
 * when wp-config.php has none, or still has the ones of the sample file, or repeats the same.
 *
 * @return bool
 */
function keys_in_database() {
	return wp_salt( 'secure_auth' ) === get_site_option( 'secure_auth_key' ) . get_site_option( 'secure_auth_salt' );
}

/**
 * Sends a test message and keeps the conversation with the server.
 *
 * @param string $to      Recipient.
 * @param int    $account Which account to try.
 * @return array{ok:bool,error:string,transcript:string,taken:bool,unsafe:bool}
 */
function send_test( $to, $account = 1 ) {
	$lines  = array();
	$error  = '';
	$ours   = false;
	$unsafe = false;
	$server = '' !== trim( (string) value( 'host' ) );
	$listen = function ( $mailer ) use ( &$lines, &$ours, &$unsafe, $server ) {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName
		$ours                = ! $server || points_to_us( $mailer );
		$ssl                 = isset( $mailer->SMTPOptions['ssl'] ) ? (array) $mailer->SMTPOptions['ssl'] : array();
		$unsafe              = $server && 'none' !== encryption( value( 'encryption' ) ) && ( ( isset( $ssl['verify_peer'] ) && ! $ssl['verify_peer'] ) || ( isset( $ssl['verify_peer_name'] ) && ! $ssl['verify_peer_name'] ) || ! empty( $ssl['allow_self_signed'] ) );
		$mailer->SMTPDebug   = 2; // PHPMailer hides the credentials at this level.
		$mailer->Debugoutput = function ( $line ) use ( &$lines ) {
			$lines[] = trim( $line );
		};
		// phpcs:enable
	};
	$failed = function ( $wp_error ) use ( &$error ) {
		$error = $wp_error->get_error_message();
	};
	add_action( 'phpmailer_init', $listen, PHP_INT_MAX );
	add_action( 'wp_mail_failed', $failed );
	mode(
		array(
			'test'    => true,
			'account' => 2 === $account ? 2 : 1,
		)
	);

	/* translators: %s: site name. */
	$subject = sprintf( __( 'Test message from %s', 'openplug-mail' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
	$ok      = (bool) wp_mail( $to, $subject, __( 'If you can read this, your site can send email.', 'openplug-mail' ) );

	mode( array( 'test' => false ) );
	remove_action( 'phpmailer_init', $listen, PHP_INT_MAX );
	remove_action( 'wp_mail_failed', $failed );
	if ( isset( $GLOBALS['phpmailer'] ) && $GLOBALS['phpmailer'] instanceof \PHPMailer\PHPMailer\PHPMailer ) {
		$GLOBALS['phpmailer']->SMTPDebug   = 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		$GLOBALS['phpmailer']->Debugoutput = 'echo'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
	}

	if ( $ok && $server ) {
		$ours = $ours && went_ours();
		if ( 1 === account() ) {
			route( $ours ? 'ours' : 'other' );
		}
	}
	return array(
		'ok'         => $ok,
		'error'      => valid_text( $error ),
		'transcript' => valid_text( implode( "\n", array_slice( $lines, 0, 200 ) ) ),
		'taken'      => ! $ours,
		'unsafe'     => $unsafe,
	);
}

/**
 * The words of the mailer in English, as we know them. WordPress translates them.
 *
 * @param string $error Error.
 * @return string
 */
function in_english( $error ) {
	foreach ( array( 'SMTP Error: Could not authenticate.', 'SMTP Error: Could not connect to SMTP host.', 'SMTP Error: Data not accepted.', 'SMTP Error: The following recipients failed: ', 'The following From address failed: ', 'You must provide at least one recipient email address.', 'Invalid address: ' ) as $known ) {
		$here = translate( $known, 'default' ); // phpcs:ignore WordPress.WP.I18n -- Texts of WordPress.
		if ( $here !== $known && 0 === strpos( $error, trim( $here ) ) ) {
			return $known . substr( $error, strlen( trim( $here ) ) );
		}
	}
	return $error;
}

/**
 * Explains a failure of the list, where only the last answer of the server is known.
 *
 * @param string $error  Error.
 * @param bool   $server Whether a server was tried, also when it is not in the settings yet.
 * @return string
 */
function explain_error( $error, $server = false ) {
	return explain(
		array(
			'error'      => $error,
			'transcript' => '',
			'list'       => true,
			'server'     => $server,
		)
	);
}

/**
 * Explains what Microsoft said, in plain words.
 *
 * @param string $text Its answer.
 * @return string
 */
function explain_microsoft( $text ) {
	if ( preg_match( '/not signed in/i', $text ) ) {
		return __( 'The site is not connected to your Microsoft mailbox. Go to the settings and press "Sign in with Microsoft".', 'openplug-mail' );
	}
	if ( preg_match( '/AADSTS7000222/', $text ) ) {
		return __( 'The secret of your Microsoft application has ended. Make a new one there, paste it in the settings, and sign in again.', 'openplug-mail' );
	}
	if ( preg_match( '/AADSTS7000215|invalid_client/', $text ) ) {
		return __( 'Microsoft does not recognize the secret. Copy the Value of the secret, not its ID. If you can’t see it any more, make a new one.', 'openplug-mail' );
	}
	if ( preg_match( '/AADSTS50011/', $text ) ) {
		return __( 'The address to come back to is not in your Microsoft application. Copy the one in the settings, and add it there under Redirect URI, as Web.', 'openplug-mail' );
	}
	if ( preg_match( '/AADSTS(?:65001|90094|90095)|access_denied|consent_required/', $text ) ) {
		return __( 'The permission was not given. Sign in again and accept, or ask who manages your Microsoft organization to approve the application.', 'openplug-mail' );
	}
	if ( preg_match( '/AADSTS(?:700016|90002|900023|50020|50194)/', $text ) ) {
		return __( 'Microsoft does not find this application. Check the application ID and the tenant ID in the settings, and that the mailbox belongs to that organization.', 'openplug-mail' );
	}
	if ( preg_match( '/invalid_grant|interaction_required|\b401\b/', $text ) ) {
		return __( 'Microsoft ended the permission, often because the password of the mailbox changed. Go to the settings and press "Sign in with Microsoft" again.', 'openplug-mail' );
	}
	if ( preg_match( '/SendAsDenied/i', $text ) ) {
		return __( 'This mailbox can’t write from this address. Use its own address as the sender.', 'openplug-mail' );
	}
	if ( preg_match( '/\b413\b|too ?large|MessageSizeExceeded/i', $text ) ) {
		return __( 'The message is too big for Microsoft: with this kind of login its attachments can take about 2 MB. Send a link to the file instead.', 'openplug-mail' );
	}
	if ( preg_match( '/\b429\b|\b50[0234]\b|Throttl|did not answer/i', $text ) ) {
		return __( 'Microsoft is busy, or did not answer. Try again in a few minutes.', 'openplug-mail' );
	}
	if ( preg_match( '/MailboxNotEnabledForRESTAPI|MailboxNotFound|\b404\b/i', $text ) ) {
		return __( 'This account has no mailbox at Microsoft. Sign in with one that has it.', 'openplug-mail' );
	}
	return __( 'Microsoft did not take the message. Its answer is in the details.', 'openplug-mail' );
}

/**
 * Explains the most common failures in plain words.
 *
 * @param array $result Result of send_test().
 * @return string
 */
function explain( array $result ) {
	$text = in_english( $result['error'] ) . "\n" . $result['transcript'];
	if ( HANDED === $result['error'] ) {
		return __( 'The site stopped while the server was taking this message, so it may have arrived. Ask who should have it before you send it again.', 'openplug-mail' );
	}
	if ( 0 === strpos( $text, 'The site stopped each time' ) ) {
		return __( 'Something stops the site while this message leaves: often another plugin, or too little memory. The list of errors of your hosting says what.', 'openplug-mail' );
	}
	if ( 0 === strpos( $text, 'OPMail was turned off' ) ) {
		return __( 'The plugin was turned off while this message was waiting. You can send it again.', 'openplug-mail' );
	}
	if ( 0 === strpos( $text, 'Microsoft' ) || preg_match( '/^Microsoft(?::| did not answer)/m', $text ) ) {
		return explain_microsoft( $text );
	}
	if ( preg_match( '/5\.7\.30\b|5\.7\.139\b|basic authentication is (?:disabled|not supported)/i', $text ) ) {
		return __( 'Microsoft no longer accepts a username and password for this account. In the settings choose "Sign in with Microsoft": it needs no password.', 'openplug-mail' );
	}
	if ( preg_match( '/\b53[45][ -]|could not authenticate|authentication (?:failed|unsuccessful)/i', $text ) ) {
		return __( 'The server refused the username or password. Providers with two-step verification often need an app password instead of your usual one.', 'openplug-mail' );
	}
	if ( preg_match( '/MAIL FROM command failed|From address failed/i', $text ) ) {
		return __( 'The server does not accept this sender. Use an address that belongs to your account.', 'openplug-mail' );
	}
	if ( preg_match( '/RCPT TO command failed|recipients failed/i', $text ) ) {
		return __( 'The server refused the recipient. The address may not exist, or the server may want a username and password first.', 'openplug-mail' );
	}
	if ( preg_match( '/getaddrinfo|name or service|nodename/i', $text ) ) {
		return __( 'The server name was not found. Check the field "Server" for typing mistakes.', 'openplug-mail' );
	}
	if ( preg_match( '/certificate|enable_crypto|SSL routines|STARTTLS command failed|SSL:/i', $text ) ) {
		return __( 'The secure connection failed. Usually TLS goes with port 587 and SSL with port 465.', 'openplug-mail' );
	}
	if ( empty( $result['server'] ) && '' === trim( (string) value( 'host' ) ) ) {
		return __( 'The web server could not send the message by itself. Enter your mail server in the settings.', 'openplug-mail' );
	}
	if ( preg_match( '/connect|timed.out|refused/i', $text ) ) {
		return __( 'The server did not answer on this port. Check the fields "Server" and "Port". If they are right, your hosting may block this port: ask them to open it.', 'openplug-mail' );
	}
	if ( ! empty( $result['steps'] ) ) {
		return __( 'The message was not sent, and the reason is not clear. Skip this step, then use the Test tab: it shows the whole conversation with the server.', 'openplug-mail' );
	}
	return empty( $result['list'] ) ? __( 'The message was not sent. The conversation with the server, below, may say why.', 'openplug-mail' ) : __( 'The server did not take it, and the reason is not clear. Send a test message to see the whole conversation.', 'openplug-mail' );
}
