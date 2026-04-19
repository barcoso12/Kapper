<?php   
session_start();
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$pageTitle = "Dashboard";
include __DIR__ . '/public/includes/header.php';
include __DIR__ . '/public/includes/sidebar.php';
require_once __DIR__ . '/src/db.php';
date_default_timezone_set('Asia/Manila');
$conn->exec("SET time_zone = '+08:00';");

// -------------------------------------------------------------
// FETCH DATA FOR TOP CARDS
// -------------------------------------------------------------
try {

    // 1. Today's Metrics (Sales & Count)
    $todayStmt = $conn->query("
        SELECT 
            COUNT(*) as txn_count, 
            COALESCE(SUM(total_amount), 0) as total_sales
        FROM sales 
        WHERE DATE(created_at) = CURDATE() AND status = 'Completed'
    ");
    $todayData = $todayStmt->fetch(PDO::FETCH_ASSOC);
    $todaySales = $todayData['total_sales'];
    $todayTxn = $todayData['txn_count'];
    $avgOrder = $todayTxn > 0 ? $todaySales / $todayTxn : 0;

    // 2. Monthly Sales
    $monthStmt = $conn->query("
        SELECT COALESCE(SUM(total_amount), 0) as total
        FROM sales
        WHERE MONTH(created_at) = MONTH(CURDATE()) 
          AND YEAR(created_at) = YEAR(CURDATE()) 
          AND status = 'Completed'
    ");
    $monthSales = $monthStmt->fetchColumn();

    // 3. Sales Trend (Last 7 Days)
    $trendStmt = $conn->query("
        SELECT DATE(created_at) as sale_date, SUM(total_amount) as daily_total
        FROM sales
        WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) 
          AND status = 'Completed'
        GROUP BY DATE(created_at)
        ORDER BY sale_date ASC
    ");
    $trendData = $trendStmt->fetchAll(PDO::FETCH_ASSOC);

    // Fill in missing dates for the chart
    $trendLabels = [];
    $trendValues = [];
    $last7Days = [];
    for ($i = 6; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-$i days"));
        $last7Days[$date] = 0;
    }
    foreach ($trendData as $row) {
        $last7Days[$row['sale_date']] = (float)$row['daily_total'];
    }
    foreach ($last7Days as $date => $val) {
        $trendLabels[] = date('M d', strtotime($date));
        $trendValues[] = $val;
    }

} catch (PDOException $e) {
    echo "<div class='alert alert-danger'>Dashboard error: " . $e->getMessage() . "</div>";
}

// -------------------------------------------------------------
// BEST SELLING PRODUCTS (TOP 5)
// -------------------------------------------------------------
$bestStmt = $conn->prepare("
    SELECT 
        COALESCE(p.name, 'Unknown Item') AS name,
        SUM(si.quantity) AS qty_sold
    FROM sale_items si
    JOIN sales s ON si.sale_id = s.id
    LEFT JOIN products p ON si.product_id = p.id
    WHERE s.status = 'Completed'
    GROUP BY si.product_id, p.name
    ORDER BY qty_sold DESC
    LIMIT 5
");
$bestStmt->execute();
$bestRows = $bestStmt->fetchAll(PDO::FETCH_ASSOC);

$bestLabels = array_column($bestRows, 'name');
$bestValues = array_column($bestRows, 'qty_sold');
?>

<style>
    @media (max-width: 768px) {
        .mobile-order-1 { order: 1; }
        .mobile-order-2 { order: 2; }
        .card-body .display-6 { font-size: 1.75rem; }
        .chart-container { height: auto !important; }
    }
</style>

<div class="container-fluid px-4">

    <!-- TOP METRICS -->
    <div class="row g-3 mb-4">

        <div class="col-12 col-sm-6 col-md-3">
            <div class="card bg-dark border-secondary shadow-sm h-100">
                <div class="card-body text-light">
                    <h5 class="text-warning"><i class="bi bi-cash-coin me-2"></i>Today's Sales</h5>
                    <p class="display-6">₱<?= number_format($todaySales, 2) ?></p>
                </div>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-md-3">
          <div class="card bg-dark border-secondary shadow-sm h-100">
            <div class="card-body text-light">
                <h5 class="text-info"><i class="bi bi-receipt me-2"></i>Transactions</h5>
                <p class="display-6"><?= number_format($todayTxn) ?></p>
                <small class="text-secondary">Today</small>
            </div>
          </div>
        </div>

        <div class="col-12 col-sm-6 col-md-3">
            <div class="card bg-dark border-secondary shadow-sm h-100">
                <div class="card-body text-light">
                    <h5 class="text-success"><i class="bi bi-calendar-check me-2"></i>Monthly Sales</h5>
                    <p class="display-6">₱<?= number_format($monthSales, 2) ?></p>
                    <small class="text-secondary"><?= date('F Y') ?></small>
                </div>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-md-3">
            <div class="card bg-dark border-secondary shadow-sm h-100">
                <div class="card-body text-light">
                    <h5 class="text-primary"><i class="bi bi-cart-check me-2"></i>Avg Order Value</h5>
                    <p class="display-6">₱<?= number_format($avgOrder, 2) ?></p>
                    <small class="text-secondary">Today</small>
                </div>
            </div>
        </div>

    </div>



   <!-- 2ND ROW -->
<div class="row mt-3">

    <!-- LEFT SIDE → SALES TREND -->
    <div class="col-12 col-lg-8 mb-4 mobile-order-2">
        <div class="card bg-dark border-secondary p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h4 class="text-warning mb-0">Sales Trend (Last 7 Days)</h4>
            </div>

            <canvas id="trendChart" style="max-height: 300px;"></canvas>
        </div>
    </div>

    <!-- RIGHT SIDE → BEST SELLING PRODUCTS -->
    <div class="col-12 col-lg-4 mb-4 mobile-order-1">
        <div class="card bg-dark border-secondary p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h4 class="text-warning mb-0">Best Selling Products</h4>
                <a href="public/best_selling_products.php" class="btn btn-sm btn-outline-light">View All</a>
            </div>

            <!-- Chart -->
            <canvas id="bestChart" style="max-height: 300px;"></canvas>

            <!-- Product List -->
            <ol class="mt-3 text-light">
                <?php if (empty($bestRows)): ?>
                    <li class="text-secondary">No sales data available.</li>
                <?php else: ?>
                    <?php foreach ($bestRows as $prod): ?>
                        <li><?= htmlspecialchars($prod['name']) ?> —
                            <strong><?= $prod['qty_sold'] ?></strong>
                        </li>
                    <?php endforeach; ?>
                <?php endif; ?>
            </ol>
        </div>
    </div>

</div>


</div>


<!-- Chart.js -->
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<script>
// BEST SELLING PRODUCTS
new Chart(document.getElementById('bestChart'), {
    type: 'pie',
    data: {
        labels: <?= json_encode($bestLabels) ?>,
        datasets: [{
            data: <?= json_encode($bestValues) ?>,
            borderWidth: 1
        }]
    },
    options: {
        plugins: {
            legend: { labels: { color: '#fff' }, position: 'bottom' }
        }
    }
});


// SALES TREND
new Chart(document.getElementById('trendChart'), {
    type: 'line',
    data: {
        labels: <?= json_encode($trendLabels) ?>,
        datasets: [{
            label: 'Daily Sales',
            data: <?= json_encode($trendValues) ?>,
            backgroundColor: 'rgba(246, 179, 19, 0.2)',
            borderColor: '#f6b313',
            borderWidth: 2,
            fill: true,
            tension: 0.3
        }]
    },
    options: {
        scales: {
            y: { ticks: { color: '#fff' }, beginAtZero: true, grid: { color: '#444' } },
            x: { ticks: { color: '#fff' }, grid: { color: '#444' } }
        },
        plugins: { legend: { labels: { color: '#fff' } } }
    }
});
</script>

<?php include __DIR__ . '/public/includes/footer.php'; ?>
