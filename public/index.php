<?php
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../src/Rbac.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$currentUser = $stmt->fetch();

if (!$currentUser) {
    session_destroy();
    header('Location: login.php');
    exit;
}

$role = $currentUser['role'];
$flash = '';

function logAudit(PDO $pdo, int $actorId, string $title, string $details): void {
    $s = $pdo->prepare("INSERT INTO audit_logs (actor_id, action_title, details) VALUES (?, ?, ?)");
    $s->execute([$actorId, $title, $details]);
}

// 1. EMPLOYEE / ANY USER: File Leave Request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['file_leave'])) {
    $start = new DateTime($_POST['start_date']);
    $end   = new DateTime($_POST['end_date']);
    if ($end < $start) {
        $flash = 'End date cannot be earlier than start date.';
    } else {
        $days = (int)$start->diff($end)->days + 1;
        $ins = $pdo->prepare("INSERT INTO leave_requests (user_id, leave_type, start_date, end_date, days_count, reason) VALUES (?, ?, ?, ?, ?, ?)");
        $ins->execute([
            $currentUser['id'],
            $_POST['leave_type'],
            $_POST['start_date'],
            $_POST['end_date'],
            $days,
            trim($_POST['reason'])
        ]);
        logAudit($pdo, (int)$currentUser['id'], 'Leave Filed', "{$currentUser['full_name']} filed {$days}d {$_POST['leave_type']} leave.");
        header('Location: index.php?msg=submitted');
        exit;
    }
}

// 2. EMPLOYEE: Cancel Own Pending Leave
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_leave'])) {
    $leaveId = (int)$_POST['leave_id'];
    $del = $pdo->prepare("DELETE FROM leave_requests WHERE id = ? AND user_id = ? AND status = 'Pending'");
    $del->execute([$leaveId, $currentUser['id']]);
    if ($del->rowCount() > 0) {
        logAudit($pdo, (int)$currentUser['id'], 'Leave Cancelled', "{$currentUser['full_name']} cancelled pending request #$leaveId.");
    }
    header('Location: index.php?msg=cancelled');
    exit;
}

// 3. HR / ADMIN: Approve or Reject Leave with Remarks
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['review_leave']) && Rbac::canReviewLeaves($role)) {
    $status  = $_POST['decision'] === 'Approved' ? 'Approved' : 'Rejected';
    $leaveId = (int)$_POST['leave_id'];
    $remarks = trim($_POST['hr_remarks'] ?? '');

    $pdo->beginTransaction();
    $reqStmt = $pdo->prepare("SELECT lr.*, u.full_name FROM leave_requests lr JOIN users u ON u.id = lr.user_id WHERE lr.id = ? AND lr.status = 'Pending' FOR UPDATE");
    $reqStmt->execute([$leaveId]);
    $req = $reqStmt->fetch();

    if ($req) {
        $upd = $pdo->prepare("UPDATE leave_requests SET status = ?, reviewed_by = ?, hr_remarks = ? WHERE id = ?");
        $upd->execute([$status, $currentUser['id'], $remarks !== '' ? $remarks : null, $leaveId]);

        if ($status === 'Approved') {
            $bal = $pdo->prepare("UPDATE users SET leave_balance = GREATEST(0, leave_balance - ?), status = 'On Leave' WHERE id = ?");
            $bal->execute([$req['days_count'], $req['user_id']]);
        }
        logAudit($pdo, (int)$currentUser['id'], "Leave $status", "{$currentUser['full_name']} marked {$req['full_name']}'s leave as $status.");
    }
    $pdo->commit();
    header('Location: index.php?msg=updated');
    exit;
}

// 4. HR / ADMIN: Adjust Leave Credits
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['adjust_credits']) && Rbac::canReviewLeaves($role)) {
    $targetId = (int)$_POST['user_id'];
    $newBal   = max(0, (int)$_POST['leave_balance']);
    $upd = $pdo->prepare("UPDATE users SET leave_balance = ? WHERE id = ?");
    $upd->execute([$newBal, $targetId]);
    logAudit($pdo, (int)$currentUser['id'], 'Credits Updated', "{$currentUser['full_name']} updated leave credits for user #$targetId to $newBal days.");
    header('Location: index.php?msg=credits_updated');
    exit;
}

// 5. ADMIN ONLY: Add User
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_employee']) && Rbac::canManageEmployees($role)) {
    $nextNum = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM users")->fetchColumn();
    $code = 'EMP-' . str_pad((string)$nextNum, 3, '0', STR_PAD_LEFT);
    $hash = password_hash('password', PASSWORD_BCRYPT);
    $ins = $pdo->prepare("INSERT INTO users (employee_code, full_name, email, password_hash, role, department, position, leave_balance) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $ins->execute([
        $code,
        trim($_POST['full_name']),
        trim($_POST['email']),
        $hash,
        $_POST['role'],
        trim($_POST['department']),
        trim($_POST['position']),
        (int)$_POST['leave_balance']
    ]);
    logAudit($pdo, (int)$currentUser['id'], 'User Provisioned', "Admin created account for {$_POST['full_name']} ({$_POST['role']}).");
    header('Location: index.php?msg=emp_added');
    exit;
}

// 6. ADMIN ONLY: Change User Role or Delete User
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_role']) && Rbac::canManageEmployees($role)) {
    $targetId = (int)$_POST['user_id'];
    $newRole  = in_array($_POST['new_role'], ['Admin', 'HR', 'Employee'], true) ? $_POST['new_role'] : 'Employee';
    if ($targetId !== (int)$currentUser['id']) {
        $pdo->prepare("UPDATE users SET role = ? WHERE id = ?")->execute([$newRole, $targetId]);
        logAudit($pdo, (int)$currentUser['id'], 'Role Changed', "Admin changed user #$targetId role to $newRole.");
    }
    header('Location: index.php?msg=role_updated');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user']) && Rbac::canManageEmployees($role)) {
    $targetId = (int)$_POST['user_id'];
    if ($targetId !== (int)$currentUser['id']) {
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$targetId]);
        logAudit($pdo, (int)$currentUser['id'], 'User Removed', "Admin deleted user #$targetId.");
    }
    header('Location: index.php?msg=user_deleted');
    exit;
}

// Shared Queries
$employees = $pdo->query("SELECT * FROM users ORDER BY id ASC")->fetchAll();
$allLeaves = $pdo->query("
    SELECT lr.*, u.full_name, u.department, u.employee_code, r.full_name AS reviewer_name
    FROM leave_requests lr
    JOIN users u ON u.id = lr.user_id
    LEFT JOIN users r ON r.id = lr.reviewed_by
    ORDER BY lr.id DESC
")->fetchAll();

$myLeaves = array_values(array_filter($allLeaves, fn($r) => (int)$r['user_id'] === (int)$currentUser['id']));
$pendingLeaves = array_values(array_filter($allLeaves, fn($r) => $r['status'] === 'Pending'));
$approvedLeaves = array_values(array_filter($allLeaves, fn($r) => $r['status'] === 'Approved'));
$auditLogs = $pdo->query("SELECT * FROM audit_logs ORDER BY id DESC LIMIT 8")->fetchAll();

// Department breakdown for HR/Admin
$deptCounts = [];
foreach ($employees as $e) {
    $deptCounts[$e['department']] = ($deptCounts[$e['department']] ?? 0) + 1;
}

$roleClass = 'role-' . strtolower($role);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($role) ?> Dashboard | PulseHR</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body class="<?= htmlspecialchars($roleClass) ?>">
  <div class="app-shell">
    <!-- ROLE-TAILORED SIDEBAR -->
    <aside class="sidebar">
      <div>
        <div class="brand-badge">
          <div class="brand-icon">HR</div>
          <span>PulseHR</span>
        </div>

        <div class="role-banner">
          <span><?= strtoupper(htmlspecialchars($role)) ?> PORTAL</span>
          <span class="badge badge-theme"><?= htmlspecialchars($currentUser['employee_code']) ?></span>
        </div>

        <nav class="nav-list">
          <?php if ($role === 'Admin'): ?>
            <a href="#admin-kpis" class="nav-item active">System Overview</a>
            <a href="#admin-users" class="nav-item">User &amp; Role Management</a>
            <a href="#admin-leaves" class="nav-item">All Leave Requests</a>
            <a href="#admin-audit" class="nav-item">System Audit Logs</a>
            <a href="metrics.php" target="_blank" class="nav-item">Prometheus Metrics</a>
            <a href="api/leaves.php" target="_blank" class="nav-item">REST API Endpoint</a>
          <?php elseif ($role === 'HR'): ?>
            <a href="#hr-kpis" class="nav-item active">HR Overview</a>
            <a href="#hr-queue" class="nav-item">Approval Queue (<?= count($pendingLeaves) ?>)</a>
            <a href="#hr-roster" class="nav-item">Employee &amp; Credits</a>
            <a href="#hr-history" class="nav-item">All Leave History</a>
          <?php else: ?>
            <a href="#emp-kpis" class="nav-item active">My Workspace</a>
            <a href="#emp-apply" class="nav-item">Apply for Leave</a>
            <a href="#emp-history" class="nav-item">My Leave History</a>
            <a href="#emp-colleagues" class="nav-item">Team Directory</a>
          <?php endif; ?>
        </nav>
      </div>

      <div class="user-box">
        <div style="font-weight:700; font-size:0.95rem;"><?= htmlspecialchars($currentUser['full_name']) ?></div>
        <div style="color:var(--muted); font-size:0.8rem; margin: 3px 0 12px;">
          <?= htmlspecialchars($currentUser['position']) ?> &bull; <?= htmlspecialchars($currentUser['department']) ?>
        </div>
        <a href="logout.php" class="btn btn-ghost btn-sm" style="width:100%;">Switch Account / Logout</a>
      </div>
    </aside>

    <!-- MAIN CONTENT -->
    <main class="main-area">
      <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success">
          <?php
            echo match($_GET['msg']) {
                'submitted'       => 'Leave request submitted successfully!',
                'cancelled'       => 'Pending leave request cancelled.',
                'updated'         => 'Leave status and remarks updated.',
                'credits_updated' => 'Employee leave credits updated.',
                'emp_added'       => 'New employee account provisioned.',
                'role_updated'    => 'User role updated.',
                'user_deleted'    => 'User account removed.',
                default           => 'Action completed.'
            };
          ?>
        </div>
      <?php endif; ?>

      <?php if ($flash): ?>
        <div class="alert alert-error"><?= htmlspecialchars($flash) ?></div>
      <?php endif; ?>

      <!-- =========================================================
           1. ADMIN DASHBOARD (SYSTEM CONTROL, RBAC, AUDIT & OPS)
           ========================================================= -->
      <?php if ($role === 'Admin'): ?>
        <div class="hero-strip" id="admin-kpis">
          <div>
            <span class="badge badge-theme" style="margin-bottom:8px;">ADMINISTRATOR COMMAND CENTER</span>
            <h1 style="font-size:1.7rem; letter-spacing:-0.02em;">System Governance &amp; Workforce Control</h1>
            <p style="color:var(--muted); font-size:0.9rem;">Manage user accounts, assign RBAC roles, monitor audit logs, and inspect DevOps endpoints.</p>
          </div>
          <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <a href="metrics.php" target="_blank" class="btn btn-ghost btn-sm">Open /metrics.php</a>
            <a href="api/leaves.php" target="_blank" class="btn btn-ghost btn-sm">Open /api/leaves.php</a>
          </div>
        </div>

        <section class="stats-grid">
          <div class="stat-card">
            <div class="stat-label">Total System Users</div>
            <div class="stat-value"><?= count($employees) ?></div>
            <div class="stat-sub">Across <?= count($deptCounts) ?> departments</div>
          </div>
          <div class="stat-card">
            <div class="stat-label">Pending Leave Queue</div>
            <div class="stat-value" style="color:#fbbf24;"><?= count($pendingLeaves) ?></div>
            <div class="stat-sub">Awaiting HR/Admin review</div>
          </div>
          <div class="stat-card">
            <div class="stat-label">Total Leave Credits Pool</div>
            <div class="stat-value" style="color:#38bdf8;"><?= array_sum(array_column($employees, 'leave_balance')) ?></div>
            <div class="stat-sub">Combined days across staff</div>
          </div>
          <div class="stat-card">
            <div class="stat-label">Admin Personal Balance</div>
            <div class="stat-value" style="color:#34d399;"><?= (int)$currentUser['leave_balance'] ?>d</div>
            <div class="stat-sub">Role: Admin (Full Access)</div>
          </div>
        </section>

        <!-- ADD USER & ROLE MANAGEMENT -->
        <section class="panel" id="admin-users">
          <div class="panel-header">
            <h2 class="panel-title">User Provisioning &amp; RBAC Role Assignment</h2>
            <input type="text" class="search-input" placeholder="Search staff..." onkeyup="filterTable(this, 'admin-users-table')">
          </div>

          <form method="POST" style="display:grid; grid-template-columns: repeat(6, 1fr); gap:10px; margin-bottom:20px;">
            <input type="text" name="full_name" placeholder="Full Name" required>
            <input type="email" name="email" placeholder="Work Email" required>
            <input type="text" name="department" placeholder="Department" required>
            <input type="text" name="position" placeholder="Job Title" required>
            <select name="role">
              <option value="Employee">Role: Employee</option>
              <option value="HR">Role: HR</option>
              <option value="Admin">Role: Admin</option>
            </select>
            <div style="display:flex; gap:8px;">
              <input type="number" name="leave_balance" value="15" min="0" max="60" title="Initial Credits" required>
              <button type="submit" name="add_employee" class="btn btn-primary" style="width:auto; white-space:nowrap;">+ Create</button>
            </div>
          </form>

          <div class="table-wrap">
            <table id="admin-users-table">
              <thead>
                <tr>
                  <th>User</th>
                  <th>Department / Position</th>
                  <th>Credits</th>
                  <th>Assign RBAC Role</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($employees as $emp): ?>
                  <tr>
                    <td>
                      <span class="avatar"><?= strtoupper(substr($emp['full_name'], 0, 2)) ?></span>
                      <strong><?= htmlspecialchars($emp['full_name']) ?></strong> (<?= htmlspecialchars($emp['employee_code']) ?>)
                      <div style="font-size:0.78rem; color:var(--muted); margin-left:44px;"><?= htmlspecialchars($emp['email']) ?></div>
                    </td>
                    <td><?= htmlspecialchars($emp['department']) ?> &bull; <span style="color:var(--muted);"><?= htmlspecialchars($emp['position']) ?></span></td>
                    <td><strong><?= (int)$emp['leave_balance'] ?> days</strong></td>
                    <td>
                      <?php if ((int)$emp['id'] !== (int)$currentUser['id']): ?>
                        <form method="POST" style="display:flex; gap:6px; max-width:210px;">
                          <input type="hidden" name="user_id" value="<?= (int)$emp['id'] ?>">
                          <select name="new_role" style="padding:6px 10px; font-size:0.82rem;">
                            <option value="Employee" <?= $emp['role'] === 'Employee' ? 'selected' : '' ?>>Employee</option>
                            <option value="HR" <?= $emp['role'] === 'HR' ? 'selected' : '' ?>>HR</option>
                            <option value="Admin" <?= $emp['role'] === 'Admin' ? 'selected' : '' ?>>Admin</option>
                          </select>
                          <button type="submit" name="update_role" class="btn btn-ghost btn-sm">Save</button>
                        </form>
                      <?php else: ?>
                        <span class="badge badge-theme">Current Admin</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if ((int)$emp['id'] !== (int)$currentUser['id']): ?>
                        <form method="POST" onsubmit="return confirm('Remove this user account?');">
                          <input type="hidden" name="user_id" value="<?= (int)$emp['id'] ?>">
                          <button type="submit" name="delete_user" class="btn btn-sm btn-reject">Delete</button>
                        </form>
                      <?php else: ?>
                        —
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>

        <!-- SYSTEM AUDIT FEED + LEAVE OVERRIDE -->
        <div class="grid-even">
          <section class="panel" id="admin-audit">
            <div class="panel-header">
              <h2 class="panel-title">Recent System Audit Logs</h2>
              <span class="pill">Live Activity</span>
            </div>
            <?php foreach ($auditLogs as $log): ?>
              <div class="feed-item">
                <div style="display:flex; justify-content:space-between; font-size:0.82rem;">
                  <strong style="color:var(--theme);"><?= htmlspecialchars($log['action_title']) ?></strong>
                  <span style="color:var(--muted);"><?= htmlspecialchars($log['created_at']) ?></span>
                </div>
                <div style="font-size:0.86rem; margin-top:4px;"><?= htmlspecialchars($log['details']) ?></div>
              </div>
            <?php endforeach; ?>
          </section>

          <section class="panel" id="admin-leaves">
            <div class="panel-header">
              <h2 class="panel-title">Department Headcount &amp; Pending Override</h2>
            </div>
            <?php foreach ($deptCounts as $dept => $cnt): ?>
              <?php $pct = round(($cnt / max(1, count($employees))) * 100); ?>
              <div style="margin-bottom:14px;">
                <div style="display:flex; justify-content:space-between; font-size:0.86rem;">
                  <span><?= htmlspecialchars($dept) ?></span>
                  <strong><?= $cnt ?> staff (<?= $pct ?>%)</strong>
                </div>
                <div class="progress-bar"><div class="progress-fill" style="width:<?= $pct ?>%;"></div></div>
              </div>
            <?php endforeach; ?>

            <h3 style="font-size:0.95rem; margin:20px 0 10px;">Pending Leave Escalations</h3>
            <?php if (empty($pendingLeaves)): ?>
              <p style="color:var(--muted); font-size:0.86rem;">No pending leave escalations.</p>
            <?php endif; ?>
            <?php foreach ($pendingLeaves as $lv): ?>
              <div class="feed-item" style="display:flex; justify-content:space-between; align-items:center; gap:10px;">
                <div>
                  <strong><?= htmlspecialchars($lv['full_name']) ?></strong> &bull; <?= htmlspecialchars($lv['leave_type']) ?> (<?= (int)$lv['days_count'] ?>d)
                  <div style="font-size:0.8rem; color:var(--muted);"><?= htmlspecialchars($lv['start_date']) ?> to <?= htmlspecialchars($lv['end_date']) ?></div>
                </div>
                <form method="POST" style="display:flex; gap:6px;">
                  <input type="hidden" name="leave_id" value="<?= (int)$lv['id'] ?>">
                  <input type="hidden" name="decision" value="Approved">
                  <button type="submit" name="review_leave" value="1" class="btn btn-sm btn-approve" onclick="this.form.decision.value='Approved'">Approve</button>
                  <button type="submit" name="review_leave" value="1" class="btn btn-sm btn-reject" onclick="this.form.decision.value='Rejected'">Reject</button>
                </form>
              </div>
            <?php endforeach; ?>
          </section>
        </div>

      <!-- =========================================================
           2. HR MANAGER DASHBOARD (APPROVAL QUEUE, CREDITS & ROSTER)
           ========================================================= -->
      <?php elseif ($role === 'HR'): ?>
        <div class="hero-strip" id="hr-kpis">
          <div>
            <span class="badge badge-theme" style="margin-bottom:8px;">HUMAN RESOURCES OPERATIONS</span>
            <h1 style="font-size:1.7rem; letter-spacing:-0.02em;">Leave Review Queue &amp; Workforce Roster</h1>
            <p style="color:var(--muted); font-size:0.9rem;">Review employee leave applications with HR remarks, manage leave credit balances, and track team availability.</p>
          </div>
          <span class="pill">HR Manager: <strong><?= htmlspecialchars($currentUser['full_name']) ?></strong></span>
        </div>

        <section class="stats-grid">
          <div class="stat-card">
            <div class="stat-label">Action Required (Pending)</div>
            <div class="stat-value" style="color:#fbbf24;"><?= count($pendingLeaves) ?></div>
            <div class="stat-sub">Requests waiting for decision</div>
          </div>
          <div class="stat-card">
            <div class="stat-label">Approved Leaves</div>
            <div class="stat-value" style="color:#34d399;"><?= count($approvedLeaves) ?></div>
            <div class="stat-sub">Total approved requests</div>
          </div>
          <div class="stat-card">
            <div class="stat-label">Active Workforce</div>
            <div class="stat-value"><?= count($employees) ?></div>
            <div class="stat-sub">Registered employees</div>
          </div>
          <div class="stat-card">
            <div class="stat-label">My HR Leave Balance</div>
            <div class="stat-value" style="color:#38bdf8;"><?= (int)$currentUser['leave_balance'] ?>d</div>
            <div class="stat-sub">Personal leave credits</div>
          </div>
        </section>

        <!-- PENDING APPROVAL QUEUE WITH HR REMARKS -->
        <section class="panel" id="hr-queue">
          <div class="panel-header">
            <h2 class="panel-title">Pending Leave Approval Queue</h2>
            <span class="badge badge-pending"><?= count($pendingLeaves) ?> Pending</span>
          </div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Employee</th>
                  <th>Leave Type</th>
                  <th>Dates</th>
                  <th>Days</th>
                  <th>Reason</th>
                  <th>HR Decision &amp; Remarks</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($pendingLeaves)): ?>
                  <tr><td colspan="6" style="text-align:center; color:var(--muted); padding:26px;">All caught up! No pending leave requests.</td></tr>
                <?php endif; ?>
                <?php foreach ($pendingLeaves as $lv): ?>
                  <tr>
                    <td>
                      <strong><?= htmlspecialchars($lv['full_name']) ?></strong><br>
                      <span style="font-size:0.78rem; color:var(--muted);"><?= htmlspecialchars($lv['department']) ?></span>
                    </td>
                    <td><?= htmlspecialchars($lv['leave_type']) ?></td>
                    <td><?= htmlspecialchars($lv['start_date']) ?> &rarr; <?= htmlspecialchars($lv['end_date']) ?></td>
                    <td><strong><?= (int)$lv['days_count'] ?>d</strong></td>
                    <td><?= htmlspecialchars($lv['reason']) ?></td>
                    <td>
                      <form method="POST" style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                        <input type="hidden" name="leave_id" value="<?= (int)$lv['id'] ?>">
                        <input type="hidden" name="decision" value="Approved">
                        <input type="text" name="hr_remarks" placeholder="Optional HR note..." style="width:165px; padding:6px 10px; font-size:0.8rem;">
                        <button type="submit" name="review_leave" value="1" class="btn btn-sm btn-approve" onclick="this.form.decision.value='Approved'">Approve</button>
                        <button type="submit" name="review_leave" value="1" class="btn btn-sm btn-reject" onclick="this.form.decision.value='Rejected'">Reject</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>

        <!-- EMPLOYEE LEAVE CREDIT ADJUSTER + FILE OWN LEAVE -->
        <div class="grid-2" id="hr-roster">
          <section class="panel">
            <div class="panel-header">
              <h2 class="panel-title">File My Own Leave</h2>
            </div>
            <form method="POST">
              <div class="form-group">
                <label>Leave Type</label>
                <select name="leave_type" required>
                  <option value="Vacation">Vacation Leave</option>
                  <option value="Sick">Sick Leave</option>
                  <option value="Emergency">Emergency Leave</option>
                </select>
              </div>
              <div class="form-group">
                <label>Start Date</label>
                <input type="date" name="start_date" required>
              </div>
              <div class="form-group">
                <label>End Date</label>
                <input type="date" name="end_date" required>
              </div>
              <div class="form-group">
                <label>Reason</label>
                <textarea name="reason" rows="2" placeholder="Reason..." required></textarea>
              </div>
              <button type="submit" name="file_leave" class="btn btn-primary">Submit HR Leave</button>
            </form>
          </section>

          <section class="panel">
            <div class="panel-header">
              <h2 class="panel-title">Employee Roster &amp; Credit Management</h2>
              <input type="text" class="search-input" placeholder="Filter employee..." onkeyup="filterTable(this, 'hr-emp-table')">
            </div>
            <div class="table-wrap">
              <table id="hr-emp-table">
                <thead>
                  <tr>
                    <th>Employee</th>
                    <th>Department</th>
                    <th>Status</th>
                    <th>Adjust Leave Credits</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($employees as $emp): ?>
                    <tr>
                      <td>
                        <strong><?= htmlspecialchars($emp['full_name']) ?></strong><br>
                        <span style="font-size:0.78rem; color:var(--muted);"><?= htmlspecialchars($emp['position']) ?></span>
                      </td>
                      <td><?= htmlspecialchars($emp['department']) ?></td>
                      <td><span class="badge badge-theme"><?= htmlspecialchars($emp['status'] ?? 'Active') ?></span></td>
                      <td>
                        <form method="POST" style="display:flex; gap:6px; align-items:center;">
                          <input type="hidden" name="user_id" value="<?= (int)$emp['id'] ?>">
                          <input type="number" name="leave_balance" value="<?= (int)$emp['leave_balance'] ?>" min="0" max="90" style="width:74px; padding:6px 8px; font-size:0.84rem;">
                          <button type="submit" name="adjust_credits" class="btn btn-ghost btn-sm">Update</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>
        </div>

        <!-- ALL LEAVE HISTORY -->
        <section class="panel" id="hr-history">
          <div class="panel-header">
            <h2 class="panel-title">Complete Leave Audit History</h2>
          </div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr><th>Employee</th><th>Type</th><th>Dates</th><th>Days</th><th>Status</th><th>HR Remarks</th></tr>
              </thead>
              <tbody>
                <?php foreach ($allLeaves as $lv): ?>
                  <?php $bc = match($lv['status']) { 'Approved' => 'badge-approved', 'Rejected' => 'badge-rejected', default => 'badge-pending' }; ?>
                  <tr>
                    <td><strong><?= htmlspecialchars($lv['full_name']) ?></strong></td>
                    <td><?= htmlspecialchars($lv['leave_type']) ?></td>
                    <td><?= htmlspecialchars($lv['start_date']) ?> to <?= htmlspecialchars($lv['end_date']) ?></td>
                    <td><?= (int)$lv['days_count'] ?>d</td>
                    <td><span class="badge <?= $bc ?>"><?= htmlspecialchars($lv['status']) ?></span></td>
                    <td style="color:var(--muted);"><?= htmlspecialchars($lv['hr_remarks'] ?? '—') ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>

      <!-- =========================================================
           3. EMPLOYEE DASHBOARD (SELF-SERVICE, BALANCE & MY REQUESTS)
           ========================================================= -->
      <?php else: ?>
        <?php
          $myPending  = count(array_filter($myLeaves, fn($r) => $r['status'] === 'Pending'));
          $myApproved = count(array_filter($myLeaves, fn($r) => $r['status'] === 'Approved'));
          $usedDays   = array_sum(array_map(fn($r) => $r['status'] === 'Approved' ? (int)$r['days_count'] : 0, $myLeaves));
          $totalAlloc = max(15, (int)$currentUser['leave_balance'] + $usedDays);
          $remainPct  = min(100, round(((int)$currentUser['leave_balance'] / $totalAlloc) * 100));
        ?>
        <div class="hero-strip" id="emp-kpis">
          <div>
            <span class="badge badge-theme" style="margin-bottom:8px;">EMPLOYEE SELF-SERVICE PORTAL</span>
            <h1 style="font-size:1.7rem; letter-spacing:-0.02em;">Hello, <?= htmlspecialchars($currentUser['full_name']) ?></h1>
            <p style="color:var(--muted); font-size:0.9rem;">Check your available leave credits, submit time-off requests, and track HR approval status.</p>
          </div>
          <div style="min-width:220px;">
            <div style="display:flex; justify-content:space-between; font-size:0.82rem;">
              <span>Available Leave Quota</span>
              <strong><?= (int)$currentUser['leave_balance'] ?> / <?= $totalAlloc ?> days</strong>
            </div>
            <div class="progress-bar"><div class="progress-fill" style="width:<?= $remainPct ?>%;"></div></div>
          </div>
        </div>

        <section class="stats-grid">
          <div class="stat-card">
            <div class="stat-label">Available Leave Credits</div>
            <div class="stat-value" style="color:#38bdf8;"><?= (int)$currentUser['leave_balance'] ?> <span style="font-size:0.9rem; color:var(--muted);">days</span></div>
            <div class="stat-sub">Ready to use</div>
          </div>
          <div class="stat-card">
            <div class="stat-label">My Pending Requests</div>
            <div class="stat-value" style="color:#fbbf24;"><?= $myPending ?></div>
            <div class="stat-sub">Awaiting HR review</div>
          </div>
          <div class="stat-card">
            <div class="stat-label">My Approved Requests</div>
            <div class="stat-value" style="color:#34d399;"><?= $myApproved ?></div>
            <div class="stat-sub"><?= $usedDays ?> total days taken</div>
          </div>
          <div class="stat-card">
            <div class="stat-label">Department</div>
            <div class="stat-value" style="font-size:1.3rem; margin-top:12px;"><?= htmlspecialchars($currentUser['department']) ?></div>
            <div class="stat-sub"><?= htmlspecialchars($currentUser['position']) ?></div>
          </div>
        </section>

        <!-- APPLY FOR LEAVE + MY PERSONAL LEAVE TRACKER -->
        <div class="grid-2" id="emp-apply">
          <section class="panel">
            <div class="panel-header">
              <h2 class="panel-title">Apply for Time Off</h2>
            </div>
            <form method="POST">
              <div class="form-group">
                <label>Leave Category</label>
                <select name="leave_type" required>
                  <option value="Vacation">Vacation Leave</option>
                  <option value="Sick">Sick Leave</option>
                  <option value="Emergency">Emergency Leave</option>
                </select>
              </div>
              <div class="form-group">
                <label>Start Date</label>
                <input type="date" name="start_date" required>
              </div>
              <div class="form-group">
                <label>End Date</label>
                <input type="date" name="end_date" required>
              </div>
              <div class="form-group">
                <label>Reason for Leave</label>
                <textarea name="reason" rows="3" placeholder="Let HR know why you are requesting time off..." required></textarea>
              </div>
              <button type="submit" name="file_leave" class="btn btn-primary">Send Leave Request</button>
            </form>
          </section>

          <section class="panel" id="emp-history">
            <div class="panel-header">
              <h2 class="panel-title">My Leave Requests &amp; HR Feedback</h2>
              <span class="pill"><?= count($myLeaves) ?> Total</span>
            </div>
            <div class="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Type</th>
                    <th>Dates</th>
                    <th>Days</th>
                    <th>Status</th>
                    <th>HR Remarks</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($myLeaves)): ?>
                    <tr><td colspan="6" style="text-align:center; color:var(--muted); padding:28px;">You haven't filed any leave requests yet.</td></tr>
                  <?php endif; ?>
                  <?php foreach ($myLeaves as $lv): ?>
                    <?php $bc = match($lv['status']) { 'Approved' => 'badge-approved', 'Rejected' => 'badge-rejected', default => 'badge-pending' }; ?>
                    <tr>
                      <td><strong><?= htmlspecialchars($lv['leave_type']) ?></strong></td>
                      <td><?= htmlspecialchars($lv['start_date']) ?> &rarr; <?= htmlspecialchars($lv['end_date']) ?></td>
                      <td><?= (int)$lv['days_count'] ?>d</td>
                      <td><span class="badge <?= $bc ?>"><?= htmlspecialchars($lv['status']) ?></span></td>
                      <td style="color:var(--muted);"><?= htmlspecialchars($lv['hr_remarks'] ?? '—') ?></td>
                      <td>
                        <?php if ($lv['status'] === 'Pending'): ?>
                          <form method="POST" onsubmit="return confirm('Cancel this pending leave request?');">
                            <input type="hidden" name="leave_id" value="<?= (int)$lv['id'] ?>">
                            <button type="submit" name="cancel_leave" class="btn btn-sm btn-reject">Cancel</button>
                          </form>
                        <?php else: ?>
                          <span style="color:var(--muted);">Locked</span>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>
        </div>

        <!-- TEAM DIRECTORY (READ-ONLY FOR EMPLOYEE) -->
        <section class="panel" id="emp-colleagues">
          <div class="panel-header">
            <h2 class="panel-title">Team &amp; Department Contacts</h2>
          </div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr><th>Colleague</th><th>Department</th><th>Position</th><th>Email</th></tr>
              </thead>
              <tbody>
                <?php foreach ($employees as $emp): ?>
                  <tr>
                    <td>
                      <span class="avatar"><?= strtoupper(substr($emp['full_name'], 0, 2)) ?></span>
                      <strong><?= htmlspecialchars($emp['full_name']) ?></strong>
                    </td>
                    <td><?= htmlspecialchars($emp['department']) ?></td>
                    <td><?= htmlspecialchars($emp['position']) ?></td>
                    <td style="color:var(--muted);"><?= htmlspecialchars($emp['email']) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
      <?php endif; ?>
    </main>
  </div>

  <script>
    function filterTable(input, tableId) {
      const q = input.value.toLowerCase();
      const rows = document.querySelectorAll('#' + tableId + ' tbody tr');
      rows.forEach(row => {
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
      });
    }
  </script>
</body>
</html>
