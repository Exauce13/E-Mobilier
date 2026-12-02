<?php

namespace Tests\Feature;

use App\Models\Proprietes;
use App\Models\User;
use App\Models\Visite_client;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UniquePhysicalVisitConcurrencyTest extends TestCase
{
    public function test_10_two_simultaneous_concurrent_requests_record_only_one_visit(): void
    {
        $this->seed(RoleSeeder::class);

        $suffix = (string) random_int(100000, 999999);
        $owner = null;
        $requester = null;
        $property = null;

        try {
            $owner = User::create([
                'name' => 'ConcOwner',
                'prenom' => 'Paul',
                'telephone' => '2290198' . $suffix . '1',
                'email' => "conc-owner-{$suffix}@emobilier.bj",
                'password' => Hash::make('Password123!'),
                'statut' => 'actif',
                'is_verifed' => true,
            ]);
            $owner->assignRole('Client');

            $requester = User::create([
                'name' => 'ConcClient',
                'prenom' => 'Sarah',
                'telephone' => '2290198' . $suffix . '2',
                'email' => "conc-client-{$suffix}@emobilier.bj",
                'password' => Hash::make('Password123!'),
                'statut' => 'actif',
                'is_verifed' => true,
            ]);
            $requester->assignRole('Client');

            $property = Proprietes::create([
                'user_id' => $owner->id,
                'type' => 'maison',
                'transaction_type' => 'location',
                'commune' => 'Parakou',
                'arrondissement' => '1',
                'quartier' => 'Zongo',
                'accessibilite' => 'Voie bitumée',
                'eau_courant' => 'SBEE + SONEB',
                'description' => 'Bien test concurrence',
                'surface' => 200,
                'nombres_chambres' => 3,
                'prix' => 80000,
                'avance_mois' => 2,
                'rental_period' => 'mois',
                'status' => 'published',
            ]);

            $token = $requester->createToken('concurrency-test')->plainTextToken;
            $scheduledDate = now()->addDays(3)->format('Y-m-d H:i:s');
            $basePath = base_path();

            // Deux workers PHP parallèles qui exécutent simultanément POST /api/visites sur la même base MySQL
            $workerCode = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$app->make('config')->set('payments.enabled', false);

$request = Illuminate\Http\Request::create(
    '/api/visites',
    'POST',
    [],
    [],
    [],
    [
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer ' . $argv[2],
    ],
    json_encode([
        'property_id' => (int) $argv[3],
        'scheduled_date' => $argv[4],
    ])
);

$response = $kernel->handle($request);
echo json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode((string) $response->getContent(), true),
]);
$kernel->terminate($request, $response);
PHP;

            $cmd = [
                PHP_BINARY,
                '-r',
                $workerCode,
                '--',
                $basePath,
                $token,
                (string) $property->id,
                $scheduledDate,
            ];

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $p1 = proc_open($cmd, $descriptors, $pipes1, $basePath);
            $p2 = proc_open($cmd, $descriptors, $pipes2, $basePath);

            $this->assertIsResource($p1);
            $this->assertIsResource($p2);

            fclose($pipes1[0]);
            fclose($pipes2[0]);

            $out1 = stream_get_contents($pipes1[1]);
            $err1 = stream_get_contents($pipes1[2]);
            $out2 = stream_get_contents($pipes2[1]);
            $err2 = stream_get_contents($pipes2[2]);

            fclose($pipes1[1]);
            fclose($pipes1[2]);
            fclose($pipes2[1]);
            fclose($pipes2[2]);

            proc_close($p1);
            proc_close($p2);

            $res1 = json_decode((string) $out1, true);
            $res2 = json_decode((string) $out2, true);

            $this->assertIsArray($res1, "Worker 1 failed: stdout={$out1} stderr={$err1}");
            $this->assertIsArray($res2, "Worker 2 failed: stdout={$out2} stderr={$err2}");

            $statuses = [$res1['status'], $res2['status']];
            sort($statuses);

            // Une seule requête doit réussir (201) et l'autre doit être proprement refusée (409)
            $this->assertSame([201, 409], $statuses, 'Concurrent statuses: ' . json_encode([$res1, $res2]));

            $rejected = $res1['status'] === 409 ? $res1 : $res2;
            $this->assertSame('VISIT_ALREADY_EXISTS', $rejected['body']['code'] ?? null);
            $this->assertSame(Visite_client::DUPLICATE_VISIT_MESSAGE, $rejected['body']['message'] ?? null);

            // Une seule visite enregistrée en base de données
            $count = Visite_client::where('client_id', $requester->id)
                ->where('property_id', $property->id)
                ->count();
            $this->assertSame(1, $count);
        } finally {
            if ($requester && $property) {
                Visite_client::where('client_id', $requester->id)
                    ->where('property_id', $property->id)
                    ->delete();
            }
            $property?->delete();
            if ($requester) {
                $requester->tokens()->delete();
                $requester->delete();
            }
            $owner?->delete();
        }
    }
}
