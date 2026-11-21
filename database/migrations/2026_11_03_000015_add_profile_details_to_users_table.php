<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('about', 160)->nullable()->after('username');
            $table->date('date_of_birth')->nullable()->after('about');
            $table->string('gender', 20)->nullable()->after('date_of_birth');
            $table->string('location', 100)->nullable()->after('gender');
            $table->string('website', 255)->nullable()->after('location');
            $table->string('profile_photo_visibility', 16)->default('everyone')->after('last_seen_visibility');
            $table->boolean('read_receipts')->default(true)->after('profile_photo_visibility');
            $table->timestamp('verified_at')->nullable()->after('read_receipts');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'about',
                'date_of_birth',
                'gender',
                'location',
                'website',
                'profile_photo_visibility',
                'read_receipts',
                'verified_at',
            ]);
        });
    }
};
