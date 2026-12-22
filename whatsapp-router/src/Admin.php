<?php

namespace BarrioWhatsappRouter;

/**
 * Impostazioni → WhatsApp, con l'aspetto delle pagine di Barrio Suite ma senza niente di Barrio Suite: le schede Siti,
 * Numeri e Impostazioni, con il CSS e il JavaScript dell'instradatore (assets/). Ogni azione passa da admin-post.php e
 * torna alla vista da cui è partita, con il suo avviso.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- le tabelle dell'instradatore.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- i parametri GET scelgono solo cosa mostrare.
final class Admin {

	public const PAGE = 'barrio-whatsapp-router';

	private const ACTION = 'hb_whatsapp';

	private const FIELDS = [ 'phone_id', 'phone', 'token', 'secret', 'template', 'language', 'support' ];

	private const PER_PAGE = 20;

	// Per tabella: le colonne che la ordinano (nomi della SELECT) e l'ordinamento di default.
	private const SORT = [
		'sites'   => [ [ 'name', 'url', 'phone', 'created_at' ], 'name', 'asc' ],
		'numbers' => [ [ 'phone', 'name', 'user_name', 'status', 'used_at' ], 'used_at', 'desc' ],
	];

	// Icone di Lucide (licenza ISC), come in Barrio Suite.
	private const LUCIDE = [
		'arrow-up'      => [ 'm5 12 7-7 7 7', 'M12 19V5' ],
		'arrow-down'    => [ 'M12 5v14', 'm19 12-7 7-7-7' ],
		'arrow-up-down' => [ 'm21 16-4 4-4-4', 'M17 20V4', 'm3 8 4-4 4 4', 'M7 4v16' ],
		'save'          => [
			'M15.2 3a2 2 0 0 1 1.4.6l3.8 3.8a2 2 0 0 1 .6 1.4V19a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z',
			'M17 21v-7a1 1 0 0 0-1-1H8a1 1 0 0 0-1 1v7',
			'M7 3v4a1 1 0 0 0 1 1h7',
		],
	];

	public static function register(): void {
		$hook = add_options_page( __( 'WhatsApp', 'barrio-whatsapp-router' ), __( 'WhatsApp', 'barrio-whatsapp-router' ), 'manage_options', self::PAGE, [ self::class, 'render' ] );
		if ( $hook ) {
			add_action( "load-{$hook}", [ self::class, 'assets' ] );
		}
	}

	public static function assets(): void {
		$dir = dirname( __DIR__ ) . '/assets/';
		wp_enqueue_style( 'hb-whatsapp-router', plugins_url( 'assets/admin.css', __DIR__ ), [], (string) filemtime( $dir . 'admin.css' ) );
		wp_enqueue_script( 'hb-whatsapp-router', plugins_url( 'assets/admin.js', __DIR__ ), [], (string) filemtime( $dir . 'admin.js' ), [ 'in_footer' => true ] );
	}

	public static function post(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'barrio-whatsapp-router' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- il nonce è di ogni azione, qui sotto.
		$action = sanitize_key( (string) ( $_POST['do'] ?? '' ) );
		check_admin_referer( self::ACTION . "_{$action}" );
		self::handle( $action, wp_unslash( $_POST ) );
		set_transient( self::notices_key(), get_settings_errors( self::PAGE ), 30 );
		wp_safe_redirect( wp_get_referer() ?: self::url() );
		exit;
	}

	/** @param array<string, mixed> $post */
	public static function handle( string $action, array $post ): void {
		$result = match ( $action ) {
			'meta' => self::meta( $post ),
			'test' => self::test( (string) ( $post['to'] ?? '' ) ),
			'add' => self::add( (string) ( $post['name'] ?? '' ), (string) ( $post['url'] ?? '' ) ),
			'delete' => self::delete( (int) ( $post['site'] ?? 0 ) ),
			'unlink' => Links::remove( (int) ( $post['link'] ?? 0 ) ) ? __( 'Number unlinked.', 'barrio-whatsapp-router' ) : new \WP_Error( 'hb_whatsapp_link', __( 'This number is no longer linked.', 'barrio-whatsapp-router' ) ),
			default => new \WP_Error( 'hb_whatsapp_action', __( 'Unknown action.', 'barrio-whatsapp-router' ) ),
		};
		if ( is_wp_error( $result ) ) {
			add_settings_error( self::PAGE, (string) $result->get_error_code(), $result->get_error_message() );
		} else {
			add_settings_error( self::PAGE, self::ACTION, $result, 'success' );
		}
	}

	/** @param array<string, mixed> $post */
	private static function meta( array $post ): string|\WP_Error {
		$settings = Meta::settings();
		foreach ( self::FIELDS as $field ) {
			$value = sanitize_text_field( (string) ( $post[ $field ] ?? '' ) );
			// I segreti non si rimostrano: un campo vuoto tiene quello salvato.
			if ( '' !== $value || ! in_array( $field, Meta::SECRETS, true ) ) {
				$settings[ $field ] = $value;
			}
		}
		$error = null;
		foreach ( self::rules() as $field => [ $pattern, $message ] ) {
			$error ??= preg_match( "/^(?:{$pattern})$/", $settings[ $field ] ) ? null : $message;
		}
		if ( '' !== $settings['support'] && ! is_email( $settings['support'] ) && esc_url_raw( $settings['support'], [ 'http', 'https' ] ) !== $settings['support'] ) {
			$error ??= __( 'The support contact is an email address or a link, like https://example.com/support.', 'barrio-whatsapp-router' );
		}
		if ( $error ) {
			return new \WP_Error( 'hb_whatsapp_meta', $error );
		}
		Meta::save( $settings );
		return __( 'Settings saved.', 'barrio-whatsapp-router' );
	}

	// Il modello hello_world, che Meta dà a ogni numero: il numero di prova scrive solo ai numeri verificati.
	private static function test( string $to ): string|\WP_Error {
		$to = (string) preg_replace( [ '/[\s().\/-]/', '/^00/' ], [ '', '+' ], $to );
		if ( ! preg_match( '/^\+[1-9][0-9]{6,14}$/', $to ) ) {
			return new \WP_Error( 'hb_whatsapp_phone', __( 'Write the number with its country code, like +39 347 123 4567.', 'barrio-whatsapp-router' ) );
		}
		$sent = Meta::send(
			$to,
			[
				'type'     => 'template',
				'template' => [
					'name'     => 'hello_world',
					'language' => [ 'code' => 'en_US' ],
				],
			]
		);
		/* translators: %s: phone number */
		return is_wp_error( $sent ) ? $sent : sprintf( __( 'WhatsApp took the message for %s.', 'barrio-whatsapp-router' ), $to );
	}

	// La chiave si vede una volta sola, alla pagina dopo, a chi ha aggiunto il sito.
	private static function add( string $name, string $url ): string|\WP_Error {
		$site = Sites::add( $name, $url );
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		set_transient( self::key(), Crypto::encrypt( $site['key'] ), 10 * MINUTE_IN_SECONDS );
		/* translators: %s: name of the site */
		return sprintf( __( '%s added.', 'barrio-whatsapp-router' ), trim( $name ) );
	}

	// Il numero del sito si scollega con il suo avviso al sito, che non ferma l'eliminazione se non arriva.
	private static function delete( int $id ): string|\WP_Error {
		global $wpdb;
		$site = Sites::find( $id );
		if ( ! $site ) {
			return new \WP_Error( 'hb_whatsapp_site', __( 'This site is no longer there.', 'barrio-whatsapp-router' ) );
		}
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE site_id = %d', Schema::table( 'links' ), $id ) ) as $link ) {
			Links::remove( (int) $link );
		}
		$wpdb->delete( Schema::table( 'sites' ), [ 'id' => $id ] );
		/* translators: %s: name of the site */
		return sprintf( __( '%s deleted.', 'barrio-whatsapp-router' ), $site['name'] );
	}

	private static function key(): string {
		return 'hb_whatsapp_key_' . get_current_user_id();
	}

	private static function notices_key(): string {
		return 'hb_whatsapp_notices_' . get_current_user_id();
	}

	/** @param array<string, string|int> $args */
	private static function url( array $args = [] ): string {
		$args = array_filter( array_map( 'strval', [ 'page' => self::PAGE ] + $args ), static fn( string $value ): bool => '' !== $value );
		return add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'options-general.php' ) );
	}

	/** @return array{s: string, orderby: string, order: string, paged: int} */
	private static function view( string $tab ): array {
		[ $columns, $orderby, $order ] = self::SORT[ $tab ];

		$view = [
			's'       => sanitize_text_field( wp_unslash( (string) ( $_GET['s'] ?? '' ) ) ),
			'orderby' => sanitize_key( (string) ( $_GET['orderby'] ?? '' ) ),
			'order'   => 'desc' === ( $_GET['order'] ?? '' ) ? 'desc' : 'asc',
			'paged'   => max( 1, absint( $_GET['paged'] ?? 1 ) ),
		];
		if ( ! in_array( $view['orderby'], $columns, true ) ) {
			[ $view['orderby'], $view['order'] ] = [ $orderby, $order ];
		}
		return $view;
	}

	/**
	 * La vista di una tabella come indirizzo, senza i parametri di default.
	 *
	 * @param array{s: string, orderby: string, order: string, paged: int} $view
	 */
	private static function link( string $tab, array $view ): string {
		$default = self::SORT[ $tab ][1] === $view['orderby'] && self::SORT[ $tab ][2] === $view['order'];
		return self::url(
			[
				'tab'     => 'sites' === $tab ? '' : $tab,
				's'       => $view['s'],
				'orderby' => $default ? '' : $view['orderby'],
				'order'   => $default ? '' : $view['order'],
				'paged'   => $view['paged'] > 1 ? $view['paged'] : '',
			]
		);
	}

	/**
	 * Le righe della pagina mostrata, quante sono in tutto con la ricerca e la pagina, che non va oltre l'ultima.
	 *
	 * @param array{s: string, orderby: string, order: string, paged: int} $view
	 * @return array{0: list<array<string, string>>, 1: int, 2: int}
	 */
	private static function rows( string $tab, array $view ): array {
		global $wpdb;
		$sites = Schema::table( 'sites' );
		$links = Schema::table( 'links' );
		$like  = '%' . $wpdb->esc_like( $view['s'] ) . '%';
		// Un numero si cerca anche scritto con gli spazi; un testo con delle cifre, come "Sito 2", non cerca tra i numeri.
		$digits = preg_match( '/^[\d\s+().\/-]+$/', $view['s'] ) ? (string) preg_replace( '/\D/', '', $view['s'] ) : '';
		$phone  = '' === $digits ? '' : '%' . $digits . '%';
		$total  = (int) ( 'sites' === $tab
			? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE name LIKE %s OR url LIKE %s', $sites, $like, $like ) )
			: $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i l JOIN %i s ON s.id = l.site_id WHERE l.phone LIKE %s OR s.name LIKE %s OR l.user_name LIKE %s', $links, $sites, $phone, $like, $like ) ) );
		$paged  = min( $view['paged'], max( 1, (int) ceil( $total / self::PER_PAGE ) ) );
		$order  = 'desc' === $view['order'] ? 'DESC' : 'ASC';
		$offset = ( $paged - 1 ) * self::PER_PAGE;
		// Lo stato è NULL per i collegati, che MySQL mette prima in ordine crescente, e la scadenza per le attese.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $order è ASC o DESC.
		$rows = 'sites' === $tab
			? $wpdb->get_results( $wpdb->prepare( "SELECT s.id, s.name, s.url, s.created_at, l.phone FROM %i s LEFT JOIN %i l ON l.site_id = s.id AND l.linked_at IS NOT NULL WHERE s.name LIKE %s OR s.url LIKE %s ORDER BY %i {$order}, s.id {$order} LIMIT %d OFFSET %d", $sites, $links, $like, $like, $view['orderby'], self::PER_PAGE, $offset ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( "SELECT l.id, l.phone, l.user_id, l.user_name, l.expires_at, l.linked_at, l.used_at, CASE WHEN l.linked_at IS NULL THEN l.expires_at END AS status, s.name FROM %i l JOIN %i s ON s.id = l.site_id WHERE l.phone LIKE %s OR s.name LIKE %s OR l.user_name LIKE %s ORDER BY %i {$order}, l.id {$order} LIMIT %d OFFSET %d", $links, $sites, $phone, $like, $like, $view['orderby'], self::PER_PAGE, $offset ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return [ array_values( (array) $rows ), $total, $paged ];
	}

	/** @return array<string, array{string, string}> Com'è scritto ogni campo di Meta, per il modulo e per il server, con il suo errore. */
	private static function rules(): array {
		return [
			'phone_id' => [ '[0-9]*', __( 'The phone number ID is made of digits only.', 'barrio-whatsapp-router' ) ],
			'template' => [ '[a-z0-9_]*', __( 'The name of a template has only lowercase letters, digits and underscores.', 'barrio-whatsapp-router' ) ],
			'language' => [ '[a-z]{2,3}(_[A-Z]{2})?', __( 'The language of the template is a code such as it or en_US.', 'barrio-whatsapp-router' ) ],
		];
	}

	private static function open( string $action, string $confirm = '', string $id = '' ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
			<?php
			self::attrs(
				[
					'id'              => $id,
					'data-hb-confirm' => $confirm,
				]
			);
			?>
		>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<input type="hidden" name="do" value="<?php echo esc_attr( $action ); ?>">
		<?php
		wp_nonce_field( self::ACTION . "_{$action}" );
	}

	/**
	 * Gli attributi di un elemento: true è un attributo senza valore, e '' o false non ci sono.
	 *
	 * @param array<string, string|bool> $attrs
	 */
	private static function attrs( array $attrs ): void {
		foreach ( $attrs as $name => $value ) {
			if ( true === $value ) {
				echo ' ' . esc_attr( $name );
			} elseif ( '' !== $value && false !== $value ) {
				echo ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
			}
		}
	}

	private static function icon( string $name ): void {
		echo '<span class="dashicons dashicons-' . esc_attr( $name ) . '" aria-hidden="true"></span>';
	}

	private static function lucide( string $name, int $size = 16 ): void {
		printf( '<svg viewBox="0 0 24 24" width="%1$d" height="%1$d" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">', (int) $size );
		foreach ( self::LUCIDE[ $name ] as $path ) {
			echo '<path d="' . esc_attr( $path ) . '"/>';
		}
		echo '</svg>';
	}

	// Una card con l'intestazione (icona e titolo) e il corpo, che chi la apre chiude con </div></section>.
	private static function card( string $icon, string $title, string $description = '' ): void {
		?>
		<section class="hb-card">
			<header class="hb-card__header">
				<h2 class="hb-card__title"><span class="hb-card__icon"><?php self::icon( $icon ); ?></span><?php echo esc_html( $title ); ?></h2>
			</header>
			<div class="hb-card__body">
				<?php if ( $description ) : ?>
					<p class="hb-card__description"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
		<?php
	}

	/** @param array<string, string|bool> $attrs Dell'input, con il suo id. */
	private static function field( string $label, array $attrs, string $help = '', ?callable $addon = null ): void {
		$id = (string) $attrs['id'];
		?>
		<div class="hb-field">
			<label class="hb-field__label" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<div class="hb-field__control">
				<div class="hb-row">
					<input class="hb-input"<?php self::attrs( $attrs + [ 'aria-describedby' => $help ? "{$id}-help" : '' ] ); ?>>
					<?php
					if ( $addon ) {
						$addon();
					}
					?>
				</div>
				<?php if ( $help ) : ?>
					<p class="hb-field__help" id="<?php echo esc_attr( "{$id}-help" ); ?>"><?php echo esc_html( $help ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	// Copia il valore di un campo; senza gli appunti del browser (fuori da https) almeno lo seleziona.
	private static function copy( string $id ): void {
		?>
		<button type="button" class="hb-button" data-hb-copy="<?php echo esc_attr( $id ); ?>" data-copied="<?php esc_attr_e( 'Copied', 'barrio-whatsapp-router' ); ?>">
			<?php self::icon( 'admin-page' ); ?>
			<span class="hb-button__text" aria-live="polite"><?php esc_html_e( 'Copy', 'barrio-whatsapp-router' ); ?></span>
		</button>
		<?php
	}

	private static function date( ?string $gmt ): string {
		return $gmt ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( "{$gmt} UTC" ) ) : '—';
	}

	public static function render(): void {
		$tabs = [
			'sites'    => __( 'Sites', 'barrio-whatsapp-router' ),
			'numbers'  => __( 'Numbers', 'barrio-whatsapp-router' ),
			'settings' => __( 'Settings', 'barrio-whatsapp-router' ),
		];
		$tab  = sanitize_key( (string) ( $_GET['tab'] ?? '' ) );
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'sites';
		?>
		<div class="wrap hb-admin">
			<hr class="wp-header-end">
			<header class="hb-header">
				<img class="hb-header__logo" src="<?php echo esc_url( plugins_url( 'assets/icon.svg', __DIR__ ) ); ?>" width="48" height="48" alt="">
				<div>
					<h1>Barrio WhatsApp Router</h1>
					<p><?php esc_html_e( 'One WhatsApp number for many WordPress sites with Barrio Suite WhatsApp: each message goes to the site and the user its number is linked to.', 'barrio-whatsapp-router' ); ?></p>
				</div>
			</header>
			<nav class="hb-nav" aria-label="<?php esc_attr_e( 'Sections', 'barrio-whatsapp-router' ); ?>">
				<?php foreach ( $tabs as $value => $label ) : ?>
					<a href="<?php echo esc_url( self::url( [ 'tab' => 'sites' === $value ? '' : $value ] ) ); ?>"<?php self::attrs( [ 'aria-current' => $value === $tab ? 'page' : '' ] ); ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<div class="hb-stack">
				<?php
				if ( 'numbers' === $tab ) {
					self::numbers();
				} elseif ( 'settings' === $tab ) {
					self::settings();
				} else {
					self::sites();
				}
				?>
			</div>
		</div>
		<?php
	}

	// Gli avvisi dell'ultima azione, le tabelle che mancano e la chiave di un sito appena aggiunto, in ogni scheda.
	private static function notices(): void {
		$notices = get_transient( self::notices_key() ) ?: [];
		delete_transient( self::notices_key() );
		$key = Crypto::decrypt( (string) get_transient( self::key() ) );
		delete_transient( self::key() );
		if ( (int) get_option( Schema::OPTION ) < Schema::VERSION ) {
			$notices[] = [
				'type'    => 'error',
				'message' => __( 'The tables of the router are missing: WordPress could not create them. Check that the database user can create tables, then load this page again.', 'barrio-whatsapp-router' ),
			];
		}
		if ( in_array( '', array_intersect_key( Meta::settings(), array_flip( [ 'phone_id', 'token', 'secret', 'template' ] ) ), true ) ) {
			$notices[] = [
				'type'    => 'error',
				'message' => __( 'WhatsApp is not set up yet: no message arrives or leaves until the Settings tab has the phone number ID, the access token, the app secret and the link template.', 'barrio-whatsapp-router' ),
			];
		}
		if ( 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) && ! is_ssl() ) {
			$notices[] = [
				'type'    => 'error',
				'message' => __( 'PHP does not know that this site is in https, usually because of a proxy: the requests of the sites are refused. Make the server pass HTTPS to PHP, or set it in wp-config.php from X-Forwarded-Proto.', 'barrio-whatsapp-router' ),
			];
		}
		foreach ( (array) $notices as $notice ) :
			?>
			<div class="hb-notice is-<?php echo esc_attr( 'success' === $notice['type'] ? 'success' : 'error' ); ?>"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php
		endforeach;
		if ( null !== $key ) {
			self::card( 'admin-network', __( 'Connection key', 'barrio-whatsapp-router' ), __( 'The connection key of the site, shown only now: paste it in the WhatsApp card of Barrio → AI → Agents, on that site.', 'barrio-whatsapp-router' ) );
			?>
			<div class="hb-row">
				<input type="text" id="hb-whatsapp-key" class="hb-input" readonly aria-label="<?php esc_attr_e( 'Connection key', 'barrio-whatsapp-router' ); ?>" value="<?php echo esc_attr( $key ); ?>">
				<?php self::copy( 'hb-whatsapp-key' ); ?>
			</div>
			</div></section>
			<?php
		}
	}

	/**
	 * La barra in alto di una scheda: il titolo e, nelle tabelle, la ricerca. Le azioni le aggiunge chi la apre, che la
	 * chiude con </div></div>.
	 *
	 * @param array{s: string, orderby: string, order: string, paged: int}|null $view
	 */
	private static function bar( string $title, string $tab = '', ?array $view = null, string $search = '' ): void {
		?>
		<div class="hb-card hb-bar">
			<h2 class="hb-bar__title"><?php echo esc_html( $title ); ?></h2>
			<div class="hb-bar__end">
				<?php if ( $view ) : ?>
					<form class="hb-search" role="search" method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
						<?php
						// La ricerca riparte dalla prima pagina e tiene l'ordinamento.
						$keep = [
							'page'    => self::PAGE,
							'tab'     => $tab,
							'orderby' => $view['orderby'],
							'order'   => $view['order'],
						];
						foreach ( $keep as $name => $value ) :
							?>
							<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
						<?php endforeach; ?>
						<?php self::icon( 'search' ); ?>
						<input type="search" name="s" class="hb-input" value="<?php echo esc_attr( $view['s'] ); ?>" placeholder="<?php echo esc_attr( $search ); ?>" aria-label="<?php echo esc_attr( $search ); ?>">
					</form>
				<?php endif; ?>
		<?php
	}

	/**
	 * Intestazioni della tabella. Le colonne ordinabili hanno tre stati, come in Barrio Suite: crescente, decrescente e
	 * di default; su quella di default solo i primi due.
	 *
	 * @param array{s: string, orderby: string, order: string, paged: int} $view
	 * @param array<string, string>                                        $columns Chiave => etichetta; '' le azioni.
	 */
	private static function head( string $tab, array $view, array $columns ): void {
		[ $sortable, $orderby, $order ] = self::SORT[ $tab ];
		echo '<thead><tr>';
		foreach ( $columns as $key => $label ) {
			if ( '' === $key ) {
				echo '<th scope="col" class="is-narrow"><span class="screen-reader-text">' . esc_html( $label ) . '</span></th>';
			} elseif ( ! in_array( $key, $sortable, true ) ) {
				echo '<th scope="col">' . esc_html( $label ) . '</th>';
			} else {
				$active = $view['orderby'] === $key;
				$next   = match ( true ) {
					! $active => [ $key, 'asc' ],
					'asc' === $view['order'] => [ $key, 'desc' ],
					$key === $orderby && 'desc' === $order => [ $key, 'asc' ],
					default => [ $orderby, $order ],
				};
				$sort = 'asc' === $view['order'] ? 'ascending' : 'descending';
				$link = self::link(
					$tab,
					[
						'orderby' => $next[0],
						'order'   => $next[1],
						'paged'   => 1,
					] + $view
				);
				echo '<th scope="col"';
				self::attrs( [ 'aria-sort' => $active ? $sort : '' ] );
				echo '><a href="' . esc_url( $link ) . '">' . esc_html( $label );
				self::lucide( $active ? ( 'asc' === $view['order'] ? 'arrow-up' : 'arrow-down' ) : 'arrow-up-down', 14 );
				echo '</a></th>';
			}
		}
		echo '</tr></thead>';
	}

	/** @param array{s: string, orderby: string, order: string, paged: int} $view */
	private static function pages( string $tab, array $view, int $total, int $shown ): void {
		$last  = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$first = $total ? ( $view['paged'] - 1 ) * self::PER_PAGE + 1 : 0;
		$step  = static function ( int $to, string $icon, string $label ) use ( $tab, $view, $last ): void {
			if ( $to < 1 || $to > $last ) {
				echo '<button type="button" class="hb-icon-button" disabled aria-label="' . esc_attr( $label ) . '">';
			} else {
				echo '<a class="hb-icon-button" href="' . esc_url( self::link( $tab, [ 'paged' => $to ] + $view ) ) . '" aria-label="' . esc_attr( $label ) . '">';
			}
			self::icon( $icon );
			echo $to < 1 || $to > $last ? '</button>' : '</a>';
		};
		?>
		<div class="hb-table__footer">
			<span>
				<?php
				/* translators: 1: first row shown; 2: last row shown; 3: number of rows found. */
				echo esc_html( sprintf( __( '%1$d–%2$d of %3$d', 'barrio-whatsapp-router' ), $first, $first + $shown - ( $total ? 1 : 0 ), $total ) );
				?>
			</span>
			<?php $step( $view['paged'] - 1, 'arrow-left-alt2', __( 'Previous page', 'barrio-whatsapp-router' ) ); ?>
			<span>
				<?php
				/* translators: 1: current page; 2: number of pages. */
				echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'barrio-whatsapp-router' ), $view['paged'], $last ) );
				?>
			</span>
			<?php $step( $view['paged'] + 1, 'arrow-right-alt2', __( 'Next page', 'barrio-whatsapp-router' ) ); ?>
		</div>
		<?php
	}

	private static function sites(): void {
		$view = self::view( 'sites' );

		[ $rows, $total, $view['paged'] ] = self::rows( 'sites', $view );
		self::bar( __( 'Sites', 'barrio-whatsapp-router' ), 'sites', $view, __( 'Search sites', 'barrio-whatsapp-router' ) );
		?>
				<button type="button" class="hb-button is-primary" data-hb-dialog="hb-whatsapp-add">
					<?php self::icon( 'plus-alt2' ); ?>
					<span class="hb-button__text"><?php esc_html_e( 'Add site', 'barrio-whatsapp-router' ); ?></span>
				</button>
			</div>
		</div>
		<?php self::notices(); ?>
		<section class="hb-card">
			<div class="hb-table__scroll">
				<table class="hb-table">
					<?php
					self::head(
						'sites',
						$view,
						[
							'name'       => __( 'Name', 'barrio-whatsapp-router' ),
							'url'        => __( 'Address', 'barrio-whatsapp-router' ),
							'phone'      => __( 'Number', 'barrio-whatsapp-router' ),
							'created_at' => __( 'Added', 'barrio-whatsapp-router' ),
							''           => __( 'Actions', 'barrio-whatsapp-router' ),
						]
					);
					?>
					<tbody>
						<?php foreach ( $rows as $site ) : ?>
							<tr>
								<td class="hb-table__title"><?php echo esc_html( $site['name'] ); ?></td>
								<td><a href="<?php echo esc_url( $site['url'] ); ?>"><?php echo esc_html( $site['url'] ); ?></a></td>
								<td><?php echo esc_html( $site['phone'] ?? '—' ); ?></td>
								<td><?php echo esc_html( self::date( $site['created_at'] ) ); ?></td>
								<td class="is-narrow">
									<?php
									/* translators: %s: name of the site */
									self::open( 'delete', sprintf( __( 'Delete %s? Its number is unlinked, and its key stops working.', 'barrio-whatsapp-router' ), $site['name'] ) );
									?>
										<input type="hidden" name="site" value="<?php echo esc_attr( $site['id'] ); ?>">
										<?php
										/* translators: %s: name of the site */
										$label = sprintf( __( 'Delete %s', 'barrio-whatsapp-router' ), $site['name'] );
										?>
										<button type="submit" class="hb-icon-button is-danger" aria-label="<?php echo esc_attr( $label ); ?>"><?php self::icon( 'trash' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
						<?php if ( ! $rows ) : ?>
							<tr><td colspan="5" class="hb-table__empty"><?php echo esc_html( '' === $view['s'] ? __( 'No sites yet.', 'barrio-whatsapp-router' ) : __( 'No results.', 'barrio-whatsapp-router' ) ); ?></td></tr>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
			<?php self::pages( 'sites', $view, $total, count( $rows ) ); ?>
		</section>

		<dialog id="hb-whatsapp-add" class="hb-modal" aria-labelledby="hb-whatsapp-add-title" closedby="any">
			<?php self::open( 'add' ); ?>
				<header class="hb-modal__header">
					<h2 id="hb-whatsapp-add-title"><?php esc_html_e( 'Add site', 'barrio-whatsapp-router' ); ?></h2>
					<button type="button" class="hb-icon-button" data-hb-close aria-label="<?php esc_attr_e( 'Close', 'barrio-whatsapp-router' ); ?>"><?php self::icon( 'no-alt' ); ?></button>
				</header>
				<div class="hb-modal__body">
					<?php
					self::field(
						__( 'Name', 'barrio-whatsapp-router' ),
						[
							'id'        => 'hb-whatsapp-name',
							'type'      => 'text',
							'name'      => 'name',
							'maxlength' => '100',
							'required'  => true,
							'autofocus' => true,
						],
						__( 'As WhatsApp shows it to the users, in the link message and in the list of /cambia-sito.', 'barrio-whatsapp-router' )
					);
					self::field(
						__( 'Address', 'barrio-whatsapp-router' ),
						[
							'id'          => 'hb-whatsapp-url',
							'type'        => 'url',
							'name'        => 'url',
							'placeholder' => 'https://example.com',
							'pattern'     => 'https://.+',
							'required'    => true,
						],
						__( 'The https address of the WordPress site, with its folder if it has one.', 'barrio-whatsapp-router' )
					);
					?>
				</div>
				<footer class="hb-modal__footer">
					<div class="hb-buttons">
						<button type="button" class="hb-button" data-hb-close>
							<?php self::icon( 'no-alt' ); ?>
							<span class="hb-button__text"><?php esc_html_e( 'Cancel', 'barrio-whatsapp-router' ); ?></span>
						</button>
						<button type="submit" class="hb-button is-primary">
							<?php self::icon( 'plus-alt2' ); ?>
							<span class="hb-button__text"><?php esc_html_e( 'Add site', 'barrio-whatsapp-router' ); ?></span>
						</button>
					</div>
				</footer>
			</form>
		</dialog>
		<?php
	}

	private static function numbers(): void {
		$view = self::view( 'numbers' );

		[ $rows, $total, $view['paged'] ] = self::rows( 'numbers', $view );
		self::bar( __( 'Numbers', 'barrio-whatsapp-router' ), 'numbers', $view, __( 'Search numbers', 'barrio-whatsapp-router' ) );
		?>
			</div>
		</div>
		<?php self::notices(); ?>
		<section class="hb-card">
			<div class="hb-table__scroll">
				<table class="hb-table">
					<?php
					self::head(
						'numbers',
						$view,
						[
							'phone'     => __( 'Number', 'barrio-whatsapp-router' ),
							'name'      => __( 'Site', 'barrio-whatsapp-router' ),
							'user_name' => __( 'User', 'barrio-whatsapp-router' ),
							'status'    => __( 'Status', 'barrio-whatsapp-router' ),
							'used_at'   => __( 'Last used', 'barrio-whatsapp-router' ),
							''          => __( 'Actions', 'barrio-whatsapp-router' ),
						]
					);
					?>
					<tbody>
						<?php foreach ( $rows as $link ) : ?>
							<tr>
								<td class="hb-table__title"><?php echo esc_html( $link['phone'] ); ?></td>
								<td><?php echo esc_html( $link['name'] ); ?></td>
								<td>
									<?php echo esc_html( (string) $link['user_name'] ); ?>
								</td>
								<td>
									<?php if ( $link['linked_at'] ) : ?>
										<span class="hb-badge is-success"><?php esc_html_e( 'Linked', 'barrio-whatsapp-router' ); ?></span>
									<?php else : ?>
										<span class="hb-badge is-warning">
											<?php
											/* translators: %s: date and time */
											echo esc_html( sprintf( __( 'Waiting for Link until %s', 'barrio-whatsapp-router' ), self::date( $link['expires_at'] ) ) );
											?>
										</span>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( self::date( $link['used_at'] ) ); ?></td>
								<td class="is-narrow">
									<?php self::open( 'unlink', __( 'Unlink this number? The user can link it again from the site.', 'barrio-whatsapp-router' ) ); ?>
										<input type="hidden" name="link" value="<?php echo esc_attr( $link['id'] ); ?>">
										<?php
										/* translators: %s: phone number */
										$label = sprintf( __( 'Unlink %s', 'barrio-whatsapp-router' ), $link['phone'] );
										?>
										<button type="submit" class="hb-icon-button is-danger" aria-label="<?php echo esc_attr( $label ); ?>"><?php self::icon( 'trash' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
						<?php if ( ! $rows ) : ?>
							<tr><td colspan="6" class="hb-table__empty"><?php echo esc_html( '' === $view['s'] ? __( 'No numbers yet: they are linked from the sites.', 'barrio-whatsapp-router' ) : __( 'No results.', 'barrio-whatsapp-router' ) ); ?></td></tr>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
			<?php self::pages( 'numbers', $view, $total, count( $rows ) ); ?>
		</section>
		<?php
	}

	private static function settings(): void {
		global $wpdb;
		$settings = Meta::settings();
		$fields   = [
			'phone_id' => [ __( 'Phone number ID', 'barrio-whatsapp-router' ), 'text', '' ],
			'phone'    => [ __( 'Number', 'barrio-whatsapp-router' ), 'text', __( 'As the sites show it, like +39 347 123 4567.', 'barrio-whatsapp-router' ) ],
			'token'    => [ __( 'Access token', 'barrio-whatsapp-router' ), 'password', '' ],
			'secret'   => [ __( 'App secret', 'barrio-whatsapp-router' ), 'password', '' ],
			'template' => [ __( 'Link template', 'barrio-whatsapp-router' ), 'text', __( 'The name of the approved utility template with the name of the user and of the site and the buttons Link and Not me.', 'barrio-whatsapp-router' ) ],
			'language' => [ __( 'Template language', 'barrio-whatsapp-router' ), 'text', '' ],
			'support'  => [ __( 'Support contact', 'barrio-whatsapp-router' ), 'text', __( 'An email address or a link, optional. When a site has an error or does not answer, WhatsApp says to write there; without it, to who manages the site.', 'barrio-whatsapp-router' ) ],
		];
		self::bar( __( 'Settings', 'barrio-whatsapp-router' ) );
		?>
				<button type="submit" form="hb-whatsapp-meta" class="hb-button is-primary" data-hb-save>
					<?php self::lucide( 'save' ); ?>
					<span class="hb-button__text"><?php esc_html_e( 'Save', 'barrio-whatsapp-router' ); ?></span>
				</button>
			</div>
		</div>
		<?php
		self::notices();
		self::open( 'meta', '', 'hb-whatsapp-meta' );
		self::card( 'whatsapp', __( 'Meta', 'barrio-whatsapp-router' ), __( 'From the app of the WhatsApp Business Platform in Meta for Developers, with the permanent token of a system user.', 'barrio-whatsapp-router' ) );
		foreach ( $fields as $name => [ $label, $type, $help ] ) {
			$secret = in_array( $name, Meta::SECRETS, true );
			self::field(
				$label,
				[
					'id'           => "hb-whatsapp-{$name}",
					'type'         => $type,
					'name'         => $name,
					'autocomplete' => $secret ? 'new-password' : 'off',
					// Come sul server: un valore rifiutato lì farebbe perdere il token e il segreto appena incollati.
					'pattern'      => self::rules()[ $name ][0] ?? '',
					'title'        => self::rules()[ $name ][1] ?? '',
					'required'     => 'language' === $name,
					'value'        => $secret ? '' : $settings[ $name ],
					'placeholder'  => $secret && '' !== $settings[ $name ] ? __( 'Saved: leave empty to keep it', 'barrio-whatsapp-router' ) : '',
				],
				$help
			);
		}
		?>
		</div></section></form>
		<?php
		self::card( 'admin-links', __( 'Webhook', 'barrio-whatsapp-router' ), __( 'Copy both in the WhatsApp configuration of the app, and subscribe the webhook to messages.', 'barrio-whatsapp-router' ) );
		$copied = [
			'hb-whatsapp-webhook' => [ __( 'Callback URL', 'barrio-whatsapp-router' ), rest_url( 'barrio-whatsapp/v1/webhook' ) ],
			'hb-whatsapp-verify'  => [ __( 'Verify token', 'barrio-whatsapp-router' ), $settings['verify'] ],
		];
		foreach ( $copied as $id => [ $label, $value ] ) {
			self::field(
				$label,
				[
					'id'       => $id,
					'type'     => 'text',
					'readonly' => true,
					'value'    => $value,
				],
				'',
				static fn() => self::copy( $id )
			);
		}
		// Se Meta sta chiamando davvero: la tabella tiene i messaggi di un giorno.
		$last = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(created_at) FROM %i', Schema::table( 'messages' ) ) );
		?>
		<p class="hb-field__help">
			<?php
			echo esc_html(
				$last
					/* translators: %s: date and time */
					? sprintf( __( 'Last message received: %s.', 'barrio-whatsapp-router' ), self::date( $last ) )
					: __( 'No message received in the last 24 hours.', 'barrio-whatsapp-router' )
			);
			?>
		</p>
		</div></section>
		<?php
		self::open( 'test' );
		self::card( 'email-alt', __( 'Test', 'barrio-whatsapp-router' ) );
		self::field(
			__( 'Send the hello_world template of Meta to', 'barrio-whatsapp-router' ),
			[
				'id'          => 'hb-whatsapp-to',
				'type'        => 'tel',
				'name'        => 'to',
				'placeholder' => '+39 347 123 4567',
				'required'    => true,
			],
			__( 'With the test number of Meta, only to a number verified in the app.', 'barrio-whatsapp-router' ),
			static function (): void {
				?>
				<button type="submit" class="hb-button">
					<?php self::icon( 'arrow-right-alt' ); ?>
					<span class="hb-button__text"><?php esc_html_e( 'Send', 'barrio-whatsapp-router' ); ?></span>
				</button>
				<?php
			}
		);
		?>
		</div></section></form>
		<?php
	}
}
