<?php

namespace App\Modules\Dictionary\Support\Manifests;

use App\Modules\Dictionary\Models\DictionaryEntry;
use App\Modules\Dictionary\Models\DictionaryFavorite;
use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Myanmar–English lookups, voice search and saved words.
 */
final class DictionaryManifest extends AbstractMiniAppModule
{
    protected string $slug = 'dictionary';

    protected string $name = 'Myanmar Dictionary';

    protected string $description = 'Myanmar-English Dictionary၊ Translation၊ Voice Search နှင့် Learning။';

    protected string $icon = 'translate';

    protected string $color = '#0E7490';

    protected int $position = 34;

    protected string $module = 'Dictionary';

    /**
     * A searched list, a word detail and a saved shelf: exactly the shapes the kernel's
     * page renderer already draws with native widgets. Shipping the screens as a spec
     * means a new word format or a reordered layout is a release, not an app build.
     */
    protected string $delivery = BundleTier::SDUI;

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'dictionary', label: 'Dictionary'),
            'entry' => MiniAppLink::make('entry', 'dictionary', ['id', 'entry_id', 'term'], label: 'Word'),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'words',
                'Dictionary',
                DictionaryEntry::class,
                ['word', 'myanmar', 'synonyms', 'keywords'],
                'entry',
                'word',
                ['entry_id' => 'id', 'term' => 'word'],
                'part_of_speech',
            ),
        ];
    }

    public function entities(): array
    {
        return ['dictionary.entry'];
    }

    public function relatedApps(): array
    {
        return ['learning', 'public-services', 'bus-guide'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $saved = DictionaryFavorite::query()->where('user_id', $user->id)->count();

        if ($saved > 0) {
            return $this->entry($saved.' saved', StatusTone::INFO);
        }

        $words = DictionaryEntry::query()->count();

        return $words > 0
            ? $this->entry($this->number($words).' words', StatusTone::NEUTRAL)
            : null;
    }
}
