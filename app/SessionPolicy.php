<?php

declare(strict_types=1);

require_once __DIR__.'/PwaSession.php';

const STUDENT_SESSION_ACTIVE_SECONDS = 1800;

function start_student_session(PDO $pdo, int $studentId,?int $securityRevision=null): ?string
{
    $now=time();
    $pdo->exec('BEGIN IMMEDIATE');
    try{
        $query=$pdo->prepare("SELECT student_session_token_hash,student_session_seen_at,security_revision FROM users WHERE id=? AND role='student' AND account_status='active' AND login_blocked_at IS NULL");
        $query->execute([$studentId]);$student=$query->fetch(PDO::FETCH_ASSOC);
        if(!$student||($securityRevision!==null&&(int)$student['security_revision']!==$securityRevision)){$pdo->exec('ROLLBACK');return null;}
        $active=trim((string)($student['student_session_token_hash']??''))!==''&&(int)($student['student_session_seen_at']??0)>=$now-STUDENT_SESSION_ACTIVE_SECONDS;
        if($active){
            revoke_pwa_login($pdo,$studentId);
            $pdo->prepare('UPDATE users SET student_session_token_hash=NULL,student_session_seen_at=NULL WHERE id=?')->execute([$studentId]);
            $pdo->exec('COMMIT');return null;
        }
        $token=bin2hex(random_bytes(32));
        $pdo->prepare('UPDATE users SET student_session_token_hash=?,student_session_seen_at=? WHERE id=?')->execute([hash('sha256',$token),$now,$studentId]);
        $pdo->exec('COMMIT');return $token;
    }catch(Throwable $exception){try{$pdo->exec('ROLLBACK');}catch(Throwable){}throw $exception;}
}

function student_session_is_valid(PDO $pdo, int $studentId, string $token): bool
{
    if(!preg_match('/^[a-f0-9]{64}$/',$token))return false;
    $query=$pdo->prepare("SELECT student_session_seen_at FROM users WHERE id=? AND role='student' AND account_status='active' AND login_blocked_at IS NULL AND student_session_token_hash=?");
    $query->execute([$studentId,hash('sha256',$token)]);
    $seen=$query->fetchColumn();$query->closeCursor();
    if($seen===false)return false;
    // Validate every request, but write the presence heartbeat at most once a minute.
    $now=time();
    if((int)$seen<$now-60){
        // Presence is best effort; authentication above always checks the current token.
        // A busy writer must not hold every click for the normal 30-second write timeout.
        $timeout=(int)$pdo->query('PRAGMA busy_timeout')->fetchColumn();
        try{
            $pdo->exec('PRAGMA busy_timeout=0');
            $pdo->prepare('UPDATE users SET student_session_seen_at=? WHERE id=? AND student_session_token_hash=? AND COALESCE(student_session_seen_at,0)<?')->execute([$now,$studentId,hash('sha256',$token),$now-60]);
        }catch(PDOException $error){
            if(!in_array(((int)($error->errorInfo[1]??0))&255,[5,6],true))throw $error;
        }finally{$pdo->exec('PRAGMA busy_timeout='.$timeout);}
    }
    return true;
}

function close_student_session(PDO $pdo, int $studentId, string $token): void
{
    if($studentId<1||!preg_match('/^[a-f0-9]{64}$/',$token))return;
    $pdo->prepare('UPDATE users SET student_session_token_hash=NULL,student_session_seen_at=NULL WHERE id=? AND student_session_token_hash=?')->execute([$studentId,hash('sha256',$token)]);
}
