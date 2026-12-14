<?php

namespace BarrioSuite;

/**
 * Una copia di prova non scrive a nessuno: niente email del sito e niente integrazioni dei form. Si
 * riconosce da WP_ENVIRONMENT_TYPE in wp-config.php (staging o development), che un push verso la
 * produzione non porta con sé, e non dall'indirizzo del sito. local resta attivo: lo usano wp-env e i test.
 */
final class Outbound {

	public static function allowed(): bool {
		return (bool) apply_filters( 'barrio_outbound', ! in_array( wp_get_environment_type(), [ 'staging', 'development' ], true ) );
	}

	public static function boot(): void {
		// Per primo: un filtro dopo, che invia da sé (un mailer via API), riceve false e non invia.
		add_filter( 'pre_wp_mail', static fn( mixed $pre ): mixed => self::allowed() ? $pre : false, PHP_INT_MIN );
		add_action( 'admin_notices', [ self::class, 'notice' ] );
	}

	// Solo nelle pagine Barrio, dove spiega perché email e integrazioni non partono: in tutto l'admin sarebbe un avviso
	// che non si chiude e che non si risolve, perché la copia resta di prova.
	public static function notice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! str_contains( (string) get_current_screen()?->id, 'barrio' ) || self::allowed() ) {
			return;
		}
		wp_admin_notice(
			esc_html__( 'This is a test copy of the site: emails and form integrations are not sent.', 'barrio-suite' ),
			[ 'type' => 'warning' ]
		);
	}
}
