<?php
declare(strict_types=1);
require_once __DIR__.'/QuestionnaireForms.php';

/** No age-based deletion of submitted answers. Remove only permanently deleted LMS records. */
function questionnaire_forms_prune(PDO $core,QuestionnaireForms $store,bool $force=false): array
{
    $db=$store->db;$count=0;$timeout=(int)$db->query('PRAGMA busy_timeout')->fetchColumn();
    $db->exec('PRAGMA busy_timeout='.($force?1000:0));$writing=false;
    try{
        $db->exec('BEGIN IMMEDIATE');$writing=true;
        $cursor=$force?0:(int)$db->query("SELECT value FROM form_maintenance WHERE name='cursor'")->fetchColumn();
        do{
            $q=$db->prepare('SELECT r.id,r.user_id,r.item_id,v.page_id FROM form_responses r JOIN form_versions v ON v.id=r.version_id WHERE r.id>? ORDER BY r.id LIMIT 500');$q->execute([$cursor]);$rows=$q->fetchAll();
            if(!$rows)break;$cursor=(int)end($rows)['id'];$keep=[];
            foreach(['user_id'=>'users','item_id'=>'pathway_items','page_id'=>'pages'] as $field=>$table){
                $ids=array_values(array_unique(array_filter(array_column($rows,$field))));$keep[$field]=[];
                foreach(array_chunk($ids,400) as $batch){$q=$core->prepare('SELECT id FROM '.$table.' WHERE id IN ('.implode(',',array_fill(0,count($batch),'?')).')');$q->execute($batch);foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id)$keep[$field][(int)$id]=true;}
            }
            $delete=$db->prepare('DELETE FROM form_responses WHERE id=?');
            foreach($rows as $row){foreach($keep as $field=>$ids)if($row[$field]!==null&&!isset($ids[(int)$row[$field]])){$delete->execute([$row['id']]);$count+=$delete->rowCount();break;}}
        }while($force&&count($rows)===500);
        if(count($rows)<500)$cursor=0;
        $db->prepare("INSERT INTO form_maintenance VALUES('cursor',?) ON CONFLICT(name) DO UPDATE SET value=excluded.value")->execute([$cursor]);
        $db->exec('DELETE FROM form_versions WHERE NOT EXISTS(SELECT 1 FROM form_responses WHERE version_id=form_versions.id)');
        $db->prepare('DELETE FROM form_submission_events WHERE accepted_at<=?')->execute([time()-86400]);
        $db->exec('COMMIT');$writing=false;
        $db->query('PRAGMA incremental_vacuum(64)')->fetchAll();
        if($force)$db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        return ['form_responses'=>$count];
    }catch(Throwable $e){if($writing)$db->exec('ROLLBACK');throw $e;}
    finally{$db->exec('PRAGMA busy_timeout='.$timeout);}
}
function questionnaire_forms_housekeeping(PDO $core,bool $force=false): array
{
    $file='';foreach($core->query('PRAGMA database_list') as $row)if($row['name']==='main')$file=$row['file'];
    if($file===''||!is_file(dirname($file).'/forms.sqlite'))return [];
    $db=new PDO('sqlite:'.dirname($file).'/forms.sqlite');
    // Background cleanup never creates or migrates a database.
    if((int)$db->query('PRAGMA user_version')->fetchColumn()!==QuestionnaireForms::SCHEMA_VERSION)return [];
    return questionnaire_forms_prune($core,new QuestionnaireForms($db),$force);
}
