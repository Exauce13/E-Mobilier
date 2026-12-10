<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('proprietes', function (Blueprint $table) {
            if (! Schema::hasColumn('proprietes', 'rejected_at')) {
                $table->timestamp('rejected_at')->nullable()->after('motif_rejet');
            }
            if (! Schema::hasColumn('proprietes', 'rejected_by')) {
                $table->foreignId('rejected_by')->nullable()->after('rejected_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('proprietes', 'resubmitted_at')) {
                $table->timestamp('resubmitted_at')->nullable()->after('rejected_by');
            }
        });

        if (! Schema::hasTable('property_moderation_histories')) {
            Schema::create('property_moderation_histories', function (Blueprint $table) {
                $table->id();
                $table->foreignId('propriete_id')->constrained('proprietes')->onDelete('cascade');
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('actor_role', 80)->nullable();
                $table->string('action', 40)->index(); // rejected, approved, resubmitted
                $table->string('previous_status', 40)->nullable();
                $table->string('new_status', 40);
                $table->text('motif')->nullable();
                $table->timestamps();

                $table->index(['propriete_id', 'created_at'], 'prop_mod_hist_prop_created_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('property_moderation_histories');

        Schema::table('proprietes', function (Blueprint $table) {
            if (Schema::hasColumn('proprietes', 'rejected_by')) {
                $table->dropConstrainedForeignId('rejected_by');
            }
            if (Schema::hasColumn('proprietes', 'rejected_at')) {
                $table->dropColumn('rejected_at');
            }
            if (Schema::hasColumn('proprietes', 'resubmitted_at')) {
                $table->dropColumn('resubmitted_at');
            }
        });
    }
};
