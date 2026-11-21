<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('moments_visible_days')->default(0)->after('profile_photo_visibility');
        });

        Schema::create('moment_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('moment_id')->constrained()->cascadeOnDelete();
            $table->string('path', 500);
            $table->string('mime', 120)->nullable();
            $table->string('type', 20)->default('image');
            $table->bigInteger('size')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['moment_id', 'position']);
        });

        Schema::create('moment_audience', function (Blueprint $table) {
            $table->id();
            $table->foreignId('moment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['moment_id', 'user_id']);
        });

        Schema::create('moment_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('moment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['moment_id', 'user_id']);
        });

        Schema::table('moment_comments', function (Blueprint $table) {
            $table->foreignId('reply_to_user_id')->nullable()->after('parent_id')->constrained('users')->nullOnDelete();
        });

        Schema::table('moments', function (Blueprint $table) {
            $table->string('location_name', 120)->nullable()->after('body');
            $table->decimal('location_lat', 10, 7)->nullable()->after('location_name');
            $table->decimal('location_lng', 10, 7)->nullable()->after('location_lat');
            $table->timestamp('pinned_at')->nullable()->after('visibility');
        });

        DB::table('moments')->where('visibility', 'everyone')->update(['visibility' => 'public']);
        DB::table('moments')->where('visibility', 'contacts')->update(['visibility' => 'public']);
        DB::table('moments')->where('visibility', 'only_me')->update(['visibility' => 'private']);
        DB::table('moments')->whereIn('visibility', ['selected', 'nobody'])->update(['visibility' => 'private']);
        DB::table('moments')->whereNotIn('visibility', ['public', 'private', 'partial', 'exclude'])
            ->update(['visibility' => 'public']);

        DB::table('moments')
            ->whereNotNull('media_path')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                $insert = [];

                foreach ($rows as $row) {
                    $insert[] = [
                        'moment_id' => $row->id,
                        'path' => $row->media_path,
                        'mime' => $row->media_mime,
                        'type' => $row->media_type ?: 'image',
                        'size' => $row->media_size,
                        'width' => $row->media_width,
                        'height' => $row->media_height,
                        'position' => 0,
                        'created_at' => $row->created_at ?? now(),
                        'updated_at' => $row->updated_at ?? now(),
                    ];
                }

                if ($insert !== []) {
                    DB::table('moment_media')->insert($insert);
                }
            });

        Schema::table('moments', function (Blueprint $table) {
            $table->dropIndex(['expires_at']);
            $table->dropColumn([
                'media_path',
                'media_mime',
                'media_type',
                'media_size',
                'media_width',
                'media_height',
                'expires_at',
                'views_count',
            ]);
        });

        Schema::dropIfExists('moment_views');
    }

    public function down(): void
    {
        Schema::create('moment_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('moment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('viewed_at')->nullable();

            $table->unique(['moment_id', 'user_id']);
        });

        Schema::table('moments', function (Blueprint $table) {
            $table->string('media_path', 500)->nullable();
            $table->string('media_mime', 120)->nullable();
            $table->string('media_type', 20)->nullable();
            $table->bigInteger('media_size')->nullable();
            $table->unsignedInteger('media_width')->nullable();
            $table->unsignedInteger('media_height')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('views_count')->default(0);
            $table->index('expires_at');

            $table->dropColumn(['location_name', 'location_lat', 'location_lng', 'pinned_at']);
        });

        DB::table('moments')->where('visibility', 'public')->update(['visibility' => 'everyone']);
        DB::table('moments')->where('visibility', 'private')->update(['visibility' => 'only_me']);
        DB::table('moments')->whereIn('visibility', ['partial', 'exclude'])->update(['visibility' => 'only_me']);

        Schema::table('moment_comments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reply_to_user_id');
        });

        Schema::dropIfExists('moment_reminders');
        Schema::dropIfExists('moment_audience');
        Schema::dropIfExists('moment_media');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('moments_visible_days');
        });
    }
};
