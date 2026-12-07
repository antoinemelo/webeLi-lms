<?php

declare(strict_types=1);

require_once __DIR__.'/DatabaseMigrations.php';

const LIIKE_RELEASE_MANIFEST_URL='https://raw.githubusercontent.com/antoinemelo/webeLi-lms/main/RELEASE.json';
const LIIKE_RELEASE_ARCHIVE_URL='https://codeload.github.com/antoinemelo/webeLi-lms/tar.gz/refs/heads/main';
const LIIKE_RELEASE_REF_URL='https://api.github.com/repos/antoinemelo/webeLi-lms/git/ref/heads/main';
const LIIKE_RELEASE_REPOSITORY='git@github.com:antoinemelo/webeLi-lms.git';
const LIIKE_RELEASE_CACHE_SECONDS=900;

final class UpdateException extends RuntimeException {}

function maintenance_safe_release_path(string $path): bool
{
    if($path===''||str_starts_with($path,'/')||str_contains($path,"\0")||str_contains($path,'\\'))return false;
    $parts=explode('/',$path);
    foreach($parts as $part)if($part===''||$part==='.'||$part==='..')return false;
    if(str_starts_with($path,'storage/'))return $path==='storage/.htaccess';
    if(str_starts_with($path,'uploads/'))return in_array($path,['uploads/.htaccess','uploads/fiche-observation.txt'],true);
    return true;
}

function maintenance_preserved_external_path(string $path,bool $preserveVendor=true): bool
{
    return $preserveVendor&&($path==='vendor'||str_starts_with($path,'vendor/'));
}

function maintenance_validate_manifest(array $manifest): array
{
    if(($manifest['format']??null)!==1||($manifest['application']??'')!=='liike')throw new UpdateException('Le manifeste de mise à jour est incompatible.');
    $version=trim((string)($manifest['version']??''));
    if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/',$version))throw new UpdateException('La version publiée est invalide.');
    $databaseVersion=$manifest['database_version']??0;
    if(!is_int($databaseVersion)||$databaseVersion<0||$databaseVersion>100000)throw new UpdateException('La version de base publiée est invalide.');
    $messagingVersion=$manifest['messaging_database_version']??0;
    if(!is_int($messagingVersion)||$messagingVersion<0||$messagingVersion>100000)throw new UpdateException('La version de base publiée est invalide.');
    $databaseReleaseVersion=trim((string)($manifest['database_release_version']??''));
    if($databaseReleaseVersion!==''&&!preg_match('/^\d{4}S[12]\.\d+$/',$databaseReleaseVersion))throw new UpdateException('La version semestrielle de la base publiée est invalide.');
    if(($manifest['repository']??'')!==LIIKE_RELEASE_REPOSITORY||($manifest['branch']??'')!=='main')throw new UpdateException('La source de mise à jour n’est pas autorisée.');
    $files=$manifest['files']??null;
    if(!is_array($files)||count($files)<10)throw new UpdateException('La liste des fichiers publiés est incomplète.');
    foreach($files as $path=>$hash){
        if(!is_string($path)||!maintenance_safe_release_path($path)||!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/',$hash))throw new UpdateException('Le manifeste contient un chemin ou une empreinte invalide.');
    }
    foreach(['index.php','app/bootstrap.php','app/Database.php','database/schema.sql','VERSION'] as $required)if(!isset($files[$required]))throw new UpdateException('Le manifeste ne contient pas tous les fichiers indispensables.');
    if($messagingVersion>0)foreach(['app/Messaging/Database.php','app/Messaging/vendor/autoload.php','database/messaging/migrations/001_discussions.php','scripts/push_notifications.php'] as $required)if(!isset($files[$required]))throw new UpdateException('Le manifeste ne contient pas tous les fichiers indispensables.');
    $preserve=$manifest['preserve_on_update']??['storage/apr.sqlite','uploads/','vendor/'];
    if(!is_array($preserve)||array_values($preserve)!==$preserve||array_diff($preserve,['storage/apr.sqlite','uploads/','vendor/'])||!in_array('storage/apr.sqlite',$preserve,true)||!in_array('uploads/',$preserve,true))throw new UpdateException('La politique de préservation de la publication est invalide.');
    $manifest['messaging_database_version']=$messagingVersion;$manifest['version']=$version;$manifest['database_version']=$databaseVersion;$manifest['database_release_version']=$databaseReleaseVersion?:null;$manifest['files']=$files;$manifest['preserve_on_update']=$preserve;
    return $manifest;
}

function maintenance_http_get(string $url,int $maxBytes=10_000_000,int $timeout=12): string
{
    $parts=parse_url($url);
    $allowedHosts=['raw.githubusercontent.com','codeload.github.com','api.github.com'];
    if(($parts['scheme']??'')!=='https'||!in_array(strtolower((string)($parts['host']??'')),$allowedHosts,true))throw new UpdateException('Adresse de mise à jour non autorisée.');
    if(!function_exists('curl_init'))throw new UpdateException('L’extension PHP cURL est requise pour vérifier les mises à jour.');
    $contents='';$handle=curl_init($url);
    curl_setopt_array($handle,[CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>3,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>$timeout,CURLOPT_USERAGENT=>'liike-update-client/1',CURLOPT_HTTPHEADER=>['Cache-Control: no-cache','Pragma: no-cache'],CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FAILONERROR=>true,CURLOPT_WRITEFUNCTION=>static function($curl,string $chunk)use(&$contents,$maxBytes):int{$length=strlen($chunk);if(strlen($contents)+$length>$maxBytes)return 0;$contents.=$chunk;return $length;}]);
    $ok=curl_exec($handle);$status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);$error=curl_error($handle);curl_close($handle);
    if($ok!==true||$status!==200)throw new UpdateException('GitHub est momentanément inaccessible'.($error!==''?' : '.$error:'.'));
    return $contents;
}

/** main is mutable: a fresh URL also bypasses GitHub's cache after a publication. */
function maintenance_fresh_release_url(string $url): string
{
    if(!in_array($url,[LIIKE_RELEASE_MANIFEST_URL,LIIKE_RELEASE_ARCHIVE_URL,LIIKE_RELEASE_REF_URL],true))throw new UpdateException('Adresse de mise à jour non autorisée.');
    return $url.'?liike_check='.bin2hex(random_bytes(12));
}

function maintenance_installed_manifest(string $root): ?array
{
    $path=rtrim($root,'/').'/RELEASE.json';if(!is_file($path))return null;
    try{$document=json_decode((string)file_get_contents($path),true,512,JSON_THROW_ON_ERROR);return is_array($document)?maintenance_validate_manifest($document):null;}catch(Throwable){return null;}
}

function maintenance_installed_version(string $root): string
{
    $path=rtrim($root,'/').'/VERSION';
    if(is_file($path)){$version=trim((string)file_get_contents($path));if($version!=='')return $version;}
    return 'non versionnée';
}

function maintenance_cache_path(string $root): string
{
    return rtrim($root,'/').'/storage/update-status.json';
}

function maintenance_format_checked_at(int $timestamp): string
{
    if($timestamp<1)return '—';
    return (new DateTimeImmutable('@'.$timestamp))
        ->setTimezone(new DateTimeZone('Europe/Zurich'))
        ->format('d.m.Y H:i');
}

function maintenance_compare_versions(string $left,string $right): int
{
    $quarterPattern='/^(\d{4})Q([1-4])\.(\d+)$/';
    $leftQuarter=preg_match($quarterPattern,$left,$leftParts)===1;$rightQuarter=preg_match($quarterPattern,$right,$rightParts)===1;
    if($leftQuarter&&$rightQuarter){
        foreach([1,2,3] as $index){$comparison=(int)$leftParts[$index]<=>(int)$rightParts[$index];if($comparison!==0)return $comparison;}return 0;
    }
    if($leftQuarter!==$rightQuarter){
        $quarterParts=$leftQuarter?$leftParts:$rightParts;$legacy=$leftQuarter?$right:$left;
        if(preg_match('/^(\d{4})(?:\.|$)/',$legacy,$legacyYear)&&((int)$quarterParts[1])===(int)$legacyYear[1])return $leftQuarter?1:-1;
    }
    return version_compare($left,$right);
}

/** Resolve main once, then use immutable files from that exact Git commit. */
function maintenance_commit_url(string $commit,bool $archive=false): string
{
    if(!preg_match('/^[a-f0-9]{40}$/D',$commit))throw new UpdateException('La référence Git de la publication est invalide.');
    return $archive?'https://codeload.github.com/antoinemelo/webeLi-lms/tar.gz/'.$commit:'https://raw.githubusercontent.com/antoinemelo/webeLi-lms/'.$commit.'/RELEASE.json';
}

function maintenance_commit_manifest(string $commit,callable $download): array
{
    $raw=$download(maintenance_commit_url($commit),2_000_000);
    $decoded=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if(!is_array($decoded))throw new UpdateException('Le manifeste distant est invalide.');
    $manifest=maintenance_validate_manifest($decoded);$manifest['source_commit']=$commit;
    return ['manifest'=>$manifest,'raw'=>$raw];
}

function maintenance_latest_manifest(callable $download): array
{
    $ref=json_decode($download(maintenance_fresh_release_url(LIIKE_RELEASE_REF_URL),100_000),true,32,JSON_THROW_ON_ERROR);
    if(!is_array($ref)||($ref['ref']??'')!=='refs/heads/main'||($ref['object']['type']??'')!=='commit')throw new UpdateException('La référence Git de la publication est invalide.');
    return maintenance_commit_manifest((string)($ref['object']['sha']??''),$download)['manifest'];
}

/** Ignore legacy unpinned caches and malformed or partly-written files. */
function maintenance_read_release_cache(string $root): ?array
{
    try{
        $path=maintenance_cache_path($root);if(!is_file($path))return null;
        $cached=json_decode((string)file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
        if(!is_array($cached)||($cached['format']??0)!==2||!is_int($cached['checked_at']??null))return null;
        if(is_array($cached['manifest']??null)){
            $cached['manifest']=maintenance_validate_manifest($cached['manifest']);
            maintenance_commit_url((string)($cached['manifest']['source_commit']??''));
        }elseif(!is_string($cached['error']??null))return null;
        return $cached;
    }catch(Throwable){return null;}
}

/** Merge under a short lock: a late/older response must not hide a known update. */
function maintenance_store_release_cache(string $root,array $candidate): array
{
    $path=maintenance_cache_path($root);$directory=dirname($path);
    if(!is_dir($directory)&&!@mkdir($directory,0775,true)&&!is_dir($directory))return $candidate;
    $lock=@fopen($path.'.lock','c+');
    if(!$lock)return $candidate;
    $temporary=null;
    try{
        if(!flock($lock,LOCK_EX))return $candidate;
        $previous=maintenance_read_release_cache($root);
        $old=$previous['manifest']??null;$new=$candidate['manifest']??null;
        if(is_array($old)&&(!is_array($new)||maintenance_compare_versions($old['version'],$new['version'])>0
            ||($old['version']===$new['version']&&strcmp((string)($old['generated_at']??''),(string)($new['generated_at']??''))>0)))$candidate['manifest']=$old;
        $temporary=$path.'.tmp-'.bin2hex(random_bytes(6));
        if(@file_put_contents($temporary,json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))!==false)@rename($temporary,$path);
        return $candidate;
    }finally{if($temporary!==null&&is_file($temporary))@unlink($temporary);flock($lock,LOCK_UN);fclose($lock);}
}

/** This runs only for administration/update requests, never for learner pages. */
function maintenance_release_matches_installation(string $root,array $manifest): bool
{
    if(maintenance_installed_version($root)!==$manifest['version'])return false;
    $installed=maintenance_installed_manifest($root);
    if(!$installed||$installed['version']!==$manifest['version']||$installed['files']!=$manifest['files']
        ||$installed['database_version']!==$manifest['database_version']||$installed['messaging_database_version']!==$manifest['messaging_database_version'])return false;
    $preserveVendor=in_array('vendor/',$manifest['preserve_on_update'],true);
    foreach($manifest['files'] as $path=>$hash){
        if(maintenance_preserved_external_path($path,$preserveVendor))continue;
        $target=rtrim($root,'/').'/'.$path;
        if(is_link($target)||!is_file($target)||!hash_equals($hash,(string)@hash_file('sha256',$target)))return false;
    }
    return true;
}

function maintenance_release_status(string $root,bool $refresh=false,?callable $download=null): array
{
    $download??='maintenance_http_get';
    $installed=maintenance_installed_version($root);$installedManifest=maintenance_installed_manifest($root);
    $cached=maintenance_read_release_cache($root);
    if($refresh||!$cached||$cached['checked_at']<time()-LIIKE_RELEASE_CACHE_SECONDS||$cached['checked_at']>time()+60){
        try{$candidate=['format'=>2,'checked_at'=>time(),'manifest'=>maintenance_latest_manifest($download),'error'=>null];}
        catch(Throwable $exception){$candidate=['format'=>2,'checked_at'=>time(),'manifest'=>null,'error'=>$exception->getMessage()];}
        $cached=maintenance_store_release_cache($root,$candidate);
    }
    $manifest=is_array($cached['manifest']??null)?$cached['manifest']:null;$latest=(string)($manifest['version']??'');
    $versioned=$installed!=='non versionnée';$comparison=$latest!==''&&$versioned?maintenance_compare_versions($latest,$installed):null;
    $repair=$comparison===0&&!maintenance_release_matches_installation($root,$manifest);
    $available=$latest!==''&&(!$versioned||$comparison>0||$repair);
    $current=$comparison===0&&!$repair&&empty($cached['error']);
    return ['installed'=>$installed,'latest'=>$latest?:null,'installed_database_version'=>(int)($installedManifest['database_version']??0),'installed_database_release_version'=>$installedManifest['database_release_version']??null,'database_version'=>(int)($manifest['database_version']??0),'database_release_version'=>$manifest['database_release_version']??null,'checked_at'=>(int)($cached['checked_at']??0),'manifest'=>$manifest,'error'=>$cached['error']??null,'available'=>$available,'current'=>$current,'repair_needed'=>$repair,'ahead'=>$comparison!==null&&$comparison<0,'writable'=>is_writable($root)&&is_writable(rtrim($root,'/').'/storage')];
}

/** The button's version and commit remain usable even if main moves meanwhile. */
function maintenance_selected_manifest(string $version,string $commit,?callable $download=null): array
{
    $manifest=maintenance_commit_manifest($commit,$download??'maintenance_http_get')['manifest'];
    if($version===''||!hash_equals($version,$manifest['version']))throw new UpdateException('La version sélectionnée ne correspond pas à la publication. Vérifiez à nouveau les mises à jour.');
    return $manifest;
}

function maintenance_remove_tree(string $path): void
{
    if(!file_exists($path)&&!is_link($path))return;
    if(is_link($path)||is_file($path)){@unlink($path);return;}
    $iterator=new FilesystemIterator($path,FilesystemIterator::SKIP_DOTS);
    foreach($iterator as $item)maintenance_remove_tree($item->getPathname());
    @rmdir($path);
}

function maintenance_copy_file_atomic(string $source,string $destination): void
{
    $directory=dirname($destination);if(!is_dir($directory)&&!mkdir($directory,0775,true)&&!is_dir($directory))throw new UpdateException('Impossible de créer un dossier de la mise à jour.');
    $temporary=$destination.'.updating-'.bin2hex(random_bytes(5));
    if(!copy($source,$temporary)){@unlink($temporary);throw new UpdateException('Impossible de préparer un fichier de la mise à jour.');}
    @chmod($temporary,fileperms($source)&0777);
    if(!rename($temporary,$destination)){@unlink($temporary);throw new UpdateException('Impossible de remplacer un fichier de l’application.');}
    maintenance_invalidate_code($destination);
}

function maintenance_invalidate_code(string $path): void
{
    clearstatcache(true,$path);
    if(str_ends_with($path,'.php')&&function_exists('opcache_invalidate'))@opcache_invalidate($path,true);
}

function maintenance_extract_verified_release(string $archive,string $destination,array $manifest,string $manifestRaw): string
{
    if(!class_exists('PharData'))throw new UpdateException('L’extension PHP Phar est requise pour installer une mise à jour.');
    $tar=preg_replace('/\.gz$/','',$archive)?:($archive.'.tar');
    try{$compressed=new PharData($archive);$compressed->decompress();$phar=new PharData($tar);$phar->extractTo($destination,null,true);}catch(Throwable $exception){throw new UpdateException('L’archive de mise à jour ne peut pas être extraite : '.$exception->getMessage());}
    $entries=array_values(array_filter(scandir($destination)?:[],static fn(string $entry):bool=>$entry!=='.'&&$entry!=='..'));
    if(count($entries)!==1||!is_dir($destination.'/'.$entries[0]))throw new UpdateException('L’archive de mise à jour possède une structure inattendue.');
    $releaseRoot=$destination.'/'.$entries[0];$actual=[];
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($releaseRoot,FilesystemIterator::SKIP_DOTS));
    foreach($iterator as $item){
        if($item->isLink())throw new UpdateException('Les liens symboliques sont interdits dans une mise à jour.');
        if(!$item->isFile())continue;$relative=str_replace('\\','/',substr($item->getPathname(),strlen($releaseRoot)+1));$actual[]=$relative;
    }
    sort($actual);$expected=array_keys($manifest['files']);$expected[]='RELEASE.json';sort($expected);
    if($actual!==$expected)throw new UpdateException('Le contenu de l’archive ne correspond pas au manifeste publié.');
    foreach($manifest['files'] as $relative=>$hash)if(!hash_equals($hash,hash_file('sha256',$releaseRoot.'/'.$relative)))throw new UpdateException('L’empreinte du fichier '.$relative.' est invalide.');
    $archiveManifest=(string)file_get_contents($releaseRoot.'/RELEASE.json');
    try{$decoded=json_decode($archiveManifest,true,512,JSON_THROW_ON_ERROR);$validated=maintenance_validate_manifest($decoded);}catch(Throwable){throw new UpdateException('Le manifeste inclus dans l’archive est invalide.');}
    if($validated['messaging_database_version']!==$manifest['messaging_database_version']||$validated['version']!==$manifest['version']||$validated['database_version']!==$manifest['database_version']||$validated['database_release_version']!==$manifest['database_release_version']||$validated['preserve_on_update']!==$manifest['preserve_on_update']||$validated['files']!==$manifest['files'])throw new UpdateException('Le manifeste et l’archive ne désignent pas la même publication.');
    return $releaseRoot;
}

function maintenance_backup_database(PDO $pdo,string $destination): void
{
    $quoted=$pdo->quote($destination);$pdo->exec('VACUUM INTO '.$quoted);
    if(!is_file($destination)||filesize($destination)===0)throw new UpdateException('La sauvegarde de la base de données a échoué.');
}

function maintenance_cleanup_failure(string $operation,string $path,string $message): never
{
    error_log('liike maintenance cleanup: '.json_encode(['operation'=>$operation,'path'=>$path,'error'=>error_get_last()['message']??null],JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE));
    throw new UpdateException($message);
}

/** Brief lock contention should not require a second click; long operations remain protected. */
function maintenance_cleanup_lock(string $path,string $busyMessage): mixed
{
    $handle=@fopen($path,'c+');
    if(!$handle)maintenance_cleanup_failure('open-lock',$path,$busyMessage);
    $deadline=hrtime(true)+500_000_000;
    do{
        $wouldBlock=0;
        if(@flock($handle,LOCK_EX|LOCK_NB,$wouldBlock))return $handle;
        if(!$wouldBlock){fclose($handle);maintenance_cleanup_failure('lock',$path,$busyMessage);}
        if(hrtime(true)>=$deadline)break;
        usleep(20_000);
    }while(true);
    fclose($handle);
    throw new UpdateException($busyMessage);
}

/** Enumerate first: removing entries while iterating can skip files on some hosts. */
function maintenance_cleanup_children(string $path,array &$result,array $preserve=[]): void
{
    $entries=@scandir($path,SCANDIR_SORT_NONE);
    if($entries===false){
        clearstatcache(true,$path);
        if(!file_exists($path)&&!is_link($path))return;
        maintenance_cleanup_failure('list',$path,'Impossible de lire un ancien dossier de maintenance.');
    }
    foreach($entries as $entry){
        if($entry==='.'||$entry==='..'||in_array($entry,$preserve,true))continue;
        maintenance_cleanup_entry($path.'/'.$entry,$result);
    }
}

function maintenance_cleanup_entry(string $path,array &$result): void
{
    clearstatcache(true,$path);
    if(is_link($path)||is_file($path)){
        // A link's target is neither deleted nor included in the freed-byte count.
        $size=is_link($path)?0:(int)(@filesize($path)?:0);
        if(!@unlink($path)){
            clearstatcache(true,$path);
            if(!file_exists($path)&&!is_link($path))return;
            maintenance_cleanup_failure('unlink',$path,'Impossible de supprimer un ancien fichier de maintenance.');
        }
        $result['files']++;$result['bytes']+=$size;return;
    }
    if(!is_dir($path))return;
    maintenance_cleanup_children($path,$result);
    if(!@rmdir($path)){
        clearstatcache(true,$path);
        if(!file_exists($path)&&!is_link($path))return;
        maintenance_cleanup_failure('rmdir',$path,'Impossible de supprimer un ancien dossier de maintenance.');
    }
    $result['directories']++;
}

function maintenance_cleanup_storage(string $root): array
{
    $storage=rtrim($root,'/').'/storage';
    if(!is_dir($storage)||!is_writable($storage))throw new UpdateException('Le dossier de stockage doit être accessible en écriture.');
    $updates=$storage.'/updates';
    if(!is_dir($updates)&&!mkdir($updates,0775,true)&&!is_dir($updates))throw new UpdateException('Le dossier des mises à jour ne peut pas être créé.');
    if(is_link($updates))throw new UpdateException('Le dossier des mises à jour ne peut pas être un lien symbolique.');
    $updateLock=maintenance_cleanup_lock($updates.'/update.lock','Une mise à jour est en cours : le nettoyage est momentanément indisponible.');
    $migrationLock=null;$result=['files'=>0,'directories'=>0,'bytes'=>0];
    try{
        $migrationLock=maintenance_cleanup_lock($storage.'/apr.sqlite.migration.lock','Une migration de la base est en cours : le nettoyage est momentanément indisponible.');
        $backups=$storage.'/backups';
        if(is_link($backups))throw new UpdateException('Le dossier des sauvegardes ne peut pas être un lien symbolique.');
        if(is_dir($backups))maintenance_cleanup_children($backups,$result);
        maintenance_cleanup_children($updates,$result,['update.lock']);
        return $result;
    }finally{
        if(is_resource($migrationLock)){flock($migrationLock,LOCK_UN);fclose($migrationLock);}
        flock($updateLock,LOCK_UN);fclose($updateLock);
    }
}

function maintenance_format_bytes(int $bytes): string
{
    if($bytes<1024)return $bytes.' o';
    if($bytes<1024*1024)return number_format($bytes/1024,1,',','').' Ko';
    if($bytes<1024*1024*1024)return number_format($bytes/(1024*1024),1,',','').' Mo';
    return number_format($bytes/(1024*1024*1024),1,',','').' Go';
}

/** Compare actual installed contents: an old manifest alone cannot detect local edits or missing files. */
function maintenance_file_changes(string $root,string $releaseRoot,array $manifest,?array $installed): array
{
    $preserveVendor=in_array('vendor/',$manifest['preserve_on_update'],true);
    $hashes=$manifest['files'];$hashes['RELEASE.json']=hash_file('sha256',$releaseRoot.'/RELEASE.json');
    $changes=['write'=>[],'remove'=>[],'backup'=>[],'added'=>0,'unchanged'=>0,'backup_bytes'=>0];
    foreach($hashes as $relative=>$expected){
        if(maintenance_preserved_external_path($relative,$preserveVendor))continue;
        $target=$root.'/'.$relative;
        if(is_link($target)||(file_exists($target)&&!is_file($target)))throw new UpdateException('Impossible de remplacer un fichier de l’application.');
        if(is_file($target)){
            $actual=hash_file('sha256',$target);
            if($actual===false)throw new UpdateException('La sauvegarde du code a échoué.');
            if(hash_equals($expected,$actual)){$changes['unchanged']++;continue;}
            $changes['backup'][]=$relative;$changes['backup_bytes']+=(int)filesize($target);
        }else $changes['added']++;
        $changes['write'][]=$relative;
    }
    foreach(array_diff(array_keys($installed['files']??[]),array_keys($manifest['files'])) as $relative){
        if(maintenance_preserved_external_path($relative,$preserveVendor)||!maintenance_safe_release_path($relative))continue;
        $target=$root.'/'.$relative;
        if(is_link($target))throw new UpdateException('Impossible de remplacer un fichier de l’application.');
        if(!is_file($target))continue;
        $changes['remove'][]=$relative;$changes['backup'][]=$relative;$changes['backup_bytes']+=(int)filesize($target);
    }
    return $changes;
}

function maintenance_apply_release(PDO $pdo,string $root,array $manifest,?callable $download=null): array
{
    $download??='maintenance_http_get';
    $manifest=maintenance_validate_manifest($manifest);$root=rtrim($root,'/');$storage=$root.'/storage';
    $commit=(string)($manifest['source_commit']??'');maintenance_commit_url($commit);
    if(!is_writable($root)||!is_writable($storage))throw new UpdateException('Les dossiers de l’application et de stockage doivent être inscriptibles.');
    $updates=$storage.'/updates';if(!is_dir($updates)&&!mkdir($updates,0775,true)&&!is_dir($updates))throw new UpdateException('Le dossier des mises à jour ne peut pas être créé.');
    $lockHandle=fopen($updates.'/update.lock','c+');if(!$lockHandle||!flock($lockHandle,LOCK_EX|LOCK_NB))throw new UpdateException('Une autre mise à jour est déjà en cours.');
    $work=$updates.'/work-'.bin2hex(random_bytes(6));$backup=$updates.'/backup-'.date('Ymd-His').'-'.$manifest['version'].'-'.bin2hex(random_bytes(3));$archive=$work.'/release.tar.gz';$extract=$work.'/extract';$touched=[];$messagingChanged=false;$databaseChanged=false;
    try{
        $installedVersion=maintenance_installed_version($root);
        if($installedVersion!=='non versionnée'&&maintenance_compare_versions($installedVersion,$manifest['version'])>0)throw new UpdateException('Une version plus récente est déjà installée. Rechargez l’administration.');
        if(maintenance_release_matches_installation($root,$manifest)){
            flock($lockHandle,LOCK_UN);fclose($lockHandle);
            return ['version'=>$manifest['version'],'already_installed'=>true,'backup'=>null,'files'=>['written'=>0,'added'=>0,'removed'=>0,'unchanged'=>count($manifest['files']),'backed_up'=>0,'backup_bytes'=>0]];
        }
        mkdir($work,0775,true);mkdir($extract,0775,true);mkdir($backup,0775,true);
        $document=maintenance_commit_manifest($commit,$download);$manifestRaw=$document['raw'];$fresh=$document['manifest'];
        if($fresh['messaging_database_version']!==$manifest['messaging_database_version']||$fresh['version']!==$manifest['version']||$fresh['database_version']!==$manifest['database_version']||$fresh['database_release_version']!==$manifest['database_release_version']||$fresh['preserve_on_update']!==$manifest['preserve_on_update']||$fresh['files']!==$manifest['files'])throw new UpdateException('Une nouvelle publication est apparue : vérifiez à nouveau la version disponible.');
        file_put_contents($archive,$download(maintenance_commit_url($commit,true),80_000_000,45));
        $releaseRoot=maintenance_extract_verified_release($archive,$extract,$manifest,$manifestRaw);
        $schemaSql=(string)file_get_contents($releaseRoot.'/database/schema.sql');
        if(!preg_match('/PRAGMA\s+user_version\s*=\s*(\d+)\s*;/i',$schemaSql,$schemaVersion)||((int)$schemaVersion[1])!==(int)$manifest['database_version'])throw new UpdateException('La version de base du schéma ne correspond pas au manifeste Git.');
        try{$databaseCompatibility=database_compatibility_contract($releaseRoot.'/database/compatibility.php');database_plan_packaged_migrations($pdo,$releaseRoot.'/database/migrations',(int)$manifest['database_version']);}catch(Throwable $exception){throw new UpdateException('La chaîne de migrations Git est incomplète : '.$exception->getMessage(),0,$exception);}
        maintenance_messaging_plan($root,$releaseRoot,(int)$manifest['messaging_database_version']);
        maintenance_backup_database($pdo,$backup.'/apr.sqlite');
        foreach(['adaptive.sqlite','forms.sqlite','todo.sqlite'] as $sidecar)if(is_file($storage.'/'.$sidecar)){
            $sidecarDb=new PDO('sqlite:'.$storage.'/'.$sidecar);$sidecarDb->exec('PRAGMA busy_timeout=10000');
            maintenance_backup_database($sidecarDb,$backup.'/'.$sidecar);$sidecarDb=null;
        }
        $oldManifest=maintenance_installed_manifest($root);$oldFiles=array_keys($oldManifest['files']??[]);
        $changes=maintenance_file_changes($root,$releaseRoot,$manifest,$oldManifest);
        foreach($changes['backup'] as $relative)maintenance_copy_file_atomic($root.'/'.$relative,$backup.'/code/'.$relative);
        if(file_put_contents($backup.'/previous-files.json',json_encode($oldFiles,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))===false
            ||file_put_contents($backup.'/file-changes.json',json_encode(['format'=>1]+$changes,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR))===false)throw new UpdateException('La sauvegarde du code a échoué.');
        file_put_contents($storage.'/maintenance.flag',(string)time());
        // Publish VERSION/RELEASE.json only after code and migrations have succeeded.
        foreach(array_diff($changes['write'],['VERSION','RELEASE.json']) as $relative){$touched[]=$relative;maintenance_copy_file_atomic($releaseRoot.'/'.$relative,$root.'/'.$relative);}
        foreach($changes['remove'] as $relative){$touched[]=$relative;if(!unlink($root.'/'.$relative))throw new UpdateException('Impossible de remplacer un fichier de l’application.');maintenance_invalidate_code($root.'/'.$relative);}
        $messagingChanged=maintenance_messaging_update($root,$releaseRoot,(int)$manifest['messaging_database_version'],$backup);
        try{$databaseUpdate=database_apply_packaged_migrations($pdo,$releaseRoot.'/database/migrations',(int)$manifest['database_version'],$databaseCompatibility);}catch(Throwable $exception){throw new UpdateException('La migration automatique de la base a échoué : '.$exception->getMessage(),0,$exception);}
        $databaseChanged=true;
        foreach(['RELEASE.json','VERSION'] as $relative)if(in_array($relative,$changes['write'],true)){$touched[]=$relative;maintenance_copy_file_atomic($releaseRoot.'/'.$relative,$root.'/'.$relative);}
        if(!maintenance_release_matches_installation($root,$manifest))throw new UpdateException('Les fichiers installés ne correspondent pas à la publication vérifiée.');
        maintenance_store_release_cache($root,['format'=>2,'checked_at'=>time(),'manifest'=>$manifest,'error'=>null]);
        @unlink($storage.'/maintenance.flag');maintenance_remove_tree($work);flock($lockHandle,LOCK_UN);fclose($lockHandle);
        return ['version'=>$manifest['version'],'already_installed'=>false,'database'=>$databaseUpdate,'backup'=>$backup,'files'=>['written'=>count($changes['write']),'added'=>$changes['added'],'removed'=>count($changes['remove']),'unchanged'=>$changes['unchanged'],'backed_up'=>count($changes['backup']),'backup_bytes'=>$changes['backup_bytes']]];
    }catch(Throwable $exception){
        foreach(array_reverse($touched) as $relative){$saved=$backup.'/code/'.$relative;$target=$root.'/'.$relative;if(is_file($saved))maintenance_copy_file_atomic($saved,$target);elseif(is_file($target)){@unlink($target);maintenance_invalidate_code($target);}}
        if($databaseChanged&&is_file($backup.'/apr.sqlite')){
            $saved=new SQLite3($backup.'/apr.sqlite',SQLITE3_OPEN_READONLY);$target=new SQLite3($storage.'/apr.sqlite');$target->busyTimeout(5000);
            if(!$saved->backup($target)){$target->close();$saved->close();throw new UpdateException('Restauration de la base impossible. Maintenance conservée.');}
            $target->close();$saved->close();
        }
        if($messagingChanged&&is_file($backup.'/messaging.sqlite')){
            // SQLite backup API also handles existing WAL connections safely.
            $saved=new SQLite3($backup.'/messaging.sqlite',SQLITE3_OPEN_READONLY);$target=new SQLite3($storage.'/messaging.sqlite');$target->busyTimeout(5000);
            if(!$saved->backup($target)){ $target->close();$saved->close();throw new UpdateException('Restauration de la messagerie impossible. Maintenance conservée.'); }
            $target->close();$saved->close();
        }
        @unlink($storage.'/maintenance.flag');maintenance_remove_tree($work);if(is_resource($lockHandle)){flock($lockHandle,LOCK_UN);fclose($lockHandle);}throw $exception instanceof UpdateException?$exception:new UpdateException('La mise à jour a échoué : '.$exception->getMessage());
    }
}

/** Separate schema planning supports messaging-only upgrades and refuses downgrades. */
function maintenance_messaging_plan(string $root,string $releaseRoot,int $version): array
{
    $path=$root.'/storage/messaging.sqlite';
    $p=new PDO(is_file($path)?'sqlite:'.$path:'sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    return database_plan_packaged_migrations($p,$releaseRoot.'/database/messaging/migrations',$version);
}
function maintenance_messaging_update(string $root,string $releaseRoot,int $version,string $backup): bool
{
    if(!$version)return false;
    $path=$root.'/storage/messaging.sqlite';
    $lock=fopen($path.'.migration.lock','c+');if(!$lock||!flock($lock,LOCK_EX))throw new UpdateException('Messaging migration lock unavailable');
    try{
        $p=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$p->exec('PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON; PRAGMA secure_delete=ON');
        $plan=database_plan_packaged_migrations($p,$releaseRoot.'/database/messaging/migrations',$version);
        if(!$plan['pending'])return false;
        if(!class_exists('SQLite3'))throw new UpdateException('SQLite3 extension required for messaging update recovery');
        maintenance_backup_database($p,$backup.'/messaging.sqlite');
        database_apply_packaged_migrations($p,$releaseRoot.'/database/messaging/migrations',$version);
        $p->exec('PRAGMA journal_mode=WAL');return true;
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
