<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Framework\ClassResolver\DocBlockService;

use Gacela\Framework\ClassResolver\DocBlockService\MissingClassDefinitionException;
use PHPUnit\Framework\TestCase;

final class MissingClassDefinitionExceptionTest extends TestCase
{
    public function test_shows_the_attribute_on_the_class_that_needs_it(): void
    {
        $message = MissingClassDefinitionException::missingDefinition('App\\Wallet\\WalletCommand', 'getFacade', 'WalletFacade')
            ->getMessage();

        self::assertStringContainsString('for the method `getFacade()` (Found: `WalletFacade`).', $message);
        self::assertStringContainsString('Class: `App\\Wallet\\WalletCommand`', $message);
        self::assertStringContainsString("   #[ServiceMap(method: 'getFacade', className: TheReturnedClass::class)]\n   final class WalletCommand\n", $message);
    }

    public function test_does_not_recommend_the_docblock_that_is_deprecated(): void
    {
        $message = MissingClassDefinitionException::missingDefinition('WalletCommand', 'getFacade', '')->getMessage();

        self::assertStringContainsString("final class WalletCommand\n", $message);
        self::assertStringNotContainsString('@method', $message);
        self::assertStringNotContainsString('Found', $message);
    }
}
