<?php
// Crée un compte, ou change son mot de passe s'il existe. Usage : php deploy/adduser.php <identifiant>
declare(strict_types=1);
PHP_SAPI === 'cli' or exit("CLI uniquement.\n");
require __DIR__ . '/../lib.php';

$user = trim($argv[1] ?? '');
$user !== '' or exit("Usage : php deploy/adduser.php <identifiant>\n");
echo "Mot de passe pour $user (8 caractères min.) : ";
$pass = rtrim((string)fgets(STDIN), "\r\n");
strlen($pass) >= 8 or exit("Mot de passe trop court.\n");

$pdo = db() or exit("Base de données inaccessible (vérifier config.php).\n");
$pdo->prepare('INSERT INTO users (username, pass_hash) VALUES (?, ?) ON DUPLICATE KEY UPDATE pass_hash = VALUES(pass_hash)')
    ->execute([$user, password_hash($pass, PASSWORD_DEFAULT)]);
echo "OK : compte $user prêt.\n";
