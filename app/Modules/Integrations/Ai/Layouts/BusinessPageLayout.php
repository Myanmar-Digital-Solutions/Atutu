<?php

namespace App\Modules\Integrations\Ai\Layouts;

use App\Modules\MiniApps\Models\Business;
use Illuminate\Database\Eloquent\Model;

class BusinessPageLayout implements LayoutTarget
{
    public const SECTIONS = [
        'overview',
        'highlights',
        'gallery',
        'menu',
        'hours',
        'amenities',
        'services',
        'price',
        'reviews',
        'location',
        'contact',
        'booking',
        'policies',
    ];

    public const HEROES = ['cover', 'gallery', 'menu', 'video', 'tour', 'plain'];

    private const REQUIRED = ['overview', 'location'];

    public function key(): string
    {
        return 'business_page';
    }

    public function label(): string
    {
        return 'Business public page';
    }

    public function subjectModel(): ?string
    {
        return Business::class;
    }

    public function findSubject(int $subjectId): ?Model
    {
        return Business::query()->find($subjectId);
    }

    public function candidates(int $limit): array
    {
        return Business::query()
            ->active()
            ->featured()
            ->whereNull('page_layout')
            ->orderByDesc('rating')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();
    }

    public function facts(?Model $subject): array
    {
        if (! $subject instanceof Business) {
            return [];
        }

        $links = array_filter([
            $subject->whatsappUrl(),
            ...array_values($subject->socialLinks()),
        ]);

        return [
            'name' => (string) $subject->name,
            'category' => $subject->categoryLabel(),
            'area' => (string) ($subject->area?->name ?? ''),
            'description' => mb_substr(trim((string) $subject->description), 0, 300),
            'has_overview' => trim((string) $subject->description) !== '',
            'has_highlights' => count($subject->highlightList()) > 0,
            'highlight_total' => count($subject->highlightList())
                + count($subject->awardList())
                + count($subject->certificationList()),
            'has_gallery' => ! empty($subject->photos),
            'has_menu' => ! empty($subject->menu_images),
            'has_hours' => ! empty($subject->opening_hours),
            'has_amenities' => count($subject->amenityLabels()) > 0,
            'has_services' => count($subject->serviceLabels()) > 0,
            'has_price' => $subject->priceRangeLabel() !== null
                || $subject->averageCostLabel() !== null
                || trim((string) $subject->price_note) !== '',
            'has_reviews' => $subject->reviews()->exists(),
            'has_location' => trim((string) $subject->address) !== '' || $subject->latitude !== null,
            'has_contact' => trim((string) $subject->phone) !== '' || $links !== [],
            'has_booking' => trim((string) $subject->booking_url) !== '',
            'has_video' => trim((string) $subject->video_url) !== '',
            'has_tour' => trim((string) $subject->virtual_tour_url) !== '',
            'has_policies' => trim((string) $subject->cancellation_policy) !== ''
                || trim((string) $subject->payment_note) !== '',
            'has_cover' => trim((string) $subject->cover_url) !== '',
        ];
    }

    public function prompt(array $facts): string
    {
        return "You design the block order of a public business page inside the Atutu app for a Myanmar audience.\n"
            .'Business: '.$facts['name'].' ('.$facts['category'].')'
            .($facts['area'] !== '' ? ' in '.$facts['area'] : '').".\n"
            .'Description: '.($facts['description'] !== '' ? $facts['description'] : '(none)').".\n"
            .'Blocks that have data and may be used: '.implode(', ', $this->available($facts)).".\n"
            .'Use only those blocks, each once, ordered so the information that decides a visit for this kind of '
            ."business comes first. ".implode(' and ', self::REQUIRED)." always appear.\n"
            ."hero is the media shown at the top; pick one of: ".implode(', ', $this->heroes($facts)).".\n"
            ."highlight_count is how many highlight, award or certification chips to show above the fold: 0 to "
            ."min(6, {$facts['highlight_total']}).\n"
            ."reason is one short sentence, at most 24 words, telling the owner why you ordered it this way.\n"
            .'Return JSON only: {"sections":["overview"],"hero":"cover","highlight_count":3,"reason":"..."}';
    }

    public function normalize(array $raw, array $facts): ?array
    {
        $available = $this->available($facts);

        if ($available === []) {
            return null;
        }

        $requested = is_array($raw['sections'] ?? null) ? $raw['sections'] : [];
        $ordered = [];

        foreach ($requested as $section) {
            $section = is_string($section) ? trim($section) : '';

            if (in_array($section, $available, true) && ! in_array($section, $ordered, true)) {
                $ordered[] = $section;
            }
        }

        if ($ordered === []) {
            return null;
        }

        $tail = [];

        foreach ([...self::REQUIRED, ...$available] as $section) {
            if (! in_array($section, $tail, true)) {
                $tail[] = $section;
            }
        }

        $ordered = array_merge($ordered, array_diff($tail, $ordered));

        $heroes = $this->heroes($facts);
        $hero = is_string($raw['hero'] ?? null) ? trim($raw['hero']) : '';

        if (! in_array($hero, $heroes, true)) {
            $hero = $heroes[0] ?? 'plain';
        }

        $chips = min(max(0, (int) ($raw['highlight_count'] ?? 0)), 6, max(0, (int) $facts['highlight_total']));
        $reason = trim(preg_replace('/\s+/', ' ', (string) ($raw['reason'] ?? '')) ?? '');

        return [
            'sections' => array_values($ordered),
            'hero' => $hero,
            'highlight_count' => $chips,
            'reason' => mb_substr($reason, 0, 200),
            'available_sections' => $available,
        ];
    }

    public function fallback(array $facts): array
    {
        return [
            'sections' => array_values(array_merge(
                $this->available($facts),
                array_diff(self::REQUIRED, $this->available($facts)),
            )),
            'hero' => $this->heroes($facts)[0] ?? 'plain',
            'highlight_count' => 0,
            'reason' => 'Default ordering for this business type.',
            'available_sections' => $this->available($facts),
        ];
    }

    public function canApply(): bool
    {
        return true;
    }

    public function apply(?Model $subject, array $layout): bool
    {
        if (! $subject instanceof Business || $subject->page_layout !== null) {
            return false;
        }

        $subject->forceFill([
            'page_layout' => [
                'sections' => $layout['sections'],
                'hero' => $layout['hero'],
                'highlight_count' => $layout['highlight_count'],
            ],
        ])->save();

        return true;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<int, string>
     */
    private function available(array $facts): array
    {
        return array_values(array_filter(
            self::SECTIONS,
            static fn (string $section): bool => (bool) ($facts['has_'.$section] ?? false),
        ));
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<int, string>
     */
    private function heroes(array $facts): array
    {
        return array_values(array_filter(
            self::HEROES,
            static fn (string $hero): bool => $hero === 'plain' || (bool) ($facts['has_'.$hero] ?? false),
        ));
    }
}
