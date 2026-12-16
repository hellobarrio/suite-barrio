// La scheda Blocchi di Barrio → Funzionalità (modules/blocks/src/Module.php): l'editor per tipo di contenuto e i
// contenuti esterni; i blocchi e le restrizioni di un ruolo sono nella sua pagina di Barrio → Impostazioni → Ruoli
// (BlocksCard). E i suoi numeri nella card Funzionalità della Bacheca.
import apiFetch from '@wordpress/api-fetch';
import { Fragment, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import {
	AllNone,
	Card,
	Details,
	Empty,
	Search,
	SectionHead,
	Select,
	Toggle,
} from '../../../../assets/src/admin/ui.js';

// Anche nella card Moduli di Barrio → Impostazioni.
export const BLOCKS = {
	title: __( 'Blocks', 'barrio-suite' ),
	description: __(
		'The blocks and the editor restrictions of each role, and the editor of each content type.',
		'barrio-suite'
	),
};

// Module::admin_data(): le impostazioni salvate. Con il modulo spento manca.
export const blocksData = window.barrioAdmin.blocks;

const RESTRICTIONS = {
	h1: [
		__( 'No heading 1', 'barrio-suite' ),
		__(
			'The H1 is the title of the page. Headings already saved stay as they are.',
			'barrio-suite'
		),
	],
	styles: [
		__( 'Only the colors and font sizes of the theme', 'barrio-suite' ),
		__(
			'No custom colors, font sizes, line heights and other typography settings. Blocks styled by an administrator keep their style.',
			'barrio-suite'
		),
	],
	code: [
		__( 'No code editor', 'barrio-suite' ),
		__(
			'Neither the code editor of the content nor Edit as HTML of the blocks.',
			'barrio-suite'
		),
	],
	lock: [
		__( 'No locking and unlocking of blocks', 'barrio-suite' ),
		__( 'Blocks locked by an administrator stay locked.', 'barrio-suite' ),
	],
	panels: [
		__( 'Hide Author, Revisions and Parent', 'barrio-suite' ),
		__(
			'In the settings of the content. Revisions are still saved.',
			'barrio-suite'
		),
	],
};

const NONE = {
	disabled: [],
	...Object.fromEntries(
		Object.keys( RESTRICTIONS ).map( ( key ) => [ key, false ] )
	),
};

const restricted = ( role ) =>
	role.disabled.length > 0 ||
	Object.keys( RESTRICTIONS ).some( ( key ) => role[ key ] );

// Per la card Funzionalità della Bacheca, dalle impostazioni salvate: un numero per strumento.
export const blocksStats = () => [
	[
		__( 'Roles with restrictions', 'barrio-suite' ),
		Object.keys( blocksData.roles ).length,
	],
];

// I blocchi di un ruolo, per categoria, chiusi all'inizio come i Permessi singoli. Tutti e Nessuno valgono per quelli
// trovati dalla ricerca.
function BlockList( { blocks, categories, disabled, onChange } ) {
	const [ search, setSearch ] = useState( '' );
	const term = search.trim().toLowerCase();
	const found = blocks.filter( ( block ) =>
		block.title.toLowerCase().includes( term )
	);
	const names = found.map( ( { name } ) => name );
	const known = categories.map( ( { slug } ) => slug );
	const groups = [
		...categories.map( ( { slug, title } ) => [
			title,
			found.filter( ( block ) => block.category === slug ),
		] ),
		[
			__( 'Other', 'barrio-suite' ),
			found.filter( ( block ) => ! known.includes( block.category ) ),
		],
	].filter( ( [ , list ] ) => list.length );
	// In ordine, così lo stesso elenco salvato non risulta cambiato.
	const change = ( list ) => onChange( [ ...new Set( list ) ].sort() );
	return (
		<Details
			title={ __( 'Available blocks', 'barrio-suite' ) }
			actions={
				<>
					<Search
						label={ __( 'Search blocks', 'barrio-suite' ) }
						value={ search }
						onChange={ setSearch }
					/>
					<AllNone
						label={ __( 'Available blocks', 'barrio-suite' ) }
						onChange={ ( on ) =>
							change(
								on
									? disabled.filter(
											( name ) => ! names.includes( name )
										)
									: [ ...disabled, ...names ]
							)
						}
					/>
				</>
			}
		>
			{ groups.map( ( [ title, list ] ) => (
				<Fragment key={ title }>
					<SectionHead title={ title } level={ 4 } />
					<div className="barrio-blocks">
						{ list.map( ( block ) => (
							<Toggle
								key={ block.name }
								label={ block.title }
								checked={ ! disabled.includes( block.name ) }
								onChange={ ( on ) =>
									change(
										on
											? disabled.filter(
													( name ) =>
														name !== block.name
												)
											: [ ...disabled, block.name ]
									)
								}
							/>
						) ) }
					</div>
				</Fragment>
			) ) }
			{ ! groups.length && (
				<Empty>{ __( 'No results.', 'barrio-suite' ) }</Empty>
			) }
		</Details>
	);
}

// Le scelte per nome nell'ordine dei tipi che esistono, come le salva il server. Quelle di un tipo che ora non c'è (il
// suo plugin è spento) restano in fondo, come in Ordinamento.
const ordered = ( values, names ) =>
	[
		...names,
		...Object.keys( values ).filter( ( name ) => ! names.includes( name ) ),
	].map( ( name ) => [ name, values[ name ] ] );

// Le restrizioni salvate di un ruolo, con le chiavi e i blocchi sempre nello stesso ordine, per il confronto.
export const blocksOf = ( roles, role ) => {
	const value = { ...NONE, ...roles[ role ] };
	return { ...value, disabled: [ ...value.disabled ].sort() };
};

// Tutti i ruoli per PUT /blocks, con quello cambiato: senza i ruoli senza restrizioni, come li salva il server.
export const withBlocks = ( roles, role, value ) =>
	Object.fromEntries(
		Object.entries( { ...roles, [ role ]: value } ).filter(
			( [ , item ] ) => restricted( item )
		)
	);

// Nella pagina di un ruolo (assets/src/general/Roles.js), con il modulo acceso. Gli amministratori lì non si cambiano:
// hanno sempre tutto.
export function BlocksCard( { available, value, onChange } ) {
	const change = ( values ) => onChange( { ...value, ...values } );
	return (
		<Card
			className="barrio-wide"
			icon="block-default"
			title={ BLOCKS.title }
			description={ __(
				'What the users of the role find in the editor. Nothing changes on the site.',
				'barrio-suite'
			) }
		>
			{ Object.entries( RESTRICTIONS ).map(
				( [ key, [ label, help ] ] ) => (
					<Toggle
						key={ key }
						label={ label }
						help={ help }
						checked={ value[ key ] }
						onChange={ ( on ) => change( { [ key ]: on } ) }
					/>
				)
			) }
			<BlockList
				blocks={ available.blocks }
				categories={ available.categories }
				disabled={ value.disabled }
				onChange={ ( disabled ) => change( { disabled } ) }
			/>
		</Card>
	);
}

// GET e PUT /barrio/v1/blocks, con il Salva della barra (general/General.js). I ruoli non si mandano: li cambia la
// scheda Ruoli.
export const blocksSection = {
	id: 'blocks',
	load: () => apiFetch( { path: '/barrio/v1/blocks' } ),
	value: ( { available, roles, ...settings } ) => settings,
	save: ( draft ) =>
		apiFetch( { path: '/barrio/v1/blocks', method: 'PUT', data: draft } ),
	Cards: ( { data, draft, set } ) => {
		const { available } = data;
		const setEditor = ( type, editor ) =>
			set( {
				...draft,
				editors: Object.fromEntries(
					ordered(
						{ ...draft.editors, [ type ]: editor },
						available.types.map( ( { name } ) => name )
					).filter( ( [ , value ] ) => value )
				),
			} );
		return (
			<>
				<Card
					className="barrio-wide"
					icon="edit"
					title={ __( 'Editor by content type', 'barrio-suite' ) }
					description={ __(
						'With No editor the screen keeps the title and the other fields, and the content stays in the REST API and in GraphQL.',
						'barrio-suite'
					) }
				>
					{ available.types.map( ( type ) => (
						<Select
							key={ type.name }
							label={ type.label }
							value={ draft.editors[ type.name ] ?? '' }
							options={ [
								{
									value: '',
									label: __(
										'WordPress default',
										'barrio-suite'
									),
								},
								type.blocks && {
									value: 'blocks',
									label: __( 'Block editor', 'barrio-suite' ),
								},
								{
									value: 'classic',
									label: __(
										'Classic editor',
										'barrio-suite'
									),
								},
								{
									value: 'none',
									label: __( 'No editor', 'barrio-suite' ),
								},
							].filter( Boolean ) }
							onChange={ ( editor ) =>
								setEditor( type.name, editor )
							}
						/>
					) ) }
				</Card>
				<Card
					className="barrio-wide"
					icon="cloud"
					title={ __( 'External content', 'barrio-suite' ) }
					description={ __(
						'What the inserter of the editor offers from other services, for everyone who writes.',
						'barrio-suite'
					) }
				>
					<Toggle
						label={ __(
							'Patterns from WordPress.org',
							'barrio-suite'
						) }
						help={ __(
							'The patterns of the WordPress.org directory, downloaded by the site.',
							'barrio-suite'
						) }
						checked={ draft.remote_patterns }
						onChange={ ( on ) =>
							set( { ...draft, remote_patterns: on } )
						}
					/>
					<Toggle
						label={ __( 'Openverse images', 'barrio-suite' ) }
						help={ __(
							'Free images to search in the Media tab: the browser of whoever writes asks Openverse.',
							'barrio-suite'
						) }
						checked={ draft.openverse }
						onChange={ ( on ) =>
							set( { ...draft, openverse: on } )
						}
					/>
				</Card>
			</>
		);
	},
};
