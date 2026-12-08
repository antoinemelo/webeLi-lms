<?php
declare(strict_types=1);

/** Personal checklist state. Definitions remain in the page, never copied per learner. */
final class TodoLists
{
    public const SCHEMA_VERSION=2;
    public const DATES=['start','reminder','milestone'];

    public static function date(string $value): ?string
    {
        foreach(['Y-m-d','d.m.Y','d/m/Y'] as $format){
            $date=DateTimeImmutable::createFromFormat('!'.$format,$value);
            $errors=DateTimeImmutable::getLastErrors();
            if($date&&(!$errors||(!$errors['warning_count']&&!$errors['error_count']))&&$date->format($format)===$value)return $date->format('Y-m-d');
        }
        return null;
    }

    private static function metadata(string $text,int $line,array &$errors): array
    {
        $dates=array_fill_keys(self::DATES,null);
        foreach(['start'=>['(#',')'],'reminder'=>['[#',']'],'milestone'=>['{#','}']] as $key=>[$open,$close]){
            $pattern='/'.preg_quote($open,'/').'([^'.preg_quote($close,'/').']*)'.preg_quote($close,'/').'/u';
            preg_match_all($pattern,$text,$matches);
            if(count($matches[0])>1)$errors[]=['line'=>$line,'message'=>'Indiquez chaque date une seule fois par titre ou tâche.'];
            foreach($matches[1] as $value){
                $date=self::date(trim($value));
                if($date===null)$errors[]=['line'=>$line,'message'=>'Date invalide : utilisez JJ.MM.AAAA, JJ/MM/AAAA ou AAAA-MM-JJ.'];
                else $dates[$key]=$date;
            }
            $text=preg_replace($pattern,'',$text)??$text;
            if(str_contains($text,$open))$errors[]=['line'=>$line,'message'=>'Marqueur de date incomplet : utilisez (#date), [#date] ou {#date}.'];
        }
        $duration=null;$responsible=null;$text=trim($text);
        while(preg_match('/^\((m|h|j|r)\)\[([^\]]*)\](?:\{([^}]*)\})?\s*/u',$text,$m)){
            if($m[1]==='r'){
                if($responsible!==null)$errors[]=['line'=>$line,'message'=>'Indiquez un seul responsable par tâche.'];
                $label=trim($m[2]);$login=trim($m[3]??'');
                if($label===''||mb_strlen($label)>120||($login!==''&&!preg_match('/^[\p{L}\p{N}_.-]{1,40}$/u',$login)))$errors[]=['line'=>$line,'message'=>'Utilisez (r)[Libellé]{identifiant de connexion}, sans espace dans l’identifiant.'];
                $responsible=['label'=>$label,'login'=>$login];
            }else{
                if($duration!==null)$errors[]=['line'=>$line,'message'=>'Indiquez une seule durée par titre ou tâche.'];
                $value=str_replace(',','.',trim($m[2]));$minutes=is_numeric($value)?(float)$value*(['m'=>1,'h'=>60,'j'=>1440][$m[1]]):0;
                if(!preg_match('/^\d+(?:\.\d{1,2})?$/D',$value)||$minutes<1||$minutes>525600||abs($minutes-round($minutes))>0.000001||isset($m[3]))$errors[]=['line'=>$line,'message'=>'Utilisez (m)[50], (h)[1.5] ou (j)[1], pour une durée positive correspondant à des minutes entières.'];
                $duration=['unit'=>$m[1],'value'=>$value,'minutes'=>(int)round($minutes)];
            }
            $text=substr($text,strlen($m[0]));
        }
        if(preg_match('/^\((?:m|h|j|r)\)/',$text))$errors[]=['line'=>$line,'message'=>'Paramètre incomplet : placez (m)[50] et (r)[Libellé]{identifiant} avant le texte.'];
        return [trim(preg_replace('/[ \t]+/u',' ',$text)??$text),$dates,$duration,$responsible];
    }

    public static function section(array $lines,int $startLine,int $index,bool $closed): array
    {
        $errors=[];$title='';$dates=array_fill_keys(self::DATES,null);$categoryDates=$dates;$tasks=[];$parts=[];$occurrences=[];
        foreach($lines as $i=>$line){
            $line=trim($line);if($line==='')continue;$number=$startLine+$i+1;
            if(preg_match('/^(#+)\s+(.+)$/u',$line,$m)){
                [$text,$metadata,$duration,$responsible]=self::metadata($m[2],$number,$errors);
                if($text===''||mb_strlen($text)>200)$errors[]=['line'=>$number,'message'=>'Une catégorie doit comporter de 1 à 200 caractères.'];
                $categoryDates=$metadata;$parts[]=['type'=>'heading','text'=>$text,'dates'=>$metadata,'duration'=>$duration];
                if($responsible!==null)$errors[]=['line'=>$number,'message'=>'Placez le responsable dans une tâche, après [ ].'];
                continue;
            }
            if(preg_match('/^\[([ xX])\]\s*(.+)$/u',$line,$m)){
                [$text,$metadata,$duration,$responsible]=self::metadata($m[2],$number,$errors);
                if($text===''||mb_strlen($text)>500)$errors[]=['line'=>$number,'message'=>'Une tâche doit comporter de 1 à 500 caractères.'];
                $identity=preg_replace('/\s+/u',' ',trim($text));$occurrence=$occurrences[$identity]??0;$occurrences[$identity]=$occurrence+1;
                $key=hash('sha256',$identity."\0".$occurrence);
                $ownDates=$metadata;
                foreach(self::DATES as $field)$metadata[$field]??=$categoryDates[$field];
                $tasks[$key]=['key'=>$key,'text'=>$text,'done'=>strtolower($m[1])==='x','dates'=>$metadata,'own_dates'=>$ownDates,'duration'=>$duration,'responsible'=>$responsible];
                if(!array_filter($metadata))$errors[]=['line'=>$number,'message'=>'Ajoutez au moins une date (#début), [#rappel] ou {#jalon} à la catégorie ou à cette tâche.'];
                if($metadata['start']!==null&&$metadata['milestone']!==null&&$metadata['start']>$metadata['milestone'])$errors[]=['line'=>$number,'message'=>'La date de début doit précéder ou correspondre au jalon.'];
                $parts[]=['type'=>'task','key'=>$key];continue;
            }
            $errors[]=['line'=>$number,'message'=>'Commencez une tâche par [ ] ou [x], sans tiret. Une ligne commençant par # définit une catégorie.'];
        }
        if(!$tasks)$errors[]=['line'=>$startLine,'message'=>'Ajoutez au moins une tâche commençant par [ ].'];
        if(count($tasks)>200)$errors[]=['line'=>$startLine,'message'=>'Une liste accepte au maximum 200 tâches.'];
        if(!$closed)$errors[]=['line'=>$startLine+count($lines),'message'=>'Il manque la ligne ::: à la fin de la liste de tâches.'];
        // Dates and task order do not identify the list or its checkboxes.
        $key=hash('sha256','todo:'.$index);
        return ['type'=>'todo','title'=>$title,'source'=>implode("\n",$lines),'index'=>$index,'key'=>$key,'dates'=>$dates,'tasks'=>$tasks,'parts'=>$parts,'valid'=>!$errors,'errors'=>$errors];
    }

    public static function fingerprint(array $section): string
    {
        return hash('sha256',json_encode([$section['key'],$section['parts'],$section['tasks']],JSON_THROW_ON_ERROR));
    }

    public function __construct(public readonly PDO $db)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
        $db->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000; PRAGMA secure_delete=ON');
        $version=(int)$db->query('PRAGMA user_version')->fetchColumn();
        if($version>self::SCHEMA_VERSION)throw new RuntimeException('Base des tâches plus récente que le programme.');
        if($version===self::SCHEMA_VERSION)return;
        if($version===1){
            $db->exec('BEGIN IMMEDIATE');
            try{
                if((int)$db->query('PRAGMA user_version')->fetchColumn()===1)$db->exec('ALTER TABLE todo_tasks ADD COLUMN revision INTEGER NOT NULL DEFAULT 0; ALTER TABLE todo_tasks ADD COLUMN mutation_id TEXT; PRAGMA user_version=2');
                $db->exec('COMMIT');return;
            }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
        }
        $db->exec('PRAGMA auto_vacuum=INCREMENTAL; BEGIN IMMEDIATE');
        try{
            $db->exec("CREATE TABLE IF NOT EXISTS todo_lists (
                id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER NOT NULL,block_id INTEGER NOT NULL,list_key TEXT NOT NULL,scope TEXT NOT NULL,item_id INTEGER,
                revision INTEGER NOT NULL DEFAULT 0,
                mutation_id TEXT,payload_hash TEXT,updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(user_id,block_id,list_key,scope));
                CREATE INDEX IF NOT EXISTS todo_lists_block ON todo_lists(block_id);
                CREATE TABLE IF NOT EXISTS todo_tasks (
                list_id INTEGER NOT NULL REFERENCES todo_lists(id) ON DELETE CASCADE,task_key TEXT NOT NULL,
                done INTEGER NOT NULL,revision INTEGER NOT NULL DEFAULT 0,mutation_id TEXT,
                PRIMARY KEY(list_id,task_key));
                CREATE TABLE IF NOT EXISTS todo_reads(token TEXT PRIMARY KEY,user_id INTEGER NOT NULL,block_id INTEGER NOT NULL,item_id INTEGER NOT NULL,read_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
                CREATE INDEX IF NOT EXISTS todo_reads_user ON todo_reads(user_id);
                CREATE TABLE IF NOT EXISTS todo_maintenance(name TEXT PRIMARY KEY,value INTEGER NOT NULL);
                PRAGMA user_version=2; COMMIT");
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }

    public static function store(PDO $core,bool $create=false): ?self
    {
        $file='';foreach($core->query('PRAGMA database_list') as $row)if($row['name']==='main')$file=$row['file'];
        if($file==='')return null;$path=dirname($file).'/todo.sqlite';
        if(!$create&&!is_file($path))return null;
        static $stores=[];
        if(!isset($stores[$path])){$db=new PDO('sqlite:'.$path);$db->exec('PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL');$stores[$path]=new self($db);}
        return $stores[$path];
    }

    /** Access is always checked through the live LMS, including revoked shares. */
    public static function context(PDO $core,int $blockId,int $index,int $itemId,string $share,?array $user): array
    {
        if(!$user||($user['account_status']??'')!=='active'||!empty($user['login_blocked_at']))throw new InvalidArgumentException('Connectez-vous pour enregistrer votre liste de tâches.');
        $q=$core->prepare("SELECT b.*,p.owner_id FROM page_blocks b JOIN pages p ON p.id=b.page_id WHERE b.id=? AND b.type='markdown'");$q->execute([$blockId]);$block=$q->fetch();
        if(!$block)throw new InvalidArgumentException('Liste de tâches inaccessible.');
        if($share!==''){
            if($itemId!==0)throw new InvalidArgumentException('Requête invalide.');
            $link=library_share_resolve($core,$share);library_share_require_mode($link,'external');
            if((int)$link['page_id']!==(int)$block['page_id'])throw new InvalidArgumentException('Liste de tâches inaccessible.');
        }elseif($itemId>0){
            if($user['role']==='student')$item=AdaptiveQcm::context($core,$itemId,(int)$user['id']);
            else{
                $q=$core->prepare('SELECT * FROM pathway_items WHERE id=?');$q->execute([$itemId]);$item=$q->fetch();
                if(!$item||!teacher_can_access_item($core,$itemId,(int)$user['id']))throw new InvalidArgumentException('Liste de tâches inaccessible.');
            }
            if((int)$item['page_id']!==(int)$block['page_id'])throw new InvalidArgumentException('Liste de tâches inaccessible.');
            $q=$core->prepare('SELECT teacher_id FROM courses WHERE id=? AND archived=0');$q->execute([$item['course_id']]);$teacherId=$q->fetchColumn();
            if($teacherId===false)throw new InvalidArgumentException('Liste de tâches inaccessible.');
            $sharing=library_page_sharing($core,[(int)$block['page_id']],(int)$teacherId);
            if(!empty($sharing[(int)$block['page_id']]['sharing_stopped']))throw new InvalidArgumentException('Liste de tâches inaccessible.');
        }elseif($user['role']!=='teacher'||!teacher_can_access_page($core,(int)$block['page_id'],(int)$user['id']))throw new InvalidArgumentException('Liste de tâches inaccessible.');
        foreach(Qcm::sections($block['body']) as $section)if($section['type']==='todo'&&$section['index']===$index&&$section['valid'])return ['user_id'=>(int)$user['id'],'block_id'=>$blockId,'section'=>$section,'item_id'=>$itemId?:null,'course_id'=>(int)($item['course_id']??0),'generation'=>(int)($item['todo_generation']??0),'shared'=>!empty($item['todo_shared']),'state_user_id'=>!empty($item['todo_shared'])?0:(int)$user['id'],'scope'=>$itemId>0?self::scope($item):($share!==''?'external':'page')];
        throw new InvalidArgumentException('Liste de tâches inaccessible.');
    }

    public static function scope(array $item): string
    {
        $generation=(int)($item['todo_generation']??0);
        return (!empty($item['todo_shared'])?'shared:':'item:').$item['id'].($generation>0?':g:'.$generation:'');
    }
    public static function emptyState(?array $ctx=null): array{return ['revision'=>0,'tasks'=>!empty($ctx['generation'])?array_fill_keys(array_keys($ctx['section']['tasks']),false):[],'task_revisions'=>[]];}
    private static function stateUser(array $ctx): int{return (int)($ctx['state_user_id']??$ctx['user_id']);}
    public function state(array $ctx): array
    {
        $q=$this->db->prepare('SELECT * FROM todo_lists WHERE user_id=? AND block_id=? AND list_key=? AND scope=?');$q->execute([self::stateUser($ctx),$ctx['block_id'],$ctx['section']['key'],$ctx['scope']]);$list=$q->fetch();
        if(!$list)return self::emptyState($ctx);
        $q=$this->db->prepare('SELECT task_key,done,revision FROM todo_tasks WHERE list_id=?');$q->execute([$list['id']]);$tasks=self::emptyState($ctx)['tasks'];$revisions=[];
        foreach($q as $task)if(isset($ctx['section']['tasks'][$task['task_key']])){$tasks[$task['task_key']]=(bool)$task['done'];$revisions[$task['task_key']]=(int)$task['revision'];}
        return ['revision'=>(int)$list['revision'],'tasks'=>$tasks,'task_revisions'=>$revisions];
    }
    public static function validate(array $section,array $input): array
    {
        if(!$section['valid'])throw new InvalidArgumentException('Liste de tâches à corriger.');
        $tasks=$input['tasks']??null;
        if(!is_array($tasks)||count($tasks)!==1||array_diff(array_keys($tasks),array_keys($section['tasks']))||!is_bool(reset($tasks)))throw new InvalidArgumentException('Tâches invalides.');
        return $tasks;
    }
    /** Atomic single-checkbox changes preserve simultaneous changes to other tasks. */
    public function save(array $ctx,array $input): array
    {
        if(!is_string($input['fingerprint']??null)||!hash_equals(self::fingerprint($ctx['section']),$input['fingerprint']))throw new DomainException('La liste a changé. Rechargez la page avant d’enregistrer.');
        $expected=$input['task_revision']??$input['revision']??null;
        if(!is_int($expected)||$expected<0||!is_string($input['mutation_id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$input['mutation_id']))throw new InvalidArgumentException('Requête invalide.');
        $clean=self::validate($ctx['section'],$input);$key=array_key_first($clean);$done=$clean[$key];$db=$this->db;$db->exec('BEGIN IMMEDIATE');
        try{
            $q=$db->prepare('INSERT OR IGNORE INTO todo_lists(user_id,block_id,list_key,scope,item_id) VALUES(?,?,?,?,?)');
            $q->execute([self::stateUser($ctx),$ctx['block_id'],$ctx['section']['key'],$ctx['scope'],$ctx['item_id']]);
            $q=$db->prepare('SELECT id,revision FROM todo_lists WHERE user_id=? AND block_id=? AND list_key=? AND scope=?');$q->execute([self::stateUser($ctx),$ctx['block_id'],$ctx['section']['key'],$ctx['scope']]);$list=$q->fetch();
            $q=$db->prepare('SELECT * FROM todo_tasks WHERE list_id=? AND task_key=?');$q->execute([$list['id'],$key]);$old=$q->fetch();
            if($old&&$old['mutation_id']===$input['mutation_id']&&(bool)$old['done']===$done){$state=$this->state($ctx);$db->exec('COMMIT');return $state;}
            if((int)($old['revision']??0)!==$expected)throw new DomainException('Cette tâche a été modifiée ailleurs. Son état actuel est affiché ; refaites votre choix si nécessaire.');
            $revision=(int)$list['revision']+1;
            $db->prepare('INSERT INTO todo_tasks(list_id,task_key,done,revision,mutation_id) VALUES(?,?,?,?,?) ON CONFLICT(list_id,task_key) DO UPDATE SET done=excluded.done,revision=excluded.revision,mutation_id=excluded.mutation_id')->execute([$list['id'],$key,(int)$done,$revision,$input['mutation_id']]);
            $db->prepare('UPDATE todo_lists SET revision=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$revision,$list['id']]);
            $state=$this->state($ctx);$db->exec('COMMIT');return $state;
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
}
