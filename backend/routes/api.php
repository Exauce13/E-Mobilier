<?php

use App\Http\Controllers\Api\Admin\AdminUserController;
use App\Http\Controllers\Api\Admin\AgentKycController;
use App\Http\Controllers\Api\Admin\AuditLogController;
use App\Http\Controllers\Api\Admin\CatalogModerationController;
use App\Http\Controllers\Api\Admin\DemandeClientAdminController;
use App\Http\Controllers\Api\Admin\DemasquageController;
use App\Http\Controllers\Api\Admin\LegalDocumentController;
use App\Http\Controllers\Api\Admin\OperationalMetricsController;
use App\Http\Controllers\Api\Admin\PlatformSettingController;
use App\Http\Controllers\Api\Admin\SearchRequestMatchingController;
use App\Http\Controllers\Api\Admin\SecurityAlertController;
use App\Http\Controllers\Api\Admin\SuperAdminDashboardController;
use App\Http\Controllers\Api\Admin\SuperAdminSupervisionController;
use App\Http\Controllers\Api\Admin\SystemHealthController;
use App\Http\Controllers\Api\Admin\VisitOperationalController;
use App\Http\Controllers\Api\Admin\VisiteAdminController;
use App\Http\Controllers\Api\Admin\VueDemandeClient;
use App\Http\Controllers\Api\Admin\ZoneController;
use App\Http\Controllers\Api\Client\PosteController;
use App\Http\Controllers\Api\Client\PosteRechercheController;
use App\Http\Controllers\Api\Client\PropertyDocumentController;
use App\Http\Controllers\Api\Client\PropertyInquiryController;
use App\Http\Controllers\Api\Client\VisitController;
use App\Http\Controllers\Api\Finance\FinancialNotificationAuditController;
use App\Http\Controllers\Api\Finance\FinancialSecurityController;
use App\Http\Controllers\Api\Finance\FinancialVaultController;
use App\Http\Controllers\Api\Finance\PaymentController;
use App\Http\Controllers\Api\Finance\TechWebhookHealthController;
use App\Http\Controllers\Api\Notification\DeviceTokenController;
use App\Http\Controllers\Api\Notification\NotificationInterneController;
use App\Http\Controllers\Api\Tech\TechNotificationLogController;
use App\Http\Controllers\Api\InscriptionController;
use App\Http\Controllers\Api\KkiapayController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes - E-Mobilier
|--------------------------------------------------------------------------
*/

// =========================================================================
// GROUPE PUBLIC : PORTAILS DE CONNEXION SÉPARÉS (RATE LIMITING ACTIVÉ)
// =========================================================================

// Portail Utilisateurs Classiques (Secrétaire, Chef de zone, Agent, Client, etc.)
Route::post('/inscription', [InscriptionController::class, 'inscription'])
    ->middleware('throttle:auth-login');
Route::post('/login', [InscriptionController::class, 'authentification'])
    ->middleware('throttle:auth-login');
Route::post('/authentification', [InscriptionController::class, 'authentification'])
    ->middleware('throttle:auth-login');
Route::post('/login/verifier-otp', [InscriptionController::class, 'verifierOtp2Fa'])
    ->middleware('throttle:auth-otp');
Route::post('/authentification/verifier-otp', [InscriptionController::class, 'verifierOtp2Fa'])
    ->middleware('throttle:auth-otp');
Route::post('/login/renvoyer-otp', [InscriptionController::class, 'renvoyerOtp2Fa'])
    ->middleware('throttle:auth-otp');
Route::post('/authentification/renvoyer-otp', [InscriptionController::class, 'renvoyerOtp2Fa'])
    ->middleware('throttle:auth-otp');

// Portail Super Administrateur EXCLUSIF (/super-admin/login)
Route::prefix('super-admin')->group(function () {
    Route::post('/login', [InscriptionController::class, 'superAdminLogin'])
        ->middleware('throttle:super-admin-login');
    Route::post('/login/verifier-otp', [InscriptionController::class, 'superAdminVerifierOtp2Fa'])
        ->middleware('throttle:auth-otp');
    Route::post('/login/renvoyer-otp', [InscriptionController::class, 'superAdminRenvoyerOtp2Fa'])
        ->middleware('throttle:auth-otp');
});

// Webhook public Kkiapay / passerelle agnostique (appelé par les serveurs de paiement)
Route::post('/kkiapay/webhook', [PaymentController::class, 'webhook']);
Route::post('/paiements/webhook/{gateway?}', [PaymentController::class, 'webhook']);

// Fil d'actualité public des biens immobiliers publiés et consultation publique d'une fiche
Route::get('/proprietes', [PosteController::class, 'filActualite']);
Route::get('/fil-actualite', [PosteController::class, 'filActualite']);
Route::get('/proprietes/{id}', [PosteController::class, 'show'])->whereNumber('id');
Route::get('/proprietes/{propertyId}/documents', [PropertyDocumentController::class, 'index'])->whereNumber('propertyId');
Route::get('/proprietes/{propertyId}/documents/{documentId}/download', [PropertyDocumentController::class, 'download'])
    ->whereNumber('propertyId')
    ->whereNumber('documentId');
Route::post('/proprietes/{propertyId}/documents/{documentId}/signed-url', [PropertyDocumentController::class, 'signedUrl'])
    ->whereNumber('propertyId')
    ->whereNumber('documentId');
Route::get('/proprietes/{propertyId}/documents/{documentId}/signed-download', [PropertyDocumentController::class, 'signedDownload'])
    ->whereNumber('propertyId')
    ->whereNumber('documentId')
    ->name('api.proprietes.documents.signed-download')
    ->middleware('signed');

// Demandes d'actions sur biens (visite, rendez-vous, contact) & formulaire client
Route::post('/inquiries', [PropertyInquiryController::class, 'store']);
Route::post('/proprietes/{propertyIdParam}/inquiries', [PropertyInquiryController::class, 'store'])->whereNumber('propertyIdParam');

// Conformité légale publique : consultation de la version active des CGU
Route::get('/cgu/courante', [LegalDocumentController::class, 'cguCourante']);

// Configuration publique dynamique (tarifs officiels, contacts, identité)
Route::get('/public/config', [PlatformSettingController::class, 'publicConfig']);

// Routes protégées par token Sanctum et compte actif
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    // =========================================================================
    // GROUPE PROTÉGÉ SUPER ADMINISTRATEUR (/api/super-admin/*)
    // =========================================================================
    Route::prefix('super-admin')->middleware('super_admin')->group(function () {
        Route::get('/dashboard', [SuperAdminDashboardController::class, 'dashboard']);
        Route::get('/me', [InscriptionController::class, 'profil']);
        Route::post('/logout', [InscriptionController::class, 'superAdminDeconnexion']);
    });

    // =========================================================================
    // GROUPE PROTÉGÉ UTILISATEURS CLASSIQUES (/api/user/* - exclut Super Admin)
    // =========================================================================
    Route::prefix('user')->middleware('regular_user')->group(function () {
        Route::get('/space', [InscriptionController::class, 'regularUserSpace']);
        Route::get('/me', [InscriptionController::class, 'profil']);
        Route::post('/logout', [InscriptionController::class, 'deconnexion']);
    });

    // Profil et compte utilisateur commun
    Route::get('/profil', [InscriptionController::class, 'profil']);
    Route::put('/profil', [InscriptionController::class, 'updateProfil']);
    Route::post('/profil/photo', [InscriptionController::class, 'updatePhotoProfil']);
    Route::delete('/profil/photo', [InscriptionController::class, 'deletePhotoProfil']);
    Route::post('/deconnexion', [InscriptionController::class, 'deconnexion']);
    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    // Configuration et exécution de paiement Kkiapay / Passerelle agnostique (contrôle centralisé PAYMENTS_ENABLED)
    Route::middleware('payments.enabled')->group(function () {
        Route::get('/kkiapay/config', [KkiapayController::class, 'config']);
        Route::post('/kkiapay/verify', [PaymentController::class, 'verify']);
        Route::post('/paiements/initier', [PaymentController::class, 'initier']);
        Route::post('/paiements/verifier', [PaymentController::class, 'verify']);
        Route::post('/paiements/{ref}/annuler', [PaymentController::class, 'annuler']);
    });

    // Consultation en lecture seule de l'historique des paiements (toujours préservée)
    Route::get('/mes-paiements', [PaymentController::class, 'mesPaiements']);
    Route::get('/paiements/{ref}/statut', [PaymentController::class, 'statut']);
    Route::get('/paiements/{ref}/recu', [PaymentController::class, 'recu']);

    // Gestion des propriétés et annonces (Client, Agent mobilier, Admin, Super Admins, Secrétaire, Responsable de zone)
    Route::middleware('role:Client|Agent mobilier|Admin|Super Admin Principal|Super Admin Technique|Secrétaire|Responsable de zone')->group(function () {
        Route::get('/mes-proprietes', [PosteController::class, 'mesProprietes']);
        Route::post('/proprietes', [PosteController::class, 'posteProprietes']);
        Route::post('/poste-proprietes', [PosteController::class, 'posteProprietes']);
        Route::match(['put', 'patch', 'post'], '/proprietes/{id}', [PosteController::class, 'update']);
        Route::post('/proprietes/{id}/resoumettre', [PosteController::class, 'resoumettre'])
            ->whereNumber('id');
        Route::get('/proprietes/{id}/moderation-historique', [PosteController::class, 'moderationHistorique'])
            ->whereNumber('id');
        Route::delete('/proprietes/{id}', [PosteController::class, 'destroy']);

        // Gestion documentaire sécurisée post-publication (ajout, remplacement, suppression)
        Route::post('/proprietes/{propertyId}/documents', [PropertyDocumentController::class, 'store'])
            ->whereNumber('propertyId');
        Route::match(['put', 'patch', 'post'], '/proprietes/{propertyId}/documents/{documentId}', [PropertyDocumentController::class, 'replace'])
            ->whereNumber('propertyId')
            ->whereNumber('documentId');
        Route::delete('/proprietes/{propertyId}/documents/{documentId}', [PropertyDocumentController::class, 'destroy'])
            ->whereNumber('propertyId')
            ->whereNumber('documentId');

        // Déblocage des détails et coordonnées du bien (paiement bloqué si PAYMENTS_ENABLED=false)
        Route::middleware('payments.enabled')->group(function () {
            Route::post('/proprietes/{id}/debloquer', [PosteController::class, 'debloquerDetails']);
            Route::post('/proprietes/{id}/payer-vue', [PosteController::class, 'debloquerDetails']);
        });

        // Suivi des demandes sortantes (Client/Agent/Admin)
        Route::get('/mes-inquiries', [PropertyInquiryController::class, 'mesDemandes']);
    });

    // Tableau de bord Agent mobilier (strictement interdit aux Clients propriétaires)
    Route::middleware('role:Agent mobilier|Admin|Super Admin Principal')->group(function () {
        Route::get('/agent/dashboard', [PropertyInquiryController::class, 'agentDashboard']);
    });

    // Mise à jour statut d'une inquiry (Admin / Agent / Demandeur)
    Route::middleware('role:Client|Agent mobilier|Admin|Super Admin Principal|Super Admin Technique|Secrétaire')->group(function () {
        Route::patch('/inquiries/{id}/statut', [PropertyInquiryController::class, 'updateStatut']);
    });

    // Demandes de visites physiques (500 FCFA obligatoires) - Client, Agent mobilier et Admin
    Route::middleware('role:Client|Agent mobilier|Admin')->group(function () {
        Route::get('/mes-visites', [VisitController::class, 'mesVisites']);
        Route::get('/visites', [VisitController::class, 'mesVisites']);
        Route::post('/visites', [VisitController::class, 'demandeVisite']);
        Route::post('/demande-visite', [VisitController::class, 'demandeVisite']);
        Route::get('/visites/{id}', [VisitController::class, 'show']);
        Route::post('/visites/{id}/annuler', [VisitController::class, 'annulerVisite']);
    });

    // Gestion des demandes de recherche de biens (Client et Admin)
    Route::middleware('role:Client|Admin')->group(function () {
        Route::get('/mes-demandes-recherche', [PosteRechercheController::class, 'mesDemandes']);
        Route::get('/demandes-recherche', [PosteRechercheController::class, 'mesDemandes']);
        Route::post('/demandes-recherche', [PosteRechercheController::class, 'posteDemandeRecherche']);
        Route::post('/poste-demande-recherche', [PosteRechercheController::class, 'posteDemandeRecherche']);
        Route::get('/demandes-recherche/{id}', [PosteRechercheController::class, 'show']);
        Route::match(['put', 'patch', 'post'], '/demandes-recherche/{id}', [PosteRechercheController::class, 'modifierDemande']);
        Route::delete('/demandes-recherche/{id}', [PosteRechercheController::class, 'supprimerDemande']);
    });

    // =========================================================================
    // PHASE 2 : ANTI-CONTOURNEMENT, MASQUAGE DYNAMIQUE & DÉMASQUAGE (TTL)
    // =========================================================================

    // Consultation des demandes clients & visites (Masquage dynamique + Portée par zone)
    Route::middleware(['role:Super Admin Principal|Super Admin Technique|Secrétaire|Responsable de zone|Admin', 'charte.signed'])->group(function () {
        Route::get('/admin/demandes-clients', [DemandeClientAdminController::class, 'index']);
        Route::get('/admin/toutes-les-demandes', [DemandeClientAdminController::class, 'index']);
        Route::get('/admin/demandes-clients/{id}', [DemandeClientAdminController::class, 'show']);
        Route::get('/admin/demandes-clients/{id}/historique', [DemandeClientAdminController::class, 'historique']);
        Route::get('/admin/visites-demandes/agents', [DemandeClientAdminController::class, 'operationalAgents']);

        Route::get('/admin/visites', [VisiteAdminController::class, 'index']);
        Route::get('/admin/visites/{id}', [VisiteAdminController::class, 'show']);
        Route::get('/admin/visites/{id}/historique', [VisiteAdminController::class, 'historique']);
        Route::patch('/admin/visites/{id}/statut', [VisiteAdminController::class, 'updateStatut']);

        // Consultation unitaire tracée des coordonnées (Vérification TTL stricte now < expires_at)
        Route::get('/admin/dossiers/{type}/{id}/coordonnees', [DemasquageController::class, 'coordonnees']);
    });

    // Affectation de zone pour les visites (Super Admins et Secrétaire)
    Route::middleware(['role:Super Admin Principal|Super Admin Technique|Secrétaire|Admin', 'charte.signed'])->group(function () {
        Route::post('/admin/visites/{id}/assigner-zone', [VisiteAdminController::class, 'assignerZone']);
    });

    // Workflow de demande de démasquage (Secrétaire et Responsable de zone)
    Route::middleware(['role:Secrétaire|Responsable de zone|Admin', 'charte.signed'])->group(function () {
        Route::post('/admin/demasquages/demander', [DemasquageController::class, 'demander']);
        Route::get('/admin/demasquages/mes-demandes', [DemasquageController::class, 'mesDemandes']);
    });

    // Arbitrage des démasquages de coordonnées clients & Centre de Supervision (Super Admin Principal uniquement)
    Route::middleware('super_admin_principal')->group(function () {
        Route::get('/admin/dashboard/super-admin', [SuperAdminDashboardController::class, 'overview']);
        Route::get('/admin/demasquages/en-attente', [DemasquageController::class, 'enAttente']);
        Route::post('/admin/demasquages/{id}/approuver', [DemasquageController::class, 'approuver']);
        Route::post('/admin/demasquages/{id}/refuser', [DemasquageController::class, 'refuser']);
        Route::post('/admin/demasquages/{id}/revoquer', [DemasquageController::class, 'revoquer']);
    });

    // =========================================================================
    // SECTION 4 : LES 5 BRIQUES OPÉRATIONNELLES (CŒUR MÉTIER IMMOBILIER)
    // =========================================================================

    // BRIQUE A : Modération du Catalogue & Audit des Titres Fonciers
    Route::middleware(['role:Super Admin Principal|Super Admin Technique|Secrétaire|Responsable de zone|Admin', 'charte.signed'])->group(function () {
        Route::get('/admin/proprietes', [CatalogModerationController::class, 'index']);
        Route::get('/admin/proprietes/en-attente', [CatalogModerationController::class, 'enAttente']);
        Route::post('/admin/proprietes/{id}/marquer-conclu', [CatalogModerationController::class, 'marquerConclu']);
    });
    Route::middleware(['role:Super Admin Principal|Super Admin Technique|Secrétaire|Admin', 'charte.signed'])->group(function () {
        Route::post('/admin/proprietes/{id}/valider', [CatalogModerationController::class, 'valider']);
        Route::post('/admin/proprietes/{id}/rejeter', [CatalogModerationController::class, 'rejeter']);
        Route::get('/admin/proprietes/{id}/documents', [CatalogModerationController::class, 'documents']);
    });

    // BRIQUE B : Cycle Opérationnel des Visites Terrain & Comptes-Rendus
    Route::middleware(['role:Super Admin Principal|Super Admin Technique|Secrétaire|Responsable de zone|Admin', 'charte.signed'])->group(function () {
        Route::post('/admin/visites/{id}/planifier', [VisitOperationalController::class, 'planifier']);
        Route::post('/admin/visites/{id}/compte-rendu', [VisitOperationalController::class, 'compteRendu']);
        Route::post('/admin/visites/{id}/cloturer', [VisitOperationalController::class, 'cloturer']);
        Route::post('/admin/visites/{id}/escalader-offre', [VisitOperationalController::class, 'escaladerOffre']);
    });

    // BRIQUE C : Gestion des Demandes de Recherche & Moteur de Matching
    Route::middleware(['role:Super Admin Principal|Super Admin Technique|Secrétaire|Responsable de zone|Admin', 'charte.signed'])->group(function () {
        Route::post('/admin/demandes-clients/{id}/prendre-en-charge', [SearchRequestMatchingController::class, 'prendreEnCharge']);
        Route::get('/admin/demandes-clients/{id}/matching-biens', [SearchRequestMatchingController::class, 'matchingBiens']);
        Route::post('/admin/demandes-clients/{id}/associer-bien', [SearchRequestMatchingController::class, 'associerBien']);
        Route::post('/admin/demandes-clients/{id}/cloturer', [SearchRequestMatchingController::class, 'cloturer']);
    });

    // BRIQUE D : Agrément, Contrôle & KYC des Agents Mobiliers
    Route::middleware(['role:Super Admin Principal|Super Admin Technique|Secrétaire|Admin', 'charte.signed'])->group(function () {
        Route::get('/admin/agents-mobiliers', [AgentKycController::class, 'index']);
        Route::get('/admin/agents-mobiliers/{id}/dossier', [AgentKycController::class, 'dossier']);
        Route::post('/admin/agents-mobiliers/{id}/approuver', [AgentKycController::class, 'approuver']);
        Route::post('/admin/agents-mobiliers/{id}/suspendre', [AgentKycController::class, 'suspendre']);
    });

    // BRIQUE E : Tableaux de Bord de Performance Opérationnelle (Non-Financiers)
    Route::middleware(['role:Super Admin Principal|Secrétaire|Admin', 'charte.signed'])->group(function () {
        Route::get('/admin/metriques/operations-globales', [OperationalMetricsController::class, 'operationsGlobales']);
    });
    Route::middleware(['role:Super Admin Principal|Super Admin Technique|Secrétaire|Responsable de zone|Admin', 'charte.signed'])->group(function () {
        Route::get('/admin/metriques/zone-performance', [OperationalMetricsController::class, 'zonePerformance']);
    });

    // =========================================================================
    // PHASE 1 : FONDATIONS RBAC, GOUVERNANCE, ZONES & CONFORMITÉ LÉGALE
    // =========================================================================

    // Consultation des zones géographiques (Accessible à tous les profils administrateurs)
    Route::middleware('role:Super Admin Principal|Super Admin Technique|Secrétaire|Responsable de zone|Admin')->group(function () {
        Route::get('/admin/zones', [ZoneController::class, 'index']);
        Route::get('/admin/zones/{id}/chefs-de-zone', [ZoneController::class, 'chefsDeZone']);
    });

    // Signature obligatoire de la Charte de Non-Contournement (Secrétaire, Responsable de zone)
    Route::middleware('role:Secrétaire|Responsable de zone|Admin')->group(function () {
        Route::post('/admin/charte/signer', [LegalDocumentController::class, 'signerCharte']);
    });

    // Administration Globale & Système (Super Administrateurs : Principal et Technique)
    Route::middleware('super_admin')->group(function () {
        // Centre de supervision globale Super Admin (publications, visites, recherches & notifications catégorisées)
        Route::get('/super-admin/supervision/notifications', [SuperAdminSupervisionController::class, 'notifications']);
        Route::get('/super-admin/supervision/publications/{id}', [SuperAdminSupervisionController::class, 'showPublication']);
        Route::get('/super-admin/supervision/visites/{id}', [SuperAdminSupervisionController::class, 'showVisite']);
        Route::get('/super-admin/supervision/demandes/{id}', [SuperAdminSupervisionController::class, 'showDemande']);

        // Gestion des zones géographiques
        Route::post('/admin/zones', [ZoneController::class, 'store']);
        Route::patch('/admin/zones/{id}', [ZoneController::class, 'update']);

        // Gestion des utilisateurs et rôles (Anti-escalade & sanctuarisation)
        Route::get('/admin/utilisateurs', [AdminUserController::class, 'index']);
        Route::post('/admin/utilisateurs', [AdminUserController::class, 'store']);
        Route::patch('/admin/utilisateurs/{id}/role-zone', [AdminUserController::class, 'updateRoleZone']);
        Route::post('/admin/utilisateurs/{id}/statut', [AdminUserController::class, 'updateStatut']);

        // Publication de nouvelles versions de documents légaux
        Route::post('/admin/cgu', [LegalDocumentController::class, 'publierDocument']);

        // Paramètres administrables de la plateforme (tarifs/finance verrouillés sur isFinancialOwner)
        Route::get('/admin/settings', [PlatformSettingController::class, 'index']);
        Route::patch('/admin/settings', [PlatformSettingController::class, 'update']);

        // Journal d'audit de sécurité (Filtrage automatique hors finance pour Tech)
        Route::get('/admin/audit-logs', [AuditLogController::class, 'index']);

        // Diagnostic de santé et de charge de l'infrastructure
        Route::get('/tech/system-health', [SystemHealthController::class, 'health']);

        // Moniteur technique des webhooks de paiement (Métadonnées seules, zéro finance)
        Route::get('/tech/webhooks/health', [TechWebhookHealthController::class, 'health']);

        // PHASE 4 : Journal technique des canaux d'envoi & relance DLQ (Zéro finance)
        Route::get('/tech/notifications/logs', [TechNotificationLogController::class, 'index']);
        Route::post('/tech/notifications/{id}/relancer', [TechNotificationLogController::class, 'relancer']);

        // PHASE 5 : Révocation d'urgence des démasquages & Journal des alertes de sécurité
        Route::post('/admin/securite/revoquer-tous-demasquages', [SecurityAlertController::class, 'revoquerTousDemasquages']);
        Route::get('/admin/securite/alertes', [SecurityAlertController::class, 'alertes']);
    });

    // =========================================================================
    // PHASE 3 : COFFRE-FORT FINANCIER & RETRAITS (MAGNIDE Justin UNIQUEMENT)
    // =========================================================================
    Route::middleware('financial_owner')->group(function () {
        Route::get('/finance/tableau-de-bord', [FinancialVaultController::class, 'tableauDeBord']);
        Route::get('/finance/transactions', [FinancialVaultController::class, 'transactions']);
        Route::get('/finance/transactions/export', [FinancialVaultController::class, 'export']);
        Route::get('/finance/webhooks', [FinancialVaultController::class, 'webhooks']);
        Route::get('/finance/retraits', [FinancialVaultController::class, 'retraits']);

        // Décaissement (Payout) sécurisé par OTP vers compte officiel (bloqué si PAYMENTS_ENABLED=false)
        Route::middleware('payments.enabled')->group(function () {
            Route::post('/finance/retraits/initier', [FinancialVaultController::class, 'initierRetrait']);
            Route::post('/finance/retraits/{id}/confirmer-otp', [FinancialVaultController::class, 'confirmerOtp']);
        });
        Route::post('/finance/retraits/{id}/annuler', [FinancialVaultController::class, 'annulerRetrait']);

        // PHASE 4 : Journal exhaustif des notifications financières expédiées (Justin MAGNIDE UNIQUEMENT)
        Route::get('/finance/notifications/audit', [FinancialNotificationAuditController::class, 'index']);

        // PHASE 5 : Scellement Cryptographique (HMAC Hash Chaining) & Coupe-Circuit des Retraits
        Route::post('/finance/securite/verifier-integrite', [FinancialSecurityController::class, 'verifierIntegrite']);
        Route::post('/finance/securite/geler-retraits', [FinancialSecurityController::class, 'gelerRetraits']);
        Route::post('/finance/securite/degeler-retraits', [FinancialSecurityController::class, 'degelerRetraits']);
        Route::get('/finance/securite/statut', [FinancialSecurityController::class, 'statut']);
    });

    // =========================================================================
    // PHASE 4 : NOTIFICATIONS IN-APP & GESTION DES JETONS PUSH (Tous profils)
    // =========================================================================
    Route::post('/user/device-token', [DeviceTokenController::class, 'store']);
    Route::delete('/user/device-token', [DeviceTokenController::class, 'destroy']);
    Route::post('/device-token', [DeviceTokenController::class, 'store']); // Compatibilité

    Route::get('/notifications', [NotificationInterneController::class, 'index']);
    Route::post('/notifications/{id}/lire', [NotificationInterneController::class, 'lire']);
    Route::post('/notifications/tout-lire', [NotificationInterneController::class, 'toutLire']);
});


