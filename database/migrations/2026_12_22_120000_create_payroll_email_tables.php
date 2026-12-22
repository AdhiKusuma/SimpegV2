<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_email_templates', function (Blueprint $table) {
            $table->id();
            $table->json('content');
            $table->string('updated_by', 100)->nullable();
            $table->timestamps();
        });
        Schema::create('payroll_email_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('tahun');
            $table->unsignedTinyInteger('bulan');
            $table->string('created_by', 100)->index();
            $table->string('status', 24)->default('queued')->index();
            $table->json('template');
            $table->json('office_scope');
            $table->boolean('is_test')->default(false);
            $table->string('resend_reason', 300)->nullable();
            $table->timestamps();
        });
        Schema::create('payroll_email_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('payroll_email_batches')->cascadeOnDelete();
            $table->unsignedBigInteger('entry_id')->nullable();
            $table->string('employee_id', 100);
            $table->string('employee_name');
            $table->string('office_code', 30)->nullable();
            $table->string('office_name')->nullable();
            $table->string('email')->nullable();
            $table->unsignedSmallInteger('tahun');
            $table->unsignedTinyInteger('bulan');
            $table->string('status', 24)->default('pending');
            $table->string('note', 300)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('attempted_at')->nullable()->index();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'batch_id']);
            $table->index(['employee_id', 'tahun', 'bulan'], 'payroll_email_duplicate_lookup');
        });
        Schema::create('payroll_email_dispatch_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->timestamp('next_allowed_at')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->unsignedBigInteger('recipient_id')->nullable();
        });
        DB::table('payroll_email_dispatch_state')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_email_dispatch_state');
        Schema::dropIfExists('payroll_email_recipients');
        Schema::dropIfExists('payroll_email_batches');
        Schema::dropIfExists('payroll_email_templates');
    }
};
