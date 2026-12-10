<?php

namespace Tests\Feature;

use App\Jobs\SendVisitReminderJob;
use App\Models\DocumentLegal;
use App\Models\NotificationInterne;
use App\Models\Proprietes;
use App\Models\SignatureLegale;
use App\Models\User;
use App\Models\Visite_client;
use App\Models\VisitReminder;
use App\Models\Zone;
use App\Services\VisitReminderService;
use Carbon\Carbon;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class VisitRemindersTest extends TestCase
{
    use DatabaseTransactions;

    protected User $superAdminPrincipal;
    protected User $superAdminTechnique;
    protected User $chefZoneA;
    protected User $chefZoneB;
    protected User $clientOwner;
    protected User $clientRequester;
    protected Zone $zoneA;
    protected Zone $zoneB;
    protected Proprietes $property;
    protected Visite_client $visite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 10, 0, 0, 'UTC'));

        $suffix = (string) random_int(100000, 999999);

        $this->zoneA = Zone::create([
            'code' => "ZON-REM-A-{$suffix}",
            'nom' => "Cotonou Rappels {$suffix}",
            'departement' => 'Littoral',
            'commune' => 'Cotonou',
            'arrondissements' => ['Haie Vive'],
            'is_active' => true,
        ]);

        $this->zoneB = Zone::create([
            'code' => "ZON-REM-B-{$suffix}",
            'nom' => "Porto-Novo Rappels {$suffix}",
            'departement' => 'Ouémé',
            'commune' => 'Porto-Novo',
            'arrondissements' => ['Attakè'],
            'is_active' => true,
        ]);

        // Désactiver d'éventuels autres super admins existants dans la transaction de test pour isoler les assertions
        User::whereHas('roles', fn ($q) => $q->whereIn('name', ['Super Admin Principal', 'Super Admin Technique']))
            ->update(['statut' => 'inactif']);

        $this->superAdminPrincipal = $this->createUserWithRole('Super Admin Principal', "sap-{$suffix}@test.bj", null, 'Justin', 'MAGNIDE');
        $this->superAdminTechnique = $this->createUserWithRole('Super Admin Technique', "sat-{$suffix}@test.bj", null, 'Tech', 'ADMIN');
        $this->chefZoneA = $this->createUserWithRole('Responsable de zone', "chef-a-{$suffix}@test.bj", $this->zoneA->id, 'Arnaud', 'KOUDJO');
        $this->chefZoneB = $this->createUserWithRole('Responsable de zone', "chef-b-{$suffix}@test.bj", $this->zoneA->id, 'Moussa', 'BELLO');
        $this->clientOwner = $this->createUserWithRole('Client', "owner-{$suffix}@test.bj", null, 'Prop', 'CLIENT');
        $this->clientRequester = $this->createUserWithRole('Client', "req-{$suffix}@test.bj", null, 'Jean', 'VISITEUR');

        $this->signCharte($this->superAdminPrincipal);
        $this->signCharte($this->chefZoneA);

        $this->property = Proprietes::create([
            'user_id' => $this->clientOwner->id,
            'zone_id' => $this->zoneA->id,
            'type' => 'maison',
            'transaction_type' => 'location',
            'commune' => 'Cotonou',
            'arrondissement' => 'Haie Vive',
            'quartier' => 'Haie Vive',
            'accessibilite' => 'Voie bitumée',
            'eau_courant' => 'SBEE + SONEB',
            'description' => 'Maison test rappels',
            'surface' => 200,
            'nombres_chambres' => 3,
            'prix' => 150000,
            'avance_mois' => 3,
            'rental_period' => 'mois',
            'statut_moderation' => 'approuve',
            'status' => 'published',
        ]);

        $this->visite = Visite_client::create([
            'client_id' => $this->clientRequester->id,
            'property_id' => $this->property->id,
            'zone_id' => $this->zoneA->id,
            'chef_zone_id' => $this->chefZoneA->id,
            'scheduled_date' => now()->addDays(2),
            'status' => 'pending',
            'is_fee_paid' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_planification_cree_rappels_pour_chef_de_zone_et_tous_super_admins_meme_si_non_payee(): void
    {
        $targetPortoNovo = '2026-12-12 15:00:00'; // 14:00 UTC

        $response = $this->actingAs($this->superAdminPrincipal)
            ->postJson("/api/admin/visites/{$this->visite->id}/planifier", [
                'scheduled_date' => $targetPortoNovo,
                'instructions_itineraire' => 'Devant la pharmacie',
            ]);

        $response->assertOk()->assertJsonPath('success', true);

        $this->visite->refresh();
        $this->assertSame('confirmed', $this->visite->status);
        $this->assertFalse($this->visite->is_fee_paid);
        $this->assertSame(2, $this->visite->schedule_version);

        // 3 types * 3 destinataires (chefZoneA + superAdminPrincipal + superAdminTechnique) = 9 rappels
        $this->assertSame(9, VisitReminder::where('visit_id', $this->visite->id)->where('status', VisitReminder::STATUS_PENDING)->count());
        $this->assertSame(3, VisitReminder::where('visit_id', $this->visite->id)->where('user_id', $this->chefZoneA->id)->count());
        $this->assertSame(3, VisitReminder::where('visit_id', $this->visite->id)->where('user_id', $this->superAdminPrincipal->id)->count());
        $this->assertSame(3, VisitReminder::where('visit_id', $this->visite->id)->where('user_id', $this->superAdminTechnique->id)->count());
        $this->assertSame(0, VisitReminder::where('visit_id', $this->visite->id)->where('user_id', $this->chefZoneB->id)->count());
    }

    public function test_visite_pending_ne_genere_aucun_rappel(): void
    {
        $service = app(VisitReminderService::class);
        $this->visite->update([
            'status' => 'pending',
            'scheduled_date' => now()->addDays(2),
        ]);

        $service->syncForScheduledVisit($this->visite, false);

        $this->assertSame(0, VisitReminder::where('visit_id', $this->visite->id)->count());
    }

    public function test_rappels_24h_1h_et_heure_h_sont_envoyes_aux_bonnes_echeances_et_fuseau_porto_novo(): void
    {
        // Visite fixée à 14:00 Porto-Novo le 12/12/2026 => 13:00 UTC
        $this->actingAs($this->superAdminPrincipal)
            ->postJson("/api/admin/visites/{$this->visite->id}/planifier", [
                'scheduled_date' => '2026-12-12 14:00:00',
            ])
            ->assertOk();

        $this->visite->refresh();
        $this->assertSame('2026-12-12 13:00:00', $this->visite->scheduled_date->copy()->utc()->format('Y-m-d H:i:s'));

        // Avant J-1 (11/12/2026 12:59 UTC) : rien ne part
        Carbon::setTestNow(Carbon::create(2026, 12, 11, 12, 59, 0, 'UTC'));
        Artisan::call('visits:dispatch-reminders');
        $this->assertSame(0, NotificationInterne::where('type', 'like', 'rappel_visite_%')->count());

        // À J-1 exact (11/12/2026 13:00 UTC = 14:00 Porto-Novo) : rappel 24h
        Carbon::setTestNow(Carbon::create(2026, 12, 11, 13, 0, 0, 'UTC'));
        Artisan::call('visits:dispatch-reminders');
        $this->assertSame(3, NotificationInterne::where('type', 'rappel_visite_24h')->count());

        // Vérifier contenu et masquage client pour Chef de zone vs Super Admin Principal
        $chefNotif = NotificationInterne::where('user_id', $this->chefZoneA->id)->where('type', 'rappel_visite_24h')->first();
        $sapNotif = NotificationInterne::where('user_id', $this->superAdminPrincipal->id)->where('type', 'rappel_visite_24h')->first();
        $this->assertNotNull($chefNotif);
        $this->assertNotNull($sapNotif);
        $this->assertStringContainsString('12/12/2026 à 14:00', $chefNotif->message);
        $this->assertStringContainsString('Masqué', $chefNotif->message);
        $this->assertStringContainsString('Jean VISITEUR', $sapNotif->message);

        // À H-1 (12/12/2026 12:00 UTC = 13:00 Porto-Novo) : rappel 1h
        Carbon::setTestNow(Carbon::create(2026, 12, 12, 12, 0, 0, 'UTC'));
        Artisan::call('visits:dispatch-reminders');
        $this->assertSame(3, NotificationInterne::where('type', 'rappel_visite_1h')->count());

        // À l'heure H (12/12/2026 13:00 UTC = 14:00 Porto-Novo) : rappel at_time
        Carbon::setTestNow(Carbon::create(2026, 12, 12, 13, 0, 0, 'UTC'));
        Artisan::call('visits:dispatch-reminders');
        $this->assertSame(3, NotificationInterne::where('type', 'rappel_visite_at_time')->count());
    }

    public function test_reprogrammation_invalide_anciens_rappels_et_bloque_ancien_job(): void
    {
        $this->actingAs($this->superAdminPrincipal)
            ->postJson("/api/admin/visites/{$this->visite->id}/planifier", [
                'scheduled_date' => '2026-12-12 14:00:00',
            ])
            ->assertOk();

        $oldReminder = VisitReminder::where('visit_id', $this->visite->id)
            ->where('user_id', $this->chefZoneA->id)
            ->where('reminder_type', VisitReminder::TYPE_1H)
            ->firstOrFail();

        $oldScheduleVersion = $oldReminder->schedule_version;

        // Reprogrammation au 15/12/2026
        $this->actingAs($this->chefZoneA)
            ->postJson("/api/admin/visites/{$this->visite->id}/planifier", [
                'scheduled_date' => '2026-12-15 16:00:00',
            ])
            ->assertOk();

        $oldReminder->refresh();
        $this->assertSame(VisitReminder::STATUS_CANCELLED, $oldReminder->status);
        $this->assertSame('rescheduled', $oldReminder->cancelled_reason);

        // Même si un ancien Job s'exécute avec l'ancienne version, aucune notification n'est envoyée
        (new SendVisitReminderJob($oldReminder->id, $oldScheduleVersion, $oldReminder->assignment_version))
            ->handle(app(VisitReminderService::class));

        $this->assertSame(0, NotificationInterne::where('type', 'like', 'rappel_visite_%')->count());
    }

    public function test_annulation_visite_annule_tous_rappels_futurs(): void
    {
        $this->actingAs($this->superAdminPrincipal)
            ->postJson("/api/admin/visites/{$this->visite->id}/planifier", [
                'scheduled_date' => '2026-12-12 14:00:00',
            ])
            ->assertOk();

        $this->actingAs($this->superAdminPrincipal)
            ->patchJson("/api/admin/visites/{$this->visite->id}/statut", [
                'status' => 'cancelled',
                'motif' => 'Client indisponible',
            ])
            ->assertOk();

        $this->assertSame(0, VisitReminder::where('visit_id', $this->visite->id)->whereIn('status', ['pending', 'queued'])->count());
        $this->assertSame(9, VisitReminder::where('visit_id', $this->visite->id)->where('status', 'cancelled')->count());
    }

    public function test_reaffectation_aller_retour_chef_zone_sans_conflit_unicite(): void
    {
        $this->actingAs($this->superAdminPrincipal)
            ->postJson("/api/admin/visites/{$this->visite->id}/planifier", [
                'scheduled_date' => '2026-12-12 14:00:00',
            ])
            ->assertOk();

        // Réaffectation A -> B
        $this->actingAs($this->superAdminPrincipal)
            ->postJson("/api/admin/visites/{$this->visite->id}/assigner-zone", [
                'zone_id' => $this->zoneA->id,
                'chef_zone_id' => $this->chefZoneB->id,
            ])
            ->assertOk();

        $this->assertSame(3, VisitReminder::where('visit_id', $this->visite->id)->where('user_id', $this->chefZoneA->id)->where('status', 'cancelled')->count());
        $this->assertSame(3, VisitReminder::where('visit_id', $this->visite->id)->where('user_id', $this->chefZoneB->id)->where('status', 'pending')->count());

        // Réaffectation B -> A (retour vers l'ancien chef de zone sur la même schedule_version)
        $this->actingAs($this->superAdminPrincipal)
            ->postJson("/api/admin/visites/{$this->visite->id}/assigner-zone", [
                'zone_id' => $this->zoneA->id,
                'chef_zone_id' => $this->chefZoneA->id,
            ])
            ->assertOk();

        $this->assertSame(3, VisitReminder::where('visit_id', $this->visite->id)->where('user_id', $this->chefZoneB->id)->where('status', 'cancelled')->count());
        $this->assertSame(3, VisitReminder::where('visit_id', $this->visite->id)->where('user_id', $this->chefZoneA->id)->where('status', 'pending')->count());
    }

    public function test_double_execution_job_et_cle_idempotence_sans_doublon(): void
    {
        $this->actingAs($this->superAdminPrincipal)
            ->postJson("/api/admin/visites/{$this->visite->id}/planifier", [
                'scheduled_date' => '2026-12-12 14:00:00',
            ])
            ->assertOk();

        $reminder = VisitReminder::where('visit_id', $this->visite->id)
            ->where('user_id', $this->chefZoneA->id)
            ->where('reminder_type', VisitReminder::TYPE_24H)
            ->firstOrFail();

        $job = new SendVisitReminderJob($reminder->id, $reminder->schedule_version, $reminder->assignment_version);
        $job->handle(app(VisitReminderService::class));
        $job->handle(app(VisitReminderService::class));

        $this->assertSame(1, NotificationInterne::where('idempotency_key', $reminder->idempotencyKey())->count());

        // Vérifier que même une insertion directe avec la même clé d'idempotence est bloquée par MySQL
        $this->expectException(UniqueConstraintViolationException::class);
        NotificationInterne::create([
            'user_id' => $this->chefZoneA->id,
            'type' => 'rappel_visite_24h',
            'idempotency_key' => $reminder->idempotencyKey(),
            'titre' => 'Doublon',
            'message' => 'Test doublon',
        ]);
    }

    public function test_recuperation_rappel_bloque_en_queued_apres_panne_worker(): void
    {
        Queue::fake();

        $this->actingAs($this->superAdminPrincipal)
            ->postJson("/api/admin/visites/{$this->visite->id}/planifier", [
                'scheduled_date' => '2026-12-12 14:00:00',
            ])
            ->assertOk();

        $reminder = VisitReminder::where('visit_id', $this->visite->id)
            ->where('user_id', $this->chefZoneA->id)
            ->where('reminder_type', VisitReminder::TYPE_24H)
            ->firstOrFail();

        // Simuler un crash Worker : le rappel est resté bloqué en queued depuis 10 minutes
        Carbon::setTestNow(Carbon::create(2026, 12, 11, 13, 10, 0, 'UTC'));
        $reminder->update([
            'status' => VisitReminder::STATUS_QUEUED,
            'queued_at' => now()->subMinutes(10),
        ]);

        Artisan::call('visits:dispatch-reminders');

        Queue::assertPushed(SendVisitReminderJob::class, function (SendVisitReminderJob $job) use ($reminder) {
            return $job->reminderId === $reminder->id;
        });

        $reminder->refresh();
        $this->assertSame(VisitReminder::STATUS_QUEUED, $reminder->status);
    }

    protected function createUserWithRole(string $role, string $email, ?int $zoneId, string $prenom, string $name): User
    {
        $user = User::create([
            'name' => $name,
            'prenom' => $prenom,
            'email' => $email,
            'telephone' => '+22997' . random_int(100000, 999999),
            'password' => Hash::make('Password123!'),
            'statut' => 'actif',
            'zone_id' => $zoneId,
            'is_verifed' => true,
        ]);
        $user->assignRole($role);

        return $user;
    }

    protected function signCharte(User $user): void
    {
        $doc = DocumentLegal::courante('charte_non_contournement') ?? DocumentLegal::create([
            'type' => 'charte_non_contournement',
            'titre' => 'Charte Non-Contournement Test',
            'contenu' => 'Contenu test',
            'hash_contenu' => hash('sha256', 'Contenu test'),
            'version' => '1.0',
            'is_active' => true,
        ]);

        SignatureLegale::firstOrCreate(
            ['user_id' => $user->id, 'document_legal_id' => $doc->id],
            [
                'hash_document' => $doc->hash_contenu,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'PHPUnit',
                'signed_at' => now(),
            ]
        );
    }
}
