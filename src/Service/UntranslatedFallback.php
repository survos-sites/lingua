<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;
use Survos\TranslatorBundle\Model\TranslationBatchRequest;
use Survos\TranslatorBundle\Service\TranslatorManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Re-sends what an engine handed back untranslated to that engine's fallback.
 *
 * LibreTranslate returns some input unchanged, typically title-cased phrases ("European
 * Archaeology Section", LibreTranslate#399); its maintainers put that down to the model. Which
 * engine falls back to which is configuration (app.untranslated_fallback, e.g. libre: lecto);
 * UntranslatedDetector decides which outputs count as untranslated.
 *
 * Used by both translation paths (TranslateBatchMessageHandler and the per-target TargetWorkflow),
 * so they cannot disagree. The caller keeps the Target's requested engine (its key); the returned
 * metadata says which engine produced each text, for the Target's provenance.
 */
final readonly class UntranslatedFallback
{
    public function __construct(
        private TranslatorManager $translators,
        private LoggerInterface $logger,
        /** engine => engine to re-send its untranslated outputs to */
        #[Autowire('%app.untranslated_fallback%')] private array $fallbacks = [],
    ) {
    }

    /**
     * @param list<string> $texts        what was sent
     * @param list<string> $translations what came back, parallel to $texts
     * @param array<string,mixed> $meta  the first engine's result metadata
     *
     * @return array{0: list<string>, 1: list<array<string,mixed>>} translations and per-text metadata
     */
    public function rescue(string $engine, string $source, string $target, array $texts, array $translations, array $meta): array
    {
        $metaByIndex = array_fill(0, \count($translations), $meta);
        $fallbackEngine = $this->fallbacks[$engine] ?? null;
        $fallback = null !== $fallbackEngine ? $this->translators->by($fallbackEngine) : null;
        if (null === $fallback) {
            return [$translations, $metaByIndex];
        }

        $retry = [];
        foreach ($texts as $i => $text) {
            if (UntranslatedDetector::isUntranslated($text, (string) ($translations[$i] ?? ''))) {
                $retry[$i] = $text;
            }
        }
        if ([] === $retry) {
            return [$translations, $metaByIndex];
        }

        try {
            $second = $fallback->translateBatch(new TranslationBatchRequest(texts: array_values($retry), source: $source, target: $target));
        } catch (\Throwable $e) {
            // Keep the first engine's text rather than lose the batch; it is still a result.
            $this->logger->warning('fallback to {fallback} failed, keeping {engine} output: {error}', ['fallback' => $fallbackEngine, 'engine' => $engine, 'error' => $e->getMessage()]);

            return [$translations, $metaByIndex];
        }
        if (\count($second->translatedTexts) !== \count($retry)) {
            return [$translations, $metaByIndex];
        }

        foreach (array_keys($retry) as $n => $i) {
            $translations[$i] = $second->translatedTexts[$n];
            $metaByIndex[$i] = ['engine' => $fallbackEngine, 'provider' => $fallbackEngine, 'fallbackFrom' => $engine];
        }
        $this->logger->info('fallback [{from}->{to}] {count} untranslated by {engine}, sent to {fallback}', [
            'from' => $source, 'to' => $target, 'count' => \count($retry), 'engine' => $engine, 'fallback' => $fallbackEngine,
        ]);

        return [$translations, $metaByIndex];
    }
}
