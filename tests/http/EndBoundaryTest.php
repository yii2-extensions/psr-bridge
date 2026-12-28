<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http;

use HttpSoft\Message\ServerRequest;
use PHPUnit\Framework\Attributes\{Group, PreserveGlobalState, RunTestsInSeparateProcesses, TestWith};
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use WeakReference;
use Yii;
use yii\base\{ExitException, InvalidArgumentException};
use yii\log\Logger;
use yii\web\{Cookie, NotFoundHttpException, View};
use yii2\extensions\psrbridge\emitter\SapiEmitter;
use yii2\extensions\psrbridge\exception\Message;
use yii2\extensions\psrbridge\http\{Application, Response};
use yii2\extensions\psrbridge\tests\support\stub\MockerFunctions;
use yii2\extensions\psrbridge\tests\support\TestCase;

use function array_column;
use function array_filter;
use function gc_collect_cycles;
use function headers_sent;
use function implode;
use function ob_get_level;
use function ob_start;
use function yii2\extensions\psrbridge\tests\support\scenario\{application, cookies, decode, request, sessionName};

require_once __DIR__.'/../support/WorkerScenarios.php';

/**
 * Exercises {@see Application::end()} at the worker boundary, in fresh processes because Pjax closes every output
 * buffer.
 */
#[Group('http')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EndBoundaryTest extends TestCase
{
    public function testEndInActionReturnsTheResponseComponent(): void
    {
        $this->expectOutputString('');

        $afterRequest = 0;

        $app = application(
            static function (): array {
                $response = Yii::$app->response;

                $response->data = ['ended' => true];

                $response->setStatusCode(202);
                $response->headers->set('X-Before-End', 'kept');
                $response->cookies->add(new Cookie(['name' => 'before-end', 'value' => 'kept']));

                Yii::$app->end();

                return ['ended' => false];
            },
            [
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            202,
            $psr->getStatusCode(),
            'Status code must come from the response component.',
        );
        self::assertSame(
            ['ended' => true],
            decode((string) $psr->getBody()),
            'Code after the call must not run.',
        );
        self::assertSame(
            'kept',
            $psr->getHeaderLine('X-Before-End'),
            'Header set before the call must be kept.',
        );
        self::assertArrayHasKey(
            'before-end',
            cookies($psr),
            'Cookie added before the call must be kept.',
        );
        self::assertSame(
            1,
            $afterRequest,
            'After-request must fire once.',
        );
        self::assertSame(
            [],
            self::loggedErrors(),
            'A normal end must not be logged as an error.',
        );

        $app->finalize();

        self::assertTrue(
            $app->response->isSent,
            'Finalization must complete the send lifecycle.',
        );
        self::assertFalse(
            $app->clean(),
            'Worker must stay reusable.',
        );
    }

    public function testEndInAfterRequestHandlerAfterTheActionThrowsExitExceptionReturnsTheResponseComponent(): void
    {
        $afterRequest = 0;

        $app = application(
            static function (): never {
                Yii::$app->response->data = ['stage' => 'thrown'];

                throw new ExitException();
            },
            [
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;

                    Yii::$app->end();
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            200,
            $psr->getStatusCode(),
            'Exception must not be rendered as an error.',
        );
        self::assertSame(
            ['stage' => 'thrown'],
            decode((string) $psr->getBody()),
            'Response component must carry the action data.',
        );
        self::assertSame(
            1,
            $afterRequest,
            'After-request must fire once.',
        );
        self::assertSame(
            [],
            self::loggedErrors(),
            'A normal end must not be logged as an error.',
        );

        $app->finalize();

        self::assertFalse(
            $app->clean(),
            'Worker must stay reusable.',
        );
    }

    public function testEndInAfterRequestHandlerAfterTheErrorActionThrowsExitExceptionReturnsTheResponseComponent(): void
    {
        $afterRequest = 0;

        $app = application(
            static function (): string {
                if (Yii::$app->errorHandler->exception === null) {
                    throw new NotFoundHttpException('missing');
                }

                Yii::$app->response->data = 'error-fragment';

                throw new ExitException();
            },
            [
                'components' => [
                    'errorHandler' => ['errorAction' => 'probe/index'],
                    'response' => ['format' => Response::FORMAT_HTML],
                ],
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;

                    Yii::$app->end();
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            404,
            $psr->getStatusCode(),
            'Status code must come from the rendered exception.',
        );
        self::assertSame(
            'error-fragment',
            (string) $psr->getBody(),
            'Body must come from the error action before the exception.',
        );
        self::assertSame(
            1,
            $afterRequest,
            'After-request must fire once.',
        );

        $app->finalize();
    }

    public function testEndInAfterRequestHandlerDoesNotTriggerItAgain(): void
    {
        $afterRequest = 0;

        $app = application(
            static fn(): array => ['stage' => 'action'],
            [
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;

                    Yii::$app->end();
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            ['stage' => 'action'],
            decode((string) $psr->getBody()),
            'Response component must carry the action result.',
        );
        self::assertSame(
            1,
            $afterRequest,
            'After-request must fire once.',
        );

        $app->finalize();
    }

    public function testEndInAfterRequestHandlerFiringAgainAfterItsOwnErrorReturnsTheRenderedError(): void
    {
        $afterRequest = 0;

        $app = application(
            static fn(): array => ['stage' => 'action'],
            [
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;

                    if ($afterRequest === 1) {
                        throw new NotFoundHttpException('missing');
                    }

                    Yii::$app->end();
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            404,
            $psr->getStatusCode(),
            'Status code must come from the rendered exception.',
        );
        self::assertSame(
            'missing',
            decode((string) $psr->getBody())['message'] ?? null,
            'Body must be the rendered exception.',
        );
        self::assertSame(
            2,
            $afterRequest,
            'Error handling must fire after-request once more, and only once.',
        );

        $app->finalize();
    }

    public function testEndInAfterRequestHandlerOfAnErrorRequestReturnsTheRenderedError(): void
    {
        $afterRequest = 0;

        $app = application(
            static function (): array {
                if (Yii::$app->request->getHeaders()->has('X-Fail')) {
                    throw new NotFoundHttpException('missing');
                }

                return ['stage' => 'action'];
            },
            [
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;

                    Yii::$app->end();
                },
            ],
        );

        $psr = $app->handle(request()->withHeader('X-Fail', '1'));

        self::assertSame(
            404,
            $psr->getStatusCode(),
            'Status code must come from the rendered exception.',
        );
        self::assertSame(
            'missing',
            decode((string) $psr->getBody())['message'] ?? null,
            'Body must be the rendered exception.',
        );
        self::assertSame(
            1,
            $afterRequest,
            'After-request must fire once.',
        );

        $app->finalize();

        self::assertFalse(
            $app->clean(),
            'Worker must stay reusable.',
        );
        self::assertSame(
            ['stage' => 'action'],
            decode((string) $app->handle(request())->getBody()),
            'Next request must be handled normally.',
        );
        self::assertSame(
            2,
            $afterRequest,
            'After-request must fire once per request.',
        );

        $app->finalize();
    }

    #[TestWith(['bootstrap'])]
    #[TestWith(['beforeRequest'])]
    public function testEndInAfterRequestHandlerOfARequestFailingBeforeTheActionFiresItOnce(string $stage): void
    {
        $actions = 0;
        $afterRequest = 0;

        $fail = static function (): never {
            throw new NotFoundHttpException('missing');
        };

        $app = application(
            static function () use (&$actions): array {
                $actions++;

                return ['stage' => 'action'];
            },
            [
                ...($stage === 'bootstrap' ? ['bootstrap' => [$fail]] : ['on beforeRequest' => $fail]),
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;

                    Yii::$app->end();
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            404,
            $psr->getStatusCode(),
            'Status code must come from the rendered exception.',
        );
        self::assertSame(
            0,
            $actions,
            'Action must not run.',
        );
        self::assertSame(
            1,
            $afterRequest,
            'After-request must fire once.',
        );

        $app->finalize();
    }

    public function testEndInAfterSendHandlerSkipsTheRemainingHandlers(): void
    {
        $later = 0;
        $emitted = null;

        $app = application(
            static function () use (&$later, &$emitted): array {
                $response = Yii::$app->response;
                $emitted = $response;

                $response->on(
                    Response::EVENT_AFTER_SEND,
                    static function (): void {
                        Yii::$app->end();
                    },
                );
                $response->on(
                    Response::EVENT_AFTER_SEND,
                    static function () use (&$later): void {
                        $later++;
                    },
                );

                return ['stage' => 'action'];
            },
        );

        $app->handle(request());

        $app->finalize();

        self::assertSame(
            0,
            $later,
            'Handlers after the call must be skipped.',
        );
        self::assertInstanceOf(
            Response::class,
            $emitted,
            'Action must have captured the response.',
        );
        self::assertTrue(
            $emitted->isSent,
            'Emitted response must be marked as sent.',
        );
        self::assertFalse(
            $app->clean(),
            'Worker must stay reusable.',
        );
        self::assertSame(
            ['stage' => 'action'],
            decode((string) $app->handle(request())->getBody()),
            'Next request must be handled normally.',
        );

        $app->finalize();
    }

    public function testEndInBeforeRequestHandlerSkipsTheAction(): void
    {
        $actions = 0;
        $afterRequest = 0;

        $app = application(
            static function () use (&$actions): array {
                $actions++;

                return ['stage' => 'action'];
            },
            [
                'on beforeRequest' => static function (): void {
                    Yii::$app->response->data = ['stage' => 'before-request'];

                    Yii::$app->end();
                },
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            ['stage' => 'before-request'],
            decode((string) $psr->getBody()),
            'Response component must carry the handler data.',
        );
        self::assertSame(
            0,
            $actions,
            'Action must not run.',
        );
        self::assertSame(
            1,
            $afterRequest,
            'After-request must fire once.',
        );

        $app->finalize();
    }

    public function testEndInBootstrapReturnsTheResponseWithoutRequestEvents(): void
    {
        $actions = 0;
        $events = [];

        $app = application(
            static function () use (&$actions): array {
                $actions++;

                return ['stage' => 'action'];
            },
            [
                'bootstrap' => [
                    static function (Application $app): void {
                        $app->response->data = ['stage' => 'bootstrap'];

                        $app->end();
                    },
                ],
                'on beforeRequest' => static function () use (&$events): void {
                    $events[] = 'before';
                },
                'on afterRequest' => static function () use (&$events): void {
                    $events[] = 'after';
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            ['stage' => 'bootstrap'],
            decode((string) $psr->getBody()),
            'Response component must carry the bootstrap data.',
        );
        self::assertSame(
            0,
            $actions,
            'Action must not run.',
        );
        self::assertSame(
            [],
            $events,
            'Request events must not fire, as in Yii.',
        );

        $app->finalize();
    }

    public function testEndInErrorActionReturnsTheResponseItSelected(): void
    {
        $afterRequest = 0;

        $app = application(
            static function (): string {
                if (Yii::$app->errorHandler->exception === null) {
                    throw new NotFoundHttpException('missing');
                }

                Yii::$app->response->data = 'error-fragment';

                Yii::$app->end();

                return 'error-page';
            },
            [
                'components' => [
                    'errorHandler' => ['errorAction' => 'probe/index'],
                    'response' => ['format' => Response::FORMAT_HTML],
                ],
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            404,
            $psr->getStatusCode(),
            'Status code must come from the rendered exception.',
        );
        self::assertSame(
            'error-fragment',
            (string) $psr->getBody(),
            'Body must come from the error action before the call.',
        );
        self::assertSame(
            1,
            $afterRequest,
            'After-request must fire once.',
        );
        self::assertSame(
            ['yii\web\HttpException:404'],
            array_column(self::loggedErrors(), 2),
            'Only the original exception must be logged.',
        );

        $app->finalize();
    }

    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([255])]
    public function testEndKeepsTheResponseStatusCodeForAnyExitStatus(int $status): void
    {
        $app = application(
            static function () use ($status): array {
                Yii::$app->response->data = ['status' => $status];
                Yii::$app->response->setStatusCode(409);

                Yii::$app->end($status);

                return [];
            },
        );

        $psr = $app->handle(request());

        self::assertSame(
            409,
            $psr->getStatusCode(),
            'Exit status must not replace the response status code.',
        );
        self::assertSame(
            ['status' => $status],
            decode((string) $psr->getBody()),
            'Response component must carry the action data.',
        );

        $app->finalize();

        self::assertFalse(
            $app->clean(),
            'Worker must stay reusable.',
        );
    }

    public function testEndRejectsAResponseTheBridgeCannotConvert(): void
    {
        $afterRequest = 0;

        $app = application(
            static function (): array {
                Yii::$app->end(0, new \yii\web\Response());

                return [];
            },
            [
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;
                },
            ],
        );

        $psr = $app->handle(request());

        $error = decode((string) $psr->getBody());

        self::assertSame(
            500,
            $psr->getStatusCode(),
            'Rejected response must be rendered as an error.',
        );
        self::assertSame(
            InvalidArgumentException::class,
            $error['type'] ?? null,
            'Error type must name the rejection.',
        );
        self::assertSame(
            Message::END_RESPONSE_INVALID->getMessage(Response::class, \yii\web\Response::class),
            $error['message'] ?? null,
            'Error message must name both response classes.',
        );
        self::assertSame(
            1,
            $afterRequest,
            'After-request must fire once.',
        );

        $app->finalize();
    }

    public function testEndWithResponseInAfterRequestHandlerAfterTheActionThrowsExitExceptionReturnsThatResponse(): void
    {
        $app = application(
            static function (): never {
                Yii::$app->response->data = ['stage' => 'thrown'];

                throw new ExitException();
            },
            [
                'on afterRequest' => static function (): void {
                    $response = new Response(['format' => Response::FORMAT_JSON, 'data' => ['stage' => 'selected']]);

                    $response->setStatusCode(409);

                    Yii::$app->end(0, $response);
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            409,
            $psr->getStatusCode(),
            'Status code must come from the response the handler selected.',
        );
        self::assertSame(
            ['stage' => 'selected'],
            decode((string) $psr->getBody()),
            'Body must come from the response the handler selected.',
        );

        $app->finalize();
    }

    public function testEndWithResponseInAfterRequestHandlerOfAnErrorRequestReturnsThatResponse(): void
    {
        $afterRequest = 0;

        $app = application(
            static function (): never {
                throw new NotFoundHttpException('missing');
            },
            [
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;

                    Yii::$app->end(
                        3,
                        new Response(
                            [
                                'data' => ['source' => 'argument'],
                                'format' => Response::FORMAT_JSON,
                                'statusCode' => 409,
                            ],
                        ),
                    );
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            409,
            $psr->getStatusCode(),
            'Status code must come from the argument.',
        );
        self::assertSame(
            ['source' => 'argument'],
            decode((string) $psr->getBody()),
            'Argument must replace the rendered exception, as on a successful request.',
        );
        self::assertSame(
            1,
            $afterRequest,
            'After-request must fire once.',
        );

        $app->finalize();
    }

    public function testEndWithResponseReturnsThatResponse(): void
    {
        $this->expectOutputString('');

        $app = application(
            static function (): array {
                Yii::$app->session->open();

                Yii::$app->response->data = ['source' => 'component'];

                Yii::$app->end(
                    0,
                    new Response(
                        [
                            'data' => ['source' => 'argument'],
                            'format' => Response::FORMAT_JSON,
                            'statusCode' => 201,
                        ],
                    ),
                );

                return ['source' => 'action'];
            },
        );

        $psr = $app->handle(request());

        self::assertSame(
            201,
            $psr->getStatusCode(),
            'Status code must come from the argument.',
        );
        self::assertSame(
            ['source' => 'argument'],
            decode((string) $psr->getBody()),
            'Body must come from the argument.',
        );
        self::assertArrayHasKey(
            sessionName(),
            cookies($psr),
            'Session cookie must follow the selected response.',
        );

        $app->finalize();
    }

    public function testExitExceptionThrownByActionEndsTheRequest(): void
    {
        $afterRequest = 0;

        $app = application(
            static function (): never {
                Yii::$app->response->data = ['stage' => 'thrown'];

                throw new ExitException(2);
            },
            [
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            200,
            $psr->getStatusCode(),
            'Exception must not be rendered as an error.',
        );
        self::assertSame(
            ['stage' => 'thrown'],
            decode((string) $psr->getBody()),
            'Response component must carry the action data.',
        );
        self::assertSame(
            1,
            $afterRequest,
            'After-request must fire once.',
        );
        self::assertSame(
            [],
            self::loggedErrors(),
            'A normal end must not be logged as an error.',
        );

        $app->finalize();
    }

    public function testExitExceptionThrownByAfterRequestHandlerOfAnErrorRequestKeepsTheRenderedError(): void
    {
        $afterRequest = 0;

        $app = application(
            static function (): Response {
                if (Yii::$app->errorHandler->exception === null) {
                    throw new NotFoundHttpException('missing');
                }

                return new Response(['data' => 'error-page', 'statusCode' => 404]);
            },
            [
                'components' => [
                    'errorHandler' => ['errorAction' => 'probe/index'],
                    'response' => ['format' => Response::FORMAT_HTML],
                ],
                'on afterRequest' => static function () use (&$afterRequest): never {
                    $afterRequest++;

                    throw new ExitException();
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            404,
            $psr->getStatusCode(),
            'Status code must come from the rendered error page.',
        );
        self::assertSame(
            'error-page',
            (string) $psr->getBody(),
            'Response rendered by the error action must be kept, as in Yii.',
        );
        self::assertSame(
            1,
            $afterRequest,
            'After-request must fire once.',
        );

        $app->finalize();
    }

    public function testExitExceptionThrownByAfterRequestHandlerReturnsTheActionResponse(): void
    {
        $app = application(
            static fn(): Response => new Response(
                [
                    'data' => ['source' => 'action'],
                    'format' => Response::FORMAT_JSON,
                ],
            ),
            [
                'on afterRequest' => static function (): never {
                    throw new ExitException();
                },
            ],
        );

        $psr = $app->handle(request());

        self::assertSame(
            ['source' => 'action'],
            decode((string) $psr->getBody()),
            'Response returned by the action must be kept, as in Yii.',
        );

        $app->finalize();
    }

    public function testPjaxRequestReturnsTheFragmentWithoutWritingOutput(): void
    {
        $this->expectOutputString('');

        $app = self::pjaxApplication();

        [$psr, $closedLevel] = self::handleClosingBuffers($app, self::pjaxRequest());

        self::assertSame(
            0,
            $closedLevel,
            'Pjax must close every output buffer.',
        );
        self::assertFalse(
            headers_sent(),
            'Nothing must reach the real output.',
        );
        self::assertSame(
            200,
            $psr->getStatusCode(),
            "Pjax must answer with status '200'.",
        );
        self::assertSame(
            '/probe/index',
            $psr->getHeaderLine('X-Pjax-Url'),
            'Pjax URL header must name the request URL.',
        );
        self::assertSame(
            'kept',
            $psr->getHeaderLine('X-Before-Render'),
            'Header set before rendering must be kept.',
        );
        self::assertArrayHasKey(
            'before-render',
            cookies($psr),
            'Cookie added before rendering must be kept.',
        );

        $body = (string) $psr->getBody();

        self::assertStringContainsString(
            '<title>Pjax title</title>',
            $body,
            'Fragment must carry the page title.',
        );
        self::assertStringContainsString(
            '<p>inside-pjax</p>',
            $body,
            'Fragment must carry the widget content.',
        );
        self::assertStringNotContainsString(
            'outside-before',
            $body,
            'Content rendered before the widget must be discarded.',
        );
        self::assertStringNotContainsString(
            'outside-after',
            $body,
            'Content after the widget must not render.',
        );
        self::assertStringNotContainsString(
            'data-layout',
            $body,
            'Layout must not render.',
        );

        $app->finalize();

        self::assertFalse(
            $app->clean(),
            'Worker must stay reusable.',
        );
    }

    public function testPjaxResponseIsEmittedThroughSapiEmitterBeforeANormalRequest(): void
    {
        $app = self::pjaxApplication();

        [$psr] = self::handleClosingBuffers($app, self::pjaxRequest());

        $emitted = false;

        try {
            new SapiEmitter()->emit($psr);

            $emitted = true;
        } finally {
            $app->finalize($emitted);
        }

        self::assertSame(
            200,
            MockerFunctions::http_response_code(),
            "Emitted status code must be '200'.",
        );
        self::assertSame(
            ['X-Pjax-Url: /probe/index'],
            MockerFunctions::getHeader('X-Pjax-Url'),
            'Pjax URL header must be emitted.',
        );
        self::assertStringContainsString(
            'before-render=',
            implode("\n", MockerFunctions::getHeader('Set-Cookie')),
            'Cookie added before rendering must be emitted.',
        );
        self::assertFalse(
            $app->clean(),
            'Worker must stay reusable.',
        );

        $page = (string) $app->handle(request())->getBody();

        $app->finalize();

        foreach (['data-layout', 'outside-before', 'inside-pjax', 'outside-after', 'data-pjax-container'] as $part) {
            self::assertStringContainsString(
                $part,
                $page,
                "Next page must render '{$part}'.",
            );
        }

        $this->expectOutputString((string) $psr->getBody());
    }

    public function testRequestAfterEndStartsClean(): void
    {
        $afterRequest = 0;
        $leaked = 0;
        $selected = null;

        $app = application(
            static function () use (&$leaked, &$selected): array {
                if (Yii::$app->request->getHeaders()->has('X-End')) {
                    Yii::$app->on(
                        Application::EVENT_BEFORE_REQUEST,
                        static function () use (&$leaked): void {
                            $leaked++;
                        },
                    );

                    $response = new Response(
                        [
                            'data' => ['request' => 'ended'],
                            'format' => Response::FORMAT_JSON,
                        ],
                    );

                    $selected = WeakReference::create($response);

                    Yii::$app->end(0, $response);
                }

                return ['request' => 'next'];
            },
            [
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;
                },
            ],
        );

        $ended = $app->handle(request()->withHeader('X-End', '1'));

        self::assertSame(
            ['request' => 'ended'],
            decode((string) $ended->getBody()),
            'First request must return the selected response.',
        );

        $app->finalize();

        unset($ended);

        gc_collect_cycles();

        self::assertInstanceOf(
            WeakReference::class,
            $selected,
            'Precondition: the action must select a response.',
        );
        self::assertNull(
            $selected->get(),
            'Selected response must be released after finalization.',
        );
        self::assertFalse(
            $app->clean(),
            'Worker must stay reusable.',
        );

        $next = $app->handle(request());

        self::assertSame(
            ['request' => 'next'],
            decode((string) $next->getBody()),
            'Next request must return its own response.',
        );
        self::assertSame(
            0,
            $leaked,
            'Handler attached by the ended request must be removed.',
        );
        self::assertSame(
            2,
            $afterRequest,
            'After-request must fire once per request.',
        );

        $app->finalize();
    }

    public function testThrowExitExceptionWhenEndIsCalledWhileTheResponseIsConverted(): void
    {
        $afterRequest = 0;

        $app = application(
            static function (): array {
                if (Yii::$app->request->getHeaders()->has('X-End-On-Send')) {
                    Yii::$app->response->on(
                        Response::EVENT_BEFORE_SEND,
                        static function (): void {
                            Yii::$app->end();
                        },
                    );
                }

                return ['stage' => 'action'];
            },
            [
                'on afterRequest' => static function () use (&$afterRequest): void {
                    $afterRequest++;
                },
            ],
        );

        $thrown = null;

        try {
            $app->handle(request()->withHeader('X-End-On-Send', '1'));
        } catch (ExitException $e) {
            $thrown = $e;
        } finally {
            $app->finalize(false);
        }

        self::assertInstanceOf(
            ExitException::class,
            $thrown,
            'Interrupted conversion must propagate the exception.',
        );
        self::assertSame(
            0,
            $thrown->statusCode,
            "Default exit status must be '0'.",
        );
        self::assertSame(
            1,
            $afterRequest,
            'After-request must fire once.',
        );
        self::assertSame(
            [],
            self::loggedErrors(),
            'A normal end must not be logged as an error.',
        );
        self::assertFalse(
            $app->clean(),
            'Worker must stay reusable.',
        );
        self::assertSame(
            ['stage' => 'action'],
            decode((string) $app->handle(request())->getBody()),
            'Next request must be handled normally.',
        );

        $app->finalize();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSessionIni(['session.use_cookies' => '0']);
    }

    protected function tearDown(): void
    {
        if (Yii::$app !== null && Yii::$app->has('errorHandler', true)) {
            Yii::$app->errorHandler->unregister();
        }

        parent::tearDown();
    }

    /**
     * Handles a request that may close the output buffers of the test process and opens them again afterwards.
     *
     * @param Application<\yii\web\IdentityInterface> $app     Application handling the request.
     * @param ServerRequest                           $request Request to handle.
     *
     * @return array{ResponseInterface, int} Response, and the buffer level the request left.
     */
    private static function handleClosingBuffers(Application $app, ServerRequest $request): array
    {
        $level = ob_get_level();

        try {
            $psr = $app->handle($request);

            return [$psr, ob_get_level()];
        } finally {
            while (ob_get_level() < $level) {
                ob_start();
            }
        }
    }

    /**
     * Returns the messages logged with the error level and not yet flushed.
     *
     * @return array<array-key, array<mixed>>
     */
    private static function loggedErrors(): array
    {
        return array_filter(
            Yii::getLogger()->messages,
            static fn(array $message): bool => $message[1] === Logger::LEVEL_ERROR,
        );
    }

    /**
     * Creates an application whose action renders the Pjax fixture view within its layout.
     *
     * @return Application<\yii\web\IdentityInterface>
     */
    private static function pjaxApplication(): Application
    {
        return application(
            static function (): string {
                $response = Yii::$app->response;

                $response->format = Response::FORMAT_HTML;

                $response->headers->set('X-Before-Render', 'kept');
                $response->cookies->add(new Cookie(['name' => 'before-render', 'value' => 'kept']));

                $controller = Yii::$app->controller ?? throw new RuntimeException(
                    'Missing fixture controller.',
                );

                $view = $controller->getView();

                if (!$view instanceof View) {
                    throw new RuntimeException(
                        'Missing fixture web view.',
                    );
                }

                $view->title = 'Pjax title';
                $controller->layout = '@probe-views/layout';

                return $controller->render('@probe-views/pjax');
            },
            [
                'aliases' => ['@probe-views' => __DIR__.'/../support/scenario/views'],
                'components' => ['assetManager' => ['bundles' => false]],
            ],
        );
    }

    private static function pjaxRequest(): ServerRequest
    {
        return request()
            ->withHeader('X-Pjax', 'true')
            ->withHeader('X-Pjax-Container', '#pjax-list');
    }
}
