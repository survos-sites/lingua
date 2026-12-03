<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Target;
use Survos\LinguaBundle\Webhook\LinguaWebhookRequestParser;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * Results for a queue subscriber go straight onto the shared results queue (lingua.results, read by the
 * subscriber with the interop serializer): no subscription rows, no notifier, no paging.
 *
 * The contract with such a subscriber:
 *   - submit: the batch carries the subscriber's refs. Texts already translated come back inline in the
 *     response (`translations`); the rest are listed as `pending` and their refs ride on the translate
 *     messages (TranslateBatchMessage::$replies).
 *   - when a pending text is translated, one `translation.completed` message with its refs is put on the
 *     queue -- the same payload rows the HTTP webhook carries, so the subscriber has one consumer.
 *
 * A subscriber is a queue subscriber when its callback URL is the configured integration URL.
 */
final readonly class TranslationResultQueue
{
    public const string EVENT = 'translation.completed';

    public function __construct(
        private ?string $callbackUrl = null,
        private ?SenderInterface $sender = null,
    ) {
    }

    public function serves(?string $callbackUrl): bool
    {
        return null !== $this->sender && '' !== (string) $this->callbackUrl && trim((string) $callbackUrl) === $this->callbackUrl;
    }

    /** The result row for one ref, as the webhook payload carries it. @return array<string, mixed> */
    public static function row(Target $target, string $ref): array
    {
        return [
            'ref' => $ref,
            'targetLocale' => $target->targetLocale,
            ...array_intersect_key($target->provenance, array_flip(['provider', 'model', 'revision', 'profileVersion'])),
            'engine' => $target->provenance['engine'] ?? $target->engine, // the producer (a fallback may differ from the requested engine)
            'text' => $target->targetText,
            'identical' => $target->isIdentical,
            'sourceLocale' => $target->source?->locale,
        ];
    }

    public static function answered(Target $target): bool
    {
        return ($target->isTranslated || $target->isIdentical) && '' !== trim((string) $target->targetText);
    }

    /**
     * Publishes the answered targets' results for their refs; unanswered targets are left out.
     *
     * @param iterable<Target>             $targets
     * @param array<string, list<string>> $replies refs by target key
     *
     * @return int rows published
     */
    public function publish(iterable $targets, array $replies): int
    {
        $rows = [];
        foreach ($targets as $target) {
            if (!self::answered($target)) {
                continue;
            }
            foreach ($replies[(string) $target->key] ?? [] as $ref) {
                $rows[] = self::row($target, $ref);
            }
        }
        $sender = $this->sender ?? throw new \LogicException('No results queue is configured.');
        foreach (array_chunk($rows, TranslationNotifier::PAGE) as $page) {
            $event = new RemoteEvent(self::EVENT, 'q-'.bin2hex(random_bytes(8)), ['event' => self::EVENT, 'count' => \count($page), 'translations' => $page]);
            $sender->send(new Envelope(new ConsumeRemoteEventMessage(LinguaWebhookRequestParser::WEBHOOK_NAME, $event)));
        }

        return \count($rows);
    }
}
