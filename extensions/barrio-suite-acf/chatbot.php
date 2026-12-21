<?php
// I campi di ACF nella conoscenza del chatbot (barrio_chatbot_text): una riga "Etichetta: valore" per ogni campo di un
// contenuto e dei suoi blocchi ACF senza un modello, come quelli di un sito headless, che the_content non dà. Un blocco
// con un modello è già nel testo, come lo vede chi visita il sito. Restano fuori le password, come negli Agenti AI, e
// ciò che non è testo: immagini, file, colori, utenti, vero o falso.

use BarrioSuite\Chatbot\Knowledge;

defined( 'ABSPATH' ) || exit;

function barrio_acf_chatbot_boot(): void {
	add_filter( 'barrio_chatbot_text', 'barrio_acf_chatbot_text', 10, 2 );
}

function barrio_acf_chatbot_text( string $text, WP_Post $post ): string {
	$lines = barrio_acf_chatbot_of( barrio_acf_agents_fields( '', $post->ID ), $post->ID );
	if ( function_exists( 'acf_get_block_type' ) ) {
		foreach ( barrio_acf_chatbot_blocks( parse_blocks( $post->post_content ) ) as $block ) {
			// Come quando ACF mostra un blocco: i suoi dati, per nome o per chiave, valgono come i meta di un contenuto. ACF
			// tiene i valori letti per id: l'id viene dai dati, perché quelli di un altro blocco non tornino.
			$data = (array) ( $block['attrs']['data'] ?? [] );
			$id   = 'block_' . md5( (string) wp_json_encode( $data ) );
			acf_setup_meta( $data, $id );
			array_push( $lines, ...barrio_acf_chatbot_of( array_merge( ...array_column( barrio_acf_agents_groups( [ 'block' => $block['blockName'] ] ), 'fields' ) ), $id ) );
			acf_reset_meta( $id );
		}
	}
	return implode( "\n", [ $text, ...$lines ] );
}

/**
 * Le righe dei campi di un contenuto o di un blocco.
 *
 * @param array<string, array<string, mixed>> $fields Per nome.
 * @return list<string>
 */
function barrio_acf_chatbot_of( array $fields, int|string $id ): array {
	return barrio_acf_chatbot_lines( $fields, array_map( static fn( array $field ): mixed => get_field( $field['key'], $id ), $fields ) );
}

/**
 * I blocchi ACF senza un modello né una funzione che li mostri, anche dentro altri blocchi.
 *
 * @param array<array<string, mixed>> $blocks
 * @return list<array<string, mixed>>
 */
function barrio_acf_chatbot_blocks( array $blocks ): array {
	$found = [];
	foreach ( $blocks as $block ) {
		$type = $block['blockName'] ? acf_get_block_type( $block['blockName'] ) : false;
		if ( $type && empty( $type['render_template'] ) && empty( $type['render_callback'] ) ) {
			$found[] = $block;
		}
		array_push( $found, ...barrio_acf_chatbot_blocks( $block['innerBlocks'] ) );
	}
	return $found;
}

/**
 * "Etichetta: valore" per ogni campo con un valore, anche dentro gruppi, ripetitori e contenuti flessibili, nell'ordine.
 *
 * @param array<array<string, mixed>> $fields
 * @param array<string, mixed>        $values Per nome, formattati da ACF.
 * @return list<string>
 */
function barrio_acf_chatbot_lines( array $fields, array $values ): array {
	$lines = [];
	foreach ( $fields as $field ) {
		$value = $values[ $field['name'] ] ?? null;
		if ( isset( $field['sub_fields'] ) || isset( $field['layouts'] ) ) {
			$rows = in_array( $field['type'], [ 'group', 'clone' ], true ) ? [ $value ] : (array) $value;
			foreach ( array_filter( $rows, 'is_array' ) as $row ) {
				$sub = $field['sub_fields'] ?? array_column( $field['layouts'], 'sub_fields', 'name' )[ $row['acf_fc_layout'] ?? '' ] ?? [];
				array_push( $lines, ...barrio_acf_chatbot_lines( $sub, $row ) );
			}
			continue;
		}
		$text = barrio_acf_chatbot_value( $field, $value );
		if ( '' !== $text ) {
			$lines[] = ( '' !== $field['label'] ? $field['label'] : $field['name'] ) . ': ' . $text;
		}
	}
	return $lines;
}

/**
 * Il valore di un campo come lo legge una persona: le scelte con la loro etichetta, i contenuti e i termini con il loro
 * nome, un link con testo e indirizzo, una mappa con l'indirizzo.
 *
 * @param array<string, mixed> $field
 */
function barrio_acf_chatbot_value( array $field, mixed $value ): string {
	$items = is_array( $value ) && array_is_list( $value ) ? $value : [ $value ];
	$texts = [];
	foreach ( array_filter( $items, static fn( mixed $item ): bool => ! in_array( $item, [ null, '', false, [] ], true ) ) as $item ) {
		// ACF dà anche bozze, programmati e privati: nella conoscenza solo ciò che il sito pubblica.
		$linked  = in_array( $field['type'], [ 'post_object', 'relationship' ], true ) && is_numeric( $item ) && $item > 0 ? get_post( (int) $item ) : $item;
		$term    = 'taxonomy' === $field['type'] ? get_term( $item ) : null;
		$texts[] = Knowledge::text(
			(string) match ( $field['type'] ) {
				'text', 'textarea', 'wysiwyg', 'number', 'range', 'email', 'url', 'date_picker', 'date_time_picker', 'time_picker' => is_scalar( $item ) ? $item : '',
				'select', 'checkbox', 'radio', 'button_group' => is_array( $item ) ? $item['label'] ?? '' : $field['choices'][ $item ] ?? $item,
				'link' => is_array( $item ) ? ( $item['title'] ?? '' ) . ' ' . ( $item['url'] ?? '' ) : $item,
				'google_map' => $item['address'] ?? '',
				'post_object', 'relationship' => $linked instanceof WP_Post && 'publish' === $linked->post_status && '' === $linked->post_password ? get_the_title( $linked ) : '',
				'taxonomy' => $term instanceof WP_Term ? $term->name : '',
				default => '',
			}
		);
	}
	return implode( ', ', array_filter( $texts ) );
}
