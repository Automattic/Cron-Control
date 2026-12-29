<?php

namespace Automattic\WP\Cron_Control\Tests;

use Automattic\WP\Cron_Control\CLI;
use WP_REST_Request;

class RestDisabledTest extends \WP_UnitTestCase {
	public function test_rest_routes_are_not_registered() {
		$this->assertFalse( wp_doing_cron() );
		$server = rest_get_server();
		$routes = $server->get_routes();
		foreach ( [ 'POST' => '/cron-control/v1/events', 'PUT' => '/cron-control/v1/event' ] as $method => $route ) {
			$this->assertArrayNotHasKey( $route, $routes );
			$response = $server->dispatch( new WP_REST_Request( $method, $route ) );
			$this->assertSame( 'rest_no_route', $response->get_data()['code'] );
		}
	}

	public function test_get_queue_preserves_batch_selection_without_rest() {
		Utils::clear_cron_table();
		$now = time();

		// With two regular slots, the next distinct action takes priority over a repeat.
		$first = Utils::create_test_event( [ 'action' => 'regular', 'timestamp' => $now - 2, 'args' => [ 1 ] ] );
		Utils::create_test_event( [ 'action' => 'regular', 'timestamp' => $now - 1, 'args' => [ 2 ] ] );
		$soon = Utils::create_test_event( [ 'action' => 'upcoming', 'timestamp' => $now + 10, 'args' => [ 3 ] ] );
		$internal = Utils::create_test_event( [ 'action' => 'cron_control_additional_internal_event', 'timestamp' => $now, 'args' => [ 4 ] ] );
		Utils::create_test_event( [ 'action' => 'cron_control_additional_internal_event', 'timestamp' => $now + DAY_IN_SECONDS, 'args' => [ 5 ] ] );

		ob_start();
		( new CLI\REST_API() )->get_queue( [], [ 'format' => 'json' ] );
		$queue = json_decode( ob_get_clean(), true );

		$this->assertSame(
			[ $first->get_instance(), $soon->get_instance(), $internal->get_instance() ],
			array_column( $queue, 'instance' )
		);
	}
}
