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

// Chi scrive (author), solo per il lettore di schermo, il testo semplice, i link dei contenuti citati e, se non lo sa, il
// bottone del contatto.
function bubble( { role, text, links = [], contact = null }, author ) {
	const el = element( 'div', `barrio-chatbot__message is-${ role }` );
	const p = element( 'p' );
	p.append(
		element( 'span', 'barrio-chatbot__hidden', `${ author } ` ),
		text
	);
	el.append( p );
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

// Tutto ciò che nella pagina non è panel né lo contiene.
export function outside( panel ) {
	const others = [];
	for ( let el = panel; el.parentElement; el = el.parentElement ) {
		others.push(
			...[ ...el.parentElement.children ].filter(
				( other ) => other !== el
			)
		);
	}
	return others;
}

// Sui telefoni il pannello copre la pagina (come in chatbot.css): finché è aperto, il resto non riceve il fuoco.
function cover( panel ) {
	const small = window.matchMedia(
		'(max-width: 480px), (max-height: 480px)'
	);
	let covered = [];
	const update = ( open ) => {
		covered.forEach( ( el ) => ( el.inert = false ) );
		covered =
			open && small.matches
				? outside( panel ).filter( ( el ) => ! el.inert )
				: [];
		covered.forEach( ( el ) => ( el.inert = true ) );
	};
	panel.addEventListener( 'toggle', () =>
		update( panel.matches( ':popover-open' ) )
	);
	// Prima di chiudersi: il fuoco torna al pulsante, che non deve essere ancora inerte.
	panel.addEventListener(
		'beforetoggle',
		( event ) => 'closed' === event.newState && update( false )
	);
	small.addEventListener( 'change', () =>
		update( panel.matches( ':popover-open' ) )
	);
}

function setup( root ) {
	const panel = root.querySelector( '[popover]' );
	// Senza la Popover API il pulsante non aprirebbe niente.
	if ( panel && ! Object.hasOwn( window.HTMLElement.prototype, 'popover' ) ) {
		return;
	}
	const { url, lang, error, you, name, typing } = JSON.parse(
		root.dataset.barrioChatbot
	);
	// Una per sito: in un multisite a cartelle i siti hanno la stessa origine.
	const key = `barrio_chatbot ${ url }`;
	const form = root.querySelector( 'form' );
	const log = form.querySelector( '[role="log"]' );
	const field = form.elements.question;
	const send = form.querySelector( '[type="submit"]' );
	const alert = form.querySelector( '[role="alert"]' );
	const chat = load( key );
	const end = () => ( log.scrollTop = log.scrollHeight );
	const show = ( message ) =>
		bubble( message, 'user' === message.role ? you : name );
	let busy = false;

	for ( const message of chat.messages ) {
		log.append( show( message ) );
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
		const asked = show( { role: 'user', text: question } );
		// Mentre aspetta, tre puntini, e per il lettore di schermo un testo.
		const wait = element(
			'div',
			'barrio-chatbot__message is-model is-wait'
		);
		wait.append(
			element( 'span', 'barrio-chatbot__hidden', typing ),
			element( 'i' ),
			element( 'i' ),
			element( 'i' )
		);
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
			wait.replaceWith( show( answer ) );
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

	if ( panel ) {
		panel.addEventListener( 'toggle', end );
		cover( panel );
	}
	root.hidden = false;
	end();

	// Un link a #barrio-chatbot, anche da un'altra pagina, apre il pannello o porta al chatbot nella pagina.
	const open = () => ( panel ? panel.togglePopover( true ) : field.focus() );
	document.addEventListener( 'click', ( event ) => {
		if ( event.target.closest( 'a[href$="#barrio-chatbot"]' ) ) {
			event.preventDefault();
			open();
		}
	} );
	if ( '#barrio-chatbot' === window.location.hash ) {
		open();
	}
}

if ( typeof document !== 'undefined' ) {
	document.querySelectorAll( '[data-barrio-chatbot]' ).forEach( setup );
}
