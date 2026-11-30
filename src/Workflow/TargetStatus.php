<?php

declare(strict_types=1);

namespace App\Workflow;

/**
 * Display view of a Target's marking. The workflow stores one-letter places
 * (TargetWorkflowInterface::PLACE_*); pages show these labels and colours instead of the raw codes.
 *
 * Identical is a success (the engine returned the source text, e.g. a proper name), so it is
 * never coloured as an error.
 */
enum TargetStatus: string
{
    case Translated = TargetWorkflowInterface::PLACE_TRANSLATED;
    case Identical = TargetWorkflowInterface::PLACE_IDENTICAL;
    case Queued = TargetWorkflowInterface::PLACE_QUEUED;
    case Pending = TargetWorkflowInterface::PLACE_UNTRANSLATED;

    public function label(): string
    {
        return match ($this) {
            self::Translated => 'translated',
            self::Identical => 'identical',
            self::Queued => 'queued',
            self::Pending => 'pending',
        };
    }

    /** Tabler colour name, used as bg-{color} / bg-{color}-lt. */
    public function color(): string
    {
        return match ($this) {
            self::Translated => 'green',
            self::Identical => 'teal',
            self::Queued => 'blue',
            self::Pending => 'yellow',
        };
    }

    public function isDone(): bool
    {
        return $this === self::Translated || $this === self::Identical;
    }

    public function description(): string
    {
        return match ($this) {
            self::Translated => 'Translated: the engine returned text that differs from the source.',
            self::Identical => 'Identical: the engine returned the source text unchanged (names, codes). A finished result.',
            self::Queued => 'Queued: sent to an external worker, result not back yet.',
            self::Pending => 'Pending: no result yet.',
        };
    }
}
