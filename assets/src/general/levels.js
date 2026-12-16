// Il livello di un ruolo su un tipo di contenuto, dalle capability del tipo per livello (Roles::levels()): none se non
// ne ha nessuna, custom se non sono quelle di un livello. Senza WordPress: le prova tests/js/roles.test.js.
export function levelOf( levels, caps ) {
	const has = levels.all.filter( ( cap ) => caps.includes( cap ) );
	if ( ! has.length ) {
		return 'none';
	}
	return (
		Object.keys( levels ).find(
			( level ) =>
				levels[ level ].length === has.length &&
				levels[ level ].every( ( cap ) => has.includes( cap ) )
		) ?? 'custom'
	);
}

// Le capability di un ruolo con un livello su un tipo: quelle degli altri tipi restano. Ordinate, come le salvate.
export const withLevel = ( levels, caps, level ) =>
	[
		...caps.filter( ( cap ) => ! levels.all.includes( cap ) ),
		...( levels[ level ] ?? [] ),
	].sort();
