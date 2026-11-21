<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_privileged_user_flags_are_not_mass_assignable(): void
    {
        $this->assertFalse((new User)->isFillable('is_admin'));
        $this->assertFalse((new User)->isFillable('banned_at'));
        $this->assertFalse((new User)->isFillable('verified_at'));

        $user = User::query()->create([
            'phone' => '+959123000001',
            'name' => 'Mass Assign',
            'is_admin' => true,
            'banned_at' => now(),
            'verified_at' => now(),
        ]);

        $fresh = $user->fresh();

        $this->assertFalse((bool) $fresh->is_admin);
        $this->assertNull($fresh->banned_at);
        $this->assertNull($fresh->verified_at);
    }

    public function test_blind_index_columns_never_appear_in_serialization(): void
    {
        $user = User::factory()->create([
            'phone' => '+959123000002',
            'email' => 'serialize@atutu.test',
        ]);

        $array = $user->fresh()->toArray();

        foreach (['phone_index', 'username_index', 'email_index', 'name_index'] as $column) {
            $this->assertArrayNotHasKey($column, $array);
        }
    }
}
