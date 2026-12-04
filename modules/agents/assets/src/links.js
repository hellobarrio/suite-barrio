const same = ( href, origin ) => {
	try {
		return new URL( href ).origin === origin;
	} catch {
		return false;
	}
};

// Una risposta dell'AI a pezzi: testo e, per gli indirizzi di questo sito, { href }. Un indirizzo di un altro sito può
// venire da un contenuto letto dall'AI: resta testo. La punteggiatura in fondo non è dell'indirizzo.
export const links = ( text, origin ) =>
	text.split( /(https?:\/\/\S+)/ ).flatMap( ( part, index ) => {
		if ( index % 2 === 0 ) {
			return part ? [ part ] : [];
		}
		const [ , href, after ] = part.match( /^(.*?)([.,;:!?)\]'"»]*)$/ );
		return same( href, origin )
			? [ { href }, ...( after ? [ after ] : [] ) ]
			: [ part ];
	} );

// Il comando per Claude Code, senza la password. Il nome del server viene dall'indirizzo del sito: con lo stesso nome
// per tutti, claude mcp add rifiuta il secondo sito. tr: su Linux base64 va a capo ogni 76 caratteri, e con un nome
// utente lungo l'header si spezzerebbe.
export const claudeCode = ( url ) => {
	const { host, pathname } = new URL( url );
	const site = ( host + pathname.replace( /\/wp-json\/.*$/, '' ) )
		.replace( /^www\./, '' )
		.replace( /[^a-z0-9]+/gi, '-' )
		.replace( /^-|-$/g, '' )
		.toLowerCase();
	return `claude mcp add --transport http barrio-${ site } ${ url } --header "Authorization: Basic $(printf '%s' 'USERNAME:APPLICATION_PASSWORD' | base64 | tr -d '\\n')"`;
};
