<?php
// I campi di ACF negli Agenti AI: "Leggi i campi di un tipo" li descrive, i valori passano da Crea e Modifica un
// contenuto con il campo REST barrio_acf, e Pubblicare rifiuta un obbligatorio vuoto, come l'editor di ACF. I valori
// hanno il formato di ACF per la REST (light): un'immagine è l'id del media, una data Ymd, un ripetitore le sue righe per
// nome. Non "Show in REST API" di ACF, che si accende gruppo per gruppo e mette i campi nella REST pubblica, anche le
// password.
//
// La struttura (il gruppo ACF): tipi di contenuto, tassonomie e gruppi di campi di ACF salvati nel database, letti e
// scritti nel formato della sua esportazione, con la capability di ACF, dalle rotte barrio/v1/acf, con cui il registro
// annulla: una modifica si annulla reimportando l'esportazione di prima, una creazione nel cestino di ACF.

use BarrioSuite\Agents\Abilities;
use BarrioSuite\Agents\ObjectType;
use BarrioSuite\Roles;

defined( 'ABSPATH' ) || exit;

// I tipi di post di ACF per la struttura, con il prefisso della chiave di uno nuovo.
const BARRIO_ACF_KINDS = [
	'acf-post-type'   => 'post_type_',
	'acf-taxonomy'    => 'taxonomy_',
	'acf-field-group' => 'group_',
];

// Il nome di un tipo di contenuto e di una tassonomia, con la lunghezza massima di WordPress.
const BARRIO_ACF_NAMES = [
	'acf-post-type' => [ 'post_type', 20 ],
	'acf-taxonomy'  => [ 'taxonomy', 32 ],
];

// Come ACF salva date e ore: il suo schema per la REST dice il formato ma accetta una stringa qualsiasi.
const BARRIO_ACF_DATES = [
	'date_picker'      => 'Ymd',
	'date_time_picker' => 'Y-m-d H:i:s',
	'time_picker'      => 'H:i:s',
];

function barrio_acf_agents_boot(): void {
	add_action( 'rest_api_init', 'barrio_acf_agents_rest' );
	add_filter( 'barrio_agents_rows', 'barrio_acf_agents_rows' );
	// Le funzioni della struttura sono di ACF 6.1.
	if ( ! function_exists( 'acf_import_internal_post_type' ) ) {
		return;
	}
	add_action( 'rest_api_init', 'barrio_acf_structure_rest' );
	add_filter( 'barrio_agents_rows', 'barrio_acf_structure_rows' );
	add_filter(
		'barrio_agents_groups',
		static fn( array $groups ): array => $groups + [
			'acf' => [
				'label'    => 'ACF',
				'switches' => [ 'read', 'write' ],
				'help'     => [
					'read'  => __( 'Reads the content types, taxonomies and field groups made with ACF, and the types of field it has.', 'barrio-suite-acf' ),
					'write' => __( 'Creates and changes the content types, taxonomies and field groups of ACF, and moves them to the trash.', 'barrio-suite-acf' ),
				],
			],
		]
	);
}

/**
 * Lo strumento dei campi, barrio_acf in Crea e Modifica un contenuto, il controllo di ACF prima di pubblicare.
 *
 * @param array<string, array<string, mixed>> $rows
 * @return array<string, array<string, mixed>>
 */
function barrio_acf_agents_rows( array $rows ): array {
	$rows['content-create']['args'][]       = 'barrio_acf';
	$rows['content-create']['description'] .= ' ' . __( 'The values of the ACF fields go in barrio_acf. Before creating a content of a type with fields, read them with Get the fields of a type and, unless the user already gave the values or asked you to fill them in, ask for the required ones, one at a time, then whether to fill in the others too; then create the draft and give the link to edit it (wp-admin/post.php?post=ID&action=edit on the address of the site). A draft can stay incomplete: say what is missing, as publishing refuses a required field left empty.', 'barrio-suite-acf' );
	$rows['content-update']['args'][]       = 'barrio_acf';
	$rows['content-update']['description'] .= ' ' . __( 'The values of the ACF fields go in barrio_acf, only the ones to change.', 'barrio-suite-acf' );
	// L'editor di ACF controlla i campi a ogni salvataggio di ciò che è online, non delle bozze.
	$rows['content-update']['check']  = static fn( array $input ): ?WP_Error => barrio_acf_agents_still( (int) $input['id'], (array) ( $input['barrio_acf'] ?? [] ) ) ?? ( Abilities::draft( (int) $input['id'] ) ? null : barrio_acf_agents_check( (int) $input['id'], (array) ( $input['barrio_acf'] ?? [] ) ) );
	$rows['content-publish']['check'] = static fn( array $input ): ?WP_Error => barrio_acf_agents_check( (int) $input['id'] );
	$usage                            = $rows['media-usage']['execute'];
	$rows['media-usage']['execute']   = static fn( array $input ): mixed => barrio_acf_agents_usage( $usage( $input ) );
	return $rows + [
		'content-fields' => [
			'group'       => 'content',
			'label'       => __( 'Get the fields of a type', 'barrio-suite-acf' ),
			'description' => __( 'Returns the ACF fields of a content type (type), of one content (id: its fields can depend on its template, terms or parent) or of an ACF block (block), by group: name, label, type, whether required, instructions, choices and the format of the value (value). Their values go in barrio_acf of Create a content and Update a content, by name: an image or a file is the id of a media, a content, a term or a user its id; a group or a clone is an object of its fields, a repeater a list of rows, each an object of its fields, a flexible content a list of rows with acf_fc_layout and the fields of the layout. The values of a block go in the data of its comment by the key of the field, in the same format: <!-- wp:acf/name {"name":"acf/name","data":{"field_…":"…"}} /-->.', 'barrio-suite-acf' ) . ' ' . __( 'Password fields are left out, also inside groups, repeaters and layouts: their values are secrets you neither read nor write. Say so when one is asked for; the field group from Get an ACF content type, taxonomy or field group lists them.', 'barrio-suite-acf' ),
			'schema'      => 'barrio_acf_agents_input',
			'execute'     => 'barrio_acf_agents_describe',
		],
	];
}

/**
 * Dove è usato un media, senza i campi di ACF che hanno il suo numero per altro: un termine, un contenuto, una quantità.
 * Solo un'immagine, un file e una galleria tengono l'id di un media.
 */
function barrio_acf_agents_usage( mixed $items ): mixed {
	if ( ! is_array( $items ) ) {
		return $items;
	}
	foreach ( $items as $i => $item ) {
		// ponytail: solo i campi del primo livello, un numero dentro un gruppo o un ripetitore resta nell'elenco.
		$fields               = barrio_acf_agents_fields( '', (int) $item['id'] );
		$items[ $i ]['where'] = array_values(
			array_filter(
				$item['where'],
				static fn( string $name ): bool => in_array( $name, [ 'content', 'featured_media' ], true ) || ! isset( $fields[ $name ] ) || in_array( $fields[ $name ]['type'], [ 'image', 'file', 'gallery' ], true )
			)
		);
	}
	return array_values( array_filter( $items, static fn( array $item ): bool => (bool) $item['where'] ) );
}

/** @return array<string, array<string, mixed>> */
function barrio_acf_agents_input(): array {
	// I blocchi ci sono solo con ACF PRO.
	$blocks = function_exists( 'acf_get_block_types' ) ? array_keys( acf_get_block_types() ) : [];
	return [
		'type' => [
			'type'        => 'string',
			'enum'        => Abilities::types( true ),
			'description' => __( 'A content type, such as page or post: the fields of a new content.', 'barrio-suite-acf' ),
		],
		'id'   => [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'A content: its fields.', 'barrio-suite-acf' ),
		],
	] + ( $blocks ? [
		'block' => [
			'type'        => 'string',
			'enum'        => $blocks,
			'description' => __( 'An ACF block, such as acf/hero: the fields of its data.', 'barrio-suite-acf' ),
		],
	] : [] );
}

/**
 * I gruppi di campi di un tipo, di un contenuto o di un blocco, con chi può scriverli: chi modifica quel contenuto o
 * i contenuti del tipo.
 *
 * @param array<string, mixed> $input
 * @return list<array{title: string, fields: list<array<string, mixed>>}>|WP_Error
 */
function barrio_acf_agents_describe( array $input ): array|WP_Error {
	$id    = (int) ( $input['id'] ?? 0 );
	$block = (string) ( $input['block'] ?? '' );
	$type  = (string) ( $id ? get_post_type( $id ) : $input['type'] ?? '' );
	$cap   = get_post_type_object( $type )?->cap->edit_posts;
	$can   = match ( true ) {
		'' !== $block => Roles::writes(),
		$id > 0       => current_user_can( 'edit_post', $id ),
		default       => is_string( $cap ) && current_user_can( $cap ), // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- la capability del tipo.
	};
	if ( ! $can ) {
		return new WP_Error( 'barrio_acf_forbidden', __( 'Give a content type or an ACF block, or a content you can edit.', 'barrio-suite-acf' ), [ 'status' => 403 ] );
	}
	$filter = match ( true ) {
		'' !== $block => [ 'block' => $block ],
		$id > 0       => [ 'post_id' => $id ],
		default       => [ 'post_type' => $type ],
	};
	$groups = [];
	foreach ( barrio_acf_agents_groups( $filter ) as $group ) {
		$groups[] = [
			'title'  => $group['title'],
			'fields' => array_map( static fn( array $field ): array => barrio_acf_agents_field( $field, '' !== $block ), array_values( $group['fields'] ) ),
		];
	}
	return $groups;
}

/**
 * Un campo come lo legge l'AI, con key per i blocchi, i cui dati sono per chiave. Il formato del valore è lo schema di
 * ACF per la REST; un gruppo, un clone e un ripetitore hanno invece i loro campi, un contenuto flessibile i layout.
 *
 * @param array<string, mixed> $field
 * @return array<string, mixed>
 */
function barrio_acf_agents_field( array $field, bool $key = false ): array {
	$sub = static fn( array $fields ): array => array_map( 'barrio_acf_agents_field', $fields );
	return array_filter(
		[
			'key'          => $key ? $field['key'] : null,
			'name'         => $field['name'],
			'label'        => $field['label'],
			'type'         => $field['type'],
			'required'     => (bool) $field['required'],
			'instructions' => $field['instructions'] ?? '',
			'choices'      => $field['choices'] ?? [],
			'layouts'      => isset( $field['layouts'] ) ? array_map(
				static fn( array $layout ): array => [
					'name'   => $layout['name'],
					'label'  => $layout['label'],
					'fields' => $sub( $layout['sub_fields'] ),
				],
				array_values( $field['layouts'] )
			) : null,
			'fields'       => isset( $field['sub_fields'] ) && ! isset( $field['layouts'] ) ? $sub( $field['sub_fields'] ) : null,
			'value'        => isset( $field['sub_fields'] ) || isset( $field['layouts'] ) ? null : barrio_acf_agents_schema( acf_get_field_rest_schema( $field ) ),
		],
		static fn( mixed $value ): bool => null !== $value && '' !== $value && [] !== $value
	);
}

/**
 * Lo schema di ACF per la REST in JSON Schema standard (ACF scrive anche int e float) e senza obbligatori: una bozza
 * può restare incompleta, li controlla Pubblicare.
 *
 * @param array<string, mixed> $schema
 * @return array<string, mixed>
 */
function barrio_acf_agents_schema( array $schema ): array {
	$types = [
		'int'   => 'integer',
		'float' => 'number',
	];
	foreach ( $schema as $key => $value ) {
		// Un campo che si chiama type o required è uno schema, non una lista.
		$list = is_array( $value ) && array_is_list( $value );
		if ( 'required' === $key && ( is_bool( $value ) || $list ) ) {
			unset( $schema[ $key ] );
		} elseif ( 'type' === $key && is_string( $value ) ) {
			$schema[ $key ] = $types[ $value ] ?? $value;
		} elseif ( 'type' === $key && $list ) {
			$schema[ $key ] = array_values( array_unique( array_map( static fn( string $type ): string => $types[ $type ] ?? $type, $value ) ) );
		} elseif ( is_array( $value ) ) {
			$schema[ $key ] = barrio_acf_agents_schema( $value );
		}
	}
	return $schema;
}

/**
 * I gruppi di campi come li mostra l'editor di ACF (per post_id, post_type o block), con i campi che l'AI legge e
 * scrive, per nome. Per chiave del gruppo: due possono avere lo stesso titolo.
 *
 * @param array<string, mixed> $filter
 * @return array<string, array{title: string, fields: array<string, array<string, mixed>>}>
 */
function barrio_acf_agents_groups( array $filter ): array {
	$groups = [];
	foreach ( acf_get_field_groups( $filter ) as $group ) {
		$groups[ $group['key'] ] = [
			'title'  => (string) $group['title'],
			'fields' => array_column( barrio_acf_agents_clean( acf_get_fields( $group ) ), null, 'name' ),
		];
	}
	return array_filter( $groups, static fn( array $group ): bool => (bool) $group['fields'] );
}

/**
 * I campi di un contenuto ($id) o, per uno nuovo, del suo tipo.
 *
 * @return array<string, array<string, mixed>>
 */
function barrio_acf_agents_fields( string $type, int $id ): array {
	return array_merge( ...array_column( barrio_acf_agents_groups( $id ? [ 'post_id' => $id ] : [ 'post_type' => $type ] ), 'fields' ) );
}

/**
 * ACF scrive le righe per posizione, e le password, che l'AI non vede, restano dov'erano: con una riga tolta, aggiunta o
 * spostata finirebbero in quella sbagliata. Solo per l'AI: Annulla rimette le righe di prima.
 *
 * @param array<string, mixed> $values
 */
function barrio_acf_agents_still( int $id, array $values ): ?WP_Error {
	$old = $values ? barrio_acf_agents_values( [ 'id' => $id ] ) : null;
	foreach ( null === $old ? [] : acf_get_field_groups( [ 'post_id' => $id ] ) as $group ) {
		/** @var array<string, mixed> $field */
		foreach ( acf_get_fields( $group ) as $field ) {
			if ( barrio_acf_agents_moved( $field, $old[ $field['name'] ] ?? null, $values[ $field['name'] ] ?? null ) ) {
				/* translators: %s: the name of a field. */
				return new WP_Error( 'barrio_acf_rows', sprintf( __( 'The rows of %s have passwords inside, which you do not see and would end up in the wrong row: change the values of the rows, all in the same order, but do not add, remove or move any. Who edits the content can do it in the editor.', 'barrio-suite-acf' ), $field['name'] ), [ 'status' => 400 ] );
			}
		}
	}
	return null;
}

/**
 * Se $now toglie, aggiunge o sposta delle righe di $old che hanno dentro una password, anche in un gruppo o in altre
 * righe. Le righe si riempiono e si svuotano tutte insieme.
 *
 * @param array<string, mixed> $field Come lo dà ACF, con le password.
 */
function barrio_acf_agents_moved( array $field, mixed $old, mixed $now ): bool {
	if ( ! $old || ! $now || ! is_array( $old ) || ! is_array( $now ) || ! barrio_acf_agents_secret( $field ) ) {
		return false;
	}
	[ $old, $now ] = in_array( $field['type'], [ 'repeater', 'flexible_content' ], true ) ? [ array_values( $old ), array_values( $now ) ] : [ [ $old ], [ $now ] ];
	if ( count( $old ) !== count( $now ) ) {
		return true;
	}
	foreach ( $now as $i => $row ) {
		// Una riga può avere solo i campi da cambiare.
		$same = array_filter( $old, static fn( mixed $was ): bool => array_intersect_key( (array) $was, (array) $row ) == $row ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- senza l'ordine delle chiavi, e con i numeri anche come testo.
		$kind = $row['acf_fc_layout'] ?? null;
		if ( ( $same && ! isset( $same[ $i ] ) ) || ( $old[ $i ]['acf_fc_layout'] ?? null ) !== $kind ) {
			return true;
		}
		$layout = array_column( $field['layouts'] ?? [], null, 'name' )[ $kind ] ?? $field;
		foreach ( $layout['sub_fields'] ?? [] as $inside ) {
			if ( barrio_acf_agents_moved( $inside, $old[ $i ][ $inside['name'] ] ?? null, $row[ $inside['name'] ] ?? null ) ) {
				return true;
			}
		}
	}
	return false;
}

/** @param array<string, mixed> $field */
function barrio_acf_agents_secret( array $field ): bool {
	foreach ( [ $field['sub_fields'] ?? [], ...array_column( $field['layouts'] ?? [], 'sub_fields' ) ] as $fields ) {
		foreach ( $fields as $inside ) {
			if ( 'password' === $inside['type'] || barrio_acf_agents_secret( $inside ) ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Senza le password, anche dentro gruppi, ripetitori e layout (i segreti restano fuori), i campi di layout (scheda,
 * messaggio, fisarmonica), che non hanno un valore, e i tipi che ACF non ha (il ripetitore senza PRO).
 *
 * @param array<int|string, array<string, mixed>> $fields
 * @return list<array<string, mixed>>
 */
function barrio_acf_agents_clean( array $fields ): array {
	$clean = [];
	foreach ( $fields as $field ) {
		if ( '' === $field['name'] || 'password' === $field['type'] || ! ( acf_get_field_type( $field['type'] )?->show_in_rest ) ) {
			continue;
		}
		if ( isset( $field['sub_fields'] ) ) {
			$field['sub_fields'] = barrio_acf_agents_clean( $field['sub_fields'] );
		}
		foreach ( $field['layouts'] ?? [] as $i => $layout ) {
			$field['layouts'][ $i ]['sub_fields'] = barrio_acf_agents_clean( $layout['sub_fields'] ?? [] );
		}
		$clean[] = $field;
	}
	return $clean;
}

// barrio_acf nei contenuti di ogni tipo pubblico: solo nel contesto edit, che chiede di poter modificare.
function barrio_acf_agents_rest(): void {
	foreach ( Abilities::types() as $type ) {
		register_rest_field(
			$type,
			'barrio_acf',
			[
				'schema'          => [
					'type'        => 'object',
					'description' => __( 'The values of the ACF fields, by name, in the format of Get the fields of a type.', 'barrio-suite-acf' ),
					'context'     => [ 'edit' ],
					'arg_options' => [
						'validate_callback' => static fn( mixed $values, WP_REST_Request $request, string $param ): true|WP_Error => barrio_acf_agents_validate( $values, $request, $param, $type ),
					],
				],
				'get_callback'    => 'barrio_acf_agents_values',
				'update_callback' => 'barrio_acf_agents_save',
			]
		);
	}
}

/**
 * I valori per chi può modificare il contenuto.
 *
 * @param array{id: int} $post
 * @return array<string, mixed>|null
 */
function barrio_acf_agents_values( array $post ): ?array {
	$id = (int) $post['id'];
	if ( ! current_user_can( 'edit_post', $id ) ) {
		return null;
	}
	return array_map( static fn( array $field ): mixed => acf_format_value_for_rest( acf_get_value( $id, $field ), $id, $field, 'light' ), barrio_acf_agents_fields( '', $id ) );
}

/**
 * Come la REST di ACF: lo schema di ogni campo e i controlli di ACF per la REST (una scelta che non c'è, un contenuto
 * di un altro tipo). Solo i campi del contenuto, o del tipo per uno nuovo.
 */
function barrio_acf_agents_validate( mixed $values, WP_REST_Request $request, string $param, string $type ): true|WP_Error {
	// WordPress valida prima di chiedere il permesso: a chi non può modificare risponde la rotta, senza i nomi e le
	// scelte dei campi.
	$id  = (int) $request['id'];
	$cap = get_post_type_object( $type )?->cap->edit_posts;
	if ( ! ( $id ? current_user_can( 'edit_post', $id ) : is_string( $cap ) && current_user_can( $cap ) ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- la capability del tipo.
		return true;
	}
	$valid = rest_validate_request_arg( $values, $request, $param );
	if ( true !== $valid ) {
		return $valid;
	}
	$fields  = barrio_acf_agents_fields( $type, $id );
	$unknown = array_diff_key( (array) $values, $fields );
	if ( $unknown ) {
		/* translators: %s: names of fields, separated by commas. */
		return new WP_Error( 'rest_invalid_param', sprintf( __( 'Not ACF fields of this content: %s. Get the fields of a type gives them.', 'barrio-suite-acf' ), implode( ', ', array_keys( $unknown ) ) ), [ 'status' => 400 ] );
	}
	foreach ( (array) $values as $name => $value ) {
		$field = [ 'prefix' => $param ] + $fields[ $name ];
		// ponytail: solo i campi del primo livello, una data dentro un gruppo o un ripetitore passa com'è.
		$format = BARRIO_ACF_DATES[ $field['type'] ] ?? '';
		$date   = $format && is_string( $value ) && '' !== $value ? DateTime::createFromFormat( "!{$format}", $value ) : null;
		if ( false === $date || ( $date && $date->format( $format ) !== $value ) ) {
			/* translators: 1: the name of a field, 2: a date format of PHP, like Ymd, 3: a date in that format. */
			return new WP_Error( 'rest_invalid_param', sprintf( __( '%1$s must be in the format %2$s, like %3$s.', 'barrio-suite-acf' ), "{$param}[{$name}]", $format, gmdate( $format ) ), [ 'status' => 400 ] );
		}
		$valid = rest_validate_value_from_schema( $value, barrio_acf_agents_schema( acf_get_field_rest_schema( $field ) ), "{$param}[{$name}]" );
		$valid = true === $valid ? apply_filters( "acf/validate_rest_value/type={$field['type']}", true, $value, $field ) : $valid; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- il filtro di ACF.
		if ( true !== $valid ) {
			/* translators: %s: the name of a field. */
			return is_wp_error( $valid ) ? $valid : new WP_Error( 'rest_invalid_param', sprintf( __( '%s is not valid.', 'barrio-suite-acf' ), "{$param}[{$name}]" ), [ 'status' => 400 ] );
		}
	}
	return true;
}

/**
 * Come la REST di ACF: chi non può scrivere HTML libero non lo scrive neanche nei campi, e dalla 6.8.11 ACF controlla i
 * permessi sui valori (un contenuto privato in una relazione).
 *
 * @param array<string, mixed> $values
 */
function barrio_acf_agents_save( array $values, WP_Post $post, string $name, WP_REST_Request $request ): true|WP_Error {
	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		return new WP_Error( 'barrio_acf_forbidden', __( 'You cannot edit this content.', 'barrio-suite-acf' ), [ 'status' => 403 ] );
	}
	$fields = barrio_acf_agents_fields( $post->post_type, (int) $request['id'] );
	$values = acf_allow_unfiltered_html() ? $values : wp_kses_post_deep( $values );
	$save   = static function () use ( $values, $fields, $post ): void {
		foreach ( array_intersect_key( $values, $fields ) as $key => $value ) {
			acf_update_value( $value, $post->ID, $fields[ $key ] );
		}
	};
	function_exists( '_acf_save_submitted_values' ) ? _acf_save_submitted_values( $save ) : $save();
	return true;
}

/**
 * Pubblicare come l'editor di ACF, che salva una bozza com'è ma pubblica solo con gli obbligatori pieni e i valori
 * nelle loro regole (le righe di un ripetitore, un'email, i controlli del sito). $values: quelli che la chiamata scrive.
 *
 * @param array<string, mixed> $values
 */
function barrio_acf_agents_check( int $id, array $values = [] ): ?WP_Error {
	// Un contenuto che non c'è lo dice la rotta.
	if ( ! get_post( $id ) ) {
		return null;
	}
	acf_reset_validation_errors();
	foreach ( acf_get_field_groups( [ 'post_id' => $id ] ) as $group ) {
		/** @var array<string, mixed> $field */
		foreach ( acf_get_fields( $group ) as $field ) {
			$written = array_key_exists( $field['name'], $values );
			$value   = $written ? $values[ $field['name'] ] : acf_get_value( $id, $field );
			// L'editor di ACF non manda, e quindi non controlla, un campo nascosto dalla logica condizionale.
			if ( ! $written && ! empty( $field['conditional_logic'] ) && ! $value && ! is_numeric( $value ) ) {
				continue;
			}
			// ponytail: un gruppo o un ripetitore scritto ora ha i campi per nome, e ACF li cerca per chiave: se ne
			// controllano le righe ma non i campi, finché non si traducono i nomi in chiavi.
			acf_validate_value( $value, $field, "acf[{$field['key']}]" );
		}
	}
	$errors = acf_get_validation_errors() ?: [];
	acf_reset_validation_errors();
	/* translators: %s: what is wrong with the fields, from ACF. */
	return $errors ? new WP_Error( 'barrio_acf_invalid', sprintf( __( 'Fill in the ACF fields first: %s', 'barrio-suite-acf' ), implode( '; ', array_column( $errors, 'message' ) ) ), [ 'status' => 400 ] ) : null;
}

/**
 * Gli strumenti del gruppo ACF.
 *
 * @param array<string, array<string, mixed>> $rows
 * @return array<string, array<string, mixed>>
 */
function barrio_acf_structure_rows( array $rows ): array {
	$item = '/barrio/v1/acf/(?P<id>\d+)';
	// Il frontend headless legge da WPGraphQL: un tipo o un gruppo nuovo ci va acceso, e va mostrato dal suo codice.
	$graphql = class_exists( 'WPGraphQL' ) ? ' ' . __( 'The frontend of this site reads it through WPGraphQL: set show_in_graphql to true with the GraphQL names (graphql_single_name and graphql_plural_name for a content type or a taxonomy, graphql_field_name for a field group, in camelCase), and tell the user that the frontend needs its own code to show what is new.', 'barrio-suite-acf' ) : '';
	return $rows + [
		'acf-list'        => [
			'group'       => 'acf',
			'label'       => __( 'List the ACF structure', 'barrio-suite-acf' ),
			'description' => __( 'Lists the content types, taxonomies and field groups made with ACF and saved in the database, or only one kind (kind): id, kind, key, title, whether active, the name of a content type (post_type) or of a taxonomy (taxonomy, with its content types in object_type) and the location rules of a field group. The ones only in code or in local JSON files are not here and cannot be changed.', 'barrio-suite-acf' ),
			'route'       => '/barrio/v1/acf',
		],
		'acf-get'         => [
			'group'       => 'acf',
			'label'       => __( 'Get an ACF content type, taxonomy or field group', 'barrio-suite-acf' ),
			'description' => __( 'Returns one content type, taxonomy or field group of ACF with its settings (settings) as the export of ACF gives them: a field group with its fields, each with its key.', 'barrio-suite-acf' ),
			'route'       => $item,
			'object'      => ObjectType::Post,
		],
		'acf-field-types' => [
			'group'       => 'acf',
			'label'       => __( 'Get the ACF field types', 'barrio-suite-acf' ),
			'description' => __( 'Returns the settings of the ACF field types given (types), with their values, to write the fields of a field group.', 'barrio-suite-acf' ),
			'route'       => '/barrio/v1/acf',
			'schema'      => static fn(): array => [
				'types' => [
					'type'     => 'array',
					'items'    => [
						'type' => 'string',
						'enum' => array_keys( acf_get_field_types() ),
					],
					'minItems' => 1,
					'required' => true,
				],
			],
			'execute'     => 'barrio_acf_structure_types',
		],
		'acf-create'      => [
			'group'       => 'acf',
			'label'       => __( 'Create an ACF content type, taxonomy or field group', 'barrio-suite-acf' ),
			'description' => __( 'Creates a content type, a taxonomy or a field group of ACF (kind) from its settings (settings), in the format of the export of ACF, without key: read a similar one first to copy its shape. A content type has post_type (at most 20 lowercase letters, digits, - and _), title (its plural name) and labels (name, singular_name); a taxonomy has taxonomy (at most 32), title, labels and its content types in object_type; a field group has title, fields and location. Each field has label, name (lowercase letters, digits and _), type and the settings of its type from Get the ACF field types, with sub_fields for a group or a repeater and layouts for a flexible content. location is a list of sets of rules: the group shows where all the rules of one set match, like [[{"param": "post_type", "operator": "==", "value": "book"}]]. Content types and taxonomies are in the REST API, and so in the tools of the Contents group, unless show_in_rest is false.', 'barrio-suite-acf' ) . $graphql,
			'route'       => '/barrio/v1/acf',
			'method'      => 'POST',
			'undo'        => 'trash',
			// Un tipo o una tassonomia ha subito menu e indirizzi, un gruppo di campi è subito nell'editor.
			'live'        => true,
			'idempotent'  => false,
			'object'      => ObjectType::Post,
		],
		'acf-update'      => [
			'group'       => 'acf',
			'label'       => __( 'Update an ACF content type, taxonomy or field group', 'barrio-suite-acf' ),
			'description' => __( 'Changes one content type, taxonomy or field group of ACF: read it first, then send only the settings to change. The settings left out stay as they are; to empty one send it empty, not null. Its key stays. In a field group fields is written whole: send every field that stays with its key and only its settings to change, as the others stay; a field without key is new and needs label and type, and a field left out is removed, its values staying in the database without it. The same for sub_fields and layouts. A content type or a taxonomy renamed (post_type, taxonomy) leaves its contents or terms under the old name.', 'barrio-suite-acf' ),
			'route'       => $item,
			'method'      => 'PUT',
			// Annulla riscrive l'esportazione di prima senza merge, per intero.
			'query'       => [ 'merge' => true ],
			'destructive' => true,
			'object'      => ObjectType::Post,
		],
		'acf-trash'       => [
			'group'       => 'acf',
			'label'       => __( 'Move an ACF content type, taxonomy or field group to the trash', 'barrio-suite-acf' ),
			'description' => __( 'Moves one content type, taxonomy or field group of ACF to its trash, where it can be restored from. Until then a content type or a taxonomy is not there (its contents and terms stay in the database) and the fields of a group do not show.', 'barrio-suite-acf' ),
			'route'       => $item,
			'method'      => 'DELETE',
			'undo'        => 'restore',
			'destructive' => true,
			'object'      => ObjectType::Post,
		],
	];
}

function barrio_acf_structure_can(): bool {
	return current_user_can( (string) acf_get_setting( 'capability' ) ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- quella di ACF.
}

// Le rotte della struttura, per chi ha la capability di ACF, come il suo editor.
function barrio_acf_structure_rest(): void {
	$kind     = [
		'type'        => 'string',
		'enum'        => array_keys( BARRIO_ACF_KINDS ),
		'description' => __( 'acf-post-type for a content type, acf-taxonomy for a taxonomy, acf-field-group for a field group.', 'barrio-suite-acf' ),
	];
	$settings = [
		'type'        => 'object',
		'required'    => true,
		'description' => __( 'The settings, in the format of the export of ACF.', 'barrio-suite-acf' ),
	];
	register_rest_route(
		'barrio/v1',
		'/acf',
		[
			[
				'methods'             => 'GET',
				'callback'            => 'barrio_acf_structure_list',
				'permission_callback' => 'barrio_acf_structure_can',
				'args'                => [ 'kind' => $kind ],
			],
			[
				'methods'             => 'POST',
				'callback'            => 'barrio_acf_structure_save',
				'permission_callback' => 'barrio_acf_structure_can',
				'args'                => [
					'kind'     => [ 'required' => true ] + $kind,
					'settings' => $settings,
				],
			],
		]
	);
	register_rest_route(
		'barrio/v1',
		'/acf/(?P<id>\d+)',
		[
			[
				'methods'             => 'GET',
				'callback'            => static fn( WP_REST_Request $request ): array|WP_Error => barrio_acf_structure_item( (int) $request['id'] ),
				'permission_callback' => 'barrio_acf_structure_can',
			],
			[
				'methods'             => 'PUT',
				'callback'            => 'barrio_acf_structure_save',
				'permission_callback' => 'barrio_acf_structure_can',
				'args'                => [
					'settings' => $settings,
					// true: ciò che settings lascia fuori resta com'è.
					'merge'    => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			],
			// Fuori dal cestino, acceso o spento: l'Annulla di Cestina.
			[
				'methods'             => 'POST',
				'callback'            => 'barrio_acf_structure_status',
				'permission_callback' => 'barrio_acf_structure_can',
				'args'                => [
					'status' => [
						'type'     => 'string',
						'enum'     => [ 'publish', 'acf-disabled' ],
						'required' => true,
					],
				],
			],
			[
				'methods'             => 'DELETE',
				'callback'            => 'barrio_acf_structure_status',
				'permission_callback' => 'barrio_acf_structure_can',
			],
		]
	);
}

/**
 * Solo quelli nel database, che si possono modificare: non quelli nel codice o solo nel JSON locale.
 *
 * @return list<array<string, mixed>>
 */
function barrio_acf_structure_list( WP_REST_Request $request ): array {
	$items = [];
	foreach ( $request['kind'] ? [ (string) $request['kind'] ] : array_keys( BARRIO_ACF_KINDS ) as $kind ) {
		foreach ( acf_get_raw_internal_post_type_posts( $kind ) as $raw ) {
			$items[] = [
				'id'   => (int) $raw['ID'],
				'kind' => $kind,
			] + array_intersect_key( $raw, array_flip( [ 'key', 'title', 'active', 'post_type', 'taxonomy', 'object_type', 'location' ] ) );
		}
	}
	return $items;
}

/**
 * Un tipo, una tassonomia o un gruppo con le impostazioni dell'esportazione di ACF (un gruppo con i suoi campi) e lo
 * stato del suo post, che l'Annulla di Cestina rimette.
 *
 * @return array{id: int, kind: string, status: string, settings: array<string, mixed>}|WP_Error
 */
function barrio_acf_structure_item( int $id ): array|WP_Error {
	$kind = (string) get_post_type( $id );
	if ( ! isset( BARRIO_ACF_KINDS[ $kind ] ) ) {
		return new WP_Error( 'rest_not_found', __( 'There is no ACF content type, taxonomy or field group with this id.', 'barrio-suite-acf' ), [ 'status' => 404 ] );
	}
	$item = acf_get_internal_post_type( $id, $kind ) ?: [];
	if ( 'acf-field-group' === $kind ) {
		$item['fields'] = acf_get_fields( $item );
	}
	return [
		'id'       => $id,
		'kind'     => $kind,
		'status'   => (string) get_post_status( $id ),
		'settings' => acf_prepare_internal_post_type_for_export( $item, $kind ),
	];
}

/**
 * Crea (POST, con kind) o riscrive (PUT) con l'importazione di ACF, che toglie i campi lasciati fuori. La chiave non
 * cambia. Un null vale come lasciato fuori; con merge ciò che è lasciato fuori resta com'è.
 *
 * @return array<string, mixed>|WP_Error
 */
function barrio_acf_structure_save( WP_REST_Request $request ): array|WP_Error {
	$id   = (int) $request['id'];
	$item = $id ? barrio_acf_structure_item( $id ) : null;
	if ( is_wp_error( $item ) ) {
		return $item;
	}
	$kind     = $item['kind'] ?? (string) $request['kind'];
	$merge    = $item && $request['merge'];
	$given    = barrio_acf_structure_nulls( (array) $request['settings'] );
	$settings = [
		'ID'  => $id,
		'key' => $item['settings']['key'] ?? uniqid( BARRIO_ACF_KINDS[ $kind ] ),
	] + ( $merge ? barrio_acf_structure_merge( $given, $item['settings'] ) : $given );
	if ( 'acf-field-group' === $kind ) {
		// Annulla riscrive l'esportazione di prima, con le chiavi dei campi tolti dopo: lì non si chiedono, e restano i
		// nomi doppi di un gruppo che li aveva già.
		$own    = $item && ! $merge ? null : array_column( acf_prepare_fields_for_import( $item['settings']['fields'] ?? [] ), 'key' );
		$broken = barrio_acf_structure_broken( $settings['fields'] ?? [], $own );
		if ( null !== $broken ) {
			return new WP_Error( 'rest_invalid_param', $broken, [ 'status' => 400 ] );
		}
		$settings['fields'] = barrio_acf_structure_fields( (array) ( $settings['fields'] ?? [] ) );
		$twice              = null === $own ? null : barrio_acf_structure_twice( $settings['fields'] );
		if ( null !== $twice ) {
			/* translators: %s: the name of a field. */
			return new WP_Error( 'rest_invalid_param', sprintf( __( 'More fields in the same list (fields, or the sub_fields of one field or layout) are named %s: give each its own name. Nothing was changed.', 'barrio-suite-acf' ), $twice ), [ 'status' => 400 ] );
		}
	}
	$name  = BARRIO_ACF_NAMES[ $kind ][0] ?? '';
	$error = barrio_acf_structure_check( $kind, $settings, (string) ( $item['settings'][ $name ] ?? '' ) );
	return $error ?? barrio_acf_structure_item( (int) acf_import_internal_post_type( $settings, $kind )['ID'] );
}

/**
 * Senza le impostazioni a null, a ogni livello: i modelli le mandano per dire "com'è", e ACF le salverebbe vuote. In un
 * elenco di campi un null resta, e lo rifiuta barrio_acf_structure_broken().
 *
 * @param array<string, mixed> $settings
 * @return array<string, mixed>
 */
function barrio_acf_structure_nulls( array $settings ): array {
	foreach ( $settings as $key => $value ) {
		if ( null === $value ) {
			unset( $settings[ $key ] );
		} elseif ( is_array( $value ) ) {
			$settings[ $key ] = array_is_list( $value )
				? array_map( static fn( mixed $item ): mixed => is_array( $item ) ? barrio_acf_structure_nulls( $item ) : $item, $value )
				: barrio_acf_structure_nulls( $value );
		}
	}
	return $settings;
}

/**
 * Ciò che la richiesta lascia fuori resta com'è: le impostazioni del record e, per chiave, quelle dei campi e dei layout
 * che ci sono già. Gli elenchi (fields, sub_fields, layouts) restano quelli dati: chi ne esce si toglie.
 *
 * @param array<string, mixed> $given
 * @param array<string, mixed> $current
 * @return array<string, mixed>
 */
function barrio_acf_structure_merge( array $given, array $current ): array {
	foreach ( [ 'fields', 'sub_fields', 'layouts' ] as $list ) {
		if ( ! is_array( $given[ $list ] ?? null ) || ! is_array( $current[ $list ] ?? null ) ) {
			continue;
		}
		$known          = array_column( array_filter( $current[ $list ], 'is_array' ), null, 'key' );
		$given[ $list ] = array_map(
			static function ( mixed $item ) use ( $known ): mixed {
				$old = is_array( $item ) && is_string( $item['key'] ?? null ) ? $known[ $item['key'] ] ?? null : null;
				if ( ! $old ) {
					return $item;
				}
				// Con un altro tipo i campi che aveva dentro non restano.
				$same = ( $item['type'] ?? $old['type'] ?? '' ) === ( $old['type'] ?? '' );
				return barrio_acf_structure_merge( $item, $same ? $old : array_diff_key( $old, array_flip( [ 'sub_fields', 'layouts' ] ) ) );
			},
			$given[ $list ]
		);
	}
	return $given + $current;
}

/**
 * Cosa non va nei campi, anche dentro, o null. Un campo o un layout che non è un oggetto, un campo senza tipo o uno
 * nuovo senza etichetta: l'importazione di ACF ne farebbe un campo di testo senza nome. Un campo nuovo con una chiave:
 * con quella di un altro gruppo ACF, che cerca un campo per chiave e prende il primo, avrebbe un doppione.
 *
 * @param list<mixed>|null $own Le chiavi dei campi che il gruppo ha già; null: etichetta e chiave non si guardano.
 */
function barrio_acf_structure_broken( mixed $fields, ?array $own ): ?string {
	$blank = static fn( mixed $value ): bool => ! is_string( $value ) || '' === trim( $value );
	$shape = __( 'Every item of fields, sub_fields and layouts must be an object, and every field needs a type and, when new, a label. Nothing was changed.', 'barrio-suite-acf' );
	foreach ( (array) $fields as $field ) {
		$key = is_array( $field ) ? $field['key'] ?? null : null;
		$new = null !== $own && ! in_array( $key, $own, true );
		if ( ! is_array( $field ) || $blank( $field['type'] ?? null ) || ( $new && $blank( $field['label'] ?? null ) ) ) {
			return $shape;
		}
		if ( $new && is_string( $key ) && '' !== $key ) {
			return barrio_acf_structure_taken( [ $key ] );
		}
		$inside = [ $field['sub_fields'] ?? [] ];
		foreach ( (array) ( $field['layouts'] ?? [] ) as $layout ) {
			if ( ! is_array( $layout ) ) {
				return $shape;
			}
			$inside[] = $layout['sub_fields'] ?? [];
		}
		foreach ( $inside as $sub_fields ) {
			$broken = barrio_acf_structure_broken( $sub_fields, $own );
			if ( null !== $broken ) {
				return $broken;
			}
		}
	}
	return null;
}

/**
 * Il primo nome ripetuto tra i campi di uno stesso elenco, anche dentro gruppi, ripetitori e layout, o null: due campi
 * con lo stesso nome salvano lo stesso meta, e uno copre l'altro. Schede, messaggi e fisarmoniche non hanno valori.
 *
 * @param array<int|string, array<string, mixed>> $fields Con i nomi, da barrio_acf_structure_fields().
 */
function barrio_acf_structure_twice( array $fields ): ?string {
	$names = array_column( array_filter( $fields, static fn( array $field ): bool => (bool) acf_get_field_type( (string) ( $field['type'] ?? '' ) )?->show_in_rest ), 'name' );
	$twice = array_diff_assoc( $names, array_unique( $names ) );
	if ( $twice ) {
		return (string) current( $twice );
	}
	foreach ( $fields as $field ) {
		foreach ( [ $field['sub_fields'] ?? [], ...array_column( (array) ( $field['layouts'] ?? [] ), 'sub_fields' ) ] as $inside ) {
			$name = barrio_acf_structure_twice( (array) $inside );
			if ( null !== $name ) {
				return $name;
			}
		}
	}
	return null;
}

/** @param array<int|string, mixed> $keys */
function barrio_acf_structure_taken( array $keys ): string {
	/* translators: %s: keys of fields, separated by commas. */
	return sprintf( __( 'Field keys that are not of this group, or given twice: %s. Leave key out for a new field: a key is only for a field that stays in its group. Nothing was changed.', 'barrio-suite-acf' ), implode( ', ', array_filter( $keys, 'is_scalar' ) ) );
}

/**
 * I controlli che l'editor di ACF fa nel browser: il titolo, il nome di un tipo o di una tassonomia libero e nelle
 * regole di WordPress, i tipi di campo e le regole di posizione che ACF conosce.
 *
 * @param array<string, mixed> $settings
 * @param string               $current Il nome del tipo o della tassonomia che si riscrive, che resta libero.
 */
function barrio_acf_structure_check( string $kind, array $settings, string $current ): ?WP_Error {
	$invalid = static fn( string $message ): WP_Error => new WP_Error( 'rest_invalid_param', $message, [ 'status' => 400 ] );
	if ( '' === trim( (string) ( $settings['title'] ?? '' ) ) ) {
		return $invalid( __( 'The settings have no title.', 'barrio-suite-acf' ) );
	}
	[ $key, $max ] = BARRIO_ACF_NAMES[ $kind ] ?? [ '', 0 ];
	$name          = (string) ( $settings[ $key ] ?? '' );
	if ( $max && ( ! preg_match( "/^[a-z0-9_-]{1,{$max}}$/", $name ) || in_array( $name, acf_get_wp_reserved_terms(), true ) || ( $name !== $current && ( post_type_exists( $name ) || taxonomy_exists( $name ) ) ) ) ) {
		/* translators: 1: post_type or taxonomy, 2: the longest name allowed. */
		return $invalid( sprintf( __( '%1$s must be a new name of at most %2$d lowercase letters, digits, - and _, and not one that WordPress keeps for itself.', 'barrio-suite-acf' ), $key, $max ) );
	}
	$fields = 'acf-field-group' === $kind ? acf_prepare_fields_for_import( $settings['fields'] ) : [];
	$keys   = array_column( $fields, 'key' );
	$twice  = array_diff_assoc( $keys, array_unique( $keys ) );
	if ( $twice ) {
		return $invalid( barrio_acf_structure_taken( $twice ) );
	}
	foreach ( array_column( $fields, 'type' ) as $type ) {
		if ( ! acf_get_field_type( (string) $type ) ) {
			/* translators: %s: the type given. */
			return $invalid( sprintf( __( 'Not an ACF field type: %s. Get the ACF field types gives them.', 'barrio-suite-acf' ), (string) $type ) );
		}
	}
	foreach ( 'acf-field-group' === $kind ? (array) ( $settings['location'] ?? [] ) : [] as $rules ) {
		foreach ( (array) $rules as $rule ) {
			$param = (string) ( ( (array) $rule )['param'] ?? '' );
			if ( ! acf_get_location_type( $param ) ) {
				/* translators: %s: the param of a location rule. */
				return $invalid( sprintf( __( 'Not an ACF location rule: %s.', 'barrio-suite-acf' ), $param ) );
			}
		}
	}
	return null;
}

/**
 * La chiave e il nome che l'AI non ha dato, a un campo nuovo e a un layout, anche dentro gruppi, ripetitori e
 * contenuti flessibili, come l'abilità di ACF: i campi dentro un layout la cercano per la sua chiave.
 *
 * @param array<int|string, mixed> $fields
 * @return array<int|string, array<string, mixed>>
 */
function barrio_acf_structure_fields( array $fields ): array {
	// Senza ID: ACF salverebbe il campo su quel post, qualunque cosa sia.
	$named = static fn( array $item, string $prefix ): array => [
		'key'  => is_string( $item['key'] ?? null ) && '' !== $item['key'] ? $item['key'] : uniqid( $prefix ),
		'name' => ( $item['name'] ?? '' ) ?: acf_slugify( (string) ( $item['label'] ?? '' ), '_' ),
	] + array_diff_key( $item, array_flip( [ 'ID', '_valid' ] ) );
	return array_map(
		static function ( mixed $field ) use ( $named ): array {
			$field = $named( (array) $field, 'field_' );
			if ( isset( $field['sub_fields'] ) ) {
				$field['sub_fields'] = barrio_acf_structure_fields( (array) $field['sub_fields'] );
			}
			if ( isset( $field['layouts'] ) ) {
				$field['layouts'] = array_map(
					static fn( mixed $layout ): array => [ 'sub_fields' => barrio_acf_structure_fields( (array) ( ( (array) $layout )['sub_fields'] ?? [] ) ) ] + $named( (array) $layout, 'layout_' ),
					(array) $field['layouts']
				);
			}
			return $field;
		},
		$fields
	);
}

/**
 * Cestina (DELETE), o rimette fuori dal cestino, acceso o spento (POST con status). ACF spegne i suoi filtri e non li
 * riaccende: le chiamate dopo, nella stessa richiesta, non vedrebbero i gruppi nel codice.
 *
 * @return array<string, mixed>|WP_Error
 */
function barrio_acf_structure_status( WP_REST_Request $request ): array|WP_Error {
	$item = barrio_acf_structure_item( (int) $request['id'] );
	if ( is_wp_error( $item ) ) {
		return $item;
	}
	$filters = acf_disable_filters();
	if ( 'DELETE' === $request->get_method() ) {
		acf_trash_internal_post_type( $item['id'], $item['kind'] );
	} else {
		acf_untrash_internal_post_type( $item['id'], $item['kind'] );
		acf_update_internal_post_type_active_status( $item['id'], 'publish' === $request['status'], $item['kind'] );
	}
	acf_enable_filters( $filters );
	return barrio_acf_structure_item( $item['id'] );
}

/**
 * Le impostazioni dei tipi di campo: lo schema per crearli da ACF 6.8, prima e con Secure Custom Fields i valori di
 * default.
 *
 * @param array{types: list<string>} $input
 * @return array<string, array<string, mixed>>|WP_Error
 */
function barrio_acf_structure_types( array $input ): array|WP_Error {
	if ( ! barrio_acf_structure_can() ) {
		return new WP_Error( 'barrio_acf_forbidden', __( 'You cannot manage the ACF structure.', 'barrio-suite-acf' ), [ 'status' => 403 ] );
	}
	$types = [];
	foreach ( $input['types'] as $name ) {
		$type           = acf_get_field_type( $name );
		$types[ $name ] = $type && method_exists( $type, 'get_field_creation_schema' ) ? $type->get_field_creation_schema() : (array) $type?->defaults;
	}
	return $types;
}
