<?php

namespace Database\Seeders;

use App\Modules\HireMe\Models\HireProfile;
use App\Modules\Legal\Models\LegalMatter;
use App\Modules\Legal\Models\LegalUpdate;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The lawyers a Legal matter is opened against, and one running case file.
 *
 * A matter may only be held by an approved HireMe lawyer, and both sources of those
 * profiles miss the trade: applications bring in the professions people actually ask
 * for, and the simulated town drew 54 citizens without ever picking the Lawyer
 * persona. So the picker on the Legal form answers "no approved lawyer matches that
 * name" and a member never reaches a case file.
 *
 * Rows are written the way the town writes its own, claimed rather than overwritten,
 * and the case file is only laid down for a member who holds no matters at all.
 */
class LegalSeeder extends Seeder
{
    /** @var list<array<string, mixed>> */
    private const LAWYERS = [
        [
            'name' => 'Daw Khin Myo Thet',
            'phone' => '+959100000201',
            'area' => 'Insein',
            'latitude' => 16.8930,
            'longitude' => 96.1370,
            'experience_years' => 19,
            'hourly_rate' => 6000,
            'licence' => 'LB/1042/1998',
            'online' => true,
            'about' => 'Civil and land practice in Insein and Hmawbi, with ten years before the High Court.',
        ],
        [
            'name' => 'U Mya Thein',
            'phone' => '+959100000202',
            'area' => 'Kyauktada',
            'latitude' => 16.7800,
            'longitude' => 96.1550,
            'experience_years' => 12,
            'hourly_rate' => 5200,
            'licence' => 'LB/2287/2006',
            'online' => true,
            'about' => 'Contract, debt and company registration work around the downtown offices.',
        ],
        [
            'name' => 'Ko Zaw Min',
            'phone' => '+959100000203',
            'area' => 'Mingaladon',
            'latitude' => 16.8680,
            'longitude' => 96.1310,
            'experience_years' => 7,
            'hourly_rate' => 4000,
            'licence' => 'LB/5510/2014',
            'online' => true,
            'about' => 'Criminal defence and bail applications at the township courts.',
        ],
        [
            'name' => 'Daw Ninn Aye',
            'phone' => '+959100000204',
            'area' => 'Thaketa',
            'latitude' => 16.8210,
            'longitude' => 96.1900,
            'experience_years' => 23,
            'hourly_rate' => 7400,
            'licence' => 'LB/0719/1994',
            'online' => false,
            'about' => 'Family and inheritance matters, wills and notarial attestation.',
        ],
    ];

    public function run(): void
    {
        $practising = [];

        foreach (self::LAWYERS as $lawyer) {
            $profile = $this->practise($lawyer);

            if ($profile !== null) {
                $practising[] = $profile;
            }
        }

        if ($practising !== []) {
            $this->layCaseFile($practising[0]);
        }
    }

    /**
     * @param  array<string, mixed>  $lawyer
     */
    private function practise(array $lawyer): ?HireProfile
    {
        $phone = (string) $lawyer['phone'];
        $user = User::query()->byPhone($phone)->first();

        if ($user !== null && trim((string) $user->name) !== trim((string) $lawyer['name'])) {
            // A number that already answers to somebody else is not ours to trade,
            // however empty the profile table looks beside it.
            return null;
        }

        if ($user !== null && HireProfile::query()
            ->where('user_id', $user->id)
            ->where('profession', '!=', HireProfile::PROFESSION_LAWYER)
            ->exists()
        ) {
            return null;
        }

        $user ??= User::query()->create([
            'phone' => $phone,
            'name' => (string) $lawyer['name'],
        ]);

        $username = 'advocate.'.Str::slug((string) $lawyer['name'], '.');

        if ($user->username === null && ! User::query()->byUsername($username)->exists()) {
            $user->forceFill(['username' => $username])->save();
        }

        $changes = array_filter([
            'name' => $user->name === null ? (string) $lawyer['name'] : null,
            'country_code' => $user->country_code === null ? (string) config('atutu.default_country_code', '95') : null,
            'location_city' => $user->location_city === null ? (string) $lawyer['area'] : null,
            'about' => $user->about === null ? (string) $lawyer['about'] : null,
            'verified_at' => $user->verified_at === null ? now() : null,
        ], static fn (mixed $value): bool => $value !== null);

        if ($changes !== []) {
            $user->forceFill($changes)->save();
        }

        return HireProfile::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'provider_type' => HireProfile::PROVIDER_INDIVIDUAL,
                'profession' => HireProfile::PROFESSION_LAWYER,
                'headline' => 'Lawyer — '.$lawyer['area'].', Yangon',
                'bio' => (string) $lawyer['about'],
                'license_number' => (string) $lawyer['licence'],
                'hourly_rate' => (int) $lawyer['hourly_rate'],
                'currency' => 'MMK',
                'experience_years' => (int) $lawyer['experience_years'],
                'service_radius_km' => 12,
                'base_address' => $lawyer['area'].', Yangon',
                'latitude' => (float) $lawyer['latitude'],
                'longitude' => (float) $lawyer['longitude'],
                'location_updated_at' => now(),
                'is_online' => (bool) $lawyer['online'],
                'available_now' => true,
                // Approved the way a simulated profile is: it exists so the trade has
                // practitioners to instruct, not as a vetted professional.
                'status' => HireProfile::STATUS_APPROVED,
                'approved_at' => now(),
                'metadata' => ['source' => 'seeder'],
            ],
        );
    }

    /**
     * One open matter with a diary note and a hearing waiting, so the case file a
     * member lands on is a file rather than an empty list.
     */
    private function layCaseFile(HireProfile $lawyer): void
    {
        if (LegalMatter::query()->where('metadata->source', 'seeder')->exists()) {
            // One file is the demo. A second run must not hand out more, or the
            // town fills up with identical disputes every time it is seeded.
            return;
        }

        $client = $this->demoClient();

        if ($client === null || $client->id === $lawyer->user_id) {
            return;
        }

        DB::transaction(function () use ($client, $lawyer): void {
            $opened = now()->subDays(12);

            $matter = LegalMatter::query()->create([
                'number' => $this->number(),
                'lawyer_id' => $lawyer->user_id,
                'client_id' => $client->id,
                'kind' => 'land',
                'title' => 'Boundary dispute over the 60 ft by 80 ft plot at South Okkalap',
                'summary' => 'The neighbour fenced along the eastern line claimed by the '
                    .'client\'s 1997 sale deed. An ad-interim injunction holds the status quo '
                    .'while the township revenue office produces the original form 7.',
                'forum' => 'Insein Township Court',
                'court_case_number' => 'C-118/2026',
                'fee' => 0,
                'currency' => (string) config('atutu.legal.currency', 'MMK'),
                'status' => LegalMatter::STATUS_OPEN,
                'updates_count' => 2,
                'opened_at' => $opened,
                'metadata' => ['source' => 'seeder'],
            ]);

            $matter->updates()->create([
                'author_id' => $lawyer->user_id,
                'kind' => LegalUpdate::KIND_NOTE,
                'body' => 'Instructions taken. The original sale deed and the form 7 are filed '
                    .'with certified copies, and the revenue officer has been asked to mark the '
                    .'eastern boundary on the sketch.',
                'created_at' => $opened->addDays(3),
                'updated_at' => $opened->addDays(3),
            ]);

            $matter->updates()->create([
                'author_id' => $lawyer->user_id,
                'kind' => LegalUpdate::KIND_HEARING,
                'body' => 'Arguments on the ad-interim injunction were recorded. The court kept '
                    .'the status quo on the eastern boundary and posted the matter for evidence.',
                'hearing_at' => now()->addDays(9)->setTime(9, 30),
                'court' => 'Insein Township Court',
                'appearance' => LegalUpdate::APPEARANCE_IN_PERSON,
                'created_at' => now()->subDays(2),
                'updated_at' => now()->subDays(2),
            ]);
        });
    }

    private function demoClient(): ?User
    {
        $candidates = collect([
            User::query()->byPhone('+959100000001')->first(),
            User::query()->byPhone('+959100000002')->first(),
            User::query()->where('is_admin', true)->orderBy('id')->first(),
        ])->filter();

        foreach ($candidates as $candidate) {
            if ((bool) $candidate->is_simulated) {
                continue;
            }

            $held = LegalMatter::query()
                ->where('client_id', $candidate->id)
                ->orWhere('lawyer_id', $candidate->id)
                ->exists();

            if (! $held) {
                return $candidate;
            }
        }

        return null;
    }

    private function number(): string
    {
        do {
            $number = 'LM-'.now()->format('ymd').strtoupper(Str::random(8));
        } while (LegalMatter::query()->where('number', $number)->exists());

        return $number;
    }
}
