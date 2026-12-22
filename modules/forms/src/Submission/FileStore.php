<?php

namespace BarrioSuite\Forms\Submission;

use BarrioSuite\Database\Db;
use BarrioSuite\Folder;
use BarrioSuite\Forms\Model\Field;
use RuntimeException;

/**
 * Cartella protetta dei file inviati con i form (Folder). I file hanno un nome casuale senza estensione,
 * quindi non si eseguono e non si indovinano. Si scaricano solo dall'admin, con le capability.
 */
final class FileStore {

	public static function dir(): string {
		return wp_upload_dir( null, false )['basedir'] . '/barrio-suite/forms';
	}

	/**
	 * @param mixed $upload Un elemento di $_FILES, o un file temporaneo creato dal plugin: tmp_name
	 *                      non deve mai venire dai dati inviati dal client.
	 * @return array{tmp_name: string, original_name: string, mime_type: string, size_bytes: int}|string
	 *         Il file controllato, o il messaggio di errore.
	 */
	public static function check( mixed $upload, Field $field ): array|string {
		$error = is_array( $upload ) ? ( $upload['error'] ?? null ) : null;
		if ( in_array( $error, [ UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ], true ) ) {
			return self::too_large( $field );
		}
		if ( UPLOAD_ERR_OK !== $error || ! is_string( $upload['tmp_name'] ?? null ) || ! is_string( $upload['name'] ?? null ) || ! is_file( $upload['tmp_name'] ) ) {
			return __( 'The file could not be uploaded. Please try again.', 'barrio-suite' );
		}

		$size = (int) filesize( $upload['tmp_name'] );
		if ( 0 === $size ) {
			return __( 'The file is empty.', 'barrio-suite' );
		}
		if ( $size > self::max_size( $field ) ) {
			return self::too_large( $field );
		}

		// WordPress confronta l'estensione con il contenuto del file (finfo) e rifiuta quelle pericolose; per le
		// immagini corregge l'estensione su quella del contenuto.
		$name    = mb_substr( sanitize_file_name( wp_basename( $upload['name'] ) ), -255 );
		$checked = wp_check_filetype_and_ext( $upload['tmp_name'], $name );
		$name    = mb_substr( $checked['proper_filename'] ?: $name, -255 );
		if ( ! $checked['type'] || ! in_array( strtolower( (string) $checked['ext'] ), self::accepted( $field ), true ) ) {
			return sprintf(
				/* translators: %s: allowed file extensions, for example "PDF, DOCX". */
				__( 'This file type is not allowed. Accepted formats: %s.', 'barrio-suite' ),
				strtoupper( implode( ', ', self::extensions( $field ) ) )
			);
		}

		return [
			'tmp_name'      => $upload['tmp_name'],
			'original_name' => $name,
			'mime_type'     => $checked['type'],
			'size_bytes'    => $size,
		];
	}

	// Sposta un file già controllato nella cartella protetta e restituisce lo stored_path.
	public static function store( string $tmp_name ): string {
		Folder::protect( self::dir() );
		$path = gmdate( 'Y/m/' ) . bin2hex( random_bytes( 16 ) );
		$file = self::dir() . '/' . $path;
		Folder::protect( dirname( $file ) );
		// rename() e non move_uploaded_file(): accetta anche i file temporanei (estensione barrio-suite-wpgraphql).
		if ( ! wp_mkdir_p( dirname( $file ) ) || ! rename( $tmp_name, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			throw new RuntimeException( 'Could not store the uploaded file.' );
		}
		return $path;
	}

	public static function delete( string $stored_path ): void {
		$file = self::dir() . '/' . $stored_path;
		wp_delete_file( $file );
		if ( file_exists( $file ) ) {
			throw new RuntimeException( esc_html( "Could not delete {$file}." ) );
		}
	}

	// Ogni giorno: i file senza registrazione, rimasti quando PHP si ferma tra store() e il salvataggio. Quelli di
	// oggi possono essere di un invio in corso.
	public static function sweep(): void {
		global $wpdb;
		$dir = self::dir();
		foreach ( glob( "{$dir}/[0-9][0-9][0-9][0-9]/[0-9][0-9]", GLOB_ONLYDIR | GLOB_NOSORT ) ?: [] as $month ) {
			$files = array_map( static fn( string $file ): string => substr( $file, strlen( $dir ) + 1 ), glob( "{$month}/*", GLOB_NOSORT ) ?: [] );
			foreach ( array_chunk( preg_grep( '#^\d{4}/\d{2}/[0-9a-f]{32}\z#', $files ) ?: [], 500 ) as $paths ) {
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %s per ogni percorso.
				$used = Db::col( $wpdb->prepare( 'SELECT stored_path FROM %i WHERE stored_path IN (' . implode( ', ', array_fill( 0, count( $paths ), '%s' ) ) . ')', Db::table( 'entry_files' ), ...$paths ) );
				foreach ( array_diff( $paths, $used ) as $path ) {
					if ( (int) filemtime( "{$dir}/{$path}" ) < time() - DAY_IN_SECONDS ) {
						wp_delete_file( "{$dir}/{$path}" );
					}
				}
			}
		}
	}

	/** @return list<string> Le estensioni ammesse dal campo e da allowed(). */
	public static function extensions( Field $field ): array {
		return array_values( array_intersect( (array) ( $field->config['extensions'] ?? [] ), self::allowed() ) );
	}

	/** @return list<string> extensions(), poi le altre degli stessi tipi: una foto jpg si può chiamare anche .jpeg. */
	public static function accepted( Field $field ): array {
		$chosen = self::extensions( $field );
		$types  = array_filter( self::types(), static fn( array $extensions ): bool => (bool) array_intersect( $extensions, $chosen ) );
		return array_values( array_unique( array_merge( $chosen, ...$types ) ) );
	}

	/** @return list<string> Quelle che WordPress ammette, senza archivi e codice: un archivio può contenere script. */
	public static function allowed(): array {
		return array_merge( ...self::types() );
	}

	/** @return list<list<string>> Le estensioni di allowed(), insieme quelle dello stesso tipo di file. */
	private static function types(): array {
		$refused = array_merge( wp_get_ext_types()['archive'], wp_get_ext_types()['code'] );
		$types   = array_map( static fn( string $extensions ): array => explode( '|', $extensions ), array_keys( get_allowed_mime_types() ) );
		return array_values( array_filter( $types, static fn( array $extensions ): bool => ! array_intersect( $extensions, $refused ) ) );
	}

	// In byte: il limite del campo, se c'è, entro quello del server.
	public static function max_size( Field $field ): int {
		$limit = isset( $field->config['max_size_mb'] ) ? (int) ( (float) $field->config['max_size_mb'] * MB_IN_BYTES ) : PHP_INT_MAX;
		return min( $limit, wp_max_upload_size() );
	}

	private static function too_large( Field $field ): string {
		/* translators: %s: maximum size, for example "5 MB". */
		return sprintf( __( 'The file is too large. Maximum size: %s.', 'barrio-suite' ), size_format( self::max_size( $field ) ) );
	}
}
