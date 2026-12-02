<?php

namespace Tests\Feature;

use App\Models\Proprietes;
use App\Models\User;
use App\Models\Visite_client;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UniquePhysicalVisitPerUserPropertyTest extends TestCase
{
    use DatabaseTransactions;

    protected User $owner;
    protected User $clientA;
    protected User $clientB;
    protected User $agentRequester;
    protected Proprietes $property1;
    protected Proprietes $property2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        config(['payments.enabled' => false]);

        $suffix = (string) random_int(100000, 999999);

        $this->owner = User::create([
            'name' => 'Proprio',
            'prenom' => 'Jean',
            'telephone' => '2290197' . $suffix . '1',
            'email' => "proprio-uv-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->owner->assignRole('Client');

        $this->clientA = User::create([
            'name' => 'VisiteurA',
            'prenom' => 'Aline',
            'telephone' => '2290197' . $suffix . '2',
            'email' => "visiteur-a-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->clientA->assignRole('Client');

        $this->clientB = User::create([
            'name' => 'VisiteurB',
            'prenom' => 'Brice',
            'telephone' => '2290197' . $suffix . '3',
            'email' => "visiteur-b-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->clientB->assignRole('Client');

        $this->agentRequester = User::create([
            'name' => 'AgentReq',
            'prenom' => 'Marc',
            'telephone' => '2290197' . $suffix . '4',
            'email' => "agent-req-{$suffix}@emobilier.bj",
            'password' => Hash::make('Password123!'),
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $this->agentRequester->assignRole('Agent mobilier');

        $this->property1 = Proprietes::create([
            'user_id' => $this->owner->id,
            'type' => 'maison',
            'transaction_type' => 'location',
            'commune' => 'Cotonou',
            'arrondissement' => '1',
            'quartier' => 'Fidjrosse',
            'accessibilite' => 'Voie bitumée',
            'eau_courant' => 'SBEE + SONEB',
            'description' => 'Belle maison de test 1',
            'surface' => 180,
            'nombres_chambres' => 3,
            'prix' => 150000,
            'avance_mois' => 3,
            'rental_period' => 'mois',
            'status' => 'published',
        ]);

        $this->property2 = Proprietes::create([
            'user_id' => $this->owner->id,
            'type' => 'maison',
            'transaction_type' => 'vente',
            'commune' => 'Abomey-Calavi',
            'arrondissement' => '2',
            'quartier' => 'Tankpe',
            'accessibilite' => 'Voie pavée',
            'eau_courant' => 'SBEE + SONEB',
            'description' => 'Belle maison de test 2',
            'surface' => 300,
            'nombres_chambres' => 4,
            'prix' => 35000000,
            'avance_mois' => 0,
            'status' => 'published',
        ]);
    }

    public function test_1_first_visit_request_for_a_property_is_allowed(): void
    {
        $response = $this->actingAs($this->clientA, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(2)->format('Y-m-d H:i:s'),
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.visite.client_id', $this->clientA->id)
            ->assertJsonPath('data.visite.property_id', $this->property1->id)
            ->assertJsonPath('data.visite.status', 'pending');

        $this->assertSame(
            1,
            Visite_client::where('client_id', $this->clientA->id)
                ->where('property_id', $this->property1->id)
                ->count()
        );

        // Vérifier que la fiche détaillée expose bien l'existence de la demande
        $detail = $this->actingAs($this->clientA, 'sanctum')
            ->getJson("/api/proprietes/{$this->property1->id}");

        $detail->assertStatus(200)
            ->assertJsonPath('data.has_existing_visit', true)
            ->assertJsonPath('data.user_visit.status', 'pending');

        // Un autre utilisateur ne voit pas de demande existante pour lui-même
        $detailOther = $this->actingAs($this->clientB, 'sanctum')
            ->getJson("/api/proprietes/{$this->property1->id}");

        $detailOther->assertStatus(200)
            ->assertJsonPath('data.has_existing_visit', false)
            ->assertJsonPath('data.user_visit', null);
    }

    public function test_2_second_visit_request_by_same_user_for_same_property_is_refused(): void
    {
        $this->actingAs($this->clientA, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(2)->format('Y-m-d H:i:s'),
        ])->assertStatus(201);

        $second = $this->actingAs($this->clientA, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(3)->format('Y-m-d H:i:s'),
        ]);

        $second->assertStatus(409)
            ->assertJson([
                'success' => false,
                'code' => 'VISIT_ALREADY_EXISTS',
                'message' => Visite_client::DUPLICATE_VISIT_MESSAGE,
            ]);

        $this->assertSame(
            1,
            Visite_client::where('client_id', $this->clientA->id)
                ->where('property_id', $this->property1->id)
                ->count()
        );
    }

    public function test_3_same_user_can_request_visit_for_another_property(): void
    {
        $this->actingAs($this->clientA, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(2)->format('Y-m-d H:i:s'),
        ])->assertStatus(201);

        $otherProperty = $this->actingAs($this->clientA, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property2->id,
            'scheduled_date' => now()->addDays(3)->format('Y-m-d H:i:s'),
        ]);

        $otherProperty->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.visite.property_id', $this->property2->id);

        $this->assertSame(2, Visite_client::where('client_id', $this->clientA->id)->count());
    }

    public function test_4_another_user_can_request_visit_for_first_property(): void
    {
        $this->actingAs($this->clientA, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(2)->format('Y-m-d H:i:s'),
        ])->assertStatus(201);

        $otherUser = $this->actingAs($this->clientB, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(2)->format('Y-m-d H:i:s'),
        ]);

        $otherUser->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.visite.client_id', $this->clientB->id);

        // Un agent mobilier demandeur est également soumis à la même règle d'unicité individuelle
        $this->actingAs($this->agentRequester, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(2)->format('Y-m-d H:i:s'),
        ])->assertStatus(201);

        $this->actingAs($this->agentRequester, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(4)->format('Y-m-d H:i:s'),
        ])->assertStatus(409);

        $this->assertSame(3, Visite_client::where('property_id', $this->property1->id)->count());
    }

    public function test_5_user_with_pending_visit_cannot_create_another_for_same_property(): void
    {
        Visite_client::create([
            'client_id' => $this->clientA->id,
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(2),
            'status' => 'pending',
            'is_fee_paid' => false,
        ]);

        $this->actingAs($this->clientA, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(5)->format('Y-m-d H:i:s'),
        ])->assertStatus(409)
            ->assertJsonPath('code', 'VISIT_ALREADY_EXISTS')
            ->assertJsonPath('message', Visite_client::DUPLICATE_VISIT_MESSAGE)
            ->assertJsonPath('data.existing_visit.status', 'pending');

        $this->assertSame(
            1,
            Visite_client::where('client_id', $this->clientA->id)
                ->where('property_id', $this->property1->id)
                ->count()
        );
    }

    public function test_6_user_with_confirmed_visit_cannot_create_another_for_same_property(): void
    {
        Visite_client::create([
            'client_id' => $this->clientA->id,
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(2),
            'status' => 'confirmed',
            'is_fee_paid' => true,
        ]);

        $this->actingAs($this->clientA, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(5)->format('Y-m-d H:i:s'),
        ])->assertStatus(409)
            ->assertJsonPath('code', 'VISIT_ALREADY_EXISTS')
            ->assertJsonPath('message', Visite_client::DUPLICATE_VISIT_MESSAGE)
            ->assertJsonPath('data.existing_visit.status', 'confirmed');

        $this->assertSame(
            1,
            Visite_client::where('client_id', $this->clientA->id)
                ->where('property_id', $this->property1->id)
                ->count()
        );
    }

    public function test_7_user_with_completed_visit_cannot_create_another_for_same_property(): void
    {
        Visite_client::create([
            'client_id' => $this->clientA->id,
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->subDay(),
            'status' => 'completed',
            'is_fee_paid' => true,
        ]);

        $this->actingAs($this->clientA, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(5)->format('Y-m-d H:i:s'),
        ])->assertStatus(409)
            ->assertJsonPath('code', 'VISIT_ALREADY_EXISTS')
            ->assertJsonPath('message', Visite_client::DUPLICATE_VISIT_MESSAGE)
            ->assertJsonPath('data.existing_visit.status', 'completed');

        $this->assertSame(
            1,
            Visite_client::where('client_id', $this->clientA->id)
                ->where('property_id', $this->property1->id)
                ->count()
        );
    }

    public function test_8_user_who_cancelled_visit_cannot_create_another_and_history_is_preserved(): void
    {
        $create = $this->actingAs($this->clientA, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(2)->format('Y-m-d H:i:s'),
        ])->assertStatus(201);

        $visitId = $create->json('data.visite.id');

        $this->actingAs($this->clientA, 'sanctum')
            ->postJson("/api/visites/{$visitId}/annuler")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled');

        // L'historique annulé doit rester en base
        $this->assertDatabaseHas('visite_clients', [
            'id' => $visitId,
            'client_id' => $this->clientA->id,
            'property_id' => $this->property1->id,
            'status' => 'cancelled',
        ]);

        // Tenter une nouvelle demande pour le même bien doit être refusé
        $retry = $this->actingAs($this->clientA, 'sanctum')->postJson('/api/visites', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(4)->format('Y-m-d H:i:s'),
        ]);

        $retry->assertStatus(409)
            ->assertJsonPath('code', 'VISIT_ALREADY_EXISTS')
            ->assertJsonPath('message', Visite_client::DUPLICATE_VISIT_MESSAGE)
            ->assertJsonPath('data.existing_visit.status', 'cancelled');

        $this->assertSame(
            1,
            Visite_client::where('client_id', $this->clientA->id)
                ->where('property_id', $this->property1->id)
                ->count()
        );
    }

    public function test_9_direct_api_alias_payment_initiation_and_db_unique_constraint_block_duplicates(): void
    {
        $this->actingAs($this->clientA, 'sanctum')->postJson('/api/demande-visite', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(2)->format('Y-m-d H:i:s'),
        ])->assertStatus(201);

        // Appel direct à l'alias /api/demande-visite
        $this->actingAs($this->clientA, 'sanctum')->postJson('/api/demande-visite', [
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(3)->format('Y-m-d H:i:s'),
        ])->assertStatus(409)
            ->assertJsonPath('code', 'VISIT_ALREADY_EXISTS')
            ->assertJsonPath('message', Visite_client::DUPLICATE_VISIT_MESSAGE);

        // Appel direct à l'initiation de paiement (lorsque les paiements sont actifs) également bloqué avant débit
        config(['payments.enabled' => true]);
        $this->actingAs($this->clientA, 'sanctum')->postJson('/api/paiements/initier', [
            'type_operation' => 'visite',
            'entity_id' => $this->property1->id,
            'cgu_acceptees' => true,
        ])->assertStatus(409)
            ->assertJsonPath('code', 'VISIT_ALREADY_EXISTS')
            ->assertJsonPath('message', Visite_client::DUPLICATE_VISIT_MESSAGE);

        // Contournement direct du contrôleur au niveau BDD : la contrainte composite UNIQUE(client_id, property_id) bloque
        $this->expectException(QueryException::class);
        Visite_client::create([
            'client_id' => $this->clientA->id,
            'property_id' => $this->property1->id,
            'scheduled_date' => now()->addDays(4),
            'status' => 'pending',
            'is_fee_paid' => false,
        ]);
    }
}
