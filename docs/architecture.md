# SurgicalHub — Architecture système

_Last updated: 2026-07-25 (v8 — Lot 1 : fiabilisation du socle Web Push, D-081)_

---

## 1. Vue d'ensemble

SurgicalHub est une plateforme de gestion des missions chirurgicales. Elle connecte trois rôles :

| Rôle | Périmètre |
|---|---|
| `MANAGER` / `ADMIN` | Création et gestion des missions, des instrumentistes, du catalogue matériel, validation |
| `INSTRUMENTIST` | Prise en charge des missions, encodage des actes, déclarations, demandes matériel |
| `SURGEON` | Consultation uniquement |

---

## 2. Stack technique

### Backend
- **Symfony** (PHP) — API REST JSON
- **Doctrine ORM** — persistance MySQL
- **Symfony Security** — authentification JWT (Lexik) + refresh token DB-backed (Gesdinet) + RBAC via Voters
- **Symfony Mailer + Messenger** — emails transactionnels asynchrones
- **Stockage fichiers** — système de fichiers local (`public/uploads/`)
- **Sentry** (`sentry/sentry-symfony`) — capture des exceptions en prod ; channel Monolog `push` pour les événements push

### Frontend
- **React 19 + TypeScript** — Vite
- **MUI (Material UI v7)** — composants UI
- **TanStack React Query** — cache serveur, mutations, invalidation
- **React Router v7** — navigation
- **FullCalendar** — affichage planning (instrumentiste + drawer manager)
- **Axios** — client HTTP avec intercepteur JWT + refresh
- **Sentry** (`@sentry/react`) — capture des erreurs JS et crashes `AppErrorBoundary`

---

## 3. Architecture backend

### Structure des controllers

```
Api/
├── AuthGoogleController                 — login Google (+ rememberMe) ; désactivé sans
│    GOOGLE_OAUTH_CLIENT_ID, comptes existants seulement (D-157, Security/Google/GoogleIdTokenVerifier)
│   (login email/password géré par le firewall `login` — voir D-047 et D-157)
├── AuthSessionController                — refresh / logout des sessions d'appareil (D-157,
│    firewall `auth_session` sans JWT ; logique dans Security/Session/DeviceSessionService ;
│    SessionAccessTokenListener refuse un JWT dont la session `sid` a été révoquée)
├── MissionController                    — CRUD missions + transitions de statut
├── InstrumentistController              — gestion manager des instrumentistes
├── SurgeonController                    — CRUD /api/surgeons + planning + site-memberships
├── InvitationController                 — flux complétion de compte (public)
├── MeController                         — profil utilisateur connecté
├── FirmController                       — GET /api/firms
├── MaterialCatalogController            — CRUD /api/material-items
├── MaterialItemRequestController        — POST demande (instrumentiste)
├── MaterialItemRequestManagerController — gestion demandes manager (list/resolve/ignore)
├── MaterialLineController               — CRUD /api/missions/{id}/material-lines
├── FirmBillingController               — PATCH billing-contact + CRUD /api/firms/{id}/pricing-rules
├── FirmInvoiceController               — CRUD /api/firm-invoices + eligible-lines + brouillon (drafts, lines, candidate-lines, generate, abandon — D-135/D-137) + send/mark-paid/cancel
├── FirmBillingWorklistController       — worklist /api/firm-billing/worklist + export PDF/xlsx d'une sélection + calcul groupé (D-133)
├── InstrumentistStatementController    — CRUD /api/instrumentist-statements + eligible-lines/from-financial-calculations/send/mark-paid (D-121)
├── AbsenceController                   — CRUD /api/absences
├── PlanningVersionController           — GET /api/planning/versions (list) + apply-modifications/
│                                           cancel-all/coverage-summary/history (Planning V2 only —
│                                           show/diff/delete/pdf removed in D-079, see errata)
├── SiteController                      — GET /api/sites
├── UserController                      — PATCH /api/users/{id}/specialties
├── InstrumentistMissionSyncController  — GET /api/instrumentist/missions/sync (polling)
├── AdminUserController                 — GET/POST/PATCH /api/admin/users + transitions
├── AdminInvitationController           — GET /api/admin/invitations
└── AdminAuditController                — GET /api/admin/audit
```

### Autorisation — RBAC strict via Voters

Toute logique d'accès passe par des Voters Symfony (`InstrumentistVoter`, `MissionVoter`, etc.).
Aucun contrôle de rôle direct dans les controllers.

### Endpoints d'action métier

Chaque mutation d'état passe par un endpoint dédié — aucune mutation libre via `PATCH` générique :

```
POST /api/missions/{id}/publish
POST /api/missions/{id}/claim
POST /api/missions/{id}/submit
POST /api/missions/{id}/approve-declared
POST /api/missions/{id}/reject-declared
POST /api/instrumentists/{id}/suspend
POST /api/instrumentists/{id}/activate
POST /api/material-item-requests/{id}/resolve
POST /api/material-item-requests/{id}/ignore
POST /api/missions/{missionId}/material-lines
PATCH /api/missions/{missionId}/material-lines/{lineId}
DELETE /api/missions/{missionId}/material-lines/{lineId}
POST /api/missions/{missionId}/material-item-requests
POST /api/planning/generate
POST /api/planning/deploy
POST /api/admin/users/{id}/suspend
POST /api/admin/users/{id}/activate
POST /api/admin/users/{id}/change-role
POST /api/admin/users/{id}/resend-invitation
POST /api/admin/users/{id}/site-memberships
DELETE /api/admin/users/{id}/site-memberships/{membershipId}
PATCH /api/users/{id}/email
```


### Stockage des dates métier — convention timezone (D-066)

`Mission.startAt`/`Mission.endAt` sont mappés sur un type Doctrine sur mesure,
`business_datetime_immutable` (`App\Doctrine\Type\BusinessDateTimeImmutableType`), et
non le type intégré `datetime_immutable` — **c'est la seule différence** : la colonne
SQL reste un `DATETIME` MySQL classique, aucune migration n'est requise pour l'utiliser.

**Pourquoi** : une colonne `datetime_immutable` classique reçoit une chaîne brute
`Y-m-d H:i:s` sans information de fuseau (MySQL `DATETIME` ne stocke pas d'offset).
`date.timezone` du conteneur PHP étant `UTC`, Doctrine hydrate cette chaîne comme si elle
représentait un instant UTC — alors qu'en pratique ces chiffres représentent l'heure
locale de Bruxelles. Résultat : `format(ATOM)` expose un faux `+00:00` au lieu du vrai
`+01:00`/`+02:00`. Voir `docs/decisions.md` D-065 (diagnostic complet, audit des 9
endroits affectés) et D-066 (la correction structurelle elle-même).

**Comportement du type** :
- **Lecture** : le cadran stocké est réétiqueté `Europe/Brussels` (jamais UTC) — les
  chiffres ne bougent jamais, seule l'interprétation du fuseau change.
- **Écriture** : la valeur PHP reçue (quel que soit son offset d'origine) est
  **convertie** vers son équivalent réel en `Europe/Brussels` avant d'être stockée sous
  forme de cadran local sans offset. Un `DateTimeImmutable` client soumis en `+02:00` et
  un autre soumis en `+00:00` représentant le même instant réel produisent **la même**
  valeur stockée.

**Règle de construction obligatoire pour tout code interne** (générateurs de planning,
scripts, imports…) qui construit un `Mission.startAt`/`endAt` sans passer par une
requête HTTP client : toujours fournir un fuseau explicite —

```php
// ❌ Ne jamais faire — naïf, implicitement étiqueté UTC par le conteneur, sera
//    décalé de l'offset DST à l'écriture (converti comme si c'était un instant UTC réel).
$day = new \DateTimeImmutable($dateString);

// ✅ Toujours faire — l'intention (cadran Bruxelles) est explicite, le type n'a
//    rien à convertir.
$day = new \DateTimeImmutable(
    $dateString,
    new \DateTimeZone(App\Doctrine\Type\BusinessDateTimeImmutableType::BUSINESS_TIMEZONE),
);
```

`PlanningGeneratorServiceV2` (génération à partir des postes récurrents — son
prédécesseur V1, `PlanningGeneratorService`, a été supprimé en D-079) suit cette
convention. Un test d'architecture,
`tests/Architecture/BusinessDateTimeColumnConventionTest.php`, scanne toutes les
entités par réflexion et échoue si une nouvelle colonne `DateTimeImmutable` métier est
ajoutée sans décision explicite (soit `business_datetime_immutable`, soit une entrée
d'allowlist justifiée pour les colonnes date-only ou toujours `new
\DateTimeImmutable()` côté serveur) — voir D-066 pour le détail.

**Périmètre volontairement restreint à `Mission.startAt`/`endAt`** : c'est la seule
colonne du schéma qui reçoit aujourd'hui des valeurs client avec un offset réel et
significatif (déclaration de mission, création/modification standard). Les autres
colonnes candidates (`Absence.dateStart/dateEnd`, `PlanningVersion.periodStart/periodEnd`,
etc.) sont toutes date-only (`Y-m-d`, jamais d'heure ni d'offset) — voir l'allowlist
commentée du test d'architecture pour la justification colonne par colonne.

### Stockage des fichiers

Photos de profil stockées dans `public/uploads/profile-pictures/`.

```
ProfilePictureStorage
├── upload_dir       → {project}/public/uploads/profile-pictures
├── public_base_path → /uploads/profile-pictures
└── replaceUserProfilePicture(User, UploadedFile): string
    ├── déplace le fichier uploadé, nom généré (user-{id}-{random}.{ext})
    ├── supprime l'ancien fichier si l'utilisateur en avait déjà un (remplacement)
    └── retourne le chemin public relatif (à absolutiser par l'appelant si besoin)
```

Deux endpoints réutilisent ce service, avec la même validation (`Assert\Image`, jpeg/png/webp, 5 Mo max) :
- `POST /api/invitations/complete` — upload optionnel pendant la complétion de compte.
- `POST /api/me/profile-picture` — upload/remplacement pour l'utilisateur déjà actif (D-060).

**Deux formats de retour selon l'endpoint** (attention en cas d'ajout d'un nouveau consommateur) :
- `GET /api/me` / `POST /api/me/profile-picture` : `MeController::buildAbsoluteUrl()` construit une URL **absolue** (`profilePictureUrl` à la racine, `profilePicturePath` dans `instrumentistProfile` — même valeur absolue malgré le nom).
- `GET /api/instrumentists`, `GET /api/surgeons` (listes manager) : `profilePicturePath` est le chemin **relatif** brut (`getProfilePicturePath()` sans transformation) ; le frontend construit l'URL complète lui-même (`VITE_API_BASE_URL + profilePicturePath`, `buildProfilePictureUrl()` dans `manager-instrumentists/utils/instrumentists.utils.ts`, réutilisé par `InstrumentistDrawer`/`SurgeonDrawer` et par les deux `DataGrid` des listes, jamais recréé).

### Modification sécurisée de l'adresse email (D-063)

`PATCH /api/users/{id}/email` (`UserController`, générique — jamais dupliqué dans
`InstrumentistController`/`SurgeonController`, l'email appartenant au même agrégat
`User` quel que soit le rôle) — RBAC via `UserAdministrationVoter::UPDATE_EMAIL`
(MANAGER ou ADMIN, distinct de `UPDATE` qui reste ADMIN-only pour `/api/admin/users`).
Logique intégralement dans `UserEmailChangeService` : validation → mutation → audit
(`UserAuditEventType::USER_EMAIL_CHANGED`) → `flush()` → dispatch de deux
`SendTemplatedEmailMessage` indépendants (ancienne puis nouvelle adresse), chacun catché
séparément (`warnings[]` dans la réponse, jamais un échec de la requête). Emails envoyés
même à un compte suspendu — leur objet est la sécurité du compte, jamais gaté par
`NotificationPreference`.

**Risque JWT documenté (non corrigé, comportement voulu)** : le provider Doctrine
(`security.yaml`) charge l'utilisateur par `email`, et le firewall `api` recharge
l'utilisateur à chaque requête via le claim `username` du JWT (figé à l'ancienne adresse
au moment de l'émission) — après un changement d'email, la session en cours et son
refresh token (`RefreshToken.username`, même provider) cessent de fonctionner au prochain
appel, forçant une reconnexion (D-157 : les sessions de l'ancienne adresse sont en outre
supprimées explicitement, `DeviceSessionService::revokeAllForIdentifier()`). Conséquence structurelle du provider (même mécanisme que
la suspension via `UserChecker`), jamais une invalidation codée en dur — volontairement
non contournée. **Risque Google OAuth documenté (non corrigé)** :
`AuthGoogleController` retrouve l'utilisateur par email Google réel ; `User::$googleId`
n'est jamais renseigné en pratique, donc une divergence entre la nouvelle adresse et
l'email Google réel peut créer un compte dupliqué à la prochaine connexion Google — voir
D-063 dans `docs/decisions.md` pour le détail complet.

### Prompt post-onboarding (D-060)

La photo de profil reste optionnelle à la complétion de compte (`/complete-account`), mais un modal (`ProfilePhotoPromptModal`, monté une seule fois via `ProfilePhotoPromptGate` dans `RequireAppAccess` — couvre tous les rôles/layouts) invite l'utilisateur actif sans photo à en ajouter une après connexion. Dismiss stocké en `sessionStorage` par utilisateur (`surgicalhub.profilePhotoPrompt.dismissed.<userId>`) : ne bloque jamais la navigation, peut réapparaître à une session ultérieure.

### Emails transactionnels

```
Service métier → NotificationService → Messenger (async) → Worker → Symfony Mailer → SMTP
```

L'envoi est découplé de la logique métier : une erreur SMTP ne fait jamais échouer la requête API.

---

## 4. Architecture frontend

### Structure des routes

```
/login                      — public
/complete-account?token=    — public (invitation instrumentiste)
/app/m/*                    — Manager / Admin (desktop, sidebar permanente)
/app/i/*                    — Instrumentiste (mobile-first)
/app/s/*                    — Surgeon
```

**Routes manager** (réorganisées en D-079 — sidebar groupée par domaine + Dashboard) :

```
/app/m                            — redirect → /app/m/dashboard
/app/m/dashboard                  — Dashboard (agrège des requêtes déjà existantes, aucun nouvel endpoint)
/app/m/missions                   — liste missions (Tabs "Toutes" / "À valider", pilotées par route)
/app/m/missions/to-validate       — alias conservé (redirige vers l'onglet "À valider") — compat liens/favoris
/app/m/missions/new                — création mission
/app/m/missions/:id                — détail mission
/app/m/instrumentists              — liste + drawer instrumentistes
/app/m/surgeons                    — liste + drawer chirurgiens
/app/m/hospitals                   — liste établissements
/app/m/firms                       — fiche administrative firmes (jamais de tarifs ici)
/app/m/catalogue/prestations       — Prestations : sidebar firmes + Tabs Prestations/Matériel facturable,
                                       remplace l'ancien "Configuration" (ex-BillingConfigPage)
/app/m/catalogue/requests          — Demandes : matériel + types d'intervention fusionnés (Tabs
                                       En attente/Résolues/Ignorées, badge nav = somme des deux PENDING)
/app/m/catalogue                   — catalogue matériel (retirée du menu, route conservée — la création
                                       d'article vit désormais aussi dans Prestations > Matériel facturable)
/app/m/intervention-types          — page standalone (jamais liée au menu) — sa logique CRUD est extraite
                                       dans InterventionTypesManager, réutilisée par le dialog "Gérer les
                                       types d'intervention" de Prestations (pas de duplication)
/app/m/billing/config               — redirect → /app/m/catalogue/prestations (compat liens existants)
/app/m/billing/firm-invoices        — liste + génération factures firmes
/app/m/billing/firm-invoices/:id    — détail facture firme
/app/m/billing/statements           — liste + génération décomptes instrumentistes
/app/m/billing/statements/:id       — détail décompte instrumentiste
/app/m/billing/firm-invoice-corrections/:id          — détail correction facture firme
/app/m/billing/instrumentist-statement-corrections/:id — détail correction décompte instrumentiste
/app/m/finance/statistics           — statistiques financières ("Statistiques" dans le menu)
/app/m/planning                     — redirect → /app/m/planning/v2
/app/m/planning/v2                  — Planning V2 ("Construire" dans le menu) — postes récurrents,
                                        génération, alertes, réglages
/app/m/planning/living              — "Planning publié" (ex-Planning vivant) — retirée du menu, reste
                                        accessible via un bouton dans Construire (PlanningV2Page.tsx)
/app/m/planning/absences            — gestion des absences
```

Routes V1 supprimées en D-079 (gabarits/générer/liste versions/spécialités/détail version) : voir
l'errata D-048 ci-dessous — les 5 premières étaient déjà hors routeur depuis `26d66ef`
(26/06/2026), donc déjà
inatteignables, cette section documentait encore leurs anciennes routes par erreur.

### Organisation du code

```
src/app/
├── api/              — apiClient (Axios + intercepteur JWT)
├── auth/             — AuthContext, tokens, refresh mutex
├── features/         — features métier
│   ├── missions/
│   │   └── sync/     — polling intelligent instrumentiste (D-045) : useInstrumentistMissionSync,
│   │                    applyMissionSyncToCache, missionSyncBus
│   ├── encoding/
│   ├── manager-instrumentists/
│   │   ├── api/      — types, fonctions API
│   │   ├── components/  — InstrumentistDrawer, InstrumentistPlanningSection, ...
│   │   ├── hooks/    — useInstrumentistDrawer
│   │   └── utils/
│   ├── manager-surgeons/
│   │   ├── api/      — surgeons.types.ts, surgeons.api.ts
│   │   ├── components/  — SurgeonDrawer, SurgeonPlanningSection, ...
│   │   └── hooks/    — useSurgeonDrawer
│   ├── manager-catalogue/
│   │   ├── api/      — catalogue.types.ts, catalogue.api.ts, interventionTypeRequests.api.ts
│   │   └── components/  — MaterialItemFormDialog
│   ├── intervention-types/
│   │   ├── api/      — interventionTypes.api.ts
│   │   └── components/  — InterventionTypesManager (extrait de InterventionTypesPage en D-079,
│   │                        réutilisé tel quel par le dialog "Gérer les types d'intervention" de Prestations)
│   ├── billing-firm/
│   │   └── api/      — firmInvoice.api.ts, firmBilling.api.ts
│   ├── billing-instrumentist/
│   │   └── api/      — statement.api.ts
│   ├── billing-shared/
│   │   └── components/  — RateVersionManager (versions PricingRule/InstrumentistRate append-only)
│   ├── financial-statistics/
│   │   ├── api/      — financialStatistics.api.ts
│   │   └── components/  — StatFilterBar, RankingTable, DrilldownTable
│   ├── planning-manager/
│   │   ├── api/      — planning.api.ts (Absences + listPlanningVersions, seul reliquat de l'API
│   │   │                Version encore appelé, par GeneratePlanningTab en V2 — tout le reste du
│   │   │                module Version/Génération/Déploiement V1 a été supprimé en D-079)
│   │   └── components/  — PersonSearchSelect, AbsenceReminderDialog (utilisés par AbsencesPage) ;
│   │                        DeployModal supprimé en D-079 (n'était utilisé que par la page ci-dessous)
│   ├── invitation/
│   ├── admin/
│   │   ├── api/         — admin.types.ts, admin.api.ts (CRUD utilisateurs, invitations, audit)
│   │   └── components/  — AdminUserDrawer, AdminCreateUserModal, AdminChangeRoleModal,
│   │                        AdminSuspendModal, InvitationStatusChip
│   └── sites/
│       └── api/      — sites.api.ts (fetchSites partagé)
├── pages/            — pages (orchestration uniquement)
│   ├── admin/
│   │   ├── AdminUsersPage        — liste + filtres + drawer + création
│   │   ├── AdminInvitationsPage  — liste invitations avec filtres par statut + renvoi
│   │   └── AdminAuditPage        — journal d'audit en lecture seule
│   ├── manager/
│   │   ├── DashboardPage                 — point d'entrée manager (D-079), agrège des requêtes existantes
│   │   ├── MissionsListPage, MissionDetailPage, MissionCreatePage
│   │   ├── InstrumentistsPage, SurgeonsPage, HospitalsPage, FirmsPage
│   │   ├── PrestationsPage               — ex-billing/BillingConfigPage (D-079) : sidebar firmes
│   │   │                                    (SideList) + Tabs Prestations/Matériel facturable
│   │   ├── InterventionTypesPage         — wrapper fin autour de InterventionTypesManager
│   │   ├── CataloguePage                 — catalogue matériel (hors menu, route conservée)
│   │   ├── CatalogueRequestsPage         — Demandes fusionnées (matériel + types d'intervention) ;
│   │   │                                    `comment` instrumentiste : aperçu dépliable dans la ligne,
│   │   │                                    intégral dans les modals Résoudre/Ignorer (CatalogueRequestComment)
│   │   │                                    ; clic ligne/nom ou « Voir le détail » → CatalogueRequestDetailDialog
│   │   │                                    (lecture seule, tous statuts, aucun appel réseau, Résoudre/Ignorer optionnels)
│   │   ├── FinancialStatisticsPage
│   │   ├── billing/
│   │   │   ├── FirmInvoicesPage, FirmInvoiceDetailPage
│   │   │   ├── InstrumentistStatementsPage, InstrumentistStatementDetailPage
│   │   │   └── CorrectionDetailPage
│   │   └── planning/
│   │       ├── PlanningV2Page               — "Construire", postes récurrents (Batches 1–13)
│   │       ├── PlanningSchedulePage         — "Planning publié" (hors menu, bouton dans Construire)
│   │       └── AbsencesPage                 — gestion des absences
│   └── instrumentist/
├── layouts/          — DesktopLayout (sidebar MUI permanente), MobileLayout
├── router/           — AppRouter, guards RequireAuth / RequireManager / RequireAdmin
└── ui/               — composants UI manager partagés (D-079) : EmptyState, PageHeader, StatusBadge/
                          ActiveBadge, StatCard, SearchBox (+ hooks/useDebouncedValue), EntityHeader,
                          SideList, hooks/useNavBadgeCount ; ui/toast/ (Toast)
```

Pages V1 supprimées en D-079 (gabarits/générer/liste versions/spécialités/détail version) — voir
errata D-048 : `PlanningTemplatesPage`, `PlanningTemplateEditorPage`, `PlanningGeneratePage`,
`PlanningVersionsListPage`, `SpecialtiesPage`, `PlanningVersionDetailPage` (+ `DeployModal`, son
composant exclusif).

### Layout manager — Sidebar permanente

`DesktopLayout` utilise un `Drawer` MUI permanent (largeur 220px). Navigation regroupée par
domaine depuis D-079 (avant : 8 items à plat + 2 groupes + 1 page orpheline jamais liée) :

```
SurgicalHub
─────────────
Dashboard
Missions
Instrumentistes
Chirurgiens
Établissements
CATALOGUE
  Firmes
  Prestations
  Demandes [badge]      ← somme demandes matériel + types d'intervention PENDING
PLANNING
  Construire
  Absences
FACTURATION
  Factures Firmes
  Décomptes
  Statistiques
─────────────         ← affiché uniquement si role === 'ADMIN'
ADMINISTRATION
  Utilisateurs
  Sites
  Invitations
  Audit
─────────────
Déconnexion
```

La navigation utilise `NavLink` de React Router — l'item actif est mis en surbrillance (`selected`).
Le badge "Demandes" utilise `ui/hooks/useNavBadgeCount` (généralisé en D-079 depuis le `useQuery` +
`Badge` auparavant câblé en dur pour les seules demandes matériel) — deux appels (matériel PENDING +
types d'intervention PENDING), un seul nombre affiché, `refetchInterval` 60 s.

**D-113 (2026-09-04)** — avant ce correctif, ce badge et `CatalogueRequestsPage` partageaient la
clé React Query `["material-requests","PENDING"]`/`["intervention-type-requests","PENDING"]` avec
des `queryFn` renvoyant des **formes différentes** (`number` côté badge, `{items,total}` côté
page) : une collision de clé qui corrompait le cache selon l'ordre de montage, expliquant pourquoi
une nouvelle demande n'apparaissait pas sans rechargement complet du navigateur. Le badge appelle
désormais la MÊME `queryFn` que la page (`getMaterialRequests`/`getInterventionTypeRequests`,
forme `{items,total}`) avec un `select: (data) => data.total` (jamais `items.length`, pour rester
correct si la liste devient un jour paginée) — une seule requête réseau alimente les deux
consommateurs, toujours cohérents. `CatalogueRequestsPage` invalide en plus les deux familles de
clés à l'ouverture (`useEffect` au montage), pour garantir des données fraîches sans jamais
recourir à `window.location.reload()`. Voir `docs/decisions.md` D-113.

"Planning publié" (`PlanningSchedulePage`) et "Configuration" (fondue dans Prestations) n'ont plus
d'entrée directe dans le menu — leurs routes restent actives (compat liens/favoris/historique) :
"Planning publié" reste accessible via un bouton dans Construire (`PlanningV2Page.tsx`),
"Configuration" (`/app/m/billing/config`) redirige vers `/app/m/catalogue/prestations`.

### MissionDetailContent — export nommé

`MissionDetailPage` exporte deux éléments :
- `export default MissionDetailPage` — page route `/app/m/missions/:id`
- `export function MissionDetailContent({ missionId, embedded?, onCloseEmbedded? })` — utilisable en dialog (drawer planning instrumentiste, etc.)

En mode `embedded` : pas de bouton retour, après approve/reject appelle `onCloseEmbedded()` au lieu de naviguer.

### Règles frontend

- **Pas de fallback métier** : le frontend reflète strictement l'état serveur
- **`allowedActions[]`** : les droits sur les missions sont calculés par le backend et consommés sans inférence côté client
- **React Query** : toutes les mutations invalident ou mettent à jour le cache via `setQueryData` / `invalidateQueries`
- **Optimistic updates** : utilisés pour les affiliations de site, le renommage de templates et le drag & drop de slots (avec rollback sur erreur dans les trois cas)
- **Badge sidebar** : le composant `DesktopLayout` poll toutes les 60s les demandes PENDING et affiche un badge sur "Demandes matériel"
- **`SlotUser`** : dans les slots de planning, surgeon et instrumentist sont sérialisés sous la forme compacte `{ id, name }` — ne pas utiliser `UserRef` (`{ id, firstname, lastname }`) pour ces champs
- **`fetchSites`** : la fonction partagée `fetchSites()` de `sites.api.ts` est utilisée partout pour charger la liste des sites (clé React Query : `["sites"]`)

### Composants partagés — PersonSearchSelect

`PersonSearchSelect` (`frontend/src/app/features/planning-manager/components/PersonSearchSelect.tsx`)
est un composant générique de recherche/sélection de personnes — **pas spécifique aux
absences**, réutilisable partout où un manager doit choisir un instrumentiste et/ou un
chirurgien.

- **Chargement unique puis recherche locale** : la population active est chargée une seule
  fois (au montage du composant, ou plus tôt via `qc.prefetchQuery`) puis tout le filtrage se
  fait côté client (`filterOptions` du MUI `Autocomplete`). **Aucun appel API n'est déclenché
  pendant la frappe** — choix UX délibéré après retour terrain défavorable sur une recherche
  serveur débouncée.
- **`scope` (prop, défaut `"all"`)** : `PersonSearchScope = "all" | "instrumentists" | "surgeons"`.
  - `"all"` → charge instrumentistes + chirurgiens
  - `"instrumentists"` → charge uniquement `getInstrumentists`, n'appelle jamais `getSurgeons`
  - `"surgeons"` → charge uniquement `getSurgeons`, n'appelle jamais `getInstrumentists`
- **Cache React Query par scope** : `personOptionsQueryKey(scope)` → `["personOptions", "active", scope]` — chaque scope a sa propre entrée de cache, jamais partagée entre scopes différents.
- **Tri** : rôle (instrumentistes avant chirurgiens) → nom de famille → prénom → email (repli).
- **Affichage** : avatar, nom complet **Prénom Nom** (ordre conservé volontairement — voir note
  ci-dessous), rôle, email en second niveau.
- **Recherche locale insensible aux accents/casse/espaces, sur les deux ordres du nom complet** :
  taper "Arnaud Deltour" **ou** "Deltour Arnaud" trouve la même personne, même si `firstname`
  contient une espace finale parasite (anomalie de donnée réelle constatée en prod, neutralisée
  par un trim à la source dans `fetchActivePersonOptions`). Avant ce correctif, la recherche ne
  comparait la requête qu'à chaque champ séparément (`firstname`, `lastname`, `email`, `rôle`),
  jamais au nom complet — un nom à deux mots ne pouvait donc jamais matcher.
- **Affichage Prénom Nom conservé délibérément** : la recherche accepte désormais les deux
  ordres, mais l'affichage reste Prénom Nom pour ne pas casser l'UX et les tests existants sur
  tous les écrans consommateurs. Une éventuelle inversion vers "Nom Prénom" doit être traitée
  comme un **lot UX séparé et explicite**, pas comme un effet de bord d'un correctif de
  recherche.
- **Usage actuel** : `AbsencesPage` avec `scope="all"`.

### Synchronisation instrumentiste — polling intelligent (D-045)

`useInstrumentistMissionSync()` (monté dans `MobileLayout`) interroge
`GET /api/instrumentist/missions/sync?since=...` (voir `docs/api.md` §27) toutes les 30s,
en pause si l'onglet est caché ou hors-ligne, avec refresh immédiat au retour focus/online
ou via `requestMissionSync()` (bus d'événements appelé après claim/submit/declare).
`applyMissionSyncToCache` patche en place le cache React Query `["missions", ...]` (mise à
jour/suppression des missions existantes, ajout des nouvelles offres OPEN et des missions
nouvellement assignées) et déclenche un toast groupé pour les nouvelles offres.

### Aide contextuelle (HelpButton/HelpDrawer) — D-078

Un panneau d'aide spécifique à l'écran, déclenché par un bouton « ? » discret dans le
header — jamais une FAQ générique. Trois couches, chacune ignorant le contenu des
autres :

```
frontend/src/app/features/help/
├── types.ts              — HelpTopic { title, intro, sections: HelpSection[] }
│                            HelpSection { heading, paragraphs?, bullets? }
├── HelpButton.tsx         — <HelpButton topicId="firms" /> : seul composant à poser
│                            dans un header. Gère son propre état d'ouverture.
├── HelpDrawer.tsx         — MUI Drawer, width 100% sous le breakpoint sm / 420px
│                            au-dessus. Même composant desktop et mobile.
└── content/
    ├── registry.ts        — Record<topicId, HelpTopic>, agrège tous les topics
    └── topics/
        ├── planningV2.ts
        ├── firms.ts
        ├── materialCatalogue.ts
        ├── billingConfig.ts
        └── missionEncoding.ts
```

**Ajouter l'aide d'un nouvel écran** (aucun composant à modifier) :

1. Créer `content/topics/monEcran.ts` exportant un `HelpTopic` — contenu orienté
   workflow métier (objectif, ordre des actions, impacts, erreurs fréquentes, bonnes
   pratiques), jamais "Cette page permet de gérer X".
2. L'importer dans `content/registry.ts` et l'ajouter à `HELP_REGISTRY` avec une clé
   stable (`topicId`).
3. Poser `<HelpButton topicId="mon-ecran" />` dans le header de la page. Pour un header
   non-MUI (fond coloré, boutons custom — voir `EncodeHeader.tsx`), passer un `sx` pour
   assortir le style plutôt que dupliquer le composant.

Écrans couverts actuellement : `planning-v2`, `firms`, `material-catalogue`,
`billing-config`, `mission-encoding`. Le contenu (`intro`/`sections`) est du texte
structuré versionné dans le dépôt (pas de CMS externe) — toute modification passe par
une PR comme le reste du code.

---

## 5. Modèle de données (entités principales)

```
User
├── id, email, password (nullable)
├── roles: ['ROLE_INSTRUMENTIST' | 'ROLE_MANAGER' | 'ROLE_ADMIN' | 'ROLE_SURGEON']
├── active: bool
├── firstname, lastname, displayName
├── phone, profilePicturePath
├── defaultCurrency, employmentType
├── hourlyRate, consultationFee
├── invitationToken, invitationExpiresAt
├── specialties: string[] (JSON) — codes spécialité (GENOU, EPAULE, …)
└── SiteMembership[]

SiteMembership
├── id
├── user → User
├── site → Hospital
└── siteRole: 'INSTRUMENTIST' | ...
```

`SiteMembership` est une propriété générique : tout utilisateur peut avoir 0 à N sites, mais le
nombre minimum requis dépend du rôle métier (D-049) :

| Rôle | Sites autorisés | Site obligatoire |
|---|---|---|
| INSTRUMENTIST | 1..N | Oui |
| SURGEON | 1..N | Oui |
| MANAGER | 0..N | Non |
| ADMIN | 0..N | Non |

Un chirurgien (ou instrumentiste) est une entité globale unique, jamais dupliquée par hôpital :
plusieurs `SiteMembership` peuvent pointer vers le même `User`, un par site d'activité (ex. un
chirurgien affilié à Delta, Saint-Jean et Parc Léopold reste un seul compte). L'invariant "au
moins un site pour INSTRUMENTIST/SURGEON" est vérifié côté backend à la création, à la suppression
d'une affiliation (refus si c'est la dernière) et au changement de rôle — jamais côté frontend
(pas de fallback métier, cf. conventions générales).

```
Hospital (site)
├── id, name

Firm
├── id, name (unique)
├── active: bool
└── logoPath (nullable — Catalogue > Prestations, refonte UX) : chemin racine-relatif
    ("/uploads/firm-logos/..."), même convention que User.profilePicturePath
    (FirmLogoStorage mirrors ProfilePictureStorage). Résolu côté frontend via
    resolveApiAssetUrl(). Propriété exclusive de Firm — jamais dupliquée sur une
    FirmServiceOffering/MaterialItem/facture ; réutilisée partout via FirmAvatar
    (seule implémentation du rendu logo/fallback-initiales, voir PersonAvatar).

MaterialItem
├── id
├── firm → Firm (obligatoire, immuable dès qu'une MaterialLine réelle existe)
├── label, referenceCode (unique par firme), unit, active: bool
├── isImplant: bool (information médicale pure — sans rôle financier, voir D-067)
└── billingStatus: UNSPECIFIED | BILLABLE | NOT_BILLABLE (D-092 — distingue "volontairement
    non facturé" de "tarif pas encore configuré" ; auto-promu à BILLABLE dès la première
    PricingRule MATERIAL_FEE créée, voir PricingRuleWriteService::create())

InterventionType (Lot 1 — référentiel médical fermé)
├── id, code (unique, immuable), label
├── specialty (nullable)
├── active: bool
├── mergedInto → InterventionType (nullable, auto-référence — Task 11) : non-null
│   uniquement sur le type SOURCE d'une fusion explicite manager (jamais automatique,
│   voir InterventionTypeMergeService/InterventionTypeSimilarityService) ; le type
│   source n'est jamais supprimé, toujours active=false une fois fusionné
└── mergedAt (nullable — Task 11)

FirmServiceOffering ("Prestation" à l'écran — Lot 1)
├── firm → Firm
├── interventionType → InterventionType
├── UNIQUE(firm, interventionType)
├── label (nullable), active: bool
├── representativePresenceRelevant: bool (D-092, défaut false — la question "délégué
│   présent ?" doit-elle être posée à l'encodage pour cette prestation ?)
├── representativeSuppressesInterventionFee: bool (D-092, défaut false)
├── representativeSuppressesOwnMaterialFees: bool (D-092, défaut false)
├── feeApplicable: bool (D-092, défaut true — un forfait INTERVENTION_FEE est-il
│   seulement attendu ? false = "pas de forfait", jamais confondu avec un tarif manquant)
│   — ces 4 champs sont lus EXCLUSIVEMENT par FinancialCalculationService (via
│   RepresentativePolicyResolver), jamais par PricingRuleResolver — exception scopée et
│   documentée à l'invariant D-067 (voir amendement dans D-067, docs/decisions.md)
└── SuggestedMaterial[] (ordonnée par displayOrder)
    — jamais lue par le moteur financier (invariant D-067) : accélère la saisie
      manager uniquement, aucune donnée facturante n'y est stockée.

SuggestedMaterial (Lot 1)
├── firmServiceOffering → FirmServiceOffering
├── materialItem → MaterialItem (même firme, garanti par FK composée en base)
└── displayOrder

Mission
├── id, status, type, schedulePrecision
├── startAt, endAt
├── site → Hospital
├── surgeon → User
├── instrumentist → User (nullable)
├── submittedAt (nullable — "encodage terminé" instrumentiste, ne verrouille pas)
├── encodingStartedAt (nullable — Lot 7, D-070 : instant du dernier POST .../encoding/start)
├── encodingLockedAt (nullable — Lot 7 : non-null ⇔ status VALIDATED, seul reopen() le remet à null)
├── invoiceGeneratedAt (nullable — verrou définitif, hors périmètre Lot 7)
├── allowedActions[] (calculé dynamiquement)
├── MissionIntervention[]
├── MissionEncodingComment[] (Lot 7 — commentaires manager reject/reopen, historisés)
└── execution → MissionExecution (nullable — EPIC Exécution & Valorisation, Lot 1, D-071 : le RÉALISÉ, absent tant que rien n'a été déclaré)

MissionEncodingComment (Lot 7, D-070)
├── mission → Mission
├── author → User (toujours un manager/admin — reject/reopen)
├── comment (text, obligatoire au reject, optionnel au reopen)
└── createdAt (TimestampableTrait) — jamais mis à jour, une ligne par reject/reopen

MissionExecution (EPIC Exécution & Valorisation, Lot 1, D-071 — le RÉALISÉ)
├── mission → Mission (1—0..1, UNIQUE — remplace InstrumentistService, renommage de
│   table, pas une nouvelle table + copie)
├── actualStartAt, actualEndAt (nullable, business_datetime_immutable — D-066 : peuvent
│   être soumis par un client, jamais un simple now() serveur)
├── actualDurationMinutes (nullable — toujours dérivée de actualStartAt/actualEndAt
│   quand les deux sont connus ; sinon durée explicite déclarée seule)
├── hoursSource (nullable — INSTRUMENTIST | MANAGER | SYSTEM, qui a déterminé le réalisé)
└── MissionExecutionDispute[] — jamais de montant, tarif, ou statut financier ici (voir
    docs/decisions.md D-071 pour la séparation planifié/réalisé/valorisation)

MissionExecutionDispute (EPIC Exécution & Valorisation, Lot 1, D-071)
├── mission → Mission · missionExecution → MissionExecution
├── raisedBy → User (le chirurgien concerné par la mission, jamais un autre acteur)
├── reasonCode (DURATION_INCOHERENT | WRONG_DATE | DUPLICATE | OTHER), comment (nullable)
├── status (OPEN | IN_REVIEW | RESOLVED | REJECTED) — une seule OPEN à la fois par MissionExecution
└── resolutionComment (nullable, renseigné par le manager)

MissionIntervention
├── code, label (instantané figé à la création, copié depuis interventionType — Lot 5,
│   jamais recalculé si le type est renommé/désactivé ensuite ; seule source de vérité
│   pour les lignes historiques pré-Lot 5 non mappées, ex: mission #529)
├── interventionType → InterventionType (nullable — null uniquement pour les lignes
│   pré-Lot 5 ; obligatoire pour tout nouvel encodage, imposé par InterventionService,
│   pas par une contrainte NOT NULL en base — voir D-068)
├── primaryFirm → Firm (nullable, toujours facultative)
├── representativePresent: bool|null (D-092 — donnée FACTUELLE encodée par
│   l'instrumentiste, "un délégué de la firme principale était-il présent ?" ; null =
│   jamais répondu ; jamais une donnée financière, jamais sur Mission globale)
├── createdBy → User (nullable — D-178 : auteur de l'encodage, sert uniquement aux
│   raccourcis « firmes récemment utilisées » ; null avant D-178)
├── MaterialLine[]
└── MaterialItemRequest[]

InterventionTypeRequest (Lot 5, D-068 — miroir de MaterialItemRequest)
├── mission → Mission (pas de missionIntervention : la demande précède toujours la
│   création de l'intervention, aucune ne peut exister sans type valide)
├── label, suggestedCode (nullable), comment (nullable)
├── status: 'PENDING' | 'RESOLVED' | 'IGNORED'
├── resolvedInterventionType → InterventionType (nullable, renseigné à la résolution)
└── createdBy → User

MaterialLine
├── mission → Mission
├── missionIntervention → MissionIntervention (nullable)
├── item → MaterialItem
├── quantity (decimal)
└── comment (nullable)

MaterialItemRequest
├── mission → Mission
├── missionIntervention → MissionIntervention (nullable)
├── label, referenceCode, comment
├── status: 'PENDING' | 'RESOLVED' | 'IGNORED'
├── materialItem → MaterialItem (nullable, renseigné lors de la résolution)
└── createdBy → User

PricingRule
├── firm → Firm
├── ruleType: 'INTERVENTION_FEE' | 'MATERIAL_FEE' (renommé depuis IMPLANT_FEE, Lot 1)
├── interventionType → InterventionType (nullable — Lot 1, remplace interventionCode texte libre)
├── materialItem → MaterialItem (nullable)
├── currency (défaut EUR)
├── validFrom (nullable — null = "valide depuis toujours", legacy D-067, conservé) /
│   validTo (nullable = borne ouverte) — INCLUSIF/EXCLUSIF depuis D-072 (Lot 2, voir
│   PricingRule::coversDate()/overlapsWith())
├── append-only depuis D-072 : jamais réécrite en place une fois validFrom <= aujourd'hui
│   — seul PricingRuleVersioningService peut muter (jamais un contrôleur directement)
└── anti-chevauchement bloquant à l'écriture sur (firm, ruleType, cible) — voir PricingRuleResolver

InstrumentistRate (EPIC Exécution & Valorisation, Lot 2, D-072)
├── instrumentist → User · rateType: 'HOURLY_RATE' | 'CONSULTATION_FEE'
├── amount, currency (défaut EUR)
├── validFrom (NOT NULL, contrairement à PricingRule — table neuve, aucune donnée
│   historique à préserver, donc aucune raison de reproduire l'ambiguïté "null =
│   toujours") / validTo (nullable = ouvert), même convention INCLUSIF/EXCLUSIF
├── append-only, même discipline que PricingRule — seul InstrumentistRateService écrit
├── remplace progressivement User.hourlyRate/consultationFee comme source de vérité
│   financière — ces deux champs restent en place (compatibilité legacy explicite,
│   endpoint PATCH /api/instrumentists/{id}/rates inchangé dans ce lot) mais aucun
│   nouveau code financier ne doit plus s'y brancher
└── ne contient jamais de durée ni de montant calculé — uniquement la règle tarifaire

FinancialCalculation (EPIC Exécution & Valorisation, Lot 3, D-073)
├── mission → Mission (1 — 0..n, plusieurs versions successives possibles)
├── version (int, séquentiel par mission, unicité (mission_id, version))
├── status: CALCULATED | APPROVED | LOCKED | SUPERSEDED | CANCELLED — pas de DRAFT
│   (construit entièrement en mémoire puis persisté en un bloc ou pas du tout)
├── effectiveAt (date retenue pour la résolution des tarifs — jamais now() implicite,
│   voir FinancialCalculationService::resolveEffectiveAt())
├── currencyPolicy: PER_CURRENCY_NO_CONVERSION (pas de taux de change)
├── calculatedAt/calculatedBy, approvedAt/approvedBy, lockedAt, cancelledAt/cancelledBy,
│   supersededAt/supersededByCalculation (self-FK, renseigné uniquement sur l'ancien)
├── append-only : jamais réécrit en place une fois CALCULATED — un recalcul crée une
│   nouvelle version, l'ancienne passe SUPERSEDED
├── hasUnassignedFirmLines()/hasUnassignedInstrumentistLines()/isFullyDocumented()
│   (Lot 4, D-074 — méthodes dérivées depuis les lignes, jamais un booléen stocké en
│   doublon : un calcul peut être partiellement documenté, verrouillé dès la première
│   ligne facturée/décomptée sans empêcher l'affectation des autres)
└── FinancialCalculationLine[] — jamais un total opaque, toujours détaillé

FinancialCalculationLine
├── financialCalculation, beneficiaryType: FIRM | INSTRUMENTIST
├── beneficiaryFirm / beneficiaryInstrumentist (FK nullables explicites, polymorphe
│   mais explicite — même pattern que FirmInvoiceLine)
├── lineType: FIRM_INTERVENTION_FEE | FIRM_MATERIAL_FEE | INSTRUMENTIST_HOURLY |
│   INSTRUMENTIST_CONSULTATION_FEE
├── sourceType: MISSION_INTERVENTION | MATERIAL_LINE | MISSION_EXECUTION
├── missionIntervention/materialLine/pricingRule/instrumentistRate (FK nullables,
│   navigation uniquement — le snapshot JSON reste la source de vérité historique)
├── descriptionSnapshot, quantity (decimal 10,4), durationMinutes (nullable, HOURLY
│   uniquement), unitAmount (decimal 10,2), currency, effectiveAt
├── grossAmount (decimal 10,2, D-092 — toujours renseigné, montant AVANT toute politique
│   délégué ; identique à totalAmount quand aucun ajustement)
├── adjustmentAmount (decimal 10,2, D-092 — toujours renseigné, "0.00" = aucun ajustement ;
│   totalAmount = grossAmount + adjustmentAmount, jamais recalculé implicitement)
├── totalAmount (decimal 10,2) — montant réellement facturé, sémantique inchangée (D-073)
├── warnings (JSON, D-092 — {code, message}[], non bloquant, distinct des anomalies qui
│   empêchent tout le calcul ; ex. STALE_REPRESENTATIVE_PRESENCE_ANSWER)
├── firmInvoiceLine / instrumentistStatementLine (Lot 4, D-074 — côté INVERSE de la
│   relation 1—0..1 vers le document qui a consommé cette ligne ; isAssigned() = true
│   si l'un des deux est non-null — jamais les deux à la fois, voir beneficiaryType)
└── snapshot (JSON) — nom firme/instrumentiste/intervention/matériel au moment du
    calcul ; une suppression/modification future du catalogue ne rend jamais un ancien
    calcul incompréhensible

FirmInvoice
├── firm, number (FIRM-YYYY-NNN standard ; FIRM-CN-YYYY-NNN / FIRM-DN-YYYY-NNN pour une
│   correction — Lot 6, D-076, null tant que non émise), status
│   (DRAFT|GENERATED|SENT|PAID|CANCELLED — Lot 4 ; ABANDONED = brouillon abandonné, D-137)
├── periodStart, periodEnd, totalAmount
├── currency (Lot 4, D-074, défaut EUR), legacySource (Lot 4 — true pour un document
│   historique créé avant ce lot ou via le chemin de génération recalculant, supprimé en
│   D-121 : plus aucun nouveau document ne peut porter `true` désormais ; toujours false
│   via createDraft()/generateDraft(), D-135/D-137)
├── documentType: STANDARD | CREDIT_NOTE | DEBIT_NOTE (Lot 6, D-076, défaut STANDARD)
├── correctsDocument (Lot 6 — self-FK nullable, toujours vers un document STANDARD
│   racine, jamais une correction de correction — voir §6 de D-076)
├── billingEmailTo (snapshot), billingEmailCc (snapshot JSON)
└── FirmInvoiceLine[]

FirmInvoiceLine
├── invoice, mission, lineType (INTERVENTION_FEE|MATERIAL_FEE)
├── missionIntervention (nullable FK — anti-doublon, legacy)
├── materialLine (nullable FK — anti-doublon, legacy)
├── financialCalculationLine (Lot 4, D-074 — FK nullable, UNIQUE en base : côté
│   propriétaire de la relation 1—0..1 vers la ligne financière figée dont cette ligne
│   provient ; NULL = ligne legacy, voir FirmInvoiceLine::isLegacy())
├── currency, unitSnapshot, sourceSnapshot (Lot 4 — copie intégrale de
│   FinancialCalculationLine.snapshot, NULL pour les lignes legacy), createdAt
├── descriptionSnapshot, unitPrice (snapshot — = unitAmount pour une ligne nouvelle,
│   copié exactement depuis FinancialCalculationLine, jamais recalculé), quantity,
│   totalAmount
├── reasonCode (Lot 6, D-076 — nullable, motif de correction, NULL sur une ligne
│   STANDARD)
└── originalDocumentLine (Lot 6 — self-FK nullable, SANS contrainte d'unicité
    contrairement à financialCalculationLine : une même ligne d'origine peut être
    référencée par plusieurs corrections successives)

### Flux facturation firmes (D-123) — état réel du code

```
Mission VALIDATED (encodingLockedAt posé)
  → POST /api/missions/{id}/financial-calculations      (MANUEL — jamais automatique à la validation)
      FinancialCalculation CALCULATED + FinancialCalculationLine[] (FIRM + INSTRUMENTIST)
      tout ou rien : une seule anomalie (tarif firme ou instrumentiste manquant…) =>
      aucune ligne, audit FINANCIAL_CALCULATION_FAILED avec la liste des anomalies
  → POST /api/financial-calculations/{id}/approve        (MANUEL) → APPROVED
  → worklist GET /api/firm-billing/worklist             (D-133 : part de l'activité validée,
      classe chaque intervention / matériel, ne calcule rien)
  → POST /api/firm-invoices/drafts                       (D-135 : brouillon DRAFT, sans numéro,
      une firme, IDs explicites ; aucun calcul verrouillé)
      ± POST /{id}/lines (ajout, aussi depuis le générateur via GET /{id}/candidate-lines, D-137)
      ± POST /{id}/lines/move · DELETE /{id}/lines/{lineId} · POST /{id}/abandon (→ ABANDONED)
  → POST /api/firm-invoices/{id}/generate                (SEUL chemin de génération, D-137)
      transaction : PESSIMISTIC_WRITE sur le brouillon puis sur chaque FinancialCalculation
      (id croissant), revalidation ligne à ligne (firme, devise, période, calcul
      APPROVED/LOCKED, non obsolète, document unique — requête fraîche), numéro attribué,
      GENERATED, calcul → LOCKED ; journal FirmBillingLineEvent (D-134)
  → PDF (snapshots) → issue/send (GENERATED → SENT) → mark-paid (SENT → PAID) ou payments
```

- **Source de vérité** : `FinancialCalculationLine`. La facture est un snapshot comptable ;
  l'ancienne génération recalculant depuis `PricingRule` (supprimée par `b797481`, D-121)
  n'est plus un chemin supporté — ne jamais réintroduire un second moteur.
- **Anti-double facturation** : `firm_invoice_line.financial_calculation_line_id` UNIQUE
  (garantie base, indépendante du service) + verrou pessimiste + revalidation sous verrou.
- **Granularité « facturé »** : la ligne financière, jamais la mission. Une mission
  multi-firmes donne une facture par firme, successivement.
- **Dette métier connue — verrouillage à la maille du calcul** : dès qu'UNE ligne est
  facturée, tout le `FinancialCalculation` de la mission passe `LOCKED` ; réouverture de
  l'encodage (`MissionEncodingWorkflowService::reopen()`) et recalcul
  (`FinancialCalculationService::recalculate()`) deviennent impossibles pour toute la
  mission, y compris les lignes d'autres firmes pas encore facturées (qui restent
  facturables telles quelles, signalées « Calcul verrouillé » dans la worklist).
  **Futur lot distinct** : workflow de correction d'une mission partiellement facturée
  (avoir / recalcul contrôlé) — touche au versionnement et à l'intégrité comptable.
- **`Mission.invoiceGeneratedAt` n'est plus jamais écrit** (seul le chemin legacy le
  posait) : l'état `LOCKED` du suivi des encodages (D-118) n'est plus atteint par la
  facturation — le verrou réel est `FinancialCalculation.LOCKED`.
- **Annulation** (`GENERATED` uniquement) : supprime physiquement les `FirmInvoiceLine`
  (lignes financières libérées, numéro consommé) — la facture annulée ne conserve pas son
  détail ; pas de mécanisme d'annulation après envoi hors notes de crédit (D-076).

InstrumentistStatement
├── instrumentist, periodYear, periodMonth
├── number (Lot 6, D-076 — nullable, UNIQUE ; **jamais** attribué à un décompte
│   STANDARD, uniquement STMT-CN-YYYY-NNN / STMT-DN-YYYY-NNN pour une correction émise)
├── status (DRAFT|GENERATED|SENT|PAID|CANCELLED — Lot 4), totalAmount
├── currency, legacySource (Lot 4, D-074 — même contrat que FirmInvoice)
├── documentType, correctsDocument (Lot 6 — même contrat que FirmInvoice)
└── InstrumentistStatementLine[]

InstrumentistStatementLine
├── statement, mission, lineType (BLOC|CONSULTATION)
├── durationMinutesRaw, durationMinutesRounded
├── rateSnapshot (snapshot hourlyRate/consultationFee legacy, ou unitAmount de
│   FinancialCalculationLine pour une ligne nouvelle — jamais recalculé)
├── financialCalculationLine, currency, unitSnapshot, sourceSnapshot, createdAt
│   (Lot 4, D-074 — même contrat que FirmInvoiceLine)
├── quantity, totalAmount, surgeonNameSnapshot, siteNameSnapshot, missionDateSnapshot
├── descriptionSnapshot (Lot 6, D-076 — nullable, NULL pour toute ligne STANDARD,
│   n'existait pas avant ce lot contrairement à FirmInvoiceLine)
└── reasonCode, originalDocumentLine (Lot 6 — même contrat que FirmInvoiceLine)

Payment (EPIC Exécution & Valorisation, Lot 5, D-075 ; direction ajoutée Lot 6, D-076)
├── documentType: FIRM_INVOICE | INSTRUMENTIST_STATEMENT, documentId (int — pas de FK
│   Doctrine directe, table polymorphe unique servant les deux types de document ;
│   documentId validé au niveau applicatif par DocumentPaymentService, jamais deviné —
│   toujours l'id du document STANDARD racine, jamais celui d'une correction, Lot 6)
├── direction: INBOUND | OUTBOUND (Lot 6, D-076, défaut INBOUND — un remboursement est
│   un Payment OUTBOUND, jamais une modification d'un Payment INBOUND existant)
├── amount (decimal 10,2, CHECK > 0), currency (doit être strictement celle du document)
├── paidAt (date réelle du paiement, date-only), recordedAt (horodatage serveur de la
│   saisie), recordedBy → User
├── reference (nullable), method: BANK_TRANSFER | CASH | OTHER, comment (nullable)
├── createdAt
└── append-only : jamais modifié ni supprimé une fois créé (seuls points d'écriture :
    DocumentPaymentService::recordPayment()/recordRefund())

FirmInvoice/InstrumentistStatement implémentent PayableDocument (Lot 5, étendu Lot 6) :
getId()/getStatus()/setStatus()/getCurrency()/getTotalAmount()/getPaymentDocumentType()/
getDocumentType()/getCorrectsDocument()/getLines() — contrat minimal partagé pour que
DocumentPaymentService/FinancialCorrectionService restent uniques (§18/§20 des lots)
sans dupliquer leur logique par type de document ; les deux restent deux agrégats et
deux tables distinctes (même principe que leur coexistence au Lot 4).

Absence
├── id
├── user → User
├── dateStart, dateEnd (date)
├── reason: string (nullable)
└── createdBy → User
```

> `PlanningTemplate`/`PlanningSlot` (gabarits de semaine V1) supprimées en D-079 — voir errata
> D-048 dans `docs/decisions.md`. Les tables SQL `planning_template`/`planning_slot` existent
> toujours en base (aucune migration de suppression exécutée) mais n'ont plus de mapping ORM.

---

## 6. Flux principaux

### Flux invitation instrumentiste

```
Manager → POST /api/instrumentists
        → User créé (active=true, password=null, token généré)
        → Email envoyé (async via Messenger)
        → Instrumentiste ouvre /complete-account?token=XXXX
        → GET /api/invitations/{token} (vérification)
        → POST /api/invitations/complete (multipart/form-data)
        → token invalidé, password défini, profil complété
```

### Flux mission standard

```
Manager → POST /api/missions (DRAFT)
        → POST /api/missions/{id}/publish (OPEN)
        → Instrumentiste → POST /api/missions/{id}/claim (ASSIGNED)
        → Instrumentiste → encodage + POST /api/missions/{id}/submit (SUBMITTED)
        → Manager → validation
```

### Flux mission déclarée (imprévue)

```
Instrumentiste → POST /api/missions/declare (DECLARED)
Manager → POST /api/missions/{id}/approve-declared (ASSIGNED)
       ou POST /api/missions/{id}/reject-declared (REJECTED)
```

### Flux demande matériel

```
Instrumentiste → encodage → matériel absent
              → POST /api/missions/{missionId}/material-item-requests (PENDING)

Manager → GET /api/material-item-requests?status=PENDING
        → [Créer produit] → POST /api/material-items (crée MaterialItem)
                          → POST /api/material-item-requests/{id}/resolve (materialItemId)
                          → status=RESOLVED + MaterialLine créée sur la mission
        ou [Ignorer]     → POST /api/material-item-requests/{id}/ignore
                          → status=IGNORED
```

### Flux encodage matériel (instrumentiste)

```
Instrumentiste → sélectionne firm → sélectionne item → quantité
              → POST /api/missions/{id}/material-lines (optimistic update)

Matériel absent → "Matériel non trouvé ?" → modal
               → POST /api/missions/{id}/material-item-requests (PENDING)
               → affiché sous l'intervention dans l'encoding
               → Manager résout → MaterialLine créée automatiquement
               → Request disparaît de l'encoding (filtre PENDING uniquement)
```

### Flux catalogue financier — prestations firmes (Lot 1, voir D-067)

```
Manager → InterventionType (référentiel médical fermé, indépendant des firmes)
        → Firm.pricing-rules / service-offerings (par firme)

Prestation ("FirmServiceOffering") = firm + interventionType (UNIQUE)
  ├── matériels suggérés (SuggestedMaterial, ordonnés) — accélèrent l'encodage, ne le limitent jamais
  └── forfait éventuel — une PricingRule INTERVENTION_FEE indépendante, jamais rattachée à la prestation

Moteur financier (PricingRuleResolver) :
  MissionIntervention.interventionTypeId + .primaryFirmId  →  PricingRule(INTERVENTION_FEE)
  MaterialLine.materialItemId                              →  PricingRule(MATERIAL_FEE)
  (ne lit jamais FirmServiceOffering ni SuggestedMaterial — invariant vérifié par test)
```

`MissionIntervention.interventionType`/`.primaryFirm` sont implémentés depuis le Lot 5
(D-068) — voir flux dédié ci-dessous. Le rebranchement de `FirmInvoiceService` sur cette
relation directe (au lieu du rapprochement par convention de code partagée,
`InterventionType.code === MissionIntervention.code`, inchangé dans ce lot) appartient
au Lot 7.

### Flux politique délégué — neutralisation post-résolution (D-092)

```
FirmServiceOffering (Firm × InterventionType) porte 4 indicateurs NON-MONÉTAIRES :
  representativePresenceRelevant           — la question doit-elle être posée à l'encodage ?
  representativeSuppressesInterventionFee  — neutralise le forfait si délégué présent
  representativeSuppressesOwnMaterialFees  — neutralise le matériel de CETTE firme si délégué présent
  feeApplicable                            — un forfait est-il seulement attendu (défaut true) ?

MissionIntervention.representativePresent (bool|null) — donnée FACTUELLE encodée par
  l'instrumentiste, jamais une donnée financière, jamais sur Mission globale.

Ordre de résolution (FinancialCalculationService, jamais PricingRuleResolver) :
  1. RepresentativePolicyResolver.resolve(firm, interventionType) → RepresentativePolicy
     (4 booléens ; défaut neutre si aucune FirmServiceOffering n'existe pour ce couple)
  2. policy.representativePresenceRelevant && representativePresent === null
       → anomalie bloquante MISSING_REPRESENTATIVE_PRESENCE_ANSWER (aucune persistance)
  3. !policy.feeApplicable → aucune ligne INTERVENTION_FEE, aucune anomalie ("pas de forfait")
  4. PricingRuleResolver résout le tarif normalement (INCHANGÉ, ne connaît jamais la politique)
  5. Si résolu ET policy.representativePresenceRelevant && representativePresent===true
       && policy.representativeSuppresses*  → adjustmentAmount = -grossAmount, totalAmount = 0
     Sinon → adjustmentAmount = "0.00", totalAmount = grossAmount

Neutralisation matériel : uniquement si material.firm === intervention.primaryFirm — un
matériel d'une autre firme dans la même intervention n'est jamais affecté (§20).
```

**Exception scopée à l'invariant D-067** (voir amendement inséré directement dans D-067,
`docs/decisions.md`) : `PricingRuleResolver` reste pur et sans dépendance vers
`FirmServiceOffering` (preuve structurelle : `PricingRuleResolverArchitectureTest`).
`RepresentativePolicyResolver` est le seul point de lecture des 4 indicateurs, appelé
uniquement par `FinancialCalculationService`, jamais avant la résolution normale du
tarif, jamais comme source de montant.

**Facturable/non facturable** (`MaterialItem.billingStatus`) et **forfait attendu**
(`FirmServiceOffering.feeApplicable`) suivent le même principe : distinguer une décision
commerciale explicite (état valide, aucune ligne, aucune anomalie) d'un oubli de
configuration (anomalie bloquante inchangée, jamais un 0€ silencieux). Auto-promotion :
poser une première `PricingRule MATERIAL_FEE` fait automatiquement passer
`billingStatus` à `BILLABLE` (`PricingRuleWriteService::create()`).

### Flux encodage — rattachement au catalogue fermé (Lot 5, D-068)

```
Instrumentiste → encodage → sélectionne un InterventionType actif (+ firme principale, optionnel)
              → POST /api/missions/{id}/interventions {interventionTypeId, primaryFirmId?}
              → code/label dérivés côté serveur (instantané), jamais fournis par le client

Type introuvable → "Faire une demande au manager"
                 → POST /api/missions/{id}/intervention-type-requests (PENDING, pas de MissionIntervention créée)

Manager → GET /api/intervention-type-requests?status=PENDING
        → [Créer/choisir un type] → POST /api/intervention-types (si besoin)
                                   → POST /api/intervention-type-requests/{id}/resolve (interventionTypeId, primaryFirmId?)
                                   → status=RESOLVED + MissionIntervention créée sur la mission d'origine
        ou [Ignorer]              → POST /api/intervention-type-requests/{id}/ignore → status=IGNORED
```

### Flux encodage intelligent — le catalogue pilote l'encodage (Lot 6, D-069)

Toute l'intelligence (résolution de firme, matériels suggérés, signaux de cohérence)
reste côté backend — le frontend affiche/sélectionne/valide, il ne recalcule rien.
`suggestedMaterials`/`coherence` sont des champs **calculés à la lecture**, jamais
persistés sur `MissionIntervention` (pas de colonne, pas de migration) : ils dérivent de
`(interventionType, primaryFirm)` au moment de la requête, donc toujours à jour même si
la configuration change entre deux lectures.

```
Instrumentiste → sélectionne un InterventionType
              → GET /api/intervention-types/{id}/encoding-context
                 → offerings actives (toutes firmes) + matériels suggérés par offering
                 → suggestedPrimaryFirm non nul SEULEMENT si une seule offering active
                   (aucune ambiguïté à deviner sinon)
              → POST /api/missions/{id}/interventions (inchangé, Lot 5)

GET /api/missions/{id}/encoding → chaque intervention porte désormais :
  suggestedMaterials  = matériels de l'offering (interventionType, primaryFirm) de CETTE intervention
  coherence           = { hasNoMaterialLines, unusedSuggestedMaterialItemIds,
                           unexpectedMaterialItemIds, materialLineIdsFromOtherFirm }
                         — informationnel uniquement, ne bloque jamais l'encodage ;
                           prépare de futurs contrôles qualité manager (UX pas encore développée)

Recherche matériel : un seul point d'entrée, GET /api/material-items/quick-search
  (logique dans MaterialCatalogService::quickSearch(), plus de duplication) ; firmId
  optionnel pour scoper à la firme principale déjà connue.

Matériel introuvable : même principe que "demande de nouveau type" — jamais de
  MaterialItem créé directement par l'instrumentiste (MaterialItemRequest, D-016,
  déjà en place et vérifié inchangé par ce lot).
```

**Performance :** `suggestedMaterials`/`coherence` de toutes les interventions d'une
mission sont résolus par **une seule requête groupée** sur les couples
`(interventionType, primaryFirm)` réellement présents (`MissionEncodingService::
loadSuggestedMaterialsByTypeAndFirm()`), jamais une requête par intervention.

**Compatibilité :** une intervention pré-Lot 5 (`interventionType = null`, ex: mission
#529) reçoit `suggestedMaterials: []` et un `coherence` toujours valide — jamais
d'erreur, jamais de donnée devinée.

### Flux workflow de l'encodage — cycle de vie métier (Lot 7, D-070)

Avant ce lot, une mission restait modifiable tant qu'elle était "ouverte" — insuffisant
pour la facturation, qui a besoin d'un état *définitif*. Le cycle de vie de l'encodage
introduit une distinction stricte entre "l'instrumentiste dit avoir fini" (`SUBMITTED`,
ne verrouille rien) et "le manager a contrôlé et figé" (`VALIDATED`, verrouille tout).

```
ASSIGNED ──┐
           ├──start()────▶ ENCODING_IN_PROGRESS ──complete()────▶ SUBMITTED
IN_PROGRESS┘                        ▲                                 │
                                     │                      ┌─validate()──┐
                          reject()   │                      │             │
                    (commentaire     │                      ▼             ▼
                     obligatoire) ◀──┴──────────────── (refus)      VALIDATED
                                                                          │
                                                                   reopen()
                                                              (commentaire optionnel)
                                                                          │
                                                                          ▼
                                                              ENCODING_IN_PROGRESS
```

**Pourquoi pas un statut linéaire strict :** `start()` est une invite optionnelle, pas un
préalable obligatoire — `complete()` reste atteignable directement depuis `ASSIGNED`,
`IN_PROGRESS` ou `DECLARED` (comportement préexistant conservé à l'identique, liberté
instrumentiste établie avant ce lot). `POST /api/missions/{id}/submit` (legacy) et
`POST /api/missions/{id}/encoding/complete` (Lot 7) sont donc **le même point d'entrée
métier** — `MissionEncodingWorkflowService::complete()` — jamais deux implémentations.

**Endpoints** (`MissionEncodingWorkflowController`, préfixe `/api/missions/{id}/encoding`) :

| Endpoint | Transition | Acteur |
|---|---|---|
| `POST .../start` | `ASSIGNED\|IN_PROGRESS → ENCODING_IN_PROGRESS` | Instrumentiste assigné |
| `POST .../complete` | `DECLARED\|ASSIGNED\|IN_PROGRESS\|ENCODING_IN_PROGRESS\|SUBMITTED → SUBMITTED` | Instrumentiste assigné |
| `POST .../validate` | `SUBMITTED → VALIDATED` (verrouille — `encodingLockedAt`) | Manager/Admin |
| `POST .../reject` | `SUBMITTED → ENCODING_IN_PROGRESS`, commentaire **obligatoire** | Manager/Admin |
| `POST .../reopen` | `VALIDATED → ENCODING_IN_PROGRESS`, commentaire optionnel, déverrouille | Manager/Admin |

**Verrouillage — le backend est l'unique garant :** `MissionEncodingGuard` (partagé avec
les endpoints d'écriture Lot 5/6) bloque toute mutation dès que `encodingLockedAt` ou
`invoiceGeneratedAt` est non-null, quel que soit l'acteur. Seul `reopen()` remet
`encodingLockedAt` à `null` — c'est le seul chemin qui le fait. `CLOSED` est un statut
terminal : `reopen()` le rejette explicitement (`ConflictHttpException` dédiée, jamais un
message générique de "mauvais état"). Le frontend ne décide jamais — il reflète
`allowedActions[]`.

**Commentaires manager (`MissionEncodingComment`) :** un reject/reopen avec commentaire
crée une **nouvelle ligne**, jamais une mise à jour d'un champ unique — rien n'est jamais
écrasé ni perdu. Distinct de l'`AuditEvent` de la même transition : l'AuditEvent trace
*que* la transition a eu lieu (fait technique) ; le commentaire porte le *contenu* métier
(matériel manquant, quantité incorrecte, mauvaise firme, intervention incomplète…), pensé
pour être lu par un manager. Exposé dans `GET .../encoding` (`encodingComments[]`).

**Contrôles de cohérence (`coherenceSummary`) :** agrégation mission-level, en mémoire,
des signaux déjà calculés par intervention (Lot 6, D-069) — aucune requête
supplémentaire. Purement informationnel, ne bloque jamais une transition : sert
uniquement au manager pour décider lui-même de valider/refuser.

**Audit — une transition, un événement, jamais sans trace :**
`MISSION_ENCODING_STARTED` / `_COMPLETED` / `_VALIDATED` / `_REJECTED` / `_REOPENED`,
tous écrits par `AuditService::record()` avant le `flush()` (R-05), donc jamais un statut
muté sans audit correspondant.

**Notifications — événement préparé, pas branché :** chaque transition dispatche
`MissionLifecycleChangedMessage` avec un nouveau `MissionChangeType`
(`ENCODING_STARTED`/`_COMPLETED`/`_VALIDATED`/`_REJECTED`/`_REOPENED`, D-056). Le handler
existant (`MissionLifecycleChangedMessageHandler`) les reçoit tous via sa branche par
défaut documentée "unhandled changeType — forward-compatible skip" : le mécanisme
d'instrumentiste-notifié-au-reopen est prêt, aucune notification réelle n'est câblée dans
ce lot (délibéré — l'UX/le contenu des notifications sera décidé avec les maquettes).

**Point d'entrée facturation (Lot 8+, non implémenté ici) :**
`MissionEncodingWorkflowService::isBillable(Mission $mission): bool` — vrai uniquement
si `status === VALIDATED`. `findMissionsReadyForBilling(): Mission[]` — la seule requête
que le futur moteur financier doit poser. Aucune autre logique de facturation n'existe
dans ce service : le découpage garde la validation opérationnelle et le calcul financier
strictement séparés (une facture ne se génère jamais sur une mission "juste encodée").

**Permissions (`MissionVoter`) :** `ENCODING_START` est **instrumentiste-only** — un
manager n'a jamais besoin de "démarrer" l'encodage de quelqu'un d'autre (spec : "manager
consulte / valide / refuse / rouvre", jamais "démarre"). Le Voter et le service imposent
le **même jeu de statuts autorisés** pour chaque transition (défense en profondeur) : un
appel HTTP hors statut est donc toujours refusé au niveau du Voter (`403`), jamais du
service (`409`) — ce dernier ne reste atteignable qu'en cas d'appel direct au service
(tests unitaires, futur appelant interne).

### Flux exécution & valorisation — le réalisé (EPIC Exécution & Valorisation, Lot 1, D-071)

Trois réalités distinctes, jamais fusionnées dans une seule entité :

```
Mission            — le PLANIFIÉ + le cycle de vie du processus (statut, encodage Lot 7)
      │
MissionExecution   — le RÉALISÉ : heures réelles, source, contestations. Aucun montant,
      │                aucun tarif, aucune règle financière, aucun statut financier.
      ▼
FinancialCalculation — la VALORISATION FINANCIÈRE (non implémentée dans ce lot — fondation
                        structurelle uniquement, voir resolveEffectiveDuration() ci-dessous)
```

**MissionExecution remplace InstrumentistService** — renommage de table + colonnes
(migration `Version20260718065425`), jamais une nouvelle table + copie. Relation
`Mission` 1 — 0..1 `MissionExecution` : une mission peut ne pas encore avoir de réalisé
déclaré. Nommage délibérément non-ambigu (`actualStartAt`/`actualEndAt`/
`actualDurationMinutes`, jamais `startAt`/`endAt`/`hours`) pour ne jamais pouvoir être
confondu avec le planifié — voir docs/decisions.md D-071 pour l'analyse complète ayant
mené à cette séparation (challengée et tranchée sur deux tours : d'abord "migrer vers
Mission ?", puis "à quel niveau exactement ?").

**Règle de résolution du réalisé — `MissionExecutionService::resolveEffectiveDuration()` :**
centralisée, déterministe, seul point que le futur moteur financier devra appeler.

```
MissionExecution existe ?
  ├── actualStartAt ET actualEndAt renseignés → durée = end - start (ACTUAL_TIMES)
  ├── sinon, actualDurationMinutes renseigné  → durée = cette valeur (ACTUAL_EXPLICIT)
  └── sinon                                    → repli sur Mission.startAt/endAt (PLANNED)
MissionExecution absente                       → repli direct sur Mission.startAt/endAt (PLANNED)
```

**Cohérence actualStartAt/actualEndAt/actualDurationMinutes** — une seule règle,
appliquée par `MissionExecutionService::updateActuals()`, jamais côté frontend : si les
deux horaires réels sont fournis (dans l'état résultant, pas seulement dans la requête
courante), la durée est **toujours dérivée** des deux — jamais deux sources de vérité.
Fournir les deux horaires ET une durée explicite contradictoire est un `422`, jamais une
acceptation silencieuse. Fournir un seul horaire sans l'autre est également un `422` (un
horaire seul ne décrit aucune durée).

**Contestations (`MissionExecutionDispute`, ex-`ServiceHoursDispute`)** — workflow
inchangé : le chirurgien concerné ouvre, le manager traite et résout. Une seule
contestation `OPEN` à la fois par `MissionExecution` (contrainte unique en base +
vérifiée en code).

**Endpoints legacy conservés** (`ServiceController`, `PATCH /api/missions/{id}/service`,
`POST /api/services/{id}/disputes`, `GET`/`PATCH /api/disputes`) — mêmes URLs, même
forme de payload, désormais délégués à `MissionExecutionService`. `hours` (décimal,
legacy) converti en `actualDurationMinutes` (entier) à l'entrée ; `consultationFeeApplied`/
`status` acceptés sans erreur mais ignorés (champs financiers morts retirés par ce lot).
Nouveaux endpoints additifs `GET`/`PATCH /api/missions/{id}/execution` — la forme cible.

**Correction de sécurité au passage** : l'ancien flux créait une `InstrumentistService`
vide *avant* de vérifier la permission (`findOrCreateService()` appelé avant
`denyAccessUnlessGranted()`). `MissionExecutionVoter::UPDATE`/`VIEW` sont désormais
évalués sur `Mission` — la permission est vérifiée avant toute création paresseuse.

**Champs financiers morts supprimés** (vérifié : aucun chemin de production n'en
dépendait) : `serviceType`, `employmentTypeSnapshot`, `consultationFeeApplied`,
`computedAmount`, statut financier `CALCULATED`/`APPROVED`/`PAID`. Ce dernier était un
vestige d'une tentative antérieure de construire ce que `FinancialCalculation`
construira réellement — jamais piloté ni lu par aucun code de production.

**Hors périmètre de ce lot** (fondation structurelle uniquement) : `FinancialCalculation`
elle-même, tout montant, tout tarif, la bascule de `InstrumentistStatementService`/
`FirmInvoiceService` vers ce nouveau modèle.

### Flux historisation des tarifs (EPIC Exécution & Valorisation, Lot 2, D-072)

Objectif du lot : garantir qu'une modification future d'un tarif ne puisse jamais
modifier rétroactivement la valeur financière d'une mission déjà calculée. Répond de
façon déterministe à "quel tarif était applicable à cette date, pour cette
firme/instrumentiste/intervention/matériel ?" — sans encore construire
`FinancialCalculation` (Lot 3+).

**Append-only — le principe non négociable :** un tarif dont `validFrom` est déjà
atteint (aujourd'hui ou passé) n'est **jamais** réécrit en place — ni le montant, ni la
devise, ni le périmètre. La seule façon de "changer un tarif actif" est
`replaceCurrentRuleFrom()`/`replaceCurrentRateFrom()` : ferme l'ancienne période
(`validTo = effectiveFrom`) et ouvre une nouvelle règle, dans **une seule transaction**
— jamais d'état intermédiaire avec deux règles ouvertes, aucune règle active, ou un
chevauchement.

```
Tarif actuel : 250 EUR, validFrom=2026-01-01, validTo=null
Remplacement : 275 EUR à partir du 2026-08-01
  →  ancienne règle : validFrom=2026-01-01, validTo=2026-08-01 (montant inchangé : 250)
     nouvelle règle : validFrom=2026-08-01, validTo=null, amount=275
Le 1er août 2026 n'utilise QUE la nouvelle règle (validTo EXCLUSIF, voir ci-dessous).
```

**Convention temporelle centralisée** : `validFrom` INCLUSIF, `validTo` EXCLUSIF — le
jour `validTo` lui-même n'appartient déjà plus à cette règle, il appartient à la
suivante. Implémentée une seule fois dans `PricingRule::coversDate()`/`overlapsWith()`
et `InstrumentistRate::coversDate()`/`overlapsWith()` (miroirs exacts). C'est un
changement de comportement assumé par rapport à Lot 1/D-067 (qui traitait `validTo`
comme inclusif) — les tests existants ont été mis à jour en conséquence, jamais
silencieusement laissés à décrire l'ancien comportement.

**Opérations métier disponibles** (`PricingRuleVersioningService`/
`InstrumentistRateService`, seuls points d'écriture — les contrôleurs ne mutent jamais
l'entité directement) :

| Opération | Quand | Ce qu'elle permet |
|---|---|---|
| `createInitialRule()`/`createInitialRate()` | Première règle sur une cible | Toute date (passée documentée, aujourd'hui, future) |
| `scheduleRule()`/`scheduleRate()` | Pré-provisionner avant une entrée en vigueur | `validFrom` strictement future exigée |
| `replaceCurrentRuleFrom()`/`replaceCurrentRateFrom()` | Le cas principal | Ferme l'actuelle + ouvre la nouvelle, atomique |
| `updateFutureRule()`/`updateFutureRate()` | Corriger une erreur de saisie | Seulement si `validFrom` pas encore atteint |
| `cancelFutureRule()`/`cancelFutureRate()` | Annuler avant l'entrée en vigueur | Seule suppression physique légitime |
| `resolveAt()` | Lecture | Date explicite obligatoire, jamais `now()` implicite |

**Immutabilité historique — dès que `validFrom <= aujourd'hui`, la règle appartient à
l'histoire.** "Jamais utilisée" ne suffit pas à autoriser une réécriture rétroactive —
seule la date compte. `PricingRuleWriteService::delete()`/`InstrumentistRateWriteService::
delete()` portent eux-mêmes ce garde-fou (défense en profondeur, pas seulement au niveau
métier) : une suppression physique d'une règle déjà applicable est refusée même en cas
d'appel direct au service bas niveau.

**Résolution par relations métier réelles, jamais par code libre** : une règle
`INTERVENTION_FEE` référence `InterventionType` par FK (pas par
`MissionIntervention.code`, un simple instantané figé à l'affichage) ; une règle
`MATERIAL_FEE` référence `MaterialItem` par FK, dont la firme est celle du catalogue —
une intervention d'une firme peut contenir du matériel d'autres firmes, chaque ligne se
résout indépendamment. `PricingRuleResolver`/`InstrumentistRateResolver` restent
inchangés dans leur signature (déjà conformes : date explicite, jamais `now()`).
D-172 : la date de prise d'effet d'un `InstrumentistRate` se déplace (rétroactivement aussi)
par `InstrumentistRateService::changeEffectiveDate()` ; `InstrumentistRateStalenessService`
rejoue le résolveur à la date de chaque ligne pour signaler un calcul non verrouillé devenu
obsolète (ni approuvable ni verrouillable avant recalcul manuel).

**Concurrence** : verrouillage pessimiste déterministe réutilisé tel quel
(`PricingRuleWriteService`, prouvé par `PricingRuleConcurrencyTest` — inchangé) ;
`InstrumentistRateWriteService` en est le miroir exact, verrou posé sur l'instrumentiste
lui-même (seule entité garantie présente avant qu'une `InstrumentistRate` ne puisse
exister). `replaceCurrentRuleFrom()`/`replaceCurrentRateFrom()` orchestrent
`update()`+`create()` dans une transaction imbriquée unique (Doctrine DBAL gère
nativement le nesting via son compteur de transactions — le commit réel n'a lieu qu'à
la sortie de la méthode orchestratrice).

**Audit sans Mission à rattacher** : `AuditEvent.mission` devient nullable (élargissement
de contrainte, aucune donnée existante affectée) — `AuditService::recordGlobal()`
couvre les événements catalogue/tarifaires (`PRICING_RULE_*`, `INSTRUMENTIST_RATE_*`),
`AuditService::record()` reste inchangé pour tout événement de cycle de vie mission.

**Legacy `User.hourlyRate`/`consultationFee`** : conservés tels quels, endpoint
`PATCH /api/instrumentists/{id}/rates` inchangé dans ce lot (autosave manager existant).
Backfill : une première `InstrumentistRate` créée pour chaque utilisateur ayant
actuellement un tarif, `validFrom = DATE(User.createdAt)` (meilleure date métier-
compatible réellement disponible dans le schéma actuel — voir migration
`Version20260718121937` pour la justification complète). Aucun backfill appliqué aux
`PricingRule` existantes : une règle `validFrom = null` est la sémantique D-067 "valide
depuis toujours", délibérée et correcte — pas une donnée ambiguë à deviner.

**Hors périmètre de ce lot** : `FinancialCalculation`, `RemunerationLine`, toute
bascule de `FirmInvoiceService`/`InstrumentistStatementService`, tout paiement, toute
correction financière.

---

### Flux valorisation financière (EPIC Exécution & Valorisation, Lot 3, D-073)

```
Mission (VALIDATED) + MissionExecution (réalisé, Lot 1)
       + MissionIntervention[]/MaterialLine[] (interventions/matériel encodés)
       + PricingRule/InstrumentistRate (tarifs historisés, Lot 2)
                              │
                              ▼  FinancialCalculationService::calculate(mission, actor)
                    verrou pessimiste sur Mission
                    assertEligible() : VALIDATED + instrumentiste assigné
                    aucun calcul actif existant (sinon 409, utiliser recalculate())
                              │
                    résout TOUS les tarifs, collecte TOUTES les anomalies
                              │
              ┌───────────────┴────────────────┐
              ▼ anomalies                       ▼ aucune anomalie
    audit FINANCIAL_CALCULATION_FAILED    FinancialCalculation (CALCULATED, v1)
    (committé — voir piège ci-dessous)    + FinancialCalculationLine[]
    422 FINANCIAL_CALCULATION_ANOMALIES   audit FINANCIAL_CALCULATION_CREATED
    aucun calcul persisté                          │
                                          approve() → APPROVED → lock() → LOCKED
                                                       │
                                          recalculate() tant que non LOCKED :
                                          ancien → SUPERSEDED, nouveau → CALCULATED (v+1)
```

`FinancialCalculationService` — seul point d'entrée métier ; les contrôleurs ne
construisent jamais les lignes. `resolveEffectiveAt(Mission)` centralise l'unique règle
de date : `MissionExecution.actualStartAt` si connu, sinon `Mission.startAt` — jamais
`now()`. Durée instrumentiste exclusivement via
`MissionExecutionService::resolveEffectiveDuration()` (Lot 1) — jamais dupliquée.

**Pas de statut DRAFT** : un calcul est construit entièrement en mémoire (résolution de
tous les tarifs, collecte de toutes les anomalies) puis persisté en un seul bloc, ou pas
du tout — un `DRAFT` n'aurait jamais eu de transition observable.

**Piège de transaction découvert et corrigé pendant ce lot** : auditer un échec puis
lever l'exception *à l'intérieur* du même `wrapInTransaction()` provoque le rollback de
l'audit lui-même (`EntityManager::wrapInTransaction()` appelle `close()` sur
l'EntityManager dès qu'une exception le traverse). `buildAndPersist()` ne lève donc plus
jamais d'exception elle-même — elle retourne `null` + les anomalies par référence ;
`calculate()`/`recalculate()` auditent l'échec **à l'intérieur** de la transaction (qui
se termine alors normalement, committant l'audit), puis lèvent
`FinancialCalculationAnomaliesException` **après** la fin de `wrapInTransaction()`.
Trouvé par un test d'intégration réel (pas un mock) vérifiant la présence de l'AuditEvent
après l'échec.

**Politique d'arrondi** : convention decimal-string du projet (jamais de float), comme
`FirmInvoiceService`/`InstrumentistStatementService`. Heures arrondies à 4 décimales,
montant total à 2 décimales — une seule fois, jamais en cascade.

**Intégration Lot 7** : `MissionEncodingWorkflowService::reopen()` (D-070) gagne une
garde — une mission avec un `FinancialCalculation` `LOCKED` ne peut plus être réouverte
(409). Requête directe via l'`EntityManager` déjà injecté, pas de dépendance au
`FinancialCalculationService` complet (seule exception sanctionnée à "ne pas toucher les
lots précédents sans nécessité démontrée").

**Concurrence** : verrou pessimiste sur `Mission`, même mécanisme que
`PricingRuleWriteService`/`InstrumentistRateService` (Lot 2) — prouvé par un test de
concurrence à connexions DBAL réellement distinctes.

**Hors périmètre de ce lot** : bascule de `FirmInvoiceService`/
`InstrumentistStatementService` vers les lignes figées de `FinancialCalculation`, tout
paiement, toute correction financière additive, table `Settlement`, conversion de
devises.

---

### Flux bascule des documents financiers (EPIC Exécution & Valorisation, Lot 4, D-074)

```
FinancialCalculation (APPROVED ou LOCKED) + FinancialCalculationLine[] (FIRM_*/INSTRUMENTIST_*)
                              │
                              ▼  previewEligibleLines(cible, devise, période) — lecture seule
                    lignes non assignées, devise/bénéficiaire/période/statut filtrés
                              │
                              ▼  firme : createDraft() … generateDraft() (D-135/D-137)
                              ▼  instrumentiste : createFromEligibleLines(cible, devise, période, lineIds, actor)
                    verrou pessimiste sur chaque FinancialCalculation distinct (id croissant)
                    revérifie CHAQUE ligne sous verrou (jamais confiance dans le preview)
                              │
              ┌───────────────┴────────────────┐
              ▼ une ligne inéligible            ▼ toutes éligibles
    DocumentLineSelectionException        FirmInvoice/InstrumentistStatement (GENERATED)
    (toutes les anomalies, un seul       + lignes documentaires (snapshots copiés,
     rapport) — RIEN persisté             financialCalculationLine rattachée, UNIQUE)
                                           FinancialCalculationService::lock() par calcul
                                           (APPROVED → LOCKED, idempotent si déjà LOCKED)
                                                       │
                                          markSent() (existant, inchangé) → SENT
                                          audit FIRM_INVOICE_ISSUED / _STATEMENT_ISSUED
                                                       │
                                          cancel() : GENERATED → CANCELLED uniquement,
                                          libère les lignes documentaires (jamais le calcul)
```

`FinancialCalculationLine` = vérité monétaire ; `FirmInvoiceLine`/
`InstrumentistStatementLine` = présentation documentaire et affectation. Les services ne
résolvent plus jamais `PricingRule`/`InstrumentistRate`, ne relisent plus
`User.hourlyRate`/`consultationFee`, ne recalculent plus de durée/quantité/prix
unitaire/total — montants et snapshots copiés exactement depuis
`FinancialCalculationLine`.

**Chemin unique depuis D-121 (2026-09-14)** : `preview()`/`generate()` (legacy, recalculait
depuis `PricingRule` à la génération) ont été supprimés — jamais utilisés en production
(0 document `legacySource = true` constaté avant suppression). Seul reste
`previewEligibleLines()` et, côté firme, le brouillon `createDraft()`/`generateDraft()`
(D-137 — la génération directe firme a été supprimée ; le décompte instrumentiste garde
`createFromEligibleLines()`), qui consomment exclusivement des
`FinancialCalculationLine` déjà figées. `FirmInvoiceLine.financialCalculationLine`/
`InstrumentistStatementLine.financialCalculationLine` (`isLegacy()`) restent en place pour
distinguer un éventuel document historique antérieur à D-074, mais plus aucun document
créé aujourd'hui ne peut être `legacySource = true`.

**Pas de nouvel état DRAFT observable** : le document est produit `GENERATED` en un seul
appel atomique — même raisonnement que "pas de DRAFT" pour `FinancialCalculation` (D-073).
`SENT` (transition `markSent()` existante, inchangée) reste le vrai point d'engagement
vis-à-vis du tiers.

**Calcul partiellement documenté (§11/§30)** : une mission produit typiquement plusieurs
lignes (intervention firme, matériel firme, prestation instrumentiste) sur le **même**
`FinancialCalculation` — verrouillé dès la première ligne facturée/décomptée, les autres
restent sélectionnables tant qu'elles ne sont pas elles-mêmes affectées
(`hasUnassignedFirmLines()`/`hasUnassignedInstrumentistLines()`/`isFullyDocumented()`).
Annuler un document **ne déverrouille jamais** le calcul (politique explicite, jamais
automatique).

**Anti-double facturation — trois niveaux** : applicatif (revérification sous verrou
avant rattachement), base de données (`UNIQUE(financial_calculation_line_id)` sur les
deux tables de lignes), transaction (sélection + création + rattachement + verrouillage,
atomique). Concurrence prouvée par `FirmInvoiceConcurrencyTest` (connexions DBAL
réellement distinctes, même méthode que le Lot 3).

**PDF inchangés** : les templates ne lisaient déjà que des champs snapshot — aucune
modification nécessaire (confirmé, pas de refonte graphique).

**Hors périmètre de ce lot** : gestion des documents `SENT`/`PAID`, paiements,
rapprochement bancaire, corrections financières additives, notes de crédit, table
`Settlement`, conversion de devises, refonte UX.

---

### Flux émission et paiement (EPIC Exécution & Valorisation, Lot 5, D-075)

```
FirmInvoice/InstrumentistStatement (GENERATED)
                              │
                              ▼  issue(document, actor)
                    numéro attribué si absent, sentAt, audit *_ISSUED
                              │
                        (GENERATED → SENT)
                              │
                              ▼  DocumentPaymentService::recordPayment(document, ...)
                    verrou pessimiste sur le document, refresh() sous verrou
                    solde recalculé (somme des Payment existants)
                              │
              ┌───────────────┴────────────────┐
              ▼ dépasse le solde / devise ≠     ▼ montant valide
    PAYMENT_EXCEEDS_REMAINING (422)       Payment créé (append-only)
    PAYMENT_CURRENCY_MISMATCH (422)       audit DOCUMENT_PAYMENT_RECORDED
    aucun Payment créé                    + DOCUMENT_PARTIALLY_PAID ou _FULLY_PAID
                                                       │
                                          PaymentStatus dérivé : UNPAID → PARTIALLY_PAID
                                          → PAID (remainingAmount = 0, automatique)
```

**Deux dimensions jamais mélangées** : `InvoiceStatus` (documentaire — `GENERATED`/
`SENT`/`PAID`/`CANCELLED`, ce dernier cas legacy conservé pour compatibilité) reste la
seule source de vérité sur *où en est le document dans son cycle d'émission* ;
`PaymentStatus` (financier — `UNPAID`/`PARTIALLY_PAID`/`PAID`, **jamais persisté**,
toujours dérivé par `DocumentPaymentService::computeBalance()`) répond à *combien reste
dû*. Un document intégralement payé via le nouveau flux reste `InvoiceStatus::SENT` —
jamais réécrit en `PAID`, cette valeur restant réservée au chemin legacy
`markPaid()` (Lot 1, inchangé).

**Modèle Payment — table unique polymorphe** : un seul `DocumentPaymentService` sert
`FirmInvoice` et `InstrumentistStatement` via l'interface partagée `PayableDocument`
(§18 du lot) — jamais de duplication de la logique de paiement par type de document.
`Payment.documentType`/`documentId` (pas de FK Doctrine, impossible nativement vers deux
tables) sont validés au niveau applicatif, jamais devinés.

**Solde toujours calculé** : `grossAmount`/`paidAmount`/`remainingAmount` ne sont jamais
stockés en doublon — `paidAmount` = somme des `Payment` existants (ou `grossAmount` si
un document legacy est déjà `PAID` sans aucun `Payment`, compatibilité assurée sans
reconstruction rétroactive). `PaymentStatus::PAID` est une conséquence directe du calcul
dès que `remainingAmount <= 0`, jamais un champ à muter explicitement.

**Anti-surpaiement + concurrence** : `recordPayment()` reverrouille le document
(`PESSIMISTIC_WRITE`) et relit le solde sous ce verrou avant d'accepter un nouveau
paiement — un dépassement concurrent est structurellement impossible, prouvé par
`DocumentPaymentConcurrencyTest` (connexions DBAL réellement distinctes, même méthode
que les Lots 2-4).

**Émission (`issue()`) sans rupture du contrat existant** : `markSent()` (endpoint
`/send` existant, inchangé pour le frontend) délègue désormais à `issue()` pour la
transition elle-même — `issue()` est le nouveau point d'entrée canonique
(`POST /{id}/issue`, sans envoi d'email), `markSent()`/`/send` restent responsables de
l'email en plus. Réutilise les audits `FIRM_INVOICE_ISSUED`/
`INSTRUMENTIST_STATEMENT_ISSUED` (créés au Lot 4, jamais câblés jusqu'ici) plutôt que
d'introduire un `DOCUMENT_SENT` redondant.

**Annulation inchangée** : la politique du Lot 4 (`GENERATED` annulable,
`SENT`/`PAID` jamais) s'applique identiquement, avec ou sans paiement enregistré.

**Hors périmètre de ce lot** : notes de crédit, corrections financières additives après
paiement, recalcul de montants existants, rapprochement bancaire automatisé, conversion
de devises, refonte UX.

---

### Flux corrections financières additives (EPIC Exécution & Valorisation, Lot 6, D-076)

```
FirmInvoice/InstrumentistStatement STANDARD (SENT ou PAID)
                              │
                              ▼  FinancialCorrectionService::createCreditNote()/createDebitNote()
                    verrou pessimiste sur le document RACINE, refresh() sous verrou
                    assertRootEligible() — STANDARD + SENT/PAID uniquement
                    validation de CHAQUE ligne (anomalies collectées, jamais un échec
                    sur la première trouvée)
                              │
              ┌───────────────┴────────────────────┐
              ▼ racine GENERATED / déjà une         ▼ toutes les lignes valides
                correction                    Note de crédit/débit créée (GENERATED,
    CORRECTION_NOT_ELIGIBLE (409)             sans numéro, sans effet sur le solde)
              ▼ ≥1 ligne invalide              audit CREDIT_NOTE_CREATED/DEBIT_NOTE_CREATED
    CORRECTION_VALIDATION_FAILED (422)                    │
    aucun document créé                                   ▼  FinancialCorrectionService::issueCorrection()
                                                  délègue à FirmInvoiceService::issue()/
                                                  InstrumentistStatementService::issue()
                                                  (numéro définitif, sentAt, audit *_ISSUED)
                                                  + FINANCIAL_CORRECTION_ISSUED
                                                  + DOCUMENT_NET_BALANCE_CHANGED (si le
                                                    solde net racine change réellement)
                                                             │
                                                  (GENERATED → SENT — c'est SEULEMENT
                                                   maintenant qu'elle compte dans
                                                   computeBalance() du document racine)
```

**Modèle retenu — extension, jamais de nouvelle entité "Settlement"** :
`FirmInvoice`/`InstrumentistStatement` gagnent `documentType`
(`STANDARD`/`CREDIT_NOTE`/`DEBIT_NOTE`) + `correctsDocument` (self-FK, toujours vers la
racine `STANDARD`, jamais une correction de correction). Les lignes documentaires
gagnent `reasonCode` + `originalDocumentLine` (self-FK **sans** contrainte d'unicité,
contrairement à `financialCalculationLine` — une même ligne d'origine peut être
référencée par plusieurs corrections).

**Convention de signe centralisée** : montants toujours positifs en base ;
`FinancialDocumentType::signCoefficient()` porte seul le signe économique
(`CREDIT_NOTE` = -1, sinon +1) — jamais de double convention.

**Seules les corrections `ISSUED` comptent** : `DocumentPaymentService::computeBalance()`
(étendu Lot 6) ignore toute correction encore `GENERATED` dans `creditNotesAmount`/
`debitNotesAmount` — une correction en brouillon reste annulable sans jamais influencer
silencieusement ce qui est dû. `netDocumentAmount = originalGrossAmount -
creditNotesAmount + debitNotesAmount` ; `remainingAmount`/`overpaidAmount` en dérivent
(voir D-076 pour les formules complètes).

**Deux garde-fous cumulés (notes de crédit)** : par ligne d'origine (crédits cumulés
`GENERATED`/`SENT`/`PAID`, jamais `CANCELLED`, ≤ montant original de la ligne) et pour
le document entier (`netDocumentAmount` projeté jamais négatif) —
`FinancialCorrectionService::assertCreditLimits()`, exécuté sous le même verrou
pessimiste que la création elle-même.

**Paiements et remboursements — toujours rattachés à la racine** : politique explicite
retenue parmi les deux proposées par le lot — `DocumentPaymentService::resolveRoot()`
(`$document->getCorrectsDocument() ?? $document`) garantit qu'un paiement/remboursement
n'est jamais rattaché à une correction, même si l'appelant lui en passe une par erreur.
`Payment` (Lot 5, append-only, inchangé) étend uniquement avec `direction`
(`INBOUND`/`OUTBOUND`) — un remboursement est un nouveau `Payment` `OUTBOUND`, jamais
une modification d'un `Payment` existant. `recordRefund()` reverrouille le document
racine et relit `overpaidAmount` sous ce verrou avant d'accepter — même mécanisme
anti-dépassement que `recordPayment()` (Lot 5), prouvé par
`FinancialCorrectionConcurrencyTest` (connexions DBAL réellement distinctes).

**Numérotation — préfixe distinct, même stratégie** : `FIRM-CN-YYYY-NNN`/
`FIRM-DN-YYYY-NNN` (factures), `STMT-CN-YYYY-NNN`/`STMT-DN-YYYY-NNN` (décomptes,
`InstrumentistStatement.number` — champ nouveau, un décompte STANDARD n'a jamais reçu
de numéro et continue de ne pas en recevoir). Attribué uniquement à l'émission, jamais
sur un brouillon — même garantie `COUNT(...) + 1` + `UNIQUE` en base que les Lots 4/5.

**Endpoints dédiés pour l'émission** : `POST /api/firm-invoice-corrections/{id}/issue`
et `POST /api/instrumentist-statement-corrections/{id}/issue` vivent dans deux
contrôleurs séparés (`FirmInvoiceCorrectionController`/
`InstrumentistStatementCorrectionController`) — la ressource "correction" partage l'id
de sa table avec le document racine et n'est donc pas adressable sous le préfixe de
route existant (`/api/firm-invoices/{id}`, déjà pris par le document lui-même).

**Legacy — aucune reconstruction** : une correction sur un document `legacySource =
true` référence uniquement la ligne documentaire legacy ; aucune
`FinancialCalculationLine` n'est jamais reconstruite rétroactivement (§24 du lot, même
politique que D-074 §19).

**Atomicité** : toute la construction d'une correction (validation de toutes les
lignes, limites cumulées, persistance, numérotation, audit) tient dans une seule
transaction — une ligne invalide annule tout, aucun document partiel, prouvé par
`test_invalid_correction_line_creates_no_partial_document`.

**Hors périmètre de ce lot** : rapprochement bancaire automatisé, conversion de
devises, refonte UX, modification/suppression d'un paiement existant (toujours
interdite).

---

### Flux statistiques financières manager (EPIC Pilotage financier, Lot 7, D-077)

```
GET /api/financial-statistics/overview?from=...&to=...&firmId=...
                              │
                              ▼  FinancialStatisticsRequestParser::parseFilter()
                    résolution période (timezone métier D-066, jamais now()),
                    validation stricte (422 si incohérente)
                              │
                              ▼  FinancialStatisticsQueryService::overview()
        ┌─────────────┬───────────────┬────────────────┬──────────────────┐
        ▼             ▼               ▼                ▼                  ▼
   activityRow() generatedValue  documentedValue   cashFlowByCurrency  openBalance
   (Mission/     ByCurrency()    ByCurrency()      ()                  ByCurrency()
   MissionExec.) (FinancialCalc  (FirmInvoice/     (Payment,           (documentBalance
                 ulationLine,    InstrumentistStmt sens réel dérivé    DerivedTable(),
                 calcul ACTIF)   + corrections     de (documentType,   même formule que
                                 ISSUED, même       direction) —       DocumentPayment
                                 formule que        D-077)             Service::compute
                                 computeBalance())                     Balance())
        └─────────────┴───────────────┴────────────────┴──────────────────┘
                              │  fusion par devise en PHP (union des clés, jamais un
                              ▼  total artificiel entre devises différentes — §5 du lot)
                    FinancialOverviewDto { activity, currencies[] }
```

**Sources de vérité disjointes, jamais mélangées (§2 du lot, D-077)** : activité
(Mission/MissionExecution, sans devise propre), valeur générée
(FinancialCalculationLine d'un calcul ACTIF — CALCULATED/APPROVED/LOCKED, jamais
SUPERSEDED/CANCELLED), valeur documentée (FirmInvoice/InstrumentistStatement STANDARD
émis + corrections ISSUED, jamais GENERATED), flux monétaires (Payment append-only).
Chaque service (`FinancialStatisticsQueryService` pour overview/timeseries/pipeline,
`FinancialStatisticsRankingService` pour les classements,
`FinancialStatisticsDrilldownService` pour missions/calculations/documents) agrège en
SQL natif (DBAL, jamais DQL avec hydratation complète) — §22 du lot.

**Table dérivée `documentBalanceDerivedTable()` — formule unique, jamais dupliquée en
PHP** : réplique exactement `DocumentPaymentService::computeBalance()` (Lot 5/6) en SQL
pour chaque document racine STANDARD (crédits/débits ISSUED, paiements/remboursements,
compatibilité legacy PAID-sans-Payment) — réutilisée par `invoicedNetAmount`/
`statementNetAmount`, `openFirmBalance`/`openInstrumentistBalance`, et les compteurs du
pipeline (`issuedInvoicesWithOpenBalance`, `overpaidDocumentsAwaitingRefund`) — jamais
un appel PHP par document, jamais une seconde formule qui pourrait diverger de Lot 6.

**Cash flow réel ≠ Payment.direction seul (§20 du lot, piège identifié et documenté)** :
`direction=INBOUND` signifie "règle le document", pas "argent entrant en caisse" — sur
un `InstrumentistStatement`, `INBOUND` est un décaissement réel (l'entreprise paie
l'instrumentiste). `paymentsIn`/`paymentsOut` dérivent donc de
`(Payment.documentType, Payment.direction)` combinés :
```
paymentsIn  = (FIRM_INVOICE, INBOUND) + (INSTRUMENTIST_STATEMENT, OUTBOUND)
paymentsOut = (INSTRUMENTIST_STATEMENT, INBOUND) + (FIRM_INVOICE, OUTBOUND)
```
Un bug réel de ce type (`documentPopulationClause()` ne propageait `instrumentistId`
que vers `InstrumentistStatement`, jamais vers `FirmInvoice`, contrairement à `firmId`
qui était propagé symétriquement) a été détecté et corrigé pendant le développement de
ce lot — voir `test_instrumentist_statement_inbound_payment_counts_as_cash_out`.

**Classements (`by-firm`/`by-instrumentist`/`by-surgeon`/`by-intervention`/
`top-materials`)** : agrégation SQL groupée par (bénéficiaire, devise) — un résultat
borné par le nombre de firmes/instrumentistes/chirurgiens/types d'intervention/matériels
distincts, jamais par le volume de missions ou de lignes financières brutes — puis
tri/pagination en PHP sur cet ensemble déjà réduit (§22 : ce n'est pas l'agrégation PHP
interdite). Libellés toujours issus des snapshots de `FinancialCalculationLine` (jamais
le catalogue actuel) sauf deux limites documentées (D-077) : `surgeonNameSnapshot`
(aucun snapshot chirurgien n'existe dans le modèle, lu en direct via `Mission.surgeon`)
et `materialReferenceSnapshot` (idem, lu en direct via `MaterialItem.referenceCode`,
donnée d'identification jamais tarifaire).

**Pipeline financier** : neuf compteurs disjoints construits sur les mêmes tables,
jamais un double comptage (ex. "calcul approuvé sans document" et "calcul partiellement
documenté" utilisent des `EXISTS`/`NOT EXISTS` structurellement exclusifs sur les mêmes
lignes financières).

**Drill-down** : `FinancialStatisticsDrilldownService` réutilise exactement les mêmes
filtres de population/période que les agrégats (mêmes noms de query params) — un
manager retrouve toujours la liste source exacte d'un chiffre affiché.

**Index ajoutés (Lot 7 uniquement, aucune colonne/contrainte nouvelle)** :
`financial_calculation_line(effective_at, line_type)`, `firm_invoice`/
`instrumentist_statement(sent_at, status, document_type, currency)`,
`payment(paid_at, direction, document_type, document_id)`, `mission(start_at, status)`,
`mission_execution(actual_start_at)` — voir migration `Version20260719065527`.

**Hors périmètre de ce lot** : export comptable, prévisionnel financier, rapprochement
bancaire, graphiques frontend complexes, refonte UX complète.

---

## 7. Flux planning

> **Note D-079 (2026-07-20)** : le moteur Planning V1 (`PlanningGeneratorService`,
> `PlanningTemplate`/`PlanningSlot`, `PlanningGenerationController`,
> `PlanningDeployController`, `PlanningVersionDetailPage.tsx`, `DeployModal.tsx`) a
> été entièrement supprimé — un audit de réachabilité a confirmé zéro lien UI restant
> et une incompatibilité de fond (l'aperçu V1 est recalculé depuis des gabarits sans
> rapport avec le contenu réel d'une version générée par V2). Voir l'errata "2" de
> D-048 dans `docs/decisions.md` pour le détail complet de l'audit et de la
> suppression. Planning V2 (`PlanningGeneratorServiceV2`, fin de ce chapitre) est
> désormais l'unique moteur de génération/déploiement — il n'a jamais dépendu de
> `PlanningTemplate`/`PlanningSlot`, il utilise `ShiftPeriodConfig`.
>
> `PlanningDeploymentService` (déploiement DB) et `PlanningDeployPdfsMessageHandler`
> (PDFs/emails asynchrones post-déploiement) restent actifs — ils étaient déjà
> partagés entre V1 et V2 avant cette suppression, et servent maintenant
> exclusivement le flux V2 (`/api/planning/v2/deploy`,
> `PlanningV2GenerationController`). `PlanningScoreService` reste actif également
> (utilisé par les alertes de réassignation V2), seul l'endpoint V1
> `GET /api/missions/{id}/suggested-instrumentists` qui l'exposait a été supprimé
> (0 appelant frontend).

### Page planning publié (`PlanningSchedulePage`)

La page `/app/m/planning/schedule` ("Planning" dans la sidebar) affiche les missions publiées dans le **même format de tableau** que `PlanningGeneratePage`.

**Source :** `GET /api/missions?from=...&to=...&siteId=...` (limit 500). DRAFT et REJECTED exclus côté frontend.

**Colonnes :** Jour (rowSpan) | Date (rowSpan) | Chirurgien | Période | Instrumentiste | Site | Statut

**Statut mission :** chip coloré — À réserver (OPEN, bleu outlined), Assigné (vert), Soumis, Validé, Déclaré, Clôturé.

**Instrumentiste éditable inline :** `<Select>` pour OPEN et ASSIGNED → `POST /api/missions/{id}/assign-instrumentist`. Read-only pour SUBMITTED / VALIDATED / CLOSED.

**Chargement manuel :** bouton "Charger le planning" — `useQuery({ enabled: false })` + `refetch()` explicite.

---

### Planning vivant — vie du planning après déploiement (D-052)

Un planning déployé n'est pas figé. Chaque `Mission` publiée continue d'évoluer indépendamment de la `PlanningVersion` qui l'a créée.

**Cycle de vie d'une Mission post-déploiement :**

```
  DRAFT → OPEN → ASSIGNED → SUBMITTED → VALIDATED → CLOSED
              ↑        ↓
          (release) (claim / réassignation)
               ↓
           CANCELLED  (Batch 15 — mission annulée par manager)
```

**Règle structurante** : toute modification post-déploiement opère via un endpoint Mission dédié, jamais par un nouveau cycle generate/deploy.

**Endpoints post-déploiement (Batch 15) :**

```
POST /api/missions/{id}/release                 ASSIGNED → OPEN (manager ouvre au pool)
POST /api/missions/{id}/cancel                  OPEN → CANCELLED (manager annule)
POST /api/missions/{id}/claim                   OPEN → ASSIGNED (instrumentiste claim — existant)
POST /api/missions/{id}/assign-instrumentist    Réassignation directe (manager — existant, étendu)
GET  /api/missions/{id}/audit                   Historique des modifications
GET  /api/planning/versions/{id}/coverage-summary  Bilan de couverture en temps réel
```

**Séparation des responsabilités post-déploiement (D-056) :**

```
Contrôleur / Alert handler
        │
        ▼
MissionPostDeployService          — validation, mutation d'état, AuditEvent, dispatch message
        │ dispatch (async)
        ▼
MissionLifecycleChangedMessage    — snapshot: missionId, changeType, actorId, payload, occurredAt
        │
        ▼
MissionLifecycleChangedMessageHandler   — tous les effets de bord:
        │  ├── CLAIMED  → NotificationEvent(SURGEON_POST_COVERED) + push chirurgien
        │  ├── RELEASED → NotificationEvent(SURGEON_POST_UNCOVERED) + push chirurgien
        │  ├── Autres changeTypes → log + skip (forward-compatible)
        │  └── Future: coverage hook, history projection, webhooks, Slack, analytics
        ▼
EntityManager::flush()            — chaque effet de bord isolé dans try/catch
```

**Traçabilité** : chaque action post-deploy crée un `AuditEvent` (acteur, type, payload snapshot) et déclenche les `NotificationEvent` appropriés via `NotificationPreferenceResolver`. Les noms des personnes sont snapshotés dans le payload pour préserver la lisibilité à long terme.

**Changement d'instrumentiste par un manager (D-181)** :

```
/reassign · /reassignments · alerte /reassign
        │  (MissionVoter::REASSIGN par mission)
        ▼
MissionReassignmentService        — une opération : chaque mission contrôlée et validée seule,
        │                           résultat mission par mission (DONE / FAILED + code)
        ▼
MissionPostDeployService::reassign()  (DIRECT)  ou  ::relay()  (RELAY : mission de relais liée)
        │  verrou mission, MissionReassignmentPolicy, expectedInstrumentistId, éligibilité, audit
        ▼
MissionReassignmentNotificationMessage (async, un par opération, changements réels seulement)
        ▼
MissionReassignmentNotificationMessageHandler → NotificationDispatcher::dispatchBatch
        MISSION_REASSIGNMENT_NOTICE : un e-mail par destinataire et par opération
        (ancienne / nouvelle instrumentiste, chirurgien), statut lu par
        GET /api/missions/reassignment-operations/{operationId}
```

**Annulation par un manager (D-182)** — une mission annulée est une mission non réalisée :

```
/cancel (programme annulé)                 /cancel-as-replaced (doublon d'une mission existante)
        │  MissionVoter::CANCEL                    │  MissionVoter::CANCEL (+ APPROVE_DECLARED)
        │                                          ▼
        │                          MissionReplacementService — une transaction, deux verrous :
        │                            compatibilité, validation éventuelle de la déclaration,
        │                            MISSION_KEPT_AS_REPLACEMENT
        ▼                                          ▼
MissionPostDeployService::cancelByManager()  — MissionCancellationPolicy, encodage archivé,
        │                                      calculs ouverts annulés, audit
        ▼                                          ▼
MissionLifecycleChangedMessage(CANCELLED)  MissionReassignmentNotificationMessage (mode REPLACED)
  → PLANNING_MISSION_CANCELLED               → MISSION_REASSIGNMENT_NOTICE (changement
    (instrumentiste, chirurgien)               d'instrumentiste, mission confirmée)
```

### Vérification manuelle des conflits — filet de sécurité (Lot 6, D-106)

Trois niveaux de sécurité coexistent sur Planning V2 : **prévention** (D-101, revalidation
backend systématique de toute affectation), **réaction automatique** (D-103/D-104/D-105,
neutralisation/restauration déclenchée par les événements Absence), et **audit manuel** —
`POST /api/planning/versions/{id}/verify-conflicts` (manager uniquement, `PlanningVoter::
PLANNING_MANAGE`), qui re-scanne un `PlanningVersion` déjà `ACTIVE` pour rattraper ce qui
aurait échappé aux deux premiers niveaux (données historiques, race condition, trou d'un
lot antérieur). **Jamais une régénération** — travaille sur l'état courant, missions
comprises.

```
Contrôleur (PlanningVersionController::verifyConflicts)
        │
        ▼
PlanningVersionAuditService::verify()   — orchestrateur pur, aucune règle métier propre
        │
        ├── AbsenceMissionReactionService::reconcileMissionAgainstCurrentAbsences()
        │       → fait objectif (absence en cours) → correction automatique (release/cancel)
        ├── AbsenceImpactReconciliationService::reconcile{Cancelled,Released}MissionIfNoLongerJustified()
        │       → restauration oubliée, jamais si une absence/décision manager la justifie encore
        ├── PlanningConflictDetectionService::syncAlertsForMission()
        │       → SCHEDULE_CONFLICT (D-091, inchangé) — jamais une mutation, toujours une PlanningAlert
        ├── PlanningAlertService::createIfNotDuplicate()/resolve()
        │       → INSTRUMENTIST_INACTIVE (D-106) — alerte uniquement, décision utilisateur explicite
        └── PlanningConflictDetectionService::reconcileConflictAlertsInvolving()  (D-167)
                → toutes les alertes de conflit actives du périmètre opérationnel, tout statut de
                  mission, des deux côtés de la paire : RESOLVED si le conflit a disparu
```

Chaque primitive réutilisée est déjà individuellement idempotente (garde de statut,
`createIfNotDuplicate()`, `resolve()`) — un second scan sur données inchangées retourne
`issuesFound: 0`. Aucune transaction globale : chaque Mission a sa propre mutation déjà
transactionnelle ; une anomalie isolée est journalisée et n'interrompt jamais le reste du
scan. Voir docs/decisions.md D-106 pour le détail des catégories et des choix de conception.

### Salles opératoires disponibles — annonce aux chirurgiens (D-161)

Remplace l'e-mail automatique « Libération de salle » (Lot A ci-dessous, retiré) : la création
technique d'un créneau et son annonce sont deux opérations distinctes.

```
AbsenceImpactCoordinator (création / modification d'absence)
        │
        ├── ReleasedOperatingRoomSlotService::onAbsenceCreated()/onAbsenceUpdated()
        │       → renvoie les ids des créneaux RÉELLEMENT créés par cet appel
        │         (déjà existant, poste remplacé, à valider, collision : jamais renvoyés)
        └── ReleasedRoomSlotsCreatedMessage (async, seulement si ≥ 1 créneau créé)
                ▼
        ReleasedRoomAvailabilityNotifier::announce()
                ├── relit les créneaux : encore AVAILABLE et pas passés
                ├── AbsenceCommunicationSiteConfig::notifyColleaguesEnabled (site)
                ├── UserRepository::findSurgeonsAffiliatedToSite() — actifs, jamais l'absent
                └── NotificationDispatcher::dispatchBatch() — ROOM_SLOT_AVAILABLE
                        in-app par salle, 1 push + 1 e-mail max par destinataire et opération,
                        canaux décidés par NotificationPreferenceResolver
                        (défaut : in-app + push, e-mail désactivé), clé `room_slot:{id}`

AvailableRoomsBackfillCommand → ReleasedOperatingRoomSlotService (création seule, jamais d'annonce)
```

Le push et l'élément in-app ouvrent `/app/s/planning/salles-disponibles?slot={id}`. La page
relit le créneau (`GET /api/me/available-rooms/{id}`, mêmes règles de visibilité que la liste),
et la reprise reste revérifiée sous verrou (D-124). Les préférences du chirurgien sont dans
`RoomAvailabilityNotificationsCard` (profil) : push et e-mail sont deux interrupteurs
indépendants, l'état réel du push sur l'appareil est affiché à part, et l'e-mail n'est jamais
activé automatiquement.

### Communication des absences chirurgiens — Lot A « Libération de salle » (D-114) — retiré par D-161

> D-161 : `RoomReleaseCommunicationService` est supprimé, plus aucune communication
> `ROOM_RELEASE` n'est écrite. La description ci-dessous reste pour lire l'historique.

Nouvelle couche, indépendante des réactions D-062/D-103/D-104/D-105/D-107/D-112 ci-dessus
(aucune Mission/PlanningAlert/PlanningOccurrenceException mutée) : quand un chirurgien
encode ou allonge une absence, informe les chirurgiens collègues du même site que des blocs
opératoires se libèrent — jamais rétracté, jamais pour une CONSULTATION.

```
AbsenceController::create()/update() / SelfAbsenceController::reactAndSync()
        │  (7ᵉ collaborateur, après les 6 existants — jamais depuis delete())
        ▼
RoomReleaseCommunicationService::onAbsenceCreated()/onAbsenceUpdated()
        │
        ├── SurgeonAbsenceBlockOccurrenceResolver::resolveForWindow()
        │       → réutilise PlanningGeneratorServiceV2::theoreticalOccurrenceDates()
        │       → filtre type=BLOCK, exclut les occurrences déjà exceptées (sauf la
        │         neutralisation posée par CETTE absence, D-158), groupe par site
        ├── AbsenceCommunicationSiteConfig (site) — notifyColleaguesEnabled ?
        ├── filtre "occurrences encore futures" + (sur update) delta vs déjà annoncé
        ├── UserRepository::findSurgeonsAffiliatedToSite() — collègues actifs, exclut l'absent
        └── AbsenceCommunicationJournalService::recordRoomRelease()
                → transaction : lock pessimiste Absence, revisionNumber, persist
                  SurgeonAbsenceCommunication (parent) + N SurgeonAbsenceCommunicationDelivery
        ▼ (strictement après commit)
SendTemplatedEmailMessage × N (un par collègue, absenceCommunicationDeliveryId)
        ▼
SendTemplatedEmailMessageHandler → $mailer->send() → recordDeliverySuccess() (SENT réel)
OutboundNotificationEmailFailureListener (étendu) → recordDeliveryFailure() (retries épuisés)
```

**Bypass volontaire de `NotificationPreferenceResolver`** (voir D-114) : diffusion
organisationnelle obligatoire gouvernée par le réglage de site, pas une préférence
personnelle de destinataire. Journal dédié (`SurgeonAbsenceCommunication` +
`SurgeonAbsenceCommunicationDelivery`) plutôt que `OutboundNotification` (D-084), qui
suppose un `recipientUser` non nul et n'est visible qu'en `ROLE_ADMIN`.

**Idempotence** : `revisionNumber` (0 = envoi initial, incrémenté pour chaque complément
d'allongement légitime) + contrainte unique DB `(absence_id, site_id, type,
revision_number)` — le calcul du prochain `revisionNumber` a lieu sous verrou pessimiste
réel sur l'`Absence`, la contrainte unique restant le dernier garde-fou. Le statut d'une
`SurgeonAbsenceCommunicationDelivery` ne passe à `SENT`/`FAILED` que par confirmation réelle
du pipeline d'envoi, jamais de manière optimiste au moment du dispatch Messenger.

Réglage par site : `AbsenceCommunicationSiteConfig` (façon `ShiftPeriodConfig`, une ligne
par site), exposé en Lot A via `GET/PATCH /api/planning/absence-communication-settings`
(voir docs/api.md §26.3a) — UI dans `AbsenceCommunicationSettings.tsx` (section « Communication
des absences » de `PlanningSettingsTab.tsx`).

**Nom du chirurgien dans le corps (revue post-déploiement, 2026-09-06)** : le corps mentionne
désormais explicitement qui libère les créneaux (`User::getDrName()` — « Dr {Prénom Nom} »,
même helper que Lot B), jamais dans l'objet (`Libération de salle — {Site}`, inchangé) ni sous
forme d'intervalle de congé complet — reste centré sur la libération de salle, jamais sur le
congé lui-même. Figé dans le `bodySnapshot` au moment de l'envoi, indépendant d'un changement
ultérieur du profil du chirurgien.

### Communication des absences chirurgiens — Lot B « Gestion du bloc » (D-114)

Second sous-lot, réutilisant intégralement le modèle de données et les composants du Lot A
ci-dessus (`AbsenceCommunicationSiteConfig`, `SurgeonAbsenceCommunication`/`Delivery`,
`SurgeonAbsenceBlockOccurrenceResolver`, `AbsenceCommunicationJournalService`) — aucun second
journal. Contrairement au Lot A (email individuel par collègue, `ROOM_RELEASE`), une seule
communication + une seule delivery par site, adressée à une mailbox « gestion du bloc »
(`To`/`CC` configurés par site, chirurgien concerné toujours ajouté en copie, `Reply-To` =
son adresse) — jamais un `User` SurgicalHub.

```
AbsenceController::create()/update()/delete() / SelfAbsenceController équivalents
        │  (8ᵉ collaborateur — création/modification ; onAbsenceDeleted() appelé AVANT
        │   la suppression réelle, avec le choix Oui/Non explicite du frontend)
        ▼
BlockManagementCommunicationService::onAbsenceCreated()/onAbsenceUpdated()/onAbsenceDeleted()
        │
        ├── SurgeonAbsenceBlockOccurrenceResolver::resolveForWindow() (même resolver que Lot A,
        │       période complète du congé, pas de filtre "futur uniquement" — §9)
        ├── AbsenceCommunicationSiteConfig (site) — notifyBlockManagementEnabled ?
        └── AbsenceCommunicationJournalService
                ├── upsertPendingBlockManagementNotice() — création, ou mutation EN PLACE
                │     tant que la delivery est encore SCHEDULED/CANCELLED-avant-envoi
                ├── recordBlockManagementFollowUp() — nouvelle révision MODIFICATION/
                │     CANCELLATION, uniquement une fois SENT (jamais de correction en place)
                └── resolveLiveBlockManagementRecipients() — To/CC/statut résolus À CHAQUE
                      dispatch réel (immédiat ou cron), jamais figés à la programmation
        ▼ (scheduledAt <= maintenant → immédiat ; sinon SCHEDULED, cron ci-dessous)
SendTemplatedEmailMessage (cc: [...], replyTo: chirurgien) → handler → recordDeliverySuccess()
```

**Scheduling différé — cron + claim atomique.** `app:absences:send-scheduled-communications`
(calqué sur `CheckUncoveredEscalationsCommand`, D-110 ; cron recommandé `0 * * * *`) scanne les
deliveries `SCHEDULED` dont `scheduledAt` est échu et `dispatchClaimedAt IS NULL`, claim
chacune sous verrou pessimiste (`AbsenceCommunicationJournalService::claimScheduledBlockManagementDelivery()`
— re-vérifie `SCHEDULED`, résout To/CC live, marque `CANCELLED`/`FAILED` si la config a changé
entretemps), dispatche strictement après commit. `dispatchClaimedAt` (nouveau champ sur
`SurgeonAbsenceCommunicationDelivery`, migration `Version20260905130000`) garantit qu'un
second scan (cron concurrent, ou rapproché) ne peut jamais redispatcher la même communication
tant que `status` reste `SCHEDULED` en attendant la confirmation réelle du handler — voir
D-114 (Lot B) dans `docs/decisions.md` pour le détail du gap de concurrence identifié et de sa
correction.

**Mutable en place vs immuable** : contrairement à `ROOM_RELEASE` (toujours immuable dès la
création), `BLOCK_MANAGEMENT_ABSENCE` reste mutable en place tant que sa delivery est encore
`SCHEDULED`/`CANCELLED`-avant-envoi (rien n'a encore été communiqué) ; une fois `SENT`, tout
changement de dates crée une nouvelle communication `BLOCK_MANAGEMENT_MODIFICATION`
(revision propre). Suppression : `GET .../deletion-info` calcule côté backend si au moins un
site a déjà été notifié (`SENT`) ; si oui, une seule question Oui/Non globale (jamais par
site) transmise via `DELETE .../{id}?notifyBlockManagementCancellation=` — un site encore
`SCHEDULED` est toujours annulé silencieusement, indépendamment de ce choix.

### Communication des absences chirurgiens — Lot C « Rattrapage et journal » (D-114)

Dernier sous-lot : aucune nouvelle règle métier de communication — orchestration et lecture
seule au-dessus des Lots A/B. Deux composants, indépendants l'un de l'autre.

**Rattrapage** (`AbsenceCommunicationBackfillService`) — délibérément fin, jamais un second
moteur de décision :

```
POST .../backfill/preview                    POST .../backfill/execute
        │  (lecture pure)                            │  (revalide tout, jamais confiance
        ▼                                             │   dans une preview passée)
AbsenceCommunicationBackfillService                    ▼
        ├── eligibleAbsences() — Absence.createdAt >= cutoff, jamais dateStart/dateEnd
        ├── classifyRoomRelease()/classifyBlockManagement() — rejoue EN LECTURE SEULE les
        │     mêmes conditions que RoomReleaseCommunicationService/BlockManagementCommunicationService
        │     (jamais leur logique d'écriture) — sert à la fois preview() et au calcul de
        │     "selectable"
        └── execute() par absence sélectionnée, indépendamment (try/catch par item) :
              revalide l'éligibilité, puis appelle directement
              RoomReleaseCommunicationService::onAbsenceUpdated() et
              BlockManagementCommunicationService::onAbsenceUpdated() — même chemin qu'une
              vraie modification sans changement de dates, donc déjà idempotent par
              construction (aucune seconde couche d'idempotence ajoutée)
```

Sélection au grain de l'absence complète, jamais par (absence, site) — voir
`docs/decisions.md` D-114 Lot C pour la justification. Congé déjà entièrement terminé
(`dateEnd < aujourd'hui`) : jamais de notification rétroactive de gestion du bloc
(`ABSENCE_ALREADY_ENDED`), la Libération de salle continue de fonctionner normalement pour
les blocs futurs restants s'il y en a.

**Journal manager** (`SurgeonAbsenceCommunicationRepository` + `AbsenceCommunicationJournalController`)
— lecture seule, pagination et filtres entièrement en base (jamais en mémoire côté PHP) :

```
GET /api/planning/absence-communications           GET /api/planning/absence-communications/{id}
        │  (liste paginée, filtres DB)                       │  (détail complet)
        ▼                                                     ▼
SurgeonAbsenceCommunicationRepository::findForManager()   même repository, find() simple
        ├── filtres site/chirurgien/type/période en DQL       ├── subject/body/occurrences
        └── filtre statut global via EXISTS/NOT EXISTS        │     snapshots (jamais dépendant
              corrélées (jamais une colonne persistée          │     de l'Absence source)
              dérivée) — priorité SCHEDULED > FAILED >          └── deliveries (destinataire,
              SENT > CANCELLED, documentée dans                      statut, tentatives, erreur)
              docs/decisions.md D-114 Lot C
```

Reste entièrement exploitable après suppression de l'`Absence` source (FK `SET NULL` depuis
le Lot A) — vérifié explicitement par test. RBAC identique au reste de la fonctionnalité :
`PlanningVoter::PLANNING_MANAGE` uniquement.

**UI manager** : `AbsenceCommunicationJournal.tsx` (liste + filtres + pagination + CTA de
rattrapage) et `AbsenceCommunicationJournalDrawer.tsx` (détail), sous
`Planning → Paramètres → Communication des absences`, à côté du sous-onglet Configuration
existant (Lot A/B) — jamais une page admin séparée, le module reste rattaché à Planning.
`AbsenceCommunicationBackfillDialog.tsx` porte le cycle cutoff → Analyser (preview) →
sélection → confirmation explicite → Traiter (execute).

**Notifications post-déploiement :**

| Acteur | Déclencheur | Type de notification | Handler |
|---|---|---|---|
| Chirurgien | Déploiement initial | `PLANNING_DEPLOYED_SURGEON` (email : compteurs agrégés ; in-app : par poste) | `PlanningDeployPdfsMessageHandler` |
| Chirurgien | OPEN → ASSIGNED (claim) | `SURGEON_POST_COVERED` | `MissionLifecycleChangedMessageHandler` (Batch 15E) |
| Chirurgien | ASSIGNED → OPEN (release) | `SURGEON_POST_UNCOVERED` | `MissionLifecycleChangedMessageHandler` (Batch 15E) |
| Instrumentiste | Déploiement initial | `PLANNING_DEPLOYED_INSTRUMENTIST` (avec PDF) | `PlanningDeployPdfsMessageHandler` |
| Instrumentiste éligible | Mission mise en OPEN au déploiement | `OPEN_MISSION_AVAILABLE` | `PlanningDeployPdfsMessageHandler` (Batch 15D) |
| Instrumentiste | Changement post-deploy (action unitaire hors Mode Modification) | `PLANNING_MISSION_REASSIGNED` / `CANCELLED` / `ADDED` / `UPDATED` | `MissionLifecycleChangedMessageHandler` (Batch 15F+) |
| Instrumentiste / Chirurgien réellement concernés | Redéploiement après Mode Modification (lot d'édits) | Un seul email récapitulatif ciblé, jamais de global resend | `PlanningModificationService` → `PlanningChangeSummaryService` (Batch 15K) |
| Manager (déployeur) | Déploiement initial | `PLANNING_DEPLOYED_MANAGER` (email + in-app, avec PDF global) | `PlanningDeployPdfsMessageHandler` |
| Chirurgien | Manager publie une mission OPEN pour lui (pré-déploiement, `MissionController::publish()`) | `SURGEON_MISSION_OPEN_PUBLISHED` (push priorité, repli email, aucune donnée patient) | `MissionPublishedMessageHandler` (Point 8, audit UX) |
| Instrumentiste retiré | Absence instrumentiste → mission `ASSIGNED` libérée | `ABSENCE_INSTRUMENTIST_RELEASED` (email récap + in-app par mission) | `AbsenceMissionsReactedMessageHandler` (D-062) |
| Chirurgien concerné | Absence instrumentiste → mission désormais `OPEN` | `ABSENCE_SURGEON_MISSION_OPENED` (email récap + in-app par mission) | `AbsenceMissionsReactedMessageHandler` (D-062) |
| Instrumentiste concerné | Absence chirurgien → mission annulée | `ABSENCE_MISSION_CANCELLED` (email récap + in-app par mission) | `AbsenceMissionsReactedMessageHandler` (D-062) |
| Instrumentiste auteur | Manager traite (accepte/écarte) sa proposition catalogue (intervention/matériel) | `CATALOGUE_REQUEST_RESOLVED` / `CATALOGUE_REQUEST_IGNORED` (push priorité, repli email, aucune donnée patient/financière) | `CatalogueRequestProcessedMessageHandler` (D-093) |
| Managers/admins actifs (tous, sans scoping par site) | Instrumentiste crée une proposition catalogue (intervention/matériel) | `CATALOGUE_REQUEST_CREATED` (in-app + push uniquement, **jamais** d'email même en repli) | `CatalogueRequestCreatedMessageHandler` (D-094) |

Exactement UN email de déploiement par destinataire (D-058). `PlanningChangeSummaryService` (récapitulatif de changements) était écrit mais non câblé jusqu'au Batch 15K, qui le déclenche depuis `PlanningModificationService` : un planning déjà déployé peut être édité dans l'éditeur unifié (§ ci-dessous), et son redéploiement calcule un diff avant/après pour n'envoyer un récapitulatif qu'aux personnes dont au moins une mission a réellement changé — jamais un renvoi global aux chirurgiens/instrumentistes non concernés.

Voir D-052, D-053, D-054, D-055, D-056, D-057, D-058, D-059 dans `docs/decisions.md` pour le détail des payloads et des règles.

**Responsabilités — Mission / MissionClaim / AuditEvent / MissionEligibilityService (D-059) :**

| Composant | Responsabilité | Ne fait jamais |
|---|---|---|
| `Mission` (entité) | Source de vérité unique et exclusive de l'état courant : `status`, `instrumentist`, horaires, site. Toute décision métier (claim/reassign/cancel possible ?) se base uniquement sur ces champs. | Conserver l'historique de ses propres transitions. |
| `MissionClaim` (entité) | Enregistrement **append-only** du moment où une mission a été revendiquée (`mission`, `instrumentist`, `claimedAt`). Sert uniquement l'historique/reporting/statistiques de charge par instrumentiste. | Participer à une décision métier — plus jamais consultée comme garde d'état par `claim()` ou tout autre service. |
| ↳ **D-117 (2026-09-09)** | Cette dernière colonne n'était en réalité **pas encore respectée dans le code** avant D-117 : `MissionPostDeployService::claim()` conservait un garde `findOneBy(['mission' => $mission])` qui refusait tout re-claim dès qu'une ligne `MissionClaim` existait pour la mission — même après un `release()` ramenant la mission à `OPEN`. La contrainte SQL `UNIQUE` correspondante avait déjà été retirée (migration `Version20260212093000`), signe que le schéma anticipait ce cas ; seule la garde applicative manquait sa suppression. Garde supprimée, l'historique `MissionClaim` reste append-only (aucune ligne modifiée/supprimée) et l'anti-double-claim concurrent reste assuré par le verrou pessimiste + `MissionVoter::canClaim()` (`status !== OPEN` ⇒ 403). |
| `AuditEvent` | Journal général et transverse de tous les changements post-déploiement (claim, release, reassign, cancel — D-055), avec acteur/horodatage/payload snapshot. Source de `GET /api/missions/{id}/audit` et de la timeline `GET /api/planning/versions/{id}/history`. | Remplacer `MissionClaim` pour des requêtes typées/structurées ciblées sur les claims (payload JSON générique, pas des colonnes dédiées). |
| `MissionEligibilityService` | Seule source de vérité pour l'éligibilité (D-057), progressivement mission-centrique (D-059) : la question canonique est « qui est éligible pour **cette** mission ? », pas « pour ce site ». Depuis D-101, `evaluateForReassignment()` étend cette source unique à tout assign/reassign (pas seulement `claim()` sur mission OPEN) : `assignInstrumentistDraft()`, `assign()`, `reassign()`, `updateSchedule()`, `createPostDeploy()`, et la branche `overrideLines` de `PlanningGeneratorServiceV2::generate()`. Depuis D-196 : une seule règle d'affiliation pour tous (plus d'exemption freelance), `NO_SITE_MEMBERSHIP` bloquant partout ; chevauchements lus via `InstrumentistCommitmentReader` ; écritures sous `InstrumentistScheduleLock` (§33). | Dupliquer sa logique ailleurs (Voter, handlers) — tout délègue à ce service. |

---

### Communication des absences chirurgiens — coordonnées « gestion du bloc » portées par `Hospital` (D-114, revue post-déploiement)

Après déploiement du Lot A/B/C ci-dessus, un défaut de modélisation a été corrigé : le `To`/
`CC` de la gestion du bloc vivaient dans `AbsenceCommunicationSiteConfig` (scopé « communication
d'absence ») alors que ce sont des coordonnées organisationnelles de l'établissement,
indépendantes du fait qu'une communication d'absence existe. Ce correctif résolvait aussi un
verrou circulaire UX réel : le toggle « Prévenir automatiquement la gestion du bloc » envoyait
un `PATCH` toggle-seul validé côté backend contre un `blockManagementEmailTo` déjà renseigné —
impossible à satisfaire pour un site jamais configuré, puisque le formulaire qui aurait permis
de le saisir n'apparaissait qu'une fois le toggle confirmé actif côté serveur.

```
Hospital                                    AbsenceCommunicationSiteConfig
├── blockManagementContactEmail (nullable)  ├── notifyColleaguesEnabled
└── blockManagementContactCc (JSON, [])     ├── notifyBlockManagementEnabled
     ↑ édité via PATCH /api/sites/{id}      └── blockManagementDelayDays
       (SiteController — fiche établissement,       ↑ comportement uniquement,
        HospitalsPage.tsx « Contacts du bloc          édité via PATCH .../absence-
        opératoire »)                                communication-settings/{siteId}
                                                       (AbsenceCommunicationSettings.tsx,
                                                        contacts affichés en LECTURE SEULE,
                                                        lien « Modifier les contacts de
                                                        l'établissement » vers HospitalsPage)
```

`AbsenceCommunicationSiteConfigController::serialize()` continue d'exposer
`blockManagementContactEmail`/`blockManagementContactCc` dans `GET .../absence-communication-settings`
(lues live depuis le `Hospital` associé) pour éviter un second aller-retour frontend — mais ne
les accepte plus en écriture ; seul `PATCH /api/sites/{id}` les modifie désormais. Le garde-fou
backend historique (400 si `notifyBlockManagementEnabled` résultant est `true` sans contact
établissement valide) reste en place comme filet de sécurité technique, mais n'est plus le
parcours normal : le toggle n'envoie plus jamais de PATCH seul à l'activation — sans contact
valide, un message bloquant avec accès direct à la fiche établissement s'affiche ; avec contact
valide, seul le délai est demandé puis envoyé en un seul PATCH combiné avec l'activation.

`resolveLiveBlockManagementRecipients()` et `classifyBlockManagement()` (Lots A/B/C ci-dessus)
lisent désormais `Hospital::getBlockManagementContactEmail()`/`getBlockManagementContactCc()`
au lieu de `AbsenceCommunicationSiteConfig` — la résolution reste strictement **live** au
moment du dispatch réel (immédiat ou cron), jamais figée à la programmation ; le comportement
de scheduling, d'idempotence (`dispatchClaimedAt`) et d'immuabilité des snapshots déjà envoyés
est inchangé. Migration `Version20260906100000` : additive (`ADD COLUMN`) puis copie des
données existantes puis suppression des deux colonnes obsolètes sur
`absence_communication_site_config`, sans jamais toucher aux communications déjà journalisées.
Voir `docs/decisions.md` (revue post-déploiement 2026-09-06) pour le détail de l'audit et des
tests de non-régression.

### Communication des absences chirurgiens — Lot D « Salles disponibles » (D-114)

Quatrième sous-lot : vue native SurgicalHub (jamais Google Calendar) des créneaux `BLOCK`
réellement libérés, indépendante du canal email et de `notifyColleaguesEnabled`. Nouvelle
entité dédiée `ReleasedOperatingRoomSlot` (jamais une réutilisation de
`SurgeonAbsenceCommunication`, propre au canal email) — seul statut possible pour ce lot :
`AVAILABLE`.

```
AbsenceController::create()/update() / SelfAbsenceController équivalents
        │  (9ᵉ collaborateur, après Room Release/Gestion du bloc — jamais depuis delete())
        ▼
ReleasedOperatingRoomSlotService::onAbsenceCreated()/onAbsenceUpdated()
        │
        ├── SurgeonAbsenceBlockOccurrenceResolver::resolveForWindow() (même resolver que
        │       Lots A/B/C — aucun second moteur de récurrence ; D-158 : la neutralisation
        │       posée par l'absence elle-même ne masque pas l'occurrence, mois non généré inclus)
        ├── D-158 : occurrence ignorée si une Mission non CANCELLED/DRAFT du chirurgien
        │       absent l'occupe encore (mission commencée / encodée, jamais annulée)
        ├── existsFor(site, postId, date) — idempotence applicative avant la contrainte
        │       unique DB (site_id, post_id, occurrence_date), dernier garde-fou
        ├── D-159 : ReleasedRoomCapacityMatcher::classify() — un créneau du même chirurgien,
        │       même site, même date, dont le poste ne porte plus l'occurrence (poste remplacé)
        │       couvre déjà la capacité : NEW (créé) / REPLACED (rien) / REVIEW (rien, signalé)
        ├── ShiftPeriodConfig (site, période, actif) → startTime/endTime snapshotés,
        │       sinon restent NULL (jamais d'horaire inventé)
        └── INSERT DBAL par slot (D-159 ; jamais un flush groupé — une collision unique sur UNE
              occurrence ne doit jamais faire échouer les autres occurrences de la même
              réaction, ni fermer l'EntityManager)
```

**Remplacement de poste (D-159)** : le modèle ne connaît aucune salle physique. Deux postes
qui produisent l'occurrence le même jour sont deux salles (D-035), jamais rapprochés ; un
créneau dont le poste ne produit plus l'occurrence (terminé, désactivé, période ou récurrence
modifiée) est « orphelin » et couvre l'unique poste courant qui le remplace. Le même
rapprochement sert la reprise (instrumentiste et type du poste qui porte aujourd'hui la
capacité) et la garde D-104 (`isOccurrenceTakenOver()` : une reprise faite sur l'ancien poste
empêche de restaurer l'occurrence du nouveau). Tout cas ambigu (période différente qui
chevauche, plusieurs candidats) n'est jamais créé ni supprimé : il est listé « à valider » par
le backfill et journalisé en temps réel.

**Non-rétractation structurelle** : aucune méthode `onAbsenceDeleted()`/de suppression
n'existe sur ce service — un raccourcissement ou une suppression d'absence ne retire jamais
un slot déjà publié, une extension ne fait qu'ajouter (filtré par `existsFor()`).

**Résilience aux suppressions** : `site`/`surgeon`/`schedulePost`/`sourceAbsence` sont tous
`ON DELETE SET NULL` — un `Hospital`/`User` supprimé après coup n'efface ni ne casse jamais
un slot déjà publié (`site`/`surgeon` deviennent `null`, affichés « — » côté UI). Aucun
snapshot du nom (limite documentée, voir `docs/decisions.md` D-114 Lot D) — contrairement à
`SurgeonAbsenceCommunication`, qui fige subject/body au moment de l'envoi.

**Backfill** (`app:available-rooms:backfill`, `--dry-run` disponible) : parcourt les
`Absence` encore pertinentes (`dateEnd >= aujourd'hui`) et réutilise
`ReleasedOperatingRoomSlotService::resolveFutureOccurrences()`/`onAbsenceUpdated()` — jamais
le journal `ROOM_RELEASE` (ancienne version, `app:available-rooms:backfill-from-room-release`,
supprimée le 2026-09-07 après un audit prod ayant révélé un angle mort structurel : toute
absence sans communication `ROOM_RELEASE`, ex. site avec `notifyColleaguesEnabled=false`,
restait invisible). Répond à « quelles salles ont réellement été libérées et ont encore une
occurrence future ? », jamais à « quels emails ont déjà été envoyés ? » — voir
`docs/decisions.md`, correction du 2026-09-07. D-160 : `--absence=<id>` (répétable ou séparé
par des virgules) est une liste autorisée — même sélection lue en dry-run et écrite en réel,
validée en entier avant tout traitement (malformé, doublon, inconnue, terminée, non-chirurgien
→ refus complet, code `INVALID`) ; l'exécution réelle exige une sélection, seul `--dry-run`
parcourt encore toutes les absences.

Endpoints : `GET /api/planning/available-rooms` (manager, `PlanningVoter::PLANNING_MANAGE`)
et `GET /api/me/available-rooms` (chirurgien, scopé `SiteMembership`) — voir `docs/api.md`
§26.3a-D. UX : nouvel onglet « Salles disponibles » dans le Planning V2 manager, nouvelle
page `/app/s/planning/salles-disponibles` côté chirurgien, lien direct depuis le corps de
l'email « Libération de salle » (Lot A) — vérifié pour survivre au repli texte brut
(`strip_tags()`) de `SendTemplatedEmailMessageHandler`.

Futur « Lot E — Intérêt et attribution » (`assignedToSurgeon`/`assignedAt`/`closedAt`) :
proposé, discuté, explicitement non codé dans ce lot.

### Reprendre une salle libérée (D-124)

Réalise le « Lot E » ci-dessus sous forme minimale, **sans nouvelle entité** :
`ReleasedOperatingRoomSlot` reste l'identité unique du créneau et gagne `AVAILABLE ⇄ CLAIMED`
+ `claimedBy`/`claimedAt`/`takeoverMission`/`originalMission` (migration additive
`Version20260925090000`).

```
POST /api/available-rooms/{id}/take-over      (ReleasedRoomSlotVoter::TAKE_OVER)
        ▼
ReleasedRoomSlotTakeoverService::takeOver()  ── une transaction ──────────────────────────┐
  lock(slot, PESSIMISTIC_WRITE) + refresh()   ← unicité : le perdant attend, relit CLAIMED → 409
  gardes : AVAILABLE · non passé · chirurgien absent toujours absent · repreneur ni absent
           ni en conflit (PlanningConflictDetectionService, double salle D-119)
  horaires : snapshot du slot → Mission d'origine → ShiftPeriodConfig (jamais inventés)
  MissionPostDeployService::createPostDeploy(OPEN, sans instrumentiste)  ← audit ADDED
  slot.markClaimed() + AuditEvent ROOM_SLOT_TAKEN_OVER                                    │
  commit ─────────────────────────────────────────────────────────────────────────────────┘
        ▼ (après commit, R-07)
MissionLifecycleChangedMessage(ROOM_TAKEN_OVER) → MissionLifecycleChangedMessageHandler (async)
  ├── instrumentiste initialement prévue : MissionEligibilityService::evaluate()
  │     éligible → ROOM_TAKEOVER_MISSION_OFFER · sinon rien
  └── pool : OpenMissionPoolNotifier (H3, D-129) — éligibles à CETTE mission, elle exclue
        si l'offre contextuelle lui a été envoyée (PERSONAL_OFFER_SENT) → OPEN_MISSION_AVAILABLE
        ▼
POST /api/missions/{id}/claim (inchangé)  → OPEN → ASSIGNED, SURGEON_POST_COVERED au repreneur
```

**Instrumentiste initialement prévue** : `fromInstrumentistId` du dernier
`MISSION_CANCELLED_POST_DEPLOY` de la Mission d'origine (annulée par
`AbsenceMissionReactionService`) ; à défaut (salle libérée avant génération, D-103), le binôme
théorique `SurgeonSchedulePost.instrumentist` (D-107). Jamais une attribution.

**Cycle inverse** : `POST /api/available-rooms/{id}/release` → `MissionPostDeployService::cancel()`
si `OPEN`/`ASSIGNED` → `CLAIMED → AVAILABLE` (`ROOM_SLOT_REOPENED`). Même effet automatique
quand le repreneur déclare ensuite une absence : `AbsenceMissionReactionService` annule sa
Mission, puis `ReleasedOperatingRoomSlotService` (appelé après) rouvre le créneau
(`reopenSlotsCancelledByTakerAbsence()`).

**Cohérence avec D-104** : `AbsenceImpactReconciliationService` ne restaure jamais la Mission
(ou l'occurrence pré-génération) du chirurgien absent tant que sa salle est `CLAIMED` —
`isOriginalMissionTakenOver()` / `isOccurrenceTakenOver()`.

Invariants respectés : `SurgeonSchedulePost` et Mission d'origine jamais modifiés ; aucune
mutation de Mission hors `MissionPostDeployService` ; notifications uniquement via le pipeline
`MissionLifecycleChangedMessage` + `NotificationPreferenceResolver`.


### Priorité de reprise et demande = reprise (D-177)

Révise le flux ci-dessus (D-124) : la mission de reprise est **publiée dans la transaction de
reprise**, et l'instrumentiste habituelle a une **priorité exclusive de 48 h**.

```
takeOverInTransaction(slot, surgeon, actor, ?request)   ← take-over (chirurgien) OU acceptation
  … gardes D-124 …                                        d'une demande (manager : demande puis
  createPostDeploy(OPEN) · slot CLAIMED · ROOM_SLOT_TAKEN_OVER   salle verrouillées)
  RoomTakeoverPriorityService::publishTakeoverMission()
    habituelle éligible (evaluateForOffer) → TARGETED + expires_at (+48 h) · PRIORITY_OFFERED
    sinon → POOL · PRIORITY_BYPASSED (absente / inéligible / introuvable) · PUBLISHED_TO_POOL
  commit ─────────────────────────────────────────────────────────────
afterTakeOver() : RoomTakeoverPriorityExpiryMessage (DelayStamp = échéance) + ROOM_TAKEN_OVER
  handler : priorité en attente → ROOM_TAKEOVER_MISSION_OFFER (échéance) à elle seule
            sinon → OpenMissionPoolNotifier

Fin de priorité (une seule gagne : verrou mission + relecture) :
  claim() par elle ……………………… ACCEPTED (closeActiveRequests) — pas de pool
  decline-offer ……………………………… DECLINED → POOL même transaction → PRIORITY_ENDED (elle exclue)
  échéance (message / cron) ………… EXPIRED → POOL → PRIORITY_ENDED
  absence confirmée (coordinator / cron) RECIPIENT_UNAVAILABLE → POOL → PRIORITY_ENDED
  lift-priority (manager) ………… LIFTED_BY_MANAGER → POOL → PRIORITY_ENDED
  assign / assignDirectly ………… SUPERSEDED (ou ACCEPTED) — pas de pool
  cancel / release salle ………… MISSION_CLOSED — pas de pool
  retour à OPEN (release, refus chirurgien, restauration, alerte) → reopenToPool() : POOL
  (missions de reprise uniquement ; une demande D-125 ordinaire n'est jamais close ni rouverte)
```

Exclusivité : `MissionVoter` / `MissionActionsService` (priorité en attente → sa seule
destinataire), listes `eligibleToMe` et synchronisation (`closedAt IS NULL`), `claim()` relit en
base les priorités actives sous le verrou. Correspondance demande ↔ salle :
`ReleasedRoomRequestMatcher` (NONE / CERTAIN / AMBIGUOUS / ALREADY_TAKEN_OVER), lu à la création
de la demande, dans les listes et à l'acceptation. Historique : `ReleasedRoomSlotHistoryService`
(lecture seule : absence, `ROOM_SLOT_*`, audit des missions rattachées, demande, livraisons).

### Éditeur unifié Génération / Modification (Batch 15K)

Planning V2 s'appuie sur **un seul composant éditeur** (`GeneratePlanningTab.tsx`) pour les
deux usages : générer un nouveau planning et modifier un planning déjà déployé. L'état
`PlanningEditorMode = "generation" | "modification"` est dérivé (`modificationVersionId
!== null`), jamais un composant séparé — même liste groupée jour/chirurgien, même
inspecteur permanent (panneau latéral toujours monté, pas de popover), même système de
sélection/filtres/actions groupées des deux côtés.

Seuls changent, selon le mode :
- **Source des lignes** : Génération lit le `Preview` (calcul pur, rien en base) ; Modification
  lit les vraies `Mission` de la `PlanningVersion` éditée (`GET /api/missions?planningVersionId=`),
  adaptées dans la même forme `PreviewLineV2` — l'utilisateur retrouve exactement son planning.
- **Palette et libellés** : bleu/"Générer"/"Déployer" en Génération, ambre/"Modifier"/"Redéployer"
  en Modification. Les couleurs sémantiques de statut (couvert/non couvert/conflit) ne changent
  jamais avec le mode.
- **Action de soumission** : Génération passe par `preview()` → `generate()` → `deploy()`
  (nouveau cycle, missions DRAFT). Modification envoie le lot d'édits à
  `POST /api/planning/versions/{id}/apply-modifications`, qui mute les `Mission` existantes
  directement via `MissionPostDeployService` (D-052/D-056 — jamais un nouveau cycle
  generate/deploy pour une correction opérationnelle).

Deux points d'entrée ouvrent le mode Modification dans le même composant : une ligne
"Modifier" dans l'historique des plannings, ou un clic sur un chip de mois déjà généré.
Voir `docs/planning-v2-architecture-freeze.md` §L9 et `docs/planning-v2-roadmap.md` Batch 15K.

**Invariant chirurgien absent (D-112)** : `applyLineToMission()` n'appelle jamais
`release()` (→ `OPEN`) sans garde — si le chirurgien de la Mission ciblée est
actuellement absent, l'appel est délégué à
`AbsenceMissionReactionService::reconcileMissionAgainstCurrentAbsences()` (même
primitive que le Lot 6/D-106), qui réconcilie en `CANCELLED` à la place. Une occurrence
couverte par une absence chirurgien n'est jamais présentée comme "à couvrir" côté
Planning manager (ligne `/`, jamais l'ancienne instrumentiste, jamais de proposition
d'affectation dans l'inspecteur) et ne peut jamais redevenir OPEN par une action de
libération. Voir D-112 dans `docs/decisions.md`.

---

### Éditeur de gabarit — UX clé

- **Timeline par jour** : accordéon par jour, timeline Google Calendar–style (6h–22h), clic sur le fond pour créer un créneau à l'heure cliquée
- **Samedi/Dimanche masqués** par défaut — toggle pour les afficher (auto-révélés si des slots existent le week-end)
- **Inline title edit** : clic sur l'icône crayon → TextField → validation optimiste (UI mise à jour immédiatement, rollback sur erreur API)
- **Doublon** : même instrumentiste sur deux créneaux qui se chevauchent → bordure orange + chip "Doublon"
- **Clic pour éditer** : clic sur une carte de slot ouvre le dialog d'édition pré-rempli
- **Autocomplete chirurgien / instrumentiste** : les champs Chirurgien et Instrumentiste dans `SlotDialog` utilisent `<Autocomplete>` MUI — l'utilisateur peut taper pour filtrer la liste en temps réel ; l'instrumentiste est optionnel (bouton ✕ pour effacer)
- **Couleurs par chirurgien** : chaque chirurgien reçoit une couleur déterministe (`surgeonId % 10` sur une palette de 10 paires) appliquée à tous ses `SlotBlock` quelle que soit la colonne jour — identique sur Lundi, Mercredi, Vendredi etc.
- **Doublon instrumentiste** : `DayTimeline` calcule via `React.useMemo` quels instrumentistes apparaissent sur des créneaux qui se chevauchent (`overlaps()`). Les `SlotBlock` concernés reçoivent `isDuplicate=true` → fond orange, outline orange, badge "Doublon"
- **Raccourcis période** : le `SlotDialog` propose deux boutons "Matin (08h–12h)" / "Après-midi (12h–17h)" qui pré-remplissent les champs Début/Fin ; le bouton actif s'affiche en `contained`

---

### Flux planning V2 — postes récurrents (Batches 1–13)

**Planning V2 est désormais l'interface planning officielle des managers (cutover UI,
Batch 13, voir D-048 dans `docs/decisions.md`) et, depuis D-079 (2026-07-20), l'unique
moteur de génération/déploiement — le moteur V1 (`PlanningTemplate`/`PlanningSlot`,
parité PAIR/IMPAIR/TOUTES, `PlanningGeneratorService`) a été supprimé (voir errata D-048).**
Le menu latéral "Planning" et le chemin nu `/app/m/planning` pointent vers
`/app/m/planning/v2`.

**Modèle** : `SurgeonSchedulePost` (poste récurrent d'un chirurgien, rattaché à un site
obligatoire) porte une `RecurrenceRule` embarquée (`frequency` WEEKLY/MONTHLY,
`interval`, `weekdays`, `anchorDate`, `monthWeeks`, et depuis D-195 `weekPattern`) : chaque
semaine (`EVERY_WEEK`), alternance continue une semaine sur N depuis une date de référence
(`ALTERNATING`, sans rupture au changement d'année ni recalage sur la parité ISO — D-197), ou
mensuel (n-ièmes jours du mois). Les lignes encore stockées `ISO_EVEN` / `ISO_ODD` (D-195) sont
appliquées comme l'alternance de leur preset historique (ancres 2024-01-08 / 2024-01-01) et ne
sont plus écrites (D-197, BL-123). **Moteur unique** :
`RecurrenceExpander` (service pur, sans base) — le générateur, les résolveurs d'absence, les
salles libérées et, demain, les postes libres l'utilisent ; aucune autre classe ne calcule une
phase de semaine, et plus aucune classe — moteur compris — ne calcule un numéro de semaine ISO
(test d'architecture `SingleRecurrenceEngineTest`). Un poste non classé (`weekPattern` NULL)
garde le comportement historique (alternance depuis l'ancre) ; la restauration explicite des
lignes héritées passe par `app:recurrence:restore-alternation` et la correction des missions
publiées par `app:planning:reconcile-rotation` (D-197, simulation par défaut). Le formulaire des
postes saisit l'alternance par sa « Date de référence de la rotation » (un jour du poste,
indépendante de la date de début) ; l'édition conserve l'ancre appliquée tant que la phase ne
change pas, et l'aperçu des six prochaines occurrences comme la « prochaine occurrence » des
fiches sont calculés par le serveur (`RecurrenceExpander::nextOccurrences()`,
`POST /api/planning/surgeon-posts/recurrence-preview`) — aucun moteur de récurrence côté
frontend (D-197, Décision 6). Les horaires viennent de `ShiftPeriodConfig` (MATIN/APRES_MIDI/
JOURNEE configurables par site), jamais codés en dur sur le poste.

```
Manager → définit SurgeonSchedulePosts (site obligatoire, période, récurrence, instrumentiste optionnel)
        → configure ShiftPeriodConfig par site si besoin (sinon, valeurs par défaut migrées depuis V1)

        ① POST /api/planning/v2/preview   { siteId|siteGroupId, year, month }
             → lignes COVERED/UNCOVERED/SKIPPED/CONFLICT/MODIFIED + résumé agrégé

        ② POST /api/planning/v2/generate  — même body — crée PlanningVersion (DRAFT) + Missions (DRAFT)
             → rejet explicite (409) si un brouillon non déployé existe déjà pour la même période/site

        ③ POST /api/planning/v2/deploy    { planningVersionId, sendPdf }
             → réutilise PlanningDeploymentService SANS AUCUNE logique V2-spécifique
```

**Réutilisation confirmée à 100 %** (audité Batch 8, vérifié à nouveau Batch 9, et une
dernière fois lors de la suppression V1 de D-079) : `PlanningVersion`, `Mission`,
`PlanningDeploymentService`, `PlanningDiffService`, `PdfService` et tous les templates PDF
(`planning_global/instrumentist/surgeon.html.twig`) n'ont **jamais** référencé
`PlanningTemplate`/`PlanningSlot`/PAIR/IMPAIR/TOUTES — ce qui a permis de supprimer le
moteur V1 en D-079 sans toucher à aucun de ces éléments partagés.

**Construction (D-198)** : les modifications du manager sont des ajustements par ligne, envoyés à ① et ② puis au
brouillon. `PlanningConstructionService` est le seul point qui les applique et les contrôle ; l'éditeur affiche
le résultat. Un ajustement ne touche jamais un `SurgeonSchedulePost` ni une mission publiée.

**Réouverture/modification/suppression d'un brouillon persisté (CAS D, D-115)** : un
brouillon (`PlanningVersion` `DRAFT` + `Mission[]` `DRAFT`) créé par ② est un objet
persistant — jamais reconstruit silencieusement par un nouveau ①. `PlanningDraftService`
(seul point de mutation d'un brouillon, jamais le contrôleur) expose `reopen()` (recharge
les vraies `Mission` `DRAFT`, combinées à un ① frais pour l'information non persistée —
occurrences `SKIPPED`, nouveaux Posts ajoutés au scope), `update()` (réaffecte/retire une
ligne sur les `Mission` réelles de ce même brouillon, jamais un nouveau ②) et `delete()`
(refuse dès qu'une seule `Mission` de la version n'est plus `DRAFT`). Voir D-115
(`docs/decisions.md`) et §26.10bis (`docs/api.md`).

**Alertes (Batch 3–5)** : `PlanningAlert` détecte l'impact d'une absence sur des
missions déjà générées/publiées (`AbsenceImpactService`), jamais avant. Types
implémentés : `SURGEON_ABSENCE`, `INSTRUMENTIST_ABSENCE`, `REASSIGNMENT_REQUIRED`,
`OCCURRENCE_CANCELLED`. `SURGEON_CONFLICT`/`INSTRUMENTIST_CONFLICT` sont déclenchés
depuis D-091 par `PlanningConflictDetectionService` (inter-sites, inter-versions). D-167 : une
alerte par paire en conflit (ancrée sur la mission d'id inférieur, paire lue dans
`snapshotJson`), réévaluée sur l'état persisté des deux missions à chaque synchronisation de
l'une d'elles (`reconcileConflictAlertsInvolving()`, indépendant de l'ordre des identifiants) et
par « Vérifier les conflits » ; résolue (jamais supprimée) quand le conflit disparaît. Le
service flushe lui-même ses changements d'alertes.

**Réaction automatique aux absences (D-062)** : `AbsenceImpactService` conserve
intégralement son contrat "jamais de mutation" — `AbsenceController` appelle en plus,
et **avant**, `App\Service\AbsenceMissionReactionService`, qui mute directement les
missions déjà déployées pour le sous-ensemble non ambigu : instrumentiste absent sur
une mission `ASSIGNED` → libérée (`MissionPostDeployService::release()`, `OPEN`,
instrumentiste retiré) ; chirurgien absent sur une mission `OPEN`/`ASSIGNED` → annulée
(`MissionPostDeployService::cancel()`, étendu pour accepter `ASSIGNED`). `DRAFT`,
`SUBMITTED`, `VALIDATED`, `IN_PROGRESS`, `DECLARED` restent hors périmètre — l'alerte
manuelle existante d'`AbsenceImpactService` continue de les couvrir sans changement.
L'ordre d'appel (mutation avant détection d'alerte) suffit à empêcher toute alerte
obsolète : la requête de chevauchement d'`AbsenceImpactService` exclut naturellement
une mission déjà mutée (FK/statut ne correspondent plus). Jamais de mutation sur
`SurgeonSchedulePost`. Voir D-062 dans `docs/decisions.md` pour le détail complet
(statuts, idempotence, concurrence, notifications).

**Notifications (Batch 7)** : `PlanningAlertRaisedMessage` (Messenger, routé `async`)
fan-out vers manager/admin + personne concernée, chaque canal (in-app/email/push) gated
par `NotificationPreferenceResolver` — jamais codé en dur. Une seule granularité
(`NotificationType::PLANNING_ALERT`) existe aujourd'hui ; conçu pour évoluer sans
changement d'architecture (voir freeze §H).

**Bug corrigé Batch 9** (service partagé V1/V2) : `PlanningDeploymentService::deploy()`
appelait `$em->clear(Mission::class)` — argument ignoré silencieusement par Doctrine
ORM 3.x (`clear()` n'accepte plus de paramètre et vide tout l'identity map), détachant
la `PlanningVersion` avant son `flush()` final et perdant son passage à `ACTIVE`. Trouvé
par le premier test fonctionnel (EntityManager réel, pas un mock) à exercer ce chemin.
Corrigé par un `flush()` immédiat après l'activation — aucun changement de comportement
métier, V1 et V2 en bénéficient également.

**Frontend (Batches 10–12) puis cutover UI (Batch 13)** : module React/MUI dédié à 4
onglets (Postes / Générer / Alertes / Paramètres), design system propre (`theme/tokens.ts`,
palette bleu médical distincte du vert mobile — vert réservé aux statuts OK/résolu),
`SearchableSelect` (combobox accessible réutilisé partout). Deux décisions de lancement
notables (Batch 13) :
- **Récurrences mensuelles non exposées** dans le formulaire de poste — la branche
  `MONTHLY`+`monthlyNthWeekday` de `PlanningGeneratorServiceV2::isOccurrenceActive()`
  n'a aucune couverture de test sur l'expansion de récurrence (seule la validation de
  saisie est testée) ; le code reste en place côté backend et frontend
  (`recurrencePresets.ts`), mais seules les récurrences validées (hebdomadaire,
  paire/impaire, une semaine sur deux, jours sélectionnés) sont proposées à la création.
- **"Fin de poste proche" vit dans l'onglet Postes, pas Alertes** — ce n'est pas une
  `PlanningAlert` (calcul de date 100% frontend depuis `SurgeonSchedulePost.endDate`,
  aucune entité backend), donc jamais mélangée visuellement avec les vraies alertes qui
  exigent une action serveur.

---

## 8. Variables d'environnement frontend

| Variable | Usage |
|---|---|
| `VITE_API_BASE_URL` | Base URL du backend (ex: `http://localhost`) |

Les URLs de fichiers uploadés sont construites comme `VITE_API_BASE_URL + profilePicturePath`.

## 9. Notifications Web Push (Lot 1, D-081)

Socle fiabilisé au Lot 1 (audit PWA/push 24-07-2026) — installation PWA, préférences
sélectives complètes, rappel de 19 h et mises à jour applicatives restent hors périmètre
(voir D-081 pour le détail des décisions).

### 9.1 Composants

**Backend**
- `App\Entity\PushSubscription` — une ligne par *navigateur/profil × SW registration ×
  utilisateur actuellement rattaché*. `endpoint` `UNIQUE` (migration
  `Version20260724222527`, additive — table vide en dev/test au moment de la migration).
- `App\Controller\Api\PushSubscriptionController` — `GET .../vapid-public-key`,
  `POST .../subscribe` (idempotent, upsert), `DELETE .../unsubscribe` (idempotent, scopé
  au propriétaire). Voir `docs/api.md` §40 pour le contrat complet.
- `App\Service\WebPushService` (implémente `WebPushServiceInterface`) —
  `sendToUser()` / `sendToUserWithAttempts()` (un destinataire à la fois ; les envois groupés
  `sendToUsers()` / `sendToSiteInstrumentists()`, qui ignoraient les préférences, ont été
  supprimés en H3, D-129). Seul point d'envoi HTTP
  réel (`minishlink/web-push`) ; tout appelant métier passe par l'interface, jamais par
  un appel HTTP direct.
- Canal Monolog `push` (`config/packages/monolog.yaml`) + handler `sentry` (type
  `service`, `Sentry\Monolog\LogToSentryIssueHandler`, seuil `ERROR`, `services.yaml`) —
  toute erreur d'envoi non-expirée devient une issue Sentry en prod, no-op si
  `SENTRY_DSN` est vide.

**Frontend**
- `frontend/src/app/features/push/PushProvider.tsx` — provider React monté une seule
  fois à la toute racine de l'app (`main.tsx` → `AppProviders.tsx` → `PushProvider`,
  au-dessus du router, à l'intérieur d'`AuthProvider` mais **jamais conditionné par
  l'état d'authentification** — la page publique `/` avant login le monte tout autant),
  donc disponible pour `MobileLayout` **et** `DesktopLayout` sans duplication (avant ce
  lot, seul `MobileLayout` le montait — chirurgiens/managers/admins ne pouvaient jamais
  s'abonner). Expose l'état `PushNotificationStatus` (`unsupported` /
  `permission-default` / `permission-denied` / `subscribing` / `subscribed` / `error`) et
  `subscribe()`/`unsubscribe()`/`refreshStatus()`.
  - **Enregistrement du service worker — indépendant du Push (confirmé, revue
    post-rapport 2026-07-29) :** l'effet qui appelle `registerServiceWorker()`
    (`useEffect` gardé uniquement par la détection de support navigateur, jamais par
    `Notification.permission`, ni par un `PushSubscription`, ni par le rôle, ni par la
    page visitée) s'exécute au montage de ce provider — donc dès le premier chargement
    de l'app, pour tout le monde, y compris `Notification.permission === "denied"` ou
    un visiteur non authentifié. La création d'un `PushSubscription` (consentement
    explicite, `subscribe()`) reste un chemin strictement séparé, jamais déclenché
    automatiquement. Couvert par `frontend/src/app/features/push/PushProvider.test.tsx`
    (describe "enregistrement du service worker").
  - **Nudge temps réel à la réception d'un push :** un second effet écoute les messages
    `postMessage` du service worker (`type: "PUSH_NOTIFICATION"`) et, à leur réception,
    affiche un toast et invalide la query react-query `["notifications"]` — c'est le
    seul rôle restant de ce canal côté client, la persistance/le compteur/le statut lu
    viennent uniquement du backend (`GET /api/notifications`, voir §13.1).
- `frontend/src/app/features/push/pushSubscriptionClient.ts` — primitives non-React
  (`registerServiceWorker`, `subscribeToPush`, `unsubscribeFromPush`,
  `detachCurrentPushSubscription`) : gardées libres de toute dépendance à un contexte
  React pour qu'`AuthContext.tsx` puisse appeler `detachCurrentPushSubscription()`
  directement au logout sans import circulaire.
- `frontend/src/app/features/push/usePushNotifications.ts` — point d'entrée public
  ré-exporté depuis `PushProvider` ; les sites d'appel existants (`MobileLayout`,
  `DesktopLayout`) n'ont pas besoin de connaître l'implémentation.
- `frontend/public/sw.js` — service worker existant, enregistrement centralisé dans
  `PushProvider`. Toujours hors périmètre de ce lot : cache offline, `install`/
  `activate`/`fetch`, `SKIP_WAITING`, mise à jour forcée.

### 9.2 Flux abonnement (frontend → backend → navigateur)

1. `PushProvider` enregistre le service worker au montage (`registerServiceWorker()`),
   pour tous les rôles, sans jamais demander la permission ni s'abonner.
2. Si la permission était déjà accordée, `PushProvider` retente silencieusement
   `subscribeToPush()` une seule fois **par identité de session** (`state.user.id`, pas
   à chaque render/route, et pas seulement "une fois par montage du provider" — le
   provider ne démonte jamais entre deux connexions dans le même onglet puisqu'il est
   monté au-dessus du `Router`, voir D-081 "le socle réagit à l'identité de session").
   Une transition `A → B` sans passer par l'état anonyme redéclenche donc bien ce
   réabonnement pour B, avec réutilisation de la subscription navigateur existante.
3. Activation volontaire : `MobileLayout` affiche un bandeau (« Activer ») quand
   `status === "permission-default"`. `DesktopLayout` porte aujourd'hui un item de menu
   compte équivalent (« Activer les notifications ») dans le code, mais celui-ci est
   imbriqué dans une refonte de navigation manager hors périmètre de ce lot et n'entre
   pas dans son commit (voir D-081, "activation volontaire" — distinction socle
   technique / point d'entrée visuel) ; il sera livré avec le commit de cette refonte.
   Dans tous les cas, seul un clic déclenche `Notification.requestPermission()` — jamais
   au montage.
4. `subscribeToPush()` : récupère la clé VAPID (`GET .../vapid-public-key`), réutilise
   une `PushSubscription` navigateur existante via `getSubscription()` ou en crée une,
   puis `POST .../subscribe` avec `{ endpoint, keys: { p256dh, auth } }`.
5. `unsubscribeFromPush()` (désactivation complète sur cet appareil, action utilisateur
   explicite) : `DELETE .../unsubscribe` **puis** `subscription.unsubscribe()`
   côté navigateur — distinct du détachement au logout (point 6), qui ne révoque jamais
   la subscription navigateur elle-même (réactivation fluide au prochain login).

### 9.3 Politique de logout (D-081)

`AuthContext::logout()` appelle `detachCurrentPushSubscription(accessToken)` avec le
token capturé de façon synchrone, **avant** `clearAuth()` — fire-and-forget : jamais
bloquant, jamais de délai sur la révocation du refresh token, le nettoyage local ou la
redirection vers `/login`. Un détachement raté (offline, timeout, session déjà expirée)
s'auto-corrige au prochain `subscribe()` via la réattribution explicite et journalisée
côté backend (§9.4) — aucune complexité multi-compte par appareil n'a été introduite.

### 9.4 Observabilité

- **Réattribution d'endpoint** (`PushSubscriptionController::subscribe()`, endpoint
  déjà rattaché à un autre utilisateur) : jamais silencieuse — `warning
  push.subscription_reassigned` (`from_user_id`/`to_user_id`).
- **Envoi** (`WebPushService::sendToSubscriptions()`) : abonnement expiré (404/410) →
  suppression automatique inchangée + `info push.subscription_expired` ; tout autre
  échec → `error push.send_failed` (raison, type de notification), routé vers Sentry.
  Un échec individuel n'interrompt jamais le traitement des abonnements suivants ni la
  mutation métier d'origine qui a déclenché l'envoi.
- **Jamais loggé** : endpoint complet (`WebPushService::hintForLog()` ne conserve que
  les premiers/derniers caractères), clé `p256dh`, `auth`, payload de notification.

### 9.5 Dette technique connue

> **Résolu (point 8 audit UX, puis H3/D-129)** : la publication passe par
> `MissionPublishedMessage` (async) et le pool par `OpenMissionPoolNotifier` (éligibles
> seulement, préférences respectées). Paragraphe conservé pour l'historique.

`MissionController::publish()` appelait `WebPushService::sendToSiteInstrumentists()` de
façon synchrone dans la requête HTTP, contrairement au reste des envois push
post-déploiement (tous async via `MissionLifecycleChangedMessage`, D-043/D-056).
`publish()` agit en pré-déploiement (`DRAFT`), hors du domaine couvert par
`MissionChangeType` — migrer proprement aurait exigé d'étendre ce domaine au-delà de la
fiabilisation visée par ce lot. Documenté et non traité ici (D-081) ; sous-lot proposé :
`MissionPublishedMessage` dédié, routé async.

## 10. Installation PWA Android/iOS (Lot 2, D-082)

Module `frontend/src/app/features/pwa-install/` — aucun changement backend.

### 10.1 Composants

- `PwaInstallProvider.tsx` — monté une seule fois à la racine authentifiée
  (`AppProviders.tsx`, à côté de `PushProvider`, D-081), même principe : socle unique,
  jamais dupliqué par layout. Capture `beforeinstallprompt`/`appinstalled`, expose
  `status` (`installed`/`android-installable`/`ios-installable`/`not-installable`/
  `dismissed`), `platform`, `showBanner`, et les actions (`promptAndroidInstall`,
  `openIosGuide`/`closeIosGuide`, `dismissBanner`). Monte aussi
  `IosInstallGuideModal` en permanence (état piloté par le contexte), disponible
  partout sans qu'aucun layout n'ait à le monter lui-même.
- `pwaInstallDetection.ts` — `isStandalone()` (source de vérité unique sur
  l'installation réelle : `display-mode` + `navigator.standalone` iOS),
  `detectPlatform()` (`ios`/`android`/`other`, gère le cas iPadOS 13+ qui usurpe l'UA
  Mac via `maxTouchPoints`).
- `pwaInstallStorage.ts` — politique de report (`localStorage`, 3 clés
  `surgicalhub.pwaInstall.*`), dégrade silencieusement si le stockage est indisponible.
- `PwaInstallBanner.tsx` — bannière automatique, montée uniquement dans `MobileLayout`
  (jamais `DesktopLayout` — voir D-082 pour la justification).
- `IosStepAnimation.tsx` — aperçu animé 4 étapes, recréé en React à partir du handoff
  design (`handoff-install-guide/`, jamais copié tel quel — voir D-082), respecte
  `prefers-reduced-motion`.
- `IosInstallGuideModal.tsx` — guide manuel iOS, composant dédié avec son propre
  `useFocusTrap.ts` (focus trap + `Échap`, scopé à ce module — voir D-082 pour pourquoi
  `SheetModal.tsx` partagé n'a pas été modifié).
- `usePwaInstallMenuState.ts` + `PwaInstallMenuItem.tsx` — point d'entrée permanent
  (§7 du lot), consommé par `ProfilePage.tsx` (instrumentiste) et par un `MenuItem`
  dédié dans le menu compte de `DesktopLayout` — jamais soumis à la politique de
  report.

### 10.2 Flux

```
beforeinstallprompt (Android/Chromium) ──┐
                                           ├─→ PwaInstallProvider ─→ status
navigator.standalone / display-mode ──────┘        │
                                                     ├─→ showBanner (MobileLayout only,
                                                     │   authentifié, jamais login)
                                                     └─→ usePwaInstallMenuState (partout,
                                                         jamais de report)
```

Android : bouton "Installer" → `deferredPrompt.prompt()` natif, jamais recréé.
iOS : bouton "Voir comment faire" → `IosInstallGuideModal` (bottom sheet mobile /
dialogue centré ≥ 900px, jamais de bouton "Installer" — iOS ne permet pas de déclencher
l'installation par script).

### 10.3 Manifest et service worker

Audités, non modifiés — déjà conformes (voir D-082) : `manifest.json` réunit déjà tous
les critères d'installabilité Chrome, `sw.js` est déjà enregistré globalement par
`PushProvider` avant même l'authentification. Aucun cache offline, aucune logique
`install`/`activate`/`fetch` ajoutée.

### 10.4 Séparation avec Web Push

`PwaInstallProvider` n'importe rien de `features/push/` ; aucune demande de permission
de notification depuis la bannière ou le guide d'installation. `PushProvider` inchangé.

## 11. Relance progressive d'encodage J+1 / J+2 / J+4 (D-143, remplace D-083)

Remplace le rappel unique D+1 08 h (D-083, jamais planifié en production) et le rappel
19 h (jamais implémenté). Les règles complètes sont dans D-143.

| Échéance (09 h Europe/Brussels) | Instrumentiste | Managers |
|---|---|---|
| J+1 | push si livré, sinon e-mail | — |
| J+2 | push si livré, sinon e-mail | — |
| J+4 | push si livré + e-mail systématique | centre de notifications + e-mail |

J+N = N-ième jour civil suivant la date LOCALE de fin de mission. Chaque relance figure
aussi dans le centre de notifications de l'instrumentiste.

### 11.1 Composants

- `SendEncodingRemindersCommand` (`app:notifications:send-encoding-reminders`) — commande
  planifiée (cron), orchestration uniquement : garde 09 h Europe/Brussels, boucle isolée par
  mission, résumé `due/sent/skipped/failed`.
- `EncodingReminderService` — calendrier (`dueAt()`, `dueStage()` : fenêtre de 24 h par
  échéance, jamais avant, jamais de rafale de relances anciennes), sélection
  (`findDueReminders()`), envoi (`processReminder()` : relecture de la mission juste avant
  l'envoi, réservation, canaux, alerte managers), relance manuelle (D-120, anti-répétition
  10 min), lecture pour le cockpit (`reminderHistory()`, `nextAutomaticReminderAt()`).
- `EncodingCompletenessService` — définition unique de « ce qui manque » : heures réelles
  début + fin (soumission), heures déclarées (validation), situation
  `NOT_STARTED|HOURS_MISSING|NOT_SUBMITTED` pour qualifier une relance sans jamais affirmer
  qu'il manque du matériel ou une intervention.
- `MissionEncodingReminder` (table `mission_encoding_reminder`) — une ligne par (mission,
  échéance), contrainte UNIQUE = idempotence ; canaux réellement utilisés, raison de
  l'e-mail, nombre de managers alertés, échec technique éventuel.
- Modèles e-mail `encoding_reminder_d1/d2/d4.html.twig`, `encoding_escalation_manager.html.twig`.
- `Mission.encodingReminderSentAt` (D-083) — conservé en lecture seule (repli d'affichage),
  plus jamais écrit.

### 11.2 Canaux et traçabilité

Depuis D-144, chaque relance est une `NotificationIntent` remise au `NotificationDispatcher`
(§26) : épisode `encoding_reminder:{D1|D2|D4}:{missionId}` (managers :
`encoding_escalation:{missionId}`), politique e-mail `FALLBACK_WHEN_PUSH_NOT_SENT` à J+1/J+2,
`MANDATORY` à J+4 et pour la relance manuelle. Push réellement tenté vers les abonnements de
l'appareil : compté comme livré seulement si le transport l'a accepté ; abonnements expirés
(404/410) supprimés par `WebPushService`. Chaque canal (in-app, push, e-mail) est tracé dans
`OutboundNotification` + `notification_dispatch` + `activity_event` ; l'envoi est aussi
journalisé dans `AuditEvent` (`MISSION_ENCODING_AUTO_REMINDER_SENT`, acteur système).

### 11.3 Planification

Cron serveur toutes les 15 minutes (pas de Symfony Scheduler dans ce projet), garde
horaire interne dans la commande : aucune dérive été/hiver même si le cron est en UTC.
Une exécution répétée, un worker redémarré ou un redéploiement n'envoient jamais deux fois
la même échéance (contrainte UNIQUE). Voir docs/production.md.

### 11.4 Retour chirurgien et signalement

Soumission → `ENCODING_SUBMITTED` au chirurgien (`payload.resubmitted` pour une correction) ;
synthèse lecture seule `/app/s/missions/{id}/encoding` (horaires planifiés/réels, pause,
durée, écart ; interventions et matériel groupés) avec bandeau d'état (provisoire, soumis,
en correction, validé). Signalement (D-100, `EncodingAnomalyReport`, inchangé) → managers
et désormais l'instrumentiste (`ENCODING_ANOMALY_INSTRUMENTIST`, sans le commentaire).

## 12. Historique des notifications sortantes (D-084)

Traçabilité durable de tous les Push et emails envoyés — snapshot du contenu exact,
chronologie des tentatives, statut honnête (`SENT` ≠ lu). Réservé à ROLE_ADMIN.

### 12.1 Modèle

- `OutboundNotification` — une ligne par communication sortante (Push OU email, jamais
  les deux). Snapshot : `title`/`subject`/`bodyText`/`bodyHtml`/`payload` (nettoyé, liste
  blanche). Un repli Push → email crée une seconde ligne distincte, liée via
  `fallbackOf`/`fallbackReason` — jamais un statut composite sur une ligne partagée.
- `OutboundNotificationAttempt` — append-only, une ligne par tentative réelle de
  transport (une par subscription Push, une par essai/retry Messenger pour un email).
  Ne stocke jamais d'endpoint, seulement le `provider` (`FCM`/`APPLE`/`OTHER`/`SMTP`)
  dérivé du host, et une `reason` normalisée (jamais un message d'exception brut).

### 12.2 Branchement Push

`WebPushService::sendToUserWithAttempts()` (nouvelle méthode, pas dans
`WebPushServiceInterface`) retourne le détail par abonnement au lieu d'un simple bool.
`OutboundNotificationService::recordPushSend()` agrège : `SENT` si au moins un envoi
réussit, `FAILED` si tous échouent, `SKIPPED` si aucun abonnement.

### 12.3 Branchement email

`SendTemplatedEmailMessage` transporte désormais un `outboundNotificationId` optionnel
(nullable, rétrocompatible avec les appelants antérieurs à D-084). La ligne
`OutboundNotification` (statut `QUEUED`) est créée AVANT le dispatch Messenger, pour que
son id circule dans le message. `SendTemplatedEmailMessageHandler` marque `SENT` au
succès (et rétro-remplit `bodyText`/`bodyHtml` avec le contenu réellement rendu — le
Twig n'est rendu que dans le handler, pas au moment de la mise en file). Un échec ne
marque `FAILED` que si Messenger a épuisé ses tentatives
(`OutboundNotificationEmailFailureListener` sur `WorkerMessageFailedEvent`,
`!$event->willRetry()`) — un échec en attente de retry laisse le statut à `QUEUED`,
jamais `FAILED` prématurément.

### 12.4 API et interface ADMIN

`GET /api/admin/outbound-notifications` (liste paginée/filtrable) et `/{id}` (détail),
`OutboundNotificationVoter` (ROLE_ADMIN strict). Page `AdminOutboundNotificationsPage`
+ `AdminOutboundNotificationDrawer` (tableau + filtres + détail en panneau latéral,
même convention que les autres écrans admin). Aperçu HTML d'un email affiché dans une
`<iframe sandbox="">` vide (aucune librairie de sanitization n'existe dans ce projet ;
un sandbox vide interdit scripts/formulaires/popups sans ajouter de dépendance).

### 12.5 Rétention

Politique initiale documentée (D-084) : contenu complet conservé 12 mois. Aucune purge
automatique implémentée dans ce lot — hors périmètre, à traiter séparément.

## 13. Notifications internes lisibles, préférences par catégorie, badge offres non lues (audit PWA/mobile/admin, D-086/D-087, 2026-07-29)

Distinct de la section 12 (`OutboundNotification`, supervision ADMIN des envois
Push/email) : cette section couvre `NotificationEvent` (in-app, ce que voit
l'utilisateur destinataire lui-même) et le badge offres instrumentiste, deux modèles qui
existaient déjà en base mais sans API de lecture ni UI avant ce lot.

### 13.1 `NotificationEvent` — de l'écriture seule à un vrai cycle de vie

`NotificationEvent` était persistée par `NotificationService::createInApp*()` à chaque
événement métier pertinent (D-... Batch 7 et suivants), avec un champ `seenAt` jamais
renseigné (`setSeenAt()` n'était appelé nulle part). `NotificationController`
(`/api/notifications`, scopé `#[CurrentUser]`, sans Voter dédié — même convention que
`PushSubscriptionController`) ajoute : liste + `unreadCount`, marquage individuel et
global. Voir `docs/api.md` §41.1.

Frontend : `useNotificationsFeed` (react-query, `frontend/src/app/features/notifications/`)
sert la cloche + l'historique pour les deux familles de rôles — manager/admin
(`ManagerNotificationsPage`, entrée sidebar `DesktopLayout.tsx` — ce layout n'a pas de
topbar, le badge vit dans la nav groupée) et instrumentiste (`NotificationsPage.tsx`,
entrée cloche `MobileLayout.tsx`). Même hook, même source de vérité serveur, cohérente
entre appareils et entre les deux écrans.

**Révision (revue post-rapport, 2026-07-29) :** l'ancien cache `localStorage`
(`features/push/notifications.store.ts` + `useNotifications.ts`) — qui servait
auparavant l'affichage côté instrumentiste, alimenté par le service worker — a été
**entièrement retiré**, pas seulement synchronisé en plus : il ne restait qu'un
doublon partiel et non fiable (perdu au changement d'appareil) de la source de vérité
serveur désormais en place pour les deux rôles. Le nudge temps réel à la réception
d'un push (toast immédiat + invalidation de la query `["notifications"]`) est assuré
par `PushProvider` (§9), indépendamment de l'état de la permission Push de l'appareil
courant — sans lui, le badge reste correct mais se met à jour au prochain
`refetchInterval` (60 s) plutôt qu'instantanément.

### 13.2 `NotificationPreference` — premier lecteur/écrivain

`NotificationPreference` (Batch 15A) avait un resolver de défauts par catégorie
(`DefaultNotificationPreferenceResolver`, déjà consommé par l'envoi réel) mais aucune
API ni UI. `GET`/`PATCH /api/me/notification-preferences[/{type}]` (`MeController`) et
`NotificationPreferencesSection` (frontend, montée sur les deux pages Profil) comblent
ce vide. Un `PATCH` partiel matérialise une ligne amorcée depuis les valeurs déjà
résolues — jamais de régression silencieuse d'un canal non touché. Le canal `push` est
volontairement absent de cette UI : il dépend d'un abonnement d'appareil réel (§9,
D-081), représenté par `PushPermissionCard` (les 4 états de permission, désormais
partagés entre manager et instrumentiste — seul manager les avait tous avant ce lot).

### 13.3 Badge "offres non lues" — checkpoint serveur, pas un inventaire

`User.offersLastSeenAt` (nullable, migration `Version20260729140000`) remplace un badge
qui affichait `items.length` du fetch `eligibleToMe=true` — un inventaire total, sans
notion de lecture. `GET /api/missions/offers/unread-count` réutilise
`MissionService::list()` (même règle d'éligibilité que `GET /api/missions`) avec un
filtre additionnel programmatique (`MissionFilter::$createdAfter`, jamais exposé dans
`fromQuery()` — pas de nouveau paramètre public sur l'endpoint générique). `POST
/api/me/offers-seen` pose le checkpoint, appelé une fois par montage réussi
d'`OffersPage`. Voir `docs/api.md` §41.3, D-087.

## 14. Socle mobile partagé Instrumentiste + Chirurgien (Lot 1, D-095, 2026-08-06)

**Principe directeur** : Instrumentiste et Chirurgien partagent désormais le même
shell mobile — `MobileLayout.tsx` reste un seul composant pour `/app/i/*` **et**
`/app/s/*`, jamais deux implémentations parallèles. Les différences entre les deux
rôles sont portées exclusivement par les routes, les tabs de navigation, les
permissions backend (`allowedActions`, Voters) et les composants métier réellement
spécifiques (compétences orthopédiques instrumentiste, par exemple) — jamais par une
duplication de layout, de header, d'animation, de PWA ou de notifications.

### 14.1 `MobileScope` — la seule distinction structurelle

`MobileLayout.tsx` dérive un `mobileScope: "instrumentist" | "surgeon" | null` du
préfixe de route (`/app/i` vs `/app/s`), qui pilote uniquement :
- le jeu de tabs de navigation (`INSTRUMENTIST_TABS` : Aujourd'hui/Planning/Offres,
  inchangé ; `SURGEON_TABS` : Accueil/Planning/Activité) — un simple array, aucune
  hypothèse de longueur ailleurs dans le composant (voir §14.4) ;
- le libellé de rôle (`roleLabelForScope`) utilisé dans `AccountMenu`,
  `DesktopSidebar` et l'`aria-label` de la nav (`"Navigation instrumentiste"` /
  `"Navigation chirurgien"`) ;
- les requêtes strictement propres à l'instrumentiste (missions du jour, offres,
  compteur d'offres non lues — `enabled: isInstrumentist`) : le chirurgien n'a pas
  d'offres, ces requêtes ne s'exécutent jamais pour lui en Lot 1.

Tout le reste — `BrandBand`, `BandWaves` (animation des vagues, D-094), la cloche de
notifications (`fetchUnreadNotificationsCount`, `enabled: mobileScope !== null`,
désormais commune), la bannière d'installation PWA (`PwaInstallBanner`), le fondu de
contenu par route, la restauration de scroll, la safe-area iOS — est strictement
partagé, sans branche par rôle.

### 14.2 Menu "Plus" (chirurgien) — réutilise `AccountMenu`, jamais un second menu

Le chirurgien dispose d'un 4ᵉ bouton "Plus" (bottom nav mobile **et** rail desktop)
absent chez l'instrumentiste. Il ouvre le **même** composant `AccountMenu` que
l'avatar de la `BrandBand` (jamais un second système de menu), étendu via une prop
`extraItems` (chirurgien uniquement) : Mes demandes → `/app/s/requests`, Mes
indisponibilités → `/app/s/absences`, Notifications → `/app/s/notifications`,
Installer SurgicalHub (`usePwaInstallMenuState()`, masqué si `variant === "unavailable"`,
même logique que le menu compte desktop manager/admin — voir §10). "Mon profil" et
"Se déconnecter" restent communs aux deux rôles.

### 14.3 Profil partagé — `pages/common/ProfilePage.tsx`

Remplace l'ancien `pages/instrumentist/ProfilePage.tsx` (supprimé). Lit
exclusivement les champs racine de `MeResponse` (déjà communs à tous les rôles :
`id`/`email`/`firstname`/`lastname`/`phone`/`profilePictureUrl`/`sites`), jamais
`instrumentistProfile` — la seule section réellement spécifique (compétences
orthopédiques + replay de l'onboarding) reste conditionnelle
(`{role === "INSTRUMENTIST" && ...}`), jamais un `SurgeonProfilePage` séparé. Routé à
la fois sous `/app/i/profile` et `/app/s/profile`.

`MeResponse.phone` (Lot 1) : le champ existait déjà sur `User` (renseigné à
l'invitation, modifiable par un admin via `AdminUserController`) mais n'était jamais
exposé sur `GET /api/me` avant ce lot — exposition minimale en lecture seule, commune
à tous les rôles. Voir `docs/api.md` §`GET /api/me`.

Décision explicitement écartée : empiler `instrumentistProfile`/`surgeonProfile`/
`managerProfile` sur `MeResponse` pour des données en réalité communes à `User`. Un
`surgeonProfile` ne sera introduit que si un champ *réellement* spécifique au
chirurgien apparaît — aucun n'a été identifié en Lot 1.

### 14.4 Notifications — infrastructure réutilisée telle quelle

`pages/instrumentist/NotificationsPage.tsx` (déjà entièrement générique — voir §13.1)
est routé sans modification sous `/app/s/notifications`. Aucun nouveau moteur de
notifications, aucun wrapper : le même composant, le même hook
`useNotificationsFeed()`, le même `NotificationTargetResolver` côté backend.

### 14.5 Pages non encore livrées — repli explicite, jamais un écran cassé

`/app/s` (Accueil), `/app/s/planning`, `/app/s/activity`, `/app/s/requests` et
`/app/s/absences` sont routées et protégées par `RequireSurgeon` dès ce lot, mais
rendent `pages/common/ComingSoonPage.tsx` (repli générique réutilisable, jamais une
fausse donnée métier) tant que leur lot dédié n'est pas livré. Les entrées de menu
correspondantes ("Mes demandes", "Mes indisponibilités") existent déjà dans le menu
"Plus" et pointent vers ces replis — un bouton visible n'est jamais un bouton mort
(la destination existe et explique clairement l'état), mais aucun contenu métier
n'est simulé.

**Absences — préparation de navbar (§14.1, confirmé explicitement à la clôture du
Lot 1)** : le jeu de tabs `SURGEON_TABS`/`INSTRUMENTIST_TABS` est un simple array
rendu par `.map()` dans `MobileBottomNav`/`DesktopSidebar`, sans hypothèse de
longueur nulle part ailleurs dans `MobileLayout`. Cible future :
`Accueil | Planning | Absences | Activité | Plus` (chirurgien), tabs instrumentiste
adaptées au même lot en conservant toutes les fonctions actuelles. Quand le module
Absences self-service (domaine `Absence` existant étendu, jamais une deuxième
entité) sera livré, l'activer dans la navbar demande exactement :
1. ajouter `"absences"` à l'union `TabKey` ;
2. ajouter une entrée `absences` à `WAVE_SHAPE_KEY` (réutilise une ambiance
   existante, ex. `"planning"` — vagues purement décoratives, voir §14.1) ;
3. ajouter une entrée `Tab` à `SURGEON_TABS` et à `INSTRUMENTIST_TABS`.

Aucun autre changement dans `MobileLayout.tsx`/`MobileBottomNav`/`DesktopSidebar`/
`AccountMenu` — ces trois points sont les seuls touch-points structurels. Tant que
le module n'est pas fonctionnel, **aucune entrée "Absences" n'apparaît dans la
navbar** (ni chirurgien ni instrumentiste) — un bouton de navigation permanent vers
un écran non livré n'est jamais acceptable, contrairement à une entrée de menu
"Plus" pointant vers un `ComingSoonPage` explicite (§14.5), qui reste tolérable
pour un accès secondaire non permanent.

### 14.6 Sécurité — `RequireSurgeon`

`frontend/src/app/router/RequireSurgeon` (dans `AppRouter.tsx`) mirrors exactement
`RequireInstrumentist` : redirige vers `/login` si non authentifié, vers
`/app/m/dashboard` si `role !== "SURGEON"`. Le frontend reste un simple confort de
navigation — la source de vérité des droits reste le backend (`MissionService::list()`
auto-scope déjà `m.surgeon = :self` pour tout appelant `ROLE_SURGEON`,
`MissionActionsService::allowedActions()` calcule déjà les actions chirurgien
possibles) ; aucune donnée sensible n'est protégée uniquement par ce guard.

## 15. Home + Planning chirurgien réels (Lot 2, D-096, 2026-08-06)

`/app/s` (`SurgeonHomePage.tsx`) et `/app/s/planning` (`SurgeonPlanningPage.tsx`)
remplacent leurs replis `ComingSoonPage` du Lot 1 (§14.5) par des écrans réels,
construits en réutilisant au maximum le moteur planning de l'instrumentiste — jamais
une deuxième implémentation de calendrier.

### 15.1 `planningPrimitives.tsx` — extraction, pas une réécriture

Le moteur de grille/calendrier de `pages/instrumentist/PlanningPage.tsx` (date-math,
`buildMonthGridCells`, `SegmentedControl`, `WeekStrip`, `MonthGrid`, `MissionListRow`,
`EmptyStateRow`) est déplacé tel quel vers
`frontend/src/app/features/mobile-planning/planningPrimitives.tsx`, sans changement de
comportement. `PlanningPage.tsx` importe désormais ces fonctions au lieu de les
définir localement, et ré-exporte `buildMonthGridCells`/`formatDateToYmd` pour la
compatibilité de son test existant. Non-régression verrouillée à trois niveaux :
`PlanningPage.test.tsx` (24 tests, rendu complet de la page instrumentiste, inchangé),
un nouveau `planningPrimitives.test.tsx` (contrat direct du module partagé — les
valeurs par défaut de `MonthGrid` restent `secondaryLabel="À encoder"`/ambre, dont
dépend `PlanningPage.tsx` sans jamais les passer explicitement), et
`SurgeonPlanningPage.test.tsx` (le même moteur, utilisé avec des props différentes,
sans jamais dupliquer le calcul de grille).

Reste volontairement hors de ce module (spécifique à chaque rôle, jamais généralisé de
force) : la classification "à encoder"/"à couvrir" d'une mission, le libellé de la
personne affichée sur une ligne (chirurgien pour l'instrumentiste, instrumentiste pour
le chirurgien), et la bannière d'état vide (CTA différent par rôle).

### 15.2 Couverture — jamais recalculée côté frontend

`SurgeonHomePage`/`SurgeonPlanningPage` lisent exclusivement `mission.covered`
(backend-calculé, voir `docs/api.md` §3.2 et `PlanningCoverageService::isCovered()`,
même règle que les KPI planning du Batch 15F). "À couvrir" au sens filtrable/actionnable
correspond précisément au statut `OPEN` (`isActionableUncovered()`/`isUncovered()`) —
les statuts `DRAFT`/`DECLARED`/`REJECTED`/`ENCODING_IN_PROGRESS` ne sont ni couverts ni
"à couvrir" au sens actionnable (visibles seulement sous le filtre "Toutes").
`CANCELLED` n'est jamais compté ni comme couvert ni comme à couvrir, et reste exclu de
tous les comptages "résumé du mois" — affiché avec un rendu discret (pastille grise
"Annulée") plutôt que masqué, pour rester compréhensible sans polluer la lecture
quotidienne.

### 15.3 Home chirurgien — deux requêtes self-scoped, jamais `assignedToMe`

`SurgeonHomePage` interroge deux fois `GET /api/missions` sans le paramètre
`assignedToMe` : une fenêtre "à venir" (90 jours, pour trouver la prochaine mission
réelle) et une fenêtre "ce mois-ci" (pour le résumé). **Piège backend identifié avant
implémentation** : `MissionService::list()` code en dur `assignedToMe: true` sur
`m.instrumentist` — le passer pour un chirurgien viderait systématiquement les
résultats. Le self-scope chirurgien (`m.surgeon = :self`) s'applique automatiquement
dès que `assignedToMe` est omis pour un appelant `ROLE_SURGEON`. Aucun nouvel endpoint
"Home" dédié : le listing existant suffit. Le podium d'activité (section D du plan) est
volontairement absent de ce lot — jamais un chiffre inventé en attendant le vrai calcul
backend (lot Activité, non livré).

### 15.4 Planning chirurgien — vues Mois/Semaine, filtre Toutes/Couvertes/À couvrir

`SurgeonPlanningPage` réutilise `WeekStrip`/`MonthGrid` avec des props adaptées
(`secondaryLabel="À couvrir"`, couleur ambre inchangée) et un filtre local
Toutes/Couvertes/À couvrir agissant sur le jeu de données déjà chargé (aucune requête
réseau supplémentaire au changement de filtre). Le clic sur une ligne ou un jour de la
grille ouvre `MissionDetailContent` (voir §15.5) dans un `Dialog`, jamais une page
dédiée. Vue Semaine : chips 7 jours identiques à l'instrumentiste (position, swipe,
navigation) ; Vue Mois : priorité lisibilité heure/site/couverture, sans gros badges.

### 15.5 Détail mission chirurgien — même composant, jamais un `SurgeonMissionDetail`

`/app/s/missions/:id` réutilise `MissionDetailPageI`
(`pages/instrumentist/MissionDetailPage.tsx`), exactement comme
`MissionDetailContent` intégré en `Dialog` depuis Home/Planning — jamais un composant
dédié. Le rendu est entièrement piloté par `mission.allowedActions[]` (jamais de
branchement par rôle dans ce composant) : pour un chirurgien,
`MissionActionsService` (backend) n'accorde jamais `encoding`/`edit_hours`/`submit`
(ces droits ne dépendent que de `ROLE_MANAGER`/`ROLE_ADMIN`/`ROLE_INSTRUMENTIST`), donc
aucun bouton d'action instrumentiste n'apparaît jamais pour un chirurgien — garantie
structurelle, pas un test qui pourrait devenir obsolète. Le composant affiche déjà
site/horaire/chirurgien/type/statut ; ce lot y ajoute uniquement une ligne
"Instrumentiste" (nom ou "À couvrir"), neutre pour l'instrumentiste qui la voit aussi
(sa propre affectation). Zéro donnée patient, zéro donnée financière — jamais exposées
par ce composant, quel que soit le rôle.

**`rate_instrumentist`/`dispute_hours` — gap documenté, pas implémenté** : ces deux
chaînes existent dans `allowedActions` mais n'ont aucune implémentation backend
(aucun endpoint, DTO, service ou Voter associé — vérifié par recherche exhaustive dans
le code). Décision explicite : ne pas fabriquer de bouton frontend pour une action dont
le contrat backend n'existe pas. À construire dans un lot dédié qui définira d'abord ce
contrat.

### 15.6 Notifications — `NotificationTargetResolver` mis à jour

`NotificationTargetResolver` route désormais les notifications liées à une mission
chirurgien vers `/app/s/missions/{id}` (au lieu du repli générique `/app/s` du Lot 1),
et les notifications planning agrégées (`PLANNING_DEPLOYED_SURGEON`,
`PLANNING_RESENT_MANUAL`) vers `/app/s/planning` (au lieu de `/app/s`) — ces écrans
réels existent désormais. Isolation de rôle inchangée : une notification liée à une
mission reste spécifique au rôle du destinataire, jamais une route partagée entre
rôles malgré le composant de détail partagé (§15.5).

### 15.7 Synchronisation — React Query standard, toujours pas de nouvel endpoint

Comme au Lot 1 (§14, décision "pas de généralisation pour la seule symétrie"),
`SurgeonHomePage`/`SurgeonPlanningPage` s'appuient sur React Query standard
(invalidation/refetch au focus/online déjà fournis par défaut) au-dessus de
`GET /api/missions` déjà auto-scopé. Aucun `useSurgeonMissionSync()` créé par
anticipation ; `useInstrumentistMissionSync()` reste strictement instrumentiste.

### 15.8 Portée non traitée dans ce lot

Activité chirurgien (podium réel, agrégats), absences self-service, demandes de
mission (`SurgeonMissionRequest`), signalement d'anomalie d'encodage, export `.ics` —
tous hors périmètre, chacun son propre lot (voir D-095 §Portée non traitée, toujours
valable). Préparation navbar Absences (§14.5) reconfirmée inchangée : toujours un
simple array `Tab`, trois touch-points, aucune entrée tant que le module réel n'est
pas livré.

## 16. Absences self-service partagé Chirurgien + Instrumentiste (Lot 3, D-097, 2026-08-06)

`/app/s/absences` et `/app/i/absences` remplacent leur repli `ComingSoonPage` (le
second n'existait même pas encore comme route) par un module réel, entièrement
partagé entre les deux rôles — jamais `SurgeonAbsencesPage`/`InstrumentistAbsencesPage`.
Réutilise le domaine `Absence` existant sans aucune migration ni nouvelle entité (voir
D-097 pour l'ensemble des décisions).

### 16.1 Backend — `SelfAbsenceController`, distinct du flux manager

Nouveau contrôleur `/api/absences/mine` (GET liste, POST création, PATCH/DELETE
`{id}`, GET `/impact-preview`), entièrement séparé d'`AbsenceController`
(`/api/absences`, `PLANNING_MANAGE`-only, inchangé). Nouveau `AbsenceVoter` :
`SELF_ACCESS` (rôle SURGEON/INSTRUMENTIST, sans sujet — liste/création/aperçu) et
`SELF_MANAGE` (ownership + éditabilité, évalué sur une instance `Absence` —
modification/suppression). Voir `docs/api.md` §42 pour le contrat complet.

**Invariant de sécurité absolu :** le contrôleur ne lit jamais `userId` depuis le
payload client — `absence.user`/`absence.createdBy` valent systématiquement
`$currentUser`. L'appartenance est toujours revérifiée côté serveur pour
GET/PATCH/DELETE, jamais déduite de l'ID de route seul.

### 16.2 Impact planning — aperçu réel, jamais un moteur dupliqué

`AbsenceImpactService` gagne `previewOverlappingMissions(User, dateStart, dateEnd):
Mission[]` — un wrapper public, purement en lecture, autour de la même requête de
recouvrement que `sync()` (`ALERTABLE_STATUSES`). Utilisé à la fois pour l'aperçu live
dans `AbsenceFormSheet` (avant sauvegarde) et pour calculer
`missionsImpactedCount` dans la réponse de création/modification — capturé **avant**
tout appel à `AbsenceMissionReactionService`/`AbsenceImpactService`, sans quoi une
mission auto-libérée/annulée sortirait de la requête avant d'avoir pu être comptée.

**Règle métier explicite : l'impact ne bloque jamais la création.**
`SelfAbsenceController::create()` persiste toujours l'absence, quel que soit le
nombre de missions concernées ; les services existants (inchangés) traitent ensuite
l'impact exactement comme pour une absence créée par un manager.

### 16.3 Notification manager — le vrai trou comblé (jamais un doublon)

`AbsenceImpactService` ne notifiait le manager que lorsqu'une `PlanningAlert` était
réellement levée. Avant ce lot, seul un manager créait une absence (il savait déjà) —
le self-service change cette hypothèse : un chirurgien/instrumentiste peut déclarer
une absence sans aucun recouvrement, et le manager n'en apprenait alors rien. Nouveau
`NotificationType::ABSENCE_SELF_DECLARED` (in-app uniquement, jamais email/push —
voir `AbsenceSelfDeclaredMessageHandler`), dispatché async
(`AbsenceSelfDeclaredMessage`) **uniquement** quand `AbsenceImpactService` n'a levé
aucune nouvelle alerte — jamais en doublon de `PLANNING_ALERT`.

### 16.4 Règle passé/futur (self-service uniquement)

Le flux manager n'impose aucune restriction temporelle. Le self-service en introduit
une, volontairement plus stricte, propre à l'auto-déclaration : une absence reste
modifiable/supprimable tant que `dateEnd >= aujourd'hui`, devient lecture seule une
fois entièrement passée (`AbsenceVoter::isStillEditable()`, champ `editable` exposé
au frontend). Décision assumée, pas déduite d'une règle préexistante.

### 16.5 Frontend — `features/self-absences/`, un seul module

```text
features/self-absences/
├── api/
│   ├── selfAbsences.api.ts
│   └── selfAbsences.types.ts
├── components/
│   ├── AbsenceFormSheet.tsx      — SheetModal, segmented control Jour unique/Période,
│   │                                suggestions de motif (texte libre), aperçu d'impact
│   ├── AbsenceImpactPreview.tsx  — lecture seule, jamais bloquant, `counterpart` déjà
│   │                                résolu côté backend (aucune branche par rôle)
│   └── AbsenceListItem.tsx       — jour unique = une date ; période = début → fin + durée
└── SelfAbsencesPage.tsx          — liste groupée par mois, bascule À venir/Passées
                                     (filtre local, aucune requête serveur), création/
                                     édition/suppression
```

Monté sans changement sur les deux routes — le composant n'a aucune connaissance du
rôle du viewer, tout le comportement différenciateur (contenu de la liste,
`counterpart` de l'impact) est déjà résolu côté backend. Convention jour
unique/période : le backend représente toujours un jour unique par
`dateStart === dateEnd` (comme D-050 côté manager), jamais exposée telle quelle —
`AbsenceFormSheet` reconstruit le bon segment en édition uniquement depuis cette
égalité.

Une mutation qui modifie potentiellement le planning (`AbsenceMissionReactionService`
peut libérer/annuler une mission) invalide aussi les queries `["missions", ...]`
(`SelfAbsencesPage.invalidateAfterMutation()`), pas seulement `["self-absences"]` —
pour que Home/Planning chirurgien et instrumentiste reflètent immédiatement la
conséquence sans rafraîchissement manuel.

### 16.6 Navbar — Absences devient un onglet direct

Activation de la préparation posée au Lot 1 (§14.5/D-095, 3 touch-points exacts :
`TabKey`, `WAVE_SHAPE_KEY`, les deux tableaux de tabs) : chirurgien
`Accueil | Planning | Absences | Activité | Plus`, instrumentiste
`Aujourd'hui | Planning | Offres | Absences`. L'entrée "Mes indisponibilités" du menu
"Plus" chirurgien (Lot 1) est retirée — jamais deux points d'accès vers le même écran
une fois qu'un onglet direct existe.

### 16.7 Portée non traitée dans ce lot

Comme D-095/D-096 : Activité chirurgien réelle, `SurgeonMissionRequest`, distinction
`VIEW_ENCODING`/`EDIT_ENCODING`, signalement d'anomalie, export `.ics`. Absence
d'`AuditEvent` sur le flux self-service — limite assumée (le flux manager existant
n'en produit déjà aucun ; en ajouter un uniquement côté self-service aurait été une
incohérence plutôt qu'une correction), voir D-097.

Exception ouverte par D-117 (§16.8) : `remove-day` reçoit un `AuditEvent`, mais pour
une raison propre à cette seule opération (destructive, déclenchée depuis un flux de
blocage de claim, jamais depuis un simple create/update d'absence) — cette limite
générale sur create/update/delete reste inchangée.

### 16.8 `POST /mine/{id}/remove-day` — retrait d'un jour depuis un claim bloqué (D-117, 2026-09-09)

Motivé par un bug remonté par une instrumentiste : une absence déclarée « le matin
seulement » (texte libre dans `reason`) bloquait le claim d'une mission l'après-midi du
même jour, sans que l'UI n'offre de sortie. Le modèle `Absence` reste **strictement
journalier** (pas de `startTime`/`endTime`, aucun parsing du texte libre) — la
résolution est un découpage de calendrier explicite, jamais une inférence d'intention.

Quand `MissionEligibilityService::evaluate()` refuse un claim pour `EligibilityReason::ABSENT`,
`MissionPostDeployService::claim()` lève désormais `MissionClaimIneligibleException`
(mappée par `ApiExceptionSubscriber` en `409 { code: "MISSION_CLAIM_INELIGIBLE", reason:
"ABSENT", absenceId, date }` — voir docs/api.md). Le frontend (`OffersPage`) affiche une
modale explicite « Retirer mon absence pour ce jour » ; **aucun re-claim automatique**
après retrait, l'utilisateur reclique sur « Prendre la mission ».

`SelfAbsenceController::removeDay()` réduit ce retrait à une combinaison des trois
opérations déjà existantes (delete/shrink/create), rejouant systématiquement
`reactAndSync()` (même pipeline de 9 collaborateurs que create/update/delete
manager — §15/D-062), jamais une voie parallèle :

| Cas | Position du jour | Opération |
|---|---|---|
| A | seule journée de la période | suppression complète (`deleteAbsence()`) |
| B | premier jour d'une période plus longue | `dateStart += 1` |
| C | dernier jour d'une période plus longue | `dateEnd -= 1` |
| D | jour au milieu | `dateEnd = jour - 1` sur la période existante + nouvelle `Absence` `[jour + 1, dateEnd original]` |

Invariant testé explicitement (cas D) : retirer un jour du milieu d'une période ne
touche **jamais** les autres jours au-delà de la coupure — `10→15 sept, retrait du 12`
donne exactement `10→11` + `13→15`, rien d'autre.

Autorisation par `AbsenceVoter::SELF_MANAGE` (identique à `PATCH`/`DELETE` — jamais de
comparaison d'id inline dans le controller). Exception à §16.7 : `AuditEvent(ABSENCE_DAY_REMOVED)`
via `AuditService::recordGlobal()` (mission-indépendant), payload `{ absenceId,
removedDate, originalDateStart, originalDateEnd }`, aucune donnée patient.

## 17. Activité chirurgien + podium personnel (Lot 4, D-098, 2026-08-07)

`/app/s/activity` remplace son repli `ComingSoonPage` par un module réel — activité
personnelle du chirurgien connecté, jamais un classement entre chirurgiens. Voir D-098
pour l'ensemble des décisions.

### 17.1 Backend — `SurgeonActivityController`, agrégation centralisée

Nouveau contrôleur `/api/surgeon/activity` (GET, params `from`/`to`), nouveau
`SurgeonActivityVoter::SELF_ACCESS` (rôle `ROLE_SURGEON` uniquement, sans sujet —
mirrors `AbsenceVoter::SELF_ACCESS`, D-097). `SurgeonActivityService` centralise la
règle de comptage (`COUNTED_STATUSES = [VALIDATED, CLOSED]`, unique source de vérité,
jamais recopiée ailleurs) et le groupement (`InterventionType.id` réel, `mi.code` en
fallback pour les lignes legacy pré-Lot 5 sans FK — voir docs/api.md §43 pour le détail
du contrat et de la stratégie de groupement).

**Source de vérité :** `MissionIntervention` rattachée à une `Mission` dont
`mission.surgeon = utilisateur authentifié` — jamais `MissionInterventionDraft`
(provisoire, avant résolution du matériel par l'instrumentiste).

**Performance :** 3 requêtes DQL agrégées exactement, aucun N+1
(`missionCount` seul, groupement réel, groupement legacy — `interventionCount` dérivé
en PHP). Utilise les index existants `idx_mission_start_status` et
`idx_intervention_mission`, aucune migration nécessaire.

**Sécurité :** self-scopé sans exception — un éventuel `?surgeonId=` dans la requête
n'est jamais lu par le contrôleur. INSTRUMENTIST et MANAGER reçoivent 403. Aucune
donnée patient/tarif/montant/rémunération dans la réponse.

### 17.2 Frontend — `features/surgeon-activity/`, cache partagé avec Home

```text
features/surgeon-activity/
├── api/
│   ├── surgeonActivity.api.ts
│   └── surgeonActivity.types.ts
├── components/
│   └── PodiumRows.tsx        — podium partagé (Activity ET Home), `showHeading`
│                                optionnel pour éviter le double eyebrow sur Home
├── period.ts                 — calcul Mois/Année, intervalles demi-ouverts [from, to)
│                                (même convention que getRange() dans mobile-planning)
├── useSurgeonActivity.ts      — hook partagé, queryKey dérivée du range calculé
└── SurgeonActivityPage.tsx    — toggle Mois/Année, navigation < >, résumé, podium,
                                  liste complète, empty state
```

`useSurgeonActivity(mode, referenceYmd)` est consommé à l'identique par
`SurgeonActivityPage` et `SurgeonHomePage` : avec les mêmes défauts (année en cours),
les deux produisent la **même** `queryKey` React Query — une seule requête réseau,
jamais un second calcul côté Home. `SurgeonHomePage` n'affiche sa carte podium que si
`interventions.length > 0` (jamais une grande section vide) ; le CTA "Voir toute
l'activité" ouvre `/app/s/activity`.

### 17.3 Podium — personnel, jamais un classement

`interventions.slice(0, 3)` (déjà triées côté backend, count DESC puis label ASC) —
moins de 3 types → podium partiel, aucun type → pas de podium du tout. Jamais le nom
d'un autre chirurgien, jamais un rang, jamais une comparaison inter-chirurgiens.

### 17.4 Navbar

Onglet "Activité" déjà préparé au Lot 1 (§14.5/D-095, `TabKey`/`WAVE_SHAPE_KEY`/
`SURGEON_TABS`) — pointait vers `ComingSoonPage`, pointe désormais vers
`SurgeonActivityPage` réelle. Aucun changement de structure de navbar dans ce lot.

### 17.5 Portée non traitée dans ce lot

Comme D-095/D-096/D-097 : `SurgeonMissionRequest`, distinction
`VIEW_ENCODING`/`EDIT_ENCODING`, signalement d'anomalie, export `.ics`. Drill-down
(clic sur une catégorie → missions correspondantes) volontairement reporté —
nécessiterait un endpoint supplémentaire non justifié par ce lot. Aucun `AuditEvent`
(endpoint en lecture seule).

## 18. Demande de mission chirurgien — SurgeonMissionRequest (Lot 5, D-099, 2026-08-08)

Le chirurgien exprime une intention de mission sans jamais créer de Mission
lui-même — seul un manager/admin peut convertir une demande acceptée, de façon
atomique et auditée. Voir D-099 pour l'ensemble des décisions.

### 18.1 Backend — domaine dédié, atomicité transactionnelle

Nouvelle entité `SurgeonMissionRequest` (jamais un détournement de
`MaterialItemRequest`/`InterventionTypeRequest`/`Mission DECLARED`). Deux
contrôleurs : `SurgeonMissionRequestController` (`/api/surgeon/mission-requests`,
self-scopé) et `ManagerSurgeonMissionRequestController`
(`/api/manager/surgeon-mission-requests`, `SurgeonMissionRequestVoter::MANAGE` —
jamais `BillingVoter::MANAGE`).

`SurgeonMissionRequestService::accept()`/`reject()` sont entièrement dans un
`$em->wrapInTransaction()`, verrou pessimiste posé sur la demande avant toute
décision (même pattern que `MissionInterventionDraftService::resolve()`, EPIC Revue
instrumentiste Lot 3) : `status=ACCEPTED` et `createdMission` sont structurellement
toujours posés ensemble, jamais l'un sans l'autre. Concurrence (§22) : la seconde
revue simultanée relit `status` sous verrou et échoue proprement (`409
SURGEON_MISSION_REQUEST_ALREADY_REVIEWED`). Conflits planning (§23) : réutilise
`PlanningConflictDetectionService::findConflict()` tel quel avant toute écriture —
un conflit laisse la demande `PENDING`, aucune Mission fantôme.

**Statut de la Mission créée : `DRAFT`** — `MissionService::create()` (l'unique
point d'entrée officiel, R-04) pose toujours ce statut, y compris pour la création
manager ad hoc existante ; la publication (`OPEN`) reste un second geste explicite
via `POST /api/missions/{id}/publish`, inchangé par ce lot. Décision fondée sur le
code observé (voir D-099).

**Site eligibility :** réutilise `SiteMembership` (déjà existante) — aucune nouvelle
table d'affiliation.

### 18.2 Notifications & audit — même famille que D-093

`SURGEON_MISSION_REQUEST_CREATED` (→ managers/admins, in-app + push ; email opt-in —
défaut désactivé, envoyé seulement si le manager coche « E-mail » dans ses préférences,
amendement 2026-10-06 de D-099) ;
`SURGEON_MISSION_REQUEST_ACCEPTED`/`REJECTED` (→ chirurgien, push puis repli email).
`NotificationTargetResolver` gagne deux routes de deep-link dédiées (demande créée →
`/app/m/missions/requests` pour un manager ; demande refusée → `/app/s/requests`,
aucune Mission n'existant) — une demande acceptée retombe sur la route générique
`/app/s/missions/{id}` (une Mission existe désormais). `AuditEvent` rigoureux sur
les 3 transitions (`recordGlobal()` pour CREATED/REJECTED sans Mission, `record()`
sur la Mission pour ACCEPTED) — contrairement à l'ancien flux `MaterialItemRequest`.

### 18.3 Frontend chirurgien — `features/surgeon-mission-requests/`

```text
features/surgeon-mission-requests/
├── api/
│   ├── surgeonMissionRequests.api.ts
│   └── surgeonMissionRequests.types.ts
├── SurgeonMissionRequestFormPage.tsx   — /app/s/mission-requests/new, SheetModal,
│                                          recette DeclareMissionPage (StepperRow
│                                          date/heures, SelectField site/type),
│                                          site limité à GET /api/me → sites[]
└── SurgeonMissionRequestsPage.tsx      — /app/s/requests ("Mes demandes"), groupes
                                           En attente / Traitées, lecture seule pour
                                           PENDING (§19), lien "Voir la mission" pour
                                           ACCEPTED
```

CTA "+ Demander une mission" sur `SurgeonHomePage` ET `SurgeonPlanningPage` — jamais
une 6ᵉ entrée bottom nav (l'onglet "Absences" reste le dernier ajouté, D-097).

### 18.4 Frontend manager — onglet contextuel de `MissionsListPage`

`features/manager-mission-requests/SurgeonMissionRequestsPanel.tsx` — Tabs PENDING/
ACCEPTED/REJECTED (calque `CatalogueRequestsPage`), dialogs Accepter (résumé lecture
seule + commentaire optionnel) / Refuser (motif obligatoire). Monté sur un troisième
onglet de `MissionsListPage` (`/app/m/missions/requests`), même principe exact que
l'onglet "À valider" existant (bascule entre routes, un seul composant qui adapte son
contenu via `location.pathname`) — jamais une nouvelle section top-level, jamais
mélangé avec `Catalogue > Demandes` (domaine distinct). Badge `PENDING` sur l'onglet
via `useNavBadgeCount` (généralisé depuis le badge Catalogue existant, aucun nouveau
mécanisme de polling).

### 18.5 Portée non traitée dans ce lot

Ajustement des informations (site/date/heures) par le manager avant acceptation —
scope réduit à un commentaire de revue, voir D-099. Drill-down, export `.ics`,
annulation d'une demande `PENDING` par le chirurgien (V1 : lecture seule).

## 19. Consultation encodage chirurgien + EncodingAnomalyReport (Lot 6, D-100, 2026-08-09)

Ferme la boucle Mission → encodage instrumentiste → consultation chirurgien →
signalement éventuel → traitement manager. Voir D-100 pour l'ensemble des décisions.

### 19.1 Backend — `VIEW_ENCODING`/`EDIT_ENCODING`, jamais un endpoint parallèle

`GET /api/missions/{id}/encoding` reste l'unique point d'entrée — seul l'attribut
d'autorisation change (`MissionVoter::VIEW_ENCODING`, nouveau, lecture seule ;
`EDIT_ENCODING` reste l'unique porte pour toutes les mutations, inchangé, 0
régression). `MissionEncodingGuard::assertEncodingAllowed()` (garde d'ÉCRITURE) est
retiré du chemin `GET` — effet de bord bénéfique : le manager peut désormais consulter
l'encodage d'une mission `VALIDATED`/`CLOSED`/`REJECTED`, ce qu'un couplage incorrect
bloquait avant ce lot.

`MissionActionsService` gagne `"view_encoding"` dans `allowedActions` pour un
chirurgien éligible (mêmes statuts que le Voter), jamais en même temps que
`"encoding"`/`"edit_encoding"` (rôles mutuellement exclusifs sur ce point).

**Audit champ par champ du DTO :** `MaterialItemSlimDto.billingStatus` (catalogue,
D-092) s'est révélé être une fuite réelle vers le chirurgien. Correctif ciblé, pas une
suppression globale (le champ reste nécessaire à l'instrumentiste et au manager) :
`MaterialItemMapper::toSlim(MaterialItem $mi, bool $includeBillingStatus = true)`,
`MissionEncodingService::buildEncodingDto()` passe `false` uniquement pour un viewer
chirurgien ; `MaterialItemSlimDto::$billingStatus` devient `?string`, et
`MissionController::getEncoding()` applique `AbstractObjectNormalizer::
SKIP_NULL_VALUES` uniquement sur la réponse chirurgien (la clé disparaît du JSON,
jamais juste `null` — et jamais appliqué au manager/instrumentiste, dont la forme de
réponse reste strictement inchangée).

### 19.2 Backend — domaine dédié `EncodingAnomalyReport`

Entité minimale (`mission`, `reporter`, `type` [5 valeurs fermées], `comment`
[toujours requis], `status` [`OPEN`/`RESOLVED`], `resolvedBy`/`resolvedAt`/
`resolutionComment`) — jamais un détournement de `MaterialItemRequest` (référentiel
catalogue, concept différent). `EncodingAnomalyReportController`
(`/api/missions/{id}/encoding-anomaly-reports` pour créer/lister,
`/api/encoding-anomaly-reports/{id}/resolve` pour résoudre) + `EncodingAnomalyReportVoter`
(`SELF_ACCESS`/`MANAGE`, même famille que D-097/D-099).

`EncodingAnomalyReportService::resolve()` : même pattern transactionnel que D-099
(`$em->wrapInTransaction()` + `LockMode::PESSIMISTIC_WRITE` + `refresh()` avant
revalidation) — double résolution concurrente échoue proprement (`409
ENCODING_ANOMALY_REPORT_ALREADY_RESOLVED`). `create()` refuse un second signalement
`OPEN` pour (mission, reporter) (`409`, anti-duplication §14) — redevient possible une
fois le précédent `RESOLVED`. **Résoudre ne mute jamais `MissionIntervention`/
`MaterialLine`** — uniquement le signalement lui-même ; la correction réelle continue
d'utiliser les workflows existants, jamais couplée automatiquement.

Notifications même orchestration que D-093/D-099 :
`ENCODING_ANOMALY_REPORTED` (→ managers/admins, in-app + push, jamais email) ;
`ENCODING_ANOMALY_RESOLVED` (→ chirurgien, push puis repli email). `AuditEvent` sur les
deux transitions, `record()` sur la Mission, sans donnée patient.

### 19.3 Frontend chirurgien — `features/surgeon-encoding/` + `features/encoding-anomaly-reports/`

```text
features/surgeon-encoding/
├── SurgeonEncodingPage.tsx             — /app/s/missions/:id/encoding, réutilise
│                                          fetchMissionEncoding()/getMissionExecution()
│                                          tels quels (aucun nouvel appel réseau créé)
└── components/
    ├── ReadOnlyInterventionCard.tsx     — dédié, jamais InterventionsSection réutilisé
    ├── ReadOnlyMaterialList.tsx           avec ses boutons masqués (un composant
    └── EncodingHoursSummary.tsx           d'édition aux boutons cachés reste un
                                            composant d'édition — handlers/mutations
                                            latents)

features/encoding-anomaly-reports/      — partagé chirurgien (création) + manager
├── api/                                  (résolution), même domaine des deux côtés
│   ├── encodingAnomalyReports.api.ts
│   └── encodingAnomalyReports.types.ts
└── components/
    ├── AnomalyReportSheet.tsx           — SheetModal, RadioGroup (5 types, jamais un
    │                                       <select>), commentaire toujours requis
    ├── AnomalyReportSection.tsx         — bandeau statut + CTA "Signaler un problème"
    │                                       (masqué si un signalement OPEN existe déjà)
    └── AnomalyReportsManagerPanel.tsx   — intégré au tiroir mission manager (D-168),
                                            jamais rendu si aucun signalement n'existe
```

CTA "Encodage de l'intervention" ajouté dans `MissionDetailContent`
(`pages/instrumentist/MissionDetailPage.tsx`, composant partagé instrumentiste +
chirurgien, piloté par `allowedActions` — jamais de branchement par rôle/URL) : navigue
vers `/app/s/missions/{id}/encoding` quand `view_encoding` est présent (jamais en même
temps que le CTA instrumentiste "Encoder la mission").

### 19.4 Frontend manager — intégré au détail Mission existant

`AnomalyReportsManagerPanel` monté dans le tiroir mission manager
(`features/missions/drawer/ManagerMissionDrawer.tsx`, D-168), sous l'historique — jamais une nouvelle route de listing top-level
(fondé sur l'UX actuelle : les signalements sont rares et intrinsèquement liés à une
Mission). N'affiche rien tant qu'aucun signalement n'existe pour la mission (cas
largement majoritaire).

### 19.5 Portée non traitée dans ce lot

Résolution instrumentiste (V1 : manager/admin uniquement). Workflow multi-étapes de
résolution (V1 : `OPEN`/`RESOLVED`). Correction automatique de l'encodage couplée à la
résolution (décision explicite contraire, voir D-100). Carte dédiée sur
`SurgeonHomePage` (statut visible uniquement sur l'écran d'encodage + notifications).

## 20. Escalade J-14 des Missions OPEN (D-110)

Notifie le chirurgien une fois par épisode OPEN quand une Mission reste non couverte à
moins de 14 jours de son début, avec invitation explicite à chercher une solution
alternative (aide opératoire firme).

### 20.1 Composants

- `CheckUncoveredEscalationsCommand` (`app:planning:check-uncovered-escalations`) —
  commande planifiée, orchestration uniquement : sélection DQL des candidates
  (`status = OPEN`, `startAt` dans `]now, now+14j]` calculé en Europe/Brussels,
  `uncoveredEscalationSentAt IS NULL`), boucle isolée par mission (une erreur ne bloque
  pas le batch), résumé final. Pas de logique métier — délègue entièrement à
  `MissionPostDeployService`.
- `MissionPostDeployService::markUncoveredEscalationSent()` — verrou `PESSIMISTIC_WRITE`,
  revalidation après verrou, mutation + `AuditEvent` + flush, dans une transaction ;
  retourne `false` sans rien muter si une exécution concurrente a déjà traité la
  Mission entretemps. Même convention que `claim()`/`start()`.
- `MissionPostDeployService::resetEscalationIfLeavingOpen()` — point unique de
  réinitialisation du marqueur, appelé depuis les 6 méthodes qui mutent réellement le
  statut d'une Mission (`release()`, `start()`, `cancel()`, `restoreAfterCancellation()`,
  `claim()`, `assign()`). Règle purement comportementale (sortie réelle d'OPEN), pas une
  liste de cas particuliers à maintenir.
- `Mission.uncoveredEscalationSentAt` — champ nullable ; sémantique "épisode OPEN
  courant déjà escaladé", pas "escaladé un jour dans le passé" — c'est la
  réinitialisation systématique à la sortie d'OPEN qui rend un nouvel épisode
  éligible à sa propre escalade.
- `MissionUncoveredEscalationMessageHandler` — in-app + Push + email via
  `NotificationPreferenceResolver`/Messenger existants (aucun pipeline parallèle),
  contenu générique sans donnée patient, pas de résolution automatique de firme.

### 20.2 Idempotence et concurrence

Le marqueur persistant (pas un simple log ni un verrou applicatif éphémère) garantit
qu'une Mission ne reçoit jamais deux escalades pour le même épisode OPEN, y compris
sous exécutions concurrentes (cron + lancement manuel simultanés) — la seconde
exécution trouve le marqueur déjà posé après avoir acquis son propre verrou et repart
sans muter ni notifier.

### 20.3 Planification

Cron serveur (pas de Symfony Scheduler dans ce projet, cohérent avec D-064/D-083),
fenêtre J-14 calculée en interne par la commande en Europe/Brussels — absorbe tout
décalage été/hiver même si le cron serveur est planifié en UTC fixe. Un seul tick
quotidien suffit (pas de garde horaire à la minute près comme D-083, la fenêtre étant
une comparaison de plage et non un instant précis). Activé en production le
2026-08-14 (`CRON_TZ=Europe/Brussels`, 07:00 heure belge réelle — voir
docs/production.md pour le détail et la preuve d'activation).

## 21. Tarification firme conditionnée à un choix obligatoire (D-111)

### 21.1 Principe

Certaines prestations facturent un forfait différent selon une réponse obligatoire
saisie à l'encodage (ex. Globus TLIF — forfait différent selon l'implant intersomatique
posé, Signature vs Altera). Le modèle standard `Firm × InterventionType →
PricingRule` (D-067) reste inchangé et couvre l'immense majorité des prestations ; ce
mécanisme est une extension optionnelle, générique, jamais une sémantique clinique en
dur — la question et les labels d'options viennent entièrement de la configuration
manager.

```text
FirmServiceOffering
└── RequiredChoiceGroup (question, active)   [1-N en base, 1 seul actif en pratique — V1]
    └── ChoiceOption[] (label, materialItem?, active)

PricingRule
└── choiceOption: ChoiceOption | null         [discriminant optionnel, INTERVENTION_FEE uniquement]

MissionIntervention
└── selectedChoiceOption: ChoiceOption | null [réponse instrumentiste, jamais un montant]
```

### 21.2 Invariant D-067 préservé — un seul moteur de résolution

`PricingRuleResolver` reste l'unique porte d'entrée du calcul financier et ne lit
jamais `FirmServiceOffering`/`RequiredChoiceGroup` (vérifié par
`PricingRuleResolverArchitectureTest`, inchangé). `ChoiceOption` est un paramètre
optionnel de `resolveInterventionFee()`, résolu et transmis par l'appelant
(`FinancialCalculationService`) — exactement le même patron que `InterventionType`/
`MaterialItem`. `hasOverlap()` traite ce discriminant comme faisant partie de la cible :
deux options d'un même groupe, ou une règle scopée vs une règle standard (`null`), ne
se chevauchent jamais entre elles même sur des dates identiques.

Nouveau `RequiredChoiceGroupResolver`, même nature et même exception scopée à
l'invariant D-067 que `RepresentativePolicyResolver` (D-092) — seul point de lecture de
`RequiredChoiceGroup`/`ChoiceOption`, jamais importé par `PricingRuleResolver`. Consommé
par `InterventionService` (validation d'encodage) et
`FinancialCalculationService::resolveFirmInterventionLine()` (défense en profondeur,
anomalie `MISSING_REQUIRED_CHOICE_ANSWER`).

Le chemin legacy `FirmInvoiceService::preview()/generate()` (Lot 1/D-067) avait été
corrigé pour filtrer aussi par `choiceOption` — sans ce correctif, deux règles scopées à
des options différentes auraient matché indifféremment au premier trouvé sur ce chemin.
Ce chemin a depuis été **supprimé** (D-121) ; seul `FinancialCalculationService` (qui
applique déjà ce même filtre via `PricingRuleResolver::resolveInterventionFee()`) résout
désormais des tarifs firme.

### 21.3 Encodage instrumentiste

`MissionIntervention.selectedChoiceOption` suit le patron déjà établi pour
`representativePresent` (D-092) : tri-état à la mise à jour, validation serveur
(réponse exigée dès que le groupe est « opérationnel » — `active` et ≥ 2 options
actives), jamais un montant dans aucune réponse HTTP d'encodage.

`ChoiceMaterialExclusivityService` (ignore tout `PricingRule`/montant) applique
l'exclusivité automatique entre options d'un même groupe : rejette l'attachement d'un
`MaterialLine` dont le matériel appartient à une autre option que celle sélectionnée
(409), et détecte les lignes déjà encodées qui deviendraient incompatibles lors d'un
changement de choix (409 avec confirmation explicite requise avant toute suppression —
jamais silencieuse).

### 21.4 Configuration manager

`FirmOfferingChoiceGroupController` (`BillingVoter::MANAGE`) — `PUT` réutilise et
réactive toujours le même groupe (jamais une recréation à chaque bascule de mode).
Options : suppression physique refusée dès qu'une `PricingRule` ou une sélection
instrumentiste réelle les référence (même convention que `InterventionType`/
`MaterialItem` — désactiver, ne jamais perdre l'historique).

`FirmServiceOfferingController::serialize()` expose deux vues : `choiceGroup` (question
+ options actives uniquement, **seulement si opérationnel**, visible à tout rôle — ce
que consomme l'écran instrumentiste) et `choiceGroupConfig` (vue complète, réservée au
manager, même filtrage que les indicateurs de politique délégué existants).

### 21.5 Rétrocompatibilité

Toutes les prestations existantes continuent de fonctionner sans migration métier
manuelle : `choice_option_id`/`selected_choice_option_id` nullables partout,
`RequiredChoiceGroupResolver` retourne « aucun groupe requis » par défaut. Voir
`docs/decisions.md` D-111 pour le détail complet (migration, tests, endpoints).

---

## 22. Suivi des encodages — cockpit opérationnel manager (D-118)

### 22.1 Pourquoi un module distinct des statistiques financières

Deux questions différentes étaient servies par un seul écran :

- « **Combien** a-t-on généré, facturé, encaissé ? » → statistiques financières (D-077) ;
- « **Qu'est-ce qui a été encodé**, par qui, et qu'est-ce qui réclame mon attention ? » →
  aucun écran ne répondait.

Faute de réponse, les managers lisaient les chiffres financiers comme un proxy de
l'encodage. Ce proxy est structurellement faux : un montant n'existe qu'à travers un
`FinancialCalculation`, qui exige `MissionStatus::VALIDATED` et n'est jamais déclenché
automatiquement. Une période entièrement encodée mais non validée affiche donc zéro euro,
ce qui ne dit rien de l'encodage.

Le suivi des encodages est un module séparé, avec sa propre route, son propre endpoint et
son propre vocabulaire. La page Statistiques reste dédiée à l'analyse financière ; elle
consomme seulement la ventilation du suivi pour expliquer ses zéros.

### 22.2 Composants backend

| Composant | Rôle |
|---|---|
| `Enum\EncodingState` | 8 états dérivés (dont `NOT_DECLARED`, D-172) + libellés FR + prédicats d'action |
| `Dto\EncodingStateFacts` | faits bruts nécessaires à la dérivation |
| `Service\EncodingStateResolver` | **définition canonique unique** de `EncodingState` |
| `Enum\EncodingFinancialState` | statut financier synthétique (sans montant) |
| `Dto\MissionFinancialFacts` | faits financiers bruts |
| `Service\EncodingFinancialStateResolver` | dérivation du statut financier |
| `Service\FinancialCalculationAnomalyExplainer` | traduction des anomalies du dernier calcul échoué — partagée avec la worklist « Facturation firmes » (D-138) |
| `Dto\EncodingTrackingSummary` | ventilation partagée par les deux écrans |
| `Dto\EncodingTrackingItem` | une ligne de suivi |
| `Repository\EncodingTrackingRepository` | agrégats SQL + hydratation bornée |
| `Service\EncodingTrackingService` | orchestration (n'décide rien) |
| `Service\EncodingTrackingRequestParser` | params propres au module |
| `Controller\Api\EncodingTrackingController` | 2 routes, `BillingVoter::MANAGE` |
| `Service\MissionEncodingOverviewService` | D-172 — bloc `encoding` des missions (liste et détail manager) : état via `EncodingStateResolver`, auteurs (audit), verrous réels par niveau ; lecture seule, requêtes fixes par page |
| `Service\MissionPopulationClauseBuilder` | filtres partagés avec D-077 |

Aucune entité, aucune migration : tous les états sont dérivés de données existantes.

### 22.3 Un seul point de dérivation, deux chemins d'alimentation

Le résumé porte sur toute la période, la liste sur une page. Les deux ont besoin du même
`EncodingState`, mais chargent leurs données différemment :

```
                   ┌──────────────────────────────┐
  résumé  ──SQL────▶                              │
  (période entière) │      EncodingStateFacts      │──▶ EncodingStateResolver::resolve()
  liste   ──ORM────▶                              │         (définition unique)
  (page bornée)     └──────────────────────────────┘
```

`EncodingStateFacts` est ce point de rencontre. Sans lui, le résumé aurait été calculé en
`CASE` SQL et aurait divergé de la liste à la première évolution de la règle.

`$now` est calculé une seule fois par réponse et passé explicitement : une mission qui se
termine pendant le traitement ne doit pas être classée différemment dans les KPI et dans
le tableau.

### 22.4 Budget de requêtes

Constant, indépendant du nombre de missions :

- **résumé** : 1 requête de faits (période entière) + 1 requête d'anomalies ;
- **liste** : 1 comptage + 1 requête d'ids + 1 hydratation + 1 faits + 1 financier
  + 1 derniers échecs de calcul, seulement si la page contient une anomalie (D-138) ;
- **détail FINANCE d'une mission** (tiroir, D-138) : mêmes faits que la liste pour UNE
  mission + le dernier échec, expliqué par `FinancialCalculationAnomalyExplainer`.

Les compteurs d'interventions et de lignes de matériel viennent de sous-requêtes corrélées
appuyées sur `idx_intervention_mission` et `idx_material_line_mission` — jamais d'un
parcours de collections Doctrine.

L'hydratation ORM est bornée à la page et joint `surgeon`, `instrumentist`, `site` **et**
`execution` : sans le join sur l'exécution, `resolveEffectiveDuration()` déclencherait un
lazy-load par mission.

Un test fonctionnel mesure le nombre réel de requêtes SQL à 3 puis 12 missions et échoue
si le budget augmente.

### 22.5 Réutilisation stricte de l'existant

Le module ne réimplémente aucune règle déjà posée ailleurs :

- heures → `MissionExecutionService::resolveEffectiveDuration()` (D-071) ;
- éligibilité facturable → `MissionEncodingWorkflowService::isBillable()` (D-070) ;
- « ligne de matériel active » → `quantity > 0`, même définition que
  `countActiveMaterialLines()` ;
- calcul actif / document émis → définitions D-077, inchangées ;
- filtres de population → `MissionPopulationClauseBuilder`, partagé avec D-077 ;
- fenêtre de période → `COALESCE(actualStartAt, startAt)`, identique à `activityRow()`.

Le moteur de tarification n'est **jamais** rejoué depuis un endpoint de lecture : les
anomalies sont lues dans l'historique `AuditEvent FINANCIAL_CALCULATION_FAILED`.

### 22.6 Portée non traitée dans ce lot

- Le filtre `encodingState` s'applique après pagination (l'état n'existe pas en base) :
  `total` reflète la population avant filtrage par état.
- Aucune notification/relance n'est déclenchée depuis ce module — il observe, il n'agit
  pas. Les actions restent dans le détail Mission existant.

## 23. Planning vivant — provenance vs réalité opérationnelle, diffusion d'une mission (D-125)

### 23.1 Deux notions à ne jamais confondre

| Notion | Porteur | Sert à |
|---|---|---|
| **Provenance** d'une génération | FK `Mission.planningVersion` | historique, versionning, `cancel-all`, déploiement (DRAFT → OPEN/ASSIGNED) |
| **Réalité opérationnelle** d'un mois | `PlanningVersionOperationalScope` (période + sites de la version) | calendrier manager (`?planningScopeOf=`), KPI de couverture, `apply-modifications` |

Le constructeur produit le planning initial ; ensuite `Mission` est la réalité. Une mission
créée avant la génération, par elle, ou après (manuellement, demande chirurgien acceptée, reprise
de salle, ajout en mode Modification) fait partie du même calendrier sans jamais être rattachée
à une version qui ne l'a pas générée, et sans jamais relancer `generate()`.

### 23.2 Diffusion d'une mission — `MissionDispatchService`

Point unique, quelle que soit l'origine de la mission :

```
DRAFT (ou OPEN rediffusable)
 ├─ Proposer au pool ────────── OPEN + publication POOL ─────────── claim → ASSIGNED
 ├─ Demander à un instrumentiste OPEN + publication TARGETED (non couverte)
 │                                 ├─ accepte (claim) → ASSIGNED
 │                                 └─ refuse (decline-offer) → OPEN, publication declinedAt,
 │                                                             manager notifié, rediffusable
 └─ Attribuer directement ────── ASSIGNED immédiatement (MissionPostDeployService::assignDirectly)
                                  notification de confirmation uniquement
```

Aucun nouveau statut : « en attente de sa réponse » = OPEN + `MissionPublication` TARGETED
active (modèle préexistant). Chaque mode a son `AuditEventType` ; les notifications passent par
`MissionLifecycleChangedMessage` (OFFERED / ASSIGNED_DIRECTLY / OFFER_DECLINED) — sauf le pool,
qui garde `MissionPublishedMessage`.

### 23.3 Frontend

- `MissionDispatchFields` : seul composant de choix du mode + sélecteur d'instrumentiste par nom
  (instrumentistes du site, éligibilité backend via `GET /api/missions/dispatch-candidates`),
  utilisé par l'assistant de création, la fiche mission et l'acceptation d'une demande
  chirurgien.
- `invalidateOperationalPlanning()` : caches à invalider après toute mutation opérationnelle
  (`missions`, `planning-schedule`, `planning-v2/modification-missions`, `coverage-summary`,
  `dispatch-candidates`, `mission/{id}`).
- `fetchAllMissions()` : pagination complète (l'API plafonne à 100 par page ; un seul appel
  `limit: 500` tronquait silencieusement les premières missions d'un mois chargé).

## 24. Intégration MedVue — liaison des comptes et API machine de lecture des congés (D-140)



```

MedVue (code d'association) ──► utilisateur ──► SurgicalHub, Profil / fiche admin

SurgicalHub ──POST …/link-codes/redeem (secret SH→MV)──► api.medvue.be   (code + id SH)

MedVue ──GET …/links/{linkId}/absences (secret MV→SH)──► api.surgicalhub.be (congés)

MedVue ──DELETE …/links/{linkId} (secret MV→SH)──► api.surgicalhub.be (dissociation)

```



Composants SurgicalHub :



| Composant | Rôle |

|---|---|

| `MedVueAccountLink` / `medvue_account_link` | liaison compte SH ↔ `linkId` MedVue, historique des révocations, au plus une active par compte et par `linkId` |

| `MedVueIntegrationVoter` | `MANAGE_LINK` (soi-même : 4 rôles métier ; autrui : ADMIN) et `MACHINE_READ` (client machine seul) |

| `MedVueIntegrationAuthenticator` + `MedVueIntegrationClient` | firewall `medvue_integration` (`^/api/integrations/medvue/`), secret Bearer comparé à son empreinte SHA-256 |

| `MedVueAccountLinkService` | liaison (limites, normalisation, appel MedVue, audit) et révocations SH / MedVue |

| `MedVueLinkCodeRedeemer` | unique appel sortant vers MedVue (`redeem`), réponses hors contrat = échec technique |

| `MedVueAbsenceExportService` | instantané complet et minimal (`id`, dates) des absences d'une fenêtre |

| `MedVueAccountLinkController` | `GET/POST/DELETE /api/medvue-integration/users/{userId}/link` (JWT) |

| `MedVueIntegrationApiController` | `GET …/absences`, `DELETE …/links/{linkId}` (machine) |

| `SentryIntegrationSecretScrubber` | retire code et secret des rapports Sentry |



Flux de données : seules des données SurgicalHub sortent (identifiant et nom du compte, nom de

l'acteur, dates d'absence). Rien de MedVue n'est stocké hormis le `linkId` opaque. Aucune

écriture sur `Absence` n'est possible par l'intégration. Contrat : `docs/api.md`

« Intégration MedVue » ; décisions : `docs/decisions.md` D-140.


## 25. Journal d'activité transversal et corrélation (H1, D-126)



### 25.1 Rôle de chaque stockage — à ne jamais confondre



| Stockage | Rôle | Source de vérité ? |

|---|---|---|

| `Mission` (et autres entités métier) | état courant | **oui** |

| `AuditEvent` | preuve métier spécialisée (mission, financier, salles…) | oui, pour ce qu'il prouve |

| `UserAuditEvent` | audit administration / utilisateurs | oui, pour ce qu'il prouve |

| `NotificationEvent` | flux in-app de l'utilisateur | oui, pour le « vu / non vu » |

| `OutboundNotification` (+ attempts) | livraison push / email | oui, pour la livraison |

| **`activity_event`** | **chronologie et corrélation transversales** | **jamais** — projection de traçabilité, aucune décision métier ne la lit |



### 25.2 Écriture



```text

HTTP request / console command ──► CorrelationContextListener ──► CorrelationContext (correlationId UUID v7)

                                                                        │

 business service ──► flush ──► postPersist(AuditEvent | UserAuditEvent) ──► AuditEventMirrorListener ─┐

                         │  └─► postPersist/postUpdate/postRemove(Absence) ──► AbsenceActivityListener ─┤

                         └─ planning services (generate / deploy / draft delete / modification) ────────┤

                                                                                                        ▼

                                                     ActivityJournal::record()  (DBAL INSERT, même transaction)

                                                                        │

 bus->dispatch() ──► CorrelationMiddleware ajoute CorrelationStamp ──► transport Doctrine ──► worker

                          worker: CorrelationMiddleware restaure l'opération, handler, puis restaure l'état précédent (finally)

```



- `ActivityJournal` est la **seule** API d'écriture ; il refuse d'écrire hors transaction (sauf

  `recordStandalone()`), valide le type (registre fermé), filtre le payload

  (`ActivityPayloadPolicy`), snapshotte l'acteur (nom, rôle principal, `USER`/`SYSTEM`/

  `WORKER`/`SCHEDULED_TASK` — jamais d'email), applique l'`idempotencyKey`, et résout la

  causalité **uniquement** depuis un id explicite ou une ancre (`absence:{id}`,

  `planning_version:{id}`).

- Les recorders de domaine (`AbsenceActivityListener`, `PlanningActivityRecorder`,

  `AuditEventActivityMapper`) construisent le résumé lisible (texte, sans HTML) et le payload ;

  ils décrivent une décision déjà prise, ils n'en prennent aucune.

- Append-only : `AppendOnlyDriverMiddleware` (SQL) + `ActivityEventOrmGuard` (ORM). Pas de

  trigger (privilèges prod, cf. D-126).



### 25.3 Lecture (préparée pour H6)



Index : `(occurred_at, id)`, `correlation_id`, `(mission_id, occurred_at)`,

`(user_id, occurred_at)`, `(absence_id, occurred_at)`, `(planning_version_id, occurred_at)`,

`(domain, occurred_at)`, `(subject_type, subject_id)`, `(actor_user_id, occurred_at)`,

`UNIQUE(idempotency_key)`. Pagination prévue par curseur `(occurred_at, id)`. Le journal complet

sera réservé Manager/Admin ; les historiques contextuels passeront par les voters métier et

filtreront les domaines financiers (`ActivityDomain::isFinancial()`).



## 26. Distribution et traçabilité des notifications (H2, D-128)



### 26.1 Les trois niveaux



| Niveau | Stockage | Question à laquelle il répond |

|---|---|---|

| Décision | `notification_dispatch` | qui devait être prévenu, de quoi, dans quelle opération, avec quels canaux accordés (préférence ou défaut) ? |

| Livraison | `outbound_notification` (+ `outbound_notification_attempt`) | pour chaque canal : créé / en file / accepté par le fournisseur / échec / non envoyé (et pourquoi) ? |

| Flux in-app | `notification_event` | l'utilisateur l'a-t-il vu ? |



`notification_dispatch_delivery` relie les deux premiers (N:N : un email groupé d'une opération par

lot sert plusieurs dispatchs).



### 26.2 Chemin d'une notification



```text

handler métier (ex. MissionLifecycleChangedMessageHandler)

   └─ MissionLifecycleNotificationFactory → NotificationIntent (destinataire, type, payload in-app, contenus email/push, épisode)

        └─ NotificationDispatcher::dispatch() | dispatchBatch()

              1. NotificationPreferenceResolver::resolve()        (seule autorité sur les canaux)

              2. NotificationDispatch (idempotent : type|destinataire|sujet|épisode)

              3. IN_APP → NotificationEvent + livraison SENT, ou SKIPPED(DISABLED_BY_PREFERENCE)

                 PUSH   → OutboundNotificationService::recordPushSend() (SENT/FAILED/SKIPPED + raison)

                 EMAIL  → livraison QUEUED + SendTemplatedEmailMessage + NOTIFICATION_CHANNEL_QUEUED (même transaction)

                          ou SKIPPED(DISABLED_BY_PREFERENCE | NO_EMAIL_ADDRESS | COVERED_BY_PUSH | NOT_APPLICABLE)

              4. NOTIFICATION_DISPATCHED (activity_event) — décision + issue de chaque canal

worker : SendTemplatedEmailMessageHandler → recordEmailAttempt(SENT) → NOTIFICATION_CHANNEL_SENT

         OutboundNotificationEmailFailureListener → FAILED (retries épuisés) → NOTIFICATION_CHANNEL_FAILED

```



Chaque canal est isolé (un échec n'empêche jamais les autres) ; un retry du même épisode ne crée

rien de nouveau. `SENT` = accepté par le relais SMTP ou le service push, jamais « reçu » ni « lu ».



### 26.3 Lire la trace



- Écran admin « Historique des notifications » (`/api/admin/outbound-notifications`) : une ligne par

  canal, y compris `IN_APP` et les `SKIPPED` avec leur raison, plus la `correlationId`.

- `activity_event` : `NOTIFICATION_DISPATCHED`, `NOTIFICATION_CHANNEL_QUEUED/SENT/FAILED`, reliés à

  l'événement de mission qui les a causés (même `correlationId`, causalité explicite).



## 27. Sollicitation du pool pour une mission OPEN (H3, D-129)



### 27.1 Une seule porte d'entrée



Toute mission réelle qui devient (ou est déclarée) disponible passe par

`App\Notification\OpenMissionPoolNotifier` — aucun handler ne possède plus sa propre diffusion

pool (garde-fou : `tests/Architecture/OpenMissionPoolSingleEntryTest`).



| Chemin métier | Déclencheur | Cause (`OpenEpisodeCause`) | Mode |

|---|---|---|---|

| Libération d'une instrumentiste (`POST /release`, action d'alerte sur mission ASSIGNED) | `MissionLifecycleChangedMessage(RELEASED)` | `RELEASED` (exclusion `REMOVED_BY_MANAGER` si un manager l'a retirée) | isolé |

| Absence de l'instrumentiste (D-062) | idem, `causedByAbsenceId` | `INSTRUMENTIST_ABSENCE` (l'absente est écartée par l'éligibilité, pas par exclusion) | isolé |

| Déploiement (missions cochées `openUncoveredIds`) | `PlanningDeployPdfsMessageHandler` | `DEPLOYED`, clé `deployment:{id}` | lot |

| Publication POOL (D-125) | `MissionPublishedMessage` | `PUBLISHED_TO_POOL` | isolé |

| Reprise de salle sans priorité (D-124, D-177) | `MissionLifecycleChangedMessage(ROOM_TAKEN_OVER)` | `ROOM_TAKEN_OVER` | isolé |
| Fin d'une priorité de reprise sans acceptation (D-177) | `MissionLifecycleChangedMessage(PRIORITY_ENDED)` | `ROOM_TAKEOVER_PRIORITY_ENDED` (exclusion `PRIORITY_DECLINED` de celle qui a refusé) | isolé |

| Lot du mode Modification | `PlanningModificationAppliedMessage` (après commit) | `PLANNING_MODIFICATION`, clé = `correlationId` du lot | lot |

| Restauration en OPEN après suppression d'absence (D-104) | `OpenMissionPoolMessage` | `RESTORED_AFTER_ABSENCE` | isolé |

| « Ouvrir au pool » sur une alerte, mission déjà OPEN | `OpenMissionPoolMessage` | `OPENED_FROM_ALERT` | isolé |



### 27.2 Pipeline



```text

OpenEpisode(missionId, episodeRef, cause, exclusions contextuelles, acteur)

  └─ OpenMissionPoolNotifier::notify() | notifyBatch()

       1. recharge les missions (une mission plus OPEN / déjà prise → personne n'est sollicité)

       2. MissionEligibilityService::findEligibleByMission()   missionId → éligibles (3 requêtes, D-036)

       3. retire les exclusions de l'épisode (jamais une règle d'éligibilité ; tracées)

       4. OPEN_POOL_EVALUATED (activity_event) : éligibles / exclues / sollicitées / aucun candidat

       5. NotificationIntent(OPEN_MISSION_AVAILABLE, épisode) par (personne, mission)

          → NotificationDispatcher : isolé = un email par personne ;

            lot = in-app par mission, UN email + UN push par personne listant SES missions

```



- **Épisode** : `open:{missionId}:{cause}:{instant de la transition}` (ou `:{clé de lot}`). Un retry

  Messenger rejoue le même épisode → rien de nouveau (idempotence du dispatcher et de la trace).

  Une nouvelle ouverture (OPEN → ASSIGNED → OPEN) est un nouvel épisode : les exclusions du

  précédent ne s'appliquent plus.

- **Canaux** : uniquement `NotificationPreferenceResolver` ; défauts `OPEN_MISSION_AVAILABLE`

  in-app, email et push activés.

- **Contenu** : date, horaires, période, site, chirurgien, type, lien vers les offres — jamais de

  patient ni de donnée financière. Template `emails/open_missions_available.html.twig`.



### 27.3 Mode Modification : atomique, notifications après commit



`PlanningModificationService::apply()` exécute tout le lot dans **une** transaction (mutations,

alertes de conflit, diff, trace `PLANNING_MODIFICATION_APPLIED`). Échec → rollback complet, trace

`FAILED` (`rolledBack`), EntityManager vidé, aucune notification. Succès → un

`PlanningModificationAppliedMessage` : récapitulatifs `PLANNING_CHANGE_SUMMARY` par personne

concernée (dispatcher), puis pool en lot pour les missions ouvertes par le lot.

Les messages émis par des services imbriqués pendant le lot partent dans le transport Doctrine

(même connexion) : ils sont annulés avec le lot.



### 27.4 Lire ce qui s'est passé



`OPEN_POOL_EVALUATED` (domaine MISSIONS, ancre `mission:{id}`) donne au manager, par mission et par

épisode : `eligibleCount`, `excludedCount` (+ qui et pourquoi, `wasEligible`), `notifiedCount`,

`noEligibleCandidates`, `mode`, `cause`. Les dispatchs qui suivent pointent vers cette évaluation ;

le détail par canal reste dans `notification_dispatch` / `outbound_notification` (§25).



## 28. Impact d'une absence : résolution unique N1 / N2 / N3 (H4, D-130)



### 28.1 Les trois niveaux



| Niveau | Source | Personne informée | Conséquence (appliquée par) |

|---|---|---|---|

| N1 — organisation habituelle | `SurgeonSchedulePost` (+ exceptions), aucune Mission sur le créneau | chirurgien absent → instrumentiste habituelle ; instrumentiste absente → chirurgien | occurrence neutralisée (`SurgeonAbsenceOccurrenceImpactService`) / à couvrir (`InstrumentistAbsenceOccurrenceImpactService`, audit seul) |

| N2 — prévu, non publié | Mission `DRAFT` | la personne de la Mission (jamais celle du template) | alerte cockpit (`AbsenceImpactService`) ; neutralisation / blocage au déploiement (D-090) |

| N3 — publié / opérationnel | Mission ≠ DRAFT | la personne de la Mission | annulation / libération (`AbsenceMissionReactionService`), pool via H3 ; SUBMITTED/VALIDATED/IN_PROGRESS : décision manager |



Pour une occurrence : **N3 > N2 > N1**.



### 28.2 Séquence



```text

AbsenceController / SelfAbsenceController

  └─ AbsenceImpactCoordinator::afterCreated | afterUpdated | delete

       1. AbsenceImpactResolver::resolve()  → list<AbsenceImpact>   (avant toute mutation)

          (+ resolveRange(ancienne plage) pour une modification : nouveaux / plus impactés)

       2. appliquer : AbsenceMissionReactionService (N3) → AbsenceImpactService (alertes)

                      → SurgeonAbsenceOccurrenceImpactService::neutralize (N1)

                      → InstrumentistAbsenceOccurrenceImpactService::record (N1)

                      → AbsenceImpactReconciliationService (modification : D-104)

       3. AbsenceImpactActivityRecorder : ABSENCE_IMPACT_EVALUATED + USER_PLANNING_IMPACTED

       4. AbsenceImpactNotificationMessage (N1/N2) → AbsenceImpactNotifier → NotificationDispatcher (BATCH)

          AbsenceMissionsReactedMessage (N3, émis par la réaction) → handler → NotificationDispatcher (BATCH)

          MissionLifecycleChangedMessage(RELEASED, causedByAbsenceId) → OpenMissionPoolNotifier (H3)

       5. AbsenceImpactSummaryService → ABSENCE_IMPACT_SUMMARY (managers, dispatcher)

          + communications D-114 (salle libérée, gestion du bloc, salles disponibles)

```



### 28.3 `mission_communication`



```text

NotificationIntent(communicates: MissionCommunicationSpec{source, role, missionIds})

  └─ NotificationDispatcher : notification_dispatch.communicates

       ├─ IN_APP SENT ou PUSH SENT  → MissionCommunicationService::activateFromDispatch()

       └─ EMAIL QUEUED → worker → OutboundNotificationService::recordEmailAttempt(success)

                                  → activateForDelivery() (tous les dispatchs servis par l'email)

MissionPostDeployService::claim()                 → activate(CLAIM)        (preuve = l'action elle-même)

MissionPostDeployService::release/cancel/assign/reassign → withdraw(RELEASED | CANCELLED | REASSIGNED)

```



Une activation n'a lieu que si la personne détient encore la mission ; une ligne active par

(mission, personne, rôle) ; rien n'est jamais supprimé.



## 29. Notifications métier utilisateur de classe A par le dispatcher (H5a, D-131)



Règle : toute notification métier utilisateur de classe A est un `NotificationIntent` remis à

`NotificationDispatcher` (les documents de facturation B et les communications D-114 restent

spécialisés ; les emails d'identité y passent en `MANDATORY` confidentiel).

Les services métier ne fabriquent que le contenu (`NotificationService::*Email()` →

`EmailContent`) ; le dispatcher décide des canaux, enregistre la décision et chaque livraison

avec un statut honnête.



```

Handler / service ──► NotificationIntent ──► NotificationDispatcher

   (qui, quoi, épisode,      │  emailPolicy: WHEN_ENABLED | FALLBACK_WHEN_PUSH_NOT_SENT | MANDATORY

    politique, contenu)      │  inApp (bool), emailAddress (adresse explicite), confidential

                             ▼

             NotificationPreferenceResolver (sauf email MANDATORY)

                             ▼

     notification_dispatch ─► outbound_notification (IN_APP / PUSH / EMAIL, recipient_address)

                             ▼                 └─ payload.attachments = DocumentReference[]

                SendTemplatedEmailMessage (documents par référence, storeRenderedBody)

                             ▼

     SendTemplatedEmailMessageHandler ─► DocumentStore::load() (sha256 vérifié) ─► Mailer

                             ▼

     recordEmailAttempt() : SENT (accepté par le relais) / FAILED après retries + activity_event

```



- **`MANDATORY`** : identité (invitation, changement d'email) et actions explicites d'un

  manager vers une personne (renvoi du planning, rappels d'absence) ; ces types sont exclus des

  préférences (`NotificationType::isConfigurable()`).

- **`confidential`** : corps rendu jamais recopié, lien jamais enregistré (jeton d'invitation).

- **`GeneratedDocument`** : PDF rendu une fois, stocké une fois, référencé partout ailleurs.

- Exceptions, et elles seules (test `EmailThroughDispatcherTest`) : documents financiers

  (facture firme, décompte — `SendBillingEmailMessage`) et communications D-114 (journal

  propre, adresses externes de gestion du bloc).



## 30. Couverture de l'historique global (H5b, D-132)



`activity_event` raconte ; il ne décide jamais. Trois mécanismes, et chaque entité Doctrine

relève d'exactement un d'entre eux (`tests/Architecture/ActivityCoverageTest.php`) :



```

1. Audit spécialisé existant ──► AuditEvent / UserAuditEvent ──► AuditEventMirrorListener ──► activity_event

   (missions, encodage, finance, tarifs, comptes)                  (sujet = mission / document / personne)



2. Entité gouvernée (aucun audit) ──► flush Doctrine

      onFlush : diff des champs suivis (avant → après), suppression décrite tant que chargeable

      postPersist / postUpdate / postRemove : GovernedEntityDescriber::describe()

         ──► ActivityJournal::record(record, connexion du flush)   (même transaction)



3. Écriture directe ──► ActivityJournal (absences, planning, dispatch H2, envois de documents)

```



- **Describers** (`src/Activity/Governed/Describer`) : un par entité, `trackedFields()` (libellés

  FR), champs rédigés (texte libre → « modifié »), phrase lisible, contexte whitelisté, sujet =

  objet métier recherché (offre, mission, personne), ancres de causalité.

- **Livraisons non-utilisateur** : `TransactionalEmailSender` — `OutboundNotification` (destinataire

  nullable + libellé), `SendTemplatedEmailMessage`, `NOTIFICATION_CHANNEL_*` causés par l'acte

  métier ; utilisé par `BillingDocumentMailer` et `AbsenceCommunicationDeliverySender`. Jamais de

  préférences, jamais d'in-app.



```

Facture : FIRM_INVOICE_CREATED_FROM_CALCULATION → FIRM_INVOICE_ISSUED → FIRM_INVOICE_SENT

            → NOTIFICATION_CHANNEL_QUEUED (← SENT) → NOTIFICATION_CHANNEL_SENT (← QUEUED)

            → FIRM_INVOICE_RESENT (même GeneratedDocument, même sha256) → QUEUED → SENT

D-114   : ABSENCE_CREATED → SURGEON_ABSENCE_COMMUNICATION_RECORDED (← absence)

            → NOTIFICATION_CHANNEL_QUEUED (← communication) → SENT ;

          surgeon_absence_communication_delivery.outbound_notification_id → outbound_notification

```



- **Documents figés** : `GeneratedDocument.retentionClass` (`IMMUTABLE_EVIDENCE` /

  `REGENERABLE`), `sourceKey` + `inputFingerprint` ; `DocumentStore::storeOnce()` réutilise le

  document de même identité ; `PlanningDocumentIdentity` pour les plannings. Aucune purge

  automatique.

- **Garde-fous** : `ActivityCoverageTest`, `NotificationChannelsThroughDispatcherTest`,

  `EmailThroughDispatcherTest`, `ActivityJournalIntegrationTest` (append-only).

## 31. Affectations d'instrumentistes (D-150)

`mission_assignment` enregistre chaque affectation d'un instrumentiste à une mission
**publiée** : source métier, `assignedAt` propre à l'affectation, puis fin (`endedAt`,
`endReason`, `endedBy`). Une mission DRAFT n'en a jamais : l'affectation commence à la
publication.

- **Seul écrivain** : `App\Service\MissionAssignmentService` (`assign`, `unassign`,
  `findCurrent`, `inLockedChange`, `openForDeployedVersion`), appelé explicitement par
  `MissionPostDeployService`, `MissionService::declareMission()`, `PlanningAlertActionService`
  et `PlanningDeploymentService`. Statuts, AuditEvents et messages restent chez ces appelants.
- **Unicité** : colonne générée `active_mission_key` + index UNIQUE → au plus une affectation
  ouverte par mission, garanti par MySQL.
- **Concurrence** : `inLockedChange()` = transaction + `SELECT … FOR UPDATE` comparant le
  statut et l'instrumentiste validés à l'état chargé ; écart → 409.
- **Garde-fou** : `tests/Architecture/MissionInstrumentistWriteArchitectureTest` (liste
  nominative des écritures directes autorisées : DRAFT ou autres entités).
- **Affectation courante** : `MissionAssignmentService::findCurrent($mission)`.
- **Invariant** (D-150 Décision 4) : affectation ouverte seulement pour DECLARED … VALIDATED,
  et pour `mission.instrumentist` ; un statut définitif ferme l'affectation
  (`endOnFinalStatus()`, refus d'une déclaration) sans retirer l'instrumentiste.

### 31.1 Refus d'affectation par le chirurgien (D-151)

- **Règle unique** : `App\Service\MissionAssignmentRefusalPolicy` (acceptation volontaire,
  `min(assignedAt + 24 h, début)`, jamais à moins de 12 h du début ni avec des données
  d'encodage / financières). Lue par `MissionPostDeployService::refuseAssignment()` sous verrou,
  `MissionActionsService` (`refuse_assignment` / `request_assignment_review`) et `MissionMapper`
  (`currentAssignment`).
- **Effet durable sur la mission** : `MissionAssignment.endReason = REFUSED_BY_SURGEON` →
  `EligibilityReason::REFUSED_FOR_MISSION` sur toutes les voies de `MissionEligibilityService`
  et dans `MissionService::list(eligibleToMe)`.
- **Notifications** : `RELEASED` + `origin = SURGEON_REFUSAL` ; formulation neutre côté
  instrumentiste (`MissionLifecycleNotificationFactory::isNeutralRemoval()`), origine réelle
  côté managers.

### 31.2 Incompatibilités chirurgien–instrumentiste (D-152)

- **Écrivain unique** : `App\Service\SurgeonInstrumentistIncompatibilityService` (création,
  levée, conflits, périmètre « bloquable »). Unicité de l'incompatibilité active garantie par
  MySQL (`active_pair_key`).
- **Application** : `MissionEligibilityService::exclusionReasons()` / `exclusionsByMission()`
  (une requête UNION avec le refus D-151) sur toutes les voies ; `isIncompatibleLocked()`
  (lecture `FOR SHARE`) dans les transactions d'affectation pour la sérialisation.
- **Conflits** : `PlanningAlert` `SURGEON_INCOMPATIBILITY` (non ignorable), fermée par
  `MissionAssignmentService::close()` ou par la levée.
- **Droits** : `SurgeonInstrumentistIncompatibilityVoter` ; l'instrumentiste n'a aucun accès.

### 31.3 Correction de l'encodage par le manager (D-153)

- **Politique unique** : `MissionEncodingCorrectionPolicy::managerCanEditEncoding()` /
  `managerCanEditHours()`, lues par `MissionVoter::EDIT_ENCODING`,
  `MissionExecutionVoter::UPDATE` et `MissionActionsService` (`edit_encoding`, `edit_hours`).
- **Écritures** : endpoints et services d'encodage existants, aucun nouveau chemin.
- **Historique** : `MissionEncodingHistoryService` lit `activity_event` (listener gouverné
  pour interventions / matériel, miroir d'audit pour les heures avec valeurs avant / après) ;
  `GET /api/missions/{id}/encoding/history`, `MissionVoter::VIEW_ENCODING_HISTORY`.
- **Finances** : `financialImpactNotice()` annonce un calcul actif à relancer ; aucun recalcul
  automatique, calcul `LOCKED` bloquant. La réouverture marque le calcul actif obsolète
  (`FinancialCalculation.encodingReopenedAt`) : refusé par `approve()` / `lock()`, exclu des
  lignes éligibles et des documents (`FirmInvoiceService`, `InstrumentistStatementService`),
  motif `CALCULATION_OBSOLETE` dans la worklist, jusqu'au recalcul explicite.

### 31.4 Encodage par le chirurgien (D-154)

- **Politique unique** : `SurgeonEncodingPolicy::canEditEncoding()`, lue par
  `MissionVoter::EDIT_ENCODING` et `MissionActionsService` (`edit_encoding`) ; heures et
  transitions inchangées (instrumentiste / manager).
- **Écran** : `SurgeonEncodingPage` réutilise `InterventionsSection` quand `edit_encoding`
  est servi ; lecture seule sinon.
- **Concurrence** : `MissionIntervention.version` / `MaterialLine.version` (`#[ORM\Version]`),
  `If-Match` contrôlé par `EncodingVersionGuard`, `EncodingConcurrencyException` (409 / 428),
  `OptimisticLockException` → 409 dans `ApiExceptionSubscriber`.
- **L6** : seule `hasEncodableActivity()` est à étendre (missions sans instrumentiste).

### 31.5 Activité réalisée sans instrumentiste (D-155)

- **Fait, pas statut** : `Mission.executedWithoutInstrumentistAt/By`, `hasEncodableActivity()`.
- **Règle unique** : `ExecutedWithoutInstrumentistPolicy` (déclarer, annuler, soumission par le
  chirurgien), lue par `MissionVoter`, `MissionActionsService` et, sous verrou,
  `MissionPostDeployService::declareExecutedWithoutInstrumentist()` /
  `cancelExecutedWithoutInstrumentistDeclaration()`.
- **Verrous levés dans ce mode seulement** : heures (`EncodingCompletenessService`), calcul
  (`assertEligible`), recalcul groupé, action « Calculer » du suivi.
- **Notifications** : renvoi / réouverture → chirurgien ; jamais d'auto-notification de soumission.

### 31.6 Encodage indépendant de la présence d'une instrumentiste (D-171)

- **Trois auteurs possibles d'un encodage** : l'instrumentiste affectée (parcours classique),
  le manager (D-153, toujours), le chirurgien de **sa** mission (D-154 avec instrumentiste,
  D-155 après déclaration de l'activité sans instrumentiste). Le chirurgien ne valide jamais,
  ne voit aucune donnée financière et n'a aucun droit général d'édition des missions.
- **Terminer et valider (manager)** : `MissionEncodingCorrectionPolicy::completeAndValidateBlockedReason()`
  lue par `MissionVoter::ENCODING_COMPLETE_AND_VALIDATE`, `MissionActionsService`
  (`complete_and_validate`) et `MissionEncodingWorkflowService::completeAndValidate()`
  (`complete()` puis `validate()`, contrôles faits avant toute écriture).
- **Explication d'un blocage** : `validationBlockedReason()` → `encodingValidationBlockedReason`
  (détail de mission, managers) ; le suivi affiche l'auteur de la soumission (`submittedBy`).
- **Instrumentiste affectée après coup** : une activité déclarée n'est plus OPEN, donc ni claim
  ni affectation ; le manager annule d'abord la déclaration (motif, contenu conservé), puis
  affecte. Le contenu est repris tel quel par l'instrumentiste ; le chirurgien garde la
  correction D-154 (version optimiste), jamais les heures ni la soumission.
- **Reprise manager** (instrumentiste affectée, encodage non soumis) :
  `MissionEncodingCorrectionPolicy::isTakeover()` ; confirmation explicite (`takeoverConfirmed`),
  empreinte `EncodingTakeoverService::revision()` comparée sous le verrou de la mission
  (`MissionAssignmentService::inLockedChange()`, 409 si l'encodage a changé), audit
  `MISSION_ENCODING_TAKEN_OVER`, notification `ENCODING_TAKEN_OVER` par
  `MissionLifecycleChangedMessageHandler` après la validation.
- **Heures indépendantes de la validation** : la validation manager (avec ou sans reprise) n'exige
  jamais les heures et n'en crée aucune. Le fait `Mission.encodingValidatedWithoutHoursAt` +
  `hoursPendingAfterValidation()` laissent les seules heures déclarables tant qu'elles manquent
  (`MissionExecutionVoter::UPDATE`, `edit_hours`, `remind_hours`, une seule règle) ; jamais de
  prestation horaire valorisée sans heures réelles.
- **Facturation firme indépendante des heures** : `FinancialCalculationService::evaluate()` ne
  bloque plus sur des heures absentes (`instrumentistHoursPending`) ; la prestation horaire arrive
  par recalcul, ou par un calcul complémentaire (`supplementOf`) quand une facture firme a verrouillé
  le calcul principal. `findActiveCalculation()` et les sélections « calcul actif » excluent les
  compléments ; relevés et statistiques lisent les lignes.
- **Sérialisation** : `MissionEncodingLock::run()` (verrou `FOR UPDATE` sur `mission` + relecture
  de l'état validé) entoure toutes les écritures d'encodage (contrôleurs interventions, matériel,
  demandes de catalogue ; `MissionExecutionService::updateActuals()`) et toutes les transitions de
  `MissionEncodingWorkflowService`.


## 32. Planning opérationnel unique et prestations regroupées multi-salles (D-156)

**Trois responsabilités, jamais fusionnées.** `Mission` = planning opérationnel (source de
vérité de tous les écrans : Missions, Planning V2, plannings personnels, fiches, tableaux
de bord) ; `SurgeonSchedulePost` = postes récurrents et génération ; `PlanningVersion` =
génération, publication, historique. Toute mutation de mission passe par le service
applicatif (D-056) et invalide côté client l'ensemble des vues opérationnelles
(`invalidateOperationalPlanning`, `frontend/src/app/features/missions/dispatch`). Les vues
manager se rafraîchissent au retour du focus et toutes les 60 s quand l'onglet est visible
(`liveQueryOptions.ts`) : pas de push temps réel.

**Prestation regroupée = regroupement dérivé, présence persistée.**

```
Mission A (07:45–13:00) ─┐                       ┌─ MissionExecution A  (presence_id → P, part 5h15)
Mission B (07:45–18:00) ─┴─ PrestationGrouping ──┤
     (dérivé, jamais persisté)                   └─ MissionExecution B  (presence_id → P, part 5h00)
                                                          │
                                                   WorkedPresence P (07:45–18:00, révision n)
```

- `backend/src/Service/Prestation/` :
  - `PrestationGrouping` : la règle, en fonctions pures (BLOC, instrumentiste, chirurgien,
    site, date locale, chevauchement strict, composantes connexes) ;
  - `PrestationGroupResolver` : groupes depuis la base, par lot ;
  - `PresenceAllocator` : ventilation EARLIEST_END_FIRST et répartition au centime ;
  - `WorkedPresenceService` : seul écrivain des présences et des parts imputées
    (transactions, verrous, audit) ;
  - `PrestationEncodingService` : vue, empreinte, soumission commune ;
  - `MissionEncodingDataGuard` : aucune mutation implicite d'une mission encodée ;
  - `MissionListAnnotator` : prestation et vrais conflits pour une page de missions.
- Durées : `MissionExecutionService::resolveDuration()` reste le point d'entrée unique
  (`PRESENCE_SHARE` pour une mission liée). La valorisation (`FinancialCalculationService`)
  valorise la présence une fois et la répartit ; la facturation firmes ne change pas.
- Conflits : la même règle (`PrestationGrouping::isMultiRoomSlot()` / `isMultiRoomPair()`)
  est appliquée dans l'éligibilité, le moteur central de conflits, l'aperçu Planning V2,
  la revalidation au déploiement et les alertes — jamais réécrite ailleurs, jamais côté client.
- Frontend : `frontend/src/app/features/prestations/` (panneau de prestation, saisie unique
  des heures, soumission commune, confirmation des réaffectations, carte manager) ; le
  planning instrumentiste réunit une prestation en une ligne à partir de la clé fournie par
  le serveur.

## 33. Éligibilité et sécurisation des affectations (D-196, Batch 01)

```
                      ┌──────────────────────────────────────────┐
 claim / assign /     │ transaction de l'écriture                │
 reassign / relay /   │  1. verrou de la ligne métier (mission)  │
 attribution directe /│  2. InstrumentistScheduleLock            │
 ajout / restauration │     SELECT id FROM user … FOR UPDATE     │
 / changement d'horaire│ 3. InstrumentistEngagementGuard         │
 / brouillons         │     evaluateForReassignment(lockedRead)  │
 (création, éditeur,  │       ├ affiliation (SiteMembership)     │
 générateur, alertes) │       ├ compte actif, absence            │
 / déploiement        │       ├ InstrumentistCommitmentReader    │
                      │       │   (FOR SHARE, tous sites)        │
                      │       └ exclusions D-151/D-152 (verrou)  │
                      │  4. écriture + audit + flush + commit    │
                      └──────────────────────────────────────────┘
```

- **Affiliation (B01-5)** — `MissionEligibilityService::hasSiteMembership()` (forme requête) et
  `Availability\SiteAffiliation::isAffiliated()` (forme mémoire, voter / `allowedActions`) : un
  instrumentiste ne travaille que sur les sites auxquels un manager l'a affilié, quel que soit
  `User.employmentType` (donnée administrative, lue par aucune règle). Jamais d'affiliation
  créée automatiquement. Non réappliquée à la correction d'une mission déjà terminée (B01-1).
- **Engagements (B01-4)** — `Availability\InstrumentistCommitmentReader` : une mission bloque
  l'intervalle de son instrumentiste ssi elle en a un et que son statut est dans
  `BLOCKING_MISSION_STATUSES` (DRAFT, OPEN, DECLARED, ASSIGNED, IN_PROGRESS,
  ENCODING_IN_PROGRESS, SUBMITTED, VALIDATED, CLOSED — tout sauf CANCELLED et REJECTED).
  Global par construction (filtré par personne, jamais par site, groupe ou version). Lu par
  l'éligibilité, les alertes de conflit (rôle instrumentiste), l'aperçu du générateur (index
  instrumentiste sans filtre de site) et l'annotation des listes. Point d'extension :
  `InstrumentistCommitmentSource` (tag `app.instrumentist_commitment_source`) — engagements
  non-Mission (futures préaffectations acceptées), une requête par source, aucune aujourd'hui.
- **Verrou (B01)** — `Availability\InstrumentistScheduleLock` dans la transaction de
  l'appelant, après le verrou de la ligne métier, par id croissant (lots : générateur, éditeur,
  déploiement verrouillent tous leurs instrumentistes d'emblée). Attente dépassée → 409. La
  relecture sous verrou utilise une lecture verrouillante (`FOR SHARE`) : elle voit les
  engagements validés même si la transaction avait déjà une vue de lecture plus ancienne.
- **Déclaration (B01-3)** — `declareMission()` enregistre toujours (sous verrou) ; ce qu'elle
  révèle (`declarationReview()`) est audité et montré au manager avant `approveDeclared()`,
  jamais bloquant.
- **Retrait d'affiliation / suspension (B01-2)** — `InstrumentistAuthorizationChangeReaction` :
  une `PlanningAlert` (`SITE_AFFILIATION_REMOVED` / `INSTRUMENTIST_INACTIVE`) par mission
  future engagée, notifiée aux managers opérationnels ; aucune mission modifiée.
- Gardes : `tests/Architecture/InstrumentistCommitmentArchitectureTest.php` (requêtes de
  chevauchement classées, aucune lecture d'`EmploymentType` dans les règles, écrivains sous
  verrou) ; concurrence sur deux vraies connexions :
  `tests/Integration/InstrumentistScheduleConcurrencyTest.php`.

### 33.1 Révision 1 (2026-12-08) — conflits bloquants partout

- **Conflits futurs** — `EligibilityEnforcementPolicy::PLANNING_MODIFICATION` bloque
  `SCHEDULE_CONFLICT` (révise D-091/D-052) : les deux politiques bloquent les mêmes motifs.
  La dérogation « double salle » (`MissionConflictWaiverService`) est close : jamais
  dérogeable, aucune dérogation appliquée, lignes conservées.
- **Lots** — `InstrumentistEngagementGuard::beginBatch()` / `recordBatchEngagement()` /
  `endBatch()` : la génération et l'éditeur de version voient les lignes du lot pas encore
  écrites ; deux lignes qui se chevauchent pour la même personne ne passent plus.
- **Tolérances (faits du changement, jamais une politique)** —
  `InstrumentistEngagementGuard::guardSlotChange()` pour `updateSchedule()` d'un engagement
  existant : `ADMINISTRATIVE_CORRECTION` (mission terminée avant et après) et
  `PRE_EXISTING_CONFLICT_NOT_AGGRAVATED` (mêmes missions chevauchées, chevauchement non
  élargi, même site et type). Tracées (`toleratedConflict` dans l'audit) et signalées
  (`PlanningConflictDetectionService::syncAlertsForMission()`). Une nouvelle affectation n'en a
  jamais. Mission imprévue déclarée : enregistrée, alerte de conflit synchronisée à la
  déclaration et à l'approbation.
- **Sélecteurs** — `serializeCandidate()` : `affiliated` + `pickerGroup` (`AVAILABLE`,
  `AFFILIATED_UNAVAILABLE`, `NOT_AFFILIATED`) ; le frontend regroupe
  (`candidatePickerGroups.ts`, `candidatePickerOptions.ts`, `NonAffiliatedToggle`), masque les
  non-affiliés par défaut, ne décide rien.
- **Ordre d'acquisition des verrous (déterministe)** :
  1. la ligne métier (mission, créneau libéré, version) ;
  2. les instrumentistes, **dans une seule requête, par id croissant**
     (`SELECT id FROM user WHERE id IN (…) ORDER BY id FOR UPDATE`) ;
  3. un lot (génération, éditeur, déploiement) prend tous ses instrumentistes d'emblée ; un
     parcours unitaire ne verrouille que la personne engagée ;
  4. lectures verrouillantes (`FOR SHARE`) des engagements et de l'incompatibilité ensuite.
  Deux lots croisés attendent l'un l'autre (test). Seule une transaction qui ajoute une
  personne en cours de route (boucle de réactions à une absence) peut croiser une transaction
  inverse : InnoDB annule alors l'une des deux, traduite en 409 (`DeadlockException`), sans
  écriture partielle.
- **Durées mesurées (MySQL local de test, 276 missions DRAFT, 14 instrumentistes)** : prise des
  14 verrous ≈ 4 ms ; relecture sous verrou ≈ 5–6 ms par ligne générée (≈ 1,5 s pour 276
  lignes) ; déploiement ≈ 6,3 s dont ≈ 3,6 s par passe de revalidation — la revalidation
  préexistante hors verrou plus la revalidation sous verrou ajoutée par D-196 ; les verrous
  sont donc tenus ≈ 3 s pendant un déploiement de cette taille, très en deçà de
  `innodb_lock_wait_timeout` (50 s).

### 33.2 Révision 2 (2026-12-09)

- **Actions par candidat** — `serializeCandidate()` renvoie `allowedActions` (`ASSIGN`,
  `ASSIGN_ADMINISTRATIVE_CORRECTION` pour un créneau terminé et une personne non affiliée, sinon
  rien) ; les sélecteurs n'activent un candidat que d'après ce champ. La correction
  administrative est tracée (`administrativeCorrection` dans l'audit de réaffectation).
- **Interblocages** — victime choisie par InnoDB : toute sa transaction est annulée.
  `App\Doctrine\Middleware\LostSavepointMiddleware` (middleware DBAL) absorbe le seul
  `ROLLBACK TO SAVEPOINT` en erreur 1305 qui masquait l'interblocage ; `ApiExceptionSubscriber`
  traduit `DeadlockException` / `LockWaitTimeoutException` en `409 CONCURRENT_MODIFICATION`.
  Les messages et notifications sont émis après validation : un lot annulé n'en émet aucun.
- **Interventions** — plusieurs interventions d'une même mission ne sont pas des engagements
  (seules les missions le sont, `InstrumentistCommitmentReader`).
- **Multi-salles D-156 (Révision 3)** — `App\Service\Prestation\MultiRoomExemption` est le
  seul arbitre : les critères (même instrumentiste, chirurgien, site, jour, BLOC) ne tolèrent
  un chevauchement que pour un groupe brouillon d'une même version (confirmation exigée au
  déploiement), un groupe confirmé (`planning_multi_room_confirmation` listant les deux
  missions pour cette personne) ou une prestation passée. Facturation / présences inchangées.
- **Piste de performance** — double revalidation au déploiement (hors verrou puis sous
  verrou) : la première est une candidate à la suppression, à décider sur mesures de production.


## 34. Postes libres récurrents (D-194, Batch 02)

- **`FreeSchedulePost`** est un créneau récurrent sans chirurgien. Il est indépendant de
  `SurgeonSchedulePost` et partage avec lui le moteur de récurrence (`RecurrenceExpander`) ainsi que la
  construction et la validation des règles (`RecurrenceRuleBuilder`).
- **Les occurrences sont des salles disponibles.** `FreeSchedulePostService` matérialise les dates sur
  13 semaines dans `released_operating_room_slot` (`source = FREE_POST`, `free_post_id`, unicité par poste et
  par date). La synchronisation est unique, verrouillée (le poste, puis ses dates) et non destructive : une
  date réservée n'est jamais touchée, et les dates passées non plus.
- **Le cycle des missions est inchangé.** Aucune mission avant réservation, et le générateur
  `PlanningGeneratorServiceV2` ne lit pas les postes libres. La réservation (Batch 03) passe par la reprise
  de salle existante (`ReleasedRoomSlotTakeoverService`, mission `OPEN` immédiate, D-4).
- **Réservation ferme (Batch 03, D-2).** `FreePostReservationService` porte les demandes d'annulation
  (`RoomReservationCancellationRequest`, une seule en attente par date) et les décisions du manager. Une
  annulation acceptée passe par l'annulation de mission existante (`MissionPostDeployService::cancel`). Les
  notifications passent par `MissionLifecycleChangedMessage` (`ROOM_CANCELLATION_REQUESTED` / `_DECIDED`).
- **Visibilité.** Les managers voient toutes les sources (« Origine » dans Salles disponibles). Les
  chirurgiens ne voient que `ReleasedOperatingRoomSlotRepository::SURGEON_VISIBLE_SOURCES` :
  `ABSENCE_RELEASE`, puis aussi `FREE_POST` à partir du Batch 03, sur leurs sites d'affiliation.
- **Retour arrière.** La release de repli `rollback/d194-compat` lit les données D-194 sans jamais servir une
  date `FREE_POST` (ADR D-194, « Retour arrière »).
- **Frontend.** Onglet Postes : deux accordéons exclusifs, « Chirurgiens » (inchangé) et « Postes libres »
  (liste, fiche, formulaire). Tout ce qui est affiché vient du serveur : dates, titre proposé, horaires par
  défaut, compteurs, impact et actions permises.

## Limitation des connexions (D-199)

`LoginThrottleSubscriber` (événements du firewall `login`) → `AuthThrottle` (règles, jeton d'appareil, journal) →
`AuthThrottleStore` (table `auth_throttle`, SQL atomique). Seuils et attentes : `ThrottleRule`. Les contrôleurs
refresh, Google et invitations n'appellent que `rejectedToken()`.

## Saisies d'encodage non confirmées (BL-142, phase A)

Les écritures d'encodage et d'heures portent la clé `encodingWriteKey` (`features/encoding/pendingWrites.ts`).
`PendingWritesNotice`, présent sur tous les écrans, affiche celles que le serveur n'a pas confirmées et demande
confirmation avant une fermeture ou une déconnexion. Elles attendent en mémoire : fermer l'application les perd
(phase B : file durable, non développée). Une soumission n'est jamais différée et attend la fin des envois. Toute
fin de session vide le cache : aucune saisie ne part sous le compte suivant.
