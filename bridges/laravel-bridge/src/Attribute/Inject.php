<?php

declare(strict_types=1);

namespace Gacela\LaravelBridge\Attribute;

use Attribute;
use Gacela\Container\Attribute\Inject as ContainerInject;
use Gacela\Framework\Gacela;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Container\ContextualAttribute;

/**
 * `#[Inject]` that Laravel's container honors natively, through its
 * `ContextualAttribute` contract. Gacela honors it too, because it extends the
 * Gacela attribute.
 *
 * On a constructor parameter the implementation is required: Laravel does not
 * pass the parameter, so its type is unknown. On a property or a setter the bare
 * form works; {@see \Gacela\LaravelBridge\GacelaInjectListener} handles those.
 */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD)]
final class Inject extends ContainerInject implements ContextualAttribute
{
    /**
     * @throws BindingResolutionException
     */
    public static function resolve(self $attribute, Container $container): object
    {
        $target = $attribute->implementation
            ?? throw new BindingResolutionException(
                '#[Inject] on a constructor parameter resolved by Laravel needs an explicit class,'
                . ' e.g. #[Inject(ProductFacade::class)]: Laravel hands a contextual attribute no'
                . ' parameter to infer a type from. On a property or a setter the bare form works.',
            );

        return Gacela::getRequired($target);
    }
}
