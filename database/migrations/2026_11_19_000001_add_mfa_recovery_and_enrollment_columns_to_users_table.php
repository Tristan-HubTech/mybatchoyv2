<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'mfa_required')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('mfa_required')->default(false);
            });
        }

        if (!Schema::hasColumn('users', 'mfa_confirmed_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('mfa_confirmed_at')->nullable();
            });
        }

        if (!Schema::hasColumn('users', 'mfa_backup_codes')) {
            Schema::table('users', function (Blueprint $table) {
                $table->text('mfa_backup_codes')->nullable();
            });
        }

        if (!Schema::hasColumn('users', 'mfa_last_totp_step')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('mfa_last_totp_step')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['mfa_last_totp_step', 'mfa_backup_codes', 'mfa_confirmed_at', 'mfa_required'] as $column) {
            if (Schema::hasColumn('users', $column)) {
                Schema::table('users', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};

