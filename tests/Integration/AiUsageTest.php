<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\AiUsage;
use BarrioSuite\Database\Db;
use BarrioSuite\Modules;
use BarrioSuite\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// Limiti e consumi dell'AI: il limite generale e quelli delle funzioni, e le loro richieste e token nel tempo.
final class AiUsageTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function test_only_administrators_read_and_change_the_limits_and_the_usage(): void {
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_user_by( 'id', $editor )->add_cap( 'barrio_manage_chatbot' );
		wp_set_current_user( $editor );
		$this->assertSame( 403, $this->rest( 'GET', '/barrio/v1/ai/limits' )->get_status() );
		$this->assertSame( 403, $this->rest( 'PUT', '/barrio/v1/ai/limits', [ 'chatbot' => 5000 ] )->get_status() );
		$this->assertSame( 403, $this->rest( 'GET', '/barrio/v1/ai/usage', $this->period( '2026-12-01', '2026-12-07' ) )->get_status() );
	}

	public function test_a_general_limit_and_one_for_each_feature_that_wants_it(): void {
		$this->assertSame(
			[
				'limits'   => [
					'general' => 2000,
					'chatbot' => 1000,
					'chat'    => null,
					'alt'     => null,
					'seo'     => null,
				],
				'month'    => [
					'chatbot' => 0,
					'chat'    => 0,
					'alt'     => 0,
					'seo'     => 0,
				],
				'features' => [ 'chatbot', 'chat', 'alt', 'seo' ],
				'today'    => wp_date( 'Y-m-d' ),
			],
			$this->rest( 'GET', '/barrio/v1/ai/limits' )->get_data()
		);

		$this->assertSame(
			200,
			$this->rest(
				'PUT',
				'/barrio/v1/ai/limits',
				[
					'general' => 5,
					'chatbot' => null,
					'alt'     => 2,
				]
			)->get_status()
		);
		$this->assertSame(
			[
				'general' => 5,
				'chatbot' => null,
				'chat'    => null,
				'alt'     => 2,
				'seo'     => null,
			],
			AiUsage::limits(),
			'What it does not receive stays; null takes away the limit of a feature.'
		);
		foreach ( [ [ 'general' => null ], [ 'general' => 0 ], [ 'chat' => 0 ], [ 'seo' => 1000001 ] ] as $wrong ) {
			$this->assertSame( 400, $this->rest( 'PUT', '/barrio/v1/ai/limits', $wrong )->get_status(), (string) wp_json_encode( $wrong ) );
		}

		AiUsage::count( 'alt', 1, 500, 20 );
		$this->assertFalse( AiUsage::full( 'alt' ) );
		AiUsage::count( 'alt', 1 );
		$this->assertTrue( AiUsage::full( 'alt' ), 'Its own limit.' );
		$this->assertFalse( AiUsage::full( 'chat' ), 'Only its own.' );
		AiUsage::count( 'chatbot', 50, automatic: true );
		$this->assertFalse( AiUsage::full( 'chat' ), 'What starts by itself is outside the limits.' );
		AiUsage::count( 'chat', 3 );
		$this->assertTrue( AiUsage::full( 'chat' ), 'The general limit adds up all the features.' );
		$this->assertSame( 429, AiUsage::limited( 'seo' )?->get_error_data()['status'] );
		Db::insert(
			Db::table( 'ai_usage' ),
			[
				'day'      => current_datetime()->modify( 'first day of last month' )->format( 'Y-m-d' ),
				'feature'  => 'seo',
				'requests' => 50,
			]
		);
		$this->assertSame(
			[
				'chatbot' => 0,
				'chat'    => 3,
				'alt'     => 2,
				'seo'     => 0,
			],
			AiUsage::month(),
			'Last month does not count.'
		);

		Modules::set( 'agents', false );
		$this->assertSame( [ 'chatbot', 'alt', 'seo' ], $this->rest( 'GET', '/barrio/v1/ai/limits' )->get_data()['features'], 'The features of the modules on.' );
	}

	public function test_a_request_is_counted_in_the_day_of_the_site_not_in_the_one_of_utc(): void {
		// Un fuso in cui adesso è un altro giorno: dodici ore indietro la mattina di UTC, quattordici avanti dopo.
		update_option( 'timezone_string', (int) gmdate( 'G' ) < 12 ? 'Etc/GMT+12' : 'Etc/GMT-14' );
		AiUsage::count( 'chat', 1 );

		$this->assertNotSame( gmdate( 'Y-m-d' ), wp_date( 'Y-m-d' ) );
		$this->assertSame( [ wp_date( 'Y-m-d' ) ], Db::col( 'SELECT day FROM ' . Db::table( 'ai_usage' ) ) );
		$this->assertSame( 1, AiUsage::month()['chat'] );
	}

	public function test_the_usage_has_a_point_a_day_up_to_3_months_then_a_month(): void {
		$days = [
			[ 'chat', '2026-03-31', 1, 0, 100, 10 ],
			[ 'chat', '2026-04-02', 3, 0, 3000, 300 ],
			[ 'chatbot', '2026-04-02', 5, 2, 5000, 500 ],
			[ 'chatbot', '2026-04-20', 1, 0, 1000, 100 ],
			[ 'chatbot', '2026-06-01', 2, 0, 2000, 200 ],
		];
		foreach ( $days as [ $feature, $day, $requests, $automatic, $input, $output ] ) {
			Db::insert(
				Db::table( 'ai_usage' ),
				[
					'day'           => $day,
					'feature'       => $feature,
					'requests'      => $requests,
					'automatic'     => $automatic,
					'input_tokens'  => $input,
					'output_tokens' => $output,
				]
			);
		}
		$zero  = [
			'requests'  => 0,
			'automatic' => 0,
			'input'     => 0,
			'output'    => 0,
		];
		$daily = $this->rest( 'GET', '/barrio/v1/ai/usage', $this->period( '2026-04-01', '2026-04-03' ) )->get_data();
		$this->assertSame( 'day', $daily['unit'] );
		$this->assertSame( [ 'date', 'chatbot', 'chat', 'alt', 'seo' ], array_keys( $daily['points'][0] ), 'Every feature, with its key.' );
		$this->assertSame(
			[
				$zero,
				[
					'requests'  => 5,
					'automatic' => 2,
					'input'     => 5000,
					'output'    => 500,
				],
				$zero,
			],
			array_column( $daily['points'], 'chatbot' ),
			'The days without requests too, only those of the period.'
		);
		$this->assertSame( [ 0, 3, 0 ], array_column( array_column( $daily['points'], 'chat' ), 'requests' ) );

		$monthly = $this->rest( 'GET', '/barrio/v1/ai/usage', $this->period( '2026-04-02', '2026-07-15' ) )->get_data();
		$this->assertSame( 'month', $monthly['unit'] );
		$this->assertSame( [ '2026-04-01', '2026-05-01', '2026-06-01', '2026-07-01' ], array_column( $monthly['points'], 'date' ), 'Each month by its first day.' );
		$this->assertSame( [ 6, 0, 2, 0 ], array_column( array_column( $monthly['points'], 'chatbot' ), 'requests' ) );
		$this->assertSame( [ 3, 0, 0, 0 ], array_column( array_column( $monthly['points'], 'chat' ), 'requests' ), 'From the first day of the period.' );
	}

	public function test_the_period_is_two_dates_in_order_at_most_400_days_apart(): void {
		foreach ( [ [ '2026-04-03', '2026-04-02' ], [ '2026-02-30', '2026-03-01' ], [ '2025-02-25', '2026-04-02' ], [ '2026-4-1', '2026-04-02' ] ] as [ $from, $to ] ) {
			$this->assertSame( 400, $this->rest( 'GET', '/barrio/v1/ai/usage', $this->period( $from, $to ) )->get_status(), "{$from} {$to}" );
		}
		$this->assertCount( 13, $this->rest( 'GET', '/barrio/v1/ai/usage', $this->period( '2025-03-01', '2026-03-31' ) )->get_data()['points'], 'From March to March, a point a month.' );
	}

	public function test_the_daily_cleanup_keeps_13_months_and_stops_with_the_plugin(): void {
		$old = current_datetime()->modify( '-13 months -1 day' )->format( 'Y-m-d' );
		$new = current_datetime()->modify( '-13 months +1 day' )->format( 'Y-m-d' );
		foreach ( [ $old, $new ] as $day ) {
			Db::insert(
				Db::table( 'ai_usage' ),
				[
					'day'      => $day,
					'feature'  => 'seo',
					'requests' => 1,
				]
			);
		}
		AiUsage::schedule();
		$this->assertNotFalse( wp_next_scheduled( AiUsage::CRON ) );
		do_action( 'barrio_ai_purge' );
		$this->assertSame( [ $new ], Db::col( 'SELECT day FROM ' . Db::table( 'ai_usage' ) ) );

		Plugin::deactivate();
		$this->assertFalse( wp_next_scheduled( AiUsage::CRON ) );
	}

	/** @return array{from: string, to: string} */
	private function period( string $from, string $to ): array {
		return [
			'from' => $from,
			'to'   => $to,
		];
	}

	/** @param array<string, mixed> $params */
	private function rest( string $method, string $route, array $params = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		return rest_do_request( $request );
	}
}
