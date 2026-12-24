<?php
/**
 * A second account: for when the first refuses, or for the messages of another address.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

add_filter( 'pre_wp_mail', __NAMESPACE__ . '\\prepare', 5 );

/**
 * Whether there is a second account, and what it is for.
 *
 * @return string fail, sender, or empty.
 */
function second() {
	$use = value( 'second' );
	return in_array( $use, array( 'fail', 'sender' ), true ) && '' !== trim( (string) value( 'host' ) ) && '' !== trim( (string) value( 'host2' ) ) ? $use : '';
}

/**
 * Gives WordPress a mailer that can try two servers, talk to Microsoft, and tell whether a message can
 * be tried again. If another plugin has its own, that one stays.
 *
 * @param bool|null $sent Answer of others, or null.
 * @return bool|null
 */
function prepare( $sent ) {
	$mailer = isset( $GLOBALS['phpmailer'] ) ? $GLOBALS['phpmailer'] : null;
	if ( null === $sent && ( 'fail' === second() || microsoft() || value( 'background' ) ) && ( ! is_object( $mailer ) || in_array( get_class( $mailer ), array( 'PHPMailer\PHPMailer\PHPMailer', 'WP_PHPMailer' ), true ) ) ) {
		require_once __DIR__ . '/mailer.php';
		$GLOBALS['phpmailer'] = new Mailer( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- The global WordPress keeps its mailer in.
		Mailer::$validator    = static function ( $email ) {
			return (bool) is_email( $email );
		};
	}
	return $sent;
}

/**
 * The account a message leaves with.
 *
 * @param int|null $number To remember it.
 * @return int 1 or 2.
 */
function account( $number = null ) {
	static $now = 1;
	$now = null === $number ? $now : (int) $number;
	return $now;
}

/**
 * The account for a message that is about to leave.
 *
 * @param string $from Its sender.
 * @return int
 */
function choose_account( $from ) {
	if ( mode()['test'] ) {
		return second() ? mode()['account'] : 1;
	}
	return 'sender' === second() && '' !== (string) value( 'from_email2' ) && strtolower( value( 'from_email2' ) ) === strtolower( $from ) ? 2 : 1;
}

/**
 * Points a mailer to one of the two servers.
 *
 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Mailer.
 * @param int                            $number Account.
 */
function use_account( $mailer, $number ) {
	account( $number );
	$n          = 2 === $number ? '2' : '';
	$encryption = encryption( value( 'encryption' . $n ) );
	// phpcs:disable WordPress.NamingConventions.ValidVariableName -- PHPMailer's own names.
	if ( ! $mailer->SMTPKeepAlive || second() ) {
		$mailer->smtpClose(); // After a refusal the line stays open, to the server of before.
	}
	// Another plugin's mailer does not know how to talk to Microsoft, and would send from the web server.
	$mailer->Mailer      = 1 === $number && microsoft() && method_exists( $mailer, 'microsoftSend' ) ? 'microsoft' : 'smtp';
	$mailer->Host        = trim( (string) value( 'host' . $n ) );
	$mailer->Port        = (int) value( 'port' . $n );
	$mailer->SMTPSecure  = 'none' === $encryption ? '' : $encryption;
	$mailer->SMTPAutoTLS = 'none' !== $encryption;
	$mailer->Timeout     = slow() ? 5 : ( second() ? 10 : 20 ); // With another one to try, nobody waits for long.
	$mailer->SMTPAuth    = (bool) value( 'auth' . $n );
	$mailer->Username    = $mailer->SMTPAuth ? (string) value( 'user' . $n ) : '';
	$mailer->Password    = $mailer->SMTPAuth ? (string) value( 'password' . $n ) : '';
	// Alone, PHPMailer waits five minutes for a server that takes the call and says nothing.
	$mailer->getSMTPInstance()->Timelimit = slow() ? 5 : ( second() ? 15 : 30 );
	// phpcs:enable
}

/**
 * Whether the first server refused a moment ago. For five minutes the second is tried before it.
 *
 * @param string|null $error What it said, to remember it.
 * @return bool
 */
function resting( $error = null ) {
	$server = md5( server( array() ) . '|' . settings()->get( 'password' ) . '|' . value( 'user' ) . '|' . value( 'signin' ) );
	if ( null !== $error ) {
		refused( $error );
		if ( ! about_recipient( $error ) ) {
			set_transient( 'openplug_mail_rest', $server, 5 * MINUTE_IN_SECONDS );
		}
		return true;
	}
	return get_transient( 'openplug_mail_rest' ) === $server;
}

/**
 * What the first server said about the message that then left through the second.
 *
 * @param string|null $error To remember it.
 * @return string
 */
function refused( $error = null ) {
	static $said = '';
	$said = null === $error ? $said : (string) $error;
	return $said;
}

/**
 * Whether an error is about who should get the message, and not about our server.
 *
 * @param string $error Error.
 * @return bool
 */
function about_recipient( $error ) {
	return (bool) preg_match( '/recipients failed|RCPT TO|recipient email address|Invalid address/i', in_english( $error ) );
}
