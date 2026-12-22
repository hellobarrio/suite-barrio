<?php

namespace BarrioSuite\Forms\Submission;

use BarrioSuite\Forms\Conditions;
use BarrioSuite\Forms\FieldTypes;
use BarrioSuite\Forms\Model\Entry;
use BarrioSuite\Forms\Model\Form;
use BarrioSuite\Forms\Model\FormStatus;
use BarrioSuite\Forms\Model\FormVersion;
use BarrioSuite\Forms\Model\NoteLevel;
use BarrioSuite\Forms\Repository\EntryRepository;
use BarrioSuite\Forms\Repository\FormRepository;
use BarrioSuite\I18n;
use BarrioSuite\Visitor;
use Throwable;
use WP_Error;

/**
 * Pipeline di invio, unica per REST e GraphQL. Oltre ai valori per field_key, l'input ha i campi di
 * servizio che il form aggiunge da sé (un frontend headless deve inviarli):
 *
 * - _barrio_lang     lingua in cui il visitatore ha letto il form;
 * - _barrio_version  id della versione mostrata: con la cache di pagina può non essere più la corrente.
 *                    Senza, vale la corrente; con una versione che non vale più l'invio si rifiuta (version());
 * - _barrio_url      pagina di invio;
 * - _barrio_js       "1", impostato dal JavaScript: un bot che invia l'HTML così com'è non lo ha;
 * - _barrio_hp       honeypot: un campo nascosto che solo un bot compila;
 * - _barrio_id       facoltativo, una stringa casuale per compilazione: lo stesso invio ripetuto, perché la risposta
 *                    non è arrivata, non salva una seconda registrazione.
 */
final class Submission {

	// Tentativi per IP; barrio_forms_rate_limit lo cambia (0 lo spegne), per esempio dietro un proxy.
	private const RATE_LIMIT  = 10;
	private const RATE_WINDOW = 10 * MINUTE_IN_SECONDS;
	// Transient: Cloudflare davanti al sito senza che il server ripristini l'IP dei visitatori (Admin::notices()).
	public const PROXY = 'barrio_forms_proxy';

	/**
	 * @param array<string, mixed> $input Valori per field_key e campi di servizio _barrio_*.
	 * @param array<string, mixed> $files Elementi di $_FILES per field_key (vedi FileStore::check()).
	 * @param string|null          $ip    Solo per il limite di invii: non si salva.
	 */
	public static function process( Form $form, array $input, array $files = [], ?string $ip = null ): Entry|WP_Error {
		$filling = self::scalar( $input['_barrio_id'] ?? null );
		$sent    = "barrio_sent_{$form->id}_" . md5( $filling );
		$saved   = '' === $filling ? false : get_transient( $sent );
		$entry   = false === $saved ? null : EntryRepository::get( (int) $saved );
		if ( null !== $entry ) {
			return $entry;
		}

		if ( FormStatus::Active !== $form->status ) {
			return new WP_Error( 'barrio_form_closed', __( 'This form is no longer accepting submissions.', 'barrio-suite' ), [ 'status' => 403 ] );
		}

		$lang    = I18n::resolve( $input['_barrio_lang'] ?? null );
		$version = self::version( $form, (int) self::scalar( $input['_barrio_version'] ?? null ) );
		if ( $version instanceof WP_Error ) {
			return $version;
		}

		$ip   = self::visitor( $ip );
		$spam = apply_filters( 'barrio_forms_spam_check', self::spam( $input, $ip ), $input, $form );
		if ( $spam instanceof WP_Error ) {
			// Anche i respinti: ogni token finto di un captcha costa una chiamata al servizio.
			Visitor::count( 'forms', $ip, self::RATE_WINDOW );
			return $spam;
		}

		$values = [];
		foreach ( $version->fields as $field ) {
			$values[ $field->key ] = FieldTypes::normalize( $field, 'file' === $field->type ? $files[ $field->key ] ?? null : $input[ $field->key ] ?? null );
		}

		// I campi nascosti dalla logica condizionale non sono obbligatori e non si salvano.
		$visible  = Conditions::visibility( $version->fields, $values );
		$errors   = [];
		$accepted = [];
		$uploads  = [];
		foreach ( $version->fields as $field ) {
			if ( ! $visible[ $field->key ] || 'page_break' === $field->type ) {
				continue;
			}
			$error = FieldTypes::validate( $field, $values[ $field->key ] );
			if ( null === $error && 'file' === $field->type && $values[ $field->key ] ) {
				$upload = FileStore::check( $files[ $field->key ] ?? null, $field );
				if ( is_string( $upload ) ) {
					$error = $upload;
				} else {
					$uploads[ (int) $field->id ] = $upload;
				}
			}
			if ( null !== $error ) {
				$errors[ $field->key ] = I18n::pick( $field->i18n, $lang )['error_message'] ?? $error;
			} else {
				$accepted[ $field->key ] = $values[ $field->key ];
			}
		}
		if ( $errors ) {
			return new WP_Error(
				'barrio_invalid',
				__( 'Please correct the highlighted fields.', 'barrio-suite' ),
				[
					'status' => 422,
					'fields' => $errors,
				]
			);
		}

		$entry_values = [];
		foreach ( $version->fields as $field ) {
			if ( 'file' !== $field->type && ( $accepted[ $field->key ] ?? [] ) ) {
				$entry_values[ (int) $field->id ] = $accepted[ $field->key ];
			}
		}
		$url = esc_url_raw( self::scalar( $input['_barrio_url'] ?? null ), [ 'http', 'https' ] );

		// La registrazione si salva prima di qualsiasi effetto collaterale; se fallisce, i file appena
		// spostati si eliminano.
		$stored = [];
		try {
			foreach ( $uploads as $field_id => $upload ) {
				$stored[] = [
					'field_id'      => $field_id,
					'stored_path'   => FileStore::store( $upload['tmp_name'] ),
					'original_name' => $upload['original_name'],
					'mime_type'     => $upload['mime_type'],
					'size_bytes'    => $upload['size_bytes'],
				];
			}
			$entry    = new Entry( $form->id, (int) $version->id, $lang, $entry_values, $stored, '' === $url ? null : $url );
			$filtered = apply_filters( 'barrio_forms_entry_data', $entry, $form );
			$entry    = $filtered instanceof Entry ? $filtered : $entry;
			$entry    = EntryRepository::create( $entry );
		} catch ( Throwable $e ) {
			foreach ( $stored as $file ) {
				FileStore::delete( $file['stored_path'] );
			}
			throw $e;
		}

		Visitor::count( 'forms', $ip, self::RATE_WINDOW );
		if ( '' !== $filling ) {
			// Prima di notifiche e integrazioni: sono loro a far scadere la richiesta di chi riprova.
			// ponytail: due richieste insieme passano entrambe, ma form.js ne manda una alla volta; per fermarle serve
			// una colonna UNIQUE.
			set_transient( $sent, $entry->id, HOUR_IN_SECONDS );
		}

		// Notifiche e integrazioni: un loro errore resta nelle note e non fa ripetere l'invio.
		try {
			do_action( 'barrio_forms_after_submission', $entry, $form, $input );
		} catch ( Throwable $e ) {
			EntryRepository::add_note( (int) $entry->id, 'system', NoteLevel::Error, $e->getMessage() );
		}
		return $entry;
	}

	/**
	 * La versione che il visitatore ha letto: è quella che la registrazione deve provare, consenso compreso.
	 * Una versione sostituita vale solo per la settimana di una cache di pagina, così una regola nuova non si
	 * aggira; dopo, o eliminata, l'invio si rifiuta invece di finire su un testo che nessuno ha letto.
	 *
	 * @param int $shown L'id della versione mostrata; 0 se il client non lo manda: la corrente.
	 */
	public static function version( Form $form, int $shown ): FormVersion|WP_Error {
		if ( 0 === $shown || $shown === $form->current->id ) {
			return $form->current;
		}
		return FormRepository::replaced( $shown, $form->id ) ?? new WP_Error( 'barrio_form_outdated', __( 'This form has changed. Please reload the page and try again.', 'barrio-suite' ), [ 'status' => 409 ] );
	}

	/**
	 * L'IP per il limite, null per non averne. Un indirizzo privato o riservato è di un proxy che non ripristina quello
	 * del visitatore: è uguale per tutti, e dieci tentativi di un bot chiuderebbero il form a chiunque. Quelli di
	 * Cloudflare sono pubblici e non si riconoscono: il suo header, che può scrivere anche un bot, serve solo ad avvisare.
	 */
	private static function visitor( ?string $ip ): ?string {
		if ( null === $ip ) {
			return null;
		}
		$address = static fn( string $header ): string => (string) filter_var( sanitize_text_field( wp_unslash( $_SERVER[ $header ] ?? '' ) ), FILTER_VALIDATE_IP );
		$visitor = $address( 'HTTP_CF_CONNECTING_IP' );
		$hidden  = '' !== $visitor && inet_pton( $visitor ) !== inet_pton( $address( 'REMOTE_ADDR' ) ?: '::' );
		if ( (bool) get_transient( self::PROXY ) !== $hidden ) {
			$hidden ? set_transient( self::PROXY, 1, WEEK_IN_SECONDS ) : delete_transient( self::PROXY );
		}
		// Un IPv4 scritto come IPv6 (::ffff:1.2.3.4) per filter_var() è sempre riservato.
		$ip = (string) preg_replace( '/^::ffff:(?=\d+\.)/i', '', $ip );
		return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ?: null;
	}

	/** @param array<string, mixed> $input */
	private static function spam( array $input, ?string $ip ): ?WP_Error {
		if ( '' !== self::scalar( $input['_barrio_hp'] ?? null ) || '1' !== self::scalar( $input['_barrio_js'] ?? null ) ) {
			return new WP_Error( 'barrio_spam', __( 'Your submission could not be accepted.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		if ( Visitor::limited( 'forms', $ip, (int) apply_filters( 'barrio_forms_rate_limit', self::RATE_LIMIT, $ip ) ) ) {
			return new WP_Error( 'barrio_rate_limited', __( 'Too many submissions. Please try again in a few minutes.', 'barrio-suite' ), [ 'status' => 429 ] );
		}
		return null;
	}

	private static function scalar( mixed $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
