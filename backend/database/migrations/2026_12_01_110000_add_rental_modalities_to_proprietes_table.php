<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ajoute les modalités de location et d'usage (notamment pour les parcelles à louer ou vendre).
     */
    public function up(): void
    {
        Schema::table('proprietes', function (Blueprint $table) {
            if (! Schema::hasColumn('proprietes', 'rental_period')) {
                $table->string('rental_period', 30)->nullable()->after('avance_mois');
            }
            if (! Schema::hasColumn('proprietes', 'rental_duration_min')) {
                $table->unsignedInteger('rental_duration_min')->nullable()->after('rental_period');
            }
            if (! Schema::hasColumn('proprietes', 'rental_conditions')) {
                $table->text('rental_conditions')->nullable()->after('rental_duration_min');
            }
            if (! Schema::hasColumn('proprietes', 'parcelle_usage')) {
                $table->string('parcelle_usage', 100)->nullable()->after('rental_conditions');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('proprietes', function (Blueprint $table) {
            $cols = array_filter(
                ['rental_period', 'rental_duration_min', 'rental_conditions', 'parcelle_usage'],
                fn (string $col) => Schema::hasColumn('proprietes', $col)
            );
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
