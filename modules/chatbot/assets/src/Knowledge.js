// La scheda Conoscenza di Barrio → AI → Chatbot: le fonti (contenuti del sito, documenti, documenti collegati, testi)
// con GET /chatbot/sources, documenti e testi in una modale, e sotto i tipi di contenuto, Orari, Dati aziendali,
// documenti collegati e campi di ACF, che si salvano subito come Accendi e Spegni delle fonti.
import apiFetch from '@wordpress/api-fetch';
import { getSettings, gmdateI18n } from '@wordpress/date';
import { useEffect, useId, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import {
	initialQuery,
	localQuery,
} from '../../../../assets/src/admin/query.js';
import {
	AI_SETUP,
	AllNone,
	Buttons,
	CancelButton,
	Card,
	Details,
	Dialog,
	Fixed,
	Group,
	Icon,
	Lang,
	Loading,
	Menu,
	Notice,
	RowActions,
	SaveButton,
	Select,
	Table,
	Text,
	Toggle,
	discard,
	errorMessage,
	langOption,
	useUnsavedWarning,
} from '../../../../assets/src/admin/ui.js';

const PATH = '/barrio/v1/chatbot/sources';
// chatbotAcf: l'estensione ACF, con ACF attivo.
const { languages, contentTypes, chatbotAcf } = window.barrioAdmin;
const others = languages.slice( 1 );

const TYPES = {
	post: __( 'Contents of the site', 'barrio-suite' ),
	file: __( 'Documents', 'barrio-suite' ),
	link: __( 'Linked documents', 'barrio-suite' ),
	text: __( 'Texts', 'barrio-suite' ),
};

// Oltre, la ricerca di ogni domanda dura secondi (SourceRepository::closest()).
const MANY_PIECES = 20000;

// Fino a tante fonti l'elenco si ricarica a ogni passo dell'indicizzazione; oltre, che pesa di più, una volta al minuto.
const FEW_SOURCES = 500;

const number = ( value ) =>
	value.toLocaleString( document.documentElement.lang || undefined );

// Lo stato di una riga: spenta, poi quello dell'indicizzazione (Knowledge::row()).
const STATUS = {
	on: [ __( 'On', 'barrio-suite' ), 'is-success' ],
	pending: [ __( 'To index', 'barrio-suite' ), 'is-warning' ],
	// Indicizzata senza pezzi: il chatbot non la trova. Non è un errore: una pagina di soli orari, che vanno già con
	// ogni domanda, o di campi che the_content non dà.
	empty: [ __( 'No text', 'barrio-suite' ), '' ],
	error: [ __( 'Error', 'barrio-suite' ), 'is-error' ],
	off: [ __( 'Off', 'barrio-suite' ), '' ],
};

const stateOf = ( row ) => {
	if ( ! row.is_enabled ) {
		return 'off';
	}
	if ( 'ready' !== row.status ) {
		return row.status;
	}
	return row.chunks ? 'on' : 'empty';
};

const typeLabel = ( row ) =>
	'post' === row.type
		? ( contentTypes.post_types.find(
				( type ) => type.name === row.post_type
			)?.label ?? row.post_type )
		: TYPES[ row.type ];

// updated_at è nell'ora del sito, come i campi datetime-local: niente fuso del browser.
const dateText = ( local ) =>
	gmdateI18n( getSettings().formats.datetimeAbbreviated, `${ local }:00Z` );

const ACCEPT = '.pdf,.docx,.txt,.md,.jpg,.jpeg,.png,.webp';

/**
 * Un testo nuovo o da modificare, un documento da caricare (type file senza id) o da modificare: il suo testo estratto
 * e il suo Contesto. Di un documento collegato solo il Contesto, con il file e i contenuti che lo linkano. Si salva
 * dalla modale.
 *
 * @param {Object}     props
 * @param {Object}     props.source  { type, title? } di uno nuovo, o la riga della tabella.
 * @param {number}     props.upload  Il peso massimo di un documento, in byte.
 * @param {() => void} props.onSaved
 * @param {() => void} props.onClose
 */
function SourceDialog( { source, upload, onSaved, onClose } ) {
	const isNew = ! source.id;
	const [ initial, setInitial ] = useState(
		isNew
			? { title: source.title ?? '', content: '', context: '', lang: '' }
			: null
	);
	const [ draft, setDraft ] = useState( initial );
	const [ file, setFile ] = useState( null );
	const [ linked, setLinked ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	const input = useRef();
	// Il Salva sta nel piede della modale, fuori dal form: lo invia con l'attributo form.
	const form = useId();
	const isLink = 'link' === source.type;
	const isFile = 'file' === source.type || isLink;
	const uploading = isFile && isNew;
	const size = `${ Math.floor( upload / 1048576 ) } MB`;

	useEffect( () => {
		if ( ! isNew ) {
			apiFetch( { path: `${ PATH }/${ source.id }` } )
				.then( ( loaded ) => {
					const next = {
						title: loaded.title,
						content: loaded.content,
						context: loaded.context ?? '',
						lang: loaded.lang ?? '',
					};
					setInitial( next );
					setDraft( next );
					setLinked( loaded );
				} )
				.catch( ( error ) =>
					setNotice( {
						status: 'error',
						message: errorMessage( error ),
					} )
				);
		}
	}, [ isNew, source.id ] );

	const close = () =>
		discard(
			!! file || JSON.stringify( draft ) !== JSON.stringify( initial )
		) && onClose();
	const set = ( key ) => ( value ) =>
		setDraft( ( now ) => ( { ...now, [ key ]: value } ) );
	// Testo e Contesto di un documento che Google sta ancora leggendo non si mandano: il server li completa.
	const extracting =
		! uploading &&
		isFile &&
		( null === draft?.content || null !== source.page );
	useUnsavedWarning(
		busy || !! file || JSON.stringify( draft ) !== JSON.stringify( initial )
	);

	const save = ( event ) => {
		event.preventDefault();
		setBusy( true );
		setNotice( null );
		let request;
		if ( uploading ) {
			const body = new window.FormData();
			body.append( 'file', file );
			body.append( 'title', draft.title.trim() );
			if ( draft.lang ) {
				body.append( 'lang', draft.lang );
			}
			request = { path: PATH, method: 'POST', body };
		} else if ( isLink ) {
			request = {
				path: `${ PATH }/${ source.id }`,
				method: 'PUT',
				data: extracting ? {} : { context: draft.context },
			};
		} else {
			const { content, context, ...data } = draft;
			request = {
				path: isNew ? PATH : `${ PATH }/${ source.id }`,
				method: isNew ? 'POST' : 'PUT',
				data: {
					...data,
					...( ! extracting && { content, context } ),
					lang: draft.lang || null,
				},
			};
		}
		apiFetch( request )
			.then( onSaved )
			.catch( ( error ) => {
				setNotice( {
					status: 'error',
					message: errorMessage( error ),
				} );
				setBusy( false );
			} );
	};

	let title = __( 'Edit text', 'barrio-suite' );
	if ( uploading ) {
		title = __( 'Add document', 'barrio-suite' );
	} else if ( isFile ) {
		title = __( 'Edit document', 'barrio-suite' );
	} else if ( isNew ) {
		title = __( 'Add text', 'barrio-suite' );
	}

	return (
		<Dialog
			size="large"
			title={ title }
			onRequestClose={ close }
			footer={
				<>
					<CancelButton onClick={ close } />
					<SaveButton
						type="submit"
						form={ form }
						busy={ busy }
						disabled={ ! draft || ( uploading && ! file ) }
					/>
				</>
			}
		>
			<form id={ form } className="barrio-stack" onSubmit={ save }>
				<Notice notice={ notice } />
				{ ! uploading && source.error && (
					<Notice
						notice={ { status: 'error', message: source.error } }
					/>
				) }
				{ extracting && ! source.error && (
					<Notice
						notice={ {
							status: 'info',
							message: sprintf(
								/* translators: %d: page of the document. */
								__(
									'Google AI is reading the document, from page %d: close and open it again when it is done to read its text and context.',
									'barrio-suite'
								),
								source.page
							),
						} }
					/>
				) }
				{ ! draft && ! notice && <Loading /> }
				{ uploading && (
					<>
						<input
							ref={ input }
							type="file"
							accept={ ACCEPT }
							hidden
							onChange={ ( event ) => {
								const chosen = event.target.files[ 0 ] ?? null;
								event.target.value = '';
								// Oltre post_max_size PHP scarta la richiesta intera: si dice prima.
								if ( chosen?.size > upload ) {
									setNotice( {
										status: 'error',
										message: sprintf(
											/* translators: %s: maximum size, for example "5 MB". */
											__(
												'The file is too large. Maximum size: %s.',
												'barrio-suite'
											),
											size
										),
									} );
								} else {
									setNotice( null );
									setFile( chosen );
								}
							} }
						/>
						<div className="barrio-field">
							<span className="barrio-field__label">
								{ __( 'File', 'barrio-suite' ) }
							</span>
							<div className="barrio-field__control">
								<Buttons>
									<button
										type="button"
										className="barrio-button"
										onClick={ () => input.current.click() }
									>
										<Icon name="media-document" />
										<span className="barrio-button__text">
											{ file?.name ??
												__(
													'Choose file',
													'barrio-suite'
												) }
										</span>
									</button>
								</Buttons>
								<p className="barrio-field__help">
									{ sprintf(
										/* translators: %s: maximum size, for example "20 MB". */
										__(
											'PDF, DOCX, TXT, MD or an image (JPG, PNG, WebP), up to %s. Google AI reads PDFs and images, scans and photos too, in the background; the file is deleted once it is read.',
											'barrio-suite'
										),
										size
									) }
								</p>
							</div>
						</div>
					</>
				) }
				{ draft && (
					<>
						<Text
							label={ __( 'Title', 'barrio-suite' ) }
							help={
								uploading &&
								__(
									'Empty, the name of the file.',
									'barrio-suite'
								)
							}
							required={ ! uploading }
							readOnly={ isLink }
							maxLength={ 255 }
							value={ draft.title }
							onChange={ set( 'title' ) }
						/>
						{ linked?.url && (
							<Group label={ __( 'File', 'barrio-suite' ) }>
								<Buttons>
									<a
										className="barrio-button"
										href={ linked.url }
										target="_blank"
										rel="noreferrer"
									>
										<Icon name="external" />
										<span className="barrio-button__text">
											{ __(
												'Open the file',
												'barrio-suite'
											) }
										</span>
									</a>
								</Buttons>
							</Group>
						) }
						{ linked?.linked_from?.length > 0 && (
							<Group
								label={ __( 'Linked from', 'barrio-suite' ) }
							>
								<div className="barrio-files">
									{ linked.linked_from.map( ( post ) => (
										<a
											key={ post.id }
											className="barrio-file"
											href={ `post.php?post=${ post.id }&action=edit` }
										>
											<Icon name="edit" />
											<span className="barrio-file__name">
												{ post.title }
											</span>
										</a>
									) ) }
								</div>
							</Group>
						) }
						{ ! uploading && (
							<Text
								multiline
								rows={ 12 }
								label={ __( 'Text', 'barrio-suite' ) }
								help={
									isLink
										? __(
												'As Google AI read it from the file. When the file changes in the Media Library, Google AI reads it again and writes its context again.',
												'barrio-suite'
											)
										: isFile &&
											__(
												'As Google AI read it: correct what it got wrong.',
												'barrio-suite'
											)
								}
								required={ ! extracting && ! isLink }
								disabled={ extracting }
								readOnly={ isLink }
								value={ draft.content ?? '' }
								onChange={ set( 'content' ) }
							/>
						) }
						{ ! uploading && (
							<Text
								multiline
								rows={ 3 }
								maxLength={ 500 }
								label={ __( 'Context', 'barrio-suite' ) }
								help={
									isFile
										? __(
												'Written by Google AI from the whole document: what it is, when and where it applies and for whom. It goes with every piece of the document: check its dates and places.',
												'barrio-suite'
											)
										: __(
												'What it is, when and where it applies and for whom, if it matters. It goes with every piece of the text.',
												'barrio-suite'
											)
								}
								disabled={ extracting }
								value={ draft.context }
								onChange={ set( 'context' ) }
							/>
						) }
						{ others.length > 0 && ! isLink && (
							<Select
								label={ __( 'Language', 'barrio-suite' ) }
								help={ __(
									'The chatbot answers in the language of the visitor, also with what is written in another one.',
									'barrio-suite'
								) }
								value={ draft.lang }
								options={ [
									{
										value: '',
										label: __(
											'All languages',
											'barrio-suite'
										),
									},
									...languages.map( ( lang ) => ( {
										value: lang,
										label: lang.toUpperCase(),
									} ) ),
								] }
								onChange={ set( 'lang' ) }
							/>
						) }
					</>
				) }
			</form>
		</Dialog>
	);
}

// I contenuti del sito che il chatbot legge: Orari e Dati aziendali con ogni domanda, i tipi di contenuto come fonti.
// Finché un salvataggio non torna gli interruttori restano fermi: il successivo partirebbe dai tipi di prima.
function SiteCard( { data, saving, onChange } ) {
	const { settings } = data;
	const types = contentTypes.post_types;
	return (
		<Card
			className="barrio-wide"
			icon="admin-site-alt3"
			title={ __( 'From the site', 'barrio-suite' ) }
			description={ __(
				'Only the published contents without a password. Turn off the ones a plugin keeps for members only: the chatbot does not know it, and would answer everyone with them. Opening hours and company details go with every question, read at that moment.',
				'barrio-suite'
			) }
		>
			<Fixed disabled={ saving }>
				{ data.hours && (
					<Toggle
						label={ __( 'Opening hours', 'barrio-suite' ) }
						checked={ settings.hours }
						onChange={ ( hours ) => onChange( { hours } ) }
					/>
				) }
				{ data.company && (
					<Toggle
						label={ __( 'Company details', 'barrio-suite' ) }
						checked={ settings.company }
						onChange={ ( company ) => onChange( { company } ) }
					/>
				) }
				<Toggle
					label={ __( 'Linked documents', 'barrio-suite' ) }
					help={ __(
						'The PDF, DOCX, TXT and MD files of the Media Library linked in these contents. Google AI reads them, at the cost of an uploaded document. Turned off they leave the knowledge, and turned on again Google AI reads them all again.',
						'barrio-suite'
					) }
					checked={ settings.linked }
					onChange={ ( linked ) => onChange( { linked } ) }
				/>
				{ chatbotAcf && (
					<Toggle
						label={ __( 'ACF fields', 'barrio-suite' ) }
						help={ __(
							'The fields of Advanced Custom Fields of these contents, and with Linked documents on their files too: also the ones the theme does not show, such as internal notes, which the chatbot would tell the visitors.',
							'barrio-suite'
						) }
						checked={ settings.acf }
						onChange={ ( acf ) => onChange( { acf } ) }
					/>
				) }
				<Details
					title={ __( 'Content types', 'barrio-suite' ) }
					actions={
						types.length > 1 && (
							<AllNone
								label={ __( 'Content types', 'barrio-suite' ) }
								onChange={ ( on ) =>
									onChange( {
										post_types: Object.fromEntries(
											types.map( ( { name } ) => [
												name,
												on,
											] )
										),
									} )
								}
							/>
						)
					}
				>
					<div className="barrio-stack">
						{ types.map( ( type ) => (
							<Toggle
								key={ type.name }
								label={ type.label }
								checked={ !! settings.post_types[ type.name ] }
								onChange={ ( on ) =>
									onChange( {
										post_types: {
											...settings.post_types,
											[ type.name ]: on,
										},
									} )
								}
							/>
						) ) }
					</div>
				</Details>
			</Fixed>
		</Card>
	);
}

// Il più recente per primo. type, status e lang '' = tutti.
const INITIAL = {
	...initialQuery( 'updated_at', 'desc' ),
	type: '',
	status: '',
	lang: '',
};

// Aggiungi un testo, dalle Conversazioni e da Prova: &view=knowledge&text=<la domanda senza risposta>.
const asked = () => {
	const params = new URLSearchParams( window.location.search );
	const title = params.get( 'text' );
	if ( null === title ) {
		return null;
	}
	params.delete( 'text' );
	window.history.replaceState( null, '', `?${ params }` );
	return { type: 'text', title };
};

export function ChatbotKnowledge() {
	const [ rows, setRows ] = useState( null );
	const [ progress, setProgress ] = useState( null );
	const [ offline, setOffline ] = useState( null );
	const [ data, setData ] = useState( null );
	const [ query, setQuery ] = useState( INITIAL );
	const [ notice, setNotice ] = useState( null );
	const [ dialog, setDialog ] = useState( asked );
	// Aperta dall'indirizzo, alla chiusura non ha un bottone a cui ridare il fuoco: va ad Aggiungi fonte.
	const fromUrl = useRef( !! dialog );
	useEffect( () => {
		if ( ! dialog && fromUrl.current ) {
			fromUrl.current = false;
			document.querySelector( '.barrio-bar__end .is-primary' )?.focus();
		}
	}, [ dialog ] );
	const [ saving, setSaving ] = useState( false );

	const fail = ( error ) =>
		setNotice( { status: 'error', message: errorMessage( error ) } );
	// Senza return: un effetto non deve restituire la Promise. Vale l'ultima richiesta: una del polling partita prima
	// di un'azione non rimette lo stato di prima.
	const latest = useRef( 0 );
	// Lo stato dell'ultimo elenco caricato, quando, e tra quanto si chiede di nuovo.
	const poll = useRef( { state: '', at: 0, delay: 5000 } );
	const slower = () => Math.min( poll.current.delay * 2, 60000 );
	const stateNow = ( { pending, page } ) => `${ pending }:${ page }`;
	// Un errore di rete non ferma il giro: si riprova, sempre più di rado, e quando passa l'elenco si ricarica.
	const retry = ( error ) => {
		poll.current.delay = slower();
		setOffline( { status: 'error', message: errorMessage( error ) } );
	};
	const load = () => {
		const call = ++latest.current;
		Promise.all(
			[ PATH, `${ PATH }/status` ].map( ( path ) => apiFetch( { path } ) )
		)
			.then( ( [ list, next ] ) => {
				if ( call === latest.current ) {
					poll.current = {
						state: stateNow( next ),
						at: Date.now(),
						delay: 5000,
					};
					setOffline( null );
					setRows( list );
					setProgress( next );
				}
			} )
			.catch( retry );
	};
	useEffect( () => {
		load();
		apiFetch( { path: '/barrio/v1/chatbot' } )
			.then( setData )
			.catch( fail );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps -- una volta, all'apertura.

	// Finché restano fonti da indicizzare si chiede solo lo stato, che fa anche ripartire WP-Cron, e l'elenco si ricarica
	// quando cambia. Se niente avanza, come con Google in errore, sempre più di rado: ogni giro rimanderebbe a Google
	// anche il documento in coda.
	const check = () => {
		const call = latest.current;
		apiFetch( { path: `${ PATH }/status` } )
			.then( ( next ) => {
				if ( call !== latest.current ) {
					return;
				}
				const moved = stateNow( next ) !== poll.current.state;
				if (
					offline ||
					( moved &&
						( ! next.pending ||
							rows.length <= FEW_SOURCES ||
							Date.now() - poll.current.at > 60000 ) )
				) {
					load();
					return;
				}
				poll.current.delay = moved ? 5000 : slower();
				setProgress( next );
			} )
			.catch( retry );
	};
	useEffect( () => {
		if ( progress?.pending || offline ) {
			const timer = setTimeout( check, poll.current.delay );
			return () => clearTimeout( timer );
		}
	}, [ progress, offline ] ); // eslint-disable-line react-hooks/exhaustive-deps -- check legge questi e rows, che cambia con loro.

	if ( ! rows || ! data ) {
		return notice || offline ? (
			<Notice notice={ notice ?? offline } />
		) : (
			<Loading />
		);
	}
	const { pending, waiting } = progress;
	const pieces = rows.reduce(
		( sum, row ) => sum + ( row.is_enabled ? row.chunks : 0 ),
		0
	);

	const act = ( request, message ) => {
		setNotice( null );
		apiFetch( request )
			.then( ( result ) =>
				setNotice( { status: 'success', message: message( result ) } )
			)
			.catch( fail )
			.finally( load );
	};
	const bulk = ( action, ids, message ) =>
		act(
			{ path: `${ PATH }/bulk`, method: 'POST', data: { action, ids } },
			( result ) => message( result.count )
		);
	const turn = ( on, ids ) =>
		bulk( on ? 'enable' : 'disable', ids, ( count ) =>
			on
				? sprintf(
						/* translators: %d: number of sources of the chatbot. */
						_n(
							'%d source turned on.',
							'%d sources turned on.',
							count,
							'barrio-suite'
						),
						count
					)
				: sprintf(
						/* translators: %d: number of sources of the chatbot. */
						_n(
							'%d source turned off.',
							'%d sources turned off.',
							count,
							'barrio-suite'
						),
						count
					)
		);
	const remove = ( ids ) => {
		if (
			// eslint-disable-next-line no-alert -- conferma prima di un'azione che non si annulla.
			window.confirm(
				sprintf(
					/* translators: %d: number of sources of the chatbot. */
					_n(
						'Delete %d source? Contents of the site and linked documents are only turned off from here. It cannot be undone.',
						'Delete %d sources? Contents of the site and linked documents are only turned off from here. It cannot be undone.',
						ids.length,
						'barrio-suite'
					),
					ids.length
				)
			)
		) {
			bulk( 'delete', ids, ( count ) =>
				sprintf(
					/* translators: %d: number of sources of the chatbot. */
					_n(
						'%d source deleted.',
						'%d sources deleted.',
						count,
						'barrio-suite'
					),
					count
				)
			);
		}
	};
	const read = ( row ) => {
		if (
			// eslint-disable-next-line no-alert -- conferma prima di una lettura che si paga.
			window.confirm(
				sprintf(
					/* translators: %s: title of a document. */
					__(
						'Read "%s" again? Google AI reads the file from the first page and writes its context again, at the cost of a new reading.',
						'barrio-suite'
					),
					row.title
				)
			)
		) {
			bulk( 'read', [ row.id ], () =>
				__( 'Google AI reads the document again.', 'barrio-suite' )
			);
		}
	};
	// Tipi di contenuto, Orari e Dati aziendali si salvano subito: cambiano le fonti, come Accendi e Spegni.
	const change = ( settings ) => {
		setNotice( null );
		setSaving( true );
		apiFetch( {
			path: '/barrio/v1/chatbot',
			method: 'PUT',
			data: settings,
		} )
			.then( ( next ) => {
				setData( next );
				setNotice( {
					status: 'success',
					message: __( 'Settings saved.', 'barrio-suite' ),
				} );
			} )
			.catch( fail )
			.finally( () => {
				setSaving( false );
				load();
			} );
	};

	const all = rows.map( ( row ) => ( {
		...row,
		state: stateOf( row ),
		kind: typeLabel( row ),
		// Per ordinare: gli stati nell'ordine di STATUS, la lingua con quelle di tutte le lingue per ultime.
		order: Object.keys( STATUS ).indexOf( stateOf( row ) ),
		language: row.lang ?? '~',
	} ) );
	const inType = all.filter(
		( row ) => ! query.type || row.type === query.type
	);
	// Una fonte di tutte le lingue vale anche in quella scelta.
	const inLanguage = ( lang ) =>
		inType.filter( ( row ) => ! row.lang || row.lang === lang );
	const inLang = query.lang ? inLanguage( query.lang ) : inType;
	const { rows: shown, total } = localQuery(
		inLang.filter(
			( row ) => ! query.status || row.state === query.status
		),
		query,
		[ 'title', 'kind' ]
	);
	const edit = ( row ) =>
		'post' === row.type
			? { href: `post.php?post=${ row.post_id }&action=edit` }
			: { onClick: () => setDialog( row ) };

	const columns = [
		{
			key: 'title',
			label: __( 'Title', 'barrio-suite' ),
			sort: 'title',
			className: 'is-truncate',
			render: ( row ) =>
				'post' === row.type ? (
					<a className="barrio-table__title" { ...edit( row ) }>
						{ row.title }
					</a>
				) : (
					<button
						type="button"
						className="barrio-table__title"
						{ ...edit( row ) }
					>
						{ row.title }
					</button>
				),
		},
		{
			key: 'kind',
			label: __( 'Type', 'barrio-suite' ),
			sort: 'kind',
			hideable: true,
		},
		{
			key: 'state',
			label: __( 'Status', 'barrio-suite' ),
			sort: 'order',
			render: ( row ) => (
				<span
					className={ `barrio-badge ${ STATUS[ row.state ][ 1 ] }` }
					title={ row.error ?? undefined }
				>
					{ 'pending' === row.state && row.page > 1
						? sprintf(
								/* translators: %d: page of a document that Google AI is reading. */
								__( 'Reading, page %d', 'barrio-suite' ),
								row.page
							)
						: STATUS[ row.state ][ 0 ] }
					{ row.error && (
						<span className="screen-reader-text">
							{ `: ${ row.error }` }
						</span>
					) }
				</span>
			),
		},
		others.length > 0 && {
			key: 'lang',
			label: __( 'Language', 'barrio-suite' ),
			sort: 'language',
			hideable: true,
			render: ( row ) =>
				row.lang ? (
					<Lang code={ row.lang } />
				) : (
					__( 'All languages', 'barrio-suite' )
				),
		},
		{
			key: 'updated_at',
			label: __( 'Last change', 'barrio-suite' ),
			sort: 'updated_at',
			hideable: true,
			render: ( row ) => dateText( row.updated_at ),
		},
		{
			key: 'actions',
			label: (
				<span className="screen-reader-text">
					{ __( 'Actions', 'barrio-suite' ) }
				</span>
			),
			className: 'is-narrow is-end',
			render: ( row ) => (
				<RowActions
					label={ sprintf(
						/* translators: %s: name of the row: a form, a page, a post or a term. */
						__( 'Actions for "%s"', 'barrio-suite' ),
						row.title
					) }
					name={ row.title }
					main={
						row.is_enabled
							? {
									label: __( 'Turn off', 'barrio-suite' ),
									icon: 'hidden',
									onClick: () => turn( false, [ row.id ] ),
								}
							: {
									label: __( 'Turn on', 'barrio-suite' ),
									icon: 'visibility',
									onClick: () => turn( true, [ row.id ] ),
								}
					}
					items={ [
						{
							label: __( 'Edit', 'barrio-suite' ),
							icon: 'edit',
							...edit( row ),
						},
						'link' === row.type && {
							label: __( 'Read again', 'barrio-suite' ),
							icon: 'update',
							onClick: () => read( row ),
						},
						[ 'file', 'text' ].includes( row.type ) && {
							label: __( 'Delete', 'barrio-suite' ),
							icon: 'trash',
							danger: true,
							onClick: () => remove( [ row.id ] ),
						},
					] }
				/>
			),
		},
	];
	const count = ( list, key, value ) =>
		list.filter( ( row ) => row[ key ] === value ).length;

	return (
		<div className="barrio-stack">
			{ ! data.ai && (
				<Notice
					notice={ {
						status: 'info',
						message: AI_SETUP,
					} }
				/>
			) }
			{ ! data.configured && (
				<Notice
					notice={ {
						status: 'info',
						message: __(
							'The contents of the site join the knowledge once the settings of the chatbot are saved.',
							'barrio-suite'
						),
					} }
				/>
			) }
			{ pending > 0 && (
				<Notice
					notice={ {
						status: 'info',
						// Un nodo, che Notice non annuncia: il numero cambia a ogni giro del polling.
						message: (
							<>
								{ sprintf(
									/* translators: %d: number of sources of the chatbot. */
									_n(
										'%d source is being read and indexed in the background: until then the chatbot does not find it.',
										'%d sources are being read and indexed in the background: until then the chatbot does not find them.',
										pending,
										'barrio-suite'
									),
									pending
								) }
							</>
						),
					} }
				/>
			) }
			{ pending > 0 && progress.late && (
				<Notice
					notice={ {
						status: 'warning',
						message: __(
							'WP-Cron has not started for over an hour, and the knowledge waits for it: check on the server that wp-cron.php runs, by itself or as a scheduled task.',
							'barrio-suite'
						),
					} }
				/>
			) }
			{ waiting > 0 && (
				<Notice
					notice={ {
						status: 'info',
						message: sprintf(
							/* translators: %d: number of documents. */
							_n(
								'%d document waits to be read. Google AI reads the linked documents only with the chatbot on and a content turned on that links them, and none once the AI requests of the month are used up.',
								'%d documents wait to be read. Google AI reads the linked documents only with the chatbot on and a content turned on that links them, and none once the AI requests of the month are used up.',
								waiting,
								'barrio-suite'
							),
							waiting
						),
					} }
				/>
			) }
			{ pieces > MANY_PIECES && (
				<Notice
					notice={ {
						status: 'warning',
						message: sprintf(
							/* translators: 1: number of pieces of text, 2: the number over which the answers slow down. */
							__(
								'The knowledge has %1$s pieces: over %2$s every question takes seconds of the server before Google answers. Turn off the contents the visitors do not ask about.',
								'barrio-suite'
							),
							number( pieces ),
							number( MANY_PIECES )
						),
					} }
				/>
			) }
			<Notice notice={ offline } />
			<Notice notice={ notice } onClose={ () => setNotice( null ) } />
			<Table
				columns={ columns }
				rows={ shown }
				total={ total }
				query={ query }
				initial={ INITIAL }
				onQuery={ setQuery }
				title={ __( 'Knowledge', 'barrio-suite' ) }
				name={ ( row ) => row.title }
				search={ __( 'Search the knowledge', 'barrio-suite' ) }
				empty={ __( 'No sources found.', 'barrio-suite' ) }
				filters={ [
					{
						key: 'status',
						label: __( 'Status', 'barrio-suite' ),
						options: [
							{
								value: '',
								label: __( 'All', 'barrio-suite' ),
								count: inLang.length,
							},
							...Object.entries( STATUS ).map(
								( [ value, [ label ] ] ) => ( {
									value,
									label,
									count: count( inLang, 'state', value ),
								} )
							),
						],
					},
					{
						key: 'type',
						label: __( 'Type', 'barrio-suite' ),
						options: [
							{
								value: '',
								label: __( 'All', 'barrio-suite' ),
								count: all.length,
							},
							...Object.entries( TYPES ).map(
								( [ value, label ] ) => ( {
									value,
									label,
									count: count( all, 'type', value ),
								} )
							),
						],
					},
					others.length > 0 && {
						key: 'lang',
						label: __( 'Language', 'barrio-suite' ),
						options: [
							{
								value: '',
								label: __( 'All languages', 'barrio-suite' ),
								count: inType.length,
							},
							...languages.map( ( lang ) => ( {
								...langOption( lang ),
								count: inLanguage( lang ).length,
							} ) ),
						],
					},
				] }
				bulk={ ( ids ) => [
					{
						label: __( 'Turn on', 'barrio-suite' ),
						icon: 'visibility',
						onClick: () => turn( true, ids ),
					},
					{
						label: __( 'Turn off', 'barrio-suite' ),
						icon: 'hidden',
						onClick: () => turn( false, ids ),
					},
					{
						label: __( 'Delete', 'barrio-suite' ),
						icon: 'trash',
						danger: true,
						onClick: () => remove( ids ),
					},
				] }
				toolbar={
					<Menu
						inBar
						text={ __( 'Add source', 'barrio-suite' ) }
						icon="plus-alt2"
						className="is-primary"
						label={ __( 'Add source', 'barrio-suite' ) }
						items={ [
							{
								label: __( 'Document', 'barrio-suite' ),
								icon: 'media-document',
								onClick: () => setDialog( { type: 'file' } ),
							},
							{
								label: __( 'Text', 'barrio-suite' ),
								icon: 'editor-paragraph',
								onClick: () => setDialog( { type: 'text' } ),
							},
						] }
					/>
				}
			/>
			<SiteCard data={ data } saving={ saving } onChange={ change } />
			{ dialog && (
				<SourceDialog
					source={ dialog }
					upload={ data.upload }
					onClose={ () => setDialog( null ) }
					onSaved={ () => {
						setDialog( null );
						setNotice( {
							status: 'success',
							message: __( 'Source saved.', 'barrio-suite' ),
						} );
						load();
					} }
				/>
			) }
		</div>
	);
}
