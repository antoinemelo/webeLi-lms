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

    public static function parse(string $source,int $lineOffset=0): array
    {
        $types=['tc'=>'texte','tm'=>'majuscules','p'=>'paragraphe','@'=>'courriel','n'=>'nombre','d'=>'date','u'=>'unique','m'=>'multiple'];
        $questions=[];$current=null;$valid=true;$errors=[];$locations=[];
        $fail=static function(string $message,int $line,?int $question=null,?string $title=null)use(&$valid,&$errors,&$questions,&$current):void{
            $valid=false;
            $errors[]=['line'=>$line,'question'=>$question??($current===null?0:count($questions)+1),'title'=>$title??($current['title']??''),'message'=>$message];
        };
        foreach(explode("\n",str_replace(["\r\n","\r"],"\n",$source)) as $index=>$line){
            $lineNumber=$lineOffset+$index+1;
            $line=trim($line);if($line==='')continue;
            if(preg_match('/^#\s+(.+)$/u',$line,$m)){
                if($current!==null)$questions[]=$current;
                $current=['title'=>trim($m[1]),'kind'=>'texte','required'=>true,'choices'=>[]];$locations[]=[$lineNumber];continue;
            }
            if($current===null){$fail('Commencez chaque question par # suivi d’un espace et de son intitulé.',$lineNumber);continue;}
            if(preg_match('/^\[(?:tc|tm|p|@|n|nb|nt|nf|d|u|m)\]/',$line)&&substr_count($line,'[f]')>1){$fail('L’option [f] ne doit apparaître qu’une seule fois.',$lineNumber);continue;}
            if(preg_match('/^\[(nb|n)\](\[f\])?\s*(?:\(([^()\r\n]*)\))?\s*(?:\{([^{}\r\n]*)\})?\s*(\[f\])?$/u',$line,$m,PREG_UNMATCHED_AS_NULL)){
                $settings=self::scalarSettings($m[1],$m[3]??null,$m[4]??null,$reason);
                if(isset($current['typed'])){$fail('Une question ne peut avoir qu’une seule ligne de type.',$lineNumber);continue;}
                if($current['choices']){$fail('Les champs [n] et [nb] ne doivent pas avoir de propositions [-].',$lineNumber);continue;}
                if($settings===null){$fail($reason,$lineNumber);continue;}
                $current=array_merge($current,$settings,['typed'=>true,'required'=>empty($m[2])&&empty($m[5])]);continue;
            }
            if(preg_match('/^\[@\](\[f\])?\s*\(([^()\r\n]*)\)\s*(\[f\])?$/u',$line,$m)){
                $domains=array_map(static fn($domain)=>strtolower(trim($domain)),explode(',',$m[2]));
                if(isset($current['typed'])){$fail('Une question ne peut avoir qu’une seule ligne de type.',$lineNumber);continue;}
                if(count($domains)>30||count(array_unique($domains))!==count($domains)){$fail('Indiquez au maximum 30 domaines de courriel, sans doublon.',$lineNumber);continue;}
                foreach($domains as $domain)if($domain!=='@'&&!self::emailDomainValid($domain)){$fail('Chaque domaine doit commencer par @, par exemple @eduge.ch. Utilisez @ seul pour autoriser un domaine libre.',$lineNumber);break;}
                $current=array_merge($current,['kind'=>'courriel_domaine','domains'=>$domains,'typed'=>true,'required'=>empty($m[1])&&empty($m[3])]);continue;
            }
            if(preg_match('/^\[(nt|nf)\](\[f\])?\s*(?:\(([^()\r\n]*)\))?\s*(?:\{([^{}\r\n]*)\})?\s*(\[f\])?$/u',$line,$m)){
                $settings=self::numberSettings($m[1],$m[3]??'',$m[4]??'',$reason);
                if(isset($current['typed'])){$fail('Une question ne peut avoir qu’une seule ligne de type.',$lineNumber);continue;}
                if($settings===null){$fail($reason,$lineNumber);continue;}
                $current=array_merge($current,$settings,['typed'=>true,'required'=>empty($m[2])&&empty($m[5])]);continue;
            }
            if(preg_match('/^\[(tc|tm|[p@ndum])\](\[f\])?$/u',$line,$m)){
                if(isset($current['typed'])){$fail('Une question ne peut avoir qu’une seule ligne de type.',$lineNumber);continue;}
                $current['typed']=true;$current['kind']=$types[$m[1]];$current['required']=empty($m[2]);continue;
            }
            if(preg_match('/^\[(?:-| |v|x)\]\s+(.+)$/u',$line,$m)){
                if(!empty($current['numeric_choices'])){$fail('Une échelle [nb] définit ses choix entre parenthèses : retirez les propositions [-].',$lineNumber);continue;}
                $current['choices'][]=trim($m[1]);$locations[count($questions)][]=$lineNumber;continue;
            }
            $fail(str_starts_with($line,'[')?'Type ou options non reconnus. Types disponibles : [tc], [tm], [p], [@], [n], [nb], [nt], [nf], [d], [u], [m]. Ajoutez [f] après le type ou ses options.':'Ligne non reconnue : utilisez # pour une nouvelle question et [-] pour une proposition.',$lineNumber);
        }
        if($current!==null)$questions[]=$current;
        foreach($questions as $index=>&$q){
            if($q['choices']&&!isset($q['typed']))$q['kind']='unique';
            unset($q['typed']);
            $choice=in_array($q['kind'],['unique','multiple'],true);
            $line=$locations[$index][0];
            if(mb_strlen($q['title'])>1000)$fail('L’intitulé de la question ne doit pas dépasser 1 000 caractères.',$line,$index+1,$q['title']);
            if($choice&&(count($q['choices'])<2||count($q['choices'])>30))$fail('Un choix [u] ou [m] doit comporter de 2 à 30 propositions.',$line,$index+1,$q['title']);
            if(!$choice&&$q['choices'])$fail('Seuls les types [u] et [m] acceptent des propositions [-].',$line,$index+1,$q['title']);
            foreach($q['choices'] as $i=>$text)if(mb_strlen($text)>500)$fail('Une proposition ne doit pas dépasser 500 caractères.',$locations[$index][$i+1]??$line,$index+1,$q['title']);
            if(count(array_unique($q['choices']))!==count($q['choices']))$fail('Deux propositions de cette question sont identiques.',$line,$index+1,$q['title']);
        }unset($q);
        if(!$questions)$fail('Ajoutez au moins une question commençant par #.',$lineOffset+1,0,'');
        if(count($questions)>50)$fail('Un formulaire ne peut pas dépasser 50 questions.',$locations[50][0],51,$questions[50]['title']);
        usort($errors,static fn($a,$b)=>$a['line']<=>$b['line']);
        return ['valid'=>$valid,'questions'=>$questions,'errors'=>$errors];
    }

    /** Canonical decimal strings avoid rounding around range boundaries and precision limits. */
    public static function decimal(string $value): ?string
    {
        $value=str_replace(',','.',trim($value));
        $value=preg_replace('/^([+-]?)\./','${1}0.',$value);
        $value=preg_replace('/\.(?=[eE]|$)/','',$value);
        if(strlen($value)>500||!preg_match('/^([+-]?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?$/D',$value,$m)||!is_finite((float)$value))return null;
        $exponent=(int)($m[4]??0);if(abs($exponent)>500)return null;
        $digits=$m[2].($m[3]??'');$point=strlen($m[2])+$exponent;
        if($point<=0){$integer='0';$fraction=str_repeat('0',-$point).$digits;}
        elseif($point>=strlen($digits)){$integer=$digits.str_repeat('0',$point-strlen($digits));$fraction='';}
        else{$integer=substr($digits,0,$point);$fraction=substr($digits,$point);}
        $integer=ltrim($integer,'0')?:'0';$fraction=rtrim($fraction,'0');
        return ($m[1]==='-'&&($integer!=='0'||$fraction!=='')?'-':'').$integer.($fraction!==''?'.'.$fraction:'');
    }
    private static function compareDecimals(string $a,string $b): int
    {
        $negativeA=str_starts_with($a,'-');$negativeB=str_starts_with($b,'-');
        if($negativeA!==$negativeB)return $negativeA?-1:1;
        [$ai,$af]=array_pad(explode('.',ltrim($a,'-')),2,'');[$bi,$bf]=array_pad(explode('.',ltrim($b,'-')),2,'');
        $length=max(strlen($af),strlen($bf));
        $result=(strlen($ai)<=>strlen($bi))?:strcmp($ai,$bi)?:strcmp(str_pad($af,$length,'0'),str_pad($bf,$length,'0'));
        return $negativeA?-$result:$result;
    }
    private static function scalarSettings(string $type,?string $options,?string $format,?string &$error=null): ?array
    {
        $error='Les parenthèses et accolades ne doivent pas être vides : complétez-les ou retirez-les.';
        if(($options!==null&&trim($options)==='')||($format!==null&&trim($format)===''))return null;
        $settings=['kind'=>'nombre'];$options=trim($options??'');$format=trim($format??'');
        // In authoring options the comma separates choices; decimals use a dot.
        $number='[+-]?[0-9]+(?:\.[0-9]+)?';$range=null;
        if($options!==''&&preg_match('/^('.$number.')\s*-\s*('.$number.')$/D',$options,$m)){
            $min=self::decimal($m[1]);$max=self::decimal($m[2]);
            $error='Les bornes doivent être des nombres valides, avec le minimum avant le maximum.';
            if($min===null||$max===null||self::compareDecimals($min,$max)>0)return null;
            $range=[$min,$max];
        }
        if($type==='nb'){
            $error='Une échelle [nb] attend un intervalle ou une liste entre parenthèses, sans masque : [nb](0-3) ou [nb](0,5,10).';
            if($format!==''||$options==='')return null;
            if($range!==null){
                [$min,$max]=$range;
                $error='Les bornes d’un intervalle [nb] doivent être des entiers de 15 chiffres au maximum.';
                if(str_contains($min,'.')||str_contains($max,'.')||strlen(ltrim($min,'-'))>15||strlen(ltrim($max,'-'))>15)return null;
                $error='Une échelle [nb] doit proposer de 2 à 10 valeurs, bornes incluses.';
                $count=(int)$max-(int)$min+1;if($count<2||$count>10)return null;
                $choices=array_map('strval',range((int)$min,(int)$max));
            }else{
                $error='Une échelle [nb] doit proposer de 2 à 10 valeurs, bornes incluses.';
                $choices=explode(',',$options);if(count($choices)<2||count($choices)>10)return null;
                $error='La liste [nb] doit contenir des nombres séparés par des virgules ; utilisez un point pour les décimales.';
                foreach($choices as &$choice){$choice=trim($choice);if(!preg_match('/^'.$number.'$/D',$choice)||($choice=self::decimal($choice))===null)return null;}unset($choice);
                $error='Les valeurs de l’échelle [nb] doivent être distinctes.';
                if(count(array_unique($choices))!==count($choices))return null;
            }
            return ['kind'=>'unique','numeric_choices'=>true,'choices'=>$choices];
        }
        if($options!==''){$error='Le champ [n] attend un intervalle, par exemple [n](0-3). Pour une liste de choix, utilisez [nb](0,5,10).';if($range===null)return null;$settings+=['min'=>$range[0],'max'=>$range[1]];}
        if($format!==''){
            $error='La précision de [n] s’écrit {#} pour un entier, {#.#} pour une décimale ou {#.##} pour deux (30 au maximum).';
            if(!preg_match('/^#(?:\.(#{1,30}))?$/D',$format,$m))return null;
            $settings['precision']=strlen($m[1]??'');
        }
        return $settings;
    }
    private static function validateScalar(array $question,string $value): void
    {
        if($value==='')return;
        if(!isset($question['min'])&&!isset($question['precision'])){
            if(!is_numeric(str_replace(',','.',$value))||!is_finite((float)str_replace(',','.',$value)))throw new InvalidArgumentException('Nombre invalide.');
            return;
        }
        $number=self::decimal($value);if($number===null)throw new InvalidArgumentException('Nombre invalide.');
        if(isset($question['min'])&&(self::compareDecimals($number,$question['min'])<0||self::compareDecimals($number,$question['max'])>0))throw new InvalidArgumentException('Nombre hors des limites autorisées.');
        $fraction=explode('.',$number,2)[1]??'';
        if(isset($question['precision'])&&strlen($fraction)>$question['precision'])throw new InvalidArgumentException('Respectez la précision demandée pour le nombre.');
    }

    private static function numberSettings(string $type,string $options,string $mask,?string &$error=null): ?array
    {
        $mask=trim($mask);
        if($mask!==''){
            $error='Le masque ne doit pas dépasser 80 caractères.';if(strlen($mask)>80)return null;
            $error='Le masque accepte uniquement #, les espaces et les séparateurs . - / ( ). Les lettres ne sont pas autorisées ; placez les unités dans le titre de la question.';
            if(!preg_match('~^[# .()/\-]+$~D',$mask))return null;
            $error='Le masque doit contenir de 1 à 30 caractères #, un par chiffre.';
            if(substr_count($mask,'#')<1||substr_count($mask,'#')>30)return null;
        }
        if($type==='nf'){
            $prefix=trim($options);
            $error='Le type [nf] nécessite un masque entre accolades, par exemple [nf]{###-##-###}.';if($mask==='')return null;
            $error='Le préfixe de [nf] doit contenir de 1 à 30 chiffres uniquement, par exemple 756. Placez les unités dans le titre de la question.';
            if($prefix!==''&&!preg_match('/^[0-9]{1,30}$/D',$prefix))return null;
            return ['kind'=>'nombre_formate','prefix'=>$prefix,'mask'=>$mask];
        }
        $prefixes=array_map(static fn($value)=>preg_replace('/\s+/u',' ',trim($value)),explode(',',$options));
        $error='Indiquez de 1 à 30 indicatifs téléphoniques distincts, par exemple [nt](+41,+33).';
        if(!$prefixes||count($prefixes)>30||count(array_unique($prefixes))!==count($prefixes))return null;
        foreach($prefixes as $prefix){
            $length=strlen(str_replace(['+',' '],'',$prefix));
            $error='Chaque indicatif doit commencer par + suivi de chiffres, par exemple +41 ou +41 79.';
            if(!preg_match('/^\+[1-9][0-9]*(?: [0-9]+)*$/D',$prefix))return null;
            $error='Un téléphone accepte au maximum 15 chiffres, dont 14 au maximum dans l’indicatif.';
            if($length>14||($mask!==''&&$length+substr_count($mask,'#')>15))return null;
        }
        return ['kind'=>'telephone','prefixes'=>$prefixes,'mask'=>$mask];
    }

    private static function emailDomainValid(string $domain): bool
    {
        return str_starts_with($domain,'@')&&strlen($domain)<=250&&(bool)filter_var('test'.$domain,FILTER_VALIDATE_EMAIL);
    }

    public static function formattedEmail(array $question,mixed $value): string
    {
        if($value===null)$value='';
        if(!is_string($value))throw new InvalidArgumentException('Courriel invalide.');
        $email=trim($value);
        if($email===''&&!$question['required'])return '';
        if(strlen($email)>254||!filter_var($email,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Courriel invalide.');
        $at=strrpos($email,'@');$domain=strtolower(substr($email,$at));
        if(!in_array('@',$question['domains'],true)&&!in_array($domain,$question['domains'],true))throw new InvalidArgumentException('Choisissez un domaine autorisé.');
        return substr($email,0,$at).$domain;
    }

    private static function maskedNumber(string $value,string $mask): string
    {
        if(preg_match('/^[0-9]+$/D',$value)&&strlen($value)===substr_count($mask,'#'))$digits=$value;
        elseif(preg_match('~^'.str_replace('\#','([0-9])',preg_quote($mask,'~')).'$~D',$value,$matches))$digits=implode('',array_slice($matches,1));
        else throw new InvalidArgumentException('Respectez le format demandé pour le numéro.');
        $position=0;return preg_replace_callback('/#/',static function()use($digits,&$position){return $digits[$position++];},$mask);
    }

    /** Formatted identifiers are strings: leading zeros and fixed prefixes must survive exports. */
    public static function formattedNumber(array $question,mixed $value): string
    {
        $phone=$question['kind']==='telephone';$prefix=$question['prefix']??'';$mask=$question['mask'];
        if($phone){
            if(!$question['required']&&($value===null||(is_array($value)&&count($value)===2&&($value['prefix']??null)===''&&($value['number']??null)==='')))return '';
            if(!is_array($value)||count($value)!==2||!array_key_exists('number',$value)||!is_string($value['prefix']??null)||!in_array($value['prefix'],$question['prefixes'],true))throw new InvalidArgumentException('Choisissez un indicatif autorisé.');
            $prefix=$value['prefix'];$value=$value['number']??null;
        }
        if($value===null)$value='';
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||strlen($value)>500)throw new InvalidArgumentException('Respectez le format demandé pour le numéro.');
        $value=trim(str_replace(["\u{00A0}","\u{202F}"],' ',$value));
        if($value===''){
            if($question['required'])throw new InvalidArgumentException('Répondez aux questions obligatoires.');
            return '';
        }
        if($phone){
            $prefixDigits=str_replace(['+',' '],'',$prefix);
            if(str_starts_with($value,'+')){
                if(!preg_match('~^\+[0-9 .()/\-]+$~D',$value))throw new InvalidArgumentException('Respectez le format demandé pour le numéro.');
                $digits=preg_replace('/[^0-9]/','',$value);
                if(!str_starts_with($digits,$prefixDigits))throw new InvalidArgumentException('Choisissez un indicatif autorisé.');
                $value=substr($digits,strlen($prefixDigits));
            }
            if($mask!=='')$number=self::maskedNumber($value,$mask);
            else{
                if(!preg_match('~^[0-9(][0-9 .()/\-]*$~D',$value))throw new InvalidArgumentException('Respectez le format demandé pour le numéro.');
                $number=preg_replace('/[^0-9]/','',$value);
            }
            $length=strlen(preg_replace('/[^0-9]/','',$number));
            if($length<1||strlen($prefixDigits)+$length>15)throw new InvalidArgumentException('Respectez le format demandé pour le numéro.');
            return $prefix.' '.$number;
        }
        // Accept the editable part or a pasted complete identifier, including its fixed prefix.
        try{return $prefix.self::maskedNumber($value,$mask);}
        catch(InvalidArgumentException $error){
            if($prefix!==''&&str_starts_with($value,$prefix))return $prefix.self::maskedNumber(substr($value,strlen($prefix)),$mask);
            throw $error;
        }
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
            if($q['kind']==='courriel_domaine'){
                $value=self::formattedEmail($q,$value);
            }elseif(in_array($q['kind'],['telephone','nombre_formate'],true)){
                $value=self::formattedNumber($q,$value);
            }elseif(in_array($q['kind'],['unique','multiple'],true)){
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
                if($q['kind']==='nombre')self::validateScalar($q,$value);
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
