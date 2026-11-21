<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The tenant every suite app writes against.
 *
 * A workspace deliberately is NOT a `businesses` row: that table is the public
 * directory, and nobody's books, leads or tickets may leak into it. It links to a
 * directory profile instead, through `business_id`, which is how a workspace that
 * also sells on Atutu keeps one identity. Sellers who already run a business get a
 * workspace and an owner seat from the backfill so the suite opens populated.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('suite_workspaces')) {
            Schema::create('suite_workspaces', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 160);
                $table->string('slug', 180)->unique();
                $table->string('category', 40)->default('other');
                $table->string('industry', 80)->nullable();
                $table->text('description')->nullable();
                $table->string('phone', 40)->nullable();
                $table->string('email', 160)->nullable();
                $table->string('address', 300)->nullable();
                $table->string('website', 255)->nullable();
                $table->string('logo_url', 500)->nullable();
                $table->string('tax_registration_number', 60)->nullable();
                $table->string('currency', 3)->default('MMK');
                $table->string('timezone', 64)->default('Asia/Yangon');
                $table->unsignedTinyInteger('fiscal_month_start')->default(4);
                $table->string('status', 20)->default('active');
                $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('business_id')->nullable()->constrained()->nullOnDelete();
                $table->timestamps();

                $table->index(['owner_id']);
                $table->index(['status', 'category']);
                $table->index('business_id');
            });
        }

        if (! Schema::hasTable('suite_members')) {
            Schema::create('suite_members', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('role', 20)->default('viewer');
                $table->string('status', 20)->default('active');
                $table->string('job_title', 120)->nullable();
                $table->json('app_roles')->nullable();
                $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('joined_at')->nullable();
                $table->timestamps();

                $table->unique(['workspace_id', 'user_id']);
                $table->index(['user_id', 'status']);
                $table->index(['workspace_id', 'role']);
            });
        }

        if (! Schema::hasTable('suite_settings')) {
            Schema::create('suite_settings', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->string('app', 30);
                $table->json('settings')->nullable();
                $table->timestamps();

                $table->unique(['workspace_id', 'app']);
            });
        }

        $this->backfillSellers();
    }

    public function down(): void
    {
        Schema::dropIfExists('suite_settings');
        Schema::dropIfExists('suite_members');
        Schema::dropIfExists('suite_workspaces');
    }

    /**
     * One workspace per seller that already has a public business profile, keyed by
     * that profile so re-running the migration never stacks duplicates.
     */
    private function backfillSellers(): void
    {
        if (! Schema::hasTable('business_vendor') || ! Schema::hasTable('vendors')) {
            return;
        }

        $now = now();

        DB::table('business_vendor')
            ->join('vendors', 'vendors.id', '=', 'business_vendor.vendor_id')
            ->join('businesses', 'businesses.id', '=', 'business_vendor.business_id')
            ->select([
                'business_vendor.id',
                'business_vendor.business_id',
                'vendors.user_id',
                'vendors.name as vendor_name',
                'businesses.name as business_name',
                'businesses.category',
                'businesses.phone',
                'businesses.address',
                'businesses.logo_url',
                'businesses.description',
            ])
            ->orderBy('business_vendor.id')
            ->chunkById(200, function ($links) use ($now): void {
                foreach ($links as $link) {
                    $slug = 'workspace-'.$link->business_id;

                    $exists = DB::table('suite_workspaces')->where('business_id', $link->business_id)->first();

                    if ($exists === null) {
                        $workspaceId = DB::table('suite_workspaces')->insertGetId([
                            'name' => (string) ($link->business_name ?: $link->vendor_name),
                            'slug' => $slug,
                            'category' => (string) ($link->category ?: 'other'),
                            'description' => $link->description === null ? null : mb_substr((string) $link->description, 0, 1000),
                            'phone' => $link->phone,
                            'address' => $link->address,
                            'logo_url' => $link->logo_url,
                            'currency' => (string) config('atutu.suite.currency', 'MMK'),
                            'status' => 'active',
                            'owner_id' => $link->user_id,
                            'business_id' => $link->business_id,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    } else {
                        $workspaceId = (int) $exists->id;
                    }

                    DB::table('suite_members')->insertOrIgnore([
                        'workspace_id' => $workspaceId,
                        'user_id' => $link->user_id,
                        'role' => 'owner',
                        'status' => 'active',
                        'joined_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }, 'business_vendor.id');
    }
};
