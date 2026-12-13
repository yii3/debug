<?php

declare(strict_types=1);

namespace Yii3\Debug\Tests\Benchmark\Tally;

use Tally\Attribute\{Before, DataProvider};
use Tally\ScratchDirectory;
use Yii3\Debug\Tests\Benchmark\Corpus;

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

final class AdapterBench
{
    private Corpus|null $corpus = null;

    public function __construct(private readonly ScratchDirectory $scratch) {}

    #[DataProvider('cases')]
    public function benchAdapter(string $name): void
    {
        ($this->corpus ?? throw new \LogicException('Missing benchmark fixture.'))->run();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function cases(): iterable
    {
        foreach (Corpus::CASES as $name => $count) {
            yield $name => [$name];
        }
    }

    #[Before]
    public function prepare(string $name): void
    {
        $this->corpus = new Corpus($this->scratch->path(), $name);
    }
}
