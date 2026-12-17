<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_appointment_statuses', function (Blueprint $table): void {
            $table->string('employee_id', 20)->primary();
            $table->string('original_status', 30)->nullable();
            $table->string('applied_status', 30)->nullable();
            $table->unsignedBigInteger('appointment_id')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_appointment_statuses');
    }
};
