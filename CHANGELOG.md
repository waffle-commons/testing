# Changelog — waffle-commons/testing

All notable changes to this component are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Released in lockstep with the Waffle Commons umbrella tag.

## [Unreleased]

### Security
- S-B1-02 (MEDIUM, queue).
- S-B1-07 (LOW, queue).
- S-B1-08 (LOW, queue).
- S-A03-04 (LOW, testing).
- Second audit, S-A03-01 (MEDIUM, skeleton).

### Added
- `Exception\InvalidQueueNameException`, a `QueueExceptionInterface` that is also an `InvalidArgumentException`: what `InMemoryQueue` throws for a queue name no driver accepts (D-120, D-124).

### Changed
- `InvalidJsonException`, `MissingServiceException` and `UnexpectedRequestException` implement the contracts' `WaffleExceptionInterface`, like every other exception of the framework.
- `InMemoryQueue::acknowledge()` and `release()` return whether they settled the delivery: a receipt no longer in flight returns false and changes nothing, instead of throwing `UnknownDeliveryException`, which now means an envelope without a receipt (D-117, D-118).
- `InMemoryFailedMessageStore::list()` returns nothing for a limit below 1 (D-116).
- `KernelClient` and `WaffleTestCase::createClient()` declare what the frozen `KernelInterface` throws from `configure()`, `handle()` and `reset()`.
- `InMemoryQueue` refuses a queue name outside the contracts' `QUEUE_NAME_PATTERN`, as the Redis Streams driver does, so a test cannot pass with a name production rejects.
- **Breaking:** requires PHP `^8.5.14` (was `^8.5`), the security release of December 2026.
- CI: TruffleHog v3.100.1 (pinned with its `version:` input), igor-php 0.11.0 (pinned for every step of the igor job), Composer 2.11.2 and the Codecov CLI v11.3.2, each a fixed release.
- Development dependencies: PHPUnit 12.5.45, psalm 6.21.4, igor-php `^0.11.0` and mago `^1.61`. `phpunit.xml` drops `cacheResult`, the PHPUnit 12.5 default.
- `composer igor` runs `scripts/igor-pinned.sh`: igor-php 0.11.0, the release pinned there, kept in `vendor/` after its first download.
- `composer mago` runs `scripts/mago-pinned.sh`: Mago 1.61.0, the release pinned there, checked against its SHA-256 before it runs, kept in `vendor/` after its first download.
- `igor.json`: `Psr\` is back among the safe namespaces, which igor's own defaults include.
- M-app-08: `KernelClient::createRequest()` delegates to an internal `ServerRequestBuilder` that derives the request headers and the CGI server parameters from one header set, so a built request carries `Content-Length` as production does and a test's `Content-Length` wins in both.
- `KernelClient` leaves a posted JSON body past the production factory's default limits (1 MiB, 64 levels) unparsed, and sets the `waffle.body_error` attribute for it and for malformed JSON, as production does.

## [0.1.0-beta7] — 2026-11

**Theme: first release — the in-process kernel testing bridge and its test doubles (TEST-01).**

### Added
- Initial scaffold from `waffle-commons/component-template`: CI pipeline (Mago, Igor, PHPUnit,
  TruffleHog, SBOM, Psalm taint analysis), Dependabot, Mago zero-baseline configuration.
- **Kernel testing bridge (`[TEST-01]`):**
  - `Kernel\KernelClient` — sends requests through an application kernel in-process. `boot()` gives the
    test one chance to swap doubles into the container between `boot()` and `configure()`, before it
    locks (`[CARRY-04]`). Every request runs the worker's sequence — handle, terminate, reset — even when
    the kernel throws. Requests are built with the container's PSR-17 factories and carry what the
    production `GlobalsFactory` derives (server parameters, query, cookies, and a parsed body for `POST`
    forms and JSON only, as in production). `request()`, `jsonRequest()`, `createRequest()`, `send()`.
  - `Kernel\TestResponse` — the response with its body read once: `status()`, `header()`, `json()`.
  - `PHPUnit\WaffleTestCase` — the PHPUnit base class: abstract `createKernel()`, `createClient()` (a
    fresh kernel per client), `assertStatus()`, `assertHeader()`, `assertJsonBody()`.
- **Test doubles:**
  - `Clock\FrozenClock` — a PSR-20 clock that stands still until `set()` or `advance()` moves it.
  - `Http\ReplayClient` — a PSR-18 and `ConcurrentClientInterface` double that replays queued answers
    (responses or simulated network failures) per method and URI and records every request; an
    unplanned request throws `Exception\UnexpectedRequestException`. `Http\SettledPromise` backs its
    concurrent path.
  - `Queue\InMemoryQueue` — a dispatcher and consumer held in memory (`[QUEUE-01]` contracts): it records
    every dispatched envelope, serves deliveries by the injected clock without blocking, settles them, and
    `reclaim()` plays the recovery after a worker crash.
  - `Queue\InMemoryFailedMessageStore` — the dead-letter store in memory.
  - `Mailer\MailerSpy` — records every `Email` instead of sending it (`[QUEUE-03]` contract).
  - `RateLimit\InMemoryLimiterStateStorage` — the `[NET-01]` limiter store in memory: the Redis store's
    token-bucket arithmetic on the injected clock, so a test drives refills with a frozen clock. Correct for
    one process only, which is why it is a test double and not a production store.
- Exceptions: `MissingServiceException`, `UnexpectedRequestException`, `SimulatedNetworkException`
  (a PSR-18 network exception), `InvalidJsonException`, `UnknownDeliveryException` (a queue exception).

### Changed
- `phpunit/phpunit` ^12.5 moved to `require` (`[CARRY-04]`); the `mago guard` perimeter permits
  `PHPUnit\**` in `Waffle\Commons\Testing\PHPUnit` only, and the igor `#[WorkerSafe]` attribute.
  `psr/clock`, `psr/http-client`, `psr/http-factory` and `psr/http-message` are direct dependencies;
  `nyholm/psr7` is a development dependency for the component's own tests.
