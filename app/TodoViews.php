<?php
declare(strict_types=1);

function todo_today(): string{return (new DateTimeImmutable('now',new DateTimeZone('Europe/Zurich')))->format('Y-m-d');}
function todo_date_label(string $date): string{return $date===''?'':implode('.',array_reverse(explode('-',$date)));}
function todo_status(array $dates,bool $done,string $today): string
{
    if($done)return 'done';
    if(!empty($dates['milestone'])&&$dates['milestone']<$today)return 'overdue';
    if(!empty($dates['reminder'])&&$dates['reminder']<=$today)return 'reminder';
    return '';
}
function todo_errors(array $section): string
{
    $html='<div class="alert alert-danger" role="alert"><strong>'.e(t('Liste de tâches à corriger')).'</strong><ul>';
    foreach($section['errors'] as $error)$html.='<li>'.e(t($error['message'])).' <small>'.e(t('Ligne :line du bloc Markdown',['line'=>$error['line']])).'</small></li>';
    return $html.'</ul></div>';
}
function todo_duration_label(?array $duration): string
{
    return $duration===null?'':$duration['value'].' '.t(['m'=>'min','h'=>'h','j'=>'j'][$duration['unit']]);
}
function todo_metadata(array $part,bool $category=false): string
{
    $labels=[];
    if(!empty($part['duration']))$labels[]=todo_duration_label($part['duration']).($category?' · '.t('total de la catégorie'):'');
    if(!empty($part['responsible']))$labels[]=$part['responsible']['label'];
    foreach(['start'=>'Début','reminder'=>'Rappel','milestone'=>'Jalon'] as $field=>$label)if(!empty(($part['own_dates']??$part['dates'])[$field]))$labels[]=t($label).' : '.todo_date_label(($part['own_dates']??$part['dates'])[$field]);
    return implode(' · ',$labels);
}
function render_todo_static(array $section): string
{
    if(!$section['valid'])return todo_errors($section);
    $html='<section class="todo-static">';
    foreach($section['parts'] as $part){
        if($part['type']==='heading'){$html.='<h4>'.e($part['text']).'</h4><p><small>'.e(todo_metadata($part,true)).'</small></p>';continue;}
        $task=$section['tasks'][$part['key']];
        $html.='<p>□ '.e($task['text']).'<br><small>'.e(todo_metadata($task)).'</small></p>';
    }
    return $html.'</section>';
}
function render_todo_list(array $section,int $blockId=0,int $itemId=0,string $share='',bool $preview=false): string
{
    static $assets=false;
    $html=$assets?'':'<link rel="stylesheet" href="assets/todo.css?v=3"><script src="assets/todo.js?v=3" defer></script>';$assets=true;
    if(!$section['valid'])return $html.todo_errors($section);
    $user=function_exists('actor')?actor():null;$editable=!$preview&&$user;$state=TodoLists::emptyState();
    if($editable){
        try{$ctx=TodoLists::context(db(),$blockId,(int)$section['index'],$itemId,$share,$user);$state=TodoLists::store(db())?->state($ctx)??TodoLists::emptyState($ctx);}
        catch(InvalidArgumentException $e){return $html.'<p class="alert alert-warning">'.e(t($e->getMessage())).'</p>';}
        catch(Throwable $e){error_log('liike todo read: '.get_class($e));return $html.'<p class="alert alert-warning">'.e(t('La liste ne peut pas être chargée. Réessayez.')).'</p>';}
    }
    $config=['block'=>$blockId,'index'=>$section['index'],'item'=>$itemId,'share'=>$share,'fingerprint'=>TodoLists::fingerprint($section),'revision'=>$state['revision'],'state'=>$state,'scope'=>$ctx['scope']??'','shared'=>!empty($ctx['shared']),'endpoint'=>route('todo-save'),'readEndpoint'=>route('todo-state'),
        'labels'=>['saved'=>t('Liste enregistrée.'),'saving'=>t('Enregistrement…'),'dirty'=>t('Modifications non enregistrées.'),'error'=>t('Enregistrement impossible. Votre saisie reste affichée.'),'reminder'=>t('Rappel atteint'),'overdue'=>t('Jalon dépassé'),'show'=>t('Afficher les tâches terminées'),'hide'=>t('Masquer les tâches terminées'),'showFuture'=>t('Afficher les tâches à commencer ultérieurement'),'hideFuture'=>t('Masquer les tâches à commencer ultérieurement')]];
    $html.='<section class="todo-card" id="todo-'.$blockId.'-'.$section['index'].'" data-todo-config="'.e(json_encode($config,JSON_THROW_ON_ERROR)).'"><header><h3>'.e(t('Liste de tâches')).'</h3><span data-todo-count></span></header>';
    $html.='<div class="todo-filters"><button class="todo-toggle" type="button" data-todo-toggle aria-pressed="true"><i class="bi bi-eye" aria-hidden="true"></i><span>'.e(t('Terminé')).'</span></button>';
    $html.='<button class="todo-toggle" type="button" data-todo-future-toggle aria-pressed="true"><i class="bi bi-eye" aria-hidden="true"></i><span>'.e(t('Début à une date ultérieure')).'</span></button></div>';
    if($preview||!$user)$html.='<p class="todo-hint">'.e(t($preview?'Aperçu : aucun enregistrement.':'Connectez-vous pour enregistrer votre liste de tâches.')).'</p>';
    if(!$user&&!$preview)$html.='<p><a class="btn btn-outline-secondary" href="'.e(route('login')).'">'.e(t('Se connecter')).'</a></p>';
    $html.='<form data-todo-form>'.($editable?csrf_field():'').'<fieldset'.($editable?'':' disabled').'><div class="todo-tasks">';
    foreach($section['parts'] as $part){
        if($part['type']==='heading'){$html.='<div class="todo-category"><h4>'.e($part['text']).'</h4><small>'.e(todo_metadata($part,true)).'</small></div>';continue;}
        $key=$part['key'];$task=$section['tasks'][$key];$done=$state['tasks'][$key]??$task['done'];
        $html.='<article class="todo-task '.todo_status($task['dates'],$done,todo_today()).'" data-todo-task="'.$key.'" data-task-dates="'.e(json_encode($task['dates'],JSON_THROW_ON_ERROR)).'"><label><input type="checkbox" data-todo-done'.($done?' checked':'').'><span><strong>'.e($task['text']).'</strong><small>'.e(todo_metadata($task)).'</small></span></label></article>';
    }
    $html.='</div></fieldset><p class="todo-feedback" data-todo-feedback role="status" aria-live="polite"></p>';
    if($editable)$html.='<button class="button secondary btn btn-outline-dark" type="submit" data-todo-retry hidden>'.e(t('Réessayer')).'</button>';
    return $html.'</form></section>';
}
function todo_save_http(): never
{
    header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store, private');
    if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);header('Allow: POST');echo '{}';exit;}
    $user=actor();if(!$user){http_response_code(401);echo json_encode(['error'=>t('Connectez-vous pour enregistrer votre liste de tâches.')]);exit;}
    if((int)($_SERVER['CONTENT_LENGTH']??0)>262144){http_response_code(413);echo '{}';exit;}
    if(!is_string($_POST['token']??null)||!hash_equals(csrf_token(),$_POST['token'])){http_response_code(403);echo json_encode(['error'=>t('Formulaire expiré. Rechargez la page.')]);exit;}
    try{
        $input=json_decode(is_string($_POST['payload']??null)?$_POST['payload']:'',true,32,JSON_THROW_ON_ERROR);
        foreach(['block','index','item'] as $key)if(!is_int($input[$key]??null)||$input[$key]<0)throw new InvalidArgumentException('Requête invalide.');
        if(!is_string($input['share']??null)||strlen($input['share'])>64)throw new InvalidArgumentException('Requête invalide.');
        $state=QuizAttempts::transaction(db(),function()use($input,$user,&$ctx,&$store){
        $ctx=TodoLists::context(db(),$input['block'],$input['index'],$input['item'],$input['share'],$user);
        todo_check_current($ctx,$input);
        TodoLists::validate($ctx['section'],$input);
        $store=TodoLists::store(db(),true);if(!$store)throw new RuntimeException('Stockage indisponible.');
        $state=$store->save($ctx,$input);
        if($ctx['item_id'])todo_refresh_item_progress(db(),$ctx['item_id'],empty($ctx['shared'])?(int)$user['id']:null);
        return $state;
        });
        echo json_encode($state+['message'=>t('Liste enregistrée.')],JSON_THROW_ON_ERROR);
    }catch(DomainException $e){http_response_code(409);echo json_encode(['error'=>t($e->getMessage()),'state'=>isset($ctx,$store)?$store->state($ctx):null,'reload'=>!isset($store)]);}
    catch(InvalidArgumentException|JsonException $e){http_response_code(400);echo json_encode(['error'=>t($e instanceof JsonException?'Requête invalide.':$e->getMessage())]);}
    catch(Throwable $e){error_log('liike todo save: '.get_class($e));http_response_code(503);echo json_encode(['error'=>t('Enregistrement impossible. Votre saisie reste affichée.')]);}
    exit;
}

function todo_check_current(array $ctx,array $input): void
{
    if(($input['scope']??'')!==$ctx['scope']||($input['fingerprint']??'')!==TodoLists::fingerprint($ctx['section']))throw new DomainException('La liste a changé. Rechargez la page avant d’enregistrer.');
}
function todo_state_http(): never
{
    header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store, private');
    if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
    $user=actor();if(!$user){http_response_code(401);echo '{}';exit;}
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    try{
        $ctx=TodoLists::context(db(),(int)($_GET['block']??0),(int)($_GET['index']??0),(int)($_GET['item']??0),(string)($_GET['share']??''),$user);
        todo_check_current($ctx,$_GET);
        $state=TodoLists::store(db())?->state($ctx)??TodoLists::emptyState($ctx);
        echo json_encode((string)$state['revision']===(string)($_GET['revision']??'')?['unchanged'=>true]:$state,JSON_THROW_ON_ERROR);
    }catch(DomainException $e){http_response_code(409);echo json_encode(['error'=>t($e->getMessage()),'reload'=>true]);}
    catch(InvalidArgumentException $e){http_response_code(403);echo json_encode(['error'=>t($e->getMessage()),'reload'=>true]);}
    catch(Throwable $e){error_log('liike todo state: '.get_class($e));http_response_code(503);echo '{}';}
    exit;
}
