<?php
require_once __DIR__ . '/config.php';

class Database {
    private $host = DB_HOST;
    private $user = DB_USER;
    private $pass = DB_PASS;
    private $dbname = DB_NAME;
    
    private $conn;
    private $stmt;
    private $error;
    private static $instance = null;
    
    // Singleton Pattern
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function __construct() {
        $dsn = 'mysql:host=' . $this->host . ';dbname=' . $this->dbname . ';charset=utf8mb4';
        $options = [
            // Persistent locally (saves a connect per request). Not on a live
            // shared host: each idle PHP worker would hold one open, and those
            // count toward the host's per-user MySQL connection limit.
            PDO::ATTR_PERSISTENT         => APP_ENV !== 'production',
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // FIX: Set EMULATE_PREPARES to true.
            // With false + native MySQL prepares, a param name used more than once
            // in a single SQL string (e.g. :date, :date) throws HY093.
            // With true, PDO does the substitution itself and handles duplicates safely.
            PDO::ATTR_EMULATE_PREPARES   => true,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4"
        ];
        
        try {
            $this->conn = new PDO($dsn, $this->user, $this->pass, $options);
            // Same clock and rules as local XAMPP on any server. NOW()/CURDATE()
            // must be Philippine time like PHP's date() (a host's MySQL is
            // usually on UTC), and the queries were written under XAMPP's
            // lenient sql_mode. Hosts default to strict mode, which turns
            // "no value for a column" into an error instead of a default.
            $this->conn->exec("SET time_zone = '+08:00', sql_mode = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION'");
        } catch(PDOException $e) {
            $this->error = $e->getMessage();
            error_log("Database Connection Error: " . $this->error);
            die("Connection failed. Please try again later.");
        }
    }
    
    // Prepare query
    public function query($sql) {
        // Reset stmt before every new prepare so no previous bindings linger
        $this->stmt = null;
        $this->stmt = $this->conn->prepare($sql);
        return $this;
    }
    
    // Bind values
    public function bind($param, $value, $type = null) {
        if (is_null($type)) {
            switch (true) {
                case is_int($value):
                    $type = PDO::PARAM_INT;
                    break;
                case is_bool($value):
                    $type = PDO::PARAM_BOOL;
                    break;
                case is_null($value):
                    $type = PDO::PARAM_NULL;
                    break;
                default:
                    $type = PDO::PARAM_STR;
            }
        }
        $this->stmt->bindValue($param, $value, $type);
        return $this;
    }
    
    // Execute
    public function execute() {
        try {
            return $this->stmt->execute();
        } catch (PDOException $e) {
            error_log("Query Execution Error: " . $e->getMessage());
            error_log("Failed Query: " . $this->stmt->queryString);
            throw $e;
        }
    }
    
    // Get multiple records
    public function resultSet() {
        $this->execute();
        return $this->stmt->fetchAll();
    }
    
    // Get single record
    public function single() {
        $this->execute();
        return $this->stmt->fetch();
    }
    
    // Get row count
    public function rowCount() {
        return $this->stmt->rowCount();
    }
    
    // Get last insert ID
    public function lastInsertId() {
        return $this->conn->lastInsertId();
    }
    
    // Transactions
    public function beginTransaction() {
        return $this->conn->beginTransaction();
    }
    
    public function commit() {
        return $this->conn->commit();
    }
    
    public function rollback() {
        return $this->conn->rollBack();
    }
    
    // Get connection for complex queries
    public function getConnection() {
        return $this->conn;
    }
    
    // Escape string (for legacy support)
    public function escapeString($string) {
        return addslashes($string);
    }
}

// Create global database instance
$db = Database::getInstance();
?>