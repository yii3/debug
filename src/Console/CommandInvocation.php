<?php

declare(strict_types=1);

namespace Yii3\Debug\Console;

use PHPForge\Debug\Capture\CapturePolicy;
use PHPForge\Debug\Helper\SensitiveDataRedactor;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};

use function array_unique;
use function explode;
use function implode;
use function is_array;
use function is_scalar;
use function preg_match;
use function str_replace;
use function strlen;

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
     * Returns the options passed on the command line, keyed by name in definition order, with the value they are bound
     * to.
     *
     * An option counts as passed when its long name or its negation appears before the `--` separator, or one of its
     * shortcuts does, alone or after other flag shortcuts in the same token: in `-vt3`, `-v` and `-t` are both passed.
     * A passed value equal to the default is kept.
     *
     * @param Command $command Command about to run.
     * @param InputInterface $input Input bound to the definition of the command.
     *
     * @return array<string, mixed> Passed options keyed by name.
     */
    private static function passedOptions(Command $command, InputInterface $input): array
    {
        $options = $command->getDefinition()->getOptions();

        $shortcuts = self::shortcutOptions('-', $options, $input);

        $passed = [];

        foreach ($options as $option) {
            $name = $option->getName();

            if (($shortcuts[$name] ?? false) || $input->hasParameterOption(self::spellings($option), true)) {
                $passed[$name] = $input->getOption($name);
            }
        }

        return $passed;
    }

    /**
     * Returns the names of the options whose shortcut appears right after a prefix of a token before the `--`
     * separator, following combined shortcuts as Symfony reads them.
     *
     * After a single-character flag shortcut the next character names another option, while an option that accepts a
     * value takes the rest of the token as its value.
     *
     * @param string $prefix `-` followed by the flag shortcuts already read from the token.
     * @param array<InputOption> $options Options of the command definition.
     * @param InputInterface $input Input bound to the definition of the command.
     *
     * @return array<string, true> Names of the options passed through a shortcut.
     */
    private static function shortcutOptions(string $prefix, array $options, InputInterface $input): array
    {
        $passed = [];

        foreach ($options as $option) {
            $shortcut = $option->getShortcut();

            foreach ($shortcut === null ? [] : array_unique(explode('|', $shortcut)) as $alias) {
                $spelling = $prefix . $alias;

                if ($input->hasParameterOption($spelling, true)) {
                    $passed[$option->getName()] = true;

                    if (!$option->acceptValue() && strlen($alias) === 1) {
                        $passed += self::shortcutOptions($spelling, $options, $input);
                    }
                }
            }
        }

        return $passed;
    }

    /**
     * Returns the long spellings of an option on the command line.
     *
     * @param InputOption $option Option to spell.
     *
     * @return list<string> Long name, and its negation when the option is negatable.
     */
    private static function spellings(InputOption $option): array
    {
        $name = $option->getName();

        return $option->isNegatable() ? ["--{$name}", "--no-{$name}"] : ["--{$name}"];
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
