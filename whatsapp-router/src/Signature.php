<?php

namespace BarrioWhatsappRouter;

use WP_Error;
use WP_REST_Request;

/**
 * Le richieste tra l'instradatore e i siti, nei due sensi: HMAC-SHA256 di metodo, rotta, ora, nonce e corpo con il
 * segreto del sito. I siti firmano allo stesso modo con il loro codice: l'instradatore non ne usa.
 */
final class Signature {

	public const SECONDS = 5 * MINUTE_IN_SECONDS;

	/** @return array<string, string> Gli header di una richiesta. */
	public static function headers( int $site, string $secret, string $method, string $route, string $body ): array {
		$time  = (string) time();
		$nonce = bin2hex( random_bytes( 16 ) );
		return [
			'X-Barrio-Site'      => (string) $site,
			'X-Barrio-Time'      => $time,
			'X-Barrio-Nonce'     => $nonce,
			'X-Barrio-Signature' => self::hash( $secret, $method, $route, $time, $nonce, $body ),
		];
	}

	// Una richiesta di un sito: in https, firmata da meno di 5 minuti, con un nonce mai visto.
	public static function check( WP_REST_Request $request, string $secret ): true|WP_Error {
		$time  = (string) $request->get_header( 'X-Barrio-Time' );
		$nonce = (string) $request->get_header( 'X-Barrio-Nonce' );
		$hash  = self::hash( $secret, $request->get_method(), $request->get_route(), $time, $nonce, $request->get_body() );
		$seen  = 'hb_whatsapp_nonce_' . md5( $request->get_header( 'X-Barrio-Site' ) . ".{$nonce}" );
		$error = match ( true ) {
			! is_ssl() => 'The request is not in https.',
			abs( time() - (int) $time ) > self::SECONDS => 'The request is too old, or a clock is wrong.',
			'' === $secret || '' === $nonce || ! hash_equals( $hash, (string) $request->get_header( 'X-Barrio-Signature' ) ) => 'The signature is wrong.',
			false !== get_transient( $seen ) => 'The request has already been received.',
			default => null,
		};
		if ( $error ) {
			return new WP_Error( 'hb_whatsapp_signature', $error, [ 'status' => 401 ] );
		}
		// Oltre i 5 minuti l'ora la rifiuta già.
		set_transient( $seen, 1, 2 * self::SECONDS );
		return true;
	}

	private static function hash( string $secret, string $method, string $route, string $time, string $nonce, string $body ): string {
		return hash_hmac( 'sha256', implode( "\n", [ strtoupper( $method ), $route, $time, $nonce, $body ] ), $secret );
	}
}
