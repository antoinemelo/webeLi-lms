<?php

declare(strict_types=1);
require_once __DIR__.'/ContentBlock.php';
require_once __DIR__.'/TransferService.php';

function pdf_date_fr(?string $date): string
{
    if(!$date)return '—';$time=strtotime($date);if($time===false)return '—';
    if(function_exists('date_fr'))return date_fr($date,true);
    return date('d/m/Y',$time);
}

function pdf_meta(array $values): string
{
    return implode(' <span class="meta-separator">·</span> ',array_map(static fn(mixed $value):string=>'<span class="pill">'.e($value).'</span>',$values));
}

function pdf_sanitize_html(string $html): string
{
    return preg_replace('/[\x{10000}-\x{10FFFF}\x{200D}\x{20E3}\x{FE0E}\x{FE0F}]/u','',$html)??$html;
}

function pdf_document(string $title, string $body, bool $landscape = false): string
{
    $orientation=$landscape?'landscape':'portrait';
    return '<!doctype html><html lang="'.e(current_language()).'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.e($title).'</title><style>
    @page{size:A4 '.$orientation.';margin:14mm}*{box-sizing:border-box}body{margin:0;color:#29273b;font:12px/1.5 Arial,sans-serif}h1{margin:0 0 6px;font-size:25px}h2{margin:22px 0 8px;font-size:17px}h3{margin:16px 0 6px;font-size:14px}h4{font-size:13px}h5{font-size:12px}h6{font-size:11px}p{margin:5px 0}.muted{color:#706e80}.header{margin-bottom:18px;padding-bottom:12px;border-bottom:2px solid #6757df}.eyebrow{color:#6757df;font-size:10px;font-weight:bold;letter-spacing:1px;text-transform:uppercase}.meta{display:flex;flex-wrap:wrap;gap:7px;margin-top:9px}.pill{padding:3px 7px;border-radius:5px;background:#ece9ff;font-size:10px}.meta-separator{color:#8b879c;font-weight:bold}.notice{margin:12px 0;padding:9px;border-left:3px solid #6757df;background:#f5f3ff}.course-step-number{width:6%;text-align:center;white-space:nowrap}.course-skill-code{display:inline-block;margin-left:7px;padding:1px 5px;border-radius:3px;background:#ece9ff;color:#5344bb;font-size:8px;font-weight:bold;white-space:nowrap}.course-reference-legend{padding:7px 9px;border-left:3px solid #6757df;background:#f5f3ff}.course-reference-legend p{margin:0}.course-objective-legend{margin-bottom:12px}.course-skill-legend{margin-top:14px}hr.markdown-separator{margin:16px 0;border:0;border-top:1px solid #dcd9e5}.markdown-page-break{height:0;margin:0;border:0;break-after:page;page-break-after:always}table{width:100%;border-collapse:collapse}th,td{padding:8px;border:1px solid #dcd9e5;text-align:left;vertical-align:top}th{background:#ece9ff;font-size:10px;text-transform:uppercase}tr:nth-child(even){background:#fafafd}.markdown-table-wrap{margin:10px 0}.markdown-table{page-break-inside:auto}.markdown-table-weighted{table-layout:fixed}.markdown-table th,.markdown-table td{overflow-wrap:anywhere}.markdown-table th{font-size:11px;text-transform:none}.markdown-table tr{page-break-inside:avoid}.content{margin:13px 0;padding:12px;border:1px solid #dedbe7;border-radius:8px;break-inside:avoid}.content-markdown{break-inside:auto}.content img{max-width:100%;max-height:175mm}.content blockquote{margin:8px 0;padding:7px 10px;border-left:3px solid #6757df;background:#f5f3ff}.content pre{overflow-wrap:anywhere;padding:8px;background:#29273b;color:#fff;white-space:pre-wrap}.content code{font-family:monospace}.footer{margin-top:20px;padding-top:8px;border-top:1px solid #ddd;color:#777;font-size:9px}</style></head><body>'.$body.'</body></html>';
}

function course_summary_data(PDO $pdo, int $courseId, int $teacherId): array
{
    $query=$pdo->prepare('SELECT * FROM courses WHERE id=?');$query->execute([$courseId]);$course=$query->fetch(PDO::FETCH_ASSOC);if(!$course||!teacher_can_access_course($pdo,$courseId,$teacherId))throw new TransferException('Parcours introuvable.');
    $displayPositions=pathway_display_position_map($pdo,$courseId);
    $skillQuery=$pdo->prepare('SELECT i.pathway_item_id,s.id,s.code,s.title FROM item_skills i JOIN course_skills s ON s.id=i.skill_id JOIN pathway_items pi ON pi.id=i.pathway_item_id WHERE pi.course_id=? AND pi.framework_tracking_enabled=1');$skillQuery->execute([$courseId]);$skillsByItem=[];$usedSkills=[];
    foreach($skillQuery->fetchAll(PDO::FETCH_ASSOC) as $skill){$itemId=(int)$skill['pathway_item_id'];$skillsByItem[$itemId][]=$skill;$skillId=(int)$skill['id'];if(!isset($usedSkills[$skillId])){$usedSkills[$skillId]=$skill;$usedSkills[$skillId]['item_positions']=[];}$usedSkills[$skillId]['item_positions'][]=$displayPositions[$itemId]??'–';}
    foreach($skillsByItem as &$itemSkills)usort($itemSkills,fn(array $left,array $right):int=>pathway_natural_compare((string)$left['code'],(string)$right['code']));unset($itemSkills);
    foreach($usedSkills as &$usedSkill){$usedSkill['item_positions']=array_values(array_unique($usedSkill['item_positions'],SORT_REGULAR));usort($usedSkill['item_positions'],static fn(int|string $left,int|string $right):int=>$left===$right?0:($left==='–'?1:($right==='–'?-1:$left<=>$right)));}unset($usedSkill);
    $usedSkills=array_values($usedSkills);usort($usedSkills,fn(array $left,array $right):int=>pathway_natural_compare((string)$left['code'],(string)$right['code']));
    $objectives=pathway_objectives($pdo,$courseId);
    $items=$pdo->prepare('SELECT pi.*,p.title,p.estimated_minutes FROM pathway_items pi JOIN pages p ON p.id=pi.page_id WHERE pi.course_id=? ORDER BY pi.position,pi.id');$items->execute([$courseId]);
    $sections=pathway_group_sections(number_pathway_items_for_display(teacher_filter_pathway_items($pdo,$items->fetchAll(PDO::FETCH_ASSOC),$teacherId)),pathway_groups($pdo,$courseId),true);
    foreach($sections as &$section)$section['items']=array_values(array_filter($section['items'],static fn(array $item):bool=>(bool)$item['framework_tracking_enabled']));
    unset($section);
    return compact('course','sections','objectives','skillsByItem','usedSkills');
}

function course_pdf_html(PDO $pdo, int $courseId, int $teacherId): string
{
    ['course'=>$course,'sections'=>$sections,'objectives'=>$objectives,'skillsByItem'=>$skillsByItem,'usedSkills'=>$usedSkills]=course_summary_data($pdo,$courseId,$teacherId);
    $rows='';
    foreach($sections as $section){
        if($section['group'])$rows.='<tr class="course-group"><td colspan="4" style="background-color:#ece9ff;font-weight:bold">'.e($section['group']['title']).'</td></tr>';
        foreach($section['items'] as $item){$skillBadges=[];foreach($skillsByItem[(int)$item['id']]??[] as $skill)$skillBadges[]='<span class="course-skill-code">'.e($skill['code']).'</span>';$skillCodes=$skillBadges?' / '.implode(' · ',$skillBadges):'';$rows.='<tr><td class="course-step-number">'.e($item['display_position']??'–').'</td><td><strong>'.e($item['title']).'</strong>'.$skillCodes.'</td><td>'.e(pdf_date_fr($item['deadline'])).'</td><td>'.(int)$item['estimated_minutes'].' min</td></tr>';}
    }
    $objectiveLegend='';if($objectives)$objectiveLegend='<section class="course-reference-legend course-objective-legend"><p><strong>'.e(t('Objectifs')).' :</strong> '.e(implode(', ',array_map(fn(array $objective):string=>$objective['title'].' ('.implode(', ',$objective['item_positions']).')',$objectives))).'.</p></section>';
    $skillLegend='';if($usedSkills)$skillLegend='<section class="course-reference-legend course-skill-legend"><p><strong>'.e(t('Compétences')).' :</strong> '.e(implode(', ',array_map(fn(array $skill):string=>$skill['code'].' - '.$skill['title'].' ('.implode(', ',$skill['item_positions']).')',$usedSkills))).'.</p></section>';
    $body='<header class="header"><div class="eyebrow">'.e(t('Parcours pédagogique')).'</div><h1>'.e($course['title']).'</h1><p class="muted">'.e($course['description']).'</p><div class="meta">'.pdf_meta([t('Code').' '.$course['code'],t($course['archived']?'Archivé':'Actif')]).'</div></header>'.$objectiveLegend.'<table><thead><tr><th class="course-step-number"></th><th>'.e(t('Nom')).'</th><th>'.e(t('Échéance')).'</th><th>'.e(t('Durée')).'</th></tr></thead><tbody>'.$rows.'</tbody></table>'.$skillLegend.'<div class="footer">Export liike · '.e(date('d/m/Y H:i')).'</div>';
    return pdf_document(t('Parcours').' · '.$course['title'],$body,true);
}

function pdf_local_image(string $body): string
{
    if(!str_starts_with($body,'uploads/')&&!str_starts_with($body,'assets/'))return $body;
    $path=ContentBlock::localFile($body,APR_PUBLIC_ROOT);if(!$path||filesize($path)>10*1024*1024)return '';
    $data=file_get_contents($path);if($data===false)return $body;$mime=(string)(mime_content_type($path)?:'application/octet-stream');return 'data:'.$mime.';base64,'.base64_encode($data);
}

function pathway_page_pdf_item(PDO $pdo, int $itemId): ?array
{
    $query=$pdo->prepare('SELECT pi.*,p.title,p.summary,p.status,p.estimated_minutes,p.id AS page_id,c.title AS course_title,c.code AS course_code FROM pathway_items pi JOIN pages p ON p.id=pi.page_id JOIN courses c ON c.id=pi.course_id WHERE pi.id=?');
    $query->execute([$itemId]);
    $item=$query->fetch(PDO::FETCH_ASSOC);
    return $item?:null;
}

function pathway_page_pdf_render(PDO $pdo, array $item): string
{
    $itemId=(int)$item['id'];
    $tags=$pdo->prepare('SELECT t.name FROM tags t JOIN page_tags pt ON pt.tag_id=t.id WHERE pt.page_id=? ORDER BY t.name');$tags->execute([$item['page_id']]);
    $objectives=$pdo->prepare('SELECT title FROM page_objectives WHERE page_id=? ORDER BY position,id');$objectives->execute([$item['page_id']]);
    $skills=$pdo->prepare('SELECT s.code,s.title FROM course_skills s JOIN item_skills i ON i.skill_id=s.id WHERE i.pathway_item_id=? ORDER BY s.position');$skills->execute([$itemId]);
    $metaValues=[t('Étape :number',['number'=>$item['position']]),t($item['is_evaluation']?'Évaluation':'Activité'),(int)$item['estimated_minutes'].' min',t('Échéance').' '.pdf_date_fr($item['deadline']),t($item['status']==='ready'?'Prête':'Brouillon')];if((bool)($item['self_evaluation_enabled']??1))$metaValues[]=t('Autoévaluation');
    foreach($tags->fetchAll(PDO::FETCH_COLUMN) as $tag)$metaValues[]='#'.$tag;
    $meta=pdf_meta($metaValues);
    $body='<header class="header"><div class="eyebrow">'.e($item['course_title']).' · '.e($item['course_code']).'</div><h1>'.e($item['title']).'</h1><p class="muted">'.e($item['summary']).'</p><div class="meta">'.$meta.'</div></header>';
    if(trim((string)$item['instructions'])!=='')$body.='<div class="notice"><strong>'.e(t('Consigne propre au parcours')).'</strong>'.Markdown::render((string)$item['instructions']).'</div>';
    $objectiveRows=$objectives->fetchAll(PDO::FETCH_COLUMN);$skillRows=$skills->fetchAll(PDO::FETCH_ASSOC);
    if($objectiveRows||$skillRows){$body.='<h2>'.e(t('Objectifs et compétences')).'</h2>';if($objectiveRows)$body.='<p><strong>'.e(t('Objectifs')).' :</strong> '.e(implode(' · ',$objectiveRows)).'</p>';if($skillRows)$body.='<p><strong>'.e(t('Compétences')).' :</strong> '.e(implode(' · ',array_map(fn($skill)=>$skill['code'].' — '.$skill['title'],$skillRows))).'</p>';}
    $blocks=$pdo->prepare('SELECT * FROM page_blocks WHERE page_id=? ORDER BY position');$blocks->execute([$item['page_id']]);$body.='<h2>'.e(t('Contenu détaillé')).'</h2>';
    foreach($blocks->fetchAll(PDO::FETCH_ASSOC) as $block){$body.='<section class="content'.($block['type']==='markdown'?' content-markdown':'').'">';if($block['type']==='markdown')$body.=Qcm::renderStatic($block['body']);elseif($block['type']==='image')$body.='<img src="'.e(pdf_local_image($block['body'])).'" alt="'.e($block['image_alt']??$block['caption']).'"><p class="muted">'.e($block['caption']).'</p>';elseif($block['type']==='file')$body.='<strong>'.e(t('Fichier joint')).' :</strong> '.e($block['caption']?:basename($block['body'])).'<br><span class="muted">'.e($block['body']).'</span>';elseif($block['type']==='submission')$body.='<strong>'.e($block['caption']?:t('Travail à rendre')).'</strong>'.Markdown::render($block['body']).'<p>'.e(work_mode_label($block['submission_mode']).' · '.t($block['submission_required']?'Obligatoire':'Facultatif').' · '.t('Le texte est limité à 512 caractères.')).'</p>';else {$embed=Embed::parse($block['body']);$body.='<strong>'.e(t('Contenu intégré / vidéo')).' :</strong><br>'.($embed?'<a href="'.e($embed['url']).'">'.e($block['caption']?:($embed['title']?:$embed['url'])).'</a>':e(t('Intégration invalide : collez une URL http(s) ou un code iframe complet.')));} $body.='</section>';}
    $body.='<div class="footer">Export liike · '.e(date('d/m/Y H:i')).'</div>';return pdf_document($item['title'],$body,false);
}

function pathway_page_pdf_html(PDO $pdo, int $itemId, int $teacherId): string
{
    $item=pathway_page_pdf_item($pdo,$itemId);
    if(!$item||!teacher_can_access_item($pdo,(int)$item['id'],$teacherId))throw new TransferException('Étape introuvable.');
    $item['position']=pathway_item_display_position($pdo,$itemId)??'–';
    return pathway_page_pdf_render($pdo,$item);
}

function student_pathway_page_pdf_html(PDO $pdo, int $itemId, int $studentId): string
{
    if(!item_is_visible_to_student($pdo,$itemId,$studentId))throw new TransferException('Étape introuvable.');
    $item=pathway_page_pdf_item($pdo,$itemId);
    if(!$item||(bool)$item['is_evaluation']||!empty($item['is_controlled_exercise']))throw new TransferException('Étape introuvable.');
    $item['position']=pathway_item_display_position($pdo,$itemId,$studentId)??$item['position'];
    return pathway_page_pdf_render($pdo,$item);
}

function pdf_application_root(): string
{
    return is_file(APR_PUBLIC_ROOT.'/app/bootstrap.php')?APR_PUBLIC_ROOT:dirname(APR_PUBLIC_ROOT);
}

function pdf_vendor_autoload_path(?string $applicationRoot=null): ?string
{
    $root=rtrim($applicationRoot??pdf_application_root(),'/\\');
    foreach([$root.'/vendor/autoload.php',dirname($root).'/vendor/autoload.php'] as $candidate){
        if(is_file($candidate))return $candidate;
    }
    return null;
}

function load_pdf_engine(): void
{
    if(!extension_loaded('mbstring')||!extension_loaded('gd'))throw new TransferException('Le moteur PDF intégré nécessite les extensions PHP mbstring et gd. Utilisez l’aperçu imprimable.');
    if(!class_exists(\Mpdf\Mpdf::class,false)){
        $autoload=pdf_vendor_autoload_path();
        if($autoload===null)throw new TransferException('Le moteur PDF intégré est absent. Installez vendor/ à la racine de l’application ou dans son répertoire parent.');
        require_once $autoload;
    }
    if(!class_exists(\Mpdf\Mpdf::class))throw new TransferException('Le moteur PDF intégré ne peut pas être chargé. Utilisez l’aperçu imprimable.');
}

function render_pdf_bytes(string $html,bool $landscape=false): string
{
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    load_pdf_engine();
    require_once __DIR__.'/PdfAssets.php';
    $cache=pdf_application_root().'/storage/pdf-cache';
    if(!is_dir($cache)&&!mkdir($cache,0770,true)&&!is_dir($cache))throw new TransferException('Le cache du moteur PDF ne peut pas être créé.');
    try{
        preg_match('/<title>(.*?)<\/title>/si',$html,$title);
        preg_match('/<body[^>]*>(.*)<\/body>/si',$html,$body);
        $services=new \Mpdf\Container\SimpleContainer(['assetFetcher'=>new PdfAssets(APR_PUBLIC_ROOT)]);
        $pdf=new \Mpdf\Mpdf([
            'mode'=>'utf-8',
            'format'=>$landscape?'A4-L':'A4',
            'tempDir'=>$cache,
            'default_font'=>'dejavusans',
            'margin_left'=>14,
            'margin_right'=>14,
            'margin_top'=>14,
            'margin_bottom'=>14,
        ],$services);
        $pdf->SetTitle(strip_tags((string)($title?html_entity_decode($title[1],ENT_QUOTES|ENT_HTML5,'UTF-8'):'liike')));
        $pdf->WriteHTML('body{color:#29273b;font-family:dejavusans;font-size:10pt;line-height:1.45}h1{margin:0 0 5mm;font-size:22pt;color:#29273b}h2{margin:7mm 0 2.5mm;font-size:15pt;color:#29273b}h3{margin:5mm 0 2mm;font-size:12pt}h4{font-size:11pt}h5{font-size:10pt}h6{font-size:9pt}p{margin:1.5mm 0}.muted{color:#706e80}.header{margin-bottom:6mm;padding-bottom:4mm;border-bottom:1mm solid #6757df}.eyebrow{color:#6757df;font-size:8pt;font-weight:bold;letter-spacing:.7pt;text-transform:uppercase}.meta{margin-top:3mm}.pill{display:inline-block;padding:1.3mm 2.3mm;background-color:#ece9ff;font-size:8pt}.meta-separator{padding:0 1.5mm;color:#8b879c;font-weight:bold}.notice{margin:4mm 0;padding:3mm;border-left:1mm solid #6757df;background-color:#f5f3ff}.course-step-number{width:6%;text-align:center;white-space:nowrap}.course-skill-code{display:inline-block;margin-left:2mm;padding:.3mm 1.3mm;background-color:#ece9ff;color:#5344bb;font-size:7pt;font-weight:bold;white-space:nowrap}.course-reference-legend{padding:2mm 2.5mm;border-left:.8mm solid #6757df;background-color:#f5f3ff}.course-reference-legend p{margin:0}.course-objective-legend{margin-bottom:3.5mm}.course-skill-legend{margin-top:4mm}hr.markdown-separator{margin:5mm 0;border:0;border-top:.2mm solid #dcd9e5}.markdown-page-break{height:0;margin:0;border:0;page-break-after:always}table{width:100%;border-collapse:collapse}thead{display:table-header-group}th,td{padding:2.5mm;border:.2mm solid #dcd9e5;text-align:left;vertical-align:top}th{background-color:#ece9ff;font-size:8pt;text-transform:uppercase}tr:nth-child(even){background-color:#fafafd}.markdown-table-wrap{margin:3mm 0}.markdown-table{page-break-inside:auto}.markdown-table-weighted{table-layout:fixed}.markdown-table th,.markdown-table td{overflow-wrap:anywhere}.markdown-table th{font-size:8.5pt;text-transform:none}.markdown-table tr{page-break-inside:avoid}.content{margin:4mm 0;padding:4mm;border:.2mm solid #dedbe7;page-break-inside:avoid}.content-markdown{page-break-inside:auto}.content img{max-width:100%;max-height:175mm}.content blockquote{margin:2mm 0;padding:2mm 3mm;border-left:1mm solid #6757df;background-color:#f5f3ff}.content pre{padding:3mm;background-color:#29273b;color:#fff;white-space:pre-wrap}.content code{font-family:dejavusansmono}.footer{margin-top:7mm;padding-top:3mm;border-top:.2mm solid #ddd;color:#777;font-size:7pt}',\Mpdf\HTMLParserMode::HEADER_CSS);
        $pdfBody=pdf_sanitize_html($body[1]??$html);
        $pdf->WriteHTML($pdfBody,\Mpdf\HTMLParserMode::HTML_BODY);
        $bytes=$pdf->Output('',\Mpdf\Output\Destination::STRING_RETURN);
    }catch(Throwable $exception){
        throw new TransferException('La génération PDF a échoué. '.$exception->getMessage(),0,$exception);
    }
    if(!str_starts_with($bytes,'%PDF-')||strlen($bytes)<1000)throw new TransferException('La génération PDF a produit un document invalide.');
    return $bytes;
}

function send_pdf_download(string $html,string $filename,bool $landscape=false): never
{
    $bytes=render_pdf_bytes($html,$landscape);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/','-',basename($filename)).'"');
    header('Content-Length: '.strlen($bytes));
    header('Cache-Control: private, no-store');
    echo $bytes;
    exit;
}
