<?php
/**
 * The mailer of WordPress, with a second server to try, or Microsoft. Loaded only when it is needed.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

/**
 * A conversation that remembers whether the message may have been taken.
 */
class Conversation extends \PHPMailer\PHPMailer\SMTP {

	/**
	 * Whether the message was handed over, or nobody can tell.
	 *
	 * @var bool
	 */
	public $given = false;

	/**
	 * Hands over the message.
	 *
	 * @param string $msg_data Message.
	 * @return bool
	 */
	public function data( $msg_data ) {
		note_handed();
		$ok   = parent::data( $msg_data );
		$code = (int) $this->getError()['smtp_code'];
		// Silence is not a refusal: the server may have taken it.
		$this->given = $ok || $code < 400;
		return $ok;
	}
}

/**
 * Tries the second server when the first doesn't take a message, and knows how to hand one to
 * Microsoft. It happens inside the mailer, so the plugins that change messages do it once, and
 * whoever sends knows nothing.
 */
class Mailer extends \PHPMailer\PHPMailer\PHPMailer {

	/**
	 * Conversation with the server.
	 *
	 * @return \PHPMailer\PHPMailer\SMTP
	 */
	public function getSMTPInstance() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName
		if ( ! is_object( $this->smtp ) ) {
			$this->smtp = new Conversation();
		}
		return $this->smtp;
	}

	/**
	 * Whether the server may have taken the last message without saying so.
	 *
	 * @return bool
	 */
	public function maybe_given() {
		$line = $this->getSMTPInstance();
		return $line instanceof Conversation && $line->given;
	}

	/**
	 * Hands the message to Microsoft. The name is the one PHPMailer looks for.
	 *
	 * @param string $header Headers.
	 * @param string $body   Text.
	 * @return bool
	 * @throws \PHPMailer\PHPMailer\Exception When it doesn't take it.
	 */
	protected function microsoftSend( $header, $body ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName
		// phpcs:disable WordPress.NamingConventions.ValidVariableName -- PHPMailer's own names.
		$whole = function ( $header, $body ) {
			// Hidden copies are not among the headers: a mail server gets them apart, Microsoft reads them here and takes them out.
			$hidden = $this->getBccAddresses() ? $this->addrAppend( 'Bcc', $this->getBccAddresses() ) : '';
			return $hidden . rtrim( $header, "\r\n" ) . static::$LE . static::$LE . $body;
		};
		$this->edebug( 'Handing the message to Microsoft' );
		note_handed();
		$answer = give_to_microsoft( $whole( $header, $body ) );
		$mine   = microsoft_account();
		if ( 'ErrorSendAsDenied' === $answer['code'] && $mine && is_email( $mine['email'] ) && strtolower( $mine['email'] ) !== strtolower( $this->From ) ) {
			// The mailbox can't write as this address: it writes as itself, and the answers still go there.
			$this->edebug( 'Microsoft refused the sender ' . $this->From . ': trying as ' . $mine['email'] );
			$from = array( $this->From, $this->Sender, $this->ReplyTo, $this->ReplyToQueue );
			if ( ! $this->getReplyToAddresses() ) {
				$this->addReplyTo( $this->From, $this->FromName );
			}
			$this->From   = $mine['email'];
			$this->Sender = $mine['email'];
			$this->preSend();
			$answer = give_to_microsoft( $whole( $this->MIMEHeader, $this->MIMEBody ) );
			list( $this->From, $this->Sender, $this->ReplyTo, $this->ReplyToQueue ) = $from;
		}
		// phpcs:enable
		$line = $this->getSMTPInstance();
		if ( $line instanceof Conversation ) {
			$line->given = $answer['given'];
		}
		if ( '' !== $answer['error'] ) {
			throw new \PHPMailer\PHPMailer\Exception( $answer['error'], self::STOP_CRITICAL ); // phpcs:ignore WordPress.Security.EscapeOutput -- Not printed here.
		}
		$this->edebug( 'Microsoft took it' );
		return true;
	}

	/**
	 * Sends the message.
	 *
	 * @return bool
	 * @throws \PHPMailer\PHPMailer\Exception When no server takes it.
	 */
	public function send() {
		$ours = $this->getSMTPInstance() instanceof Conversation && points_to_us( $this );
		if ( $ours ) {
			$this->getSMTPInstance()->given = false;
		}
		if ( mode()['test'] || 'fail' !== second() || 1 !== account() || ! $ours ) {
			return parent::send();
		}
		// phpcs:disable WordPress.NamingConventions.ValidVariableName -- PHPMailer's own names.
		$from    = array( $this->From, $this->Sender, $this->ReplyTo, $this->ReplyToQueue );
		// The first server as the other plugins left it, after the settings.
		$line    = $this->getSMTPInstance();
		$own     = array();
		foreach ( array( 'Host', 'Port', 'SMTPSecure', 'SMTPAutoTLS', 'Timeout', 'SMTPAuth', 'Username', 'Password' ) as $name ) {
			$own[ $name ] = $this->$name;
		}
		$limit   = $line->Timelimit;
		$first   = null;
		$problem = null;
		$sent    = false;
		// A server that did not answer a moment ago would make every visitor wait again.
		foreach ( resting() ? array( 2, 1 ) : array( 1, 2 ) as $number ) {
			$this->getSMTPInstance()->given = false;
			use_account( $this, $number );
			if ( 1 === $number ) {
				foreach ( $own as $name => $value ) {
					$this->$name = $value;
				}
				$line->Timelimit = $limit;
			}
			list( $this->From, $this->Sender, $this->ReplyTo, $this->ReplyToQueue ) = $from;
			$address = (string) value( 'from_email2' );
			if ( 2 === $number && '' !== $address && strtolower( $address ) !== strtolower( $this->From ) ) {
				// The second mailbox sends only as itself. The answers still go where they went.
				if ( ! $this->getReplyToAddresses() ) {
					$this->addReplyTo( $this->From, $this->FromName );
				}
				$this->From   = $address;
				$this->Sender = $address;
			}
			try {
				$sent = parent::send();
				break;
			} catch ( \PHPMailer\PHPMailer\Exception $e ) {
				$problem = $problem ? $problem : $e;
				$first   = 1 === $number ? $e : $first;
				if ( $this->getSMTPInstance()->given ) {
					break; // Sent again, somebody would get it twice.
				}
				$this->smtpClose();
			}
		}
		list( $this->From, $this->Sender, $this->ReplyTo, $this->ReplyToQueue ) = $from;
		// phpcs:enable
		if ( ! $sent ) {
			account( 1 );
			throw $first ? $first : $problem;
		}
		if ( $first ) {
			resting( $first->getMessage() );
		}
		return true;
	}
}
