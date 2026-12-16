<?php
/**
 * Database Singleton Handler
 */

namespace Core;

class Database {
    private static $instance = null;
    private $conn;

    private function __construct() {
        // Use existing constants from config.php
        $this->conn = new \mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
        if ($this->conn->connect_error) {
            error_log("Database connection failed: " . $this->conn->connect_error);
            throw new \Exception("Database connection failed.");
        }
        $this->conn->set_charset("utf8mb4");
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getConnection() {
        return $this->conn;
    }

    /**
     * Secure query execution with parameter binding
     */
    public function query($sql, $params = [], $types = "") {
        if (empty($params)) {
            $res = $this->conn->query($sql);
            if ($res === false) {
                throw new \Exception("Query Execution Failed: " . $this->conn->error);
            }
            return $res;
        }
        $stmt = $this->conn->prepare($sql);
        if (!$stmt) {
            throw new \Exception("Query Preparation Failed: " . $this->conn->error);
        }
        if ($types === "") {
            $types = str_repeat('s', count($params));
        }
        $stmt->bind_param($types, ...$params);
        $ok = $stmt->execute();
        if (!$ok) {
            $err = $stmt->error;
            $stmt->close();
            throw new \Exception("Query Execution Failed: " . $err);
        }
        
        $res = $stmt->get_result();
        if ($res === false) {
            if ($stmt->errno !== 0) {
                $err = $stmt->error;
                $stmt->close();
                throw new \Exception("Query Execution Failed: " . $err);
            }
            $stmt->close();
            return true;
        }
        $stmt->close();
        return $res;
    }
}
