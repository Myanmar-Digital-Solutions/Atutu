<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_categories', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 32)->unique();
            $table->string('name', 80);
            $table->boolean('requires_court')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('legal_matters', function (Blueprint $table) {
            $table->id();
            $table->string('number', 32)->unique();
            $table->foreignId('lawyer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->string('title', 160);
            $table->text('summary')->nullable();
            $table->string('forum', 160)->nullable();
            $table->string('court_case_number', 80)->nullable();
            $table->unsignedBigInteger('fee')->default(0);
            $table->string('currency', 3)->default('MMK');
            $table->timestamp('fee_escrowed_at')->nullable();
            $table->unsignedBigInteger('fee_transaction_id')->nullable();
            $table->timestamp('fee_released_at')->nullable();
            $table->timestamp('fee_refunded_at')->nullable();
            $table->string('status', 20)->default('open');
            $table->text('outcome')->nullable();
            $table->unsignedInteger('updates_count')->default(0);
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['lawyer_id', 'status']);
            $table->index(['client_id', 'status']);
            $table->index(['kind', 'status']);
        });

        Schema::create('legal_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('legal_matter_id')->constrained('legal_matters')->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 20)->default('note');
            $table->text('body');
            $table->timestamp('hearing_at')->nullable();
            $table->string('court', 160)->nullable();
            $table->string('appearance', 12)->nullable();
            $table->timestamps();

            $table->index(['legal_matter_id', 'kind']);
            $table->index(['kind', 'hearing_at']);
        });

        $this->seedCategories();
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_updates');
        Schema::dropIfExists('legal_matters');
        Schema::dropIfExists('legal_categories');
        DB::table('mini_apps')->where('slug', 'legal')->delete();
    }

    /**
     * The trade words a matter is filed under. The client shows these labels from
     * the categories endpoint, so adding a row here is enough to offer it.
     */
    private function seedCategories(): void
    {
        $categories = [
            ['slug' => 'civil', 'name' => 'Civil dispute', 'requires_court' => true, 'sort_order' => 10],
            ['slug' => 'criminal', 'name' => 'Criminal defence', 'requires_court' => true, 'sort_order' => 20],
            ['slug' => 'family', 'name' => 'Family and inheritance', 'requires_court' => true, 'sort_order' => 30],
            ['slug' => 'land', 'name' => 'Land and property', 'requires_court' => true, 'sort_order' => 40],
            ['slug' => 'contract', 'name' => 'Contract and debt', 'requires_court' => true, 'sort_order' => 50],
            ['slug' => 'labour', 'name' => 'Employment dispute', 'requires_court' => true, 'sort_order' => 60],
            ['slug' => 'company', 'name' => 'Company registration', 'requires_court' => false, 'sort_order' => 70],
            ['slug' => 'licence', 'name' => 'Licence and permit', 'requires_court' => false, 'sort_order' => 80],
            ['slug' => 'notary', 'name' => 'Notary and attestation', 'requires_court' => false, 'sort_order' => 90],
            ['slug' => 'advice', 'name' => 'Legal advice', 'requires_court' => false, 'sort_order' => 100],
        ];

        foreach ($categories as $category) {
            DB::table('legal_categories')->upsert(
                [$category + ['is_active' => true, 'created_at' => now(), 'updated_at' => now()]],
                ['slug'],
            );
        }
    }
};
