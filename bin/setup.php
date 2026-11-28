<?php

declare(strict_types=1);

require __DIR__ . '/../src/Core.php';
$db = Climate\Core::db();
foreach (explode(';', file_get_contents(__DIR__ . '/../migrations/001.sql')) as $sql) if (trim($sql) !== '') $db->exec($sql);
$email = trim(readline('Administrator email: '));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    exit("Invalid email\n");
}
fwrite(STDOUT, 'Password (minimum 14 characters): ');
system('stty -echo');
try {
    $password = trim(fgets(STDIN));
} finally {
    system('stty echo');
    echo"\n";
}
if (strlen($password) < 14) {
    exit("Password too short\n");
}
$db->beginTransaction();
$db->prepare('INSERT INTO tenants(name) VALUES (?)')->execute(['New installation']);
$tenant = $db->lastInsertId();
$db->prepare('INSERT INTO users(tenant_id,email,password_hash,role) VALUES (?,?,?,?)')->execute([$tenant, $email, password_hash($password, PASSWORD_ARGON2ID), 'admin']);
$uid = $db->lastInsertId();
$db->prepare('INSERT INTO zones(tenant_id,name,temperature) VALUES (?,?,?)')->execute([$tenant, 'Demo room', 20.4]);
$key = Climate\Core::token();
$db->prepare('INSERT INTO api_keys(user_id,token_hash) VALUES (?,?)')->execute([$uid, hash('sha256', $key)]);
$db->commit();
echo"API key (shown once): $key \n";
