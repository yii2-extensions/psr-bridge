<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\creator;

use InvalidArgumentException;
use Psr\Http\Message\UriInterface;
use yii2\extensions\psrbridge\exception\Message;

use function explode;
use function implode;
use function ltrim;
use function parse_url;
use function preg_replace_callback;
use function rawurlencode;
use function rtrim;
use function str_starts_with;
use function strtolower;

/**
 * PSR-7 URI of a {@see ServerRequest}.
 *
 * Supports the `http` and `https` schemes and percent-encodes the characters a component does not allow, without
 * encoding an existing percent-encoded sequence again.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc3986
 */
final class Uri implements UriInterface
{
    /**
     * Default port of each supported scheme.
     */
    private const array DEFAULT_PORTS = [
        'http' => 80,
        'https' => 443,
    ];
    /**
     * Bytes that a path holds as they are, as a `trim()` character list.
     */
    private const string PATH_BYTES = 'a..zA..Z0..9_-~!$&\'()*+,;=:@/.';
    /**
     * Matches what a path cannot hold.
     */
    private const string PATH_PATTERN = '~[^a-zA-Z0-9_\-.\~!$&\'()*+,;=%:@/]++|%(?![a-fA-F0-9]{2})~';
    /**
     * Bytes that a path and a query string hold as they are, and the `?` between them, as a `trim()` character list.
     */
    private const string PLAIN_BYTES = 'a..zA..Z0..9_-~!$&\'()*+,;=:@/?.';
    /**
     * Matches what a query string or a fragment cannot hold.
     */
    private const string QUERY_PATTERN = '~[^a-zA-Z0-9_\-.\~!$&\'()*+,;=%:@/?]++|%(?![a-fA-F0-9]{2})~';
    /**
     * Bytes that a user name or a password holds as they are, as a `trim()` character list.
     */
    private const string USER_INFO_BYTES = 'a..zA..Z0..9_-~!$&\'()*+,;=.';
    /**
     * Matches what a user name or a password cannot hold.
     */
    private const string USER_INFO_PATTERN = '~[^a-zA-Z0-9_\-.\~!$&\'()*+,;=%]++|%(?![a-fA-F0-9]{2})~';

    /**
     * Percent-encoded fragment, without the leading `#`.
     */
    private string $fragment = '';
    /**
     * Lowercase host.
     */
    private string $host = '';
    /**
     * Percent-encoded path, with every leading slash it was given.
     */
    private string $path = '';
    /**
     * Port, even when it is the default one of the scheme.
     */
    private int|null $port = null;
    /**
     * Percent-encoded query string, without the leading `?`.
     */
    private string $query = '';
    /**
     * Lowercase scheme.
     */
    private string $scheme = '';
    /**
     * Percent-encoded user name, with the password after a colon when there is one.
     */
    private string $userInfo = '';

    /**
     * Creates a new instance of the {@see Uri} class.
     *
     * @param string $uri URI reference to parse. Use {@see fromRequestTarget()} for the target of a request.
     *
     * @throws InvalidArgumentException when the URI is malformed or its scheme or port is not supported.
     */
    public function __construct(string $uri = '')
    {
        // an empty reference has no component, which is how `fromRequestTarget()` starts for every request.
        if ($uri !== '') {
            $this->parse($uri);
        }
    }

    /**
     * Returns the URI reference; without an authority, the slashes that start the path are reduced to one.
     *
     * @return string URI reference.
     */
    public function __toString(): string
    {
        $authority = $this->getAuthority();

        $uri = $this->scheme === '' ? '' : "{$this->scheme}:";

        if ($authority === '') {
            $uri .= $this->getPath();
        } else {
            $uri .= "//{$authority}";
            $uri .= $this->path === '' || str_starts_with($this->path, '/') ? $this->path : "/{$this->path}";
        }

        if ($this->query !== '') {
            $uri .= "?{$this->query}";
        }

        if ($this->fragment !== '') {
            $uri .= "#{$this->fragment}";
        }

        return $uri;
    }

    /**
     * Creates the URI of a request from the target the client sent.
     *
     * A target that starts with a slash is a path, whatever follows: `//host/path` does not name a host, and a colon
     * does not start a port.
     *
     * @param string $target Request target, such as `REQUEST_URI`.
     *
     * @throws InvalidArgumentException when a target in another form is not a valid URI.
     *
     * @return self URI of the request.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9112#section-3.2
     */
    public static function fromRequestTarget(string $target): self
    {
        if (str_starts_with($target, '/') === false) {
            return new self($target);
        }

        $uri = new self();

        // most targets have no fragment and nothing to encode, so one check spares the expression of each component.
        if (ltrim($target, self::PLAIN_BYTES) === '') {
            $parts = explode('?', $target, 2);

            $uri->path = $parts[0];

            $uri->query = ltrim($parts[1] ?? '', '?');
        } else {
            $parts = explode('#', $target, 2);

            $uri->fragment = self::normalizeFragment($parts[1] ?? '');

            $parts = explode('?', $parts[0], 2);

            $uri->path = self::encode($parts[0], self::PATH_PATTERN, self::PATH_BYTES);
            $uri->query = self::normalizeQuery($parts[1] ?? '');
        }

        return $uri;
    }

    /**
     * Returns the authority with user information and non-default port, or an empty string without a host.
     */
    public function getAuthority(): string
    {
        if ($this->host === '') {
            return '';
        }

        $port = $this->getPort();

        return ($this->userInfo === '' ? '' : "{$this->userInfo}@")
            . $this->host
            . ($port === null ? '' : ":{$port}");
    }

    /**
     * Returns the percent-encoded fragment without its leading `#`.
     */
    public function getFragment(): string
    {
        return $this->fragment;
    }

    /**
     * Returns the normalized lowercase host.
     */
    public function getHost(): string
    {
        return $this->host;
    }

    /**
     * Returns the path with the slashes that start it reduced to one, so that it cannot be taken for a host.
     *
     * @return string Percent-encoded path.
     */
    public function getPath(): string
    {
        return str_starts_with($this->path, '//') ? '/' . ltrim($this->path, '/') : $this->path;
    }

    /**
     * Returns the port, or `null` when there is none or it is the default one of the scheme.
     *
     * @return int|null Port number.
     */
    public function getPort(): int|null
    {
        return $this->port === (self::DEFAULT_PORTS[$this->scheme] ?? null) ? null : $this->port;
    }

    /**
     * Returns the percent-encoded query without its leading `?`.
     */
    public function getQuery(): string
    {
        return $this->query;
    }

    /**
     * Returns the normalized lowercase scheme.
     */
    public function getScheme(): string
    {
        return $this->scheme;
    }

    /**
     * Returns the percent-encoded user information, including a password when one was supplied.
     */
    public function getUserInfo(): string
    {
        return $this->userInfo;
    }

    /**
     * Returns a copy with the normalized fragment; an empty string removes it.
     */
    public function withFragment(string $fragment): self
    {
        $new = clone $this;
        $new->fragment = self::normalizeFragment($fragment);

        return $new;
    }

    /**
     * Returns a copy with the lowercase host.
     */
    public function withHost(string $host): self
    {
        $new = clone $this;
        $new->host = strtolower($host);

        return $new;
    }

    /**
     * Returns a copy with the path percent-encoded as needed.
     */
    public function withPath(string $path): self
    {
        $new = clone $this;
        $new->path = self::encode($path, self::PATH_PATTERN, self::PATH_BYTES);

        return $new;
    }

    /**
     * Returns a copy with the given port.
     *
     * @param int|null $port Port number, or `null` to remove it.
     *
     * @throws InvalidArgumentException when the port is outside the range from `1` to `65535`.
     *
     * @return self Copy with the port.
     */
    public function withPort(int|null $port): self
    {
        $new = clone $this;
        $new->port = self::validatePort($port);

        return $new;
    }

    /**
     * Returns a copy with the normalized query; an empty string removes it.
     */
    public function withQuery(string $query): self
    {
        $new = clone $this;
        $new->query = self::normalizeQuery($query);

        return $new;
    }

    /**
     * Returns a copy with the given scheme.
     *
     * @param string $scheme `http` or `https` in any letter case, or an empty `string` to remove it.
     *
     * @throws InvalidArgumentException when the scheme is not supported.
     *
     * @return self Copy with the scheme.
     */
    public function withScheme(string $scheme): self
    {
        $new = clone $this;
        $new->scheme = self::normalizeScheme($scheme);

        return $new;
    }

    /**
     * Returns a copy with encoded user information; an empty user name removes it.
     */
    public function withUserInfo(string $user, string|null $password = null): self
    {
        $new = clone $this;
        $new->userInfo = self::normalizeUserInfo($user, $password);

        return $new;
    }

    /**
     * Percent-encodes what a component cannot hold.
     *
     * @param string $value Component value.
     * @param non-empty-string $pattern Pattern of the parts to encode.
     * @param non-empty-string $plain Bytes the component holds as they are, as a `trim()` character list.
     *
     * @return string Encoded value.
     */
    private static function encode(string $value, string $pattern, string $plain): string
    {
        // most components have nothing to encode, so one check spares the expression.
        if (ltrim($value, $plain) === '') {
            return $value;
        }

        // `null` would mean a pattern error, which these patterns cannot raise.
        return preg_replace_callback(
            $pattern,
            static fn(array $matches): string => rawurlencode(implode('', $matches)),
            $value,
        ) ?? '';
    }

    /**
     * Removes the `#` a caller may pass before the fragment, and encodes it.
     */
    private static function normalizeFragment(string $fragment): string
    {
        return $fragment === ''
            ? ''
            : self::encode(ltrim($fragment, '#'), self::QUERY_PATTERN, self::PLAIN_BYTES);
    }

    /**
     * Removes the `?` a caller may pass before the query string, and encodes it.
     */
    private static function normalizeQuery(string $query): string
    {
        return $query === ''
            ? ''
            : self::encode(ltrim($query, '?'), self::QUERY_PATTERN, self::PLAIN_BYTES);
    }

    /**
     * Removes the `:` or `://` a caller may pass after the scheme, and converts it to lowercase.
     *
     * @throws InvalidArgumentException when the scheme is not supported.
     */
    private static function normalizeScheme(string $scheme): string
    {
        $scheme = strtolower(rtrim($scheme, ':/'));

        if ($scheme !== '' && isset(self::DEFAULT_PORTS[$scheme]) === false) {
            throw new InvalidArgumentException(
                Message::URI_SCHEME_UNSUPPORTED->getMessage(),
            );
        }

        return $scheme;
    }

    /**
     * Encodes the user name and the password; without a user name there is no user information.
     */
    private static function normalizeUserInfo(string $user, string|null $password): string
    {
        if ($user === '') {
            return '';
        }

        $userInfo = self::encode($user, self::USER_INFO_PATTERN, self::USER_INFO_BYTES);

        return $password === null
            ? $userInfo
            : $userInfo . ':' . self::encode($password, self::USER_INFO_PATTERN, self::USER_INFO_BYTES);
    }

    /**
     * Sets every component from a URI reference.
     *
     * @throws InvalidArgumentException when the URI is malformed or its scheme or port is not supported.
     */
    private function parse(string $uri): void
    {
        $parts = parse_url($uri);

        if ($parts === false) {
            throw new InvalidArgumentException(
                Message::URI_MALFORMED->getMessage(),
            );
        }

        $this->scheme = self::normalizeScheme($parts['scheme'] ?? '');
        $this->userInfo = self::normalizeUserInfo($parts['user'] ?? '', $parts['pass'] ?? null);

        $this->host = strtolower($parts['host'] ?? '');

        $this->port = self::validatePort($parts['port'] ?? null);
        $this->path = self::encode($parts['path'] ?? '', self::PATH_PATTERN, self::PATH_BYTES);
        $this->query = self::normalizeQuery($parts['query'] ?? '');
        $this->fragment = self::normalizeFragment($parts['fragment'] ?? '');
    }

    /**
     * Returns the port when it is valid.
     *
     * @throws InvalidArgumentException when the port is outside the range from `1` to `65535`.
     */
    private static function validatePort(int|null $port): int|null
    {
        if ($port !== null && ($port < 1 || $port > 65535)) {
            throw new InvalidArgumentException(
                Message::URI_PORT_INVALID->getMessage($port),
            );
        }

        return $port;
    }
}
