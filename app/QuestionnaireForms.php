<?php
declare(strict_types=1);
require_once __DIR__.'/RegistrationPolicy.php';

final class QuestionnaireFormRateLimit extends RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Limite temporaire des formulaires atteinte.');
    }
}

/** Forms deliberately keep answers, separately from grades and adaptive calibration. */
final class QuestionnaireForms
{
    public const SCHEMA_VERSION=3;
    public function __construct(public readonly PDO $db)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
        $db->exec('PRAGMA foreign_keys=ON; PRAGMA secure_delete=ON; PRAGMA busy_timeout=5000');
        $version=(int)$db->query('PRAGMA user_version')->fetchColumn();
        if($version>self::SCHEMA_VERSION)throw new RuntimeException('Base des formulaires plus récente que le programme.');
        if($version===self::SCHEMA_VERSION)return;
        if($version===0)$db->exec('PRAGMA auto_vacuum=INCREMENTAL');
        $db->exec('BEGIN IMMEDIATE');
        try{
            $db->exec("CREATE TABLE IF NOT EXISTS form_versions (
                id INTEGER PRIMARY KEY AUTOINCREMENT, page_id INTEGER NOT NULL, block_id INTEGER NOT NULL,
                form_index INTEGER NOT NULL, fingerprint TEXT NOT NULL, definition TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(block_id,form_index,fingerprint));
                CREATE TABLE IF NOT EXISTS form_responses (
                id INTEGER PRIMARY KEY AUTOINCREMENT, version_id INTEGER NOT NULL REFERENCES form_versions(id) ON DELETE CASCADE,
                block_id INTEGER NOT NULL, form_index INTEGER NOT NULL, scope TEXT NOT NULL, item_id INTEGER,
                respondent_key TEXT NOT NULL, user_id INTEGER, respondent_name TEXT, answers TEXT NOT NULL,
                submitted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, submission_ip TEXT,
                UNIQUE(block_id,form_index,scope,respondent_key));
                CREATE INDEX IF NOT EXISTS form_responses_version ON form_responses(version_id);
                CREATE INDEX IF NOT EXISTS form_responses_scope ON form_responses(scope,id);
                CREATE INDEX IF NOT EXISTS form_versions_page ON form_versions(page_id);
                CREATE TABLE IF NOT EXISTS form_maintenance (name TEXT PRIMARY KEY,value INTEGER NOT NULL);
                CREATE TABLE IF NOT EXISTS form_submission_events (ip_hash TEXT NOT NULL,accepted_at INTEGER NOT NULL);
                CREATE INDEX IF NOT EXISTS form_submission_events_time ON form_submission_events(accepted_at);
                CREATE INDEX IF NOT EXISTS form_submission_events_ip_time ON form_submission_events(ip_hash,accepted_at);
                ");
            $columns=$db->query('PRAGMA table_info(form_responses)')->fetchAll(PDO::FETCH_COLUMN,1);
            if(!in_array('submission_ip',$columns,true))$db->exec('ALTER TABLE form_responses ADD COLUMN submission_ip TEXT');
            $db->exec('PRAGMA user_version='.self::SCHEMA_VERSION);
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }

    public static function store(PDO $core,bool $create=true): ?self
    {
        $file='';foreach($core->query('PRAGMA database_list') as $row)if($row['name']==='main')$file=$row['file'];
        if($file==='')return null;
        $path=dirname($file).'/forms.sqlite';if(!$create&&!is_file($path))return null;
        static $stores=[];
        if(!isset($stores[$path])){
            $pdo=new PDO('sqlite:'.$path);$pdo->exec('PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL');
            $stores[$path]=new self($pdo);
        }
        return $stores[$path];
    }

    public static function parse(string $source): array
    {
        $types=['tc'=>'texte','tm'=>'majuscules','p'=>'paragraphe','@'=>'courriel','n'=>'nombre','d'=>'date','u'=>'unique','m'=>'multiple'];
        $questions=[];$current=null;$valid=true;
        foreach(explode("\n",$source) as $line){
            $line=trim($line);if($line==='')continue;
            if(preg_match('/^#\s+(.+)$/u',$line,$m)){
                if($current!==null)$questions[]=$current;
                $current=['title'=>trim($m[1]),'kind'=>'texte','required'=>true,'choices'=>[]];continue;
            }
            if($current===null){$valid=false;continue;}
            if(preg_match('/^\[(tc|tm|[p@ndum])\](\[f\])?$/u',$line,$m)){
                if(isset($current['typed'])){$valid=false;continue;}
                $current['typed']=true;$current['kind']=$types[$m[1]];$current['required']=empty($m[2]);continue;
            }
            if(preg_match('/^\[(?:-| |v|x)\]\s+(.+)$/u',$line,$m)){$current['choices'][]=trim($m[1]);continue;}
            $valid=false;
        }
        if($current!==null)$questions[]=$current;
        foreach($questions as &$q){
            if($q['choices']&&!isset($q['typed']))$q['kind']='unique';
            unset($q['typed']);
            $choice=in_array($q['kind'],['unique','multiple'],true);
            if(mb_strlen($q['title'])>1000||($choice?(count($q['choices'])<2||count($q['choices'])>30):count($q['choices'])>0))$valid=false;
            foreach($q['choices'] as $text)if(mb_strlen($text)>500)$valid=false;
            if(count(array_unique($q['choices']))!==count($q['choices']))$valid=false;
        }unset($q);
        return ['valid'=>$valid&&count($questions)>0&&count($questions)<=50,'questions'=>$questions];
    }

    public static function definition(array $section): array
    {
        return ['mode'=>$section['mode'],'title'=>$section['title']?:'Formulaire','questions'=>$section['questions']];
    }
    public static function fingerprint(array $section): string {return hash('sha256',json_encode(self::definition($section),JSON_THROW_ON_ERROR));}
    public static function hasForms(string $source): bool {foreach(Qcm::sections($source) as $s)if($s['type']==='form')return true;return false;}
    public static function hasNamed(array $blocks): bool {foreach($blocks as $b)if($b['type']==='markdown')foreach(Qcm::sections($b['body']) as $s)if($s['type']==='form'&&$s['mode']==='form_na')return true;return false;}

    /** Scope is server-derived: shared source content never pools colleagues' answers. */
    public static function context(PDO $core,int $blockId,int $index,int $itemId,string $shareToken,?array $user): array
    {
        if($itemId>0){
            if(!$user||$user['role']!=='student'||$user['account_status']!=='active')throw new InvalidArgumentException('Connexion apprenant nécessaire.');
            $item=AdaptiveQcm::context($core,$itemId,(int)$user['id']);$pageId=(int)$item['page_id'];$scope='item:'.$itemId;
        }else{
            $share=library_share_resolve($core,$shareToken);library_share_require_mode($share,'external');
            $pageId=(int)$share['page_id'];$scope='external:'.$pageId;
        }
        $q=$core->prepare("SELECT * FROM page_blocks WHERE id=? AND page_id=? AND type='markdown'");$q->execute([$blockId,$pageId]);$block=$q->fetch();
        if(!$block)throw new InvalidArgumentException('Formulaire introuvable.');
        foreach(Qcm::sections($block['body']) as $section){
            if($section['type']!=='form'||(int)$section['index']!==$index||!$section['valid'])continue;
            if($section['mode']==='form_na'&&(!$user||$user['account_status']!=='active'))throw new InvalidArgumentException('Ce formulaire nécessite une connexion.');
            return ['page_id'=>$pageId,'block_id'=>$blockId,'index'=>$index,'item_id'=>$itemId?:null,'scope'=>$scope,'section'=>$section];
        }
        throw new InvalidArgumentException('Formulaire introuvable ou incomplet.');
    }

    public static function respondent(array $context,?array $user,string $browserSecret): array
    {
        if($context['section']['mode']==='form_na'){
            if(!$user||$user['account_status']!=='active')throw new InvalidArgumentException('Connexion nécessaire.');
            return ['key'=>'user:'.(int)$user['id'],'id'=>(int)$user['id'],'name'=>$user['name']];
        }
        if(!preg_match('/^[a-f0-9]{64}$/D',$browserSecret))throw new InvalidArgumentException('Autorisez les cookies pour envoyer ce formulaire.');
        return ['key'=>hash('sha256',$context['scope'].':'.$context['block_id'].':'.$context['index'].':'.$browserSecret),'id'=>null,'name'=>null];
    }

    public static function validate(array $questions,array $input): array
    {
        if(count($input)>count($questions))throw new InvalidArgumentException('Réponses invalides.');
        $answers=[];
        foreach($questions as $i=>$q){
            $value=$input['q'.$i]??null;
            if(in_array($q['kind'],['unique','multiple'],true)){
                if($value===null)$value=[];
                if(!is_array($value)||count($value)>count($q['choices']))throw new InvalidArgumentException('Choix invalide.');
                $selected=[];
                foreach($value as $v){if(!is_string($v)||!ctype_digit($v)||!array_key_exists((int)$v,$q['choices'])||isset($selected[(int)$v]))throw new InvalidArgumentException('Choix invalide.');$selected[(int)$v]=true;}
                $value=array_keys($selected);sort($value);
                if(($q['kind']==='unique'&&count($value)>1)||($q['required']&&!$value))throw new InvalidArgumentException('Répondez aux questions obligatoires.');
            }else{
                if($value===null)$value='';
                if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||str_contains($value,"\0"))throw new InvalidArgumentException('Texte invalide.');
                $value=trim(str_replace(["\r\n","\r"],"\n",$value));
                if($q['kind']==='majuscules')$value=mb_strtoupper($value,'UTF-8');
                if(mb_strlen($value)>($q['kind']==='paragraphe'?4000:500))throw new InvalidArgumentException('Réponse trop longue.');
                if($value===''&&$q['required'])throw new InvalidArgumentException('Répondez aux questions obligatoires.');
                if($value!==''&&$q['kind']==='courriel'&&!filter_var($value,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Courriel invalide.');
                if($value!==''&&$q['kind']==='nombre'&&(!is_numeric(str_replace(',','.',$value))||!is_finite((float)str_replace(',','.',$value))))throw new InvalidArgumentException('Nombre invalide.');
                if($value!==''&&$q['kind']==='date'){$d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);if(!$d||$d->format('Y-m-d')!==$value)throw new InvalidArgumentException('Date invalide.');}
            }
            $answers[]=$value;
        }
        return $answers;
    }
    public function existing(array $ctx,array $person): ?array
    {
        $q=$this->db->prepare('SELECT id,submitted_at FROM form_responses WHERE block_id=? AND form_index=? AND scope=? AND respondent_key=?');
        $q->execute([$ctx['block_id'],$ctx['index'],$ctx['scope'],$person['key']]);return $q->fetch()?:null;
    }
    /** Only the address supplied by the web server is trusted; public proxy headers are ignored. */
    public static function connectionIp(array $server): ?string
    {
        $ip=$server['REMOTE_ADDR']??null;
        return is_string($ip)&&filter_var($ip,FILTER_VALIDATE_IP)!==false?inet_ntop(inet_pton($ip)):null;
    }
    /** Called inside the response transaction; successful anonymous external sends alone consume a quota. */
    private function reservePublicSubmission(?string $ip,int $now): void
    {
        $this->db->prepare('DELETE FROM form_submission_events WHERE accepted_at<=?')->execute([$now-86400]);
        $packed=$ip!==null?inet_pton($ip):false;
        // Like registrations, IPv6 privacy addresses share their /64 network budget.
        $hash=hash('sha256',$packed!==false&&strlen($packed)===16?bin2hex(substr($packed,0,8)):($ip??'unknown'));
        $retryAfter=0;
        foreach([[900,REGISTRATION_IP_ATTEMPTS_15_MINUTES,$hash],[3600,REGISTRATION_ACCEPTED_PER_HOUR,null],[86400,REGISTRATION_ACCEPTED_PER_DAY,null]] as [$window,$limit,$network]){
            $query=$this->db->prepare('SELECT COUNT(*) AS used,MIN(accepted_at) AS first_at FROM form_submission_events WHERE accepted_at>?'.($network!==null?' AND ip_hash=?':''));
            $query->execute($network!==null?[$now-$window,$network]:[$now-$window]);$usage=$query->fetch();
            if((int)$usage['used']>=$limit)$retryAfter=max($retryAfter,(int)$usage['first_at']+$window-$now);
        }
        if($retryAfter>0)throw new QuestionnaireFormRateLimit($retryAfter);
        $this->db->prepare('INSERT INTO form_submission_events(ip_hash,accepted_at) VALUES(?,?)')->execute([$hash,$now]);
    }
    public function submit(array $ctx,array $person,string $fingerprint,array $input,?string $ip=null,?int $now=null): array
    {
        if(!hash_equals(self::fingerprint($ctx['section']),$fingerprint))throw new DomainException('Le formulaire a changé. Rechargez la page avant de répondre.');
        $answers=self::validate($ctx['section']['questions'],$input);
        $definition=json_encode(self::definition($ctx['section']),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $this->db->exec('BEGIN IMMEDIATE');
        try{
            if($previous=$this->existing($ctx,$person)){$this->db->exec('COMMIT');return $previous;}
            $ip=self::connectionIp(['REMOTE_ADDR'=>$ip]);
            if($ctx['item_id']===null&&$ctx['section']['mode']==='form_xy')$this->reservePublicSubmission($ip,$now??time());
            $q=$this->db->prepare('INSERT INTO form_versions(page_id,block_id,form_index,fingerprint,definition) VALUES(?,?,?,?,?) ON CONFLICT DO NOTHING');$q->execute([$ctx['page_id'],$ctx['block_id'],$ctx['index'],$fingerprint,$definition]);
            $q=$this->db->prepare('SELECT id FROM form_versions WHERE block_id=? AND form_index=? AND fingerprint=?');$q->execute([$ctx['block_id'],$ctx['index'],$fingerprint]);$version=(int)$q->fetchColumn();
            $q=$this->db->prepare('INSERT INTO form_responses(version_id,block_id,form_index,scope,item_id,respondent_key,user_id,respondent_name,answers,submission_ip) VALUES(?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$version,$ctx['block_id'],$ctx['index'],$ctx['scope'],$ctx['item_id'],$person['key'],$person['id'],$person['name'],json_encode($answers,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$ip]);
            $result=$this->existing($ctx,$person);$this->db->exec('COMMIT');return $result;
        }catch(Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
    public static function answerText(array $question,mixed $value): string
    {
        return is_array($value)?implode(' ; ',array_map(static fn($i)=>(string)($question['choices'][$i]??''),$value)):(string)$value;
    }
}
