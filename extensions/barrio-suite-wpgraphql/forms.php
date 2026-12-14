<?php
// I form in GraphQL: hbForm, hbForms e hbSubmitForm, sopra la pipeline di invio del core.

use BarrioSuite\Forms\FieldTypes;
use BarrioSuite\Forms\Model\Field;
use BarrioSuite\Forms\Model\FormStatus;
use BarrioSuite\Forms\Repository\FormRepository;
use BarrioSuite\Forms\Submission\Submission;
use BarrioSuite\I18n;
use BarrioSuite\Period;
use GraphQL\Error\UserError;

defined( 'ABSPATH' ) || exit;

// Il pattern che i frontend usano per controllare le email nel browser, vicino a is_email().
const BARRIO_WPGRAPHQL_EMAIL = "^[A-Za-z0-9!#$%&'*+/=?^_`{|}~.-]+@[A-Za-z0-9-]+(\\.[A-Za-z0-9-]+)+$";

function barrio_wpgraphql_forms_boot(): void {
	// Priorità 9: prima del prototipo (10), che registra gli stessi nomi anche con il suo modulo Forms
	// disattivato. WPGraphQL tiene la prima registrazione e scarta le altre.
	add_action( 'graphql_register_types', 'barrio_wpgraphql_register', 9 );
}

function barrio_wpgraphql_register(): void {
	// Il resolver dà il valore interno (show), WPGraphQL risponde con il nome (SHOW).
	foreach ( [
		'HbConditionalLogicActionEnum' => [ 'Whether the field is shown or hidden when the rules are met.', [ 'show', 'hide' ] ],
		'HbConditionalLogicTypeEnum'   => [ 'Whether all or any of the rules must be met.', [ 'all', 'any' ] ],
		'HbFormAfterSubmitEnum'        => [ 'What happens after a successful submission: the message or a redirect to redirectUrl.', [ 'message', 'redirect' ] ],
	] as $name => [ $description, $values ] ) {
		register_graphql_enum_type(
			$name,
			[
				'description' => $description,
				'values'      => array_combine( array_map( 'strtoupper', $values ), array_map( static fn( string $value ): array => [ 'value' => $value ], $values ) ),
			]
		);
	}

	register_graphql_object_type(
		'HbFormOption',
		[
			'description' => 'A choice of a select, radio or checkbox field.',
			'fields'      => [
				'value' => barrio_wpgraphql_required( 'String', 'The value to submit.' ),
				'label' => barrio_wpgraphql_required( 'String', 'The label in the requested language.' ),
			],
		]
	);
	register_graphql_object_type(
		'HbConditionalLogicRule',
		[
			'description' => 'A rule of the conditional logic.',
			'fields'      => [
				'fieldName' => barrio_wpgraphql_required( 'String', 'The name of the field the rule reads.' ),
				'operator'  => barrio_wpgraphql_required( 'String', '=, !=, >, <, contains, starts_with, ends_with, empty, not_empty.' ),
				'value'     => barrio_wpgraphql_string(),
			],
		]
	);
	register_graphql_object_type(
		'HbConditionalLogic',
		[
			'description' => 'When the field is shown. The server applies the same logic: hidden fields are neither required nor saved.',
			'fields'      => [
				'action'    => barrio_wpgraphql_required( 'HbConditionalLogicActionEnum', 'Show or hide the field when the rules are met.' ),
				'logicType' => barrio_wpgraphql_required( 'HbConditionalLogicTypeEnum', 'All or any of the rules.' ),
				'rules'     => barrio_wpgraphql_list( 'HbConditionalLogicRule' ),
			],
		]
	);
	register_graphql_object_type(
		'HbFormField',
		[
			'description' => 'A field of a form.',
			'fields'      => [
				'name'             => barrio_wpgraphql_required( 'String', 'The key of the field: the name to submit its value with.' ),
				'type'             => barrio_wpgraphql_required( 'String', 'text, email, textarea, tel, number, datepicker, select, radio, checkbox, file, hidden or the type of an extension. A consent is a checkbox with one choice, whose label has the links.' ),
				'label'            => barrio_wpgraphql_string( 'May contain links, strong, em and br (the privacy policy link of a consent).' ),
				'placeholder'      => barrio_wpgraphql_string(),
				'errorMessage'     => barrio_wpgraphql_string( 'The custom error message, if any.' ),
				'isRequired'       => barrio_wpgraphql_required( 'Boolean' ),
				'isMultiple'       => barrio_wpgraphql_required( 'Boolean', 'A select where more than one choice can be picked: its values are submitted like those of a checkbox.' ),
				'pattern'          => barrio_wpgraphql_string( 'A regular expression the whole value must match.' ),
				'min'              => barrio_wpgraphql_string( 'Number fields.' ),
				'max'              => barrio_wpgraphql_string( 'Number fields.' ),
				'format'           => barrio_wpgraphql_string( 'How a datepicker shows and submits the date: dd/MM/yyyy (yyyy-MM-dd is accepted too).' ),
				'options'          => [ 'type' => [ 'list_of' => [ 'non_null' => 'HbFormOption' ] ] ],
				'conditionalLogic' => [
					'type'        => 'HbConditionalLogic',
					'description' => 'Null when the field is always shown.',
				],
			],
		]
	);
	register_graphql_object_type(
		'HbFormSettings',
		[
			'description' => 'What happens on submit.',
			'fields'      => [
				'submitText'     => barrio_wpgraphql_string(),
				'successMessage' => barrio_wpgraphql_string( 'Empty for the standard message.' ),
				'afterSubmit'    => barrio_wpgraphql_required( 'HbFormAfterSubmitEnum' ),
				'redirectUrl'    => barrio_wpgraphql_string(),
			],
		]
	);
	register_graphql_object_type(
		'HbFormStep',
		[
			'description' => 'A page of a multistep form.',
			'fields'      => [
				'fields' => barrio_wpgraphql_list( 'HbFormField' ),
			],
		]
	);
	register_graphql_object_type(
		'HbForm',
		[
			'description' => 'A form in the requested language.',
			'fields'      => [
				'databaseId' => barrio_wpgraphql_required( 'Int' ),
				'versionId'  => barrio_wpgraphql_required( 'Int', 'The version of the fields and their texts: to submit with the form, so the entry records what the visitor read.' ),
				'title'      => barrio_wpgraphql_string( 'Internal: only for users who can list the forms.' ),
				'createdAt'  => barrio_wpgraphql_required( 'String', 'ISO 8601 in UTC.' ),
				'updatedAt'  => barrio_wpgraphql_required( 'String', 'ISO 8601 in UTC.' ),
				'fields'     => barrio_wpgraphql_list( 'HbFormField', 'All the fields, without page breaks.' ),
				'steps'      => barrio_wpgraphql_list( 'HbFormStep', 'The fields split by page breaks: one step without them.' ),
				'settings'   => barrio_wpgraphql_required( 'HbFormSettings' ),
			],
		]
	);
	register_graphql_object_type(
		'HbFormListItem',
		[
			'description' => 'A form in the list.',
			'fields'      => [
				'databaseId' => barrio_wpgraphql_required( 'Int' ),
				'title'      => barrio_wpgraphql_string(),
				'entryCount' => [
					'type'        => 'Int',
					'description' => 'Null for users who cannot manage the forms or the entries.',
				],
				'createdAt'  => barrio_wpgraphql_required( 'String', 'ISO 8601 in UTC.' ),
			],
		]
	);
	register_graphql_object_type(
		'HbFormError',
		[
			'description' => 'Why a submission was rejected.',
			'fields'      => [
				'name'    => barrio_wpgraphql_string( 'The name of the field; null for an error of the whole form, like a closed form.' ),
				'message' => barrio_wpgraphql_required( 'String', 'In the language of the submission, without the label of the field.' ),
			],
		]
	);
	register_graphql_input_type(
		'HbFormFieldInput',
		[
			'description' => 'The value of a field.',
			'fields'      => [
				'name'  => barrio_wpgraphql_required( 'String', 'The name of the field. Values for extensions, like the reCAPTCHA token, start with _ (_barrio_recaptcha).' ),
				'value' => barrio_wpgraphql_string( 'Checkboxes and multiple selects: the values separated by commas, or "Label: true | Label: false". Files: {"content": base64, "filename": "…"} as JSON.' ),
			],
		]
	);

	register_graphql_field(
		'RootQuery',
		'hbForm',
		[
			'type'        => 'HbForm',
			'description' => 'A form, null if it does not exist or is in the trash.',
			'args'        => [
				'id'       => barrio_wpgraphql_required( 'Int' ),
				'language' => barrio_wpgraphql_string( 'A language code, like en. Without it, or if it is not active, the main language.' ),
			],
			'resolve'     => static fn( mixed $root, array $args ): ?array => barrio_wpgraphql_form( $args['id'], $args['language'] ?? null ),
		]
	);
	register_graphql_field(
		'RootQuery',
		'hbForms',
		[
			'type'        => [ 'list_of' => [ 'non_null' => 'HbFormListItem' ] ],
			'description' => 'The forms that are not in the trash, the newest first. Needs a user who can edit posts or manage the entries.',
			'resolve'     => 'barrio_wpgraphql_forms',
		]
	);
	register_graphql_mutation(
		'hbSubmitForm',
		[
			'description'         => 'Submits a form. A rejected submission comes back with success false, not as a GraphQL error.',
			'inputFields'         => [
				'formId'    => barrio_wpgraphql_required( 'Int' ),
				'fields'    => barrio_wpgraphql_list( 'HbFormFieldInput' ),
				'language'  => barrio_wpgraphql_string( 'The language the form was shown in.' ),
				'pageUrl'   => barrio_wpgraphql_string( 'The page of the form: saved without query string and fragment.' ),
				'versionId' => [
					'type'        => 'Int',
					'description' => 'The versionId of the form that was shown. Without it, the current version. If that version is no longer accepted the submission is rejected: reload the form.',
				],
			],
			'outputFields'        => [
				'success' => barrio_wpgraphql_required( 'Boolean' ),
				'message' => barrio_wpgraphql_string( 'The success message, or the first error with the label of its field.' ),
				'entryId' => [ 'type' => 'Int' ],
				'errors'  => barrio_wpgraphql_list( 'HbFormError', 'One per field, or one for the whole form. Empty on success.' ),
			],
			'mutateAndGetPayload' => 'barrio_wpgraphql_submit',
		]
	);
}

/** @return array<string, mixed>|null */
function barrio_wpgraphql_form( int $id, mixed $lang ): ?array {
	$form = FormRepository::get( $id );
	if ( null === $form || FormStatus::Trash === $form->status ) {
		return null;
	}
	$lang  = I18n::resolve( $lang );
	$text  = I18n::pick( $form->i18n, $lang );
	$steps = [ [ 'fields' => [] ] ];
	foreach ( $form->current->fields as $field ) {
		if ( 'page_break' === $field->type ) {
			$steps[] = [ 'fields' => [] ];
		} else {
			$steps[ array_key_last( $steps ) ]['fields'][] = barrio_wpgraphql_field( $field, I18n::pick( $field->i18n, $lang ) );
		}
	}
	return [
		'databaseId' => $form->id,
		'versionId'  => $form->current->id,
		// Il titolo è interno, come in hbForms.
		'title'      => current_user_can( 'edit_posts' ) || current_user_can( 'barrio_manage_entries' ) ? $form->title : null,
		'createdAt'  => Period::iso( $form->created_at ),
		'updatedAt'  => Period::iso( $form->updated_at ),
		'fields'     => array_merge( ...array_column( $steps, 'fields' ) ),
		'steps'      => $steps,
		'settings'   => [
			'submitText'     => $text['submit_label'] ?? '',
			// Vuoto: il frontend mostra il suo messaggio standard, già tradotto.
			'successMessage' => $text['success_message'] ?? '',
			'afterSubmit'    => isset( $text['success_url'] ) ? 'redirect' : 'message',
			'redirectUrl'    => $text['success_url'] ?? '',
		],
	];
}

/**
 * @param array{label?: string, placeholder?: string|null, error_message?: string|null, options?: array<string, string>|null} $text
 * @return array<string, mixed>
 */
function barrio_wpgraphql_field( Field $field, array $text ): array {
	$config = $field->config;
	// I frontend headless non conoscono il consenso: lo mostrano come una checkbox con una sola scelta, con il
	// link nell'etichetta della scelta, com'era la privacy nel prototipo.
	$consent = 'consent' === $field->type;
	return [
		'name'             => $field->key,
		'type'             => $consent ? 'checkbox' : $field->type,
		'label'            => $consent ? '' : FieldTypes::label_html( $text['label'] ?? '' ),
		'placeholder'      => $text['placeholder'] ?? '',
		'errorMessage'     => $text['error_message'] ?? '',
		'isRequired'       => $field->required,
		'isMultiple'       => ! empty( $config['multiple'] ),
		'pattern'          => $config['pattern'] ?? ( 'email' === $field->type ? BARRIO_WPGRAPHQL_EMAIL : '' ),
		'min'              => isset( $config['min'] ) ? (string) $config['min'] : null,
		'max'              => isset( $config['max'] ) ? (string) $config['max'] : null,
		'format'           => 'datepicker' === $field->type ? 'dd/MM/yyyy' : '',
		'options'          => $consent ? [
			[
				'value' => '1',
				'label' => FieldTypes::label_html( $text['label'] ?? '' ),
			],
		] : FieldTypes::choices( $field, $text ),
		'conditionalLogic' => null === $field->conditions ? null : [
			'action'    => $field->conditions['action'],
			'logicType' => $field->conditions['logic'],
			'rules'     => array_map(
				static fn( array $rule ): array => [
					'fieldName' => $rule['field'],
					'operator'  => $rule['operator'],
					'value'     => $rule['value'] ?? '',
				],
				(array) $field->conditions['rules']
			),
		],
	];
}

/** @return list<array<string, mixed>> */
function barrio_wpgraphql_forms(): array {
	// Come GET /barrio/v1/forms: titoli e conteggi non sono pubblici, al contrario del prototipo.
	if ( ! current_user_can( 'edit_posts' ) && ! current_user_can( 'barrio_manage_entries' ) ) {
		throw new UserError( esc_html__( 'Sorry, you are not allowed to list the forms.', 'barrio-suite-wpgraphql' ) );
	}
	$forms = [];
	foreach ( FormRepository::all() as $form ) {
		if ( FormStatus::Trash->value !== $form['status'] ) {
			$forms[] = [
				'databaseId' => $form['id'],
				'title'      => $form['title'],
				'entryCount' => current_user_can( 'barrio_manage_forms' ) || current_user_can( 'barrio_manage_entries' ) ? $form['entries'] : null,
				'createdAt'  => Period::iso( $form['created_at'] ),
			];
		}
	}
	return $forms;
}

/**
 * La pipeline di invio del core, come la REST. Un invio rifiutato torna con success false; un'eccezione la
 * gestisce WPGraphQL (il messaggio solo con il suo debug attivo).
 *
 * @param array{formId: int, fields: list<array{name: string, value?: string|null}>, language?: string|null, pageUrl?: string|null, versionId?: int|null} $input
 * @return array<string, mixed>
 */
function barrio_wpgraphql_submit( array $input ): array {
	$form = FormRepository::get( $input['formId'] );
	$lang = I18n::resolve( $input['language'] ?? null );
	if ( null === $form || FormStatus::Trash === $form->status ) {
		return barrio_wpgraphql_failure( I18n::in( $lang, static fn(): string => __( 'Form not found.', 'barrio-suite-wpgraphql' ) ) );
	}

	// I valori si leggono con i campi della versione mostrata. Se non vale più, la pipeline rifiuta l'invio (dopo
	// un form chiuso), quindi qui bastano i campi della corrente.
	$version = Submission::version( $form, (int) ( $input['versionId'] ?? 0 ) );
	$fields  = [];
	foreach ( ( $version instanceof WP_Error ? $form->current : $version )->fields as $field ) {
		$fields[ $field->key ] = $field;
	}
	$values = [];
	$files  = [];
	foreach ( $input['fields'] as $item ) {
		$key   = $item['name'];
		$value = (string) ( $item['value'] ?? '' );
		$type  = isset( $fields[ $key ] ) ? $fields[ $key ]->type : null;
		if ( 'file' === $type ) {
			// Con il campo ripetuto, il file temporaneo di una seconda copia non verrebbe mai cancellato.
			$files[ $key ] ??= barrio_wpgraphql_file( $value );
		} elseif ( null !== $type && FieldTypes::multiple( $fields[ $key ] ) ) {
			$values[ $key ] = barrio_wpgraphql_checked( $fields[ $key ], $value, $lang );
		} elseif ( 'consent' === $type ) {
			// La checkbox di barrio_wpgraphql_field(): "Etichetta: true" se spuntata, oppure il valore 1.
			$values[ $key ] = preg_match( '/: true$/', $value ) ? '1' : $value;
		} elseif ( 'datepicker' === $type ) {
			// Il formato di HbFormField.format; la pipeline vuole Y-m-d.
			$values[ $key ] = preg_replace( '#^(\d{2})[/.-](\d{2})[/.-](\d{4})$#', '$3-$2-$1', trim( $value ) );
		} else {
			$values[ $key ] = $value;
		}
	}
	$values['_barrio_lang']    = $lang;
	$values['_barrio_url']     = $input['pageUrl'] ?? null;
	$values['_barrio_version'] = $input['versionId'] ?? null;
	// Il segno del JavaScript serve contro i bot che inviano l'HTML: un client GraphQL non ne ha. Restano
	// il limite per IP e i captcha delle estensioni (_barrio_recaptcha tra i campi).
	$values['_barrio_js'] = '1';
	$files                = array_filter( $files );

	// Con l'application password di un frontend headless l'IP è quello del suo server, lo stesso per tutti
	// i visitatori: il limite per IP bloccherebbe l'intero sito. Solo per chi può scrivere contenuti (edit_posts),
	// come l'utente del frontend: un Sottoscrittore resta limitato come un anonimo.
	$ip = current_user_can( 'edit_posts' ) ? null : sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
	try {
		$entry = I18n::in( $lang, static fn() => Submission::process( $form, $values, $files, $ip ?: null ) );
	} finally {
		// Quelli accettati sono già stati spostati nella cartella protetta.
		foreach ( $files as $file ) {
			wp_delete_file( $file['tmp_name'] ?? '' );
		}
	}

	if ( $entry instanceof WP_Error ) {
		$errors = [];
		foreach ( (array) ( $entry->get_error_data()['fields'] ?? [] ) as $key => $error ) {
			$errors[] = [
				'name'    => (string) $key,
				'message' => (string) $error,
			];
		}
		if ( ! $errors ) {
			return barrio_wpgraphql_failure( $entry->get_error_message() );
		}
		// L'errore può riguardare un nome che il form non ha, come quello di un filtro.
		$field = $fields[ $errors[0]['name'] ] ?? null;
		$label = $field ? wp_strip_all_tags( I18n::pick( $field->i18n, $lang )['label'] ?? '' ) : '';
		return barrio_wpgraphql_failure( '' === $label ? $errors[0]['message'] : "{$label}: {$errors[0]['message']}", $errors );
	}
	return [
		'success' => true,
		'message' => I18n::pick( $form->i18n, $lang )['success_message'] ?? I18n::in( $lang, static fn(): string => __( 'Thank you, your submission has been received.', 'barrio-suite-wpgraphql' ) ),
		'entryId' => $entry->id,
		'errors'  => [],
	];
}

/**
 * @param list<array{name: string, message: string}> $errors Gli errori dei campi; senza, uno del form.
 * @return array<string, mixed>
 */
function barrio_wpgraphql_failure( string $message, array $errors = [] ): array {
	return [
		'success' => false,
		'message' => $message,
		'entryId' => null,
		'errors'  => $errors ?: [
			[
				'name'    => null,
				'message' => $message,
			],
		],
	];
}

/**
 * Il file come {"content": base64, "filename": "…"}, in un file temporaneo che passa da FileStore::check()
 * come un upload: il nome scelto dal client non decide né dove né come si salva.
 *
 * @return array{name: string, tmp_name?: string, error: int}|null Un elemento di $_FILES; null senza file.
 */
function barrio_wpgraphql_file( string $value ): ?array {
	if ( '' === $value ) {
		return null;
	}
	$data    = json_decode( $value, true );
	$name    = is_array( $data ) && is_string( $data['filename'] ?? null ) && '' !== $data['filename'] ? $data['filename'] : 'file';
	$encoded = is_array( $data ) && is_string( $data['content'] ?? null ) ? $data['content'] : null;
	// Prima di decodificare, che raddoppia la memoria.
	if ( strlen( (string) $encoded ) > wp_max_upload_size() * 4 / 3 + 4 ) {
		return [
			'name'  => $name,
			'error' => UPLOAD_ERR_INI_SIZE,
		];
	}
	$content = null === $encoded ? false : base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- il file inviato in base64.
	// tempnam() e non wp_tempnam(), che sta nei file dell'admin e in una richiesta GraphQL non c'è.
	$tmp = false === $content ? false : tempnam( get_temp_dir(), 'barrio' );
	if ( false === $tmp || false === file_put_contents( $tmp, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		// Un upload non riuscito: FileStore::check() risponde con il suo messaggio.
		return [
			'name'  => $name,
			'error' => UPLOAD_ERR_PARTIAL,
		];
	}
	return [
		'name'     => $name,
		'tmp_name' => $tmp,
		'error'    => UPLOAD_ERR_OK,
	];
}

/**
 * Le checkbox e le select multiple come le inviano i frontend headless: "Etichetta: true | Etichetta: false",
 * con le etichette nella lingua del form, oppure i valori separati da virgole.
 *
 * @return list<string> I valori delle scelte; uno sconosciuto resta com'è e la pipeline lo rifiuta.
 */
function barrio_wpgraphql_checked( Field $field, string $value, string $lang ): array {
	$choices = FieldTypes::choices( $field, I18n::pick( $field->i18n, $lang ) );
	$values  = array_column( $choices, 'value', 'label' ) + array_column( $choices, 'value', 'value' );
	if ( isset( $values[ $value ] ) ) {
		return [ $values[ $value ] ];
	}
	$parts = explode( ' | ', $value );
	if ( preg_match( '/: (true|false)$/', $parts[0] ) ) {
		$checked = array_map( static fn( string $part ): string => substr( $part, 0, -6 ), array_filter( $parts, static fn( string $part ): bool => str_ends_with( $part, ': true' ) ) );
	} else {
		// ponytail: una scelta con una virgola si riconosce solo se è l'unica; altrimenti va inviata come "Etichetta: true".
		$checked = explode( ',', $value );
	}
	return array_values( array_map( static fn( string $choice ): string => $values[ trim( $choice ) ] ?? trim( $choice ), $checked ) );
}
