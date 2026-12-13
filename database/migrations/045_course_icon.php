<?php
declare(strict_types=1);

return [
    'version' => 45,
    'name' => 'Icône du parcours',
    'up' => static function (PDO $pdo): void {
        $columns=$pdo->query('PRAGMA table_info(courses)')->fetchAll(PDO::FETCH_COLUMN,1);
        if(!in_array('icon',$columns,true))$pdo->exec("ALTER TABLE courses ADD COLUMN icon TEXT NOT NULL DEFAULT ''");
    },
];
