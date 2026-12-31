<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Closure;
use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Console\Domain\IdeMeta\IdeMetadataPath;
use Gacela\Console\Domain\IdeMeta\IdeMetadataResult;

use function is_file;
use function sprintf;

/**
 * Reports generated editor metadata that no longer describes the application.
 * Content is compared, not modification times: a Provider edited and reverted
 * leaves a newer file with the same meaning.
 */
final class IdeMetadataStalenessCheck implements HealthCheck
{
    private const string STALE_DETAIL = '%s no longer matches the #[Provides] attributes';

    /**
     * @param Closure():IdeMetadataResult $regenerate re-derives the metadata without writing it
     */
    public function __construct(
        private readonly string $appRootDir,
        private readonly Closure $regenerate,
    ) {
    }

    public function name(): string
    {
        return 'IDE metadata';
    }

    public function run(): CheckResult
    {
        $path = IdeMetadataPath::fileIn($this->appRootDir);

        // Before regenerating, so a project that never ran `ide:meta` does not
        // pay for a scan of all modules.
        if (!is_file($path)) {
            return CheckResult::ok($this->name(), 'no generated metadata — nothing to check');
        }

        if (!($this->regenerate)()->changed) {
            return CheckResult::ok($this->name(), 'matches the #[Provides] attributes');
        }

        return CheckResult::warn(
            $this->name(),
            [sprintf(self::STALE_DETAIL, $path)],
            'run `vendor/bin/gacela ide:meta` to regenerate',
        );
    }
}
