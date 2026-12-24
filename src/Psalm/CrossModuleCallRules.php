<?php

declare(strict_types=1);

namespace Gacela\Psalm;

use Gacela\StaticAnalysis\Rules\CrossModuleMethodCallAnalyser;
use Gacela\StaticAnalysis\Violation;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use Psalm\NodeTypeProvider;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_push;

/**
 * The half of the cross-module check that resolves the receiver of a method call
 * or a property access by type, for the boundary a call site never names.
 *
 * An expression handler rather than a class one: only the type known at the call
 * site says what the receiver is.
 *
 * @see CrossModuleRules for the half that matches written names
 */
final class CrossModuleCallRules implements AfterExpressionAnalysisInterface
{
    private static ?CrossModuleMethodCallAnalyser $analyser = null;

    /**
     * Null turns the rule back off, so invoking the plugin twice leaves the
     * state its latest config asked for rather than whatever a previous one set.
     */
    public static function configure(?CrossModuleSettings $settings): void
    {
        self::$analyser = $settings instanceof CrossModuleSettings
            ? new CrossModuleMethodCallAnalyser(
                $settings->rootNamespace,
                $settings->modulePathSegments,
                $settings->sharedNamespaces,
                $settings->ignoreReceivers,
                $settings->publicApiSegments,
            )
            : null;
    }

    public static function isConfigured(): bool
    {
        return self::$analyser instanceof CrossModuleMethodCallAnalyser;
    }

    public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
    {
        $analyser = self::$analyser;
        if (!$analyser instanceof CrossModuleMethodCallAnalyser) {
            return null;
        }

        $uses = self::usesIn($event->getExpr());
        if ($uses === []) {
            return null;
        }

        $source = $event->getStatementsSource();
        $callingClass = $source->getFQCLN();
        if ($callingClass === null) {
            return null;
        }

        foreach ($uses as $use) {
            ReportedIssues::report(
                self::violationsFor($use, $callingClass, $source->getNodeTypeProvider(), $event->getContext()->self),
                $use,
                $source,
            );
        }

        return null;
    }

    /**
     * The method calls and property accesses an expression stands for.
     *
     * Psalm fires no event for the property on the left of a `=`, so the
     * assignment answers for it.
     *
     * @return list<MethodCall|NullsafeMethodCall|PropertyFetch|NullsafePropertyFetch>
     */
    public static function usesIn(Expr $expr): array
    {
        return match (true) {
            $expr instanceof MethodCall,
            $expr instanceof NullsafeMethodCall,
            $expr instanceof PropertyFetch,
            $expr instanceof NullsafePropertyFetch => [$expr],
            $expr instanceof Assign => self::writtenPropertiesIn($expr->var),
            default => [],
        };
    }

    /**
     * What the rule finds, apart from the reporting -- see
     * {@see ClassRules::violationsIn()} for why the two are split.
     *
     * @param string|null $self the class `$this` stands for, which in a trait is
     *                          the one that uses it and not the calling class
     *
     * @return list<Violation>
     */
    public static function violationsFor(
        MethodCall|NullsafeMethodCall|PropertyFetch|NullsafePropertyFetch $expr,
        string $callingClass,
        NodeTypeProvider $types,
        ?string $self = null,
    ): array {
        if (!self::$analyser instanceof CrossModuleMethodCallAnalyser) {
            return [];
        }

        $receivers = self::receiverClasses($expr, $types);

        return $expr instanceof PropertyFetch || $expr instanceof NullsafePropertyFetch
            ? self::$analyser->analysePropertyAccess($callingClass, $receivers, $self)
            : self::$analyser->analyse($callingClass, $receivers, $self);
    }

    /**
     * @return list<PropertyFetch>
     */
    private static function writtenPropertiesIn(Expr $target): array
    {
        if ($target instanceof PropertyFetch) {
            return [$target];
        }

        if (!$target instanceof List_ && !$target instanceof Array_) {
            return [];
        }

        $properties = [];
        foreach ($target->items as $item) {
            if ($item instanceof ArrayItem) {
                array_push($properties, ...self::writtenPropertiesIn($item->value));
            }
        }

        return $properties;
    }

    /**
     * Empty when Psalm could not tell, which the analyser reads as "no evidence"
     * rather than "no violation to find".
     *
     * @return list<string>
     */
    private static function receiverClasses(MethodCall|NullsafeMethodCall|PropertyFetch|NullsafePropertyFetch $expr, NodeTypeProvider $types): array
    {
        $type = $types->getType($expr->var);
        if (!$type instanceof Union) {
            return [];
        }

        $classes = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TNamedObject) {
                $classes[] = $atomic->value;
            }
        }

        return $classes;
    }
}
