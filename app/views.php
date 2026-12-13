<?php

declare(strict_types=1);
require_once __DIR__.'/PathwayGroupViews.php';
require_once __DIR__.'/CourseIcons.php';
require_once __DIR__.'/TeacherDashboard.php';
require_once __DIR__.'/QcmViews.php';
require_once __DIR__.'/UserGuide.php';
require_once __DIR__.'/SecurityViews.php';
require_once __DIR__.'/Library.php';

function render_app(string $view): void
{
    $user=require_actor();
    remember_teacher_pathway_view($user,$view);
    $courseContext=match($view){
        'teacher','pathway'=>teacher_context($view==='teacher'),
        'teacher-preview'=>teacher_preview_context(),
        'student','competencies','rewards','announcements'=>student_context(),
        default=>[[],null],
    };
    if($view==='announcements' && $courseContext[1] && (int)($_GET['announcement']??0)<1){
        mark_course_announcements_read(db(),(int)$courseContext[1]['id'],(int)$user['id']);
    }
    page_header($view,...$courseContext);
    match ($view) {
        'discussions' => view_discussions(),
        'student' => view_student(...$courseContext),
        'learn' => view_learn(),
        'competencies' => view_competencies(...$courseContext),
        'announcements' => view_announcements(...$courseContext),
        'rewards' => view_rewards(...$courseContext),
        'join' => view_join_course(),
        'teacher' => view_teacher(...$courseContext),
        'student-detail' => view_student_detail(),
        'activity-grades' => view_activity_grades(),
        'students' => view_students(),
        'library' => view_library(),
        'page-edit' => view_page_edit(),
        'pathway' => view_pathway(...$courseContext),
        'teacher-preview' => view_teacher_preview(...$courseContext),
        'teacher-preview-page' => view_teacher_preview_page(),
        'pdf-preview' => view_pdf_preview(),
        'outbox' => view_outbox(),
        'profile' => view_profile(),
        'user-guide' => view_user_guide(),
        'admin' => view_admin(),
        default => null,
    };
    page_footer($view,$courseContext[1]);
}

function teacher_preview_toggle_context(string $view,array $user,?array $course): ?array
{
    if($user['role']!=='teacher')return null;$teacherId=(int)$user['id'];
    if($view==='teacher-preview-page'){
        $item=one('SELECT pi.page_id,pi.course_id FROM pathway_items pi WHERE pi.id=?',[(int)($_GET['item']??0)]);
        return $item&&teacher_can_access_course(db(),(int)$item['course_id'],$teacherId)?['href'=>route('page-edit',['id'=>$item['page_id'],'course'=>$item['course_id']]),'preview'=>true]:null;
    }
    if(in_array($view,['pathway','teacher-preview'],true)){
        $courseId=(int)($course['id']??0);
        return $courseId>0?['href'=>route($view==='teacher-preview'?'pathway':'teacher-preview',['course'=>$courseId]),'preview'=>$view==='teacher-preview']:null;
    }
    if($view==='page-edit'&&(int)($_GET['id']??0)>0){
        $pageId=(int)$_GET['id'];$requestedCourse=(int)($_GET['course']??0);
        $item=one("SELECT pi.id,pi.course_id FROM pathway_items pi JOIN courses c ON c.id=pi.course_id WHERE pi.page_id=? AND (c.teacher_id=? OR EXISTS(SELECT 1 FROM course_teachers ct WHERE ct.course_id=c.id AND ct.teacher_id=?)) ORDER BY CASE WHEN pi.course_id=? THEN 0 ELSE 1 END,c.title,pi.position LIMIT 1",[$pageId,$teacherId,$teacherId,$requestedCourse]);
        return $item?['href'=>route('teacher-preview-page',['item'=>$item['id']]),'preview'=>false]:null;
    }
    return null;
}

function render_pwa_login_option(bool $checked=true): void
{
    ?><div class="form-check mb-3" data-pwa-login-option hidden><input type="hidden" name="pwa_mode" value="1" disabled><input class="form-check-input" type="checkbox" name="remember_pwa" value="1" id="remember-pwa" <?=$checked?'checked':''?> disabled><label class="form-check-label" for="remember-pwa"><?=e(t('Rester connecté (90 jours)'))?></label></div><?php
}

function render_login(): void
{
    $flash=$_SESSION['flash']??null;
    unset($_SESSION['flash']);
    $teacherId=(int)($_SESSION['login_teacher_id']??0);
    $pendingTeacher=$teacherId>0?one("SELECT id,login_code FROM users WHERE id=? AND role='teacher' AND account_status='active'",[$teacherId]):null;
    if(!$pendingTeacher)unset($_SESSION['login_teacher_id']);
    ?><!doctype html>
    <html lang="<?=e(current_language())?>"><head>
      <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
      <meta name="theme-color" content="#29273b"><meta name="apple-mobile-web-app-capable" content="yes"><title><?=e(t('Connexion'))?> · <?=e(APP_NAME)?></title>
      <link rel="manifest" href="manifest.webmanifest">
      <link rel="icon" href="assets/icon.svg">
      <link rel="apple-touch-icon" sizes="180x180" href="assets/apple-touch-icon.png">
      <link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.min.css">
      <link rel="stylesheet" href="assets/vendor/bootstrap-icons/bootstrap-icons.min.css">
      <link rel="stylesheet" href="assets/app.css?v=202">
    </head><body class="login-page" data-language="<?=e(current_language())?>" data-i18n="<?=e(json_encode(js_i18n(),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))?>">
    <?php if($flash): ?><div class="toast-message alert <?=$flash['kind']==='error'?'alert-danger':'alert-dark'?> shadow" role="status"><?=e($flash['message'])?></div><?php endif; ?>
    <main class="container-fluid p-0 min-vh-100"><div class="row g-0 min-vh-100">
      <section class="login-intro col-lg-7 d-flex flex-column justify-content-between">
        <a class="brand text-white" href="."><span class="brand-mark bg-white text-dark">ii</span><span>liike</span></a>
        <div><p class="eyebrow"><?=e(t('Didactique et pédagogie'))?></p><h1><?=e(t('Chemins différenciés, mais vision commune.'))?></h1><p class="lead text-white-50"><?=e(t("Retrouvez les étapes du parcours d'apprentissage, acquis et encouragements, en un seul et même endroit, disponible 24/7."))?></p></div>
      </section>
      <section class="login-card col-lg-5 d-flex align-items-center"><div class="w-100 mx-auto login-form-wrap">
        <div class="login-heading-row"><h2><?=e(t('Connexion'))?></h2><form method="get" class="login-language"><input type="hidden" name="view" value="login"><label for="login-language" title="<?=e(t('Langue'))?>"><i class="bi bi-translate" aria-hidden="true"></i><span class="visually-hidden"><?=e(t('Langue'))?></span></label><select class="form-select form-select-sm" id="login-language" name="lang" aria-label="<?=e(t('Langue'))?>" onchange="this.form.submit()"><?php foreach(language_names() as $code=>$name): ?><option value="<?=e($code)?>" <?=$code===current_language()?'selected':''?>><?=e($name)?></option><?php endforeach; ?></select></form></div>
        <?php if($pendingTeacher): ?>
          <p class="text-secondary"><?=e(t('Saisissez le mot de passe associé à ce compte enseignant.'))?></p>
          <form method="post" data-pwa-login="password"><?=csrf_field()?><input type="hidden" name="action" value="login_password"><input type="hidden" name="language" value="<?=e(current_language())?>">
            <div class="mb-3"><input class="form-control form-control-lg" id="login-identifier" value="<?=e($pendingTeacher['login_code'])?>" aria-label="<?=e(t('Nom d’utilisateur'))?>" autocomplete="username" readonly></div>
            <div class="mb-3"><label class="form-label fw-semibold" for="login-password"><?=e(t('Mot de passe'))?></label><div class="input-group input-group-lg password-input"><input class="form-control" id="login-password" type="password" name="password" required autofocus autocomplete="current-password"><button class="btn btn-outline-secondary" type="button" data-password-toggle aria-label="<?=e(t('Afficher le mot de passe'))?>" data-show-label="<?=e(t('Afficher le mot de passe'))?>" data-hide-label="<?=e(t('Masquer le mot de passe'))?>"><i class="bi bi-eye" aria-hidden="true"></i></button></div></div>
            <?php render_pwa_login_option((bool)($_SESSION['login_remember_pwa']??false)); ?>
            <button class="btn btn-dark btn-lg w-100"><?=e(t('Se connecter'))?></button>
            <p class="text-center mt-3 mb-0"><a class="text-secondary" href="<?=route('login',['restart_login'=>1])?>">← <?=e(t('Utiliser un autre nom d’utilisateur'))?></a></p>
          </form>
        <?php else: ?>
          <p class="text-secondary"><?=e(t('Commencez par saisir le nom d’utilisateur associé à votre compte.'))?></p>
          <form method="post" data-pwa-login="identifier"><?=csrf_field()?><input type="hidden" name="action" value="login_continue"><input type="hidden" name="language" value="<?=e(current_language())?>">
            <div class="mb-3"><input class="form-control form-control-lg" id="login-identifier" name="identifier" required autofocus aria-label="<?=e(t('Nom d’utilisateur'))?>" autocomplete="username" autocapitalize="none" maxlength="40" placeholder="<?=e(t('Votre nom d’utilisateur'))?>"></div>
            <?php render_pwa_login_option((bool)($_SESSION['login_remember_pwa']??true)); ?>
            <button class="btn btn-dark btn-lg w-100"><?=e(t('Continuer'))?></button>
          </form>
        <?php endif; ?>
        <p class="text-center mt-3 mb-0"><a class="text-secondary" href="<?=route('recover')?>"><?=e(t('Mot de passe ou code oublié ?'))?></a></p>
        <p class="text-center mt-2 mb-0 text-secondary"><?=e(t('Pas encore de compte ?'))?> <a class="fw-bold text-primary" href="<?=route('register')?>"><?=e(t('S’inscrire'))?></a></p>
      </div></section>
    </div></main>
    <script src="assets/vendor/bootstrap/bootstrap.bundle.min.js"></script><script src="assets/date-fields.js?v=2"></script><script src="assets/app.js?v=135"></script></body></html><?php
}

function render_recover(): void
{
    $flash=$_SESSION['flash']??null;unset($_SESSION['flash']);
    ?><!doctype html><html lang="<?=e(current_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#29273b"><meta name="apple-mobile-web-app-capable" content="yes"><title><?=e(t('Récupérer son accès'))?> · <?=e(APP_NAME)?></title><link rel="manifest" href="manifest.webmanifest"><link rel="icon" href="assets/icon.svg"><link rel="apple-touch-icon" sizes="180x180" href="assets/apple-touch-icon.png"><link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.min.css"><link rel="stylesheet" href="assets/vendor/bootstrap-icons/bootstrap-icons.min.css"><link rel="stylesheet" href="assets/app.css?v=202"></head><body class="login-page"><main class="container-fluid p-0 min-vh-100"><div class="row g-0 min-vh-100"><section class="login-intro col-lg-5 d-flex flex-column justify-content-between"><a class="brand text-white" href="."><span class="brand-mark bg-white text-dark">ii</span><span>liike</span></a><div><p class="eyebrow"><?=e(t('Accès au compte'))?></p><h1><?=e(t('Retrouver ses identifiants.'))?></h1></div></section><section class="login-card col-lg-7 d-flex align-items-center"><div class="w-100 mx-auto registration-form-wrap"><a class="back mb-3" href=".">← <?=e(t('Retour à la connexion'))?></a><?php if($flash): ?><div class="alert <?=$flash['kind']==='error'?'alert-danger':'alert-success'?>"><?=e($flash['message'])?></div><?php endif; ?><p class="eyebrow"><?=e(t('Récupération'))?></p><h2><?=e(t('Mot de passe ou code oublié ?'))?></h2><p class="text-secondary"><?=e(t('Indiquez le courriel du compte. Un enseignant recevra un lien pour choisir un nouveau mot de passe ; un apprenant recevra son code personnel.'))?></p><form method="post"><?=csrf_field()?><?=app_mail_form_field('request_password_reset')?><input type="hidden" name="action" value="request_password_reset"><label class="form-label fw-semibold" for="recover-email"><?=e(t('Courriel'))?></label><input class="form-control form-control-lg" id="recover-email" type="email" name="email" required maxlength="254" autocomplete="email"><button class="btn btn-dark btn-lg w-100 mt-3"><?=e(t('Envoyer les informations'))?></button></form></div></section></div></main></body></html><?php
}

function render_password_reset(string $token): void
{
    $token=trim($token);
    $account=preg_match('/^[A-Za-z0-9_-]{22}$/',$token)?password_reset_user(db(),hash('sha256',$token)):null;
    if(!$account){flash('Ce lien de réinitialisation est invalide ou expiré.','error');redirect('recover');}
    $language=normalize_language((string)($account['language']??''));if($language!==null)use_language($language);
    $flash=$_SESSION['flash']??null;unset($_SESSION['flash']);
    ?><!doctype html><html lang="<?=e(current_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#29273b"><meta name="apple-mobile-web-app-capable" content="yes"><title><?=e(t('Nouveau mot de passe'))?> · <?=e(APP_NAME)?></title><link rel="manifest" href="manifest.webmanifest"><link rel="icon" href="assets/icon.svg"><link rel="apple-touch-icon" sizes="180x180" href="assets/apple-touch-icon.png"><link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.min.css"><link rel="stylesheet" href="assets/vendor/bootstrap-icons/bootstrap-icons.min.css"><link rel="stylesheet" href="assets/app.css?v=202"></head><body class="login-page"><main class="container-fluid p-0 min-vh-100"><div class="row g-0 min-vh-100"><section class="login-intro col-lg-5 d-flex flex-column justify-content-between"><a class="brand text-white" href="."><span class="brand-mark bg-white text-dark">ii</span><span>liike</span></a><div><p class="eyebrow"><?=e(t('Compte enseignant'))?></p><h1><?=e(t('Choisir un nouveau mot de passe.'))?></h1></div></section><section class="login-card col-lg-7 d-flex align-items-center"><div class="w-100 mx-auto registration-form-wrap"><a class="back mb-3" href=".">← <?=e(t('Retour à la connexion'))?></a><?php if($flash): ?><div class="alert alert-danger"><?=e($flash['message'])?></div><?php endif; ?><h2><?=e(t('Nouveau mot de passe'))?></h2><p class="text-secondary"><?=e(t('Utilisez au moins 8 caractères.'))?></p><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="reset_password"><input type="hidden" name="reset_token" value="<?=e($token)?>"><div class="mb-3"><label class="form-label fw-semibold" for="reset-password"><?=e(t('Nouveau mot de passe'))?></label><input class="form-control form-control-lg" id="reset-password" type="password" name="new_password" required minlength="8" autocomplete="new-password"></div><div class="mb-3"><label class="form-label fw-semibold" for="reset-password-confirm"><?=e(t('Confirmation'))?></label><input class="form-control form-control-lg" id="reset-password-confirm" type="password" name="new_password_confirm" required minlength="8" autocomplete="new-password"></div><button class="btn btn-dark btn-lg w-100"><?=e(t('Enregistrer le nouveau mot de passe'))?></button></form></div></section></div></main></body></html><?php
}

function render_public_join(): void
{
    $code=trim((string)($_GET['code']??$_SESSION['pending_join_course_code']??''));
    $course=$code!==''?find_joinable_course(db(),$code):null;
    if($course)$_SESSION['pending_join_course_code']=$course['code'];
    elseif($code!=='')unset($_SESSION['pending_join_course_code']);
    ?><!doctype html><html lang="<?=e(current_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#29273b"><meta name="apple-mobile-web-app-capable" content="yes"><title><?=e(t('Rejoindre un cours'))?> · <?=e(APP_NAME)?></title><link rel="manifest" href="manifest.webmanifest"><link rel="icon" href="assets/icon.svg"><link rel="apple-touch-icon" sizes="180x180" href="assets/apple-touch-icon.png"><link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.min.css"><link rel="stylesheet" href="assets/vendor/bootstrap-icons/bootstrap-icons.min.css"><link rel="stylesheet" href="assets/app.css?v=202"></head><body class="login-page"><main class="container-fluid p-0 min-vh-100"><div class="row g-0 min-vh-100"><section class="login-intro col-lg-5 d-flex flex-column justify-content-between"><a class="brand text-white" href="."><span class="brand-mark bg-white text-dark">ii</span><span>liike</span></a><div><p class="eyebrow"><?=e(t('Invitation'))?></p><h1><?=e(t('Rejoindre son cours.'))?></h1><p class="lead text-white-50"><?=e(t('Utilisez le code ou le lien transmis par votre enseignant.'))?></p></div></section><section class="login-card col-lg-7 d-flex align-items-center"><div class="w-100 mx-auto registration-form-wrap"><a class="back mb-3" href=".">← <?=e(t('Retour à la connexion'))?></a><?php if($course): ?><p class="eyebrow"><?=e(t('Cours trouvé'))?></p><h2><?=e($course['title'])?></h2><p class="text-secondary"><?=e(t('Enseignant : :name',['name'=>$course['teacher_name']]))?></p><div class="join-code-preview"><span><?=e(t('Code du cours'))?></span><b><?=e($course['code'])?></b></div><div class="d-grid gap-2 mt-4"><a class="btn btn-dark btn-lg" href="<?=route('login')?>"><?=e(t('J’ai déjà un compte'))?></a><a class="btn btn-outline-secondary btn-lg" href="<?=route('register',['role'=>'student','course_code'=>$course['code']])?>"><?=e(t('Créer mon compte apprenant'))?></a></div><?php else: ?><?php if($code!==''): ?><div class="alert alert-danger"><?=e(t('Ce code ne correspond à aucun cours disponible.'))?></div><?php endif; ?><p class="eyebrow"><?=e(t('Code du cours'))?></p><h2><?=e(t('Saisir le code transmis'))?></h2><form method="get"><input type="hidden" name="view" value="join"><label class="form-label fw-semibold" for="public-course-code"><?=e(t('Code du cours'))?></label><input class="form-control form-control-lg text-uppercase" id="public-course-code" name="code" required maxlength="64" autocapitalize="characters" autocomplete="off" placeholder="BIO-10A"><button class="btn btn-dark btn-lg w-100 mt-3"><?=e(t('Continuer'))?></button></form><?php endif; ?></div></section></div></main><script src="assets/vendor/bootstrap/bootstrap.bundle.min.js"></script><script src="assets/date-fields.js?v=2"></script><script src="assets/app.js?v=135"></script></body></html><?php
}

function render_register(): void
{
    $flash=$_SESSION['flash']??null; unset($_SESSION['flash']);
    $teacher=($_GET['role']??'student')==='teacher';
    $requestedJoinCode=$teacher?'':trim((string)($_GET['course_code']??$_SESSION['pending_join_course_code']??''));
    $joinCourse=$requestedJoinCode!==''?find_joinable_course(db(),$requestedJoinCode):null;
    if($joinCourse)$_SESSION['pending_join_course_code']=$joinCourse['code'];
    ?><!doctype html><html lang="<?=e(current_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#29273b"><meta name="apple-mobile-web-app-capable" content="yes"><title><?=e(t('Inscription'))?> · <?=e(APP_NAME)?></title><link rel="manifest" href="manifest.webmanifest"><link rel="icon" href="assets/icon.svg"><link rel="apple-touch-icon" sizes="180x180" href="assets/apple-touch-icon.png"><link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.min.css"><link rel="stylesheet" href="assets/vendor/bootstrap-icons/bootstrap-icons.min.css"><link rel="stylesheet" href="assets/app.css?v=202"></head><body class="login-page registration-page" data-language="<?=e(current_language())?>" data-i18n="<?=e(json_encode(js_i18n(),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))?>">
    <?php if($flash): ?><div class="toast-message alert <?=$flash['kind']==='error'?'alert-danger':'alert-dark'?> shadow" role="status"><?=e($flash['message'])?></div><?php endif; ?>
    <main class="container-fluid p-0 min-vh-100"><div class="row g-0 min-vh-100"><section class="login-intro col-lg-5 d-flex flex-column justify-content-between"><a class="brand text-white" href="."><span class="brand-mark bg-white text-dark">ii</span><span>liike</span></a><div><p class="eyebrow"><?=e(t('Bienvenue'))?></p><h1><?=e(t('Créer son espace.'))?></h1><p class="lead text-white-50"><?=e(t('Un identifiant déjà utilisé reçoit automatiquement un chiffre : LIROS, LIROS1, LIROS2…'))?></p></div></section>
    <section class="login-card registration-card col-lg-7 d-flex align-items-center"><div class="w-100 mx-auto registration-form-wrap"><form method="get" class="d-flex justify-content-end align-items-center gap-2 mb-2"><input type="hidden" name="view" value="register"><input type="hidden" name="role" value="<?=$teacher?'teacher':'student'?>"><label class="small text-secondary" for="register-language"><?=e(t('Langue'))?></label><select class="form-select form-select-sm w-auto" id="register-language" name="lang" onchange="this.form.submit()"><?php foreach(language_names() as $code=>$name): ?><option value="<?=e($code)?>" <?=$code===current_language()?'selected':''?>><?=e($name)?></option><?php endforeach; ?></select></form><a class="back mb-3" href=".">← <?=e(t('Retour à la connexion'))?></a><div class="nav nav-pills nav-fill login-tabs registration-tabs" role="tablist"><a class="nav-link <?=$teacher?'':'active'?>" href="<?=route('register',['role'=>'student'])?>"><?=e(t('Apprenant'))?></a><a class="nav-link <?=$teacher?'active':''?>" href="<?=route('register',['role'=>'teacher'])?>"><?=e(t('Enseignant'))?></a></div>
    <div class="mb-4"><p class="eyebrow"><?=e(t($teacher?'Espace enseignant':'Espace apprenant'))?></p><h2><?=e(t($teacher?'Créer un compte enseignant':'Créer un compte apprenant'))?></h2><p class="text-secondary mb-0"><?=e(t($teacher?'Votre premier cours sera créé avec votre compte.':($joinCourse?'Votre compte sera inscrit au cours après validation du courriel.':'Vous pourrez rejoindre un cours avec le code transmis par votre enseignant.')))?></p></div>
    <form method="post"><?=csrf_field()?><?=app_mail_form_field('register')?><input type="hidden" name="action" value="register"><input type="hidden" name="role" value="<?=$teacher?'teacher':'student'?>"><input type="hidden" name="language" value="<?=e(current_language())?>"><div class="alert alert-light border small"><i class="bi bi-envelope-check me-2"></i><?=e(t('Le compte ne sera actif qu’après validation du courriel dans les 15 minutes.'))?></div><div class="row g-3"><div class="col-md-6"><label class="form-label fw-semibold"><?=e(t('Prénom'))?></label><input name="first_name" required minlength="2" autocomplete="given-name" placeholder="Lina"></div><div class="col-md-6"><label class="form-label fw-semibold"><?=e(t('NOM'))?></label><input name="last_name" required minlength="3" autocomplete="family-name" data-uppercase placeholder="ROSSI"></div><div class="col-md-7"><label class="form-label fw-semibold"><?=e(t('Courriel'))?></label><input type="email" name="email" required autocomplete="email" placeholder="lina@ecole.ch"></div><div class="col-md-5"><label class="form-label fw-semibold"><?=e(t('Téléphone'))?> <span class="text-secondary fw-normal">(<?=e(t('facultatif'))?>)</span></label><input type="tel" name="phone" autocomplete="tel" placeholder="+41 …"></div>
    <?php if($teacher): ?><div class="col-md-6"><label class="form-label fw-semibold"><?=e(t('Identifiant souhaité'))?></label><input name="identifier" required minlength="3" maxlength="40" autocomplete="username" placeholder="nora.meier"><div class="form-text"><?=e(t('S’il existe, un chiffre sera ajouté.'))?></div></div><div class="col-md-6"><label class="form-label fw-semibold"><?=e(t('Premier cours'))?></label><input name="course_title" required placeholder="Sciences · Le vivant"></div><div class="col-md-6"><label class="form-label fw-semibold"><?=e(t('Mot de passe'))?></label><input type="password" name="password" required minlength="8" autocomplete="new-password"></div><div class="col-md-6"><label class="form-label fw-semibold"><?=e(t('Confirmation'))?></label><input type="password" name="password_confirm" required minlength="8" autocomplete="new-password"></div>
    <?php else: ?><div class="col-md-6"><label class="form-label fw-semibold"><?=e(t('Groupe classe'))?></label><input name="class_group" required placeholder="10A"></div><div class="col-md-6"><label class="form-label fw-semibold"><?=e(t('Code du cours'))?> <span class="text-secondary fw-normal">(<?=e(t('facultatif'))?>)</span></label><input class="text-uppercase" name="course_code" maxlength="64" autocapitalize="characters" autocomplete="off" value="<?=e($joinCourse['code']??$requestedJoinCode)?>" placeholder="BIO-10A"><div class="form-text"><?=e(t('Vous pourrez aussi rejoindre le cours après votre première connexion.'))?></div></div><?php if($requestedJoinCode!==''&&!$joinCourse): ?><div class="col-12"><div class="alert alert-warning mb-0"><?=e(t('Ce code ne correspond à aucun cours disponible. Vérifiez-le avant de continuer.'))?></div></div><?php elseif($joinCourse): ?><div class="col-12"><div class="alert alert-light border mb-0"><i class="bi bi-check-circle me-2"></i><?=e(t('Inscription prévue à « :course » avec :teacher.',['course'=>$joinCourse['title'],'teacher'=>$joinCourse['teacher_name']]))?></div></div><?php endif; ?><div class="col-12"><div class="generated-code mb-0" data-code-preview><span><?=e(t('Code personnel proposé'))?></span><b>— — — — —</b><small><?=e(t('Un chiffre sera ajouté automatiquement si ce code existe déjà.'))?></small></div></div><?php endif; ?></div><button class="btn btn-dark btn-lg w-100 mt-4"><?=e(t('Créer mon compte'))?></button></form></div></section></div></main><script src="assets/vendor/bootstrap/bootstrap.bundle.min.js"></script><script src="assets/date-fields.js?v=2"></script><script src="assets/app.js?v=135"></script></body></html><?php
}

function page_header(string $view,array $courses,?array $course): void
{
    $user=require_actor(); $flash=$_SESSION['flash']??null; unset($_SESSION['flash']);
    $isTeacher=$user['role']==='teacher';
    $preview=in_array($view,['teacher-preview','teacher-preview-page'],true);$previewToggle=teacher_preview_toggle_context($view,$user,$course);
    $studentParams=$isTeacher?[]:student_navigation_params($course);
    $studentPicker=!$isTeacher && $course && count($courses)>1;
    $announcementState=$studentPicker?course_announcement_status(db(),(int)$course['id'],(int)$user['id']):null;
    $unreadAnnouncements=array_merge(unread_announcements_for_user(db(),(int)$user['id']),todo_notifications(db(),(int)$user['id']));$chatUnread=messaging_unread($user);
    ?><!doctype html><html lang="<?=e(current_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#f7f7fb"><meta name="apple-mobile-web-app-capable" content="yes"><title><?=e(APP_NAME)?></title><link rel="manifest" href="manifest.webmanifest"><link rel="icon" href="assets/icon.svg"><link rel="apple-touch-icon" sizes="180x180" href="assets/apple-touch-icon.png"><link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.min.css"><link rel="stylesheet" href="assets/vendor/bootstrap-icons/bootstrap-icons.min.css"><link rel="stylesheet" href="assets/app.css?v=202"><link rel="stylesheet" href="assets/messaging.css?v=8"><link rel="stylesheet" href="assets/qcm-modes.css?v=5"><link rel="stylesheet" href="assets/qcm-adaptive.css?v=8"></head><body class="<?=e($preview?'teacher-mode teacher-preview-mode':($isTeacher?'teacher-mode':'student-mode'))?>" data-csrf="<?=e(csrf_token())?>" data-user-id="<?=(int)$user['id']?>" data-language="<?=e(current_language())?>" data-i18n="<?=e(json_encode(js_i18n(),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))?>">
    <header class="topbar navbar"><a class="brand navbar-brand" aria-label="<?=e(APP_NAME.' · '.t($isTeacher?'Tableau de bord':'Parcours'))?>" <?=$view===($isTeacher?'teacher':'student')?'aria-current="page"':''?> href="<?=route($isTeacher?'teacher':'student',$isTeacher && $course?['course'=>$course['id']]:$studentParams)?>"><span class="brand-mark">ii</span><span class="brand-name">liike</span></a>

      <?php if($studentPicker)render_student_header_courses($courses,$course,$view,$announcementState); ?>
      <?php if($isTeacher && in_array($view,['teacher','students','library','pathway'],true)): ?>
        <ul class="header-actions" aria-label="<?=e(t('Actions'))?>" hidden></ul>
      <?php endif; ?>
      <?php if($unreadAnnouncements): ?><details class="global-announcement-menu"><summary aria-label="<?=e(t(':count annonce(s) non lue(s)',['count'=>count($unreadAnnouncements)]))?>" title="<?=e(t(':count annonce(s) non lue(s)',['count'=>count($unreadAnnouncements)]))?>"><i class="bi bi-bell-fill" aria-hidden="true"></i><span><?=count($unreadAnnouncements)?></span></summary><div class="global-announcement-pop"><b><?=e(t('Notifications'))?></b><?php foreach($unreadAnnouncements as $announcement): $announcementView=$isTeacher?'pathway':'announcements'; ?><a href="<?=e($announcement['href']??(route($announcementView,['course'=>$announcement['course_id'],'announcement'=>$announcement['id']]).'#announcement-'.$announcement['id']))?>"><i class="bi bi-bell-fill" aria-hidden="true"></i><span><strong><?=e($announcement['title'])?></strong><small><?=e($announcement['course_title'])?></small></span></a><?php endforeach; ?></div></details><?php endif; ?>
      <?php if($previewToggle): $toggleLabel=t($previewToggle['preview']?'Revenir à la vue enseignante':'Ouvrir l’aperçu apprenant'); ?><a class="teacher-preview-toggle <?=$previewToggle['preview']?'active':''?>" href="<?=e($previewToggle['href'])?>" aria-label="<?=e($toggleLabel)?>" title="<?=e($toggleLabel)?>"><i class="bi bi-mortarboard<?=$previewToggle['preview']?'-fill':''?>" aria-hidden="true"></i></a><?php endif; ?>
      <details class="profile-menu"><summary aria-label="<?=e($user['name'])?>" title="<?=e($user['name'])?>"><span class="avatar" style="--avatar:<?=e($user['color'])?>"><?=e($user['initials'])?></span><span class="profile-name"><?=e($user['name'])?></span></summary><div class="profile-pop"><small><?=e(t('Connecté·e comme'))?></small><div class="signed-user"><span class="avatar mini" style="--avatar:<?=e($user['color'])?>"><?=e($user['initials'])?></span><span><b><?=e($user['name'])?></b><em><?=e(t($user['role']==='teacher'?'Enseignant':'Apprenant'))?></em></span></div><a class="btn btn-light d-flex align-items-center gap-2 w-100 mb-1 text-start" href="<?=route('profile')?>"><i class="bi bi-person-gear"></i><span><?=e(t('Modifier mon profil'))?></span></a><a class="btn btn-light d-flex align-items-center gap-2 w-100 mb-1 text-start" href="<?=route('user-guide')?>"><i class="bi bi-book" aria-hidden="true"></i><span><?=e(t('Guide d’utilisation'))?></span></a><?php if(!$isTeacher): ?><a class="btn btn-light d-flex align-items-center gap-2 w-100 mb-1 text-start" href="<?=route('join')?>"><i class="bi bi-person-plus"></i><span><?=e(t('Rejoindre un cours'))?></span></a><?php endif; ?><?php if($isTeacher&&(int)($user['is_superadmin']??0)===1): ?><a class="btn btn-light d-flex align-items-center gap-2 w-100 mb-1 text-start" href="<?=route('admin')?>"><i class="bi bi-shield-lock"></i><span><?=e(t('Superadministration'))?></span></a><?php endif; ?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="logout"><button><?=e(t('Se déconnecter'))?></button></form></div></details>
       <a class="chat-top-link" href="<?=route('discussions')?>" aria-label="<?=e(t('Discussions'))?>" title="<?=e(t('Discussions'))?>"><i class="bi bi-chat-left-dots"></i><span data-chat-unread <?=$chatUnread?'':'hidden'?>><?=$chatUnread?:''?></span></a>
    </header>
    <aside id="workspace-rail" class="workspace-rail<?=(($isTeacher && $course) || $studentPicker)?' with-course-picker':''?>">
      <button type="button" class="rail-style" data-icons-label="<?=e(t('Afficher uniquement les icônes'))?>" data-text-label="<?=e(t('Afficher les icônes et le texte'))?>" hidden>
        <i class="bi bi-image" aria-hidden="true"></i><span class="rail-style-label"><?=e(t('Icônes'))?></span><span class="rail-text-symbol" aria-hidden="true">T</span>
      </button>
      <?php render_workspace_navigation($view,$user,$studentParams,$course); ?>
      <?php if($isTeacher && $course)render_course_picker($courses,$course,$view); ?>
      <?php if($studentPicker): ?><div class="student-mobile-courses">
        <?php render_course_picker($courses,$course,$view); render_course_announcement_bell($course,$announcementState); ?>
      </div><?php endif; ?>
    </aside>
    <button type="button" class="rail-handle" aria-controls="workspace-rail" aria-expanded="true" data-hide-label="<?=e(t('Masquer le volet'))?>" data-show-label="<?=e(t('Afficher le volet'))?>" hidden><i class="bi bi-chevron-left" aria-hidden="true"></i></button>
    <?php if($flash): ?><div class="toast-message alert <?=$flash['kind']==='error'?'alert-danger':'alert-dark'?> shadow" role="status"><?=e($flash['message'])?></div><?php endif; ?><main class="app-shell container-xl">
    <?php if($isTeacher)render_transfer_tools($view);
}

function render_workspace_navigation(string $view,array $user,array $studentParams,?array $course,bool $mobile=false): void
{
    $isTeacher=$user['role']==='teacher';
    $classes=$mobile?'bottom-nav nav nav-pills nav-fill'.($isTeacher?' teacher-bottom':''):'desktop-nav';
    ?>
    <nav class="<?=e($classes)?>" aria-label="<?=e(t('Navigation principale'))?>">
      <?php
      $links=$isTeacher ? [
          ['students','Apprenants','people',['students','student-detail']],
          ['library',$mobile?'Contenus':'Bibliothèque','collection',['library','page-edit']],
          [teacher_pathway_view($user),'Parcours','signpost-split',['pathway','teacher-preview','teacher-preview-page','activity-grades']],
      ] : [
          ['student','Parcours','signpost-split',['student','learn']],
          ['competencies','Acquis','bullseye',['competencies']],
          ['rewards','Encouragements','stars',['rewards']],
      ];
      foreach($links as [$target,$label,$icon,$views]):
          $active=in_array($view,$views,true);
          $params=$isTeacher && $course && in_array($target,['pathway','teacher-preview'],true)?['course'=>$course['id']]:$studentParams; ?>
        <a class="nav-link<?=$active?' active':''?><?=$target==='rewards'?' reward-nav-link':''?>" href="<?=e(route($target,$params))?>" title="<?=e(t($label))?>" <?=$active?'aria-current="page"':''?>>
          <i class="bi bi-<?=$icon?>" aria-hidden="true"></i><span<?=$target==='rewards'?' class="reward-nav-label"':''?>><span class="nav-text"><?=e(t($label))?></span><?php if($target==='rewards')render_student_reward_badge($studentParams); ?></span>
        </a>
      <?php endforeach; ?>
    </nav>
    <?php
}

function render_course_picker(array $courses,array $course,string $view): void
{
    $others=array_filter($courses,static fn(array $row):bool=>(int)$row['id']!==(int)$course['id']);
    ?>
    <nav class="course-picker" aria-label="<?=e(t('Changer de parcours'))?>">
      <div class="course-tabs">
        <?php render_course_picker_link($course,$view,true); ?>
        <?php if($others): ?><details class="course-picker-menu">
          <summary><span class="visually-hidden"><?=e(t('Changer de parcours'))?> · </span><?php render_course_picker_label($course,$view); ?></summary>
          <div class="course-picker-options">
            <?php foreach($others as $other)render_course_picker_link($other,$view,false); ?>
          </div>
        </details><?php endif; ?>
      </div>
    </nav>
    <?php
}

function render_course_picker_link(array $course,string $view,bool $active): void
{
    $params=['course'=>$course['id']];
    if($view==='teacher')foreach(['sort','dir'] as $key)if(is_string($_GET[$key]??null))$params[$key]=$_GET[$key];
    ?><a class="<?=$active?'active':''?>" href="<?=e(route($view,$params))?>" title="<?=e($course['title'])?>" <?=$active?'aria-current="page"':''?>>
      <?php render_course_picker_label($course,$view); ?>
    </a><?php
}

function render_course_picker_label(array $course,string $view): void
{
    $waiting=(int)($course['waiting_student_count']??0);
    render_course_icon($course); ?><span class="course-picker-title"><?=e($course['title'])?></span>
      <?php if($view==='teacher'):
          $count=(int)$course['student_count'];
          $singular=$count===1 || ($count===0 && current_language()==='fr');
          ?><span class="course-tab-meta"><small><?=e(t($singular?':count apprenant':':count apprenants',['count'=>$count]))?></small>
        <?php if($waiting): $evaluations=!empty($course['waiting_evaluation_count']);$label=t($waiting===1?':count apprenant à confirmer':':count apprenants à confirmer',['count'=>$waiting]).($evaluations?' · '.t('Évaluations à confirmer'):''); ?><span class="course-waiting-badge<?=$evaluations?' has-evaluations':''?>" title="<?=e($label)?>" aria-label="<?=e($label)?>"><?=$waiting?></span><?php endif; ?>
      </span><?php endif;
}

function render_transfer_tools(string $view): void
{
    if(in_array($view,['library','pathway','students'],true))return;
    if($view==='page-edit'&&(int)($_GET['id']??0)>0){?><div class="transfer-panel compact"><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="export_page"><input type="hidden" name="page_id" value="<?=(int)$_GET['id']?>"><button class="btn btn-outline-secondary"><i class="bi bi-download"></i> <?=e(t('Exporter cette page en JSON'))?></button></form></div><?php return;}
}

function page_footer(string $view,?array $course): void
{
    $teacher=require_actor()['role']==='teacher';
    $studentParams=$teacher?[]:student_navigation_params($course);
    ?></main><?php render_workspace_navigation($view,require_actor(),$studentParams,$course,true); ?><script src="assets/vendor/bootstrap/bootstrap.bundle.min.js"></script><script src="assets/date-fields.js?v=2"></script><script src="assets/app.js?v=135"></script><script src="assets/pdf-viewer.js?v=1"></script><script src="assets/messaging.js?v=8"></script><script src="assets/qcm-modes.js?v=8"></script><script src="assets/qcm-adaptive.js?v=13"></script><?php if($view==='pathway'): ?><script src="assets/course-icons.js?v=1"></script><?php endif; ?><?php if($view==='page-edit'): ?><script src="assets/content-blocks.js?v=5"></script><?php endif; ?><?php if($view==='teacher'): ?><script src="assets/announcement-messages.js?v=3"></script><script src="assets/progress-export.js?v=1"></script><?php endif; ?><?php if(in_array($view,['students','teacher','student-detail'],true)): ?><script src="assets/student-admin.js?v=5"></script><?php endif; ?></body></html><?php
}

function student_navigation_params(?array $course=null): array
{
    $courseId=(int)($course['id']??$_GET['course']??$_SESSION['student_course_id']??0);
    return $courseId>0?['course'=>$courseId]:[];
}

function render_student_reward_badge(array $params): void
{
    $user=require_actor();
    if($user['role']!=='student')return;
    static $totals=[];
    $courseId=(int)($params['course']??0);$studentId=(int)$user['id'];$key=$studentId;
    if(!array_key_exists($key,$totals)){
        // Resolve the same active course as student_context, without recording another visit.
        $row=one("SELECT COALESCE(SUM(points),0) AS total FROM reward_awards WHERE enrollment_id=(
            SELECT e.id FROM enrollments e JOIN courses c ON c.id=e.course_id
            LEFT JOIN course_accesses ca ON ca.course_id=c.id AND ca.user_id=e.student_id
            WHERE e.student_id=? AND e.status='active' AND c.archived=0
            ORDER BY (c.id=?) DESC,COALESCE(ca.last_accessed_at,0) DESC,c.title LIMIT 1
        )",[$studentId,$courseId]);
        $totals[$key]=(int)($row['total']??0);
    }
    ?><span class="reward-nav-score" aria-label="<?=e($totals[$key].' '.t('points cumulés'))?>"><?=$totals[$key]?></span><?php
}

function next_course_access_timestamp(array $courses): int
{
    $latest=0;foreach($courses as $course)$latest=max($latest,(int)($course['last_accessed_at']??0));
    return max((int)floor(microtime(true)*1000),$latest+1);
}

function student_context(): array
{
    $user=require_actor();
    $courses=all("SELECT c.*,e.id AS enrollment_id,COALESCE(ca.last_accessed_at,0) AS last_accessed_at FROM courses c JOIN enrollments e ON e.course_id=c.id LEFT JOIN course_accesses ca ON ca.course_id=c.id AND ca.user_id=? WHERE e.student_id=? AND e.status='active' AND c.archived=0 ORDER BY COALESCE(ca.last_accessed_at,0) DESC,c.title",[$user['id'],$user['id']]);
    $wanted=(int)($_GET['course']??$_SESSION['student_course_id']??($courses[0]['id']??0));
    $course=null; foreach($courses as $c) if((int)$c['id']===$wanted)$course=$c;
    $course??=$courses[0]??null;
    if($course){
        $_SESSION['student_course_id']=(int)$course['id'];$accessedAt=next_course_access_timestamp($courses);
        record_course_access(db(),(int)$user['id'],$course,$courses,$accessedAt);
        foreach($courses as &$candidate)if((int)$candidate['id']===(int)$course['id'])$candidate['last_accessed_at']=$accessedAt;
        unset($candidate);
        usort($courses,fn($a,$b)=>(int)$b['last_accessed_at']<=>(int)$a['last_accessed_at']?:strnatcasecmp((string)$a['title'],(string)$b['title']));
        foreach($courses as $candidate)if((int)$candidate['id']===(int)$course['id']){$course=$candidate;break;}
    }else unset($_SESSION['student_course_id']);
    return [$courses,$course];
}

function render_course_announcement_bell(array $course,array $announcementState): void
{
    if(!$announcementState['total'])return;
    $unread=$announcementState['unread'];
    $label=t($unread?':count annonce(s) non lue(s)':'Annonces du parcours',['count'=>$unread]);
    ?><a class="course-announcement-bell <?=$unread?'unread':'read'?>" href="<?=e(route('announcements',['course'=>$course['id']]))?>" aria-label="<?=e($label)?>" title="<?=e($label)?>"><i class="bi bi-bell<?=$unread?'-fill':''?>" aria-hidden="true"></i></a><?php
}

function render_student_header_courses(array $courses,array $course,string $view,array $announcementState): void
{
    $visibleCourses=array_slice($courses,0,4);$otherCourses=array_slice($courses,4);
    ?><div class="course-switch">
      <nav class="course-switch-tabs" aria-label="<?=e(t('Changer de cours'))?>">
        <?php foreach($visibleCourses as $candidate):
            $active=(int)$candidate['id']===(int)$course['id'];
            $hasAnnouncement=$active && $announcementState['total']>0;
        ?><span class="course-tab <?=$active?'active':''?> <?=$hasAnnouncement?'has-announcement':''?>">
          <a class="course-tab-link" href="<?=route($view,['course'=>$candidate['id']])?>" <?=$active?'aria-current="page"':''?> title="<?=e($candidate['title'])?>"><?php render_course_icon($candidate); ?><span><?=e($candidate['title'])?></span></a>
          <?php if($hasAnnouncement)render_course_announcement_bell($course,$announcementState); ?>
        </span><?php endforeach; ?>
      </nav>
      <?php if($otherCourses): ?><details class="course-switch-more"><summary aria-label="<?=e(t('Autres parcours disponibles'))?>" title="<?=e(t('Autres parcours disponibles'))?>"><i class="bi bi-three-dots-vertical" aria-hidden="true"></i></summary><div class="course-switch-menu"><?php foreach($otherCourses as $candidate): ?><a href="<?=route($view,['course'=>$candidate['id']])?>"><?php render_course_icon($candidate); ?><span><?=e($candidate['title'])?></span></a><?php endforeach; ?></div></details><?php endif; ?>
    </div><?php
}

function render_student_course_eyebrow(array $courses,array $course,string $eyebrow): void
{
    $singleCourse=count($courses)===1;
    ?><p class="eyebrow student-course-eyebrow"><span><?=e(t($eyebrow))?><?php if($singleCourse): ?><span class="student-only-course-line"><?php render_course_icon($course); ?><span class="student-only-course"><?=e($course['title'])?></span></span><?php endif; ?></span>
      <?php if($singleCourse)render_course_announcement_bell($course,course_announcement_status(db(),(int)$course['id'],(int)actor()['id'])); ?>
    </p><?php
}

function render_student_page_heading(array $courses,array $course,string $eyebrow,string $title,string $description,?string $reportUrl=null): void
{
    ?><section class="page-heading student-page-heading">
      <?php render_student_course_eyebrow($courses,$course,$eyebrow); ?>
      <div class="acquis-heading-actions"><h1><?=e(t($title))?></h1>
        <?php if($reportUrl!==null): ?><a class="button secondary" href="<?=e($reportUrl)?>"><i class="bi bi-file-earmark-bar-graph" aria-hidden="true"></i><span><?=e(t('Vue détaillée'))?></span></a><?php endif; ?>
      </div>
      <?php if(trim($description)!==''): ?><p class="student-heading-description"><?=e($description)?></p><?php endif; ?>
    </section><?php
}

function render_pathway_change_list(array $changes): void
{
    ?><div class="pathway-change-list"><?php foreach($changes as $changedItem): ?><a href="<?=route('learn',['item'=>$changedItem['id']])?>"><span><?=e(t('Étape :number',['number'=>$changedItem['display_position']]))?></span><b><?=e($changedItem['title'])?></b><i class="bi bi-arrow-right" aria-hidden="true"></i></a><?php endforeach; ?></div><?php
}

function render_reward_change_list(array $rewards,int $courseId): void
{
    ?><div class="pathway-change-list reward-change-list"><?php foreach($rewards as $reward): ?><a href="<?=route('rewards',['course'=>$courseId])?>"><span><?=e($reward['icon'].' · '.format_signed_points((int)$reward['points']).' '.t('points'))?></span><b><?=e($reward['name'].($reward['page_title']!==''?' · '.$reward['page_title']:''))?></b><i class="bi bi-arrow-right" aria-hidden="true"></i></a><?php endforeach; ?></div><?php
}

function render_achievement_change_types(array $types,int $courseId): void
{
    $labels=['skill'=>'Compétences','objective'=>'Objectifs','evaluation'=>'Évaluations'];
    ?><div class="pathway-change-list achievement-change-types"><?php foreach($types as $type): ?><a href="<?=route('competencies',['course'=>$courseId,'kind'=>$type])?>"><b><?=e(t($labels[$type]))?></b><i class="bi bi-arrow-right" aria-hidden="true"></i></a><?php endforeach; ?></div><?php
}

function student_pathway_title(int $studentDone, int $total): ?string
{
    return $studentDone===$total?'Parcours terminé !':null;
}

function render_next_pathway_card(array $item,bool $preview=false,bool $featured=false,bool $alsoFeatured=false): void
{
    $visibilityClass=$preview?teacher_preview_visibility($item)[0]:'';
    ?><section class="next-step<?=$featured?' step-featured':''?>"><div class="section-title"><span class="eyebrow"><?=e(t($featured?'À la une':'Prochaine étape'))?></span><?php if($alsoFeatured): ?><span class="featured-label"><i class="bi bi-pin-angle-fill" aria-hidden="true"></i> <?=e(t('À la une'))?></span><?php endif; ?><?php if(!empty($item['deadline'])): [$due,$kind]=due_meta($item['deadline'],false); ?><span class="due <?=$kind?>"><?=e($due)?></span><?php endif; ?></div>
    <a class="next-card <?=$visibilityClass?>" href="<?=e(route($preview?'teacher-preview-page':'learn',['item'=>$item['id']]))?>">
      <div class="next-visual"><div class="next-visual-content"><span class="next-step-kind"><?=e(t($item['is_evaluation']?'ÉVALUATION':'ÉTAPE :number',['number'=>$item['display_position']??'–']))?></span><h2><?=e($item['title'])?></h2><span class="next-duration"><i class="bi bi-clock" aria-hidden="true"></i><?=e(t('Environ :minutes min',['minutes'=>$item['estimated_minutes']]))?></span></div><b aria-hidden="true"><?= $featured?'✦':($item['is_evaluation']?'◆':'↗')?></b></div>
      <?php if(trim((string)$item['summary'])!==''): ?><div class="next-summary"><p><?=e($item['summary'])?></p></div><?php endif; ?>
    </a></section><?php
}

function render_pathway_highlights(?array $next, ?array $featured, bool $preview=false): void
{
    if (!$next) return;
    if (!$featured || (int)$next['id'] === (int)$featured['id']) {
        render_next_pathway_card($next, $preview, false, (bool)$featured);
        return;
    }
    ?>
    <div class="pathway-highlights" data-highlights>
      <div class="highlight-controls" role="group" aria-label="<?=e(t('Étapes en avant'))?>">
        <?php foreach (['Prochaine étape'=>'left', 'À la une'=>'right'] as $label=>$direction): ?>
          <button type="button" data-highlight-target="<?=$direction==='left'?0:1?>" aria-controls="highlight-track" aria-label="<?=e(t($label))?>"><i class="bi bi-chevron-<?=$direction?>" aria-hidden="true"></i></button>
        <?php endforeach; ?>
      </div>
      <div class="highlight-track" id="highlight-track"><?php render_next_pathway_card($next,$preview); render_next_pathway_card($featured,$preview,true); ?></div>
    </div>
    <?php
}

function render_pathway_step_meta(array $item,bool $done=false): void
{
    $parts=[];
    if(!empty($item['event_data']))$parts[]=pathway_event_schedule(json_decode($item['event_data'],true));
    elseif(!empty($item['deadline']))$parts[]=due_meta($item['deadline'],$done)[0];
    if(!empty($item['is_evaluation']))$parts[]=t('Évaluation');
    if(!empty($item['is_controlled_exercise']))$parts[]=t('Exercice contrôlé');
    if(!empty($item['self_evaluation_enabled']))$parts[]=self_evaluation_title($item);
    if(!empty($item['event_data']))$parts[]=t('Événement');
    if($parts)echo '<small>'.e(implode(' · ',$parts)).'</small>';
}

function view_join_course(): void
{
    $user=require_actor();
    if($user['role']!=='student'){?><div class="empty"><?=e(t('Seul un compte apprenant peut rejoindre un cours.'))?></div><?php return;}
    if(isset($_GET['reset']))unset($_SESSION['pending_join_course_code']);
    $code=trim((string)($_GET['code']??$_SESSION['pending_join_course_code']??''));
    $course=$code!==''?find_joinable_course(db(),$code):null;
    if($course)$_SESSION['pending_join_course_code']=$course['code'];
    elseif($code!=='')unset($_SESSION['pending_join_course_code']);
    $existing=$course?one('SELECT status FROM enrollments WHERE course_id=? AND student_id=?',[$course['id'],$user['id']]):null;
    ?><section class="page-heading"><p class="eyebrow"><?=e(t('Inscription autonome'))?></p><h1><?=e(t('Rejoindre un cours'))?></h1><p><?=e(t('Saisissez le code transmis par votre enseignant ou ouvrez directement son lien d’invitation.'))?></p></section><section class="settings-card join-course-card"><?php if($course): ?><div class="join-course-summary"><?php render_course_icon($course); ?><div><p class="eyebrow"><?=e(t('Cours trouvé'))?></p><h2><?=e($course['title'])?></h2><p><?=e(t('Enseignant : :name',['name'=>$course['teacher_name']]))?></p></div><strong><?=e($course['code'])?></strong></div><?php if(($existing['status']??'')==='active'): ?><div class="alert alert-success mb-0"><?=e(t('Vous êtes déjà inscrit·e à ce cours.'))?></div><a class="button primary mt-3" href="<?=route('student',['course'=>$course['id']])?>"><?=e(t('Ouvrir le cours'))?></a><?php elseif(($existing['status']??'')==='archived'): ?><div class="alert alert-warning mb-0"><?=e(t('Votre ancienne participation à ce cours est archivée. Contactez votre enseignant pour la réactiver.'))?></div><?php else: ?><form method="post" class="mt-4"><?=csrf_field()?><input type="hidden" name="action" value="join_course"><input type="hidden" name="course_code" value="<?=e($course['code'])?>"><button class="button primary full"><i class="bi bi-person-plus me-2"></i><?=e(t('Rejoindre ce cours'))?></button></form><?php endif; ?><a class="d-inline-block mt-3 text-secondary" href="<?=route('join',['reset'=>1])?>"><?=e(t('Utiliser un autre code'))?></a><?php else: ?><?php if($code!==''): ?><div class="alert alert-danger"><?=e(t('Ce code ne correspond à aucun cours disponible.'))?></div><?php endif; ?><form method="get"><input type="hidden" name="view" value="join"><label class="field"><span><?=e(t('Code du cours'))?></span><input class="form-control form-control-lg text-uppercase" name="code" required maxlength="64" autocapitalize="characters" autocomplete="off" placeholder="BIO-10A"></label><button class="button primary full mt-3"><?=e(t('Vérifier le code'))?></button></form><?php endif; ?></section><?php
}

function view_student(array $courses,?array $course): void
{
    if(!$course){view_join_course();return;}
    $studentId=(int)actor()['id'];
    $studentWorks=WorkSubmission::courseStates(db(),(int)$course['id'])[$studentId]??[];
    $items=all("SELECT pi.*,pi.created_at AS item_created_at,pi.updated_at AS item_updated_at,p.updated_at AS page_updated_at,p.title,p.summary,p.estimated_minutes,pr.student_level,pr.student_validated_at,pr.completed_at,pr.teacher_level,pr.evaluation_score,pr.teacher_validated_at
      FROM pathway_items pi JOIN pages p ON p.id=pi.page_id LEFT JOIN progress pr ON pr.pathway_item_id=pi.id AND pr.enrollment_id=? WHERE pi.course_id=?
      AND NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pi.group_id AND visibility_group.is_visible=0) AND (pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=?))) ORDER BY pi.position",[$course['enrollment_id'],$course['id'],$studentId]);
    $items=todo_mark_pathway_items(db(),$items,$studentId);
    $items=number_pathway_items_for_display($items);
    $pathwayChanges=student_pathway_changes_for_session((array)($_SESSION['student_pathway_change_window']??[]),(int)$course['enrollment_id'],$studentId,$items);
    $addedChanges=array_values(array_filter($pathwayChanges,fn($item)=>$item['change_kind']==='added'));
    $updatedChanges=array_values(array_filter($pathwayChanges,fn($item)=>$item['change_kind']==='updated'));
    $rewardChanges=student_reward_changes_for_session(db(),(array)($_SESSION['student_pathway_change_window']??[]),(int)$course['enrollment_id'],$studentId);
    $achievementChangeTypes=student_achievement_change_types_for_session(db(),(array)($_SESSION['student_pathway_change_window']??[]),(int)$course['enrollment_id'],$studentId);
    $studentDone=count(array_filter($items,fn($item)=>$item['completed_at']));$confirmed=count(array_filter($items,fn($item)=>$item['completed_at']&&($item['teacher_validated_at']||(!(bool)$item['self_evaluation_enabled']&&!(bool)$item['is_evaluation']&&empty($studentWorks[(int)$item['id']]['submitted'])))));$total=count($items);
    $next=student_next_pathway_item($items);
    $featured=visible_featured_item($items,(int)($course['featured_item_id']??0));
    $openGroups=array_filter([$next['group_id']??null,$featured['group_id']??null]);
    $pathwayTitle=student_pathway_title($studentDone,$total)??'Mon parcours';
    render_student_page_heading($courses,$course,'Mon évolution',$pathwayTitle,(string)$course['description']);
    ?>
    <?php if($pathwayChanges||$achievementChangeTypes||$rewardChanges): ?><section class="pathway-changes"><header><i class="bi bi-stars" aria-hidden="true"></i><span class="eyebrow"><?=e(t('Depuis la dernière visite'))?></span></header><?php if($addedChanges): ?><p><?=e(t(count($addedChanges)===1?'L’étape suivante a été ajoutée :':'Les étapes suivantes ont été ajoutées :'))?></p><?php render_pathway_change_list($addedChanges); ?><?php endif; ?><?php if($updatedChanges): ?><p><?=e(t(count($updatedChanges)===1?'L’étape suivante a été mise à jour :':'Les étapes suivantes ont été mises à jour :'))?></p><?php render_pathway_change_list($updatedChanges); ?><?php endif; ?><?php if($achievementChangeTypes): ?><p><?=e(t(count($achievementChangeTypes)===1?'Le type d’acquis suivant a été modifié :':'Les types d’acquis suivants ont été modifiés :'))?></p><?php render_achievement_change_types($achievementChangeTypes,(int)$course['id']); ?><?php endif; ?><?php if($rewardChanges): ?><p><?=e(t(count($rewardChanges)===1?'L’encouragement suivant a été ajouté :':'Les encouragements suivants ont été ajoutés :'))?></p><?php render_reward_change_list($rewardChanges,(int)$course['id']); ?><?php endif; ?></section><?php endif; ?>
    <?php render_pathway_highlights($next,$featured); ?>
    <section aria-label="<?=e(t('Étapes du parcours'))?>"><div class="timeline"><?php foreach(pathway_group_sections($items,pathway_groups(db(),(int)$course['id'])) as $section): if($section['group'])render_pathway_group_start($section['group'],$section['items'],defaultOpen:in_array($section['group']['id'],$openGroups),showProgress:true); foreach($section['items'] as $item): $isDone=(bool)$item['completed_at'];$isConsultation=!(bool)$item['self_evaluation_enabled']&&!(bool)$item['is_evaluation']&&empty($studentWorks[(int)$item['id']]['submitted']);$isConfirmed=$isDone&&($item['teacher_validated_at']||$isConsultation); ?><div class="timeline-entry" id="pathway-item-<?=$item['id']?>"><a href="<?=route('learn',['item'=>$item['id']])?>" class="timeline-item <?=$isConfirmed?'confirmed':(($isDone||!empty($item['todo_pending']))?'waiting':'')?>"><span class="timeline-state"><?=$isConfirmed?'✓':(($isDone||!empty($item['todo_pending']))?'◷':$item['display_position'])?></span><div><b><?=e($item['title'])?></b><?php render_pathway_step_meta($item,$isDone); ?></div><?php if($item['teacher_validated_at']): ?><em><?= $item['is_evaluation']?e(number_format((float)$item['evaluation_score'],2,',','').'/10'):e(($item['self_evaluation_enabled']?(!empty($item['self_evaluation_binary'])?self_evaluation_answer($item,$item['teacher_level']):t('Niv.').' '.$item['teacher_level']):t('Travail confirmé')))?></em><?php elseif($isConsultation&&$isDone): ?><em><?=e(t(!empty($item['is_controlled_exercise'])?'Réalisé':'Consultée'))?></em><?php endif; ?></a><?php if($item['is_evaluation']): ?><a class="evaluation-return" href="<?=e(route('competencies',['course'=>$course['id'],'kind'=>'evaluation']).'#evaluation-'.$item['id'])?>"><?=e(t('Voir mon évaluation'))?> →</a><?php endif; ?></div><?php endforeach; if($section['group'])render_pathway_group_end(); endforeach; ?></div></section><?php
    render_student_progress_card($studentDone,$confirmed,$total);
}

function render_student_progress_card(int $studentDone, int $confirmed, int $total): void
{
    ?><section class="progress-card"><div class="progress-head"><div><span><?=e(t('Mon parcours'))?></span><b><?=e(t(':done sur :total étapes réalisées',['done'=>$studentDone,'total'=>$total]))?></b></div><strong><?= $total?round($studentDone/$total*100):0 ?>%</strong></div><div class="progress-track"><i style="width:<?=$total?$studentDone/$total*100:0?>%"></i></div><div class="progress-legend"><span>● <?=e(t($confirmed===0?'aucune n’est confirmée pour le moment':($confirmed===1?':count confirmée':':count confirmées'),['count'=>$confirmed]))?></span><span>○ <?=e(t(':count en attente',['count'=>$studentDone-$confirmed]))?></span></div></section><?php
}

function teacher_preview_context(): array
{
    $teacherId=(int)actor()['id'];
    $courses=all("SELECT c.*,COALESCE(ca.last_accessed_at,0) AS last_accessed_at FROM courses c LEFT JOIN course_accesses ca ON ca.course_id=c.id AND ca.user_id=? WHERE c.archived=0 AND (c.teacher_id=? OR EXISTS(SELECT 1 FROM course_teachers ct WHERE ct.course_id=c.id AND ct.teacher_id=?)) ORDER BY COALESCE(ca.last_accessed_at,0) DESC,c.title",[$teacherId,$teacherId,$teacherId]);
    $wanted=(int)($_GET['course']??$_SESSION['teacher_preview_course_id']??($courses[0]['id']??0));$course=null;
    foreach($courses as $candidate)if((int)$candidate['id']===$wanted){$course=$candidate;break;}
    $course??=$courses[0]??null;
    if($course){
        $_SESSION['teacher_preview_course_id']=(int)$course['id'];$accessedAt=next_course_access_timestamp($courses);
        record_course_access(db(),$teacherId,$course,$courses,$accessedAt);
        foreach($courses as &$candidate)if((int)$candidate['id']===(int)$course['id'])$candidate['last_accessed_at']=$accessedAt;
        unset($candidate);
        usort($courses,fn($a,$b)=>(int)$b['last_accessed_at']<=>(int)$a['last_accessed_at']?:strnatcasecmp((string)$a['title'],(string)$b['title']));
        foreach($courses as $candidate)if((int)$candidate['id']===(int)$course['id']){$course=$candidate;break;}
    }else unset($_SESSION['teacher_preview_course_id']);
    return[$courses,$course];
}

function teacher_preview_visibility(array $item): array
{
    return match((string)$item['access_mode']){
        'restricted'=>['preview-access-restricted',t('Accès restreint')],
        'none'=>['preview-access-none',t('Invisible pour les apprenants')],
        default=>['',t('Visible pour tous les apprenants')],
    };
}

function render_teacher_preview_banner(): void
{
    ?><section class="teacher-preview-banner"><i class="bi bi-mortarboard-fill" aria-hidden="true"></i><div><b><?=e(t('Aperçu apprenant'))?></b></div></section><?php
}

function view_teacher_preview(array $courses,?array $course): void
{
    if(!$course){?><div class="empty"><?=e(t('Aucun cours pour le moment.'))?></div><?php return;}
    $items=all('SELECT pi.*,p.title,p.summary,p.status,p.estimated_minutes FROM pathway_items pi JOIN pages p ON p.id=pi.page_id WHERE pi.course_id=? AND NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pi.group_id AND visibility_group.is_visible=0) AND pi.access_mode<>\'none\' ORDER BY pi.position',[$course['id']]);
    $items=number_pathway_items_for_display(teacher_filter_pathway_items(db(),$items,(int)actor()['id']));
    render_teacher_preview_banner();
    if(trim((string)$course['description'])!==''): ?><section class="student-hero teacher-preview-hero"><div><p><?=e($course['description'])?></p></div></section><?php endif; ?>
    <?php $next=student_next_pathway_item($items);
    $featured=visible_featured_item($items,(int)($course['featured_item_id']??0));
    $openGroups=array_filter([$next['group_id']??null,$featured['group_id']??null]);
    render_pathway_highlights($next,$featured,true); ?>
    <section aria-label="<?=e(t('Étapes du parcours'))?>"><div class="preview-visibility-legend"><span class="restricted"><?=e(t('Accès restreint'))?></span></div><div class="timeline teacher-preview-timeline"><?php foreach(pathway_group_sections($items,pathway_groups(db(),(int)$course['id'])) as $section): if($section['group'])render_pathway_group_start($section['group'],$section['items'],defaultOpen:in_array($section['group']['id'],$openGroups),showProgress:true); foreach($section['items'] as $item): [$visibilityClass,$visibilityLabel]=teacher_preview_visibility($item); ?><a href="<?=e(route('teacher-preview-page',['item'=>$item['id']]))?>" class="timeline-item <?=$visibilityClass?>"><span class="timeline-state"><?=e($item['display_position']??'–')?></span><div><b><?=e($item['title'])?></b><?php render_pathway_step_meta($item); ?></div><?php if($visibilityClass): ?><em class="preview-visibility"><?=e($visibilityLabel)?></em><?php endif; ?></a><?php endforeach; if($section['group'])render_pathway_group_end(); endforeach; ?><?php if(!$items): ?><div class="empty"><?=e(t('Aucune étape dans ce parcours.'))?></div><?php endif; ?></div></section><?php
}

function view_teacher_preview_page(): void
{
    $teacherId=(int)actor()['id'];$item=one('SELECT pi.*,p.title,p.summary,p.status,p.estimated_minutes,c.title AS course_title,c.id AS course_id FROM pathway_items pi JOIN pages p ON p.id=pi.page_id JOIN courses c ON c.id=pi.course_id WHERE pi.id=?',[(int)($_GET['item']??0)]);
    if(!$item||$item['access_mode']==='none'||!teacher_can_access_item(db(),(int)$item['id'],$teacherId)){?><div class="empty"><?=e(t('Cette étape n’est pas disponible.'))?></div><?php return;}
    $blocks=all('SELECT * FROM page_blocks WHERE page_id=? ORDER BY position',[$item['page_id']]);$skills=all('SELECT s.* FROM course_skills s JOIN item_skills l ON l.skill_id=s.id WHERE l.pathway_item_id=?',[$item['id']]);$objectives=page_objectives(db(),(int)$item['page_id']);
    $prev=one('SELECT id FROM pathway_items WHERE NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pathway_items.group_id AND visibility_group.is_visible=0) AND access_mode<>\'none\' AND course_id=? AND position<? ORDER BY position DESC LIMIT 1',[$item['course_id'],$item['position']]);$next=one('SELECT id FROM pathway_items WHERE NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pathway_items.group_id AND visibility_group.is_visible=0) AND access_mode<>\'none\' AND course_id=? AND position>? ORDER BY position LIMIT 1',[$item['course_id'],$item['position']]);[$visibilityClass,$visibilityLabel]=teacher_preview_visibility($item);$item['position']=pathway_item_display_position(db(),(int)$item['id'],null,true)??'–';
    render_teacher_preview_banner();
    $hiddenGroup=one('SELECT title FROM pathway_groups WHERE id=? AND course_id=? AND is_visible=0',[(int)($item['group_id']??0),(int)$item['course_id']]);
    if($hiddenGroup)echo '<p class="alert alert-secondary"><i class="bi bi-eye-slash" role="img" aria-label="'.e(t('Masqué pour les apprenants')).'"></i> '.e($hiddenGroup['title']).'</p>';
    ?><div class="reader-top"><a class="back" href="<?=e(route('teacher-preview',['course'=>$item['course_id']]))?>">← <?=e(t('Parcours'))?></a><span><?=e(t('Étape :number',['number'=>$item['position']]))?> · <?=e($item['course_title'])?></span><div class="reader-export-actions"><a class="button secondary reader-pdf-download" href="<?=e(route('pdf-download',['type'=>'item','id'=>$item['id']]))?>" target="_blank" rel="noopener" data-pdf-title="<?=e($item['title'])?>"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i><span><?=e(t('Télécharger le PDF'))?></span></a><?php $sharePage=one('SELECT id,owner_id,title,status FROM pages WHERE id=?',[$item['page_id']]);render_library_share_button($sharePage); ?></div></div><?php render_library_share_modal($sharePage,(int)$item['course_id'],'teacher-preview-page'); ?><article class="reader teacher-preview-reader <?=$visibilityClass?>"><header><div class="reader-meta"><span><?=e(t($item['is_evaluation']?'◆ Évaluation':'Étape :number',['number'=>$item['position']]))?></span><?php if($item['is_evaluation']): ?><span><?=e(t('Pondération ×:weight',['weight'=>number_format((float)$item['evaluation_weight'],1,',','')]))?></span><?php endif; ?><?php if(!empty($item['is_controlled_exercise'])): ?><span><?=e(t('Exercice contrôlé'))?></span><?php endif; ?><?php if($item['self_evaluation_enabled']): ?><span><?=e(self_evaluation_title($item))?></span><?php endif; ?><span>◷ <?=$item['estimated_minutes']?> min</span><?php if($item['deadline']): ?><span><?=e(t('Échéance'))?> <?=date_fr($item['deadline'])?></span><?php endif; ?><?php if($visibilityClass): ?><span class="preview-visibility"><?=e($visibilityLabel)?></span><?php endif; ?></div><h1><?=e($item['title'])?></h1><p><?=e($item['summary'])?></p><?php if($skills||$objectives): ?><div class="chips"><?php foreach($skills as $skill): ?><span class="chip skill"><?=e($skill['code'])?> · <?=e($skill['title'])?></span><?php endforeach; ?><?php foreach($objectives as $objective): ?><span class="chip">◎ <?=e($objective['title'])?></span><?php endforeach; ?></div><?php endif; ?></header>
    <?php render_pathway_event($item); ?>
    <?php if(trim((string)$item['instructions'])!==''): ?><section class="pathway-instructions"><b><?=e(t('Consigne'))?></b><div class="content-block pathway-instructions-body"><?=Markdown::render((string)$item['instructions'])?></div></section><?php endif; ?>
    <?php render_adaptive_qcm($item,$blocks,true); ?>
    <?=questionnaire_results_link((int)$item['page_id'],(int)$item['id'])?>
    <?php foreach($blocks as $block): ?><section class="content-block type-<?=e($block['type'])?>"><?php if($block['type']==='markdown'): ?><?=qcm_teacher_session_links($block['body'],(int)$block['id'],(int)$item['id'])?><?=Qcm::renderPreview($block['body'],(bool)$item['is_evaluation'],(int)$block['id'],(int)$item['id'])?><?php elseif($block['type']==='image'): ?><figure><img src="<?=e(ContentBlock::safeSource($block['body']))?>" alt="<?=e($block['image_alt']??$block['caption'])?>"><figcaption><?=e($block['caption'])?></figcaption></figure><?php elseif($block['type']==='file'): ?><a class="file-card" href="<?=e(ContentBlock::safeSource($block['body']))?>" download><span>↓</span><div><b><?=e($block['caption']?:basename(ContentBlock::safeSource($block['body'])))?></b><small><?=e(t('Télécharger le fichier'))?> · <?=e(ContentBlock::fileInfo($block,APR_PUBLIC_ROOT))?></small></div></a><?php elseif($block['type']==='submission'): ?><?php render_work_block($block); ?><?php else: ?><?=ContentBlock::kind($block)==='media'?ContentBlock::renderMedia($block):Embed::render($block['body'],$block['caption'],$block['embed_height']??null)?><?php endif; ?></section><?php endforeach; ?>
    <section class="private-note-card teacher-preview-control" aria-label="<?=e(t('Mes notes privées'))?>"><div class="private-note-icon"><i class="bi bi-journal-text" aria-hidden="true"></i></div><div><textarea class="form-control" rows="4" disabled placeholder="<?=e(t('Écrivez ici vos repères, questions ou idées…'))?>"></textarea><button class="button secondary" type="button" disabled><?=e(t('Enregistrer'))?></button></div></section>
    <?php if($item['self_evaluation_enabled']): ?><section class="self-check teacher-preview-control"><span class="eyebrow"><?=e(t('Avant de continuer'))?></span><h2><?=e(t('Où en es-tu ?'))?></h2><p><?=e(t(!empty($item['self_evaluation_binary'])?'Réponds par Oui ou Non. Tu peux ensuite modifier ta réponse.':'Choisis le niveau qui te ressemble aujourd’hui. Il pourra évoluer.'))?></p><fieldset disabled><?=render_self_evaluation_picker($item,'preview_level')?><label class="field"><span><?=e(t('Un mot sur ton travail'))?> <em><?=e(t('facultatif'))?></em></span><textarea rows="3" placeholder="<?=e(t('Ce qui a été facile, difficile, ou ce dont tu es fier·e…'))?>"></textarea></label><button class="button primary full" type="button" disabled><?=e(t('Valider et envoyer'))?></button></fieldset></section><?php endif; ?>
    <nav class="reader-nav"><?php if($prev): ?><a href="<?=e(route('teacher-preview-page',['item'=>$prev['id']]))?>">← <?=e(t('Précédent'))?></a><?php else:?><span></span><?php endif; ?><?php if($next): ?><a href="<?=e(route('teacher-preview-page',['item'=>$next['id']]))?>"><?=e(t('Suivant'))?> →</a><?php endif; ?></nav></article><?php
}

function view_learn(): void
{
    $item=one("SELECT pi.*,p.title,p.summary,p.estimated_minutes,c.title AS course_title,c.id AS course_id,e.id AS enrollment_id,pr.student_level,pr.student_note,pr.student_validated_at,pr.completed_at,COALESCE(pr.quiz_generation,0) AS quiz_generation,pr.teacher_level,pr.evaluation_score,pr.teacher_note,pr.teacher_validated_at,
      (SELECT body FROM student_private_notes n WHERE n.student_id=e.student_id AND n.pathway_item_id=pi.id) AS private_note
      FROM pathway_items pi JOIN pages p ON p.id=pi.page_id JOIN courses c ON c.id=pi.course_id JOIN enrollments e ON e.course_id=c.id AND e.student_id=? AND e.status='active' LEFT JOIN progress pr ON pr.pathway_item_id=pi.id AND pr.enrollment_id=e.id WHERE pi.id=?
      AND NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pi.group_id AND visibility_group.is_visible=0) AND (pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=?)))",[actor()['id'],(int)($_GET['item']??0),actor()['id']]);
    if(!$item){?><div class="empty"><?=e(t('Cette étape n’est pas disponible.'))?></div><?php return;}
    if(!(bool)$item['self_evaluation_enabled']&&!(bool)$item['is_evaluation']&&empty($item['is_controlled_exercise'])&&complete_consultation_step(db(),(int)actor()['id'],(int)$item['id']))$item['completed_at']??=gmdate('Y-m-d H:i:s');
    $blocks=all('SELECT * FROM page_blocks WHERE page_id=? ORDER BY position',[$item['page_id']]);
    $skills=all('SELECT s.* FROM course_skills s JOIN item_skills l ON l.skill_id=s.id WHERE l.pathway_item_id=?',[$item['id']]);
    $objectives=page_objectives(db(),(int)$item['page_id']);
    $prev=one("SELECT id FROM pathway_items pi WHERE course_id=? AND position<? AND NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pi.group_id AND visibility_group.is_visible=0) AND (pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=?))) ORDER BY position DESC LIMIT 1",[$item['course_id'],$item['position'],actor()['id']]); $next=one("SELECT id FROM pathway_items pi WHERE course_id=? AND position>? AND NOT EXISTS(SELECT 1 FROM pathway_groups visibility_group WHERE visibility_group.id=pi.group_id AND visibility_group.is_visible=0) AND (pi.access_mode='all' OR (pi.access_mode='restricted' AND EXISTS(SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=?))) ORDER BY position LIMIT 1",[$item['course_id'],$item['position'],actor()['id']]);$item['position']=pathway_item_display_position(db(),(int)$item['id'],(int)actor()['id'])??$item['position'];
    ?><span hidden data-learning-tracker data-item-id="<?=$item['id']?>"></span><?php
    ?><div class="reader-top"><a class="back" href="<?=e(route('student',['course'=>$item['course_id']]).'#pathway-item-'.$item['id'])?>">← <?=e(t('Parcours'))?></a><span><?=e(t('Étape :number',['number'=>$item['position']]))?> · <?=e($item['course_title'])?></span><?php if($item['is_evaluation']): ?><a class="button secondary" href="<?=e(route('competencies',['course'=>$item['course_id'],'kind'=>'evaluation']).'#evaluation-'.$item['id'])?>"><?=e(t('Voir mon évaluation'))?></a><?php endif; ?><?php if(!$item['is_evaluation']&&empty($item['is_controlled_exercise'])): ?><a class="button secondary reader-pdf-download" href="<?=route('pdf-download',['type'=>'item','id'=>$item['id']])?>" target="_blank" rel="noopener" data-pdf-title="<?=e($item['title'])?>"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i><span><?=e(t('Télécharger le PDF'))?></span></a><?php endif; ?></div><article class="reader<?=$item['is_evaluation']?' student-evaluation-reader':''?>"><header><div class="reader-meta"><span><?=e(t($item['is_evaluation']?'◆ Évaluation':'Étape :number',['number'=>$item['position']]))?></span><?php if($item['is_evaluation']): ?><span><?=e(t('Pondération ×:weight',['weight'=>number_format((float)$item['evaluation_weight'],1,',','')]))?></span><?php endif; ?><?php if(!empty($item['is_controlled_exercise'])): ?><span><?=e(t('Exercice contrôlé'))?></span><?php endif; ?><?php if($item['self_evaluation_enabled']): ?><span><?=e(self_evaluation_title($item))?></span><?php endif; ?><span>◷ <?=$item['estimated_minutes']?> min</span><?php if($item['deadline']): ?><span><?=e(t('Échéance'))?> <?=date_fr($item['deadline'])?></span><?php endif; ?></div><h1><?=e($item['title'])?></h1><p><?=e($item['summary'])?></p><?php if($skills||$objectives): ?><div class="chips"><?php foreach($skills as $s): ?><span class="chip skill"><?=e($s['code'])?> · <?=e($s['title'])?></span><?php endforeach; ?><?php foreach($objectives as $o): ?><span class="chip">◎ <?=e($o['title'])?></span><?php endforeach; ?></div><?php endif; ?></header>
    <?php render_pathway_event($item); ?>
    <?php if(trim((string)$item['instructions'])!==''): ?><section class="pathway-instructions"><b><?=e(t('Consigne'))?></b><div class="content-block pathway-instructions-body"><?=Markdown::render((string)$item['instructions'])?></div></section><?php endif; ?>
    <?php render_adaptive_qcm($item,$blocks,false); ?>
    <?php foreach($blocks as $block): ?><section class="content-block type-<?=e($block['type'])?>"><?php if($block['type']==='markdown'): ?><?=Qcm::renderForStudent(db(),$block['body'],(int)$block['id'],(int)$item['id'],(int)actor()['id'])?><?php elseif($block['type']==='image'): ?><figure><img src="<?=e(ContentBlock::safeSource($block['body']))?>" alt="<?=e($block['image_alt']??$block['caption'])?>"><figcaption><?=e($block['caption'])?></figcaption></figure><?php elseif($block['type']==='file'): ?><a class="file-card" href="<?=e(ContentBlock::safeSource($block['body']))?>" download><span>↓</span><div><b><?=e($block['caption']?:basename(ContentBlock::safeSource($block['body'])))?></b><small><?=e(t('Télécharger le fichier'))?> · <?=e(ContentBlock::fileInfo($block,APR_PUBLIC_ROOT))?></small></div></a><?php elseif($block['type']==='submission'): ?><?php render_work_block($block,(int)actor()['id'],(int)$item['id']); ?><?php else: ?><?=ContentBlock::kind($block)==='media'?ContentBlock::renderMedia($block):Embed::render($block['body'],$block['caption'],$block['embed_height']??null)?><?php endif; ?></section><?php endforeach; ?>
    <?php if($item['teacher_validated_at']): ?><div class="validation-result confirmed"><span>✓</span><div><b><?=e($item['is_evaluation']?t('Note obtenue : :score/10 · pondération ×:weight',['score'=>number_format((float)$item['evaluation_score'],2,',',''),'weight'=>number_format((float)$item['evaluation_weight'],1,',','')]):(!$item['self_evaluation_enabled']?t('Travail confirmé'):(!empty($item['self_evaluation_binary'])?t('Réponse confirmée : :answer.',['answer'=>self_evaluation_answer($item,$item['teacher_level'])]):t('Confirmé au niveau :level · :label',['level'=>$item['teacher_level'],'label'=>t(LEVELS[(int)$item['teacher_level']]['label'])]))))?></b><p><?=e($item['teacher_note']?:t($item['is_evaluation']?'Cette évaluation a été notée par votre enseignant.':'Cette étape est validée par votre enseignant.'))?></p></div></div><?php elseif($item['self_evaluation_enabled']&&$item['student_validated_at']): ?><div class="validation-result waiting"><span>◷</span><div><b><?=e(t('Envoyé à votre enseignant'))?></b><p><?=e(t(!empty($item['self_evaluation_binary'])?'Réponse : :answer. Vous pouvez encore la modifier.':'Auto-positionnement : niveau :level. Vous pouvez encore le modifier.',['level'=>$item['student_level'],'answer'=>self_evaluation_answer($item,$item['student_level'])]))?></p></div></div><?php endif; ?>
    <section class="private-note-card" aria-label="<?=e(t('Mes notes privées'))?>"><div class="private-note-icon"><i class="bi bi-journal-text" aria-hidden="true"></i></div><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="save_private_note"><input type="hidden" name="item_id" value="<?=$item['id']?>"><textarea name="body" rows="5" maxlength="10000" aria-label="<?=e(t('Mes notes privées'))?>" placeholder="<?=e(t('Écrivez ici vos repères, questions ou idées…'))?>"><?=e($item['private_note']??'')?></textarea><button class="button secondary"><?=e(t('Enregistrer'))?></button></form></section>
    <?php if($item['self_evaluation_enabled']): ?><section class="self-check"><span class="eyebrow"><?=e(t('Avant de continuer'))?></span><h2><?=e(t('Où en es-tu ?'))?></h2><p><?=e(t(!empty($item['self_evaluation_binary'])?'Réponds par Oui ou Non. Tu peux ensuite modifier ta réponse.':'Choisis le niveau qui te ressemble aujourd’hui. Il pourra évoluer.'))?></p><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="student_validate"><input type="hidden" name="item_id" value="<?=$item['id']?>"><?=render_self_evaluation_picker($item,'level',$item['student_level']===null?null:(int)$item['student_level'])?><label class="field"><span><?=e(t('Un mot sur ton travail'))?> <em><?=e(t('facultatif'))?></em></span><textarea name="note" rows="3" placeholder="<?=e(t('Ce qui a été facile, difficile, ou ce dont tu es fier·e…'))?>"><?=e($item['student_note'])?></textarea></label><button class="button primary full"><?=e(t('Valider et envoyer'))?></button></form></section><?php endif; ?>
    <nav class="reader-nav"><?php if($prev): ?><a href="<?=route('learn',['item'=>$prev['id']])?>">← <?=e(t('Précédent'))?></a><?php else:?><span></span><?php endif; ?><?php if($next): ?><a href="<?=route('learn',['item'=>$next['id']])?>"><?=e(t('Suivant'))?> →</a><?php endif; ?></nav></article><?php
}

function view_competencies(array $courses,?array $course): void
{
    if(!$course)return;
    $evaluations=evaluation_summary(db(),(int)$course['id'],(int)$course['enrollment_id']);
    render_student_page_heading($courses,$course,'Mes évaluations','Mes acquis',t('Retrouve tes objectifs, tes compétences et les commentaires dans la vue détaillée.'),progress_report_internal_url((int)$course['enrollment_id']));
    ?>
    <section class="evaluation-summary"><span><?=e(t('Moyenne pondérée'))?></span><strong><?=$evaluations['average']===null?'—':e(number_format((float)$evaluations['average'],1,',','').'/10')?></strong><small><?=e(t(':graded évaluation(s) notée(s) sur :total',['graded'=>$evaluations['graded'],'total'=>$evaluations['total']]))?></small></section>
    <div class="evaluation-list"><?php foreach($evaluations['rows'] as $evaluation):
      $revealed=(bool)$evaluation['accessible']||$evaluation['evaluation_score']!==null;
      $included=(bool)$evaluation['evaluation_included']&&(bool)$evaluation['framework_tracking_enabled']; ?>
      <article id="evaluation-<?=$evaluation['id']?>"><div><span class="evaluation-position"><?=$evaluation['display_position']??'–'?></span><div><h2><?php if($evaluation['accessible']): ?><a href="<?=e(route('student',['course'=>$course['id']]).'#pathway-item-'.$evaluation['id'])?>"><?=e($evaluation['title'])?></a><?php else: ?><?=e($revealed?$evaluation['title']:t('Évaluation à venir'))?><?php endif; ?></h2><small><?=e(t('Pondération ×:weight',['weight'=>number_format((float)$evaluation['evaluation_weight'],1,',','')]))?><?=$revealed&&$evaluation['deadline']?' · '.e(date_fr($evaluation['deadline'])):''?></small></div></div>
      <strong><?php if(!$included&&$evaluation['evaluation_score']!==null): ?><s><?php endif; ?><?=$evaluation['evaluation_score']===null?e(t('Pas encore notée')):e(number_format((float)$evaluation['evaluation_score'],1,',','').'/10')?><?php if(!$included&&$evaluation['evaluation_score']!==null): ?></s><?php endif; ?></strong>
      <?php if(!$included): ?><small><?=e(t('Non comptabilisé'))?></small><?php endif; ?><?php if($revealed&&$evaluation['teacher_note']): ?><p><?=e($evaluation['teacher_note'])?></p><?php endif; ?></article>
    <?php endforeach; ?><?php if(!$evaluations['rows']): ?><div class="empty"><?=e(t('Aucune évaluation dans ce parcours.'))?></div><?php endif; ?></div><?php
}

function view_announcements(array $courses,?array $course): void
{
    if(!$course)return;$student=(int)actor()['id'];$announcements=course_announcements_for_student(db(),(int)$course['id'],$student);
    ?><section class="page-heading"><?php render_student_course_eyebrow($courses,$course,'Informations du parcours'); ?><h1><i class="bi bi-bell announcement-title-bell"></i> <?=e(t('Annonces'))?></h1><p><?=e(t('Les messages publiés par votre équipe enseignante apparaissent ici.'))?></p></section><div class="announcement-list"><?php foreach($announcements as $announcement): ?><article id="announcement-<?=$announcement['id']?>" class="<?=$announcement['read_at']?'':'was-unread'?>"><header><div><h2><?=e($announcement['title'])?></h2><small><?=e(date_fr($announcement['created_at'],true))?><?= $announcement['author_name']?' · '.e($announcement['author_name']):''?></small></div><?php if(!$announcement['read_at']): ?><span><?=e(t('Nouveau'))?></span><?php endif; ?></header><div class="announcement-body"><?=Markdown::render($announcement['body'])?></div></article><?php endforeach; ?><?php if(!$announcements): ?><div class="empty"><?=e(t('Aucune annonce pour ce parcours.'))?></div><?php endif; ?></div><?php
}

function view_rewards(array $courses,?array $course): void
{
    if(!$course)return; $r=reward_summary((int)$course['enrollment_id']);
    render_student_page_heading($courses,$course,'Mon évolution','Encouragements',t('Ils saluent la manière d’apprendre. Les compétences restent évaluées séparément.'));
    ?><section class="reward-hero"><span>✦</span><div><strong><?=$r['total']?></strong><b><?=e(t('points cumulés'))?></b><small><?=e(t(':count encouragements reçus',['count'=>$r['count']]))?></small></div></section><div class="reward-types"><?php foreach($r['types'] as $type): ?><div style="--reward:<?=e($type['color'])?>"><span><?=e($type['icon'])?></span><b><?=e($type['name'])?></b><em><?=$type['points']?> pts</em></div><?php endforeach; ?></div><section><div class="section-title"><h2><?=e(t('Derniers encouragements'))?></h2></div><div class="reward-feed"><?php foreach($r['recent'] as $award): ?><article><span style="--reward:<?=e($award['color'])?>"><?=e($award['icon'])?></span><div><b><?=e($award['name'])?> · <?=format_signed_points((int)$award['points'])?></b><p><?=e($award['message']?:$award['page_title'])?></p><small><?=date_fr($award['awarded_at'],true)?></small></div></article><?php endforeach; ?><?php if(!$r['recent']): ?><div class="empty"><?=e(t('Les encouragements de votre enseignant apparaîtront ici.'))?></div><?php endif; ?></div></section><?php
}

function teacher_context(bool $withCounts=true): array
{
    $teacherId=(int)actor()['id'];
    $countColumn=$withCounts?",(SELECT COUNT(*) FROM enrollments e JOIN users s ON s.id=e.student_id WHERE e.course_id=c.id AND e.status='active' AND s.account_status='active') AS student_count":'';
    $courses=all("SELECT c.*,COALESCE(ca.last_accessed_at,0) AS last_accessed_at$countColumn
        FROM courses c LEFT JOIN course_accesses ca ON ca.course_id=c.id AND ca.user_id=?
        WHERE (c.teacher_id=? OR EXISTS(SELECT 1 FROM course_teachers ct WHERE ct.course_id=c.id AND ct.teacher_id=?))
          AND archived=0 ORDER BY COALESCE(ca.last_accessed_at,0) DESC,c.title",[$teacherId,$teacherId,$teacherId]);
    if($withCounts)foreach($courses as &$candidate){
        $pending=course_pending_review_counts(db(),(int)$candidate['id']);
        $candidate['waiting_student_count']=$pending['students'];
        $candidate['waiting_evaluation_count']=array_sum($pending['evaluations_by_student']);
    }
    unset($candidate);
    $wanted=(int)($_GET['course']??($courses[0]['id']??0));$course=null;
    foreach($courses as $candidate)if((int)$candidate['id']===$wanted)$course=$candidate;
    $course??=$courses[0]??null;
    if($course){
        $accessedAt=next_course_access_timestamp($courses);
        record_course_access(db(),$teacherId,$course,$courses,$accessedAt);
        foreach($courses as &$candidate)if((int)$candidate['id']===(int)$course['id'])$candidate['last_accessed_at']=$accessedAt;
        unset($candidate);
        usort($courses,fn($a,$b)=>(int)$b['last_accessed_at']<=>(int)$a['last_accessed_at']?:strnatcasecmp((string)$a['title'],(string)$b['title']));
        foreach($courses as $candidate)if((int)$candidate['id']===(int)$course['id']){$course=$candidate;break;}
    }
    return[$courses,$course];
}

function view_teacher(array $courses,?array $course): void
{
    if(!$course)return;
    $students=course_progress_students(db(),(int)$course['id']);
    $sort=in_array((string)($_GET['sort']??''),['name','progress','averages','activity','waiting','points'],true)?(string)$_GET['sort']:'name';
    $direction=in_array((string)($_GET['dir']??''),['asc','desc'],true)?(string)$_GET['dir']:($sort==='name'?'asc':'desc');
    usort($students,static function(array $a,array $b) use($sort,$direction): int {
        $comparison=match($sort){
            'progress'=>(($a['total']?(float)$a['done']/(float)$a['total']:0)<=>($b['total']?(float)$b['done']/(float)$b['total']:0)),
            'averages'=>(($a['evaluation_average']??-1)<=>($b['evaluation_average']??-1))?:(($a['self_average']??-1)<=>($b['self_average']??-1)),
            'activity'=>strcmp((string)($a['last_activity_at']??''),(string)($b['last_activity_at']??'')),
            'waiting'=>(int)$a['waiting']<=>(int)$b['waiting'],
            'points'=>(int)$a['points']<=>(int)$b['points'],
            default=>strnatcasecmp((string)$a['name'],(string)$b['name']),
        };
        if($comparison===0)$comparison=strnatcasecmp((string)$a['name'],(string)$b['name']);
        return $direction==='desc'?-$comparison:$comparison;
    });
    $sortHeading=static function(string $key,string $label) use($course,$sort,$direction): void {
        $active=$sort===$key;$nextDirection=$active?($direction==='asc'?'desc':'asc'):($key==='name'?'asc':'desc');$icon=$active?($direction==='asc'?'bi-arrow-up':'bi-arrow-down'):'bi-arrow-down-up';
        $sortLabel=t('Trier par :column',['column'=>$label]);
        ?><a class="student-sort <?=$active?'active':''?>" href="<?=e(route('teacher',['course'=>$course['id'],'sort'=>$key,'dir'=>$nextDirection]))?>" aria-label="<?=e($sortLabel)?>" title="<?=e($sortLabel)?>"><?=e($label)?><i class="bi <?=e($icon)?>" aria-hidden="true"></i></a><?php
    };
    $evaluationAverage=course_evaluation_average(db(),(int)$course['id']);
    $waiting=array_sum(array_column($students,'waiting'));$qcmStepAverages=Qcm::courseStepAverages(db(),(int)$course['id']);
    ?>
    <section class="teacher-heading dashboard-heading"><div><h1><?=e(t('Tableau de bord'))?></h1><p><?=e($course['title'])?></p></div><div class="dashboard-actions"><a class="dashboard-organize" href="<?=e(route('pathway',['course'=>$course['id']]))?>"><i class="bi bi-signpost-split" aria-hidden="true"></i> <?=e(t('Organiser le parcours'))?></a><?php render_teacher_actions_menu(); ?></div></section>
    <?php render_teacher_calendar($course); ?>
    <section class="metrics"><div><span><?=e(t('Progression moyenne'))?></span><b><?=count($students)?round(array_sum(array_map(fn($s)=>$s['total']?$s['done']/$s['total']*100:0,$students))/count($students)):0?>% / <strong title="<?=e(t('Moyenne pondérée des évaluations'))?> /10"><?=$evaluationAverage===null?'—':e(number_format($evaluationAverage,2,',',''))?></strong></b></div><div class="attention <?=$waiting?'':'complete'?>"><span><?=e(t('À confirmer'))?></span><b><?=$waiting?></b></div><div><span><?=e(t('Prochaine évaluation'))?></span><b><?=e(date_fr(one("SELECT MIN(deadline) AS d FROM pathway_items WHERE course_id=? AND is_evaluation=1 AND deadline>=date('now')",[$course['id']])['d']??null))?></b></div></section>
    <section class="student-progress" data-student-progress><div class="section-title"><div><h2><button class="student-progress-toggle" type="button" aria-expanded="false" aria-controls="student-progress-content" data-student-progress-toggle><i class="bi bi-chevron-right" aria-hidden="true"></i><span><?=e(t('Progression des apprenants'))?></span></button></h2></div></div><div class="student-table" id="student-progress-content" hidden><div class="table-head"><span><?php $sortHeading('name',t('Apprenant')); ?></span><span><?php $sortHeading('progress',t('Progression')); ?></span><span><?php $sortHeading('averages',t('Moyennes')); ?></span><span><?php $sortHeading('activity',t('Dernière activité')); ?></span><span><?php $sortHeading('waiting',t('À confirmer')); ?></span><span><?php $sortHeading('points',t('Encouragements')); ?></span><span></span></div><?php foreach($students as $s): $pct=$s['total']?round($s['done']/$s['total']*100):0; ?><a class="student-row" href="<?=route('student-detail',['enrollment'=>$s['enrollment_id']])?>"><span class="student-name"><i class="avatar" style="--avatar:<?=e($s['color'])?>"><?=e($s['initials'])?></i><b><?=e($s['name'])?></b></span><span class="row-progress"><i><em style="width:<?=$pct?>%"></em></i><b><?=$s['done']?>/<?=$s['total']?></b></span><span class="student-averages" data-label="<?=e(t('Moyennes'))?>"><span title="<?=e(t('Moyenne pondérée des évaluations'))?> /10"><?=$s['evaluation_average']===null?'—':e(number_format($s['evaluation_average'],1,',',''))?></span><span aria-hidden="true"> | </span><span title="<?=e(t('Moyenne des autoévaluations'))?> /3"><?=$s['self_average']===null?'—':e(number_format($s['self_average'],1,',',''))?></span></span><span class="student-last-activity"><i class="bi bi-clock-history" aria-hidden="true"></i><?=e(learning_activity_datetime_label($s['last_activity_at']??null))?></span><span class="waiting-count <?=$s['waiting_evaluations']?'has-evaluations':($s['waiting']?'has-waiting':'')?>" title="<?=e(t(':total à confirmer, dont :evaluations évaluation(s)',['total'=>$s['waiting'],'evaluations'=>$s['waiting_evaluations']]))?>" aria-label="<?=e(t(':total à confirmer, dont :evaluations évaluation(s)',['total'=>$s['waiting'],'evaluations'=>$s['waiting_evaluations']]))?>"><?=$s['waiting']?></span><span class="student-points">✦ <?=$s['points']?></span><strong>›</strong></a><?php endforeach; ?></div></section>
    <?php render_progress_export_modal($course,$students); render_teacher_message_actions($course,$students); render_student_admin_modals($courses,[],(int)$course['id']); ?>
    <?php if($qcmStepAverages): ?><section class="qcm-dashboard"><div class="section-title"><div><h2><i class="bi bi-ui-checks-grid"></i> <?=e(t('Moyennes des QCM'))?></h2></div></div><div class="qcm-step-averages"><?php foreach($qcmStepAverages as $qcmStep): ?><article><span><?=$qcmStep['position']?></span><div><h3><?=e($qcmStep['title'])?></h3><small><?=e(t('Étape :number',['number'=>$qcmStep['position']]))?></small></div><strong title="<?=e($qcmStep['score_percent']===null?t('Aucun résultat'):t('Moyenne du groupe'))?>"><?= $qcmStep['score_percent']===null?'—':e(Qcm::formatScore((float)$qcmStep['score_percent']).' %')?></strong></article><?php endforeach; ?></div></section><?php endif; ?>
    <?php
}

function render_students_action_modals(array $courses,array $students,int $selectedCourse): void
{
    ?>
    <div class="modal fade" id="course-invitation-modal" tabindex="-1" aria-labelledby="course-invitation-title" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
      <div class="modal-header"><div><p class="eyebrow mb-1"><?=e(t('Invitation au parcours'))?></p><h2 class="modal-title fs-5" id="course-invitation-title"><?=e(t('Partager avec les apprenants'))?></h2></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div>
      <div class="modal-body course-invitation" data-course-invitation><label class="field"><span><?=e(t('Parcours'))?></span><select data-invitation-course><?php foreach($courses as $course): $invitationLink=course_invitation_url((string)$course['code']); ?><option value="<?=$course['id']?>" data-code="<?=e($course['code'])?>" data-link="<?=e($invitationLink)?>" <?=$selectedCourse===(int)$course['id']?'selected':''?>><?=e($course['title'])?></option><?php endforeach; ?></select></label><label class="field"><span><?=e(t('Code du parcours'))?></span><div class="copy-field"><input id="course-invite-code" data-invitation-code readonly value=""><button type="button" class="btn btn-outline-secondary" data-copy-target="course-invite-code" data-copy-label="<?=e(t('Copié !'))?>"><i class="bi bi-copy"></i><span><?=e(t('Copier'))?></span></button></div></label><label class="field"><span><?=e(t('Lien d’invitation'))?></span><div class="copy-field"><input id="course-invite-link" data-invitation-link readonly value=""><button type="button" class="btn btn-outline-secondary" data-copy-target="course-invite-link" data-copy-label="<?=e(t('Copié !'))?>"><i class="bi bi-copy"></i><span><?=e(t('Copier'))?></span></button></div></label><p class="muted-copy mb-0"><?=e(t('Un apprenant connecté rejoint directement le parcours ; un nouvel apprenant crée d’abord son compte et valide son courriel.'))?></p></div>
      <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal"><?=e(t('Fermer'))?></button></div>
    </div></div></div>

    <div class="modal fade" id="student-create-modal" tabindex="-1" aria-labelledby="student-create-title" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-scrollable"><form method="post" class="modal-content"><?=csrf_field()?><input type="hidden" name="action" value="create_student">
      <div class="modal-header"><div><p class="eyebrow mb-1"><?=e(t('Nouvel apprenant'))?></p><h2 class="modal-title fs-5" id="student-create-title"><?=e(t('Nouvel accès'))?></h2></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div>
      <div class="modal-body"><div class="two-fields"><label class="field"><span><?=e(t('Prénom'))?></span><input name="first_name" required minlength="2" autocomplete="given-name" placeholder="Lina"></label><label class="field"><span><?=e(t('Nom'))?></span><input name="last_name" required minlength="3" autocomplete="family-name" data-uppercase placeholder="ROSSI"></label></div><label class="field"><span><?=e(t('Courriel'))?></span><input type="email" name="email" required autocomplete="email" placeholder="lina@ecole.ch"></label><div class="two-fields"><label class="field"><span><?=e(t('Groupe classe'))?></span><input name="class_group" required placeholder="10A"></label><label class="field"><span><?=e(t('Téléphone'))?> <em><?=e(t('facultatif'))?></em></span><input type="tel" name="phone" autocomplete="tel" placeholder="+41 …"></label></div><fieldset><legend><?=e(t('Inscrire immédiatement à'))?></legend><?php foreach($courses as $course): ?><label class="check plain course-check"><input type="checkbox" name="courses[]" value="<?=$course['id']?>"><span><i style="--course:<?=e($course['accent'])?>"></i><?=e($course['title'])?></span></label><?php endforeach; ?></fieldset><div class="generated-code" data-code-preview><span><?=e(t('Code apprenant généré'))?></span><b>— — — — —</b><small><?=e(t('Les espaces du nom sont ignorés.'))?></small></div></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal"><?=e(t('Fermer'))?></button><button class="button primary"><?=e(t('Créer et inscrire'))?></button></div>
    </form></div></div>

    <div class="modal fade" id="student-bulk-modal" tabindex="-1" aria-labelledby="student-bulk-title" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
      <div class="modal-header"><h2 class="modal-title fs-5" id="student-bulk-title"><i class="bi bi-people me-2"></i><?=e(t('Inscription groupée'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div>
      <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="enroll_students"><div class="modal-body"><label class="field"><span><?=e(t('Parcours'))?></span><select name="course_id" required><?php foreach($courses as $course): ?><option value="<?=$course['id']?>" <?=$selectedCourse===(int)$course['id']?'selected':''?>><?=e($course['title'])?></option><?php endforeach; ?></select></label><div class="bulk-list"><?php foreach($students as $student): if($student['account_status']!=='active')continue; ?><label><input type="checkbox" name="students[]" value="<?=$student['id']?>"><span class="avatar mini" style="--avatar:<?=e($student['color'])?>"><?=e($student['initials'])?></span><span><b><?=e($student['first_name'].' '.$student['last_name'])?></b><small><?=e($student['class_group'])?></small></span></label><?php endforeach; ?></div></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal"><?=e(t('Fermer'))?></button><button class="button secondary"><?=e(t('Inscrire la sélection'))?></button></div></form>
    </div></div></div>

    <div class="modal fade" id="student-transfer-modal" tabindex="-1" aria-labelledby="student-transfer-title" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
      <div class="modal-header"><h2 class="modal-title fs-5" id="student-transfer-title"><i class="bi bi-arrow-down-up me-2"></i><?=e(t('Importer ou exporter les apprenants'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div>
      <div class="modal-body"><div class="transfer-grid pathway-transfer-grid"><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="export_students"><h3><?=e(t('Exporter mes apprenants'))?></h3><p class="muted-copy"><?=e(t('Le fichier contient les profils et leurs inscriptions à vos parcours, jamais de secret de connexion.'))?></p><button class="button secondary"><i class="bi bi-download"></i> <?=e(t('Exporter le JSON'))?></button></form><form method="post" enctype="multipart/form-data" data-student-import data-immediate-confirm="<?=e(t('Activer immédiatement les nouveaux comptes sans validation de leur courriel ?'))?>"><?=csrf_field()?><input type="hidden" name="action" value="import_students"><h3><?=e(t('Importer des apprenants'))?></h3><label class="field"><span><?=e(t('Fichier JSON'))?></span><input type="file" name="import_file" accept="application/json,.json" required><small><?=e(t('Maximum 500 apprenants et 25 Mo par fichier.'))?></small></label><label class="field"><span><?=e(t('Mode'))?></span><select name="mode"><option value="update"><?=e(t('Modifier/créer, conserver les autres inscriptions'))?></option><option value="overwrite"><?=e(t('Écraser les inscriptions de mes parcours'))?></option></select></label><label class="field"><span><?=e(t('Activation des nouveaux comptes'))?></span><select name="account_activation"><option value="email"><?=e(t('Validation par courriel par chaque apprenant'))?></option><option value="immediate"><?=e(t('Activation immédiate par l’enseignant'))?></option></select><small><?=e(t('L’activation immédiate rend les nouveaux comptes utilisables dès la fin de l’import.'))?></small></label><button class="button primary"><?=e(t('Importer les apprenants'))?></button></form></div></div>
    </div></div></div>
    <?php
}

function view_students(): void
{
    $teacher=require_actor();
    $courses=all("SELECT c.*,(SELECT COUNT(*) FROM enrollments e JOIN users s ON s.id=e.student_id WHERE e.course_id=c.id AND e.status='active' AND s.account_status='active') AS student_count FROM courses c WHERE c.teacher_id=? AND c.archived=0 ORDER BY c.title",[$teacher['id']]);
    $students=all("SELECT u.*,GROUP_CONCAT(DISTINCT c.title) AS course_titles,GROUP_CONCAT(DISTINCT c.id) AS course_ids FROM users u LEFT JOIN enrollments e ON e.student_id=u.id LEFT JOIN courses c ON c.id=e.course_id AND (c.teacher_id=:teacher OR EXISTS(SELECT 1 FROM course_teachers ct WHERE ct.course_id=c.id AND ct.teacher_id=:teacher)) WHERE u.role='student' AND (u.managed_by=:teacher OR c.id IS NOT NULL) GROUP BY u.id ORDER BY u.account_status,u.class_group,u.last_name,u.first_name",[':teacher'=>(int)$teacher['id']]);

    $filterCourses=all("SELECT c.id,c.title FROM courses c WHERE c.archived=0 AND (c.teacher_id=:teacher OR EXISTS(SELECT 1 FROM course_teachers ct WHERE ct.course_id=c.id AND ct.teacher_id=:teacher)) ORDER BY c.title",[':teacher'=>(int)$teacher['id']]);
    $progressions=[];
    foreach(all("SELECT e.id,e.student_id,c.id AS course_id,c.title FROM enrollments e JOIN courses c ON c.id=e.course_id JOIN users u ON u.id=e.student_id WHERE e.status='active' AND u.account_status='active' AND c.archived=0 AND (c.teacher_id=:teacher OR EXISTS(SELECT 1 FROM course_teachers ct WHERE ct.course_id=c.id AND ct.teacher_id=:teacher)) ORDER BY c.title,e.id",[':teacher'=>(int)$teacher['id']]) as $enrollment)$progressions[(int)$enrollment['student_id']][]=$enrollment;

    $selectedCourse=(int)($_GET['course']??($courses[0]['id']??0));
    $selectedStudent=(int)($_GET['student']??0);
    $studentSearch=mb_substr(trim((string)($_GET['search']??'')),0,200);
    $selectedGroup=mb_strtolower(mb_substr(trim((string)($_GET['group']??'')),0,100),'UTF-8');
    $selectedFilterCourse=max(0,(int)($_GET['course_filter']??0));
    if(!in_array($selectedCourse,array_map('intval',array_column($courses,'id')),true))$selectedCourse=(int)($courses[0]['id']??0);
    $groups=array_values(array_unique(array_filter(array_map(static fn(array $student):string=>trim((string)$student['class_group']),$students))));sort($groups,SORT_NATURAL|SORT_FLAG_CASE);
    ?>
    <section class="teacher-heading action-heading"><div class="action-heading-copy"><p class="eyebrow"><?=e(t('Gestion des accès'))?></p><div class="action-heading-title"><h1><?=e(t('Apprenants & inscriptions'))?></h1><div class="dropdown pathway-actions-menu" data-page-actions><button class="btn btn-light pathway-actions-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?=e(t('Actions des apprenants'))?>" title="<?=e(t('Actions des apprenants'))?>"><i class="bi bi-three-dots-vertical" aria-hidden="true"></i></button><ul class="dropdown-menu dropdown-menu-end"><li><button type="button" class="dropdown-item" data-add-followup><i class="bi bi-journal-plus" aria-hidden="true"></i><span><?=e(t('Ajouter un suivi'))?></span></button></li><?php if($courses): ?><li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#course-invitation-modal"><i class="bi bi-send" aria-hidden="true"></i><span><?=e(t('Invitation au parcours'))?></span></button></li><?php endif; ?><li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#student-create-modal"><i class="bi bi-person-plus" aria-hidden="true"></i><span><?=e(t('Nouvel apprenant'))?></span></button></li><li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#student-bulk-modal"><i class="bi bi-people" aria-hidden="true"></i><span><?=e(t('Inscription groupée'))?></span></button></li><li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#student-transfer-modal"><i class="bi bi-arrow-down-up" aria-hidden="true"></i><span><?=e(t('Importer ou exporter les apprenants'))?></span></button></li></ul></div></div><p data-student-count><?=e(t(':count apprenant(s) sur la plateforme',['count'=>count($students)]))?></p></div></section>
    <section class="student-directory-tools" data-student-filters><label class="student-search"><i class="bi bi-search"></i><input type="search" data-student-search value="<?=e($studentSearch)?>" placeholder="<?=e(t('Rechercher par nom, prénom ou courriel'))?>" autocomplete="off"></label><select data-student-group aria-label="<?=e(t('Filtrer par groupe'))?>"><option value=""><?=e(t('Tous les groupes'))?></option><?php foreach($groups as $group): $groupValue=mb_strtolower($group,'UTF-8'); ?><option value="<?=e($groupValue)?>" <?=$selectedGroup===$groupValue?'selected':''?>><?=e($group)?></option><?php endforeach; ?></select><select data-student-course aria-label="<?=e(t('Filtrer par parcours'))?>"><option value=""><?=e(t('Tous les parcours'))?></option><?php foreach($filterCourses as $course): ?><option value="<?=$course['id']?>" <?=$selectedFilterCourse===(int)$course['id']?'selected':''?>><?=e($course['title'])?></option><?php endforeach; ?></select></section>
    <div class="student-admin-layout single"><section><div class="directory-list"><?php foreach($students as $student): $courseIds=' '.implode(' ',array_filter(array_map('intval',explode(',',(string)$student['course_ids'])))).' ';$isSelectedStudent=$selectedStudent===(int)$student['id']; ?><article id="student-<?=$student['id']?>" data-student-card <?=$isSelectedStudent?'data-student-card-selected':''?> data-search="<?=e(mb_strtolower($student['first_name'].' '.$student['last_name'].' '.$student['email'],'UTF-8'))?>" data-group="<?=e(mb_strtolower(trim((string)$student['class_group']),'UTF-8'))?>" data-courses="<?=e($courseIds)?>"><div class="student-directory-badges"><span class="avatar" style="--avatar:<?=e($student['color'])?>"><?=e($student['initials'])?></span><?php render_student_account_status($student); ?></div><div class="directory-identity"><b data-student-display-name><?=e($student['first_name'].' '.$student['last_name'])?></b><span data-student-display-contact><?=e($student['email'])?> · <?=e(t('Groupe :group',['group'=>$student['class_group']]))?></span><small><?=e($student['course_titles']?:t('Aucun cours'))?></small></div><div class="student-directory-actions"><div class="student-code"><span><?=e(t('Code'))?></span><b><?=e($student['login_code'])?></b></div><?php render_student_management($student,$isSelectedStudent,$progressions[(int)$student['id']]??[]); ?></div></article><?php endforeach; ?></div><div class="empty" data-student-empty hidden><?=e(t('Aucun apprenant ne correspond à ces critères.'))?></div></section></div>
    <?php render_students_action_modals($courses,$students,$selectedCourse);
    render_student_admin_modals($courses,$students);
}

function view_students_legacy(): void
{
    $teacher=require_actor();
    $courses=all("SELECT c.*,(SELECT COUNT(*) FROM enrollments e JOIN users s ON s.id=e.student_id WHERE e.course_id=c.id AND e.status='active' AND s.account_status='active') AS student_count FROM courses c WHERE c.teacher_id=? AND c.archived=0 ORDER BY c.title",[$teacher['id']]);
    $students=all('SELECT u.*,COUNT(DISTINCT e.id) AS course_count,GROUP_CONCAT(DISTINCT c.title) AS course_titles
        FROM users u LEFT JOIN enrollments e ON e.student_id=u.id LEFT JOIN courses c ON c.id=e.course_id AND c.teacher_id=?
        WHERE u.role=? AND (u.managed_by=? OR EXISTS(SELECT 1 FROM enrollments oe JOIN courses oc ON oc.id=oe.course_id WHERE oe.student_id=u.id AND oc.teacher_id=?)) GROUP BY u.id ORDER BY u.account_status,u.class_group,u.last_name,u.first_name',[$teacher['id'],'student',$teacher['id'],$teacher['id']]);
    $selectedCourse=(int)($_GET['course']??($courses[0]['id']??0));
    $inviteCourse=null;foreach($courses as $candidate)if((int)$candidate['id']===$selectedCourse)$inviteCourse=$candidate;$inviteCourse??=$courses[0]??null;
    $inviteUrl=$inviteCourse?course_invitation_url((string)$inviteCourse['code']):'';
    ?><section class="teacher-heading"><div><p class="eyebrow"><?=e(t('Gestion des accès'))?></p><h1><?=e(t('Apprenants & inscriptions'))?></h1><p><?=e(t(':count apprenant(s) sur la plateforme',['count'=>count($students)]))?></p></div><a class="button secondary" href="#new-student">＋ <?=e(t('Nouvel apprenant'))?></a></section><div class="student-admin-layout"><section><div class="directory-list"><?php foreach($students as $student): ?><article><div class="student-directory-badges"><span class="avatar" style="--avatar:<?=e($student['color'])?>"><?=e($student['initials'])?></span><?php render_student_account_status($student); ?></div><div class="directory-identity"><b><?=e($student['first_name'].' '.$student['last_name'])?></b><span><?=e($student['email'])?> · <?=e(t('Groupe :group',['group'=>$student['class_group']]))?></span><small><?=e($student['course_titles']?:t('Aucun cours'))?></small></div><div class="student-directory-actions"><div class="student-code"><span><?=e(t('Code'))?></span><b><?=e($student['login_code'])?></b></div><?php render_student_management($student); ?></div></article><?php endforeach; ?></div></section><aside id="new-student" class="student-admin-side"><?php if($inviteCourse): ?><section class="settings-card course-invitation"><p class="eyebrow"><?=e(t('Invitation au parcours'))?></p><h2><?=e(t('Partager avec les apprenants'))?></h2><label class="field"><span><?=e(t('Parcours'))?></span><select onchange="location.href=this.value"><?php foreach($courses as $course): ?><option value="<?=route('students',['course'=>$course['id']])?>" <?=$inviteCourse['id']===$course['id']?'selected':''?>><?=e($course['title'])?></option><?php endforeach; ?></select></label><label class="field"><span><?=e(t('Code du parcours'))?></span><div class="copy-field"><input id="course-invite-code" readonly value="<?=e($inviteCourse['code'])?>"><button type="button" class="btn btn-outline-secondary" data-copy-target="course-invite-code" data-copy-label="<?=e(t('Copié !'))?>"><i class="bi bi-copy"></i><span><?=e(t('Copier'))?></span></button></div></label><label class="field"><span><?=e(t('Lien d’invitation'))?></span><div class="copy-field"><input id="course-invite-link" readonly value="<?=e($inviteUrl)?>"><button type="button" class="btn btn-outline-secondary" data-copy-target="course-invite-link" data-copy-label="<?=e(t('Copié !'))?>"><i class="bi bi-copy"></i><span><?=e(t('Copier'))?></span></button></div></label><p class="muted-copy mb-0"><?=e(t('Un apprenant connecté rejoint directement le parcours ; un nouvel apprenant crée d’abord son compte et valide son courriel.'))?></p></section><?php endif; ?><section class="settings-card create-student"><p class="eyebrow"><?=e(t('Nouvel accès'))?></p><h2><?=e(t('Inscrire un apprenant'))?></h2><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="create_student"><div class="two-fields"><label class="field"><span><?=e(t('Prénom'))?></span><input name="first_name" required minlength="2" autocomplete="given-name" placeholder="Lina"></label><label class="field"><span><?=e(t('Nom'))?></span><input name="last_name" required minlength="3" autocomplete="family-name" data-uppercase placeholder="ROSSI"></label></div><label class="field"><span><?=e(t('Courriel'))?></span><input type="email" name="email" required autocomplete="email" placeholder="lina@ecole.ch"></label><div class="two-fields"><label class="field"><span><?=e(t('Groupe classe'))?></span><input name="class_group" required placeholder="10A"></label><label class="field"><span><?=e(t('Téléphone'))?> <em><?=e(t('facultatif'))?></em></span><input type="tel" name="phone" autocomplete="tel" placeholder="+41 …"></label></div><fieldset><legend><?=e(t('Inscrire immédiatement à'))?></legend><?php foreach($courses as $course): ?><label class="check plain course-check"><input type="checkbox" name="courses[]" value="<?=$course['id']?>"><span><i style="--course:<?=e($course['accent'])?>"></i><?=e($course['title'])?></span></label><?php endforeach; ?></fieldset><div class="generated-code" data-code-preview><span><?=e(t('Code apprenant généré'))?></span><b>— — — — —</b><small><?=e(t('Les espaces du nom sont ignorés.'))?></small></div><button class="button primary full"><?=e(t('Créer et inscrire'))?></button></form></section><section class="settings-card bulk-enroll"><p class="eyebrow"><?=e(t('Inscription groupée'))?></p><h2><?=e(t('Ajouter plusieurs apprenants'))?></h2><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="enroll_students"><label class="field"><span><?=e(t('Cours'))?></span><select name="course_id" required><?php foreach($courses as $course): ?><option value="<?=$course['id']?>" <?=$selectedCourse===$course['id']?'selected':''?>><?=e($course['title'])?></option><?php endforeach; ?></select></label><div class="bulk-list"><?php foreach($students as $student): if($student["account_status"]!=="active")continue; ?><label><input type="checkbox" name="students[]" value="<?=$student['id']?>"><span class="avatar mini" style="--avatar:<?=e($student['color'])?>"><?=e($student['initials'])?></span><span><b><?=e($student['first_name'].' '.$student['last_name'])?></b><small><?=e($student['class_group'])?></small></span></label><?php endforeach; ?></div><button class="button secondary full"><?=e(t('Inscrire la sélection'))?></button></form></section></aside></div><?php
}

function render_student_account_status(array $student): void
{
    $labels=['active'=>'Actif','pending'=>'Courriel à valider','archived'=>'Compte archivé'];
    if(!empty($student['login_blocked_at'])){echo '<span class="status draft"><i class="bi bi-lock me-1" aria-hidden="true"></i>'.e(t('Accès bloqué')).'</span>';return;}
    ?><span class="status <?=$student['account_status']==='active'?'ready':'draft'?>"><?=e(t($labels[$student['account_status']]??$student['account_status']))?></span><?php
}

function render_student_management(array $student,bool $open=false,array $progressions=[]): void
{
    ?><div class="student-management-trigger"><button type="button" class="btn btn-outline-secondary" data-student-manage="<?=(int)$student['id']?>" <?=$open?'data-student-auto-open':''?>><?=e(t('Admin'))?></button>
      <?php if(count($progressions)===1): ?><a class="btn btn-outline-primary" data-student-progression href="<?=route('student-detail',['enrollment'=>$progressions[0]['id']])?>"><?=e(t('Progression'))?></a>
      <?php elseif($progressions): ?><div class="dropdown"><button type="button" class="btn btn-outline-primary dropdown-toggle" data-student-progression data-bs-toggle="dropdown" aria-expanded="false"><?=e(t('Progression'))?></button><ul class="dropdown-menu dropdown-menu-end student-progression-menu"><?php foreach($progressions as $enrollment): ?><li><a class="dropdown-item" href="<?=route('student-detail',['enrollment'=>$enrollment['id']])?>"><?=e($enrollment['title'])?></a></li><?php endforeach; ?></ul></div>
      <?php else: ?><button type="button" class="btn btn-outline-secondary" disabled title="<?=e(t('Aucune progression disponible.'))?>"><?=e(t('Progression'))?></button><?php endif; ?>
    </div><?php
}

function render_student_management_sections(array $student,string $section): void
{
    $teacher=require_actor();
    $enrollments=all('SELECT e.id,e.status,e.archived_at,c.title FROM enrollments e JOIN courses c ON c.id=e.course_id WHERE e.student_id=? AND c.teacher_id=? ORDER BY c.title',[$student['id'],$teacher['id']]);
    $otherCount=(int)(one('SELECT COUNT(*) AS n FROM enrollments e JOIN courses c ON c.id=e.course_id WHERE e.student_id=? AND c.teacher_id<>?',[$student['id'],$teacher['id']])['n']??0);
    $canManageAccount=(int)($student['managed_by']??0)===(int)$teacher['id']||($enrollments&&$otherCount===0);
    $canValidate=(int)($student['managed_by']??0)===(int)$teacher['id']||(bool)$enrollments;
    if($section==='enrollments'): ?>
        <h3><?=e(t('Participations'))?></h3>
        <?php if(!$enrollments): ?><p class="muted-copy"><?=e(t('Aucune participation à vos cours.'))?></p><?php endif; ?>
        <?php foreach($enrollments as $enrollment): ?>
          <div class="management-row"><div><b><?=e($enrollment['title'])?></b><small><?=e(t($enrollment['status']==='active'?'Participation active':'Participation archivée'))?></small></div><div class="management-actions">
            <?php if($enrollment['status']==='active'): ?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="manage_enrollment"><input type="hidden" name="enrollment_id" value="<?=$enrollment['id']?>"><input type="hidden" name="operation" value="archive"><button class="btn btn-sm btn-outline-secondary"><?=e(t('Archiver'))?></button></form>
            <?php else: ?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="manage_enrollment"><input type="hidden" name="enrollment_id" value="<?=$enrollment['id']?>"><input type="hidden" name="operation" value="reactivate"><button class="btn btn-sm btn-outline-primary"><?=e(t('Réactiver'))?></button></form><?php endif; ?>
            <form method="post" onsubmit="return confirm('<?=e(t('Retirer définitivement cet apprenant du cours et supprimer sa progression associée ?'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="manage_enrollment"><input type="hidden" name="enrollment_id" value="<?=$enrollment['id']?>"><input type="hidden" name="operation" value="delete"><button class="btn btn-sm btn-outline-danger"><?=e(t('Retirer définitivement'))?></button></form>
          </div></div>
        <?php endforeach; ?>
    <?php else: ?>
        <hr><h3><?=e(t('Compte apprenant'))?></h3>
        <?php if($student['account_status']==='pending'&&$canValidate): ?><form method="post" class="mb-3" onsubmit="return confirm('<?=e(t('Valider le courriel de cet apprenant à sa place et activer son compte ?'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="validate_student_email"><input type="hidden" name="student_id" value="<?=$student['id']?>"><button class="btn btn-sm btn-primary"><i class="bi bi-envelope-check me-1"></i><?=e(t('Valider le courriel et activer'))?></button></form><?php endif; ?>
        <?php if($otherCount): ?><p class="alert alert-light border small"><?=e(t('Ce compte participe aussi à un cours d’un autre enseignant : son archivage ou sa suppression globale est désactivé.'))?></p>
        <?php elseif(!$canManageAccount): ?><p class="muted-copy"><?=e(t('Ce compte est géré par un autre enseignant.'))?></p><?php endif; ?>
        <div class="management-actions justify-content-start">
        <?php render_student_login_block($student); ?>
        <?php if(!$otherCount&&$canManageAccount): ?><?php if($student['account_status']==='active'): ?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="manage_student_account"><input type="hidden" name="student_id" value="<?=$student['id']?>"><input type="hidden" name="operation" value="archive"><button class="btn btn-sm btn-outline-secondary"><?=e(t('Archiver le compte'))?></button></form><?php elseif($student['account_status']==='archived'): ?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="manage_student_account"><input type="hidden" name="student_id" value="<?=$student['id']?>"><input type="hidden" name="operation" value="reactivate"><button class="btn btn-sm btn-outline-primary"><?=e(t('Réactiver le compte'))?></button></form><?php endif; ?><form method="post" onsubmit="return confirm('<?=e(t('Effacer définitivement ce compte apprenant, toutes ses participations, progressions et encouragements ? Cette action est irréversible.'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="manage_student_account"><input type="hidden" name="student_id" value="<?=$student['id']?>"><input type="hidden" name="operation" value="delete"><button class="btn btn-sm btn-danger"><?=e(t('Effacer définitivement'))?></button></form><?php endif; ?>
        </div>
    <?php endif;
}

function render_student_secondary_email_form(array $student,bool $insideManagement=false): void
{
    ?><form method="post" class="<?=$insideManagement?'management-secondary-email':''?>"><?=csrf_field()?><input type="hidden" name="action" value="update_student_secondary_email"><input type="hidden" name="student_id" value="<?=$student['id']?>"><label class="field"><span><?=e(t('Adresse privée — invisible pour l’apprenant'))?></span><div class="secondary-email-fields"><input type="email" name="secondary_email" maxlength="254" value="<?=e($student['secondary_email']??'')?>" placeholder="<?=e(t('Adresse électronique facultative'))?>"><button class="btn btn-sm btn-outline-secondary"><?=e(t('Enregistrer'))?></button></div></label></form><?php
}

function view_student_detail(): void
{
    $teacherId=(int)actor()['id'];
    $e=one("SELECT e.*,u.name,u.email,u.initials,u.color,c.title AS course_title,c.id AS course_id
        FROM enrollments e JOIN users u ON u.id=e.student_id JOIN courses c ON c.id=e.course_id
        WHERE e.id=? AND e.status='active' AND u.account_status='active'",
        [(int)($_GET['enrollment']??0)]);
    if(!$e||!teacher_can_access_course(db(),(int)$e['course_id'],$teacherId)){?><div class="empty"><?=e(t('Apprenant introuvable.'))?></div><?php return;}

    $items=all("SELECT pi.*,p.title,pr.student_level,pr.student_note,pr.student_validated_at,pr.completed_at,COALESCE(pr.quiz_generation,0) AS quiz_generation,
        pr.teacher_level,pr.evaluation_score,COALESCE(pr.evaluation_included,1) AS evaluation_included,pr.teacher_note,pr.teacher_validated_at,
        (SELECT MAX(lv.last_seen_at) FROM learning_visits lv
         WHERE lv.student_id=? AND lv.pathway_item_id=pi.id
           AND lv.last_seen_at>=datetime('now','-1 month')) AS last_visit_at
        FROM pathway_items pi JOIN pages p ON p.id=pi.page_id
        LEFT JOIN progress pr ON pr.pathway_item_id=pi.id AND pr.enrollment_id=?
        WHERE pi.course_id=? AND ((pi.access_mode='all'
          OR (pi.access_mode='restricted' AND EXISTS(SELECT 1 FROM pathway_item_students a WHERE a.pathway_item_id=pi.id AND a.student_id=?))) OR pi.is_evaluation=1) ORDER BY pi.position",
        [$e['student_id'],$e['id'],$e['course_id'],$e['student_id']]);
    $detailDisplayPositions=pathway_display_position_map(db(),(int)$e['course_id'],(int)$e['student_id']);
    foreach($items as &$detailItem)$detailItem['position']=$detailDisplayPositions[(int)$detailItem['id']]??'–';
    unset($detailItem);
    $activity=learning_activity_report(db(),(int)$e['id'],$teacherId);
    $rewards=reward_summary((int)$e['id']);
    $types=all('SELECT * FROM reward_types WHERE course_id=? AND active=1 ORDER BY name',[$e['course_id']]);
    $neighbors=student_detail_neighbors(db(),(int)$e['course_id'],(int)$e['id']);
    $pendingReviews=course_pending_review_counts(db(),(int)$e['course_id']);
    $quizCompletion=$pendingReviews['quiz'];
    $workStates=WorkSubmission::courseStates(db(),(int)$e['course_id']);
    $trackedEvaluations=evaluation_summary(db(),(int)$e['course_id'],(int)$e['id'],true);
    render_student_admin_modals([],[],(int)$e['course_id']);
    $reportLink=one('SELECT token,enabled FROM progress_report_links WHERE enrollment_id=?',[$e['id']]);
    $reportEnabled=$reportLink&&(bool)$reportLink['enabled'];
    $modalId='activity-history-'.(int)$e['id'];
    ?>
    <div class="student-detail-navigation"><a class="back" href="<?=route('teacher',['course'=>$e['course_id']])?>">← <?=e(t('Retour au groupe'))?></a><nav class="student-detail-pager" aria-label="<?=e(t('Navigation entre les apprenants'))?>"><?php if($neighbors['previous']): ?><a href="<?=route('student-detail',['enrollment'=>$neighbors['previous']])?>">← <?=e(t('Précédent'))?></a><?php else: ?><span aria-disabled="true">← <?=e(t('Précédent'))?></span><?php endif; ?><?php if($neighbors['next']): ?><a href="<?=route('student-detail',['enrollment'=>$neighbors['next']])?>"><?=e(t('Suivant'))?> →</a><?php else: ?><span aria-disabled="true"><?=e(t('Suivant'))?> →</span><?php endif; ?></nav></div>
    <section class="student-profile">
      <span class="avatar large" style="--avatar:<?=e($e['color'])?>"><?=e($e['initials'])?></span>
      <div class="student-profile-identity"><p class="eyebrow"><?=e($e['course_title'])?></p><h1><?=e($e['name'])?></h1><p><?=e($e['email'])?></p></div>
      <div class="student-profile-actions">
        <div class="student-report-controls">
          <a class="button secondary" href="<?=e(progress_report_internal_url((int)$e['id']))?>" aria-label="<?=e(t('Bilan'))?>" title="<?=e(t('Bilan'))?>"><i class="bi bi-file-earmark-bar-graph" aria-hidden="true"></i><span><?=e(t('Bilan'))?></span></a>
          <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="<?=$reportEnabled?'revoke_progress_report':'activate_progress_report'?>"><input type="hidden" name="enrollment_id" value="<?=(int)$e['id']?>">
            <button class="button secondary" aria-label="<?=e(t($reportEnabled?'Désactiver bilan':'Activer bilan'))?>" title="<?=e(t($reportEnabled?'Désactiver l’accès externe au bilan':'Activer l’accès externe au bilan'))?>"><i class="bi <?=$reportEnabled?'bi-link-45deg':'bi-shield-lock'?>" aria-hidden="true"></i><span><?=e(t($reportEnabled?'Désactiver bilan':'Activer bilan'))?></span></button>
          </form>
          <button class="button secondary" type="button" data-bs-toggle="modal" data-bs-target="#<?=$modalId?>" aria-label="<?=e(t('Visites'))?>" title="<?=e(t('Visites'))?>"><i class="bi bi-clock-history" aria-hidden="true"></i><span><?=e(t('Visites'))?></span></button>
        </div>
        <?php if($reportEnabled): ?><small class="student-report-access"><?=e(t('Lien externe activé'))?></small><?php endif; ?>
        <div class="student-profile-summary"><div class="student-score"><b aria-label="<?=e($rewards['total'].' '.t('points cumulés'))?>">✦ <?=$rewards['total']?></b></div><button type="button" class="btn btn-outline-secondary student-profile-manage" data-student-manage="<?=(int)$e['student_id']?>" aria-label="<?=e(t('Gestion de l’apprenant'))?>" title="<?=e(t('Gestion de l’apprenant'))?>"><i class="bi bi-person-gear" aria-hidden="true"></i></button></div>
      </div>
    </section>
    <div class="detail-grid"><section><div class="review-list">
    <?php $pendingReviewOpened=false; foreach($items as $item): $qcmSummary=Qcm::summary(db(),(int)$e['student_id'],(int)$item['id']);$selfEvaluation=(bool)$item['self_evaluation_enabled'];$isEvaluation=(bool)$item['is_evaluation'];$isConsultation=!$selfEvaluation&&!$isEvaluation;$hasQcm=$isEvaluation&&isset($quizCompletion['expected'][(int)$item['id']]);$qcmComplete=$hasQcm&&!empty($quizCompletion['completed'][(int)$e['student_id']][(int)$item['id']]);$workState=$workStates[(int)$e['student_id']][(int)$item['id']]??null;$readyForReview=WorkSubmission::canReview($isEvaluation,$selfEvaluation,(bool)$item['student_validated_at'],$hasQcm,$qcmComplete,$workState);$canTeacherAssess=$isEvaluation||$readyForReview;$needsReview=$readyForReview&&!$item['teacher_validated_at'];$status=$item['teacher_validated_at']?($isEvaluation?number_format((float)$item['evaluation_score'],2,',','').'/10':($selfEvaluation?(!empty($item['self_evaluation_binary'])?self_evaluation_answer($item,$item['teacher_level']):t('Niv.').' '.$item['teacher_level']):t('Travail confirmé'))):($isConsultation?t($workState?($workState['ready']?'Travail rendu':($workState['complete']?'À consulter':'À rendre')):($item['completed_at']?(!empty($item['is_controlled_exercise'])?'Réalisé':'Consultée'):(!empty($item['is_controlled_exercise'])?'À faire':'À consulter'))):t($readyForReview?($isEvaluation?'À noter':'À confirmer'):'À faire')); ?>
      <article class="review-card <?=$needsReview?'needs-review':''?><?=$canTeacherAssess?' review-card-editable':''?>">
        <header>
          <span><?=$item['position']?></span>
          <div><h3><?=e($item['title'])?></h3></div>
          <div class="review-status">
            <em><?=e($status)?></em>
            <?php if($qcmSummary): ?><small class="qcm-teacher-score"><i class="bi bi-ui-checks-grid"></i> <?=e(t('QCM · :score %',['score'=>Qcm::formatScore((float)$qcmSummary['score_percent'])]))?></small><?php endif; ?>
          </div>
          <small class="review-meta"><span><?=date_fr($item['deadline'])?><?= $isEvaluation?' · '.e(t('Évaluation')):''?><?= !empty($item['is_controlled_exercise'])?' · '.e(t('Exercice contrôlé')):''?><?= $selfEvaluation?' · '.e(self_evaluation_title($item)):''?></span><span class="review-activity"><?=e(learning_activity_datetime_label($item['last_visit_at']))?><?php if($isEvaluation&&!$item['evaluation_included']): ?><span class="review-excluded"> · <?=e(t('Non comptabilisé'))?></span><?php endif; ?></span></small>
        </header>
        <?php if($hasQcm): ?><details class="quiz-retake"><summary><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> <?=e(t('Autoriser un nouvel essai'))?></summary>
          <form method="post" class="p-3"><?=csrf_field()?><input type="hidden" name="action" value="authorize_quiz_retake"><input type="hidden" name="item_id" value="<?=$item['id']?>"><input type="hidden" name="enrollment_id" value="<?=$e['id']?>"><input type="hidden" name="quiz_epoch" value="<?=e(QuizAttempts::epoch($item))?>">
            <p><?=e(t('Cette action supprime les notes et résultats de cette activité pour cet apprenant uniquement. Ses anciens onglets ne pourront plus envoyer de réponses. Les statistiques déjà acquises des questions sont conservées.'))?></p>
            <label class="check plain"><input type="checkbox" name="confirm_retake" value="1" required> <?=e(t('Je confirme la suppression du résultat précédent.'))?></label>
            <button class="button secondary"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> <?=e(t('Autoriser un nouvel essai'))?></button>
          </form></details><?php endif; ?>
        <?php if($canTeacherAssess): $openReview=$needsReview&&!$pendingReviewOpened;if($openReview)$pendingReviewOpened=true;$editLabel=t($isEvaluation?($item['teacher_validated_at']?'Modifier la note':'Noter l’évaluation'):($selfEvaluation?($item['teacher_validated_at']?'Modifier la confirmation':(!empty($item['self_evaluation_binary'])?'Confirmer la réponse':'Confirmer le niveau')):($item['teacher_validated_at']?'Modifier la confirmation':'Confirmer la réception'))); ?>
          <details class="review-edit"<?=$openReview?' open':''?>>
            <summary class="review-edit-toggle<?=$needsReview?' review-edit-pending':''?>" title="<?=e($editLabel)?>" aria-label="<?=e($editLabel)?>"><i class="bi <?=$needsReview?'bi-pencil-fill':'bi-pencil'?>" aria-hidden="true"></i></summary>
            <?php if($selfEvaluation&&$item['student_validated_at']&&trim((string)$item['student_note'])!==''): ?><div class="student-self"><p><?=e($item['student_note'])?></p></div><?php endif; ?>
            <?php render_work_reviews(db(),(int)$e['student_id'],(int)$item['id'],(int)$e['id']); ?>
            <form method="post" class="review-form"><?=csrf_field()?>
              <input type="hidden" name="action" value="teacher_validate"><input type="hidden" name="enrollment_id" value="<?=$e['id']?>"><input type="hidden" name="item_id" value="<?=$item['id']?>">
              <?php if($item['is_evaluation']): ?><label class="field evaluation-score-field"><span><?=e(t('Note sur 10'))?> <small><?=e(t('Pondération ×:weight',['weight'=>number_format((float)$item['evaluation_weight'],1,',','')]))?></small></span><input type="number" name="score" min="0" max="10" step="0.01" value="<?=e($item['evaluation_score']??'')?>"><small><?=e(t('Laissez la note vide pour annuler la validation.'))?></small></label>
                <input type="hidden" name="evaluation_inclusion_present" value="1">
                <label class="evaluation-average-switch">
                  <input class="visually-hidden" type="checkbox" role="switch" name="evaluation_included" value="1" <?=$item['evaluation_included']?'checked':''?> aria-label="<?=e(t('Utilisé dans la moyenne'))?>">
                  <span class="evaluation-average-track" aria-hidden="true"></span>
                  <span class="evaluation-average-included"><?=e(t('Utilisé dans la moyenne'))?></span>
                  <span class="evaluation-average-excluded"><?=e(t('Non comptabilisé'))?></span>
                </label>
              <?php elseif($selfEvaluation): ?><?=render_self_evaluation_picker($item,'level',$item['teacher_level']===null?(int)$item['student_level']:(int)$item['teacher_level'])?><?php endif; ?>
              <label class="field"><span><?=e(t("Note / Commentaire (visible par l'apprenant)"))?></span><textarea name="note" rows="4" placeholder="<?=e(t('Votre appréciation…'))?>"><?=e($item['teacher_note'])?></textarea></label>
              <div class="reward-form"><label class="field"><span><?=e(t('Petit encouragement'))?> <em><?=e(t('facultatif'))?></em></span><select name="reward_type_id" class="reward-select"><option value=""><?=e(t('Aucun cette fois'))?></option><?php foreach($types as $type): ?><option value="<?=$type['id']?>" data-points="<?=$type['default_points']?>"><?=e($type['icon'].' '.$type['name'])?></option><?php endforeach; ?></select></label><label class="field points"><span><?=e(t('Points'))?></span><input type="number" name="points" min="-100" max="100" value="1"></label><label class="field reward-message"><span><?=e(t('Pourquoi ?'))?></span><input name="reward_message" placeholder="<?=e(t('Un encouragement concret'))?>"></label></div>
              <button class="button primary"><?=e(t($item['is_evaluation']?'Enregistrer la note':'Confirmer'))?></button>
            </form>
          </details>
        <?php else: render_work_reviews(db(),(int)$e['student_id'],(int)$item['id'],(int)$e['id']); endif; ?>
      </article>
    <?php endforeach; ?>
    </div></section><aside>
      <section class="student-evaluation-average"><span><?=e(t('Moyenne pondérée des évaluations'))?></span><strong><?=$trackedEvaluations['average']===null?'—':e(number_format((float)$trackedEvaluations['average'],2,',','').'/10')?></strong><small><?=e(t(':graded évaluation(s) notée(s) sur :total',['graded'=>$trackedEvaluations['graded'],'total'=>$trackedEvaluations['total']]))?></small></section>
      <h2><?=e(t('Acquis confirmés'))?></h2>
      <?php foreach(framework_progress((int)$e['course_id'],(int)$e['id'],'skill') as $skill): ?><div class="mini-mastery"><span><?=e($skill['code'])?> · <?=e($skill['title'])?></span><i><em style="width:<?=level_percent($skill['teacher_level']===null?null:(float)$skill['teacher_level'])?>%"></em></i><small><?=level_label($skill['teacher_level']===null?null:(int)round($skill['teacher_level']))?></small></div><?php endforeach; ?>
      <h2><?=e(t('Derniers encouragements'))?></h2>
      <?php foreach($rewards['recent'] as $reward): ?><div class="mini-reward"><span><?=e($reward['icon'])?></span><div><b><?=e($reward['name'])?> · <?=format_signed_points((int)$reward['points'])?></b><small><?=e($reward['message'])?></small></div></div><?php endforeach; ?>
    </aside></div>

    <div class="modal fade activity-modal" id="<?=$modalId?>" tabindex="-1" aria-labelledby="<?=$modalId?>-title" aria-hidden="true">
      <div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><div><p class="eyebrow mb-1"><?=e(t('30 derniers jours'))?></p><h2 class="modal-title fs-4" id="<?=$modalId?>-title"><?=e(t('Visites de :name',['name'=>$e['name']]))?></h2></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div>
        <div class="modal-body">
          <p class="activity-retention"><i class="bi bi-shield-check"></i> <?=e(t('La durée correspond au temps actif dans un onglet visible. Ces données sont automatiquement effacées après un mois.'))?></p>
          <?php if($activity): ?><div class="table-responsive"><table class="table activity-table align-middle">
            <thead><tr><th><?=e(t('Jour'))?></th><th><?=e(t('Page'))?></th><th><?=e(t('Première visite'))?></th><th><?=e(t('Dernière activité'))?></th><th><?=e(t('Sessions'))?></th><th><?=e(t('Temps actif'))?></th></tr></thead>
            <tbody><?php foreach($activity as $row): ?><tr><td><b><?=e($row['day_label'])?></b></td><td><span><?=e(t('Étape :number',['number'=>$row['position']]))?></span><strong><?=e($row['title'])?></strong></td><td><?=learning_activity_time_label($row['first_at'])?></td><td><?=learning_activity_time_label($row['last_at'])?></td><td><?=$row['sessions']?></td><td><b><?=e(learning_activity_duration_label($row['duration_seconds']))?></b></td></tr><?php endforeach; ?></tbody>
          </table></div><?php else: ?><div class="empty"><?=e(t('Aucune page consultée au cours des 30 derniers jours.'))?></div><?php endif; ?>
        </div>
      </div></div>
    </div>
    <?php
}

function view_student_detail_legacy(): void
{
    $e=one("SELECT e.*,u.name,u.email,u.initials,u.color,c.title AS course_title,c.id AS course_id FROM enrollments e JOIN users u ON u.id=e.student_id JOIN courses c ON c.id=e.course_id WHERE e.id=? AND e.status='active' AND u.account_status='active' AND c.teacher_id=?",[(int)($_GET['enrollment']??0),actor()['id']]); if(!$e){?><div class="empty">Apprenant introuvable.</div><?php return;}
    $items=all('SELECT pi.*,p.title,pr.student_level,pr.student_note,pr.student_validated_at,pr.teacher_level,pr.teacher_note,pr.teacher_validated_at FROM pathway_items pi JOIN pages p ON p.id=pi.page_id LEFT JOIN progress pr ON pr.pathway_item_id=pi.id AND pr.enrollment_id=? WHERE pi.course_id=? ORDER BY pi.position',[$e['id'],$e['course_id']]);
    $rewards=reward_summary((int)$e['id']); $types=all('SELECT * FROM reward_types WHERE course_id=? AND active=1 ORDER BY name',[$e['course_id']]);
    ?><a class="back" href="<?=route('teacher',['course'=>$e['course_id']])?>">← Retour au groupe</a><section class="student-profile"><span class="avatar large" style="--avatar:<?=e($e['color'])?>"><?=e($e['initials'])?></span><div><p class="eyebrow"><?=e($e['course_title'])?></p><h1><?=e($e['name'])?></h1><p><?=e($e['email'])?></p></div><div class="student-score"><b>✦ <?=$rewards['total']?></b><span>points</span></div></section><div class="detail-grid"><section><div class="section-title"><h2>Étapes du parcours</h2></div><div class="review-list"><?php foreach($items as $item): ?><article class="review-card <?= $item['student_validated_at']&&!$item['teacher_validated_at']?'needs-review':''?>"><header><span><?=$item['position']?></span><div><h3><?=e($item['title'])?></h3><small><?=date_fr($item['deadline'])?><?= $item['is_evaluation']?' · Évaluation':''?></small></div><em><?= $item['teacher_validated_at']?'Niv. '.$item['teacher_level']:($item['student_validated_at']?'À confirmer':'À faire')?></em></header><?php if($item['student_validated_at']): ?><div class="student-self"><b>Auto-évaluation · niveau <?=$item['student_level']?></b><p><?=e($item['student_note']?:'Aucun commentaire.')?></p></div><details <?=$item['teacher_validated_at']?'':'open'?>> <summary><?= $item['teacher_validated_at']?'Modifier la confirmation':(!empty($item['self_evaluation_binary'])?'Confirmer la réponse':'Confirmer le niveau')?> </summary><form method="post" class="review-form"><?=csrf_field()?><input type="hidden" name="action" value="teacher_validate"><input type="hidden" name="enrollment_id" value="<?=$e['id']?>"><input type="hidden" name="item_id" value="<?=$item['id']?>"><?=render_self_evaluation_picker($item,'level',$item['teacher_level']===null?(int)$item['student_level']:(int)$item['teacher_level'])?><label class="field"><span>Note / Commentaire (visible par l'apprenant)</span><textarea name="note" rows="4" placeholder="Votre appréciation…"><?=e($item['teacher_note'])?></textarea></label><div class="reward-form"><label class="field"><span>Petit encouragement <em>facultatif</em></span><select name="reward_type_id" class="reward-select"><option value="">Aucun cette fois</option><?php foreach($types as $t): ?><option value="<?=$t['id']?>" data-points="<?=$t['default_points']?>"><?=e($t['icon'].' '.$t['name'])?></option><?php endforeach; ?></select></label><label class="field points"><span>Points</span><input type="number" name="points" min="-100" max="100" value="1"></label><label class="field reward-message"><span>Pourquoi ?</span><input name="reward_message" placeholder="Un encouragement concret"></label></div><button class="button primary">Confirmer</button></form></details><?php endif; ?></article><?php endforeach; ?></div></section><aside><h2>Acquis confirmés</h2><?php foreach(framework_progress((int)$e['course_id'],(int)$e['id'],'skill') as $skill): ?><div class="mini-mastery"><span><?=e($skill['code'])?> · <?=e($skill['title'])?></span><i><em style="width:<?=level_percent($skill['teacher_level']===null?null:(float)$skill['teacher_level'])?>%"></em></i><small><?=level_label($skill['teacher_level']===null?null:(int)round($skill['teacher_level']))?></small></div><?php endforeach; ?><h2>Derniers encouragements</h2><?php foreach($rewards['recent'] as $r): ?><div class="mini-reward"><span><?=e($r['icon'])?></span><div><b><?=e($r['name'])?> · <?=format_signed_points((int)$r['points'])?></b><small><?=e($r['message'])?></small></div></div><?php endforeach; ?></aside></div><?php
}

function render_library_import_modal(): void
{
    ?><div class="modal fade" id="library-import-modal" tabindex="-1" aria-labelledby="library-import-title" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h2 class="modal-title fs-5" id="library-import-title"><i class="bi bi-box-arrow-in-down me-2"></i><?=e(t('Importer une page JSON'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div><form method="post" enctype="multipart/form-data"><?=csrf_field()?><input type="hidden" name="action" value="import_page"><div class="modal-body"><label class="field"><span><?=e(t('Fichier de page'))?></span><input type="file" name="import_file" accept="application/json,.json" required></label><label class="field"><span><?=e(t('Mode'))?></span><select name="mode"><option value="copy"><?=e(t('Créer une copie modifiable'))?></option><option value="overwrite"><?=e(t('Écraser la page portant la même référence'))?></option></select></label></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal"><?=e(t('Fermer'))?></button><button class="button primary"><?=e(t('Importer la page'))?></button></div></form></div></div></div><?php
}

function render_library_inline_field(array $page,string $field): void
{
    $title=$field==='title';$tag=$title?'h2':'p';$value=(string)$page[$field];
    $label=t($title?'Modifier le titre':'Modifier la description');$empty=t('Ajouter une description');
    $id='library-'.$page['id'].'-'.$field;
    ?><div class="library-inline-field" data-library-inline data-field="<?=e($field)?>" data-empty-text="<?=e($empty)?>" data-edit-label="<?=e($label)?>" data-error-message="<?=e(t('Enregistrement impossible. Réessayez.'))?>">
      <<?=$tag?>><button type="button" class="library-field-display" data-edit-library-field aria-label="<?=e($label.' : '.($value!==''?$value:$empty))?>" aria-expanded="false" aria-controls="<?=$id?>-form"><span data-library-field-value><?=$value!==''?e($value):e($empty)?></span><i class="bi bi-pencil" aria-hidden="true"></i></button></<?=$tag?>>
      <form id="<?=$id?>-form" class="library-field-form" data-library-field-form hidden method="post">
        <label class="visually-hidden" for="<?=$id?>"><?=e($label)?></label>
        <?php if($title): ?><input id="<?=$id?>" name="value" value="<?=e($value)?>" required><?php else: ?><textarea id="<?=$id?>" name="value" rows="3"><?=e($value)?></textarea><?php endif; ?>
        <div class="library-field-actions"><button class="btn btn-sm btn-dark" type="submit"><?=e(t('Enregistrer'))?></button><button class="btn btn-sm btn-light" type="button" data-cancel-library-field><?=e(t('Annuler'))?></button><button class="btn btn-sm btn-light" type="button" data-reload-library hidden><?=e(t('Recharger'))?></button></div>
      </form><small class="library-field-status" data-library-field-status role="status"></small>
    </div><?php
}

function render_library_card(array $p,array $catalog,bool $showAll=false): void
{
    $sharing=$catalog['sharing'];$tagsByPage=$catalog['tagsByPage'];$objectivesByPage=$catalog['objectivesByPage'];
      $info=$sharing[(int)$p['id']];
      $pageTags=$tagsByPage[(int)$p['id']]??[];
      $pageObjectives=$objectivesByPage[(int)$p['id']]??[];
      $searchExtra=$info['owner_name'].' '.$info['copy_source_name'].' '.implode(' ',array_column($pageTags,'name')).' '.implode(' ',array_column($pageObjectives,'title'));
      $search=mb_strtolower($p['title'].' '.$p['summary'].' '.$searchExtra,'UTF-8');
      ?><article class="page-card <?=e($info['card_class'])?>" <?=$info['own']||$showAll?'':'hidden'?> data-page-id="<?=(int)$p['id']?>" data-page-revision="<?=(int)$p['revision']?>" data-owner-id="<?=$info['owner_id']?>" data-sharing=" <?=e(implode(' ',$info['filters']))?> " data-page-card data-search="<?=e($search)?>" data-search-extra="<?=e($searchExtra)?>" data-status="<?=e($p['status'])?>" data-tags=" <?=e(implode(' ',array_column($pageTags,'id')))?> " data-objectives=" <?=e(implode(' ',array_map(static fn(array $objective):string=>sha1(mb_strtolower($objective['title'],'UTF-8')),$pageObjectives)))?> ">
        <div class="page-card-top"><span class="library-status-marks"><span class="status <?=$p['status']?>"><?=e(t($p['status']==='ready'?'Prêt':'Brouillon'))?></span><?php render_library_sharing_marks($info); ?></span><?php if($info['incoming']): ?><span class="library-owner-chip" title="<?=e(t('Propriétaire : :name',['name'=>$info['owner_name']]))?>"><?=e($info['owner_name'])?></span><?php endif; ?><em><?=$p['estimated_minutes']?> min</em></div>
        <?php render_library_inline_field($p,'title');render_library_inline_field($p,'summary'); ?>
        <div class="chips"><?php foreach($pageTags as $tag): ?><span style="--tag:<?=e($tag['color'])?>"><?=e($tag['name'])?></span><?php endforeach; ?></div>
        <?php if($pageObjectives): ?><div class="page-objectives"><?php foreach($pageObjectives as $objective):
          $long=mb_strlen($objective['title'],'UTF-8')>40;
          $short=$long?mb_substr($objective['title'],0,40,'UTF-8').'...':$objective['title'];
          if($long||trim($objective['description'])!==''): ?>
            <details class="library-objective"><summary><span aria-hidden="true">◎ </span><span class="library-objective-short"><?=e($short)?></span><span class="library-objective-full"><?=e($objective['title'])?></span></summary><?php if(trim($objective['description'])!==''): ?><p><?=nl2br(e($objective['description']))?></p><?php endif; ?></details>
          <?php else: ?><small>◎ <?=e($short)?></small><?php endif; endforeach; ?></div><?php endif; ?>
        <?php if($info['copied']): ?><p class="library-copy-origin" title="<?=e(t('Copie indépendante de :name',['name'=>$info['copy_source_name']]))?>"><i class="bi bi-copy" aria-hidden="true"></i> <?=e(t('Copie indépendante de :name',['name'=>$info['copy_source_name']]))?></p><?php endif; ?>
        <footer><span><?=e(t(':count blocs',['count'=>$p['blocks']]))?></span><span><?=e(t($p['usages']?t(':count parcours',['count'=>$p['usages']]):t('Hors parcours')))?></span><a class="library-edit-link" href="<?=route('page-edit',['id'=>$p['id']])?>"><?=e(t('Modifier'))?> →</a></footer>
      </article><?php
}

function view_library(): void
{
    $teacher=actor();$teacherId=(int)$teacher['id'];
    $catalog=library_catalog(db(),$teacherId);
    ['pages'=>$pages,'tags'=>$tags,'objectives'=>$objectives,'sharing'=>$sharing]=$catalog;
    $ownPages=array_values(array_filter($pages,static fn(array $page):bool=>(int)$page['owner_id']===$teacherId));
    $ownCount=count($ownPages);$showAll=($_GET['all']??'')==='1';
    $initial=$showAll||count($pages)<=LIBRARY_CARD_BATCH_SIZE?$pages:array_slice($ownPages,0,LIBRARY_CARD_BATCH_SIZE);
    ?><section class="teacher-heading action-heading"><div class="action-heading-copy"><p class="eyebrow"><?=e(t('Atelier'))?></p><div class="action-heading-title"><h1><?=e(t('Bibliothèque de contenus'))?></h1><div class="dropdown pathway-actions-menu" data-page-actions><button class="btn btn-light pathway-actions-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?=e(t('Actions de la bibliothèque'))?>" title="<?=e(t('Actions de la bibliothèque'))?>"><i class="bi bi-three-dots-vertical" aria-hidden="true"></i></button><ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="<?=route('page-edit')?>"><i class="bi bi-file-earmark-plus" aria-hidden="true"></i><span><?=e(t('Nouvelle page'))?></span></a></li><li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#library-import-modal"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i><span><?=e(t('Importer une page JSON'))?></span></button></li></ul></div></div><p><?=e(t('Préparez aujourd’hui, utilisez dans un parcours quand vous le souhaitez.'))?></p></div></section>
    <div class="library-tools" data-library-filters data-batch-size="<?=LIBRARY_CARD_BATCH_SIZE?>">
      <label class="library-search"><i class="bi bi-search" aria-hidden="true"></i><input type="search" data-page-search placeholder="<?=e(t('Titre, texte, tag ou objectif…'))?>"></label>
      <select data-page-status aria-label="<?=e(t('Filtrer par statut'))?>"><option value=""><?=e(t('Tous les statuts'))?></option><option value="ready"><?=e(t('Prêt'))?></option><option value="draft"><?=e(t('Brouillon'))?></option></select>
      <select data-page-tag aria-label="<?=e(t('Filtrer par tag'))?>"><option value=""><?=e(t('Tous les tags'))?></option><?php foreach($tags as $tag): ?><option value="<?=$tag['id']?>"><?=e($tag['name'])?></option><?php endforeach; ?></select>
      <select data-page-objective aria-label="<?=e(t('Filtrer par objectif'))?>"><option value=""><?=e(t('Tous les objectifs'))?></option><?php foreach($objectives as $objective): ?><option value="<?=sha1(mb_strtolower($objective['title'],'UTF-8'))?>"><?=e($objective['title'])?></option><?php endforeach; ?></select>
      <span data-page-count><?=e(t(':count page(s)',['count'=>$ownCount]))?></span>
      <?php render_library_origin_filters($pages,$sharing,$teacher); ?>
    </div>
    <script type="application/json" data-library-index><?=json_encode(library_search_index($catalog),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)?></script>
    <div class="page-grid" data-library-grid><?php foreach($initial as $p)render_library_card($p,$catalog,$showAll); ?></div>
    <div class="library-pagination" data-library-pagination data-loading="<?=e(t('Chargement…'))?>" data-error="<?=e(t('Chargement impossible. Réessayez.'))?>" data-retry="<?=e(t('Réessayer'))?>" data-more="<?=e(t('Afficher davantage de contenus'))?>">
      <button type="button" class="btn btn-light" data-library-more <?=$ownCount>LIBRARY_CARD_BATCH_SIZE?'':'hidden'?>><?=e(t('Afficher davantage de contenus'))?></button>
      <span role="status" data-library-load-status></span>
      <noscript><a href="<?=e(route('library',['all'=>1]))?>"><?=e(t('Voir tous les contenus'))?></a></noscript>
    </div>
    <div class="empty" data-library-empty <?=$ownCount?'hidden':''?>><?=e(t('Aucune page ne correspond à ces filtres.'))?></div>
    <div class="library-sharing-legend" aria-label="<?=e(t('Repères de partage'))?>">
      <span><?php render_sharing_dot('outgoing',t('Mes contenus partagés')); ?> <?=e(t('Mes contenus partagés'))?></span>
      <span><?php render_sharing_dot('incoming',t('Contenus externes partagés avec moi')); ?> <?=e(t('Contenus externes partagés avec moi'))?></span>
      <span><?php render_sharing_dot('copy',t('Copie indépendante autorisée')); ?> <?=e(t('Copie indépendante autorisée'))?></span>
      <span><?php render_sharing_dot('external',t('Utilisation externe autorisée')); ?> <?=e(t('Utilisation externe autorisée'))?></span>
    </div><?php render_library_import_modal();
}

function render_collaboration_comments(string $type,int $subjectId,bool $embedded=false): void
{
    $open=collaboration_comments(db(),$type,$subjectId,'open');$history=collaboration_comments(db(),$type,$subjectId,'resolved');$modalId='comment-history-'.$type.'-'.$subjectId;$addFormId='add-comment-'.$type.'-'.$subjectId;$addLabel=$type==='course'?'Ajouter un commentaire à l’attention de l’équipe enseignante':'Ajouter un commentaire';
    ?><section class="collaboration-comments" id="collaboration-comments-<?=e($type)?>-<?=$subjectId?>"><div class="comment-heading"><h2><?=e(t('Commentaires'))?></h2><button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#<?=$modalId?>"><i class="bi bi-clock-history"></i> <?=e(t('Historique'))?><?php if($history): ?> · <?=count($history)?><?php endif; ?></button></div>
      <?php foreach($open as $comment): $resolveFormId='resolve-comment-'.$comment['id']; ?><article class="collaboration-comment"><header><b><?=e(collaboration_person_label($comment))?></b><small><?=e(date_fr($comment['created_at'],true))?></small></header><p><?=nl2br(e($comment['body']))?></p><?php if($embedded): ?><button form="<?=$resolveFormId?>" class="btn btn-sm btn-outline-success">✓ <?=e(t('Marquer comme traité'))?></button><?php else: ?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="resolve_collaboration_comment"><input type="hidden" name="comment_id" value="<?=$comment['id']?>"><button class="btn btn-sm btn-outline-success">✓ <?=e(t('Marquer comme traité'))?></button></form><?php endif; ?></article><?php endforeach; ?>
      <?php if(!$open): ?><p class="muted-copy"><?=e(t('Aucun commentaire en attente.'))?></p><?php endif; ?>
      <?php if($embedded): ?><div class="comment-form"><label class="field"><span><?=e(t($addLabel))?></span><textarea form="<?=$addFormId?>" name="body" rows="3" maxlength="3000" required placeholder="<?=e(t('Décrivez précisément le point à traiter…'))?>"></textarea></label><button form="<?=$addFormId?>" class="button secondary"><?=e(t('Publier'))?></button></div><?php else: ?><form method="post" class="comment-form"><?=csrf_field()?><input type="hidden" name="action" value="add_collaboration_comment"><input type="hidden" name="subject_type" value="<?=e($type)?>"><input type="hidden" name="subject_id" value="<?=$subjectId?>"><label class="field"><span><?=e(t($addLabel))?></span><textarea name="body" rows="3" maxlength="3000" required placeholder="<?=e(t('Décrivez précisément le point à traiter…'))?>"></textarea></label><button class="button secondary"><?=e(t('Publier'))?></button></form><?php endif; ?>
    </section><div class="modal fade" id="<?=$modalId?>" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content"><div class="modal-header"><h2 class="modal-title fs-4"><?=e(t('Historique des commentaires'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div><div class="modal-body comment-history"><?php foreach($history as $comment): ?><article><header><b><?=e(collaboration_person_label($comment))?></b><small><?=e(date_fr($comment['created_at'],true))?></small></header><p><?=nl2br(e($comment['body']))?></p><footer>✓ <?=e(t('Traité par :name le :date',['name'=>collaboration_person_label($comment,'resolver'),'date'=>date_fr($comment['resolved_at'],true)]))?></footer></article><?php endforeach; ?><?php if(!$history): ?><div class="empty"><?=e(t('Aucun commentaire traité.'))?></div><?php endif; ?></div></div></div></div><?php
}

function render_embedded_comment_forms(string $type,int $subjectId): void
{
    ?><form hidden method="post" id="add-comment-<?=$type?>-<?=$subjectId?>"><?=csrf_field()?><input type="hidden" name="action" value="add_collaboration_comment"><input type="hidden" name="subject_type" value="<?=e($type)?>"><input type="hidden" name="subject_id" value="<?=$subjectId?>"></form><?php
    foreach(collaboration_comments(db(),$type,$subjectId,'open') as $comment): ?><form hidden method="post" id="resolve-comment-<?=$comment['id']?>"><?=csrf_field()?><input type="hidden" name="action" value="resolve_collaboration_comment"><input type="hidden" name="comment_id" value="<?=$comment['id']?>"></form><?php endforeach;
}

function view_page_edit(): void
{
    $teacherId=(int)actor()['id'];$id=(int)($_GET['id']??0);$page=$id?one('SELECT p.*,u.name AS owner_name FROM pages p JOIN users u ON u.id=p.owner_id WHERE p.id=?',[$id]):null;
    if($id&&(!$page||!teacher_can_access_page(db(),$id,$teacherId))){?><div class="empty"><?=e(t('Cette page n’existe pas ou ne vous est pas partagée.'))?></div><?php return;}
    $returnCourseId=page_pathway_return_course(db(),$id,$teacherId,(int)($_GET['course']??0));
    $blocks=$id?all('SELECT * FROM page_blocks WHERE page_id=? ORDER BY position',[$id]):[['id'=>0,'type'=>'markdown','body'=>'# Votre titre\n\nCommencez à écrire ici…','caption'=>'','revision'=>0]];
    $tags=all('SELECT * FROM tags ORDER BY name');$selected=$id?array_map('intval',array_column(tags_for_page($id),'id')):[];$pageObjectives=$id?page_objectives(db(),$id):[];$isOwner=$page&&(int)$page['owner_id']===$teacherId;$openPageCommentCount=$page?count(collaboration_comments(db(),'page',$id,'open')):0;
    $retry=$_SESSION['page_editor_input']??null;
    if($retry&&(int)$retry['teacher_id']===$teacherId&&(int)$retry['page_id']===$id){
        unset($_SESSION['page_editor_input']);$post=$retry['post'];$storedById=array_column($blocks,null,'id');$blocks=[];
        foreach((array)($post['block_type']??[]) as $index=>$kind){
            $block=$storedById[(int)($post['block_id'][$index]??0)]??['id'=>0,'revision'=>0];
            $block=array_replace($block,['type'=>in_array($kind,ContentBlock::TYPES,true)?$kind:'markdown','body'=>(string)($post['block_body'][$index]??''),'caption'=>(string)($post['block_caption'][$index]??''),'revision'=>(int)($post['block_revision'][$index]??0),'image_alt'=>$post['block_image_alt'][$index]??null,'embed_kind'=>$kind==='media'?'media':($kind==='iframe'?'integration':'auto'),'embed_height'=>$post['block_embed_height'][$index]??null,'_source'=>$post['block_source'][$index]??'url','submission_mode'=>$post['block_submission_mode'][$index]??'link','submission_required'=>(int)($post['block_submission_required'][$index]??1)]);
            $blocks[]=$block;
        }
        $page=array_replace($page??[],['title'=>(string)($post['title']??''),'summary'=>(string)($post['summary']??''),'status'=>$post['status']??'draft','estimated_minutes'=>(int)($post['estimated_minutes']??15),'revision'=>(int)($post['page_revision']??0)]);
        $selected=array_map('intval',(array)($post['tags']??[]));$pageObjectives=[];
        foreach((array)($post['page_objective_title']??[]) as $index=>$title)$pageObjectives[]=['title'=>$title,'description'=>$post['page_objective_description'][$index]??''];
    }else $retry=null;
    $blockOrderOriginal=$retry?($retry['post']['block_order_original']??''):implode(',',array_filter(array_column($blocks,'id'),static fn($blockId)=>(int)$blockId>0));
    $qcmExample=implode("\n",[':::qcm','# '.t('Question'),'$ '.t('Explication facultative de la réponse attendue.'),'[v] '.t('Réponse juste'),'[x] '.t('Réponse fausse'),'[-] '.t('Réponse neutre'),':::']);
    ?><nav class="editor-context-nav"><a class="back" href="<?=route('library')?>">← <?=e(t('Bibliothèque'))?></a><?php if($returnCourseId): ?><a class="back editor-pathway-return" href="<?=e(route('pathway',['course'=>$returnCourseId]))?>"><?=e(t('Parcours'))?> →</a><?php endif; ?><?php if($isOwner)render_library_share_button($page); ?></nav><form method="post" enctype="multipart/form-data" class="editor-form"><?=csrf_field()?><input type="hidden" name="action" value="save_page"><input type="hidden" name="block_order_original" value="<?=e($blockOrderOriginal)?>"><input type="hidden" name="block_order_changed" value="<?=!empty($retry['post']['block_order_changed'])?'1':'0'?>"><input type="hidden" name="page_id" value="<?=$id?>"><input type="hidden" name="page_revision" value="<?=(int)($page['revision']??0)?>"><?php if($retry): foreach((array)($retry['post']['deleted_block_id']??[]) as $index=>$deletedId): ?><input type="hidden" name="deleted_block_id[]" value="<?=(int)$deletedId?>"><input type="hidden" name="deleted_block_revision[]" value="<?=(int)($retry['post']['deleted_block_revision'][$index]??-1)?>"><?php endforeach;endif; ?><?php if($returnCourseId): ?><input type="hidden" name="return_course" value="<?=$returnCourseId?>"><?php endif; ?>
      <section class="editor-header" <?=$id?'data-edit-lock data-lock-type="page_metadata" data-lock-id="'.$id.'"':''?>><div><p class="eyebrow editor-kicker"><span class="editor-kicker-label"><?=e(t($id?'Modifier le contenu':'Nouveau contenu'))?><?php if($id&&!$isOwner): ?> · <?=e(t('Page partagée par :name',['name'=>$page['owner_name']]))?><?php endif; ?></span><span class="editor-kicker-indicators"><?php if($id): ?><span class="edit-lock-status" data-lock-status data-lock-status-primary></span><?php endif; ?><span class="editor-unsaved-indicator" data-unsaved-indicator role="status" aria-label="<?=e(t('Modifications non enregistrées'))?>" title="<?=e(t('Modifications non enregistrées'))?>"></span><?php if($openPageCommentCount): ?><a class="editor-comment-indicator" href="#collaboration-comments-page-<?=$id?>" data-no-edit-lock data-comment-jump aria-label="<?=e(t('Commentaires non traités : :count',['count'=>$openPageCommentCount]))?>" title="<?=e(t('Commentaires non traités : :count',['count'=>$openPageCommentCount]))?>"><i class="bi bi-bookmark-star" aria-hidden="true"></i></a><?php endif; ?><button type="button" class="editor-qcm-help" data-no-edit-lock data-bs-toggle="modal" data-bs-target="#qcm-authoring-modal" aria-label="<?=e(t('Créer un questionnaire ou une liste'))?>" title="<?=e(t('Créer un questionnaire ou une liste'))?>"><i class="bi bi-ui-checks-grid" aria-hidden="true"></i></button></span></p><input class="title-input" name="title" required placeholder="<?=e(t('Titre de la page'))?>" value="<?=e($page['title']??'')?>"><input class="summary-input" name="summary" placeholder="<?=e(t('Une phrase pour expliquer ce que l’apprenant va faire…'))?>" value="<?=e($page['summary']??'')?>"></div></section>
      <div class="editor-layout"><section><div id="blocks" class="blocks-editor"><?php foreach($blocks as $index=>$block)render_block_editor((int)$index,$block); ?></div><button type="button" class="button add-block" data-add-block>＋ <?=e(t('Ajouter un bloc'))?></button></section><div class="editor-side-column"><div class="editor-actions editor-save-dock" <?=$id?'data-edit-lock data-lock-type="page_metadata" data-lock-id="'.$id.'"':''?>><select name="status" aria-label="<?=e(t('Statut'))?>"><option value="draft" <?=($page['status']??'')==='draft'?'selected':''?>><?=e(t('Brouillon'))?></option><option value="ready" <?=($page['status']??'')==='ready'?'selected':''?>><?=e(t('Prêt à utiliser'))?></option></select><button type="submit" class="button primary" data-no-edit-lock><i class="bi bi-check2 me-1"></i><?=e(t('Enregistrer'))?></button><button type="submit" name="notify_students" value="1" class="editor-save-notify" data-no-edit-lock><?=e(t('Enregistrer et prévenir des modifications'))?></button></div><aside class="settings-card" <?=$id?'data-edit-lock data-lock-type="page_metadata" data-lock-id="'.$id.'"':''?>><div class="settings-card-heading"><h2><?=e(t('Réglages'))?></h2><div class="settings-lock-controls"><span class="edit-lock-status" data-lock-status></span><button type="button" class="release-edit-lock btn btn-sm btn-outline-secondary" data-release-edit-lock hidden><i class="bi bi-unlock"></i> <?=e(t('Libérer la zone'))?></button></div></div><label class="field"><span><?=e(t('Durée estimée'))?></span><div class="input-suffix"><input type="number" name="estimated_minutes" min="1" value="<?=e($page['estimated_minutes']??15)?>"><span>min</span></div></label><section class="page-objectives-editor"><h2><?=e(t('Objectifs visés par cette page'))?></h2><p class="muted-copy"><?=e(t('Repris dans chaque parcours qui utilise cette page.'))?></p><div data-page-objectives><?php foreach($pageObjectives as $objective)render_page_objective_editor($objective); ?></div><button type="button" class="button secondary objective-add" data-add-page-objective>＋ <?=e(t('Ajouter un objectif'))?></button></section><fieldset><legend><?=e(t('Catégories'))?></legend><?php foreach($tags as $tag): ?><label class="check"><input type="checkbox" name="tags[]" value="<?=$tag['id']?>" <?=in_array((int)$tag['id'],$selected,true)?'checked':''?>><span style="--tag:<?=e($tag['color'])?>"><?=e($tag['name'])?></span></label><?php endforeach; ?></fieldset><?php if($id): $uses=all('SELECT c.title,pi.position FROM pathway_items pi JOIN courses c ON c.id=pi.course_id WHERE pi.page_id=?',[$id]); ?><h2><?=e(t('Utilisation'))?></h2><?php if($uses): foreach($uses as $use): ?><p class="usage">↝ <?=e($use['title'])?> · <?=e(t('étape :number',['number'=>$use['position']]))?></p><?php endforeach; else: ?><p class="muted-copy"><?=e(t('Cette page est prête dans la bibliothèque, sans être visible dans un parcours.'))?></p><?php endif; endif; ?></aside><?php if($id){render_collaboration_comments('page',$id,true);echo questionnaire_results_link($id);} ?></div></div>
    </form><template id="block-template"><?php render_block_editor(999,['id'=>0,'type'=>'markdown','body'=>'','caption'=>'','revision'=>0]); ?></template><template id="page-objective-template"><?php render_page_objective_editor(['title'=>'','description'=>'']); ?></template><div class="modal fade" id="qcm-authoring-modal" tabindex="-1" aria-labelledby="qcm-authoring-title" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg"><div class="modal-content"><div class="modal-header"><h2 class="modal-title fs-4" id="qcm-authoring-title"><i class="bi bi-ui-checks-grid" aria-hidden="true"></i> <?=e(t('Créer un questionnaire ou une liste'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div><?php render_qcm_authoring_help($qcmExample,$id,$blocks); ?></div></div></div>
    <?php if($id): render_library_share_modal($page,(int)$returnCourseId,'page-edit'); render_embedded_comment_forms('page',$id); $usageCount=(int)(one('SELECT COUNT(*) AS n FROM pathway_items WHERE page_id=?',[$id])['n']??0); ?>
      <section class="danger-zone"><div><h2><?=e(t('Supprimer cette page'))?></h2><p><?=e(t(!$isOwner?'Seul le créateur de la page peut la supprimer définitivement.':($usageCount?'Retirez-la d’abord de ses parcours.':'Cette page n’est utilisée dans aucun parcours.')))?></p></div><?php if($isOwner&&!$usageCount): ?><form method="post" onsubmit="return confirm('<?=e(t('Supprimer définitivement cette page et tous ses blocs ?'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="delete_page"><input type="hidden" name="page_id" value="<?=$id?>"><button class="btn btn-danger"><?=e(t('Supprimer définitivement'))?></button></form><?php endif; ?></section>
    <?php endif;
}

function render_page_objective_editor(array $objective): void
{
    ?><div class="page-objective-editor"><label class="field"><span><?=e(t('Titre de l’objectif'))?></span><input name="page_objective_title[]" value="<?=e($objective['title']??'')?>" maxlength="160"></label><label class="field"><span><?=e(t('Description de l’objectif (facultative)'))?></span><textarea name="page_objective_description[]" rows="2" maxlength="1000"><?=e($objective['description']??'')?></textarea></label><button type="button" class="objective-remove" data-remove-page-objective>× <?=e(t('Retirer cet objectif'))?></button></div><?php
}

function render_block_editor(int $index,array $block): void
{
    render_content_block_editor($index,$block);
}

function view_page_edit_legacy(): void
{
    $id=(int)($_GET['id']??0); $page=$id?one('SELECT * FROM pages WHERE id=? AND owner_id=?',[$id,actor()['id']]):null;
    if($id && !$page){?><div class="empty"><?=e(t('Cette page n’existe pas ou ne vous appartient pas.'))?></div><?php return;}
    $blocks=$id?all('SELECT * FROM page_blocks WHERE page_id=? ORDER BY position',[$id]):[['type'=>'markdown','body'=>'# Votre titre\n\nCommencez à écrire ici…','caption'=>'']]; $tags=all('SELECT * FROM tags ORDER BY name'); $selected=$id?array_column(tags_for_page($id),'id'):[];
    ?><a class="back" href="<?=route('library')?>">← <?=e(t('Bibliothèque'))?></a><form method="post" enctype="multipart/form-data" class="editor-form"><?=csrf_field()?><input type="hidden" name="action" value="save_page"><input type="hidden" name="page_id" value="<?=$id?>"><section class="editor-header"><div><p class="eyebrow"><?=e(t($page?'Modifier le contenu':'Nouveau contenu'))?></p><input class="title-input" name="title" required placeholder="<?=e(t('Titre de la page'))?>" value="<?=e($page['title']??'')?>"><input class="summary-input" name="summary" placeholder="<?=e(t('Une phrase pour expliquer ce que l’apprenant va faire…'))?>" value="<?=e($page['summary']??'')?>"></div><div class="editor-actions"><select name="status"><option value="draft" <?=($page['status']??'')==='draft'?'selected':''?>><?=e(t('Brouillon'))?></option><option value="ready" <?=($page['status']??'')==='ready'?'selected':''?>><?=e(t('Prêt à utiliser'))?></option></select><button class="button primary"><?=e(t('Enregistrer'))?></button></div></section><div class="editor-layout"><section><div id="blocks" class="blocks-editor"><?php foreach($blocks as $i=>$b): render_block_editor((int)$i,$b); endforeach; ?></div><button type="button" class="button add-block" data-add-block>＋ <?=e(t('Ajouter un bloc'))?></button></section><aside class="settings-card"><h2><?=e(t('Réglages'))?></h2><label class="field"><span><?=e(t('Durée estimée'))?></span><div class="input-suffix"><input type="number" name="estimated_minutes" min="1" value="<?=e($page['estimated_minutes']??15)?>"><span>min</span></div></label><fieldset><legend><?=e(t('Catégories'))?></legend><?php foreach($tags as $tag): ?><label class="check"><input type="checkbox" name="tags[]" value="<?=$tag['id']?>" <?=in_array($tag['id'],$selected)?'checked':''?>><span style="--tag:<?=e($tag['color'])?>"><?=e($tag['name'])?></span></label><?php endforeach; ?></fieldset><?php if($page): $uses=all('SELECT c.title,pi.position FROM pathway_items pi JOIN courses c ON c.id=pi.course_id WHERE pi.page_id=?',[$id]); ?><h2><?=e(t('Utilisation'))?></h2><?php if($uses): foreach($uses as $u): ?><p class="usage">↝ <?=e($u['title'])?> · <?=e(t('étape :number',['number'=>$u['position']]))?></p><?php endforeach; else:?><p class="muted-copy"><?=e(t('Cette page est prête dans la bibliothèque, sans être visible dans un parcours.'))?></p><?php endif; endif; ?></aside></div></form>
    <template id="block-template"><?php render_block_editor(999,['type'=>'markdown','body'=>'','caption'=>'']); ?></template><?php if($page): $usageCount=(int)(one('SELECT COUNT(*) AS n FROM pathway_items WHERE page_id=?',[$id])['n']??0); ?>
    <section class="danger-zone"><div><h2><?=e(t('Supprimer cette page'))?></h2><p><?=e(t($usageCount?'Retirez-la d’abord de ses parcours.':'Cette page n’est utilisée dans aucun parcours.'))?></p></div><?php if(!$usageCount): ?><form method="post" onsubmit="return confirm('<?=e(t('Supprimer définitivement cette page et tous ses blocs ?'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="delete_page"><input type="hidden" name="page_id" value="<?=$id?>"><button class="btn btn-danger"><?=e(t('Supprimer définitivement'))?></button></form><?php endif; ?></section><?php endif;
}

function render_block_editor_legacy(int $i,array $b): void
{ ?><article class="block-editor"><header><span class="drag">⠿</span><select name="block_type[]" data-block-type><?php foreach(['markdown'=>'Markdown','image'=>'Image','file'=>'Fichier','iframe'=>'Iframe / vidéo','submission'=>'Travail à rendre'] as $v=>$label): ?><option value="<?=$v?>" <?=$b['type']===$v?'selected':''?>><?=e(t($label))?></option><?php endforeach; ?></select><button type="button" data-remove-block aria-label="<?=e(t('Supprimer'))?>">×</button></header><div class="block-fields"><textarea name="block_body[]" rows="8" placeholder="<?=e(t('Markdown, URL, code iframe ou chemin du fichier…'))?>"><?=e($b['body'])?></textarea><label class="file-upload"><?=e(t('Importer une image ou un fichier'))?><input type="file" name="block_file[]"></label><input name="block_caption[]" placeholder="<?=e(t('Légende ou libellé (facultatif)'))?>" value="<?=e($b['caption'])?>"></div></article><?php }

function view_pathway_legacy(): void
{
    [$courses,$course]=teacher_context(); if(!$course)return; $items=all('SELECT pi.*,p.title,p.status,p.estimated_minutes FROM pathway_items pi JOIN pages p ON p.id=pi.page_id WHERE pi.course_id=? ORDER BY pi.position',[$course['id']]); $pages=all('SELECT * FROM pages WHERE status=? ORDER BY title',['ready']); $objectives=all('SELECT * FROM course_objectives WHERE course_id=? ORDER BY position',[$course['id']]); $skills=all('SELECT * FROM course_skills WHERE course_id=? ORDER BY position',[$course['id']]); $rewards=all('SELECT * FROM reward_types WHERE course_id=? ORDER BY name',[$course['id']]);
    ?><section class="teacher-heading"><div><p class="eyebrow">Conception pédagogique</p><h1>Cours, parcours & référentiel</h1><p>Seul l’enseignant voit et modifie cette organisation.</p></div></section><div class="course-tabs compact"><?php foreach($courses as $c): ?><a class="<?=$c['id']===$course['id']?'active':''?>" href="<?=route('pathway',['course'=>$c['id']])?>"><i style="--course:<?=e($c['accent'])?>"></i><?=e($c['title'])?></a><?php endforeach; ?></div><div class="pathway-layout"><section><div class="pathway-list"><?php foreach($items as $item): $edit=(int)($_GET['edit']??0)===$item['id']; ?><article class="pathway-row"><span class="position"><?=$item['position']?></span><div><b><?=e($item['title'])?></b><small><?=date_fr($item['deadline'])?> · <?=$item['estimated_minutes']?> min<?= $item['is_evaluation']?' · Évaluation':''?></small><div class="chips"><?php foreach(all('SELECT s.code FROM course_skills s JOIN item_skills l ON l.skill_id=s.id WHERE l.pathway_item_id=?',[$item['id']]) as $s): ?><span class="skill"><?=e($s['code'])?></span><?php endforeach; ?></div></div><div class="row-actions"><form method="post"><input type="hidden" name="action" value="move_item"><input type="hidden" name="item_id" value="<?=$item['id']?>"><button name="direction" value="up" aria-label="Monter">↑</button><button name="direction" value="down" aria-label="Descendre">↓</button></form><a href="<?=route('pathway',['course'=>$course['id'],'edit'=>$item['id']])?>">Régler</a></div></article><?php if($edit): $oi=array_column(all('SELECT objective_id FROM item_objectives WHERE pathway_item_id=?',[$item['id']]),'objective_id');$si=array_column(all('SELECT skill_id FROM item_skills WHERE pathway_item_id=?',[$item['id']]),'skill_id'); ?><form method="post" class="item-settings"><input type="hidden" name="action" value="update_pathway_item"><input type="hidden" name="item_id" value="<?=$item['id']?>"><label class="field"><span>Échéance</span><input type="date" name="deadline" value="<?=e($item['deadline'])?>"></label><label class="check plain"><input type="checkbox" name="is_evaluation" <?=$item['is_evaluation']?'checked':''?>> Évaluation</label><label class="field"><span>Consigne propre à ce cours</span><textarea name="instructions" rows="2"><?=e($item['instructions'])?></textarea></label><fieldset><legend>Objectifs travaillés</legend><?php foreach($objectives as $o): ?><label class="check plain"><input type="checkbox" name="objectives[]" value="<?=$o['id']?>" <?=in_array($o['id'],$oi)?'checked':''?>> <?=e($o['title'])?></label><?php endforeach; ?></fieldset><fieldset><legend>Compétences mobilisées</legend><?php foreach($skills as $s): ?><label class="check plain"><input type="checkbox" name="skills[]" value="<?=$s['id']?>" <?=in_array($s['id'],$si)?'checked':''?>> <?=e($s['code'].' · '.$s['title'])?></label><?php endforeach; ?></fieldset><button class="button primary">Mettre à jour l’étape</button></form><?php endif; endforeach; ?></div><details class="add-panel"><summary>＋ Ajouter une page au parcours</summary><form method="post"><input type="hidden" name="action" value="add_pathway_item"><input type="hidden" name="course_id" value="<?=$course['id']?>"><label class="field"><span>Page</span><select name="page_id"><?php foreach($pages as $p): ?><option value="<?=$p['id']?>"><?=e($p['title'])?></option><?php endforeach; ?></select></label><label class="field"><span>Échéance</span><input type="date" name="deadline"></label><label class="check plain"><input type="checkbox" name="is_evaluation"> Évaluation</label><button class="button primary">Ajouter à la fin</button></form></details></section><aside class="framework-panel"><h2>Objectifs du cours</h2><?php foreach($objectives as $o): ?><div class="framework-item"><span>◎</span><div><b><?=e($o['title'])?></b><small><?=e($o['description'])?></small></div></div><?php endforeach; ?><details><summary>＋ Ajouter un objectif</summary><form method="post"><input type="hidden" name="action" value="add_framework"><input type="hidden" name="kind" value="objective"><input type="hidden" name="course_id" value="<?=$course['id']?>"><input name="title" required placeholder="Titre"><textarea name="description" placeholder="Description"></textarea><button class="button secondary">Ajouter</button></form></details><h2>Compétences</h2><?php foreach($skills as $s): ?><div class="framework-item"><span><?=e($s['code'])?></span><div><b><?=e($s['title'])?></b><small><?=e($s['description'])?></small></div></div><?php endforeach; ?><details><summary>＋ Ajouter une compétence</summary><form method="post"><input type="hidden" name="action" value="add_framework"><input type="hidden" name="kind" value="skill"><input type="hidden" name="course_id" value="<?=$course['id']?>"><input name="code" required placeholder="Code court"><input name="title" required placeholder="Titre"><textarea name="description" placeholder="Description"></textarea><button class="button secondary">Ajouter</button></form></details><h2>Types d’encouragements</h2><div class="reward-config"><?php foreach($rewards as $r): ?><span><?=e($r['icon'])?> <?=e($r['name'])?> <b><?=format_signed_points((int)$r['default_points'])?></b></span><?php endforeach; ?></div><details><summary>＋ Nouvel encouragement</summary><form method="post"><input type="hidden" name="action" value="add_reward_type"><input type="hidden" name="course_id" value="<?=$course['id']?>"><div class="inline-fields"><input name="icon" value="✨" aria-label="Icône"><input name="name" required placeholder="Nom"></div><input type="number" name="default_points" min="-100" max="100" value="1"><button class="button secondary">Ajouter</button></form></details></aside></div><?php
}

function render_course_copy_form(array $course): void
{
    ?><details class="course-copy"><summary><?=e(t('Dupliquer ce parcours'))?></summary><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="copy_course"><input type="hidden" name="course_id" value="<?=$course['id']?>"><label class="field"><span><?=e(t('Titre de la copie'))?></span><input name="title" required value="<?=e($course['title'].' · '.t('copie'))?>"></label><label class="check plain"><input type="checkbox" name="reset_deadlines" checked> <?=e(t('Remettre toutes les échéances à zéro'))?></label><p class="muted-copy"><?=e(t('Les pages et leurs objectifs sont réutilisés ; les compétences, encouragements et réglages sont copiés. Les apprenants et leurs progressions ne le sont jamais.'))?></p><button class="button primary"><?=e(t('Créer la copie'))?></button></form></details><?php
}

function view_pdf_preview(): void
{
    $teacherId=(int)actor()['id'];$type=($_GET['type']??'course')==='item'?'item':'course';$id=(int)($_GET['id']??0);
    if($type==='item')$context=one('SELECT pi.course_id,p.title FROM pathway_items pi JOIN pages p ON p.id=pi.page_id WHERE pi.id=?',[$id]);
    else $context=one('SELECT id AS course_id,title FROM courses WHERE id=?',[$id]);
    if(!$context||!teacher_can_access_course(db(),(int)$context['course_id'],$teacherId)){?><div class="empty"><?=e(t('Document introuvable.'))?></div><?php return;}
    $documentUrl=route('pdf-document',['type'=>$type,'id'=>$id]);
    ?><section class="pdf-preview-toolbar"><a class="button secondary" href="<?=route('pathway',['course'=>$context['course_id']])?>"><i class="bi bi-x-lg"></i><span><?=e(t('Fermer'))?></span></a><div><p class="eyebrow"><?=e(t('Aperçu avant impression'))?></p><h1><?=e($context['title'])?></h1></div><div class="pdf-preview-actions"><button class="button secondary" type="button" data-print-pdf><i class="bi bi-printer"></i><span><?=e(t('Imprimer depuis le navigateur'))?></span></button><a class="button primary" href="<?=route('pdf-download',['type'=>$type,'id'=>$id])?>"><i class="bi bi-download"></i><span><?=e(t('Télécharger le PDF'))?></span></a></div></section><iframe class="pdf-preview-frame" data-pdf-frame src="<?=e($documentUrl)?>" title="<?=e(t('Aperçu du document'))?>"></iframe><?php
}

function render_pathway_action_modals(?array $course,bool $isOwner,array $members=[],array $candidates=[]): void
{
    ?>
    <div class="modal fade" id="pathway-create-modal" tabindex="-1" aria-labelledby="pathway-create-title" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5" id="pathway-create-title"><i class="bi bi-plus-circle me-2"></i><?=e(t('Nouveau parcours'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div>
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="create_pathway"><div class="modal-body pathway-create-form">
          <label class="field"><span><?=e(t('Nom du parcours'))?></span><input name="title" required maxlength="160" autofocus></label>
          <label class="field"><span><?=e(t('Code du parcours'))?></span><input class="text-uppercase" name="code" required minlength="3" maxlength="40" pattern="[A-Za-z0-9][A-Za-z0-9._-]{2,39}" autocapitalize="characters" autocomplete="off" placeholder="MON-PARCOURS"><small><?=e(t('3 à 40 caractères : lettres sans accent, chiffres, point, tiret ou soulignement.'))?></small></label>
          <label class="field"><span><?=e(t('Description'))?></span><textarea name="description" rows="3" maxlength="2000"></textarea></label>
        </div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal"><?=e(t('Fermer'))?></button><button class="button primary"><?=e(t('Créer le parcours'))?></button></div></form>
      </div></div>
    </div>

    <div class="modal fade" id="pathway-import-modal" tabindex="-1" aria-labelledby="pathway-import-title" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5" id="pathway-import-title"><i class="bi bi-box-arrow-in-down me-2"></i><?=e(t('Importer un parcours'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div>
        <form method="post" enctype="multipart/form-data"><?=csrf_field()?><input type="hidden" name="action" value="import_course"><div class="modal-body pathway-create-form">
          <label class="field"><span><?=e(t('Fichier JSON'))?></span><input type="file" name="import_file" accept="application/json,.json" required></label>
          <label class="field"><span><?=e(t('Mode'))?></span><select name="mode"><option value="copy"><?=e(t('Créer une copie modifiable'))?></option><option value="overwrite"><?=e(t('Écraser le parcours portant la même référence'))?></option></select></label>
          <label class="check plain"><input type="checkbox" name="reset_deadlines"> <?=e(t('Remettre toutes les échéances à zéro'))?></label>
          <p class="muted-copy mb-0"><?=e(t('L’import s’arrête sans aucune modification si une page référencée manque.'))?></p>
        </div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal"><?=e(t('Fermer'))?></button><button class="button primary"><?=e(t('Importer le parcours'))?></button></div></form>
      </div></div>
    </div>

    <div class="modal fade" id="pathway-transfer-modal" tabindex="-1" aria-labelledby="pathway-transfer-title" aria-hidden="true">
      <div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5" id="pathway-transfer-title"><i class="bi bi-arrow-down-up me-2"></i><?=e(t('Importer ou exporter un parcours'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div>
        <div class="modal-body"><div class="transfer-grid pathway-transfer-grid <?=$course?'':'single'?>">
          <?php if($course): ?>
          <div class="transfer-stack">
            <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="export_course"><input type="hidden" name="course_id" value="<?=$course['id']?>"><h3><?=e(t('Exporter'))?> <?=e($course['title'])?></h3><label class="check plain"><input type="checkbox" name="include_options" checked> <?=e(t('Inclure compétences et encouragements'))?></label><p class="muted-copy"><?=e(t('Les pages ne sont jamais incluses ; seules leurs références sont exportées.'))?></p><button class="button secondary"><i class="bi bi-download"></i> <?=e(t('Exporter le JSON'))?></button></form>
          </div>
          <?php endif; ?>
          <form method="post" enctype="multipart/form-data"><?=csrf_field()?><input type="hidden" name="action" value="import_course"><h3><?=e(t('Importer un parcours'))?></h3><label class="field"><span><?=e(t('Fichier JSON'))?></span><input type="file" name="import_file" accept="application/json,.json" required></label><label class="field"><span><?=e(t('Mode'))?></span><select name="mode"><option value="copy"><?=e(t('Créer une copie modifiable'))?></option><option value="overwrite"><?=e(t('Écraser le parcours portant la même référence'))?></option></select></label><label class="check plain"><input type="checkbox" name="reset_deadlines"> <?=e(t('Remettre toutes les échéances à zéro'))?></label><p class="muted-copy"><?=e(t('L’import s’arrête sans aucune modification si une page référencée manque.'))?></p><button class="button primary"><?=e(t('Importer le parcours'))?></button></form>
        </div></div>
      </div></div>
    </div>

    <?php if($course&&$isOwner): ?>
    <div class="modal fade" id="pathway-archive-modal" tabindex="-1" aria-labelledby="pathway-archive-title" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5" id="pathway-archive-title"><?=e(t('Archiver'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div>
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="manage_course"><input type="hidden" name="operation" value="archive"><input type="hidden" name="course_id" value="<?=$course['id']?>"><div class="modal-body"><p class="mb-2"><strong><?=e($course['title'])?></strong></p><p class="mb-0"><?=e(t('Archiver ce parcours et le masquer aux apprenants ?'))?></p><p class="muted-copy mt-2 mb-0"><?=e(t('Une archive conserve les apprenants, progressions et réglages, mais masque le parcours aux apprenants.'))?></p></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal"><?=e(t('Fermer'))?></button><button class="btn btn-outline-secondary"><?=e(t('Archiver'))?></button></div></form>
      </div></div>
    </div>

    <div class="modal fade" id="pathway-identity-modal" tabindex="-1" aria-labelledby="pathway-identity-title" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><div><h2 class="modal-title fs-5" id="pathway-identity-title"><i class="bi bi-pencil-square me-2"></i><?=e(t('Paramètres du parcours'))?></h2><p class="text-secondary small font-monospace mt-1 mb-0"><?=e($course['reference'])?></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div>
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="update_course_identity"><input type="hidden" name="course_id" value="<?=$course['id']?>"><div class="modal-body pathway-identity-form"><?php render_course_icon_field($course); ?><label class="field"><span><?=e(t('Nom du parcours'))?></span><input name="title" required maxlength="160" value="<?=e($course['title'])?>"></label><label class="field"><span><?=e(t('Code du parcours'))?></span><input class="text-uppercase" name="code" required minlength="3" maxlength="40" pattern="[A-Za-z0-9][A-Za-z0-9._-]{2,39}" autocapitalize="characters" autocomplete="off" value="<?=e($course['code'])?>"><small><?=e(t('3 à 40 caractères : lettres sans accent, chiffres, point, tiret ou soulignement.'))?></small></label><label class="field"><span><?=e(t('Description'))?></span><textarea name="description" rows="3" maxlength="2000"><?=e($course['description'])?></textarea></label><label class="check plain"><input type="checkbox" name="messaging_enabled" value="1" <?=!empty($course['messaging_enabled'])?'checked':''?>> <?=e(t('Autoriser les discussions dans ce parcours'))?></label><p class="muted-copy"><?=e(t('Échanges entre apprenants et enseignants, ainsi qu’entre enseignants du parcours.'))?></p></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal"><?=e(t('Fermer'))?></button><button class="button primary"><?=e(t('Enregistrer les modifications'))?></button></div></form>
      </div></div>
    </div>
    <?php endif; ?>

    <?php if($course): ?><div class="modal fade" id="pathway-copy-modal" tabindex="-1" aria-labelledby="pathway-copy-title" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title fs-5" id="pathway-copy-title"><i class="bi bi-copy me-2"></i><?=e(t('Dupliquer ce parcours'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div>
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="copy_course"><input type="hidden" name="course_id" value="<?=$course['id']?>"><div class="modal-body pathway-copy-form"><label class="field"><span><?=e(t('Titre de la copie'))?></span><input name="title" required value="<?=e($course['title'].' · '.t('copie'))?>"></label><label class="check plain"><input type="checkbox" name="reset_deadlines" checked> <?=e(t('Remettre toutes les échéances à zéro'))?></label><p class="muted-copy mb-0"><?=e(t('Les pages et leurs objectifs sont réutilisés ; les compétences, encouragements et réglages sont copiés. Les apprenants et leurs progressions ne le sont jamais.'))?></p></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal"><?=e(t('Fermer'))?></button><button class="button primary"><?=e(t('Créer la copie'))?></button></div></form>
      </div></div>
    </div><?php endif; ?>

    <?php if($course): ?><div class="modal fade" id="pathway-team-modal" tabindex="-1" aria-labelledby="pathway-team-title" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
      <div class="modal-header"><h2 class="modal-title fs-5" id="pathway-team-title"><i class="bi bi-person-video3 me-2"></i><?=e(t('Équipe enseignante'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div>
      <div class="modal-body pathway-team-body"><div class="collaborator-list"><?php foreach($members as $member): ?><span><i class="avatar mini" style="--avatar:<?=e($member['color'])?>"><?=e($member['initials'])?></i><?=e($member['name'])?><?php if($member['is_owner']): ?><small><?=e(t('Créateur'))?></small><?php elseif($isOwner): ?><form method="post" onsubmit="return confirm('<?=e(t('Retirer cet enseignant du parcours ?'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="remove_course_teacher"><input type="hidden" name="course_id" value="<?=$course['id']?>"><input type="hidden" name="teacher_id" value="<?=$member['id']?>"><button aria-label="<?=e(t('Retirer'))?>">×</button></form><?php endif; ?></span><?php endforeach; ?></div><?php if($isOwner): ?><?php if($candidates): ?><form method="post" class="add-collaborator"><?=csrf_field()?><input type="hidden" name="action" value="add_course_teacher"><input type="hidden" name="course_id" value="<?=$course['id']?>"><label class="field"><span><?=e(t('Ajouter un enseignant'))?></span><select name="teacher_id" required><?php foreach($candidates as $candidate): ?><option value="<?=$candidate['id']?>"><?=e($candidate['name'].' · '.$candidate['email'])?></option><?php endforeach; ?></select></label><button class="button secondary">＋ <?=e(t('Ajouter'))?></button></form><?php else: ?><p class="muted-copy mb-0"><?=e(t('Aucun autre compte enseignant actif n’est disponible.'))?></p><?php endif; ?><?php endif; ?></div>
    </div></div></div><?php endif; ?>
    <?php
}

function render_archived_courses(array $courses): void
{
    if(!$courses)return;
    ?><section class="archived-courses"><div class="section-title"><div><h2><?=e(t('Parcours archivés'))?></h2><p><?=e(t('Ils sont masqués aux apprenants, mais toutes leurs données sont conservées.'))?></p></div></div><?php foreach($courses as $course): ?><article><div><b><?=e($course['title'])?></b><small><?=e($course['code'])?></small></div><div class="management-actions"><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="manage_course"><input type="hidden" name="operation" value="reactivate"><input type="hidden" name="course_id" value="<?=$course['id']?>"><button class="btn btn-sm btn-outline-primary"><?=e(t('Réactiver'))?></button></form><form method="post" onsubmit="return confirm('<?=e(t('Supprimer définitivement ce parcours archivé et toutes ses données ? Les pages resteront dans la bibliothèque.'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="manage_course"><input type="hidden" name="operation" value="delete"><input type="hidden" name="course_id" value="<?=$course['id']?>"><button class="btn btn-sm btn-outline-danger"><?=e(t('Supprimer définitivement'))?></button></form></div><?php render_course_copy_form($course); ?></article><?php endforeach; ?></section><?php
}

function render_framework_edit_modals(array $skills, array $rewards): void
{
    foreach($skills as $skill): ?><div class="modal fade" id="skill-edit-modal-<?=$skill['id']?>" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="update_skill"><input type="hidden" name="skill_id" value="<?=$skill['id']?>"><div class="modal-header"><h2 class="modal-title fs-5"><?=e(t('Modifier la compétence'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div><div class="modal-body"><label class="field"><span><?=e(t('Code'))?></span><input name="code" required maxlength="50" value="<?=e($skill['code'])?>"></label><label class="field"><span><?=e(t('Titre'))?></span><input name="title" required maxlength="200" value="<?=e($skill['title'])?>"></label><label class="field"><span><?=e(t('Description'))?></span><textarea name="description" rows="4" maxlength="2000"><?=e($skill['description'])?></textarea></label></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal"><?=e(t('Annuler'))?></button><button class="btn btn-primary"><?=e(t('Enregistrer les modifications'))?></button></div></form></div></div></div><?php endforeach;
    foreach($rewards as $reward): ?><div class="modal fade" id="reward-edit-modal-<?=$reward['id']?>" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="update_reward_type"><input type="hidden" name="reward_type_id" value="<?=$reward['id']?>"><div class="modal-header"><h2 class="modal-title fs-5"><?=e(t('Modifier l’encouragement'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div><div class="modal-body"><label class="field"><span><?=e(t('Nom'))?></span><input name="name" required maxlength="160" value="<?=e($reward['name'])?>"></label><label class="field"><span><?=e(t('Icône'))?></span><input name="icon" maxlength="20" value="<?=e($reward['icon'])?>"></label><label class="field"><span><?=e(t('Points'))?></span><input type="number" name="default_points" min="-100" max="100" required value="<?=(int)$reward['default_points']?>"></label></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal"><?=e(t('Annuler'))?></button><button class="btn btn-primary"><?=e(t('Enregistrer les modifications'))?></button></div></form></div></div></div><?php endforeach;
}

/** Translate before sorting; explicitly related actions stay immediately after their parent. */
function render_pathway_menu_items(array $actions): void
{
    foreach($actions as &$action)$action['label']=t($action['label']);unset($action);
    $collator=class_exists('Collator')?new Collator(locale_code()):null;
    if($collator)$collator->setStrength(Collator::PRIMARY);
    usort($actions,static fn(array $a,array $b):int=>(
        $collator?$collator->compare($a['label'],$b['label']):strcmp(pathway_alphabetical_key($a['label']),pathway_alphabetical_key($b['label']))
    )?:strcmp($a['label'],$b['label']));
    foreach($actions as $action)if(isset($action['after'])){
        $actions=array_values(array_filter($actions,static fn(array $candidate):bool=>$candidate!==$action));
        foreach($actions as $index=>$candidate)if(($candidate['modal']??null)===$action['after']){array_splice($actions,$index+1,0,[$action]);break;}
    }
    foreach($actions as $action): ?><li><?php if(isset($action['href'])): ?><a class="dropdown-item" href="<?=e($action['href'])?>"><?php else: ?><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="<?=e($action['modal'])?>"><?php endif; ?><i class="bi <?=e($action['icon'])?>" aria-hidden="true"></i><span><?=e($action['label'])?></span><?php if(isset($action['href'])): ?></a><?php else: ?></button><?php endif; ?></li><?php endforeach;
}

function view_pathway(array $courses,?array $course): void
{
    $teacherId=(int)actor()['id'];
    $archived=all('SELECT * FROM courses WHERE teacher_id=? AND archived=1 ORDER BY title',[$teacherId]);
    ?><section class="teacher-heading"><div><p class="eyebrow"><?=e(t('Conception pédagogique'))?></p><h1><?=e(t('Cours, parcours & référentiel'))?></h1><p><?=e(t('Organisez les étapes, archivez un ancien parcours ou repartez d’une copie.'))?></p></div><div class="dropdown pathway-actions-menu" data-page-actions><button class="btn btn-light pathway-actions-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?=e(t('Actions des parcours'))?>" title="<?=e(t('Actions des parcours'))?>"><i class="bi bi-three-dots-vertical"></i></button><ul class="dropdown-menu dropdown-menu-end"><?php render_pathway_menu_items(array_merge($course?[
        ['label'=>'Ajouter une page','icon'=>'bi-file-earmark-plus','href'=>'#pathway-add-page'],
        ['label'=>'Ajouter un regroupement','icon'=>'bi-folder-plus','href'=>'#pathway-add-group'],
    ]:[],[
        ['label'=>'Nouveau parcours','icon'=>'bi-plus-circle','modal'=>'#pathway-create-modal'],
        ['label'=>'Importer un parcours','icon'=>'bi-box-arrow-in-down','modal'=>'#pathway-import-modal'],
    ])); ?></ul></div></section><?php
    if(!$course){?><section class="course-management"><div class="course-management-copy"><p class="eyebrow"><?=e(t('Gestion du parcours'))?></p><div class="course-management-title"><h2><?=e(t('Aucun parcours actif.'))?></h2></div><p><?=e(t('Vous pouvez réactiver ou copier un parcours archivé ci-dessous.'))?></p></div></section><?php render_pathway_action_modals(null,false);render_archived_courses($archived); return;}

    $isOwner=(int)$course['teacher_id']===$teacherId;$members=course_teachers(db(),(int)$course['id']);
    $candidates=$isOwner?all("SELECT id,name,email FROM users WHERE role='teacher' AND account_status='active' AND id<>? AND id NOT IN (SELECT teacher_id FROM course_teachers WHERE course_id=?) ORDER BY name",[$teacherId,$course['id']]):[];
    $courseStudents=all("SELECT u.id,u.name,u.initials FROM enrollments e JOIN users u ON u.id=e.student_id WHERE e.course_id=? AND e.status='active' AND u.account_status='active' ORDER BY u.name",[$course['id']]);
    $items=number_pathway_items_for_display(all('SELECT pi.*,p.title,p.status,p.estimated_minutes,p.owner_id FROM pathway_items pi JOIN pages p ON p.id=pi.page_id WHERE pi.course_id=? ORDER BY pi.position',[$course['id']]));
    $items=teacher_filter_pathway_items(db(),$items,$teacherId);
    $todoPages=todo_page_definitions(db(),array_column($items,'page_id'));
    $pageSharing=library_page_sharing(db(),array_column($items,'page_id'),$teacherId);
    $formPages=questionnaire_page_ids(db(),array_column($items,'page_id'));
    $groups=pathway_groups(db(),(int)$course['id']);$structureToken=pathway_structure_token(db(),(int)$course['id']);
    $visibleItemCount=count(array_filter($items,static fn(array $item):bool=>$item['display_position']!==null));
    $tagsByItem=[];foreach(all('SELECT pi.id AS item_id,t.name,t.color FROM pathway_items pi JOIN page_tags pt ON pt.page_id=pi.page_id JOIN tags t ON t.id=pt.tag_id WHERE pi.course_id=? ORDER BY t.name',[$course['id']]) as $tag)$tagsByItem[(int)$tag['item_id']][]=$tag;
    $pages=all("SELECT p.* FROM pages p WHERE p.status='ready' AND (p.owner_id=? OR EXISTS(SELECT 1 FROM page_collaborators pc WHERE pc.page_id=p.id AND pc.teacher_id=?) OR EXISTS(SELECT 1 FROM pathway_items x JOIN courses c ON c.id=x.course_id WHERE x.page_id=p.id AND (c.teacher_id=? OR EXISTS(SELECT 1 FROM course_teachers ct WHERE ct.course_id=c.id AND ct.teacher_id=?)))) ORDER BY p.title",[$teacherId,$teacherId,$teacherId,$teacherId]);
    $objectives=pathway_objectives(db(),(int)$course['id']);
    $skills=all('SELECT * FROM course_skills WHERE course_id=? ORDER BY position',[$course['id']]);
    $sidebarSkills=pathway_sidebar_skills(db(),(int)$course['id']);
    $rewards=all('SELECT * FROM reward_types WHERE course_id=? AND active=1 ORDER BY name',[$course['id']]);
    $announcements=all('SELECT a.*,u.name AS author_name FROM course_announcements a LEFT JOIN users u ON u.id=a.created_by WHERE a.course_id=? AND a.archived=0 ORDER BY a.created_at DESC,a.id DESC',[$course['id']]);
    $courseActions=[
        ['label'=>'Publier une annonce','icon'=>'bi-bell','modal'=>'#pathway-announcement-modal'],
        ['label'=>'Vue synthétique du parcours','icon'=>'bi-table','modal'=>'#pathway-summary-modal'],
        ['label'=>'Importer ou exporter un parcours','icon'=>'bi-arrow-down-up','modal'=>'#pathway-transfer-modal'],
        ['label'=>'Dupliquer ce parcours','icon'=>'bi-copy','modal'=>'#pathway-copy-modal'],
        ['label'=>'Gérer l’équipe enseignante','icon'=>'bi-person-video3','modal'=>'#pathway-team-modal'],
        ['label'=>'Inscrire des apprenants','icon'=>'bi-person-plus','modal'=>'#pathway-enrollment-modal','after'=>'#pathway-team-modal'],
    ];
    if($isOwner){
        $courseActions[]=['label'=>'Archiver','icon'=>'bi-archive','modal'=>'#pathway-archive-modal'];
        $courseActions[]=['label'=>'Paramètres du parcours','icon'=>'bi-pencil-square','modal'=>'#pathway-identity-modal'];
    }
    ?>
    <section class="course-management"><div class="course-management-copy"><p class="eyebrow"><?=e(t('Gestion du parcours'))?></p><div class="course-management-title"><h2><?php render_course_icon($course); ?> <?=e($course['title'])?></h2><div class="dropdown pathway-actions-menu"><button class="btn btn-light pathway-actions-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?=e(t('Actions du parcours'))?>" title="<?=e(t('Actions du parcours'))?>"><i class="bi bi-three-dots-vertical"></i></button><ul class="dropdown-menu dropdown-menu-end"><?php render_pathway_menu_items($courseActions); ?></ul></div></div><?php if(!$isOwner): ?><p><?=e(t('Vous collaborez à ce parcours et à toutes les pages qui lui sont rattachées.'))?></p><?php endif; ?></div></section>
    <div class="modal fade" id="pathway-announcement-modal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="create_announcement"><input type="hidden" name="course_id" value="<?=$course['id']?>"><div class="modal-header"><h2 class="modal-title fs-4"><i class="bi bi-bell"></i> <?=e(t('Publier une annonce'))?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div><div class="modal-body"><label class="field"><span><?=e(t('Titre'))?></span><input name="title" required maxlength="160"></label><label class="field"><span><?=e(t('Message'))?></span><textarea name="body" rows="7" required maxlength="5000" placeholder="<?=e(t('Vous pouvez utiliser la mise en forme Markdown.'))?>"></textarea></label></div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?=e(t('Annuler'))?></button><button class="btn btn-primary"><?=e(t('Publier'))?></button></div></form></div></div></div>
    <div class="modal fade" id="pathway-summary-modal" tabindex="-1" aria-labelledby="pathway-summary-title" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h2 class="modal-title fs-4" id="pathway-summary-title"><?=e(t('Vue synthétique du parcours'))?></h2><button class="btn-close" data-bs-dismiss="modal" aria-label="<?=e(t('Fermer'))?>"></button></div><div class="modal-body"><p><?=e(t('Choisir le format d’export'))?></p><div class="d-flex gap-3 flex-wrap"><a class="button primary" href="<?=e(route('pdf-download',['type'=>'course','id'=>$course['id']]))?>"><i class="bi bi-file-earmark-pdf me-2" aria-hidden="true"></i> PDF</a><a class="button secondary" href="<?=e(route('course-document',['id'=>$course['id']]))?>"><i class="bi bi-file-earmark-word me-2" aria-hidden="true"></i> DOCX</a></div></div></div></div></div>
    <?php render_pathway_action_modals($course,$isOwner,$members,$candidates); render_pathway_enrollment_modal($course); ?>
    <div class="pathway-layout"><section><div class="pathway-list" data-pathway-sortable><?php foreach(pathway_group_sections($items,$groups,true) as $section): if($section['group'])render_pathway_group_start($section['group'],$section['items'],true,$structureToken); foreach($section['items'] as $item): $edit=(int)($_GET['edit']??0)===$item['id']; ?>
      <article id="pathway-item-<?=$item['id']?>" class="pathway-row access-<?=e($item['access_mode'])?> <?=$pageSharing[(int)$item['page_id']]['sharing_stopped']?'pathway-share-revoked':''?>" data-pathway-row data-item-id="<?=$item['id']?>" data-group-id="<?=(int)($item['group_id']??0)?>" data-position="<?=$item['position']?>" data-display-position="<?=e($item['display_position']??'')?>">
        <form method="post" class="pathway-position-form" data-pathway-position-form><?=csrf_field()?><input type="hidden" name="action" value="reorder_pathway_item"><input type="hidden" name="item_id" value="<?=$item['id']?>"><input type="hidden" name="position" value="<?=$item['position']?>" data-pathway-order-target><input type="hidden" name="group_id" value="" data-pathway-group-input><input type="hidden" name="structure_token" value="<?=e($structureToken)?>"><?php if($item['display_position']===null): ?><button class="position pathway-position-input pathway-hidden-position" data-pathway-drag-handle type="button" aria-label="<?=e(t('Position de l’étape :title',['title'=>$item['title']]))?>" title="<?=e(t('Glisser pour déplacer'))?>">–</button><?php else: ?><input class="position pathway-position-input" data-pathway-drag-handle data-pathway-display-input type="number" inputmode="numeric" min="1" max="<?=$visibleItemCount?>" required value="<?=$item['display_position']?>" aria-label="<?=e(t('Position de l’étape :title',['title'=>$item['title']]))?>" title="<?=e(t('Glisser pour déplacer ou saisir un numéro'))?>"><?php endif; ?></form>
        <div><div class="pathway-title"><b><?=e($item['title'])?></b><?php if((int)($course['featured_item_id']??0)===(int)$item['id']): ?><span class="featured-label"><i class="bi bi-pin-angle-fill" aria-hidden="true"></i> <?=e(t('À la une'))?></span><?php endif; ?><?php foreach($tagsByItem[(int)$item['id']]??[] as $tag): ?><span class="pathway-category" style="--tag:<?=e($tag['color'])?>"><?=e($tag['name'])?></span><?php endforeach; ?><?php if($item['access_mode']==='restricted'): ?><span class="pathway-access"><?=e(t('Accès restreint'))?></span><?php elseif($item['access_mode']==='none'): ?><span class="pathway-access"><?=e(t($item['framework_tracking_enabled']?'Aucun apprenant, objectifs et compétences conservés':'Aucun apprenant, objectifs et compétences non suivis'))?></span><?php endif; ?></div><small><?php if($item['deadline']): ?><?=date_fr($item['deadline'])?> · <?php endif; ?><?=$item['estimated_minutes']?> min<?= $item['is_evaluation']?' · '.e(t('Évaluation')).' · ×'.e(number_format((float)$item['evaluation_weight'],1,',','')):''?><?= !empty($item['is_controlled_exercise'])?' · '.e(t('Exercice contrôlé')):''?><?= $item['self_evaluation_enabled']?' · '.e(self_evaluation_title($item)):''?><?= !empty($item['event_data'])?' · '.e(t('Événement')):''?><?php render_pathway_sharing($pageSharing[(int)$item['page_id']]); ?></small><div class="chips"><?php foreach(all('SELECT s.code FROM course_skills s JOIN item_skills l ON l.skill_id=s.id WHERE l.pathway_item_id=?',[$item['id']]) as $skill): ?><span class="skill"><?=e($skill['code'])?></span><?php endforeach; ?></div></div>
        <div class="row-actions"><a class="pathway-row-action" href="<?=e(route('pathway',$edit?['course'=>$course['id']]:['course'=>$course['id'],'edit'=>$item['id']]).'#pathway-item-'.$item['id'])?>" aria-expanded="<?=$edit?'true':'false'?>" aria-label="<?=e(t('Régler'))?>" title="<?=e(t('Régler'))?>"><i class="bi bi-gear" aria-hidden="true"></i></a><a class="pathway-row-action" href="<?=e(route('page-edit',['id'=>$item['page_id'],'course'=>$course['id']]))?>" aria-label="<?=e(t('Éditer'))?>" title="<?=e(t('Éditer'))?>"><i class="bi bi-pencil" aria-hidden="true"></i></a><?php render_library_share_button(['id'=>$item['page_id'],'owner_id'=>$item['owner_id']],'pathway-row-action'); ?><div class="dropdown pathway-actions-menu pathway-export-menu"><button class="pathway-export-toggle pathway-row-action" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?=e(t('Actions de l’étape'))?>" title="<?=e(t('Actions de l’étape'))?>"><i class="bi bi-three-dots-vertical" aria-hidden="true"></i></button><ul class="dropdown-menu dropdown-menu-end"><?php $isFeatured=(int)($course['featured_item_id']??0)===(int)$item['id']; ?>
        <li><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="feature_pathway_item"><input type="hidden" name="course_id" value="<?=(int)$course['id']?>"><input type="hidden" name="item_id" value="<?=(int)$item['id']?>"><button class="dropdown-item" name="mode" value="<?=$isFeatured?'unpin':'pin'?>"><i class="bi bi-pin-angle<?=$isFeatured?'-fill':''?>" aria-hidden="true"></i><span><?=e(t($isFeatured?'Retirer de la une':'Mettre à la une'))?></span></button></form></li>
        <?php if(isset($formPages[(int)$item['page_id']])): ?><li><a class="dropdown-item" href="<?=e(route('form-responses',['item'=>$item['id']]))?>"><i class="bi bi-ui-checks" aria-hidden="true"></i><span><?=e(t('Réponses au formulaire'))?></span></a></li><?php endif; ?><?php if($item['is_evaluation']||$item['self_evaluation_enabled']): ?><li><a class="dropdown-item" href="<?=e(route('activity-grades',['item'=>$item['id']]))?>"><i class="bi bi-pencil-square" aria-hidden="true"></i><span><?=e(t('Évaluations et commentaires'))?></span></a></li><li><a class="dropdown-item" href="<?=e(route('activity-results',['item'=>$item['id']]))?>" download data-pdf-viewer data-pdf-title="<?=e(t('Résultats').' · '.$item['title'])?>"><i class="bi bi-clipboard-data" aria-hidden="true"></i><span><?=e(t('Résultats'))?></span></a></li><li><hr class="dropdown-divider"></li><?php endif; ?><li><a class="dropdown-item" href="<?=e(route('document-download',['format'=>'docx','id'=>$item['id']]))?>"><i class="bi bi-filetype-docx" aria-hidden="true"></i><span>DOCX</span></a></li><li><a class="dropdown-item" href="<?=e(route('document-download',['format'=>'latex','id'=>$item['id']]))?>"><i class="bi bi-file-earmark-code" aria-hidden="true"></i><span>LaTeX</span></a></li><li><a class="dropdown-item" href="<?=e(route('document-download',['format'=>'markdown','id'=>$item['id']]))?>"><i class="bi bi-filetype-md" aria-hidden="true"></i><span>Markdown</span></a></li><li><a class="dropdown-item" href="<?=e(route('pdf-download',['type'=>'item','id'=>$item['id']]))?>"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i><span>PDF</span></a></li><?php if(!empty($item['event_data'])): ?><li><hr class="dropdown-divider"></li><li><a class="dropdown-item" href="<?=e(route('event-download',['item'=>$item['id']]))?>"><i class="bi bi-calendar-event" aria-hidden="true"></i><span><?=e(t('Télécharger le calendrier (.ics)'))?></span></a></li><?php endif; render_pathway_group_choice($item,$groups,$structureToken); ?></ul></div><form method="post" onsubmit="return confirm('<?=e(t('Retirer cette page du parcours ? Les progressions et encouragements liés à cette étape seront supprimés.'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="remove_pathway_item"><input type="hidden" name="item_id" value="<?=$item['id']?>"><button class="remove-item" aria-label="<?=e(t('Retirer du parcours'))?>">×</button></form></div>
      </article>
      <?php if($edit): $selectedSkills=array_map('intval',array_column(all('SELECT skill_id FROM item_skills WHERE pathway_item_id=?',[$item['id']]),'skill_id')); $allowedStudents=array_map('intval',array_column(all('SELECT student_id FROM pathway_item_students WHERE pathway_item_id=?',[$item['id']]),'student_id')); $allowedTeachers=array_map('intval',array_column(all('SELECT teacher_id FROM pathway_item_teachers WHERE pathway_item_id=?',[$item['id']]),'teacher_id'));$accessMode=(string)($item['access_mode']??'all');$accessChoice=$accessMode==='none'?((bool)($item['framework_tracking_enabled']??1)?'none_tracked':'none_untracked'):$accessMode; ?>
      <form method="post" class="item-settings" data-edit-lock data-lock-type="pathway_item" data-lock-id="<?=$item['id']?>">
        <?=csrf_field()?><input type="hidden" name="action" value="update_pathway_item"><input type="hidden" name="item_id" value="<?=$item['id']?>"><input type="hidden" name="item_revision" value="<?=$item['revision']?>">
        <div class="field pathway-deadline-field"><div class="pathway-deadline-heading"><label for="pathway-deadline-<?=$item['id']?>"><?=e(t('Échéance'))?></label><div class="pathway-lock-controls"><span class="edit-lock-status" data-lock-status></span><button type="button" class="release-edit-lock btn btn-sm btn-outline-secondary" data-release-edit-lock hidden><i class="bi bi-unlock"></i> <?=e(t('Libérer la zone'))?></button></div></div><input id="pathway-deadline-<?=$item['id']?>" type="date" name="deadline" value="<?=e($item['deadline'])?>"></div>
        <?php render_pathway_type_fields($item); ?>
        <?php $storedValidation=one("SELECT MAX(evaluation_score IS NOT NULL) AS has_grades,MAX(evaluation_score IS NOT NULL OR teacher_level IS NOT NULL OR teacher_validated_at IS NOT NULL OR teacher_note<>'') AS has_teacher_data,MAX(student_level IS NOT NULL OR student_validated_at IS NOT NULL OR student_note<>'') AS has_student_data FROM progress WHERE pathway_item_id=?",[$item['id']]); ?>
          <div class="alert alert-warning" role="alert" data-pathway-type-warning data-original-type="<?=e(pathway_item_type($item))?>" data-has-teacher-data="<?=(int)$storedValidation['has_teacher_data']?>" data-has-student-data="<?=(int)$storedValidation['has_student_data']?>" hidden>
            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
            <?=e(t('Attention : changer de type efface les notes, résultats QCM, brouillons, niveaux et commentaires de cette étape. Revenir au type initial ne les restaure pas. Exportez les résultats à conserver avant de modifier le type.'))?>
            <?php if($item['is_evaluation']): ?><label class="check plain mt-2"><input type="checkbox" name="confirm_type_reset" value="1" data-confirm-type-reset disabled> <?=e(t('Je confirme la suppression des notes et résultats de cette évaluation.'))?></label><?php endif; ?>
          </div>
        <label class="field evaluation-weight-field" data-evaluation-weight <?=$item['is_evaluation']?'':'hidden'?>> <span><?=e(t('Pondération de l’évaluation'))?></span><select name="evaluation_weight"><?php foreach([0.5,1,2,3,4] as $weight): ?><option value="<?=$weight?>" <?=abs((float)$item['evaluation_weight']-$weight)<0.001?'selected':''?>>×<?=e(number_format($weight,1,',',''))?></option><?php endforeach; ?></select></label>
        <label class="field"><span><?=e(t('Consigne propre à ce parcours'))?></span><textarea name="instructions" rows="4"><?=e($item['instructions'])?></textarea><small><?=e(t('Markdown : [texte du lien](https://exemple.ch), **gras**, *italique*.'))?></small></label>
        <fieldset data-pathway-skills <?=in_array(pathway_item_type($item),['event','binary'],true)?'hidden':''?>><legend class="visually-hidden"><?=e(t('Compétences mobilisées'))?></legend><?php foreach($skills as $skill): ?><label class="check plain"><input type="checkbox" name="skills[]" value="<?=$skill['id']?>" <?=in_array((int)$skill['id'],$selectedSkills,true)?'checked':''?>> <?=e($skill['code'].' · '.$skill['title'])?></label><?php endforeach; ?></fieldset>
        <details class="student-access"><summary><?=e(t('Accès à cette étape'))?></summary><div class="student-access-body">
          <label class="access-choice"><input type="radio" name="access_mode" value="all" <?=$accessChoice==='all'?'checked':''?>><span><?=e(t('Tous les apprenants inscrits'))?></span></label>
          <label class="access-choice"><input type="radio" name="access_mode" value="restricted" <?=$accessChoice==='restricted'?'checked':''?>><span><?=e(t('Seulement les personnes sélectionnées'))?></span></label>
          <label class="access-choice"><input type="radio" name="access_mode" value="none_tracked" <?=$accessChoice==='none_tracked'?'checked':''?>><span><?=e(t('Aucun apprenant, objectifs et compétences conservés'))?></span></label>
          <label class="access-choice"><input type="radio" name="access_mode" value="none_untracked" <?=$accessChoice==='none_untracked'?'checked':''?>><span><?=e(t('Aucun apprenant, objectifs et compétences non suivis'))?></span></label>
          <div class="allowed-students" data-allowed-students<?php if($accessChoice!=='restricted'): ?> hidden<?php endif; ?>><?php foreach($courseStudents as $student): ?><label class="access-person"><input type="checkbox" name="allowed_students[]" value="<?=$student['id']?>" <?=in_array((int)$student['id'],$allowedStudents,true)?'checked':''?>><span class="avatar mini" aria-hidden="true"><?=e($student['initials'])?></span><span><?=e($student['name'])?></span></label><?php endforeach; ?></div>
          <div class="allowed-students" data-allowed-students<?php if($accessChoice!=='restricted'): ?> hidden<?php endif; ?>><?php foreach($members as $member): ?><label class="access-person"><input type="checkbox" name="allowed_teachers[]" value="<?=$member['id']?>" <?=!empty($member['is_owner'])||in_array((int)$member['id'],$allowedTeachers,true)?'checked':''?> <?=!empty($member['is_owner'])?'disabled data-access-owner':''?>><span class="avatar mini" aria-hidden="true"><?=e($member['initials'])?></span><span><?=e($member['name'])?> - <?=e(t('ENS'))?></span></label><?php endforeach; ?></div>
          <small><?=e(t('Sans restriction, cette étape reste visible par tous les apprenants du parcours.'))?></small>
          <?php if(!empty($todoPages[(int)$item['page_id']])): ?><div class="todo-sharing-option">
            <div class="todo-sharing-heading"><input id="todo-shared-<?=$item['id']?>" type="checkbox" name="todo_shared" value="1" <?=!empty($item['todo_shared'])?'checked':''?>><div><label for="todo-shared-<?=$item['id']?>"><?=e(t('Partager le contenu de la liste des tâches'))?></label> <button type="button" class="todo-sharing-info" data-todo-sharing-info aria-expanded="false" aria-controls="todo-sharing-help-<?=$item['id']?>" aria-label="<?=e(t('Informations sur le partage des tâches'))?>"><i class="bi bi-info-circle" aria-hidden="true"></i></button></div></div>
            <p id="todo-sharing-help-<?=$item['id']?>" class="todo-sharing-help" hidden><?=e(t('Les personnes autorisées partagent les mêmes cases. À l’activation, les tâches cochées par au moins une de ces personnes sont reprises. À l’arrêt du partage, toutes les listes individuelles repartent décochées.'))?></p>
          </div><?php endif; ?>
        </div></details><button class="button primary"><?=e(t('Mettre à jour l’étape'))?></button>
      </form><?php endif; endforeach; if($section['group'])render_pathway_group_end(); endforeach; ?><?php if($groups): ?><div class="pathway-ungroup-drop" data-pathway-group-target="0"><?=e(t('Sans regroupement'))?></div><?php endif; ?></div>
      <details id="pathway-add-page" class="add-panel pathway-add"><summary><?=e(t('Ajouter une page au parcours'))?></summary><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="add_pathway_item"><input type="hidden" name="course_id" value="<?=$course['id']?>"><div class="page-picker" data-page-picker><label class="field page-picker-fallback"><span><?=e(t('Page'))?></span><select name="page_id" data-page-picker-select><?php foreach($pages as $page): $shortSummary=trim((string)$page['summary']); ?><option value="<?=$page['id']?>"><?=e($page['title'].($shortSummary!==''?' ('.mb_strimwidth($shortSummary,0,25,'…','UTF-8').')':''))?></option><?php endforeach; ?></select></label><div class="page-picker-enhanced" data-page-picker-enhanced hidden><label class="field"><span><?=e(t('Rechercher une page'))?></span><span class="page-picker-search"><i class="bi bi-search" aria-hidden="true"></i><input type="search" data-page-picker-search autocomplete="off" placeholder="<?=e(t('Rechercher par titre ou explication…'))?>"></span></label><div class="page-picker-results" data-page-picker-results><?php foreach($pages as $index=>$page): $resultSummary=trim((string)$page['summary']); ?><button type="button" class="page-picker-result <?=$index===0?'selected':''?>" data-page-picker-result data-page-id="<?=$page['id']?>" data-page-search-text="<?=e(mb_strtolower($page['title'].' '.$page['summary'],'UTF-8'))?>"><span><span class="page-picker-result-title"><?=e($page['title'])?></span> <small>(<?=e($resultSummary!==''?mb_strimwidth($resultSummary,0,25,'…','UTF-8'):t('Aucune explication renseignée.'))?>)</small></span><i class="bi bi-check-circle-fill" aria-hidden="true"></i></button><?php endforeach; ?></div><p class="muted-copy" data-page-picker-empty hidden><?=e(t('Aucune page ne correspond à cette recherche.'))?></p></div></div><label class="field"><span><?=e(t('Échéance'))?></span><input type="date" name="deadline"></label><?php render_pathway_type_fields(); ?><label class="field evaluation-weight-field" data-evaluation-weight hidden><span><?=e(t('Pondération de l’évaluation'))?></span><select name="evaluation_weight"><?php foreach([0.5,1,2,3,4] as $weight): ?><option value="<?=$weight?>" <?=$weight===1?'selected':''?>>×<?=e(number_format($weight,1,',',''))?></option><?php endforeach; ?></select></label><button class="button primary" <?=$pages?'':'disabled'?>><?=e(t('Ajouter'))?></button><?php if(!$pages): ?><p class="muted-copy"><?=e(t('Aucune page prête n’est disponible dans votre bibliothèque.'))?></p><?php endif; ?></form></details>
    <?php render_pathway_group_add((int)$course['id'],$structureToken); render_pathway_group_modals($groups,$structureToken); ?>
    </section><div class="pathway-side-column"><aside class="announcement-admin"><div class="section-title"><h2><i class="bi bi-bell"></i> <?=e(t('Annonces'))?></h2><button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#pathway-announcement-modal">＋ <?=e(t('Publier'))?></button></div><?php foreach($announcements as $announcement): ?><article id="announcement-<?=$announcement['id']?>" class="<?=($announcement['audience']??'all')==='selected'?'announcement-targeted':''?>"><div><b><?=e($announcement['title'])?></b><small><?=e(date_fr($announcement['created_at'],true))?><?= $announcement['author_name']?' · '.e($announcement['author_name']):''?></small><p><?=e(mb_strimwidth($announcement['body'],0,180,'…','UTF-8'))?></p><?php render_announcement_recipient_details($announcement); ?></div><form method="post" onsubmit="return confirm('<?=e(t('Supprimer définitivement cette annonce ? Elle disparaîtra aussi pour les apprenants qui ne l’ont pas encore lue.'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="delete_announcement"><input type="hidden" name="announcement_id" value="<?=$announcement['id']?>"><button class="btn btn-sm btn-outline-danger" aria-label="<?=e(t('Supprimer cette annonce'))?>" title="<?=e(t('Supprimer cette annonce'))?>"><i class="bi bi-trash3"></i></button></form></article><?php endforeach; ?><?php if(!$announcements): ?><p class="muted-copy mb-0"><?=e(t('Aucune annonce publiée.'))?></p><?php endif; ?></aside><aside class="framework-panel"><h2><?=e(t('Objectifs du parcours'))?></h2><p class="muted-copy"><?=e(t('Les objectifs du parcours sont issus automatiquement des pages qui le composent.'))?></p><?php foreach($objectives as $objective): ?><div class="framework-item"><span>◎</span><div><b><?=e($objective['title'])?></b><small><?=e($objective['description'])?></small></div></div><?php endforeach; ?><h2><?=e(t('Compétences'))?></h2><?php foreach($sidebarSkills as $skill): ?><div class="framework-item <?=$skill['access_visibility']==='restricted'?'framework-item-restricted':''?>"><span><?=e($skill['code'])?></span><div class="framework-item-content"><b><?=e($skill['title'])?></b><small><?=e($skill['description'])?></small></div><form method="post" class="framework-remove" onsubmit="return confirm('<?=e(t('Retirer cette compétence du parcours ?'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="remove_skill"><input type="hidden" name="skill_id" value="<?=$skill['id']?>"><button aria-label="<?=e(t('Retirer cette compétence'))?>" title="<?=e(t('Retirer cette compétence'))?>">×</button></form></div><?php endforeach; ?><details><summary>＋ <?=e(t('Ajouter une compétence'))?></summary><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="add_framework"><input type="hidden" name="kind" value="skill"><input type="hidden" name="course_id" value="<?=$course['id']?>"><input name="code" required placeholder="<?=e(t('Code court'))?>"><input name="title" required placeholder="<?=e(t('Titre'))?>"><textarea name="description" placeholder="<?=e(t('Description'))?>"></textarea><button class="button secondary"><?=e(t('Ajouter'))?></button></form></details><h2><?=e(t('Types d’encouragements'))?></h2><div class="reward-config"><?php foreach($rewards as $reward): ?><span class="reward-type"><?=e($reward['icon'])?> <?=e($reward['name'])?> <b><?=format_signed_points((int)$reward['default_points'])?></b><form method="post" onsubmit="return confirm('<?=e(t('Retirer ce type d’encouragement du parcours ?'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="remove_reward_type"><input type="hidden" name="reward_type_id" value="<?=$reward['id']?>"><button aria-label="<?=e(t('Retirer ce type d’encouragement'))?>" title="<?=e(t('Retirer ce type d’encouragement'))?>">×</button></form></span><?php endforeach; ?></div><details><summary>＋ <?=e(t('Nouvel encouragement'))?></summary><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="add_reward_type"><input type="hidden" name="kind" value="skill"><input type="hidden" name="course_id" value="<?=$course['id']?>"><div class="inline-fields"><input name="icon" value="✨" aria-label="<?=e(t('Icône'))?>"><input name="name" required placeholder="<?=e(t('Nom'))?>"></div><input type="number" name="default_points" min="-100" max="100" value="1"><button class="button secondary"><?=e(t('Ajouter'))?></button></form></details></aside><?php render_collaboration_comments('course',(int)$course['id']); ?></div></div><?php
    render_framework_edit_modals($sidebarSkills,$rewards);
    $sharePages=[];foreach($items as $item)$sharePages[(int)$item['page_id']]=['id'=>$item['page_id'],'owner_id'=>$item['owner_id'],'title'=>$item['title'],'status'=>$item['status']];
    foreach($sharePages as $sharePage)render_library_share_modal($sharePage,(int)$course['id'],'pathway');
    render_archived_courses($archived);
}

function view_profile(): void
{
    $user=require_actor();
    $isTeacher=$user['role']==='teacher';
    ?><section class="page-heading"><p class="eyebrow"><?=e(t($isTeacher?'Compte enseignant':'Compte apprenant'))?></p><h1><?=e(t('Mon profil'))?></h1><p><?=e(t($isTeacher?'Modifiez vos informations de connexion. Le nouveau mot de passe reste facultatif.':'Modifiez vos informations personnelles et la langue de l’interface.'))?></p></section>
    <div class="row g-4"><div class="col-lg-7"><section class="settings-card p-4 p-md-5"><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="update_profile">
      <div class="row g-3"><div class="col-md-6"><label class="form-label fw-semibold" for="profile-first-name"><?=e(t('Prénom'))?></label><input class="form-control" id="profile-first-name" name="first_name" required minlength="2" autocomplete="given-name" value="<?=e($user['first_name'])?>"></div>
      <div class="col-md-6"><label class="form-label fw-semibold" for="profile-last-name"><?=e(t('NOM'))?></label><input class="form-control" id="profile-last-name" name="last_name" required minlength="2" autocomplete="family-name" data-uppercase value="<?=e($user['last_name'])?>"></div></div>
      <div class="row g-3 mt-1"><div class="col-md-7"><label class="form-label fw-semibold" for="profile-email"><?=e(t('Courriel'))?></label><input class="form-control" id="profile-email" type="email" name="email" required maxlength="254" autocomplete="email" value="<?=e($user['email'])?>"><?php if(!$isTeacher&&!empty($user['email_login_enabled'])): ?><div class="form-text"><?=e(t('Le changement d’adresse nécessite un code sur votre adresse actuelle, puis sur la nouvelle.'))?></div><?php endif; ?></div>
      <div class="col-md-5"><label class="form-label fw-semibold" for="profile-phone"><?=e(t('Téléphone'))?> <span class="text-secondary fw-normal">(<?=e(t('facultatif'))?>)</span></label><input class="form-control" id="profile-phone" type="tel" name="phone" maxlength="40" autocomplete="tel" value="<?=e($user['phone']??'')?>"></div></div>
      <div class="mt-3"><label class="form-label fw-semibold" for="profile-language"><?=e(t('Langue de l’interface'))?></label><select class="form-select" id="profile-language" name="language" required><?php foreach(language_names() as $code=>$name): ?><option value="<?=e($code)?>" <?=$code===current_language()?'selected':''?>><?=e($name)?></option><?php endforeach; ?></select></div>
      <?php if($isTeacher): ?><div class="mt-3"><label class="form-label fw-semibold" for="profile-identifier"><?=e(t('Identifiant'))?></label><div class="input-group"><span class="input-group-text"><i class="bi bi-at"></i></span><input class="form-control" id="profile-identifier" name="identifier" required minlength="3" maxlength="40" autocomplete="username" autocapitalize="none" spellcheck="false" value="<?=e($user['login_code'])?>"></div><div class="form-text"><?=e(t('3 à 40 caractères, sans espace. Lettres, chiffres, point, tiret et soulignement acceptés.'))?></div></div>
      <hr class="my-4"><h2 class="mb-1"><?=e(t('Changer le mot de passe'))?></h2><p class="text-secondary mb-3"><?=e(t('Laissez les deux champs vides pour conserver le mot de passe actuel.'))?></p>
      <div class="row g-3"><div class="col-md-6"><label class="form-label fw-semibold" for="profile-password"><?=e(t('Nouveau mot de passe'))?></label><input class="form-control" id="profile-password" type="password" name="new_password" minlength="8" autocomplete="new-password"></div>
      <div class="col-md-6"><label class="form-label fw-semibold" for="profile-password-confirm"><?=e(t('Confirmation'))?></label><input class="form-control" id="profile-password-confirm" type="password" name="new_password_confirm" minlength="8" autocomplete="new-password"></div></div><?php endif; ?>
      <button class="button primary mt-4" type="submit"><i class="bi bi-check2 me-2"></i><?=e(t('Enregistrer mon profil'))?></button>
    </form></section></div><aside class="col-lg-5"><section class="settings-card p-4"><div class="d-flex align-items-center gap-3"><span class="avatar large" style="--avatar:<?=e($user['color'])?>"><?=e($user['initials'])?></span><div><p class="eyebrow mb-1"><?=e(t('Aperçu'))?></p><h2 class="mb-1"><?=e($user['first_name'].' '.$user['last_name'])?></h2><span class="text-secondary">@<?=e($user['login_code'])?></span></div></div><?php if($isTeacher): ?><hr><p class="small mb-0"><i class="bi bi-info-circle me-1"></i> <?=e(t('Une modification de l’identifiant prend effet à la prochaine connexion.'))?></p><?php endif; ?></section><?php render_student_security_profile($user); ?></aside></div><?php
}

function view_outbox(): void
{
    $user=require_actor();
    if(!teacher_can_clear_notification_history(db(),(int)$user['id'])){http_response_code(403);echo e(t('Accès superadmin refusé.'));return;}
    $requestedStatus=(string)($_GET['status']??'all');$status=in_array($requestedStatus,['pending','sent','failed'],true)?$requestedStatus:'all';
    $counts=one("SELECT COUNT(*) AS total,
        COALESCE(SUM(CASE WHEN status='pending' THEN 1 ELSE 0 END),0) AS pending,
        COALESCE(SUM(CASE WHEN status='sent' THEN 1 ELSE 0 END),0) AS sent,
        COALESCE(SUM(CASE WHEN status='failed' THEN 1 ELSE 0 END),0) AS failed
        FROM notification_outbox")??['total'=>0,'pending'=>0,'sent'=>0,'failed'=>0];
    $rows=$status==='all'?all('SELECT id,event,recipient,subject,status,attempts,last_error,created_at,sent_at,available_at,cc,bcc FROM notification_outbox ORDER BY created_at DESC,id DESC LIMIT 100'):all('SELECT id,event,recipient,subject,status,attempts,last_error,created_at,sent_at,available_at,cc,bcc FROM notification_outbox WHERE status=? ORDER BY created_at DESC,id DESC LIMIT 100',[$status]);
    $cronActive=mail_cron_is_active(dirname(__DIR__));$heartbeatPath=mail_cron_heartbeat_path(dirname(__DIR__));$heartbeatAt=@filemtime($heartbeatPath);
    $formatDate=static function(?string $value):string{$timestamp=$value?strtotime($value):false;return $timestamp===false?'—':date('d/m/Y H:i',$timestamp);};
    ?><a class="back" href="<?=route('teacher')?>">← <?=e(t('Tableau de bord'))?></a>
    <section class="page-heading outbox-heading">
      <div><p class="eyebrow"><?=e(t('Distribution des courriels'))?></p><h1><?=e(t('Notifications'))?></h1><p><?=e(t('Les messages en attente sont envoyés automatiquement par le worker ou, s’il est absent, lors de l’activité Web.'))?></p></div>

    </section>
    <div class="outbox-worker <?=$cronActive?'active':'fallback'?>">
      <i class="bi <?=$cronActive?'bi-check-circle-fill':'bi-lightning-charge-fill'?>" aria-hidden="true"></i>
      <div class="outbox-worker-copy">
        <b><?=e(t($cronActive?'Worker cron actif':'Envoi de secours actif'))?></b>
        <small><?=e($cronActive&&$heartbeatAt?t('Dernier signal : :date',['date'=>date('d/m/Y H:i:s',$heartbeatAt)]):t('Les notifications arrivées à échéance sont traitées à la fin des requêtes Web.'))?></small>
      </div>
    </div>
    <div class="outbox-metrics">
      <div><b><?=e($counts['pending'])?></b> <span><?=e(t('en attente'))?></span></div>
      <div><b><?=e($counts['sent'])?></b> <span><?=e(t('envoyées'))?></span></div>
      <div><b><?=e($counts['failed'])?></b> <span><?=e(t('en échec'))?></span></div>
      <div><b><?=e($counts['total'])?></b> <span><?=e(t('au total'))?></span></div>
    </div>
    <nav class="outbox-filters" aria-label="<?=e(t('Filtrer les notifications'))?>">
      <?php foreach(['all'=>'Toutes','pending'=>'En attente','sent'=>'Envoyées','failed'=>'En échec'] as $value=>$label): ?>
        <a class="<?=$status===$value?'active':''?>" href="<?=route('outbox',$value==='all'?[]:['status'=>$value])?>"><?=e(t($label))?></a>
      <?php endforeach; ?>
    </nav>
    <div class="outbox-list"><?php foreach($rows as $row):
        $isPending=$row['status']==='pending';$isSent=$row['status']==='sent';$hasError=$isPending&&(int)$row['attempts']>0&&trim((string)$row['last_error'])!=='';
        $statusLabel=$isSent?'Envoyé':($row['status']==='failed'?'En échec':($hasError?'Nouvelle tentative':'En attente'));
        $statusClass=$isSent?'ready':($row['status']==='failed'||$hasError?'error':'draft');
        $detail=$isSent?t('Envoyé le :date',['date'=>$formatDate($row['sent_at'])]):t('Disponible depuis le :date',['date'=>$formatDate($row['available_at']??$row['created_at'])]);
        ?><article><span class="status <?=$statusClass?>"><?=e(t($statusLabel))?></span><div><b><?=e($row['subject'])?></b><p><?=e(t('À'))?> <?=e($row['recipient'])?><?php if($row['cc']): ?> · CC : <?=e($row['cc'])?><?php endif; ?><?php if($row['bcc']): ?> · CCI : <?=e($row['bcc'])?><?php endif; ?> · <?=e($row['event'])?></p><small><?=e($detail)?><?php if((int)$row['attempts']>0): ?> · <?=e(t(':count tentative(s)',['count'=>$row['attempts']]))?><?php endif; ?><?php if($hasError): ?> · <?=e($row['last_error'])?><?php endif; ?></small></div></article><?php endforeach; ?><?php if(!$rows):?><div class="empty"><?=e(t('Aucune notification dans cette sélection.'))?></div><?php endif;?></div>
    <?php if(count($rows)===100): ?><p class="outbox-limit"><?=e(t('Seules les 100 notifications les plus récentes de cette sélection sont affichées.'))?></p><?php endif; ?><?php
}

function render_housekeeping_admin(array $admin): void
{
    $report=$_SESSION['housekeeping_report']??null;
    if(!is_array($report)||(int)($report['by']??0)!==(int)$admin['id'])$report=null;
    ?>
    <section class="maintenance-card" id="housekeeping" aria-labelledby="housekeeping-title">
      <div class="maintenance-heading"><div><p class="eyebrow"><?=e(t('Maintenance de l’application'))?></p><h2 id="housekeeping-title"><?=e(t('Purges des données expirées'))?></h2></div></div>
      <p><?=e(t('Lancez ponctuellement le même nettoyage que la tâche automatique, avec les mêmes délais de conservation.'))?></p>
      <ul class="mb-3">
        <li><?=e(t('Inscriptions non validées expirées'))?></li>
        <li><?=e(t('Traces de consultation de plus d’un mois'))?></li>
        <li><?=e(t('Séances QCM anonymes expirées et leurs réponses'))?></li>
        <li><?=e(t('Anciennes tentatives d’inscription et jetons de validation expirés'))?></li>
      </ul>
      <p class="muted-copy"><?=e(t('Les comptes actifs, notes, progressions, contenus et discussions sont conservés.'))?></p>
      <form method="post" class="maintenance-actions">
        <?=csrf_field()?><input type="hidden" name="action" value="superadmin_run_housekeeping">
        <button type="submit" class="btn btn-outline-primary"><i class="bi bi-arrow-repeat me-2" aria-hidden="true"></i><?=e(t('Effectuer les purges maintenant'))?></button>
      </form>
      <?php if($report): ?>
      <div class="mt-4" data-housekeeping-report>
        <h3 class="h5"><?=e(t('Bilan de votre dernière purge'))?></h3>
        <p class="small text-secondary"><?=e(maintenance_format_checked_at((int)$report['completed_at']))?></p>
        <dl class="row mb-0">
          <?php foreach(housekeeping_report_labels() as $key=>$label): ?><dt class="col-10 fw-normal"><?=e(t($label))?></dt><dd class="col-2 text-end fw-bold" data-purge-count="<?=e($key)?>"><?=(int)($report['counts'][$key]??0)?></dd><?php endforeach; ?>
        </dl>
      </div>
      <?php endif; ?>
    </section>
    <?php
}

function view_admin(): void
{
    $admin=require_actor();
    if((int)($admin['is_superadmin']??0)!==1){?><div class="empty"><?=e(t('Accès superadmin refusé.'))?></div><?php return;}
    $release=maintenance_release_status(dirname(__DIR__));
    $users=all("SELECT u.*,(SELECT COUNT(*) FROM courses c WHERE c.teacher_id=u.id) AS course_count,(SELECT COUNT(*) FROM enrollments e WHERE e.student_id=u.id) AS enrollment_count FROM users u ORDER BY u.role DESC,u.last_name,u.first_name");
    $temporaryLoginBlocks=student_email_service()->temporaryBlocks($users);
    $pages=all('SELECT p.*,u.name AS owner_name,(SELECT COUNT(*) FROM pathway_items pi WHERE pi.page_id=p.id) AS usages FROM pages p JOIN users u ON u.id=p.owner_id ORDER BY p.title');
    $courses=all('SELECT c.*,u.name AS teacher_name,(SELECT COUNT(*) FROM pathway_items pi WHERE pi.course_id=c.id) AS items,(SELECT COUNT(*) FROM enrollments e WHERE e.course_id=c.id) AS enrollments FROM courses c JOIN users u ON u.id=c.teacher_id ORDER BY c.archived,c.title');
    ?><section class="page-heading"><p class="eyebrow"><?=e(t('Administration globale'))?></p><h1><?=e(t('Superadministration'))?></h1></section>
    <section class="maintenance-card"><div class="maintenance-heading"><div><p class="eyebrow"><?=e(t('Maintenance de l’application'))?></p><h2><?=e(t('Versions et mises à jour'))?></h2></div><?php if($release['available']): ?><span class="status draft"><?=e(t('Mise à jour disponible'))?></span><?php elseif($release['current']): ?><span class="status ready"><?=e(t('À jour'))?></span><?php else: ?><span class="status"><?=e(t('État inconnu'))?></span><?php endif; ?></div>
      <div class="version-table" role="table" aria-label="<?=e(t('Versions de l’application'))?>"><div role="row"><span role="cell"><?=e(t('Version installée'))?></span><strong role="cell"><?=e($release['installed'])?></strong></div><div role="row"><span role="cell"><?=e(t('Version installée de la base'))?></span><strong role="cell"><?=e($release['installed_database_release_version']??'—')?></strong></div><div role="row"><span role="cell"><?=e(t('Dernière version disponible pour la base'))?></span><strong role="cell"><?=e($release['database_release_version']??'—')?></strong></div><div role="row"><span role="cell"><?=e(t('Dernière version stable disponible'))?></span><strong role="cell"><?=e($release['latest']??'—')?></strong></div><div role="row"><span role="cell"><?=e(t('Dernière vérification'))?></span><strong role="cell"><?=e(maintenance_format_checked_at((int)$release['checked_at']))?></strong></div></div>
      <?php if($release['error']): ?><p class="alert alert-warning mb-3"><i class="bi bi-wifi-off me-2"></i><?=e(t('Vérification impossible : :details',['details'=>$release['error']]))?></p><?php elseif($release['repair_needed']): ?><p class="alert alert-warning mb-3"><?=e(t('Les fichiers de la version :version doivent être réparés.',['version'=>$release['latest']]))?></p><?php elseif($release['ahead']): ?><p class="muted-copy"><?=e(t('La version installée est plus récente que la publication vérifiée.'))?></p><?php elseif($release['available']): ?><p class="muted-copy"><?=e(t('La mise à jour sauvegarde la base, installe le code et applique les migrations Git avant de vérifier l’intégrité.'))?></p><?php else: ?><p class="muted-copy"><?=e(t('Aucune mise à jour stable plus récente n’est disponible.'))?></p><?php endif; ?>
      <?php if(!$release['writable']): ?><p class="alert alert-danger mb-3"><?=e(t('Le serveur Web ne peut pas écrire dans le dossier de l’application. La mise à jour automatique est désactivée.'))?></p><?php endif; ?>
      <div class="maintenance-actions" data-release-actions><form method="post" data-release-form><?=csrf_field()?><input type="hidden" name="action" value="superadmin_check_update"><button class="btn btn-outline-secondary"><i class="bi bi-arrow-clockwise me-1"></i><?=e(t('Vérifier maintenant'))?></button></form><?php if($release['available']&&$release['latest']): ?><form method="post" data-release-form onsubmit="return confirm('<?=e(t('Installer maintenant la version :version ? Le code et la base seront sauvegardés puis mis à jour ensemble.',['version'=>$release['latest']]))?>')"><?=csrf_field()?><input type="hidden" name="action" value="superadmin_apply_update"><input type="hidden" name="expected_version" value="<?=e($release['latest'])?>"><input type="hidden" name="expected_commit" value="<?=e($release['manifest']['source_commit']??'')?>"><button class="btn btn-primary" <?=$release['writable']?'':'disabled'?>> <i class="bi bi-cloud-arrow-down me-1"></i><?=e(t($release['repair_needed']?'Réinstaller la version :version':'Mettre à jour la version actuelle avec :version',['version'=>$release['latest']]))?></button></form><?php endif; ?><form method="post" onsubmit="return confirm('<?=e(t('Supprimer définitivement toutes les anciennes sauvegardes et mises à jour ? Cette opération est irréversible.'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="superadmin_cleanup_storage"><button class="btn btn-outline-danger"><i class="bi bi-trash3 me-1"></i><?=e(t('Nettoyer les sauvegardes et mises à jour'))?></button></form></div>
      <small><?=e(t('Source stable : branche main du dépôt webeLi-lms. Cette fonction est réservée au superadmin.'))?></small>
    </section>
    <?php render_housekeeping_admin($admin); render_smtp_admin(); ?>
    <p class="mt-4"><?=e(t('Ces suppressions sont définitives et peuvent supprimer en cascade parcours, progressions, encouragements et contenus liés.'))?></p>
    <div class="admin-metrics"><div><b><?=count($users)?></b><span><?=e(t('utilisateurs'))?></span></div><div><b><?=count($pages)?></b><span><?=e(t('pages'))?></span></div><div><b><?=count($courses)?></b><span><?=e(t('parcours'))?></span></div></div>
    <section class="admin-section"><h2><?=e(t('Utilisateurs'))?></h2><div class="admin-list"><?php foreach($users as $user): $self=(int)$user['id']===(int)$admin['id']; ?><article><div><b><?=e($user['first_name'].' '.$user['last_name'])?></b><small><?=e($user['email'])?> · <?=e(t($user['role']==='teacher'?'Enseignant':'Apprenant'))?><?= $user['is_superadmin']?' · superadmin':''?><?= $self?' · '.e(t('session actuelle')):''?></small><em><?=e($user['role']==='teacher'?t(':count parcours',['count'=>$user['course_count']]):t(':count inscription(s)',['count'=>$user['enrollment_count']]))?></em></div><div class="admin-user-actions"><?php if($user['role']==='student'){render_student_login_block($user,'admin');render_student_attempts_reset($user,!empty($temporaryLoginBlocks[(int)$user['id']]),$admin);} ?><form method="post" onsubmit="return confirm('<?=e(t($self?'Effacer votre propre compte superadmin et fermer cette session ?':'Effacer définitivement cet utilisateur et toutes ses données liées ?'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="superadmin_delete"><input type="hidden" name="entity" value="user"><input type="hidden" name="id" value="<?=$user['id']?>"><button class="btn btn-sm btn-danger"><?=e(t($self?'Effacer mon compte':'Effacer'))?></button></form></div></article><?php endforeach; ?></div></section>
    <section class="admin-section"><h2><?=e(t('Adresses électroniques secondaires des apprenants'))?></h2><div class="admin-private-emails"><?php foreach($users as $student): if($student['role']!=='student')continue; ?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="update_student_secondary_email"><input type="hidden" name="return_view" value="admin"><input type="hidden" name="student_id" value="<?=$student['id']?>"><label><span><b><?=e($student['first_name'].' '.$student['last_name'])?></b><small><?=e($student['email'])?></small></span><input type="email" name="secondary_email" maxlength="254" value="<?=e($student['secondary_email']??'')?>" placeholder="<?=e(t('Adresse électronique facultative'))?>"></label><button class="btn btn-sm btn-outline-secondary"><?=e(t('Enregistrer'))?></button></form><?php endforeach; ?></div></section>
    <section class="admin-section"><h2><?=e(t('Pages'))?></h2><div class="admin-list"><?php foreach($pages as $page): ?><article><div><b><?=e($page['title'])?></b><small><?=e($page['reference'])?> · <?=e($page['owner_name'])?></small><em><?=e(t(':count parcours',['count'=>$page['usages']]))?></em></div><form method="post" onsubmit="return confirm('<?=e(t('Effacer cette page partout, y compris ses étapes et progressions ?'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="superadmin_delete"><input type="hidden" name="entity" value="page"><input type="hidden" name="id" value="<?=$page['id']?>"><button class="btn btn-sm btn-danger"><?=e(t('Effacer partout'))?></button></form></article><?php endforeach; ?></div></section>
    <section class="admin-section"><h2><?=e(t('Parcours'))?></h2><div class="admin-list"><?php foreach($courses as $course): ?><article><div><b><?=e($course['title'])?></b><small><?=e($course['reference'])?> · <?=e($course['teacher_name'])?></small><em><?=e(t(':items étape(s) · :enrollments inscription(s)',['items'=>$course['items'],'enrollments'=>$course['enrollments']]))?></em></div><form method="post" onsubmit="return confirm('<?=e(t('Effacer définitivement ce parcours et toutes ses données ?'))?>')"><?=csrf_field()?><input type="hidden" name="action" value="superadmin_delete"><input type="hidden" name="entity" value="course"><input type="hidden" name="id" value="<?=$course['id']?>"><button class="btn btn-sm btn-danger"><?=e(t('Effacer'))?></button></form></article><?php endforeach; ?></div></section><?php
}
