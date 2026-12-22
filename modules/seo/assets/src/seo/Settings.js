// SEO → Impostazioni (manage_options): titoli e meta, indicizzazione con la sitemap, llms.txt e redirect, con un
// solo Salva (SettingsPage.js). L'organizzazione ha una scheda sua (Organization.js).
import apiFetch from '@wordpress/api-fetch';
import { Fragment, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { changes } from '../../../../../assets/src/admin/changes.js';
import {
	Card,
	Details,
	Fixed,
	Group,
	Icon,
	Notice,
	SectionHead,
	Select,
	Switches,
	Text,
	Toggle,
	errorMessage,
	idle,
} from '../../../../../assets/src/admin/ui.js';
import { AI_SETUP } from '../editor/Panel.js';
import { documentTitle } from '../title.js';
import { SeoText, SettingsPage, editable, main } from './SettingsPage.js';
import { MediaField, seoData } from './ui.js';

const { types, llms, sitemap, robots, ai, attachments } = seoData;

const SEPARATORS = [ '—', '–', '-', '|', '·', '•', '»', '/' ];

const LLMS = [
	[ 'include', __( 'Include, with the text', 'barrio-suite' ) ],
	[ 'links', __( 'Links only', 'barrio-suite' ) ],
	[ 'exclude', __( 'Leave out', 'barrio-suite' ) ],
].map( ( [ value, label ] ) => ( { value, label } ) );

// L'introduzione di llms.txt scritta dall'AI nella lingua scelta nella barra; spento finché l'AI non è configurata.
function GenerateIntro( { lang, onText, onNotice } ) {
	const [ busy, setBusy ] = useState( false );
	const run = () => {
		setBusy( true );
		onNotice( null );
		apiFetch( {
			path: '/barrio/v1/seo/generate/llms',
			method: 'POST',
			data: { lang },
		} )
			.then( ( result ) => onText( result.text ) )
			.catch( ( error ) =>
				onNotice( { status: 'error', message: errorMessage( error ) } )
			)
			.finally( () => setBusy( false ) );
	};
	return (
		<button
			type="button"
			className="barrio-button"
			{ ...idle( busy || ! ai, run ) }
		>
			<Icon name="lightbulb" />
			<span className="barrio-button__text">
				{ busy
					? __( 'Generating…', 'barrio-suite' )
					: __( 'Generate with AI', 'barrio-suite' ) }
			</span>
		</button>
	);
}

// Indicizza e segui, sotto i loro nomi una volta per gruppo.
const ROBOTS = [
	[ 'index', __( 'In results', 'barrio-suite' ) ],
	[ 'follow', __( 'Follow links', 'barrio-suite' ) ],
];

// La riga di un tipo, di una tassonomia o di un archivio, con il robots che ne risulta e cosa mette nella sitemap.
const robotsRow = ( key, label, value, onChange, inSitemap ) => ( {
	key,
	label,
	help: [
		`${ value.index ? 'index' : 'noindex' }, ${
			value.follow ? 'follow' : 'nofollow'
		}`,
		inSitemap,
	]
		.filter( Boolean )
		.join( ' · ' ),
	switches: Object.fromEntries(
		ROBOTS.map( ( [ name ] ) => [
			name,
			{
				checked: value[ name ],
				onChange: ( on ) => onChange( { ...value, [ name ]: on } ),
			},
		] )
	),
} );

const DESCRIPTION = {
	label: __( 'Default description', 'barrio-suite' ),
	help: __(
		'For the pages without a description, an excerpt or a text of their own. Search engines show about 160 characters.',
		'barrio-suite'
	),
};

const DefaultImage = ( { value, onChange } ) => (
	<MediaField
		label={ __( 'Default sharing image', 'barrio-suite' ) }
		help={ __(
			'Shown when a page without an image of its own is shared on Facebook, LinkedIn, WhatsApp or X. 1200 × 630 pixels is best.',
			'barrio-suite'
		) }
		value={ value }
		onChange={ onChange }
	/>
);

function SettingsCards( {
	saved,
	seo,
	site,
	lang,
	texts,
	setSeo,
	setSite,
	setText,
	onNotice,
} ) {
	const form = { lang, seo, setText };
	// I numeri della sitemap sono quelli salvati: si ricontano dopo ogni salvataggio.
	const [ counts, setCounts ] = useState( null );
	useEffect( () => {
		apiFetch( { path: '/barrio/v1/seo/settings/sitemap' } )
			.then( setCounts )
			.catch( ( error ) =>
				setCounts( { error: errorMessage( error ) } )
			);
	}, [ saved ] );

	// Un tipo indicizzato e seguito non si salva: una chiave assente vale già sì. Gli allegati invece hanno
	// un default loro (noindex) e restano sempre.
	const setRobots = ( group, name ) => ( value ) => {
		const next = { ...seo.index[ group ], [ name ]: value };
		if ( value.index && value.follow && 'attachment' !== name ) {
			delete next[ name ];
		}
		setSeo( 'index' )( { ...seo.index, [ group ]: next } );
	};
	const setArchive = ( name ) => ( value ) =>
		setSeo( 'index' )( {
			...seo.index,
			archives: { ...seo.index.archives, [ name ]: value },
		} );
	// Il valore di una chiave assente è type.llms (Llms::preset()).
	const setLlms = ( type ) => ( value ) => {
		const next = { ...seo.llms[ type.group ], [ type.name ]: value };
		if ( type.llms === value ) {
			delete next[ type.name ];
		}
		setSeo( 'llms' )( { ...seo.llms, [ type.group ]: next } );
	};
	const robotsOf = ( index, group, name ) => ( {
		index: true,
		follow: true,
		...index[ group ][ name ],
	} );
	// Fuori subito se non è indicizzato; il numero salvato se lo era già.
	const inSitemap = ( group, name ) => {
		if ( ! robotsOf( seo.index, group, name ).index ) {
			return __( 'not in the sitemap', 'barrio-suite' );
		}
		if ( ! robotsOf( saved.seo.index, group, name ).index ) {
			return __( 'in the sitemap after saving', 'barrio-suite' );
		}
		const count = counts?.counts?.[ group ][ name ];
		return (
			undefined !== count &&
			sprintf(
				/* translators: %d: number of addresses. */
				_n(
					'%d address in the sitemap',
					'%d addresses in the sitemap',
					count,
					'barrio-suite'
				),
				count
			)
		);
	};
	const groups = [
		[ 'post_types', __( 'Content types', 'barrio-suite' ) ],
		[ 'taxonomies', __( 'Taxonomies', 'barrio-suite' ) ],
	];

	return (
		<>
			<Card
				className="barrio-wide"
				icon="editor-textcolor"
				title={ __( 'Titles and meta', 'barrio-suite' ) }
				description={ __(
					'How the pages of the site look in search results and when they are shared. Each page can change its own in its SEO panel.',
					'barrio-suite'
				) }
			>
				<Fixed lang={ lang }>
					<Text
						label={ __( 'Site name', 'barrio-suite' ) }
						value={ site.title }
						onChange={ setSite( 'title' ) }
					/>
					<MediaField
						label={ __( 'Site icon', 'barrio-suite' ) }
						help={ __(
							'In the browser tabs and next to the site in Google. Square, at least 512 pixels wide.',
							'barrio-suite'
						) }
						value={ site.site_icon }
						onChange={ setSite( 'site_icon' ) }
					/>
					<Select
						label={ __( 'Title separator', 'barrio-suite' ) }
						value={ seo.title.separator }
						options={ Array.from(
							new Set( [ seo.title.separator, ...SEPARATORS ] )
						).map( ( value ) => ( { value, label: value } ) ) }
						onChange={ ( separator ) =>
							setSeo( 'title' )( { ...seo.title, separator } )
						}
					/>
					<Select
						label={ __( 'Title order', 'barrio-suite' ) }
						value={ seo.title.order }
						options={ [
							{
								value: 'page_site',
								label: __(
									'Page title, then site name',
									'barrio-suite'
								),
							},
							{
								value: 'site_page',
								label: __(
									'Site name, then page title',
									'barrio-suite'
								),
							},
						] }
						onChange={ ( order ) =>
							setSeo( 'title' )( { ...seo.title, order } )
						}
					/>
				</Fixed>
				<Group label={ __( 'Preview', 'barrio-suite' ) }>
					<div className="barrio-seo-google" aria-hidden="true">
						<span className="barrio-seo-google__site">
							{ site.title }
						</span>
						<span className="barrio-seo-google__url">
							{ new URL( window.location.href ).host }
						</span>
						<span className="barrio-seo-google__title">
							{ documentTitle(
								__( 'Page title', 'barrio-suite' ),
								{
									...seo.title,
									name: site.title,
								}
							) }
						</span>
						<span className="barrio-seo-google__description">
							{ texts.default_description }
						</span>
					</div>
				</Group>
				<SeoText
					form={ form }
					name="default_description"
					{ ...DESCRIPTION }
				/>
				<Fixed lang={ lang }>
					<DefaultImage
						value={ seo.default_image }
						onChange={ setSeo( 'default_image' ) }
					/>
				</Fixed>
			</Card>

			<Card
				className="barrio-wide"
				icon="visibility"
				title={ __( 'Indexing', 'barrio-suite' ) }
				description={ __(
					'What search engines may show and whose links they may follow. Each page can change it in its SEO panel; what is not shown is left out of the sitemap.',
					'barrio-suite'
				) }
			>
				<Fixed lang={ lang }>
					{ groups.map( ( [ group, title ] ) => (
						<Fragment key={ group }>
							<SectionHead title={ title } level={ 3 } />
							<Switches
								columns={ ROBOTS }
								rows={ [
									...types
										.filter(
											( type ) => type.group === group
										)
										.map( ( type ) =>
											robotsRow(
												type.name,
												type.label,
												robotsOf(
													seo.index,
													group,
													type.name
												),
												setRobots( group, type.name ),
												inSitemap( group, type.name )
											)
										),
									...( 'post_types' === group && attachments
										? [
												robotsRow(
													'attachment',
													__(
														'Attachment pages',
														'barrio-suite'
													),
													robotsOf(
														seo.index,
														'post_types',
														'attachment'
													),
													setRobots(
														'post_types',
														'attachment'
													)
												),
											]
										: [] ),
								] }
							/>
						</Fragment>
					) ) }
					<SectionHead
						title={ __( 'Archives', 'barrio-suite' ) }
						level={ 3 }
					/>
					<Switches
						columns={ ROBOTS }
						rows={ [
							robotsRow(
								'author',
								__( 'Authors', 'barrio-suite' ),
								seo.index.archives.author,
								setArchive( 'author' ),
								inSitemap( 'archives', 'author' )
							),
							robotsRow(
								'date',
								__( 'Dates', 'barrio-suite' ),
								seo.index.archives.date,
								setArchive( 'date' )
							),
						] }
					/>
				</Fixed>
				<Details
					title={ __( 'Sitemap', 'barrio-suite' ) }
					open={ ! sitemap.enabled || !! counts?.error }
				>
					<Group
						label={ __( 'Files', 'barrio-suite' ) }
						help={ [
							counts?.error ??
								( counts &&
									sprintf(
										/* translators: %d: number of addresses. */
										_n(
											'%d address in all.',
											'%d addresses in all.',
											counts.total,
											'barrio-suite'
										),
										counts.total
									) ),
							sitemap.enabled
								? __(
										'WordPress publishes it with only what is indexed and lists it in robots.txt: submit it in Google Search Console.',
										'barrio-suite'
									)
								: __(
										'WordPress does not publish it while the site asks search engines not to index it (Settings → Reading).',
										'barrio-suite'
									),
						]
							.filter( Boolean )
							.join( ' ' ) }
					>
						<div className="barrio-row">
							{ [ sitemap.enabled && sitemap.url, robots.url ]
								.filter( Boolean )
								.map( ( url ) => (
									<a
										key={ url }
										href={ url }
										target="_blank"
										rel="noreferrer"
									>
										{ url.split( '/' ).pop() }
									</a>
								) ) }
						</div>
					</Group>
				</Details>
				{ robots.file && (
					<Notice
						notice={ {
							status: 'warning',
							message: sprintf(
								/* translators: %s: line to add to robots.txt, with the address of the sitemap. */
								__(
									'The folder of the site has a robots.txt file: the server sends it instead of the one of WordPress, which lists the sitemap. Add the line "%s" to it, or delete it.',
									'barrio-suite'
								),
								`Sitemap: ${ sitemap.url }`
							),
						} }
					/>
				) }
			</Card>

			<Card
				className="barrio-wide"
				icon="media-text"
				title={ __( 'AI assistants', 'barrio-suite' ) }
				description={ __(
					'Two files that tell AI assistants such as ChatGPT, Gemini and Claude what the site is: llms.txt with a summary and the links, llms-full.txt also with the text of the pages. They are built from the contents, and what is not indexed is never included.',
					'barrio-suite'
				) }
			>
				<Fixed lang={ lang }>
					{ types.map( ( type ) => (
						<Select
							key={ `${ type.group }/${ type.name }` }
							label={ type.label }
							value={
								seo.llms[ type.group ][ type.name ] ?? type.llms
							}
							options={ LLMS }
							onChange={ setLlms( type ) }
						/>
					) ) }
				</Fixed>
				<SeoText
					form={ form }
					name="llms_intro"
					label={ __( 'Introduction', 'barrio-suite' ) }
					help={ [
						__(
							'At the beginning of both files, after the name of the site.',
							'barrio-suite'
						),
						! ai && AI_SETUP,
					]
						.filter( Boolean )
						.join( ' ' ) }
					actions={
						<GenerateIntro
							lang={ lang }
							onText={ setText( 'llms_intro' ) }
							onNotice={ onNotice }
						/>
					}
				/>
				<Details title="LLMs" open={ ! llms.length }>
					<Group
						label={ __( 'Files', 'barrio-suite' ) }
						help={
							! llms.length &&
							__(
								'WordPress does not publish them while the site asks search engines not to index it (Settings → Reading) or uses plain permalinks (Settings → Permalinks).',
								'barrio-suite'
							)
						}
					>
						<div className="barrio-row">
							{ llms.map( ( url ) => (
								<a
									key={ url }
									href={ url }
									target="_blank"
									rel="noreferrer"
								>
									{ url.split( '/' ).pop() }
								</a>
							) ) }
						</div>
					</Group>
				</Details>
			</Card>

			<Card
				className="barrio-wide"
				icon="randomize"
				title={ __( 'Redirects', 'barrio-suite' ) }
			>
				<Fixed lang={ lang }>
					<Toggle
						label={ __(
							'Create a redirect when an address changes',
							'barrio-suite'
						) }
						help={ __(
							'When the address of a published page or of a category changes, also by moving it under another one, the old address leads to the new one, with the pages below it. Useful above all with a headless frontend: WordPress alone already does it for posts.',
							'barrio-suite'
						) }
						checked={ seo.auto_redirects }
						onChange={ setSeo( 'auto_redirects' ) }
					/>
				</Fixed>
			</Card>
		</>
	);
}

export const Settings = () => (
	<SettingsPage
		title={ __( 'Settings', 'barrio-suite' ) }
		render={ ( form ) => <SettingsCards { ...form } /> }
	/>
);

// Nella guida alla messa online (assets/src/launch): fatto con la descrizione e l'immagine predefinite, il logo
// dell'organizzazione e il nome dell'azienda (Seo\Module::launch_steps()). Il nome si legge e si salva in Dati
// aziendali: con quel modulo spento il campo non c'è.
export const seoStep = {
	id: 'seo',
	icon: 'search',
	title: __( 'SEO', 'barrio-suite' ),
	description: __(
		'What search engines and social networks show for the pages without texts and images of their own, and the business behind the site.',
		'barrio-suite'
	),
	load: () =>
		Promise.all( [
			apiFetch( { path: '/barrio/v1/seo/settings' } ),
			seoData.company && apiFetch( { path: '/barrio/v1/company' } ),
		] ),
	value: ( [ data, company ] ) => {
		const settings = editable( data );
		return {
			default_image: settings.default_image,
			organization: settings.organization,
			texts: settings.texts,
			...( company && { name: company.name } ),
		};
	},
	save: ( draft, saved ) => {
		const { name, ...data } = changes( draft, saved );
		return Promise.all( [
			apiFetch( {
				path: '/barrio/v1/seo/settings',
				method: 'PUT',
				data,
			} ),
			undefined !== name &&
				apiFetch( {
					path: '/barrio/v1/company',
					method: 'PUT',
					data: { name },
				} ),
		] );
	},
	Fields: ( { draft, set } ) => {
		const setOrganization = ( name ) => ( value ) =>
			set( {
				...draft,
				organization: { ...draft.organization, [ name ]: value },
			} );
		return (
			<>
				<Text
					multiline
					{ ...DESCRIPTION }
					value={ draft.texts[ main ].default_description }
					onChange={ ( value ) =>
						set( {
							...draft,
							texts: {
								...draft.texts,
								[ main ]: {
									...draft.texts[ main ],
									default_description: value,
								},
							},
						} )
					}
				/>
				<DefaultImage
					value={ draft.default_image }
					onChange={ ( value ) =>
						set( { ...draft, default_image: value } )
					}
				/>
				{ 'name' in draft && (
					<Text
						label={ __( 'Name of the business', 'barrio-suite' ) }
						value={ draft.name }
						onChange={ ( value ) =>
							set( { ...draft, name: value } )
						}
					/>
				) }
				<MediaField
					label={ __( 'Logo', 'barrio-suite' ) }
					value={ draft.organization.logo }
					onChange={ setOrganization( 'logo' ) }
				/>
			</>
		);
	},
};
