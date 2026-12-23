<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Console\Application\Doctor\Check;

use ArrayObject;
use Countable;
use Error;
use Gacela\Console\Application\Doctor\Check\BindingTargetCheck;
use Gacela\Console\Application\Doctor\CheckStatus;
use Gacela\Console\Domain\ClassLoading\ClassLoadFailures;
use Iterator;
use ParseError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

use function bin2hex;
use function implode;
use function random_bytes;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function sprintf;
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
     * The application runs in both cases, so the build does too.
     */
    public function test_a_binding_that_nobody_reads_is_no_finding(): void
    {
        $result = (new BindingTargetCheck(['page' => 'FakePage', '404' => 'FakePage'], ['page', '404']))->run();

        self::assertSame(CheckStatus::Ok, $result->status);
    }

    /**
     * `Foo::class` in gacela.php loads nothing, and the container does.
     */
    public function test_a_binding_of_a_class_that_builds_itself_is_a_warning(): void
    {
        $class = 'BuildsItself' . bin2hex(random_bytes(4));
        $load = static function (string $name) use ($class): void {
            if ($name === $class) {
                eval('final class ' . $class . ' {}');
            }
        };
        spl_autoload_register($load);

        try {
            $result = (new BindingTargetCheck([$class => 'FakeObject']))->run();
        } finally {
            spl_autoload_unregister($load);
        }

        self::assertSame(CheckStatus::Warn, $result->status);
        self::assertStringContainsString(sprintf('%1$s -> FakeObject. The container builds %1$s itself instead', $class), $result->details[0]);
    }

    /**
     * Then the container asks for the class and stops, so it builds nothing.
     */
    public function test_a_class_that_stops_while_it_loads_is_an_error_for_any_id(): void
    {
        $class = 'Stops' . bin2hex(random_bytes(4));
        $load = static fn (string $name): mixed => $name === $class ? throw new Error('no parent') : null;
        spl_autoload_register($load);

        try {
            $result = (new BindingTargetCheck([stdClass::class => $class]))->run();
        } finally {
            spl_autoload_unregister($load);
        }

        self::assertSame(CheckStatus::Error, $result->status);
    }

    /**
     * The search for modules ran the file, which holds one class more and then
     * stopped. To run it again would end the process.
     */
    public function test_a_file_that_stopped_halfway_does_not_run_again(): void
    {
        $asked = 0;
        $class = 'Halfway' . bin2hex(random_bytes(4)) . '\\Exporter';
        ClassLoadFailures::capture($class, new Error('Class "NotInstalled\\Writer" not found'), __FILE__);
        $load = static function (string $name) use ($class, &$asked): void {
            $asked += $name === $class ? 1 : 0;
        };
        spl_autoload_register($load);

        try {
            $result = (new BindingTargetCheck(['exporter' => $class]))->run();
        } finally {
            spl_autoload_unregister($load);
        }

        self::assertSame(0, $asked);
        self::assertSame(CheckStatus::Error, $result->status);
        self::assertStringContainsString('exporter -> ' . $class . ': Class "NotInstalled\\Writer" not found', $result->details[0]);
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
