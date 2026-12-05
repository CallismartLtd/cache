<?php
/**
 * Binary file cache adapter class file.
 *
 * @author  Callistus Nwachukwu
 * @package Callismart\Cache\Adapters
 */

declare( strict_types = 1 );

namespace Callismart\Cache\Adapters;

use Callismart\Cache\CacheStats;
use Callismart\Cache\Exceptions\CacheTestException;
use Callismart\Cache\Translation;
use Throwable;

/**
 * A persistent cache in one binary file, with no PHP extension needed.
 *
 * ## File format (version 1, little-endian)
 *
 *     [ header: 64 bytes ][ index: slots × 24 bytes ][ data: records, appended ]
 *
 * Header: magic "CMBC", format version, flags, slot count, occupied slots,
 * deleted slots, creation time, data size after the last compaction, hits,
 * misses, reserved bytes, and a CRC32 of everything before it.
 *
 * Index: an open-addressing hash table. Each slot holds the key's 64-bit
 * xxh3 hash (0 = empty, 1 = deleted), the record's offset and length, and its
 * expiry. A lookup reads 16 neighbouring slots per read and gives up after
 * MAX_PROBE slots. The first slot with the key's hash belongs to the key; a
 * reader checks the record's key, so a hash collision, which is practically
 * impossible with 64 bits, can only evict an entry.
 *
 * Record: CRC32 of the rest, key length, value type, value length, expiry,
 * key, value. Integers and strings are stored raw; other values serialized.
 * The data ends where the file ends.
 *
 * ## Speed
 *
 * A read is one shared lock and three small reads: header, slots, record.
 * Rewriting a key with a value of the same size and expiry (counters,
 * tokens) rewrites its record in place. Any other write appends the record
 * and rewrites the key's slot; the header is written only when a key takes a
 * new slot or is deleted. Nothing syncs the
 * disk: a cache trades the last writes before a power loss for speed. Values
 * are unserialized after the lock is released.
 *
 * ## Damage never returns wrong data
 *
 * - The header carries a CRC32; a damaged header resets the file.
 * - A record is used only when it lies inside the data area, its CRC32
 *   matches, and it holds the key and expiry its slot expects. Anything else
 *   is a miss, and the next write of that key replaces it.
 * - A write appends the record before it points a slot at it, so a crash at
 *   any point leaves at most unused bytes. A rewrite in place that a crash
 *   tears fails its checksum: the entry is lost, never misread.
 * - Compaction writes a new file and renames it over the old one, which is
 *   atomic. The old file is then marked "moved", so every process that still
 *   has it open reopens the path.
 *
 * ## Space
 *
 * Replaced, deleted and expired records are dead bytes. When the data has
 * doubled since the last compaction (and grown by at least 1 MB), when the
 * index is 75% full, or when the file would pass the storage limit, the file
 * is compacted: live entries are copied to a new file. If live entries alone
 * would fill three quarters of the limit, the newest are kept, up to half of
 * it.
 *
 * ## Limits
 *
 * Use a local disk: file locks are not reliable on network file systems.
 * Several servers cannot share the cache. One write runs at a time; reads
 * run together.
 */
final class BinaryFileCacheAdapter implements CacheAdapterInterface {

	/**
	 * File format version.
	 *
	 * @var int
	 */
	public const FORMAT_VERSION = 1;

	private const SIGNATURE          = "CMBC\x01\x00";
	private const HEADER_SIZE        = 64;
	private const HEADER_FORMAT      = 'a4vvVVVVPPPPV';
	private const HEADER_UNPACK      = 'x6/vflags/Vslots/Vused/Vtombstones/Vcreated/Pbase/Phits/Pmisses';
	private const SLOT_SIZE          = 24;
	private const RECORD_HEADER_SIZE = 16;
	private const INITIAL_SLOTS      = 4096;
	private const MAX_PROBE          = 128;
	private const PROBE_CHUNK        = 16;
	private const SCAN_CHUNK         = 4096;
	private const MAX_LOAD           = 0.75;
	private const MIN_GROWTH         = 1048576;
	private const MAX_ENTRY_BYTES    = 16777216;
	private const MAX_KEY_LENGTH     = 65535;
	private const COPY_BUFFER        = 1048576;

	private const FLAG_MOVED = 1;

	private const SLOT_EMPTY     = 0;
	private const SLOT_TOMBSTONE = 1;

	private const TYPE_SERIALIZED = 0;
	private const TYPE_INT        = 1;
	private const TYPE_STRING     = 2;

	/**
	 * The open cache file.
	 *
	 * @var resource|null
	 */
	private $fh = null;

	/**
	 * Inode of the open file, to notice when the path points elsewhere.
	 *
	 * @var int
	 */
	private int $inode = 0;

	/**
	 * When the path was last compared with the open file.
	 *
	 * @var int
	 */
	private int $inode_checked = 0;

	/**
	 * How many nested operations hold the lock.
	 *
	 * @var int
	 */
	private int $lock_depth = 0;

	/**
	 * LOCK_SH or LOCK_EX while the lock is held.
	 *
	 * @var int
	 */
	private int $lock_mode = 0;

	/**
	 * Counts this instance's writes, so modify() knows whether its callback wrote.
	 *
	 * @var int
	 */
	private int $writes = 0;

	/**
	 * Hits and misses of this process, added to the file at shutdown.
	 *
	 * @var int
	 */
	private int $pending_hits = 0;

	/**
	 * @var int
	 */
	private int $pending_misses = 0;

	/**
	 * @var bool
	 */
	private bool $shutdown_registered = false;

	/**
	 * Constructor.
	 *
	 * @param string $base_dir      Directory of the cache file.
	 * @param string $filename      Cache file name.
	 * @param int    $storage_limit Maximum file size in megabytes.
	 * @param int    $dir_perm      Permissions of a directory created for the file.
	 */
	public function __construct(
		private string $base_dir,
		private string $filename = 'cache.bin',
		private int $storage_limit = 256,
		private int $dir_perm = 0775
	) {}

	/*
	|-------------------
	| IDENTITY
	|-------------------
	*/

	public static function get_id() : string {
		return 'binaryfile';
	}

	public static function get_name() : string {
		return Translation::__( 'Binary File Cache' );
	}

	/*
	|-------------------
	| READ
	|-------------------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function get( string $key ) : mixed {
		$record = $this->fetch( $key );

		if ( null === $record ) {
			$this->record_miss();
			return false;
		}

		$this->record_hit();

		return self::decode( $record['type'], $record['value'] );
	}

	/**
	 * {@inheritdoc}
	 */
	public function has( string $key ) : bool {
		$hit = null !== $this->fetch( $key );

		$hit ? $this->record_hit() : $this->record_miss();

		return $hit;
	}

	/*
	|-------------------
	| WRITE
	|-------------------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function set( string $key, mixed $value, int $ttl = 0 ) : bool {
		[ $type, $bytes ] = self::encode( $value );

		$header = $this->begin( true );

		if ( null === $header ) {
			return false;
		}

		try {
			return $this->store( $header, $key, null, $type, $bytes, self::expiry( $ttl ) );
		} finally {
			$this->end();
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function delete( string $key ) : bool {
		$header = $this->begin( true );

		if ( null === $header ) {
			return false;
		}

		try {
			return $this->remove( $header, $key );
		} finally {
			$this->end();
		}
	}

	/**
	 * {@inheritdoc}
	 *
	 * Empties the file in place, statistics included.
	 */
	public function clear() : bool {
		$header = $this->begin( true );

		if ( null === $header ) {
			return false;
		}

		try {
			$this->pending_hits   = 0;
			$this->pending_misses = 0;

			return null !== $this->initialize();
		} finally {
			$this->end();
		}
	}

	/*
	|-------------------
	| ATOMIC OPERATIONS
	|-------------------
	*/

	/**
	 * {@inheritdoc}
	 *
	 * The callback runs while the file is locked for writing; it may use
	 * this cache itself.
	 */
	public function modify( string $key, callable $callback, int $ttl = 0, mixed $default = null ) : mixed {
		$header = $this->begin( true );

		if ( null === $header ) {
			return false;
		}

		try {
			$writes  = $this->writes;
			$found   = $this->lookup( $header, $key, time(), true );
			$current = null === $found['record'] ? $default : self::decode( $found['record']['type'], $found['record']['value'] );
			$updated = $callback( $current );

			if ( false === $updated ) {
				return false;
			}

			[ $type, $bytes ] = self::encode( $updated );

			if ( $writes !== $this->writes ) {
				// The callback wrote to the cache: look again.
				$header = $this->read_header( true );
				$found  = null;

				if ( null === $header ) {
					return false;
				}
			}

			return $this->store( $header, $key, $found, $type, $bytes, self::expiry( $ttl ) ) ? $updated : false;
		} catch ( Throwable ) {
			return false;
		} finally {
			$this->end();
		}
	}

	/**
	 * {@inheritdoc}
	 *
	 * With a TTL of 0 an existing counter keeps its expiry.
	 */
	public function increment( string $key, int $offset = 1, int $initial = 0, int $ttl = 0 ) : int|bool {
		return $this->add_to_counter( $key, $offset, $initial, $ttl );
	}

	/**
	 * {@inheritdoc}
	 *
	 * With a TTL of 0 an existing counter keeps its expiry.
	 */
	public function decrement( string $key, int $offset = 1, int $initial = 0, int $ttl = 0 ) : int|bool {
		return $this->add_to_counter( $key, -$offset, $initial, $ttl );
	}

	/*
	|-------------------
	| CONFIGURATION
	|-------------------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function get_settings_schema() : array {
		return [
			'cache_dir'     => [
				'type'        => 'text',
				'label'       => Translation::__( 'Cache Directory' ),
				'required'    => true,
				'default'     => rtrim( $this->base_dir, '/' ) . '/',
				'description' => Translation::__( 'Absolute path to the directory of the cache file. Use a local disk: file locks are not reliable on network file systems.' ),
			],
			'filename'      => [
				'type'        => 'text',
				'label'       => Translation::__( 'Cache File Name' ),
				'required'    => false,
				'default'     => $this->filename,
				'description' => sprintf(
					/* translators: %s: default file name */
					Translation::__( 'Name of the cache file (default: %s). Letters, digits, dots, hyphens and underscores.' ),
					'cache.bin'
				),
			],
			'storage_limit' => [
				'type'        => 'number',
				'label'       => Translation::__( 'Disk Storage Limit (MB)' ),
				'required'    => true,
				'default'     => $this->storage_limit,
				'description' => Translation::__( 'Maximum size of the cache file. When it is reached, expired and replaced entries are removed first, then the oldest entries.' ),
			],
		];
	}

	/**
	 * {@inheritdoc}
	 */
	public function set_settings( array $settings ) : void {
		$this->close();

		$dir      = trim( (string) ( $settings['cache_dir'] ?? $this->base_dir ) );
		$filename = trim( (string) ( $settings['filename'] ?? $this->filename ) );
		$limit    = (int) ( $settings['storage_limit'] ?? $this->storage_limit );

		$this->base_dir      = '' === $dir ? '' : rtrim( $dir, '/\\' ) . '/';
		$this->filename      = self::valid_filename( $filename ) ? $filename : 'cache.bin';
		$this->storage_limit = max( 1, min( $limit, 1048576 ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_supported() : bool {
		return function_exists( 'flock' ) && in_array( 'xxh3', hash_algos(), true );
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_active() : bool {
		return $this->is_supported() && $this->open();
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_persistent() : bool {
		return true;
	}

	/*
	|-------------------
	| DIAGNOSTICS
	|-------------------
	*/

	/**
	 * {@inheritdoc}
	 *
	 * Scans the whole index: meant for an admin page, not for every request.
	 */
	public function get_stats() : CacheStats {
		$header = $this->begin( false, true );

		if ( null === $header ) {
			return new CacheStats();
		}

		try {
			$now     = time();
			$end     = $this->file_end();
			$entries = 0;
			$expired = 0;
			$live    = 0;

			$this->scan(
				$header,
				static function ( array $slot ) use ( $now, &$entries, &$expired, &$live ) : void {
					if ( 0 !== $slot['e'] && $slot['e'] <= $now ) {
						++$expired;
						return;
					}

					++$entries;
					$live += $slot['l'];
				}
			);

			return new CacheStats(
				hits         : $header['hits'] + $this->pending_hits,
				misses       : $header['misses'] + $this->pending_misses,
				entries      : $entries,
				memory_used  : $live,
				memory_total : $this->limit_bytes(),
				uptime       : max( 0, $now - $header['created'] ),
				status       : true,
				extra        : [
					'file'              => basename( $this->path() ),
					'file_size'         => $end,
					'format_version'    => self::FORMAT_VERSION,
					'index_slots'       => $header['slots'],
					'index_load'        => round( ( $header['used'] + $header['tombstones'] ) / $header['slots'], 3 ),
					'expired_entries'   => $expired,
					'reclaimable_bytes' => max( 0, $end - $header['data_start'] - $live ),
				],
			);
		} finally {
			$this->end();
		}
	}

	/**
	 * {@inheritdoc}
	 *
	 * Tests the directory with a separate probe file, so the cache file in
	 * use is never touched.
	 *
	 * @throws CacheTestException When a check fails.
	 */
	public function test( array $settings ) : bool {
		$candidate = new self( sys_get_temp_dir() );
		$candidate->set_settings( $settings );

		$dir = $candidate->base_dir;

		if ( '' === $dir ) {
			throw new CacheTestException( Translation::__( 'The cache directory is not configured.' ) );
		}

		if ( ! is_dir( $dir ) ) {
			/* translators: %s: directory path */
			throw new CacheTestException( sprintf( Translation::__( 'The cache directory does not exist: %s' ), $dir ) );
		}

		if ( ! is_writable( $dir ) ) {
			/* translators: %s: directory path */
			throw new CacheTestException( sprintf( Translation::__( 'The cache directory is not writable: %s' ), $dir ) );
		}

		$file = $candidate->path();

		if ( is_file( $file ) && ( ! is_readable( $file ) || ! is_writable( $file ) ) ) {
			/* translators: %s: file path */
			throw new CacheTestException( sprintf( Translation::__( 'The cache file is not readable and writable: %s' ), $file ) );
		}

		$probe = new self( $dir, '_probe-' . bin2hex( random_bytes( 6 ) ) . '.bin', 1 );

		try {
			if ( ! $probe->open() ) {
				/* translators: %s: directory path */
				throw new CacheTestException( sprintf( Translation::__( 'Could not create a file in the cache directory: %s' ), $dir ) );
			}

			if ( ! flock( $probe->fh, LOCK_EX | LOCK_NB ) || ! flock( $probe->fh, LOCK_UN ) ) {
				/* translators: %s: directory path */
				throw new CacheTestException( sprintf( Translation::__( 'File locking does not work in the cache directory: %s' ), $dir ) );
			}

			$expected = [ 'ok' => bin2hex( random_bytes( 8 ) ) ];

			if ( ! $probe->set( 'probe', $expected, 30 ) || 1 !== $probe->increment( 'counter' ) ) {
				throw new CacheTestException( Translation::__( 'The cache file probe write failed.' ) );
			}

			if ( $probe->get( 'probe' ) !== $expected ) {
				throw new CacheTestException( Translation::__( 'The cache file probe read returned an unexpected value.' ) );
			}

			return true;
		} finally {
			$probe->pending_hits   = 0;
			$probe->pending_misses = 0;
			$probe->close();
			@unlink( $probe->path() );
		}
	}

	/**
	 * Add this process's hits and misses to the file.
	 *
	 * Runs at shutdown; long-running processes may call it themselves.
	 *
	 * @return void
	 */
	public function flush_stats() : void {
		if ( 0 === $this->pending_hits && 0 === $this->pending_misses ) {
			return;
		}

		$hits   = $this->pending_hits;
		$misses = $this->pending_misses;

		$this->pending_hits   = 0;
		$this->pending_misses = 0;

		$header = $this->begin( true );

		if ( null === $header ) {
			return;
		}

		try {
			$header['hits'] += $hits;
			$header['misses'] += $misses;
			$this->write_header( $header );
		} finally {
			$this->end();
		}
	}

	/**
	 * Flush statistics and close the file.
	 */
	public function __destruct() {
		$this->close();
	}

	/*
	|-------------------
	| OPERATIONS
	|-------------------
	*/

	/**
	 * Read a live record under a shared lock.
	 *
	 * @param string $key
	 * @return array{key: string, type: int, value: string, expires: int}|null
	 */
	private function fetch( string $key ) : ?array {
		$header = $this->begin( false );

		if ( null === $header ) {
			return null;
		}

		try {
			return $this->lookup( $header, $key, time() )['record'];
		} finally {
			$this->end();
		}
	}

	/**
	 * Find a key's slot and its live record; the lock must be held.
	 *
	 * @param array<string, int> $header
	 * @param string             $key
	 * @param int                $now
	 * @param bool               $for_write Also find where the key could go.
	 * @return array{hash: int, pos: ?int, slot: ?array, record: ?array, free: ?int, free_kind: ?string}
	 */
	private function lookup( array $header, string $key, int $now, bool $for_write = false ) : array {
		$hash  = self::hash( $key );
		$found = $this->find( $header, $hash, $now, $for_write );

		$found['hash']   = $hash;
		$found['record'] = null;

		if ( null !== $found['pos'] && strlen( $key ) <= self::MAX_KEY_LENGTH ) {
			$record = $this->read_record( $header, $found['slot'] );

			if ( null !== $record && $key === $record['key'] && ( 0 === $record['expires'] || $record['expires'] > $now ) ) {
				$found['record'] = $record;
			}
		}

		return $found;
	}

	/**
	 * Increment or decrement under the write lock.
	 *
	 * @param string $key
	 * @param int    $delta
	 * @param int    $initial
	 * @param int    $ttl
	 * @return int|false
	 */
	private function add_to_counter( string $key, int $delta, int $initial, int $ttl ) : int|bool {
		$header = $this->begin( true );

		if ( null === $header ) {
			return false;
		}

		try {
			$found   = $this->lookup( $header, $key, time(), true );
			$record  = $found['record'];
			$current = null === $record ? $initial : self::decode( $record['type'], $record['value'] );
			$value   = ( is_numeric( $current ) ? (int) $current : $initial ) + $delta;

			if ( ! is_int( $value ) ) {
				return false; // Overflow.
			}

			$expires = $ttl > 0 ? self::expiry( $ttl ) : ( null === $record ? 0 : $record['expires'] );

			return $this->store( $header, $key, $found, self::TYPE_INT, pack( 'q', $value ), $expires ) ? $value : false;
		} finally {
			$this->end();
		}
	}

	/**
	 * Append a record and point the key's slot at it; the write lock must be held.
	 *
	 * @param array<string, int> $header
	 * @param string             $key
	 * @param array|null         $found   The key's lookup under this lock, or null to look it up.
	 * @param int                $type
	 * @param string             $bytes
	 * @param int                $expires
	 * @return bool
	 */
	private function store( array $header, string $key, ?array $found, int $type, string $bytes, int $expires ) : bool {
		$key_length = strlen( $key );

		if ( $key_length > self::MAX_KEY_LENGTH ) {
			return false;
		}

		$length = self::RECORD_HEADER_SIZE + $key_length + strlen( $bytes );

		if ( $length > $this->max_entry_bytes() ) {
			// Never leave an older value readable after a failed write.
			$this->remove( $header, $key );
			return false;
		}

		$hash    = $found['hash'] ?? self::hash( $key );
		$found ??= $this->find( $header, $hash, time(), true );
		$end     = $this->file_end();
		$payload = pack( 'vCCVV', $key_length, $type, 0, strlen( $bytes ), $expires ) . $key . $bytes;
		$record  = pack( 'V', crc32( $payload ) ) . $payload;
		$slot    = $found['slot'];

		if (
			null !== $slot
			&& $length === $slot['l']
			&& $expires === $slot['e']
			&& $slot['o'] >= $header['data_start']
			&& $slot['o'] + $length <= $end
		) {
			// Same size and expiry (counters, tokens): rewrite in place. Readers
			// are locked out, and a write torn by a crash fails its checksum.
			if ( ! $this->pwrite( $slot['o'], $record ) ) {
				return false;
			}

			++$this->writes;
			return true;
		}

		if ( $this->needs_compaction( $header, $end, $length ) ) {
			$header = $this->compact( $header, $end, $length );

			if ( null === $header ) {
				return false;
			}

			$found = $this->find( $header, $hash, time(), true );
			$end   = $this->file_end();
		}

		if ( null === $found['pos'] && null === $found['free'] ) {
			// The key's neighbourhood in the index is full: rebuild it bigger.
			$header = $this->compact( $header, $end, $length, true );

			if ( null === $header ) {
				return false;
			}

			$found = $this->find( $header, $hash, time(), true );
			$end   = $this->file_end();

			if ( null === $found['pos'] && null === $found['free'] ) {
				return false;
			}
		}

		if ( $end + $length > $this->limit_bytes() ) {
			$this->remove( $header, $key );
			return false;
		}

		// The record first: until the slot points at it, it is only unused bytes.
		if ( ! $this->pwrite( $end, $record ) ) {
			return false;
		}

		++$this->writes;
		$position = $found['pos'] ?? $found['free'];

		if ( null === $found['pos'] && 'expired' !== $found['free_kind'] ) {
			// A new slot: count it.
			++$header['used'];

			if ( 'tombstone' === $found['free_kind'] ) {
				--$header['tombstones'];
			}

			if ( ! $this->write_header( $header ) ) {
				return false;
			}
		}

		return $this->pwrite( self::slot_offset( $position ), pack( 'PPVV', $hash, $end, $length, $expires ) );
	}

	/**
	 * Delete a key; the write lock must be held.
	 *
	 * @param array<string, int> $header
	 * @param string             $key
	 * @return bool Whether the key had a slot.
	 */
	private function remove( array $header, string $key ) : bool {
		$found = $this->find( $header, self::hash( $key ), time() );

		if ( null === $found['pos'] ) {
			return false;
		}

		if ( ! $this->pwrite( self::slot_offset( $found['pos'] ), pack( 'PPVV', self::SLOT_TOMBSTONE, 0, 0, 0 ) ) ) {
			return false;
		}

		++$this->writes;
		--$header['used'];
		++$header['tombstones'];

		$this->write_header( $header );

		return true;
	}

	/**
	 * Find the slot of a hash, and where a new key with it could go.
	 *
	 * @param array<string, int> $header
	 * @param int                $hash
	 * @param int                $now
	 * @param bool               $for_write Also offer expired slots of other keys as free.
	 * @return array{pos: ?int, slot: ?array, free: ?int, free_kind: ?string}
	 */
	private function find( array $header, int $hash, int $now, bool $for_write = false ) : array {
		$result = [ 'pos' => null, 'slot' => null, 'free' => null, 'free_kind' => null ];
		$slots  = $header['slots'];
		$mask   = $slots - 1;
		$start  = $hash & $mask;

		for ( $probe = 0; $probe < self::MAX_PROBE; ) {
			$position = ( $start + $probe ) & $mask;
			$count    = min( self::PROBE_CHUNK, $slots - $position, self::MAX_PROBE - $probe );
			$buffer   = $this->pread( self::slot_offset( $position ), $count * self::SLOT_SIZE );
			$read     = intdiv( strlen( $buffer ), self::SLOT_SIZE );

			for ( $i = 0; $i < $read; $i++, $probe++ ) {
				$slot = unpack( 'Ph/Po/Vl/Ve', $buffer, $i * self::SLOT_SIZE );

				if ( $hash === $slot['h'] ) {
					$result['pos']  = $position + $i;
					$result['slot'] = $slot;

					return $result;
				}

				if ( self::SLOT_EMPTY === $slot['h'] ) {
					if ( null === $result['free'] ) {
						$result['free']      = $position + $i;
						$result['free_kind'] = 'empty';
					}

					return $result;
				}

				if ( null !== $result['free'] ) {
					continue;
				}

				if ( self::SLOT_TOMBSTONE === $slot['h'] ) {
					$result['free']      = $position + $i;
					$result['free_kind'] = 'tombstone';
				} elseif ( $for_write && 0 !== $slot['e'] && $slot['e'] <= $now ) {
					$result['free']      = $position + $i;
					$result['free_kind'] = 'expired';
				}
			}

			if ( $read < $count ) {
				break; // Short file.
			}
		}

		return $result;
	}

	/**
	 * Read and verify the record a slot points at.
	 *
	 * @param array<string, int> $header
	 * @param array<string, int> $slot
	 * @return array{key: string, type: int, value: string, expires: int}|null Null when damaged.
	 */
	private function read_record( array $header, array $slot ) : ?array {
		$length = $slot['l'];

		if (
			$length < self::RECORD_HEADER_SIZE
			|| $length > self::MAX_ENTRY_BYTES
			|| $slot['o'] < $header['data_start']
			|| $slot['o'] > PHP_INT_MAX - $length
		) {
			return null;
		}

		$bytes  = $this->pread( $slot['o'], $length );
		$record = self::verify_record( $bytes, $slot );

		if ( null === $record ) {
			return null;
		}

		return [
			'key'     => substr( $bytes, self::RECORD_HEADER_SIZE, $record['key_length'] ),
			'type'    => $record['type'],
			'value'   => substr( $bytes, self::RECORD_HEADER_SIZE + $record['key_length'] ),
			'expires' => $record['expires'],
		];
	}

	/**
	 * Check a record's lengths, expiry, type and checksum against its slot.
	 *
	 * @param string             $bytes
	 * @param array<string, int> $slot
	 * @return array<string, int>|null The record header, or null when damaged.
	 */
	private static function verify_record( string $bytes, array $slot ) : ?array {
		if ( strlen( $bytes ) !== $slot['l'] ) {
			return null;
		}

		$record = unpack( 'Vcrc/vkey_length/Ctype/Creserved/Vvalue_length/Vexpires', $bytes );

		if (
			self::RECORD_HEADER_SIZE + $record['key_length'] + $record['value_length'] !== $slot['l']
			|| $record['expires'] !== $slot['e']
			|| $record['type'] > self::TYPE_STRING
			|| crc32( substr( $bytes, 4 ) ) !== $record['crc']
		) {
			return null;
		}

		return $record;
	}

	/**
	 * Call a function with every occupied slot of the index.
	 *
	 * @param array<string, int>  $header
	 * @param callable(array) : void $visit
	 * @return void
	 */
	private function scan( array $header, callable $visit ) : void {
		for ( $position = 0; $position < $header['slots']; $position += self::SCAN_CHUNK ) {
			$count  = min( self::SCAN_CHUNK, $header['slots'] - $position );
			$buffer = $this->pread( self::slot_offset( $position ), $count * self::SLOT_SIZE );
			$read   = intdiv( strlen( $buffer ), self::SLOT_SIZE );

			for ( $i = 0; $i < $read; $i++ ) {
				$slot = unpack( 'Ph/Po/Vl/Ve', $buffer, $i * self::SLOT_SIZE );

				if ( self::SLOT_EMPTY !== $slot['h'] && self::SLOT_TOMBSTONE !== $slot['h'] ) {
					$visit( $slot );
				}
			}
		}
	}

	/*
	|-------------------
	| COMPACTION
	|-------------------
	*/

	/**
	 * Whether the next write should compact the file first.
	 *
	 * @param array<string, int> $header
	 * @param int                $end      Current end of the file.
	 * @param int                $incoming Length of the record about to be written.
	 * @return bool
	 */
	private function needs_compaction( array $header, int $end, int $incoming ) : bool {
		$growth = $end - $header['data_start'] - $header['base'];

		return $end + $incoming > $this->limit_bytes()
			|| $header['used'] + $header['tombstones'] + 1 > $header['slots'] * self::MAX_LOAD
			|| $growth > max( self::MIN_GROWTH, $header['base'] );
	}

	/**
	 * Copy the live entries to a new file and put it in place.
	 *
	 * Runs under the write lock. When the new file cannot be put in place
	 * (e.g. Windows refuses to rename over an open file) and the old one has
	 * no room left, the cache is emptied instead.
	 *
	 * @param array<string, int> $header
	 * @param int                $end      Current end of the file.
	 * @param int                $incoming Length of the record about to be written.
	 * @param bool               $grow     Double the index even if its load is low.
	 * @return array<string, int>|null The header of the file now in use.
	 */
	private function compact( array $header, int $end, int $incoming, bool $grow = false ) : ?array {
		$now     = time();
		$limit   = $this->limit_bytes();
		$entries = [];
		$bytes   = 0;

		$this->scan(
			$header,
			static function ( array $slot ) use ( $now, $header, $end, &$entries, &$bytes ) : void {
				$expired = 0 !== $slot['e'] && $slot['e'] <= $now;
				$inside  = $slot['o'] >= $header['data_start'] && $slot['o'] + $slot['l'] <= $end;

				if ( ! $expired && $inside && $slot['l'] >= self::RECORD_HEADER_SIZE ) {
					$entries[] = $slot;
					$bytes += $slot['l'];
				}
			}
		);

		// Each entry costs its record and, at the index's load after compaction, two slots.
		$fixed = self::HEADER_SIZE + self::INITIAL_SLOTS * self::SLOT_SIZE;
		$cost  = $fixed + $bytes + count( $entries ) * 2 * self::SLOT_SIZE;

		if ( $cost + $incoming > $limit * 0.75 ) {
			// Too much live data: keep the newest entries, up to half the limit.
			usort( $entries, static fn ( array $a, array $b ) : int => $b['o'] <=> $a['o'] );

			$budget = intdiv( $limit, 2 ) - $fixed;
			$kept   = [];

			foreach ( $entries as $slot ) {
				$budget -= $slot['l'] + 2 * self::SLOT_SIZE;

				if ( $budget < 0 ) {
					break;
				}

				$kept[] = $slot;
			}

			$entries = $kept;
		}

		$slots = self::INITIAL_SLOTS;

		while ( $slots * 0.5 < count( $entries ) + 1 || ( $grow && $slots <= $header['slots'] ) ) {
			$slots *= 2;
		}

		// Read the old file in order.
		usort( $entries, static fn ( array $a, array $b ) : int => $a['o'] <=> $b['o'] );

		$replacement = $this->write_compacted( $header, $entries, $slots );

		if ( null !== $replacement ) {
			return $replacement;
		}

		if ( $end + $incoming > $limit ) {
			return $this->initialize( $header['hits'], $header['misses'] );
		}

		return $header;
	}

	/**
	 * Write the new file and rename it over the old one.
	 *
	 * @param array<string, int>       $header  Header of the old file.
	 * @param list<array<string, int>> $entries Slots to keep, in file order.
	 * @param int                      $slots   Index size of the new file.
	 * @return array<string, int>|null The new header, or null when the new file could not be put in place.
	 */
	private function write_compacted( array $header, array $entries, int $slots ) : ?array {
		$path = $this->path();
		$temp = $path . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		$out  = @fopen( $temp, 'x+b' );

		if ( false === $out ) {
			return null;
		}

		$mask       = $slots - 1;
		$data_start = self::HEADER_SIZE + $slots * self::SLOT_SIZE;
		$cursor     = $data_start;
		$index      = [];
		$buffer     = '';
		$ok         = ftruncate( $out, $data_start ) && 0 === fseek( $out, $data_start );

		foreach ( $entries as $slot ) {
			if ( ! $ok ) {
				break;
			}

			$record = $this->pread( $slot['o'], $slot['l'] );
			$parsed = self::verify_record( $record, $slot );

			if ( null === $parsed || self::hash( substr( $record, self::RECORD_HEADER_SIZE, $parsed['key_length'] ) ) !== $slot['h'] ) {
				continue; // Damaged: not copied.
			}

			$position = $slot['h'] & $mask;

			while ( isset( $index[ $position ] ) ) {
				$position = ( $position + 1 ) & $mask;
			}

			$index[ $position ] = pack( 'PPVV', $slot['h'], $cursor, $slot['l'], $slot['e'] );
			$cursor += $slot['l'];
			$buffer .= $record;

			if ( strlen( $buffer ) >= self::COPY_BUFFER ) {
				$ok     = self::write_all( $out, $buffer );
				$buffer = '';
			}
		}

		$ok = $ok && self::write_all( $out, $buffer ) && 0 === fseek( $out, self::HEADER_SIZE );

		if ( $ok ) {
			$empty = str_repeat( "\0", self::SLOT_SIZE );
			$chunk = '';

			for ( $position = 0; $position < $slots && $ok; $position++ ) {
				$chunk .= $index[ $position ] ?? $empty;

				if ( strlen( $chunk ) >= 65536 ) {
					$ok    = self::write_all( $out, $chunk );
					$chunk = '';
				}
			}

			$ok = $ok && self::write_all( $out, $chunk );
		}

		$new = [
			'flags'      => 0,
			'slots'      => $slots,
			'used'       => count( $index ),
			'tombstones' => 0,
			'created'    => $header['created'],
			'base'       => $cursor - $data_start,
			'hits'       => $header['hits'],
			'misses'     => $header['misses'],
			'data_start' => $data_start,
		];

		$ok = $ok
			&& 0 === fseek( $out, 0 )
			&& self::write_all( $out, self::pack_header( $new ) )
			&& fflush( $out )
			&& flock( $out, LOCK_EX );

		if ( ! $ok || ! @rename( $temp, $path ) ) {
			fclose( $out );
			@unlink( $temp );
			return null;
		}

		// Processes that still have the old file open reopen the path.
		$header['flags'] |= self::FLAG_MOVED;
		$this->write_header( $header );

		flock( $this->fh, LOCK_UN );
		fclose( $this->fh );

		stream_set_read_buffer( $out, 0 );
		stream_set_write_buffer( $out, 0 );

		$this->fh            = $out;
		$this->inode         = (int) ( fstat( $out )['ino'] ?? 0 );
		$this->inode_checked = time();
		$this->lock_mode     = LOCK_EX;
		++$this->writes;

		return $new;
	}

	/*
	|-------------------
	| FILE AND LOCKING
	|-------------------
	*/

	/**
	 * Lock the file and read a valid header.
	 *
	 * Reopens the path when the file was replaced, and resets a damaged or
	 * empty file (taking the write lock to do so).
	 *
	 * @param bool $exclusive Lock for writing.
	 * @param bool $full      Read every header field, not only what reads need.
	 * @return array<string, int>|null The header, with the lock held; null when the cache is unusable.
	 */
	private function begin( bool $exclusive, bool $full = false ) : ?array {
		if ( ! $this->open() ) {
			return null;
		}

		$full = $full || $exclusive;

		for ( $attempt = 0; $attempt < 4; $attempt++ ) {
			if ( ! $this->lock( $exclusive ) ) {
				return null;
			}

			$header = $this->read_header( $full );

			if ( null !== $header && $exclusive && $this->file_end() < $header['data_start'] ) {
				// Cut short inside the index: the next record would land in it.
				$header = null;
			}

			if ( null !== $header && 0 === ( $header['flags'] & self::FLAG_MOVED ) ) {
				return $header;
			}

			if ( $this->lock_depth > 1 ) {
				// Nested call: the outer operation holds the lock and the file.
				$this->unlock();
				return null;
			}

			if ( null !== $header ) {
				// Replaced by another process's compaction.
				$this->unlock();
				$this->reopen();
				continue;
			}

			if ( ! $exclusive ) {
				$this->unlock();
				$exclusive = true;
				$full      = true;
				continue;
			}

			if ( $this->file_end() > 0 ) {
				trigger_error( sprintf( 'Binary file cache: %s was damaged and has been reset.', $this->path() ), E_USER_NOTICE );
			}

			$header = $this->initialize();

			if ( null !== $header ) {
				return $header;
			}

			$this->unlock();
			return null;
		}

		return null;
	}

	/**
	 * Release the lock taken by begin().
	 *
	 * @return void
	 */
	private function end() : void {
		$this->unlock();
	}

	/**
	 * Take the lock, or count a nested use of it.
	 *
	 * @param bool $exclusive
	 * @return bool
	 */
	private function lock( bool $exclusive ) : bool {
		if ( $this->lock_depth > 0 ) {
			if ( $exclusive && LOCK_EX !== $this->lock_mode ) {
				return false; // Upgrading a held shared lock could deadlock.
			}

			++$this->lock_depth;
			return true;
		}

		$mode = $exclusive ? LOCK_EX : LOCK_SH;

		if ( ! flock( $this->fh, $mode ) ) {
			return false;
		}

		$this->lock_mode  = $mode;
		$this->lock_depth = 1;

		return true;
	}

	/**
	 * Release one level of the lock.
	 *
	 * @return void
	 */
	private function unlock() : void {
		if ( 0 === $this->lock_depth ) {
			return;
		}

		if ( 0 === --$this->lock_depth ) {
			if ( null !== $this->fh ) {
				flock( $this->fh, LOCK_UN );
			}

			$this->lock_mode = 0;
		}
	}

	/**
	 * Open the cache file, creating it and its directory when missing.
	 *
	 * At most once a second, also checks that the path still names the open
	 * file, in case it was deleted or replaced from outside.
	 *
	 * @return bool
	 */
	private function open() : bool {
		if ( null !== $this->fh ) {
			$now = time();

			if ( 0 === $this->lock_depth && $now !== $this->inode_checked ) {
				$this->inode_checked = $now;
				clearstatcache( true, $this->path() );
				$stat = @stat( $this->path() );

				if ( false === $stat || (int) $stat['ino'] !== $this->inode ) {
					$this->reopen();
				}
			}

			return null !== $this->fh;
		}

		if ( '' === $this->base_dir || ! self::valid_filename( $this->filename ) ) {
			return false;
		}

		$dir = rtrim( $this->base_dir, '/\\' );

		if ( ! is_dir( $dir ) && ! @mkdir( $dir, $this->dir_perm, true ) && ! is_dir( $dir ) ) {
			return false;
		}

		$fh = @fopen( $this->path(), 'c+b' );

		if ( false === $fh ) {
			return false;
		}

		// Reads must reach the file: PHP's buffer would hide other processes' writes.
		stream_set_read_buffer( $fh, 0 );
		stream_set_write_buffer( $fh, 0 );

		$this->fh            = $fh;
		$this->inode         = (int) ( fstat( $fh )['ino'] ?? 0 );
		$this->inode_checked = time();

		return true;
	}

	/**
	 * Close and open the path again.
	 *
	 * @return void
	 */
	private function reopen() : void {
		if ( null !== $this->fh ) {
			fclose( $this->fh );
			$this->fh = null;
		}

		$this->open();
	}

	/**
	 * Flush statistics and close the file.
	 *
	 * @return void
	 */
	private function close() : void {
		if ( null === $this->fh ) {
			return;
		}

		if ( 0 === $this->lock_depth ) {
			$this->flush_stats();
		}

		if ( null !== $this->fh ) {
			fclose( $this->fh );
		}

		$this->fh         = null;
		$this->lock_depth = 0;
		$this->lock_mode  = 0;
	}

	/**
	 * Empty the file: header and an empty index. The write lock must be held.
	 *
	 * @param int $hits   Hits to keep.
	 * @param int $misses Misses to keep.
	 * @return array<string, int>|null
	 */
	private function initialize( int $hits = 0, int $misses = 0 ) : ?array {
		$data_start = self::HEADER_SIZE + self::INITIAL_SLOTS * self::SLOT_SIZE;
		$header     = [
			'flags'      => 0,
			'slots'      => self::INITIAL_SLOTS,
			'used'       => 0,
			'tombstones' => 0,
			'created'    => time(),
			'base'       => 0,
			'hits'       => $hits,
			'misses'     => $misses,
			'data_start' => $data_start,
		];

		// Truncating to zero first guarantees an all-empty index.
		if ( ! ftruncate( $this->fh, 0 ) || ! ftruncate( $this->fh, $data_start ) ) {
			return null;
		}

		++$this->writes;

		return $this->write_header( $header ) ? $header : null;
	}

	/**
	 * Read and verify the header.
	 *
	 * @param bool $full Every field; otherwise only flags and slots, which reads need.
	 * @return array<string, int>|null Null when missing or damaged.
	 */
	private function read_header( bool $full ) : ?array {
		$bytes = $this->pread( 0, self::HEADER_SIZE );

		if (
			self::HEADER_SIZE !== strlen( $bytes )
			|| ! str_starts_with( $bytes, self::SIGNATURE )
			|| crc32( substr( $bytes, 0, self::HEADER_SIZE - 4 ) ) !== unpack( 'V', $bytes, self::HEADER_SIZE - 4 )[1]
		) {
			return null;
		}

		$header = $full ? unpack( self::HEADER_UNPACK, $bytes ) : unpack( 'vflags/Vslots', $bytes, 6 );
		$slots  = $header['slots'];

		if ( $slots < self::INITIAL_SLOTS || 0 !== ( $slots & ( $slots - 1 ) ) ) {
			return null;
		}

		if ( $full && $header['used'] + $header['tombstones'] > $slots ) {
			return null;
		}

		$header['data_start'] = self::HEADER_SIZE + $slots * self::SLOT_SIZE;

		return $header;
	}

	/**
	 * Write the header.
	 *
	 * @param array<string, int> $header
	 * @return bool
	 */
	private function write_header( array $header ) : bool {
		return $this->pwrite( 0, self::pack_header( $header ) );
	}

	/**
	 * Encode a header with its checksum.
	 *
	 * @param array<string, int> $header
	 * @return string
	 */
	private static function pack_header( array $header ) : string {
		$bytes = pack(
			self::HEADER_FORMAT,
			'CMBC',
			self::FORMAT_VERSION,
			$header['flags'],
			$header['slots'],
			max( 0, $header['used'] ),
			max( 0, $header['tombstones'] ),
			$header['created'],
			max( 0, $header['base'] ),
			$header['hits'],
			$header['misses'],
			0,
			0
		);

		return $bytes . pack( 'V', crc32( $bytes ) );
	}

	/**
	 * The end of the file, where the next record goes.
	 *
	 * @return int
	 */
	private function file_end() : int {
		return 0 === fseek( $this->fh, 0, SEEK_END ) ? (int) ftell( $this->fh ) : 0;
	}

	/**
	 * Read bytes at an offset.
	 *
	 * @param int $offset
	 * @param int $length
	 * @return string Fewer bytes at the end of the file.
	 */
	private function pread( int $offset, int $length ) : string {
		if ( $length <= 0 ) {
			return '';
		}

		// Silenced: a damaged slot can point past any real file; the short read rejects it.
		$bytes = @stream_get_contents( $this->fh, $length, $offset );

		return false === $bytes ? '' : $bytes;
	}

	/**
	 * Write bytes at an offset.
	 *
	 * @param int    $offset
	 * @param string $bytes
	 * @return bool
	 */
	private function pwrite( int $offset, string $bytes ) : bool {
		return 0 === fseek( $this->fh, $offset ) && self::write_all( $this->fh, $bytes );
	}

	/**
	 * Write a whole string at the current position.
	 *
	 * @param resource $fh
	 * @param string   $bytes
	 * @return bool
	 */
	private static function write_all( $fh, string $bytes ) : bool {
		$length  = strlen( $bytes );
		$written = 0;

		while ( $written < $length ) {
			$result = fwrite( $fh, 0 === $written ? $bytes : substr( $bytes, $written ) );

			if ( false === $result || 0 === $result ) {
				return false;
			}

			$written += $result;
		}

		return true;
	}

	/*
	|-------------------
	| HELPERS
	|-------------------
	*/

	/**
	 * Path of the cache file.
	 *
	 * @return string
	 */
	private function path() : string {
		return rtrim( $this->base_dir, '/\\' ) . '/' . $this->filename;
	}

	/**
	 * Maximum file size in bytes.
	 *
	 * @return int
	 */
	private function limit_bytes() : int {
		return $this->storage_limit * 1048576;
	}

	/**
	 * Largest record accepted: a quarter of the limit, at most 16 MB.
	 *
	 * @return int
	 */
	private function max_entry_bytes() : int {
		return min( self::MAX_ENTRY_BYTES, intdiv( $this->limit_bytes(), 4 ) );
	}

	/**
	 * Offset of an index slot.
	 *
	 * @param int $position
	 * @return int
	 */
	private static function slot_offset( int $position ) : int {
		return self::HEADER_SIZE + $position * self::SLOT_SIZE;
	}

	/**
	 * The key's 64-bit hash; never 0 or 1, which mark empty and deleted slots.
	 *
	 * @param string $key
	 * @return int
	 */
	private static function hash( string $key ) : int {
		$hash = unpack( 'P', hash( 'xxh3', $key, true ) )[1];

		return self::SLOT_TOMBSTONE >= $hash && $hash >= self::SLOT_EMPTY ? $hash + 2 : $hash;
	}

	/**
	 * Absolute expiry of a TTL; 0 means none.
	 *
	 * @param int $ttl
	 * @return int
	 */
	private static function expiry( int $ttl ) : int {
		return $ttl > 0 ? min( time() + $ttl, 0xFFFFFFFF ) : 0;
	}

	/**
	 * Encode a value: integers and strings raw, anything else serialized.
	 *
	 * @param mixed $value
	 * @return array{0: int, 1: string}
	 */
	private static function encode( mixed $value ) : array {
		return match ( true ) {
			is_int( $value )    => [ self::TYPE_INT, pack( 'q', $value ) ],
			is_string( $value ) => [ self::TYPE_STRING, $value ],
			default             => [ self::TYPE_SERIALIZED, serialize( $value ) ],
		};
	}

	/**
	 * Decode a stored value.
	 *
	 * @param int    $type
	 * @param string $bytes
	 * @return mixed
	 */
	private static function decode( int $type, string $bytes ) : mixed {
		return match ( $type ) {
			self::TYPE_INT    => unpack( 'q', $bytes )[1],
			self::TYPE_STRING => $bytes,
			default           => unserialize( $bytes, [ 'allowed_classes' => true ] ),
		};
	}

	/**
	 * Whether a file name is safe to use.
	 *
	 * @param string $filename
	 * @return bool
	 */
	private static function valid_filename( string $filename ) : bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,127}$/', $filename );
	}

	/**
	 * Count a hit.
	 *
	 * @return void
	 */
	private function record_hit() : void {
		++$this->pending_hits;

		if ( ! $this->shutdown_registered ) {
			$this->register_shutdown();
		}
	}

	/**
	 * Count a miss.
	 *
	 * @return void
	 */
	private function record_miss() : void {
		++$this->pending_misses;

		if ( ! $this->shutdown_registered ) {
			$this->register_shutdown();
		}
	}

	/**
	 * Flush the counts once, at shutdown.
	 *
	 * @return void
	 */
	private function register_shutdown() : void {
		$this->shutdown_registered = true;

		register_shutdown_function( function () : void {
			if ( 0 === $this->lock_depth ) {
				$this->flush_stats();
			}
		} );
	}
}
