<?php

declare(strict_types=1);

// Keep this order stable so an automatic icon stays with its course.
const COURSE_ICON_SUGGESTIONS=[
    'book-open'=>'Livre', 'atom'=>'Atome', 'pencil-ruler'=>'Dessin', 'globe-hemisphere-west'=>'Globe',
    'calculator'=>'Calculatrice', 'music-notes'=>'Musique', 'palette'=>'Peinture', 'flask'=>'Chimie',
    'leaf'=>'Feuille', 'microscope'=>'Microscope', 'translate'=>'Langues', 'code'=>'Informatique',
    'compass'=>'Boussole', 'camera'=>'Photographie', 'rocket'=>'Fusée', 'puzzle-piece'=>'Puzzle',
    'basketball'=>'Basketball', 'mountains'=>'Montagnes', 'lightbulb'=>'Ampoule', 'planet'=>'Planète',
    'gear'=>'Engrenage', 'film-strip'=>'Cinéma', 'headphones'=>'Casque', 'graduation-cap'=>'Diplôme',
];

function course_icon_catalog(): array
{
    static $catalog;
    if($catalog===null){
        $root=defined('APR_PUBLIC_ROOT')?APR_PUBLIC_ROOT:dirname(__DIR__).'/public';
        $catalog=json_decode(file_get_contents($root.'/assets/vendor/phosphor/catalog.json'),true,512,JSON_THROW_ON_ERROR);
    }
    return $catalog;
}

function course_icon_name(array $course): string
{
    $selected=$course['icon']??'';
    if($selected!=='' && isset(course_icon_catalog()[$selected]))return $selected;
    static $defaults;
    $defaults??=array_keys(COURSE_ICON_SUGGESTIONS+course_icon_catalog());
    return $defaults[max(0,(int)$course['id']-1)%count($defaults)];
}

function render_course_glyph(string $name): void
{
    ?><span class="course-glyph" aria-hidden="true">&#<?=course_icon_catalog()[$name][0]?>;</span><?php
}

function render_course_icon(array $course): void
{
    ?><span class="course-icon" style="--course:<?=e($course['accent'])?>"><?php render_course_glyph(course_icon_name($course)); ?></span><?php
}

function render_course_icon_field(array $course): void
{
    $current=$course['icon'];$suggestions=COURSE_ICON_SUGGESTIONS;
    if($current!=='' && isset(course_icon_catalog()[$current]) && !isset($suggestions[$current])){
        $suggestions[$current]=ucfirst(str_replace('-',' ',$current));
    }
    $automatic=course_icon_name(['id'=>$course['id']]);
    ?><div class="course-icon-field" data-icon-picker>
      <label for="course-icon-choice"><?=e(t('Icône du parcours'))?></label>
      <div class="course-icon-current"><span data-icon-preview><?php render_course_icon($course); ?></span>
        <select id="course-icon-choice" name="icon">
          <option value="" data-glyph="<?=course_icon_catalog()[$automatic][0]?>"><?=e(t('Automatique'))?></option>
          <?php foreach($suggestions as $key=>$label): ?><option value="<?=e($key)?>" data-glyph="<?=course_icon_catalog()[$key][0]?>" <?=$current===$key?'selected':''?>><?=e(t($label))?></option><?php endforeach; ?>
        </select>
      </div>
      <details data-icon-library hidden><summary><?=e(t('Catalogue Phosphor'))?> (<?=count(course_icon_catalog())?>)</summary>
        <label class="field"><span><?=e(t('Rechercher une icône'))?></span><input type="search" data-icon-search></label>
        <div class="icon-results" data-icon-results></div>
        <div class="icon-paging"><button type="button" data-icon-prev aria-label="<?=e(t('Précédent'))?>"><i class="bi bi-chevron-left"></i></button>
          <output aria-live="polite" data-icon-status data-empty="<?=e(t('Aucune icône trouvée.'))?>" data-error="<?=e(t('Impossible de charger le catalogue.'))?>"></output>
          <button type="button" data-icon-next aria-label="<?=e(t('Suivant'))?>"><i class="bi bi-chevron-right"></i></button></div>
      </details>
    </div><?php
}
