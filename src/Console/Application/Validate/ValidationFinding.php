<?php

declare(strict_types=1);

namespace Gacela\Console\Application\Validate;

use Gacela\Console\Application\Doctor\CheckStatus;

use function sprintf;
use function trim;

/**
 * One thing `validate:config` has to say, as data that is printed or written as
 * JSON.
 *
 * `symbol` and `style` do not follow from `status`: a note has no symbol, and a
 * failed validator prints without a cross.
 */
final class ValidationFinding
{
    /**
     * @param list<string> $details
     */
    private function __construct(
        public readonly CheckStatus $status,
        public readonly string $label,
        public readonly string $subject,
        public readonly array $details,
        public readonly string $symbol,
        public readonly string $style,
    ) {
    }

    /**
     * @param list<string> $details
     */
    public static function error(string $label, string $subject = '', array $details = []): self
    {
        return new self(CheckStatus::Error, $label, $subject, $details, '✗', 'error');
    }

    /**
     * @param list<string> $details
     */
    public static function warning(string $label, string $subject = '', array $details = []): self
    {
        return new self(CheckStatus::Warn, $label, $subject, $details, '⚠', 'fg=yellow');
    }

    public static function ok(string $label, string $subject = ''): self
    {
        return new self(CheckStatus::Ok, $label, $subject, [], '✓', 'fg=green');
    }

    /**
     * Neither a pass nor a problem: something the run did not look at.
     */
    public static function info(string $label, string $subject = ''): self
    {
        return new self(CheckStatus::Ok, $label, $subject, [], '•', 'fg=cyan');
    }

    /**
     * An observation about the run itself, such as nothing being configured. It has
     * no symbol.
     */
    public static function note(string $label): self
    {
        return new self(CheckStatus::Ok, $label, '', [], '', 'fg=cyan');
    }

    /**
     * The finding as one sentence, for a consumer that has no use for the
     * symbol it would have been printed with.
     */
    public function message(): string
    {
        if ($this->subject === '') {
            return $this->label;
        }

        if ($this->label === '') {
            return $this->subject;
        }

        return sprintf('%s: %s', $this->label, $this->subject);
    }

    /**
     * The console line. A label alone is coloured whole; with a subject, only the
     * label is; a subject alone is the tick of a binding.
     */
    public function render(): string
    {
        if ($this->label === '') {
            return sprintf('  <%s>%s</> %s', $this->style, $this->symbol, $this->subject);
        }

        $head = trim(sprintf('%s %s', $this->symbol, $this->label));

        if ($this->subject === '') {
            return sprintf('  <%s>%s</>', $this->style, $head);
        }

        return sprintf('  <%s>%s:</> %s', $this->style, $head, $this->subject);
    }
}
