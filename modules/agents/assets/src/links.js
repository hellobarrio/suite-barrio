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
