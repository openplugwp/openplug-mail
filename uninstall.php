<?php
/**
 * Removes settings and log.
 *
 * @package OpenPlug\Mail
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require __DIR__ . '/includes/leave.php';

( static function () {
	$sites = is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 );
	foreach ( $sites as $site ) {
		$site && switch_to_blog( $site );
		global $wpdb;
		delete_option( 'openplug_mail' );
		delete_option( 'openplug_mail_db' );
		delete_option( 'openplug_mail_failing' );
		delete_option( 'openplug_mail_route' );
		delete_option( 'openplug_mail_domain' );
		delete_option( 'openplug_mail_told' );
		delete_option( 'openplug_mail_silent' );
		delete_option( 'openplug_mail_microsoft' );
		delete_option( 'openplug_mail_reported' );
		// The attachments that were kept.
		$folder = (string) get_option( 'openplug_mail_folder' );
		$place  = wp_upload_dir( null, false );
		if ( preg_match( '/^openplug-mail-[A-Za-z0-9]{24}$/', $folder ) && is_dir( $place['basedir'] . '/' . $folder ) ) {
			foreach ( array_diff( (array) scandir( $place['basedir'] . '/' . $folder ), array( '.', '..' ) ) as $file ) {
				wp_delete_file( $place['basedir'] . '/' . $folder . '/' . $file );
			}
			rmdir( $place['basedir'] . '/' . $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		delete_option( 'openplug_mail_folder' );
		// Results of tests nobody looked at.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient%openplug\_mail\_%'" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}openplug_mail_log" ); // phpcs:ignore WordPress.DB
		wp_clear_scheduled_hook( 'openplug_mail_daily' );
		wp_clear_scheduled_hook( 'openplug_mail_alert' );
		wp_clear_scheduled_hook( 'openplug_mail_queue' );
		$site && restore_current_blog();
	}
} )();
