<?php

namespace Automattic\WP\Cron_Control\Tests;

use Automattic\WP\Cron_Control\CLI;
use Automattic\WP\Cron_Control\Events;
use WP_CLI;
use WP_CLI\Loggers\Execution;

class CLI_REST_API_Tests extends \WP_UnitTestCase {
	public function test_get_queue_without_rest_dispatch() {
		Utils::clear_cron_table();
		$event = Utils::create_test_event( [
			'action'    => 'due_event',
			'timestamp' => time(),
			'args'      => [ 42 ],
		] );
		Utils::create_test_event( [
			'action'    => 'future_event',
			'timestamp' => time() + DAY_IN_SECONDS,
		] );

		add_filter( 'rest_pre_dispatch', function () {
			$this->fail( 'Reading the queue should not dispatch a REST request.' );
		} );

		ob_start();
		( new CLI\REST_API() )->get_queue( [], [ 'format' => 'json' ] );
		$queue = json_decode( ob_get_clean(), true );

		$this->assertSame( [ $event->get_action() ], array_column( $queue, 'action' ) );
		$this->assertSame( maybe_serialize( $event->get_args() ), $queue[0]['event_args'] );
	}

	public function test_get_queue_when_execution_is_disabled() {
		Utils::create_test_event();
		Events::instance()->update_run_status( 1 );

		$previous = WP_CLI::get_logger();
		$logger   = new Execution();
		WP_CLI::set_logger( $logger );
		try {
			( new CLI\REST_API() )->get_queue( [], [] );
			$this->assertStringContainsString( 'No events in the current queue', $logger->stderr );
		} finally {
			WP_CLI::set_logger( $previous );
		}
	}
}
