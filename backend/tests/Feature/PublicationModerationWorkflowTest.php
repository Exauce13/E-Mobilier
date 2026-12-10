<?php

namespace Tests\Feature;

use App\Models\NotificationInterne;
use App\Models\PropertyModerationHistory;
use App\Models\Proprietes;
use App\Models\Proprietes_document;
use App\Models\Proprietes_media;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicationModerationWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected User $superAdmin;
    protected User $authorClient;
    protected User $otherClient;
    protected Zone $zone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->zone = Zone::firstOrCreate(['code' => 'LIT-MOD-TEST'], [
            'nom' => 'Littoral - Test Modération',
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

        $this->authorClient = User::firstOrCreate(
            ['email' => 'author.moderation@e-mobilier.bj'],
            [
                'name' => 'DOSSOU',
                'prenom' => 'Koffi',
                'telephone' => '+22997000111',
                'password' => bcrypt('Secret123!'),
                'statut' => 'actif',
                'is_verifed' => true,
            ]
        );
        $this->authorClient->syncRoles(['Client']);

        $this->otherClient = User::firstOrCreate(
            ['email' => 'other.moderation@e-mobilier.bj'],
            [
                'name' => 'AGBO',
                'prenom' => 'Marc',
                'telephone' => '+22997000222',
                'password' => bcrypt('Secret123!'),
                'statut' => 'actif',
                'is_verifed' => true,
            ]
        );
        $this->otherClient->syncRoles(['Client']);
    }

    protected function createPendingProperty(User $owner): Proprietes
    {
        return Proprietes::create([
            'user_id' => $owner->id,
            'author_role' => $owner->primaryRoleName(),
            'zone_id' => $this->zone->id,
            'type' => 'maison',
            'transaction_type' => 'vente',
            'commune' => 'Cotonou',
            'arrondissement' => '12',
            'quartier' => 'Fidjrossè',
            'location_details' => 'Près de la plage',
            'accessibilite' => 'bitume',
            'eau_courant' => 'oui',
            'surface' => 350,
            'nombres_chambres' => 4,
            'avance_mois' => 0,
            'prix' => 45000000,
            'is_negotiable' => true,
            'description' => 'Belle villa à Fidjrossè',
            'status' => 'pending',
        ]);
    }

    public function test_super_admin_cannot_reject_without_valid_motif(): void
    {
        $propriete = $this->createPendingProperty($this->authorClient);

        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/proprietes/{$propriete->id}/rejeter", ['motif' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['motif']);

        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/proprietes/{$propriete->id}/rejeter", ['motif' => 'Non'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['motif']);

        $this->assertEquals('pending', $propriete->fresh()->status);
    }

    public function test_complete_rejection_notification_history_and_resubmission_workflow(): void
    {
        $propriete = $this->createPendingProperty($this->authorClient);
        $motif = 'Les photos fournies sont floues et le titre foncier est manquant.';

        // 1. Super Admin rejette avec un motif valide
        $rejectRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/proprietes/{$propriete->id}/rejeter", ['motif' => $motif]);

        $rejectRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('propriete.status', 'rejected')
            ->assertJsonPath('propriete.motif_rejet', $motif)
            ->assertJsonPath('propriete.rejected_by', $this->superAdmin->id);

        $propriete->refresh();
        $this->assertNotNull($propriete->rejected_at);

        // 2. Notification persistante créée exclusivement pour l'auteur
        $notif = NotificationInterne::where('user_id', $this->authorClient->id)
            ->where('type', 'publication_rejetee')
            ->latest('id')
            ->first();

        $this->assertNotNull($notif);
        $this->assertEquals('Publication rejetée', $notif->titre);
        $this->assertStringContainsString("n'a pas été approuvée par notre équipe de modération", $notif->message);
        $this->assertFalse($notif->lu);
        $this->assertEquals($propriete->id, $notif->data['property_id']);
        $this->assertEquals($motif, $notif->data['motif_rejet']);
        $this->assertEquals("/my-properties?section=rejected&propertyId={$propriete->id}", $notif->data['action_url']);

        // L'autre utilisateur ne reçoit pas la notification
        $this->assertEquals(
            0,
            NotificationInterne::where('user_id', $this->otherClient->id)
                ->where('type', 'publication_rejetee')
                ->count()
        );

        // 3 & 4. L'auteur retrouve la notification non lue après reconnexion et peut la marquer lue
        $this->actingAs($this->authorClient, 'sanctum')
            ->getJson('/api/notifications')
            ->assertStatus(200)
            ->assertJsonPath('statistiques.non_lues', 1);

        $this->actingAs($this->authorClient, 'sanctum')
            ->postJson("/api/notifications/{$notif->id}/lire")
            ->assertStatus(200)
            ->assertJsonPath('statistiques.non_lues', 0);

        // 5. L'auteur consulte le motif exact du rejet et l'historique
        $this->actingAs($this->authorClient, 'sanctum')
            ->getJson("/api/proprietes/{$propriete->id}/moderation-historique")
            ->assertStatus(200)
            ->assertJsonPath('data.propriete.status', 'rejected')
            ->assertJsonPath('data.propriete.motif_rejet', $motif)
            ->assertJsonCount(1, 'data.histories')
            ->assertJsonPath('data.histories.0.action', 'rejected');

        // 6. Un autre utilisateur ne peut pas accéder au motif ni à la fiche rejetée
        $this->actingAs($this->otherClient, 'sanctum')
            ->getJson("/api/proprietes/{$propriete->id}/moderation-historique")
            ->assertStatus(403);

        $this->actingAs($this->otherClient, 'sanctum')
            ->getJson("/api/proprietes/{$propriete->id}")
            ->assertStatus(403);

        // 11. Aucune publication rejetée n'est visible publiquement
        $feedRes = $this->getJson('/api/proprietes')->assertStatus(200);
        $feedIds = collect($feedRes->json('data.data') ?? $feedRes->json('data') ?? [])->pluck('id')->all();
        $this->assertNotContains($propriete->id, $feedIds);

        // 8. L'auteur modifie sa publication rejetée (tentative de forcer published ignorée -> repasse en pending)
        $updateRes = $this->actingAs($this->authorClient, 'sanctum')
            ->putJson("/api/proprietes/{$propriete->id}", [
                'description' => 'Belle villa à Fidjrossè avec photos HD et titre foncier ajouté.',
                'status' => 'published',
            ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('data.status', 'pending');

        $propriete->refresh();
        $this->assertEquals('pending', $propriete->status);
        $this->assertNotNull($propriete->resubmitted_at);

        // 9. Le Super Admin reçoit une notification de nouvelle soumission
        $superAdminNotif = NotificationInterne::where('user_id', $this->superAdmin->id)
            ->where('type', 'supervision_nouvelle_publication')
            ->latest('id')
            ->first();

        $this->assertNotNull($superAdminNotif);
        $this->assertEquals('Publication corrigée et soumise à nouveau', $superAdminNotif->titre);
        $this->assertTrue((bool) ($superAdminNotif->data['is_resubmission'] ?? false));

        // 10. Super Admin approuve ensuite -> l'historique conserve rejet + resoumission + approbation
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/proprietes/{$propriete->id}/valider")
            ->assertStatus(200)
            ->assertJsonPath('propriete.status', 'published');

        $histories = PropertyModerationHistory::where('propriete_id', $propriete->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(3, $histories);
        $this->assertEquals(['rejected', 'resubmitted', 'approved'], $histories->pluck('action')->all());
        $this->assertEquals($motif, $histories[0]->motif);

        // Même une fois publiée, un autre utilisateur ne voit jamais motif_rejet ni moderation_histories
        $otherView = $this->actingAs($this->otherClient, 'sanctum')
            ->getJson("/api/proprietes/{$propriete->id}")
            ->assertStatus(200);
        $this->assertArrayNotHasKey('motif_rejet', $otherView->json('data'));
        $this->assertArrayNotHasKey('moderation_histories', $otherView->json('data'));
    }

    public function test_author_can_update_text_photos_and_documents_and_resubmit(): void
    {
        Storage::fake('public');

        $propriete = $this->createPendingProperty($this->authorClient);
        $oldMedia = Proprietes_media::create([
            'propriete_id' => $propriete->id,
            'media_type' => 'image',
            'media_url' => '/storage/proprietes/media/old_photo.jpg',
        ]);
        $oldDoc = Proprietes_document::create([
            'propriete_id' => $propriete->id,
            'document_type' => 'titre_foncier',
            'file_path' => 'proprietes/documents/old_doc.pdf',
            'storage_disk' => 'public',
            'original_name' => 'old_doc.pdf',
            'uploaded_by' => $this->authorClient->id,
        ]);

        // Rejet par Super Admin
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/proprietes/{$propriete->id}/rejeter", [
                'motif' => 'Merci de remplacer la photo floue et le titre foncier.',
            ])
            ->assertStatus(200);

        // Modification simultanée texte + suppression/ajout photos + suppression/ajout documents
        $res = $this->actingAs($this->authorClient, 'sanctum')
            ->post("/api/proprietes/{$propriete->id}", [
                'arrondissement' => '12A',
                'description' => 'Description corrigée avec nouvelles pièces.',
                'delete_media_ids' => [$oldMedia->id],
                'delete_document_ids' => [$oldDoc->id],
                'photos' => [
                    UploadedFile::fake()->image('new_photo_1.jpg'),
                    UploadedFile::fake()->image('new_photo_2.png'),
                ],
                'documents' => [
                    UploadedFile::fake()->create('new_titre.pdf', 200, 'application/pdf'),
                ],
                'document_types' => ['titre_foncier'],
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.arrondissement', '12A');

        $propriete->refresh();
        $this->assertDatabaseMissing('proprietes_media', ['id' => $oldMedia->id]);
        $this->assertDatabaseMissing('proprietes_documents', ['id' => $oldDoc->id]);
        $this->assertEquals(2, $propriete->media()->count());
        $this->assertEquals(1, $propriete->documents()->count());
    }
}
