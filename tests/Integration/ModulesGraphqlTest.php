<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Banners\BannerRepository;
use BarrioSuite\Chatbot\Knowledge;
use BarrioSuite\Crypto;
use BarrioSuite\Database\Db;
use BarrioSuite\Popups\PopupRepository;
use WP_Locale_Switcher;
use WP_UnitTestCase;

// Popup, banner, orari, dati aziendali e chatbot in barrio-suite-wpgraphql. Gira solo con WPGraphQL, come WpGraphqlTest.
final class ModulesGraphqlTest extends WP_UnitTestCase {

	// Le query di hello_standard (lib/data/queries, lib/fragments.ts), con i nomi del foglio di porting.
	private const GET_POPUP = 'query hbPopup($language: String = "it") {
		hbPopup(language: $language) {
			databaseId title content
			link { url title target }
			image { node { ...MediaItemFragment } }
		}
	}
	fragment MediaItemFragment on MediaItem { altText title sourceUrl mediaDetails { width height } }';

	private const GET_BANNER = 'query hbBanner($language: String = "it") {
		hbBanner(language: $language) { text link { url target } }
	}';

	private const GET_HOURS = 'query getOpeningHours($language: String) {
		hbOpeningHours(language: $language) { syncedAt currentWeek { day slots isClosed } }
	}';

	// Tutti i campi di getInfoAzienda tranne sitoWeb, nello stesso ordine; la sede operativa è la prima di offices.
	private const GET_COMPANY = '{
		hbCompanyInfo {
			address { postalCode locality mapsUrl region street }
			offices { postalCode locality mapsUrl region street }
			profiles { network url }
			shareCapital mobile taxCode invoiceCode email privacyEmail vatId certifiedEmail legalName registrationNumber phone
		}
	}';

	// Il chatbot di hello_standard (Chatbot nel foglio di porting).
	private const GET_CHATBOT = 'query hbChatbot($language: String = "it") {
		hbChatbot(language: $language) { name welcome notice isFloating }
	}';

	private const ASK_CHATBOT = 'mutation askChatbot($input: HbAskChatbotInput!) {
		hbAskChatbot(input: $input) { type text links { title url } contact { label url target } token }
	}';

	private const TEXTS = [
		'name'       => 'Assistente',
		'welcome'    => 'Ciao!',
		'unknown'    => 'Non ho questa informazione.',
		'notice'     => 'Non scrivere dati personali.',
		'link_label' => 'Scrivici',
		'link_url'   => 'http://example.org/contatti/',
	];

	// I campi che il prototipo non aveva.
	private const NEW_POPUP = '{ hbPopup { content days startsAt endsAt } }';

	private const NEW_BANNER = '{ hbBanner { startsAt endsAt } }';

	private const NEW_HOURS = 'query ($language: String) {
		hbOpeningHours(language: $language) {
			source
			currentWeek { periods { opens closes } }
			regularWeek { day slots periods { opens closes } isClosed }
			specialDays { startDate endDate note slots periods { opens closes } isClosed }
		}
	}';

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WPGraphQL' ) ) {
			$this->markTestSkipped( 'Needs WPGraphQL (WP_GRAPHQL=1).' );
		}
		update_option( 'timezone_string', 'Europe/Rome' );
		add_filter( 'barrio_languages', static fn(): array => [ 'it', 'en' ] );
		\WPGraphQL::clear_schema();
	}

	public function tear_down(): void {
		if ( class_exists( 'WPGraphQL' ) ) {
			\WPGraphQL::clear_schema();
		}
		parent::tear_down();
	}

	// La fotografia dello schema, stampata con WpGraphqlTest::sdl().
	public function test_the_schema_matches_the_snapshot(): void {
		$this->assertStringEqualsFile(
			dirname( __DIR__ ) . '/fixtures/wpgraphql-modules-schema.txt',
			WpGraphqlTest::sdl(
				[
					'RootQuery'    => [ 'hbBanner', 'hbChatbot', 'hbCompanyInfo', 'hbOpeningHours', 'hbPopup' ],
					'RootMutation' => [ 'hbAskChatbot' ],
				]
			)
		);
	}

	public function test_without_the_modules_nothing_is_registered(): void {
		// barrio_<modulo>_loaded non parte con il modulo spento (ModulesTest). Tutti prima del primo schema:
		// WPGraphQL ricorda i campi registrati, in graphql_register_types_late, fino alla fine del test.
		$fields = [
			'popups'  => 'hbPopup',
			'banners' => 'hbBanner',
			'hours'   => 'hbOpeningHours',
			'company' => 'hbCompanyInfo',
			'chatbot' => 'hbChatbot',
		];
		foreach ( array_keys( $fields ) as $module ) {
			remove_action( 'graphql_register_types', "barrio_wpgraphql_register_{$module}", 9 );
		}
		$root = \WPGraphQL::get_schema()->getType( 'RootQuery' );
		$this->assertSame( [], array_filter( $fields, [ $root, 'hasField' ] ) );

		foreach ( array_keys( $fields ) as $module ) {
			do_action( "barrio_{$module}_loaded" );
		}
		\WPGraphQL::clear_schema();
		$root = \WPGraphQL::get_schema()->getType( 'RootQuery' );
		$this->assertSame( $fields, array_filter( $fields, [ $root, 'hasField' ] ) );
	}

	public function test_the_popup_is_the_one_of_the_site_in_the_requested_language(): void {
		$this->assertNull( $this->query( self::GET_POPUP )['hbPopup'] );

		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		update_post_meta( $image, '_wp_attachment_image_alt', 'Una canola' );
		$older = $this->popup( 'Sempre', null );
		$id    = $this->popup( 'Newsletter', $image, null, '2030-01-31 23:00:00' );
		// Programmato: non è ancora quello del sito.
		$this->popup( 'Domani', null, gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );
		$this->popup( 'Scaduto', null, '2020-01-01 00:00:00', '2020-02-01 00:00:00' );

		$popup = $this->query( self::GET_POPUP )['hbPopup'];
		$this->assertSame( $id, $popup['databaseId'] );
		$this->assertSame( 'Newsletter', $popup['title'] );
		// Gli shortcode li sa mostrare solo WordPress, tranne il form, che separa il frontend (senza il paragrafo).
		$this->assertSame( '<p>Iscriviti alla <strong>newsletter</strong>.</p>[barrio_form id="1"]', $popup['content'] );
		$this->assertSame(
			[
				'url'    => 'https://example.org/newsletter/',
				'title'  => 'Iscriviti',
				'target' => '_blank',
			],
			$popup['link']
		);
		$this->assertSame( 'Una canola', $popup['image']['node']['altText'] );
		$this->assertSame( wp_get_attachment_url( $image ), $popup['image']['node']['sourceUrl'] );
		$this->assertSame(
			[
				'content'  => $popup['content'],
				'days'     => 7,
				'startsAt' => null,
				'endsAt'   => '2030-01-31T23:00:00+00:00',
			],
			$this->query( self::NEW_POPUP )['hbPopup']
		);

		// Senza il modulo Form lo shortcode è vuoto (Plugin::boot()) e dal testo sparisce, come nel sito.
		$shortcode = $GLOBALS['shortcode_tags']['barrio_form'];
		add_shortcode( 'barrio_form', '__return_empty_string' );
		$content = $this->query( self::NEW_POPUP )['hbPopup']['content'];
		add_shortcode( 'barrio_form', $shortcode );
		$this->assertSame( '<p>Iscriviti alla <strong>newsletter</strong>.</p>', $content );

		// In inglese: il pulsante senza testo ha quello standard della lingua.
		$english = $this->query( self::GET_POPUP, [ 'language' => 'en' ] )['hbPopup'];
		$this->assertSame( 'Newsletter (en)', $english['title'] );
		$this->assertSame( 'Learn more', $english['link']['title'] );
		// Una lingua non attiva è la principale.
		$this->assertSame( 'Newsletter', $this->query( self::GET_POPUP, [ 'language' => 'fr' ] )['hbPopup']['title'] );

		// Un'immagine eliminata non c'è più; spento il più recente, torna quello di prima.
		wp_delete_attachment( $image, true );
		$this->assertNull( $this->query( self::GET_POPUP )['hbPopup']['image'] );
		PopupRepository::set_enabled( false, $id );
		$popup = $this->query( self::GET_POPUP )['hbPopup'];
		$this->assertSame( [ $older, null, null ], [ $popup['databaseId'], $popup['link'], $popup['image'] ] );
	}

	public function test_the_banner_is_the_one_of_the_site_in_the_requested_language(): void {
		$this->assertNull( $this->query( self::GET_BANNER )['hbBanner'] );
		$banner = static fn( string $text, bool $new_tab, ?string $starts_at = null ): int|\WP_Error => BannerRepository::save(
			null,
			[
				'is_enabled' => true,
				'new_tab'    => $new_tab,
				'starts_at'  => $starts_at,
				'ends_at'    => null,
				'i18n'       => [
					'it' => [
						'text'     => $text,
						'link_url' => null,
					],
					'en' => [
						'text'     => "{$text} (en)",
						'link_url' => '/en/sale/',
					],
				],
			]
		);
		$banner( 'Spedizione gratuita', false );
		$banner( 'Saldi', true, '2026-01-10 08:30:00' );
		$off = $banner( 'Spento', false );
		$this->assertIsInt( $off );
		BannerRepository::set_enabled( false, $off );
		// Programmato: è il più recente, ma non è ancora quello del sito.
		$banner( 'Domani', false, gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );

		$this->assertSame(
			[
				'text' => 'Saldi',
				'link' => null,
			],
			$this->query( self::GET_BANNER )['hbBanner']
		);
		$this->assertSame(
			[
				'text' => 'Saldi (en)',
				'link' => [
					'url'    => '/en/sale/',
					'target' => '_blank',
				],
			],
			$this->query( self::GET_BANNER, [ 'language' => 'en' ] )['hbBanner']
		);
		$this->assertSame(
			[
				'startsAt' => '2026-01-10T08:30:00+00:00',
				'endsAt'   => null,
			],
			$this->query( self::NEW_BANNER )['hbBanner']
		);
	}

	public function test_the_week_starts_on_monday_with_the_special_days_of_the_next_7_days(): void {
		$empty = [
			'syncedAt'    => null,
			'currentWeek' => [],
		];
		$this->assertSame( $empty, $this->query( self::GET_HOURS )['hbOpeningHours'], 'Without hours, no week of closed days.' );
		$this->assertSame(
			[ [], [] ],
			array_values(
				array_intersect_key(
					$this->query( self::NEW_HOURS )['hbOpeningHours'],
					[
						'regularWeek' => 0,
						'specialDays' => 0,
					]
				)
			)
		);

		$slot     = static fn( string $open, string $close ): array => [
			'open'  => $open,
			'close' => $close,
		];
		$week     = array_fill( 1, 5, [ $slot( '09:00', '13:00' ), $slot( '15:30', '19:00' ) ] );
		$week[6]  = [ $slot( '20:00', '02:00' ) ];
		$week[7]  = [];
		$tomorrow = current_datetime()->modify( '+1 day' );
		$later    = current_datetime()->modify( '+8 days' );
		$special  = static fn( \DateTimeImmutable $date, array $hours ): array => [
			'from'  => $date->format( 'Y-m-d' ),
			'to'    => $date->format( 'Y-m-d' ),
			'hours' => $hours,
			'note'  => [ 'it' => 'Festa' ],
		];
		update_option(
			'barrio_hours',
			[
				'source'     => 'google',
				'place_id'   => 'ChIJ-trattoria',
				'week'       => $week,
				// Domani chiuso; fra 8 giorni è fuori dalla settimana.
				'exceptions' => [ $special( $tomorrow, [] ), $special( $later, [ $slot( '00:00', '00:00' ) ] ) ],
				'google'     => [
					'synced_at' => strtotime( '2026-03-02 02:05:00 UTC' ),
					'name'      => 'Trattoria Mario',
					'error'     => '',
				],
			]
		);

		$hours = $this->query( self::GET_HOURS, [ 'language' => 'it' ] )['hbOpeningHours'];
		$this->assertSame( '2026-03-02T02:05:00+00:00', $hours['syncedAt'] );
		$this->assertSame( [ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' ], array_column( $hours['currentWeek'], 'day' ) );
		$expected                                   = [
			1 => [ '09:00 - 13:00', '15:30 - 19:00' ],
			2 => [ '09:00 - 13:00', '15:30 - 19:00' ],
			3 => [ '09:00 - 13:00', '15:30 - 19:00' ],
			4 => [ '09:00 - 13:00', '15:30 - 19:00' ],
			5 => [ '09:00 - 13:00', '15:30 - 19:00' ],
			6 => [ '20:00 - 02:00' ],
			7 => [],
		];
		$expected[ (int) $tomorrow->format( 'N' ) ] = [];
		$this->assertSame( array_values( $expected ), array_column( $hours['currentWeek'], 'slots' ) );
		$this->assertSame( array_map( static fn( array $slots ): bool => ! $slots, array_values( $expected ) ), array_column( $hours['currentWeek'], 'isClosed' ) );

		// In inglese le ore sono di 12: un giorno feriale che non sia domani, e il sabato.
		$english = $this->query( self::GET_HOURS, [ 'language' => 'en' ] )['hbOpeningHours']['currentWeek'];
		$weekday = 1 === (int) $tomorrow->format( 'N' ) ? 2 : 1;
		$this->assertSame( [ '9:00 AM - 1:00 PM', '3:30 PM - 7:00 PM' ], $english[ $weekday - 1 ]['slots'] );
		if ( 6 !== (int) $tomorrow->format( 'N' ) ) {
			$this->assertSame( [ '8:00 PM - 2:00 AM' ], $english[5]['slots'] );
		}

		// I campi nuovi: le ore da leggere, la settimana senza i giorni speciali, i giorni speciali con le date e le note.
		$hours   = $this->query( self::NEW_HOURS, [ 'language' => 'en' ] )['hbOpeningHours'];
		$periods = static fn( array $slots ): array => array_map(
			static fn( array $slot ): array => [
				'opens'  => $slot['open'],
				'closes' => $slot['close'],
			],
			$slots
		);
		$normal  = array_column( $hours['regularWeek'], 'periods' );
		$this->assertSame( 'GOOGLE', $hours['source'] );
		$this->assertSame( array_values( array_map( $periods, $week ) ), $normal, 'Tomorrow too, with its usual hours.' );
		$this->assertSame( [ '8:00 PM - 2:00 AM' ], $hours['regularWeek'][5]['slots'] );
		$this->assertSame( [], $hours['currentWeek'][ (int) $tomorrow->format( 'N' ) - 1 ]['periods'] );
		$this->assertSame(
			[
				[
					'startDate' => $tomorrow->format( 'Y-m-d' ),
					'endDate'   => $tomorrow->format( 'Y-m-d' ),
					'note'      => 'Festa',
					'slots'     => [],
					'periods'   => [],
					'isClosed'  => true,
				],
				[
					'startDate' => $later->format( 'Y-m-d' ),
					'endDate'   => $later->format( 'Y-m-d' ),
					'note'      => 'Festa',
					'slots'     => [ '12:00 AM - 12:00 AM' ],
					'periods'   => $periods( [ $slot( '00:00', '00:00' ) ] ),
					'isClosed'  => false,
				],
			],
			$hours['specialDays'],
			'The note of the main language when English has none.'
		);

		// Scritti a mano: nessun aggiornamento da Google.
		update_option( 'barrio_hours', [ 'source' => 'manual' ] + get_option( 'barrio_hours' ) );
		$this->assertNull( $this->query( self::GET_HOURS )['hbOpeningHours']['syncedAt'] );
		$this->assertSame( 'MANUAL', $this->query( self::NEW_HOURS )['hbOpeningHours']['source'] );
	}

	public function test_the_days_are_in_the_requested_language_with_a_capital_letter(): void {
		update_option(
			'barrio_hours',
			[
				'week' => array_fill(
					1,
					7,
					[
						[
							'open'  => '00:00',
							'close' => '00:00',
						],
					]
				),
			]
		);
		// WordPress passa solo ai locale installati: qui si finge che ci sia l'italiano, con i giorni minuscoli.
		$switcher = $GLOBALS['wp_locale_switcher'];
		add_filter( 'get_available_languages', static fn(): array => [ 'it_IT' ] );
		$GLOBALS['wp_locale_switcher'] = new WP_Locale_Switcher(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- globale di WordPress.
		$GLOBALS['wp_locale_switcher']->init();
		add_filter( 'barrio_locale', static fn( string $locale, string $lang ): string => 'it' === $lang ? 'it_IT' : 'en_US', 10, 2 );
		add_filter( 'gettext', static fn( string $translation, string $text, string $domain ): string => 'it_IT' === get_locale() && 'default' === $domain && 'Monday' === $text ? 'lunedì' : $translation, 10, 3 );
		try {
			$monday = $this->query( self::GET_HOURS, [ 'language' => 'it' ] )['hbOpeningHours']['currentWeek'][0];
			$this->assertSame(
				[
					'day'      => 'Lunedì',
					'slots'    => [ '00:00 - 00:00' ],
					'isClosed' => false,
				],
				$monday
			);
			$this->assertSame( 'Monday', $this->query( self::GET_HOURS, [ 'language' => 'en' ] )['hbOpeningHours']['currentWeek'][0]['day'] );
			$this->assertSame( 'en_US', get_locale() );
		} finally {
			$GLOBALS['wp_locale_switcher'] = $switcher; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- globale di WordPress.
		}
	}

	public function test_the_company_details_are_the_ones_of_the_block(): void {
		$this->assertSame(
			[
				'address'            => null,
				'offices'            => [],
				'profiles'           => [],
				'shareCapital'       => null,
				'mobile'             => null,
				'taxCode'            => null,
				'invoiceCode'        => null,
				'email'              => null,
				'privacyEmail'       => null,
				'vatId'              => null,
				'certifiedEmail'     => null,
				'legalName'          => null,
				'registrationNumber' => null,
				'phone'              => null,
			],
			$this->query( self::GET_COMPANY )['hbCompanyInfo']
		);

		$office = [
			'street'      => 'Via Roma 1',
			'postal_code' => '80100',
			'locality'    => 'Napoli',
			'region'      => 'NA',
			'country'     => 'IT',
			'maps_url'    => '',
		];
		update_option(
			'barrio_company',
			[
				'name'                => 'Trattoria Mario',
				'vat_id'              => 'IT01234567890',
				'tax_code'            => '01234567890',
				'registration_number' => 'NA-123456',
				'share_capital'       => '10.000 € i.v.',
				'invoice_code'        => 'ABC1234',
				'phone'               => '081 1234567',
				'mobile'              => '333 1234567',
				'email'               => 'info@trattoriamario.it',
				'certified_email'     => 'trattoriamario@pec.it',
				'privacy_email'       => 'privacy@trattoriamario.it',
				'address'             => $office,
				'offices'             => [
					[
						'street'   => 'Via Toledo 2',
						'maps_url' => 'https://maps.app.goo.gl/abc',
					] + $office,
				],
				'profiles'            => [
					'https://www.facebook.com/trattoriamario',
					'https://m.facebook.com/trattoriamario',
					'https://it.linkedin.com/company/trattoriamario',
					'https://twitter.com/trattoriamario',
					'https://x.com/trattoriamario',
					'https://youtu.be/abc',
					'https://t.me/trattoriamario',
					'https://wa.me/393331234567',
					'https://www.threads.net/@trattoriamario',
					'https://pinterest.it/trattoriamario',
					'https://www.tripadvisor.it/Restaurant_Review-trattoriamario',
					'https://box.com/trattoriamario',
				],
			]
		);
		$company = $this->query( self::GET_COMPANY )['hbCompanyInfo'];
		$this->assertSame( 'Trattoria Mario', $company['legalName'], 'Without a company name, the name.' );
		$this->assertSame(
			[
				'postalCode' => '80100',
				'locality'   => 'Napoli',
				'mapsUrl'    => null,
				'region'     => 'NA',
				'street'     => 'Via Roma 1',
			],
			$company['address']
		);
		$this->assertSame( [ 'Via Toledo 2', 'https://maps.app.goo.gl/abc' ], [ $company['offices'][0]['street'], $company['offices'][0]['mapsUrl'] ] );
		$this->assertSame(
			[ 'facebook', 'facebook', 'linkedin', 'x', 'x', 'youtube', 'telegram', 'whatsapp', 'threads', 'pinterest', null, null ],
			array_column( $company['profiles'], 'network' )
		);
		$this->assertSame( 'https://www.tripadvisor.it/Restaurant_Review-trattoriamario', $company['profiles'][10]['url'] );
		$this->assertSame(
			[ '10.000 € i.v.', '333 1234567', '01234567890', 'ABC1234', 'info@trattoriamario.it', 'privacy@trattoriamario.it', 'IT01234567890', 'trattoriamario@pec.it', 'NA-123456', '081 1234567' ],
			array_values( array_diff_key( $company, array_flip( [ 'address', 'offices', 'profiles', 'legalName' ] ) ) )
		);
		$this->assertSame(
			[
				'name'    => 'Trattoria Mario',
				'address' => [ 'country' => 'IT' ],
			],
			$this->query( '{ hbCompanyInfo { name address { country } } }' )['hbCompanyInfo']
		);

		update_option( 'barrio_company', [ 'address' => [ 'name' => 'Head office' ] + $office ] + get_option( 'barrio_company' ) );
		$this->assertSame(
			[
				'address' => [ 'name' => 'Head office' ],
				'offices' => [ [ 'name' => null ] ],
			],
			$this->query( '{ hbCompanyInfo { address { name } offices { name } } }' )['hbCompanyInfo'],
			'The name of an office, null without one.'
		);

		$contacts = '{ hbCompanyInfo { address { phones { label value } emails { label value } } } }';
		$this->assertSame(
			[
				'phones' => [],
				'emails' => [],
			],
			$this->query( $contacts )['hbCompanyInfo']['address'],
			'Without contacts, empty lists.'
		);
		update_option(
			'barrio_company',
			[
				'address' => [
					'phones' => [
						[
							'label' => '',
							'value' => '+39 011.48.13.111',
						],
						[
							'label' => 'Sales',
							'value' => '+39 011.48.13.133',
						],
					],
					'emails' => [
						[
							'label' => '',
							'value' => 'torino@trattoriamario.it',
						],
					],
				] + $office,
			] + get_option( 'barrio_company' )
		);
		$this->assertSame(
			[
				'phones' => [
					[
						'label' => null,
						'value' => '+39 011.48.13.111',
					],
					[
						'label' => 'Sales',
						'value' => '+39 011.48.13.133',
					],
				],
				'emails' => [
					[
						'label' => null,
						'value' => 'torino@trattoriamario.it',
					],
				],
			],
			$this->query( $contacts )['hbCompanyInfo']['address']
		);
	}

	public function test_the_chatbot_is_the_one_of_the_site_in_the_requested_language(): void {
		$this->assertNull( $this->query( self::GET_CHATBOT )['hbChatbot'], 'Off.' );
		update_option(
			'barrio_chatbot',
			[
				'enabled'  => true,
				'floating' => false,
				'texts'    => [
					'it' => self::TEXTS,
					'en' => [ 'name' => 'Assistant' ] + array_fill_keys( array_keys( self::TEXTS ), '' ),
				],
			]
		);
		$this->assertNull( $this->query( self::GET_CHATBOT )['hbChatbot'], 'Without the AI of Google.' );

		$this->ready();
		$this->assertSame(
			[
				'name'       => 'Assistente',
				'welcome'    => 'Ciao!',
				'notice'     => 'An AI answers. Non scrivere dati personali.',
				'isFloating' => false,
			],
			$this->query( self::GET_CHATBOT )['hbChatbot']
		);
		$english = $this->query( self::GET_CHATBOT, [ 'language' => 'en' ] )['hbChatbot'];
		$this->assertSame( [ 'Assistant', 'Ciao!' ], [ $english['name'], $english['welcome'] ], 'An empty text is the one of the main language.' );
		$this->assertSame( 'Assistente', $this->query( self::GET_CHATBOT, [ 'language' => 'de' ] )['hbChatbot']['name'] );
	}

	public function test_a_question_gets_the_answer_of_the_site_with_its_links_on_the_frontend(): void {
		openssl_pkey_export( openssl_pkey_new( [ 'private_key_bits' => 2048 ] ), $key );
		$this->ready( (string) $key );
		$answers = [
			[
				'type'    => 'answer',
				'text'    => 'Dal martedì alla domenica.',
				'sources' => [ 1, 2 ],
			],
			...array_fill(
				0,
				3,
				[
					'type'    => 'chat',
					'text'    => 'Ciao!',
					'sources' => [],
				]
			),
		];
		$read    = [];
		add_filter(
			'pre_http_request',
			static function ( mixed $pre, array $args, string $url ) use ( &$answers, &$read ): array {
				$body = [ 'access_token' => 'ya29.test' ];
				if ( str_ends_with( $url, ':embedContent' ) ) {
					// Tutti i testi uguali: la ricerca trova sempre la pagina.
					$body = [ 'embedding' => [ 'values' => array_fill( 0, 768, 1 ) ] ];
				} elseif ( str_ends_with( $url, ':generateContent' ) ) {
					$read[] = json_decode( $args['body'], true )['contents'][0]['parts'][0]['text'];
					$body   = [ 'candidates' => [ [ 'content' => [ 'parts' => [ [ 'text' => wp_json_encode( array_shift( $answers ) ) ] ] ] ] ] ];
				}
				return [
					'headers'  => [],
					'body'     => (string) wp_json_encode( $body ),
					'response' => [ 'code' => 200 ],
					'cookies'  => [],
				];
			},
			10,
			3
		);
		$this->set_permalink_structure( '/%postname%/' );
		update_option(
			'barrio_chatbot',
			[
				'enabled' => true,
				'new_tab' => true,
				'texts'   => [ 'it' => self::TEXTS ],
			]
		);
		update_option( 'barrio_frontend', [ 'url' => 'https://www.libreria.it' ] );
		$file = self::factory()->attachment->create_object(
			[
				'file'           => 'calendario.txt',
				'post_mime_type' => 'text/plain',
				'post_title'     => 'Calendario',
			]
		);
		self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_title'   => 'Orari',
				'post_name'    => 'orari',
				'post_content' => '<p>La libreria è aperta dal martedì alla domenica, come dice il <a href="' . wp_get_attachment_url( $file ) . '">calendario</a>.</p>',
			]
		);
		// WP-Cron, un giro dopo l'altro: la pagina e il suo documento collegato, come se Google l'avesse letto, diventano
		// fonti con i loro vettori.
		foreach ( [ 'page', 'link' ] as $type ) {
			if ( 'link' === $type ) {
				Db::query( 'UPDATE ' . Db::table( 'chatbot_sources' ) . " SET content = 'Chiuso il lunedì.', page = NULL WHERE type = 'link'" );
			}
			$rounds = 0;
			do {
				wp_clear_scheduled_hook( Knowledge::CRON );
				do_action( 'barrio_chatbot_index' );
			} while ( ++$rounds < 5 && wp_next_scheduled( Knowledge::CRON ) );
		}

		$history = [
			[
				'role' => 'USER',
				'text' => 'Ciao',
			],
			[
				'role' => 'MODEL',
				'text' => 'Ciao! Come posso aiutarti?',
			],
		];
		$this->assertSame(
			[
				'type'    => 'ANSWER',
				'text'    => 'Dal martedì alla domenica.',
				'links'   => [
					[
						'title' => 'Orari',
						'url'   => 'https://www.libreria.it/orari/',
					],
					[
						'title' => 'Calendario',
						'url'   => wp_get_attachment_url( $file ),
					],
				],
				'contact' => null,
				'token'   => null,
			],
			$this->ask( 'Quando siete aperti?', [ 'history' => $history ] ),
			'A file stays on WordPress.'
		);
		$this->assertStringContainsString( "Visitor: Ciao\nAssistant: Ciao! Come posso aiutarti?", $read[0] );

		update_option( 'barrio_chatbot', [ 'save_conversations' => true ] + get_option( 'barrio_chatbot' ) );
		$token = $this->ask( 'Ciao' )['token'];
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', (string) $token );
		$this->assertSame( $token, $this->ask( 'Grazie', [ 'token' => $token ] )['token'], 'The same conversation.' );

		$server = $_SERVER;
		try {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.30';
			update_option( 'barrio_chatbot', [ 'visitor_messages' => 1 ] + get_option( 'barrio_chatbot' ) );
			$this->assertSame( 'CHAT', $this->ask( 'Ciao' )['type'] );
			$this->assertSame( 'UNKNOWN', $this->ask( 'Ciao' )['type'], 'A browser without a user has the limit of its IP.' );
		} finally {
			$_SERVER = $server;
		}

		update_option( 'barrio_chatbot', [ 'enabled' => false ] + get_option( 'barrio_chatbot' ) );
		$this->assertSame(
			[
				'type'    => 'UNKNOWN',
				'text'    => 'Non ho questa informazione.',
				'links'   => [],
				'contact' => [
					'label'  => 'Scrivici',
					'url'    => 'https://www.libreria.it/contatti/',
					'target' => '_blank',
				],
				'token'   => null,
			],
			$this->ask( 'Quando siete aperti?' ),
			'Off, the message of the settings without asking Google.'
		);
		$this->assertCount( 4, $read );

		$response = graphql(
			[
				'query'     => self::ASK_CHATBOT,
				'variables' => [ 'input' => [ 'question' => str_repeat( 'a', 501 ) ] ],
			]
		);
		$this->assertSame( 'Write a question of up to 500 characters.', $response['errors'][0]['message'] );
	}

	// L'AI di Google pronta; con la chiave anche per le richieste, che pre_http_request simula.
	private function ready( string $key = '' ): void {
		$account = [
			'project_id'   => 'libreria',
			'client_email' => 'barrio@libreria.iam.gserviceaccount.com',
			'private_key'  => $key,
		];
		update_option( 'barrio_google', Crypto::encrypt( (string) wp_json_encode( $account ) ), false );
		update_option( 'barrio_ai', [ 'model' => 'publishers/google/models/gemini-2.5-flash' ], false );
	}

	/**
	 * Una domanda, come la manda la rotta di hello_standard.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private function ask( string $question, array $input = [] ): array {
		return $this->query( self::ASK_CHATBOT, [ 'input' => [ 'question' => $question ] + $input + [ 'language' => 'it' ] ] )['hbAskChatbot'];
	}

	/**
	 * @param array<string, mixed> $variables
	 * @return array<string, mixed>
	 */
	private function query( string $query, array $variables = [] ): array {
		$response = graphql(
			[
				'query'     => $query,
				'variables' => $variables,
			]
		);
		$this->assertArrayNotHasKey( 'errors', $response );
		return $response['data'];
	}

	private function popup( string $title, ?int $image, ?string $starts_at = null, ?string $ends_at = null ): int {
		$id = PopupRepository::save(
			null,
			[
				'is_enabled' => true,
				'starts_at'  => $starts_at,
				'ends_at'    => $ends_at,
				'image_id'   => $image,
				'settings'   => [
					'new_tab' => true,
					'days'    => 7,
				],
				'i18n'       => [
					'it' => [
						'title'        => $title,
						'content'      => '<p>Iscriviti alla <strong>newsletter</strong>.</p><p>[barrio_form id="1"]</p>[gallery ids="1"]',
						'button_label' => $image ? 'Iscriviti' : null,
						'link_url'     => $image ? 'https://example.org/newsletter/' : null,
					],
					'en' => [
						'title'        => "{$title} (en)",
						'content'      => null,
						'button_label' => null,
						'link_url'     => $image ? '/en/newsletter/' : null,
					],
				],
			]
		);
		$this->assertIsInt( $id );
		return $id;
	}
}
