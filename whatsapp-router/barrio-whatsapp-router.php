<?php
/**
 * Plugin Name:       Barrio WhatsApp Router
 * Description:       One WhatsApp number for many WordPress sites: each message goes to the site and user its number is linked to.
 * Version:           0.1.0
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Hellobarrio
 * License:           GPL-2.0-or-later
 * Text Domain:       barrio-whatsapp-router
 * Domain Path:       /languages
 */

namespace BarrioWhatsappRouter;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( str_starts_with( $class_name, __NAMESPACE__ . '\\' ) ) {
			$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( __NAMESPACE__ ) + 1 ) ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
		}
	}
);

load_plugin_textdomain( 'barrio-whatsapp-router', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

// WordPress sostituisce solo una parte di mbstring.
register_activation_hook(
	__FILE__,
	static function (): void {
		if ( ! function_exists( 'mb_strimwidth' ) ) {
			wp_die( esc_html__( 'Barrio WhatsApp Router needs the mbstring extension of PHP: turn it on, then activate the plugin again.', 'barrio-whatsapp-router' ), '', [ 'back_link' => true ] );
		}
		Schema::boot();
	}
);
register_deactivation_hook(
	__FILE__,
	static function (): void {
		wp_clear_scheduled_hook( Schema::PURGE );
		wp_unschedule_hook( Queue::CRON );
	}
);
add_action( 'plugins_loaded', [ Schema::class, 'boot' ] );
add_action( Schema::PURGE, [ Schema::class, 'purge' ] );
add_action( Queue::CRON, [ Queue::class, 'work' ] );
add_action(
	'rest_api_init',
	static function (): void {
		Webhook::register();
		Links::register();
		Queue::register();
	}
);
add_filter( 'rest_pre_serve_request', [ Webhook::class, 'challenge' ], 10, 4 );
add_action( 'admin_menu', [ Admin::class, 'register' ] );
add_action( 'admin_post_hb_whatsapp', [ Admin::class, 'post' ] );
