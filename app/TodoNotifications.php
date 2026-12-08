<?php
declare(strict_types=1);

/** In-app reminders use the current page, never a copy per learner or an email queue. */
function todo_notifications(PDO $core,int $userId,bool $includeRead=false): array
{
    try{
        $q=$core->prepare("SELECT * FROM users WHERE id=? AND account_status='active' AND login_blocked_at IS NULL");$q->execute([$userId]);$recipient=$q->fetch(PDO::FETCH_ASSOC);if(!$recipient)return [];
        $store=TodoLists::store($core);$readKeys=[];
        if($store){$read=$store->db->prepare('SELECT token FROM todo_reads WHERE user_id=?');$read->execute([$userId]);$readKeys=array_fill_keys($read->fetchAll(PDO::FETCH_COLUMN),true);}
        $membership=$recipient['role']==='teacher'
            ? '(c.teacher_id=:user OR EXISTS(SELECT 1 FROM course_teachers ct WHERE ct.course_id=c.id AND ct.teacher_id=:user))'
            : "EXISTS(SELECT 1 FROM enrollments e WHERE e.course_id=c.id AND e.student_id=:user AND e.status='active')";
        $q=$core->prepare("SELECT b.id AS block_id,b.body,pi.id AS item_id,c.title AS course_title FROM courses c JOIN pathway_items pi ON pi.course_id=c.id JOIN page_blocks b ON b.page_id=pi.page_id WHERE c.archived=0 AND $membership AND b.type='markdown' AND instr(b.body,':::todo')>0 ORDER BY c.id,pi.position,b.position");$q->execute(['user'=>$userId]);
        $result=[];$today=todo_today();$sections=[];
        foreach($q as $row){
            $sections[$row['block_id']]??=Qcm::sections($row['body']);
            foreach($sections[$row['block_id']] as $section){
                if($section['type']!=='todo'||!$section['valid'])continue;
                $assigned=array_filter($section['tasks'],static fn($task)=>!empty($task['responsible']['login'])&&mb_strtolower($task['responsible']['login'])===mb_strtolower((string)$recipient['login_code'])&&!empty($task['dates']['reminder'])&&$task['dates']['reminder']<=$today);
                if(!$assigned)continue;
                try{$ctx=TodoLists::context($core,(int)$row['block_id'],$section['index'],(int)$row['item_id'],'',$recipient);}
                catch(InvalidArgumentException){continue;}
                $state=$store?->state($ctx)??TodoLists::emptyState($ctx);
                foreach($assigned as $key=>$task){
                    if($state['tasks'][$key]??$task['done'])continue;
                    $token=hash('sha256',implode(':',[$userId,$row['item_id'],$row['block_id'],$section['key'],$key,$task['dates']['reminder'],$ctx['scope']]));
                    if(!$includeRead&&isset($readKeys[$token]))continue;
                    $destination=route($recipient['role']==='teacher'?'teacher-preview-page':'learn',['item'=>$row['item_id']]).'#todo-'.$row['block_id'].'-'.$section['index'];
                    $result[]=['id'=>$token,'block_id'=>(int)$row['block_id'],'item_id'=>(int)$row['item_id'],'course_id'=>$ctx['course_id'],'title'=>t('Rappel').' · '.$task['text'],'course_title'=>$row['course_title'],'href'=>route('todo-reminder',['key'=>$token]),'destination'=>$destination];
                }
            }
        }
        return $result;
    }catch(Throwable $e){error_log('liike todo reminders: '.get_class($e));return [];}
}

function todo_reminder_http(): never
{
    header('Cache-Control: no-store, private');$user=require_actor();$key=$_GET['key']??'';
    if($_SERVER['REQUEST_METHOD']==='GET'&&is_string($key)&&preg_match('/^[a-f0-9]{64}$/D',$key)){
        foreach(todo_notifications(db(),(int)$user['id'],true) as $notice)if(hash_equals($notice['id'],$key)){
            TodoLists::store(db(),true)->db->prepare('INSERT OR IGNORE INTO todo_reads(token,user_id,block_id,item_id) VALUES(?,?,?,?)')->execute([$key,$user['id'],$notice['block_id'],$notice['item_id']]);
            header('Location: '.$notice['destination'],true,303);exit;
        }
    }
    http_response_code(404);echo e(t('Ce rappel n’est plus disponible.'));exit;
}
