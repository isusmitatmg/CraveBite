<?php
session_start();
header('Content-Type: application/json');
require_once '../config/db.php';

function respond($success, $message, $data = [], $status = 200) {
    http_response_code($status);
    echo json_encode(array_merge(['success' => $success, 'message' => $message], $data));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(false, 'Invalid request method.', [], 405);
$food_id = filter_input(INPUT_POST, 'food_id', FILTER_VALIDATE_INT);
if (!$food_id) respond(false, 'Invalid food item.', [], 400);

if (isset($_SESSION['user_id'])) {
    $user_id = (int) $_SESSION['user_id'];
    $stmt = mysqli_prepare($conn, "DELETE ci FROM cart_item ci JOIN cart c ON c.id = ci.cart_id WHERE c.user_id = ? AND ci.food_id = ?");
    if (!$stmt) respond(false, 'Could not remove item.', [], 500);
    mysqli_stmt_bind_param($stmt, 'ii', $user_id, $food_id);
    $ok = mysqli_stmt_execute($stmt);
    $removed = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);
    if (!$ok) respond(false, 'Could not remove item.', [], 500);
} else {
    $removed = isset($_SESSION['guest_cart'][$food_id]) ? 1 : 0;
    unset($_SESSION['guest_cart'][$food_id]);
}
if (!$removed) respond(false, 'Cart item not found.', [], 404);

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
        $id = (int) $id; $qty = (int) $qty;
        $stmt = mysqli_prepare($conn, "SELECT price FROM food WHERE id = ? AND is_active = 1");
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($row) { $total += (float) $row['price'] * $qty; $count += $qty; }
    }
}
respond(true, 'Item removed.', ['food_id' => $food_id, 'total' => $total, 'cart_count' => $count, 'empty' => $count === 0]);
