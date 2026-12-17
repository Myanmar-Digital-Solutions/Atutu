<?php

namespace Tests\Unit;

use App\Modules\HireMe\Models\HireProfile;
use App\Modules\Simulation\Activities\SimActivity;
use App\Modules\Simulation\Support\ActivityRegistry;
use App\Modules\Simulation\Support\PersonaCatalog;
use Tests\TestCase;

/**
 * The persona promise, stated as a test: a town of specialists means every
 * occupation has a way to spend its day working as itself.
 *
 * Two routes count as work. A dedicated activity names the profession outright,
 * and the HireMe! route registers the citizen under their own trade so `work.bid`
 * and `work.gig` are them quoting on and finishing that trade. Anything else would
 * be a persona that walks around unemployed.
 */
class SimulationPersonaTest extends TestCase
{
    /**
     * Trades with no bespoke activity, earning through their HireMe! profile
     * instead. A new name here is a persona adopted without work.
     *
     * @var list<string>
     */
    private const HIRE_ONLY = [
        'accountant',
        'air conditioning technician',
        'architect',
        'car mechanic',
        'carpenter',
        'cleaner',
        'electrician',
        'florist',
        'goldsmith',
        'graphic designer',
        'hair stylist',
        'interior stylist',
        'job seeker',
        'make-up artist',
        'mason',
        'pharmacist',
        'phone repair technician',
        'photographer',
        'plumber',
        'security guard',
        'tailor',
        'veterinarian',
        'web developer',
    ];

    public function test_every_occupation_works_as_itself(): void
    {
        $dedicated = $this->dedicatedProfessions();
        $hireOnly = [];

        foreach (PersonaCatalog::occupations() as $role) {
            if (in_array($role['profession'], $dedicated, true)) {
                continue;
            }

            $hireOnly[] = $role['profession'];
        }

        sort($hireOnly);

        $this->assertSame(self::HIRE_ONLY, $hireOnly);
    }

    public function test_every_hire_only_trade_is_one_the_job_board_accepts(): void
    {
        $unsupported = [];

        foreach (PersonaCatalog::occupations() as $role) {
            if (! in_array($role['hire_profession'], HireProfile::PROFESSIONS, true)) {
                $unsupported[] = $role['profession'].' -> '.$role['hire_profession'];
            }
        }

        $this->assertSame([], $unsupported, 'Occupations whose HireMe! trade the module would reject: '
            .json_encode($unsupported));
    }

    public function test_every_activity_profession_is_a_real_occupation(): void
    {
        $catalog = array_column(PersonaCatalog::occupations(), 'profession');
        $unknown = [];

        foreach ($this->registry()->all() as $key => $activity) {
            foreach ($activity->professions() as $profession) {
                if (! in_array($profession, $catalog, true)) {
                    $unknown[] = $key.': '.$profession;
                }
            }
        }

        $this->assertSame([], $unknown, 'Activity professions missing from the persona catalog: '
            .json_encode($unknown));
    }

    /**
     * @return list<string>
     */
    private function dedicatedProfessions(): array
    {
        $claimed = [];

        foreach ($this->registry()->all() as $activity) {
            foreach ($activity->professions() as $profession) {
                $claimed[] = $profession;
            }
        }

        return array_values(array_unique($claimed));
    }

    private function registry(): ActivityRegistry
    {
        $registry = app(ActivityRegistry::class);

        // Resolving every activity also proves each one is constructible, which is
        // what the engine relies on when it discovers them from the folder.
        foreach ($registry->all() as $activity) {
            $this->assertInstanceOf(SimActivity::class, $activity);
        }

        return $registry;
    }
}
