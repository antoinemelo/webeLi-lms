<?php
declare(strict_types=1);
require_once __DIR__.'/QuestionnaireReports.php';

function forms_browser_secret(bool $create=false): string
{
    $name='liike_forms_'.substr(hash('sha256',pwa_cookie_path()),0,12);
    $secret=$_COOKIE[$name]??'';
    if(!is_string($secret)||!preg_match('/^[a-f0-9]{64}$/D',$secret))$secret='';
    if($secret===''&&$create){
        $secret=bin2hex(random_bytes(32));
        setcookie($name,$secret,['expires'=>time()+180*86400,'path'=>pwa_cookie_path(),'secure'=>(!in_array($_SERVER['SERVER_NAME']??'',['localhost','127.0.0.1','::1'],true)||(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')),'httponly'=>true,'samesite'=>'Lax']);
        $_COOKIE[$name]=$secret;
    }
    return $secret;
}
function questionnaire_assets(): string
{
    static $sent=false;if($sent)return '';$sent=true;
    return '<link rel="stylesheet" href="assets/forms.css?v=5"><script src="assets/forms.js?v=4" defer></script>';
}
function questionnaire_scalar_input(array $question,string $name,string $id): string
{
    $attributes=' step="any"';$hints=[];
    if(isset($question['min'])){
        $attributes.=' min="'.e($question['min']).'" max="'.e($question['max']).'"';
        $hints[]=t('De :min à :max, bornes incluses.',['min'=>$question['min'],'max'=>$question['max']]);
    }
    if(isset($question['precision'])){
        $precision=(int)$question['precision'];
        $hints[]=$precision===0?t('Nombre entier.'):t('Au maximum :count décimale(s).',['count'=>$precision]);
        $attributes.=' data-scalar-precision="'.$precision.'" data-precision-error="'.e(t('Respectez la précision demandée pour le nombre.')).'"';
        // HTML step is based on min. Keep custom precision checking if min is off that grid.
        if(strlen(explode('.',$question['min']??'0',2)[1]??'')<=$precision){
            $step=$precision===0?'1':'0.'.str_repeat('0',$precision-1).'1';$attributes=str_replace('step="any"','step="'.$step.'"',$attributes);
        }
    }
    $html='<input class="form-control" type="number" inputmode="decimal" name="'.$name.'" aria-label="'.e($question['title']).'"'.$attributes.($question['required']?' required':'').($hints?' aria-describedby="'.$id.'-hint"':'').'>';
    if($hints)$html.='<p class="questionnaire-hint mt-2" id="'.$id.'-hint">'.e(implode(' ',$hints)).'</p>';
    return $html;
}
function questionnaire_affix_picker(array $options,string $name,string $id,string $label): string
{
    if(count($options)===1)return '<span class="questionnaire-fixed-prefix">'.e($options[0]).'</span><input type="hidden" data-affix-input name="'.$name.'" value="'.e($options[0]).'">';
    $html='<div class="questionnaire-affix-picker"><input class="form-control" type="tel" name="'.$name.'" data-affix-input autocomplete="off" placeholder="+" aria-label="'.e($label).'" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="'.$id.'-options" maxlength="30"><div class="questionnaire-affix-options" id="'.$id.'-options" role="listbox" aria-label="'.e($label).'" hidden>';
    foreach($options as $i=>$option)$html.='<button type="button" role="option" tabindex="-1" id="'.$id.'-option-'.$i.'" data-affix-option="'.e($option).'" aria-selected="false">'.e($option).'</button>';
    return $html.'</div></div>';
}
function questionnaire_email_input(array $question,string $name,string $id): string
{
    $html='<div class="questionnaire-email" data-email-field data-email-error="'.e(t('Choisissez un domaine autorisé.')).'"><input class="form-control" type="email" inputmode="email" autocomplete="email" autocapitalize="none" spellcheck="false" name="'.$name.'" data-email-value maxlength="254" aria-label="'.e($question['title']).'" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="'.$id.'-options"'.($question['required']?' required':'').'><div class="questionnaire-affix-options" id="'.$id.'-options" role="listbox" aria-label="'.e(t('Domaines proposés')).'" hidden>';
    foreach($question['domains'] as $i=>$domain)$html.='<button type="button" role="option" tabindex="-1" id="'.$id.'-option-'.$i.'" data-email-domain="'.e($domain).'" aria-selected="false">'.e($domain==='@'?t('Autre domaine'):$domain).'</button>';
    return $html.'</div></div>';
}
function questionnaire_number_input(array $question,string $name,string $id): string
{
    $phone=$question['kind']==='telephone';$prefix=$phone?$question['prefixes'][0]:$question['prefix'];$mask=$question['mask'];
    $example=$prefix.($phone?' ':'').str_replace('#','0',$mask?:'000000000');
    $html='<div class="questionnaire-number" data-number-field data-number-kind="'.e($question['kind']).'" data-number-mask="'.e($mask).'" data-number-prefix="'.e($prefix).'" data-number-error="'.e(t('Respectez le format demandé pour le numéro.')).'" data-prefix-error="'.e(t('Choisissez un indicatif autorisé.')).'" data-number-example-label="'.e(t('Format attendu : :example')).'"><div class="questionnaire-number-row">';
    if($phone){
        $html.=questionnaire_affix_picker($question['prefixes'],$name.'[prefix]',$id,t('Indicatif').' · '.$question['title']);
    }elseif($prefix!==''){
        $html.='<span class="questionnaire-fixed-prefix">'.e($prefix).'</span>';
    }
    $html.='<input class="form-control" type="'.($phone?'tel':'text').'" inputmode="'.($phone?'tel':'numeric').'" autocomplete="'.($phone?'tel-national':'off').'" name="'.$name.($phone?'[number]':'').'" data-number-value maxlength="160" aria-label="'.e($question['title']).'"'.($mask!==''?' placeholder="'.e(str_replace('#','0',$mask)).'" aria-describedby="'.$id.'-hint"':'').($question['required']?' required':'').'></div>';
    if($mask!=='')$html.='<p class="questionnaire-hint" data-number-hint id="'.$id.'-hint">'.e(t('Format attendu : :example',['example'=>$example])).'</p>';
    return $html.'</div>';
}
function render_questionnaire_static(array $section): string
{
    $html='<section class="qcm-static"><h3>'.e($section['title']?:t('Formulaire')).'</h3>';
    if(!$section['valid'])return $html.questionnaire_definition_errors($section).'</section>';
    foreach($section['questions'] as $q){$html.='<p><strong>'.e($q['title']).'</strong></p>';foreach($q['choices'] as $choice)$html.='<p>□ '.e($choice).'</p>';if(!$q['choices'])$html.='<p>................................................................</p>';}
    return $html.'</section>';
}
function questionnaire_definition_errors(array $section): string
{
    $html='<div class="alert alert-danger text-break" role="alert"><strong>'.e(t('Formulaire à corriger')).'</strong>';
    if(empty($section['errors']))return $html.'<p>'.e(t('Formulaire incomplet : vérifiez les questions et leurs types.')).'</p></div>';
    $html.='<ul class="list-unstyled mb-0 mt-2">';
    foreach($section['errors'] as $error){
        $location=t('Ligne :line du bloc Markdown',['line'=>$error['line']]);
        if($error['question']>0)$location=t('Question :number · :title',['number'=>$error['question'],'title'=>$error['title']]).' — '.$location;
        $html.='<li class="mt-3"><strong class="d-block">'.e(t($error['message'])).'</strong>';
        if(($error['code']??'')==='missing_closing_marker'){
            $html.='<small class="d-block">'.e(t('Formulaire commencé à la ligne :line du bloc Markdown.',['line'=>$error['start_line']])).'</small>';
            $html.='<p class="mt-2 mb-2">'.e(t('Ajoutez ::: seul sur une nouvelle ligne, après le dernier choix de réponse ou le dernier type de champ.')).'</p>';
            $ending=implode("\n",array_slice(explode("\n",rtrim($section['source'])),-3));
            $html.='<p class="mb-2">'.e(t('La fin du formulaire doit ressembler à ceci :')).'</p><pre class="border rounded bg-white text-body p-3 mb-0" style="white-space:pre-wrap;overflow-wrap:anywhere"><code>'.e($ending).($ending!==''?"\n":'').'<strong class="text-danger">:::</strong></code></pre>';
        }else $html.='<small class="d-block">'.e($location).'</small>';
        $html.='</li>';
    }
    return $html.'</ul></div>';
}
/** Saved authoring errors are visible without opening the preview or changing the source. */
function questionnaire_editor_errors(string $source): string
{
    if(!preg_match('/^\s*:::\s*form_/m',$source))return '';
    $html='';
    foreach(Qcm::sections($source) as $section)if($section['type']==='form'&&!$section['valid']){
        if($section['title']!=='')$html.='<p class="fw-semibold mb-2">'.e($section['title']).'</p>';
        $html.=questionnaire_definition_errors($section);
    }
    return $html;
}
function render_questionnaire_form(array $section,int $blockId,int $itemId=0,string $share='',bool $preview=false): string
{
    static $previewSequence=0;
    $domId='form-'.$blockId.'-'.$section['index'].($preview&&$blockId===0?'-preview-'.(++$previewSequence):'');
    $html=questionnaire_assets();$named=$section['mode']==='form_na';
    $html.='<section class="questionnaire-card" id="'.$domId.'"><header><h3>'.e($section['title']?:t('Formulaire')).'</h3><span>'.e(t($named?'Formulaire nominatif':'Formulaire anonyme')).'</span></header>';
    if(!$section['valid'])return $html.questionnaire_definition_errors($section).'</section>';
    if($share!==''&&$named&&!actor())return $html.'<p>'.e(t('Connectez-vous pour répondre à ce formulaire nominatif. Votre nom sera associé aux réponses.')).'</p><a class="btn btn-dark" href="'.e(route('login')).'">'.e(t('Se connecter')).'</a></section>';
    if(!$preview){
        try{
            $ctx=QuestionnaireForms::context(db(),$blockId,(int)$section['index'],$itemId,$share,actor());
            $person=QuestionnaireForms::respondent($ctx,actor(),forms_browser_secret());
            $store=QuestionnaireForms::store(db(),false);
            if($store&&$store->existing($ctx,$person))return $html.'<p class="alert alert-success" role="status">'.e(t('Vos réponses ont été envoyées. Cet envoi est définitif.')).'</p></section>';
        }catch(InvalidArgumentException $e){return $html.'<p class="alert alert-warning">'.e(t($e->getMessage())).'</p></section>';}
    }
    $html.='<p>'.e(t($preview?'Aperçu : aucun envoi ni enregistrement.':($named?'Votre nom est associé à vos réponses. L’envoi est définitif.':'Votre compte n’est pas associé aux réponses. L’envoi est définitif.'))).'</p>';
    $html.='<p class="questionnaire-hint">'.e(t('La date d’envoi et votre adresse IP sont conservées avec les réponses, y compris pour un formulaire anonyme.')).'</p>';
    if($named&&!$preview)$html.='<p><strong>'.e(actor()['name']).'</strong></p>';
    $html.='<form method="post" action="'.e(route('form-submit')).'" data-questionnaire data-confirm="'.e(t('Envoyer définitivement ces réponses ?')).'" data-error="'.e(t('Envoi impossible. Vos réponses restent affichées.')).'">'.csrf_field();
    // Not an identity field: hidden from people, assistive technology and autofill.
    $html.='<div hidden aria-hidden="true"><label>Website<input type="text" name="contact_url" value="" tabindex="-1" autocomplete="off"></label></div>';
    foreach(['block'=>$blockId,'index'=>$section['index'],'item'=>$itemId,'share'=>$share,'fingerprint'=>QuestionnaireForms::fingerprint($section)] as $key=>$value)$html.='<input type="hidden" name="'.e($key).'" value="'.e($value).'">';
    foreach($section['questions'] as $i=>$q){
        $name='answers[q'.$i.']';$required=$q['required']?' required':'';
        $html.='<fieldset class="questionnaire-question"><legend>'.e($q['title']).($q['required']?' <span class="questionnaire-required" aria-label="'.e(t('Obligatoire')).'">*</span>':'').'</legend>';
        if($q['choices']){
            if($q['kind']==='multiple')$html.='<p class="questionnaire-hint">'.e(t('Plusieurs choix possibles')).'</p>';
            $html.='<div class="questionnaire-choices'.(!empty($q['numeric_choices'])?' questionnaire-numeric-choices':'').'"'.(!empty($q['numeric_choices'])?' style="--scale-count:'.count($q['choices']).'"':'').($q['kind']==='multiple'&&$q['required']?' data-required-choices':'').'>';
            foreach($q['choices'] as $k=>$choice)$html.='<label><input type="'.($q['kind']==='multiple'?'checkbox':'radio').'" name="'.$name.'[]" value="'.$k.'"'.($q['kind']==='unique'?$required:'').'><span>'.e($choice).'</span></label>';
            $html.='</div>';
        }elseif($q['kind']==='nombre')$html.=questionnaire_scalar_input($q,$name,$domId.'-q'.$i);
        elseif($q['kind']==='courriel_domaine')$html.=questionnaire_email_input($q,$name,$domId.'-q'.$i);
        elseif(in_array($q['kind'],['telephone','nombre_formate'],true))$html.=questionnaire_number_input($q,$name,$domId.'-q'.$i);
        elseif($q['kind']==='paragraphe')$html.='<textarea class="form-control" name="'.$name.'" rows="3" maxlength="4000" aria-label="'.e($q['title']).'"'.$required.'></textarea>';
        else{
            $type=match($q['kind']){'courriel'=>'email','nombre'=>'number','date'=>'date',default=>'text'};
            $html.='<input class="form-control" type="'.$type.'" name="'.$name.'" maxlength="500" aria-label="'.e($q['title']).'"'.($q['kind']==='majuscules'?' data-uppercase autocapitalize="characters"':'').($type==='number'?' step="any"':'').$required.'>';
        }
        $html.='</fieldset>';
    }
    return $html.'<p class="questionnaire-hint"><span class="questionnaire-required" aria-hidden="true">*</span> '.e(t('Question obligatoire')).'</p><p data-questionnaire-status role="status" aria-live="polite"></p><button class="button primary btn btn-dark" type="submit"'.($preview?' disabled':'').'>'.e(t('Envoyer mes réponses')).'</button></form></section>';
}
function questionnaire_submit_http(): never
{
    header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store, private');
    if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);header('Allow: POST');echo '{}';exit;}
    if((int)($_SERVER['CONTENT_LENGTH']??0)>262144){http_response_code(413);echo json_encode(['error'=>t('Formulaire trop volumineux.')]);exit;}
    verify_csrf();
    // Check before looking up the form or creating its dedicated database.
    if(!is_string($_POST['contact_url']??null)||$_POST['contact_url']!==''){
        http_response_code(400);echo json_encode(['error'=>t('Envoi refusé. Rechargez le formulaire avant de réessayer.')]);exit;
    }
    try{
        foreach(['block','index','item'] as $key)if(!is_string($_POST[$key]??null)||!ctype_digit($_POST[$key]))throw new InvalidArgumentException('Requête invalide.');
        foreach(['share','fingerprint'] as $key)if(!is_string($_POST[$key]??null)||strlen($_POST[$key])>64)throw new InvalidArgumentException('Requête invalide.');
        if(!is_array($_POST['answers']??[]))throw new InvalidArgumentException('Réponses invalides.');
        $user=actor();$ctx=QuestionnaireForms::context(db(),(int)$_POST['block'],(int)$_POST['index'],(int)$_POST['item'],$_POST['share'],$user);
        $person=QuestionnaireForms::respondent($ctx,$user,forms_browser_secret());
        $store=QuestionnaireForms::store(db());if(!$store)throw new RuntimeException('Stockage indisponible.');
        $store->submit($ctx,$person,$_POST['fingerprint'],$_POST['answers']??[],QuestionnaireForms::connectionIp($_SERVER));
        if(!str_contains($_SERVER['HTTP_ACCEPT']??'','application/json')){header('Location: '.($ctx['item_id']?route('learn',['item'=>$ctx['item_id']]):route('shared-content',['share'=>$_POST['share'],'mode'=>'external'])),true,303);exit;}
        echo json_encode(['message'=>t('Vos réponses ont été envoyées. Cet envoi est définitif.')],JSON_THROW_ON_ERROR);
    }catch(QuestionnaireFormRateLimit $e){
        http_response_code(429);header('Retry-After: '.$e->retryAfter);
        echo json_encode(['error'=>t('Trop d’envois pour le moment. Réessayez dans :minutes min sans fermer cette page.',['minutes'=>(int)ceil($e->retryAfter/60)]),'retry_after'=>$e->retryAfter]);
    }catch(DomainException $e){http_response_code(409);echo json_encode(['error'=>t($e->getMessage())]);}
    catch(InvalidArgumentException $e){http_response_code(400);echo json_encode(['error'=>t($e->getMessage())]);}
    catch(Throwable $e){error_log('liike forms submission: '.get_class($e));http_response_code(503);echo json_encode(['error'=>t('Envoi momentanément impossible. Réessayez sans fermer cette page.')]);}
    exit;
}

/** The owner sees all uses of this page; course teams only see their selected activity. */
function questionnaire_results_context(PDO $core,int $itemId,int $pageId,array $user): array
{
    if(($user['role']??'')!=='teacher'||($user['account_status']??'')!=='active')throw new InvalidArgumentException('Accès interdit.');
    if($itemId>0){
        $q=$core->prepare('SELECT pi.*,p.title,c.title AS course_title FROM pathway_items pi JOIN pages p ON p.id=pi.page_id JOIN courses c ON c.id=pi.course_id WHERE pi.id=?');$q->execute([$itemId]);$item=$q->fetch();
        if(!$item||!teacher_can_access_course($core,(int)$item['course_id'],(int)$user['id']))throw new InvalidArgumentException('Accès interdit.');
        return ['scope'=>'item:'.$itemId,'label'=>$item['course_title'].' · E-'.(int)$item['position'],'title'=>$item['title'],'page_id'=>(int)$item['page_id'],'return'=>route('pathway',['course'=>$item['course_id']]),'params'=>['item'=>$itemId]];
    }
    $q=$core->prepare('SELECT title FROM pages WHERE id=? AND owner_id=?');$q->execute([$pageId,$user['id']]);$title=$q->fetchColumn();
    if($title===false)throw new InvalidArgumentException('Accès interdit.');
    return ['scope'=>null,'label'=>t('Tous les parcours et le lien externe'),'title'=>$title,'page_id'=>$pageId,'return'=>route('page-edit',['id'=>$pageId]),'params'=>['page'=>$pageId]];
}
function questionnaire_result_filter(array $context): array
{
    return $context['scope']===null?['v.page_id=?',[(int)$context['page_id']]]:['r.scope=?',[$context['scope']]];
}
function questionnaire_rows(QuestionnaireForms $store,array $context): PDOStatement
{
    [$where,$params]=questionnaire_result_filter($context);
    $q=$store->db->prepare('SELECT r.id,r.block_id,r.form_index,r.scope,r.item_id,r.version_id,r.respondent_name,r.submitted_at,r.submission_ip,r.answers,v.definition,v.fingerprint FROM form_responses r JOIN form_versions v ON v.id=r.version_id WHERE '.$where.' ORDER BY r.id');$q->execute($params);return $q;
}
function questionnaire_result_totals(QuestionnaireForms $store,array $context,bool $includeSize=false): array
{
    [$where,$params]=questionnaire_result_filter($context);
    $size=$includeSize?'COALESCE(SUM(length(r.answers)+length(v.definition)),0)':'0';
    $q=$store->db->prepare('SELECT COUNT(*) AS count,'.$size.' AS bytes FROM form_responses r JOIN form_versions v ON v.id=r.version_id WHERE '.$where);$q->execute($params);return $q->fetch();
}
function questionnaire_csv_cell(string $value): string
{
    // Spreadsheet formulas must remain literal, including after leading whitespace.
    return preg_match('/^[\s\x{FEFF}]*[=+@-]/u',$value)?"'".$value:$value;
}
function questionnaire_results_http(): never
{
    header('Cache-Control: no-store, private');
    try{$ctx=questionnaire_results_context(db(),(int)($_GET['item']??0),(int)($_GET['page']??0),actor()??[]);}
    catch(InvalidArgumentException){http_response_code(403);exit(t('Accès interdit.'));}
    $format=(string)($_GET['format']??'html');
    if(!in_array($format,['html','pdf','csv'],true)){http_response_code(404);exit;}
    if($format!=='html'&&session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $store=QuestionnaireForms::store(db(),false);
    $totals=$store?questionnaire_result_totals($store,$ctx,$format==='pdf'):['count'=>0,'bytes'=>0];$count=(int)$totals['count'];
    if($format==='csv'){
        header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="reponses-formulaires.csv"');
        $out=fopen('php://output','wb');
        questionnaire_write_csv($out,$store?questionnaire_rows($store,$ctx):[],questionnaire_result_origins(db(),$ctx['page_id']));
        fclose($out);exit;
    }
    if($format==='pdf'){
        if($count>500){http_response_code(413);exit(t('Cet export dépasse 500 réponses. Utilisez le CSV pour télécharger toutes les réponses.'));}
        if((int)$totals['bytes']>8_000_000){http_response_code(413);exit(t('Réponses trop volumineuses pour un PDF. Utilisez le CSV.'));}
        $groups=questionnaire_summary_groups($store?questionnaire_rows($store,$ctx):[],questionnaire_result_origins(db(),$ctx['page_id']));
        try{$html=questionnaire_summary_pdf_html($ctx,$groups,$count);}
        catch(LengthException $error){http_response_code(413);exit(t($error->getMessage()));}
        $pdf=render_pdf_bytes($html);
        header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="reponses-formulaires.pdf"');echo $pdf;exit;
    }
    library_share_page_start(t('Réponses au formulaire'),'Formulaires');
    echo questionnaire_assets().'<a class="btn btn-outline-secondary" href="'.e($ctx['return']).'">← '.e(t('Retour')).'</a><h1>'.e($ctx['title']).'</h1><p class="muted">'.e($ctx['label']).'</p><h2>'.e(t('Réponses au formulaire')).'</h2><p class="questionnaire-response-count" role="status"><strong>'.$count.'</strong> '.e(t('réponse(s) reçue(s)')).'</p><div class="questionnaire-toolbar d-flex flex-wrap gap-2 mb-4">';
    foreach(['pdf'=>'PDF','csv'=>'CSV'] as $format=>$label)echo '<a class="btn btn-outline-secondary" href="'.e(route('form-responses',$ctx['params']+['format'=>$format])).'" download'.($format==='pdf'?' data-pdf-viewer data-pdf-title="'.e(t('Réponses au formulaire').' · '.$ctx['title']).'"':'').'><i class="bi bi-download" aria-hidden="true"></i> '.$label.'</a>';
    echo '</div>';
    if(!$count)echo '<p>'.e(t('Aucune réponse pour le moment.')).'</p>';
    echo '</main></body></html>';exit;
}

function questionnaire_page_ids(PDO $core,array $pageIds): array
{
    $ids=array_values(array_unique(array_map('intval',$pageIds)));if(!$ids)return [];$result=[];
    foreach(array_chunk($ids,400) as $batch){$q=$core->prepare("SELECT page_id,body FROM page_blocks WHERE type='markdown' AND page_id IN (".implode(',',array_fill(0,count($batch),'?')).") AND (body LIKE '%form_na%' OR body LIKE '%form_xy%')");$q->execute($batch);foreach($q as $b)if(QuestionnaireForms::hasForms($b['body']))$result[(int)$b['page_id']]=true;
        if($store=QuestionnaireForms::store($core,false)){$q=$store->db->prepare('SELECT DISTINCT page_id FROM form_versions WHERE page_id IN ('.implode(',',array_fill(0,count($batch),'?')).')');$q->execute($batch);foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id)$result[(int)$id]=true;}
    }return $result;
}
function questionnaire_results_link(int $pageId,int $itemId=0,string $class='button secondary'): string
{
    if(!isset(questionnaire_page_ids(db(),[$pageId])[$pageId]))return '';
    if(!$itemId&&!teacher_owns_page(db(),$pageId,(int)actor()['id']))return '';
    return '<a class="'.e($class).' d-inline-flex align-items-center gap-2" href="'.e(route('form-responses',$itemId?['item'=>$itemId]:['page'=>$pageId])).'"><i class="bi bi-ui-checks" aria-hidden="true"></i><span>'.e(t('Réponses au formulaire')).'</span></a>';
}
