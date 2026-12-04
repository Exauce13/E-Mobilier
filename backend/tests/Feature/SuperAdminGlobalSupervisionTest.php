<?php

namespace Tests\Feature;

use App\Events\PropertySubmittedForSupervision;
use App\Models\NotificationInterne;
use App\Models\Proprietes;
use App\Models\User;
use App\Models\Zone;
use App\Services\SuperAdminSupervisionNotificationService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SuperAdminGlobalSupervisionTest extends TestCase
{
    use DatabaseTransactions;

    protected User $superAdminPrincipal;
    protected User $superAdminTech;
    protected User $secretaire;
    protected User $chefDeZone;
    protected User $agent;
    protected User $client;
    protected Zone $zone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Storage::fake('public');
        Config::set('payments.enabled', false);

        $suffix = (string) random_int(100000, 999999);

        $this->zone = Zone::create([
            'code' => "ZON-SUP-{$suffix}",
            'nom' => "Parakou Supervision {$suffix}",
            'departement' => 'Borgou',
            'commune' => 'Parakou',
            'arrondissements' => ['Ladji-Farani'],
            'is_active' => true,
        ]);

        $this->superAdminPrincipal = User::create([
            'name' => 'MAGNIDE',
            'prenom' => 'PrincipalSup',
            'telephone' => '2290195' . $suffix . '0',
            'email' => "sap-sup-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->superAdminPrincipal->assignRole('Super Admin Principal');

        $this->superAdminTech = User::create([
            'name' => 'TECH',
            'prenom' => 'TechSup',
            'telephone' => '2290195' . $suffix . '1',
            'email' => "sat-sup-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->superAdminTech->assignRole('Super Admin Technique');

        $this->secretaire = User::create([
            'name' => 'SECR',
            'prenom' => 'Clarisse',
            'telephone' => '2290195' . $suffix . '2',
            'email' => "sec-sup-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->secretaire->assignRole('Secrétaire');

        $this->chefDeZone = User::create([
            'name' => 'CHEF',
            'prenom' => 'Arnaud',
            'telephone' => '2290195' . $suffix . '3',
            'email' => "cz-sup-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'zone_id' => $this->zone->id,
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->chefDeZone->assignRole('Responsable de zone');

        $this->agent = User::create([
            'name' => 'AGENT',
            'prenom' => 'Jean',
            'telephone' => '2290195' . $suffix . '4',
            'email' => "ag-sup-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->agent->assignRole('Agent mobilier');

        $this->client = User::create([
            'name' => 'DUPONT',
            'prenom' => 'Jean',
            'telephone' => '2290195' . $suffix . '5',
            'email' => "cli-sup-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->client->assignRole('Client');
    }

    protected function publicationPayload(array $overrides = []): array
    {
        return array_merge([
            'type' => 'maison',
            'transaction_type' => 'location',
            'commune' => 'Parakou',
            'arrondissement' => '2',
            'quartier' => 'Ladji-Farani',
            'location_details' => 'Près de la pharmacie centrale',
            'accessibilite' => 'Voie bitumée',
            'eau_courant' => 'SBEE + SONEB',
            'surface' => 180,
            'nombres_chambres' => 3,
            'avance_mois' => 3,
            'rental_period' => 'mensuel',
            'prix' => 15000,
            'description' => 'Maison propre à louer avec cour',
            'photos' => [UploadedFile::fake()->create('facade.jpg', 120, 'image/jpeg')],
        ], $overrides);
    }

    public function test_publications_by_agent_secretaire_and_chef_notify_all_super_admins_stay_pending_and_allow_full_inspection_and_moderation(): void
    {
        // 1. Agent publie un bien
        $agentRes = $this->actingAs($this->agent, 'sanctum')
            ->postJson('/api/proprietes', $this->publicationPayload());
        $agentRes->assertStatus(201)
            ->assertJsonPath('data.propriete.status', 'pending'); // Non validé automatiquement !
        $agentPropId = (int) $agentRes->json('data.propriete.id');

        // 2. Secrétaire publie un bien
        $secRes = $this->actingAs($this->secretaire, 'sanctum')
            ->postJson('/api/proprietes', $this->publicationPayload(['quartier' => 'Zongo']));
        $secRes->assertStatus(201)
            ->assertJsonPath('data.propriete.status', 'pending');
        $secPropId = (int) $secRes->json('data.propriete.id');

        // 3. Chef de zone publie un bien
        $chefRes = $this->actingAs($this->chefDeZone, 'sanctum')
            ->postJson('/api/proprietes', $this->publicationPayload(['quartier' => 'Banikanni']));
        $chefRes->assertStatus(201)
            ->assertJsonPath('data.propriete.status', 'pending');
        $chefPropId = (int) $chefRes->json('data.propriete.id');

        // Vérifier que TOUS les Super Administrateurs (Principal + Tech) ont reçu les 3 notifications
        // et que Secrétaire / Chef de zone / Agent n'ont PAS reçu ces notifications de supervision
        foreach ([$this->superAdminPrincipal, $this->superAdminTech] as $sa) {
            $notifs = NotificationInterne::where('user_id', $sa->id)
                ->where('type', SuperAdminSupervisionNotificationService::TYPE_PUBLICATION)
                ->get();
            $entityIds = $notifs->pluck('data.entity_id')->all();
            $this->assertContains($agentPropId, $entityIds);
            $this->assertContains($secPropId, $entityIds);
            $this->assertContains($chefPropId, $entityIds);
        }

        foreach ([$this->secretaire, $this->chefDeZone, $this->agent, $this->client] as $nonSa) {
            $this->assertSame(
                0,
                NotificationInterne::where('user_id', $nonSa->id)
                    ->where('type', SuperAdminSupervisionNotificationService::TYPE_PUBLICATION)
                    ->count()
            );
        }

        // 4 & 5. Le Super Admin consulte l'intégralité du bien + profil complet de l'auteur AVANT validation
        $inspect = $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->getJson("/api/super-admin/supervision/publications/{$agentPropId}");

        $inspect->assertStatus(200)
            ->assertJsonPath('data.publication.id', $agentPropId)
            ->assertJsonPath('data.publication.status', 'pending')
            ->assertJsonPath('data.publication.location_details', 'Près de la pharmacie centrale')
            ->assertJsonPath('data.author.id', $this->agent->id)
            ->assertJsonPath('data.author.telephone', $this->agent->telephone)
            ->assertJsonPath('data.author.email', $this->agent->email)
            ->assertJsonPath('data.author.primary_role', 'Agent mobilier');

        // 6. Actions de validation et de rejet par le Super Admin
        $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->postJson("/api/admin/proprietes/{$agentPropId}/valider")
            ->assertStatus(200);
        $this->assertSame('published', Proprietes::find($agentPropId)?->status);

        $this->actingAs($this->superAdminTech, 'sanctum')
            ->postJson("/api/admin/proprietes/{$secPropId}/rejeter", ['motif' => 'Photos floues à reprendre'])
            ->assertStatus(200);
        $this->assertSame('rejected', Proprietes::find($secPropId)?->status);
    }

    public function test_visit_request_notifies_all_super_admins_and_exposes_full_visit_and_requester_details(): void
    {
        $publishedProp = Proprietes::create([
            'user_id' => $this->agent->id,
            'zone_id' => $this->zone->id,
            'type' => 'maison',
            'transaction_type' => 'location',
            'commune' => 'Parakou',
            'arrondissement' => '2',
            'quartier' => 'Ladji-Farani',
            'accessibilite' => 'Voie bitumée',
            'eau_courant' => 'SBEE + SONEB',
            'description' => 'Maison publiée',
            'surface' => 200,
            'nombres_chambres' => 3,
            'prix' => 15000,
            'avance_mois' => 3,
            'rental_period' => 'mois',
            'status' => 'published',
        ]);

        $visitRes = $this->actingAs($this->client, 'sanctum')->postJson('/api/visites', [
            'property_id' => $publishedProp->id,
            'scheduled_date' => now()->addDays(2)->setTime(11, 0)->format('Y-m-d H:i:s'),
        ]);
        $visitRes->assertStatus(201);
        $visiteId = (int) $visitRes->json('data.visite.id');

        foreach ([$this->superAdminPrincipal, $this->superAdminTech] as $sa) {
            $notif = NotificationInterne::where('user_id', $sa->id)
                ->where('type', SuperAdminSupervisionNotificationService::TYPE_VISITE)
                ->latest('id')
                ->first();
            $this->assertNotNull($notif);
            $this->assertFalse($notif->lu);
            $this->assertSame($visiteId, $notif->data['entity_id'] ?? null);
            $this->assertSame('visites', $notif->data['category'] ?? null);
            $this->assertSame('Consulter la demande', $notif->data['action_label'] ?? null);
        }

        // Consultation complète (visite + bien + profil complet demandeur + historique visites)
        $inspect = $this->actingAs($this->superAdminTech, 'sanctum')
            ->getJson("/api/super-admin/supervision/visites/{$visiteId}");

        $inspect->assertStatus(200)
            ->assertJsonPath('data.visite.id', $visiteId)
            ->assertJsonPath('data.property.id', $publishedProp->id)
            ->assertJsonPath('data.requester.id', $this->client->id)
            ->assertJsonPath('data.requester.telephone', $this->client->telephone)
            ->assertJsonPath('data.requester.email', $this->client->email);

        $this->assertNotEmpty($inspect->json('data.requester_visits_history'));
    }

    public function test_search_request_notifies_all_super_admins_and_exposes_full_criteria_and_requester_profile(): void
    {
        $reqRes = $this->actingAs($this->client, 'sanctum')->postJson('/api/demandes-recherche', [
            'property_type' => 'maison',
            'transaction_type' => 'location',
            'target_commune' => 'Parakou',
            'target_arrondissement' => '2',
            'target_quartier' => 'Ladji-Farani',
            'budget_max' => 50000,
            'criteria_details' => '2 chambres salon sanitaire propre proche route.',
        ]);
        $reqRes->assertStatus(201);
        $demandeId = (int) $reqRes->json('data.id');

        foreach ([$this->superAdminPrincipal, $this->superAdminTech] as $sa) {
            $notif = NotificationInterne::where('user_id', $sa->id)
                ->where('type', SuperAdminSupervisionNotificationService::TYPE_RECHERCHE)
                ->latest('id')
                ->first();
            $this->assertNotNull($notif);
            $this->assertFalse($notif->lu);
            $this->assertSame($demandeId, $notif->data['entity_id'] ?? null);
            $this->assertSame('recherches', $notif->data['category'] ?? null);
            $this->assertStringContainsString('50 000 FCFA', $notif->message);
        }

        $inspect = $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->getJson("/api/super-admin/supervision/demandes/{$demandeId}");

        $inspect->assertStatus(200)
            ->assertJsonPath('data.demande.id', $demandeId)
            ->assertJsonPath('data.demande.target_commune', 'Parakou')
            ->assertJsonPath('data.demande.criteria_details', '2 chambres salon sanitaire propre proche route.')
            ->assertJsonPath('data.requester.id', $this->client->id)
            ->assertJsonPath('data.requester.telephone', $this->client->telephone)
            ->assertJsonPath('data.requester.email', $this->client->email);
    }

    public function test_notifications_lifecycle_unread_counts_read_history_live_since_id_and_anti_duplicate(): void
    {
        $res = $this->actingAs($this->agent, 'sanctum')
            ->postJson('/api/proprietes', $this->publicationPayload());
        $prop = Proprietes::findOrFail((int) $res->json('data.propriete.id'));

        // Anti-doublon : re-déclencher le même événement ne crée PAS de doublon
        PropertySubmittedForSupervision::dispatch($prop);

        $countForSa = NotificationInterne::where('user_id', $this->superAdminPrincipal->id)
            ->where('type', SuperAdminSupervisionNotificationService::TYPE_PUBLICATION)
            ->get()
            ->filter(fn ($n) => ($n->data['event_key'] ?? null) === "pub:{$prop->id}")
            ->count();
        $this->assertSame(1, $countForSa);

        // Récupération (reconnexion / ouverture du dashboard) + compteurs par catégorie
        $feed = $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->getJson('/api/super-admin/supervision/notifications?category=publications');

        $feed->assertStatus(200)
            ->assertJsonPath('success', true);
        $this->assertGreaterThanOrEqual(1, (int) $feed->json('counts.publications_unread'));
        $notifId = (int) $feed->json('data.0.id');
        $latestBefore = (int) $feed->json('latest_id');

        // Marquage comme lue -> conservée dans l'historique (ne disparaît pas)
        $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->postJson("/api/notifications/{$notifId}/lire")
            ->assertStatus(200)
            ->assertJsonPath('data.lu', true);

        $afterRead = $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->getJson('/api/super-admin/supervision/notifications?category=publications');
        $found = collect($afterRead->json('data'))->firstWhere('id', $notifId);
        $this->assertNotNull($found);
        $this->assertTrue((bool) $found['lu']);

        // Réception incrémentale sans rechargement (since_id)
        $this->actingAs($this->client, 'sanctum')->postJson('/api/demandes-recherche', [
            'property_type' => 'chambre',
            'transaction_type' => 'location',
            'target_commune' => 'Parakou',
            'budget_max' => 25000,
        ])->assertStatus(201);

        $incremental = $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->getJson("/api/super-admin/supervision/notifications?since_id={$latestBefore}");
        $incremental->assertStatus(200);
        $this->assertCount(1, $incremental->json('data'));
        $this->assertSame('recherches', $incremental->json('data.0.category'));
    }

    public function test_security_non_super_admins_are_strictly_blocked_from_supervision_endpoints(): void
    {
        $prop = Proprietes::create([
            'user_id' => $this->agent->id,
            'zone_id' => $this->zone->id,
            'type' => 'maison',
            'transaction_type' => 'location',
            'commune' => 'Parakou',
            'arrondissement' => '2',
            'quartier' => 'Ladji-Farani',
            'accessibilite' => 'Voie bitumée',
            'eau_courant' => 'SBEE',
            'surface' => 150,
            'nombres_chambres' => 2,
            'prix' => 20000,
            'avance_mois' => 2,
            'status' => 'pending',
        ]);

        // Client, Agent, Secrétaire, Chef de zone : TOUS refusés (403 SUPER_ADMIN_ONLY)
        foreach ([$this->client, $this->agent, $this->secretaire, $this->chefDeZone] as $unauthorized) {
            $this->actingAs($unauthorized, 'sanctum')
                ->getJson('/api/super-admin/supervision/notifications')
                ->assertStatus(403)
                ->assertJsonPath('code', 'SUPER_ADMIN_ONLY');

            $this->actingAs($unauthorized, 'sanctum')
                ->getJson("/api/super-admin/supervision/publications/{$prop->id}")
                ->assertStatus(403)
                ->assertJsonPath('code', 'SUPER_ADMIN_ONLY');
        }

        // Super Admin Principal et Super Admin Technique : autorisés (200)
        foreach ([$this->superAdminPrincipal, $this->superAdminTech] as $sa) {
            $this->actingAs($sa, 'sanctum')
                ->getJson("/api/super-admin/supervision/publications/{$prop->id}")
                ->assertStatus(200)
                ->assertJsonPath('data.author.telephone', $this->agent->telephone);
        }
    }

    public function test_super_admin_notification_count_increments_and_decrements_accurately_across_events(): void
    {
        // Réinitialise l'état non-lu du Super Admin pour vérifier l'incrémentation exacte (+1 par événement)
        $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->postJson('/api/notifications/tout-lire')
            ->assertStatus(200)
            ->assertJsonPath('statistiques.non_lues', 0);

        $base = $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->getJson('/api/super-admin/supervision/notifications');
        $base->assertStatus(200)
            ->assertJsonPath('counts.total_unread', 0)
            ->assertJsonStructure([
                'counts' => ['total_unread', 'publications_unread', 'visites_unread', 'recherches_unread', 'autres_unread', 'total'],
                'sidebar_badges' => ['moderation', 'visites', 'demasquages', 'equipe', 'finance'],
                'latest_id',
                'latest_unread',
            ]);
        $this->assertStringContainsString('no-store', (string) $base->headers->get('Cache-Control'));

        // +1 : nouvelle publication
        $prop = Proprietes::create([
            'user_id' => $this->agent->id,
            'zone_id' => $this->zone->id,
            'type' => 'maison',
            'transaction_type' => 'location',
            'commune' => 'Parakou',
            'arrondissement' => '2',
            'quartier' => 'Ladji-Farani',
            'accessibilite' => 'Voie bitumée',
            'eau_courant' => 'SBEE',
            'surface' => 120,
            'nombres_chambres' => 2,
            'prix' => 30000,
            'avance_mois' => 2,
            'status' => 'pending',
        ]);
        \App\Events\PropertySubmittedForSupervision::dispatch($prop);

        $after1 = $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->getJson('/api/super-admin/supervision/notifications');
        $after1->assertStatus(200)
            ->assertJsonPath('counts.total_unread', 1)
            ->assertJsonPath('counts.publications_unread', 1);
        $this->assertGreaterThanOrEqual(1, (int) $after1->json('sidebar_badges.moderation'));

        // +1 : nouvelle demande de recherche -> total_unread = 2
        $this->actingAs($this->client, 'sanctum')->postJson('/api/demandes-recherche', [
            'property_type' => 'maison',
            'transaction_type' => 'location',
            'target_commune' => 'Parakou',
            'budget_max' => 45000,
        ])->assertStatus(201);

        $after2 = $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->getJson('/api/super-admin/supervision/notifications');
        $after2->assertStatus(200)
            ->assertJsonPath('counts.total_unread', 2)
            ->assertJsonPath('counts.recherches_unread', 1);
        $this->assertSame('recherches', $after2->json('latest_unread.category'));

        // +1 : sollicitation / formulaire client -> total_unread = 3
        $this->postJson('/api/inquiries', [
            'type' => 'formulaire_client',
            'nom' => 'DOSSOU',
            'prenom' => 'Paul',
            'telephone' => '0197123456',
            'email' => 'paul.dossou@example.com',
            'commune' => 'Cotonou',
            'message' => 'Je recherche une maison 3 chambres.',
        ])->assertStatus(201);

        $after3 = $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->getJson('/api/super-admin/supervision/notifications');
        $after3->assertStatus(200)
            ->assertJsonPath('counts.total_unread', 3)
            ->assertJsonPath('counts.autres_unread', 1);

        // Lecture d'une notification -> décrémente proprement à 2
        $firstId = (int) $after3->json('data.0.id');
        $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->postJson("/api/notifications/{$firstId}/lire")
            ->assertStatus(200)
            ->assertJsonPath('statistiques.non_lues', 2);

        // Tout lire -> retombe à 0
        $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->postJson('/api/notifications/tout-lire')
            ->assertStatus(200)
            ->assertJsonPath('statistiques.non_lues', 0);

        $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->getJson('/api/super-admin/supervision/notifications')
            ->assertStatus(200)
            ->assertJsonPath('counts.total_unread', 0);
    }
}
