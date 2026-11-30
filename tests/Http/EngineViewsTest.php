<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\Source;
use App\Entity\Target;
use App\Entity\User;
use App\Workflow\TargetWorkflowInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Dashboard, compare, target browse and source pages, against the test database.
 *
 * Everything runs inside one transaction that is rolled back, so the test DB stays empty.
 */
final class EngineViewsTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Source $source;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();

        $user = new User();
        $user->setEmail('engine-views@lingua.test');
        $user->setRoles(['ROLE_ADMIN']);
        $user->setPassword('not-used');
        $this->em->persist($user);

        $this->source = new Source('Gruß aus Wien', 'de');
        $other = new Source('Kaiser Franz Joseph', 'de');
        $this->em->persist($this->source);
        $this->em->persist($other);
        $this->em->flush();

        // Targets go in through DBAL: persisting one through the ORM kicks off its workflow,
        // which refuses to run inside the transaction this test rolls back.
        foreach (['libre', 'deepl', 'lecto'] as $engine) {
            $this->insertTarget($this->source, $engine, 'Greetings from Vienna', TargetWorkflowInterface::PLACE_TRANSLATED);
        }
        $this->insertTarget($other, 'libre', 'Emperor Franz Joseph', TargetWorkflowInterface::PLACE_TRANSLATED);
        $this->insertTarget($other, 'deepl', 'Kaiser Franz Joseph', TargetWorkflowInterface::PLACE_IDENTICAL);
        $this->insertTarget($other, 'lecto', null, TargetWorkflowInterface::PLACE_QUEUED);
        $this->em->clear(); // pages must load the rows above, not the in-memory Sources

        $this->client->loginUser($user);
    }

    protected function tearDown(): void
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        parent::tearDown();
    }

    #[DataProvider('protectedPages')]
    public function testPagesNeedALogin(string $path): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $path);

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public static function protectedPages(): iterable
    {
        yield 'dashboard' => ['/dashboard'];
        yield 'compare' => ['/compare'];
        yield 'targets' => ['/target'];
    }

    public function testDashboardShowsVolumePerEngineAndStatus(): void
    {
        $crawler = $this->client->request('GET', '/dashboard?refresh=1');

        self::assertResponseIsSuccessful();
        $engineTable = $crawler->filter('table')->first();
        foreach (['libre', 'deepl', 'lecto'] as $engine) {
            self::assertStringContainsString($engine, $engineTable->text());
        }
        self::assertStringContainsString('queued', $engineTable->text());
        // de→en pair row counts every target, regardless of kernel.enabled_locales.
        self::assertSelectorTextContains('body', 'de → en');
        self::assertSelectorExists('a[href="/compare"]');
    }

    public function testCompareShowsEnginesSideBySide(): void
    {
        $crawler = $this->client->request('GET', '/compare?sourceLocale=de&targetLocale=en');

        self::assertResponseIsSuccessful();
        $headers = $crawler->filter('thead th')->each(static fn ($th): string => trim($th->text()));
        self::assertSame(['Source', 'libre', 'deepl', 'lecto'], $headers);
        self::assertSelectorTextContains('tbody', 'Gruß aus Wien');
        self::assertSelectorTextContains('tbody', 'all agree');
        // The identical deepl row and the libre row make the second source comparable too;
        // the queued lecto row is not a finished result and must not be shown as one.
        self::assertSelectorTextContains('tbody', 'Kaiser Franz Joseph');
    }

    public function testCompareCanBeLimitedToEngines(): void
    {
        $crawler = $this->client->request('GET', '/compare?engines[]=deepl&engines[]=lecto');

        self::assertResponseIsSuccessful();
        $headers = $crawler->filter('thead th')->each(static fn ($th): string => trim($th->text()));
        self::assertSame(['Source', 'deepl', 'lecto'], $headers);
        self::assertStringNotContainsString('Kaiser Franz Joseph', $crawler->filter('tbody')->text(), 'lecto has no finished result for it');
    }

    public function testTargetBrowseFilters(): void
    {
        $crawler = $this->client->request('GET', '/target?engine=lecto&sourceLocale=de&marking=q');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Targets');
        self::assertCount(1, $crawler->filter('tbody tr'));
        self::assertSelectorTextContains('tbody', 'queued');
        self::assertSelectorTextContains('tbody', 'Kaiser Franz Joseph');
    }

    public function testSourcePageGroupsTargetsByLocaleAndEngine(): void
    {
        $crawler = $this->client->request('GET', '/source/'.$this->source->hash.'.html');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Gruß aus Wien');
        $headers = $crawler->filter('thead th')->each(static fn ($th): string => trim($th->text()));
        self::assertSame(['Locale', 'libre', 'deepl', 'lecto'], $headers);
    }

    public function testUnknownSourceIs404(): void
    {
        $this->client->request('GET', '/source/nope.html');

        self::assertResponseStatusCodeSame(404);
    }

    public function testEasyAdminTargetListRenders(): void
    {
        $this->client->request('GET', '/admin/target');

        self::assertResponseIsSuccessful();
    }

    private function insertTarget(Source $source, string $engine, ?string $text, string $marking): void
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->em->getConnection()->insert('target', [
            'key' => Target::calcKey($source, 'en', $engine),
            'source_id' => $source->getId(),
            'target_locale' => 'en',
            'engine' => $engine,
            'target_text' => $text,
            'marking' => $marking,
            'created_at' => $now,
            'updated_at' => $now,
            'provenance' => '{}',
        ]);
    }
}
