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
    foreach(['start'=>'Début','reminder'=>'Rappel','milestone'=>'Jalon'] as $field=>$label)if(!empty($part['dates'][$field]))$labels[]=t($label).' : '.todo_date_label($part['dates'][$field]);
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
    $html=$assets?'':'<link rel="stylesheet" href="assets/todo.css?v=1"><script src="assets/todo.js?v=1" defer></script>';$assets=true;
    if(!$section['valid'])return $html.todo_errors($section);
    $user=function_exists('actor')?actor():null;$editable=!$preview&&$user;$state=TodoLists::emptyState();
    if($editable){
        try{$ctx=TodoLists::context(db(),$blockId,(int)$section['index'],$itemId,$share,$user);$state=TodoLists::store(db())?->state($ctx)??$state;}
        catch(InvalidArgumentException $e){return $html.'<p class="alert alert-warning">'.e(t($e->getMessage())).'</p>';}
        catch(Throwable $e){error_log('liike todo read: '.get_class($e));return $html.'<p class="alert alert-warning">'.e(t('La liste ne peut pas être chargée. Réessayez.')).'</p>';}
    }
    $config=['block'=>$blockId,'index'=>$section['index'],'item'=>$itemId,'share'=>$share,'fingerprint'=>TodoLists::fingerprint($section),'revision'=>$state['revision'],'endpoint'=>route('todo-save'),
        'labels'=>['saved'=>t('Liste enregistrée.'),'saving'=>t('Enregistrement…'),'dirty'=>t('Modifications non enregistrées.'),'error'=>t('Enregistrement impossible. Votre saisie reste affichée.'),'reminder'=>t('Rappel atteint'),'overdue'=>t('Jalon dépassé'),'done'=>t('Terminé')]];
    $html.='<section class="todo-card" id="todo-'.$blockId.'-'.$section['index'].'" data-todo-config="'.e(json_encode($config,JSON_THROW_ON_ERROR)).'"><header><h3>'.e(t('Liste de tâches')).'</h3><span data-todo-count></span></header>';
    $html.='<p class="todo-hint">'.e(t($preview?'Aperçu : aucun enregistrement.':($user?'Votre suivi est personnel. Enregistrez vos modifications avant de quitter la page.':'Connectez-vous pour enregistrer votre liste de tâches.'))).'</p>';
    if(!$user&&!$preview)$html.='<p><a class="btn btn-outline-secondary" href="'.e(route('login')).'">'.e(t('Se connecter')).'</a></p>';
    $html.='<form data-todo-form>'.($editable?csrf_field():'').'<fieldset'.($editable?'':' disabled').'><div class="todo-tasks">';
    foreach($section['parts'] as $part){
        if($part['type']==='heading'){$html.='<div class="todo-category"><h4>'.e($part['text']).'</h4><small>'.e(todo_metadata($part,true)).'</small></div>';continue;}
        $key=$part['key'];$task=$section['tasks'][$key];$done=$state['tasks'][$key]??$task['done'];
        $html.='<article class="todo-task '.todo_status($task['dates'],$done,todo_today()).'" data-todo-task="'.$key.'" data-task-dates="'.e(json_encode($task['dates'],JSON_THROW_ON_ERROR)).'"><label><input type="checkbox" data-todo-done'.($done?' checked':'').'><span><strong>'.e($task['text']).'</strong><small>'.e(todo_metadata($task)).'</small><span class="todo-date-status" data-todo-date-status></span></span></label></article>';
    }
    $html.='</div></fieldset><p class="todo-feedback" data-todo-feedback role="status" aria-live="polite"></p>';
    if($editable)$html.='<button class="button primary btn btn-dark" type="submit">'.e(t('Enregistrer')).'</button>';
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
        $ctx=TodoLists::context(db(),$input['block'],$input['index'],$input['item'],$input['share'],$user);
        TodoLists::validate($ctx['section'],$input);
        $store=TodoLists::store(db(),true);if(!$store)throw new RuntimeException('Stockage indisponible.');
        echo json_encode($store->save($ctx,$input)+['message'=>t('Liste enregistrée.')],JSON_THROW_ON_ERROR);
    }catch(DomainException $e){http_response_code(409);echo json_encode(['error'=>t($e->getMessage())]);}
    catch(InvalidArgumentException|JsonException $e){http_response_code(400);echo json_encode(['error'=>t($e instanceof JsonException?'Requête invalide.':$e->getMessage())]);}
    catch(Throwable $e){error_log('liike todo save: '.get_class($e));http_response_code(503);echo json_encode(['error'=>t('Enregistrement impossible. Votre saisie reste affichée.')]);}
    exit;
}
