<?php

namespace BarrioSuite\Agents;

use BarrioSuite\Database\Db;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Il registro delle chiamate (docs/database.md), tenuto 90 giorni, la sua tabella in Barrio → Agenti AI e Annulla.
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

	private const PER_PAGE = 20;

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
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$where .= $wpdb->prepare( ' AND (l.summary LIKE %s OR u.display_name LIKE %s OR p.post_title LIKE %s)', $like, $like, $like );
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
		$rows = Db::rows( "SELECT l.id, l.channel, l.ability, l.status, l.object_type, l.object_id, l.summary, l.revert IS NOT NULL AND l.undone_at IS NULL AS can_undo, l.undone_at IS NOT NULL AS undone, l.created_at, l.user_id, u.display_name, p.post_title, p.post_type FROM {$from} WHERE {$where} ORDER BY {$order}" . $wpdb->prepare( ' LIMIT %d OFFSET %d', self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) );

		$labels = array_map( static fn( array $row ): string => $row['label'], Abilities::rows() );
		return new WP_REST_Response(
			[
				'rows'      => array_map( [ self::class, 'format' ], $rows ),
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
	 * annullare.
	 */
	public static function undo( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;
		$table  = Db::table( 'agents_log' );
		$id     = (int) $request['id'];
		$revert = Db::var( $wpdb->prepare( 'SELECT revert FROM %i WHERE id = %d', $table, $id ) );
		if ( null === $revert ) {
			return new WP_Error( 'barrio_agents_undo', __( 'This call changed nothing that can be undone.', 'barrio-suite' ), [ 'status' => 400 ] );
		}
		// Prima si segna, poi si annulla: due clic insieme non annullano due volte.
		if ( ! Db::query( $wpdb->prepare( 'UPDATE %i SET undone_at = %s WHERE id = %d AND undone_at IS NULL', $table, gmdate( 'Y-m-d H:i:s' ), $id ) ) ) {
			return new WP_Error( 'barrio_agents_undone', __( 'This change is already undone.', 'barrio-suite' ), [ 'status' => 409 ] );
		}
		$done  = 0;
		$error = null;
		try {
			foreach ( (array) json_decode( $revert, true ) as [ $method, $path, $params ] ) {
				$call = new WP_REST_Request( $method, $path );
				$call->set_body_params( $params );
				$failed  = rest_do_request( $call )->as_error();
				$error ??= $failed;
				$done   += $failed ? 0 : 1;
			}
		} finally {
			// Anche se una rotta lancia un'eccezione.
			if ( ! $done ) {
				Db::query( $wpdb->prepare( 'UPDATE %i SET undone_at = NULL WHERE id = %d', $table, $id ) );
			}
		}
		return $error ?? new WP_REST_Response( [ 'undone' => true ] );
	}

	// L'ultima chiamata, per la Bacheca.
	public static function last(): ?string {
		global $wpdb;
		return Db::var( $wpdb->prepare( 'SELECT MAX(created_at) FROM %i', Db::table( 'agents_log' ) ) );
	}

	// Una data UTC del database nel formato e nel fuso del sito.
	public static function date( string $utc ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( "{$utc} UTC" ) );
	}

	/**
	 * Una riga per l'admin: un contenuto con il suo titolo, il link per modificarlo e quello alle sue revisioni, se chi
	 * guarda può; gli altri oggetti con il tipo e il numero.
	 *
	 * @param array<string, string|null> $row
	 * @return array<string, mixed>
	 */
	private static function format( array $row ): array {
		$id   = (int) $row['object_id'];
		$type = ObjectType::tryFrom( (string) $row['object_type'] );
		$post = ObjectType::Post === $type && null !== $row['post_type'] && current_user_can( 'edit_post', $id );
		$last = $post && post_type_supports( (string) $row['post_type'], 'revisions' ) ? wp_get_latest_revision_id_and_total_count( $id ) : null;
		return [
			'id'        => (int) $row['id'],
			'date'      => self::date( (string) $row['created_at'] ),
			// Chi non c'è più, con il numero: come nel filtro.
			'user'      => $row['display_name'] ?? ( null === $row['user_id'] ? '' : "#{$row['user_id']}" ),
			'channel'   => (string) $row['channel'],
			'summary'   => (string) $row['summary'],
			'status'    => (string) $row['status'],
			'object'    => match ( true ) {
				null === $type => '',
				ObjectType::Post === $type && '' !== (string) $row['post_title'] => (string) $row['post_title'],
				default => "{$type->label()} #{$id}",
			},
			'edit'      => $post && get_post_type_object( (string) $row['post_type'] )?->show_ui ? get_edit_post_link( $id, 'raw' ) : null,
			'revisions' => is_array( $last ) && $last['latest_id'] ? admin_url( "revision.php?revision={$last['latest_id']}" ) : null,
			'undo'      => '1' === $row['can_undo'],
			'undone'    => '1' === $row['undone'],
		];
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
