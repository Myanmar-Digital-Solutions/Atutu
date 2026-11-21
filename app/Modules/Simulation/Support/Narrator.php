<?php

namespace App\Modules\Simulation\Support;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Simulation\Activities\SimActivity;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Facades\Log;

/**
 * Writes the sentence a member actually reads about a citizen's day.
 *
 * Templates are the default and never fail: the journal has to be readable with no
 * network, no API key and forty citizens a minute. The AI pass is an optional
 * rewrite of the same line under a per-run call budget, and any error falls back to
 * the template rather than losing the entry — the fact came from the module, the
 * prose is decoration.
 */
final class Narrator
{
    /**
     * @param  array<string, mixed>  $facts
     */
    public function template(SimCitizen $citizen, SimActivity $activity, string $clock, array $facts = []): string
    {
        $name = (string) $citizen->personaValue('first_name', 'Someone');
        $where = (string) $citizen->personaValue('home_area', 'town');
        $subject = isset($facts['subject']) ? (string) $facts['subject'] : null;
        $amount = isset($facts['amount']) ? $this->money((int) $facts['amount']) : null;

        $line = match ($activity->category()) {
            SimAction::CATEGORY_WORK => $this->workLine($activity, $name, $facts, $amount),
            SimAction::CATEGORY_SOCIAL => $this->socialLine($activity, $name, $subject),
            SimAction::CATEGORY_FOOD => $subject === null
                ? "{$name} grabbed something to eat."
                : "{$name} ate at {$subject} near {$where}".($amount === null ? '' : " ({$amount})").'.',
            SimAction::CATEGORY_HOUSING => $subject === null
                ? "{$name} dealt with the place they live."
                : "{$name} sorted out lodging at {$subject}".($amount === null ? '' : " — {$amount}").'.',
            SimAction::CATEGORY_LEISURE => $activity->key() === 'learn.class.attend'
                ? $name.' sat in '.($this->text($facts, 'course') ?: 'a class').' with '.($this->text($facts, 'teacher') ?: 'the teacher').'.'
                : ($subject === null
                    ? "{$name} took the evening off."
                    : "{$name} took the evening off at {$subject}".($amount === null ? '' : " ({$amount})").'.'),
            default => $subject === null
                ? "{$name} ran an errand."
                : "{$name} handled an errand at {$subject}".($amount === null ? '' : " ({$amount})").'.',
        };

        return $clock === '' ? $line : $line.' ['.$clock.']';
    }

    private function workLine(SimActivity $activity, string $name, array $facts, ?string $amount): string
    {
        $subject = $this->text($facts, 'subject');

        return match ($activity->key()) {
            'work.shift' => $name.' worked a shift at '.($subject ?: 'work').' and took home '.($amount ?: 'pay').'.',
            'work.gig' => $name.' finished a gig'.($subject === null ? '' : ' — '.$subject).($amount === null ? '' : ' and earned '.$amount).'.',
            'work.bid' => $name.' quoted on '.($subject ?: 'a job in town').'.',
            'work.apply' => $name.' applied for '.($subject ?: 'a job').' — hoping this one sticks.',
            'work.sell' => $name.' sold '.($subject ?: 'something they made').($amount ? ' for '.$amount : '').'.',
            'work.kitchen.serve' => $name.' cooked '.($subject ?: 'the day\'s menu').' for '.($this->text($facts, 'diner') ?: 'a neighbour').'.',
            'work.shop.counter' => $name.' sold '.($subject ?: 'something off the shelf').' to '.($this->text($facts, 'customer') ?: 'a neighbour').'.',
            'work.book.publish' => $name.' put out '.($subject ?: 'a new title').' through '.($this->text($facts, 'press') ?: 'their own press').'.',
            'work.teahouse.host' => $name.' hosted a sitting at '.($subject ?: 'the tea shop').' for '.($this->text($facts, 'guest') ?: 'a neighbour').'.',
            'work.dining.table' => $name.' waited tables at '.($this->text($facts, 'venue') ?: 'a neighbour\'s restaurant').'.',
            'work.clinic.nursing' => $name.' ran '.($this->text($facts, 'visit') ?: 'a nursing round').' for '.($this->text($facts, 'patient') ?: 'a neighbour').'.',
            'work.tour.lead' => $name.' showed '.($this->text($facts, 'guest') ?: 'a neighbour').' around '.($this->text($facts, 'tour') ?: 'the town').'.',
            default => $subject === null
                ? $name.' kept working.'.($amount ? ' '.$amount.' came in.' : '')
                : $name.' did work at '.$subject.($amount ? ' — '.$amount.' came in.' : '.'),
        };
    }

    /**
     * One fact as prose, or null when the activity did not name it.
     *
     * @param  array<string, mixed>  $facts
     */
    private function text(array $facts, string $key): ?string
    {
        $value = $facts[$key] ?? null;

        return is_string($value) || is_numeric($value) ? trim((string) $value) ?: null : null;
    }

    private function socialLine(SimActivity $activity, string $name, ?string $subject): string
    {
        return match ($activity->key()) {
            'social.moment' => $name.' posted a moment'.($subject ? ': "'.$subject.'"' : '').'.',
            'social.chat' => $name.' caught up with '.($subject ?: 'a friend').' in chat.',
            'social.react' => $name.' liked and commented on what friends shared.',
            'social.contact' => $name.' added '.($subject ?: 'someone new').' to their contacts.',
            default => $subject === null
                ? $name.' spent time with people.'
                : $name.' spent time with '.$subject.'.',
        };
    }

    /**
     * One optional rewrite. Returns null when the AI is off, out of budget, or says
     * anything unusable, and the caller keeps the template.
     */
    public function polish(?string $line, SimCitizen $citizen, SimContext $ctx): ?string
    {
        if ($line === null || $line === '' || ! (bool) config('atutu.simulation.narration.ai', false)) {
            return null;
        }

        if (! $ctx->spendAiBudget()) {
            return null;
        }

        $language = (string) config('atutu.simulation.narration.language', 'my');
        $occupation = (string) $citizen->personaValue('occupation', 'worker');

        try {
            /** @var AiClient $ai */
            $ai = $ctx->service(AiClient::class);
            $prompt = 'Rewrite this one line of a daily diary entry so it sounds like a real '
                .$occupation.' from Myanmar wrote it. Keep every fact, name and amount; add no new events. '
                .'Reply with only the line, at most 22 words'
                .($language === 'my' ? ', in Burmese' : '').'. Line: '.$line;
            $text = trim((string) preg_replace('/\s+/', ' ', $ai->generate($prompt)));

            if ($text === '' || mb_strlen($text) > 240 || mb_strlen($text) < 8) {
                return null;
            }

            return $text;
        } catch (\Throwable $exception) {
            Log::warning('Simulation narration fell back to templates.', ['error' => $exception->getMessage()]);

            return null;
        }
    }

    private function money(int $amount): string
    {
        $currency = (string) config('atutu.wallet.currency', 'ATT');

        if ($amount === 0) {
            return 'no money changing hands';
        }

        return Money::format(abs($amount), $currency).($amount < 0 ? ' out' : ' in');
    }
}
