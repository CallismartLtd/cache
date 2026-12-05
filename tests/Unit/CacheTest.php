<?php
declare( strict_types = 1 );

namespace Callismart\Cache\Tests\Unit;

use BadMethodCallException;
use Callismart\Cache\Adapters\RuntimeCacheAdapter;
use Callismart\Cache\Cache;
use Callismart\Cache\CacheGroup;
use Callismart\Cache\Exceptions\CacheException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CacheTest extends TestCase {

	protected function tearDown() : void {
		Cache::reset_instance();
	}

	public function test_it_proxies_to_the_adapter() : void {
		$adapter = new RuntimeCacheAdapter();
		$cache   = new Cache( $adapter );

		$this->assertTrue( $cache->set( 'a', 1 ) );
		$this->assertSame( 1, $adapter->get( 'a' ) );
		$this->assertSame( 'runtime', $cache->get_id() );
		$this->assertSame( $adapter, $cache->get_adapter() );
	}

	public function test_an_unknown_method_throws() : void {
		$this->expectException( BadMethodCallException::class );
		( new Cache( new RuntimeCacheAdapter() ) )->no_such_method();
	}

	public function test_the_default_ttl_is_a_number_or_read_from_a_callable() : void {
		$this->assertSame( 0, ( new Cache( new RuntimeCacheAdapter() ) )->default_ttl() );
		$this->assertSame( 60, ( new Cache( new RuntimeCacheAdapter(), 60 ) )->default_ttl() );
		$this->assertSame( 0, ( new Cache( new RuntimeCacheAdapter(), -5 ) )->default_ttl(), 'never negative' );

		$setting = 10;
		$cache   = new Cache( new RuntimeCacheAdapter(), static function () use ( &$setting ) : int {
			return $setting;
		} );

		$this->assertSame( 10, $cache->default_ttl() );
		$setting = 20;
		$this->assertSame( 20, $cache->default_ttl(), 'read on every call' );
	}

	public function test_the_prefix_must_be_a_simple_name() : void {
		$this->expectException( CacheException::class );
		new Cache( new RuntimeCacheAdapter(), 0, 'bad prefix!' );
	}

	public function test_the_shared_instance_needs_an_adapter_first() : void {
		try {
			Cache::instance();
			$this->fail( 'expected an exception' );
		} catch ( CacheException ) {
			// Expected.
		}

		$cache = Cache::instance( new RuntimeCacheAdapter(), 30, 'app' );

		$this->assertSame( $cache, Cache::instance() );
		$this->assertSame( 'app', Cache::instance()->prefix );
		$this->assertSame( 30, Cache::instance()->default_ttl() );
	}

	public function test_groups_store_under_the_prefix_and_invalidate_alone() : void {
		$adapter = new RuntimeCacheAdapter();
		$cache   = new Cache( $adapter, 0, 'app' );
		$data    = $cache->group( CacheGroup::DATA );

		$this->assertSame( $data, $cache->group( CacheGroup::DATA ) );

		$data->set( 'user', 'alice' );
		$cache->set( 'counter', 3 );

		$this->assertSame( 'alice', $data->get( 'user' ) );
		$this->assertIsString( $adapter->get( 'app_group:data:generation' ) );

		$this->assertTrue( $data->invalidate() );

		$this->assertFalse( $data->get( 'user' ) );
		$this->assertSame( 3, $cache->get( 'counter' ), 'state outside the group is kept' );
	}

	public function test_a_group_name_is_validated() : void {
		$this->expectException( InvalidArgumentException::class );
		( new Cache( new RuntimeCacheAdapter() ) )->group( 'Not Valid' );
	}
}
