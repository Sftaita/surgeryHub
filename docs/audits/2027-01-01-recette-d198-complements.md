# Recette D-198 — compléments demandés (2027-01-01)

Résultats détaillés : rapport de recette (artefact `rapport-de-recette` du workflow « Recette navigateur »). Ce document traite les points
à clarifier : préaffectation D-194, notifications push, défauts du backlog retrouvés, coupure de réseau pendant l'encodage.

## 1. Postes libres avec instrumentiste préaffectée (D-194)

**Réellement absente, à tous les niveaux.** Aucune entité, route ni écran : seule existe la prise `InstrumentistCommitmentSource`
(Batch 01), sur laquelle aucune source n'est branchée. Le besoin initial la demandait, « facultativement ».

**Pourquoi.** D-194 a été découpé en lots. Les Batches 02 (postes libres) et 03 (réservation) ont été validés et déployés le 2026-12-28. Les
Batches 04 et 05 attendaient un accord distinct (BL-074). La spécification interdit de livrer le 04 seul : sans les réactions aux absences et
aux affiliations du 05, une préaffectation acceptée survivrait à une absence.

**Reste à développer** (détail : `docs/planning-v2-free-posts-spec.md` §6.3, §7.2 à §7.6, §14)

| Lot | Contenu |
|---|---|
| 04 | Deux entités (proposition groupée, ligne par date) et leur migration ; envoi par le manager ; réponse date par date ; expiration et libération ; blocage de la disponibilité partout (`PREASSIGNMENT_CONFLICT`) ; conversion en affectation à la réservation |
| 05 | Notifications ; réactions aux absences, affiliations, suspensions et changements de poste ; planning instrumentiste et écran « Propositions » ; recette ; release de repli ; activation |
| 02b (indépendant) | Conversion d'un poste nominatif en poste libre |

**Décisions attendues avant de commencer**

| Réf. | Question | Recommandation de la spécification |
|---|---|---|
| D-3 | Délai de réponse ; libération d'une préaffectation sans réservation ; désistement | réponse sous 7 jours, au plus tard J-8 ; libération à J-7 ; désistement jusqu'à J-14, ensuite par le manager |
| D-11 | Le chirurgien peut-il refuser l'instrumentiste préaffectée ? | oui, avec la fenêtre de refus existante (D-151) |
| D-5, D-13 | Temps de déplacement entre sites ; annonce des postes libres | à trancher pour le Batch 05 |

Scénario G-05 : remplacé par les scénarios O-01 à O-15 (Batches 04 et 05 de D-194).

## 2. Tester les notifications push sur un appareil autorisé (L-125)

La réception dépend du service du navigateur (FCM, Mozilla, Apple) et d'un appareil réel : aucun navigateur piloté ne la prouve.
La méthode n'utilise ni la production ni une donnée réelle.

**Android ou Chrome de bureau, sur une pile de recette**

1. Générer une paire VAPID de test (jamais celle de production) et démarrer une pile avec `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`,
   `VAPID_SUBJECT` et `E2E_STACKS=1`.
2. Brancher le téléphone en USB (débogage activé), puis `adb reverse tcp:5200 tcp:5200`. Le téléphone ouvre `http://localhost:5200`, que Chrome
   accepte pour le push sans certificat.
3. Se connecter en `ines@surgicalhub.test` et activer les notifications.
4. Sur le PC, en `manon@surgicalhub.test`, attribuer une mission à Ines, puis traiter la file (`messenger:consume async --limit=10`).
5. Vérifier : la notification s'affiche, application fermée comprise ; la toucher ouvre la bonne mission ; en base, l'envoi porte
   `RECEIVED`, `DISPLAY_REQUESTED`, puis `OPENED`.
6. Refaire avec l'écran verrouillé, le réseau coupé puis rétabli, et après déconnexion : l'appareil ne doit alors plus rien recevoir.
7. Désinscrire l'appareil et supprimer la pile.

**iPhone.** Le push exige HTTPS et l'application ajoutée à l'écran d'accueil : il faut une adresse de recette publique en HTTPS, à décider.
À défaut, vérifier en production, en lecture seule, les accusés des envois normaux vers un iPhone volontaire, sans rien déclencher.

**Nécessaire** : un appareil désigné, son propriétaire d'accord, environ 20 minutes.

## 3. Défauts déjà au backlog, retrouvés par la recette

Tous antérieurs à D-198, aucun aggravé. Ils restent FAIL dans le rapport et suivis au backlog.

| Scénario | Backlog | Ce que voit la personne | Conséquence | Criticité | Correction proposée |
|---|---|---|---|---|---|
| L-112 | BL-130 | L'envoi d'un décompte par e-mail échoue toujours | L'instrumentiste ne reçoit pas son décompte ; le PDF reste téléchargeable | **Majeure** | Un filtre inexistant dans le modèle d'e-mail : correction courte, avec un test |
| K-22 | BL-005 | Les essais de mot de passe ne sont pas limités | Attaque par force brute possible | **Majeure** (sécurité) | Limite par compte à la connexion, puis sur les autres accès publics |
| K-28 | BL-115 | « Mot de passe oublié » annonce une fonction à venir | Il faut passer par un administrateur | Moyenne | Décision produit, puis parcours par e-mail |
| L-71 | BL-136 | Une offre incompatible avec son planning reste proposée | Refus seulement au clic, correct | Mineure | Décider si le serveur signale l'incompatibilité dans la liste |
| L-69 | BL-134 | Deux personnes prennent la même offre : la seconde lit « Accès refusé » et change de page | Une seule attribution, correcte ; message trompeur | Mineure | Afficher le motif du serveur |

## 4. Coupure de réseau pendant l'encodage (M-13, N-14, N-15 ; BL-142)

**Constat.** Chaque geste est enregistré aussitôt. Réseau coupé, l'application met le geste en attente **en mémoire** et grise les boutons, sans rien dire.

| Situation | Résultat |
|---|---|
| Le réseau revient, page restée ouverte | Le geste part tout seul, une seule fois |
| Page rechargée, fermée, ou application tuée par le téléphone avant le retour | Le geste est perdu, sans avertissement |
| Gestes déjà envoyés | Jamais perdus |

**Options**

1. **Prévenir** (recommandé d'abord) : bandeau « Hors connexion : vos dernières saisies ne sont pas encore enregistrées » et avertissement avant de
   quitter la page tant qu'un geste est en attente. Interface seule, aucune règle métier.
2. **Conserver** : garder les gestes en attente sur l'appareil et les renvoyer à la réouverture. Il faut d'abord rendre chaque création
   rejouable sans doublon côté serveur, et décider du sort d'un geste devenu impossible (mission validée entre-temps).
3. **Mode hors ligne complet** : BL-118, chantier distinct.

L'option 1 ne protège pas d'une application tuée par le téléphone ; l'option 2, si.
