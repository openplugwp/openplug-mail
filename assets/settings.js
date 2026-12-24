// Fills in the server of the chosen provider, and the usual port of each kind of encryption.
( function () {
	const provider = document.getElementById( 'openplug-provider' );
	const field = ( name ) => document.getElementById( 'openplug-' + name );
	const kinds = document.querySelectorAll( 'input[name="openplug_mail[encryption]"]' );
	const port = field( 'port' );
	const ports = { tls: '587', ssl: '465', none: '25' };

	kinds.forEach( ( kind ) => kind.addEventListener( 'change', () => {
		if ( port && Object.values( ports ).includes( port.value ) ) {
			port.value = ports[ kind.value ];
		}
	} ) );
	if ( ! provider ) {
		return;
	}
	const help = document.getElementById( 'openplug-provider-help' );
	const guide = document.getElementById( 'openplug-guide-google' );
	const explain = () => {
		help.textContent = provider.selectedOptions[ 0 ].dataset.help || '';
		if ( guide ) {
			guide.hidden = 'google' !== provider.value;
		}
	};
	provider.addEventListener( 'change', () => {
		const chosen = provider.selectedOptions[ 0 ].dataset;
		if ( chosen.host ) {
			kinds.forEach( ( kind ) => {
				kind.checked = kind.value === chosen.encryption;
			} );
			for ( const name of [ 'host', 'port' ] ) {
				if ( field( name ) ) {
					field( name ).value = chosen[ name ];
				}
			}
			if ( field( 'auth' ) ) {
				field( 'auth' ).checked = true;
				field( 'auth' ).dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		}
		explain();
	} );
	field( 'host' ).addEventListener( 'input', ( event ) => {
		const same = [ ...provider.options ].find( ( option ) => option.dataset.host === event.target.value.trim().toLowerCase() );
		provider.value = same ? same.value : '';
		explain();
	} );
	explain();
} )();
