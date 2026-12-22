<?php

namespace BarrioSuite\Forms;

use BarrioSuite\Forms\Model\Field;
use BarrioSuite\Forms\Submission\FileStore;

/**
 * Tipi di campo, con i nomi del prototipo più consent e hidden. Per ogni tipo: lo schema della
 * config (validato prima di ogni scrittura; il builder ne ricava il pannello), come normalizzare e
 * validare il valore inviato e come mostrarlo.
 *
 * @phpstan-type FieldText array{label?: string, placeholder?: string|null, error_message?: string|null, options?: array<string, string>|null}
 */
final class FieldTypes {

	// Tag ammessi nelle etichette: servono al link alla privacy policy nel consenso.
	private const LABEL_HTML = [
		'a'      => [
			'href'   => true,
			'target' => true,
			'rel'    => true,
		],
		'strong' => [],
		'em'     => [],
		'br'     => [],
	];

	private const INPUT_TYPES = [
		'email'      => 'email',
		'tel'        => 'tel',
		'number'     => 'number',
		'datepicker' => 'date',
	];

	/** @return array<string, string> Il nome di ogni tipo, nell'ordine del builder. */
	public static function labels(): array {
		return [
			'text'       => __( 'Text', 'barrio-suite' ),
			'email'      => __( 'Email', 'barrio-suite' ),
			'tel'        => __( 'Phone', 'barrio-suite' ),
			'number'     => __( 'Number', 'barrio-suite' ),
			'textarea'   => __( 'Paragraph', 'barrio-suite' ),
			'datepicker' => __( 'Date', 'barrio-suite' ),
			'select'     => __( 'Dropdown', 'barrio-suite' ),
			'radio'      => __( 'Radio buttons', 'barrio-suite' ),
			'checkbox'   => __( 'Checkboxes', 'barrio-suite' ),
			'file'       => __( 'File upload', 'barrio-suite' ),
			'consent'    => __( 'Consent', 'barrio-suite' ),
			'hidden'     => __( 'Hidden', 'barrio-suite' ),
			'page_break' => __( 'Page break', 'barrio-suite' ),
		];
	}

	/**
	 * title e description non contano per la validazione: il builder ne ricava il pannello.
	 *
	 * @return array<string, mixed>|null JSON Schema della config; null se il tipo non esiste.
	 */
	public static function schema( string $type ): ?array {
		$object  = static fn( array $properties = [], array $required = [] ): array => [
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		];
		$list    = static fn( array $items, string $title ): array => [
			'type'        => 'array',
			'title'       => $title,
			'items'       => [ 'type' => 'string' ] + $items,
			'minItems'    => 1,
			'uniqueItems' => true,
		];
		$pattern = [
			'pattern' => [
				'type'        => 'string',
				'minLength'   => 1,
				'title'       => __( 'Pattern', 'barrio-suite' ),
				'description' => __( 'A regular expression the whole value must match, for example [0-9]{5}.', 'barrio-suite' ),
			],
		];
		// I valori delle scelte, in ordine; le etichette tradotte stanno nei testi (options).
		$choices = [
			'choices' => $list(
				[
					'minLength' => 1,
					'maxLength' => 255,
				],
				__( 'Choices', 'barrio-suite' )
			),
		];
		// WCAG 1.3.5; email e telefono lo dicono già col tipo. labels sono le voci del builder.
		$autocomplete = [
			'name'               => __( 'Full name', 'barrio-suite' ),
			'given-name'         => __( 'First name', 'barrio-suite' ),
			'family-name'        => __( 'Last name', 'barrio-suite' ),
			'organization'       => __( 'Company', 'barrio-suite' ),
			'organization-title' => __( 'Job title', 'barrio-suite' ),
			'street-address'     => __( 'Street address', 'barrio-suite' ),
			'postal-code'        => __( 'Postal code', 'barrio-suite' ),
			'address-level2'     => __( 'City', 'barrio-suite' ),
			'address-level1'     => __( 'State or province', 'barrio-suite' ),
			'country-name'       => __( 'Country', 'barrio-suite' ),
		];
		return match ( $type ) {
			'text'                        => $object(
				$pattern + [
					'autocomplete' => [
						'type'        => 'string',
						'enum'        => array_keys( $autocomplete ),
						'labels'      => $autocomplete,
						'title'       => __( 'Autofill', 'barrio-suite' ),
						'description' => __( 'What this field asks for, so that browsers can fill it in.', 'barrio-suite' ),
					],
				]
			),
			'tel'                         => $object( $pattern ),
			'number'                      => $object(
				[
					'min' => [
						'type'  => 'number',
						'title' => __( 'Minimum', 'barrio-suite' ),
					],
					'max' => [
						'type'  => 'number',
						'title' => __( 'Maximum', 'barrio-suite' ),
					],
				]
			),
			'select'                      => $object(
				[
					'multiple' => [
						'type'        => 'boolean',
						'title'       => __( 'Multiple choices', 'barrio-suite' ),
						'description' => __( 'Visitors can pick more than one choice. Better than checkboxes when the choices are many.', 'barrio-suite' ),
					],
				] + $choices,
				[ 'choices' ]
			),
			'radio', 'checkbox'           => $object( $choices, [ 'choices' ] ),
			'file'                        => $object(
				[
					'extensions'  => $list( [ 'pattern' => '^[a-z0-9]+$' ], __( 'Allowed extensions', 'barrio-suite' ) ),
					'max_size_mb' => [
						'type'             => 'number',
						'minimum'          => 0,
						'exclusiveMinimum' => true,
						'title'            => __( 'Maximum size (MB)', 'barrio-suite' ),
						'description'      => __( 'Leave empty to use the server limit.', 'barrio-suite' ),
					],
				],
				[ 'extensions' ]
			),
			// Valore fisso, oppure preso dal parametro param dell'URL della pagina.
			'hidden'                      => $object(
				[
					'value' => [
						'type'  => 'string',
						'title' => __( 'Value', 'barrio-suite' ),
					],
					'param' => [
						'type'        => 'string',
						'pattern'     => '^[A-Za-z0-9_.-]+$',
						'title'       => __( 'URL parameter', 'barrio-suite' ),
						'description' => __( 'Takes the value from this parameter of the page URL, for example utm_campaign, instead of the fixed value.', 'barrio-suite' ),
					],
				]
			),
			'email', 'textarea', 'datepicker', 'consent', 'page_break' => $object(),
			default                       => null,
		};
	}

	// Prima di ogni scrittura (FormRepository): tipo esistente, config e condizioni conformi agli schemi.
	public static function check( Field $field ): ?string {
		$schema = self::schema( $field->type );
		if ( null === $schema ) {
			return "unknown type \"{$field->type}\".";
		}
		$valid = rest_validate_value_from_schema( $field->config, $schema, 'config' );
		if ( is_wp_error( $valid ) ) {
			return $valid->get_error_message();
		}
		// Un pattern non valido farebbe rifiutare ogni invio: meglio scoprirlo qui che dal visitatore.
		if ( isset( $field->config['pattern'] ) && false === @preg_match( self::regex( (string) $field->config['pattern'] ), '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return __( 'The pattern is not a valid regular expression.', 'barrio-suite' );
		}
		// WordPress la legge dal corpo come percorso della rotta REST: l'invio darebbe sempre 404.
		if ( 'rest_route' === $field->key ) {
			return __( 'WordPress reserves this key. Choose another one.', 'barrio-suite' );
		}
		// Il valore inviato passa da line(): una scelta con spazi ai bordi o doppi non si potrebbe mai inviare.
		foreach ( (array) ( $field->config['choices'] ?? [] ) as $choice ) {
			if ( self::line( $choice ) !== $choice ) {
				/* translators: %s: the value of a choice. */
				return sprintf( __( 'The choice "%s" has spaces at the start, at the end or doubled.', 'barrio-suite' ), $choice );
			}
		}
		// Sul sito FileStore::extensions() la toglierebbe senza dirlo.
		$refused = 'file' === $field->type ? array_diff( (array) $field->config['extensions'], FileStore::extensions( $field ) ) : [];
		if ( $refused ) {
			/* translators: %s: file extensions, for example "DWG, EXE". */
			return sprintf( __( 'These file types cannot be uploaded: %s.', 'barrio-suite' ), strtoupper( implode( ', ', $refused ) ) );
		}
		return Conditions::check( $field->conditions );
	}

	// Più di un valore: la checkbox e la select multipla.
	public static function multiple( Field $field ): bool {
		return 'checkbox' === $field->type || ( 'select' === $field->type && ! empty( $field->config['multiple'] ) );
	}

	/**
	 * Il valore inviato come lista di stringhe non vuote: una checkbox o una select multipla ne ha
	 * più d'uno, un campo vuoto nessuno. Per file $raw è l'elemento di $_FILES e il valore è il nome del file.
	 *
	 * @return list<string>
	 */
	public static function normalize( Field $field, mixed $raw ): array {
		$values = self::multiple( $field ) ? array_map( [ self::class, 'line' ], is_array( $raw ) ? array_values( $raw ) : [ $raw ] ) : match ( $field->type ) {
			'textarea'   => [ self::text( $raw ) ],
			'consent'    => [ in_array( $raw, [ true, 1, '1', 'on', 'true' ], true ) ? '1' : '' ],
			// Il valore fisso viene dalla config, non dal client.
			// Dall'URL può arrivare più lungo del limite (un click id): si taglia, perché l'errore sarebbe su
			// un campo che non si vede.
			'hidden'     => [ isset( $field->config['param'] ) ? mb_substr( self::line( $raw ), 0, self::max_length( $field ) ) : (string) ( $field->config['value'] ?? '' ) ],
			'file'       => [ is_array( $raw ) ? self::file( $raw ) : '' ],
			'page_break' => [],
			default      => [ self::line( $raw ) ],
		};
		return array_values( array_unique( array_filter( $values, static fn( string $v ): bool => '' !== $v ) ) );
	}

	/**
	 * Il file in sé lo controlla FileStore::check().
	 *
	 * @param list<string> $values Da normalize().
	 * @return string|null Il messaggio di errore.
	 */
	public static function validate( Field $field, array $values ): ?string {
		if ( [] === $values ) {
			return $field->required ? __( 'This field is required.', 'barrio-suite' ) : null;
		}
		foreach ( $values as $value ) {
			$error = 'file' === $field->type ? null : self::error( $field, $value );
			if ( null !== $error ) {
				return $error;
			}
		}
		return null;
	}

	/**
	 * Etichetta e controllo; il contenitore e il messaggio di errore li aggiunge Render.
	 *
	 * @param FieldText $text
	 */
	public static function render( Field $field, array $text, string $id ): string {
		$label = self::label_html( $text['label'] ?? '' ) . ( $field->required ? ' <span class="barrio-form__required" aria-hidden="true">*</span>' : '' );
		$attrs = [
			'id'               => $id,
			'name'             => $field->key,
			'required'         => $field->required,
			'aria-describedby' => "{$id}-error",
		];
		$above = sprintf( '<label class="barrio-form__label" for="%s">%s</label>', esc_attr( $id ), $label );

		switch ( $field->type ) {
			case 'textarea':
				return $above . '<textarea' . self::attrs(
					$attrs + [
						'placeholder' => $text['placeholder'] ?? null,
						'rows'        => 5,
						'maxlength'   => self::max_length( $field ),
					]
				) . '></textarea>';

			case 'select':
				$multiple = self::multiple( $field );
				// In una select multipla l'opzione vuota si potrebbe scegliere, e conterebbe per required.
				$options = $multiple ? '' : '<option value="">' . esc_html( $text['placeholder'] ?? '' ) . '</option>';
				foreach ( self::choices( $field, $text ) as $choice ) {
					$options .= sprintf( '<option value="%s">%s</option>', esc_attr( $choice['value'] ), esc_html( $choice['label'] ) );
				}
				$hint = '';
				if ( $multiple ) {
					$attrs                     = [
						'name'     => "{$field->key}[]",
						'multiple' => true,
					] + $attrs;
					$attrs['aria-describedby'] = "{$id}-hint {$id}-error";
					// Su desktop un clic senza Ctrl o Cmd sostituisce la scelta di prima. form.css lo nasconde sui telefoni.
					$hint = sprintf( '<p class="barrio-form__hint" id="%s-hint">%s</p>', esc_attr( $id ), esc_html__( 'Hold Ctrl (⌘ on Mac) to pick more than one.', 'barrio-suite' ) );
				}
				return $above . '<select' . self::attrs( $attrs ) . ">{$options}</select>{$hint}";

			case 'radio':
			case 'checkbox':
				$choices = '';
				foreach ( self::choices( $field, $text ) as $i => $choice ) {
					$input    = [
						'type'     => $field->type,
						'id'       => "{$id}-{$i}",
						'name'     => 'checkbox' === $field->type ? "{$field->key}[]" : $field->key,
						'value'    => $choice['value'],
						// Su una checkbox required vorrebbe dire "tutte": "almeno una" la controlla il JS.
						'required' => 'radio' === $field->type && $field->required,
					];
					$choices .= sprintf( '<div class="barrio-form__choice"><input%s><label for="%s">%s</label></div>', self::attrs( $input ), esc_attr( "{$id}-{$i}" ), esc_html( $choice['label'] ) );
				}
				if ( 'checkbox' === $field->type && $field->required ) {
					$label .= '<span class="barrio-form__sr"> ' . esc_html__( '(required)', 'barrio-suite' ) . '</span>';
				}
				return sprintf(
					'<fieldset class="barrio-form__choices"%s><legend class="barrio-form__label">%s</legend>%s</fieldset>',
					self::attrs(
						[
							'aria-describedby' => "{$id}-error",
							'data-required'    => 'checkbox' === $field->type && $field->required,
						]
					),
					$label,
					$choices
				);

			case 'consent':
				return sprintf(
					'<div class="barrio-form__choice"><input%s><label for="%s">%s</label></div>',
					self::attrs(
						[
							'type'  => 'checkbox',
							'value' => '1',
						] + $attrs
					),
					esc_attr( $id ),
					$label
				);

			case 'hidden':
				// Il valore fisso serve al JS per la logica condizionale; il server usa quello della config.
				return '<input' . self::attrs(
					[
						'type'       => 'hidden',
						'name'       => $field->key,
						'value'      => isset( $field->config['param'] ) ? null : $field->config['value'] ?? null,
						'data-param' => $field->config['param'] ?? null,
					]
				) . '>';

			case 'file':
				$extensions = FileStore::extensions( $field );
				$max_size   = FileStore::max_size( $field );
				$hint       = sprintf(
					/* translators: 1: allowed file extensions, for example "PDF, DOCX"; 2: maximum size, for example "5 MB". */
					__( 'Accepted formats: %1$s. Maximum size: %2$s.', 'barrio-suite' ),
					strtoupper( implode( ', ', $extensions ) ),
					size_format( $max_size )
				);
				return $above . '<input' . self::attrs(
					[
						'type'             => 'file',
						'accept'           => '.' . implode( ',.', FileStore::accepted( $field ) ),
						'data-max-size'    => $max_size,
						'aria-describedby' => "{$id}-hint {$id}-error",
					] + $attrs
				) . sprintf( '><p class="barrio-form__hint" id="%s-hint">%s</p>', esc_attr( $id ), esc_html( $hint ) );

			default:
				return $above . '<input' . self::attrs(
					[
						'type'         => self::INPUT_TYPES[ $field->type ] ?? 'text',
						'placeholder'  => $text['placeholder'] ?? null,
						'maxlength'    => 'number' === $field->type || 'datepicker' === $field->type ? null : self::max_length( $field ),
						'pattern'      => $field->config['pattern'] ?? null,
						'min'          => $field->config['min'] ?? null,
						'max'          => $field->config['max'] ?? null,
						'step'         => 'number' === $field->type ? 'any' : null,
						'autocomplete' => $field->config['autocomplete'] ?? [
							'email' => 'email',
							'tel'   => 'tel',
						][ $field->type ] ?? null,
					] + $attrs
				) . '>';
		}
	}

	/**
	 * Le scelte nell'ordine di config; una scelta senza etichetta mostra il valore.
	 *
	 * @param FieldText $text
	 * @return list<array{value: string, label: string}>
	 */
	public static function choices( Field $field, array $text ): array {
		$choices = [];
		foreach ( (array) ( $field->config['choices'] ?? [] ) as $value ) {
			$choices[] = [
				'value' => (string) $value,
				'label' => (string) ( $text['options'][ $value ] ?? $value ),
			];
		}
		return $choices;
	}

	public static function label_html( string $label ): string {
		return wp_kses( $label, self::LABEL_HTML );
	}

	private static function error( Field $field, string $value ): ?string {
		$config = $field->config;
		$max    = self::max_length( $field );
		if ( mb_strlen( $value ) > $max ) {
			/* translators: %d: maximum number of characters. */
			return sprintf( __( 'Please use at most %d characters.', 'barrio-suite' ), $max );
		}
		switch ( $field->type ) {
			case 'email':
				return is_email( $value ) ? null : __( 'Please enter a valid email address.', 'barrio-suite' );

			case 'number':
				if ( ! is_numeric( $value ) ) {
					return __( 'Please enter a number.', 'barrio-suite' );
				}
				if ( isset( $config['min'] ) && (float) $value < $config['min'] ) {
					/* translators: %s: minimum value. */
					return sprintf( __( 'Please enter a number greater than or equal to %s.', 'barrio-suite' ), $config['min'] );
				}
				if ( isset( $config['max'] ) && (float) $value > $config['max'] ) {
					/* translators: %s: maximum value. */
					return sprintf( __( 'Please enter a number less than or equal to %s.', 'barrio-suite' ), $config['max'] );
				}
				return null;

			case 'datepicker':
				// <input type="date"> invia sempre Y-m-d, qualunque sia il formato mostrato al visitatore.
				$valid = preg_match( '/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $date ) && checkdate( (int) $date[2], (int) $date[3], (int) $date[1] );
				return $valid ? null : __( 'Please enter a valid date.', 'barrio-suite' );

			case 'select':
			case 'radio':
			case 'checkbox':
				return in_array( $value, (array) $config['choices'], true ) ? null : __( 'Please choose one of the available options.', 'barrio-suite' );

			case 'text':
			case 'tel':
				$valid = ! isset( $config['pattern'] ) || preg_match( self::regex( (string) $config['pattern'] ), $value );
				return $valid ? null : __( 'Please match the requested format.', 'barrio-suite' );
		}
		return null;
	}

	private static function max_length( Field $field ): int {
		return 'textarea' === $field->type ? 10000 : 255;
	}

	// Come l'attributo pattern dell'HTML: deve corrispondere tutto il valore. Il delimitatore è un carattere che
	// nessuno scrive in un pattern: con uno visibile ci sarebbe da distinguere quello già preceduto da una barra.
	private static function regex( string $pattern ): string {
		return "\x01^(?:{$pattern})$\x01u";
	}

	/**
	 * Il nome del file inviato. Un elenco (campo[]) non è ammesso, ma non è un campo vuoto: il valore serve perché
	 * FileStore::check() lo rifiuti, invece di perdere i file senza dirlo.
	 *
	 * @param array<mixed> $upload Un elemento di $_FILES.
	 */
	private static function file( array $upload ): string {
		$error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
		if ( is_array( $error ) ) {
			return array_filter( $error, static fn( mixed $one ): bool => UPLOAD_ERR_NO_FILE !== $one ) ? 'files' : '';
		}
		return UPLOAD_ERR_NO_FILE === $error ? '' : self::line( $upload['name'] ?? '' );
	}

	// Una riga: spazi e a capo compressi. Con u anche gli spazi Unicode (il non separabile), come \s in form.js.
	private static function line( mixed $raw ): string {
		return (string) preg_replace( '/\s+/u', ' ', self::text( $raw ) );
	}

	// Testo senza caratteri di controllo (tranne tab e a capo) né UTF-8 non valido. Per il resto si
	// salva com'è e si fa l'escape quando si mostra.
	private static function text( mixed $raw ): string {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		$text = (string) preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]/', '', str_replace( "\r\n", "\n", wp_check_invalid_utf8( (string) $raw, true ) ) );
		// Come trim() in form.js, che toglie anche gli spazi Unicode.
		return (string) preg_replace( '/^\s+|\s+\z/u', '', $text );
	}

	/** @param array<string, string|int|float|bool|null> $attrs false e null omettono l'attributo. */
	private static function attrs( array $attrs ): string {
		$html = '';
		foreach ( $attrs as $name => $value ) {
			if ( true === $value ) {
				$html .= " {$name}";
			} elseif ( null !== $value && false !== $value ) {
				$html .= sprintf( ' %s="%s"', $name, esc_attr( (string) $value ) );
			}
		}
		return $html;
	}
}
