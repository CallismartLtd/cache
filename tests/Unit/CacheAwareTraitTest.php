<?php
declare( strict_types = 1 );

namespace Callismart\Cache\Tests\Unit;

use Callismart\Cache\Adapters\RuntimeCacheAdapter;
use Callismart\Cache\Cache;
use Callismart\Cache\CacheAwareTrait;
use PHPUnit\Framework\TestCase;

final class CacheAwareStore {
	use CacheAwareTrait;

	protected static Cache $cache;

	public static function boot( Cache $cache ) : void {
		static::$cache = $cache;
	}

	public static function key( string $method, array $params ) : string {
		return static::make_cache_key( $method, $params );
	}

	public static function remember( string $key, mixed $value ) : mixed {
		$cached = static::cache_get( $key );

		if ( false !== $cached ) {
			return $cached;
		}

		static::cache_set( $key, $value, static::default_ttl() );

		return $value;
	}

	public static function forget_all() : bool {
		return static::cache_invalidate();
	}
}

final class CacheAwareTraitTest extends TestCase {

	protected function setUp() : void {
		CacheAwareStore::boot( new Cache( new RuntimeCacheAdapter(), 60, 'app' ) );
	}

	public function test_keys_do_not_depend_on_parameter_order() : void {
		$a = CacheAwareStore::key( 'find', [ 'id' => 1, 'filters' => [ 'b' => 2, 'a' => 1 ] ] );
		$b = CacheAwareStore::key( 'find', [ 'filters' => [ 'a' => 1, 'b' => 2 ], 'id' => 1 ] );

		$this->assertSame( $a, $b );
		$this->assertStringStartsWith( CacheAwareStore::class . '::find:', $a );
		$this->assertNotSame( $a, CacheAwareStore::key( 'find', [ 'id' => 2 ] ) );
	}

	public function test_values_are_cached_in_the_data_group() : void {
		$this->assertSame( 'first', CacheAwareStore::remember( 'k', 'first' ) );
		$this->assertSame( 'first', CacheAwareStore::remember( 'k', 'second' ) );

		CacheAwareStore::forget_all();

		$this->assertSame( 'third', CacheAwareStore::remember( 'k', 'third' ) );
	}

	public function test_invalid_utf8_still_makes_a_key() : void {
		$this->assertNotSame( '', CacheAwareStore::key( 'find', [ "bad \xB1 utf8" ] ) );
	}
}
