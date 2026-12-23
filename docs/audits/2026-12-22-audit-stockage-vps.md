# Audit du stockage du VPS — 2026-12-22 (lecture seule)

Chantier **BL-133** (registre `OPS-STOCKAGE-VPS`). Audit fait le 2026-12-22 après le déploiement de
`v2026.12.22-prod`, **sans aucune écriture** : `df`, `du`, `ls`, `crontab -l`, `docker system df -v`,
`docker … ls / inspect / logs | wc -c`. Aucune suppression, aucun `prune`, aucun redémarrage, aucune
modification de configuration. Le compte `deploy` n'a pas de sudo sans mot de passe : `/var/lib/docker`
et une partie de `/var/log` ne sont mesurés qu'au travers de Docker et de `journalctl`.

Le VPS héberge **plusieurs applications** (SurgicalHub et d'autres projets Compose, plus les services
partagés : MySQL, Redis, Traefik, phpMyAdmin, Portainer). Ce document détaille SurgicalHub ; les autres
applications n'apparaissent qu'en agrégat. **Rien de ce qui leur appartient ne se supprime depuis ce
chantier sans l'accord de leur propriétaire.**

## 1. Vue d'ensemble

| Mesure | Valeur |
|---|---|
| Disque `/` | 96 Go, **78 Go utilisés (82 %)**, 18 Go libres (77 Go le matin, +1 Go par le build du jour) ; inodes 30 % |
| Images Docker | 311 images, 33 en service ; 65,5 Go ; **29,3 Go** exclusivement portés par des images inutilisées |
| Cache de build Docker | 790 entrées, 25,5 Go ; 22,2 Go partagés avec des images, **3,3 Go** libérables seuls ; 22 Go non utilisés depuis plus de 7 jours |
| Volumes Docker | 55 volumes, 7,2 Go ; **22 orphelins (4,7 Go)** |
| Conteneurs (couches écrites) | 41, 0,23 Go |
| Fichiers hors Docker | ~7,5 Go (`/opt` 2,6 Go, `/home` 2,1 Go, `/usr` 2,0 Go, `/var` lisible 0,8 Go) |

**Docker représente ~90 % de l'espace occupé.** Les fichiers de l'application et les sauvegardes sont
secondaires.

## 2. Détail par catégorie

### 2.1 Images Docker

| Famille | Images | En service | Exclusif inutilisé |
|---|---|---|---|
| SurgicalHub, images de release `:<SHA>` (33 SHA) | 66 | 2 (`a9f8465`) | 13,4 Go |
| SurgicalHub, `rollback-<sha court>` (avant D-163, 2026-10) | 26 | 0 | 5,0 Go |
| SurgicalHub, `rollback-legacy` (`20aa821`, bascule D-163) | 2 | 0 | 0,4 Go |
| Autres applications (images applicatives) | ~190 | 26 | ~9,5 Go |
| Images de base / outils sans conteneur (`node`, `httpd`, `acme.sh`, anciennes `traefik`, `alpine`) | 6 | 0 | ~0,9 Go |

Aucune image orpheline (`dangling`). Un `rollback <SHA>` exige **à la fois** `releases/<SHA>/` et les
images `:<SHA>` (`deploy/remote.sh`) : supprimer une image retire la possibilité de revenir à cette
version sans la reconstruire. Conserver, en plus de la version active, les releases `aa18f356`,
`b075c029`, `0e5f22f7`, `fb82cd47` et la release corrective `ae04c57a` (D-192) libérerait **≥ 11,5 Go**
(somme des parts exclusives ; l'espace réel est supérieur car des couches communes à plusieurs images
supprimées sont aussi libérées). `alpine` est utilisée chaque nuit par `backup_uploads.sh` : **à garder**.

### 2.2 Cache de build

25,5 Go, dont 22,2 Go partagés avec des images : ils ne se libèrent qu'avec les images. 3,3 Go
libérables seuls. Après suppression des anciennes images, un nettoyage du cache non utilisé depuis
plus de 30 jours libérerait l'essentiel des ~21,5 Go concernés. Risque : prochain build plus long
(couches de base PHP recompilées, ~5 min de plus), aucun risque fonctionnel.

### 2.3 Volumes

- 33 volumes en service (bases de données, uploads, clés JWT, journaux, `surgicalhub_var`,
  `surgicalhub_uploads`) : **à ne jamais toucher**.
- **22 orphelins, 4,7 Go** : 19 volumes anonymes de 0,17 à 0,26 Go créés entre le 2026-10-05 et le
  2026-11-08 (profil d'un répertoire de données MariaDB/MySQL initialisé : conteneurs jetables de test ou
  de restauration lancés sans `--rm`), et 3 volumes nommés du projet Compose `src` (ancien chemin de
  build SurgicalHub avant D-163 : `src_vendor_data`, `src_composer_cache`, `src_redis_data`, 0,1 Go).
  Origine non prouvée tant que le contenu n'est pas lu (montage en lecture seule dans un conteneur
  jetable, à autoriser).

### 2.4 Versions applicatives SurgicalHub (`/opt/stack/apps/surgicalhub`, 1,2 Go)

| Élément | Taille | Constat |
|---|---|---|
| `releases/` | 841 Mo | 34 releases (~25 Mo chacune) depuis le 2026-10-23, aucune rotation |
| `incoming/` | 238 Mo | 34 archives `surgicalhub-<SHA>.tar.gz` déjà extraites |
| `src/` | 55 Mo | Arbre d'avant D-163, conservé pour `rollback legacy` (« retiré après plusieurs déploiements réussis, sur décision explicite ») |
| `deploy-backups/` | 43 Mo | 32 sauvegardes d'activation (compose, `.env`, volume `surgicalhub_var`), dont 19 Mo pour la première |

### 2.5 Sauvegardes (`/home/deploy/backups`, 1,8 Go)

| Élément | Taille | Rétention constatée |
|---|---|---|
| `mysql/` | 115 Mo, 47 fichiers | `rotate_backups.sh` : `*.sql.gz` de plus de 30 jours supprimés chaque nuit (04:00), dumps manuels compris ; miroir Drive par `rclone sync` (suppressions propagées) ; `archive_mysql_weekly.sh` copie chaque dimanche, sans jamais supprimer, les dumps manuels et le premier dump de chaque mois (dernier passage OK le 2026-12-20). Les deux `surgicalhub_20260911_*.sql` non compressés échappent à la rotation |
| `uploads/` | 325 Mo, 62 fichiers | quotidien (SurgicalHub + une autre application), 30 jours, même rotation et même miroir |
| `code/` | **1 022 Mo, 118 fichiers** | **aucune rotation** depuis 2026-06 : 67 `src_pre_deploy_*.tar.gz` (procédure d'avant D-163, ~17-19 Mo chacun), sauvegardes `pre_<sha>` récentes, copies de `.env` (sensibles), archives d'une autre application |
| Autres sous-dossiers d'autres applications | ~300 Mo | Rétentions propres à chaque application (de « aucune suppression » à 7/4/6) |
| Archives ponctuelles de juin 2026 (`src_before_planning_v2_*`, `surgicalhub_src_before_*`) | 25 Mo | Aucune rotation |

Le nouveau dispositif de sauvegarde (D-164 : dumps chiffrés, rétention GFS, copie distante) **n'est
toujours pas installé** (opérations en attente du registre `D-164`).

### 2.6 Journaux et fichiers temporaires

| Élément | Taille | Constat |
|---|---|---|
| Traefik `access.log` | **166 Mo** | Un seul fichier depuis 2026-06, propriétaire root, **jamais tourné** (+~0,8 Mo/jour) |
| `/var/log` | 350 Mo | `journal` 250 Mo (42,7 Mo visibles par `journalctl` pour ce compte) ; logrotate système actif (`*.1`) |
| Journaux des conteneurs | < 60 Mo au total | Pilote `json-file` **sans limite** pour 38 conteneurs sur 41 (seuls 3 en ont une) ; pas de `/etc/docker/daemon.json` |
| `/home/deploy/logs` (tâches cron) | 12 Mo | Aucune rotation (`missions-start-due.log` 8,4 Mo) |
| `/home/deploy/backups/backup.log` | 0,7 Mo | Chaque ligne écrite deux fois (`tee -a` + redirection cron) |
| `/tmp`, `/var/tmp` | 13 Mo | Négligeable |
| Dossiers de déploiement manuels dans `/home/deploy` (`mvdeploy-*`, `release-v*`, `recette-*`…) | ~0,2 Go | Hors SurgicalHub, à confirmer par leurs propriétaires |

## 3. Plan de nettoyage proposé (non exécuté)

| # | Catégorie | Occupé | Récupérable | Risque | Rétention recommandée |
|---|---|---|---|---|---|
| 1 | Images SurgicalHub `:<SHA>` anciennes | 13,4 Go exclusifs | **≥ 11,5 Go** | Rollback vers une version supprimée impossible sans rebuild | Active + 4 précédentes + releases correctives `*-compat` encore référencées |
| 2 | Images `rollback-<sha>` (avant D-163) | 5,0 Go | **5,0 Go** | Nul : plus aucune procédure ne les utilise depuis D-163 | Aucune |
| 3 | Images `rollback-legacy` + `src/` + volumes `src_*` | 0,4 Go + 55 Mo + 0,1 Go | ~0,6 Go | Perte de `rollback legacy` (retour avant D-163, 2 mois de retard de schéma : inutilisable en pratique) | Supprimer sur décision explicite (prévu par `production.md`) |
| 4 | Cache de build > 30 jours | 25,5 Go | 3,3 Go seuls, **~20 Go après 1-2** | Build suivant plus long | `builder prune --filter until=720h` mensuel |
| 5 | Volumes anonymes orphelins | 4,7 Go | **4,7 Go** | Faible, mais contenu à lire d'abord (lecture seule) | Conteneurs jetables toujours en `--rm` |
| 6 | `releases/` + `incoming/` SurgicalHub | 1,08 Go | ~0,9 Go | Même règle que 1 (une release sans images ne sert plus) | Mêmes SHA que 1 ; archive `incoming` supprimée après activation réussie |
| 7 | `backups/code` | 1 022 Mo | ~0,9 Go | Faible : `src_pre_deploy` remplacés par `releases/` + `deploy-backups/` ; garder les `.env` récents | 90 jours, dernier `pre_<sha>` toujours conservé ; copies de `.env` : 3 dernières |
| 8 | Dumps manuels / anciens hors rotation | ~30 Mo | ~30 Mo | Nul si archivés sur le Drive (vérifier `archive-mysql`) | Rotation actuelle 30 j + archive mensuelle immuable |
| 9 | Traefik `access.log` | 166 Mo | ~150 Mo | Perte de l'historique d'accès (diagnostics d'incident) | logrotate hebdomadaire, 8 semaines, compressé (nécessite root) |
| 10 | Limite des journaux des conteneurs | < 60 Mo | — (prévention) | Nécessite la recréation des conteneurs (redémarrage) | `max-size 10m`, `max-file 5` (comme le projet qui l'applique déjà) |
| 11 | Images des autres applications | ~9,5 Go | à décider | **Hors périmètre** : uniquement avec l'accord de chaque propriétaire | Même principe : active + N précédentes |

**Gain estimé pour SurgicalHub seul (1 à 7) : jusqu'à ~40 Go** (estimation : la part du cache de build réellement libérée ne se mesure qu'après les points 1 à 3), soit un disque ramené vers 40-50 %. Les points 1 à
3 libèrent les couches qui rendent ensuite le point 4 efficace.

## 4. Ordre d'exécution proposé (chaque étape sur accord explicite)

1. Lecture du contenu des 22 volumes orphelins (montage `:ro` dans un conteneur jetable `--rm`), puis
   décision volume par volume.
2. Images `rollback-<sha>` (point 2), par `docker image rm` nominatif, jamais `docker image prune -a`
   (qui supprimerait aussi les images inutilisées des autres applications).
3. Anciennes releases SurgicalHub (points 1 et 6) : liste exacte des SHA conservés validée avant.
4. Cache de build (point 4) avec filtre d'ancienneté, après les points 2 et 3.
5. `backups/code` (point 7) après vérification de la copie distante.
6. Traefik et limites de journaux (points 9 et 10) : changement de configuration, hors heures, avec
   redémarrage planifié.
7. Mise en service de D-164 (rétention GFS des sauvegardes), chantier distinct déjà ouvert.
