<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Garanti l'unicité d'une demande de visite physique par utilisateur et par bien (client_id + property_id),
     * tout en archivant proprement les éventuels doublons historiques sans aucune perte de données.
     */
    public function up(): void
    {
        if (! Schema::hasTable('visite_clients_duplicate_archives')) {
            Schema::create('visite_clients_duplicate_archives', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('original_visite_id')->unique();
                $table->unsignedBigInteger('kept_visite_id')->index();
                $table->unsignedBigInteger('client_id')->index();
                $table->unsignedBigInteger('property_id')->index();
                $table->unsignedBigInteger('zone_id')->nullable();
                $table->unsignedBigInteger('target_agent_id')->nullable();
                $table->dateTime('scheduled_date')->nullable();
                $table->string('status', 32)->default('pending');
                $table->boolean('is_fee_paid')->default(false);
                $table->text('instructions_itineraire')->nullable();
                $table->text('compte_rendu')->nullable();
                $table->string('issue_cloture', 100)->nullable();
                $table->boolean('is_escalade_haute')->default(false);
                $table->decimal('offre_montant', 15, 2)->nullable();
                $table->timestamp('original_created_at')->nullable();
                $table->timestamp('original_updated_at')->nullable();
                $table->timestamp('archived_at')->useCurrent();
                $table->string('archive_reason', 255)->default('deduplication_before_unique_constraint');
            });
        }

        // Résolution non destructive des éventuels doublons existants avant la création de l'index unique
        $duplicateGroups = DB::table('visite_clients')
            ->select('client_id', 'property_id')
            ->groupBy('client_id', 'property_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        $statusPriority = [
            'completed' => 4,
            'confirmed' => 3,
            'pending' => 2,
            'cancelled' => 1,
        ];

        foreach ($duplicateGroups as $group) {
            $rows = DB::table('visite_clients')
                ->where('client_id', $group->client_id)
                ->where('property_id', $group->property_id)
                ->orderBy('id')
                ->get();

            if ($rows->count() <= 1) {
                continue;
            }

            // Conserver l'enregistrement le plus pertinent (statut avancé, frais payés, affectation zone/agent, plus ancien)
            $sorted = $rows->sort(function ($a, $b) use ($statusPriority) {
                $pA = $statusPriority[$a->status] ?? 0;
                $pB = $statusPriority[$b->status] ?? 0;
                if ($pA !== $pB) {
                    return $pB <=> $pA;
                }

                $paidA = (int) ((bool) $a->is_fee_paid);
                $paidB = (int) ((bool) $b->is_fee_paid);
                if ($paidA !== $paidB) {
                    return $paidB <=> $paidA;
                }

                $assignedA = ($a->target_agent_id !== null || $a->zone_id !== null) ? 1 : 0;
                $assignedB = ($b->target_agent_id !== null || $b->zone_id !== null) ? 1 : 0;
                if ($assignedA !== $assignedB) {
                    return $assignedB <=> $assignedA;
                }

                return $a->id <=> $b->id;
            })->values();

            $kept = $sorted->first();
            $duplicates = $sorted->slice(1);

            foreach ($duplicates as $dup) {
                DB::table('visite_clients_duplicate_archives')->insertOrIgnore([
                    'original_visite_id' => $dup->id,
                    'kept_visite_id' => $kept->id,
                    'client_id' => $dup->client_id,
                    'property_id' => $dup->property_id,
                    'zone_id' => $dup->zone_id ?? null,
                    'target_agent_id' => $dup->target_agent_id ?? null,
                    'scheduled_date' => $dup->scheduled_date ?? null,
                    'status' => $dup->status ?? 'pending',
                    'is_fee_paid' => (bool) ($dup->is_fee_paid ?? false),
                    'instructions_itineraire' => $dup->instructions_itineraire ?? null,
                    'compte_rendu' => $dup->compte_rendu ?? null,
                    'issue_cloture' => $dup->issue_cloture ?? null,
                    'is_escalade_haute' => (bool) ($dup->is_escalade_haute ?? false),
                    'offre_montant' => $dup->offre_montant ?? null,
                    'original_created_at' => $dup->created_at ?? null,
                    'original_updated_at' => $dup->updated_at ?? null,
                    'archived_at' => now(),
                    'archive_reason' => 'deduplication_before_unique_constraint',
                ]);

                if (Schema::hasTable('paiements')) {
                    DB::table('paiements')
                        ->where('payment_type', 'visit_fee')
                        ->where('related_entity_id', $dup->id)
                        ->update(['related_entity_id' => $kept->id]);
                }

                DB::table('visite_clients')->where('id', $dup->id)->delete();
            }
        }

        // Ajout de la contrainte d'unicité composite (client_id, property_id)
        Schema::table('visite_clients', function (Blueprint $table) {
            $table->unique(['client_id', 'property_id'], 'visite_clients_client_property_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('visite_clients', function (Blueprint $table) {
            $table->dropUnique('visite_clients_client_property_unique');
        });
    }
};
