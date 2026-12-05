<?php
declare( strict_types = 1 );

namespace Callismart\Cache\Tests\Integration;

use Callismart\Cache\Adapters\CacheAdapterInterface;
use Callismart\Cache\Adapters\SQLiteCacheAdapter;
use Callismart\Cache\Tests\Support\AdapterContractTestCase;

/**
 * Needs ext-sqlite3.
 */
final class SQLiteCacheAdapterTest extends AdapterContractTestCase {

	private string $dir;

	protected function adapter() : CacheAdapterInterface {
		if ( ! class_exists( \SQLite3::class ) ) {
			$this->markTestSkipped( 'ext-sqlite3 is not installed.' );
		}

		$this->dir = sys_get_temp_dir() . '/callismart-cache-' . bin2hex( random_bytes( 4 ) ) . '/';
		mkdir( $this->dir, 0755, true );

		return new SQLiteCacheAdapter( $this->dir );
	}

	protected function tearDown() : void {
		parent::tearDown();

		if ( isset( $this->dir ) ) {
			array_map( 'unlink', glob( $this->dir . '*' ) ?: [] );
			@rmdir( $this->dir );
		}
	}

	public function test_values_persist_across_instances() : void {
		$this->cache->set( 'kept', [ 'a' => 1 ] );

		$this->assertTrue( $this->cache->is_persistent() );
		$this->assertSame( [ 'a' => 1 ], ( new SQLiteCacheAdapter( $this->dir ) )->get( 'kept' ) );
	}

	public function test_it_does_not_sync_the_disk_on_every_write() : void {
		$this->assertTrue( $this->cache->is_active() );

		$db = ( new \ReflectionProperty( SQLiteCacheAdapter::class, 'db' ) )->getValue( $this->cache );

		$this->assertSame( 'wal', $db->querySingle( 'PRAGMA journal_mode' ) );
		$this->assertSame( 1, $db->querySingle( 'PRAGMA synchronous' ), 'synchronous = NORMAL' );
	}
}
