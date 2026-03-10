<?php
/**
 * fetch_data.php
 * Water Quality Monitor – PHP Backend API
 * =========================================
 * Provides RESTful JSON endpoints consumed by the web dashboard.
 *
 * Endpoints (query string ?action=...):
 *   latest      – Most recent single reading
 *   history     – Paginated recent readings  (?limit=50&offset=0)
 *   chart       – Last N readings for Chart.js (?points=100)
 *   hourly      – Hourly averages for the past 7 days
 *   alerts      – Unacknowledged threshold alerts
 *   stats       – Min/Max/Avg summary for a configurable window
 *
 * All responses are JSON.  Errors return HTTP 4xx/5xx with {"error":"..."}.
 *
 * Place this file in:  htdocs/water_quality/PHP/fetch_data.php  (XAMPP)
 */

declare(strict_types=1);

// ─── CORS Headers (allow dashboard on same origin / localhost) ───────────────
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ─── Database Configuration ──────────────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_PORT', 3306);
define('DB_NAME', 'water_quality');
define('DB_USER', 'root');    // XAMPP default
define('DB_PASS', '');        // XAMPP default (empty)

// ─── Safety Thresholds ───────────────────────────────────────────────────────
// Used by the /alerts endpoint and inline flagging in /latest, /history
define('THRESHOLDS', [
    'temperature' => ['lo' => 0.0,  'hi' => 35.0],
    'ph'          => ['lo' => 6.5,  'hi' => 8.5 ],
    'turbidity'   => ['lo' => 0.0,  'hi' => 4.0 ],
]);

// ═══════════════════════════════════════════════════════════════════════════════
// DATABASE CONNECTION
// ═══════════════════════════════════════════════════════════════════════════════

/**
 * Returns a PDO connection to the water_quality database.
 * Throws PDOException on failure (caught in main routing block).
 */
function get_pdo(): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        DB_HOST, DB_PORT, DB_NAME);

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    return new PDO($dsn, DB_USER, DB_PASS, $options);
}

// ═══════════════════════════════════════════════════════════════════════════════
// HELPER FUNCTIONS
// ═══════════════════════════════════════════════════════════════════════════════

/** Output JSON response and exit. */
function json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

/** Output a JSON error and exit. */
function json_error(string $message, int $status = 500): void
{
    json_out(['error' => $message], $status);
}

/**
 * Annotate a reading row with threshold flags.
 * Adds a 'flags' key listing any parameters outside safe limits.
 */
function annotate_thresholds(array $row): array
{
    $flags = [];
    foreach (THRESHOLDS as $param => [$lo, $hi]) {
        if (isset($row[$param])) {
            $v = (float)$row[$param];
            if ($v < $lo || $v > $hi) {
                $flags[] = $param;
            }
        }
    }
    $row['flags'] = $flags;
    return $row;
}

// ═══════════════════════════════════════════════════════════════════════════════
// ROUTE HANDLERS
// ═══════════════════════════════════════════════════════════════════════════════

/**
 * GET ?action=latest
 * Returns the single most recent sensor reading.
 */
function action_latest(PDO $pdo): void
{
    $stmt = $pdo->query(
        'SELECT * FROM sensor_readings ORDER BY id DESC LIMIT 1'
    );
    $row = $stmt->fetch();

    if (!$row) {
        json_error('No readings found.', 404);
    }

    json_out(['data' => annotate_thresholds($row)]);
}

/**
 * GET ?action=history[&limit=50][&offset=0]
 * Returns paginated readings, newest first.
 */
function action_history(PDO $pdo): void
{
    $limit  = max(1, min(500, (int)($_GET['limit']  ?? 50)));
    $offset = max(0,          (int)($_GET['offset'] ?? 0));

    $stmt = $pdo->prepare(
        'SELECT * FROM sensor_readings ORDER BY id DESC LIMIT :lim OFFSET :off'
    );
    $stmt->bindValue(':lim', $limit,  PDO::PARAM_INT);
    $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    // Count total for pagination metadata
    $total = (int)$pdo->query('SELECT COUNT(*) FROM sensor_readings')->fetchColumn();

    json_out([
        'meta' => [
            'total'  => $total,
            'limit'  => $limit,
            'offset' => $offset,
        ],
        'data' => array_map('annotate_thresholds', $rows),
    ]);
}

/**
 * GET ?action=chart[&points=100]
 * Returns the last N readings in ascending time order (for Chart.js).
 * Fields: recorded_at, temperature, ph, turbidity only (lightweight).
 */
function action_chart(PDO $pdo): void
{
    $points = max(10, min(500, (int)($_GET['points'] ?? 100)));

    $stmt = $pdo->prepare(
        'SELECT recorded_at, temperature, ph, turbidity
         FROM (
             SELECT * FROM sensor_readings ORDER BY id DESC LIMIT :pts
         ) AS sub
         ORDER BY id ASC'
    );
    $stmt->bindValue(':pts', $points, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    // Separate into labelled series for easy Chart.js consumption
    $labels      = [];
    $temperature = [];
    $ph          = [];
    $turbidity   = [];

    foreach ($rows as $r) {
        $labels[]      = $r['recorded_at'];
        $temperature[] = (float)$r['temperature'];
        $ph[]          = (float)$r['ph'];
        $turbidity[]   = (float)$r['turbidity'];
    }

    json_out([
        'labels'      => $labels,
        'temperature' => $temperature,
        'ph'          => $ph,
        'turbidity'   => $turbidity,
    ]);
}

/**
 * GET ?action=hourly
 * Returns hourly averages for the past 7 days using the v_hourly_averages view.
 */
function action_hourly(PDO $pdo): void
{
    $stmt = $pdo->query('SELECT * FROM v_hourly_averages');
    $rows = $stmt->fetchAll();
    json_out(['data' => $rows]);
}

/**
 * GET ?action=alerts[&unread=1]
 * Returns threshold-violation alerts.
 * Pass unread=1 to return only unacknowledged alerts.
 */
function action_alerts(PDO $pdo): void
{
    $unreadOnly = isset($_GET['unread']) && $_GET['unread'] === '1';
    $where = $unreadOnly ? 'WHERE acknowledged = 0' : '';

    $stmt = $pdo->query(
        "SELECT a.*, s.recorded_at
         FROM alerts a
         JOIN sensor_readings s ON s.id = a.reading_id
         $where
         ORDER BY a.alerted_at DESC
         LIMIT 100"
    );
    $rows = $stmt->fetchAll();
    json_out(['data' => $rows]);
}

/**
 * GET ?action=stats[&hours=24]
 * Returns min/max/avg for each parameter over the last N hours.
 */
function action_stats(PDO $pdo): void
{
    $hours = max(1, min(720, (int)($_GET['hours'] ?? 24)));

    $stmt = $pdo->prepare(
        'SELECT
             COUNT(*)                     AS sample_count,
             MIN(temperature)             AS temp_min,
             MAX(temperature)             AS temp_max,
             ROUND(AVG(temperature), 2)   AS temp_avg,
             MIN(ph)                      AS ph_min,
             MAX(ph)                      AS ph_max,
             ROUND(AVG(ph), 2)            AS ph_avg,
             MIN(turbidity)               AS turb_min,
             MAX(turbidity)               AS turb_max,
             ROUND(AVG(turbidity), 2)     AS turb_avg
         FROM sensor_readings
         WHERE recorded_at >= NOW() - INTERVAL :hrs HOUR'
    );
    $stmt->bindValue(':hrs', $hours, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch();
    json_out(['window_hours' => $hours, 'stats' => $row]);
}

// ═══════════════════════════════════════════════════════════════════════════════
// MAIN ROUTING
// ═══════════════════════════════════════════════════════════════════════════════

try {
    $pdo    = get_pdo();
    $action = strtolower(trim($_GET['action'] ?? 'latest'));

    switch ($action) {
        case 'latest':  action_latest($pdo);  break;
        case 'history': action_history($pdo); break;
        case 'chart':   action_chart($pdo);   break;
        case 'hourly':  action_hourly($pdo);  break;
        case 'alerts':  action_alerts($pdo);  break;
        case 'stats':   action_stats($pdo);   break;
        default:
            json_error("Unknown action '$action'. Valid: latest, history, chart, hourly, alerts, stats.", 400);
    }
} catch (PDOException $e) {
    // Never expose raw PDO errors to the client in production
    error_log('[water_quality] DB error: ' . $e->getMessage());
    json_error('Database error. Check server logs.', 500);
} catch (Throwable $e) {
    error_log('[water_quality] Unexpected error: ' . $e->getMessage());
    json_error('Unexpected server error.', 500);
}
