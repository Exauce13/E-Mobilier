<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ajoute les champs dédiés à l'affectation dynamique d'une visite physique
     * à un Chef de zone (Responsable de zone) ainsi que sa traçabilité administrative.
     */
    public function up(): void
    {
        Schema::table('visite_clients', function (Blueprint $table) {
            if (! Schema::hasColumn('visite_clients', 'chef_zone_id')) {
                $table->foreignId('chef_zone_id')
                    ->nullable()
                    ->after('zone_id')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('visite_clients', 'assigned_by_id')) {
                $table->foreignId('assigned_by_id')
                    ->nullable()
                    ->after('chef_zone_id')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('visite_clients', 'assigned_at')) {
                $table->timestamp('assigned_at')
                    ->nullable()
                    ->after('assigned_by_id');
            }

            $table->index(['zone_id', 'chef_zone_id'], 'visite_clients_zone_chef_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('visite_clients', function (Blueprint $table) {
            $table->dropIndex('visite_clients_zone_chef_idx');

            if (Schema::hasColumn('visite_clients', 'assigned_by_id')) {
                $table->dropConstrainedForeignId('assigned_by_id');
            }
            if (Schema::hasColumn('visite_clients', 'chef_zone_id')) {
                $table->dropConstrainedForeignId('chef_zone_id');
            }
            if (Schema::hasColumn('visite_clients', 'assigned_at')) {
                $table->dropColumn('assigned_at');
            }
        });
    }
};
