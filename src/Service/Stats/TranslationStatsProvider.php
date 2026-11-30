<?php

declare(strict_types=1);

namespace App\Service\Stats;

use Doctrine\DBAL\Connection;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Counts for the dashboard, in one GROUP BY over target ⋈ source.
 *
 * Production has millions of targets, so the snapshot is cached briefly; the dashboard says how old
 * it is and offers a refresh. NOT filtered to kernel.enabled_locales: a pair outside that list is
 * still real volume (the old charts page silently dropped ~15% of rows that way).
 */
final readonly class TranslationStatsProvider
{
    private const string CACHE_KEY = 'lingua.translation_stats.v1';
    private const int TTL = 60;

    public function __construct(
        private Connection $connection,
        private CacheInterface $cache,
    ) {
    }

    public function get(bool $refresh = false): TranslationStats
    {
        if ($refresh) {
            $this->cache->delete(self::CACHE_KEY);
        }

        return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): TranslationStats {
            $item->expiresAfter(self::TTL);

            return $this->compute();
        });
    }

    public function compute(): TranslationStats
    {
        $stats = new TranslationStats(
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM source'),
            new \DateTimeImmutable(),
        );

        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT s.locale AS source_locale, t.target_locale, t.engine, t.marking,
                   COUNT(*) AS n, MAX(t.updated_at) AS last_updated
            FROM target t
            JOIN source s ON s.id = t.source_id
            GROUP BY s.locale, t.target_locale, t.engine, t.marking
            SQL);

        foreach ($rows as $row) {
            $stats->add(
                (string) ($row['source_locale'] ?? '?'),
                (string) ($row['target_locale'] ?? '?'),
                (string) $row['engine'],
                (string) $row['marking'],
                (int) $row['n'],
                $row['last_updated'] ? new \DateTimeImmutable((string) $row['last_updated']) : null,
            );
        }
        $stats->sort();

        return $stats;
    }
}
