<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();
require_once __DIR__ . '/../src/db.php'; // $conn as PDO

// --- API: Handle AJAX Checkout (For Online & Sync) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['action']) && $_GET['action'] === 'checkout_api') {
    header('Content-Type: application/json');
    
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input) throw new Exception("Invalid JSON input");

        $cart = $input['cart'] ?? [];
        $payments = $input['payments'] ?? [];
        // Use session IDs if available (secure), otherwise fallback to input (for offline sync recovery)
        $user_id = $_SESSION['user_id'] ?? intval($input['user_id']);
        $branch_id = $_SESSION['branch_id'] ?? intval($input['branch_id']);
        $customer_id = !empty($input['customer_id']) ? intval($input['customer_id']) : null;
        
        $overall_discount_percent = floatval($input['overall_discount_percent'] ?? 0);
        $overall_discount_peso    = floatval($input['overall_discount_peso'] ?? 0);
        $order_type = $input['order_type'] ?? 'Cash';

        if ($user_id <= 0 || empty($cart) || empty($payments)) {
            throw new Exception("Invalid checkout data (User: $user_id, Cart Items: " . count($cart) . ")");
        }

        // --- TOTAL COMPUTATION ---
        $cart_total = 0;
        foreach ($cart as $item) {
            $price = floatval($item['price']);
            $qty = intval($item['qty']);
            $dp  = floatval($item['discount_percent'] ?? 0);
            $dps = floatval($item['discount_peso'] ?? 0);
            
            $subtotal = $price * $qty;
            $percent_deduction = ($dp > 0) ? ($subtotal * ($dp / 100)) : 0;
            $peso_deduction = ($dps > 0) ? ($dps * $qty) : 0;
            $total_discount = $percent_deduction + $peso_deduction;
            $item_total = max(0, $subtotal - $total_discount);
            $cart_total += $item_total;
        }

        $percent_discount_amount = ($overall_discount_percent > 0) ? ($cart_total * ($overall_discount_percent / 100)) : 0;
        $overall_discount_amount = $percent_discount_amount + $overall_discount_peso;
        $final_total = max(0, $cart_total - $overall_discount_amount);

        // --- SAVE SALE ---
        $conn->beginTransaction();

        $payment_methods_summary = implode(', ', array_unique(array_column($payments, 'method')));

        $sale_stmt = $conn->prepare("
            INSERT INTO sales
            (branch_id, user_id, customer_id, total_amount, payment_method,
             overall_discount_percent, overall_discount_peso, created_at, status, order_type)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), 'Completed', ?)
        ");
        $sale_stmt->execute([$branch_id, $user_id, $customer_id, $final_total, $payment_methods_summary, $overall_discount_percent, $overall_discount_peso, $order_type]);
        $sale_id = $conn->lastInsertId();

        $item_stmt = $conn->prepare("
            INSERT INTO sale_items
            (sale_id, product_id, price, quantity, total, discount_percent, discount_peso)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");

        $payment_stmt = $conn->prepare("INSERT INTO sale_payments (sale_id, payment_method, amount, reference_number) VALUES (?, ?, ?, ?)");

        // Inventory Statements
        $usage_select_stmt = $conn->prepare("SELECT inventory_item_id, default_usage FROM product_inventory_usage WHERE product_id = ?");
        $branch_item_finder_stmt = $conn->prepare("SELECT id FROM inventory_items WHERE product_id = ? AND branch_id = ? AND inventory_type = 'simple'");
        $log_usage_stmt = $conn->prepare("INSERT INTO sale_inventory_usage (sale_id, sale_item_id, inventory_item_id, quantity_used) VALUES (?, ?, ?, ?)");
        $inv_update_stmt = $conn->prepare("UPDATE inventory_items SET quantity = quantity - ? WHERE id = ? AND branch_id = ?");
        $prod_update_stmt = $conn->prepare("UPDATE products SET stocks = stocks - ? WHERE id = ?");

        foreach ($cart as $item) {
            $price = floatval($item['price']);
            $qty = intval($item['qty']);
            $dp  = floatval($item['discount_percent'] ?? 0);
            $dps = floatval($item['discount_peso'] ?? 0);

            $subtotal = $price * $qty;
            $percent_deduction = ($dp > 0) ? ($subtotal * ($dp / 100)) : 0;
            $peso_deduction = ($dps > 0) ? ($dps * $qty) : 0;
            $item_total = max(0, $subtotal - ($percent_deduction + $peso_deduction));

            $item_stmt->execute([$sale_id, $item['product_id'], $price, $qty, $item_total, $dp, $dps]);
            $sale_item_id = $conn->lastInsertId();

            // Update product stock
            $prod_update_stmt->execute([$qty, $item['product_id']]);

            // Inventory Usage
            $usage_select_stmt->execute([$item['product_id']]);
            $usage_rules = $usage_select_stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($usage_rules as $rule) {
                $main_warehouse_item_id = $rule['inventory_item_id'];
                $branch_item_finder_stmt->execute([$main_warehouse_item_id, $branch_id]);
                $branch_inventory_item = $branch_item_finder_stmt->fetch(PDO::FETCH_ASSOC);

                if ($branch_inventory_item) {
                    $branch_inventory_item_id = $branch_inventory_item['id'];
                    $used_qty = $rule['default_usage'] * $qty;
                    $inv_update_stmt->execute([$used_qty, $branch_inventory_item_id, $branch_id]);
                    $log_usage_stmt->execute([$sale_id, $sale_item_id, $branch_inventory_item_id, $used_qty]);
                }
            }
        }

        foreach ($payments as $p) {
            $payment_stmt->execute([$sale_id, $p['method'], $p['amount'], $p['reference_number'] ?? null]);
        }

        // Loyalty Points
        if ($customer_id && $final_total > 0) {
            $points_earned = floor($final_total / 100);
            if ($points_earned > 0) {
                $conn->prepare("UPDATE customers SET loyalty_points = loyalty_points + ? WHERE id = ?")->execute([$points_earned, $customer_id]);
                $conn->prepare("INSERT INTO loyalty_points_log (customer_id, sale_id, points_changed, reason) VALUES (?, ?, ?, ?)")->execute([$customer_id, $sale_id, $points_earned, 'Points earned from sale']);
            }
        }

        $conn->commit();
        echo json_encode(['status' => 'success', 'sale_id' => $sale_id, 'message' => 'Sale saved successfully']);

    } catch (Exception $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

// --- Loyalty System Schema Setup ---
try {
    $conn->exec("CREATE TABLE IF NOT EXISTS `customers` (`id` INT AUTO_INCREMENT PRIMARY KEY, `card_number` VARCHAR(50) UNIQUE, `full_name` VARCHAR(255) NOT NULL, `phone` VARCHAR(50), `email` VARCHAR(255), `loyalty_points` DECIMAL(10, 2) NOT NULL DEFAULT 0.00, `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB;");
    $conn->exec("CREATE TABLE IF NOT EXISTS `loyalty_points_log` (`id` INT AUTO_INCREMENT PRIMARY KEY, `customer_id` INT NOT NULL, `sale_id` INT, `points_changed` DECIMAL(10, 2) NOT NULL, `reason` VARCHAR(255), `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY `customer_id` (`customer_id`), KEY `sale_id` (`sale_id`)) ENGINE=InnoDB;");
    $conn->exec("ALTER TABLE `sales` ADD COLUMN `customer_id` INT NULL DEFAULT NULL AFTER `user_id`, ADD KEY `customer_id` (`customer_id`);");
} catch (PDOException $e) { if ($e->getCode() != '42S21') { error_log("Loyalty Schema Error: " . $e->getMessage()); } }

// --- Handle Test Login Form Submission ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['test_login'])) {
    $_SESSION['user_id'] = intval($_POST['user_id']);
    $_SESSION['branch_id'] = intval($_POST['branch_id']);
    $_SESSION['role_id'] = 2; 
    header("Location: " . basename($_SERVER['PHP_SELF']));
    exit;
}

// --- If no session, show a selection form for testing ---
if (!isset($_SESSION['user_id']) || !isset($_SESSION['branch_id'])) {
    $users = $conn->query("SELECT id, full_name, branch_id, assigned_branch_id FROM users WHERE is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);
    $branches = $conn->query("SELECT id, name FROM branches ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);
    $user_branch_map = [];
    foreach ($users as $user) {
        $accessible_branches = [];
        if ($user['branch_id']) $accessible_branches[] = (int)$user['branch_id'];
        if ($user['assigned_branch_id'] && $user['assigned_branch_id'] != $user['branch_id']) $accessible_branches[] = (int)$user['assigned_branch_id'];
        $user_branch_map[$user['id']] = array_unique($accessible_branches);
    }
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <title>POS Offline - Login</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    </head>
    <body class="bg-dark d-flex align-items-center justify-content-center vh-100">
        <div class="card bg-light" style="width: 400px;">
            <div class="card-body">
                <h4 class="card-title text-center mb-4">POS Offline Login</h4>
                <form method="POST">
                    <input type="hidden" name="test_login" value="1">
                    <div class="mb-3">
                        <label for="user_id" class="form-label">Select User</label>
                        <select name="user_id" id="user_id" class="form-select" required>
                            <option value="">-- Select a User --</option>
                            <?php foreach ($users as $user): ?>
                                <option value="<?= $user['id'] ?>"><?= htmlspecialchars($user['full_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="branch_id" class="form-label">Select Branch</label>
                        <select name="branch_id" id="branch_id" class="form-select" required disabled>
                            <option value="">-- Select a user first --</option>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-warning w-100">Start POS Session</button>
                </form>
            </div>
        </div>
        <script>
            const userBranchMap = <?= json_encode($user_branch_map) ?>;
            const allBranches = <?= json_encode($branches) ?>;
            document.getElementById('user_id').addEventListener('change', function() {
                const userId = this.value;
                const branchSelect = document.getElementById('branch_id');
                branchSelect.innerHTML = '<option value="">-- Select Branch --</option>';
                branchSelect.disabled = true;
                if (userId && userBranchMap[userId]) {
                    userBranchMap[userId].forEach(branchId => {
                        if (allBranches[branchId]) branchSelect.innerHTML += `<option value="${branchId}">${allBranches[branchId]}</option>`;
                    });
                    branchSelect.disabled = false;
                }
            });
        </script>
    </body>
    </html>
    <?php exit;
}

$pageTitle = "Offline POS";

// --- Handle Branch Switching ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['switch_branch'])) {
    $_SESSION['branch_id'] = intval($_POST['branch_id']);
    header("Location: " . basename($_SERVER['PHP_SELF']));
    exit;
}

// --- Get accessible branches ---
$current_user_id = intval($_SESSION['user_id']);
$user_stmt = $conn->prepare("SELECT branch_id, assigned_branch_id FROM users WHERE id = ?");
$user_stmt->execute([$current_user_id]);
$user_branch_info = $user_stmt->fetch(PDO::FETCH_ASSOC);
$accessible_branch_ids = [];
if ($user_branch_info) {
    if ($user_branch_info['branch_id']) $accessible_branch_ids[] = (int)$user_branch_info['branch_id'];
    if ($user_branch_info['assigned_branch_id']) $accessible_branch_ids[] = (int)$user_branch_info['assigned_branch_id'];
}
$accessible_branch_ids = array_unique($accessible_branch_ids);
$accessible_branches = [];
if (!empty($accessible_branch_ids)) {
    $in_clause = implode(',', array_fill(0, count($accessible_branch_ids), '?'));
    $branch_list_stmt = $conn->prepare("SELECT id, name FROM branches WHERE id IN ($in_clause) ORDER BY name");
    $branch_list_stmt->execute($accessible_branch_ids);
    $accessible_branches = $branch_list_stmt->fetchAll(PDO::FETCH_ASSOC);
}

// --- Branch info ---
$branch_id = intval($_SESSION['branch_id'] ?? 1);
$branchName = "Unknown Branch";
$stmt = $conn->prepare("SELECT name FROM branches WHERE id=?");
$stmt->execute([$branch_id]);
if ($b = $stmt->fetch(PDO::FETCH_ASSOC)) { $branchName = $b['name']; }

// --- Helpers ---
function e($s) { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function money($v){ return '₱'.number_format((float)$v,2); }

// --- Load Data for Offline Use ---
// 1. Categories
$categories_stmt = $conn->prepare("SELECT DISTINCT category FROM products WHERE branch_id = ? AND category IS NOT NULL AND category != '' ORDER BY category ASC");
$categories_stmt->execute([$branch_id]);
$categories = $categories_stmt->fetchAll(PDO::FETCH_COLUMN);

// 2. Products
$products_stmt = $conn->prepare("SELECT id, sku, name, price, stocks, image, category FROM products WHERE branch_id=? ORDER BY name LIMIT 1000");
$products_stmt->execute([$branch_id]);
$products = $products_stmt->fetchAll(PDO::FETCH_ASSOC);

// 3. Inventory
$inventory_items = $conn->prepare("SELECT * FROM inventory_items WHERE branch_id=? ORDER BY item_name");
$inventory_items->execute([$branch_id]);
$inventory_items = $inventory_items->fetchAll(PDO::FETCH_ASSOC);

// 4. Variants
$product_variants_map = [];
try{
    $pvq = $conn->query("SELECT id, product_id, variant_name, price FROM product_variants");
    foreach($pvq->fetchAll(PDO::FETCH_ASSOC) as $v){ $product_variants_map[$v['product_id']][] = $v; }
}catch(Exception $e){}

// 5. Customers (Preload for Offline Search)
$customers_stmt = $conn->query("SELECT id, full_name, card_number, phone, email, loyalty_points FROM customers ORDER BY full_name LIMIT 2000");
$customers_list = $customers_stmt->fetchAll(PDO::FETCH_ASSOC);

// --- Group Products ---
$grouped_products = [];
foreach ($products as $p) {
    $clean_name = $p['name'];
    $variant_label = 'Regular';
    if (preg_match('/^(.*?)\s*-\s*(Smallest|Small|Medium|Large)$/i', $p['name'], $matches)) {
        $clean_name = trim($matches[1]);
        $variant_label = ucfirst(strtolower($matches[2]));
    }
    if (!isset($grouped_products[$clean_name])) {
        $grouped_products[$clean_name] = [
            'is_group' => false, 'name' => $clean_name, 'image' => $p['image'], 'category' => $p['category'], 'variants' => []
        ];
    }
    $grouped_products[$clean_name]['variants'][] = array_merge($p, ['label' => $variant_label]);
    if (count($grouped_products[$clean_name]['variants']) > 1) { $grouped_products[$clean_name]['is_group'] = true; }
}

$_SESSION['cart'] = $_SESSION['cart'] ?? [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title><?= htmlspecialchars($pageTitle) ?> | Uppercup Coffee</title>
<link rel="icon" type="image/png" href="/public/assets/img/Uppercuplogo.png">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
body{background:#2f3438;color:#ddd;}
.product-card{background:#232526;border:1px solid #333;border-radius:6px;padding:8px;}
.cart-panel{background:#1f2224;border-radius:6px;padding:5px;border:1px solid #3a3a3a;}
.btn-gold{background:#f6b313;color:#111;}
.product-item{display:block;}
.low-stock{color:#ff6b6b;font-weight:700;}
.offline-badge { position: fixed; bottom: 10px; right: 10px; z-index: 9999; display: none; }
</style>
</head>
<body>
<div class="container-fluid p-3"> 

<div class="d-flex justify-content-between align-items-center mb-2">
    <h3 class="text-warning mb-0">
        <img src="/public/assets/img/Uppercuplogo.png" alt="Logo" style="height: 40px; margin-right: 10px;">
        Uppercup Coffee — Offline POS
    </h3>
    <div class="d-flex align-items-center gap-3">
        <div id="connection-status" class="badge bg-success">Online</div>
        <div id="live-clock" class="text-light fw-bold font-monospace"></div>
        <?php if (count($accessible_branches) > 1): ?>
            <form method="POST" class="d-flex align-items-center gap-2">
                <label for="branch_switcher" class="text-light">Branch:</label>
                <select name="branch_id" id="branch_switcher" class="form-select form-select-sm bg-dark text-light" onchange="this.form.submit()">
                    <?php foreach ($accessible_branches as $b): ?>
                        <option value="<?= $b['id'] ?>" <?= ($b['id'] == $branch_id) ? 'selected' : '' ?>><?= htmlspecialchars($b['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="hidden" name="switch_branch" value="1">
            </form>
        <?php else: ?>
            <h5 class="text-warning mb-0"><?= e($branchName) ?></h5>
        <?php endif; ?>
    </div>
</div>

<div class="row g-3">
<!-- Categories & Inventory -->
<div class="col-md-2">
    <div class="card bg-dark text-light mb-3 p-2">
        <h6>Categories</h6>
        <button class="btn btn-warning w-100 mb-2" onclick="filterCategory('all')">All</button>
        <?php foreach($categories as $category_name): ?>
            <button class="btn btn-outline-light w-100 mb-2" onclick="filterCategory('<?= e(strtolower($category_name)) ?>')"><?= e($category_name) ?></button>
        <?php endforeach; ?>
    </div>
    <div class="row g-2">
        <div class="col-12">
            <button class="btn btn-info w-100 text-dark fw-bold" data-bs-toggle="modal" data-bs-target="#inventoryModal"><i class="bi bi-box-seam me-2"></i> Inventory</button>
        </div>
        <div class="col-12">
            <button id="syncBtn" class="btn btn-primary w-100 fw-bold d-none" onclick="syncOfflineSales()">
                <i class="bi bi-cloud-upload me-2"></i> Sync Sales (<span id="syncCount">0</span>)
            </button>
        </div>
        <div class="col-12">
            <a href="pos.php" class="btn btn-outline-secondary w-100">Back to Standard POS</a>
        </div>
    </div>
</div>

<!-- Product Grid -->
<div class="col-md-7">
<div class="row g-4" id="productGrid">
<?php foreach($grouped_products as $group): ?>
<div class="col-lg-3 col-md-6 product-item" data-cat="<?= e(strtolower($group['category'])) ?>">
    <div class="product-card shadow-sm">
        <div style="width:100%; height:140px; overflow:hidden; background:#111;">
            <?php
            $serverPath = __DIR__ . "/../uploads/products/" . ($group['image'] ?? '');
            $imgURL = (!empty($group['image']) && file_exists($serverPath))?"/uploads/products/".$group['image']:"/public/assets/img/no-image.png";
            ?>
            <img src="<?= e($imgURL) ?>" style="width:100%;height:100%;object-fit:cover;">
        </div>
        <?php if ($group['is_group']): $first = $group['variants'][0]; ?>
            <div class="mt-2">
                <strong><?= e($group['name']) ?></strong><br>
                <select class="form-select form-select-sm mt-1 mb-1 variant-select bg-dark text-light border-secondary">
                    <?php foreach($group['variants'] as $v): ?>
                        <option value="<?= $v['id'] ?>" data-price="<?= $v['price'] ?>" data-stock="<?= $v['stocks'] ?>" data-name="<?= e($v['name']) ?>" data-variants='<?= json_encode($product_variants_map[$v['id']] ?? []) ?>'>
                            <?= e($v['label']) ?> - <?= money($v['price']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <small style="color: #ffcc00;" class="stock-display">Stock: <?= intval($first['stocks']) ?></small>
            </div>
            <button class="btn btn-warning w-100 mt-2 add-to-cart-btn group-add-btn" data-id="<?= $first['id'] ?>" data-name="<?= e($first['name']) ?>" data-price="<?= $first['price'] ?>" data-stock="<?= $first['stocks'] ?>">Add</button>
        <?php else: $p = $group['variants'][0]; ?>
            <div class="mt-2"><strong><?= e($p['name']) ?></strong><br><small class="text-warning fw-bold"><?= money($p['price']) ?></small><br><small style="color: #ffcc00;">Stock: <?= intval($p['stocks']) ?></small></div>
            <button class="btn btn-warning w-100 mt-2 add-to-cart-btn" data-id="<?= $p['id'] ?>" data-name="<?= e($p['name']) ?>" data-price="<?= $p['price'] ?>" data-stock="<?= $p['stocks'] ?>">Add</button>
        <?php endif; ?>
    </div>
</div>
<?php endforeach; ?>
</div>
</div>

<!-- Cart Panel -->
<div class="col-md-3">
<form id="checkoutForm" onsubmit="handleCheckout(event)">
    <div class="cart-panel">
        <h5 class="text-warning mb-1">Cart</h5>
        <div class="btn-group w-100 mb-1" role="group">
            <input type="radio" class="btn-check" name="order_type" id="typeCash" value="Cash" checked>
            <label class="btn btn-outline-warning btn-sm" for="typeCash">Cash</label>
            <input type="radio" class="btn-check" name="order_type" id="typeCharge" value="Charge">
            <label class="btn btn-outline-warning btn-sm" for="typeCharge">Charge</label>
        </div>
        <div class="text-center mb-1"><span class="text-light">Type: <strong id="orderTypeLabel" class="text-warning">Cash</strong></span></div>

        <!-- CUSTOMER SECTION -->
        <div id="customer-section" class="p-1 mb-1 border border-secondary rounded">
            <div class="d-flex justify-content-between align-items-center">
                <h6 class="text-light mb-0">Loyalty Card Members</h6>
                <button type="button" class="btn btn-sm btn-outline-warning" data-bs-toggle="modal" data-bs-target="#customerSearchModal">Select</button>
            </div>
            <div id="customerDisplay" class="mt-2 text-center text-muted">No customer selected</div>
            <input type="hidden" name="customer_id" id="customerIdInput">
        </div>

        <div style="max-height:380px; overflow:auto;">
        <table class="table table-sm table-borderless text-light mb-0" id="cartTable">
        <thead><tr><th>Item</th><th>Qty</th><th>Price</th><th>Total</th><th></th></tr></thead>
        <tbody></tbody>
        </table>
        </div>        
        <div class="mt-2 p-1 border-top border-secondary">
        <h6 class="text-light">Discounts</h6>
        <div class="d-flex gap-2">
        <input type="number" name="overall_discount_percent" id="overall_discount_percent" value="0" class="form-control form-control-sm" placeholder="%">
        <input type="number" name="overall_discount_peso" id="overall_discount_peso" value="0" class="form-control form-control-sm" placeholder="₱">
        </div>
        </div>
        <hr class="border-secondary my-1">
        <p class="mb-0">Subtotal: <strong id="cartSubtotal">₱0.00</strong></p>
        <p class="mb-0">Total: <strong id="cartTotal" class="text-warning">₱0.00</strong></p>
        
        <!-- Split Payment Section -->
        <div id="payment-section">
            <h6 class="text-light">Payments</h6>
            <div id="payment-lines"></div>
            <button type="button" id="add-payment-btn" class="btn btn-sm btn-outline-secondary w-100 mt-1">+ Add Payment</button>
            <p class="mt-1 mb-0">Total Paid: <strong id="totalPaid">₱0.00</strong></p>
            <p class="mb-0">Change: <strong id="changeDue" class="text-success">₱0.00</strong></p>
        </div>

        <button type="submit" class="btn btn-gold w-100 mt-2" id="checkoutBtn">Checkout — ₱0.00</button>
        <div id="checkoutMessage" class="mt-2"></div>
    </div>
</form>
</div>
</div>

<!-- Inventory Modal -->
<div class="modal fade" id="inventoryModal"><div class="modal-dialog modal-lg"><div class="modal-content bg-dark text-light">
<div class="modal-header"><h5>Inventory — <?= e($branchName) ?></h5><button class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
<div class="modal-body" style="max-height:400px; overflow-y:auto;">
<table class="table table-sm table-striped table-dark mb-0">
<thead><tr><th>Item</th><th>Qty</th><th>Min</th><th>Unit</th></tr></thead>
<tbody>
<?php foreach($inventory_items as $inv): ?>
<tr>
<td><?= e($inv['item_name']) ?></td>
<td><?= e($inv['quantity']??'—') ?><?php if(isset($inv['min_level'],$inv['quantity'])&&$inv['quantity']<=$inv['min_level']): ?><span class="badge bg-danger ms-1">Low</span><?php endif;?></td>
<td><?= e($inv['min_level']??'—') ?></td>
<td><?= e($inv['unit']??'') ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<div class="modal-footer"><button class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
</div></div></div>

<!-- Customer Search Modal -->
<div class="modal fade" id="customerSearchModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content bg-dark text-light">
            <div class="modal-header"><h5 class="modal-title text-warning">Search Members (Offline Capable)</h5><button class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <div class="input-group mb-3">
                    <input type="text" id="customerSearchInput" class="form-control bg-secondary text-light border-secondary" placeholder="Search by name or card number...">
                </div>
                <div class="table-responsive" style="max-height: 300px;">
                    <table class="table table-dark table-hover">
                        <thead><tr><th>Name</th><th>Card #</th><th>Points</th><th>Action</th></tr></thead>
                        <tbody id="customerSearchResults"><tr><td colspan="4" class="text-center text-muted">Start typing to search.</td></tr></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
// --- PRELOADED DATA ---
const allCustomers = <?= json_encode($customers_list) ?>;
const currentUserId = <?= intval($_SESSION['user_id']) ?>;
const currentBranchId = <?= intval($_SESSION['branch_id']) ?>;
let cart = [];

// --- OFFLINE / ONLINE STATUS ---
function updateStatus() {
    const statusEl = document.getElementById('connection-status');
    if (navigator.onLine) {
        statusEl.className = 'badge bg-success';
        statusEl.textContent = 'Online';
    } else {
        statusEl.className = 'badge bg-danger';
        statusEl.textContent = 'Offline';
    }
    updateSyncButton();
}
window.addEventListener('online', updateStatus);
window.addEventListener('offline', updateStatus);
updateStatus();

// --- SYNC LOGIC ---
function getOfflineSales() {
    return JSON.parse(localStorage.getItem('offline_sales') || '[]');
}

function updateSyncButton() {
    const sales = getOfflineSales();
    const btn = document.getElementById('syncBtn');
    document.getElementById('syncCount').textContent = sales.length;
    if (sales.length > 0) {
        btn.classList.remove('d-none');
    } else {
        btn.classList.add('d-none');
    }
}

async function syncOfflineSales() {
    const sales = getOfflineSales();
    if (sales.length === 0) return;
    
    const btn = document.getElementById('syncBtn');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Syncing...';

    let successCount = 0;
    let failedSales = [];

    for (const sale of sales) {
        try {
            const res = await fetch('?action=checkout_api', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify(sale)
            });
            const data = await res.json();
            if (data.status === 'success') {
                successCount++;
            } else {
                console.error('Sync error:', data.message);
                failedSales.push(sale);
            }
        } catch (e) {
            console.error('Network error during sync', e);
            failedSales.push(sale);
        }
    }

    localStorage.setItem('offline_sales', JSON.stringify(failedSales));
    updateSyncButton();
    btn.disabled = false;
    btn.innerHTML = '<i class="bi bi-cloud-upload me-2"></i> Sync Sales (' + failedSales.length + ')';
    
    if (successCount > 0) {
        alert(`Successfully synced ${successCount} sales.`);
    }
    if (failedSales.length > 0) {
        alert(`Failed to sync ${failedSales.length} sales. Check connection and try again.`);
    }
}

// --- CHECKOUT LOGIC ---
async function handleCheckout(e) {
    e.preventDefault();
    if (cart.length === 0) { alert('Cart is empty'); return; }

    const finalTotal = parseFloat(document.getElementById('cartTotal').textContent.replace('₱', ''));
    let totalPaid = 0;
    const payments = [];
    document.querySelectorAll('.payment-line').forEach(div => {
        const method = div.querySelector('.payment-method-select').value;
        const amount = parseFloat(div.querySelector('.payment-amount-input').value) || 0;
        const ref = div.querySelector('.payment-reference-input').value;
        totalPaid += amount;
        payments.push({method, amount, reference_number: ref});
    });

    if (totalPaid < finalTotal) { alert('Insufficient payment.'); return; }

    const payload = {
        cart: cart,
        payments: payments,
        user_id: currentUserId,
        branch_id: currentBranchId,
        customer_id: document.getElementById('customerIdInput').value,
        overall_discount_percent: document.getElementById('overall_discount_percent').value,
        overall_discount_peso: document.getElementById('overall_discount_peso').value,
        order_type: document.querySelector('input[name="order_type"]:checked').value
    };

    const msgDiv = document.getElementById('checkoutMessage');
    msgDiv.innerHTML = '<div class="alert alert-info p-1">Processing...</div>';

    if (navigator.onLine) {
        // Try Online First
        try {
            const res = await fetch('?action=checkout_api', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (data.status === 'success') {
                msgDiv.innerHTML = `<div class="alert alert-success p-1">Sale Saved! ID: ${data.sale_id}</div>`;
                resetCart();
                setTimeout(() => msgDiv.innerHTML = '', 3000);
            } else {
                throw new Error(data.message || 'Unknown error');
            }
        } catch (err) {
            console.warn("Online save failed, falling back to offline storage.", err);
            saveOffline(payload, msgDiv);
        }
    } else {
        // Offline Mode
        saveOffline(payload, msgDiv);
    }
}

function saveOffline(payload, msgDiv) {
    const sales = getOfflineSales();
    sales.push(payload);
    localStorage.setItem('offline_sales', JSON.stringify(sales));
    msgDiv.innerHTML = '<div class="alert alert-warning p-1">Offline: Sale queued locally.</div>';
    resetCart();
    updateSyncButton();
    setTimeout(() => msgDiv.innerHTML = '', 3000);
}

function resetCart() {
    cart = [];
    renderCart();
    document.getElementById('customerIdInput').value = '';
    document.getElementById('customerDisplay').innerHTML = 'No customer selected';
    document.getElementById('overall_discount_percent').value = 0;
    document.getElementById('overall_discount_peso').value = 0;
    document.getElementById('payment-lines').innerHTML = '';
    addPaymentLine();
}

// --- CART & UI LOGIC (Similar to pos.php) ---
document.addEventListener('change', function(e) {
    if (e.target.classList.contains('variant-select')) {
        const select = e.target;
        const card = select.closest('.product-card');
        const btn = card.querySelector('.group-add-btn');
        const stockDisplay = card.querySelector('.stock-display');
        const selectedOption = select.options[select.selectedIndex];
        btn.dataset.id = selectedOption.value;
        btn.dataset.name = selectedOption.dataset.name;
        btn.dataset.price = selectedOption.dataset.price;
        btn.dataset.stock = selectedOption.dataset.stock;
        stockDisplay.textContent = 'Stock: ' + parseInt(selectedOption.dataset.stock);
    }
});

document.querySelectorAll('.add-to-cart-btn').forEach(btn=>{
    btn.addEventListener('click',()=>{
        const id=parseInt(btn.dataset.id), name=btn.dataset.name, price=parseFloat(btn.dataset.price);
        let existing=cart.find(c=>c.product_id===id);
        if(existing) existing.qty++;
        else cart.push({product_id:id,name,price,qty:1,discount_percent:0,discount_peso:0});
        renderCart();
    });
});

document.addEventListener('click', function(e){
    if(e.target.matches('.remove-item-btn')){
        const key=parseInt(e.target.closest('tr').dataset.key);
        cart.splice(key,1); renderCart();
    }
});

document.addEventListener('input', function(e) {
    if (e.target.classList.contains('cart-qty')) {
        const key = parseInt(e.target.closest('tr').dataset.key);
        if (cart[key]) { cart[key].qty = parseInt(e.target.value) || 1; renderCart(); }
    }
    if (e.target.classList.contains('payment-amount-input')) calculateTotals();
});

function calculateTotals() {
    let subtotal=0, total=0;
    cart.forEach((c)=>{
        const qty = parseFloat(c.qty) || 0;
        const price = parseFloat(c.price) || 0;
        const discountPercent = parseFloat(c.discount_percent) || 0;
        const discountPeso = parseFloat(c.discount_peso) || 0;

        const percentDeduct = qty * price * (discountPercent / 100);
        const pesoDeduct = discountPeso * qty;
        
        subtotal += (qty * price); 
        total += (qty * price - percentDeduct - pesoDeduct);
    });
    const overallPercent=parseFloat(document.getElementById('overall_discount_percent').value)||0;
    const overallPeso=parseFloat(document.getElementById('overall_discount_peso').value)||0;
    total-=(overallPeso>0?overallPeso:0)+(overallPercent>0?total*(overallPercent/100):0);
    if(total<0) total=0;

    let totalPaid = 0;
    document.querySelectorAll('.payment-amount-input').forEach(input => totalPaid += parseFloat(input.value) || 0);
    const changeDue = totalPaid - total;

    document.getElementById('cartSubtotal').textContent='₱'+subtotal.toFixed(2);
    document.getElementById('cartTotal').textContent='₱'+total.toFixed(2);
    document.getElementById('checkoutBtn').textContent='Checkout — ₱'+total.toFixed(2);
    document.getElementById('totalPaid').textContent = '₱' + totalPaid.toFixed(2);
    document.getElementById('changeDue').textContent = '₱' + (changeDue > 0 ? changeDue.toFixed(2) : '0.00');
}

function renderCart(){
    const tbody=document.querySelector('#cartTable tbody');
    tbody.innerHTML='';
    cart.forEach((c,i)=>{
        const qty = parseFloat(c.qty) || 0;
        const price = parseFloat(c.price) || 0;
        const discountPercent = parseFloat(c.discount_percent) || 0;
        const discountPeso = parseFloat(c.discount_peso) || 0;

        const totalItem = (qty * price) - (qty * price * (discountPercent / 100)) - (discountPeso * qty);
        tbody.innerHTML+=`
        <tr data-key="${i}" class="align-middle">
            <td><strong>${c.name}</strong></td>
            <td><input type="number" class="cart-qty form-control form-control-sm" value="${qty}" min="1" style="width:60px;"></td>
            <td>${price}</td>
            <td class="text-end">${totalItem.toFixed(2)}</td>
            <td><button class="btn btn-sm btn-danger remove-item-btn">X</button></td>
        </tr>`;
    });
    calculateTotals();
}

document.getElementById('overall_discount_percent').addEventListener('input',calculateTotals);
document.getElementById('overall_discount_peso').addEventListener('input',calculateTotals);

// --- CUSTOMER SEARCH (LOCAL) ---
const customerSearchInput = document.getElementById('customerSearchInput');
const customerSearchResults = document.getElementById('customerSearchResults');
const customerDisplay = document.getElementById('customerDisplay');
const customerIdInput = document.getElementById('customerIdInput');

customerSearchInput.addEventListener('keyup', () => {
    const query = customerSearchInput.value.toLowerCase();
    if (query.length < 2) {
        customerSearchResults.innerHTML = '<tr><td colspan="4" class="text-center text-muted">Enter at least 2 characters.</td></tr>';
        return;
    }
    const matches = allCustomers.filter(c => 
        c.full_name.toLowerCase().includes(query) || 
        (c.card_number && c.card_number.includes(query))
    ).slice(0, 10);

    if (matches.length > 0) {
        let html = '';
        matches.forEach(cust => {
            html += `<tr>
                <td>${cust.full_name}</td>
                <td>${cust.card_number || 'N/A'}</td>
                <td>${parseFloat(cust.loyalty_points).toFixed(2)}</td>
                <td><button type="button" class="btn btn-sm btn-warning select-customer-btn" data-id="${cust.id}" data-name="${cust.full_name}" data-points="${cust.loyalty_points}">Select</button></td>
            </tr>`;
        });
        customerSearchResults.innerHTML = html;
    } else {
        customerSearchResults.innerHTML = '<tr><td colspan="4" class="text-center text-muted">No customers found.</td></tr>';
    }
});

customerSearchResults.addEventListener('click', e => {
    if (e.target.classList.contains('select-customer-btn')) {
        const btn = e.target;
        customerIdInput.value = btn.dataset.id;
        customerDisplay.innerHTML = `<div class="text-center"><strong class="text-light">${btn.dataset.name}</strong><br><small class="text-warning">Points: ${parseFloat(btn.dataset.points).toFixed(2)}</small><button type="button" class="btn btn-sm btn-link text-danger p-0 ms-2" onclick="clearCustomer()">Clear</button></div>`;
        document.body.classList.remove('modal-open');
        document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
    }
});

function clearCustomer() {
    customerIdInput.value = '';
    customerDisplay.innerHTML = 'No customer selected';
}

// --- PAYMENT LINES ---
const paymentLinesContainer = document.getElementById('payment-lines');
let paymentLineIndex = 0;
function addPaymentLine(method = 'Cash', amount = 0) {
    const lineId = paymentLineIndex++;
    const div = document.createElement('div');
    div.className = 'd-flex gap-1 mb-1 payment-line';
    div.innerHTML = `
        <select class="form-select form-select-sm payment-method-select">
            <option value="Cash">Cash</option><option value="GCash">GCash</option><option value="Card">Card</option><option value="Maya">Maya</option><option value="Gotyme">Gotyme</option><option value="BPI">BPI</option><option value="Metrobank">Metrobank</option>
        </select>
        <input type="number" class="form-control form-control-sm payment-amount-input" value="${amount}" placeholder="Amount" step="0.01">
        <input type="text" class="form-control form-control-sm payment-reference-input" placeholder="Reference" style="display: none;">
        <button type="button" class="btn btn-sm btn-danger remove-payment-btn">X</button>
    `;
    paymentLinesContainer.appendChild(div);
    const select = div.querySelector('.payment-method-select');
    const refInput = div.querySelector('.payment-reference-input');
    select.value = method;
    refInput.style.display = (method !== 'Cash') ? 'block' : 'none';
    select.addEventListener('change', (e) => { refInput.style.display = (e.target.value !== 'Cash') ? 'block' : 'none'; });
    div.querySelector('.remove-payment-btn').addEventListener('click', () => { div.remove(); calculateTotals(); });
    div.querySelector('.payment-amount-input').addEventListener('input', calculateTotals);
}
document.getElementById('add-payment-btn').addEventListener('click', () => addPaymentLine());
addPaymentLine();

// --- FILTER ---
let currentCategory = 'all';
function filterCategory(cat){
    currentCategory = cat;
    document.querySelectorAll('.product-item').forEach(it => {
        it.style.display = (currentCategory === 'all' || it.dataset.cat === currentCategory) ? 'block' : 'none';
    });
}

document.querySelectorAll('input[name="order_type"]').forEach(radio => {
    radio.addEventListener('change', (e) => {
        document.getElementById('orderTypeLabel').textContent = e.target.value;
    });
});

// --- CLOCK ---
function updateClock() {
    const now = new Date();
    document.getElementById('live-clock').textContent = now.toLocaleString('en-US', { weekday: 'short', year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' });
}
setInterval(updateClock, 1000);
updateClock();
updateSyncButton(); // Init sync button state
</script>
</body>
</html>