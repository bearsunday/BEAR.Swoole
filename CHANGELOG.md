# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

### Changed
- `SwooleModule` binds BEAR.Sunday's `ServerContextInterface` to `SwooleServerContext`; requires bear/sunday 1.10.
- The server array built from a Swoole request (`ServerContextInterface`, PSR-7 server params, `$_SERVER` in `WebContextParam`) now matches PHP-FPM: `SERVER_PORT` and `REMOTE_PORT` are strings, and `PHP_AUTH_USER`, `PHP_AUTH_PW` and `PHP_AUTH_DIGEST` are derived from the `Authorization` header. Code that reads the ports as ints must cast them.

## [0.9.0] - 2026-09-20

### Changed
- Require `bear/package` >=1.24, whose fixed cache dir provider makes the master-side `#[CacheDir]` pre-resolution redundant.

## [0.8.1] - 2026-09-20

### Fixed
- Stop `Responder` from sharing the Swoole response across concurrent coroutines: a per-worker mutable field could let one client's response be written to another's already-closed connection when rendering yielded (e.g. an I/O-bound renderer). The response now travels through coroutine-local context, mirroring the existing request-seeding pattern.

## [0.8.0] - 2026-08-29

### Changed
- Build the object graph in each worker after the fork, instead of once in the master before it.
- Bind every ResourceObject up front so no AOP proxy is written while requests are being served.
- Print the startup banner from the last worker to finish booting, so it signals readiness.
- Raise dependency floors coroutine safety relies on: `ray/di` to `^2.23`, `bear/query-repository` to `^1.15`.

### Added
- Respond 503 with `Retry-After` while a worker is still building its object graph.
- PHP 8.5 in the CI test matrix.

## [0.7.1] - 2026-07-06

### Fixed
- Expose Swoole's raw request body via `HTTP_RAW_POST_DATA` so JSON/form PUT/PATCH/POST bodies are no longer lost.
- Move router matching inside the request handler's try/catch so a malformed request body returns 400 instead of killing the worker.
- Widen the request handler's catch from `Exception` to `Throwable` so a scalar JSON body or an unknown method (via `_method` / `X-HTTP-Method-Override`) returns 500 instead of killing the worker.
- Treat RFC 9110 ETags (e.g. `W/"abc"`) that the PSR-6 etag pool cannot express as a cache miss instead of a 500.
- Drop a client-supplied `Raw-Post-Data` header before populating `HTTP_RAW_POST_DATA` from the real body, preventing header-based body injection.

## [0.7.0] - 2026-02-03

### Added
- `SwooleUriProvider` and `SwooleUploadfilesProvider`.
- Direct bindings for `ServerRequestInterface`, `UriInterface`, and `UploadFiles`.

### Changed
- Dependency `ray/psr7-module` updated to `^1.4`.
- `SwooleRequestProvider` now manages coroutine-safe request scope via autonomous discovery.
- Added `SwooleServerRequestConverter` for PSR-17 compliant request conversion.
- `bootstrap.php` refactored to seed the raw Swoole request into the coroutine context.
- `SwooleRequestProxy` refactored to lazy coroutine-context proxy.

### Deprecated
- Dependency on `Ray\HttpMessage\RequestProviderInterface` is now deprecated.

### Removed
- `SuperGlobals` class (non-coroutine-safe).
- `SwooleRequestContext` (redundant).
- `SwooleServerRequest` (legacy; replaced by `SwooleServerRequestConverter`).
