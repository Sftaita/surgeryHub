# Incident P0 — `surgicalhub.be` inaccessible (CDN Hostinger activé sur le domaine)

| | |
|---|---|
| Gravité | P0 — frontend inaccessible pour tous les utilisateurs |
| Début | **2026-12-10 19:43:35 UTC** (activation du CDN Hostinger, horodatage communiqué par Hostinger) |
| Détection | 2026-12-12 ~08:05 UTC (signalement de l'utilisateur) |
| Correction | 2026-12-12 08:31 UTC (zone DNS corrigée dans hPanel) |
| Rétablissement vérifié | 2026-12-12 ~08:40 UTC |
| Durée d'indisponibilité | ≈ 36 h 50 (19:43 → 08:31, plus la propagation, TTL 300 s) |
| Version active | `v2026.12.08-prod` — `b075c029` (inchangée pendant tout l'incident) |
| Perte de données | Aucune |

## Résumé

Le CDN de Hostinger a été activé sur le domaine `surgicalhub.be` le 10/12 à 19:43:35 UTC.
L'apex et `www` (CNAME vers `www.surgicalhub.be.cdn.hstgr.net`) ont alors résolu vers des
adresses du CDN / de l'hébergement mutualisé Hostinger (`217.65.15x.x`, `2a02:4780:…`),
qui servaient une « Page par défaut » en HTTP et échouaient la négociation TLS en HTTPS.
`api.surgicalhub.be` pointait toujours vers le VPS (`187.124.55.15`).

Le VPS, Traefik, les conteneurs SurgicalHub, MySQL et le worker sont restés sains pendant
tout l'incident : le trafic n'arrivait simplement plus jusqu'à eux.

Le redémarrage du poste de développement du 12/12 au matin n'a **aucun lien** avec l'incident ;
il a seulement coïncidé avec sa détection.

## Chronologie (UTC)

| Heure | Événement |
|---|---|
| 2026-12-10 18:25:49 | Dernier chargement réel du frontend observé dans les journaux nginx du VPS |
| 2026-12-10 19:43:35 | Activation du CDN Hostinger sur `surgicalhub.be` (source : support Hostinger) |
| 2026-12-10 → 12-12 | Plus aucun chargement du frontend sur le VPS ; l'API ne reçoit qu'~6 requêtes/h (sondes) |
| 2026-12-12 ~08:05 | Signalement ; diagnostic : VPS up 55 j, 0 réponse 5xx, apex résolu hors VPS (SOA `2026121003`) |
| 2026-12-12 08:31 | Zone corrigée dans hPanel (A @, CNAME www, CDN désactivé, ALIAS/AAAA supprimés) |
| 2026-12-12 08:35–08:45 | Vérification complète (ci-dessous) |

## Cause racine

Activation du CDN Hostinger sur le domaine. Elle a remplacé l'enregistrement A de l'apex par
un ALIAS / des AAAA vers le CDN et fait pointer `www` vers `*.cdn.hstgr.net`. Ce CDN ne
dispose pas du certificat du domaine et ne relaie pas vers le VPS.

Aucune session d'automatisation (agent) n'a écrit dans la zone DNS : les journaux de
session ne contiennent que des lectures DNS.

### Facteur aggravant : détection tardive

Rien ne surveillait le frontend depuis l'extérieur. Les sondes existantes visent l'API, qui
est restée fonctionnelle. L'indisponibilité a donc duré ~37 h sans alerte.

## Diagnostic (lecture seule)

- VPS : uptime 55 jours, charge 0,3, 4,8 Go de RAM disponibles, 23 Go de disque libres,
  aucun OOM. Le swap est plein (1,9/2 Go) : point d'attention sans lien avec l'incident.
- Conteneurs : traefik, mysql (healthy), redis, surgicalhub-nginx/php (up 4 jours),
  surgicalhub-worker (recyclé chaque heure par `--time-limit`, messages traités).
- `current` → `releases/b075c029…`, aucun verrou de déploiement, aucun déploiement ni
  aucune migration en cours ; 101 migrations, 0 en attente.
- Sauvegardes MySQL quotidiennes présentes (11/12 et 12/12 à 03:00).
- Frontend servi correctement par le VPS (`curl --resolve surgicalhub.be:443:187.124.55.15` → 200).

## Correction appliquée (par l'utilisateur, dans hPanel)

- `A @ → 187.124.55.15`, TTL 300
- `CNAME www → surgicalhub.be`, TTL 300
- `A api → 187.124.55.15`, TTL 300
- CDN désactivé ; ALIAS et AAAA conflictuels supprimés ; enregistrements de messagerie préservés

Aucune intervention sur le VPS, aucun déploiement, aucune migration, aucune donnée modifiée.

## Validation (2026-12-12, 08:35–08:45 UTC)

**DNS faisant autorité** (`hermes` / `artemis.dns-parking.com`, 5 interrogations chacun) :
apex `A 187.124.55.15`, aucun AAAA, `www CNAME surgicalhub.be`, `api A 187.124.55.15` sur
**toutes** les réponses. Le **numéro de série SOA varie selon le nœud anycast**
(`2026121003` ou `2026121206`, sur les deux serveurs) : c'est la désynchronisation signalée
par Hostinger. Le contenu servi est néanmoins identique et correct partout.

**Résolveurs publics** :

| Résolveur | Apex | `www` | `api` |
|---|---|---|---|
| Google 8.8.8.8 | 187.124.55.15 | **cache obsolète** : CNAME `www.surgicalhub.be.cdn.hstgr.net`, TTL restant ~1 h 14 à 08:40 | 187.124.55.15 |
| Cloudflare 1.1.1.1 | 187.124.55.15 | CNAME `surgicalhub.be` (AAAA CDN encore en cache à 08:40) | 187.124.55.15 |
| Quad9 9.9.9.9 | 187.124.55.15 | CNAME `surgicalhub.be` | 187.124.55.15 |

**HTTPS** : `https://surgicalhub.be/` et `/planning` → 200 (bundle `index-BfLbwKBY.js`,
identique à celui de `b075c029`) ; `https://www.surgicalhub.be/` → 200 ; `http://` → 301
vers `https://`. Certificats Let's Encrypt valides : `surgicalhub.be` + `www` jusqu'au
2027-01-13 07:20 UTC, `api.surgicalhub.be` jusqu'au 2027-01-13 07:20 UTC.

**API et application** : `/healthz` → `{"ok":true}` ; `/api/me` sans jeton → 401. Avec un
jeton console de 5 minutes pour le manager existant #7 (aucun compte créé, requêtes GET
uniquement, jeton détruit) : `/api/me`, `/api/planning/versions`,
`/api/planning/surgeon-posts`, `/api/planning/alerts` et `/api/missions?from=…&to=…` → 200
en 0,10–0,31 s.

**Base de données** : `CHECK TABLE` sur les 78 tables → 78 `OK` ; 41 utilisateurs,
389 missions, dernière modification de mission le 2026-12-11 08:15 ; file Messenger vide.
Aucune réponse 5xx depuis la correction.

## Impact

- Frontend inaccessible pour tous les utilisateurs pendant ~37 h (encodages, consultation
  du planning, actions manager).
- Les notifications et e-mails (worker) ont continué d'être envoyés. Certains liens
  pointaient vers le frontend, et étaient donc inaccessibles pendant l'incident.
- Aucune perte ni corruption de données.

## Points résiduels (résolus pendant la validation)

1. Désynchronisation du numéro de série SOA entre nœuds Hostinger (contenu toujours correct) :
   les serials `2026121003` et `2026121206` ont été observés tous deux sur `hermes` et
   `artemis.dns-parking.com` lors des premiers contrôles. Au contrôle de **08:37 UTC**,
   les 6 interrogations renvoyaient toutes `2026121206` : la zone est resynchronisée.
2. Cache Google : un nœud servait encore `www` → CDN lors des premiers contrôles. À 08:37 UTC,
   8.8.8.8 renvoyait `www CNAME surgicalhub.be`. Un nœud isolé peut garder l'ancienne réponse
   jusqu'à l'expiration de son TTL, au plus tard ~09:55 UTC.

## Mesures préventives

- Supervision externe indépendante du VPS : frontend, API, DNS / IP attendue, certificats,
  détection d'une réactivation du CDN (issue GitHub dédiée).
- Configuration DNS officielle documentée dans `docs/production.md` § « DNS officiel ».
- Côté hPanel : laisser le CDN désactivé ; ne jamais « connecter » le domaine à un
  hébergement ou à un site Hostinger ; activer le verrouillage du domaine.
