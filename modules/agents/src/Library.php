<?php

namespace BarrioSuite\Agents;

use BarrioSuite\Database\Db;
use BarrioSuite\Folder;
use WP_Error;
use WP_Filesystem_Direct;
use WP_REST_Request;
use WP_REST_Response;

/**
 * La libreria media degli Agenti AI: dove è usato un media, e la sostituzione e l'eliminazione, che nei media non
 * hanno cestino. Prima una copia, una cartella con i file del media e i suoi dati, da cui Annulla lo rimette con lo
 * stesso id (restore()). Le copie restano quanto le righe del registro, o fino all'Annulla.
 *
 * @phpstan-type Copy array{post: array<string, mixed>, meta: array<string, list<mixed>>, terms?: array<string, list<int>>, files: list<string>, thumbnails: list<int>}
 */
final class Library {

	public static function dir(): string {
		return wp_upload_dir( null, false )['basedir'] . '/barrio-suite/agents';
	}

	/**
	 * Dove è usato un media, nei contenuti che chi chiede può leggere: l'immagine in evidenza, il testo (il file, una
	 * sua dimensione o la classe wp-image-{id} dei blocchi immagine) e i campi con il suo id, anche in una lista come
	 * le gallerie di ACF.
	 *
	 * @param array<string, mixed> $input
	 * @return list<array<string, mixed>>|WP_Error
	 */
	public static function usage( array $input ): array|WP_Error {
		global $wpdb;
		$id = (int) $input['id'];
		if ( 'attachment' !== get_post_type( $id ) ) {
			return self::missing();
		}
		$files = self::files( $id );
		$class = "wp-image-{$id}";
		// Le dimensioni e il file ridotto hanno il nome dell'originale, più un suffisso.
		$stem  = $files ? '/' . preg_replace( '/\.\w+$/', '', $files[0] ) : $class;
		$where = [];
		foreach ( Db::rows( $wpdb->prepare( "SELECT ID, post_content FROM %i WHERE post_type NOT IN ('revision', 'attachment') AND (post_content LIKE %s OR post_content LIKE %s)", $wpdb->posts, '%' . $wpdb->esc_like( $class ) . '%', '%' . $wpdb->esc_like( $stem ) . '%' ) ) as $row ) {
			$content = (string) $row['post_content'];
			if ( preg_match( "/{$class}(?!\d)/", $content ) || array_filter( $files, static fn( string $file ): bool => str_contains( $content, "/{$file}" ) ) ) {
				$where[ (int) $row['ID'] ][] = 'content';
			}
		}
		// I meta che si vedono come campi, l'immagine in evidenza e quella del SEO.
		foreach ( Db::rows( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM %i WHERE (meta_value = %s OR meta_value LIKE %s) AND (meta_key NOT LIKE %s OR meta_key IN ('_thumbnail_id', '_barrio_seo_image'))", $wpdb->postmeta, (string) $id, '%' . $wpdb->esc_like( "\"{$id}\"" ) . '%', $wpdb->esc_like( '_' ) . '%' ) ) as $row ) {
			$value = maybe_unserialize( (string) $row['meta_value'] );
			if ( (string) $id === $row['meta_value'] || ( is_array( $value ) && in_array( (string) $id, array_map( 'strval', array_filter( $value, 'is_scalar' ) ), true ) ) ) {
				$where[ (int) $row['post_id'] ][] = '_thumbnail_id' === $row['meta_key'] ? 'featured_media' : (string) $row['meta_key'];
			}
		}
		ksort( $where );
		$items = [];
		foreach ( $where as $post_id => $used ) {
			$post = get_post( $post_id );
			if ( $post && ! in_array( $post->post_type, [ 'revision', 'attachment' ], true ) && ! in_array( $post->post_status, [ 'trash', 'auto-draft' ], true ) && current_user_can( 'read_post', $post_id ) ) {
				$items[] = [
					'id'     => $post_id,
					'type'   => $post->post_type,
					'status' => $post->post_status,
					'title'  => $post->post_title,
					'where'  => array_values( array_unique( $used ) ),
				];
			}
		}
		return $items;
	}

	/**
	 * Mette il file di un indirizzo al posto di quello di un media, con lo stesso id. Il file nuovo si carica prima di
	 * togliere i vecchi, così se WordPress lo rifiuta non cambia niente; poi prende il nome e la cartella del vecchio, e
	 * le dimensioni si rifanno. La copia per Annulla l'ha fatta Undo::before().
	 *
	 * @param array<string, mixed> $input
	 */
	public static function replace( array $input ): mixed {
		$id = (int) $input['id'];
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'rest_cannot_create', __( 'You cannot upload files.', 'barrio-suite' ), [ 'status' => rest_authorization_required_code() ] );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$file = self::fetch( (string) $input['url'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$old    = (string) ( wp_get_original_image_path( $id ) ?: get_attached_file( $id ) );
		$new    = [
			'name'     => pathinfo( $old, PATHINFO_FILENAME ) . '.' . pathinfo( $file['name'], PATHINFO_EXTENSION ),
			'tmp_name' => $file['tmp'],
			'error'    => UPLOAD_ERR_OK,
			'size'     => (int) filesize( $file['tmp'] ),
		];
		$upload = wp_handle_sideload( $new, [ 'test_form' => false ] );
		if ( isset( $upload['error'] ) ) {
			wp_delete_file( $file['tmp'] );
			return new WP_Error( 'barrio_agents_replace', $upload['error'], [ 'status' => 400 ] );
		}
		self::delete_files( $id );
		// L'estensione di WordPress, che la corregge se non è quella del contenuto.
		$path = dirname( $old ) . '/' . pathinfo( $old, PATHINFO_FILENAME ) . '.' . pathinfo( $upload['file'], PATHINFO_EXTENSION );
		if ( ! file_exists( $path ) && rename( $upload['file'], $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			$upload['file'] = $path;
		}
		update_attached_file( $id, $upload['file'] );
		wp_update_post(
			[
				'ID'             => $id,
				'post_mime_type' => $upload['type'],
			]
		);
		delete_post_meta( $id, '_wp_attachment_backup_sizes' );
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $upload['file'] ) );
		return Abilities::current( "/wp/v2/media/{$id}" );
	}

	/**
	 * La copia di un media prima di sostituirlo o di eliminarlo (DELETE), per chi può: il nome della sua cartella. Senza
	 * la copia non si scrive niente.
	 */
	public static function copy( int $id, string $method ): string|WP_Error {
		global $wpdb;
		if ( 'attachment' !== get_post_type( $id ) ) {
			return self::missing();
		}
		if ( ! current_user_can( 'DELETE' === $method ? 'delete_post' : 'edit_post', $id ) ) {
			return new WP_Error( 'rest_forbidden', __( 'You cannot change this media file.', 'barrio-suite' ), [ 'status' => rest_authorization_required_code() ] );
		}
		Folder::protect( self::dir() );
		$name   = bin2hex( random_bytes( 16 ) );
		$copy   = self::dir() . "/{$name}";
		$base   = wp_upload_dir( null, false )['basedir'];
		$copied = [];
		foreach ( self::files( $id ) as $file ) {
			// Una dimensione che manca sul disco non torna.
			if ( ! is_file( "{$base}/{$file}" ) ) {
				continue;
			}
			if ( ! wp_mkdir_p( dirname( "{$copy}/files/{$file}" ) ) || ! copy( "{$base}/{$file}", "{$copy}/files/{$file}" ) ) {
				self::forget( $name );
				return self::failed();
			}
			$copied[] = $file;
		}
		// Senza file qui (un media spostato su un altro servizio) la copia non salverebbe niente.
		if ( ! $copied ) {
			self::forget( $name );
			return self::failed();
		}
		$post = (array) get_post( $id );
		unset( $post['filter'] );
		$taxonomies = get_attachment_taxonomies( $id );
		$data       = [
			'post'       => $post,
			// Già letti: rimettendoli non si legge niente con unserialize().
			'meta'       => array_map( static fn( array $values ): array => array_map( 'maybe_unserialize', $values ), (array) get_post_meta( $id ) ),
			'terms'      => array_combine( $taxonomies, array_map( static fn( string $taxonomy ): array => (array) wp_get_object_terms( $id, $taxonomy, [ 'fields' => 'ids' ] ), $taxonomies ) ),
			'files'      => $copied,
			// Eliminare un media toglie l'immagine in evidenza dai contenuti.
			'thumbnails' => array_map( 'intval', Db::col( $wpdb->prepare( "SELECT post_id FROM %i WHERE meta_key = '_thumbnail_id' AND meta_value = %s", $wpdb->postmeta, (string) $id ) ) ),
		];
		if ( ! wp_mkdir_p( $copy ) || ! file_put_contents( "{$copy}/data.json", (string) wp_json_encode( $data ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			self::forget( $name );
			return self::failed();
		}
		return $name;
	}

	/**
	 * Chi può caricare file e modificare il media, o, se è stato eliminato, chi l'aveva caricato o può modificare i
	 * contenuti degli altri. Una copia che non c'è è il 404 di restore().
	 */
	public static function can_restore( WP_REST_Request $request ): bool {
		$data = self::data( (string) $request['copy'] );
		if ( ! $data ) {
			return true;
		}
		$id = (int) $data['post']['ID'];
		return current_user_can( 'upload_files' ) && ( 'attachment' === get_post_type( $id )
			? current_user_can( 'edit_post', $id )
			: get_current_user_id() === (int) $data['post']['post_author'] || current_user_can( (string) get_post_type_object( 'attachment' )?->cap->edit_others_posts ) ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- la capability dei media.
	}

	/**
	 * Annulla una sostituzione o un'eliminazione: il media torna dalla copia con lo stesso id, che i contenuti e i campi
	 * citano, con i suoi file, i suoi dati e le immagini in evidenza che aveva. Le modifiche venute dopo al media si
	 * perdono.
	 */
	public static function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$name = (string) $request['copy'];
		$data = self::data( $name );
		if ( ! $data ) {
			return new WP_Error( 'barrio_agents_copy_missing', __( 'The copy of this media file is no longer there.', 'barrio-suite' ), [ 'status' => 404 ] );
		}
		$copy   = self::dir() . "/{$name}";
		$base   = wp_upload_dir( null, false )['basedir'];
		$post   = $data['post'];
		$id     = (int) $post['ID'];
		$exists = 'attachment' === get_post_type( $id );
		$own    = $exists ? self::files( $id ) : [];
		// Un altro media può aver preso il nome rimasto libero: non si sovrascrive.
		if ( array_filter( $data['files'], static fn( string $file ): bool => ! in_array( $file, $own, true ) && file_exists( "{$base}/{$file}" ) ) ) {
			return new WP_Error( 'barrio_agents_restore_taken', __( 'Another file of the media library has taken the name of this one: nothing was put back.', 'barrio-suite' ), [ 'status' => 409 ] );
		}
		if ( $exists ) {
			// I file che hanno preso il suo posto.
			self::delete_files( $id );
		} else {
			$post['import_id'] = $id;
			unset( $post['ID'] );
		}
		foreach ( $data['files'] as $file ) {
			if ( 0 !== validate_file( $file ) || ! wp_mkdir_p( dirname( "{$base}/{$file}" ) ) || ! copy( "{$copy}/files/{$file}", "{$base}/{$file}" ) ) {
				return new WP_Error( 'barrio_agents_restore', __( 'The file could not be put back from its copy.', 'barrio-suite' ), [ 'status' => 500 ] );
			}
		}
		$id = wp_insert_post( wp_slash( $post ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		foreach ( $data['meta'] as $key => $values ) {
			delete_post_meta( $id, $key );
			foreach ( $values as $value ) {
				add_post_meta( $id, $key, wp_slash( $value ) );
			}
		}
		foreach ( $data['terms'] ?? [] as $taxonomy => $terms ) {
			wp_set_object_terms( $id, $terms, $taxonomy );
		}
		foreach ( $data['thumbnails'] as $post_id ) {
			if ( get_post( $post_id ) && ! get_post_meta( $post_id, '_thumbnail_id', true ) ) {
				update_post_meta( $post_id, '_thumbnail_id', $id );
			}
		}
		self::forget( $name );
		return new WP_REST_Response( [ 'id' => $id ] );
	}

	public static function forget( string $name ): void {
		self::fs()->delete( self::dir() . "/{$name}", true );
	}

	// Con le righe del registro che le citano.
	public static function purge(): void {
		foreach ( glob( self::dir() . '/*', GLOB_ONLYDIR ) ?: [] as $copy ) {
			if ( filemtime( $copy ) < time() - Log::DAYS * DAY_IN_SECONDS ) {
				self::fs()->delete( $copy, true );
			}
		}
	}

	public static function uninstall(): void {
		self::fs()->delete( self::dir(), true );
		self::fs()->rmdir( dirname( self::dir() ) );
	}

	/** @return Copy|null */
	public static function data( string $name ): ?array {
		$data = preg_match( '/^[0-9a-f]{32}$/', $name ) && is_file( self::dir() . "/{$name}/data.json" ) ? wp_json_file_decode( self::dir() . "/{$name}/data.json", [ 'associative' => true ] ) : null;
		/** @var Copy|null */
		return is_array( $data ) ? $data : null;
	}

	/**
	 * I file di un media, relativi a uploads: l'originale per primo, poi il file ridotto di un'immagine grande, le
	 * dimensioni e quelle di prima delle modifiche dell'editor di immagini.
	 *
	 * @return list<string>
	 */
	private static function files( int $id ): array {
		$file   = (string) get_post_meta( $id, '_wp_attached_file', true );
		$folder = ltrim( dirname( "/{$file}" ), '/' );
		$meta   = wp_get_attachment_metadata( $id ) ?: [];
		$names  = [
			$meta['original_image'] ?? null,
			wp_basename( $file ),
			...array_column( (array) ( $meta['sizes'] ?? [] ), 'file' ),
			...array_column( (array) ( get_post_meta( $id, '_wp_attachment_backup_sizes', true ) ?: [] ), 'file' ),
		];
		$names  = array_filter( $names, static fn( mixed $name ): bool => is_string( $name ) && '' !== $name );
		return array_values( array_unique( array_map( static fn( string $name ): string => ltrim( "{$folder}/{$name}", '/' ), $names ) ) );
	}

	private static function delete_files( int $id ): void {
		// WordPress legge il file dai metadati per le copie di backup: i metadati di un documento non l'hanno.
		$meta = ( wp_get_attachment_metadata( $id ) ?: [] ) + [ 'file' => (string) get_post_meta( $id, '_wp_attached_file', true ) ];
		wp_delete_attachment_files( $id, $meta, (array) ( get_post_meta( $id, '_wp_attachment_backup_sizes', true ) ?: [] ), (string) get_attached_file( $id ) );
	}

	/**
	 * Il file di un indirizzo in un file temporaneo. Un media di questo sito si copia dalla sua cartella: molti hosting
	 * non lasciano che il sito scarichi da sé stesso. Gli altri si scaricano come in Carica un file nei media.
	 *
	 * @return array{tmp: string, name: string}|WP_Error
	 */
	private static function fetch( string $url ): array|WP_Error {
		$local = (string) get_attached_file( attachment_url_to_postid( $url ) );
		if ( ! is_file( $local ) ) {
			return Abilities::download( $url );
		}
		$tmp = wp_tempnam();
		if ( ! copy( $local, $tmp ) ) {
			wp_delete_file( $tmp );
			return self::failed();
		}
		return [
			'tmp'  => $tmp,
			'name' => wp_basename( $local ),
		];
	}

	private static function missing(): WP_Error {
		return new WP_Error( 'rest_post_invalid_id', __( 'This media file does not exist.', 'barrio-suite' ), [ 'status' => 404 ] );
	}

	private static function failed(): WP_Error {
		return new WP_Error( 'barrio_agents_copy', __( 'The file could not be copied on this server: nothing was changed.', 'barrio-suite' ), [ 'status' => 500 ] );
	}

	private static function fs(): WP_Filesystem_Direct {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		return new WP_Filesystem_Direct( null );
	}
}
