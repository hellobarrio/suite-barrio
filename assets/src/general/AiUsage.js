// I consumi e i limiti dell'AI (src/AiUsage.php), nella Panoramica e nelle Impostazioni di Barrio → AI, agli
// amministratori. Il periodo è nella barra, come in Statistiche.
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';

import { ALT } from '../../../modules/alt/assets/src/Alt.js';
import {
	Chart,
	PERIODS,
	daysBefore,
	formatNumber,
} from '../../../modules/analytics/assets/src/Analytics.js';
import { CHATBOT } from '../../../modules/chatbot/assets/src/Chatbot.js';
import { SEO } from '../../../modules/seo/assets/src/seo/SeoCard.js';
import { changes } from '../admin/changes.js';
import {
	Card,
	Icon,
	Loading,
	Notice,
	Picker,
	Text,
	errorMessage,
} from '../admin/ui.js';

// Le chiavi di AiUsage::FEATURES.
const FEATURES = {
	chatbot: CHATBOT,
	chat: { icon: 'format-chat', title: __( 'Chat', 'barrio-suite' ) },
	alt: ALT,
	seo: SEO,
};

// Le quattro misure: i numeri in alto e le righe delle card delle funzioni.
const METRICS = [
	[ 'requests', __( 'Requests', 'barrio-suite' ) ],
	[ 'automatic', _x( 'Automatic', 'requests to Google AI', 'barrio-suite' ) ],
	[ 'input', __( 'Input tokens', 'barrio-suite' ) ],
	[ 'output', __( 'Output tokens', 'barrio-suite' ) ],
];

// Come AiUsage::MAX.
const MAX = 1000000;

export const monthTotal = ( month ) =>
	Object.values( month ).reduce( ( total, requests ) => total + requests, 0 );

// La somma di una misura nei punti e nelle funzioni dati.
const sum = ( points, names, key ) =>
	points.reduce(
		( total, point ) =>
			names.reduce(
				( partial, name ) => partial + point[ name ][ key ],
				total
			),
		0
	);

/**
 * Come la Panoramica di Statistiche: i numeri del periodo, l'andamento delle richieste e una card per funzione, con la
 * sua parte di ogni misura. Una richiesta sola per periodo.
 *
 * @param {Object} props
 * @param {string} props.from
 * @param {string} props.to
 * @param {number} props.wait I millisecondi prima della richiesta.
 */
function Usage( { from, to, wait } ) {
	const [ usage, setUsage ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const valid = from && to && from <= to;
	useEffect( () => {
		if ( ! valid ) {
			return;
		}
		let current = true;
		setUsage( null );
		setNotice( null );
		// Mentre si scrive una data di Personalizzato parte una sola richiesta.
		const timer = setTimeout(
			() =>
				apiFetch( {
					path: `/barrio/v1/ai/usage?${ new URLSearchParams( {
						from,
						to,
					} ) }`,
				} )
					.then( ( data ) => current && setUsage( data ) )
					.catch(
						( error ) =>
							current &&
							setNotice( {
								status: 'error',
								message: errorMessage( error ),
							} )
					),
			wait
		);
		return () => {
			current = false;
			clearTimeout( timer );
		};
	}, [ from, to ] ); // eslint-disable-line react-hooks/exhaustive-deps -- wait cambia solo con il periodo, che cambia le date.

	if ( ! valid || notice ) {
		return (
			<Notice
				notice={
					valid
						? notice
						: {
								status: 'info',
								message: __(
									'Choose two dates, the second not before the first.',
									'barrio-suite'
								),
							}
				}
			/>
		);
	}
	const names = Object.keys( FEATURES );
	const total = ( key ) => sum( usage.points, names, key );
	// Anche una funzione spenta, se nel periodo ha lavorato.
	const active =
		usage &&
		names.filter( ( name ) =>
			METRICS.some( ( [ key ] ) => sum( usage.points, [ name ], key ) )
		);
	const curves = active?.filter( ( name ) =>
		sum( usage.points, [ name ], 'requests' )
	);
	return (
		<>
			<dl className="barrio-numbers">
				{ METRICS.map( ( [ key, label ] ) => (
					<div key={ key } className="barrio-number">
						<dt>{ label }</dt>
						<dd>
							<strong>
								{ usage ? formatNumber( total( key ) ) : '—' }
							</strong>
						</dd>
					</div>
				) ) }
			</dl>
			<Card icon="chart-line" title={ __( 'Trend', 'barrio-suite' ) }>
				{ usage ? (
					<Chart
						trend={ {
							unit: usage.unit,
							points: usage.points.map( ( point ) => ( {
								date: point.date,
								requests: 0,
								...Object.fromEntries(
									names.map( ( name ) => [
										name,
										point[ name ].requests,
									] )
								),
							} ) ),
						} }
						// Una curva per funzione con richieste; senza, la linea a zero.
						series={
							curves.length
								? curves.map( ( name ) => [
										name,
										FEATURES[ name ].title,
									] )
								: METRICS.slice( 0, 1 )
						}
					/>
				) : (
					<Loading />
				) }
			</Card>
			{ active?.length === 0 && (
				<p className="barrio-note">
					{ __( 'No data in this period.', 'barrio-suite' ) }
				</p>
			) }
			{ active?.length > 0 && (
				<div className="barrio-lists">
					{ active.map( ( name ) => (
						<Card
							key={ name }
							icon={ FEATURES[ name ].icon }
							title={ FEATURES[ name ].title }
						>
							<ol className="barrio-bars">
								{ METRICS.map( ( [ key, label ] ) => {
									const value = sum(
										usage.points,
										[ name ],
										key
									);
									const share = total( key )
										? value / total( key )
										: 0;
									return (
										<li key={ key }>
											<span className="barrio-bars__name">
												{ label }
											</span>
											<span className="barrio-bars__value">
												{ formatNumber( value ) }
											</span>
											<span
												className="barrio-bars__bar"
												style={ {
													width: `${ share * 100 }%`,
													'--barrio-share': share,
												} }
											/>
										</li>
									);
								} ) }
							</ol>
						</Card>
					) ) }
				</div>
			) }
		</>
	);
}

// Le funzioni che un limite ha fermato fino al mese prossimo, come AiUsage::full().
const stopped = ( { limits, month, features } ) =>
	features.filter(
		( feature ) =>
			monthTotal( month ) >= limits.general ||
			( null !== limits[ feature ] &&
				month[ feature ] >= limits[ feature ] )
	);

export const aiUsageSection = {
	id: 'ai-usage',
	load: () => apiFetch( { path: '/barrio/v1/ai/limits' } ),
	Tools: ( { view, setView } ) => {
		const period = view.period ?? '28';
		return (
			<Picker
				label={ __( 'Period', 'barrio-suite' ) }
				text={
					PERIODS.find( ( option ) => option.value === period ).label
				}
				icon="calendar-alt"
				options={ PERIODS }
				value={ period }
				onChange={ ( value ) => setView( { ...view, period: value } ) }
			/>
		);
	},
	Cards: ( { data, view, setView } ) => {
		const period = view.period ?? '28';
		// Personalizzato parte dagli ultimi 28 giorni; i dati restano 13 mesi.
		const dates = view.dates ?? {
			from: daysBefore( data.today, 27 ),
			to: data.today,
		};
		const { from, to } =
			'custom' === period
				? dates
				: {
						from: daysBefore( data.today, Number( period ) - 1 ),
						to: data.today,
					};
		const full = stopped( data );
		return (
			<>
				{ full.length > 0 && (
					<Notice
						notice={ {
							status: 'info',
							message: sprintf(
								/* translators: %s: names of features, like Chatbot, Chat. */
								__(
									'Stopped by a limit until next month: %s.',
									'barrio-suite'
								),
								full
									.map(
										( feature ) => FEATURES[ feature ].title
									)
									.join( ', ' )
							),
							action: (
								<a
									className="barrio-button"
									href="?page=barrio-ai&tab=settings"
								>
									<Icon name="admin-generic" />
									<span className="barrio-button__text">
										{ __( 'Settings', 'barrio-suite' ) }
									</span>
								</a>
							),
						} }
					/>
				) }
				{ 'custom' === period && (
					<div className="barrio-card barrio-dates">
						<Text
							type="date"
							label={ __( 'From', 'barrio-suite' ) }
							max={ dates.to || data.today }
							value={ dates.from }
							onChange={ ( value ) =>
								setView( {
									...view,
									dates: { ...dates, from: value },
								} )
							}
						/>
						<Text
							type="date"
							label={ __( 'To', 'barrio-suite' ) }
							min={ dates.from }
							max={ data.today }
							value={ dates.to }
							onChange={ ( value ) =>
								setView( {
									...view,
									dates: { ...dates, to: value },
								} )
							}
						/>
					</div>
				) }
				<Usage
					from={ from }
					to={ to }
					wait={ 'custom' === period ? 400 : 0 }
				/>
			</>
		);
	},
};

export const aiLimitsSection = {
	id: 'ai-limits',
	load: () => apiFetch( { path: '/barrio/v1/ai/limits' } ),
	value: ( data ) => data.limits,
	save: ( draft, saved ) =>
		apiFetch( {
			path: '/barrio/v1/ai/limits',
			method: 'PUT',
			data: changes( draft, saved ),
		} ),
	Cards: ( { data, draft, set } ) => (
		<Card
			className="barrio-wide"
			icon="shield"
			title={ __( 'Limits of the month', 'barrio-suite' ) }
			description={ __(
				'The requests to Google AI of the whole site: at a limit they stop until the next month. Empty, a feature has only the general limit. What starts by itself, such as the alt text after the upload, and the tokens are counted in the Overview, without a limit.',
				'barrio-suite'
			) }
		>
			<Text
				type="number"
				min={ 1 }
				max={ MAX }
				required
				label={ _x(
					'General',
					'the limit of all the features',
					'barrio-suite'
				) }
				help={ sprintf(
					/* translators: %s: requests of this month. */
					__( 'This month: %s.', 'barrio-suite' ),
					formatNumber( monthTotal( data.month ) )
				) }
				value={ draft.general }
				onChange={ ( text ) =>
					set( {
						...draft,
						general: '' === text ? '' : Number( text ),
					} )
				}
			/>
			{ data.features.map( ( feature ) => (
				<Text
					key={ feature }
					type="number"
					min={ 1 }
					max={ MAX }
					label={ FEATURES[ feature ].title }
					help={ sprintf(
						/* translators: %s: requests of this month. */
						__( 'This month: %s.', 'barrio-suite' ),
						formatNumber( data.month[ feature ] )
					) }
					value={ draft[ feature ] ?? '' }
					onChange={ ( text ) =>
						set( {
							...draft,
							[ feature ]: '' === text ? null : Number( text ),
						} )
					}
				/>
			) ) }
		</Card>
	),
};
