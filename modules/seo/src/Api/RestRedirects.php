<?php

namespace BarrioSuite\Seo\Api;

use BarrioSuite\Database\Db;
use BarrioSuite\Seo\RedirectCode;
use BarrioSuite\Seo\Redirects;
use BarrioSuite\Seo\Repository\RedirectRepository;
use RuntimeException;
use SplTempFileObject;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * SEO → Redirect (barrio_manage_seo): ricerca, filtri, ordinamento e pagine sul server; creazione, modifica,
 * eliminazione, esportazione e importazione in CSV. La sorgente si normalizza come le richieste del sito
 * (Redirects::path()).
 *
 * @phpstan-import-type Redirect from RedirectRepository
 */
final class RestRedirects {

	public const PER_PAGE = 20;

	/** @return array<string, array<string, mixed>> Le proprietà di un redirect, anche per le righe di un CSV. */
	private static function fields(): array {
		return [
			'source' => [
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 768,
				'required'  => true,
			],
			// Un percorso o un URL assoluto; senza, solo con il 410.
			'target' => [
				'type'      => [ 'string', 'null' ],
				'maxLength' => 2048,
			],
			'code'   => [
				'type'     => 'integer',
				'enum'     => array_column( RedirectCode::cases(), 'value' ),
				'required' => true,
			],
			'note'   => [
				'type'      => [ 'string', 'null' ],
				'maxLength' => 255,
			],
		];
	}

	/** @return array<string, string> Le colonne del CSV, nell'ordine, con i nomi della tabella dell'admin. */
	private static function columns(): array {
		return [
			'source' => __( 'From', 'barrio-suite' ),
			'target' => __( 'To', 'barrio-suite' ),
			'code'   => __( 'Type', 'barrio-suite' ),
			'note'   => __( 'Note', 'barrio-suite' ),
		];
	}

	public static function register(): void {
		$codes    = array_column( RedirectCode::cases(), 'value' );
		$redirect = self::fields();
		register_rest_route(
			'barrio/v1',
			'/seo/redirects',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'list' ],
					'permission_callback' => static fn(): bool => current_user_can( 'barrio_manage_seo' ),
					'args'                => [
						'search' => [
							'type'    => 'string',
							'default' => '',
						],
						'code'   => [
							'type' => 'integer',
							'enum' => $codes,
						],
						// Assente = automatici e a mano.
						'auto'   => [ 'type' => 'boolean' ],
						'sort'   => [
							'type'    => 'string',
							'enum'    => [ 'source', 'target', 'code', 'note', 'updated_at' ],
							'default' => 'updated_at',
						],
						'order'  => [
							'type'    => 'string',
							'enum'    => [ 'asc', 'desc' ],
							'default' => 'desc',
						],
						'page'   => [
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						],
					],
				],
				[
					'methods'             => 'POST',
					'callback'            => [ self::class, 'create' ],
					'permission_callback' => static fn(): bool => current_user_can( 'barrio_manage_seo' ),
					'args'                => $redirect,
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/seo/redirects/(?P<id>\d+)',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'get' ],
					'permission_callback' => static fn(): bool => current_user_can( 'barrio_manage_seo' ),
				],
				[
					'methods'             => 'PUT',
					'callback'            => [ self::class, 'update' ],
					'permission_callback' => static fn(): bool => current_user_can( 'barrio_manage_seo' ),
					'args'                => $redirect,
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ self::class, 'delete' ],
					'permission_callback' => static fn(): bool => current_user_can( 'barrio_manage_seo' ),
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/seo/redirects/export',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'export' ],
				'permission_callback' => static fn(): bool => current_user_can( 'barrio_manage_seo' ),
			]
		);
		register_rest_route(
			'barrio/v1',
			'/seo/redirects/import',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'import' ],
				'permission_callback' => static fn(): bool => current_user_can( 'barrio_manage_seo' ),
				'args'                => [
					'csv'   => [
						'type'     => 'string',
						'required' => true,
					],
					// Senza, è l'anteprima.
					'apply' => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			]
		);
		register_rest_route(
			'barrio/v1',
			'/seo/redirects/bulk',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'bulk' ],
				'permission_callback' => static fn(): bool => current_user_can( 'barrio_manage_seo' ),
				'args'                => [
					'action' => [
						'type'     => 'string',
						'enum'     => [ 'delete' ],
						'required' => true,
					],
					'ids'    => [
						'type'     => 'array',
						'items'    => [ 'type' => 'integer' ],
						'minItems' => 1,
						'required' => true,
					],
				],
			]
		);
	}

	public static function list( WP_REST_Request $request ): WP_REST_Response {
		$page = RedirectRepository::page(
			[
				'search' => (string) $request['search'],
				'code'   => null === $request['code'] ? null : (int) $request['code'],
				'auto'   => null === $request['auto'] ? null : (bool) $request['auto'],
			],
			(string) $request['sort'],
			(string) $request['order'],
			(int) $request['page'],
			self::PER_PAGE
		);
		return new WP_REST_Response(
			[
				'rows'  => array_map( [ self::class, 'format' ], $page['redirects'] ),
				'total' => $page['total'],
			]
		);
	}

	public static function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::write( $request, null );
	}

	public static function get( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$redirect = RedirectRepository::get( (int) $request['id'] );
		return null === $redirect ? self::not_found() : new WP_REST_Response( self::format( $redirect ) );
	}

	public static function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = (int) $request['id'];
		return null === RedirectRepository::get( $id ) ? self::not_found() : self::write( $request, $id );
	}

	public static function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! RedirectRepository::delete( (int) $request['id'] ) ) {
			return self::not_found();
		}
		do_action( 'barrio_seo_changed', 'redirects' );
		return new WP_REST_Response( [ 'deleted' => true ] );
	}

	public static function bulk( WP_REST_Request $request ): WP_REST_Response {
		$deleted = RedirectRepository::delete( ...array_map( 'intval', (array) $request['ids'] ) );
		if ( $deleted ) {
			do_action( 'barrio_seo_changed', 'redirects' );
		}
		return new WP_REST_Response( [ 'deleted' => $deleted ] );
	}

	/**
	 * Tutti, nel CSV che legge import(): per Excel, con il BOM e il separatore della lingua del sito, come
	 * l'esportazione delle registrazioni. Il file lo scarica l'admin.
	 */
	public static function export(): WP_REST_Response {
		global $wp_locale;
		$separator = ',' === $wp_locale->number_format['decimal_point'] ? ';' : ',';
		$file      = new SplTempFileObject();
		$file->fputcsv( array_values( self::columns() ), $separator, '"', '' );
		foreach ( RedirectRepository::all() as $redirect ) {
			// CSV injection: una nota che inizia con = + - @ sarebbe una formula. import() toglie l'apice.
			$note = (string) preg_replace( '/^(?=[=+\-@\t\r])/', "'", (string) $redirect['note'] );
			$file->fputcsv( [ $redirect['source'], $redirect['target'], $redirect['code']->value, $note ], $separator, '"', '' );
		}
		$size = (int) $file->ftell();
		$file->rewind();
		return new WP_REST_Response(
			[
				'name' => 'redirects-' . wp_date( 'Y-m-d' ) . '.csv',
				'csv'  => "\u{FEFF}" . $file->fread( $size ),
			]
		);
	}

	/**
	 * Un CSV con le colonne di export(), con i nomi nella prima riga; senza tipo, un 301. Un indirizzo che ha già
	 * un redirect lo sostituisce. L'anteprima fa le stesse scritture e le annulla, così dice esattamente cosa farà.
	 */
	public static function import( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$rows = self::rows( (string) $request['csv'] );
		// Ogni riga sono alcune query, due volte con l'anteprima: un file molto lungo supererebbe il tempo di PHP.
		if ( count( $rows ) > 5000 ) {
			/* translators: %s: maximum number of rows, for example "5,000". */
			return new WP_Error( 'barrio_redirects_too_many', sprintf( __( 'The file has more than %s redirects: split it into smaller files, each with the header row.', 'barrio-suite' ), number_format_i18n( 5000 ) ), [ 'status' => 400 ] );
		}
		$report  = [
			'created' => 0,
			'updated' => 0,
			'errors'  => [],
		];
		$preview = new RuntimeException();
		try {
			Db::transaction(
				static function () use ( $request, $rows, $preview, &$report ): void {
					$seen = [];
					foreach ( $rows as $row => $cells ) {
						$redirect         = array_combine( array_keys( self::columns() ), array_pad( array_slice( $cells, 0, 4 ), 4, '' ) );
						$redirect['code'] = '' === $redirect['code'] ? '301' : $redirect['code'];
						$source           = Redirects::path( $redirect['source'] );
						$error            = self::invalid( $redirect );
						if ( null === $error && isset( $seen[ $source ] ) ) {
							/* translators: %d: number of a row of the imported file. */
							$error = new WP_Error( 'barrio_invalid_redirect', sprintf( __( 'Same source as row %d.', 'barrio-suite' ), $seen[ $source ] ) );
						}
						$seen[ $source ] ??= $row;
						$id                = null === $error && wp_is_valid_utf8( $source ) ? RedirectRepository::find( $source )['id'] ?? null : null;
						$saved             = $error ?? self::save( $redirect['source'], $redirect['target'], (int) $redirect['code'], $redirect['note'], $id );
						if ( $saved instanceof WP_Error ) {
							$report['errors'][] = [
								'row'     => $row,
								'source'  => $redirect['source'],
								'message' => $saved->get_error_message(),
							];
						} else {
							++$report[ null === $id ? 'created' : 'updated' ];
						}
					}
					if ( ! $request['apply'] ) {
						throw $preview;
					}
				}
			);
		} catch ( RuntimeException $e ) {
			if ( $e !== $preview ) {
				throw $e;
			}
		}
		if ( $request['apply'] && $report['created'] + $report['updated'] > 0 ) {
			do_action( 'barrio_seo_changed', 'redirects' );
		}
		return new WP_REST_Response( $report );
	}

	/**
	 * Le righe di un CSV, numerate come nel foglio di calcolo, senza la prima se ha i nomi delle colonne (non è
	 * già un redirect: una sorgente inizia con / o con http) e senza quelle vuote. Il separatore è quello che la prima riga usa di più: Excel in italiano scrive il punto e virgola.
	 *
	 * @return array<int, array<int, string>>
	 */
	private static function rows( string $csv ): array {
		$csv   = (string) preg_replace( '/^\x{FEFF}/u', '', $csv );
		$first = strtok( $csv, "\r\n" );
		$file  = new SplTempFileObject();
		$file->fwrite( $csv );
		$file->rewind();
		$file->setFlags( SplTempFileObject::READ_CSV );
		$file->setCsvControl( substr_count( (string) $first, ';' ) > substr_count( (string) $first, ',' ) ? ';' : ',', '"', '' );
		$rows = [];
		$row  = 0;
		foreach ( $file as $cells ) {
			// L'apice che export() mette davanti a una formula.
			$cells = array_map( static fn( mixed $cell ): string => (string) preg_replace( '/^\'(?=[=+\-@\t\r])/', '', trim( (string) $cell ) ), (array) $cells );
			if ( ( ++$row > 1 || preg_match( '#^(/|https?://)#i', $cells[0] ) ) && '' !== implode( '', $cells ) ) {
				$rows[ $row ] = $cells;
			}
		}
		return $rows;
	}

	/**
	 * Le celle di una riga con lo schema delle rotte: il messaggio ha il nome della colonna.
	 *
	 * @param array<string, string> $redirect
	 */
	private static function invalid( array $redirect ): ?WP_Error {
		$fields = self::fields();
		foreach ( self::columns() as $key => $label ) {
			$valid = rest_validate_value_from_schema( $redirect[ $key ], $fields[ $key ], $label );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}
		return null;
	}

	private static function write( WP_REST_Request $request, ?int $id ): WP_REST_Response|WP_Error {
		$saved = self::save( (string) $request['source'], $request['target'], (int) $request['code'], $request['note'], $id );
		if ( $saved instanceof WP_Error ) {
			return $saved;
		}
		do_action( 'barrio_seo_changed', 'redirects' );
		return new WP_REST_Response( self::format( $saved ), null === $id ? 201 : 200 );
	}

	/**
	 * Controlla e salva un redirect, creandolo o, con $id, sostituendo quello salvato.
	 *
	 * @return Redirect|WP_Error
	 */
	private static function save( string $source, ?string $target, int $code, ?string $note, ?int $id ): array|WP_Error {
		$code   = RedirectCode::from( $code );
		$source = Redirects::source( trim( $source ) );
		$base   = Redirects::base();
		$target = RedirectCode::Gone === $code ? null : trim( (string) $target );
		$note   = trim( (string) $note );
		$error  = static fn( string $message ): WP_Error => new WP_Error( 'barrio_invalid_redirect', $message, [ 'status' => 400 ] );

		if ( null === $source ) {
			/* translators: %s: the path of the home page, usually /. */
			return $error( sprintf( __( 'The source has no path, so it would redirect the home page. If that is what you want, write %s.', 'barrio-suite' ), $base ) );
		}
		if ( '/' !== $base && ! preg_match( '#^' . preg_quote( $base, '#' ) . '(?=$|[/?])#', $source ) ) {
			/* translators: %s: the folder of the site, such as /blog/. */
			return $error( sprintf( __( 'The source must start with %s, the folder of this site.', 'barrio-suite' ), "{$base}/" ) );
		}
		// Byte non UTF-8 (/caf%E9): nessuna richiesta lo troverebbe, e wpdb ne rifiuta la query.
		if ( ! wp_is_valid_utf8( $source ) ) {
			return $error( __( 'The source has characters that are not valid: write accented letters as they are, like é, not as percent codes.', 'barrio-suite' ) );
		}
		if ( null !== $target && ! preg_match( Redirects::TARGET, $target ) ) {
			return $error( __( 'The destination must start with / or with http:// or https://.', 'barrio-suite' ) );
		}
		if ( Redirects::local( $target ) === $source ) {
			return $error( __( 'The destination is the same as the source.', 'barrio-suite' ) );
		}
		// La versione salvata di questo redirect non conta: la sostituisce.
		$next = static function ( string $path ) use ( $id ): ?string {
			$redirect = Redirects::match( $path );
			return null !== $redirect && $redirect['id'] !== $id ? $redirect['target'] : null;
		};
		if ( Redirects::loops( $source, $target, $next ) ) {
			return $error( __( 'The destination leads back to the source through other redirects.', 'barrio-suite' ) );
		}
		$existing = RedirectRepository::find( $source );
		if ( null !== $existing && $existing['id'] !== $id ) {
			/* translators: %s: the source address of a redirect, such as /old-page. */
			return $error( sprintf( __( 'There is already a redirect from %s.', 'barrio-suite' ), $source ) );
		}
		$note = '' === $note ? null : $note;
		try {
			if ( null === $id ) {
				$saved = RedirectRepository::get( RedirectRepository::create( $source, $target, $code, $note ) );
			} else {
				RedirectRepository::update( $id, $source, $target, $code, $note );
				$saved = RedirectRepository::get( $id );
			}
		} catch ( RuntimeException $e ) {
			return $error( $e->getMessage() );
		}
		/** @var Redirect $saved */
		return $saved;
	}

	private static function not_found(): WP_Error {
		return new WP_Error( 'barrio_redirect_not_found', __( 'Redirect not found.', 'barrio-suite' ), [ 'status' => 404 ] );
	}

	/**
	 * @param Redirect $redirect
	 * @return array<string, mixed>
	 */
	private static function format( array $redirect ): array {
		return [
			'code'     => $redirect['code']->value,
			'modified' => (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( "{$redirect['updated_at']} UTC" ) ),
		] + $redirect;
	}
}
