<?php

declare(strict_types=1);

namespace GacelaTest\Unit\StaticAnalysis\ProvidingMethodFixture\Plain;

use Closure;
use DateTimeImmutable;
use Gacela\Framework\AbstractProvider;
use Gacela\Framework\Attribute\Provides;

final class Provider extends AbstractProvider
{
    #[Provides('CLOCK')]
    public function clock(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }

    #[Provides('TWICE')]
    public function first(): string
    {
        return 'first';
    }

    #[Provides('TWICE')]
    public function second(): string
    {
        return 'second';
    }

    #[Provides('INVOKABLE')]
    public function invokable(): Invokable
    {
        return new Invokable();
    }

    #[Provides('CLOSURE')]
    public function closure(): ?Closure
    {
        return null;
    }

    #[Provides('UNION')]
    public function union(): Invokable|string
    {
        return random_int(0, 1) === 1 ? new Invokable() : '';
    }

    #[Provides('VOID')]
    public function nothing(): void
    {
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    #[Provides('TEMPLATE')]
    public function template(string $class = DateTimeImmutable::class): object
    {
        return new $class();
    }
}
