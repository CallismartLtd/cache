<?php
/**
 * Cache exception class file.
 *
 * @author  Callistus Nwachukwu
 * @package Callismart\Cache\Exceptions
 */

declare( strict_types = 1 );

namespace Callismart\Cache\Exceptions;

use RuntimeException;

/**
 * Base exception of the cache library: a cache that cannot be set up or used.
 */
class CacheException extends RuntimeException {}
