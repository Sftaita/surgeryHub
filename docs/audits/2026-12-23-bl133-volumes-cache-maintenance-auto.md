# BL-133 — Volumes orphelins, cache de build et maintenance automatisée (2026-12-23, suite)

Suite du rapport `2026-12-23-maintenance-stockage-vps.md`. Ce rapport couvre deux choses :

- les deux opérations autorisées le 2026-12-23 (§1 et §2) ;
- la politique de maintenance automatisée proposée par cette PR. **Elle n'est pas activée en
  production** (§3 à §5).

Le dépôt étant public, les autres applications ne sont citées qu'en agrégé, et aucune donnée
personnelle n'est reproduite.

## 1. Suppression des 5 volumes orphelins SurgicalHub (09:11:52–09:11:58 UTC)

Contrôles faits volume par volume juste avant la suppression, par script, avec refus au premier écart :

- monté par **aucun** conteneur, y compris arrêté (`docker ps -a --filter volume=`) ;
- cité par aucune ligne de crontab ni aucun script de `/home/deploy/scripts` ;
- étiquettes attendues : volume anonyme créé le 2026-10-10 pour les deux MySQL 8 jetables, projet
  compose `src` pour les trois autres ;
- taille mesurée par un montage **en lecture seule**, dans un conteneur sans réseau.

Le contenu n'a été ni exporté, ni copié, ni lu. Aucune copie de données personnelles n'a été
conservée.

| Volume | Origine | Taille |
|---|---|---|
| `8e9e7f6d4ee7…` | MySQL 8 jetable du 2026-10-10 (copie de données du 10/10) | 207 Mo |
| `d513034b5f27…` | MySQL 8 jetable du 2026-10-10 (base vide) | 237 Mo |
| `src_vendor_data` | compose de développement lancé dans `src/` le 2026-10-13 | 75 Mo |
| `src_composer_cache` | idem | 20 Mo |
| `src_redis_data` | idem (vide) | 4 Ko |

Résultats :

- 5 volumes supprimés, 540 Mo au total ; espace disque utilisé : 65,80 → 65,24 Go.
- Les 17 volumes sans conteneur restants appartiennent à une autre application et sont hors
  périmètre.
- Santé avant et après : 41/41 conteneurs, états, contrôles de santé et compteurs de redémarrage
  identiques ; mêmes codes HTTP sur les 13 URL publiques ; release en service `a9f84655`
  (php et worker) ; 0 erreur PHP et 0 réponse 5xx nginx sur 10 minutes.

## 2. Cache de build propre à SurgicalHub, y compris de moins de 30 jours (09:13:16–09:14:54 UTC)

**Attribution.** Le contrôle a porté sur les 96 entrées privées, c'est-à-dire non partagées et non
utilisées. Chaque entrée a été rattachée à une application d'après sa chaîne de parents et
d'enfants :

- 71 entrées, soit **3,04 Go**, n'appartiennent qu'à des chaînes des Dockerfiles SurgicalHub
  (`docker/php/Dockerfile.prod`, `docker/nginx/Dockerfile.prod`) et n'ont aucune chaîne d'une autre
  application ;
- 0 entrée relève d'une autre application ;
- 0 entrée est mixte ;
- 25 entrées, soit **0,38 Go**, ne sont pas attribuables (téléchargements génériques `composer:2`
  et `node:22-alpine`, sources locales sans nom). Elles sont **conservées**.

**Conditions vérifiées :**

- aucun build en cours ;
- les builds SurgicalHub sont lancés en `--no-cache` (D-163) : ce cache n'est jamais réutilisé.

**Suppression.** Les entrées ont été supprimées une par une, par identifiant, en commençant par les
feuilles (`docker builder prune --filter id=<id>`). Aucun élagage global n'a été fait.

| Mesure | Avant | Après |
|---|---|---|
| Cache de build (entrées / taille / récupérable) | 741 / 25,10 Go / 3,418 Go | 670 / 22,08 Go / 0,392 Go |
| Disque utilisé | 65,39 Go | 63,43 Go (**62 %**, 39,4 Go libres) |

Santé avant et après : identique (mêmes critères qu'au §1).

**Bilan de la journée :** 82 % → **62 %** ; 20,5 Go libérés au total.

**Conservés par décision du 2026-12-23 :**

- les replis `38b4469a` (D-178) et `be3e4f19` (D-177) ;
- la corrective `ae04c57a` ;
- `rollback-legacy` ;
- l'ensemble des sauvegardes de code et de configuration (`backups/code`, `deploy-backups/`).

## 3. Politique de maintenance automatisée (cette PR, non activée)

| Exigence | Mise en œuvre (`deploy/server/maintenance/`) |
|---|---|
| Releases conservées | la release active, la précédente (`previous_release` de la dernière sauvegarde de déploiement), les **4 dernières versions OFFICIELLES** du registre `var/release/releases.json`, la **liste protégée** `PROTECTED_RELEASES` (`ae04c57a`, `38b4469a`, `be3e4f19` par défaut), et toute release dont une image est utilisée par un conteneur (même arrêté) ou porte `:local`. Si le registre est illisible, aucune suppression n'est faite. |
| Nettoyage coordonné | une release candidate est retirée **en entier** : images `surgicalhub-php` et `surgicalhub-nginx` (`:<sha>` et `rollback-<préfixe>`), `releases/<sha>`, `incoming/surgicalhub-<sha>.tar.gz`. Si l'une de ses images est en service, la release entière est conservée. |
| Builder buildx dédié | `surgicalhub_maintenance.sh setup-builder` crée `surgicalhub` (pilote `docker-container`). `deploy/remote.sh` ne l'utilise **que** si `SURGICALHUB_BUILDER` est configuré ; sinon il garde le builder par défaut, comme aujourd'hui. Le cache isolé est élagué seul : `docker buildx prune --builder surgicalhub --filter until=720h`. Validé en local : l'image construite arrive bien dans le magasin d'images, le cache reste séparé, et `buildx rm` emporte son volume. |
| Aucun nettoyage global | aucune commande `system`, `image`, `volume`, `container`, `network` ni `builder prune`, et aucun `buildx prune` hors du builder dédié (testé). Seuls les dépôts `surgicalhub-*`, les chemins `releases/` et `incoming/` de SurgicalHub et le builder dédié sont concernés. |
| Rapport hebdomadaire, lecture seule | `report` le lundi : disque, releases conservées avec leur motif, candidates avec leur taille, cache du builder dédié, journaux Traefik, limites de journaux des conteneurs. Les rapports sont gardés 6 mois. |
| Nettoyage mensuel | `apply` le premier lundi du mois. Il est **refusé** dans quatre cas : pas de test de restauration D-164 réussi depuis moins de 35 jours, registre illisible, release active indéterminée, build en cours. Chaque élément est revérifié juste avant sa suppression. |
| Alerte à 80 % | `disk` chaque jour : journal système, plus `ALERT_CMD` (même canal que D-164). |
| Rotation Traefik | `logrotate-traefik` est une **proposition à installer par l'administrateur (root)** : quotidienne, 100 Mo au plus, 14 fichiers, compressée, `copytruncate` (sans signal ni redémarrage du proxy commun). `access.log` fait aujourd'hui 161 Mo. |
| Journaux des conteneurs SurgicalHub | `deploy/production/docker-compose.yml` : `json-file`, 5 × 20 Mo par conteneur (php, nginx, worker). Actuellement aucune limite. **Prise en compte au prochain déploiement approuvé** (recréation des conteneurs). |
| Ressources des autres applications | jamais lues pour décider, jamais modifiées ; protégées par construction (dépôts, chemins et builder nommés) et par les tests. |
| Dry-run et traçabilité | `report` par défaut ; chaque action (rapport, refus, suppression, élagage, création du builder) est écrite dans `journal.tsv` avec la date, le mode, l'objet et le détail. |

**Essai en lecture seule sur le serveur** (2026-12-23, rapport dans un dossier temporaire supprimé
ensuite) :

- release active `a9f84655`, précédente `aa18f356` ;
- registre lu : 31 entrées ;
- conservées :
  - `a9f84655` et `aa18f356` ;
  - les officielles `b075c029` et `0e5f22f7` ;
  - la liste protégée `ae04c57a`, `38b4469a` et `be3e4f19` ;
- **seule candidate** : `fb82cd47`, la 5ᵉ officielle, pour 316 Mo (images, `releases/`, `incoming/`).
  Elle ne serait retirée qu'au premier `apply`, une fois la phase 2 activée.

**Tests**, avec la CI `maintenance-bl133` :

- `deploy/server/maintenance/tests/maintenance.sh`, 25 contrôles avec un faux Docker :
  - ensemble conservé, nettoyage coordonné, release en service conservée entière ;
  - tags rollback et collision de préfixes ;
  - refus sans test de restauration, avec un test trop ancien ou avec un registre illisible ;
  - aucun nettoyage global ;
  - journal ;
  - alerte disque et builder.
- `deploy/tests/run.sh`, 87 contrôles D-163 : builder par défaut sans configuration,
  `--builder surgicalhub` si le builder est configuré, refus s'il est configuré mais absent.

## 4. Plan d'activation (chaque étape sur accord explicite)

1. Fusion de cette PR. Elle n'a aucun effet sur le serveur.
2. `deploy/server/maintenance/install.sh` (différences), puis `--apply-scripts` : le script va dans
   `/home/deploy/scripts/surgicalhub-maintenance/`. Aucune tâche cron, aucun builder.
3. `--apply-crontab` : **phase 1, en lecture seule** (rapport hebdomadaire et contrôle quotidien du
   disque). La crontab est copiée au préalable dans `backups/cron/` ; retour arrière = recharger
   cette copie.
4. Rotation Traefik : l'administrateur installe `logrotate-traefik` (`sudo`), puis lance un contrôle
   à blanc avec `logrotate -d`.
5. Builder dédié :
   - `setup-builder` ;
   - ligne `SURGICALHUB_BUILDER=surgicalhub` dans `~/.config/surgicalhub-maintenance.conf` ;
   - effet au déploiement suivant (approuvé), à vérifier dans son journal (`builder surgicalhub`).
   - Retour arrière : commenter la ligne.
6. Limites de journaux : effet au prochain déploiement approuvé, à vérifier ensuite par
   `docker inspect -f '{{.HostConfig.LogConfig}}'`.
7. **Phase 2**, sur accord, après au moins deux rapports hebdomadaires relus et une fois D-164 en
   service (un test de restauration réussi est exigé) : décommenter la ligne `apply` mensuelle.

## 5. Décisions attendues

1. Validation de la règle « 4 dernières officielles ». Elle rendrait `fb82cd47` candidate dès le
   premier `apply`. Sinon, l'ajouter à `PROTECTED_RELEASES`.
2. Installation de la rotation Traefik par un administrateur. Traefik est l'infrastructure commune ;
   seule la rotation de ses fichiers change.
3. Moment d'activation du builder dédié : avant ou après le prochain déploiement.
4. Le cache du builder **par défaut** (22,1 Go, dont 21,7 Go d'entrées partagées, essentiellement des autres
   applications) reste hors du périmètre SurgicalHub : à traiter avec les propriétaires de ces
   applications.
