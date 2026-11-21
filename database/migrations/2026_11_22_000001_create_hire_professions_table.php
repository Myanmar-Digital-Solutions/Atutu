<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hire_professions')) {
            Schema::create('hire_professions', function (Blueprint $table) {
                $table->id();
                $table->string('code', 50)->unique();
                $table->string('name_en', 80);
                $table->string('name_mm', 120)->nullable();
                $table->string('icon', 50)->nullable();
                $table->string('group', 50)->nullable();
                $table->text('description')->nullable();
                $table->boolean('requires_license')->default(false);
                $table->unsignedSmallInteger('commission_bps')->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['is_active', 'sort_order']);
                $table->index('group');
            });
        }

        if (DB::table('hire_professions')->count() > 0) {
            return;
        }

        $rows = [
            ['teacher', 'Teacher', 'ဆရာ/ဆရာမ', 'school', 'education', false],
            ['engineer', 'Engineer', 'အင်ဂျင်နီယာ', 'engineering', 'engineering', false],
            ['artist', 'Artist', 'အနုပညာရှင်', 'palette', 'creative', false],
            ['doctor', 'Doctor', 'ဆရာဝန်', 'medical_services', 'health', true],
            ['lawyer', 'Lawyer', 'ရှေ့နေ', 'gavel', 'legal', true],
            ['nurse', 'Nurse', 'သူနာပြု', 'health_and_safety', 'health', true],
            ['electrician', 'Electrician', 'လျှပ်စစ်ပညာရှင်', 'electrical_services', 'trades', false],
            ['plumber', 'Plumber', 'ရေပိုက်ပြင်ဆင်သူ', 'plumbing', 'trades', false],
            ['mechanic', 'Mechanic', 'စက်ပြင်ဆရာ', 'car_repair', 'trades', false],
            ['developer', 'Developer', 'ဆော့ဖ်ဝဲလ် တီထွင်သူ', 'code', 'technology', false],
            ['designer', 'Designer', 'ဒီဇိုင်နာ', 'brush', 'creative', false],
            ['photographer', 'Photographer', 'ဓာတ်ပုံဆရာ', 'photo_camera', 'creative', false],
            ['chef', 'Chef', 'စားဖိုမှူး', 'restaurant', 'hospitality', false],
            ['translator', 'Translator', 'ဘာသာပြန်', 'translate', 'language', false],
            ['accountant', 'Accountant', 'စာရင်းကိုင်', 'calculate', 'finance', false],
            ['driver', 'Driver', 'ယာဉ်မောင်း', 'directions_car', 'transport', false],
            ['cleaner', 'Cleaner', 'သန့်ရှင်းရေး ဝန်ထမ်း', 'cleaning_services', 'home_services', false],
            ['earner', 'Earner', 'ဝင်ငွေရှာသူ', 'work', 'work', false],
            ['other', 'Other', 'အခြား', 'handyman', 'other', false],
        ];

        $now = now();

        DB::table('hire_professions')->insert(array_map(
            fn (array $row, int $index) => [
                'code' => $row[0],
                'name_en' => $row[1],
                'name_mm' => $row[2],
                'icon' => $row[3],
                'group' => $row[4],
                'requires_license' => $row[5],
                'commission_bps' => null,
                'sort_order' => ($index + 1) * 10,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $rows,
            array_keys($rows),
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('hire_professions');
    }
};
