<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Database\Db;
use BarrioSuite\Forms\Model\Field;
use BarrioSuite\Forms\Model\Form;
use BarrioSuite\Forms\Model\FormVersion;
use BarrioSuite\Forms\Repository\FormRepository;
use WP_Block_Type_Registry;
use WP_UnitTestCase;

final class RenderTest extends WP_UnitTestCase {

	private Form $form;

	public function set_up(): void {
		parent::set_up();
		$this->form = FormRepository::create(
			'Contact',
			[ 'en' => [ 'submit_label' => 'Send it' ] ],
			[],
			new FormVersion(
				[
					new Field(
						'name',
						'text',
						[ 'en' => [ 'label' => 'Name' ] ],
						true,
						[
							'pattern'      => '[A-Za-z ]+',
							'autocomplete' => 'name',
						]
					),
					new Field(
						'request',
						'radio',
						[
							'en' => [
								'label'   => 'Request',
								'options' => [ 'info' => '<b>Info</b>' ],
							],
						],
						true,
						[ 'choices' => [ 'info', 'quote' ] ]
					),
					new Field(
						'budget',
						'number',
						[ 'en' => [ 'label' => 'Budget' ] ],
						false,
						[ 'min' => 500 ],
						[
							'action' => 'show',
							'logic'  => 'all',
							'rules'  => [
								[
									'field'    => 'request',
									'operator' => '=',
									'value'    => 'quote',
								],
							],
						]
					),
					new Field( 'next', 'page_break', [ 'en' => [ 'label' => 'Continue' ] ] ),
					new Field( 'topics', 'checkbox', [ 'en' => [ 'label' => 'Topics' ] ], true, [ 'choices' => [ 'news' ] ] ),
					new Field(
						'areas',
						'select',
						[
							'en' => [
								'label'       => 'Areas',
								'placeholder' => 'Pick',
							],
						],
						true,
						[
							'multiple' => true,
							'choices'  => [ 'to', 'mi' ],
						]
					),
					new Field( 'cv', 'file', [ 'en' => [ 'label' => 'CV' ] ], false, [ 'extensions' => [ 'pdf', 'csv' ] ] ),
					new Field( 'privacy', 'consent', [ 'en' => [ 'label' => 'I agree to the <a href="/privacy">policy</a><script>alert(1)</script>' ] ], true ),
					new Field( 'campaign', 'hidden', [ 'en' => [ 'label' => 'Campaign' ] ], false, [ 'param' => 'utm_campaign' ] ),
					new Field( 'source', 'hidden', [ 'en' => [ 'label' => 'Source' ] ], false, [ 'value' => 'landing' ] ),
				]
			)
		);
	}

	public function test_the_shortcode_renders_steps_fields_and_service_inputs(): void {
		// Dopo il salvataggio un altro plugin toglie un tipo di file a WordPress.
		add_filter( 'upload_mimes', static fn( array $mimes ): array => array_diff_key( $mimes, [ 'csv' => true ] ) );
		$html = do_shortcode( "[barrio_form id=\"{$this->form->id}\"]" );

		$this->assertStringContainsString( 'action="' . esc_url( rest_url( "barrio/v1/forms/{$this->form->id}/entries" ) ) . '"', $html );
		// Solo il primo passaggio è visibile prima che parta il JavaScript.
		$this->assertSame( [ '', ' hidden' ], self::captures( '/data-barrio-step="[^"]*"( hidden)?>/', $html ) );
		// Quanto manca: il JS copia il testo del passaggio nel paragrafo aria-live.
		$this->assertStringContainsString( '<p class="barrio-form__progress" aria-live="polite">Step 1 of 2</p>', $html );
		$this->assertSame( [ 'Step 1 of 2', 'Step 2 of 2' ], self::captures( '/data-barrio-step="([^"]+)"/', $html ) );
		$this->assertStringContainsString( "name=\"_barrio_version\" value=\"{$this->form->current->id}\"", $html );
		$this->assertStringContainsString( 'name="_barrio_lang" value="en"', $html );
		$this->assertStringContainsString( 'name="_barrio_hp"', $html );
		$this->assertSame( [ 'name', 'request', 'budget', 'topics', 'areas', 'cv', 'privacy', 'campaign', 'source' ], self::captures( '/data-barrio-field="([a-z_]+)"/', $html ) );
		$this->assertMatchesRegularExpression( '/data-barrio-field="budget" data-conditions="\{[^"]*&quot;action&quot;:&quot;show&quot;/', $html );
		$this->assertStringContainsString( 'pattern="[A-Za-z ]+"', $html );
		$this->assertStringContainsString( 'autocomplete="name"', $html );
		// Senza JavaScript l'invio non passerebbe l'antispam: lo si dice.
		$this->assertStringContainsString( '<noscript>', $html );
		$this->assertStringContainsString( 'min="500"', $html );
		// Etichette con HTML limitato; le scelte sono testo.
		$this->assertStringContainsString( 'I agree to the <a href="/privacy">policy</a>', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;b&gt;Info&lt;/b&gt;', $html );
		// Radio obbligatorio sul controllo; checkbox obbligatoria ("almeno una") sul gruppo.
		$this->assertMatchesRegularExpression( '/type="radio"[^>]*value="info" required/', $html );
		$this->assertStringContainsString( 'data-required', $html );
		$this->assertStringNotContainsString( 'name="topics[]" value="news" required', $html );
		// La select multipla non ha l'opzione vuota: scelta, conterebbe per required.
		$this->assertMatchesRegularExpression( '/<select name="areas\[\]" multiple id="[^"]+" required[^>]*><option value="to">/', $html );
		// Come sceglierne più di una, letto anche dagli screen reader.
		$this->assertMatchesRegularExpression( '/<select name="areas\[\]"[^>]* aria-describedby="([^"]+)-hint \1-error"[^>]*>.*?<\/select><p class="barrio-form__hint" id="\1-hint">Hold Ctrl/s', $html );
		// csv non è più tra le estensioni ammesse da WordPress.
		$this->assertStringContainsString( 'accept=".pdf"', $html );
		$this->assertStringContainsString( 'name="campaign" data-param="utm_campaign"', $html );
		$this->assertStringContainsString( 'name="source" value="landing"', $html );
		$this->assertStringContainsString( '>Continue</button>', $html );
		// Prima che arrivi il JavaScript l'invio aprirebbe la risposta JSON della REST.
		$this->assertStringContainsString( '<button type="submit" class="barrio-form__submit" disabled>Send it</button>', $html );
		$this->assertTrue( wp_style_is( 'barrio-forms' ) );
	}

	public function test_two_copies_of_a_form_have_distinct_ids(): void {
		$html = do_shortcode( "[barrio_form id=\"{$this->form->id}\"][barrio_form id=\"{$this->form->id}\"]" );
		$ids  = self::captures( '/ id="([^"]+)"/', $html );

		$this->assertSame( $ids, array_values( array_unique( $ids ) ) );
	}

	public function test_a_form_of_one_step_does_not_count_steps(): void {
		$form = FormRepository::create( 'One step', [], [], new FormVersion( [ new Field( 'name', 'text', [ 'en' => [ 'label' => 'Name' ] ] ) ] ) );
		$html = do_shortcode( "[barrio_form id=\"{$form->id}\"]" );

		$this->assertStringContainsString( 'data-barrio-step>', $html );
		$this->assertStringNotContainsString( 'barrio-form__progress', $html );
	}

	// tests/js/form.test.js prova form.js in un browser su questo file: deve restare l'HTML vero.
	public function test_the_fixture_of_the_browser_test_is_the_real_html(): void {
		$conditions = [
			'action' => 'show',
			'logic'  => 'all',
			'rules'  => [
				[
					'field'    => 'type',
					'operator' => '=',
					'value'    => 'company',
				],
			],
		];
		$form       = FormRepository::create(
			'Three steps',
			[ 'en' => [ 'submit_label' => 'Send it' ] ],
			[],
			new FormVersion(
				[
					new Field( 'type', 'radio', [ 'en' => [ 'label' => 'Type' ] ], true, [ 'choices' => [ 'person', 'company' ] ] ),
					new Field( 'to_company', 'page_break', [ 'en' => [ 'label' => 'Next' ] ] ),
					new Field(
						'vat',
						'text',
						[ 'en' => [ 'label' => 'VAT number' ] ],
						true,
						conditions: $conditions
					),
					new Field( 'to_contact', 'page_break', [ 'en' => [ 'label' => 'Next' ] ] ),
					new Field( 'name', 'text', [ 'en' => [ 'label' => 'Name' ] ], true ),
					new Field( 'email', 'email', [ 'en' => [ 'label' => 'Email' ] ], true ),
				]
			)
		);

		$html = preg_replace(
			// MySQL 8 riordina le chiavi degli oggetti JSON.
			[ '/barrio-form-\d+/', '/action="[^"]*"/', '/(name="_barrio_version" value=")\d+/', '/data-conditions="[^"]*"/' ],
			[ 'barrio-form-1', 'action="/send"', '${1}1', 'data-conditions="' . esc_attr( (string) wp_json_encode( $conditions ) ) . '"' ],
			do_shortcode( "[barrio_form id=\"{$form->id}\"]" )
		);

		$this->assertStringEqualsFile( dirname( __DIR__ ) . '/fixtures/form.html', "{$html}\n" );
	}

	public function test_closed_trashed_and_missing_forms(): void {
		global $wpdb;
		$status = function ( string $status ): string {
			global $wpdb;
			$wpdb->update( Db::table( 'forms' ), [ 'status' => $status ], [ 'id' => $this->form->id ] );
			wp_cache_delete( $this->form->id, FormRepository::CACHE_GROUP );
			return do_shortcode( "[barrio_form id=\"{$this->form->id}\"]" );
		};

		$this->assertStringContainsString( 'no longer accepting submissions', $status( 'closed' ) );
		$this->assertSame( '', $status( 'trash' ) );
		$this->assertSame( '', do_shortcode( '[barrio_form id="999999"]' ) );
		$this->assertSame( '', do_shortcode( '[barrio_form]' ) );
	}

	public function test_the_block_renders_the_same_form(): void {
		$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( 'barrio/form' ) );

		$html = do_blocks( "<!-- wp:barrio/form {\"id\":{$this->form->id}} /-->" );
		$this->assertStringContainsString( 'data-barrio-form', $html );
		$this->assertSame( 9, substr_count( $html, 'data-barrio-field=' ) );
	}

	/** @return list<string> */
	private static function captures( string $pattern, string $html ): array {
		preg_match_all( $pattern, $html, $matches );
		return $matches[1];
	}
}
