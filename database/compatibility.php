<?php

declare(strict_types=1);

return static function(PDO $pdo): void {
    $required=[
        'student_email_challenges'=>['id','user_id','purpose','binding','code_hash','expires_at','security_revision'],
        'student_auth_events'=>['scope','recorded_at'],
        'messaging_instance'=>['id','uuid'],
        'registration_limit_alerts'=>['scope','alerted_at'],
        'pwa_logins'=>['user_id','token_hash','expires_at'],
        'schema_migrations'=>['version','name','checksum','applied_at'],
        'users'=>['email_login_enabled','login_blocked_at','security_revision','messaging_uuid','id','first_name','last_name','email','secondary_email','role','login_code','account_status','is_superadmin','language','managed_by','student_first_login_at'],
        'courses'=>['icon','featured_item_id','messaging_uuid','messaging_enabled','id','reference','title','code','teacher_id','archived'],
        'pathway_item_teachers'=>['pathway_item_id','teacher_id'],
        'course_teachers'=>['course_id','teacher_id','added_by'],
        'enrollments'=>['id','course_id','student_id','status','archived_at','pathway_changes_seen_at'],
        'progress_report_links'=>['enrollment_id','token','created_at','enabled'],
        'course_accesses'=>['user_id','course_id','last_accessed_at'],
        'pages'=>['id','reference','title','status','owner_id','revision'],
        'page_share_links'=>['page_id','token','enabled','allow_shared','allow_copy','allow_external','revision'],
        'page_copy_origins'=>['page_id','source_page_id','source_owner_id','source_owner_name'],
        'qcm_guest_sessions'=>['id','page_id','page_block_id','room_token','source_share_token','created_by','host_key_hash','phase','revision','expires_at'],
        'qcm_guest_participants'=>['session_id','participant_hash'],
        'qcm_guest_votes'=>['session_id','participant_hash','question_index','answers'],
        'page_shares'=>['id','page_id','mode','token','created_by','revoked_at'],
        'page_collaborators'=>['page_id','teacher_id','added_by'],
        'page_share_receipts'=>['share_id','teacher_id','page_id'],
        'page_blocks'=>['image_alt','embed_kind','embed_height','submission_mode','submission_required','id','page_id','type','body','position','revision','updated_by','updated_at'],
        'page_objectives'=>['id','page_id','title','position'],
        'pathway_groups'=>['id','course_id','title','position','is_visible'],
        'pathway_items'=>['todo_shared','todo_generation','group_id','id','course_id','page_id','position','access_mode','framework_tracking_enabled','event_data','revision','is_controlled_exercise','quiz_revision','is_evaluation','self_evaluation_enabled','self_evaluation_binary','evaluation_weight','created_at','updated_at'],
        'pathway_item_students'=>['pathway_item_id','student_id'],
        'progress'=>['id','enrollment_id','pathway_item_id','student_level','student_validated_at','completed_at','teacher_level','evaluation_score','evaluation_included','quiz_generation'],
        'student_private_notes'=>['student_id','pathway_item_id','body','updated_at'],
        'course_announcements'=>['audience','request_key','request_hash','id','course_id','created_by','title','body','created_at','archived'],
        'student_followups'=>['id','created_by','course_id','course_title','kind','occurred_at','title','body','revision','request_key','request_hash','created_at','updated_at'],
        'student_followup_participants'=>['followup_id','student_id'],
        'message_templates'=>['id','teacher_id','name','title','body','revision','updated_at'],
        'announcement_recipients'=>['announcement_id','student_id','student_name','title','body','email','cc'],
        'announcement_reads'=>['announcement_id','student_id','read_at'],
        'work_submissions'=>['student_id','pathway_item_id','page_block_id','url','body','status','revision','submitted_at'],
        'work_submission_versions'=>['id','student_id','pathway_item_id','page_block_id','url','body','prompt','title','submitted_at','reopened_at','reopened_by'],
        'qcm_class_sessions'=>['id','pathway_item_id','page_block_id','qcm_key','questions','phase','question_index','revealed','revision'],
        'qcm_class_votes'=>['session_id','student_id','question_index','answers'],
        'qcm_drafts'=>['student_id','pathway_item_id','page_block_id','qcm_key','answers','revision','updated_at'],
        'qcm_exercise_completions'=>['student_id','pathway_item_id','page_block_id','qcm_key','attempt_count','answered_at'],
        'qcm_attempts'=>['student_id','pathway_item_id','page_block_id','qcm_key','score_percent','correct_questions','total_questions','attempt_count','answered_at'],
        'course_skills'=>['id','course_id','code','title'],
        'item_skills'=>['pathway_item_id','skill_id'],
        'reward_types'=>['id','course_id','name','default_points','active'],
        'reward_awards'=>['id','enrollment_id','pathway_item_id','points'],
        'learning_visits'=>['id','student_id','pathway_item_id','visit_token','duration_seconds'],
        'edit_locks'=>['entity_type','entity_id','teacher_id','owner_token','expires_at'],
        'collaboration_comments'=>['id','subject_type','subject_id','author_id','status'],
        'notification_outbox'=>['cc','bcc','id','event','recipient','status','announcement_id','available_at'],
        'tags'=>['id','name','color'],
        'page_tags'=>['page_id','tag_id'],
    ];
    foreach($required as $table=>$columns){
        $exists=(bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=".$pdo->quote($table))->fetchColumn();
        if(!$exists)throw new RuntimeException('Table requise absente : '.$table);
        $available=array_column($pdo->query('PRAGMA table_info('.$pdo->quote($table).')')->fetchAll(PDO::FETCH_ASSOC),'name');
        $missing=array_diff($columns,$available);
        if($missing)throw new RuntimeException('Colonne(s) requise(s) absente(s) dans '.$table.' : '.implode(', ',$missing));
    }
    $version=(int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if($version<1)throw new RuntimeException('La base ne possède aucune version de migration valide.');
};
