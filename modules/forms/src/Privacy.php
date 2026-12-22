<?php

namespace BarrioSuite\Forms;

use BarrioSuite\Forms\Model\Entry;
use BarrioSuite\Forms\Repository\EntryRepository;
use BarrioSuite\Forms\Repository\FormRepository;
use BarrioSuite\Forms\Submission\FileStore;

/**
 * Strumenti Privacy di WordPress (Strumenti → Esporta / Cancella i dati personali) e retention.
 * Una registrazione appartiene a un indirizzo se lo contiene in un campo email. L'utente collegato
 * non basta: un admin può compilare un form per conto di qualcun altro.
 *
 * @phpstan-type Settings array{retention_days: int}
 */
final class Privacy {

	public const CRON = 'barrio_forms_retention';
	// Transient con l'ultimo errore della retention (Admin::notices()).
	public const ERROR     = 'barrio_forms_retention_error';
	private const OPTION   = 'barrio_forms_privacy';
	private const DEFAULTS = [ 'retention_days' => 0 ];
	// Registrazioni per pagina: WordPress chiede esportazione e cancellazione una pagina alla volta.
	private const BATCH = 50;

	/**
	 * @param mixed $exporters array<string, mixed>
	 * @return mixed array<string, mixed>
	 */
	public static function exporters( mixed $exporters ): mixed {
		if ( ! is_array( $exporters ) ) {
			return $exporters;
		}
		$exporters['barrio-forms'] = [
			'exporter_friendly_name' => __( 'Form entries', 'barrio-suite' ),
			'callback'               => [ self::class, 'export' ],
		];
		return $exporters;
	}

	/**
	 * @param mixed $erasers array<string, mixed>
	 * @return mixed array<string, mixed>
	 */
	public static function erasers( mixed $erasers ): mixed {
		if ( ! is_array( $erasers ) ) {
			return $erasers;
		}
		$erasers['barrio-forms'] = [
			'eraser_friendly_name' => __( 'Form entries', 'barrio-suite' ),
			'callback'             => [ self::class, 'erase' ],
		];
		return $erasers;
	}

	/**
	 * I campi compilati, con etichette e scelte nella lingua in cui la persona ha letto il form.
	 * ponytail: dei file solo il nome (WordPress non ha un modo per allegarli all'esportazione); il file si scarica dal dettaglio della registrazione.
	 *
	 * @return array{data: list<array{group_id: string, group_label: string, group_description: string, item_id: string, data: list<array{name: string, value: string}>}>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$entries = EntryRepository::by_email( $email, self::BATCH, ( max( 1, $page ) - 1 ) * self::BATCH );
		$forms   = [];
		$data    = [];
		foreach ( $entries as $entry ) {
			$form = $forms[ $entry->form_id ] ??= FormRepository::get( $entry->form_id );
			if ( null === $form ) {
				continue;
			}
			$tags    = MergeTags::of( $entry, $form );
			$details = [
				[
					'name'  => __( 'Form', 'barrio-suite' ),
					'value' => $form->title,
				],
				[
					'name'  => __( 'Date', 'barrio-suite' ),
					'value' => $tags->text( '{{entry_date}}' ),
				],
				[
					'name'  => __( 'Page', 'barrio-suite' ),
					'value' => (string) $entry->source_url,
				],
				...array_map(
					static fn( array $field ): array => [
						'name'  => $field['label'],
						'value' => $field['value'],
					],
					array_values( $tags->fields )
				),
			];
			$data[]  = [
				'group_id'          => 'barrio-forms',
				'group_label'       => __( 'Form entries', 'barrio-suite' ),
				'group_description' => __( 'What you sent with the forms of this site.', 'barrio-suite' ),
				'item_id'           => "barrio-entry-{$entry->id}",
				'data'              => array_values( array_filter( $details, static fn( array $detail ): bool => '' !== $detail['value'] ) ),
			];
		}
		return [
			'data' => $data,
			'done' => count( $entries ) < self::BATCH,
		];
	}

	/**
	 * Elimina le registrazioni intere, con i file. WordPress passa anche il numero di pagina, che
	 * qui non serve: si cancella sempre la prima, perché le precedenti non ci sono più. Se una registrazione non si
	 * elimina la pagina non si svuota mai: allora le altre si cancellano tutte in questa richiesta.
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase( string $email ): array {
		$errors  = [];
		$removed = false;
		do {
			$ids     = array_map( static fn( Entry $entry ): int => (int) $entry->id, EntryRepository::by_email( $email, self::BATCH, count( $errors ) ) );
			$failed  = $ids ? EntryRepository::delete( ...$ids ) : [];
			$removed = $removed || count( $ids ) > count( $failed );
			$errors += $failed;
			$more    = count( $ids ) === self::BATCH;
		} while ( $more && $errors );
		return [
			'items_removed'  => $removed,
			'items_retained' => (bool) $errors,
			/* translators: %s: error, for example a file that could not be deleted. */
			'messages'       => $errors ? [ sprintf( __( 'Some form entries could not be erased: %s', 'barrio-suite' ), reset( $errors ) ) ] : [],
			'done'           => ! $more,
		];
	}

	// Su init, come WordPress per i suoi eventi: arriva anche agli altri siti di un multisite.
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time(), 'daily', self::CRON );
		}
	}

	// Ogni giorno, con WP-Cron. Senza retention (0 giorni) non elimina registrazioni. $after: da dove riprendere un
	// giro che non è finito in tempo.
	public static function purge( int|string $after = 0 ): void {
		// do_action() senza argomenti passa ''.
		$after = (int) $after;
		if ( 0 === $after ) {
			FileStore::sweep();
		}
		$days = self::settings()['retention_days'];
		if ( $days < 1 ) {
			return;
		}
		$before   = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$deadline = microtime( true ) + 20;
		$clean    = 0 === $after;
		do {
			$ids    = EntryRepository::older_than( $before, $after, 200 );
			$errors = $ids ? EntryRepository::delete( ...$ids ) : [];
			$after  = end( $ids ) ?: $after;
			if ( $errors ) {
				$clean = false;
				set_transient( self::ERROR, reset( $errors ), WEEK_IN_SECONDS );
			}
			$more = 200 === count( $ids );
			// Un arretrato grande, per esempio la prima volta, non deve superare il tempo massimo di
			// PHP: il resto con un altro giro di WP-Cron, alla prossima richiesta.
			if ( $more && microtime( true ) > $deadline ) {
				wp_schedule_single_event( time(), self::CRON, [ $after ] );
				return;
			}
		} while ( $more );
		if ( $clean ) {
			delete_transient( self::ERROR );
		}
	}

	/** @return array<string, mixed> JSON Schema delle impostazioni. */
	public static function schema(): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => [
				// 0 = si conservano finché qualcuno non le elimina.
				'retention_days' => [
					'type'    => 'integer',
					'minimum' => 0,
					'maximum' => 3650,
				],
			],
		];
	}

	/** @return Settings */
	public static function settings(): array {
		/** @var Settings */
		return array_intersect_key( (array) get_option( self::OPTION, [] ), self::DEFAULTS ) + self::DEFAULTS;
	}

	/** @param array<string, mixed> $settings Già validate con schema(); quelle assenti restano come sono. */
	public static function save_settings( array $settings ): void {
		update_option( self::OPTION, array_intersect_key( $settings, self::DEFAULTS ) + self::settings(), false );
	}
}
