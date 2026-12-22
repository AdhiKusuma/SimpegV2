<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_email_recipients', function (Blueprint $table): void {
            $table->string('message_id')->nullable()->unique();
            $table->string('delivery_code', 16)->nullable();
            $table->timestamp('delivery_reported_at')->nullable();
        });
        Schema::create('payroll_email_bounce_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('mailbox_key', 64)->nullable();
            $table->unsignedBigInteger('uid_validity')->nullable();
            $table->unsignedBigInteger('last_uid')->default(0);
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('succeeded_at')->nullable();
            $table->string('error_code', 40)->nullable();
        });
        DB::table('payroll_email_bounce_state')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_email_bounce_state');
        Schema::table('payroll_email_recipients', function (Blueprint $table): void {
            $table->dropUnique(['message_id']);
            $table->dropColumn(['message_id', 'delivery_code', 'delivery_reported_at']);
        });
    }
};
