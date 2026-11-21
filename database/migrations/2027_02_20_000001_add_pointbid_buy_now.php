<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pointbid_auctions', function (Blueprint $table): void {
            $table->unsignedBigInteger('buy_now_price')->nullable()->after('reserve_price_encrypted');
            $table->boolean('allow_buy_now')->default(true)->after('buy_now_price');
            $table->timestamp('ending_notice_sent_at')->nullable()->after('close_reason');

            $table->index(['status', 'ending_notice_sent_at'], 'pointbid_auctions_ending_notice_index');
        });

        Schema::table('pointbid_auction_bids', function (Blueprint $table): void {
            $table->string('kind', 12)->default('bid')->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('pointbid_auction_bids', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });

        Schema::table('pointbid_auctions', function (Blueprint $table): void {
            $table->dropIndex('pointbid_auctions_ending_notice_index');
            $table->dropColumn(['buy_now_price', 'allow_buy_now', 'ending_notice_sent_at']);
        });
    }
};
