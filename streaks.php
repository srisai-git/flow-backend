<?php
require_once __DIR__ . '/config/db.php';

header('Content-Type: application/json');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$json = getJsonInput();
$input = !empty($json) ? $json : $_REQUEST;

$userId = $input['user_id'] ?? $_GET['user_id'] ?? null;
if (empty($userId) || !is_numeric($userId)) {
    $userId = 1;
}
$userId = (int)$userId;

try {
    $clientDateRaw = $input['client_date'] ?? $_GET['client_date'] ?? null;
    $stats = recalculateUserFocusStats($conn, $userId, $clientDateRaw);

    if ($method === 'POST') {
        $reportedStreak = (int)($input['streak_count'] ?? 0);
        if ($reportedStreak > $stats['current_streak']) {
            $stats['current_streak'] = $reportedStreak;
        }
        if ($stats['current_streak'] > $stats['longest_streak']) {
            $stats['longest_streak'] = $stats['current_streak'];
        }
    }

    sendJson([
        'status' => 'success',
        'data' => $stats
    ]);
} catch (Exception $e) {
    sendJson([
        'status' => 'error',
        'message' => $e->getMessage()
    ], 500);
}
