<?php

declare(strict_types=1);

namespace App\Service\Compare;

use App\Entity\Target;
use App\Repository\TargetRepository;
use App\Workflow\TargetWorkflowInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** Finds strings that more than one engine translated into the same locale, for side-by-side review. */
final readonly class EngineComparison
{
    /** Engines we compare most often come first; the rest follow alphabetically. */
    private const array PREFERRED_ORDER = ['libre', 'deepl', 'lecto'];

    public function __construct(
        private Connection $connection,
        private TargetRepository $targetRepository,
    ) {
    }

    /**
     * @param list<string> $engines only consider these engines (empty = all)
     *
     * @return list<ComparisonRow> most recently translated first
     */
    public function find(?string $sourceLocale, ?string $targetLocale, array $engines, int $limit, int $offset = 0, ?string $q = null): array
    {
        $where = ['t.marking IN (:done)'];
        $params = ['done' => TargetWorkflowInterface::TRANSLATED_PLACES, 'min' => 2, 'limit' => $limit, 'offset' => $offset];
        $types = ['done' => ArrayParameterType::STRING];
        if ($sourceLocale) {
            $where[] = 's.locale = :sl';
            $params['sl'] = $sourceLocale;
        }
        if ($targetLocale) {
            $where[] = 't.target_locale = :tl';
            $params['tl'] = $targetLocale;
        }
        if ($engines !== []) {
            $where[] = 't.engine IN (:engines)';
            $params['engines'] = $engines;
            $types['engines'] = ArrayParameterType::STRING;
        }
        if ($q !== null && trim($q) !== '') {
            $where[] = 's.text ILIKE :q';
            $params['q'] = '%'.addcslashes(trim($q), '%_\\').'%';
        }

        $sql = sprintf(<<<'SQL'
            SELECT t.source_id, t.target_locale
            FROM target t
            JOIN source s ON s.id = t.source_id
            WHERE %s
            GROUP BY t.source_id, t.target_locale
            HAVING COUNT(DISTINCT t.engine) >= :min
            ORDER BY MAX(t.updated_at) DESC NULLS LAST, t.source_id
            LIMIT :limit OFFSET :offset
            SQL, implode(' AND ', $where));

        $pairs = $this->connection->fetchAllAssociative($sql, $params, $types);
        if ($pairs === []) {
            return [];
        }

        $qb = $this->targetRepository->createQueryBuilder('t')
            ->addSelect('s')
            ->join('t.source', 's')
            ->andWhere('s.id IN (:ids)')
            ->setParameter('ids', array_values(array_unique(array_column($pairs, 'source_id'))));
        if ($engines !== []) {
            $qb->andWhere('t.engine IN (:engines)')->setParameter('engines', $engines);
        }

        /** @var array<string,ComparisonRow> $rows */
        $rows = [];
        foreach ($pairs as $pair) {
            $rows[$pair['source_id'].'|'.$pair['target_locale']] = null;
        }
        foreach ($qb->getQuery()->getResult() as $target) {
            \assert($target instanceof Target);
            $key = $target->source->getId().'|'.$target->targetLocale;
            if (!\array_key_exists($key, $rows)) {
                continue; // another locale of the same source
            }
            $rows[$key] ??= new ComparisonRow($target->source, (string) $target->targetLocale);
            $rows[$key]->targets[$target->engine] = $target;
        }

        return array_values(array_filter($rows));
    }

    /**
     * Group one source's targets by target locale.
     *
     * @param iterable<Target> $targets
     *
     * @return array<string,ComparisonRow> targetLocale => row
     */
    public function bySourceLocale(iterable $targets): array
    {
        $rows = [];
        foreach ($targets as $target) {
            $locale = (string) $target->targetLocale;
            $rows[$locale] ??= new ComparisonRow($target->source, $locale);
            $rows[$locale]->targets[$target->engine] = $target;
        }
        ksort($rows);

        return $rows;
    }

    /**
     * @param iterable<ComparisonRow> $rows
     *
     * @return list<string> engines present in the rows, in display order
     */
    public function engines(iterable $rows): array
    {
        $names = [];
        foreach ($rows as $row) {
            foreach (array_keys($row->targets) as $engine) {
                $names[$engine] = true;
            }
        }

        return self::order(array_map('strval', array_keys($names)));
    }

    /**
     * @param list<string> $engines
     *
     * @return list<string>
     */
    public static function order(array $engines): array
    {
        usort($engines, static function (string $a, string $b): int {
            $ia = array_search($a, self::PREFERRED_ORDER, true);
            $ib = array_search($b, self::PREFERRED_ORDER, true);

            return [$ia === false ? 99 : $ia, $a] <=> [$ib === false ? 99 : $ib, $b];
        });

        return $engines;
    }
}
