<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Jana slide .pptx (background job) & tema slide cawangan. */
    public function up(): void
    {
        Schema::create('slide_tema', function (Blueprint $table) {
            $table->string('cawangan_id', 50)->primary();
            $table->string('warna_utama', 7)->default('#0D3B36');
            $table->string('warna_aksen', 7)->default('#0F7B5A');
            $table->string('organisasi', 200)->default('Cawangan Penguatkuasaan Farmasi Pahang');
            $table->string('logo_key')->nullable();
            $table->foreignUlid('dikemaskini_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });

        Schema::create('slide_jobs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('cawangan_id', 50);
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('tajuk', 200);
            $table->jsonb('parameter');
            $table->string('status', 20)->default('menunggu');
            $table->text('ralat')->nullable();
            $table->string('output_key')->nullable();
            $table->unsignedBigInteger('saiz')->nullable();
            $table->unsignedSmallInteger('bilangan_slide')->nullable();
            $table->unsignedInteger('tempoh_ms')->nullable();
            $table->timestampTz('selesai_pada')->nullable();
            $table->timestampsTz();
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('slide_jobs');
        Schema::dropIfExists('slide_tema');
    }
};
