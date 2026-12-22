<?php

namespace BarrioSuite\Chatbot;

use BarrioSuite\Ai;
use BarrioSuite\I18n;

/**
 * Il chatbot nel sito: il pulsante flottante in tutte le pagine (wp_footer), il blocco barrio/chatbot e lo shortcode
 * [barrio_chatbot] per metterlo in una pagina, che prendono il posto del pulsante. Senza nonce, compatibile con la cache
 * di pagina: testi, lingua e rotta sono nell'HTML, la conversazione nel sessionStorage del browser. Spento non costa
 * query né file: l'opzione è in autoload, e l'AI si legge solo da acceso.
 *
 * @phpstan-import-type Texts from Module
 */
final class Widget {

	// Dal pulsante flottante, scelto su wp_enqueue_scripts.
	private static bool $floating = false;

	// Il blocco o lo shortcode in questa pagina. Nei temi a blocchi il template si scrive prima di wp_enqueue_scripts.
	private static bool $inline = false;

	public static function register(): void {
		$assets = plugins_url( 'assets/frontend/', __DIR__ );
		wp_register_style( 'barrio-chatbot', "{$assets}chatbot.css", [], BARRIO_SUITE_VERSION );
		wp_register_script_module(
			'@barrio/chatbot',
			"{$assets}chatbot.js",
			[],
			BARRIO_SUITE_VERSION,
			[
				'in_footer'     => true,
				'fetchpriority' => 'low',
			]
		);
		add_shortcode( 'barrio_chatbot', [ self::class, 'inline' ] );
		$block = register_block_type( dirname( __DIR__ ) . '/assets/block', [ 'render_callback' => [ self::class, 'inline' ] ] );
		foreach ( $block ? $block->editor_script_handles : [] as $handle ) {
			wp_set_script_translations( $handle, 'barrio-suite', dirname( __DIR__, 3 ) . '/languages' );
		}
	}

	// Finché l'AI non è pronta il chatbot non compare.
	public static function on(): bool {
		return Module::settings()['enabled'] && Ai::is_ready();
	}

	public static function enqueue(): void {
		self::$floating = Module::settings()['floating'] && self::on();
		if ( self::$floating ) {
			wp_enqueue_style( 'barrio-chatbot' );
			wp_enqueue_script_module( '@barrio/chatbot' );
		}
	}

	public static function footer(): void {
		if ( self::$floating && ! self::$inline ) {
			echo self::html( true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() codifica ogni valore.
		}
	}

	// Il blocco e lo shortcode, senza attributi.
	public static function inline(): string {
		if ( ! self::on() ) {
			return '';
		}
		self::$inline = true;
		wp_enqueue_style( 'barrio-chatbot' );
		wp_enqueue_script_module( '@barrio/chatbot' );
		return self::html( false );
	}

	/**
	 * Nascosto finché lo script non parte: senza JavaScript non si può scrivere, e nella pagina resta il contatto. Tutto
	 * dentro un form, che il testo di un contenuto per la conoscenza (Knowledge::text()) lascia fuori.
	 */
	private static function html( bool $floating ): string {
		$lang  = I18n::current();
		$texts = Module::texts( $lang );
		$id    = wp_unique_id( 'barrio-chatbot-' );
		$data  = [
			'url'    => rest_url( 'barrio/v1/chatbot/messages' ),
			'lang'   => $lang,
			'error'  => __( 'The message could not be sent. Please try again.', 'barrio-suite' ),
			// Per il lettore di schermo, che non vede chi scrive dal lato e dal colore.
			'you'    => __( 'You:', 'barrio-suite' ),
			'name'   => "{$texts['name']}:",
			/* translators: %s: name of the chatbot, for example "Assistant". */
			'typing' => sprintf( __( '%s is typing…', 'barrio-suite' ), $texts['name'] ),
		];
		$chat  = sprintf(
			'<form class="barrio-chatbot__chat"><div class="barrio-chatbot__head"><p id="%1$s-title" class="barrio-chatbot__title">%2$s</p>%3$s</div>'
			. '<div class="barrio-chatbot__log" role="log" aria-live="polite" aria-label="%10$s" tabindex="0"><div class="barrio-chatbot__message is-model"><p><span class="barrio-chatbot__hidden">%2$s: </span>%4$s</p></div></div>'
			. '<p class="barrio-chatbot__error" role="alert" hidden></p>'
			. '<div class="barrio-chatbot__field"><textarea name="question" rows="1" maxlength="500" enterkeyhint="send" aria-label="%5$s" aria-describedby="%1$s-note" placeholder="%5$s"%6$s></textarea>'
			. '<button type="submit" class="barrio-chatbot__send" aria-label="%7$s">%8$s</button></div>'
			. '<p id="%1$s-note" class="barrio-chatbot__note">%9$s</p></form>',
			esc_attr( $id ),
			esc_html( $texts['name'] ),
			$floating ? sprintf( '<button type="button" class="barrio-chatbot__close" popovertarget="%s" popovertargetaction="hide" aria-label="%s">%s</button>', esc_attr( $id ), esc_attr__( 'Close', 'barrio-suite' ), self::icon( 'M18 6 6 18M6 6l12 12' ) ) : '',
			esc_html( $texts['welcome'] ),
			esc_attr__( 'Message', 'barrio-suite' ),
			// Nella pagina il fuoco resta dov'è; nel pannello va al campo quando si apre.
			$floating ? ' autofocus' : '',
			esc_attr__( 'Send', 'barrio-suite' ),
			self::icon( 'm5 12 7-7 7 7M12 19V5' ),
			esc_html( self::notice( $texts ) ),
			esc_attr__( 'Conversation', 'barrio-suite' )
		);
		$attrs = sprintf( ' data-barrio-chatbot="%s" hidden', esc_attr( (string) wp_json_encode( $data ) ) );
		if ( ! $floating ) {
			return sprintf( '<section class="barrio-chatbot is-inline" aria-labelledby="%s-title"%s>%s</section>', esc_attr( $id ), $attrs, $chat )
				. ( '' === $texts['link_url'] ? '' : sprintf( '<noscript class="barrio-chatbot-contact"><p><a href="%s">%s</a></p></noscript>', esc_url( $texts['link_url'] ), esc_html( $texts['link_label'] ) ) );
		}
		return sprintf(
			'<div class="barrio-chatbot is-floating"%1$s><button type="button" class="barrio-chatbot__toggle" popovertarget="%2$s" aria-label="%3$s">%4$s</button>'
			. '<dialog id="%2$s" class="barrio-chatbot__panel" popover aria-labelledby="%2$s-title">%5$s</dialog></div>',
			$attrs,
			esc_attr( $id ),
			esc_attr( $texts['name'] ),
			self::icon( 'M7.9 20A9 9 0 1 0 4 16.1L2 22Z' ),
			$chat
		);
	}

	/**
	 * La nota sotto il campo, anche per hbChatbot: che risponde un'AI non si toglie (AI Act, art. 50), e neanche che la
	 * conversazione si salva, se si salva.
	 *
	 * @param Texts $texts
	 */
	public static function notice( array $texts ): string {
		return Module::settings()['save_conversations']
			/* translators: %s: the note of the chatbot, such as "Do not write personal data." */
			? sprintf( __( 'An AI answers, and the conversation is saved. %s', 'barrio-suite' ), $texts['notice'] )
			/* translators: %s: the note of the chatbot, such as "Do not write personal data." */
			: sprintf( __( 'An AI answers. %s', 'barrio-suite' ), $texts['notice'] );
	}

	// Le icone di Lucide.
	private static function icon( string $path ): string {
		return '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . esc_attr( $path ) . '"/></svg>';
	}
}
