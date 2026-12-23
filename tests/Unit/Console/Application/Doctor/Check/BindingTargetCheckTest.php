<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Console\Application\Doctor\Check;

use ArrayObject;
use Countable;
use Gacela\Console\Application\Doctor\Check\BindingTargetCheck;
use Gacela\Console\Application\Doctor\CheckStatus;
use Iterator;
use ParseError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

use function implode;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function substr;

final class BindingTargetCheckTest extends TestCase
{
    /**
     * @param array<array-key, mixed> $bindings
     */
    #[DataProvider('bindings')]
    public function test_what_a_binding_names_decides(array $bindings, CheckStatus $status, string $detail): void
    {
        $result = (new BindingTargetCheck($bindings))->run();

        self::assertSame($status, $result->status);
        self::assertStringContainsString($detail, implode("\n", $result->details));
        self::assertSame($status === CheckStatus::Ok ? '' : 'check the class name in addBinding()', substr($result->remediation, 0, 36));
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, CheckStatus, string}>
     */
    public static function bindings(): iterable
    {
        yield 'no binding' => [[], CheckStatus::Ok, '0 binding(s)'];
        yield 'a class that fits' => [[Countable::class => ArrayObject::class], CheckStatus::Ok, '1 binding(s)'];
        yield 'a closure' => [[Countable::class => static fn (): ArrayObject => new ArrayObject()], CheckStatus::Ok, '1 binding(s)'];
        yield 'a class that does not exist' => [[Countable::class => 'FakeCounter'], CheckStatus::Error, 'Countable -> FakeCounter'];
        yield 'a class that does not fit' => [[Iterator::class => stdClass::class], CheckStatus::Warn, 'Iterator -> stdClass'];
        yield 'both' => [[Iterator::class => stdClass::class, Countable::class => 'FakeCounter'], CheckStatus::Error, 'Iterator -> stdClass'];
        yield 'an object that does not fit' => [[Countable::class => new stdClass()], CheckStatus::Error, 'Countable'];
        yield 'an interface, which only an alias can name' => [[Countable::class => Iterator::class], CheckStatus::Error, 'Countable -> Iterator'];
        yield 'a numeric id' => [['404' => 'FakePage'], CheckStatus::Error, '404 -> FakePage'];
    }

    /**
     * `doctor` runs its other checks, and this one the other bindings.
     */
    public function test_a_class_that_cannot_be_loaded_is_one_finding_of_many(): void
    {
        $load = static function (string $class): void {
            if ($class === 'App\Broken') {
                throw new ParseError('syntax error, unexpected token "{"');
            }
        };
        spl_autoload_register($load);

        try {
            $result = (new BindingTargetCheck([Countable::class => 'App\Broken', Iterator::class => 'FakeIterator']))->run();
        } finally {
            spl_autoload_unregister($load);
        }

        self::assertSame(CheckStatus::Error, $result->status);
        self::assertCount(2, $result->details);
        self::assertStringContainsString('Countable -> App\Broken: syntax error, unexpected token "{" (' . __FILE__, $result->details[0]);
        self::assertStringContainsString('Iterator -> FakeIterator', $result->details[1]);
    }
}
