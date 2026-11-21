<?php

namespace App\Modules\MiniApps\Support\Manifest;

use Illuminate\Database\Eloquent\Builder;

/**
 * A catalogue a mini app contributes to unified cross-app search.
 *
 * Declaring it as data keeps the query building in one audited place: the kernel
 * applies the model scope, the term filter and the per-app limit, so no mini app
 * writes its own LIKE clause against another app's table.
 */
final class MiniAppSearch
{
    /**
     * @param  class-string  $model
     * @param  list<string>  $columns
     * @param  array<string, string>  $params  link param => model column
     * @param  (callable(Builder): Builder)|null  $where
     */
    private function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $model,
        public readonly array $columns,
        public readonly string $link,
        public readonly string $titleColumn,
        public readonly array $params = [],
        public readonly ?string $subtitleColumn = null,
        public readonly ?string $scope = null,
        public readonly mixed $where = null,
    ) {}

    /**
     * @param  class-string  $model
     * @param  list<string>  $columns
     * @param  array<string, string>  $params
     * @param  (callable(Builder): Builder)|null  $where
     */
    public static function make(
        string $key,
        string $label,
        string $model,
        array $columns,
        string $link,
        string $titleColumn,
        array $params = ['id' => 'id'],
        ?string $subtitleColumn = null,
        ?string $scope = null,
        ?callable $where = null,
    ): self {
        return new self($key, $label, $model, $columns, $link, $titleColumn, $params, $subtitleColumn, $scope, $where);
    }

    public function query(): Builder
    {
        $query = $this->model::query();

        if ($this->scope !== null && method_exists($this->model, 'scope'.ucfirst($this->scope))) {
            $query->{$this->scope}();
        }

        if ($this->where !== null) {
            $query = ($this->where)($query) ?? $query;
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    public function paramsFor(object $record): array
    {
        $params = [];

        foreach ($this->params as $param => $column) {
            $value = $record->{$column} ?? null;

            if ($value !== null) {
                $params[$param] = $value;
            }
        }

        return $params;
    }

    /**
     * @return array{key: string, label: string, link: string, columns: list<string>}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'link' => $this->link,
            'columns' => $this->columns,
        ];
    }
}
