<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis\Rules;

use Gacela\StaticAnalysis\Rules\ServiceMapMissingAnalyser;
use Gacela\StaticAnalysis\Violation;
use GacelaTest\Unit\StaticAnalysis\Double\FakeAnalysedClass;
use GacelaTest\Unit\StaticAnalysis\Double\ParseSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function sprintf;

final class ServiceMapMissingAnalyserTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function proseDocblocks(): iterable
    {
        yield 'one-line prose' => ['/** The @method tag names the accessor for the IDE. */'];
        yield 'prose beside a declared tag' => ["/**\n * The @method tag names the accessor.\n * @method WalletFacade getFacade()\n */"];
    }

    #[DataProvider('proseDocblocks')]
    public function test_prose_does_not_name_an_accessor_under_either_host(string $docblock): void
    {
        $source = '<?php namespace App\Wallet; use Gacela\Framework\ServiceResolverAwareTrait;'
            . ' use Gacela\Framework\ServiceResolver\ServiceMap; ' . $docblock
            . " #[ServiceMap(method: 'getFacade', className: WalletFacade::class)]"
            . ' final class WalletCommand { use ServiceResolverAwareTrait; }';
        $analyser = new ServiceMapMissingAnalyser();
        $class = new FakeAnalysedClass('App\Wallet\WalletCommand');

        foreach ([ParseSource::classInAsPhpStanResolves($source), ParseSource::classInWithNameAttributes($source)] as $node) {
            self::assertSame([], $analyser->analyse($node, $class));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function methodTagForms(): iterable
    {
        yield 'one-line' => ['/** @method WalletFacade getFacade() */'];
        yield 'static' => ['/** @method static WalletFacade getFacade() */'];
        yield 'without parameter list' => ['/** @method WalletFacade getFacade */'];
        yield 'multiline' => ["/**\n * @method WalletFacade getFacade()\n */"];
        yield 'without leading star' => ["/**\n @method WalletFacade getFacade()\n */"];
    }

    #[DataProvider('methodTagForms')]
    public function test_real_method_tag_positions_still_name_accessors(string $docblock): void
    {
        $source = '<?php namespace App\Wallet; use Gacela\Framework\ServiceResolverAwareTrait; '
            . $docblock . ' final class WalletCommand { use ServiceResolverAwareTrait; }';
        $violations = $this->analyse($source);

        self::assertCount(1, $violations);
        self::assertStringContainsString('getFacade()', $violations[0]->message);
    }

    public function test_a_method_docblock_without_the_attribute_is_reported(): void
    {
        $violations = $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                /** @method WalletFacade getFacade() */
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        );

        self::assertCount(1, $violations);
        self::assertSame(
            'App\Wallet\WalletCommand::getFacade() is resolved from its @method docblock, '
            . 'which is deprecated and removed in 3.0',
            $violations[0]->message,
        );
        self::assertSame('gacela.serviceMapMissing', $violations[0]->identifier);
    }

    /**
     * The type is repeated as the docblock spells it. The suggested line goes
     * back into the file it came from, where the import that makes the short
     * name resolve is the very reason the fallback worked -- qualifying it here
     * would produce a name that file cannot resolve any better.
     */
    public function test_the_tip_is_the_attribute_to_paste(): void
    {
        $violations = $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                /** @method WalletFacade getFacade() */
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        );

        self::assertSame(
            "Declare it with #[ServiceMap(method: 'getFacade', className: WalletFacade::class)].",
            $violations[0]->tip,
        );
    }

    public function test_the_attribute_silences_the_accessor_it_declares(): void
    {
        self::assertSame([], $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                use Gacela\Framework\ServiceResolver\ServiceMap;
                /** @method WalletFacade getFacade() */
                #[ServiceMap(method: 'getFacade', className: WalletFacade::class)]
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        ));
    }

    /**
     * `method` is the attribute's first parameter, so a positional declaration
     * is the same declaration. Reading only named arguments would report a
     * class that is already migrated.
     */
    public function test_a_positional_attribute_declares_the_accessor_too(): void
    {
        self::assertSame([], $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                use Gacela\Framework\ServiceResolver\ServiceMap;
                /** @method WalletFacade getFacade() */
                #[ServiceMap('getFacade', WalletFacade::class)]
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        ));
    }

    /**
     * The attribute is repeatable and one class commonly declares several
     * accessors. Only the undeclared one is reported.
     */
    public function test_only_the_accessor_the_attributes_do_not_cover_is_reported(): void
    {
        $violations = $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                use Gacela\Framework\ServiceResolver\ServiceMap;
                /**
                 * @method WalletFacade getFacade()
                 * @method WalletRepository getRepository()
                 */
                #[ServiceMap(method: 'getFacade', className: WalletFacade::class)]
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        );

        self::assertCount(1, $violations);
        self::assertStringContainsString('getRepository()', $violations[0]->message);
    }

    /**
     * Every undeclared accessor is reported, not the first one -- a class
     * migrates accessor by accessor, and a report that stopped at one would
     * send you back for the rest.
     */
    public function test_every_undeclared_accessor_is_reported(): void
    {
        $violations = $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                /**
                 * @method WalletFacade getFacade()
                 * @method WalletRepository getRepository()
                 */
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        );

        self::assertCount(2, $violations);
        self::assertStringContainsString('getFacade()', $violations[0]->message);
        self::assertStringContainsString('getRepository()', $violations[1]->message);
    }

    /**
     * Every attribute is read, not the first: declaring two accessors is the
     * ordinary shape of a migrated class.
     */
    public function test_every_attribute_declares_its_accessor(): void
    {
        self::assertSame([], $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                use Gacela\Framework\ServiceResolver\ServiceMap;
                /**
                 * @method WalletFacade getFacade()
                 * @method WalletRepository getRepository()
                 */
                #[ServiceMap(method: 'getFacade', className: WalletFacade::class)]
                #[ServiceMap(method: 'getRepository', className: WalletRepository::class)]
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        ));
    }

    /**
     * Named arguments may be written in any order, so `method:` is found by its
     * name rather than by where it sits.
     */
    public function test_the_named_arguments_may_be_written_in_either_order(): void
    {
        self::assertSame([], $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                use Gacela\Framework\ServiceResolver\ServiceMap;
                /** @method WalletFacade getFacade() */
                #[ServiceMap(className: WalletFacade::class, method: 'getFacade')]
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        ));
    }

    /**
     * `className` takes a string, so it may be written as a plain one rather
     * than `::class`. Written first, it is still not the method name -- reading
     * whichever argument happens to be a string would file the accessor under a
     * class name and report the class as unmigrated.
     */
    public function test_a_string_class_name_written_first_is_not_the_method_name(): void
    {
        self::assertSame([], $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                use Gacela\Framework\ServiceResolver\ServiceMap;
                /** @method WalletFacade getFacade() */
                #[ServiceMap(className: 'App\Wallet\WalletFacade', method: 'getFacade')]
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        ));
    }

    /**
     * A real method is skipped, and the walk continues: an undeclared accessor
     * after it is still reported. Skipping by leaving the loop would hide
     * whatever the class documents next.
     */
    public function test_a_real_method_does_not_end_the_walk(): void
    {
        $violations = $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                /**
                 * @method WalletFacade getFacade()
                 * @method WalletRepository getRepository()
                 */
                final class WalletCommand {
                    use ServiceResolverAwareTrait;
                    public function getFacade(): WalletFacade { return new WalletFacade(); }
                }
                PHP,
        );

        self::assertCount(1, $violations);
        self::assertStringContainsString('getRepository()', $violations[0]->message);
    }

    /**
     * `__call()` is only reached for a method the class does not have, so a
     * declared one is never resolved from the docblock -- its `@method` tag is
     * documentation, and reporting it would be advice with nothing to fix.
     */
    public function test_a_real_method_is_not_resolved_from_the_docblock(): void
    {
        self::assertSame([], $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                /** @method WalletFacade getFacade() */
                final class WalletCommand {
                    use ServiceResolverAwareTrait;
                    public function getFacade(): WalletFacade { return new WalletFacade(); }
                }
                PHP,
        ));
    }

    /**
     * The trait is what routes an unknown method into the deprecated resolver.
     * Without it the class has its own `__call`, or none, and either way this
     * rule has nothing to say -- it runs inside every consumer's build, where
     * `@method` on a non-Gacela class is an ordinary thing to write.
     */
    public function test_a_class_not_using_the_trait_is_not_checked(): void
    {
        self::assertSame([], $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                /** @method WalletFacade getFacade() */
                final class WalletCommand {}
                PHP,
        ));
    }

    public function test_a_class_without_a_docblock_is_not_checked(): void
    {
        self::assertSame([], $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        ));
    }

    /**
     * The parameter list is optional in what the resolver accepts -- it matches
     * the name at a word boundary -- so a tag written without one resolves at
     * runtime and has to be reported here too. Requiring it would make the rule
     * quietly pass a class that is not ready.
     */
    public function test_a_method_tag_without_a_parameter_list_is_still_reported(): void
    {
        $violations = $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                /** @method WalletFacade getFacade */
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        );

        self::assertCount(1, $violations);
        self::assertStringContainsString('getFacade()', $violations[0]->message);
    }

    /**
     * A tag with no return type states nothing to declare, so there is no
     * attribute to suggest and it is left alone rather than reported without a
     * correction.
     */
    public function test_a_method_tag_without_a_type_is_left_alone(): void
    {
        self::assertSame([], $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                /** @method getFacade() */
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        ));
    }

    /**
     * Psalm leaves the short name on the node and puts the qualified one on a
     * `resolvedName` attribute; PHPStan rewrites the node. Reading only
     * `toString()` matches the trait under one host and nothing under the
     * other.
     */
    public function test_the_trait_is_recognised_under_both_hosts(): void
    {
        $php = <<<'PHP'
            <?php
            namespace App\Wallet;
            use Gacela\Framework\ServiceResolverAwareTrait;
            /** @method WalletFacade getFacade() */
            final class WalletCommand { use ServiceResolverAwareTrait; }
            PHP;

        $analyser = new ServiceMapMissingAnalyser();
        $class = new FakeAnalysedClass('App\Wallet\WalletCommand');

        self::assertCount(1, $analyser->analyse(ParseSource::classInAsPhpStanResolves($php), $class));
        self::assertCount(1, $analyser->analyse(ParseSource::classInWithNameAttributes($php), $class));
    }

    /**
     * A trait of the consumer's own that happens to be imported alongside is
     * not the one that resolves pillars.
     */
    public function test_another_trait_does_not_stand_in_for_the_resolver(): void
    {
        self::assertSame([], $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use App\Wallet\ServiceResolverAwareTrait;
                /** @method WalletFacade getFacade() */
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        ));
    }

    /**
     * A tip is only worth printing if pasting it works. `A|B::class` even
     * parses -- as a bitwise or of a constant and a string -- so suggesting it
     * would fail when the attribute is read rather than when it is written,
     * which is the worst place to find out. `migrate:service-map` writes what
     * this reports, so the same guard keeps a codemod from producing it.
     *
     * @param non-empty-string $type
     */
    #[DataProvider('undeclarableTypeProvider')]
    public function test_a_type_that_cannot_be_written_as_a_class_constant_is_not_reported(string $type): void
    {
        $violations = $this->analyse(sprintf(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                /** @method %s getFacade() */
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
            $type,
        ));

        self::assertSame([], $violations, $type);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function undeclarableTypeProvider(): iterable
    {
        yield 'union' => ['WalletFacade|OtherFacade'];
        yield 'intersection' => ['WalletFacade&Countable'];
        yield 'nullable' => ['?WalletFacade'];
        yield 'generic' => ['array<WalletFacade>'];
        yield 'self' => ['self'];
        yield 'static' => ['static'];
        yield 'scalar' => ['string'];
    }

    /**
     * A class commonly documents several accessors and only one of them is
     * undeclarable. Stopping at it would drop every accessor written after it,
     * so the class would read as half-migrated with nothing saying why.
     */
    public function test_an_undeclarable_type_does_not_hide_the_accessors_after_it(): void
    {
        $violations = $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                /**
                 * @method WalletFacade|OtherFacade getFacade()
                 * @method WalletFactory getFactory()
                 */
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        );

        self::assertCount(1, $violations);
        self::assertStringContainsString('getFactory()', $violations[0]->message);
    }

    /**
     * The reserved names are matched case-insensitively and past a leading
     * backslash: PHP accepts `Self` for `self`, and the pattern above admits a
     * leading `\` that would otherwise smuggle `\string` through as a class.
     *
     * @param non-empty-string $type
     */
    #[DataProvider('reservedNameSpellingProvider')]
    public function test_a_reserved_name_is_rejected_however_it_is_spelled(string $type): void
    {
        self::assertSame([], $this->analyse(sprintf(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                /** @method %s getFacade() */
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
            $type,
        )), $type);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reservedNameSpellingProvider(): iterable
    {
        yield 'capitalised self' => ['Self'];
        yield 'uppercase scalar' => ['STRING'];
        yield 'leading backslash' => ['\string'];
    }

    /**
     * The guard must not swallow the ordinary cases it sits next to.
     */
    public function test_a_qualified_class_name_is_still_reported(): void
    {
        $violations = $this->analyse(
            <<<'PHP'
                <?php
                namespace App\Wallet;
                use Gacela\Framework\ServiceResolverAwareTrait;
                /** @method \App\Other\WalletFacade getFacade() */
                final class WalletCommand { use ServiceResolverAwareTrait; }
                PHP,
        );

        self::assertCount(1, $violations);
        self::assertStringContainsString('\App\Other\WalletFacade::class', (string)$violations[0]->tip);
    }

    /**
     * The runtime reads Gacela's attribute and no other of that name.
     */
    public function test_another_attribute_named_service_map_declares_nothing(): void
    {
        $source = '<?php namespace App\Wallet; use App\Maps\ServiceMap; use Gacela\Framework\ServiceResolverAwareTrait;'
            . ' /** @method WalletFacade getFacade() */'
            . " #[ServiceMap(method: 'getFacade', className: WalletFacade::class)]"
            . ' final class WalletCommand { use ServiceResolverAwareTrait; }';
        $analyser = new ServiceMapMissingAnalyser();
        $class = new FakeAnalysedClass('App\Wallet\WalletCommand');

        foreach ([ParseSource::classInAsPhpStanResolves($source), ParseSource::classInWithNameAttributes($source)] as $node) {
            self::assertCount(1, $analyser->analyse($node, $class));
        }
    }

    /**
     * A name the analysis cannot read can be any accessor, so nothing is
     * reported: following the report would declare one twice.
     */
    #[DataProvider('constantMethodNames')]
    public function test_the_method_name_can_be_a_constant_of_the_class(string $reference, int $violations): void
    {
        self::assertCount($violations, $this->analyse(
            '<?php namespace App\Wallet; use Gacela\Framework\ServiceResolver\ServiceMap; use Gacela\Framework\ServiceResolverAwareTrait;'
            . ' /** @method WalletFacade getFacade() */'
            . sprintf(' #[ServiceMap(method: %s, className: WalletFacade::class)]', $reference)
            . " final class WalletCommand { use ServiceResolverAwareTrait; const OTHER = 'getOther', FACADE = 'getFacade'; const INDIRECT = self::FACADE; }",
        ));
    }

    /**
     * The attribute covers one accessor, the one that returns its class.
     */
    public function test_an_unreadable_name_hides_only_the_accessor_that_returns_its_class(): void
    {
        $source = '<?php namespace App\Wallet; use Gacela\Framework\ServiceResolver\ServiceMap; use Gacela\Framework\ServiceResolverAwareTrait;'
            . ' /** @method WalletFacade getFacade()' . "\n" . ' * @method WalletFactory getFactory() */'
            . ' #[ServiceMap(method: Names::FACADE, className: %s)]'
            . ' final class WalletCommand { use ServiceResolverAwareTrait; }';
        $analyser = new ServiceMapMissingAnalyser();

        foreach ([ParseSource::classInAsPhpStanResolves(...), ParseSource::classInWithNameAttributes(...)] as $parse) {
            self::assertSame(['getFactory' => 'WalletFactory'], $analyser->missingAccessors($parse(sprintf($source, 'WalletFacade::class'))));
            self::assertSame([], $analyser->missingAccessors($parse(sprintf($source, 'Other::class'))));
            self::assertSame([], $analyser->missingAccessors($parse(sprintf($source, "'App\\Wallet\\WalletFacade'"))));
        }
    }

    public function test_the_class_can_name_itself_to_reach_its_constant(): void
    {
        $source = '<?php namespace App\Wallet; use Gacela\Framework\ServiceResolver\ServiceMap; use Gacela\Framework\ServiceResolverAwareTrait;'
            . ' /** @method WalletFacade getFacade()' . "\n" . ' * @method WalletFactory getFactory() */'
            . ' #[ServiceMap(method: WalletCommand::FACADE, className: WalletFacade::class)]'
            . " final class WalletCommand { use ServiceResolverAwareTrait; const FACADE = 'getFacade'; }";

        foreach ([ParseSource::classInAsPhpStanResolves($source), ParseSource::classInWithNameAttributes($source)] as $node) {
            self::assertSame(['getFactory' => 'WalletFactory'], (new ServiceMapMissingAnalyser())->missingAccessors($node));
        }
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function constantMethodNames(): iterable
    {
        yield 'self' => ['self::FACADE', 0];
        yield 'static, in capitals' => ['STATIC::FACADE', 0];
        yield 'a constant that names another method' => ['self::OTHER', 1];
        yield 'a constant that holds another constant' => ['self::INDIRECT', 0];
        yield 'a global constant' => ['FACADE', 0];
        yield 'a concatenation' => ["'get' . 'Facade'", 0];
        yield 'a constant of another class' => ['Names::FACADE', 0];
        yield 'an inherited constant' => ['self::INHERITED', 0];
    }

    /**
     * @return list<Violation>
     */
    private function analyse(string $php): array
    {
        return (new ServiceMapMissingAnalyser())->analyse(
            ParseSource::classInAsPhpStanResolves($php),
            new FakeAnalysedClass('App\Wallet\WalletCommand'),
        );
    }
}
