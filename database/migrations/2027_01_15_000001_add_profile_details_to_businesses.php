<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('email', 120)->nullable()->after('phone');
            $table->string('secondary_phone', 32)->nullable()->after('email');
            $table->string('whatsapp', 64)->nullable()->after('secondary_phone');
            $table->string('line_id', 64)->nullable()->after('whatsapp');
            $table->string('contact_note', 160)->nullable()->after('line_id');
            $table->string('facebook_url', 255)->nullable()->after('contact_note');
            $table->string('instagram_url', 255)->nullable()->after('facebook_url');
            $table->string('tiktok_url', 255)->nullable()->after('instagram_url');
            $table->string('telegram_url', 255)->nullable()->after('tiktok_url');

            $table->string('booking_url', 255)->nullable()->after('website_url');
            $table->string('menu_url', 255)->nullable()->after('booking_url');
            $table->string('order_url', 255)->nullable()->after('menu_url');
            $table->string('video_url', 255)->nullable()->after('order_url');
            $table->string('virtual_tour_url', 255)->nullable()->after('video_url');
            $table->json('menu_images')->nullable()->after('photos');

            $table->string('landmark', 160)->nullable()->after('address');
            $table->string('plus_code', 32)->nullable()->after('landmark');
            $table->string('directions_note', 255)->nullable()->after('plus_code');
            $table->string('parking_note', 255)->nullable()->after('directions_note');

            $table->unsignedSmallInteger('seating_capacity')->nullable()->after('established_year');
            $table->unsignedSmallInteger('rooms_count')->nullable()->after('seating_capacity');
            $table->string('check_in_time', 5)->nullable()->after('rooms_count');
            $table->string('check_out_time', 5)->nullable()->after('check_in_time');

            $table->string('currency', 3)->default('MMK')->after('price_range_max');
            $table->unsignedInteger('average_cost')->nullable()->after('currency');
            $table->string('price_note', 160)->nullable()->after('average_cost');
            $table->string('payment_note', 255)->nullable()->after('price_note');
            $table->string('cancellation_policy', 255)->nullable()->after('payment_note');

            $table->string('dress_code', 40)->nullable()->after('cancellation_policy');
            $table->string('noise_level', 20)->nullable()->after('dress_code');
            $table->string('smoking_policy', 40)->nullable()->after('noise_level');
            $table->string('pet_policy', 40)->nullable()->after('smoking_policy');
            $table->json('languages')->nullable()->after('pet_policy');
            $table->json('highlights')->nullable()->after('languages');
            $table->json('awards')->nullable()->after('highlights');
            $table->json('certifications')->nullable()->after('awards');

            $table->string('owner_name', 120)->nullable()->after('certifications');
            $table->string('source_url', 255)->nullable()->after('owner_name');
            $table->timestamp('last_verified_at')->nullable()->after('source_url');

            $table->index('last_verified_at', 'businesses_verified_idx');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropIndex('businesses_verified_idx');

            $table->dropColumn([
                'email',
                'secondary_phone',
                'whatsapp',
                'line_id',
                'contact_note',
                'facebook_url',
                'instagram_url',
                'tiktok_url',
                'telegram_url',
                'booking_url',
                'menu_url',
                'order_url',
                'video_url',
                'virtual_tour_url',
                'menu_images',
                'landmark',
                'plus_code',
                'directions_note',
                'parking_note',
                'seating_capacity',
                'rooms_count',
                'check_in_time',
                'check_out_time',
                'currency',
                'average_cost',
                'price_note',
                'payment_note',
                'cancellation_policy',
                'dress_code',
                'noise_level',
                'smoking_policy',
                'pet_policy',
                'languages',
                'highlights',
                'awards',
                'certifications',
                'owner_name',
                'source_url',
                'last_verified_at',
            ]);
        });
    }
};
