<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** SKU (Sasaran Kerja Utama): petunjuk boleh dikonfigurasi & sasaran tahunan. */
    public function up(): void
    {
        Schema::create('sku_petunjuk', function (Blueprint $table) {
            $table->id();
            $table->string('cawangan_id', 50);
            $table->string('kod', 20);
            $table->string('nama', 200);
            $table->string('formula', 30);
            $table->foreignId('jenis_event_id')->nullable()->constrained('jenis_event');
            $table->string('jenis_bahan', 20)->nullable();
            $table->unsignedSmallInteger('susunan')->default(0);
            $table->boolean('aktif')->default(true);
            $table->timestampsTz();
            $table->unique(['cawangan_id', 'kod']);
        });

        Schema::create('sku_sasaran', function (Blueprint $table) {
            $table->id();
            $table->foreignId('petunjuk_id')->constrained('sku_petunjuk')->cascadeOnDelete();
            // null = sasaran lalai untuk semua pegawai
            $table->foreignUlid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('tahun');
            $table->unsignedInteger('sasaran');
            $table->timestampsTz();
            $table->unique(['petunjuk_id', 'user_id', 'tahun'])->nullsNotDistinct();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sku_sasaran');
        Schema::dropIfExists('sku_petunjuk');
    }
};
