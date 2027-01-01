<?php

declare(strict_types=1);

namespace Gacela\PHPStan\Rules;

use Gacela\StaticAnalysis\Rules\ServiceMapUnusedAnalyser;

/**
 * @see ServiceMapUnusedAnalyser for what is checked and why
 */
final class ServiceMapUnusedRule extends InClassAnalyserRule
{
    public function __construct()
    {
        parent::__construct(new ServiceMapUnusedAnalyser());
    }
}
