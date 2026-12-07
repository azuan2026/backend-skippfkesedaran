<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Jadual data rujukan ringkas (id, nama, aktif). */
    private const SIMPLE = ['jenis_event', 'daerah', 'kategori_bahan', 'kategori_inventori'];

    public function up(): void
    {
        foreach (self::SIMPLE as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('nama');
                $table->boolean('aktif')->default(true);
                $table->timestamps();
            });
        }

        Schema::create('lokasi', function (Blueprint $table) {
            $table->id();
            $table->string('nama');
            $table->boolean('aktif')->default(true);
            $table->foreignId('daerah_id')->nullable()->constrained('daerah');
            $table->string('alamat', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lokasi');
        foreach (array_reverse(self::SIMPLE) as $name) {
            Schema::dropIfExists($name);
        }
    }
};
