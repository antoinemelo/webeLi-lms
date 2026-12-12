<?php

declare(strict_types=1);

function qcm_teacher_session_links(string $source,int $blockId,int $itemId): string
{
    $html='';
    foreach(Qcm::sections($source) as $section){
        if($section['type']!=='qcm'||empty($section['valid'])||$section['mode']!=='classe')continue;
        $url=route('qcm-class',['item'=>$itemId,'block'=>$blockId,'key'=>Qcm::key($blockId,(int)$section['index'],$section['source'],'classe')]);
        $html.='<p><a class="button primary" href="'.e($url).'">'.e(t('Piloter le QCM en classe')).' · '.((int)$section['index']+1).'</a></p>';
    }
    return $html;
}

function render_qcm_authoring_help(string $example,int $pageId=0,array $blocks=[]): void
{
    $examples=['qcm'=>$example];
    foreach(['qcm_strict','qcm_classe'] as $mode)$examples[$mode]=preg_replace('/^:::qcm/', ':::'.$mode, $example, 1);
    $examples['qcm_adap']=implode("\n",[':::qcm_adap['.t('Domaine').']['.t('Thématique').']',
        '# '.t('Question'),'$ '.t('Explication facultative de la réponse attendue.'),'[1][120][-][0][0]','[v] '.t('Réponse juste'),'[x] '.t('Réponse fausse'),'[-] '.t('Réponse neutre'),
        '', '# '.t('Autre question'),'[2][60][-][0][0]','[v] '.t('Réponse juste'),'[x] '.t('Réponse fausse'),':::']);
    foreach(['form_na','form_xy'] as $mode)$examples[$mode]=implode("\n",[':::'.$mode.'['.t('Votre avis').']','# '.t('Quel support préférez-vous ?'),'[u]','[-] '.t('Texte'),'[-] '.t('Illustration'),'','# '.t('Quels sujets souhaitez-vous approfondir ?'),'[m]','[-] '.t('La théorie'),'[-] '.t('La pratique'),'','# '.t('Une suggestion ?'),'[p][f]',':::']);
    $examples['todo']=":::todo\n# (m)[50] ".t('Équipement de ski')." [#01.02.2027]{#06.02.2027}\n[ ](m)[10](r)[AM]{anmel} ".t('Préparer les skis')."\n[ ] ".t('Préparer le casque')."\n\n## ".t('Vêtements')." (#01.02.2027)\n[ ](h)[0.5] ".t('Préparer les vêtements chauds')." {#05.02.2027}\n:::";
    $modes=[
        'qcm'=>t('QCM classique'),
        'qcm_strict'=>t('QCM strict'),
        'qcm_classe'=>t('QCM en classe'),
        'qcm_adap'=>t('QCM adaptatif'),
        'form_na'=>t('Formulaire nominatif'),
        'form_xy'=>t('Formulaire anonyme'),
        'todo'=>t('Liste de tâches'),
    ];
    if(AdaptiveQcm::enabled())$modes['adaptive_settings']=t('QCM adaptatif : réservoir et réglages');
    $collator=class_exists('Collator')?new Collator(locale_code()):null;
    if($collator)$collator->setStrength(Collator::PRIMARY);
    uasort($modes,static fn(string $left,string $right):int=>$collator?$collator->compare($left,$right):strnatcasecmp($left,$right));
    ?><div class="modal-body qcm-authoring-modal" data-qcm-labels="<?=e(json_encode(Qcm::uiLabels(),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))?>" data-qcm-examples="<?=e(json_encode($examples,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))?>">
      <label class="field" for="qcm-example-mode"><span><?=e(t('Type d’activité'))?></span><select id="qcm-example-mode" data-qcm-example-mode>
        <?php foreach($modes as $mode=>$label): ?><option value="<?=e($mode)?>" <?=$mode==='qcm'?'selected':''?>><?=e($label)?></option><?php endforeach; ?>
      </select></label>
      <div data-qcm-examples-panel>
      <p data-qcm-mode-help="qcm"><?=e(t('Questionnaire individuel dans la page, avec le fonctionnement habituel.'))?></p>
      <p data-qcm-mode-help="qcm_strict" hidden><?=e(t('Interface dédiée, sans navigation dans le cours jusqu’à la remise. Le plein écran dépend du navigateur et ne verrouille pas l’appareil.'))?></p>
      <p data-qcm-mode-help="qcm_classe" hidden><?=e(t('Séance collective formative : l’enseignant ouvre chaque question, ferme les réponses, affiche leur répartition puis passe à la suivante. Ouvrez l’aperçu de l’étape du parcours pour piloter la séance.'))?></p>
      <p data-qcm-mode-help="qcm_adap" hidden><?=e(t('Une question à la fois, choisie selon les réponses précédentes. Le réservoir reste limité aux questions adaptatives de cette page et aux blocs QCM tiers ajoutés explicitement.'))?></p>
      <pre data-qcm-example><?=e($example)?></pre>
      <button class="button secondary" type="button" data-qcm-copy><?=e(t('Copier l’exemple'))?></button><span role="status" data-qcm-copy-status></span>
      <div data-todo-help hidden>
        <p><?=e(t('Entourez la liste par :::todo et :::. Toutes les lignes commençant par #, quel que soit leur nombre, sont des catégories de même niveau. Les tâches commencent par [ ] ou [x], sans tiret.'))?></p>
        <p><?=e(t('Les dates (#début), [#rappel] et {#jalon} acceptent JJ.MM.AAAA, JJ/MM/AAAA ou AAAA-MM-JJ. Une seule des trois dates suffit. Dans une catégorie, elles sont communes aux tâches ; une date dans la tâche remplace la date correspondante de sa catégorie.'))?></p>
        <p><?=e(t('Placez (m)[50], (h)[1.5] ou (j)[1] avant le texte pour une durée en minutes, heures ou jours. Un jour vaut 24 heures. Sur une catégorie, la durée concerne son ensemble et n’est pas répétée pour chaque tâche.'))?></p>
        <p><?=e(t('Après [ ], placez (r)[Libellé]{identifiant de connexion} avant le texte. Le libellé est affiché ; l’identifiant relie le rappel au compte du LMS. Sans identifiant, le libellé reste une indication sans notification.'))?></p>
        <p><?=e(t('Une tâche non terminée devient orange à la date de rappel et rouge le lendemain du jalon. Le rappel apparaît dans la cloche du responsable s’il a accès à l’étape. Aucun courriel n’est envoyé.'))?></p>
        <p><?=e(t('Les cases sont enregistrées automatiquement. Les boutons « Terminé » et « Début à une date ultérieure » affichent ou masquent ces tâches : œil vert ouvert pour afficher, œil gris barré pour masquer. La date de début peut venir de la catégorie ; les tâches prévues aujourd’hui restent visibles. Les dates héritées restent affichées sur la catégorie. Dans les réglages de l’étape, le partage rend les cases communes aux personnes autorisées : à l’activation, toutes leurs cases cochées sont reprises ; à la désactivation, les listes individuelles repartent décochées.'))?></p>
        <p><a href="<?=e(route('user-guide'))?>#listes-de-taches"><?=e(t('Lire le guide des listes de tâches'))?></a></p>
      </div>
      <div data-form-help hidden>
        <p><?=e(t('Les formulaires conservent les réponses, sans note ni correction. Un envoi est définitif.'))?></p>
        <p><?=e(t('form_na exige une connexion et reprend automatiquement le nom du compte, y compris par un lien externe. form_xy ne rattache pas les réponses au compte et peut être proposé sans connexion en Utilisation externe.'))?></p>
        <p><?=e(t('Sous chaque question #, choisissez [tc] pour un texte court, [tm] pour un texte court en majuscules, [p] pour un paragraphe, [@] pour un courriel, [n] pour un nombre, [d] pour une date, [u] pour un choix unique ou [m] pour plusieurs choix. Sans type, un texte est attendu ; avec des choix, le choix unique est utilisé.'))?></p>
        <p><?=e(t('Pour les choix, ajoutez une ligne [-] par proposition. Il n’y a aucune bonne ou mauvaise réponse. Les marques [v] et [x] sont aussi acceptées comme simples choix, sans correction.'))?></p>
        <p><?=e(t('Le type [tm] affiche et enregistre le texte en majuscules, y compris les lettres accentuées.'))?></p>
        <p><?=e(t('[nb] propose une échelle de cercles reliés, avec les nombres au-dessus. Sa largeur et la taille des nombres s’adaptent à l’écran. (0-3) génère 0, 1, 2 et 3 ; (0,5,10) propose seulement 0, 5 et 10. Un intervalle utilise des entiers et inclut ses bornes. Une liste peut contenir des décimaux, écrits avec un point. Prévoyez de 2 à 10 choix distincts, sans ajouter de lignes [-].'))?></p>
        <pre>[nb](0-3)
[nb](0,5,10)
[n]
[n](0-3)
[n](0-3){#}
[n](0-3){#.#}
[n]{#.##}[f]</pre>
        <p><?=e(t('[n] reste un champ nombre. Les bornes entre parenthèses sont facultatives et inclusives ; sans bornes, aucune limite pédagogique n’est imposée. {#} impose un entier ; {#.#} autorise au maximum une décimale ; {#.##} au maximum deux. Sans format, les décimales sont libres. Le # avant le point ne limite pas le nombre de chiffres de la partie entière. Une saisie trop précise est refusée, jamais arrondie.'))?></p>
        <p><?=e(t('Les bornes peuvent être négatives ou décimales, par exemple [n](-2.5-3.5){#.#}. Les contrôles sont aussi appliqués côté serveur. Ajoutez [f] pour rendre le champ facultatif, par exemple [nb](0,5,10)[f].'))?></p>
        <p><?=e(t('[nt] crée un téléphone : indiquez les préfixes autorisés entre parenthèses, séparés par des virgules. Pendant la saisie de l’indicatif, les suggestions se filtrent : + propose +41 et +33 ; +41 ne garde que les préfixes correspondants. Une seule option reste fixe devant le numéro.'))?></p>
        <pre>[nt](+41,+33)
[nt](+41,+33){## ### ####}
[nt](+41 79,+41 78,+41 77,+41 76){### ####}
[nf](756){.####.####.##}
[nf]{###-##-###}</pre>
        <p><?=e(t('[nf] crée un numéro formaté : le préfixe entre parenthèses est facultatif et fixe. Le format entre accolades est obligatoire. Chaque # représente exactement un chiffre ; les espaces, points, tirets, barres obliques et parenthèses du format sont conservés.'))?></p>
        <p><?=e(t('Le préfixe de [nf] contient uniquement des chiffres. Les lettres sont interdites dans le masque : indiquez les unités dans la question, par exemple Taille en cm avec [n]{#}[f].'))?></p>
        <p><?=e(t('Exemples : +41 98 765 4321, +41 79 123 4567, 756.0123.4567.89 et 012-34-567. Saisissez les chiffres ou collez le numéro complet : la mise en forme se fait en quittant le champ. Les zéros initiaux restent conservés.'))?></p>
        <p><?=e(t('Un téléphone accepte au maximum 15 chiffres, indicatif compris. Ajoutez [f] pour le rendre facultatif, par exemple [nt](+41,+33){## ### ####}[f].'))?></p>
        <p><?=e(t('Le courriel se saisit toujours dans un seul champ. Avec des options, les domaines sont proposés dès la saisie de @, puis filtrés pendant la frappe. Sans options, [@] accepte tous les domaines valides.'))?></p>
        <pre>[@]
[@](@eduge.ch,@gmail.com)
[@](@gmail.com,@yahoo.com,@)
[@](@eduge.ch)[f]</pre>
        <p><?=e(t('Sans @ seul dans les options, seuls les domaines listés sont autorisés. Ajouter @ propose aussi Autre domaine et permet toute autre adresse valide. Les options ne changent pas la validation du courriel.'))?></p>
        <p><?=e(t('Les questions sont obligatoires. Ajoutez [f] au type pour rendre une question facultative, par exemple [tc][f]. Le titre après le marqueur est facultatif. Terminez par :::.'))?></p>
        <p><?=e(t('Si le formulaire est invalide, l’aperçu indique chaque question concernée, la ligne du bloc Markdown et la correction attendue.'))?></p>
        <p><?=e(t('Un formulaire accepte 50 questions au maximum, 10 valeurs par échelle [nb], 30 choix par question [u] ou [m], 500 caractères par réponse courte et 4 000 pour un paragraphe.'))?></p>
        <p><?=e(t('Réponses au formulaire, sous Commentaires dans l’éditeur, donne au propriétaire tous les envois de ce contenu, quels que soient le parcours ou le lien externe. Depuis le menu d’une étape, seuls les envois de cette étape sont inclus. La page affiche le compteur et les liens PDF et CSV.'))?></p>
        <p><?=e(t('Le PDF regroupe les réponses par question : tableaux pour les textes et coordonnées, anneaux avec pourcentages pour [nb], barres par fréquence décroissante pour [n]. Les réponses vides sont comptées séparément. Le CSV conserve le détail, les dates, les adresses IP et l’origine ; les séparateurs dans une réponse restent dans une même cellule.'))?></p>
        <p><?=e(t('Une modification conserve les anciennes réponses avec leurs questions d’origine. Elle ne permet pas de répondre à nouveau : créez un nouveau bloc pour une nouvelle collecte.'))?></p>
        <p><?=e(t('Pour préserver l’anonymat, ne demandez pas de nom, de courriel ou d’information identifiable dans un formulaire anonyme. Ces champs ne sont jamais préremplis automatiquement.'))?></p>
        <p><?=e(t('La date d’envoi et l’adresse IP sont conservées avec chaque réponse, y compris anonyme, et figurent dans les résultats et les exports.'))?></p>
        <p><a href="<?=e(route('user-guide'))?>#formulaires"><?=e(t('Lire le guide des formulaires'))?></a></p>
      </div>
      <div data-qcm-standard-help>
      <ul class="qcm-marker-help">
        <li><code>[v]</code> <?=e(t('Réponse juste, à sélectionner.'))?></li>
        <li><code>[x]</code> <?=e(t('Réponse fausse, à ne pas sélectionner.'))?></li>
        <li><code>[-]</code> <?=e(t('Réponse neutre, facultative : elle n’ajoute pas de pénalité et ne remplace pas une réponse juste.'))?></li>
        <li><code>$</code> <?=e(t('Explication facultative, sur une seule ligne sous la question et avant les choix. En adaptatif, elle peut précéder ou suivre les cinq paramètres.'))?></li>
      </ul>
      <p><?=e(t('Une seule réponse [v] affiche des boutons radio ; plusieurs affichent des cases à cocher.'))?></p>
      <p><?=e(t('Une question est réussie si toutes les réponses [v] sont sélectionnées et aucune réponse [x] ne l’est.'))?></p>
      <p><?=e(t('L’explication apparaît en italique dans les résultats uniquement si la réponse est incorrecte, incomplète ou absente. En classe, elle attend la révélation de la correction et reste personnelle. Elle est traitée comme du texte, sans HTML ni mise en forme Markdown.'))?></p>
      <p><?=e(t('Ajouter, corriger ou retirer une explication conserve les notes et les statistiques. Modifier l’énoncé, un choix ou sa correction crée une nouvelle version adaptative sans observations ; le niveau initial enseignant reste le point de départ.'))?></p>
      <p><?=e(t('Ajoutez un titre # pour chaque nouvelle question et terminez le bloc par :::.'))?></p>
      </div>
      <div data-qcm-mode-help="qcm_adap" data-qcm-adaptive-help hidden>
        <h3 class="h5 mt-4"><?=e(t('Les cinq paramètres de chaque question'))?></h3>
        <p><?=e(t('Après le titre de la question, ajoutez une ligne comme [1][120][-][0][0], dans cet ordre :'))?></p>
        <ol>
          <li><?=e(t('Niveau de 0 à 3, fixé par l’enseignant.'))?></li>
          <li><?=e(t('Temps maximal de réponse, en secondes.'))?></li>
          <li><?=e(t('Temps moyen constaté en évaluation ; - si encore inconnu.'))?></li>
          <li><?=e(t('Nombre de présentations en évaluation.'))?></li>
          <li><?=e(t('Nombre de réponses justes en évaluation.'))?></li>
        </ol>
        <p><?=e(t('Pour une nouvelle question, terminez par [-][0][0]. Le système actualise ces trois valeurs ; les saisir ne remplace pas les statistiques. Les cinq champs sont nécessaires.'))?></p>
        <p><?=e(t('Modifier le niveau (premier champ), le temps maximal (deuxième champ) ou l’explication conserve les compteurs et les observations. Les nouveaux départs utilisent ces réglages ; une tentative en cours conserve sa copie et le barème d’une évaluation déjà engagée reste inchangé.'))?></p>
        <p><?=e(t('Après :::qcm_adap, indiquez [Domaine][Thématique]. Le marqueur :::qcm_adaptatif est également accepté.'))?></p>
        <h3 class="h5 mt-4"><?=e(t('Durée, mode et résultat'))?></h3>
        <p><?=e(t('La durée estimée du contenu fixe le temps total. Chaque question a son délai maximal. Un délai individuel complet dépassé compte comme non réussi. Aucune nouvelle question n’est lancée si son temps maximal n’est plus disponible.'))?></p>
        <p><?=e(t('Après enregistrement, choisissez le niveau de départ dans « QCM adaptatif : réservoir et réglages ». Il sert à choisir la première question ; les suivantes dépendent des taux de réussite. Sans statistiques : N0 = 80 %, N1 = 60 %, N2 = 40 %, N3 = 20 %.'))?></p>
        <p><?=e(t('Une étape ordinaire permet l’entraînement et les nouveaux essais, sans modifier les statistiques. Une étape Évaluation autorise une tentative par apprenant et alimente les statistiques. Recharger la page ne remet pas les chronomètres à zéro.'))?></p>
        <p><?=e(t('Le résultat tient compte de toutes les réponses et de la difficulté des questions. Les variations deviennent progressivement plus prudentes ; elles ne dépendent plus du tiers de temps écoulé. Moins de 5 questions traitées ne donnent aucune note automatique.'))?></p>
        <p><?=e(t('En consultation simple ou en exercice contrôlé, la fin affiche les réponses justes sur les questions traitées et une note indicative calculée comme en évaluation. Ces résultats ne sont pas enregistrés et disparaissent en quittant ou rechargeant la page. Seul l’exercice contrôlé actualise les statistiques des questions.'))?></p>
        <p><?=e(t('La note sur 10, arrondie au dixième, estime le résultat sur le réservoir complet : réponses connues et réussite estimée des questions non posées. Si toutes les questions ont été traitées, 6 bonnes réponses sur 8 donnent 7,5 /10. La rapidité ne donne aucun bonus direct.'))?></p>
        <p><?=e(t('Une seule bonne réponse ne donne plus 10/10. Le test se termine lorsque le réservoir est épuisé ou que le temps restant ne permet plus une question complète. Les tentatives existantes gardent leur ancien barème ; actualiser la référence concerne uniquement les prochains participants.'))?></p>
        <p><?=e(t('Pour ajouter les questions d’un collègue, insérez un bloc QCM tiers avec son lien de partage de cette installation. Le propriétaire doit autoriser le mode Contenu partagé.'))?></p>
        <p><?=e(t('Pour un entraînement sans compte, activez Utilisation externe dans Partager ce contenu. Le lien utilise les statistiques existantes sans les modifier et n’enregistre aucune note dans un parcours. Le temps total reste la durée estimée du contenu. Les sources QCM tiers doivent aussi autoriser Utilisation externe.'))?></p>
        <p class="mt-3"><a href="<?=e(route('user-guide'))?>#preparer-qcm-adaptatif" target="_blank" rel="noopener"><?=e(t('Lire le guide du QCM adaptatif'))?></a></p>
      </div>
      </div>
      <?php if(AdaptiveQcm::enabled()): ?><div data-qcm-mode-help="adaptive_settings" hidden><?php render_adaptive_qcm_editor($pageId,$blocks); ?></div><?php endif; ?>
    </div><?php
}

function qcm_class_http(bool $write=false): never
{
    header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store, private');
    $user=actor();
    if(!$user){http_response_code(401);echo json_encode(['status'=>'error','message'=>t('Reconnectez-vous pour continuer.')]);exit;}
    $input=$write?$_POST:$_GET;
    // Release the PHP session lock so polling cannot hold up another tab.
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    try{
        $args=[db(),$user,(int)($input['item']??0),(int)($input['block']??0),(string)($input['key']??'')];
        $result=$write?QcmClass::command(...array_merge($args,[$input])):QcmClass::state(...$args);
        echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    }catch(DomainException $exception){
        http_response_code(in_array($exception->getCode(),[403,409,422],true)?$exception->getCode():409);
        echo json_encode(['status'=>'error','message'=>t($exception->getMessage())],JSON_THROW_ON_ERROR);
    }catch(Throwable $exception){
        error_log('QCM classe: '.$exception->getMessage());http_response_code(503);
        echo json_encode(['status'=>'error','message'=>t('Connexion interrompue. Réessayez dans un instant.')],JSON_THROW_ON_ERROR);
    }
    exit;
}

function render_qcm_class_page(array $user): void
{
    $item=(int)($_GET['item']??0);$block=(int)($_GET['block']??0);$key=(string)($_GET['key']??'');
    header('Cache-Control: no-store, private');
    try{$context=QcmClass::context(db(),$user,$item,$block,$key);}
    catch(DomainException $exception){http_response_code($exception->getCode());echo '<!doctype html><meta charset="utf-8"><p>'.e(t($exception->getMessage())).'</p>';return;}
    $teacher=$context['teacher'];$projection=$teacher&&($_GET['projection']??'')==='1';
    $params=['item'=>$item,'block'=>$block,'key'=>$key];
    $strings=qcm_class_labels();
    ?><!doctype html><html lang="<?=e(current_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><title><?=e(t('QCM en classe'))?> · <?=e($context['item']['title'])?></title><link rel="stylesheet" href="assets/app.css?v=196"><link rel="stylesheet" href="assets/qcm-modes.css?v=5"></head>
    <body class="qcm-class-page<?=$projection?' qcm-projection':''?>" data-csrf="<?=e(csrf_token())?>">
    <main class="qcm-live" data-qcm-live data-teacher="<?=$teacher?'1':'0'?>" data-projection="<?=$projection?'1':'0'?>" data-context="<?=e(json_encode($params,JSON_THROW_ON_ERROR))?>" data-labels="<?=e(json_encode($strings,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))?>">
      <header class="qcm-live-header"><a class="back" href="<?=e(route($teacher?'teacher-preview-page':'learn',['item'=>$item]))?>">← <?=e(t('Retour à l’étape'))?></a><div class="qcm-live-tools"><?php if($teacher&&!$projection): ?><a class="button secondary" href="<?=e(route('qcm-class',$params+['projection'=>1]))?>" target="_blank" rel="noopener"><?=e(t('Ouvrir la projection'))?></a><?php endif; ?><button type="button" class="button secondary" data-qcm-fullscreen><?=e(t('Plein écran'))?></button></div></header>
      <p class="eyebrow"><?=e(t('QCM en classe'))?> · <?=e($context['item']['title'])?></p>
      <p data-qcm-screen-status role="status"></p><p data-qcm-live-error role="alert" hidden></p>
      <div data-qcm-live-content><p><?=e(t('Chargement de la séance…'))?></p></div>
      <p data-qcm-vote-status role="status"></p><div class="qcm-live-controls" data-qcm-live-controls></div>
      <noscript><?=e(t('Activez JavaScript pour participer à la séance.'))?></noscript>
    </main><script src="assets/qcm-modes.js?v=8"></script></body></html><?php
}

function qcm_class_labels(): array
{
    $strings=Qcm::uiLabels();
    foreach(['waiting'=>'En attente de l’enseignant…','ready'=>'Préparez la séance, puis ouvrez la première question.',
        'start'=>'Créer une séance','open'=>'Ouvrir la première question','close'=>'Fermer les réponses et afficher les résultats',
        'reveal'=>'Révéler la correction','next'=>'Question suivante','finish'=>'Terminer la séance','restart'=>'Nouvelle séance',
        'send'=>'Envoyer ma réponse','saved'=>'Réponse enregistrée. Vous pouvez la modifier tant que la question est ouverte.',
        'closed'=>'Réponses closes','finished'=>'Séance terminée','question'=>'Question :number sur :total',
        'count'=>'Réponses : :count / :total apprenants','multiple'=>'Plusieurs choix possibles. Les nombres indiquent les apprenants ayant choisi chaque proposition.',
        'single'=>'Une seule réponse possible.','pending'=>'Envoi en cours…','error'=>'Connexion interrompue. Les réponses sont désactivées jusqu’à la reconnexion.',
        'right'=>'Réponse juste','wrong'=>'Réponse fausse','neutral'=>'Réponse neutre','login'=>'Session expirée. Reconnectez-vous puis revenez à cette séance.',
        'join'=>'Apprenants : ouvrez cette étape dans votre parcours et choisissez « Rejoindre la séance ».'] as $name=>$label)$strings[$name]=t($label);
    return $strings;
}
