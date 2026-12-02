<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fait évoluer la table dédiée `proprietes_documents` vers une architecture normalisée et extensible :
     * - Convertit `document_type` en VARCHAR(100) pour supporter les 5 types de documents de parcelles
     *   (dont `certificat_etat_lieux`) et tout ajout ultérieur sans restructuration.
     * - Ajoute `file_path`, `storage_disk`, `original_name`, `mime_type`, `file_size`, `uploaded_by`.
     * - Préserve intégralement toutes les lignes existantes et backfill `file_path` / `original_name`.
     */
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE proprietes_documents MODIFY COLUMN document_type VARCHAR(100) NOT NULL');
        } elseif ($driver === 'pgsql') {
            DB::statement('ALTER TABLE proprietes_documents DROP CONSTRAINT IF EXISTS proprietes_documents_document_type_check');
            DB::statement('ALTER TABLE proprietes_documents ALTER COLUMN document_type TYPE VARCHAR(100)');
        }

        Schema::table('proprietes_documents', function (Blueprint $table) {
            if (! Schema::hasColumn('proprietes_documents', 'file_path')) {
                $table->string('file_path', 500)->nullable()->after('document_type');
            }
            if (! Schema::hasColumn('proprietes_documents', 'storage_disk')) {
                $table->string('storage_disk', 32)->default('local')->after('file_path');
            }
            if (! Schema::hasColumn('proprietes_documents', 'original_name')) {
                $table->string('original_name', 255)->nullable()->after('document_url');
            }
            if (! Schema::hasColumn('proprietes_documents', 'mime_type')) {
                $table->string('mime_type', 120)->nullable()->after('original_name');
            }
            if (! Schema::hasColumn('proprietes_documents', 'file_size')) {
                $table->unsignedBigInteger('file_size')->nullable()->after('mime_type');
            }
            if (! Schema::hasColumn('proprietes_documents', 'uploaded_by')) {
                $table->foreignId('uploaded_by')->nullable()->after('file_size')->constrained('users')->nullOnDelete();
            }
        });

        // Backfill non-destructif des anciens documents stockés sur le disque `public`
        $existingDocs = DB::table('proprietes_documents')
            ->whereNull('file_path')
            ->get(['id', 'document_url']);

        foreach ($existingDocs as $doc) {
            if (! $doc->document_url) {
                continue;
            }
            $parsedPath = parse_url($doc->document_url, PHP_URL_PATH) ?: $doc->document_url;
            $cleanPath = preg_replace('#^/?storage/#', '', (string) $parsedPath);

            DB::table('proprietes_documents')
                ->where('id', $doc->id)
                ->update([
                    'file_path' => $cleanPath,
                    'storage_disk' => 'public',
                    'original_name' => basename($cleanPath),
                ]);
        }

        // Index composite pour accélérer la recherche par propriété + type de document
        try {
            Schema::table('proprietes_documents', function (Blueprint $table) {
                $table->index(['propriete_id', 'document_type'], 'prop_docs_propriete_type_idx');
            });
        } catch (\Throwable) {
            // Index déjà présent
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        try {
            Schema::table('proprietes_documents', function (Blueprint $table) {
                $table->dropIndex('prop_docs_propriete_type_idx');
            });
        } catch (\Throwable) {
            // Ignorer si absent
        }

        Schema::table('proprietes_documents', function (Blueprint $table) {
            if (Schema::hasColumn('proprietes_documents', 'uploaded_by')) {
                $table->dropConstrainedForeignId('uploaded_by');
            }
            $cols = array_filter(
                ['file_path', 'storage_disk', 'original_name', 'mime_type', 'file_size'],
                fn (string $c) => Schema::hasColumn('proprietes_documents', $c)
            );
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
