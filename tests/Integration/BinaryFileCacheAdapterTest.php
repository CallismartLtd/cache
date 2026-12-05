<?php
declare( strict_types = 1 );

namespace Callismart\Cache\Tests\Integration;

use Callismart\Cache\Adapters\BinaryFileCacheAdapter;
use Callismart\Cache\Adapters\CacheAdapterInterface;
use Callismart\Cache\Exceptions\CacheTestException;
use Callismart\Cache\Tests\Support\AdapterContractTestCase;
use ReflectionProperty;

/**
 * Needs only a writable temporary directory.
 */
final class BinaryFileCacheAdapterTest extends AdapterContractTestCase {

	private string $dir;

	protected function adapter() : CacheAdapterInterface {
		$this->dir = sys_get_temp_dir() . '/callismart-cache-' . bin2hex( random_bytes( 4 ) ) . '/';
		mkdir( $this->dir, 0755, true );

		return $this->open();
	}

	protected function tearDown() : void {
		parent::tearDown();
		unset( $this->cache );
		gc_collect_cycles();

		if ( isset( $this->dir ) ) {
			array_map( 'unlink', array_filter( glob( $this->dir . '{,.}*', GLOB_BRACE ) ?: [], 'is_file' ) );
			@rmdir( $this->dir );
		}
	}

	private function open( int $limit_mb = 256 ) : BinaryFileCacheAdapter {
		return new BinaryFileCacheAdapter( $this->dir, 'cache.bin', $limit_mb );
	}

	private function file() : string {
		return $this->dir . 'cache.bin';
	}

	/*
	|------------------
	| BASICS
	|------------------
	*/

	public function test_values_persist_across_instances() : void {
		$this->cache->set( 'kept', [ 'a' => 1 ] );

		$this->assertTrue( $this->cache->is_persistent() );
		$this->assertSame( [ 'a' => 1 ], $this->open()->get( 'kept' ) );
	}

	public function test_two_open_instances_see_each_others_writes_at_once() : void {
		$other = $this->open();

		$this->cache->set( 'k', 'one' );
		$this->assertSame( 'one', $other->get( 'k' ) );

		$this->cache->set( 'k', 'two' );
		$this->assertSame( 'two', $other->get( 'k' ), 'no stale read from a PHP buffer' );

		$other->delete( 'k' );
		$this->assertFalse( $this->cache->get( 'k' ) );
	}

	public function test_strings_integers_and_edge_values_round_trip() : void {
		$values = [
			'empty'    => '',
			'binary'   => "\0\xFF\x00abc",
			'negative' => -42,
			'max'      => PHP_INT_MAX,
			'min'      => PHP_INT_MIN,
			'zero'     => 0,
			'list'     => [ 1, 2, 3 ],
		];

		foreach ( $values as $key => $value ) {
			$this->assertTrue( $this->cache->set( $key, $value ) );
		}

		foreach ( $values as $key => $value ) {
			$this->assertSame( $value, $this->cache->get( $key ), $key );
		}

		$this->assertTrue( $this->cache->set( str_repeat( 'k', 1000 ), 'long key' ) );
		$this->assertSame( 'long key', $this->cache->get( str_repeat( 'k', 1000 ) ) );
	}

	public function test_an_increment_without_ttl_keeps_the_counter_expiry() : void {
		$this->cache->increment( 'window', 1, 0, 1 );
		$this->assertSame( 2, $this->cache->increment( 'window' ) );

		sleep( 2 );

		$this->assertFalse( $this->cache->get( 'window' ), 'the first increment set the expiry' );
		$this->assertSame( 1, $this->cache->increment( 'window' ) );
	}

	public function test_counters_are_rewritten_in_place() : void {
		$this->cache->increment( 'counter' );
		clearstatcache();
		$size = filesize( $this->file() );

		for ( $i = 0; $i < 5000; $i++ ) {
			$this->cache->increment( 'counter' );
		}

		clearstatcache();
		$this->assertSame( 5001, $this->cache->get( 'counter' ) );
		$this->assertSame( $size, filesize( $this->file() ), 'the file did not grow' );
	}

	public function test_a_torn_rewrite_in_place_reads_as_a_miss() : void {
		$this->cache->set( 'token', 'aaaaaaaaaaaaaaaa' );
		clearstatcache();
		$end = filesize( $this->file() );

		// Tear the record: half of a rewrite of the same size.
		$fh = fopen( $this->file(), 'r+b' );
		fseek( $fh, $end - 8 );
		fwrite( $fh, 'bbbbbbbb' );
		fclose( $fh );

		$this->assertFalse( $this->open()->get( 'token' ) );
		$this->assertTrue( $this->cache->set( 'token', 'cccccccccccccccc' ) );
		$this->assertSame( 'cccccccccccccccc', $this->open()->get( 'token' ) );
	}

	public function test_a_modify_callback_may_use_the_cache() : void {
		$result = $this->cache->modify(
			'outer',
			function ( mixed $current ) : string {
				$this->cache->set( 'inner', 'written inside' );
				return 'outer value ' . $this->cache->get( 'inner' );
			}
		);

		$this->assertSame( 'outer value written inside', $result );
		$this->assertSame( 'outer value written inside', $this->cache->get( 'outer' ) );
		$this->assertSame( 'written inside', $this->open()->get( 'inner' ), 'the lock was released' );
	}

	public function test_a_value_too_large_is_refused_and_the_old_one_removed() : void {
		$cache = $this->open( 1 );
		$cache->set( 'big', 'small value' );

		$this->assertFalse( $cache->set( 'big', str_repeat( 'x', 300 * 1024 ) ) );
		$this->assertFalse( $cache->get( 'big' ), 'no stale value after a failed write' );
	}

	public function test_statistics_are_kept_in_the_file() : void {
		$this->cache->set( 'a', 1 );
		$this->cache->get( 'a' );
		$this->cache->get( 'missing' );
		$this->cache->flush_stats();

		$stats = $this->open()->get_stats();

		$this->assertSame( 1, $stats['hits'] );
		$this->assertSame( 1, $stats['misses'] );
		$this->assertSame( 1, $stats['entries'] );
		$this->assertSame( 'cache.bin', $stats['extra']['file'] );
	}

	/*
	|------------------
	| COMPACTION
	|------------------
	*/

	public function test_rewrites_are_compacted_and_the_file_stays_small() : void {
		$cache = $this->open( 4 );
		$value = str_repeat( 'v', 1000 );

		for ( $round = 0; $round < 20; $round++ ) {
			for ( $i = 0; $i < 200; $i++ ) {
				$this->assertTrue( $cache->set( "key{$i}", "{$round}:{$i}:{$value}" ) );
			}
		}

		clearstatcache();
		$this->assertLessThan( 4 * 1048576, filesize( $this->file() ) );

		for ( $i = 0; $i < 200; $i++ ) {
			$this->assertSame( "19:{$i}:{$value}", $cache->get( "key{$i}" ) );
		}

		$this->assertSame( [], glob( $this->dir . '*.tmp' ), 'no temporary files left' );
	}

	public function test_the_newest_entries_are_kept_when_the_limit_is_reached() : void {
		$cache = $this->open( 1 );
		$value = str_repeat( 'v', 2000 );

		for ( $i = 0; $i < 2000; $i++ ) {
			$this->assertTrue( $cache->set( "key{$i}", "{$i}:{$value}" ), "set {$i}" );
		}

		clearstatcache();
		$this->assertLessThanOrEqual( 1048576, filesize( $this->file() ) );
		$this->assertSame( "1999:{$value}", $cache->get( 'key1999' ) );
		$this->assertFalse( $cache->get( 'key0' ), 'the oldest entries were dropped' );

		for ( $i = 0; $i < 2000; $i++ ) {
			$got = $cache->get( "key{$i}" );
			$this->assertTrue( false === $got || "{$i}:{$value}" === $got, "key{$i}" );
		}
	}

	public function test_the_index_grows_with_many_keys() : void {
		for ( $i = 0; $i < 10000; $i++ ) {
			$this->cache->set( "k{$i}", $i );
		}

		for ( $i = 0; $i < 10000; $i++ ) {
			$this->assertSame( $i, $this->cache->get( "k{$i}" ) );
		}

		$this->assertGreaterThanOrEqual( 16384, $this->cache->get_stats()['extra']['index_slots'] );
	}

	public function test_another_instance_follows_a_compaction() : void {
		$cache = $this->open( 2 );
		$other = $this->open( 2 );

		$other->set( 'before', 'old file' );

		for ( $i = 0; $i < 3000; $i++ ) {
			$cache->set( 'churn', str_repeat( 'x', 1000 ) . $i );
		}

		$this->assertSame( 'old file', $other->get( 'before' ) );
		$this->assertTrue( $other->set( 'after', 'new file' ) );
		$this->assertSame( 'new file', $cache->get( 'after' ), 'the write reached the file in use' );
	}

	/*
	|------------------
	| DAMAGE
	|------------------
	*/

	public function test_damaged_bytes_never_return_wrong_data() : void {
		$cache = $this->open();

		for ( $i = 0; $i < 300; $i++ ) {
			$cache->set( "key{$i}", "value-of-key{$i}" );
		}

		unset( $cache );
		gc_collect_cycles();

		$size = filesize( $this->file() );
		$fh   = fopen( $this->file(), 'r+b' );
		mt_srand( 7 );

		for ( $n = 0; $n < 400; $n++ ) {
			fseek( $fh, mt_rand( 64, $size - 1 ) );
			fwrite( $fh, chr( mt_rand( 0, 255 ) ) );
		}

		fclose( $fh );

		$cache = $this->open();
		$intact = 0;

		for ( $i = 0; $i < 300; $i++ ) {
			$got = $cache->get( "key{$i}" );
			$this->assertTrue( false === $got || "value-of-key{$i}" === $got, "key{$i}" );
			$intact += false === $got ? 0 : 1;
		}

		$this->assertGreaterThan( 0, $intact );

		for ( $i = 0; $i < 300; $i++ ) {
			$this->assertTrue( $cache->set( "key{$i}", "new-{$i}" ) );
			$this->assertSame( "new-{$i}", $cache->get( "key{$i}" ) );
		}
	}

	public function test_a_damaged_header_resets_the_cache() : void {
		$this->cache->set( 'a', 1 );
		unset( $this->cache );
		gc_collect_cycles();

		$fh = fopen( $this->file(), 'r+b' );
		fseek( $fh, 30 );
		fwrite( $fh, "\xAB" );
		fclose( $fh );

		$notices = $this->collect_notices( function () : void {
			$cache = $this->open();
			$this->assertFalse( $cache->get( 'a' ) );
			$this->assertTrue( $cache->set( 'b', 2 ) );
			$this->assertSame( 2, $cache->get( 'b' ) );
		} );

		$this->assertCount( 1, $notices );
		$this->assertStringContainsString( 'was damaged and has been reset', $notices[0] );
	}

	public function test_a_file_of_garbage_is_reset() : void {
		unset( $this->cache );
		gc_collect_cycles();
		file_put_contents( $this->file(), random_bytes( 100000 ) );

		$this->collect_notices( function () : void {
			$cache = $this->open();
			$this->assertFalse( $cache->get( 'anything' ) );
			$this->assertTrue( $cache->set( 'a', 'works' ) );
			$this->assertSame( 'works', $cache->get( 'a' ) );
		} );
	}

	public function test_a_truncated_file_reads_as_misses() : void {
		for ( $i = 0; $i < 200; $i++ ) {
			$this->cache->set( "key{$i}", "value-of-key{$i}" );
		}

		clearstatcache();
		$fh = fopen( $this->file(), 'r+b' );
		$data_start = 64 + 4096 * 24;
		ftruncate( $fh, $data_start + intdiv( filesize( $this->file() ) - $data_start, 2 ) );
		fclose( $fh );

		$cache = $this->open();

		for ( $i = 0; $i < 200; $i++ ) {
			$got = $cache->get( "key{$i}" );
			$this->assertTrue( false === $got || "value-of-key{$i}" === $got, "key{$i}" );
		}

		$this->assertTrue( $cache->set( 'key0', 'rewritten' ) );
		$this->assertSame( 'rewritten', $cache->get( 'key0' ) );
	}

	public function test_a_file_cut_inside_the_index_is_reset_before_a_write() : void {
		$this->cache->set( 'a', 1 );

		$fh = fopen( $this->file(), 'r+b' );
		ftruncate( $fh, 5000 );
		fclose( $fh );

		$this->collect_notices( function () : void {
			$cache = $this->open();
			$this->assertFalse( $cache->get( 'a' ) );
			$this->assertTrue( $cache->set( 'b', 2 ) );
			$this->assertSame( 2, $cache->get( 'b' ) );
		} );
	}

	public function test_a_deleted_file_is_recreated() : void {
		$this->cache->set( 'a', 1 );
		unlink( $this->file() );

		( new ReflectionProperty( BinaryFileCacheAdapter::class, 'inode_checked' ) )->setValue( $this->cache, 0 );

		$this->assertFalse( $this->cache->get( 'a' ) );
		$this->assertTrue( $this->cache->set( 'b', 2 ) );
		$this->assertFileExists( $this->file() );
		$this->assertSame( 2, $this->open()->get( 'b' ) );
	}

	/*
	|------------------
	| CONCURRENCY
	|------------------
	*/

	public function test_concurrent_increments_are_not_lost() : void {
		$results = $this->run_workers( 6, 'increment', 400 );

		$this->assertSame( array_fill( 0, 6, 'ok' ), $results );
		$this->assertSame( 2400, $this->open()->get( 'counter' ) );
	}

	public function test_concurrent_writes_through_compactions_stay_correct() : void {
		$results = $this->run_workers( 6, 'churn', 1500 );

		$this->assertSame( array_fill( 0, 6, 'ok' ), $results );

		$cache = $this->open( 1 );

		for ( $w = 0; $w < 6; $w++ ) {
			for ( $i = 0; $i < 50; $i++ ) {
				$got = $cache->get( "w{$w}:k{$i}" );
				$this->assertTrue( false === $got || str_starts_with( $got, "w{$w}:k{$i}:" ), "w{$w}:k{$i}" );
			}
		}
	}

	/*
	|------------------
	| TEST()
	|------------------
	*/

	public function test_test_checks_the_directory_without_touching_the_cache_file() : void {
		$this->cache->set( 'kept', 'yes' );

		$this->assertTrue( $this->cache->test( [ 'cache_dir' => $this->dir ] ) );
		$this->assertSame( 'yes', $this->cache->get( 'kept' ) );
		$this->assertSame( [ $this->file() ], glob( $this->dir . '*' ) );
	}

	public function test_test_reports_a_missing_directory() : void {
		$this->expectException( CacheTestException::class );
		$this->cache->test( [ 'cache_dir' => $this->dir . 'missing/' ] );
	}

	public function test_an_unsafe_file_name_falls_back_to_the_default() : void {
		$cache = $this->open();
		$cache->set_settings( [ 'cache_dir' => $this->dir, 'filename' => '../escape.bin' ] );
		$cache->set( 'a', 1 );

		$this->assertFileExists( $this->file() );
		$this->assertFileDoesNotExist( dirname( $this->dir ) . '/escape.bin' );
	}

	/*
	|------------------
	| HELPERS
	|------------------
	*/

	/**
	 * Run a callback and return the E_USER_NOTICE messages it raised.
	 *
	 * @return list<string>
	 */
	private function collect_notices( callable $callback ) : array {
		$notices = [];

		set_error_handler(
			static function ( int $type, string $message ) use ( &$notices ) : bool {
				$notices[] = $message;
				return true;
			},
			E_USER_NOTICE
		);

		try {
			$callback();
		} finally {
			restore_error_handler();
		}

		return $notices;
	}

	/**
	 * Run worker processes against the same file and return what each printed.
	 *
	 * @return list<string>
	 */
	private function run_workers( int $count, string $job, int $iterations ) : array {
		$loader = dirname( ( new \ReflectionClass( \Composer\Autoload\ClassLoader::class ) )->getFileName(), 2 ) . '/autoload.php';
		$src    = dirname( __DIR__, 2 ) . '/src/';
		$script = $this->dir . 'worker.php';

		file_put_contents(
			$script,
			<<<'PHP'
			<?php
			[ , $loader, $src, $dir, $worker, $job, $iterations ] = $argv;
			require $loader;
			spl_autoload_register( static function ( string $class ) use ( $src ) : void {
				if ( str_starts_with( $class, 'Callismart\\Cache\\' ) ) {
					$file = $src . str_replace( '\\', '/', substr( $class, 17 ) ) . '.php';
					if ( is_file( $file ) ) { require $file; }
				}
			}, true, true );
			$cache = new Callismart\Cache\Adapters\BinaryFileCacheAdapter( $dir, 'cache.bin', 'churn' === $job ? 1 : 256 );
			for ( $i = 0; $i < (int) $iterations; $i++ ) {
				if ( 'increment' === $job ) {
					if ( false === $cache->increment( 'counter' ) ) { exit( "increment failed\n" ); }
					continue;
				}
				$key   = "w{$worker}:k" . ( $i % 50 );
				$value = "{$key}:" . str_repeat( 'x', mt_rand( 100, 4000 ) );
				if ( ! $cache->set( $key, $value ) ) { exit( "set failed\n" ); }
				$got = $cache->get( $key );
				if ( false !== $got && $got !== $value ) { exit( "wrong value\n" ); }
				$other = $cache->get( 'w' . mt_rand( 0, 5 ) . ':k' . mt_rand( 0, 49 ) );
				if ( false !== $other && ! preg_match( '/^w\d:k\d+:x+$/', $other ) ) { exit( "wrong value\n" ); }
			}
			echo 'ok';
			PHP
		);

		$processes = [];

		for ( $w = 0; $w < $count; $w++ ) {
			$command       = [ PHP_BINARY, $script, $loader, $src, $this->dir, (string) $w, $job, (string) $iterations ];
			$processes[$w] = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes[$w] );
		}

		$results = [];

		foreach ( $processes as $w => $process ) {
			$results[$w] = trim( stream_get_contents( $pipes[$w][1] ) . stream_get_contents( $pipes[$w][2] ) );
			proc_close( $process );
		}

		unlink( $script );

		return $results;
	}
}
