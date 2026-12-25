<?php
session_start();
header('Content-Type: application/json');
require_once '../config/db.php';

function respond($success, $message, $data = [], $status = 200) {
    http_response_code($status);
    echo json_encode(array_merge(['success' => $success, 'message' => $message], $data));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(false, 'Invalid request method.', [], 405);
}

$food_id = filter_input(INPUT_POST, 'food_id', FILTER_VALIDATE_INT);
$action = $_POST['action'] ?? '';
if (!$food_id || !in_array($action, ['increase', 'decrease'], true)) {
    respond(false, 'Invalid cart request.', [], 400);
}

if (isset($_SESSION['user_id'])) {
    $user_id = (int) $_SESSION['user_id'];
    $stmt = mysqli_prepare($conn, "SELECT ci.id, ci.quantity FROM cart c JOIN cart_item ci ON ci.cart_id = c.id WHERE c.user_id = ? AND ci.food_id = ? LIMIT 1");
    if (!$stmt) respond(false, 'Could not access cart.', [], 500);
    mysqli_stmt_bind_param($stmt, 'ii', $user_id, $food_id);
    mysqli_stmt_execute($stmt);
    $item = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$item) respond(false, 'Cart item not found.', [], 404);

    $quantity = (int) $item['quantity'];
    $quantity = $action === 'increase' ? min(20, $quantity + 1) : max(1, $quantity - 1);
    $update = mysqli_prepare($conn, "UPDATE cart_item SET quantity = ? WHERE id = ?");
    if (!$update) respond(false, 'Could not update quantity.', [], 500);
    mysqli_stmt_bind_param($update, 'ii', $quantity, $item['id']);
    $ok = mysqli_stmt_execute($update);
    mysqli_stmt_close($update);
    if (!$ok) respond(false, 'Could not update quantity.', [], 500);
} else {
    if (!isset($_SESSION['guest_cart'][$food_id])) respond(false, 'Cart item not found.', [], 404);
    $quantity = (int) $_SESSION['guest_cart'][$food_id];
    $quantity = $action === 'increase' ? min(20, $quantity + 1) : max(1, $quantity - 1);
    $_SESSION['guest_cart'][$food_id] = $quantity;
}

$stmt = mysqli_prepare($conn, "SELECT price FROM food WHERE id = ? AND is_active = 1");
mysqli_stmt_bind_param($stmt, 'i', $food_id);
mysqli_stmt_execute($stmt);
$food = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);
if (!$food) respond(false, 'Food is no longer available.', [], 404);

$total = 0;
$count = 0;
if (isset($_SESSION['user_id'])) {
    $stmt = mysqli_prepare($conn, "SELECT COALESCE(SUM(ci.quantity * f.price), 0) AS total, COALESCE(SUM(ci.quantity), 0) AS item_count FROM cart c JOIN cart_item ci ON ci.cart_id = c.id JOIN food f ON f.id = ci.food_id AND f.is_active = 1 WHERE c.user_id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $summary = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    $total = (float) $summary['total'];
    $count = (int) $summary['item_count'];
} else {
    foreach ($_SESSION['guest_cart'] ?? [] as $id => $qty) {
        $id = (int) $id;
        $qty = (int) $qty;
        $stmt = mysqli_prepare($conn, "SELECT price FROM food WHERE id = ? AND is_active = 1");
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($row) { $total += (float) $row['price'] * $qty; $count += $qty; }
    }
}

respond(true, 'Cart quantity updated.', [
    'food_id' => $food_id,
    'quantity' => $quantity,
    'price' => (float) $food['price'],
    'subtotal' => (float) $food['price'] * $quantity,
    'total' => $total,
    'cart_count' => $count
]);
