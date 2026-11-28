<?php

namespace Automattic\WP\Cron_Control\Tests;

use Automattic\WP\Cron_Control\Events_Store;
use Automattic\WP\Cron_Control\Event;

class Events_Store_Tests extends \WP_UnitTestCase {
	public function setUp(): void {
		parent::setUp();
		Utils::clear_cron_table();
	}

	public function tearDown(): void {
		Utils::clear_cron_table();
		parent::tearDown();
	}

	public function test_table_exists() {
		global $wpdb;

		$table_name = Utils::get_table_name();
		$this->assertEquals( count( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) ), 1 );

		$this->assertTrue( Events_Store::is_installed() );
	}

	public function test_is_installed_ignores_same_named_table_in_other_database() {
		// Use real tables, since temporary tables don't show up in information_schema.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		// Run the fixture DDL on its own connection: DDL implicitly commits, which would end the test's transaction.
		$ddl = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$ddl->suppress_errors();

		// Unique name, created without IF NOT EXISTS, so cleanup only drops a database this test made.
		$other_db   = 'cron_control_tests_' . strtolower( wp_generate_password( 12, false ) );
		$table_name = Utils::get_table_name();

		if ( false === $ddl->query( $ddl->prepare( 'CREATE DATABASE %i', $other_db ) ) ) {
			$ddl->close();
			$this->markTestSkipped( 'The test DB user cannot create databases.' );
		}

		try {
			$created_table = $ddl->query( $ddl->prepare( 'CREATE TABLE %i.%i (`ID` bigint(20) unsigned NOT NULL)', $other_db, $table_name ) );
			$this->assertNotFalse( $created_table, 'The same-named table could not be created in the other database.' );

			wp_cache_delete( 'is_installed', 'cron-control' );
			$this->assertTrue( Events_Store::is_installed() );
		} finally {
			$ddl->query( $ddl->prepare( 'DROP DATABASE %i', $other_db ) );
			$ddl->close();
			wp_cache_delete( 'is_installed', 'cron-control' );
		}
	}

	public function test_event_creation() {
		$store = Events_Store::instance();

		// We don't validate fields here, so not much to test other than return values.
		$result = $store->_create_event( [
			'status'        => Events_Store::STATUS_PENDING,
			'action'        => 'test_raw_event',
			'action_hashed' => md5( 'test_raw_event' ),
			'timestamp'     => 1637447873,
			'args'          => serialize( [] ),
			'instance'      => Event::create_instance_hash( [] ),
		] );
		$this->assertTrue( is_int( $result ) && $result > 0, 'event was inserted' );

		$empty_result = $store->_create_event( [] );
		$this->assertTrue( 0 === $empty_result, 'empty event was not inserted' );
	}

	public function test_event_updates() {
		$store = Events_Store::instance();

		// Make a valid event.
		$event = new Event();
		$event->set_action( 'test_get_action' );
		$event->set_timestamp( 1637447875 );
		$event->save();

		$result = $store->_update_event( $event->get_id(), [ 'timestamp' => 1637447875 + 100 ] );
		$this->assertTrue( $result, 'event was updated' );

		// Spot check the updated property.
		$raw_event = $store->_get_event_raw( $event->get_id() );
		$this->assertEquals( 1637447875 + 100, $raw_event->timestamp );

		$failed_result = $store->_update_event( $event->get_id(), [] );
		$this->assertFalse( $failed_result, 'event was not updated due to invalid args' );
	}

	public function test_get_raw_event() {
		$store = Events_Store::instance();

		$result = $store->_get_event_raw( -1 );
		$this->assertNull( $result, 'returns null when given invalid ID' );

		$result = $store->_get_event_raw( PHP_INT_MAX );
		$this->assertNull( $result, 'returns null when given an non-existent ID' );

		// Event w/ all defaults.
		$this->run_get_raw_event_test( [
			'creation_args' => [
				'action'    => 'test_event',
				'timestamp' => 1637447873,
			],
			'expected_data' => [
				'status'    => Events_Store::STATUS_PENDING,
				'action'    => 'test_event',
				'args'      => [],
				'schedule'  => null,
				'interval'  => 0,
				'timestamp' => 1637447873,
			],
		] );

		// Event w/ all non-defaults.
		$this->run_get_raw_event_test( [
			'creation_args' => [
				'status'    => Events_Store::STATUS_COMPLETED,
				'action'    => 'test_event',
				'args'      => [ 'some' => 'data' ],
				'schedule'  => 'hourly',
				'interval'  => HOUR_IN_SECONDS,
				'timestamp' => 1637447873,
			],
			'expected_data' => [
				'status'    => Events_Store::STATUS_COMPLETED,
				'action'    => 'test_event',
				'args'      => [ 'some' => 'data' ],
				'schedule'  => 'hourly',
				'interval'  => HOUR_IN_SECONDS,
				'timestamp' => 1637447873,
			],
		] );
	}

	private function run_get_raw_event_test( array $event_data ) {
		$test_event = Utils::create_test_event( $event_data['creation_args'] );

		$expected_data = $event_data['expected_data'];
		$expected_data['id'] = $test_event->get_id();

		Utils::assert_event_object_matches_database( $test_event, $expected_data, $this );
	}

	public function test_query_raw_events() {
		$store = Events_Store::instance();

		$args = [
			'status'   => Events_Store::STATUS_PENDING,
			'action'   => 'test_query_raw_events',
			'args'     => [ 'some' => 'data' ],
			'schedule' => 'hourly',
			'interval' => HOUR_IN_SECONDS,
		];

		$event_one   = Utils::create_test_event( array_merge( $args, [ 'timestamp' => 1 ] ) );
		$event_two   = Utils::create_test_event( array_merge( $args, [ 'timestamp' => 2 ] ) );
		$event_three = Utils::create_test_event( array_merge( $args, [ 'timestamp' => 3 ] ) );
		$event_four  = Utils::create_test_event( array_merge( $args, [ 'timestamp' => 4 ] ) );

		// Should give us just the first event that has the oldest timestamp.
		$result = $store->_query_events_raw( [
			'status'   => [ Events_Store::STATUS_PENDING ],
			'action'   => 'test_query_raw_events',
			'args'     => [ 'some' => 'data' ],
			'schedule' => 'hourly',
			'limit'    => 1,
		] );

		$this->assertEquals( 1, count( $result ), 'returns one event w/ oldest timestamp' );
		$this->assertEquals( $event_one->get_timestamp(), $result[0]->timestamp, 'found the right event' );

		// Should give two events now, in desc order
		$result = $store->_query_events_raw( [
			'status'   => [ Events_Store::STATUS_PENDING ],
			'action'   => 'test_query_raw_events',
			'args'     => [ 'some' => 'data' ],
			'schedule' => 'hourly',
			'limit'    => 2,
			'order'    => 'desc',
		] );

		$this->assertEquals( 2, count( $result ), 'returned 2 events' );
		$this->assertEquals( $event_four->get_timestamp(), $result[0]->timestamp, 'found the right event' );
		$this->assertEquals( $event_three->get_timestamp(), $result[1]->timestamp, 'found the right event' );

		// Should find just the middle two events that match the timeframe.
		$result = $store->_query_events_raw( [
			'status'    => [ Events_Store::STATUS_PENDING ],
			'action'    => 'test_query_raw_events',
			'args'      => [ 'some' => 'data' ],
			'schedule'  => 'hourly',
			'limit'     => 100,
			'timestamp' => [ 'from' => 2, 'to' => 3 ],
		] );

		$this->assertEquals( 2, count( $result ), 'returned middle events that match the timeframe' );
		$this->assertEquals( $event_two->get_timestamp(), $result[0]->timestamp, 'found the right event' );
		$this->assertEquals( $event_three->get_timestamp(), $result[1]->timestamp, 'found the right event' );

		Utils::create_test_event( array_merge( $args, [ 'timestamp' => time() + 5 ] ) );

		// Should find all but the last event that is not due yet.
		$result = $store->_query_events_raw( [
			'status'    => [ Events_Store::STATUS_PENDING ],
			'action'    => 'test_query_raw_events',
			'args'      => [ 'some' => 'data' ],
			'schedule'  => 'hourly',
			'limit'     => 100,
			'timestamp' => 'due_now',
		] );

		$this->assertEquals( 4, count( $result ), 'returned all due now events' );
		$this->assertEquals( $event_one->get_timestamp(), $result[0]->timestamp, 'found the right event' );
		$this->assertEquals( $event_four->get_timestamp(), $result[3]->timestamp, 'found the right event' );

		// Grab the second page.
		$result = $store->_query_events_raw( [
			'status'   => [ Events_Store::STATUS_PENDING ],
			'action'   => 'test_query_raw_events',
			'args'     => [ 'some' => 'data' ],
			'schedule' => 'hourly',
			'limit'    => 1,
			'page'     => 2,
		] );

		$this->assertEquals( 1, count( $result ), 'returned event from second page' );
		$this->assertEquals( $event_two->get_timestamp(), $result[0]->timestamp, 'found the right event' );
	}

	public function test_query_raw_events_orderby() {
		$store = Events_Store::instance();

		$event_one = Utils::create_test_event( [ 'timestamp' => 5, 'action' => 'test_query_raw_events_orderby' ] );
		Utils::create_test_event( [ 'timestamp' => 2, 'action' => 'test_query_raw_events_orderby' ] );
		Utils::create_test_event( [ 'timestamp' => 3, 'action' => 'test_query_raw_events_orderby' ] );
		$event_four = Utils::create_test_event( [ 'timestamp' => 1, 'action' => 'test_query_raw_events_orderby' ] );

		// Default orderby should be timestamp ASC
		$result = $store->_query_events_raw();
		$this->assertEquals( 4, count( $result ), 'returned the correct amount of events' );
		$this->assertEquals( $event_four->get_timestamp(), $result[0]->timestamp, 'the oldest "due now" event is returned first' );

		// Fetch by timestamp in descending order.
		$result = $store->_query_events_raw( [ 'orderby' => 'timestamp', 'order' => 'desc' ] );
		$this->assertEquals( 4, count( $result ), 'returned the correct amount of events' );
		$this->assertEquals( $event_one->get_timestamp(), $result[0]->timestamp, 'the farthest "due now" event is returned first' );

		// Fetch by ID in ascending order.
		$result = $store->_query_events_raw( [ 'orderby' => 'ID', 'order' => 'asc' ] );
		$this->assertEquals( 4, count( $result ), 'returned the correct amount of events' );
		$this->assertEquals( $event_one->get_id(), $result[0]->ID, 'the lowest ID is returned first' );

		// Fetch by ID in descending order.
		$result = $store->_query_events_raw( [ 'orderby' => 'ID', 'order' => 'desc' ] );
		$this->assertEquals( 4, count( $result ), 'returned the correct amount of events' );
		$this->assertEquals( $event_four->get_id(), $result[0]->ID, 'the highest ID is returned first' );
	}

	public function test_query_raw_events_supports_keyset_pagination() {
		$store  = Events_Store::instance();
		$events = [];

		foreach ( range( 1, 5 ) as $number ) {
			$events[] = Utils::create_test_event( [
				'action'    => 'test_keyset_pagination',
				'timestamp' => 200 - $number,
				'args'      => [ $number ],
			] );
		}

		$ids  = array_map( fn( $event ) => $event->get_id(), $events );
		$args = [
			'action'  => 'test_keyset_pagination',
			'limit'   => 2,
			'orderby' => 'ID',
		];

		$first_page = $store->_query_events_raw( $args );
		$this->assertSame( [ $ids[0], $ids[1] ], array_map( 'intval', wp_list_pluck( $first_page, 'ID' ) ) );

		$second_page = $store->_query_events_raw( array_merge( $args, [ 'after_id' => (int) end( $first_page )->ID ] ) );
		$this->assertSame( [ $ids[2], $ids[3] ], array_map( 'intval', wp_list_pluck( $second_page, 'ID' ) ) );

		$descending = $store->_query_events_raw( array_merge( $args, [ 'order' => 'DESC', 'after_id' => $ids[3] ] ) );
		$this->assertSame( [ $ids[2], $ids[1] ], array_map( 'intval', wp_list_pluck( $descending, 'ID' ) ) );
	}

	public function test_query_raw_events_rejects_keyset_without_id_order() {
		Utils::create_test_event( [ 'action' => 'test_keyset_order' ] );

		$this->assertSame( [], @Events_Store::instance()->_query_events_raw( [ 'action' => 'test_keyset_order', 'after_id' => 1 ] ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	public function test_query_due_event_candidates_returns_only_public_event_columns() {
		$event = Utils::create_test_event( [
			'action'    => 'test_due_candidates',
			'args'      => [ 'large' => str_repeat( 'x', 1024 ) ],
			'timestamp' => 123,
		] );

		$candidates = Events_Store::instance()->_query_due_event_candidates( 200, 10, [] );

		$this->assertCount( 1, $candidates );
		$this->assertSame( [ 'ID', 'timestamp', 'action_hashed', 'instance' ], array_keys( (array) $candidates[0] ) );
		$this->assertSame( $event->get_id(), (int) $candidates[0]->ID );
		$this->assertSame( 123, (int) $candidates[0]->timestamp );
		$this->assertSame( md5( 'test_due_candidates' ), $candidates[0]->action_hashed );
		$this->assertSame( $event->get_instance(), $candidates[0]->instance );
	}

	public function test_query_due_event_candidates_bounds_rows_per_action_and_actions() {
		foreach ( range( 1, 5 ) as $i ) {
			Utils::create_test_event( [ 'action' => 'early_action', 'timestamp' => 100 + $i, 'args' => [ $i ] ] );
			Utils::create_test_event( [ 'action' => 'middle_action', 'timestamp' => 110 + $i, 'args' => [ $i ] ] );
			Utils::create_test_event( [ 'action' => 'late_action', 'timestamp' => 120 + $i, 'args' => [ $i ] ] );
		}
		Utils::create_test_event( [ 'action' => 'not_due_action', 'timestamp' => 500 ] );
		$completed = Utils::create_test_event( [ 'action' => 'completed_action', 'timestamp' => 90 ] );
		$completed->complete();

		$candidates = Events_Store::instance()->_query_due_event_candidates( 200, 2, [ md5( 'late_action' ) ] );
		$names      = [];
		foreach ( [ 'early_action', 'middle_action', 'late_action' ] as $name ) {
			$names[ md5( $name ) ] = $name;
		}

		$this->assertSame(
			[
				[ 101, 'early_action' ],
				[ 102, 'early_action' ],
				[ 103, 'early_action' ],
				[ 111, 'middle_action' ],
				[ 112, 'middle_action' ],
				[ 113, 'middle_action' ],
				[ 121, 'late_action' ],
				[ 122, 'late_action' ],
				[ 123, 'late_action' ],
				[ 124, 'late_action' ],
				[ 125, 'late_action' ],
			],
			array_map(
				fn( $row ) => [ (int) $row->timestamp, $names[ $row->action_hashed ] ],
				$candidates
			),
			'Earliest actions only, one row past the queue size per action; unbounded actions in full.'
		);
	}

	public function test_query_due_event_candidates_breaks_ties_by_action_then_id() {
		$beta      = Utils::create_test_event( [ 'action' => 'tie_beta', 'timestamp' => 100 ] );
		$alpha     = Utils::create_test_event( [ 'action' => 'tie_alpha', 'timestamp' => 100, 'args' => [ 1 ] ] );
		$alpha_two = Utils::create_test_event( [ 'action' => 'tie_alpha', 'timestamp' => 100, 'args' => [ 2 ] ] );

		$by_hash = [ md5( 'tie_alpha' ) => [ $alpha, $alpha_two ], md5( 'tie_beta' ) => [ $beta ] ];
		ksort( $by_hash );
		$expected = array_map( fn( $event ) => $event->get_id(), array_merge( ...array_values( $by_hash ) ) );

		$this->assertSame( $expected, array_map( 'intval', wp_list_pluck( Events_Store::instance()->_query_due_event_candidates( 200, 10, [] ), 'ID' ) ) );

		$first_hash = array_key_first( $by_hash );
		$this->assertSame( [ $first_hash ], array_values( array_unique( wp_list_pluck( Events_Store::instance()->_query_due_event_candidates( 200, 1, [] ), 'action_hashed' ) ) ) );
	}

	public function test_schema_has_indexes_for_due_event_selection_and_event_lookup() {
		global $wpdb;

		$table = Utils::get_table_name();

		// Table name comes from the trusted WPDB prefix.
		$indexes = wp_list_pluck( $wpdb->get_results( "SHOW INDEX FROM {$table}" ), 'Key_name' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->assertContains( 'status_action_hashed_ts_id_instance', $indexes, 'Due-event selection needs the per-action index.' );
		$this->assertContains( 'action_instance_status_ts', $indexes, 'The event lookup index must survive the upgrade.' );
		$this->assertContains( 'ts_action_instance_status', $indexes, 'The original unique index must be retained.' );
		$this->assertSame( Events_Store::DB_VERSION, (int) get_option( Events_Store::DB_VERSION_OPTION, 0 ) );
	}

	public function test_prepare_table_does_not_alter_an_up_to_date_table() {
		$alters       = [];
		$record_alter = function ( $query ) use ( &$alters ) {
			if ( false !== stripos( $query, 'ALTER TABLE' ) ) {
				$alters[] = $query;
				return '';
			}
			return $query;
		};
		add_filter( 'query', $record_alter );

		try {
			$prepare = new \ReflectionMethod( Events_Store::class, '_prepare_table' );
			$prepare->setAccessible( true );
			$prepare->invoke( Events_Store::instance() );
		} finally {
			remove_filter( 'query', $record_alter );
		}

		$this->assertSame( [], $alters, 'Upgrades must only run the DDL they need.' );
	}

	public function test_prepare_table_does_not_record_version_when_index_is_wrong() {
		global $wpdb;

		$table = Utils::get_table_name();

		// Table name comes from the trusted WPDB prefix.
		$wpdb->query( "DROP INDEX status_action_hashed_ts_id_instance ON {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} ADD KEY status_action_hashed_ts_id_instance (status)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		delete_option( Events_Store::DB_VERSION_OPTION );

		$block_index_creation = function ( $query ) {
			if ( false !== stripos( $query, 'ALTER TABLE' ) && false !== strpos( $query, 'status_action_hashed_ts_id_instance' ) ) {
				return '';
			}
			return $query;
		};
		add_filter( 'query', $block_index_creation );

		try {
			$prepare = new \ReflectionMethod( Events_Store::class, '_prepare_table' );
			$prepare->setAccessible( true );
			$prepare->invoke( Events_Store::instance() );

			$this->assertSame( 0, (int) get_option( Events_Store::DB_VERSION_OPTION, 0 ), 'Version must not advance when the index definition is wrong.' );
		} finally {
			remove_filter( 'query', $block_index_creation );

			// Before the DDL: it commits the test transaction, so the option must already be restored.
			update_option( Events_Store::DB_VERSION_OPTION, Events_Store::DB_VERSION );
			$wpdb->query( "DROP INDEX status_action_hashed_ts_id_instance ON {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE {$table} ADD KEY status_action_hashed_ts_id_instance (status, action_hashed, timestamp, ID, instance)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	public function test_prepare_table_does_not_require_the_status_index() {
		global $wpdb;

		$table = Utils::get_table_name();

		// Table name comes from the trusted WPDB prefix.
		$wpdb->query( "DROP INDEX status ON {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		delete_option( Events_Store::DB_VERSION_OPTION );

		$block_index_creation = function ( $query ) {
			return false !== stripos( $query, 'ALTER TABLE' ) ? '' : $query;
		};
		add_filter( 'query', $block_index_creation );

		try {
			$prepare = new \ReflectionMethod( Events_Store::class, '_prepare_table' );
			$prepare->setAccessible( true );
			$prepare->invoke( Events_Store::instance() );

			$this->assertSame( Events_Store::DB_VERSION, (int) get_option( Events_Store::DB_VERSION_OPTION, 0 ), 'The status index is redundant with the per-action index.' );
		} finally {
			remove_filter( 'query', $block_index_creation );

			// Before the DDL: it commits the test transaction, so the option must already be restored.
			update_option( Events_Store::DB_VERSION_OPTION, Events_Store::DB_VERSION );
			$wpdb->query( "ALTER TABLE {$table} ADD KEY status (status)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	public function test_upgrade_during_shutdown_requires_cli_or_an_administrator() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';

		set_current_screen( 'dashboard' );
		wp_set_current_user( 0 );
		update_option( Events_Store::DB_VERSION_OPTION, Events_Store::DB_VERSION - 1 );
		wp_cache_delete( 'upgrade_lock', 'cron-control' );

		// DDL would commit the test transaction.
		$block_ddl = function ( $query ) {
			return false !== stripos( $query, 'ALTER TABLE' ) ? '' : $query;
		};
		add_filter( 'query', $block_ddl );

		try {
			Events_Store::instance()->maybe_upgrade_during_shutdown();
			$this->assertTrue( Events_Store::needs_upgrade(), 'Anonymous admin requests must not run the schema upgrade.' );

			wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
			Events_Store::instance()->maybe_upgrade_during_shutdown();
			$this->assertFalse( Events_Store::needs_upgrade(), 'Administrators should run the schema upgrade.' );
		} finally {
			remove_filter( 'query', $block_ddl );
			update_option( Events_Store::DB_VERSION_OPTION, Events_Store::DB_VERSION );
			wp_cache_delete( 'upgrade_lock', 'cron-control' );
			set_current_screen( 'front' );
		}
	}
}
