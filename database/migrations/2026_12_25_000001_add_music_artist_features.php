<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Turns the Shop "music" product type into a creator marketplace: artist
 * profiles, album metadata, free previews, play analytics, fan tips and
 * play-based royalty accruals.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('vendors', 'artist_genre')) {
            Schema::table('vendors', function (Blueprint $table): void {
                $table->string('artist_genre', 60)->nullable()->after('vendor_type');
                $table->timestamp('artist_verified_at')->nullable()->after('is_verified');

                $table->index(['vendor_type', 'artist_genre']);
            });
        }

        if (! Schema::hasColumn('products', 'album_title')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->string('album_title', 160)->nullable()->after('brand');
                $table->unsignedSmallInteger('track_number')->nullable()->after('album_title');
                $table->date('release_date')->nullable()->after('track_number');
                $table->string('preview_path', 500)->nullable()->after('duration_seconds');
                $table->string('preview_mime', 100)->nullable()->after('preview_path');
                $table->unsignedBigInteger('preview_size')->nullable()->after('preview_mime');
                $table->unsignedBigInteger('play_count')->default(0)->after('preview_size');
                $table->unsignedBigInteger('full_play_count')->default(0)->after('play_count');

                $table->index(['product_type', 'is_active', 'play_count']);
                $table->index(['vendor_id', 'album_title']);
            });
        }

        if (! Schema::hasTable('music_play_events')) {
            Schema::create('music_play_events', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('product_id')->constrained()->cascadeOnDelete();
                $table->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('kind', 10);
                $table->boolean('royalty_eligible')->default(false);
                $table->string('ip_hash', 64)->nullable();
                $table->timestamps();

                $table->index(['product_id', 'created_at']);
                $table->index(['vendor_id', 'created_at']);
                $table->index(['product_id', 'user_id', 'kind', 'created_at']);
            });
        }

        if (! Schema::hasTable('music_tips')) {
            Schema::create('music_tips', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
                $table->bigInteger('amount');
                $table->bigInteger('fee')->default(0);
                $table->bigInteger('net_amount');
                $table->string('currency', 3);
                $table->string('message', 255)->nullable();
                $table->boolean('anonymous')->default(false);
                $table->foreignId('out_transaction_id')->nullable()
                    ->constrained('wallet_transactions')->nullOnDelete();
                $table->foreignId('in_transaction_id')->nullable()
                    ->constrained('wallet_transactions')->nullOnDelete();
                $table->timestamps();

                $table->index(['vendor_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('music_royalty_entries')) {
            Schema::create('music_royalty_entries', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
                $table->foreignId('product_id')->constrained()->cascadeOnDelete();
                $table->foreignId('play_event_id')->unique()->constrained('music_play_events')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->bigInteger('amount');
                $table->string('currency', 3);
                $table->string('status', 20)->default('pending');
                $table->timestamp('paid_at')->nullable();
                $table->foreignId('wallet_transaction_id')->nullable()
                    ->constrained('wallet_transactions')->nullOnDelete();
                $table->timestamps();

                $table->index(['vendor_id', 'status']);
                $table->index(['status', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('music_royalty_entries');
        Schema::dropIfExists('music_tips');
        Schema::dropIfExists('music_play_events');

        if (Schema::hasColumn('products', 'album_title')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropIndex(['product_type', 'is_active', 'play_count']);
                $table->dropIndex(['vendor_id', 'album_title']);
                $table->dropColumn([
                    'album_title',
                    'track_number',
                    'release_date',
                    'preview_path',
                    'preview_mime',
                    'preview_size',
                    'play_count',
                    'full_play_count',
                ]);
            });
        }

        if (Schema::hasColumn('vendors', 'artist_genre')) {
            Schema::table('vendors', function (Blueprint $table): void {
                $table->dropIndex(['vendor_type', 'artist_genre']);
                $table->dropColumn(['artist_genre', 'artist_verified_at']);
            });
        }
    }
};
