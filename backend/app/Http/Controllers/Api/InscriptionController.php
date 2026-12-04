<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AuthentificationRequest;
use App\Http\Requests\InscriptionRequest;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Notifications\MultiChannelNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Models\Role;


use OpenApi\Attributes as OA;class InscriptionController extends Controller
{
    /**
     * Inscription d'un nouvel utilisateur (Client ou Agent immobilier).
     */
    #[OA\Post(
        path: "/api/inscription",
        summary: "Inscription (/api/inscription)",
        tags: ["Authentification & Profil"],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    public function inscription(InscriptionRequest $request): JsonResponse
    {
        try {
            return DB::transaction(function () use ($request) {
                $telephone = $request->input('telephone');
                $email = $request->input('email');
                $password = Hash::make($request->input('password'));

                $name = $request->input('name');
                $prenom = $request->input('prenom') ?? $name;

                // Création de l'utilisateur
                $user = User::create([
                    'name' => $name,
                    'prenom' => $prenom,
                    'email' => $email,
                    'telephone' => $telephone,
                    'password' => $password,
                    'is_verifed' => false,
                ]);

                // Attribution du rôle selon le choix du frontend (jamais Admin sur inscription publique)
                $roleInput = $request->input('role', 'Client');
                $roleName = match ($roleInput) {
                    'agent_immobilier', 'Agent mobilier' => 'Agent mobilier',
                    default => 'Client',
                };

                // S'assurer que le rôle existe en base
                Role::firstOrCreate(['name' => $roleName]);
                $user->assignRole($roleName);

                if ($roleName === 'Agent mobilier') {
                    app(\App\Services\SuperAdminSupervisionNotificationService::class)
                        ->notifyNewAgentKycPending($user);
                }

                // Génération du token d'accès Sanctum (portail utilisateurs classiques)
                $token = $user->createToken('auth_token', ['portal:regular'])->plainTextToken;

                if ($request->hasSession()) {
                    $request->session()->regenerate();
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Compte créé avec succès!Bienvenue dans la communauté E-Mobilier.',
                    'data' => [
                        'user' => $this->formatUserResponse($user),
                        'token' => $token,
                        'token_type' => 'Bearer',
                        'redirect_to' => $user->resolveDashboardPath(),
                    ],
                ], 201);
            });
        } catch (\Throwable $e) {
            Log::error('[INSCRIPTION_ERROR] ' . $e->getMessage(), ['exception' => $e::class]);

            return response()->json([
                'success' => false,
                'message' => 'Une erreur est survenue lors de la création du compte.',
            ], 500);
        }
    }

    /**
     * Authentification des utilisateurs classiques (/api/login et /api/authentification).
     * Autorise Secrétaire, Chef de zone (Responsable de zone), Agent mobilier, Client, Admin.
     * Refuse strictement les comptes Super Administrateur (qui doivent utiliser /super-admin/login).
     */
    #[OA\Post(
        path: "/api/authentification",
        summary: "Authentification (/api/authentification)",
        tags: ["Authentification & Profil"],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    #[OA\Post(
        path: "/api/login",
        summary: "Authentification (/api/login)",
        tags: ["Authentification & Profil"],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    public function authentification(AuthentificationRequest $request): JsonResponse
    {
        return $this->handlePortalLogin($request, 'regular');
    }

    /**
     * Authentification exclusivement réservée au Super Administrateur (/api/super-admin/login).
     * Refuse tout compte ne possédant pas réellement le rôle Super Admin en base de données.
     */
    #[OA\Post(
        path: "/api/super-admin/login",
        summary: "Super admin login (/api/super-admin/login)",
        tags: ["Authentification & Profil"],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    public function superAdminLogin(AuthentificationRequest $request): JsonResponse
    {
        return $this->handlePortalLogin($request, 'super_admin');
    }

    /**
     * Normalise un identifiant de connexion (téléphone béninois avec/sans +229 ou e-mail)
     * afin qu'un attaquant ne puisse pas contourner le rate limiting en changeant le format.
     */
    public static function normalizeLoginIdentifier(?string $raw): string
    {
        $trimmed = trim((string) $raw);
        if ($trimmed === '') {
            return '';
        }

        if (str_contains($trimmed, '@')) {
            return strtolower($trimmed);
        }

        $compact = preg_replace('/\s+/', '', $trimmed) ?? $trimmed;
        if (preg_match('/^(\+229|00229|229)?01[0-9]{8}$/', $compact)) {
            if (str_starts_with($compact, '00229')) {
                return '+229' . substr($compact, 5);
            }
            if (str_starts_with($compact, '229')) {
                return '+' . $compact;
            }
            if (! str_starts_with($compact, '+')) {
                return '+229' . $compact;
            }

            return $compact;
        }

        return strtolower($compact);
    }

    /**
     * Construit la clé canonique de limitation des tentatives échouées par portail, identifiant et IP.
     */
    public static function loginThrottleKey(string $portal, string $normalizedIdentifier, string $ip): string
    {
        return "auth-failed:{$portal}:{$normalizedIdentifier}|{$ip}";
    }

    /**
     * Cœur centralisé d'authentification sur l'unique table `users`, avec séparation stricte par portail
     * et rate limiting basé exclusivement sur les tentatives échouées (remis à zéro après succès).
     */
    protected function handlePortalLogin(AuthentificationRequest $request, string $portal): JsonResponse
    {
        try {
            $identifier = $request->input('telephone') ?? $request->input('phone');
            $password = $request->input('password');

            $normalizedId = self::normalizeLoginIdentifier((string) $identifier);
            $throttleKey = self::loginThrottleKey($portal, $normalizedId, (string) $request->ip());
            $maxFailedAttempts = $portal === 'super_admin'
                ? (int) config('emobilier.auth_rate_limit.super_admin_max_failed_attempts', 5)
                : (int) config('emobilier.auth_rate_limit.regular_max_failed_attempts', 5);
            $decaySeconds = $portal === 'super_admin'
                ? (int) config('emobilier.auth_rate_limit.super_admin_decay_seconds', 300)
                : (int) config('emobilier.auth_rate_limit.regular_decay_seconds', 60);

            // Vérification préalable du verrouillage après échecs répétés
            if (RateLimiter::tooManyAttempts($throttleKey, $maxFailedAttempts)) {
                $retryAfter = RateLimiter::availableIn($throttleKey);

                AuditService::securityAlert(
                    $portal === 'super_admin' ? 'SUPER_ADMIN_LOGIN_RATE_LIMITED' : 'LOGIN_RATE_LIMITED',
                    "Compte/IP temporairement verrouillé après {$maxFailedAttempts} échecs de connexion sur le portail {$portal} pour '{$normalizedId}'",
                    [
                        'portal' => $portal,
                        'identifier' => $normalizedId,
                        'ip' => $request->ip(),
                        'retry_after' => $retryAfter,
                    ]
                );

                return response()->json([
                    'success' => false,
                    'code' => 'TOO_MANY_ATTEMPTS',
                    'message' => "Trop de tentatives de connexion échouées. Veuillez réessayer dans {$retryAfter} secondes.",
                    'retry_after' => $retryAfter,
                ], 429)->header('Retry-After', (string) $retryAfter);
            }

            // Recherche de l'utilisateur par téléphone ou email (rôle lu exclusivement depuis la BDD)
            $user = User::where('telephone', $identifier)
                ->orWhere('email', $identifier)
                ->first();

            if (! $user || ! Hash::check($password, $user->password)) {
                RateLimiter::hit($throttleKey, $decaySeconds);
                $remaining = RateLimiter::remaining($throttleKey, $maxFailedAttempts);

                if ($portal === 'super_admin') {
                    AuditService::securityAlert(
                        'SUPER_ADMIN_LOGIN_FAILED',
                        "Échec d'authentification sur le portail Super Admin pour l'identifiant '{$normalizedId}'",
                        ['ip' => $request->ip(), 'identifier' => $normalizedId, 'remaining' => $remaining]
                    );
                }

                return response()->json([
                    'success' => false,
                    'message' => 'Numéro de téléphone ou mot de passe incorrect.',
                    'remaining_attempts' => $remaining,
                    'errors' => [
                        'credentials' => ['Les identifiants fournis ne correspondent pas à nos enregistrements.'],
                    ],
                ], 401);
            }

            // Relecture fraîche des rôles depuis la base de données
            $user->refreshRoleState();

            // Vérifier si le compte est suspendu
            if ($user->isSuspendu()) {
                RateLimiter::hit($throttleKey, $decaySeconds);

                return response()->json([
                    'success' => false,
                    'message' => 'Ce compte a été suspendu par l\'administration.',
                ], 403);
            }

            // SÉPARATION STRICTE DES PORTAILS DE CONNEXION
            if ($portal === 'super_admin' && ! $user->isSuperAdmin()) {
                RateLimiter::hit($throttleKey, $decaySeconds);

                AuditService::securityAlert(
                    'UNAUTHORIZED_SUPER_ADMIN_LOGIN_ATTEMPT',
                    "Tentative de connexion non autorisée au portail Super Admin par l'utilisateur ID {$user->id} ({$user->primaryRoleName()})",
                    [
                        'user_id' => $user->id,
                        'roles' => $user->getRoleNames()->values()->all(),
                        'ip' => $request->ip(),
                    ]
                );

                return response()->json([
                    'success' => false,
                    'code' => 'SUPER_ADMIN_ONLY',
                    'message' => 'Accès refusé. Cet espace de connexion est exclusivement réservé au Super Administrateur.',
                    'redirect_to' => '/login',
                ], 403);
            }

            if ($portal === 'regular' && $user->isSuperAdmin()) {
                RateLimiter::hit($throttleKey, $decaySeconds);

                AuditService::securityAlert(
                    'SUPER_ADMIN_WRONG_LOGIN_PORTAL',
                    "Tentative de connexion d'un Super Administrateur (ID {$user->id}) via le portail classique /login",
                    [
                        'user_id' => $user->id,
                        'roles' => $user->getRoleNames()->values()->all(),
                        'ip' => $request->ip(),
                    ]
                );

                return response()->json([
                    'success' => false,
                    'code' => 'SUPER_ADMIN_PORTAL_REQUIRED',
                    'message' => 'Accès refusé sur cet espace. Les comptes Super Administrateur doivent se connecter exclusivement via /super-admin/login.',
                    'redirect_to' => '/super-admin/login',
                ], 403);
            }

            // Authentification valide : remise à zéro immédiate du compteur d'échecs
            RateLimiter::clear($throttleKey);

            // DOUBLE AUTHENTIFICATION PAR OTP (2FA) POUR TOUS LES RÔLES ADMINISTRATEURS
            if ($user->isAnyAdmin()) {
                $codeOtp = $user->generateTwoFactorOtp();

                try {
                    app(MultiChannelNotificationService::class)->notifierOtpConnexionAdmin($user, $codeOtp);
                } catch (\Throwable $e) {
                    Log::error('[2FA_OTP_NOTIFICATION_ERROR] ' . $e->getMessage());
                }

                AuditService::log($portal === 'super_admin' ? 'super_admin_2fa_otp_emitted' : 'admin_2fa_otp_emitted', $user, [
                    'admin_id' => $user->id,
                    'email' => $user->email,
                    'portal' => $portal,
                    'roles' => $user->getRoleNames()->values()->all(),
                    'expires_at' => $user->two_factor_otp_expires_at?->toIso8601String(),
                ]);

                $responsePayload = [
                    'success' => true,
                    'requires_two_factor' => true,
                    'message' => 'Double authentification requise. Un code de sécurité OTP a été envoyé.',
                    'data' => [
                        'requires_two_factor' => true,
                        'portal' => $portal,
                        'two_factor_token' => $user->two_factor_token,
                        'role' => $user->primaryRoleName(),
                        'destination_masquee' => $this->maskDestination($user),
                        'expires_in' => ((int) config('emobilier.admin_2fa_otp_ttl_minutes', 5)) * 60,
                    ],
                ];

                if (app()->environment(['local', 'testing'])) {
                    $responsePayload['data']['test_otp_code'] = $codeOtp;
                }

                return response()->json($responsePayload, 200);
            }

            // Régénération de session si une session web est active
            if ($request->hasSession()) {
                $request->session()->regenerate();
            }

            // Génération du token Sanctum standard pour les utilisateurs non-administrateurs (Client, Agent)
            $token = $user->createToken('auth_token', ['portal:regular'])->plainTextToken;
            $redirectTo = $user->resolveDashboardPath();

            return response()->json([
                'success' => true,
                'message' => 'Connexion réussie ! Bienvenue sur E-Mobilier.',
                'data' => [
                    'user' => $this->formatUserResponse($user),
                    'token' => $token,
                    'token_type' => 'Bearer',
                    'redirect_to' => $redirectTo,
                ],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[LOGIN_ERROR] ' . $e->getMessage(), ['exception' => $e::class]);

            return response()->json([
                'success' => false,
                'message' => 'Une erreur est survenue lors de la connexion.',
            ], 500);
        }
    }

    /**
     * Étape 2 de l'authentification Admin classique (Secrétaire, Responsable de zone, Admin) : Validation OTP.
     */
    #[OA\Post(
        path: "/api/authentification/verifier-otp",
        summary: "Verifier otp2 fa (/api/authentification/verifier-otp)",
        tags: ["Authentification & Profil"],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    #[OA\Post(
        path: "/api/login/verifier-otp",
        summary: "Verifier otp2 fa (/api/login/verifier-otp)",
        tags: ["Authentification & Profil"],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    public function verifierOtp2Fa(Request $request): JsonResponse
    {
        return $this->handleVerifyOtp2Fa($request, 'regular');
    }

    /**
     * Étape 2 de l'authentification Super Administrateur : Validation OTP (2FA).
     */
    #[OA\Post(
        path: "/api/super-admin/login/verifier-otp",
        summary: "Super admin verifier otp2 fa (/api/super-admin/login/verifier-otp)",
        tags: ["Authentification & Profil"],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    public function superAdminVerifierOtp2Fa(Request $request): JsonResponse
    {
        return $this->handleVerifyOtp2Fa($request, 'super_admin');
    }

    /**
     * Vérification centralisée du code OTP 2FA avec contrôle strict du portail et du rôle BDD.
     */
    protected function handleVerifyOtp2Fa(Request $request, string $portal): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'two_factor_token' => 'required|string',
            'code_otp' => 'required|string',
        ], [
            'two_factor_token.required' => 'Le jeton de session de double authentification est requis.',
            'code_otp.required' => 'Le code OTP de confirmation est requis.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $token = (string) $request->input('two_factor_token');
            $codeOtp = trim((string) $request->input('code_otp'));

            $user = User::where('two_factor_token', $token)->first();

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Session de double authentification expirée ou introuvable. Veuillez vous reconnecter.',
                ], 401);
            }

            // Relecture fraîche des rôles depuis la base de données
            $user->refreshRoleState();

            if ($user->isSuspendu()) {
                $user->clearTwoFactorOtp();

                return response()->json([
                    'success' => false,
                    'message' => 'Ce compte a été suspendu par l\'administration.',
                ], 403);
            }

            // Vérification stricte de concordance entre portail et rôle réel en base
            if ($portal === 'super_admin' && ! $user->isSuperAdmin()) {
                $user->clearTwoFactorOtp();
                AuditService::securityAlert('UNAUTHORIZED_SUPER_ADMIN_OTP_ATTEMPT', "Tentative de validation OTP Super Admin par un compte non Super Admin (ID {$user->id})");

                return response()->json([
                    'success' => false,
                    'code' => 'SUPER_ADMIN_ONLY',
                    'message' => 'Accès refusé. Cet espace de connexion est exclusivement réservé au Super Administrateur.',
                    'redirect_to' => '/login',
                ], 403);
            }

            if ($portal === 'regular' && $user->isSuperAdmin()) {
                $user->clearTwoFactorOtp();
                AuditService::securityAlert('SUPER_ADMIN_WRONG_OTP_PORTAL', "Tentative de validation OTP d'un Super Administrateur (ID {$user->id}) sur le portail classique");

                return response()->json([
                    'success' => false,
                    'code' => 'SUPER_ADMIN_PORTAL_REQUIRED',
                    'message' => 'Accès refusé sur cet espace. Veuillez utiliser le portail Super Administrateur (/super-admin/login).',
                    'redirect_to' => '/super-admin/login',
                ], 403);
            }

            $maxAttempts = (int) config('emobilier.admin_2fa_max_otp_attempts', 3);

            // Vérification anti-brute-force préalable
            if ($user->two_factor_otp_tentatives >= $maxAttempts) {
                $user->clearTwoFactorOtp();
                AuditService::securityAlert('BRUTE_FORCE_2FA_OTP', "Tentatives excessives de validation OTP 2FA sur l'administrateur {$user->email}");
                return response()->json([
                    'success' => false,
                    'message' => "Session 2FA verrouillée suite à {$maxAttempts} tentatives erronées. Veuillez vous reconnecter.",
                ], 429);
            }

            // Vérification de la validité temporelle (TTL)
            if (! $user->two_factor_otp_expires_at || now()->gt($user->two_factor_otp_expires_at)) {
                $user->clearTwoFactorOtp();
                return response()->json([
                    'success' => false,
                    'message' => 'Le code de confirmation OTP a expiré (validité 5 minutes). Veuillez relancer une connexion.',
                ], 422);
            }

            // Incrémentation des tentatives
            $user->increment('two_factor_otp_tentatives');
            $user->refresh();

            // Comparaison cryptographique sécurisée à temps constant
            $computedHash = hash('sha256', $codeOtp);
            if (! hash_equals((string) $user->two_factor_otp_hash, $computedHash)) {
                if ($user->two_factor_otp_tentatives >= $maxAttempts) {
                    $user->clearTwoFactorOtp();
                    AuditService::securityAlert('BRUTE_FORCE_2FA_OTP', "Tentatives excessives de validation OTP 2FA sur l'administrateur {$user->email}");
                    return response()->json([
                        'success' => false,
                        'message' => "Code OTP bloqué suite à {$maxAttempts} tentatives erronées. Veuillez vous reconnecter.",
                    ], 429);
                }

                $tentativesRestantes = $maxAttempts - $user->two_factor_otp_tentatives;
                return response()->json([
                    'success' => false,
                    'message' => "Code OTP invalide. Tentatives restantes avant verrouillage : {$tentativesRestantes}.",
                    'data' => [
                        'tentatives_restantes' => $tentativesRestantes,
                    ],
                ], 422);
            }

            // Validation 2FA réussie : purge de l'OTP, régénération de session et émission du token Sanctum
            $user->clearTwoFactorOtp();

            if ($request->hasSession()) {
                $request->session()->regenerate();
            }

            $ability = $portal === 'super_admin' ? 'portal:super-admin' : 'portal:regular';

            AuditService::log($portal === 'super_admin' ? 'super_admin_2fa_success' : 'admin_2fa_success', $user, [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'portal' => $portal,
                'role' => $user->primaryRoleName(),
            ]);

            $token = $user->createToken('auth_token', [$ability])->plainTextToken;
            $redirectTo = $user->resolveDashboardPath();

            return response()->json([
                'success' => true,
                'message' => 'Double authentification réussie ! Bienvenue sur E-Mobilier.',
                'data' => [
                    'user' => $this->formatUserResponse($user),
                    'token' => $token,
                    'token_type' => 'Bearer',
                    'redirect_to' => $redirectTo,
                ],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[OTP_VERIFY_ERROR] ' . $e->getMessage(), ['exception' => $e::class]);

            return response()->json([
                'success' => false,
                'message' => 'Une erreur est survenue lors de la vérification du code OTP.',
            ], 500);
        }
    }

    /**
     * Renvoi d'un nouveau code OTP pour le portail classique.
     */
    #[OA\Post(
        path: "/api/authentification/renvoyer-otp",
        summary: "Renvoyer otp2 fa (/api/authentification/renvoyer-otp)",
        tags: ["Authentification & Profil"],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    #[OA\Post(
        path: "/api/login/renvoyer-otp",
        summary: "Renvoyer otp2 fa (/api/login/renvoyer-otp)",
        tags: ["Authentification & Profil"],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    public function renvoyerOtp2Fa(Request $request): JsonResponse
    {
        return $this->handleResendOtp2Fa($request, 'regular');
    }

    /**
     * Renvoi d'un nouveau code OTP pour le portail Super Administrateur.
     */
    #[OA\Post(
        path: "/api/super-admin/login/renvoyer-otp",
        summary: "Super admin renvoyer otp2 fa (/api/super-admin/login/renvoyer-otp)",
        tags: ["Authentification & Profil"],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
        ]
    )]
    public function superAdminRenvoyerOtp2Fa(Request $request): JsonResponse
    {
        return $this->handleResendOtp2Fa($request, 'super_admin');
    }

    /**
     * Renvoi centralisé du code OTP avec vérification du portail.
     */
    protected function handleResendOtp2Fa(Request $request, string $portal): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'two_factor_token' => 'required|string',
        ], [
            'two_factor_token.required' => 'Le jeton de session de double authentification est requis.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        try {
            $token = (string) $request->input('two_factor_token');
            $user = User::where('two_factor_token', $token)->first();

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Session de double authentification introuvable ou expirée.',
                ], 401);
            }

            $user->refreshRoleState();

            if ($portal === 'super_admin' && ! $user->isSuperAdmin()) {
                return response()->json([
                    'success' => false,
                    'code' => 'SUPER_ADMIN_ONLY',
                    'message' => 'Accès refusé. Portail réservé au Super Administrateur.',
                ], 403);
            }

            if ($portal === 'regular' && $user->isSuperAdmin()) {
                return response()->json([
                    'success' => false,
                    'code' => 'SUPER_ADMIN_PORTAL_REQUIRED',
                    'message' => 'Veuillez utiliser le portail Super Administrateur (/super-admin/login).',
                ], 403);
            }

            $codeOtp = $user->generateTwoFactorOtp($user->two_factor_token);

            try {
                app(MultiChannelNotificationService::class)->notifierOtpConnexionAdmin($user, $codeOtp);
            } catch (\Throwable $e) {
                Log::error('[2FA_OTP_RESEND_ERROR] ' . $e->getMessage());
            }

            AuditService::log('admin_2fa_otp_resend', $user, [
                'admin_id' => $user->id,
                'email' => $user->email,
                'portal' => $portal,
            ]);

            $responsePayload = [
                'success' => true,
                'message' => 'Un nouveau code OTP a été expédié avec succès.',
                'data' => [
                    'two_factor_token' => $user->two_factor_token,
                    'destination_masquee' => $this->maskDestination($user),
                    'expires_in' => ((int) config('emobilier.admin_2fa_otp_ttl_minutes', 5)) * 60,
                ],
            ];

            if (app()->environment(['local', 'testing'])) {
                $responsePayload['data']['test_otp_code'] = $codeOtp;
            }

            return response()->json($responsePayload, 200);
        } catch (\Throwable $e) {
            Log::error('[OTP_RESEND_ERROR] ' . $e->getMessage(), ['exception' => $e::class]);

            return response()->json([
                'success' => false,
                'message' => 'Une erreur est survenue lors du renvoi du code OTP.',
            ], 500);
        }
    }

    /**
     * Déconnexion sécurisée de l'utilisateur authentifié (révocation du token + invalidation de session).
     */
    #[OA\Post(
        path: "/api/deconnexion",
        summary: "Deconnexion (/api/deconnexion)",
        tags: ["Authentification & Profil"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    #[OA\Post(
        path: "/api/user/logout",
        summary: "Deconnexion (/api/user/logout)",
        tags: ["Authentification & Profil"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function deconnexion(Request $request): JsonResponse
    {
        return $this->handleLogout($request, false);
    }

    /**
     * Déconnexion sécurisée dédiée au Super Administrateur.
     */
    #[OA\Post(
        path: "/api/super-admin/logout",
        summary: "Super admin deconnexion (/api/super-admin/logout)",
        tags: ["Authentification & Profil"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function superAdminDeconnexion(Request $request): JsonResponse
    {
        return $this->handleLogout($request, true);
    }

    /**
     * Invalidation complète du jeton Sanctum et de la session HTTP éventuelle.
     */
    protected function handleLogout(Request $request, bool $isSuperAdminPortal): JsonResponse
    {
        try {
            $user = $request->user();
            $wasSuperAdmin = $isSuperAdminPortal;

            if ($user) {
                $user->refreshRoleState();
                $wasSuperAdmin = $isSuperAdminPortal || $user->isSuperAdmin();

                $currentToken = $user->currentAccessToken();
                if ($currentToken && method_exists($currentToken, 'delete')) {
                    $currentToken->delete();
                }

                $user->clearTwoFactorOtp();

                AuditService::log($wasSuperAdmin ? 'super_admin_logout' : 'user_logout', $user, [
                    'user_id' => $user->id,
                    'ip' => $request->ip(),
                    'portal' => $wasSuperAdmin ? 'super_admin' : 'regular',
                ]);
            }

            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return response()->json([
                'success' => true,
                'message' => 'Déconnexion réussie.',
                'redirect_to' => $wasSuperAdmin ? '/super-admin/login' : '/login',
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[LOGOUT_ERROR] ' . $e->getMessage(), ['exception' => $e::class]);

            return response()->json([
                'success' => false,
                'message' => 'Une erreur est survenue lors de la déconnexion.',
            ], 500);
        }
    }

    /**
     * Espace d'accueil résolu pour un utilisateur classique authentifié (excluant Super Admin).
     */
    #[OA\Get(
        path: "/api/user/space",
        summary: "Regular user space (/api/user/space)",
        tags: ["Authentification & Profil"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function regularUserSpace(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Non authentifié.',
                'redirect_to' => '/login',
            ], 401);
        }

        $user->refreshRoleState();

        return response()->json([
            'success' => true,
            'data' => [
                'user' => $this->formatUserResponse($user),
                'redirect_to' => $user->resolveDashboardPath(),
                'portal' => 'regular',
            ],
        ], 200);
    }

    /**
     * Récupération du profil de l'utilisateur connecté (avec relecture fraîche des rôles BDD).
     */
    #[OA\Get(
        path: "/api/profil",
        summary: "Profil (/api/profil)",
        tags: ["Authentification & Profil"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    #[OA\Get(
        path: "/api/super-admin/me",
        summary: "Profil (/api/super-admin/me)",
        tags: ["Authentification & Profil"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    #[OA\Get(
        path: "/api/user/me",
        summary: "Profil (/api/user/me)",
        tags: ["Authentification & Profil"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function profil(Request $request): JsonResponse
    {
        try {
            $user = $request->user();

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Non authentifié.',
                ], 401);
            }

            $user->refreshRoleState();

            return response()->json([
                'success' => true,
                'data' => [
                    'user' => $this->formatUserResponse($user),
                ],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[PROFIL_ERROR] ' . $e->getMessage(), ['exception' => $e::class]);

            return response()->json([
                'success' => false,
                'message' => 'Une erreur est survenue lors de la récupération du profil.',
            ], 500);
        }
    }

    /**
     * Mise à jour des informations de profil (nom, prénom, téléphone, e-mail).
     */
    #[OA\Put(
        path: "/api/profil",
        summary: "Update profil (/api/profil)",
        tags: ["Authentification & Profil"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function updateProfil(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Non authentifié.'], 401);
        }

        // Normalisation du téléphone si fourni (supporte 'telephone' ou 'phone')
        $input = $request->all();
        if (array_key_exists('phone', $input) && ! array_key_exists('telephone', $input)) {
            $input['telephone'] = $input['phone'];
        }
        if (isset($input['telephone']) && $input['telephone'] !== null) {
            $trimmedPhone = trim((string) $input['telephone']);
            $withoutSpaces = preg_replace('/\s+/', '', $trimmedPhone);
            if (preg_match('/^(\+229|00229|229)?01[0-9]{8}$/', $withoutSpaces)) {
                if (str_starts_with($withoutSpaces, '00229')) {
                    $withoutSpaces = '+229' . substr($withoutSpaces, 5);
                } elseif (str_starts_with($withoutSpaces, '229')) {
                    $withoutSpaces = '+' . $withoutSpaces;
                } elseif (! str_starts_with($withoutSpaces, '+')) {
                    $withoutSpaces = '+229' . $withoutSpaces;
                }
                $input['telephone'] = $withoutSpaces;
            } else {
                $input['telephone'] = $trimmedPhone;
            }
        }
        if (array_key_exists('email', $input)) {
            $trimmedEmail = trim((string) ($input['email'] ?? ''));
            $input['email'] = $trimmedEmail === '' ? null : strtolower($trimmedEmail);
        }
        if (isset($input['name'])) {
            $input['name'] = trim((string) $input['name']);
        }
        if (isset($input['prenom'])) {
            $input['prenom'] = trim((string) $input['prenom']);
        }

        $validator = Validator::make($input, [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:100', 'regex:/^[\p{L}\s\'\x{2019}-]+$/u'],
            'prenom' => ['sometimes', 'required', 'string', 'min:2', 'max:100', 'regex:/^[\p{L}\s\'\x{2019}-]+$/u'],
            'telephone' => [
                'sometimes',
                'required',
                'string',
                'max:30',
                'regex:/^(\+229|00229|229)?01[0-9]{8}$/',
                \Illuminate\Validation\Rule::unique('users', 'telephone')->ignore($user->id),
            ],
            'email' => [
                'sometimes',
                'nullable',
                'string',
                'email',
                'max:255',
                \Illuminate\Validation\Rule::unique('users', 'email')->ignore($user->id),
            ],
        ], [
            'name.min' => 'Le nom doit contenir au moins 2 caractères.',
            'name.regex' => 'Le nom ne doit contenir que des lettres, espaces, tirets ou apostrophes.',
            'prenom.min' => 'Le prénom doit contenir au moins 2 caractères.',
            'prenom.regex' => 'Le prénom ne doit contenir que des lettres, espaces, tirets ou apostrophes.',
            'telephone.required' => 'Le numéro de téléphone est obligatoire.',
            'telephone.regex' => 'Le numéro de téléphone béninois doit commencer par 01 et comporter 10 chiffres (ex: 0197001122).',
            'telephone.unique' => 'Ce numéro de téléphone est déjà utilisé par un autre compte.',
            'email.email' => 'Veuillez saisir une adresse e-mail valide.',
            'email.unique' => 'Cette adresse e-mail est déjà utilisée par un autre compte.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $user->update($validated);
        $user->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Profil mis à jour avec succès.',
            'data' => [
                'user' => $this->formatUserResponse($user),
            ],
        ], 200);
    }

    /**
     * Mise à jour de la photo de profil de l'utilisateur connecté.
     */
    #[OA\Post(
        path: "/api/profil/photo",
        summary: "Update photo profil (/api/profil/photo)",
        tags: ["Authentification & Profil"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function updatePhotoProfil(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Non authentifié.'], 401);
        }

        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
        ]);

        try {
            if ($user->photo_profil && \Illuminate\Support\Facades\Storage::disk('public')->exists($user->photo_profil)) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($user->photo_profil);
            }

            $path = $request->file('photo')->store('avatars', 'public');
            $user->update(['photo_profil' => $path]);
            $user->refresh();

            \App\Services\AuditService::log('profil_photo_modifiee', $user, [
                'photo_profil' => $path,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Photo de profil mise à jour avec succès.',
                'data' => [
                    'user' => $this->formatUserResponse($user),
                ],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[PHOTO_PROFIL_ERROR] ' . $e->getMessage(), ['exception' => $e::class]);

            return response()->json([
                'success' => false,
                'message' => 'Impossible de mettre à jour la photo de profil.',
            ], 500);
        }
    }

    /**
     * Suppression de la photo de profil de l'utilisateur connecté.
     */
    #[OA\Delete(
        path: "/api/profil/photo",
        summary: "Delete photo profil (/api/profil/photo)",
        tags: ["Authentification & Profil"],
        security: [["sanctum" => []]],
        responses: [
            new OA\Response(response: 200, description: "Succès"),
            new OA\Response(response: 401, description: "Non authentifié"),
        ]
    )]
    public function deletePhotoProfil(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Non authentifié.'], 401);
        }

        if ($user->photo_profil && \Illuminate\Support\Facades\Storage::disk('public')->exists($user->photo_profil)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($user->photo_profil);
        }

        $user->update(['photo_profil' => null]);
        $user->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Photo de profil supprimée.',
            'data' => [
                'user' => $this->formatUserResponse($user),
            ],
        ], 200);
    }

    /**
     * Formate les données de l'utilisateur pour le frontend.
     */
    protected function formatUserResponse(User $user): array
    {
        $roles = $user->getRoleNames()->values()->all();
        $primaryRole = $roles[0] ?? 'Client';

        $frontendRole = match ($primaryRole) {
            'Agent mobilier' => 'agent_immobilier',
            default => 'client_proprietaire',
        };

        $photoUrl = null;
        if (! empty($user->photo_profil)) {
            $photoUrl = str_starts_with($user->photo_profil, 'http')
                ? $user->photo_profil
                : url('storage/' . ltrim($user->photo_profil, '/'));
        }

        return [
            'id' => (string) $user->id,
            'name' => $user->fullName ?: trim("{$user->prenom} {$user->name}"),
            'nom' => $user->name,
            'prenom' => $user->prenom,
            'fullName' => $user->fullName ?: trim("{$user->prenom} {$user->name}"),
            'phone' => $user->telephone,
            'telephone' => $user->telephone,
            'email' => $user->email,
            'photo_profil' => $user->photo_profil,
            'photo_url' => $photoUrl,
            'role' => $frontendRole,
            'primary_role' => $user->primaryRoleName(),
            'roles' => $roles,
            'is_super_admin' => $user->isSuperAdmin(),
            'is_financial_owner' => $user->isFinancialOwner(),
            'redirect_to' => $user->resolveDashboardPath(),
            'statut' => $user->statut ?? 'actif',
            'zone_id' => $user->zone_id,
            'is_verifed' => (bool) $user->is_verifed,
            'balanceFifa' => 5000,
            'created_at' => $user->created_at,
        ];
    }

    /**
     * Masque les coordonnées de destination pour des raisons de confidentialité.
     */
    protected function maskDestination(User $user): string
    {
        if (! empty($user->telephone)) {
            $phone = trim($user->telephone);
            if (strlen($phone) >= 8) {
                return substr($phone, 0, 6) . '••••' . substr($phone, -2);
            }
            return substr($phone, 0, 3) . '••••';
        }

        if (! empty($user->email)) {
            $parts = explode('@', $user->email);
            $name = $parts[0];
            $domain = $parts[1] ?? 'e-mobilier.bj';
            $maskedName = strlen($name) > 2 ? substr($name, 0, 2) . '•••' : $name . '•';
            return "{$maskedName}@{$domain}";
        }

        return 'canal sécurisé interne';
    }
}
