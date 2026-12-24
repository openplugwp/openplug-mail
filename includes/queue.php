<?php
/**
 * Sends after the page is done, so that no visitor waits for the mail server, and tries again when
 * the server is busy. The messages wait in the list.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

add_filter( 'pre_wp_mail', __NAMESPACE__ . '\\put_aside', 3, 2 );
add_action( 'openplug_mail_queue', __NAMESPACE__ . '\\run_queue' );
add_action( 'openplug_mail_daily', __NAMESPACE__ . '\\run_queue' );
add_action( 'wp_mail_succeeded', __NAMESPACE__ . '\\note_left', PHP_INT_MIN );

// Minutes before each new try. After the last one the message counts as failed.
const TRIES = array( 5, 30, 120, 480 );

// Written on a message that is being handed over, until the answer comes. If it is still there later, the site stopped
// in the middle: nobody knows whether the message arrived, so it is not sent again by itself.
const HANDED = 'The site stopped while the server was taking this message: it may have arrived.';

/**
 * Puts a message aside instead of sending it now. Not those a person is waiting for to log in.
 *
 * @param bool|null $sent Answer of others, or null.
 * @param array     $mail Message.
 * @return bool|null
 */
function put_aside( $sent, $mail ) {
	if ( null !== $sent || ! value( 'background' ) || ! is_array( $mail ) || mode()['test'] || null !== mode()['again'] || wp_installing() ) {
		return $sent;
	}
	$body = isset( $mail['message'] ) ? text( $mail['message'] ) : '';
	$to   = implode( "\n", split( isset( $mail['to'] ) ? $mail['to'] : '', ',' ) );
	if ( '' === $body || '' === $to || strlen( $body ) > MB_IN_BYTES || strlen( $to ) > 60000 || has_access( $body ) || has_code( isset( $mail['subject'] ) ? text( $mail['subject'] ) : '', $body ) ) {
		return $sent;
	}
	foreach ( files_of( $mail ) as $file ) {
		if ( false !== strpos( $file['path'], '://' ) || ! is_readable( $file['path'] ) ) {
			return $sent;
		}
	}
	$note = noted();
	ask_sender();
	$id  = write( $mail, 'queued' );
	$row = $id ? get_row( $id ) : null;
	if ( ! $row || '' === $row->body || ! files_complete( $row ) || ! keep_plain( $row ) ) {
		$id && forget( 'id = %d', $id );
		noted( $note, null, true );
		return $sent; // It could not be kept whole, so it leaves now.
	}
	static $planned = false;
	if ( ! $planned ) {
		$planned = true;
		add_action( 'shutdown', __NAMESPACE__ . '\\after_page', PHP_INT_MAX );
	}
	return true;
}

/**
 * Lets the other plugins finish the message now, as they do when it is sent, and keeps the plain text they add to it.
 * Later they would not do it, or would add it to the wrong message: a shop has it ready for one message at a time.
 *
 * @param object $row Row of the log.
 * @return bool False when they add something that can't be kept.
 */
function keep_plain( $row ) {
	global $wpdb;
	require_once __DIR__ . '/mailer.php';
	$draft = new \PHPMailer\PHPMailer\PHPMailer( true );
	// phpcs:disable WordPress.NamingConventions.ValidVariableName -- PHPMailer's own names.
	$draft->Subject = $row->subject;
	$draft->Body    = $row->body;
	$draft->isHTML( (bool) preg_match( '#^content-type\s*:\s*text/html#im', $row->headers ) );
	$ours = array(
		'configure' => 20,
		'note_type' => PHP_INT_MAX,
	);
	foreach ( $ours as $name => $priority ) {
		remove_action( 'phpmailer_init', __NAMESPACE__ . '\\' . $name, $priority );
	}
	try {
		foreach ( recipients( $row ) as $to ) {
			$draft->addAddress( preg_replace( '/^.*<([^<>]+)>\s*$/', '$1', $to ) );
		}
	} catch ( \Exception $problem ) {
		unset( $problem ); // Not a valid address: it is said when the message leaves.
	}
	try {
		do_action_ref_array( 'phpmailer_init', array( &$draft ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own.
	} catch ( \Throwable $problem ) {
		unset( $problem ); // Another plugin broke. It is said when the message leaves.
	}
	foreach ( $ours as $name => $priority ) {
		add_action( 'phpmailer_init', __NAMESPACE__ . '\\' . $name, $priority );
	}
	$plain = (string) $draft->AltBody;
	// phpcs:enable
	if ( $draft->getAttachments() || $draft->getCustomHeaders() ) {
		return false;
	}
	$plain = strlen( $plain ) > MB_IN_BYTES || has_access( $plain ) ? '' : valid_text( $plain );
	return false !== $wpdb->update( table(), array( 'plain' => $plain ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB
}

/**
 * Lets the filters say who sends. They are there only while the message is being sent, so what they
 * say has to be noted now.
 */
function ask_sender() {
	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own.
	apply_filters( 'wp_mail_from', 'wordpress@localhost' );
	apply_filters( 'wp_mail_from_name', 'WordPress' );
	// phpcs:enable
}

/**
 * One row of the log.
 *
 * @param int $id Row ID.
 * @return object|null
 */
function get_row( $id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', table(), $id ) ); // phpcs:ignore WordPress.DB
}

/**
 * At the end of the request: closes the page for the visitor, then sends. Where PHP can't do it,
 * another request does.
 */
function after_page() {
	plan_queue( time() + MINUTE_IN_SECONDS ); // If this request is cut, somebody else goes on.
	if ( function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' ) ) {
		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close(); // Otherwise the next page of the visitor waits for us.
		}
		function_exists( 'fastcgi_finish_request' ) ? fastcgi_finish_request() : litespeed_finish_request();
		run_queue();
	} elseif ( 'cli' === PHP_SAPI || wp_doing_cron() ) {
		run_queue();
	} else {
		plan_queue( time() );
		spawn_cron();
	}
}

/**
 * Plans the next run.
 *
 * @param int $when When.
 */
function plan_queue( $when ) {
	wp_clear_scheduled_hook( 'openplug_mail_queue' );
	wp_schedule_single_event( $when, 'openplug_mail_queue' );
}

/**
 * Sends what is waiting, for a while.
 *
 * @param int $seconds For how long.
 */
function run_queue( $seconds = 25 ) {
	global $wpdb;
	if ( value( 'hold' ) ) {
		return; // A copy of a site: they wait, and somebody decides.
	}
	maybe_install();
	ignore_user_abort( true );
	$seconds = is_int( $seconds ) ? $seconds : 25;
	$start   = time();
	// phpcs:disable WordPress.DB
	do {
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'queued' AND due <= %s ORDER BY due, id LIMIT 1", table(), gmdate( 'Y-m-d H:i:s' ) ) );
		$more = $row && deliver( $row );
	} while ( $more && time() - $start < $seconds );
	$next = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(due) FROM %i WHERE status = 'queued'", table() ) );
	// phpcs:enable
	if ( $next ) {
		plan_queue( max( time() + 30, strtotime( $next . ' UTC' ) ) );
	} else {
		wp_clear_scheduled_hook( 'openplug_mail_queue' );
	}
}

/**
 * Sends one message that is waiting.
 *
 * @param object $row Row of the log.
 * @return bool Whether the server works, so the next one can try.
 */
function deliver( $row ) {
	global $wpdb;
	$now = gmdate( 'Y-m-d H:i:s' );
	if ( HANDED === $row->error || (int) $row->tries > count( TRIES ) ) {
		give_up( $row ); // The site stopped in the middle of it, just now or each time.
		return true;
	}
	// Two requests can run together: only one gets it. If it is cut here, the message comes back later.
	// phpcs:disable WordPress.DB
	$mine = $wpdb->query( $wpdb->prepare( "UPDATE %i SET due = %s, tries = tries + 1 WHERE id = %d AND status = 'queued' AND tries = %d", table(), gmdate( 'Y-m-d H:i:s', time() + 10 * MINUTE_IN_SECONDS ), $row->id, $row->tries ) );
	if ( ! $mine ) {
		return true;
	}
	mode(
		array(
			'again' => (string) $row->source,
			'row'   => (int) $row->id,
			'queue' => true,
			'given' => null,
		)
	);
	$broken = '';
	try {
		$sent = send_as_is( recipients( $row ), $row );
	} catch ( \Throwable $problem ) {
		// Another plugin broke. The messages after this one must still leave, and this one only if it did not.
		$left   = get_row( $row->id );
		$sent   = ! $left || 'sent' === $left->status;
		$broken = $sent ? '' : ( HANDED === $left->error ? HANDED : valid_text( get_class( $problem ) . ': ' . $problem->getMessage() ) );
	}
	$used  = account();
	$given = null === mode()['given'] ? maybe_given() : mode()['given'];
	mode(
		array(
			'again' => null,
			'row'   => 0,
			'queue' => false,
		)
	);
	if ( $sent ) {
		if ( ! value( 'log' ) ) {
			forget( 'id = %d', $row->id );
			return true;
		}
		$wpdb->update(
			table(),
			array(
				'status'  => 'sent',
				'error'   => '',
				'account' => $used,
			) + lighten( $row ),
			array( 'id' => $row->id )
		);
		return true;
	}
	if ( '' !== $broken ) {
		$tries = (int) $row->tries + 1;
		$wpdb->update(
			table(),
			array( 'error' => $broken ) + ( HANDED === $broken || $tries > count( TRIES ) ? array( 'status' => 'failed' ) : array( 'due' => next_try( $tries ) ) ),
			array( 'id' => $row->id )
		);
		return true;
	}
	$row   = get_row( $row->id );
	$error = $row ? $row->error : '';
	$tries = $row ? (int) $row->tries : 0;
	$again = $tries <= count( TRIES ) && ! $given && HANDED !== $error;
	if ( about_recipient( $error ) ) {
		// With one recipient nothing left. With more, somebody may have got it. Many servers refuse
		// the first time on purpose, to see who comes back.
		$alone = $row && 1 === count( recipients( $row ) ) && ! preg_match( '/^b?cc\s*:/im', $row->headers );
		$wpdb->update( table(), $again && $alone && $tries <= 2 ? array( 'due' => next_try( $tries ) ) : array( 'status' => 'failed' ), array( 'id' => $row ? $row->id : 0 ) );
		return true;
	}
	$wpdb->update( table(), $again ? array( 'due' => next_try( $tries ) ) : array( 'status' => 'failed' ), array( 'id' => $row ? $row->id : 0 ) );
	// The server refuses the others too: they wait with this one, and don't try one by one.
	for ( $done = 0; $done <= count( TRIES ); $done++ ) {
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET tries = tries + 1, error = %s, due = %s, status = %s WHERE status = 'queued' AND due <= %s AND tries = %d", table(), $error, next_try( $done + 1 ), $done < count( TRIES ) ? 'queued' : 'failed', $now, $done ) );
	}
	// phpcs:enable
	return false;
}

/**
 * Notes that the server is about to get the message.
 */
function note_handed() {
	global $wpdb;
	if ( mode()['queue'] ) {
		$wpdb->update( table(), array( 'error' => HANDED ), array( 'id' => mode()['row'] ) ); // phpcs:ignore WordPress.DB
	}
}

/**
 * Notes that the message has left, before the other plugins know: one of them could stop the site.
 */
function note_left() {
	global $wpdb;
	if ( mode()['queue'] ) {
		// phpcs:ignore WordPress.DB
		$wpdb->update(
			table(),
			array(
				'status' => 'sent',
				'error'  => '',
			),
			array( 'id' => mode()['row'] )
		);
	}
}

/**
 * Stops trying to send a message. It stays in the list as failed.
 *
 * @param object $row Row of the log.
 */
function give_up( $row ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB
	$wpdb->update(
		table(),
		array(
			'status' => 'failed',
			'error'  => '' === $row->error ? 'The site stopped each time while sending this message.' : $row->error,
		),
		array(
			'id'     => $row->id,
			'status' => 'queued',
		)
	);
}

/**
 * When the plugin is turned off nobody looks at the waiting messages any more: they leave now, or are shown as not sent.
 * Left waiting, they would all leave the day it is turned on again.
 *
 * @param int $seconds For how long.
 */
function empty_queue( $seconds ) {
	global $wpdb;
	if ( TABLE !== get_option( 'openplug_mail_db' ) ) {
		return;
	}
	// phpcs:disable WordPress.DB
	if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'queued' LIMIT 1", table() ) ) ) {
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET due = %s WHERE status = 'queued' AND due > %s AND error <> %s AND error <> ''", table(), gmdate( 'Y-m-d H:i:s' ), gmdate( 'Y-m-d H:i:s' ), HANDED ) );
		run_queue( $seconds );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s, error = CASE WHEN error = '' THEN %s ELSE error END WHERE status = 'queued'", table(), value( 'hold' ) ? 'held' : 'failed', value( 'hold' ) ? '' : 'OPMail was turned off before this message could leave.' ) );
	}
	// phpcs:enable
}

/**
 * Messages that should have left more than an hour ago.
 *
 * @return int
 */
function late() {
	global $wpdb;
	if ( value( 'hold' ) || TABLE !== get_option( 'openplug_mail_db' ) ) {
		return 0;
	}
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'queued' AND due < %s", table(), gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
}

/**
 * When to try again.
 *
 * @param int $tries How many times it was tried.
 * @return string
 */
function next_try( $tries ) {
	return gmdate( 'Y-m-d H:i:s', time() + TRIES[ min( count( TRIES ), max( 1, $tries ) ) - 1 ] * MINUTE_IN_SECONDS );
}

/**
 * Whether the server may have taken the last message without saying so. Sent again, it would arrive twice.
 *
 * @return bool
 */
function maybe_given() {
	$mailer = isset( $GLOBALS['phpmailer'] ) ? $GLOBALS['phpmailer'] : null;
	return $mailer instanceof Mailer && $mailer->maybe_given();
}
