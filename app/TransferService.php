<?php

declare(strict_types=1);
require_once __DIR__.'/PathwayEvent.php';
require_once __DIR__.'/ContentBlock.php';
require_once __DIR__.'/CourseIcons.php';

final class TransferException extends RuntimeException {}

function transfer_document(array $document, string $kind): array
{
    $accepted=[$kind];
    if(str_starts_with($kind,'liike.'))$accepted[]='elan.'.substr($kind,6);
    if (!in_array(($document['format'] ?? ''),$accepted,true) || ($document['version'] ?? null) !== 1) {
        throw new TransferException('Format de fichier incompatible ou version non prise en charge.');
    }
    return $document;
}

function export_page_document(PDO $pdo, int $pageId, int $teacherId, ?string $publicRoot = null): array
{
    $query=$pdo->prepare('SELECT * FROM pages WHERE id=?'); $query->execute([$pageId]);
    $page=$query->fetch(PDO::FETCH_ASSOC); if(!$page||!teacher_can_access_page($pdo,$pageId,$teacherId))throw new TransferException('Page introuvable.');
    $blocks=$pdo->prepare('SELECT type,body,caption,position,submission_mode,submission_required,image_alt,embed_kind,embed_height FROM page_blocks WHERE page_id=? ORDER BY position'); $blocks->execute([$pageId]);
    $tags=$pdo->prepare('SELECT t.name,t.color FROM tags t JOIN page_tags pt ON pt.tag_id=t.id WHERE pt.page_id=? ORDER BY t.name'); $tags->execute([$pageId]);
    $objectives=$pdo->prepare('SELECT title,description,position FROM page_objectives WHERE page_id=? ORDER BY position,id'); $objectives->execute([$pageId]);
    $exportedBlocks=$blocks->fetchAll(PDO::FETCH_ASSOC);
    if($publicRoot){foreach($exportedBlocks as &$block){$body=(string)$block['body'];if(in_array($block['type'],['image','file'],true)&&str_starts_with($body,'uploads/')){$path=ContentBlock::localFile($body,$publicRoot);if($path!==null&&filesize($path)!==false&&filesize($path)<=10*1024*1024){$data=file_get_contents($path);if($data!==false)$block['embedded_file']=['filename'=>basename($path),'mime'=>(string)(mime_content_type($path)?:'application/octet-stream'),'data_base64'=>base64_encode($data)];}}}unset($block);}
    return ['format'=>'liike.page','version'=>1,'exported_at'=>gmdate(DATE_ATOM),'page'=>[
        'reference'=>$page['reference'],'title'=>$page['title'],'summary'=>$page['summary'],'status'=>$page['status'],
        'estimated_minutes'=>(int)$page['estimated_minutes'],'blocks'=>$exportedBlocks,'tags'=>$tags->fetchAll(PDO::FETCH_ASSOC),'objectives'=>$objectives->fetchAll(PDO::FETCH_ASSOC),
    ]];
}

function import_page_document(PDO $pdo, array $document, int $teacherId, string $mode, ?string $publicRoot = null): int
{
    transfer_document($document,'liike.page'); $page=$document['page']??null;
    if(!is_array($page))throw new TransferException('La page est absente du fichier.');
    $reference=trim((string)($page['reference']??'')); $title=trim((string)($page['title']??''));
    if($reference===''||$title==='')throw new TransferException('La référence et le titre de la page sont requis.');
    $blocks=$page['blocks']??[]; $tags=$page['tags']??[]; $objectives=$page['objectives']??[];
    if(!is_array($blocks)||count($blocks)>100||!is_array($tags)||count($tags)>100||!is_array($objectives)||count($objectives)>50)throw new TransferException('Le contenu de la page dépasse les limites acceptées.');
    $blocks=array_values($blocks);$extensions=[];$attachmentBytes=0;
    foreach($blocks as $index=>$block){
        if(!is_array($block)||!in_array($block['type']??'', ['markdown','image','file','iframe','submission'],true))throw new TransferException('Un bloc de page est invalide.');
        if(!is_string($block['body']??''))throw new TransferException('Un bloc de page est invalide.');
        if(isset($block['image_alt'])&&mb_strlen((string)$block['image_alt'])>512)throw new TransferException('La description alternative est limitée à 512 caractères.');
        if(!in_array($block['embed_kind']??'auto',['auto','media','integration'],true)||isset($block['embed_height'])&&(!is_int($block['embed_height'])||$block['embed_height']<100||$block['embed_height']>2000))throw new TransferException('Un bloc de page est invalide.');
        if(isset($block['embedded_file'])){
            if(!in_array($block['type'],['image','file'],true))throw new TransferException('Ce type de bloc ne permet pas l’import de fichier.');
            $embedded=$block['embedded_file'];
            $encoded=is_array($embedded)?($embedded['data_base64']??null):null;
            $decoded=is_string($encoded)&&strlen($encoded)<=14*1024*1024?base64_decode($encoded,true):false;
            if($decoded===false||strlen($decoded)>10*1024*1024||($attachmentBytes+=strlen($decoded))>25*1024*1024)throw new TransferException('Une pièce jointe intégrée est invalide ou dépasse 10 Mo.');
            try{$extensions[$index]=ContentBlock::uploadExtension($block['type'],(string)($embedded['filename']??''),$block['type']==='image'?@getimagesizefromstring($decoded):false);}
            catch(InvalidArgumentException $error){throw new TransferException($error->getMessage(),0,$error);}
        }
        if(in_array($block['type'],['image','file'],true)&&(!isset($block['embedded_file'])||$publicRoot===null)){
            $source=(string)($block['body']??'');
            if(!ContentBlock::localSource($source)&&!ContentBlock::validAddress($source))throw new TransferException('Saisissez une adresse http(s) valide.');
        }
        if($block['type']==='iframe'&&!Embed::parse((string)($block['body']??'')))throw new TransferException('Intégration invalide : collez une URL http(s) ou un code iframe complet.');
    }
    foreach($objectives as $objective)if(!is_array($objective)||trim((string)($objective['title']??''))==='')throw new TransferException('Un objectif de page est invalide.');

    $existingQuery=$pdo->prepare('SELECT * FROM pages WHERE reference=?'); $existingQuery->execute([$reference]); $existing=$existingQuery->fetch(PDO::FETCH_ASSOC);
    $overwrite=$mode==='overwrite';
    if($existing&&$overwrite&&(int)$existing['owner_id']!==$teacherId)throw new TransferException('Cette référence de page appartient à un autre enseignant.');
    if($overwrite && !$existing)$existing=null;

    $createdFiles=[];
    $ownTransaction=!$pdo->inTransaction();
    if($ownTransaction)$pdo->beginTransaction();
    try{
        if($overwrite && $existing){
            $pageId=(int)$existing['id'];
            $pdo->prepare("UPDATE pages SET title=?,summary=?,status=?,estimated_minutes=?,updated_by=?,updated_at=strftime('%Y-%m-%d %H:%M:%f','now') WHERE id=?")
                ->execute([$title,trim((string)($page['summary']??'')),($page['status']??'draft')==='ready'?'ready':'draft',max(1,(int)($page['estimated_minutes']??15)),$teacherId,$pageId]);
            $pdo->prepare('DELETE FROM page_blocks WHERE page_id=?')->execute([$pageId]);
            $pdo->prepare('DELETE FROM page_tags WHERE page_id=?')->execute([$pageId]);
            $pdo->prepare('DELETE FROM page_objectives WHERE page_id=?')->execute([$pageId]);
        }else{
            $newReference=$overwrite?$reference:new_entity_reference('PAGE');
            $importTitle=$overwrite?$title:$title.' · import';
            $pdo->prepare('INSERT INTO pages(reference,title,summary,status,estimated_minutes,owner_id,updated_by) VALUES(?,?,?,?,?,?,?)')
                ->execute([$newReference,$importTitle,trim((string)($page['summary']??'')),($page['status']??'draft')==='ready'?'ready':'draft',max(1,(int)($page['estimated_minutes']??15)),$teacherId,$teacherId]);
            $pageId=(int)$pdo->lastInsertId();
        }
        $insertBlock=$pdo->prepare('INSERT INTO page_blocks(page_id,type,body,caption,position,submission_mode,submission_required,image_alt,embed_kind,embed_height) VALUES(?,?,?,?,?,?,?,?,?,?)');
        foreach(array_values($blocks) as $index=>$block){$body=(string)($block['body']??'');if(isset($block['embedded_file'])&&$publicRoot){$embedded=$block['embedded_file'];$decoded=base64_decode((string)$embedded['data_base64'],true);$stem=preg_replace('/[^A-Za-z0-9_-]/','-',pathinfo((string)($embedded['filename']??'fichier'),PATHINFO_FILENAME))?:'fichier';$safe=substr($stem,0,80).'-'.bin2hex(random_bytes(16)).'.'.$extensions[$index];$uploadDir=rtrim($publicRoot,'/').'/uploads';if(!is_dir($uploadDir)&&!mkdir($uploadDir,0775,true)&&!is_dir($uploadDir))throw new TransferException('Le dossier des fichiers importés ne peut pas être créé.');$createdFiles[]=$uploadDir.'/'.$safe;if(file_put_contents($uploadDir.'/'.$safe,$decoded,LOCK_EX)!==strlen($decoded))throw new TransferException('Une pièce jointe ne peut pas être importée.');$body='uploads/'.$safe;}$insertBlock->execute([$pageId,$block['type'],$body,trim((string)($block['caption']??'')),$index+1,in_array($block['submission_mode']??'link',WorkSubmission::MODES,true)?($block['submission_mode']??'link'):'link',(int)(bool)($block['submission_required']??true),$block['image_alt']??null,$block['embed_kind']??'auto',$block['embed_height']??null]);}
        $findTag=$pdo->prepare('SELECT id FROM tags WHERE name=?'); $insertTag=$pdo->prepare('INSERT INTO tags(name,color) VALUES(?,?)'); $linkTag=$pdo->prepare('INSERT OR IGNORE INTO page_tags(page_id,tag_id) VALUES(?,?)');
        foreach($tags as $tag){
            if(!is_array($tag)||trim((string)($tag['name']??''))==='')continue;
            $name=trim((string)$tag['name']); $findTag->execute([$name]); $tagId=$findTag->fetchColumn();
            if($tagId===false){$insertTag->execute([$name,trim((string)($tag['color']??''))?:'#e8e5ff']);$tagId=$pdo->lastInsertId();}
            $linkTag->execute([$pageId,(int)$tagId]);
        }
        $insertObjective=$pdo->prepare('INSERT INTO page_objectives(page_id,title,description,position) VALUES(?,?,?,?)');$seenObjectives=[];
        foreach(array_values($objectives) as $index=>$objective){$name=trim((string)$objective['title']);$key=mb_strtolower($name,'UTF-8');if(isset($seenObjectives[$key]))continue;$seenObjectives[$key]=true;$insertObjective->execute([$pageId,$name,trim((string)($objective['description']??'')),$index+1]);}
        Qcm::syncPageTag($pdo,$pageId);
        WorkSubmission::reconcilePage($pdo,$pageId);
        if($ownTransaction)$pdo->commit(); return $pageId;
    }catch(Throwable $exception){if($ownTransaction&&$pdo->inTransaction())$pdo->rollBack();foreach($createdFiles as $file)if(is_file($file))unlink($file);throw $exception;}
}

function export_course_document(PDO $pdo, int $courseId, int $teacherId, bool $includeOptions): array
{
    $query=$pdo->prepare('SELECT * FROM courses WHERE id=?');$query->execute([$courseId]);$course=$query->fetch(PDO::FETCH_ASSOC);
    if(!$course||!teacher_can_access_course($pdo,$courseId,$teacherId))throw new TransferException('Parcours introuvable.');
    $itemsQuery=$pdo->prepare('SELECT pi.*,p.reference AS page_reference,p.title AS page_title FROM pathway_items pi JOIN pages p ON p.id=pi.page_id WHERE pi.course_id=? ORDER BY pi.position');$itemsQuery->execute([$courseId]);
    $items=[];
    foreach(teacher_filter_pathway_items($pdo,$itemsQuery->fetchAll(PDO::FETCH_ASSOC),$teacherId) as $item){
        $exported=['todo_shared'=>(bool)($item['todo_shared']??0),'group'=>$item['group_id']===null?null:(string)$item['group_id'],'page_reference'=>$item['page_reference'],'page_title'=>$item['page_title'],'position'=>(int)$item['position'],'deadline'=>$item['deadline'],'event'=>isset($item['event_data'])?json_decode($item['event_data'],true):null,'is_evaluation'=>(bool)$item['is_evaluation'],'is_controlled_exercise'=>(int)($item['is_controlled_exercise']??0),'self_evaluation_enabled'=>(bool)($item['self_evaluation_enabled']??1),'self_evaluation_binary'=>(bool)($item['self_evaluation_binary']??0),'evaluation_weight'=>(float)($item['evaluation_weight']??1),'instructions'=>$item['instructions'],'access_mode'=>$item['access_mode'],'framework_tracking_enabled'=>(bool)($item['framework_tracking_enabled']??1)];
        if($includeOptions){
            $skills=$pdo->prepare('SELECT s.code FROM course_skills s JOIN item_skills i ON i.skill_id=s.id WHERE i.pathway_item_id=? ORDER BY s.position');$skills->execute([$item['id']]);
            $exported['skills']=!empty($item['event_data'])||!empty($item['self_evaluation_binary'])?[]:$skills->fetchAll(PDO::FETCH_COLUMN);
        }
        $items[]=$exported;
    }
    $options=null;
    if($includeOptions){
        $skills=$pdo->prepare('SELECT code,title,description,position FROM course_skills WHERE course_id=? ORDER BY position,id');$skills->execute([$courseId]);
        $rewards=$pdo->prepare('SELECT name,icon,color,default_points,active FROM reward_types WHERE course_id=? ORDER BY id');$rewards->execute([$courseId]);
        $options=['skills'=>$skills->fetchAll(PDO::FETCH_ASSOC),'rewards'=>$rewards->fetchAll(PDO::FETCH_ASSOC)];
    }
    return ['format'=>'liike.pathway','version'=>1,'exported_at'=>gmdate(DATE_ATOM),'includes_options'=>$includeOptions,'course'=>[
        'reference'=>$course['reference'],'title'=>$course['title'],'code'=>$course['code'],'description'=>$course['description'],'accent'=>$course['accent'],'icon'=>$course['icon'],
    ],'groups'=>array_map(static fn(array $group):array=>['key'=>(string)$group['id'],'title'=>$group['title'],'position'=>(int)$group['position'],'is_visible'=>(bool)$group['is_visible']],pathway_groups($pdo,$courseId)),'items'=>$items,'options'=>$options];
}

function import_course_document(PDO $pdo, array $document, int $teacherId, string $mode, bool $resetDeadlines): int
{
    transfer_document($document,'liike.pathway');$course=$document['course']??null;$items=$document['items']??null;
    if(!is_array($course)||!is_array($items)||count($items)>500)throw new TransferException('Le parcours ou ses étapes sont invalides.');
    $icon=$course['icon']??null;
    if($icon!==null && $icon!=='' && (!is_string($icon)||!isset(course_icon_catalog()[$icon])))throw new TransferException('Choisissez une icône du catalogue.');
    $reference=trim((string)($course['reference']??''));$title=trim((string)($course['title']??''));if($reference===''||$title==='')throw new TransferException('La référence et le titre du parcours sont requis.');
    $groups=$document['groups']??[];$groupDefinitions=[];
    if(!is_array($groups)||count($groups)>500)throw new TransferException('Les regroupements du parcours sont invalides.');
    foreach($groups as $group){
        if(!is_array($group)||!is_string($group['title']??null)||!is_scalar($group['key']??null))throw new TransferException('Les regroupements du parcours sont invalides.');
        $key=(string)$group['key'];$groupTitle=trim($group['title']);
        if($key===''||isset($groupDefinitions[$key])||$groupTitle===''||mb_strlen($groupTitle)>120)throw new TransferException('Les regroupements du parcours sont invalides.');
        $position=$group['position']??count($items)+count($groupDefinitions)+1;
        if(!is_int($position)||$position<1||$position>1000)throw new TransferException('Les regroupements du parcours sont invalides.');
        $visible=array_key_exists('is_visible',$group)?$group['is_visible']:true;
        if(!is_bool($visible))throw new TransferException('La visibilité du regroupement est invalide.');
        $groupDefinitions[$key]=['title'=>$groupTitle,'position'=>$position,'is_visible'=>$visible?1:0];
    }
    $closed=[];$previous=null;
    foreach($items as $item){
        if(!is_array($item)||(!is_null($item['group']??null)&&!is_scalar($item['group'])))throw new TransferException('Les regroupements du parcours sont invalides.');
        $key=isset($item['group'])?(string)$item['group']:null;
        if($key!==null&&!isset($groupDefinitions[$key]))throw new TransferException('Les regroupements du parcours sont invalides.');
        if($key!==$previous){if($key!==null&&isset($closed[$key]))throw new TransferException('Les regroupements du parcours sont invalides.');if($previous!==null)$closed[$previous]=true;$previous=$key;}
    }
    $pageLookup=$pdo->prepare('SELECT id FROM pages WHERE reference=?');$resolvedPages=[];$missing=[];
    foreach($items as $index=>$item){
        if(!is_array($item)||trim((string)($item['page_reference']??''))==='')throw new TransferException('Une étape ne contient pas de référence de page.');
        $pageReference=trim((string)$item['page_reference']);$pageLookup->execute([$pageReference]);$pageId=$pageLookup->fetchColumn();
        if($pageId===false||!teacher_can_access_page($pdo,(int)$pageId,$teacherId))$missing[]=$pageReference;else $resolvedPages[$index]=(int)$pageId;
    }
    if($missing)throw new TransferException('Import arrêté : page(s) absente(s) de la bibliothèque : '.implode(', ',array_unique($missing)).'.');
    $options=is_array($document['options']??null)?$document['options']:['skills'=>[],'rewards'=>[]];
    foreach(['skills','rewards'] as $key)if(!is_array($options[$key]??[]))throw new TransferException('Les options du parcours sont invalides.');

    $existingQuery=$pdo->prepare('SELECT * FROM courses WHERE reference=?');$existingQuery->execute([$reference]);$existing=$existingQuery->fetch(PDO::FETCH_ASSOC);
    $overwrite=$mode==='overwrite';
    if($existing&&$overwrite&&(int)$existing['teacher_id']!==$teacherId)throw new TransferException('Cette référence de parcours appartient à un autre enseignant.');
    $pdo->beginTransaction();
    try{
        if($overwrite && $existing){
            $courseId=(int)$existing['id'];
            $pdo->prepare("DELETE FROM edit_locks WHERE entity_type='pathway_item' AND entity_id IN (SELECT id FROM pathway_items WHERE course_id=?)")->execute([$courseId]);
            $pdo->prepare('DELETE FROM pathway_items WHERE course_id=?')->execute([$courseId]);
            $pdo->prepare('DELETE FROM pathway_groups WHERE course_id=?')->execute([$courseId]);
            $pdo->prepare('DELETE FROM course_skills WHERE course_id=?')->execute([$courseId]);
            $pdo->prepare('DELETE FROM reward_types WHERE course_id=?')->execute([$courseId]);
            $pdo->prepare('UPDATE courses SET title=?,description=?,accent=?,icon=COALESCE(?,icon),archived=0 WHERE id=?')->execute([$title,(string)($course['description']??''),trim((string)($course['accent']??''))?:'#6d5dfc',$icon,$courseId]);
        }else{
            $newReference=$overwrite?$reference:new_entity_reference('COURSE');$sourceCode=trim((string)($course['code']??'COURS'));
            $newCode=unique_course_code($pdo,$sourceCode);$importTitle=$overwrite?$title:$title.' · import';
            $pdo->prepare('INSERT INTO courses(reference,title,code,description,teacher_id,accent,icon,archived) VALUES(?,?,?,?,?,?,?,0)')->execute([$newReference,$importTitle,$newCode,(string)($course['description']??''),$teacherId,trim((string)($course['accent']??''))?:'#6d5dfc',$icon??'']);
            $courseId=(int)$pdo->lastInsertId();
        }
        $groupMap=[];$insertGroup=$pdo->prepare('INSERT INTO pathway_groups(course_id,title,position,is_visible) VALUES(?,?,?,?)');
        foreach($groupDefinitions as $key=>$definition){$insertGroup->execute([$courseId,$definition['title'],$definition['position'],$definition['is_visible']]);$groupMap[$key]=(int)$pdo->lastInsertId();}
        $skillMap=[];$insertSkill=$pdo->prepare('INSERT INTO course_skills(course_id,code,title,description,position) VALUES(?,?,?,?,?)');
        foreach($options['skills']??[] as $index=>$skill){if(!is_array($skill)||trim((string)($skill['code']??''))===''||trim((string)($skill['title']??''))==='')continue;$code=strtoupper(trim((string)$skill['code']));$insertSkill->execute([$courseId,$code,trim((string)$skill['title']),(string)($skill['description']??''),(int)($skill['position']??$index+1)]);$skillMap[$code]=(int)$pdo->lastInsertId();}
        $insertReward=$pdo->prepare('INSERT INTO reward_types(course_id,name,icon,color,default_points,active) VALUES(?,?,?,?,?,?)');
        foreach($options['rewards']??[] as $reward){if(!is_array($reward)||trim((string)($reward['name']??''))==='')continue;$insertReward->execute([$courseId,trim((string)$reward['name']),trim((string)($reward['icon']??''))?:'✨',trim((string)($reward['color']??''))?:'#6d5dfc',normalize_reward_points($reward['default_points']??1),!empty($reward['active'])?1:0]);}
        $insertItem=$pdo->prepare('INSERT INTO pathway_items(course_id,page_id,position,deadline,is_evaluation,self_evaluation_enabled,evaluation_weight,instructions,access_mode,framework_tracking_enabled,event_data,group_id,is_controlled_exercise,self_evaluation_binary,todo_shared) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');$linkSkill=$pdo->prepare('INSERT INTO item_skills(pathway_item_id,skill_id) VALUES(?,?)');
        foreach(array_values($items) as $index=>$item){$accessMode=in_array($item['access_mode']??'all',['all','restricted','none'],true)?(string)$item['access_mode']:'all';$frameworkTracking=$accessMode!=='none'||!array_key_exists('framework_tracking_enabled',$item)||!empty($item['framework_tracking_enabled']);$eventData=null;
            if(isset($item['event'])){
                if(!is_array($item['event']))throw new TransferException('Les données de l’événement sont invalides.');
                try{$eventData=json_encode(pathway_event_normalize($item['event']),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}catch(InvalidArgumentException $exception){throw new TransferException($exception->getMessage());}
            }
            $isEvaluation=$eventData===null&&!empty($item['is_evaluation']);$controlled=$eventData===null&&!$isEvaluation&&!empty($item['is_controlled_exercise']);$selfEvaluation=$eventData===null&&!$isEvaluation&&!$controlled&&(!array_key_exists('self_evaluation_enabled',$item)||!empty($item['self_evaluation_enabled']));$weight=normalize_evaluation_weight($item['evaluation_weight']??1);if($isEvaluation&&$weight===null)throw new TransferException('La pondération d’une évaluation est invalide.');$insertItem->execute([$courseId,$resolvedPages[$index],$index+1,$resetDeadlines?null:(trim((string)($item['deadline']??''))?:null),$isEvaluation?1:0,$selfEvaluation?1:0,$isEvaluation?$weight:1,(string)($item['instructions']??''),$accessMode,$frameworkTracking?1:0,$eventData,isset($item['group'])?$groupMap[(string)$item['group']]:null,(int)$controlled,(int)($selfEvaluation&&!empty($item['self_evaluation_binary'])),(int)!empty($item['todo_shared'])]);$itemId=(int)$pdo->lastInsertId();foreach(($eventData!==null||($selfEvaluation&&!empty($item['self_evaluation_binary']))?[]:(array)($item['skills']??[])) as $code)if(isset($skillMap[strtoupper((string)$code)]))$linkSkill->execute([$itemId,$skillMap[strtoupper((string)$code)]]);}
        $pdo->commit();return $courseId;
    }catch(Throwable $exception){if($pdo->inTransaction())$pdo->rollBack();throw $exception;}
}

function export_students_document(PDO $pdo, int $teacherId): array
{
    $query=$pdo->prepare("SELECT DISTINCT u.* FROM users u JOIN enrollments e ON e.student_id=u.id JOIN courses c ON c.id=e.course_id WHERE u.role='student' AND c.teacher_id=? ORDER BY u.last_name,u.first_name");$query->execute([$teacherId]);$students=[];
    $courses=$pdo->prepare('SELECT c.reference,e.status FROM enrollments e JOIN courses c ON c.id=e.course_id WHERE e.student_id=? AND c.teacher_id=? ORDER BY c.title');
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $student){$courses->execute([$student['id'],$teacherId]);$students[]=['first_name'=>$student['first_name'],'last_name'=>$student['last_name'],'email'=>$student['email'],'class_group'=>$student['class_group'],'phone'=>$student['phone'],'login_code'=>$student['login_code'],'language'=>normalize_language((string)($student['language']??'')),'courses'=>$courses->fetchAll(PDO::FETCH_ASSOC)];}
    return ['format'=>'liike.students','version'=>1,'exported_at'=>gmdate(DATE_ATOM),'students'=>$students];
}

function validate_students_document(PDO $pdo, array $document, int $teacherId): array
{
    transfer_document($document,'liike.students');$students=$document['students']??null;if(!is_array($students)||count($students)>500)throw new TransferException('La liste des apprenants est invalide ou trop volumineuse.');
    $courseLookup=$pdo->prepare('SELECT id FROM courses WHERE reference=? AND teacher_id=?');$validated=[];$emails=[];
    foreach($students as $student){
        if(!is_array($student))throw new TransferException('Une fiche apprenant est invalide.');$first=trim((string)($student['first_name']??''));$last=mb_strtoupper(trim((string)($student['last_name']??'')),'UTF-8');$email=mb_strtolower(trim((string)($student['email']??'')),'UTF-8');
        if(mb_strlen(preg_replace('/\s+/u','',$first)??'')<2||mb_strlen(preg_replace('/\s+/u','',$last)??'')<3||!filter_var($email,FILTER_VALIDATE_EMAIL)||isset($emails[$email]))throw new TransferException('Une fiche apprenant contient un nom ou un courriel invalide ou dupliqué.');$emails[$email]=true;
        $resolved=[];foreach((array)($student['courses']??[]) as $course){if(!is_array($course)||trim((string)($course['reference']??''))==='')throw new TransferException('Une inscription de cours est invalide.');$courseLookup->execute([trim((string)$course['reference']),$teacherId]);$courseId=$courseLookup->fetchColumn();if($courseId===false)throw new TransferException('Import arrêté : parcours absent : '.trim((string)$course['reference']).'.');$resolved[]=['id'=>(int)$courseId,'status'=>($course['status']??'active')==='archived'?'archived':'active'];}
        $student['first_name']=$first;$student['last_name']=$last;$student['email']=$email;$student['language']=normalize_language((string)($student['language']??''));$student['resolved_courses']=$resolved;$validated[]=$student;
    }
    return $validated;
}

function import_students_document(PDO $pdo, array $document, int $teacherId, string $mode, bool $requireEmailVerification=true): array
{
    $students=validate_students_document($pdo,$document,$teacherId);$newUsers=[];$activated=0;$pdo->beginTransaction();
    try{
        $find=$pdo->prepare('SELECT * FROM users WHERE lower(email)=?');$update=$pdo->prepare('UPDATE users SET name=?,first_name=?,last_name=?,initials=?,class_group=?,language=COALESCE(?,language) WHERE id=? AND role=?');
        $insert=$pdo->prepare("INSERT INTO users(name,first_name,last_name,email,role,initials,color,class_group,phone,login_code,language,account_status,created_at,managed_by) VALUES(?,?,?,?,'student',?,?,?,?,?,?,?,CURRENT_TIMESTAMP,?)");
        $activate=$pdo->prepare("UPDATE users SET account_status='active',email_verified_at=NULL,verification_token_hash=NULL,verification_expires_at=NULL WHERE id=? AND role='student' AND account_status='pending' AND managed_by=?");
        $deleteVerification=$pdo->prepare("DELETE FROM notification_outbox WHERE event='account.verification' AND recipient=?");
        foreach($students as $student){$find->execute([$student['email']]);$existing=$find->fetch(PDO::FETCH_ASSOC);if($existing&&$existing['role']!=='student')throw new TransferException('Le courriel '.$student['email'].' appartient à un enseignant.');$compactLast=preg_replace('/\s+/u','',$student['last_name'])??'';$initials=mb_strtoupper(mb_substr($student['first_name'],0,1).mb_substr($compactLast,0,1),'UTF-8');
            if($existing){$studentId=(int)$existing['id'];$update->execute([$student['first_name'].' '.$student['last_name'],$student['first_name'],$student['last_name'],$initials,trim((string)($student['class_group']??'')),$student['language'],$studentId,'student']);if(!$requireEmailVerification){$activate->execute([$studentId,$teacherId]);if($activate->rowCount()===1){$deleteVerification->execute([$student['email']]);$activated++;}}}
            else{$base=trim((string)($student['login_code']??''))?:student_code($student['first_name'],$student['last_name']);$code=unique_login_code($base,true);$colors=['#ef6a8a','#2da58d','#e49b35','#4178d0','#7f62d9'];$status=$requireEmailVerification?'pending':'active';$insert->execute([$student['first_name'].' '.$student['last_name'],$student['first_name'],$student['last_name'],$student['email'],$initials,$colors[abs(crc32($student['email']))%count($colors)],trim((string)($student['class_group']??'')),trim((string)($student['phone']??''))?:null,$code,$student['language'],$status,$teacherId]);$studentId=(int)$pdo->lastInsertId();$newUsers[]=['id'=>$studentId,'email'=>$student['email'],'first_name'=>$student['first_name'],'code'=>$code,'language'=>$student['language']];if(!$requireEmailVerification)$activated++;}
            if($mode==='overwrite'){$delete=$pdo->prepare('DELETE FROM enrollments WHERE student_id=? AND course_id IN (SELECT id FROM courses WHERE teacher_id=?)');$delete->execute([$studentId,$teacherId]);}
            $enroll=$pdo->prepare("INSERT INTO enrollments(course_id,student_id,status,archived_at) VALUES(?,?,?,CASE WHEN ?='archived' THEN CURRENT_TIMESTAMP ELSE NULL END) ON CONFLICT(course_id,student_id) DO UPDATE SET status=excluded.status,archived_at=excluded.archived_at");foreach($student['resolved_courses'] as $course)$enroll->execute([$course['id'],$studentId,$course['status'],$course['status']]);
        }
        $pdo->commit();return ['processed'=>count($students),'created'=>$newUsers,'activated'=>$activated];
    }catch(Throwable $exception){if($pdo->inTransaction())$pdo->rollBack();throw $exception;}
}
