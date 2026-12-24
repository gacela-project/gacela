<?php

declare(strict_types=1);

namespace Gacela\Psalm\Issue;

use Psalm\Issue\PluginIssue;

/**
 * A property read or written on a value whose type belongs to another module.
 *
 * One class per rule so a consumer can suppress this one on its own:
 *
 * ```xml
 * <PluginIssue name="GacelaCrossModulePropertyAccess" errorLevel="suppress"/>
 * ```
 */
final class GacelaCrossModulePropertyAccess extends PluginIssue
{
}
