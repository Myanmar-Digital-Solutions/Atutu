<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A member's own Shadowsocks servers, and the tunnel settings they want on each one.
 *
 * Three decisions are worth the explanation.
 *
 * The share link is stored as ciphertext and never as a column the API can select. A
 * link is a password: `ss://aes-256-gcm:secret@host:8388` says everything an eavesdropper
 * needs to use someone's exit. `link_cipher` holds the whole string under an `enc:v1:`
 * envelope, and the parsed half — host, port, cipher, remark — is duplicated into plain
 * columns so a list screen, a search and a diagnostic can be built without ever
 * decrypting. Those columns are what every read path returns; the plaintext is reachable
 * through one endpoint that exists because the member asked for it.
 *
 * Settings hang off the server, not the account. The upstream app works the same way:
 * bypass rules, per-app exclusions and proxy mode belong to the hop they describe, so a
 * member who keeps a fast local server and a slow far one can drive them differently
 * without hunting for a global switch first.
 *
 * `sort_order` is a real column rather than a `position` computed from `created_at`.
 * A profile list is dragged into order, and re-writing timestamps to move a row would
 * destroy the "added on" fact the same screen shows.
 *
 * These are member-owned tables on the default connection: a person routing their own
 * traffic is not acting for a workspace, and a tenant column would only hide their
 * servers from them on the device where they need them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vpn_servers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();

            // The label the member chose, or `host:port` when the link carried none.
            $table->string('remark', 180);

            // The parsed hop. `host` keeps an IPv6 literal without brackets, which is
            // what the client needs to render and what the engine needs to connect.
            $table->string('host', 255);
            $table->unsignedSmallInteger('port');
            $table->string('cipher', 64);
            $table->string('transport', 24)->nullable();
            $table->boolean('is_ipv6')->default(false);

            // A length is not the secret, and knowing it lets the profile screen warn about
            // a four-character password without decrypting the row that holds it.
            $table->unsignedSmallInteger('password_length')->default(0);

            // The whole `ss://` link, encrypted. Never selected into a list response.
            $table->text('link_cipher');

            // Tunnel shape, per profile. `mode` is `vpn` (a system route) or `proxy`
            // (a local SOCKS port the app is pointed at).
            $table->string('mode', 12)->default('vpn');
            $table->boolean('bypass_local_networks')->default(true);
            $table->boolean('dns_through_tunnel')->default(true);
            $table->json('blocked_apps')->nullable();
            $table->json('bypass_subnets')->nullable();

            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('connect_count')->default(0);
            $table->timestamp('last_connected_at')->nullable();

            $table->timestamps();
            // Not unique: two rows can be saved with the same weight by a client that
            // never went through the reorder path, and a rejected insert in a member's
            // own profile list would be a worse outcome than a tie broken by id.
            $table->index(['user_id', 'sort_order'], 'vpn_servers_user_order_index');
            $table->index(['user_id', 'is_default']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vpn_servers');
    }
};
