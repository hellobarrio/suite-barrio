// SEO → Redirect: ricerca, filtri, ordinamento e pagine sul server (GET /seo/redirects); aggiunta e modifica in
// una modale, eliminazione dal menu della riga o sulle righe selezionate; esportazione e importazione in CSV.
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useId, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { initialQuery } from '../../../../../assets/src/admin/query.js';
import {
	Buttons,
	CancelButton,
	Dialog,
	Icon,
	Loading,
	Menu,
	Notice,
	SaveButton,
	Select,
	Table,
	Text,
	discard,
	errorMessage,
	idle,
} from '../../../../../assets/src/admin/ui.js';
import { seoData } from './ui.js';

// Se WordPress è in una cartella, i percorsi cominciano con quella.
const folder = '/' === seoData.base ? '' : seoData.base;

// I più recenti per primi. code '' = tutti; auto '' = automatici e a mano.
const INITIAL = { ...initialQuery( 'updated_at', 'desc' ), code: '', auto: '' };

const CODES = {
	301: __( '301 Moved permanently', 'barrio-suite' ),
	302: __( '302 Found', 'barrio-suite' ),
	307: __( '307 Temporary redirect', 'barrio-suite' ),
	308: __( '308 Permanent redirect', 'barrio-suite' ),
	410: __( '410 Content deleted', 'barrio-suite' ),
};

// Senza i filtri vuoti, che il server rifiuterebbe.
const params = ( query ) =>
	Object.fromEntries(
		Object.entries( query ).filter( ( [ , value ] ) => '' !== value )
	);

const EMPTY = { source: '', target: '', code: 301, note: '' };

function RedirectModal( { redirect, onSaved, onClose } ) {
	const [ initial ] = useState( () => ( {
		...redirect,
		target: redirect.target ?? '',
		note: redirect.note ?? '',
	} ) );
	const [ draft, setDraft ] = useState( initial );
	const close = () =>
		discard( JSON.stringify( draft ) !== JSON.stringify( initial ) ) &&
		onClose();
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	// Il Salva sta nel piede della modale, fuori dal form: lo invia con l'attributo form.
	const form = useId();
	const gone = 410 === draft.code;
	const set = ( name ) => ( value ) =>
		setDraft( ( now ) => ( { ...now, [ name ]: value } ) );
	const save = ( event ) => {
		event.preventDefault();
		setBusy( true );
		setNotice( null );
		apiFetch( {
			path: `/barrio/v1/seo/redirects${
				redirect.id ? `/${ redirect.id }` : ''
			}`,
			method: redirect.id ? 'PUT' : 'POST',
			data: {
				source: draft.source,
				target: gone ? null : draft.target,
				code: draft.code,
				note: draft.note,
			},
		} )
			.then( onSaved )
			.catch( ( error ) => {
				setNotice( {
					status: 'error',
					message: errorMessage( error ),
				} );
				setBusy( false );
			} );
	};
	return (
		<Dialog
			footer={
				<>
					<CancelButton onClick={ close } />
					<SaveButton type="submit" form={ form } busy={ busy } />
				</>
			}
			size="medium"
			title={
				redirect.id
					? __( 'Edit redirect', 'barrio-suite' )
					: __( 'Add redirect', 'barrio-suite' )
			}
			onRequestClose={ close }
		>
			<form id={ form } className="barrio-stack" onSubmit={ save }>
				<Notice notice={ notice } />
				<Text
					label={ __( 'From', 'barrio-suite' ) }
					help={ sprintf(
						/* translators: %s: example of a path, such as /old-page. */
						__(
							'The old address, such as %s. A full URL works too: only the path is kept.',
							'barrio-suite'
						),
						`${ folder }/old-page`
					) }
					required
					value={ draft.source }
					onChange={ set( 'source' ) }
				/>
				<Select
					label={ __( 'Type', 'barrio-suite' ) }
					help={
						gone
							? __(
									'Tells search engines that the page was removed on purpose and has no replacement.',
									'barrio-suite'
								)
							: __(
									'301 for a page that moved for good, the usual choice; 302 or 307 for a temporary move.',
									'barrio-suite'
								)
					}
					value={ draft.code }
					options={ Object.entries( CODES ).map(
						( [ value, label ] ) => ( { value, label } )
					) }
					onChange={ ( value ) => set( 'code' )( Number( value ) ) }
				/>
				<Text
					label={ __( 'To', 'barrio-suite' ) }
					help={ sprintf(
						/* translators: %s: example of a path, such as /new-page/. */
						__(
							'A path of this site, such as %s, or the full URL of another site.',
							'barrio-suite'
						),
						`${ folder }/new-page/`
					) }
					required={ ! gone }
					disabled={ gone }
					value={ gone ? '' : draft.target }
					onChange={ set( 'target' ) }
				/>
				<Text
					label={ __( 'Note', 'barrio-suite' ) }
					maxLength={ 255 }
					value={ draft.note }
					onChange={ set( 'note' ) }
				/>
			</form>
		</Dialog>
	);
}

// Prima l'anteprima, che non scrive niente; Importa rifà le stesse scritture.
function ImportModal( { onImported, onClose } ) {
	const input = useRef();
	const [ file, setFile ] = useState( null );
	const [ report, setReport ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	const send = ( csv, apply ) =>
		apiFetch( {
			path: '/barrio/v1/seo/redirects/import',
			method: 'POST',
			data: { csv, apply },
		} );
	const choose = async ( chosen ) => {
		setFile( null );
		setReport( null );
		setNotice( null );
		let csv;
		try {
			// fatal: il CSV di Excel per Windows non è UTF-8, e le lettere accentate arriverebbero rovinate.
			csv = new window.TextDecoder( 'utf-8', { fatal: true } ).decode(
				await chosen.arrayBuffer()
			);
		} catch {
			setNotice( {
				status: 'error',
				message: __(
					'The file is not in UTF-8. In Excel, save it as "CSV UTF-8".',
					'barrio-suite'
				),
			} );
			return;
		}
		setBusy( true );
		send( csv, false )
			.then( ( result ) => {
				setFile( { name: chosen.name, csv } );
				setReport( result );
			} )
			.catch( ( error ) =>
				setNotice( { status: 'error', message: errorMessage( error ) } )
			)
			.finally( () => setBusy( false ) );
	};
	const count = report ? report.created + report.updated : 0;
	const run = () => {
		setBusy( true );
		setNotice( null );
		send( file.csv, true )
			.then( ( result ) => onImported( result.created + result.updated ) )
			.catch( ( error ) => {
				setNotice( {
					status: 'error',
					message: errorMessage( error ),
				} );
				setBusy( false );
			} );
	};
	return (
		<Dialog
			footer={
				<>
					<CancelButton onClick={ onClose } />
					<button
						type="button"
						className="barrio-button is-primary"
						{ ...idle( busy || ! count, run ) }
					>
						<Icon name="upload" />
						<span className="barrio-button__text">
							{ __( 'Import', 'barrio-suite' ) }
						</span>
					</button>
				</>
			}
			size="medium"
			title={ __( 'Import redirects', 'barrio-suite' ) }
			onRequestClose={ onClose }
		>
			<p>
				{ __(
					'A CSV file with the columns From, To, Type and Note, in this order, like the export; the first row holds their names. Without a type, the redirect is a 301. A source that already has a redirect gets the one in the file.',
					'barrio-suite'
				) }
			</p>
			<input
				ref={ input }
				type="file"
				accept=".csv,text/csv"
				hidden
				onChange={ ( event ) => {
					const [ chosen ] = event.target.files;
					event.target.value = '';
					if ( chosen ) {
						choose( chosen );
					}
				} }
			/>
			<Buttons>
				<button
					type="button"
					className="barrio-button"
					{ ...idle( busy, () => input.current.click() ) }
				>
					<Icon name="media-spreadsheet" />
					<span className="barrio-button__text">
						{ file?.name ?? __( 'Choose file', 'barrio-suite' ) }
					</span>
				</button>
			</Buttons>
			<Notice notice={ notice } />
			{ report && (
				<Notice
					notice={ {
						status: count ? 'success' : 'warning',
						message: sprintf(
							/* translators: 1: number of redirects to add, 2: number of redirects to replace. */
							__(
								'Redirects to add: %1$d. To replace: %2$d.',
								'barrio-suite'
							),
							report.created,
							report.updated
						),
					} }
				/>
			) }
			{ report?.errors.length > 0 && (
				<div className="barrio-notice is-warning">
					<ul
						className="barrio-report"
						aria-label={ __( 'Rows not imported', 'barrio-suite' ) }
					>
						{ report.errors.map( ( error ) => (
							<li key={ error.row }>
								{ sprintf(
									/* translators: 1: row number of the imported file, 2: the source address of a redirect, 3: why the row is not imported. */
									__(
										'Row %1$d, %2$s: %3$s',
										'barrio-suite'
									),
									error.row,
									error.source,
									error.message
								) }
							</li>
						) ) }
					</ul>
				</div>
			) }
		</Dialog>
	);
}

export function Redirects() {
	const [ query, setQuery ] = useState( INITIAL );
	const [ data, setData ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ editing, setEditing ] = useState( null );
	const [ importing, setImporting ] = useState( false );
	// Cambia dopo ogni modifica: ricarica la pagina della tabella.
	const [ reload, setReload ] = useState( 0 );

	const fail = ( error ) =>
		setNotice( { status: 'error', message: errorMessage( error ) } );

	useEffect( () => {
		let current = true;
		// Mentre si scrive nella ricerca parte una sola richiesta.
		const timer = setTimeout(
			() =>
				apiFetch( {
					path: `/barrio/v1/seo/redirects?${ new URLSearchParams(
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

	const done = ( message ) => {
		setReload( ( n ) => n + 1 );
		setNotice( { status: 'success', message } );
	};
	const remove = ( ids ) => {
		if (
			// eslint-disable-next-line no-alert -- conferma prima di un'azione che non si annulla.
			window.confirm(
				sprintf(
					/* translators: %d: number of redirects to delete. */
					_n(
						'Delete %d redirect?',
						'Delete %d redirects?',
						ids.length,
						'barrio-suite'
					),
					ids.length
				)
			)
		) {
			setNotice( null );
			apiFetch( {
				path: '/barrio/v1/seo/redirects/bulk',
				method: 'POST',
				data: { action: 'delete', ids },
			} )
				.then( ( result ) =>
					done(
						sprintf(
							/* translators: %d: number of redirects deleted. */
							_n(
								'%d redirect deleted.',
								'%d redirects deleted.',
								result.deleted,
								'barrio-suite'
							),
							result.deleted
						)
					)
				)
				.catch( fail );
		}
	};

	// Il CSV arriva nel JSON: il modulo SEO non ha le risposte in stream delle registrazioni.
	const download = () =>
		apiFetch( { path: '/barrio/v1/seo/redirects/export' } )
			.then( ( { name, csv } ) => {
				const link = document.createElement( 'a' );
				link.href = URL.createObjectURL(
					new window.Blob( [ csv ], { type: 'text/csv' } )
				);
				link.download = name;
				link.click();
				setTimeout( () => URL.revokeObjectURL( link.href ) );
			} )
			.catch( fail );

	const columns = [
		{
			key: 'source',
			label: __( 'From', 'barrio-suite' ),
			sort: 'source',
			className: 'is-truncate',
			render: ( row ) => (
				<span className="barrio-row is-nowrap">
					<button
						type="button"
						className="barrio-table__title"
						onClick={ () => setEditing( row ) }
					>
						{ row.source }
					</button>
					{ row.is_auto && (
						<span className="barrio-badge">
							{ __( 'Automatic', 'barrio-suite' ) }
						</span>
					) }
				</span>
			),
		},
		{
			key: 'target',
			label: __( 'To', 'barrio-suite' ),
			sort: 'target',
			className: 'is-truncate',
			render: ( row ) => row.target ?? '—',
		},
		{
			key: 'code',
			label: __( 'Type', 'barrio-suite' ),
			sort: 'code',
			hideable: true,
			render: ( row ) => (
				<span
					className={ `barrio-badge${
						410 === row.code ? ' is-warning' : ''
					}` }
				>
					{ CODES[ row.code ] }
				</span>
			),
		},
		{
			key: 'note',
			label: __( 'Note', 'barrio-suite' ),
			sort: 'note',
			className: 'is-truncate',
			hideable: true,
			render: ( row ) => row.note || '—',
		},
		{
			key: 'modified',
			label: __( 'Last modified', 'barrio-suite' ),
			sort: 'updated_at',
			hideable: true,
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
						/* translators: %s: the source address of a redirect, such as /old-page. */
						__( 'Actions for %s', 'barrio-suite' ),
						row.source
					) }
					items={ [
						{
							label: __( 'Edit', 'barrio-suite' ),
							icon: 'edit',
							onClick: () => setEditing( row ),
						},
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
			<Notice notice={ notice } onClose={ () => setNotice( null ) } />
			<Table
				columns={ columns }
				rows={ data.rows }
				total={ data.total }
				query={ query }
				initial={ INITIAL }
				onQuery={ setQuery }
				title={ __( 'Redirects', 'barrio-suite' ) }
				name={ ( row ) => row.source }
				search={ __( 'Search redirects', 'barrio-suite' ) }
				empty={ __( 'No redirects found.', 'barrio-suite' ) }
				filters={ [
					{
						key: 'code',
						label: __( 'Type', 'barrio-suite' ),
						options: [
							{ value: '', label: __( 'All', 'barrio-suite' ) },
							...Object.entries( CODES ).map(
								( [ value, label ] ) => ( { value, label } )
							),
						],
					},
					{
						key: 'auto',
						label: __( 'Created', 'barrio-suite' ),
						options: [
							{ value: '', label: __( 'All', 'barrio-suite' ) },
							{
								value: '1',
								label: __(
									'Automatically, when an address changed',
									'barrio-suite'
								),
							},
							{
								value: '0',
								label: __( 'By hand', 'barrio-suite' ),
							},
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
				toolbar={
					<Buttons>
						<button
							type="button"
							className="barrio-button"
							onClick={ () => setImporting( true ) }
						>
							<Icon name="upload" />
							<span className="barrio-button__text">
								{ __( 'Import CSV', 'barrio-suite' ) }
							</span>
						</button>
						<button
							type="button"
							className="barrio-button"
							onClick={ download }
						>
							<Icon name="download" />
							<span className="barrio-button__text">
								{ __( 'Export CSV', 'barrio-suite' ) }
							</span>
						</button>
						<button
							type="button"
							className="barrio-button is-primary"
							onClick={ () => setEditing( EMPTY ) }
						>
							<Icon name="plus-alt2" />
							<span className="barrio-button__text">
								{ __( 'Add redirect', 'barrio-suite' ) }
							</span>
						</button>
					</Buttons>
				}
			/>
			{ importing && (
				<ImportModal
					onImported={ ( count ) => {
						setImporting( false );
						done(
							sprintf(
								/* translators: %d: number of redirects imported. */
								_n(
									'%d redirect imported.',
									'%d redirects imported.',
									count,
									'barrio-suite'
								),
								count
							)
						);
					} }
					onClose={ () => setImporting( false ) }
				/>
			) }
			{ editing && (
				<RedirectModal
					redirect={ editing }
					onSaved={ () => {
						setEditing( null );
						done(
							editing.id
								? __( 'Redirect saved.', 'barrio-suite' )
								: __( 'Redirect added.', 'barrio-suite' )
						);
					} }
					onClose={ () => setEditing( null ) }
				/>
			) }
		</div>
	);
}
