<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Mail\Smtp;
use BarrioSuite\Outbound;
use PHPMailer\PHPMailer\PHPMailer;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// SMTP ed email di prova attraverso la REST di Barrio → Impostazioni, e la configurazione di PHPMailer.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- proprietà di PHPMailer.
final class SmtpTest extends WP_UnitTestCase {

	private const SMTP = [
		'host'       => 'smtp.example.com',
		'port'       => 465,
		'encryption' => 'ssl',
		'username'   => 'forms@example.com',
		'from_email' => 'forms@example.com',
		'from_name'  => 'Example forms',
	];

	public function set_up(): void {
		parent::set_up();
		reset_phpmailer_instance();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tear_down(): void {
		reset_phpmailer_instance();
		parent::tear_down();
	}

	public function test_settings_are_saved_and_the_password_never_comes_back(): void {
		$this->assertSame(
			[
				'host'       => '',
				'port'       => 587,
				'encryption' => 'tls',
				'username'   => '',
				'from_email' => '',
				'from_name'  => '',
			],
			$this->get()['smtp']
		);
		$this->assertSame( 'none', $this->get()['password_status'] );

		$response = $this->put(
			[
				'smtp'     => self::SMTP,
				'password' => 's3cret-pass',
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::SMTP, $response->get_data()['smtp'] );
		$this->assertSame( 'saved', $response->get_data()['password_status'] );
		// Né la risposta né l'opzione salvata contengono la password in chiaro.
		$this->assertStringNotContainsString( 's3cret-pass', (string) wp_json_encode( $this->get() ) );
		$this->assertStringNotContainsString( 's3cret-pass', (string) get_option( 'barrio_smtp_password' ) );

		// Senza password e con solo una parte delle impostazioni: il resto non cambia.
		$this->put( [ 'smtp' => [ 'port' => 2525 ] ] );
		$this->assertSame( [ 'port' => 2525 ] + self::SMTP, $this->get()['smtp'] );
		$this->assertSame( 'saved', $this->get()['password_status'] );
		$this->assertSame( 's3cret-pass', $this->configured()->Password );

		// Si toglie: una password vuota nel PUT lascia quella salvata.
		$deleted = rest_do_request( new WP_REST_Request( 'DELETE', '/barrio/v1/smtp/password' ) )->get_data();
		$this->assertSame( [ 'none', 2525 ], [ $deleted['password_status'], $deleted['smtp']['port'] ] );
		$this->assertFalse( get_option( 'barrio_smtp_password' ) );
		$this->assertSame( '', $this->configured()->Password );
	}

	public function test_invalid_settings_are_rejected(): void {
		foreach ( [
			'port'           => [ 'smtp' => [ 'port' => 0 ] ],
			'encryption'     => [ 'smtp' => [ 'encryption' => 'starttls' ] ],
			'host'           => [ 'smtp' => [ 'host' => 'smtp.example.com; rm -rf' ] ],
			'from email'     => [ 'smtp' => [ 'from_email' => 'not an email' ] ],
			'from name'      => [ 'smtp' => [ 'from_name' => "Forms\r\nBcc: x@evil.test" ] ],
			'unknown'        => [ 'smtp' => [ 'debug' => true ] ],
			'password array' => [ 'password' => [ 'x' ] ],
		] as $what => $body ) {
			$this->assertSame( 400, $this->put( $body )->get_status(), $what );
		}
		$this->assertSame( '', $this->get()['smtp']['host'] );
	}

	public function test_only_administrators_manage_smtp(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/barrio/v1/smtp' ) )->get_status() );
		$this->assertSame( 403, $this->put( [ 'smtp' => self::SMTP ] )->get_status() );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'POST', '/barrio/v1/smtp/test-email' ) )->get_status() );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'DELETE', '/barrio/v1/smtp/password' ) )->get_status() );
	}

	public function test_phpmailer_is_configured_for_every_email(): void {
		// Senza host resta l'invio di WordPress, ma il mittente vale lo stesso, anche su quello di un plugin.
		Smtp::save( [ 'from_email' => 'forms@example.com' ] );
		add_filter( 'wp_mail_from', static fn(): string => 'shop@example.net' );
		$this->assertSame( 'mail', $this->configured()->Mailer );
		$this->assertSame( [ 'forms@example.com', 'WordPress' ], [ apply_filters( 'wp_mail_from', 'wordpress@localhost' ), apply_filters( 'wp_mail_from_name', 'WordPress' ) ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook di WordPress.

		Smtp::save( self::SMTP );
		Smtp::save_password( 'pw' );
		$mailer = $this->configured();
		$this->assertSame(
			[ 'smtp', 'smtp.example.com', 465, 'ssl', true, true, 'forms@example.com', 'pw', 10 ],
			[ $mailer->Mailer, $mailer->Host, $mailer->Port, $mailer->SMTPSecure, $mailer->SMTPAutoTLS, $mailer->SMTPAuth, $mailer->Username, $mailer->Password, $mailer->Timeout ]
		);
		$this->assertSame( 'Example forms', apply_filters( 'wp_mail_from_name', 'WordPress' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook di WordPress.

		Smtp::save(
			[
				'encryption' => 'none',
				'username'   => '',
			]
		);
		$mailer = $this->configured();
		$this->assertSame( [ '', false, false ], [ $mailer->SMTPSecure, $mailer->SMTPAutoTLS, $mailer->SMTPAuth ] );
	}

	public function test_a_password_saved_with_other_salts_is_reported(): void {
		Smtp::save_password( 'pw' );
		add_filter( 'salt', static fn( string $salt ): string => "{$salt}-changed" );

		$this->assertSame( 'unreadable', $this->get()['password_status'] );
		$this->assertSame( '', $this->configured()->Password );
	}

	public function test_the_test_email_is_sent(): void {
		$response = $this->test_email( 'ada@example.com' );

		$this->assertSame( [ 'message' => 'Test email sent to ada@example.com.' ], $response->get_data() );
		$sent = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertSame( [ 'ada@example.com', 'Test email from Test Blog' ], [ $sent->to[0][0], $sent->subject ] );
		$this->assertStringContainsString( 'Content-Type: text/html; charset=UTF-8', $sent->header );
		$this->assertStringContainsString( '<p>If you are reading this, the site can send email.</p>', $sent->body );

		// Senza destinatario va a chi la chiede.
		$this->test_email( null );
		$this->assertSame( wp_get_current_user()->user_email, tests_retrieve_phpmailer_instance()->get_sent( 1 )->to[0][0] );
	}

	public function test_a_failed_test_email_returns_the_smtp_error(): void {
		// PHPMailer vero verso una porta chiusa: il server rifiuta subito la connessione.
		require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		$GLOBALS['phpmailer'] = new PHPMailer( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- PHPMailer vero al posto del mock dei test.
		Smtp::save(
			[
				'host'       => '127.0.0.1',
				'port'       => 1,
				'encryption' => 'none',
			]
		);

		$response = $this->test_email( 'ada@example.com' );

		$this->assertSame( [ 502, 'barrio_mail_failed' ], [ $response->get_status(), $response->get_data()['code'] ] );
		$this->assertStringContainsString( 'SMTP', $response->get_data()['message'] );

		// L'errore resta in un avviso agli amministratori finché un'email non parte.
		$this->assertStringContainsString( esc_html( rtrim( $response->get_data()['message'], '.' ) ) . '. Check SMTP', self::notice() );
		$this->assertStringContainsString( 'id="barrio-mail-error"', self::notice() );
		$this->assertSame( '', self::notice( 'edit-post' ), 'Only on the dashboard, Plugins and the Barrio pages.' );
		$admin = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( '', self::notice() );
		wp_set_current_user( $admin );
		reset_phpmailer_instance();
		$this->assertTrue( wp_mail( 'ada@example.com', 'Hello', 'Hello' ) );
		$this->assertSame( '', self::notice() );
	}

	public function test_a_test_copy_says_that_emails_are_stopped(): void {
		$this->assertStringNotContainsString( 'test copy', self::notice( 'dashboard', Outbound::class ) );
		add_filter( 'barrio_outbound', '__return_false' );

		$response = $this->test_email( 'ada@example.com' );
		$this->assertSame( [ 502, 'Emails are not sent from a test copy of the site.' ], [ $response->get_status(), $response->get_data()['message'] ] );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent() );
		$this->assertStringContainsString( 'This is a test copy of the site', self::notice( 'toplevel_page_barrio', Outbound::class ) );
		$this->assertSame( '', self::notice( 'edit-post', Outbound::class ) );
		$this->assertSame( '', self::notice( 'dashboard', Outbound::class ), 'Only in the pages of Barrio: elsewhere it could not be dismissed.' );
		$this->assertSame( '', self::notice( 'plugins', Outbound::class ) );
	}

	/** @param class-string<Smtp|Outbound> $source */
	private static function notice( string $screen = 'dashboard', string $source = Smtp::class ): string {
		set_current_screen( $screen );
		ob_start();
		$source::notice();
		return (string) ob_get_clean();
	}

	/** @return array<string, mixed> */
	private function get(): array {
		return rest_do_request( new WP_REST_Request( 'GET', '/barrio/v1/smtp' ) )->get_data();
	}

	/** @param array<string, mixed> $body */
	private function put( array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'PUT', '/barrio/v1/smtp' );
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}

	private function test_email( ?string $to ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/barrio/v1/smtp/test-email' );
		$request->set_body_params( null === $to ? [] : [ 'to' => $to ] );
		return rest_do_request( $request );
	}

	private function configured(): PHPMailer {
		$mailer = new PHPMailer( true );
		do_action_ref_array( 'phpmailer_init', [ &$mailer ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook di WordPress.
		return $mailer;
	}
}
