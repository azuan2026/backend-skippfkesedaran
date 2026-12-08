<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('cawangan_id');
            $table->foreign('cawangan_id')->references('id')->on('cawangan');
            $table->string('nama', 200);
            $table->foreignId('jenis_event_id')->constrained('jenis_event');
            $table->timestampTz('mula');
            $table->timestampTz('tamat');
            $table->foreignId('daerah_id')->constrained('daerah');
            $table->foreignId('lokasi_id')->nullable()->constrained('lokasi');
            $table->string('tempat', 300)->nullable();
            $table->string('penganjur', 300)->nullable();
            $table->unsignedInteger('sasaran_peserta')->nullable();
            $table->text('barang_diperlukan')->nullable();
            $table->text('catatan')->nullable();
            $table->string('status', 20)->default('cadangan');
            $table->string('sebab', 1000)->nullable();
            $table->foreignUlid('pic_id')->constrained('users');
            $table->foreignUlid('dicipta_oleh')->constrained('users');
            $table->foreignUlid('disemak_oleh')->nullable()->constrained('users');
            $table->timestampTz('disemak_pada')->nullable();
            $table->timestampsTz();

            $table->index(['cawangan_id', 'mula']);
            $table->index('status');
        });

        Schema::create('event_pegawai', function (Blueprint $table) {
            $table->foreignUlid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users');
            $table->primary(['event_id', 'user_id']);
        });

        Schema::create('event_laporan', function (Blueprint $table) {
            $table->foreignUlid('event_id')->primary()->constrained('events')->cascadeOnDelete();
            $table->unsignedInteger('peserta_sebenar');
            $table->text('ringkasan');
            $table->text('isu')->nullable();
            $table->foreignUlid('dihantar_oleh')->constrained('users');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_laporan');
        Schema::dropIfExists('event_pegawai');
        Schema::dropIfExists('events');
    }
};
