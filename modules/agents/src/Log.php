<?php

namespace BarrioSuite\Agents;

use BarrioSuite\Database\Db;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Il registro delle chiamate (docs/database.md), tenuto 90 giorni, la sua tabella in Barrio → AI → Agenti e Annulla.
 *
 * @phpstan-import-type Revert from Undo
 */
final class Log {

	public const CRON = 'barrio_agents_purge';

	// Le colonne della tabella dell'admin e come si ordinano. Un oggetto per tipo, poi per titolo.
	public const SORT = [
		'created_at' => [ 'l.created_at' ],
		'user'       => [ 'u.display_name' ],
		'channel'    => [ 'l.channel' ],
		'summary'    => [ 'l.summary' ],
		'status'     => [ 'l.status' ],
		'object'     => [ 'l.object_type', 'p.post_title', 'l.object_id' ],
	];

	public const DAYS = 90;

	// Le rotte che leggono gli oggetti che non sono post, per il loro nome.
	private const PATHS = [
		'redirect' => '/barrio/v1/seo/redirects/',
		'form'     => '/barrio/v1/forms/',
		'popup'    => '/barrio/v1/popups/',
		'banner'   => '/barrio/v1/banners/',
	];

	private const PER_PAGE = 20;

	// Gli editor di popup, banner e form: la pagina, il parametro con l'id e chi la apre.
	private const EDITORS = [
		'popup'  => [ 'barrio-popups', 'popup', \BarrioSuite\Popups\Module::CAP ],
		'banner' => [ 'barrio-banners', 'banner', \BarrioSuite\Banners\Module::CAP ],
		'form'   => [ 'barrio-forms', 'form', 'barrio_manage_forms' ],
	];

	// L'ultima riga annullabile scritta in questa richiesta, finché la chat non la prende (undoable()).
	private static ?int $undoable = null;

	/** @param Revert|null $revert Le richieste che annullano la scrittura (Undo::revert()). */
	public static function add( string $ability, LogStatus $status, string $summary, ?ObjectType $type = null, int $id = 0, ?array $revert = null ): void {
		$row = Db::insert(
			Db::table( 'agents_log' ),
			[
				'user_id'     => get_current_user_id() ?: null,
				'channel'     => Abilities::channel()->value,
				'ability'     => $ability,
				'status'      => $status->value,
				'object_type' => $type?->value,
				'object_id'   => $type ? $id : null,
				'summary'     => mb_substr( $summary, 0, 255 ),
				'revert'      => $revert ? wp_json_encode( $revert ) : null,
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			]
		);

		self::$undoable = $revert ? $row : null;
	}

	// L'id della riga annullabile dell'ultima chiamata, una volta sola: la chat lo mette accanto alla sua funzione.
	public static function undoable(): ?int {
		$id             = self::$undoable;
		self::$undoable = null;
		return $id;
	}

	/**
	 * Le funzioni di una conversazione salvata con Annulla com'è adesso: annullate anche dal registro, senza Annulla
	 * se la riga è già stata cancellata (90 giorni).
	 *
	 * @param list<array<string, mixed>> $messages
	 * @return list<array<string, mixed>>
	 */
	public static function with_undo( array $messages ): array {
		global $wpdb;
		$ids  = array_filter( array_map( 'intval', array_merge( ...array_map( static fn( array $message ): array => array_column( $message['calls'] ?? [], 'undo' ), $messages ) ) ) );
		$rows = [];
		if ( $ids ) {
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %d per ogni id.
			$rows = array_column( Db::rows( $wpdb->prepare( 'SELECT id, undone_at IS NOT NULL AS undone FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', Db::table( 'agents_log' ), ...$ids ) ), 'undone', 'id' );
		}
		return array_map(
			static fn( array $message ): array => isset( $message['calls'] ) ? [
				...$message,
				'calls' => array_map(
					static fn( array $call ): array => [
						...$call,
						'undo'   => isset( $rows[ (int) $call['undo'] ] ) ? $call['undo'] : null,
						'undone' => '1' === ( $rows[ (int) $call['undo'] ] ?? null ),
					],
					$message['calls']
				),
			] : $message,
			$messages
		);
	}

	/**
	 * Le modifiche dell'utente corrente, di ogni canale, dalla più recente: le chiamate con Annulla (revert), le sole
	 * riuscite che hanno cambiato qualcosa. Quelle con questi id, o al più $limit tra $from e $to (Y-m-d nel fuso del
	 * sito, inclusi, facoltativi). change è il riassunto con ciò che la chiamata ha toccato (object()); published, solo
	 * per la Conferma e non per il modello, se è un contenuto pubblicato adesso, anche da una persona.
	 *
	 * @param list<int> $ids
	 * @return list<array{id: int, created_at: string, change: string, channel: string, undone: bool, published: bool, ability: string, object: string, revert: Revert}>
	 */
	public static function changes( array $ids, string $from = '', string $to = '', int $limit = 20 ): array {
		global $wpdb;
		$sql = $wpdb->prepare(
			'%i l LEFT JOIN %i p ON l.object_type = %s AND p.ID = l.object_id WHERE l.user_id = %d AND l.revert IS NOT NULL AND l.created_at BETWEEN %s AND %s',
			Db::table( 'agents_log' ),
			$wpdb->posts,
			ObjectType::Post->value,
			get_current_user_id(),
			'' === $from ? '1000-01-01' : get_gmt_from_date( "{$from} 00:00:00" ),
			'' === $to ? '9999-12-31' : get_gmt_from_date( "{$to} 23:59:59" )
		);
		if ( $ids ) {
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %d per ogni id.
			$sql .= $wpdb->prepare( ' AND l.id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...$ids );
		}
		$labels = self::labels();
		return array_map(
			static function ( array $row ) use ( $labels ): array {
				$object = self::object( $row );
				/** @var Revert $revert Le modifiche hanno sempre revert. */
				$revert = json_decode( (string) $row['revert'], true );
				return [
					'id'         => (int) $row['id'],
					'created_at' => (string) $row['created_at'],
					'change'     => self::change( $row, $labels, $object ),
					'channel'    => (string) $row['channel'],
					'undone'     => '1' === $row['undone'],
					'published'  => ObjectType::Post->value === $row['object_type'] && 'publish' === get_post( (int) $row['object_id'] )?->post_status,
					'ability'    => (string) $row['ability'],
					'object'     => $object,
					'revert'     => $revert,
				];
			},
			Db::rows( "SELECT l.id, l.channel, l.ability, l.status, l.summary, l.object_type, l.object_id, l.revert, JSON_UNQUOTE(JSON_EXTRACT(l.revert, '$[0][1]')) AS target, l.undone_at IS NOT NULL AS undone, l.created_at, p.post_title FROM {$sql} ORDER BY l.created_at DESC, l.id DESC" . $wpdb->prepare( ' LIMIT %d', $ids ? count( $ids ) : $limit ) )
		);
	}

	/**
	 * Le modifiche venute dopo una riga ancora da annullare allo stesso oggetto, riuscite e non annullate, di ogni utente
	 * e canale: annullarla perde anche loro. Ciò che non ha un oggetto, come gli orari o un termine, si riconosce dalla
	 * rotta della prima richiesta del revert.
	 *
	 * @return list<array{id: int, created_at: string, change: string}>
	 */
	public static function later( int $id ): array {
		global $wpdb;
		$table  = Db::table( 'agents_log' );
		$labels = self::labels();
		return array_map(
			static fn( array $row ): array => [
				'id'         => (int) $row['id'],
				'created_at' => (string) $row['created_at'],
				'change'     => self::change( $row, $labels ),
			],
			Db::rows( $wpdb->prepare( "SELECT l.id, l.ability, l.status, l.summary, l.object_type, l.object_id, JSON_UNQUOTE(JSON_EXTRACT(l.revert, '$[0][1]')) AS target, l.created_at, p.post_title FROM %i x JOIN %i l ON l.id > x.id AND l.revert IS NOT NULL AND l.undone_at IS NULL AND (l.object_type = x.object_type AND l.object_id = x.object_id OR x.object_type IS NULL AND l.object_type IS NULL AND JSON_UNQUOTE(JSON_EXTRACT(l.revert, '$[0][1]')) = JSON_UNQUOTE(JSON_EXTRACT(x.revert, '$[0][1]'))) LEFT JOIN %i p ON l.object_type = %s AND p.ID = l.object_id WHERE x.id = %d AND x.revert IS NOT NULL AND x.undone_at IS NULL ORDER BY l.id", $table, $table, $wpdb->posts, ObjectType::Post->value, $id ) )
		);
	}

	// Chi ha fatto la chiamata: può annullarla anche senza gestire gli agenti.
	public static function author( int $id ): ?int {
		global $wpdb;
		$user = Db::var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', Db::table( 'agents_log' ), $id ) );
		return null === $user ? null : (int) $user;
	}

	/**
	 * Una pagina della tabella dell'admin, con il totale, i conteggi per esito e le scelte dei filtri.
	 */
	public static function list( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$table = Db::table( 'agents_log' );
		$from  = $wpdb->prepare( '%i l LEFT JOIN %i u ON u.ID = l.user_id LEFT JOIN %i p ON l.object_type = %s AND p.ID = l.object_id', $table, $wpdb->users, $wpdb->posts, ObjectType::Post->value );
		$where = '1 = 1';
		if ( null !== $request['user'] ) {
			$where .= $wpdb->prepare( ' AND l.user_id = %d', $request['user'] );
		}
		if ( null !== $request['ability'] ) {
			$where .= $wpdb->prepare( ' AND l.ability = %s', $request['ability'] );
		}
		if ( null !== $request['channel'] ) {
			$where .= $wpdb->prepare( ' AND l.channel = %s', $request['channel'] );
		}
		$search = trim( (string) $request['search'] );
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			// Prima del LIMIT, così totale e conteggi restano giusti: solo i titoli che chi guarda può leggere.
			$titled = array_values(
				array_filter(
					array_map( 'intval', Db::col( $wpdb->prepare( 'SELECT DISTINCT p.ID FROM %i l JOIN %i p ON p.ID = l.object_id WHERE l.object_type = %s AND p.post_title LIKE %s', $table, $wpdb->posts, ObjectType::Post->value, $like ) ) ),
					static fn( int $id ): bool => current_user_can( 'read_post', $id )
				)
			);
			$where .= $wpdb->prepare( ' AND (l.summary LIKE %s OR u.display_name LIKE %s', $like, $like );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- un %d per ogni id.
			$where .= ( $titled ? $wpdb->prepare( ' OR p.ID IN (' . implode( ', ', array_fill( 0, count( $titled ), '%d' ) ) . ')', ...$titled ) : '' ) . ')';
		}
		// I conteggi dell'esito con gli altri filtri, come quelli di WordPress per gli stati.
		$counts = array_fill_keys( array_column( LogStatus::cases(), 'value' ), 0 );
		foreach ( Db::rows( "SELECT l.status, COUNT(*) AS n FROM {$from} WHERE {$where} GROUP BY l.status" ) as $count ) {
			$counts[ (string) $count['status'] ] = (int) $count['n'];
		}
		if ( null !== $request['status'] ) {
			$where .= $wpdb->prepare( ' AND l.status = %s', $request['status'] );
		}
		$direction = 'asc' === $request['order'] ? 'ASC' : 'DESC';
		$order     = implode( ', ', array_map( static fn( string $column ): string => "{$column} {$direction}", [ ...self::SORT[ $request['sort'] ] ?? self::SORT['created_at'], 'l.id' ] ) );
		$total     = (int) Db::var( "SELECT COUNT(*) FROM {$from} WHERE {$where}" );
		// Oltre l'ultima pagina si mostra l'ultima, come localQuery().
		$page = min( (int) $request['page'], max( 1, (int) ceil( $total / self::PER_PAGE ) ) );
		$rows = Db::rows( "SELECT l.id, l.channel, l.ability, l.status, l.object_type, l.object_id, JSON_UNQUOTE(JSON_EXTRACT(l.revert, '$[0][1]')) AS target, l.summary, l.revert IS NOT NULL AND l.undone_at IS NULL AS can_undo, l.undone_at IS NOT NULL AS undone, l.created_at, l.user_id, u.display_name, p.post_title, p.post_type FROM {$from} WHERE {$where} ORDER BY {$order}" . $wpdb->prepare( ' LIMIT %d OFFSET %d', self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) );

		$labels = self::labels();
		return new WP_REST_Response(
			[
				'rows'      => array_map( static fn( array $row ): array => self::format( $row, $labels ), $rows ),
				'total'     => $total,
				'counts'    => $counts,
				'users'     => array_map(
					static fn( array $user ): array => [
						'value' => (int) $user['user_id'],
						'label' => $user['display_name'] ?? "#{$user['user_id']}",
					],
					Db::rows( $wpdb->prepare( 'SELECT DISTINCT l.user_id, u.display_name FROM %i l LEFT JOIN %i u ON u.ID = l.user_id WHERE l.user_id IS NOT NULL ORDER BY u.display_name', $table, $wpdb->users ) )
				),
				'abilities' => array_map(
					static fn( string $ability ): array => [
						'value' => $ability,
						'label' => $labels[ explode( '/', $ability, 2 )[1] ?? '' ] ?? $ability,
					],
					Db::col( $wpdb->prepare( 'SELECT DISTINCT ability FROM %i ORDER BY ability', $table ) )
				),
			]
		);
	}

	/**
	 * Annulla una scrittura: ripete le richieste del registro con le rotte e i permessi di chi annulla, una volta
	 * sola. Le modifiche venute dopo allo stesso oggetto si perdono. Se nessuna richiesta riesce, la riga resta da
	 * annullare. change è la modifica annullata, letta prima: dopo, ciò che era nato non c'è più. notice, se del codice
	 * non è tornato: WordPress lo toglie a chi non ha unfiltered_html.
	 */
	public static function undo( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;
		$table  = Db::table( 'agents_log' );
		$id     = (int) $request['id'];
		$row    = Db::rows( $wpdb->prepare( 'SELECT l.ability, l.status, l.summary, l.object_type, l.object_id, l.revert, JSON_UNQUOTE(JSON_EXTRACT(l.revert, \'$[0][1]\')) AS target, p.post_title FROM %i l LEFT JOIN %i p ON l.object_type = %s AND p.ID = l.object_id WHERE l.id = %d', $table, $wpdb->posts, ObjectType::Post->value, $id ) )[0] ?? [];
		$revert = $row['revert'] ?? null;
		if ( null === $revert ) {
			return new WP_Error( 'barrio_agents_undo', __( 'This call changed nothing that can be undone.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		// Prima si segna, poi si annulla: due clic insieme non annullano due volte.
		if ( ! Db::query( $wpdb->prepare( 'UPDATE %i SET undone_at = %s WHERE id = %d AND undone_at IS NULL', $table, gmdate( 'Y-m-d H:i:s' ), $id ) ) ) {
			return new WP_Error( 'barrio_agents_undone', __( 'This change is already undone.', 'barrio-suite' ), [ 'status' => 409 ] );
		}
		$change  = self::change( $row, self::labels() );
		$post    = ObjectType::Post->value === $row['object_type'] ? (int) $row['object_id'] : 0;
		$trashed = 'trash' === get_post_status( $post );
		$done    = 0;
		$lost    = false;
		$error   = null;
		try {
			foreach ( (array) json_decode( $revert, true ) as [ $method, $path, $params ] ) {
				$answer  = Undo::replay( $method, $path, $params );
				$failed  = $answer->as_error();
				$saved   = (array) $answer->get_data();
				$lost    = $lost || ( ! $failed && Markup::added( array_intersect_key( $params, $saved ), $saved )['code'] );
				$error ??= $failed;
				$done   += $failed ? 0 : 1;
			}
		} finally {
			// Anche se una rotta lancia un'eccezione.
			if ( ! $done ) {
				Db::query( $wpdb->prepare( 'UPDATE %i SET undone_at = NULL WHERE id = %d', $table, $id ) );
			}
		}
		// La rotta cambia solo lo stato: il resto di wp_untrash_post(), che rende i commenti com'erano.
		if ( $trashed && get_post( $post )?->post_status !== 'trash' ) {
			delete_post_meta( $post, '_wp_trash_meta_status' );
			delete_post_meta( $post, '_wp_trash_meta_time' );
			wp_untrash_post_comments( $post );
		}
		// Il 404 dell'oggetto, tolto dopo (anche da un altro annullamento): la rotta direbbe "ID articolo non valido." anche
		// per un'immagine. Non quello di una rotta che manca o della copia di un media.
		if ( $error && ! $done && 404 === ( ( (array) $error->get_error_data() )['status'] ?? 0 ) && ! in_array( $error->get_error_code(), [ 'rest_no_route', 'barrio_agents_copy_missing' ], true ) ) {
			$error = new WP_Error( 'barrio_agents_undo_gone', __( 'What this change touched is no longer there: there is nothing to undo.', 'barrio-suite' ), [ 'status' => 410 ] );
		}
		return $error ?? new WP_REST_Response(
			[
				'undone' => true,
				'change' => $change,
			] + ( $lost ? [ 'notice' => __( 'Some code, such as an iframe or a script, did not come back: WordPress does not let you write it, but an administrator can.', 'barrio-suite' ) ] : [] )
		);
	}

	// Una data UTC del database nel formato e nel fuso del sito.
	public static function date( string $utc ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( "{$utc} UTC" ) );
	}

	/**
	 * Una riga per l'admin, con il nome di ciò che ha toccato (object()), il link per modificarlo e, per un contenuto,
	 * quello alle sue revisioni, se chi guarda può.
	 *
	 * @param array<string, string|null> $row
	 * @param array<string, string>      $labels
	 * @return array<string, mixed>
	 */
	private static function format( array $row, array $labels ): array {
		$id     = (int) $row['object_id'];
		$type   = ObjectType::tryFrom( (string) $row['object_type'] );
		$post   = ObjectType::Post === $type && null !== $row['post_type'] && current_user_can( 'edit_post', $id );
		$last   = $post && post_type_supports( (string) $row['post_type'], 'revisions' ) ? wp_get_latest_revision_id_and_total_count( $id ) : null;
		$object = self::object( $row );
		$editor = self::EDITORS[ (string) $row['object_type'] ] ?? null;
		return [
			'id'        => (int) $row['id'],
			'date'      => self::date( (string) $row['created_at'] ),
			// Chi non c'è più, con il numero: come nel filtro.
			'user'      => $row['display_name'] ?? ( null === $row['user_id'] ? '' : "#{$row['user_id']}" ),
			'channel'   => (string) $row['channel'],
			'summary'   => self::summary( $row, $labels ),
			'status'    => (string) $row['status'],
			'object'    => $object,
			'edit'      => match ( true ) {
				$post => get_post_type_object( (string) $row['post_type'] )?->show_ui ? get_edit_post_link( $id, 'raw' ) : null,
				// Senza il nome, object() non l'ha trovato: non c'è più o il modulo è spento.
				$editor && $type && "{$type->label()} #{$id}" !== $object && current_user_can( $editor[2] ) => admin_url( "admin.php?page={$editor[0]}&{$editor[1]}={$id}" ),
				default => null,
			},
			'revisions' => is_array( $last ) && $last['latest_id'] ? admin_url( "revision.php?revision={$last['latest_id']}" ) : null,
			'undo'      => '1' === $row['can_undo'],
			'undone'    => '1' === $row['undone'],
		];
	}

	/** @return array<string, string> Per nome senza il namespace, le etichette delle funzioni nella lingua di chi legge. */
	private static function labels(): array {
		return array_map( static fn( array $row ): string => $row['label'], Abilities::rows() );
	}

	/**
	 * Una modifica in parole: il riassunto con ciò che ha toccato.
	 *
	 * @param array<string, string|null> $row
	 * @param array<string, string>      $labels
	 */
	private static function change( array $row, array $labels, ?string $name = null ): string {
		$name  ??= self::object( $row );
		$summary = self::summary( $row, $labels );
		return '' === $name ? $summary : "{$summary}: {$name}";
	}

	/**
	 * Il riassunto nella lingua di chi legge, non in quella di quando è stato scritto: di una chiamata riuscita è
	 * l'etichetta della sua funzione, se c'è ancora. Un errore resta com'è, con il messaggio della rotta.
	 *
	 * @param array<string, string|null> $row
	 * @param array<string, string>      $labels
	 */
	private static function summary( array $row, array $labels ): string {
		$label = $labels[ explode( '/', (string) $row['ability'], 2 )[1] ?? '' ] ?? null;
		return LogStatus::Ok->value === $row['status'] && null !== $label ? $label : (string) $row['summary'];
	}

	/**
	 * Ciò che una riga ha toccato, come lo chiama l'admin: il titolo di un contenuto, di un media (senza, il nome del
	 * file) o di una voce di menu (senza, quello di ciò a cui porta); il titolo di un form o di un popup, il testo di
	 * un banner e l'indirizzo da cui parte un redirect, letti dalla loro rotta. Sempre con i permessi di chi guarda: ciò
	 * che non c'è più o non si può leggere, con il tipo e il numero. Un file del tema, che non ha un id, con il percorso
	 * che Annulla riscrive (target).
	 *
	 * @param array<string, string|null> $row
	 */
	private static function object( array $row ): string {
		$type = ObjectType::tryFrom( (string) $row['object_type'] );
		if ( null === $type ) {
			$target = (string) ( $row['target'] ?? '' );
			return str_starts_with( $target, Theme::FILES . '/' ) ? substr( $target, strlen( Theme::FILES ) + 1 ) : '';
		}
		$id = (int) $row['object_id'];
		if ( ObjectType::Post === $type && ! current_user_can( 'read_post', $id ) ) {
			return "{$type->label()} #{$id}";
		}
		$post = ObjectType::Post === $type && '' === (string) $row['post_title'] ? get_post( $id ) : null;
		$item = 'nav_menu_item' === $post?->post_type ? wp_setup_nav_menu_item( $post ) : null;
		$name = match ( true ) {
			ObjectType::Post !== $type => Abilities::name( Abilities::current( self::PATHS[ $type->value ] . $id ) ),
			'attachment' === $post?->post_type => wp_basename( (string) get_attached_file( $id ) ),
			// Il titolo del contenuto a cui porta, che il core prende senza i permessi.
			null !== $item => isset( $item->type ) && 'post_type' === $item->type && ! current_user_can( 'read_post', (int) ( $item->object_id ?? 0 ) ) ? '' : (string) ( $item->title ?? '' ),
			default => (string) $row['post_title'],
		};
		return '' === $name ? "{$type->label()} #{$id}" : $name;
	}

	// Su init, come WordPress per i suoi eventi: arriva anche agli altri siti di un multisite.
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time(), 'daily', self::CRON );
		}
	}

	public static function purge(): void {
		global $wpdb;
		Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', Db::table( 'agents_log' ), gmdate( 'Y-m-d H:i:s', time() - self::DAYS * DAY_IN_SECONDS ) ) );
	}
}
