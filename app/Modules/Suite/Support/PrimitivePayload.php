<?php

namespace App\Modules\Suite\Support;

use App\Modules\Suite\Models\Attachment;
use App\Modules\Suite\Models\Automation;
use App\Modules\Suite\Models\AutomationRun;
use App\Modules\Suite\Models\CustomField;
use App\Modules\Suite\Models\SavedView;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\Tag;

/**
 * The JSON the platform layer hands out.
 *
 * One shape for all four apps, because these are the same objects whichever
 * screen asked for them: a file, a tag, a field, a view, a rule.
 */
final class PrimitivePayload
{
    /**
     * @return array<string, mixed>
     */
    public static function attachment(Attachment $attachment): array
    {
        return [
            'id' => (int) $attachment->id,
            'subject' => [
                'type' => $attachment->subject_type,
                'id' => (int) $attachment->subject_id,
            ],
            'name' => $attachment->name,
            'kind' => $attachment->kind,
            'mime' => $attachment->mime,
            'size' => (int) $attachment->size,
            'human_size' => self::bytes((int) $attachment->size),
            'url' => '/api/v1/suite/attachments/'.$attachment->id.'/file',
            'uploaded_by' => self::member($attachment->uploader),
            'created_at' => $attachment->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function field(CustomField $field): array
    {
        return [
            'id' => (int) $field->id,
            'app' => $field->app,
            'app_label' => SuiteApps::name((string) $field->app),
            'subject_type' => $field->subject_type,
            'subject_label' => SuiteSubjects::label((string) $field->subject_type),
            'key' => $field->key,
            'label' => $field->label,
            'type' => $field->type,
            'options' => $field->choices(),
            'is_required' => (bool) $field->is_required,
            'is_active' => (bool) $field->is_active,
            'position' => (int) $field->position,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function tag(Tag $tag): array
    {
        return [
            'id' => (int) $tag->id,
            'app' => $tag->app,
            'name' => $tag->name,
            'slug' => $tag->slug,
            'used_on' => (int) ($tag->taggings_count ?? $tag->taggings()->count()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function view(SavedView $view): array
    {
        return [
            'id' => (int) $view->id,
            'app' => $view->app,
            'app_label' => SuiteApps::name((string) $view->app),
            'subject_type' => $view->subject_type,
            'name' => $view->name,
            'filters' => (array) $view->filters,
            'sort_by' => $view->sort_by,
            'sort_dir' => $view->sort_dir,
            'is_shared' => (bool) $view->is_shared,
            'owner' => self::member($view->owner),
            'created_at' => $view->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function automation(Automation $rule): array
    {
        return [
            'id' => (int) $rule->id,
            'name' => $rule->name,
            'app' => $rule->appKey(),
            'app_label' => SuiteApps::name($rule->appKey()),
            'subject_type' => $rule->subject_type,
            'subject_label' => SuiteSubjects::label((string) $rule->subject_type),
            'trigger' => $rule->trigger,
            'conditions' => array_map(
                static fn (array $c): array => [
                    'field' => $c['field'],
                    'op' => $c['op'],
                    'value' => $c['value'],
                    'reads_as' => FilterGrammar::describe([$c]),
                ],
                (array) $rule->conditions,
            ),
            'actions' => array_map(
                static fn (array $a): array => $a + ['reads_as' => PrimitivePayload::action((string) $a['type'], $a)],
                array_values(array_filter((array) $rule->actions, static fn ($a): bool => is_array($a))),
            ),
            'once_per_record' => (bool) $rule->once_per_record,
            'is_active' => (bool) $rule->is_active,
            'position' => (int) $rule->position,
            'last_run_at' => $rule->last_run_at?->toIso8601String(),
            'runs_count' => (int) ($rule->runs_count ?? 0),
            'created_at' => $rule->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function run(AutomationRun $run): array
    {
        return [
            'id' => (int) $run->id,
            'automation_id' => (int) $run->automation_id,
            'subject' => [
                'type' => $run->subject_type,
                'id' => (int) $run->subject_id,
            ],
            'outcome' => $run->outcome,
            'detail' => $run->detail,
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }

    /**
     * What a rule did, in the words a person wrote the rule in.
     *
     * @param  array<string, mixed>  $action
     */
    public static function action(string $type, array $action): string
    {
        return match ($type) {
            Automation::ACTION_SET => sprintf('set %s to %s', $action['field'] ?? '?', $action['value'] ?? '?'),
            Automation::ACTION_ASSIGN => 'hand it to seat '.($action['member_id'] ?? '?'),
            Automation::ACTION_ADD_TAG => 'tag it '.($action['name'] ?? '?'),
            Automation::ACTION_REMOVE_TAG => 'untag it '.($action['name'] ?? '?'),
            Automation::ACTION_LOG_ACTIVITY => 'log: '.($action['title'] ?? '?'),
            Automation::ACTION_NOTIFY => 'tell '.($action['to'] ?? 'assignee'),
            default => $type,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function member(?SuiteMember $member): ?array
    {
        return $member === null ? null : [
            'id' => (int) $member->id,
            'name' => $member->user?->name,
            'role' => $member->role,
        ];
    }

    private static function bytes(int $size): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $index = 0;
        $value = (float) max(0, $size);

        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            $index++;
        }

        return ($index === 0 ? (string) (int) $value : number_format($value, 1)).' '.$units[$index];
    }
}
