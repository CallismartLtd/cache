<?php
/**
 * The behaviour every cache adapter shares.
 *
 * @package Callismart\Cache\Tests
 */

declare( strict_types = 1 );

namespace Callismart\Cache\Tests\Support;

use Callismart\Cache\Adapters\CacheAdapterInterface;
use Callismart\Cache\CacheStats;
use PHPUnit\Framework\TestCase;

/**
 * Extend it and return an adapter from adapter(); call markTestSkipped()
 * there when the backend is not available.
 */
abstract class AdapterContractTestCase extends TestCase {

	protected CacheAdapterInterface $cache;

	/**
	 * A working, empty adapter.
	 *
	 * @return CacheAdapterInterface
	 */
	abstract protected function adapter() : CacheAdapterInterface;

	protected function setUp() : void {
		$this->cache = $this->adapter();
		$this->cache->clear();
	}

	protected function tearDown() : void {
		if ( isset( $this->cache ) ) {
			$this->cache->clear();
		}
	}

	public function test_it_identifies_itself() : void {
		$this->assertMatchesRegularExpression( '/^[a-z0-9_]+$/', $this->cache::get_id() );
		$this->assertNotSame( '', $this->cache::get_name() );
		$this->assertTrue( $this->cache->is_supported() );
		$this->assertTrue( $this->cache->is_active() );
	}

	public function test_values_round_trip_with_their_types() : void {
		$values = [
			'string' => 'hello',
			'int'    => 42,
			'float'  => 1.5,
			'true'   => true,
			'array'  => [ 'a' => 1, 'b' => [ 2, 3 ] ],
			'object' => (object) [ 'name' => 'x' ],
			'null'   => null,
		];

		foreach ( $values as $key => $value ) {
			$this->assertTrue( $this->cache->set( $key, $value ), "set {$key}" );
		}

		foreach ( $values as $key => $value ) {
			$this->assertEquals( $value, $this->cache->get( $key ), "get {$key}" );
		}
	}

	public function test_a_missing_key_reads_false() : void {
		$this->assertFalse( $this->cache->get( 'missing' ) );
		$this->assertFalse( $this->cache->has( 'missing' ) );
	}

	public function test_has_delete_and_clear() : void {
		$this->cache->set( 'a', 1 );
		$this->cache->set( 'b', 2 );

		$this->assertTrue( $this->cache->has( 'a' ) );
		$this->assertTrue( $this->cache->delete( 'a' ) );
		$this->assertFalse( $this->cache->has( 'a' ) );
		$this->assertTrue( $this->cache->has( 'b' ) );

		$this->assertTrue( $this->cache->clear() );
		$this->assertFalse( $this->cache->has( 'b' ) );
	}

	public function test_an_entry_expires() : void {
		$this->cache->set( 'short', 'value', 1 );
		$this->assertSame( 'value', $this->cache->get( 'short' ) );

		sleep( 2 );

		$this->assertFalse( $this->cache->get( 'short' ) );
	}

	public function test_modify_reads_and_rewrites_atomically() : void {
		$this->assertSame( 1, $this->cache->modify( 'counter', static fn ( mixed $current ) : int => $current + 1, 0, 0 ) );
		$this->assertSame( 2, $this->cache->modify( 'counter', static fn ( mixed $current ) : int => $current + 1, 0, 0 ) );
		$this->assertSame( 2, $this->cache->get( 'counter' ) );
	}

	public function test_increment_and_decrement() : void {
		$this->assertSame( 5, $this->cache->increment( 'hits', 1, 4 ) );
		$this->assertSame( 8, $this->cache->increment( 'hits', 3 ) );
		$this->assertSame( 6, $this->cache->decrement( 'hits', 2 ) );
		$this->assertSame( 8, $this->cache->decrement( 'stock', 2, 10 ), 'a missing key starts from $initial' );
	}

	public function test_it_reports_statistics() : void {
		$this->cache->set( 'a', 1 );
		$this->cache->get( 'a' );

		$stats = $this->cache->get_stats();

		$this->assertInstanceOf( CacheStats::class, $stats );
		$this->assertGreaterThanOrEqual( 0.0, $stats->hit_rate() );
	}

	public function test_its_settings_schema_describes_each_field() : void {
		$this->assertIsArray( $this->cache->get_settings_schema() );

		foreach ( $this->cache->get_settings_schema() as $name => $field ) {
			$this->assertIsString( $name );
			$this->assertArrayHasKey( 'type', $field, $name );
			$this->assertArrayHasKey( 'label', $field, $name );
		}
	}
}
