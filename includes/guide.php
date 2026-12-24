<?php
/**
 * Guides with small drawings of the pages of others, so that one recognizes the place. They are
 * drawings and not pictures: nothing to download, and they follow the language.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * The steps of a guide.
 *
 * @param string $which google or microsoft.
 * @return array[] Each with the text, the title of the page drawn, its lines, and which one to press.
 */
function guide_steps( $which ) {
	if ( 'microsoft' === $which ) {
		$texts = microsoft_steps();
		return array(
			array( $texts[0], 'entra.microsoft.com', array( 'Entra ID', 'App registrations', '+ New registration' ), 2 ),
			array( $texts[1], 'Register an application', array( 'Name: ' . wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ), '(•) Single tenant only', '( ) Multiple Entra ID tenants' ), 1 ),
			array( $texts[2], 'Redirect URI', array( 'Web  ▾', 'https://…/wp-admin/admin-post.php', 'Register' ), 1 ),
			array( $texts[3], 'Overview', array( 'Application (client) ID: 1a2b3c4d-…', 'Directory (tenant) ID: 5e6f7a8b-…' ), 0 ),
			array( $texts[4], 'Certificates & secrets', array( '+ New client secret', 'Value: abC8Q~… ⧉', 'Secret ID: 9c0d1e2f-…' ), 1 ),
			array( $texts[5], 'login.microsoftonline.com', array( 'Pick an account', 'info@' . sender_domain() ), 1 ),
		);
	}
	return array(
		array( __( 'Open the security page of your Google account, and turn on 2-Step Verification if it is off: without it, the next page does not exist.', 'openplug-mail' ), 'myaccount.google.com/security', array( '2-Step Verification', 'On since …' ), 0 ),
		array( __( 'Open the page of the app passwords, write the name of your site and press Create.', 'openplug-mail' ), 'App passwords', array( 'App name: ' . wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ), 'Create' ), 1 ),
		array( __( 'Google shows 16 letters, only once. Copy them and paste them here as the password: the spaces do not matter.', 'openplug-mail' ), 'Your app password', array( 'abcd efgh ijkl mnop', 'Done' ), 0 ),
	);
}

/**
 * Prints a guide.
 *
 * @param string $which google or microsoft.
 */
function render_guide( $which ) {
	echo '<ol class="openplug-guide" style="margin:16px 0 0;padding:0;list-style:none;display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(15rem,1fr));counter-reset:step">';
	foreach ( guide_steps( $which ) as $number => $step ) {
		echo '<li style="margin:0"><div aria-hidden="true" style="border:1px solid #c3c4c7;border-radius:6px;overflow:hidden;background:#fff;color:#1d2327;font-size:12px"><div style="padding:6px 10px;background:#f0f0f1;border-bottom:1px solid #c3c4c7;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' . esc_html( $step[1] ) . '</div><div style="padding:10px;min-height:5.5rem;box-sizing:border-box">';
		foreach ( $step[2] as $line => $text ) {
			echo '<div style="padding:4px 8px;margin-bottom:4px;border-radius:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;' . ( $line === $step[3] ? 'outline:2px solid var(--wp-admin-theme-color,#2271b1);font-weight:600' : 'background:#f6f7f7' ) . '">' . esc_html( $text ) . '</div>';
		}
		echo '</div></div><p style="margin:8px 0 0"><strong>' . esc_html( number_format_i18n( $number + 1 ) ) . '.</strong> ' . esc_html( $step[0] ) . '</p></li>';
	}
	echo '</ol>';
}
