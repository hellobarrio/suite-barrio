// Colonne (modules/columns/src/Module.php): la scheda di Barrio → Funzionalità con le liste e i Permessi, e il suo numero
// nella card Funzionalità della Bacheca. Le colonne si scelgono nella lista (list.js).
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';

import { Card, Icon, Permissions } from '../../../../assets/src/admin/ui.js';

// Anche nella card Moduli di Barrio → Impostazioni.
export const COLUMNS = {
	title: __( 'Columns', 'barrio-suite' ),
	description: __(
		'Choose, order and filter the columns of the lists of contents.',
		'barrio-suite'
	),
};

// Module::admin_data(): le colonne mostrate di ogni lista salvata. Con il modulo spento manca.
export const columnsData = window.barrioAdmin.columns;

// Le liste dei tipi di contenuto (Admin::content_types()), con il loro indirizzo.
const lists = () =>
	window.barrioAdmin.contentTypes.post_types.map( ( { name, label } ) => ( {
		key: `post/${ name }`,
		label,
		href: 'post' === name ? 'edit.php' : `edit.php?post_type=${ name }`,
	} ) );

// La capability del modulo, nei Permessi (Module::CAP).
const CAPS = { barrio_manage_columns: __( 'Columns', 'barrio-suite' ) };

// Per la card Funzionalità della Bacheca, dalle liste salvate.
export const columnsStats = () => [
	[
		__( 'Lists with custom columns', 'barrio-suite' ),
		lists().filter( ( { key } ) => columnsData.counts[ key ] ).length,
	],
];

// GET e PUT /barrio/v1/columns/settings, con il Salva della barra: solo i Permessi.
export const columnsSection = {
	id: 'columns',
	load: () => apiFetch( { path: '/barrio/v1/columns/settings' } ),
	value: ( { role_names: names, ...settings } ) => settings,
	save: ( draft ) =>
		apiFetch( {
			path: '/barrio/v1/columns/settings',
			method: 'PUT',
			data: draft,
		} ),
	Cards: ( { data, draft, set } ) => (
		<>
			<Card
				className="barrio-wide"
				icon="columns"
				title={ __( 'Lists', 'barrio-suite' ) }
				description={ __(
					'The columns are chosen in each list, with the Columns button next to Add, and they are the same for everyone who opens it. A list never saved has the columns of WordPress.',
					'barrio-suite'
				) }
			>
				{ lists().map( ( { key, label, href } ) => {
					const count = columnsData.counts[ key ];
					return (
						<div key={ key } className="barrio-toggle">
							<div>
								<span
									id={ `barrio-list-${ key }` }
									className="barrio-columns-list__name"
								>
									{ label }
								</span>
								<p className="barrio-field__help">
									{ count
										? sprintf(
												/* translators: %d: number of columns. */
												_n(
													'%d column',
													'%d columns',
													count,
													'barrio-suite'
												),
												count
											)
										: __(
												'WordPress columns',
												'barrio-suite'
											) }
								</p>
							</div>
							<a
								className="barrio-button"
								href={ href }
								aria-describedby={ `barrio-list-${ key }` }
							>
								<Icon name="list-view" />
								<span className="barrio-button__text">
									{ __( 'Open list', 'barrio-suite' ) }
								</span>
							</a>
						</div>
					);
				} ) }
			</Card>
			<Permissions
				description={ __(
					'Who can change the columns of the lists, for everyone. They also need to be able to open the list: to edit the contents of the type. Administrators can always do everything; only administrators change these settings.',
					'barrio-suite'
				) }
				caps={ CAPS }
				names={ data.role_names }
				roles={ draft.roles }
				onChange={ ( roles ) => set( { ...draft, roles } ) }
			/>
		</>
	),
};
