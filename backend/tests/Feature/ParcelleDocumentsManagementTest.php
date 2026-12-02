<?php

namespace Tests\Feature;

use App\Models\Proprietes;
use App\Models\Proprietes_document;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ParcelleDocumentsManagementTest extends TestCase
{
    use DatabaseTransactions;

    protected User $owner;
    protected User $otherUser;
    protected User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Config::set('payments.enabled', false);

        foreach (['Super Admin Principal', 'Secrétaire', 'Responsable de zone', 'Client', 'Agent mobilier'] as $r) {
            Role::firstOrCreate(['name' => $r]);
        }

        $this->owner = User::factory()->create([
            'telephone' => '+22901' . random_int(10000000, 99999999),
            'statut' => 'actif',
        ]);
        $this->owner->assignRole('Client');

        $this->otherUser = User::factory()->create([
            'telephone' => '+22901' . random_int(10000000, 99999999),
            'statut' => 'actif',
        ]);
        $this->otherUser->assignRole('Client');

        $this->superAdmin = User::factory()->create([
            'telephone' => '+22901' . random_int(10000000, 99999999),
            'statut' => 'actif',
        ]);
        $this->superAdmin->assignRole('Super Admin Principal');
    }

    protected function disk(string $name): FilesystemAdapter
    {
        /** @var FilesystemAdapter $adapter */
        $adapter = Storage::disk($name);

        return $adapter;
    }

    protected function baseParcellePayload(array $overrides = []): array
    {
        return array_merge([
            'type' => 'parcelle',
            'transaction_type' => 'vente',
            'commune' => 'Abomey-Calavi',
            'arrondissement' => '2',
            'quartier' => 'Togoudo',
            'accessibilite' => 'Voie pavée',
            'eau_courant' => 'SBEE & SONEB',
            'surface' => 500,
            'prix' => 15000000,
            'description' => 'Parcelle test gestion documentaire.',
            'photo' => UploadedFile::fake()->create('parcelle.jpg', 100, 'image/jpeg'),
        ], $overrides);
    }

    public function test_create_parcelle_with_zero_one_multiple_and_all_five_optional_documents(): void
    {
        // 1. Parcelle en vente avec 0 document
        $zeroVente = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/proprietes', $this->baseParcellePayload(['transaction_type' => 'vente']));
        $zeroVente->assertStatus(201);
        $this->assertCount(0, $zeroVente->json('data.propriete.documents'));

        // 2. Parcelle en location avec 0 document
        $zeroLoc = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/proprietes', $this->baseParcellePayload([
                'transaction_type' => 'location',
                'prix' => 80000,
                'rental_period' => 'mensuel',
            ]));
        $zeroLoc->assertStatus(201);
        $this->assertCount(0, $zeroLoc->json('data.propriete.documents'));

        // 3. Parcelle avec UNIQUEMENT un titre foncier (1 document)
        $oneDoc = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/proprietes', $this->baseParcellePayload([
                'titre_foncier' => UploadedFile::fake()->create('tf_parcelle.pdf', 250, 'application/pdf'),
            ]));
        $oneDoc->assertStatus(201);
        $oneDocs = $oneDoc->json('data.propriete.documents');
        $this->assertCount(1, $oneDocs);
        $this->assertEquals('titre_foncier', $oneDocs[0]['document_type']);
        $this->assertEquals('Titre foncier', $oneDocs[0]['document_label']);
        $this->assertEquals('tf_parcelle.pdf', $oneDocs[0]['original_name']);
        $this->assertEquals($this->owner->id, $oneDocs[0]['uploaded_by']);
        $this->assertEquals('local', $oneDocs[0]['storage_disk']);

        // 4. Parcelle avec plusieurs documents (2 documents : convention + CEC)
        $multiDocs = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/proprietes', $this->baseParcellePayload([
                'convention_vente' => UploadedFile::fake()->create('convention.pdf', 180, 'application/pdf'),
                'certificat_etat_lieux' => UploadedFile::fake()->create('cec.jpg', 120, 'image/jpeg'),
            ]));
        $multiDocs->assertStatus(201);
        $this->assertCount(2, $multiDocs->json('data.propriete.documents'));

        // 5. Parcelle avec les CINQ documents simultanément
        $fiveDocs = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/proprietes', $this->baseParcellePayload([
                'convention_vente' => UploadedFile::fake()->create('doc1_convention.pdf', 150, 'application/pdf'),
                'permis_habiter' => UploadedFile::fake()->create('doc2_permis.pdf', 160, 'application/pdf'),
                'attestation_recasement' => UploadedFile::fake()->create('doc3_recasement.jpg', 140, 'image/jpeg'),
                'titre_foncier' => UploadedFile::fake()->create('doc4_tf.pdf', 220, 'application/pdf'),
                'certificat_etat_lieux' => UploadedFile::fake()->create('doc5_cec.png', 130, 'image/png'),
            ]));
        $fiveDocs->assertStatus(201);
        $savedDocs = $fiveDocs->json('data.propriete.documents');
        $this->assertCount(5, $savedDocs);

        $savedTypes = collect($savedDocs)->pluck('document_type')->sort()->values()->all();
        $this->assertEquals([
            'attestation_recasement',
            'certificat_etat_lieux',
            'convention_vente',
            'permis_habiter',
            'titre_foncier',
        ], $savedTypes);

        // Tous les fichiers sont stockés sur le disque privé `local` (jamais exposés sur `public`)
        foreach ($savedDocs as $doc) {
            $this->disk('local')->assertExists($doc['file_path']);
            $this->disk('public')->assertMissing($doc['file_path']);
        }
    }

    public function test_add_replace_delete_and_secure_download_documents_with_permission_checks(): void
    {
        // Créer une parcelle non publiée (pending) appartenant à $this->owner
        $res = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/proprietes', $this->baseParcellePayload());
        $res->assertStatus(201);
        $propId = $res->json('data.propriete.id');

        // 1. Ajouter un document après publication (Titre foncier)
        $addRes = $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/proprietes/{$propId}/documents", [
                'document_type' => 'titre_foncier',
                'file' => UploadedFile::fake()->create('tf_v1.pdf', 200, 'application/pdf'),
            ]);
        $addRes->assertStatus(201)
            ->assertJsonPath('success', true);

        $docId = $addRes->json('data.added.0.id');
        $v1Path = $addRes->json('data.added.0.file_path');
        $this->disk('local')->assertExists($v1Path);

        // 2. Un autre utilisateur ne peut PAS télécharger le document d'un bien non publié (403)
        $this->actingAs($this->otherUser, 'sanctum')
            ->get("/api/proprietes/{$propId}/documents/{$docId}/download")
            ->assertStatus(403);

        // 3. L'auteur peut télécharger le document sécurisé (200)
        $downloadRes = $this->actingAs($this->owner, 'sanctum')
            ->get("/api/proprietes/{$propId}/documents/{$docId}/download");
        $downloadRes->assertStatus(200);

        // 4. Un autre utilisateur ne peut PAS ajouter, remplacer ni supprimer de document (403)
        $this->actingAs($this->otherUser, 'sanctum')
            ->postJson("/api/proprietes/{$propId}/documents", [
                'document_type' => 'cec',
                'file' => UploadedFile::fake()->create('hack.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(403);

        $this->actingAs($this->otherUser, 'sanctum')
            ->postJson("/api/proprietes/{$propId}/documents/{$docId}", [
                'file' => UploadedFile::fake()->create('hack2.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(403);

        $this->actingAs($this->otherUser, 'sanctum')
            ->deleteJson("/api/proprietes/{$propId}/documents/{$docId}")
            ->assertStatus(403);

        // 5. Validation MIME stricte : un fichier non autorisé (.txt) est rejeté (422)
        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/proprietes/{$propId}/documents", [
                'document_type' => 'convention_vente',
                'file' => UploadedFile::fake()->create('script.txt', 50, 'text/plain'),
            ])
            ->assertStatus(422);

        // 6. Remplacer le document : nouveau fichier stocké, ancien fichier v1 supprimé en sécurité
        $replaceRes = $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/proprietes/{$propId}/documents/{$docId}", [
                'document_type' => 'titre_foncier',
                'file' => UploadedFile::fake()->create('tf_v2.pdf', 300, 'application/pdf'),
            ]);
        $replaceRes->assertStatus(200)
            ->assertJsonPath('data.document.original_name', 'tf_v2.pdf');

        $v2Path = $replaceRes->json('data.document.file_path');
        $this->assertNotEquals($v1Path, $v2Path);
        $this->disk('local')->assertExists($v2Path);
        $this->disk('local')->assertMissing($v1Path);

        // 7. Suppression sécurisée : si une 2e référence partageait le même fichier, le fichier physique est préservé
        $sharedClone = Proprietes_document::create([
            'propriete_id' => $propId,
            'document_type' => 'autre',
            'file_path' => $v2Path,
            'storage_disk' => 'local',
            'document_url' => '',
            'original_name' => 'clone.pdf',
            'uploaded_by' => $this->owner->id,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->deleteJson("/api/proprietes/{$propId}/documents/{$docId}")
            ->assertStatus(200);

        // Fichier encore référencé par $sharedClone -> préservé !
        $this->disk('local')->assertExists($v2Path);

        // Suppression de la dernière référence -> fichier physique nettoyé !
        $this->actingAs($this->owner, 'sanctum')
            ->deleteJson("/api/proprietes/{$propId}/documents/{$sharedClone->id}")
            ->assertStatus(200);
        $this->disk('local')->assertMissing($v2Path);

        // 8. Vérification des détails de la fiche publiée (les documents y apparaissent bien)
        Proprietes::where('id', $propId)->update(['status' => 'published', 'published_at' => now()]);
        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/proprietes/{$propId}/documents", [
                'document_type' => 'certificat_etat_lieux',
                'file' => UploadedFile::fake()->create('cec_final.pdf', 120, 'application/pdf'),
            ])->assertStatus(201);

        $detailRes = $this->actingAs($this->otherUser, 'sanctum')->getJson("/api/proprietes/{$propId}");
        $detailRes->assertStatus(200)
            ->assertJsonPath('data.documents.0.document_type', 'certificat_etat_lieux')
            ->assertJsonPath('data.documents.0.document_label', "Certificat d'État des lieux (CEC)")
            ->assertJsonPath('data.documents.0.original_name', 'cec_final.pdf');
    }

    public function test_temporary_signed_url_enables_secure_mobile_download_without_exposing_bearer_token(): void
    {
        // Parcelle non publiée appartenant à $this->owner avec 1 document privé
        $res = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/proprietes', $this->baseParcellePayload([
                'titre_foncier' => UploadedFile::fake()->create('tf_mobile.pdf', 150, 'application/pdf'),
            ]));
        $res->assertStatus(201);
        $propId = $res->json('data.propriete.id');
        $docId = $res->json('data.propriete.documents.0.id');

        // 1. Utilisateur non autorisé ne peut PAS obtenir d'URL signée (403)
        $this->actingAs($this->otherUser, 'sanctum')
            ->postJson("/api/proprietes/{$propId}/documents/{$docId}/signed-url")
            ->assertStatus(403);

        // 2. L'auteur obtient une URL signée temporaire (valable 2 min)
        $signedRes = $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/proprietes/{$propId}/documents/{$docId}/signed-url", ['inline' => true]);
        $signedRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.document_id', $docId);

        $signedUrl = $signedRes->json('data.url');
        $this->assertStringContainsString('signature=', $signedUrl);
        $this->assertStringContainsString('expires=', $signedUrl);

        // 3. Téléchargement direct via l'URL signée SANS header Bearer (cas navigateur mobile natif) -> 200
        $this->get($signedUrl)->assertStatus(200);

        // 4. URL signée falsifiée ou sans signature -> rejetée (403)
        $this->get("/api/proprietes/{$propId}/documents/{$docId}/signed-download")->assertStatus(403);
        $this->get($signedUrl . 'tampered')->assertStatus(403);
    }

    /**
     * Sécurité consultation vs gestion :
     * Sur un bien PUBLIÉ, un visiteur (401) et un client non propriétaire (403) ne peuvent
     * JAMAIS ajouter, remplacer ni supprimer de documents via l'API, tandis que le propriétaire
     * et le Super Admin conservent la gestion complète.
     */
    public function test_visitor_and_non_owner_client_cannot_add_replace_or_delete_documents_on_published_property(): void
    {
        $res = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson('/api/proprietes', $this->baseParcellePayload([
                'titre_foncier' => UploadedFile::fake()->create('tf_publie.pdf', 150, 'application/pdf'),
            ]));
        $res->assertStatus(201);
        $propId = $res->json('data.propriete.id');
        $docId = $res->json('data.propriete.documents.0.id');

        // 1. Visiteur non authentifié : consultation fiche (200), mais ajout/remplacement/suppression refusés (401)
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/proprietes/{$propId}")->assertStatus(200);

        $this->postJson("/api/proprietes/{$propId}/documents", [
            'document_type' => 'convention_vente',
            'file' => UploadedFile::fake()->create('guest.pdf', 100, 'application/pdf'),
        ])->assertStatus(401);

        $this->putJson("/api/proprietes/{$propId}/documents/{$docId}", [
            'file' => UploadedFile::fake()->create('guest_replace.pdf', 100, 'application/pdf'),
        ])->assertStatus(401);

        $this->deleteJson("/api/proprietes/{$propId}/documents/{$docId}")
            ->assertStatus(401);

        // 2. Client tiers authentifié : peut consulter le bien publié (200) mais NE PEUT PAS modifier ses documents (403)
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->otherUser, 'sanctum')
            ->getJson("/api/proprietes/{$propId}")
            ->assertStatus(200);

        $this->actingAs($this->otherUser, 'sanctum')
            ->postJson("/api/proprietes/{$propId}/documents", [
                'document_type' => 'convention_vente',
                'file' => UploadedFile::fake()->create('intruder.pdf', 100, 'application/pdf'),
            ])->assertStatus(403);

        $this->actingAs($this->otherUser, 'sanctum')
            ->putJson("/api/proprietes/{$propId}/documents/{$docId}", [
                'file' => UploadedFile::fake()->create('intruder_replace.pdf', 100, 'application/pdf'),
            ])->assertStatus(403);

        $this->actingAs($this->otherUser, 'sanctum')
            ->deleteJson("/api/proprietes/{$propId}/documents/{$docId}")
            ->assertStatus(403);

        // 3. Super Admin / auteur autorisé peut toujours ajouter, remplacer et supprimer
        $this->app['auth']->forgetGuards();
        $added = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/proprietes/{$propId}/documents", [
                'document_type' => 'convention_vente',
                'file' => UploadedFile::fake()->create('admin_add.pdf', 100, 'application/pdf'),
            ]);
        $added->assertStatus(201);
        $addedId = $added->json('data.added.0.id');

        $this->actingAs($this->superAdmin, 'sanctum')
            ->deleteJson("/api/proprietes/{$propId}/documents/{$addedId}")
            ->assertStatus(200);
    }
}
