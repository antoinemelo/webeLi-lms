<?php
declare(strict_types=1);

/** Runs the real engine in memory. Only a single teacher preview is kept in the PHP session. */
final class AdaptiveQcmPreview
{
    public readonly AdaptiveQcm $store;
    private const RUN_COLUMNS=['id','student_id','item_id','page_id','evaluation','started_at','ends_at','initial_level','cursor','pool','sources','history','finished_at','reason','score','scoring_version','epoch','controlled','calibrates','grading','total_questions','correct_questions'];
    private const ANSWER_COLUMNS=['run_id','ordinal','question_id','presented_at','deadline','step','selected','result','answered_at','elapsed','cursor_after'];

    public function __construct()
    {
        $this->store=new AdaptiveQcm(new PDO('sqlite::memory:'));
    }

    private function insert(string $table,array $columns,array $rows): void
    {
        if(in_array($table,['runs','evaluation_pools'],true)){
            $columns[]='pool_id';
            foreach($rows as &$row){$row['pool_id']=$this->store->storePool($row['pool']);$row['pool']='';}unset($row);
        }
        $q=$this->store->db->prepare('INSERT '.($table==='questions'?'OR IGNORE ':'').'INTO '.$table.' ('.implode(',',$columns).') VALUES ('.implode(',',array_fill(0,count($columns),'?')).')');
        foreach($rows as $row)$q->execute(array_map(static fn($column)=>$row[$column]??null,$columns));
    }

    private function questions(array $pool): void
    {
        $rows=[];
        foreach($pool as $question)$rows[]=[
            'id'=>$question['id'],'owner_id'=>$question['owner_id'],'page_id'=>$question['page_id'],'block_id'=>$question['block_id'],
            'body'=>json_encode($question,JSON_THROW_ON_ERROR),
            'canonical_id'=>AdaptiveQcm::canonicalId($question,(int)$question['page_id'],(int)$question['block_id']),
            'presentations'=>$question['stats']['presentations']??0,'correct'=>$question['stats']['correct']??0,
            'timed_answers'=>$question['stats']['timed_answers']??0,'time_sum'=>$question['stats']['time_sum']??0,
        ];
        $this->insert('questions',['id','owner_id','page_id','block_id','body','canonical_id','presentations','correct','timed_answers','time_sum'],$rows);
    }

    public function start(array $item,int $teacherId,array $bank,?AdaptiveQcm $reference=null,?float $now=null): array
    {
        $level=$reference?->level((int)$item['page_id'])??1;
        $this->store->setLevel((int)$item['page_id'],$level);
        $pool=$reference?$reference->statistics($bank['questions']):$bank['questions'];
        $this->questions($pool);
        // An existing evaluation keeps exactly the same reference rates in the preview.
        $version=null;
        if($reference&&$item['is_evaluation']){
            $duration=max(1,(int)$item['estimated_minutes'])*60;$revision=$reference->referenceRevision((int)$item['id']);
            $referenceRevision=$reference->one('SELECT * FROM evaluation_revisions WHERE item_id=?',[$item['id']]);
            if($referenceRevision)$this->insert('evaluation_revisions',['item_id','revision','activity_revision','fingerprint'],[$referenceRevision]);
            foreach($revision?[false]:[false,true] as $legacy){
                $frozen=$reference->evaluationPool($pool,(int)$item['id'],$level,$duration,$revision,$legacy);
                if($frozen){
                    $this->questions(json_decode($frozen['pool'],true,512,JSON_THROW_ON_ERROR));
                    $this->insert('evaluation_pools',['item_id','fingerprint','pool'],[$frozen]);
                    if($legacy)$version=(int)($reference->one('SELECT scoring_version FROM runs WHERE item_id=? AND pool_id=? ORDER BY started_at LIMIT 1',[$item['id'],$frozen['pool_id']])['scoring_version']??2);
                }
            }
        }
        if($reference)$bank['reference_questions']=$pool;
        return $this->store->start($item,$teacherId,$bank,$now,$version);
    }

    /** The snapshot is server-side session data, never supplied by the browser. */
    public function restore(array $snapshot,int $teacherId,int $itemId): array
    {
        $run=$snapshot['run']+['scoring_version'=>1,'epoch'=>'0:0','controlled'=>0,'calibrates'=>(int)($snapshot['run']['evaluation']??0),'grading'=>'{}','total_questions'=>0,'correct_questions'=>0];
        if((int)$run['student_id']!==$teacherId||(int)$run['item_id']!==$itemId)throw new InvalidArgumentException('Ce test appartient à une autre session.');
        $this->questions(json_decode($run['pool'],true,512,JSON_THROW_ON_ERROR));
        $this->insert('runs',self::RUN_COLUMNS,[$run]);
        $this->insert('answers',self::ANSWER_COLUMNS,$snapshot['answers']);
        if($run['finished_at']!==null&&$run['grading']==='{}'&&!empty($snapshot['answers']))return $this->store->compactLegacyPreview($run);
        return $run;
    }

    public function snapshot(array $run): array
    {
        $q=$this->store->db->prepare('SELECT * FROM answers WHERE run_id=? ORDER BY ordinal');$q->execute([$run['id']]);
        unset($run['_review'],$run['_result']);
        return ['run'=>$run,'answers'=>$q->fetchAll()];
    }
}
