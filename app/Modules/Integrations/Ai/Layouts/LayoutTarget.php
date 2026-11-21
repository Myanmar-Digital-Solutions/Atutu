<?php

namespace App\Modules\Integrations\Ai\Layouts;

use Illuminate\Database\Eloquent\Model;

interface LayoutTarget
{
    public function key(): string;

    public function label(): string;

    /**
     * Model class holding the subject, or null for platform-wide targets.
     *
     * @return class-string<Model>|null
     */
    public function subjectModel(): ?string;

    public function findSubject(int $subjectId): ?Model;

    /**
     * Subjects that have no layout yet and are worth spending an AI call on.
     *
     * @return array<int, int>
     */
    public function candidates(int $limit): array;

    /**
     * @return array<string, mixed>
     */
    public function facts(?Model $subject): array;

    /**
     * @param  array<string, mixed>  $facts
     */
    public function prompt(array $facts): string;

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>|null
     */
    public function normalize(array $raw, array $facts): ?array;

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    public function fallback(array $facts): array;

    /**
     * @param  array<string, mixed>  $layout
     */
    public function apply(?Model $subject, array $layout): bool;
}
