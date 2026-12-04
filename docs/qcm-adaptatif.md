# QCM adaptatif — fonctionnement et calibration

Chaque activité utilise exclusivement les questions adaptatives de sa page et les blocs **QCM tiers** explicitement ajoutés. Aucun réservoir extérieur n’est parcouru automatiquement.

## Chargement et connexion

Les requêtes utilisent `?view=qcm-adaptive` dans le parcours et l’aperçu enseignant, et `?view=qcm-adaptive-external` pour un partage anonyme. Les anciennes adresses restent acceptées pour les clients déjà ouverts. Le changement évite un faux positif : la règle générique `/?view=ad` d’[EasyList](https://github.com/easylist/easylist/blob/master/easylist/easylist_general_block.txt) correspondait aussi à `?view=adaptive-qcm` et pouvait bloquer le chargement avec « Failed to fetch », même après « Réessayer ».

En cas de véritable coupure réseau, le message est traduit et **Réessayer** renvoie la même commande. Une tentative déjà commencée est reprise ; son chronomètre n’est pas remis à zéro. Les commandes du quiz ne déclenchent pas les tâches de maintenance ni l’envoi de courriels en arrière-plan. Après une mise à jour, recharger la page du contenu pour utiliser la nouvelle adresse.

## Préparer et voir les questions

Dans **Créer un questionnaire**, choisir **QCM adaptatif**, puis copier l’exemple dans un bloc Markdown. Prévoir au moins cinq questions distinctes et assez de temps pour les traiter.

```text
:::qcm_adap[Finance][Transitoires]
# Intitulé de la question
$ Explication facultative de la réponse attendue
[2][60][-][0][0]
[v] Proposition correcte
[x] Proposition incorrecte
:::
```

Les cinq champs sont : niveau initial enseignant (0–3), délai maximal en secondes, temps moyen observé, présentations en évaluation ou exercice contrôlé, réponses justes dans ces modes. Les trois derniers sont descriptifs : les saisir ou les importer ne remplace jamais les statistiques en base. `[2][60]` seul est incomplet. Les compteurs sont actualisés à l’ouverture de l’éditeur, y compris avec des retours à la ligne Windows (CRLF).

Le tableau **Niveaux et statistiques des questions**, directement dans l’éditeur, distingue :

- **Niveau initial** : repère fixé par l’enseignant, jamais remplacé automatiquement.
- **Difficulté estimée** : 100 moins le taux de réussite estimé ; un pourcentage élevé désigne une question plus difficile.
- **Réussite observée** et **réponses retenues** : observations admissibles pour la calibration.
- **Temps moyen**, présentations et réponses justes : informations descriptives.
- **Estimation initiale**, **Historique limité**, **Historique disponible** : respectivement aucune observation, moins de 20 observations, au moins 20. Le seuil de 20 est un repère de volume, pas une validation scientifique.

Le menu **QCM adaptatif : réservoir et réglages** rassemble ces informations, le niveau de départ du test et l’actualisation des références d’évaluation. Enregistrer ces réglages conserve le texte non enregistré dans l’éditeur.

### Explication facultative

Ajoutez une seule ligne `$ Votre explication` sous le titre, avant les choix. Elle peut précéder ou suivre les cinq paramètres. Elle est indépendante des propositions et ne compte pas comme une réponse. Le contenu est du texte simple, sans HTML ni mise en forme Markdown.

Dans le corrigé final sous le score, elle apparaît en *italique* uniquement pour une réponse incorrecte, incomplète ou absente, y compris un délai dépassé. Elle reste masquée pendant le test et pour les réponses entièrement correctes. Elle disparaît avec le corrigé temporaire ; aucune réponse individuelle supplémentaire n’est conservée.

Le même marqueur fonctionne dans les QCM classiques, stricts et en classe. Pour ces derniers, l’explication personnelle attend la révélation de la correction et n’apparaît pas sur la projection commune.

Toutes les propositions `[v]` doivent être choisies et aucune `[x]` ne doit l’être. `[-]` reste neutre. Il n’y a pas de crédit partiel ; plusieurs bonnes propositions entraînent des cases à cocher.

## Choisir le type d’étape et autoriser une reprise

Dans les réglages du parcours, le type d’étape détermine le traitement des réponses :

| Type | Résultat du QCM | Calibration des questions adaptatives |
| --- | --- | --- |
| Consultation simple / Autoévaluation | Résultat indicatif temporaire, nouvelle tentative après la fin | Non |
| Exercice contrôlé | Correction et note indicative à la fin ; aucun résultat individuel enregistré | Oui |
| Évaluation | Une tentative, résultat sur 10 si au moins cinq questions | Oui |

En **Consultation simple** et **Exercice contrôlé**, la fin affiche **Réponses justes : X / Y**, où Y compte les questions traitées (délai individuel dépassé inclus, interruption par la fin globale exclue), et une **note indicative sur 10** calculée par le même moteur qu’en évaluation. Le minimum de cinq questions prises en compte s’applique aussi : en dessous, le ratio reste visible mais aucune note n’est inventée. Le résultat et le corrigé vivent uniquement dans l’affichage final ; quitter ou recharger les efface. Ni la note, ni le ratio, ni le niveau individuel atteint ne sont enregistrés en base à la fin. Une trace de fin permet de gérer les reprises ; la réalisation de l’exercice contrôlé reste visible dans le parcours. Seul l’exercice contrôlé alimente les statistiques globales des questions. Les résultats des évaluations restent enregistrés normalement.

En quittant **Évaluation**, une alerte et une case de confirmation précèdent la suppression des notes, validations, commentaires d’évaluation, résultats QCM et brouillons de l’étape. Tout changement de type remet les tentatives à zéro ; revenir au type précédent ne restaure pas les résultats. Les statistiques acquises des questions restent conservées. Un simple changement de date, de pondération ou d’accès ne remet pas les tentatives à zéro.

Pour reprendre une activité qui s’est mal passée : **Apprenants → Progression → activité évaluée → Autoriser un nouvel essai**. Confirmer la suppression du résultat précédent. Les QCM classiques et adaptatifs de cette activité sont rouverts pour ce seul apprenant. Ses autres activités et les autres apprenants restent inchangés. La nouvelle tentative utilise la référence d’évaluation commune, sauf actualisation explicite de celle-ci. Une reprise ne fait pas contribuer deux fois la même personne à la calibration d’une même version de question.

Les anciens onglets sont refusés après une réinitialisation. Les identifiants de génération sont contrôlés côté serveur ; un double clic sur l’autorisation ne crée pas deux reprises. Les générations remplacées disparaissent immédiatement des bilans, puis sont nettoyées par la maintenance. Pour un QCM classique contrôlé, seule une trace de réalisation est stockée, sans note ; les statistiques de difficulté concernent le réservoir adaptatif.

## Partager un entraînement adaptatif sans compte

Dans **Partager ce contenu**, activez **Utilisation externe**, puis transmettez le même lien de partage. Son destinataire peut ouvrir l’activité et commencer sans inscription, même si la page sert ailleurs à une évaluation ou à un exercice contrôlé.

- Les questions restent celles de la page et de ses blocs QCM tiers explicites. Les sources tierces doivent autoriser **Contenu partagé** et **Utilisation externe** ; leurs droits sont revérifiés à chaque réponse.
- Le niveau de départ et les statistiques déjà présentes dans `adaptive.sqlite` servent à choisir les questions. Sans historique, les estimations initiales habituelles s’appliquent.
- La référence est lue sans écriture et figée pour cet essai. Aucune présentation, réussite, durée ou observation de calibration n’est ajoutée. Aucun résultat ne rejoint un parcours ou un bilan, même pour un visiteur connecté.
- La durée estimée du contenu fixe le temps total. Recharger ou rouvrir le lien dans le même navigateur reprend l’essai ; le chronomètre continue. Un nouvel entraînement est possible après la fin.
- Le score et le corrigé sont affichés à la fin, avec les mêmes règles (minimum de cinq questions, explications des erreurs). Le détail est effacé à la fin côté serveur ; le corrigé reste seulement dans la réponse affichée. Le score est temporairement disponible dans ce navigateur pendant une heure, sans historique nominatif.
- Arrêter le partage, retirer l’utilisation externe ou repasser la page en brouillon bloque la reprise et les réponses. Les anciens onglets ne contournent pas ces autorisations.

Les essais sont isolés dans la session du navigateur, sans compte ni adresse demandée. Au maximum trois activités simultanées sont retenues ; les états expirés sont écartés. À la fin, le réservoir et les réponses sont retirés de cette session. Le module ne crée ni ne migre une base adaptative depuis un accès anonyme ; une base existante doit être compatible avec la version installée.

## Démarrer sans historique

Les taux initiaux de réussite restent N0 = 80 %, N1 = 60 %, N2 = 40 %, N3 = 20 %. Ils constituent une estimation de départ, pas des observations fictives.

Les résultats prennent progressivement le relais. Sans effet de rapidité, le taux estimé est :

```text
(réponses correctes retenues + 10 × taux initial) / (réponses retenues + 10)
```

Le taux initial est exprimé entre 0 et 1. Une question initialement à 40 % passe à environ **45,5 %** après une réussite, au lieu de 100 %. Une réponse en attente ne fait pas baisser le taux.

Si toutes les questions ont le même niveau et aucune observation, leurs difficultés sont indifférenciées. Le tirage les départage au hasard ; le système ne peut pas inventer une différence fiable. Varier les niveaux initiaux et consacrer les premiers groupes à la calibration améliore le réservoir. Les statistiques ne transforment pas instantanément une banque novice en instrument de mesure validé.

## Quelles observations contribuent ?

Les évaluations et exercices contrôlés d’apprenants authentifiés contribuent à la calibration. Les entraînements, aperçus enseignants et séances anonymes en sont exclus.

Pour une version de question, seule la première observation admissible de chaque apprenant contribue, même si la question est utilisée dans plusieurs parcours. Les présentations et réponses descriptives continuent à être comptées ; le tableau distingue donc ces compteurs du nombre d’observations retenues.

Une observation doit être résolue et avoir bénéficié de la fenêtre complète de temps prévue. Un délai individuel complet dépassé compte comme un échec. Une question tronquée par la fin globale est exclue de la calibration. Les anciennes observations sont reprises avec ces mêmes critères lors de la migration, sans modifier leurs anciennes notes.

### Réponse correcte et rapide

Une réponse correcte peut recevoir un poids de **1,25** au lieu de 1 dans la calibration uniquement si :

- la référence contient déjà au moins cinq réponses chronométrées pour cette question ;
- le temps est au moins `max(3 secondes, 5 % du délai maximal)` ;
- il est au plus égal à la moitié du temps moyen de référence.

La référence de temps est figée pour l’évaluation. Une réponse presque instantanée, une réponse lente ou une erreur garde le poids normal. La lenteur n’ajoute aucune pénalité de difficulté. Le poids supplémentaire est enregistré, pas ajouté aux compteurs bruts. Le taux estimé utilise les réussites pondérées et la somme des poids, avec le même poids initial de 10.

**La rapidité ne donne aucun bonus direct à la note de l’apprenant.** Elle peut seulement faciliter légèrement la question pour les évaluations futures. Ces seuils prudents restent des paramètres de fonctionnement à confronter aux usages réels.

## Identité, modifications et partage

Les questions sont identifiées et versionnées en base. Le Markdown est l’interface de rédaction, pas le journal des réponses.

- Modifier l’énoncé, une proposition ou sa correction crée une nouvelle version statistique. Les compteurs de la nouvelle version repartent à zéro ; sa difficulté repart de l’estimation du niveau initial enseignant. Les résultats antérieurs ne sont pas recalculés.
- Modifier le **niveau de la question (premier `[]`)** ou le **temps maximal (deuxième `[]`)** conserve son identité, ses compteurs, ses observations et son temps moyen mesuré. Les nouvelles tentatives utilisent les valeurs corrigées, même avec une référence d’évaluation déjà figée ; les tentatives en cours gardent leurs réglages et délais d’origine. Le barème d’une évaluation engagée et les notes passées restent inchangés. Hors de cette référence figée, le niveau corrigé reste le repère initial utilisé dans l’estimation de difficulté, sans effacer les observations.
- Ajouter, modifier ou retirer l’explication `$` conserve l’identité, les observations, la difficulté et le barème. Les nouvelles tentatives reçoivent le texte à jour, même lorsque leur barème d’évaluation est figé ; une tentative en cours conserve sa copie.
- Modifier les compteurs descriptifs, le classement, le niveau initial ou l’ordre des propositions ne supprime pas les observations.
- Les espaces et retours à la ligne sont normalisés ; une simple ponctuation modifiée reste, par prudence, une modification de l’énoncé.
- Déplacer l’ordre des questions dans un même bloc ne change pas leur identité. Déplacer une question vers un autre bloc, recréer le bloc, copier ou importer une page crée de nouvelles identités. Il n’y a pas de fusion automatique d’historiques indépendants.

Une page réellement partagée ou un bloc **QCM tiers** reprend les identités et les observations de la source sur la même installation. Les évaluations des collègues contribuent donc à la même calibration, sans publier les résultats nominatifs de leurs apprenants dans le tableau des questions. Une **copie indépendante** repart avec ses propres observations.

Les QCM tiers acceptent uniquement les liens de partage de cette installation avec le mode **Contenu partagé**. Les liens externes à l’installation et le seul mode Copie indépendante ou Utilisation externe ne suffisent pas. Aucune référence récursive n’est suivie. Les droits sont revérifiés à chaque reprise et réponse ; leur retrait bloque la poursuite, sans effacer les données enregistrées.

## Références d’évaluation

Les questions, leurs taux estimés et leur temps moyen de référence sont figés au début d’une évaluation. Les apprenants suivants utilisent ce même barème. Les nouvelles observations continuent de s’accumuler, mais ne changent pas rétroactivement le test. Les corrections manuelles du niveau de question, du temps maximal et de l’explication s’appliquent aux nouveaux départs sans modifier ce barème.

**Actualiser pour les prochains participants** prépare une nouvelle référence à partir des observations actuelles. Cette commande est réservée à un enseignant autorisé sur le parcours et le contenu, avec protection CSRF, et refuse toute actualisation pendant une tentative non terminée dont le délai est encore ouvert. Elle ne donne pas de nouvel essai aux apprenants déjà évalués.

Une modification du contenu évalué, du niveau de départ du test ou de sa durée totale nécessite l’actualisation explicite d’une référence déjà engagée avant de nouveaux départs. Modifier seulement le niveau d’une question, son temps maximal ou son explication ne nécessite pas cette actualisation. Les tentatives en cours conservent leur copie des questions et de la correction. Réorganiser simplement les mêmes questions n’altère pas la référence du nouveau modèle.

Les anciennes évaluations gardent leur ancien barème, y compris pour les nouveaux participants tant que leur référence n’est pas actualisée. Les tentatives et notes existantes ne sont jamais recalculées par cette actualisation.

## Durée et reprise

La durée estimée du contenu fixe la durée totale. Le temps utilisable commence lorsque le serveur présente effectivement la première question, pour ne pas pénaliser une attente de verrou à l’ouverture. La question suivante doit disposer de son délai maximal complet : sinon l’activité se termine avec une explication, sans présenter une question pour une seule seconde.

Une question n’apparaît qu’une fois par tentative. L’activité s’arrête lorsque les questions sont épuisées, le temps total est écoulé ou qu’aucune question restante ne dispose de son temps maximal.

Recharger, ouvrir un autre onglet ou renvoyer un démarrage conserve la tentative. Les commandes sont idempotentes ; les échéances et corrections sont contrôlées côté serveur. Une évaluation reste limitée à une tentative. Un entraînement peut être refait seulement après la fin. Une erreur réseau donne une commande pour réessayer ; elle ne remet pas le temps à zéro.

Le démarrage HTTP et la première présentation sont enregistrés dans une seule transaction : en cas d’échec, les deux sont annulés ensemble. Une reprise avec une question encore ouverte ne demande pas de verrou d’écriture.

## Note lisible et minimum de cinq

Pour le nouveau calcul, **au moins cinq questions traitées sont nécessaires**. Sont prises en compte les réponses correctes, incorrectes et les délais individuels complets dépassés. Une interruption par la fin globale sans fenêtre complète n’entre pas dans ce minimum.

En dessous, le résultat indique **« Moins de 5 questions traitées : aucune note automatique. »** L’activité peut être terminée sans être notée ; les suivis et exports ne remplacent pas cette absence par zéro.

Toutes les réponses et difficultés rencontrées contribuent au calcul. Les ajustements deviennent progressivement plus prudents ; les anciens pas de 20, 10 et 5 points liés au chronomètre sont supprimés. La moyenne des deux dernières positions et le 10/10 après une seule question difficile réussie ne s’appliquent plus aux nouvelles références.

Les réponses connues sont comptées telles quelles. Le système estime les réussites sur les questions non posées, puis rapporte l’ensemble au réservoir complet. La note est bornée entre 0 et 10 et arrondie au dixième. Si toutes les questions ont été traitées, **6 bonnes réponses sur 8 donnent exactement 7,5 /10**. Une banque encore peu documentée est signalée. La note d’évaluation saisie par l’enseignant reste indépendante.

### Détail du modèle

Le modèle utilise une probabilité de type Rasch : `P(réussite) = 1 / (1 + exp(difficulté − aptitude))`. Un taux estimé `p` devient une difficulté `log((1−p)/p)`, bornée numériquement via des taux entre 1 et 99 %. L’estimation de l’aptitude utilise toutes les réponses avec un a priori normal de moyenne 0 et d’écart-type 1,5, sur une grille de −6 à 6 par pas de 0,1. Le niveau de départ choisit la première question, pas l’a priori de notation.

Les questions suivantes visent la difficulté la plus proche de l’aptitude estimée, parmi les questions disponibles et compatibles avec le temps restant. La note utilise la distribution estimée pour prédire les seules questions non traitées. Le modèle stabilise les cas tout juste / tout faux et permet des tests numériques reproductibles ; il ne prouve pas une validité psychométrique. Les taux restent dépendants des populations et conditions d’évaluation. Cinq réponses sont un minimum opérationnel, pas un certificat de précision.

## Aperçu enseignant

**Commencer le test** dans l’aperçu apprenant utilise le même moteur. **Recommencer le test** reste possible dans cette simulation uniquement. Les questions et paramètres sont conservés en session ; aucune tentative, observation de calibration ou note réelle n’est créée. Le tableau enseignant présente les observations actuelles ; une évaluation déjà figée utilise sa référence propre.

## Corrigé temporaire après le test

Sous le score, le corrigé montre chaque question présentée. Pour une réponse à choix multiples incomplète ou incorrecte, les bonnes propositions cochées apparaissent en **bleu**, les mauvaises cochées en **rouge** et les bonnes propositions oubliées en **orange**. Une réponse entièrement correcte reste en vert. Pour un choix unique, les couleurs restent inchangées : vert si juste ; rouge pour le choix erroné et orange pour la réponse attendue. Un choix neutre reste gris. Les libellés accompagnent les couleurs ; ce détail visuel ne change pas le score.

Le corrigé disparaît en quittant ou rechargeant la page. Le résultat reste consultable dans le suivi ; les questions et choix individuels ne constituent plus un historique consultable.

## Stockage, sauvegarde et désactivation

La base dédiée est **`storage/adaptive.sqlite`**, schéma 7. Elle se crée automatiquement au premier enregistrement des réglages ou accès apprenant ; l’aperçu seul peut fonctionner en mémoire. PHP doit pouvoir écrire dans `storage/`. Aucune base vide n’est à copier depuis dev.

La migration des schémas 1/2/3/4/5/6 conserve les identités anciennes et les résultats, construit les correspondances de versions et les observations admissibles. Une sauvegarde SQLite cohérente est créée avant la migration d’une base sur disque. Les mises à jour de l’application sauvegardent aussi la base adaptative lorsqu’elle existe. Garder ensemble les sauvegardes de la base LMS et de sa base adaptative.

Depuis le schéma 5, `question_sets` conserve une seule copie de chaque réservoir figé. Les tentatives et références d’évaluation pointent vers cette copie : le texte complet n’est plus dupliqué pour chaque apprenant. Les champs historiques `pool` restent vides en base ; le moteur restitue leur contenu à partir de `pool_id`. La migration préserve les notes, échéances et versions, puis compacte la base une fois. Les réponses d’une tentative encore en cours sont conservées jusqu’à sa fin. Elle active la récupération incrémentale de l’espace libre. Si un verrou empêche cette compaction, les données migrées restent utilisables et l’opération peut être reprise lors d’une maintenance.

La maintenance habituelle et la purge du superadmin suppriment les tentatives dont l’étape, le compte ou l’inscription a été **supprimé définitivement**. Les tentatives remplacées après changement de type ou autorisation individuelle d’un nouvel essai sont également purgées. Un archivage ne déclenche pas cette suppression. Les scores d’entraînement enregistrés avant ce changement ne sont pas purgés rétroactivement, mais ne sont plus exposés comme résultats d’évaluation. Les nouvelles tentatives hors évaluation ne conservent aucun résultat individuel. Seules les tentatives sans note d’entraînement ou d’exercice contrôlé peuvent être remplacées par la dernière tentative terminée ; une tentative en cours reste conservée. Les réponses correspondantes et les réservoirs sans référence sont libérés. Les totaux de calibration et les compteurs descriptifs par question survivent à la suppression d’une étape ou d’un compte, sans conserver les résultats individuels. La maintenance termine aussi jusqu’à 50 tentatives expirées par passage pour effacer leurs réponses temporaires, même si personne ne les rouvre. Le passage automatique traite au plus 500 tentatives par lot et n’attend pas un verrou d’écriture ; la purge manuelle traite l’ensemble. Aucun `VACUUM` complet ne s’exécute lors d’une consultation ordinaire : la maintenance récupère au plus 64 pages libres par passage.

Depuis le schéma 7, les réponses, choix et temps individuels restent en base **uniquement pendant la tentative** pour permettre sa reprise et calculer le score. Dans la même transaction que la fin, le moteur conserve la note, les compteurs du résultat et les indications de barème pour les évaluations, puis supprime les réponses et la trajectoire détaillée. Pour les nouvelles consultations simples et exercices contrôlés, ces résultats individuels sont transmis une seule fois à l’affichage final puis effacés, sans stockage en base. La migration efface aussi ces détails pour les tentatives déjà terminées, sans recalculer leurs notes. Les rapports utilisent les totaux sauvegardés, sans relire de réponses individuelles.

Le schéma 8 retire le temps maximal de l’identité statistique. La mise à niveau automatique sauvegarde d’abord `adaptive.sqlite`, puis recalcule seulement les clés de rapprochement : les identifiants historiques, compteurs, reçus de calibration, notes et tentatives restent intacts. Les versions anciennes d’un même énoncé et des mêmes choix, dans le même bloc source, qui diffèrent seulement par leur délai sont désormais lues ensemble. Les agrégats historiques sont conservés tels quels : les éventuelles contributions répétées avant cette mise à niveau ne peuvent pas être retranchées sans les anciens détails individuels. Pour les nouvelles réponses, un reçu sur l’une quelconque de ces versions empêche une seconde calibration du même apprenant. Une modification future du délai ne crée plus de ligne de question supplémentaire.

La calibration conserve des **totaux par version de question** (observations, réussites, poids et sommes des temps). Une empreinte SHA-256 binaire de la paire question/apprenant empêche les contributions répétées, sans enregistrer la paire en clair ni son résultat ou son temps. Cette empreinte est un mécanisme de déduplication, pas une garantie d’anonymisation contre des recoupements. Les 1 446 anciennes observations du snapshot du 26 novembre sont agrégées : les difficultés obtenues restent identiques.

Le corrigé est envoyé seulement dans la réponse HTTP qui termine la tentative et reste dans la page ouverte. Aucun corrigé n’est enregistré en session, `localStorage` ou `sessionStorage`. Quitter, recharger ou revenir par l’historique conserve le résultat sans restituer le corrigé. Si cette dernière réponse réseau est perdue, réessayer restitue le score ; le détail déjà effacé ne peut pas être récupéré. Même principe pour l’aperçu enseignant. Les sauvegardes antérieures à cette migration, y compris la sauvegarde de sécurité créée avant celle-ci, peuvent encore contenir l’ancien historique jusqu’à leur nettoyage habituel par le superadmin.

`APP_ADAPTIVE_QCM=0` désactive le module sans supprimer sa base. Conserver le parseur actuel, qui masque les réservoirs aux apprenants. Un retour à un ancien code ne doit pas être réalisé seul sur une base migrée : préférer la désactivation, ou une restauration cohérente des bases et du code, après sauvegarde des données plus récentes.

Le répertoire local `quiz-test` est un matériel d’audit, **pas une dépendance de l’application**. Il est ignoré par Git et n’appartient pas à la liste de fichiers publiée. Aucun déploiement n’est effectué par ces modifications.

## Vérifications

```sh
php dev/tests/adaptive_qcm.php                 # barèmes antérieurs et compatibilité
php dev/tests/adaptive_qcm_model.php           # nouveau calcul, minimum, vitesse, références
php dev/tests/adaptive_qcm_audit.php dev/quiz-test  # optionnel, copies des snapshots locaux
php dev/tests/adaptive_qcm_storage.php dev/quiz-test # migration, taille et purge sur copies
php dev/tests/adaptive_qcm_external.php        # accès anonyme, lecture seule, reprise et révocation
node dev/tests/adaptive_qcm_external_browser.mjs
php dev/tests/adaptive_qcm_retention.php       # corrigé temporaire, purge atomique, reprise
php dev/tests/adaptive_qcm_concurrency.php
node dev/tests/adaptive_qcm_browser.mjs
php dev/tests/qcm_explanations.php            # explications, confidentialité, identités et statistiques
php dev/tests/adaptive_qcm_metadata.php        # niveau/durée, migration, références et statistiques conservées
php dev/tests/adaptive_qcm_practice.php        # ratio/note indicatifs, absence de résultats persistants hors évaluation
php dev/tests/qcm_modes.php
```

Les tests ne s’exécutent pas sur la base active. Les snapshots fournis sont copiés dans un dossier temporaire et leurs empreintes originales vérifiées après lecture. Les tests techniques sont complétés par des contrôles sur les résultats observés ; une étude de calibration avec des groupes plus variés reste distincte de ces vérifications logicielles.
