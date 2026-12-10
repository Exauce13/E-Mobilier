<?php

namespace Tests\Feature;

use App\Models\Proprietes;
use App\Models\Proprietes_document;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentAccessSecurityTest extends TestCase
{
    use DatabaseTransactions;

    protected User $superAdmin;
    protected User $author;
    protected User $otherClient;
    protected Zone $zone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->zone = Zone::firstOrCreate(['code' => 'LIT-DOC-SEC'], [
            'nom' => 'Littoral - Sécurité Docs',
            'departement' => 'Littoral',
            'commune' => 'Cotonou',
            'is_active' => true,
        ]);

        $this->superAdmin = User::firstOrCreate(
            ['email' => 'justin.magnide@e-mobilier.bj'],
            [
                'name' => 'MAGNIDE',
                'prenom' => 'Justin',
                'telephone' => '+22997000001',
                'password' => bcrypt('Secret123!'),
                'statut' => 'actif',
                'is_verifed' => true,
            ]
        );
        $this->superAdmin->syncRoles(['Super Admin Principal', 'Admin']);

        $this->author = User::firstOrCreate(
            ['email' => 'author.docsec@e-mobilier.bj'],
            [
                'name' => 'HOUNGBEDJI',
                'prenom' => 'Paul',
                'telephone' => '+22997000333',
                'password' => bcrypt('Secret123!'),
                'statut' => 'actif',
                'is_verifed' => true,
            ]
        );
        $this->author->syncRoles(['Client']);

        $this->otherClient = User::firstOrCreate(
            ['email' => 'visitor.docsec@e-mobilier.bj'],
            [
                'name' => 'KOUASSI',
                'prenom' => 'Jean',
                'telephone' => '+22997000444',
                'password' => bcrypt('Secret123!'),
                'statut' => 'actif',
                'is_verifed' => true,
            ]
        );
        $this->otherClient->syncRoles(['Client']);
    }

    public function test_public_and_third_party_users_cannot_access_or_download_private_documents(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('proprietes/documents/secret_titre.pdf', '%PDF-1.4 secret content');

        $propriete = Proprietes::create([
            'user_id' => $this->author->id,
            'author_role' => 'Client',
            'zone_id' => $this->zone->id,
            'type' => 'parcelle',
            'transaction_type' => 'vente',
            'commune' => 'Cotonou',
            'arrondissement' => '12A',
            'quartier' => 'Fidjrossè',
            'accessibilite' => 'bitume',
            'eau_courant' => 'oui',
            'surface' => 500,
            'nombres_chambres' => 0,
            'avance_mois' => 0,
            'prix' => 25000000,
            'status' => 'published',
            'published_at' => now(),
        ]);

        $doc = Proprietes_document::create([
            'propriete_id' => $propriete->id,
            'document_type' => 'titre_foncier',
            'file_path' => 'proprietes/documents/secret_titre.pdf',
            'storage_disk' => 'local',
            'original_name' => 'confidentiel_proprietaire.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 12345,
            'uploaded_by' => $this->author->id,
        ]);

        // 1 & 7. Un client tiers consulte la fiche publiée : uniquement type + "Fourni", aucune URL/chemin privé
        $detailRes = $this->actingAs($this->otherClient, 'sanctum')
            ->getJson("/api/proprietes/{$propriete->id}")
            ->assertStatus(200);

        $docs = $detailRes->json('data.documents');
        $this->assertCount(1, $docs);
        $this->assertEquals('titre_foncier', $docs[0]['document_type']);
        $this->assertEquals('Fourni', $docs[0]['status']);
        $this->assertTrue($docs[0]['is_provided']);
        $this->assertArrayNotHasKey('file_path', $docs[0]);
        $this->assertArrayNotHasKey('download_url', $docs[0]);
        $this->assertArrayNotHasKey('document_url', $docs[0]);
        $this->assertArrayNotHasKey('original_name', $docs[0]);

        // 2, 3 & 4. Un utilisateur tiers ne peut pas lister, télécharger ni obtenir de lien signé (403)
        $this->actingAs($this->otherClient, 'sanctum')
            ->getJson("/api/proprietes/{$propriete->id}/documents")
            ->assertStatus(403);

        $this->actingAs($this->otherClient, 'sanctum')
            ->get("/api/proprietes/{$propriete->id}/documents/{$doc->id}/download")
            ->assertStatus(403);

        $this->actingAs($this->otherClient, 'sanctum')
            ->postJson("/api/proprietes/{$propriete->id}/documents/{$doc->id}/signed-url")
            ->assertStatus(403);

        // Visiteur non connecté bloqué également
        $this->get("/api/proprietes/{$propriete->id}/documents/{$doc->id}/download")
            ->assertStatus(403);

        // 5. L'auteur conserve l'accès complet à ses propres documents
        $this->actingAs($this->author, 'sanctum')
            ->getJson("/api/proprietes/{$propriete->id}/documents")
            ->assertStatus(200);

        $this->actingAs($this->author, 'sanctum')
            ->get("/api/proprietes/{$propriete->id}/documents/{$doc->id}/download")
            ->assertStatus(200);

        // 6. Le Super Admin conserve l'accès complet pour la modération
        $this->actingAs($this->superAdmin, 'sanctum')
            ->get("/api/proprietes/{$propriete->id}/documents/{$doc->id}/download")
            ->assertStatus(200);

        $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson("/api/admin/proprietes/{$propriete->id}/documents")
            ->assertStatus(200);
    }
}
