<?php

namespace BarrioSuite\Agents;

use BarrioSuite\Database\Db;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Le conversazioni della chat (docs/database.md). Ognuna la vede, riapre ed elimina solo chi l'ha scritta: per gli
 * altri, amministratori compresi, non esiste. Si eliminano 90 giorni dopo l'ultimo messaggio e con l'utente.
 *
 * @phpstan-import-type Content from Chat
 * @phpstan-type Conversation array{id: int, contents: list<Content>, messages: list<array<string, mixed>>}
 */
final class Conversations {

	/** @return Conversation|null */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = Db::rows( $wpdb->prepare( 'SELECT id, contents, messages FROM %i WHERE id = %d AND user_id = %d', Db::table( 'agents_chats' ), $id, get_current_user_id() ) )[0] ?? null;
		return $row ? [
			'id'       => (int) $row['id'],
			'contents' => json_decode( (string) $row['contents'], true ),
			'messages' => json_decode( (string) $row['messages'], true ),
		] : null;
	}

	/**
	 * Con id 0 una conversazione nuova, con il titolo dal primo messaggio.
	 *
	 * @param list<Content>              $contents
	 * @param list<array<string, mixed>> $messages
	 * @return int L'id.
	 */
	public static function save( int $id, array $contents, array $messages ): int {
		$table = Db::table( 'agents_chats' );
		$row   = [
			'contents'   => (string) wp_json_encode( $contents ),
			'messages'   => (string) wp_json_encode( $messages ),
			'updated_at' => gmdate( 'Y-m-d H:i:s' ),
		];
		if ( $id ) {
			Db::update( $table, $row, [ 'id' => $id ] );
			return $id;
		}
		return Db::insert(
			$table,
			$row + [
				'user_id'    => get_current_user_id(),
				'title'      => mb_substr( (string) ( $messages[0]['text'] ?? '' ), 0, 100 ),
				'created_at' => $row['updated_at'],
			]
		);
	}

	public static function list(): WP_REST_Response {
		global $wpdb;
		return new WP_REST_Response(
			array_map(
				static fn( array $row ): array => [
					'id'    => (int) $row['id'],
					'title' => (string) $row['title'],
					// Il giorno dell'ultimo messaggio, nel formato e nel fuso del sito: raggruppa il menu della chat.
					'day'   => (string) wp_date( get_option( 'date_format' ), (int) strtotime( "{$row['updated_at']} UTC" ) ),
				],
				Db::rows( $wpdb->prepare( 'SELECT id, title, updated_at FROM %i WHERE user_id = %d ORDER BY updated_at DESC, id DESC', Db::table( 'agents_chats' ), get_current_user_id() ) )
			)
		);
	}

	public static function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;
		return Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND user_id = %d', Db::table( 'agents_chats' ), $request['id'], get_current_user_id() ) )
			? new WP_REST_Response( [ 'deleted' => true ] )
			: self::missing();
	}

	public static function missing(): WP_Error {
		return new WP_Error( 'barrio_agents_chat_not_found', __( 'Conversation not found.', 'barrio-suite' ), [ 'status' => 404 ] );
	}

	public static function purge(): void {
		global $wpdb;
		Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE updated_at < %s', Db::table( 'agents_chats' ), gmdate( 'Y-m-d H:i:s', time() - Log::DAYS * DAY_IN_SECONDS ) ) );
	}

	public static function forget_user( int $user_id ): void {
		global $wpdb;
		Db::query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id = %d', Db::table( 'agents_chats' ), $user_id ) );
	}
}
