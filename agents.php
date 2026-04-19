<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit;
}

$pageTitle = "Agents Management";
require_once __DIR__ . '/src/db.php';
include 'public/includes/header.php';

include 'public/includes/sidebar.php';

// Access Control
if (!has_access('agents', $user_permissions)) {
    header("Location: index.php");
    exit;
}

$errors = [];
$success = '';

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id = intval($_POST['id'] ?? 0);
    $name = trim($_POST['name'] ?? '');
    $contact = trim($_POST['contact'] ?? '');
    $commission_rate = floatval($_POST['commission_rate'] ?? 0);
    $is_active = isset($_POST['is_active']) ? 1 : 0;

    if ($action === 'create' || $action === 'edit') {
        if (empty($name)) $errors[] = "Agent name is required.";
        if ($commission_rate < 0) $errors[] = "Commission rate cannot be negative.";
    }

    if (empty($errors)) {
        if ($action === 'create') {
            $stmt = $conn->prepare("INSERT INTO agents (name, contact, commission_rate, is_active) VALUES (?, ?, ?, ?)");
            $stmt->execute([$name, $contact, $commission_rate, $is_active]);
            $success = "Agent added successfully.";
        } elseif ($action === 'edit' && $id > 0) {
            $stmt = $conn->prepare("UPDATE agents SET name = ?, contact = ?, commission_rate = ?, is_active = ? WHERE id = ?");
            $stmt->execute([$name, $contact, $commission_rate, $is_active, $id]);
            $success = "Agent updated successfully.";
        } elseif ($action === 'delete' && $id > 0) {
            // Check if agent has sales before deleting (optional, or just deactivate)
            $stmt = $conn->prepare("UPDATE agents SET is_active = 0 WHERE id = ?");
            $stmt->execute([$id]);
            $success = "Agent deactivated successfully.";
        }
    }
}

// Fetch agents
try {
    $search = trim($_GET['search'] ?? '');
    $params = [];
    $searchSql = '';
    if ($search !== '') {
        $searchSql = " WHERE name LIKE :s OR contact LIKE :s ";
        $params[':s'] = "%$search%";
    }
    $stmt = $conn->prepare("SELECT * FROM agents $searchSql ORDER BY name ASC");
    $stmt->execute($params);
    $agents = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // If the table doesn't exist, migration might not have run.
    $agents = [];
    $errors[] = "Database error: " . $e->getMessage() . ". Please ensure you have run the migration at <a href='/migration_agent.php'>migration_agent.php</a>";
}

$back_link = ($_SESSION['role_id'] == 2) ? 'public/pos.php' : 'index.php';
?>

<div class="container-fluid px-4 py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="text-warning mb-0"><i class="bi bi-people-fill me-2"></i>Agent Management</h1>
        <button type="button" class="btn btn-warning" data-bs-toggle="modal" data-bs-target="#agentModal" onclick="clearAgentModal()">
            <i class="bi bi-person-plus-fill me-2"></i>Add New Agent
        </button>
    </div>

    <?php if ($success): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($success) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= implode('<br>', array_map('htmlspecialchars', $errors)) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="card bg-dark border-secondary mb-4">
        <div class="card-body">
            <form method="GET" class="row g-3">
                <div class="col-md-10">
                    <div class="input-group">
                        <span class="input-group-text bg-secondary text-light border-secondary"><i class="bi bi-search"></i></span>
                        <input type="text" name="search" class="form-control bg-dark text-light border-secondary" placeholder="Search agents by name or contact..." value="<?= htmlspecialchars($search) ?>">
                    </div>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-outline-warning w-100">Search</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card bg-dark border-secondary">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-dark table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Contact Details</th>
                            <th>Commission Rate (%)</th>
                            <th>Status</th>
                            <th>Joined Date</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($agents)): ?>
                            <tr>
                                <td colspan="6" class="text-center py-4 text-muted">No agents found.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($agents as $agent): ?>
                                <tr>
                                    <td class="fw-bold text-warning"><?= htmlspecialchars($agent['name']) ?></td>
                                    <td><?= htmlspecialchars($agent['contact'] ?: '-') ?></td>
                                    <td><?= number_format($agent['commission_rate'], 2) ?>%</td>
                                    <td>
                                        <?php if ($agent['is_active']): ?>
                                            <span class="badge bg-success">Active</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger">Inactive</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= date('M d, Y', strtotime($agent['created_at'])) ?></td>
                                    <td class="text-end">
                                        <button class="btn btn-sm btn-outline-info me-1 edit-agent-btn" 
                                            data-agent='<?= htmlspecialchars(json_encode($agent), ENT_QUOTES, 'UTF-8') ?>'>
                                            <i class="bi bi-pencil-square"></i>
                                        </button>
                                        <button class="btn btn-sm btn-outline-danger" onclick="confirmDelete(<?= $agent['id'] ?>, '<?= addslashes(htmlspecialchars($agent['name'])) ?>')">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Agent Modal -->
<div class="modal fade" id="agentModal" tabindex="-1" aria-labelledby="agentModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content bg-dark text-light border-secondary">
            <form method="POST">
                <div class="modal-header border-secondary">
                    <h5 class="modal-title" id="agentModalLabel">Add New Agent</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="action" id="modalAction" value="create">
                    <input type="hidden" name="id" id="agentId" value="0">
                    
                    <div class="mb-3">
                        <label for="agentName" class="form-label text-warning">Full Name</label>
                        <input type="text" class="form-control bg-dark text-light border-secondary" id="agentName" name="name" required>
                    </div>
                    
                    <div class="mb-3">
                        <label for="agentContact" class="form-label text-warning">Contact Details</label>
                        <input type="text" class="form-control bg-dark text-light border-secondary" id="agentContact" name="contact">
                    </div>
                    
                    <div class="mb-3">
                        <label for="commissionRate" class="form-label text-warning">Commission Rate (%)</label>
                        <div class="input-group">
                            <input type="number" step="0.01" class="form-control bg-dark text-light border-secondary" id="commissionRate" name="commission_rate" value="0.00" required>
                            <span class="input-group-text bg-secondary text-light border-secondary">%</span>
                        </div>
                    </div>

                    <div class="mb-3 form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="isActive" name="is_active" checked>
                        <label class="form-check-label" for="isActive">Active Status</label>
                    </div>
                </div>
                <div class="modal-footer border-secondary">
                    <button type="button" class="btn btn-outline-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-warning">Save Agent</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
let agentModal;

document.addEventListener('DOMContentLoaded', function() {
    // Initialize the modal
    agentModal = new bootstrap.Modal(document.getElementById('agentModal'));

    // Handle Edit Button Clicks
    document.querySelectorAll('.edit-agent-btn').forEach(button => {
        button.addEventListener('click', function() {
            const agent = JSON.parse(this.dataset.agent);
            editAgent(agent);
        });
    });
});

function clearAgentModal() {
    document.getElementById('modalAction').value = 'create';
    document.getElementById('agentId').value = '0';
    document.getElementById('agentName').value = '';
    document.getElementById('agentContact').value = '';
    document.getElementById('commissionRate').value = '0.00';
    document.getElementById('isActive').checked = true;
    document.getElementById('agentModalLabel').innerText = 'Add New Agent';
    // Modal is shown via data-bs-toggle="modal" on the button
}

function editAgent(agent) {
    document.getElementById('modalAction').value = 'edit';
    document.getElementById('agentId').value = agent.id;
    document.getElementById('agentName').value = agent.name;
    document.getElementById('agentContact').value = agent.contact;
    document.getElementById('commissionRate').value = agent.commission_rate;
    document.getElementById('isActive').checked = agent.is_active == 1;
    document.getElementById('agentModalLabel').innerText = 'Edit Agent';
    
    if (agentModal) {
        agentModal.show();
    }
}

function confirmDelete(id, name) {
    if (confirm('Are you sure you want to deactivate agent "' + name + '"?')) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.innerHTML = `
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="${id}">
        `;
        document.body.appendChild(form);
        form.submit();
    }
}
</script>

<?php include 'public/includes/footer.php'; ?>
