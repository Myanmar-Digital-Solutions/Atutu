<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * Shareable red packets are not tied to a chat. They are opened with
         * a short code the sender shares, so the conversation is optional and
         * the code becomes the lookup key.
         */
        Schema::table('red_packets', function (Blueprint $table) {
            $table->foreignId('conversation_id')->nullable()->change();
            $table->string('share_code', 12)->nullable()->unique()->after('number');
        });
    }

    public function down(): void
    {
        Schema::table('red_packets', function (Blueprint $table) {
            $table->dropUnique(['share_code']);
            $table->dropColumn('share_code');
        });

        Schema::table('red_packets', function (Blueprint $table) {
            $table->foreignId('conversation_id')->nullable(false)->change();
        });
    }
};
