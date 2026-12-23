<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\rbac;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use yii\caching\ArrayCache;
use yii2\extensions\psrbridge\rbac\ReadOnlyCache;

/**
 * Unit tests for {@see ReadOnlyCache}, which reads from another cache and stores nothing in it.
 */
#[Group('rbac')]
final class ReadOnlyCacheTest extends TestCase
{
    public function testReadsComeFromTheDecoratedCache(): void
    {
        $cache = new ArrayCache();

        $cache->set('kept', 'value');

        $readOnly = new ReadOnlyCache($cache);

        self::assertSame(
            'value',
            $readOnly->get('kept'),
            'Stored value must be read.',
        );
        self::assertSame(
            'value',
            $readOnly['kept'],
            'Stored value must be read as an array element.',
        );
        self::assertTrue(
            $readOnly->exists('kept'),
            'Stored key must exist.',
        );
        self::assertTrue(
            isset($readOnly['kept']),
            'Stored key must exist as an array element.',
        );
        self::assertFalse(
            $readOnly->exists('missing'),
            'Missing key must not exist.',
        );
        self::assertSame(
            ['kept' => 'value', 'missing' => false],
            $readOnly->multiGet(['kept', 'missing']),
            'Several keys must be read at once.',
        );
        self::assertSame(
            $cache->buildKey(['a', 1]),
            $readOnly->buildKey(['a', 1]),
            'Keys must be built as the decorated cache builds them.',
        );
        self::assertSame(
            'value',
            $readOnly->getOrSet('kept', static fn(): string => 'computed'),
            'Stored value must be preferred to the callable.',
        );
    }

    public function testWritesAreNotStored(): void
    {
        $cache = new ArrayCache();

        $cache->set('kept', 'value');

        $readOnly = new ReadOnlyCache($cache);

        self::assertFalse(
            $readOnly->set('new', 'value'),
            'Storing a value must report that nothing was stored.',
        );
        self::assertFalse(
            $readOnly->add('new', 'value'),
            'Adding a value must report that nothing was stored.',
        );
        self::assertSame(
            ['new'],
            $readOnly->multiSet(['new' => 'value']),
            'Storing several values must report every key as not stored.',
        );
        self::assertSame(
            ['new'],
            $readOnly->multiAdd(['new' => 'value']),
            'Adding several values must report every key as not stored.',
        );
        self::assertSame(
            'computed',
            $readOnly->getOrSet('new', static fn(): string => 'computed'),
            'Missing value must come from the callable.',
        );

        $readOnly['new'] = 'value';

        self::assertFalse(
            $cache->exists('new'),
            'No write must reach the decorated cache.',
        );
        self::assertFalse(
            $readOnly->delete('kept'),
            'Deleting must report that nothing was deleted.',
        );
        self::assertFalse(
            $readOnly->flush(),
            'Flushing must report that nothing was deleted.',
        );

        unset($readOnly['kept']);

        self::assertSame(
            'value',
            $cache->get('kept'),
            'No deletion must reach the decorated cache.',
        );
    }
}
