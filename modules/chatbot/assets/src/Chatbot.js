// Barrio → Chatbot (modules/chatbot): le schede Chatbot e Limiti e consumi salvano l'opzione con GET e PUT /chatbot,
// ognuna le sue chiavi; Prova risponde con la stessa pipeline dei visitatori, senza contatori. Conversazioni legge
// quelle salvate; la Conoscenza è in Knowledge.js.
import apiFetch from '@wordpress/api-fetch';
import {
	Fragment,
	useEffect,
	useId,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { initialQuery } from '../../../../assets/src/admin/query.js';
import { LinkField } from '../../../../assets/src/admin/period.js';
import { TextIn } from '../../../../assets/src/admin/texts.js';
import {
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
	ModuleCard,
	Notice,
	Select,
	Shortcode,
	Table,
	Text,
	Toggle,
	copied,
	errorMessage,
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
	color: 'linear-gradient(135deg, #134e4a, #0f766e)',
};

// Module::admin_data(), a chi gestisce il chatbot, con il modulo acceso.
const chatbotData = window.barrioAdmin.chatbot;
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
const LIMITS = [
	'visitor_messages',
	'monthly_messages',
	'budget',
	'price_input',
	'price_output',
	'save_conversations',
	'retention_days',
];
const TEXTS = [
	'name',
	'welcome',
	'unknown',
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
const save = ( draft ) =>
	apiFetch( { path: '/barrio/v1/chatbot', method: 'PUT', data: draft } );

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
						message: __(
							'To use the chatbot, set up Google AI in Barrio → Settings.',
							'barrio-suite'
						),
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
							'On every page of the site. Without, it shows up only where you put its block or shortcode.',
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
									'A cheaper model keeps the cost of each answer down. When you change it, update its prices in Limits and usage.',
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
									'The tone, how to address the visitors, what never to say. They go with every question: a long text costs more.',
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
					help={ __(
						'Also when a limit stops it or Google does not answer.',
						'barrio-suite'
					) }
					placeholder={ __(
						"I don't have this information.",
						'barrio-suite'
					) }
				/>
				<LinkField
					{ ...texts }
					label={ __( 'Contact', 'barrio-suite' ) }
					help={ __(
						'A button under that message: a page, an email (mailto:) or a phone number (tel:).',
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

// Un numero intero o in euro: un campo vuoto vale 0.
const NumberField = ( { value, onChange, step = 1, ...props } ) => (
	<Text
		type="number"
		min={ 0 }
		step={ step }
		value={ value }
		onChange={ ( text ) => onChange( Number( text ) ) }
		{ ...props }
	/>
);

const euros = ( value ) =>
	value.toLocaleString( undefined, { style: 'currency', currency: 'EUR' } );

function MonthCard( { data } ) {
	const { settings, month } = data;
	const priced = settings.price_input > 0 || settings.price_output > 0;
	const cost =
		( month.input_tokens * settings.price_input +
			month.output_tokens * settings.price_output ) /
		1000000;
	const rows = [
		[
			__( 'Messages', 'barrio-suite' ),
			sprintf(
				/* translators: 1: messages of this month; 2: messages a month at most. */
				__( '%1$s of %2$s', 'barrio-suite' ),
				month.messages.toLocaleString(),
				settings.monthly_messages.toLocaleString()
			),
		],
		[
			__( 'Without an answer', 'barrio-suite' ),
			month.unanswered.toLocaleString(),
		],
		[
			__( 'Tokens', 'barrio-suite' ),
			sprintf(
				/* translators: 1: tokens sent to the AI; 2: tokens of its answers. */
				__( '%1$s in, %2$s out', 'barrio-suite' ),
				month.input_tokens.toLocaleString(),
				month.output_tokens.toLocaleString()
			),
		],
		priced && [
			__( 'Estimated cost', 'barrio-suite' ),
			settings.budget > 0
				? sprintf(
						/* translators: 1: estimated cost of this month; 2: budget of the month. */
						__( '%1$s of %2$s', 'barrio-suite' ),
						euros( cost ),
						euros( settings.budget )
					)
				: euros( cost ),
		],
	].filter( Boolean );
	return (
		<Card
			className="barrio-wide"
			icon="chart-bar"
			title={ __( 'This month', 'barrio-suite' ) }
		>
			{ data.full && (
				<Notice
					notice={ {
						status: 'error',
						message: __(
							'A limit of the month is reached: until next month the visitors read the message for when it does not know.',
							'barrio-suite'
						),
					} }
				/>
			) }
			<dl className="barrio-dl">
				{ rows.map( ( [ label, value ] ) => (
					<Fragment key={ label }>
						<dt>{ label }</dt>
						<dd>{ value }</dd>
					</Fragment>
				) ) }
			</dl>
		</Card>
	);
}

// La scheda Limiti e consumi, per General: i tetti, i prezzi e le conversazioni, con il mese in corso.
export const usageSection = {
	id: 'usage',
	load,
	value: ( data ) => pick( data.settings, LIMITS ),
	save,
	Cards: ( { data, draft, set } ) => {
		const change = ( key ) => ( value ) =>
			set( { ...draft, [ key ]: value } );
		return (
			<>
				<MonthCard data={ data } />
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
							'Counted with a hash of the IP address, which is not saved. 0: no limit. Who can write contents, such as a headless frontend, has no limit.',
							'barrio-suite'
						) }
						value={ draft.visitor_messages }
						onChange={ change( 'visitor_messages' ) }
					/>
					<NumberField
						label={ __( 'Messages a month', 'barrio-suite' ) }
						help={ __(
							'For the whole site: then, until next month, the visitors read the message for when it does not know.',
							'barrio-suite'
						) }
						min={ 1 }
						value={ draft.monthly_messages }
						onChange={ change( 'monthly_messages' ) }
					/>
					<NumberField
						label={ __( 'Budget a month (€)', 'barrio-suite' ) }
						help={ __(
							'Counted from the tokens of every answer at the prices below: without them it stops nothing. 0: no budget.',
							'barrio-suite'
						) }
						step="0.01"
						value={ draft.budget }
						onChange={ change( 'budget' ) }
					/>
					<NumberField
						label={ __( 'Price of the input (€)', 'barrio-suite' ) }
						help={ __(
							'For a million tokens, from the price list of Google for the model of the chatbot. Update it when you change the model.',
							'barrio-suite'
						) }
						step="any"
						value={ draft.price_input }
						onChange={ change( 'price_input' ) }
					/>
					<NumberField
						label={ __(
							'Price of the output (€)',
							'barrio-suite'
						) }
						help={ __(
							'For a million tokens, thoughts of the models that reason included.',
							'barrio-suite'
						) }
						step="any"
						value={ draft.price_output }
						onChange={ change( 'price_output' ) }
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
		: value.toLocaleString( undefined, { maximumFractionDigits: 2 } );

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
		</>
	);
}

// Aggiungi un testo, da una domanda senza risposta: la modale del testo in Conoscenza, con la domanda come titolo.
const knowledgeUrl = ( question ) =>
	'?' +
	new URLSearchParams( {
		page: 'barrio-chatbot',
		tab: 'knowledge',
		text: question.slice( 0, 255 ),
	} );

/**
 * Prova: il chatbot con le impostazioni salvate, nella lingua scelta nella barra, come lo vedono i visitatori ma anche
 * spento o fermo per un tetto, senza contare i messaggi. Sotto ogni risposta i pezzi dati al modello, con il loro
 * punteggio: servono a capire perché risponde così.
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
						disabled={ busy || ! messages.length }
						onClick={ () => setMessages( [] ) }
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
								{ message.text }
							</p>
							{ 'unknown' === message.reply?.type && (
								<p className="barrio-chat__sources">
									<a
										href={ knowledgeUrl(
											messages[ index - 1 ].text
										) }
									>
										{ __( 'Add a text', 'barrio-suite' ) }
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
							'Enter sends, Shift+Enter goes to a new line.',
							'barrio-suite'
						) }
					</p>
					<button
						type="submit"
						className="barrio-button is-primary"
						disabled={ busy || ! text.trim() }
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
				<div className="barrio-chat">
					{ conversation.messages.map( ( message, index ) => (
						<Fragment key={ index }>
							<p
								className={ `barrio-chat__message is-${ message.role }` }
							>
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
										{ __( 'No answer', 'barrio-suite' ) }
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

	const off = __(
		'The conversations are not saved: turn on Save the conversations in Limits and usage.',
		'barrio-suite'
	);
	if ( ! data.saving && ! data.counts.all && query === INITIAL ) {
		return (
			<Card>
				<Empty>{ off }</Empty>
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
				<Notice notice={ { status: 'info', message: off } } />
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

const STATUS = {
	on: __( 'On', 'barrio-suite' ),
	off: __( 'Off', 'barrio-suite' ),
	setup: __( 'To set up', 'barrio-suite' ),
	full: __( 'Stopped by a limit', 'barrio-suite' ),
};

// Nella Bacheca: lo stato e i messaggi del mese.
export function ChatbotCard() {
	if ( ! chatbotData ) {
		return null;
	}
	return (
		<ModuleCard
			module={ CHATBOT }
			stats={ [
				[
					__( 'Status', 'barrio-suite' ),
					STATUS[ chatbotData.status ],
				],
				[
					__( 'Messages this month', 'barrio-suite' ),
					chatbotData.messages,
				],
				[
					__( 'Without an answer', 'barrio-suite' ),
					chatbotData.unanswered,
				],
			] }
			actions={ [
				[ CHATBOT.title, '?page=barrio-chatbot', CHATBOT.icon ],
			] }
		/>
	);
}
