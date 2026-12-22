// Il popup nel sito (modules/popups/src/Module.php). Il server l'ha già scelto per il periodo; qui si ricontrollano la
// fine, perché con la cache di pagina l'HTML può essere vecchio, e la chiusura, che sta solo nel browser: la data in
// localStorage non va al server e non è un cookie.

const DAY = 86400000;

// Si apre da solo 2 secondi dopo il caricamento: prima la pagina, poi il popup.
const DELAY = 2000;

/**
 * Se il popup si apre da solo adesso. Senza WordPress: lo prova tests/js/popup.test.js.
 *
 * @param {Object}      rules      Da Module::html().
 * @param {number|null} rules.end  In secondi; null senza fine.
 * @param {number}      rules.days Dopo la chiusura non torna per tanti giorni.
 * @param {number}      now        In millisecondi.
 * @param {number|null} closed     Quando chi guarda l'ha chiuso, in millisecondi; Infinity dopo un form inviato.
 * @return {boolean} Aprirlo.
 */
export const allowed = ( { end, days }, now, closed ) =>
	( ! end || now < end * 1000 ) && ( ! closed || now - closed >= days * DAY );

// localStorage può mancare (navigazione privata di vecchi Safari, cookie bloccati): allora torna sempre.
function closedAt( key ) {
	try {
		return Number( window.localStorage.getItem( key ) ) || null;
	} catch {
		return null;
	}
}

function remember( key, value ) {
	try {
		window.localStorage.setItem( key, String( value ) );
	} catch {}
}

// showModal() rende inerte il resto della pagina, Esc chiude e il browser rimette il focus dove era. Un popup finito non
// si apre neanche da un link: l'HTML in cache può essere di prima della fine.
function open( dialog ) {
	if (
		! allowed(
			JSON.parse( dialog.dataset.barrioPopupRules ),
			Date.now(),
			null
		)
	) {
		return false;
	}
	if ( ! dialog.open ) {
		dialog.dataset.barrioOpened = '';
		dialog.showModal();
	}
	return true;
}

// Chi scrive non si interrompe: il focus andrebbe alla X e lo spazio la premerebbe. iframe: i campi delle carte.
const isTyping = ( element ) =>
	!! element &&
	( element.isContentEditable ||
		element.matches( 'input, textarea, select, iframe' ) );

function setup( dialog ) {
	const rules = JSON.parse( dialog.dataset.barrioPopupRules );
	let sent = false;
	const show = () => {
		if (
			'barrioOpened' in dialog.dataset ||
			! allowed( rules, Date.now(), closedAt( rules.key ) )
		) {
			return;
		}
		if ( isTyping( dialog.ownerDocument.activeElement ) ) {
			setTimeout( show, DELAY );
		} else {
			open( dialog );
		}
	};

	// Con 0 giorni torna alla pagina dopo: niente da ricordare.
	const dismiss = () => {
		if ( ! sent && rules.days ) {
			remember( rules.key, Date.now() );
		}
	};

	dialog
		.querySelector( '.barrio-popup__close' )
		.addEventListener( 'click', () => dialog.close() );
	// Un clic sullo sfondo arriva al dialog, non al suo contenuto. Vale se anche la pressione era lì: chi seleziona un
	// testo e rilascia fuori non lo chiude.
	let pressed;
	dialog.addEventListener( 'pointerdown', ( event ) => {
		pressed = event.target;
	} );
	dialog.addEventListener( 'click', ( event ) => {
		if ( event.target === dialog && pressed === dialog ) {
			dialog.close();
		} else if ( event.target.closest( 'a[href]' ) ) {
			// Un link naviga senza l'evento close: nella pagina di arrivo il popup non deve tornare.
			dismiss();
		}
	} );
	dialog.addEventListener( 'close', () => {
		dismiss();
		// Aperto da solo non ha un elemento a cui ridare il focus: il Tab ripartirebbe da qui, in fondo alla pagina.
		const { activeElement, body } = dialog.ownerDocument;
		if ( activeElement === body ) {
			body.tabIndex = -1;
			body.focus( { preventScroll: true } );
			body.removeAttribute( 'tabindex' );
		}
	} );
	// Un form inviato nel popup: non torna più. Il messaggio resta finché non lo si chiude.
	dialog.addEventListener( 'barrio:success', () => {
		sent = true;
		remember( rules.key, Infinity );
	} );

	// Una pagina precaricata (Prestazioni) conta da quando la si guarda.
	const wait = () => setTimeout( show, DELAY );
	if ( document.prerendering ) {
		document.addEventListener( 'prerenderingchange', wait, {
			once: true,
		} );
	} else {
		wait();
	}
}

// Nei test (node --test) non c'è il DOM.
if ( typeof document !== 'undefined' ) {
	document.querySelectorAll( '.barrio-popup' ).forEach( setup );

	// Un link a #barrio-popup-ID o un elemento con data-barrio-popup="ID" lo apre anche già chiuso; finito, il link
	// verso un'altra pagina resta un link.
	const target = ( id ) => document.getElementById( `barrio-popup-${ id }` );
	document.addEventListener( 'click', ( event ) => {
		const trigger = event.target.closest(
			'[data-barrio-popup], a[href*="#barrio-popup-"]'
		);
		const dialog =
			trigger &&
			target(
				trigger.dataset.barrioPopup ??
					trigger.hash.replace( '#barrio-popup-', '' )
			);
		if ( dialog && open( dialog ) ) {
			event.preventDefault();
		}
	} );
	const linked = window.location.hash.match( /^#barrio-popup-(\d+)$/ );
	if ( linked && target( linked[ 1 ] ) ) {
		open( target( linked[ 1 ] ) );
	}
}
