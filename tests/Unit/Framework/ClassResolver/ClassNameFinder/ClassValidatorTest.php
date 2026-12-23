<?php

declare(strict_types=1);

namespace GacelaTest\Unit\Framework\ClassResolver\ClassNameFinder;

use Gacela\Framework\ClassResolver\ClassNameFinder\ClassValidator;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ClassValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        ClassValidator::resetCache();
    }

    public function test_returns_true_for_existing_class(): void
    {
        $validator = new ClassValidator();

        self::assertTrue($validator->isClassNameValid(stdClass::class));
    }

    public function test_returns_false_for_missing_class(): void
    {
        $validator = new ClassValidator();

        self::assertFalse($validator->isClassNameValid('GacelaTest\\Does\\Not\\Exist'));
    }

    public function test_repeated_lookups_are_memoized(): void
    {
        $validator = new ClassValidator();

        $first = $validator->isClassNameValid('GacelaTest\\Memoized\\Missing');
        $second = $validator->isClassNameValid('GacelaTest\\Memoized\\Missing');

        self::assertFalse($first);
        self::assertSame($first, $second);
    }

    /**
     * The file of the class ran without declaring it, and a second run would end
     * the process. No reset can change that, and no other spelling of the name.
     */
    public function test_a_file_without_the_class_is_not_asked_for_again(): void
    {
        $asked = 0;
        $spy = static function (string $class) use (&$asked): void {
            $asked += strcasecmp($class, 'GacelaTest\Renamed\ShopFactory') === 0 ? 1 : 0;
        };
        spl_autoload_register($spy);

        try {
            ClassValidator::rememberFileWithoutClass('GacelaTest\Renamed\ShopFactory');
            ClassValidator::resetCache();

            self::assertFalse((new ClassValidator())->isClassNameValid('\GacelaTest\renamed\ShopFactory'));
        } finally {
            spl_autoload_unregister($spy);
        }

        self::assertSame(0, $asked);
    }

    public function test_memoized_lookup_does_not_retrigger_the_autoloader(): void
    {
        $attempts = 0;
        $spy = static function (string $class) use (&$attempts): void {
            if ($class === 'GacelaTest\Spy\MissingClass') {
                ++$attempts;
            }
        };
        spl_autoload_register($spy);

        try {
            $validator = new ClassValidator();
            $validator->isClassNameValid('GacelaTest\Spy\MissingClass');
            $validator->isClassNameValid('GacelaTest\Spy\MissingClass');
        } finally {
            spl_autoload_unregister($spy);
        }

        self::assertSame(1, $attempts);
    }
}
