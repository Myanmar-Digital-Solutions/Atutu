<?php

namespace App\Console\Commands;

use App\Modules\Users\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class CreateAdminCommand extends Command
{
    protected $signature = 'admin:create
        {email : Login email address}
        {--name= : Display name}
        {--password= : Password (a random one is generated when omitted)}
        {--phone= : Phone number (a random one is generated when omitted)}';

    protected $description = 'Create or promote an administrator account';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Invalid email address.');

            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?: Str::password(16));

        $admin = User::query()->byEmail($email)->first() ?? new User(['email' => $email]);
        $admin->forceFill([
            'name' => $admin->name ?: ((string) ($this->option('name') ?: 'Administrator')),
            'phone' => $admin->phone ?: ((string) ($this->option('phone') ?: $this->uniquePhone())),
            'password' => $password,
            'is_admin' => true,
            'banned_at' => null,
        ]);
        $admin->save();

        $this->info(($admin->wasRecentlyCreated ? 'Created' : 'Updated').' admin '.$email);
        $this->line('Password: '.$password);

        return self::SUCCESS;
    }

    private function uniquePhone(): string
    {
        do {
            $phone = '+95979'.random_int(100000, 999999);
        } while (User::query()->byPhone($phone)->exists());

        return $phone;
    }
}
