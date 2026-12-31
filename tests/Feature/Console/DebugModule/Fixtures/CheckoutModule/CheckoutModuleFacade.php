<?php

declare(strict_types=1);

namespace GacelaTest\Feature\Console\DebugModule\Fixtures\CheckoutModule;

use Gacela\Framework\AbstractFacade;
use GacelaTest\Feature\Console\DebugModule\Fixtures\CheckoutModule\Transfer\OrderSummary;

/**
 * @extends AbstractFacade<CheckoutModuleFactory>
 */
final class CheckoutModuleFacade extends AbstractFacade
{
    public function placeOrder(int $customerId, string $currency = '<info>'): ?OrderSummary
    {
        return $customerId > 0 && $currency !== '' ? new OrderSummary() : null;
    }
}
