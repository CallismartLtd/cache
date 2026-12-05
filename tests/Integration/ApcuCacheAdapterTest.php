<?php
declare( strict_types = 1 );

namespace Callismart\Cache\Tests\Integration;

use Callismart\Cache\Adapters\ApcuCacheAdapter;
use Callismart\Cache\Adapters\CacheAdapterInterface;
use Callismart\Cache\Tests\Support\AdapterContractTestCase;

/**
 * Needs ext-apcu with apc.enable_cli=1.
 */
final class ApcuCacheAdapterTest extends AdapterContractTestCase {

	protected function adapter() : CacheAdapterInterface {
		$adapter = new ApcuCacheAdapter();

		if ( ! $adapter->is_supported() || ! $adapter->is_active() ) {
			$this->markTestSkipped( 'APCu is not available (install ext-apcu and set apc.enable_cli=1).' );
		}

		return $adapter;
	}
}
