<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_tukin_indices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('tahun');
            $table->unsignedTinyInteger('bulan');
            $table->string('branch_code', 3);
            $table->decimal('percentage', 5, 2);
            $table->string('updated_by', 64)->nullable();
            $table->timestamps();
            $table->unique(['tahun', 'bulan', 'branch_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_tukin_indices');
    }
};
