<?php
/**
 * Cache test exception class file.
 *
 * @author  Callistus Nwachukwu
 * @package Callismart\Cache\Exceptions
 */

declare( strict_types = 1 );

namespace Callismart\Cache\Exceptions;

/**
 * Thrown by a cache adapter's test() method when a connection probe or
 * round-trip operation fails.
 *
 * Each throw site supplies a human-readable message that describes the
 * exact failure point, so it can be shown to an administrator as it is.
 * The messages pass through Translation::__().
 *
 * Test failures are operational conditions (unreachable server, bad
 * credentials, misconfigured path) rather than programming errors.
 */
class CacheTestException extends CacheException {}
