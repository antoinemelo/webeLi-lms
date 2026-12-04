<?php
declare(strict_types=1);

/** One core query for source labels; answers remain in the separate forms database. */
function questionnaire_result_origins(PDO $core,int $pageId): array
{
    $q=$core->prepare('SELECT pi.id,pi.position,c.title FROM pathway_items pi JOIN courses c ON c.id=pi.course_id WHERE pi.page_id=?');$q->execute([$pageId]);$origins=[];
    foreach($q as $row)$origins['item:'.$row['id']]=$row['title'].' · E-'.(int)$row['position'];
    $origins['external:'.$pageId]=t('Lien externe');return $origins;
}
function questionnaire_result_origin(array $row,array $origins): string
{
    return $origins[$row['scope']]??($row['item_id']===null?t('Lien externe'):t('Étape indisponible'));
}

/** Emit exactly one CSV record per question, regardless of embedded separators/newlines. */
function questionnaire_write_csv($output,iterable $rows,array $origins): void
{
    fwrite($output,"\xEF\xBB\xBF");
    fputcsv($output,array_map('t',['Réponse','Nom','Date (UTC)','Adresse IP','Parcours / origine','Formulaire','Version','Question','Réponse donnée']),';','"','');
    $version=null;$definition=[];
    foreach($rows as $row){
        if($version!==$row['version_id']){$definition=json_decode($row['definition'],true,512,JSON_THROW_ON_ERROR);$version=$row['version_id'];}
        $answers=json_decode($row['answers'],true,512,JSON_THROW_ON_ERROR);
        foreach($definition['questions'] as $i=>$question){
            $cells=[(string)$row['id'],$row['respondent_name']??t('Anonyme'),$row['submitted_at'],$row['submission_ip']??'',questionnaire_result_origin($row,$origins),$definition['title'],substr($row['fingerprint'],0,12),$question['title'],QuestionnaireForms::answerText($question,$answers[$i]??'')];
            fputcsv($output,array_map('questionnaire_csv_cell',$cells),';','"','');
        }
    }
}

/** Merge unchanged questions across contexts/versions; changed wording or settings stay separate. */
function questionnaire_summary_groups(iterable $rows,array $origins): array
{
    $groups=[];$definitions=[];
    foreach($rows as $row){
        $definition=$definitions[$row['version_id']]??=json_decode($row['definition'],true,512,JSON_THROW_ON_ERROR);
        $answers=json_decode($row['answers'],true,512,JSON_THROW_ON_ERROR);
        foreach($definition['questions'] as $i=>$question){
            $key=$row['block_id'].':'.$row['form_index'].':'.$i.':'.hash('sha256',json_encode($question,JSON_THROW_ON_ERROR));
            if(!isset($groups[$key]))$groups[$key]=['block'=>(int)$row['block_id'],'form_index'=>(int)$row['form_index'],'position'=>$i,'title'=>$definition['title'],'question'=>$question,'versions'=>[],'responses'=>[]];
            $groups[$key]['versions'][substr($row['fingerprint'],0,12)]=true;
            $ip=trim((string)($row['submission_ip']??''));
            $groups[$key]['responses'][]=['id'=>$row['id'],'person'=>trim((string)$row['respondent_name'])?:($ip?:t('Anonyme')),'ip'=>$ip,'date'=>$row['submitted_at'],'origin'=>questionnaire_result_origin($row,$origins),'value'=>QuestionnaireForms::answerText($question,$answers[$i]??'')];
        }
    }
    $groups=array_values($groups);
    usort($groups,static fn($a,$b)=>[$a['block'],$a['form_index'],$a['position'],$a['responses'][0]['id']]<=>[$b['block'],$b['form_index'],$b['position'],$b['responses'][0]['id']]);
    $totals=[];$seen=[];
    foreach($groups as $group){$key=$group['block'].':'.$group['form_index'].':'.$group['position'];$totals[$key]=($totals[$key]??0)+1;}
    foreach($groups as &$group){$key=$group['block'].':'.$group['form_index'].':'.$group['position'];$group['variant']=($seen[$key]??0)+1;$seen[$key]=$group['variant'];$group['variants']=$totals[$key];}unset($group);
    return $groups;
}
function questionnaire_distribution(array $group): array
{
    $scale=!empty($group['question']['numeric_choices']);$buckets=[];$missing=0;
    if($scale)foreach($group['question']['choices'] as $value)$buckets['n:'.$value]=['value'=>(string)$value,'count'=>0];
    foreach($group['responses'] as $response){
        $value=$response['value'];
        if($value===''){++$missing;continue;}
        $value=QuestionnaireForms::decimal($value)??$value;$key='n:'.$value;
        $buckets[$key]??=['value'=>$value,'count'=>0];++$buckets[$key]['count'];
    }
    $buckets=array_values($buckets);
    if(!$scale)usort($buckets,static fn($a,$b)=>($b['count']<=>$a['count'])?:((float)$a['value']<=>(float)$b['value'])?:strcmp($a['value'],$b['value']));
    $answered=count($group['responses'])-$missing;$mean=null;$median=null;
    if($answered){
        // Compute from frequencies, not distinct values; blanks and unselected scale options do not count.
        $ordered=array_values(array_filter($buckets,static fn($b)=>$b['count']>0));
        usort($ordered,static fn($a,$b)=>(float)$a['value']<=>(float)$b['value']);
        $scale=max(array_map(static fn($b)=>abs((float)$b['value']),$ordered));
        $sum=0.0;$cumulative=0;$lower=null;$upper=null;
        $lowIndex=intdiv($answered-1,2);$highIndex=intdiv($answered,2);
        foreach($ordered as $bucket){
            $value=(float)$bucket['value'];
            // Normalization keeps the mean finite even for large, otherwise valid numeric inputs.
            if($scale>0)$sum+=($value/$scale)*$bucket['count'];
            $cumulative+=$bucket['count'];
            if($lower===null&&$cumulative>$lowIndex)$lower=$value;
            if($upper===null&&$cumulative>$highIndex)$upper=$value;
        }
        $mean=$scale>0?max(-1.0,min(1.0,$sum/$answered))*$scale:0.0;
        $median=$lower/2+$upper/2;
    }
    return ['buckets'=>$buckets,'answered'=>$answered,'missing'=>$missing,'mean'=>$mean,'median'=>$median];
}
function questionnaire_statistic_text(float $value): string
{
    if($value!==0.0&&(abs($value)<0.005||abs($value)>=1e12))return str_replace('.',',',sprintf('%.3g',$value));
    $rounded=round($value,2);if($rounded==0.0)return '0';
    return rtrim(rtrim(number_format($rounded,2,',',''),'0'),',');
}
function questionnaire_chart_palette(): array
{
    return ['#6757df','#219c91','#e69724','#d2577c','#397ec1','#8364a9','#558c46','#b57439','#2eacbb','#a35455'];
}
function questionnaire_chart_color(GdImage $image,string $hex): int
{
    return imagecolorallocate($image,hexdec(substr($hex,1,2)),hexdec(substr($hex,3,2)),hexdec(substr($hex,5,2)));
}
function questionnaire_chart_text(GdImage $image,string $text,int $x,int $y,int $color,int $size=20,bool $center=false): void
{
    $autoload=pdf_vendor_autoload_path();$font=$autoload?dirname($autoload).'/mpdf/mpdf/ttfonts/DejaVuSansCondensed.ttf':'';
    if(is_file($font)){
        $box=imagettfbbox($size,0,$font,$text);if($center)$x-=(int)(($box[2]-$box[0])/2);
        imagettftext($image,$size,0,$x,$y,$color,$font,$text);
    }else{
        if($center)$x-=(int)(imagefontwidth(5)*strlen($text)/2);imagestring($image,5,$x,$y-15,$text,$color);
    }
}
/** GD is already required by the PDF engine. No external chart service or temporary chart file. */
function questionnaire_chart_png(array $buckets,string $kind,int $answered,int $maximum=0): string
{
    $ring=$kind==='ring';$width=$ring?520:1080;$height=$ring?520:500;
    $image=imagecreatetruecolor($width,$height);$white=imagecolorallocate($image,255,255,255);imagefill($image,0,0,$white);imageantialias($image,true);
    $ink=questionnaire_chart_color($image,'#29273b');$palette=questionnaire_chart_palette();
    if($ring){
        $angle=-90.0;
        foreach($buckets as $i=>$bucket){
            if(!$bucket['count'])continue;
            $end=$angle+360*$bucket['count']/$answered;
            imagefilledarc($image,260,260,460,460,(int)round($angle),(int)round($end),questionnaire_chart_color($image,$palette[$i%count($palette)]),IMG_ARC_PIE);
            $angle=$end;
        }
        imagefilledellipse($image,260,260,265,265,$white);
        questionnaire_chart_text($image,(string)$answered,260,275,$ink,44,true);
        questionnaire_chart_text($image,t('réponse(s)'),260,311,$ink,16,true);
    }else{
        $maximum=max(1,$maximum);$left=65;$right=1060;$top=45;$bottom=365;$step=($right-$left)/max(1,count($buckets));
        $grid=questionnaire_chart_color($image,'#dedbe7');$bar=questionnaire_chart_color($image,$palette[0]);
        foreach(array_unique([0,(int)ceil($maximum/2),$maximum]) as $tick){$y=(int)round($bottom-($bottom-$top)*$tick/$maximum);imageline($image,$left,$y,$right,$y,$grid);questionnaire_chart_text($image,(string)$tick,30,$y+7,$ink,17,true);}
        foreach($buckets as $i=>$bucket){
            $x=$left+($i+.5)*$step;$y=$bottom-($bottom-$top)*$bucket['count']/$maximum;
            imagefilledrectangle($image,(int)round($x-$step*.29),(int)round($y),(int)round($x+$step*.29),$bottom,$bar);
            questionnaire_chart_text($image,(string)$bucket['count'],(int)$x,(int)$y-9,$ink,17,true);
            $label=mb_strlen($bucket['value'])>10?mb_substr($bucket['value'],0,8).'…':$bucket['value'];
            // Tilt labels for dense charts; the accompanying table retains every exact value.
            $autoload=pdf_vendor_autoload_path();$font=$autoload?dirname($autoload).'/mpdf/mpdf/ttfonts/DejaVuSansCondensed.ttf':'';
            if(is_file($font))imagettftext($image,16,45,(int)$x-8,$bottom+100,$ink,$font,$label);
            else questionnaire_chart_text($image,$label,(int)$x,$bottom+32,$ink,16,true);
        }
    }
    ob_start();imagepng($image,null,6);$png=(string)ob_get_clean();imagedestroy($image);return 'data:image/png;base64,'.base64_encode($png);
}
function questionnaire_pdf_text(string $value): string
{
    // Allow very long unbroken answers to wrap instead of shrinking the whole table.
    $value=preg_replace_callback('/[^\s]{36,}/u',static fn($m)=>implode("\u{200B}",mb_str_split($m[0],24)),$value)??$value;
    return nl2br(e($value));
}
function questionnaire_pdf_answer_chunks(string $value): array
{
    $chunks=[];$current='';
    foreach(preg_split('/(?<=\s)/u',$value) as $word)foreach(mb_str_split($word,800) as $part){
        if($current!==''&&(mb_strlen($current.$part)>800||substr_count($current.$part,"\n")>12)){$chunks[]=$current;$current='';}
        $current.=$part;
    }
    if($current!==''||!$chunks)$chunks[]=$current;return $chunks;
}
function questionnaire_frequency_table(array $buckets,int $answered,bool $colors=false): string
{
    $html='<table style="font-size:9pt"><thead><tr><th>'.e(t('Valeur')).'</th><th>'.e(t('Réponses')).'</th><th>%</th></tr></thead><tbody>';$palette=questionnaire_chart_palette();
    foreach($buckets as $i=>$bucket)$html.='<tr><td'.($colors?' style="border-left:3mm solid '.$palette[$i%count($palette)].'"':'').'>'.questionnaire_pdf_text($bucket['value']).'</td><td>'.$bucket['count'].'</td><td>'.number_format($answered?100*$bucket['count']/$answered:0,1,',','').' %</td></tr>';
    return $html.'</tbody></table>';
}
function questionnaire_summary_pdf_html(array $context,array $groups,int $count): string
{
    $body='<div class="header"><p class="eyebrow">liike · '.e(t('Synthèse des réponses')).'</p><h1>'.e($context['title']).'</h1><p>'.e($context['label']).'</p><p>'.$count.' '.e(t('réponse(s)')).'</p></div>';
    if(!$groups)$body.='<p>'.e(t('Aucune réponse pour le moment.')).'</p>';
    foreach($groups as $index=>$group){
        if($index)$body.='<pagebreak />';
        $question=$group['question'];
        $heading='<p class="eyebrow">'.e($group['title']).' · '.e(t('Question')).' '.($group['position']+1).'</p><h2 style="margin-top:2mm">'.e($question['title']).'</h2>';
        $body.=$heading;
        if($group['variants']>1)$body.='<p class="muted">'.e(t('Version de la question')).' '.$group['variant'].' / '.$group['variants'].'</p>';
        if($question['kind']==='nombre'||!empty($question['numeric_choices'])){
            $distribution=questionnaire_distribution($group);$answered=$distribution['answered'];$buckets=$distribution['buckets'];
            $summary=t(':answered réponses renseignées · :missing sans réponse',['answered'=>$answered,'missing'=>$distribution['missing']]);
            if($answered)$summary.=' · '.t('Moyenne arithmétique :value',['value'=>questionnaire_statistic_text($distribution['mean'])]).' · '.t('Médiane :value',['value'=>questionnaire_statistic_text($distribution['median'])]);
            $body.='<p>'.e($summary).'</p>';
            if(!$answered){$body.='<p>'.e(t('Aucune valeur renseignée.')).'</p>';continue;}
            if(!empty($question['numeric_choices'])){
                $body.='<table style="border:0"><tr><td style="border:0;width:49%;vertical-align:middle"><img src="'.questionnaire_chart_png($buckets,'ring',$answered).'" style="width:80mm;height:80mm" /></td><td style="border:0;width:51%;vertical-align:middle">'.questionnaire_frequency_table($buckets,$answered,true).'</td></tr></table>';
                $body.='<p class="muted">'.e(t('Pourcentages calculés sur les réponses renseignées.')).'</p>';
            }else{
                $maximum=max(array_column($buckets,'count'));
                foreach(array_chunk($buckets,10) as $part=>$chunk){
                    if($part)$body.='<pagebreak />'.$heading.'<p>'.e(t('Suite')).'</p>';
                    $body.='<p class="muted">'.e(t('Nombre de réponses par valeur, de la plus fréquente à la moins fréquente.')).'</p><img src="'.questionnaire_chart_png($chunk,'bars',$answered,$maximum).'" style="width:178mm;height:82mm" />'.questionnaire_frequency_table($chunk,$answered);
                }
            }
        }else{
            $body.='<p>'.count($group['responses']).' '.e(t('réponse(s)')).' · '.e(t('Dates : Europe/Zurich')).'</p><table style="font-size:9pt"><thead><tr><th style="width:23%">'.e(t('Nom / adresse IP')).'</th><th style="width:25%">'.e(t('Parcours / date')).'</th><th style="width:52%">'.e(t('Réponse donnée')).'</th></tr></thead><tbody>';
            foreach($group['responses'] as $response){
                $date=new DateTimeImmutable($response['date'],new DateTimeZone('UTC'));
                foreach(questionnaire_pdf_answer_chunks($response['value']) as $part=>$text){
                    $person=questionnaire_pdf_text($response['person']);
                    if(($response['ip']??'')!==''&&$response['ip']!==$response['person'])$person.='<br><small>'.questionnaire_pdf_text($response['ip']).'</small>';
                    if($part)$person.='<br><small>'.e(t('Suite')).'</small>';
                    $body.='<tr><td>'.$person.'</td><td>'.questionnaire_pdf_text($response['origin']).'<br><small>'.e($date->setTimezone(new DateTimeZone('Europe/Zurich'))->format('d.m.Y H:i')).'</small></td><td>'.($text===''?'—':questionnaire_pdf_text($text)).'</td></tr>';
                    if(strlen($body)>12_000_000)throw new LengthException('Réponses trop volumineuses pour un PDF. Utilisez le CSV.');
                }
            }
            $body.='</tbody></table>';
        }
        if(strlen($body)>12_000_000)throw new LengthException('Réponses trop volumineuses pour un PDF. Utilisez le CSV.');
    }
    return pdf_document(t('Synthèse des réponses'),$body);
}
