// Il frontend headless in Barrio → Impostazioni: indirizzo, token e cache da svuotare a mano. Dati e rotte
// (/barrio/v1/frontend) sono di un'estensione, barrio-suite-wpgraphql, che accende la sezione con barrioAdmin.frontend.
import apiFetch from '@wordpress/api-fetch';
import { dateI18n, getSettings } from '@wordpress/date';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import {
	Card,
	Details,
	Icon,
	Notice,
	Text,
	errorMessage,
	idle,
} from '../admin/ui.js';

// Senza tag rimanda quelli in sospeso. Poi la card rilegge quanti ne restano.
const send = ( tags, { onNotice, onData } ) => {
	onNotice( null );
	return apiFetch( {
		path: '/barrio/v1/frontend/clear',
		method: 'POST',
		data: { tags },
	} )
		.then( ( data ) =>
			onNotice( { status: 'success', message: data.message } )
		)
		.catch( ( error ) =>
			onNotice( { status: 'error', message: errorMessage( error ) } )
		)
		.then( () => apiFetch( { path: '/barrio/v1/frontend' } ) )
		.then( onData, () => {} );
};

/**
 * Con l'indirizzo e il token salvati: con modifiche in sospeso è spento.
 *
 * @param {Object}                   props
 * @param {boolean}                  props.dirty    Ci sono modifiche non salvate.
 * @param {(notice: Object) => void} props.onNotice L'esito, come avviso della pagina.
 * @param {(data: Object) => void}   props.onData   I dati della card, riletti dopo la chiamata.
 */
function Clear( { dirty, onNotice, onData } ) {
	const [ tags, setTags ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const clear = () => {
		setBusy( true );
		send( tags, { onNotice, onData } ).finally( () => setBusy( false ) );
	};
	return (
		<Text
			label={ __( 'Cache tags', 'barrio-suite' ) }
			help={
				dirty
					? __(
							'Save your changes first: the frontend is called with the saved address and token.',
							'barrio-suite'
						)
					: __(
							'Separated by commas. A page is wp:uri: and its path with _ in place of /, like wp:uri:about_team; the home page is wp:uri:.',
							'barrio-suite'
						)
			}
			placeholder="wp:menu, wp:seo, form_3"
			value={ tags }
			onChange={ setTags }
			addon={
				<button
					type="button"
					className="barrio-button"
					{ ...idle( busy || dirty || ! tags.trim(), clear ) }
				>
					<Icon name="update" />
					<span className="barrio-button__text">
						{ busy
							? __( 'Clearing…', 'barrio-suite' )
							: __( 'Clear cache', 'barrio-suite' ) }
					</span>
				</button>
			}
		/>
	);
}

function Retry( { dirty, onNotice, onData } ) {
	const [ busy, setBusy ] = useState( false );
	return (
		<button
			type="button"
			className="barrio-button"
			{ ...idle( busy || dirty, () => {
				setBusy( true );
				send( '', { onNotice, onData } ).finally( () =>
					setBusy( false )
				);
			} ) }
		>
			<Icon name="update" />
			<span className="barrio-button__text">
				{ busy
					? __( 'Retrying…', 'barrio-suite' )
					: __( 'Retry', 'barrio-suite' ) }
			</span>
		</button>
	);
}

// http verso un host che non è di questo computer né di una rete di sviluppo.
const insecure =
	/^\s*http:\/\/(?!(localhost|127\.[\d.]+|\[::1\]|[^/:]+\.(localhost|local|test))([:/]|\s*$))/i;

// Indirizzo, token e i tag in sospeso, nella card e nella messa online.
function Fields( { data, draft, set, dirty, onData, onNotice } ) {
	return (
		<>
			<Text
				label={ __( 'Address', 'barrio-suite' ) }
				help={ __(
					'Like https://www.example.com. In GraphQL the links of the SEO (canonical, JSON-LD, llms.txt) point here; images stay on WordPress.',
					'barrio-suite'
				) }
				type="url"
				value={ draft.url }
				onChange={ ( url ) => set( { ...draft, url } ) }
			/>
			{ insecure.test( draft.url ) && (
				<Notice
					notice={ {
						status: 'warning',
						message: __(
							'With http the token travels unencrypted, and anyone on the way can read it: use an https address.',
							'barrio-suite'
						),
					} }
				/>
			) }
			<Text
				label={ __( 'Revalidation token', 'barrio-suite' ) }
				help={ __(
					'Sent with each request to clear the cache. Write the same in the REVALIDATE_TOKEN variable of the frontend: then it refuses the requests without it.',
					'barrio-suite'
				) }
				value={ draft.token }
				onChange={ ( token ) => set( { ...draft, token } ) }
			/>
			{ data.pending > 0 && (
				<Notice
					notice={ {
						status: 'error',
						message: sprintf(
							/* translators: 1: number of cache tags, 2: date and time, 3: error message, for example "The frontend answered with the error 401". */
							_n(
								'%1$d cache tag did not reach the frontend (%2$s): it goes with the next change, or now with Retry. %3$s',
								'%1$d cache tags did not reach the frontend (%2$s): they go with the next change, or now with Retry. %3$s',
								data.pending,
								'barrio-suite'
							),
							data.pending,
							dateI18n(
								getSettings().formats.datetimeAbbreviated,
								new Date( data.failed * 1000 )
							),
							data.error
						),
						action: (
							<Retry
								dirty={ dirty }
								onNotice={ onNotice }
								onData={ onData }
							/>
						),
					} }
				/>
			) }
		</>
	);
}

const title = __( 'Headless frontend', 'barrio-suite' );
const description = __(
	'The site that shows the contents of WordPress through GraphQL. When something it shows changes, WordPress asks it to clear its cache at /api/revalidate/.',
	'barrio-suite'
);

const frontend = {
	id: 'frontend',
	load: () => apiFetch( { path: '/barrio/v1/frontend' } ),
	// error, pending e failed dicono quali tag il frontend non ha ricevuto: si mostrano, non si salvano.
	value: ( { url, token } ) => ( { url, token } ),
	save: ( draft ) =>
		apiFetch( { path: '/barrio/v1/frontend', method: 'PUT', data: draft } ),
};

export const frontendSection = {
	...frontend,
	Cards: ( props ) => (
		<Card
			className="barrio-wide"
			icon="cloud"
			title={ title }
			description={ description }
		>
			<Fields { ...props } />
			<Details title={ __( 'Clear the cache', 'barrio-suite' ) }>
				<Clear { ...props } />
			</Details>
		</Card>
	),
};

// Fatto con l'indirizzo salvato e nessun tag in sospeso (barrio-suite-wpgraphql): c'è solo con l'estensione.
export const frontendStep = {
	...frontend,
	icon: 'cloud',
	title,
	description,
	Fields,
};
