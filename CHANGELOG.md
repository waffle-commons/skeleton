# Changelog — waffle-commons/skeleton

All notable changes to this component are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Released in lockstep with the Waffle Commons umbrella tag.

## [Unreleased]

### Security
- S-B1-07 (LOW, queue).
- S-B1-08 (LOW, queue).
- **The image runs FrankenPHP 1.14.3 on PHP 8.5.14** (was 1.13.2 on PHP 8.5.12), with Caddy 2.11.9 and the base image still pinned by digest. PHP 8.5.13 and 8.5.14 are security releases (2026-11-19, 18 CVEs, among them session, use-after-free, URI and Phar fixes; 2026-12-17, 14 CVEs, among them an OPcache flaw that can crash workers and an escaping bypass in MySQL's gb18030 charset). FrankenPHP 1.13.3 to 1.14.3 fix its own advisories since 1.13.2, several in worker mode, where state from one request reached the next: the previous request's code running while the next client's output is active (GHSA-8qcf-v46r-g2mc) or after a request refused for its body size (GHSA-75j9-f38w-7vc9), per-request environment variables (GHSA-8386-64gm-3m8q), `http_get_last_response_headers()` (GHSA-pmvg-8483-mw84) and the `SID` constant (GHSA-6ch7-hcgm-ch56) leaking into later requests. A project generated from an earlier skeleton gets the fix by setting the same `FRANKEN_VERSION`, `PHP_VERSION` and `FRANKEN_DIGEST` in its `docker/Dockerfile`. `PHP_VERSION` is now `8.5`, no longer `8`: since FrankenPHP 1.14.0, the `php8` tag is PHP 8.6.
- The Compose services are re-pinned by digest to their current images: Redis 7.4.12 and PostgreSQL 17.12, both security releases.
- Composer 2.11.2 (was 2.10.3) in `docker/Dockerfile` and `create-project.sh`, pinned by digest. It fixes GHSA-jhfp-4ppm-crmm and GHSA-w6hj-6587-3jh5 (high) and GHSA-fm2w-xgf2-f9fh (medium).
- S-A03-04 (LOW, skeleton).
- S-A02-05.
- S-A02-01 (MEDIUM, skeleton).
- S-A02-11 (LOW, skeleton).
- S-A02-02 (MEDIUM, skeleton).
- S-A02-10 (MEDIUM, skeleton).
- S-A04-06 (MEDIUM, skeleton).
- S-A06-01 (MEDIUM, skeleton).
- S-W1-03 (LOW, skeleton).
- S-WA-04 (LOW, skeleton).
- S-A01-08 (MEDIUM, skeleton).
- S-A02-09 (LOW, skeleton).
- S-A06-02 (MEDIUM, skeleton).
- S-A10-07 (MEDIUM, skeleton).
- S-A02-03 (LOW, skeleton).
- S-A02-08 (LOW, skeleton).
- S-A04-07 (LOW, skeleton).
- S-W1-03 (LOW, skeleton), follow-up.
- S-WA-02 (MEDIUM, skeleton).
- S-WA-03 (LOW, skeleton).
- S-WA-02 (MEDIUM, skeleton), follow-up.
- S-A04-07 (LOW, skeleton), follow-up.
- S-A10-07 (MEDIUM, skeleton), follow-up.
- S-WA-03 (LOW, skeleton), follow-up: the reference credential repository refuses a signature counter that does not advance (0 over a stored 0 excepted), in `updateSignCount()` and in `compareAndSetSignCount()`.
- S-WA-03 (LOW, skeleton), follow-up: on a non-Redis cache, `WebAuthnFactory` registers `PlainWriteCredentialRepository`, which does not claim `SignCountCompareAndSetInterface` (the PSR-16 store reads then writes), so the authenticator logs its clone-detection warning and advances the counter through the monotonic `updateSignCount()`; on Redis the repository keeps its atomic compare-and-set.
- S-A04-07 (LOW, skeleton), follow-up: the secret rule is described as what `SecretFactory::isStrong()` enforces (at least 64 hex or 43 base64 characters, 10 distinct, no repeat, no `ChangeMe`), a shape heuristic rather than an entropy measurement; the production refusal message no longer claims random bits.
- S-A04-03 (LOW, skeleton). Les jetons et signatures émis avant ce changement ne se valident plus.
- S-A04-07 (LOW, skeleton), follow-up.
- S-A02-08 (LOW, skeleton), follow-up: outside `dev` and `test`, a missing or false `waffle.security.cookie.secure` refuses the boot (`InsecureSessionCookieException`), as an empty `trusted_hosts` does.
- S-WA-03 (LOW, skeleton), follow-up: outside `dev` and `test`, `WebAuthnFactory` refuses to boot on a non-Redis cache (`NonAtomicWebAuthnStoreException`), whose compare-and-swap is a read then a write; the docblocks no longer claim the counter never moves back on that store.
- S-WA-03 (LOW, skeleton), follow-up: `waffle.auth.webauthn.enabled` (true by default) switches passkeys off; when false, no WebAuthn route, store, ceremony or authenticator is wired and the non-atomic store guard does not apply, so a production app without passkeys boots on a `file` or `array` cache.
- Second audit, S-W1-01 and S-W1-02 (MEDIUM, skeleton).
- Second audit, S-A06-01 and S-A06-02 (MEDIUM, skeleton), S-A09-02 (LOW, auth).
- Second audit, S-A02-01 and S-A07-01 (MEDIUM, skeleton), S-A02-02 and S-A03-02 (LOW, skeleton).
- S-A04-07 (LOW, skeleton), follow-up: `SecretFactory` applies the rule auth's `StaticKeyResolver` applies (`KeyMaterial::isStrong()`, from utils) to every secret, so in production an auth secret the resolver would refuse stops the boot with the French `WeakSecretException`, naming `WAFFLE_AUTH_SECRET`, never the value, instead of auth's English `MissingAuthSecretException`.
- S-A04-03 (LOW, skeleton), follow-up: in production, two equal bridge keys, or a per-purpose secret equal to `WAFFLE_AUTH_SECRET`, refuse the boot (`SharedAuthKeyException`, naming the variables, never the values); `dev` and `test` log a warning. `waffle.auth.legacy_raw_assertion_key: true` (false by default) lets the assertion key alone equal the raw `WAFFLE_AUTH_SECRET`, for a bridge peer that does not derive its keys yet, with a warning at every boot.
- S-A04-03 (LOW, skeleton), follow-up: `AuthDemoController::demoToken()` receives the kernel's `AuthKeys` by injection (registered in the container at boot) instead of resolving them on every request, so in `dev` without `WAFFLE_AUTH_SECRET` the demo token is signed with the same per-process key the kernel's JWT verifier holds.
- S-A04-03 (LOW, skeleton), follow-up: no bridge key, `WAFFLE_AUTH_SECRET` included, may equal `APP_SECRET` or an explicit `WAFFLE_CSRF_SECRET`; production refuses the boot (naming the variables, never the values), `dev` and `test` log a warning. `APP_SECRET` and `WAFFLE_CSRF_SECRET` are not compared with each other, and `waffle.auth.legacy_raw_assertion_key` never covers either.
- S-A04-07 (LOW, skeleton), follow-up: `MetricsFactory::token()` applies the full key-material rule (`KeyMaterial::isStrong()`) to `METRICS_TOKEN`, the rule `ProbeMiddleware` and `MetricsMiddleware` also apply, before they see the token: in production a weak token refuses the boot (`WeakSecretException`, in French, naming the variable, never the value); in `dev` and `test` it is ignored, so no token grants access, with a warning on the security log. The environment is the new optional `$env` argument, else `waffle.env`, else production.
- Dependencies: `web-auth/webauthn-lib` `^5.3.18`, the first release without the published advisories (the six 5.3.13 fixed, then GHSA-3m9m-888v-4275: an `x5c` sent as a CBOR map bypassed attestation chain validation), so a project created from the skeleton can no longer resolve an affected version. The lock takes `spomky-labs/cbor-php` 3.5.0 and `spomky-labs/pki-framework` 1.6.4, which fix the advisories `composer audit` reported on the earlier versions.
- Second audit, S-A03-01 (MEDIUM, skeleton).

### Fixed
- **The development stack reloads your code.** Its workers kept the application in memory without watching any file, so a new controller or an edited one answered only after `docker compose restart php`, while the README promised an instant reload. `docker-compose.yml` now runs four workers that restart when a file changes in `src/`, `config/` or `public/`, or when `.env` does. A project created earlier gets it by copying the `FRANKENPHP_CONFIG` block. The production image is unchanged: it watches nothing.
- `waffle_http_requests_total` counts the status the client received. An exception that crossed `TracingMiddleware` (a refused host, a 401, 403, 404, 422 or 429) was counted as a 500: `AppKernelFactory` now mounts the same error handler again right inside the tracing middleware, as the workspace does.
- The comments of `.env.example` and `docker-compose.yml` say what happens without Redis: the application starts and `/readyz` stays 200, since the cache is not a required check, while every cache call and the passkeys fail.
- `SharedCredentialRepository::save()` writes the account's index before the credential, so an interrupted save never leaves a credential its account does not list (second audit, M-app-06).
- D10: `config/preload.php` picks the framework by the `src/` folder of each package installed under `vendor/waffle-commons/` (`App\Preload\FrameworkSources`, real paths), no longer by a `/waffle-commons/` substring that a project's own path can contain, nor by `/tests/` or `/bin/` anywhere in the path. In the dev container, where the project lives under `/waffle-commons/`, the old test selected 6,743 of the 6,817 classmap entries (Psalm, PHPUnit, Predis, the project's own classes); it now selects the framework's 619.
- Outside production, `SecretFactory::auth()` treats an auth secret that the JWT key resolver would refuse (the `.env.example` placeholder included) like a missing one: a random per-process secret replaces it, with a warning on the security log, instead of a boot failure.
- The shared WebAuthn store and credential repository raise their exception messages in French, like the rest of the skeleton.
- M-app-04: `AppKernelFactory::create()` is split into mount steps (`loadConfig()`, `trustedHosts()`, `mountObservability()`, `mountEdge()`, `mountApplication()`) that share one `KernelAssembly` parameter object (`KernelSettings`, `HttpKit`); its public signature and the stack order are unchanged. A second pass moves the container, PSR-17 kit, settings, HTTP client, secure container, stack and listener steps into their own methods, so `mago lint --only halstead` no longer flags `create()`.
- M-app-06: the demo token endpoint encodes its JWS segments with `auth`'s `Base64Url::encode()` instead of a local closure.
- M-app-09: `HelloInput` throws utils' `ValidationException`, the one `RegistrationInput` throws through `Assert`: it carries the field, and the core one is deprecated (D-101).
- M-app-05: `AppKernelFactory` drops an always-true `class_exists()` check, an unused pool-size constant and a second registration of the cache, and hands its pool straight to `TransactionIsolationMiddleware`.
- M-app-03: the trusted hosts, SSRF allow-list, CORS and WebAuthn origins, assertion hosts, required health checks and trusted proxies are read through one `ConfigList::strings()` helper that keeps only string entries, instead of `@var list<string>` tags that checked nothing.
- M-app-01: `RouteParamSubjectResolver::resolve()` declares `?RouteParams`, a readonly object that holds the named string route parameters, or null, instead of `mixed`: the contract's subject is an object (D-151).
- M-app-02: `RedisPoolFactory::create()` marks its DSN `#[\SensitiveParameter]`, so a stack trace never prints the password it may carry.
- M-app-07: listener discovery reads each file once through utils' `ClassParser` and checks `#[AsEventListener]` by reflection, so an attribute such as `#[AsEventListener(event: X::class, priority: 5)]` no longer hides its listener.
- `create-project.sh` names what production needs: `APP_SECRET` and `WAFFLE_AUTH_SECRET`, two distinct values (`openssl rand -hex 32` for each), without which, or with the `.env.example` placeholder, the kernel refuses to boot. It used to ask for `WAFFLE_CSRF_SECRET`, which is optional since the CSRF key derives from `APP_SECRET`, and never named `APP_SECRET`. The README's production section states the same rules.
- The development stack (`docker-compose.yml`) runs beside another project's, or the framework's own: it no longer fixes `container_name` (`waffle-app-dev`, and `waffle-redis` and `waffle-postgres`, the framework dev stack's own names), so Compose names the containers after the project, and every host port comes from `.env`, with today's value as the default: `HTTP_PORT`, `HTTPS_PORT` and `HTTP3_PORT` (which `.env.example` listed but nothing read), and the new `REDIS_PUBLISHED_PORT` and `DB_PUBLISHED_PORT`. Inside the stack the services still reach each other by service name. A command in the container is now `docker compose exec php <command>`.

### Changed
- **A Redis address that names a database stops the boot.** `RedisPoolFactory`, behind the rate limiter, the circuit
  breakers and the passkeys, always uses database 0 and ignored the end of `redis://host:6379/2`: two applications
  that thought themselves apart shared their data. It now refuses a path, a fragment and any option, except the two
  time limits the cache reads from the same address (`?timeout=…&read_write_timeout=…`).
- **Who may register a passkey is a setting, `waffle.auth.webauthn.registration`.** `open` lets anyone register one, kept for a day: the default in `dev` and `test`. `authenticated` lets a signed-in account register its own. `disabled` removes the two registration routes: the default in every other environment, `prod` included, so set `authenticated` there when your users register passkeys. The routes keep their paths and names, in the new `WebAuthnRegistrationController`; `WebAuthnController` keeps the login.
- The development stack publishes its web ports on `127.0.0.1`: set `HTTP_BIND_ADDRESS` in `.env` to reach it from another machine.
- The production stack (`docker-compose.prod.yml`) fixes neither an image name nor container names, so two projects on one host keep their own, and its ports come from `HTTP_PORT`, `HTTPS_PORT` and `HTTP3_PORT`, with 80 and 443 as defaults.
- The router no longer receives the PSR-16 cache: each worker reads its routes from the code when it starts, Redis up or down.
- `public/index.php` gives `WaffleRuntime` the application's logger (the `core` channel): a request refused before the kernel, a kernel that throws, a failed emit and a failed `terminate()` now leave an entry.
- A discovered event listener is also registered in the container, under its class name: it is reset between requests when it implements `ResettableInterface`, and in `dev` a listener that keeps mutable state without implementing it stops the boot. `EventListenerDiscovery::discover()` takes the container as its second argument.
- With `waffle.cache.adapter: array`, a cached value lives for one request, as that adapter says. Passkeys then use a `file` cache of their own (`var/cache/passkeys`), in `dev` and `test`; production still requires `redis` for them.
- `public/index.php` refuses to start with `APP_ENV=test` (GW-06): `App\Factory\FrontControllerGuard` throws `App\Exception\TestEnvironmentServedException`, in French, before the kernel is built. `test` is the environment of the PHPUnit suite, which boots the kernel in memory without the front controller; served, it would relax the production guards as `dev` does (debug, an empty trusted-host list). Every other name, `Test` included, already gets the production guards.
- **The 0.1.0-beta8 contracts (FRZ-01).**
  - The shared WebAuthn stores and the credential repository implement the contracts' seams (`WebAuthnRegistrationStoreInterface`, `WebAuthnChallengeStoreInterface`, `SignCountCompareAndSetInterface`; D-037 to D-039), and `WebAuthnController` names the contract's ceremony header (D-040).
  - `SecretFactory`'s HKDF labels alias the auth contract's (D-007): the same bytes, so the same derived keys.
  - The hello route drops its `Argument` list (D-134).
  - `public/index.php` hands `loop()` at least one request, the contract's `positive-int`: the loop already served one when `MAX_REQUESTS` was 0 or less.
  - `config/app.yaml` states the contract's retry and breaker bounds, and what opens a circuit.
- **The reactive demo is gone** (SPK-02 no-go, D-127 to D-132): `OrderStatus`, `ReactiveDemoController`, their tests, and the kernel's broadcast buffer, SSE transport and flush listener. The deferred-task runner keeps its finish-request drain.
- **Bridge interop:** since S-A04-03 the skeleton signs and verifies with keys derived from `WAFFLE_AUTH_SECRET`, never with the secret itself, so a bridge peer that uses the raw secret (a service on the plain `waffle-commons/auth` library) no longer interoperates. Each peer must derive the same per-purpose keys, `hash_hkdf('sha256', WAFFLE_AUTH_SECRET, 32, $label)` with the labels `waffle-commons/auth/assertion/v1`, `waffle-commons/auth/jwt-hs256/v1` and `waffle-commons/auth/oauth-transaction/v1` (`waffle-commons/csrf/v1` on `APP_SECRET` for the CSRF key), or, for a legacy peer, the skeleton sets `WAFFLE_AUTH_ASSERTION_SECRET` to the raw `WAFFLE_AUTH_SECRET` behind `waffle.auth.legacy_raw_assertion_key: true`. The README's environment table no longer claims that sharing the secret is enough.
- **Breaking:** requires PHP `^8.5.14` (was `^8.5`), the security release of December 2026.
- Development dependencies: igor-php `^0.11.0`, mago `^1.61` and psalm `^6.21`. `phpunit.xml` drops `cacheResult`, the PHPUnit 12.5 default.
- `composer igor` runs `scripts/igor-pinned.sh`: igor-php 0.11.0, the release pinned there, kept in `vendor/` after its first download.
- `composer mago` runs `scripts/mago-pinned.sh`: Mago 1.61.0, the release pinned there, checked against its SHA-256 before it runs, kept in `vendor/` after its first download.
- `igor.json`: `Psr\` is back among the safe namespaces, which igor's own defaults include.
- The pre-authentication bucket counts refused credentials only (`RefusedCredentialsMiddleware`), 10 a minute per client address: an accepted credential costs nothing, and the refusal that empties the bucket stops the address for one period. `pre_auth.capacity` no longer falls back on the main bucket's; lower the 120 of an earlier `config/app.yaml`.
- Each instance has its own `/readyz` bucket: `probes.instance`, else the host name, is part of its key.
- Denial logs name the client behind the `trusted_proxies` (`ip`) and the TCP peer (`peer`), and a refused `METRICS_TOKEN` is logged and counted.
- `/waffle-metrics` and the `/readyz` report follow `waffle.telemetry.metrics.token` (`METRICS_TOKEN`) and `waffle.telemetry.metrics.allowed_ips`, empty by default: loopback is no longer allowed unless listed. The APCu metric store is exported as a collector, so `waffle_metrics_series_dropped_total` appears. `/readyz` has its own per-IP bucket (`waffle.security.rate_limit.probes.*`, always fail-open), and every limiter takes `ipv6_prefix_length` from the configuration and logs and counts its refusals.
- Every new database connection bounds its queries (`waffle.database.statement_timeout_ms`, `DB_STATEMENT_TIMEOUT_MS`, 5000 by default, `0` turns it off): `statement_timeout` under PostgreSQL, `max_execution_time` under MySQL, `max_statement_time` under MariaDB. `/readyz` answers within 2.5 s (`HealthFactory`, which replaces the kernel factory's private builder). PDO offers no MySQL read timeout: the server interrupts the query. The PostgreSQL DSN (`ConnectionPoolFactory::dsn()`) carries libpq's client-side network timeouts: TCP keepalives (`waffle.database.keepalives_idle`, `_interval`, `_count`; `DB_KEEPALIVES_*`, 5 s, 2 s, 3 by default) and `tcp_user_timeout` (`waffle.database.tcp_user_timeout_ms`, `DB_TCP_USER_TIMEOUT_MS`, 5000 by default, `0` turns it off).
- `SecureHeadersMiddleware` is the outermost middleware, so the error handler's responses (untrusted host, 401, 404, 429, 500) carry its headers too. Outside `dev` and `test`, an empty `waffle.trusted_hosts` refuses the boot. `waffle.security.cookie.secure` (true in `config/app.yaml`) forces the session cookie's `Secure` attribute. `ApiDocsMiddleware` gets `enabled: $debug`, and `BroadcastFlushListener` the kernel logger.
- The public secret placeholder of `.env.example` is now `ChangeMeInProduction-placeholder-32B` (36 bytes, `SecretFactory::PLACEHOLDER`): a project that keeps it starts in development with one key for every worker, and production refuses it for `APP_SECRET`, `WAFFLE_CSRF_SECRET` and `WAFFLE_AUTH_SECRET`. `Scripts\Setup` replaces the new placeholder. In production these secrets must pass `SecretFactory::isStrong()`: at least 64 hex or 43 base64 characters, at least 10 distinct, with no repeated 8-character sequence and no `ChangeMe`. The rule checks the shape, not the entropy: a chosen passphrase can still pass, so `Scripts\Setup` generates the secret (32 random bytes); `openssl rand -hex 32` gives one.
- **WebAuthn state lives in a store every worker shares.** `SharedCredentialRepository` replaces `InMemoryCredentialRepository`: it survives the end-of-request reset, saves a credential id once and implements `SignCountCompareAndSetInterface`. `SharedChallengeStore` replaces `CacheChallengeStore`, and `SharedRegistrationStore` keeps the enrolment options server-side. With the Redis cache adapter the store is Redis (`GETDEL`, `SET NX`, a compare-and-swap script, under `waffle.auth.webauthn.redis_prefix`), so a challenge is consumed once under concurrency; otherwise the PSR-16 cache, where a value whose delete fails is refused. `POST /webauthn/register-start` returns a `ceremony_id`, and the new `POST /webauthn/register-finish` calls `WebAuthnCeremony::completeRegistration()`; it reads the ceremony id from its own header, `X-Wfl-Webauthn-Registration` (`WebAuthnRegistrationController::HEADER`), since `X-Wfl-Webauthn-Ceremony` names a login ceremony to the authentication bridge. `WebAuthnFactory::register()` takes the configuration and a logger, which `WebAuthnAuthenticator` receives.
- The tests that need a live Redis read `REDIS_DSN` (a non-forced default in `phpunit.xml`), are skipped when it does not answer, and write only under a random `waffle:test:<random>:` prefix they delete afterwards, never under the application's prefixes. The rate limiter and the circuit breaker take that prefix from the new optional `redis_prefix` keys (`waffle.security.rate_limit.redis_prefix`, `waffle.http_client.breaker.redis_prefix`).
- The tests no longer print the application's JSON logs. Every logger comes from `App\Factory\LoggerFactory`, which writes to standard error unless `WAFFLE_LOG_STREAM` (read from the process environment) names another stream or file, and `phpunit.xml` points it at `var/log/test.log`, emptied at each run. A created project's `composer tests` printed 36 JSON log lines (about 17 KB) around PHPUnit's own output; it now prints none, and a failing test still shows its failure.
- `bin/waffle` no longer offers `container:compile` and `route:compile`: the compiled container is retired (deprecated in 0.1.0-beta8, removed in 1.0.0-RC1). Behind the `SecureContainer` the kernel boots with, it handed every service back to the runtime container, so it saved nothing, and the router never read the exported route table. A build that runs either command drops that step.
- **A database that is down no longer makes the instance unready.** `waffle.health.required` is empty, and `HealthFactory` builds the `db.pool` check with `critical: false`. Every instance shares the database, so requiring it took them all out of the load balancer at once when it restarted, the pages that never query it included. The detailed report and `/waffle-metrics` still show its state. In a project created earlier, make both changes: the check is critical unless told otherwise. To keep the old behaviour, list `db.pool` under `waffle.health.required`.

## [0.1.0-beta7] — 2026-11

**Theme: the production surface wired in — probes, graceful shutdown, rate limiting, resilient outbound calls and migrations.**

### Added
- **Create a project with Docker only.** `create-project.sh` runs `composer create-project` in the official Composer image, pinned by digest like the Dockerfile, as the calling user, so neither PHP nor Composer is needed on the host. It checks Docker, the target directory and its parent, prints the next steps, and runs on the bash 3.2 that macOS ships. Download it from the release tag (see the README); it is not copied into created projects.
- **`.gitattributes` keeps the skeleton repository's own files out of created projects:** `CHANGELOG.md`, `CONTRIBUTING.md`, `SECURITY.md` and `create-project.sh`. Composer downloads the GitHub archive, which honours `export-ignore`.
- The kernel factory registers the PSR-17 `ServerRequestFactoryInterface` (the `http` component's
  `ServerRequestFactory`). The `waffle-commons/testing` bridge builds its requests with it and the stream
  factory, without importing `http` (CARRY-04, TEST-01). A test pins the registration.
- **Orchestrator probes (OPS-01).** The kernel factory mounts `pipeline`'s `ProbeMiddleware` after `/waffle-metrics` and before tracing and `TrustedHostMiddleware`, so `/healthz` and `/readyz` answer whatever the `Host` header says and never inflate the request metrics. `/readyz` probes the relational pool (`db.pool`, required by the new `waffle.health.required` key) and, when the cache is Redis-backed, the cache; the per-probe report goes to localhost only, like `/waffle-metrics`. The data services are now built before the middleware stack so the probes can use them, and the cache probe reads the raw cache, so probes do not skew the cache hit ratio. Tests drive both endpoints through the real kernel.
- **Graceful shutdown (OPS-02).** `/readyz` turns 503 before the ports close, so the load balancer stops routing first, along one of two paths. Under Kubernetes, the pod's `preStop` hook creates the drain marker (`waffle.health.drain_marker`, `/tmp/waffle-draining`) and sleeps before SIGTERM. Without a `preStop` hook (Docker, Compose, ECS), `CADDY_SHUTDOWN_DELAY` keeps the server answering after SIGTERM while Caddy itself returns the public 503 body on `/readyz`; it defaults to `0s` (Kubernetes has already flipped) and `docker-compose.prod.yml` sets `5s`. Caddy's `grace_period` (`CADDY_GRACE_PERIOD`, 25 s) then drains the requests in flight, and `docker-compose.prod.yml` sets `stop_grace_period: 35s`, since Docker's 10-second default killed the drain. The SIGTERM path needs FrankenPHP 1.13.1 or later: 1.12.7 answered 500 to every PHP request during the delay. The monorepo's `scripts/drain-check.sh` checks both paths on a given image.
- **Rate limiting and outbound resilience (NET-01/02/03).** `RateLimitFactory` mounts `security`'s `RateLimitMiddleware` right after authentication: a token bucket in Redis per authenticated subject, otherwise per client IP resolved behind `waffle.security.rate_limit.trusted_proxies`, 120 requests per 60 s by default, letting traffic through when Redis is unavailable (`on_storage_failure: open`). `HttpClientFactory` wraps both outbound clients (`ClientInterface` and `ConcurrentClientInterface`) in `RetryingClient(CircuitBreakerClient(…))`: transfer timeouts, bounded retries of idempotent methods and a per-origin circuit breaker whose state lives in Redis (`waffle.http_client.resilience.*` and `waffle.http_client.breaker.*`, RFC-024 §5.3). The authenticated client is now `AuthenticatedSettlingClient`, so a batch sent through it stays one concurrent batch. Both read their Redis from a `redis_dsn` key fed by `REDIS_DSN`, through a phpredis pool (`RedisPoolFactory`), so the image installs the `redis` extension and `ext-redis` is required.
- **Migration lifecycle (OPS-03).** `bin/waffle` registers `make:migration`, `db:status` and `db:rollback` next to `db:migrate`; `make:migration` writes into `waffle.database.migrations_path` with the system clock. The sample `Version2026053101_CreateUsersTable` migration gains its down script (`DROP TABLE IF EXISTS users`), so `db:rollback` can revert it.
- **API documentation in development (API-01).** `waffle-commons/openapi` joins `require-dev`. `bin/waffle openapi:generate` writes the OpenAPI 3.1 document of the routes and their DTOs (`--output=public/openapi.json`, or `-`), and in debug mode only `ApiDocsFactory` mounts `ApiDocsMiddleware` just before routing: `/_docs` serves Swagger UI and `/_docs/openapi.json` the document generated from the routes. Outside debug, which production refuses, both paths fall through to the router (here the demonstration catch-all), and a `--no-dev` install has neither the command nor the route. The skeleton's own document validates against the official OpenAPI 3.1 schema (16 paths).

### Changed
- **`APP_SECRET` is the application's root secret: the CSRF signing key derives from it.** `App\Factory\SecretFactory::csrf()` returns `WAFFLE_CSRF_SECRET` when it is set, and otherwise 32 bytes of HKDF-SHA256 over `APP_SECRET` (the new `waffle.secret` key, context `waffle-commons/csrf/v1`). Every worker, and every replica that receives the same `APP_SECRET`, therefore signs with the same key: development no longer draws a different key in each worker. Production still refuses to boot without a valid key, that is with a `WAFFLE_CSRF_SECRET` shorter than 32 bytes, or with no CSRF secret and an `APP_SECRET` under 32 bytes. `WAFFLE_AUTH_SECRET` stays explicit and required, because the other services of the authentication bridge share it. Both resolvers moved from `AppKernelFactory` to `SecretFactory`, whose tests pin the derivation with a known-answer vector, checked against an independent RFC 5869 implementation.
- **`docker-compose.prod.yml` requires `APP_SECRET` and `WAFFLE_AUTH_SECRET`** (`${…:?…}`): Compose stops and names the missing secret, instead of starting a container whose kernel refuses to boot. `WAFFLE_CSRF_SECRET` is optional (`${WAFFLE_CSRF_SECRET:-}`), and `APP_SECRET` no longer defaults to the public `ChangeMeInProduction`.
- **Dev profiler headers in debug mode (DXP-01).** `ProfilerFactory` wraps the tracer in `QueryCountingTracer` and puts `ProfilerHeadersMiddleware` first in the stack, only when `$debug` is true, which `AppKernelFactory` already refuses in production: every response then carries `X-Waffle-Time`, `X-Waffle-Memory`, `X-Waffle-Queries` and `Server-Timing`. `X-Waffle-Queries` counts the queries the data layer's repositories trace; the demo controllers query a pooled connection directly, so they report 0.
- **The connection pool skips its liveness ping for 500 ms after a connection was proven alive (CARRY-01).** `ConnectionPoolFactory` passes `waffle.database.ping_freshness_ms` (`DB_PING_FRESHNESS_MS`, default 500, `0` pings on every lease) to `PDOConnectionPool`. Under load the `SELECT 1` before each lease, two round trips under PostgreSQL, all but disappears. The trade-off, documented in `config/app.yaml`: when the database drops its connections, requests can fail for up to the window. `/readyz` stays truthful, since its probe asks the leased connection itself.
- `waffle.debug`, `waffle.log.channel` and `waffle.log.stream` are gone from `config/app.yaml`: nothing read them (`public/index.php` reads `APP_DEBUG` itself, and the kernel factory builds its loggers with their channels). A Redis outage under the rate limiter is now counted in `waffle_ratelimit_storage_errors_total{mode}` on `/waffle-metrics` (the kernel factory hands the limiter its metrics registry; `RateLimitFactory::register()` gave way to `middleware()`).
- The PHPUnit configuration moved from `temp_config/app.yaml` to `tests/config/app.yaml` (`APP_CONFIG` in `tests/bootstrap.php`). It sat at the root of every generated project under a name borrowed from the framework components' runtime test directories, and looked like a leftover; it now lives next to the tests that load it, and outside the Docker build context.
- `App\Security\RouteParamSubjectResolver` reads the route params through `Constant::ATTR_PARAMS` instead of the `'_params'` literal, now that `waffle-commons/contracts` names the attribute (CARRY-06).
- The development toolchain in `require-dev` moves to mago 1.59, psalm 6.20, php-mock-phpunit 2.16 and igor-php 0.10.1, the versions the framework components use.
- **Mago checks the entry points, and `composer mago` runs `mago guard`.** `scripts/`, `public/`, `config/` and `bin/waffle` join `src/` and `tests/` in `mago.toml`. Their 32 analyzer and formatter findings are fixed, none suppressed, and two guard rules give the namespaces outside `App\` their perimeter: the global one of the entry points (`App\`, the framework, and Composer's `ClassLoader` and `InstalledVersions`) and `Scripts\` (PHP only). `Scripts\Setup` takes no Composer event any more and writes to the standard output and error, so it needs no `composer/composer`. The `db:*` commands receive the pool and the runner that `bin/waffle` builds, instead of untyped container lookups. `public/index.php` and `bin/waffle` take the project root from `dirname(__DIR__)`, which PHP has already resolved, instead of a `realpath()` that can return `false`. `config/preload.php` logs a class-map entry whose file does not declare its symbol; a production class map has none.

### Fixed
- **The documented install command works.** `composer create-project waffle-commons/skeleton my-app` failed for everyone with "Could not find package … with stability stable": every release is a beta, and Composer offers only stable ones unless a version is named. The README now names it (`waffle-commons/skeleton:0.1.0-beta7`). Its "clone the repository" fallback is gone: a clone installed every component from `dev-main`, and a Docker build of one failed to resolve.
- **A generated project can be committed and cloned.** Its `.gitignore`, inherited from the skeleton, ignored `scripts/`, so `Scripts\Setup` stayed out of git and a teammate's `composer install` failed with "Class Scripts\Setup is not autoloadable". It also ignored `composer.lock`, so no project versioned its lock. `scripts/` is no longer ignored, and `Scripts\Setup` removes the skeleton-only lock rule (a marked block) from the new project's `.gitignore`. `create-project` then runs `composer update --lock`, which only refreshes the lock's hash: Composer writes the lock before it rewrites the `self.version` constraints, so every install from a committed lock warned that it was out of date. A project generated earlier deletes the `scripts/` and `/composer.lock` lines from its own `.gitignore` and runs `composer update --lock` once.
- **The secrets a new project needs are generated, not only `APP_SECRET`.** `WAFFLE_CSRF_SECRET` and `WAFFLE_AUTH_SECRET` kept the public `ChangeMeInProduction` in a new `.env`. Production refused it, as it should, but development then drew a different random secret in each worker, so a token issued by one worker failed on another. `create-project`, and `composer install` when it creates `.env`, now replace `APP_SECRET` and `WAFFLE_AUTH_SECRET` with 32 random bytes, and leave `WAFFLE_CSRF_SECRET` empty: the CSRF key derives from `APP_SECRET` (see Changed). A project generated earlier sets its two secrets with `openssl rand -hex 32`.
- **`Scripts\Setup` follows the code standards:** `declare(strict_types=1)`, no `@` operator, and a failed copy of `.env` or write is reported instead of ignored.
- **A Redis outage no longer stops the workers.** With `waffle-commons/routing` `0.1.0-beta7`, a worker that boots or recycles (every 500 requests by default) while Redis is down discovers its routes instead of dying on `CacheBackendUnavailableException`: `/healthz` answers, and `/readyz` reports the cache as down.
- **Event listeners in `src/EventListener/` are discovered.** `waffle.paths.event_listeners` pointed at `app/EventListener`, which the skeleton does not have, and the kernel factory passed the path as is, so it depended on the worker's working directory: a listener added there was never registered. The key now reads `src/EventListener`, resolved under `APP_ROOT` like `controllers` and `services`.
- **The development stack boots out of the box.** `config/app.yaml` selects the Redis cache adapter, but the dev compose had no Redis and `.env.example` set `REDIS_DSN=null`: the router's cache threw `CacheBackendUnavailableException` and the kernel never booted, `/healthz` included. The tests hid it, because their configuration uses the array cache. The dev compose now runs a `waffle-redis` service the application waits for, and `.env.example` points `REDIS_DSN` at it. A project generated earlier fixes its own `.env` the same way.
- **The production image can run `db:migrate`.** The prod stage now copies `bin/` and `migrations/`, so a Kubernetes Job runs `php bin/waffle db:migrate` from the release image (OPS-03, RFC-014).
- **A fresh clone builds (CARRY-08).** The builder copied `composer.lock`, which the skeleton does not version, so `docker build` failed at that `COPY`; it is now optional (`composer.lock*`). A project made by `composer create-project` carries the chosen version in its composer.json and builds as is; the skeleton's own repository requires `self.version`, which Composer cannot resolve without `.git` or a lock, so building it from a fresh clone takes `--build-arg COMPOSER_ROOT_VERSION=…`.
- **The production compose boots again.** Its four tmpfs mounts (`/tmp`, `/config`, `/data`, `/app/var`) declared `mode: 1777`, which Compose reads as a decimal number, octal 3361: the non-root `waffle` user could write none of them, and once the upload root (`var/uploads`) had to be created at boot, the workers failed there and the server never started. The mounts now declare `mode: 0o1777`. A project generated earlier fixes its own `docker-compose.prod.yml` the same way.
- **Caddy no longer warns at every start that the Caddyfile is not formatted.** `docker/frankenphp/Caddyfile` is indented the way `caddy fmt` writes it (tabs, comments inside their block); the change is whitespace only, and the configuration Caddy loads is the same.
- **`bin/waffle` finds the routes from any directory.** It handed the router `waffle.paths.controllers` as written, so PHP read `src/Controller` from the working directory: run from anywhere but the project root, `route:list` answered "No routes registered", `route:compile` wrote an empty table and `security:audit` audited nothing and still passed. The path is now resolved under the project root, as the kernel factory does. The `bin/waffle list` banner shows the installed framework version instead of `0.1.0-beta0`.
- **`bin/waffle` reads the environment: `db:migrate`, `db:status` and `db:rollback` reach the database, and `cache:clear` the cache.** The CLI built its configuration without the environment registry, and `Config` has not read `getenv()` since Beta-1, so every `%env(...)%` placeholder resolved to `null`. The three migration commands the README documents failed with "Failed to establish a database connection", and `cache:clear` tried `redis://localhost:6379` instead of `REDIS_DSN`. The CLI now merges `.env` with the process environment, the process winning, as `public/index.php` does.
- **A dependency that stops answering no longer hangs a worker, `/readyz` included (RFC-023 §3.2).** The PDO pool opened its connections with no timeout: against a database that never answers, a lease (and the readiness probe that leases one) waited for minutes. `ConnectionPoolFactory` now passes `PDO::ATTR_TIMEOUT` for PostgreSQL, MySQL and MariaDB from the new `waffle.database.connect_timeout` key (`DB_CONNECT_TIMEOUT`, 2 s by default, also in `.env.example`), so the lease fails within the delay. The phpredis pool of the rate limiter and the circuit breaker reads with a 1 s timeout (`RedisPoolFactory::READ_TIMEOUT`), next to its 1 s connect timeout; `null` keeps PHP's delay for a client with longer blocking reads. Give the readiness probe `timeoutSeconds: 3` (the Kubernetes how-to does).

### Security
- **The image runs FrankenPHP 1.13.2 on PHP 8.5.12** (was 1.12.7 on PHP 8.5.11), with the base image still pinned by digest. PHP 8.5.12 fixes PHP2Shell (CVE-2026-109618 and CVE-2026-109619), two critical unauthenticated remote code executions that only the upgrade fixes. FrankenPHP 1.13.x also fixes its own advisories since 1.12.7, among them header spoofing through dot-form names (GHSA-qcrp-8483-f2f2), `putenv()` leaking across requests (GHSA-996f-w38m-f574) and, in worker mode, `error_get_last()` / `libxml_get_errors()` carrying a previous client's data into the next request (GHSA-4gfw-9v29-gp9h). It ships Caddy 2.11.7, which caps request headers at 16 KiB and drops header names that contain a dot. A project generated from an earlier skeleton gets the fix by setting the same `FRANKEN_VERSION` and `FRANKEN_DIGEST` in its `docker/Dockerfile`.
- **Composer is pinned by digest.** The dev and builder stages copied it from `composer:latest`, a tag that moves, so two builds of one commit could get different Composers. Both stages now copy `composer:2.10.3` by its digest; change the version and the digest together, as Docker resolves `tag@digest` by the digest alone.

## [0.1.0-beta6] — 2026-09

**Theme: audit remediation, and the template defects a real benchmark exposed.**

### Fixed
- **Event-listener discovery registered nothing.** `EventListenerDiscovery` built each
  candidate FQCN by concatenating the tokens that follow `namespace`, whitespace
  included — so every namespaced listener resolved as `" App\…\Listener"`, with a
  leading space, which `class_exists()` never matches. Every discovered listener was
  therefore skipped in silence: an application dropping a `#[AsEventListener]` class
  into the configured directory saw it simply never fire. The scanner now ignores
  whitespace tokens (the framework's own `Waffle\Commons\Utils\Service\ClassParser`
  already did). Found by covering the class with tests for the first time.
- `apcu_enabled()` is called behind a `function_exists()` guard. Without APCu the documented no-op fallback (`NullMetricsRegistry`) could never be reached — the kernel fatalled with `Call to undefined function apcu_enabled()` instead.
- **`composer.lock` is no longer shipped.** As the `composer create-project` target, a committed lock pinned every new application to the component SHAs frozen at release time — `create-project` at the beta6 tag would have installed beta5 framework code, without any of the audit remediations. The lock is now gitignored, so `self.version` resolves each `waffle-commons/*` package to the skeleton's own tag (matching `symfony/skeleton`).

### Fixed
- **The production image shipped no PostgreSQL or MySQL PDO driver.** The template
  configures `waffle.database.*`, provides migrations, wires a connection pool and
  exposes database-backed demo routes — none of which could work in its own image,
  which only carried `pdo_sqlite`. Surfaced by running the prod image under load
  for the first time.
- **`/greet` and `/register` answered 405 to the calls their own documentation
  described.** Both hydrate a DTO from the request body but declared no `methods`,
  so they fell back to the GET/HEAD/OPTIONS default.
- **Public demo routes returned 403 through the real pipeline.** The SEC-05
  method-level `#[PublicAccess]` migration missed `/`, `/hello/{name}`, `/greet`,
  `/crash`, `/register`, `/auth/demo-token` and `/api/me`. Controller tests never
  caught it because they invoke controllers directly and bypass the pipeline.
  `/api/me` was the subtle case: it enforces authentication itself, so the
  auth-bridge demo was unreachable with or without a valid token.
- **`/auth/demo-token` is now refused outside `dev` (404).** It mints a JWT signed
  with the production bridge secret; reachable in production it would be an
  anonymous token factory. A real application deletes the route in favour of its
  IdP.
- **A malformed `config/app.yaml` no longer boots production on defaults.** The
  `Failsafe::ENABLED` retry discards the entire configuration — trusted hosts, the
  CORS allow-list, the SecureContainer level, the CSRF and auth secrets — so a typo
  silently started a security-degraded worker. Production now refuses to start and
  says why; the developer-friendly fallback stays outside production.
- **The default database pairing could not work:** `driver: mysql` on port 3306
  with no such service in `docker-compose.yml`, and `.env.example` still pointing
  at `127.0.0.1:3306`. Now PostgreSQL end to end, with the matching
  `waffle-postgres` service.
- An unrecognised `waffle.database.driver` no longer silently builds a MySQL DSN.
- `APP_ENV=prod` with `APP_DEBUG=true` aborts the boot (FIX-01 #9), and the
  production image drops root (FIX-01 #13).

### Added
- `GET /read/demo` — a pooled read counterpart to `/write/demo`, returning
  `{found, user}` with HTTP 200 on both hit and miss. It deliberately does not
  select `email`: the route is `#[PublicAccess]`, and a reference template should
  not model returning PII from an unauthenticated endpoint.
- `App\Factory\ConnectionPoolFactory` — DSN grammar per engine and pool-size
  validation extracted from the kernel factory, with the pool ceiling driven by
  `DB_POOL_SIZE` (default 8).
- `App\Security\RouteParamSubjectResolver` — an example of the SEC-05
  object-level ABAC seam, deliberately **not** wired: handing voters the raw
  route-parameter array as the "domain subject" is a type-confusion footgun in a
  template. The opt-in is one commented line in `AppKernelFactory`.

### Documentation
- The README's routing example could not run: it used `method:` (the parameter is
  `methods`, a list), imported `Route` from the wrong namespace, and omitted
  `#[PublicAccess]` under fail-closed ABAC.

## [0.1.0-beta5] — 2026-07-08

**Theme: Beta5 demo app — passkeys, telemetry & APCu.**

### Added

- **WebAuthn / passkey demo (AXE6 / AUTH-01).** New `WebAuthnController` plus the
  application-provided, worker-resettable `InMemoryCredentialRepository` and
  `InMemoryChallengeStore`. `AppKernelFactory` wires the stateless
  `WebAuthnLibAdapter`, a `WebAuthnCeremony` (options issuance) and a
  `WebAuthnAuthenticator` (assertion verification) into the Universal Authentication
  Bridge alongside the existing JWT and HMAC-assertion schemes. New
  `waffle.security.webauthn` config block (`rp_id`, `rp_name`, `allowed_origins`).
- **Telemetry `/waffle-metrics` endpoint (AXE5 / OBS-02).** `MetricsMiddleware` exposes
  a Prometheus exposition endpoint backed by an APCu shared-memory metric store, with a
  no-op (`NullMetricsRegistry`) fallback when APCu is unavailable. Ships `MemoryCollector`,
  `GcCollector` and `PoolUtilizationCollector`, plus a `TracingMiddleware` that opens the
  root server span. A `NullTracer` + W3C no-op propagator are registered by default
  (zero overhead); the `waffle-commons/telemetry-otel` bridge is opt-in.
- **Concurrent / async / reactive demo controllers.** New `ConcurrentDemoController`
  (outbound HTTP fan-out via `ConcurrentClientInterface`), `AsyncDemoController` with a
  finish-request `LogAuditTask` (ASYNC-01 deferred task runner), and `ReactiveDemoController`
  driving the `#[Broadcast]` write-hook → SSE transport path (REACTIVE-01).
- **AOT compile commands (AXE1 / RFC-019).** `bin/waffle` registers
  `container:compile` (reflection-free `CompiledContainer`) and `route:compile`
  (serialized route trie) for the `WAFFLE_AOT=1` fast path, with reflection fallback.
- **Write demo (DBAL).** New `WriteDemoController` and `OrderStatus` DTO exercising the
  transaction-isolation write path.

### Changed

- **Security-context-aware container (AUTHZ-01).** `SecureContainer` now receives the
  request `SecurityContext` so `#[Voter]` checks see the authenticated identity. `bin/waffle`
  passes a blank `SecurityContext` for the CLI (voters do not run off the HTTP request).
- **Constructor-injected kernel (ARCH-03).** `AppKernelFactory` builds the `Kernel` via
  constructor injection (config, secure container, security, middleware stack, logger);
  the defensive `setConfiguration`/`setSecurity`/`set*` setter path is removed, with the
  event dispatcher remaining the sole boot-time setter.
- **Transaction isolation middleware (DBAL-02).** Write requests are wrapped in a single
  pinned-connection transaction (commit on success, rollback on uncaught exception); the
  relational pool is registered under `RelationalConnectionPoolInterface`.
- **Distributed-tracing propagation.** The HTTP client is constructed with the shared
  tracer + W3C propagator so outbound requests carry the active `traceparent` once the OTel
  bridge is attached; the same client is exposed as `ConcurrentClientInterface`.
- **Docker / compose.** Enabled APCu in CLI mode (`apc.enable_cli=1`) in the Dockerfile so
  the metric store is usable from console commands, and added `container_name`
  (`waffle-app-dev` / `waffle-app-prod`) to the dev and prod compose services.
- **Static-analysis profile.** `mago.toml` enables the cyclomatic-complexity metric with a
  threshold of 50.

### Dependencies

- Added `waffle-commons/async`, `waffle-commons/console`, `waffle-commons/telemetry` and
  `web-auth/webauthn-lib` (`^5.3`) to `require`; declared `../async` and `../telemetry`
  path repositories for local development.
