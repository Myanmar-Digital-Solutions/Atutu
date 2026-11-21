<?php

namespace App\Modules\MiniApps\Support;

/**
 * The tone vocabulary the launcher paints tile status lines with.
 */
final class StatusTone
{
    public const NEUTRAL = 'neutral';

    public const INFO = 'info';

    public const ACTIVE = 'active';

    public const POSITIVE = 'positive';

    public const WARNING = 'warning';

    /**
     * @var list<string>
     */
    public const ALL = [self::NEUTRAL, self::INFO, self::ACTIVE, self::POSITIVE, self::WARNING];
}
