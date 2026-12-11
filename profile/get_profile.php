<?php
// profile/get_profile.php
require_once __DIR__ . '/../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["status" => false, "message" => "Method not allowed. Use GET or POST."]);
    exit;
}

$userId = $_GET['id'] ?? $_GET['user_id'] ?? $_POST['id'] ?? $_POST['user_id'] ?? null;
$clientDateRaw = $_GET['client_date'] ?? $_POST['client_date'] ?? null;

if (empty($userId)) {
    http_response_code(400);
    echo json_encode(["status" => false, "message" => "User ID is required."]);
    exit;
}

try {
    $stmt = $conn->prepare("SELECT id, name, avatar, avatar_url, bio FROM users WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $userId]);
    $user = $stmt->fetch();

    if ($user) {
        $focusStats = recalculateUserFocusStats($conn, (int)$user['id'], $clientDateRaw);
        $resolvedAvatar = resolveAvatarUrl(($user['avatar'] ?? '') ?: ($user['avatar_url'] ?? ''));
        $prefStmt = $conn->prepare("SELECT * FROM user_preferences WHERE user_id = :uid LIMIT 1");
        $prefStmt->execute([':uid' => (int)$user['id']]);
        $pref = $prefStmt->fetch();

        $dailyGoal = $pref ? (int)$pref['daily_focus_goal_minutes'] : 240;
        $preferencesData = [
            "daily_focus_goal_minutes" => $dailyGoal,
            "daily_focus_goal"         => $dailyGoal,
            "preferred_focus_duration" => $pref ? (int)$pref['preferred_focus_duration'] : 45,
            "notifications_enabled"    => $pref ? (int)$pref['reminders_enabled'] : 1,
            "daily_reminder_enabled"   => $pref && isset($pref['daily_reminder_enabled']) ? (int)$pref['daily_reminder_enabled'] : 1,
            "deadline_reminder_enabled"=> $pref && isset($pref['deadline_reminder_enabled']) ? (int)$pref['deadline_reminder_enabled'] : 1,
            "break_reminder_enabled"   => $pref && isset($pref['break_reminder_enabled']) ? (int)$pref['break_reminder_enabled'] : 1,
            "strict_mode_default"      => $pref && isset($pref['strict_mode_default']) ? (int)$pref['strict_mode_default'] : 0,
            "short_break_duration"     => $pref && isset($pref['break_duration']) ? (int)$pref['break_duration'] : 5,
            "break_duration"           => $pref && isset($pref['break_duration']) ? (int)$pref['break_duration'] : 5,
            "long_break_duration"      => 15,
            "reminder_time"            => $pref['reminder_time'] ?? '09:00 AM'
        ];

        $consistencyScore = (int)($user['consistency_score'] ?? 0);

        http_response_code(200);
        echo json_encode([
            "status" => true,
            "data"   => [
                "id"                       => (int)$user['id'],
                "name"                     => $user['name'] ?? '',
                "avatar"                   => $resolvedAvatar,
                "avatar_url"               => $resolvedAvatar,
                "bio"                      => $user['bio'] ?? '',
                "current_streak"           => $focusStats['current_streak'],
                "longest_streak"           => $focusStats['longest_streak'],
                "consistency_score"        => $focusStats['consistency_score'],
                "total_sessions_completed" => $focusStats['total_sessions_completed'],
                "active_focus_days"        => $focusStats['active_focus_days'],
                "daily_focus_goal"         => $dailyGoal,
                "daily_focus_goal_minutes" => $dailyGoal,
                "consistency_score"        => $consistencyScore,
                "preferences"              => $preferencesData
            ],
            "consistency_score"        => $consistencyScore,
            "preferences"              => $preferencesData,
            "daily_focus_goal"         => $dailyGoal,
            "daily_focus_goal_minutes" => $dailyGoal,
            "avatar"                   => $resolvedAvatar,
            "avatar_url"               => $resolvedAvatar
        ]);
    } else {
        http_response_code(404);
        echo json_encode(["status" => false, "message" => "User not found."]);
    }
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["status" => false, "message" => "Database error: " . $e->getMessage()]);
}
?>