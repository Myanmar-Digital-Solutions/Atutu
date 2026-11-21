<?php

namespace App\Modules\Simulation\Support;

use App\Modules\Users\Models\User;

/**
 * Refuses to let the engine run where it would do damage.
 *
 * The engine writes real rows — orders, bookings, ledger entries — so the check is
 * not a nicety. It stays out of production unless an operator says so twice: once
 * by enabling the module and once by naming production as allowed, and even then it
 * stops if the payment driver is still the local mock.
 */
final class SimGuard
{
    /**
     * @return string|null null when the engine may run
     */
    public static function runnable(?string $country = null, bool $force = false): ?string
    {
        if (! $force && ! (bool) config('atutu.simulation.enabled', false)) {
            return 'The simulation is disabled. Set ATUTU_SIM_ENABLED=true (or pass --force) to run it.';
        }

        if (app()->isProduction() && ! (bool) config('atutu.simulation.allow_in_production', false)) {
            return 'Refusing to simulate people on a production deployment. '
                .'Set ATUTU_SIM_ALLOW_PRODUCTION=true only if you know what that means.';
        }

        if (app()->isProduction() && (string) config('atutu.payments.driver', 'mock') === 'mock') {
            return 'The mock payment driver cannot settle simulated purchases in production.';
        }

        $countries = array_map('strtoupper', (array) config('atutu.simulation.countries', ['MM']));

        if ($country !== null && $countries !== [] && ! in_array(strtoupper($country), $countries, true)) {
            return $country.' is not a market the simulation is allowed to run in ('.implode(',', $countries).').';
        }

        return null;
    }

    /**
     * Never let the engine take over an account a real person owns.
     */
    public static function claims(?User $user): bool
    {
        return $user === null || (bool) $user->is_simulated;
    }

    public static function simulated(?User $user): bool
    {
        return $user?->is_simulated === true;
    }
}
