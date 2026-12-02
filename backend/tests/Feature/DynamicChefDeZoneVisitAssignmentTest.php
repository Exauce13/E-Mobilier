<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DocumentLegal;
use App\Models\NotificationInterne;
use App\Models\Proprietes;
use App\Models\SignatureLegale;
use App\Models\User;
use App\Models\Visite_client;
use App\Models\Zone;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DynamicChefDeZoneVisitAssignmentTest extends TestCase
{
    use DatabaseTransactions;

    protected User $superAdmin;
    protected User $chefZoneA1;
    protected User $chefZoneA2;
    protected User $chefZoneB1;
    protected User $agentMobilierZoneA;
    protected User $clientOwner;
    protected User $clientRequester;
    protected Zone $zoneA;
    protected Zone $zoneB;
    protected Zone $zoneEmpty;
    protected Proprietes $property;
    protected Visite_client $visite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $suffix = (string) random_int(100000, 999999);

        $this->zoneA = Zone::create([
            'code' => "ZON-TEST-A-{$suffix}",
            'nom' => "Porto-Novo Test {$suffix}",
            'departement' => 'Ouémé',
            'commune' => 'Porto-Novo',
            'arrondissements' => ['Attakè'],
            'is_active' => true,
        ]);

        $this->zoneB = Zone::create([
            'code' => "ZON-TEST-B-{$suffix}",
            'nom' => "Cotonou Test {$suffix}",
            'departement' => 'Littoral',
            'commune' => 'Cotonou',
            'arrondissements' => ['Haie Vive'],
            'is_active' => true,
        ]);

        $this->zoneEmpty = Zone::create([
            'code' => "ZON-TEST-E-{$suffix}",
            'nom' => "Zone Sans Chef {$suffix}",
            'departement' => 'Borgou',
            'commune' => 'Parakou',
            'arrondissements' => ['Ladji-Farani'],
            'is_active' => true,
        ]);

        $this->superAdmin = User::create([
            'name' => 'MAGNIDE',
            'prenom' => 'SuperTest',
            'telephone' => '2290196' . $suffix . '0',
            'email' => "sa-dyn-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->superAdmin->assignRole('Super Admin Principal');

        $this->chefZoneA1 = User::create([
            'name' => 'HOUNGBEDJI',
            'prenom' => 'ChefA1',
            'telephone' => '2290196' . $suffix . '1',
            'email' => "chef-a1-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'zone_id' => $this->zoneA->id,
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->chefZoneA1->assignRole('Responsable de zone');

        $this->chefZoneA2 = User::create([
            'name' => 'KOUDJO',
            'prenom' => 'ChefA2',
            'telephone' => '2290196' . $suffix . '2',
            'email' => "chef-a2-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'zone_id' => $this->zoneA->id,
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->chefZoneA2->assignRole('Responsable de zone');

        $this->chefZoneB1 = User::create([
            'name' => 'DOSSOU',
            'prenom' => 'ChefB1',
            'telephone' => '2290196' . $suffix . '3',
            'email' => "chef-b1-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'zone_id' => $this->zoneB->id,
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->chefZoneB1->assignRole('Responsable de zone');

        $this->agentMobilierZoneA = User::create([
            'name' => 'AGBO',
            'prenom' => 'AgentA',
            'telephone' => '2290196' . $suffix . '4',
            'email' => "agent-a-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'zone_id' => $this->zoneA->id,
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->agentMobilierZoneA->assignRole('Agent mobilier');

        $this->clientOwner = User::create([
            'name' => 'Owner',
            'prenom' => 'Test',
            'telephone' => '2290196' . $suffix . '5',
            'email' => "owner-dyn-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->clientOwner->assignRole('Client');

        $this->clientRequester = User::create([
            'name' => 'Client',
            'prenom' => 'Demandeur',
            'telephone' => '2290196' . $suffix . '6',
            'email' => "req-dyn-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->clientRequester->assignRole('Client');

        // Signer la charte pour les Chefs de zone afin qu'ils puissent accéder à leur espace /admin/*
        $charte = DocumentLegal::where('type', 'charte_non_contournement')->where('is_active', true)->first();
        if ($charte) {
            foreach ([$this->chefZoneA1, $this->chefZoneA2, $this->chefZoneB1] as $cz) {
                SignatureLegale::firstOrCreate(
                    ['user_id' => $cz->id, 'document_legal_id' => $charte->id],
                    [
                        'hash_document' => $charte->hash_contenu,
                        'ip_address' => '127.0.0.1',
                        'user_agent' => 'PHPUnit',
                        'signed_at' => now(),
                    ]
                );
            }
        }

        $this->property = Proprietes::create([
            'user_id' => $this->clientOwner->id,
            'type' => 'maison',
            'transaction_type' => 'location',
            'commune' => 'Parakou',
            'arrondissement' => '2',
            'quartier' => 'Ladji-Farani',
            'accessibilite' => 'Voie bitumée',
            'eau_courant' => 'SBEE + SONEB',
            'description' => 'Maison test affectation dynamique',
            'surface' => 200,
            'nombres_chambres' => 3,
            'prix' => 15000,
            'avance_mois' => 3,
            'rental_period' => 'mois',
            'status' => 'published',
        ]);

        $this->visite = Visite_client::create([
            'client_id' => $this->clientRequester->id,
            'property_id' => $this->property->id,
            'scheduled_date' => now()->addDays(2)->setTime(11, 0),
            'status' => 'pending',
            'is_fee_paid' => false,
        ]);
    }

    public function test_1_and_2_selecting_zones_returns_only_their_attached_chefs_de_zone_and_handles_empty_zone(): void
    {
        // Zone A : uniquement ChefA1 et ChefA2 (jamais ChefB1, jamais Agent mobilier)
        $resA = $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson("/api/admin/zones/{$this->zoneA->id}/chefs-de-zone");

        $resA->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('count', 2);

        $idsA = collect($resA->json('data'))->pluck('id')->all();
        $this->assertContains($this->chefZoneA1->id, $idsA);
        $this->assertContains($this->chefZoneA2->id, $idsA);
        $this->assertNotContains($this->chefZoneB1->id, $idsA);
        $this->assertNotContains($this->agentMobilierZoneA->id, $idsA);

        // Changement vers Zone B : uniquement ChefB1
        $resB = $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson("/api/admin/zones/{$this->zoneB->id}/chefs-de-zone");

        $resB->assertStatus(200)
            ->assertJsonPath('count', 1);
        $this->assertSame([$this->chefZoneB1->id], collect($resB->json('data'))->pluck('id')->all());

        // Zone sans Chef de zone : liste vide + message explicite
        $resEmpty = $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson("/api/admin/zones/{$this->zoneEmpty->id}/chefs-de-zone");

        $resEmpty->assertStatus(200)
            ->assertJsonPath('count', 0)
            ->assertJsonPath(
                'message',
                "Aucun Chef de zone n'est actuellement affecté à cette zone. Veuillez choisir une autre zone ou affecter d'abord un Chef de zone."
            );
    }

    public function test_3_to_7_assignment_updates_visit_shows_in_chef_workspace_and_sends_structured_notification_with_link(): void
    {
        $assign = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/assigner-zone", [
                'zone_id' => $this->zoneA->id,
                'chef_zone_id' => $this->chefZoneA1->id,
                'target_agent_id' => $this->agentMobilierZoneA->id,
            ]);

        $assign->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('notification_sent', true)
            ->assertJsonPath('data.zone_id', $this->zoneA->id)
            ->assertJsonPath('data.chef_zone_id', $this->chefZoneA1->id)
            ->assertJsonPath('data.target_agent_id', $this->agentMobilierZoneA->id)
            ->assertJsonPath('data.assigned_by_id', $this->superAdmin->id);

        $this->visite->refresh();
        $this->assertNotNull($this->visite->assigned_at);

        // Test 4 : La demande apparaît dans l'espace de ChefA1
        $listA1 = $this->actingAs($this->chefZoneA1, 'sanctum')->getJson('/api/admin/visites');
        $listA1->assertStatus(200);
        $idsA1 = collect($listA1->json('data.data'))->pluck('id')->all();
        $this->assertContains($this->visite->id, $idsA1);

        // Cloisonnement strict : ChefA2 (pourtant dans la même Zone A) ne voit PAS la demande attribuée à ChefA1
        $listA2 = $this->actingAs($this->chefZoneA2, 'sanctum')->getJson('/api/admin/visites');
        $listA2->assertStatus(200);
        $idsA2 = collect($listA2->json('data.data'))->pluck('id')->all();
        $this->assertNotContains($this->visite->id, $idsA2);

        $this->actingAs($this->chefZoneA2, 'sanctum')
            ->getJson("/api/admin/visites/{$this->visite->id}")
            ->assertStatus(403);

        // Tests 5, 6 & 7 : Notification enregistrée, non lue, complète et avec lien direct
        $reference = 'VIS-' . str_pad((string) $this->visite->id, 5, '0', STR_PAD_LEFT);
        $notif = NotificationInterne::where('user_id', $this->chefZoneA1->id)
            ->where('type', 'visite_assignee_chef_zone')
            ->latest('id')
            ->first();

        $this->assertNotNull($notif);
        $this->assertFalse($notif->lu);
        $this->assertSame('Nouvelle demande de visite physique à prendre en charge', $notif->titre);
        $this->assertStringContainsString($this->chefZoneA1->full_name, $notif->message);
        $this->assertStringContainsString($reference, $notif->message);
        $this->assertStringContainsString('Maison en location', $notif->message);
        $this->assertStringContainsString('Ladji-Farani, Parakou', $notif->message);
        $this->assertStringContainsString($this->zoneA->nom, $notif->message);
        $this->assertSame($this->visite->id, $notif->data['visite_id'] ?? null);
        $this->assertSame($reference, $notif->data['reference_visite'] ?? null);
        $this->assertSame('Consulter la demande', $notif->data['action_label'] ?? null);
        $this->assertSame("/admin?tab=visites&visiteId={$this->visite->id}", $notif->data['action_url'] ?? null);

        // Le lien cible ouvre bien la demande pour ChefA1 via l'API de consultation unitaire
        $this->actingAs($this->chefZoneA1, 'sanctum')
            ->getJson("/api/admin/visites/{$this->visite->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->visite->id);

        // Re-soumission identique : aucune notification en double n'est envoyée
        $repeat = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/assigner-zone", [
                'zone_id' => $this->zoneA->id,
                'chef_zone_id' => $this->chefZoneA1->id,
                'target_agent_id' => $this->agentMobilierZoneA->id,
            ]);

        $repeat->assertStatus(200)
            ->assertJsonPath('notification_sent', false);

        $this->assertSame(
            1,
            NotificationInterne::where('user_id', $this->chefZoneA1->id)
                ->where('type', 'visite_assignee_chef_zone')
                ->count()
        );
    }

    public function test_8_cannot_assign_chef_de_zone_from_another_zone(): void
    {
        $res = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/assigner-zone", [
                'zone_id' => $this->zoneA->id,
                'chef_zone_id' => $this->chefZoneB1->id,
            ]);

        $res->assertStatus(422)
            ->assertJsonPath('code', 'CHEF_DE_ZONE_WRONG_ZONE');

        $this->assertNull($this->visite->fresh()->chef_zone_id);
        $this->assertSame(
            0,
            NotificationInterne::where('user_id', $this->chefZoneB1->id)
                ->where('type', 'visite_assignee_chef_zone')
                ->count()
        );
    }

    public function test_9_cannot_select_agent_mobilier_or_client_as_chef_de_zone(): void
    {
        $resAgent = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/assigner-zone", [
                'zone_id' => $this->zoneA->id,
                'chef_zone_id' => $this->agentMobilierZoneA->id,
            ]);

        $resAgent->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_CHEF_DE_ZONE_ROLE');

        $resClient = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/assigner-zone", [
                'zone_id' => $this->zoneA->id,
                'chef_zone_id' => $this->clientRequester->id,
            ]);

        $resClient->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_CHEF_DE_ZONE_ROLE');

        $this->assertNull($this->visite->fresh()->chef_zone_id);
    }

    public function test_10_unauthorized_users_cannot_assign_visit_via_api(): void
    {
        // Un Chef de zone ne peut pas s'attribuer arbitrairement une demande
        $this->actingAs($this->chefZoneA1, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/assigner-zone", [
                'zone_id' => $this->zoneA->id,
                'chef_zone_id' => $this->chefZoneA1->id,
            ])
            ->assertStatus(403);

        // Un Agent mobilier ne peut pas affecter
        $this->actingAs($this->agentMobilierZoneA, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/assigner-zone", [
                'zone_id' => $this->zoneA->id,
                'chef_zone_id' => $this->chefZoneA1->id,
            ])
            ->assertStatus(403);

        // Un Client ne peut pas affecter
        $this->actingAs($this->clientRequester, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/assigner-zone", [
                'zone_id' => $this->zoneA->id,
                'chef_zone_id' => $this->chefZoneA1->id,
            ])
            ->assertStatus(403);
    }

    public function test_11_reassignment_notifies_new_chef_removes_from_old_chef_and_logs_history(): void
    {
        // Affectation initiale à ChefA1 (Zone A)
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/assigner-zone", [
                'zone_id' => $this->zoneA->id,
                'chef_zone_id' => $this->chefZoneA1->id,
            ])
            ->assertStatus(200);

        // Réaffectation vers ChefB1 (Zone B)
        $reassign = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/assigner-zone", [
                'zone_id' => $this->zoneB->id,
                'chef_zone_id' => $this->chefZoneB1->id,
            ]);

        $reassign->assertStatus(200)
            ->assertJsonPath('notification_sent', true)
            ->assertJsonPath('data.zone_id', $this->zoneB->id)
            ->assertJsonPath('data.chef_zone_id', $this->chefZoneB1->id);

        // Nouveau ChefB1 voit la demande et a reçu une notification non lue
        $idsB1 = collect(
            $this->actingAs($this->chefZoneB1, 'sanctum')->getJson('/api/admin/visites')->json('data.data')
        )->pluck('id')->all();
        $this->assertContains($this->visite->id, $idsB1);

        $notifB1 = NotificationInterne::where('user_id', $this->chefZoneB1->id)
            ->where('type', 'visite_assignee_chef_zone')
            ->latest('id')
            ->first();
        $this->assertNotNull($notifB1);
        $this->assertFalse($notifB1->lu);
        $this->assertTrue((bool) ($notifB1->data['is_reassignment'] ?? false));

        // Ancien ChefA1 n'a PLUS la demande dans ses affectations actives et ne peut plus l'ouvrir
        $idsA1 = collect(
            $this->actingAs($this->chefZoneA1, 'sanctum')->getJson('/api/admin/visites')->json('data.data')
        )->pluck('id')->all();
        $this->assertNotContains($this->visite->id, $idsA1);

        $this->actingAs($this->chefZoneA1, 'sanctum')
            ->getJson("/api/admin/visites/{$this->visite->id}")
            ->assertStatus(403);

        // Traçabilité administrative conservée dans audit_logs
        $auditReassign = AuditLog::where('target_type', Visite_client::class)
            ->where('target_id', $this->visite->id)
            ->where('action', 'reaffectation_chef_zone_visite')
            ->first();
        $this->assertNotNull($auditReassign);
        $this->assertSame($this->chefZoneA1->id, $auditReassign->details['ancien_chef_zone_id'] ?? null);
        $this->assertSame($this->chefZoneB1->id, $auditReassign->details['chef_zone_id'] ?? null);
    }

    public function test_12_existing_visit_operations_continue_to_work_for_assigned_chef(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/assigner-zone", [
                'zone_id' => $this->zoneA->id,
                'chef_zone_id' => $this->chefZoneA1->id,
            ])
            ->assertStatus(200);

        // ChefA1 peut planifier & confirmer la visite
        $this->actingAs($this->chefZoneA1, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/planifier", [
                'scheduled_date' => now()->addDays(3)->format('Y-m-d H:i:s'),
                'instructions_itineraire' => 'Rendez-vous au carrefour principal.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('visite.status', 'confirmed');

        // ChefA2 ne peut PAS saisir le compte-rendu sur la visite de ChefA1
        $this->actingAs($this->chefZoneA2, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/compte-rendu", [
                'compte_rendu' => 'Tentative non autorisée par un autre chef de zone.',
            ])
            ->assertStatus(403);

        // ChefA1 saisit le compte-rendu terrain -> statut completed
        $this->actingAs($this->chefZoneA1, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/compte-rendu", [
                'compte_rendu' => 'Visite effectuée avec le client, bien conforme et apprécié.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('visite.status', 'completed');

        // ChefA1 clôture la visite
        $this->actingAs($this->chefZoneA1, 'sanctum')
            ->postJson("/api/admin/visites/{$this->visite->id}/cloturer", [
                'issue' => 'succes_offre',
                'motif' => 'Client intéressé pour signer.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('visite.issue_cloture', 'succes_offre');
    }
}
