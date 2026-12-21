<?php

namespace BarrioSuite;

use BarrioSuite\Database\Migrator;
use BarrioSuite\Mail\Smtp;

final class Plugin {

	public static function activate(): void {
		self::boot();
	}

	public static function deactivate(): void {
		foreach ( Modules::ALL as $module_class ) {
			$module_class::deactivate();
		}
		wp_clear_scheduled_hook( AiUsage::CRON );
	}

	// Da uninstall.php: elimina i dati solo dove il sito lo ha scelto.
	public static function uninstall(): void {
		Uninstall::run( array_values( Modules::ALL ) );
	}

	public static function boot(): void {
		// Con l'opzione che esiste, anche vuota, is_enabled() non fa una query a ogni richiesta. Qui e non
		// all'attivazione: in una rete di siti l'attivazione gira solo sul sito da cui parte.
		if ( false === get_option( Modules::OPTION ) ) {
			add_option( Modules::OPTION, [], '', true );
		}
		// Per tutte le email del sito, anche con un modulo spento.
		Smtp::boot();
		Outbound::boot();
		Google::boot();
		Ai::boot();
		Admin::boot();
		Modules::boot();
		Extensions::boot();
		Launch::boot();
		Uninstall::boot();
		Roles::boot();
		$server = null;
		// Prima dei moduli, che scrivono nelle sue tabelle: la 0004 del chatbot ci sposta i suoi contatori.
		$core = new Migrator( 'core', dirname( __DIR__ ) . '/migrations' );
		self::migrate( $core, $server );
		// Una volta sola: is_current() rilegge la cartella delle migrazioni. Senza la tabella dei consumi niente rotte
		// né pulizia giornaliera.
		$ready = $core->is_current();
		if ( $ready ) {
			AiUsage::boot();
		}
		foreach ( Modules::ALL as $module => $module_class ) {
			$migrator = Modules::migrator( $module );
			// Anche di un modulo spento: le sue tabelle restano nei dump del sito, e con lo schema vecchio un dump può
			// non importarsi.
			self::migrate( $migrator, $server );
			// Finché lo schema, suo e del core, non è aggiornato il modulo resta spento: per esempio non accetta invii.
			if ( Modules::is_enabled( $module ) && $migrator->is_current() && $ready ) {
				$module_class::boot();
			}
		}
		if ( $server && ! Requirements::met( ...$server ) ) {
			self::notice( static fn(): string => implode( ' ', Requirements::database_errors( ...$server ) ) );
		}
		// Senza il suo modulo (spento, o con lo schema non aggiornato) uno shortcode non resta come testo nella
		// pagina. Dopo i moduli, che registrano il loro su init.
		add_action(
			'init',
			static function (): void {
				foreach ( [ 'barrio_form', 'barrio_hours', 'barrio_company', 'barrio_chatbot' ] as $tag ) {
					if ( ! shortcode_exists( $tag ) ) {
						add_shortcode( $tag, '__return_empty_string' );
					}
				}
			},
			11
		);
	}

	/**
	 * Lo schema chiede MySQL o MariaDB recenti: i requisiti si controllano solo prima di migrare.
	 *
	 * @param array{string, string|null}|null $server
	 */
	private static function migrate( Migrator $migrator, ?array &$server ): void {
		if ( $migrator->is_current() ) {
			return;
		}
		$server ??= Requirements::server();
		$error    = Requirements::met( ...$server ) ? $migrator->run() : null;
		if ( $error ) {
			$message = $error->get_error_message();
			self::notice(
				static fn(): string => sprintf(
					/* translators: %s: database error message. */
					__( 'Barrio Suite could not update its database tables: %s. It will try again in a minute.', 'barrio-suite' ),
					$message
				)
			);
		}
	}

	/**
	 * I testi si traducono solo qui: boot() gira prima di after_setup_theme, quando WordPress non carica le traduzioni.
	 *
	 * @param callable(): string $message
	 */
	private static function notice( callable $message ): void {
		add_action(
			'admin_notices',
			static function () use ( $message ): void {
				if ( current_user_can( 'manage_options' ) && Admin::notices_here() ) {
					printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message() ) );
				}
			}
		);
	}
}
