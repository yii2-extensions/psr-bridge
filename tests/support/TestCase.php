<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support;

use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Yii;
use yii\base\{Event, Security};
use yii2\extensions\psrbridge\adapter\ServerRequestAdapter;
use yii2\extensions\psrbridge\http\UploadedFile;
use yii2\extensions\psrbridge\tests\support\stub\MockerFunctions;

use function array_key_exists;
use function array_pop;
use function fclose;
use function fwrite;
use function ini_get;
use function ini_set;
use function is_array;
use function is_resource;
use function mkdir;
use function restore_error_handler;
use function rmdir;
use function scandir;
use function set_error_handler;
use function stream_get_meta_data;
use function strlen;
use function sys_get_temp_dir;
use function tmpfile;
use function uniqid;
use function unlink;

/**
 * Base class for package integration tests.
 *
 * Provides application bootstrap helpers, cookie-signing utilities, an isolated session save path per test, and
 * temporary file cleanup for isolated tests.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /**
     * A secret key used for cookie validation in tests.
     */
    protected const string COOKIE_VALIDATION_KEY = 'test-cookie-validation-key';

    /**
     * Original $_SERVER superglobal values before tests modify them, to ensure proper restoration after each test.
     *
     * @var array<mixed>
     */
    private array $originalServer = [];

    /**
     * Original session ini values changed through {@see setSessionIni()}, restored after each test.
     *
     * @var array<string, string>
     */
    private array $originalSessionIni = [];

    /**
     * Session save path created for the current test and removed with its session files on teardown.
     */
    private string $sessionSavePath = '';

    /**
     * Temporary file resources used during tests.
     *
     * @var array<resource>
     */
    private array $tmpFiles = [];

    /**
     * Asserts that the given PSR-7 response matches the expected JSON response for the 'site/index' route.
     *
     * @param ResponseInterface $response PSR-7 response to assert against the expected values.
     */
    protected function assertSiteIndexJsonResponse(ResponseInterface $response): void
    {
        self::assertSame(
            200,
            $response->getStatusCode(),
            "Expected HTTP '200' for route 'site/index'.",
        );
        self::assertSame(
            'application/json; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'application/json; charset=UTF-8' for route 'site/index'.",
        );
        self::assertJsonStringEqualsJsonString(
            <<<'JSON'
            {"hello":"world"}
            JSON,
            $response->getBody()->getContents(),
            "Expected JSON Response body '{\"hello\":\"world\"}'.",
        );
    }

    /**
     * Asserts that the given PSR-7 response matches the expected JSON response for the 'site/post' route.
     *
     * @param ResponseInterface $response PSR-7 response to assert against the expected values.
     */
    protected function assertSitePostUploadJsonResponse(ResponseInterface $response): void
    {
        self::assertSame(
            200,
            $response->getStatusCode(),
            "Expected HTTP '200' for route '/site/post'.",
        );
        self::assertSame(
            'application/json; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'application/json; charset=UTF-8' for route 'site/post'.",
        );
        self::assertJsonStringEqualsJsonString(
            <<<'JSON'
            {"action": "upload"}
            JSON,
            $response->getBody()->getContents(),
            "Expected PSR-7 Response body '{\"action\":\"upload\"}'.",
        );
    }

    /**
     * Attaches a PSR-7 request that carries the given uploads to {@see UploadedFile}, each backed by a temporary file.
     *
     * @param array<string, array{name: string, type: string, error: int, size: int}> $files Upload metadata indexed
     *                                                                                       by input name.
     *
     * @return array<string, string> Temporary file paths indexed by input name.
     */
    protected function attachUploadedFiles(array $files): array
    {
        $tmpNames = [];
        $uploadedFiles = [];

        foreach ($files as $inputName => $file) {
            $tmpNames[$inputName] = $this->createTmpFile();

            $uploadedFiles[$inputName] = HelperFactory::createUploadedFile(
                $file['name'],
                $file['type'],
                HelperFactory::createStream($tmpNames[$inputName]),
                $file['error'],
                $file['size'],
            );
        }

        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/upload')->withUploadedFiles($uploadedFiles),
            ),
        );

        return $tmpNames;
    }

    /**
     * Closes the application and flushes the logger to ensure all logs are written out.
     *
     * @throws RuntimeException if an error occurs while closing the application or flushing the logger.
     */
    protected function closeApplication(): void
    {
        if (Yii::$app === null) {
            return;
        }

        if (Yii::$app->has('errorHandler', true)) {
            $handler = Yii::$app->getErrorHandler();

            $active = set_error_handler(static fn(): bool => false);

            restore_error_handler();

            if (is_array($active) && $active[0] === $handler) {
                $handler->unregister();
            }
        }

        if (Yii::$app->has('session')) {
            $session = Yii::$app->getSession();

            if ($session->getIsActive()) {
                $session->destroy();
                $session->close();
            }
        }

        // ensure the logger is flushed after closing the application
        $logger = Yii::getLogger();

        $logger->flush();
    }

    /**
     * Closes the temporary file resource if it is a valid resource.
     *
     * @param resource ...$tmpFile Temporary file resources to close.
     */
    protected function closeTmpFile(...$tmpFile): void
    {
        foreach ($tmpFile as $file) {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    /**
     * Creates a temporary file with the specified content for testing.
     *
     * @param string $content Content to write to the temporary file.
     *
     * @throws RuntimeException if the temporary file cannot be created or written.
     *
     * @return string Path to the created temporary file.
     */
    protected function createTempFileWithContent(string $content): string
    {
        $resource = tmpfile();

        if ($resource === false) {
            throw new RuntimeException(
                'Failed to create temporary file.',
            );
        }

        $this->tmpFiles[] = $resource;

        $tmpPathFile = stream_get_meta_data($resource)['uri'] ?? '';
        $bytesWritten = fwrite($resource, $content);

        if ($bytesWritten === false || $bytesWritten !== strlen($content)) {
            array_pop($this->tmpFiles);
            fclose($resource);

            throw new RuntimeException(
                'Unable to write content to temporary file.',
            );
        }

        return $tmpPathFile;
    }

    /**
     * Creates a temporary file and registers its resource for cleanup.
     *
     * This method creates a new temporary file using the system's temporary directory and stores the file resource in
     * the internal list for later cleanup during test teardown. Returns the file path to the created temporary file.
     *
     * @throws RuntimeException If the temporary file cannot be created.
     *
     * @return string Path to the created temporary file.
     */
    protected function createTmpFile(): string
    {
        $tmpFile = tmpfile();

        if ($tmpFile === false) {
            throw new RuntimeException(
                'Failed to create temporary file.',
            );
        }

        $this->tmpFiles[] = $tmpFile;

        return stream_get_meta_data($tmpFile)['uri'] ?? '';
    }

    /**
     * Sets session ini values for the current test and restores the original values on teardown.
     *
     * Use it when a test depends on a session default that differs between PHP versions, such as
     * `session.use_strict_mode` or `session.cookie_samesite`.
     *
     * @param array<string, string> $values Session ini values keyed by directive name.
     *
     * @throws RuntimeException if a directive is unknown or cannot be changed.
     */
    protected function setSessionIni(array $values): void
    {
        foreach ($values as $name => $value) {
            $original = ini_get($name);

            if ($original === false) {
                throw new RuntimeException(
                    "Unknown ini directive '{$name}'.",
                );
            }

            if (ini_set($name, $value) === false) {
                throw new RuntimeException(
                    "Failed to set ini directive '{$name}'.",
                );
            }

            if (!array_key_exists($name, $this->originalSessionIni)) {
                $this->originalSessionIni[$name] = $original;
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!function_exists('yii2\\extensions\\psrbridge\\http\\ob_end_clean')) {
            MockerExtension::load();
        }

        MockerFunctions::reset();
        OutputBufferGuard::reset();

        $this->originalServer = $_SERVER;

        $_SERVER = [];

        // isolate session files per test, so IDs stored by one test are unknown to the next and nothing is left behind.
        $sessionSavePath = sys_get_temp_dir().'/psr-bridge-session-'.uniqid('', true);

        if (mkdir($sessionSavePath, 0o700) === false) {
            throw new RuntimeException(
                "Failed to create session save path '{$sessionSavePath}'.",
            );
        }

        $this->sessionSavePath = $sessionSavePath;

        $this->setSessionIni(['session.save_path' => $sessionSavePath]);
    }

    /**
     * Signs the given cookie parameters using Yii's Security component and the defined cookie validation key.
     *
     * @param array<string, object|string> $cookieParams
     *
     * @return array<string, string>
     */
    protected function signCookies(array $cookieParams): array
    {
        $security = new Security();
        $signed = [];

        foreach ($cookieParams as $name => $value) {
            $signed[$name] = $security->hashData(serialize([$name, $value]), self::COOKIE_VALIDATION_KEY);
        }

        return $signed;
    }

    protected function tearDown(): void
    {
        $_COOKIE = [];
        $_FILES = [];
        $_GET = [];
        $_POST = [];
        $_SERVER = $this->originalServer;

        try {
            // detach any global event handlers left attached when a test does not call `finalize()`.
            Event::offAll();

            $this->closeApplication();
        } finally {
            try {
                // restore session ini values once the session is closed; PHP rejects changes while it is active.
                $this->restoreSessionIni();
            } finally {
                try {
                    $this->removeSessionSavePath();
                } finally {
                    parent::tearDown();
                }
            }
        }
    }

    /**
     * Removes the session save path of the current test together with the session files stored in it.
     *
     * @throws RuntimeException if a session file or the directory cannot be removed.
     */
    private function removeSessionSavePath(): void
    {
        $sessionSavePath = $this->sessionSavePath;

        $this->sessionSavePath = '';

        if ($sessionSavePath === '') {
            return;
        }

        // list the directory literally; a glob pattern would interpret special characters in the temporary path.
        $entries = scandir($sessionSavePath);

        if ($entries === false) {
            throw new RuntimeException(
                "Failed to list session save path '{$sessionSavePath}'.",
            );
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            if (unlink("{$sessionSavePath}/{$entry}") === false) {
                throw new RuntimeException(
                    "Failed to remove session file '{$entry}'.",
                );
            }
        }

        if (rmdir($sessionSavePath) === false) {
            throw new RuntimeException(
                "Failed to remove session save path '{$sessionSavePath}'.",
            );
        }
    }

    /**
     * Restores the session ini values changed through {@see setSessionIni()}.
     *
     * @throws RuntimeException if a directive cannot be restored.
     */
    private function restoreSessionIni(): void
    {
        $originalSessionIni = $this->originalSessionIni;

        $this->originalSessionIni = [];

        foreach ($originalSessionIni as $name => $value) {
            if (ini_set($name, $value) === false) {
                throw new RuntimeException(
                    "Failed to restore ini directive '{$name}'.",
                );
            }
        }
    }
}
