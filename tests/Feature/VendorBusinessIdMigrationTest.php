<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class VendorBusinessIdMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_vendors_keep_a_nullable_business_id_column(): void
    {
        $this->assertTrue(Schema::hasColumn('vendors', 'business_id'));

        $vendorId = DB::table('vendors')->insertGetId([
            'user_id' => User::factory()->create()->id,
            'name' => 'Legacy vendor',
            'slug' => 'legacy-vendor',
            'status' => 'active',
            'commission_rate' => 10,
            'business_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertNull(DB::table('vendors')->where('id', $vendorId)->value('business_id'));
    }

    public function test_up_backfills_business_id_from_the_pivot(): void
    {
        $businessId = DB::table('businesses')->insertGetId([
            'name' => 'Acme',
            'slug' => 'acme',
            'category' => 'shop',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $vendorId = DB::table('vendors')->insertGetId([
            'user_id' => User::factory()->create()->id,
            'name' => 'Acme store',
            'slug' => 'acme-store',
            'status' => 'active',
            'commission_rate' => 10,
            'business_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('business_vendor')->insert([
            'business_id' => $businessId,
            'vendor_id' => $vendorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_12_09_000001_restore_vendors_business_id.php');
        $migration->up();
        $migration->up();

        $this->assertSame(
            $businessId,
            (int) DB::table('vendors')->where('id', $vendorId)->value('business_id'),
        );
    }

    public function test_up_does_not_overwrite_an_existing_business_id(): void
    {
        $primaryId = DB::table('businesses')->insertGetId([
            'name' => 'Primary',
            'slug' => 'primary',
            'category' => 'shop',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $secondaryId = DB::table('businesses')->insertGetId([
            'name' => 'Secondary',
            'slug' => 'secondary',
            'category' => 'shop',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $vendorId = DB::table('vendors')->insertGetId([
            'user_id' => User::factory()->create()->id,
            'name' => 'Shared store',
            'slug' => 'shared-store',
            'status' => 'active',
            'commission_rate' => 10,
            'business_id' => $primaryId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('business_vendor')->insert([
            'business_id' => $secondaryId,
            'vendor_id' => $vendorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_12_09_000001_restore_vendors_business_id.php');
        $migration->up();

        $this->assertSame(
            $primaryId,
            (int) DB::table('vendors')->where('id', $vendorId)->value('business_id'),
        );
    }
}
