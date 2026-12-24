<?php
/**
 * A report of the messages, by email: for who looks after the site, or for the client.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

add_action( 'openplug_mail_daily', __NAMESPACE__ . '\\report_in_time' );

/**
 * Who gets the report.
 *
 * @return string[]
 */
function report_to() {
	$to = array_filter( array_map( 'trim', explode( ',', (string) value( 'report_to' ) ) ), 'is_email' );
	return $to ? array_values( $to ) : array( Suite::address() );
}

/**
 * Cleans the addresses.
 *
 * @param mixed  $value Submitted value.
 * @param string $old   Previous value.
 * @return string
 */
function clean_report_to( $value, $old ) {
	$all = array_filter( array_map( 'trim', preg_split( '/[,;\s]+/', is_string( $value ) ? $value : '' ) ), 'strlen' );
	foreach ( $all as $one ) {
		if ( ! is_email( $one ) ) {
			/* translators: %s: what was written. */
			add_settings_error( 'openplug_mail', 'openplug_mail_report', sprintf( __( '%s is not an email address.', 'openplug-mail' ), esc_html( $one ) ) );
			return (string) $old;
		}
	}
	return implode( ', ', array_slice( array_unique( $all ), 0, 10 ) );
}

/**
 * Once a day looks whether a new week or a new month began. The first report comes at the next one.
 */
function report_in_time() {
	$every = value( 'report' );
	if ( 'off' === $every || ! value( 'log' ) || value( 'hold' ) ) {
		return;
	}
	$now  = $every . wp_date( 'month' === $every ? 'Y-m' : 'o-W' );
	$last = (string) get_option( 'openplug_mail_reported' );
	if ( $now === $last ) {
		return;
	}
	update_option( 'openplug_mail_reported', $now, false ); // Before sending: a report that fails is not worth ten more.
	if ( 0 === strpos( $last, $every ) ) {
		send_report();
	}
}

/**
 * Who sent the messages, the most first.
 *
 * @param int $days Last days.
 * @param int $most How many to say.
 * @return array Name => messages.
 */
function who_sends( $days, $most = 5 ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT source, COUNT(*) AS total FROM %i WHERE created >= %s AND status <> 'held' AND source <> '' GROUP BY source ORDER BY total DESC LIMIT %d", table(), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), $most ) );
	$names = array();
	foreach ( $rows as $row ) {
		$names[ origin_name( $row->source ) ] = (int) $row->total;
	}
	return $names;
}

/**
 * Sends the report.
 *
 * @param string[] $to Addresses, or empty for those in the settings.
 * @return bool
 */
function send_report( array $to = array() ) {
	$site   = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	$long   = 'month' === value( 'report' ) ? 30 : 7;
	$days   = last_days( $long );
	$sent   = array_sum( wp_list_pluck( $days, 0 ) );
	$failed = array_sum( wp_list_pluck( $days, 1 ) );
	$cell   = 'padding:12px 16px;border:1px solid #dcdcde;border-radius:6px';
	/* translators: %s: name of the site. */
	$subject = sprintf( __( 'The email of %s', 'openplug-mail' ), $site );

	$html  = '<div style="max-width:560px;margin:0 auto;padding:24px;font:16px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;color:#1e1e1e"><h1 style="margin:0 0 4px;font-size:20px;line-height:1.3">' . esc_html( $subject ) . '</h1>';
	/* translators: %s: number of days. */
	$html .= '<p style="margin:0 0 20px;color:#646970">' . esc_html( sprintf( __( 'The last %s days.', 'openplug-mail' ), number_format_i18n( $long ) ) ) . '</p>';
	$html .= '<table role="presentation" cellspacing="8" style="width:100%;border-collapse:separate"><tr><td style="' . $cell . '"><strong style="font-size:26px">' . esc_html( number_format_i18n( $sent ) ) . '</strong><br>' . esc_html__( 'sent', 'openplug-mail' ) . '</td><td style="' . $cell . '"><strong style="font-size:26px;color:' . ( $failed ? '#b32d2e' : '#1e1e1e' ) . '">' . esc_html( number_format_i18n( $failed ) ) . '</strong><br>' . esc_html__( 'failed', 'openplug-mail' ) . '</td></tr></table>';
	$html .= report_chart( last_days( 30 ) );
	$who   = who_sends( $long );
	if ( $who ) {
		$html .= '<h2 style="margin:24px 0 8px;font-size:16px">' . esc_html__( 'Who sent them', 'openplug-mail' ) . '</h2><table role="presentation" style="width:100%;border-collapse:collapse">';
		foreach ( $who as $name => $total ) {
			$html .= '<tr><td style="padding:6px 0;border-bottom:1px solid #f0f0f1">' . esc_html( $name ) . '</td><td style="padding:6px 0;border-bottom:1px solid #f0f0f1;text-align:right">' . esc_html( number_format_i18n( $total ) ) . '</td></tr>';
		}
		$html .= '</table>';
	}
	$html .= '<p style="margin-top:32px;font-size:13px;color:#646970">' . esc_html( home_url() ) . '</p></div>';
	return (bool) wp_mail( $to ? $to : report_to(), $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
}

/**
 * The days as bars, drawn with a table: mail programs show little else.
 *
 * @param array $days See last_days().
 * @return string
 */
function report_chart( array $days ) {
	$most = max( array_map( 'array_sum', $days ) );
	if ( ! $most ) {
		return '';
	}
	$bars = '';
	foreach ( $days as $day => $numbers ) {
		$good  = (int) round( 80 * $numbers[0] / $most );
		$bad   = $numbers[1] ? max( 3, (int) round( 80 * $numbers[1] / $most ) ) : 0;
		$bars .= '<td style="padding:0 1px;vertical-align:bottom;height:84px" title="' . esc_attr( date_i18n( 'j M', strtotime( $day ) ) . ': ' . array_sum( $numbers ) ) . '">' . ( $bad ? '<div style="height:' . $bad . 'px;background:#b32d2e;font-size:0">&nbsp;</div>' : '' ) . '<div style="height:' . max( 1, $good ) . 'px;background:' . ( $good ? '#2271b1' : '#dcdcde' ) . ';font-size:0">&nbsp;</div></td>';
	}
	return '<h2 style="margin:24px 0 8px;font-size:16px">' . esc_html__( 'Last 30 days', 'openplug-mail' ) . '</h2><table role="presentation" cellspacing="0" cellpadding="0" style="width:100%;table-layout:fixed;border-collapse:collapse;border-bottom:1px solid #c3c4c7"><tr>' . $bars . '</tr></table><p style="margin:4px 0 0;font-size:13px;color:#646970"><span style="color:#2271b1">■</span> ' . esc_html__( 'Sent', 'openplug-mail' ) . ' &nbsp; <span style="color:#b32d2e">■</span> ' . esc_html__( 'Failed', 'openplug-mail' ) . '</p>';
}
