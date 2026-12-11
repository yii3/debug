<?php

declare(strict_types=1);

namespace Yii3\Debug\Console;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Helper\SensitiveDataRedactor;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};

use function explode;
use function implode;
use function is_array;
use function is_scalar;
use function preg_match;
use function str_replace;

/**
 * Describes one console command run, with its input redacted by the capture policy.
 *
 * The command line is rebuilt from the bound arguments and from the options passed on the command line instead of
 * repeating the process arguments: an option is always written in its long form, arguments keep their default value
 * when none was passed, and a value whose argument or option name the capture policy lists is replaced by the
 * redaction placeholder. A secret passed under a name the policy does not list is not recognized; extend the policy
 * keys to cover it.
 */
final readonly class CommandInvocation
{
    /**
     * Creates the invocation from already redacted values.
     *
     * @param string $command Name the command is registered under.
     * @param string $commandLine Redacted command line.
     * @param string $handler Class handling the command.
     * @param array<array-key, mixed> $arguments Redacted arguments keyed by name, without the command name.
     * @param array<string, mixed> $options Redacted options passed on the command line, keyed by name.
     * @param string $workingDirectory Directory the command ran in, or `''` when it is unknown.
     */
    public function __construct(
        public string $command,
        public string $commandLine,
        public string $handler,
        public array $arguments,
        public array $options,
        public string $workingDirectory,
    ) {}

    /**
     * Creates the invocation from a command and the input bound to its definition.
     *
     * Symfony binds the input to the command definition before it dispatches the command event, so the arguments and
     * options are read by name.
     *
     * @param Command $command Command about to run.
     * @param InputInterface $input Input bound to the definition of the command.
     * @param CapturePolicy $capturePolicy Policy redacting the sensitive arguments and options.
     * @param string $script Name of the entry script written before the command name, or `''` to omit it.
     * @param string $workingDirectory Directory the command runs in, or `''` when it is unknown.
     *
     * @return self Invocation carrying the redacted input and the command line rebuilt from it.
     */
    public static function fromInput(
        Command $command,
        InputInterface $input,
        CapturePolicy $capturePolicy,
        string $script = '',
        string $workingDirectory = '',
    ): self {
        $name = $command->getName() ?? '';

        $arguments = $input->getArguments();

        // The application definition binds the command name itself as the `command` argument.
        unset($arguments['command']);

        $arguments = $capturePolicy->redact($arguments);
        $options = $capturePolicy->redact(self::passedOptions($command, $input));

        $tokens = $script === '' ? [] : [$script];
        $tokens[] = $name;

        foreach ($arguments as $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                if ($item !== null) {
                    $tokens[] = self::token($item);
                }
            }
        }

        foreach ($options as $option => $value) {
            $tokens = [...$tokens, ...self::optionTokens($option, $value)];
        }

        return new self($name, implode(' ', $tokens), $command::class, $arguments, $options, $workingDirectory);
    }

    /**
     * Writes one passed option in its long form.
     *
     * A flag is written alone, a negated flag with the `no-` prefix, and every value of an array option as its own
     * assignment.
     *
     * @param string $name Option name.
     * @param mixed $value Redacted option value.
     *
     * @return list<string> Command-line tokens of the option.
     */
    private static function optionTokens(string $name, mixed $value): array
    {
        if ($value === false) {
            return ["--no-{$name}"];
        }

        if ($value === true || $value === null) {
            return ["--{$name}"];
        }

        $tokens = [];

        foreach (is_array($value) ? $value : [$value] as $item) {
            $tokens[] = "--{$name}=" . self::token($item);
        }

        return $tokens;
    }

    /**
     * Returns the options passed on the command line, keyed by name, leaving out those holding their default value.
     *
     * An option counts as passed when its long name, its negation, or one of its shortcuts appears before the `--`
     * separator.
     *
     * @param Command $command Command about to run.
     * @param InputInterface $input Input bound to the definition of the command.
     *
     * @return array<string, mixed> Passed options keyed by name.
     */
    private static function passedOptions(Command $command, InputInterface $input): array
    {
        $passed = [];

        foreach ($command->getDefinition()->getOptions() as $option) {
            if ($input->hasParameterOption(self::spellings($option), true)) {
                $passed[$option->getName()] = $input->getOption($option->getName());
            }
        }

        return $passed;
    }

    /**
     * Returns every spelling of an option on the command line.
     *
     * @param InputOption $option Option to spell.
     *
     * @return list<string> Long name, negation when the option is negatable, and each shortcut.
     */
    private static function spellings(InputOption $option): array
    {
        $name = $option->getName();
        $spellings = ["--{$name}"];

        if ($option->isNegatable()) {
            $spellings[] = "--no-{$name}";
        }

        $shortcut = $option->getShortcut();

        if ($shortcut !== null) {
            foreach (explode('|', $shortcut) as $alias) {
                $spellings[] = "-{$alias}";
            }
        }

        return $spellings;
    }

    /**
     * Writes one value as a command-line token, quoting it when it holds characters outside a safe set.
     *
     * The redaction placeholder is written as is, so a redacted value reads the same as in the other panels.
     *
     * @param mixed $value Redacted value; a value that is not scalar is written as an empty token.
     *
     * @return string Command-line token.
     */
    private static function token(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';

        if ($text === SensitiveDataRedactor::PLACEHOLDER || preg_match('/^[\w.\/:@,+=-]+$/', $text) === 1) {
            return $text;
        }

        return "'" . str_replace("'", "'\\''", $text) . "'";
    }
}
