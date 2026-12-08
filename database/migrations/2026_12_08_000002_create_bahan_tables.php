<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bahan', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('cawangan_id');
            $table->foreign('cawangan_id')->references('id')->on('cawangan');
            $table->string('tajuk', 200);
            $table->string('jenis', 20); // poster / gambar / video / dokumen
            $table->text('keterangan')->nullable();
            $table->foreignUlid('event_id')->nullable()->constrained('events')->nullOnDelete();
            $table->date('tarikh');
            $table->foreignId('daerah_id')->constrained('daerah');
            $table->foreignId('lokasi_id')->nullable()->constrained('lokasi');
            $table->string('tempat', 300)->nullable();
            $table->boolean('kebenaran_gambar')->nullable(); // kebenaran guna gambar orang awam (PDPA)

            $table->string('status', 20)->default('draf');
            $table->string('sebab', 1000)->nullable();

            // Fail asal dalam object storage
            $table->string('storage_key', 300);
            $table->string('nama_fail', 255);
            $table->string('mime', 100);
            $table->unsignedBigInteger('saiz');
            $table->string('upload_id', 500)->nullable(); // multipart upload yang belum siap

            // Hasil pemprosesan media (queue)
            $table->string('media_status', 20)->default('menunggu'); // menunggu / siap / gagal / tiada
            $table->string('thumbnail_key', 300)->nullable();
            $table->string('preview_key', 300)->nullable();
            $table->unsignedInteger('lebar')->nullable();
            $table->unsignedInteger('tinggi')->nullable();
            $table->decimal('durasi', 10, 2)->nullable();

            $table->unsignedInteger('bil_paparan')->default(0);
            $table->unsignedInteger('bil_muat_turun')->default(0);

            $table->foreignUlid('dimuat_naik_oleh')->constrained('users');
            $table->foreignUlid('disemak_oleh')->nullable()->constrained('users');
            $table->timestampTz('disemak_pada')->nullable();
            $table->timestampTz('dihantar_pada')->nullable();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['cawangan_id', 'status', 'tarikh']);
            $table->index('event_id');
        });

        Schema::create('bahan_pegawai', function (Blueprint $table) {
            $table->foreignUlid('bahan_id')->constrained('bahan')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users');
            $table->primary(['bahan_id', 'user_id']);
        });

        // Tag / topik bahan = data rujukan kategori_bahan
        Schema::create('bahan_kategori', function (Blueprint $table) {
            $table->foreignUlid('bahan_id')->constrained('bahan')->cascadeOnDelete();
            $table->foreignId('kategori_bahan_id')->constrained('kategori_bahan');
            $table->primary(['bahan_id', 'kategori_bahan_id']);
        });

        // Rekod paparan & muat turun (untuk statistik)
        Schema::create('bahan_akses', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('bahan_id')->constrained('bahan')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users');
            $table->string('jenis', 20); // paparan / muat_turun / zip
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['bahan_id', 'jenis']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bahan_akses');
        Schema::dropIfExists('bahan_kategori');
        Schema::dropIfExists('bahan_pegawai');
        Schema::dropIfExists('bahan');
    }
};
