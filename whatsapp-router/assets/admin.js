/**
 * Impostazioni → WhatsApp: la modale di Aggiungi sito, le conferme, Copia e il Salva acceso solo con modifiche. I
 * testi arrivano tradotti dalla pagina, negli attributi data-.
 */
document
	.querySelectorAll( '[data-hb-dialog]' )
	.forEach( ( button ) =>
		button.addEventListener( 'click', () =>
			document.getElementById( button.dataset.hbDialog ).showModal()
		)
	);

document
	.querySelectorAll( '[data-hb-close]' )
	.forEach( ( button ) =>
		button.addEventListener( 'click', () =>
			button.closest( 'dialog' ).close()
		)
	);

document.querySelectorAll( 'form[data-hb-confirm]' ).forEach( ( form ) =>
	form.addEventListener( 'submit', ( event ) => {
		// eslint-disable-next-line no-alert -- conferma prima di un'azione che non si annulla.
		if ( ! window.confirm( form.dataset.hbConfirm ) ) {
			event.preventDefault();
		}
	} )
);

// Senza gli appunti del browser (fuori da https e da localhost) il testo resta selezionato, da copiare a mano.
document.querySelectorAll( '[data-hb-copy]' ).forEach( ( button ) => {
	const text = button.querySelector( '.hb-button__text' );
	const label = text.textContent;
	button.addEventListener( 'click', () => {
		const input = document.getElementById( button.dataset.hbCopy );
		input.select();
		window.navigator.clipboard?.writeText( input.value ).then( () => {
			text.textContent = button.dataset.copied;
			setTimeout( () => ( text.textContent = label ), 2000 );
		} );
	} );
} );

document.querySelectorAll( '[data-hb-save]' ).forEach( ( button ) => {
	let dirty = false;
	button.disabled = true;
	button.form.addEventListener( 'input', () => {
		dirty = true;
		button.disabled = false;
	} );
	button.form.addEventListener( 'submit', () => ( dirty = false ) );
	window.addEventListener( 'beforeunload', ( event ) => {
		if ( dirty ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );
} );
