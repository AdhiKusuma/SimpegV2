<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_publications', function (Blueprint $table): void {
            $table->string('target_mode', 20)->default('all');
            $table->json('target_values')->nullable();
            // NULL preserves the visibility contract of existing all-employee publications.
            $table->json('target_employee_ids')->nullable();
        });
        Schema::create('payroll_publication_recipients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('publication_id')->constrained('payroll_publications')->cascadeOnDelete();
            $table->string('employee_id', 100);
            $table->timestamp('published_at');
            $table->unique(['publication_id', 'employee_id'], 'payroll_publication_employee_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_publication_recipients');
        Schema::table('payroll_publications', function (Blueprint $table): void {
            $table->dropColumn(['target_mode', 'target_values', 'target_employee_ids']);
        });
    }
};
