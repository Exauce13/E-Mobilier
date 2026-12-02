<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\InscriptionController;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthPortalSeparationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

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
    }

    protected function makeUser(string $role, string $password = 'PassTest2026!'): User
    {
        $suffix = (string) random_int(10000000, 99999999);
        $user = User::create([
            'name' => 'Test' . $suffix,
            'prenom' => str_replace(' ', '', $role),
            'telephone' => '+22901' . $suffix,
            'email' => strtolower(str_replace([' ', 'é'], ['_', 'e'], $role)) . "_{$suffix}@e-mobilier.bj",
            'password' => Hash::make($password),
            'statut' => 'actif',
            'is_verifed' => true,
        ]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * Test 1 : Le Super Administrateur (Principal & Technique) se connecte depuis /super-admin/login
     * avec 2FA conservée, est redirigé vers /super-admin/dashboard et accède à son tableau de bord.
     */
    public function test_1_super_admin_logs_in_from_super_admin_login_and_accesses_dashboard(): void
    {
        foreach (['Super Admin Principal', 'Super Admin Technique'] as $role) {
            $this->app['auth']->forgetGuards();
            $superAdmin = $this->makeUser($role);

            $step1 = $this->postJson('/api/super-admin/login', [
                'phone' => $superAdmin->email,
                'password' => 'PassTest2026!',
            ]);

            $step1->assertStatus(200)
                ->assertJsonPath('success', true)
                ->assertJsonPath('requires_two_factor', true)
                ->assertJsonPath('data.portal', 'super_admin');

            $token2fa = $step1->json('data.two_factor_token');
            $otp = $step1->json('data.test_otp_code');
            $this->assertNotEmpty($token2fa);
            $this->assertNotEmpty($otp);

            $step2 = $this->postJson('/api/super-admin/login/verifier-otp', [
                'two_factor_token' => $token2fa,
                'code_otp' => $otp,
            ]);

            $step2->assertStatus(200)
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.redirect_to', '/super-admin/dashboard')
                ->assertJsonPath('data.user.is_super_admin', true);

            $bearer = $step2->json('data.token');
            $this->assertNotEmpty($bearer);

            $dashboardRes = $this->withHeader('Authorization', 'Bearer ' . $bearer)
                ->getJson('/api/super-admin/dashboard');

            $dashboardRes->assertStatus(200)
                ->assertJsonPath('success', true);
        }
    }

    /**
     * Test 2 : Un Secrétaire tente de se connecter depuis /super-admin/login : accès refusé (403).
     * Il peut en revanche se connecter sur /login avec 2FA et est redirigé vers /admin.
     */
    public function test_2_secretaire_cannot_login_from_super_admin_login(): void
    {
        $secretaire = $this->makeUser('Secrétaire');

        $denied = $this->postJson('/api/super-admin/login', [
            'phone' => $secretaire->telephone,
            'password' => 'PassTest2026!',
        ]);

        $denied->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'SUPER_ADMIN_ONLY')
            ->assertJsonPath('redirect_to', '/login');

        // Aucun OTP ni jeton ne doit être émis
        $secretaire->refresh();
        $this->assertNull($secretaire->two_factor_token);
        $this->assertCount(0, $secretaire->tokens);

        // Sur /api/login, la connexion Secrétaire fonctionne (2FA -> /admin)
        $loginRes = $this->postJson('/api/login', [
            'phone' => $secretaire->telephone,
            'password' => 'PassTest2026!',
        ]);
        $loginRes->assertStatus(200)
            ->assertJsonPath('requires_two_factor', true);

        $verifyRes = $this->postJson('/api/login/verifier-otp', [
            'two_factor_token' => $loginRes->json('data.two_factor_token'),
            'code_otp' => $loginRes->json('data.test_otp_code'),
        ]);
        $verifyRes->assertStatus(200)
            ->assertJsonPath('data.redirect_to', '/admin');
    }

    /**
     * Test 3 : Un Chef de zone (Responsable de zone) tente d'accéder directement à /super-admin/dashboard : refusé (403).
     */
    public function test_3_chef_de_zone_cannot_access_super_admin_dashboard(): void
    {
        $chefZone = $this->makeUser('Responsable de zone');

        // Tentative de connexion sur /super-admin/login -> 403
        $this->postJson('/api/super-admin/login', [
            'phone' => $chefZone->email,
            'password' => 'PassTest2026!',
        ])->assertStatus(403)->assertJsonPath('code', 'SUPER_ADMIN_ONLY');

        // Connexion légitime sur /login -> redirigé vers /admin
        $step1 = $this->postJson('/api/login', [
            'phone' => $chefZone->email,
            'password' => 'PassTest2026!',
        ])->assertStatus(200);

        $step2 = $this->postJson('/api/login/verifier-otp', [
            'two_factor_token' => $step1->json('data.two_factor_token'),
            'code_otp' => $step1->json('data.test_otp_code'),
        ])->assertStatus(200)->assertJsonPath('data.redirect_to', '/admin');

        $token = $step2->json('data.token');

        // Accès direct à l'API /api/super-admin/dashboard -> 403
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/super-admin/dashboard')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUPER_ADMIN_ONLY');

        // Accès direct à /api/admin/dashboard/super-admin -> 403
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/admin/dashboard/super-admin')
            ->assertStatus(403);

        // Accès direct à la route web /super-admin/dashboard -> 403
        $this->actingAs($chefZone, 'web')
            ->get('/super-admin/dashboard')
            ->assertStatus(403);
    }

    /**
     * Test 4 : Un Client se connecte depuis /login et accède à son espace (/client).
     */
    public function test_4_client_logs_in_from_regular_login_and_accesses_client_space(): void
    {
        $client = $this->makeUser('Client');

        $loginRes = $this->postJson('/api/login', [
            'phone' => $client->telephone,
            'password' => 'PassTest2026!',
        ]);

        $loginRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.redirect_to', '/client')
            ->assertJsonPath('data.user.is_super_admin', false);

        $token = $loginRes->json('data.token');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/user/space')
            ->assertStatus(200)
            ->assertJsonPath('data.redirect_to', '/client');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/mes-proprietes')
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/super-admin/dashboard')
            ->assertStatus(403);
    }

    /**
     * Test 5 : Un Agent immobilier (Agent mobilier) se connecte depuis /login et accède à son espace (/agent).
     */
    public function test_5_agent_immobilier_logs_in_from_regular_login_and_accesses_agent_space(): void
    {
        $agent = $this->makeUser('Agent mobilier');

        $loginRes = $this->postJson('/api/login', [
            'phone' => $agent->telephone,
            'password' => 'PassTest2026!',
        ]);

        $loginRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.redirect_to', '/agent')
            ->assertJsonPath('data.user.role', 'agent_immobilier');

        $token = $loginRes->json('data.token');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/user/space')
            ->assertStatus(200)
            ->assertJsonPath('data.redirect_to', '/agent');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/agent/dashboard')
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/super-admin/dashboard')
            ->assertStatus(403);
    }

    /**
     * Test 6 : Un utilisateur non authentifié sur les routes protégées reçoit la redirection appropriée.
     */
    public function test_6_unauthenticated_user_on_protected_routes_gets_appropriate_login_redirect(): void
    {
        // API Super Admin -> 401 avec redirect_to = /super-admin/login
        $this->getJson('/api/super-admin/dashboard')
            ->assertStatus(401)
            ->assertJsonPath('redirect_to', '/super-admin/login');

        // API Utilisateur classique -> 401 avec redirect_to = /login
        $this->getJson('/api/user/space')
            ->assertStatus(401)
            ->assertJsonPath('redirect_to', '/login');

        $this->getJson('/api/mes-proprietes')
            ->assertStatus(401)
            ->assertJsonPath('redirect_to', '/login');

        // Web Super Admin -> redirection HTTP vers /super-admin/login
        $this->get('/super-admin/dashboard')
            ->assertRedirect('/super-admin/login');

        // Web Utilisateur classique -> redirection HTTP vers /login
        $this->get('/user/dashboard')
            ->assertRedirect('/login');
    }

    /**
     * Test 7 : Un Super Admin ne peut pas utiliser /login ; déjà connecté sur /login, il est redirigé vers /super-admin/dashboard.
     */
    public function test_7_super_admin_blocked_from_regular_login_and_redirected_to_dashboard(): void
    {
        $superAdmin = $this->makeUser('Super Admin Principal');

        // Tentative de connexion via /api/login et /api/authentification -> 403
        foreach (['/api/login', '/api/authentification'] as $endpoint) {
            $this->postJson($endpoint, [
                'phone' => $superAdmin->email,
                'password' => 'PassTest2026!',
            ])
                ->assertStatus(403)
                ->assertJsonPath('code', 'SUPER_ADMIN_PORTAL_REQUIRED')
                ->assertJsonPath('redirect_to', '/super-admin/login');
        }

        // Déjà connecté sur la route web /login -> redirection vers /super-admin/dashboard
        $this->actingAs($superAdmin, 'web')
            ->get('/login')
            ->assertRedirect('/super-admin/dashboard');

        // Déjà connecté, l'accès à /api/user/space (EnsureRegularUser) est bloqué avec redirection vers /super-admin/dashboard
        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/user/space')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUPER_ADMIN_PORTAL_REQUIRED')
            ->assertJsonPath('redirect_to', '/super-admin/dashboard');
    }

    /**
     * Test 8 : Les déconnexions révoquent les jetons Sanctum et invalident les sessions des deux portails.
     */
    public function test_8_logout_revokes_tokens_and_invalidates_sessions_for_both_portals(): void
    {
        // A. Déconnexion Super Admin
        $superAdmin = $this->makeUser('Super Admin Technique');
        $saToken = $superAdmin->createToken('auth_token', ['portal:super-admin'])->plainTextToken;
        $saTokenId = (int) explode('|', $saToken)[0];

        $logoutSa = $this->withHeader('Authorization', 'Bearer ' . $saToken)
            ->postJson('/api/super-admin/logout');
        $logoutSa->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('redirect_to', '/super-admin/login');

        $this->assertNull(PersonalAccessToken::find($saTokenId));

        // Réutiliser le token révoqué sur une nouvelle requête -> 401
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $saToken)
            ->getJson('/api/super-admin/dashboard')
            ->assertStatus(401);

        // B. Déconnexion Client
        $this->app['auth']->forgetGuards();
        $client = $this->makeUser('Client');
        $clientToken = $client->createToken('auth_token', ['portal:regular'])->plainTextToken;
        $clientTokenId = (int) explode('|', $clientToken)[0];

        $logoutClient = $this->withHeader('Authorization', 'Bearer ' . $clientToken)
            ->postJson('/api/user/logout');
        $logoutClient->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('redirect_to', '/login');

        $this->assertNull(PersonalAccessToken::find($clientTokenId));

        // Réutiliser le token client révoqué -> 401
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $clientToken)
            ->getJson('/api/user/space')
            ->assertStatus(401);
    }

    /**
     * Test 9 : Aucune route sensible ne peut être contournée (spoofing de rôle, cross-portal OTP, rate limiting).
     */
    public function test_9_sensitive_routes_cannot_be_bypassed_and_rate_limiting_enforced(): void
    {
        $client = $this->makeUser('Client');

        // 1. Le frontend ne peut jamais forcer un rôle Super Admin lors de la connexion
        $this->postJson('/api/super-admin/login', [
            'phone' => $client->telephone,
            'password' => 'PassTest2026!',
            'role' => 'Super Admin Principal',
            'roles' => ['Super Admin Principal'],
        ])->assertStatus(403)->assertJsonPath('code', 'SUPER_ADMIN_ONLY');

        // 2. Un jeton OTP émis sur /super-admin/login ne peut pas être validé sur /api/login/verifier-otp
        $superAdmin = $this->makeUser('Super Admin Principal');
        $saStep1 = $this->postJson('/api/super-admin/login', [
            'phone' => $superAdmin->email,
            'password' => 'PassTest2026!',
        ])->assertStatus(200);

        $this->postJson('/api/login/verifier-otp', [
            'two_factor_token' => $saStep1->json('data.two_factor_token'),
            'code_otp' => $saStep1->json('data.test_otp_code'),
        ])->assertStatus(403)->assertJsonPath('code', 'SUPER_ADMIN_PORTAL_REQUIRED');

        // 3. Routes API sensibles bloquées pour un Client authentifié
        $clientToken = $client->createToken('auth_token', ['portal:regular'])->plainTextToken;
        foreach ([
            '/api/super-admin/dashboard',
            '/api/admin/utilisateurs',
            '/api/admin/settings',
            '/api/admin/audit-logs',
            '/api/finance/tableau-de-bord',
        ] as $sensitiveEndpoint) {
            $this->withHeader('Authorization', 'Bearer ' . $clientToken)
                ->getJson($sensitiveEndpoint)
                ->assertStatus(403);
        }

        // 4. Rate Limiting actif sur /api/super-admin/login (blocage 429 au-delà de 5 échecs)
        $targetEmail = 'bruteforce_' . random_int(100000, 999999) . '@e-mobilier.bj';
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/super-admin/login', [
                'phone' => $targetEmail,
                'password' => 'WrongPassword!',
            ])->assertStatus(401);
        }

        $this->postJson('/api/super-admin/login', [
            'phone' => $targetEmail,
            'password' => 'WrongPassword!',
        ])->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_ATTEMPTS')
            ->assertHeader('Retry-After');

        RateLimiter::clear(InscriptionController::loginThrottleKey('super_admin', strtolower($targetEmail), '127.0.0.1'));
    }

    /**
     * Test 11 : Rate limiting intelligent sur /api/login (autres utilisateurs) :
     * - ne compte que les échecs (les connexions réussies ne bloquent pas et remettent le compteur à zéro)
     * - normalise le numéro béninois (+229 / 00229 / espaces) pour empêcher tout contournement
     * - verrouille à 429 après 5 échecs consécutifs.
     */
    public function test_11_regular_login_rate_limiting_counts_only_failures_normalizes_phone_and_clears_on_success(): void
    {
        $client = $this->makeUser('Client', 'ValidPass2026!');
        $localDigits = substr($client->telephone, 4); // ex: 01XXXXXXXX
        $spacedDigits = substr($localDigits, 0, 2) . ' ' . substr($localDigits, 2, 2) . ' ' . substr($localDigits, 4, 2) . ' ' . substr($localDigits, 6, 4);

        // 1. 6 connexions valides consécutives ne doivent JAMAIS déclencher de verrouillage (compteur à 0)
        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/login', [
                'phone' => $localDigits,
                'password' => 'ValidPass2026!',
            ])->assertStatus(200);
        }

        // 2. 3 échecs puis 1 connexion réussie -> remise à zéro du compteur d'échecs
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/login', [
                'phone' => $localDigits,
                'password' => 'BadPassword!',
            ])->assertStatus(401);
        }

        $this->postJson('/api/login', [
            'phone' => $client->telephone,
            'password' => 'ValidPass2026!',
        ])->assertStatus(200);

        // 3. 5 échecs en variant les formats du même numéro béninois (+229, 00229, 229, espaces, local)
        $variants = [
            $localDigits,
            $spacedDigits,
            '+229' . $localDigits,
            '00229' . $localDigits,
            '229' . $localDigits,
        ];

        foreach ($variants as $idx => $phoneVariant) {
            $res = $this->postJson('/api/login', [
                'phone' => $phoneVariant,
                'password' => 'WrongAttempt!',
            ]);
            $res->assertStatus(401)
                ->assertJsonPath('remaining_attempts', 4 - $idx);
        }

        // 4. La 6e tentative est immédiatement bloquée en 429 TOO_MANY_ATTEMPTS avec Retry-After
        $this->postJson('/api/login', [
            'phone' => $localDigits,
            'password' => 'ValidPass2026!',
        ])->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_ATTEMPTS')
            ->assertHeader('Retry-After');

        RateLimiter::clear(InscriptionController::loginThrottleKey('regular', $client->telephone, '127.0.0.1'));
    }

    /**
     * Test 10 : Un changement de rôle en base de données est immédiatement pris en compte dans les autorisations.
     */
    public function test_10_database_role_change_takes_immediate_effect_on_permissions(): void
    {
        // A. Rétrogradation en BDD : Super Admin Technique -> Client
        $user = $this->makeUser('Super Admin Technique');
        $token = $user->createToken('auth_token', ['portal:super-admin'])->plainTextToken;

        // Avant changement : accès Super Admin autorisé
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/super-admin/dashboard')
            ->assertStatus(200);

        // Changement de rôle en base de données
        $user->syncRoles(['Client']);

        // Immédiatement après : accès Super Admin refusé (403) avec le MÊME token
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/super-admin/dashboard')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUPER_ADMIN_ONLY');

        // Le profil reflète immédiatement le nouveau rôle et la nouvelle redirection
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/profil')
            ->assertStatus(200)
            ->assertJsonPath('data.user.is_super_admin', false)
            ->assertJsonPath('data.user.redirect_to', '/client');

        // B. Promotion en BDD : Client -> Super Admin Technique
        $this->app['auth']->forgetGuards();
        $promoted = $this->makeUser('Client');
        $promotedToken = $promoted->createToken('auth_token', ['portal:regular'])->plainTextToken;

        // Avant promotion : accès à /api/user/space autorisé, /api/super-admin/dashboard refusé
        $this->withHeader('Authorization', 'Bearer ' . $promotedToken)
            ->getJson('/api/user/space')
            ->assertStatus(200);
        $this->withHeader('Authorization', 'Bearer ' . $promotedToken)
            ->getJson('/api/super-admin/dashboard')
            ->assertStatus(403);

        // Promotion en base de données
        $promoted->syncRoles(['Super Admin Technique']);
        $this->app['auth']->forgetGuards();

        // Immédiatement après : /api/user/space bloqué (403), /api/super-admin/dashboard autorisé (200)
        $this->withHeader('Authorization', 'Bearer ' . $promotedToken)
            ->getJson('/api/user/space')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SUPER_ADMIN_PORTAL_REQUIRED');

        $this->withHeader('Authorization', 'Bearer ' . $promotedToken)
            ->getJson('/api/super-admin/dashboard')
            ->assertStatus(200);
    }
}
