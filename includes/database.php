<?php
// Canonical database connection. Other modules may use db(), $conn or $db_error.
$dbHost = getenv('DB_HOST');
$dbUser = getenv('DB_USER');
$dbPass = getenv('DB_PASS');
$dbName = getenv('DB_NAME');
$isLoopbackRequest = PHP_SAPI === 'cli'
    || in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);

if (!$isLoopbackRequest && ($dbUser === false || $dbPass === false)) {
    $message = 'DB_USER and DB_PASS must be configured outside local development or CLI requests.';
    error_log($message);
    throw new RuntimeException($message);
}

define('DB_HOST', $dbHost !== false && $dbHost !== '' ? $dbHost : 'localhost');
define('DB_USER', $dbUser !== false ? $dbUser : 'root');
define('DB_PASS', $dbPass !== false ? $dbPass : '');
define('DB_NAME', $dbName !== false && $dbName !== '' ? $dbName : 'animal_clinic_management');

$sname = DB_HOST;
$uname = DB_USER;
$db_name = DB_NAME;

$conn = null;
$db_error = null;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $conn = mysqli_connect(DB_HOST, DB_USER, DB_PASS, DB_NAME);
} catch (mysqli_sql_exception $ex) {
    $db_error = 'Database connection is unavailable.';
    error_log('MySQLi connection failed: ' . $ex->getMessage());
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
        $auditUserId = isset($_SESSION['user_id']) && filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT)
            ? (int) $_SESSION['user_id']
            : null;
        $auditStatement = $pdo->prepare('SET @current_user_id = ?');
        $auditStatement->execute([$auditUserId]);
    }
    return $pdo;
}
