<?php
/**
 * Shared order helpers
 */

function isRoomServiceOrder(array $order): bool {
    if (($order['type'] ?? '') === 'room_service') {
        return true;
    }
    $dists = array_map('strtolower', (array)($order['distributions'] ?? []));
    if (in_array('room', $dists, true) || in_array('reception', $dists, true)) {
        return true;
    }
    return str_starts_with(strtoupper($order['orderNumber'] ?? ''), 'RM-');
}

function nextDailyOrderNumber(): string {
    $todayStart = date('Y-m-d 00:00:00');
    $todayEnd = date('Y-m-d 23:59:59');

    $todayOrders = db('orders')->findMany([
        'where' => [
            'createdAt' => ['gte' => $todayStart, 'lte' => $todayEnd],
        ],
    ]);

    $max = 0;
    foreach ($todayOrders as $order) {
        if (isRoomServiceOrder($order)) {
            continue;
        }
        $num = (int)($order['orderNumber'] ?? 0);
        if ($num > $max) {
            $max = $num;
        }
    }

    return (string)($max + 1);
}

/**
 * Signature of the items in an order (menu item + quantity, order-independent).
 */
function orderItemsSignature(array $items): string {
    $parts = [];
    foreach ($items as $it) {
        $parts[] = strtolower(trim((string)($it['menuItemId'] ?? ''))) . 'x' . (float)($it['quantity'] ?? 0);
    }
    sort($parts);
    return implode(',', $parts);
}

/**
 * Signature used to spot the same order sent twice.
 */
function orderDedupSignature(array $order, array $items): string {
    $dists = array_map(fn($d) => strtolower(trim((string)$d)), (array)($order['distributions'] ?? []));
    sort($dists);
    return implode('|', [
        strtolower(trim((string)($order['tableNumber'] ?? ''))),
        strtolower(trim((string)($order['roomNumber'] ?? ''))),
        (string)($order['floorId'] ?? ''),
        strtolower(trim((string)($order['batchNumber'] ?? ''))),
        implode('+', $dists),
        (float)($order['totalAmount'] ?? 0),
        orderItemsSignature($items),
    ]);
}

/**
 * Find an active order with the same signature created in the last $windowSeconds.
 */
function findRecentDuplicateOrder(string $signature, int $windowSeconds = 10): ?array {
    $since = date('Y-m-d H:i:s', time() - $windowSeconds);
    $recent = db('orders')->findMany(['where' => [
        'isDeleted' => false,
        'createdAt' => ['gte' => $since],
    ]]);
    if (empty($recent)) return null;

    $ids = array_column($recent, 'id');
    $itemsByOrder = [];
    foreach (array_chunk($ids, 400) as $chunk) {
        $items = db('orderItems')->findMany(['where' => ['orderId' => ['in' => $chunk]]]);
        foreach ($items as $it) {
            $itemsByOrder[$it['orderId']][] = $it;
        }
    }

    foreach ($recent as $o) {
        if (isRoomServiceOrder($o)) continue;
        if (strtolower((string)($o['status'] ?? '')) === 'cancelled') continue;
        $items = $itemsByOrder[$o['id']] ?? [];
        if (empty($items)) continue;
        if (orderDedupSignature($o, $items) === $signature) return $o;
    }
    return null;
}

/**
 * Find existing duplicate pairs (identical content, consecutive order numbers,
 * same cashier, created within $windowSeconds). The second copy is returned
 * in 'remove'; the first copy is returned in 'keep'.
 */
function findDuplicateOrderPairs(int $windowSeconds = 60): array {
    $orders = db('orders')->findMany(['where' => ['isDeleted' => false]]);
    $orderIds = array_column($orders, 'id');
    $itemsByOrder = [];
    foreach (array_chunk($orderIds, 400) as $chunk) {
        $items = db('orderItems')->findMany(['where' => ['orderId' => ['in' => $chunk], 'isDeleted' => false]]);
        foreach ($items as $it) {
            $itemsByOrder[$it['orderId']][] = $it;
        }
    }

    $groups = [];
    foreach ($orders as $o) {
        if (isRoomServiceOrder($o)) continue;
        if (in_array(strtolower((string)($o['status'] ?? '')), ['cancelled', 'unconfirmed'], true)) continue;
        $num = (int)($o['orderNumber'] ?? 0);
        if ($num <= 0) continue;
        $items = $itemsByOrder[$o['id']] ?? [];
        if (empty($items)) continue;
        $groups[orderDedupSignature($o, $items)][] = [
            'order' => $o,
            'ts' => strtotime($o['createdAt'] ?? '') ?: 0,
            'num' => $num,
            'by' => (string)($o['createdBy']['id'] ?? ''),
        ];
    }

    $pairs = [];
    foreach ($groups as $group) {
        if (count($group) < 2) continue;
        usort($group, fn($a, $b) => [$a['ts'], $a['num']] <=> [$b['ts'], $b['num']]);
        $kept = $group[0];
        $prev = $group[0];
        for ($i = 1; $i < count($group); $i++) {
            $cur = $group[$i];
            $gap = $cur['ts'] - $prev['ts'];
            if ($cur['num'] === $prev['num'] + 1 && $gap >= 0 && $gap <= $windowSeconds && $cur['by'] === $prev['by']) {
                $pairs[] = ['keep' => $kept['order'], 'remove' => $cur['order']];
            } else {
                $kept = $cur;
            }
            $prev = $cur;
        }
    }
    return $pairs;
}
