// La chat da WhatsApp, con l'estensione barrio-suite-whatsapp (window.barrioAdmin.whatsapp): nella scheda Agenti AI
// la chiave dell'instradatore, per chi gestisce gli agenti; nella Chat il numero del sito, che si vede e si collega
// solo lì.
import apiFetch from '@wordpress/api-fetch';
import { dateI18n, getSettings } from '@wordpress/date';
import { useEffect, useState } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';

import {
	Buttons,
	CancelButton,
	Card,
	Icon,
	Notice,
	Text,
	errorMessage,
	idle,
} from '../../../../assets/src/admin/ui.js';

const PATH = '/barrio/v1/whatsapp/link';

const until = ( pending ) =>
	dateI18n(
		getSettings().formats.datetimeAbbreviated,
		new Date( pending.expires * 1000 )
	);

const UnlinkButton = ( props ) => (
	<button type="button" className="barrio-button is-danger" { ...props }>
		<Icon name="trash" />
		<span className="barrio-button__text">
			{ __( 'Unlink', 'barrio-suite' ) }
		</span>
	</button>
);

const Phone = ( { linked, title, detail, children } ) => (
	<div className={ `barrio-account${ linked ? ' is-on' : '' }` }>
		<span className="barrio-account__icon">
			<Icon name={ linked ? 'yes-alt' : 'clock' } />
		</span>
		<div className="barrio-account__text">
			<strong>{ title }</strong>
			{ detail && <span>{ detail }</span> }
		</div>
		<Buttons>{ children }</Buttons>
	</div>
);

// La card WhatsApp, nella scheda Agenti AI: la chiave si incolla e parte con il Salva della pagina; Rimuovi chiave
// cambia subito.
function WhatsappCard( { data, draft, set, onData, onNotice } ) {
	const fail = ( error ) =>
		onNotice( { status: 'error', message: errorMessage( error ) } );
	const remove = () =>
		// eslint-disable-next-line no-alert -- conferma prima di un'azione che non si annulla.
		window.confirm(
			__(
				'Remove the key from this site? Its number is unlinked, and WhatsApp no longer reaches this site until you paste a key again.',
				'barrio-suite'
			)
		) &&
		apiFetch( { path: '/barrio/v1/whatsapp/settings', method: 'DELETE' } )
			.then( onData )
			.catch( fail );

	const connected = !! data.router;
	let title = __( 'No WhatsApp router yet', 'barrio-suite' );
	let detail = __(
		'Paste the connection key that the router gives when it adds this site.',
		'barrio-suite'
	);
	if ( draft.key ) {
		title = __( 'Connection key', 'barrio-suite' );
		detail = __( 'Save to connect it.', 'barrio-suite' );
	} else if ( connected ) {
		title = new URL( data.router ).host;
		detail = data.number
			? sprintf(
					/* translators: %s: phone number of the WhatsApp router. */
					__( 'Number %s', 'barrio-suite' ),
					data.number
				)
			: __( 'The number shows after the first link.', 'barrio-suite' );
	}

	return (
		<Card
			className="barrio-wide"
			icon="whatsapp"
			title={ __( 'WhatsApp', 'barrio-suite' ) }
			description={ __(
				'The user who links their number writes to the chat from WhatsApp, and the AI acts with their permissions and with the tools turned on for the chat. Messages go through Meta and the WhatsApp router of Hellobarrio before they reach this site.',
				'barrio-suite'
			) }
		>
			<div
				className={ `barrio-account${
					connected && ! draft.key ? ' is-on' : ''
				}` }
			>
				<span className="barrio-account__icon">
					<Icon
						name={
							connected && ! draft.key
								? 'yes-alt'
								: 'admin-network'
						}
					/>
				</span>
				<div className="barrio-account__text">
					<strong>{ title }</strong>
					<span>{ detail }</span>
				</div>
				{ draft.key && (
					<span className="barrio-badge is-warning">
						{ __( 'Not saved', 'barrio-suite' ) }
					</span>
				) }
				{ connected && ! draft.key && (
					<>
						<span className="barrio-badge is-success">
							{ __( 'Connected', 'barrio-suite' ) }
						</span>
						<button
							type="button"
							className="barrio-button is-danger"
							onClick={ remove }
						>
							<Icon name="trash" />
							<span className="barrio-button__text">
								{ __( 'Remove key', 'barrio-suite' ) }
							</span>
						</button>
					</>
				) }
			</div>
			{ data.proxy && (
				<Notice
					notice={ {
						status: 'warning',
						message: __(
							'PHP does not know that this site is in https, usually because of a proxy: the requests of the router are refused. Make the server pass HTTPS to PHP, or set it in wp-config.php from X-Forwarded-Proto.',
							'barrio-suite'
						),
					} }
				/>
			) }
			{ ! connected && (
				<Text
					label={ __( 'Connection key', 'barrio-suite' ) }
					type="password"
					autoComplete="new-password"
					value={ draft.key }
					onChange={ ( key ) => set( { key: key.trim() } ) }
				/>
			) }
		</Card>
	);
}

// Nella scheda Agenti AI, dopo gli strumenti: solo con l'estensione.
export const whatsappSection = {
	id: 'whatsapp',
	load: () => apiFetch( { path: '/barrio/v1/whatsapp/settings' } ),
	value: () => ( { key: '' } ),
	save: ( draft ) =>
		apiFetch( {
			path: '/barrio/v1/whatsapp/settings',
			method: 'PUT',
			data: draft,
		} ),
	Cards: WhatsappCard,
};

// In cima alla Chat, con la chiave dell'instradatore: il numero del sito, che chi usa la chat collega se il sito non ne
// ha, e scollega anche se è di un altro. Finché il telefono non tocca Collega lo stato si rilegge ogni 5 secondi.
export function WhatsappChat( { onError } ) {
	const [ status, setStatus ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	const [ phone, setPhone ] = useState( '' );
	const connected = !! window.barrioAdmin.whatsapp?.connected;
	useEffect( () => {
		if ( connected ) {
			apiFetch( { path: PATH } ).then( setStatus ).catch( onError );
		}
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps -- solo all'apertura.
	const waiting = !! status?.pending;
	const polling = waiting || !! status?.holder?.pending;
	useEffect( () => {
		if ( ! polling ) {
			return;
		}
		const timer = setInterval( () => {
			if ( document.hidden ) {
				return;
			}
			apiFetch( { path: PATH } )
				.then( ( next ) => {
					// Un numero collegato durante il giro è il tocco su Collega appena arrivato: si annuncia.
					if ( next.phone ) {
						setNotice( {
							status: 'success',
							message: __(
								'Linked: write to the AI on WhatsApp.',
								'barrio-suite'
							),
						} );
					}
					setStatus( next );
				} )
				.catch( () => {} );
		}, 5000 );
		return () => clearInterval( timer );
	}, [ polling ] );
	if ( ! status ) {
		return null;
	}

	const request = ( options ) => {
		setBusy( true );
		setNotice( null );
		return apiFetch( { path: PATH, ...options } )
			.then( ( next ) => {
				setStatus( next );
				setPhone( '' );
			} )
			.catch( ( error ) =>
				setNotice( { status: 'error', message: errorMessage( error ) } )
			)
			.finally( () => setBusy( false ) );
	};
	const unlink = () => request( { method: 'DELETE' } );
	const send = ( number ) =>
		request( { method: 'POST', data: { phone: number } } );
	const { holder } = status;

	return (
		<Card
			className="barrio-wide"
			icon="whatsapp"
			title={ __( 'WhatsApp', 'barrio-suite' ) }
			description={ [
				__(
					'Write to the AI from WhatsApp too, with your permissions: WhatsApp conversations stay on WhatsApp, and the AI remembers both.',
					'barrio-suite'
				),
				holder &&
					__(
						'The site has one WhatsApp number: to link yours, unlink this one first.',
						'barrio-suite'
					),
				! ( status.phone || holder ) &&
					__(
						'WhatsApp gets a message on your number: tap Link there, within 24 hours.',
						'barrio-suite'
					),
			]
				.filter( Boolean )
				.join( ' ' ) }
		>
			<Notice notice={ notice } />
			{ status.phone && (
				<Phone
					linked
					title={ status.phone }
					detail={
						status.number &&
						sprintf(
							/* translators: %s: phone number of the WhatsApp router. */
							__(
								'Linked: write to %s on WhatsApp.',
								'barrio-suite'
							),
							status.number
						)
					}
				>
					<UnlinkButton disabled={ busy } onClick={ unlink } />
				</Phone>
			) }
			{ waiting && (
				<Phone
					title={ status.pending.phone }
					detail={ sprintf(
						/* translators: %s: date and time. */
						__(
							'Confirm on WhatsApp: tap Link in the message, by %s.',
							'barrio-suite'
						),
						until( status.pending )
					) }
				>
					<CancelButton disabled={ busy } onClick={ unlink } />
					<button
						type="button"
						className="barrio-button"
						{ ...idle( busy, () => send( status.pending.phone ) ) }
					>
						<Icon name="arrow-right-alt" />
						<span className="barrio-button__text">
							{ __( 'Send again', 'barrio-suite' ) }
						</span>
					</button>
				</Phone>
			) }
			{ holder && (
				<Phone
					linked={ !! holder.phone }
					title={ holder.phone || holder.pending.phone }
					detail={
						holder.phone
							? sprintf(
									/* translators: %s: name of a user. */
									__( 'Linked by %s.', 'barrio-suite' ),
									holder.name
								)
							: sprintf(
									/* translators: 1: name of a user; 2: date and time. */
									__(
										'Added by %1$s, waiting for Link until %2$s.',
										'barrio-suite'
									),
									holder.name,
									until( holder.pending )
								)
					}
				>
					<UnlinkButton
						disabled={ busy }
						onClick={ () =>
							// eslint-disable-next-line no-alert -- per collegarlo di nuovo serve un altro messaggio su WhatsApp.
							window.confirm(
								sprintf(
									/* translators: %s: name of a user. */
									__(
										'Unlink the WhatsApp number of %s?',
										'barrio-suite'
									),
									holder.name
								)
							) && unlink()
						}
					/>
				</Phone>
			) }
			{ ! status.phone && ! waiting && ! holder && (
				<form
					onSubmit={ ( event ) => {
						event.preventDefault();
						send( phone );
					} }
				>
					<Text
						label={ __( 'Number', 'barrio-suite' ) }
						help={ __(
							'With the country code, like +39 347 123 4567.',
							'barrio-suite'
						) }
						type="tel"
						autoComplete="tel"
						required
						value={ phone }
						onChange={ setPhone }
						actions={
							<button
								type="submit"
								className="barrio-button is-primary"
								{ ...idle( busy ) }
							>
								<Icon name="whatsapp" />
								<span className="barrio-button__text">
									{ _x(
										'Link',
										'verb: a WhatsApp number',
										'barrio-suite'
									) }
								</span>
							</button>
						}
					/>
				</form>
			) }
		</Card>
	);
}
