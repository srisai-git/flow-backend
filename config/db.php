<?php
if (php_sapi_name() !== 'cli') {
    header("Content-Type: application/json; charset=UTF-8");
    header("Access-Control-Allow-Origin: *");
    header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
    header("X-Content-Type-Options: nosniff");
    header("X-Frame-Options: DENY");
    header("X-XSS-Protection: 1; mode=block");
    header("Referrer-Policy: strict-origin-when-cross-origin");

    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

date_default_timezone_set('Asia/Kolkata');

$host = getenv('DB_HOST') ?: "localhost";
$port = getenv('DB_PORT') ?: "3306";
$username = getenv('DB_USER') ?: "root";
$password = getenv('DB_PASS') !== false ? getenv('DB_PASS') : "";
$db_name = getenv('DB_NAME') ?: "flow";

try {
    $conn = new PDO("mysql:host=$host;port=$port;dbname=$db_name;charset=utf8mb4", $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);
    $conn->exec("SET time_zone = '+05:30'");
} catch (PDOException $e) {
    if (php_sapi_name() !== 'cli') {
        http_response_code(500);
        echo json_encode(["status" => false, "message" => "Database connection failed."]);
        exit;
    } else {
        throw $e;
    }
}

function getDbConnection(): PDO {
    global $conn;
    return $conn;
}

function sendJson(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data);
    exit();
}

function getJsonInput(): array {
    $raw = file_get_contents('php://input');
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? sanitizeInput($decoded) : [];
}

function sanitizeInput($data) {
    if (is_array($data)) {
        return array_map('sanitizeInput', $data);
    }
    if (is_string($data)) {
        return htmlspecialchars(strip_tags(trim($data)), ENT_QUOTES, 'UTF-8');
    }
    return $data;
}

function getRequestSchemeAndHost(): array {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443')
        || (stripos($_SERVER['HTTP_HOST'] ?? '', 'ngrok') !== false);
    $protocol = $isHttps ? 'https://' : 'http://';
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    return [$protocol, $host];
}

function resolveAvatarUrl(?string $rawAvatar): string {
    if (empty($rawAvatar)) {
        return '';
    }
    $trimmed = trim($rawAvatar);
    if ($trimmed === '' || strpos($trimmed, 'avatar:') === 0 || strpos($trimmed, 'data:') === 0 || strpos($trimmed, 'content:') === 0) {
        return $trimmed;
    }
    [$protocol, $host] = getRequestSchemeAndHost();
    if (strpos($trimmed, 'uploads/') === 0 || strpos($trimmed, '/uploads/') === 0) {
        return $protocol . $host . '/flow_backend/' . ltrim($trimmed, '/');
    }
    if (preg_match('#^https?://[^/]+(/flow_backend)?(/uploads/.+)$#i', $trimmed, $matches)) {
        return $protocol . $host . '/flow_backend' . $matches[2];
    }
    return $trimmed;
}

function ensureFocusStatsSchema(PDO $conn): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    try {
        $col1 = $conn->query("SHOW COLUMNS FROM focus_sessions LIKE 'is_strict_clean'");
        if ($col1 && $col1->rowCount() === 0) {
            $conn->exec("ALTER TABLE focus_sessions ADD COLUMN is_strict_clean TINYINT(1) NOT NULL DEFAULT 1");
        }
        $userCols = [
            'consistency_score' => "INT NOT NULL DEFAULT 0",
            'current_streak' => "INT NOT NULL DEFAULT 0",
            'longest_streak' => "INT NOT NULL DEFAULT 0",
            'total_sessions' => "INT NOT NULL DEFAULT 0",
            'active_focus_days' => "INT NOT NULL DEFAULT 0"
        ];
        foreach ($userCols as $colName => $colDef) {
            $check = $conn->query("SHOW COLUMNS FROM users LIKE '$colName'");
            if ($check && $check->rowCount() === 0) {
                $conn->exec("ALTER TABLE users ADD COLUMN $colName $colDef");
            }
        }
        $checked = true;
    } catch (PDOException $e) {
    }
}

function recalculateUserFocusStats(PDO $conn, int $userId, ?string $clientDateRaw = null): array {
    ensureFocusStatsSchema($conn);

    $stmt = $conn->prepare("
        SELECT DISTINCT DATE(COALESCE(NULLIF(completed_at, '0000-00-00 00:00:00'), created_at)) as activity_date
        FROM focus_sessions
        WHERE user_id = :uid
          AND status = 'completed'
          AND LOWER(session_type) NOT LIKE '%break%'
          AND COALESCE(is_strict_clean, 1) = 1
          AND COALESCE(NULLIF(completed_at, '0000-00-00 00:00:00'), created_at) >= DATE_SUB(CURDATE(), INTERVAL 365 DAY)
        ORDER BY activity_date DESC
    ");
    $stmt->execute([':uid' => $userId]);
    $dates = array_values(array_filter($stmt->fetchAll(PDO::FETCH_COLUMN)));

    $scoreStmt = $conn->prepare("
        SELECT
            COUNT(*) AS total_sessions_completed,
            COUNT(DISTINCT DATE(COALESCE(NULLIF(completed_at, '0000-00-00 00:00:00'), created_at))) AS active_focus_days,
            MIN(DATE(COALESCE(NULLIF(completed_at, '0000-00-00 00:00:00'), created_at))) AS first_focus_date
        FROM focus_sessions
        WHERE user_id = :uid
          AND status = 'completed'
          AND LOWER(session_type) NOT LIKE '%break%'
          AND COALESCE(is_strict_clean, 1) = 1
    ");
    $scoreStmt->execute([':uid' => $userId]);
    $statsRow = $scoreStmt->fetch(PDO::FETCH_ASSOC);
    $validStrictSessions = (int)($statsRow['total_sessions_completed'] ?? 0);
    $activeFocusDays = (int)($statsRow['active_focus_days'] ?? 0);
    $firstFocusDate = $statsRow['first_focus_date'] ?? null;
    $focusScore = $validStrictSessions * 10;

    $todayDt = (!empty($clientDateRaw) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $clientDateRaw))
        ? new DateTime($clientDateRaw)
        : new DateTime('today');
    $todayStr = $todayDt->format('Y-m-d');
    $yesterdayStr = (clone $todayDt)->modify('-1 day')->format('Y-m-d');

    $activeDatesUpToToday = array_values(array_filter($dates, function ($d) use ($todayStr) {
        return $d <= $todayStr;
    }));
    $dates = $activeDatesUpToToday;
    if (!empty($dates)) {
        $firstFocusDate = end($dates);
        $activeFocusDays = count($dates);
        $totalActiveDays = $activeFocusDays;
        $lastActiveDate = $dates[0];
    } else {
        $firstFocusDate = null;
        $activeFocusDays = 0;
        $totalActiveDays = 0;
        $lastActiveDate = null;
    }

    $consistencyScore = 0;
    if (!empty($firstFocusDate) && $activeFocusDays > 0) {
        $firstDt = new DateTime($firstFocusDate);
        $totalDaysSinceFirst = max(1, (int)$firstDt->diff($todayDt)->days + 1);
        $consistencyScore = min(100, (int)round(($activeFocusDays / $totalDaysSinceFirst) * 100));
    }

    $currentStreak = 0;
    $longestStreak = 0;
    $totalActiveDays = count($dates);
    $lastActiveDate = $dates[0] ?? null;

    if (!empty($dates)) {
        if ($dates[0] === $todayStr) {
            $expected = clone $todayDt;
            foreach ($dates as $d) {
                if ($d === $expected->format('Y-m-d')) {
                    $currentStreak++;
                    $expected->modify('-1 day');
                } else {
                    break;
                }
            }
        } else if ($dates[0] === $yesterdayStr) {
            $expected = (clone $todayDt)->modify('-1 day');
            foreach ($dates as $d) {
                if ($d === $expected->format('Y-m-d')) {
                    $currentStreak++;
                    $expected->modify('-1 day');
                } else {
                    break;
                }
            }
        }

        $tempStreak = 0;
        $prevDate = null;
        $ascDates = array_reverse($dates);
        foreach ($ascDates as $d) {
            $cur = new DateTime($d);
            if ($prevDate === null) {
                $tempStreak = 1;
            } else {
                $diff = $prevDate->diff($cur)->days;
                if ($diff === 1) {
                    $tempStreak++;
                } else if ($diff > 1) {
                    $tempStreak = 1;
                }
            }
            $prevDate = $cur;
            if ($tempStreak > $longestStreak) {
                $longestStreak = $tempStreak;
            }
        }
    }

    if ($longestStreak < $currentStreak) {
        $longestStreak = $currentStreak;
    }

    try {
        $updUser = $conn->prepare("
            UPDATE users
            SET consistency_score = :cs,
                current_streak = :cur,
                longest_streak = :lng,
                total_sessions = :tot,
                active_focus_days = :days
            WHERE id = :uid
        ");
        $updUser->execute([
            ':cs' => $consistencyScore,
            ':cur' => $currentStreak,
            ':lng' => $longestStreak,
            ':tot' => $validStrictSessions,
            ':days' => $activeFocusDays,
            ':uid' => $userId
        ]);
    } catch (PDOException $e) {
    }

    return [
        'user_id' => $userId,
        'current_streak' => $currentStreak,
        'longest_streak' => $longestStreak,
        'focus_score' => $focusScore,
        'consistency_score' => $consistencyScore,
        'total_sessions_completed' => $validStrictSessions,
        'active_focus_days' => $activeFocusDays,
        'first_focus_date' => $firstFocusDate,
        'total_active_days' => $totalActiveDays,
        'last_active_date' => $lastActiveDate
    ];
}
