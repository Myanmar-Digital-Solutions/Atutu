<?php

namespace App\Modules\Simulation\Support;

/**
 * Who lives in the town.
 *
 * Occupations carry a salary band and the personality bias that comes with them, so
 * an electrician and a student disagree about overtime without any code having to
 * specialise either. `profession` is the string HireMe and the job board already
 * understand, which is what lets a citizen bid on real work.
 */
final class PersonaCatalog
{
    /** @var list<string> */
    public const GIVEN_NAMES = [
        'Aung', 'Kyaw', 'Zaw', 'Htet', 'Min', 'Moe', 'Hla', 'Mya', 'Khin', 'Aye',
        'Wai', 'Phyoe', 'Ei', 'Chaw', 'Hnin', 'Sandar', 'Thein', 'Soe', 'Tun', 'Kyi',
        'Phyo', 'Wunna', 'Htay', 'Lin', 'Ye', 'Nyi', 'Thu', 'Ninn', 'Su', 'Thiri',
        'Zin', 'Hlaing', 'Ko', 'Ma', 'Ba', 'Thet', 'Wai Wai', 'Zaw Min', 'Aye Myint', 'Htet Sining',
    ];

    /** @var list<string> */
    public const FAMILY_NAMES = [
        'Win', 'Oo', 'Tun', 'Aung', 'Moe', 'Kyaw', 'Zaw', 'Htet', 'Lin', 'Soe',
        'Myint', 'Thein', 'Hla', 'Maung', 'Ning', 'Thu', 'Wai', 'Phyo', 'Su', 'Aye',
    ];

    /**
     * Wards and townships a citizen can call home, kept to what the seeded
     * catalogues actually serve so travel and delivery distances stay honest.
     *
     * @var list<string>
     */
    public const HOME_AREAS = [
        'Yankin', 'Kamayut', 'Hlaing', 'Bahan', 'Insein', 'Dagon', 'Kyauktada',
        'Sanchaung', 'Thingangyun', 'Mingalar Taung Nyunt', 'South Okkalap', 'Hleguschen',
    ];

    /**
     * Rough township centres, because HireMe, taxi and delivery all measure distance
     * and a request with no coordinates cannot find a professional nearby.
     *
     * @var array<string, array{0: float, 1: float}>
     */
    public const HOME_COORDINATES = [
        'Yankin' => [16.8000, 96.1500],
        'Kamayut' => [16.8060, 96.1290],
        'Hlaing' => [16.8234, 96.1396],
        'Bahan' => [16.8060, 96.1450],
        'Insein' => [16.8066, 96.1101],
        'Dagon' => [16.7857, 96.1571],
        'Kyauktada' => [16.7756, 96.1525],
        'Sanchaung' => [16.8024, 96.1358],
        'Thingangyun' => [16.7902, 96.2014],
        'Mingalar Taung Nyunt' => [16.7980, 96.1810],
        'South Okkalap' => [16.7620, 96.1740],
        'Hleguschen' => [17.0960, 96.1830],
    ];

    /**
     * @return array{0: float, 1: float}
     */
    public static function coordinatesFor(string $area, float $latDrift = 0.0, float $lngDrift = 0.0): array
    {
        [$lat, $lng] = self::HOME_COORDINATES[$area] ?? [16.7860, 96.1560];

        return [round($lat + $latDrift, 6), round($lng + $lngDrift, 6)];
    }

    /**
     * `hire_profession` is always a HireProfile::PROFESSIONS value, because that is
     * the vocabulary HireMe validates bids against; `profession` is the label the
     * job board and the citizen's own profile show.
     *
     * @return list<array{occupation: string, profession: string, hire_profession: string, salary_min: int, salary_max: int, traits: array<string, float>, account_type: string}>
     */
    public static function occupations(): array
    {
        return [
            self::job('Electrician', 'electrician', 'electrician', 240000, 520000, ['industrious' => .85, 'frugal' => .6], 'professional'),
            self::job('Plumber', 'plumber', 'plumber', 220000, 480000, ['industrious' => .8, 'frugal' => .55], 'professional'),
            self::job('Motorbike driver', 'ride hailing driver', 'driver', 180000, 420000, ['industrious' => .9, 'social' => .5], 'professional'),
            self::job('Car driver', 'chauffeur', 'driver', 300000, 620000, ['industrious' => .75, 'punctual' => .8], 'professional'),
            self::job('Tailor', 'tailor', 'artist', 200000, 460000, ['industrious' => .8, 'frugal' => .7], 'professional'),
            self::job('Hairdresser', 'hair stylist', 'artist', 220000, 500000, ['social' => .8, 'hedonist' => .5], 'professional'),
            self::job('Cook', 'chef', 'chef', 220000, 520000, ['industrious' => .7, 'frugal' => .6], 'professional'),
            self::job('Waiter', 'waiter', 'other', 180000, 360000, ['social' => .75, 'industrious' => .6], 'normal'),
            self::job('Carpenter', 'carpenter', 'engineer', 260000, 560000, ['industrious' => .8, 'frugal' => .5], 'professional'),
            self::job('Mason', 'mason', 'engineer', 260000, 600000, ['industrious' => .85, 'frugal' => .55], 'professional'),
            self::job('Photographer', 'photographer', 'photographer', 300000, 700000, ['curious' => .8, 'hedonist' => .6], 'creator'),
            self::job('Graphic designer', 'graphic designer', 'designer', 400000, 900000, ['curious' => .85, 'hedonist' => .5], 'creator'),
            self::job('Web developer', 'web developer', 'developer', 700000, 1600000, ['industrious' => .8, 'curious' => .9], 'professional'),
            self::job('Accountant', 'accountant', 'accountant', 450000, 950000, ['frugal' => .9, 'punctual' => .85], 'professional'),
            self::job('Teacher', 'teacher', 'teacher', 300000, 640000, ['social' => .7, 'curious' => .7], 'professional'),
            self::job('Tutor', 'private tutor', 'teacher', 200000, 480000, ['social' => .6, 'curious' => .7], 'professional'),
            self::job('Nurse', 'nurse', 'nurse', 320000, 680000, ['industrious' => .85, 'punctual' => .8], 'professional'),
            self::job('Pharmacy clerk', 'pharmacy assistant', 'other', 260000, 520000, ['punctual' => .75, 'frugal' => .7], 'normal'),
            self::job('Pharmacist', 'pharmacist', 'other', 420000, 880000, ['punctual' => .8, 'frugal' => .75], 'professional'),
            self::job('Veterinarian', 'veterinarian', 'other', 380000, 820000, ['curious' => .75, 'social' => .5], 'professional'),
            self::job('Shop keeper', 'retailer', 'other', 250000, 900000, ['frugal' => .85, 'industrious' => .8], 'business'),
            self::job('Bakery owner', 'baker', 'chef', 300000, 1100000, ['industrious' => .9, 'frugal' => .7], 'business'),
            self::job('Tea shop owner', 'restaurateur', 'chef', 280000, 950000, ['social' => .8, 'frugal' => .6], 'business'),
            self::job('Delivery rider', 'courier', 'driver', 200000, 460000, ['industrious' => .9, 'punctual' => .6], 'normal'),
            self::job('University student', 'student', 'earner', 0, 120000, ['curious' => .8, 'social' => .85], 'student'),
            self::job('Job seeker', 'job seeker', 'earner', 0, 120000, ['industrious' => .7, 'curious' => .6], 'normal'),
            self::job('Freelance writer', 'writer', 'translator', 150000, 520000, ['curious' => .85, 'frugal' => .4], 'creator'),
            self::job('Make-up artist', 'make-up artist', 'artist', 260000, 720000, ['social' => .8, 'hedonist' => .75], 'creator'),
            self::job('Fitness trainer', 'fitness trainer', 'other', 280000, 680000, ['industrious' => .85, 'social' => .75], 'professional'),
            self::job('Yoga instructor', 'yoga instructor', 'other', 240000, 600000, ['social' => .7, 'hedonist' => .6], 'professional'),
            self::job('Florist', 'florist', 'artist', 200000, 520000, ['curious' => .7, 'hedonist' => .7], 'creator'),
            self::job('Interior stylist', 'interior stylist', 'designer', 320000, 780000, ['curious' => .8, 'hedonist' => .65], 'creator'),
            self::job('Goldsmith', 'goldsmith', 'artist', 350000, 900000, ['industrious' => .8, 'frugal' => .7], 'professional'),
            self::job('Aircon technician', 'air conditioning technician', 'engineer', 280000, 620000, ['industrious' => .8, 'curious' => .6], 'professional'),
            self::job('Phone repairer', 'phone repair technician', 'mechanic', 260000, 640000, ['curious' => .7, 'frugal' => .75], 'professional'),
            self::job('Security guard', 'security guard', 'other', 200000, 400000, ['punctual' => .85, 'industrious' => .7], 'normal'),
            self::job('Cleaner', 'cleaner', 'cleaner', 170000, 340000, ['industrious' => .85, 'frugal' => .8], 'normal'),
            self::job('Travel guide', 'tour guide', 'translator', 260000, 640000, ['social' => .9, 'hedonist' => .7], 'professional'),
            self::job('Doctor', 'doctor', 'doctor', 600000, 1400000, ['industrious' => .8, 'punctual' => .85], 'professional'),
            self::job('Lawyer', 'lawyer', 'lawyer', 500000, 1500000, ['industrious' => .8, 'punctual' => .85, 'frugal' => .6], 'professional'),
            self::job('Painter', 'painter', 'artist', 200000, 700000, ['curious' => .85, 'hedonist' => .55], 'creator'),
            self::job('Singer', 'singer', 'artist', 250000, 900000, ['social' => .85, 'hedonist' => .7], 'creator'),
            self::job('Social worker', 'social worker', 'other', 180000, 420000, ['social' => .9, 'industrious' => .6], 'professional'),
            self::job('Dhamma preacher', 'dhamma preacher', 'teacher', 120000, 360000, ['social' => .8, 'frugal' => .8], 'professional'),
            self::job('Financier', 'financier', 'accountant', 500000, 1600000, ['frugal' => .85, 'industrious' => .75], 'business'),
            self::job('Event organizer', 'event organizer', 'other', 300000, 1100000, ['social' => .85, 'punctual' => .8], 'business'),
            self::job('Book publisher', 'book publisher', 'translator', 350000, 1200000, ['curious' => .8, 'frugal' => .7], 'business'),
            self::job('Trader', 'trader', 'accountant', 400000, 2000000, ['frugal' => .8, 'industrious' => .85], 'business'),
            self::job('Logistics operator', 'logistics operator', 'other', 300000, 1200000, ['industrious' => .9, 'punctual' => .7], 'business'),
            self::job('Farmer', 'farmer', 'other', 150000, 420000, ['industrious' => .9, 'frugal' => .75], 'normal'),
            self::job('Fisherman', 'fisherman', 'other', 160000, 450000, ['industrious' => .85, 'frugal' => .7], 'normal'),
            self::job('Lorry driver', 'lorry driver', 'driver', 320000, 700000, ['industrious' => .85, 'punctual' => .75], 'professional'),
            self::job('Car mechanic', 'car mechanic', 'mechanic', 260000, 560000, ['curious' => .7, 'industrious' => .8], 'professional'),
            self::job('Architect', 'architect', 'engineer', 550000, 1300000, ['curious' => .85, 'punctual' => .75], 'professional'),
        ];
    }

    /**
     * @param  array<string, float>  $traits
     * @return array{occupation: string, profession: string, hire_profession: string, salary_min: int, salary_max: int, traits: array<string, float>, account_type: string}
     */
    private static function job(
        string $occupation,
        string $profession,
        string $hireProfession,
        int $min,
        int $max,
        array $traits,
        string $accountType,
    ): array {
        return [
            'occupation' => $occupation,
            'profession' => $profession,
            'hire_profession' => $hireProfession,
            'salary_min' => $min,
            'salary_max' => $max,
            'traits' => ['industrious' => .5, 'frugal' => .5, 'social' => .5, 'hedonist' => .5, 'curious' => .5, 'punctual' => .5] + $traits,
            'account_type' => $accountType,
        ];
    }

    /**
     * @return list<string>
     */
    public static function traitKeys(): array
    {
        return ['industrious', 'frugal', 'social', 'hedonist', 'curious', 'punctual'];
    }

    /**
     * The Jobs board categorises openings, so a citizen who advertises a vacancy has
     * to translate their own trade into that vocabulary.
     */
    public static function jobCategoryFor(string $hireProfession): string
    {
        return match ($hireProfession) {
            'developer', 'designer' => 'technology',
            'accountant' => 'finance',
            'teacher', 'translator' => 'education',
            'nurse', 'doctor' => 'healthcare',
            'chef' => 'hospitality',
            'driver' => 'logistics',
            'engineer', 'electrician', 'plumber', 'mechanic', 'cleaner' => 'construction',
            'artist', 'photographer' => 'marketing',
            default => 'other',
        };
    }

    /**
     * Businesses need someone to hire, so a slice of the population is drawn from
     * the roles that post jobs and run shops rather than the ones that answer them.
     *
     * @return list<array{occupation: string, profession: string, hire_profession: string, salary_min: int, salary_max: int, traits: array<string, float>, account_type: string}>
     */
    public static function employerRoles(): array
    {
        return array_values(array_filter(
            self::occupations(),
            static fn (array $role): bool => $role['account_type'] === 'business',
        ));
    }
}
