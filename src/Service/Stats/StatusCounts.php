<?php

declare(strict_types=1);

namespace App\Service\Stats;

use App\Workflow\TargetStatus;

/** Target counts per status for one slice (an engine, a locale pair, a pair × engine, or everything). */
final class StatusCounts
{
    /** @var array<string,int> marking => count */
    public array $byMarking = [];

    /** Rows whose marking is not a known place: a data bug worth seeing rather than hiding. */
    public int $unknown = 0;

    public ?\DateTimeImmutable $lastUpdated = null;

    public function add(string $marking, int $count, ?\DateTimeImmutable $updated = null): void
    {
        if (TargetStatus::tryFrom($marking) === null) {
            $this->unknown += $count;
        } else {
            $this->byMarking[$marking] = ($this->byMarking[$marking] ?? 0) + $count;
        }
        if ($updated !== null && ($this->lastUpdated === null || $updated > $this->lastUpdated)) {
            $this->lastUpdated = $updated;
        }
    }

    public function count(TargetStatus $status): int
    {
        return $this->byMarking[$status->value] ?? 0;
    }

    public int $total {
        get => array_sum($this->byMarking) + $this->unknown;
    }

    /** Translated + identical: both are finished results. */
    public int $done {
        get => $this->count(TargetStatus::Translated) + $this->count(TargetStatus::Identical);
    }

    /** Pending + queued. */
    public int $open {
        get => $this->count(TargetStatus::Pending) + $this->count(TargetStatus::Queued);
    }

    public float $donePct {
        get => $this->total > 0 ? $this->done * 100 / $this->total : 0.0;
    }

    /**
     * Share of the total per status, for stacked progress bars.
     *
     * @return array<string,float> marking => percent
     */
    public function percentages(): array
    {
        $total = $this->total;
        $out = [];
        foreach (TargetStatus::cases() as $status) {
            $out[$status->value] = $total > 0 ? $this->count($status) * 100 / $total : 0.0;
        }

        return $out;
    }
}
