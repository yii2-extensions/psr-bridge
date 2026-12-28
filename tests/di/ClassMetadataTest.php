<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\di;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use PHPUnit\Framework\TestCase;
use yii2\extensions\psrbridge\di\ClassMetadata;
use yii2\extensions\psrbridge\tests\provider\ClassMetadataProvider;

/**
 * Unit tests for {@see ClassMetadata} constant defaults and the class traits that select how an object is built.
 *
 * {@see ClassMetadataProvider} for test case data providers.
 */
#[Group('di')]
final class ClassMetadataTest extends TestCase
{
    /**
     * @param class-string $class
     * @param list<mixed>  $defaults
     */
    #[DataProviderExternal(ClassMetadataProvider::class, 'classes')]
    public function testClassIsDescribed(
        string $class,
        array $defaults,
        bool $isConfigurable,
        bool $isInstantiable,
        bool $takesOnlyConfig,
    ): void {
        $metadata = new ClassMetadata($class);

        self::assertSame(
            $defaults,
            $metadata->defaults,
            'Constant defaults must be stored as values.',
        );
        self::assertSame(
            [$isConfigurable, $isInstantiable, $takesOnlyConfig],
            [$metadata->isConfigurable, $metadata->isInstantiable, $metadata->takesOnlyConfig],
            'Traits of the class must be recognized.',
        );
    }
}
