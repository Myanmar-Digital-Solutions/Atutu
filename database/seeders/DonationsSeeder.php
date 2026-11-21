<?php

namespace Database\Seeders;

use App\Modules\Donations\Models\DonationCampaign;
use Illuminate\Database\Seeder;

class DonationsSeeder extends Seeder
{
    public function run(): void
    {
        $campaigns = [
            [
                'title' => 'Clean water for rural schools',
                'slug' => 'clean-water-rural-schools',
                'organization' => 'Mingalar Foundation',
                'category' => DonationCampaign::CATEGORY_EDUCATION,
                'description' => 'Install rainwater tanks and filtration systems for 24 village schools across Magway Region.',
                'goal_amount' => 20000000,
                'ends_in_days' => 45,
                'is_featured' => true,
                'position' => 0,
            ],
            [
                'title' => 'Emergency flood relief',
                'slug' => 'emergency-flood-relief',
                'organization' => 'Yangon Rescue Network',
                'category' => DonationCampaign::CATEGORY_DISASTER_RELIEF,
                'description' => 'Food, clean water and temporary shelter for families displaced by seasonal flooding.',
                'goal_amount' => 50000000,
                'ends_in_days' => 20,
                'is_featured' => true,
                'position' => 1,
            ],
            [
                'title' => 'Free clinic medicines',
                'slug' => 'free-clinic-medicines',
                'organization' => 'Care Plus Trust',
                'category' => DonationCampaign::CATEGORY_HEALTH,
                'description' => 'Keep three neighbourhood clinics stocked with essential medicine for low-income patients.',
                'goal_amount' => 15000000,
                'ends_in_days' => 60,
                'is_featured' => false,
                'position' => 2,
            ],
            [
                'title' => 'Yangon street dogs',
                'slug' => 'yangon-street-dogs',
                'organization' => 'Second Chance Myanmar',
                'category' => DonationCampaign::CATEGORY_ANIMALS,
                'description' => 'Vaccination, sterilisation and feeding programmes for street dogs in Yangon.',
                'goal_amount' => 8000000,
                'ends_in_days' => 90,
                'is_featured' => false,
                'position' => 3,
            ],
            [
                'title' => 'Green Yangon trees',
                'slug' => 'green-yangon-trees',
                'organization' => 'Eco Yangon',
                'category' => DonationCampaign::CATEGORY_ENVIRONMENT,
                'description' => 'Plant and maintain 5,000 shade trees along busy township roads.',
                'goal_amount' => 12000000,
                'ends_in_days' => 120,
                'is_featured' => false,
                'position' => 4,
            ],
            [
                'title' => 'Tech scholarships',
                'slug' => 'tech-scholarships',
                'organization' => 'Code Myanmar',
                'category' => DonationCampaign::CATEGORY_EDUCATION,
                'description' => 'Full scholarships for 40 young people to study web and mobile development.',
                'goal_amount' => 30000000,
                'ends_in_days' => 75,
                'is_featured' => false,
                'position' => 5,
            ],
        ];

        foreach ($campaigns as $data) {
            DonationCampaign::query()->updateOrCreate(
                ['slug' => $data['slug']],
                [
                    'title' => $data['title'],
                    'organization' => $data['organization'],
                    'category' => $data['category'],
                    'description' => $data['description'],
                    'goal_amount' => $data['goal_amount'],
                    'currency' => 'MMK',
                    'ends_at' => now()->addDays($data['ends_in_days']),
                    'is_featured' => $data['is_featured'],
                    'is_active' => true,
                    'position' => $data['position'],
                ],
            );
        }
    }
}
