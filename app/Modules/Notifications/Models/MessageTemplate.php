<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class MessageTemplate extends Model
{
    use BelongsToWorkspace;

    public const KIND_EMAIL = 'email';

    public const KIND_SMS = 'sms';

    public const KIND_IN_APP = 'in_app';

    public const KINDS = [self::KIND_EMAIL, self::KIND_SMS, self::KIND_IN_APP];

    protected $table = 'message_templates';

    protected $fillable = [
        'kind',
        'key',
        'name',
        'subject',
        'body',
        'placeholders',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'placeholders' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Workspace templates shadow platform templates (workspace_id null) on the
     * same key, so a workspace can restyle a system message without forking it.
     */
    public function scopeEffective(Builder $query, int $workspaceId, string $kind, string $key): Builder
    {
        return $query->where('kind', $kind)
            ->where('key', $key)
            ->where('is_active', true)
            ->orderByRaw('case when workspace_id = ? then 0 else 1 end', [$workspaceId]);
    }

    public function render(array $variables = []): string
    {
        $rendered = (string) $this->body;

        foreach ($variables as $name => $value) {
            $rendered = str_replace('{{'.$name.'}}', (string) $value, $rendered);
        }

        return $rendered;
    }
}
