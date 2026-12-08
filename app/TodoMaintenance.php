<?php
declare(strict_types=1);
require_once __DIR__.'/TodoLists.php';

function todo_prune(PDO $core,TodoLists $store,bool $force=false): array
{
    require_once __DIR__.'/Qcm.php'; // The scheduled CLI purge does not load the page renderer.
    $db=$store->db;$timeout=(int)$db->query('PRAGMA busy_timeout')->fetchColumn();$db->exec('PRAGMA busy_timeout='.($force?1000:0));$writing=false;$count=0;
    try{
        $db->exec('BEGIN IMMEDIATE');$writing=true;
        $cursor=$force?0:(int)$db->query("SELECT value FROM todo_maintenance WHERE name='cursor'")->fetchColumn();
        do{
            $q=$db->prepare('SELECT * FROM todo_lists WHERE id>? ORDER BY id LIMIT 200');$q->execute([$cursor]);$rows=$q->fetchAll();
            $definitions=[];
            foreach($rows as $row){
                $cursor=(int)$row['id'];
                $q=$core->prepare('SELECT 1 FROM users WHERE id=?');$q->execute([$row['user_id']]);$keep=(bool)$q->fetchColumn()||((int)$row['user_id']===0&&str_starts_with($row['scope'],'shared:'));
                if($row['item_id']){$q=$core->prepare('SELECT * FROM pathway_items WHERE id=?');$q->execute([$row['item_id']]);$item=$q->fetch(PDO::FETCH_ASSOC);$keep=$keep&&$item&&$row['scope']===TodoLists::scope($item);}
                if(!array_key_exists($row['block_id'],$definitions)){
                    $q=$core->prepare("SELECT body FROM page_blocks WHERE id=? AND type='markdown'");$q->execute([$row['block_id']]);$body=$q->fetchColumn();$sections=$body===false?[]:Qcm::sections($body);
                    $definitions[$row['block_id']]=[];
                    foreach($sections as $section)if($section['type']==='todo'){
                        if(!$section['valid']){$definitions[$row['block_id']]=null;break;}
                        $definitions[$row['block_id']][$section['key']]=$section;
                    }
                }
                $definition=$definitions[$row['block_id']];
                if($definition!==null)$keep=$keep&&isset($definition[$row['list_key']]);
                if(!$keep){$db->prepare('DELETE FROM todo_lists WHERE id=?')->execute([$row['id']]);$count++;continue;}
                if($definition===null)continue; // Preserve work while an author fixes an incomplete block.
                $keys=array_keys($definition[$row['list_key']]['tasks']);
                $db->prepare('DELETE FROM todo_tasks WHERE list_id=? AND task_key NOT IN ('.implode(',',array_fill(0,count($keys),'?')).')')->execute([$row['id'],...$keys]);
            }
        }while($force&&count($rows)===200);
        if(count($rows)<200)$cursor=0;
        $db->prepare("INSERT INTO todo_maintenance VALUES('cursor',?) ON CONFLICT(name) DO UPDATE SET value=excluded.value")->execute([$cursor]);
        $readCursor=$force?0:(int)$db->query("SELECT value FROM todo_maintenance WHERE name='read_cursor'")->fetchColumn();
        do{
            $q=$db->prepare('SELECT rowid AS cursor,* FROM todo_reads WHERE rowid>? ORDER BY rowid LIMIT 200');$q->execute([$readCursor]);$reads=$q->fetchAll();
            foreach($reads as $read){
                $readCursor=(int)$read['cursor'];
                foreach(['user_id'=>'users','block_id'=>'page_blocks','item_id'=>'pathway_items'] as $field=>$table){
                    $q=$core->prepare('SELECT 1 FROM '.$table.' WHERE id=?');$q->execute([$read[$field]]);
                    if(!$q->fetchColumn()){$db->prepare('DELETE FROM todo_reads WHERE token=?')->execute([$read['token']]);break;}
                }
            }
        }while($force&&count($reads)===200);
        if(count($reads)<200)$readCursor=0;
        $db->prepare("INSERT INTO todo_maintenance VALUES('read_cursor',?) ON CONFLICT(name) DO UPDATE SET value=excluded.value")->execute([$readCursor]);
        $db->exec('COMMIT');$writing=false;$db->query('PRAGMA incremental_vacuum(64)')->fetchAll();
        if($force)$db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        return ['todo_lists'=>$count];
    }catch(Throwable $e){if($writing)$db->exec('ROLLBACK');throw $e;}
    finally{$db->exec('PRAGMA busy_timeout='.$timeout);}
}
function todo_housekeeping(PDO $core,bool $force=false): array
{
    $file='';foreach($core->query('PRAGMA database_list') as $row)if($row['name']==='main')$file=$row['file'];
    if($file===''||!is_file(dirname($file).'/todo.sqlite'))return [];
    $db=new PDO('sqlite:'.dirname($file).'/todo.sqlite');
    if((int)$db->query('PRAGMA user_version')->fetchColumn()!==TodoLists::SCHEMA_VERSION)return [];
    return todo_prune($core,new TodoLists($db),$force);
}
