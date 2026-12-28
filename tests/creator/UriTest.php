<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\creator;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, TestWith};
use yii2\extensions\psrbridge\creator\Uri;
use yii2\extensions\psrbridge\exception\Message;
use yii2\extensions\psrbridge\tests\provider\UriProvider;
use yii2\extensions\psrbridge\tests\support\TestCase;

/**
 * Unit tests for the {@see Uri} PSR-7 URI.
 *
 * {@see UriProvider} for test case data providers.
 */
#[Group('creator')]
final class UriTest extends TestCase
{
    public function testAuthorityIsEmptyWithoutHost(): void
    {
        self::assertSame(
            '',
            new Uri()
                ->withUserInfo('user')
                ->withPort(8080)
                ->getAuthority(),
            'User information and port must not form an authority alone.',
        );
    }

    /**
     * @param Closure(Uri): Uri               $change
     * @param Closure(Uri): (int|string|null) $read
     */
    #[DataProviderExternal(UriProvider::class, 'components')]
    public function testComponentIsNormalizedInCopy(
        Closure $change,
        Closure $read,
        int|string|null $expected,
    ): void {
        $string = 'http://user:secret@example.com:81/path?query#fragment';

        $uri = new Uri($string);

        self::assertSame(
            $expected,
            $read($change($uri)),
            'Component must be normalized.',
        );
        self::assertSame(
            $string,
            (string) $uri,
            'Original must stay as it was.',
        );
    }

    public function testParsedAndFluentUrisKeepTheSameComponentsAcrossSchemeChanges(): void
    {
        $parsed = new Uri('HTTPS://SHOP.EXAMPLE:443/returns#return policy');
        $copy = new Uri('/returns')
            ->withScheme('HTTPS://')
            ->withHost('SHOP.EXAMPLE')
            ->withPort(443)
            ->withFragment('#return policy');

        self::assertSame(
            'https://shop.example/returns#return%20policy',
            (string) $parsed,
            'Parsing must normalize the authority and fragment.',
        );
        self::assertSame(
            (string) $parsed,
            (string) $copy,
            'Fluent updates must apply the same normalization.',
        );
        self::assertSame(
            'http://shop.example:443/returns#return%20policy',
            (string) $copy->withScheme('http'),
            'A new scheme must reveal the stored non-default port.',
        );
        self::assertNull(
            $copy->getPort(),
            'Changing a copy must preserve the original default port.',
        );
    }

    public function testPortIsShownWithoutScheme(): void
    {
        self::assertSame(
            'example.com:80',
            new Uri()
                ->withHost('example.com')
                ->withPort(80)
                ->getAuthority(),
            'Without a scheme there is no default port.',
        );
    }

    public function testRequestTargetInAbsoluteFormHasHost(): void
    {
        self::assertSame(
            'http://example.com:8080/a?b',
            (string) Uri::fromRequestTarget('http://example.com:8080/a?b'),
            'Every component must be kept.',
        );
    }

    #[DataProviderExternal(UriProvider::class, 'requestTargets')]
    public function testRequestTargetIsSplit(string $target, string $path, string $query, string $fragment): void
    {
        $uri = Uri::fromRequestTarget($target);

        self::assertSame(
            $path,
            $uri->getPath(),
            'Path must be separated.',
        );
        self::assertSame(
            $query,
            $uri->getQuery(),
            'Query string must be separated.',
        );
        self::assertSame(
            $fragment,
            $uri->getFragment(),
            'Fragment must be separated.',
        );
        self::assertSame(
            '',
            $uri->getAuthority(),
            'Target must not name a host.',
        );
    }

    #[DataProviderExternal(UriProvider::class, 'strings')]
    public function testStringIsNormalized(string $uri, string $expected): void
    {
        self::assertSame(
            $expected,
            (string) new Uri($uri),
            'String must hold the normalized components.',
        );
    }

    public function testStringKeepsSchemeWithoutAuthority(): void
    {
        self::assertSame(
            'https:/a',
            (string) new Uri('/a')->withScheme('https'),
            'Scheme must precede the path.',
        );
    }

    public function testStringSeparatesHostAndPath(): void
    {
        $uri = new Uri()->withPath('a/b');

        self::assertSame(
            'a/b',
            (string) $uri,
            'Rootless path must be kept without a host.',
        );
        self::assertSame(
            '//example.com/a/b',
            (string) $uri->withHost('example.com'),
            'Rootless path must follow the host after a slash.',
        );
        self::assertSame(
            '/example.com/a',
            (string) $uri->withPath('//example.com/a'),
            'Path must not be taken for a host.',
        );
    }

    #[TestWith([-1])]
    #[TestWith([0])]
    #[TestWith([65536])]
    public function testThrowInvalidArgumentExceptionForPort(int $port): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            Message::URI_PORT_INVALID->getMessage($port),
        );

        new Uri()->withPort($port);
    }

    public function testThrowInvalidArgumentExceptionForScheme(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            Message::URI_SCHEME_UNSUPPORTED->getMessage(),
        );

        new Uri()->withScheme('ftp');
    }

    #[DataProviderExternal(UriProvider::class, 'invalidUris')]
    public function testThrowInvalidArgumentExceptionForUri(string $uri, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            $message,
        );

        new Uri($uri);
    }
}
