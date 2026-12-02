<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ajoute les colonnes de traçabilité auteur/rôle et date de publication sur `proprietes`.
     */
    public function up(): void
    {
        Schema::table('proprietes', function (Blueprint $table) {
            if (! Schema::hasColumn('proprietes', 'author_role')) {
                $table->string('author_role', 80)->nullable()->after('user_id');
                $table->index('author_role');
            }

            if (! Schema::hasColumn('proprietes', 'published_at')) {
                $table->timestamp('published_at')->nullable()->after('status');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('proprietes', function (Blueprint $table) {
            if (Schema::hasColumn('proprietes', 'author_role')) {
                $table->dropIndex(['author_role']);
                $table->dropColumn('author_role');
            }

            if (Schema::hasColumn('proprietes', 'published_at')) {
                $table->dropColumn('published_at');
            }
        });
    }
};
