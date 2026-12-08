<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventori_item', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('cawangan_id');
            $table->foreign('cawangan_id')->references('id')->on('cawangan');
            $table->string('kod', 30);
            $table->string('nama', 200);
            $table->foreignId('kategori_inventori_id')->constrained('kategori_inventori');
            $table->string('jenis', 10); // berunit | pukal
            // Pukal: stok dalam stor. Berunit: tidak digunakan (dikira dari unit).
            $table->unsignedInteger('kuantiti')->default(0);
            $table->string('lokasi_simpanan', 200)->nullable();
            $table->decimal('nilai', 12, 2)->nullable();
            $table->text('keterangan')->nullable();
            $table->string('gambar_key')->nullable();
            $table->string('thumbnail_key')->nullable();
            $table->foreignUlid('dicipta_oleh')->constrained('users');
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->unique(['cawangan_id', 'kod']);
            $table->index(['cawangan_id', 'kategori_inventori_id']);
        });

        Schema::create('inventori_unit', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('item_id')->constrained('inventori_item')->cascadeOnDelete();
            $table->string('kod', 40);
            // dalam_stor | dipinjam | penyelenggaraan | hilang | dilupus
            $table->string('status', 20)->default('dalam_stor');
            $table->string('catatan', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['item_id', 'kod']);
            $table->index('status');
        });

        // Sejarah pergerakan / perubahan (append-only).
        Schema::create('inventori_pergerakan', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('item_id')->constrained('inventori_item')->cascadeOnDelete();
            $table->foreignUlid('unit_id')->nullable()->constrained('inventori_unit')->nullOnDelete();
            $table->string('jenis', 30);
            $table->integer('kuantiti')->nullable();
            $table->string('dari', 20)->nullable();
            $table->string('ke', 20)->nullable();
            $table->string('catatan', 500)->nullable();
            $table->ulid('pinjaman_id')->nullable()->index();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['item_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventori_pergerakan');
        Schema::dropIfExists('inventori_unit');
        Schema::dropIfExists('inventori_item');
    }
};
