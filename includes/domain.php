<?php
/**
 * Checks the DNS records that tell other servers who can send for a domain.
 *
 * @package OpenPlug\Mail
 */

namespace OpenPlug\Mail;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_post_openplug_mail_domain', __NAMESPACE__ . '\\handle_domain' );

/**
 * Domain of the sender.
 *
 * @return string
 */
function sender_domain() {
	$email = (string) value( 'from_email' );
	$host  = $email ? substr( strrchr( $email, '@' ), 1 ) : preg_replace( '/^www\./', '', (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) );
	return strtolower( (string) $host );
}

/**
 * TXT records of a name.
 *
 * @param string $name Name.
 * @return string[]|null Null when the DNS did not answer.
 */
function txt_records( $name ) {
	/**
	 * Provides the TXT records of a name, instead of asking the DNS.
	 *
	 * @param string[]|null $records Records, or null to ask.
	 * @param string        $name    Name.
	 */
	$records = apply_filters( 'openplug_mail_txt_records', null, $name );
	if ( is_array( $records ) ) {
		return $records;
	}
	if ( ! function_exists( 'dns_get_record' ) ) {
		return null;
	}
	$found = @dns_get_record( $name, DNS_TXT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- A failed lookup is a warning.
	return is_array( $found ) ? array_map( __NAMESPACE__ . '\\valid_text', array_filter( wp_list_pluck( $found, 'txt' ), 'is_string' ) ) : null;
}

/**
 * Checks a domain.
 *
 * @param string $domain Domain.
 * @return array[] Each with title, ok (true, false, or null when unknown), text and record.
 */
function check_domain( $domain ) {
	$host     = strtolower( trim( (string) value( 'host' ) ) );
	$provider = null;
	$results  = array();
	foreach ( providers() as $known ) {
		if ( $known[1] === $host ) {
			$provider = $known;
		}
		if ( isset( $known['domains'] ) && in_array( $domain, $known['domains'], true ) && $known[1] !== $host ) {
			return array(
				array(
					'title'  => __( 'Sender', 'openplug-mail' ),
					'ok'     => false,
					/* translators: 1: domain, 2: provider. */
					'text'   => sprintf( __( 'Addresses at %1$s can only send through the servers of %2$s. Use an address of your own domain, or that mail server.', 'openplug-mail' ), $domain, $known[0] ),
					'record' => '',
				),
			);
		}
	}

	$all = txt_records( $domain );
	$spf = null === $all ? array() : array_values( preg_grep( '/^v=spf1(\s|$)/i', $all ) );
	$row = array(
		'title'  => 'SPF',
		'ok'     => false,
		'record' => implode( "\n", $spf ),
	);
	if ( null === $all ) {
		$row['ok']   = null;
		$row['text'] = __( 'The DNS did not answer. Try again in a while.', 'openplug-mail' );
	} elseif ( ! $spf ) {
		$row['text'] = __( 'Missing. This record lists the servers that can send for your domain. Your mail provider tells you what to write in it.', 'openplug-mail' );
	} elseif ( count( $spf ) > 1 ) {
		$row['text'] = __( 'There is more than one, so none counts. Merge them into a single record.', 'openplug-mail' );
	} elseif ( preg_match( '/(^|\s)\+?all\b/i', $spf[0] ) ) {
		$row['text'] = __( 'It lets any server in the world send for your domain. It should end with ~all or -all.', 'openplug-mail' );
	} elseif ( $provider && isset( $provider['spf'] ) && false === stripos( $spf[0], $provider['spf'] ) && ! preg_match( '/\bredirect=/i', $spf[0] ) ) {
		$row['ok'] = null;
		/* translators: 1: provider, 2: text to look for. */
		$row['text'] = sprintf( __( 'It does not seem to mention %1$s. Customers usually have include:%2$s in it: check with them.', 'openplug-mail' ), $provider[0], $provider['spf'] );
	} else {
		$row['ok']   = true;
		$row['text'] = __( 'There is one, and it is written correctly. Check that it mentions your mail provider.', 'openplug-mail' );
		if ( $provider && isset( $provider['spf'] ) ) {
			$row['text'] = __( 'There is one, and it mentions your mail provider.', 'openplug-mail' );
		}
	}
	$results[] = $row;

	// Without a record of its own, a subdomain follows the domain above.
	$name  = $domain;
	$dmarc = array();
	while ( ! $dmarc && null !== $all && strpos( $name, '.' ) ) { // A DNS that doesn't answer is not asked twice.
		$all   = txt_records( '_dmarc.' . $name );
		$dmarc = null === $all ? array() : array_values( preg_grep( '/^v=DMARC1\s*(;|$)/i', $all ) );
		$name  = (string) substr( (string) strstr( $name, '.' ), 1 );
	}
	$row = array(
		'title'  => 'DMARC',
		'ok'     => false,
		'record' => implode( "\n", $dmarc ),
	);
	if ( null === $all ) {
		$row['ok']   = null;
		$row['text'] = __( 'The DNS did not answer. Try again in a while.', 'openplug-mail' );
	} elseif ( ! $dmarc ) {
		/* translators: %s: name of the record. */
		$row['text']   = sprintf( __( 'Missing. Gmail and others ask for it. To start, add a TXT record named %s with this value, which blocks nothing:', 'openplug-mail' ), '_dmarc.' . $domain );
		$row['record'] = 'v=DMARC1; p=none;';
	} elseif ( count( $dmarc ) > 1 ) {
		$row['text'] = __( 'There is more than one, so none counts. Keep a single record.', 'openplug-mail' );
	} elseif ( ! preg_match( '/;\s*p\s*=\s*(none|quarantine|reject)\b/i', $dmarc[0] ) ) {
		$row['text'] = __( 'It does not say what to do with false messages: p=none, p=quarantine or p=reject is missing.', 'openplug-mail' );
	} else {
		$row['ok']   = true;
		$row['text'] = __( 'There is one, and it is written correctly.', 'openplug-mail' );
	}
	$results[] = $row;

	// Its name is chosen by the provider. For those we know, it can be looked for.
	$signed = false;
	foreach ( null === $all || ! isset( $provider['dkim'] ) ? array() : $provider['dkim'] as $name ) {
		$signed = $signed || preg_grep( '/(^|;)\s*p=[^;\s]/i', (array) txt_records( $name . '._domainkey.' . $domain ) );
	}
	$results[] = array(
		'title'  => 'DKIM',
		'ok'     => $signed ? true : null,
		'text'   => $signed ? __( 'There is one: your messages are signed.', 'openplug-mail' ) : ( isset( $provider['dkim'] )
			/* translators: %s: provider. */
			? sprintf( __( 'We did not find it under the usual name. Look for DKIM in the settings of %s and turn it on.', 'openplug-mail' ), $provider[0] )
			: __( 'This one can’t be checked from here: only your mail provider knows its name. Look for DKIM in their settings and turn it on.', 'openplug-mail' ) ),
		'record' => '',
	);
	return $results;
}

/**
 * Prints the check of the domain.
 */
function render_domain() {
	$domain = sender_domain();
	$result = get_option( 'openplug_mail_domain' );

	settings()->open_panel( __( 'Your domain', 'openplug-mail' ), __( 'Other servers read three records of your domain to decide whether a message is really yours. When they are wrong, messages land in spam.', 'openplug-mail' ) );
	echo '<div class="openplug-body">';
	settings()->open_form( 'openplug_mail_domain' );
	/* translators: %s: domain. */
	submit_button( sprintf( __( 'Check %s', 'openplug-mail' ), $domain ), 'secondary', 'submit', false );
	echo '</form>';
	if ( ! is_array( $result ) || $result['domain'] !== $domain ) {
		echo '</div>';
		settings()->close_panel();
		return;
	}
	/* translators: %s: how long ago. */
	echo '<p class="description">' . esc_html( sprintf( __( 'Checked %s ago.', 'openplug-mail' ), human_time_diff( $result['time'] ) ) ) . '</p><ul class="openplug-records">';
	foreach ( $result['rows'] as $row ) {
		$label = true === $row['ok'] ? __( 'Good', 'openplug-mail' ) : ( false === $row['ok'] ? __( 'To fix', 'openplug-mail' ) : __( 'To check', 'openplug-mail' ) );
		echo '<li><div><strong>' . esc_html( $row['title'] ) . '</strong> <span class="openplug-mood openplug-' . ( true === $row['ok'] ? 'good' : ( false === $row['ok'] ? 'bad' : 'warning' ) ) . '">' . esc_html( $label ) . '</span><p>' . esc_html( $row['text'] ) . '</p>';
		foreach ( array_filter( explode( "\n", $row['record'] ) ) as $record ) {
			/* translators: %s: name of a DNS record. */
			settings()->copy( $record, sprintf( __( 'Copy the %s record', 'openplug-mail' ), $row['title'] ) );
		}
		echo '</div></li>';
	}
	echo '</ul><p class="description">' . esc_html__( 'You change these records where you manage the domain. It can take some hours before everyone sees the change.', 'openplug-mail' ) . '</p></div>';
	settings()->close_panel();
}

/**
 * Runs the check.
 */
function handle_domain() {
	settings()->verify( 'openplug_mail_domain' );
	$domain = sender_domain();
	if ( ! preg_match( '/^(?:[a-z0-9_](?:[a-z0-9_-]*[a-z0-9])?\.)+[a-z0-9-]{2,}$/', $domain ) ) {
		settings()->finish( 'test', __( 'The sender has no domain that can be checked.', 'openplug-mail' ), 'error' );
	}
	update_option(
		'openplug_mail_domain',
		array(
			'domain' => $domain,
			'rows'   => check_domain( $domain ),
			'time'   => time(),
		),
		false
	);
	settings()->finish( 'test', __( 'Checked now. Here is what was found.', 'openplug-mail' ) );
}

/**
 * What the last check of the domain found.
 *
 * @return array|null Null when the domain was never checked. Otherwise fix: names of the records to fix.
 */
function domain_state() {
	$result = get_option( 'openplug_mail_domain' );
	if ( ! is_array( $result ) || sender_domain() !== $result['domain'] ) {
		return null;
	}
	return array(
		'fix' => wp_list_pluck( wp_list_filter( $result['rows'], array( 'ok' => false ) ), 'title' ),
	);
}
