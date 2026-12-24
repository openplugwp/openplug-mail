<?php
/**
 * Connects the log to the WordPress tools that export and erase personal data.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

add_filter( 'wp_privacy_personal_data_exporters', __NAMESPACE__ . '\\register_exporter' );
add_filter( 'wp_privacy_personal_data_erasers', __NAMESPACE__ . '\\register_eraser' );
add_action( 'admin_init', __NAMESPACE__ . '\\suggest_policy' );

/**
 * Adds the exporter.
 *
 * @param array $exporters Exporters.
 * @return array
 */
function register_exporter( $exporters ) {
	$exporters['openplug-mail'] = array(
		'exporter_friendly_name' => __( 'Email log', 'openplug-mail' ),
		'callback'               => __NAMESPACE__ . '\\export_personal_data',
	);
	return $exporters;
}

/**
 * Adds the eraser.
 *
 * @param array $erasers Erasers.
 * @return array
 */
function register_eraser( $erasers ) {
	$erasers['openplug-mail'] = array(
		'eraser_friendly_name' => __( 'Email log', 'openplug-mail' ),
		'callback'             => __NAMESPACE__ . '\\erase_personal_data',
	);
	return $erasers;
}

/**
 * Whether a text holds exactly this address, and not a longer one that contains it.
 *
 * @param string $text  Text.
 * @param string $email Address.
 * @return bool
 */
function mentions( $text, $email ) {
	return (bool) preg_match( '/(?<![\w.+-])' . preg_quote( $email, '/' ) . '(?![\w-]|\.\w)/i', $text );
}

/**
 * IDs of the rows where an address appears, also as part of a longer one.
 *
 * @param string $email Address.
 * @param int    $limit How many, 0 for all.
 * @param int    $skip  How many to skip.
 * @return int[]
 */
function rows_about( $email, $limit = 0, $skip = 0 ) {
	global $wpdb;
	$like = '%' . $wpdb->esc_like( $email ) . '%';
	// phpcs:ignore WordPress.DB
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE recipients LIKE %s OR headers LIKE %s OR subject LIKE %s OR body LIKE %s ORDER BY id LIMIT %d OFFSET %d', table(), $like, $like, $like, $like, $limit ? $limit : PHP_INT_MAX, $skip ) ) );
}

/**
 * One row, if it holds exactly this address. One at a time, because each can be large.
 *
 * @param int    $id    Row ID.
 * @param string $email Address.
 * @return object|null
 */
function row_about( $id, $email ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', table(), $id ) ); // phpcs:ignore WordPress.DB
	return $row && ( mentions( $row->recipients, $email ) || mentions( $row->headers, $email ) || mentions( $row->subject, $email ) || mentions( $row->body, $email ) ) ? $row : null;
}

/**
 * Exports the messages of a person.
 *
 * @param string $email Address.
 * @param int    $page  Page.
 * @return array
 */
function export_personal_data( $email, $page = 1 ) {
	$items = array();
	$ids   = rows_about( $email, 10, 10 * ( max( 1, (int) $page ) - 1 ) );
	foreach ( $ids as $id ) {
		$row = row_about( $id, $email );
		if ( ! $row ) {
			continue;
		}
		$data = array(
			array(
				'name'  => __( 'Date', 'openplug-mail' ),
				'value' => $row->created . ' UTC',
			),
			array(
				'name'  => __( 'Subject', 'openplug-mail' ),
				'value' => $row->subject,
			),
		);
		// The text may be about others, unless it was written to this person only.
		if ( '' !== $row->body && 1 === count( recipients( $row ) ) && mentions( $row->recipients, $email ) ) {
			$data[] = array(
				'name'  => __( 'Message', 'openplug-mail' ),
				'value' => wp_strip_all_tags( $row->body ),
			);
		}
		$items[] = array(
			'group_id'    => 'openplug-mail',
			'group_label' => __( 'Messages sent by the site', 'openplug-mail' ),
			'item_id'     => 'openplug-mail-' . $row->id,
			'data'        => $data,
		);
	}
	return array(
		'data' => $items,
		'done' => count( $ids ) < 10,
	);
}

/**
 * Deletes the messages of a person from the log.
 *
 * @param string $email Address.
 * @return array
 */
function erase_personal_data( $email ) {
	global $wpdb;
	$removed = 0;
	foreach ( rows_about( $email ) as $id ) {
		if ( row_about( $id, $email ) ) {
			$removed += forget( 'id = %d', $id );
		}
	}
	$failing = failures();
	foreach ( $failing as $account => $one ) {
		if ( mentions( $one['error'], $email ) ) {
			$failing[ $account ]['error'] = str_ireplace( $email, '…', $one['error'] );
			update_option( 'openplug_mail_failing', $failing, false );
		}
	}
	return array(
		'items_removed'  => $removed,
		'items_retained' => 0,
		'messages'       => array(),
		'done'           => true,
	);
}

/**
 * Suggests a text for the privacy policy.
 */
function suggest_policy() {
	if ( ! value( 'log' ) ) {
		return;
	}
	$days = (int) value( 'days' );
	$text = __( 'This site keeps a list of the emails it sends, with recipient, subject, date and result.', 'openplug-mail' );
	if ( value( 'keep_body' ) ) {
		$text .= ' ' . __( 'The text of the messages is kept too.', 'openplug-mail' );
	} else {
		$text .= ' ' . __( 'The text is kept only for messages that could not be sent, until they are.', 'openplug-mail' );
	}
	if ( value( 'keep_files' ) && value( 'keep_body' ) ) {
		$text .= ' ' . __( 'So are the attachments.', 'openplug-mail' );
	}
	if ( microsoft() ) {
		$text .= ' ' . __( 'The messages leave through Microsoft.', 'openplug-mail' );
	}
	if ( $days ) {
		/* translators: %s: number of days. */
		$text .= ' ' . sprintf( _n( 'It is deleted after %s day.', 'It is deleted after %s days.', $days, 'openplug-mail' ), number_format_i18n( $days ) );
	}
	wp_add_privacy_policy_content( 'OPMail', '<p>' . esc_html( $text ) . '</p>' );
}
