<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pinjaman', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('cawangan_id');
            $table->foreign('cawangan_id')->references('id')->on('cawangan');
            $table->string('kod', 20); // PJ-2026-0001
            $table->foreignUlid('pemohon_id')->constrained('users');
            $table->foreignUlid('event_id')->nullable()->constrained('events')->nullOnDelete();
            $table->string('tujuan', 500)->nullable();
            $table->date('tarikh_ambil');
            $table->date('tarikh_pulang');
            // dimohon | diluluskan | ditolak | dikeluarkan | lewat | dipulangkan | dibatalkan
            $table->string('status', 20)->default('dimohon');
            $table->string('sebab', 1000)->nullable();
            $table->text('catatan')->nullable();
            $table->foreignUlid('disemak_oleh')->nullable()->constrained('users');
            $table->timestampTz('disemak_pada')->nullable();
            $table->foreignUlid('dikeluarkan_oleh')->nullable()->constrained('users');
            $table->timestampTz('dikeluarkan_pada')->nullable();
            $table->timestampTz('dipulangkan_pada')->nullable();
            $table->timestampTz('lewat_pada')->nullable();
            $table->timestampsTz();

            $table->unique(['cawangan_id', 'kod']);
            $table->index(['cawangan_id', 'status', 'tarikh_ambil']);
            $table->index(['pemohon_id', 'status']);
        });

        // Baris permohonan: item + kuantiti diminta.
        Schema::create('pinjaman_item', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('pinjaman_id')->constrained('pinjaman')->cascadeOnDelete();
            $table->foreignUlid('item_id')->constrained('inventori_item');
            $table->unsignedInteger('kuantiti');
            // Item pukal sahaja (berunit dikira dari pinjaman_unit).
            $table->unsignedInteger('kuantiti_keluar')->default(0);
            $table->unsignedInteger('kuantiti_pulang')->default(0);
            $table->boolean('selesai')->default(false); // pukal: pemulangan sudah direkod
            $table->string('catatan_pulang', 500)->nullable();

            $table->unique(['pinjaman_id', 'item_id']);
        });

        // Unit sebenar yang dikeluarkan (item berunit), diimbas oleh Pengurus Stor.
        Schema::create('pinjaman_unit', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pinjaman_item_id')->constrained('pinjaman_item')->cascadeOnDelete();
            $table->foreignUlid('unit_id')->constrained('inventori_unit');
            $table->timestampTz('keluar_pada');
            $table->timestampTz('pulang_pada')->nullable();
            $table->string('keadaan_pulang', 10)->nullable(); // baik | rosak | hilang
            $table->string('catatan', 500)->nullable();
            $table->foreignUlid('dipulangkan_kepada')->nullable()->constrained('users');

            $table->index(['unit_id', 'pulang_pada']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pinjaman_unit');
        Schema::dropIfExists('pinjaman_item');
        Schema::dropIfExists('pinjaman');
    }
};
