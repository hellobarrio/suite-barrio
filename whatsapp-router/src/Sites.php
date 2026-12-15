<?php

namespace BarrioWhatsappRouter;

use WP_Error;
use WP_REST_Request;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- le tabelle dell'instradatore.
final class Sites {

	// La rotta di ogni sito che riceve gli eventi dei suoi utenti collegati.
	public const ROUTE = '/barrio/v1/whatsapp';

	// Un passo della chat di un sito dura fino a 60 secondi di Gemini e 20 di funzioni.
	private const TIMEOUT = 120;

	/**
	 * Un sito nuovo, con la chiave di collegamento da incollare nel sito: la si vede solo adesso.
	 *
	 * @return array{id: int, key: string}|WP_Error
	 */
	public static function add( string $name, string $url ): array|WP_Error {
		global $wpdb;
		$name = trim( $name );
		// L'host in minuscolo: lo stesso sito scritto in due modi sarebbe due siti.
		$url = untrailingslashit( (string) preg_replace_callback( '#^https://[^/?\#]+#i', static fn( array $host ): string => strtolower( $host[0] ), trim( $url ) ) );
		if ( '' === $name || mb_strlen( $name ) > 100 ) {
			return new WP_Error( 'hb_whatsapp_site_name', __( 'The name of the site is missing or longer than 100 characters.', 'barrio-whatsapp-router' ), [ 'status' => 400 ] );
		}
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || ! wp_parse_url( $url, PHP_URL_HOST ) || strlen( $url ) > 191 || esc_url_raw( $url ) !== $url ) {
			return new WP_Error( 'hb_whatsapp_site_url', __( 'The address of the site must be a https address.', 'barrio-whatsapp-router' ), [ 'status' => 400 ] );
		}
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url = %s', Schema::table( 'sites' ), $url ) ) ) {
			return new WP_Error( 'hb_whatsapp_site_exists', __( 'A site with this address is already there.', 'barrio-whatsapp-router' ), [ 'status' => 409 ] );
		}
		$secret = bin2hex( random_bytes( 32 ) );
		$wpdb->insert(
			Schema::table( 'sites' ),
			[
				'name'       => $name,
				'url'        => $url,
				'secret'     => Crypto::encrypt( $secret ),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			]
		);
		$id = (int) $wpdb->insert_id;
		return $id ? [
			'id'  => $id,
			'key' => self::key( $id, $secret ),
		] : new WP_Error( 'hb_whatsapp_site', __( 'The site could not be saved.', 'barrio-whatsapp-router' ), [ 'status' => 500 ] );
	}

	// L'indirizzo delle rotte dell'instradatore, l'id del sito e il suo segreto, in una stringa sola.
	public static function key( int $id, string $secret ): string {
		$json = (string) wp_json_encode(
			[
				'router' => rest_url(),
				'site'   => $id,
				'secret' => $secret,
			]
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- una chiave da copiare intera, non da leggere.
		return rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' );
	}

	/** @return array{id: int, name: string, url: string, secret: string}|null */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, name, url, secret FROM %i WHERE id = %d', Schema::table( 'sites' ), $id ), ARRAY_A );
		return $row ? [
			'id'     => (int) $row['id'],
			'name'   => (string) $row['name'],
			'url'    => (string) $row['url'],
			'secret' => (string) Crypto::decrypt( (string) $row['secret'] ),
		] : null;
	}

	// Una richiesta firmata da un sito, con il segreto del sito nel suo header.
	public static function verify( WP_REST_Request $request ): true|WP_Error {
		$site = self::find( (int) $request->get_header( 'X-Barrio-Site' ) );
		return $site ? Signature::check( $request, $site['secret'] ) : new WP_Error( 'hb_whatsapp_signature', 'This site is not known.', [ 'status' => 401 ] );
	}

	/**
	 * Un evento per un utente collegato a un sito, con dei file in multipart: il JSON firmato nel campo json, con
	 * l'SHA-256 di ogni file, che il sito ricontrolla. La risposta del sito, o il suo errore con il suo codice.
	 *
	 * @param array<string, mixed>                                      $data
	 * @param array<string, array{name: string, type: string, path: string}> $files Per chiave: nome, tipo e percorso.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function call( int $id, array $data, array $files = [], int $timeout = self::TIMEOUT ): array|WP_Error {
		$site = self::find( $id );
		if ( ! $site ) {
			return new WP_Error( 'hb_whatsapp_site', 'This site is not known.', [ 'status' => 404 ] );
		}
		if ( $files ) {
			$data['files'] = array_map( static fn( array $file ): string => (string) hash_file( 'sha256', $file['path'] ), $files );
		}
		$json = (string) wp_json_encode( $data );
		$body = $json;
		$type = 'application/json';
		if ( $files ) {
			$boundary = bin2hex( random_bytes( 16 ) );
			$body     = "--{$boundary}\r\nContent-Disposition: form-data; name=\"json\"\r\nContent-Type: application/json\r\n\r\n{$json}\r\n";
			foreach ( $files as $key => $file ) {
				$name = sanitize_file_name( $file['name'] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- un file scaricato dall'instradatore.
				$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"; filename=\"{$name}\"\r\nContent-Type: {$file['type']}\r\n\r\n" . file_get_contents( $file['path'] ) . "\r\n";
			}
			$body .= "--{$boundary}--\r\n";
			$type  = "multipart/form-data; boundary={$boundary}";
		}
		// ?rest_route= risponde anche senza i permalink.
		$response = wp_remote_post(
			"{$site['url']}/?rest_route=" . self::ROUTE,
			[
				'headers' => [ 'Content-Type' => $type ] + Signature::headers( $id, $site['secret'], 'POST', self::ROUTE, $json ),
				'body'    => $body,
				'timeout' => $timeout,
			]
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code   = (int) wp_remote_retrieve_response_code( $response );
		$answer = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code > 299 ) {
			$error = (string) ( $answer['code'] ?? 'hb_whatsapp_site' );
			if ( 'barrio_whatsapp_unlinked' === $error ) {
				Links::forget( $id, (string) ( $data['phone'] ?? '' ), (int) ( $data['user'] ?? 0 ) );
			}
			return new WP_Error( $error, (string) ( $answer['message'] ?? "The site answered {$code}." ), [ 'status' => $code ] );
		}
		// Una pagina al posto del JSON, come quella di un login o di un anti-bot dell'hosting, non è un passo vuoto.
		return is_array( $answer ) ? $answer : new WP_Error( 'hb_whatsapp_site', "The site answered {$code} without JSON.", [ 'status' => 502 ] );
	}
}
