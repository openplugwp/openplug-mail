<?php
/**
 * Tells you in your chat when email stops, and when it works again.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

add_action( 'openplug_mail_alert', __NAMESPACE__ . '\\alert' );
add_action( 'openplug_mail_daily', __NAMESPACE__ . '\\try_server' );
add_action( 'update_option_openplug_mail', __NAMESPACE__ . '\\forget_told', 10, 2 );
add_filter( 'openplug_weekly', __NAMESPACE__ . '\\weekly' );

/**
 * What deserves a message now: our server refuses, or a message was lost.
 *
 * @return string lost, second, or empty when all is well. mild when only a recipient is wrong.
 */
function trouble() {
	$failing = failing();
	return $failing ? ( 'check' === $failing['how'] ? 'lost' : $failing['how'] ) : '';
}

/**
 * Whether there is something to say that was not said yet.
 *
 * @return bool
 */
function untold() {
	$now = trouble();
	return 'off' !== value( 'alert' ) && 'mild' !== $now && (string) get_option( 'openplug_mail_told' ) !== $now;
}

/**
 * Plans a message when something changed. It leaves from cron, so that no visitor waits for it.
 */
function plan_alert() {
	if ( untold() && ! wp_next_scheduled( 'openplug_mail_alert' ) ) {
		wp_schedule_single_event( time(), 'openplug_mail_alert' );
	}
}

/**
 * What was said to a chat counts only for that chat.
 *
 * @param mixed $old Old settings.
 * @param mixed $new New settings.
 */
function forget_told( $old, $new ) {
	foreach ( array( 'alert', 'alert_url', 'alert_token', 'alert_chat' ) as $key ) {
		if ( ( isset( $old[ $key ] ) ? $old[ $key ] : '' ) !== ( isset( $new[ $key ] ) ? $new[ $key ] : '' ) ) {
			delete_option( 'openplug_mail_told' );
			delete_option( 'openplug_mail_silent' );
			return;
		}
	}
}

/**
 * Says that email stopped, or that it works again. Once each.
 */
function alert() {
	if ( ! untold() ) {
		return;
	}
	$now  = trouble();
	$site = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	if ( '' === $now ) {
		/* translators: %s: name of the site. */
		$text = sprintf( __( '%s: email works again.', 'openplug-mail' ), $site );
	} elseif ( 'second' === $now ) {
		/* translators: 1: name of the site, 2: what is wrong. */
		$text = sprintf( __( '%1$s: the first mail account does not work, and messages leave through the second. %2$s', 'openplug-mail' ), $site, explain_error( failing()['error'] ) );
	} else {
		/* translators: 1: name of the site, 2: what is wrong. */
		$text = sprintf( __( '%1$s: email does not leave the site. %2$s', 'openplug-mail' ), $site, explain_error( failing()['error'] ) );
	}
	$error = send_alert( $text . "\n" . page_url( 'log' ), '' === $now ? 'solved' : 'problem' );
	if ( '' === $error ) {
		'' === $now ? delete_option( 'openplug_mail_told' ) : update_option( 'openplug_mail_told', $now, false );
		delete_option( 'openplug_mail_silent' );
		return;
	}
	update_option( 'openplug_mail_silent', $error, false );
	if ( ! wp_next_scheduled( 'openplug_mail_alert' ) ) {
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'openplug_mail_alert' );
	}
}

/**
 * Sends a text to the chat.
 *
 * @param string $text  Text. It never says who the messages were for, nor what they were about.
 * @param string $state problem, solved or test.
 * @return string What went wrong, or empty.
 */
function send_alert( $text, $state ) {
	$kind = value( 'alert' );
	$url  = secret( 'alert_url' );
	$body = array( 'text' => $text );
	if ( 'telegram' === $kind ) {
		$token = secret( 'alert_token' );
		$chat  = (string) value( 'alert_chat' );
		if ( ! preg_match( '/^\d+:[\w-]+$/', $token ) ) {
			return __( 'Enter the token of your bot in the settings.', 'openplug-mail' );
		}
		if ( '' === $chat ) {
			return __( 'The bot does not know your chat yet. The Test tab says how to tell it.', 'openplug-mail' );
		}
		$url  = 'https://api.telegram.org/bot' . $token . '/sendMessage';
		$body = array(
			'chat_id' => $chat,
			'text'    => $text,
		);
	} elseif ( 'discord' === $kind ) {
		$body = array(
			'content'          => $text,
			'allowed_mentions' => array( 'parse' => array() ),
		);
	} elseif ( 'web' === $kind ) {
		$body = array(
			'site'  => home_url(),
			'state' => $state,
			'text'  => $text,
		);
	}
	$hosts = array(
		'slack'   => '/^hooks\.slack(-gov)?\.com$/',
		'discord' => '/^(\w+\.)?discord(app)?\.com$/',
	);
	if ( 0 !== strpos( $url, 'https://' ) || ( isset( $hosts[ $kind ] ) && ! preg_match( $hosts[ $kind ], strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) ) ) {
		return __( 'Enter the address the chat gave you in the settings.', 'openplug-mail' );
	}
	$answer = wp_safe_remote_post(
		$url,
		array(
			'timeout'     => 10,
			'redirection' => 0,
			'headers'     => array( 'Content-Type' => 'application/json' ),
			'body'        => wp_json_encode( $body ),
		)
	);
	if ( is_wp_error( $answer ) ) {
		return __( 'The chat did not answer. Check the address in the settings, or try again in a while.', 'openplug-mail' );
	}
	$code = (int) wp_remote_retrieve_response_code( $answer );
	/* translators: %s: number of the answer, such as 404. */
	return $code >= 200 && $code < 300 ? '' : sprintf( __( 'The chat refused the message (answer %s). Copy the address again from the chat.', 'openplug-mail' ), $code );
}

/**
 * The number that says which chat is yours. Anybody can write to a bot, so the last one who did is
 * not enough.
 *
 * @return string
 */
function chat_code() {
	return (string) ( 100000 + hexdec( substr( wp_hash( 'openplug_mail_chat' . secret( 'alert_token' ), 'nonce' ), 0, 7 ) ) % 900000 );
}

/**
 * Finds the chat where the number was written, and keeps it.
 *
 * @return string What went wrong, or empty.
 */
function find_chat() {
	$token = secret( 'alert_token' );
	if ( ! preg_match( '/^\d+:[\w-]+$/', $token ) ) {
		return __( 'Enter the token of your bot in the settings.', 'openplug-mail' );
	}
	$answer = wp_safe_remote_get( 'https://api.telegram.org/bot' . $token . '/getUpdates', array( 'timeout' => 10 ) );
	$found  = is_wp_error( $answer ) ? null : json_decode( wp_remote_retrieve_body( $answer ), true );
	foreach ( isset( $found['result'] ) && is_array( $found['result'] ) ? $found['result'] : array() as $update ) {
		$message = isset( $update['message'] ) ? $update['message'] : array();
		if ( isset( $message['text'], $message['chat']['id'] ) && is_string( $message['text'] ) && is_int( $message['chat']['id'] ) && chat_code() === trim( $message['text'] ) ) {
			settings()->update( array( 'alert_chat' => (string) $message['chat']['id'] ) );
			return '';
		}
	}
	/* translators: %s: a number. */
	return sprintf( __( 'The bot did not get the number yet. Open it in Telegram, write %s, then try again.', 'openplug-mail' ), chat_code() );
}

/**
 * Once a day logs in to the server without sending anything: a quiet site can be broken for weeks
 * before somebody writes from it. Only for those who asked to be told.
 */
function try_server() {
	// Asked every day, the permission of Microsoft never gets old for lack of use.
	$key = microsoft() && ! value( 'hold' ) ? microsoft_key( true ) : '';
	if ( 'off' === value( 'alert' ) || '' === trim( (string) value( 'host' ) ) || value( 'hold' ) ) {
		return;
	}
	$error   = microsoft() ? ( is_wp_error( $key ) ? $key->get_error_message() : '' ) : try_login( (string) value( 'host' ), (int) value( 'port' ), encryption( value( 'encryption' ) ), value( 'auth' ) ? (string) value( 'user' ) : '', (string) value( 'password' ) );
	$failing = isset( failures()[1] ) ? failures()[1] : null;
	if ( '' !== $error ) {
		$failing && 'mild' !== $failing['how'] ? plan_alert() : remember( $error, 'check' );
	} elseif ( $failing && 'check' === $failing['how'] ) {
		remember( '' );
	}
}

/**
 * Logs in to a mail server and leaves.
 *
 * @param string $host       Server.
 * @param int    $port       Port.
 * @param string $encryption tls, ssl or none.
 * @param string $user       Username, empty for a server that doesn't ask.
 * @param string $password   Password.
 * @return string What went wrong, or empty.
 */
function try_login( $host, $port, $encryption, $user, $password ) {
	require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
	require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
	require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
	$mailer = new \PHPMailer\PHPMailer\PHPMailer( true );
	$lines  = array();
	$mailer->isSMTP();
	// phpcs:disable WordPress.NamingConventions.ValidVariableName -- PHPMailer's own names.
	$mailer->Host        = trim( $host );
	$mailer->Port        = $port;
	$mailer->SMTPSecure  = 'none' === $encryption ? '' : $encryption;
	$mailer->SMTPAutoTLS = 'none' !== $encryption;
	$mailer->SMTPAuth    = '' !== $user;
	$mailer->Username    = $user;
	$mailer->Password    = $password;
	$mailer->Timeout     = 15;
	$mailer->Hostname    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	$mailer->SMTPDebug   = 1; // Only what the client says of the errors. PHPMailer hides the credentials.
	$mailer->Debugoutput = static function ( $line ) use ( &$lines ) {
		$lines[] = trim( $line );
	};

	$mailer->getSMTPInstance()->Timelimit = 20;
	// phpcs:enable
	try {
		$mailer->smtpConnect();
		$mailer->smtpClose();
	} catch ( \Exception $e ) {
		$said = implode( ' ', preg_grep( '/^SMTP ERROR/i', $lines ) );
		return valid_text( substr( trim( $e->getMessage() . ' ' . $said ), 0, 500 ) );
	}
	return '';
}

/**
 * Adds the messages of the week to the summary.
 *
 * @param array $parts Parts of the summary.
 * @return array
 */
function weekly( $parts ) {
	if ( value( 'log' ) ) {
		$days   = last_days( 7 );
		$sent   = array_sum( wp_list_pluck( $days, 0 ) );
		$failed = array_sum( wp_list_pluck( $days, 1 ) );
		/* translators: %s: number of messages. */
		$lines = array( sprintf( _n( '%s message left.', '%s messages left.', $sent, 'openplug-mail' ), number_format_i18n( $sent ) ) );
		if ( $failed ) {
			/* translators: %s: number of messages. */
			$lines[] = sprintf( _n( '%s message did not.', '%s messages did not.', $failed, 'openplug-mail' ), number_format_i18n( $failed ) );
		}
		$parts['openplug-mail'] = array(
			'name'  => __( 'Email', 'openplug-mail' ),
			'url'   => page_url( 'log' ),
			'capability' => capability(),
			'lines' => $lines,
		);
	}
	return $parts;
}
