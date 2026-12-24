<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Psalm;

use Gacela\Psalm\CrossModuleCallRules;
use Gacela\Psalm\CrossModuleRules;
use Gacela\Psalm\CrossModuleSettings;
use Gacela\StaticAnalysis\Violation;
use GacelaTest\Unit\StaticAnalysis\Double\FakeAnalysedClass;
use GacelaTest\Unit\StaticAnalysis\Double\ParseSource;
use GacelaTest\Unit\StaticAnalysis\Rules\Fixture\CrossModule\Billing\BillingFacade;
use GacelaTest\Unit\StaticAnalysis\Rules\Fixture\CrossModule\Billing\InternalHelperFacade;
use InvalidArgumentException;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Expression;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\NodeTypeProvider;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;
use ReflectionClass;
use ReflectionProperty;
use SimpleXMLElement;

use function array_map;

/**
 * Both halves of the opt-in boundary check, driven directly.
 *
 * `CrossModuleRulesTest` proves the same through a real `vendor/bin/psalm`, but
 * that is a subprocess and invisible to coverage. Reporting stays out of reach:
 * it goes through Psalm's `IssueBuffer`, which wants a live `ProjectAnalyzer`.
 */
final class CrossModuleHandlersTest extends TestCase
{
    private const ROOT = 'App\Modules';

    /** Real classes, because whether a class is a Facade is read by reflection. */
    private const FIXTURE_ROOT = 'GacelaTest\Unit\StaticAnalysis\Rules\Fixture\CrossModule';

    private ?Config $previousConfig = null;

    protected function setUp(): void
    {
        // Cleared going in as well as coming out: the handlers keep their
        // analyser in a static, and any other test that registers the plugin
        // leaves it set. Asserting "not configured yet" is only meaningful if
        // this test put it in that state itself.
        CrossModuleRules::configure(null);
        CrossModuleCallRules::configure(null);

        // Building any psalm type reads the global config for its string-length
        // limit, and a unit test has no analysis to have initialised one.
        $instance = new ReflectionProperty(Config::class, 'instance');
        $this->previousConfig = $instance->getValue();
        $instance->setValue(null, (new ReflectionClass(Config::class))->newInstanceWithoutConstructor());
    }

    /**
     * The handlers keep their analyser in a static, because Psalm calls them
     * statically. Clearing it keeps these tests independent of their order.
     */
    protected function tearDown(): void
    {
        CrossModuleRules::configure(null);
        CrossModuleCallRules::configure(null);
        (new ReflectionProperty(Config::class, 'instance'))->setValue(null, $this->previousConfig);
    }

    #[DataProvider('rootSpellings')]
    public function test_root_spellings_preserve_both_psalm_checks(string $root): void
    {
        $this->configure($root);

        self::assertCount(1, $this->writtenViolations());
        self::assertCount(1, $this->callViolations('App\\Modules\\Billing\\Domain\\InvoiceRepository'));
    }

    public function test_a_separator_only_root_fails_when_psalm_is_configured(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('rootNamespace must name a namespace');

        $this->configure('\\');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rootSpellings(): iterable
    {
        yield 'leading separator' => ['\\App\\Modules'];
        yield 'trailing separator' => ['App\\Modules\\'];
        yield 'other case' => ['app\\modules'];
    }

    public function test_the_written_half_finds_nothing_until_it_is_configured(): void
    {
        self::assertFalse(CrossModuleRules::isConfigured());
        self::assertSame([], $this->writtenViolations());
    }

    public function test_the_written_half_reports_a_crossing_once_configured(): void
    {
        $this->configure();

        self::assertSame(['gacela.crossModuleWithoutFacade'], $this->identifiers($this->writtenViolations()));
    }

    public function test_the_written_half_allows_a_facade(): void
    {
        $this->configure(self::FIXTURE_ROOT);

        self::assertSame([], $this->writtenViolations(
            'new \\' . BillingFacade::class . '();',
            self::FIXTURE_ROOT . '\Checkout\CheckoutFactory',
        ));
    }

    public function test_the_written_half_reports_a_class_named_like_a_facade_that_is_not_one(): void
    {
        $this->configure(self::FIXTURE_ROOT);

        self::assertSame(['gacela.crossModuleWithoutFacade'], $this->identifiers($this->writtenViolations(
            'new \\' . InternalHelperFacade::class . '();',
            self::FIXTURE_ROOT . '\Checkout\CheckoutFactory',
        )));
    }

    public function test_the_call_half_finds_nothing_until_it_is_configured(): void
    {
        self::assertFalse(CrossModuleCallRules::isConfigured());
        self::assertSame([], $this->callViolations('App\Modules\Billing\Domain\InvoiceRepository'));
    }

    public function test_the_call_half_reports_a_crossing_once_configured(): void
    {
        $this->configure();

        self::assertSame(
            ['gacela.crossModuleMethodCall'],
            $this->identifiers($this->callViolations('App\Modules\Billing\Domain\InvoiceRepository')),
        );
    }

    /**
     * The receiver's classes come off the inferred type, so a union receiver is
     * several crossings to answer for.
     */
    public function test_the_call_half_reads_every_class_a_union_receiver_can_be(): void
    {
        $this->configure();

        $violations = $this->callViolations(
            'App\Modules\Billing\Domain\InvoiceRepository',
            'App\Modules\Shipping\Domain\Labels',
        );

        self::assertCount(2, $violations);
    }

    /**
     * A receiver Psalm could not type is not evidence of a violation, and
     * guessing there would turn the rule into noise.
     */
    public function test_the_call_half_says_nothing_about_an_unresolved_receiver(): void
    {
        $this->configure();

        self::assertSame([], $this->callViolations());
    }

    public function test_the_call_half_allows_a_facade_receiver(): void
    {
        $this->configure();

        self::assertSame([], $this->callViolations('App\Modules\Billing\BillingFacade'));
    }

    /**
     * In a trait `$this` is the class that uses it, here one of Billing. The
     * trait may call that class and what it holds, but no third module.
     */
    public function test_the_call_half_allows_a_trait_to_call_the_module_that_uses_it(): void
    {
        $this->configure();
        $user = 'App\Modules\Billing\Domain\InvoiceRepository';
        $held = 'App\Modules\Billing\Domain\InvoiceNumber';

        self::assertCount(2, $this->callViolations($user, $held));
        self::assertSame([], $this->callViolationsIn($user, $user, $held));
        self::assertCount(1, $this->callViolationsIn($user, $held, 'App\Modules\Stock\Domain\Shelf'));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('expressions')]
    public function test_the_uses_an_expression_stands_for(string $code, array $expected): void
    {
        $expr = (new NodeFinder())->findFirstInstanceOf(
            [ParseSource::classIn('<?php final class C { public function f() { ' . $code . '; } }')],
            Expression::class,
        );
        self::assertInstanceOf(Expression::class, $expr);

        self::assertSame($expected, array_map(
            static fn (Expr $use): string => (new Standard())->prettyPrintExpr($use),
            CrossModuleCallRules::usesIn($expr->expr),
        ));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function expressions(): iterable
    {
        yield 'call' => ['$a->run()', ['$a->run()']];
        yield 'nullsafe call' => ['$a?->run()', ['$a?->run()']];
        yield 'property' => ['$a->b', ['$a->b']];
        yield 'nullsafe property' => ['$a?->b', ['$a?->b']];
        yield 'write' => ['$a->b = $c->d', ['$a->b']];
        yield 'unpacking' => ['[$a->b, , [$x, $c->d]] = $e', ['$a->b', '$c->d']];
        yield 'write to a variable' => ['$a = $b->c', []];
        yield 'function' => ['run($a->b)', []];
    }

    public function test_the_call_half_reports_a_property_of_another_module(): void
    {
        $this->configure();
        $types = $this->createStub(NodeTypeProvider::class);
        $types->method('getType')->willReturn(new Union([new TNamedObject('App\Modules\Billing\Domain\Invoice')]));

        foreach ([new PropertyFetch(new Variable('a'), 'b'), new NullsafePropertyFetch(new Variable('a'), 'b')] as $fetch) {
            self::assertSame(['gacela.crossModulePropertyAccess'], $this->identifiers(
                CrossModuleCallRules::violationsFor($fetch, 'App\Modules\Checkout\CheckoutFactory', $types),
            ));
        }
    }

    private function configure(string $root = self::ROOT): void
    {
        $settings = CrossModuleSettings::fromPluginConfig(new SimpleXMLElement(
            '<pluginClass><crossModule rootNamespace="' . $root . '"/></pluginClass>',
        ));

        self::assertNotNull($settings);

        CrossModuleRules::configure($settings);
        CrossModuleCallRules::configure($settings);
    }

    /**
     * @return list<Violation>
     */
    private function writtenViolations(
        string $body = 'new App\Modules\Billing\Domain\InvoiceRepository();',
        string $className = 'App\Modules\Checkout\CheckoutFactory',
    ): array {
        $source = "<?php\nfinal class CheckoutFactory\n{\n    public function create()\n    {\n" . $body . "\n    }\n}";

        return CrossModuleRules::violationsIn(
            ParseSource::classIn($source),
            new FakeAnalysedClass($className),
        );
    }

    /**
     * @return list<Violation>
     */
    private function callViolations(string ...$receiverClasses): array
    {
        return $this->callViolationsIn(null, ...$receiverClasses);
    }

    /**
     * @return list<Violation>
     */
    private function callViolationsIn(?string $self, string ...$receiverClasses): array
    {
        $call = (new NodeFinder())->findFirstInstanceOf(
            [ParseSource::classIn('<?php final class C { public function f() { return $this->dep->run(); } }')],
            MethodCall::class,
        );
        self::assertInstanceOf(MethodCall::class, $call);

        $types = $this->createStub(NodeTypeProvider::class);
        $types->method('getType')->willReturn(
            $receiverClasses === []
                ? null
                : new Union(array_map(static fn (string $c): TNamedObject => new TNamedObject($c), $receiverClasses)),
        );

        return CrossModuleCallRules::violationsFor($call, 'App\Modules\Checkout\CheckoutFactory', $types, $self);
    }

    /**
     * @param list<Violation> $violations
     *
     * @return list<string>
     */
    private function identifiers(array $violations): array
    {
        return array_map(static fn (Violation $v): string => $v->identifier, $violations);
    }
}
