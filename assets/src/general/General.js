// Pagina Impostazioni (Barrio → Settings, manage_options): le impostazioni di tutta la suite. Ogni
// sezione legge e salva con la sua rotta (load, save) e mostra le sue card; un solo Salva nella barra
// salva le sezioni cambiate, comprese quelle di extensions/Extensions.js.
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { AGENTS } from '../../../modules/agents/assets/src/Agents.js';
import { ALT } from '../../../modules/alt/assets/src/Alt.js';
import { ANALYTICS } from '../../../modules/analytics/assets/src/Analytics.js';
import { BANNERS } from '../../../modules/banners/assets/src/Banners.js';
import { BLOCKS } from '../../../modules/blocks/assets/src/Blocks.js';
import { CHATBOT } from '../../../modules/chatbot/assets/src/Chatbot.js';
import { COLUMNS } from '../../../modules/columns/assets/src/Columns.js';
import { COMPANY } from '../../../modules/company/assets/src/Company.js';
import { DUPLICATE } from '../../../modules/duplicate/assets/src/Duplicate.js';
import { FORMS } from '../../../modules/forms/assets/src/forms/FormsCard.js';
import { HOURS } from '../../../modules/hours/assets/src/Hours.js';
import { ORDERING } from '../../../modules/ordering/assets/src/Ordering.js';
import { PERFORMANCE } from '../../../modules/performance/assets/src/Performance.js';
import { POPUPS } from '../../../modules/popups/assets/src/Popups.js';
import { SEO } from '../../../modules/seo/assets/src/seo/SeoCard.js';
import { changes, merge, same } from '../admin/changes.js';
import {
	AllNone,
	Bar,
	Card,
	Loading,
	Notice,
	SaveButton,
	Toggle,
	errorMessage,
	useUnsavedWarning,
	validNumbers,
} from '../admin/ui.js';
import { settingsSections } from '../extensions/Extensions.js';
import { frontendSection } from './Frontend.js';
import { googleSection } from './Google.js';
import { smtpSection } from './Smtp.js';

// I nomi dei moduli di Modules::ALL (src/Modules.php).
const MODULES = {
	analytics: ANALYTICS,
	forms: FORMS,
	seo: {
		title: SEO.title,
		description: __(
			'Titles, descriptions, sitemap and redirects. With another SEO plugin active, such as Yoast or Rank Math, only the redirects.',
			'barrio-suite'
		),
	},
	alt: ALT,
	popups: POPUPS,
	banners: BANNERS,
	hours: HOURS,
	company: COMPANY,
	blocks: BLOCKS,
	ordering: ORDERING,
	duplicate: DUPLICATE,
	columns: COLUMNS,
	performance: {
		title: PERFORMANCE.title,
		description: __(
			'Modern image formats, faster navigation and a lighter page head, with what WordPress already provides.',
			'barrio-suite'
		),
	},
	agents: AGENTS,
	chatbot: CHATBOT,
};

// GET e PUT /barrio/v1/modules: per modulo, acceso o no. Cambiano il menu: dopo il salvataggio la
// pagina si ricarica.
const modulesSection = {
	id: 'modules',
	reload: true,
	load: () => apiFetch( { path: '/barrio/v1/modules' } ),
	value: ( data ) => data,
	save: ( draft, saved ) =>
		apiFetch( {
			path: '/barrio/v1/modules',
			method: 'PUT',
			data: changes( draft, saved ),
		} ),
	Cards: ( { draft, set } ) => (
		<Card
			className="barrio-wide"
			icon="screenoptions"
			title={ __( 'Modules', 'barrio-suite' ) }
			description={ __(
				'A module that is turned off disappears from the menu and from the site, but its data is kept: turn it on again to find everything as it was.',
				'barrio-suite'
			) }
			actions={
				<AllNone
					label={ __( 'Modules', 'barrio-suite' ) }
					onChange={ ( on ) =>
						set(
							Object.fromEntries(
								Object.keys( draft ).map( ( module ) => [
									module,
									on,
								] )
							)
						)
					}
				/>
			}
		>
			{ Object.entries( draft ).map( ( [ module, on ] ) => (
				<Toggle
					key={ module }
					label={ MODULES[ module ]?.title ?? module }
					help={ MODULES[ module ]?.description }
					checked={ on }
					onChange={ ( value ) =>
						set( { ...draft, [ module ]: value } )
					}
				/>
			) ) }
		</Card>
	),
};

// GET e PUT /barrio/v1/uninstall (src/Uninstall.php).
const uninstallSection = {
	id: 'uninstall',
	load: () => apiFetch( { path: '/barrio/v1/uninstall' } ),
	value: ( data ) => data.delete_data,
	save: ( draft ) =>
		apiFetch( {
			path: '/barrio/v1/uninstall',
			method: 'PUT',
			data: { delete_data: draft },
		} ),
	Cards: ( { draft, set } ) => (
		<Card
			className="barrio-wide"
			icon="trash"
			title={ __( 'Uninstall', 'barrio-suite' ) }
			description={ __(
				'Deactivating Barrio Suite never deletes anything. Deleting it from Plugins keeps the data too, unless you choose otherwise here.',
				'barrio-suite'
			) }
		>
			<Toggle
				label={ __(
					'Delete all data when Barrio Suite is deleted',
					'barrio-suite'
				) }
				help={ __(
					'Forms, entries with their files, popups, banners, redirects, the SEO data of the contents, settings and permissions of this site. It cannot be undone: export the entries you need first. Where WordPress asks for FTP access to change its files, the files of the entries stay in the uploads folder: delete them by hand.',
					'barrio-suite'
				) }
				checked={ draft }
				onChange={ set }
			/>
		</Card>
	),
};

const SECTIONS = [
	modulesSection,
	smtpSection,
	googleSection,
	// Solo con barrio-suite-wpgraphql, che ne ha i dati.
	...( window.barrioAdmin.frontend ? [ frontendSection ] : [] ),
	...settingsSections,
	uninstallSection,
];

// L'avviso da mostrare dopo la ricarica.
const RELOADED = 'barrio-settings-saved';
const SAVED = {
	status: 'success',
	message: __( 'Settings saved.', 'barrio-suite' ),
};

/**
 * Anche per la pagina di un modulo che ha solo impostazioni, come Prestazioni: le sue sezioni con la stessa barra.
 * save riceve i valori della pagina e quelli salvati, per chi manda solo le differenze.
 * Tools di una sezione va nella barra, prima di Salva; view è ciò che Tools e Cards scelgono e non si salva (la
 * lingua degli Orari). Una sezione senza load ha solo le sue card, come le Liste di Colonne; senza sezioni da
 * salvare non c'è Salva.
 *
 * @param {Object}   props
 * @param {string}   props.title
 * @param {Object[]} props.sections
 */
export function General( {
	title = __( 'Settings', 'barrio-suite' ),
	sections = SECTIONS,
} ) {
	// Per sezione: i dati salvati (null se non si sono potuti leggere) e quelli della pagina.
	const [ data, setData ] = useState( null );
	const [ draft, setDraft ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ view, setView ] = useState( {} );
	// draft com'è quando arriva la risposta di un salvataggio.
	const latest = useRef();
	latest.current = draft;
	// Salvata una sezione con reload, la pagina è da ricaricare.
	const stale = useRef( false );

	const fail = ( error ) =>
		setNotice( { status: 'error', message: errorMessage( error ) } );
	useEffect( () => {
		try {
			if ( window.sessionStorage.getItem( RELOADED ) ) {
				window.sessionStorage.removeItem( RELOADED );
				setNotice( SAVED );
			}
		} catch {}
	}, [] );
	useEffect( () => {
		// Una sezione che chi guarda non può leggere (gli aggiornamenti senza activate_plugins) non compare.
		Promise.all(
			sections.map( ( section ) =>
				( section.load?.() ?? Promise.resolve( {} ) ).catch(
					( error ) => {
						if ( 'rest_forbidden' !== error.code ) {
							fail( error );
						}
						return null;
					}
				)
			)
		).then( ( loaded ) => {
			const next = Object.fromEntries(
				sections.map( ( { id }, index ) => [ id, loaded[ index ] ] )
			);
			setData( next );
			setDraft(
				Object.fromEntries(
					sections.map( ( { id, value } ) => [
						id,
						next[ id ] && value?.( next[ id ] ),
					] )
				)
			);
		} );
		// sections va passato costante: un array nuovo a ogni render ricaricherebbe le sezioni all'infinito.
	}, [ sections ] );

	const changed = data
		? sections.filter(
				( { id, value } ) =>
					value &&
					data[ id ] &&
					! same( draft[ id ], value( data[ id ] ) )
			)
		: [];
	useUnsavedWarning( changed.length > 0 && ! busy );

	if ( ! data ) {
		return <Loading />;
	}

	const save = () => {
		if ( ! validNumbers() ) {
			return;
		}
		setBusy( true );
		setNotice( null );
		Promise.all(
			changed.map( ( { id, value, save: send } ) =>
				send( draft[ id ], value( data[ id ] ) )
			)
		)
			.then( ( responses ) => {
				stale.current ||= changed.some( ( { reload } ) => reload );
				// Con altro scritto durante il salvataggio si ricarica dopo il prossimo.
				if ( stale.current && same( latest.current, draft ) ) {
					try {
						window.sessionStorage.setItem( RELOADED, '1' );
					} catch {}
					window.location.reload();
					// Mai risolta: finché la pagina si ricarica resta occupata, senza l'avviso del browser.
					return new Promise( () => {} );
				}
				const saved = Object.fromEntries(
					changed.map( ( { id }, index ) => [
						id,
						responses[ index ],
					] )
				);
				setData( ( now ) => ( { ...now, ...saved } ) );
				setDraft( ( now ) => ( {
					...now,
					...Object.fromEntries(
						changed.map( ( { id, value } ) => [
							id,
							merge(
								now[ id ],
								draft[ id ],
								value( saved[ id ] )
							),
						] )
					),
				} ) );
				setNotice( SAVED );
			} )
			.catch( fail )
			.finally( () => setBusy( false ) );
	};

	return (
		<div className="barrio-stack">
			{ sections.some( ( { save: saves, Tools } ) => saves || Tools ) && (
				<Bar title={ title }>
					{ sections.map(
						( { id, Tools } ) =>
							Tools &&
							data[ id ] && (
								<Tools
									key={ id }
									data={ data[ id ] }
									view={ view }
									setView={ setView }
									onNotice={ setNotice }
								/>
							)
					) }
					{ sections.some( ( { save: saves } ) => saves ) && (
						<SaveButton
							busy={ busy }
							disabled={ ! changed.length }
							onClick={ save }
						/>
					) }
				</Bar>
			) }
			<Notice notice={ notice } onClose={ () => setNotice( null ) } />
			{ sections.map(
				( { id, Cards } ) =>
					data[ id ] && (
						<Cards
							key={ id }
							data={ data[ id ] }
							draft={ draft[ id ] }
							set={ ( value ) =>
								setDraft( ( now ) => ( {
									...now,
									[ id ]: value,
								} ) )
							}
							dirty={ changed.some(
								( section ) => section.id === id
							) }
							onData={ ( value ) =>
								setData( ( now ) => ( {
									...now,
									[ id ]: value,
								} ) )
							}
							onNotice={ setNotice }
							view={ view }
							setView={ setView }
						/>
					)
			) }
		</div>
	);
}
