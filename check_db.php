<?php
require_once __DIR__ . '/src/db.php';

try {
    $stmt = $conn->query("SHOW COLUMNS FROM customers LIKE 'assigned_agent_id'");
    $col = $stmt->fetch();
    echo "assigned_agent_id: " . ($col ? "EXISTS" : "MISSING") . "\n";

    $stmt = $conn->query("SHOW TABLES LIKE 'agents'");
    $tab = $stmt->fetch();
    echo "agents table: " . ($tab ? "EXISTS" : "MISSING") . "\n";

    if ($tab) {
        $stmt = $conn->query("SHOW COLUMNS FROM agents LIKE 'is_active'");
        $col = $stmt->fetch();
        echo "is_active: " . ($col ? "EXISTS" : "MISSING") . "\n";
    }

    $stmt = $conn->query("SHOW COLUMNS FROM sales LIKE 'agent_id'");
    $col = $stmt->fetch();
    echo "agent_id: " . ($col ? "EXISTS" : "MISSING") . "\n";

    $stmt = $conn->query("SHOW COLUMNS FROM sales LIKE 'commission_amount'");
    $col = $stmt->fetch();
    echo "commission_amount: " . ($col ? "EXISTS" : "MISSING") . "\n";

} catch (Exception $e) {
    echo "Error: " . $e->getMessage();
}
?>