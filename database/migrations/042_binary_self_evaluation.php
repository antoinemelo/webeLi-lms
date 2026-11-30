<?php
declare(strict_types=1);
return ['version'=>42,'name'=>'Autoévaluation Oui/Non','up'=>static function(PDO $pdo):void{
    $columns=$pdo->query('PRAGMA table_info(pathway_items)')->fetchAll(PDO::FETCH_COLUMN,1);
    if(!in_array('self_evaluation_binary',$columns,true))$pdo->exec('ALTER TABLE pathway_items ADD COLUMN self_evaluation_binary INTEGER NOT NULL DEFAULT 0 CHECK(self_evaluation_binary IN (0,1))');
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS touch_pathway_binary_after_update
        AFTER UPDATE OF self_evaluation_binary ON pathway_items WHEN NEW.updated_at IS OLD.updated_at
        BEGIN UPDATE pathway_items SET updated_at=strftime('%Y-%m-%d %H:%M:%f','now') WHERE id=NEW.id; END;");
}];
