# Encodage hors connexion — architecture validée (BL-142, phase B)

**Statut : lots 1 à 4 développés le 2027-01-02, réglage désactivé, non déployés.** Décisions B-1 à B-5 validées par
l'utilisateur le 2027-01-01, selon les recommandations. Le lot 5 (ouverture sans réseau) est reporté (B-5).

## But

Une saisie faite sans réseau est gardée sur l'appareil, même si l'application se ferme, puis envoyée une seule
fois. L'écran distingue toujours « sur cet appareil » et « enregistré ».

## Parcours d'une saisie

1. La saisie reçoit un identifiant unique (UUID) et entre dans une file locale. L'écran l'affiche « en attente ».
2. Dès que le réseau répond, la file part dans l'ordre, mission par mission.
3. Le serveur enregistre la saisie **et** son identifiant dans la même transaction.
4. À la confirmation, l'élément quitte la file et l'écran affiche la donnée du serveur.

Si la réponse se perd, la saisie est renvoyée avec le même identifiant : le serveur rend la première réponse,
sans rien créer.

## Serveur

- En-tête `X-Operation-Id` sur les écritures d'encodage et d'heures : 4 créations, modifications, suppressions,
  heures. Il doit être ajouté aux en-têtes autorisés (CORS).
- Table additive `client_operation` : identifiant, utilisateur, mission, empreinte de la demande, réponse, date.
  Conservation : 30 jours.
- Même identifiant avec un contenu différent, ou un autre utilisateur : refus `409`.
- Sans en-tête, rien ne change : les anciennes versions ouvertes continuent de fonctionner.
- La version des heures est une empreinte de leur valeur ; celle des heures communes, leur `revision`.
- La soumission envoie la liste des identifiants de la mission. Le serveur refuse s'il lui en manque un.

## Appareil

- **IndexedDB**, une base par utilisateur. Chaque entrée porte la mission, l'action, la version connue et l'état.
- Un élément créé hors connexion a un identifiant provisoire, remplacé dans les saisies suivantes dès que le
  serveur donne le vrai.
- Créer puis supprimer sans réseau : les deux s'annulent. Plusieurs modifications du même champ : une seule part.
- Un seul onglet envoie à la fois (Web Locks).
- iPhone n'a pas de synchronisation en arrière-plan : l'envoi a lieu quand l'application est ouverte.

## Réponses du serveur

| Réponse | Effet |
|---|---|
| Pas de réponse, 5xx, 429 | nouvel essai, de plus en plus espacé |
| 401 | la file attend la reconnexion de la **même** personne |
| 409, modifié ailleurs | l'élément s'arrête ; l'écran montre les deux valeurs et demande laquelle garder |
| 403, 404, mission validée | conservé comme « refusé », lisible, supprimé seulement par la personne |
| 422 | à corriger par la personne |

## Protection des données

- La file contient les interventions, le matériel, les heures et les commentaires. Ni mot de passe, ni jeton.
- Elle est invisible pour un autre compte sur le même appareil.
- Pas de chiffrement local : la clé serait sur le même appareil et ne protégerait que peu. La protection vient du
  verrouillage du téléphone, d'un contenu réduit et d'une durée courte.

## Limites connues

- Sans réseau, les questions propres à une firme ne sont pas chargées : l'écran d'ajout le dit, et elles se complètent
  au retour du réseau.
- Les compteurs calculés par le serveur ne bougent qu'à son retour.
- Ouvrir l'application sans réseau n'est pas possible (B-5) : la file part à la prochaine ouverture avec réseau.
- Une soumission contrôle au plus 200 saisies.
- Effacer les données du navigateur efface la file ; aucun avertissement n'est alors possible.

## Décisions validées le 2027-01-01

| | Question | Options | Recommandation |
|---|---|---|---|
| B-1 | Durée de conservation d'une saisie non envoyée | 2 jours / 7 jours / 30 jours | **7 jours**, avec rappel à chaque ouverture ; suppression annoncée, jamais silencieuse |
| B-2 | Déconnexion avec des saisies en attente | a) interdire ; b) choisir entre rester et supprimer ; c) garder la file pour cette personne | **b**. Une session expirée, elle, garde la file |
| B-3 | Qui en bénéficie | instrumentistes / tous les rôles | **instrumentistes** d'abord ; chirurgiens et managers gardent la phase A |
| B-4 | Conflit entre deux appareils | la personne choisit / le dernier gagne | **la personne choisit** |
| B-5 | Ouvrir l'application sans réseau | maintenant / plus tard | **plus tard** : cela demande de garder l'application en cache, avec un risque d'ancienne version après un déploiement. Sans cela, la file est conservée et part à la prochaine ouverture avec réseau |

## Livraison

Derrière un réglage désactivé, une PR par lot :

1. Serveur : identifiant d'opération, version des heures, contrôle à la soumission.
2. File locale pour les modifications, suppressions et heures.
3. Créations et identifiants provisoires.
4. Conflits, session expirée, déconnexion, changement de compte.
5. Ouverture sans réseau, si B-5 le demande.

**Recette** : coupure avant, pendant et après l'envoi ; fermeture et réouverture ; réseau instable ; session
expirée ; deux appareils ; deux comptes sur un appareil ; file de 7 jours ; iPhone et Android réels.

**Repli** : désactiver le réglage. Les saisies déjà dans la file partent quand même ; la table reste sans effet.
