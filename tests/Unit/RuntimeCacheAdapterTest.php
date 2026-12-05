<?php
declare( strict_types = 1 );

namespace Callismart\Cache\Tests\Unit;

use Callismart\Cache\Adapters\CacheAdapterInterface;
use Callismart\Cache\Adapters\RuntimeCacheAdapter;
use Callismart\Cache\Tests\Support\AdapterContractTestCase;

final class RuntimeCacheAdapterTest extends AdapterContractTestCase {

	protected function adapter() : CacheAdapterInterface {
		return new RuntimeCacheAdapter();
	}

	public function test_it_is_not_persistent() : void {
		$this->assertFalse( $this->cache->is_persistent() );
	}
}
