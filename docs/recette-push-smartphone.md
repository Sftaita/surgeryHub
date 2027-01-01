# Recette des notifications push sur votre smartphone

Durée : environ 20 minutes par téléphone. **Aucun autre utilisateur ne reçoit quoi que ce soit** : les envois
visent uniquement votre compte.

**Pourquoi en production ?** iOS et Android n'acceptent le push que sur un site HTTPS public. Aucune donnée
fictive n'est créée : un envoi laisse seulement une ligne technique dans le journal `push_delivery`.

## 1. Préparer

- Votre compte habituel, sur `https://surgicalhub.be`. Aucun compte de test.
- Téléphone : mode « Ne pas déranger » et économie d'énergie coupés.
- **Android** : Chrome. L'installation est facultative.
- **iPhone** : iOS 16.4 ou plus. L'installation est **obligatoire** : Safari → Partager → « Sur l'écran d'accueil »,
  puis ouvrir SurgicalHub depuis cette icône.

## 2. Activer

1. Connectez-vous et ouvrez **Mon profil**.
2. Dans la partie Notifications, touchez **Activer**, puis acceptez la demande du téléphone.
3. Attendu : « Notifications activées sur cet appareil. »

Si vous voyez « Notifications bloquées par le navigateur » : sur iPhone, Réglages → Notifications → SurgicalHub ;
sur Android, icône à gauche de l'adresse → Notifications.

## 3. Tester

Dites « prêt » avant chaque essai, avec votre téléphone dans l'état indiqué. L'envoi part alors vers votre seul
compte, avec le titre « Test SurgicalHub » et le numéro de l'essai.

| Essai | État du téléphone | Attendu |
|---|---|---|
| 1 | Application ouverte à l'écran | notification du téléphone et message dans l'application |
| 2 | Application en arrière-plan | notification ; la toucher ouvre SurgicalHub |
| 3 | Application fermée (balayée) | notification ; la toucher ouvre SurgicalHub |
| 4 | Écran verrouillé depuis 5 minutes | notification sur l'écran verrouillé |
| 5 | Mode avion, envoi, puis réseau rétabli | notification au retour du réseau |
| 6 | Après **Désactiver** dans Mon profil | **rien** |
| 7 | Après déconnexion, notifications réactivées avant | **rien** |

Sur Android, « Forcer l'arrêt » dans les réglages bloque tout push jusqu'à la réouverture. C'est normal.

## 4. Ce que vous notez

Pour chaque essai : reçue ou non, délai approximatif, écran ouvert au toucher, et une capture. Ajoutez le modèle
du téléphone et sa version.

## 5. Ce qui est relevé côté serveur

Pour chaque essai, dans `push_delivery` : accepté par Apple ou Google, reçu par le téléphone, affichage demandé,
ouvert. « Affichage demandé » ne prouve pas que le téléphone l'a montré : votre capture fait foi.

| Serveur | Vous | Conclusion |
|---|---|---|
| reçu | vue | réussi |
| reçu | pas vue | réglage du téléphone (son, concentration, économie d'énergie) |
| accepté, pas reçu | pas vue | transport ou abonnement : à analyser |
| refusé | pas vue | abonnement invalide : bouton « Réparer », puis refaire |

## 6. Événements réels

Les mêmes envois servent aux événements du métier : mission proposée ou modifiée, salle disponible, absence,
rappel d'encodage. Ils ne sont **pas** déclenchés pendant cette recette, car ils toucheraient d'autres personnes.
Leur contenu est vérifié sur la pile de test. À la prochaine notification réelle que vous recevrez, notez l'heure :
elle sera rapprochée du journal.

## Envoi (côté serveur)

L’envoi se fait à la demande, par le service habituel
(`WebPushServiceInterface::sendToUser`), pour l'identifiant de votre compte seulement, après votre « prêt ».
