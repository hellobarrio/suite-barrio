<?php

// Le tre fasi di tests/upgrade.sh, con wp eval-file: seed mette dati in ogni modulo della versione pubblicata, save li
// fotografa, compare confronta la fotografia con ciò che resta dopo l'aggiornamento. Solo rotte e classi che c'erano già
// nella 0.1.0, e INSERT per ciò che nasce da Google o da un visitatore: seed gira con il codice vecchio.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride, WordPress.WP.AlternativeFunctions, WordPress.DB.DirectDatabaseQuery -- wp eval-file esegue il file in una funzione, su un sito di prova.

use BarrioSuite\Chatbot\Documents;
use BarrioSuite\Database\Migrator;
use BarrioSuite\Forms\Submission\FileStore;
use BarrioSuite\Modules;

[ $phase, $file ] = $args + [ 1 => '' ];

$call = static function ( string $method, string $route, array $body = [], array $files = [] ): mixed {
	$request = new WP_REST_Request( $method, "/barrio/v1{$route}" );
	$request->set_body_params( $body );
	$request->set_file_params( $files );
	$response = rest_do_request( $request );
	if ( $response->is_error() ) {
		WP_CLI::error( "{$method} {$route}: " . wp_json_encode( $response->get_data() ) );
	}
	return $response->get_data();
};

// Le impostazioni di una rotta con qualche valore cambiato; una rotta che la versione non ha si salta.
$settings = static function ( string $route, array $changes ) use ( $call ): void {
	foreach ( rest_get_server()->get_routes( 'barrio/v1' )[ "/barrio/v1{$route}" ] ?? [] as $handler ) {
		if ( isset( $handler['methods']['PUT'] ) ) {
			$data = array_replace_recursive( $call( 'GET', $route ), $changes );
			$call( 'PUT', $route, $handler['args'] ? array_intersect_key( $data, $handler['args'] ) : $data );
		}
	}
};

$insert = static function ( string $table, array $row ): int {
	global $wpdb;
	$table = "{$wpdb->prefix}barrio_{$table}";
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) && ! $wpdb->insert( $table, $row ) ) {
		WP_CLI::error( "{$table}: {$wpdb->last_error}" );
	}
	return $wpdb->insert_id;
};

$seed = static function () use ( $call, $settings, $insert ): void {
	// Un'email vera non serve, e chi prova può non avere un server.
	add_filter( 'pre_wp_mail', '__return_true' );
	$post  = wp_insert_post(
		[
			'post_title'   => 'Prices',
			'post_content' => '<!-- wp:paragraph --><p>From 10 €.</p><!-- /wp:paragraph -->',
			'post_status'  => 'publish',
		]
	);
	$image = wp_insert_attachment(
		[
			'post_mime_type' => 'image/png',
			'post_title'     => 'Logo',
		],
		'logo.png'
	);
	$start = '2026-01-01T08:00';

	// Le prime versioni accettavano gli archivi: chi ne ha ricevuti non li perde.
	$archives = ! method_exists( FileStore::class, 'allowed' );
	$form     = $call(
		'POST',
		'/forms',
		[
			'title'         => 'Quote',
			'i18n'          => [
				'en' => [
					'submit_label'    => 'Send',
					'success_message' => 'Thanks!',
				],
			],
			'notifications' => [
				[
					'name'       => 'Admin',
					'recipients' => '{{admin_email}}',
					'reply_to'   => '{{email}}',
					'i18n'       => [
						'en' => [
							'subject' => 'From {{name}}',
							'body'    => '{{all_fields}}',
						],
					],
				],
			],
			'fields'        => [
				[
					'key'      => 'name',
					'type'     => 'text',
					'required' => true,
					'i18n'     => [ 'en' => [ 'label' => 'Name' ] ],
				],
				[
					'key'      => 'email',
					'type'     => 'email',
					'required' => true,
					'i18n'     => [ 'en' => [ 'label' => 'Email' ] ],
				],
				[
					'key'    => 'topics',
					'type'   => 'checkbox',
					'config' => [ 'choices' => [ 'a', 'b', 'c' ] ],
					'i18n'   => [
						'en' => [
							'label'   => 'Topics',
							'options' => [
								'a' => 'A',
								'b' => 'B',
								'c' => 'C',
							],
						],
					],
				],
				[
					'key'    => 'file',
					'type'   => 'file',
					'config' => [ 'extensions' => $archives ? [ 'txt', 'zip' ] : [ 'txt' ] ],
					'i18n'   => [ 'en' => [ 'label' => 'File' ] ],
				],
			],
		]
	)['id'];
	$zip      = wp_tempnam( 'drawings.zip' );
	$archive  = new ZipArchive();
	$archive->open( $zip, ZipArchive::OVERWRITE );
	$archive->addFromString( 'drawing.txt', str_repeat( 'Drawing ', 100 ) );
	$archive->close();
	$uploads = [
		'cv.txt'       => 'Curriculum vitae',
		'drawings.zip' => (string) file_get_contents( $zip ),
	];
	if ( ! $archives ) {
		unset( $uploads['drawings.zip'] );
	}
	foreach ( $uploads as $name => $content ) {
		$tmp = wp_tempnam( $name );
		file_put_contents( $tmp, $content );
		$call(
			'POST',
			"/forms/{$form}/entries",
			[
				'name'       => "Zoë “{$name}” 日本",
				'email'      => 'zoe@example.com',
				'topics'     => [ 'a', 'c' ],
				'_barrio_js' => '1',
			],
			[
				'file' => [
					'name'     => $name,
					'type'     => 'application/octet-stream',
					'tmp_name' => $tmp,
					'error'    => UPLOAD_ERR_OK,
					'size'     => strlen( $content ),
				],
			]
		);
	}
	$call( 'POST', '/entries/1/notes', [ 'message' => 'Called back.' ] );
	$call( 'GET', '/entries/1' );
	$integration = $insert(
		'form_integrations',
		[
			'form_id'  => $form,
			'slug'     => 'mailchimp',
			'settings' => '{"status":"pending"}',
		]
	);
	$insert(
		'form_integrations_i18n',
		[
			'integration_id' => $integration,
			'lang'           => 'en',
			'settings'       => '{"audience":"a1"}',
		]
	);
	$call( 'DELETE', '/forms/' . $call( 'POST', "/forms/{$form}/duplicate" )['id'] );
	$settings(
		'/settings',
		[
			'email'   => [
				'footer'       => 'Example Ltd',
				'accent_color' => '#aa0000',
			],
			'privacy' => [ 'retention_days' => 3650 ],
		]
	);

	foreach ( [ 1, 2 ] as $i ) {
		$call(
			'POST',
			'/popups',
			[
				'is_enabled' => 1 === $i,
				'starts_at'  => $start,
				'ends_at'    => null,
				'image_id'   => $image,
				'settings'   => [
					'new_tab' => true,
					'days'    => 7,
				],
				'i18n'       => [
					'en' => [
						'title'        => "Sale {$i}",
						'content'      => '<p>Until <strong>Sunday</strong></p>',
						'button_label' => 'Shop',
						'link_url'     => '/shop/',
					],
				],
			]
		);
		$call(
			'POST',
			'/banners',
			[
				'is_enabled' => 1 === $i,
				'starts_at'  => $start,
				'ends_at'    => null,
				'new_tab'    => false,
				'i18n'       => [
					'en' => [
						'text'     => "Closed on Monday {$i}",
						'link_url' => 'https://example.com/',
					],
				],
			]
		);
		$call(
			'POST',
			'/seo/redirects',
			[
				'source' => "/old-{$i}/",
				'target' => '/new/',
				'code'   => 1 === $i ? 301 : 302,
				'note'   => 'Moved',
			]
		);
	}
	$call(
		'POST',
		'/seo/redirects',
		[
			'source' => '/' . str_repeat( 'è', 700 ),
			'target' => null,
			'code'   => 410,
			'note'   => null,
		]
	);
	$settings(
		'/seo/settings',
		[
			'title'         => [ 'separator' => '|' ],
			'default_image' => $image,
			'organization'  => [
				'type'        => 'Hotel',
				'area_served' => [
					[
						'type' => 'City',
						'name' => 'Milan',
					],
				],
			],
			'llms'          => [ 'post_types' => [ 'post' => 'links' ] ],
		]
	);
	update_post_meta( $post, '_barrio_seo_title', 'Our prices' );
	update_post_meta( $post, '_barrio_seo_description', 'From 10 €' );
	update_term_meta( 1, '_barrio_seo_title', 'News' );

	$settings(
		'/hours',
		[
			'week'       => [
				1 => [
					[
						'open'  => '09:00',
						'close' => '18:00',
					],
				],
			],
			'exceptions' => [
				[
					'from'  => '2026-12-25',
					'to'    => '2026-12-25',
					'hours' => [],
					'note'  => [ 'en' => 'Christmas' ],
				],
			],
		]
	);
	$settings(
		'/company',
		[
			'name'       => 'Example',
			'legal_name' => 'Example Ltd',
			'phone'      => '+44 20 7946 0000',
			'address'    => [
				'street'  => '1 High Street',
				'country' => 'GB',
			],
		]
	);
	$settings(
		'/blocks',
		[
			'openverse'       => false,
			'remote_patterns' => false,
		]
	);
	$settings( '/ordering/settings', [ 'post_types' => [ 'page' ] ] );
	$settings( '/duplicate', [ 'post_types' => [ 'post' => false ] ] );
	$settings(
		'/performance',
		[
			'emoji'        => false,
			'image_format' => 'image/webp',
		]
	);
	$settings( '/alt/settings', [ 'on_upload' => true ] );
	$settings( '/analytics', [ 'property' => 'properties/123456' ] );
	$settings(
		'/smtp',
		[
			'password' => 'secret',
			'smtp'     => [
				'host'       => 'smtp.example.com',
				'username'   => 'info',
				'from_email' => 'info@example.com',
				'from_name'  => 'Example',
			],
		]
	);
	$settings( '/ai', [ 'instructions' => 'Write short sentences.' ] );
	$settings( '/uninstall', [ 'delete_data' => false ] );

	add_role(
		'reception',
		'Reception',
		[
			'read'                  => true,
			'barrio_manage_entries' => true,
			'barrio_view_analytics' => true,
		]
	);
	get_role( 'editor' )->remove_cap( 'barrio_edit_seo' );

	$chat = [
		'user_id'    => 1,
		'title'      => 'Prices',
		'contents'   => '[{"role":"user"}]',
		'messages'   => '[{"role":"user","text":"Prices?"}]',
		'created_at' => '2026-03-01 10:00:00',
		'updated_at' => '2026-03-01 10:01:00',
	];
	$chat = $insert( 'agents_chats', $chat );
	$insert(
		'agents_embeddings',
		[
			'chat_id'    => $chat,
			'message'    => 0,
			'start'      => 0,
			'length'     => 7,
			'model'      => 'embedding-1',
			'embedding'  => "\x00\x01\xfe\xff",
			'created_at' => '2026-03-01 10:00:00',
		]
	);
	$insert(
		'agents_log',
		[
			'user_id'     => 1,
			'channel'     => 'whatsapp',
			'ability'     => 'barrio-suite/content-update',
			'status'      => 'ok',
			'object_type' => 'post',
			'object_id'   => $post,
			'summary'     => 'Prices',
			'revert'      => '[{"title":"Price"}]',
			'created_at'  => '2026-03-01 10:00:00',
		]
	);
	$insert(
		'ai_usage',
		[
			'day'           => '2026-03-01',
			'feature'       => 'chatbot',
			'requests'      => 5,
			'automatic'     => 1,
			'unanswered'    => 2,
			'input_tokens'  => 900,
			'output_tokens' => 90,
		]
	);
	$insert(
		'columns',
		[
			'list_key'   => 'post/post',
			'column_key' => 'title',
			'position'   => 0,
			'label'      => 'Headline',
		]
	);
	$dates = [
		'created_at' => '2026-03-01 10:00:00',
		'updated_at' => '2026-03-01 10:00:00',
	];
	$text  = $insert(
		'chatbot_sources',
		[
			'type'    => 'text',
			'title'   => 'Parking',
			'content' => 'Free parking behind the shop.',
			'context' => 'Where to park',
		] + $dates
	);
	$insert(
		'chatbot_sources',
		[
			'type'    => 'post',
			'post_id' => $post,
			'lang'    => 'en',
		] + $dates
	);
	$insert(
		'chatbot_chunks',
		[
			'source_id' => $text,
			'position'  => 0,
			'text'      => 'Free parking behind the shop.',
			'model'     => 'embedding-1',
			'embedding' => "\x00\x01\xfe\xff",
		]
	);
	$insert(
		'chatbot_conversations',
		[
			'token'      => md5( 'a' ),
			'lang'       => 'en',
			'messages'   => '[{"role":"user","text":"Where do I park?"}]',
			'unanswered' => 1,
		] + $dates
	);
	if ( class_exists( Documents::class ) ) {
		$name = md5( 'price-list' ) . '.txt';
		wp_mkdir_p( Documents::dir() );
		file_put_contents( Documents::dir() . "/{$name}", 'Price list' );
		$insert(
			'chatbot_sources',
			[
				'type'    => 'file',
				'title'   => 'Price list',
				'file'    => $name,
				'page'    => 1,
				'content' => 'Price list',
			] + $dates
		);
	}
};

/** @return array<string, array<int|string, mixed>> Tabelle, opzioni, meta, permessi e file, per confrontarli. */
$snapshot = static function (): array {
	global $wpdb;
	$prefix = "{$wpdb->prefix}barrio_";
	$like   = $wpdb->esc_like( 'barrio_' ) . '%';
	// I vettori non sono testo, e in JSON si perderebbero.
	$text   = static fn( ?string $value ): ?string => null === $value || mb_check_encoding( $value, 'UTF-8' ) ? $value : bin2hex( $value );
	$tables = [];
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ) as $table ) {
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $table ), ARRAY_A ) as $row ) {
			$tables[ substr( $table, strlen( $prefix ) ) ][] = array_map( $text, $row );
		}
		$tables[ substr( $table, strlen( $prefix ) ) ] ??= [];
	}
	$options = [];
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s", $like, '%db\_version' ) ) as $option ) {
		$options[ $option ] = get_option( $option );
	}
	$meta = [];
	foreach ( [ 'post', 'term', 'user' ] as $type ) {
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE meta_key LIKE %s', $wpdb->{"{$type}meta"}, '%barrio%' ), ARRAY_A ) as $row ) {
			$meta[ "{$type} {$row["{$type}_id"]} {$row['meta_key']}" ] = $row['meta_value'];
		}
	}
	$files = [];
	foreach ( $tables['entry_files'] as $row ) {
		$files[ $row['original_name'] ] = FileStore::dir() . "/{$row['stored_path']}";
	}
	foreach ( array_filter( array_column( $tables['chatbot_sources'] ?? [], 'file' ) ) as $name ) {
		$files[ $name ] = Documents::dir() . "/{$name}";
	}
	return [
		'tables'  => $tables,
		'options' => $options,
		'meta'    => $meta,
		'caps'    => array_map( static fn( array $role ): array => array_filter( $role['capabilities'], static fn( string $cap ): bool => str_starts_with( $cap, 'barrio_' ), ARRAY_FILTER_USE_KEY ), wp_roles()->roles ),
		'files'   => array_map( static fn( string $path ): ?string => is_file( $path ) ? md5_file( $path ) : null, $files ),
	];
};

// Tutto ciò che c'era, com'era: di più ce ne può essere.
$lost = static function ( mixed $before, mixed $after, string $path ) use ( &$lost ): array {
	if ( ! is_array( $before ) || ! is_array( $after ) ) {
		return $before === $after ? [] : [ "{$path}: " . wp_json_encode( $before ) . ' → ' . wp_json_encode( $after ) ];
	}
	$found = [];
	foreach ( $before as $key => $value ) {
		array_push( $found, ...( array_key_exists( $key, $after ) ? $lost( $value, $after[ $key ], "{$path}.{$key}" ) : [ "{$path}.{$key}: " . wp_json_encode( $value ) . ' is missing' ] ) );
	}
	return $found;
};

$errors = [];
if ( 'seed' === $phase ) {
	$seed();
} elseif ( 'save' === $phase ) {
	$before = $snapshot();
	// Una tabella o un file che mancano già qui non proverebbero niente.
	foreach ( [ 'tables', 'files' ] as $kind ) {
		foreach ( array_keys( array_filter( $before[ $kind ], static fn( mixed $value ): bool => ! $value ) ) as $name ) {
			$errors[] = "No data in {$kind}.{$name}: add it to tests/upgrade.php.";
		}
	}
	file_put_contents( $file, wp_json_encode( $before ) );
} else {
	$before = json_decode( (string) file_get_contents( $file ), true );
	$after  = json_decode( (string) wp_json_encode( $snapshot() ), true );
	$errors = $lost( $before, $after, '' );
	// Un permesso tolto a un ruolo non torna con l'aggiornamento; quelli nuovi delle versioni dopo sì.
	$known = array_merge( ...array_values( $before['caps'] ) );
	foreach ( $after['caps'] as $role => $caps ) {
		foreach ( array_diff_key( array_intersect_key( $caps, $known ), $before['caps'][ $role ] ?? [] ) as $cap => $has ) {
			$errors[] = "caps.{$role}.{$cap}: came back";
		}
	}
	foreach ( $before['tables'] as $table => $rows ) {
		if ( count( $rows ) !== count( $after['tables'][ $table ] ?? [] ) ) {
			$errors[] = "tables.{$table}: " . count( $rows ) . ' → ' . count( $after['tables'][ $table ] ?? [] ) . ' rows';
		}
	}
	foreach ( [ 'core' => new Migrator( 'core', WP_PLUGIN_DIR . '/barrio-suite/migrations' ) ] + array_map( [ Modules::class, 'migrator' ], array_combine( array_keys( Modules::ALL ), array_keys( Modules::ALL ) ) ) as $module => $migrator ) {
		if ( ! $migrator->is_current() ) {
			$errors[] = "{$module}: not migrated";
		}
	}
	// I dati vecchi, letti dal codice nuovo.
	foreach ( [ '/forms', '/forms/1/entries', '/entries/1', '/popups', '/banners', '/seo/redirects', '/seo/settings', '/hours', '/company', '/modules' ] as $route ) {
		$call( 'GET', $route );
	}
}
if ( $errors ) {
	WP_CLI::error( "{$phase}:\n" . implode( "\n", $errors ) );
}
if ( 'compare' === $phase ) {
	WP_CLI::success( count( $before['tables'], COUNT_RECURSIVE ) - count( $before['tables'] ) . ' values, ' . count( $before['options'] ) . ' options, ' . count( $before['files'] ) . ' files: everything is still here.' );
}
