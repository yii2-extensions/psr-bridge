<!-- markdownlint-disable MD041 -->
<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://www.yiiframework.com/image/design/logo/yii3_full_for_dark.svg">
        <source media="(prefers-color-scheme: light)" srcset="https://www.yiiframework.com/image/design/logo/yii3_full_for_light.svg">
        <img src="https://www.yiiframework.com/image/design/logo/yii3_full_for_dark.svg" alt="Yii Framework" width="80%">
    </picture>
    <h1 align="center">PSR bridge</h1>
    <br>
</p>
<!-- markdownlint-enable MD041 -->

<p align="center">
    <a href="https://github.com/yii2-extensions/psr-bridge/actions/workflows/build.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/psr-bridge/build.yml?style=for-the-badge&label=PHPUnit&logo=github" alt="PHPUnit">
    </a>
    <a href="https://codecov.io/github/yii2-extensions/psr-bridge" target="_blank">
        <img src="https://img.shields.io/codecov/c/github/yii2-extensions/psr-bridge.svg?style=for-the-badge&logo=codecov&logoColor=white&label=Coverage" alt="Coverage">
    </a>
    <a href="https://dashboard.stryker-mutator.io/reports/github.com/yii2-extensions/psr-bridge/main" target="_blank">
        <img src="https://img.shields.io/endpoint?style=for-the-badge&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fyii2-extensions%2Fpsr-bridge%2Fmain" alt="Mutation Testing">
    </a>
    <a href="https://github.com/yii2-extensions/psr-bridge/actions/workflows/static.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/psr-bridge/static.yml?style=for-the-badge&label=PHPStan&logo=github" alt="PHPStan">
    </a>
</p>

<p align="center">
    <strong>Transform your Yii2 applications into high-performance, PSR-compliant powerhouses</strong><br>
    <em>Supporting traditional SAPI, RoadRunner, FrankenPHP, and worker-based architectures</em>
</p>

Run a Yii application with PSR-7 requests and responses, including long-running workers. The bridge provides a PSR-15
request handler, Yii request/response adapters, upload conversion, and a streaming SAPI emitter.

## Available deployment options

### High-Performance Worker Mode

Long-running PHP workers for higher throughput and lower latency.

[![FrankenPHP](https://img.shields.io/badge/FrankenPHP-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://github.com/yii2-extensions/franken-php)
[![RoadRunner](https://img.shields.io/badge/RoadRunner-%23FF6B35.svg?style=for-the-badge&logo=data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iMjQiIGhlaWdodD0iMjQiIHZpZXdCb3g9IjAgMCAyNCAyNCIgZmlsbD0ibm9uZSIgeG1sbnM9Imh0dHA6Ly93d3cudzMub3JnLzIwMDAvc3ZnIj4KPHBhdGggZD0iTTEyIDJMMjIgMTJMMTIgMjJMMiAxMkwxMiAyWiIgZmlsbD0iI0ZGRkZGRiIvPgo8cGF0aCBkPSJNOCAyTDE2IDEwTDggMThaIiBmaWxsPSIjRkY2QjM1Ii8+CjxwYXRoIGQ9Ik0xNiA2TDIwIDEwTDE2IDE0WiIgZmlsbD0iI0ZGNkIzNSIvPgo8L3N2Zz4K&logoColor=white)](https://github.com/yii2-extensions/road-runner)

## Features

<picture>
    <source media="(min-width: 768px)" srcset="https://raw.githubusercontent.com/yii2-extensions/psr-bridge/main/docs/svgs/features.svg">
    <img src="https://raw.githubusercontent.com/yii2-extensions/psr-bridge/main/docs/svgs/features-mobile.svg" alt="Feature Overview" style="width: 100%;">
</picture>

### Installation

Requires the `filter` and `mbstring` PHP extensions. Install a PSR-7/PSR-17 implementation alongside the bridge; the
example uses HttpSoft:

```bash
composer require yii2-extensions/psr-bridge:^0.7 httpsoft/http-message
```

See [installation](https://github.com/yii2-extensions/psr-bridge/blob/main/docs/installation.md).

### Quick start

On PHP `8.4` or later, use this entry script in place of `Application::run()` under PHP-FPM or another classic SAPI. The
example assumes `web/index.php`, Composer dependencies, and the application's `config/web.php` with its routes and
secret `request.cookieValidationKey` already configured.

```php
<?php

declare(strict_types=1);

use HttpSoft\Message\{ResponseFactory, StreamFactory, UploadedFileFactory};
use Psr\Http\Message\{ResponseFactoryInterface, StreamFactoryInterface};
use yii2\extensions\psrbridge\creator\ServerRequest;
use yii2\extensions\psrbridge\emitter\SapiEmitter;
use yii2\extensions\psrbridge\http\Application;

ini_set('session.use_cookies', '0');

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/yiisoft/yii2/Yii.php';

$config = require dirname(__DIR__) . '/config/web.php';

$config['container']['definitions'][ResponseFactoryInterface::class] = ResponseFactory::class;
$config['container']['definitions'][StreamFactoryInterface::class] = StreamFactory::class;

$app = new Application($config);

$request = ServerRequest::fromGlobals(new StreamFactory(), new UploadedFileFactory());

$response = $app->handle($request);

$emitted = false;

try {
    new SapiEmitter()->emit($response, $request->getMethod() !== 'HEAD');

    $emitted = true;
} finally {
    $app->finalize($emitted);
}
```

`Application` supplies the bridge request, response, and error handler by default. The bridge request reads only the
PSR-7 request that `handle()` attaches, never PHP globals; under PHP-FPM, `ServerRequest::fromGlobals()` creates it. For
a worker, create the application once and repeat `handle()`, runtime emission, `finalize()`, then `clean()` for each
request, and stop the worker when `clean()` returns `true`. Keep file streams open until emission completes. A PSR-15
host must arrange these extra finalization steps.

### Dependency injection (DI) container

`http\Application` installs `yii2\extensions\psrbridge\di\Container` in `Yii::$container` by default. It accepts Yii
definitions and implements `Psr\Container\ContainerInterface`. Yii's `has()` reports only registered IDs, even when
`get()` can build an unregistered class. Register each ID a PSR-11 consumer uses.

Use `container.definitions` for a fresh instance per lookup or `container.singletons` for a shared instance. Ordinary
class definitions still build the service during lookup.

The following example uses `di\Lazy`, added in `0.7.0`.

A shop shows its return window on every product page. Only customers who expand the full policy need its translated
text. Put this class on the application's Composer autoload path.

```php
namespace app\shop;

use Psr\Http\Message\StreamInterface;

final readonly class ReturnPolicy
{
    public function __construct(public string $language, public StreamInterface $text) {}
}
```

Save the translations in `config/returns-en.txt` and `config/returns-es.txt`. Add these definitions to `config/web.php`
before returning `$config`. The quick start registers HttpSoft's PSR-17 stream factory.

```php
use app\shop\ReturnPolicy;
use HttpSoft\Message\Stream;
use Psr\Http\Message\{StreamFactoryInterface, StreamInterface};
use yii\di\Container as YiiContainer;
use yii2\extensions\psrbridge\di\Lazy;

$config['container']['definitions']['shop.returns.text'] = Lazy::proxy(
    Stream::class,
    static function (YiiContainer $di, array $params): StreamInterface {
        $file = $params['language'] === 'es' ? 'returns-es.txt' : 'returns-en.txt';

        return $di
            ->get(StreamFactoryInterface::class)
            ->createStreamFromFile(__DIR__ . '/' . $file);
    },
);

$config['container']['definitions'][ReturnPolicy::class] = Lazy::ghost(
    ReturnPolicy::class,
    static function (YiiContainer $di): array {
        $language = Yii::$app->request->getPreferredLanguage(['en', 'es']);

        return [
            $language,
            $di->get(
                'shop.returns.text',
                ['language' => $language],
            ),
        ];
    },
);
```

Add this action to `ShopController`. The **ghost** definition lets Yii inject a `ReturnPolicy` whose constructor runs on
that same object. The **proxy** lets the PSR-17 factory create the stream.

```php
public function actionReturns(\app\shop\ReturnPolicy $policy, string $view = 'summary'): \yii\web\Response
{
    $data = ['days' => 30];

    if ($view === 'language' || $view === 'full') {
        $data['language'] = $policy->language;
    }

    if ($view === 'full') {
        $data['text'] = $policy->text->getContents();
        $policy->text->close();
    }

    return $this->asJson($data);
}
```

The default `shop/returns` response is `{"days":30}`. The ghost stays uninitialized. `?view=language` initializes the
same policy object and leaves the stream proxy unopened. `?view=full` opens the file and reads the translation. Each
lookup gets a fresh stream. See
[when to use a ghost or a proxy](https://github.com/yii2-extensions/psr-bridge/blob/main/docs/configuration.md#lazy-services)
for identity and worker scope. The
[DI container benchmarks](https://github.com/yii2-extensions/psr-bridge/blob/main/docs/testing.md#di-container-benchmarks)
cover service resolution and PSR-7 response conversion on both Yii development lines.

### Worker lifecycle defaults

The bridge opens no session by itself: the session starts when the application first uses it, and session IDs are
isolated on every request. Keep request-scoped components out of `persistentComponents`.

Two things are easy to forget in a worker, and both show one visitor what belongs to another or to an earlier state:

- A container singleton that received the request, the user or the response keeps the ones of the request that first
  resolved it. List its ID in
  [`requestScopedSingletons`](https://github.com/yii2-extensions/psr-bridge/blob/main/docs/configuration.md#worker-state).
- With `yii\rbac\DbManager` and a cache, workers that read and change roles at the same time can keep granting a removed
  role. Use
  [`rbac\DbManager`](https://github.com/yii2-extensions/psr-bridge/blob/main/docs/configuration.md#rbac-with-several-workers)
  from the bridge.

### Smart Body Parsing

See the configuration guide before changing lifecycle settings or handling JSON bodies created from SAPI globals.

## Benchmark

Version `0.7.0` against `0.6.2`, on the same inputs. Both ran on one Ryzen 5 5600X with PHP `8.6.0`, OPcache enabled and
JIT disabled. Time is the PHPBench mode of ten iterations; instructions are counted by Tally under Valgrind and do not
depend on the load of the machine.

| Workload                                      | `0.6.2` (µs) | `0.7.0` (µs) |   Time | Instructions |
| --------------------------------------------- | -----------: | -----------: | -----: | -----------: |
| 16 order responses converted to PSR-7         |           54 |           53 |  -3.2% |        -2.4% |
| 32 web controllers built                      |           34 |           34 |  -0.8% |        -0.1% |
| 32 response adapters autowired                |           62 |           60 |  -3.2% |        -3.7% |
| 64 cookies built with configuration overrides |           29 |           29 |  -0.3% |        +0.1% |
| 128 PSR-17 stream factories built             |           42 |           37 | -13.1% |       -11.1% |
| 1,024 shared services read                    |           57 |           58 |  +1.6% |        +0.0% |
| 32 factory calls with a shared service        |           24 |           24 |  +1.3% |        +0.4% |
| 16 containers built with their definitions    |           44 |           42 |  -3.3% |        -0.0% |

Each row is one batch of calls to the DI container of the bridge with the same output in both versions. None of the 28
cases executes more than 0.4% more instructions than `0.6.2`. The suite does not measure a whole request. See the
[methodology and results](https://github.com/yii2-extensions/psr-bridge/blob/main/docs/benchmark.md) for all 28 cases,
14 of which run Yii's own container as a control, and what the numbers do not show.

## Documentation

Practical guides and complete examples for PSR-7 integration and the worker lifecycle.

- 📚 [Installation and Runtime Choices](https://github.com/yii2-extensions/psr-bridge/blob/main/docs/installation.md)
- ⚙️
  [Configuration and Request Isolation](https://github.com/yii2-extensions/psr-bridge/blob/main/docs/configuration.md)
- 💡
  [Worker Lifecycle, JSON, Uploads, Directory Uploads, Downloads, and Worker Tips](https://github.com/yii2-extensions/psr-bridge/blob/main/docs/examples.md)
- 🔄 [Upgrade Guide](UPGRADE.md) and
  [Migration Checks](https://github.com/yii2-extensions/psr-bridge/blob/main/docs/migration.md)
- 🧪 [Testing Guide](https://github.com/yii2-extensions/psr-bridge/blob/main/docs/testing.md)
- 📊 [Benchmark](https://github.com/yii2-extensions/psr-bridge/blob/main/docs/benchmark.md)

The guides and the [API reference](https://yii2-framework.github.io/docs/extensions/psr-bridge/reference/) generated
from the PHPDoc in `src/` are published at <https://yii2-framework.github.io/docs/extensions/psr-bridge/>.

## AI assistance

AI agents: read the [documentation index](https://yii2-framework.github.io/docs/llms.txt) and fetch the Markdown version
of a page by appending `index.md` to its URL. The
[AI agents guide](https://yii2-framework.github.io/docs/project/ai-agents/) covers skill installation, client setup and
verification.

- 🤖 [`yii2-psr-bridge-worker` skill](https://github.com/yii2-extensions/psr-bridge/blob/main/docs/agents.md): PSR-7
  request binding, session, cookie and upload isolation in long-running workers, streaming responses, and the
  `handle()`, emission and `finalize()` lifecycle.
- 🧭 [`yii2-framework` skill](https://yii2-framework.github.io/docs/guide/skills/yii2-framework/): Yii `22.0`
  application conventions.

The hosted documentation covers Yii `22.0`. If it does not match the installed revision or is unavailable, use the
[repository guides](#documentation), the [skill source](skills/yii2-psr-bridge-worker/SKILL.md), the source PHPDoc and
the [changelog](CHANGELOG.md).

## Package information

[![PHP](https://img.shields.io/badge/%3E%3D8.4-777BB4.svg?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/releases/8.4/en.php)
[![Yii 2.0.56+](https://img.shields.io/badge/%3E%3D2.0.56-0073AA.svg?style=for-the-badge&logo=yii&logoColor=white)](https://github.com/yiisoft/yii2/releases/tag/2.0.56)
[![Yii 22.0.x](https://img.shields.io/badge/22.0.x-0073AA.svg?style=for-the-badge&logo=yii&logoColor=white)](https://github.com/yiisoft/yii2/tree/22.0)
[![Latest Stable Version](https://img.shields.io/packagist/v/yii2-extensions/psr-bridge.svg?style=for-the-badge&logo=packagist&logoColor=white&label=Stable)](https://packagist.org/packages/yii2-extensions/psr-bridge)
[![Total Downloads](https://img.shields.io/packagist/dt/yii2-extensions/psr-bridge.svg?style=for-the-badge&logo=composer&logoColor=white&label=Downloads)](https://packagist.org/packages/yii2-extensions/psr-bridge)

## Project status

[![PHPStan Level Max](https://img.shields.io/badge/PHPStan-Level%20Max-4F5D95.svg?style=for-the-badge&logo=github&logoColor=white)](https://github.com/yii2-extensions/psr-bridge/actions/workflows/static.yml)
[![Quality](https://img.shields.io/github/actions/workflow/status/yii2-extensions/psr-bridge/quality.yml?style=for-the-badge&label=Quality&logo=github)](https://github.com/yii2-extensions/psr-bridge/actions/workflows/quality.yml)
[![StyleCI](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fgithub.styleci.io%2Frepos%2F1019044094%2Fshield%3Fbranch%3Dmain&query=%2F%2F*%5Blocal-name%28%29%3D%27text%27%5D%5B2%5D&label=StyleCI&style=for-the-badge&logo=github&logoColor=white&color=4F5D95)](https://github.styleci.io/repos/1019044094?branch=main)

## Security

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/yii2-extensions/psr-bridge/badge?style=for-the-badge)](https://scorecard.dev/viewer/?uri=github.com/yii2-extensions/psr-bridge)
[![Zizmor](https://img.shields.io/github/actions/workflow/status/yii2-extensions/psr-bridge/security.yml?style=for-the-badge&label=Zizmor&logo=github)](https://github.com/yii2-extensions/psr-bridge/actions/workflows/security.yml)

## Built with AI

[![Built with Claude Code](https://img.shields.io/badge/Built%20with-Claude%20Code-D97757.svg?style=for-the-badge&logo=claude&logoColor=white)](https://claude.com/claude-code)
[![Built with Codex](https://img.shields.io/badge/Built%20with-Codex-10A37F.svg?style=for-the-badge&logo=openaigym&logoColor=white)](https://openai.com/codex)
[![Reviewed by CodeRabbit](https://img.shields.io/badge/Reviewed%20by-CodeRabbit-FF570A.svg?style=for-the-badge&logo=coderabbit&logoColor=white)](https://www.coderabbit.ai)

## Our social networks

[![Follow on X](https://img.shields.io/badge/-Follow%20on%20X-1DA1F2.svg?style=for-the-badge&logo=x&logoColor=white&labelColor=000000)](https://x.com/Terabytesoftw)
[![Follow on Facebook](https://img.shields.io/badge/-Follow%20on%20Facebook-1877F2.svg?style=for-the-badge&logo=facebook&logoColor=white&labelColor=000000)](https://www.facebook.com/wilmer.arambula.9)
[![Join our Subreddit](https://img.shields.io/badge/-Join%20our%20Subreddit-FF4500.svg?style=for-the-badge&logo=reddit&logoColor=white&labelColor=000000)](https://www.reddit.com/r/Yii2/)
[![Join on Telegram](https://img.shields.io/badge/-Join%20on%20Telegram-26A5E4.svg?style=for-the-badge&logo=telegram&logoColor=white&labelColor=000000)](https://t.me/yii_framework_in_english)

## Credits

Inspired by [`charlesportwoodii/yii2-psr7-bridge`](https://github.com/charlesportwoodii/yii2-psr7-bridge) by Charles R.
Portwood II, the bridge this package started from.

## License

[![License](https://img.shields.io/badge/License-BSD--3--Clause-brightgreen.svg?style=for-the-badge&logo=opensourceinitiative&logoColor=white&labelColor=555555)](LICENSE)
