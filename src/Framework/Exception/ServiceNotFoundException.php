<?php

declare(strict_types=1);

namespace Gacela\Framework\Exception;

use RuntimeException;

use function array_diff;
use function array_values;
use function sprintf;

final class ServiceNotFoundException extends RuntimeException
{
    /**
     * @param list<string> $availableServices
     * @param ?string $missingClass what the service is bound to, when that is not a class
     */
    public function __construct(string $className, array $availableServices = [], ?string $missingClass = null)
    {
        $message = sprintf('Service "%s" not found in the container.', $className);
        $message .= $missingClass === null
            ? ErrorSuggestionHelper::suggestSimilar($className, array_values(array_diff($availableServices, [$className])))
            : sprintf(' It is bound to "%s", which is not a class.', $missingClass);
        $message .= ErrorSuggestionHelper::addHelpfulTip('service_not_found');

        parent::__construct($message);
    }
}
