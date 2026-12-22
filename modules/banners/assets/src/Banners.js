// La pagina Barrio → Banner (modules/banners/src/Module.php): l'elenco o, con ?banner=ID (o new), l'editor con
// l'anteprima. E la card della Bacheca. I testi si traducono come nel builder dei form (TextIn): nelle altre lingue un
// testo vuoto vale quello della lingua principale.
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import {
	LinkField,
	PeriodEditor,
	PeriodList,
	pageUrl,
} from '../../../../assets/src/admin/period.js';
import {
	Card,
	ModuleCard,
	errorMessage,
} from '../../../../assets/src/admin/ui.js';
import { textIn } from '../../../../assets/src/admin/i18n.js';
import { TextIn } from '../../../../assets/src/admin/texts.js';

// Anche nella card Moduli di Barrio → Impostazioni.
export const BANNERS = {
	icon: 'megaphone',
	title: __( 'Banners', 'barrio-suite' ),
	description: __( 'Announcements at the top of pages', 'barrio-suite' ),
	color: 'linear-gradient(135deg, #164e63, #0e7490)',
};

// Module::admin_data(), a chi gestisce i banner. Con il modulo spento manca.
const bannersData = window.barrioAdmin.banners;

const { languages } = window.barrioAdmin;
const [ main ] = languages;

const blank = () => ( {
	is_enabled: true,
	new_tab: false,
	starts_at: null,
	ends_at: null,
	i18n: { [ main ]: { text: '', link_url: null } },
} );

const textOf = ( banner ) =>
	( banner.i18n[ main ] ?? Object.values( banner.i18n )[ 0 ] )?.text ?? '';

// I testi dell'elenco e dell'editor (PeriodList e PeriodEditor).
const TEXTS = {
	column: __( 'Text', 'barrio-suite' ),
	title: __( 'Banners', 'barrio-suite' ),
	search: __( 'Search banners', 'barrio-suite' ),
	empty: __( 'No banners found.', 'barrio-suite' ),
	all: __( 'All banners', 'barrio-suite' ),
	add: __( 'New banner', 'barrio-suite' ),
	edit: __( 'Edit banner', 'barrio-suite' ),
	saved: __( 'Banner saved.', 'barrio-suite' ),
	period: __(
		'With more banners on, the most recent one shows up.',
		'barrio-suite'
	),
	duplicated: __( 'Banner duplicated: the copy is off.', 'barrio-suite' ),
	on: ( n ) =>
		sprintf(
			/* translators: %d: number of banners turned on. */
			_n(
				'%d banner turned on.',
				'%d banners turned on.',
				n,
				'barrio-suite'
			),
			n
		),
	off: ( n ) =>
		sprintf(
			/* translators: %d: number of banners turned off. */
			_n(
				'%d banner turned off.',
				'%d banners turned off.',
				n,
				'barrio-suite'
			),
			n
		),
	confirm: ( n ) =>
		sprintf(
			/* translators: %d: number of banners to delete. */
			_n(
				'Delete %d banner permanently?',
				'Delete %d banners permanently?',
				n,
				'barrio-suite'
			),
			n
		),
	deleted: ( n ) =>
		sprintf(
			/* translators: %d: number of banners deleted. */
			_n(
				'%d banner deleted.',
				'%d banners deleted.',
				n,
				'barrio-suite'
			),
			n
		),
};

// Una finestra del browser con il banner in cima a una pagina finta, come nel prototipo. Il banner ha l'HTML di
// Module::html(), lo stile e lo script del sito (Module::admin_data()): scorre se non ci sta, e si ferma allo stesso modo.
function Preview( { banner, lang } ) {
	const ref = useRef();
	const { text, link_url: link } = textIn( banner, lang, main );
	// Lo script cambia il banner senza che React lo sappia: a ogni testo un banner nuovo.
	const key = JSON.stringify( [ text, !! link ] );
	useEffect( () => {
		let current = true;
		let stop;
		import( /* webpackIgnore: true */ bannersData.script ).then(
			( { start } ) => {
				if ( current ) {
					stop = start( ref.current );
				}
			}
		);
		return () => {
			current = false;
			stop?.();
		};
	}, [ key ] );
	const Body = link ? 'a' : 'div';
	return (
		<Card icon="visibility" title={ __( 'Preview', 'barrio-suite' ) }>
			<div className="barrio-browser" aria-hidden="true">
				<div className="barrio-browser__bar">
					<span />
					<span />
					<span />
					<span className="barrio-browser__url" />
				</div>
				<div key={ key } ref={ ref } className="barrio-banner">
					<Body
						className="barrio-banner__body"
						href={ link ? '#' : undefined }
						tabIndex={ -1 }
						onClick={ ( event ) => event.preventDefault() }
					>
						<span className="barrio-banner__track">
							<span className="barrio-banner__text">
								{ text ||
									__(
										'The text of the banner',
										'barrio-suite'
									) }
							</span>
						</span>
					</Body>
					<button
						type="button"
						className="barrio-banner__pause"
						tabIndex={ -1 }
						hidden
					>
						<svg
							viewBox="0 0 24 24"
							width="16"
							height="16"
							fill="currentColor"
						>
							<path d="M7 5h3v14H7zM14 5h3v14h-3z" />
							<path d="M8 5v14l11-7z" />
						</svg>
					</button>
				</div>
				<div className="barrio-browser__page">
					<span />
					<span />
					<span />
				</div>
			</div>
		</Card>
	);
}

const BannerEditor = ( { id } ) => (
	<PeriodEditor
		name="banners"
		label={ textOf }
		id={ id }
		blank={ blank }
		check={ ( { i18n } ) =>
			i18n[ main ]?.text.trim()
				? null
				: __( 'Write the text of the banner.', 'barrio-suite' )
		}
		texts={ TEXTS }
		content={ ( { item: banner, lang, setItem } ) => (
			<Card icon="text" title={ __( 'Content', 'barrio-suite' ) }>
				<TextIn
					item={ banner }
					lang={ lang }
					name="text"
					label={ __( 'Text', 'barrio-suite' ) }
					maxLength={ 255 }
					onChange={ setItem }
				/>
				<LinkField
					item={ banner }
					lang={ lang }
					label={ __( 'Link', 'barrio-suite' ) }
					help={ __(
						'Optional: the whole banner leads here.',
						'barrio-suite'
					) }
					newTab={ ( item ) => item.new_tab }
					withNewTab={ ( item, on ) => ( { ...item, new_tab: on } ) }
					onChange={ setItem }
				/>
			</Card>
		) }
		preview={ ( { item, lang } ) => (
			<Preview banner={ item } lang={ lang } />
		) }
	/>
);

// La pagina Banner: l'elenco o l'editor, secondo ?banner=.
export function BannersTab() {
	const param = new URLSearchParams( window.location.search ).get( 'banner' );
	if ( 'new' === param ) {
		return <BannerEditor />;
	}
	return /^[1-9]\d*$/.test( param ?? '' ) ? (
		<BannerEditor id={ Number( param ) } />
	) : (
		<PeriodList name="banners" label={ textOf } texts={ TEXTS } />
	);
}

// Nella Bacheca: quelli attivi ora, i programmati e tutti.
export function BannersCard() {
	const [ banners, setBanners ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	useEffect( () => {
		if ( bannersData ) {
			apiFetch( { path: '/barrio/v1/banners' } )
				.then( setBanners )
				.catch( ( error ) =>
					setNotice( {
						status: 'error',
						message: errorMessage( error ),
					} )
				);
		}
	}, [] );
	if ( ! bannersData ) {
		return null;
	}
	const count = ( status ) =>
		banners.filter( ( banner ) => banner.status === status ).length;
	return (
		<ModuleCard
			module={ BANNERS }
			notice={ notice }
			stats={
				banners && [
					// Il sito ne mostra uno solo, il più recente.
					[
						__( 'Active now', 'barrio-suite' ),
						Math.min( 1, count( 'active' ) ),
					],
					[ __( 'Scheduled', 'barrio-suite' ), count( 'scheduled' ) ],
					[ __( 'All banners', 'barrio-suite' ), banners.length ],
				]
			}
			actions={ [
				[ BANNERS.title, pageUrl( 'banners' ), BANNERS.icon ],
				[
					__( 'New banner', 'barrio-suite' ),
					pageUrl( 'banners', 'new' ),
					'plus-alt2',
				],
			] }
		/>
	);
}
