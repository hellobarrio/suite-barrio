// Barrio → Impostazioni → Ruoli (src/Roles.php, solo per gli amministratori): l'elenco dei ruoli, i tipi di contenuto
// con i permessi propri e, con ?role=, i permessi di un ruolo. Si cambiano solo le capability che la rotta accetta.
import apiFetch from '@wordpress/api-fetch';
import { Fragment, useEffect, useId, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

import {
	BlocksCard,
	blocksData,
	blocksOf,
} from '../../../modules/blocks/assets/src/Blocks.js';
import { merge } from '../admin/changes.js';
import { initialQuery, localQuery } from '../admin/query.js';
import {
	AllNone,
	ApplyButton,
	Bar,
	CancelButton,
	Card,
	Details,
	Dialog,
	Icon,
	Loading,
	Menu,
	NoResults,
	Notice,
	SaveButton,
	Search,
	SectionHead,
	Select,
	Table,
	Text,
	Toggle,
	errorMessage,
	useTrail,
	useUnsavedWarning,
} from '../admin/ui.js';
import { levelOf, withLevel } from './levels.js';

const PATH = '/barrio/v1/roles';
const BLOCKS = '/barrio/v1/blocks';
const ADMIN = 'administrator';

// Le capability di Roles::modules(), per chiave: come WORDPRESS, il nome dice anche il modulo.
const MODULE_CAPS = {
	barrio_view_analytics: [
		__( 'See the analytics', 'barrio-suite' ),
		__(
			'The visits from Google Analytics, in Barrio → Analytics and in the dashboard of WordPress.',
			'barrio-suite'
		),
	],
	barrio_manage_forms: [
		__( 'Manage the forms', 'barrio-suite' ),
		__(
			'Add, edit and delete the forms in Barrio → Forms: fields, texts and notifications. Not the entries.',
			'barrio-suite'
		),
	],
	barrio_manage_entries: [
		__( 'See and manage form entries', 'barrio-suite' ),
		__(
			'Read, export and delete what visitors send with the forms, in Barrio → Forms.',
			'barrio-suite'
		),
	],
	barrio_manage_seo: [
		__( 'Use SEO Contents and Redirects', 'barrio-suite' ),
		__(
			'In Barrio → SEO, the SEO of every content in one list, and the redirects. The settings stay with administrators.',
			'barrio-suite'
		),
	],
	barrio_edit_seo: [
		__( 'Edit the SEO of the contents', 'barrio-suite' ),
		__(
			'Title, description and the other SEO fields of the contents and terms they can edit, also with Google AI.',
			'barrio-suite'
		),
	],
	barrio_generate_alt: [
		__( 'Generate alt text', 'barrio-suite' ),
		__(
			'Write the alt text of the images they can edit with Google AI, in Barrio → AI → Alt text and in the image details. They also need Upload files.',
			'barrio-suite'
		),
	],
	barrio_manage_popups: [
		__( 'Manage popups', 'barrio-suite' ),
		__(
			'Add, edit, turn on and off and delete the popups, in Barrio → Popups.',
			'barrio-suite'
		),
	],
	barrio_manage_banners: [
		__( 'Manage banners', 'barrio-suite' ),
		__(
			'Add, edit, turn on and off and delete the banners, in Barrio → Banners.',
			'barrio-suite'
		),
	],
	barrio_manage_hours: [
		__( 'Edit opening hours', 'barrio-suite' ),
		__(
			'The week and the special days, in Barrio → Opening hours. The source stays with administrators.',
			'barrio-suite'
		),
	],
	barrio_manage_company: [
		__( 'Edit company details', 'barrio-suite' ),
		__(
			'Name, contacts, legal data, offices and profiles of the business, in Barrio → Company details.',
			'barrio-suite'
		),
	],
	barrio_reorder: [
		__( 'Reorder lists', 'barrio-suite' ),
		__(
			'The Reorder button of the lists chosen in Barrio → Features. They also need to edit the contents of others, or the terms.',
			'barrio-suite'
		),
	],
	barrio_duplicate: [
		__( 'Duplicate contents and terms', 'barrio-suite' ),
		__(
			'The Duplicate link of the contents and terms they can edit. The copy is a draft of theirs.',
			'barrio-suite'
		),
	],
	barrio_manage_columns: [
		__( 'Change the columns of the lists', 'barrio-suite' ),
		__(
			'The Columns button: the choice holds for everyone. Only in the lists of the contents they can write.',
			'barrio-suite'
		),
	],
	barrio_manage_performance: [
		__( 'Change the performance settings', 'barrio-suite' ),
		__(
			'Image format, speculative loading and the head of the pages, in Barrio → Performance.',
			'barrio-suite'
		),
	],
	barrio_manage_agents: [
		__( 'Manage AI agents', 'barrio-suite' ),
		__(
			'In Barrio → AI → Agents, the tools that MCP and the chat may use, and the log of every call.',
			'barrio-suite'
		),
	],
	barrio_use_chat: [
		__( 'Use the AI chat', 'barrio-suite' ),
		__(
			'The chat in Barrio → AI → Chat, and nothing else of that page. The AI can only do what the user can.',
			'barrio-suite'
		),
	],
	barrio_manage_chatbot: [
		__( 'Manage the chatbot', 'barrio-suite' ),
		__(
			'In Barrio → AI → Chatbot, its knowledge, its texts, the conversations it saves and Try. The model, the rules, the limits and the usage stay with administrators.',
			'barrio-suite'
		),
	],
};

const LEVELS = {
	none: _x( 'None', 'level', 'barrio-suite' ),
	write: __( 'Writes, does not publish', 'barrio-suite' ),
	own: __( 'Publishes their own', 'barrio-suite' ),
	all: __( 'All, also those of others', 'barrio-suite' ),
	custom: __( 'Custom', 'barrio-suite' ),
};

// Le chiavi di Roles::LEVELS.
const TYPE_CAPS = {
	edit_posts: __( 'Write their own', 'barrio-suite' ),
	delete_posts: __( 'Delete their own drafts', 'barrio-suite' ),
	publish_posts: __( 'Publish', 'barrio-suite' ),
	edit_published_posts: __( 'Edit their own published', 'barrio-suite' ),
	delete_published_posts: __( 'Delete their own published', 'barrio-suite' ),
	edit_others_posts: __( 'Edit those of others', 'barrio-suite' ),
	delete_others_posts: __( 'Delete those of others', 'barrio-suite' ),
	read_private_posts: __( 'Read the private ones', 'barrio-suite' ),
	edit_private_posts: __( 'Edit the private ones', 'barrio-suite' ),
	delete_private_posts: __( 'Delete the private ones', 'barrio-suite' ),
};

// Roles::WP.
const WORDPRESS = {
	upload_files: [
		__( 'Upload files', 'barrio-suite' ),
		__(
			'Add images and documents to the media library, and edit their own.',
			'barrio-suite'
		),
	],
	moderate_comments: [
		__( 'Moderate comments', 'barrio-suite' ),
		__(
			'Approve, edit and delete the comments of every content.',
			'barrio-suite'
		),
	],
	manage_categories: [
		__( 'Manage categories and tags', 'barrio-suite' ),
		__(
			'Add, rename and delete the terms of every taxonomy, including Categories and Tags, which WordPress keeps in the Posts menu.',
			'barrio-suite'
		),
	],
	edit_theme_options: [
		__( 'Menus, widgets and the site editor', 'barrio-suite' ),
		__(
			'The Appearance menu: menus, widgets, the customizer and, with a block theme, templates and styles.',
			'barrio-suite'
		),
	],
	list_users: [
		__( 'See the users', 'barrio-suite' ),
		__(
			'The list of users and their details, without changing them.',
			'barrio-suite'
		),
	],
};

const roleUrl = ( id ) =>
	'?' +
	new URLSearchParams( {
		page: 'barrio-settings',
		tab: 'roles',
		...( id && { role: id } ),
	} );

// L'ordine di WordPress, dal ruolo che può di più.
const INITIAL = initialQuery( 'position' );

const sorted = ( caps ) => [ ...caps ].sort();
const capsOf = ( data, id ) =>
	sorted( data.roles.find( ( role ) => role.id === id )?.caps ?? [] );

export function Roles() {
	const id = new URLSearchParams( window.location.search ).get( 'role' );
	return id ? <RoleEditor id={ id } /> : <RolesList />;
}

function RolesList() {
	const [ data, setData ] = useState( null );
	const [ query, setQuery ] = useState( INITIAL );
	const [ notice, setNotice ] = useState( null );
	// { copy } per un ruolo nuovo, { role } per rinominarne uno.
	const [ dialog, setDialog ] = useState( null );
	const [ switching, setSwitching ] = useState( null );

	const fail = ( error ) =>
		setNotice( { status: 'error', message: errorMessage( error ) } );
	useEffect( () => {
		apiFetch( { path: PATH } ).then( setData ).catch( fail );
	}, [] );

	const act = ( request, message ) => {
		setNotice( null );
		return apiFetch( request )
			.then( ( next ) => {
				setData( next );
				setNotice( { status: 'success', message } );
			} )
			.catch( fail );
	};
	const remove = ( ids ) => {
		if (
			// eslint-disable-next-line no-alert -- conferma prima di un'azione che non si annulla.
			window.confirm(
				sprintf(
					/* translators: %d: number of roles. */
					_n(
						'Delete %d role? It cannot be undone.',
						'Delete %d roles? It cannot be undone.',
						ids.length,
						'barrio-suite'
					),
					ids.length
				)
			)
		) {
			act(
				{ path: PATH, method: 'DELETE', data: { roles: ids } },
				_n(
					'Role deleted.',
					'Roles deleted.',
					ids.length,
					'barrio-suite'
				)
			);
		}
	};

	if ( ! data ) {
		return notice ? <Notice notice={ notice } /> : <Loading />;
	}
	const { rows, total } = localQuery(
		data.roles.map( ( role, position ) => ( { ...role, position } ) ),
		query,
		[ 'name', 'id' ]
	);
	const columns = [
		{
			key: 'name',
			label: __( 'Name', 'barrio-suite' ),
			sort: 'name',
			render: ( role ) =>
				ADMIN === role.id ? (
					<span className="barrio-table__title">{ role.name }</span>
				) : (
					<a
						className="barrio-table__title"
						href={ roleUrl( role.id ) }
					>
						{ role.name }
					</a>
				),
		},
		{
			key: 'id',
			label: __( 'Identifier', 'barrio-suite' ),
			sort: 'id',
			render: ( role ) => <code>{ role.id }</code>,
		},
		{
			key: 'users',
			label: __( 'Users', 'barrio-suite' ),
			sort: 'users',
			render: ( role ) =>
				role.users ? (
					<a
						href={ `users.php?${ new URLSearchParams( {
							role: role.id,
						} ) }` }
					>
						{ role.users.toLocaleString() }
					</a>
				) : (
					0
				),
		},
		{
			key: 'actions',
			label: (
				<span className="screen-reader-text">
					{ __( 'Actions', 'barrio-suite' ) }
				</span>
			),
			className: 'is-narrow is-end',
			render: ( role ) =>
				ADMIN !== role.id && (
					<Menu
						label={ sprintf(
							/* translators: %s: name of the row: a form, a page, a post or a term. */
							__( 'Actions for "%s"', 'barrio-suite' ),
							role.name
						) }
						items={ [
							{
								label: __( 'Edit', 'barrio-suite' ),
								icon: 'edit',
								href: roleUrl( role.id ),
							},
							{
								label: __( 'Rename', 'barrio-suite' ),
								icon: 'editor-textcolor',
								onClick: () => setDialog( { role } ),
							},
							{
								label: __( 'Duplicate', 'barrio-suite' ),
								icon: 'admin-page',
								onClick: () => setDialog( { copy: role.id } ),
							},
							{
								label: __( 'Delete', 'barrio-suite' ),
								icon: 'trash',
								danger: true,
								onClick: () => remove( [ role.id ] ),
							},
						] }
					/>
				),
		},
	];

	return (
		<div className="barrio-stack">
			<Notice notice={ notice } onClose={ () => setNotice( null ) } />
			<Table
				columns={ columns }
				rows={ rows }
				total={ total }
				query={ query }
				initial={ INITIAL }
				onQuery={ setQuery }
				title={ __( 'Roles', 'barrio-suite' ) }
				name={ ( role ) => role.name }
				search={ __( 'Search roles', 'barrio-suite' ) }
				empty={ __( 'No roles found.', 'barrio-suite' ) }
				bulk={ ( ids ) => [
					{
						label: __( 'Delete', 'barrio-suite' ),
						icon: 'trash',
						danger: true,
						onClick: () => remove( ids ),
					},
				] }
				toolbar={
					<button
						type="button"
						className="barrio-button is-primary"
						onClick={ () => setDialog( { copy: '' } ) }
					>
						<Icon name="plus-alt2" />
						<span className="barrio-button__text">
							{ __( 'New role', 'barrio-suite' ) }
						</span>
					</button>
				}
			/>
			{ data.switchable.length > 0 && (
				<Card
					className="barrio-wide"
					icon="admin-post"
					title={ __(
						'Permissions separate from Posts',
						'barrio-suite'
					) }
					description={ __(
						'These content types share the permissions of Posts: a role that can write posts can write them too, and a role without Posts does not see them either. Turn one on to choose its level in each role, apart from Posts. At first every role keeps the level it has on Posts, so nothing changes until you choose another.',
						'barrio-suite'
					) }
				>
					{ data.switchable.map( ( type ) => (
						<Toggle
							key={ type.name }
							label={ type.label }
							help={
								type.own
									? __(
											'Its own level in each role',
											'barrio-suite'
										)
									: __( 'Follows Posts', 'barrio-suite' )
							}
							checked={ type.own }
							onChange={ ( own ) =>
								setSwitching( { ...type, own } )
							}
						/>
					) ) }
				</Card>
			) }
			{ dialog && (
				<RoleDialog
					roles={ data.roles }
					{ ...dialog }
					onClose={ () => setDialog( null ) }
					onRenamed={ ( next ) => {
						setDialog( null );
						setData( next );
						setNotice( {
							status: 'success',
							message: __( 'Role renamed.', 'barrio-suite' ),
						} );
					} }
				/>
			) }
			{ switching && (
				<Dialog
					size="medium"
					title={ switching.label }
					footer={
						<>
							<CancelButton
								onClick={ () => setSwitching( null ) }
							/>
							<ApplyButton
								onClick={ () => {
									setSwitching( null );
									act(
										{
											path: `${ PATH }/types/${ encodeURIComponent(
												switching.name
											) }`,
											method: 'PUT',
											data: { own: switching.own },
										},
										__( 'Settings saved.', 'barrio-suite' )
									);
								} }
							/>
						</>
					}
					onRequestClose={ () => setSwitching( null ) }
				>
					<p>
						{ switching.own
							? __(
									'Every role starts with the level it has on Posts, so nothing changes until you choose another one in the role. Plugins that decide who can edit these contents will check their own permissions, no longer those of Posts.',
									'barrio-suite'
								)
							: __(
									'This content type follows Posts again: every role loses the level chosen for it and has the one it has on Posts.',
									'barrio-suite'
								) }
					</p>
				</Dialog>
			) }
		</div>
	);
}

// Un ruolo nuovo (copy: da quale copiare i permessi, '' per nessuno) o il nome di uno che c'è (role).
function RoleDialog( { roles, role, copy, onClose, onRenamed } ) {
	const [ name, setName ] = useState( role?.name ?? '' );
	const [ from, setFrom ] = useState( copy ?? '' );
	const [ notice, setNotice ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const form = useId();
	const submit = ( event ) => {
		event.preventDefault();
		setBusy( true );
		setNotice( null );
		const request = role
			? apiFetch( {
					path: `${ PATH }/${ encodeURIComponent( role.id ) }`,
					method: 'PUT',
					data: { name },
				} ).then( onRenamed )
			: apiFetch( {
					path: PATH,
					method: 'POST',
					data: { name, ...( from && { copy: from } ) },
				} ).then( ( { id } ) =>
					window.location.assign( roleUrl( id ) )
				);
		request.catch( ( error ) => {
			setNotice( { status: 'error', message: errorMessage( error ) } );
			setBusy( false );
		} );
	};
	return (
		<Dialog
			size="medium"
			title={
				role
					? __( 'Rename role', 'barrio-suite' )
					: __( 'New role', 'barrio-suite' )
			}
			footer={
				<>
					<CancelButton onClick={ onClose } />
					<SaveButton type="submit" form={ form } busy={ busy } />
				</>
			}
			onRequestClose={ onClose }
		>
			<form id={ form } className="barrio-stack" onSubmit={ submit }>
				<Notice notice={ notice } />
				<Text
					label={ __( 'Name', 'barrio-suite' ) }
					required
					maxLength={ 100 }
					value={ name }
					onChange={ setName }
				/>
				{ ! role && (
					<Select
						label={ __( 'Permissions', 'barrio-suite' ) }
						help={ __(
							'A copy of those of another role, to change afterwards. Without, the role only reads the site and edits its own profile, like a subscriber.',
							'barrio-suite'
						) }
						value={ from }
						options={ [
							{
								value: '',
								label: __(
									'Only their profile',
									'barrio-suite'
								),
							},
							...roles
								.filter( ( { id } ) => ADMIN !== id )
								.map( ( { id, name: other } ) => ( {
									value: id,
									label: sprintf(
										/* translators: %s: name of a role. */
										__( 'Those of %s', 'barrio-suite' ),
										other
									),
								} ) ),
						] }
						onChange={ setFrom }
					/>
				) }
			</form>
		</Dialog>
	);
}

// I permessi dei tipi uno per uno. Come i blocchi di un ruolo (BlockList): Tutti e Nessuno valgono per quelli trovati
// dalla ricerca, che guarda il tipo, il permesso e la capability.
function SinglePermissions( { types, caps, onChange } ) {
	const [ search, setSearch ] = useState( '' );
	const term = search.trim().toLowerCase();
	const groups = Object.entries( types )
		.map( ( [ name, type ] ) => [
			name,
			type.label,
			Object.entries( type.caps ).filter( ( [ key, cap ] ) =>
				[ type.label, TYPE_CAPS[ key ] ?? key, cap ].some( ( text ) =>
					text.toLowerCase().includes( term )
				)
			),
		] )
		.filter( ( [ , , list ] ) => list.length );
	const found = groups.flatMap( ( [ , , list ] ) =>
		list.map( ( [ , cap ] ) => cap )
	);
	const set = ( list, on ) =>
		onChange( [
			...new Set( [
				...caps.filter( ( cap ) => ! list.includes( cap ) ),
				...( on ? list : [] ),
			] ),
		] );
	return (
		<Details
			title={ __( 'Single permissions', 'barrio-suite' ) }
			actions={
				<>
					<Search
						label={ __( 'Search permissions', 'barrio-suite' ) }
						value={ search }
						onChange={ setSearch }
					/>
					<AllNone
						label={ __( 'Single permissions', 'barrio-suite' ) }
						onChange={ ( on ) => set( found, on ) }
					/>
				</>
			}
		>
			{ groups.map( ( [ name, label, list ] ) => (
				<Fragment key={ name }>
					<SectionHead title={ label } level={ 4 } />
					<div className="barrio-blocks">
						{ list.map( ( [ key, cap ] ) => (
							<Toggle
								key={ key }
								label={ TYPE_CAPS[ key ] ?? key }
								help={ cap }
								checked={ caps.includes( cap ) }
								onChange={ ( on ) => set( [ cap ], on ) }
							/>
						) ) }
					</div>
				</Fragment>
			) ) }
			{ ! groups.length && <NoResults /> }
		</Details>
	);
}

function RoleEditor( { id } ) {
	const [ data, setData ] = useState( null );
	const [ caps, setCaps ] = useState( [] );
	// GET /blocks, con il modulo Blocchi acceso, e le restrizioni del ruolo che si stanno cambiando.
	const [ blocks, setBlocks ] = useState( null );
	const [ restrictions, setRestrictions ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const role = data?.roles.find( ( item ) => item.id === id );
	const path = `${ PATH }/${ encodeURIComponent( id ) }`;
	useTrail( 'item', role?.name );

	// Ciò che si è scelto durante il salvataggio resta, da salvare.
	const load = ( next ) => {
		setData( next );
		setCaps( ( now ) => merge( now, caps, capsOf( next, id ) ) );
	};
	const loadBlocks = ( next ) => {
		setBlocks( next );
		setRestrictions( ( now ) =>
			merge( now, restrictions, blocksOf( next.roles, id ) )
		);
	};
	const fail = ( error ) =>
		setNotice( { status: 'error', message: errorMessage( error ) } );
	useEffect( () => {
		Promise.all( [
			apiFetch( { path: PATH } ),
			blocksData && apiFetch( { path: BLOCKS } ),
		] )
			.then( ( [ next, nextBlocks ] ) => {
				setData( next );
				setCaps( capsOf( next, id ) );
				if ( nextBlocks ) {
					setBlocks( nextBlocks );
					setRestrictions( blocksOf( nextBlocks.roles, id ) );
				}
			} )
			.catch( ( error ) =>
				setNotice( { status: 'error', message: errorMessage( error ) } )
			);
	}, [ id ] );

	const capsDirty =
		!! role &&
		JSON.stringify( caps ) !== JSON.stringify( sorted( role.caps ) );
	const blocksDirty =
		!! blocks &&
		JSON.stringify( restrictions ) !==
			JSON.stringify( blocksOf( blocks.roles, id ) );
	const dirty = capsDirty || blocksDirty;
	useUnsavedWarning( dirty && ! busy );

	const title = (
		<>
			<a
				className="barrio-icon-button"
				href={ roleUrl() }
				aria-label={ __( 'All roles', 'barrio-suite' ) }
			>
				<Icon name="arrow-left-alt2" />
			</a>
			<h2 className="barrio-bar__title">
				{ role?.name ?? __( 'Roles', 'barrio-suite' ) }
			</h2>
		</>
	);
	if ( ! data ) {
		return notice ? <Notice notice={ notice } /> : <Loading />;
	}
	if ( ! role || ADMIN === id ) {
		return (
			<div className="barrio-stack">
				<Bar title={ title } />
				<Notice
					notice={ {
						status: role ? 'info' : 'error',
						message: role
							? __(
									'Administrators can always do everything: their role does not change.',
									'barrio-suite'
								)
							: __(
									'This role no longer exists.',
									'barrio-suite'
								),
					} }
				/>
			</div>
		);
	}

	const toggle = ( cap, on ) =>
		setCaps(
			sorted( on ? [ ...caps, cap ] : caps.filter( ( c ) => c !== cap ) )
		);
	const allNone = ( label, list ) => (
		<AllNone
			label={ label }
			onChange={ ( on ) =>
				setCaps(
					sorted( [
						...caps.filter( ( cap ) => ! list.includes( cap ) ),
						...( on ? list : [] ),
					] )
				)
			}
		/>
	);
	const save = () => {
		setBusy( true );
		setNotice( null );
		Promise.all( [
			capsDirty &&
				apiFetch( { path, method: 'PUT', data: { caps } } ).then(
					load
				),
			blocksDirty &&
				apiFetch( {
					path: BLOCKS,
					method: 'PUT',
					data: { roles: { [ id ]: restrictions } },
				} ).then( loadBlocks ),
		] )
			.then( () =>
				setNotice( {
					status: 'success',
					message: __( 'Role saved.', 'barrio-suite' ),
				} )
			)
			.catch( fail )
			.finally( () => setBusy( false ) );
	};
	const modules = Object.entries( data.modules );
	const moduleCaps = modules.flatMap( ( [ , list ] ) => list );

	return (
		<div className="barrio-stack">
			<Bar title={ title }>
				<SaveButton
					busy={ busy }
					disabled={ ! dirty }
					onClick={ save }
				/>
			</Bar>
			<Notice notice={ notice } onClose={ () => setNotice( null ) } />
			<Card
				className="barrio-wide"
				icon="admin-post"
				title={ __( 'Content types', 'barrio-suite' ) }
				description={ __(
					'What the role does with each content type. Custom: permissions that match no level, kept as they are until you choose one.',
					'barrio-suite'
				) }
			>
				{ Object.entries( data.types ).map( ( [ name, type ] ) => {
					const level = levelOf( type.levels, caps );
					return (
						<Select
							key={ name }
							label={ type.label }
							value={ level }
							options={ Object.entries( LEVELS )
								.filter(
									( [ value ] ) =>
										'custom' !== value || 'custom' === level
								)
								.map( ( [ value, label ] ) => ( {
									value,
									label,
								} ) ) }
							onChange={ ( next ) =>
								setCaps( withLevel( type.levels, caps, next ) )
							}
						/>
					);
				} ) }
				<SinglePermissions
					types={ data.types }
					caps={ caps }
					onChange={ ( next ) => setCaps( sorted( next ) ) }
				/>
			</Card>
			<Card
				className="barrio-wide"
				icon="wordpress"
				title="WordPress"
				description={ __(
					'Those that give the whole site, the users or the code, such as installing plugins, stay with administrators.',
					'barrio-suite'
				) }
				actions={ allNone( 'WordPress', data.wordpress ) }
			>
				{ data.wordpress.map( ( cap ) => (
					<Toggle
						key={ cap }
						label={ WORDPRESS[ cap ][ 0 ] }
						help={ WORDPRESS[ cap ][ 1 ] }
						checked={ caps.includes( cap ) }
						onChange={ ( on ) => toggle( cap, on ) }
					/>
				) ) }
				{ role.other.length > 0 && (
					<Details
						title={ __( 'Other permissions', 'barrio-suite' ) }
					>
						<p className="barrio-field__help">
							{ __(
								'The role also has these, from WordPress or from other plugins. They are not changed here, and a duplicate of the role gets them too.',
								'barrio-suite'
							) }
						</p>
						<p className="barrio-empty">
							{ role.other.join( ', ' ) }
						</p>
					</Details>
				) }
			</Card>
			{ modules.length > 0 && (
				<Card
					className="barrio-wide"
					icon="screenoptions"
					title="Barrio Suite"
					description={ __(
						'The modules that are on. Their settings stay with administrators.',
						'barrio-suite'
					) }
					actions={ allNone( 'Barrio Suite', moduleCaps ) }
				>
					{ moduleCaps.map( ( cap ) => (
						<Toggle
							key={ cap }
							label={ MODULE_CAPS[ cap ]?.[ 0 ] ?? cap }
							help={ MODULE_CAPS[ cap ]?.[ 1 ] }
							checked={ caps.includes( cap ) }
							onChange={ ( on ) => toggle( cap, on ) }
						/>
					) ) }
				</Card>
			) }
			{ blocks && (
				<BlocksCard
					available={ blocks.available }
					value={ restrictions }
					onChange={ setRestrictions }
				/>
			) }
		</div>
	);
}
