<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Console\Domain\ModuleGraph;

use Gacela\Console\Domain\AllAppModules\AppModule;
use Gacela\Console\Domain\ModuleGraph\GraphDiffResult;
use Gacela\Console\Domain\ModuleGraph\ModuleNeighbourhood;
use Gacela\StaticAnalysis\ModuleRules\ModuleRuleViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * Around Billing in a shop: Cart and Report use it, it uses Customer, and Blog
 * has nothing to do with it.
 */
final class ModuleNeighbourhoodTest extends TestCase
{
    private const GRAPH = [
        'App\Billing' => ['App\Customer'],
        'App\Blog' => ['App\Customer'],
        'App\Cart' => ['App\Billing', 'App\Customer'],
        'App\Customer' => [],
        'App\Report' => ['App\Billing', 'App\Blog'],
    ];

    /**
     * @param array<string, list<string>> $expected
     */
    #[DataProvider('graphs')]
    public function test_the_graph_holds_the_module_with_all_its_edges_and_its_users_with_that_edge(string $filter, array $expected): void
    {
        self::assertSame($expected, $this->around($filter)->graph(self::GRAPH));
    }

    /**
     * @return iterable<string, array{string, array<string, list<string>>}>
     */
    public static function graphs(): iterable
    {
        yield 'used and using' => ['Billing', [
            'App\Billing' => ['App\Customer'],
            'App\Cart' => ['App\Billing'],
            'App\Report' => ['App\Billing'],
        ]];
        yield 'nobody uses it' => ['App/Cart', ['App\Cart' => ['App\Billing', 'App\Customer']]];
        yield 'two modules' => ['App\B', [
            'App\Billing' => ['App\Customer'],
            'App\Blog' => ['App\Customer'],
            'App\Cart' => ['App\Billing'],
            'App\Report' => ['App\Billing', 'App\Blog'],
        ]];
        yield 'no match' => ['Bilding', []];
        yield 'everything' => ['', self::GRAPH];
    }

    public function test_a_cycle_counts_when_the_module_is_in_it(): void
    {
        $with = ['App\Billing', 'App\Cart'];

        self::assertSame([$with], $this->around('Billing')->cycles([['App\Blog', 'App\Customer'], $with]));
    }

    public function test_a_forbidden_dependency_counts_from_either_end(): void
    {
        $from = new ModuleRuleViolation('App\Billing', 'App\Customer', 'reviewed');
        $to = new ModuleRuleViolation('App\Cart', 'App\Billing', 'reviewed');
        $other = new ModuleRuleViolation('App\Blog', 'App\Customer', 'reviewed');

        self::assertSame([$from, $to], $this->around('Billing')->violations([$from, $other, $to]));
    }

    /**
     * Cart started to use Billing, and Old stopped. Neither is new or removed,
     * only the matched module can be.
     */
    #[DataProvider('filtersForBilling')]
    public function test_only_the_module_itself_is_new_or_removed(string $filter): void
    {
        $edges = [['from' => 'App\Cart', 'to' => 'App\Billing']];
        $diff = new GraphDiffResult(['App\Billing', 'App\Cart'], ['App\Old', 'App\BillingOld', 'App\Billing'], $edges, $edges);

        $asked = $this->around($filter)->diff($diff, $filter);

        self::assertSame(['App\Billing'], $asked->addedModules);
        self::assertContains('App\Billing', $asked->removedModules);
        self::assertNotContains('App\Old', $asked->removedModules);
        self::assertSame($edges, $asked->addedEdges);
        self::assertSame($edges, $asked->removedEdges);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function filtersForBilling(): iterable
    {
        yield 'its name' => ['Billing'];
        yield 'a path that ends in a separator' => ['App/Billing/'];
    }

    public function test_a_name_that_matches_nothing_is_empty(): void
    {
        self::assertTrue($this->around('Bilding')->isEmpty());
        self::assertFalse($this->around('Billing')->isEmpty());
    }

    private function around(string $filter): ModuleNeighbourhood
    {
        return ModuleNeighbourhood::of($filter, array_map(
            static fn (string $name): AppModule => new AppModule($name, substr($name, 4), $name . '\\' . substr($name, 4) . 'Facade'),
            array_keys(self::GRAPH),
        ));
    }
}
