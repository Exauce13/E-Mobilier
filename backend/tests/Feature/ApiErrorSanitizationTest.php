<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ApiErrorSanitizationTest extends TestCase
{
    public function test_database_connection_exception_never_exposes_sql_or_host_details_even_with_app_debug_true(): void
    {
        config(['app.debug' => true]);

        Route::get('/api/_test/db-connection-error', function () {
            $pdo = new \PDOException('SQLSTATE[HY000] [2002] Connection refused');
            throw new QueryException(
                'mysql',
                'select count(*) as `aggregate` from `proprietes` where `status` = ?',
                ['published'],
                $pdo
            );
        });

        $response = $this->getJson('/api/_test/db-connection-error');

        $response->assertStatus(503)
            ->assertJson([
                'success' => false,
                'code' => 'SERVICE_UNAVAILABLE',
                'message' => 'Le service est momentanément indisponible. Veuillez réessayer dans quelques instants.',
            ])
            ->assertJsonMissingPath('exception')
            ->assertJsonMissingPath('file')
            ->assertJsonMissingPath('line')
            ->assertJsonMissingPath('trace');

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('Connection refused', $body);
        $this->assertStringNotContainsString('proprietes', $body);
        $this->assertStringNotContainsString('select count', $body);
    }

    public function test_unhandled_server_exception_never_exposes_internal_message_even_with_app_debug_true(): void
    {
        config(['app.debug' => true]);

        Route::get('/api/_test/unhandled-error', function () {
            throw new \RuntimeException('Sensitive internal path /opt/lampp/htdocs/secret.php');
        });

        $response = $this->getJson('/api/_test/unhandled-error');

        $response->assertStatus(500)
            ->assertJson([
                'success' => false,
                'code' => 'INTERNAL_SERVER_ERROR',
                'message' => 'Une erreur interne est survenue. Veuillez réessayer dans quelques instants.',
            ])
            ->assertJsonMissingPath('exception')
            ->assertJsonMissingPath('trace');

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('Sensitive internal path', $body);
        $this->assertStringNotContainsString('/opt/lampp', $body);
    }

    public function test_model_not_found_exception_never_exposes_model_class_name(): void
    {
        config(['app.debug' => true]);

        Route::get('/api/_test/model-not-found', function () {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(\App\Models\Proprietes::class, [999]);
        });

        $response = $this->getJson('/api/_test/model-not-found');

        $response->assertStatus(404)
            ->assertJson([
                'success' => false,
                'code' => 'NOT_FOUND',
                'message' => 'Ressource introuvable.',
            ]);

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('App\\Models', $body);
        $this->assertStringNotContainsString('No query results', $body);
    }
}
