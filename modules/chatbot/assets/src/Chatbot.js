// Barrio → AI → Chatbot (modules/chatbot): le schede Chatbot e Impostazioni salvano l'opzione con GET e PUT /chatbot,
// ognuna le sue chiavi; Prova risponde con la stessa pipeline dei visitatori e conta nei limiti come loro.
// Conversazioni legge quelle salvate; la Conoscenza è in Knowledge.js.
import apiFetch from '@wordpress/api-fetch';
import {
	Fragment,
	useEffect,
	useId,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

import { changes } from '../../../../assets/src/admin/changes.js';
import { initialQuery } from '../../../../assets/src/admin/query.js';
import { LinkField } from '../../../../assets/src/admin/period.js';
import { TextIn } from '../../../../assets/src/admin/texts.js';
import {
	AI_SETUP,
	CancelButton,
	Card,
	Details,
	Dialog,
	Empty,
	Fixed,
	Icon,
	Lang,
	LangNotice,
	LangPicker,
	Loading,
	Menu,
	Notice,
	Select,
	Shortcode,
	Table,
	Text,
	Toggle,
	copied,
	errorMessage,
	idle,
	langOption,
} from '../../../../assets/src/admin/ui.js';

// Anche nella card Moduli di Barrio → Impostazioni.
export const CHATBOT = {
	icon: 'admin-comments',
	title: __( 'Chatbot', 'barrio-suite' ),
	description: __(
		'Answers the visitors only with what the site gave it: its contents, documents and texts',
		'barrio-suite'
	),
};

const { languages, canManageOptions } = window.barrioAdmin;
const [ main, ...others ] = languages;

// Le chiavi dell'opzione di ogni scheda: la rotta lascia com'è quelle che non riceve. Modello e regole solo agli
// amministratori (Module::ADMIN).
const SETTINGS = [
	'enabled',
	'floating',
	'new_tab',
	'texts',
	...( canManageOptions ? [ 'model', 'rules' ] : [] ),
];
const LIMITS = [ 'visitor_messages', 'save_conversations', 'retention_days' ];
const TEXTS = [
	'name',
	'welcome',
	'unknown',
	'unavailable',
	'notice',
	'link_label',
	'link_url',
];

const pick = ( settings, keys ) =>
	Object.fromEntries( keys.map( ( key ) => [ key, settings[ key ] ] ) );

// I testi per lingua come li vuole la rotta: ogni chiave, vuota se vale quella della lingua principale o lo standard;
// una lingua senza testi non c'è.
const fullTexts = ( i18n ) =>
	Object.fromEntries(
		Object.entries( i18n )
			.map( ( [ lang, texts ] ) => [
				lang,
				Object.fromEntries(
					TEXTS.map( ( key ) => [ key, texts?.[ key ] ?? '' ] )
				),
			] )
			.filter( ( [ , texts ] ) => Object.values( texts ).some( Boolean ) )
	);

// Per TextIn e LinkField: senza i testi vuoti, che nelle altre lingue valgono quelli della principale.
const ownTexts = ( texts ) =>
	Object.fromEntries(
		Object.entries( texts ).map( ( [ lang, row ] ) => [
			lang,
			Object.fromEntries(
				Object.entries( row ).filter( ( [ , value ] ) => value )
			),
		] )
	);

const load = () => apiFetch( { path: '/barrio/v1/chatbot' } );
const save = ( draft, saved ) =>
	apiFetch( {
		path: '/barrio/v1/chatbot',
		method: 'PUT',
		data: changes( draft, saved ),
	} );

// I modelli Gemini, per il modello del chatbot; senza l'AI, solo quello salvato.
function useModels( ready, onNotice ) {
	const [ models, setModels ] = useState( [] );
	useEffect( () => {
		if ( ready ) {
			apiFetch( { path: '/barrio/v1/ai/models' } )
				.then( ( result ) => setModels( result.models ) )
				.catch( ( error ) =>
					onNotice( {
						status: 'error',
						message: errorMessage( error ),
					} )
				);
		}
	}, [ ready ] ); // eslint-disable-line react-hooks/exhaustive-deps -- onNotice cambia a ogni render della pagina.
	return models;
}

function ChatbotCards( { data, draft, set, dirty, view, setView, onNotice } ) {
	const lang = view.lang ?? main;
	const models = useModels( data.ai && canManageOptions, onNotice );
	const change = ( key ) => ( value ) => set( { ...draft, [ key ]: value } );
	const item = { i18n: ownTexts( draft.texts ), new_tab: draft.new_tab };
	const texts = {
		item,
		lang,
		onChange: ( next ) =>
			set( {
				...draft,
				texts: fullTexts( next.i18n ),
				new_tab: next.new_tab,
			} ),
	};
	return (
		<>
			{ ! data.ai && (
				<Notice
					notice={ {
						status: 'info',
						message: AI_SETUP,
					} }
				/>
			) }
			<LangNotice lang={ lang } />
			<Fixed lang={ lang }>
				<Card
					className="barrio-wide"
					icon={ CHATBOT.icon }
					title={ CHATBOT.title }
				>
					<Toggle
						label={ __( 'On', 'barrio-suite' ) }
						help={
							! draft.enabled &&
							__(
								'Turned off, it never shows up.',
								'barrio-suite'
							)
						}
						checked={ draft.enabled }
						onChange={ change( 'enabled' ) }
					/>
					<Toggle
						label={ __( 'Floating button', 'barrio-suite' ) }
						help={ __(
							'On every page of the site. Without, it shows up only where you put its block or shortcode. A link to #barrio-chatbot opens it.',
							'barrio-suite'
						) }
						checked={ draft.floating }
						onChange={ change( 'floating' ) }
					/>
					{ canManageOptions && (
						<>
							<Select
								label={ __( 'Model', 'barrio-suite' ) }
								help={ __(
									'A cheaper model keeps the cost of each answer down.',
									'barrio-suite'
								) }
								value={ draft.model }
								options={ [
									{
										value: '',
										label: sprintf(
											/* translators: %s: name of the AI model of the site, such as gemini-2.5-flash. */
											__(
												'The model of the site (%s)',
												'barrio-suite'
											),
											data.model || '—'
										),
									},
									...( draft.model &&
									! models.some(
										( { value } ) => value === draft.model
									)
										? [
												{
													value: draft.model,
													label: draft.model
														.split( '/' )
														.pop(),
												},
											]
										: [] ),
									...models,
								] }
								onChange={ change( 'model' ) }
							/>
							<Text
								multiline
								rows={ 5 }
								maxLength={ 2000 }
								label={ __( 'Rules', 'barrio-suite' ) }
								help={ __(
									'The tone, how to address the visitors, what never to say. They go with every question: a long text costs more. A visitor could get the chatbot to repeat them: write nothing confidential.',
									'barrio-suite'
								) }
								value={ draft.rules }
								onChange={ change( 'rules' ) }
							/>
						</>
					) }
				</Card>
			</Fixed>
			<Card
				className="barrio-wide"
				icon="translation"
				title={ __( 'Texts', 'barrio-suite' ) }
			>
				<TextIn
					{ ...texts }
					name="name"
					optional
					maxLength={ 100 }
					label={ __( 'Name', 'barrio-suite' ) }
					placeholder={ __( 'Assistant', 'barrio-suite' ) }
				/>
				<TextIn
					{ ...texts }
					name="welcome"
					optional
					maxLength={ 500 }
					label={ __( 'Welcome message', 'barrio-suite' ) }
					placeholder={ __(
						'Hi! How can I help you?',
						'barrio-suite'
					) }
				/>
				<TextIn
					{ ...texts }
					name="unknown"
					optional
					maxLength={ 500 }
					label={ __( 'When it does not know', 'barrio-suite' ) }
					placeholder={ __(
						"I don't have this information.",
						'barrio-suite'
					) }
				/>
				<TextIn
					{ ...texts }
					name="unavailable"
					optional
					maxLength={ 500 }
					label={ __( 'When it is unavailable', 'barrio-suite' ) }
					help={ __(
						'When a limit stops it or Google does not answer.',
						'barrio-suite'
					) }
					placeholder={ __(
						'The service is temporarily unavailable: try again later or contact us.',
						'barrio-suite'
					) }
				/>
				<LinkField
					{ ...texts }
					label={ __( 'Contact', 'barrio-suite' ) }
					help={ __(
						'A button under these two messages: a page, an email (mailto:) or a phone number (tel:).',
						'barrio-suite'
					) }
					text="link_label"
					textLabel={ __( 'Button text', 'barrio-suite' ) }
					fallback={ __( 'Contact us', 'barrio-suite' ) }
					newTab={ ( link ) => link.new_tab }
					withNewTab={ ( link, on ) => ( { ...link, new_tab: on } ) }
				/>
				<TextIn
					{ ...texts }
					name="notice"
					optional
					maxLength={ 500 }
					label={ __( 'Note', 'barrio-suite' ) }
					help={ __(
						'Under the chat, after the words that say an AI answers, which always show up.',
						'barrio-suite'
					) }
					placeholder={ __(
						'Do not write personal data.',
						'barrio-suite'
					) }
				/>
			</Card>
			{ view.test && (
				<TestDialog
					lang={ lang }
					dirty={ dirty }
					onClose={ () => setView( { ...view, test: false } ) }
				/>
			) }
		</>
	);
}

// La scheda Chatbot, per General: un solo Salva; nella barra Prova e la lingua dei testi.
export const chatbotSection = {
	id: 'chatbot',
	load,
	value: ( data ) => ( {
		...pick( data.settings, SETTINGS ),
		texts: fullTexts( data.settings.texts ),
	} ),
	save,
	Tools: ( { view, setView, onNotice } ) => (
		<>
			<Shortcode code="[barrio_chatbot]" onCopy={ copied( onNotice ) } />
			<button
				type="button"
				className="barrio-button"
				onClick={ () => setView( { ...view, test: true } ) }
			>
				<Icon name="controls-play" />
				<span className="barrio-button__text">
					{ __( 'Try', 'barrio-suite' ) }
				</span>
			</button>
			<LangPicker
				value={ view.lang ?? main }
				onChange={ ( lang ) => setView( { ...view, lang } ) }
			/>
		</>
	),
	Cards: ChatbotCards,
};

// Un numero intero. Vuoto non si salva: 0 vuol dire senza limite.
const NumberField = ( { value, onChange, ...props } ) => (
	<Text
		type="number"
		required
		min={ 0 }
		value={ value }
		onChange={ ( text ) => onChange( '' === text ? '' : Number( text ) ) }
		{ ...props }
	/>
);

// La scheda Impostazioni, per General: il limite per visitatore e le conversazioni. I limiti del mese sono in Barrio →
// AI → Impostazioni.
export const chatbotSettingsSection = {
	id: 'settings',
	load,
	value: ( data ) => pick( data.settings, LIMITS ),
	save,
	Cards: ( { draft, set } ) => {
		const change = ( key ) => ( value ) =>
			set( { ...draft, [ key ]: value } );
		return (
			<>
				<Card
					className="barrio-wide"
					icon="shield"
					title={ __( 'Limits', 'barrio-suite' ) }
				>
					<NumberField
						label={ __(
							'Messages a day for each visitor',
							'barrio-suite'
						) }
						help={ __(
							'Counted with a hash of the IP address, which is not saved. 0: no limit. Who can write contents, such as a headless frontend, has no limit. Behind a proxy that hides the address of the visitors, they all count as one: set 0, or have the server pass on their address.',
							'barrio-suite'
						) }
						value={ draft.visitor_messages }
						onChange={ change( 'visitor_messages' ) }
					/>
				</Card>
				<Card
					className="barrio-wide"
					icon="format-chat"
					title={ __( 'Conversations', 'barrio-suite' ) }
				>
					<Toggle
						label={ __( 'Save the conversations', 'barrio-suite' ) }
						help={ __(
							'Questions and answers, with the sources cited, without the IP address or anything that says who wrote them. Off, only the counters of the day are kept.',
							'barrio-suite'
						) }
						checked={ draft.save_conversations }
						onChange={ change( 'save_conversations' ) }
					/>
					<Fixed disabled={ ! draft.save_conversations }>
						<NumberField
							label={ __(
								'Delete them after (days)',
								'barrio-suite'
							) }
							help={ __(
								'From the last message. 0: until you delete them.',
								'barrio-suite'
							) }
							max={ 3650 }
							value={ draft.retention_days }
							onChange={ change( 'retention_days' ) }
						/>
					</Fixed>
				</Card>
			</>
		);
	},
};

const score = ( value ) =>
	null === value
		? __( 'With every question', 'barrio-suite' )
		: sprintf(
				/* translators: %s: a number from 0 to 1, like 0.73: how close a piece of the knowledge is to the question. */
				__( 'Closeness to the question: %s', 'barrio-suite' ),
				value.toLocaleString(
					document.documentElement.lang || undefined,
					{
						maximumFractionDigits: 2,
					}
				)
			);

// Sotto una risposta di Prova: i link, il contatto, l'errore di Google e i pezzi dati al modello.
function TestDetails( { reply } ) {
	return (
		<>
			{ reply.links.length > 0 && (
				<p className="barrio-chat__sources">
					{ __( 'Links:', 'barrio-suite' ) }
					{ reply.links.map( ( link ) => (
						<a
							key={ link.url }
							href={ link.url }
							target="_blank"
							rel="noreferrer"
						>
							{ link.title }
						</a>
					) ) }
				</p>
			) }
			{ reply.contact && (
				<p className="barrio-chat__sources">
					{ __( 'Button:', 'barrio-suite' ) }
					<a
						href={ reply.contact.url }
						target="_blank"
						rel="noreferrer"
					>
						{ reply.contact.label }
					</a>
				</p>
			) }
			<Notice
				notice={
					reply.error && { status: 'error', message: reply.error }
				}
			/>
			{ ( reply.pieces.length > 0 || ! reply.error ) && (
				<Details
					title={ sprintf(
						/* translators: %d: number of pieces of the knowledge given to the AI. */
						_n(
							'%d piece given to the AI',
							'%d pieces given to the AI',
							reply.pieces.length,
							'barrio-suite'
						),
						reply.pieces.length
					) }
				>
					{ reply.pieces.length ? (
						<dl className="barrio-dl">
							{ reply.pieces.map( ( piece, index ) => (
								<Fragment key={ index }>
									<dt>
										[{ index + 1 }] { piece.title }
										<br />
										{ score( piece.score ) }
										{ piece.cited && (
											<>
												{ ' ' }
												<span className="barrio-badge is-success">
													{ __(
														'Cited',
														'barrio-suite'
													) }
												</span>
											</>
										) }
									</dt>
									<dd>{ piece.text }</dd>
								</Fragment>
							) ) }
						</dl>
					) : (
						<Empty>
							{ __(
								'Nothing in the knowledge is close enough to the question.',
								'barrio-suite'
							) }
						</Empty>
					) }
				</Details>
			) }
		</>
	);
}

// Aggiungi un testo, da una domanda senza risposta: la modale del testo in Conoscenza, con la domanda come titolo.
const knowledgeUrl = ( question ) =>
	'?' +
	new URLSearchParams( {
		page: 'barrio-ai',
		tab: 'chatbot',
		view: 'knowledge',
		text: question.slice( 0, 255 ),
	} );

/**
 * Prova: il chatbot con le impostazioni salvate, nella lingua scelta nella barra, come lo vedono i visitatori ma anche
 * spento. Conta nel limite del mese come le loro domande, e oltre il limite non chiama Google. Sotto ogni risposta i
 * pezzi dati al modello, con il loro punteggio: servono a capire perché risponde così.
 *
 * @param {Object}     props
 * @param {string}     props.lang
 * @param {boolean}    props.dirty   Con modifiche non salvate, che la prova non vede.
 * @param {() => void} props.onClose
 */
function TestDialog( { lang, dirty, onClose } ) {
	const [ messages, setMessages ] = useState( [] );
	const [ text, setText ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	const id = useId();
	const log = useRef();
	useEffect( () => {
		log.current?.scrollTo( { top: log.current.scrollHeight } );
	}, [ messages, busy ] );

	const send = ( event ) => {
		event.preventDefault();
		const question = text.trim();
		if ( ! question || busy ) {
			return;
		}
		const history = messages.map( ( message ) => ( {
			role: message.role,
			text: message.text,
		} ) );
		setMessages( [ ...messages, { role: 'user', text: question } ] );
		setText( '' );
		setNotice( null );
		setBusy( true );
		apiFetch( {
			path: '/barrio/v1/chatbot/test',
			method: 'POST',
			data: { question, lang, history },
		} )
			.then( ( reply ) =>
				setMessages( ( now ) => [
					...now,
					{ role: 'model', text: reply.text, reply },
				] )
			)
			.catch( ( error ) => {
				setMessages( messages );
				setText( question );
				setNotice( {
					status: 'error',
					message: errorMessage( error ),
				} );
			} )
			.finally( () => setBusy( false ) );
	};

	return (
		<Dialog
			size="large"
			title={ __( 'Try the chatbot', 'barrio-suite' ) }
			onRequestClose={ onClose }
			footer={
				<>
					<button
						type="button"
						className="barrio-button"
						{ ...idle( busy || ! messages.length, () =>
							setMessages( [] )
						) }
					>
						<Icon name="plus-alt2" />
						<span className="barrio-button__text">
							{ __( 'New chat', 'barrio-suite' ) }
						</span>
					</button>
					<CancelButton
						text={ __( 'Close', 'barrio-suite' ) }
						onClick={ onClose }
					/>
				</>
			}
		>
			{ dirty && (
				<Notice
					notice={ {
						status: 'info',
						message: __(
							'It answers with the saved settings: save to try the changes.',
							'barrio-suite'
						),
					} }
				/>
			) }
			{ ( messages.length > 0 || busy ) && (
				<div
					ref={ log }
					className="barrio-chat"
					role="log"
					aria-label={ __( 'Conversation', 'barrio-suite' ) }
					tabIndex="0"
				>
					{ messages.map( ( message, index ) => (
						<Fragment key={ index }>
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
								{ message.text }
							</p>
							{ 'unknown' === message.reply?.type &&
								! message.reply.error && (
									<p className="barrio-chat__sources">
										<a
											href={ knowledgeUrl(
												messages[ index - 1 ].text
											) }
										>
											{ __(
												'Add a text',
												'barrio-suite'
											) }
										</a>
									</p>
								) }
							{ message.reply && (
								<TestDetails reply={ message.reply } />
							) }
						</Fragment>
					) ) }
					{ busy && (
						<div className="barrio-chat__wait">
							<Loading />
							<span className="screen-reader-text">
								{ __( 'The AI is answering…', 'barrio-suite' ) }
							</span>
						</div>
					) }
				</div>
			) }
			<Notice notice={ notice } />
			<form className="barrio-chat__form" onSubmit={ send }>
				<textarea
					className="barrio-input"
					rows="2"
					maxLength={ 500 }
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
				/>
				<div className="barrio-chat__send">
					<p className="barrio-field__help" id={ `${ id }-help` }>
						{ __(
							'Enter sends, Shift+Enter goes to a new line. Every question counts in the requests of the month.',
							'barrio-suite'
						) }
					</p>
					<button
						type="submit"
						className="barrio-button is-primary"
						{ ...idle( busy || ! text.trim() ) }
					>
						<Icon name="arrow-right-alt" />
						<span className="barrio-button__text">
							{ __( 'Send', 'barrio-suite' ) }
						</span>
					</button>
				</div>
			</form>
		</Dialog>
	);
}

// Gli ultimi messaggi per primi. unanswered '' = tutte; lang '' = in ogni lingua.
const INITIAL = {
	...initialQuery( 'updated_at', 'desc' ),
	unanswered: '',
	lang: '',
};

// Una conversazione salvata: domande e risposte, con le fonti citate; da una domanda senza risposta, Aggiungi un testo
// la porta in Conoscenza.
function ConversationDialog( { id, onClose } ) {
	const [ conversation, setConversation ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	useEffect( () => {
		apiFetch( { path: `/barrio/v1/chatbot/conversations/${ id }` } )
			.then( setConversation )
			.catch( ( error ) =>
				setNotice( { status: 'error', message: errorMessage( error ) } )
			);
	}, [ id ] );
	return (
		<Dialog
			size="large"
			title={ conversation?.date ?? __( 'Conversation', 'barrio-suite' ) }
			onRequestClose={ onClose }
			footer={
				<CancelButton
					text={ __( 'Close', 'barrio-suite' ) }
					onClick={ onClose }
				/>
			}
		>
			<Notice notice={ notice } />
			{ ! conversation && ! notice && <Loading /> }
			{ conversation && (
				<div
					className="barrio-chat"
					role="group"
					aria-label={ __( 'Conversation', 'barrio-suite' ) }
					tabIndex="0"
				>
					{ conversation.messages.map( ( message, index ) => (
						<Fragment key={ index }>
							<p
								className={ `barrio-chat__message is-${ message.role }` }
							>
								<span className="screen-reader-text">
									{ 'user' === message.role
										? _x(
												'Visitor:',
												'before a message of the chat',
												'barrio-suite'
											)
										: _x(
												'AI:',
												'before a message of the chat',
												'barrio-suite'
											) }{ ' ' }
								</span>
								{ message.text }
							</p>
							{ message.sources?.length > 0 && (
								<p className="barrio-chat__sources">
									{ __( 'Sources:', 'barrio-suite' ) }
									{ message.sources.map( ( source, i ) => (
										<span key={ i }>{ source.title }</span>
									) ) }
								</p>
							) }
							{ 'unknown' === message.type && (
								<p className="barrio-chat__sources">
									<span className="barrio-badge">
										{ __(
											'Without an answer',
											'barrio-suite'
										) }
									</span>
									<a
										href={ knowledgeUrl(
											conversation.messages[ index - 1 ]
												?.text ?? ''
										) }
									>
										{ __( 'Add a text', 'barrio-suite' ) }
									</a>
								</p>
							) }
						</Fragment>
					) ) }
				</div>
			) }
		</Dialog>
	);
}

// Senza i filtri vuoti, che il server rifiuterebbe.
const params = ( query ) =>
	Object.fromEntries(
		Object.entries( query ).filter( ( [ , value ] ) => '' !== value )
	);

// La scheda Conversazioni: ricerca, filtri, ordinamento e pagine sul server (GET /chatbot/conversations).
export function ChatbotConversations() {
	const [ query, setQuery ] = useState( INITIAL );
	const [ data, setData ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ open, setOpen ] = useState( null );
	// Cambia dopo un'eliminazione: ricarica la pagina della tabella.
	const [ reload, setReload ] = useState( 0 );

	const fail = ( error ) =>
		setNotice( { status: 'error', message: errorMessage( error ) } );
	useEffect( () => {
		let current = true;
		// Mentre si scrive nella ricerca parte una sola richiesta.
		const timer = setTimeout(
			() =>
				apiFetch( {
					path: `/barrio/v1/chatbot/conversations?${ new URLSearchParams(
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

	// Salva le conversazioni è degli amministratori (Module::ADMIN): agli altri chi può accenderlo.
	const off = canManageOptions
		? {
				message: __(
					'The conversations are not saved: turn on Save the conversations in Settings.',
					'barrio-suite'
				),
				action: (
					<a
						className="barrio-button"
						href="?page=barrio-ai&tab=chatbot&view=settings"
					>
						<Icon name="admin-generic" />
						<span className="barrio-button__text">
							{ __( 'Settings', 'barrio-suite' ) }
						</span>
					</a>
				),
			}
		: {
				message: __(
					'The conversations are not saved: an administrator can turn on Save the conversations.',
					'barrio-suite'
				),
			};
	if ( ! data.saving && ! data.counts.all && query === INITIAL ) {
		return (
			<Card>
				<Empty>{ off.message }</Empty>
			</Card>
		);
	}

	const remove = ( ids ) => {
		if (
			// eslint-disable-next-line no-alert -- conferma prima di un'azione che non si annulla.
			! window.confirm(
				sprintf(
					/* translators: %d: number of conversations. */
					_n(
						'Delete %d conversation? It cannot be undone.',
						'Delete %d conversations? It cannot be undone.',
						ids.length,
						'barrio-suite'
					),
					ids.length
				)
			)
		) {
			return;
		}
		setNotice( null );
		apiFetch( {
			path: '/barrio/v1/chatbot/conversations',
			method: 'DELETE',
			data: { ids },
		} )
			.then( ( result ) =>
				setNotice( {
					status: 'success',
					message: sprintf(
						/* translators: %d: number of conversations. */
						_n(
							'%d conversation deleted.',
							'%d conversations deleted.',
							result.count,
							'barrio-suite'
						),
						result.count
					),
				} )
			)
			.catch( fail )
			.finally( () => setReload( ( n ) => n + 1 ) );
	};

	const columns = [
		{
			key: 'date',
			label: __( 'Last message', 'barrio-suite' ),
			sort: 'updated_at',
		},
		{
			key: 'question',
			label: __( 'First question', 'barrio-suite' ),
			sort: 'question',
			className: 'is-truncate',
			render: ( row ) => (
				<button
					type="button"
					className="barrio-table__title"
					onClick={ () => setOpen( row.id ) }
				>
					{ row.question }
				</button>
			),
		},
		{
			key: 'questions',
			label: __( 'Questions', 'barrio-suite' ),
			sort: 'questions',
			hideable: true,
		},
		{
			key: 'unanswered',
			label: __( 'Without an answer', 'barrio-suite' ),
			sort: 'unanswered',
			hideable: true,
			render: ( row ) =>
				row.unanswered ? (
					<span className="barrio-badge is-warning">
						{ row.unanswered }
					</span>
				) : (
					0
				),
		},
		others.length > 0 && {
			key: 'lang',
			label: __( 'Language', 'barrio-suite' ),
			sort: 'lang',
			hideable: true,
			render: ( row ) => <Lang code={ row.lang } />,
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
				<Menu
					label={ sprintf(
						/* translators: %s: name of the row: a form, a page, a post or a term. */
						__( 'Actions for "%s"', 'barrio-suite' ),
						row.question
					) }
					items={ [
						{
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

	return (
		<div className="barrio-stack">
			{ ! data.saving && (
				<Notice notice={ { status: 'info', ...off } } />
			) }
			<Notice notice={ notice } onClose={ () => setNotice( null ) } />
			<Table
				columns={ columns }
				rows={ data.rows }
				total={ data.total }
				query={ query }
				initial={ INITIAL }
				onQuery={ setQuery }
				title={ __( 'Conversations', 'barrio-suite' ) }
				name={ ( row ) => row.question }
				search={ __( 'Search the conversations', 'barrio-suite' ) }
				empty={ __( 'No conversations found.', 'barrio-suite' ) }
				filters={ [
					{
						key: 'unanswered',
						label: __( 'Answers', 'barrio-suite' ),
						options: [
							{
								value: '',
								label: __( 'All', 'barrio-suite' ),
								count: data.counts.all,
							},
							{
								value: '1',
								label: __(
									'Without an answer',
									'barrio-suite'
								),
								count: data.counts.unanswered,
							},
						],
					},
					others.length > 0 && {
						key: 'lang',
						label: __( 'Language', 'barrio-suite' ),
						options: [
							{
								value: '',
								label: __( 'All languages', 'barrio-suite' ),
							},
							...languages.map( ( lang ) => langOption( lang ) ),
						],
					},
				] }
				bulk={ ( ids ) => [
					{
						label: __( 'Delete', 'barrio-suite' ),
						icon: 'trash',
						danger: true,
						onClick: () => remove( ids ),
					},
				] }
			/>
			{ open && (
				<ConversationDialog
					id={ open }
					onClose={ () => setOpen( null ) }
				/>
			) }
		</div>
	);
}
