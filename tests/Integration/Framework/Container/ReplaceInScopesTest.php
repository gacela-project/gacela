<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Framework\Container;

use ArrayObject;
use Closure;
use Countable;
use Gacela\Framework\Container\Container;
use Gacela\Framework\Plugins\LazyPluginStack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The scope is a module and its parent the application. A double that a test
 * gives for the id has to win however the Provider of the module registers it.
 */
final class ReplaceInScopesTest extends TestCase
{
    #[DataProvider('registrations')]
    public function test_whatever_a_scope_registers_becomes_the_replacement(Closure $register): void
    {
        $parent = new Container();
        $parent->replaceInScopes('id', static fn (): string => 'the double');

        $scope = $parent->createScope();

        $register($scope);

        self::assertSame('the double', $scope->get('id'));
    }

    /**
     * A scope calls an id frozen when its parent has read it.
     */
    #[DataProvider('registrations')]
    public function test_the_replacement_wins_after_the_application_was_asked_for_the_id(Closure $register): void
    {
        $parent = new Container();
        $parent->set('id', static fn (): string => 'the application');
        $parent->replaceInScopes('id', static fn (): string => 'the double');
        $parent->get('id');

        $scope = $parent->createScope();

        $register($scope);

        self::assertSame('the double', $scope->get('id'));
        self::assertSame('the application', $parent->get('id'));
    }

    /**
     * @return iterable<string, array{Closure(Container): mixed}>
     */
    public static function registrations(): iterable
    {
        yield 'set' => [static fn (Container $scope) => $scope->set('id', static fn (): string => 'real')];
        yield 'set with a value' => [static fn (Container $scope) => $scope->set('id', 'real')];
        yield 'set with null' => [static fn (Container $scope) => $scope->set('id', null)];
        yield 'array access' => [static fn (Container $scope): string => $scope['id'] = 'real'];
        yield 'bind' => [static fn (Container $scope) => $scope->bind('id', ArrayObject::class)];
        yield 'bindIf' => [static fn (Container $scope) => $scope->bindIf('id', ArrayObject::class)];
        yield 'singleton' => [static fn (Container $scope) => $scope->singleton('id', ArrayObject::class)];
        yield 'singletonIf' => [static fn (Container $scope) => $scope->singletonIf('id', ArrayObject::class)];
        yield 'lazy' => [static fn (Container $scope) => $scope->lazy('id', ArrayObject::class)];
        yield 'load' => [static fn (Container $scope): array => $scope->load(['id' => ['value' => 'real']])];
        yield 'load with a class' => [static fn (Container $scope): array => $scope->load(['id' => ArrayObject::class])];
        yield 'loadFile' => [static fn (Container $scope): array => $scope->loadFile(__DIR__ . '/ReplaceInScopesFixture/definitions.php')];
        yield 'alias' => [static function (Container $scope): void {
            $scope->set('real', 'real');
            $scope->alias('id', 'real');
        }];
        yield 'load with an alias' => [static fn (Container $scope): array => $scope->load(['real' => ['value' => 'real'], 'id' => ['alias' => 'real']])];
        yield 'twice, and read between' => [
            static function (Container $scope): void {
                $scope->bind('id', ArrayObject::class);
                $scope->get('id');
                $scope->bind('id', ArrayObject::class);
            },
        ];
    }

    /**
     * @param Closure(Container): mixed $register
     */
    #[DataProvider('registrationsUnderAnId')]
    public function test_the_replacement_wins_over_an_alias_of_the_application(Closure $register): void
    {
        $application = new Container();
        $application->set('target', 'of the application');
        $application->alias('id', 'target');
        $application->replaceInScopes('id', static fn (): string => 'replacement');

        $scope = $application->createScope();
        $register($scope);

        self::assertSame('replacement', $scope->get('id'));
        self::assertSame('of the application', $scope->get('target'));
        self::assertContains('id', $scope->getRegisteredServices());
        self::assertSame([], preg_grep('/^gacela\./', $scope->getRegisteredServices()));
    }

    /**
     * @return iterable<string, array{Closure(Container): mixed}>
     */
    public static function registrationsUnderAnId(): iterable
    {
        yield 'bind()' => [static fn (Container $scope) => $scope->bind('id', ArrayObject::class)];
        yield 'singleton()' => [static fn (Container $scope) => $scope->singleton('id', ArrayObject::class)];
        yield 'bindIf()' => [static fn (Container $scope) => $scope->bindIf('id', ArrayObject::class)];
        yield 'singletonIf()' => [static fn (Container $scope) => $scope->singletonIf('id', ArrayObject::class)];
        yield 'alias()' => [static fn (Container $scope) => $scope->alias('id', 'target')];
        yield 'a definition' => [static fn (Container $scope): array => $scope->load(['id' => ArrayObject::class])];
    }

    /**
     * `extendProviderService()` reaches what `set()` and a definition store, so
     * it reaches the double there too.
     */
    public function test_an_extension_receives_the_replacement(): void
    {
        $parent = new Container();
        $parent->set('id', static fn (): string => 'the application');
        $parent->replaceInScopes('id', static fn (): string => 'the double');

        foreach ([['id' => ['value' => static fn (): string => 'real']], null] as $definitions) {
            $scope = $parent->createScope();
            $scope->extendOwn('id', static fn (string $current): string => $current . ', extended');
            $definitions === null ? $scope->set('id', static fn (): string => 'real') : $scope->load($definitions);

            self::assertSame('the double, extended', $scope->get('id'));
        }
    }

    /**
     * To share one value would hide a bug, or make one up.
     */
    public function test_the_replacement_of_a_factory_is_one(): void
    {
        $calls = 0;
        $parent = new Container();
        $parent->replaceInScopes('id', static function () use (&$calls): string {
            return 'double ' . ++$calls;
        });
        $scope = $parent->createScope();

        $scope->set('id', $scope->factory(static fn (): string => 'real'));

        self::assertSame(['double 1', 'double 2'], [$scope->get('id'), $scope->get('id')]);
    }

    /**
     * Otherwise a test would hide that nothing provides the id.
     */
    public function test_an_id_that_no_scope_registers_is_left_alone(): void
    {
        $parent = new Container();
        $parent->set('id', static fn (): string => 'the application');
        $parent->replaceInScopes('id', static fn (): string => 'the double');
        $parent->replaceInScopes('unknown', static fn (): string => 'the double');

        $scope = $parent->createScope();

        self::assertSame('the application', $scope->get('id'));
        self::assertFalse($scope->provides('unknown'));
        self::assertSame('the application', $parent->get('id'));
    }

    /**
     * The interface of a stack can have a service too, and only that one is
     * doubled. The Provider may be the one that declares the stack.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_plugin_stack_for_the_id_stays_the_stack(bool $applicationDeclaresIt): void
    {
        $parent = new Container();
        $stackId = Container::pluginStackId(ArrayObject::class);
        if ($applicationDeclaresIt) {
            $parent->set($stackId, static fn (): string => 'declared');
        }

        $parent->replaceInScopes(ArrayObject::class, static fn (): string => 'the double');
        $scope = $parent->createScope();
        $stack = new LazyPluginStack(ArrayObject::class, [], $scope);

        $scope->set(ArrayObject::class, $stack);

        self::assertSame($stack, $scope->get($stackId));
        self::assertSame('the double', $scope->get(ArrayObject::class));
    }

    /**
     * A Provider may build the stack in a closure, and declare none before.
     *
     * @param Closure(Container, Closure): void $register
     */
    #[DataProvider('waysToRegisterAClosure')]
    public function test_a_closure_that_builds_the_stack_stays_the_stack(Closure $register): void
    {
        $parent = new Container();
        $parent->replaceInScopes(Countable::class, static fn (): string => 'the double');

        $scope = $parent->createScope();
        $stack = new LazyPluginStack(Countable::class, [], $scope);

        $register($scope, static fn (): LazyPluginStack => $stack);

        self::assertSame($stack, $scope->get(Container::pluginStackId(Countable::class)));
        self::assertSame('the double', $scope->get(Countable::class));
    }

    /**
     * @param Closure(Container, Closure): void $register
     */
    #[DataProvider('waysToRegisterAClosure')]
    public function test_a_closure_does_not_replace_a_declared_stack(Closure $register): void
    {
        $parent = new Container();
        $parent->set(Container::pluginStackId(Countable::class), static fn (): string => 'declared');
        $parent->replaceInScopes(Countable::class, static fn (): string => 'the double');

        $scope = $parent->createScope();

        $register($scope, static fn (): string => 'a service');

        self::assertSame('declared', $scope->get(Container::pluginStackId(Countable::class)));
    }

    /**
     * @return iterable<string, array{Closure(Container, Closure): void}>
     */
    public static function waysToRegisterAClosure(): iterable
    {
        yield 'set' => [static fn (Container $scope, Closure $closure) => $scope->set(Countable::class, $closure)];
        yield 'bind' => [static fn (Container $scope, Closure $closure) => $scope->bind(Countable::class, $closure)];
        yield 'singleton' => [static fn (Container $scope, Closure $closure) => $scope->singleton(Countable::class, $closure)];
    }

    /**
     * The scope forgets the alias with it, or the extension goes to the other id.
     */
    public function test_an_extension_after_an_alias_reaches_the_replacement(): void
    {
        $parent = new Container();
        $parent->replaceInScopes('id', static fn (): string => 'the double');

        $scope = $parent->createScope();
        $scope->set('real', static fn (): string => 'real');
        $scope->alias('id', 'real');

        $scope->extend('id', static fn (string $current): string => $current . ', extended');

        self::assertSame(['the double, extended', 'real'], [$scope->get('id'), $scope->get('real')]);
    }
}
