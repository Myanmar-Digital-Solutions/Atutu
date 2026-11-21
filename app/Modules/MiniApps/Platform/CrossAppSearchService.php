<?php

namespace App\Modules\MiniApps\Platform;

use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\Shared\Support\SearchText;
use Illuminate\Support\Str;
use Throwable;

/**
 * One query box for the whole super app.
 *
 * Mini apps publish catalogues as data on their manifest; this service runs them
 * with the same bounded, per-app limit so a single noisy table cannot crowd the
 * rest of the platform out of the results.
 */
class CrossAppSearchService
{
    public function __construct(
        private readonly ManifestRegistry $manifests,
        private readonly DeepLinkResolver $links,
    ) {}

    /**
     * @param  list<string>  $apps
     * @return array{term: string, total: int, limit_per_app: int, groups: list<array<string, mixed>>}
     */
    public function search(string $term, array $apps = [], ?int $perApp = null): array
    {
        $term = SearchText::normalize($term);
        $likes = SearchText::likes($term);
        $perApp = max(1, min(20, $perApp ?? (int) config('atutu.platform.search_per_app', 5)));
        $groups = [];

        if (mb_strlen($term) < 2) {
            return ['term' => $term, 'total' => 0, 'limit_per_app' => $perApp, 'groups' => []];
        }

        $wanted = $apps === [] ? null : array_values(array_unique($apps));

        foreach ($this->manifests->all() as $slug => $manifest) {
            if ($wanted !== null && ! in_array($slug, $wanted, true)) {
                continue;
            }

            foreach ($manifest->searches() as $search) {
                $items = $this->query($slug, $search, $likes, $perApp);

                if ($items === []) {
                    continue;
                }

                $groups[] = [
                    'app' => $slug,
                    'app_name' => $manifest->name(),
                    'color' => $manifest->color(),
                    'index' => $search->key,
                    'label' => $search->label,
                    'items' => $items,
                ];
            }
        }

        return [
            'term' => $term,
            'total' => array_sum(array_map(static fn (array $group): int => count($group['items']), $groups)),
            'limit_per_app' => $perApp,
            'groups' => $groups,
        ];
    }

    /**
     * @param  list<string>  $likes
     * @return list<array<string, mixed>>
     */
    private function query(string $slug, MiniAppSearch $search, array $likes, int $limit): array
    {
        try {
            $records = $search->query()
                ->where(function ($query) use ($search, $likes): void {
                    foreach ($search->columns as $column) {
                        foreach ($likes as $like) {
                            $query->orWhere($column, 'like', $like);
                        }
                    }
                })
                ->limit($limit)
                ->get();
        } catch (Throwable) {
            // A catalogue whose table is not migrated yet is simply absent.
            return [];
        }

        $items = [];

        foreach ($records as $record) {
            $params = $search->paramsFor($record);
            $link = $this->links->to($slug, $search->link, $params);

            if ($link === null) {
                continue;
            }

            $title = Str::limit(trim((string) ($record->{$search->titleColumn} ?? '')), 120);

            if ($title === '') {
                continue;
            }

            $items[] = array_filter([
                'title' => $title,
                'subtitle' => $search->subtitleColumn === null
                    ? null
                    : Str::limit(trim((string) ($record->{$search->subtitleColumn} ?? '')), 120),
                'target' => $link->toArray(),
            ], static fn (mixed $value): bool => $value !== null);
        }

        return $items;
    }
}
