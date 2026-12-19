<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A document scanner vertical: the paper a member photographs, the pages that came
 * out of it, and everything the member then did to those pages.
 *
 * The split between `original_*` and `processed_*` on a page is the whole design.
 * The original bytes are what the camera saw and are never overwritten, so a crop or
 * a filter is a decision that can be undone rather than a loss. The processed bytes
 * are what a PDF, a share link and a print job are built from. A scanner that throws
 * away the raw photo cannot offer a re-crop six months later, and a member who has
 * scanned a land deed does not want that trade.
 *
 * Geometry lives on the page, not in the pixels: `crop` is a quad in the original's
 * coordinate space, so rotating or re-filtering a page never compounds resampling
 * error the way baking each edit into the image would.
 *
 * These are member-owned tables on the default connection, not suite tables. A person
 * scanning their own utility bill is not acting for a workspace, and `SuiteContext`
 * would silently hide the record from them the moment they were not inside a tenant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('docscan_folders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('color', 9)->nullable();
            $table->foreignId('parent_id')->nullable()->constrained('docscan_folders')->nullOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['user_id', 'is_active', 'sort_order']);
        });

        Schema::create('docscan_documents', function (Blueprint $table) {
            $table->id();
            $table->string('number', 32)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('folder_id')->nullable()->constrained('docscan_folders')->nullOnDelete();
            $table->string('title', 180);
            // What the paper *is*, which is what a member searches by and what decides
            // the default page treatment: an ID card wants a different frame than a
            // whiteboard. Free-form beyond the catalogue is fine — a new kind is data.
            $table->string('doc_type', 32)->default('other');
            $table->string('status', 16)->default('ready');
            $table->string('source', 16)->default('scan');
            $table->unsignedSmallInteger('page_count')->default(0);
            $table->string('thumb_path', 320)->nullable();
            $table->json('tags')->nullable();
            $table->boolean('is_favorite')->default(false);

            // A locked document still lists by title; only its pages are withheld
            // behind the passcode, which is what keeps the library usable.
            $table->boolean('is_locked')->default(false);
            $table->string('passcode_hash', 100)->nullable();
            $table->timestamp('passcode_set_at')->nullable();
            $table->unsignedTinyInteger('passcode_attempts')->default(0);
            $table->timestamp('passcode_locked_until')->nullable();

            // OCR is a separate axis from status: a page can be a perfectly good scan
            // whose text was never extracted, or whose extraction the provider refused.
            $table->string('ocr_status', 16)->default('none');
            $table->string('ocr_lang', 16)->default('my+en');
            $table->unsignedInteger('ocr_chars')->default(0);
            $table->timestamp('ocr_at')->nullable();

            $table->unsignedInteger('view_count')->default(0);
            $table->unsignedInteger('download_count')->default(0);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'status', 'updated_at']);
            $table->index(['user_id', 'is_favorite']);
            $table->index(['user_id', 'doc_type']);
            $table->index(['user_id', 'folder_id']);
            $table->index(['user_id', 'ocr_status']);
        });

        Schema::create('docscan_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('docscan_documents')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->foreignId('signature_id')->nullable();

            $table->string('original_path', 320);
            $table->string('original_mime', 40)->default('image/jpeg');
            $table->unsignedInteger('original_bytes')->default(0);
            $table->unsignedSmallInteger('original_width')->default(0);
            $table->unsignedSmallInteger('original_height')->default(0);

            $table->string('processed_path', 320)->nullable();
            $table->string('processed_mime', 40)->default('image/jpeg');
            $table->unsignedInteger('processed_bytes')->default(0);
            $table->unsignedSmallInteger('width')->default(0);
            $table->unsignedSmallInteger('height')->default(0);

            $table->unsignedTinyInteger('rotation')->default(0);
            $table->string('filter', 20)->default('magic');

            // Quad in the ORIGINAL image's pixel space, plus the page size the warp
            // should target. Kept as numbers so the same geometry can be re-applied
            // client-side for a live preview and server-side for a PDF.
            $table->json('crop')->nullable();
            $table->json('enhance')->nullable();
            $table->json('watermark')->nullable();
            $table->json('annotations')->nullable();

            $table->mediumText('ocr_text')->nullable();
            $table->json('ocr_blocks')->nullable();
            $table->unsignedSmallInteger('ocr_confidence')->nullable();
            $table->timestamp('ocr_at')->nullable();
            $table->timestamps();

            $table->unique(['document_id', 'position']);
            $table->index(['document_id', 'ocr_at']);
        });

        Schema::create('docscan_signatures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('path', 320);
            $table->string('mime', 40)->default('image/png');
            $table->unsignedInteger('bytes')->default(0);
            $table->unsignedSmallInteger('width')->default(0);
            $table->unsignedSmallInteger('height')->default(0);
            $table->string('ink_color', 9)->default('#10161F');
            $table->string('created_from', 16)->default('pad');
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'is_default']);
        });

        Schema::create('docscan_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('docscan_documents')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('token', 40)->unique();
            $table->string('mode', 12)->default('view');
            $table->string('password_hash', 100)->nullable();
            $table->boolean('allow_download')->default(true);
            $table->boolean('allow_comment')->default(false);
            $table->timestamp('expires_at')->nullable();
            $table->unsignedSmallInteger('max_uses')->nullable();
            $table->unsignedInteger('uses')->default(0);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('note', 200)->nullable();
            $table->timestamps();

            $table->index(['document_id', 'revoked_at']);
            $table->index(['expires_at']);
        });

        Schema::create('docscan_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('docscan_documents')->cascadeOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('invited_by')->constrained('users')->cascadeOnDelete();
            $table->string('role', 12)->default('comment');
            $table->string('state', 12)->default('invited');
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->unique(['document_id', 'reviewer_id']);
            $table->index(['reviewer_id', 'state']);
        });

        Schema::create('docscan_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('docscan_documents')->cascadeOnDelete();
            $table->foreignId('page_id')->nullable()->constrained('docscan_pages')->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            // A pinned comment carries the point it was dropped on, in that page's
            // normalised 0..1 space, so it survives a re-crop or a resize.
            $table->json('anchor')->nullable();
            $table->timestamps();

            $table->index(['document_id', 'created_at']);
            $table->index(['author_id', 'created_at']);
        });

        Schema::create('docscan_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('docscan_documents')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 12);
            $table->string('disk', 32)->default('local');
            $table->string('path', 320);
            $table->string('mime', 60)->default('application/pdf');
            $table->string('filename', 180)->nullable();
            $table->unsignedInteger('bytes')->default(0);
            $table->string('status', 12)->default('ready');
            $table->json('options')->nullable();
            $table->string('error', 240)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'kind', 'created_at']);
            $table->index(['document_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('docscan_exports');
        Schema::dropIfExists('docscan_comments');
        Schema::dropIfExists('docscan_reviews');
        Schema::dropIfExists('docscan_shares');
        Schema::dropIfExists('docscan_signatures');
        Schema::dropIfExists('docscan_pages');
        Schema::dropIfExists('docscan_documents');
        Schema::dropIfExists('docscan_folders');
    }
};
