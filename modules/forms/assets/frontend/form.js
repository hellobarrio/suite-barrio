/**
 * Form di Barrio Suite: logica condizionale, validazione accessibile, multistep e invio alla REST API.
 *
 * Eventi sul form, per esempio per GTM: barrio:success e barrio:error, con la risposta in detail.
 * I captcha delle estensioni si agganciano con window.barrioForms.beforeSubmit( fn ):
 * fn( form, data ) può aggiungere valori a data (FormData) e restituire una Promise. Se fallisce con un errore
 * che ha barrioMessage, il form mostra quel testo.
 * Un form arrivato dopo il caricamento (transizioni di pagina come Barba) si attiva con
 * window.barrioForms.init( form ).
 */
// eslint-disable-next-line import/no-unresolved -- lo risolve l'import map di WordPress.
import { visibility } from '@barrio/forms-conditions';

const beforeSubmit = [];
const active = new WeakSet();
window.barrioForms = { beforeSubmit: ( fn ) => beforeSubmit.push( fn ), init };

const CONTROLS = 'input, select, textarea';
const controls = ( el ) => [ ...el.querySelectorAll( CONTROLS ) ];
// Non crypto.randomUUID(): senza HTTPS non c'è.
const newId = () => `${ Date.now() }-${ Math.random() }`;

function init( form ) {
	if ( active.has( form ) ) {
		return;
	}
	active.add( form );
	const fields = [ ...form.querySelectorAll( '[data-barrio-field]' ) ].map(
		( el ) => ( {
			el,
			key: el.dataset.barrioField,
			conditions: el.dataset.conditions
				? JSON.parse( el.dataset.conditions )
				: null,
		} )
	);
	const steps = [ ...form.querySelectorAll( '[data-barrio-step]' ) ];
	const progress = form.querySelector( '.barrio-form__progress' );
	const status = form.querySelector( '.barrio-form__message' );
	// Non form.dataset: un campo con chiave "dataset" lo sostituirebbe (come per action, più sotto).
	const messages = JSON.parse( form.getAttribute( 'data-messages' ) );
	const params = new URLSearchParams( window.location.search );
	let current = 0;
	// Uno per compilazione: chi riprova perché la risposta non è arrivata non salva due registrazioni.
	let id = newId();

	// I messaggi compaiono nel form, accanto ai campi.
	form.noValidate = true;
	form.querySelector( '[name="_barrio_js"]' ).value = '1';
	// Senza query string né frammento: possono contenere dati personali.
	form.querySelector( '[name="_barrio_url"]' ).value =
		window.location.origin + window.location.pathname;
	form.querySelectorAll( 'input[data-param]' ).forEach( ( input ) => {
		input.value = params.get( input.dataset.param ) ?? '';
	} );

	// Come FieldTypes::normalize(): una lista di valori non vuoti per campo.
	function values() {
		const result = {};
		for ( const { el, key } of fields ) {
			result[ key ] = controls( el )
				.flatMap( ( control ) => {
					if (
						control.type === 'checkbox' ||
						control.type === 'radio'
					) {
						return control.checked ? [ control.value ] : [];
					}
					if ( control.type === 'select-multiple' ) {
						return [ ...control.selectedOptions ].map(
							( option ) => option.value
						);
					}
					if ( control.type === 'file' ) {
						return [ ...control.files ].map(
							( file ) => file.name
						);
					}
					// Su una riga gli spazi si comprimono, come sul server.
					return [
						control.tagName === 'TEXTAREA'
							? control.value.trim()
							: control.value.trim().replace( /\s+/g, ' ' ),
					];
				} )
				.filter( ( value ) => value !== '' );
		}
		return result;
	}

	// Un campo nascosto è disabilitato: non si valida e non si invia, come sul server.
	function refresh() {
		const visible = visibility( fields, values() );
		for ( const { el, key } of fields ) {
			el.hidden = ! visible[ key ];
			controls( el ).forEach( ( control ) => {
				control.disabled = el.hidden;
			} );
		}
	}

	// Il messaggio d'errore del campo, o '' se è valido.
	function error( el ) {
		const list = controls( el );
		const invalid = list.find( ( c ) => ! c.checkValidity() );
		// Gli altri messaggi nativi sono nella lingua del browser; questo, il più frequente, in
		// quella della pagina, come gli errori che arrivano dal server.
		let message = invalid?.validity.valueMissing
			? messages.required
			: invalid?.validationMessage;
		// required su una checkbox vorrebbe dire "tutte": "almeno una" si controlla qui.
		if (
			el.querySelector( 'fieldset[data-required]' ) &&
			! list.some( ( c ) => c.checked )
		) {
			message = messages.required;
		}
		if (
			list.some(
				( c ) => c.files?.[ 0 ]?.size > Number( c.dataset.maxSize )
			)
		) {
			message = messages.fileSize;
		}
		return message ? el.dataset.errorMessage || message : '';
	}

	function show( el, message ) {
		el.querySelector( '.barrio-form__error' ).textContent = message;
		controls( el ).forEach( ( control ) => {
			if ( message ) {
				control.setAttribute( 'aria-invalid', 'true' );
			} else {
				control.removeAttribute( 'aria-invalid' );
			}
		} );
	}

	// Mostra gli errori dello step e porta il focus sul primo campo da correggere.
	function validate( step ) {
		let first = null;
		for ( const { el } of fields ) {
			if ( ! el.hidden && step.contains( el ) ) {
				const message = error( el );
				show( el, message );
				first ??= message ? el : null;
			}
		}
		first?.querySelector( CONTROLS )?.focus();
		return ! first;
	}

	function go( index, focus = true ) {
		current = index;
		steps.forEach( ( step, i ) => {
			step.hidden = i !== index;
		} );
		// Solo se cambia: all'avvio è già giusto, e non c'è niente da annunciare.
		const text = steps[ index ].dataset.barrioStep;
		if ( progress && progress.textContent !== text ) {
			progress.textContent = text;
		}
		if ( focus ) {
			(
				controls( steps[ index ] ).find(
					( c ) => ! c.disabled && c.type !== 'hidden'
				) ??
				steps[ index ].querySelector(
					'.barrio-form__next, .barrio-form__submit'
				)
			).focus();
		}
	}

	// I passaggi in mezzo che le condizioni lasciano senza campi si saltano.
	function move( by ) {
		let index = current + by;
		while (
			steps[ index - 1 ] &&
			steps[ index + 1 ] &&
			! steps[ index ].querySelector(
				'[data-barrio-field]:not([hidden], .barrio-form__field--hidden)'
			)
		) {
			index += by;
		}
		go( index );
	}

	function next() {
		if ( validate( steps[ current ] ) ) {
			move( 1 );
		}
	}

	// Gli errori per campo arrivano con le chiavi dei campi: si torna allo step del primo.
	function failure( body ) {
		const errors = body.data?.fields ?? {};
		const failed = fields.filter( ( f ) => Object.hasOwn( errors, f.key ) );
		failed.forEach( ( f ) => show( f.el, errors[ f.key ] ) );
		const step = failed.length
			? steps.findIndex( ( s ) => s.contains( failed[ 0 ].el ) )
			: current;
		if ( step !== current ) {
			go( step, false );
		}
		failed[ 0 ]?.el.querySelector( CONTROLS )?.focus();
		status.textContent = body.message ?? messages.error;
		// Una cache di pagina ridarebbe la stessa versione: un indirizzo mai visto di solito la salta. Il testo manca
		// nelle pagine in cache da prima che ci fosse.
		if ( body.code === 'barrio_form_outdated' && messages.reload ) {
			const url = new URL( window.location.href );
			url.searchParams.set( 'barrio', Date.now() );
			const link = document.createElement( 'a' );
			link.href = url.href;
			link.textContent = messages.reload;
			status.append( ' ', link );
		}
		form.dispatchEvent(
			new CustomEvent( 'barrio:error', { bubbles: true, detail: body } )
		);
	}

	async function submit() {
		if (
			form.getAttribute( 'aria-busy' ) === 'true' ||
			! validate( steps[ current ] )
		) {
			return;
		}
		// Anteprima del builder: si ferma qui.
		if ( form.hasAttribute( 'data-barrio-preview' ) ) {
			status.textContent = messages.preview;
			return;
		}
		form.setAttribute( 'aria-busy', 'true' );
		status.textContent = messages.sending;
		let leaving = false;
		try {
			const data = new FormData( form );
			data.set( '_barrio_id', id );
			for ( const fn of beforeSubmit ) {
				await fn( form, data );
			}
			// Non form.action: un campo con chiave "action" lo sostituirebbe.
			const response = await fetch( form.getAttribute( 'action' ), {
				method: 'POST',
				body: data,
			} );
			// Non JSON se risponde il server web al posto di WordPress: un 413 di Nginx, per esempio.
			const body = await response.json().catch( () => null );
			if ( ! response.ok || ! body ) {
				failure(
					body ?? {
						message:
							response.status === 413
								? messages.fileSize
								: messages.error,
					}
				);
				return;
			}
			id = newId();
			form.dispatchEvent(
				new CustomEvent( 'barrio:success', {
					bubbles: true,
					detail: body,
				} )
			);
			if ( body.redirect ) {
				// Resta occupato mentre il browser naviga: un secondo clic sarebbe un secondo invio.
				leaving = true;
				window.location.assign( body.redirect );
				return;
			}
			steps.forEach( ( step ) => {
				step.hidden = true;
			} );
			progress?.remove();
			status.textContent = body.message;
			// Il campo che aveva il focus è nascosto.
			status.tabIndex = -1;
			status.focus();
		} catch ( reason ) {
			// Rete assente, o un beforeSubmit fallito.
			failure( { message: reason?.barrioMessage ?? messages.error } );
		} finally {
			if ( ! leaving ) {
				form.removeAttribute( 'aria-busy' );
			}
		}
	}

	form.addEventListener( 'input', ( event ) => {
		id = newId();
		refresh();
		// Un campo con un errore si riconvalida mentre lo si corregge. Non sul change, che arriva
		// quando si esce dal campo: l'errore che sparisce sposta il layout sotto il puntatore.
		const el = event.target.closest( '[data-barrio-field]' );
		if ( el?.querySelector( '.barrio-form__error' ).textContent ) {
			show( el, error( el ) );
		}
	} );
	form.addEventListener( 'click', ( event ) => {
		if ( event.target.closest( '[data-barrio-next]' ) ) {
			next();
		}
		if ( event.target.closest( '[data-barrio-back]' ) ) {
			move( -1 );
		}
	} );
	// Invio in un campo prima dell'ultimo passaggio: come "Avanti", non come l'invio.
	form.addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		if ( current < steps.length - 1 ) {
			next();
		} else {
			submit();
		}
	} );

	refresh();
	go( 0, false );
	form.querySelector( '.barrio-form__submit' ).disabled = false;
}

// Tornando indietro dalla pagina di ringraziamento il browser può mostrare questa com'era, occupata. Un form
// inviato senza redirect non è occupato e tiene il suo messaggio.
// Uno solo e non uno per form: con le transizioni di pagina terrebbe in memoria i form tolti.
window.addEventListener( 'pageshow', ( event ) => {
	if ( event.persisted ) {
		document
			.querySelectorAll( 'form[data-barrio-form][aria-busy="true"]' )
			.forEach( ( form ) => {
				form.removeAttribute( 'aria-busy' );
				form.querySelector( '.barrio-form__message' ).textContent = '';
			} );
	}
} );

document.querySelectorAll( 'form[data-barrio-form]' ).forEach( init );
