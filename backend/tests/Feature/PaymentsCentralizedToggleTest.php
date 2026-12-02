<?php

namespace Tests\Feature;

use App\Models\GrandLivre;
use App\Models\Paiement;
use App\Models\Paiement_vue;
use App\Models\Proprietes;
use App\Models\Retrait;
use App\Models\User;
use App\Models\Visite_client;
use App\Models\WebhookLog;
use App\Services\Gateways\KkiapayGatewayAdapter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaymentsCentralizedToggleTest extends TestCase
{
    use DatabaseTransactions;

    protected User $client;
    protected User $agent;
    protected User $financialOwner;
    protected string $webhookSecret = 'test_secret_payments_toggle_2026';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        foreach (['Client', 'Agent mobilier', 'Super Admin Principal', 'Admin'] as $r) {
            Role::firstOrCreate(['name' => $r]);
        }

        Config::set('payments.enabled', false);
        Config::set('payments.disabled_message', 'Les paiements sont temporairement indisponibles sur la plateforme.');
        Config::set('services.kkiapay.sandbox', true);
        Config::set('services.kkiapay.webhook_secret', $this->webhookSecret);

        $this->client = User::factory()->create(['telephone' => '+22901' . random_int(10000000, 99999999)]);
        $this->client->assignRole('Client');

        $this->agent = User::factory()->create(['telephone' => '+22901' . random_int(10000000, 99999999)]);
        $this->agent->assignRole('Agent mobilier');

        $ownerEmail = 'owner_' . uniqid() . '@e-mobilier.bj';
        Config::set('emobilier.super_admin_principal_email', $ownerEmail);
        $this->financialOwner = User::factory()->create([
            'email' => $ownerEmail,
            'telephone' => '+22901' . random_int(10000000, 99999999),
        ]);
        $this->financialOwner->assignRole('Super Admin Principal');
    }

    public function test_public_config_exposes_payments_enabled_false(): void
    {
        $res = $this->getJson('/api/public/config');
        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.payments_enabled', false);
    }

    public function test_all_payment_api_endpoints_are_blocked_when_payments_disabled(): void
    {
        Http::fake();

        $prop = Proprietes::create([
            'user_id' => $this->agent->id,
            'type' => 'maison',
            'transaction_type' => 'location',
            'commune' => 'Cotonou',
            'arrondissement' => '12eme',
            'quartier' => 'Fidjrossè',
            'accessibilite' => 'Pavé',
            'eau_courant' => 'SBEE & SONEB',
            'surface' => 200,
            'nombres_chambres' => 3,
            'avance_mois' => 3,
            'prix' => 150000,
            'status' => 'published',
        ]);

        $paiementsBefore = Paiement::count();
        $grandLivreBefore = GrandLivre::count();
        $vuesBefore = Paiement_vue::count();
        $retraitsBefore = Retrait::count();

        // 1. Config widget Kkiapay bloquée
        $this->actingAs($this->client, 'sanctum')
            ->getJson('/api/kkiapay/config')
            ->assertStatus(503)
            ->assertJsonPath('code', 'PAYMENTS_DISABLED');

        // 2. Initiation de paiement bloquée (visite, déblocage, publication)
        foreach (['visite', 'deblocage_coordonnees', 'publication_client'] as $op) {
            $this->actingAs($this->client, 'sanctum')
                ->postJson('/api/paiements/initier', [
                    'type_operation' => $op,
                    'entity_id' => $prop->id,
                    'cgu_acceptees' => true,
                ])
                ->assertStatus(503)
                ->assertJsonPath('code', 'PAYMENTS_DISABLED');
        }

        // 3. Vérification Kkiapay bloquée
        $this->actingAs($this->client, 'sanctum')
            ->postJson('/api/paiements/verifier', ['transactionId' => 'TX_FAKE_123'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'PAYMENTS_DISABLED');

        $this->actingAs($this->client, 'sanctum')
            ->postJson('/api/kkiapay/verify', ['transactionId' => 'TX_FAKE_123'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'PAYMENTS_DISABLED');

        // 4. Déblocage payant bloqué
        $this->actingAs($this->client, 'sanctum')
            ->postJson("/api/proprietes/{$prop->id}/debloquer", ['kkiapay_transaction_id' => 'TX_FAKE'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'PAYMENTS_DISABLED');

        $this->actingAs($this->client, 'sanctum')
            ->postJson("/api/proprietes/{$prop->id}/payer-vue", ['kkiapay_transaction_id' => 'TX_FAKE'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'PAYMENTS_DISABLED');

        // 5. Retrait financier OTP bloqué
        $this->actingAs($this->financialOwner, 'sanctum')
            ->postJson('/api/finance/retraits/initier', [
                'montant' => 5000,
                'type_compte' => 'mobile_money',
            ])
            ->assertStatus(503)
            ->assertJsonPath('code', 'PAYMENTS_DISABLED');

        // 6. Garde passerelle directe (aucun appel HTTP externe sandbox ou réel)
        $adapter = new KkiapayGatewayAdapter();
        $verif = $adapter->verifyTransaction('TX_DIRECT_CALL');
        $this->assertFalse($verif['success']);
        $this->assertEquals('PAYMENTS_DISABLED', $verif['gateway_status']);

        Http::assertNothingSent();
        $this->assertEquals($paiementsBefore, Paiement::count());
        $this->assertEquals($grandLivreBefore, GrandLivre::count());
        $this->assertEquals($vuesBefore, Paiement_vue::count());
        $this->assertEquals($retraitsBefore, Retrait::count());
    }

    public function test_webhooks_do_not_modify_financial_state_when_payments_disabled(): void
    {
        Http::fake();
        $paiementsBefore = Paiement::count();
        $grandLivreBefore = GrandLivre::count();

        $txId = 'KK_WEBHOOK_DISABLED_' . uniqid();
        $res = $this->withHeader('x-kkiapay-secret', $this->webhookSecret)
            ->postJson('/api/kkiapay/webhook', [
                'transactionId' => $txId,
                'event' => 'transaction.success',
                'amount' => 500,
            ]);

        $res->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'PAYMENTS_DISABLED');

        // Journalisé dans WebhookLog sans aucune altération financière
        $this->assertDatabaseHas('webhooks_log', [
            'gateway_transaction_id' => $txId,
            'reconciliation_status' => 'ignore_paiements_desactives',
            'status_http' => 503,
        ]);

        Http::assertNothingSent();
        $this->assertEquals($paiementsBefore, Paiement::count());
        $this->assertEquals($grandLivreBefore, GrandLivre::count());
    }

    public function test_core_features_remain_operational_without_simulating_payments(): void
    {
        $paiementsBefore = Paiement::count();
        $grandLivreBefore = GrandLivre::count();

        // 1. Publication d'un bien par un client sans paiement ni fausse transaction
        $pubRes = $this->actingAs($this->client, 'sanctum')->postJson('/api/proprietes', [
            'type' => 'chambre',
            'transaction_type' => 'location',
            'commune' => 'Cotonou',
            'arrondissement' => 'Akpakpa',
            'quartier' => 'Dédokpo',
            'accessibilite' => 'Pavé',
            'eau_courant' => 'SBEE & SONEB',
            'surface' => 25,
            'nombres_chambres' => 1,
            'avance_mois' => 3,
            'prix' => 35000,
            'photo' => UploadedFile::fake()->create('chambre.jpg', 100, 'image/jpeg'),
        ]);

        $pubRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.souscription', null);

        // 2. Consultation d'une fiche publiée sans paywall tout en gardant le contact propriétaire masqué
        $publishedProp = Proprietes::create([
            'user_id' => $this->agent->id,
            'type' => 'maison',
            'transaction_type' => 'location',
            'commune' => 'Cotonou',
            'arrondissement' => '12eme',
            'quartier' => 'Haie Vive',
            'location_details' => 'Repère précis visible',
            'description' => 'Description complète visible sans paiement',
            'accessibilite' => 'Goudronné',
            'eau_courant' => 'SBEE & SONEB',
            'surface' => 250,
            'nombres_chambres' => 4,
            'avance_mois' => 3,
            'prix' => 250000,
            'status' => 'published',
        ]);

        $showRes = $this->actingAs($this->client, 'sanctum')->getJson("/api/proprietes/{$publishedProp->id}");
        $showRes->assertStatus(200)
            ->assertJsonPath('data.is_unlocked', true)
            ->assertJsonPath('data.payments_enabled', false)
            ->assertJsonPath('data.description', 'Description complète visible sans paiement')
            ->assertJsonPath('data.user', null); // Monopole contact préservé

        // 3. Demande de visite physique sans paiement ni paiement simulé (is_fee_paid = false)
        $visitRes = $this->actingAs($this->client, 'sanctum')->postJson('/api/visites', [
            'property_id' => $publishedProp->id,
            'scheduled_date' => now()->addDays(2)->format('Y-m-d H:i:s'),
        ]);

        $visitRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('payments_enabled', false)
            ->assertJsonPath('data.paiement', null);

        $visitId = $visitRes->json('data.visite.id');
        $this->assertDatabaseHas('visite_clients', [
            'id' => $visitId,
            'client_id' => $this->client->id,
            'property_id' => $publishedProp->id,
            'is_fee_paid' => false,
        ]);

        // 4. Consultation lecture seule de l'historique existant préservée
        $this->actingAs($this->client, 'sanctum')->getJson('/api/mes-paiements')->assertStatus(200);
        $this->actingAs($this->financialOwner, 'sanctum')->getJson('/api/finance/tableau-de-bord')->assertStatus(200);

        // Aucun paiement factice créé
        $this->assertEquals($paiementsBefore, Paiement::count());
        $this->assertEquals($grandLivreBefore, GrandLivre::count());
    }
}
