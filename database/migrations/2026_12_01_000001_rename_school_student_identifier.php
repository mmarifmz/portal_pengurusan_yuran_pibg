<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('students', 'ssp_student_id') && ! Schema::hasColumn('students', 'school_student_id')) {
            Schema::table('students', fn ($table) => $table->renameColumn('ssp_student_id', 'school_student_id'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('students', 'school_student_id') && ! Schema::hasColumn('students', 'ssp_student_id')) {
            Schema::table('students', fn ($table) => $table->renameColumn('school_student_id', 'ssp_student_id'));
        }
    }
};
