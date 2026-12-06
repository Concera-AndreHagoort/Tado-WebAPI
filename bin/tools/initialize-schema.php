<?php
declare(strict_types=1);
// Fresh database only. Never invoke on an existing installation.
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0 || $argc !== 1) exit(1);
require __DIR__.'/../../src/Core.php';
try {
    $db = Climate\Core::db();
    if ($db->query('SHOW FULL TABLES')->fetch()) throw new RuntimeException('Database is not empty. Refusing fresh initialization.');
    $files = glob(__DIR__.'/../../migrations/*.sql');
    sort($files, SORT_STRING);
    if (count($files) !== 16) throw new RuntimeException('Unexpected migration inventory.');
    foreach ($files as $i => $file) {
        if (basename($file) !== sprintf('%03d.sql', $i+1)) throw new RuntimeException('Migration sequence gap.');
        foreach (explode(';', file_get_contents($file)) as $sql) {
            if (trim($sql) !== '') $db->exec($sql);
        }
        echo 'Applied '.basename($file).PHP_EOL;
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Schema initialization failed. Do not retry against a partially initialized database. Inspect the database privately.\n");
    exit(1);
}
