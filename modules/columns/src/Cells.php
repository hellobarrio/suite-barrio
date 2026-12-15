<?php

namespace BarrioSuite\Columns;

use DateTimeImmutable;
use WP_Term;

/**
 * Le celle delle colonne con un formato: le nostre, i campi personalizzati e quelle delle estensioni si disegnano tutte
 * allo stesso modo. Un valore che non è del formato vale come vuoto: "—".
 *
 * @phpstan-import-type Source from Sources
 */
final class Cells {

	// Di miniature, contenuti e relazioni: oltre, "+N".
	private const MANY = 3;

	// Dove la cella mostra ciò che il valore indica (ID), da caricare una volta per tutte le righe della pagina.
	private const LINKED = [ Format::Image, Format::File, Format::Posts, Format::Terms, Format::Users ];

	/** @param Source $source */
	public static function html( array $source, mixed $value ): string {
		$html = match ( $source['format'] ) {
			Format::Text    => is_scalar( $value ) ? esc_html( wp_html_excerpt( (string) $value, 80, '…' ) ) : '',
			Format::Number  => is_numeric( $value ) ? esc_html( self::number( (string) $value ) ) : '',
			Format::Date    => self::date( $value, $source['storage'] ?? DateStorage::DateTime ),
			Format::Boolean => self::boolean( $value ),
			Format::Choices => esc_html( implode( ', ', array_map( static fn( string $choice ): string => $source['choices'][ $choice ] ?? $choice, self::scalars( $value ) ) ) ),
			Format::Link    => self::link( $value ),
			Format::Color   => self::color( $value ),
			Format::Image   => self::many( self::images( $value ), [ self::class, 'image' ], ' ' ),
			Format::File    => self::file( self::scalars( $value )[0] ?? '' ),
			// Solo i contenuti che chi guarda può leggere, prima del taglio: anche i titoli di bozze e privati degli altri.
			Format::Posts   => self::many( array_values( array_filter( self::ids( $value ), static fn( int $id ): bool => current_user_can( 'read_post', $id ) ) ), [ self::class, 'post' ], ', ' ),
			Format::Terms   => esc_html( implode( ', ', array_filter( array_map( [ self::class, 'term' ], self::ids( $value ) ) ) ) ),
			Format::Users   => esc_html( implode( ', ', array_filter( array_map( static fn( int $id ): string => ( get_userdata( $id ) ?: null )->display_name ?? '', self::ids( $value ) ) ) ) ),
			Format::Count   => self::count( $value ),
		};
		return '' === $html ? '&#8212;' : $html;
	}

	/**
	 * Le cache di ciò che le celle di una colonna mostrano, in una query per tutte le righe.
	 *
	 * @param array<int, mixed> $values Per riga.
	 */
	public static function prime( Format $format, array $values ): void {
		if ( ! in_array( $format, self::LINKED, true ) ) {
			return;
		}
		// Di termini e utenti la cella mostra tutti, dei contenuti i primi che chi guarda può leggere, del resto i primi.
		$shown = in_array( $format, [ Format::Terms, Format::Users, Format::Posts ], true ) ? null : self::MANY;
		$ids   = array_unique( array_merge( ...array_map( static fn( mixed $value ): array => array_slice( self::ids( $value ), 0, $shown ), array_values( $values ) ) ) );
		if ( ! $ids ) {
			return;
		}
		match ( $format ) {
			Format::Terms => _prime_term_caches( $ids, false ),
			Format::Users => cache_users( $ids ),
			// Le immagini e i file con i loro meta (le misure, il percorso).
			default       => _prime_post_caches( $ids, false, Format::Posts !== $format ),
		};
	}

	/**
	 * I valori semplici e non vuoti: uno, o quelli di un elenco (le scelte di un checkbox, una galleria).
	 *
	 * @return list<string>
	 */
	private static function scalars( mixed $value ): array {
		$values = array_map( 'strval', array_filter( (array) $value, 'is_scalar' ) );
		return array_values( array_filter( $values, static fn( string $item ): bool => '' !== trim( $item ) ) );
	}

	/** @return list<int> */
	private static function ids( mixed $value ): array {
		return array_values( array_filter( array_map( 'absint', self::scalars( $value ) ) ) );
	}

	/** @return list<int|string> Gli allegati e gli indirizzi: 0 è nessuna immagine (get_post_thumbnail_id()). */
	private static function images( mixed $value ): array {
		return array_values( array_filter( array_map( static fn( string $image ): int|string => ctype_digit( $image ) ? (int) $image : $image, self::scalars( $value ) ) ) );
	}

	// Con i decimali del valore: 3.50 è 3,5.
	private static function number( string $value ): string {
		$decimals = strlen( rtrim( (string) strstr( $value, '.' ), '0' ) );
		return number_format_i18n( (float) $value, max( 0, $decimals - 1 ) );
	}

	private static function date( mixed $value, DateStorage $storage ): string {
		$date = is_scalar( $value ) && '' !== (string) $value ? DateTimeImmutable::createFromFormat( '!' . $storage->value, (string) $value, wp_timezone() ) : false;
		if ( ! $date || (int) $date->format( 'Y' ) < 1 ) {
			return '';
		}
		$format = (string) get_option( 'date_format' );
		if ( DateStorage::DateTime === $storage || DateStorage::Timestamp === $storage ) {
			$format .= ' ' . get_option( 'time_format' );
		}
		return esc_html( (string) wp_date( $format, $date->getTimestamp() ) );
	}

	private static function boolean( mixed $value ): string {
		if ( null === $value || '' === $value ) {
			return '';
		}
		return sprintf(
			'<span class="dashicons dashicons-%s" aria-hidden="true"></span><span class="screen-reader-text">%s</span>',
			$value ? 'yes' : 'no-alt',
			esc_html( $value ? __( 'Yes', 'barrio-suite' ) : __( 'No', 'barrio-suite' ) )
		);
	}

	// Un indirizzo, un'email o un link di ACF (url, title).
	private static function link( mixed $value ): string {
		$url   = is_array( $value ) ? ( $value['url'] ?? '' ) : $value;
		$title = is_array( $value ) && is_string( $value['title'] ?? null ) ? trim( $value['title'] ) : '';
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			return '';
		}
		$url = trim( $url );
		return sprintf(
			'<a href="%s">%s</a>',
			esc_url( is_email( $url ) ? "mailto:{$url}" : $url ),
			esc_html( wp_html_excerpt( '' !== $title ? $title : (string) preg_replace( '#^(https?:)?//#', '', $url ), 40, '…' ) )
		);
	}

	private static function color( mixed $value ): string {
		$color = is_string( $value ) ? trim( $value ) : '';
		if ( ! preg_match( '/^(#[0-9a-f]{3,8}|rgba?\([0-9.,%\s]+\))$/i', $color ) ) {
			return '';
		}
		return sprintf( '<span class="barrio-column-color" style="background:%1$s"></span> <code>%1$s</code>', esc_attr( $color ) );
	}

	/**
	 * I primi elementi, e quanti altri.
	 *
	 * @param list<int|string>              $items
	 * @param callable(int|string): string $render
	 */
	private static function many( array $items, callable $render, string $separator ): string {
		$html = implode( $separator, array_filter( array_map( $render, array_slice( $items, 0, self::MANY ) ) ) );
		$more = count( $items ) - self::MANY;
		return '' !== $html && $more > 0 ? "{$html} +" . number_format_i18n( $more ) : $html;
	}

	// Una miniatura da 40px, da un allegato (o la sua icona) o da un indirizzo.
	private static function image( int|string $image ): string {
		$attributes = [
			'class'   => 'barrio-column-image',
			'loading' => 'lazy',
		];
		return is_int( $image ) ? wp_get_attachment_image( $image, [ 40, 40 ], true, $attributes ) : sprintf( '<img class="barrio-column-image" src="%s" width="40" height="40" alt="" loading="lazy">', esc_url( $image ) );
	}

	private static function file( string $file ): string {
		$url = ctype_digit( $file ) ? wp_get_attachment_url( (int) $file ) : $file;
		return $url ? sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) ) : '';
	}

	// Il titolo, con il link alla modifica per chi può modificarlo.
	private static function post( int $id ): string {
		$post = get_post( $id );
		if ( ! $post ) {
			return '';
		}
		$title = esc_html( get_the_title( $post ) ?: __( '(no title)', 'barrio-suite' ) );
		$link  = get_edit_post_link( $post );
		return $link ? sprintf( '<a href="%s">%s</a>', esc_url( $link ), $title ) : $title;
	}

	private static function term( int $id ): string {
		$term = get_term( $id );
		return $term instanceof WP_Term ? $term->name : '';
	}

	// Le righe di un ripetitore: ACF salva il numero, altri l'elenco.
	private static function count( mixed $value ): string {
		$count = is_array( $value ) ? count( $value ) : ( is_numeric( $value ) ? (int) $value : 0 );
		/* translators: %s: number of rows of a repeater field. */
		return $count > 0 ? esc_html( sprintf( _n( '%s row', '%s rows', $count, 'barrio-suite' ), number_format_i18n( $count ) ) ) : '';
	}
}
