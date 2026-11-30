<?php

declare(strict_types=1);

namespace App\Service\Compare;

use App\Entity\Source;
use App\Entity\Target;

/** One source string into one target locale, with each engine's result. */
final class ComparisonRow
{
    /** @var array<string,Target> engine => target */
    public array $targets = [];

    public function __construct(
        public readonly Source $source,
        public readonly string $targetLocale,
    ) {
    }

    /** True when every engine that has text returned exactly the same text. */
    public bool $allAgree {
        get {
            $texts = array_unique(array_filter(array_map(static fn (Target $t): ?string => $t->targetText, $this->targets), static fn (?string $t): bool => $t !== null));

            return \count($this->targets) > 1 && \count($texts) === 1;
        }
    }
}
