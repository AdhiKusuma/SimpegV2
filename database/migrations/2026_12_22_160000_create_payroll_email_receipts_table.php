<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_email_receipts', function (Blueprint $table): void {
            $table->id();
            $table->string('employee_id', 100);
            $table->unsignedSmallInteger('tahun');
            $table->unsignedTinyInteger('bulan');
            $table->timestamp('accepted_at')->nullable();
            $table->unique(['employee_id', 'tahun', 'bulan'], 'payroll_email_receipt_period');
        });
        Schema::table('payroll_email_batches', function (Blueprint $table): void {
            $table->index(['status', 'updated_at'], 'payroll_email_retention_lookup');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_email_batches', fn (Blueprint $table) => $table->dropIndex('payroll_email_retention_lookup'));
        Schema::dropIfExists('payroll_email_receipts');
    }
};
