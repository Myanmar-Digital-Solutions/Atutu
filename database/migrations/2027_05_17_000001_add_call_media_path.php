<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The media path of a call: whether the two phones actually talked across one local network
 * or across the internet. Signalling already sees everything needed to tell — the egress
 * address of each request and the host candidates inside the SDP — and this is where the
 * answer is kept so a "Wi-Fi call" can be labelled instead of guessed.
 *
 * Only hashed evidence is stored (see `CallPath`): a LAN address identifies a home or an
 * office, and the platform already refuses to keep raw IPs it does not need.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->string('media_path', 12)->nullable()->after('ended_reason');
            $table->string('path_source', 12)->nullable()->after('media_path');
            $table->json('path_probe')->nullable()->after('path_source');
        });
    }

    public function down(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->dropColumn(['media_path', 'path_source', 'path_probe']);
        });
    }
};
