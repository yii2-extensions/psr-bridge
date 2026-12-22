<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub;

use function array_key_exists;
use function explode;
use function str_starts_with;
use function strtolower;

/**
 * Stateful stub for internal HTTP-related functions used by tests.
 *
 * Provides deterministic replacements for function calls for headers, response codes, time values, and stream handling.
 */
final class MockerFunctions
{
    /**
     * Tracks the number of times {@see \flush()} was called.
     */
    private static int $flushedTimes = 0;

    /**
     * Controls whether fseek should fail.
     */
    private static bool $fseekShouldFail = false;

    /**
     * Tracks the headers sent by the application.
     *
     * @var string[][]
     */
    private static array $headers = [];

    /**
     * Indicates whether headers have been sent.
     */
    private static bool $headersSent = false;

    /**
     * Tracks the file and line number where headers were sent.
     */
    private static string $headersSentFile = '';

    /**
     * Tracks the line number where headers were sent.
     */
    private static int $headersSentLine = 0;

    /**
     * Memory usage reported to the code under test, or `null` to report the real one.
     */
    private static int|null $memoryUsage = null;

    /**
     * Holds a mocked microtime value for testing purposes.
     *
     * If set, this value will be returned instead of the actual microtime.
     */
    private static float|null $mockedMicrotime = null;

    /**
     * Holds a mocked time value for testing purposes.
     *
     * If set, this value will be returned instead of the actual time.
     */
    private static int|null $mockedTime = null;

    /**
     * Tracks the HTTP response code.
     */
    private static int $responseCode = 200;

    public static function clearMockedMicrotime(): void
    {
        self::$mockedMicrotime = null;
    }

    public static function flush(): void
    {
        self::$flushedTimes++;
    }

    public static function fseek(mixed $stream, int $offset, int $whence = SEEK_SET): int
    {
        if (self::$fseekShouldFail) {
            return -1;
        }

        if (is_resource($stream) === false) {
            return -1;
        }

        return \fseek($stream, $offset, $whence);
    }

    public static function getFlushTimes(): int
    {
        return self::$flushedTimes;
    }

    /**
     * @return string[]
     */
    public static function getHeader(string $header): array
    {
        return self::$headers[strtolower($header)] ?? [];
    }

    public static function hasHeader(string $header): bool
    {
        return array_key_exists(strtolower($header), self::$headers);
    }

    public static function header(string $string, bool $replace = true, int|null $http_response_code = 0): void
    {
        if (str_starts_with($string, 'HTTP/') === false) {
            $header = strtolower(explode(':', $string, 2)[0]);

            if ($replace || array_key_exists($header, self::$headers) === false) {
                self::$headers[$header] = [];
            }

            self::$headers[$header][] = $string;
        }

        if ($http_response_code > 0) {
            self::$responseCode = $http_response_code;
        }
    }

    public static function header_remove(string|null $header = null): void
    {
        if ($header === null) {
            self::$headers = [];
        } else {
            unset(self::$headers[strtolower($header)]);
        }
    }

    /**
     * @return string[]
     */
    public static function headers_list(): array
    {
        $result = [];

        foreach (self::$headers as $values) {
            foreach ($values as $header) {
                $result[] = $header;
            }
        }

        return $result;
    }

    public static function headers_sent(mixed &$file = null, mixed &$line = null): bool
    {
        $file = self::$headersSentFile;
        $line = self::$headersSentLine;

        return self::$headersSent;
    }

    public static function http_response_code(int|null $response_code = 0): int
    {
        if ($response_code > 0) {
            self::$responseCode = $response_code;
        }

        return self::$responseCode;
    }

    /**
     * Reports the memory usage set with {@see setMemoryUsage()}, or the real one when none is set.
     */
    public static function memory_get_usage(bool $real_usage = false): int
    {
        return self::$memoryUsage ?? \memory_get_usage($real_usage);
    }

    public static function microtime(bool $as_float = false): float|string
    {
        if (self::$mockedMicrotime !== null) {
            return $as_float ? self::$mockedMicrotime : (string) self::$mockedMicrotime;
        }

        return \microtime($as_float);
    }

    public static function reset(): void
    {
        self::$flushedTimes = 0;
        self::$headers = [];
        self::$headersSent = false;
        self::$headersSentFile = '';
        self::$headersSentLine = 0;
        self::$fseekShouldFail = false;
        self::$memoryUsage = null;
        self::$mockedTime = null;
        self::$responseCode = 200;
        self::clearMockedMicrotime();
    }

    public static function set_fseek_should_fail(bool $shouldFail = true): void
    {
        self::$fseekShouldFail = $shouldFail;
    }

    public static function set_headers_sent(bool $value = false, string $file = '', int $line = 0): void
    {
        self::$headersSent = $value;
        self::$headersSentFile = $file;
        self::$headersSentLine = $line;
    }

    /**
     * Sets the memory usage reported to the code under test; `null` reports the real one again.
     */
    public static function setMemoryUsage(int|null $bytes): void
    {
        self::$memoryUsage = $bytes;
    }

    public static function setMockedMicrotime(float $time): void
    {
        self::$mockedMicrotime = $time;
    }

    public static function setMockedTime(int $time): void
    {
        self::$mockedTime = $time;
    }

    public static function time(): int
    {
        if (self::$mockedTime !== null) {
            return self::$mockedTime;
        }

        return \time();
    }
}
