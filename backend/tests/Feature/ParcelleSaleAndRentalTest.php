<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ParcelleSaleAndRentalTest extends TestCase
{
    use DatabaseTransactions;

    protected User $superAdmin;
    protected User $client;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Config::set('payments.enabled', false);

        foreach (['Super Admin Principal', 'Client', 'Agent mobilier'] as $r) {
            Role::firstOrCreate(['name' => $r]);
        }

        $this->superAdmin = User::factory()->create([
            'telephone' => '+22901' . random_int(10000000, 99999999),
            'statut' => 'actif',
        ]);
        $this->superAdmin->assignRole('Super Admin Principal');

        $this->client = User::factory()->create([
            'telephone' => '+22901' . random_int(10000000, 99999999),
            'statut' => 'actif',
        ]);
        $this->client->assignRole('Client');
    }

    public function test_create_parcelle_for_sale_and_for_rental_without_documents(): void
    {
        // 1. Parcelle en VENTE sans document
        $venteRes = $this->actingAs($this->superAdmin, 'sanctum')->postJson('/api/proprietes', [
            'type' => 'parcelle',
            'transaction_type' => 'vente',
            'commune' => 'Abomey-Calavi',
            'arrondissement' => 'Godomey',
            'quartier' => 'Togoudo',
            'accessibilite' => 'Voie pavée',
            'eau_courant' => 'SBEE & SONEB à proximité',
            'surface' => 500,
            'parcelle_usage' => 'Résidentiel',
            'prix' => 18000000,
            'description' => 'Belle parcelle lotie et recasée.',
            'photo' => UploadedFile::fake()->create('parcelle_vente.jpg', 100, 'image/jpeg'),
        ]);

        $venteRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.propriete.type', 'parcelle')
            ->assertJsonPath('data.propriete.transaction_type', 'vente')
            ->assertJsonPath('data.propriete.avance_mois', 0)
            ->assertJsonPath('data.propriete.parcelle_usage', 'Résidentiel')
            ->assertJsonPath('data.propriete.rental_period', null);

        // 2. Parcelle en LOCATION sans document avec modalités de location complètes
        $locRes = $this->actingAs($this->superAdmin, 'sanctum')->postJson('/api/proprietes', [
            'type' => 'parcelle',
            'transaction_type' => 'location',
            'commune' => 'Abomey-Calavi',
            'arrondissement' => 'Akassato',
            'quartier' => 'Kpodji',
            'accessibilite' => 'Route bitumée à 200m',
            'eau_courant' => 'Forage + SBEE disponible',
            'surface' => 1200,
            'prix' => 120000,
            'avance_mois' => 6,
            'rental_period' => 'annuel',
            'rental_duration_min' => 24,
            'rental_conditions' => 'Bail commercial ou agricole renouvelable, paiement annuel.',
            'parcelle_usage' => 'Agricole',
            'description' => 'Terrain plat clôturé disponible pour bail longue durée.',
            'photo' => UploadedFile::fake()->create('parcelle_loc.jpg', 100, 'image/jpeg'),
        ]);

        $locRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.propriete.type', 'parcelle')
            ->assertJsonPath('data.propriete.transaction_type', 'location')
            ->assertJsonPath('data.propriete.avance_mois', 6)
            ->assertJsonPath('data.propriete.rental_period', 'annuel')
            ->assertJsonPath('data.propriete.rental_duration_min', 24)
            ->assertJsonPath('data.propriete.parcelle_usage', 'Agricole');

        $venteId = $venteRes->json('data.propriete.id');
        $locId = $locRes->json('data.propriete.id');

        $this->assertDatabaseHas('proprietes', [
            'id' => $locId,
            'type' => 'parcelle',
            'transaction_type' => 'location',
            'rental_period' => 'annuel',
            'rental_duration_min' => 24,
            'parcelle_usage' => 'Agricole',
        ]);

        // 3. Vérification des filtres de recherche vente vs location sur parcelles
        $onlyVente = $this->getJson('/api/proprietes?type=parcelle&transaction_type=vente&per_page=100');
        $onlyVente->assertStatus(200);
        $venteIds = collect($onlyVente->json('data.data'))->pluck('id')->all();
        $this->assertContains($venteId, $venteIds);
        $this->assertNotContains($locId, $venteIds);

        $onlyLoc = $this->getJson('/api/proprietes?type=parcelle&transaction_type=location&rental_period=annuel&per_page=100');
        $onlyLoc->assertStatus(200);
        $locIds = collect($onlyLoc->json('data.data'))->pluck('id')->all();
        $this->assertContains($locId, $locIds);
        $this->assertNotContains($venteId, $locIds);
    }

    public function test_update_parcelle_between_sale_and_rental_persists_modalities(): void
    {
        $res = $this->actingAs($this->superAdmin, 'sanctum')->postJson('/api/proprietes', [
            'type' => 'parcelle',
            'transaction_type' => 'vente',
            'commune' => 'Ouidah',
            'arrondissement' => 'Pahou',
            'quartier' => 'Ahozon',
            'accessibilite' => 'Piste carrossable',
            'eau_courant' => 'SBEE',
            'surface' => 600,
            'prix' => 14000000,
            'photo' => UploadedFile::fake()->create('terrain.jpg', 100, 'image/jpeg'),
        ]);
        $res->assertStatus(201);
        $id = $res->json('data.propriete.id');

        // Passage en location avec modalités
        $toLoc = $this->actingAs($this->superAdmin, 'sanctum')->putJson("/api/proprietes/{$id}", [
            'transaction_type' => 'location',
            'prix' => 75000,
            'avance_mois' => 3,
            'rental_period' => 'trimestriel',
            'rental_duration_min' => 12,
            'rental_conditions' => 'Usage stockage autorisé, 2 mois de caution.',
            'parcelle_usage' => 'Stockage / Entrepôt',
        ]);

        $toLoc->assertStatus(200)
            ->assertJsonPath('data.transaction_type', 'location')
            ->assertJsonPath('data.rental_period', 'trimestriel')
            ->assertJsonPath('data.rental_duration_min', 12)
            ->assertJsonPath('data.parcelle_usage', 'Stockage / Entrepôt');

        // Retour en vente : nettoyage des modalités locatives
        $toVente = $this->actingAs($this->superAdmin, 'sanctum')->putJson("/api/proprietes/{$id}", [
            'transaction_type' => 'vente',
            'prix' => 15500000,
        ]);

        $toVente->assertStatus(200)
            ->assertJsonPath('data.transaction_type', 'vente')
            ->assertJsonPath('data.avance_mois', 0)
            ->assertJsonPath('data.rental_period', null)
            ->assertJsonPath('data.rental_duration_min', null)
            ->assertJsonPath('data.rental_conditions', null);
    }

    public function test_client_can_create_search_request_for_parcelle_in_location(): void
    {
        $res = $this->actingAs($this->client, 'sanctum')->postJson('/api/demandes-recherche', [
            'property_type' => 'parcelle',
            'transaction_type' => 'location',
            'target_commune' => 'Abomey-Calavi',
            'budget_max' => 100000,
            'criteria_details' => 'Parcelle à louer pour activité commerciale.',
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.property_type', 'parcelle')
            ->assertJsonPath('data.transaction_type', 'location');
    }
}
