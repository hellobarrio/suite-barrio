<?php

namespace BarrioSuite;

use BarrioSuite\Database\Migrator;
use BarrioSuite\Mail\Smtp;

final class Plugin {

	private const UNMET = 'barrio_unmet_server';

	public static function activate(): void {
		// Chi ha aggiornato il database e riattiva il plugin non aspetta l'ora.
		delete_option( self::UNMET );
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
		$errors = [];
		// Prima dei moduli, che scrivono nelle sue tabelle: la 0004 del chatbot ci sposta i suoi contatori.
		$core = new Migrator( 'core', dirname( __DIR__ ) . '/migrations' );
		self::migrate( $core, $server, $errors );
		// Una volta sola: is_current() rilegge la cartella delle migrazioni. Senza la tabella dei consumi niente rotte
		// né pulizia giornaliera.
		$ready = $core->is_current();
		if ( $ready ) {
			AiUsage::boot();
		}
		$behind = ! $ready;
		// Senza i requisiti e con il core non aggiornato nessun modulo migra né parte: leggere la versione di ognuno
		// costerebbe una query a ogni richiesta.
		foreach ( $ready || self::met( $server ) ? Modules::ALL : [] as $module => $module_class ) {
			$migrator = Modules::migrator( $module );
			// Anche di un modulo spento: le sue tabelle restano nei dump del sito, e con lo schema vecchio un dump può
			// non importarsi.
			self::migrate( $migrator, $server, $errors );
			$enabled = Modules::is_enabled( $module );
			// Finché lo schema, suo e del core, non è aggiornato il modulo resta spento: per esempio non accetta invii.
			if ( ! $ready || ! $migrator->is_current() ) {
				$behind = $behind || $enabled;
				continue;
			}
			// I dati di un modulo spento restano, e scadono lo stesso.
			if ( method_exists( $module_class, 'retention' ) ) {
				$module_class::retention();
			}
			if ( $enabled ) {
				$module_class::boot();
			}
		}
		foreach ( array_unique( $errors ) as $message ) {
			self::notice(
				static fn(): string => sprintf(
					/* translators: %s: database error message. */
					__( 'Barrio Suite could not update its database tables: %s. It will try again in a minute.', 'barrio-suite' ),
					$message
				)
			);
		}
		if ( $server && ! self::met( $server ) ) {
			self::notice( static fn(): string => implode( ' ', Requirements::database_errors( ...$server ) ) );
		} elseif ( $behind ) {
			// La pagina di adesso esce senza un modulo acceso: una cache di pagina non la deve tenere. Non senza i
			// requisiti, o il sito resterebbe senza cache per sempre.
			defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- la leggono i plugin di cache.
			add_action( 'send_headers', 'nocache_headers' );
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
	 * @param list<string>                    $errors
	 */
	private static function migrate( Migrator $migrator, ?array &$server, array &$errors ): void {
		if ( $migrator->is_current() ) {
			return;
		}
		$server ??= self::server();
		$error    = self::met( $server ) ? $migrator->run() : null;
		if ( $error ) {
			$errors[] = $error->get_error_message();
		}
	}

	/** @param array{string, string|null}|null $server */
	private static function met( ?array $server ): bool {
		return $server && Requirements::met( ...$server );
	}

	/**
	 * Un server senza i requisiti si ricontrolla ogni ora, non a ogni richiesta. In un'opzione in autoload: un transient
	 * con la scadenza costerebbe una query.
	 *
	 * @return array{string, string|null}
	 */
	private static function server(): array {
		$known = get_option( self::UNMET );
		if ( is_array( $known ) && $known['until'] > time() ) {
			return $known['server'];
		}
		$server = Requirements::server();
		if ( ! self::met( $server ) ) {
			update_option(
				self::UNMET,
				[
					'server' => $server,
					'until'  => time() + HOUR_IN_SECONDS,
				],
				true
			);
		} elseif ( false !== $known ) {
			delete_option( self::UNMET );
		}
		return $server;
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
