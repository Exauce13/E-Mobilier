<?php

namespace Tests\Feature;

use App\Models\Proprietes;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PublishFormValidationAndUploadTest extends TestCase
{
    use DatabaseTransactions;

    protected User $client;
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        Config::set('payments.enabled', false);

        foreach (['Client', 'Agent mobilier', 'Super Admin Principal', 'Secrétaire', 'Responsable de zone'] as $r) {
            Role::firstOrCreate(['name' => $r]);
        }

        $this->client = User::factory()->create([
            'telephone' => '+22901' . random_int(10000000, 99999999),
            'statut' => 'actif',
        ]);
        $this->client->assignRole('Client');

        $this->admin = User::factory()->create([
            'telephone' => '+22901' . random_int(10000000, 99999999),
            'statut' => 'actif',
        ]);
        $this->admin->assignRole('Super Admin Principal');
    }

    protected function publicDisk(): FilesystemAdapter
    {
        /** @var FilesystemAdapter $adapter */
        $adapter = Storage::disk('public');

        return $adapter;
    }

    protected function validPayload(array $overrides = []): array
    {
        return array_merge([
            'type' => 'maison',
            'transaction_type' => 'location',
            'commune' => 'Parakou',
            'arrondissement' => '1',
            'quartier' => 'Titirou 2',
            'accessibilite' => 'Voie pavée',
            'eau_courant' => 'SONEB + SBEE',
            'surface' => 180,
            'nombres_chambres' => 3,
            'avance_mois' => '3',
            'rental_period' => 'mensuel',
            'rental_duration_min' => '12',
            'prix' => 120000,
            'description' => 'Bien immobilier test.',
            'photos' => [
                UploadedFile::fake()->create('photo1.jpg', 300, 'image/jpeg'),
            ],
        ], $overrides);
    }

    /**
     * Tests Photos :
     * - 1 photo, plusieurs photos, formats autorisés (jpg, png, webp)
     * - enregistrement physique sur disque public + BDD + affichage dans fiche détail
     * - rejet format non autorisé, rejet taille > 12 Mo, diagnostic explicite PHP upload error.
     */
    public function test_photos_single_multiple_allowed_rejected_and_displayed_in_detail(): void
    {
        // 1. Une seule photo (JPG)
        $single = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/proprietes', $this->validPayload([
                'photos' => [UploadedFile::fake()->create('facade.jpg', 400, 'image/jpeg')],
            ]), ['Accept' => 'application/json']);

        $single->assertStatus(201);
        $singlePropId = $single->json('data.propriete.id');
        $singleMedia = $single->json('data.propriete.media');
        $this->assertCount(1, $singleMedia);
        $this->assertEquals('image', $singleMedia[0]['media_type']);

        $relPath = preg_replace('#^/?storage/#', '', (string) parse_url($singleMedia[0]['media_url'], PHP_URL_PATH));
        $this->publicDisk()->assertExists($relPath);

        // 2. Plusieurs photos aux formats autorisés (JPG, PNG, WEBP)
        $multi = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/proprietes', $this->validPayload([
                'photos' => [
                    UploadedFile::fake()->create('salon.jpg', 350, 'image/jpeg'),
                    UploadedFile::fake()->create('cuisine.png', 420, 'image/png'),
                    UploadedFile::fake()->create('jardin.webp', 280, 'image/webp'),
                ],
            ]), ['Accept' => 'application/json']);

        $multi->assertStatus(201);
        $multiPropId = $multi->json('data.propriete.id');
        $this->assertCount(3, $multi->json('data.propriete.media'));

        // Vérification affichage dans la fiche détaillée GET /api/proprietes/{id}
        $detail = $this->getJson("/api/proprietes/{$multiPropId}");
        $detail->assertStatus(200);
        $this->assertCount(3, $detail->json('data.media'));

        // 3. Format non autorisé (.txt et .pdf dans photos[])
        $badFormat = $this->actingAs($this->client, 'sanctum')
            ->post('/api/proprietes', $this->validPayload([
                'photos' => [UploadedFile::fake()->create('malicious.txt', 20, 'text/plain')],
            ]), ['Accept' => 'application/json']);
        $badFormat->assertStatus(422)
            ->assertJsonValidationErrors(['photos.0']);

        $badPdfAsPhoto = $this->actingAs($this->client, 'sanctum')
            ->post('/api/proprietes', $this->validPayload([
                'photos' => [UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf')],
            ]), ['Accept' => 'application/json']);
        $badPdfAsPhoto->assertStatus(422)
            ->assertJsonValidationErrors(['photos.0']);

        // 4. Photo dépassant la taille maximale (13 Mo > 12 Mo)
        $tooBig = $this->actingAs($this->client, 'sanctum')
            ->post('/api/proprietes', $this->validPayload([
                'photos' => [UploadedFile::fake()->create('huge.jpg', 13000, 'image/jpeg')],
            ]), ['Accept' => 'application/json']);
        $tooBig->assertStatus(422)
            ->assertJsonValidationErrors(['photos.0']);
        $tooBigErrors = $tooBig->json('errors');
        $this->assertStringContainsString('12 Mo', (string) ($tooBigErrors['photos.0'][0] ?? ''));

        // 5. Simulation erreur PHP UPLOAD_ERR_INI_SIZE : le message français explicite remplace "The photos.0 failed to upload."
        $tmpFile = tempnam(sys_get_temp_dir(), 'emob_');
        file_put_contents($tmpFile, 'fake');
        $failedUpload = new UploadedFile($tmpFile, 'trop_lourde.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);

        $phpErrRes = $this->actingAs($this->client, 'sanctum')
            ->post('/api/proprietes', $this->validPayload([
                'photos' => [$failedUpload],
            ]), ['Accept' => 'application/json']);

        @unlink($tmpFile);

        $phpErrRes->assertStatus(422)
            ->assertJsonValidationErrors(['photos.0']);
        $phpErrErrors = $phpErrRes->json('errors');
        $errMsg = (string) ($phpErrErrors['photos.0'][0] ?? '');
        $this->assertStringNotContainsString('failed to upload', strtolower($errMsg));
        $this->assertStringContainsString('limite maximale', $errMsg);

        // 6. Vérifier que /api/public/config expose bien upload_limits
        $this->getJson('/api/public/config')
            ->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'upload_limits' => [
                        'max_photo_bytes',
                        'max_video_bytes',
                        'max_document_bytes',
                        'php_upload_max_filesize',
                        'php_post_max_size',
                    ],
                ],
            ]);
    }

    /**
     * Tests Avance :
     * - entier positif accepté (0, 3, 12)
     * - lettres, négatif, décimal, caractères spéciaux refusés (422).
     */
    public function test_avance_validation_rules(): void
    {
        foreach (['0', '3', '12'] as $validAvance) {
            $res = $this->actingAs($this->client, 'sanctum')
                ->post('/api/proprietes', $this->validPayload(['avance_mois' => $validAvance]), ['Accept' => 'application/json']);
            $res->assertStatus(201);
            $this->assertEquals((int) $validAvance, $res->json('data.propriete.avance_mois'));
        }

        foreach (['trois', '3 mois', '-2', '2.5', '3,5', '3@', '+3'] as $invalidAvance) {
            $res = $this->actingAs($this->client, 'sanctum')
                ->post('/api/proprietes', $this->validPayload(['avance_mois' => $invalidAvance]), ['Accept' => 'application/json']);
            $res->assertStatus(422)
                ->assertJsonValidationErrors(['avance_mois']);
        }
    }

    /**
     * Tests Durée minimale de location :
     * - entier strictement positif accepté (1, 6, 12)
     * - lettres, négatif, décimal, 0, caractères spéciaux refusés (422).
     */
    public function test_rental_duration_min_validation_rules(): void
    {
        foreach (['1', '6', '12'] as $validDuration) {
            $res = $this->actingAs($this->client, 'sanctum')
                ->post('/api/proprietes', $this->validPayload(['rental_duration_min' => $validDuration]), ['Accept' => 'application/json']);
            $res->assertStatus(201);
            $this->assertEquals((int) $validDuration, $res->json('data.propriete.rental_duration_min'));
        }

        foreach (['douze', '12 mois', '-6', '0', '6.5', '12,5', '12!'] as $invalidDuration) {
            $res = $this->actingAs($this->client, 'sanctum')
                ->post('/api/proprietes', $this->validPayload(['rental_duration_min' => $invalidDuration]), ['Accept' => 'application/json']);
            $res->assertStatus(422)
                ->assertJsonValidationErrors(['rental_duration_min']);
        }
    }

    /**
     * Tests Arrondissement :
     * - valeur numérique entière positive acceptée et enregistrée proprement en BDD
     * - lettres, caractères spéciaux, négatifs, décimaux, 0 refusés (422).
     */
    public function test_arrondissement_validation_rules(): void
    {
        foreach (['1', '2', '12', '13'] as $validArr) {
            $res = $this->actingAs($this->client, 'sanctum')
                ->post('/api/proprietes', $this->validPayload(['arrondissement' => $validArr]), ['Accept' => 'application/json']);
            $res->assertStatus(201);
            $prop = Proprietes::find($res->json('data.propriete.id'));
            $this->assertSame($validArr, $prop->arrondissement);
        }

        foreach (['Godomey', '12eme', '12ème Arrondissement', '12@', '1-2', '-3', '0', '2.5'] as $invalidArr) {
            $res = $this->actingAs($this->client, 'sanctum')
                ->post('/api/proprietes', $this->validPayload(['arrondissement' => $invalidArr]), ['Accept' => 'application/json']);
            $res->assertStatus(422)
                ->assertJsonValidationErrors(['arrondissement']);
        }
    }

    /**
     * Tests Quartier :
     * - lettres seules, lettres+chiffres, espaces, accents, tirets, apostrophes acceptés
     * - chiffres uniquement, caractères spéciaux non autorisés refusés (422).
     */
    public function test_quartier_validation_rules(): void
    {
        $validQuartiers = [
            'Zongo',
            'Banikanni',
            'Titirou 2',
            'Arafat 1',
            'Quartier 123',
            'Camp Adagbè 2',
            "Patte d'Oie",
            'Saint-Michel',
        ];

        foreach ($validQuartiers as $validQ) {
            $res = $this->actingAs($this->client, 'sanctum')
                ->post('/api/proprietes', $this->validPayload(['quartier' => $validQ]), ['Accept' => 'application/json']);
            $res->assertStatus(201);
            $this->assertSame($validQ, $res->json('data.propriete.quartier'));
        }

        $invalidQuartiers = [
            '12345',
            '123 456',
            'Zongo@#',
            'Arafat/1',
            'Quartier_2',
            '<script>alert(1)</script>',
        ];

        foreach ($invalidQuartiers as $invalidQ) {
            $res = $this->actingAs($this->client, 'sanctum')
                ->post('/api/proprietes', $this->validPayload(['quartier' => $invalidQ]), ['Accept' => 'application/json']);
            $res->assertStatus(422)
                ->assertJsonValidationErrors(['quartier']);
        }
    }

    /**
     * Vérification multi-types (maison, parcelle, chambre) x transactions (location, vente).
     */
    public function test_publish_works_across_maison_parcelle_chambre_in_location_and_vente(): void
    {
        // 1. Maison en location
        $this->actingAs($this->client, 'sanctum')
            ->post('/api/proprietes', $this->validPayload(['type' => 'maison', 'transaction_type' => 'location']), ['Accept' => 'application/json'])
            ->assertStatus(201);

        // 2. Maison en vente (avec document justificatif)
        $this->actingAs($this->client, 'sanctum')
            ->post('/api/proprietes', $this->validPayload([
                'type' => 'maison',
                'transaction_type' => 'vente',
                'prix' => 45000000,
                'titre_foncier' => UploadedFile::fake()->create('tf_maison.pdf', 200, 'application/pdf'),
            ]), ['Accept' => 'application/json'])
            ->assertStatus(201);

        // 3. Parcelle en location (sans document)
        $this->actingAs($this->client, 'sanctum')
            ->post('/api/proprietes', $this->validPayload([
                'type' => 'parcelle',
                'transaction_type' => 'location',
                'avance_mois' => '0',
                'rental_duration_min' => '24',
                'prix' => 75000,
            ]), ['Accept' => 'application/json'])
            ->assertStatus(201);

        // 4. Parcelle en vente (sans document)
        $this->actingAs($this->client, 'sanctum')
            ->post('/api/proprietes', $this->validPayload([
                'type' => 'parcelle',
                'transaction_type' => 'vente',
                'prix' => 18000000,
            ]), ['Accept' => 'application/json'])
            ->assertStatus(201);

        // 5. Chambre en location (sans superficie)
        $chambreLocPayload = $this->validPayload([
            'type' => 'chambre',
            'transaction_type' => 'location',
            'prix' => 35000,
            'avance_mois' => '2',
            'rental_duration_min' => '6',
        ]);
        unset($chambreLocPayload['surface']);
        $this->actingAs($this->client, 'sanctum')
            ->post('/api/proprietes', $chambreLocPayload, ['Accept' => 'application/json'])
            ->assertStatus(201);

        // 6. Chambre en vente
        $this->actingAs($this->client, 'sanctum')
            ->post('/api/proprietes', $this->validPayload([
                'type' => 'chambre',
                'transaction_type' => 'vente',
                'prix' => 9000000,
            ]), ['Accept' => 'application/json'])
            ->assertStatus(201);
    }
}
