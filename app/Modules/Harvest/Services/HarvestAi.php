<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Services;

use App\Modules\Integrations\Ai\AiProviders;
use App\Modules\Integrations\Ai\Contracts\AiClient;
use Illuminate\Support\Str;
use Throwable;

/*
 * Where the AI is allowed to help: shaping what was already fetched.
 *
 * The harvester never asks a model what the bus fare is. It fetches a page or a
 * feed, and only then asks the assistant to read what came back into fields the
 * catalogue understands — dates, categories, a Myanmar gloss. The source text is
 * sent, so the answer is checkable against it in the queue, and a row the model
 * shaped alone gets a lower confidence so a reviewer looks closer.
 *
 * With no key configured or the driver disabled, every method here returns null
 * and the run continues: an unlovely row in the queue beats a nightly failure.
 */
final class HarvestAi
{
    /**
     * Calls left in the current run. Shape-by-model is a per-row cost, and a
     * 120-row feed would otherwise spend the night on one dictionary page, so the
     * runner opens a budget and the rest is done without the assistant.
     */
    private int $budget = 0;

    public function __construct(private readonly AiClient $ai) {}

    public function beginRun(): void
    {
        $this->budget = $this->configured()
            ? max(0, (int) config('harvest.ai.max_calls_per_run', 40))
            : 0;
    }

    public function callsLeft(): int
    {
        return $this->budget;
    }

    public function available(): bool
    {
        return $this->configured() && $this->budget > 0;
    }

    /**
     * Read a blob of source text into catalogue rows.
     *
     * @param  array<string, string>  $schema  field => what to put in it
     * @return list<array<string, mixed>>
     */
    public function rows(string $text, array $schema, string $subject): array
    {
        if (! $this->consume() || trim($text) === '') {
            return [];
        }

        $fields = [];

        foreach ($schema as $field => $hint) {
            $fields[] = '"'.$field.'": '.$hint;
        }

        $prompt = implode("\n", [
            'You extract structured data for a Myanmar consumer app catalogue.',
            'Subject: '.$subject.'.',
            'Return only JSON of the shape {"rows":[{...}]}. Each row has exactly these keys:',
            implode(', ', array_map(static fn (string $field): string => '"'.$field.'"', array_keys($schema))),
            'Field meanings: '.implode(' | ', $fields).'.',
            'Use null when the text does not say. Never invent a phone number, price, date or URL.',
            'Copy names and places exactly as written.',
            '',
            'Source text:',
            Str::limit($text, max(2000, (int) config('harvest.ai.max_prompt_chars', 24000)), ''),
        ]);

        try {
            $payload = $this->ai->generateJson($prompt);
        } catch (Throwable) {
            return [];
        }

        $rows = $payload['rows'] ?? $payload;

        if (! is_array($rows)) {
            return [];
        }

        $clean = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $clean[] = $row;
            }
        }

        return $clean;
    }

    /**
     * One short answer about a fetched thing, e.g. a translation of a gloss.
     */
    public function text(string $prompt): ?string
    {
        if (! $this->consume()) {
            return null;
        }

        try {
            $answer = trim(preg_replace('/\s+/u', ' ', $this->ai->generate($prompt)) ?? '');
        } catch (Throwable) {
            return null;
        }

        return $answer === '' ? null : Str::limit($answer, 900, '');
    }

    /**
     * A row the model shaped from prose rather than a typed field deserves less
     * trust than one a feed stated outright.
     */
    /**
     * Whether the assistant is configured at all, budget or not — used for the
     * note on a row, not for deciding to spend a call.
     */
    public function shapedByAi(): bool
    {
        return $this->configured();
    }

    private function consume(): bool
    {
        if (! $this->available()) {
            return false;
        }

        $this->budget--;

        return true;
    }

    private function configured(): bool
    {
        return (bool) config('harvest.ai.enabled', true)
            && AiProviders::isReady((string) config('services.ai.driver', ''));
    }
}
