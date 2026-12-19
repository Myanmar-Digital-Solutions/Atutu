<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A Myanmar bookshop sells more than files. Wun Zinn's readers borrow four titles at
 * once and are billed every fortnight, follow a novel chapter-by-chapter, buy the
 * monthly magazine, listen to an audio book on the bus and order the print copy to
 * their door. None of that is a product column, and the catalogue already belongs to
 * the Shop — so everything here hangs off `product_id` and owns only the reading half.
 *
 * `ebook_files` exists because a title carries several artefacts at once: the EPUB for
 * the reader, the PDF for the print-minded, and one file per part of an audio book.
 * `products.digital_path` holds exactly one file, so a second format would have to
 * overwrite the first.
 *
 * `ebook_rentals` is the borrow, not the sale. A grant is forever and `product_grants`
 * has no expiry column, so a rental that outlived its period would keep the file open.
 * Money arrives through the wallet with the plan's daily rate recorded on the row, so a
 * refund can be prorated from the row itself rather than from a plan that may have been
 * repriced since.
 *
 * `ebook_series` + `ebook_episodes` carry the daily novel, the monthly magazine and the
 * cartoon run in one shape: a titled sequence with numbered parts. They differ in
 * cadence and in whether a part ships a file or its text, which two tables would have
 * duplicated.
 *
 * `ebook_annotations`, `ebook_reader_settings` and `ebook_listen_progress` are the three
 * answers a reader expects to survive changing phone: where they marked, how they like
 * the page set, and where the narration stopped. Page position stays in Shop's
 * `book_progress`; audio seconds cannot live there, because a `page` of 3540 seconds is a
 * lie that the continue-reading rail would render as a percentage.
 *
 * `ebook_promotions` is the Friday free title. It is a schedule, not a price edit: the
 * listing price stays the seller's, and the claim writes a grant the same way a free
 * title already does.
 *
 * `ebook_print_editions` points a digital title at the physical product that ships to a
 * door, so the print order runs through Shop checkout and the ledger stays single-entry
 * instead of this vertical keeping its own money column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ebook_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            // pdf | epub | audio | sample
            $table->string('kind', 12);
            $table->string('path', 320);
            $table->string('file_name', 180)->nullable();
            $table->string('mime', 160)->nullable();
            $table->unsignedInteger('size_kb')->nullable();
            $table->unsignedMediumInteger('pages')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('label', 160)->nullable();
            $table->string('language', 8)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->index(['product_id', 'kind']);
            $table->index(['product_id', 'position']);
        });

        Schema::create('ebook_rental_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->string('name', 120);
            $table->string('name_my', 160)->nullable();
            $table->string('description', 400)->nullable();
            $table->string('description_my', 400)->nullable();
            // per_title | club
            $table->string('kind', 12)->default('per_title');
            // A rate, not a charge, so it keeps its fraction: the published borrowing price
            // is 37.5 kyats per book per day. The wallet only moves whole kyats, so a
            // fortnight of that rate (525) is charged as a whole number at settlement.
            $table->decimal('daily_rate', 8, 2)->default(0);
            $table->unsignedSmallInteger('period_days')->default(7);
            $table->unsignedSmallInteger('title_limit')->default(1);
            // 0 derives the cycle price from daily_rate x period_days x title_limit.
            $table->unsignedInteger('price')->default(0);
            $table->string('currency', 3)->default('MMK');
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'position']);
        });

        Schema::create('ebook_rentals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained('ebook_rental_plans')->nullOnDelete();
            // active | expired | cancelled
            $table->string('status', 12)->default('active');
            $table->unsignedInteger('daily_rate')->default(0);
            $table->unsignedMediumInteger('days_billed')->default(0);
            $table->unsignedInteger('amount_billed')->default(0);
            $table->unsignedInteger('refund_amount')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('next_bill_at')->nullable();
            $table->timestamp('last_billed_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->boolean('auto_renew')->default(false);
            $table->string('cancel_reason', 200)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['user_id', 'product_id']);
            $table->index(['status', 'next_bill_at']);
        });

        Schema::create('ebook_series', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('slug', 160)->unique();
            // series | magazine | comic
            $table->string('kind', 12)->default('series');
            // daily | weekly | monthly | irregular
            $table->string('cadence', 12)->default('irregular');
            $table->string('summary', 500)->nullable();
            $table->string('summary_my', 500)->nullable();
            $table->string('cover_path', 320)->nullable();
            $table->foreignId('publisher_id')->nullable()->constrained('publishers')->nullOnDelete();
            $table->unsignedSmallInteger('free_episodes')->default(1);
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['kind', 'is_active']);
        });

        Schema::create('ebook_episodes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('series_id')->constrained('ebook_series')->cascadeOnDelete();
            $table->unsignedMediumInteger('number');
            $table->string('title', 220);
            $table->string('title_my', 255)->nullable();
            // text | html
            $table->string('format', 8)->default('text');
            $table->mediumText('body')->nullable();
            $table->string('file_path', 320)->nullable();
            $table->string('file_mime', 160)->nullable();
            $table->unsignedInteger('file_size_kb')->nullable();
            $table->unsignedMediumInteger('pages')->nullable();
            $table->string('cover_path', 320)->nullable();
            $table->string('issue_label', 80)->nullable();
            // draft | scheduled | published
            $table->string('status', 12)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->unsignedMediumInteger('word_count')->default(0);
            $table->unsignedInteger('view_count')->default(0);
            $table->boolean('is_free')->default(false);
            $table->timestamps();

            $table->unique(['series_id', 'number']);
            $table->index(['series_id', 'status', 'published_at']);
        });

        Schema::create('ebook_annotations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('episode_id')->nullable()->constrained('ebook_episodes')->cascadeOnDelete();
            // bookmark | highlight | note
            $table->string('kind', 12)->default('bookmark');
            $table->unsignedMediumInteger('page')->nullable();
            $table->string('locator', 200)->nullable();
            $table->text('quote')->nullable();
            $table->text('content')->nullable();
            $table->string('color', 12)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'product_id']);
            $table->index(['product_id', 'kind']);
        });

        Schema::create('ebook_reader_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->cascadeOnDelete();
            // light | sepia | night | system
            $table->string('theme', 12)->default('system');
            // myanmar | serif | sans | mono
            $table->string('font_family', 16)->default('myanmar');
            $table->unsignedSmallInteger('font_size')->default(18);
            $table->unsignedSmallInteger('line_height')->default(150);
            $table->unsignedSmallInteger('margin')->default(16);
            // tap | swipe
            $table->string('page_turn', 12)->default('tap');
            $table->boolean('show_page_numbers')->default(true);
            $table->boolean('keep_awake')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'product_id']);
        });

        Schema::create('ebook_listen_progress', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('file_id')->nullable()->constrained('ebook_files')->nullOnDelete();
            $table->unsignedInteger('position_seconds')->default(0);
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedTinyInteger('percent')->default(0);
            $table->timestamp('last_listened_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'product_id']);
            $table->index(['user_id', 'last_listened_at']);
        });

        Schema::create('ebook_downloads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('file_id')->nullable()->constrained('ebook_files')->cascadeOnDelete();
            $table->string('kind', 12)->default('pdf');
            $table->string('device_label', 80)->nullable();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->timestamp('downloaded_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'product_id']);
        });

        Schema::create('ebook_promotions', function (Blueprint $table): void {
            $table->id();
            // free_day | price
            $table->string('kind', 16)->default('free_day');
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('price')->nullable();
            $table->string('title', 160)->nullable();
            $table->string('title_my', 200)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['kind', 'is_active']);
            $table->index(['product_id']);
        });

        Schema::create('ebook_series_follows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('series_id')->constrained('ebook_series')->cascadeOnDelete();
            $table->foreignId('last_episode_id')->nullable()->constrained('ebook_episodes')->nullOnDelete();
            $table->boolean('muted')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'series_id']);
        });

        Schema::create('ebook_print_editions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('physical_product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('note', 300)->nullable();
            $table->string('note_my', 300)->nullable();
            $table->unsignedInteger('delivery_fee')->nullable();
            $table->boolean('free_delivery')->default(true);
            $table->boolean('is_available')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ebook_print_editions');
        Schema::dropIfExists('ebook_series_follows');
        Schema::dropIfExists('ebook_promotions');
        Schema::dropIfExists('ebook_downloads');
        Schema::dropIfExists('ebook_listen_progress');
        Schema::dropIfExists('ebook_reader_settings');
        Schema::dropIfExists('ebook_annotations');
        Schema::dropIfExists('ebook_episodes');
        Schema::dropIfExists('ebook_series');
        Schema::dropIfExists('ebook_rentals');
        Schema::dropIfExists('ebook_rental_plans');
        Schema::dropIfExists('ebook_files');
    }
};
