<?php
/**
 * Plugin Name:       Barrio Suite MCP
 * Description:       The MCP server of the Barrio Suite AI agents: Claude and other AI clients read and change the site with the permissions of who connects. Needs the MCP Adapter plugin.
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Hellobarrio
 * License:           GPL-2.0-or-later
 * Update URI:        https://github.com/hellobarrio/suite-barrio
 * Text Domain:       barrio-suite-mcp
 * Domain Path:       /languages
 * Requires Plugins:  barrio-suite
 */

// Il server MCP degli Agenti AI, a /wp-json/barrio/mcp, con il plugin MCP Adapter: gli strumenti sono le abilità del
// modulo con il loro interruttore acceso per i client MCP, e si collega ogni utente, con i suoi permessi. Senza
// l'adapter mcp_adapter_init non parte e l'estensione non fa niente. Quando MCP entra nel core, il server passa nel
// modulo e l'estensione si toglie.

use BarrioSuite\Agents\Abilities;
use BarrioSuite\Agents\Channel;
use WP\MCP\Core\McpAdapter;
use WP\MCP\Core\McpServer;
use WP\MCP\Domain\Tools\McpTool;
use WP\MCP\Transport\HttpTransport;
use WP\McpSchema\Record\Tool;
use WP\McpSchema\Schema;

defined( 'ABSPATH' ) || exit;

load_plugin_textdomain( 'barrio-suite-mcp', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

// Con un Barrio Suite più vecchio di così l'estensione non si collega. Si guarda agli agganci e non quando si carica il
// file: Barrio Suite si carica dopo (ordine alfabetico).
const BARRIO_MCP_CORE = '1.0.0';

function barrio_mcp_core(): bool {
	if ( defined( 'BARRIO_SUITE_VERSION' ) && version_compare( BARRIO_SUITE_VERSION, BARRIO_MCP_CORE, '>=' ) ) {
		return true;
	}
	add_action( 'admin_notices', 'barrio_mcp_core_notice' );
	return false;
}

function barrio_mcp_core_notice(): void {
	if ( current_user_can( 'manage_options' ) ) {
		/* translators: 1: name of the extension, 2: version number. */
		wp_admin_notice( esc_html( sprintf( __( '%1$s does nothing until Barrio Suite is updated: it needs version %2$s or later.', 'barrio-suite-mcp' ), 'Barrio Suite MCP', BARRIO_MCP_CORE ) ), [ 'type' => 'error' ] );
	}
}

const BARRIO_MCP_SERVER = 'barrio-suite';

add_action(
	'barrio_agents_loaded',
	static function (): void {
		if ( ! barrio_mcp_core() ) {
			return;
		}
		add_action( 'mcp_adapter_init', 'barrio_mcp_server' );
		// Per la pagina degli Agenti AI: l'indirizzo del server e se c'è l'adapter, senza il quale il server non c'è, o se
		// è di prima della 0.7.
		add_filter(
			'barrio_admin_data',
			static fn( array $data ): array => $data + [
				'mcp' => [
					'url'      => rest_url( 'barrio/mcp' ),
					'adapter'  => class_exists( Schema::class ) && class_exists( McpAdapter::class ),
					'outdated' => ! class_exists( Schema::class ) && class_exists( McpAdapter::class ),
				],
			]
		);
	}
);

// La descrizione è ciò che il client legge per primo (instructions), come la chat. L'adapter crea i server a ogni
// richiesta REST del sito, e con tutti i gruppi accesi i nostri strumenti costano 10-20 ms: il server nasce solo per
// le richieste a barrio/mcp e da WP-CLI (STDIO). Schema c'è da MCP Adapter 0.7: con uno di prima il filtro, che ha un
// argomento in meno, romperebbe gli elenchi di tutti i server.
function barrio_mcp_server( McpAdapter $adapter ): void {
	global $wp;
	if ( ! class_exists( Schema::class ) ) {
		return;
	}
	if ( ! str_starts_with( (string) ( $wp->query_vars['rest_route'] ?? '' ), '/barrio/mcp' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}
	add_filter( 'mcp_adapter_tools_list', 'barrio_mcp_tools', 10, 3 );
	$adapter->create_server(
		BARRIO_MCP_SERVER,
		'barrio',
		'mcp',
		'Barrio Suite',
		Abilities::instructions() . ' Your tools are only those this user may use: when asked for something you have no tool for, say that their role may not allow it and that an administrator can give the permission.',
		BARRIO_SUITE_VERSION,
		[ HttpTransport::class ],
		null,
		null,
		Abilities::enabled( Channel::Mcp ),
		[],
		[],
		static fn(): bool => current_user_can( Channel::Mcp->cap() )
	);
}

/**
 * Gli strumenti che l'utente può usare, come nella chat, con lo schema di input letto adesso: il server nasce su
 * rest_api_init, prima delle rotte di wp/v2, e lo schema di contenuti, media e menu sarebbe vuoto. Per eseguire,
 * l'abilità lo legge già da sé.
 *
 * @param mixed $tools list<Tool>
 * @return mixed list<Tool>
 */
function barrio_mcp_tools( mixed $tools, McpServer $server, Schema $schema ): mixed {
	if ( ! is_array( $tools ) || BARRIO_MCP_SERVER !== $server->get_server_id() ) {
		return $tools;
	}
	$rows = Abilities::rows();
	foreach ( $tools as $i => $tool ) {
		$name = (string) ( $server->get_mcp_tool( $tool->getName() )?->get_adapter_meta()['ability'] ?? '' );
		$row  = $rows[ substr( $name, strlen( Abilities::CATEGORY ) + 1 ) ] ?? null;
		if ( $row && ! Abilities::usable( $row ) ) {
			unset( $tools[ $i ] );
			continue;
		}
		$ability = wp_get_ability( $name );
		$mcp     = $ability ? McpTool::fromAbility( $ability ) : null;
		if ( $mcp instanceof McpTool && $mcp->is_available_for( $schema ) ) {
			$tools[ $i ] = $mcp->get_protocol_record( $schema );
		}
	}
	return array_values( $tools );
}
