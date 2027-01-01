<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Framework\Attribute\Providers;

use Closure;
use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\Provides;

final class ProviderWithInvokables extends AbstractProvider
{
    #[Provides('handler')]
    public function handler(): InvokableService
    {
        return new InvokableService();
    }

    #[Provides('closure')]
    public function closure(): Closure
    {
        return static fn (): int => 42;
    }
}
