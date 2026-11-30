<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Target;
use App\Service\Compare\EngineComparison;
use App\Service\Stats\TranslationStatsProvider;
use Survos\FieldBundle\Attribute\RouteMeta;
use Survos\FieldBundle\Enum\Audience;
use Survos\FieldBundle\Enum\Purpose;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

/** Side-by-side engine output for the same source string and target locale. */
final class CompareController extends AbstractController
{
    private const int PER_PAGE = 25;

    /** @param list<string> $engines */
    #[Route('/compare', name: 'app_compare', methods: ['GET'])]
    #[RouteMeta(
        description: 'Compare translation engines side by side on the same source strings.',
        entity: Target::class,
        purpose: Purpose::Custom,
        label: 'Compare engines',
        audience: Audience::Authenticated,
        tags: ['translation', 'engines']
    )]
    public function compare(
        EngineComparison $comparison,
        TranslationStatsProvider $statsProvider,
        #[MapQueryParameter] ?string $sourceLocale = null,
        #[MapQueryParameter] ?string $targetLocale = null,
        #[MapQueryParameter] array $engines = [],
        #[MapQueryParameter] ?string $q = null,
        #[MapQueryParameter] int $page = 1,
    ): Response {
        $page = max(1, $page);
        $engines = array_values(array_filter(array_map('strval', $engines)));
        $stats = $statsProvider->get();

        // One extra row tells us whether there is a next page without a COUNT over the grouping.
        $rows = $comparison->find($sourceLocale ?: null, $targetLocale ?: null, $engines, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE, $q);
        $hasNext = \count($rows) > self::PER_PAGE;
        $rows = \array_slice($rows, 0, self::PER_PAGE);

        $sourceLocales = $targetLocales = [];
        foreach ($stats->pairs as $pair) {
            $sourceLocales[$pair->sourceLocale] = true;
            $targetLocales[$pair->targetLocale] = true;
        }
        ksort($sourceLocales);
        ksort($targetLocales);

        return $this->render('compare/index.html.twig', [
            'rows' => $rows,
            'columns' => $engines !== [] ? EngineComparison::order($engines) : $comparison->engines($rows),
            'allEngines' => EngineComparison::order($stats->engines()),
            'sourceLocales' => array_keys($sourceLocales),
            'targetLocales' => array_keys($targetLocales),
            'filters' => ['sourceLocale' => $sourceLocale, 'targetLocale' => $targetLocale, 'engines' => $engines, 'q' => $q],
            'page' => $page,
            'hasNext' => $hasNext,
        ]);
    }
}
