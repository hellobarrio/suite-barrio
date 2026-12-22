<?php

namespace BarrioSuite\Agents;

use WP_HTML_Tag_Processor;

/**
 * Ciò che un testo con HTML o blocchi contiene e che il testo semplice non mostra: dove portano i link e il codice, cioè
 * ciò che wp_kses_post() toglierebbe. Per le righe della Conferma (Changes) e per chiederla (Chat::confirms()).
 *
 * @phpstan-type Found array{links: list<string>, code: list<string>}
 */
final class Markup {

	// Un indirizzo o un pezzo di codice più lungo si accorcia, con quanti caratteri ha.
	private const LONG = 300;

	/**
	 * I link e il codice dei testi di un valore che in $before non c'erano, una volta sola.
	 *
	 * @return Found
	 */
	public static function added( mixed $value, mixed $before ): array {
		$new = self::found( $value );
		$old = array_filter( $new ) ? self::found( $before ) : $new;
		return [
			'links' => array_values( array_unique( array_diff( $new['links'], $old['links'] ) ) ),
			'code'  => array_values( array_unique( array_diff( $new['code'], $old['code'] ) ) ),
		];
	}

	/** @return Found */
	private static function found( mixed $value ): array {
		$links  = [];
		$code   = [];
		$values = [ $value ];
		array_walk_recursive(
			$values,
			static function ( mixed $text ) use ( &$links, &$code ): void {
				if ( is_string( $text ) && str_contains( $text, '<' ) ) {
					$found = self::scan( $text );
					$links = [ ...$links, ...$found['links'] ];
					$code  = [ ...$code, ...$found['code'] ];
				}
			}
		);
		return [
			'links' => $links,
			'code'  => $code,
		];
	}

	/** @return Found */
	private static function scan( string $text ): array {
		$links = [];
		$code  = [];
		$tags  = new WP_HTML_Tag_Processor( $text );
		$url   = null;
		$label = '';
		while ( $tags->next_token() ) {
			switch ( $tags->get_token_type() ) {
				case '#text':
					$label .= $tags->get_modifiable_text();
					break;
				case '#comment':
					$block = self::block( $tags->get_modifiable_text() );
					$links = [ ...$links, ...$block['links'] ];
					$code  = [ ...$code, ...$block['code'] ];
					break;
				case '#tag':
					if ( 'A' === $tags->get_tag() ) {
						$links[] = self::link( $label, $url );
						$url     = $tags->is_tag_closer() ? null : $tags->get_attribute( 'href' );
						$label   = '';
					}
					if ( ! $tags->is_tag_closer() ) {
						$code[] = self::code( $tags );
					}
			}
		}
		$links[] = self::link( $label, $url );
		// Un tag lasciato aperto il browser lo chiude con ciò che segue nella pagina.
		if ( $tags->paused_at_incomplete_token() ) {
			$code[] = '…' . mb_substr( $text, -80 );
		}
		return [
			'links' => array_values( array_filter( $links, 'is_string' ) ),
			'code'  => array_values( array_filter( $code, 'is_string' ) ),
		];
	}

	/**
	 * Gli attributi di un blocco, che il sito disegna da sé: l'indirizzo di una voce di navigazione o di un profilo
	 * social, e i testi con HTML dentro. Non i file dei media di questo sito.
	 *
	 * @return Found
	 */
	private static function block( string $comment ): array {
		$json  = preg_match( '/^\s*wp:\S+\s+(\{.*\})\s*\/?\s*$/s', $comment, $match ) ? json_decode( $match[1], true ) : null;
		$json  = is_array( $json ) ? $json : [];
		$found = self::found( $json );
		return [ 'links' => [ ...self::addresses( $json ), ...$found['links'] ] ] + $found;
	}

	/**
	 * @param array<mixed> $attributes
	 * @return list<string>
	 */
	private static function addresses( array $attributes ): array {
		$url   = $attributes['url'] ?? $attributes['href'] ?? null;
		$label = $attributes['label'] ?? $attributes['title'] ?? $attributes['service'] ?? '';
		$link  = is_string( $url ) && ! str_starts_with( $url, wp_get_upload_dir()['baseurl'] ) ? self::link( is_string( $label ) ? $label : '', $url ) : null;
		return [
			...( null === $link ? [] : [ $link ] ),
			...array_merge( ...array_map( [ self::class, 'addresses' ], array_values( array_filter( $attributes, 'is_array' ) ) ) ),
		];
	}

	// Null per ciò che non porta fuori dalla pagina.
	private static function link( string $label, mixed $url ): ?string {
		if ( ! is_string( $url ) || '' === $url || str_starts_with( $url, '#' ) ) {
			return null;
		}
		$label = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $label ) ) );
		$url   = self::cut( $url );
		return '' === $label ? $url : mb_strimwidth( $label, 0, 80, '…' ) . " ({$url})";
	}

	// Il tag se è codice: uno che wp_kses_post() toglierebbe, con prima ciò che carica o esegue, o i soli attributi on* e
	// indirizzi come javascript: di uno che lascerebbe.
	private static function code( WP_HTML_Tag_Processor $tag ): ?string {
		$name  = strtolower( (string) $tag->get_tag() );
		$first = [];
		$rest  = [];
		$code  = [];
		$html  = '';
		foreach ( (array) $tag->get_attribute_names_with_prefix( '' ) as $attribute ) {
			$value = $tag->get_attribute( $attribute );
			$shown = is_string( $value ) ? "{$attribute}=\"{$value}\"" : $attribute;
			$html .= is_string( $value ) ? " {$attribute}=\"" . esc_attr( $value ) . '"' : " {$attribute}";
			$url   = is_string( $value ) && in_array( $attribute, wp_kses_uri_attributes(), true );
			$runs  = str_starts_with( $attribute, 'on' );
			if ( $runs || ( $url && wp_kses_bad_protocol( $value, wp_allowed_protocols() ) !== $value ) ) {
				$code[] = $shown;
			}
			if ( $runs || $url ) {
				$first[] = $shown;
			} else {
				$rest[] = $shown;
			}
		}
		// Di un object dipende dagli attributi: il blocco File ne ha uno per i PDF.
		$allowed = isset( wp_kses_allowed_html( 'post' )[ $name ] ) && ( 'object' !== $name || '' !== wp_kses_post( "<object{$html}></object>" ) );
		if ( $allowed && ! $code ) {
			return null;
		}
		$text = in_array( $name, [ 'script', 'style' ], true ) ? trim( $tag->get_modifiable_text() ) : '';
		return self::cut( '<' . implode( ' ', [ $name, ...( $allowed ? $code : [ ...$first, ...$rest ] ) ] ) . '>' . ( '' === $text ? '' : " {$text}" ) );
	}

	private static function cut( string $text ): string {
		$length = mb_strlen( $text );
		return $length > self::LONG
			/* translators: 1: the beginning of a long text, 2: how many characters the whole text has */
			? sprintf( __( '%1$s… (%2$s characters)', 'barrio-suite' ), mb_substr( $text, 0, self::LONG ), number_format_i18n( $length ) )
			: $text;
	}
}
