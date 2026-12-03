<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../config/db.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = $pdo->query("SELECT * FROM leave_requests ORDER BY id DESC")->fetchAll();
    echo json_encode(['data' => $rows]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $start = new DateTime($input['start_date']);
    $end   = new DateTime($input['end_date']);
    $days  = max(1, (int)$start->diff($end)->days + 1);

    $stmt = $pdo->prepare("INSERT INTO leave_requests (user_id, leave_type, start_date, end_date, days_count, reason) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        (int)$input['user_id'],
        $input['leave_type'],
        $input['start_date'],
        $input['end_date'],
        $days,
        trim($input['reason'])
    ]);
    http_response_code(201);
    echo json_encode(['message' => 'Leave request created', 'id' => $pdo->lastInsertId()]);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
