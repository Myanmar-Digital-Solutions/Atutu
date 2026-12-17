<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Books already sells and streams like Music does; what it never had was a shelf.
 * A Myanmar reader arrives looking for "the newest" or "whatever this author wrote
 * next", so this adds the four things that turn a product list into a bookshop:
 *
 * `products.author_name` is the byline a reader searches and an author page groups
 * by. The royalty split already knows the author, but it is a pivot with roles and
 * shares, so reading it for every card would be a join per row; the denormalised
 * column is a display field the publisher or contributor owns, never a foreign key.
 * `pages` and `language` are the two facts a reader checks before opening a file,
 * and `pages` is what turns a reader position into a percentage.
 *
 * `book_shelves` is the editorial rail. A shelf is either curated by hand through
 * `book_shelf_product` or generated from a rule (`kind` + `reference`), so an admin
 * can pin a themed row without touching rows, and the homepage rails stay data.
 *
 * `product_grants` is how a free book becomes a library entry. Ownership is one
 * question — paid order or grant — so the reader, My library and the download link
 * never need a second code path for a zero-price title.
 *
 * `book_progress` stores the last page a member reached. It is keyed by user and
 * product because a bookmark is personal and re-opening the same book must land on
 * the same page, and `last_opened_at` is what "Continue reading" sorts by.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table): void {
                if (! Schema::hasColumn('products', 'author_name')) {
                    $table->string('author_name', 160)->nullable()->after('description');
                }
                if (! Schema::hasColumn('products', 'pages')) {
                    $table->unsignedMediumInteger('pages')->nullable()->after('author_name');
                }
                if (! Schema::hasColumn('products', 'language')) {
                    $table->string('language', 8)->nullable()->after('pages');
                }
            });

            Schema::table('products', function (Blueprint $table): void {
                $table->index(['product_type', 'author_name'], 'products_type_author_index');
            });
        }

        Schema::create('book_shelves', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('name_my', 160)->nullable();
            $table->string('slug', 140)->unique();
            $table->string('blurb', 300)->nullable();
            // manual | category | author | tag | free | newest | popular
            $table->string('kind', 20)->default('manual');
            $table->string('reference', 160)->nullable();
            $table->unsignedTinyInteger('item_limit')->default(12);
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'position']);
        });

        Schema::create('book_shelf_product', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('book_shelf_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['book_shelf_id', 'product_id']);
            $table->index(['book_shelf_id', 'position']);
        });

        Schema::create('product_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            // free | admin | promo
            $table->string('source', 20)->default('free');
            $table->timestamps();

            $table->unique(['user_id', 'product_id']);
        });

        Schema::create('book_progress', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedMediumInteger('page')->default(1);
            $table->unsignedMediumInteger('page_count')->nullable();
            $table->unsignedTinyInteger('percent')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('last_opened_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'product_id']);
            $table->index(['user_id', 'last_opened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('book_progress');
        Schema::dropIfExists('product_grants');
        Schema::dropIfExists('book_shelf_product');
        Schema::dropIfExists('book_shelves');

        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropIndex('products_type_author_index');
            });

            Schema::table('products', function (Blueprint $table): void {
                foreach (['language', 'pages', 'author_name'] as $column) {
                    if (Schema::hasColumn('products', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
