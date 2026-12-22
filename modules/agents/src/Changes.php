<?php

namespace BarrioSuite\Agents;

use BarrioSuite\I18n;
use Text_Diff;
use Text_Diff_Op_copy;
use WP_Term;

/**
 * Ciò che una funzione in attesa di Conferma cambia, in parole, per la card della pagina e per il messaggio di
 * WhatsApp: righe {label, value} con le etichette dell'admin al posto delle chiavi più comuni (le altre come sono), i
 * nomi al posto degli id, i testi senza blocchi e per replace il prima e il dopo, con dopo i link e il codice che il
 * testo semplice nasconde (Markup). Una riga whole non si accorcia né si toglie, una code è un file, da aprire. Il
 * modello ha sempre gli argomenti.
 *
 * @phpstan-import-type Row from Abilities
 * @phpstan-type Line array{label: string, value: string, whole?: true, code?: true}
 */
final class Changes {

	// Un testo più lungo si accorcia, con quanti caratteri ha.
	private const LONG = 300;

	private const NONE = '—';

	// Oggetti che raccolgono altri campi: la loro chiave non va nell'etichetta.
	private const WRAPPERS = [ 'i18n', 'meta', 'settings', 'barrio_acf', 'week' ];

	// Le chiavi con l'id di un contenuto, di un media o di una voce di menu.
	private const POSTS = [ 'featured_media', 'image_id', 'image', '_barrio_seo_image', 'default_image', 'logo', 'object_id', 'post', 'parent' ];

	// Senza riga: id e ids sono già nell'etichetta della funzione, con il loro titolo; type e taxonomy servono alla rotta.
	private const SKIP = [ 'id', 'ids', 'type', 'taxonomy', 'object', 'base_version' ];

	/**
	 * Le righe di una chiamata, senza i valori vuoti che non tolgono niente. Prima di tutte, se la modifica si vede
	 * subito sul sito: un contenuto già pubblicato, o ciò che va online subito (live). In fondo i link e il codice che
	 * aggiunge.
	 *
	 * @param Row                  $row
	 * @param array<string, mixed> $args
	 * @return list<Line>
	 */
	public static function lines( array $row, array $args ): array {
		$typed = $row['typed'] ?? '';
		// Una voce di menu di una categoria: object_id è un termine, non un contenuto.
		if ( 'taxonomy' === ( $args['type'] ?? null ) && is_numeric( $args['object_id'] ?? null ) ) {
			$term              = get_term( (int) $args['object_id'] );
			$args['object_id'] = $term instanceof WP_Term ? $term->name : $args['object_id'];
		}
		$before = self::before( $row, $args );
		$after  = self::after( $args, $before );
		$added  = [];
		if ( 'code' !== $row['group'] ) {
			$found = Markup::added( $after, $before );
			foreach ( [
				__( 'Link', 'barrio-suite' )          => $found['links'],
				__( 'Contains code', 'barrio-suite' ) => $found['code'],
			] as $label => $values ) {
				foreach ( $values as $value ) {
					$added[] = [
						'label' => $label,
						'value' => $value,
						'whole' => true,
					];
				}
			}
		} elseif ( is_string( $after['content'] ?? null ) ) {
			// Un file del tema: plain() toglierebbe i tag PHP e l'HTML.
			$added[] = [
				'label' => __( 'Code', 'barrio-suite' ),
				'value' => 'PUT' === ( $row['method'] ?? '' ) && is_string( $before['content'] ?? null ) ? self::compare( $before['content'], $after['content'] ) : trim( $after['content'] ),
				'whole' => true,
				'code'  => true,
			];
			$args    = array_diff_key( $args, array_flip( [ 'content', 'replace' ] ) );
		}
		$lines = array_map(
			// Un indirizzo intero, anche lungo.
			static fn( array $line ): array => $line + ( self::address( $line['value'] ) ? [ 'whole' => true ] : [] ),
			self::walk( array_diff_key( $args, array_flip( self::SKIP ) ), '', $typed, '', $before )
		);
		$lines     = [ ...$lines, ...$added ];
		$published = 'type' === $typed && 'publish' === get_post_status( (int) ( $args['id'] ?? 0 ) );
		// Un file da un indirizzo (live url) aspetta la Conferma per la richiesta che fa, non perché si vede sul sito.
		if ( $published || ( 'url' !== ( $row['live'] ?? null ) && Abilities::live( $row, $args ) ) ) {
			array_unshift(
				$lines,
				$published ? self::online() : [
					'label' => __( 'On the site', 'barrio-suite' ),
					'value' => __( 'At once', 'barrio-suite' ),
				]
			);
		}
		return $lines;
	}

	/**
	 * Se la chiamata aggiunge codice che WordPress lascerebbe a chi scrive: agli altri lo toglie lui.
	 *
	 * @param Row                  $row
	 * @param array<string, mixed> $args
	 */
	public static function has_code( array $row, array $args ): bool {
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			return false;
		}
		$before = self::before( $row, $args );
		return (bool) Markup::added( self::after( $args, $before ), $before )['code'];
	}

	/**
	 * Com'è adesso ciò che la chiamata cambia, tutto in array (la REST dà anche oggetti, come i18n): niente per ciò che si
	 * crea, un POST senza id.
	 *
	 * @param Row                  $row
	 * @param array<string, mixed> $args
	 */
	private static function before( array $row, array $args ): mixed {
		$typed  = $row['typed'] ?? '';
		$before = ( str_contains( $row['route'] ?? '', '(?P<' ) || 'PUT' === ( $row['method'] ?? '' ) ) && ( '' === $typed || is_string( $args[ $typed ] ?? null ) )
			? Abilities::current( Abilities::target( $row, $args ) )
			: null;
		return is_wp_error( $before ) ? null : json_decode( (string) wp_json_encode( $before ), true );
	}

	/**
	 * Gli argomenti con il testo intero che esce da replace, come content: un tag può nascere da due pezzi.
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>
	 */
	private static function after( array $args, mixed $before ): array {
		$text = is_array( $before ) ? $before['content']['raw'] ?? $before['content'] ?? null : null;
		if ( ! is_array( $args['replace'] ?? null ) || ! is_string( $text ) ) {
			return $args;
		}
		foreach ( $args['replace'] as $pair ) {
			if ( is_string( $pair['old'] ?? null ) && is_string( $pair['new'] ?? null ) ) {
				$text = str_replace( $pair['old'], $pair['new'], $text );
			}
		}
		return [ 'content' => $text ] + array_diff_key( $args, [ 'replace' => true ] );
	}

	/** @return Line */
	private static function online(): array {
		return [
			'label' => __( 'On the site', 'barrio-suite' ),
			'value' => __( 'At once, the content is already published', 'barrio-suite' ),
		];
	}

	/**
	 * Le righe di Annulla le tue modifiche (Chat): le modifiche dalla più recente, come si annullano, con la loro data,
	 * e sotto ognuna se tocca un contenuto ora pubblicato, ciò che torna (back()) e le modifiche venute dopo allo stesso
	 * oggetto, che si perdono, se ce ne sono fuori da questo annullamento. Quelle che non sono dell'utente restano un
	 * numero.
	 *
	 * @param list<int> $ids
	 * @return list<Line>
	 */
	public static function undo( array $ids ): array {
		$changes = array_column( Log::changes( $ids ), null, 'id' );
		$day     = static fn( string $utc ): string => (string) wp_date( 'Y-m-d', (int) strtotime( "{$utc} UTC" ) );
		$lines   = [];
		rsort( $ids );
		foreach ( $ids as $id ) {
			$change = $changes[ $id ] ?? null;
			if ( null === $change ) {
				$lines[] = [
					'label' => "#{$id}",
					'value' => __( 'Not found.', 'barrio-suite' ),
				];
				continue;
			}
			$lost  = array_filter( Log::later( $id ), static fn( array $later ): bool => ! in_array( $later['id'], $ids, true ) );
			$lines = [
				...$lines,
				[
					'label' => Log::date( $change['created_at'] ),
					'value' => $change['change'],
				],
				...( $change['published'] && ! $change['undone'] ? [ self::online() ] : [] ),
				...( $change['undone'] ? [] : self::back( $change ) ),
				...( $lost ? [
					[
						'label' => __( 'Also lost', 'barrio-suite' ),
						// L'ora, con il giorno se non è quello della modifica.
						'value' => implode( '; ', array_map( static fn( array $later ): string => "{$later['change']}, " . ( $day( $later['created_at'] ) === $day( $change['created_at'] ) ? wp_date( (string) get_option( 'time_format' ), (int) strtotime( "{$later['created_at']} UTC" ) ) : Log::date( $later['created_at'] ) ), $lost ) ),
					],
				] : [] ),
			];
		}
		return $lines;
	}

	/**
	 * Ciò che l'annullamento di una modifica rimette, dalle richieste del suo revert e dal tipo di Annulla della sua
	 * funzione (Undo): ciò che si toglie, ciò che torna, i popup e i banner che si accendono o si spengono, o i campi
	 * che cambiano, com'è adesso → come torna, solo quelli diversi. Niente se non si sa dire (un file sostituito, un
	 * file del tema, un template che torna al file del tema, una funzione che non c'è più): resta la riga della modifica.
	 *
	 * @param array{ability: string, object: string, revert: list<array{string, string, array<string, mixed>}>} $change
	 * @return list<Line>
	 */
	private static function back( array $change ): array {
		$row = Abilities::rows()[ explode( '/', $change['ability'], 2 )[1] ?? '' ] ?? null;
		if ( null === $row || 'file' === ( $row['undo'] ?? null ) || ( 'template' === ( $row['undo'] ?? null ) && 'DELETE' === $change['revert'][0][0] ) ) {
			return [];
		}
		$back = static fn( string $name ): array => [
			/* translators: in the confirmation of an undo, for what the undo puts back, such as a content moved to the trash. */
			'label' => __( 'Comes back', 'barrio-suite' ),
			'value' => $name,
		];
		return array_values(
			match ( $row['undo'] ?? 'write' ) {
				'trash', 'delete' => [
					[
						'label' => __( 'Removed', 'barrio-suite' ),
						'value' => $change['object'],
					],
				],
				'restore' => [ $back( $change['object'] ) ],
				'add' => array_map( static fn( array $request ): array => $back( Abilities::name( $request[2] ) ?: $change['object'] ), $change['revert'] ),
				// Un file eliminato torna dalla copia, che ha ancora il suo titolo.
				'copy' => 'DELETE' === ( $row['method'] ?? '' ) ? [ $back( (string) ( Library::data( basename( $change['revert'][0][1] ) )['post']['post_title'] ?? '' ) ?: $change['object'] ) ] : [],
				'toggle' => array_merge(
					...array_map(
						static fn( array $request ): array => array_map(
							static function ( mixed $id ) use ( $request ): array {
								$now = Abilities::current( dirname( $request[1] ) . '/' . (int) $id );
								return [
									'label' => Abilities::name( $now ) ?: '#' . (int) $id,
									'value' => self::text( 'is_enabled', is_array( $now ) && ! empty( $now['is_enabled'] ), '' ) . ' → ' . self::text( 'is_enabled', 'enable' === ( $request[2]['action'] ?? '' ), '' ),
								];
							},
							(array) ( $request[2]['ids'] ?? [] )
						),
						$change['revert']
					)
				),
				default => array_merge(
					...array_map(
						static function ( array $request ) use ( $row ): array {
							$now = Abilities::current( $request[1] );
							return is_wp_error( $now ) ? [] : self::walk( array_diff_key( $request[2], array_flip( self::SKIP ) ), '', $row['typed'] ?? '', '', json_decode( (string) wp_json_encode( $now ), true ), true );
						},
						$change['revert']
					)
				),
			}
		);
	}

	/**
	 * Le righe di un oggetto: una per campo, una per elemento di un elenco di oggetti, quelle di un oggetto dentro con
	 * l'etichetta di chi lo contiene davanti. label è quella di chi lo contiene, within la sua chiave, before lo stesso
	 * oggetto com'è adesso: un campo vuoto ha la sua riga solo se toglie un valore. Con undo, per un annullamento, solo
	 * i campi che cambiano, com'è adesso → come torna, e un elenco senza chiavi intero.
	 *
	 * @param array<mixed> $args
	 * @return list<Line>
	 */
	private static function walk( array $args, string $label, string $typed, string $within = '', mixed $before = null, bool $undo = false ): array {
		$lines = [];
		foreach ( self::ordered( $args ) as $key => $value ) {
			$was  = is_array( $before ) ? $before[ $key ] ?? null : null;
			$key  = (string) $key;
			$name = match ( true ) {
				in_array( $key, self::WRAPPERS, true ) => $label,
				'week' === $within => self::weekday( (int) $key ),
				'' === $label => self::label( $key ),
				default => "{$label} › " . self::label( $key ),
			};
			if ( self::languages( $value ) ) {
				// I testi per lingua: la lingua accanto all'etichetta solo se sono più d'una.
				foreach ( (array) $value as $lang => $text ) {
					$suffix = count( (array) $value ) > 1 ? " ({$lang})" : '';
					foreach ( self::walk( [ $key => $text ], $label, $typed, $within, [ $key => is_array( $was ) ? $was[ $lang ] ?? null : null ], $undo ) as $line ) {
						$lines[] = [ 'label' => $line['label'] . $suffix ] + $line;
					}
				}
			} elseif ( 'replace' === $key ) {
				foreach ( (array) $value as $pair ) {
					$lines[] = [
						'label' => $name,
						'value' => self::pair( (array) $pair ),
					];
				}
			} elseif ( self::nested( $value ) ) {
				$lines = [ ...$lines, ...self::walk( (array) $value, $name, $typed, $key, $was, $undo ) ];
			} elseif ( $undo && 'exceptions' === $key ) {
				$lines = [ ...$lines, ...self::days( $was, $value, $typed ) ];
			} elseif ( is_array( $value ) && array_filter( $value, [ self::class, 'nested' ] ) && self::keyed( $was ) ) {
				$lines = [ ...$lines, ...self::diff( $value, $was, $name, $typed, $undo ) ];
			} elseif ( ! $undo && is_array( $value ) && array_filter( $value, [ self::class, 'nested' ] ) ) {
				foreach ( $value as $item ) {
					$lines[] = [
						'label' => $name,
						'value' => self::text( $key, $item, $typed ),
					];
				}
			} else {
				// I giorni della settimana sono orari: vuoti, chiuso.
				$key  = 'week' === $within ? 'hours' : $key;
				$text = self::text( $key, $value, $typed );
				$then = self::text( $key, $was, $typed );
				$raw  = [ is_array( $was ) ? $was['raw'] ?? null : $was, is_array( $value ) ? $value['raw'] ?? null : $value ];
				if ( is_string( $raw[0] ) && is_string( $raw[1] ) && $raw[0] !== $raw[1] && self::strip( $raw[0] ) === self::strip( $raw[1] ) ) {
					$lines[] = [
						'label' => $name,
						'value' => self::markup( $raw[0], $raw[1] ),
					];
				} elseif ( $undo ? $then !== $text : ( self::NONE !== $text || self::NONE !== $then ) ) {
					$lines[] = [
						'label' => $name,
						'value' => $undo ? "{$then} → {$text}" : $text,
					];
				}
			}
		}
		return $lines;
	}

	/**
	 * I giorni speciali com'è adesso → come tornano, giorno per giorno: un annullamento divide o unisce gli intervalli,
	 * e conta ciò che cambia in ogni giorno. I giorni di fila con lo stesso cambio in una riga.
	 *
	 * @return list<Line>
	 */
	private static function days( mixed $now, mixed $after, string $typed ): array {
		$now   = self::dates( $now, $typed );
		$after = self::dates( $after, $typed );
		$week  = __( 'Weekly hours', 'barrio-suite' );
		$days  = array_keys( $now + $after );
		$runs  = [];
		sort( $days );
		foreach ( $days as $day ) {
			if ( ( $now[ $day ] ?? null ) === ( $after[ $day ] ?? null ) ) {
				continue;
			}
			$value = ( $now[ $day ] ?? $week ) . ' → ' . ( $after[ $day ] ?? $week );
			$last  = count( $runs ) - 1;
			if ( $runs && $value === $runs[ $last ][2] && gmdate( 'Y-m-d', (int) strtotime( "{$runs[ $last ][1]} +1 day" ) ) === $day ) {
				$runs[ $last ][1] = $day;
			} else {
				$runs[] = [ $day, $day, $value ];
			}
		}
		return array_values(
			array_map(
				static fn( array $run ): array => [
					'label' => self::date( $run[0] ) . ( $run[0] === $run[1] ? '' : ' – ' . self::date( $run[1] ) ),
					'value' => $run[2],
				],
				$runs
			)
		);
	}

	/** @return array<string, string> Per giorno (Y-m-d), gli orari dei giorni speciali, con la nota. */
	private static function dates( mixed $exceptions, string $typed ): array {
		$days = [];
		foreach ( is_array( $exceptions ) ? $exceptions : [] as $exception ) {
			$exception = (array) $exception;
			$note      = self::text( 'note', $exception['note'] ?? null, $typed );
			$text      = self::text( 'hours', $exception['hours'] ?? [], $typed ) . ( self::NONE === $note ? '' : " ({$note})" );
			$from      = (string) ( $exception['from'] ?? '' );
			$to        = (string) ( $exception['to'] ?? $from );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
				continue;
			}
			for ( $day = $from; $day <= $to; $day = gmdate( 'Y-m-d', (int) strtotime( "{$day} +1 day" ) ) ) {
				$days[ $day ] = $text;
			}
		}
		return $days;
	}

	/**
	 * Un elenco che il record ha già, per chiave, come i campi di un gruppo ACF: solo gli elementi che si aggiungono, si
	 * tolgono o cambiano, con il loro nome, e di quelli che restano le sole impostazioni cambiate. Il modello rimanda
	 * anche le altre, o solo la chiave.
	 *
	 * @param array<mixed>               $items
	 * @param list<array<string, mixed>> $was
	 * @return list<Line>
	 */
	private static function diff( array $items, array $was, string $label, string $typed, bool $undo ): array {
		$old   = array_column( $was, null, 'key' );
		$lines = [];
		foreach ( $items as $item ) {
			$item = (array) $item;
			$key  = is_string( $item['key'] ?? null ) ? $item['key'] : '';
			$then = $old[ $key ] ?? null;
			unset( $old[ $key ] );
			if ( null !== $then ) {
				// Un null resta com'è, come per ACF.
				// phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- ACF salva 0 o false, 1 o true.
				$changed = array_filter( $item, static fn( mixed $value, int|string $name ): bool => 'key' !== $name && null !== $value && ( $then[ $name ] ?? null ) != $value, ARRAY_FILTER_USE_BOTH );
				$lines   = [ ...$lines, ...self::walk( $changed, "{$label} › " . self::title( $then ), $typed, '', $then, $undo ) ];
				continue;
			}
			$new     = self::ordered( array_diff_key( $item, array_flip( [ 'key', 'label', 'name' ] ) ) );
			$lines[] = [
				'label' => "{$label} › " . self::title( $item ),
				/* translators: in a confirmation, for an item of a list, like a field of a field group, that the change adds. */
				'value' => implode( '; ', [ __( 'Added', 'barrio-suite' ), ...array_map( static fn( mixed $value, int|string $name ): string => self::label( (string) $name ) . ': ' . self::text( (string) $name, $value, $typed ), $new, array_keys( $new ) ) ] ),
			];
		}
		foreach ( $old as $item ) {
			$lines[] = [
				'label' => "{$label} › " . self::title( $item ),
				/* translators: in a confirmation, for an item of a list, like a field of a field group, that the change removes. */
				'value' => __( 'Removed', 'barrio-suite' ),
			];
		}
		return $lines;
	}

	/**
	 * Un elenco di oggetti, ognuno con la sua chiave.
	 *
	 * @phpstan-assert-if-true list<array<string, mixed>> $value
	 */
	private static function keyed( mixed $value ): bool {
		return is_array( $value ) && $value && array_is_list( $value ) && count( array_filter( array_column( $value, 'key' ), 'is_string' ) ) === count( $value );
	}

	/**
	 * Il nome di un elemento: l'etichetta con il nome, come un campo di ACF, o la chiave.
	 *
	 * @param array<mixed> $item
	 */
	private static function title( array $item ): string {
		$label = is_string( $item['label'] ?? null ) ? $item['label'] : '';
		$name  = is_string( $item['name'] ?? null ) && '' !== $item['name'] ? $item['name'] : (string) ( is_string( $item['key'] ?? null ) ? $item['key'] : '' );
		return match ( true ) {
			'' === $label => $name,
			'' === $name => $label,
			default => "{$label} ({$name})",
		};
	}

	private static function text( string $key, mixed $value, string $typed ): string {
		if ( is_array( $value ) ) {
			$fields = self::ordered( $value );
			// Un giorno solo, come nell'admin, dove A resta vuoto.
			if ( isset( $fields['from'], $fields['to'] ) && $fields['from'] === $fields['to'] ) {
				unset( $fields['to'] );
			}
			return match ( true ) {
				[] === $value => 'hours' === $key ? __( 'Closed', 'barrio-suite' ) : self::NONE,
				isset( $value['raw'] ) => self::text( $key, $value['raw'], $typed ),
				self::range( $value ) => "{$value['open']}–{$value['close']}",
				array_is_list( $value ) => implode( ', ', array_map( static fn( mixed $item ): string => self::text( $key, $item, $typed ), $value ) ),
				self::languages( $value ) => implode(
					', ',
					array_map( static fn( mixed $text, int|string $lang ): string => self::text( $key, $text, $typed ) . ( count( $value ) > 1 ? " ({$lang})" : '' ), $value, array_keys( $value ) )
				),
				1 === count( $fields ) => self::text( (string) key( $fields ), current( $fields ), $typed ),
				default => implode(
					'; ',
					array_map( static fn( mixed $item, int|string $name ): string => self::label( (string) $name ) . ': ' . self::text( (string) $name, $item, $typed ), $fields, array_keys( $fields ) )
				),
			};
		}
		if ( null === $value || '' === $value ) {
			return self::NONE;
		}
		if ( is_bool( $value ) ) {
			return match ( true ) {
				'is_enabled' === $key => $value ? __( 'On', 'barrio-suite' ) : __( 'Off', 'barrio-suite' ),
				default => $value ? __( 'Yes', 'barrio-suite' ) : __( 'No', 'barrio-suite' ),
			};
		}
		if ( is_int( $value ) ) {
			return match ( true ) {
				'code' === $key => self::codes()[ $value ] ?? (string) $value,
				0 === $value && self::id( $key ) => self::NONE,
				default => self::name( $key, $value, $typed ) ?? (string) $value,
			};
		}
		if ( ! is_string( $value ) ) {
			return is_scalar( $value ) ? (string) $value : '';
		}
		$status = 'status' === $key ? get_post_status_object( $value ) : null;
		return $status ? (string) $status->label : self::date( $value ) ?? ( self::address( $value ) ? $value : self::plain( $value ) );
	}

	/**
	 * Gli oggetti dentro un oggetto, da mostrare campo per campo: non un testo ({raw}), un orario ({open, close}) o i
	 * testi per lingua.
	 */
	private static function nested( mixed $value ): bool {
		return is_array( $value ) && $value && ! array_is_list( $value ) && ! isset( $value['raw'] ) && ! self::range( $value ) && ! self::languages( $value );
	}

	/** @param array<mixed> $value */
	private static function range( array $value ): bool {
		return 2 === count( $value ) && isset( $value['open'], $value['close'] ) && is_string( $value['open'] ) && is_string( $value['close'] );
	}

	// I testi per lingua, come i18n di popup e banner o la nota di un giorno speciale: chiavi di lingua, almeno una
	// del sito.
	private static function languages( mixed $value ): bool {
		if ( ! is_array( $value ) || ! $value || array_is_list( $value ) ) {
			return false;
		}
		foreach ( array_keys( $value ) as $key ) {
			if ( ! is_string( $key ) || ! preg_match( '/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/', $key ) ) {
				return false;
			}
		}
		return (bool) array_intersect( array_keys( $value ), I18n::languages() );
	}

	/**
	 * Nell'ordine di labels(), poi le altre chiavi come sono arrivate: il modello le manda in un ordine qualsiasi. I
	 * giorni della settimana dal lunedì.
	 *
	 * @param array<mixed> $value
	 * @return array<mixed>
	 */
	private static function ordered( array $value ): array {
		$order = array_flip( array_keys( self::labels() ) );
		$place = static fn( int|string $key ): int => $order[ $key ] ?? ( is_int( $key ) ? count( $order ) + $key : PHP_INT_MAX );
		uksort( $value, static fn( int|string $a, int|string $b ): int => $place( $a ) <=> $place( $b ) );
		return $value;
	}

	private static function label( string $key ): string {
		$taxonomy = get_taxonomy( Abilities::taxonomies()[ $key ] ?? '' );
		return self::labels()[ $key ] ?? ( $taxonomy ? (string) $taxonomy->labels->name : ucfirst( trim( str_replace( [ '_', '-' ], ' ', $key ) ) ) );
	}

	/**
	 * Le etichette delle chiavi più comuni, nell'ordine in cui si mostrano, con quelle che raccolgono altri campi
	 * (WRAPPERS) per il loro posto.
	 *
	 * @return array<string, string>
	 */
	private static function labels(): array {
		return [
			'title'                   => __( 'Title', 'barrio-suite' ),
			'i18n'                    => __( 'Translations', 'barrio-suite' ),
			'name'                    => __( 'Name', 'barrio-suite' ),
			'legal_name'              => __( 'Company name', 'barrio-suite' ),
			'text'                    => __( 'Text', 'barrio-suite' ),
			'content'                 => __( 'Text', 'barrio-suite' ),
			'context'                 => __( 'Context', 'barrio-suite' ),
			'replace'                 => __( 'Change in the text', 'barrio-suite' ),
			'excerpt'                 => __( 'Excerpt', 'barrio-suite' ),
			'button_label'            => __( 'Button text', 'barrio-suite' ),
			'link_url'                => __( 'Link', 'barrio-suite' ),
			'url'                     => __( 'Link', 'barrio-suite' ),
			'new_tab'                 => __( 'Open the link in a new tab', 'barrio-suite' ),
			'slug'                    => __( 'Slug', 'barrio-suite' ),
			'status'                  => __( 'Status', 'barrio-suite' ),
			'is_enabled'              => __( 'Status', 'barrio-suite' ),
			'starts_at'               => __( 'Start', 'barrio-suite' ),
			'ends_at'                 => __( 'End', 'barrio-suite' ),
			'image_id'                => __( 'Image', 'barrio-suite' ),
			'featured_media'          => __( 'Featured image', 'barrio-suite' ),
			'alt_text'                => __( 'Alt text', 'barrio-suite' ),
			'caption'                 => __( 'Caption', 'barrio-suite' ),
			'description'             => __( 'Description', 'barrio-suite' ),
			'post'                    => __( 'Attached to', 'barrio-suite' ),
			'settings'                => __( 'Settings', 'barrio-suite' ),
			'styles'                  => __( 'Styles', 'barrio-suite' ),
			'css'                     => __( 'Additional CSS', 'barrio-suite' ),
			'days'                    => __( 'Back after (days)', 'barrio-suite' ),
			'parent'                  => __( 'Parent', 'barrio-suite' ),
			'menus'                   => __( 'Menu', 'barrio-suite' ),
			'object_id'               => __( 'Content', 'barrio-suite' ),
			'menu_order'              => __( 'Order', 'barrio-suite' ),
			'source'                  => __( 'From', 'barrio-suite' ),
			'target'                  => __( 'To', 'barrio-suite' ),
			'code'                    => __( 'Type', 'barrio-suite' ),
			'week'                    => __( 'Week', 'barrio-suite' ),
			'exceptions'              => __( 'Special day', 'barrio-suite' ),
			'from'                    => __( 'From', 'barrio-suite' ),
			'to'                      => __( 'To', 'barrio-suite' ),
			'hours'                   => __( 'Opening hours', 'barrio-suite' ),
			'note'                    => __( 'Note', 'barrio-suite' ),
			'_barrio_seo_title'       => __( 'SEO title', 'barrio-suite' ),
			'_barrio_seo_description' => __( 'Meta description', 'barrio-suite' ),
			'_barrio_seo_keywords'    => __( 'Focus keywords', 'barrio-suite' ),
			'_barrio_seo_image'       => __( 'Social image', 'barrio-suite' ),
			'_barrio_seo_index'       => __( 'Show in search results', 'barrio-suite' ),
			'_barrio_seo_follow'      => __( 'Follow the links', 'barrio-suite' ),
			'vat_id'                  => __( 'VAT number', 'barrio-suite' ),
			'tax_code'                => __( 'Tax code', 'barrio-suite' ),
			'registration_number'     => __( 'REA number', 'barrio-suite' ),
			'share_capital'           => __( 'Share capital', 'barrio-suite' ),
			'invoice_code'            => __( 'SDI code', 'barrio-suite' ),
			'phone'                   => __( 'Phone', 'barrio-suite' ),
			'mobile'                  => __( 'Mobile', 'barrio-suite' ),
			'email'                   => __( 'Email', 'barrio-suite' ),
			'certified_email'         => __( 'Certified email', 'barrio-suite' ),
			'privacy_email'           => __( 'Privacy email', 'barrio-suite' ),
			'address'                 => __( 'Registered office', 'barrio-suite' ),
			'offices'                 => __( 'Operating offices', 'barrio-suite' ),
			'street'                  => __( 'Street and number', 'barrio-suite' ),
			'postal_code'             => __( 'Postal code', 'barrio-suite' ),
			'locality'                => __( 'City', 'barrio-suite' ),
			'region'                  => __( 'Province or region', 'barrio-suite' ),
			'country'                 => __( 'Country', 'barrio-suite' ),
			'maps_url'                => __( 'Map', 'barrio-suite' ),
			'phones'                  => __( 'Phones', 'barrio-suite' ),
			'emails'                  => __( 'Emails', 'barrio-suite' ),
			'profiles'                => __( 'Profiles', 'barrio-suite' ),
			'fields'                  => __( 'Fields', 'barrio-suite' ),
			'label'                   => __( 'Label', 'barrio-suite' ),
			'type'                    => __( 'Type', 'barrio-suite' ),
			'required'                => __( 'Required', 'barrio-suite' ),
			'sub_fields'              => __( 'Subfields', 'barrio-suite' ),
			'value'                   => __( 'Value', 'barrio-suite' ),
			'lang'                    => __( 'Language', 'barrio-suite' ),
		];
	}

	/** @return array<int, string> I codici dei redirect, come nella loro scheda. */
	private static function codes(): array {
		return [
			301 => __( '301 Moved permanently', 'barrio-suite' ),
			302 => __( '302 Found', 'barrio-suite' ),
			307 => __( '307 Temporary redirect', 'barrio-suite' ),
			308 => __( '308 Permanent redirect', 'barrio-suite' ),
			410 => __( '410 Content deleted', 'barrio-suite' ),
		];
	}

	private static function id( string $key ): bool {
		return 'menus' === $key || isset( Abilities::taxonomies()[ $key ] ) || in_array( $key, self::POSTS, true );
	}

	// Il nome di ciò che ha quell'id, se chi scrive può vederlo; senza, resta il numero.
	private static function name( string $key, int $id, string $typed ): ?string {
		if ( ! self::id( $key ) ) {
			return null;
		}
		if ( 'menus' === $key || isset( Abilities::taxonomies()[ $key ] ) || 'taxonomy' === $typed ) {
			$term = get_term( $id );
			return $term instanceof WP_Term ? $term->name : null;
		}
		$post  = get_post( $id );
		$title = 'nav_menu_item' === $post?->post_type ? (string) ( wp_setup_nav_menu_item( $post )->title ?? '' ) : (string) $post?->post_title;
		return '' !== $title && current_user_can( 'read_post', $id ) ? $title : null;
	}

	// Il nome del giorno (ISO, 1 è lunedì) come etichetta, con la maiuscola che in italiano non ha.
	private static function weekday( int $day ): string {
		global $wp_locale;
		$name = $wp_locale->get_weekday( $day % 7 );
		return mb_strtoupper( mb_substr( $name, 0, 1 ) ) . mb_substr( $name, 1 );
	}

	// Una data o una data con l'ora, come le scrivono gli strumenti, in parole e con il giorno della settimana.
	private static function date( string $value ): ?string {
		$date = preg_match( '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2})?)?$/', $value ) ? date_create_immutable( $value, wp_timezone() ) : false;
		/* translators: a date with its weekday, in the format of https://www.php.net/manual/datetime.format.php */
		$format = __( 'l, F j, Y', 'barrio-suite' ) . ( strlen( $value ) > 10 ? ' ' . get_option( 'time_format' ) : '' );
		return $date ? (string) wp_date( $format, $date->getTimestamp() ) : null;
	}

	private static function address( string $value ): bool {
		return 1 === preg_match( '#^https?://\S+$#i', $value );
	}

	// Un testo, anche in blocchi, come testo semplice su una riga, con le immagini e il loro testo alternativo.
	private static function strip( string $text ): string {
		$text = (string) preg_replace_callback(
			'/<img\b[^>]*>/i',
			static fn( array $img ): string => ' [' . __( 'Image', 'barrio-suite' ) . ( preg_match( '/\salt="([^"]+)"/i', $img[0], $alt ) ? ": {$alt[1]}" : '' ) . '] ',
			$text
		);
		$text = html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $text ), true ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	private static function plain( string $text ): string {
		return self::cut( self::strip( $text ) );
	}

	private static function cut( string $text ): string {
		$length = mb_strlen( $text );
		return $length > self::LONG
			/* translators: 1: the beginning of a long text, 2: how many characters the whole text has */
			? sprintf( __( '%1$s… (%2$s characters)', 'barrio-suite' ), rtrim( mb_substr( $text, 0, self::LONG ) ), number_format_i18n( $length ) )
			: $text;
	}

	/** @param array<mixed> $pair Una coppia di replace: old e new. */
	private static function pair( array $pair ): string {
		$raw = [ is_string( $pair['old'] ?? null ) ? $pair['old'] : '', is_string( $pair['new'] ?? null ) ? $pair['new'] : '' ];
		$old = self::strip( $raw[0] );
		$new = self::strip( $raw[1] );
		return match ( true ) {
			$old === $new || ( '' === $new && '' !== trim( $raw[1] ) ) => self::markup( $raw[0], $raw[1] ),
			/* translators: %s: a piece of text that is removed */
			'' === $new => sprintf( __( '"%s" is removed', 'barrio-suite' ), self::cut( $old ) ),
			default => self::changed( $old, $new ),
		};
	}

	private static function changed( string $old, string $now ): string {
		/* translators: 1: a piece of text as it is now, 2: the text that takes its place */
		return sprintf( __( '"%1$s" → "%2$s"', 'barrio-suite' ), self::cut( $old ), self::cut( $now ) );
	}

	// Due testi che si leggono uguali: il pezzo che cambia, com'è scritto, dall'inizio alla fine del suo tag.
	private static function markup( string $old, string $now ): string {
		$start = strspn( $old ^ $now, "\0" );
		$start = (int) strrpos( substr( $old, 0, $start ), '<' );
		$end   = strspn( strrev( substr( $old, $start ) ) ^ strrev( substr( $now, $start ) ), "\0" );
		$tail  = $end ? strpos( substr( $old, -$end ), '>' ) : false;
		$end  -= false === $tail ? 0 : $tail + 1;
		return self::changed( mb_strcut( $old, $start, strlen( $old ) - $end - $start ), mb_strcut( $now, $start, strlen( $now ) - $end - $start ) );
	}

	// Le righe tolte (-) e aggiunte (+) di un file, con due righe attorno.
	private static function compare( string $old, string $now ): string {
		if ( ! class_exists( 'Text_Diff', false ) ) {
			require ABSPATH . 'wp-includes/wp-diff.php';
		}
		$prefix = static fn( string $sign, mixed $lines ): array => array_map( static fn( string $line ): string => "{$sign} {$line}", is_array( $lines ) ? $lines : [] );
		$edits  = ( new Text_Diff( 'auto', [ explode( "\n", $old ), explode( "\n", $now ) ] ) )->getDiff();
		$lines  = [];
		foreach ( $edits as $i => $edit ) {
			if ( $edit instanceof Text_Diff_Op_copy ) {
				$same  = $prefix( ' ', $edit->orig );
				$same  = count( $same ) > 4 ? [ ...( $i ? array_slice( $same, 0, 2 ) : [] ), '…', ...( $i < count( $edits ) - 1 ? array_slice( $same, -2 ) : [] ) ] : $same;
				$lines = [ ...$lines, ...$same ];
			} else {
				$lines = [ ...$lines, ...$prefix( '-', $edit->orig ), ...$prefix( '+', $edit->final ) ];
			}
		}
		return rtrim( implode( "\n", $lines ) ) ?: self::NONE;
	}
}
