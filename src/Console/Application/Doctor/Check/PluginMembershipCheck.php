<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Doctor\Check;

use Closure;
use Gacela\Console\Application\Doctor\CheckResult;
use Gacela\Console\Application\Doctor\HealthCheck;
use Gacela\Framework\Plugins\Membership\ListenerMember;
use Gacela\Framework\Plugins\Membership\Members;
use Gacela\Framework\Plugins\Membership\PluginMember;
use Gacela\Framework\Plugins\Membership\TagMember;
use ReflectionClass;
use Throwable;

use function array_key_exists;
use function array_map;
use function class_exists;
use function count;
use function in_array;
use function interface_exists;
use function is_a;
use function sprintf;

/**
 * The `#[Plugin]` classes: each must join a stack `gacela.php` declares, and
 * implement its contract. Outside development, scanning for them and for the
 * `#[Tag]` and `#[AsListener]` members on first use is a cost `cache:warm --attributes` removes.
 */
final class PluginMembershipCheck implements HealthCheck
{
    private const DEVELOPMENT_ENVIRONMENTS = ['dev', 'local', 'test', 'testing'];

    /**
     * @param array<string, list<string>> $pluginStacks
     * @param Closure(): Members $scan run by the check, so a class that cannot be read fails it, not the whole `doctor`
     * @param Members|null $cached what the application reads instead of scanning; null when it scans
     */
    public function __construct(
        private readonly array $pluginStacks,
        private readonly Closure $scan,
        private readonly ?Members $cached,
        private readonly ?string $appEnv,
    ) {
    }

    public function name(): string
    {
        return 'plugin, tag and listener attributes';
    }

    public function run(): CheckResult
    {
        try {
            $members = ($this->scan)();
        } catch (Throwable $throwable) {
            return CheckResult::error(
                $this->name(),
                [sprintf('the attribute membership scan failed: %s', $throwable->getMessage())],
                'a #[Plugin] class must load and declare its contract: `#[Plugin(Contract::class)]`',
            );
        }

        $problems = $members->problems;
        foreach ($members->plugins as $member) {
            $problem = $this->problemWith($member);
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        foreach ($members->listeners as $member) {
            $problem = $this->listenerProblemWith($member);
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        // What the application really reads, when it reads the cache: a class
        // listed there and gone since fails the stack on its first use.
        foreach ($this->cachedClasses() as $class) {
            if (!class_exists($class)) {
                $problems[] = sprintf('%s — listed in the attribute membership cache, and no such class exists', $class);
            }
        }

        if ($problems !== []) {
            return CheckResult::error(
                $this->name(),
                $problems,
                'declare the stack in gacela.php, empty if the attributes fill it: `$config->addPluginStack(Contract::class, [])`; put #[AsListener] on a concrete class and name an existing event; for a stale cache, run `vendor/bin/gacela cache:warm --attributes` or `cache:clear`',
            );
        }

        if ($this->cached instanceof Members && $this->cached->toRows() !== $members->toRows()) {
            return CheckResult::warn(
                $this->name(),
                ['the attribute membership cache no longer matches the code, so a stack, a tag or an event is missing a member or has one it should not'],
                'run `vendor/bin/gacela cache:warm --attributes`, or `cache:clear` to scan again',
            );
        }

        if ($members->count() === 0) {
            return CheckResult::ok($this->name(), 'no #[Plugin], #[Tag] or #[AsListener] declarations');
        }

        if (!$this->cached instanceof Members && $this->isProduction()) {
            return CheckResult::warn(
                $this->name(),
                [sprintf('%d #[Plugin], #[Tag] or #[AsListener] declaration(s) are found by scanning the module paths on the first use of a stack, tag or module event', $members->count())],
                'run `vendor/bin/gacela cache:warm --attributes` when deploying',
            );
        }

        return CheckResult::ok($this->name(), sprintf(
            '%d #[Plugin], %d #[Tag] and %d #[AsListener] declaration(s), %s',
            count($members->plugins),
            count($members->tags),
            count($members->listeners),
            $this->cached instanceof Members ? 'read from the warmed cache' : 'found by scanning on first use',
        ));
    }

    /**
     * @return list<class-string>
     */
    private function cachedClasses(): array
    {
        if (!$this->cached instanceof Members) {
            return [];
        }

        return [
            ...array_map(static fn (PluginMember $member): string => $member->plugin, $this->cached->plugins),
            ...array_map(static fn (TagMember $member): string => $member->class, $this->cached->tags),
            ...array_map(static fn (ListenerMember $member): string => $member->class, $this->cached->listeners),
        ];
    }

    private function problemWith(PluginMember $member): ?string
    {
        if (!array_key_exists($member->contract, $this->pluginStacks)) {
            return sprintf('%s — #[Plugin] joins the "%s" stack, which gacela.php does not declare', $member->plugin, $member->contract);
        }

        if (!is_a($member->plugin, $member->contract, true)) {
            return sprintf('%s — #[Plugin] joins the "%s" stack and does not implement it', $member->plugin, $member->contract);
        }

        return null;
    }

    /**
     * A misspelt event still compiles, as an attribute argument, and then
     * matches nothing; a class the container cannot build fails each dispatch.
     */
    private function listenerProblemWith(ListenerMember $member): ?string
    {
        $listener = sprintf('%s::%s()', $member->class, $member->method);
        if (!class_exists($member->event) && !interface_exists($member->event, false)) {
            return sprintf('%s — #[AsListener] listens to "%s", and no such class or interface exists', $listener, $member->event);
        }

        if (!(new ReflectionClass($member->class))->isInstantiable()) {
            return sprintf('%s — #[AsListener] is on a class the container cannot build', $listener);
        }

        return null;
    }

    private function isProduction(): bool
    {
        return $this->appEnv !== null
            && $this->appEnv !== ''
            && !in_array($this->appEnv, self::DEVELOPMENT_ENVIRONMENTS, true);
    }
}
