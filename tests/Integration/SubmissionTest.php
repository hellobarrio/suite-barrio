<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Database\Db;
use BarrioSuite\Forms\Model\Entry;
use BarrioSuite\Forms\Model\Field;
use BarrioSuite\Forms\Model\Form;
use BarrioSuite\Forms\Model\FormVersion;
use BarrioSuite\Forms\Repository\EntryRepository;
use BarrioSuite\Forms\Repository\FormRepository;
use BarrioSuite\Forms\Submission\FileStore;
use BarrioSuite\Forms\Submission\Submission;
use InvalidArgumentException;
use RuntimeException;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// La pipeline di invio attraverso la REST API pubblica, come la usano il form e i frontend headless.
final class SubmissionTest extends WP_UnitTestCase {

	private const VALID = [
		'name'    => 'Ada',
		'email'   => 'ada@example.com',
		'request' => 'info',
		'privacy' => '1',
	];

	private Form $form;

	public function set_up(): void {
		parent::set_up();
		$this->form = FormRepository::create(
			'Contact',
			[
				'it' => [
					'submit_label'    => 'Invia',
					'success_message' => 'Grazie!',
				],
				'en' => [
					'submit_label'    => 'Send',
					'success_message' => 'Thanks!',
				],
			],
			[],
			new FormVersion( self::fields() )
		);
	}

	public function tear_down(): void {
		global $wpdb;
		// I file sul disco non tornano indietro con la transazione del test.
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT entry_id FROM %i', Db::table( 'entry_files' ) ) ) as $entry ) {
			EntryRepository::delete( (int) $entry );
		}
		parent::tear_down();
	}

	public function test_a_valid_submission_is_saved_with_its_context(): void {
		$response = $this->post(
			[
				'name'        => "  Ada \n  Lovelace ",
				'topics'      => [ 'news', 'events', 'news' ],
				'areas'       => [ 'mi', 'to' ],
				// Valore fisso nella config: quello inviato non conta.
				'source'      => 'tampered',
				'_barrio_url' => 'https://example.org/contatti/?email=ada@example.com#form',
			] + self::VALID
		);

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame(
			[
				'message'  => 'Thanks!',
				'redirect' => null,
			],
			$response->get_data()
		);
		$entry = $this->last_entry();
		$this->assertSame( [ 'en', (string) $this->form->current->id, 'https://example.org/contatti/' ], [ $entry['lang'], $entry['version_id'], $entry['source_url'] ] );
		$this->assertSame(
			[
				'name'    => [ 'Ada Lovelace' ],
				'email'   => [ 'ada@example.com' ],
				'request' => [ 'info' ],
				'topics'  => [ 'news', 'events' ],
				'areas'   => [ 'mi', 'to' ],
				'privacy' => [ '1' ],
				'source'  => [ 'landing' ],
			],
			$this->saved( (int) $entry['id'] )
		);
	}

	public function test_a_field_hidden_by_conditions_is_neither_required_nor_saved(): void {
		// budget è obbligatorio e 10 è sotto il minimo, ma con request = info è nascosto.
		$response = $this->post( [ 'budget' => '10' ] + self::VALID );

		$this->assertSame( 201, $response->get_status() );
		$this->assertArrayNotHasKey( 'budget', $this->saved( (int) $this->last_entry()['id'] ) );
	}

	public function test_a_field_shown_by_conditions_is_validated(): void {
		$quote = [ 'request' => 'quote' ] + self::VALID;

		$this->assertSame( [ 'budget' => 'This field is required.' ], $this->errors( $this->post( $quote ) ) );
		$this->assertSame( [ 'budget' => 'Please enter a number greater than or equal to 500.' ], $this->errors( $this->post( [ 'budget' => '100' ] + $quote ) ) );
		$this->assertSame( 201, $this->post( [ 'budget' => '1500' ] + $quote )->get_status() );
		$this->assertSame( [ '1500' ], $this->saved( (int) $this->last_entry()['id'] )['budget'] );
	}

	public function test_all_errors_come_back_together_and_nothing_is_saved(): void {
		$response = $this->post(
			[
				'request' => 'other',
				'topics'  => [ 'news', 'spam' ],
				'areas'   => [ 'to', 'cn' ],
				'privacy' => 'no',
			]
		);

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'barrio_invalid', $response->get_data()['code'] );
		$this->assertSame(
			[
				'name'    => 'This field is required.',
				// Il messaggio personalizzato del campo sostituisce quello standard.
				'email'   => 'We need your email.',
				'request' => 'Please choose one of the available options.',
				'topics'  => 'Please choose one of the available options.',
				'areas'   => 'Please choose one of the available options.',
				'privacy' => 'This field is required.',
			],
			$this->errors( $response )
		);
		$this->assertNull( $this->last_entry() );
	}

	public function test_spam_is_rejected(): void {
		$honeypot = $this->post( [ '_barrio_hp' => 'https://spam.example' ] + self::VALID );
		$no_js    = $this->post( [ '_barrio_js' => '' ] + self::VALID );

		$this->assertSame( [ 400, 'barrio_spam' ], [ $honeypot->get_status(), $honeypot->get_data()['code'] ] );
		$this->assertSame( [ 400, 'barrio_spam' ], [ $no_js->get_status(), $no_js->get_data()['code'] ] );
		$this->assertNull( $this->last_entry() );
	}

	public function test_a_json_body_that_is_not_an_object_is_rejected(): void {
		foreach ( [ '"x"', '1', '[]' ] as $body ) {
			$request = new WP_REST_Request( 'POST', "/barrio/v1/forms/{$this->form->id}/entries" );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( $body );
			$this->assertSame( 400, rest_do_request( $request )->get_status(), $body );
		}
	}

	// Oltre post_max_size PHP scarta campi e file: non è spam, e non conta nel limite per IP.
	public function test_a_body_over_post_max_size_is_too_large_not_spam(): void {
		$server = $_SERVER;
		try {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.6';
			$request                = new WP_REST_Request( 'POST', "/barrio/v1/forms/{$this->form->id}/entries" );
			$request->set_header( 'content_length', (string) ( wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ) + 1 ) );
			add_filter( 'barrio_forms_rate_limit', static fn(): int => 1 );
			$response = rest_do_request( $request );

			$this->assertSame( [ 413, 'barrio_too_large' ], [ $response->get_status(), $response->get_data()['code'] ] );
			$this->assertSame( 201, $this->post( self::VALID )->get_status() );
		} finally {
			$_SERVER = $server;
		}
	}

	// La finestra parte dal primo tentativo: i successivi non la fanno ripartire.
	public function test_attempts_do_not_extend_the_window(): void {
		$remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
		try {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
			$key                    = 'barrio_rate_forms_' . hash_hmac( 'md5', '203.0.113.5', wp_salt() );
			// Nove tentativi, in una finestra che finisce tra 5 secondi.
			set_transient( $key, [ 9, time() + 5 ], 5 );

			$this->assertSame( 201, $this->post( self::VALID )->get_status() );
			$this->assertSame( 429, $this->post( self::VALID )->get_status() );
			$this->assertLessThanOrEqual( time() + 5, (int) get_option( "_transient_timeout_{$key}" ) );
		} finally {
			$_SERVER['REMOTE_ADDR'] = $remote_addr;
		}
	}

	public function test_rejected_attempts_count_and_the_limit_can_change(): void {
		$remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
		try {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
			add_filter( 'barrio_forms_rate_limit', static fn(): int => 2 );
			$this->post( [ '_barrio_hp' => 'spam' ] + self::VALID );
			$this->assertSame( 201, $this->post( self::VALID )->get_status() );
			$this->assertSame( 429, $this->post( self::VALID )->get_status() );

			add_filter( 'barrio_forms_rate_limit', '__return_zero', 11 );
			$this->assertSame( 201, $this->post( self::VALID )->get_status() );
		} finally {
			$_SERVER['REMOTE_ADDR'] = $remote_addr;
		}
	}

	public function test_submissions_are_limited_per_ip(): void {
		$remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
		try {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
			for ( $i = 0; $i < 10; $i++ ) {
				$this->assertSame( 201, $this->post( self::VALID )->get_status() );
			}
			$this->assertSame( 429, $this->post( self::VALID )->get_status() );

			$_SERVER['REMOTE_ADDR'] = '203.0.113.8';
			$this->assertSame( 201, $this->post( self::VALID )->get_status() );

			// Come in GraphQL, il frontend headless con la sua application password ha un IP per tutti i visitatori.
			$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
			$this->assertSame( 429, $this->post( self::VALID )->get_status() );
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
			$this->assertSame( 201, $this->post( self::VALID )->get_status() );
		} finally {
			$_SERVER['REMOTE_ADDR'] = $remote_addr;
		}
	}

	public function test_closed_trashed_and_missing_forms(): void {
		$this->set_status( 'closed' );
		$closed = $this->post( self::VALID );
		$this->set_status( 'trash' );

		$this->assertSame( [ 403, 'barrio_form_closed' ], [ $closed->get_status(), $closed->get_data()['code'] ] );
		$this->assertSame( 404, $this->post( self::VALID )->get_status() );
		$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'POST', '/barrio/v1/forms/999999/entries' ) )->get_status() );
		$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', "/barrio/v1/forms/{$this->form->id}" ) )->get_status() );
	}

	public function test_an_accepted_file_is_stored_privately_with_a_random_name(): void {
		global $wpdb;
		$upload   = self::upload( 'Il mio CV.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n" );
		$response = $this->post( self::VALID, [ 'cv' => $upload ] );

		$this->assertSame( 201, $response->get_status() );
		$file = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE entry_id = %d', Db::table( 'entry_files' ), $this->last_entry()['id'] ), ARRAY_A );
		$this->assertSame( [ 'Il-mio-CV.pdf', 'application/pdf', (string) $upload['size'] ], [ $file['original_name'], $file['mime_type'], $file['size_bytes'] ] );
		$this->assertMatchesRegularExpression( '#^\d{4}/\d{2}/[0-9a-f]{32}$#', $file['stored_path'] );
		$this->assertFileExists( FileStore::dir() . '/' . $file['stored_path'] );
		$this->assertFileDoesNotExist( $upload['tmp_name'] );
		foreach ( [ '.htaccess', 'web.config', 'index.php' ] as $protection ) {
			$this->assertFileExists( FileStore::dir() . "/{$protection}" );
			$this->assertFileExists( FileStore::dir() . '/' . dirname( $file['stored_path'] ) . "/{$protection}", 'The month too, if the server lists folders.' );
		}
		// Il nome del file non è un valore del campo: sta solo in entry_files.
		$this->assertArrayNotHasKey( 'cv', $this->saved( (int) $this->last_entry()['id'] ) );
	}

	public function test_files_that_are_not_allowed_are_rejected(): void {
		$files = self::stored_files();
		foreach ( [
			'php'                 => [ self::upload( 'shell.php', '<?php echo 1;' ), 'This file type is not allowed. Accepted formats: PDF, TXT.' ],
			'allowed by WP only'  => [ self::upload( 'photo.jpg', "\xFF\xD8\xFF\xE0" . str_repeat( 'x', 100 ) ), 'This file type is not allowed. Accepted formats: PDF, TXT.' ],
			'executable as .pdf'  => [ self::upload( 'cv.pdf', "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xFF\xFF\x00\x00\xB8" . str_repeat( "\x00", 100 ) . 'PE' . "\x00\x00" ), 'This file type is not allowed. Accepted formats: PDF, TXT.' ],
			'over the field size' => [ self::upload( 'big.txt', str_repeat( 'x', 2000 ) ), 'The file is too large. Maximum size: 1 KB.' ],
			'over the PHP limit'  => [ [ 'error' => UPLOAD_ERR_INI_SIZE ] + self::upload( 'big.txt', 'x' ), 'The file is too large. Maximum size: 1 KB.' ],
			'empty'               => [ self::upload( 'empty.txt', '' ), 'The file is empty.' ],
		] as $what => [ $upload, $message ] ) {
			$this->assertSame( [ 'cv' => $message ], $this->errors( $this->post( self::VALID, [ 'cv' => $upload ] ) ), $what );
		}
		$this->assertNull( $this->last_entry() );
		$this->assertSame( $files, self::stored_files() );
	}

	// Un PNG chiamato .jpg: per le immagini conta il tipo che WordPress legge nel contenuto, e il nome lo dice.
	public function test_an_image_is_allowed_by_its_content_not_by_its_name(): void {
		$field = static fn( array $extensions ): Field => new Field( 'photo', 'file', [ 'en' => [ 'label' => 'Photo' ] ], false, [ 'extensions' => $extensions ] );
		$png   = self::upload( 'foto.jpg', (string) file_get_contents( DIR_TESTDATA . '/images/test-image-4.png' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( 'This file type is not allowed. Accepted formats: JPG.', FileStore::check( $png, $field( [ 'jpg' ] ) ) );
		$checked = FileStore::check( $png, $field( [ 'jpg', 'png' ] ) );
		$this->assertSame( [ 'foto.png', 'image/png' ], [ $checked['original_name'], $checked['mime_type'] ] );
		wp_delete_file( $png['tmp_name'] );
	}

	// La migrazione 0005: la cartella di prima passa sotto quella con lo slug del plugin, senza archivi e codice.
	public function test_the_old_files_folder_moves_to_the_one_named_after_the_plugin_without_archives_and_code(): void {
		global $wpdb;
		$base = get_temp_dir() . 'barrio-uploads-' . wp_generate_password( 8, false );
		add_filter( 'upload_dir', static fn( array $dirs ): array => [ 'basedir' => $base ] + $dirs );
		$this->post( self::VALID, [ 'cv' => self::upload( 'cv.txt', 'curriculum' ) ] );
		$cv = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 1', Db::table( 'entry_files' ) ), ARRAY_A );
		unset( $cv['id'] );
		// Com'era prima, con un archivio accettato dalle versioni di allora.
		rename( FileStore::dir(), "{$base}/barrio-forms-private" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		file_put_contents( "{$base}/barrio-forms-private/{$cv['stored_path']}-zip", 'PK' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		// E con un tipo che aggiunge il tema, non ancora caricato quando gira la migrazione.
		file_put_contents( "{$base}/barrio-forms-private/{$cv['stored_path']}-p7m", 'firma' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		foreach ( [
			'zip' => 'tools.zip',
			'p7m' => 'contratto.pdf.p7m',
		] as $suffix => $name ) {
			$wpdb->insert(
				Db::table( 'entry_files' ),
				[
					'stored_path'   => "{$cv['stored_path']}-{$suffix}",
					'original_name' => $name,
				] + $cv
			);
		}

		( require dirname( __DIR__, 2 ) . '/modules/forms/migrations/0005_files_folder.php' )();

		$this->assertSame( "{$base}/barrio-suite/forms", FileStore::dir() );
		$this->assertStringEqualsFile( FileStore::dir() . "/{$cv['stored_path']}", 'curriculum' );
		$this->assertFileDoesNotExist( FileStore::dir() . "/{$cv['stored_path']}-zip", 'Archives and code are no longer accepted.' );
		$this->assertStringEqualsFile( FileStore::dir() . "/{$cv['stored_path']}-p7m", 'firma', 'Only archives and code go.' );
		$this->assertFileExists( FileStore::dir() . '/index.php', 'Protected.' );
		$this->assertDirectoryDoesNotExist( "{$base}/barrio-forms-private" );
		$this->rmdir( $base );
		$this->delete_folders( $base );
	}

	public function test_stored_files_are_removed_when_the_entry_cannot_be_saved(): void {
		$files = self::stored_files();
		add_filter( 'barrio_forms_entry_data', static fn( Entry $e ): Entry => new Entry( $e->form_id, 999999, $e->lang, $e->values, $e->files ) );

		try {
			Submission::process( $this->form, [ '_barrio_js' => '1' ] + self::VALID, [ 'cv' => self::upload( 'cv.txt', 'curriculum' ) ] );
			$this->fail( 'The entry should not be saved.' );
		} catch ( InvalidArgumentException ) {
			$this->assertSame( $files, self::stored_files() );
		}
	}

	public function test_the_entry_proves_the_version_the_visitor_saw(): void {
		$a = (int) $this->form->current->id;
		// B: il consenso ha un altro testo, con la stessa chiave.
		$fields = self::replace( self::fields(), new Field( 'privacy', 'consent', [ 'en' => [ 'label' => 'I agree to share my data with partners' ] ], true ) );
		$b      = (int) $this->save( $fields )->current->id;

		// Pagina in cache con A: la registrazione prova il testo che il visitatore ha letto.
		$this->assertSame( 201, $this->post( [ '_barrio_version' => $a ] + self::VALID )->get_status() );
		$this->assertSame( (string) $a, $this->last_entry()['version_id'] );

		// C: solo una traduzione nuova.
		$name = new Field(
			'name',
			'text',
			[
				'en' => [ 'label' => 'Name' ],
				'it' => [ 'label' => 'Nome' ],
			],
			true
		);
		$c    = (int) $this->save( self::replace( $fields, $name ) )->current->id;
		$this->assertSame( 201, $this->post( [ '_barrio_version' => $b ] + self::VALID )->get_status() );
		$this->assertSame( (string) $b, $this->last_entry()['version_id'] );

		// Senza versione, o con la corrente: la corrente.
		foreach ( [ [], [ '_barrio_version' => $c ] ] as $version ) {
			$this->assertSame( 201, $this->post( $version + self::VALID )->get_status() );
			$this->assertSame( (string) $c, $this->last_entry()['version_id'] );
		}

		// Due salvataggi di fila: la pagina in cache da prima mostra ancora A, sostituita da meno di una settimana.
		$this->assertSame( 201, $this->post( [ '_barrio_version' => $a ] + self::VALID )->get_status() );
		$this->assertSame( (string) $a, $this->last_entry()['version_id'] );
	}

	public function test_a_version_that_is_no_longer_accepted_saves_nothing(): void {
		global $wpdb;
		$a = (int) $this->form->current->id;
		// A→B→C, con B di più di una settimana fa: A non ha registrazioni e non c'è più.
		$b = (int) $this->save( self::fields() )->current->id;
		$wpdb->update( Db::table( 'form_versions' ), [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS - 60 ) ], [ 'id' => $b ] );
		$this->save( self::fields() );
		$this->assertNull( FormRepository::version( $a ) );
		$other = FormRepository::create( 'Other', [], [], new FormVersion( self::fields() ) );

		// Eliminata, inesistente o di un altro form.
		foreach ( [ $a, 999999, $other->current->id ] as $version ) {
			$response = $this->post( [ '_barrio_version' => $version ] + self::VALID );
			$this->assertSame(
				[ 409, 'barrio_form_outdated', 'This form has changed. Please reload the page and try again.' ],
				[ $response->get_status(), $response->get_data()['code'], $response->get_data()['message'] ],
				(string) $version
			);
		}
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Db::table( 'entries' ) ) ) );

		// Un form chiuso lo dice prima di tutto.
		$this->set_status( 'closed' );
		$this->assertSame( 403, $this->post( [ '_barrio_version' => $a ] + self::VALID )->get_status() );
	}

	public function test_a_replaced_version_is_accepted_for_a_week_after_it_was_replaced(): void {
		$a = (int) $this->form->current->id;
		// B: un campo obbligatorio nuovo, che la pagina in cache con A non ha.
		$b = (int) $this->save( [ ...self::fields(), new Field( 'phone', 'tel', [ 'en' => [ 'label' => 'Phone' ] ], true ) ] )->current->id;

		$this->assertSame( 201, $this->post( [ '_barrio_version' => $a ] + self::VALID )->get_status() );
		$this->assertSame( (string) $a, $this->last_entry()['version_id'] );
		$this->assertSame( [ 'phone' => 'This field is required.' ], $this->errors( $this->post( [ '_barrio_version' => $b ] + self::VALID ) ) );

		// Una settimana dopo B nessuna cache di pagina mostra più A, che resta per la sua registrazione.
		global $wpdb;
		$wpdb->update( Db::table( 'form_versions' ), [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS - 60 ) ], [ 'id' => $b ] );
		$this->assertSame( 409, $this->post( [ '_barrio_version' => $a ] + self::VALID )->get_status() );
	}

	public function test_the_language_is_the_submitted_one_when_active(): void {
		add_filter( 'barrio_languages', static fn(): array => [ 'it', 'en' ] );

		$this->assertSame( 'Thanks!', $this->post( [ '_barrio_lang' => 'en' ] + self::VALID )->get_data()['message'] );
		$this->assertSame( 'en', $this->last_entry()['lang'] );
		$this->assertSame( 'Grazie!', $this->post( [ '_barrio_lang' => 'fr' ] + self::VALID )->get_data()['message'] );
		$this->assertSame( 'it', $this->last_entry()['lang'] );
	}

	public function test_listeners_get_the_saved_entry_and_their_errors_become_notes(): void {
		global $wpdb;
		$received = null;
		add_action(
			'barrio_forms_after_submission',
			static function ( Entry $entry, Form $form ) use ( &$received ): void {
				$received = [ $entry->id, $form->id ];
				throw new RuntimeException( 'Mailchimp is down.' );
			},
			10,
			2
		);

		$this->assertSame( 201, $this->post( self::VALID )->get_status() );
		$entry = (int) $this->last_entry()['id'];
		$this->assertSame( [ $entry, $this->form->id ], $received );
		$this->assertSame(
			[ 'system', 'error', 'Mailchimp is down.' ],
			array_values( (array) $wpdb->get_row( $wpdb->prepare( 'SELECT source, level, message FROM %i WHERE entry_id = %d', Db::table( 'entry_notes' ), $entry ), ARRAY_A ) )
		);
	}

	public function test_get_returns_the_public_schema(): void {
		$data = rest_do_request( new WP_REST_Request( 'GET', "/barrio/v1/forms/{$this->form->id}" ) )->get_data();

		$this->assertSame( [ $this->form->id, 'active', 'en', $this->form->current->id, 'Send' ], [ $data['id'], $data['status'], $data['lang'], $data['version_id'], $data['submit_label'] ] );
		$this->assertSame( [ 'name', 'email', 'request', 'budget', 'topics', 'areas', 'cv', 'next', 'privacy', 'source' ], array_column( $data['fields'], 'key' ) );
		$this->assertSame(
			[
				[
					'value' => 'info',
					'label' => 'Information',
				],
				[
					'value' => 'quote',
					'label' => 'quote',
				],
			],
			$data['fields'][2]['options']
		);
		$this->assertSame( 'request', $data['fields'][3]['conditions']['rules'][0]['field'] );
		$this->assertTrue( $data['fields'][5]['config']->multiple );
		$this->assertSame( 'I agree to the <a href="/privacy">policy</a>', str_replace( 'alert(1)', '', $data['fields'][8]['label'] ) );
	}

	/** @return list<Field> */
	private static function fields(): array {
		return [
			new Field( 'name', 'text', [ 'en' => [ 'label' => 'Name' ] ], true ),
			new Field(
				'email',
				'email',
				[
					'en' => [
						'label'         => 'Email',
						'error_message' => 'We need your email.',
					],
				],
				true
			),
			new Field(
				'request',
				'radio',
				[
					'en' => [
						'label'   => 'Request',
						'options' => [ 'info' => 'Information' ],
					],
				],
				true,
				[ 'choices' => [ 'info', 'quote' ] ]
			),
			new Field(
				'budget',
				'number',
				[ 'en' => [ 'label' => 'Budget' ] ],
				true,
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
			new Field( 'topics', 'checkbox', [ 'en' => [ 'label' => 'Topics' ] ], false, [ 'choices' => [ 'news', 'events' ] ] ),
			new Field(
				'areas',
				'select',
				[ 'en' => [ 'label' => 'Areas' ] ],
				false,
				[
					'multiple' => true,
					'choices'  => [ 'to', 'mi' ],
				]
			),
			new Field(
				'cv',
				'file',
				[ 'en' => [ 'label' => 'CV' ] ],
				false,
				[
					'extensions'  => [ 'pdf', 'txt' ],
					'max_size_mb' => 0.001,
				]
			),
			// Obbligatorio per errore: un page_break non ha valori e non deve bloccare l'invio.
			new Field( 'next', 'page_break', [ 'en' => [ 'label' => 'Next' ] ], true ),
			new Field( 'privacy', 'consent', [ 'en' => [ 'label' => 'I agree to the <a href="/privacy">policy</a><script>alert(1)</script>' ] ], true ),
			new Field( 'source', 'hidden', [ 'en' => [ 'label' => 'Source' ] ], false, [ 'value' => 'landing' ] ),
		];
	}

	/**
	 * @param list<Field> $fields
	 * @return list<Field>
	 */
	private static function replace( array $fields, Field $with ): array {
		return array_map( static fn( Field $field ): Field => $field->key === $with->key ? $with : $field, $fields );
	}

	/** @param list<Field> $fields La versione nuova, che diventa la corrente. */
	private function save( array $fields ): Form {
		$form = FormRepository::save( $this->form->id, $this->form->current->version, 'Contact', $this->form->i18n, [], new FormVersion( $fields ) );
		$this->assertInstanceOf( Form::class, $form );
		$this->form = $form;
		return $form;
	}

	/**
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $files
	 */
	private function post( array $input, array $files = [] ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', "/barrio/v1/forms/{$this->form->id}/entries" );
		$request->set_body_params( $input + [ '_barrio_js' => '1' ] );
		$request->set_file_params( $files );
		return rest_do_request( $request );
	}

	/** @return array<string, string> */
	private function errors( WP_REST_Response $response ): array {
		$this->assertSame( 422, $response->get_status() );
		return $response->get_data()['data']['fields'];
	}

	/** @return array<string, string|null>|null */
	private function last_entry(): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 1', Db::table( 'entries' ) ), ARRAY_A );
	}

	/** @return array<string, list<string>> */
	private function saved( int $entry ): array {
		global $wpdb;
		$values = [];
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT f.field_key, v.value FROM %i v JOIN %i f ON f.id = v.field_id WHERE v.entry_id = %d ORDER BY f.position, v.position',
				Db::table( 'entry_values' ),
				Db::table( 'form_fields' ),
				$entry
			)
		);
		foreach ( $rows as $row ) {
			$values[ $row->field_key ][] = $row->value;
		}
		return $values;
	}

	private function set_status( string $status ): void {
		global $wpdb;
		$wpdb->update( Db::table( 'forms' ), [ 'status' => $status ], [ 'id' => $this->form->id ] );
		wp_cache_delete( $this->form->id, FormRepository::CACHE_GROUP );
	}

	/** @return array{name: string, type: string, tmp_name: string, error: int, size: int} */
	private static function upload( string $name, string $content ): array {
		$tmp = wp_tempnam( $name );
		file_put_contents( $tmp, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return [
			'name'     => $name,
			'type'     => 'application/octet-stream',
			'tmp_name' => $tmp,
			'error'    => UPLOAD_ERR_OK,
			'size'     => strlen( $content ),
		];
	}

	/** @return list<string> */
	private static function stored_files(): array {
		$dir   = FileStore::dir();
		$files = is_dir( $dir ) ? array_keys( iterator_to_array( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) ) ) ) : [];
		sort( $files );
		return $files;
	}
}
