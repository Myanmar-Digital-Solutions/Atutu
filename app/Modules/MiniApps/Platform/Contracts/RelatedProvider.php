<?php

namespace App\Modules\MiniApps\Platform\Contracts;

use App\Modules\MiniApps\Platform\RelatedCard;
use App\Modules\Users\Models\User;

/**
 * Answers "what else is relevant to this record?" on behalf of one entity type.
 *
 * The provider owns the knowledge of how its record relates to the rest of the
 * platform; the launcher only asks by entity type and id.
 */
interface RelatedProvider
{
    /**
     * The entity type answered, e.g. `shop.order`.
     */
    public function entityType(): string;

    /**
     * @return list<RelatedCard>
     */
    public function related(User $user, int $entityId): array;
}
