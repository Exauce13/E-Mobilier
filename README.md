# E-Mobilier — Guide Produit & Design (README)

> **Plateforme d'intermédiation immobilière, foncière et d'hébergement sécurisée en République du Bénin.**
> Ce document est conçu pour fournir au designer UI/UX une vision complète du produit, de ses utilisateurs, de ses règles métier critiques, de son architecture d'écrans et de son système de design actuel.

---

## 1. Vision Produit & Contexte

**E-Mobilier** digitalise et sécurise le marché immobilier et foncier au Bénin (parcelles, villas, appartements, boutiques, hébergements). La plateforme répond à trois enjeux majeurs du secteur local :

1. **Lutte contre le contournement (Anti-Bypass)** : Protection stricte des coordonnées clients et propriétaires grâce au masquage dynamique et à un système de démasquage temporaire tracé (TTL).
2. **Sécurisation foncière & Confiance** : Modération systématique des annonces, vérification KYC des agents mobiliers et gestion sécurisée des documents fonciers (Titres Fonciers / ANDF).
3. **Monétisation & Traçabilité financière** : Paiements intégrés via Mobile Money / passerelle **Kkiapay** (en FCFA) avec génération de quittances et coffre-fort financier dédié au propriétaire légal.

**Plateformes cibles :** Application mobile (**iOS & Android**) et **Web responsive** (développée avec Expo / React Native).

---

## 2. Rôles Utilisateurs & Personas (RBAC)

Le design doit clairement différencier les espaces, permissions et niveaux d'information selon **7 profils** :

| Rôle | Description & Objectifs | Accès & Particularités UX |
| :--- | :--- | :--- |
| **Visiteur (Public)** | Découvre le catalogue sans compte. | Fil d'actualité, filtres de recherche, fiche bien (coordonnées masquées), consultation des CGU, soumission d'une demande de contact/renseignement. |
| **Client** | Acheteur, locataire ou propriétaire souhaitant publier un bien ou une demande de recherche. | Publication de biens (500 FCFA), déblocage de coordonnées (50 FCFA), réservation de visites physiques (500 FCFA), dépôt de demandes de recherche personnalisées, suivi des paiements et quittances. |
| **Agent mobilier** | Intermédiaire immobilier agréé (soumis à validation KYC). | Tableau de bord dédié (interdit aux clients), publication de biens à tarif préférentiel (100 FCFA), gestion de son portefeuille, suivi des demandes et visites. |
| **Secrétaire** | Opérateur back-office central. | Modération du catalogue, validation KYC des agents, affectation des visites aux zones, gestion des demandes clients. **Doit signer la Charte de Non-Contournement** et demander un démasquage temporaire pour voir les numéros clients. |
| **Responsable de zone** | Chef opérationnel rattaché à une zone géographique précise du Bénin. | Voit uniquement les dossiers de sa zone. Planifie les visites terrain, rédige les comptes-rendus, clôture ou escalade les offres. **Soumis à la Charte et au démasquage TTL.** |
| **Super Admin Technique** | Administrateur infrastructure et maintenance. | Santé système, moniteur de webhooks, logs d'audit techniques, relance de notifications. **Zéro accès aux données financières.** |
| **Super Admin Principal** | Propriétaire légal et décisionnaire unique. | Portail de connexion séparé (`/super-admin/login`) avec **2FA OTP**. Supervision globale, arbitrage des demandes de démasquage (approuver/refuser/révoquer), gestion des rôles/zones/tarifs, et **accès exclusif au Coffre-Fort Financier & Retraits OTP**. |

---

## 3. Modèle Économique & Règles Métier Clés (Impact UI/UX)

Le designer doit intégrer ces règles métier directement dans les parcours et les états d'interface :

### A. Grille Tarifaire Officielle (en FCFA)
* **Déblocage des coordonnées réelles d'un bien** : `50 FCFA`
* **Réservation d'une visite physique guidée** : `500 FCFA`
* **Publication d'une annonce (Client propriétaire)** : `500 FCFA`
* **Publication d'une annonce (Agent mobilier agréé)** : `100 FCFA`

> **Note UX Paiement :** Les paiements passent par **Kkiapay** (Mobile Money / Carte). Chaque transaction génère un reçu / quittance consultable. Un interrupteur serveur (`PAYMENTS_ENABLED`) peut temporairement suspendre les paiements tout en laissant l'historique en lecture seule — prévoir un état de maintenance paiement propre.

### B. Anti-Contournement & Masquage Dynamique (TTL)
* Par défaut, les numéros de téléphone et coordonnées sensibles des clients/propriétaires sont **masqués** dans le back-office opérationnel (Secrétaire, Responsable de zone).
* Pour contacter un client, l'opérateur soumet une **demande de démasquage motivée**.
* Le **Super Admin Principal** approuve (avec une durée de vie / TTL par défaut de **2h**, max **24h**), refuse ou révoque l'accès.
* **Impact UI :** Afficher clairement les champs masqués (ex. `+229 97 ** ** 01`), un bouton d'action « Demander l'accès », un **compte à rebours visuel (TTL)** lorsque l'accès est actif, et un état « Expiré / Révoqué ».

### C. Sécurité, Authentification & Conformité
* **Double portail de connexion :** Connexion standard (`/login`) vs Portail Super Admin exclusif (`/super-admin/login`).
* **2FA par OTP obligatoire** pour tous les comptes administrateurs (code valable 5 min, 3 tentatives max, avec option de renvoi).
* **Charte de Non-Contournement :** Les Secrétaires et Responsables de zone doivent signer numériquement la charte avant d'accéder aux écrans opérationnels (prévoir une modale/écran bloquant de signature).
* **Coffre-Fort Financier (Super Admin Principal uniquement) :** Tableau de bord des recettes, exports, historique des webhooks, et **retraits sécurisés par OTP** (valable 3 min) vers le compte bénéficiaire officiel, avec bouton de **coupe-circuit d'urgence (Gel / Dégel des retraits)** et vérification d'intégrité cryptographique.

### D. Couverture Géographique (Zones Pilotes au Bénin)
Les filtres et affectations s'appuient sur un découpage administratif béninois (Département → Commune → Arrondissement / Quartier) :
1. **Cotonou Métropole (Zone 1 - Résidentielle)** : Haie Vive, Cocotiers, Cadjehoun, Patte d'Oie, Gbégamey.
2. **Cotonou Est & Commercial (Zone 2)** : Akpakpa, Dantokpa, St Michel, Maromaro.
3. **Abomey-Calavi Centre & Arconville** : Calavi Centre, Godomey, Arconville, Tankpè.
4. **Ouidah & Zone Côtière** : Ouidah Centre, Djègbadji, Pahou.
5. **Porto-Novo Capitale** : Attakè, Djassin, Oganla, Ouando.

---

## 4. Parcours Utilisateurs Clés (User Flows)

### 1. Parcours Client : Découverte → Déblocage → Visite
1. Arrivée sur l'**Accueil / Vitrine** → Recherche et filtrage (zone, type de bien, budget).
2. Consultation de la **Fiche Bien** (photos, caractéristiques, documents fonciers vérifiés, coordonnées masquées).
3. **Action 1 :** Déblocage des détails/coordonnées (`50 FCFA`) via Kkiapay → Quittance.
4. **Action 2 :** Demande de visite physique (`500 FCFA`) via Kkiapay → Confirmation → Suivi du statut dans *Mes Visites* (En attente → Assignée → Planifiée → Effectuée / Clôturée).

### 2. Parcours Publication & Modération
1. Le Client ou l'Agent remplit le formulaire de **Publication** (informations du bien, photos, dépôt des pièces justificatives / Titre Foncier) et règle les frais de publication.
2. Le bien passe en statut *En attente de modération*.
3. Le Back-Office (Secrétaire / Admin) vérifie les documents fonciers → **Valide** (mise en ligne publique) ou **Rejette** (avec motif notifié).

### 3. Parcours Opérationnel Terrain (Visites & Matching)
1. Un Client dépose une **Demande de recherche** personnalisée.
2. Le Back-Office prend en charge la demande, utilise le **Moteur de Matching** pour associer des biens correspondants, et sollicite un **Démasquage TTL** si un contact direct est requis.
3. Le Responsable de zone planifie la visite terrain, saisit le **Compte-Rendu** post-visite et clôture ou escalade vers une offre conclue.

### 4. Parcours Coffre-Fort Financier (Super Admin Principal)
1. Connexion sur `/super-admin/login` + validation **2FA OTP**.
2. Consultation du tableau de bord financier (soldes, transactions, webhooks).
3. Initiation d'un retrait → Réception et saisie du **code OTP (3 min)** → Confirmation du décaissement (ou activation du gel d'urgence en cas d'anomalie).

---

## 5. Architecture de l'Information & Inventaire des Écrans

Voici la cartographie complète des écrans actuellement implémentés dans `frontend/src/app/` :

### Navigation Principale (Onglets / Tabs)
* **Accueil (`(tabs)/index.tsx`)** : Vitrine, mise en avant, accès rapide recherche.
* **Explorer (`(tabs)/explore.tsx`)** : Catalogue complet avec filtres avancés sécurisés.
* **Publier (`(tabs)/publish.tsx`)** : Point d'entrée publication (oriente vers flux Client ou Agent).
* **Visites (`(tabs)/visits.tsx`)** : Suivi des visites programmées et historique.
* **Espace Client (`(tabs)/client-space.tsx`)** : Tableau de bord personnel client.
* **Espace Agent (`(tabs)/agent-space.tsx`)** : Tableau de bord dédié agent mobilier.

### Écrans Transverses & Détails
* **Fiche Bien (`property/[id].tsx`)** : Galerie, détails, documents fonciers, anti-contournement, déblocage & demande de visite.
* **Mes Biens (`my-properties.tsx`)** : Gestion des annonces publiées et documents associés.
* **Demandes de Recherche (`search-requests.tsx`)** : Création, édition et suivi des recherches sur mesure.
* **Formulaire Client (`client-form.tsx`)** : Soumission rapide d'une demande (inquiry).
* **Publication Client (`publish-client.tsx`)** & **Publication Agent (`publish-agent.tsx`)** : Formulaires dédiés avec règles métier et tarifs respectifs.
* **Centre de Notifications (`notifications.tsx`)** : Historique des alertes in-app (lu/non lu, tout marquer comme lu).
* **Profil (`profile.tsx`)** : Informations personnelles, photo de profil, historique des paiements.
* **CGU (`cgu.tsx`)** : Consultation de la version active des Conditions Générales d'Utilisation.

### Authentification & Back-Office
* **Connexion (`login.tsx`)** & **Inscription (`register.tsx`)** : Portail utilisateurs classiques + étape OTP 2FA pour les admins.
* **Portail Super Admin (`super-admin/login.tsx`)** : Écran de connexion dédié et sécurisé.
* **Dashboard Super Admin (`super-admin/dashboard.tsx`)** : Supervision globale (publications, visites, demandes, alertes sécurité, arbitrage démasquages TTL, utilisateurs, zones, paramètres).
* **Back-Office Opérationnel (`admin/index.tsx`)** : Modération catalogue, KYC agents, gestion visites & demandes clients, métriques par zone, signature Charte.
* **Coffre-Fort Financier (`finance/index.tsx`)** : KPIs financiers, transactions, exports, retraits OTP, coupe-circuit de sécurité.

---

## 6. Système de Design Actuel (Design Tokens)

Le projet dispose déjà d'une base de tokens définie dans [`frontend/src/constants/theme.ts`](frontend/src/constants/theme.ts) avec support natif **Mode Clair (Light)** et **Mode Sombre (Dark)**.

### Palette de Couleurs

| Token | Mode Clair (Light) | Mode Sombre (Dark) | Usage principal |
| :--- | :--- | :--- | :--- |
| **Primary** | `#008751` (Vert républicain) | `#10B981` (Émeraude) | Boutons CTA, identité de marque, actions positives |
| **Primary Dark** | `#005A36` | `#008751` | États pressés / hover, en-têtes accentués |
| **Primary Light** | `#E8F5E9` | `#064E3B` | Fonds d'alerte succès, sélections légères |
| **Gold (Accent)** | `#B45309` | `#F59E0B` | Badges premium, tarifs, alertes attention / TTL |
| **Navy** | `#0F172A` | `#0B0F19` | En-têtes institutionnels, mode coffre-fort |
| **Background** | `#F8FAFC` | `#0B0F19` | Fond principal des écrans |
| **Card Background** | `#FFFFFF` | `#151D2E` | Cartes biens, panneaux KPI, modales |
| **Card Border** | `#E2E8F0` | `#223048` | Bordures subtiles et séparateurs |
| **Text Primary** | `#0F172A` | `#F8FAFC` | Titres et corps de texte principal |
| **Text Secondary** | `#64748B` | `#94A3B8` | Sous-titres, métadonnées, labels |

### Badges Sémantiques
* **Vert (Validé / Actif / Payé)** : Fond `#ECFDF5` / Texte `#008751` *(Dark : `#052E16` / `#86EFAC`)*
* **Bleu (Info / En cours / Planifié)** : Fond `#EFF6FF` / Texte `#1E40AF` *(Dark : `#1E3A8A` / `#BFDBFE`)*
* **Or (En attente / TTL / Premium)** : Fond `#FEF3C7` / Texte `#92400E` *(Dark : `#451A03` / `#FDE68A`)*

### Mise en Page, Espacements & Icônes
* **Échelle d'espacement (`Spacing`)** : `2px` (half), `4px` (one), `8px` (two), `16px` (three), `24px` (four), `32px` (five), `64px` (six).
* **Largeur maximale de contenu Web (`MaxContentWidth`)** : `800px`.
* **Typographie** : Polices système natives (`system-ui` sur iOS, `Roboto`/sans sur Android) + variantes `serif`, `rounded`, `mono` (pour les codes OTP, montants FCFA et identifiants de transaction).
* **Bibliothèque d'icônes** : **Lucide** (`lucide-react-native`).

---

## 7. Ressources Design Existantes dans le Dépôt

Un dossier de maquettes et d'explorations UI/UX existe déjà dans [`stitch_design/stitch_e_mobilier_ui_ux_design_system/`](stitch_design/stitch_e_mobilier_ui_ux_design_system/) et couvre notamment :
* Accueil vitrine & recherche, Catalogue & filtres sécurisés
* Détail du bien (anti-contournement) & Publication (règles métier)
* Paiement Kkiapay & quittance
* Profil & documents fonciers (dépôt métadonnées Titre Foncier ANDF, confirmation & reçu QR Code)
* Tableau de bord visites Agent, Détail visite confirmée & Validation OTP / margement terrain
* Back-office modération & TTL, Coffre-fort financier OTP
* Centre de notifications in-app & Notifications push

---

## 8. Aperçu Technique & Structure du Dépôt

Pour référence lors des échanges avec l'équipe de développement :

```text
E-Mobilier/
├── README.md                              # Ce document (guide produit & design)
├── SPECIFICATIONS_BACKEND_E_MOBILIER.pdf  # Spécifications techniques complètes du backend
├── stitch_design/                         # Maquettes UI/UX de référence (Stitch)
├── frontend/                              # Application Mobile & Web (Expo 58 / React Native 0.88 / TypeScript)
│   └── src/
│       ├── app/                           # Écrans et navigation (Expo Router)
│       ├── components/                    # Composants UI réutilisables
│       ├── constants/                     # Thème (couleurs, espacements) & localisations Bénin
│       ├── services/                      # Appels API backend
│       └── types/                         # Modèles de données TypeScript
└── backend/                               # API REST (Laravel 13 / PHP 8.3 / Sanctum / Spatie RBAC)
    ├── routes/api.php                     # Ensemble des endpoints API
    ├── config/emobilier.php               # Règles métier, rôles, tarifs et sécurité
    └── database/seeders/                  # Rôles, zones pilotes Bénin, CGU & Charte
```
