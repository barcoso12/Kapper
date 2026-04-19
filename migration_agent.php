<?php
require_once __DIR__ . '/src/db.php';

try {
    // 1. Create agents table
    $conn->exec("CREATE TABLE IF NOT EXISTS agents (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        contact VARCHAR(255),
        commission_rate DECIMAL(5,2) DEFAULT 0.00,
        is_active TINYINT(1) DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");

    // 2. Add assigned_agent_id to customers table
    // Check if column exists first
    $stmt = $conn->query("SHOW COLUMNS FROM customers LIKE 'assigned_agent_id'");
    if (!$stmt->fetch()) {
        $conn->exec("ALTER TABLE customers ADD COLUMN assigned_agent_id INT DEFAULT NULL AFTER email");
    }

    // 3. Add agent_id and commission_amount to sales table
    $stmt = $conn->query("SHOW COLUMNS FROM sales LIKE 'agent_id'");
    if (!$stmt->fetch()) {
        $conn->exec("ALTER TABLE sales ADD COLUMN agent_id INT DEFAULT NULL AFTER customer_id");
    }

    $stmt = $conn->query("SHOW COLUMNS FROM sales LIKE 'commission_amount'");
    if (!$stmt->fetch()) {
        $conn->exec("ALTER TABLE sales ADD COLUMN commission_amount DECIMAL(10,2) DEFAULT 0.00 AFTER total_amount");
    }

    echo "Migration completed successfully!";
} catch (PDOException $e) {
    die("Migration failed: " . $e->getMessage());
}
?>
