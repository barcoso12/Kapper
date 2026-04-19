<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

$pageTitle = "Agent Commission Reports";
require_once __DIR__ . '/src/db.php';
include 'public/includes/header.php';

include 'public/includes/sidebar.php';

// Access Control
if (!has_access('agent_reports', $user_permissions)) {
    header("Location: index.php");
    exit;
}

// Filters
$start_date = $_GET['start_date'] ?? date('Y-m-01');
$end_date = $_GET['end_date'] ?? date('Y-m-d');
$agent_id = $_GET['agent_id'] ?? '';

$transactions = [];
$allAgents = [];
$total_sales = 0;
$total_commission = 0;
$db_error = '';

try {
    // Fetch all active agents for filter
    $stmt = $conn->query("SELECT id, name FROM agents ORDER BY name ASC");
    $allAgents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Base query for commissions
    $sql = "SELECT s.id, s.created_at, s.total_amount, s.commission_amount, s.order_type, 
                   a.name as agent_name, c.full_name as customer_name, b.name as branch_name
            FROM sales s
            JOIN agents a ON s.agent_id = a.id
            LEFT JOIN customers c ON s.customer_id = c.id
            LEFT JOIN branches b ON s.branch_id = b.id
            WHERE DATE(s.created_at) BETWEEN :start AND :end";

    $params = [':start' => $start_date, ':end' => $end_date];

    if (!empty($agent_id)) {
        $sql .= " AND s.agent_id = :agent_id";
        $params[':agent_id'] = $agent_id;
    }

    $sql .= " ORDER BY s.created_at DESC";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Summary Stats
    foreach ($transactions as $t) {
        $total_sales += $t['total_amount'];
        $total_commission += $t['commission_amount'];
    }
} catch (PDOException $e) {
    $db_error = "Database error: " . $e->getMessage() . ". Please ensure you have run the migration at <a href='/migration_agent.php'>migration_agent.php</a>";
}
?>

<div class="container-fluid px-4 py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="text-warning mb-0"><i class="bi bi-graph-up-arrow me-2"></i>Agent Commission Reports</h1>
    </div>

    <?php if ($db_error): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= $db_error ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- Filters -->
    <div class="card bg-dark border-secondary mb-4">
        <div class="card-body">
            <form method="GET" class="row g-3">
                <div class="col-md-3">
                    <label class="form-label text-warning small fw-bold">Start Date</label>
                    <input type="date" name="start_date" class="form-control bg-dark text-light border-secondary" value="<?= $start_date ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label text-warning small fw-bold">End Date</label>
                    <input type="date" name="end_date" class="form-control bg-dark text-light border-secondary" value="<?= $end_date ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label text-warning small fw-bold">Filter by Agent</label>
                    <select name="agent_id" class="form-select bg-dark text-light border-secondary">
                        <option value="">All Agents</option>
                        <?php foreach ($allAgents as $agent): ?>
                            <option value="<?= $agent['id'] ?>" <?= ($agent_id == $agent['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($agent['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <button type="submit" class="btn btn-warning w-100">Apply Filters</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Summary Cards -->
    <div class="row g-3 mb-4">
        <div class="col-md-6">
            <div class="card bg-dark border-secondary">
                <div class="card-body text-center">
                    <h6 class="text-muted text-uppercase small fw-bold mb-1">Total Sales assisted by Agents</h6>
                    <h2 class="text-white mb-0">₱<?= number_format($total_sales, 2) ?></h2>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card bg-dark border-secondary">
                <div class="card-body text-center">
                    <h6 class="text-muted text-uppercase small fw-bold mb-1">Total Commission Earned</h6>
                    <h2 class="text-warning mb-0">₱<?= number_format($total_commission, 2) ?></h2>
                </div>
            </div>
        </div>
    </div>

    <!-- Transactions Table -->
    <div class="card bg-dark border-secondary">
        <div class="card-header border-secondary d-flex justify-content-between align-items-center">
            <h5 class="mb-0 text-warning">Commission Details</h5>
            <button class="btn btn-sm btn-outline-info" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print Report</button>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-dark table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Date & Time</th>
                            <th>Agent</th>
                            <th>Customer</th>
                            <th>Branch</th>
                            <th>Order Type</th>
                            <th class="text-end">Sale Amount</th>
                            <th class="text-end text-warning">Commission</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($transactions)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-4 text-muted">No transactions found for the selected filters.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($transactions as $t): ?>
                                <tr>
                                    <td><?= date('M d, Y h:i A', strtotime($t['created_at'])) ?></td>
                                    <td class="fw-bold text-info"><?= htmlspecialchars($t['agent_name']) ?></td>
                                    <td><?= htmlspecialchars($t['customer_name'] ?: 'Guest') ?></td>
                                    <td><?= htmlspecialchars($t['branch_name'] ?: '-') ?></td>
                                    <td><span class="badge bg-secondary"><?= $t['order_type'] ?></span></td>
                                    <td class="text-end">₱<?= number_format($t['total_amount'], 2) ?></td>
                                    <td class="text-end fw-bold text-warning">₱<?= number_format($t['commission_amount'], 2) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<style>
@media print {
    .sidebar, .btn, .card-header button, form { display: none !important; }
    .card { border: none !important; }
    body { background: white !important; color: black !important; }
    .text-warning, .text-info { color: black !important; }
    .table-dark { --bs-table-bg: transparent; color: black !important; }
}
</style>

<?php include 'public/includes/footer.php'; ?>
