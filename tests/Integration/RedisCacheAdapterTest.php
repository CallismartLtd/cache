<?php
declare( strict_types = 1 );

namespace Callismart\Cache\Tests\Integration;

use Callismart\Cache\Adapters\CacheAdapterInterface;
use Callismart\Cache\Adapters\RedisCacheAdapter;
use Callismart\Cache\Tests\Support\AdapterContractTestCase;

/**
 * Needs ext-redis and a Redis server: CACHE_REDIS_HOST (default 127.0.0.1)
 * and CACHE_REDIS_PORT (default 6379). Uses database 15.
 */
final class RedisCacheAdapterTest extends AdapterContractTestCase {

	protected function adapter() : CacheAdapterInterface {
		if ( ! extension_loaded( 'redis' ) ) {
			$this->markTestSkipped( 'ext-redis is not installed.' );
		}

		$settings = [
			'hostname' => getenv( 'CACHE_REDIS_HOST' ) ?: '127.0.0.1',
			'port'     => (int) ( getenv( 'CACHE_REDIS_PORT' ) ?: 6379 ),
			'database' => 15,
			'prefix'   => 'callismart_cache_test:',
		];

		$adapter = new RedisCacheAdapter();
		$adapter->set_settings( $settings );

		try {
			$adapter->test( $settings );
		} catch ( \Throwable $e ) {
			$this->markTestSkipped( 'No Redis server: ' . $e->getMessage() );
		}

		return $adapter;
	}
}
