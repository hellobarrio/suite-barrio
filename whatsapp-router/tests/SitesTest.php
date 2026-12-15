<?php

namespace BarrioWhatsappRouter\Tests;

use BarrioWhatsappRouter\Crypto;
use BarrioWhatsappRouter\Schema;
use BarrioWhatsappRouter\Signature;
use BarrioWhatsappRouter\Sites;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

// I siti, la loro chiave e le richieste firmate nei due sensi, con i siti simulati su pre_http_request.
final class SitesTest extends WP_UnitTestCase {

	/** @var list<array{string, array<string, mixed>}> Le richieste ai siti: indirizzo e argomenti. */
	private array $sent = [];

	/** @var array<string, mixed>|WP_Error La risposta del sito. */
	private array|WP_Error $answer = [];

	public function set_up(): void {
		parent::set_up();
		$_SERVER['HTTPS'] = 'on';
		add_filter(
			'pre_http_request',
			function ( mixed $pre, array $args, string $url ): array|WP_Error {
				$this->sent[] = [ $url, $args ];
				return $this->answer;
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		unset( $_SERVER['HTTPS'] );
		parent::tear_down();
	}

	public function test_a_site_has_a_https_address_and_a_key_with_its_secret(): void {
		global $wpdb;
		$site = Sites::add( ' Libreria ', 'https://Libreria.Example.com/' );

		$this->assertIsArray( $site );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT name, url, secret FROM %i WHERE id = %d', Schema::table( 'sites' ), $site['id'] ), ARRAY_A );
		$this->assertSame( [ 'Libreria', 'https://libreria.example.com' ], [ $row['name'], $row['url'] ] );
		$secret = (string) Crypto::decrypt( $row['secret'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $secret, 'Encrypted in the database.' );
		$this->assertDoesNotMatchRegularExpression( '#[+/=]#', $site['key'], 'base64url: it goes whole in a field.' );
		$this->assertSame(
			[
				'router' => rest_url(),
				'site'   => $site['id'],
				'secret' => $secret,
			],
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			json_decode( (string) base64_decode( strtr( $site['key'], '-_', '+/' ) ), true )
		);

		$this->assertSame( 'hb_whatsapp_site_exists', $this->error( Sites::add( 'Libreria bis', 'https://LIBRERIA.example.com' ) ) );
		$this->assertSame( 'hb_whatsapp_site_url', $this->error( Sites::add( 'Pizzeria', 'http://pizzeria.example.com' ) ) );
		$this->assertSame( 'hb_whatsapp_site_url', $this->error( Sites::add( 'Pizzeria', 'pizzeria.example.com' ) ) );
		$this->assertSame( 'hb_whatsapp_site_name', $this->error( Sites::add( ' ', 'https://pizzeria.example.com' ) ) );
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( 'sites' ) ) ) );
	}

	public function test_an_event_goes_to_the_site_signed_and_its_answer_or_error_comes_back(): void {
		$site         = $this->site();
		$this->answer = $this->response( 200, [ 'next' => 'model' ] );

		$this->assertSame( [ 'next' => 'model' ], Sites::call( $site['id'], [ 'event' => 'new' ] ) );

		[ $url, $args ] = $this->sent[0];
		$this->assertSame( 'https://libreria.example.com/?rest_route=/barrio/v1/whatsapp', $url );
		$this->assertSame( [ 'POST', 'application/json', '{"event":"new"}', 120 ], [ $args['method'], $args['headers']['Content-Type'], $args['body'], $args['timeout'] ] );
		$this->assertTrue( $this->signed( $args['headers'], '{"event":"new"}', $site['secret'] ) );

		$this->answer = $this->response(
			409,
			[
				'code'    => 'barrio_agents_chat_running',
				'message' => 'The AI has not finished yet: try again.',
			]
		);
		$error        = Sites::call( $site['id'], [ 'event' => 'continue' ] );
		$this->assertSame( [ 'barrio_agents_chat_running', 'The AI has not finished yet: try again.', [ 'status' => 409 ] ], [ $error->get_error_code(), $error->get_error_message(), $error->get_error_data() ] );

		$this->answer = $this->response( 200, null );
		$this->assertSame( [ 'hb_whatsapp_site', [ 'status' => 502 ] ], [ $this->error( Sites::call( $site['id'], [] ) ), Sites::call( $site['id'], [] )->get_error_data() ], 'A page instead of JSON is not an empty step.' );
		$this->answer = $this->response( 200, [] );
		$this->assertSame( [], Sites::call( $site['id'], [ 'event' => 'new' ] ) );

		$this->answer = $this->response( 502, null );
		$this->assertSame( [ 'hb_whatsapp_site', 'The site answered 502.' ], [ $this->error( Sites::call( $site['id'], [] ) ), Sites::call( $site['id'], [] )->get_error_message() ] );

		$this->answer = new WP_Error( 'http_request_failed', 'cURL error 28' );
		$this->assertSame( 'http_request_failed', $this->error( Sites::call( $site['id'], [] ) ) );
		$this->assertSame( 'hb_whatsapp_site', $this->error( Sites::call( $site['id'] + 1, [] ) ) );
	}

	public function test_files_go_in_multipart_with_their_sha256_in_the_signed_json(): void {
		$site         = $this->site();
		$this->answer = $this->response( 200, [] );
		$path         = (string) wp_tempnam( 'foto' );
		file_put_contents( $path, 'JPEG' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- un file di prova.

		Sites::call(
			$site['id'],
			[ 'event' => 'message' ],
			[
				'file0' => [
					'name' => 'foto "1".jpg',
					'type' => 'image/jpeg',
					'path' => $path,
				],
			]
		);

		$args = $this->sent[0][1];
		$this->assertSame( 1, preg_match( '/^multipart\/form-data; boundary=([0-9a-f]{32})$/', $args['headers']['Content-Type'], $boundary ) );
		$json  = (string) wp_json_encode(
			[
				'event' => 'message',
				'files' => [ 'file0' => hash( 'sha256', 'JPEG' ) ],
			]
		);
		$parts = "--{$boundary[1]}\r\nContent-Disposition: form-data; name=\"json\"\r\nContent-Type: application/json\r\n\r\n{$json}\r\n"
			. "--{$boundary[1]}\r\nContent-Disposition: form-data; name=\"file0\"; filename=\"foto-1.jpg\"\r\nContent-Type: image/jpeg\r\n\r\nJPEG\r\n"
			. "--{$boundary[1]}--\r\n";
		$this->assertSame( $parts, $args['body'] );
		$this->assertTrue( $this->signed( $args['headers'], $json, $site['secret'] ), 'The signature is of the JSON.' );
		wp_delete_file( $path );
	}

	public function test_a_site_is_heard_only_signed_with_its_secret_once_in_https(): void {
		$site  = $this->site();
		$other = Sites::add( 'Pizzeria', 'https://pizzeria.example.com' );
		$sign  = static fn( int $id, string $secret, string $body = '{}' ): array => Signature::headers( $id, $secret, 'DELETE', '/barrio-whatsapp/v1/links', $body );

		$headers = $sign( $site['id'], $site['secret'] );
		$this->assertTrue( Sites::verify( $this->request( $headers ) ) );
		$this->assertSame( 'The request has already been received.', $this->refused( $headers ) );

		$this->assertSame( 'The signature is wrong.', $this->refused( $sign( $other['id'], $site['secret'] ) ) );
		$this->assertSame( 'The signature is wrong.', $this->refused( $sign( $site['id'], $site['secret'], '{"phone":"+39"}' ) ) );
		$this->assertSame( 'The request is too old, or a clock is wrong.', $this->refused( [ 'X-Barrio-Time' => (string) ( time() + 301 ) ] + $sign( $site['id'], $site['secret'] ) ) );
		$this->assertSame( 'This site is not known.', $this->refused( $sign( $other['id'] + 1, $site['secret'] ) ) );

		// Cifrato con altri salt il segreto non si legge: nessuna firma vale, nemmeno quella con la chiave vuota.
		$GLOBALS['wpdb']->update( Schema::table( 'sites' ), [ 'secret' => Crypto::encrypt( 'x' ) . 'x' ], [ 'id' => $other['id'] ] );
		$this->assertSame( 'The signature is wrong.', $this->refused( $sign( $other['id'], '' ) ) );
		unset( $_SERVER['HTTPS'] );
		$this->assertSame( 'The request is not in https.', $this->refused( $sign( $site['id'], $site['secret'] ) ) );
	}

	/** @return array{id: int, secret: string} */
	private function site(): array {
		$id = Sites::add( 'Libreria', 'https://libreria.example.com' )['id'];
		return [
			'id'     => $id,
			'secret' => Sites::find( $id )['secret'],
		];
	}

	/** @param array<string, string> $headers Una richiesta di un sito, con il corpo {}. */
	private function request( array $headers ): WP_REST_Request {
		$request = new WP_REST_Request( 'DELETE', '/barrio-whatsapp/v1/links' );
		$request->set_headers( $headers );
		$request->set_body( '{}' );
		return $request;
	}

	/** @param array<string, string> $headers */
	private function refused( array $headers ): string {
		$error = Sites::verify( $this->request( $headers ) );
		$this->assertSame( [ 'hb_whatsapp_signature', 401 ], [ $error->get_error_code(), $error->get_error_data()['status'] ] );
		return $error->get_error_message();
	}

	// La firma come la ricontrolla un sito: la stessa che l'instradatore controlla nelle richieste dei siti.
	private function signed( array $headers, string $body, string $secret ): bool {
		$request = new WP_REST_Request( 'POST', Sites::ROUTE );
		$request->set_headers( $headers );
		$request->set_body( $body );
		return true === Signature::check( $request, $secret );
	}

	/** @return array<string, mixed> */
	private function response( int $code, ?array $body ): array {
		return [
			'headers'  => [],
			'body'     => null === $body ? '<html>' : (string) wp_json_encode( $body ),
			'response' => [ 'code' => $code ],
			'cookies'  => [],
		];
	}

	private function error( mixed $result ): string {
		$this->assertInstanceOf( WP_Error::class, $result );
		return $result->get_error_code();
	}
}
