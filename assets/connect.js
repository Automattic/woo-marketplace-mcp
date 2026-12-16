( function () {
	if ( ! navigator.clipboard ) {
		return;
	}
	const { __ } = wp.i18n;

	document.querySelectorAll( '.wmm-copy-button' ).forEach( ( button ) => {
		const label = button.firstChild;
		const original = label.textContent;
		button.hidden = false;
		button.addEventListener( 'click', async () => {
			const value = button.parentElement.querySelector( 'code' ).textContent;
			let message = __( 'Copied', 'woo-marketplace-mcp' );
			try {
				await navigator.clipboard.writeText( value );
			} catch ( error ) {
				message = __( 'Could not copy', 'woo-marketplace-mcp' );
			}
			label.textContent = message;
			wp.a11y.speak( message );
			setTimeout( () => {
				label.textContent = original;
			}, 2000 );
		} );
	} );
} )();
