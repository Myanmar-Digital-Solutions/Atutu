<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->string('nrc_number', 40)->nullable()->after('phone');
            $table->string('nrc_image_path', 255)->nullable()->after('nrc_number');
            $table->string('viber', 40)->nullable()->after('nrc_image_path');
            $table->string('telegram', 120)->nullable()->after('viber');
            $table->string('facebook', 255)->nullable()->after('telegram');
            $table->string('instagram', 255)->nullable()->after('facebook');
            $table->string('tiktok', 255)->nullable()->after('instagram');
            $table->string('website', 255)->nullable()->after('tiktok');
            $table->timestamp('seller_policy_accepted_at')->nullable();
            $table->timestamp('application_submitted_at')->nullable();
            $table->string('application_note', 500)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->unsignedBigInteger('registration_fee')->default(0);
            $table->timestamp('registration_paid_at')->nullable();
            $table->unsignedBigInteger('registration_payment_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropIndex(['registration_payment_id']);
            $table->dropColumn([
                'nrc_number',
                'nrc_image_path',
                'viber',
                'telegram',
                'facebook',
                'instagram',
                'tiktok',
                'website',
                'seller_policy_accepted_at',
                'application_submitted_at',
                'application_note',
                'approved_at',
                'rejected_at',
                'registration_fee',
                'registration_paid_at',
                'registration_payment_id',
            ]);
        });
    }
};
