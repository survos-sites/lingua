<?php

declare(strict_types=1);

namespace App\Service\Stats;

/** One source → target locale pair, overall and split by engine. */
final class PairStats
{
    public readonly StatusCounts $counts;

    /** @var array<string,StatusCounts> engine => counts */
    public array $byEngine = [];

    public function __construct(
        public readonly string $sourceLocale,
        public readonly string $targetLocale,
    ) {
        $this->counts = new StatusCounts();
    }

    public function add(string $engine, string $marking, int $count, ?\DateTimeImmutable $updated): void
    {
        $this->counts->add($marking, $count, $updated);
        ($this->byEngine[$engine] ??= new StatusCounts())->add($marking, $count, $updated);
    }
}
