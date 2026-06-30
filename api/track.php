<?php
/**
 * Slice+ Order Tracking API
 * Auto status update based on time elapsed
 * 
 * GET:  /api/track.php?order=XXXXXX           → Get order status
 * POST: /api/track.php  {key, order, status}   → Update order status
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

$ORDERS_DIR = __DIR__ . '/../cache/orders/';
$UPDATE_KEY = 'sliceplus2025sync';

if (!is_dir($ORDERS_DIR)) {
    mkdir($ORDERS_DIR, 0755, true);
}

// =============================================
// AUTO STATUS CALCULATOR — FIXED
// =============================================
function auto_update_status(&$data) {
    // Stop auto-update only for truly final statuses
    $finalStatuses = ['delivered', 'picked_up', 'cancelled'];
    if (in_array($data['status'], $finalStatuses)) return false;

    // ✅ FIXED: Removed Uber Direct block — always use time-based auto update
    // This ensures both pickup and delivery orders always auto-update

    $placedAt = isset($data['placed_at']) ? strtotime($data['placed_at']) : null;
    if (!$placedAt) return false;

    $isDelivery = ($data['type'] === 'delivery');
    $elapsedMin = (time() - $placedAt) / 60;

    $oldStatus = $data['status'];
    $newStatus = $oldStatus;
    $newTime = $data['estimated_time'] ?? '';

    if ($isDelivery) {
        // Delivery timing
        if ($elapsedMin >= 35) {
            $newStatus = 'delivered';
            $newTime = 'Delivered!';
        } elseif ($elapsedMin >= 15) {
            $newStatus = 'out_for_delivery';
            $newTime = 'On the way!';
        } elseif ($elapsedMin >= 5) {
            $newStatus = 'preparing';
            $newTime = '20-30 min';
        } else {
            $newStatus = 'placed';
            $newTime = '30-45 min';
        }
    } else {
        // Pickup timing
        if ($elapsedMin >= 30) {
            $newStatus = 'picked_up';
            $newTime = 'Picked up!';
        } elseif ($elapsedMin >= 15) {
            $newStatus = 'ready_for_pickup';
            $newTime = 'Ready now!';
        } elseif ($elapsedMin >= 5) {
            $newStatus = 'preparing';
            $newTime = '10-15 min';
        } else {
            $newStatus = 'placed';
            $newTime = '20-30 min';
        }
    }

    // Only update if status actually changed
    if ($newStatus !== $oldStatus) {
        $data['status'] = $newStatus;
        $data['estimated_time'] = $newTime;
        $data['updated_at'] = date('c');

        // Add to history only if not already there
        $existing = array_column($data['status_history'] ?? [], 'status');
        if (!in_array($newStatus, $existing)) {
            $data['status_history'][] = [
                'status' => $newStatus,
                'time'   => date('c'),
                'note'   => ucfirst(str_replace('_', ' ', $newStatus)) . ' (auto)'
            ];
        }
        return true;
    }
    return false;
}

// ── GET — fetch order ─────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $orderNum = trim($_GET['order'] ?? '');

    if (empty($orderNum)) {
        echo json_encode(['success' => false, 'message' => 'Order number required']);
        exit;
    }

    $orderNum = str_replace('#', '', $orderNum);
    $orderNum = preg_replace('/[^A-Za-z0-9\-]/', '', $orderNum);

    $file = $ORDERS_DIR . $orderNum . '.json';

    if (!file_exists($file)) {
        echo json_encode(['success' => false, 'message' => 'Order not found']);
        exit;
    }

    $data = json_decode(file_get_contents($file), true);
    if (!$data) {
        echo json_encode(['success' => false, 'message' => 'Order data error']);
        exit;
    }

    // Auto-update status based on time
    $changed = auto_update_status($data);
    if ($changed) {
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT));
    }

    echo json_encode(['success' => true, 'order' => $data]);
    exit;
}

// ── POST — save order or manual status update ─────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);

    // Save new order (called from checkout.php)
    if (isset($input['action']) && $input['action'] === 'save_order') {
        $order = $input['order'] ?? null;
        if (!$order || empty($order['number'])) {
            echo json_encode(['success' => false, 'message' => 'Invalid order data']);
            exit;
        }

        $orderData = [
            'number'       => $order['number'],
            'type'         => $order['type'] ?? 'pickup',
            'status'       => 'placed',
            'status_history' => [
                ['status' => 'placed', 'time' => date('c'), 'note' => 'Order placed and paid']
            ],
            'customer'     => [
                'name'    => $order['customer']['name'] ?? '',
                'phone'   => $order['customer']['phone'] ?? '',
                'email'   => $order['customer']['email'] ?? '',
                'address' => $order['customer']['address'] ?? '',
                'city'    => $order['customer']['city'] ?? '',
                'postal'  => $order['customer']['postal'] ?? ''
            ],
            'items'        => $order['items'] ?? [],
            'subtotal'     => $order['subtotal'] ?? '0.00',
            'tax'          => $order['tax'] ?? '0.00',
            'delivery_fee' => $order['delivery_fee'] ?? '0.00',
            'total'        => $order['total'] ?? '0.00',
            'payment'      => $order['payment'] ?? null,
            'placed_at'    => date('c'),
            'updated_at'   => date('c'),
            'estimated_time' => ($order['type'] === 'delivery') ? '30-45 min' : '20-30 min'
        ];

        $num = preg_replace('/[^A-Za-z0-9\-]/', '', $order['number']);
        file_put_contents($ORDERS_DIR . $num . '.json', json_encode($orderData, JSON_PRETTY_PRINT));

        echo json_encode(['success' => true, 'message' => 'Order saved']);
        exit;
    }

    // Manual status update (with key)
    $key      = $input['key'] ?? '';
    $orderNum = $input['order'] ?? '';
    $newStatus = $input['status'] ?? '';
    $note     = $input['note'] ?? '';

    if ($key !== $UPDATE_KEY) {
        echo json_encode(['success' => false, 'message' => 'Invalid key']);
        exit;
    }

    if (empty($orderNum) || empty($newStatus)) {
        echo json_encode(['success' => false, 'message' => 'Order number and status required']);
        exit;
    }

    $validStatuses = ['placed', 'preparing', 'ready_for_pickup', 'out_for_delivery', 'delivered', 'picked_up', 'cancelled'];
    if (!in_array($newStatus, $validStatuses)) {
        echo json_encode(['success' => false, 'message' => 'Invalid status']);
        exit;
    }

    $orderNum = preg_replace('/[^A-Za-z0-9\-]/', '', str_replace('#', '', $orderNum));
    $file = $ORDERS_DIR . $orderNum . '.json';

    if (!file_exists($file)) {
        echo json_encode(['success' => false, 'message' => 'Order not found']);
        exit;
    }

    $data = json_decode(file_get_contents($file), true);
    $data['status'] = $newStatus;
    $data['updated_at'] = date('c');
    $data['status_history'][] = [
        'status' => $newStatus,
        'time'   => date('c'),
        'note'   => $note ?: ucfirst(str_replace('_', ' ', $newStatus))
    ];

    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT));

    echo json_encode(['success' => true, 'message' => 'Status updated to ' . $newStatus, 'order' => $data]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Invalid request']);