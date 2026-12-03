<?php
require_once __DIR__ . '/../config/db.php';
$stmt = $pdo->prepare("UPDATE users SET leave_balance = leave_balance + 1");
$stmt->execute();
echo "Accrued 1 leave day for all employees at " . date('c') . PHP_EOL;
