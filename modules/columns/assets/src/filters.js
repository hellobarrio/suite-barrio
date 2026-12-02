// Il pannello Filters nella lista (Filters.php), accanto ai filtri di WordPress: una sezione per colonna filtrabile.
// Applicati, la lista si ricarica dalla prima pagina con i filtri nell'indirizzo, tenendo ricerca, stato e ordinamento.
import { createRoot } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { Filters } from '../../../../assets/src/admin/ui.js';

const PARAM = 'barrio_filter';

const { filters = [], values = {} } = window.barrioColumns;

const initial = Object.fromEntries(
	filters.map( ( { key, type } ) => [
		key,
		'number' === type || 'date' === type ? { from: '', to: '' } : '',
	] )
);

// Le scelte con "All" in cima: nessun filtro.
const sections = filters.map( ( filter ) =>
	filter.options
		? {
				...filter,
				options: [
					{ value: '', label: __( 'All', 'barrio-suite' ) },
					...filter.options,
				],
			}
		: filter
);

// Come li legge Filters::values(): barrio_filter[chiave], e [from] e [to] per gli intervalli.
const params = ( query ) =>
	Object.entries( query )
		.flatMap( ( [ key, value ] ) =>
			'object' === typeof value
				? Object.entries( value ).map( ( [ end, item ] ) => [
						`${ PARAM }[${ key }][${ end }]`,
						item,
					] )
				: [ [ `${ PARAM }[${ key }]`, value ] ]
		)
		.map( ( [ name, value ] ) => [ name, value.trim() ] )
		.filter( ( [ , value ] ) => value );

function go( query ) {
	const url = new URL( window.location.href );
	[ ...url.searchParams.keys() ]
		.filter( ( key ) => key.startsWith( PARAM ) || 'paged' === key )
		.forEach( ( key ) => url.searchParams.delete( key ) );
	params( query ).forEach( ( [ name, value ] ) =>
		url.searchParams.append( name, value )
	);
	window.location.assign( url );
}

const nav = document.querySelector( '.tablenav.top' );
if ( nav && filters.length ) {
	// Nel form della lista, così la ricerca e i filtri di WordPress li tengono.
	params( values ).forEach( ( [ name, value ] ) =>
		nav.closest( 'form' )?.append(
			Object.assign( document.createElement( 'input' ), {
				type: 'hidden',
				name,
				value,
			} )
		)
	);
	// Non .actions: WordPress lo nasconde sui telefoni.
	const root = document.createElement( 'div' );
	root.className = 'alignleft barrio-list-filters';
	const actions = nav.querySelectorAll( ':scope > .alignleft.actions' );
	if ( actions.length ) {
		actions[ actions.length - 1 ].after( root );
	} else {
		nav.prepend( root );
	}
	createRoot( root ).render(
		<Filters
			className="button button-compact"
			filters={ sections }
			query={ { ...initial, ...values } }
			initial={ initial }
			onApply={ go }
			changed={ Object.keys( values ).length > 0 }
			onClear={ () => go( {} ) }
		/>
	);
}
