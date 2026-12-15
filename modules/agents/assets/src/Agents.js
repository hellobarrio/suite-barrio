// La pagina Barrio → Agenti AI (modules/agents/src/Module.php): il collegamento di un client MCP e gli interruttori
// degli strumenti, con un solo Salva; la chat con Gemini, che è tutta la pagina per chi ha solo quella; il registro
// delle chiamate; Impostazioni, agli amministratori: i Permessi. E la card della Bacheca.
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import {
	Fragment,
	useEffect,
	useId,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';

import { initialQuery } from '../../../../assets/src/admin/query.js';
import {
	AllNone,
	Buttons,
	CancelButton,
	Card,
	Field,
	Group,
	Icon,
	Loading,
	Menu,
	ModuleCard,
	Notice,
	Permissions,
	RemoveButton,
	SectionHead,
	Table,
	Toggle,
	errorMessage,
} from '../../../../assets/src/admin/ui.js';
import { claudeCode, links } from './links.js';
import { WhatsappChat } from './Whatsapp.js';

// Anche nella card Moduli di Barrio → Impostazioni.
export const AGENTS = {
	icon: 'superhero-alt',
	title: __( 'AI agents', 'barrio-suite' ),
	description: __(
		'An AI client through MCP, such as Claude Code, or Gemini in a chat, reads and changes the site',
		'barrio-suite'
	),
	color: 'linear-gradient(135deg, #312e81, #6d28d9)',
};

// Module::admin_data(), a chi gestisce gli agenti o usa la chat, con il modulo acceso. mcp lo aggiunge
// barrio-suite-mcp: senza, l'estensione non c'è; senza adapter, il server non c'è.
export const agentsData = window.barrioAdmin.agents;
const { canManageOptions, mcp } = window.barrioAdmin;

// Le capability del modulo, nei Permessi (Module::CAPS).
const CAPS = {
	barrio_manage_agents: __( 'Manage', 'barrio-suite' ),
	barrio_use_chat: __( 'Chat', 'barrio-suite' ),
};

// I gruppi di Module::GROUPS e WEB: quelli delle estensioni hanno il nome da GET /agents (labels).
const GROUPS = {
	content: __( 'Contents', 'barrio-suite' ),
	media: __( 'Media', 'barrio-suite' ),
	menus: __( 'Menus', 'barrio-suite' ),
	appearance: __( 'Appearance', 'barrio-suite' ),
	code: __( 'Theme code', 'barrio-suite' ),
	seo: __( 'SEO', 'barrio-suite' ),
	forms: __( 'Forms', 'barrio-suite' ),
	popups: __( 'Popups', 'barrio-suite' ),
	banners: __( 'Banners', 'barrio-suite' ),
	hours: __( 'Opening hours', 'barrio-suite' ),
	company: __( 'Company details', 'barrio-suite' ),
	analytics: __( 'Analytics', 'barrio-suite' ),
	site: __( 'Site', 'barrio-suite' ),
	web: __( 'Web', 'barrio-suite' ),
};

const SWITCHES = {
	read: _x( 'Read', 'switch of the AI agents', 'barrio-suite' ),
	write: _x( 'Write', 'switch of the AI agents', 'barrio-suite' ),
	publish: _x( 'Publish', 'switch of the AI agents', 'barrio-suite' ),
	search: _x( 'Search', 'switch of the AI agents', 'barrio-suite' ),
};

// Cosa permette ogni interruttore; quelli delle estensioni da GET /agents (help), o i nomi dei loro strumenti.
const HELP = {
	content: {
		read: __(
			'Reads pages, posts and the other types of content, with their blocks, terms and custom fields.',
			'barrio-suite'
		),
		write: __(
			'Creates drafts, changes contents and terms, and trashes contents. Those already online need Publish too.',
			'barrio-suite'
		),
		publish: __(
			'Publishes drafts, and changes or trashes the contents already online, which visitors see at once.',
			'barrio-suite'
		),
	},
	media: {
		read: __(
			'Reads the media library: the files, where they are used and the images without alternative text, with a proposal.',
			'barrio-suite'
		),
		write: __(
			'Uploads, changes, replaces and deletes files. A copy of each is kept first, so Undo brings it back.',
			'barrio-suite'
		),
	},
	menus: {
		read: __(
			'Reads the menus of classic themes (Appearance → Menus), their items and the places of the theme they are in.',
			'barrio-suite'
		),
		write: __(
			'Adds, moves and removes the items of the menus of classic themes. The site shows the changes at once.',
			'barrio-suite'
		),
	},
	appearance: {
		read: __(
			'Reads templates, parts such as header and footer, styles and navigations of the Site Editor; with a classic theme, the additional CSS.',
			'barrio-suite'
		),
		write: __(
			'Changes them as the Site Editor does: online at once, saved in the database, without touching the files of the theme.',
			'barrio-suite'
		),
	},
	code: {
		read: __(
			'Reads and searches the files of the theme on the server, PHP included: for developers who may edit the theme files.',
			'barrio-suite'
		),
		write: __(
			'Creates, changes and deletes theme files. A PHP file that stops the site goes back; an update of the theme deletes the changes.',
			'barrio-suite'
		),
	},
	seo: {
		read: __(
			'Reads the SEO settings, the SEO of each content, how many contents have no description, and the redirects.',
			'barrio-suite'
		),
		write: __(
			'Changes the SEO settings and the SEO of contents, and creates, changes and deletes the redirects.',
			'barrio-suite'
		),
	},
	forms: {
		read: __(
			'Reads the forms with fields, texts, notifications and integrations, and how many entries they have, never the entries.',
			'barrio-suite'
		),
		write: __(
			'Changes the texts and the fields of the forms, and opens and closes them. Notifications and integrations stay as they are.',
			'barrio-suite'
		),
	},
	popups: {
		read: __(
			'Reads the popups with their texts in every language, the period, the pages where they appear and whether they are on.',
			'barrio-suite'
		),
		write: __(
			'Creates and changes popups, and turns them on and off. A popup turned on appears at once on its pages.',
			'barrio-suite'
		),
	},
	banners: {
		read: __(
			'Reads the banners with their texts in every language, the period, the pages where they appear and whether they are on.',
			'barrio-suite'
		),
		write: __(
			'Creates and changes banners, and turns them on and off. A banner turned on appears at once on its pages.',
			'barrio-suite'
		),
	},
	hours: {
		read: __(
			'Reads the opening hours of the week, the special days such as holidays, and whether they come from Google.',
			'barrio-suite'
		),
		write: __(
			'Changes the opening hours of the week and the special days. Hours that come from Google stay as they are.',
			'barrio-suite'
		),
	},
	company: {
		read: __(
			'Reads the company details: name, VAT number, addresses, phones, emails and social profiles.',
			'barrio-suite'
		),
		write: __(
			'Changes the company details, which change at once wherever the site shows them, as in the footer.',
			'barrio-suite'
		),
	},
	analytics: {
		read: __(
			'Reads the visits of the site from Google Analytics: users, page views, trend, sources and most viewed pages.',
			'barrio-suite'
		),
	},
	site: {
		read: __(
			'Tells the AI where it is: name, languages, home page, modules on and role of the user. The settings are not touched.',
			'barrio-suite'
		),
	},
	web: {
		search: __(
			'Searches the web with Google and free photos on Openverse. Google bills each web search separately.',
			'barrio-suite'
		),
	},
};

// I canali di Channel.php, ognuno con i suoi interruttori: i client MCP, come Claude Code, e la chat.
const CHANNELS = {
	mcp: 'MCP',
	chat: __( 'Chat', 'barrio-suite' ),
};

// Nel registro anche la chat da WhatsApp, che ha gli interruttori della chat.
const LOG_CHANNELS = {
	...CHANNELS,
	whatsapp: __( 'WhatsApp', 'barrio-suite' ),
};

// Tutti gli interruttori accesi o spenti, in ogni canale, solo nei gruppi in vista (tools): quelli di un modulo spento
// restano come sono, o riaccendendolo l'AI avrebbe già i suoi strumenti.
const fill = ( settings, on, tools ) =>
	Object.fromEntries(
		Object.entries( settings ).map( ( [ channel, groups ] ) => [
			channel,
			Object.fromEntries(
				Object.entries( groups ).map( ( [ group, switches ] ) => [
					group,
					group in tools
						? Object.fromEntries(
								Object.keys( switches ).map( ( name ) => [
									name,
									on,
								] )
							)
						: switches,
				] )
			),
		] )
	);

const STATUSES = {
	ok: [ __( 'Done', 'barrio-suite' ), 'is-success' ],
	error: [ __( 'Error', 'barrio-suite' ), 'is-error' ],
	denied: [ __( 'Denied', 'barrio-suite' ), 'is-warning' ],
};

// Nel registro e nella chat le modifiche annullate dopo; nella chat anche le chiamate non confermate, che non vanno
// nel registro.
const BADGES = {
	...STATUSES,
	undone: [ __( 'Undone', 'barrio-suite' ), '' ],
	cancelled: [ __( 'Cancelled', 'barrio-suite' ), '' ],
};

const Badge = ( { status } ) => (
	<span className={ `barrio-badge ${ BADGES[ status ][ 1 ] }` }>
		{ BADGES[ status ][ 0 ] }
	</span>
);

// Annulla, dal registro e dalla chat (Log::undo()): con i permessi di chi annulla, una volta sola.
const undoChange = ( id ) =>
	// eslint-disable-next-line no-alert -- conferma prima di disfare una modifica.
	window.confirm(
		__(
			'Undo this change? What the AI created is removed, what it changed or removed goes back as it was, and later changes to the same object are lost too.',
			'barrio-suite'
		)
	)
		? apiFetch( {
				path: `/barrio/v1/agents/log/${ id }/undo`,
				method: 'POST',
			} )
		: Promise.reject( null );

// I più recenti per primi. I filtri '' = tutti.
const INITIAL = {
	...initialQuery( 'created_at', 'desc' ),
	status: '',
	user: '',
	channel: '',
	ability: '',
};

// Senza i filtri vuoti, che il server rifiuterebbe.
const params = ( query ) =>
	Object.fromEntries(
		Object.entries( query ).filter( ( [ , value ] ) => '' !== value )
	);

// MCP Adapter da WordPress.org con le rotte di WordPress; se è già installato, spento, si attiva. Con POST e non PUT:
// WPGraphQL sostituisce il PUT di quella rotta con uno suo, che vuole un altro formato.
const installAdapter = () =>
	apiFetch( {
		path: '/wp/v2/plugins',
		method: 'POST',
		data: { slug: 'mcp-adapter', status: 'active' },
	} ).catch( ( error ) =>
		'folder_exists' === error.code
			? apiFetch( {
					path: '/wp/v2/plugins/mcp-adapter/mcp-adapter',
					method: 'POST',
					data: { status: 'active' },
				} )
			: Promise.reject( error )
	);

const Code = ( { label, children } ) => (
	// Scorre: senza il focus da tastiera se ne leggono solo le prime righe.
	<pre
		className="barrio-code"
		tabIndex="0"
		role="region"
		aria-label={ label }
	>
		{ children }
	</pre>
);

/**
 * Lo stato del server, gli avvisi su ciò che impedisce di collegarsi e come si collega un client.
 *
 * @param {Object}                   props
 * @param {boolean}                  props.passwords Se WordPress ha le application password (https o sito locale).
 * @param {(notice: Object) => void} props.onNotice
 */
function ConnectionCard( { passwords, onNotice } ) {
	const [ busy, setBusy ] = useState( false );
	// Se l'hosting toglie l'header Authorization: la prova della Salute del sito, che lo manda con un utente finto.
	const [ stripped, setStripped ] = useState( false );
	useEffect( () => {
		if ( mcp?.adapter && passwords ) {
			apiFetch( {
				path: '/wp-site-health/v1/tests/authorization-header',
				headers: {
					Authorization: `Basic ${ window.btoa( 'user:pwd' ) }`,
				},
			} )
				.then( ( result ) => setStripped( 'good' !== result.status ) )
				// Chi non vede la Salute del sito non la prova.
				.catch( () => {} );
		}
	}, [ passwords ] );

	const install = () => {
		setBusy( true );
		installAdapter()
			.then( () => window.location.reload() )
			.catch( ( error ) => {
				onNotice( { status: 'error', message: errorMessage( error ) } );
				setBusy( false );
			} );
	};

	// Con un clic dove il browser lo permette (HTTPS o localhost); altrimenti il comando si seleziona.
	const copy = () =>
		window.navigator.clipboard
			.writeText( claudeCode( mcp.url ) )
			.then( () =>
				onNotice( {
					status: 'success',
					message: __( 'Command copied.', 'barrio-suite' ),
				} )
			);

	let server = null;
	if ( ! mcp ) {
		server = {
			status: 'info',
			message: __(
				'Install the Barrio Suite MCP extension: it is the server that the AI clients connect to.',
				'barrio-suite'
			),
			action: (
				<a className="barrio-button" href="?page=barrio-extensions">
					<Icon name="admin-plugins" />
					<span className="barrio-button__text">
						{ __( 'Extensions', 'barrio-suite' ) }
					</span>
				</a>
			),
		};
	} else if ( ! mcp.adapter ) {
		server = {
			status: 'info',
			message: __(
				'The server needs the MCP Adapter plugin, from WordPress.org.',
				'barrio-suite'
			),
			action: (
				<button
					type="button"
					className="barrio-button"
					disabled={ busy }
					onClick={ install }
				>
					<Icon name="download" />
					<span className="barrio-button__text">
						{ __( 'Install MCP Adapter', 'barrio-suite' ) }
					</span>
				</button>
			),
		};
	}

	return (
		<Card
			className="barrio-wide"
			icon="admin-links"
			title={ __( 'Connection', 'barrio-suite' ) }
			description={ __(
				'An AI client connects with the username of a user and one of their application passwords, and acts with the permissions of that user. Better a user only for the AI, such as "AI", with the Editor role: the log tells its changes apart, and its passwords are revoked without touching anyone else.',
				'barrio-suite'
			) }
		>
			<Notice notice={ server } />
			{ ! passwords && (
				<Notice
					notice={ {
						status: 'error',
						message: __(
							'Application passwords are not available on this site: WordPress turns them on only with https, and a plugin can turn them off. Without them no AI client can connect.',
							'barrio-suite'
						),
					} }
				/>
			) }
			{ stripped && (
				<Notice
					notice={ {
						status: 'error',
						message: __(
							'The server of this site removes the Authorization header, so AI clients cannot sign in with an application password. Ask the hosting provider to pass it to PHP (with Apache, CGIPassAuth On).',
							'barrio-suite'
						),
					} }
				/>
			) }
			<Group
				label={ __( 'Application passwords', 'barrio-suite' ) }
				help={ __(
					'One for each client, from the profile of the user who connects. WordPress emails the user for every new password: give a user only for the AI an address you read.',
					'barrio-suite'
				) }
			>
				<div className="barrio-row is-fill">
					<a
						className="barrio-button"
						href="profile.php#application-passwords-section"
					>
						<Icon name="admin-network" />
						<span className="barrio-button__text">
							{ __(
								'Your application passwords',
								'barrio-suite'
							) }
						</span>
					</a>
				</div>
			</Group>
			{ mcp?.adapter && (
				<>
					<Field
						label={ __( 'Server address', 'barrio-suite' ) }
						help={ __(
							'Any MCP client with the HTTP transport that sends a header connects: Authorization, with Basic and the base64 of USERNAME:APPLICATION_PASSWORD. Clients that sign in only with OAuth cannot.',
							'barrio-suite'
						) }
					>
						<input
							type="text"
							className="barrio-input"
							readOnly
							value={ mcp.url }
						/>
					</Field>
					<Group
						label="Claude Code"
						help={ __(
							'For example Claude Code, in a terminal, with the username of the user who connects and one of their application passwords in place of USERNAME and APPLICATION_PASSWORD.',
							'barrio-suite'
						) }
					>
						<Code label="Claude Code">
							{ claudeCode( mcp.url ) }
						</Code>
						{ window.navigator.clipboard && (
							<div className="barrio-row is-fill">
								<button
									type="button"
									className="barrio-button"
									onClick={ copy }
								>
									<Icon name="admin-page" />
									<span className="barrio-button__text">
										{ __( 'Copy', 'barrio-suite' ) }
									</span>
								</button>
							</div>
						) }
					</Group>
				</>
			) }
		</Card>
	);
}

/**
 * Per gruppo e azione un interruttore per canale, con gli strumenti sotto l'etichetta come l'Indicizzazione del SEO;
 * Web è solo della chat. Scrivere chiede di leggere, e pubblicare di scrivere: spegnerne uno spegne quelli dopo, nello
 * stesso canale.
 *
 * @param {Object}                     props
 * @param {Object}                     props.tools    Per gruppo dei moduli accesi, i nomi degli strumenti di ogni interruttore.
 * @param {Object}                     props.labels   Il nome dei gruppi delle estensioni.
 * @param {Object}                     props.help     Cosa permette ogni interruttore dei gruppi delle estensioni.
 * @param {boolean}                    props.files    Se i file del tema si possono modificare: false, Codice del tema non c'è.
 * @param {Object}                     props.settings Per canale, per gruppo, gli interruttori.
 * @param {(settings: Object) => void} props.onChange
 */
function ToolsCard( {
	tools,
	labels,
	help: extensions,
	files,
	settings,
	onChange,
} ) {
	const set = ( channel, group, name, on ) => {
		const next = { ...settings[ channel ][ group ], [ name ]: on };
		if ( ! next.read && 'write' in next ) {
			next.write = false;
		}
		if ( ! next.write && 'publish' in next ) {
			next.publish = false;
		}
		onChange( {
			...settings,
			[ channel ]: { ...settings[ channel ], [ group ]: next },
		} );
	};
	const help = ( group, name ) =>
		HELP[ group ]?.[ name ] ??
		extensions[ group ]?.[ name ] ??
		( tools[ group ][ name ] ?? [] ).join( ', ' );
	return (
		<Card
			className="barrio-wide"
			icon="admin-tools"
			title={ __( 'Tools', 'barrio-suite' ) }
			description={ __(
				'What the AI can do, group by group, through MCP and in the chat: each has its own switches, and shows no tools until you turn some on. New contents are drafts, trashed contents can be restored, every change leaves a revision and is undone with a click, from the log or the chat.',
				'barrio-suite'
			) }
			actions={
				<AllNone
					label={ __( 'Tools', 'barrio-suite' ) }
					onChange={ ( on ) =>
						onChange( fill( settings, on, tools ) )
					}
				/>
			}
		>
			{ Object.keys( tools ).map( ( group ) => (
				<Fragment key={ group }>
					<SectionHead
						title={ GROUPS[ group ] ?? labels[ group ] }
						level={ 3 }
					/>
					{ Object.keys( settings.chat[ group ] ).map( ( name ) => (
						<Group
							key={ name }
							label={
								<>
									{ SWITCHES[ name ] }
									<span className="barrio-field__help">
										{ help( group, name ) }
									</span>
								</>
							}
						>
							<div className="barrio-checks">
								{ Object.entries( CHANNELS )
									.filter(
										( [ channel ] ) =>
											settings[ channel ][ group ]
									)
									.map( ( [ channel, label ] ) => {
										const switches =
											settings[ channel ][ group ];
										return (
											<Toggle
												key={ channel }
												label={ label }
												disabled={
													( 'write' === name &&
														! switches.read ) ||
													( 'publish' === name &&
														! switches.write )
												}
												checked={ switches[ name ] }
												onChange={ ( on ) =>
													set(
														channel,
														group,
														name,
														on
													)
												}
											/>
										);
									} ) }
							</div>
						</Group>
					) ) }
				</Fragment>
			) ) }
			{ false === files && (
				<Notice
					notice={ {
						status: 'info',
						message: __(
							'Theme code is not here: editing the theme files is turned off on this site (DISALLOW_FILE_EDIT or DISALLOW_FILE_MODS in wp-config.php, or a restriction of the site, often set by a security plugin or the hosting).',
							'barrio-suite'
						),
					} }
				/>
			) }
		</Card>
	);
}

// La scheda Agenti AI, per General: collegamento e strumenti, con un solo Salva.
export const agentsSection = {
	id: 'agents',
	load: () => apiFetch( { path: '/barrio/v1/agents' } ),
	value: ( data ) => ( { settings: data.settings } ),
	save: ( draft ) =>
		apiFetch( { path: '/barrio/v1/agents', method: 'PUT', data: draft } ),
	Cards: ( { data, draft, set, onNotice } ) => (
		<>
			<ConnectionCard
				passwords={ data.passwords }
				onNotice={ onNotice }
			/>
			<ToolsCard
				tools={ data.tools }
				labels={ data.labels }
				help={ data.help }
				files={ data.files }
				settings={ draft.settings }
				onChange={ ( settings ) => set( { ...draft, settings } ) }
			/>
		</>
	),
};

// La scheda Impostazioni, agli amministratori: i Permessi.
export const agentsSettingsSection = {
	id: 'agents-settings',
	load: () => apiFetch( { path: '/barrio/v1/agents' } ),
	value: ( data ) => ( { roles: data.roles } ),
	save: ( draft ) =>
		apiFetch( { path: '/barrio/v1/agents', method: 'PUT', data: draft } ),
	Cards: ( { data, draft, set } ) => (
		<Permissions
			description={ __(
				'Who can open this page and who can use the chat, which opens this page with the chat only. The AI acts with the permissions of its user: an editor who cannot manage the SEO cannot change it through the AI either. Administrators can always do everything.',
				'barrio-suite'
			) }
			caps={ CAPS }
			names={ data.role_names }
			roles={ draft.roles }
			onChange={ ( roles ) => set( { ...draft, roles } ) }
		/>
	),
};

// Una conversazione, come la dà il server (Chat.php): messages è ciò che si mostra, { role, text } (con choices, le
// risposte da toccare), { calls }, { images }, { sources } o { chats }, le conversazioni in cui la memoria ha trovato
// qualcosa; confirm: le funzioni che aspettano Conferma o Annulla, con ciò che cambiano in parole (lines); next: model
// finché il modello deve rispondere.
const NEW_CHAT = { id: null, messages: [], confirm: [], next: 'user' };

const ASKS = __(
	'The AI asks to change or remove something on the site, or to put it online:',
	'barrio-suite'
);

// Nella chat vuota, una richiesta di esempio per gruppo che l'utente ha nella chat, le prime quattro: riempiono il
// campo, senza partire.
const EXAMPLES = {
	content: __(
		'Write a draft post that says we are closed for holidays from 10 to 20 August.',
		'barrio-suite'
	),
	seo: __( 'Which pages have no meta description?', 'barrio-suite' ),
	analytics: __(
		'How many visits did the site get this month?',
		'barrio-suite'
	),
	hours: __(
		'Change the opening hours: on Saturday we close at 13:00.',
		'barrio-suite'
	),
	media: __( 'Which images were uploaded this month?', 'barrio-suite' ),
	popups: __(
		'Create a popup that announces free shipping until Sunday.',
		'barrio-suite'
	),
	banners: __(
		'Create a banner that says we are closed on 15 August.',
		'barrio-suite'
	),
	forms: __( 'Which forms are open?', 'barrio-suite' ),
	company: __( 'Which company details does the site show?', 'barrio-suite' ),
};

const chatLink = ( id ) => {
	const url = new URL( window.location.href );
	if ( id ) {
		url.searchParams.set( 'chat', id );
	} else {
		url.searchParams.delete( 'chat' );
	}
	return url.href;
};

// La conversazione aperta resta nell'indirizzo, così ricaricando si riapre.
const chatUrl = ( id ) =>
	window.history.replaceState( null, '', chatLink( id ) );

// La chat con Gemini e, nella freccia di Nuova chat, le proprie conversazioni. Ogni passo è una richiesta (POST /agents/chats), e il
// browser chiede il passo dopo finché il modello risponde con un testo o chiede di confermare.
export function AgentsChat() {
	const [ chat, setChat ] = useState( NEW_CHAT );
	const [ chats, setChats ] = useState( null );
	const [ text, setText ] = useState( '' );
	// I file allegati al messaggio, finché non parte.
	const [ files, setFiles ] = useState( [] );
	const [ dragging, setDragging ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	// Le funzioni tolte dalla Conferma, per la loro posizione nel turno (call).
	const [ skip, setSkip ] = useState( [] );
	const log = useRef();
	const end = useRef();
	const picker = useRef();
	const field = useRef();
	// Interrompi: il passo in corso finisce, quello dopo non parte.
	const stop = useRef( false );
	// L'attesa di open(), che non è una risposta dell'AI.
	const opening = useRef( false );
	const [ stopping, setStopping ] = useState( false );
	const id = useId();
	// Quanto possono pesare i file di un messaggio (wp_max_upload_size()); 0: l'utente non può allegarne.
	const max = agentsData.chat.files;
	// I gruppi in cui l'utente ha almeno uno strumento nella chat: senza, l'AI può solo rispondere.
	const { groups } = agentsData.chat;
	const examples = agentsData.chat.ai
		? Object.keys( EXAMPLES )
				.filter( ( group ) => groups.includes( group ) )
				.slice( 0, 4 )
		: [];

	const fail = ( failure ) => setError( errorMessage( failure ) );
	const list = () =>
		apiFetch( { path: '/barrio/v1/agents/chats' } )
			.then( setChats )
			.catch( fail );

	// Alla fine di ogni passo la conversazione sale in cima, con la sua data.
	useEffect( () => {
		if ( ! busy ) {
			stop.current = false;
			setStopping( false );
			list();
		}
	}, [ busy ] ); // eslint-disable-line react-hooks/exhaustive-deps -- list cambia a ogni render.

	// L'ultimo messaggio in vista, e sotto il campo per scrivere. Non con una freccia senza graffe: in Chrome
	// scrollIntoView() dà una Promise, che React chiamerebbe come pulizia.
	useEffect( () => {
		if ( log.current ) {
			log.current.scrollTop = log.current.scrollHeight;
		}
		end.current?.scrollIntoView( { block: 'nearest' } );
	}, [ chat.messages.length, busy ] );

	// La conferma compare fuori dal log dei messaggi: senza, uno screen reader non la sente.
	useEffect( () => {
		setSkip( [] );
		if ( chat.confirm.length ) {
			speak(
				[ ASKS, ...chat.confirm.map( ( call ) => call.label ) ].join(
					' '
				)
			);
		}
	}, [ chat.confirm ] );

	const open = ( chatId ) => {
		opening.current = true;
		setBusy( true );
		setError( null );
		chatUrl( chatId );
		apiFetch( { path: `/barrio/v1/agents/chats/${ chatId }` } )
			.then( setChat )
			.catch( ( failure ) => {
				setChat( NEW_CHAT );
				chatUrl( null );
				fail( failure );
			} )
			.finally( () => {
				opening.current = false;
				setBusy( false );
			} );
	};

	useEffect( () => {
		const saved = Number(
			new URLSearchParams( window.location.search ).get( 'chat' )
		);
		if ( saved ) {
			open( saved );
		}
		// Solo all'apertura.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// Con dei file la richiesta è multipart, come i caricamenti dell'editor. Dopo un annullamento dalla chat le righe
	// annullate perdono il loro Annulla solo rilette dal server, a fine turno.
	const step = ( chatId, data = {}, attached = [], undid = false ) => {
		setBusy( true );
		setError( null );
		const form = new FormData();
		if ( attached.length ) {
			form.append( 'message', data.message );
			attached.forEach( ( file, i ) =>
				form.append( `file${ i }`, file )
			);
		}
		apiFetch( {
			path: chatId
				? `/barrio/v1/agents/chats/${ chatId }`
				: '/barrio/v1/agents/chats',
			method: 'POST',
			...( attached.length ? { body: form } : { data } ),
		} )
			.then( ( result ) => {
				setChat( ( current ) => ( {
					id: result.id,
					messages: [ ...current.messages, ...result.messages ],
					confirm: result.confirm,
					wait: result.wait,
					next: result.next,
				} ) );
				chatUrl( result.id );
				const again =
					undid ||
					result.messages.some( ( message ) =>
						message.calls?.some(
							( call ) =>
								'undo-change' === call.name &&
								'ok' === call.status
						)
					);
				if ( 'model' === result.next && ! stop.current ) {
					step( result.id, {}, [], again );
				} else if ( again ) {
					apiFetch( {
						path: `/barrio/v1/agents/chats/${ result.id }`,
					} )
						.then( setChat )
						.catch( fail )
						.finally( () => setBusy( false ) );
				} else {
					setBusy( false );
				}
			} )
			.catch( ( failure ) => {
				// Il messaggio non arrivato torna nel campo, se nel frattempo è vuoto, con i suoi file.
				setText( ( current ) => current || data.message || '' );
				setFiles( ( current ) =>
					current.length ? current : attached
				);
				fail( failure );
				setBusy( false );
			} );
	};

	// Riprova: prima la conversazione com'è sul server, che può aver finito il passo di cui si è persa la risposta; se
	// ora aspetta una conferma, il passo dopo la annullerebbe.
	const retry = () => {
		setBusy( true );
		setError( null );
		field.current.focus();
		apiFetch( { path: `/barrio/v1/agents/chats/${ chat.id }` } )
			.then( ( current ) => {
				setChat( current );
				if ( 'model' === current.next ) {
					step( current.id );
				} else {
					setBusy( false );
				}
			} )
			.catch( ( failure ) => {
				fail( failure );
				setBusy( false );
			} );
	};

	const toggle = ( position ) =>
		setSkip( ( current ) =>
			current.includes( position )
				? current.filter( ( other ) => other !== position )
				: [ ...current, position ]
		);

	// Con wait un'attesa già passata, come in un'altra scheda, è rifiutata. Il focus al campo del messaggio: i pulsanti
	// appena usati si spengono o spariscono, e da tastiera si ripartirebbe dall'inizio della pagina.
	const answer = ( confirm ) => {
		step( chat.id, {
			confirm,
			wait: chat.wait,
			...( confirm && skip.length ? { skip } : {} ),
		} );
		field.current.focus();
	};

	const newChat = () => {
		setChat( NEW_CHAT );
		setError( null );
		chatUrl( null );
		field.current.focus();
	};

	const remove = () => {
		if (
			// eslint-disable-next-line no-alert -- conferma prima di un'azione che non si annulla.
			window.confirm(
				__(
					'Delete this conversation? What the AI changed on the site stays.',
					'barrio-suite'
				)
			)
		) {
			apiFetch( {
				path: `/barrio/v1/agents/chats/${ chat.id }`,
				method: 'DELETE',
			} )
				.then( () => {
					newChat();
					list();
				} )
				.catch( fail );
		}
	};

	// La funzione i del messaggio index, annullata: niente più link all'editor. Anche se era già annullata dal registro.
	// Il bottone sparisce: chi era su di lui torna al campo, non all'inizio della pagina.
	const undo = ( index, i, button ) => {
		const undone = () => {
			if ( button === button.ownerDocument.activeElement ) {
				field.current.focus();
			}
			setChat( ( current ) => ( {
				...current,
				messages: current.messages.map( ( message, m ) =>
					m === index
						? {
								...message,
								calls: message.calls.map( ( call, c ) =>
									c === i ? { ...call, undone: true } : call
								),
							}
						: message
				),
			} ) );
		};
		undoChange( chat.messages[ index ].calls[ i ].undo )
			.then( undone )
			.catch( ( failure ) => {
				if ( 'barrio_agents_undone' === failure?.code ) {
					undone();
				}
				if ( failure ) {
					fail( failure );
				}
			} );
	};

	// Tutti i file di un messaggio partono in una richiesta: insieme stanno nel limite di PHP.
	const attach = ( added ) => {
		const next = [ ...files, ...added ];
		if ( next.reduce( ( sum, file ) => sum + file.size, 0 ) > max ) {
			setError(
				sprintf(
					/* translators: %s: the largest size allowed, like 64 MB. */
					__(
						'The files of a message can weigh %s in all.',
						'barrio-suite'
					),
					`${ Math.floor( max / 1048576 ) } MB`
				)
			);
		} else {
			setError( null );
			setFiles( next );
		}
	};

	// Il trascinamento e l'incolla valgono solo per i file, e solo per chi può allegarli. Un testo copiato da un foglio
	// di calcolo porta con sé anche un'immagine: lì si incolla il testo.
	const drop = max
		? {
				onPaste: ( event ) => {
					const { files: pasted, types } = event.clipboardData;
					if ( pasted.length && ! types.includes( 'text/plain' ) ) {
						event.preventDefault();
						attach( [ ...pasted ] );
					}
				},
				onDragOver: ( event ) => {
					if ( event.dataTransfer.types.includes( 'Files' ) ) {
						event.preventDefault();
						setDragging( true );
					}
				},
				onDragLeave: () => setDragging( false ),
				onDrop: ( event ) => {
					if ( event.dataTransfer.files.length ) {
						event.preventDefault();
						setDragging( false );
						attach( [ ...event.dataTransfer.files ] );
					}
				},
			}
		: {};

	const ready = !! text.trim() && ! busy && agentsData.chat.ai;
	const send = ( event ) => {
		event.preventDefault();
		if ( ready ) {
			setText( '' );
			setFiles( [] );
			// Un sì scritto conferma come il pulsante: le caselle tolte valgono anche per lui, con la loro attesa.
			step(
				chat.id,
				{
					message: text.trim(),
					...( skip.length ? { skip, wait: chat.wait } : {} ),
				},
				files
			);
			field.current.focus();
		}
	};
	// Una scelta toccata parte come messaggio; si può anche scrivere un'altra risposta nel campo. Si tocca solo
	// nell'ultima domanda: a una passata si è già risposto.
	const choosable =
		! busy && agentsData.chat.ai ? chat.messages.length - 1 : -1;
	const choose = ( choice ) => {
		step( chat.id, { message: choice } );
		field.current.focus();
	};

	// Un passo fallito, o interrotto lasciando la pagina: il modello deve ancora rispondere.
	const stalled = ! busy && 'model' === chat.next;
	const notice =
		error || stalled
			? {
					status: error ? 'error' : 'info',
					message:
						error ??
						__( 'The AI has not answered yet.', 'barrio-suite' ),
					action: stalled && (
						<button
							type="button"
							className="barrio-button"
							onClick={ retry }
						>
							<Icon name="update" />
							<span className="barrio-button__text">
								{ __( 'Try again', 'barrio-suite' ) }
							</span>
						</button>
					),
				}
			: null;

	return (
		<div className="barrio-stack">
			{ ! agentsData.chat.ai && (
				<Notice
					notice={ {
						status: 'info',
						message: __(
							'To use the chat, set up Google AI in Barrio → Settings.',
							'barrio-suite'
						),
					} }
				/>
			) }
			{ agentsData.chat.ai && ! groups.length && (
				<Notice
					notice={ {
						status: 'info',
						message: agentsData.manage
							? __(
									'The chat has no tools you can use, so the AI can only talk: turn them on in the Tools card.',
									'barrio-suite'
								)
							: __(
									'The chat has no tools you can use, so the AI can only talk: ask who manages the AI agents.',
									'barrio-suite'
								),
						action: agentsData.manage && (
							<a
								className="barrio-button"
								href="?page=barrio-agents"
							>
								<Icon name="admin-tools" />
								<span className="barrio-button__text">
									{ __( 'Tools', 'barrio-suite' ) }
								</span>
							</a>
						),
					} }
				/>
			) }
			<WhatsappChat onError={ fail } />
			<Card
				className="barrio-wide"
				icon="format-chat"
				title={ __( 'Chat', 'barrio-suite' ) }
				description={ __(
					'Gemini, on Vertex AI, reads and changes the site with your permissions and with the tools turned on for the chat, and asks you before it changes or removes something or puts it online; every change has its Undo. Your messages and what the tools read go to Google. Your conversations are saved, only you can see them, and they are deleted 90 days after the last message.',
					'barrio-suite'
				) }
				actions={
					<>
						<RemoveButton
							label={ __(
								'Delete conversation',
								'barrio-suite'
							) }
							disabled={ busy || ! chat.id }
							onClick={ remove }
						/>
						<div className="barrio-split">
							<button
								type="button"
								className="barrio-button"
								disabled={ busy || ! chat.id }
								onClick={ newChat }
							>
								<Icon name="plus-alt2" />
								<span className="barrio-button__text">
									{ __( 'New chat', 'barrio-suite' ) }
								</span>
							</button>
							<Menu
								label={ __( 'Conversations', 'barrio-suite' ) }
								icon="arrow-down-alt2"
								items={
									chats?.length
										? chats.map( ( item ) => ( {
												label: item.title,
												group: item.day,
												disabled:
													busy || item.id === chat.id,
												onClick: () => open( item.id ),
											} ) )
										: [
												{
													label: __(
														'No conversations yet.',
														'barrio-suite'
													),
													disabled: true,
												},
											]
								}
							/>
						</div>
					</>
				}
			>
				{ ( chat.messages.length > 0 || busy ) && (
					<div
						ref={ log }
						className="barrio-chat"
						role="log"
						aria-label={ __( 'Conversation', 'barrio-suite' ) }
						// Scorre: senza il focus da tastiera si leggerebbero solo gli ultimi messaggi.
						tabIndex="0"
					>
						{ chat.messages.map( ( message, index ) => (
							<Fragment key={ index }>
								{ message.calls && (
									<ul className="barrio-chat__calls">
										{ message.calls.map( ( call, i ) => (
											<li key={ i }>
												<Badge
													status={
														call.undone
															? 'undone'
															: call.status
													}
												/>
												{ call.label }
												{ call.link &&
													! call.undone && (
														<a
															href={ call.link }
															aria-label={ sprintf(
																/* translators: %s: what the AI did, such as "Update a content: Home". */
																__(
																	'Edit: %s',
																	'barrio-suite'
																),
																call.label
															) }
														>
															{ __(
																'Edit',
																'barrio-suite'
															) }
														</a>
													) }
												{ call.undo &&
													! call.undone && (
														<button
															type="button"
															className="button-link"
															aria-label={ sprintf(
																/* translators: %s: what the AI did, such as "Update a content: Home". */
																__(
																	'Undo: %s',
																	'barrio-suite'
																),
																call.label
															) }
															onClick={ (
																event
															) =>
																undo(
																	index,
																	i,
																	event.currentTarget
																)
															}
														>
															{ __(
																'Undo',
																'barrio-suite'
															) }
														</button>
													) }
												{ call.message &&
													'cancelled' !==
														call.status && (
														<small>
															{ call.message }
														</small>
													) }
											</li>
										) ) }
									</ul>
								) }
								{ message.chats && (
									<ul className="barrio-chat__calls">
										<li>
											<Badge status="ok" />
											{ __(
												'Searched the conversations:',
												'barrio-suite'
											) }
											{ /* Quelle di WhatsApp la pagina non le apre. */ }
											{ message.chats.map( ( found ) =>
												'whatsapp' === found.channel ? (
													<span key={ found.id }>
														{ found.title }{ ' ' }
														<span className="barrio-badge">
															{
																LOG_CHANNELS.whatsapp
															}
														</span>
													</span>
												) : (
													<a
														key={ found.id }
														href={ chatLink(
															found.id
														) }
													>
														{ found.title }
													</a>
												)
											) }
										</li>
									</ul>
								) }
								{ message.images && (
									<ul className="barrio-chat__images">
										{ message.images.map( ( image ) => (
											<li key={ image.id }>
												<a
													href={ image.url }
													target="_blank"
													rel="noreferrer"
												>
													<img
														src={ image.thumb }
														alt={
															image.alt ||
															image.title
														}
													/>
												</a>
											</li>
										) ) }
									</ul>
								) }
								{ message.sources && (
									<p className="barrio-chat__sources">
										{ __(
											'Sources of the web search:',
											'barrio-suite'
										) }
										{ message.sources.map(
											( source, i ) => (
												<a
													key={ i }
													href={ source.url }
													target="_blank"
													rel="noreferrer"
												>
													{ source.title }
												</a>
											)
										) }
									</p>
								) }
								{ message.role && (
									<>
										<p
											className={ `barrio-chat__message is-${ message.role }` }
										>
											<span className="screen-reader-text">
												{ 'user' === message.role
													? _x(
															'You:',
															'before a message of the chat',
															'barrio-suite'
														)
													: _x(
															'AI:',
															'before a message of the chat',
															'barrio-suite'
														) }{ ' ' }
											</span>
											{ 'user' === message.role
												? message.text
												: links(
														message.text,
														window.location.origin
													).map( ( part, i ) =>
														part.href ? (
															<a
																key={ i }
																href={
																	part.href
																}
															>
																{ part.href }
															</a>
														) : (
															part
														)
													) }
										</p>
										{ message.choices && (
											<div
												className="barrio-chat__choices"
												role="group"
												aria-label={ message.text }
											>
												{ message.choices.map(
													( choice ) => (
														<button
															key={ choice }
															type="button"
															className="barrio-button"
															disabled={
																index !==
																choosable
															}
															onClick={ () =>
																choose( choice )
															}
														>
															<span className="barrio-button__text">
																{ choice }
															</span>
														</button>
													)
												) }
											</div>
										) }
									</>
								) }
							</Fragment>
						) ) }
						{ busy && (
							<div className="barrio-chat__wait">
								<Loading />
								<span className="screen-reader-text">
									{ opening.current
										? __(
												'Loading the conversation…',
												'barrio-suite'
											)
										: __(
												'The AI is answering…',
												'barrio-suite'
											) }
								</span>
								{ 'model' === chat.next && ! stopping && (
									<button
										type="button"
										className="button-link"
										onClick={ () => {
											stop.current = true;
											setStopping( true );
											field.current.focus();
										} }
									>
										{ __( 'Stop', 'barrio-suite' ) }
									</button>
								) }
							</div>
						) }
					</div>
				) }
				{ examples.length > 0 && ! chat.messages.length && ! busy && (
					<div className="barrio-chat__examples">
						<p
							className="barrio-field__help"
							id={ `${ id }-examples` }
						>
							{ __(
								'You can ask, for example:',
								'barrio-suite'
							) }
						</p>
						<ul aria-labelledby={ `${ id }-examples` }>
							{ examples.map( ( group ) => (
								<li key={ group }>
									<button
										type="button"
										className="button-link"
										onClick={ () => {
											setText( EXAMPLES[ group ] );
											field.current.focus();
										} }
									>
										{ EXAMPLES[ group ] }
									</button>
								</li>
							) ) }
						</ul>
					</div>
				) }
				{ chat.confirm.length > 0 && (
					<div className="barrio-chat__confirm">
						<p>{ ASKS }</p>
						{ chat.confirm.map( ( call, index ) => (
							<Fragment key={ index }>
								{ chat.confirm.length > 1 ? (
									<div className="barrio-choice">
										<input
											type="checkbox"
											id={ `${ id }-call-${ call.call }` }
											checked={
												! skip.includes( call.call )
											}
											disabled={ busy }
											onChange={ () =>
												toggle( call.call )
											}
										/>
										<label
											htmlFor={ `${ id }-call-${ call.call }` }
										>
											<strong>{ call.label }</strong>
										</label>
									</div>
								) : (
									<strong>{ call.label }</strong>
								) }
								{ call.lines.length > 0 && (
									// Scorre: senza il focus da tastiera se ne leggono solo le prime righe.
									<div
										className="barrio-chat__changes"
										tabIndex="0"
										role="region"
										aria-label={ call.label }
									>
										<dl className="barrio-dl">
											{ call.lines.map( ( line, i ) => (
												<Fragment key={ i }>
													<dt>{ line.label }</dt>
													<dd>{ line.value }</dd>
												</Fragment>
											) ) }
										</dl>
									</div>
								) }
							</Fragment>
						) ) }
						<Buttons>
							<CancelButton
								disabled={ busy }
								onClick={ () => answer( false ) }
							/>
							<button
								type="button"
								className="barrio-button is-primary"
								disabled={
									busy || skip.length === chat.confirm.length
								}
								onClick={ () => answer( true ) }
							>
								<Icon name="yes" />
								<span className="barrio-button__text">
									{ __( 'Confirm', 'barrio-suite' ) }
								</span>
							</button>
						</Buttons>
						<p className="barrio-field__help">
							{ __(
								'You can also write yes, or what to change instead.',
								'barrio-suite'
							) }
						</p>
					</div>
				) }
				<Notice notice={ notice } />
				<form
					ref={ end }
					className="barrio-chat__form"
					onSubmit={ send }
				>
					<textarea
						ref={ field }
						className={ `barrio-input${
							dragging ? ' is-dragging' : ''
						}` }
						rows="3"
						aria-label={ __( 'Message', 'barrio-suite' ) }
						aria-describedby={ `${ id }-help` }
						placeholder={ __( 'Message', 'barrio-suite' ) }
						value={ text }
						onChange={ ( event ) => setText( event.target.value ) }
						onKeyDown={ ( event ) => {
							if (
								'Enter' === event.key &&
								! event.shiftKey &&
								! event.nativeEvent.isComposing
							) {
								event.preventDefault();
								event.currentTarget.form.requestSubmit();
							}
						} }
						{ ...drop }
					/>
					{ files.length > 0 && (
						<ul
							className="barrio-chat__files"
							aria-label={ __(
								'Attached files',
								'barrio-suite'
							) }
						>
							{ files.map( ( file, index ) => (
								<li key={ index }>
									<Icon name="media-default" />
									<span>{ file.name }</span>
									<RemoveButton
										label={ sprintf(
											/* translators: %s: name of a file. */
											__( 'Remove %s', 'barrio-suite' ),
											file.name
										) }
										onClick={ () =>
											setFiles(
												files.filter(
													( other ) => other !== file
												)
											)
										}
									/>
								</li>
							) ) }
						</ul>
					) }
					<div className="barrio-chat__send">
						<p className="barrio-field__help" id={ `${ id }-help` }>
							{ __(
								'Enter sends, Shift+Enter goes to a new line.',
								'barrio-suite'
							) }
							{ max > 0 &&
								' ' +
									__(
										'Attached files go to the media library, where like every file they have a public address, and Google sees the images and the PDFs.',
										'barrio-suite'
									) }
						</p>
						<Buttons>
							{ max > 0 && (
								<>
									<input
										ref={ picker }
										type="file"
										multiple
										hidden
										onChange={ ( event ) => {
											attach( [ ...event.target.files ] );
											event.target.value = '';
										} }
									/>
									<button
										type="button"
										className="barrio-button"
										disabled={ busy }
										onClick={ () => picker.current.click() }
									>
										<Icon name="paperclip" />
										<span className="barrio-button__text">
											{ __(
												'Attach files',
												'barrio-suite'
											) }
										</span>
									</button>
								</>
							) }
							<button
								type="submit"
								className="barrio-button is-primary"
								disabled={ ! ready }
							>
								<Icon name="arrow-right-alt" />
								<span className="barrio-button__text">
									{ __( 'Send', 'barrio-suite' ) }
								</span>
							</button>
						</Buttons>
					</div>
				</form>
			</Card>
		</div>
	);
}

// Il registro: ricerca, filtri, ordinamento e pagine sul server (GET /agents/log); Annulla su ogni scrittura.
export function AgentsLog() {
	const [ query, setQuery ] = useState( INITIAL );
	const [ data, setData ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	// Cambia dopo un annullamento: ricarica la pagina della tabella.
	const [ reload, setReload ] = useState( 0 );

	const fail = ( error ) =>
		setNotice( { status: 'error', message: errorMessage( error ) } );

	useEffect( () => {
		let current = true;
		// Mentre si scrive nella ricerca parte una sola richiesta.
		const timer = setTimeout(
			() =>
				apiFetch( {
					path: `/barrio/v1/agents/log?${ new URLSearchParams(
						params( query )
					) }`,
				} )
					.then( ( result ) => current && setData( result ) )
					.catch( fail ),
			250
		);
		return () => {
			current = false;
			clearTimeout( timer );
		};
	}, [ query, reload ] );

	if ( ! data ) {
		return notice ? <Notice notice={ notice } /> : <Loading />;
	}

	const undo = ( row ) =>
		undoChange( row.id )
			.then( () => {
				setReload( ( n ) => n + 1 );
				setNotice( {
					status: 'success',
					message: __( 'The change is undone.', 'barrio-suite' ),
				} );
			} )
			// Anche fallita, una parte può essere annullata: si ricarica.
			.catch( ( error ) => {
				if ( error ) {
					setReload( ( n ) => n + 1 );
					fail( error );
				}
			} );

	const all = Object.values( data.counts ).reduce( ( a, b ) => a + b, 0 );
	const choices = ( list ) => [
		{ value: '', label: __( 'All', 'barrio-suite' ) },
		...list.map( ( { value, label } ) => ( {
			value: String( value ),
			label,
		} ) ),
	];

	const columns = [
		{
			key: 'date',
			label: __( 'Date', 'barrio-suite' ),
			sort: 'created_at',
		},
		{
			key: 'user',
			label: __( 'User', 'barrio-suite' ),
			sort: 'user',
			hideable: true,
			render: ( row ) => row.user || '—',
		},
		{
			key: 'channel',
			label: __( 'Channel', 'barrio-suite' ),
			sort: 'channel',
			hideable: true,
			render: ( row ) => LOG_CHANNELS[ row.channel ],
		},
		{
			key: 'summary',
			label: __( 'Action', 'barrio-suite' ),
			sort: 'summary',
			className: 'is-truncate',
		},
		{
			key: 'status',
			label: __( 'Result', 'barrio-suite' ),
			sort: 'status',
			render: ( row ) => (
				<Badge status={ row.undone ? 'undone' : row.status } />
			),
		},
		{
			key: 'object',
			label: __( 'Object', 'barrio-suite' ),
			sort: 'object',
			className: 'is-truncate',
			hideable: true,
			render: ( row ) => {
				if ( ! row.object ) {
					return '—';
				}
				return row.edit ? (
					<a href={ row.edit }>{ row.object }</a>
				) : (
					row.object
				);
			},
		},
		{
			key: 'actions',
			label: (
				<span className="screen-reader-text">
					{ __( 'Actions', 'barrio-suite' ) }
				</span>
			),
			className: 'is-narrow is-end',
			render: ( row ) => {
				const items = [
					row.undo && {
						label: __( 'Undo', 'barrio-suite' ),
						icon: 'undo',
						onClick: () => undo( row ),
					},
					row.edit && {
						label: __( 'Edit', 'barrio-suite' ),
						icon: 'edit',
						href: row.edit,
					},
					row.revisions && {
						label: __( 'Revisions', 'barrio-suite' ),
						icon: 'backup',
						href: row.revisions,
					},
				].filter( Boolean );
				const label = sprintf(
					/* translators: %s: what an AI agent did, such as "Update a content". */
					__( 'Actions for %s', 'barrio-suite' ),
					row.summary
				);
				// Senza azioni il menu resta, spento: le righe restano alte uguali.
				return items.length ? (
					<Menu label={ label } items={ items } />
				) : (
					<button
						type="button"
						className="barrio-icon-button"
						aria-label={ label }
						disabled
					>
						<Icon name="ellipsis" />
					</button>
				);
			},
		},
	];

	return (
		<div className="barrio-stack">
			<Notice notice={ notice } onClose={ () => setNotice( null ) } />
			<Table
				columns={ columns }
				rows={ data.rows }
				total={ data.total }
				query={ query }
				initial={ INITIAL }
				onQuery={ setQuery }
				title={ __( 'Log', 'barrio-suite' ) }
				search={ __( 'Search the log', 'barrio-suite' ) }
				empty={ __( 'No calls found.', 'barrio-suite' ) }
				filters={ [
					{
						key: 'status',
						label: __( 'Result', 'barrio-suite' ),
						options: [
							{
								value: '',
								label: __( 'All', 'barrio-suite' ),
								count: all,
							},
							...Object.entries( STATUSES ).map(
								( [ value, [ label ] ] ) => ( {
									value,
									label,
									count: data.counts[ value ],
								} )
							),
						],
					},
					{
						key: 'user',
						label: __( 'User', 'barrio-suite' ),
						options: choices( data.users ),
					},
					{
						key: 'channel',
						label: __( 'Channel', 'barrio-suite' ),
						options: choices(
							Object.entries( LOG_CHANNELS ).map(
								( [ value, label ] ) => ( {
									value,
									label,
								} )
							)
						),
					},
					{
						key: 'ability',
						label: __( 'Tool', 'barrio-suite' ),
						options: choices( data.abilities ),
					},
				] }
			/>
		</div>
	);
}

// Nella Bacheca: il server (a chi ha solo la chat, la chat), i gruppi accesi e l'ultima chiamata. Il registro è una
// scheda della pagina.
export function AgentsCard() {
	if ( ! agentsData ) {
		return null;
	}
	return (
		<ModuleCard
			module={ AGENTS }
			stats={ [
				agentsData.manage
					? [
							__( 'Server', 'barrio-suite' ),
							mcp?.adapter
								? __( 'Ready', 'barrio-suite' )
								: __( 'To install', 'barrio-suite' ),
						]
					: [
							__( 'Chat', 'barrio-suite' ),
							agentsData.chat.ai
								? __( 'Ready', 'barrio-suite' )
								: __( 'To set up', 'barrio-suite' ),
						],
				[
					__( 'Groups on', 'barrio-suite' ),
					sprintf(
						/* translators: 1: tool groups turned on; 2: all the tool groups. */
						__( '%1$d of %2$d', 'barrio-suite' ),
						agentsData.on,
						agentsData.groups
					),
				],
				[
					__( 'Last activity', 'barrio-suite' ),
					agentsData.last || '—',
				],
			] }
			actions={ [
				[ AGENTS.title, '?page=barrio-agents', AGENTS.icon ],
				canManageOptions && [
					__( 'Settings', 'barrio-suite' ),
					'?page=barrio-agents&tab=settings',
					'admin-generic',
				],
			].filter( Boolean ) }
		/>
	);
}
