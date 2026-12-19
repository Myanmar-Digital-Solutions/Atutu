<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mate — meeting strangers on purpose.
 *
 * Five doors, one set of tables: the soul game (anonymous text deck), the voice game
 * (a timed blind call), the party room (many voices, one topic, gifts flying), the feed
 * (what the people you matched are doing), and the avatar (who you are while doing it).
 *
 * Everything here is platform-side, not suite-side: a Mate room has no `workspace_id`
 * because it is not a business's room, and a match has no tenant because the two people
 * in it are the whole subject.
 *
 * Two decisions worth keeping in sight:
 *
 * 1. Threads and calls are borrowed, never duplicated. `mate_matches.conversation_id`
 *    points at a real `conversations` row, so a match shows up in the member's ordinary
 *    inbox and the platform keeps one message store, one read-receipt path and one
 *    moderation surface instead of a parallel social silo nobody audits.
 *
 * 2. Diamonds are Mate's own closed ledger, not a second wallet. They are bought with
 *    ATT (one debit on the real wallet, one credit here) and spent only inside Mate, so
 *    a gift can never be withdrawn and the money that leaves a member's wallet cannot
 *    come back out as cash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mate_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();

            // The name a stranger sees. It is not the account username and it is not the
            // real name, because the first screen of the soul game is deliberately anonymous.
            $table->string('handle', 24)->unique();
            $table->string('bio', 280)->nullable();
            $table->string('gender', 12)->nullable();
            $table->string('seeking', 12)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('timezone', 64)->default('Asia/Yangon');

            // Interests as free text, capped in the service rather than the column: the deck
            // filters on these with LIKE, and a json index would not help a two-word match.
            $table->json('interests')->nullable();

            // A deterministic seed the clients expand into the same face, plus the ids of the
            // cosmetics currently worn. The avatar is rendered from these, never stored as art.
            $table->unsignedBigInteger('avatar_seed')->default(0);
            $table->json('avatar_equipped')->nullable();

            // The recorded voice intro the voice game plays before a name is ever shown.
            $table->string('voice_intro_path', 500)->nullable();
            $table->unsignedInteger('voice_intro_seconds')->default(0);

            $table->boolean('is_discoverable')->default(true);
            $table->timestamp('last_seen_at')->nullable();

            // Denormalised counters. The deck sorts and tiles by these a hundred times a day,
            // and counting a swipe table on every page would make the popular members slow.
            $table->unsignedInteger('likes_received')->default(0);
            $table->unsignedInteger('matches_count')->default(0);
            $table->unsignedInteger('posts_count')->default(0);
            $table->unsignedInteger('gifts_received')->default(0);

            $table->timestamp('vip_expires_at')->nullable();
            $table->timestamp('profile_completed_at')->nullable();
            $table->timestamps();

            $table->index(['is_discoverable', 'last_seen_at']);
            $table->index(['city', 'is_discoverable']);
            $table->index('vip_expires_at');
        });

        Schema::create('mate_wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();

            // Diamonds only ever move through mate_wallet_entries, and balance_after is
            // written in the same statement, so the ledger is the audit of the balance.
            $table->unsignedBigInteger('diamonds')->default(0);
            $table->unsignedBigInteger('lifetime_earned')->default(0);
            $table->unsignedBigInteger('lifetime_spent')->default(0);
            $table->timestamp('daily_grant_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mate_wallet_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_id')->constrained('mate_wallets')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Signed: a gift is negative, a purchase is positive. Kept as one column rather
            // than a type + magnitude pair so a sum over the table is already the balance.
            $table->bigInteger('amount');
            $table->unsignedBigInteger('balance_after');
            $table->string('reason', 40);
            $table->string('note', 191)->nullable();
            $table->nullableMorphs('reference');
            $table->timestamps();

            $table->index(['user_id', 'id']);
            $table->index('reason');
        });

        Schema::create('mate_swipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('to_user_id')->constrained('users')->cascadeOnDelete();

            // A like in the soul deck and a like on a voice card are different decisions about
            // different things, and a member may make both on the same person.
            $table->string('deck', 12)->default('soul');
            $table->string('action', 12);
            $table->timestamps();

            $table->unique(['from_user_id', 'to_user_id', 'deck']);
            $table->index(['to_user_id', 'action']);
        });

        Schema::create('mate_matches', function (Blueprint $table) {
            $table->id();

            // Always the smaller id first, so one row per pair is expressible as a unique
            // index instead of a check the application has to remember.
            $table->unsignedBigInteger('lower_user_id');
            $table->unsignedBigInteger('higher_user_id');
            $table->string('pair_key', 40)->unique();
            $table->string('source', 12)->default('soul');

            // The thread is Chat's. A match that cannot be answered from the inbox is a
            // second messaging system wearing a different name.
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_archived')->default(false);
            $table->timestamp('first_message_at')->nullable();
            $table->timestamps();

            $table->unique(['lower_user_id', 'higher_user_id']);
            $table->index(['higher_user_id', 'is_archived']);
        });

        Schema::create('mate_voice_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('initiator_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('responder_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('mode', 12)->default('speed');
            $table->string('status', 12)->default('waiting');

            // The budget is written when the session starts, from config, so changing the
            // limit later never silently shortens a call already in progress.
            $table->unsignedInteger('seconds_limit')->default(60);
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('seconds_used')->default(0);

            // The platform Call row this session rides on, when one was ever opened.
            $table->unsignedBigInteger('call_id')->nullable();
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('end_reason', 24)->nullable();
            $table->timestamps();

            $table->index(['status', 'mode', 'created_at']);
            $table->index('responder_user_id');
        });

        Schema::create('mate_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 80);
            $table->string('topic', 140)->nullable();
            $table->string('cover_path', 500)->nullable();
            $table->unsignedInteger('capacity')->default(8);

            // `open` rooms sit in the public list; a closed room keeps its members and its
            // transcript but disappears from discovery, which is what an host actually means
            // by "we're done for tonight".
            $table->boolean('is_open')->default(true);
            $table->string('visibility', 12)->default('public');
            $table->json('tags')->nullable();

            $table->unsignedInteger('peak_listeners')->default(0);
            $table->unsignedInteger('gifts_total')->default(0);
            $table->timestamp('last_active_at')->nullable();
            $table->timestamps();

            $table->index(['is_open', 'visibility', 'last_active_at']);
            $table->index('owner_user_id');
        });

        Schema::create('mate_room_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained('mate_rooms')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 12)->default('listener');

            // One row per person per room, kept after they leave, because "who was in the
            // room when the gift was sent" is a moderation question asked months later.
            $table->string('mic_state', 12)->default('off');
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->unsignedInteger('speak_seconds')->default(0);
            $table->timestamps();

            $table->unique(['room_id', 'user_id']);
            $table->index(['room_id', 'role']);
        });

        Schema::create('mate_room_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained('mate_rooms')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 12)->default('chat');
            $table->string('body', 500);

            // The gift row a `gift` line describes, so deleting the send removes the echo.
            $table->unsignedBigInteger('gift_send_id')->nullable();
            $table->timestamps();

            $table->index(['room_id', 'id']);
        });

        Schema::create('mate_gifts', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 60);
            $table->string('name_myanmar', 60)->nullable();
            $table->string('icon', 24)->default('gift');
            $table->unsignedInteger('diamonds');

            // A VIP-only gift is the membership's visible perk: the same room, one thing
            // a non-member cannot send.
            $table->boolean('vip_only')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'sort']);
        });

        Schema::create('mate_gift_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gift_id')->constrained('mate_gifts')->restrictOnDelete();
            $table->foreignId('sender_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('receiver_user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('diamonds');
            $table->string('message', 191)->nullable();
            $table->boolean('is_combo')->default(false);

            // Exactly one of these is set: a gift lands in a room, on a post, or in a match.
            $table->foreignId('room_id')->nullable()->constrained('mate_rooms')->nullOnDelete();
            $table->unsignedBigInteger('post_id')->nullable();
            $table->unsignedBigInteger('match_id')->nullable();
            $table->foreignId('wallet_entry_id')->nullable()->constrained('mate_wallet_entries')->nullOnDelete();
            $table->timestamps();

            $table->index(['receiver_user_id', 'id']);
            $table->index(['sender_user_id', 'id']);
            $table->index('room_id');
        });

        Schema::create('mate_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('body', 1000)->nullable();

            // The feed carries text, pictures and a voice note, and a voice note is the
            // feature: "explore lives around the world" starts with hearing them.
            $table->json('media')->nullable();
            $table->string('voice_path', 500)->nullable();
            $table->unsignedInteger('voice_seconds')->default(0);
            $table->json('tags')->nullable();
            $table->string('visibility', 12)->default('public');

            $table->unsignedInteger('likes_count')->default(0);
            $table->unsignedInteger('comments_count')->default(0);
            $table->unsignedInteger('gifts_count')->default(0);
            $table->unsignedInteger('views_count')->default(0);
            $table->boolean('is_pinned')->default(false);
            $table->string('status', 12)->default('live');
            $table->timestamps();

            $table->index(['user_id', 'id']);
            $table->index(['visibility', 'status', 'id']);
        });

        Schema::create('mate_post_likes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('mate_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['post_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('mate_post_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('mate_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('mate_post_comments')->cascadeOnDelete();
            $table->string('body', 400);
            $table->string('status', 12)->default('live');
            $table->timestamps();

            $table->index(['post_id', 'id']);
        });

        Schema::create('mate_avatar_items', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();

            // The layers a face is built from, in the order a client paints them.
            $table->string('kind', 16);
            $table->string('name', 60);
            $table->string('name_myanmar', 60)->nullable();
            $table->unsignedInteger('diamonds')->default(0);
            $table->string('rarity', 12)->default('common');
            $table->boolean('vip_only')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);

            // The drawable itself: a colour set and a path, so the avatar is identical on
            // every client and no art pipeline is needed to add a hat.
            $table->json('traits')->nullable();
            $table->timestamps();

            $table->index(['kind', 'is_active', 'sort']);
        });

        Schema::create('mate_avatar_owned', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('mate_avatar_items')->cascadeOnDelete();
            $table->string('source', 12)->default('purchase');
            $table->unsignedBigInteger('wallet_entry_id')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mate_avatar_owned');
        Schema::dropIfExists('mate_avatar_items');
        Schema::dropIfExists('mate_post_comments');
        Schema::dropIfExists('mate_post_likes');
        Schema::dropIfExists('mate_posts');
        Schema::dropIfExists('mate_gift_sends');
        Schema::dropIfExists('mate_gifts');
        Schema::dropIfExists('mate_room_messages');
        Schema::dropIfExists('mate_room_members');
        Schema::dropIfExists('mate_rooms');
        Schema::dropIfExists('mate_voice_sessions');
        Schema::dropIfExists('mate_matches');
        Schema::dropIfExists('mate_swipes');
        Schema::dropIfExists('mate_wallet_entries');
        Schema::dropIfExists('mate_wallets');
        Schema::dropIfExists('mate_profiles');
    }
};
