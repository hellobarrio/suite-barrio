// Il chatbot nel sito (modules/chatbot/src/Widget.php). Una domanda è una richiesta senza nonce, compatibile con la
// cache di pagina. La conversazione resta nel sessionStorage della scheda, che ne rimanda gli ultimi messaggi con ogni
// domanda; il server non la conosce, se non salva le conversazioni.

// Gli ultimi messaggi che il server legge (Answer::HISTORY).
const HISTORY = 6;

// sessionStorage può mancare (cookie bloccati): allora la conversazione dura quanto la pagina.
function load( key ) {
	try {
		return (
			JSON.parse( window.sessionStorage.getItem( key ) ) ?? {
				messages: [],
			}
		);
	} catch {
		return { messages: [] };
	}
}

function store( key, chat ) {
	try {
		window.sessionStorage.setItem( key, JSON.stringify( chat ) );
	} catch {}
}

function element( tag, className = '', text = '' ) {
	const el = document.createElement( tag );
	if ( className ) {
		el.className = className;
	}
	el.textContent = text;
	return el;
}

// Testo semplice, i link dei contenuti citati e, se non lo sa, il bottone del contatto.
function bubble( { role, text, links = [], contact = null } ) {
	const el = element( 'div', `barrio-chatbot__message is-${ role }` );
	el.append( element( 'p', '', text ) );
	if ( links.length ) {
		const list = element( 'ul', 'barrio-chatbot__links' );
		for ( const link of links ) {
			const a = element( 'a', '', link.title );
			a.href = link.url;
			list.append( element( 'li' ) );
			list.lastChild.append( a );
		}
		el.append( list );
	}
	if ( contact ) {
		const a = element( 'a', 'barrio-chatbot__contact', contact.label );
		a.href = contact.url;
		if ( contact.new_tab ) {
			a.target = '_blank';
			a.rel = 'noopener';
		}
		el.append( a );
	}
	return el;
}

function setup( root ) {
	const panel = root.querySelector( '[popover]' );
	// Senza la Popover API il pulsante non aprirebbe niente.
	if ( panel && ! Object.hasOwn( window.HTMLElement.prototype, 'popover' ) ) {
		return;
	}
	const { url, lang, error } = JSON.parse( root.dataset.barrioChatbot );
	// Una per sito: in un multisite a cartelle i siti hanno la stessa origine.
	const key = `barrio_chatbot ${ url }`;
	const form = root.querySelector( 'form' );
	const log = form.querySelector( '[role="log"]' );
	const field = form.elements.question;
	const send = form.querySelector( '[type="submit"]' );
	const alert = form.querySelector( '[role="alert"]' );
	const chat = load( key );
	const end = () => ( log.scrollTop = log.scrollHeight );
	let busy = false;

	for ( const message of chat.messages ) {
		log.append( bubble( message ) );
	}

	form.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		const question = field.value.trim();
		if ( ! question || busy ) {
			return;
		}
		const history = chat.messages
			.slice( -HISTORY )
			.map( ( { role, text } ) => ( { role, text } ) );
		const asked = bubble( { role: 'user', text: question } );
		// Mentre aspetta, tre puntini che il lettore di schermo non legge.
		const wait = element(
			'div',
			'barrio-chatbot__message is-model is-wait'
		);
		wait.setAttribute( 'aria-hidden', 'true' );
		wait.append( element( 'span' ), element( 'span' ), element( 'span' ) );
		log.append( asked, wait );
		end();
		field.value = '';
		alert.hidden = true;
		busy = true;
		send.setAttribute( 'aria-disabled', 'true' );
		try {
			const response = await fetch( url, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( {
					question,
					lang,
					history,
					token: chat.token || undefined,
				} ),
			} );
			if ( ! response.ok ) {
				throw new Error( response.statusText );
			}
			const reply = await response.json();
			const answer = {
				role: 'model',
				text: reply.text,
				links: reply.links,
				contact: reply.contact,
			};
			chat.messages.push( { role: 'user', text: question }, answer );
			// Un messaggio fermato da un limite non ha il token: la conversazione salvata resta quella.
			chat.token = reply.token ?? chat.token;
			store( key, chat );
			wait.replaceWith( bubble( answer ) );
		} catch {
			wait.remove();
			asked.remove();
			field.value = field.value || question;
			alert.hidden = false;
			alert.textContent = error;
		} finally {
			busy = false;
			send.removeAttribute( 'aria-disabled' );
			end();
		}
	} );

	// Invio manda, Maiuscolo+Invio va a capo; non mentre una tastiera IME compone una parola.
	field.addEventListener( 'keydown', ( event ) => {
		if ( 'Enter' === event.key && ! event.shiftKey ) {
			event.preventDefault();
			if ( ! event.isComposing && 229 !== event.keyCode ) {
				form.requestSubmit();
			}
		}
	} );

	panel?.addEventListener( 'toggle', end );
	root.hidden = false;
	end();

	// Un link a #barrio-chatbot, anche da un'altra pagina, apre il pannello o porta al chatbot nella pagina.
	const show = () => ( panel ? panel.togglePopover( true ) : field.focus() );
	document.addEventListener( 'click', ( event ) => {
		if ( event.target.closest( 'a[href$="#barrio-chatbot"]' ) ) {
			event.preventDefault();
			show();
		}
	} );
	if ( '#barrio-chatbot' === window.location.hash ) {
		show();
	}
}

document.querySelectorAll( '[data-barrio-chatbot]' ).forEach( setup );
