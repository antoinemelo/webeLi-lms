# Revue performance, stabilité et sécurité — 12 décembre 2026

Les changements sont préparés dans `dev/`, sans déploiement et sans modification des bases métier ou des exemples `quiz-test`. Les données de vérification sont créées dans des répertoires temporaires. Aucun courriel réel n’a été envoyé.

## Corrections

| Point constaté | Modification et portée |
| --- | --- |
| Certains liens d’édition et fenêtres attendaient une requête de contrôle de session | Ouverture immédiate. Les destinations conservent leurs autorisations ; l’enregistrement conserve le contrôle de session, le CSRF et la protection contre les doubles envois |
| La mise à jour de présence d’un apprenant pouvait attendre une écriture SQLite | Vérification du jeton maintenue à chaque requête, curseur SQL fermé, écriture de présence sans attente et au plus une fois par minute |
| Le dernier parcours consulté était réécrit à chaque page | Aucune réécriture du même parcours pendant une minute. Un changement reste mémorisé dès que la base est disponible ; une contention sur cette préférence ne bloque plus l’ouverture |
| Les traitements de secours occupaient les requêtes de navigation | Réponse et session libérées avant traitement ; un seul traitement HTTP toutes les 15 secondes, verrou non bloquant, courriels limités en nombre et en temps entre deux envois, une notification push par passage |
| Une file de courriels vide tentait quand même des suppressions SQL | Vérification en lecture avant tout verrou d’écriture |
| Le chargement d’une discussion répétait le contrôle d’écriture pour chaque message | Un contrôle par réponse HTTP, appliqué aux 50 messages au maximum |
| Un contrôle de session concurrent pouvait remplacer le cookie fraîchement reconnecté | Lors de la reprise PWA, l’ancien identifiant reste associé à une session anonyme et le nouvel identifiant porte l’authentification |
| Démarrages simultanés de QCM refusés sous forte latence disque | Attente du verrou portée de 10 à 30 secondes, comme pour le socle. Les doubles envois déjà traités ne réservent plus d’écriture tant que la question suivante est ouverte. La durabilité des transactions est conservée |
| Les fichiers intégrés dans un import JSON échappaient à certaines validations des téléversements | Liste de formats commune, vérification réelle des images, limites de taille, noms sans extension exécutable intermédiaire, nettoyage des fichiers lors d’un échec transactionnel |
| Des chemins de fichiers pouvaient sortir des répertoires publics attendus | Contrôle des chemins canoniques et des liens symboliques dans l’affichage, l’export et la génération PDF |
| Le moteur PDF pouvait récupérer des ressources arbitraires | Chargeur dédié : répertoires publics autorisés, images matricielles HTTP(S) publiques, résolution IPv4 vérifiée et épinglée, redirections revérifiées, budgets de taille et de temps |
| La boîte d’envoi globale et le nettoyage de son historique étaient accessibles trop largement | Lecture et nettoyage réservés au superadministrateur actif et non bloqué |

Les cookies PHP sont également durcis : HttpOnly, SameSite=Lax, mode strict des identifiants et Secure en HTTPS direct ou configuré. La configuration des uploads embarquée dans les publications reprend les protections de la source. Les versions des ressources JavaScript et du cache PWA sont renouvelées.

## Dépendances

Les audits Composer ont identifié des avis applicables aux versions installées. Les mises à jour conservent une cible PHP 8.2 :

- PHPMailer **7.4.0**, dans Composer et dans la copie réellement utilisée par le transport SMTP intégré ; voir les [notes officielles de version](https://github.com/PHPMailer/PHPMailer/releases/tag/v7.4.0).
- Guzzle **7.18.0**, PSR-7 **2.13.7**, JWT Library **4.3.1** et leurs dépendances dans le module de notifications push.
- Aucun avis restant signalé par les audits Composer après mise à jour ; l’audit du module QR est également sans avis.

La copie SMTP embarquée possède un fichier `PROVENANCE.md` avec la référence Composer et les empreintes des fichiers. Le [champ VERSION de la publication amont](https://raw.githubusercontent.com/PHPMailer/PHPMailer/v7.4.0/VERSION) reste à `7.3.0` malgré l’étiquette du paquet `v7.4.0` ; les fichiers sont conservés sans réécriture de ce champ.

L’absence d’avis connu ne garantit pas l’absence de faille. Les versions embarquées et les fichiers `composer.lock` doivent être publiés ensemble.

## Mesures et vérifications

Les mesures sont locales, sur données synthétiques. Elles ne constituent pas une mesure du serveur webe.li ni d’un téléphone physique.

- Contrôle de session : médiane **2,7 ms**, **3,6 ms** avec 500 courriels en attente ; aucun envoi déclenché pendant les contrôles.
- Sous verrou d’écriture SQLite : **2,4 ms** pour l’enseignant et **2,7 ms** pour l’apprenant dont la présence devait être actualisée. La révocation du jeton reste immédiatement effective. Le scénario apprenant échouait avant correction.
- Chromium : fenêtres et liens testés à **390 et 1 280 pixels**, avec une vérification de session volontairement suspendue. Le partage s’ouvre au premier toucher en **226 ms** malgré un retard réseau simulé de **1 200 ms**.
- Navigation Chromium après correction, données de démonstration : **161 à 694 ms** pour les pages déjà initialisées mesurées (apprenants, bibliothèque, parcours), et environ **2 s** pour le premier tableau de bord. Ces mesures varient avec le stockage et la charge ; elles ne permettent pas de promettre les mêmes temps en production.
- QCM : **30 personnes simultanées**, réservoir commun de **300 questions**, réponses rejouées sans double comptage. Deux passages après adaptation ont terminé en **6,11 s** et **11,26 s**. Avant adaptation, certaines transactions dépassaient le délai de 10 secondes. Ces durées couvrent le lot entier, pas chaque clic.
- PWA : reprise après expiration, retour réseau, saisie préservée, CSRF renouvelé, déconnexion, changement de compte, révocation et changement de mot de passe vérifiés dans Chromium.
- Syntaxe contrôlée sur **99 fichiers PHP applicatifs** et tous les scripts JavaScript directement dans `public/assets/`.
- Tests de sécurité : traversées de répertoires, liens symboliques, imports exécutables, faux types d’image, annulation transactionnelle, accès PDF au réseau privé, redirections privées, autorisation de la boîte globale.
- Exports PDF réels : résultats d’activité, bilans détaillés et réponses aux formulaires avec graphiques. Contrôle des mises à jour avec OPcache activé et vérification de l’isolation du cache des différentes installations.

Bilan final : **53 scripts PHP réussis** (52 scripts de la suite, plus les 36 contrôles de `security_boundaries.php`). `smoke.php` valide 183 contrôles ; les anciens contrats textuels devenus obsolètes ont été actualisés, notamment pour les explications de QCM, le type Oui/Non et les tâches partagées. Le test OPcache utilise les options indiquées ci-dessous.

La suite PHP couvre également les partages, inscriptions, codes par courriel, réinitialisations, notes, formulaires, tâches individuelles et partagées, droits, conservation des données et mises à jour. Les scénarios utilisent des bases isolées. Les assertions anciennes fondées uniquement sur le texte source sont distinguées des tests fonctionnels.

Commandes principales, depuis la racine de travail :

```bash
php dev/tests/security_boundaries.php
php dev/tests/runtime_performance.php
python3 dev/tests/http_polling_performance.py
php dev/tests/adaptive_qcm_concurrency.php
node dev/tests/navigation_performance_browser.mjs
node dev/tests/pwa_sessions_browser.mjs
node dev/tests/service_worker_cache.mjs
php -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 -d opcache.file_update_protection=0 dev/tests/update_opcode.php
```

## Limites et exploitation

Un disque lent garde un coût réel pour les écritures synchronisées. Augmenter le délai SQLite évite certains refus pendant un pic, mais ne rend pas le disque plus rapide. Les traitements SMTP et push peuvent encore occuper un processus PHP après libération de la réponse ; les workers planifiés restent recommandés. Un proxy peut tamponner la sortie sur les hébergements sans PHP-FPM.

Les protections Apache exigent que `.htaccess` soit interprété et `mod_headers` disponible pour les en-têtes. Un serveur Nginx doit reprendre ces règles dans sa propre configuration. Les PDF n’importent plus les SVG distants ni les ressources uniquement accessibles en IPv6 ; les images locales autorisées et les graphiques/QR intégrés restent utilisables.

Cette revue combine inspection des chemins critiques, contrôles statiques, audits de dépendances et tests fonctionnels. Elle ne remplace pas un test d’intrusion du déploiement, de ses permissions système et de sa configuration serveur. Les détails d’exploitation sont dans [exploitation.md](exploitation.md#navigation-et-protections-des-fichiers--décembre-2026).
