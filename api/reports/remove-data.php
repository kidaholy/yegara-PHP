<?php
/**
 * API: Remove report data inside a selected date duration (admin only).
 * Deletes orders + order items, room bookings, expenses, store logs and
 * restock history entries whose date falls inside [startDate, endDate].
 */
require_once '../../includes/auth.php';
require_once '../../includes/JsonDB.php';
require_once '../../includes/report-dates.php';

requireApiAuth(['admin']);

function removeDataJson($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    if ($method !== 'DELETE' && $method !== 'POST') {
        removeDataJson(['status' => 'error', 'message' => 'Method not allowed'], 405);
    }

    $input = [];
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
    }

    $startDate = $_GET['startDate'] ?? ($input['startDate'] ?? null);
    $endDate   = $_GET['endDate'] ?? ($input['endDate'] ?? null);

    $d1 = $startDate ? DateTime::createFromFormat('Y-m-d', (string)$startDate) : false;
    $d2 = $endDate ? DateTime::createFromFormat('Y-m-d', (string)$endDate) : false;
    if (!$d1 || !$d2 || $d1->format('Y-m-d') !== $startDate || $d2->format('Y-m-d') !== $endDate) {
        removeDataJson(['status' => 'error', 'message' => 'Select valid start and end dates (YYYY-MM-DD)'], 400);
    }
    if ($startDate > $endDate) {
        removeDataJson(['status' => 'error', 'message' => 'Start date must be before or equal to end date'], 400);
    }

    ensureReportMemory();
    $range = resolveReportDateRange('custom', $startDate, $endDate);
    $start = $range['start'];
    $end   = $range['end'];
    $startStr = $start->format('Y-m-d H:i:s');
    $endStr   = $end->format('Y-m-d H:i:s');

    $deleted = [
        'orders' => 0,
        'orderItems' => 0,
        'receptionRequests' => 0,
        'dailyExpenses' => 0,
        'operationalExpenses' => 0,
        'storeLogs' => 0,
        'restockHistoryEntries' => 0,
    ];

    // 1. POS orders created in the range (same range the reports use) + their items.
    $orders = fetchOrdersInReportRange($start, $end);
    $orderIds = [];
    foreach ($orders as $o) {
        if (!isWithinReportRange($o['createdAt'] ?? null, $start, $end)) continue;
        if (!empty($o['id'])) $orderIds[] = $o['id'];
    }
    $orderIds = array_values(array_unique($orderIds));
    foreach (array_chunk($orderIds, 400) as $chunk) {
        $deleted['orderItems'] += db('orderItems')->deleteMany(['where' => ['orderId' => ['in' => $chunk]]]);
        $deleted['orders'] += db('orders')->deleteMany(['where' => ['id' => ['in' => $chunk]]]);
    }

    // 2. Room bookings (reception requests) whose report date is in the range.
    $requests = db('receptionRequests')->findMany([
        'where' => ['isDeleted' => false],
        'exclude' => ['profilePhoto', 'idPhotoFront', 'idPhotoBack'],
    ]);
    $activeStatuses = ['CHECKIN_APPROVED', 'EXTEND_PENDING', 'CHECKOUT_PENDING'];
    $roomNumbersToRelease = [];
    $requestIds = [];
    foreach ($requests as $req) {
        $dateStr = !empty($req['checkIn']) ? $req['checkIn'] : (!empty($req['approvedAt']) ? $req['approvedAt'] : ($req['updatedAt'] ?? null));
        if (!isWithinReportRange($dateStr, $start, $end)) continue;
        if (!empty($req['id'])) $requestIds[] = $req['id'];
        if (in_array($req['status'] ?? '', $activeStatuses, true) && !empty($req['roomNumber'])) {
            $roomNumbersToRelease[$req['roomNumber']] = true;
        }
    }
    if (!empty($roomNumbersToRelease)) {
        $rooms = db('rooms')->findMany(['where' => ['isDeleted' => false]]);
        foreach ($rooms as $room) {
            if (isset($roomNumbersToRelease[(string)($room['roomNumber'] ?? '')])) {
                db('rooms')->update([
                    'where' => ['id' => $room['id']],
                    'data' => ['status' => 'available', 'updatedAt' => date('c')],
                ]);
            }
        }
    }
    $requestIds = array_values(array_unique($requestIds));
    foreach (array_chunk($requestIds, 400) as $chunk) {
        $deleted['receptionRequests'] += db('receptionRequests')->deleteMany(['where' => ['id' => ['in' => $chunk]]]);
    }

    // 3. Daily expenses and operational expenses in the range.
    foreach ([['dailyExpenses', 'dailyExpenses'], ['operationalExpenses', 'operationalExpenses']] as [$collection, $key]) {
        $rows = db($collection)->findMany();
        $ids = [];
        foreach ($rows as $row) {
            $dateStr = $row['date'] ?? $row['createdAt'] ?? null;
            if (!isWithinReportRange($dateStr, $start, $end)) continue;
            if (!empty($row['id'])) $ids[] = $row['id'];
        }
        $ids = array_values(array_unique($ids));
        foreach (array_chunk($ids, 400) as $chunk) {
            $deleted[$key] += db($collection)->deleteMany(['where' => ['id' => ['in' => $chunk]]]);
        }
    }

    // 4. Store movement logs in the range.
    $logs = db('storeLogs')->findMany();
    $logIds = [];
    foreach ($logs as $log) {
        $dateStr = $log['date'] ?? $log['createdAt'] ?? null;
        if (!isWithinReportRange($dateStr, $start, $end)) continue;
        if (!empty($log['id'])) $logIds[] = $log['id'];
    }
    $logIds = array_values(array_unique($logIds));
    foreach (array_chunk($logIds, 400) as $chunk) {
        $deleted['storeLogs'] += db('storeLogs')->deleteMany(['where' => ['id' => ['in' => $chunk]]]);
    }

    // 5. Restock history entries in the range (source of period stock investment).
    $stocks = db('stocks')->findMany();
    foreach ($stocks as $stock) {
        $history = $stock['restockHistory'] ?? [];
        if (!is_array($history) || empty($history)) continue;
        $kept = [];
        $removed = 0;
        foreach ($history as $entry) {
            $dateStr = $entry['date'] ?? $entry['createdAt'] ?? null;
            if (isWithinReportRange($dateStr, $start, $end)) {
                $removed++;
                continue;
            }
            $kept[] = $entry;
        }
        if ($removed > 0) {
            db('stocks')->update([
                'where' => ['id' => $stock['id']],
                'data' => ['restockHistory' => array_values($kept)],
            ]);
            $deleted['restockHistoryEntries'] += $removed;
        }
    }

    removeDataJson([
        'status' => 'success',
        'message' => 'Report data removed for the selected duration',
        'data' => array_merge($deleted, [
            'startDate' => $startDate,
            'endDate' => $endDate,
        ]),
    ]);

} catch (Throwable $e) {
    removeDataJson(['status' => 'error', 'message' => $e->getMessage()], 500);
}
