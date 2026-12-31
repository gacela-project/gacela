<?php

declare(strict_types=1);

namespace Gacela\Framework\Attribute;

use Attribute;

/**
 * Marks a class, interface or enum as part of its module's public API, next to
 * its Facade: DTOs, enums, value objects, plugin contracts, events.
 *
 * ```php
 * use Gacela\Framework\Attribute\PublicApi;
 *
 * #[PublicApi]
 * final class InvoiceRecord
 * {
 *     // ...
 * }
 * ```
 *
 * Another module may then hold this type, name it, call its methods and use its
 * properties without going through the Facade, and the cross-module rules stop
 * reporting it ({@see \Gacela\StaticAnalysis\Rules\CrossModuleViaFacadeAnalyser},
 * {@see \Gacela\StaticAnalysis\Rules\CrossModuleMethodCallAnalyser}).
 *
 * It does not allow the dependency itself: `DeclaredModuleDependencyAnalyser`
 * and `debug:graph --check` still apply `module-rules.json`.
 *
 * `TARGET_CLASS` also permits traits, where the attribute has no effect.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class PublicApi
{
}
