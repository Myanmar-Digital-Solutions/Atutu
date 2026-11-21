<?php

namespace App\Modules\MiniApps\Platform;

use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;

/**
 * Maps capability names to the handler that answers them.
 *
 * Handlers live in their owning module under `Platform`, so a mini app publishes a
 * capability by adding a class next to the code it operates on.
 */
class CapabilityRegistry
{
    /** @var array<string, class-string<CapabilityHandler>>|null */
    private ?array $handlers = null;

    public function __construct(private readonly ClassLocator $locator) {}

    /**
     * @return array<string, class-string<CapabilityHandler>>
     */
    public function all(): array
    {
        if ($this->handlers !== null) {
            return $this->handlers;
        }

        $handlers = [];

        foreach ($this->locator->classes('app/Modules/*/Platform/*.php') as $class) {
            if (! is_a($class, CapabilityHandler::class, true)) {
                continue;
            }

            $capability = app($class)->capability();
            $handlers[$capability] = $class;
        }

        ksort($handlers);

        return $this->handlers = $handlers;
    }

    public function handlerFor(string $capability): ?CapabilityHandler
    {
        $class = $this->all()[$capability] ?? null;

        return $class === null ? null : app($class);
    }

    public function has(string $capability): bool
    {
        return isset($this->all()[$capability]);
    }

    /**
     * @return list<string>
     */
    public function handled(): array
    {
        return array_keys($this->all());
    }

    public function flush(): void
    {
        $this->handlers = null;
    }
}
