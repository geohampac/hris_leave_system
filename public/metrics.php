<?php
header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
require_once __DIR__ . '/../config/db.php';

$pendingCount = (int)$pdo->query("SELECT COUNT(*) FROM leave_requests WHERE status = 'Pending'")->fetchColumn();
$employeeCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

echo "# HELP hris_pending_leave_requests Total pending leave requests\n";
echo "# TYPE hris_pending_leave_requests gauge\n";
echo "hris_pending_leave_requests $pendingCount\n";
echo "# HELP hris_total_employees Total registered employees\n";
echo "# TYPE hris_total_employees gauge\n";
echo "hris_total_employees $employeeCount\n";
