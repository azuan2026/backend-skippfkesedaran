<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('templat', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('cawangan_id');
            $table->foreign('cawangan_id')->references('id')->on('cawangan');
            $table->string('tajuk', 200);
            $table->string('kategori', 20); // kertas_kerja | surat | borang | lain
            $table->text('keterangan')->nullable();
            $table->unsignedInteger('versi')->default(1);
            $table->unsignedInteger('muat_turun')->default(0);
            $table->foreignUlid('dicipta_oleh')->constrained('users');
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['cawangan_id', 'kategori']);
        });

        Schema::create('templat_versi', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('templat_id')->constrained('templat')->cascadeOnDelete();
            $table->unsignedInteger('versi');
            $table->string('storage_key');
            $table->string('nama_fail', 255);
            $table->string('mime', 120);
            $table->unsignedBigInteger('saiz');
            $table->string('catatan', 500)->nullable();
            $table->foreignUlid('user_id')->constrained('users');
            $table->timestampTz('created_at');

            $table->unique(['templat_id', 'versi']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('templat_versi');
        Schema::dropIfExists('templat');
    }
};
