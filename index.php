<?php

declare(strict_types=1);

$applicationRoot = is_file(__DIR__ . '/app/bootstrap.php') ? __DIR__ : dirname(__DIR__);

if (is_file($applicationRoot . '/storage/maintenance.flag')) {
    http_response_code(503);
    header('Retry-After: 30');
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>liike · Maintenance</title><body style="font:16px system-ui;max-width:42rem;margin:12vh auto;padding:1.5rem"><h1>Mise à jour en cours</h1><p>liike sera de nouveau disponible dans quelques instants.</p></body></html>';
    exit;
}

require_once $applicationRoot . '/app/bootstrap.php';
require_once $applicationRoot . '/app/actions.php';
require_once $applicationRoot . '/app/views.php';

if(in_array($_GET['view']??'',['learn','shared-content'],true))forms_browser_secret(true);


register_shutdown_function(static function()use($applicationRoot):void{
    // Slow notification transports must not hold this browser's session lock.
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if(function_exists('fastcgi_finish_request'))fastcgi_finish_request();
    if(request_is_background_poll())return;
    run_housekeeping(db(),$applicationRoot);
    try{if(!is_file($applicationRoot.'/storage/maintenance.flag')&&messaging_push_config()&&(!is_file($applicationRoot.'/storage/push-cron.heartbeat')||filemtime($applicationRoot.'/storage/push-cron.heartbeat')<time()-120)){messaging_push_batch(5);}}catch(Throwable $e){error_log('liike push: '.$e->getMessage());}
    if(mail_cron_is_active($applicationRoot))return;
    try{outbox_send_pending_batch(db(),MAIL_OUTBOX_BATCH_SIZE);}catch(Throwable){}
});

if(($_GET['view']??'')==='form-submit')questionnaire_submit_http();
if(($_GET['view']??'')==='todo-save')todo_save_http();
if(($_GET['view']??'')==='todo-state')todo_state_http();
if(($_GET['view']??'')==='todo-reminder')todo_reminder_http();
if(($_GET['view']??'')==='form-responses')questionnaire_results_http();

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['restart_login'])) {
    unset($_SESSION['login_teacher_id'],$_SESSION['student_email_flow'],$_SESSION['student_email_binding']);
}

if($_SERVER['REQUEST_METHOD']==='GET'&&in_array($_GET['view']??'',['discussion-data','discussion-export','notification-status'],true))messaging_http_get((string)$_GET['view']);

if($_SERVER['REQUEST_METHOD']==='GET'&&($_GET['view']??'')==='session-status'){
    $sessionUser=actor();
    http_response_code($sessionUser?200:401);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, private');
    echo json_encode(['authenticated'=>(bool)$sessionUser,'checked_at'=>time(),'csrf'=>$sessionUser?csrf_token():null,'resume_csrf'=>csrf_token(),'user_id'=>$sessionUser?(int)$sessionUser['id']:null],JSON_THROW_ON_ERROR);
    exit;
}

if($_SERVER['REQUEST_METHOD']==='GET'&&in_array($_GET['view']??'',['library-cards','library-index'],true)){
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, private');
    $user=actor();
    if(!$user || $user['role']!=='teacher'){http_response_code($user?403:401);echo json_encode(['error'=>t('Accès interdit.')]);exit;}
    csrf_token();
    session_write_close();
    $bufferLevel=ob_get_level();
    try{
        $ids=null;
        if($_GET['view']==='library-cards'){
            $raw=$_GET['ids']??'';
            if(!is_string($raw)||strlen($raw)>512||!preg_match('/^\d+(?:,\d+)*$/D',$raw))throw new InvalidArgumentException('Requête invalide.');
            $ids=explode(',',$raw);
        }
        $catalog=library_catalog(db(),(int)$user['id'],$ids);
        $payload=['user_id'=>(int)$user['id'],'entries'=>library_search_index($catalog)];
        if($ids!==null){
            ob_start();
            foreach($catalog['pages'] as $page)render_library_card($page,$catalog);
            $payload['html']=ob_get_clean();
        }
        echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    }catch(InvalidArgumentException $exception){http_response_code(400);echo json_encode(['error'=>t($exception->getMessage())]);}
    catch(Throwable $exception){
        while(ob_get_level()>$bufferLevel)ob_end_clean();
        error_log('liike library: '.get_class($exception));
        http_response_code(503);echo json_encode(['error'=>t('Chargement impossible. Réessayez.')]);
    }
    exit;
}

// Keep older clients compatible; /?view=ad is a generic advertising-blocker rule.
if(in_array($_GET['view']??'',['qcm-adaptive','adaptive-qcm'],true))adaptive_qcm_http();
if(in_array($_GET['view']??'',['qcm-adaptive-external','adaptive-qcm-external'],true))adaptive_qcm_external_http();
if($_SERVER['REQUEST_METHOD']==='GET'&&($_GET['view']??'')==='course-enrollment-candidates')course_enrollment_candidates_http();
if($_SERVER['REQUEST_METHOD']==='POST'&&($_POST['action']??'')==='adaptive_qcm_settings')adaptive_qcm_settings();
if($_SERVER['REQUEST_METHOD']==='POST'&&($_POST['action']??'')==='adaptive_qcm_reference')adaptive_qcm_reference();

if($_SERVER['REQUEST_METHOD']==='GET'&&($_GET['view']??'')==='qcm-class-state')qcm_class_http();

if(($_GET['view']??'')==='guest-class-state')qcm_guest_http();
if(($_GET['view']??'')==='progress-report'){
    if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);header('Allow: GET');exit;}
    progress_report_http();
}
if(($_GET['view']??'')==='guest-class'){
    if($_SERVER['REQUEST_METHOD']==='POST'&&($_POST['action']??'')==='guest_class_command'){verify_csrf();qcm_guest_http(true);}
    render_qcm_guest_page();
}
if(($_GET['view']??'')==='shared-content')library_share_http();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if(($_POST['action']??'')==='qcm_class_command')qcm_class_http(true);
    handle_action((string) ($_POST['action'] ?? ''));
}

$verificationToken=$_GET['v']??((($_GET['view']??'')==='verify')?($_GET['token']??''):null);
if ($verificationToken !== null) {
    verify_registration((string)$verificationToken);
}

if (isset($_GET['r'])) {
    render_password_reset((string)$_GET['r']);
    exit;
}

if(($_GET['view']??'')==='student-code'){render_student_code();exit;}

if (!actor()) {
    $publicView=(string)($_GET['view']??'login');
    if($publicView==='register')render_register();
    elseif($publicView==='recover')render_recover();
    elseif($publicView==='join')render_public_join();
    else render_login();
    exit;
}

$user = require_actor();
if(($_GET['view']??'')==='qcm-class'){render_qcm_class_page($user);exit;}
if((int)($_GET['announcement']??0)>0)mark_announcement_read_for_user(db(),(int)$_GET['announcement'],(int)$user['id']);
$view = (string) ($_GET['view'] ?? ($user['role'] === 'teacher' ? 'teacher' : 'student'));
if($view==='activity-grades'&&$user['role']!=='teacher'){http_response_code(403);exit(t('Accès interdit.'));}
if($view==='user-guide'&&isset($_GET['format'])){
    if($_GET['format']!=='pdf'){http_response_code(404);exit;}
    send_user_guide_pdf($user['role']);
}
if($view==='event-download'){
    header('Cache-Control: private, no-store');
    try{
        $item=pathway_event_for_actor(db(),(int)($_GET['item']??0),$user);
        $calendar=pathway_event_ics($item);
        header('Content-Type: text/calendar; charset=UTF-8');
        header('Content-Disposition: attachment; filename="evenement-'.(int)$item['id'].'.ics"');
        header('X-Content-Type-Options: nosniff');
        echo $calendar;
    }catch(InvalidArgumentException $exception){http_response_code(404);header('Content-Type: text/plain; charset=UTF-8');echo t($exception->getMessage());}
    exit;
}
if($view==='student-admin-export'){
    header('Cache-Control: private, no-store');
    try{
        if($user['role']!=='teacher')throw new InvalidArgumentException('Accès interdit.');
        $format=(string)($_GET['format']??'pdf');
        if(!in_array($format,['pdf','markdown'],true))throw new InvalidArgumentException('Export indisponible');
        $studentId=(int)($_GET['student']??0);
        $data=student_admin_export_data(db(),$studentId,(int)$user['id']);
        $filename='suivi-administratif-'.$studentId;
        if($format==='markdown')send_markdown_download(student_admin_export_markdown($data),$filename.'.md');
        send_pdf_download(student_admin_export_pdf_html($data),$filename.'.pdf');
    }catch(InvalidArgumentException $exception){
        http_response_code(403);header('Content-Type: text/plain; charset=UTF-8');echo t($exception->getMessage());
    }catch(Throwable $exception){
        error_log('Student administrative export: '.$exception->getMessage());
        http_response_code(503);header('Content-Type: text/plain; charset=UTF-8');echo t('Export indisponible');
    }
    exit;
}
if($view==='pdf-document'&&$user['role']==='teacher'){
    try{
        $type=($_GET['type']??'course')==='item'?'item':'course';$id=(int)($_GET['id']??0);
        $document=$type==='item'?pathway_page_pdf_html(db(),$id,(int)$user['id']):course_pdf_html(db(),$id,(int)$user['id']);
        header('Content-Type: text/html; charset=UTF-8');header('Cache-Control: private, no-store');echo $document;
    }catch(Throwable $exception){http_response_code(404);echo '<!doctype html><meta charset="utf-8"><p>'.e(t('Document introuvable.')).'</p>';}
    exit;
}
if($view==='pdf-download'){
    $courseId=0;
    try{
        $type=($_GET['type']??'course')==='item'?'item':'course';$id=(int)($_GET['id']??0);
        if($user['role']==='student'){
            if($type!=='item'||!item_is_visible_to_student(db(),$id,(int)$user['id']))throw new TransferException('Étape introuvable.');
            $context=one('SELECT p.title,pi.course_id,pi.is_evaluation,pi.is_controlled_exercise FROM pathway_items pi JOIN pages p ON p.id=pi.page_id WHERE pi.id=?',[$id]);
            $courseId=(int)($context['course_id']??0);
            if(!$context||(bool)$context['is_evaluation']||!empty($context['is_controlled_exercise']))throw new TransferException('Étape introuvable.');
            send_pdf_download(student_pathway_page_pdf_html(db(),$id,(int)$user['id']),'etape-'.mb_strtolower((string)$context['title'],'UTF-8').'.pdf');
        }
        if($user['role']!=='teacher')throw new TransferException('Document introuvable.');
        if($type==='item'){
            $context=one('SELECT p.title,pi.course_id FROM pathway_items pi JOIN pages p ON p.id=pi.page_id WHERE pi.id=?',[$id]);
            $courseId=(int)($context['course_id']??0);
            if(!$context||!teacher_can_access_course(db(),$courseId,(int)$user['id']))throw new TransferException('Étape introuvable.');
            send_pdf_download(pathway_page_pdf_html(db(),$id,(int)$user['id']),'etape-'.mb_strtolower((string)$context['title'],'UTF-8').'.pdf');
        }
        $context=one('SELECT id,title FROM courses WHERE id=?',[$id]);$courseId=(int)($context['id']??0);
        if(!$context||!teacher_can_access_course(db(),$courseId,(int)$user['id']))throw new TransferException('Parcours introuvable.');
        send_pdf_download(course_pdf_html(db(),$id,(int)$user['id']),'parcours-'.mb_strtolower((string)$context['title'],'UTF-8').'.pdf',true);
    }catch(Throwable $exception){
        http_response_code(503);header('Content-Type: text/html; charset=UTF-8');header('Cache-Control: private, no-store');
        $returnRoute=$user['role']==='student'?route('student',$courseId?['course'=>$courseId]:[]):route('pathway',$courseId?['course'=>$courseId]:[]);
        echo '<!doctype html><html lang="'.e(current_language()).'"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.e(t('Export PDF indisponible')).'</title><body style="font:16px system-ui;max-width:42rem;margin:12vh auto;padding:1.5rem"><h1>'.e(t('Export PDF indisponible')).'</h1><p>'.e(import_failure_message($exception)).'</p><p><a href="'.e($returnRoute).'">'.e(t('Retour au parcours')).'</a></p></body></html>';
        exit;
    }
}
if($view==='activity-results'){
    header('Cache-Control: private, no-store');
    if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);header('Allow: GET');exit;}
    if($user['role']!=='teacher'){http_response_code(403);exit(t('Accès interdit.'));}
    // PDF generation must not block navigation in another tab of this session.
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    try{
        $data=activity_results_data(db(),(int)($_GET['item']??0),(int)$user['id']);
        send_pdf_download(activity_results_pdf($data),'resultats-activite-'.$data['item']['id'].'-'.date('Y-m-d').'.pdf');
    }catch(InvalidArgumentException){http_response_code(403);header('Content-Type: text/plain; charset=UTF-8');echo t('Accès interdit.');}
    catch(Throwable $exception){error_log('Activity results export: '.$exception->getMessage());http_response_code(503);header('Content-Type: text/plain; charset=UTF-8');echo t('Export indisponible');}
    exit;
}
if($view==='course-document'){
    header('Cache-Control: private, no-store');
    try{
        if($user['role']!=='teacher')throw new TransferException('Document introuvable.');
        $id=(int)($_GET['id']??0);$bytes=course_docx_bytes(db(),$id,(int)$user['id']);
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename="parcours-'.$id.'.docx"');
        header('Content-Length: '.strlen($bytes));echo $bytes;
    }catch(TransferException $exception){http_response_code(404);header('Content-Type: text/plain; charset=UTF-8');echo t('Document introuvable.');}
    exit;
}
if($view==='document-download'){
    $courseId=0;
    try{
        if($user['role']!=='teacher')throw new TransferException('Document introuvable.');
        $requestedFormat=(string)($_GET['format']??'markdown');$format=in_array($requestedFormat,['markdown','docx','latex'],true)?$requestedFormat:'markdown';$id=(int)($_GET['id']??0);
        $document=pathway_page_document_export(db(),$id,(int)$user['id']);
        $context=one('SELECT course_id FROM pathway_items WHERE id=?',[$id]);$courseId=(int)($context['course_id']??0);
        $base='etape-'.mb_strtolower($document['title'],'UTF-8');
        if($format==='docx')send_docx_download($document['markdown'],$document['title'],$base.'.docx');
        if($format==='latex')send_latex_download($document['markdown'],$document['title'],$base.'.tex');
        send_markdown_download($document['markdown'],$base.'.md');
    }catch(Throwable $exception){
        http_response_code(404);header('Content-Type: text/html; charset=UTF-8');header('Cache-Control: private, no-store');
        echo '<!doctype html><html lang="'.e(current_language()).'"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.e(t('Export indisponible')).'</title><body style="font:16px system-ui;max-width:42rem;margin:12vh auto;padding:1.5rem"><h1>'.e(t('Export indisponible')).'</h1><p>'.e(import_failure_message($exception)).'</p><p><a href="'.e(route('pathway',$courseId?['course'=>$courseId]:[])).'">'.e(t('Retour au parcours')).'</a></p></body></html>';
        exit;
    }
}
$allowed = $user['role'] === 'teacher'
    ? ['discussions','teacher','student-detail','activity-grades','students','library','page-edit','pathway','teacher-preview','teacher-preview-page','pdf-preview','outbox','profile','user-guide']
    : ['discussions','student','learn','competencies','announcements','rewards','profile','join','user-guide'];
if ($user['role'] === 'teacher' && (int)($user['is_superadmin'] ?? 0) === 1) $allowed[] = 'admin';
if (!in_array($view, $allowed, true)) {
    $view = $user['role'] === 'teacher' ? 'teacher' : 'student';
}
if($view==='announcements'&&$user['role']==='student'&&(int)($_GET['announcement']??0)<1){
    [, $announcementCourse]=student_context();
    if($announcementCourse)mark_course_announcements_read(db(),(int)$announcementCourse['id'],(int)$user['id']);
}

render_app($view);
