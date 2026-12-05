<?php
declare( strict_types = 1 );

namespace Callismart\Cache\Tests\Integration;

use Callismart\Cache\Adapters\CacheAdapterInterface;
use Callismart\Cache\Adapters\MemcachedCacheAdapter;
use Callismart\Cache\Tests\Support\AdapterContractTestCase;

/**
 * Needs ext-memcached and a Memcached server: CACHE_MEMCACHED_HOST (default
 * 127.0.0.1) and CACHE_MEMCACHED_PORT (default 11211).
 */
final class MemcachedCacheAdapterTest extends AdapterContractTestCase {

	protected function adapter() : CacheAdapterInterface {
		if ( ! extension_loaded( 'memcached' ) ) {
			$this->markTestSkipped( 'ext-memcached is not installed.' );
		}

		$settings = [
			'hostname' => getenv( 'CACHE_MEMCACHED_HOST' ) ?: '127.0.0.1',
			'port'     => (int) ( getenv( 'CACHE_MEMCACHED_PORT' ) ?: 11211 ),
			'prefix'   => 'callismart_cache_test:',
		];

		$adapter = new MemcachedCacheAdapter();
		$adapter->set_settings( $settings );

		try {
			$adapter->test( $settings );
		} catch ( \Throwable $e ) {
			$this->markTestSkipped( 'No Memcached server: ' . $e->getMessage() );
		}

		return $adapter;
	}
}
