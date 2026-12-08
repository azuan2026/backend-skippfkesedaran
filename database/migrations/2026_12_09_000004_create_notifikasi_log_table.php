<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Rekod notifikasi berjadual yang telah dihantar (elak hantar berganda). */
    public function up(): void
    {
        Schema::create('notifikasi_log', function (Blueprint $table) {
            $table->id();
            $table->string('kunci', 191)->unique();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('jenis', 50);
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifikasi_log');
    }
};
