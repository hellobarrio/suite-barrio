// Drag & drop accessibile, uguale in tutte le pagine: i campi e le scelte del builder dei form, l'albero di
// Ordinamento.
import {
	DndContext,
	KeyboardSensor,
	PointerSensor,
	closestCenter,
	useSensor,
	useSensors,
} from '@dnd-kit/core';
import {
	SortableContext,
	useSortable,
	verticalListSortingStrategy,
} from '@dnd-kit/sortable';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';

import { Icon } from './ui.js';

const ARROWS = [ 'arrow-up-alt2', 'arrow-down-alt2' ];

/**
 * La maniglia e accanto Sposta su e Sposta giù, per chi non trascina (WCAG 2.5.7): disattivati con la maniglia e ai
 * bordi (moves da Sortable, { label, onClick } o null).
 *
 * @param {Object} props
 * @param {Array}  props.moves
 */
export const Handle = ( { moves = [], ...props } ) => (
	<>
		<button
			type="button"
			className="barrio-handle"
			aria-label={ __( 'Move', 'barrio-suite' ) }
			{ ...props }
		>
			<svg
				width="12"
				height="18"
				viewBox="0 0 12 18"
				fill="currentColor"
				aria-hidden="true"
			>
				<circle cx="3" cy="3" r="1.5" />
				<circle cx="9" cy="3" r="1.5" />
				<circle cx="3" cy="9" r="1.5" />
				<circle cx="9" cy="9" r="1.5" />
				<circle cx="3" cy="15" r="1.5" />
				<circle cx="9" cy="15" r="1.5" />
			</svg>
		</button>
		{ ARROWS.map( ( icon, i ) => (
			<button
				key={ icon }
				type="button"
				className="barrio-move"
				aria-label={
					moves[ i ]?.label ??
					( i
						? __( 'Move down', 'barrio-suite' )
						: __( 'Move up', 'barrio-suite' ) )
				}
				disabled={ props.disabled || ! moves[ i ]?.onClick }
				onClick={ ( event ) => {
					// Non è un clic sulla riga, che in Campi la apre.
					event.stopPropagation();
					moves[ i ].onClick( event.currentTarget );
				} }
			>
				<Icon name={ icon } />
			</button>
		) ) }
	</>
);

// Con le frecce si passa al centro dell'elemento prima o dopo. sortableKeyboardCoordinates allinea i bordi, così un
// elemento alto (un genitore con i figli, un campo con le opzioni) non supera uno più basso.
const nextCoordinates =
	( ids ) =>
	( event, { context: { active, over, collisionRect, droppableRects } } ) => {
		const step = { ArrowDown: 1, ArrowUp: -1 }[ event.code ];
		if ( ! step || ! active || ! collisionRect ) {
			return undefined;
		}
		event.preventDefault();
		const rect = droppableRects.get(
			ids[ ids.indexOf( over?.id ?? active.id ) + step ]
		);
		return (
			rect && {
				x: collisionRect.left,
				y: rect.top + ( rect.height - collisionRect.height ) / 2,
			}
		);
	};

// Drag & drop accessibile: si trascina dalla maniglia, o la si attiva con spazio e si sposta con
// le frecce. children( item, indice, props della maniglia ); label( item ) è il nome negli annunci.
export function Sortable( { ids, items, label, onMove, children } ) {
	// Al bordo il bottone premuto si disattiva: il focus va all'altro, dopo lo spostamento.
	const move = ( from, to ) =>
		to >= 0 && to < ids.length
			? ( button ) => {
					onMove( from, to );
					speak(
						sprintf(
							/* translators: 1: name of the item; 2: new position; 3: number of items. */
							__(
								'%1$s moved to position %2$d of %3$d.',
								'barrio-suite'
							),
							label( items[ from ] ),
							to + 1,
							ids.length
						)
					);
					if ( 0 === to || ids.length - 1 === to ) {
						const other =
							to < from
								? button.nextElementSibling
								: button.previousElementSibling;
						setTimeout( () => other.focus() );
					}
				}
			: null;
	const sensors = useSensors(
		useSensor( PointerSensor ),
		useSensor( KeyboardSensor, {
			coordinateGetter: nextCoordinates( ids ),
		} )
	);
	const name = ( { id } ) => label( items[ ids.indexOf( id ) ] );
	const moved = ( text, { active, over } ) =>
		over
			? sprintf(
					text,
					name( active ),
					ids.indexOf( over.id ) + 1,
					ids.length
				)
			: null;
	const announcements = {
		onDragStart: ( { active } ) =>
			sprintf(
				/* translators: %s: name of the item. */
				__( 'Picked up %s.', 'barrio-suite' ),
				name( active )
			),
		onDragOver: ( event ) =>
			moved(
				/* translators: 1: name of the item; 2: new position; 3: number of items. */
				__( '%1$s moved to position %2$d of %3$d.', 'barrio-suite' ),
				event
			),
		onDragEnd: ( event ) =>
			moved(
				/* translators: 1: name of the item; 2: new position; 3: number of items. */
				__( '%1$s dropped at position %2$d of %3$d.', 'barrio-suite' ),
				event
			),
		onDragCancel: ( { active } ) =>
			sprintf(
				/* translators: %s: name of the item. */
				__( 'Moving %s was cancelled.', 'barrio-suite' ),
				name( active )
			),
	};
	return (
		<DndContext
			accessibility={ {
				announcements,
				screenReaderInstructions: {
					draggable: __(
						'To move an item, press space or enter, use the arrow keys, then press space or enter again to drop it, or escape to cancel.',
						'barrio-suite'
					),
				},
			} }
			sensors={ sensors }
			collisionDetection={ closestCenter }
			onDragEnd={ ( { active, over } ) =>
				over &&
				active.id !== over.id &&
				onMove( ids.indexOf( active.id ), ids.indexOf( over.id ) )
			}
		>
			<SortableContext
				items={ ids }
				strategy={ verticalListSortingStrategy }
			>
				{ items.map( ( item, i ) => (
					<SortableItem key={ ids[ i ] } id={ ids[ i ] }>
						{ ( handle ) =>
							children( item, i, {
								...handle,
								'aria-label': sprintf(
									/* translators: %s: name of the item. */
									__( 'Move %s', 'barrio-suite' ),
									label( item )
								),
								moves: [
									{
										label: sprintf(
											/* translators: %s: name of the item. */
											__( 'Move %s up', 'barrio-suite' ),
											label( item )
										),
										onClick: move( i, i - 1 ),
									},
									{
										label: sprintf(
											/* translators: %s: name of the item. */
											__(
												'Move %s down',
												'barrio-suite'
											),
											label( item )
										),
										onClick: move( i, i + 1 ),
									},
								],
							} )
						}
					</SortableItem>
				) ) }
			</SortableContext>
		</DndContext>
	);
}

function SortableItem( { id, children } ) {
	const {
		attributes,
		listeners,
		setNodeRef,
		transform,
		transition,
		isDragging,
	} = useSortable( { id } );
	return (
		<div
			ref={ setNodeRef }
			style={ {
				position: 'relative',
				zIndex: isDragging ? 1 : undefined,
				transform: transform
					? `translate3d(${ transform.x }px, ${ transform.y }px, 0)`
					: undefined,
				transition,
			} }
		>
			{ children( { ...attributes, ...listeners } ) }
		</div>
	);
}
