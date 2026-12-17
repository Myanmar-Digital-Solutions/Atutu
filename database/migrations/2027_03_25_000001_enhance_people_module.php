<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('business')->hasTable('employee_profiles')) {
            Schema::connection('business')->table('employee_profiles', function (Blueprint $table): void {
                if (! Schema::connection('business')->hasColumn('employee_profiles', 'local_name')) {
                    $table->string('local_name', 120)->nullable()->after('job_title');
                }
                if (! Schema::connection('business')->hasColumn('employee_profiles', 'known_as')) {
                    $table->string('known_as', 120)->nullable()->after('local_name');
                }
                if (! Schema::connection('business')->hasColumn('employee_profiles', 'phone')) {
                    $table->string('phone', 32)->nullable()->after('known_as');
                }
                if (! Schema::connection('business')->hasColumn('employee_profiles', 'date_of_birth')) {
                    $table->date('date_of_birth')->nullable()->after('phone');
                }
                if (! Schema::connection('business')->hasColumn('employee_profiles', 'gender')) {
                    $table->string('gender', 16)->nullable()->after('date_of_birth');
                }
                if (! Schema::connection('business')->hasColumn('employee_profiles', 'home_address')) {
                    $table->text('home_address')->nullable()->after('gender');
                }
                if (! Schema::connection('business')->hasColumn('employee_profiles', 'nationality')) {
                    $table->string('nationality', 64)->nullable()->after('home_address');
                }
                if (! Schema::connection('business')->hasColumn('employee_profiles', 'job_grade')) {
                    $table->string('job_grade', 40)->nullable()->after('job_title');
                }
                if (! Schema::connection('business')->hasColumn('employee_profiles', 'probation_end_on')) {
                    $table->date('probation_end_on')->nullable()->after('hired_at');
                }
                if (! Schema::connection('business')->hasColumn('employee_profiles', 'contract_start_on')) {
                    $table->date('contract_start_on')->nullable()->after('probation_end_on');
                }
                if (! Schema::connection('business')->hasColumn('employee_profiles', 'contract_end_on')) {
                    $table->date('contract_end_on')->nullable()->after('contract_start_on');
                }
                if (! Schema::connection('business')->hasColumn('employee_profiles', 'resigned_on')) {
                    $table->date('resigned_on')->nullable()->after('contract_end_on');
                }
            });

            Schema::connection('business')->table('employee_profiles', function (Blueprint $table): void {
                $table->index(['workspace_id', 'department_id'], 'employee_profiles_department_index');
                $table->index(['workspace_id', 'branch_id'], 'employee_profiles_branch_index');
            });
        }

        if (Schema::connection('business')->hasTable('hr_leave_types')) {
            Schema::connection('business')->table('hr_leave_types', function (Blueprint $table): void {
                if (! Schema::connection('business')->hasColumn('hr_leave_types', 'annual_allowance')) {
                    $table->unsignedSmallInteger('annual_allowance')->nullable()->after('paid');
                }
            });
        }

        if (Schema::connection('business')->hasTable('hr_attendance_records')) {
            Schema::connection('business')->table('hr_attendance_records', function (Blueprint $table): void {
                if (! Schema::connection('business')->hasColumn('hr_attendance_records', 'source')) {
                    $table->string('source', 16)->default('web')->after('checked_out_at');
                }
                if (! Schema::connection('business')->hasColumn('hr_attendance_records', 'note')) {
                    $table->string('note', 255)->nullable()->after('source');
                }
            });

            Schema::connection('business')->table('hr_attendance_records', function (Blueprint $table): void {
                $table->index(['workspace_id', 'checked_in_at'], 'hr_attendance_workspace_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::connection('business')->hasTable('hr_attendance_records')) {
            Schema::connection('business')->table('hr_attendance_records', function (Blueprint $table): void {
                $table->dropIndex('hr_attendance_workspace_index');
                $table->dropColumn(['source', 'note']);
            });
        }

        if (Schema::connection('business')->hasTable('hr_leave_types') && Schema::connection('business')->hasColumn('hr_leave_types', 'annual_allowance')) {
            Schema::connection('business')->table('hr_leave_types', function (Blueprint $table): void {
                $table->dropColumn('annual_allowance');
            });
        }

        if (Schema::connection('business')->hasTable('employee_profiles')) {
            Schema::connection('business')->table('employee_profiles', function (Blueprint $table): void {
                $table->dropIndex('employee_profiles_department_index');
                $table->dropIndex('employee_profiles_branch_index');
            });

            Schema::connection('business')->table('employee_profiles', function (Blueprint $table): void {
                $table->dropColumn([
                    'local_name', 'known_as', 'phone', 'date_of_birth', 'gender', 'home_address',
                    'nationality', 'job_grade', 'probation_end_on', 'contract_start_on', 'contract_end_on', 'resigned_on',
                ]);
            });
        }
    }
};
