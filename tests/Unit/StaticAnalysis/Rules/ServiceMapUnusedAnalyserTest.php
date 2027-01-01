<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis\Rules;

use Gacela\StaticAnalysis\Rules\ServiceMapUnusedAnalyser;
use Gacela\StaticAnalysis\Violation;
use GacelaTest\Unit\StaticAnalysis\Double\FakeAnalysedClass;
use GacelaTest\Unit\StaticAnalysis\Double\ParseSource;
use GacelaTest\Unit\StaticAnalysis\Rules\Fixture\ServiceMapUnused\CalledByParent;
use GacelaTest\Unit\StaticAnalysis\Rules\Fixture\ServiceMapUnused\CalledByTrait;
use GacelaTest\Unit\StaticAnalysis\Rules\Fixture\ServiceMapUnused\NeverCalls;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

use function file_get_contents;
use function sprintf;

final class ServiceMapUnusedAnalyserTest extends TestCase
{
    public function test_an_accessor_that_nothing_calls_is_reported_at_its_attribute(): void
    {
        $violations = $this->analyseFixture(NeverCalls::class);

        self::assertCount(1, $violations);
        self::assertSame('gacela.serviceMapUnused', $violations[0]->identifier);
        self::assertSame(NeverCalls::class . ' declares getFacade() with #[ServiceMap] and never calls it', $violations[0]->message);
        self::assertSame('Remove the attribute.', $violations[0]->tip);
        self::assertSame(10, $violations[0]->node?->getStartLine());
    }

    public function test_a_call_in_a_parent_counts(): void
    {
        self::assertSame([], $this->analyseFixture(CalledByParent::class));
    }

    public function test_a_call_in_a_trait_counts(): void
    {
        self::assertSame([], $this->analyseFixture(CalledByTrait::class));
    }

    #[DataProvider('bodiesThatUseIt')]
    public function test_a_use_in_the_class_counts(string $body): void
    {
        self::assertSame([], $this->analyseBody($body));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bodiesThatUseIt(): iterable
    {
        yield 'a call' => ['return $this->getFacade();'];
        yield 'another casing' => ['return $this->GETFACADE();'];
        yield 'a nullsafe call' => ['return $this?->getFacade();'];
        yield 'in a closure' => ['return fn () => $this->getFacade()->charge();'];
        yield 'a first-class callable' => ['return $this->getFacade(...);'];
        yield 'a callable array' => ["return [\$this, 'getFacade'];"];
        yield 'self' => ['return self::getFacade();'];
        yield 'static' => ['return static::getFacade();'];
        yield 'a static call with a computed name' => ['return static::{$name}();'];
        yield 'the magic method itself' => ['return $this->__call($name, []);'];
        yield 'a callable array with a variable' => ['return [$this, $name]();'];
        yield 'a callable array with an interpolated name' => ['return call_user_func([$this, "get{$name}"]);'];
        yield 'a callable array with a concatenation' => ['return call_user_func([$this, "get" . "Facade"]);'];
        yield 'an included template' => ['return include $name;'];
        yield 'a computed name' => ['return $this->{$name}();'];
    }

    public function test_a_call_of_another_accessor_does_not_count(): void
    {
        self::assertCount(1, $this->analyseBody('return $this->getConfig();'));
    }

    #[DataProvider('attributesLeftAlone')]
    public function test_an_attribute_it_cannot_judge_is_left_alone(string $attribute): void
    {
        self::assertSame([], $this->analyseBody('return null;', $attribute));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function attributesLeftAlone(): iterable
    {
        yield 'a constant as the name' => ['\Gacela\Framework\ServiceResolver\ServiceMap(method: self::NAME, className: X::class)'];
        yield 'another attribute' => ['\App\ServiceMap(method: "getFacade", className: X::class)'];
    }

    public function test_a_positional_name_is_read(): void
    {
        self::assertCount(1, $this->analyseBody('return null;', '\Gacela\Framework\ServiceResolver\ServiceMap("getFacade", X::class)'));
    }

    public function test_a_name_made_of_digits_does_not_stop_the_run(): void
    {
        self::assertCount(1, $this->analyseBody('return null;', '\Gacela\Framework\ServiceResolver\ServiceMap("123", X::class)'));
    }

    public function test_each_attribute_of_one_accessor_is_reported(): void
    {
        $attribute = '\Gacela\Framework\ServiceResolver\ServiceMap("getFacade", X::class)';

        self::assertCount(2, $this->analyseBody('return null;', $attribute . ', ' . $attribute));
    }

    public function test_an_array_that_is_no_callable_does_not_count(): void
    {
        self::assertCount(1, $this->analyseBody('return [$name, $name, $name];'));
        self::assertCount(1, $this->analyseBody('return [$name, $name];'));
    }

    public function test_a_class_that_cannot_be_loaded_is_left_alone(): void
    {
        self::assertSame([], $this->analyseBody('return null;', class: 'App\NotLoadable'));
    }

    /**
     * @return list<Violation>
     */
    private function analyseBody(
        string $body,
        string $attribute = '\Gacela\Framework\ServiceResolver\ServiceMap(method: "getFacade", className: X::class)',
        string $class = NeverCalls::class,
    ): array {
        $source = sprintf('<?php #[%s] final class Any { public function run($name = "") { %s } }', $attribute, $body);

        return (new ServiceMapUnusedAnalyser())->analyse(
            ParseSource::classInWithNameAttributes($source),
            new FakeAnalysedClass($class),
        );
    }

    /**
     * @param class-string $class
     *
     * @return list<Violation>
     */
    private function analyseFixture(string $class): array
    {
        $source = (string)file_get_contents((string)(new ReflectionClass($class))->getFileName());

        return (new ServiceMapUnusedAnalyser())->analyse(
            ParseSource::classInWithNameAttributes($source),
            new FakeAnalysedClass($class),
        );
    }
}
