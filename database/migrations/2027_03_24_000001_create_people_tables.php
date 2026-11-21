<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hr_attendance_records')) {
            Schema::create('hr_attendance_records', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->foreignId('employee_profile_id')->constrained('employee_profiles')->cascadeOnDelete();
                $table->timestamp('checked_in_at');
                $table->timestamp('checked_out_at')->nullable();
                $table->timestamps();
                $table->index(['workspace_id', 'employee_profile_id', 'checked_in_at'], 'hr_attendance_employee_index');
            });
        }

        if (! Schema::hasTable('hr_leave_types')) {
            Schema::create('hr_leave_types', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->string('name', 100);
                $table->boolean('paid')->default(true);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['workspace_id', 'name'], 'hr_leave_types_name_unique');
            });
        }

        if (! Schema::hasTable('hr_leave_requests')) {
            Schema::create('hr_leave_requests', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->constrained('suite_workspaces')->cascadeOnDelete();
                $table->foreignId('employee_profile_id')->constrained('employee_profiles')->cascadeOnDelete();
                $table->foreignId('leave_type_id')->constrained('hr_leave_types')->restrictOnDelete();
                $table->date('from_date');
                $table->date('to_date');
                $table->text('reason')->nullable();
                $table->string('status', 20)->default('pending');
                $table->foreignId('reviewed_by_member_id')->nullable()->constrained('suite_members')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();
                $table->index(['workspace_id', 'employee_profile_id', 'from_date'], 'hr_leave_employee_index');
                $table->index(['workspace_id', 'status', 'from_date'], 'hr_leave_status_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_leave_requests');
        Schema::dropIfExists('hr_leave_types');
        Schema::dropIfExists('hr_attendance_records');
    }
};
