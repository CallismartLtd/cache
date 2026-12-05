<?php
/**
 * Cache manager class file.
 *
 * @author  Callistus Nwachukwu
 * @package Callismart\Cache
 */

declare( strict_types = 1 );

namespace Callismart\Cache;

use BadMethodCallException;
use Callismart\Cache\Adapters\CacheAdapterInterface;
use Callismart\Cache\Exceptions\CacheException;
use Closure;

/**
 * The cache: one adapter, a default lifetime, and named groups.
 *
 * Create one with an adapter and use it directly, or set it up once as the
 * shared instance with instance( $adapter, ... ) and fetch it later with
 * instance():
 *
 *     $cache = Cache::instance( new RedisCacheAdapter(), default_ttl: 3600, prefix: 'myapp' );
 *     $cache->group( CacheGroup::DATA )->set( 'user:1', $user );
 *
 * The default lifetime may be a callable, read on every call, so a setting
 * changed at runtime applies at once:
 *
 *     new Cache( $adapter, fn () : int => (int) $settings->get( 'default_cache_ttl', 0 ) );
 *
 * Methods are proxied to the adapter:
 *
 * @method mixed get( string $key ) Retrieve a cached value by key.
 * @method bool set( string $key, mixed $value, int $ttl = 0 ) Store a value in the cache.
 * @method bool delete( string $key ) Delete a cache entry by key.
 * @method bool has( string $key ) Check if a cache entry exists.
 * @method bool clear() Clear the entire cache, state included. Only for an
 *         administrator's explicit "clear cache"; to invalidate data, use
 *         group( CacheGroup::DATA )->invalidate().
 * @method mixed modify( string $key, callable $callback, int $ttl = 0, mixed $default = null ) Atomically read, modify, and rewrite a cached value via a callback.
 * @method int|bool increment( string $key, int $offset = 1, int $initial = 0, int $ttl = 0 ) Atomically increment a numeric cache value.
 * @method int|bool decrement( string $key, int $offset = 1, int $initial = 0, int $ttl = 0 ) Atomically decrement a numeric cache value.
 * @method array<string, array<string, mixed>> get_settings_schema() Return required configuration fields.
 * @method void set_settings( array<string, mixed> $settings ) Set adapter configuration.
 * @method bool is_supported() Tells whether the adapter can run in the host environment.
 * @method bool is_active() Tells whether the cache is active.
 * @method bool is_persistent() Tells whether a value written in one request can be read in the next.
 * @method CacheStats get_stats() Return runtime statistics for this cache adapter.
 * @method bool test( array<string, mixed> $settings ) Test whether the adapter can connect and operate with the supplied settings.
 * @method string get_name() Get the cache adapter name.
 * @method string get_id() Get the cache adapter id.
 */
final class Cache {

	/**
	 * The shared instance.
	 *
	 * @var Cache|null
	 */
	private static ?Cache $instance = null;

	/**
	 * Groups handed out, by name.
	 *
	 * @var array<string, CacheGroup>
	 */
	private array $groups = [];

	/**
	 * The default lifetime, or what reads it.
	 *
	 * @var int|Closure(): int
	 */
	private int|Closure $default_ttl;

	/**
	 * Constructor.
	 *
	 * @param CacheAdapterInterface $adapter     Where values are stored.
	 * @param int|callable          $default_ttl Default lifetime in seconds (0 = none), or a callable returning it.
	 * @param string                $prefix      Prefix of the keys groups write, e.g. your app's name.
	 *                                           Letters, digits, "_" and "-".
	 * @throws CacheException When the prefix is not valid.
	 */
	public function __construct(
		private CacheAdapterInterface $adapter,
		int|callable $default_ttl = 0,
		public readonly string $prefix = 'cache'
	) {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]+$/', $prefix ) ) {
			throw new CacheException( sprintf( '"%s" is not a valid cache key prefix.', $prefix ) );
		}

		$this->default_ttl = is_int( $default_ttl ) ? $default_ttl : Closure::fromCallable( $default_ttl );
	}

	/**
	 * Swap the adapter.
	 *
	 * @param CacheAdapterInterface $adapter
	 * @return void
	 */
	public function set_adapter( CacheAdapterInterface $adapter ) : void {
		$this->adapter = $adapter;
	}

	/**
	 * The adapter in use.
	 *
	 * @return CacheAdapterInterface
	 */
	public function get_adapter() : CacheAdapterInterface {
		return $this->adapter;
	}

	/*
	|-----------------
	| SHARED INSTANCE
	|-----------------
	*/

	/**
	 * The shared instance; the first call creates it and must pass the adapter.
	 *
	 * @param CacheAdapterInterface|null $adapter     Required on the first call; ignored after.
	 * @param int|callable               $default_ttl See __construct().
	 * @param string                     $prefix      See __construct().
	 * @return self
	 * @throws CacheException When called first without an adapter.
	 */
	public static function instance( ?CacheAdapterInterface $adapter = null, int|callable $default_ttl = 0, string $prefix = 'cache' ) : self {
		if ( null === self::$instance ) {
			if ( null === $adapter ) {
				throw new CacheException( 'The shared cache must be set up first with a cache adapter.' );
			}

			self::$instance = new self( $adapter, $default_ttl, $prefix );
		}

		return self::$instance;
	}

	/**
	 * Forget the shared instance (tests, or a reboot).
	 *
	 * @return void
	 */
	public static function reset_instance() : void {
		self::$instance = null;
	}

	/*
	|--------
	| GROUPS
	|--------
	*/

	/**
	 * A named group of keys that can be invalidated together.
	 *
	 * @param string $name Lowercase letters, digits, "_" and "-".
	 * @return CacheGroup
	 */
	public function group( string $name ) : CacheGroup {
		return $this->groups[ $name ] ??= new CacheGroup( $this, $name );
	}

	/*
	|----------
	| SETTINGS
	|----------
	*/

	/**
	 * The default lifetime in seconds; 0 means no default.
	 *
	 * @return int
	 */
	public function default_ttl() : int {
		$ttl = $this->default_ttl instanceof Closure ? ( $this->default_ttl )() : $this->default_ttl;

		return max( 0, (int) $ttl );
	}

	/*
	|-------
	| PROXY
	|-------
	*/

	/**
	 * Call an adapter method.
	 *
	 * @param string $method
	 * @param array  $args
	 * @return mixed
	 * @throws BadMethodCallException When the adapter has no such method.
	 */
	public function __call( string $method, array $args ) : mixed {
		if ( method_exists( $this->adapter, $method ) ) {
			return $this->adapter->$method( ...$args );
		}

		throw new BadMethodCallException( sprintf( 'Call to undefined method %s::%s().', static::class, $method ) );
	}
}
