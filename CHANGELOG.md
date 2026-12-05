# Changelog

## 1.1.0

- New `binaryfile` adapter (`Adapters\BinaryFileCacheAdapter`): a persistent
  cache in one binary file that needs no PHP extension, only a writable
  directory on a local disk. Reads take about 4 µs and writes 4–6 µs. Damaged
  or truncated files never return wrong data: damaged entries read as misses
  and a damaged file is reset. See the README for the design and limits.
## 1.0.1

- The SQLite adapter no longer syncs the disk on every write
  (`PRAGMA synchronous = NORMAL` with its WAL journal). Writes are about four
  times faster. A power loss can lose the last few writes but cannot corrupt
  the cache file.

## 1.0.0

First release, extracted from Smart License Server's `SmartLicenseServer\Cache`
(`Cache`, `CacheGroup`, `CacheStats`, `CacheAwareTrait`, the adapter interface
and the runtime, APCu, Redis, Memcached and SQLite adapters) into the
`Callismart\Cache` namespace.

Changes compared with the extracted code:

- `Cache` no longer needs the app's settings. It takes a default lifetime in
  seconds, or a callable that returns one, and a key prefix for groups
  (`<prefix>_group:…`). It can be created with `new` as well as through
  `Cache::instance()`.
- `CacheAdapterInterface` declares `get_id()` and `get_name()` itself.
- Errors throw the library's `Exceptions\CacheException`. `test()` failures
  throw `Exceptions\CacheTestException`, which extends it. An unknown method
  on `Cache` throws `BadMethodCallException`.
- User-facing strings go through `Translation::__()`, so a host can translate
  them.
- Probe and lock keys are named `__callismart_cache_*`.
- `increment()` and `decrement()` treat a missing key the same on every adapter:
  it starts from `$initial`, so the result is `$initial ± $offset`. Before,
  APCu ignored `$initial`, and Memcached returned `$initial` unchanged and
  emitted a warning on the text protocol.
- `CacheAwareTrait` keys are `<Class>::<method>:<md5>`. Invalid UTF-8 in
  parameters still gives a key.
