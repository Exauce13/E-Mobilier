<?php

namespace Tests\Feature;

use App\Models\Proprietes;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RolePublicationPermissionsTest extends TestCase
{
    use DatabaseTransactions;

    protected User $superAdminPrincipal;
    protected User $superAdminTech;
    protected User $secretaire;
    protected User $chefDeZone;
    protected User $client;
    protected Zone $zoneA;
    protected Zone $zoneB;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Config::set('payments.enabled', false);

        foreach ([
            'Super Admin Principal',
            'Super Admin Technique',
            'Secrétaire',
            'Responsable de zone',
            'Agent mobilier',
            'Client',
            'Admin',
        ] as $roleName) {
            Role::firstOrCreate(['name' => $roleName]);
        }

        $this->zoneA = Zone::firstOrCreate(
            ['code' => 'TEST-ZONE-A'],
            [
                'nom' => 'Zone Test A',
                'departement' => 'Littoral',
                'commune' => 'Cotonou',
                'is_active' => true,
            ]
        );
        $this->zoneB = Zone::firstOrCreate(
            ['code' => 'TEST-ZONE-B'],
            [
                'nom' => 'Zone Test B',
                'departement' => 'Atlantique',
                'commune' => 'Ouidah',
                'is_active' => true,
            ]
        );

        $this->superAdminPrincipal = User::factory()->create([
            'telephone' => '+22901' . random_int(10000000, 99999999),
            'statut' => 'actif',
        ]);
        $this->superAdminPrincipal->assignRole('Super Admin Principal');

        $this->superAdminTech = User::factory()->create([
            'telephone' => '+22901' . random_int(10000000, 99999999),
            'statut' => 'actif',
        ]);
        $this->superAdminTech->assignRole('Super Admin Technique');

        $this->secretaire = User::factory()->create([
            'telephone' => '+22901' . random_int(10000000, 99999999),
            'statut' => 'actif',
        ]);
        $this->secretaire->assignRole('Secrétaire');

        $this->chefDeZone = User::factory()->create([
            'telephone' => '+22901' . random_int(10000000, 99999999),
            'statut' => 'actif',
            'zone_id' => $this->zoneA->id,
        ]);
        $this->chefDeZone->assignRole('Responsable de zone');

        $this->client = User::factory()->create([
            'telephone' => '+22901' . random_int(10000000, 99999999),
            'statut' => 'actif',
        ]);
        $this->client->assignRole('Client');
    }

    protected function samplePropertyPayload(array $overrides = []): array
    {
        return array_merge([
            'type' => 'maison',
            'transaction_type' => 'location',
            'commune' => 'Cotonou',
            'arrondissement' => '12eme',
            'quartier' => 'Haie Vive',
            'accessibilite' => 'Goudronné',
            'eau_courant' => 'SBEE & SONEB',
            'surface' => 250,
            'nombres_chambres' => 3,
            'avance_mois' => 3,
            'prix' => 220000,
            'description' => 'Bien publié par le staff.',
            'photo' => UploadedFile::fake()->create('bien.jpg', 100, 'image/jpeg'),
        ], $overrides);
    }

    public function test_super_admin_can_publish_update_and_delete_with_traceability(): void
    {
        $res = $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->postJson('/api/proprietes', $this->samplePropertyPayload());

        $res->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.propriete.user_id', $this->superAdminPrincipal->id)
            ->assertJsonPath('data.propriete.author_role', 'Super Admin Principal')
            ->assertJsonPath('data.propriete.status', 'published');

        $propId = $res->json('data.propriete.id');
        $this->assertNotNull($res->json('data.propriete.published_at'));

        // Visible dans /api/mes-proprietes
        $listRes = $this->actingAs($this->superAdminPrincipal, 'sanctum')->getJson('/api/mes-proprietes');
        $listRes->assertStatus(200);
        $this->assertContains($propId, collect($listRes->json('data.data'))->pluck('id')->all());

        // Modification & suppression de son bien
        $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->putJson("/api/proprietes/{$propId}", ['prix' => 250000])
            ->assertStatus(200)
            ->assertJsonPath('data.prix', '250000.00');

        $this->actingAs($this->superAdminPrincipal, 'sanctum')
            ->deleteJson("/api/proprietes/{$propId}")
            ->assertStatus(200);
    }

    public function test_secretaire_can_publish_and_manage_own_property_without_extra_admin_privileges(): void
    {
        // 1. Peut publier un bien avec traçabilité complète
        $res = $this->actingAs($this->secretaire, 'sanctum')
            ->postJson('/api/proprietes', $this->samplePropertyPayload());

        $res->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.propriete.user_id', $this->secretaire->id)
            ->assertJsonPath('data.propriete.author_role', 'Secrétaire')
            ->assertJsonPath('data.propriete.status', 'published');

        $ownPropId = $res->json('data.propriete.id');
        $this->assertNotNull($res->json('data.propriete.published_at'));

        // 2. Peut consulter et modifier son propre bien
        $this->actingAs($this->secretaire, 'sanctum')
            ->getJson('/api/mes-proprietes')
            ->assertStatus(200);

        $this->actingAs($this->secretaire, 'sanctum')
            ->putJson("/api/proprietes/{$ownPropId}", ['prix' => 235000])
            ->assertStatus(200);

        // 3. Ne peut PAS modifier ni supprimer le bien d'un autre utilisateur
        $otherProp = Proprietes::create([
            'user_id' => $this->superAdminPrincipal->id,
            'author_role' => 'Super Admin Principal',
            'type' => 'maison',
            'transaction_type' => 'location',
            'commune' => 'Cotonou',
            'arrondissement' => '1er',
            'quartier' => 'Akpakpa',
            'accessibilite' => 'Pavé',
            'eau_courant' => 'SBEE & SONEB',
            'surface' => 200,
            'nombres_chambres' => 3,
            'avance_mois' => 3,
            'prix' => 180000,
            'status' => 'published',
        ]);

        $this->actingAs($this->secretaire, 'sanctum')
            ->putJson("/api/proprietes/{$otherProp->id}", ['prix' => 999999])
            ->assertStatus(403);

        $this->actingAs($this->secretaire, 'sanctum')
            ->deleteJson("/api/proprietes/{$otherProp->id}")
            ->assertStatus(403);

        // 4. Ne reçoit AUCUN privilège Super Admin ni Financier supplémentaire
        $this->actingAs($this->secretaire, 'sanctum')->getJson('/api/admin/utilisateurs')->assertStatus(403);
        $this->actingAs($this->secretaire, 'sanctum')->getJson('/api/admin/settings')->assertStatus(403);
        $this->actingAs($this->secretaire, 'sanctum')->getJson('/api/finance/tableau-de-bord')->assertStatus(403);

        // 5. Peut supprimer son propre bien
        $this->actingAs($this->secretaire, 'sanctum')
            ->deleteJson("/api/proprietes/{$ownPropId}")
            ->assertStatus(200);
    }

    public function test_chef_de_zone_can_publish_and_manage_own_property_without_extra_privileges(): void
    {
        // 1. Peut publier un bien rattaché automatiquement à sa zone avec traçabilité
        $res = $this->actingAs($this->chefDeZone, 'sanctum')
            ->postJson('/api/proprietes', $this->samplePropertyPayload());

        $res->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.propriete.user_id', $this->chefDeZone->id)
            ->assertJsonPath('data.propriete.author_role', 'Responsable de zone')
            ->assertJsonPath('data.propriete.zone_id', $this->zoneA->id)
            ->assertJsonPath('data.propriete.status', 'published');

        $ownPropId = $res->json('data.propriete.id');
        $this->assertNotNull($res->json('data.propriete.published_at'));

        // 2. Peut modifier son propre bien
        $this->actingAs($this->chefDeZone, 'sanctum')
            ->putJson("/api/proprietes/{$ownPropId}", ['prix' => 240000])
            ->assertStatus(200);

        // 3. Ne peut PAS modifier ni supprimer le bien d'un autre utilisateur
        $otherProp = Proprietes::create([
            'user_id' => $this->client->id,
            'author_role' => 'Client',
            'zone_id' => $this->zoneB->id,
            'type' => 'maison',
            'transaction_type' => 'location',
            'commune' => 'Ouidah',
            'arrondissement' => 'Pahou',
            'quartier' => 'Centre',
            'accessibilite' => 'Pavé',
            'eau_courant' => 'SBEE',
            'surface' => 180,
            'nombres_chambres' => 2,
            'avance_mois' => 3,
            'prix' => 120000,
            'status' => 'pending',
        ]);

        // Ne peut pas consulter un bien non publié hors de sa zone
        $this->actingAs($this->chefDeZone, 'sanctum')
            ->getJson("/api/proprietes/{$otherProp->id}")
            ->assertStatus(403);

        $this->actingAs($this->chefDeZone, 'sanctum')
            ->putJson("/api/proprietes/{$otherProp->id}", ['prix' => 50000, 'status' => 'published'])
            ->assertStatus(403);

        $this->actingAs($this->chefDeZone, 'sanctum')
            ->deleteJson("/api/proprietes/{$otherProp->id}")
            ->assertStatus(403);

        // 4. Ne reçoit AUCUN privilège modérateur/Super Admin/Financier supplémentaire
        $this->actingAs($this->chefDeZone, 'sanctum')
            ->postJson("/api/admin/proprietes/{$otherProp->id}/valider")
            ->assertStatus(403);
        $this->actingAs($this->chefDeZone, 'sanctum')->getJson('/api/admin/utilisateurs')->assertStatus(403);
        $this->actingAs($this->chefDeZone, 'sanctum')->getJson('/api/finance/tableau-de-bord')->assertStatus(403);

        // 5. Peut supprimer son propre bien
        $this->actingAs($this->chefDeZone, 'sanctum')
            ->deleteJson("/api/proprietes/{$ownPropId}")
            ->assertStatus(200);
    }
}
