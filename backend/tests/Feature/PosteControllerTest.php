<?php

namespace Tests\Feature;

use App\Models\Proprietes;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PosteControllerTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');

        Role::firstOrCreate(['name' => 'Client']);
        Role::firstOrCreate(['name' => 'Agent mobilier']);
        Role::firstOrCreate(['name' => 'Admin']);

        Config::set('payments.enabled', true);
        Config::set('services.kkiapay.sandbox', true);
        Config::set('services.kkiapay.base_url', 'https://api-sandbox.kkiapay.me');
        Config::set('services.kkiapay.public_key', 'pk_test_poste');
        Config::set('services.kkiapay.private_key', 'tpk_test_poste');
        Config::set('services.kkiapay.secret_key', 'tsk_test_poste');
        Config::set('services.kkiapay.webhook_secret', 'wh_secret_poste');
    }

    protected function uniquePhone(): string
    {
        return '+22901' . random_int(10000000, 99999999);
    }

    protected function initiateAndConfirmPayment(User $user, string $operation, int $amount): array
    {
        $init = $this->actingAs($user, 'sanctum')->postJson('/api/paiements/initier', [
            'type_operation' => $operation,
            'cgu_acceptees' => true,
        ])->assertStatus(201)->json('data');

        $txId = 'KK_POSTE_' . uniqid();
        Http::fake([
            'https://api-sandbox.kkiapay.me/api/v1/transactions/status' => Http::response([
                'status' => 'SUCCESS',
                'transactionId' => $txId,
                'amount' => $amount,
                'fees' => 5,
                'currency' => 'XOF',
                'state' => $init['reference'],
            ], 200),
        ]);

        $this->actingAs($user, 'sanctum')->postJson('/api/paiements/verifier', [
            'transactionId' => $txId,
            'reference' => $init['reference'],
        ])->assertStatus(200);

        return ['reference' => $init['reference'], 'transactionId' => $txId];
    }

    public function test_parcelle_can_be_rented_without_documents(): void
    {
        Config::set('payments.enabled', false);

        $client = User::factory()->create(['telephone' => $this->uniquePhone()]);
        $client->assignRole('Client');

        $response = $this->actingAs($client, 'sanctum')->postJson('/api/proprietes', [
            'type' => 'parcelle',
            'transaction_type' => 'location',
            'commune' => 'Abomey-Calavi',
            'arrondissement' => 'Godomey',
            'quartier' => 'Togoudo',
            'accessibilite' => 'Pavé',
            'eau_courant' => 'SBEE & SONEB',
            'surface' => 450,
            'prix' => 50000,
            'avance_mois' => 3,
            'rental_period' => 'mensuel',
            'photo' => UploadedFile::fake()->create('terrain.jpg', 100, 'image/jpeg'),
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.propriete.type', 'parcelle')
            ->assertJsonPath('data.propriete.transaction_type', 'location');
    }

    public function test_sale_of_house_requires_documents_while_parcelle_documents_are_optional(): void
    {
        Config::set('payments.enabled', false);

        $client = User::factory()->create(['telephone' => $this->uniquePhone()]);
        $client->assignRole('Client');

        // Maison en vente sans document -> 422
        $houseRes = $this->actingAs($client, 'sanctum')->postJson('/api/proprietes', [
            'type' => 'maison',
            'transaction_type' => 'vente',
            'commune' => 'Ouidah',
            'arrondissement' => 'Pahou',
            'quartier' => 'Ahozon',
            'accessibilite' => 'Terre battue',
            'eau_courant' => 'Puits & SBEE',
            'surface' => 300,
            'nombres_chambres' => 3,
            'prix' => 35000000,
            'photo' => UploadedFile::fake()->create('maison.jpg', 100, 'image/jpeg'),
        ]);

        $houseRes->assertStatus(422)
            ->assertJson(['success' => false]);

        // Parcelle en vente sans document -> 201 (tous les documents de parcelle sont facultatifs)
        $parcelleRes = $this->actingAs($client, 'sanctum')->postJson('/api/proprietes', [
            'type' => 'parcelle',
            'transaction_type' => 'vente',
            'commune' => 'Ouidah',
            'arrondissement' => 'Pahou',
            'quartier' => 'Ahozon',
            'accessibilite' => 'Terre battue',
            'eau_courant' => 'Puits & SBEE',
            'surface' => 500,
            'prix' => 15000000,
            'photo' => UploadedFile::fake()->create('parcelle.jpg', 100, 'image/jpeg'),
        ]);

        $parcelleRes->assertStatus(201)
            ->assertJsonPath('success', true);
    }

    public function test_client_subscription_is_500_fcfa_on_sale(): void
    {
        $client = User::factory()->create(['telephone' => $this->uniquePhone()]);
        $client->assignRole('Client');

        $pay = $this->initiateAndConfirmPayment($client, 'publication_client', 500);
        $document = UploadedFile::fake()->create('titre_foncier.pdf', 500, 'application/pdf');
        $photo = UploadedFile::fake()->create('maison.jpg', 100, 'image/jpeg');

        $response = $this->actingAs($client, 'sanctum')->postJson('/api/proprietes', [
            'type' => 'maison',
            'transaction_type' => 'vente',
            'commune' => 'Cotonou',
            'arrondissement' => 'Fidjrossè',
            'quartier' => 'Calvaire',
            'accessibilite' => 'Goudronné',
            'eau_courant' => 'SBEE & SONEB',
            'surface' => 350,
            'nombres_chambres' => 4,
            'prix' => 85000000,
            'avance_mois' => 6, // Devra être ramené à 0 car vente
            'payment_reference' => $pay['reference'],
            'kkiapay_transaction_id' => $pay['transactionId'],
            'titre_foncier' => $document,
            'photo' => $photo,
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'data' => [
                    'propriete' => [
                        'type' => 'maison',
                        'transaction_type' => 'vente',
                        'avance_mois' => 0,
                    ],
                    'souscription' => [
                        'montant' => 500,
                        'type' => 'owner_post_submission',
                    ],
                ],
            ]);

        $this->assertDatabaseHas('proprietes', [
            'user_id' => $client->id,
            'type' => 'maison',
            'transaction_type' => 'vente',
            'avance_mois' => 0,
        ]);

        $this->assertDatabaseHas('paiements', [
            'user_id' => $client->id,
            'transaction_reference' => $pay['reference'],
            'amount' => 500,
            'payment_type' => 'owner_post_submission',
            'status' => 'successful',
        ]);
    }

    public function test_agent_subscription_is_100_fcfa_on_rental_without_documents(): void
    {
        $agent = User::factory()->create(['telephone' => $this->uniquePhone()]);
        $agent->assignRole('Agent mobilier');

        $pay = $this->initiateAndConfirmPayment($agent, 'publication_agent', 100);
        $photo = UploadedFile::fake()->create('chambre.jpg', 100, 'image/jpeg');

        $response = $this->actingAs($agent, 'sanctum')->postJson('/api/proprietes', [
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
            'payment_reference' => $pay['reference'],
            'kkiapay_transaction_id' => $pay['transactionId'],
            'photo' => $photo,
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'data' => [
                    'propriete' => [
                        'type' => 'chambre',
                        'transaction_type' => 'location',
                        'avance_mois' => 3,
                    ],
                    'souscription' => [
                        'montant' => 100,
                        'passerelle' => 'kkiapay',
                        'type' => 'agent_post',
                    ],
                ],
            ]);

        $this->assertDatabaseHas('paiements', [
            'user_id' => $agent->id,
            'transaction_reference' => $pay['reference'],
            'amount' => 100,
            'payment_type' => 'agent_post',
            'status' => 'successful',
        ]);
    }

    public function test_cannot_reuse_same_kkiapay_transaction_id(): void
    {
        $client = User::factory()->create(['telephone' => $this->uniquePhone()]);
        $client->assignRole('Client');

        $pay = $this->initiateAndConfirmPayment($client, 'publication_client', 500);

        // Premier poste avec cette transaction Kkiapay
        $this->actingAs($client, 'sanctum')->postJson('/api/proprietes', [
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
            'payment_reference' => $pay['reference'],
            'kkiapay_transaction_id' => $pay['transactionId'],
            'photo' => UploadedFile::fake()->create('chambre.jpg', 100, 'image/jpeg'),
        ])->assertStatus(201);

        // Deuxième poste avec la même transaction Kkiapay -> Rejet 422
        $secondRes = $this->actingAs($client, 'sanctum')->postJson('/api/proprietes', [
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
            'payment_reference' => $pay['reference'],
            'kkiapay_transaction_id' => $pay['transactionId'],
            'photo' => UploadedFile::fake()->create('chambre2.jpg', 100, 'image/jpeg'),
        ]);

        $secondRes->assertStatus(422)
            ->assertJson(['success' => false]);
    }

    public function test_kkiapay_config_endpoint_returns_widget_settings(): void
    {
        $client = User::factory()->create(['telephone' => $this->uniquePhone()]);
        $client->assignRole('Client');

        $response = $this->actingAs($client, 'sanctum')->getJson('/api/kkiapay/config');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'widget' => [
                        'amount' => 500,
                        'sandbox' => true,
                    ],
                ],
            ]);
    }

    public function test_user_can_view_only_own_posts(): void
    {
        $user1 = User::factory()->create(['telephone' => $this->uniquePhone()]);
        $user1->assignRole('Client');

        $user2 = User::factory()->create(['telephone' => $this->uniquePhone()]);
        $user2->assignRole('Client');

        $post1 = Proprietes::create([
            'user_id' => $user1->id,
            'type' => 'maison',
            'transaction_type' => 'vente',
            'commune' => 'Cotonou',
            'arrondissement' => 'Fidjrossè',
            'quartier' => 'Calvaire',
            'accessibilite' => 'Goudronné',
            'eau_courant' => 'SBEE & SONEB',
            'surface' => 200,
            'nombres_chambres' => 3,
            'avance_mois' => 0,
            'prix' => 45000000,
            'status' => 'published',
        ]);

        $post2 = Proprietes::create([
            'user_id' => $user2->id,
            'type' => 'chambre',
            'transaction_type' => 'location',
            'commune' => 'Parakou',
            'arrondissement' => '1er',
            'quartier' => 'Albarika',
            'accessibilite' => 'Pavé',
            'eau_courant' => 'SBEE',
            'surface' => 20,
            'nombres_chambres' => 1,
            'avance_mois' => 3,
            'prix' => 25000,
            'status' => 'published',
        ]);

        $response = $this->actingAs($user1, 'sanctum')->getJson('/api/mes-proprietes');
        $response->assertStatus(200)->assertJson(['success' => true]);

        $ids = collect($response->json('data.data'))->pluck('id')->toArray();
        $this->assertContains($post1->id, $ids);
        $this->assertNotContains($post2->id, $ids);
    }

    public function test_user_can_update_own_post(): void
    {
        $user = User::factory()->create(['telephone' => $this->uniquePhone()]);
        $user->assignRole('Client');

        $post = Proprietes::create([
            'user_id' => $user->id,
            'type' => 'chambre',
            'transaction_type' => 'location',
            'commune' => 'Cotonou',
            'arrondissement' => 'Cadjehoun',
            'quartier' => 'Haie Vive',
            'accessibilite' => 'Goudronné',
            'eau_courant' => 'SBEE & SONEB',
            'surface' => 30,
            'nombres_chambres' => 1,
            'avance_mois' => 3,
            'prix' => 40000,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($user, 'sanctum')->putJson("/api/proprietes/{$post->id}", [
            'prix' => 45000,
            'description' => 'Chambre rénovée et climatisée.',
            'is_negotiable' => true,
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'id' => $post->id,
                    'prix' => '45000.00',
                    'description' => 'Chambre rénovée et climatisée.',
                    'is_negotiable' => true,
                ],
            ]);

        $this->assertDatabaseHas('proprietes', [
            'id' => $post->id,
            'prix' => 45000,
            'description' => 'Chambre rénovée et climatisée.',
        ]);
    }

    public function test_user_cannot_update_others_post(): void
    {
        $owner = User::factory()->create(['telephone' => $this->uniquePhone()]);
        $otherUser = User::factory()->create(['telephone' => $this->uniquePhone()]);
        $otherUser->assignRole('Client');

        $post = Proprietes::create([
            'user_id' => $owner->id,
            'type' => 'chambre',
            'transaction_type' => 'location',
            'commune' => 'Cotonou',
            'arrondissement' => 'Cadjehoun',
            'quartier' => 'Haie Vive',
            'accessibilite' => 'Goudronné',
            'eau_courant' => 'SBEE & SONEB',
            'surface' => 30,
            'nombres_chambres' => 1,
            'avance_mois' => 3,
            'prix' => 40000,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($otherUser, 'sanctum')->putJson("/api/proprietes/{$post->id}", [
            'prix' => 50000,
        ]);

        $response->assertStatus(403)->assertJson(['success' => false]);
    }

    public function test_user_can_delete_own_post(): void
    {
        $user = User::factory()->create(['telephone' => $this->uniquePhone()]);
        $user->assignRole('Client');

        $post = Proprietes::create([
            'user_id' => $user->id,
            'type' => 'chambre',
            'transaction_type' => 'location',
            'commune' => 'Cotonou',
            'arrondissement' => 'Cadjehoun',
            'quartier' => 'Haie Vive',
            'accessibilite' => 'Goudronné',
            'eau_courant' => 'SBEE & SONEB',
            'surface' => 30,
            'nombres_chambres' => 1,
            'avance_mois' => 3,
            'prix' => 40000,
            'status' => 'pending',
        ]);

        $response = $this->actingAs($user, 'sanctum')->deleteJson("/api/proprietes/{$post->id}");
        $response->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseMissing('proprietes', ['id' => $post->id]);
    }
}
