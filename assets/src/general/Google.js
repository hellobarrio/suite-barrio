// Il service account di Google (src/Google.php), in Barrio → Impostazioni, e l'AI (src/Ai.php), in Barrio → AI →
// Impostazioni. La chiave del service account non torna mai dal server: se ne conoscono solo email e progetto.
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { changes } from '../admin/changes.js';
import {
	Buttons,
	CancelButton,
	Card,
	Details,
	Icon,
	Notice,
	SECRET_HELP,
	Select,
	Text,
	errorMessage,
	useFocusNext,
} from '../admin/ui.js';

/**
 * Il service account collegato, o quello appena scelto e da salvare, con il bottone per caricare il file JSON
 * della chiave: il file si legge nel browser e parte con il Salva della pagina.
 *
 * @param {Object}                  props
 * @param {Object}                  props.google   Lo stato salvato: status, email, project.
 * @param {string}                  props.value    Il file scelto e non ancora salvato.
 * @param {(value: string) => void} props.onChange
 * @param {() => void}              props.onRemove Toglie la chiave salvata, anche una che non si legge più.
 */
function Account( { google, value, onChange, onRemove } ) {
	const input = useRef();
	const next = useFocusNext();
	const [ name, setName ] = useState( '' );
	const connected = 'saved' === google.status;
	let title = __( 'No service account yet', 'barrio-suite' );
	let detail = __(
		'Upload the JSON key of a Google Cloud service account.',
		'barrio-suite'
	);
	if ( value ) {
		title = name;
		detail = __( 'Save to connect it.', 'barrio-suite' );
	} else if ( connected ) {
		title = google.email;
		detail = sprintf(
			/* translators: %s: Google Cloud project ID. */
			__( 'Project %s', 'barrio-suite' ),
			google.project
		);
	} else if ( SECRET_HELP[ google.status ] ) {
		detail = SECRET_HELP[ google.status ];
	}
	return (
		<div
			ref={ next.ref }
			className={ `barrio-account${ connected ? ' is-on' : '' }` }
		>
			<span className="barrio-account__icon">
				<Icon
					name={ connected && ! value ? 'yes-alt' : 'admin-network' }
				/>
			</span>
			<div className="barrio-account__text">
				<strong>{ title }</strong>
				<span>{ detail }</span>
			</div>
			{ value && (
				<span className="barrio-badge is-warning">
					{ __( 'Not saved', 'barrio-suite' ) }
				</span>
			) }
			{ connected && ! value && (
				<span className="barrio-badge is-success">
					{ __( 'Connected', 'barrio-suite' ) }
				</span>
			) }
			<input
				ref={ input }
				type="file"
				accept=".json,application/json"
				hidden
				onChange={ ( event ) => {
					const [ file ] = event.target.files;
					event.target.value = '';
					if ( file ) {
						setName( file.name );
						file.text().then( ( text ) => {
							next.ask();
							onChange( text );
						} );
					}
				} }
			/>
			<Buttons>
				{ value ? (
					<CancelButton
						onClick={ () => {
							next.ask();
							onChange( '' );
						} }
					/>
				) : (
					<button
						type="button"
						className="barrio-button"
						onClick={ () => input.current.click() }
					>
						<Icon name="upload" />
						<span className="barrio-button__text">
							{ connected
								? __( 'Replace key', 'barrio-suite' )
								: __( 'Upload JSON key', 'barrio-suite' ) }
						</span>
					</button>
				) }
				{ ! value && 'none' !== google.status && (
					<button
						type="button"
						className="barrio-button is-danger"
						onClick={ onRemove }
					>
						<Icon name="trash" />
						<span className="barrio-button__text">
							{ __( 'Remove key', 'barrio-suite' ) }
						</span>
					</button>
				) }
			</Buttons>
		</div>
	);
}

// Regioni e modelli si leggono da Google appena c'è un service account, e di nuovo solo quando è un altro (email o
// progetto): con Sostituisci chiave il nuovo è subito quello usato. Prima resta solo la scelta salvata.
function useChoices( google, onNotice ) {
	const [ choices, setChoices ] = useState( null );
	useEffect( () => {
		if ( 'saved' !== google.status ) {
			return;
		}
		let current = true;
		setChoices( null );
		Promise.all( [
			apiFetch( { path: '/barrio/v1/ai/locations' } ),
			apiFetch( { path: '/barrio/v1/ai/models' } ),
		] )
			.then(
				( [ locations, models ] ) =>
					current && setChoices( { locations, ...models } )
			)
			.catch( ( error ) => {
				onNotice( { status: 'error', message: errorMessage( error ) } );
				// Senza le scelte di Google restano quelle salvate, non "Loading from Google…".
				if ( current ) {
					setChoices( {} );
				}
			} );
		return () => {
			current = false;
		};
	}, [ google.status, google.email, google.project ] ); // eslint-disable-line react-hooks/exhaustive-deps -- onNotice cambia a ogni render della pagina.
	return choices;
}

// Le scelte di Google, più quella salvata se Google non la elenca (o non le ha ancora date).
const withSaved = ( options = [], value, label ) =>
	value && ! options.some( ( option ) => option.value === value )
		? [ { value, label }, ...options ]
		: options;

function AiFields( { google, ai, setAi, onNotice } ) {
	const connected = 'saved' === google.status;
	const choices = useChoices( google, onNotice );
	const loading =
		connected && ! choices
			? __( 'Loading from Google…', 'barrio-suite' )
			: '';
	return (
		<fieldset className="barrio-fixed" disabled={ ! connected }>
			<Select
				label={ __( 'Model', 'barrio-suite' ) }
				help={
					loading ||
					__(
						'Choose a Gemini model: the Flash ones are fast and cheap, and enough for titles and descriptions. Not every model is in every region.',
						'barrio-suite'
					)
				}
				value={ ai.model }
				options={ [
					{ value: '', label: '—' },
					...withSaved(
						choices?.models,
						ai.model,
						ai.model.split( '/' ).pop()
					),
				] }
				onChange={ setAi( 'model' ) }
			/>
			<Text
				multiline
				rows={ 4 }
				label={ __( 'About the site', 'barrio-suite' ) }
				help={ __(
					'What the site is, who it is for, the tone and the words to prefer. The AI reads it every time it writes.',
					'barrio-suite'
				) }
				value={ ai.instructions }
				onChange={ setAi( 'instructions' ) }
			/>
			<Details title={ __( 'Advanced', 'barrio-suite' ) }>
				<Select
					label={ __( 'Region', 'barrio-suite' ) }
					help={
						loading ||
						__(
							'Where Google processes the requests. Automatic picks the region with free capacity; choose a European one to keep the data in Europe.',
							'barrio-suite'
						)
					}
					value={ ai.location }
					options={ [
						{
							value: '',
							label: __( 'Automatic (global)', 'barrio-suite' ),
						},
						...withSaved(
							choices?.locations,
							ai.location,
							ai.location
						),
					] }
					onChange={ setAi( 'location' ) }
				/>
				{ ( window.barrioAdmin.agents ||
					window.barrioAdmin.chatbot ) && (
					<Select
						label={ __( 'Embedding model', 'barrio-suite' ) }
						help={
							loading ||
							__(
								'Used to search the past conversations of the AI chat and the knowledge of the chatbot. Changing it recomputes all their vectors in the background, with one billed request to Google for each piece; until then, the search finds less.',
								'barrio-suite'
							)
						}
						value={ ai.embedding }
						options={ withSaved(
							choices?.embeddings,
							ai.embedding,
							ai.embedding.split( '/' ).pop()
						) }
						onChange={ setAi( 'embedding' ) }
					/>
				) }
			</Details>
		</fieldset>
	);
}

export const googleSection = {
	id: 'google',
	load: () => apiFetch( { path: '/barrio/v1/google' } ),
	value: () => '',
	save: ( serviceAccount ) =>
		apiFetch( {
			path: '/barrio/v1/google',
			method: 'PUT',
			data: { service_account: serviceAccount },
		} ),
	Cards: ( { data, draft, set, onData, onNotice } ) => {
		// Subito e non con Salva: la chiave lascia il database anche con altre modifiche in sospeso.
		const remove = () =>
			// eslint-disable-next-line no-alert -- conferma prima di un'azione che non si annulla.
			window.confirm(
				__(
					'Remove the service account from this site? The AI and the other services of Google stop working until you upload a key again.',
					'barrio-suite'
				)
			) &&
			apiFetch( { path: '/barrio/v1/google', method: 'DELETE' } )
				.then( onData )
				.catch( ( error ) =>
					onNotice( {
						status: 'error',
						message: errorMessage( error ),
					} )
				);
		return (
			<Card
				className="barrio-wide"
				icon="google"
				title="Google"
				description={ __(
					'The Google Cloud service account the site uses for the services of Google: the AI, Analytics and the opening hours from Google. Model and instructions of the AI are in Barrio → AI → Settings.',
					'barrio-suite'
				) }
			>
				<Account
					google={ data }
					value={ draft }
					onChange={ set }
					onRemove={ remove }
				/>
				<Details title={ __( 'How to create it', 'barrio-suite' ) }>
					<ol className="barrio-howto">
						<li>
							{ __(
								'In the Google Cloud console, choose or create a project with billing and turn on the Vertex AI API.',
								'barrio-suite'
							) }
						</li>
						<li>
							{ __(
								'In IAM → Service accounts, create a service account with the Vertex AI User role.',
								'barrio-suite'
							) }
						</li>
						<li>
							{ __(
								'In the service account, open Keys → Add key → Create new key → JSON, and upload the file here.',
								'barrio-suite'
							) }
						</li>
					</ol>
				</Details>
			</Card>
		);
	},
};

export const aiSection = {
	id: 'ai',
	load: () =>
		Promise.all( [
			apiFetch( { path: '/barrio/v1/google' } ),
			apiFetch( { path: '/barrio/v1/ai' } ),
		] ).then( ( [ google, ai ] ) => ( { google, ai } ) ),
	value: ( data ) => data.ai,
	// La risposta ha la forma di load().
	save: ( draft, saved ) =>
		Promise.all( [
			apiFetch( { path: '/barrio/v1/google' } ),
			apiFetch( {
				path: '/barrio/v1/ai',
				method: 'PUT',
				data: changes( draft, saved ),
			} ),
		] ).then( ( [ google, ai ] ) => ( { google, ai } ) ),
	Cards: ( { data, draft, set, onNotice } ) => (
		<>
			{ 'saved' !== data.google.status && (
				<Notice
					notice={ {
						status: 'info',
						message: __(
							'To use the AI, connect the Google service account in Barrio → Settings first.',
							'barrio-suite'
						),
						action: (
							<a
								className="barrio-button"
								href="?page=barrio-settings"
							>
								<Icon name="admin-generic" />
								<span className="barrio-button__text">
									{ __( 'Open Settings', 'barrio-suite' ) }
								</span>
							</a>
						),
					} }
				/>
			) }
			<Card
				className="barrio-wide"
				icon="lightbulb"
				title={ __( 'Google AI', 'barrio-suite' ) }
				description={ __(
					'Gemini, on Vertex AI, for the features on this page and for SEO. Google bills the use to the project of the service account.',
					'barrio-suite'
				) }
			>
				<AiFields
					google={ data.google }
					ai={ draft }
					setAi={ ( key ) => ( value ) =>
						set( { ...draft, [ key ]: value } )
					}
					onNotice={ onNotice }
				/>
			</Card>
		</>
	),
};
