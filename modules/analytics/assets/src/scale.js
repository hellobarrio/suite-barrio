// Le tacche dell'asse verticale dell'andamento: da 0 a un massimo tondo sopra il valore più alto, in 4 intervalli
// uguali di 1, 2 o 5 per una potenza di 10. Visualizzazioni e utenti sono interi, quindi l'intervallo è almeno 1: senza
// dati l'asse va da 0 a 4.
export function scale( max, intervals = 4 ) {
	const rough = Math.max( max / intervals, 1 );
	const power = 10 ** Math.floor( Math.log10( rough ) );
	const step = [ 1, 2, 5, 10 ]
		.map( ( factor ) => factor * power )
		.find( ( size ) => size >= rough );
	return Array.from(
		{ length: intervals + 1 },
		( _, index ) => index * step
	);
}

// La linea dell'andamento come curva per i punti [ x, y ]: in ogni punto la pendenza è la media armonica di quelle dei
// due tratti vicini (zero se uno sale e l'altro scende), così la curva non supera mai i punti e una linea a zero non
// scende sotto l'asse.
export function curve( points ) {
	if ( points.length < 2 ) {
		return `M${ points.join( 'L' ) }`;
	}
	const secants = points.slice( 1 ).map( ( [ x, y ], index ) => {
		const [ x0, y0 ] = points[ index ];
		return ( y - y0 ) / ( x - x0 );
	} );
	const slopes = points.map( ( _, index ) => {
		const before = secants[ index - 1 ] ?? secants[ index ];
		const after = secants[ index ] ?? before;
		return before * after > 0
			? ( 2 * before * after ) / ( before + after )
			: 0;
	} );
	return points.reduce( ( path, [ x, y ], index ) => {
		if ( ! index ) {
			return `M${ x },${ y }`;
		}
		const [ x0, y0 ] = points[ index - 1 ];
		const third = ( x - x0 ) / 3;
		return `${ path }C${ x0 + third },${ y0 + slopes[ index - 1 ] * third } ${
			x - third
		},${ y - slopes[ index ] * third } ${ x },${ y }`;
	}, '' );
}
