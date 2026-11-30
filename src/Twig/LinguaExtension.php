<?php

declare(strict_types=1);

namespace App\Twig;

use App\Workflow\TargetStatus;
use Twig\Attribute\AsTwigFunction;

/** Engine and status presentation shared by the dashboard, browse, source and compare pages. */
final class LinguaExtension
{
    /** Tabler colours for engines we know; anything else gets a stable colour from its name. */
    private const array ENGINE_COLORS = [
        'libre' => 'azure',
        'deepl' => 'indigo',
        'lecto' => 'purple',
        'euronano' => 'teal',
        'bing' => 'cyan',
    ];

    private const array FALLBACK_COLORS = ['orange', 'pink', 'lime', 'cyan', 'red', 'yellow'];

    #[AsTwigFunction('engine_color')]
    public static function engineColor(?string $engine): string
    {
        $engine = (string) $engine;
        if (isset(self::ENGINE_COLORS[$engine])) {
            return self::ENGINE_COLORS[$engine];
        }
        // euronano-base-v1, euronano-tiny-v1, ... share the family colour.
        $family = strtok($engine, '-:');
        if ($family !== false && isset(self::ENGINE_COLORS[$family])) {
            return self::ENGINE_COLORS[$family];
        }

        return self::FALLBACK_COLORS[crc32($engine) % \count(self::FALLBACK_COLORS)];
    }

    #[AsTwigFunction('target_status')]
    public static function targetStatus(?string $marking): ?TargetStatus
    {
        return TargetStatus::tryFrom((string) $marking);
    }

    /** @return list<TargetStatus> */
    #[AsTwigFunction('target_statuses')]
    public static function targetStatuses(): array
    {
        return TargetStatus::cases();
    }
}
