<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Benchmark\PhpBench;

use PhpBench\Attributes\{BeforeMethods, ParamProviders};
use Yii3\Debug\Tests\Benchmark\Corpus;

final class AdapterBench
{
    private Corpus|null $corpus = null;

    /**
     * @param array{name: string} $params
     */
    #[BeforeMethods('prepare')]
    #[ParamProviders('cases')]
    public function benchAdapter(array $params): void
    {
        ($this->corpus ?? throw new \LogicException('Missing benchmark fixture.'))->run();
    }

    /**
     * @return iterable<string, array{name: string}>
     */
    public function cases(): iterable
    {
        foreach (Corpus::CASES as $name => $count) {
            yield $name => ['name' => $name];
        }
    }

    /**
     * @param array{name: string} $params
     */
    public function prepare(array $params): void
    {
        $path = sys_get_temp_dir() . '/yii3-bench-' . bin2hex(random_bytes(8));

        if (!mkdir($path, 0o700)) {
            throw new \RuntimeException(
                'Cannot create benchmark directory.',
            );
        }

        $this->corpus = new Corpus($path, $params['name']);
    }
}
