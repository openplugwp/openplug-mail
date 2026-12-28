<?php
/**
 * Plugin Name:       OPMail
 * Description:       Sends WordPress email through your own mail server, with a test tool and a log.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            OpenPlugWP
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       openplug-mail
 * Update URI:        https://openplugwp.com/plugins/openplug-mail/
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.1.0';

// Of the table with the messages. Change it when the table does.
const TABLE = '1.2.0-2';

require_once __DIR__ . '/includes/suite.php';
require_once __DIR__ . '/includes/actions.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/send.php';
require_once __DIR__ . '/includes/second.php';
require_once __DIR__ . '/includes/microsoft.php';
require_once __DIR__ . '/includes/queue.php';
require_once __DIR__ . '/includes/quiet.php';
require_once __DIR__ . '/includes/files.php';
require_once __DIR__ . '/includes/report.php';
require_once __DIR__ . '/includes/alert.php';
require_once __DIR__ . '/includes/log.php';
require_once __DIR__ . '/includes/health.php';
require_once __DIR__ . '/includes/privacy.php';

/**
 * Loads what only the dashboard needs, and who asks for it from outside: see actions.php.
 */
function load_admin() {
	require_once __DIR__ . '/includes/providers.php';
	require_once __DIR__ . '/includes/domain.php';
	require_once __DIR__ . '/includes/setup.php';
	require_once __DIR__ . '/includes/guide.php';
	require_once __DIR__ . '/includes/admin.php';
	require_once __DIR__ . '/includes/abilities.php';
	require_once __DIR__ . '/includes/moves.php';
}
if ( is_admin() ) {
	load_admin();
}

/**
 * Settings of the plugin.
 *
 * @return Settings
 */
function settings() {
	static $settings = null;
	if ( null === $settings ) {
		$settings = new Settings(
			'openplug_mail',
			array(
				'signin'      => 'password',
				'ms_client'   => '',
				'ms_tenant'   => '',
				'ms_secret'   => '',
				'ms_until'    => '',
				'host'        => '',
				'port'        => 587,
				'encryption'  => 'tls',
				'auth'        => 1,
				'user'        => '',
				'password'    => '',
				'from_email'  => '',
				'from_name'   => '',
				'force_from'  => 0,
				'log'         => 1,
				'keep_body'   => 0,
				'keep_files'  => 0,
				'days'        => 30,
				'hold'        => 0,
				'background'  => 0,
				'quiet'       => array(),
				'report'      => 'off',
				'report_to'   => '',
				'second'      => 'off',
				'host2'       => '',
				'port2'       => 587,
				'encryption2' => 'tls',
				'auth2'       => 1,
				'user2'       => '',
				'password2'   => '',
				'from_email2' => '',
				'alert'       => 'off',
				'alert_url'   => '',
				'alert_token' => '',
				'alert_chat'  => '',
			),
			__NAMESPACE__ . '\\settings_page'
		);
	}
	return $settings;
}
settings();

/**
 * Whether wp-config.php fixes a setting.
 *
 * @param string $key Setting name.
 * @return bool
 */
function fixed( $key ) {
	return defined( 'OPENPLUG_MAIL_' . strtoupper( $key ) );
}

/**
 * Who can change the server and read the log. In a network, only who runs it: a test message
 * connects to any address, which the administrator of one site should not be able to do.
 *
 * @return string
 */
function capability() {
	return is_multisite() ? 'manage_network_options' : 'manage_options';
}

/**
 * A setting, unless wp-config.php fixes it: OPENPLUG_MAIL_HOST, OPENPLUG_MAIL_PASSWORD and so on.
 *
 * @param string $key Setting name.
 * @return mixed
 */
function value( $key ) {
	if ( 'host' === $key && microsoft() ) {
		return 'smtp.office365.com'; // The rest of the plugin knows Microsoft by this name. The other server stays saved.
	}
	if ( fixed( $key ) ) {
		return constant( 'OPENPLUG_MAIL_' . strtoupper( $key ) );
	}
	$value = settings()->get( $key );
	if ( 'password' === $key || 'password2' === $key ) {
		return decrypt( $value, server( array(), substr( $key, 8 ) ) );
	}
	return $value;
}

/**
 * An address or a token that opens your chat, kept encrypted.
 *
 * @param string $key Setting name.
 * @return string
 */
function secret( $key ) {
	return fixed( $key ) ? (string) value( $key ) : decrypt( settings()->get( $key ), 'alert' );
}

register_activation_hook(
	__FILE__,
	function () {
		if ( false === get_option( 'openplug_mail_db' ) ) {
			settings()->begin();
		}
		maybe_install();
	}
);
register_deactivation_hook(
	__FILE__,
	function ( $network ) {
		$until = time() + 20;
		foreach ( $network && is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 ) as $site ) {
			$site && switch_to_blog( $site );
			empty_queue( max( 0, $until - time() ) );
			wp_clear_scheduled_hook( 'openplug_mail_daily' );
			wp_clear_scheduled_hook( 'openplug_mail_alert' );
			wp_clear_scheduled_hook( 'openplug_mail_queue' );
			$site && restore_current_blog();
		}
	}
);
