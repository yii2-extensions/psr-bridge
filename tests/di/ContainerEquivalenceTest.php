<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\di;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use yii2\extensions\psrbridge\di\Container;

use function array_slice;
use function file;
use function implode;
use function str_contains;

/**
 * Compares {@see Container} with the container of the installed Yii version.
 */
#[Group('di')]
final class ContainerEquivalenceTest extends TestCase
{
    public function testEveryPublicMethodThatReadsPrivateStateIsOverridden(): void
    {
        $yii = new ReflectionClass(\yii\di\Container::class);

        $source = file((string) $yii->getFileName());

        $inherited = [];

        self::assertIsArray(
            $source,
            "Source of Yii's container must be readable.",
        );

        foreach ($yii->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $start = (int) $method->getStartLine();
            $body = implode('', array_slice($source, $start, (int) $method->getEndLine() - $start));

            if (
                $method->class === $yii->name
                && str_contains($body, '$this->_')
                && (new ReflectionMethod(Container::class, $method->name))->class !== Container::class
            ) {
                $inherited[] = $method->name;
            }
        }

        self::assertSame(
            [],
            $inherited,
            "Inherited method would read Yii's private properties, which are always empty here.",
        );
    }
}
