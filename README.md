# liike — CMS adapté aux parcours pédagogiques

Liike est un CMS pédagogique volontairement simple : PHP 8.2, SQLite et HTML/JS. La présentation repose sur Bootstrap 5.3 et Bootstrap Icons, servis localement, complétés par un thème CSS léger. Le moteur mPDF installé sous `./vendor/` ou `../vendor/` produit les documents PDF sans Chromium. Ce dossier de dépendances PHP est exclu par défaut des instances et publications préparées, puis conservé lors des mises à jour Git.

## Documentation

- [Vue d’ensemble de la documentation](docs/README.md)
- [Guide utilisateur](docs/guide-utilisateur.md)
- [Modèle fonctionnel et règles métier](docs/modele-fonctionnel.md)
- [Architecture technique et base SQLite](docs/architecture.md)
- [Installation, exploitation et emails](docs/exploitation.md)
- [Discussions privées et notifications PWA](docs/discussions.md)
- [Limites connues et prochaines étapes](docs/limitations-roadmap.md)

La documentation décrit les sources de développement. Avec le nouvel outil, la mise à jour via **Maintenance de l’application** télécharge et vérifie la publication complète, puis remplace seulement les fichiers nouveaux ou différents. Les sauvegardes de code contiennent les anciennes versions des fichiers remplacés ou supprimés et un journal des changements ; les bibliothèques inchangées ne sont pas dupliquées. Ce gain nécessite l’installation du code de maintenance correspondant ; une publication de documentation seule ne l’active pas. Les détails de déploiement et de restauration figurent dans le [guide d’exploitation](docs/exploitation.md#mettre-à-jour-depuis-la-superadministration).

## Accès de démonstration

Enseignante superadmin :

```text
Identifiant : nora
Mot de passe : Elan-Nora-2026!
```

Apprenants, sans mot de passe : `LIROS`, `SADIA` ou `NOMAR`.

Les codes apprenants sont calculés à partir des deux premières lettres du prénom et des trois premiers caractères non blancs du nom. Par exemple, Maya **DA COSTA** reçoit `MADAC`.

Pour retrouver la démo initiale :

```bash
python3 scripts/apr.py --profile demo
```

Lancé sans option, le script présente un menu interactif donnant accès à toutes les opérations :

```bash
python3 scripts/apr.py
```

Pour une base vierge contenant uniquement le superadmin :

```bash
python3 scripts/apr.py --profile blank
```

Pour préparer un dossier d’instance locale autonome, destiné à être copié directement dans une racine Web telle que `/lms/edu/` :

```bash
python3 scripts/apr.py --profile blank --instance /tmp/liike-instance
```

Le script prépare uniquement le dossier local. Il n’effectue aucun transfert FTP.
Le dossier racine `vendor/` n’est pas copié par défaut. Il peut être installé manuellement à la racine de l’instance ou dans son répertoire parent. Pour l’embarquer exceptionnellement, ajouter `--include-vendor`.

## Dépendances et répertoires `vendor`

Deux emplacements portant le nom `vendor` ont des rôles différents :

| Emplacement | Contenu | Publication Git |
|---|---|---|
| `./vendor/` ou `../vendor/` | dépendances PHP Composer, notamment mPDF | exclu par défaut |
| `assets/vendor/` dans une instance, `public/assets/vendor/` en développement | Bootstrap et Bootstrap Icons servis au navigateur | toujours inclus |

Pour installer mPDF à la racine de l’application :

```bash
composer install --no-dev --prefer-dist
```

Le dossier Composer complet peut aussi être placé dans le parent immédiat de l’application. Par exemple, une application installée sous `/lms/edu/` accepte `/lms/edu/vendor/` ou `/lms/vendor/`. Aucun répertoire nommé `/server` ou `/serveur` n’est requis, créé ou recherché. Le partage par le parent dépend uniquement des droits d’accès accordés à PHP par l’hébergement.

## Préparer une publication Git

`apr.py` peut aussi produire un dépôt de diffusion directement exploitable par une instance Web. Le dépôt distant par défaut est `git@github.com:antoinemelo/webeLi-lms.git` et la branche est `main` :

```bash
python3 scripts/apr.py \
  --git-release ../git-release
```

Cette commande crée le dépôt local, configure `origin`, génère `VERSION` et `RELEASE.json`, puis crée un commit. Elle ne contacte pas GitHub. Après contrôle du contenu, le push doit être demandé explicitement :

```bash
python3 scripts/apr.py \
  --git-release ../git-release \
  --force \
  --git-push
```

`storage/apr.sqlite`, les fichiers propres à une installation sous `uploads/` et le dossier racine `vendor/` sont ignorés et ne sont jamais ajoutés au dépôt par défaut. Seule l’option explicite `--include-vendor` autorise son inclusion. Une publication ultérieure conserve l’historique Git et s’arrête si le dépôt local contient des modifications non validées.

## Ce qui est couvert

- bibliothèque de pages indépendantes, prêtes ou en brouillon ;
- lien unique de partage des contenus avec modes modifiables : contenu commun, copie indépendante et lecture externe avec QCM collectif anonyme par QR code ;
- recherche de pages par texte, statut, tags et objectifs ;
- import/export JSON des pages, parcours et apprenants ;
- six blocs : texte Markdown avec aperçu, image avec description alternative et légende, document téléchargeable, vidéo/audio, intégration externe (iframe) et travail à rendre ;
- champs adaptés au type : import ou adresse pour les images et documents, hauteur réglable pour les intégrations, lecture native des fichiers audio/vidéo ;
- QCM intégrés au Markdown, avec choix simple ou multiple, réponses mélangées, sauvegarde et reprise des brouillons, score agrégé et remise unique lorsque l’étape est une évaluation ;
- modes QCM strict et collectif, avec aide Markdown, réponses neutres `[-]`, projection et votes synchronisés ;
- aperçu apprenant non destructif d’un parcours et de ses pages pour l’équipe enseignante, masquant les étapes invisibles et signalant les accès restreints en gris clair ;
- catégories par tags ;
- connexion enseignante protégée et codes personnels apprenants ;
- inscription publique des apprenants et enseignants, avec suffixe numérique en cas d’identifiant déjà utilisé ;
- profil enseignant modifiable : prénom, NOM, identifiant et mot de passe ;
- annuaire avec prénom, nom, courriel, groupe classe et téléphone facultatif ;
- inscription autonome à un cours par code ou lien d’invitation, avec validation du compte pour les nouveaux apprenants ;
- inscription unitaire ou groupée des apprenants à un ou plusieurs cours ;
- ordre, consigne, échéance et type exclusif par étape : évaluation, autoévaluation, événement ou consultation simple ;
- événements datés avec horaires suisses ou journées entières, lieu, téléchargement .ics et ajout à Google Calendar ;
- retrait de pages, archivage et duplication de parcours avec échéances conservées ou remises à zéro ;
- superadministration globale des utilisateurs, pages et parcours ;
- exports PDF et DOCX du tableau d’un parcours avec ses regroupements, ainsi que PDF, Markdown, DOCX et LaTeX du détail de chaque étape ;
- objectifs et compétences définis au niveau du cours, puis liés aux étapes ;
- auto-positionnement apprenant 0–3 et confirmation enseignante 0–3 ;
- vues de progression par étape, compétence et objectif ;
- export CSV ou PDF récapitulatif ou détaillé de la progression, pour tous les apprenants actifs du parcours ou une sélection ;
- historique enseignant des pages consultées, du temps actif et de la dernière visite, avec rétention d’un mois ;
- rewards configurables par cours, attribués à la confirmation et score cumulatif ;
- boîte de notifications alimentée lors d’une mise à jour annoncée volontairement ou d’une validation ;
- courriels/annonces ciblés avec modèles personnels et récapitulatif enseignant ;
- suivi administratif collectif et exports complets PDF/Markdown par apprenant ;
- discussions privées par parcours entre apprenants et enseignants ou entre enseignants autorisés, gestion et exports, notifications push et reconnexion PWA de 90 jours ;
- interface responsive, mobile-first et PWA installable (Bootstrap local, manifest, cache des assets, navigation basse et safe areas).

Une page reste neutre et réutilisable. Les objectifs et compétences sont liés à son **étape dans un cours**, car la même ressource peut servir des intentions différentes selon le cours.

## Visibilité des regroupements

Dans la vue enseignante d’un parcours, le bouton **œil** de chaque regroupement permet de le masquer ou de l’afficher pour les apprenants. Un regroupement masqué reste visible et modifiable par les enseignants, avec un œil barré. Le nombre d’étapes figure directement à côté du titre du regroupement. Le chevron sert toujours uniquement à replier le groupe dans votre propre vue.

Le masquage concerne toutes ses étapes et le contenu de leurs pages. Elles disparaissent du parcours apprenant et de sa navigation précédent/suivant ; les anciens liens vers les étapes, leurs PDF et leurs événements sont refusés. Les nouvelles remises, sauvegardes de QCM et participations aux QCM collectifs sont également bloquées tant que le regroupement est masqué. Les enseignants conservent l’accès à la préparation et aux résultats.

Cette commande ne modifie jamais la visibilité individuelle des étapes, les restrictions nominatives, le suivi des objectifs, les brouillons, les tentatives ou les notes. Les résultats continuent à contribuer aux moyennes et aux acquis selon leurs règles habituelles. Lors du réaffichage, une étape déjà invisible reste invisible et une étape restreinte conserve ses destinataires. Les copies et exports/imports du parcours conservent ce réglage. Les regroupements actuels sont sur un seul niveau.

## Modes des QCM Markdown

Les trois modes utilisent le même contenu :

```markdown
:::qcm
# Question
[v] Réponse juste
[x] Réponse fausse
[-] Réponse neutre
:::
```

- `:::qcm` conserve le fonctionnement classique : mélange des propositions, brouillons, notation et remise unique en évaluation.
- `:::qcm_strict` ouvre une interface modale occupant la fenêtre après « Commencer le QCM ». La navigation du cours reste inaccessible jusqu’à la remise. La sauvegarde et la notation restent celles du QCM individuel. Le plein écran est demandé après le clic, avec repli dans la fenêtre s’il n’est pas disponible ; le navigateur et le système restent libres de quitter le plein écran ou l’application. Le clavier reste utilisable.
- `:::qcm_classe` ouvre une séance formative pour les apprenants autorisés de l’étape. Dans **Parcours → aperçu de l’étape → Piloter le QCM en classe**, l’enseignant crée une séance, ouvre chaque question, ferme les réponses, affiche leur répartition, révèle éventuellement la correction, puis avance. **Ouvrir la projection** fournit une vue séparée sans commandes de pilotage. Les apprenants ouvrent la même étape et choisissent **Rejoindre la séance** ; aucun compte invité ou QR code n’est nécessaire.

Le mode classe conserve l’ordre des propositions identique sur les trois écrans. Une réponse peut être modifiée tant que la question est ouverte. Après fermeture, la répartition devient visible ; pour les choix multiples, le total des sélections peut dépasser le nombre d’apprenants. Le compteur porte sur les apprenants actuellement autorisés, et non sur les seuls appareils connectés. La synchronisation interroge le serveur toutes les 1,5 seconde ; après une coupure, les commandes sont désactivées jusqu’à la reconnexion et l’écran reprend la question courante. Les votes collectifs sont distincts des notes individuelles : ils ne modifient ni les moyennes ni les remises attendues d’une évaluation.

`[v]` désigne une réponse obligatoire, `[x]` une réponse à ne pas choisir et `[-]` une réponse neutre facultative. Une question est réussie lorsque toutes les réponses `[v]` sont sélectionnées et aucune réponse `[x]` ne l’est. Une seule `[v]` produit des boutons radio ; plusieurs produisent des cases à cocher. L’aide **Créer un questionnaire** permet de choisir un mode et de copier un exemple.

La migration 29 ajoute `qcm_class_sessions` et `qcm_class_votes` sans modifier les résultats ni les brouillons existants. Les séances sont rattachées à une étape, un bloc et une version de son questionnaire. Modifier le questionnaire impose de revenir à l’étape et de démarrer une nouvelle séance ; les votes de l’ancienne version ne sont pas réutilisés. Les commandes concurrentes sont contrôlées par la version de séance ; fermeture et vote sont sérialisés dans une transaction SQLite. Les bonnes réponses et les questions futures ne sont pas transmises aux apprenants pendant le vote.

## Types d’étapes et aperçu

Dans les réglages du parcours, **Type d’étape** propose **Évaluation**, **Autoévaluation**, **Événement** et **Consultation simple**. Un seul type est actif. Un événement reprend le titre de sa page et possède un début, une fin et un lieu facultatif. Ses liens calendrier sont disponibles dans le lecteur apprenant et l’aperçu enseignant ; les ajouts à un agenda ne synchronisent pas les modifications ultérieures. Les étapes invisibles sont cachées dans l’aperçu et ses liens de navigation. Voir le [guide des événements](docs/guide-utilisateur.md#types-détapes-et-événements).

## Export de la progression

Dans **Suivi**, le menu à trois points propose **Exporter la progression**. La fenêtre permet de choisir un récapitulatif ou un export détaillé, le format **CSV** ou **PDF**, et de cocher les apprenants du parcours courant ; tous sont sélectionnés par défaut. Un seul bouton **Exporter** déclenche le téléchargement. Le CSV utilise UTF-8 avec BOM et le point-virgule comme séparateur.

Le récapitulatif contient une ligne par apprenant et reprend les calculs du tableau de bord : étapes réalisées/accessibles/confirmées, pourcentage, éléments à confirmer, moyennes, encouragements et dernière activité connue (sur le dernier mois). Les moyennes ne prennent en compte que les étapes suivies dans les acquis, conformément au tableau de bord.

Le détail contient une ligne par apprenant et étape, ou par QCM lorsqu’une étape en contient plusieurs. Les indicateurs récapitulatifs et les notes d’étape sont alors répétés : ne pas les additionner entre les lignes QCM. Il comprend notes, pondérations, autoévaluations soumises, confirmations et commentaires. Les étapes actuellement inaccessibles sont explicitement indiquées pour conserver les résultats qui contribuent encore aux moyennes. Un parcours vide conserve une ligne d’identité par apprenant. Chaque évaluation conserve sa note dans **Note sur 10**. Chaque QCM exporte son dernier résultat en pourcentage et dans **Note QCM /10** (questions correctes ÷ nombre de questions × 10, arrondi à deux décimales), le nombre de questions correctes, le nombre de tentatives et la date ; les réponses individuelles et les anciennes tentatives ne sont pas conservées par l’application. Les cellules de résultat vides correspondent à une absence de résultat, et non à une note de zéro. Les horodatages sont en heure Europe/Zurich.

Le PDF récapitulatif utilise un tableau A4 paysage. Le PDF détaillé utilise une fiche A4 portrait par apprenant : chaque apprenant commence sur une nouvelle page, avec ses indicateurs, ses résultats par étape et ses commentaires. Une fiche peut se poursuivre sur plusieurs pages ; les en-têtes des tableaux sont répétés et les pages sont numérotées. Les QCM présentent uniquement leur dernier résultat sur 10.

Depuis la fiche de suivi d’un apprenant, le bouton à droite des points ouvre la même fenêtre de gestion que dans **Apprenants & inscriptions**.


## Emails

Dans l’éditeur de contenu, **Enregistrer** sauvegarde sans envoyer de courriel. Le lien **Enregistrer et prévenir des modifications**, sous le statut et le bouton d’enregistrement, sauvegarde puis prépare un courriel par apprenant actif ayant accès à la page, y compris lorsque les modifications ont déjà été enregistrées silencieusement. Aucun courriel n’est préparé si la sauvegarde échoue ou rencontre un conflit. Les changements restent signalés dans **Depuis la dernière visite** côté apprenant.


Les envois et formulaires publics sont protégés sans CAPTCHA : jetons à usage unique, champ piège, quotas persistants et contrôles anti-injection. Voir la [configuration de sécurité des emails](docs/exploitation.md#protection-contre-les-abus-sans-captcha), notamment `APP_PUBLIC_URL` pour l’adresse publique de l’installation et `APP_MAIL_ENABLED=0` pour couper les envois.

Les actions préparent des messages dans `notification_outbox`. En développement, on les consulte dans **Notifications**. L’aperçu CLI ne transmet rien :

```bash
php scripts/mail_outbox.php
```

Sur un hébergement où `mail()` est configuré :

```bash
php scripts/mail_outbox.php --send
```

Pour activer le délai de 90 secondes des annonces et l’envoi de cinq messages toutes les cinq secondes, lancer le worker chaque minute :

```cron
* * * * * /usr/bin/php /chemin/absolu/vers/instance/scripts/mail_outbox.php --send --worker >/dev/null 2>&1
```

Le battement de vie du worker active automatiquement le mode différé. Sans cron actif, les annonces repassent en envoi immédiat et toutes les autres notifications arrivées à échéance sont traitées en fin de requête Web. Un échec attend cinq minutes avant une nouvelle tentative.

## Modèle mental

```text
Page réutilisable ── blocs + tags
        │
        └── Étape d’un cours ── ordre + échéance + type
                    │           événement daté, objectifs + compétences du cours
                    │
                    └── Progression de l’apprenant
                         ├── auto-positionnement 0–3
                         ├── confirmation 0–3
                         └── rewards et points cumulés
```

Les apprenants ne reçoivent jamais les vues `students`, `pathway`, `library` ou `teacher` : les routes et commandes vérifient la session, le rôle et un jeton CSRF. Les codes apprenants restent volontairement sans mot de passe et ne doivent donc pas protéger des données sensibles.

## Vérifier

```bash
find . -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/smoke.php
php tests/student_email_security.php
php tests/student_login_reset.php
node tests/student_email_security_browser.mjs
php tests/mail_security.php
python3 tests/mail_security_http.py
python3 tests/class_registration_http.py
php tests/registration_limits.php
php tests/incremental_updates.php
php tests/messaging_updates.php
php tests/messaging.php
php tests/pwa_sessions.php
php tests/embeds.php
php tests/content_blocks.php
php tests/announcement_messages.php
php tests/student_admin_history.php
php tests/student_identity.php
node tests/students_filters_browser.mjs
php tests/pathway_groups.php
php tests/library_sharing.php /tmp/liike-exports
php tests/library_origins.php
php tests/library_inline.php
node tests/library_inline_browser.mjs
php tests/guest_qcm.php
node tests/library_sharing_browser.mjs
node tests/pathway_groups_browser.mjs
php tests/pathway_events.php
node tests/pathway_events_browser.mjs
node tests/date_fields_browser.mjs
php tests/progress_export.php
python3 tests/evaluation_grades_http.py
php tests/evaluation_inclusion.php
php tests/teacher_dashboard.php
node tests/teacher_dashboard_browser.mjs
php tests/progress_pdf.php /tmp/liike-progress-pdf-tests
python3 tests/progress_pdf_layout.py /tmp/liike-progress-pdf-tests
php tests/work_submissions.php
python3 tests/database_profiles.py
node tests/qcm_browser.mjs
php tests/qcm_modes.php
php tests/qcm_explanations.php
php tests/adaptive_qcm_external.php
node tests/adaptive_qcm_external_browser.mjs
php tests/course_enrollment_directory.php
node tests/student_detail_enrollment_browser.mjs
php tests/pathway_groups.php
php tests/pathway_group_visibility.php
php tests/next_pathway_step.php
node tests/next_pathway_step_browser.mjs
node tests/pathway_groups_browser.mjs
node tests/qcm_modes_browser.mjs
node tests/embeds_browser.mjs
node tests/content_blocks_browser.mjs
node tests/announcement_messages_browser.mjs
node tests/student_admin_history_browser.mjs
node tests/progress_export_browser.mjs
node tests/work_submissions_browser.mjs
node tests/messaging_browser.mjs
node tests/messaging_push_browser.mjs
node tests/messaging_layout_browser.mjs
```

Le scénario QCM utilise Chromium (`/usr/bin/chromium`, ou `CHROMIUM_BINARY`), Node.js 22 et PHP sur une instance et un profil navigateur temporaires. Il vérifie la reprise après fermeture, la sauvegarde hors ligne et la remise définitive.

Les tests `qcm_modes.php` et `qcm_modes_browser.mjs` couvrent les trois marqueurs, la conservation des notes, les contrôles d’accès, les votes tardifs et les onglets périmés, les réponses neutres, le mode strict mobile, la projection et la reprise des séances collectives. Ils utilisent uniquement des données temporaires.

Le scénario iframe / vidéo utilise le même environnement temporaire. Il vérifie les liens YouTube, le code iframe RTS, les vues enseignant et apprenant sur bureau et mobile, les exports et une iframe locale interactive. Les contrôles de chargement externe sont informatifs, car ils dépendent du fournisseur et du réseau.

Le scénario de remise vérifie la création du bloc, les trois formats, la limite de 512 caractères, les brouillons et la reprise hors ligne, la remise explicite, la notation et la réouverture avec historique. Le test PHP couvre aussi la migration v18, la conservation des QCM existants et les contrôles d’accès et de concurrence.

Dans `?view=page-edit`, les poignées des blocs permettent le glisser-déposer à la souris ou au doigt, avec repère d’insertion et défilement automatique. Les flèches haut/bas fonctionnent lorsque la poignée a le focus ; Échap annule le geste. Le nouvel ordre est conservé avec **Enregistrer**, y compris pour les blocs ajoutés et leurs fichiers sélectionnés. Un ordre modifié entre-temps par un autre onglet est signalé sans être écrasé.

Le scénario des blocs vérifie dans Chromium les champs contextuels, l’aperçu Markdown, la récupération de la saisie lors d’un changement de type, les imports image/document, les erreurs sans perte de saisie et les affichages mobiles. La migration v19 ajoute les options aux blocs existants sans reconstruire leur table ; les copies JSON conservent ces options.

Depuis le suivi enseignant, le menu Actions à trois points verticaux, en haut à droite, regroupe Courriel / Annonce, la gestion des modèles personnels, Correspondance, Réunion, Paiement et Notifications. Les entrées sont accompagnées d’icônes et triées selon la langue affichée. Les modèles sont utilisables dans tous les parcours de leur auteur et acceptent `{prenom}`, `{nom}` et `{cours}` dans le titre et le corps Markdown. Le texte peut être adapté pour un envoi sans modifier le modèle ; aucun prénom ni signature n’est ajouté automatiquement.

La fenêtre d’envoi permet de sélectionner les apprenants du parcours et d’inclure leur deuxième adresse en CC. Chaque apprenant reçoit un seul courriel, avec l’adresse principale en destinataire, la deuxième adresse cochée en CC. L’enseignant reçoit un seul courriel récapitulatif par envoi, avec le titre et le contenu originaux (variables entre accolades conservées), puis les noms et adresses des destinataires, y compris les CC sélectionnées. Ce récapitulatif suit le même délai et la même annulation que les courriels apprenants ; il ne confirme pas leur livraison. Un aperçu personnalisé précède l’envoi. Les versions envoyées sont conservées dans une seule annonce, visible uniquement des destinataires sélectionnés et de l’équipe enseignante. L’envoi à toute la classe concerne les inscriptions actives au moment de l’envoi. Les annonces globales existantes gardent leur visibilité habituelle.

Les envois partiels apparaissent en gris dans la liste des annonces du parcours, avec leurs destinataires et états de lecture dans l’application. La corbeille supprime l’annonce et les courriels encore en attente ; elle ne rappelle pas les courriels déjà envoyés. La migration v20 conserve les anciennes annonces et étend la file des courriels aux copies CC/CCI. Les scénarios PHP et Chromium vérifient ces comportements sur des données temporaires ; le test navigateur neutralise la livraison réelle des courriels.


Sous `?view=students`, **Gérer** ouvre une fenêtre avec les onglets Informations, Inscriptions et Historique. Les actions existantes sur les comptes, les participations et la deuxième adresse restent disponibles ; après enregistrement, l’apprenant, l’onglet et les filtres sont conservés. Le suivi pédagogique reste sous `?view=student-detail`.

**Ajouter un suivi**, depuis l’historique ou le menu Actions du tableau de bord, enregistre une réunion, une correspondance ou un paiement pour un ou plusieurs apprenants. Le compte rendu est commun aux participants et stocké une seule fois. Il comprend la date et l’heure, l’auteur, un titre (160 caractères), un texte Markdown (5 000 caractères) et éventuellement un parcours. Les modèles personnels d’envoi sont réutilisables ; dans un compte rendu collectif, `{prenom}` et `{nom}` donnent la liste des participants. `{cours}` nécessite de choisir un parcours auquel les participants sont inscrits. Enregistrer ce suivi ne déclenche aucun courriel. Aucune pièce jointe n’est proposée.

L’historique charge 50 éléments par page et rassemble ces comptes rendus et les annonces ciblées déjà adressées à l’apprenant, avec leur contenu personnalisé, leurs copies CC/CCI et leurs états d’envoi et de lecture. Les annonces restent les données de référence : leur suppression habituelle les retire aussi de cet historique. L’auteur peut modifier ou supprimer son compte rendu pour tous ses participants, avec contrôle de révision pour éviter d’écraser une modification concurrente. Les suivis généraux sont consultables par les enseignants autorisés à gérer l’apprenant ; ceux liés à un parcours sont réservés à son équipe enseignante, à l’auteur ou au superadministrateur. Les apprenants n’accèdent pas au suivi administratif.

La migration v21 ajoute les deux tables de suivi sans modifier les progressions et efface les corps des copies techniques de courriels déjà envoyées. Des déclencheurs SQLite appliquent ensuite cette règle à chaque envoi réussi, quel que soit le transport. La file conserve les métadonnées (date, destinataire, objet, copies, état), ainsi que les corps des messages en attente ou en échec pour permettre une nouvelle tentative. Le contenu utile reste dans l’annonce d’origine ou le compte rendu. L’ancienne action de nettoyage ne supprime plus les métadonnées. Les tests PHP vérifient les accès, la migration, les liens collectifs, les révisions et la pagination ; Chromium vérifie les fenêtres sur ordinateur et mobile, les formulaires existants et les refus d’accès apprenants sur une instance temporaire sans livraison réelle de courriels.

Sous `?view=teacher`, le menu Actions propose aussi **Réunion**, **Correspondance** et **Paiement**. Il ouvre le même suivi administratif avec la catégorie et le parcours sélectionnés ; les participants proposés appartiennent au parcours choisi. Les modèles créés ou modifiés dans cette page sont immédiatement disponibles dans le suivi. La migration v22 regroupe les anciennes discussions sous Réunion, en conservant leurs identifiants, textes, dates et participants. Paiement est une catégorie de compte rendu, sans transaction financière.


La fiche administrative présente chaque activité avec son type, son auteur et sa date de création, puis les autres participants actifs (sans l’apprenant consulté) et « Concerne : … ». Le chevron déplie le contenu et les détails ; les textes de l’historique utilisent une taille de police uniforme. Le menu à trois points de la fiche regroupe **Exporter en PDF**, **Exporter en Markdown** et **Fermer**. Chaque export contient les informations, les inscriptions affichables et toutes les pages de l’historique autorisé, avec le texte complet des activités et messages, indépendamment de leur état replié. Ces exports sont réservés aux enseignants autorisés ; ils ne contiennent pas les données techniques d’authentification. Les images Markdown sont représentées par leur description et leur adresse dans le PDF, sans chargement de ressource externe.

- [Discussions privées, gestion par parcours et superadmin, notifications PWA](docs/discussions.md)

### Connexion apprenant et messagerie

La protection facultative par code courriel est désactivée par défaut. L’apprenant l’active dans son profil ; les appareils PWA validés conservent leur connexion. Le responsable du compte et le superadmin peuvent bloquer les accès sans archivage. Le superadmin dispose d’une configuration SMTP avec TLS. Voir [les règles et sauvegardes de sécurité](docs/exploitation.md#codes-de-connexion-apprenants-et-smtp-v41).


## Formulaires avec réponses conservées

`:::form_na` (nominatif, connexion obligatoire) et `:::form_xy` (anonyme, y compris utilisation externe) se placent dans un bloc Markdown. L’aide **Créer un questionnaire** et les guides utilisateur donnent la syntaxe complète. Les choix ne sont jamais notés ; les réponses sont définitives. Une modification conserve les questions d’origine avec leurs réponses. Pour relancer une collecte, créez un nouveau bloc. Depuis une étape, son équipe enseignante accède uniquement aux envois de cette étape. Depuis l’éditeur, le propriétaire de la page accède à tous les envois de ce contenu, y compris dans les parcours des collègues et par lien externe. Un collaborateur de page ne reçoit pas cet accès global. Les réponses ne sont pas copiées avec le contenu ; une copie indépendante possède son propre ensemble.

Les types de réponse utilisent uniquement les marqueurs courts : `[tc]` (texte court), `[tm]` (texte court en majuscules, accents conservés), `[p]` (paragraphe), `[@]` (courriel), `[n]` (nombre), `[d]` (date), `[u]` (choix unique) et `[m]` (choix multiple). Ajoutez `[f]` après le type pour une réponse facultative, par exemple `[p][f]`. Aucun type spécifique ne représente le prénom ou le nom ; utilisez un texte court si nécessaire. Les anciens marqueurs longs ne sont pas reconnus.

Les nombres saisis et les choix numériques peuvent être contrôlés :

- `[nb](0-3)` génère une échelle de quatre cercles reliés : 0, 1, 2, 3, avec les nombres au-dessus et un affichage adapté à la largeur disponible ; `[nb](0,5,10)` propose seulement ces trois valeurs. Un seul choix, sans présélection. De 2 à 10 valeurs distinctes ; intervalles entiers inclusifs, listes décimales possibles avec un point (`[nb](0,0.5,1)`). Ne pas ajouter de lignes `[-]`.
- `[n]` reste un champ numérique sans bornes pédagogiques ni précision imposées ; `[n](0-3)` accepte toute valeur de 0 à 3, bornes incluses.
- `[n](0-3){#}` exige un entier ; `[n](0-3){#.#}` accepte au maximum une décimale. `{#.##}` autorise au maximum deux décimales, et ainsi de suite jusqu’à 30. Le `#` avant le point ne limite pas la longueur de la partie entière. Les zéros décimaux non significatifs sont acceptés ; une valeur trop précise est refusée sans arrondi.
- Bornes négatives/décimales possibles : `[n](-2.5-3.5){#.#}`. Les nombres des réglages utilisent un point décimal ; dans une liste `[nb]`, la virgule sépare les valeurs. La saisie numérique accepte également une virgule décimale lorsque le navigateur le permet, et côté serveur.
- `[f]` peut suivre le type ou tous les réglages : `[nb](0,5,10)[f]`, `[n][f](0-3){#.#}`. Les contrôles côté serveur sont indépendants du navigateur, comparent les bornes sans arrondi flottant et vérifient les choix autorisés. Les réglages font partie de la définition versionnée, sans migration de base.

Les identifiants formatés et téléphones utilisent les types suivants :

- `[nt](+41,+33)` : téléphone avec indicatif proposé pendant la saisie. `+` affiche les options ; `+41` les filtre. Une seule option est affichée comme préfixe fixe devant le numéro.
- `[nt](+41,+33){## ### ####}` : par exemple `+41 98 765 4321`.
- `[nt](+41 79,+41 78,+41 77,+41 76){### ####}` : par exemple `+41 79 123 4567`.
- `[nf](756){.####.####.##}` : préfixe imposé `756`, puis par exemple `.0123.4567.89`.
- `[nf]{###-##-###}` : par exemple `012-34-567` (huit chiffres, huit `#`).

Chaque `#` représente exactement un chiffre. Le masque est obligatoire pour `[nf]`, facultatif pour `[nt]` ; les séparateurs autorisés sont l’espace, le point, le tiret, la barre oblique et les parenthèses. Un téléphone est limité à 15 chiffres, indicatif compris ; un masque comporte de 1 à 30 emplacements (dans cette limite téléphonique pour `[nt]`). Les préfixes de téléphone sont séparés par des virgules ; `[nf]` accepte un seul préfixe composé de chiffres. `[f]` peut suivre le type ou l’ensemble des réglages, par exemple `[nt](+41,+33){## ### ####}[f]`.

La mise en forme s’applique en quittant le champ et à l’envoi, avec une validation identique côté serveur. Les chiffres seuls ou le numéro complet peuvent être collés ; l’autocomplétion reconnaît un indicatif autorisé. Les réponses sont conservées comme chaînes complètes, préfixes et zéros initiaux compris. Le champ facultatif vide reste vide. Les réglages de format sont inclus dans la définition versionnée ; les anciennes réponses gardent leur représentation d’origine.

Les courriels restent dans **un seul champ**. `[@]` accepte tous les domaines valides. `[@](@eduge.ch,@gmail.com)` propose ces domaines lorsque la personne saisit `@`, puis filtre les adresses pendant la frappe ; seuls ces domaines sont acceptés, y compris côté serveur. `[@](@gmail.com,@yahoo.com,@)` conserve les suggestions mais autorise un autre domaine valide grâce au marqueur `@` seul. Un domaine unique reste une proposition et une restriction dans le même champ ; il ne crée pas un champ séparé. Le domaine est comparé sans tenir compte de la casse et enregistré en minuscules. La partie avant `@` conserve sa casse. `[f]` peut aussi rendre ces champs facultatifs.

La base **`storage/forms.sqlite`** est créée automatiquement au premier envoi, à côté d’`apr.sqlite`. Elle contient une définition par version et des réponses rattachées à cette définition, avec des index et une contrainte d’unicité pour éviter les doubles envois concurrents. Elle n’enregistre ni score, ni statistique de QCM. La date d’envoi (UTC) et l’adresse IP sont enregistrées pour chaque réponse, nominative ou anonyme, et restent disponibles dans le CSV détaillé ; le PDF les utilise dans les tableaux de réponses. La page HTML ne montre aucun détail individuel. Une réponse anonyme ne joint ni identifiant de compte ni nom : un condensat propre au formulaire reconnaît le navigateur. L’adresse IP est toutefois une donnée de connexion : ce mode ne garantit pas un anonymat technique complet. Seule `REMOTE_ADDR` est utilisée (IPv4 ou IPv6 validée), jamais les en-têtes publics `X-Forwarded-For` ou `Forwarded`. Derrière un proxy, sa configuration de confiance côté serveur doit fournir l’adresse réelle ; sinon, l’adresse conservée est celle du proxy. L’effacement du cookie, son expiration (180 jours) ou un autre navigateur permet de répondre à nouveau. Les champs de texte peuvent contenir les informations personnelles librement fournies par la personne.

La page HTML affiche uniquement le nombre d’envois reçus et les liens d’export. Le PDF présente une synthèse par question : réponses textuelles et coordonnées en tableaux (nom et IP, parcours/repère E-24/date, réponse), `[nb]` en anneau avec pourcentages et effectifs, `[n]` en barres triées par fréquence décroissante. Pour `[n]` et `[nb]`, la moyenne arithmétique et la médiane suivent le nombre de réponses. Les valeurs numériques équivalentes (2.5, 2,50, 25e-1) sont regroupées ; zéro reste une valeur et les absences sont exclues des calculs et comptées à part. Les questions inchangées sont agrégées entre versions ; les questions ou réglages modifiés restent séparés. Toutes les valeurs des graphiques denses sont conservées sur plusieurs pages, sans regroupement arbitraire. Le PDF est limité à 500 envois et à un volume borné ; le CSV est diffusé progressivement sans cette limite. Il comporte une ligne par question/réponse, avec origine, nom, IP, date UTC et version. UTF-8 avec BOM, délimiteur point-virgule et échappement CSV des guillemets préservent virgules, tabulations, points-virgules et retours à la ligne dans une cellule. Les formules Excel sont neutralisées. Aucune réponse nominative ne peut être envoyée sans connexion : le contrôle est effectué côté serveur, même si le bloc a été ajouté après le partage. Après connexion par le lien externe, le compte actif peut répondre et son nom est conservé. Les réponses recueillies par ce lien restent accessibles uniquement au propriétaire.

Les formulaires incluent un champ piège invisible, ignoré au clavier et par les lecteurs d’écran. Un champ rempli, absent ou non textuel fait refuser l’envoi avant tout enregistrement. Les contrôles CSRF, de permissions, de taille et de double envoi restent actifs. Les formulaires anonymes en utilisation externe ont aussi des plafonds glissants alignés sur les constantes des inscriptions : 30 envois par IP/réseau IPv6 /64 en 15 minutes, 50 au total par heure et 1 000 par jour. Ces compteurs sont séparés des inscriptions, couvrent tous les formulaires anonymes externes et sont conservés au maximum 24 heures dans `forms.sqlite`. La réservation et la réponse sont enregistrées dans la même transaction : pas de dépassement concurrent ni de quota consommé par un double envoi ou un échec. Un dépassement renvoie HTTP 429 et `Retry-After`, avec un message invitant à réessayer sans fermer la page. Les réponses restent dans les champs. Les formulaires des parcours connectés ne consomment pas ce budget public. Il n’y a ni file de réponses en attente, ni CAPTCHA ; ces protections limitent les abus sans garantir leur absence.

La mise à jour sauvegarde aussi `forms.sqlite` avec l’API de sauvegarde SQLite. Les publications et copies de contenus ne transportent pas cette base privée. Pour une restauration manuelle, restaurez ensemble `apr.sqlite` et `forms.sqlite` issues de la même sauvegarde ; ne copiez pas seulement un fichier SQLite ouvert en WAL (utilisez une sauvegarde SQLite ou arrêtez les écritures). Le nettoyage périodique/superadmin enlève les réponses liées aux pages, étapes ou comptes nominatifs définitivement supprimés, ainsi que les versions sans réponse. L’archivage et les changements de questions ne suppriment pas les réponses. Les données anonymes ne peuvent pas être retirées par identifiant de compte. Une page ou une étape supprimée entraîne la suppression des réponses anonymes qui lui appartiennent.

Vérification isolée : `php tests/questionnaire_forms.php` et `node tests/questionnaire_forms_browser.mjs`. Les bases de travail et les captures de test restent dans un répertoire temporaire.

Dans l’export PDF **Résultats** d’une activité sans QCM, les commentaires occupent la colonne auparavant intitulée « QCM /10 ». Les commentaires très longs passent en annexe pour éviter une réduction du texte du tableau.
