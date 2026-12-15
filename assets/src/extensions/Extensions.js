// Pagina Estensioni (Barrio → Extensions): le estensioni pubblicate nelle release GitHub
// (src/Extensions.php), ognuna un plugin separato, con installa, attiva, disattiva e aggiorna. Lo zip
// di un'estensione si può anche caricare da WordPress, e gli aggiornamenti compaiono anche in
// Bacheca → Aggiornamenti. Questo file dipende dal branch, come src/Extensions.php: in con-updater porta
// anche gli aggiornamenti (Updates.js) nella messa online e nelle Impostazioni.
import apiFetch from '@wordpress/api-fetch';
import {
	createInterpolateElement,
	useEffect,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { pageUrl } from '../../../modules/forms/assets/src/ui.js';
import {
	Bar,
	Buttons,
	Card,
	Icon,
	Loading,
	Notice,
	Search,
	errorMessage,
	iconOf,
} from '../admin/ui.js';
import { newer, updatesSection, updatesStep } from './Updates.js';

// Le icone delle estensioni (iconOf): il catalogo ha anche quelle non installate. I loghi sono di Simple Icons (CC0).
const ICONS = {
	'barrio-suite-acf': 'editor-table',
	'barrio-suite-hubspot':
		'M18.164 7.93V5.084a2.198 2.198 0 001.267-1.978v-.067A2.2 2.2 0 0017.238.845h-.067a2.2 2.2 0 00-2.193 2.193v.067a2.196 2.196 0 001.252 1.973l.013.006v2.852a6.22 6.22 0 00-2.969 1.31l.012-.01-7.828-6.095A2.497 2.497 0 104.3 4.656l-.012.006 7.697 5.991a6.176 6.176 0 00-1.038 3.446c0 1.343.425 2.588 1.147 3.607l-.013-.02-2.342 2.343a1.968 1.968 0 00-.58-.095h-.002a2.033 2.033 0 102.033 2.033 1.978 1.978 0 00-.1-.595l.005.014 2.317-2.317a6.247 6.247 0 104.782-11.134l-.036-.005zm-.964 9.378a3.206 3.206 0 113.215-3.207v.002a3.206 3.206 0 01-3.207 3.207z',
	'barrio-suite-mailchimp':
		'M11.267 0C6.791-.015-1.82 10.246 1.397 12.964l.79.669a3.88 3.88 0 0 0-.22 1.792c.084.84.518 1.644 1.22 2.266.666.59 1.542.964 2.392.964 1.406 3.24 4.62 5.228 8.386 5.34 4.04.12 7.433-1.776 8.854-5.182.093-.24.488-1.316.488-2.267 0-.956-.54-1.352-.885-1.352-.01-.037-.078-.286-.172-.586-.093-.3-.19-.51-.19-.51.375-.563.382-1.065.332-1.35-.053-.353-.2-.653-.496-.964-.296-.311-.902-.63-1.753-.868l-.446-.124c-.002-.019-.024-1.053-.043-1.497-.014-.32-.042-.822-.197-1.315-.186-.668-.508-1.253-.911-1.627 1.112-1.152 1.806-2.422 1.804-3.511-.003-2.095-2.576-2.729-5.746-1.416l-.672.285A678.22 678.22 0 0 0 12.7.504C12.304.159 11.817.002 11.267 0zm.073.873c.166 0 .322.019.465.058.297.084 1.28 1.224 1.28 1.224s-1.826 1.013-3.52 2.426c-2.28 1.757-4.005 4.311-5.037 7.082-.811.158-1.526.618-1.963 1.253-.261-.218-.748-.64-.834-.804-.698-1.326.761-3.902 1.781-5.357C5.834 3.44 9.37.867 11.34.873zm3.286 3.273c.04-.002.06.05.028.074-.143.11-.299.26-.413.414a.04.04 0 0 0 .031.064c.659.004 1.587.235 2.192.574.041.023.012.103-.034.092-.915-.21-2.414-.369-3.97.01-1.39.34-2.45.863-3.224 1.426-.04.028-.086-.023-.055-.06.896-1.035 1.999-1.935 2.987-2.44.034-.018.07.019.052.052-.079.143-.23.447-.278.678-.007.035.032.063.062.042.615-.42 1.684-.868 2.622-.926zm3.023 3.205l.056.001a.896.896 0 0 1 .456.146c.534.355.61 1.216.638 1.845.015.36.059 1.229.074 1.478.034.571.184.651.487.751.17.057.33.098.563.164.706.198 1.125.4 1.39.658.157.162.23.333.253.497.083.608-.472 1.36-1.942 2.041-1.607.746-3.557.935-4.904.785l-.471-.053c-1.078-.145-1.693 1.247-1.046 2.201.417.615 1.552 1.015 2.688 1.015 2.604 0 4.605-1.111 5.35-2.072a.987.987 0 0 0 .06-.085c.036-.055.006-.085-.04-.054-.608.416-3.31 2.069-6.2 1.571 0 0-.351-.057-.672-.182-.255-.1-.788-.344-.853-.891 2.333.72 3.801.039 3.801.039a.072.072 0 0 0 .042-.072.067.067 0 0 0-.074-.06s-1.911.283-3.718-.378c.197-.64.72-.408 1.51-.345a11.045 11.045 0 0 0 3.647-.394c.818-.234 1.892-.697 2.727-1.356.281.618.38 1.299.38 1.299s.219-.04.4.073c.173.106.299.326.213.895-.176 1.063-.628 1.926-1.387 2.72a5.714 5.714 0 0 1-1.666 1.244c-.34.18-.704.334-1.087.46-2.863.935-5.794-.093-6.739-2.3a3.545 3.545 0 0 1-.189-.522c-.403-1.455-.06-3.2 1.008-4.299.065-.07.132-.153.132-.256 0-.087-.055-.179-.102-.243-.374-.543-1.669-1.466-1.409-3.254.187-1.284 1.31-2.189 2.357-2.135.089.004.177.01.266.015.453.027.85.085 1.223.1.625.028 1.187-.063 1.853-.618.225-.187.405-.35.71-.401.028-.005.092-.028.215-.028zm.022 2.18a.42.42 0 0 0-.06.005c-.335.054-.347.468-.228 1.04.068.32.187.595.32.765.175-.02.343-.022.498 0 .089-.205.104-.557.024-.942-.112-.535-.261-.872-.554-.868zm-3.66 1.546a1.724 1.724 0 0 0-1.016.326c-.16.117-.311.28-.29.378.008.032.031.056.088.063.131.015.592-.217 1.122-.25.374-.023.684.094.923.2.239.104.386.173.443.113.037-.038.026-.11-.031-.204-.118-.192-.36-.387-.618-.497a1.601 1.601 0 0 0-.621-.129zm4.082.81c-.171-.003-.313.186-.317.42-.004.236.131.43.303.432.172.003.314-.185.318-.42.004-.236-.132-.429-.304-.432zm-3.58.172c-.05 0-.102.002-.155.008-.311.05-.483.152-.593.247-.094.082-.152.173-.152.237a.075.075 0 0 0 .075.076c.07 0 .228-.063.228-.063a1.98 1.98 0 0 1 1.001-.104c.157.018.23.027.265-.026.01-.016.022-.049-.01-.1-.063-.103-.311-.269-.66-.275zm2.26.4c-.127 0-.235.051-.283.148-.075.154.035.363.246.466.21.104.443.063.52-.09.075-.155-.035-.364-.246-.467a.542.542 0 0 0-.237-.058zm-11.635.024c.048 0 .098 0 .149.003.73.04 1.806.6 2.052 2.19.217 1.41-.128 2.843-1.449 3.069-.123.02-.248.029-.374.026-1.22-.033-2.539-1.132-2.67-2.435-.145-1.44.591-2.548 1.894-2.811.117-.024.252-.04.398-.042zm-.07.927a1.144 1.144 0 0 0-.847.364c-.38.418-.439.988-.366 1.19.027.073.07.094.1.098.064.008.16-.039.22-.2a1.2 1.2 0 0 0 .017-.052 1.58 1.58 0 0 1 .157-.37.689.689 0 0 1 .955-.199c.266.174.369.5.255.81-.058.161-.154.469-.133.721.043.511.357.717.64.738.274.01.466-.143.515-.256.029-.067.005-.107-.011-.125-.043-.053-.113-.037-.18-.021a.638.638 0 0 1-.16.022.347.347 0 0 1-.294-.148c-.078-.12-.073-.3.013-.504.011-.028.025-.058.04-.092.138-.308.368-.825.11-1.317-.195-.37-.513-.602-.894-.65a1.135 1.135 0 0 0-.138-.01z',
	'barrio-suite-mcp': 'superhero-alt',
	'barrio-suite-migration': 'migrate',
	'barrio-suite-recaptcha': 'shield',
	'barrio-suite-whatsapp': 'whatsapp',
	'barrio-suite-wpgraphql':
		'M12.002 0a2.138 2.138 0 1 0 0 4.277 2.138 2.138 0 1 0 0-4.277zm8.54 4.931a2.138 2.138 0 1 0 0 4.277 2.138 2.138 0 1 0 0-4.277zm0 9.862a2.138 2.138 0 1 0 0 4.277 2.138 2.138 0 1 0 0-4.277zm-8.54 4.931a2.138 2.138 0 1 0 0 4.276 2.138 2.138 0 1 0 0-4.276zm-8.542-4.93a2.138 2.138 0 1 0 0 4.276 2.138 2.138 0 1 0 0-4.277zm0-9.863a2.138 2.138 0 1 0 0 4.277 2.138 2.138 0 1 0 0-4.277zm8.542-3.378L2.953 6.777v10.448l9.049 5.224 9.047-5.224V6.777zm0 1.601 7.66 13.27H4.34zm-1.387.371L3.97 15.037V7.363zm2.774 0 6.646 3.838v7.674zM5.355 17.44h13.293l-6.646 3.836z',
	'barrio-suite-wpml': 'translation',
};

// Passaggi della messa online (assets/src/launch) e sezioni delle Impostazioni (assets/src/general).
export const launchSteps = [ updatesStep ];
export const settingsSections = [ updatesSection ];

const DONE = {
	install: ( name ) =>
		/* translators: %s: extension name. */
		sprintf( __( '%s installed and activated.', 'barrio-suite' ), name ),
	update: ( name ) =>
		/* translators: %s: extension name. */
		sprintf( __( '%s updated.', 'barrio-suite' ), name ),
	activate: ( name ) =>
		/* translators: %s: extension name. */
		sprintf( __( '%s activated.', 'barrio-suite' ), name ),
	deactivate: ( name ) =>
		/* translators: %s: extension name. */
		sprintf( __( '%s deactivated.', 'barrio-suite' ), name ),
	delete: ( name ) =>
		/* translators: %s: extension name. */
		sprintf( __( '%s deleted.', 'barrio-suite' ), name ),
};

// "Mailchimp" e non "Barrio Suite Mailchimp", come nelle Impostazioni e nel builder: la pagina è già di Barrio Suite.
const short = ( name ) => name.replace( /^Barrio Suite /, '' );

export function Extensions() {
	const [ data, setData ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	// L'azione in corso, come "mailchimp-install", o "refresh".
	const [ busy, setBusy ] = useState( null );
	const [ search, setSearch ] = useState( '' );

	const request = ( kind, options, message ) => {
		setBusy( kind );
		setNotice( null );
		apiFetch( options )
			.then( ( response ) => {
				setData( response );
				if ( message ) {
					setNotice( { status: 'success', message } );
				}
			} )
			.catch( ( error ) =>
				setNotice( { status: 'error', message: errorMessage( error ) } )
			)
			.finally( () => setBusy( null ) );
	};
	useEffect( () => {
		request( 'load', { path: '/barrio/v1/extensions' } );
	}, [] );

	if ( ! data ) {
		return notice ? <Notice notice={ notice } /> : <Loading />;
	}

	const act = ( extension, action ) =>
		request(
			`${ extension.slug }-${ action }`,
			{
				path: `/barrio/v1/extensions/${ extension.slug }`,
				method: 'POST',
				data: { action },
			},
			DONE[ action ]( short( extension.name ) )
		);
	// Elimina chiede conferma: non si annulla.
	const confirmed = ( extension, action ) =>
		'delete' !== action ||
		// eslint-disable-next-line no-alert -- conferma prima di un'azione che non si annulla.
		window.confirm(
			sprintf(
				/* translators: %s: extension name. */
				__(
					'Delete %s? Its files are removed from the site; you can install it again from this page.',
					'barrio-suite'
				),
				short( extension.name )
			)
		);
	// Ogni azione con la sua icona: nelle card stanno nello stesso posto.
	const button = ( extension, action, label, icon, style = '' ) => {
		const text =
			`${ extension.slug }-${ action }` === busy
				? __( 'Please wait…', 'barrio-suite' )
				: label;
		return (
			<button
				type="button"
				className={ `barrio-button ${ style }` }
				// Con il nome dell'estensione: i bottoni delle card sono uguali.
				aria-label={ `${ text } ${ short( extension.name ) }` }
				disabled={ !! busy }
				onClick={ () =>
					confirmed( extension, action ) && act( extension, action )
				}
			>
				<Icon name={ icon } />
				<span className="barrio-button__text">{ text }</span>
			</button>
		);
	};
	const term = search.trim().toLowerCase();
	const found = data.extensions.filter( ( extension ) =>
		`${ extension.name } ${ extension.description }`
			.toLowerCase()
			.includes( term )
	);

	return (
		<div className="barrio-stack">
			<Bar title={ __( 'Extensions', 'barrio-suite' ) }>
				<div className="barrio-bar__tools">
					<Search
						label={ __( 'Search extensions', 'barrio-suite' ) }
						value={ search }
						onChange={ setSearch }
					/>
				</div>
				<Buttons>
					{ data.can_install && (
						<a className="barrio-button" href={ data.upload_url }>
							<Icon name="upload" />
							<span className="barrio-button__text">
								{ __( 'Upload a zip', 'barrio-suite' ) }
							</span>
						</a>
					) }
					<button
						type="button"
						className="barrio-button"
						disabled={ !! busy }
						onClick={ () =>
							request( 'refresh', {
								path: '/barrio/v1/extensions?refresh=1',
							} )
						}
					>
						<Icon name="update" />
						<span className="barrio-button__text">
							{ 'refresh' === busy
								? __( 'Checking…', 'barrio-suite' )
								: __( 'Check for updates', 'barrio-suite' ) }
						</span>
					</button>
				</Buttons>
			</Bar>
			<Notice notice={ notice } onClose={ () => setNotice( null ) } />
			<Notice
				notice={
					data.error && { status: 'error', message: data.error }
				}
			/>
			<p className="barrio-field__help">
				{ __(
					'Every extension is a separate plugin: it can also be deactivated or deleted from Plugins.',
					'barrio-suite'
				) }
				{ window.barrioAdmin.forms && ' ' }
				{ window.barrioAdmin.forms &&
					createInterpolateElement(
						__(
							'The account settings of the forms integrations, like API keys, are in <a>Forms → Settings</a>; each form chooses in its Integrations tab whether to use one and how.',
							'barrio-suite'
						),
						// eslint-disable-next-line jsx-a11y/anchor-has-content -- il testo arriva da createInterpolateElement.
						{ a: <a href={ pageUrl( { tab: 'settings' } ) } /> }
					) }
			</p>
			{ found.map( ( extension ) => {
				const update =
					extension.installed &&
					extension.version &&
					newer( extension.version, extension.installed );
				let status = sprintf(
					/* translators: %s: version number, for example 0.2.0. */
					__( 'Not installed. Latest version: %s.', 'barrio-suite' ),
					extension.version
				);
				if ( extension.installed ) {
					status = update
						? sprintf(
								/* translators: 1: installed version; 2: available version. */
								__(
									'Version %1$s installed. Version %2$s is available.',
									'barrio-suite'
								),
								extension.installed,
								extension.version
							)
						: sprintf(
								/* translators: %s: installed version. */
								__( 'Version %s installed.', 'barrio-suite' ),
								extension.installed
							);
				}
				return (
					<Card
						key={ extension.slug }
						className="barrio-wide"
						icon={ iconOf( ICONS[ extension.slug ] ) }
						title={ short( extension.name ) }
						description={ extension.description }
						actions={
							<>
								{ extension.active && (
									<span className="barrio-badge is-success">
										{ __( 'Active', 'barrio-suite' ) }
									</span>
								) }
								{ ! extension.installed &&
									data.can_install &&
									button(
										extension,
										'install',
										__(
											'Install and activate',
											'barrio-suite'
										),
										'download',
										'is-primary'
									) }
								{ extension.active &&
									button(
										extension,
										'deactivate',
										__( 'Deactivate', 'barrio-suite' ),
										'controls-pause'
									) }
								{ /* Prima delle altre: la principale resta per ultima. */ }
								{ extension.installed &&
									! extension.active &&
									data.can_delete &&
									button(
										extension,
										'delete',
										__( 'Delete', 'barrio-suite' ),
										'trash',
										'is-danger'
									) }
								{ extension.installed &&
									! extension.active &&
									button(
										extension,
										'activate',
										__( 'Activate', 'barrio-suite' ),
										'controls-play',
										update ? '' : 'is-primary'
									) }
								{ update &&
									data.can_update &&
									button(
										extension,
										'update',
										__( 'Update', 'barrio-suite' ),
										'update',
										'is-primary'
									) }
							</>
						}
					>
						<p className="barrio-field__help">{ status }</p>
					</Card>
				);
			} ) }
			{ ! found.length && (
				<Card
					description={
						data.extensions.length
							? __( 'No extensions found.', 'barrio-suite' )
							: __(
									'No extensions are available yet.',
									'barrio-suite'
								)
					}
				/>
			) }
		</div>
	);
}
