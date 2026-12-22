<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Agents\Abilities;
use BarrioSuite\Agents\Module;
use BarrioSuite\Database\Db;
use ReflectionProperty;
use WP\MCP\Abilities\McpAbilityExposure;
use WP\MCP\Core\McpAdapter;
use WP_Abilities_Registry;
use WP_REST_Request;
use WP_UnitTestCase;

// L'estensione barrio-suite-mcp (caricata da tests/bootstrap.php), attraverso il trasporto HTTP del suo server. Gira
// solo con il plugin MCP Adapter, nella riga con i plugin di terzi della CI (WP_MCP=1).
final class McpTest extends WP_UnitTestCase {

	private string $session = '';

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( McpAdapter::class ) ) {
			$this->markTestSkipped( 'Needs the MCP Adapter plugin (WP_MCP=1).' );
		}
		// Le abilities si registrano una volta per processo, con il tema di quel momento: un altro test può averne uno suo.
		( new ReflectionProperty( WP_Abilities_Registry::class, 'instance' ) )->setValue( null, null );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	// Il server che il test ha fatto nascere resterebbe nel server REST degli altri test.
	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- il server REST di WordPress.
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		parent::tear_down();
	}

	public function test_every_user_connects(): void {
		$this->switch( 'site' );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->post( $this->initialize() )->get_status() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$response = $this->post( $this->initialize() );
		$this->assertSame( 200, $response->get_status() );
		$result = $this->data( $response )['result'];
		$this->assertSame( 'Barrio Suite', $result['serverInfo']['name'] );
		$this->assertStringContainsString( 'drafts', $result['instructions'] );
	}

	public function test_the_server_is_built_only_for_its_own_requests(): void {
		$this->switch( 'site' );
		$this->initialize();
		$GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/posts';
		$this->assertArrayNotHasKey( '/barrio/mcp', rest_get_server()->get_routes(), 'Another REST request does not pay for the tools.' );
		$this->assertFalse( has_filter( 'mcp_adapter_tools_list' ), 'Nor are the lists of the other servers touched.' );

		$this->assertSame( 200, $this->post( $this->initialize() )->get_status() );
	}

	public function test_the_page_of_the_agents_gets_the_address_of_the_server(): void {
		$this->assertSame(
			[
				'url'      => rest_url( 'barrio/mcp' ),
				'adapter'  => true,
				'outdated' => false,
			],
			apply_filters( 'barrio_admin_data', [] )['mcp']
		);
	}

	public function test_the_tools_are_the_abilities_with_their_switch_on(): void {
		$this->switch( null );
		$this->assertSame( [], $this->tools(), 'Nothing until a group is turned on.' );
		update_option( 'barrio_agents', [ 'chat' => [ 'site' => [ 'read' => true ] ] ] );
		$this->assertSame( [], $this->tools(), 'The switches of the chat are not for MCP clients.' );

		$this->switch( 'seo' );
		$this->assertSame(
			[ 'barrio-suite-seo-get-settings', 'barrio-suite-seo-get-stats', 'barrio-suite-seo-get-meta', 'barrio-suite-seo-list-redirects' ],
			array_column( $this->tools(), 'name' ),
			'Reading turns on only the readonly tools.'
		);

		$this->switch( 'content', 'write' );
		$names = array_column( $this->tools(), 'name' );
		$this->assertContains( 'barrio-suite-content-create', $names );
		$this->assertNotContains( 'barrio-suite-content-publish', $names, 'Publishing has its own switch.' );
	}

	public function test_a_user_sees_only_the_tools_their_role_can_use(): void {
		update_option(
			'barrio_agents',
			[
				'mcp' => [
					'seo'     => [ 'read' => true ],
					'content' => [ 'read' => true ],
				],
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$names = array_column( $this->tools(), 'name' );

		$this->assertContains( 'barrio-suite-content-list', $names );
		$this->assertNotContains( 'barrio-suite-seo-get-settings', $names, 'An editor does not manage the SEO.' );
		$this->assertStringContainsString( 'an administrator can give the permission', $this->data( $this->post( $this->initialize() ) )['result']['instructions'] );
	}

	public function test_every_tool_has_the_schema_of_its_route(): void {
		// In una rete il CSS del sito è del super admin.
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		update_option( 'barrio_agents', [ 'mcp' => array_map( static fn( array $switches ): array => array_fill_keys( $switches, true ), Module::groups() ) ] );
		$tools = array_column( $this->tools(), null, 'name' );

		$this->assertCount( count( Abilities::rows() ), $tools );
		$this->assertArrayNotHasKey( 'barrio-suite-list-changes', $tools, 'The functions of the chat are not abilities.' );
		$this->assertArrayNotHasKey( 'barrio-suite-undo-change', $tools );
		foreach ( $tools as $name => $tool ) {
			$this->assertLessThanOrEqual( 64, strlen( $name ) );
			$this->assertSame( 'object', $tool['inputSchema']['type'], $name );
		}
		// Il server nasce prima delle rotte di wp/v2: senza barrio_mcp_tools() qui ci sarebbero solo type e lang.
		$this->assertArrayHasKey( 'title', $tools['barrio-suite-content-create']['inputSchema']['properties'] );
		$this->assertArrayHasKey( 'alt_text', $tools['barrio-suite-media-update']['inputSchema']['properties'] );
		$this->assertTrue( $tools['barrio-suite-content-trash']['annotations']['destructiveHint'] );
	}

	public function test_a_call_runs_the_ability_and_leaves_its_row(): void {
		$this->switch( 'site' );
		$result = $this->call( 'barrio-suite-site-get' )['result'];

		$this->assertFalse( $result['isError'] );
		$this->assertContains( 'agents', $result['structuredContent']['modules'] );
		$this->assertSame( [ [ 'mcp', 'barrio-suite/site-get', 'ok' ] ], array_map( 'array_values', Db::rows( 'SELECT channel, ability, status FROM ' . Db::table( 'agents_log' ) ) ) );

		$this->switch( 'content' );
		$this->assertArrayHasKey( 'error', $this->call( 'barrio-suite-content-create', [ 'type' => 'page' ] ), 'A tool that is off is not there.' );
	}

	public function test_the_default_server_of_the_adapter_does_not_show_the_abilities(): void {
		foreach ( array_keys( Abilities::rows() ) as $name ) {
			$this->assertFalse( McpAbilityExposure::is_public( wp_get_ability( Abilities::CATEGORY . "/{$name}" ) ), $name );
		}
	}

	private function switch( ?string $group, string ...$toggles ): void {
		update_option( 'barrio_agents', null === $group ? [] : [ 'mcp' => [ $group => array_fill_keys( [ 'read', ...$toggles ], true ) ] ] );
	}

	/** @return list<array<string, mixed>> */
	private function tools(): array {
		return $this->rpc( 'tools/list' )['result']['tools'];
	}

	/**
	 * @param array<string, mixed> $arguments
	 * @return array<string, mixed> La risposta JSON-RPC: result, o error.
	 */
	private function call( string $name, array $arguments = [] ): array {
		return $this->rpc(
			'tools/call',
			[
				'name'      => $name,
				'arguments' => (object) $arguments,
			]
		);
	}

	/**
	 * Una richiesta in una sessione nuova: il server sceglie gli strumenti quando nasce, con gli interruttori di
	 * adesso, e l'adapter lo fa nascere una volta sola.
	 *
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	private function rpc( string $method, array $params = [] ): array {
		$this->session = (string) $this->post( $this->initialize() )->get_headers()['Mcp-Session-Id'];
		return $this->data(
			$this->post(
				[
					'jsonrpc' => '2.0',
					'id'      => 2,
					'method'  => $method,
				] + ( $params ? [ 'params' => $params ] : [] )
			)
		);
	}

	/**
	 * La risposta come la riceve il client: i record dell'adapter sono oggetti.
	 *
	 * @return array<string, mixed>
	 */
	private function data( \WP_REST_Response $response ): array {
		return (array) json_decode( (string) wp_json_encode( $response->get_data() ), true );
	}

	/** @return array<string, mixed> */
	private function initialize(): array {
		( new ReflectionProperty( McpAdapter::class, 'initialized' ) )->setValue( null, false );
		( new ReflectionProperty( McpAdapter::class, 'servers' ) )->setValue( McpAdapter::instance(), [] );
		// La rotta del server di prima (HttpTransport la registra lì) risponderebbe al posto di quella nuova.
		remove_all_actions( 'rest_api_init', 16 );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- il server REST di WordPress.
		// Il server nasce solo per le richieste al suo indirizzo.
		$GLOBALS['wp']->query_vars['rest_route'] = '/barrio/mcp';
		$this->session                           = '';
		return [
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => 'initialize',
			'params'  => [
				'protocolVersion' => '2025-06-18',
				'capabilities'    => (object) [],
				'clientInfo'      => [
					'name'    => 'test',
					'version' => '1',
				],
			],
		];
	}

	/** @param array<string, mixed> $body */
	private function post( array $body ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/barrio/mcp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Accept', 'application/json, text/event-stream' );
		if ( $this->session ) {
			$request->set_header( 'Mcp-Session-Id', $this->session );
			$request->set_header( 'Mcp-Protocol-Version', '2025-06-18' );
		}
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}
}
