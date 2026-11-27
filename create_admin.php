<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$config = require __DIR__ . '/config.php';
try {
    $pdo = new PDO(
        'mysql:host=' . $config['db_host'] . ';port=' . $config['db_port'] . ';dbname=' . $config['db_name'] . ';charset=utf8mb4',
        $config['db_user'],
        $config['db_pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (PDOException $exception) {
    fwrite(STDERR, "Database connection failed. Check config.php and import schema.sql first.\n");
    exit(1);
}

$username = trim((string)readline('Admin username: '));
if (!preg_match('/^[A-Za-z0-9._-]{3,80}$/', $username)) {
    fwrite(STDERR, "Use 3-80 letters, numbers, dots, underscores, or hyphens.\n");
    exit(1);
}

fwrite(STDOUT, 'Admin password (minimum 12 characters): ');
if (DIRECTORY_SEPARATOR === '\\') {
    $password = (string)fgets(STDIN);
} else {
    system('stty -echo');
    $password = (string)fgets(STDIN);
    system('stty echo');
    fwrite(STDOUT, PHP_EOL);
}
$password = rtrim($password, "\r\n");
if (strlen($password) < 12) {
    fwrite(STDERR, "Password must be at least 12 characters.\n");
    exit(1);
}

try {
    $statement = $pdo->prepare('INSERT INTO admins (username, password_hash) VALUES (:username, :password_hash)');
    $statement->execute(['username' => $username, 'password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
    fwrite(STDOUT, "Administrator account created. Sign in with this username.\n");
} catch (PDOException $exception) {
    fwrite(STDERR, "Could not create administrator. The username may already be in use.\n");
    exit(1);
}
