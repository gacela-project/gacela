<?php

declare(strict_types=1);

namespace Gacela\Psalm\Issue;

use Psalm\Issue\PluginIssue;

/**
 * A `#[ServiceMap]` accessor that the class never calls.
 *
 * One class per rule so a consumer can suppress this one on its own:
 *
 * ```xml
 * <PluginIssue name="GacelaServiceMapUnused" errorLevel="suppress"/>
 * ```
 */
final class GacelaServiceMapUnused extends PluginIssue
{
}
