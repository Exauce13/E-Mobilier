<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Activation centralisée des paiements
    |--------------------------------------------------------------------------
    |
    | Contrôle globalement l'activation ou la désactivation de tous les
    | mécanismes de paiement (publication, visites, déblocage de coordonnées,
    | retraits / payouts, passerelles Kkiapay / FedaPay et webhooks financiers).
    |
    | Lorsque PAYMENTS_ENABLED=false :
    | - Aucune transaction réelle ou sandbox ne peut être initiée.
    | - Aucune donnée financière ou historique existant n'est supprimé.
    | - Les fonctionnalités métier principales restent accessibles sans paiement.
    |
    */
    'enabled' => filter_var(env('PAYMENTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'disabled_message' => env(
        'PAYMENTS_DISABLED_MESSAGE',
        'Les paiements sont temporairement indisponibles sur la plateforme.'
    ),
];
