<?php
/**
 * Notices when email does not leave the site.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_notices', __NAMESPACE__ . '\\print_notices' );
add_filter( 'site_status_tests', __NAMESPACE__ . '\\register_health_test' );

/**
 * Remembers that email is failing, until a message leaves with the same account.
 *
 * @param string $error   Error, empty when the message left.
 * @param string $how     lost: the message did not leave. second: it left through the second account.
 *                        check: no message, only the daily check. mild: only its recipient is wrong.
 * @param int    $account Account.
 */
function remember( $error, $how = 'lost', $account = 1 ) {
	$all = failures();
	$old = isset( $all[ $account ] ) ? $all[ $account ] : null;
	if ( '' === $error ) {
		if ( $old ) {
			unset( $all[ $account ] );
			$all ? update_option( 'openplug_mail_failing', $all, false ) : delete_option( 'openplug_mail_failing' );
		}
		plan_alert();
		return;
	}
	if ( 'mild' === $how && $old && 'mild' !== $old['how'] ) {
		return; // A wrong address must not hide that the server is down.
	}
	$all[ $account ] = array(
		'count' => $old && $how === $old['how'] ? (int) $old['count'] + 1 : 1,
		'how'   => $how,
		'error' => valid_text( substr( $error, 0, 500 ) ),
	);
	update_option( 'openplug_mail_failing', $all, false );
	plan_alert();
}

/**
 * What is failing, for each account.
 *
 * @return array[] Account => count, how, error.
 */
function failures() {
	$all = get_option( 'openplug_mail_failing' );
	if ( ! is_array( $all ) ) {
		return array();
	}
	return isset( $all['error'] ) ? array( 1 => $all + array( 'how' => 'lost' ) ) : $all; // Older data knows one account.
}

/**
 * The worst that is happening now.
 *
 * @return array|null count, how, error and account.
 */
function failing() {
	$worst = null;
	$order = array( 'mild', 'second', 'check', 'lost' );
	foreach ( failures() as $account => $one ) {
		if ( 2 === $account && 'sender' !== second() ) {
			continue; // It is not used any more.
		}
		if ( ! $worst || array_search( $one['how'], $order, true ) > array_search( $worst['how'], $order, true ) ) {
			$worst = $one + array( 'account' => $account );
		}
	}
	return $worst;
}

/**
 * Another plugin that replaced the function WordPress sends with, if any.
 *
 * @return string Name, or empty.
 */
function conflict() {
	$file = wp_normalize_path( (string) ( new \ReflectionFunction( 'wp_mail' ) )->getFileName() );
	// WordPress can be a link to another folder.
	if ( 0 === strpos( $file, wp_normalize_path( ABSPATH . WPINC . '/' ) ) || realpath( $file ) === realpath( ABSPATH . WPINC . '/pluggable.php' ) ) {
		return '';
	}
	$name = origin_name( origin( $file ) );
	return $name ? $name : wp_basename( $file );
}

/**
 * Name of a plugin or theme, as shown in the dashboard.
 *
 * @param string $origin See origin().
 * @return string Empty for WordPress.
 */
function origin_name( $origin ) {
	static $names = array();
	if ( ! $origin || 'core' === $origin ) {
		return $origin ? 'WordPress' : '';
	}
	if ( isset( $names[ $origin ] ) ) {
		return $names[ $origin ];
	}
	list( $type, $folder ) = array_pad( explode( ':', $origin, 2 ), 2, '' );
	$names[ $origin ]      = $folder;
	if ( 'theme' === $type ) {
		$names[ $origin ] = (string) wp_get_theme( $folder )->get( 'Name' );
	} else {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		foreach ( get_plugins() as $file => $plugin ) {
			if ( strtok( $file, '/' ) === $folder ) {
				$names[ $origin ] = $plugin['Name'];
				break;
			}
		}
	}
	$names[ $origin ] = $names[ $origin ] ? $names[ $origin ] : $folder;
	return $names[ $origin ];
}

/**
 * Address of a tab. Site Health also runs from cron, where the settings page isn't loaded.
 *
 * @param string $tab Tab.
 * @return string
 */
function page_url( $tab ) {
	return admin_url( 'admin.php?page=openplug-mail&tab=' . $tab );
}

/**
 * Everything that keeps email from leaving, the worst first.
 *
 * @return array[] Each with type (error or warning), text, tab and link.
 */
function problems() {
	$problems = array();
	$other    = conflict();
	if ( $other ) {
		$problems[] = array(
			'type' => 'error',
			'name' => __( 'Two plugins send the email', 'openplug-mail' ),
			/* translators: %s: name of a plugin. */
			'text' => sprintf( __( '%s sends the email of this site, so OPMail can’t do its job. Deactivate one of the two.', 'openplug-mail' ), $other ),
			'url'  => admin_url( 'plugins.php' ),
			'link' => __( 'Go to Plugins', 'openplug-mail' ),
		);
	}
	if ( value( 'hold' ) ) {
		$problems[] = array(
			'type' => 'warning',
			'name' => __( 'Test mode is on', 'openplug-mail' ),
			'text' => ( $other
				? __( 'Email test mode is on, but the other plugin may send messages anyway.', 'openplug-mail' )
				: __( 'Email test mode is on: customers get nothing from this site, and messages are only written in the list. Right for a copy of a site, wrong for the real one.', 'openplug-mail' )
			) . ( fixed( 'hold' ) ? ' ' . __( 'It is set in wp-config.php: to turn it off, remove OPENPLUG_MAIL_HOLD from there.', 'openplug-mail' ) : '' ),
			'url'  => fixed( 'hold' ) ? page_url( 'log' ) : page_url( 'settings' ) . '#openplug-group-hold',
			'link' => fixed( 'hold' ) ? __( 'See the messages', 'openplug-mail' ) : __( 'Turn test mode off', 'openplug-mail' ),
		);
	}
	if ( microsoft() ) {
		$kept = microsoft_account();
		$left = microsoft_days_left();
		if ( ! $kept || '' !== $kept['error'] ) {
			$problems[] = array(
				'type' => 'error',
				'name' => __( 'Sign in with Microsoft', 'openplug-mail' ),
				'text' => explain_error( $kept ? $kept['error'] : 'Microsoft: not signed in', true ),
				'url'  => page_url( 'settings' ) . '#openplug-group-microsoft',
				'link' => __( 'Go to the settings', 'openplug-mail' ),
			);
		} elseif ( null !== $left && $left <= 30 ) {
			$problems[] = array(
				'type' => 'warning',
				'name' => __( 'The secret of your Microsoft application is about to end', 'openplug-mail' ),
				'text' => $left < 0
					? __( 'Its last day has passed. Make a new one at Microsoft, paste it in the settings with its new date, and sign in again.', 'openplug-mail' )
					/* translators: %s: number of days. */
					: sprintf( _n( 'In %s day email stops leaving. Make a new secret at Microsoft, and paste it in the settings with its new date.', 'In %s days email stops leaving. Make a new secret at Microsoft, and paste it in the settings with its new date.', $left, 'openplug-mail' ), number_format_i18n( $left ) ),
				'url'  => page_url( 'settings' ),
				'link' => __( 'Go to the settings', 'openplug-mail' ),
			);
		}
	}
	$late = late();
	if ( $late ) {
		$problems[] = array(
			'type' => 'warning',
			'name' => __( 'Messages wait for too long', 'openplug-mail' ),
			/* translators: %s: number of messages. */
			'text' => sprintf( _n( '%s message should have left more than an hour ago. The scheduled tasks of WordPress do not run: ask your hosting to call wp-cron.php every 5 minutes, or turn off sending in the background.', '%s messages should have left more than an hour ago. The scheduled tasks of WordPress do not run: ask your hosting to call wp-cron.php every 5 minutes, or turn off sending in the background.', $late, 'openplug-mail' ), number_format_i18n( $late ) ),
			'url'  => page_url( 'log' ) . '&status=queued',
			'link' => __( 'See the messages', 'openplug-mail' ),
		);
	}
	if ( 'off' !== value( 'report' ) && ! value( 'log' ) ) {
		$problems[] = array(
			'type' => 'minor',
			'home' => 'warning',
			'name' => __( 'The report has nothing to say', 'openplug-mail' ),
			'text' => __( 'You asked for a report, but the list of the messages is off, so nobody counts them. Turn the list on.', 'openplug-mail' ),
			'url'  => page_url( 'settings' ),
			'link' => __( 'Go to the settings', 'openplug-mail' ),
		);
	}
	if ( password_lost() ) {
		$problems[] = array(
			'type' => 'error',
			'name' => __( 'Enter the password again', 'openplug-mail' ),
			'text' => 0 === strpos( settings()->get( 'password' ), 'v1:' )
				? __( 'OPMail now keeps the password of the mail server in a safer way, and needs it once more. Until then, email may not leave.', 'openplug-mail' )
				: __( 'The password of the mail server can’t be read any more, because the security keys or the server in wp-config.php changed. Enter it again.', 'openplug-mail' ),
			'url'  => page_url( 'settings' ),
			'link' => __( 'Go to the settings', 'openplug-mail' ),
		);
	}
	$failing = failing();
	if ( $failing ) {
		$how  = $failing['how'];
		$why  = explain_error( $failing['error'] );
		$text = sprintf(
			/* translators: 1: number of messages, 2: what is wrong and what to do. */
			_n( '%1$s email did not leave this site. %2$s', 'The last %1$s emails did not leave this site. %2$s', $failing['count'], 'openplug-mail' ),
			number_format_i18n( $failing['count'] ),
			$why
		);
		if ( 'second' === $how ) {
			/* translators: %s: what is wrong and what to do. */
			$text = sprintf( __( 'Messages leave through your second account, so nobody misses anything. %s', 'openplug-mail' ), $why );
		} elseif ( 'check' === $how ) {
			/* translators: %s: what is wrong and what to do. */
			$text = sprintf( __( 'The site could not log in to the mail server today, so the next message will not leave. %s', 'openplug-mail' ), $why );
		}
		$names      = array(
			'lost'   => __( 'Email does not leave', 'openplug-mail' ),
			'check'  => __( 'Email does not leave', 'openplug-mail' ),
			'second' => __( 'Your first mail account does not work', 'openplug-mail' ),
			'other'  => __( 'Your second mail account does not work', 'openplug-mail' ),
			'mild'   => __( 'An address was refused', 'openplug-mail' ),
		);
		$problems[] = array(
			'type' => 'mild' === $how ? 'minor' : ( 'second' === $how ? 'warning' : 'error' ),
			'name' => $names[ 2 === $failing['account'] && 'mild' !== $how ? 'other' : $how ],
			'text' => $text,
			'url'  => page_url( 'test' ),
			'link' => __( 'Send a test message', 'openplug-mail' ),
		);
	}
	if ( ! $other && '' !== trim( (string) value( 'host' ) ) && 'ours' !== route() ) {
		if ( 'other' === route() ) {
			$problems[] = array(
				'type' => 'warning',
				'name' => __( 'Email leaves another way', 'openplug-mail' ),
				'text' => __( 'The last message did not go through your mail server: another plugin changes how email is sent. Deactivate one of the two, then send a test message.', 'openplug-mail' ),
				'url'  => page_url( 'test' ),
				'link' => __( 'Send a test message', 'openplug-mail' ),
			);
		} elseif ( ! $failing ) {
			$problems[] = array(
				'type' => 'minor',
				'home' => 'warning',
				'name' => __( 'Try your mail server', 'openplug-mail' ),
				'text' => __( 'No message has been sent with the current settings yet, so we can’t tell whether they work.', 'openplug-mail' ),
				'url'  => page_url( 'test' ),
				'link' => __( 'Send a test message', 'openplug-mail' ),
			);
		}
	}
	foreach ( microsoft() ? array( '2' ) : array( '', '2' ) as $n ) {
		if ( fixed( 'password' . $n ) && ! ( fixed( 'host' . $n ) && fixed( 'port' . $n ) && fixed( 'encryption' . $n ) ) ) {
			$problems[] = array(
				'type' => 'minor',
				'name' => __( 'Fix the mail server in wp-config.php too', 'openplug-mail' ),
				/* translators: 1, 2, 3: names of constants. */
				'text' => sprintf( __( 'The password is in wp-config.php but the server is not. Define %1$s, %2$s and %3$s too, so nobody can send that password to another server.', 'openplug-mail' ), 'OPENPLUG_MAIL_HOST' . $n, 'OPENPLUG_MAIL_PORT' . $n, 'OPENPLUG_MAIL_ENCRYPTION' . $n ),
				'url'  => page_url( 'settings' ),
				'link' => __( 'Go to the settings', 'openplug-mail' ),
			);
		}
	}
	if ( 'off' !== value( 'second' ) && '' !== trim( (string) value( 'host' ) ) && ! second() ) {
		$problems[] = array(
			'type' => 'minor',
			'home' => 'warning',
			'name' => __( 'Finish the second account', 'openplug-mail' ),
			'text' => __( 'You turned on the second account, but its server is missing, so it is never used.', 'openplug-mail' ),
			'url'  => page_url( 'settings' ) . '#openplug-group-second',
			'link' => __( 'Finish the second account', 'openplug-mail' ),
		);
	}
	if ( 'off' !== value( 'alert' ) ) {
		$silent = (string) get_option( 'openplug_mail_silent' );
		if ( '' === secret( 'telegram' === value( 'alert' ) ? 'alert_token' : 'alert_url' ) || ( 'telegram' === value( 'alert' ) && '' === (string) value( 'alert_chat' ) ) ) {
			$problems[] = array(
				'type' => 'minor',
				'home' => 'warning',
				'name' => __( 'Finish the alerts in your chat', 'openplug-mail' ),
				'text' => __( 'You chose to be told in your chat when email stops, but something is missing, so no alert can reach you.', 'openplug-mail' ),
				'url'  => '' === secret( 'telegram' === value( 'alert' ) ? 'alert_token' : 'alert_url' ) ? page_url( 'settings' ) . '#openplug-group-alert' : page_url( 'test' ),
				'link' => __( 'Finish the alerts', 'openplug-mail' ),
			);
		} elseif ( '' !== $silent ) {
			$problems[] = array(
				'type' => 'minor',
				'home' => 'warning',
				'name' => __( 'The alerts do not reach your chat', 'openplug-mail' ),
				'text' => $silent,
				'url'  => page_url( 'test' ),
				'link' => __( 'Try the alerts', 'openplug-mail' ),
			);
		}
	}
	if ( ! fixed( 'password' ) && settings()->get( 'password' ) && keys_in_database() ) {
		$problems[] = array(
			'type' => 'minor',
			'name' => __( 'Add the security keys of your site', 'openplug-mail' ),
			'text' => __( 'The security keys of the site are not in wp-config.php, so a copy of the database is enough to read the password. Add them, or define OPENPLUG_MAIL_PASSWORD, then enter the password again.', 'openplug-mail' ),
			'url'  => 'https://developer.wordpress.org/advanced-administration/wordpress/wp-config/#security-keys',
			'link' => __( 'How to add them', 'openplug-mail' ),
		);
	}
	// The worst first, and what Home shows before what is only advice.
	$sorted = array( array(), array(), array(), array() );
	foreach ( $problems as $problem ) {
		$sorted[ 'error' === $problem['type'] ? 0 : ( 'warning' === $problem['type'] ? 1 : ( isset( $problem['home'] ) ? 2 : 3 ) ) ][] = $problem;
	}
	return array_merge( ...$sorted );
}

/**
 * Prints the problems on the Dashboard, on the list of plugins and on our own page.
 */
function print_notices() {
	$screen = get_current_screen();
	$ours   = settings()->is_here();
	if ( ! $screen || ! current_user_can( capability() ) || ( ! $ours && ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) ) {
		return;
	}
	// The first tab already says how things are, and the first steps are there to solve them.
	if ( $ours && ( settings()->needs_setup() || isset( $_GET['setup'] ) || ! ( isset( $_GET['tab'] ) && in_array( $_GET['tab'], array( 'test', 'settings' ), true ) ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return;
	}
	$here = isset( $_GET['tab'] ) ? page_url( sanitize_key( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	foreach ( problems() as $problem ) {
		if ( $here === $problem['url'] && isset( $problem['home'] ) ) {
			continue; // What it asks for is right here.
		}
		if ( 'minor' !== $problem['type'] || $ours ) {
			printf(
				'<div class="notice notice-%s"><p>%s <a href="%s">%s</a></p></div>',
				'error' === $problem['type'] ? 'error' : 'warning',
				esc_html( $problem['text'] ),
				esc_url( $problem['url'] ),
				esc_html( $problem['link'] )
			);
		}
	}
}

/**
 * Adds a test to Site Health.
 *
 * @param array $tests Tests.
 * @return array
 */
function register_health_test( $tests ) {
	$tests['direct']['openplug_mail'] = array(
		'label' => __( 'Email', 'openplug-mail' ),
		'test'  => __NAMESPACE__ . '\\health_test',
	);
	return $tests;
}

/**
 * Result for Site Health.
 *
 * @return array
 */
function health_test() {
	$problems = problems();
	$types    = wp_list_pluck( $problems, 'type' );
	$result   = array(
		'label'       => __( 'Your site can send email', 'openplug-mail' ),
		'status'      => 'good',
		'badge'       => array(
			'label' => __( 'Email', 'openplug-mail' ),
			'color' => 'blue',
		),
		'description' => '<p>' . esc_html__( 'Messages leave through your mail server, and the last one was accepted.', 'openplug-mail' ) . '</p>',
		'actions'     => '',
		'test'        => 'openplug_mail',
	);
	if ( $problems ) {
		$result['label']       = __( 'The email of your site needs attention', 'openplug-mail' );
		$result['status']      = in_array( 'error', $types, true ) ? 'critical' : 'recommended';
		$result['description'] = '<p>' . implode( '</p><p>', array_map( 'esc_html', wp_list_pluck( $problems, 'text' ) ) ) . '</p>';
	} elseif ( '' === trim( (string) value( 'host' ) ) ) {
		$result['label']       = __( 'Email leaves from the web server', 'openplug-mail' );
		$result['status']      = 'recommended';
		$result['description'] = '<p>' . esc_html__( 'Web servers are often not trusted, so messages may land in spam. Enter your mail server to send them through your own mailbox.', 'openplug-mail' ) . '</p>';
	}
	if ( 'good' !== $result['status'] && current_user_can( capability() ) ) {
		$result['actions'] = sprintf( '<p><a href="%s">%s</a></p>', esc_url( $problems ? $problems[0]['url'] : page_url( 'settings' ) ), esc_html( $problems ? $problems[0]['link'] : __( 'Go to the settings', 'openplug-mail' ) ) );
	}
	return $result;
}
