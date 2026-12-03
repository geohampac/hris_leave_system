<?php
session_start();
require_once __DIR__ . '/../config/db.php';

if (isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

$error = '';
$activeTab = $_POST['mode'] ?? 'login';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($activeTab === 'login') {
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password_hash'])) {
            $_SESSION['user_id'] = (int)$user['id'];
            header('Location: index.php');
            exit;
        } else {
            $error = 'Invalid email or password.';
        }
    } elseif ($activeTab === 'signup') {
        $fullName   = trim($_POST['full_name'] ?? '');
        $email      = trim($_POST['email'] ?? '');
        $department = trim($_POST['department'] ?? '');
        $position   = trim($_POST['position'] ?? 'Staff');
        $role       = in_array($_POST['role'] ?? '', ['Employee', 'HR', 'Admin'], true) ? $_POST['role'] : 'Employee';
        $password   = $_POST['password'] ?? '';

        if ($fullName === '' || $email === '' || $department === '' || strlen($password) < 4) {
            $error = 'Please complete all fields (password at least 4 characters).';
        } else {
            $check = $pdo->prepare("SELECT id FROM users WHERE email = ?");
            $check->execute([$email]);
            if ($check->fetch()) {
                $error = 'An account with that email already exists.';
            } else {
                $nextNum = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM users")->fetchColumn();
                $empCode = 'EMP-' . str_pad((string)$nextNum, 3, '0', STR_PAD_LEFT);
                $hash = password_hash($password, PASSWORD_BCRYPT);

                $ins = $pdo->prepare("INSERT INTO users (employee_code, full_name, email, password_hash, role, department, position, leave_balance) VALUES (?, ?, ?, ?, ?, ?, ?, 15)");
                $ins->execute([$empCode, $fullName, $email, $hash, $role, $department, $position]);
                $newId = (int)$pdo->lastInsertId();

                $log = $pdo->prepare("INSERT INTO audit_logs (actor_id, action_title, details) VALUES (?, 'New Account Registered', ?)");
                $log->execute([$newId, "$fullName joined as $role ($department)."]);

                $_SESSION['user_id'] = $newId;
                header('Location: index.php');
                exit;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Sign In | PulseHR — Role-Based HRIS & Leave System</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
  <div class="auth-wrapper">
    <div class="auth-hero">
      <div class="brand-badge">
        <div class="brand-icon">HR</div>
        <span>PulseHR Workspace</span>
      </div>

      <div class="hero-copy">
        <h1>Dedicated Portals for Every Role.</h1>
        <p>Log in as an <strong>Admin</strong>, <strong>HR Manager</strong>, or <strong>Employee</strong> to experience tailored dashboards, leave workflows, and workforce controls.</p>
        <div class="hero-pills">
          <span class="pill">Admin Command Center</span>
          <span class="pill">HR Leave Review Queue</span>
          <span class="pill">Employee Self-Service</span>
        </div>
      </div>

      <div style="color: var(--muted); font-size: 0.85rem;">
        Employee HRIS &amp; Leave Management System &bull; Role-Based Dashboards
      </div>
    </div>

    <div class="auth-panel">
      <div class="auth-card">
        <div class="tabs">
          <button type="button" class="tab-btn <?= $activeTab === 'login' ? 'active' : '' ?>" id="tab-login" onclick="switchTab('login')">Sign In</button>
          <button type="button" class="tab-btn <?= $activeTab === 'signup' ? 'active' : '' ?>" id="tab-signup" onclick="switchTab('signup')">Create Account</button>
        </div>

        <?php if ($error): ?>
          <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST" id="form-login" style="<?= $activeTab === 'login' ? '' : 'display:none;' ?>">
          <input type="hidden" name="mode" value="login">
          <div class="form-group">
            <label>Work Email</label>
            <input type="email" name="email" id="login-email" placeholder="you@hris.local" required>
          </div>
          <div class="form-group">
            <label>Password</label>
            <input type="password" name="password" id="login-pass" placeholder="••••••••" required>
          </div>
          <button type="submit" class="btn btn-primary">Launch Role Dashboard</button>

          <div class="demo-box">
            Click a role to auto-fill credentials (password: <strong>password</strong>):
            <div class="demo-links">
              <button type="button" class="demo-chip" onclick="fillDemo('admin@hris.local')">Admin Portal</button>
              <button type="button" class="demo-chip" onclick="fillDemo('hr@hris.local')">HR Manager Portal</button>
              <button type="button" class="demo-chip" onclick="fillDemo('juan@hris.local')">Employee Portal</button>
            </div>
          </div>
        </form>

        <form method="POST" id="form-signup" style="<?= $activeTab === 'signup' ? '' : 'display:none;' ?>">
          <input type="hidden" name="mode" value="signup">
          <div class="form-group">
            <label>Full Name</label>
            <input type="text" name="full_name" placeholder="Maria Santos" required>
          </div>
          <div class="form-group">
            <label>Email Address</label>
            <input type="email" name="email" placeholder="maria@hris.local" required>
          </div>
          <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
            <div class="form-group">
              <label>Department</label>
              <input type="text" name="department" placeholder="Engineering" required>
            </div>
            <div class="form-group">
              <label>Position</label>
              <input type="text" name="position" placeholder="Developer" required>
            </div>
          </div>
          <div class="form-group">
            <label>Select Role Dashboard</label>
            <select name="role">
              <option value="Employee">Employee (Self-Service Portal)</option>
              <option value="HR">HR Manager (Approvals &amp; Staff)</option>
              <option value="Admin">Admin (Full System Control)</option>
            </select>
          </div>
          <div class="form-group">
            <label>Password</label>
            <input type="password" name="password" placeholder="Create a password" required>
          </div>
          <button type="submit" class="btn btn-primary">Create Account &amp; Enter</button>
        </form>
      </div>
    </div>
  </div>

  <script>
    function switchTab(tab) {
      document.getElementById('form-login').style.display = tab === 'login' ? 'block' : 'none';
      document.getElementById('form-signup').style.display = tab === 'signup' ? 'block' : 'none';
      document.getElementById('tab-login').classList.toggle('active', tab === 'login');
      document.getElementById('tab-signup').classList.toggle('active', tab === 'signup');
    }
    function fillDemo(email) {
      switchTab('login');
      document.getElementById('login-email').value = email;
      document.getElementById('login-pass').value = 'password';
    }
  </script>
</body>
</html>
