<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('hr_attendance_records')) {
            Schema::connection('business')->create('hr_attendance_records', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->foreignId('employee_profile_id')->constrained('employee_profiles')->cascadeOnDelete();
                $table->timestamp('checked_in_at');
                $table->timestamp('checked_out_at')->nullable();
                $table->timestamps();
                $table->index(['workspace_id', 'employee_profile_id', 'checked_in_at'], 'hr_attendance_employee_index');
            });
        }

        if (! Schema::connection('business')->hasTable('hr_leave_types')) {
            Schema::connection('business')->create('hr_leave_types', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('name', 100);
                $table->boolean('paid')->default(true);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['workspace_id', 'name'], 'hr_leave_types_name_unique');
            });
        }

        if (! Schema::connection('business')->hasTable('hr_leave_requests')) {
            Schema::connection('business')->create('hr_leave_requests', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->foreignId('employee_profile_id')->constrained('employee_profiles')->cascadeOnDelete();
                $table->foreignId('leave_type_id')->constrained('hr_leave_types')->restrictOnDelete();
                $table->date('from_date');
                $table->date('to_date');
                $table->text('reason')->nullable();
                $table->string('status', 20)->default('pending');
                $table->unsignedBigInteger('reviewed_by_member_id')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();
                $table->index(['workspace_id', 'employee_profile_id', 'from_date'], 'hr_leave_employee_index');
                $table->index(['workspace_id', 'status', 'from_date'], 'hr_leave_status_index');
                $table->index('reviewed_by_member_id');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('hr_leave_requests');
        Schema::connection('business')->dropIfExists('hr_leave_types');
        Schema::connection('business')->dropIfExists('hr_attendance_records');
    }
};
