<?php
// I campi di ACF nella conoscenza del chatbot, quelli di un contenuto e dei suoi blocchi ACF senza un modello, come
// quelli di un sito headless, che the_content non dà. Un blocco con un modello è già nel testo e nei suoi link, come lo
// vede chi visita il sito. barrio_chatbot_text: una riga "Etichetta: valore" per ogni campo, tranne le password, come
// negli Agenti AI, e ciò che non è testo: immagini, file, colori, utenti, vero o falso. barrio_chatbot_files: i
// documenti dei campi File e Galleria e quelli linkati nei campi WYSIWYG, Link e URL. Solo con Campi di ACF acceso
// nella Conoscenza (acf nelle impostazioni del chatbot): qui passano anche i campi che il tema non mostra.

use BarrioSuite\Chatbot\Knowledge;
use BarrioSuite\Chatbot\Module;
use BarrioSuite\Chatbot\SourceRepository;

defined( 'ABSPATH' ) || exit;

function barrio_acf_chatbot_boot(): void {
	add_filter( 'barrio_chatbot_text', 'barrio_acf_chatbot_text', 10, 2 );
	add_filter( 'barrio_chatbot_files', 'barrio_acf_chatbot_files', 10, 2 );
	add_filter( 'barrio_admin_data', static fn( array $data ): array => $data + [ 'chatbotAcf' => true ] );
	// Una volta sola: prima dell'interruttore i campi c'erano sempre, e i loro pezzi restano finché i contenuti non si
	// confrontano di nuovo.
	if ( ! get_option( 'barrio_acf_chatbot' ) ) {
		update_option( 'barrio_acf_chatbot', 1 );
		update_option( SourceRepository::RELINK, gmdate( 'Y-m-d H:i:s' ), false );
		Knowledge::schedule();
	}
}

function barrio_acf_chatbot_text( string $text, WP_Post $post ): string {
	$lines = [];
	foreach ( barrio_acf_chatbot_fields( $post ) as [ $field, $value ] ) {
		$value = barrio_acf_chatbot_value( $field, $value );
		if ( '' !== $value ) {
			$lines[] = ( '' !== $field['label'] ? $field['label'] : $field['name'] ) . ': ' . $value;
		}
	}
	return implode( "\n", [ $text, ...$lines ] );
}

/**
 * @param list<int> $files
 * @return list<int>
 */
function barrio_acf_chatbot_files( array $files, WP_Post $post ): array {
	$html = '';
	foreach ( barrio_acf_chatbot_fields( $post ) as [ $field, $value ] ) {
		if ( 'wysiwyg' === $field['type'] ) {
			$html .= is_string( $value ) ? $value : '';
		} elseif ( in_array( $field['type'], [ 'file', 'gallery', 'link', 'url' ], true ) ) {
			// Secondo il formato scelto nel campo: un ID, un indirizzo o un array, con l'ID di un allegato o l'indirizzo
			// di un link.
			foreach ( is_array( $value ) && array_is_list( $value ) ? $value : [ $value ] as $item ) {
				$item = is_array( $item ) ? $item['ID'] ?? $item['url'] ?? '' : $item;
				if ( is_numeric( $item ) ) {
					$files[] = (int) $item;
				} elseif ( is_string( $item ) ) {
					$html .= '<a href="' . esc_attr( $item ) . '"></a>';
				}
			}
		}
	}
	return [ ...$files, ...Knowledge::linked( $html ) ];
}

/**
 * I campi di un contenuto e dei suoi blocchi ACF senza un modello, con i valori formattati da ACF. Nessuno con Campi di
 * ACF spento, o con un Barrio Suite che non ha ancora l'interruttore.
 *
 * @return list<array{array<string, mixed>, mixed}>
 */
function barrio_acf_chatbot_fields( WP_Post $post ): array {
	if ( empty( Module::settings()['acf'] ) ) {
		return [];
	}
	$fields = barrio_acf_chatbot_of( barrio_acf_agents_fields( '', $post->ID ), $post->ID );
	if ( function_exists( 'acf_get_block_type' ) ) {
		foreach ( barrio_acf_chatbot_blocks( parse_blocks( $post->post_content ) ) as $block ) {
			// Come quando ACF mostra un blocco: i suoi dati, per nome o per chiave, valgono come i meta di un contenuto. ACF
			// tiene i valori letti per id: l'id viene dai dati, perché quelli di un altro blocco non tornino.
			$data = (array) ( $block['attrs']['data'] ?? [] );
			$id   = 'block_' . md5( (string) wp_json_encode( $data ) );
			acf_setup_meta( $data, $id );
			array_push( $fields, ...barrio_acf_chatbot_of( array_merge( ...array_column( barrio_acf_agents_groups( [ 'block' => $block['blockName'] ] ), 'fields' ) ), $id ) );
			acf_reset_meta( $id );
		}
	}
	return $fields;
}

/**
 * I campi di un contenuto o di un blocco con il loro valore.
 *
 * @param array<string, array<string, mixed>> $fields Per nome.
 * @return list<array{array<string, mixed>, mixed}>
 */
function barrio_acf_chatbot_of( array $fields, int|string $id ): array {
	return barrio_acf_chatbot_leaves( $fields, array_map( static fn( array $field ): mixed => get_field( $field['key'], $id ), $fields ) );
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
 * I campi che non ne contengono altri, con il loro valore, anche dentro gruppi, ripetitori e contenuti flessibili,
 * nell'ordine.
 *
 * @param array<array<string, mixed>> $fields
 * @param array<string, mixed>        $values Per nome, formattati da ACF.
 * @return list<array{array<string, mixed>, mixed}>
 */
function barrio_acf_chatbot_leaves( array $fields, array $values ): array {
	$leaves = [];
	foreach ( $fields as $field ) {
		$value = $values[ $field['name'] ] ?? null;
		if ( isset( $field['sub_fields'] ) || isset( $field['layouts'] ) ) {
			$rows = in_array( $field['type'], [ 'group', 'clone' ], true ) ? [ $value ] : (array) $value;
			foreach ( array_filter( $rows, 'is_array' ) as $row ) {
				$sub = $field['sub_fields'] ?? array_column( $field['layouts'], 'sub_fields', 'name' )[ $row['acf_fc_layout'] ?? '' ] ?? [];
				array_push( $leaves, ...barrio_acf_chatbot_leaves( $sub, $row ) );
			}
			continue;
		}
		$leaves[] = [ $field, $value ];
	}
	return $leaves;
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
