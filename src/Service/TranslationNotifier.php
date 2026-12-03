<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\TranslationSubscription;
use App\Repository\TranslationSubscriptionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage;
use Survos\LinguaBundle\Webhook\LinguaWebhookRequestParser;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Messenger\SendWebhookMessage;
use Symfony\Component\Webhook\Subscriber;

/**
 * Turns finished translations into `translation.completed` webhooks.
 *
 * This is the answer to the question the whole feature exists for: *how does a client know a
 * string has been translated?* Until now it did not — `lingua:pull` polled, which meant either
 * a cron that mostly finds nothing or a human noticing that a locale looks empty.
 *
 * ## Batching is the point
 *
 * One webhook carries up to {@see self::PAGE} translations for one subscriber, with the text
 * inline. Inline rather than "come and fetch them" for two reasons: a translated UI string is
 * a few dozen bytes, so a page of them is smaller than the round trip that would replace it,
 * and a self-contained payload means the client's write path has no dependency on lingua being
 * up at the moment it processes the queue.
 *
 * ## Identity
 *
 * Each row is keyed by `clientRef` — the subscriber's OWN `Str.code`, recorded when it pushed.
 * The receiver writes `StrTranslation` against it directly. Nothing in this payload asks the
 * client to reverse a hash, which is what `lingua:pull` has to do today.
 */
final class TranslationNotifier
{
    /**
     * Translations per webhook. Sized so the body stays well inside any proxy's default body
     * limit while still collapsing a locale's worth of UI strings into a few deliveries.
     */
    public const int PAGE = 500;

    public const string EVENT_TRANSLATION_COMPLETED = 'translation.completed';

    public function __construct(
        private readonly TranslationSubscriptionRepository $subscriptions,
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(default::LINGUA_WEBHOOK_SECRET)%')]
        private readonly ?string $secret = null,
        // An exact subscriber URL selects AMQP delivery. Other subscribers keep HTTP.
        private readonly ?string $integrationCallbackUrl = null,
        private readonly ?SenderInterface $integrationSender = null,
    ) {
    }

    /**
     * Announce one page for every subscriber that has something waiting.
     *
     * @return array{queued:int, translations:int, full:bool} `full` means at least one
     *         subscriber filled a whole page, i.e. there is certainly more to send right now
     */
    public function flushAll(): array
    {
        $queued = 0;
        $translations = 0;
        $full = false;

        foreach ($this->subscriptions->pendingCallbackUrls() as $url) {
            $sent = $this->flush($url);
            if ($sent === 0) {
                continue;
            }
            $queued++;
            $translations += $sent;
            $full = $full || $sent >= self::PAGE;
        }

        return ['queued' => $queued, 'translations' => $translations, 'full' => $full];
    }

    /**
     * Announce one page to one subscriber.
     *
     * @return int translations included (0 = nothing was pending, no webhook queued)
     */
    public function flush(string $callbackUrl): int
    {
        $integration = null !== $this->integrationCallbackUrl && $callbackUrl === $this->integrationCallbackUrl;
        if (!$integration && ($this->secret ?? '') === '') {
            // Fail closed, exactly as mediary does: an unsigned webhook is worse than a late
            // one, because the receiver's whole authorisation story is this secret.
            $this->logger->error('LINGUA_WEBHOOK_SECRET is not set — refusing to send unsigned webhook to {url}', [
                'url' => $callbackUrl,
            ]);

            return 0;
        }

        $pending = $this->subscriptions->pendingFor($callbackUrl, self::PAGE);
        if ($pending === []) {
            return 0;
        }

        $now = new \DateTimeImmutable('now');

        $event = new RemoteEvent(
            self::EVENT_TRANSLATION_COMPLETED,
            \sprintf('%d-%d', $pending[0]->id, \count($pending)),
            $this->payload($pending),
        );
        if ($integration) {
            // The same message WebhookController normally queues in the receiving app.
            // Send directly through its configured interop transport, without local bus routing.
            $sender = $this->integrationSender ?? throw new \LogicException('Integration subscriber has no result sender.');
            $sender->send(new Envelope(new ConsumeRemoteEventMessage(LinguaWebhookRequestParser::WEBHOOK_NAME, $event)));
        } else {
            $this->bus->dispatch(new SendWebhookMessage(new Subscriber($callbackUrl, $this->secret), $event));
        }

        foreach ($pending as $subscription) {
            $subscription->notifiedAt = $now;
        }
        $this->em->flush();

        $this->logger->info('translation.completed queued: {count} → {url}', [
            'count' => \count($pending),
            'url' => $callbackUrl,
        ]);

        return \count($pending);
    }

    /**
     * @param TranslationSubscription[] $subscriptions
     *
     * @return array<string,mixed>
     */
    private function payload(array $subscriptions): array
    {
        $translations = [];

        foreach ($subscriptions as $subscription) {
            $target = $subscription->target;

            $translations[] = [
                // The subscriber's key, not ours — see the class docblock.
                'ref' => $subscription->clientRef,
                'targetLocale' => $target->targetLocale,
                ...array_intersect_key($target->provenance, array_flip(['provider', 'model', 'revision', 'profileVersion'])),
                'engine' => $target->provenance['engine'] ?? $target->engine, // the producer (a fallback may differ from the requested engine)
                'text' => $target->targetText,
                // `identical` is a real outcome, not a failure: the engine returned the source
                // unchanged. Passed through so a client can tell "translated to the same
                // string" from "translated", which matters for review queues.
                'identical' => $target->isIdentical,
                'sourceLocale' => $target->source?->locale,
            ];
        }

        return [
            'event' => self::EVENT_TRANSLATION_COMPLETED,
            'count' => \count($translations),
            'translations' => $translations,
        ];
    }
}
