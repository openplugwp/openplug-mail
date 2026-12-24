<?php
/**
 * Keeps a list of the messages the site sends.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

add_filter( 'wp_mail', __NAMESPACE__ . '\\note', PHP_INT_MAX );
add_action( 'wp_mail_succeeded', __NAMESPACE__ . '\\log_sent' );
add_action( 'wp_mail_failed', __NAMESPACE__ . '\\log_failed' );
add_action( 'openplug_mail_daily', __NAMESPACE__ . '\\prune' );
add_action( 'init', __NAMESPACE__ . '\\maybe_install' );
add_filter( 'wpmu_drop_tables', __NAMESPACE__ . '\\drop_with_site', 10, 2 );
add_filter( 'update_welcome_email', __NAMESPACE__ . '\\note_site_password', 10, 4 );
add_filter( 'update_welcome_user_email', __NAMESPACE__ . '\\note_user_password', 10, 3 );

// A number that can be a code to log in: 482913, or 482 913.
const CODE = '/(?<![\d.,])(?:\d{6,8}|\d{3}[ -]\d{3})(?![\d.,]\d|\d)/';

/**
 * Table name.
 *
 * @return string
 */
function table() {
	global $wpdb;
	return $wpdb->prefix . 'openplug_mail_log';
}

/**
 * Creates or updates the table.
 */
function install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table = table();
	dbDelta(
		"CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created datetime NOT NULL,
			recipients text NOT NULL,
			subject text NOT NULL,
			status varchar(10) NOT NULL,
			error text NOT NULL,
			headers text NOT NULL,
			body longtext NOT NULL,
			plain longtext,
			attachments text NOT NULL,
			files text NOT NULL,
			source varchar(100) NOT NULL DEFAULT '',
			account tinyint(3) unsigned NOT NULL DEFAULT 0,
			tries tinyint(3) unsigned NOT NULL DEFAULT 0,
			due datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY created (created),
			KEY status (status)
		) {$wpdb->get_charset_collate()};"
	);
	update_option( 'openplug_mail_db', TABLE );
}

/**
 * Installs the table, and schedules the cleaning, on sites that never ran the activation, as in a
 * network, and after an update.
 */
function maybe_install() {
	if ( TABLE !== get_option( 'openplug_mail_db' ) ) {
		install();
	}
	if ( ! wp_next_scheduled( 'openplug_mail_daily' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'openplug_mail_daily' );
	}
}

/**
 * Deletes the table with its site, in a network.
 *
 * @param string[] $tables Tables to delete.
 * @param int      $site   Site ID.
 * @return string[]
 */
function drop_with_site( $tables, $site ) {
	global $wpdb;
	$tables[] = $wpdb->get_blog_prefix( $site ) . 'openplug_mail_log';
	return $tables;
}

/**
 * Whether a test message is leaving, or a message of the log is leaving again.
 *
 * @param array $changes Values to change.
 * @return array{test:bool,account:int,again:string|null,row:int,queue:bool,given:bool|null}
 */
function mode( array $changes = array() ) {
	static $mode = array(
		'test'    => false,
		'account' => 1,
		'again'   => null,
		'row'     => 0,
		'queue'   => false,
		'given'   => null,
	);
	$mode = array_merge( $mode, $changes );
	return $mode;
}

/**
 * What is known of the message being sent, which WordPress doesn't tell at the end. A message can
 * leave while another is leaving, when a plugin answers to a failure: each has its own note.
 *
 * @param array      $changes Values to change in the last note.
 * @param array|null $mail    Message to find the note of, which is then removed.
 * @param bool       $add     Whether to add a note.
 * @return array{headers:array|string,source:string,from:string,name:string,type:string,mark:string}
 */
function noted( array $changes = array(), $mail = null, $add = false ) {
	static $notes = array();
	$empty = array(
		'headers' => array(),
		'source'  => '',
		'from'    => '',
		'name'    => '',
		'type'    => '',
		'mark'    => '',
	);
	if ( $add ) {
		$notes[] = array_merge( $empty, $changes );
		$notes   = array_slice( $notes, -10 );
		return end( $notes );
	}
	if ( $mail ) {
		$mark = mark( $mail );
		for ( $i = count( $notes ) - 1; $i >= 0; $i-- ) {
			if ( $mark === $notes[ $i ]['mark'] ) {
				$note  = $notes[ $i ];
				$notes = array_slice( $notes, 0, $i );
				return $note;
			}
		}
		return $empty;
	}
	if ( ! $notes ) {
		return $empty;
	}
	$last           = count( $notes ) - 1;
	$notes[ $last ] = array_merge( $notes[ $last ], $changes );
	return $notes[ $last ];
}

/**
 * Recognizes a message.
 *
 * @param array $mail Message.
 * @return string
 */
function mark( array $mail ) {
	return md5( ( isset( $mail['subject'] ) ? text( $mail['subject'] ) : '' ) . "\n" . ( isset( $mail['message'] ) ? text( $mail['message'] ) : '' ) );
}

/**
 * Notes headers and origin of the message being sent. Afterwards WordPress tells only some of
 * the headers: sender, copies and content type would be lost when sending again.
 *
 * @param array $mail Message.
 * @return array
 */
function note( $mail ) {
	if ( is_array( $mail ) ) {
		$again = mode()['again'];
		noted(
			array(
				'headers' => isset( $mail['headers'] ) ? $mail['headers'] : array(),
				'source'  => null === $again ? caller() : $again,
				'mark'    => mark( $mail ),
			),
			null,
			true
		);
	}
	return $mail;
}

/**
 * Notes the final content type, which a filter may have chosen.
 *
 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Mailer.
 */
function note_type( $mailer ) {
	noted( array( 'type' => (string) $mailer->ContentType ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName
}

/**
 * Any value as text. Other plugins may pass anything.
 *
 * @param mixed $value Value.
 * @return string
 */
function text( $value ) {
	return is_scalar( $value ) || ( is_object( $value ) && method_exists( $value, '__toString' ) ) ? (string) $value : '';
}

/**
 * Replaces the bytes that are not UTF-8, which the database would refuse with all the rest.
 *
 * @param string $text Text.
 * @return string
 */
function valid_text( $text ) {
	return htmlspecialchars_decode( htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' ), ENT_NOQUOTES );
}

/**
 * Who called wp_mail().
 *
 * @return string See origin().
 */
function caller() {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions -- Only files are read, to tell which plugin sends.
	foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 20 ) as $step ) {
		if ( 'wp_mail' === $step['function'] && isset( $step['file'] ) ) {
			return origin( $step['file'] );
		}
	}
	return '';
}

/**
 * Plugin or theme a file belongs to.
 *
 * @param string $file Path.
 * @return string "plugin:folder", "theme:folder", or empty for WordPress.
 */
function origin( $file ) {
	$file = wp_normalize_path( $file );
	$name = plugin_basename( $file ); // Follows symbolic links too.
	if ( ltrim( $file, '/' ) !== $name ) {
		return 'plugin:' . substr( strtok( $name, '/' ), 0, 90 );
	}
	$themes = trailingslashit( wp_normalize_path( get_theme_root() ) );
	return 0 === strpos( $file, $themes ) ? 'theme:' . substr( strtok( substr( $file, strlen( $themes ) ), '/' ), 0, 90 ) : '';
}

/**
 * Whether a text holds a link that opens an account, such as the one to choose a new password,
 * or the password of a new user.
 *
 * @param string $text Message.
 * @return bool
 */
function has_access( $text ) {
	foreach ( new_passwords() as $password ) {
		if ( false !== strpos( $text, $password ) || false !== strpos( $text, esc_html( $password ) ) ) {
			return true;
		}
	}
	// When in doubt, also when the text is too much for the search, it counts as found.
	if ( 0 !== preg_match( '/[?&;]key=(?!wc_order_)[\w%.-]{16,}/i', $text ) || false === preg_match_all( '#https?://[^/\s"\'<>]++([^\s"\'<>]++)#i', $text, $links ) ) {
		return true;
	}
	foreach ( $links[1] as $link ) {
		if ( preg_match( '/reset|passw|login|activat|magic|verif/i', $link ) && array_filter( preg_split( '/[\/=&?#;]+/', $link ), __NAMESPACE__ . '\\is_token' ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether a message brings a password, or a code to log in. Who gets hold of the log, or of a
 * copy of the database, must not find them.
 *
 * @param string $subject Subject.
 * @param string $body    Text.
 * @return bool
 */
function has_code( $subject, $body ) {
	if ( strlen( $body ) > 200000 ) {
		return false;
	}
	$text = html_entity_decode( strip_tags( (string) preg_replace( '#<style\b[^>]{0,500}+>[^<]*+#i', ' ', $body ) ), ENT_QUOTES, 'UTF-8' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- The other one is slow on a text made on purpose.
	if ( preg_match( '/(?:password|passwort|passcode|contraseña|mot de passe)[ \t]*[:=]\s*+(?!https?:)\S/i', $text ) ) {
		return true;
	}
	$text = $subject . "\n" . trim( (string) preg_replace( '/\s++/', ' ', $text ) );
	// Messages with a code are short. An order can have numbers and codes of any kind.
	return strlen( $text ) <= 2000
		&& preg_match( CODE, $text )
		&& preg_match( '/(?<!post|bar)code\b|\bcodice\b|\bc(?:o|ó)digo\b|\b(?:otp|pin|2fa)\b/i', $text )
		&& preg_match( '/log.?in|sign.?in|verif|authenti|autenti|secur|sécur|segur|sicur|sicher|access|acces|anmeld|bestätig|connexion|conferm|confirm|one.time|two.(?:factor|step)|minut/i', $text );
}

/**
 * Whether a part of an address looks like a secret code, and not like words or a file.
 *
 * @param string $part Part of an address.
 * @return bool
 */
function is_token( $part ) {
	if ( strlen( $part ) < 16 || preg_match( '/[^\w%.~+-]|\.[a-z]{2,5}[0-9]?$/i', $part ) || ! preg_match( '/\d|[a-z][A-Z]/', $part ) ) {
		return false;
	}
	return ! preg_match( '/^[a-z0-9]+(?:[-_][a-z0-9]+)+$/', $part ) || preg_match( '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $part );
}

/**
 * Notes the password in the welcome message of a new site in a network.
 *
 * @param string $text     Message.
 * @param int    $site     Site ID.
 * @param int    $user     User ID.
 * @param string $password Password.
 * @return string
 */
function note_site_password( $text, $site = 0, $user = 0, $password = '' ) {
	new_passwords( $password );
	return $text;
}

/**
 * Notes the password in the welcome message of a new user in a network.
 *
 * @param string $text     Message.
 * @param int    $user     User ID.
 * @param string $password Password.
 * @return string
 */
function note_user_password( $text, $user = 0, $password = '' ) {
	new_passwords( $password );
	return $text;
}

/**
 * Passwords that WordPress is sending to new users during this request.
 *
 * @param string $add Password to add.
 * @return string[]
 */
function new_passwords( $add = '' ) {
	static $passwords = array();
	if ( is_string( $add ) && '' !== $add && 'N/A' !== $add ) {
		$passwords[] = $add;
	}
	return $passwords;
}

/**
 * Splits a list that WordPress accepts both as text and as array. Each item stays one: a line break inside, written by a visitor, must not become one more header.
 *
 * @param mixed  $items     List.
 * @param string $separator Separator of the text.
 * @return string[]
 */
function split( $items, $separator ) {
	$items = is_array( $items ) ? array_map( __NAMESPACE__ . '\\text', $items ) : explode( $separator, str_replace( "\r\n", "\n", text( $items ) ) );
	return array_filter( array_map( 'trim', str_replace( array( "\r", "\n" ), ' ', $items ) ), 'strlen' );
}

/**
 * Headers of a message as they have to be to send it again.
 *
 * @param array  $note Note of the message.
 * @param string $type Content type, when no header says it.
 * @return string[]
 */
function header_lines( array $note, $type ) {
	$lines = array_values( split( $note['headers'], "\n" ) ); // WordPress doesn't look at the keys.
	$found = false;
	// Some plugins say who sends with a filter, only while they send.
	if ( ! empty( $note['from'] ) && 0 !== strpos( $note['from'], 'wordpress@' ) && ! preg_grep( '/^from\s*:/i', $lines ) ) {
		$lines[] = 'From: ' . trim( str_replace( array( "\r", "\n", '"', '<', '>' ), ' ', $note['name'] ) . ' <' . $note['from'] . '>' );
	}
	foreach ( $lines as $i => $line ) {
		if ( preg_match( '/^content-type\s*:/i', $line ) ) {
			$found = true;
			// Whoever sends it adds the plain version at the last moment: here there is only the HTML.
			if ( preg_match( '/multipart/i', $line ) && ! preg_grep( '/boundary\s*=/i', $lines ) ) {
				$lines[ $i ] = 'Content-Type: text/html';
			}
		}
	}
	if ( ! $found && preg_match( '#^(?:text/html|multipart/alternative)$#i', $type ) ) {
		$lines[] = 'Content-Type: text/html';
	}
	return $lines;
}

/**
 * Writes one row.
 *
 * @param array  $mail   Data from wp_mail().
 * @param string $status sent, failed, held by the test mode, or queued to leave in a moment.
 * @param string $error  Error message.
 * @return int ID of the row, or 0.
 */
function write( array $mail, $status, $error = '' ) {
	global $wpdb;
	$wait = in_array( $status, array( 'held', 'queued' ), true );
	if ( ! value( 'log' ) && ! $wait ) {
		return 0;
	}
	maybe_install();

	$note  = noted( array(), $mail );
	$body  = isset( $mail['message'] ) ? text( $mail['message'] ) : '';
	$keep  = $wait || 'failed' === $status || value( 'keep_body' ); // What did not leave has to be sent again.
	$files = array();
	foreach ( files_of( $mail ) as $file ) {
		$files[] = $file['name'];
	}
	$to      = implode( "\n", split( isset( $mail['to'] ) ? $mail['to'] : '', ',' ) );
	$subject = isset( $mail['subject'] ) ? text( $mail['subject'] ) : '';
	if ( has_code( $subject, $body ) ) {
		$keep    = false;
		$subject = (string) preg_replace( CODE, '******', $subject );
	}
	$type = $note['type'] ? $note['type'] : text( apply_filters( 'wp_mail_content_type', 'text/plain' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own.
	$headers = implode( "\n", header_lines( $note, $type ) );
	// The list has room for some thousand addresses. Sent again, the message would miss the others.
	$keep = $keep && strlen( $to ) < 65535 && strlen( $headers ) < 65535;
	$body = $keep && strlen( $body ) <= MB_IN_BYTES && ! has_access( $body ) ? $body : '';
	// Without its text the message can't leave again, and the files would only be there to be found.
	$kept = $files && '' !== $body && ( $wait || 'failed' === $status || value( 'keep_files' ) ) ? (string) keep_files( $mail ) : '';
	$row  = array(
		'created'     => current_time( 'mysql', true ),
		'recipients'  => $to,
		'subject'     => $subject,
		'status'      => $status,
		'error'       => (string) $error,
		'headers'     => $headers,
		'body'        => $body,
		'attachments' => implode( "\n", $files ),
		'source'      => $note['source'] ? $note['source'] : 'core',
		'account'     => $wait ? 1 : account(),
		'files'       => $kept,
		'due'         => 'queued' === $status ? current_time( 'mysql', true ) : null,
	);

	/**
	 * Filters a row of the log. Return an empty value to skip the message.
	 *
	 * @param array $row  Row to save.
	 * @param array $mail Data from wp_mail().
	 */
	$row = apply_filters( 'openplug_mail_log_row', $row, $mail );
	if ( ! $row || ! is_array( $row ) ) {
		drop_files( $kept );
		return 0;
	}
	// The database refuses a whole row for one character it can't store, or one text too long.
	foreach ( $row as $column => $text ) {
		if ( null === $text ) {
			continue;
		}
		$clean          = $wpdb->strip_invalid_text_for_column( table(), $column, (string) $text );
		$row[ $column ] = is_string( $clean ) ? $clean : '';
	}
	$id = $wpdb->insert( table(), $row ) ? (int) $wpdb->insert_id : 0; // phpcs:ignore WordPress.DB
	if ( ! $id ) {
		drop_files( $kept );
	} elseif ( 0 === $id % 1000 ) {
		shorten();
	}
	return $id;
}

/**
 * Logs a sent message.
 *
 * @param array $mail Data from wp_mail().
 */
function log_sent( $mail ) {
	if ( 1 === account() || 'fail' !== second() ) {
		remember( '', 'lost', account() );
	}
	if ( 1 === account() ) {
		if ( '' !== trim( (string) value( 'host' ) ) ) {
			route( went_ours() ? 'ours' : 'other' );
		}
	} elseif ( '' !== refused() && ! about_recipient( refused() ) ) {
		remember( refused(), 'second' );
	}
	if ( mode()['queue'] ) {
		noted( array(), (array) $mail ); // It has its row already.
		mode( // What others send from here on, such as a warning, is another message.
			array(
				'row'   => 0,
				'queue' => false,
			)
		);
		return;
	}
	write( (array) $mail, 'sent' );
}

/**
 * Logs a message that failed.
 *
 * @param \WP_Error $error Error, with the message in its data.
 */
function log_failed( $error ) {
	if ( ! is_wp_error( $error ) ) {
		return;
	}
	slow( 'failed' );
	if ( ! ( mode()['test'] && 2 === account() ) ) { // Who tries the second account sees the answer there.
		remember( $error->get_error_message(), about_recipient( $error->get_error_message() ) ? 'mild' : 'lost', account() );
	}
	$mail = $error->get_error_data();
	if ( is_array( $mail ) && isset( $mail['to'], $mail['subject'] ) ) {
		$again = mode()['row'];
		if ( $again ) {
			global $wpdb;
			// It is in the list already, and must wait there once.
			$wpdb->update( table(), array( 'error' => valid_text( $error->get_error_message() ) ), array( 'id' => $again ) ); // phpcs:ignore WordPress.DB
			mode( // What others send from here on, such as a warning, is another message.
				array(
					'given' => maybe_given(),
					'row'   => 0,
					'queue' => false,
				)
			);
			return;
		}
		write( $mail, 'failed', $error->get_error_message() );
	}
}

/**
 * Recipients of a row, one for each item.
 *
 * @param object $row Row of the log.
 * @return string[]
 */
function recipients( $row ) {
	return array_values( split( $row->recipients, '' === $row->source ? ', ' : "\n" ) ); // Older rows have no source.
}

/**
 * Sends a message of the log as it is written there. The plugins that dress up the messages have
 * already done it once.
 *
 * @param string[] $to  Recipients.
 * @param object   $row Row of the log.
 * @return bool
 */
function send_as_is( array $to, $row ) {
	$others = isset( $GLOBALS['wp_filter']['wp_mail'] ) ? $GLOBALS['wp_filter']['wp_mail'] : null;
	// phpcs:disable WordPress.WP.GlobalVariablesOverride -- Put back right after.
	unset( $GLOBALS['wp_filter']['wp_mail'] );
	add_filter( 'wp_mail', __NAMESPACE__ . '\\note', PHP_INT_MAX );
	$done  = false;
	$plain = static function ( $mailer ) use ( $row, &$done ) {
		// What others add now may be the text of another message, which they had ready when that one was put aside.
		if ( ! $done && isset( $row->plain ) ) {
			$mailer->AltBody = $row->plain; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		}
		$done = true; // A warning that others send meanwhile is another message.
	};
	add_action( 'phpmailer_init', $plain, PHP_INT_MAX );
	try {
		$embeds = files_to_send( $row, 'embeds' );
		$sent   = $embeds
			? wp_mail( $to, $row->subject, $row->body, $row->headers, files_to_send( $row, 'attachments' ), $embeds )
			: wp_mail( $to, $row->subject, $row->body, $row->headers, files_to_send( $row, 'attachments' ) );
	} finally {
		remove_action( 'phpmailer_init', $plain, PHP_INT_MAX );
		if ( $others ) {
			$GLOBALS['wp_filter']['wp_mail'] = $others;
		}
	}
	// phpcs:enable
	return (bool) $sent;
}

/**
 * What to take out of a row when its message has left, and was kept only for that.
 *
 * @param object $row Row of the log.
 * @return array Columns to empty.
 */
function lighten( $row ) {
	$out = array();
	if ( ! value( 'keep_body' ) ) {
		$out['body']  = '';
		$out['plain'] = '';
	}
	if ( '' !== (string) $row->files && ( $out || ! value( 'keep_files' ) ) ) {
		drop_files( $row->files );
		$out['files'] = '';
	}
	return $out;
}

/**
 * Sends a message of the log again, with its attachments if they were kept.
 *
 * @param object $row Row of the log.
 * @param string $to  Another address, for this one only. Empty for the same people as before.
 * @return bool
 */
function send_again( $row, $to = '' ) {
	if ( 'queued' === $row->status && '' === $to ) {
		deliver( $row );
		$row = get_row( $row->id );
		return ! $row || 'sent' === $row->status;
	}
	$copy = '' !== $to; // Who should have had it still waits, and the row stays as it is.
	if ( $copy ) {
		$row          = clone $row;
		$row->headers = implode( "\n", preg_grep( '/^b?cc\s*:/i', explode( "\n", $row->headers ), PREG_GREP_INVERT ) ); // Nobody else gets it twice.
	} elseif ( ! is_ours_to_send( $row ) ) {
		return false;
	}
	$failed = 'failed' === $row->status && ! $copy;
	mode(
		array(
			'again' => (string) $row->source,
			'row'   => $failed ? (int) $row->id : 0,
		)
	);
	$sent = send_as_is( '' === $to ? recipients( $row ) : array( $to ), $row );
	mode(
		array(
			'again' => null,
			'row'   => 0,
		)
	);
	if ( $sent && $failed ) {
		global $wpdb;
		// It is not waiting any more, and its text was kept only for this.
		$wpdb->update( table(), array( 'status' => 'resent' ) + lighten( $row ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB
	}
	return (bool) $sent;
}

/**
 * Whether this request is the one that sends a message again: a button pressed twice makes two. The other one is
 * free to do it only when this is over.
 *
 * @param object $row Row of the log, changed: how it is now.
 * @return bool
 */
function is_ours_to_send( &$row ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB
	if ( '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', 'openplug_mail_' . md5( DB_NAME . table() . $row->id ) ) ) ) {
		return false;
	}
	$now  = get_row( $row->id );
	$same = $now && $now->status === $row->status;
	$row  = $now ? $now : $row;
	return $same;
}

/**
 * Messages of the last week that did not leave and can be sent again as they were. Not those
 * refused for a recipient: the others may have got them. Nor those of before this list knew.
 *
 * @return int[] IDs, the oldest first.
 */
function waiting() {
	global $wpdb;
	// phpcs:ignore WordPress.DB
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, error FROM %i WHERE status = 'failed' AND created >= %s AND account > 0 AND body <> '' AND (attachments = '' OR files <> '') AND source <> 'plugin:openplug-mail' ORDER BY id LIMIT 500", table(), gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ) ) );
	$ids  = array();
	foreach ( $rows as $row ) {
		if ( ! about_recipient( $row->error ) && HANDED !== $row->error ) {
			$ids[] = (int) $row->id;
		}
	}
	return $ids;
}

/**
 * Deletes rows older than the limit in the settings.
 */
function prune() {
	$days = (int) value( 'days' );
	if ( $days > 0 ) {
		forget( "created < %s AND status <> 'queued'", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) );
	}
	shorten();
}

/**
 * Keeps the list within a number of rows, also when the days are many or somebody floods the site.
 *
 * @param int $most Rows to keep.
 */
function shorten( $most = 100000 ) {
	global $wpdb;
	$last = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', table(), $most ) ); // phpcs:ignore WordPress.DB
	if ( $last ) {
		forget( "id <= %d AND status <> 'queued'", $last );
	}
}

/**
 * Messages of the last days.
 *
 * @param int $days How many days, today included.
 * @return array Day, such as 2026-01-31 => array( sent, failed ).
 */
function last_days( $days ) {
	global $wpdb;
	static $known = array();
	if ( isset( $known[ $days ] ) ) {
		return $known[ $days ];
	}
	$zone  = wp_timezone();
	$start = new \DateTimeImmutable( 'today -' . ( $days - 1 ) . ' days', $zone );
	$rows  = array();
	for ( $i = 0; $i < $days; $i++ ) {
		$rows[ $start->modify( "+$i days" )->format( 'Y-m-d' ) ] = array( 0, 0 );
	}
	$from = $start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	// By quarter of an hour, which every time zone respects: the days are those of the site, not of the database.
	$hours = $wpdb->get_results( $wpdb->prepare( "SELECT CONCAT(DATE_FORMAT(created, '%%Y-%%m-%%d %%H:'), LPAD(FLOOR(MINUTE(created) / 15) * 15, 2, '0'), ':00') AS hour, status, COUNT(*) AS total FROM %i WHERE created >= %s GROUP BY hour, status", table(), $from ) ); // phpcs:ignore WordPress.DB
	foreach ( $hours as $row ) {
		$day = get_date_from_gmt( $row->hour, 'Y-m-d' );
		if ( isset( $rows[ $day ] ) && ! in_array( $row->status, array( 'held', 'queued' ), true ) ) {
			$rows[ $day ][ in_array( $row->status, array( 'failed', 'resent' ), true ) ? 1 : 0 ] += (int) $row->total;
		}
	}
	$known[ $days ] = $rows;
	return $rows;
}
