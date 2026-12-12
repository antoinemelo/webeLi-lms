<?php
declare(strict_types=1);

return [
    'version' => 44,
    'name' => 'Étape à la une du parcours',
    'up' => static function (PDO $pdo): void {
        $columns = $pdo->query('PRAGMA table_info(courses)')->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array('featured_item_id', $columns, true)) {
            $pdo->exec('ALTER TABLE courses ADD COLUMN featured_item_id INTEGER REFERENCES pathway_items(id) ON DELETE SET NULL');
        }
    },
];
