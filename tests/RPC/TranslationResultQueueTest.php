<?php
declare(strict_types=1);

namespace App\Tests\RPC;

use App\Message\TranslateBatchMessage;
use App\MessageHandler\TranslateBatchMessageHandler;
use App\Workflow\TargetWorkflowInterface as WF;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage;

/**
 * The queue subscriber contract (TranslationResultQueue): a submit answers what is already translated
 * inline and lists the rest as pending; the pending refs ride on the translate messages, and the handler
 * puts each result on the shared results queue. No subscription rows are written.
 *
 * The test env wires https://harvest.test/webhook/lingua as the queue subscriber, with an in-memory
 * results transport.
 */
final class TranslationResultQueueTest extends WebTestCase
{
    private const string SUBSCRIBER = 'https://harvest.test/webhook/lingua';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot(); // keep the in-memory results transport between calls
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->executeStatement('TRUNCATE target, source RESTART IDENTITY CASCADE');
        $this->em->getConnection()->executeStatement('TRUNCATE messenger_messages RESTART IDENTITY');
    }

    public function testKnownTranslationsComeBackInlineAndNothingIsQueued(): void
    {
        $this->submit(['Botella'], ['first']);
        $this->translateInDatabase('Botella', 'Bottle');
        $this->em->getConnection()->executeStatement('TRUNCATE messenger_messages RESTART IDENTITY');

        $result = $this->submit(['Botella', 'Botella'], ['larco#1', 'nbmapa#1']);

        self::assertSame([], $result['pending']);
        self::assertSame(0, $result['queued']);
        self::assertEqualsCanonicalizing(['larco#1', 'nbmapa#1'], array_column($result['translations'], 'ref'), 'one text, two refs: both answered');
        self::assertSame(['Bottle', 'Bottle'], array_column($result['translations'], 'text'));
        self::assertSame('libre', $result['translations'][0]['engine']);
        self::assertSame(0, $this->translateMessages());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM translation_subscription'), 'no subscription rows for a queue subscriber');
        self::assertSame([], $this->results());
    }

    public function testPendingRefsRideOnTheTranslateMessageAndAreAnsweredThroughTheQueue(): void
    {
        $result = $this->submit(['Cuenco', 'Cuenco'], ['larco#2', 'nbmapa#2']);

        self::assertEqualsCanonicalizing(['larco#2', 'nbmapa#2'], $result['pending']);
        self::assertSame([], $result['translations']);
        $messages = $this->dispatched();
        self::assertCount(1, $messages);
        self::assertEqualsCanonicalizing(['larco#2', 'nbmapa#2'], array_merge(...array_values($messages[0]->replies)));

        // Translated meanwhile (by this or another message): the handler still owes the refs a result.
        $this->translateInDatabase('Cuenco', 'Bowl');
        $this->handler()($messages[0]);

        $rows = $this->results();
        self::assertEqualsCanonicalizing(['larco#2', 'nbmapa#2'], array_column($rows, 'ref'));
        self::assertSame(['Bowl', 'Bowl'], array_column($rows, 'text'));
        self::assertSame('en', $rows[0]['targetLocale']);
    }

    public function testTheEnglishHubCarriesItsSpokesRefs(): void
    {
        $result = $this->submit(['Vasija'], ['larco#3'], ['en', 'fr']);

        self::assertSame(['larco#3'], $result['pending'], 'one ref, owed both the en and the fr result');
        $messages = $this->dispatched();
        self::assertCount(1, $messages, 'only the hub leg is dispatched first');
        self::assertSame('en', $messages[0]->targetLocale);
        self::assertCount(2, $messages[0]->replies, 'the hub message carries the fr target\'s ref for fanOut()');
    }

    public function testAnOrdinaryWebhookSubscriberStillGetsSubscriptions(): void
    {
        $this->submit(['Plato'], ['other-app-ref'], callbackUrl: 'https://other.example/webhook/lingua');

        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM translation_subscription'));
        self::assertSame([], $this->dispatched()[0]->replies);
    }

    /** @param list<string> $texts @param list<string> $refs @param list<string> $targets @return array<string, mixed> */
    private function submit(array $texts, array $refs, array $targets = ['en'], string $callbackUrl = self::SUBSCRIBER): array
    {
        $this->client->request('POST', '/api/v1', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'jsonrpc' => '2.0', 'method' => 'translateBatch', 'id' => '1',
            'params' => ['source' => 'es', 'target' => $targets, 'texts' => $texts, 'refs' => $refs, 'engine' => 'libre', 'callbackUrl' => $callbackUrl],
        ], JSON_THROW_ON_ERROR));
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('result', $body, json_encode($body));

        return $body['result'];
    }

    private function translateInDatabase(string $source, string $text): void
    {
        $this->em->getConnection()->executeStatement(
            "UPDATE target SET marking = ?, target_text = ? WHERE target_locale = 'en' AND source_id = (SELECT id FROM source WHERE text = ?)",
            [WF::PLACE_TRANSLATED, $text, $source],
        );
        $this->em->clear();
    }

    private function translateMessages(): int
    {
        return (int) $this->em->getConnection()->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'target.translate'");
    }

    /** @return list<TranslateBatchMessage> */
    private function dispatched(): array
    {
        $transport = self::getContainer()->get('messenger.transport.target.translate');
        $messages = [];
        foreach ($transport->get() as $envelope) {
            $messages[] = $envelope->getMessage();
            $transport->ack($envelope);
        }

        return $messages;
    }

    private function handler(): TranslateBatchMessageHandler
    {
        return self::getContainer()->get(TranslateBatchMessageHandler::class);
    }

    /** @return list<array<string, mixed>> result rows put on the shared results queue */
    private function results(): array
    {
        /** @var InMemoryTransport $queue */
        $queue = self::getContainer()->get('messenger.transport.lingua_results');
        $rows = [];
        foreach ($queue->getSent() as $envelope) {
            $message = $envelope->getMessage();
            self::assertInstanceOf(ConsumeRemoteEventMessage::class, $message);
            self::assertSame('translation.completed', $message->getEvent()->getName());
            array_push($rows, ...$message->getEvent()->getPayload()['translations']);
        }

        return $rows;
    }
}
