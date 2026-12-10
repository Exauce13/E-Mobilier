<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Super Administrateur Principal (Root Owner Binding)
    |--------------------------------------------------------------------------
    |
    | Identité immuable du propriétaire légal et décisionnaire (MAGNIDE Justin).
    | Ce compte est sanctuarisé au niveau du noyau de sécurité : aucune API ne
    | peut altérer, rétrograder, suspendre ou supprimer ce profil.
    |
    */
    'super_admin_principal_email' => env('SUPER_ADMIN_PRINCIPAL_EMAIL', 'justin.magnide@e-mobilier.bj'),
    'super_admin_principal_secondary_email' => env('SUPER_ADMIN_PRINCIPAL_SECONDARY_EMAIL', 'admin.principal2@e-mobilier.bj'),
    'super_admin_principal_id' => env('SUPER_ADMIN_PRINCIPAL_ID', null),

    /*
    |--------------------------------------------------------------------------
    | Rôles du Système (RBAC)
    |--------------------------------------------------------------------------
    */
    'roles' => [
        'super_admin_principal' => 'Super Admin Principal',
        'super_admin_technique' => 'Super Admin Technique',
        'secretaire' => 'Secrétaire',
        'responsable_zone' => 'Responsable de zone',
        'client' => 'Client',
        'agent_mobilier' => 'Agent mobilier',
    ],

    /*
    |--------------------------------------------------------------------------
    | Paramètres de Sécurité & Anti-Contournement
    |--------------------------------------------------------------------------
    */
    'demasquage_default_ttl_minutes' => (int) env('DEMASQUAGE_DEFAULT_TTL_MINUTES', 120),
    'demasquage_max_ttl_minutes' => (int) env('DEMASQUAGE_MAX_TTL_MINUTES', 1440), // 24h

    /*
    |--------------------------------------------------------------------------
    | Passerelle de Paiement Agnostique & Coffre-Fort Financier (Phase 3)
    |--------------------------------------------------------------------------
    */
    'payment_gateway' => env('PAYMENT_GATEWAY', 'kkiapay'),

    'beneficiaire_officiel' => [
        'titulaire' => 'MAGNIDE JUSTIN - E-MOBILIER SARL',
        'mobile_money' => env('COMPANY_BENEFICIARY_MOMO', '+229 97 00 00 01'),
        'rib_bancaire' => env('COMPANY_BENEFICIARY_RIB', 'BJ063 01001 00000000000 45'),
    ],

    'payout_otp_ttl_minutes' => (int) env('PAYOUT_OTP_TTL_MINUTES', 3),
    'payout_max_otp_attempts' => (int) env('PAYOUT_MAX_OTP_ATTEMPTS', 3),

    /*
    |--------------------------------------------------------------------------
    | Double Authentification (2FA OTP) pour les Rôles Administrateurs
    |--------------------------------------------------------------------------
    |
    | Tout compte possédant un rôle d'administration (Super Admin Principal,
    | Super Admin Technique, Secrétaire, Responsable de zone ou Admin)
    | nécessite une validation de code OTP à usage unique pour se connecter.
    |
    */
    'admin_2fa_otp_ttl_minutes' => (int) env('ADMIN_2FA_OTP_TTL_MINUTES', 5),
    'admin_2fa_max_otp_attempts' => (int) env('ADMIN_2FA_MAX_OTP_ATTEMPTS', 3),

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting des Connexions (Échecs d'authentification + Anti-Flood HTTP)
    |--------------------------------------------------------------------------
    |
    | Seules les tentatives échouées incrémentent le compteur de verrouillage
    | (remis à zéro dès qu'une connexion réussit). Le plafond HTTP protège en
    | amont contre le flood brut sans bloquer les connexions légitimes.
    |
    */
    'auth_rate_limit' => [
        'regular_max_failed_attempts' => (int) env('AUTH_REGULAR_MAX_ATTEMPTS', 5),
        'regular_decay_seconds' => (int) env('AUTH_REGULAR_DECAY_SECONDS', 60),
        'regular_http_per_minute' => (int) env('AUTH_REGULAR_HTTP_PER_MINUTE', 30),

        'super_admin_max_failed_attempts' => (int) env('AUTH_SUPER_ADMIN_MAX_ATTEMPTS', 5),
        'super_admin_decay_seconds' => (int) env('AUTH_SUPER_ADMIN_DECAY_SECONDS', 300),
        'super_admin_http_per_minute' => (int) env('AUTH_SUPER_ADMIN_HTTP_PER_MINUTE', 20),

        'otp_http_per_minute' => (int) env('AUTH_OTP_HTTP_PER_MINUTE', 15),
    ],

    'tarifs_officiels' => [
        'visite' => 500,
        'deblocage_coordonnees' => 50,
        'post_client' => 500,
        'post_agent' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Fuseau horaire métier & Rappels automatiques des visites
    |--------------------------------------------------------------------------
    |
    | Le stockage en base reste en UTC ; le fuseau métier (Africa/Porto-Novo)
    | est utilisé pour l'interprétation et l'affichage des heures locales.
    |
    */
    'business_timezone' => env('APP_BUSINESS_TIMEZONE', 'Africa/Porto-Novo'),

    'visit_reminders' => [
        'stale_queued_minutes' => (int) env('VISIT_REMINDER_STALE_QUEUED_MINUTES', 5),
        'max_attempts' => (int) env('VISIT_REMINDER_MAX_ATTEMPTS', 3),
        'require_paid_fee' => (bool) env('VISIT_REMINDER_REQUIRE_PAID_FEE', false),
    ],
];

