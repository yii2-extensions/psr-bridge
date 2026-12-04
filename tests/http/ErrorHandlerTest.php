<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http;

use PHPForge\Support\ReflectionHelper;
use PHPUnit\Framework\Attributes\{Group, RequiresPhpExtension};
use ReflectionException;
use RuntimeException;
use Throwable;
use Yii;
use yii\base\{Exception, ExitException, UserException};
use yii\web\HttpException;
use yii2\extensions\psrbridge\http\{ErrorHandler, Response};
use yii2\extensions\psrbridge\tests\support\TestCase;

use function count;
use function ob_get_level;
use function ob_start;
use function str_repeat;

/**
 * Unit tests for {@see ErrorHandler} exception-handling behavior.
 */
#[Group('http')]
final class ErrorHandlerTest extends TestCase
{
    #[RequiresPhpExtension('runkit7')]
    public function testClearOutputCleansAllBuffersInNonTestEnvironment(): void
    {
        $initialLevel = ob_get_level();

        try {
            @runkit_constant_redefine('YII_ENV_TEST', false);

            $errorHandler = new ErrorHandler();

            ob_start();
            ob_start();
            ob_start();

            $levelBeforeClear = ob_get_level();

            self::assertGreaterThan(
                $initialLevel,
                $levelBeforeClear,
                'Should have multiple output buffer levels before clearing.',
            );

            $errorHandler->clearOutput();

            $levelAfterClear = ob_get_level();

            self::assertSame(
                0,
                $levelAfterClear,
                "In non-test environment, 'clearOutput()' should clean all buffers to level '0', not level '1'.",
            );
        } finally {
            // Restore PHPUnit buffering even when a mutation leaves extra buffers open.
            while (ob_get_level() > $initialLevel) {
                ob_end_clean();
            }
            while (ob_get_level() < $initialLevel) {
                ob_start();
            }

            @runkit_constant_redefine('YII_ENV_TEST', true);
        }
    }

    public function testCreateErrorResponseClearsExistingResponseData(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        $response = new Response(['charset' => 'UTF-8']);

        $response->data = 'Pre-existing data that should be cleared';

        $response->setStatusCode(201);
        $response
            ->getHeaders()
            ->set('X-Another-Header', 'another-value');
        $response
            ->getHeaders()
            ->set('X-Custom-Header', 'custom-value');
        $errorHandler->setResponse($response);

        $response = $errorHandler->handleException(new Exception('Test exception for response clearing'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Should set status code to '500' after clearing existing response.",
        );
        self::assertNotSame(
            'Pre-existing data that should be cleared',
            $response->data,
            "Response data should not be 'Pre-existing data that should be cleared' when reusing existing response "
            . 'for error handling.',
        );
        self::assertSame(
            'another-value',
            $response->getHeaders()->get('X-Another-Header'),
            'Error rendering must preserve headers established by the current request.',
        );
        self::assertSame(
            'custom-value',
            $response->getHeaders()->get('X-Custom-Header'),
            'Custom response headers must survive error rendering.',
        );
    }

    public function testHandleExceptionCallsClearOutputWhenEnabled(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = true;

        ob_start();
        echo 'This output should be cleared';
        ob_start();
        echo 'This nested output should also be cleared';

        $levelBeforeHandling = ob_get_level();

        self::assertGreaterThan(
            0,
            $levelBeforeHandling,
            'Should have output buffers before handling exception.',
        );

        $exception = new Exception('Test exception for clearOutput verification');

        $response = $errorHandler->handleException($exception);

        $levelAfterHandling = ob_get_level();

        self::assertLessThan(
            $levelBeforeHandling,
            $levelAfterHandling,
            "Output buffers should be cleared when 'discardExistingOutput' is 'true'.",
        );
        self::assertSame(
            500,
            $response->getStatusCode(),
            'Should set correct status code after clearing output.',
        );
    }

    /**
     * @throws ReflectionException if the property does not exist or is inaccessible.
     */
    public function testHandleExceptionCallsUnregister(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        $errorHandler->register();

        $registered = set_error_handler(static fn(): bool => false) === [$errorHandler, 'handleError'];

        restore_error_handler();

        self::assertTrue(
            $registered,
            'Should be registered before handling exception.',
        );

        $exception = new Exception('Test exception for unregister verification');

        $response = $errorHandler->handleException($exception);

        $registeredAfter = set_error_handler(static fn(): bool => false) === [$errorHandler, 'handleError'];

        restore_error_handler();

        self::assertFalse(
            $registeredAfter,
            'Should be unregistered after handling exception.',
        );
        self::assertSame(
            500,
            $response->getStatusCode(),
            'Should set correct status code after unregistering.',
        );
    }

    public function testHandleExceptionResetsState(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        $exception = new Exception('Test exception');

        $response = $errorHandler->handleException($exception);

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Should set correct status code after 'handlingException()'.",
        );
    }

    public function testHandleExceptionReturnsDefaultResponseForExitExceptionWithoutResponse(): void
    {
        $errorHandler = new ErrorHandler(['defaultResponseConfig' => ['charset' => 'ISO-8859-1']]);

        $response = $errorHandler->handleException(new ExitException());

        self::assertSame(
            'ISO-8859-1',
            $response->charset,
            'Default response configuration must apply.',
        );
        self::assertSame(
            200,
            $response->getStatusCode(),
            'Normal end must not set an error status code.',
        );
        self::assertNull(
            $response->data,
            'Normal end must not render content.',
        );
    }

    public function testHandleExceptionReturnsResponseUnchangedForExitException(): void
    {
        $response = new Response(['charset' => 'UTF-8']);

        $response->data = 'kept';

        $response->setStatusCode(202);

        $errorHandler = new ErrorHandler();

        $errorHandler->setResponse($response);
        $errorHandler->register();

        $logger = Yii::getLogger();

        $messages = count($logger->messages);

        try {
            $result = $errorHandler->handleException(new ExitException(1));

            $registered = ReflectionHelper::inaccessibleProperty($errorHandler, 'registered');
        } finally {
            $errorHandler->unregister();
        }

        self::assertSame(
            $response,
            $result,
            'Configured response must be returned.',
        );
        self::assertSame(
            'kept',
            $result->data,
            'Response data must stay unchanged.',
        );
        self::assertSame(
            202,
            $result->getStatusCode(),
            'Status code must stay unchanged.',
        );
        self::assertCount(
            $messages,
            $logger->messages,
            'Normal end must not be logged.',
        );
        self::assertTrue(
            $registered,
            'Handler must stay registered.',
        );
    }

    public function testHandleExceptionWithComplexMessage(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        $exception = new Exception('Complex exception with special chars: <>&"\'');

        $response = $errorHandler->handleException($exception);

        self::assertSame(
            500,
            $response->getStatusCode(),
            'Should set correct status code for complex exception.',
        );
        self::assertIsString(
            $response->data,
            'Should set Response data as string for complex exception.',
        );
    }

    public function testHandleExceptionWithEmptyMessage(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        $exception = new Exception('');

        $response = $errorHandler->handleException($exception);

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Should set status code to '500' for 'Exception' with empty message.",
        );
        self::assertNotNull(
            $response->data,
            "Should set Response data even for 'Exception' with empty message.",
        );
    }

    public function testHandleExceptionWithGenericException(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        $exception = new Exception('Generic test exception');

        $response = $errorHandler->handleException($exception);

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Should set status code to '500' for generic exception.",
        );
        self::assertNotEmpty(
            $response->data,
            'Should set Response data with exception information.',
        );
    }

    public function testHandleExceptionWithLongMessage(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        $longMessage = str_repeat('This is a very long error message. ', 100);

        $exception = new Exception($longMessage);

        $response = $errorHandler->handleException($exception);

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Should set correct status code for 'Exception' with long message.",
        );
        self::assertNotEmpty(
            $response->data,
            "Should set Response data for 'Exception' with long message.",
        );
    }

    public function testHandleExceptionWithMultipleDifferentExceptions(): void
    {
        $exceptions = [
            new Exception('First exception'),
            new RuntimeException('Second exception'),
            new HttpException(400, 'Bad request'),
            new UserException('User error'),
        ];

        foreach ($exceptions as $index => $exception) {
            $errorHandler = new ErrorHandler();

            $errorHandler->discardExistingOutput = false;

            $response = $errorHandler->handleException($exception);

            if ($exception instanceof HttpException) {
                self::assertSame(
                    $exception->statusCode,
                    $response->getStatusCode(),
                    "Should preserve HTTP status code for 'HttpException' {$index}.",
                );
            } else {
                self::assertSame(
                    500,
                    $response->getStatusCode(),
                    "Should set status code to '500' for non 'HTTPException' {$index}.",
                );
            }
            self::assertNotEmpty(
                $response->data,
                "Should set Response data for exceptions {$index}.",
            );
        }
    }

    public function testHandleExceptionWithNestedExceptions(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        $innerException = new RuntimeException('Inner exception');
        $outerException = new Exception('Outer exception', 0, $innerException);

        $response = $errorHandler->handleException($outerException);

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Should set status code to '500' for nested exceptions.",
        );
        self::assertNotEmpty(
            $response->data,
            'Should set Response data for nested exceptions.',
        );
    }

    public function testHandleExceptionWithRuntimeException(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        $exception = new RuntimeException('Runtime test exception');

        $response = $errorHandler->handleException($exception);

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Should set status code to '500' for RuntimeException.",
        );
        self::assertNotEmpty(
            $response->data,
            'Should set Response data for runtime exception.',
        );
    }

    public function testHandleExceptionWithSpecialCharactersInTrace(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        try {
            throw new Exception('Test with <script>alert("xss")</script>');
        } catch (Throwable $exception) {
            $response = $errorHandler->handleException($exception);

            self::assertSame(
                500,
                $response->getStatusCode(),
                "Should set correct status code for 'Exception' with special trace.",
            );
            self::assertIsString(
                $response->data,
                "Should set Response data as string for 'Exception' with special trace.",
            );
        }
    }

    public function testHandleExceptionWithUserException(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        $exception = new UserException('User-friendly error message');

        $response = $errorHandler->handleException($exception);

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Should set status code to '500' for 'UserException'.",
        );
        self::assertNotEmpty(
            $response->data,
            'Should set Response data for user exception.',
        );
    }

    public function testHandleExceptionWithZeroCode(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        $exception = new Exception('Exception with zero code', 0);

        $response = $errorHandler->handleException($exception);

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Should set status code to '500' for 'Exception' with zero code.",
        );
        self::assertNotEmpty(
            $response->data,
            "Should set Response data for 'Exception' with zero code.",
        );
    }

    #[RequiresPhpExtension('runkit7')]
    public function testRawErrorResponseHidesNonUserExceptionDetailsWhenDebugDisabled(): void
    {
        @\runkit_constant_redefine('YII_DEBUG', false);

        try {
            $errorHandler = new ErrorHandler();

            $errorHandler->discardExistingOutput = false;

            $response = new Response(['charset' => 'UTF-8', 'format' => Response::FORMAT_RAW]);

            $errorHandler->setResponse($response);

            $exception = new RuntimeException('SECRET_DSN=mysql://user:pass@db/internal');

            $response = $errorHandler->handleException($exception);

            self::assertSame(
                Response::FORMAT_RAW,
                $response->format,
                'RAW format must be preserved.',
            );
            self::assertSame(
                500,
                $response->getStatusCode(),
                'Status must be `500`.',
            );
            self::assertSame(
                'An internal server error occurred.',
                $response->data,
                'Generic message must replace the exception body.',
            );
            self::assertStringNotContainsString(
                'SECRET_DSN',
                $response->data,
                'Exception message must not leak.',
            );
            self::assertStringNotContainsString(
                __FILE__,
                $response->data,
                'File path must not leak.',
            );
            self::assertStringNotContainsString(
                'Stack trace:',
                $response->data,
                'Stack trace must not leak.',
            );
        } finally {
            @\runkit_constant_redefine('YII_DEBUG', true);
        }
    }

    #[RequiresPhpExtension('runkit7')]
    public function testRawErrorResponseReturnsUserExceptionMessageWhenDebugDisabled(): void
    {
        @\runkit_constant_redefine('YII_DEBUG', false);

        try {
            $errorHandler = new ErrorHandler();

            $errorHandler->discardExistingOutput = false;

            $response = new Response(['charset' => 'UTF-8', 'format' => Response::FORMAT_RAW]);

            $errorHandler->setResponse($response);

            $exception = new UserException('Invalid request parameters.');

            $response = $errorHandler->handleException($exception);

            self::assertSame(
                Response::FORMAT_RAW,
                $response->format,
                'RAW format must be preserved.',
            );
            self::assertSame(
                'Invalid request parameters.',
                $response->data,
                'User exception message must be returned verbatim.',
            );
            self::assertStringNotContainsString(
                'Stack trace:',
                $response->data,
                'Stack trace must not leak.',
            );
        } finally {
            @\runkit_constant_redefine('YII_DEBUG', true);
        }
    }

    public function testResponseDataIsNotEmpty(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        $exception = new Exception('Test exception for data validation');

        $response = $errorHandler->handleException($exception);

        self::assertNotEmpty(
            $response->data,
            'Should always set non-empty Response data.',
        );
        self::assertIsString(
            $response->data,
            'Response data should be string.',
        );
    }

    public function testResponseFormatDefaultsToHtml(): void
    {
        $errorHandler = new ErrorHandler();

        $errorHandler->discardExistingOutput = false;

        $exception = new Exception('Test exception for format validation');

        $response = $errorHandler->handleException($exception);

        self::assertSame(
            Response::FORMAT_HTML,
            $response->format,
            'Should default to HTML format.',
        );
    }

    public function testThrowExitExceptionWhenRenderingEndsTheRequest(): void
    {
        $errorHandler = new class extends ErrorHandler {
            protected function renderException($exception): Response
            {
                throw new ExitException(3);
            }
        };

        $errorHandler->discardExistingOutput = false;

        $this->expectException(ExitException::class);

        $errorHandler->handleException(new Exception('Rendered by an ending error action'));
    }
}
