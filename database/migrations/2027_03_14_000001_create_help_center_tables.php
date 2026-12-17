<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The self-service side of the suite: the answers a business writes once so
 * customers can find them without raising a ticket.
 *
 * Categories hold articles the way folders hold files; an article is drafted,
 * published when it is fit to be read, and archived when it no longer tells the
 * truth. Readers vote on whether an article helped. Nothing here touches the
 * ledger, and nothing here names a customer.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('business')->hasTable('help_categories')) {
            return;
        }

        Schema::connection('business')->create('help_categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->string('name', 80);
            $table->string('slug', 100);
            $table->string('description', 300)->nullable();
            $table->unsignedInteger('position')->default(1);
            $table->boolean('is_public')->default(true);
            $table->timestamps();

            $table->unique(['workspace_id', 'slug']);
            $table->index(['workspace_id', 'position']);
        });

        Schema::connection('business')->create('help_articles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->foreignId('category_id')->constrained('help_categories')->restrictOnDelete();
            $table->string('title', 200);
            $table->string('slug', 240);
            $table->string('summary', 300)->nullable();
            $table->text('body')->nullable();
            $table->string('status', 20)->default('draft');
            $table->unsignedBigInteger('author_member_id')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->unsignedBigInteger('views')->default(0);
            $table->unsignedBigInteger('helpful_count')->default(0);
            $table->unsignedBigInteger('not_helpful_count')->default(0);
            $table->timestamps();

            $table->unique(['workspace_id', 'slug']);
            $table->index(['workspace_id', 'status']);
            $table->index(['workspace_id', 'category_id', 'status']);
            $table->index(['workspace_id', 'views']);
            $table->index('author_member_id');
        });
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('help_articles');
        Schema::connection('business')->dropIfExists('help_categories');
    }
};
