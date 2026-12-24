<?php
/**
 * The messages WordPress sends by itself: which ones can stay home.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

add_filter( 'wp_send_new_user_notification_to_admin', __NAMESPACE__ . '\\quiet_new_user', 20 );
add_filter( 'notify_post_author', __NAMESPACE__ . '\\quiet_comment', 20 );
add_filter( 'notify_moderator', __NAMESPACE__ . '\\quiet_moderation', 20 );
add_filter( 'auto_core_update_send_email', __NAMESPACE__ . '\\quiet_core', 20, 2 );
add_filter( 'auto_plugin_update_send_email', __NAMESPACE__ . '\\quiet_updates', 20, 2 );
add_filter( 'auto_theme_update_send_email', __NAMESPACE__ . '\\quiet_updates', 20, 2 );
add_filter( 'send_core_update_notification_email', __NAMESPACE__ . '\\quiet_version', 20 );
add_action( 'init', __NAMESPACE__ . '\\quiet_password' );

/**
 * The messages that can be turned off: what happened, and who gets it.
 *
 * @return array
 */
function quiet_choices() {
	return array(
		'new_user'   => __( 'Somebody registered: to you', 'openplug-mail' ),
		'password'   => array( __( 'A user chose a new password: to you', 'openplug-mail' ), __( 'The user gets a message of their own, which always leaves.', 'openplug-mail' ) ),
		'comment'    => __( 'There is a new comment: to who wrote the post', 'openplug-mail' ),
		'moderation' => array( __( 'A comment waits for approval: to you', 'openplug-mail' ), __( 'Without it, look in Comments now and then.', 'openplug-mail' ) ),
		'updated'    => array( __( 'WordPress, a plugin or a theme updated itself: to you', 'openplug-mail' ), __( 'If an update fails, you are told anyway.', 'openplug-mail' ) ),
		'version'    => __( 'There is a new version of WordPress: to you', 'openplug-mail' ),
	);
}

/**
 * Whether one of them stays home.
 *
 * @param string $which One of quiet_choices().
 * @return bool
 */
function quiet( $which ) {
	return in_array( $which, (array) value( 'quiet' ), true );
}

/**
 * A new user, to the administrator.
 *
 * @param bool $send Whether it leaves.
 * @return bool
 */
function quiet_new_user( $send ) {
	return quiet( 'new_user' ) ? false : $send;
}

/**
 * A new comment, to the author of the post.
 *
 * @param bool $send Whether it leaves.
 * @return bool
 */
function quiet_comment( $send ) {
	return quiet( 'comment' ) ? false : $send;
}

/**
 * A comment to approve.
 *
 * @param bool $send Whether it leaves.
 * @return bool
 */
function quiet_moderation( $send ) {
	return quiet( 'moderation' ) ? false : $send;
}

/**
 * WordPress updated itself, or could not. What went wrong always leaves.
 *
 * @param bool   $send Whether it leaves.
 * @param string $type success, fail, manual or critical.
 * @return bool
 */
function quiet_core( $send, $type = '' ) {
	return ( 'success' === $type && quiet( 'updated' ) ) || ( 'manual' === $type && quiet( 'version' ) ) ? false : $send;
}

/**
 * Plugins or themes updated themselves. What went wrong always leaves.
 *
 * @param bool  $send    Whether it leaves.
 * @param array $results Results.
 * @return bool
 */
function quiet_updates( $send, $results = array() ) {
	if ( ! quiet( 'updated' ) ) {
		return $send;
	}
	foreach ( (array) $results as $one ) {
		if ( ! isset( $one->result ) || true !== $one->result ) {
			return $send;
		}
	}
	return false;
}

/**
 * A new version of WordPress.
 *
 * @param bool $send Whether it leaves.
 * @return bool
 */
function quiet_version( $send ) {
	return quiet( 'version' ) ? false : $send;
}

/**
 * A changed password, to the administrator.
 */
function quiet_password() {
	if ( quiet( 'password' ) ) {
		remove_action( 'after_password_reset', 'wp_password_change_notification' );
	}
}
