<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\Compare\EngineComparison;
use App\Service\Stats\TranslationStats;
use App\Twig\LinguaExtension;
use App\Workflow\TargetStatus;
use PHPUnit\Framework\TestCase;

final class TranslationStatsTest extends TestCase
{
    public function testCountsRollUpPerEngineAndPair(): void
    {
        $stats = new TranslationStats(3, new \DateTimeImmutable());
        $stats->add('de', 'en', 'libre', 't', 10, null);
        $stats->add('de', 'en', 'libre', 'i', 2, null);
        $stats->add('de', 'en', 'deepl', 'q', 5, new \DateTimeImmutable('2026-11-30 10:00'));
        $stats->add('it', 'en', 'lecto', 'u', 1, null);
        $stats->add('it', 'en', 'lecto', 'x', 1, null);
        $stats->sort();

        self::assertSame(19, $stats->overall->total);
        self::assertSame(12, $stats->overall->done, 'identical counts as done');
        self::assertSame(6, $stats->overall->open);
        self::assertSame(1, $stats->overall->unknown);
        self::assertSame(['libre', 'deepl', 'lecto'], $stats->engines());
        self::assertSame(5, $stats->byEngine['deepl']->count(TargetStatus::Queued));
        self::assertEquals(new \DateTimeImmutable('2026-11-30 10:00'), $stats->byEngine['deepl']->lastUpdated);
        // Pairs with open work first; a pair outside any configured locale list is still counted.
        self::assertSame(['de→en', 'it→en'], array_keys($stats->pairs));
        self::assertSame(12, $stats->pairs['de→en']->byEngine['libre']->total);
    }

    public function testEngineOrderAndColours(): void
    {
        self::assertSame(['libre', 'deepl', 'lecto', 'bing', 'euronano-tiny-v1'], EngineComparison::order(['euronano-tiny-v1', 'lecto', 'bing', 'deepl', 'libre']));
        self::assertSame('purple', LinguaExtension::engineColor('lecto'));
        self::assertSame('teal', LinguaExtension::engineColor('euronano-base-v1'));
        self::assertSame(LinguaExtension::engineColor('mystery'), LinguaExtension::engineColor('mystery'));
    }
}
