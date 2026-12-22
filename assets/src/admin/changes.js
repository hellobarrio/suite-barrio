// Ciò che cambia tra due valori di una pagina (quello salvato, quello inviato, quello di adesso), senza WordPress: le
// funzioni le prova tests/js/changes.test.js.
export const same = ( a, b ) => JSON.stringify( a ) === JSON.stringify( b );

// Le voci di now diverse da quelle di before. Un salvataggio manda solo queste: le altre, se intanto le ha cambiate
// un'altra scheda, restano le sue.
export const changes = ( now, before ) =>
	Object.fromEntries(
		Object.entries( now ).filter(
			( [ key, value ] ) => ! same( value, before[ key ] )
		)
	);

// Dopo un salvataggio: i valori del server, con ciò che si è scritto da quando è partito (sent).
export function merge( now, sent, saved ) {
	if ( same( now, sent ) ) {
		return saved;
	}
	return 'object' === typeof now && ! Array.isArray( now )
		? { ...saved, ...changes( now, sent ) }
		: now;
}
