<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Support\Stubs;

use LogicException;
use Stringable;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * Application URL generator holding a mutable URI prefix, as `Yiisoft\Yii\Middleware\Subfolder` sets it per request.
 */
final class UrlGeneratorStub implements UrlGeneratorInterface
{
    public function __construct(private string $uriPrefix = '') {}

    /**
     * @param array<array-key, mixed> $queryParameters
     */
    public function generate(
        string $name,
        array $arguments = [],
        array $queryParameters = [],
        string|null $hash = null,
    ): string {
        throw new LogicException('Route generation is not supported by the stub.');
    }

    /**
     * @param array<array-key, mixed> $queryParameters
     */
    public function generateAbsolute(
        string $name,
        array $arguments = [],
        array $queryParameters = [],
        string|null $hash = null,
        string|null $scheme = null,
        string|null $host = null,
    ): string {
        throw new LogicException('Route generation is not supported by the stub.');
    }

    /**
     * @param array<array-key, mixed> $queryParameters
     */
    public function generateFromCurrent(
        array $replacedArguments,
        array $queryParameters = [],
        string|null $hash = null,
        string|null $fallbackRouteName = null,
    ): string {
        throw new LogicException('Route generation is not supported by the stub.');
    }

    public function getUriPrefix(): string
    {
        return $this->uriPrefix;
    }

    public function setDefaultArgument(string $name, bool|float|int|string|Stringable|null $value): void {}

    public function setUriPrefix(string $name): void
    {
        $this->uriPrefix = $name;
    }
}
