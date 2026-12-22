// La scheda Duplicazione di Barrio → Funzionalità (modules/duplicate/src/Module.php): su quali tipi di contenuto e
// tassonomie compare Duplica. E i suoi numeri nella card Funzionalità della Bacheca.
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

import { changes } from '../../../../assets/src/admin/changes.js';
import { TypeCards } from '../../../../assets/src/admin/ui.js';

// Anche nella card Moduli di Barrio → Impostazioni.
export const DUPLICATE = {
	title: __( 'Duplication', 'barrio-suite' ),
	description: __(
		'A Duplicate link for contents and terms, in the lists and in the editor.',
		'barrio-suite'
	),
};

// Module::admin_data(): chosen, i tipi e le tassonomie accesi o spenti a mano. Con il modulo spento manca.
export const duplicateData = window.barrioAdmin.duplicate;

// Admin::content_types(): i tipi e le tassonomie con l'interfaccia.
const { contentTypes } = window.barrioAdmin;

// Senza una scelta, Duplica c'è dove il tipo ha pagine nel sito, tranne i prodotti (Module::enabled()).
const byDefault = ( group, name ) =>
	'product' !== name &&
	contentTypes[ group ].find( ( type ) => type.name === name ).viewable;

const isOn = ( chosen, group, name ) =>
	chosen[ group ][ name ] ?? byDefault( group, name );

// Una card per elenco, come le card di Prestazioni: una riga per tipo.
const CARDS = {
	post_types: {
		icon: 'admin-page',
		title: __( 'Content types', 'barrio-suite' ),
		description: __(
			'Duplicate in the list, in the bulk actions and in the editor. The copy is a draft of whoever duplicates it, with the content, the custom fields and the terms of the original. On by default for the types with pages on the site, except the products, which WooCommerce already duplicates: other plugins may keep the data of their own types elsewhere, and the copy would miss it.',
			'barrio-suite'
		),
	},
	taxonomies: {
		icon: 'tag',
		title: __( 'Taxonomies', 'barrio-suite' ),
		description: __(
			'Duplicate in the list of terms. The copy has the description, the parent and the custom fields of the original.',
			'barrio-suite'
		),
	},
};

// Per la card Funzionalità della Bacheca, dalle impostazioni salvate: un numero per strumento.
export const duplicateStats = () => [
	[
		__( 'Lists with Duplicate', 'barrio-suite' ),
		[ 'post_types', 'taxonomies' ].reduce(
			( count, group ) =>
				count +
				contentTypes[ group ].filter( ( { name } ) =>
					isOn( duplicateData.chosen, group, name )
				).length,
			0
		),
	],
];

// GET e PUT /barrio/v1/duplicate, con il Salva della barra (general/General.js).
export const duplicateSection = {
	id: 'duplicate',
	load: () => apiFetch( { path: '/barrio/v1/duplicate' } ),
	value: ( settings ) => settings,
	save: ( draft, saved ) =>
		apiFetch( {
			path: '/barrio/v1/duplicate',
			method: 'PUT',
			data: changes( draft, saved ),
		} ),
	Cards: ( { data, draft, set } ) => (
		<TypeCards
			cards={ CARDS }
			checked={ ( group, name ) => isOn( draft, group, name ) }
			onChange={ ( group, names, on ) => {
				// Tornare al default dove non c'è una scelta salvata la toglie: spegnere e riaccendere non è
				// una modifica.
				const chosen = { ...draft[ group ] };
				names.forEach( ( name ) => {
					if (
						name in data[ group ] ||
						on !== byDefault( group, name )
					) {
						chosen[ name ] = on;
					} else {
						delete chosen[ name ];
					}
				} );
				set( { ...draft, [ group ]: chosen } );
			} }
		/>
	),
};
