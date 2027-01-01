<?php

declare(strict_types=1);

namespace GacelaTest\Integration\Psalm;

final class ServiceMapUnusedPluginTest extends PsalmFixtureTestCase
{
    public function test_an_unused_accessor_is_reported_at_its_attribute(): void
    {
        $this->skipIfPsalmCannotRun($this->analyseFixture());

        $errors = $this->errorsIn('NeverCalls.php');

        self::assertStringContainsString('GacelaServiceMapUnused', $errors);
        self::assertStringContainsString('NeverCalls.php:10:', $errors);
    }

    public function test_a_suppression_on_the_class_is_honoured(): void
    {
        $this->skipIfPsalmCannotRun($this->analyseFixture());

        self::assertStringNotContainsString('GacelaServiceMapUnused', $this->errorsIn('Suppressed.php'));
    }

    protected static function configPath(): string
    {
        return __DIR__ . '/ServiceMapUnusedFixture/psalm-fixture.xml';
    }
}
