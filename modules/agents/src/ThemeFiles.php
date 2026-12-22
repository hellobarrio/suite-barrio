<?php

namespace BarrioSuite\Agents;

use CompileError;
use WP_Error;
use WP_REST_Request;
use WP_Session_Tokens;

/**
 * Codice del tema degli Agenti AI (edit_themes): i file del tema attivo, con le protezioni dell'editor dei file di
 * WordPress (la sua capability, che DISALLOW_FILE_EDIT toglie a tutti, e le sue estensioni), più il controllo della
 * sintassi del PHP e del JSON e, dopo aver scritto un file PHP, una prova dal vivo del sito: se si ferma, il file torna
 * com'era. Si scrive solo nel tema attivo: il genitore si legge, perché un suo aggiornamento cancellerebbe le modifiche.
 * Un file a sé perché c'è solo nel branch con l'updater da GitHub: WordPress.org non accetta gli strumenti AI che
 * scrivono codice eseguito sul sito (docs/release.md).
 *
 * @phpstan-import-type Row from Abilities
 */
final class ThemeFiles {

	// Il contenuto di prima resta nel registro, per Annulla.
	private const MAX_BYTES = 1048576;

	// Un file si legge a pezzi di righe intere: sotto Abilities::MAX_CHARS anche con l'escape del JSON.
	private const CHUNK = 80000;

	private const MATCHES = 50;

	// Le estensioni PHP di wp_get_theme_file_editable_extensions().
	private const PHP = [ 'php', 'inc', 'include', 'phtml', 'phps', 'php3', 'php4', 'php5', 'php7' ];

	// Gli indici del template che validate_current_theme() cerca.
	private const INDEXES = [ 'index.php', 'templates/index.html', 'block-templates/index.html' ];

	/** @return array<lowercase-string, Row> Codice del tema, se il sito permette di modificare i file. */
	public static function rows(): array {
		if ( ! self::editable() ) {
			return [];
		}
		$rows = [
			'code-list-files'  => [
				'label'       => __( 'List the theme files', 'barrio-suite' ),
				'description' => __( 'Lists the files of the active theme (theme) and, for a child theme, of its parent (parent) that the theme file editor of WordPress can change, by path from the folder of the themes. Only the files of the active theme can be written.', 'barrio-suite' ),
				'route'       => Theme::FILES,
			],
			'code-get-file'    => [
				'label'       => __( 'Get a theme file', 'barrio-suite' ),
				'description' => __( 'Returns the text of one file of the active theme or of its parent, in pieces of whole lines: lines is how many the file has, from and to the ones returned, next the line to start the next piece from (offset), when there is one.', 'barrio-suite' ),
				'route'       => Theme::FILES . '/(?P<file>.+)',
				'args'        => [ 'offset' ],
			],
			'code-search'      => [
				'label'       => __( 'Search the theme files', 'barrio-suite' ),
				'description' => __( 'Searches a text in the files of the active theme and of its parent, without regard to case: the first 50 lines that have it, each with file and line number, and how many there are in all.', 'barrio-suite' ),
				'route'       => '/barrio/v1/theme/search',
			],
			'code-create-file' => [
				'label'       => __( 'Create a theme file', 'barrio-suite' ),
				'description' => __( 'Creates a file in the folder of the active theme, with the folders it needs, of a type the theme file editor of WordPress allows (PHP, CSS, JavaScript, JSON, HTML…), up to 1 MB. A PHP or JSON file with a syntax error is refused, and the site is tried with a new PHP file: if it stops, the file goes away and the answer says the error and the line.', 'barrio-suite' ),
				'route'       => Theme::FILES . '/(?P<file>.+)',
				'undo'        => 'file',
				'method'      => 'POST',
				'live'        => true,
				'idempotent'  => false,
			],
			'code-update-file' => [
				'label'       => __( 'Update a theme file', 'barrio-suite' ),
				'description' => __( 'Writes one file of the active theme again, whole (content) or only some pieces (replace). A PHP or JSON file with a syntax error is refused, and after a PHP file the site is tried: if it stops, the file goes back as it was and the answer says the error and the line, to fix. An update of a theme made by others, such as one from WordPress.org, deletes the changes to its files: say so before changing one, and propose a child theme.', 'barrio-suite' ),
				'route'       => Theme::FILES . '/(?P<file>.+)',
				'undo'        => 'file',
				'method'      => 'PUT',
				'schema'      => [ Abilities::class, 'replace_arg' ],
				'destructive' => true,
				'live'        => true,
			],
			'code-delete-file' => [
				'label'       => __( 'Delete a theme file', 'barrio-suite' ),
				'description' => __( 'Deletes one file of the active theme. After a PHP file the site is tried: if it stops, because something needed the file, the file comes back and the answer says the error.', 'barrio-suite' ),
				'route'       => Theme::FILES . '/(?P<file>.+)',
				'undo'        => 'file',
				'method'      => 'DELETE',
				'destructive' => true,
				'live'        => true,
			],
		];
		return array_map(
			static fn( array $row ): array => $row + [
				'group' => 'code',
				'cap'   => 'edit_themes',
			],
			$rows
		);
	}

	/**
	 * Se i file del tema si possono modificare sul sito: non con DISALLOW_FILE_EDIT o DISALLOW_FILE_MODS, come l'editor
	 * del core. Senza, il gruppo Codice non c'è, e la card Strumenti lo dice.
	 */
	public static function editable(): bool {
		return ! ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) && wp_is_file_mod_allowed( 'capability_edit_themes' );
	}

	/**
	 * Per la card Strumenti: il nome del gruppo, cosa permettono i suoi interruttori e, se il sito non lascia
	 * modificare i file, perché il gruppo non c'è. Da qui e non dal JavaScript, che è lo stesso dove questo file manca.
	 *
	 * @return array{label: string, help: array{read: string, write: string}, off: string|null}
	 */
	public static function texts(): array {
		return [
			'label' => __( 'Theme code', 'barrio-suite' ),
			'help'  => [
				'read'  => __( 'Reads and searches the files of the theme on the server, PHP included: for developers who may edit the theme files.', 'barrio-suite' ),
				'write' => __( 'Creates, changes and deletes theme files. A PHP file that stops the site goes back; an update of the theme deletes the changes.', 'barrio-suite' ),
			],
			'off'   => self::editable() ? null : __( 'Theme code is not here: editing the theme files is turned off on this site (DISALLOW_FILE_EDIT or DISALLOW_FILE_MODS in wp-config.php, or a restriction of the site, often set by a security plugin or the hosting).', 'barrio-suite' ),
		];
	}

	public static function register(): void {
		$files   = static fn(): bool => current_user_can( 'edit_themes' );
		$content = static fn( bool $required ): array => [
			'content' => [
				'type'        => 'string',
				'required'    => $required,
				'description' => __( 'The whole text of the file.', 'barrio-suite' ),
			],
		];
		register_rest_route(
			'barrio/v1',
			'/theme/files',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'files' ],
				'permission_callback' => $files,
			]
		);
		register_rest_route(
			'barrio/v1',
			'/theme/search',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'search' ],
				'permission_callback' => $files,
				'args'                => [
					'text' => [
						'type'        => 'string',
						'minLength'   => 2,
						'required'    => true,
						'description' => __( 'The text to look for.', 'barrio-suite' ),
					],
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/theme/files/(?P<file>.+)',
			[
				'args' => [
					'file' => [
						'type'        => 'string',
						'description' => __( 'The path of the file from the folder of the themes, as List the theme files gives it, like mytheme/functions.php.', 'barrio-suite' ),
					],
				],
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'read' ],
					'permission_callback' => $files,
					'args'                => [
						'offset'  => [
							'type'        => 'integer',
							'minimum'     => 1,
							'default'     => 1,
							'description' => __( 'The line to start from.', 'barrio-suite' ),
						],
						// edit: il file intero, per Annulla e replace (Abilities::current()).
						'context' => [
							'type'    => 'string',
							'enum'    => [ 'view', 'edit' ],
							'default' => 'view',
						],
					],
				],
				[
					'methods'             => 'POST',
					'callback'            => [ self::class, 'write' ],
					'permission_callback' => $files,
					'args'                => $content( true ),
				],
				[
					'methods'             => 'PUT',
					'callback'            => [ self::class, 'write' ],
					'permission_callback' => $files,
					// Non obbligatorio per lo schema dell'abilità: replace lo diventa (Abilities::replace()).
					'args'                => $content( false ),
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ self::class, 'delete' ],
					'permission_callback' => $files,
				],
			]
		);
	}

	/** @return array{theme: string, parent: string|null, files: list<string>} */
	public static function files(): array {
		$theme = wp_get_theme();
		return [
			'theme'  => $theme->get_stylesheet(),
			'parent' => $theme->parent() ? $theme->get_template() : null,
			'files'  => array_keys( self::all() ),
		];
	}

	/** @return array{items: list<array{file: string, line: int, text: string}>, total: int} */
	public static function search( WP_REST_Request $request ): array {
		$text  = (string) $request['text'];
		$items = [];
		$total = 0;
		foreach ( self::all() as $file => $path ) {
			if ( filesize( $path ) > self::MAX_BYTES ) {
				continue;
			}
			foreach ( explode( "\n", self::get( $path ) ) as $index => $line ) {
				if ( false !== mb_stripos( $line, $text ) && ++$total <= self::MATCHES ) {
					$items[] = [
						'file' => $file,
						'line' => $index + 1,
						'text' => mb_strimwidth( trim( $line ), 0, 200, '…' ),
					];
				}
			}
		}
		return [
			'items' => $items,
			'total' => $total,
		];
	}

	/** @return array<string, mixed>|WP_Error */
	public static function read( WP_REST_Request $request ): array|WP_Error {
		$file = (string) $request['file'];
		$path = self::path( $file, false );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		if ( ! is_file( $path ) ) {
			return self::missing( $file );
		}
		$text = self::get( $path );
		if ( 'edit' === $request['context'] ) {
			return [
				'file'    => $file,
				'content' => $text,
			];
		}
		$lines = explode( "\n", $text );
		$from  = (int) $request['offset'];
		if ( $from > count( $lines ) ) {
			/* translators: 1: a line number, 2: a file path, 3: how many lines the file has. */
			return new WP_Error( 'barrio_theme_offset', sprintf( __( 'Line %1$d is past the end of %2$s, which has %3$d lines.', 'barrio-suite' ), $from, $file, count( $lines ) ), [ 'status' => 400 ] );
		}
		$to   = $from - 1;
		$size = 0;
		foreach ( array_slice( $lines, $from - 1 ) as $line ) {
			$size += strlen( $line ) + 1;
			if ( $size > self::CHUNK ) {
				break;
			}
			++$to;
		}
		if ( $to < $from ) {
			/* translators: 1: a line number, 2: a file path. */
			return new WP_Error( 'barrio_theme_line', sprintf( __( 'Line %1$d of %2$s is too long to be read here, as in a minified file.', 'barrio-suite' ), $from, $file ), [ 'status' => 400 ] );
		}
		return [
			'file'    => $file,
			'content' => implode( "\n", array_slice( $lines, $from - 1, $to - $from + 1 ) ),
			'lines'   => count( $lines ),
			'from'    => $from,
			'to'      => $to,
		] + ( $to < count( $lines ) ? [ 'next' => $to + 1 ] : [] );
	}

	/**
	 * Crea (POST) o riscrive (PUT) un file del tema attivo, dopo il controllo della sintassi; un file PHP si prova dal
	 * vivo (settle()).
	 *
	 * @return array{file: string, lines: int}|WP_Error
	 */
	public static function write( WP_REST_Request $request ): array|WP_Error {
		$file   = (string) $request['file'];
		$path   = self::path( $file, true );
		$create = $request->is_method( 'POST' );
		$text   = $request['content'];
		$error  = match ( true ) {
			is_wp_error( $path ) => $path,
			$create && file_exists( $path ) => new WP_Error(
				'barrio_theme_exists',
				/* translators: %s: a file path. */
				sprintf( __( '%s already exists.', 'barrio-suite' ), $file ),
				[ 'status' => 409 ]
			),
			! $create && ! is_file( $path ) => self::missing( $file ),
			! is_string( $text ) => new WP_Error( 'barrio_theme_content', __( 'The text of the file (content) is missing.', 'barrio-suite' ), [ 'status' => 400 ] ),
			strlen( $text ) > self::MAX_BYTES || ( ! $create && filesize( $path ) > self::MAX_BYTES ) => self::large( $file ),
			! $create && ! wp_is_valid_utf8( self::get( $path ) ) => self::encoding( $file ),
			default => self::check( $file, $text ),
		};
		if ( $error ) {
			return $error;
		}
		$before = $create ? null : self::get( $path );
		if ( ! wp_mkdir_p( dirname( $path ) ) || ! self::put( $path, $text ) ) {
			return self::unwritable( $file );
		}
		return self::settle( $file, $path, $before ) ?? [
			'file'  => $file,
			'lines' => substr_count( $text, "\n" ) + 1,
		];
	}

	/** @return array{file: string, deleted: true}|WP_Error */
	public static function delete( WP_REST_Request $request ): array|WP_Error {
		$file = (string) $request['file'];
		$path = self::path( $file, true );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		if ( ! is_file( $path ) ) {
			return self::missing( $file );
		}
		if ( self::needed( $path ) ) {
			/* translators: %s: a file path. */
			return new WP_Error( 'barrio_theme_needed', sprintf( __( '%s cannot be deleted: without it WordPress would switch the site to another theme.', 'barrio-suite' ), $file ), [ 'status' => 400 ] );
		}
		if ( filesize( $path ) > self::MAX_BYTES ) {
			return self::large( $file );
		}
		$before = self::get( $path );
		if ( ! wp_is_valid_utf8( $before ) ) {
			return self::encoding( $file );
		}
		if ( ! self::put( $path, null ) ) {
			return self::unwritable( $file );
		}
		return self::settle( $file, $path, $before ) ?? [
			'file'    => $file,
			'deleted' => true,
		];
	}

	/**
	 * Il percorso sul disco di un file del tema attivo o, per leggerlo, del genitore, dal percorso che parte dalla
	 * cartella dei temi: solo un tipo che l'editor dei temi del core modifica, dentro la cartella del tema anche
	 * seguendo i link simbolici.
	 */
	private static function path( string $file, bool $write ): string|WP_Error {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$theme  = wp_get_theme();
		$themes = [ $theme->get_stylesheet() => $theme->get_stylesheet_directory() ];
		if ( ! $write ) {
			$themes[ $theme->get_template() ] = $theme->get_template_directory();
		}
		foreach ( $themes as $slug => $dir ) {
			$relative = str_starts_with( $file, "{$slug}/" ) ? substr( $file, strlen( $slug ) + 1 ) : '';
			if ( '' === $relative ) {
				continue;
			}
			$parts = explode( '/', $relative );
			if ( preg_match( '/[\x00-\x1f\\\\]/', $relative ) || array_intersect( $parts, [ '', '.', '..' ] ) || 0 !== validate_file( $relative ) ) {
				break;
			}
			if ( ! in_array( strtolower( pathinfo( $relative, PATHINFO_EXTENSION ) ), wp_get_theme_file_editable_extensions( $theme ), true ) ) {
				/* translators: %s: a file path. */
				return new WP_Error( 'barrio_theme_type', sprintf( __( '%s is not a type of file that the theme file editor of WordPress changes.', 'barrio-suite' ), $file ), [ 'status' => 400 ] );
			}
			$path     = "{$dir}/{$relative}";
			$existing = $path;
			// Un link rotto ferma la risalita: realpath() non lo risolve, e scrivere lo seguirebbe fuori dal tema.
			while ( ! file_exists( $existing ) && ! is_link( $existing ) && dirname( $existing ) !== $existing ) {
				$existing = dirname( $existing );
			}
			$root = (string) realpath( $dir );
			$real = (string) realpath( $existing );
			if ( '' !== $root && ( $real === $root || str_starts_with( $real, "{$root}/" ) ) ) {
				return $path;
			}
			break;
		}
		if ( $write && $theme->parent() && str_starts_with( $file, $theme->get_template() . '/' ) ) {
			return new WP_Error( 'barrio_theme_parent', __( 'The parent theme is only read: an update of it would delete the change. Change the file in the active theme, which can override it.', 'barrio-suite' ), [ 'status' => 403 ] );
		}
		return new WP_Error(
			'barrio_theme_path',
			/* translators: 1: a file path, 2: the folder of the active theme. */
			sprintf( __( '%1$s is not a file of the active theme: give its path from the folder of the themes, like %2$s/functions.php, as List the theme files does.', 'barrio-suite' ), $file, $theme->get_stylesheet() ),
			[ 'status' => 400 ]
		);
	}

	/**
	 * Lo style.css del tema attivo o, in un tema senza genitore, l'ultimo indice del template: senza, WordPress passa
	 * a un altro tema (validate_current_theme()), e Annulla non trova più il file. Per un tema figlio contano gli indici
	 * del genitore, che qui si legge soltanto.
	 */
	private static function needed( string $path ): bool {
		$theme = wp_get_theme();
		$dir   = $theme->get_stylesheet_directory();
		if ( "{$dir}/style.css" === $path ) {
			return true;
		}
		$indexes = array_filter( array_map( static fn( string $index ): string => "{$dir}/{$index}", self::INDEXES ), 'file_exists' );
		return ! $theme->parent() && array_values( $indexes ) === [ $path ];
	}

	/**
	 * @return array<string, string> Per percorso dalla cartella dei temi, i file che l'editor dei temi modifica, del tema
	 *                               attivo e del genitore. Senza quelli a cui porta un link fuori dal tema, come in path().
	 */
	private static function all(): array {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$theme      = wp_get_theme();
		$extensions = wp_get_theme_file_editable_extensions( $theme );
		$files      = [];
		foreach ( array_filter( [ $theme, $theme->parent() ] ) as $item ) {
			$root = (string) realpath( $item->get_stylesheet_directory() );
			foreach ( (array) $item->get_files( null, -1 ) as $relative => $path ) {
				if ( in_array( strtolower( pathinfo( (string) $relative, PATHINFO_EXTENSION ) ), $extensions, true ) && str_starts_with( (string) realpath( (string) $path ), "{$root}/" ) ) {
					$files[ $item->get_stylesheet() . "/{$relative}" ] = (string) $path;
				}
			}
		}
		ksort( $files );
		return $files;
	}

	private static function php( string $file ): bool {
		return in_array( strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ), self::PHP, true );
	}

	// null se il file non ha errori di sintassi: il PHP e il JSON; gli altri tipi non si controllano.
	private static function check( string $file, string $text ): ?WP_Error {
		$line    = 0;
		$message = '';
		if ( self::php( $file ) ) {
			try {
				token_get_all( $text, TOKEN_PARSE ); // @phpstan-ignore function.resultUnused (conta solo l'errore)
			} catch ( CompileError $error ) {
				$line    = $error->getLine();
				$message = $error->getMessage();
			}
		} elseif ( 'json' === strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) ) {
			json_decode( $text );
			$message = JSON_ERROR_NONE === json_last_error() ? '' : json_last_error_msg();
		}
		return '' === $message ? null : new WP_Error(
			'barrio_theme_syntax',
			$line
				/* translators: 1: a line number, 2: a file path, 3: the error. */
				? sprintf( __( 'Syntax error on line %1$d of %2$s: %3$s. Nothing was written.', 'barrio-suite' ), $line, $file, $message )
				/* translators: 1: a file path, 2: the error. */
				: sprintf( __( 'Syntax error in %1$s: %2$s. Nothing was written.', 'barrio-suite' ), $file, $message ),
			[ 'status' => 400 ]
		);
	}

	/**
	 * Scrive un file, o lo elimina (null), e svuota la cache del tema (anche i pattern), come l'editor del core. Il testo
	 * va in un file accanto, che poi prende il posto di quello di prima: con il disco o la quota pieni quello resta intero.
	 */
	private static function put( string $path, ?string $text ): bool {
		if ( null === $text ) {
			wp_delete_file( $path );
			$done = ! file_exists( $path );
		} else {
			// Un link dentro il tema resta un link.
			$target = realpath( $path ) ?: $path;
			$exists = file_exists( $target );
			$temp   = "{$target}." . bin2hex( random_bytes( 8 ) ) . '.tmp';
			// phpcs:disable WordPress.WP.AlternativeFunctions -- come l'editor dei file del core, senza credenziali FTP.
			$done = ( ! $exists || is_writable( $target ) )
				&& strlen( $text ) === file_put_contents( $temp, $text )
				&& ( ! $exists || chmod( $temp, fileperms( $target ) & 0777 ) )
				&& rename( $temp, $target );
			// phpcs:enable
			if ( ! $done ) {
				wp_delete_file( $temp );
			}
		}
		wp_opcache_invalidate( $path, true );
		wp_get_theme()->cache_delete();
		return $done;
	}

	/**
	 * Dopo una scrittura o un'eliminazione, come l'editor del core: la cache di theme.json si svuota e un file PHP si
	 * prova dal vivo; se il sito si ferma, il file torna com'era ($before, null se non c'era).
	 */
	private static function settle( string $file, string $path, ?string $before ): ?WP_Error {
		if ( 'json' === strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
			wp_clean_theme_json_cache();
		}
		$error = self::php( $path ) ? self::loopback() : null;
		if ( null === $error ) {
			return null;
		}
		$after = is_file( $path ) ? self::get( $path ) : null;
		if ( ! self::put( $path, $before ) ) {
			/* translators: 1: a file path, 2: the error, or nothing. */
			return new WP_Error( 'barrio_theme_restore', sprintf( __( 'The change to %1$s did not pass the check of the site, and the file could not be put back as it was: the change is still there. Put the file back by SFTP or from a backup. %2$s', 'barrio-suite' ), $file, $error['message'] ?? '' ), [ 'status' => 500 ] );
		}
		$empty = $error['empty'] ?? [];
		if ( $empty ) {
			// Una pagina vuota anche prima, come la home di un tema headless, non dipende dalla modifica.
			if ( ! array_diff( $empty, self::loopback()['empty'] ?? [] ) ) {
				return self::put( $path, $after ) ? null : self::unwritable( $file );
			}
			/* translators: 1: a file path, 2: the address of a page. */
			return new WP_Error( 'barrio_theme_empty', sprintf( __( 'After the change to %1$s this page came out empty: %2$s. Nothing stays changed.', 'barrio-suite' ), $file, implode( ', ', $empty ) ), [ 'status' => 400 ] );
		}
		$fatal = $error['line'] ?? null;
		return new WP_Error(
			'barrio_theme_php',
			null === $fatal
				/* translators: %s: a file path. */
				? sprintf( __( 'The site could not call itself to try %s, so nothing stays changed. Tools → Site Health says why: until then PHP files cannot be changed here.', 'barrio-suite' ), $file )
				/* translators: 1: a file path, 2: the error, 3: the file of the error, 4: its line. */
				: sprintf( __( 'After the change to %1$s the site stopped with this error: %2$s, in %3$s on line %4$d. Nothing stays changed.', 'barrio-suite' ), $file, $error['message'] ?? '', $error['file'] ?? '', (int) $fatal ),
			[ 'status' => null === $fatal ? 500 : 400 ]
		);
	}

	/**
	 * La prova dal vivo dell'editor dei file del core (wp_edit_theme_plugin_file()), con la chiave che fa scrivere al sito
	 * l'errore fatale (wp_start_scraping_edited_file_errors()): admin-ajax.php con un'azione che nessuno gestisce, che
	 * carica il tema e admin_init come l'admin ma senza sessione; la home; e la Bacheca, da cui si annulla, con una
	 * sessione breve di chi scrive, perché via MCP o WhatsApp i suoi cookie non ci sono. Della Bacheca contano solo
	 * l'errore fatale e la pagina vuota: un secondo fattore o un'altra protezione possono non lasciarla aprire.
	 *
	 * @return array{message?: string, file?: string, line?: int, empty?: list<string>}|null L'errore, senza line se il
	 *                                                                                       sito non risponde, o le
	 *                                                                                       pagine vuote.
	 */
	private static function loopback(): ?array {
		$key   = md5( wp_generate_password( 32, false ) );
		$nonce = wp_generate_password( 32, false );
		set_transient( "scrape_key_{$key}", $nonce, 60 );
		$headers = [ 'Cache-Control' => 'no-cache' ];
		// Come il core, per un sito dietro una password del server; mai l'application password di chi scrive via MCP.
		if ( isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) && ! did_action( 'application_password_did_authenticate' ) ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) . ':' . wp_unslash( $_SERVER['PHP_AUTH_PW'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- le credenziali, come le manda il core.
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 );
		}
		$user      = get_current_user_id();
		$sessions  = WP_Session_Tokens::get_instance( $user );
		$dashboard = admin_url( 'index.php' );
		$result    = null;
		$empty     = [];
		// Senza action admin-ajax.php si ferma prima di admin_init.
		foreach ( [ admin_url( 'admin-ajax.php?action=barrio_theme_check' ), home_url( '/' ), $dashboard ] as $url ) {
			$request = add_query_arg(
				[
					'wp_scrape_key'   => $key,
					'wp_scrape_nonce' => $nonce,
				],
				$url
			);
			$session = $dashboard === $url;
			$token   = '';
			if ( $session ) {
				// Le prove durano: un accesso o un'uscita dell'utente nel frattempo restano.
				wp_cache_delete( $user, 'user_meta' );
				$token = $sessions->create( time() + MINUTE_IN_SECONDS );
			}
			$args = [
				'headers'     => $headers,
				'cookies'     => $session ? self::cookies( $url, $token ) : [],
				'timeout'     => 100,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- il filtro del core.
				// I cookie non vanno altrove.
				'redirection' => $session ? 0 : 5,
			];
			$start = "###### wp_scraping_result_start:{$key} ######";
			$end   = "###### wp_scraping_result_end:{$key} ######";

			$response = wp_remote_get( $request, $args );
			// WordPress scrive l'esito anche nella risposta di un reindirizzamento, come quello di un sito headless al
			// frontend, che non lo conosce.
			if ( ! $session && ! str_contains( wp_remote_retrieve_body( $response ), $start ) ) {
				$response = wp_remote_get( $request, [ 'redirection' => 0 ] + $args );
			}
			if ( $session ) {
				wp_cache_delete( $user, 'user_meta' );
				$sessions->destroy( $token );
			}
			$body   = wp_remote_retrieve_body( $response );
			$from   = strpos( $body, $start );
			$to     = false === $from ? false : strpos( $body, $end, $from );
			$result = false === $to ? [] : json_decode( trim( substr( $body, $from + strlen( $start ), $to - $from - strlen( $start ) ) ), true );
			if ( true !== $result && ( ! $session || isset( $result['line'] ) ) ) {
				break;
			}
			if ( true === $result && 200 === wp_remote_retrieve_response_code( $response ) && '' === trim( substr( $body, 0, (int) $from ) ) ) {
				$empty[] = $url;
			}
			$result = true;
		}
		delete_transient( "scrape_key_{$key}" );
		if ( true !== $result ) {
			return (array) $result;
		}
		return $empty ? [ 'empty' => $empty ] : null;
	}

	/** @return array<string, string> I cookie di accesso dell'utente corrente per una pagina dell'admin. */
	private static function cookies( string $url, string $token ): array {
		$user    = get_current_user_id();
		$expires = time() + MINUTE_IN_SECONDS;
		$scheme  = 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ? 'secure_auth' : 'auth';
		// Codificati come li scrive setcookie(): un nome utente può avere un + o uno spazio.
		return array_map(
			'rawurlencode',
			[
				constant( 'auth' === $scheme ? 'AUTH_COOKIE' : 'SECURE_AUTH_COOKIE' ) => wp_generate_auth_cookie( $user, $expires, $scheme, $token ),
				constant( 'LOGGED_IN_COOKIE' ) => wp_generate_auth_cookie( $user, $expires, 'logged_in', $token ),
			]
		);
	}

	private static function get( string $path ): string {
		return (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- un file del tema.
	}

	private static function missing( string $file ): WP_Error {
		/* translators: %s: a file path. */
		return new WP_Error( 'barrio_theme_missing', sprintf( __( '%s does not exist.', 'barrio-suite' ), $file ), [ 'status' => 404 ] );
	}

	private static function large( string $file ): WP_Error {
		/* translators: %s: a file path. */
		return new WP_Error( 'barrio_theme_large', sprintf( __( '%s is larger than 1 MB: it cannot be changed here, because Undo keeps it whole.', 'barrio-suite' ), $file ), [ 'status' => 400 ] );
	}

	private static function encoding( string $file ): WP_Error {
		/* translators: %s: a file path. */
		return new WP_Error( 'barrio_theme_encoding', sprintf( __( '%s is not in UTF-8: it cannot be changed here, because Undo would lose its accents. Convert it to UTF-8 first.', 'barrio-suite' ), $file ), [ 'status' => 400 ] );
	}

	private static function unwritable( string $file ): WP_Error {
		/* translators: %s: a file path. */
		return new WP_Error( 'barrio_theme_unwritable', sprintf( __( '%s could not be written: WordPress cannot write in the folder of the theme.', 'barrio-suite' ), $file ), [ 'status' => 500 ] );
	}
}
