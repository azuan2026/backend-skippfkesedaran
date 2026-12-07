<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cawangan', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('nama');
            $table->string('negeri');
            $table->timestamps();
        });

        // Tiada kata laluan: login hanya melalui Google (moh.gov.my).
        Schema::create('users', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('google_id')->nullable()->unique();
            $table->string('avatar')->nullable();
            $table->string('status', 20)->default('menunggu')->index(); // menunggu | aktif | nyahaktif
            $table->string('jawatan')->nullable();
            $table->string('gred', 20)->nullable();
            $table->string('cawangan_id')->nullable();
            $table->foreign('cawangan_id')->references('id')->on('cawangan');
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('user_roles', function (Blueprint $table) {
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 30); // superadmin | penyelaras | pengurus_stor | pegawai
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['user_id', 'role']);
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignUlid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('users');
        Schema::dropIfExists('cawangan');
    }
};
