<?php
declare(strict_types=1);

/** Small, authoritative snapshot; never loads quiz histories while saving grades. */
function activity_grades_state(PDO $pdo,int $itemId,int $teacherId): array
{
    $q=$pdo->prepare("SELECT pi.*,p.title AS page_title FROM pathway_items pi JOIN pages p ON p.id=pi.page_id JOIN courses c ON c.id=pi.course_id AND c.archived=0
        JOIN users u ON u.id=? AND u.role='teacher' AND u.account_status='active' WHERE pi.id=? AND (pi.is_evaluation=1 OR pi.self_evaluation_enabled=1)");
    $q->execute([$teacherId,$itemId]);$item=$q->fetch(PDO::FETCH_ASSOC);
    if(!$item||!teacher_can_access_course($pdo,(int)$item['course_id'],$teacherId))throw new InvalidArgumentException('Accès interdit.');
    $q=$pdo->prepare("SELECT e.id AS enrollment_id,u.id AS student_id,u.email,u.language,
        CASE WHEN pi.is_evaluation=1 THEN pr.evaluation_score ELSE pr.teacher_level END AS score,pr.student_level,COALESCE(pr.teacher_note,'') AS note,COALESCE(pr.evaluation_included,1) AS included,
        pr.student_validated_at,pr.teacher_validated_at,pr.completed_at,pr.updated_at,
        CASE WHEN pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=u.id)) THEN 1 ELSE 0 END AS accessible
        FROM enrollments e JOIN users u ON u.id=e.student_id AND u.role='student' AND u.account_status='active'
        JOIN pathway_items pi ON pi.course_id=e.course_id AND pi.id=?
        LEFT JOIN progress pr ON pr.enrollment_id=e.id AND pr.pathway_item_id=pi.id
        WHERE e.course_id=? AND e.status='active' ORDER BY e.id");
    $q->execute([$itemId,$item['course_id']]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $works=$item['is_evaluation']?[]:WorkSubmission::courseStates($pdo,(int)$item['course_id']);
    foreach($rows as &$row)$row['can_grade']=(bool)$item['is_evaluation']||!empty($item['self_evaluation_binary'])||($row['accessible']&&WorkSubmission::canReview(false,true,(bool)$row['student_validated_at'],false,false,$works[(int)$row['student_id']][$itemId]??null));
    unset($row);
    return ['item'=>$item,'rows'=>$rows,'snapshot'=>hash('sha256',json_encode([$item,$rows],JSON_THROW_ON_ERROR))];
}

function activity_grades_save(PDO $pdo,int $itemId,int $teacherId,string $snapshot,array $input): array
{
    return QuizAttempts::transaction($pdo,static function()use($pdo,$itemId,$teacherId,$snapshot,$input):array{
        $state=activity_grades_state($pdo,$itemId,$teacherId);
        if(!hash_equals($state['snapshot'],$snapshot))throw new DomainException('Les résultats ou les inscriptions ont changé. Rechargez la page avant de réessayer ; vos saisies restent affichées.');
        $current=array_column($state['rows'],null,'enrollment_id');$values=[];$evaluation=(bool)$state['item']['is_evaluation'];$binary=!empty($state['item']['self_evaluation_binary']);
        if(count($input)!==count($current))throw new InvalidArgumentException('La liste des apprenants est incomplète ou a changé.');
        foreach($input as $row){
            if(!is_array($row)||!is_int($row['enrollment']??null)||!isset($current[$row['enrollment']])||isset($values[$row['enrollment']]))throw new InvalidArgumentException('Apprenant introuvable ou accès non autorisé.');
            if(!is_string($row['score']??null)||!is_string($row['note']??null)||!is_bool($row['included']??null))throw new InvalidArgumentException('Données de saisie invalides.');
            $raw=str_replace(',','.',trim($row['score']));$score=null;
            if($raw!==''){
                if($evaluation){
                    if(!is_numeric($raw)||!is_finite((float)$raw)||(float)$raw<0||(float)$raw>10)throw new InvalidArgumentException('La note doit être comprise entre 0 et 10.');
                    $score=round((float)$raw,2);
                }else{
                    if(!in_array($raw,$binary?['0','1']:['0','1','2','3'],true))throw new InvalidArgumentException('Choisissez une réponse valide.');
                    $score=(float)$raw;
                    if(!$current[$row['enrollment']]['can_grade']&&($current[$row['enrollment']]['score']===null||(float)$current[$row['enrollment']]['score']!==$score))throw new InvalidArgumentException('Attendez la réponse de l’apprenant et les travaux requis avant de confirmer.');
                }
            }
            $note=trim($row['note']);if(mb_strlen($note)>5000)throw new InvalidArgumentException('Le commentaire est limité à 5 000 caractères.');
            $values[$row['enrollment']]=['score'=>$score,'note'=>$note,'included'=>$evaluation?(int)$row['included']:(int)$current[$row['enrollment']]['included']];
        }
        $column=$evaluation?'evaluation_score':'teacher_level';$other=$evaluation?'teacher_level':'evaluation_score';
        $save=$pdo->prepare("INSERT INTO progress(enrollment_id,pathway_item_id,$column,teacher_note,evaluation_included,teacher_validated_at,completed_at,updated_at)
            VALUES(?,?,?,?,?,CASE WHEN ? IS NULL THEN NULL ELSE strftime('%Y-%m-%d %H:%M:%f','now') END,CASE WHEN ? IS NULL THEN NULL ELSE strftime('%Y-%m-%d %H:%M:%f','now') END,strftime('%Y-%m-%d %H:%M:%f','now'))
            ON CONFLICT(enrollment_id,pathway_item_id) DO UPDATE SET $column=excluded.$column,$other=NULL,
                teacher_note=excluded.teacher_note,evaluation_included=excluded.evaluation_included,teacher_validated_at=excluded.teacher_validated_at,
                completed_at=COALESCE(progress.completed_at,excluded.completed_at),updated_at=excluded.updated_at");
        $changed=[];
        foreach($values as $id=>$row){
            $old=$current[$id];$oldScore=$old['score']===null?null:(float)$old['score'];
            if($oldScore===$row['score']&&$old['note']===$row['note']&&(int)$old['included']===$row['included'])continue;
            $save->execute([$id,$itemId,$row['score'],$row['note'],$row['included'],$row['score'],$row['score']]);
            $changed[]=$row+['email'=>$old['email'],'language'=>$old['language']];
        }
        $result=activity_grades_state($pdo,$itemId,$teacherId);
        return ['snapshot'=>$result['snapshot'],'rows'=>$result['rows'],'changed'=>$changed,'item'=>$state['item']];
    });
}

function view_activity_grades(): void
{
    try{
        $id=(int)($_GET['item']??0);$teacher=(int)require_actor()['id'];
        $state=activity_grades_state(db(),$id,$teacher);$data=activity_results_data(db(),$id,$teacher);
    }catch(InvalidArgumentException){http_response_code(403);echo '<p class="empty">'.e(t('Accès interdit.')).'</p>';return;}
    $item=$data['item'];$evaluation=(bool)$item['is_evaluation'];$binary=!empty($item['self_evaluation_binary']);$gradeTitle=$evaluation?t('Éval. /10'):($binary?t('Oui/Non'):t('Autoéval. /3'));$gradeRows=array_column($state['rows'],null,'enrollment_id');$return=route('pathway',['course'=>$item['course_id']]).'#pathway-item-'.$id;
    usort($data['students'],static fn(array $a,array $b):int=>pathway_natural_compare($a['first_name'],$b['first_name'])?:pathway_natural_compare($a['last_name'],$b['last_name'])?:($a['id']<=>$b['id']));
    $sorts=['first'=>t('Prénom'),'last'=>t('Nom'),'class'=>t('Groupe classe'),'state'=>t('Réalisation'),'date'=>t('Date de réalisation'),'score'=>$gradeTitle,'quiz'=>t('QCM /10 (moyenne)'),'note'=>t('Note / Commentaire')];
    $columns=['first'=>t('Apprenant'),'state'=>t('Réalisation'),'score'=>$gradeTitle,'quiz'=>t('QCM /10'),'note'=>t("Note / Commentaire (visible par l'apprenant)")];
    ?><section class="teacher-heading"><div><p class="eyebrow"><?=e(t('Évaluations et commentaires'))?></p><h1><?=e($item['title'])?></h1><p><?=e($item['course_title'])?><?php if($item['group_title']): ?> · <?=e($item['group_title'])?><?php endif; ?></p></div></section>
    <form method="post" data-activity-grades data-snapshot="<?=e($state['snapshot'])?>" data-leave-message="<?=e(t('Des modifications ne sont pas enregistrées. Fermer sans enregistrer ?'))?>" data-saved-message="<?=e(t('Les notes et commentaires ont été enregistrés.'))?>" data-error-message="<?=e(t('Enregistrement impossible. Vos saisies sont conservées.'))?>">
      <?=csrf_field()?><input type="hidden" name="action" value="save_activity_grades"><input type="hidden" name="item_id" value="<?=$id?>">
      <?php if(!$binary): ?><p class="muted-copy"><?=e(t($evaluation?'Une note vide retire la note attribuée. Les résultats des QCM restent inchangés.':'La confirmation est possible après la réponse de l’apprenant et la remise des travaux requis. Un commentaire peut être ajouté à tout moment.'))?></p><?php endif; ?>
      <?php if($binary&&$data['students']): ?><div class="d-flex flex-wrap gap-2 mb-3"><button type="button" class="button secondary" data-grade-all="1"><i class="bi bi-check-circle" aria-hidden="true"></i> <?=e(t('Oui pour tous·tes'))?></button><button type="button" class="button secondary" data-grade-all="0"><i class="bi bi-x-circle" aria-hidden="true"></i> <?=e(t('Non pour tous·tes'))?></button></div><?php endif; ?>
      <?php if(!$data['students']): ?><p class="empty"><?=e(t('Aucun apprenant inscrit à ce parcours.'))?></p><?php else: ?>
      <div class="activity-grades-sort">
        <label for="activity-grade-sort"><?=e(t('Trier par'))?></label>
        <select id="activity-grade-sort" data-grade-sort-select><?php foreach($sorts as $key=>$label): ?><option value="<?=e($key)?>"><?=e($label)?></option><?php endforeach; ?></select>
        <button class="button secondary" type="button" data-grade-sort-direction data-ascending="<?=e(t('Croissant'))?>" data-descending="<?=e(t('Décroissant'))?>" aria-label="<?=e(t('Inverser le tri'))?>"><i class="bi bi-sort-up" aria-hidden="true"></i><span><?=e(t('Croissant'))?></span></button>
      </div>
      <div class="activity-grades-table"><table><thead><tr><?php foreach($columns as $key=>$label): ?><th scope="col" data-grade-column="<?=e($key==='first'?'first last class':($key==='state'?'state date':$key))?>" <?=$key==='first'?'aria-sort="ascending"':''?>><button type="button" data-grade-sort="<?=e($key)?>" aria-label="<?=e(t('Trier par :column',['column'=>$sorts[$key]]))?>"><span><?=e($label)?></span><i class="bi <?=$key==='first'?'bi-arrow-up':'bi-arrow-down-up'?>" aria-hidden="true"></i></button></th><?php endforeach; ?></tr></thead><tbody>
      <?php foreach($data['students'] as $student): $enrollment=(int)$student['enrollment_id']; ?>
        <tr data-grade-row="<?=$enrollment?>" data-grade-first="<?=e($student['first_name'])?>" data-grade-last="<?=e($student['last_name'])?>" data-grade-class="<?=e($student['class_group'])?>"><td><strong><?=e(progress_report_name($student))?></strong><small><?=e(progress_report_contact($student))?></small></td>
        <td data-label="<?=e(t('Réalisation'))?>"><span data-grade-state><?=e(t($student['state']))?></span><small data-grade-date="<?=e($student['completed_at']?:$student['teacher_validated_at']??'')?>"><?=e(progress_pdf_date($student['completed_at']?:$student['teacher_validated_at'],true))?></small></td>
        <td data-label="<?=e($gradeTitle)?>"><?php $grade=$gradeRows[$enrollment]; if($evaluation): ?><input class="form-control" type="text" inputmode="decimal" data-grade-score value="<?=e($grade['score']===null?'':(string)$grade['score'])?>" aria-label="<?=e($gradeTitle.' · '.progress_report_name($student))?>" autocomplete="off"><label class="check plain mt-2"><input type="checkbox" data-grade-included <?=$student['evaluation_included']?'checked':''?>> <?=e(t('Dans la moyenne'))?></label>
        <?php else: ?>
          <small><?=e(t('Apprenant'))?> : <?=e($student['student_validated_at']?($binary?self_evaluation_answer($item,$student['student_level']):progress_pdf_score($student['student_level'],'3')):'-')?></small>
          <input type="hidden" data-grade-score value="<?=e($grade['score']===null?'':(string)(int)$grade['score'])?>" <?=$grade['can_grade']?'':'disabled'?>>
          <fieldset class="activity-grade-picker" aria-label="<?=e($gradeTitle.' · '.progress_report_name($student))?>">
            <div class="activity-grade-options<?=$binary?' is-binary':''?>">
            <?php foreach($binary?[1,0]:[0,1,2,3] as $level): ?>
              <label class="activity-grade-option"><input type="radio" name="grade_level_<?=$enrollment?>" data-grade-choice value="<?=$level?>" <?=$grade['score']!==null&&(int)$grade['score']===$level?'checked':''?> <?=$grade['can_grade']?'':'disabled'?>><span><?=e($binary?self_evaluation_answer($item,$level):(string)$level)?></span></label>
            <?php endforeach; ?>
            </div>
          </fieldset>
        <?php endif; ?></td>
        <td data-label="<?=e(t('QCM /10'))?>"><?php foreach($student['quizzes'] as $quiz): $attempt=$quiz['attempt'];$quizScore=$attempt?(!empty($attempt['adaptive'])?(float)$attempt['score_percent']/10:10*(int)$attempt['correct_questions']/max(1,(int)$attempt['total_questions'])):null; ?><div><strong data-grade-quiz-score="<?=e($quizScore===null?'':(string)$quizScore)?>"><?=e(progress_pdf_score($quizScore,'10'))?></strong><small><?=e($quiz['title'])?><?php if($attempt): ?> · <?=e(progress_pdf_date($attempt['answered_at'],true))?><?php endif; ?></small></div><?php endforeach; if(!$student['quizzes'])echo '-'; ?></td>
        <td data-label="<?=e(t('Note / Commentaire'))?>"><textarea class="form-control" rows="2" maxlength="5000" data-grade-note aria-label="<?=e(t('Note / Commentaire').' · '.progress_report_name($student))?>"><?=e($student['teacher_note']??'')?></textarea>
          <?php if(!$evaluation): ?><button type="button" class="activity-grade-clear" data-grade-clear aria-label="<?=e(t('Effacer le résultat et le commentaire').' · '.progress_report_name($student))?>"><?=e(t('Effacer'))?></button><?php endif; ?>
          <?php foreach($student['works'] as $work): ?><details><summary><?=e($work['title'])?></summary><?php if($work['url']): ?><a href="<?=e($work['url'])?>" target="_blank" rel="noopener noreferrer"><?=e(t('Ouvrir'))?></a><?php endif; ?><div><?=nl2br(e($work['body']))?></div></details><?php endforeach; ?></td></tr>
      <?php endforeach; ?></tbody></table></div><?php endif; ?>
      <p data-grade-status role="status" aria-live="polite"></p><div class="activity-grades-actions"><button type="submit" class="button primary" <?=$data['students']?'':'disabled'?>><i class="bi bi-check-lg" aria-hidden="true"></i> <?=e(t('Enregistrer'))?></button><a class="button secondary" href="<?=e($return)?>"><?=e(t('Fermer'))?></a></div>
    </form><script src="assets/activity-grades.js?v=4" defer></script><?php
}
