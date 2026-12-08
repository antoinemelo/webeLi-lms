<?php
declare(strict_types=1);
return ['version'=>43,'name'=>'Listes de tâches partagées et accès des coenseignants','up'=>static function(PDO $pdo):void{
    $columns=$pdo->query('PRAGMA table_info(pathway_items)')->fetchAll(PDO::FETCH_COLUMN,1);
    if(!in_array('todo_shared',$columns,true))$pdo->exec('ALTER TABLE pathway_items ADD COLUMN todo_shared INTEGER NOT NULL DEFAULT 0 CHECK(todo_shared IN (0,1))');
    if(!in_array('todo_generation',$columns,true))$pdo->exec('ALTER TABLE pathway_items ADD COLUMN todo_generation INTEGER NOT NULL DEFAULT 0');
    $hadAccessTable=(bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pathway_item_teachers'")->fetchColumn();
    $pdo->exec('CREATE TABLE IF NOT EXISTS pathway_item_teachers (
        pathway_item_id INTEGER NOT NULL REFERENCES pathway_items(id) ON DELETE CASCADE,
        teacher_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        PRIMARY KEY(pathway_item_id,teacher_id))');
    // Keep the access granted before this setting existed; later edits make the selection explicit.
    if(!$hadAccessTable)$pdo->exec("INSERT OR IGNORE INTO pathway_item_teachers SELECT pi.id,ct.teacher_id
        FROM pathway_items pi JOIN course_teachers ct ON ct.course_id=pi.course_id WHERE pi.access_mode='restricted'");
}];
