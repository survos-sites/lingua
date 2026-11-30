<?php

declare(strict_types=1);

namespace App\Service\Stats;

/** Snapshot of translation volume: everything, per engine, and per locale pair × engine. */
final class TranslationStats
{
    public readonly StatusCounts $overall;

    /** @var array<string,StatusCounts> engine => counts, busiest first */
    public array $byEngine = [];

    /** @var array<string,PairStats> "de→en" => stats, busiest first */
    public array $pairs = [];

    public function __construct(
        public readonly int $sources,
        public readonly \DateTimeImmutable $generatedAt,
    ) {
        $this->overall = new StatusCounts();
    }

    public function add(string $sourceLocale, string $targetLocale, string $engine, string $marking, int $count, ?\DateTimeImmutable $updated): void
    {
        $this->overall->add($marking, $count, $updated);
        ($this->byEngine[$engine] ??= new StatusCounts())->add($marking, $count, $updated);
        $key = $sourceLocale.'→'.$targetLocale;
        ($this->pairs[$key] ??= new PairStats($sourceLocale, $targetLocale))->add($engine, $marking, $count, $updated);
    }

    public function sort(): void
    {
        uasort($this->byEngine, static fn (StatusCounts $a, StatusCounts $b): int => $b->total <=> $a->total);
        uasort($this->pairs, static fn (PairStats $a, PairStats $b): int => [$b->counts->open, $b->counts->total] <=> [$a->counts->open, $a->counts->total]);
    }

    /** @return list<string> engine names, busiest first */
    public function engines(): array
    {
        return array_map('strval', array_keys($this->byEngine));
    }
}
