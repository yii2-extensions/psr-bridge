<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

use Closure;
use yii2\extensions\psrbridge\creator\Uri;
use yii2\extensions\psrbridge\exception\Message;

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\creator\UriTest} test cases.
 */
final class UriProvider
{
    /**
     * @return array<string, array{Closure(Uri): Uri, Closure(Uri): (int|string|null), int|string|null}>
     */
    public static function components(): array
    {
        return [
            'empty fragment' => [
                static fn(Uri $uri): Uri => $uri->withFragment(''),
                static fn(Uri $uri): string => $uri->getFragment(),
                '',
            ],
            'empty host' => [
                static fn(Uri $uri): Uri => $uri->withHost(''),
                static fn(Uri $uri): string => $uri->getHost(),
                '',
            ],
            'empty path' => [
                static fn(Uri $uri): Uri => $uri->withPath(''),
                static fn(Uri $uri): string => $uri->getPath(),
                '',
            ],
            'empty query' => [
                static fn(Uri $uri): Uri => $uri->withQuery(''),
                static fn(Uri $uri): string => $uri->getQuery(),
                '',
            ],
            'empty scheme' => [
                static fn(Uri $uri): Uri => $uri->withScheme(''),
                static fn(Uri $uri): string => $uri->getScheme(),
                '',
            ],
            'empty user' => [
                static fn(Uri $uri): Uri => $uri->withUserInfo('', 'secret'),
                static fn(Uri $uri): string => $uri->getUserInfo(),
                '',
            ],
            'fragment' => [
                static fn(Uri $uri): Uri => $uri->withFragment('##a?b/c#d e'),
                static fn(Uri $uri): string => $uri->getFragment(),
                'a?b/c%23d%20e',
            ],
            'host' => [
                static fn(Uri $uri): Uri => $uri->withHost('Example.COM'),
                static fn(Uri $uri): string => $uri->getHost(),
                'example.com',
            ],
            'no port' => [
                static fn(Uri $uri): Uri => $uri->withPort(null),
                static fn(Uri $uri): int|null => $uri->getPort(),
                null,
            ],
            'path' => [
                static fn(Uri $uri): Uri => $uri->withPath("/a b/%2F/%zz/%/\xC3\xA9?#"),
                static fn(Uri $uri): string => $uri->getPath(),
                '/a%20b/%2F/%25zz/%25/%C3%A9%3F%23',
            ],
            'path with allowed characters' => [
                static fn(Uri $uri): Uri => $uri->withPath('/azAZ09-._~!$&\'()*+,;=:@'),
                static fn(Uri $uri): string => $uri->getPath(),
                '/azAZ09-._~!$&\'()*+,;=:@',
            ],
            'path with leading slashes' => [
                static fn(Uri $uri): Uri => $uri->withPath('///a//b'),
                static fn(Uri $uri): string => $uri->getPath(),
                '/a//b',
            ],
            'port' => [
                static fn(Uri $uri): Uri => $uri->withPort(1),
                static fn(Uri $uri): int|null => $uri->getPort(),
                1,
            ],
            'port of the scheme' => [
                static fn(Uri $uri): Uri => $uri->withPort(80),
                static fn(Uri $uri): int|null => $uri->getPort(),
                null,
            ],
            'port of the other scheme' => [
                static fn(Uri $uri): Uri => $uri->withPort(443),
                static fn(Uri $uri): int|null => $uri->getPort(),
                443,
            ],
            'highest port' => [
                static fn(Uri $uri): Uri => $uri->withPort(65535),
                static fn(Uri $uri): int|null => $uri->getPort(),
                65535,
            ],
            'query' => [
                static fn(Uri $uri): Uri => $uri->withQuery('??a=b?c&d[]=%5B%&e=/:@#'),
                static fn(Uri $uri): string => $uri->getQuery(),
                'a=b?c&d%5B%5D=%5B%25&e=/:@%23',
            ],
            'rootless path' => [
                static fn(Uri $uri): Uri => $uri->withPath('a/b'),
                static fn(Uri $uri): string => $uri->getPath(),
                'a/b',
            ],
            'scheme' => [
                static fn(Uri $uri): Uri => $uri->withScheme('HTTPS://'),
                static fn(Uri $uri): string => $uri->getScheme(),
                'https',
            ],
            'user' => [
                static fn(Uri $uri): Uri => $uri->withUserInfo('us:er@'),
                static fn(Uri $uri): string => $uri->getUserInfo(),
                'us%3Aer%40',
            ],
            'user and empty password' => [
                static fn(Uri $uri): Uri => $uri->withUserInfo('user', ''),
                static fn(Uri $uri): string => $uri->getUserInfo(),
                'user:',
            ],
            'user and password' => [
                static fn(Uri $uri): Uri => $uri->withUserInfo('user', 'p%40:/?%'),
                static fn(Uri $uri): string => $uri->getUserInfo(),
                'user:p%40%3A%2F%3F%25',
            ],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidUris(): array
    {
        return [
            'malformed' => [
                'http:///path',
                Message::URI_MALFORMED->getMessage(),
            ],
            'port zero' => [
                'http://example.com:0',
                Message::URI_PORT_INVALID->getMessage(0),
            ],
            'scheme' => [
                'ftp://example.com',
                Message::URI_SCHEME_UNSUPPORTED->getMessage(),
            ],
        ];
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function requestTargets(): array
    {
        return [
            'asterisk form' => [
                '*',
                '*',
                '',
                '',
            ],
            'characters to encode' => [
                "/a b?q=\xC3\xA9#x y",
                '/a%20b',
                'q=%C3%A9',
                'x%20y',
            ],
            'colon and digits' => [
                '/a:80?b:80',
                '/a:80',
                'b:80',
                '',
            ],
            'empty' => [
                '',
                '',
                '',
                '',
            ],
            'empty query' => [
                '/a?',
                '/a',
                '',
                '',
            ],
            'encoded path' => [
                '/%C3%A9/%2f?a=%26',
                '/%C3%A9/%2f',
                'a=%26',
                '',
            ],
            'fragment before the query' => [
                '/a#b?c',
                '/a',
                '',
                'b?c',
            ],
            'leading slashes' => [
                '//a//b?c',
                '/a//b',
                'c',
                '',
            ],
            'path' => [
                '/a/b.html',
                '/a/b.html',
                '',
                '',
            ],
            'path and query' => [
                '/a?b=c&d=e?f/:@',
                '/a',
                'b=c&d=e?f/:@',
                '',
            ],
            'query that starts with a question mark' => [
                '/a??b',
                '/a',
                'b',
                '',
            ],
            'number sign inside the fragment' => [
                '/p?q#a#b',
                '/p',
                'q',
                'a%23b',
            ],
            'query with a percent sign' => [
                '/a??b=%',
                '/a',
                'b=%25',
                '',
            ],
            'root' => [
                '/',
                '/',
                '',
                '',
            ],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function strings(): array
    {
        return [
            'absolute' => [
                'HTTPS://us%20er:pa%3Ass@Example.com:8443/a?b=c#d',
                'https://us%20er:pa%3Ass@example.com:8443/a?b=c#d',
            ],
            'default port' => [
                'http://example.com:80',
                'http://example.com',
            ],
            'empty' => [
                '',
                '',
            ],
            'fragment' => [
                '#a',
                '#a',
            ],
            'IPv6 host' => [
                'http://[::1]:8080/',
                'http://[::1]:8080/',
            ],
            'leading slashes after a host' => [
                'http://example.com//a',
                'http://example.com//a',
            ],
            'network path' => [
                '//example.com/a',
                '//example.com/a',
            ],
            'path' => [
                '/a/b',
                '/a/b',
            ],
            'query' => [
                '?a=b',
                '?a=b',
            ],
            'user without password' => [
                'http://user@example.com/',
                'http://user@example.com/',
            ],
        ];
    }
}
