<?php

namespace App\Controller;

use App\Entity\Source;
use App\Entity\Target;
use App\Form\TranslationPayloadFormType;
use App\Repository\SourceRepository;
use App\Repository\TargetRepository;
use App\Service\Compare\EngineComparison;
use App\Service\Stats\TranslationStatsProvider;
use App\Service\TranslationEngineCatalog;
use App\Workflow\TargetStatus;
use App\Workflow\TargetWorkflowInterface;
use Doctrine\ORM\EntityManagerInterface;
use Survos\CoreBundle\Service\SurvosUtils;
use Survos\FieldBundle\Attribute\RouteMeta;
use Survos\FieldBundle\Enum\Audience;
use Survos\FieldBundle\Enum\Purpose;
use Survos\Lingua\Contracts\Dto\BatchRequest;
use Survos\LinguaBundle\Workflow\StrTrWorkflowInterface;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Vanderlee\Sentence\Sentence;


final class AppController extends AbstractController
{

    public function __construct(
        private SourceRepository                              $sourceRepository,
        private TargetRepository                              $targetRepository,
        private EntityManagerInterface                        $entityManager,
        #[Autowire('%kernel.enabled_locales%')] private array $enabledLocales,
    )
    {

    }

    // src/Controller/HealthController.php
    #[Route('/health')]
    public function __invoke(): Response
    {
        return new Response('ok');
    }

    #[Route('/{locale}/test-api', name: 'app_test_api')]
    #[RouteMeta(
        description: 'Interactive form for testing batch translation requests across configured locales.',
        purpose: Purpose::Custom,
        label: 'Test API',
        audience: Audience::Authenticated,
        tags: ['tools', 'translation']
    )]
    public function testApi(
        ApiController                                    $apiController,
        Request                                          $request,
        #[Autowire('%env(TRANSLATOR_ENDPOINT)%')] string $translationServer,
        #[MapQueryParameter] bool                        $force = false,
        string $locale='en'

    ): Response
    {
        $examples = [
            'en' => ['good morning', 'hello, world'],
            'es' => ['hola','taza'],
        ];
        $enabled = array_filter($this->enabledLocales, fn(string $x) => $x <> $locale);
        $payload = new BatchRequest(
            source: $locale, engine: 'libre', target: $enabled, texts: $examples[$locale]??[]);
        $form = $this->createForm(TranslationPayloadFormType::class, $payload, [
//            'action' => $this->generateUrl('api_queue_translation'),
            'method' => 'POST',
        ]);
        $form->handleRequest($request);
//        dd($form->getData());
        //  && $form->isValid()
        if ($form->isSubmitted()) {
//            $response = $this->forward(ApiController::class . '::dispatch',
//                ['payload' => $form->getData()]);
////            dd($response);
            $response = json_decode($apiController->batchRequest($payload)->getContent(), true);
//            dd($response, $payload, $force);
        }

        return $this->render("app/test-api.html.twig", [
            'translationServer' => $translationServer,
            'payload' => $payload,
            'response' => $response??null,
            'form' => $form->createView()
        ]);
    }



    #[Route('/', name: 'app_homepage')]
    public function home(): Response
    {
        return $this->render('app/home.html.twig', [
            'locales' => $this->enabledLocales,
        ]);
    }

    #[Route('/dashboard', name: 'app_dashboard')]
    #[Route('/admin/charts', name: 'admin_app_charts')]
    public function charts(
        TranslationStatsProvider $statsProvider,
        TranslationEngineCatalog $engineCatalog,
        #[MapQueryParameter] bool $refresh = false,
    ): Response
    {
        $stats = $statsProvider->get($refresh);

        // Configured engines with no rows yet still get a card, so "deepl: 0" is visible
        // rather than the engine silently missing.
        $engines = $stats->engines();
        foreach ($engineCatalog->names() as $name) {
            if (!in_array($name, $engines, true)) {
                $engines[] = $name;
            }
        }

        return $this->render('app/dashboard.html.twig', [
            'stats' => $stats,
            'engines' => EngineComparison::order($engines),
            'pairEngines' => EngineComparison::order($stats->engines()),
            'statuses' => TargetStatus::cases(),
        ]);
    }

    #[Route('/source/browse', name: 'app_browse_source')]
    #[Template('app/browse-source.html.twig')]
    #[RouteMeta(
        description: 'Browse source strings with optional locale filtering.',
        entity: Source::class,
        purpose: Purpose::List,
        label: 'Sources',
        audience: Audience::Authenticated,
        tags: ['translation', 'browse']
    )]
    public function browseSource(
        #[MapQueryParameter] int $limit = 500,
        #[MapQueryParameter] ?string $locale=null,
    ): Response|array
    {
        $qb = $this->sourceRepository->createQueryBuilder('s');
        if ($locale) {
            $qb->andWhere('s.locale = :locale')->setParameter('locale', $locale);
        }
        $qb->setMaxResults($limit);

        return [
            'sources' => $qb->getQuery()->getResult(),
        ];

    }

    #[Route('/target/{marking}', name: 'app_browse_target', defaults: ['marking' => null])]
    #[RouteMeta(
        description: 'Browse translated target strings by workflow marking, engine, locale, or text filters.',
        entity: Target::class,
        purpose: Purpose::List,
        label: 'Targets',
        audience: Audience::Authenticated,
        tags: ['translation', 'browse']
    )]
    public function browseTarget(
        Request $request,
        TranslationStatsProvider $statsProvider,
        ?string $marking=null,
        #[MapQueryParameter] int $limit = 500,
        #[MapQueryParameter] ?string $engine=null,
        #[MapQueryParameter] ?string $targetLocale=null,
        #[MapQueryParameter] ?string $sourceLocale=null,
        #[MapQueryParameter] ?string $q=null,
        #[MapQueryParameter] ?string $key=null,
        #[MapQueryParameter] ?string $sourceKey=null,
    ): Response
    {
        // The filter form submits ?marking=; the menu links use the /target/{marking} path.
        $marking = $marking ?: ($request->query->getString('marking') ?: null);
        $limit = max(1, min($limit, 2000));

        $qb = $this->targetRepository->createQueryBuilder('t');
        // Fetch-join: the table prints source text and locale on every row.
        $qb->join('t.source', 'source')->addSelect('source');
        if ($marking) {
            $qb->andWhere('t.marking = :marking')->setParameter('marking', $marking);
        }
        if ($engine) {
            $qb->andWhere('t.engine = :engine')->setParameter('engine', $engine);
        }
        if ($targetLocale) {
            $qb->andWhere('t.targetLocale = :targetLocale')->setParameter('targetLocale', $targetLocale);
        }
        if ($sourceLocale) {
            $qb->andWhere('source.locale = :sourceLocale')->setParameter('sourceLocale', $sourceLocale);
        }
        if ($q) {
            $qb->andWhere('(LOWER(t.targetText) LIKE :q OR LOWER(source.text) LIKE :q)')
                ->setParameter('q', '%'.mb_strtolower(addcslashes($q, '%_\\')).'%');
        }
        if ($key) {
            $qb->andWhere('t.key LIKE :key')->setParameter('key', $key);
        }
        if ($sourceKey) {
            $qb->andWhere('source.hash LIKE :sourceKey')->setParameter('sourceKey', $sourceKey);
        }
        $qb->orderBy('t.updatedAt', 'DESC');
        $qb->setMaxResults($limit);

        $stats = $statsProvider->get();
        $sourceLocales = $targetLocales = [];
        foreach ($stats->pairs as $pair) {
            $sourceLocales[$pair->sourceLocale] = true;
            $targetLocales[$pair->targetLocale] = true;
        }
        ksort($sourceLocales);
        ksort($targetLocales);

        return $this->render("app/browse-target.html.twig", [
            'targets' => $qb->getQuery()->getResult(),
            'limit' => $limit,
            'filters' => compact('marking', 'engine', 'sourceLocale', 'targetLocale', 'q'),
            'engines' => EngineComparison::order($stats->engines()),
            'sourceLocales' => array_keys($sourceLocales),
            'targetLocales' => array_keys($targetLocales),
            'statuses' => TargetStatus::cases(),
        ]);
    }

    #[Route('/source/{hash}.{_format}', name: 'app_source')]
    #[Template('app/source.html.twig')]
    #[RouteMeta(
        description: 'Source detail page and JSON translation payload for a source hash.',
        entity: Source::class,
        purpose: Purpose::Show,
        label: 'Source',
        audience: Audience::Authenticated,
        tags: ['translation']
    )]
    public function source(
        EngineComparison $comparison,
        ?string $hash,
        string $_format='html'
    ): Response|array
    {

        /** @var Source|null $source */
        $source = $this->sourceRepository->findOneBy(['hash' => $hash]);
        if (!$source) {
            throw $this->createNotFoundException(sprintf('No source with hash "%s".', $hash));
        }
        if ($_format=='json') {
            return $this->json($source->translations);
        }
        $rows = $comparison->bySourceLocale($source->getTargets());

        return [
            'hash' => $hash,
            'source' => $source,
            'rows' => $rows,
            'columns' => $comparison->engines($rows),
        ];
    }

}
