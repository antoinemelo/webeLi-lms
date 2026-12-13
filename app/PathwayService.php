<?php

declare(strict_types=1);
require_once __DIR__.'/CourseIcons.php';

/** Course ordering is navigation metadata, never a reason to block opening a page. */
function record_course_access(PDO $pdo,int $userId,array $course,array $courses,int $accessedAt): void
{
    $last=(int)($course['last_accessed_at']??0);$latest=0;
    foreach($courses as $candidate)$latest=max($latest,(int)($candidate['last_accessed_at']??0));
    if($last===$latest&&$last>=$accessedAt-60000)return;
    $timeout=(int)$pdo->query('PRAGMA busy_timeout')->fetchColumn();
    try{
        $pdo->exec('PRAGMA busy_timeout=0');
        $pdo->prepare('INSERT INTO course_accesses(user_id,course_id,last_accessed_at) VALUES(?,?,?) ON CONFLICT(user_id,course_id) DO UPDATE SET last_accessed_at=excluded.last_accessed_at WHERE excluded.last_accessed_at>course_accesses.last_accessed_at')
            ->execute([$userId,$course['id'],$accessedAt]);
    }catch(PDOException $error){
        if(!in_array(((int)($error->errorInfo[1]??0))&255,[5,6],true))throw $error;
    }finally{$pdo->exec('PRAGMA busy_timeout='.$timeout);}
}
require_once __DIR__.'/PathwayEvent.php';
require_once __DIR__.'/PathwayGroups.php';
require_once __DIR__.'/TodoProgress.php';

/** Update one library label without resubmitting the page's blocks or settings. */
function library_update_page_field(PDO $pdo,int $pageId,int $teacherId,string $field,string $value,int $revision): array
{
    $value=trim($value);
    if(!in_array($field,['title','summary'],true)||($field==='title'&&$value===''))return ['status'=>'invalid'];
    $pdo->exec('BEGIN IMMEDIATE');
    try{
        $teacher=$pdo->prepare("SELECT 1 FROM users WHERE id=? AND role='teacher' AND account_status='active'");
        $teacher->execute([$teacherId]);$allowed=(bool)$teacher->fetchColumn();$teacher->closeCursor();
        if(!$allowed||!teacher_can_access_page($pdo,$pageId,$teacherId))$result=['status'=>'forbidden'];
        else{
            $query=$pdo->prepare('SELECT title,summary,revision FROM pages WHERE id=?');$query->execute([$pageId]);
            $page=$query->fetch(PDO::FETCH_ASSOC);$query->closeCursor();
            if((int)$page['revision']!==$revision)$result=['status'=>'conflict'];
            elseif($page[$field]===$value)$result=['status'=>'saved','value'=>$value,'revision'=>$revision];
            else{
                $alreadyHeld=edit_lock_allows($pdo,'page_metadata',$pageId,$teacherId);
                if(!edit_lock_claim_for_save($pdo,'page_metadata',$pageId,$teacherId))$result=['status'=>'conflict'];
                else{
                    // The column comes exclusively from the allowlist above.
                    $update=$pdo->prepare("UPDATE pages SET $field=?,revision=revision+1,updated_by=?,updated_at=strftime('%Y-%m-%d %H:%M:%f','now') WHERE id=? AND revision=?");
                    $update->execute([$value,$teacherId,$pageId,$revision]);
                    $result=['status'=>'saved','value'=>$value,'revision'=>$revision+1];
                    if(!$alreadyHeld)release_edit_locks($pdo,$teacherId,'page_metadata',$pageId);
                }
            }
        }
        $pdo->exec('COMMIT');
        return $result;
    }catch(Throwable $exception){$pdo->exec('ROLLBACK');throw $exception;}
}

function page_pathway_return_course(PDO $pdo,int $pageId,int $teacherId,int $courseId): ?int
{
    if($pageId<1||$courseId<1||!teacher_can_access_course($pdo,$courseId,$teacherId))return null;
    $query=$pdo->prepare('SELECT 1 FROM pathway_items pi JOIN courses c ON c.id=pi.course_id WHERE pi.page_id=? AND pi.course_id=? AND c.archived=0 LIMIT 1');
    $query->execute([$pageId,$courseId]);
    return $query->fetchColumn()?$courseId:null;
}

/**
 * Adds the pedagogical number shown in the interface without changing the
 * technical position used to preserve and edit the complete pathway order.
 * Items hidden from every student keep their place but receive no number.
 */
function number_pathway_items_for_display(array $items): array
{
    $displayPosition=0;
    foreach($items as &$item){
        $item['display_position']=(string)($item['access_mode']??'all')==='none'?null:++$displayPosition;
    }
    unset($item);
    return $items;
}

/** Pick a pending highlight only from the steps already visible to this viewer. */
function visible_featured_item(array $visibleItems, int $featuredId): ?array
{
    if (!$featuredId) return null;
    foreach ($visibleItems as $item) {
        if ((int)$item['id'] === $featuredId && empty($item['completed_at']) && empty($item['teacher_validated_at'])) {
            return $item;
        }
    }
    return null;
}

/** The caller supplies only steps accessible to this learner, in pathway order. */
function student_next_pathway_item(array $visibleItems,?DateTimeImmutable $now=null): ?array
{
    $zone=new DateTimeZone('Europe/Zurich');
    $today=($now??new DateTimeImmutable('now',$zone))->setTimezone($zone)->format('Y-m-d');
    $upcoming=null;$upcomingDate=null;$unfinished=null;
    foreach($visibleItems as $item){
        if($unfinished===null&&empty($item['completed_at']))$unfinished=$item;
        $deadline=$item['deadline']??null;
        if(!is_string($deadline)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$deadline)||$deadline<$today)continue;
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$deadline,$zone);
        if(!$date||$date->format('Y-m-d')!==$deadline)continue;
        // Keep the first step in pathway order when several share a date.
        if($upcomingDate===null||$deadline<$upcomingDate){$upcoming=$item;$upcomingDate=$deadline;}
    }
    return $upcoming??$unfinished??($visibleItems[array_key_last($visibleItems)]??null);
}

/**
 * Opens the one-session change window and advances the durable marker for the
 * next login. The previous marker remains available only in the PHP session.
 */
function begin_student_pathway_change_session(PDO $pdo,int $studentId): array
{
    $cutoff=(string)$pdo->query("SELECT strftime('%Y-%m-%d %H:%M:%f','now')")->fetchColumn();
    $studentQuery=$pdo->prepare("SELECT student_first_login_at FROM users WHERE id=? AND role='student' AND account_status='active'");
    $studentQuery->execute([$studentId]);$firstLoginAt=$studentQuery->fetchColumn();
    if($firstLoginAt===false)return ['student_id'=>$studentId,'since'=>[],'until'=>$cutoff,'first_login'=>true];
    $isFirstLogin=trim((string)$firstLoginAt)==='';
    $query=$pdo->prepare("SELECT id,pathway_changes_seen_at FROM enrollments WHERE student_id=? AND status='active'");
    $query->execute([$studentId]);$since=[];
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $enrollment)if(!$isFirstLogin)$since[(int)$enrollment['id']]=(string)($enrollment['pathway_changes_seen_at']??'');
    $update=$pdo->prepare("UPDATE enrollments SET pathway_changes_seen_at=? WHERE student_id=? AND status='active'");
    $update->execute([$cutoff,$studentId]);
    $pdo->prepare('UPDATE users SET student_first_login_at=COALESCE(student_first_login_at,?) WHERE id=?')->execute([$cutoff,$studentId]);
    return ['student_id'=>$studentId,'since'=>$since,'until'=>$cutoff,'first_login'=>$isFirstLogin];
}

/** Returns visible changes for the whole current login session. */
function student_pathway_changes_for_session(array $window,int $enrollmentId,int $studentId,array $visibleItems): array
{
    if((int)($window['student_id']??0)!==$studentId||!isset($window['since'][$enrollmentId]))return [];
    $seen=trim((string)$window['since'][$enrollmentId]);$cutoff=trim((string)($window['until']??''));
    if($seen===''||$cutoff==='')return [];
    $changes=[];
    foreach($visibleItems as $item){
        $modified=max((string)($item['item_updated_at']??''),(string)($item['page_updated_at']??''));
        if($modified<=$seen||$modified>$cutoff)continue;
        $created=(string)($item['item_created_at']??'');
        $item['change_kind']=$created>$seen&&$created<=$cutoff&&$modified<=$created?'added':'updated';
        $changes[]=$item;
    }
    return $changes;
}

/** Returns encouragements awarded during the current login window. */
function student_reward_changes_for_session(PDO $pdo,array $window,int $enrollmentId,int $studentId): array
{
    if((int)($window['student_id']??0)!==$studentId||!isset($window['since'][$enrollmentId]))return [];
    $seen=trim((string)$window['since'][$enrollmentId]);$cutoff=trim((string)($window['until']??''));
    if($seen===''||$cutoff==='')return [];
    $query=$pdo->prepare("SELECT ra.id,ra.points,ra.message,ra.awarded_at,rt.name,rt.icon,p.title AS page_title
        FROM reward_awards ra
        JOIN enrollments e ON e.id=ra.enrollment_id
        JOIN reward_types rt ON rt.id=ra.reward_type_id
        JOIN pathway_items pi ON pi.id=ra.pathway_item_id
        JOIN pages p ON p.id=pi.page_id
        WHERE ra.enrollment_id=? AND e.student_id=? AND e.status='active'
          AND ra.awarded_at>? AND ra.awarded_at<=?
        ORDER BY ra.awarded_at DESC,ra.id DESC");
    $query->execute([$enrollmentId,$studentId,$seen,$cutoff]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

/** Returns only the kinds of achievements changed by teacher validation. */
function student_achievement_change_types_for_session(PDO $pdo,array $window,int $enrollmentId,int $studentId): array
{
    if((int)($window['student_id']??0)!==$studentId||!isset($window['since'][$enrollmentId]))return [];
    $seen=trim((string)$window['since'][$enrollmentId]);$cutoff=trim((string)($window['until']??''));
    if($seen===''||$cutoff==='')return [];
    $query=$pdo->prepare("SELECT pi.id,pi.page_id,pi.is_evaluation,pi.framework_tracking_enabled,
        CASE WHEN pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(
            SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=?)) THEN 1 ELSE 0 END AS accessible,
        EXISTS(SELECT 1 FROM item_skills linked_skill WHERE linked_skill.pathway_item_id=pi.id) AS has_skills,
        EXISTS(SELECT 1 FROM page_objectives objective WHERE objective.page_id=pi.page_id) AS has_objectives
        FROM progress pr
        JOIN enrollments e ON e.id=pr.enrollment_id
        JOIN pathway_items pi ON pi.id=pr.pathway_item_id AND pi.course_id=e.course_id
        WHERE pr.enrollment_id=? AND e.student_id=? AND e.status='active'
          AND pr.teacher_validated_at IS NOT NULL
          AND pr.teacher_validated_at>? AND pr.teacher_validated_at<=?");
    $query->execute([$studentId,$enrollmentId,$studentId,$seen,$cutoff]);
    $changed=['skill'=>false,'objective'=>false,'evaluation'=>false];
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row){
        $isEvaluation=(bool)$row['is_evaluation'];
        if($isEvaluation)$changed['evaluation']=true;
        if(!(bool)$row['framework_tracking_enabled']||(!$isEvaluation&&!(bool)$row['accessible']))continue;
        if((bool)$row['has_skills'])$changed['skill']=true;
        if((bool)$row['has_objectives'])$changed['objective']=true;
    }
    return array_keys(array_filter($changed));
}

/** @return array<int,int> item id => visible position */
function pathway_display_position_map(PDO $pdo,int $courseId,?int $studentId=null,bool $visibleGroupsOnly=false): array
{
    if($studentId===null){
        $visibility=$visibleGroupsOnly?' AND NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pathway_items.group_id AND visibility_group.is_visible=0)':'';
        $query=$pdo->prepare('SELECT id,access_mode FROM pathway_items WHERE course_id=?'.$visibility.' ORDER BY position,id');
        $query->execute([$courseId]);
    }else{
        $query=$pdo->prepare("SELECT pi.id,pi.access_mode FROM pathway_items pi WHERE pi.course_id=? AND NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pi.group_id AND visibility_group.is_visible=0)
            AND (pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(
                SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=?)))
            ORDER BY pi.position,pi.id");
        $query->execute([$courseId,$studentId]);
    }
    $positions=[];
    foreach(number_pathway_items_for_display($query->fetchAll(PDO::FETCH_ASSOC)) as $item){
        if($item['display_position']!==null)$positions[(int)$item['id']]=(int)$item['display_position'];
    }
    return $positions;
}

function pathway_item_display_position(PDO $pdo,int $itemId,?int $studentId=null,bool $visibleGroupsOnly=false): ?int
{
    $query=$pdo->prepare('SELECT course_id FROM pathway_items WHERE id=?');$query->execute([$itemId]);
    $courseId=(int)($query->fetchColumn()?:0);if($courseId<1)return null;
    return pathway_display_position_map($pdo,$courseId,$studentId,$visibleGroupsOnly)[$itemId]??null;
}

function new_entity_reference(string $prefix): string
{
    return strtoupper($prefix) . '-' . strtoupper(bin2hex(random_bytes(8)));
}

function unique_course_code(PDO $pdo, string $sourceCode): string
{
    $stem = trim((string) preg_replace('/[^A-Z0-9]+/', '-', strtoupper($sourceCode)), '-');
    $stem = substr($stem !== '' ? $stem : 'COURS', 0, 32) . '-COPIE';
    $candidate = $stem;
    $suffix = 1;
    $exists = $pdo->prepare('SELECT 1 FROM courses WHERE code=?');
    while (true) {
        $exists->execute([$candidate]);
        if (!$exists->fetchColumn()) return $candidate;
        $suffix++;
        $candidate = substr($stem, 0, 39 - strlen((string)$suffix)) . '-' . $suffix;
    }
}

/**
 * @return 'updated'|'invalid'|'duplicate'|'forbidden'
 */
function update_course_identity(PDO $pdo, int $courseId, int $teacherId, string $title, string $code, string $description, ?string $icon=null): string
{
    if(!teacher_owns_course($pdo,$courseId,$teacherId))return 'forbidden';
    if($icon!==null && $icon!=='' && !isset(course_icon_catalog()[$icon]))return 'invalid-icon';
    $title=trim($title);
    $code=strtoupper(trim($code));
    $description=trim($description);
    if($title===''||mb_strlen($title)>160||mb_strlen($description)>2000||!preg_match('/^[A-Z0-9][A-Z0-9._-]{2,39}$/',$code))return 'invalid';
    $duplicate=$pdo->prepare('SELECT 1 FROM courses WHERE lower(code)=lower(?) AND id<>?');
    $duplicate->execute([$code,$courseId]);
    if($duplicate->fetchColumn())return 'duplicate';
    $update=$pdo->prepare('UPDATE courses SET title=?,code=?,description=?,icon=COALESCE(?,icon) WHERE id=? AND teacher_id=?');
    $update->execute([$title,$code,$description,$icon,$courseId,$teacherId]);
    return 'updated';
}

/**
 * @return array{status:'created'|'invalid'|'duplicate',course_id?:int}
 */
function create_pathway(PDO $pdo, int $teacherId, string $title, string $code, string $description): array
{
    $title=trim($title);
    $code=strtoupper(trim($code));
    $description=trim($description);
    if($title===''||mb_strlen($title)>160||mb_strlen($description)>2000||!preg_match('/^[A-Z0-9][A-Z0-9._-]{2,39}$/',$code))return ['status'=>'invalid'];
    $duplicate=$pdo->prepare('SELECT 1 FROM courses WHERE lower(code)=lower(?)');
    $duplicate->execute([$code]);
    if($duplicate->fetchColumn())return ['status'=>'duplicate'];

    $pdo->beginTransaction();
    try{
        $insert=$pdo->prepare('INSERT INTO courses(reference,title,code,description,teacher_id,accent) VALUES(?,?,?,?,?,?)');
        $insert->execute([new_entity_reference('COURSE'),$title,$code,$description,$teacherId,'#6d5dfc']);
        $courseId=(int)$pdo->lastInsertId();
        $reward=$pdo->prepare('INSERT INTO reward_types(course_id,name,icon,color,default_points) VALUES(?,?,?,?,?)');
        foreach([['Persévérance','🌱',1],['Curiosité','🔎',1],['Entraide','🤝',1],['Travail soigné','✨',1]] as [$name,$icon,$points])$reward->execute([$courseId,$name,$icon,'#6d5dfc',$points]);
        $pdo->commit();
        return ['status'=>'created','course_id'=>$courseId];
    }catch(Throwable $exception){
        if($pdo->inTransaction())$pdo->rollBack();
        throw $exception;
    }
}

function page_objectives(PDO $pdo, int $pageId): array
{
    $query=$pdo->prepare('SELECT id,page_id,title,description,position FROM page_objectives WHERE page_id=? ORDER BY position,id');
    $query->execute([$pageId]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function pathway_alphabetical_key(string $value): string
{
    $normalized=class_exists('Normalizer')?Normalizer::normalize($value,Normalizer::FORM_D):$value;
    if(!is_string($normalized))$normalized=$value;
    $withoutMarks=preg_replace('/\p{Mn}+/u','',$normalized);
    return mb_strtolower(is_string($withoutMarks)?$withoutMarks:$normalized,'UTF-8');
}

function pathway_natural_compare(string $left, string $right): int
{
    $comparison=strnatcmp(pathway_alphabetical_key($left),pathway_alphabetical_key($right));
    return $comparison!==0?$comparison:strnatcasecmp($left,$right);
}

function student_detail_neighbors(PDO $pdo, int $courseId, int $enrollmentId): array
{
    $query=$pdo->prepare("SELECT e.id FROM enrollments e JOIN users u ON u.id=e.student_id WHERE e.course_id=? AND e.status='active' AND u.account_status='active' ORDER BY u.name,e.id");
    $query->execute([$courseId]);$ids=array_map('intval',$query->fetchAll(PDO::FETCH_COLUMN));$index=array_search($enrollmentId,$ids,true);
    if($index===false)return ['previous'=>null,'next'=>null];
    return ['previous'=>$index>0?$ids[$index-1]:null,'next'=>$index<count($ids)-1?$ids[$index+1]:null];
}

/** @return array{by_student:array<int,int>,by_enrollment:array<int,int>,evaluations_by_student:array<int,int>,students:int,total:int,quiz:array} */
function course_pending_review_counts(PDO $pdo,int $courseId): array
{
    $quiz=Qcm::courseEvaluationCompletion($pdo,$courseId);
    $works=WorkSubmission::courseStates($pdo,$courseId);
    $query=$pdo->prepare("SELECT e.id AS enrollment_id,e.student_id,pi.id AS item_id,pi.is_evaluation,pi.self_evaluation_enabled,
        pr.student_validated_at,pr.teacher_validated_at,
        CASE WHEN pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(
            SELECT 1 FROM pathway_item_students access WHERE access.pathway_item_id=pi.id AND access.student_id=e.student_id)) THEN 1 ELSE 0 END AS accessible
        FROM enrollments e JOIN users u ON u.id=e.student_id AND u.account_status='active'
        JOIN pathway_items pi ON pi.course_id=e.course_id
        LEFT JOIN progress pr ON pr.enrollment_id=e.id AND pr.pathway_item_id=pi.id
        WHERE e.course_id=? AND e.status='active'");
    $query->execute([$courseId]);$byStudent=[];$byEnrollment=[];$evaluationsByStudent=[];
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row){
        $studentId=(int)$row['student_id'];$enrollmentId=(int)$row['enrollment_id'];$itemId=(int)$row['item_id'];
        $byStudent[$studentId]??=0;$byEnrollment[$enrollmentId]??=0;$evaluationsByStudent[$studentId]??=0;
        if($row['teacher_validated_at']!==null)continue;
        $selfPending=(bool)$row['self_evaluation_enabled']&&$row['student_validated_at']!==null&&((bool)$row['accessible']||(bool)$row['is_evaluation']);
        $qcmPending=(bool)$row['is_evaluation']&&!empty($quiz['completed'][$studentId][$itemId]);
        $work=$works[$studentId][$itemId]??null;
        if($work){if((!$row['accessible']&&!$row['is_evaluation'])||!WorkSubmission::canReview((bool)$row['is_evaluation'],(bool)$row['self_evaluation_enabled'],(bool)$row['student_validated_at'],isset($quiz['expected'][$itemId]),!empty($quiz['completed'][$studentId][$itemId]),$work))continue;}
        elseif(!$selfPending&&!$qcmPending)continue;
        $byStudent[$studentId]++;$byEnrollment[$enrollmentId]++;
        if($row['is_evaluation'])$evaluationsByStudent[$studentId]++;
    }
    return ['by_student'=>$byStudent,'by_enrollment'=>$byEnrollment,'evaluations_by_student'=>$evaluationsByStudent,'students'=>count(array_filter($byStudent)),'total'=>array_sum($byStudent),'quiz'=>$quiz];
}

function purge_course_enrollment(PDO $pdo,int $enrollmentId,int $teacherId): bool
{
    $query=$pdo->prepare('SELECT e.id,e.course_id,e.student_id FROM enrollments e JOIN courses c ON c.id=e.course_id WHERE e.id=? AND c.teacher_id=?');
    $query->execute([$enrollmentId,$teacherId]);$enrollment=$query->fetch(PDO::FETCH_ASSOC);
    if(!$enrollment)return false;
    $courseId=(int)$enrollment['course_id'];$studentId=(int)$enrollment['student_id'];
    $ownsTransaction=!$pdo->inTransaction();
    if($ownsTransaction)$pdo->beginTransaction();else $pdo->exec('SAVEPOINT purge_course_enrollment');
    try{
        $itemScope='SELECT id FROM pathway_items WHERE course_id=?';
        foreach(['learning_visits','qcm_attempts','qcm_drafts','student_private_notes','work_submissions','work_submission_versions'] as $table)$pdo->prepare("DELETE FROM $table WHERE student_id=? AND pathway_item_id IN ($itemScope)")->execute([$studentId,$courseId]);
        $pdo->prepare("DELETE FROM qcm_class_votes WHERE student_id=? AND session_id IN (SELECT id FROM qcm_class_sessions WHERE pathway_item_id IN ($itemScope))")->execute([$studentId,$courseId]);
        $pdo->prepare("DELETE FROM pathway_item_students WHERE student_id=? AND pathway_item_id IN ($itemScope)")->execute([$studentId,$courseId]);
        $pdo->prepare('DELETE FROM announcement_reads WHERE student_id=? AND announcement_id IN (SELECT id FROM course_announcements WHERE course_id=?)')->execute([$studentId,$courseId]);
        $pdo->prepare('DELETE FROM course_accesses WHERE user_id=? AND course_id=?')->execute([$studentId,$courseId]);
        $delete=$pdo->prepare('DELETE FROM enrollments WHERE id=?');$delete->execute([$enrollmentId]);
        if($ownsTransaction)$pdo->commit();else $pdo->exec('RELEASE SAVEPOINT purge_course_enrollment');
        return $delete->rowCount()===1;
    }catch(Throwable $exception){
        if($ownsTransaction&&$pdo->inTransaction())$pdo->rollBack();
        elseif(!$ownsTransaction){$pdo->exec('ROLLBACK TO SAVEPOINT purge_course_enrollment');$pdo->exec('RELEASE SAVEPOINT purge_course_enrollment');}
        throw $exception;
    }
}

function delete_archived_course(PDO $pdo,int $courseId,int $teacherId): bool
{
    $query=$pdo->prepare('SELECT id FROM courses WHERE id=? AND teacher_id=? AND archived=1');$query->execute([$courseId,$teacherId]);
    if(!$query->fetchColumn())return false;
    $pdo->beginTransaction();
    try{
        $pdo->prepare("DELETE FROM collaboration_comments WHERE subject_type='course' AND subject_id=?")->execute([$courseId]);
        $pdo->prepare("DELETE FROM edit_locks WHERE entity_type='course_structure' AND entity_id=?")->execute([$courseId]);
        $pdo->prepare("DELETE FROM edit_locks WHERE entity_type='pathway_item' AND entity_id IN (SELECT id FROM pathway_items WHERE course_id=?)")->execute([$courseId]);
        $delete=$pdo->prepare('DELETE FROM courses WHERE id=?');$delete->execute([$courseId]);
        $pdo->commit();return $delete->rowCount()===1;
    }catch(Throwable $exception){if($pdo->inTransaction())$pdo->rollBack();throw $exception;}
}

function normalize_reward_points(mixed $value, int $fallback = 1): int
{
    $fallback=max(-100,min(100,$fallback));if($fallback===0)$fallback=1;
    if(!is_numeric($value))return $fallback;
    $points=max(-100,min(100,(int)$value));
    return $points===0?$fallback:$points;
}

function format_signed_points(int $points): string
{
    return $points>0?'+'.$points:($points<0?'−'.abs($points):'0');
}

function complete_consultation_step(PDO $pdo, int $studentId, int $itemId): bool
{
    $query=$pdo->prepare("SELECT e.id FROM pathway_items pi
        JOIN courses c ON c.id=pi.course_id
        JOIN enrollments e ON e.course_id=pi.course_id AND e.student_id=? AND e.status='active'
        JOIN users u ON u.id=e.student_id AND u.account_status='active'
        WHERE pi.id=? AND NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pi.group_id AND visibility_group.is_visible=0) AND c.archived=0 AND pi.self_evaluation_enabled=0 AND pi.is_evaluation=0 AND pi.is_controlled_exercise=0
          AND (pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(
              SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=?)))");
    $query->execute([$studentId,$itemId,$studentId]);$enrollmentId=(int)($query->fetchColumn()?:0);
    if($enrollmentId<1||!WorkSubmission::summary($pdo,$studentId,$itemId)['complete'])return false;
    $q=$pdo->prepare('SELECT * FROM pathway_items WHERE id=?');$q->execute([$itemId]);
    if(todo_item_complete($pdo,$q->fetch(PDO::FETCH_ASSOC),$studentId)===false){$pdo->prepare('UPDATE progress SET completed_at=NULL WHERE enrollment_id=? AND pathway_item_id=?')->execute([$enrollmentId,$itemId]);return false;}
    $complete=$pdo->prepare("INSERT INTO progress(enrollment_id,pathway_item_id,completed_at,updated_at)
        VALUES(?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)
        ON CONFLICT(enrollment_id,pathway_item_id) DO UPDATE SET completed_at=CURRENT_TIMESTAMP,updated_at=CURRENT_TIMESTAMP
        WHERE progress.completed_at IS NULL");
    $complete->execute([$enrollmentId,$itemId]);
    return true;
}

function pathway_objectives(PDO $pdo, int $courseId): array
{
    $query=$pdo->prepare("SELECT MIN(po.id) AS id,po.title,MAX(po.description) AS description,MIN(pi.position) AS position,COUNT(DISTINCT pi.id) AS item_count,GROUP_CONCAT(DISTINCT pi.id) AS item_ids
        FROM pathway_items pi JOIN page_objectives po ON po.page_id=pi.page_id
        WHERE pi.course_id=? AND pi.framework_tracking_enabled=1 GROUP BY lower(po.title)");
    $query->execute([$courseId]);
    $objectives=$query->fetchAll(PDO::FETCH_ASSOC);$displayPositions=pathway_display_position_map($pdo,$courseId);
    foreach($objectives as &$objective){
        $positions=[];foreach(array_map('intval',explode(',',(string)$objective['item_ids'])) as $itemId)$positions[]=$displayPositions[$itemId]??'–';
        $positions=array_values(array_unique($positions,SORT_REGULAR));usort($positions,static fn(int|string $left,int|string $right):int=>$left===$right?0:($left==='–'?1:($right==='–'?-1:$left<=>$right)));
        $objective['item_positions']=$positions;unset($objective['item_ids']);
    }
    unset($objective);
    usort($objectives,fn(array $left,array $right): int=>pathway_natural_compare((string)$left['title'],(string)$right['title']));
    return $objectives;
}

function pathway_sidebar_skills(PDO $pdo, int $courseId): array
{
    $query=$pdo->prepare("SELECT s.*,
        COUNT(i.pathway_item_id) AS linked_count,
        SUM(CASE WHEN pi.framework_tracking_enabled=1 THEN 1 ELSE 0 END) AS tracked_count,
        SUM(CASE WHEN pi.framework_tracking_enabled=1 AND pi.access_mode='all' THEN 1 ELSE 0 END) AS open_count,
        SUM(CASE WHEN pi.framework_tracking_enabled=1 AND pi.access_mode IN ('restricted','none') THEN 1 ELSE 0 END) AS restricted_count
        FROM course_skills s
        LEFT JOIN item_skills i ON i.skill_id=s.id
        LEFT JOIN pathway_items pi ON pi.id=i.pathway_item_id
        WHERE s.course_id=? GROUP BY s.id");
    $query->execute([$courseId]);
    $skills=[];
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $skill){
        $linked=(int)$skill['linked_count'];
        $tracked=(int)$skill['tracked_count'];
        $open=(int)$skill['open_count'];
        $restricted=(int)$skill['restricted_count'];
        if($linked>0&&$tracked===0)continue;
        $skill['access_visibility']=$open===0&&$restricted>0?'restricted':'open';
        $skills[]=$skill;
    }
    usort($skills,fn(array $left,array $right): int=>pathway_natural_compare((string)$left['code'],(string)$right['code']));
    return $skills;
}

function copy_course(PDO $pdo, int $sourceId, int $teacherId, string $title, bool $resetDeadlines): ?int
{
    $sourceQuery = $pdo->prepare('SELECT * FROM courses WHERE id=?');
    $sourceQuery->execute([$sourceId]);
    $source = $sourceQuery->fetch(PDO::FETCH_ASSOC);
    if (!$source || !teacher_can_access_course($pdo,$sourceId,$teacherId) || trim($title) === '') return null;

    $pdo->beginTransaction();
    try {
        $code = unique_course_code($pdo, (string)$source['code']);
        $pdo->prepare('INSERT INTO courses(reference,title,code,description,teacher_id,accent,icon,archived) VALUES(?,?,?,?,?,?,?,0)')
            ->execute([new_entity_reference('COURSE'),trim($title),$code,$source['description'],$teacherId,$source['accent'],$source['icon']]);
        $newCourseId = (int)$pdo->lastInsertId();

        $skillMap = [];
        $skills = $pdo->prepare('SELECT * FROM course_skills WHERE course_id=? ORDER BY position,id');
        $skills->execute([$sourceId]);
        $insertSkill = $pdo->prepare('INSERT INTO course_skills(course_id,code,title,description,position) VALUES(?,?,?,?,?)');
        foreach ($skills->fetchAll(PDO::FETCH_ASSOC) as $skill) {
            $insertSkill->execute([$newCourseId,$skill['code'],$skill['title'],$skill['description'],$skill['position']]);
            $skillMap[(int)$skill['id']] = (int)$pdo->lastInsertId();
        }

        $rewardTypes = $pdo->prepare('SELECT * FROM reward_types WHERE course_id=? ORDER BY id');
        $rewardTypes->execute([$sourceId]);
        $insertReward = $pdo->prepare('INSERT INTO reward_types(course_id,name,icon,color,default_points,active) VALUES(?,?,?,?,?,?)');
        foreach ($rewardTypes->fetchAll(PDO::FETCH_ASSOC) as $reward) {
            $insertReward->execute([$newCourseId,$reward['name'],$reward['icon'],$reward['color'],$reward['default_points'],$reward['active']]);
        }

        $groupMap=[];
        $insertGroup=$pdo->prepare('INSERT INTO pathway_groups(course_id,title,position,is_visible) VALUES(?,?,?,?)');
        foreach(pathway_groups($pdo,$sourceId) as $group){$insertGroup->execute([$newCourseId,$group['title'],$group['position'],$group['is_visible']]);$groupMap[(int)$group['id']]=(int)$pdo->lastInsertId();}

        $items = $pdo->prepare('SELECT * FROM pathway_items WHERE course_id=? ORDER BY position,id');
        $items->execute([$sourceId]);
        $insertItem = $pdo->prepare('INSERT INTO pathway_items(course_id,page_id,position,deadline,is_evaluation,self_evaluation_enabled,evaluation_weight,instructions,access_mode,framework_tracking_enabled,event_data,group_id,is_controlled_exercise,self_evaluation_binary,todo_shared) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $oldItemIds = [];
        $itemMap = [];
        foreach (teacher_filter_pathway_items($pdo,$items->fetchAll(PDO::FETCH_ASSOC),$teacherId) as $item) {
            $insertItem->execute([$newCourseId,$item['page_id'],$item['position'],$resetDeadlines?null:$item['deadline'],!empty($item['event_data'])?0:$item['is_evaluation'],(!empty($item['event_data'])||$item['is_evaluation']||!empty($item['is_controlled_exercise']))?0:($item['self_evaluation_enabled']??1),$item['evaluation_weight']??1,$item['instructions'],$item['access_mode'],$item['framework_tracking_enabled']??1,$item['event_data']??null,$groupMap[(int)($item['group_id']??0)]??null,(int)(!empty($item['is_controlled_exercise'])&&empty($item['event_data'])&&!$item['is_evaluation']),(int)(!empty($item['self_evaluation_binary'])&&!empty($item['self_evaluation_enabled'])&&empty($item['event_data'])&&!$item['is_evaluation']&&empty($item['is_controlled_exercise'])),(int)($item['todo_shared']??0)]);
            $oldItemId = (int)$item['id'];
            if(empty($item['event_data'])&&empty($item['self_evaluation_binary']))$oldItemIds[] = $oldItemId;
            $itemMap[$oldItemId] = (int)$pdo->lastInsertId();
        }

        $readSkills = $pdo->prepare('SELECT skill_id FROM item_skills WHERE pathway_item_id=?');
        $insertItemSkill = $pdo->prepare('INSERT INTO item_skills(pathway_item_id,skill_id) VALUES(?,?)');
        foreach ($oldItemIds as $oldItemId) {
            $readSkills->execute([$oldItemId]);
            foreach ($readSkills->fetchAll(PDO::FETCH_COLUMN) as $oldSkillId) {
                if (isset($skillMap[(int)$oldSkillId])) $insertItemSkill->execute([$itemMap[$oldItemId],$skillMap[(int)$oldSkillId]]);
            }
        }

        $pdo->commit();
        return $newCourseId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

function remove_pathway_item(PDO $pdo, int $itemId, int $teacherId): ?int
{
    $query = $pdo->prepare('SELECT course_id FROM pathway_items WHERE id=?');
    $query->execute([$itemId]);
    $courseId = $query->fetchColumn();
    if ($courseId === false || !teacher_can_access_item($pdo,$itemId,$teacherId)) return null;

    $pdo->beginTransaction();
    try {
        $sections=pathway_structure_sections($pdo,(int)$courseId);
        $pdo->prepare("DELETE FROM edit_locks WHERE entity_type='pathway_item' AND entity_id=?")->execute([$itemId]);
        $pdo->prepare('DELETE FROM pathway_items WHERE id=?')->execute([$itemId]);
        foreach($sections as &$section)$section['items']=array_values(array_filter($section['items'],static fn(array $candidate):bool=>(int)$candidate['id']!==$itemId));
        unset($section);$sections=array_values(array_filter($sections,static fn(array $section):bool=>$section['group']!==null||$section['items']!==[]));
        store_pathway_sections($pdo,(int)$courseId,$sections);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    return (int)$courseId;
}

function delete_unused_page(PDO $pdo, int $pageId, int $teacherId): bool
{
    $usage = $pdo->prepare('SELECT COUNT(*) FROM pathway_items WHERE page_id=? AND EXISTS(SELECT 1 FROM pages WHERE id=? AND owner_id=?)');
    $usage->execute([$pageId,$pageId,$teacherId]);
    if ((int)$usage->fetchColumn() > 0) return false;
    $pdo->beginTransaction();
    try{$pdo->prepare("DELETE FROM collaboration_comments WHERE subject_type='page' AND subject_id=?")->execute([$pageId]);$pdo->prepare("DELETE FROM edit_locks WHERE entity_type='page_metadata' AND entity_id=?")->execute([$pageId]);$pdo->prepare("DELETE FROM edit_locks WHERE entity_type='page_block' AND entity_id IN (SELECT id FROM page_blocks WHERE page_id=?)")->execute([$pageId]);$delete=$pdo->prepare('DELETE FROM pages WHERE id=? AND owner_id=?');$delete->execute([$pageId,$teacherId]);$pdo->commit();return $delete->rowCount()===1;}
    catch(Throwable $exception){if($pdo->inTransaction())$pdo->rollBack();throw $exception;}
}

function normalize_evaluation_weight(mixed $value): ?float
{
    if(is_string($value))$value=str_replace(',','.',trim($value));
    if(!is_numeric($value))return null;
    $weight=(float)$value;
    foreach([0.5,1.0,2.0,3.0,4.0] as $allowed){
        if(abs($weight-$allowed)<0.00001)return $allowed;
    }
    return null;
}

function save_student_private_note(PDO $pdo, int $studentId, int $itemId, string $body): bool
{
    $body=trim($body);
    if(mb_strlen($body)>10000)return false;
    $access=$pdo->prepare("SELECT 1 FROM pathway_items pi
        JOIN enrollments e ON e.course_id=pi.course_id AND e.student_id=? AND e.status='active'
        WHERE pi.id=? AND NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pi.group_id AND visibility_group.is_visible=0) AND (pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(
            SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=?)))");
    $access->execute([$studentId,$itemId,$studentId]);
    if(!$access->fetchColumn())return false;
    if($body===''){
        $pdo->prepare('DELETE FROM student_private_notes WHERE student_id=? AND pathway_item_id=?')->execute([$studentId,$itemId]);
        return true;
    }
    $pdo->prepare("INSERT INTO student_private_notes(student_id,pathway_item_id,body,updated_at)
        VALUES(?,?,?,CURRENT_TIMESTAMP)
        ON CONFLICT(student_id,pathway_item_id) DO UPDATE SET body=excluded.body,updated_at=CURRENT_TIMESTAMP")
        ->execute([$studentId,$itemId,$body]);
    return true;
}

/** Dashboard and exports share the same active students, visibility and averages. */
function course_progress_students(PDO $pdo,int $courseId): array
{
    $query=$pdo->prepare("SELECT e.id AS enrollment_id,u.*,COUNT(pi.id) AS total,SUM(CASE WHEN pr.completed_at IS NOT NULL THEN 1 ELSE 0 END) AS done,SUM(CASE WHEN pr.teacher_validated_at IS NOT NULL OR (pi.self_evaluation_enabled=0 AND pi.is_evaluation=0 AND pr.completed_at IS NOT NULL AND NOT EXISTS(SELECT 1 FROM work_submissions w WHERE w.student_id=e.student_id AND w.pathway_item_id=pi.id AND w.status='submitted')) THEN 1 ELSE 0 END) AS confirmed,SUM(CASE WHEN pi.self_evaluation_enabled=1 AND pr.student_validated_at IS NOT NULL AND pr.teacher_validated_at IS NULL THEN 1 ELSE 0 END) AS waiting,COALESCE((SELECT SUM(points) FROM reward_awards ra WHERE ra.enrollment_id=e.id),0) AS points,(SELECT MAX(lv.last_seen_at) FROM learning_visits lv JOIN pathway_items visited_item ON visited_item.id=lv.pathway_item_id WHERE lv.student_id=e.student_id AND visited_item.course_id=e.course_id AND lv.last_seen_at>=datetime('now','-1 month')) AS last_activity_at FROM enrollments e JOIN users u ON u.id=e.student_id LEFT JOIN pathway_items pi ON pi.course_id=e.course_id AND (pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=e.student_id))) LEFT JOIN progress pr ON pr.enrollment_id=e.id AND pr.pathway_item_id=pi.id WHERE e.course_id=? AND e.status='active' AND u.account_status='active' GROUP BY e.id");
    $query->execute([$courseId]);$students=$query->fetchAll(PDO::FETCH_ASSOC);
    $pendingReviews=course_pending_review_counts($pdo,$courseId);
    $studentAverages=course_student_averages($pdo,$courseId);
    foreach($students as &$student){
        $student['waiting']=$pendingReviews['by_student'][(int)$student['id']]??0;
        $student['waiting_evaluations']=$pendingReviews['evaluations_by_student'][(int)$student['id']]??0;
        $student+=$studentAverages[(int)$student['enrollment_id']]??['evaluation_average'=>null,'self_average'=>null];
    }
    unset($student);
    return $students;
}

/** @return array<int,array{evaluation_average:?float,self_average:?float}> Indexed by enrollment. */
function course_student_averages(PDO $pdo, int $courseId): array
{
    $query=$pdo->prepare("SELECT e.id AS enrollment_id,
        SUM(CASE WHEN pi.is_evaluation=1 AND pr.evaluation_included=1 AND pr.evaluation_score IS NOT NULL THEN pr.evaluation_score*pi.evaluation_weight END)
          /SUM(CASE WHEN pi.is_evaluation=1 AND pr.evaluation_included=1 AND pr.evaluation_score IS NOT NULL THEN pi.evaluation_weight END) AS evaluation_average,
        AVG(CASE WHEN pi.self_evaluation_enabled=1 AND pi.self_evaluation_binary=0 AND pr.student_validated_at IS NOT NULL THEN pr.student_level END) AS self_average
        FROM enrollments e JOIN users u ON u.id=e.student_id
        LEFT JOIN progress pr ON pr.enrollment_id=e.id
        LEFT JOIN pathway_items pi ON pi.id=pr.pathway_item_id AND pi.course_id=e.course_id AND pi.framework_tracking_enabled=1
        WHERE e.course_id=? AND e.status='active' AND u.account_status='active'
        GROUP BY e.id");
    $query->execute([$courseId]);$averages=[];
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row)$averages[(int)$row['enrollment_id']]=[
        'evaluation_average'=>$row['evaluation_average']===null?null:(float)$row['evaluation_average'],
        'self_average'=>$row['self_average']===null?null:(float)$row['self_average'],
    ];
    return $averages;
}

/** Average of each active student's weighted assessment average, as shown in their teacher profile. */
function course_evaluation_average(PDO $pdo, int $courseId): ?float
{
    $query=$pdo->prepare("SELECT AVG(student_average) FROM (
        SELECT SUM(pr.evaluation_score*pi.evaluation_weight)/SUM(pi.evaluation_weight) AS student_average
        FROM enrollments e JOIN users u ON u.id=e.student_id
        JOIN progress pr ON pr.enrollment_id=e.id
        JOIN pathway_items pi ON pi.id=pr.pathway_item_id AND pi.course_id=e.course_id
        WHERE e.course_id=? AND e.status='active' AND u.account_status='active'
          AND pi.is_evaluation=1 AND pi.framework_tracking_enabled=1 AND pr.evaluation_included=1 AND pr.evaluation_score IS NOT NULL
        GROUP BY e.id
    )");
    $query->execute([$courseId]);$average=$query->fetchColumn();
    return $average===null||$average===false?null:(float)$average;
}

function evaluation_summary(PDO $pdo, int $courseId, int $enrollmentId, bool $trackedOnly=false): array
{
    $context=$pdo->prepare("SELECT e.student_id FROM enrollments e WHERE e.id=? AND e.course_id=? AND e.status='active'");
    $context->execute([$enrollmentId,$courseId]);
    $studentId=(int)($context->fetchColumn()?:0);
    if($studentId<1)return ['rows'=>[],'average'=>null,'graded'=>0,'total'=>0,'weight_total'=>0.0];
    $tracking=$trackedOnly?' AND pi.framework_tracking_enabled=1':'';
    $query=$pdo->prepare("SELECT pi.id,pi.position,pi.deadline,pi.evaluation_weight,pi.access_mode,pi.framework_tracking_enabled,p.title,
        pr.evaluation_score,COALESCE(pr.evaluation_included,1) AS evaluation_included,pr.teacher_note,pr.teacher_validated_at,
        CASE WHEN NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pi.group_id AND visibility_group.is_visible=0) AND (pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(
            SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=?))) THEN 1 ELSE 0 END AS accessible
        FROM pathway_items pi JOIN pages p ON p.id=pi.page_id
        LEFT JOIN progress pr ON pr.pathway_item_id=pi.id AND pr.enrollment_id=?
        WHERE pi.course_id=? AND pi.is_evaluation=1$tracking
        ORDER BY pi.position,pi.id");
    $query->execute([$studentId,$enrollmentId,$courseId]);
    $rows=$query->fetchAll(PDO::FETCH_ASSOC);
    $displayPositions=pathway_display_position_map($pdo,$courseId,$studentId);
    $weighted=0.0;$weightTotal=0.0;$graded=0;
    foreach($rows as &$row){
        $row['display_position']=$displayPositions[(int)$row['id']]??null;
        $row['evaluation_weight']=(float)$row['evaluation_weight'];
        if($row['evaluation_score']!==null){
            $row['evaluation_score']=(float)$row['evaluation_score'];
            if($row['evaluation_included']&&$row['framework_tracking_enabled']){
                $weighted+=$row['evaluation_score']*$row['evaluation_weight'];
                $weightTotal+=$row['evaluation_weight'];
            }
            $graded++;
        }
    }
    unset($row);
    return ['rows'=>$rows,'average'=>$weightTotal>0?$weighted/$weightTotal:null,'graded'=>$graded,'total'=>count($rows),'weight_total'=>$weightTotal];
}

function framework_progress_in(PDO $pdo,int $courseId,int $enrollmentId,string $kind): array
{
    $studentQuery=$pdo->prepare('SELECT student_id FROM enrollments WHERE id=? AND course_id=?');$studentQuery->execute([$enrollmentId,$courseId]);
    $studentId=(int)($studentQuery->fetchColumn()?:0);if($studentId<1)return [];
    $access="CASE WHEN pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(
        SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=?)) THEN 1 ELSE 0 END AS accessible";
    if($kind==='skill'){
        $query=$pdo->prepare("SELECT f.id AS framework_id,f.title,f.code,f.description,f.position AS framework_position,
            pi.id AS item_id,pi.position AS item_position,pi.is_evaluation,pi.self_evaluation_enabled,pi.self_evaluation_binary,pi.evaluation_weight,pi.framework_tracking_enabled,$access,
            p.student_level,p.student_validated_at,p.teacher_level,p.evaluation_score,p.teacher_validated_at,COALESCE(p.evaluation_included,1) AS evaluation_included
            FROM course_skills f LEFT JOIN item_skills l ON l.skill_id=f.id LEFT JOIN pathway_items pi ON pi.id=l.pathway_item_id
            LEFT JOIN progress p ON p.pathway_item_id=pi.id AND p.enrollment_id=?
            WHERE f.course_id=? ORDER BY f.position,f.id,pi.position,pi.id");
        $query->execute([$studentId,$enrollmentId,$courseId]);$groupKey=static fn(array $row):string=>'skill:'.(int)$row['framework_id'];
    }else{
        $query=$pdo->prepare("SELECT po.id AS framework_id,po.title,'' AS code,po.description,pi.position AS framework_position,
            pi.id AS item_id,pi.position AS item_position,pi.is_evaluation,pi.self_evaluation_enabled,pi.self_evaluation_binary,pi.evaluation_weight,pi.framework_tracking_enabled,$access,
            p.student_level,p.student_validated_at,p.teacher_level,p.evaluation_score,p.teacher_validated_at,COALESCE(p.evaluation_included,1) AS evaluation_included
            FROM pathway_items pi JOIN page_objectives po ON po.page_id=pi.page_id
            LEFT JOIN progress p ON p.pathway_item_id=pi.id AND p.enrollment_id=?
            WHERE pi.course_id=? ORDER BY pi.position,po.position,po.id");
        $query->execute([$studentId,$enrollmentId,$courseId]);$groupKey=static fn(array $row):string=>'objective:'.mb_strtolower((string)$row['title'],'UTF-8');
    }
    return framework_progress_from_rows($query->fetchAll(PDO::FETCH_ASSOC),$kind);
}

/** Shared calculation for Acquis and batched progress reports. */
function framework_progress_from_rows(array $rows,string $kind): array
{
    $groupKey=$kind==='skill'
        ?static fn(array $row):string=>'skill:'.(int)$row['framework_id']
        :static fn(array $row):string=>'objective:'.mb_strtolower((string)$row['title'],'UTF-8');
    $framework=[];
    foreach($rows as $row){
        $key=$groupKey($row);
        if(!isset($framework[$key]))$framework[$key]=[
            'id'=>(int)$row['framework_id'],'title'=>(string)$row['title'],'code'=>(string)$row['code'],'description'=>(string)$row['description'],
            'position'=>(int)$row['framework_position'],'items'=>[],'student_sum'=>0.0,'student_done'=>0,'teacher_sum'=>0.0,'teacher_weight'=>0.0,'teacher_done'=>0,
        ];
        if($row['item_id']===null||!(bool)$row['framework_tracking_enabled']||!empty($row['self_evaluation_binary']))continue;
        $isEvaluation=(bool)$row['is_evaluation'];$eligible=$isEvaluation||((bool)$row['self_evaluation_enabled']&&(bool)$row['accessible']);
        if(!$eligible)continue;
        $itemId=(int)$row['item_id'];$framework[$key]['items'][$itemId]=true;
        if(!$isEvaluation&&$row['student_validated_at']!==null&&$row['student_level']!==null){$framework[$key]['student_sum']+=(float)$row['student_level'];$framework[$key]['student_done']++;}
        if($isEvaluation&&$row['evaluation_included']&&$row['evaluation_score']!==null){
            $weight=(float)$row['evaluation_weight'];$framework[$key]['teacher_sum']+=(float)$row['evaluation_score']/10*3*$weight;$framework[$key]['teacher_weight']+=$weight;$framework[$key]['teacher_done']++;
        }elseif(!$isEvaluation&&$row['teacher_validated_at']!==null&&$row['teacher_level']!==null){
            $framework[$key]['teacher_sum']+=(float)$row['teacher_level']*.5;$framework[$key]['teacher_weight']+=.5;$framework[$key]['teacher_done']++;
        }
    }
    $result=[];
    foreach($framework as $row){
        $itemCount=count($row['items']);if($itemCount<1)continue;
        $result[]=['id'=>$row['id'],'title'=>$row['title'],'code'=>$row['code'],'description'=>$row['description'],'item_count'=>$itemCount,
            'student_level'=>$row['student_done']?$row['student_sum']/$row['student_done']:null,
            'teacher_level'=>$row['teacher_weight']>0?$row['teacher_sum']/$row['teacher_weight']:null,
            'student_done'=>$row['student_done'],'teacher_done'=>$row['teacher_done'],'position'=>$row['position']];
    }
    if($kind!=='skill')usort($result,static fn(array $left,array $right):int=>$left['position']<=>$right['position']?:strnatcasecmp((string)$left['title'],(string)$right['title']));
    return $result;
}

function course_announcement_url(int $courseId, int $announcementId): string
{
    $host=(string)($_SERVER['HTTP_HOST']??'127.0.0.1:8080');
    if(!preg_match('/^[A-Za-z0-9.:-]+$/',$host))$host='127.0.0.1:8080';
    $scheme=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')?'https':'http';
    $script=(string)($_SERVER['SCRIPT_NAME']??'/lms/index.php');
    $base=rtrim(str_replace('\\','/',dirname($script)),'/');
    $query=http_build_query(['view'=>'announcements','course'=>$courseId,'announcement'=>$announcementId]);
    return $scheme.'://'.$host.$base.'/?'.$query.'#announcement-'.$announcementId;
}

function create_course_announcement(PDO $pdo, int $courseId, int $teacherId, string $title, string $body, ?bool $mailCronActive=null): ?int
{
    $title=trim($title);$body=trim($body);
    if(!teacher_can_access_course($pdo,$courseId,$teacherId)||$title===''||$body===''||mb_strlen($title)>160||mb_strlen($body)>5000)return null;
    $mailCronActive??=mail_cron_is_active(dirname(__DIR__));
    $ownsTransaction=!$pdo->inTransaction();
    if($ownsTransaction)$pdo->beginTransaction();else $pdo->exec('SAVEPOINT create_course_announcement');
    try{
        $insert=$pdo->prepare('INSERT INTO course_announcements(course_id,created_by,title,body) VALUES(?,?,?,?)');
        $insert->execute([$courseId,$teacherId,$title,$body]);
        $announcementId=(int)$pdo->lastInsertId();
        $pdo->prepare('INSERT OR IGNORE INTO announcement_reads(announcement_id,student_id,read_at) VALUES(?,?,CURRENT_TIMESTAMP)')->execute([$announcementId,$teacherId]);

        $courseQuery=$pdo->prepare('SELECT title FROM courses WHERE id=?');$courseQuery->execute([$courseId]);
        $courseTitle=(string)($courseQuery->fetchColumn()?:'liike');
        $teacherQuery=$pdo->prepare("SELECT u.name
            FROM users u JOIN (
                SELECT teacher_id AS id,0 AS team_order FROM courses WHERE id=?
                UNION ALL
                SELECT teacher_id AS id,1 AS team_order FROM course_teachers WHERE course_id=?
            ) team ON team.id=u.id
            WHERE trim(u.name)<>''
            GROUP BY u.id,u.name
            ORDER BY MIN(team.team_order),u.name");
        $teacherQuery->execute([$courseId,$courseId]);
        $teacherNames=array_map(static fn(array $teacher):string=>(string)$teacher['name'],$teacherQuery->fetchAll(PDO::FETCH_ASSOC));
        $teacherSignature=implode("\n",$teacherNames?:['L’équipe enseignante']);
        $announcementUrl=course_announcement_url($courseId,$announcementId);
        $recipients=$pdo->prepare("SELECT DISTINCT u.id,u.email,u.first_name,u.name
            FROM enrollments e JOIN users u ON u.id=e.student_id
            WHERE e.course_id=? AND e.status='active' AND u.account_status='active' AND trim(u.email)<>''");
        $recipients->execute([$courseId]);
        $queue=$pdo->prepare("INSERT INTO notification_outbox(event,recipient,subject,body,announcement_id,available_at) VALUES(?,?,?,?,?,datetime('now',?))");
        $availability=$mailCronActive?'+'.ANNOUNCEMENT_MAIL_DELAY_SECONDS.' seconds':'+0 seconds';
        foreach($recipients->fetchAll(PDO::FETCH_ASSOC) as $recipient){
            $firstName=trim((string)$recipient['first_name'])?:trim((string)$recipient['name']);
            $emailBody=$firstName.",\n\n".$body
                ."\n\nCette annonce est également disponible dans liike."
                ."\n\n".$teacherSignature
                ."\n\n---"
                ."\n\nRaccourcis vers la page web de l’annonce :"
                ."\n".$announcementUrl;
            $queue->execute(['course.announcement',(string)$recipient['email'],'ANNONCE / '.$courseTitle.' / '.$title,$emailBody,$announcementId,$availability]);
        }
        if($ownsTransaction)$pdo->commit();else $pdo->exec('RELEASE SAVEPOINT create_course_announcement');
        return $announcementId;
    }catch(Throwable $exception){
        if($ownsTransaction&&$pdo->inTransaction())$pdo->rollBack();
        elseif(!$ownsTransaction){$pdo->exec('ROLLBACK TO SAVEPOINT create_course_announcement');$pdo->exec('RELEASE SAVEPOINT create_course_announcement');}
        throw $exception;
    }
}

function archive_course_announcement(PDO $pdo, int $announcementId, int $teacherId): ?int
{
    $query=$pdo->prepare('SELECT course_id FROM course_announcements WHERE id=? AND archived=0');
    $query->execute([$announcementId]);$courseId=(int)($query->fetchColumn()?:0);
    if($courseId<1||!teacher_can_access_course($pdo,$courseId,$teacherId))return null;
    $pdo->prepare("DELETE FROM notification_outbox WHERE event='course.announcement' AND announcement_id=? AND status='pending'")->execute([$announcementId]);
    $pdo->prepare('UPDATE course_announcements SET archived=1 WHERE id=?')->execute([$announcementId]);
    return $courseId;
}

function delete_course_announcement(PDO $pdo, int $announcementId, int $teacherId): ?int
{
    $query=$pdo->prepare('SELECT course_id FROM course_announcements WHERE id=?');
    $query->execute([$announcementId]);$courseId=(int)($query->fetchColumn()?:0);
    if($courseId<1||!teacher_can_access_course($pdo,$courseId,$teacherId))return null;
    $pdo->prepare("DELETE FROM notification_outbox WHERE event='course.announcement' AND announcement_id=? AND status='pending'")->execute([$announcementId]);
    $pdo->prepare('DELETE FROM course_announcements WHERE id=?')->execute([$announcementId]);
    return $courseId;
}

function course_announcements_for_student(PDO $pdo, int $courseId, int $studentId): array
{
    $access=$pdo->prepare("SELECT 1 FROM enrollments WHERE course_id=? AND student_id=? AND status='active'");
    $access->execute([$courseId,$studentId]);
    if(!$access->fetchColumn())return [];
    $query=$pdo->prepare("SELECT a.*,COALESCE(ar.title,a.title) AS title,COALESCE(ar.body,a.body) AS body,u.name AS author_name,r.read_at
        FROM course_announcements a LEFT JOIN users u ON u.id=a.created_by
        LEFT JOIN announcement_reads r ON r.announcement_id=a.id AND r.student_id=?
        LEFT JOIN announcement_recipients ar ON ar.announcement_id=a.id AND ar.student_id=?
        WHERE a.course_id=? AND a.archived=0 AND (a.audience='all' OR ar.student_id IS NOT NULL) ORDER BY a.created_at DESC,a.id DESC");
    $query->execute([$studentId,$studentId,$courseId]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function unread_announcement_count(PDO $pdo, int $courseId, int $studentId): int
{
    return course_announcement_status($pdo,$courseId,$studentId)['unread'];
}

function course_announcement_status(PDO $pdo, int $courseId, int $studentId): array
{
    $query=$pdo->prepare("SELECT COUNT(a.id) AS total,
        COUNT(CASE WHEN a.id IS NOT NULL AND r.announcement_id IS NULL THEN 1 END) AS unread
        FROM enrollments e
        LEFT JOIN course_announcements a ON a.course_id=e.course_id AND a.archived=0 AND (a.audience='all' OR EXISTS(SELECT 1 FROM announcement_recipients ar WHERE ar.announcement_id=a.id AND ar.student_id=e.student_id))
        LEFT JOIN announcement_reads r ON r.announcement_id=a.id AND r.student_id=e.student_id
        WHERE e.course_id=? AND e.student_id=? AND e.status='active'");
    $query->execute([$courseId,$studentId]);$status=$query->fetch(PDO::FETCH_ASSOC)?:[];
    return ['total'=>(int)($status['total']??0),'unread'=>(int)($status['unread']??0)];
}

function mark_course_announcements_read(PDO $pdo, int $courseId, int $studentId): bool
{
    $access=$pdo->prepare("SELECT 1 FROM enrollments WHERE course_id=? AND student_id=? AND status='active'");
    $access->execute([$courseId,$studentId]);
    if(!$access->fetchColumn())return false;
    $pdo->prepare("INSERT OR IGNORE INTO announcement_reads(announcement_id,student_id,read_at)
        SELECT a.id,?,CURRENT_TIMESTAMP FROM course_announcements a WHERE a.course_id=? AND a.archived=0 AND (a.audience='all' OR EXISTS(SELECT 1 FROM announcement_recipients ar WHERE ar.announcement_id=a.id AND ar.student_id=?))")
        ->execute([$studentId,$courseId,$studentId]);
    return true;
}

function unread_announcements_for_user(PDO $pdo, int $userId): array
{
    $role=$pdo->prepare("SELECT role FROM users WHERE id=? AND account_status='active'");
    $role->execute([$userId]);$role=(string)($role->fetchColumn()?:'');
    if($role==='student'){
        $query=$pdo->prepare("SELECT a.id,a.course_id,COALESCE(ar.title,a.title) AS title,COALESCE(ar.body,a.body) AS body,a.created_at,c.title AS course_title,u.name AS author_name
            FROM course_announcements a JOIN courses c ON c.id=a.course_id AND c.archived=0
            JOIN enrollments e ON e.course_id=c.id AND e.student_id=? AND e.status='active'
            LEFT JOIN users u ON u.id=a.created_by
            LEFT JOIN announcement_reads r ON r.announcement_id=a.id AND r.student_id=?
            LEFT JOIN announcement_recipients ar ON ar.announcement_id=a.id AND ar.student_id=e.student_id
            WHERE a.archived=0 AND r.announcement_id IS NULL AND (a.audience='all' OR ar.student_id IS NOT NULL) ORDER BY a.created_at DESC,a.id DESC");
        $query->execute([$userId,$userId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }
    if($role==='teacher'){
        $query=$pdo->prepare("SELECT a.id,a.course_id,a.title,a.body,a.created_at,c.title AS course_title,u.name AS author_name
            FROM course_announcements a JOIN courses c ON c.id=a.course_id AND c.archived=0
            LEFT JOIN users u ON u.id=a.created_by
            LEFT JOIN announcement_reads r ON r.announcement_id=a.id AND r.student_id=?
            WHERE a.archived=0 AND r.announcement_id IS NULL AND (a.created_by IS NULL OR a.created_by<>?)
              AND (c.teacher_id=? OR EXISTS(SELECT 1 FROM course_teachers ct WHERE ct.course_id=c.id AND ct.teacher_id=?))
            ORDER BY a.created_at DESC,a.id DESC");
        $query->execute([$userId,$userId,$userId,$userId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }
    return [];
}

function mark_announcement_read_for_user(PDO $pdo, int $announcementId, int $userId): ?array
{
    $user=$pdo->prepare("SELECT role FROM users WHERE id=? AND account_status='active'");
    $user->execute([$userId]);$role=(string)($user->fetchColumn()?:'');
    if($role==='student'){
        $query=$pdo->prepare("SELECT a.id,a.course_id FROM course_announcements a JOIN courses c ON c.id=a.course_id AND c.archived=0
            JOIN enrollments e ON e.course_id=c.id AND e.student_id=? AND e.status='active' WHERE a.id=? AND a.archived=0 AND (a.audience='all' OR EXISTS(SELECT 1 FROM announcement_recipients ar WHERE ar.announcement_id=a.id AND ar.student_id=e.student_id))");
        $query->execute([$userId,$announcementId]);
    }elseif($role==='teacher'){
        $query=$pdo->prepare("SELECT a.id,a.course_id FROM course_announcements a JOIN courses c ON c.id=a.course_id AND c.archived=0
            WHERE a.id=? AND a.archived=0 AND (c.teacher_id=? OR EXISTS(
                SELECT 1 FROM course_teachers ct WHERE ct.course_id=c.id AND ct.teacher_id=?))");
        $query->execute([$announcementId,$userId,$userId]);
    }else return null;
    $announcement=$query->fetch(PDO::FETCH_ASSOC);
    if(!$announcement)return null;
    $pdo->prepare('INSERT OR IGNORE INTO announcement_reads(announcement_id,student_id,read_at) VALUES(?,?,CURRENT_TIMESTAMP)')->execute([$announcementId,$userId]);
    return $announcement;
}
