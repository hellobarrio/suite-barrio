<?php
/**
 * Solo sviluppo: il plugin non carica questo file, lo carica WP-CLI con --require.
 *
 *     npm run form -- dev/example-form.json
 *     npm run seed -- --entries=100000 [--forms=5]
 *     wp --require=dev/cli.php barrio columns seed [--posts=50000] [--users=5000] [--terms=2000]
 *
 * Il primo crea un form da un file JSON nel formato del builder, passando dalla sua REST (serve
 * --user, che npm run form imposta); gli altri due generano dati realistici per misurare le query
 * (docs/database.md): form e registrazioni, oppure le liste grandi del modulo Colonne.
 */

use BarrioSuite\Database\Db;
use BarrioSuite\Forms\Model\Entry;
use BarrioSuite\Forms\Model\Field;
use BarrioSuite\Forms\Model\Form;
use BarrioSuite\Forms\Model\FormVersion;
use BarrioSuite\Forms\Model\Notification;
use BarrioSuite\Forms\Repository\EntryRepository;
use BarrioSuite\Forms\Repository\FormRepository;

WP_CLI::add_command(
	'barrio forms create',
	static function ( array $args ): void {
		$request = new WP_REST_Request( 'POST', '/barrio/v1/forms' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) file_get_contents( $args[0] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$response = rest_do_request( $request );
		if ( $response->is_error() ) {
			$error = $response->as_error();
			// Gli errori di validazione hanno i dettagli per campo nei dati.
			WP_CLI::error( $error->get_error_message() . ' ' . wp_json_encode( $error->get_error_data()['params'] ?? '' ) );
		}
		$id = $response->get_data()['id'];
		WP_CLI::success( "Form {$id} created: [barrio_form id=\"{$id}\"]" );
	}
);

WP_CLI::add_command(
	'barrio forms seed',
	static function ( array $args, array $assoc ): void {
		$forms    = max( 1, (int) ( $assoc['forms'] ?? 5 ) );
		$per_form = intdiv( (int) ( $assoc['entries'] ?? 1000 ), $forms );
		// Testi in italiano e inglese; options è {valore: etichetta}, i valori stanno in config.
		$field    = static function ( string $key, string $type, string $it, string $en, bool $required = false, array $choices = [] ): Field {
			$i18n = [
				'it' => [ 'label' => $it ],
				'en' => [ 'label' => $en ],
			];
			if ( $choices ) {
				$i18n['it']['options'] = array_combine( array_keys( $choices ), array_column( $choices, 0 ) );
				$i18n['en']['options'] = array_combine( array_keys( $choices ), array_column( $choices, 1 ) );
			}
			return new Field( $key, $type, $i18n, $required, $choices ? [ 'choices' => array_keys( $choices ) ] : [] );
		};
		$fields   = [
			$field( 'name', 'text', 'Nome e cognome', 'Full name', true ),
			$field( 'email', 'email', 'Indirizzo email', 'Email address', true ),
			$field(
				'province',
				'select',
				'Provincia',
				'Province',
				false,
				[
					'to' => [ 'Torino', 'Turin' ],
					'cn' => [ 'Cuneo', 'Cuneo' ],
					'at' => [ 'Asti', 'Asti' ],
					'al' => [ 'Alessandria', 'Alessandria' ],
					'mi' => [ 'Milano', 'Milan' ],
					'ge' => [ 'Genova', 'Genoa' ],
				]
			),
			$field(
				'topics',
				'checkbox',
				'Argomenti di interesse',
				'Topics',
				false,
				[
					'news'   => [ 'Notizie', 'News' ],
					'events' => [ 'Eventi', 'Events' ],
					'offers' => [ 'Offerte', 'Offers' ],
					'jobs'   => [ 'Lavora con noi', 'Careers' ],
				]
			),
			$field( 'message', 'textarea', 'Messaggio', 'Message' ),
			$field( 'privacy', 'consent', 'Ho letto l\'<a href="/privacy-policy/">informativa privacy</a>', 'I have read the <a href="/en/privacy-policy/">privacy policy</a>', true ),
		];
		$texts    = [
			'it' => [ 'submit_label' => 'Invia' ],
			'en' => [ 'submit_label' => 'Send' ],
		];
		$notify   = [
			new Notification(
				'Admin',
				(string) get_option( 'admin_email' ),
				[
					'it' => [
						'subject' => 'Nuova richiesta da {{name}}',
						'body'    => '{{all_fields}}',
					],
				],
				'{{email}}'
			),
		];
		$topics   = [ 'news', 'events', 'offers', 'jobs' ];
		$span     = 2 * YEAR_IN_SECONDS;
		$progress = WP_CLI\Utils\make_progress_bar( 'Entries', $forms * $per_form );

		for ( $f = 1; $f <= $forms; $f++ ) {
			$form = FormRepository::create( "Seed form {$f}", $texts, $notify, new FormVersion( $fields ) );
			// Lotti da 1000 in una transazione: un commit (e un fsync) per lotto, non per registrazione.
			foreach ( array_chunk( range( 0, $per_form - 1 ), 1000 ) as $chunk ) {
				Db::transaction(
					static function () use ( &$form, $chunk, $per_form, $field, $fields, $texts, $notify, $topics, $span, $f, $progress ): void {
						foreach ( $chunk as $i ) {
							// A metà, una nuova versione: le registrazioni si dividono su due versioni.
							if ( intdiv( $per_form, 2 ) === $i ) {
								$saved = FormRepository::save( $form->id, $form->current->version, $form->title, $texts, $notify, new FormVersion( [ ...$fields, $field( 'phone', 'tel', 'Telefono', 'Phone' ) ] ) );
								$form  = $saved instanceof Form ? $saved : WP_CLI::error( $saved->get_error_message() );
							}
							$id     = array_column( $form->current->fields, 'id', 'key' );
							$n      = $f * $per_form + $i;
							$picked = $topics;
							shuffle( $picked );
							EntryRepository::create(
								new Entry(
									$form->id,
									(int) $form->current->id,
									random_int( 1, 10 ) <= 7 ? 'it' : 'en',
									[
										$id['name']     => [ "Persona {$n}" ],
										$id['email']    => [ "persona{$n}@example.com" ],
										$id['province'] => [ [ 'to', 'cn', 'at', 'al', 'mi', 'ge' ][ $n % 6 ] ],
										$id['topics']   => array_slice( $picked, 0, random_int( 1, 3 ) ),
										$id['message']  => [ str_repeat( "Messaggio {$n}. ", random_int( 1, 20 ) ) ],
										$id['privacy']  => [ '1' ],
									],
									source_url: home_url( '/contatti/' ),
									// Date crescenti negli ultimi due anni, come le registrazioni vere.
									created_at: gmdate( 'Y-m-d H:i:s', time() - $span + intdiv( $span * $i, $per_form ) ),
								)
							);
							$progress->tick();
						}
					}
				);
			}
		}
		$progress->finish();

		// Le registrazioni vecchie sono già lette; restano da leggere quelle dell'ultimo mese.
		Db::query( 'UPDATE ' . Db::table( 'entries' ) . ' SET is_read = 1 WHERE created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY' );
		Db::query( 'ANALYZE TABLE ' . implode( ', ', array_map( [ Db::class, 'table' ], [ 'entries', 'entry_values', 'form_fields', 'form_versions' ] ) ) );
		WP_CLI::success( sprintf( '%d forms, %d entries.', $forms, $forms * $per_form ) );
	}
);

// Su un sito vuoto: articoli con un meta per formato, salvati come li salva ACF (con il riferimento _nome, e '' per un
// campo svuotato), e gli utenti e le categorie che ne sono autori e termini. In SQL a lotti, perché wp_insert_post() e
// wp_insert_user() su queste quantità durano decine di minuti.
WP_CLI::add_command(
	'barrio columns seed',
	static function ( array $args, array $assoc ): void {
		global $wpdb;
		$posts  = (int) ( $assoc['posts'] ?? 50000 );
		$users  = (int) ( $assoc['users'] ?? 5000 );
		$terms  = (int) ( $assoc['terms'] ?? 2000 );
		$words  = [ 'Torino', 'mostra', 'concerto', 'vino', 'Langhe', 'corso', 'offerta', 'ricetta', 'museo', 'teatro', 'mercato', 'festival' ];
		$topics = [ 'news', 'events', 'offers', 'jobs' ];
		$span   = 5 * YEAR_IN_SECONDS;
		$text   = static fn( int $n ): string => ucfirst( implode( ' ', array_map( static fn(): string => $words[ array_rand( $words ) ], range( 1, random_int( 2, 6 ) ) ) ) ) . " {$n}";
		$date   = static fn(): string => gmdate( 'Ymd', time() - random_int( 0, $span ) );
		$number = static fn(): string => (string) ( random_int( 0, 10000000 ) / 100 );

		// Un INSERT per lotto di 1000 righe; gli id di un INSERT a più righe sono consecutivi.
		$insert = static function ( string $table, array $rows ) use ( $wpdb ): array {
			$ids = [];
			foreach ( array_chunk( $rows, 1000 ) as $chunk ) {
				$columns = array_keys( $chunk[0] );
				$row     = '(' . implode( ',', array_fill( 0, count( $columns ), '%s' ) ) . ')';
				$sql     = 'INSERT INTO %i (' . implode( ',', array_fill( 0, count( $columns ), '%i' ) ) . ') VALUES ' . implode( ',', array_fill( 0, count( $chunk ), $row ) );
				Db::query( $wpdb->prepare( $sql, $table, ...$columns, ...array_merge( ...array_map( 'array_values', $chunk ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- solo segnaposto.
				array_push( $ids, ...range( (int) $wpdb->insert_id, (int) $wpdb->insert_id + count( $chunk ) - 1 ) );
			}
			return $ids;
		};
		// Come ACF: 70% con un valore, 10% svuotati, 20% mai salvati.
		$fields   = static function ( string $id_column, int $id, array $values ): array {
			$rows = [];
			foreach ( $values as $key => $value ) {
				$roll = random_int( 1, 10 );
				if ( $roll <= 8 ) {
					$rows[] = [
						$id_column   => $id,
						'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'meta_value' => $roll <= 7 ? $value : '', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					];
					$rows[] = [
						$id_column   => $id,
						'meta_key'   => "_{$key}", // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'meta_value' => "field_{$key}", // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					];
				}
			}
			return $rows;
		};
		$progress = WP_CLI\Utils\make_progress_bar( 'Rows', $users + 2 * $posts );

		$term_ids = $insert(
			$wpdb->terms,
			array_map(
				static fn( int $n ): array => [
					'name'       => "Categoria {$n}",
					'slug'       => "categoria-{$n}",
					'term_group' => 0,
				],
				range( 1, $terms )
			)
		);
		$taxonomy = $insert(
			$wpdb->term_taxonomy,
			array_map(
				static fn( int $id ): array => [
					'term_id'     => $id,
					'taxonomy'    => 'category',
					'description' => '',
					'parent'      => 0,
					'count'       => 0,
				],
				$term_ids
			)
		);

		$pass     = wp_hash_password( 'password' );
		$user_ids = $insert(
			$wpdb->users,
			array_map(
				static fn( int $n ): array => [
					'user_login'          => "utente{$n}",
					'user_pass'           => $pass,
					'user_nicename'       => "utente{$n}",
					'user_email'          => "utente{$n}@example.com",
					'user_url'            => '',
					'user_registered'     => gmdate( 'Y-m-d H:i:s', time() - random_int( 0, $span ) ),
					'user_activation_key' => '',
					'user_status'         => 0,
					'display_name'        => "Utente {$n}",
				],
				range( 1, $users )
			)
		);
		// Un utente su dieci scrive articoli.
		$authors = [ 1 ];
		$meta    = [];
		foreach ( $user_ids as $n => $id ) {
			$author = 0 === $n % 10;
			if ( $author ) {
				$authors[] = $id;
			}
			$defaults = [
				'nickname'                                => "utente{$id}",
				'first_name'                              => "Nome{$id}",
				'last_name'                               => "Cognome{$id}",
				'description'                             => '',
				'rich_editing'                            => 'true',
				'syntax_highlighting'                     => 'true',
				'comment_shortcuts'                       => 'false',
				'admin_color'                             => 'fresh',
				'use_ssl'                                 => '0',
				'show_admin_bar_front'                    => 'true',
				'locale'                                  => '',
				$wpdb->get_blog_prefix() . 'capabilities' => serialize( [ ( $author ? 'author' : 'subscriber' ) => true ] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- il formato dei meta.
				$wpdb->get_blog_prefix() . 'user_level'   => $author ? '2' : '0',
			];
			foreach ( $defaults as $key => $value ) {
				$meta[] = [
					'user_id'    => $id,
					'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				];
			}
			$progress->tick();
		}
		$insert( $wpdb->usermeta, $meta );

		// Prima tutti gli articoli, poi i meta: le relazioni puntano ad articoli qualsiasi.
		$post_ids = [];
		foreach ( array_chunk( range( 1, $posts ), 1000 ) as $chunk ) {
			$rows = [];
			foreach ( $chunk as $n ) {
				// Date crescenti negli ultimi cinque anni, come gli articoli veri.
				$at     = gmdate( 'Y-m-d H:i:s', time() - $span + intdiv( $span * $n, $posts ) );
				$rows[] = [
					'post_author'           => $authors[ array_rand( $authors ) ],
					'post_date'             => $at,
					'post_date_gmt'         => $at,
					'post_content'          => $text( $n ) . '.',
					'post_title'            => $text( $n ),
					'post_excerpt'          => '',
					'post_status'           => random_int( 1, 10 ) <= 9 ? 'publish' : 'draft',
					'comment_status'        => 'open',
					'ping_status'           => 'open',
					'post_password'         => '',
					'post_name'             => "articolo-{$n}",
					'to_ping'               => '',
					'pinged'                => '',
					'post_modified'         => $at,
					'post_modified_gmt'     => $at,
					'post_content_filtered' => '',
					'post_parent'           => 0,
					'guid'                  => '',
					'menu_order'            => 0,
					'post_type'             => 'post',
					'post_mime_type'        => '',
					'comment_count'         => 0,
				];
				$progress->tick();
			}
			array_push( $post_ids, ...$insert( $wpdb->posts, $rows ) );
		}
		foreach ( array_chunk( $post_ids, 1000 ) as $chunk ) {
			$meta      = [];
			$relations = [];
			foreach ( $chunk as $id ) {
				shuffle( $topics );
				array_push(
					$meta,
					...$fields(
						'post_id',
						$id,
						[
							'seed_number'   => $number(),
							'seed_text'     => $text( $id ),
							'seed_date'     => $date(),
							'seed_choice'   => [ 'to', 'cn', 'at', 'al', 'mi', 'ge' ][ $id % 6 ],
							// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- il formato dei meta.
							'seed_choices'  => serialize( array_slice( $topics, 0, random_int( 1, 3 ) ) ),
							'seed_relation' => serialize( array_map( static fn(): string => (string) $post_ids[ array_rand( $post_ids ) ], range( 1, random_int( 1, 3 ) ) ) ),
							// phpcs:enable
						]
					)
				);
				foreach ( (array) array_rand( $taxonomy, random_int( 1, 2 ) ) as $i ) {
					$relations[] = [
						'object_id'        => $id,
						'term_taxonomy_id' => $taxonomy[ $i ],
						'term_order'       => 0,
					];
				}
				$progress->tick();
			}
			$insert( $wpdb->postmeta, $meta );
			$insert( $wpdb->term_relationships, $relations );
		}
		$progress->finish();

		Db::query( $wpdb->prepare( 'UPDATE %i AS tt SET count = (SELECT COUNT(*) FROM %i AS tr WHERE tr.term_taxonomy_id = tt.term_taxonomy_id) WHERE taxonomy = %s', $wpdb->term_taxonomy, $wpdb->term_relationships, 'category' ) );
		Db::query( $wpdb->prepare( 'ANALYZE TABLE %i, %i, %i, %i, %i, %i, %i, %i', $wpdb->posts, $wpdb->postmeta, $wpdb->users, $wpdb->usermeta, $wpdb->terms, $wpdb->termmeta, $wpdb->term_taxonomy, $wpdb->term_relationships ) );
		wp_cache_flush();
		WP_CLI::success( sprintf( '%d posts, %d users, %d categories.', $posts, $users, $terms ) );
	}
);
