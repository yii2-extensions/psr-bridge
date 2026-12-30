# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.7.1 Under development

- docs: update `README.md` and add benchmark results.

## 0.7.0 December 29, 2026

- feat!: require PHP `8.4`, add `Lazy::ghost()` and `Lazy::proxy()`, simplify DI and expose `MemoryGuard::$memoryLimit` for reading.

## 0.6.2 December 26, 2026

- perf: resolve the request method without cloning the PSR-7 request and skip repeated lookups, reflection and alias restoration per request.
- refactor: simplify the persistent component check, the config guards and the worker baseline in `Application`, without behavior changes.
- feat: add `runtime\RuntimeLogoInterface`, through which a runtime provides the SVG logo that a debugger shows next to its name.

## 0.6.1 December 26, 2026

- feat: add `runtime\RuntimeInterface`, through which a debugger reads the server, mode, details and statistics of the worker.

## 0.6.0 December 23, 2026

- perf: keep `string` response bodies in an in-memory `ContentStream` and match exact `persistentComponents` IDs without `fnmatch()`.
- perf: prepare each request with fewer component lookups and config reads, cutting about 4% of the CPU time of a small request.
- feat: add `Application::$gcInterval` to space out the reference cycle collections that `clean()` forces after each request.
- feat: restore the URL parts and rules of a URL manager listed in `persistentComponents` before each request, so it can be kept safely.
- refactor!: read `Request` and `UploadedFile` only from the attached PSR-7 request, keep `fullPath`, move worker state resets to `worker` classes.
- perf: run Yii's `preInit()` in full for the first request only and restore paths, aliases and time zone on later ones.
- perf!: replace `ServerRequestCreator` with `ServerRequest::fromGlobals()`, which creates the PSR-7 request from PHP globals in one step.
- feat!: replace Yii's container in the worker with a faster one that implements PSR-11; `replaceContainer=false` keeps Yii's.
- feat: add `rbac\DbManager`, whose cache stays consistent when several workers read and change RBAC data at the same time.
- fix!: create RBAC managers again for each request, even when `persistentComponents` lists them; `rbac\DbManager` keeps the structure per worker.
- chore: update workflow actions to version `2.0.11` and remove `composer-require-checker` dependency.

## 0.5.1 December 4, 2026

- fix: return the response selected by `Yii::$app->end()` from `handle()` instead of sending it and exiting the worker, as Pjax requests do.

## 0.5.0 December 3, 2026

- docs: align `README.md` badges and Security section with the standard, add skill prompts, contracts and Codex metadata, and add Scorecard.
- fix: omit the `SameSite` cookie attribute when its value is empty instead of emitting it without a value.
- fix: release response references and finish event cleanup in `finalize()` when event cleanup or the logger flush throws.
- docs: document that finalization removes class-level `Event::on()` handlers and where to register them.
- fix: restore the application `language`, `sourceLanguage` and time zone before each request so per-request changes do not reach the next one.
- fix: remove components registered during a request before the next one, keeping config, pre-request and persistent components.
- fix: keep persistent core components such as `formatter` instead of replacing them with Yii defaults on later requests.
- fix: reset Yii's data provider, widget and Pjax static counters and the widget stack before each request.
- feat!: make `clean()` return `true` after event cleanup or the logger flush fails in `finalize()`, so runners recycle the worker.
- feat!: roll back transactions left open on persistent `db` connections in `finalize()` and run the new `resetters` callables after each request.
- feat: add `requestScopedSingletons` to register listed container singletons again from the config before each request.
- fix: empty `$_SESSION` before each request and close the `sendFile()` stream handle in `finalize()`.
- feat!: reject a `handle()` call made inside another one and finalize an unfinalized cycle as a failed emission before the next request.
- fix: restore the event handlers of the application and of persistent components in `finalize()`, removing those attached during the request.
- chore!: remove the `resetUploadedFiles` property, which request preparation no longer read.
- chore: set `Application::$version` to `0.5.0` and list every cleanup failure that makes `clean()` return `true` in the upgrade notes.
- perf: allocate the error handler memory reserve with `str_repeat()`, which removes about `2ms` from every request.
- perf!: stop tracking every triggered event and share the error handler memory reserve between requests, cutting a request cycle by about a quarter.

## 0.4.2 October 26, 2026

- fix(security): encode debug fallback server variables before rendering HTML.
- fix(security): require the CSRF header for form POST transports even when a body parameter overrides the effective HTTP method.

## 0.4.1 October 23, 2026

- docs/ci: declare bundled skill source and sync trusted skills via Composer; pin workflows to `yii2-framework/actions` v2.0.1 release commit.
- chore: standardize Composer scripts, linter configurations and testing guide with the template.
- docs: align package guides, upgrade instructions, and worker skill with published Yii documentation.

## 0.4.0 October 17, 2026

- fix(docs): warn against unsafe multipart body parser setup.
- fix: clear Yii core `uploaded-file` cache when resetting bridge uploaded-file state to prevent cross-request upload leakage in workers.
- chore: update dependencies and configuration files.
- fix(http): unregister previous error handler before reinit.
- fix(security): isolate Basic authentication credential lookup to the current PSR request in worker mode.
- fix: avoid buffering entire file responses in memory.
- fix!(security): stream PSR-7 response bodies by default in `SapiEmitter` to avoid memory exhaustion.
- fix(security): bound Yii file response bodies to the declared byte range via `RangeStream` wrapper, streaming lazily without buffering in memory or disk-backed temporary storage.
- docs: standardize PHPDoc across the project and add missing documentation.
- fix(security): prevent `RangeStream` bypass via `detach()` and metadata `uri` exposure.
- fix(security): always reset uploaded-file state during request preparation to preserve worker request isolation, even when `resetUploadedFiles` is set to `false`.
- fix(security): open the session before `bootstrap()` so worker bootstrap components observe the current request session, and finalize the session via `try`/`finally` to prevent lock leaks when bootstrap throws.
- fix(security): ignore scalar request-parser results so scalar JSON bodies no longer break PSR-7 request handling.
- fix(docs): harden file upload and `YII_DEBUG` examples against path traversal and incorrect boolean parsing of string environment values.
- fix(docs): keep CSRF and cookie validation enabled in the basic configuration example to avoid insecure copypaste deployments.
- fix(docs): align `README.md` RoadRunner `YII_DEBUG` example with `docs/examples.md`.
- fix(security): clear cached query params when replacing the PSR-7 request to prevent cross-request leakage in reused `Request` instances.
- refactor: consolidate package metadata in `composer.json` (`authors`) and `LICENSE`; drop redundant per-file `@copyright`/`@license` headers.
- fix(security): hide exception details in `FORMAT_RAW` error responses when `YII_DEBUG` is disabled to prevent stack trace and file path disclosure.
- fix(security): treat falsy non-boolean `YII_DEBUG` values (e.g. `0`) as debug-disabled in `ErrorHandler` to avoid leaking the debug exception page.
- fix(security): bound `ErrorHandler::clearOutput()` buffer loop to prevent worker hangs when an output buffer cannot be removed.
- fix(security): reject safe-method (`GET`/`HEAD`/`OPTIONS`) `X-Http-Method-Override` overrides and normalize to uppercase to prevent CSRF method-downgrade.
- fix(security): skip stream access for failed uploads in `UploadedFileCreator` and `Request::getUploadedFiles()` to prevent unauthenticated request DoS.
- fix(http): finalize the Yii `after-send` lifecycle and worker cleanup in new `Application::finalize()`, called after the runtime emits the response.
- docs: document the two-step worker request lifecycle contract (`handle()`, emit, `finalize()`) in `Application`, `examples.md`, and `README.md`.
- fix(ci): reduce linter workflow to `contents: read` and stop passing a write-capable token to the reusable super-linter workflow.
- docs: update Yii version badge in `README.md` to use dynamic versioning.
- ci: migrate GitHub workflows to pinned `yii2-framework/actions` reusable workflows with repository-specific quality and security exceptions.
- ci: rename workflow from `linter` to `quality` for clarity.
- chore: update configuration files and improve coding standards for better maintainability.
- chore: add php-core-extensions to `composer-require-checker.json` for improved dependency management.
- docs: remove PHPStan prefixes from parameter, return, variable, and property annotations across source and tests.
- test: update error handler test assertions for PHPStan `2.0` compatibility.
- fix(security): sync PHP session IDs from request cookies to isolate workers and apply cookies before lazy session opening.
- build(deps)!: require Yii `2.0.55+` (`2.0`), retain Yii `22.0`; add setup/worker guides, session migration checks (#288), PHPDoc, and AI-agent skill.
- fix: harden worker sessions, HTTP requests, errors and downloads; streamline docs, skill resolution, and package hygiene.
- fix(docs): use `^0.4` in installation instructions and remove temporary unreleased-version warnings.

## 0.3.0 February 28, 2026

- feat: preserve configured worker singletons and persistent components (`db`, `cache`) across requests while keeping request-scoped components reinitialized per request in `Application`.
- refactor: simplify `Application` class by removing the unused container property and related methods; add `bootstrapContainer()` for container configuration and update documentation accordingly.
- refactor: simplify conditionals and remove redundant comments in `Application` for improved readability.
- test: remove redundant comments in `ApplicationConfigTest` and `ApplicationCoreTest` for improved clarity and maintainability.
- test: update unit tests for `Application` to enhance clarity and coverage; add `ApplicationReinitializationTest` for reinitialization behavior validation and update related documentation.
- fix: bootstrap the DI container during `Application` construction, remove per-request container bootstrap, and avoid masking initialization failures behind missing `errorHandler` secondary exceptions.

## 0.2.1 February 21, 2026

- docs: update the installation command to require version `0.2` of psr-bridge in `README.md` and `docs/installation.md`.
- refactor: remove automatic `statelessAppStartTime` header injection from `Request::setPsr7Request()` so runtime-specific workers can set it explicitly.

## 0.2.0 February 20, 2026

- refactor: change classes from `final` to non-`final` in `ErrorHandler`, `Request`, `Response`, `StatelessApplication`, and `UploadedFile` for improved extensibility.
- refactor: remove the worker mode property from `Request` and update related tests for consistency.
- refactor: rename `reset()` to `prepareForRequest()` in `StatelessApplication` and update the request handling call for clarity.
- refactor: extract `resetUploadedFilesState()` in `StatelessApplication` as a protected request-preparation hook.
- refactor: extract `reinitializeApplication()` in `StatelessApplication` as a protected request-preparation hook.
- refactor: extract `resetRequestState()` in `StatelessApplication` as a protected request-preparation hook.
- test: rename `ApplicationRestTest` to `ApplicationHookTest` to reflect its focus on lifecycle hooks.
- refactor: extract `prepareErrorHandler()` in `StatelessApplication` as a protected request-preparation hook.
- refactor: extract `attachPsrRequest()` in `StatelessApplication` as a protected request-preparation hook.
- refactor: extract `syncCookieValidationState()` in `StatelessApplication` as a protected request-preparation hook.
- refactor: extract `openSessionFromRequestCookies()` in `StatelessApplication` as a protected request-preparation hook.
- refactor: extract `finalizeSessionState()` in `StatelessApplication` as a protected request-preparation hook.
- refactor: align lifecycle initialization by calling `parent::init()` and remove the manual `bootstrap()` call from `prepareForRequest()` in `StatelessApplication`.
- fix: resolve the script URL from PSR-7 server params in `Request::getScriptUrl()`, returning `SCRIPT_NAME` when available and an empty `string` in script-less worker mode when the adapter is set, for compatibility with PSR-7 request handling.
- fix: restore worker bootstrap timing by keeping `init()` lightweight and invoking `bootstrap()` in `prepareForRequest()` after PSR-7 request attachment in `StatelessApplication`.
- refactor!: rename `yii2\extensions\psrbridge\http\StatelessApplication` to `yii2\extensions\psrbridge\http\Application` and update all framework, docs, and tests references.
- refactor: simplify the `PAGE_NOT_FOUND` message in `Message` by removing `in Application.`.
- docs: standardize PHPUnit PHPDoc headers across `tests/support`, `tests/adapter`, `tests/http`, and `tests/provider`.
- docs: standardize PHPUnit PHPDoc headers across `src`.
- feat: add configurable lifecycle flags in `Application` (`useSession`, `resetUploadedFiles`, `syncCookieValidation`) with hook coverage tests and update documentation for worker lifecycle configuration.
- test: fix mutation-focused test coverage for the single `parseRequest()` invocation on missing routes.

## 0.1.5 January 28, 2026

- docs: update examples in `testing.md` for running Composer scripts with arguments.
- docs: update command syntax in `testing.md` to remove the redundant `run` prefix for Composer scripts.
- docs: update command syntax in `development.md` and `testing.md` for clarity and consistency.
- chore: remove the redundant ignore rule in `actionlint.yml` and update the Rector command in `composer.json` to drop the unnecessary `src` argument.

## 0.1.4 January 25, 2026

- chore: add `php-forge/coding-standard` to development dependencies for code quality checks and add support for `PHP 8.5`.
- chore: remove `FUNDING.yml`, update `.styleci.yml` and `README.md`, and add a development guide in `docs/development.md`.
- chore: update `php-forge/support` from `^0.2` to `^0.3`.

## 0.1.3 December 12, 2025

- fix: improve `ServerRequestAdapter` to handle body parsing and request adaptation logic, and update related tests.

## 0.1.2 December 11, 2025

- ci: update action versions to use `yii2-framework` for consistency.
- refactor: clean up test imports for consistency and add support files.
- docs: add copyright and license information to `MockerExtension` and refactor `tests/support/bootstrap.php`.
- chore: update `.editorconfig` and `.gitignore` for improved consistency and clarity.
- chore: update `symplify/easy-coding-standard` from `^12.5` to `^13.0`.
- test: add a test for memory usage at the `90%` threshold in `ApplicationMemoryTest`.
- fix: properly bridge PSR-7 `ServerRequestInterface` and Yii `Request`, including request body parsing.
- chore: add the memory limit option to the `mutation-static` command in `composer.json` for improved mutation testing.
- refactor: standardize error messages in `setPsr7Request()` and introduce comprehensive integration tests using `StatelessApplication`.
- docs: update `README.md` and `docs/configuration.md` to include automatic body parsing setup and parser configuration.
- chore: add the missing GitHub agents directory to the `.gitignore` ignore list.

## 0.1.1 October 6, 2025

- ci: add the `phpunit-dev` job to `build.yml` for enhanced testing capabilities.
- ci: add permissions to workflow files for enhanced access control.
- test: remove redundant cookie collection tests in `CookiesPsr7Test` for clarity.
- test: remove redundant cookie tests from `ResponseAdapterTest` for clarity.
- test: remove redundant remote IP and server port from `ServerParamsPsr7Test` for clarity.
- ci: consolidate `paths-ignore` configuration across workflow files for consistency, and add logos for badges in `README.md`.
- test: remove redundant test cases from `ServerRequestAdapterTest` for clarity.
- docs: correct a grammatical error in the docblock for `createErrorResponse()` in `ErrorHandler`.
- docs: update PHPDocs in tests for consistency and clarity.
- docs: add the mutation testing badge to `README.md` for enhanced visibility.

## 0.1.0 September 26, 2025

- feat: initial release.
