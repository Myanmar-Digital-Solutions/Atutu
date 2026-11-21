<?php

namespace Database\Seeders;

use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;

class AdminSeeder extends Seeder
{
    /**
     * Seed the default administrator account.
     *
     * Lookups cover email, phone and username so re-running the seeder can
     * never create a second admin for the same person.
     */
    public function run(): void
    {
        $email = 'tklinn@gmail.com';
        $phone = (string) env('ADMIN_SEED_PHONE', '+959900000001');

        $admin = User::withTrashed()->byEmail($email)->first()
            ?? User::withTrashed()->byPhone($phone)->first()
            ?? User::withTrashed()->byUsername('admin')->first()
            ?? new User;

        if ($admin->trashed()) {
            $admin->restore();
        }

        $admin->forceFill([
            'name' => 'ATUTU Admin',
            'email' => $email,
            'phone' => $phone,
            'password' => 'control7',
            'is_admin' => true,
            'verified_at' => now(),
            'banned_at' => null,
        ])->save();

        if ($admin->username === null && ! User::query()->byUsername('admin')->exists()) {
            $admin->forceFill(['username' => 'admin'])->save();
        }
    }
}
