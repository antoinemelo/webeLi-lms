<?php

declare(strict_types=1);

function uploaded_json(string $field): array
{
    $file=$_FILES[$field]??null;
    if(!is_array($file)||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new TransferException('Sélectionnez un fichier JSON valide.');
    if((int)($file['size']??0)>25*1024*1024)throw new TransferException('Le fichier dépasse la limite de 25 Mo.');
    $contents=file_get_contents((string)$file['tmp_name']);if($contents===false)throw new TransferException('Le fichier ne peut pas être lu.');
    try{$decoded=json_decode($contents,true,512,JSON_THROW_ON_ERROR);}catch(JsonException){throw new TransferException('Le JSON est invalide.');}
    if(!is_array($decoded))throw new TransferException('Le document JSON doit être un objet.');return $decoded;
}

function send_json_download(array $document, string $filename): never
{
    header('Content-Type: application/json; charset=UTF-8');
    header('Content-Disposition: attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/','-',basename($filename)).'"');
    header('Cache-Control: no-store');
    echo json_encode($document,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);exit;
}

function uploaded_csv(string $field): string
{
    $file=$_FILES[$field]??null;
    if(!is_array($file)||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new TransferException('Sélectionnez un fichier CSV valide.');
    if((int)($file['size']??0)>2*1024*1024)throw new TransferException('Le fichier CSV dépasse la limite de 2 Mo.');
    $contents=file_get_contents((string)$file['tmp_name']);
    if($contents===false)throw new TransferException('Le fichier CSV ne peut pas être lu.');
    return $contents;
}

function send_csv_download(string $contents, string $filename): never
{
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/','-',basename($filename)).'"');
    header('Content-Length: '.strlen($contents));
    header('Cache-Control: private, no-store');
    echo $contents;exit;
}

function import_failure_message(Throwable $exception): string
{
    if (!$exception instanceof TransferException) return t('Import impossible : le fichier entre en conflit avec les données existantes.');
    $message=$exception->getMessage();
    foreach([
        'Import arrêté : page(s) absente(s) de la bibliothèque : '=>'Import arrêté : page(s) absente(s) de la bibliothèque : :details',
        'Import arrêté : parcours absent : '=>'Import arrêté : parcours absent : :details',
        'Le courriel '=>'Le courriel :details',
        'La génération PDF a échoué. '=>'La génération PDF a échoué. :details',
    ] as $prefix=>$key)if(str_starts_with($message,$prefix))return t($key,['details'=>substr($message,strlen($prefix))]);
    return t($message);
}

function student_directory_return_params(?int $studentId=null): array
{
    $params=[];
    if($studentId!==null&&$studentId>0){
        $params['student']=$studentId;
        $tab=(string)($_POST['return_admin_tab']??'');
        if(in_array($tab,['information','enrollments','history'],true))$params['admin_tab']=$tab;
    }
    $search=mb_substr(trim((string)($_POST['return_search']??'')),0,200);
    $group=mb_substr(trim((string)($_POST['return_group']??'')),0,100);
    $course=max(0,(int)($_POST['return_course']??0));
    if($search!=='')$params['search']=$search;
    if($group!=='')$params['group']=$group;
    if($course>0)$params['course_filter']=$course;
    return $params;
}

function registration_guard(string $role): void
{
    if (!app_mail_form_valid('register', $_POST)) {
        flash('Formulaire expiré. Rechargez la page.', 'error');
        redirect('register', ['role'=>$role]);
    }
    $email = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
    $notices=[];
    if (!app_public_mail_allowed($email,purpose:'registration',limits:$notices)) {
        registration_notify_limits(db(),$notices);
        flash('Trop de demandes d’inscription ont été reçues. Patientez 15 minutes avant de réessayer.', 'error');
        redirect('register', ['role'=>$role]);
    }
    $ipHash = app_public_mail_ip_hash();
    // Expired accounts must release their places before enforcing registration quotas.
    purge_expired_registrations();
    $ipAttempts = (int)(one("SELECT COUNT(*) AS n FROM registration_attempts WHERE ip_hash=? AND attempted_at>=datetime('now','-15 minutes')", [$ipHash])['n'] ?? 0);
    $globalAttempts = (int)(one("SELECT COUNT(*) AS n FROM registration_attempts WHERE accepted=1 AND attempted_at>=datetime('now','-1 hour')")['n'] ?? 0);
    $dailyAttempts = (int)(one("SELECT COUNT(*) AS n FROM registration_attempts WHERE accepted=1 AND attempted_at>=datetime('now','-1 day')")['n'] ?? 0);
    $pendingAccounts = (int)(one("SELECT COUNT(*) AS n FROM users WHERE account_status='pending' AND managed_by IS NULL")['n'] ?? 0);
    // Timing and honeypot were checked with the single-use token above.
    $allowed = registration_is_allowed('',2,$ipAttempts,$globalAttempts,$dailyAttempts,$pendingAccounts);
    run('INSERT INTO registration_attempts(ip_hash,accepted) VALUES(?,?)', [$ipHash,$allowed?1:0]);
    foreach([
        ['registration:ip:'.$ipHash,900,REGISTRATION_IP_ATTEMPTS_15_MINUTES,$ipAttempts+1],
        ['registration:global',3600,REGISTRATION_ACCEPTED_PER_HOUR,$globalAttempts+(int)$allowed],
        ['registration:global',86400,REGISTRATION_ACCEPTED_PER_DAY,$dailyAttempts+(int)$allowed],
        ['registration:pending',900,REGISTRATION_PENDING_LIMIT,$pendingAccounts],
    ] as [$scope,$window,$limit,$count])if($count>=$limit)$notices[]=compact('scope','window','limit');
    registration_notify_limits(db(),$notices);
    if (!$allowed) {
        flash('Trop de demandes d’inscription ont été reçues. Patientez 15 minutes avant de réessayer.', 'error');
        redirect('register', ['role'=>$role]);
    }
}

function issue_account_verification(int $userId, string $email, string $firstName, string $code, ?string $language = null): bool
{
    // 128 bits restent largement suffisants pour un lien valable 15 minutes et
    // produisent une URL courte que les relais de messagerie ne replient pas.
    $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    run("UPDATE users SET verification_token_hash=?,verification_expires_at=? WHERE id=? AND account_status='pending'", [
        hash('sha256',$token),
        (string)(time()+REGISTRATION_VERIFICATION_SECONDS),
        $userId,
    ]);
    $url = verification_url($token);
    $language = normalize_language($language) ?? current_language();
    $messageId = enqueue('account.verification',$email,t('Activez votre compte liike dans les 15 minutes', [], $language),
        t("Bonjour :name,\n\nVotre identifiant est :code.\n\nActivez votre compte dans les 15 minutes :\n:url\n\nSans validation, le compte sera automatiquement supprimé.", ['name'=>$firstName,'code'=>$code,'url'=>$url], $language));
    return try_send_outbox($messageId);
}

function verify_registration(string $token): never
{
    $token=trim($token);
    purge_expired_registrations();
    // Les jetons hexadécimaux de 64 caractères restent acceptés afin de ne pas
    // invalider les courriels émis avant le passage aux URL courtes.
    if (!preg_match('/^(?:[A-Za-z0-9_-]{22}|[a-f0-9]{64})$/', $token)) {
        flash('Ce lien de validation est invalide ou expiré.', 'error');
        redirect('login');
    }
    $user = verification_user(db(),hash('sha256',$token));
    if (!$user) {
        flash('Ce lien de validation est invalide ou expiré. Le compte non validé a été supprimé.', 'error');
        redirect('login');
    }
    $verificationLanguage = normalize_language((string)($user['language'] ?? ''));
    if ($verificationLanguage !== null) use_language($verificationLanguage);
    if ($user['account_status'] === 'pending') {
        db()->beginTransaction();
        try {
            // Le jeton reste associé au compte jusqu'à son échéance : les filtres
            // de messagerie peuvent ouvrir le lien avant le clic de l'utilisateur.
            $activate=db()->prepare("UPDATE users SET account_status='active',email_verified_at=CURRENT_TIMESTAMP WHERE id=? AND account_status='pending'");
            $activate->execute([$user['id']]);
            if ($activate->rowCount()===1 && $user['role'] === 'teacher') {
                run('INSERT INTO courses(reference,title,code,description,teacher_id,accent) VALUES(?,?,?,?,?,?)', [new_entity_reference('COURSE'),$user['pending_course_title']?:'Mon premier cours','COURS-'.$user['id'],'Votre premier parcours pédagogique.',$user['id'],'#6d5dfc']);
                $courseId = (int)db()->lastInsertId();
                foreach ([['Persévérance','🌱',1],['Curiosité','🔎',1],['Entraide','🤝',1],['Travail soigné','✨',1]] as [$name,$icon,$points]) {
                    run('INSERT INTO reward_types(course_id,name,icon,color,default_points) VALUES(?,?,?,?,?)', [$courseId,$name,$icon,'#6d5dfc',$points]);
                }
                run('UPDATE users SET pending_course_title=NULL WHERE id=?', [$user['id']]);
            }
            db()->commit();
        } catch (Throwable $exception) {
            db()->rollBack();
            throw $exception;
        }
    }
    flash(t('Votre courriel est validé. Votre compte est maintenant actif ; vous pouvez vous connecter avec :code.', ['code'=>$user['login_code']]));
    redirect('login');
}

function issue_password_reset(array $user): bool
{
    $token=rtrim(strtr(base64_encode(random_bytes(16)),'+/','-_'),'=');
    run("UPDATE users SET password_reset_token_hash=?,password_reset_expires_at=? WHERE id=? AND role='teacher' AND account_status='active'",[
        hash('sha256',$token),(string)(time()+PASSWORD_RESET_SECONDS),$user['id'],
    ]);
    $language=normalize_language((string)($user['language']??''))??current_language();
    $url=password_reset_url($token);
    $messageId=enqueue('password.reset',(string)$user['email'],t('Réinitialisation de votre mot de passe liike',[],$language),
        t("Bonjour :name,\n\nDéfinissez un nouveau mot de passe dans les 15 minutes :\n:url\n\nSi vous n’êtes pas à l’origine de cette demande, ignorez ce message.",['name'=>$user['first_name'],'url'=>$url],$language));
    return try_send_outbox($messageId);
}

function send_student_code_reminder(array $user): bool
{
    $language=normalize_language((string)($user['language']??''))??current_language();
    $messageId=enqueue('credentials.reminder',(string)$user['email'],t('Votre code personnel liike',[],$language),
        t("Bonjour :name,\n\nVotre code personnel est :code.\n\nUtilisez l’onglet Apprenant pour vous connecter.",['name'=>$user['first_name'],'code'=>$user['login_code']],$language));
    return try_send_outbox($messageId);
}

function open_authenticated_session(array $user,bool $emailVerified=false): never
{
    $studentSessionToken=null;
    if($user['role']==='student'){
        if(!empty($user['email_login_enabled'])&&!$emailVerified)student_email_begin($user,'login');
        $studentSessionToken=start_student_session(db(),(int)$user['id'],(int)$user['security_revision']);
        if($studentSessionToken===null){
            unset($_SESSION['user_id'],$_SESSION['student_session_token'],$_SESSION['login_teacher_id']);
            flash('Toutes les sessions de ce compte ont été déconnectées, car une connexion simultanée a été détectée. Reconnectez-vous pour ouvrir une seule session.','error');
            redirect('login');
        }
    }
    session_regenerate_id(true);
    unset($_SESSION['login_teacher_id'],$_SESSION['pwa_session_hash'],$_SESSION['student_session_token']);
    $_SESSION['user_id']=(int)$user['id'];
    if($studentSessionToken!==null){
        $_SESSION['student_session_token']=$studentSessionToken;
        $_SESSION['student_pathway_change_window']=begin_student_pathway_change_session(db(),(int)$user['id']);
    }
    $profileLanguage=normalize_language((string)($user['language']??''));
    if($profileLanguage!==null)use_language($profileLanguage);
    if(($_POST['pwa_mode']??'')==='1'&&($_POST['remember_pwa']??'')==='1'){
        $remembered=issue_pwa_login(db(),(int)$user['id'],(int)$user['security_revision']);
        set_pwa_cookie($remembered['token'],$remembered['expires_at']);
    }elseif(($_POST['pwa_mode']??'')==='1'){forget_pwa_cookie(db());}
    flash(t('Bienvenue :name !',['name'=>$user['first_name']]));
    if(!empty($_SESSION['pending_progress_report_enrollment'])){
        $enrollment=(int)$_SESSION['pending_progress_report_enrollment'];unset($_SESSION['pending_progress_report_enrollment']);
        redirect('progress-report',['enrollment'=>$enrollment]);
    }
    if($user['role']==='student'&&!empty($_SESSION['pending_join_course_code']))redirect('join');
    unset($_SESSION['pending_join_course_code']);
    if(!empty($_SESSION['pending_library_share'])&&($user['role']==='teacher'||($_SESSION['pending_library_mode']??'')==='external')){
        $share=(string)$_SESSION['pending_library_share'];$mode=(string)($_SESSION['pending_library_mode']??'');unset($_SESSION['pending_library_share'],$_SESSION['pending_library_mode']);
        redirect('shared-content',['share'=>$share,'mode'=>$mode]);
    }
    redirect($user['role']==='teacher'?'teacher':'student');
}

function handle_action(string $action): never
{
    handle_security_action($action);
    if(str_starts_with($action,'messaging_'))messaging_http_action($action);
    if($action==='pwa_resume'){
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, private');
        $expected=(int)($_POST['expected_user_id']??0);
        $current=actor();
        if(($_POST['pwa_mode']??'')!=='1'){
            http_response_code(400);echo json_encode(['authenticated'=>false]);exit;
        }
        if($current){
            if($expected>0&&$expected!==(int)$current['id']){http_response_code(409);echo json_encode(['authenticated'=>false]);exit;}
            $user=$current;
        }else{
            $token=pwa_cookie_token();$user=pwa_login_user(db(),$token);
            if(!$user){set_pwa_cookie('',time()-3600);http_response_code(401);echo json_encode(['authenticated'=>false]);exit;}
            if($expected>0&&$expected!==(int)$user['id']){http_response_code(409);echo json_encode(['authenticated'=>false]);exit;}
            // Keep the old session anonymous: concurrent polls with its cookie must not
            // create another cookie that would overwrite the newly authenticated session.
            unset($_SESSION['user_id'],$_SESSION['pwa_session_hash'],$_SESSION['student_session_token'],$_SESSION['login_teacher_id'],$_SESSION['csrf']);
            session_regenerate_id(false);
            $_SESSION['user_id']=(int)$user['id'];
            $_SESSION['pwa_session_hash']=hash('sha256',$token);
            if($user['role']==='student')$_SESSION['student_pathway_change_window']=begin_student_pathway_change_session(db(),(int)$user['id']);
            $language=normalize_language((string)($user['language']??''));if($language!==null)use_language($language);
        }
        $destination=$user['role']==='student'&&!empty($_SESSION['pending_join_course_code'])?'join':($user['role']==='teacher'?'teacher':'student');
        echo json_encode(['authenticated'=>true,'csrf'=>csrf_token(),'user_id'=>(int)$user['id'],'location'=>route($destination)],JSON_THROW_ON_ERROR);exit;
    }

    if ($action === 'login_continue') {
        unset($_SESSION['student_email_flow'],$_SESSION['student_email_binding']);
        $_SESSION['login_remember_pwa']=(($_POST['pwa_mode']??'')==='1'&&($_POST['remember_pwa']??'')==='1');
        set_login_language((string)($_POST['language'] ?? ''));
        use_language((string)($_SESSION['login_language'] ?? 'fr'));
        $identifier = trim((string)($_POST['identifier'] ?? ''));
        $user=$identifier!==''?one("SELECT * FROM users WHERE lower(login_code)=lower(?) AND account_status='active' AND login_blocked_at IS NULL",[$identifier]):null;
        if(!$user){
            unset($_SESSION['login_teacher_id']);
            flash('Nom d’utilisateur inconnu.','error');
            redirect('login');
        }
        if($user['role']==='teacher'){
            $_SESSION['login_teacher_id']=(int)$user['id'];
            redirect('login');
        }
        open_authenticated_session($user);
    }

    if ($action === 'login_password') {
        $_SESSION['login_remember_pwa']=(($_POST['pwa_mode']??'')==='1'&&($_POST['remember_pwa']??'')==='1');
        set_login_language((string)($_POST['language'] ?? ''));
        use_language((string)($_SESSION['login_language'] ?? 'fr'));
        $teacherId=(int)($_SESSION['login_teacher_id']??0);
        $user=$teacherId>0?one("SELECT * FROM users WHERE id=? AND role='teacher' AND account_status='active'",[$teacherId]):null;
        if(!$user){unset($_SESSION['login_teacher_id']);flash('La tentative de connexion a expiré. Recommencez avec votre nom d’utilisateur.','error');redirect('login');}
        if(!password_verify((string)($_POST['password']??''),(string)$user['password_hash'])){
            flash('Mot de passe incorrect.','error');
            redirect('login');
        }
        open_authenticated_session($user);
    }

    if ($action === 'request_password_reset') {
        if (!app_mail_form_valid('request_password_reset', $_POST)) {
            flash('Formulaire expiré. Rechargez la page.', 'error');
            redirect('recover');
        }
        $email=is_string($_POST['email']??null)?mb_strtolower(trim($_POST['email']),'UTF-8'):'';
        $ipHash=hash('sha256',(string)($_SERVER['REMOTE_ADDR']??'unknown'));
        $emailHash=hash('sha256',$email);
        if(app_public_mail_allowed($email) && password_reset_request_allowed(db(),$ipHash,$emailHash)){
            record_password_reset_request(db(),$ipHash,$emailHash);
            $account=filter_var($email,FILTER_VALIDATE_EMAIL)?one("SELECT * FROM users WHERE lower(email)=? AND account_status='active'",[$email]):null;
            if($account){
                if($account['role']==='teacher')issue_password_reset($account);
                else send_student_code_reminder($account);
            }
        }
        flash('Si cette adresse correspond à un compte actif, les informations de récupération ont été envoyées.');
        redirect('login');
    }

    if ($action === 'reset_password') {
        $token=trim((string)($_POST['reset_token']??''));
        $password=(string)($_POST['new_password']??'');
        $confirmation=(string)($_POST['new_password_confirm']??'');
        $account=preg_match('/^[A-Za-z0-9_-]{22}$/',$token)?password_reset_user(db(),hash('sha256',$token)):null;
        if(!$account){flash('Ce lien de réinitialisation est invalide ou expiré.','error');redirect('recover');}
        $language=normalize_language((string)($account['language']??''));if($language!==null)use_language($language);
        if(mb_strlen($password)<8){flash('Le nouveau mot de passe doit contenir au moins 8 caractères.','error');redirect('reset-password',['r'=>$token]);}
        if($password!==$confirmation){flash('La confirmation du nouveau mot de passe ne correspond pas.','error');redirect('reset-password',['r'=>$token]);}
        run('UPDATE users SET password_hash=?,password_reset_token_hash=NULL,password_reset_expires_at=NULL WHERE id=? AND role=?',[password_hash($password,PASSWORD_DEFAULT),$account['id'],'teacher']);
        flash('Votre mot de passe a été réinitialisé. Vous pouvez maintenant vous connecter.');
        redirect('login');
    }

    if ($action === 'logout') {
        messaging_push_forget();
        $account=actor();
        if(isset($_SESSION['pwa_session_hash']))revoke_pwa_login(db(),(int)($_SESSION['user_id']??0),(string)$_SESSION['pwa_session_hash']);
        forget_pwa_cookie(db());
        $studentId=(int)($_SESSION['user_id']??0);$studentToken=(string)($_SESSION['student_session_token']??'');
        if($studentId>0&&$studentToken!=='')close_student_session(db(),$studentId,$studentToken);
        if($account&&$account['role']==='teacher')release_edit_locks(db(),(int)$account['id']);
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        redirect('login');
    }

    if ($action === 'register') {
        $language = normalize_language((string)($_POST['language'] ?? '')) ?? current_language();
        set_login_language($language);
        use_language($language);
        $role = ($_POST['role'] ?? 'student') === 'teacher' ? 'teacher' : 'student';
        $requestedCourseCode=$role==='student'?trim((string)($_POST['course_code']??'')):'';
        if($requestedCourseCode!=='')$_SESSION['pending_join_course_code']=$requestedCourseCode;
        registration_guard($role);
        $firstName = trim((string)($_POST['first_name'] ?? ''));
        $lastName = mb_strtoupper(trim((string)($_POST['last_name'] ?? '')), 'UTF-8');
        $email = mb_strtolower(trim((string)($_POST['email'] ?? '')), 'UTF-8');
        $phone = trim((string)($_POST['phone'] ?? '')) ?: null;
        $compactFirstName = preg_replace('/\s+/u', '', $firstName) ?? '';
        $compactLastName = preg_replace('/\s+/u', '', $lastName) ?? '';
        if (mb_strlen($compactFirstName) < 2 || mb_strlen($compactLastName) < 3
            || mb_strlen($firstName) > 80 || mb_strlen($lastName) > 80
            || preg_match('/[^\p{L}\p{M} \x{2019}\x{02BC}\x{0027}-]/u', $firstName.$lastName) !== 0
            || !app_mail_address_valid($email)) {
            flash('Prénom, nom et courriel valides sont requis.', 'error');
            redirect('register', ['role'=>$role]);
        }
        $existing = one('SELECT * FROM users WHERE lower(email)=?', [$email]);
        if ($existing) {
            if ($existing['account_status'] === 'pending') {
                issue_account_verification((int)$existing['id'],$existing['email'],$existing['first_name'],$existing['login_code'],$existing['language'] ?? $language);
            }
            flash('Si cette adresse peut être inscrite, un courriel de validation valable 15 minutes a été envoyé.');
            redirect('login');
        }

        $classGroup = $role === 'student' ? trim((string)($_POST['class_group'] ?? '')) : '';
        $password = (string)($_POST['password'] ?? '');
        $passwordConfirmation = (string)($_POST['password_confirm'] ?? '');
        $requestedIdentifier = mb_strtolower(trim((string)($_POST['identifier'] ?? '')), 'UTF-8');
        $courseTitle = trim((string)($_POST['course_title'] ?? ''));
        $joinCourse=$requestedCourseCode!==''?find_joinable_course(db(),$requestedCourseCode):null;
        if ($role === 'student' && $classGroup === '') {
            flash('Le groupe classe est requis pour un compte apprenant.', 'error');
            redirect('register', ['role'=>'student']);
        }
        if($role==='student'&&$requestedCourseCode!==''&&!$joinCourse){
            flash('Ce code ne correspond à aucun cours disponible.', 'error');
            redirect('register',['role'=>'student','course_code'=>$requestedCourseCode]);
        }
        if ($role === 'teacher') {
            if (!preg_match('/^[\p{L}\p{N}._-]{3,40}$/u', $requestedIdentifier)) {
                flash('Choisissez un identifiant de 3 à 40 caractères, sans espace.', 'error');
                redirect('register', ['role'=>'teacher']);
            }
            if (mb_strlen($password) < 8 || $password !== $passwordConfirmation) {
                flash('Le mot de passe doit contenir au moins 8 caractères et sa confirmation doit correspondre.', 'error');
                redirect('register', ['role'=>'teacher']);
            }
            if ($courseTitle === '') {
                flash('Indiquez le nom de votre premier cours.', 'error');
                redirect('register', ['role'=>'teacher']);
            }
        }

        $baseCode = $role === 'student' ? student_code($firstName, $lastName) : $requestedIdentifier;
        $initials = mb_strtoupper(mb_substr($compactFirstName,0,1).mb_substr($compactLastName,0,1),'UTF-8');
        $colors = ['#ef6a8a','#2da58d','#e49b35','#4178d0','#7f62d9'];
        // Reserve the write lock before choosing a code: classmates can share its base.
        db()->exec('BEGIN IMMEDIATE');
        try {
            $existing=one('SELECT * FROM users WHERE lower(email)=?',[$email]);
            if(!$existing){
                $code = unique_login_code($baseCode, $role === 'student');
                run("INSERT INTO users(name,first_name,last_name,email,role,initials,color,class_group,phone,login_code,password_hash,account_status,pending_course_title,language,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,'pending',?,?,CURRENT_TIMESTAMP)", [
                    $firstName.' '.$lastName,$firstName,$lastName,$email,$role,$initials,
                    $colors[abs(crc32($email))%count($colors)],$classGroup,$phone,$code,
                    $role === 'teacher' ? password_hash($password, PASSWORD_DEFAULT) : null,
                    $role === 'teacher' ? $courseTitle : null,$language,
                ]);
                $newUserId = (int)db()->lastInsertId();
                if($joinCourse)run('INSERT INTO enrollments(course_id,student_id) VALUES(?,?)',[$joinCourse['id'],$newUserId]);
            }
            db()->exec('COMMIT');
            if($joinCourse&&!$existing)unset($_SESSION['pending_join_course_code']);
        } catch (Throwable $exception) {
            db()->exec('ROLLBACK');
            if (is_pending_registration_limit($exception)) {
                registration_notify_limits(db(),[['scope'=>'registration:pending','window'=>900,'limit'=>REGISTRATION_PENDING_LIMIT]]);
                flash('Le plafond de comptes en attente est atteint. Réessayez après leur validation ou leur expiration.', 'error');
                redirect('register', ['role'=>$role]);
            }
            throw $exception;
        }
        if($existing){
            if($existing['account_status']==='pending')issue_account_verification((int)$existing['id'],$existing['email'],$existing['first_name'],$existing['login_code'],$existing['language']??$language);
            flash('Si cette adresse peut être inscrite, un courriel de validation valable 15 minutes a été envoyé.');
            redirect('login');
        }
        $sent = issue_account_verification($newUserId,$email,$firstName,$code,$language);
        if((int)one("SELECT COUNT(*) AS n FROM users WHERE account_status='pending' AND managed_by IS NULL")['n']>=REGISTRATION_PENDING_LIMIT){
            registration_notify_limits(db(),[['scope'=>'registration:pending','window'=>900,'limit'=>REGISTRATION_PENDING_LIMIT]]);
        }
        flash(t($sent
            ? 'Un courriel de validation a été envoyé. Le lien reste valable 15 minutes.'
            : 'Votre demande est enregistrée pour 15 minutes. Le courriel de validation est dans la boîte d’envoi et doit être expédié par le service mail.'));
        redirect('login');
    }

    $user = require_actor();
    if($action==='save_library_share'){
        $pageId=(int)($_POST['page_id']??0);$courseId=(int)($_POST['return_course']??0);
        $json=str_contains($_SERVER['HTTP_ACCEPT']??'','application/json');
        $status=200;
        try{
            if($user['role']!=='teacher')throw new InvalidArgumentException('Partage non autorisé.');
            $modes=isset($_POST['stop_sharing'])?[]:($_POST['modes']??[]);
            if(!is_array($modes))throw new InvalidArgumentException('Mode de partage invalide.');
            $enabled=$modes!==[];
            $token=library_share_save(db(),$pageId,(int)$user['id'],$enabled,$modes,(int)($_POST['share_revision']??-1));
            $settings=library_share_settings(db(),$pageId);
            $result=['status'=>'saved','revision'=>(int)$settings['revision'],'enabled'=>$enabled,'modes'=>array_values(array_unique($modes)),'url'=>library_share_url($token),'message'=>t($enabled?'Partage activé.':'Partage désactivé.')];
        }catch(InvalidArgumentException $exception){
            $status=match($exception->getMessage()){'Partage non autorisé.'=>403,'Le partage a changé. Rechargez la page avant de réessayer.'=>409,default=>422};
            $result=['status'=>$status===409?'conflict':'error','message'=>t($exception->getMessage())];
        }
        if($json){
            http_response_code($status);header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store, private');
            echo json_encode($result,JSON_THROW_ON_ERROR);exit;
        }
        flash($result['message'],$status===200?'success':'error');
        $destination=route('page-edit',['id'=>$pageId]);
        if($courseId&&teacher_can_access_course(db(),$courseId,(int)$user['id'])){
            if(($_POST['return_view']??'')==='pathway')$destination=route('pathway',['course'=>$courseId]);
            elseif(($_POST['return_view']??'')==='teacher-preview-page'){
                $item=one('SELECT id FROM pathway_items WHERE course_id=? AND page_id=? AND id=?',[$courseId,$pageId,(int)($_POST['return_item']??0)]);
                if($item)$destination=route('teacher-preview-page',['item'=>$item['id']]);
            }
        }
        header('Location: '.$destination.'#page-share-'.$pageId);exit;
    }
    if($action==='export_progress'){
        header('Cache-Control: private, no-store');
        try{
            if($user['role']!=='teacher')throw new InvalidArgumentException('Accès interdit.');
            $format=(string)($_POST['format']??'csv');
            if(!in_array($format,['csv','pdf','xlsx'],true))throw new InvalidArgumentException('Export indisponible');
            $courseId=(int)($_POST['course_id']??0);
            $data=course_progress_export_data(db(),$courseId,(int)$user['id'],(array)($_POST['students']??[]),(string)($_POST['mode']??''));
            $filename='progression-'.$data['course']['code'].'-'.$data['mode'].'-'.date('Y-m-d');
            if(in_array($format,['pdf','xlsx'],true)&&$data['mode']==='detailed')$data=progress_report_attach_links(db(),$data,(int)$user['id']);
            if($format==='pdf')send_pdf_download(course_progress_export_pdf($data),$filename.'.pdf',$data['mode']==='summary');
            if($format==='xlsx')send_progress_workbook($data,$filename.'.xlsx');
            send_csv_download(course_progress_export_csv($data),$filename.'.csv');
        }catch(InvalidArgumentException $exception){
            http_response_code(403);header('Content-Type: text/plain; charset=UTF-8');echo t($exception->getMessage());
        }catch(Throwable $exception){
            error_log('Progress export: '.$exception->getMessage());
            http_response_code(503);header('Content-Type: text/plain; charset=UTF-8');echo t('Export indisponible');
        }
        exit;
    }
    if(in_array($action,['revoke_progress_report','activate_progress_report'],true)){
        $enrollmentId=(int)($_POST['enrollment_id']??0);
        try{
            progress_report_set_enabled(db(),$enrollmentId,(int)$user['id'],$action==='activate_progress_report');
            flash($action==='activate_progress_report'?'Le lien externe du bilan est activé.':'Le lien externe du bilan est désactivé. Le bilan reste accessible dans votre espace et celui de l’apprenant.');
            redirect('student-detail',['enrollment'=>$enrollmentId]);
        }catch(InvalidArgumentException){http_response_code(403);exit(t('Accès interdit.'));}
    }
    if($action==='join_course'&&$user['role']==='student'){
        $courseCode=trim((string)($_POST['course_code']??$_SESSION['pending_join_course_code']??''));
        $result=enroll_student_with_course_code(db(),(int)$user['id'],$courseCode);
        $course=$result['course'];
        if($result['status']==='joined'){
            unset($_SESSION['pending_join_course_code']);
            $teacherLanguage=normalize_language((string)($course['teacher_language']??''))??'fr';
            enqueue('student.self_enrolled',(string)$course['teacher_email'],t('Nouvel apprenant dans votre cours liike',[],$teacherLanguage),
                t(':student a rejoint le cours « :course » avec son code d’invitation.',['student'=>$user['name'],'course'=>$course['title']],$teacherLanguage));
            $_SESSION['flash']['message']=t('Vous avez rejoint le cours « :course ».',['course'=>$course['title']]);
            $_SESSION['flash']['kind']='success';
            redirect('student',['course'=>$course['id']]);
        }
        if($result['status']==='already_joined'){
            unset($_SESSION['pending_join_course_code']);
            flash('Vous êtes déjà inscrit·e à ce cours.');
            redirect('student',['course'=>$course['id']]);
        }
        if($result['status']==='archived'){
            unset($_SESSION['pending_join_course_code']);
            flash('Votre ancienne participation à ce cours est archivée. Contactez votre enseignant pour la réactiver.','error');
        }else flash('Ce code ne correspond à aucun cours disponible.','error');
        redirect('join');
    }
    if ($action === 'track_learning_activity') {
        $tracked=$user['role']==='student' && record_learning_activity(
            db(),
            (int)$user['id'],
            (int)($_POST['item_id']??0),
            (string)($_POST['visit_token']??''),
            (int)($_POST['active_seconds']??0)
        );
        http_response_code($tracked ? 204 : 403);
        exit;
    }
    if ($action === 'acquire_edit_lock' && $user['role'] === 'teacher') {
        $result=acquire_edit_lock(db(),(string)($_POST['entity_type']??''),(int)($_POST['entity_id']??0),(int)$user['id']);
        http_response_code($result['ok']?200:423);header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
        echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;
    }
    if ($action === 'release_edit_lock' && $user['role'] === 'teacher') {
        release_edit_locks(db(),(int)$user['id'],(string)($_POST['entity_type']??''),(int)($_POST['entity_id']??0));
        http_response_code(204);exit;
    }
    if ($action === 'add_course_teacher' && $user['role'] === 'teacher') {
        $courseId=(int)($_POST['course_id']??0);$teacherId=(int)($_POST['teacher_id']??0);
        $candidate=one("SELECT id FROM users WHERE id=? AND role='teacher' AND account_status='active'",[$teacherId]);
        if(!teacher_owns_course(db(),$courseId,(int)$user['id'])||!$candidate||$teacherId===(int)$user['id'])flash('Enseignant ou parcours invalide.','error');
        else{run('INSERT OR IGNORE INTO course_teachers(course_id,teacher_id,added_by) VALUES(?,?,?)',[$courseId,$teacherId,$user['id']]);flash('Enseignant ajouté au parcours.');}
        redirect('pathway',['course'=>$courseId]);
    }
    if ($action === 'remove_course_teacher' && $user['role'] === 'teacher') {
        $courseId=(int)($_POST['course_id']??0);$teacherId=(int)($_POST['teacher_id']??0);
        $member=one('SELECT 1 FROM course_teachers WHERE course_id=? AND teacher_id=?',[$courseId,$teacherId]);
        if(!teacher_owns_course(db(),$courseId,(int)$user['id'])||!$member)flash('Seul le créateur du parcours peut gérer les enseignants.','error');
        else{
            $pageIds=array_map('intval',array_column(all('SELECT DISTINCT page_id FROM pathway_items WHERE course_id=?',[$courseId]),'page_id'));
            run('DELETE FROM course_teachers WHERE course_id=? AND teacher_id=?',[$courseId,$teacherId]);
            run("DELETE FROM edit_locks WHERE teacher_id=? AND entity_type='course_structure' AND entity_id=?",[$teacherId,$courseId]);
            run("DELETE FROM edit_locks WHERE teacher_id=? AND entity_type='pathway_item' AND entity_id IN (SELECT id FROM pathway_items WHERE course_id=?)",[$teacherId,$courseId]);
            foreach($pageIds as $pageId)if(!teacher_can_access_page(db(),$pageId,$teacherId)){
                run("DELETE FROM edit_locks WHERE teacher_id=? AND entity_type='page_metadata' AND entity_id=?",[$teacherId,$pageId]);
                run("DELETE FROM edit_locks WHERE teacher_id=? AND entity_type='page_block' AND entity_id IN (SELECT id FROM page_blocks WHERE page_id=?)",[$teacherId,$pageId]);
            }
            flash('Enseignant retiré du parcours.');
        }
        redirect('pathway',['course'=>$courseId]);
    }
    if ($action === 'add_collaboration_comment' && $user['role'] === 'teacher') {
        $type=($_POST['subject_type']??'')==='page'?'page':'course';$subjectId=(int)($_POST['subject_id']??0);$body=trim((string)($_POST['body']??''));
        if($body===''||mb_strlen($body)>3000||!teacher_can_access_subject(db(),$type,$subjectId,(int)$user['id']))flash('Le commentaire ne peut pas être ajouté.','error');
        else{run('INSERT INTO collaboration_comments(subject_type,subject_id,author_id,body) VALUES(?,?,?,?)',[$type,$subjectId,$user['id'],$body]);flash('Commentaire ajouté.');}
        redirect($type==='page'?'page-edit':'pathway',$type==='page'?['id'=>$subjectId]:['course'=>$subjectId]);
    }
    if ($action === 'resolve_collaboration_comment' && $user['role'] === 'teacher') {
        $commentId=(int)($_POST['comment_id']??0);$comment=one('SELECT * FROM collaboration_comments WHERE id=? AND status=?',[$commentId,'open']);
        if(!$comment||!teacher_can_access_subject(db(),(string)$comment['subject_type'],(int)$comment['subject_id'],(int)$user['id']))flash('Commentaire introuvable.','error');
        else{run("UPDATE collaboration_comments SET status='resolved',resolved_by=?,resolved_at=CURRENT_TIMESTAMP WHERE id=?",[$user['id'],$commentId]);flash('Commentaire traité et archivé dans l’historique.');}
        $type=(string)($comment['subject_type']??($_POST['subject_type']??'course'));$subjectId=(int)($comment['subject_id']??($_POST['subject_id']??0));
        redirect($type==='page'?'page-edit':'pathway',$type==='page'?['id'=>$subjectId]:['course'=>$subjectId]);
    }
    if ($action === 'export_page' && $user['role'] === 'teacher') {
        try{$document=export_page_document(db(),(int)($_POST['page_id']??0),(int)$user['id'],APR_PUBLIC_ROOT);send_json_download($document,'liike-page-'.($document['page']['reference']??'export').'.json');}
        catch(Throwable $exception){flash(import_failure_message($exception),'error');redirect('library');}
    }
    if ($action === 'import_page' && $user['role'] === 'teacher') {
        try{$pageId=import_page_document(db(),uploaded_json('import_file'),(int)$user['id'],($_POST['mode']??'copy')==='overwrite'?'overwrite':'copy',APR_PUBLIC_ROOT);flash('Page importée avec succès.');redirect('page-edit',['id'=>$pageId]);}
        catch(Throwable $exception){flash(import_failure_message($exception),'error');redirect('library');}
    }
    if ($action === 'export_course' && $user['role'] === 'teacher') {
        try{$document=export_course_document(db(),(int)($_POST['course_id']??0),(int)$user['id'],isset($_POST['include_options']));send_json_download($document,'liike-parcours-'.($document['course']['reference']??'export').'.json');}
        catch(Throwable $exception){flash(import_failure_message($exception),'error');redirect('pathway');}
    }
    if ($action === 'export_course_pdf' && $user['role'] === 'teacher') {
        try{$courseId=(int)($_POST['course_id']??0);$course=one('SELECT title FROM courses WHERE id=?',[$courseId]);if(!$course||!teacher_can_access_course(db(),$courseId,(int)$user['id']))throw new TransferException('Parcours introuvable.');send_pdf_download(course_pdf_html(db(),$courseId,(int)$user['id']),'parcours-'.mb_strtolower((string)$course['title'],'UTF-8').'.pdf',true);}
        catch(Throwable $exception){flash(import_failure_message($exception),'error');redirect('pathway');}
    }
    if ($action === 'export_pathway_page_pdf' && $user['role'] === 'teacher') {
        try{$itemId=(int)($_POST['item_id']??0);$item=one('SELECT p.title,pi.course_id FROM pathway_items pi JOIN pages p ON p.id=pi.page_id WHERE pi.id=?',[$itemId]);if(!$item||!teacher_can_access_course(db(),(int)$item['course_id'],(int)$user['id']))throw new TransferException('Étape introuvable.');send_pdf_download(pathway_page_pdf_html(db(),$itemId,(int)$user['id']),'etape-'.mb_strtolower((string)$item['title'],'UTF-8').'.pdf');}
        catch(Throwable $exception){flash(import_failure_message($exception),'error');redirect('pathway');}
    }
    if ($action === 'import_course' && $user['role'] === 'teacher') {
        try{$courseId=import_course_document(db(),uploaded_json('import_file'),(int)$user['id'],($_POST['mode']??'copy')==='overwrite'?'overwrite':'copy',isset($_POST['reset_deadlines']));flash('Parcours importé avec succès.');redirect('pathway',['course'=>$courseId]);}
        catch(Throwable $exception){flash(import_failure_message($exception),'error');redirect('pathway');}
    }
    if ($action === 'export_students' && $user['role'] === 'teacher') {
        try{send_json_download(export_students_document(db(),(int)$user['id']),'liike-apprenants.json');}
        catch(Throwable $exception){flash(import_failure_message($exception),'error');redirect('students');}
    }
    if ($action === 'import_students' && $user['role'] === 'teacher') {
        try{
            $document=uploaded_json('import_file');
            $requireEmailVerification=($_POST['account_activation']??'email')!=='immediate';
            $result=import_students_document(db(),$document,(int)$user['id'],($_POST['mode']??'update')==='overwrite'?'overwrite':'update',$requireEmailVerification);
            if($requireEmailVerification){foreach($result['created'] as $created)issue_account_verification((int)$created['id'],$created['email'],$created['first_name'],$created['code'],$created['language']??current_language());flash(t(':processed apprenant(s) importé(s), dont :created nouveau(x) compte(s) à valider par courriel.',['processed'=>$result['processed'],'created'=>count($result['created'])]));}
            else flash(t(':processed apprenant(s) importé(s), dont :activated compte(s) activé(s) immédiatement.',['processed'=>$result['processed'],'activated'=>$result['activated']]));
            redirect('students');
        }catch(Throwable $exception){flash(import_failure_message($exception),'error');redirect('students');}
    }
    if ($action === 'clear_notification_history' && $user['role'] === 'teacher') {
        if(!teacher_can_clear_notification_history(db(),(int)$user['id'])){
            flash(t('Accès superadmin refusé.'),'error');
            redirect('outbox');
        }
        $deleted=clear_sent_notification_history(db(),(int)$user['id']);
        flash(t($deleted
            ? ':count copie(s) technique(s) effacée(s). Les métadonnées sont conservées.'
            : 'Aucune copie technique à effacer.', ['count'=>$deleted]));
        redirect('outbox');
    }
    if ($action === 'superadmin_run_housekeeping') {
        if($user['role']!=='teacher' || (int)($user['is_superadmin']??0)!==1){
            http_response_code(403);exit(t('Accès superadmin refusé.'));
        }
        unset($_SESSION['housekeeping_report']);
        try{
            $report=superadmin_housekeeping(db(),dirname(__DIR__),$user);
            if($report===null)flash('Une maintenance ou une purge est déjà en cours. Réessayez dans quelques instants.','warning');
            else{
                $_SESSION['housekeeping_report']=$report+['by'=>(int)$user['id']];
                flash(array_sum($report['counts'])>0?'Purges terminées. Le bilan est affiché ci-dessous.':'Aucune donnée arrivée à échéance. La purge est terminée.');
            }
        }catch(Throwable $exception){
            error_log('liike manual housekeeping: '.get_class($exception));
            flash('La purge n’a pas pu être effectuée. Réessayez dans quelques instants.','error');
        }
        header('Location: '.route('admin').'#housekeeping');exit;
    }
    if ($action === 'superadmin_delete' && $user['role'] === 'teacher' && (int)($user['is_superadmin']??0)===1) {
        $entity=(string)($_POST['entity']??'');$id=(int)($_POST['id']??0);$deleted=false;
        if($entity==='user'){$deleted=superadmin_delete_user(db(),$id);}
        elseif($entity==='page'){$deleted=superadmin_delete_page(db(),$id);}
        elseif($entity==='course'){$deleted=superadmin_delete_course(db(),$id);}
        flash($deleted?'Suppression superadmin terminée.':'Suppression refusée ou élément introuvable.',$deleted?'success':'error');redirect('admin');
    }
    if ($action === 'superadmin_check_update' && $user['role'] === 'teacher' && (int)($user['is_superadmin']??0)===1) {
        $status=maintenance_release_status(dirname(__DIR__),true);
        if($status['error'])flash(t('Vérification impossible : :details',['details'=>$status['error']]),'error');
        elseif($status['repair_needed'])flash(t('Les fichiers de la version :version doivent être réparés.',['version'=>$status['latest']]),'error');
        elseif($status['available'])flash(t('La version :version est disponible.',['version'=>$status['latest']]));
        elseif($status['current'])flash(t('La version :version est installée et ses fichiers sont vérifiés.',['version'=>$status['installed']]));
        elseif($status['ahead'])flash(t('La version installée est plus récente que la publication vérifiée.'));
        else flash(t('Impossible de confirmer la version actuelle.'),'error');
        redirect('admin');
    }
    if ($action === 'superadmin_apply_update' && $user['role'] === 'teacher' && (int)($user['is_superadmin']??0)===1) {
        try{
            $expected=trim((string)($_POST['expected_version']??''));$commit=trim((string)($_POST['expected_commit']??''));
            $manifest=maintenance_selected_manifest($expected,$commit);
            @set_time_limit(120);ignore_user_abort(true);
            $result=maintenance_apply_release(db(),dirname(__DIR__),$manifest);
            flash(t($result['already_installed']?'La version :version est installée et ses fichiers sont vérifiés.':'Mise à jour :version installée avec les migrations de la base. Une sauvegarde a été créée.',['version'=>$result['version']]));
        }catch(Throwable $exception){flash(t('Mise à jour impossible : :details',['details'=>$exception->getMessage()]),'error');}
        redirect('admin');
    }
    if ($action === 'superadmin_cleanup_storage' && $user['role'] === 'teacher' && (int)($user['is_superadmin']??0)===1) {
        try{
            $result=maintenance_cleanup_storage(dirname(__DIR__));
            $count=(int)$result['files']+(int)$result['directories'];
            if($count===0)flash(t('Aucune ancienne sauvegarde ou mise à jour à supprimer.'));
            else flash(t('Nettoyage terminé : :count élément(s) supprimé(s), :size libérés.',['count'=>$count,'size'=>maintenance_format_bytes((int)$result['bytes'])]));
        }catch(Throwable $exception){error_log('liike maintenance cleanup: '.get_class($exception).' - '.$exception->getMessage());flash(t('Nettoyage impossible : :details',['details'=>$exception->getMessage()]),'error');}
        redirect('admin');
    }
    if (in_array($action, ['update_profile','update_teacher_profile'], true)) {
        $firstName = trim((string)($_POST['first_name'] ?? ''));
        $lastName = mb_strtoupper(trim((string)($_POST['last_name'] ?? '')), 'UTF-8');
        $email = mb_strtolower(trim((string)($_POST['email'] ?? '')), 'UTF-8');
        $phoneInput = preg_replace('/\s+/u', ' ', trim((string)($_POST['phone'] ?? ''))) ?? '';
        $phone = $phoneInput !== '' ? $phoneInput : null;
        $identifier = $user['role'] === 'teacher' ? mb_strtolower(trim((string)($_POST['identifier'] ?? '')), 'UTF-8') : (string)$user['login_code'];
        $language = normalize_language((string)($_POST['language'] ?? ''))
            ?? normalize_language((string)($user['language'] ?? ''))
            ?? current_language();
        $newPassword = (string)($_POST['new_password'] ?? '');
        $passwordConfirmation = (string)($_POST['new_password_confirm'] ?? '');
        $compactFirstName = preg_replace('/\s+/u', '', $firstName) ?? '';
        $compactLastName = preg_replace('/\s+/u', '', $lastName) ?? '';

        if (mb_strlen($compactFirstName) < 2 || mb_strlen($compactLastName) < 2) {
            flash(t('Le prénom et le nom doivent contenir au moins 2 caractères hors espaces.'), 'error');
            redirect('profile');
        }
        if (mb_strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash(t('Indiquez une adresse courriel valide.'), 'error');
            redirect('profile');
        }
        if (one('SELECT id FROM users WHERE lower(email)=? AND id<>?', [$email,$user['id']])) {
            flash(t('Ce courriel est déjà utilisé.'), 'error');
            redirect('profile');
        }
        if ($phone !== null && mb_strlen($phone) > 40) {
            flash(t('Le numéro de téléphone ne peut pas dépasser 40 caractères.'), 'error');
            redirect('profile');
        }
        if ($user['role'] === 'teacher' && !preg_match('/^[\p{L}\p{N}._-]{3,40}$/u', $identifier)) {
            flash(t('L’identifiant doit contenir 3 à 40 caractères, sans espace.'), 'error');
            redirect('profile');
        }
        if ($user['role'] === 'teacher' && one('SELECT id FROM users WHERE lower(login_code)=? AND id<>?', [$identifier,$user['id']])) {
            flash(t('Cet identifiant est déjà utilisé.'), 'error');
            redirect('profile');
        }
        if ($user['role'] === 'teacher' && $newPassword !== '' && mb_strlen($newPassword) < 8) {
            flash(t('Le nouveau mot de passe doit contenir au moins 8 caractères.'), 'error');
            redirect('profile');
        }
        if ($user['role'] === 'teacher' && $newPassword !== $passwordConfirmation) {
            flash(t('La confirmation du nouveau mot de passe ne correspond pas.'), 'error');
            redirect('profile');
        }

        $emailChange=$user['role']==='student'&&$email!==mb_strtolower((string)$user['email'],'UTF-8');
        $protectedEmailChange=$emailChange&&!empty($user['email_login_enabled']);
        $requestedEmail=$email;
        $wasRemembered=$emailChange?student_security_remembered($user):false;
        if($protectedEmailChange)$email=(string)$user['email'];
        $initials = mb_strtoupper(mb_substr($compactFirstName,0,1).mb_substr($compactLastName,0,1),'UTF-8');
        $params = [$firstName.' '.$lastName,$firstName,$lastName,$initials,$email,$phone,$identifier,$language];
        $sql = 'UPDATE users SET name=?,first_name=?,last_name=?,initials=?,email=?,phone=?,login_code=?,language=?';
        if ($user['role'] === 'teacher' && $newPassword !== '') {
            $sql .= ',password_hash=?';
            $params[] = password_hash($newPassword, PASSWORD_DEFAULT);
        }
        $sql .= ' WHERE id=? AND role=?';
        $params[] = $user['id'];
        $params[] = $user['role'];
        if($user['role']==='student'){$sql.=' AND security_revision=?';$params[]=(int)$user['security_revision'];}
        $saveProfile=db()->prepare($sql);$saveProfile->execute($params);
        if($saveProfile->rowCount()!==1){flash('Le compte a changé. Rechargez votre profil avant de réessayer.','error');redirect('profile');}
        $savedProfile = one('SELECT email,phone,language FROM users WHERE id=? AND role=?', [$user['id'],$user['role']]);
        if (!$savedProfile
            || normalize_language((string)($savedProfile['language'] ?? '')) !== $language
            || mb_strtolower((string)$savedProfile['email'],'UTF-8') !== $email
            || ($savedProfile['phone'] ?? null) !== $phone) {
            flash(t('La mise à jour du profil a échoué.'), 'error');
            redirect('profile');
        }
        use_language($language);
        if($protectedEmailChange)student_email_begin($user,'email_old',['new_email'=>$requestedEmail]);
        if($emailChange)student_security_refresh_session(one('SELECT * FROM users WHERE id=?',[$user['id']]),$wasRemembered);
        flash(t('Votre profil a été mis à jour.'));
        redirect('profile');
    }

    if(in_array($action,['save_work','submit_work'],true)&&$user['role']==='student'){
        $itemId=(int)($_POST['item_id']??0);$blockId=(int)($_POST['block_id']??0);
        $result=WorkSubmission::save(db(),(int)$user['id'],$itemId,$blockId,(int)($_POST['block_revision']??-1),(int)($_POST['revision']??-1),(string)($_POST['url']??''),(string)($_POST['body']??''),$action==='submit_work');
        $success=in_array($result['status'],['saved','submitted','already_submitted'],true);
        $result['message']=t($result['message']??match($result['status']){
            'saved'=>'Brouillon enregistré','submitted','already_submitted'=>'Travail rendu',
            default=>'Le travail a changé ailleurs. Copiez votre saisie puis rechargez la page.'});
        if(str_contains($_SERVER['HTTP_ACCEPT']??'','application/json')){
            header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store, private');
            http_response_code($success?200:($result['status']==='forbidden'?403:409));echo json_encode($result,JSON_THROW_ON_ERROR);exit;
        }
        if(!$success)$_SESSION['work_rejected']=['student_id'=>(int)$user['id'],'item_id'=>$itemId,'block_id'=>$blockId,'url'=>mb_substr((string)($_POST['url']??''),0,2048),'body'=>mb_substr((string)($_POST['body']??''),0,8192)];
        flash($result['message'],$success?'success':'error');header('Location: '.route('learn',['item'=>$itemId]).'#work-'.$blockId);exit;
    }

    if($action==='reopen_work'&&$user['role']==='teacher'){
        $enrollmentId=(int)($_POST['enrollment_id']??0);
        $reopened=WorkSubmission::reopen(db(),(int)$user['id'],$enrollmentId,(int)($_POST['item_id']??0),(int)($_POST['block_id']??0),(int)($_POST['revision']??-1));
        flash(t($reopened?'Une nouvelle remise est autorisée. La version précédente est conservée.':'Cette remise ne peut pas être rouverte.'),$reopened?'success':'error');
        redirect('student-detail',['enrollment'=>$enrollmentId]);
    }

    if ($action === 'student_validate' && $user['role'] === 'student') {
        $itemId = (int) $_POST['item_id'];
        $item = one("SELECT pi.*,c.teacher_id,c.title AS course_title,p.title AS page_title,e.id AS enrollment_id,u.email AS teacher_email,u.language AS teacher_language
            FROM pathway_items pi JOIN courses c ON c.id=pi.course_id JOIN pages p ON p.id=pi.page_id
            JOIN enrollments e ON e.course_id=c.id AND e.student_id=? AND e.status='active' JOIN users u ON u.id=c.teacher_id WHERE pi.id=? AND NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pi.group_id AND visibility_group.is_visible=0)
            AND (pi.access_mode='all'
              OR (pi.access_mode='restricted' AND EXISTS(SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=?)))", [$user['id'],$itemId,$user['id']]);
        if (!$item) { flash('Étape introuvable.', 'error'); redirect('student'); }
        if(!WorkSubmission::summary(db(),(int)$user['id'],$itemId)['complete']){flash(t('Rendez les travaux obligatoires avant de valider cette étape.'),'error');redirect('learn',['item'=>$itemId]);}
        if(!(bool)$item['self_evaluation_enabled']){flash(t('Cette étape ne demande pas d’autoévaluation.'),'error');redirect('learn',['item'=>$itemId]);}
        try{$level=self_evaluation_level($item,$_POST);}catch(InvalidArgumentException $error){flash($error->getMessage(),'error');redirect('learn',['item'=>$itemId]);}
        run("INSERT INTO progress(enrollment_id,pathway_item_id,student_level,student_note,student_validated_at,completed_at,updated_at)
            VALUES(?,?,?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)
            ON CONFLICT(enrollment_id,pathway_item_id) DO UPDATE SET student_level=excluded.student_level,student_note=excluded.student_note,student_validated_at=CURRENT_TIMESTAMP,completed_at=CURRENT_TIMESTAMP,teacher_level=NULL,evaluation_score=NULL,teacher_note='',teacher_validated_at=NULL,updated_at=CURRENT_TIMESTAMP",
            [$item['enrollment_id'],$itemId,$level,trim((string)($_POST['note'] ?? ''))]);
        $teacherLanguage=normalize_language((string)($item['teacher_language']??''))??'fr';
        try{
            enqueue('student.validated', $item['teacher_email'], t(':name a terminé « :page »',['name'=>$user['name'],'page'=>$item['page_title']],$teacherLanguage),
                t(!empty($item['self_evaluation_binary'])?':name a répondu :answer. Une confirmation est attendue.':':name s’auto-positionne au niveau :level. Une confirmation est attendue.',['name'=>$user['name'],'level'=>$level,'answer'=>t($level===1?'Oui':'Non',[],$teacherLanguage)],$teacherLanguage));
        }catch(Throwable $exception){error_log('Notification student.validated non créée : '.$exception->getMessage());}
        flash('Étape envoyée à votre enseignant. Bravo pour ce pas !');
        redirect('learn', ['item'=>$itemId]);
    }

    if($action==='save_private_note'&&$user['role']==='student'){
        $itemId=(int)($_POST['item_id']??0);
        if(!save_student_private_note(db(),(int)$user['id'],$itemId,(string)($_POST['body']??''))){
            flash('La note privée ne peut pas être enregistrée.','error');
            redirect('student');
        }
        flash('Votre note privée a été enregistrée.');
        redirect('learn',['item'=>$itemId]);
    }

    if($action==='save_qcm_draft'){
        $result=$user['role']==='student'
            ?Qcm::saveDraft(db(),(int)$user['id'],(int)($_POST['item_id']??0),(int)($_POST['block_id']??0),trim((string)($_POST['qcm_key']??'')),(array)($_POST['answers']??[]),(int)($_POST['revision']??0),(int)($_POST['attempt_count']??0),(string)($_POST['quiz_epoch']??'0:0'))
            :['status'=>'forbidden'];
        http_response_code($result['status']==='saved'?200:($result['status']==='forbidden'?403:409));
        header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
        echo json_encode($result,JSON_THROW_ON_ERROR);exit;
    }

    if($action==='submit_qcm'&&$user['role']==='student'){
        $itemId=(int)($_POST['item_id']??0);$blockId=(int)($_POST['block_id']??0);$key=trim((string)($_POST['qcm_key']??''));
        $result=Qcm::submit(db(),(int)$user['id'],$itemId,$blockId,$key,(array)($_POST['answers']??[]),(string)($_POST['quiz_epoch']??'0:0'));
        unset($_SESSION['qcm_feedback']);
        if($result['status']==='saved'&&!empty($result['explanations']))$_SESSION['qcm_feedback']=[
            'student_id'=>(int)$user['id'],'item_id'=>$itemId,'block_id'=>$blockId,'key'=>$key,
            'epoch'=>(string)($_POST['quiz_epoch']??'0:0'),'expires_at'=>time()+300,'explanations'=>$result['explanations'],
        ];
        if($result['status']==='saved'&&!empty($result['controlled']))flash(t('Exercice terminé, aucune note conservée.'));
        elseif($result['status']==='saved')flash(t(!empty($result['is_evaluation'])?'QCM terminé : :score %.':'QCM enregistré : :score %.',['score'=>number_format((float)$result['score'],0,',','')]));
        elseif($result['status']==='already_submitted')flash(t('Ce QCM d’évaluation a déjà été terminé.'),'error');
        elseif($result['status']==='changed')flash(t('Le QCM a changé. Rechargez la page et réessayez.'),'error');
        else flash(t('Ce QCM n’est pas disponible.'),'error');
        header('Location: '.route('learn',['item'=>$itemId]).'#qcm-'.rawurlencode($key));exit;
    }

    if($action==='save_activity_grades'){
        header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: private, no-store');
        if($user['role']!=='teacher'){http_response_code(403);echo json_encode(['error'=>t('Accès interdit.')]);exit;}
        try{
            $rows=json_decode((string)($_POST['rows']??''),true,32,JSON_THROW_ON_ERROR);
            if(!is_array($rows)||!array_is_list($rows))throw new InvalidArgumentException('Données de saisie invalides.');
            $result=activity_grades_save(db(),(int)($_POST['item_id']??0),(int)$user['id'],(string)($_POST['snapshot']??''),$rows);
            foreach($result['changed'] as $change){
                if($change['score']===null)continue;
                try{enqueue('teacher.confirmed',$change['email'],t('Votre résultat pour :page a été mis à jour',['page'=>$result['item']['page_title']],normalize_language($change['language'])??'fr'),t($result['item']['is_evaluation']?'Éval. /10':(!empty($result['item']['self_evaluation_binary'])?'Oui/Non':'Autoéval. /3'),[],normalize_language($change['language'])??'fr').' : '.(!empty($result['item']['self_evaluation_binary'])?t($change['score']==1?'Oui':'Non',[],normalize_language($change['language'])??'fr'):$change['score']).($change['note']!==''?"\n\n".$change['note']:''));}catch(Throwable $error){error_log('Notification de saisie collective : '.$error->getMessage());}
            }
            echo json_encode(['snapshot'=>$result['snapshot'],'rows'=>array_map(static fn(array $row):array=>['enrollment'=>(int)$row['enrollment_id'],'score'=>$row['score']===null?'':(string)$row['score'],'note'=>$row['note'],'included'=>(bool)$row['included'],'state'=>$result['item']['is_evaluation']?($row['completed_at']?t('Réalisée'):null):t($row['teacher_validated_at']?'Confirmée':($row['student_validated_at']?'À confirmer':'En attente')),'date'=>progress_pdf_date($row['completed_at']?:$row['teacher_validated_at'],true),'sort_date'=>$row['completed_at']?:($row['teacher_validated_at']??'')],$result['rows'])],JSON_THROW_ON_ERROR);
        }catch(DomainException $error){http_response_code(409);echo json_encode(['error'=>t($error->getMessage())]);}
        catch(InvalidArgumentException|JsonException $error){http_response_code(400);echo json_encode(['error'=>t($error instanceof JsonException?'Données de saisie invalides.':$error->getMessage())]);}
        catch(Throwable $error){error_log('Activity grades: '.$error->getMessage());http_response_code(503);echo json_encode(['error'=>t('Enregistrement impossible. Vos saisies sont conservées.')]);}
        exit;
    }

    if ($action === 'teacher_validate' && $user['role'] === 'teacher') {
        $enrollmentId = (int) $_POST['enrollment_id'];
        $itemId = (int) $_POST['item_id'];
        $context = one("SELECT e.*,s.email,s.name,s.language,pi.course_id,pi.is_evaluation,pi.self_evaluation_enabled,pi.self_evaluation_binary,pi.evaluation_weight,p.title AS page_title,c.title AS course_title,pr.student_validated_at,COALESCE(pr.evaluation_included,1) AS evaluation_included
            FROM enrollments e JOIN users s ON s.id=e.student_id JOIN pathway_items pi ON pi.id=? AND pi.course_id=e.course_id
            JOIN pages p ON p.id=pi.page_id JOIN courses c ON c.id=e.course_id LEFT JOIN progress pr ON pr.enrollment_id=e.id AND pr.pathway_item_id=pi.id WHERE e.id=? AND e.status='active' AND s.account_status='active'
            AND ((pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=s.id))) OR pi.is_evaluation=1)", [$itemId,$enrollmentId]);
        if (!$context || !teacher_can_access_course(db(),(int)$context['course_id'],(int)$user['id'])) { flash('Validation impossible.', 'error'); redirect('teacher'); }
        $isEvaluation=(bool)$context['is_evaluation'];$selfEvaluation=(bool)$context['self_evaluation_enabled'];
        $quizCompletion=Qcm::courseEvaluationCompletion(db(),(int)$context['course_id']);
        $work=WorkSubmission::summary(db(),(int)$context['student_id'],$itemId);
        // Teachers may enter or correct an assessment grade even when its quiz
        // has changed since submission. Readiness still drives pending reviews.
        if(!$isEvaluation&&!WorkSubmission::canReview($isEvaluation,$selfEvaluation,(bool)$context['student_validated_at'],isset($quizCompletion['expected'][$itemId]),!empty($quizCompletion['completed'][(int)$context['student_id']][$itemId]),$work['total']?$work:null)){
            flash('Validation impossible.','error');redirect('student-detail',['enrollment'=>$enrollmentId]);
        }
        $level=null;$score=null;
        $evaluationIncluded=(int)$context['evaluation_included'];
        if($isEvaluation){
            if(isset($_POST['evaluation_inclusion_present']))$evaluationIncluded=($_POST['evaluation_included']??'0')==='1'?1:0;
            $rawScore=str_replace(',','.',trim((string)($_POST['score']??'')));
            if($rawScore===''){
                run("INSERT INTO progress(enrollment_id,pathway_item_id,teacher_note,evaluation_included,updated_at)
                    VALUES(?,?,?,?,strftime('%Y-%m-%d %H:%M:%f','now'))
                    ON CONFLICT(enrollment_id,pathway_item_id) DO UPDATE SET evaluation_score=NULL,teacher_level=NULL,teacher_note=excluded.teacher_note,teacher_validated_at=NULL,evaluation_included=excluded.evaluation_included,updated_at=strftime('%Y-%m-%d %H:%M:%f','now')",
                    [$enrollmentId,$itemId,trim((string)($_POST['note']??'')),$evaluationIncluded]);
                flash(t('Note retirée. L’évaluation n’est plus validée.'));
                redirect('student-detail',['enrollment'=>$enrollmentId]);
            }
            if(!is_numeric($rawScore)||(float)$rawScore<0||(float)$rawScore>10){flash('La note doit être comprise entre 0 et 10.','error');redirect('student-detail',['enrollment'=>$enrollmentId]);}
            $score=round((float)$rawScore,2);
        }elseif($selfEvaluation){try{$level=self_evaluation_level($context,$_POST);}catch(InvalidArgumentException $error){flash($error->getMessage(),'error');redirect('student-detail',['enrollment'=>$enrollmentId]);}}
        $completedAt=!$selfEvaluation&&$isEvaluation?gmdate('Y-m-d H:i:s'):null;
        run("INSERT INTO progress(enrollment_id,pathway_item_id,teacher_level,evaluation_score,evaluation_included,teacher_note,teacher_validated_at,completed_at,updated_at)
            VALUES(?,?,?,?,?,?,strftime('%Y-%m-%d %H:%M:%f','now'),?,strftime('%Y-%m-%d %H:%M:%f','now'))
            ON CONFLICT(enrollment_id,pathway_item_id) DO UPDATE SET teacher_level=excluded.teacher_level,evaluation_score=excluded.evaluation_score,evaluation_included=excluded.evaluation_included,teacher_note=excluded.teacher_note,teacher_validated_at=strftime('%Y-%m-%d %H:%M:%f','now'),completed_at=COALESCE(progress.completed_at,excluded.completed_at),updated_at=strftime('%Y-%m-%d %H:%M:%f','now')",
            [$enrollmentId,$itemId,$level,$score,$evaluationIncluded,trim((string)($_POST['note'] ?? '')),$completedAt]);
        $rewardId = (int) ($_POST['reward_type_id'] ?? 0);
        if ($rewardId > 0) {
            $reward = one('SELECT * FROM reward_types WHERE id=? AND course_id=? AND active=1', [$rewardId,$context['course_id']]);
            if ($reward) {
                $points = normalize_reward_points($_POST['points'] ?? $reward['default_points'],(int)$reward['default_points']);
                $message = trim((string)($_POST['reward_message'] ?? ''));
                run("INSERT INTO reward_awards(enrollment_id,pathway_item_id,reward_type_id,points,message,awarded_by,awarded_at) VALUES(?,?,?,?,?,?,strftime('%Y-%m-%d %H:%M:%f','now'))", [$enrollmentId,$itemId,$rewardId,$points,$message,$user['id']]);
                $studentLanguage=normalize_language((string)($context['language']??''))??'fr';
                enqueue('reward.awarded', $context['email'], $reward['icon'].' '.t('Un encouragement pour votre travail',[],$studentLanguage), $reward['name'].' · '.format_signed_points($points).' '.t('points',[],$studentLanguage)."\n".$message);
            }
        }
        $teacherNote = trim((string)($_POST['note'] ?? ''));
        $studentLanguage=normalize_language((string)($context['language']??''))??'fr';
        $resultText=$isEvaluation
            ?t('Note : :score/10 · pondération ×:weight.',['score'=>number_format((float)$score,2,',',''),'weight'=>number_format((float)$context['evaluation_weight'],1,',','')],$studentLanguage)
            :($selfEvaluation?t(!empty($context['self_evaluation_binary'])?'Réponse confirmée : :answer.':'Niveau confirmé : :level/3.',['level'=>$level,'answer'=>t($level===1?'Oui':'Non',[],$studentLanguage)],$studentLanguage):t('Travail confirmé',[],$studentLanguage));
        enqueue('teacher.confirmed', $context['email'], t($isEvaluation?'Votre évaluation « :page » est notée':'Votre étape « :page » est confirmée',['page'=>$context['page_title']],$studentLanguage), $resultText.($teacherNote!==''?"\n\n".t('Note / Commentaire',[],$studentLanguage).' : '.$teacherNote:''));
        flash(t(!$isEvaluation&&!$selfEvaluation?'Travail confirmé':($isEvaluation?($rewardId?'Évaluation notée et encouragement attribué.':'Évaluation notée.') : ($rewardId ? 'Niveau confirmé et encouragement attribué.' : 'Niveau confirmé.'))));
        redirect('student-detail', ['enrollment'=>$enrollmentId]);
    }

    if($action==='preview_content_block'&&$user['role']==='teacher'){
        $body=(string)($_POST['body']??'');
        header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store, private');
        if(strlen($body)>200000){http_response_code(413);echo json_encode(['error'=>t('Le texte est trop long pour cet aperçu.')]);exit;}
        echo json_encode(['html'=>Qcm::renderPreview($body)],JSON_THROW_ON_ERROR);exit;
    }

    if($action==='update_library_field'){
        header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
        try{
            $result=$user['role']==='teacher'&&is_string($_POST['field']??null)&&is_string($_POST['value']??null)
                ?library_update_page_field(db(),(int)($_POST['page_id']??0),(int)$user['id'],$_POST['field'],$_POST['value'],(int)($_POST['revision']??-1))
                :['status'=>'forbidden'];
            http_response_code(match($result['status']){'saved'=>200,'conflict'=>409,'invalid'=>422,default=>403});
            $result['message']=t(match($result['status']){
                'saved'=>'Enregistré',
                'conflict'=>'Ce contenu a changé ou est en cours de modification. Rechargez la bibliothèque avant de réessayer.',
                'invalid'=>'Le titre est obligatoire.',
                default=>'Page introuvable.',
            });
            echo json_encode($result,JSON_THROW_ON_ERROR);
        }catch(Throwable $exception){
            error_log('Library field update: '.get_class($exception));http_response_code(500);
            echo json_encode(['status'=>'error','message'=>t('Enregistrement impossible. Réessayez.')]);
        }
        exit;
    }
    if ($action === 'save_page' && $user['role'] === 'teacher') {
        $pageId = (int) ($_POST['page_id'] ?? 0);
        $title = trim((string)($_POST['title'] ?? ''));
        if ($title === '') { flash('Le titre est obligatoire.', 'error'); redirect('library'); }
        $summary=trim((string)($_POST['summary']??''));$status=($_POST['status']??'draft')==='ready'?'ready':'draft';$minutes=max(1,(int)($_POST['estimated_minutes']??15));
        $tagIds=array_values(array_unique(array_map('intval',(array)($_POST['tags']??[]))));
        $objectiveTitles=(array)($_POST['page_objective_title']??[]);$objectiveDescriptions=(array)($_POST['page_objective_description']??[]);$pageObjectives=[];$seenObjectives=[];
        foreach($objectiveTitles as $index=>$objectiveTitle){$objectiveTitle=trim((string)$objectiveTitle);if($objectiveTitle==='')continue;$key=mb_strtolower($objectiveTitle,'UTF-8');if(isset($seenObjectives[$key]))continue;$seenObjectives[$key]=true;$pageObjectives[]=['title'=>$objectiveTitle,'description'=>trim((string)($objectiveDescriptions[$index]??''))];if(count($pageObjectives)>=50)break;}
        if($pageId&&!teacher_can_access_page(db(),$pageId,(int)$user['id'])){flash('Page introuvable.','error');redirect('library');}
        $storedBlocks=[];if($pageId)foreach(all('SELECT * FROM page_blocks WHERE page_id=?',[$pageId]) as $stored)$storedBlocks[(int)$stored['id']]=$stored;
        $preparedBlocks=[];$blockErrors=[];
        foreach((array)($_POST['block_type']??[]) as $index=>$kind){
            $file=isset($_FILES['block_file']['error'][$index])?array_map(static fn(array $values)=>$values[$index]??null,$_FILES['block_file']):null;
            $options=['alt'=>$_POST['block_image_alt'][$index]??null,'height'=>$_POST['block_embed_height'][$index]??null];
            if(isset($_POST['block_source'][$index]))$options['source']=$_POST['block_source'][$index];
            try{$preparedBlocks[$index]=ContentBlock::validate((string)$kind,(string)($_POST['block_body'][$index]??''),$options,$file,APR_PUBLIC_ROOT,$storedBlocks[(int)($_POST['block_id'][$index]??0)]??null);}
            catch(InvalidArgumentException $exception){$blockErrors[]=t('Bloc :number',['number'=>$index+1]).' : '.t($exception->getMessage());}
        }
        if($blockErrors){
            $_SESSION['page_editor_input']=['teacher_id'=>(int)$user['id'],'page_id'=>$pageId,'post'=>$_POST];
            flash(implode(' ',$blockErrors),'error');redirect('page-edit',['id'=>$pageId,'course'=>(int)($_POST['return_course']??0)]);
        }
        $createdUploads=[];
        $conflicts=[];$changed=false;
        db()->beginTransaction();
        try {
            if ($pageId) {
                $storedPage=one('SELECT * FROM pages WHERE id=?',[$pageId]);
                if(!$storedPage||!teacher_can_access_page(db(),$pageId,(int)$user['id']))throw new RuntimeException('Page introuvable.');
                $storedTags=array_map('intval',array_column(tags_for_page($pageId),'id'));sort($storedTags);$submittedTags=$tagIds;sort($submittedTags);
                $storedObjectives=array_map(static fn(array $objective):array=>['title'=>$objective['title'],'description'=>$objective['description']],page_objectives(db(),$pageId));
                $metadataChanged=$title!==$storedPage['title']||$summary!==$storedPage['summary']||$status!==$storedPage['status']||$minutes!==(int)$storedPage['estimated_minutes']||$storedTags!==$submittedTags||$storedObjectives!==$pageObjectives;
                if($metadataChanged){
                    $revision=(int)($_POST['page_revision']??-1);
                    if(edit_lock_claim_for_save(db(),'page_metadata',$pageId,(int)$user['id'])&&$revision===(int)$storedPage['revision']){
                        $update=db()->prepare("UPDATE pages SET title=?,summary=?,status=?,estimated_minutes=?,updated_at=strftime('%Y-%m-%d %H:%M:%f','now'),updated_by=?,revision=revision+1 WHERE id=? AND revision=?");
                        $update->execute([$title,$summary,$status,$minutes,$user['id'],$pageId,$revision]);
                        if($update->rowCount()===1){run('DELETE FROM page_tags WHERE page_id=?',[$pageId]);foreach($tagIds as $tagId)run('INSERT OR IGNORE INTO page_tags VALUES(?,?)',[$pageId,$tagId]);run('DELETE FROM page_objectives WHERE page_id=?',[$pageId]);foreach($pageObjectives as $position=>$objective)run('INSERT INTO page_objectives(page_id,title,description,position) VALUES(?,?,?,?)',[$pageId,$objective['title'],$objective['description'],$position+1]);$changed=true;}
                        else $conflicts[]=t('Réglages de la page');
                    }else $conflicts[]=t('Réglages de la page');
                }
            } else {
                run('INSERT INTO pages(reference,title,summary,status,estimated_minutes,owner_id,updated_by) VALUES(?,?,?,?,?,?,?)', [new_entity_reference('PAGE'),$title,$summary,$status,$minutes,$user['id'],$user['id']]);
                $pageId = (int) db()->lastInsertId();
                foreach($tagIds as $tagId)run('INSERT OR IGNORE INTO page_tags VALUES(?,?)',[$pageId,$tagId]);
                foreach($pageObjectives as $position=>$objective)run('INSERT INTO page_objectives(page_id,title,description,position) VALUES(?,?,?,?)',[$pageId,$objective['title'],$objective['description'],$position+1]);
                $changed=true;
            }
            // Compare the loaded order before adding/removing blocks in this transaction.
            $loadedOrder=implode(',',array_column(all('SELECT id FROM page_blocks WHERE page_id=? ORDER BY position,id',[$pageId]),'id'));
            $orderIsCurrent=is_string($_POST['block_order_original']??null)&&$_POST['block_order_original']===$loadedOrder;
            $orderedBlockIds=[];
            $types = $_POST['block_type'] ?? [];
            $bodies = $_POST['block_body'] ?? [];
            $captions = $_POST['block_caption'] ?? [];
            $blockIds=$_POST['block_id']??[];$blockRevisions=$_POST['block_revision']??[];
            foreach ($types as $i => $requestedType) {
                $prepared=$preparedBlocks[$i];$type=$prepared['type'];$body=$prepared['body'];
                $submissionMode=(string)($_POST['block_submission_mode'][$i]??'link');if(!in_array($submissionMode,WorkSubmission::MODES,true))$submissionMode='link';
                $submissionRequired=(int)(($_POST['block_submission_required'][$i]??'1')==='1');
                $caption=trim((string)($captions[$i]??''));$blockId=(int)($blockIds[$i]??0);$revision=(int)($blockRevisions[$i]??0);
                if($blockId>0){
                    $stored=one('SELECT * FROM page_blocks WHERE id=? AND page_id=?',[$blockId,$pageId]);
                    if(!$stored){$conflicts[]=t('Bloc introuvable');continue;}
                    $orderedBlockIds[]=$blockId;
                    if(!$prepared['upload']&&$type===$stored['type']&&$body===$stored['body']&&$caption===$stored['caption']&&$prepared['image_alt']===$stored['image_alt']&&$prepared['embed_kind']===$stored['embed_kind']&&$prepared['embed_height']===$stored['embed_height']&&($type!=='submission'||($submissionMode===$stored['submission_mode']&&$submissionRequired===(int)$stored['submission_required'])))continue;
                    if(!edit_lock_claim_for_save(db(),'page_block',$blockId,(int)$user['id'])||$revision!==(int)$stored['revision']){$conflicts[]=t('Bloc :number',['number'=>(int)$stored['position']]);continue;}
                    if($prepared['upload']){$body=ContentBlock::storeUpload($prepared['upload'],APR_PUBLIC_ROOT);$createdUploads[]=$body;}
                    $update=db()->prepare('UPDATE page_blocks SET type=?,body=?,caption=?,submission_mode=?,submission_required=?,image_alt=?,embed_kind=?,embed_height=?,revision=revision+1,updated_by=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND page_id=? AND revision=?');
                    $update->execute([$type,$body,$caption,$submissionMode,$submissionRequired,$prepared['image_alt'],$prepared['embed_kind'],$prepared['embed_height'],$user['id'],$blockId,$pageId,$revision]);
                    if($update->rowCount()===1){Qcm::syncAttemptsForBlock(db(),$blockId,$type==='markdown'?$body:'');$changed=true;}else $conflicts[]=t('Bloc :number',['number'=>(int)$stored['position']]);
                }elseif($body!==''||$type==='submission'||$prepared['upload']){
                    if($prepared['upload']){$body=ContentBlock::storeUpload($prepared['upload'],APR_PUBLIC_ROOT);$createdUploads[]=$body;}
                    $position=(int)(one('SELECT COALESCE(MAX(position),0)+1 AS n FROM page_blocks WHERE page_id=?',[$pageId])['n']??1);
                    run('INSERT INTO page_blocks(page_id,type,body,caption,position,updated_by,submission_mode,submission_required,image_alt,embed_kind,embed_height) VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$pageId,$type,$body,$caption,$position,$user['id'],$submissionMode,$submissionRequired,$prepared['image_alt'],$prepared['embed_kind'],$prepared['embed_height']]);$changed=true;
                    $orderedBlockIds[]=(int)db()->lastInsertId();
                }
            }
            $deletedIds=(array)($_POST['deleted_block_id']??[]);$deletedRevisions=(array)($_POST['deleted_block_revision']??[]);
            foreach($deletedIds as $i=>$deletedId){$blockId=(int)$deletedId;$revision=(int)($deletedRevisions[$i]??-1);$stored=one('SELECT position,revision FROM page_blocks WHERE id=? AND page_id=?',[$blockId,$pageId]);if(!$stored)continue;if(!edit_lock_claim_for_save(db(),'page_block',$blockId,(int)$user['id'])||$revision!==(int)$stored['revision']){$conflicts[]=t('Bloc :number',['number'=>(int)$stored['position']]);continue;}$delete=db()->prepare('DELETE FROM page_blocks WHERE id=? AND page_id=? AND revision=?');$delete->execute([$blockId,$pageId,$revision]);if($delete->rowCount()===1)$changed=true;}
            if(($_POST['block_order_changed']??'0')==='1'){
                $currentOrder=array_map('intval',array_column(all('SELECT id FROM page_blocks WHERE page_id=? ORDER BY position,id',[$pageId]),'id'));
                $currentSet=$currentOrder;$requestedSet=$orderedBlockIds;sort($currentSet);sort($requestedSet);
                if(!$orderIsCurrent||$currentSet!==$requestedSet){
                    $conflicts[]=t('Ordre des blocs');
                }elseif($currentOrder!==$orderedBlockIds){
                    // Move positions out of the way before applying the permutation (UNIQUE page_id,position).
                    $offset=(int)(one('SELECT COALESCE(MAX(position),0) AS n FROM page_blocks WHERE page_id=?',[$pageId])['n']??0)+count($orderedBlockIds)+1;
                    run('UPDATE page_blocks SET position=position+? WHERE page_id=?',[$offset,$pageId]);
                    foreach($orderedBlockIds as $position=>$blockId)run('UPDATE page_blocks SET position=? WHERE id=? AND page_id=?',[$position+1,$blockId,$pageId]);
                    $changed=true;
                }
            }
            Qcm::syncPageTag(db(),$pageId);
            WorkSubmission::reconcilePage(db(),$pageId);
            if($changed)run("UPDATE pages SET updated_at=strftime('%Y-%m-%d %H:%M:%f','now'),updated_by=? WHERE id=?",[$user['id'],$pageId]);
            db()->commit();
        } catch (Throwable $e) { db()->rollBack();foreach($createdUploads as $uploaded)if(is_file(APR_PUBLIC_ROOT.'/'.$uploaded))unlink(APR_PUBLIC_ROOT.'/'.$uploaded); throw $e; }
        release_edit_locks(db(),(int)$user['id']);
        // Explicit notification also covers changes saved silently in earlier requests.
        $notifyStudents=($_POST['notify_students']??'')==='1'&&!$conflicts;
        $recipients=$notifyStudents?all("SELECT DISTINCT u.email,u.language FROM pathway_items pi JOIN enrollments e ON e.course_id=pi.course_id JOIN users u ON u.id=e.student_id WHERE pi.page_id=? AND NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pi.group_id AND visibility_group.is_visible=0) AND e.status='active' AND u.account_status='active' AND (pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=e.student_id)))",[$pageId]):[];
        foreach($recipients as $recipient){$recipientLanguage=normalize_language((string)($recipient['language']??''))??'fr';enqueue('page.updated',$recipient['email'],t('Une ressource de votre parcours a changé',[],$recipientLanguage),t('La page « :page » vient d’être mise à jour.',['page'=>$title],$recipientLanguage));}
        flash($conflicts?t('Enregistrement partiel : :parts modifié(s) ailleurs ou verrouillé(s).',['parts'=>implode(', ',array_unique($conflicts))]):t($recipients?'Page enregistrée et notifications préparées.':'Page enregistrée.'),$conflicts?'error':'success');
        $returnCourseId=page_pathway_return_course(db(),$pageId,(int)$user['id'],(int)($_POST['return_course']??0));
        redirect('page-edit', $returnCourseId?['id'=>$pageId,'course'=>$returnCourseId]:['id'=>$pageId]);
    }

    if ($action === 'delete_page' && $user['role'] === 'teacher') {
        $pageId = (int)($_POST['page_id'] ?? 0);
        if (delete_unused_page(db(),$pageId,(int)$user['id'])) {
            flash('Page supprimée définitivement.');
        } else {
            flash('Cette page est encore utilisée dans un parcours ou ne vous appartient pas.', 'error');
        }
        redirect('library');
    }

    if ($action === 'add_pathway_item' && $user['role'] === 'teacher') {
        $courseId = (int)$_POST['course_id']; $pageId = (int)$_POST['page_id'];
        $deadlineInput=trim((string)($_POST['deadline']??''));$deadline=database_date_from_input($deadlineInput);
        if($deadlineInput!==''&&$deadline===null){flash('Saisissez la date au format jj/mm/aaaa.','error');redirect('pathway',['course'=>$courseId]);}
        try{[$isEvaluation,$selfEvaluation,$eventData]=pathway_type_settings($_POST);}catch(InvalidArgumentException $exception){flash($exception->getMessage(),'error');redirect('pathway',['course'=>$courseId]);}
        $weight=normalize_evaluation_weight($_POST['evaluation_weight']??1);
        if($isEvaluation&&$weight===null){flash('Choisissez une pondération valide.','error');redirect('pathway',['course'=>$courseId]);}
        $course = one('SELECT * FROM courses WHERE id=?', [$courseId]);
        $page = one('SELECT id FROM pages WHERE id=? AND status=?', [$pageId,'ready']);
        if($course&&!teacher_can_access_course(db(),$courseId,(int)$user['id']))$course=null;
        if($page&&!teacher_can_access_page(db(),$pageId,(int)$user['id']))$page=null;
        if ($course && $page) {
            $lock=acquire_edit_lock(db(),'course_structure',$courseId,(int)$user['id']);
            if(!$lock['ok'])flash(t('La structure du parcours est en cours de modification par :name.',['name'=>$lock['owner']??t('un autre enseignant')]),'error');
            else try{
                db()->beginTransaction();
                $position = (int)(one('SELECT COALESCE(MAX(position),0)+1 AS n FROM pathway_items WHERE course_id=?',[$courseId])['n']);
                run('INSERT INTO pathway_items(course_id,page_id,position,deadline,is_evaluation,evaluation_weight,self_evaluation_enabled,event_data,is_controlled_exercise,self_evaluation_binary) VALUES(?,?,?,?,?,?,?,?,?,?)', [$courseId,$pageId,$position,$deadline,$isEvaluation,$isEvaluation?$weight:1,$selfEvaluation,$eventData,(int)(($_POST['item_type']??'')==='controlled'),(int)(($_POST['item_type']??'')==='binary')]);
                db()->commit();flash('Page ajoutée au parcours.');
            }catch(Throwable $exception){if(db()->inTransaction())db()->rollBack();throw $exception;}
            finally{release_edit_locks(db(),(int)$user['id'],'course_structure',$courseId);}
        }
        redirect('pathway', ['course'=>$courseId]);
    }

    if ($action === 'remove_pathway_item' && $user['role'] === 'teacher') {
        $itemId=(int)($_POST['item_id']??0);$candidate=one('SELECT course_id FROM pathway_items WHERE id=?',[$itemId]);$courseId=null;$lockConflict=false;
        if($candidate&&teacher_can_access_course(db(),(int)$candidate['course_id'],(int)$user['id'])){
            $lock=acquire_edit_lock(db(),'course_structure',(int)$candidate['course_id'],(int)$user['id']);
            if($lock['ok']){try{$courseId=remove_pathway_item(db(),$itemId,(int)$user['id']);}finally{release_edit_locks(db(),(int)$user['id'],'course_structure',(int)$candidate['course_id']);}}
            else{$lockConflict=true;flash(t('La structure du parcours est en cours de modification par :name.',['name'=>$lock['owner']??t('un autre enseignant')]),'error');}
        }
        if(!$lockConflict)flash(t($courseId ? 'Page retirée du parcours. Les progressions et encouragements liés à cette étape ont été supprimés.' : 'Étape introuvable.'), $courseId ? 'success' : 'error');
        redirect('pathway', $courseId ? ['course'=>$courseId] : ($candidate?['course'=>(int)$candidate['course_id']]:[]));
    }

    if($action==='create_pathway'&&$user['role']==='teacher'){
        $result=create_pathway(db(),(int)$user['id'],(string)($_POST['title']??''),(string)($_POST['code']??''),(string)($_POST['description']??''));
        if($result['status']==='created'){
            flash('Parcours créé.');
            redirect('pathway',['course'=>$result['course_id']]);
        }
        if($result['status']==='duplicate')flash('Ce code de parcours est déjà utilisé. Choisissez-en un autre.','error');
        else flash('Le nom est requis. Le code doit contenir 3 à 40 caractères : lettres sans accent, chiffres, point, tiret ou soulignement.','error');
        redirect('pathway');
    }

    if ($action === 'manage_course' && $user['role'] === 'teacher') {
        $courseId = (int)($_POST['course_id'] ?? 0);
        $operation = (string)($_POST['operation'] ?? '');
        $course = one('SELECT id FROM courses WHERE id=? AND teacher_id=?', [$courseId,$user['id']]);
        if (!$course) { flash('Parcours introuvable.', 'error'); redirect('pathway'); }
        if ($operation === 'archive') {
            run('UPDATE courses SET archived=1 WHERE id=?', [$courseId]);
            flash('Parcours archivé. Il est masqué aux apprenants, sans perte de données.');
        } elseif ($operation === 'reactivate') {
            run('UPDATE courses SET archived=0 WHERE id=?', [$courseId]);
            flash('Parcours réactivé.');
        } elseif ($operation === 'delete') {
            if(!delete_archived_course(db(),$courseId,(int)$user['id']))flash('Seul un parcours archivé dont vous êtes propriétaire peut être supprimé.','error');
            else flash('Parcours supprimé définitivement. Ses pages restent dans la bibliothèque.');
        }
        redirect('pathway', $operation === 'reactivate' ? ['course'=>$courseId] : []);
    }

    if($action==='update_course_identity'&&$user['role']==='teacher'){
        $courseId=(int)($_POST['course_id']??0);
        $result=update_course_identity(db(),$courseId,(int)$user['id'],(string)($_POST['title']??''),(string)($_POST['code']??''),(string)($_POST['description']??''),isset($_POST['icon'])?(string)$_POST['icon']:null);
        if($result==='updated'){run('UPDATE courses SET messaging_enabled=? WHERE id=? AND teacher_id=?',[isset($_POST['messaging_enabled'])?1:0,$courseId,$user['id']]);flash('Informations du parcours mises à jour.');}
        elseif($result==='invalid-icon')flash('Choisissez une icône du catalogue.','error');
        elseif($result==='duplicate')flash('Ce code de parcours est déjà utilisé. Choisissez-en un autre.','error');
        elseif($result==='invalid')flash('Le nom est requis, la description est limitée à 2000 caractères et le code doit contenir 3 à 40 caractères valides.','error');
        else flash('Seul le créateur du parcours peut modifier ses informations.','error');
        redirect('pathway',['course'=>$courseId]);
    }

    if ($action === 'copy_course' && $user['role'] === 'teacher') {
        $sourceId = (int)($_POST['course_id'] ?? 0);
        $newCourseId = copy_course(db(),$sourceId,(int)$user['id'],trim((string)($_POST['title'] ?? '')),isset($_POST['reset_deadlines']));
        if (!$newCourseId) { flash('Copie impossible : parcours ou titre invalide.', 'error'); redirect('pathway'); }
        flash(t(isset($_POST['reset_deadlines']) ? 'Parcours copié sans apprenants ni progressions, avec toutes les échéances remises à zéro.' : 'Parcours copié sans apprenants ni progressions.'));
        redirect('pathway', ['course'=>$newCourseId]);
    }

    if ($action === 'move_item' && $user['role'] === 'teacher') {
        $item=one('SELECT course_id,position FROM pathway_items WHERE id=?',[(int)($_POST['item_id']??0)]);
        $_POST['position']=max(1,(int)($item['position']??0)+(($_POST['direction']??'')==='up'?-1:1));
        $action='reorder_pathway_item';
    }
    if($action==='save_pathway_group'&&$user['role']==='teacher'){
        $courseId=(int)($_POST['course_id']??0);
        try{
            $savedGroupId=save_pathway_group(db(),$courseId,(int)$user['id'],(string)($_POST['operation']??''),(int)($_POST['group_id']??0),(string)($_POST['title']??''),(string)($_POST['structure_token']??''));
            flash('Regroupement mis à jour.');
            if(in_array($_POST['operation']??'',['show','hide'],true)){header('Location: '.route('pathway',['course'=>$courseId]).'#pathway-group-'.$savedGroupId);exit;}
        }catch(InvalidArgumentException $exception){flash($exception->getMessage(),'error');}
        redirect('pathway',['course'=>$courseId]);
    }
    if($action==='reorder_pathway_group'&&$user['role']==='teacher'){
        $courseId=(int)($_POST['course_id']??0);$groupId=(int)($_POST['group_id']??0);
        try{
            reorder_pathway_group(db(),$courseId,$groupId,(int)$user['id'],(string)($_POST['direction']??$_POST['target']??''),!empty($_POST['after']),(string)($_POST['structure_token']??''));
            flash('Ordre du parcours mis à jour.');
        }catch(InvalidArgumentException $exception){flash($exception->getMessage(),'error');}
        header('Location: '.route('pathway',['course'=>$courseId]).'#pathway-group-'.$groupId);exit;
    }
    if($action==='reorder_pathway_item'&&$user['role']==='teacher'){
        $result=reorder_pathway_item(db(),(int)($_POST['item_id']??0),(int)($_POST['position']??0),(int)$user['id'],isset($_POST['group_id'])&&$_POST['group_id']!==''?(int)$_POST['group_id']:null,isset($_POST['structure_token'])?(string)$_POST['structure_token']:null);
        if($result['status']==='updated')flash(t('Ordre du parcours mis à jour.'));
        elseif($result['status']==='stale')flash(t('Le parcours a été modifié. Rechargez la page avant de réessayer.'),'error');
        elseif($result['status']==='locked')flash(t('La structure du parcours est momentanément verrouillée par un autre enseignant.'),'error');
        elseif(in_array($result['status'],['invalid','missing'],true))flash(t('Position d’étape invalide.'),'error');
        redirect('pathway',$result['course_id']?['course'=>$result['course_id']]:[]);
    }
    if($action==='authorize_quiz_retake'&&$user['role']==='teacher'){
        $enrollmentId=(int)($_POST['enrollment_id']??0);
        try{
            if(empty($_POST['confirm_retake']))throw new InvalidArgumentException('Confirmez la suppression du résultat précédent.');
            QuizAttempts::authorizeRetake(db(),(int)$user['id'],$enrollmentId,(int)($_POST['item_id']??0),(string)($_POST['quiz_epoch']??''));
            flash('Nouvel essai autorisé pour cet apprenant. Les notes et résultats précédents de cette activité ont été supprimés.');
        }catch(InvalidArgumentException $error){flash($error->getMessage(),'error');}
        redirect('student-detail',['enrollment'=>$enrollmentId]);
    }
    if ($action === 'feature_pathway_item' && $user['role'] === 'teacher') {
        $id = (int)($_POST['item_id'] ?? 0);
        $courseId = (int)($_POST['course_id'] ?? 0);
        $mode = $_POST['mode'] ?? '';
        $item = one('SELECT course_id FROM pathway_items WHERE id=?', [$id]);
        if (!$item || (int)$item['course_id'] !== $courseId || !teacher_can_access_item(db(), $id, (int)$user['id'])) {
            http_response_code(403);
            exit(e(t('Accès interdit.')));
        }
        if ($mode === 'pin') {
            run('UPDATE courses SET featured_item_id=? WHERE id=? AND archived=0', [$id, $courseId]);
        } elseif ($mode === 'unpin') {
            // A stale tab must not remove the newer choice of a coteacher.
            run('UPDATE courses SET featured_item_id=NULL WHERE id=? AND featured_item_id=?', [$courseId, $id]);
        }
        header('Location: '.route('pathway', ['course'=>$courseId]).'#pathway-item-'.$id, true, 303);
        exit;
    }
    if ($action === 'update_pathway_item' && $user['role'] === 'teacher') {
        $id=(int)$_POST['item_id'];
        $item=one('SELECT * FROM pathway_items WHERE id=?',[$id]);
        if ($item&&teacher_can_access_item(db(),$id,(int)$user['id'])) {
            $deadlineInput=trim((string)($_POST['deadline']??''));$deadline=database_date_from_input($deadlineInput);
            if($deadlineInput!==''&&$deadline===null){flash('Saisissez la date au format jj/mm/aaaa.','error');redirect('pathway',['course'=>$item['course_id'],'edit'=>$id]);}
            $revision=(int)($_POST['item_revision']??-1);
            if(!edit_lock_claim_for_save(db(),'pathway_item',$id,(int)$user['id'])||$revision!==(int)$item['revision']){flash('Cette étape a été modifiée ou est en cours d’édition par un autre enseignant.','error');redirect('pathway',['course'=>$item['course_id'],'edit'=>$id]);}
            $accessChoice=in_array($_POST['access_mode']??'all',['all','restricted','none','none_tracked','none_untracked'],true)?(string)$_POST['access_mode']:'all';
            $accessMode=str_starts_with($accessChoice,'none_')?'none':$accessChoice;
            $frameworkTracking=$accessChoice==='none_untracked'?0:1;
            $allowedStudents=[];$allowedTeachers=[];
            if($accessMode==='restricted'){
                foreach(array_unique(array_map('intval',(array)($_POST['allowed_students']??[]))) as $studentId){
                    if(one("SELECT 1 FROM enrollments e JOIN users u ON u.id=e.student_id WHERE e.course_id=? AND e.student_id=? AND e.status='active' AND u.account_status='active'",[$item['course_id'],$studentId]))$allowedStudents[]=$studentId;
                }
                foreach(array_unique(array_map('intval',(array)($_POST['allowed_teachers']??[]))) as $teacherId){
                    if(teacher_can_access_course(db(),(int)$item['course_id'],$teacherId))$allowedTeachers[]=$teacherId;
                }
                // The course owner remains an authorized person, including teacher-only lists.
            
            }
            try{[$isEvaluation,$selfEvaluation,$eventData]=pathway_type_settings($_POST,$item);}catch(InvalidArgumentException $exception){flash($exception->getMessage(),'error');redirect('pathway',['course'=>$item['course_id'],'edit'=>$id]);}
            $controlled=(int)(($_POST['item_type']??'')==='controlled');
            $binary=(int)(($_POST['item_type']??'')==='binary');
            $typeChanged=pathway_item_type($item)!==pathway_item_type(['is_evaluation'=>$isEvaluation,'is_controlled_exercise'=>$controlled,'self_evaluation_enabled'=>$selfEvaluation,'self_evaluation_binary'=>$binary,'event_data'=>$eventData]);
            if($typeChanged&&$item['is_evaluation']&&empty($_POST['confirm_type_reset'])){
                flash('Confirmez la suppression des notes et résultats avant de quitter le type Évaluation.','error');
                redirect('pathway',['course'=>$item['course_id'],'edit'=>$id]);
            }
            $weight=normalize_evaluation_weight($_POST['evaluation_weight']??1);
            if($isEvaluation&&$weight===null){flash('Choisissez une pondération valide.','error');redirect('pathway',['course'=>$item['course_id'],'edit'=>$id]);}
            $hasTodo=!empty(todo_page_definitions(db(),[(int)$item['page_id']])[(int)$item['page_id']]);
            $todoShared=(int)($hasTodo&&!empty($_POST['todo_shared']));$todoChanged=$todoShared!==(int)$item['todo_shared'];
            try{QuizAttempts::transaction(db(),function()use($id,$revision,$deadline,$isEvaluation,$selfEvaluation,$eventData,$controlled,$binary,$typeChanged,$weight,$accessMode,$frameworkTracking,$allowedStudents,$allowedTeachers,$todoShared,$todoChanged,$item){
            $update=db()->prepare("UPDATE pathway_items SET deadline=?,is_evaluation=?,self_evaluation_enabled=?,evaluation_weight=?,instructions=?,access_mode=?,framework_tracking_enabled=?,event_data=?,is_controlled_exercise=?,self_evaluation_binary=?,quiz_revision=quiz_revision+?,todo_shared=?,todo_generation=todo_generation+?,revision=revision+1,updated_at=strftime('%Y-%m-%d %H:%M:%f','now') WHERE id=? AND revision=?");
            $update->execute([$deadline,$isEvaluation,$selfEvaluation,$isEvaluation?$weight:1,trim((string)$_POST['instructions']),$accessMode,$frameworkTracking,$eventData,$controlled,$binary,(int)$typeChanged,$todoShared,(int)$todoChanged,$id,$revision]);
            if($update->rowCount()!==1)throw new InvalidArgumentException('Cette étape a été modifiée par un autre enseignant.');
            if($typeChanged)QuizAttempts::clear(db(),$id);
            if($isEvaluation!==(int)$item['is_evaluation'])run("UPDATE progress SET teacher_level=NULL,evaluation_score=NULL,teacher_note='',teacher_validated_at=NULL,updated_at=CURRENT_TIMESTAMP WHERE pathway_item_id=?",[$id]);
            if($selfEvaluation!==(int)$item['self_evaluation_enabled']){
                if(!$selfEvaluation)run("UPDATE progress SET student_level=NULL,student_note='',student_validated_at=NULL,teacher_level=CASE WHEN ?=1 THEN teacher_level ELSE NULL END,evaluation_score=CASE WHEN ?=1 THEN evaluation_score ELSE NULL END,teacher_note=CASE WHEN ?=1 THEN teacher_note ELSE '' END,teacher_validated_at=CASE WHEN ?=1 THEN teacher_validated_at ELSE NULL END,updated_at=CURRENT_TIMESTAMP WHERE pathway_item_id=?",[$isEvaluation,$isEvaluation,$isEvaluation,$isEvaluation,$id]);
                else run('UPDATE progress SET completed_at=NULL,updated_at=CURRENT_TIMESTAMP WHERE pathway_item_id=? AND student_validated_at IS NULL AND teacher_validated_at IS NULL',[$id]);
            }
            if($isEvaluation&& !$selfEvaluation && ($isEvaluation!==(int)$item['is_evaluation']))run('UPDATE progress SET completed_at=NULL,updated_at=CURRENT_TIMESTAMP WHERE pathway_item_id=? AND teacher_validated_at IS NULL',[$id]);
            run('DELETE FROM item_skills WHERE pathway_item_id=?',[$id]);
            foreach (($binary||$eventData!==null?[]:(array)($_POST['skills']??[])) as $v) run('INSERT INTO item_skills SELECT ?,id FROM course_skills WHERE id=? AND course_id=?',[$id,(int)$v,$item['course_id']]);
            run('DELETE FROM pathway_item_students WHERE pathway_item_id=?',[$id]);
            foreach($allowedStudents as $studentId)run('INSERT INTO pathway_item_students(pathway_item_id,student_id) VALUES(?,?)',[$id,$studentId]);
            run('DELETE FROM pathway_item_teachers WHERE pathway_item_id=?',[$id]);
            foreach($allowedTeachers as $teacherId)run('INSERT INTO pathway_item_teachers(pathway_item_id,teacher_id) VALUES(?,?)',[$id,$teacherId]);
            if($todoChanged)todo_seed_shared(db(),$item,one('SELECT * FROM pathway_items WHERE id=?',[$id]));
            });}catch(InvalidArgumentException $error){flash($error->getMessage(),'error');redirect('pathway',['course'=>$item['course_id'],'edit'=>$id]);}
            todo_refresh_item_progress(db(),$id);
            release_edit_locks(db(),(int)$user['id'],'pathway_item',$id);
            flash('Étape mise à jour.');
            redirect('pathway',['course'=>$item['course_id'],'edit'=>$id]);
        }
    }
    if(in_array($action,['load_student_admin','save_student_identity','load_student_history','preview_student_followup','save_student_followup','delete_student_followup'],true)){
        header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store, private');
        try{
            if($user['role']!=='teacher'){http_response_code(403);echo json_encode(['error'=>t('Accès interdit.')]);exit;}
            $teacherId=(int)$user['id'];
            if($action==='load_student_admin'){
                $student=StudentAdminHistory::requireStudent(db(),(int)($_POST['student_id']??0),$teacherId);ob_start();render_student_admin_panel($student);$html=ob_get_clean();echo json_encode(['html'=>$html],JSON_THROW_ON_ERROR);
            }elseif($action==='save_student_identity'){
                $student=update_student_identity(db(),(int)($_POST['student_id']??0),$teacherId,$_POST);
                if($student['email_changed']&&$student['account_status']==='pending')issue_account_verification($student['id'],$student['email'],$student['first_name'],$student['login_code'],$student['language']);
                echo json_encode(['student'=>$student,'revision'=>student_identity_revision($student),'message'=>t('Les informations de l’apprenant ont été enregistrées.')],JSON_THROW_ON_ERROR);
            }elseif($action==='load_student_history'){
                $history=StudentAdminHistory::history(db(),(int)($_POST['student_id']??0),$teacherId,(int)($_POST['page']??1));ob_start();render_student_history($history);$html=ob_get_clean();echo json_encode(['html'=>$html],JSON_THROW_ON_ERROR);
            }elseif($action==='preview_student_followup'){
                $data=StudentAdminHistory::prepare(db(),$teacherId,$_POST);echo json_encode(['title'=>$data['title'],'html'=>Markdown::render($data['body'])],JSON_THROW_ON_ERROR);
            }elseif($action==='save_student_followup'){
                $id=StudentAdminHistory::save(db(),$teacherId,$_POST);echo json_encode(['id'=>$id],JSON_THROW_ON_ERROR);
            }else{
                StudentAdminHistory::delete(db(),$teacherId,(int)($_POST['followup_id']??0),(int)($_POST['revision']??-1));echo json_encode(['deleted'=>true]);
            }
        }catch(InvalidArgumentException $exception){http_response_code(422);echo json_encode(['error'=>t($exception->getMessage())]);}
        catch(Throwable $exception){error_log('Student history: '.$exception->getMessage());http_response_code(500);echo json_encode(['error'=>t('L’opération a échoué. Votre saisie est conservée.')]);}
        exit;
    }

    if(in_array($action,['preview_targeted_announcement','send_targeted_announcement','save_message_template','delete_message_template'],true)){
        header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store, private');
        try{
            if($user['role']!=='teacher'){http_response_code(403);echo json_encode(['error'=>t('Accès interdit.')]);exit;}
            $teacherId=(int)$user['id'];
            if($action==='preview_targeted_announcement'){
                $result=AnnouncementMessages::prepare(db(),$teacherId,$_POST);
                foreach($result['recipients'] as &$recipient)$recipient['html']=Markdown::render($recipient['body']);unset($recipient);
                echo json_encode($result,JSON_THROW_ON_ERROR);
            }elseif($action==='send_targeted_announcement'){
                $id=AnnouncementMessages::send(db(),$teacherId,$_POST);echo json_encode(['id'=>$id,'url'=>route('pathway',['course'=>(int)$_POST['course_id']]).'#announcement-'.$id],JSON_THROW_ON_ERROR);
            }else{
                $id=0;
                if($action==='save_message_template')$id=AnnouncementMessages::saveTemplate(db(),$teacherId,$_POST);
                else AnnouncementMessages::deleteTemplate(db(),$teacherId,(int)($_POST['template_id']??0),(int)($_POST['revision']??-1));
                echo json_encode(['id'=>$id,'templates'=>AnnouncementMessages::templates(db(),$teacherId)],JSON_THROW_ON_ERROR);
            }
        }catch(InvalidArgumentException $exception){http_response_code(422);echo json_encode(['error'=>t($exception->getMessage())]);}
        catch(Throwable $exception){error_log('Message action: '.$exception->getMessage());http_response_code(500);echo json_encode(['error'=>t('L’opération a échoué. Votre saisie est conservée.')]);}
        exit;
    }

    if($action==='create_announcement'&&$user['role']==='teacher'){
        $courseId=(int)($_POST['course_id']??0);
        $created=create_course_announcement(db(),$courseId,(int)$user['id'],(string)($_POST['title']??''),(string)($_POST['body']??''));
        flash($created?'Annonce publiée et courriels préparés.':'Le titre et le message de l’annonce sont obligatoires.',$created?'success':'error');
        redirect('pathway',['course'=>$courseId]);
    }
    if($action==='archive_announcement'&&$user['role']==='teacher'){
        $courseId=archive_course_announcement(db(),(int)($_POST['announcement_id']??0),(int)$user['id']);
        flash($courseId?'Annonce retirée.':'Annonce introuvable.',$courseId?'success':'error');
        redirect('pathway',$courseId?['course'=>$courseId]:[]);
    }
    if($action==='delete_announcement'&&$user['role']==='teacher'){
        $courseId=delete_course_announcement(db(),(int)($_POST['announcement_id']??0),(int)$user['id']);
        flash($courseId?'Annonce supprimée.':'Annonce introuvable.',$courseId?'success':'error');
        redirect('pathway',$courseId?['course'=>$courseId]:[]);
    }
    if($action==='export_framework_csv'&&$user['role']==='teacher'){
        $courseId=(int)($_POST['course_id']??0);$kind=(string)($_POST['kind']??'');$course=one('SELECT code FROM courses WHERE id=?',[$courseId]);
        if(!$course||!teacher_can_access_course(db(),$courseId,(int)$user['id'])||!in_array($kind,['objectives','skills','rewards'],true)){flash(t('Export CSV impossible.'),'error');redirect('pathway');}
        $contents=$kind==='objectives'?pathway_objectives_csv(db(),$courseId):($kind==='skills'?pathway_skills_csv(db(),$courseId):pathway_rewards_csv(db(),$courseId));
        $prefix=['objectives'=>'objectifs','skills'=>'competences','rewards'=>'encouragements'][$kind];
        send_csv_download($contents,$prefix.'-'.mb_strtolower((string)$course['code'],'UTF-8').'.csv');
    }
    if($action==='import_framework_csv'&&$user['role']==='teacher'){
        $courseId=(int)($_POST['course_id']??0);$kind=(string)($_POST['kind']??'');
        if(!teacher_can_access_course(db(),$courseId,(int)$user['id'])||!in_array($kind,['skills','rewards'],true)){flash(t('Import CSV impossible.'),'error');redirect('pathway');}
        try{$contents=uploaded_csv('framework_csv');$count=$kind==='skills'?import_pathway_skills_csv(db(),$courseId,$contents):import_pathway_rewards_csv(db(),$courseId,$contents);flash(t(':count élément(s) importé(s) ou mis à jour.',['count'=>$count]));}catch(Throwable $exception){flash(import_failure_message($exception),'error');}
        redirect('pathway',['course'=>$courseId]);
    }
    if ($action === 'add_framework' && $user['role'] === 'teacher') {
        $courseId=(int)$_POST['course_id']; $kind='skill';
        if (teacher_can_access_course(db(),$courseId,(int)$user['id'])) {
            run('INSERT INTO course_skills(course_id,code,title,description,position) VALUES(?,?,?,?,99)',[$courseId,strtoupper(trim((string)$_POST['code'])),trim((string)$_POST['title']),trim((string)$_POST['description'])]);
            flash(t('Compétence ajoutée.'));
        }
        redirect('pathway',['course'=>$courseId]);
    }
    if($action==='update_skill'&&$user['role']==='teacher'){
        $skillId=(int)($_POST['skill_id']??0);$skill=one('SELECT id,course_id FROM course_skills WHERE id=?',[$skillId]);
        if(!$skill||!teacher_can_access_course(db(),(int)$skill['course_id'],(int)$user['id'])){flash(t('Compétence introuvable.'),'error');redirect('pathway');}
        $code=mb_substr(mb_strtoupper(trim((string)($_POST['code']??'')),'UTF-8'),0,50);$title=mb_substr(trim((string)($_POST['title']??'')),0,200);$description=mb_substr(trim((string)($_POST['description']??'')),0,2000);
        if($code===''||$title===''){flash(t('Le code et le titre de la compétence sont obligatoires.'),'error');redirect('pathway',['course'=>$skill['course_id']]);}
        try{run('UPDATE course_skills SET code=?,title=?,description=? WHERE id=?',[$code,$title,$description,$skillId]);flash(t('Compétence mise à jour.'));}catch(PDOException){flash(t('Ce code de compétence existe déjà dans ce parcours.'),'error');}
        redirect('pathway',['course'=>(int)$skill['course_id']]);
    }
    if ($action === 'remove_skill' && $user['role'] === 'teacher') {
        $skillId=(int)($_POST['skill_id']??0);$skill=one('SELECT id,course_id FROM course_skills WHERE id=?',[$skillId]);
        if(!$skill||!teacher_can_access_course(db(),(int)$skill['course_id'],(int)$user['id'])){flash('Compétence introuvable.','error');redirect('pathway');}
        run('DELETE FROM course_skills WHERE id=?',[$skillId]);
        flash('Compétence retirée du parcours.');
        redirect('pathway',['course'=>(int)$skill['course_id']]);
    }
    if ($action === 'add_reward_type' && $user['role'] === 'teacher') {
        $courseId=(int)$_POST['course_id'];
        if (teacher_can_access_course(db(),$courseId,(int)$user['id'])) {
            run('INSERT INTO reward_types(course_id,name,icon,color,default_points,active) VALUES(?,?,?,?,?,1) ON CONFLICT(course_id,name) DO UPDATE SET icon=excluded.icon,default_points=excluded.default_points,active=1',[$courseId,trim((string)$_POST['name']),trim((string)$_POST['icon'])?:'✨','#6d5dfc',normalize_reward_points($_POST['default_points']??1)]);
            flash('Type d’encouragement ajouté.');
        }
        redirect('pathway',['course'=>$courseId]);
    }
    if($action==='update_reward_type'&&$user['role']==='teacher'){
        $rewardTypeId=(int)($_POST['reward_type_id']??0);$rewardType=one('SELECT id,course_id FROM reward_types WHERE id=?',[$rewardTypeId]);
        if(!$rewardType||!teacher_can_access_course(db(),(int)$rewardType['course_id'],(int)$user['id'])){flash(t('Type d’encouragement introuvable.'),'error');redirect('pathway');}
        $name=mb_substr(trim((string)($_POST['name']??'')),0,160);$icon=mb_substr(trim((string)($_POST['icon']??'')),0,20)?:'✨';$points=normalize_reward_points($_POST['default_points']??1);
        if($name===''){flash(t('Le nom de l’encouragement est obligatoire.'),'error');redirect('pathway',['course'=>$rewardType['course_id']]);}
        try{run('UPDATE reward_types SET name=?,icon=?,default_points=? WHERE id=?',[$name,$icon,$points,$rewardTypeId]);flash(t('Encouragement mis à jour.'));}catch(PDOException){flash(t('Ce type d’encouragement existe déjà dans ce parcours.'),'error');}
        redirect('pathway',['course'=>(int)$rewardType['course_id']]);
    }
    if ($action === 'remove_reward_type' && $user['role'] === 'teacher') {
        $rewardTypeId=(int)($_POST['reward_type_id']??0);$rewardType=one('SELECT id,course_id FROM reward_types WHERE id=?',[$rewardTypeId]);
        if(!$rewardType||!teacher_can_access_course(db(),(int)$rewardType['course_id'],(int)$user['id'])){flash('Type d’encouragement introuvable.','error');redirect('pathway');}
        run('UPDATE reward_types SET active=0 WHERE id=?',[$rewardTypeId]);
        flash('Type d’encouragement retiré du parcours. Les encouragements déjà attribués restent dans l’historique.');
        redirect('pathway',['course'=>(int)$rewardType['course_id']]);
    }
    if ($action === 'create_student' && $user['role'] === 'teacher') {
        $firstName = trim((string)($_POST['first_name'] ?? ''));
        $lastName = mb_strtoupper(trim((string)($_POST['last_name'] ?? '')), 'UTF-8');
        $email = mb_strtolower(trim((string)($_POST['email'] ?? '')), 'UTF-8');
        $group = trim((string)($_POST['class_group'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? '')) ?: null;
        $compactFirstName = preg_replace('/\s+/u', '', $firstName) ?? '';
        $compactLastName = preg_replace('/\s+/u', '', $lastName) ?? '';
        if (mb_strlen($compactFirstName) < 2 || mb_strlen($compactLastName) < 3 || $group === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('Prénom, nom, courriel et groupe classe sont requis. Le nom doit fournir au moins 3 caractères hors espaces.', 'error');
            redirect('students');
        }
        $code = unique_login_code(student_code($firstName, $lastName), true);
        if (one('SELECT id FROM users WHERE email=?', [$email])) {
            flash('Ce courriel est déjà utilisé.', 'error');
            redirect('students');
        }
        $courseIds = array_values(array_unique(array_map('intval', (array)($_POST['courses'] ?? []))));
        if (!$courseIds) {
            flash('Sélectionnez au moins un cours pour inscrire cet apprenant.', 'error');
            redirect('students');
        }
        $owned = all('SELECT id FROM courses WHERE teacher_id=? AND id IN (' . implode(',', array_fill(0,count($courseIds),'?')) . ')', array_merge([$user['id']],$courseIds));
        if (count($owned) !== count($courseIds)) {
            flash('Un cours sélectionné n’est pas disponible.', 'error');
            redirect('students');
        }
        $initials = mb_strtoupper(mb_substr($firstName,0,1).mb_substr($compactLastName,0,1),'UTF-8');
        $colors = ['#ef6a8a','#2da58d','#e49b35','#4178d0','#7f62d9'];
        db()->beginTransaction();
        try {
            run("INSERT INTO users(name,first_name,last_name,email,role,initials,color,class_group,phone,login_code,account_status,created_at,managed_by) VALUES(?,?,?,?,'student',?,?,?,?,?,'pending',CURRENT_TIMESTAMP,?)", [$firstName.' '.$lastName,$firstName,$lastName,$email,$initials,$colors[abs(crc32($email))%count($colors)],$group,$phone,$code,$user['id']]);
            $studentId=(int)db()->lastInsertId();
            foreach($courseIds as $courseId) run('INSERT INTO enrollments(course_id,student_id) VALUES(?,?)',[$courseId,$studentId]);
            db()->commit();
        } catch(Throwable $e) {db()->rollBack();throw $e;}
        $sent=issue_account_verification($studentId,$email,$firstName,$code,current_language());
        flash(t($sent
            ? 'Apprenant préinscrit à :count cours. Validation du courriel requise sous 15 minutes ; message envoyé.'
            : 'Apprenant préinscrit à :count cours. Validation du courriel requise sous 15 minutes ; message placé dans la boîte d’envoi.', ['count'=>count($courseIds)]));
        redirect('students');
    }
    if ($action === 'update_student_secondary_email' && $user['role'] === 'teacher') {
        $studentId=(int)($_POST['student_id']??0);
        $result=update_student_secondary_email(db(),$studentId,(int)$user['id'],(int)($user['is_superadmin']??0)===1,(string)($_POST['secondary_email']??''));
        if($result==='updated')flash(t('Adresse électronique secondaire enregistrée.'));
        elseif($result==='invalid')flash(t('Indiquez une adresse électronique secondaire valide.'),'error');
        else flash(t('Vous ne pouvez pas modifier cette adresse électronique.'),'error');
        $returnView=((string)($_POST['return_view']??''))==='admin'?'admin':'students';
        redirect($returnView,$returnView==='students'?student_directory_return_params($studentId):[]);
    }
    if ($action === 'enroll_students' && $user['role'] === 'teacher') {
        $courseId=(int)($_POST['course_id']??0);
        $returnView=($_POST['return_view']??'')==='pathway'?'pathway':'students';
        try{$result=course_enroll_existing_students(db(),$courseId,(int)$user['id'],(array)($_POST['students']??[]));}
        catch(InvalidArgumentException $error){flash($error->getMessage(),'error');redirect($returnView,['course'=>$courseId]);}
        $course=$result['course'];$added=count($result['changed']);
        foreach($result['changed'] as $student){
            $language=normalize_language((string)($student['language']??''))??'fr';$restored=$student['status']==='archived';
            enqueue('student.enrolled',$student['email'],t($restored?'Retour dans un cours liike':'Nouveau cours dans liike',[],$language),t($restored?'Votre participation au cours « :course » a été réactivée.':'Vous avez été inscrit·e au cours « :course ».',['course'=>$course['title']],$language));
        }
        flash($added ? "$added inscription(s) ajoutée(s) au cours." : 'Les apprenants sélectionnés étaient déjà inscrits.');
        redirect($returnView,['course'=>$courseId]);
    }
    if ($action === 'manage_enrollment' && $user['role'] === 'teacher') {
        $enrollmentId=(int)($_POST['enrollment_id']??0);
        $operation=(string)($_POST['operation']??'');
        $enrollment=one('SELECT e.*,c.title,u.email,u.account_status FROM enrollments e JOIN courses c ON c.id=e.course_id JOIN users u ON u.id=e.student_id WHERE e.id=? AND c.teacher_id=?',[$enrollmentId,$user['id']]);
        if(!$enrollment){ flash('Participation introuvable.','error'); redirect('students'); }
        if($operation==='archive'){
            run("UPDATE enrollments SET status='archived',archived_at=CURRENT_TIMESTAMP WHERE id=?",[$enrollmentId]);
            flash('La participation est archivée ; son historique est conservé.');
        } elseif($operation==='reactivate'){
            if($enrollment['account_status']!=='active'){ flash('Réactivez d’abord le compte de l’apprenant.','error'); redirect('students',student_directory_return_params((int)$enrollment['student_id'])); }
            run("UPDATE enrollments SET status='active',archived_at=NULL WHERE id=?",[$enrollmentId]);
            flash('La participation est réactivée.');
        } elseif($operation==='delete'){
            if(purge_course_enrollment(db(),$enrollmentId,(int)$user['id']))flash('La participation et son historique dans ce cours ont été supprimés définitivement.');
            else flash('La participation n’a pas pu être supprimée.','error');
        }
        redirect('students',student_directory_return_params((int)$enrollment['student_id']));
    }
    if ($action === 'manage_student_account' && $user['role'] === 'teacher') {
        $studentId=(int)($_POST['student_id']??0);
        $operation=(string)($_POST['operation']??'');
        $student=one("SELECT * FROM users WHERE id=? AND role='student'",[$studentId]);
        $owned=(int)(one('SELECT COUNT(*) AS n FROM enrollments e JOIN courses c ON c.id=e.course_id WHERE e.student_id=? AND c.teacher_id=?',[$studentId,$user['id']])['n']??0);
        $other=(int)(one('SELECT COUNT(*) AS n FROM enrollments e JOIN courses c ON c.id=e.course_id WHERE e.student_id=? AND c.teacher_id<>?',[$studentId,$user['id']])['n']??0);
        $isManager=$student&&(int)($student['managed_by']??0)===(int)$user['id'];
        if(!$student || (!$isManager&&$owned===0)){ flash('Vous ne pouvez gérer que les comptes dont vous êtes responsable ou inscrits à l’un de vos cours.','error'); redirect('students',student_directory_return_params($studentId)); }
        if($other>0){ flash('Ce compte appartient aussi à un cours d’un autre enseignant et ne peut pas être archivé ou supprimé ici.','error'); redirect('students',student_directory_return_params($studentId)); }
        if($operation==='archive'){
            run("UPDATE users SET account_status='archived',student_session_token_hash=NULL,student_session_seen_at=NULL WHERE id=?",[$studentId]);
            run("UPDATE enrollments SET status='archived',archived_at=CURRENT_TIMESTAMP WHERE student_id=?",[$studentId]);
            flash('Le compte apprenant et ses participations sont archivés.');
        } elseif($operation==='reactivate'){
            run("UPDATE users SET account_status='active' WHERE id=?",[$studentId]);
            flash('Le compte apprenant est réactivé. Les participations restent archivées jusqu’à leur réactivation explicite.');
        } elseif($operation==='delete'){
            run('DELETE FROM notification_outbox WHERE recipient=?',[$student['email']]);
            run('DELETE FROM users WHERE id=?',[$studentId]);
            flash('Le compte apprenant et toutes ses données ont été supprimés définitivement.');
        }
        redirect('students',student_directory_return_params($operation==='delete'?null:$studentId));
    }
    if ($action === 'validate_student_email' && $user['role'] === 'teacher') {
        purge_expired_registrations();
        $studentId=(int)($_POST['student_id']??0);
        $student=one("SELECT * FROM users WHERE id=? AND role='student' AND account_status='pending'",[$studentId]);
        $owned=(int)(one('SELECT COUNT(*) AS n FROM enrollments e JOIN courses c ON c.id=e.course_id WHERE e.student_id=? AND c.teacher_id=?',[$studentId,$user['id']])['n']??0);
        $isManager=$student&&(int)($student['managed_by']??0)===(int)$user['id'];
        if(!$student||(!$isManager&&$owned===0)){
            flash('Vous ne pouvez valider que le courriel d’un apprenant dont vous êtes responsable ou inscrit à l’un de vos cours.','error');
            redirect('students',student_directory_return_params($studentId));
        }
        run("UPDATE users SET account_status='active',email_verified_at=CURRENT_TIMESTAMP,verification_token_hash=NULL,verification_expires_at=NULL WHERE id=? AND account_status='pending'",[$studentId]);
        run("DELETE FROM notification_outbox WHERE event='account.verification' AND recipient=?",[$student['email']]);
        $studentLanguage=normalize_language((string)($student['language']??''))??'fr';
        $messageId=enqueue('account.teacher_validated',$student['email'],t('Votre compte liike a été validé',[],$studentLanguage),
            t("Bonjour :name,\n\nVotre enseignant a validé votre compte. Vous pouvez vous connecter avec le code :code.",['name'=>$student['first_name'],'code'=>$student['login_code']],$studentLanguage));
        try_send_outbox($messageId);
        flash('Le courriel de l’apprenant a été validé et son compte est maintenant actif.');
        redirect('students',student_directory_return_params($studentId));
    }
    flash('Action non disponible.', 'error');
    redirect($user['role']==='teacher'?'teacher':'student');
}
