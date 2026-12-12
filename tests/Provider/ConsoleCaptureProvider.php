<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Provider;

/**
 * Data provider for {@see \Yii3\Debug\Tests\Console\ConsoleCaptureTest} test cases.
 */
final class ConsoleCaptureProvider
{
    /**
     * @return iterable<string, array{int|string|null, int}>
     */
    public static function errorExitCodes(): iterable
    {
        yield 'original exception' => [null, 1];
        yield 'positive exception code' => [7, 7];
        yield 'negative exception code' => [-1, 1];
        yield 'numeric driver code' => ['9', 9];
        yield 'non-numeric driver code' => ['42S02', 1];
        yield 'suppressed error' => [0, 2];
    }

    /**
     * @return iterable<string, array{array{type: int, message: string, file: string, line: int}|null, int}>
     */
    public static function lastErrors(): iterable
    {
        yield 'no error' => [null, 0];
        yield 'warning' => [self::error(E_WARNING), 0];
        yield 'E_ERROR' => [self::error(E_ERROR), 255];
        yield 'E_PARSE' => [self::error(E_PARSE), 255];
        yield 'E_CORE_ERROR' => [self::error(E_CORE_ERROR), 255];
        yield 'E_COMPILE_ERROR' => [self::error(E_COMPILE_ERROR), 255];
        yield 'E_USER_ERROR' => [self::error(E_USER_ERROR), 255];
        yield 'E_RECOVERABLE_ERROR' => [self::error(E_RECOVERABLE_ERROR), 255];
    }

    /**
     * @return iterable<string, array{mixed, float|null}>
     */
    public static function processStarts(): iterable
    {
        yield 'float' => [1_725_000_756.25, 1_725_000_756.25];
        yield 'integer' => [1_725_000_756, 1_725_000_756.0];
        yield 'not a number' => ['soon', null];
        yield 'missing' => [null, null];
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function scripts(): iterable
    {
        yield 'path' => [['/usr/local/bin/yii', 'app:exit'], 'yii app:exit'];
        yield 'missing' => [null, 'app:exit'];
        yield 'not a list' => ['yii', 'app:exit'];
        yield 'empty list' => [[], 'app:exit'];
        yield 'not a string' => [[42], 'app:exit'];
    }

    /**
     * @return array{type: int, message: string, file: string, line: int}
     */
    private static function error(int $type): array
    {
        return [
            'type' => $type,
            'message' => 'Failure.',
            'file' => '/app/src/Import.php',
            'line' => 12,
        ];
    }
}
