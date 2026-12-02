// Columns nella lista dei contenuti di un tipo (ListScreen::enqueue() in modules/columns/src/ListScreen.php): il
// pulsante accanto ad Aggiungi apre le colonne della lista, da ordinare, rinominare, togliere e aggiungere, anche un
// campo personalizzato con il suo meta e il formato. Salvate (PUT /barrio/v1/columns/post/page), la lista si ricarica.
// Senza groups (chi non può cambiarle) c'è solo il pannello Filters (filters.js).
import { arrayMove } from '@dnd-kit/sortable';
import apiFetch from '@wordpress/api-fetch';
import { createRoot, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { Handle, Sortable } from '../../../../assets/src/admin/sortable.js';
import './filters.js';
import {
	CancelButton,
	Dialog,
	Icon,
	Menu,
	Notice,
	RemoveButton,
	SaveButton,
	Select,
	Text,
	discard,
	errorMessage,
	useScrollIntoView,
	useUnsavedWarning,
} from '../../../../assets/src/admin/ui.js';

const {
	list,
	title,
	main,
	saved,
	shown: initial,
	groups = [],
	formats,
} = window.barrioColumns;

// Il limite del database (bcol_position_chk).
const MAX = 30;

// Il nome e il gruppo di ogni colonna che si può mostrare.
const COLUMNS = Object.fromEntries(
	groups.flatMap( ( group ) =>
		group.columns.map( ( column ) => [
			column.key,
			{ name: column.name, group: group.label },
		] )
	)
);

// Il primo gruppo sono le colonne della lista di WordPress e dei plugin: quelle non mostrate si salvano come tolte.
const LISTED = groups[ 0 ]?.columns.map( ( { key } ) => key );

const FORMATS = Object.entries( formats ?? {} ).map( ( [ value, label ] ) => ( {
	value,
	label,
} ) );

// Un campo personalizzato ha il meta; la chiave della colonna gliela dà il server dal meta.
const isField = ( column ) => undefined !== column.meta;
let fields = 0;

const nameOf = ( column ) =>
	isField( column )
		? column.meta.trim() || __( 'Custom field', 'barrio-suite' )
		: ( COLUMNS[ column.key ]?.name ?? column.key );

// Un nome vuoto vale quello della colonna: salvato è null.
const toSave = ( shown ) =>
	shown.map( ( { key, label, meta, format } ) => ( {
		...( isField( { meta } ) ? { meta: meta.trim(), format } : { key } ),
		label: label?.trim() || null,
	} ) );

function ColumnsModal( { onClose } ) {
	const [ shown, setShown ] = useState( initial );
	const [ notice, setNotice ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	// L'ultima aggiunta, in fondo: va portata in vista.
	const [ added, setAdded ] = useState( null );
	const addedRef = useScrollIntoView( added );
	// I meta della lista per i campi personalizzati: se non arrivano, si scrivono a mano.
	const [ metaKeys, setMetaKeys ] = useState( [] );
	useEffect( () => {
		apiFetch( { path: `/barrio/v1/columns/${ list }/meta-keys` } )
			.then( ( keys ) =>
				// Prima i campi, poi quelli nascosti (con _).
				setMetaKeys(
					keys.sort(
						( a, b ) => a.startsWith( '_' ) - b.startsWith( '_' )
					)
				)
			)
			.catch( () => {} );
	}, [] );

	const dirty =
		JSON.stringify( toSave( shown ) ) !==
		JSON.stringify( toSave( initial ) );
	// Salvando no: la lista si ricarica.
	useUnsavedWarning( dirty && ! busy );

	const close = () => discard( dirty ) && onClose();
	const send = ( request ) => {
		setBusy( true );
		setNotice( null );
		apiFetch( { path: `/barrio/v1/columns/${ list }`, ...request } )
			.then( () => window.location.reload() )
			.catch( ( error ) => {
				setNotice( {
					status: 'error',
					message: errorMessage( error ),
				} );
				setBusy( false );
			} );
	};
	const keys = shown.map( ( { key } ) => key );
	const save = () =>
		send( {
			method: 'PUT',
			data: {
				columns: toSave( shown ),
				main,
				removed: LISTED.filter( ( key ) => ! keys.includes( key ) ),
			},
		} );
	const restore = () =>
		// eslint-disable-next-line no-alert -- toglie le colonne salvate per tutti.
		window.confirm(
			__(
				'Restore the columns of WordPress for everyone? The columns chosen for this list will be lost.',
				'barrio-suite'
			)
		) && send( { method: 'DELETE' } );
	const set = ( index, column ) =>
		setShown( shown.map( ( item, i ) => ( i === index ? column : item ) ) );
	const push = ( column ) => {
		setShown( [ ...shown, column ] );
		setAdded( column );
	};
	const full = shown.length >= MAX;
	const metas = shown.filter( isField ).map( ( { meta } ) => meta.trim() );

	const add = (
		<Menu
			label={ __( 'Columns to add', 'barrio-suite' ) }
			text={ __( 'Add', 'barrio-suite' ) }
			icon="plus-alt2"
			inBar
			items={ [
				{
					label: __( 'Custom field', 'barrio-suite' ),
					disabled: full,
					onClick: () =>
						push( {
							key: `field-${ ++fields }`,
							label: null,
							meta: '',
							format: FORMATS[ 0 ].value,
						} ),
				},
				...groups.flatMap( ( group ) =>
					group.columns
						.filter( ( { key } ) => ! keys.includes( key ) )
						.map( ( column ) => ( {
							label: column.name,
							group: group.label,
							disabled: full,
							onClick: () =>
								push( { key: column.key, label: null } ),
						} ) )
				),
			] }
		/>
	);

	return (
		<Dialog
			footerStart={
				saved && (
					<button
						type="button"
						className="barrio-button"
						disabled={ busy }
						onClick={ restore }
					>
						<Icon name="undo" />
						<span className="barrio-button__text">
							{ __(
								'Restore WordPress columns',
								'barrio-suite'
							) }
						</span>
					</button>
				)
			}
			footer={
				<>
					<CancelButton onClick={ close } />
					<SaveButton
						busy={ busy }
						disabled={ ! dirty || metas.includes( '' ) }
						onClick={ save }
					/>
				</>
			}
			headerActions={ add }
			size="medium"
			title={ title }
			onRequestClose={ close }
		>
			<p className="barrio-field__help">
				{ __(
					'Drag the columns by their handle, rename them or remove them, then save: they change for everyone who opens the list. Each person can still hide columns from Screen Options.',
					'barrio-suite'
				) }{ ' ' }
				{ full &&
					sprintf(
						/* translators: %d: maximum number of columns. */
						__( 'A list has at most %d columns.', 'barrio-suite' ),
						MAX
					) }
			</p>
			<Notice notice={ notice } />
			<div className="barrio-order">
				<Sortable
					ids={ keys }
					items={ shown }
					label={ nameOf }
					onMove={ ( from, to ) =>
						setShown( arrayMove( shown, from, to ) )
					}
				>
					{ ( column, index, handle ) => (
						<div
							ref={ column === added ? addedRef : undefined }
							className="barrio-order__row barrio-columns__row"
						>
							<Handle { ...handle } />
							<span className="barrio-order__title">
								{ nameOf( column ) }
								<span className="barrio-columns__group">
									{ isField( column )
										? __( 'Custom field', 'barrio-suite' )
										: COLUMNS[ column.key ]?.group }
								</span>
							</span>
							<Text
								hideLabel
								label={ sprintf(
									/* translators: %s: name of a column. */
									__(
										'Name of the column %s',
										'barrio-suite'
									),
									nameOf( column )
								) }
								placeholder={ nameOf( column ) }
								maxLength={ 60 }
								value={ column.label }
								onChange={ ( label ) =>
									set( index, { ...column, label } )
								}
							/>
							{ /* La colonna con le azioni di riga si sposta e si rinomina, non si toglie. */ }
							{ column.key !== main && (
								<RemoveButton
									label={ sprintf(
										/* translators: %s: name of a column. */
										__( 'Remove %s', 'barrio-suite' ),
										nameOf( column )
									) }
									onClick={ () =>
										setShown(
											shown.filter(
												( item, i ) => i !== index
											)
										)
									}
								/>
							) }
							{ isField( column ) && (
								<div className="barrio-columns__field">
									<span className="barrio-columns__meta">
										<Text
											hideLabel
											label={ __(
												'Meta key',
												'barrio-suite'
											) }
											placeholder={ __(
												'Meta key',
												'barrio-suite'
											) }
											required
											maxLength={ 255 }
											value={ column.meta }
											onChange={ ( meta ) =>
												set( index, {
													...column,
													meta,
												} )
											}
										/>
										<Menu
											label={ __(
												'Meta keys of the list',
												'barrio-suite'
											) }
											icon="arrow-down-alt2"
											inBar
											items={ metaKeys.map(
												( meta ) => ( {
													label: meta,
													group: meta.startsWith(
														'_'
													)
														? __(
																'Hidden fields',
																'barrio-suite'
															)
														: __(
																'Fields',
																'barrio-suite'
															),
													disabled:
														meta !==
															column.meta.trim() &&
														metas.includes( meta ),
													onClick: () =>
														set( index, {
															...column,
															meta,
														} ),
												} )
											) }
										/>
									</span>
									<Select
										hideLabel
										label={ __( 'Format', 'barrio-suite' ) }
										value={ column.format }
										options={ FORMATS }
										onChange={ ( format ) =>
											set( index, { ...column, format } )
										}
									/>
								</div>
							) }
						</div>
					) }
				</Sortable>
			</div>
		</Dialog>
	);
}

function Columns() {
	const [ open, setOpen ] = useState( false );
	return (
		<>
			<button
				type="button"
				className="page-title-action"
				onClick={ () => setOpen( true ) }
			>
				{ __( 'Columns', 'barrio-suite' ) }
			</button>
			{ open && <ColumnsModal onClose={ () => setOpen( false ) } /> }
		</>
	);
}

// Accanto ad Aggiungi (e a Riordina), prima della linea che chiude l'intestazione.
const end = document.querySelector( '.wrap > .wp-header-end' );
if ( end && groups.length ) {
	const root = document.createElement( 'span' );
	end.before( root );
	createRoot( root ).render( <Columns /> );
}
