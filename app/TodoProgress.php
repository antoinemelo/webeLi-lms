<?php
declare(strict_types=1);
require_once __DIR__.'/TodoLists.php';

/** Load definitions once for a complete pathway; no sidecar is created by reading. */
function todo_page_definitions(PDO $core,array $pageIds): array
{
    $pageIds=array_values(array_unique($pageIds));if(!$pageIds)return [];
    require_once __DIR__.'/Qcm.php';
    $q=$core->prepare("SELECT id,page_id,body FROM page_blocks WHERE type='markdown' AND page_id IN (".implode(',',array_fill(0,count($pageIds),'?')).") AND instr(body,':::todo')>0 ORDER BY position,id");$q->execute(array_values(array_unique($pageIds)));$result=[];
    foreach($q as $block)foreach(Qcm::sections($block['body']) as $section)if($section['type']==='todo')$result[(int)$block['page_id']][]=['block_id'=>(int)$block['id'],'section'=>$section];
    return $result;
}
function todo_item_context(array $item,int $userId,array $definition): array
{
    return $definition+['user_id'=>$userId,'state_user_id'=>!empty($item['todo_shared'])?0:$userId,'generation'=>(int)($item['todo_generation']??0),'shared'=>!empty($item['todo_shared']),'scope'=>TodoLists::scope($item),'item_id'=>(int)$item['id'],'course_id'=>(int)$item['course_id']];
}
function todo_item_complete(PDO $core,array $item,int $userId,?array $definitions=null): ?bool
{
    $definitions??=todo_page_definitions($core,[(int)$item['page_id']]);$lists=$definitions[(int)$item['page_id']]??[];
    if(!$lists)return null;
    $store=TodoLists::store($core);
    foreach($lists as $definition){
        if(!$definition['section']['valid'])return false;
        $ctx=todo_item_context($item,$userId,$definition);$state=$store?->state($ctx)??TodoLists::emptyState($ctx);
        foreach($definition['section']['tasks'] as $key=>$task)if(!($state['tasks'][$key]??$task['done']))return false;
    }
    return true;
}
function todo_mark_pathway_items(PDO $core,array $items,int $userId): array
{
    $definitions=todo_page_definitions($core,array_values(array_unique(array_column($items,'page_id'))));
    foreach($items as &$item){
        $complete=todo_item_complete($core,$item,$userId,$definitions);$item['todo_pending']=$complete===false;
        if($complete===false)$item['completed_at']=null;
    }
    unset($item);return $items;
}
/** Consultation progress follows the actual checklist, including unchecking and shared changes. */
function todo_refresh_item_progress(PDO $core,int $itemId,?int $studentId=null): void
{
    $q=$core->prepare('SELECT * FROM pathway_items WHERE id=?');$q->execute([$itemId]);$item=$q->fetch(PDO::FETCH_ASSOC);
    if(!$item||$item['is_evaluation']||$item['self_evaluation_enabled']||$item['is_controlled_exercise'])return;
    $definitions=todo_page_definitions($core,[(int)$item['page_id']]);if(empty($definitions[$item['page_id']]))return;
    $q=$core->prepare("SELECT e.id,e.student_id FROM enrollments e JOIN users u ON u.id=e.student_id AND u.account_status='active'
        JOIN pathway_items pi ON pi.course_id=e.course_id JOIN courses c ON c.id=e.course_id AND c.archived=0
        WHERE pi.id=? AND e.status='active' AND NOT EXISTS(SELECT 1 FROM pathway_groups g WHERE g.id=pi.group_id AND g.is_visible=0)
        AND (pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=e.student_id)))".($studentId!==null?' AND e.student_id=?':''));
    $q->execute($studentId!==null?[$itemId,$studentId]:[$itemId]);$enrollments=$q->fetchAll(PDO::FETCH_ASSOC);
    $sharedComplete=!empty($item['todo_shared'])?todo_item_complete($core,$item,0,$definitions):null;
    $q=$core->prepare("SELECT 1 FROM page_blocks WHERE page_id=? AND type='submission' LIMIT 1");$q->execute([$item['page_id']]);$hasWork=(bool)$q->fetchColumn();
    foreach($enrollments as $enrollment){
        $complete=$sharedComplete??todo_item_complete($core,$item,(int)$enrollment['student_id'],$definitions);
        if($complete&&$hasWork&&class_exists('WorkSubmission'))$complete=WorkSubmission::summary($core,(int)$enrollment['student_id'],$itemId)['complete'];
        if($complete)$core->prepare('INSERT INTO progress(enrollment_id,pathway_item_id,completed_at,updated_at) VALUES(?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP) ON CONFLICT(enrollment_id,pathway_item_id) DO UPDATE SET completed_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP WHERE progress.completed_at IS NULL')->execute([$enrollment['id'],$itemId]);
        else $core->prepare('UPDATE progress SET completed_at=NULL,updated_at=CURRENT_TIMESTAMP WHERE enrollment_id=? AND pathway_item_id=? AND completed_at IS NOT NULL')->execute([$enrollment['id'],$itemId]);
    }
}

/** Activate sharing by unioning the previous personal states of the newly eligible people. */
function todo_seed_shared(PDO $core,array $oldItem,array $newItem): void
{
    if(empty($newItem['todo_shared'])||!empty($oldItem['todo_shared']))return;
    $definitions=todo_page_definitions($core,[(int)$newItem['page_id']]);$lists=$definitions[$newItem['page_id']]??[];if(!$lists)return;
    $q=$core->prepare("SELECT DISTINCT u.id,u.role FROM users u WHERE u.account_status='active' AND u.login_blocked_at IS NULL AND (u.id=(SELECT teacher_id FROM courses WHERE id=?) OR EXISTS(SELECT 1 FROM course_teachers ct WHERE ct.course_id=? AND ct.teacher_id=u.id) OR EXISTS(SELECT 1 FROM enrollments e WHERE e.course_id=? AND e.student_id=u.id AND e.status='active'))");$q->execute([$newItem['course_id'],$newItem['course_id'],$newItem['course_id']]);$people=[];
    foreach($q as $person){
        if($person['role']==='teacher'){if(teacher_can_access_item($core,(int)$newItem['id'],(int)$person['id']))$people[]=(int)$person['id'];}
        else {try{AdaptiveQcm::context($core,(int)$newItem['id'],(int)$person['id']);$people[]=(int)$person['id'];}catch(InvalidArgumentException){}}
    }
    $store=TodoLists::store($core,true);$db=$store->db;$db->exec('BEGIN IMMEDIATE');
    try{
        foreach($lists as $definition){
            if(!$definition['section']['valid'])continue;$union=[];
            foreach($people as $person){$ctx=todo_item_context($oldItem,$person,$definition);$state=$store->state($ctx);foreach($definition['section']['tasks'] as $key=>$task)if($state['tasks'][$key]??$task['done'])$union[$key]=true;}
            $newCtx=todo_item_context($newItem,0,$definition);
            $db->prepare('DELETE FROM todo_lists WHERE user_id=0 AND block_id=? AND list_key=? AND scope=?')->execute([$definition['block_id'],$definition['section']['key'],$newCtx['scope']]);
            $db->prepare('INSERT INTO todo_lists(user_id,block_id,list_key,scope,item_id,revision) VALUES(0,?,?,?,?,1)')->execute([$definition['block_id'],$definition['section']['key'],$newCtx['scope'],$newItem['id']]);$listId=(int)$db->lastInsertId();
            $insert=$db->prepare('INSERT INTO todo_tasks(list_id,task_key,done,revision) VALUES(?,?,1,1)');foreach($union as $key=>$done)$insert->execute([$listId,$key]);
        }
        $db->exec('COMMIT');
    }catch(Throwable $error){$db->exec('ROLLBACK');throw $error;}
}
