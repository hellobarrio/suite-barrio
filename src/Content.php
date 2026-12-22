<?php

namespace BarrioSuite;

use BarrioSuite\Database\Db;
use WP_Post;

// Il contenuto di un post come lo vede chi visita il sito senza un account: per la SEO, llms.txt e il chatbot.
final class Content {

	/** @var array<int, true> I contenuti in lettura. */
	private static array $reading = [];

	/**
	 * @template T
	 * @param callable(): T $run
	 * @return T
	 */
	public static function as_visitor( callable $run ): mixed {
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			return $run();
		} finally {
			wp_set_current_user( $user );
		}
	}

	/**
	 * the_content fuori dal loop: i blocchi che leggono il contenuto corrente lo trovano anche in $read, che riceve
	 * l'HTML. Si legge anche mentre il sito scrive una pagina (la descrizione, nell'head): la pagina ritrova il suo
	 * contenuto corrente e i suoi filtri, perché quelli che si tolgono da soli o contano le immagini girano su una copia,
	 * e ciò che un blocco stampa non esce. Un contenuto che legge sé stesso trova '' al secondo giro.
	 *
	 * @template T
	 * @param callable(string): T $read
	 * @return T
	 */
	public static function read( WP_Post $post, callable $read ): mixed {
		if ( isset( self::$reading[ $post->ID ] ) ) {
			return $read( '' );
		}
		global $wp_filter, $wp_current_filter;
		$previous = $GLOBALS['post'] ?? null;
		$hook     = $wp_filter['the_content'] ?? null;
		$running  = $wp_current_filter;
		$level    = ob_get_level();

		self::$reading[ $post->ID ] = true;
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- il contenuto corrente e i suoi filtri, ripristinati subito dopo.
		ob_start();
		try {
			if ( $hook ) {
				$wp_filter['the_content'] = clone $hook;
				// Conta le immagini della pagina: la prima vera perderebbe la priorità e avrebbe loading="lazy".
				remove_filter( 'the_content', 'wp_filter_content_tags', 12 );
			}
			$GLOBALS['post'] = $post;
			setup_postdata( $post );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- il filtro di WordPress.
			return self::as_visitor( static fn(): mixed => $read( (string) apply_filters( 'the_content', $post->post_content ) ) );
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			unset( self::$reading[ $post->ID ] );
			if ( $hook ) {
				$wp_filter['the_content'] = $hook;
			}
			$wp_current_filter = $running;
			$GLOBALS['post']   = $previous;
			if ( $previous instanceof WP_Post ) {
				setup_postdata( $previous );
			}
		}
		// phpcs:enable
	}

	/**
	 * Le pagine pubblicate sotto una pagina, un livello alla volta, con le sole colonne dei permalink: get_pages()
	 * leggerebbe tutte quelle del sito con il loro testo. Per ciò che cambia con l'indirizzo della prima.
	 *
	 * @return array<int, WP_Post>
	 */
	public static function below( WP_Post $post ): array {
		global $wpdb;
		$found = [];
		$level = [ $post->ID ];
		while ( $level ) {
			$rows = Db::rows(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- nella IN un segnaposto per ID.
				$wpdb->prepare(
					"SELECT ID, post_type, post_status, post_name, post_parent, post_title, post_date FROM %i WHERE post_type = %s AND post_status = 'publish' AND post_parent IN (" . implode( ',', array_fill( 0, count( $level ), '%d' ) ) . ')',
					$wpdb->posts,
					$post->post_type,
					...$level
				)
			);
			$level = [];
			foreach ( $rows as $row ) {
				$id = (int) $row['ID'];
				if ( ! isset( $found[ $id ] ) && $id !== $post->ID ) {
					$row['ID']          = $id;
					$row['post_parent'] = (int) $row['post_parent'];
					$row['filter']      = 'raw';
					$found[ $id ]       = new WP_Post( (object) $row );
					$level[]            = $id;
				}
			}
		}
		return $found;
	}
}
