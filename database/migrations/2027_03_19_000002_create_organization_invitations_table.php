<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Formal invitations replace the implicit "member row created with status=invited".
 *
 * A membership row alone cannot carry a secret the invitee must redeem, so the
 * invitation is its own record: the bearer token is stored only as a SHA-256 hash
 * (the coupon pattern, ADR-004) and is exchanged, on acceptance, for a real seat.
 * Inviting by phone matters as much as by email, because the platform's primary
 * identity is a phone number.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organization_invitations')) {
            return;
        }

        Schema::create('organization_invitations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('email', 160)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('role', 20)->default('viewer');
            $table->string('job_title', 120)->nullable();
            $table->string('token_hash', 64)->unique();
            $table->string('status', 20)->default('pending');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('accepted_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
            $table->timestamps();

            $table->index(['workspace_id', 'status'], 'organization_invitations_status_index');
            $table->index('email', 'organization_invitations_email_index');
            $table->index('phone', 'organization_invitations_phone_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_invitations');
    }
};
