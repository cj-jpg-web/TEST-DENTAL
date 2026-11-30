<?php
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../apps/helpers/appUrl.php';

// Load environment-specific settings.
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->safeLoad();
date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'Asia/Manila');

class Database {
    private $servername;
    private $username;
    private $password;
    private $dbname;
    private $port;

    public function __construct() {
        $this->servername = $_ENV['DB_HOST'] ?? $_ENV['MYSQLHOST'] ?? 'localhost';
        $this->username   = $_ENV['DB_USER'] ?? $_ENV['MYSQLUSER'] ?? 'root';
        $this->password   = $_ENV['DB_PASSWORD'] ?? $_ENV['MYSQLPASSWORD'] ?? '';
        $this->dbname     = $_ENV['DB_NAME'] ?? $_ENV['MYSQLDATABASE'] ?? $_ENV['DATABASE_NAME'] ?? 'db-oaprms-system';
        $this->port       = $_ENV['DB_PORT'] ?? $_ENV['MYSQLPORT'] ?? '3306';
    }

    public function connect() {
        try {
            $dsn = "mysql:host={$this->servername};port={$this->port};dbname={$this->dbname}";
            $conn = new PDO($dsn, $this->username, $this->password);
            $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            return $conn;
        } catch(PDOException $e) {
            error_log("Database Connection Error: " . $e->getMessage());
            return null;
        }
    }
}
