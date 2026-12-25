<?php

session_start();
include "config/db.php";


/* Only allow POST request */
if ($_SERVER["REQUEST_METHOD"] != "POST") {
    header("Location: menu.php");
    exit();
}

$food_id = isset($_POST['food_id']) ? (int)$_POST['food_id'] : 0;
$quantity = isset($_POST['quantity']) ? (int)$_POST['quantity'] : 1;

if ($food_id <= 0) {
    header("Location: menu.php");
    exit();
}

$quantity = max(1, min(20, $quantity));

/* Check if food exists and is active */
$food_query = "SELECT id FROM food WHERE id = ? AND is_active = 1";
$stmt = mysqli_prepare($conn, $food_query);

if (!$stmt) {
    header("Location: menu.php");
    exit();
}

mysqli_stmt_bind_param($stmt, "i", $food_id);
mysqli_stmt_execute($stmt);
$food_result = mysqli_stmt_get_result($stmt);

if (mysqli_num_rows($food_result) == 0) {
    mysqli_stmt_close($stmt);
    header("Location: menu.php");
    exit();
}

mysqli_stmt_close($stmt);

/* LOGGED-IN USER */

if (isset($_SESSION['user_id'])) {

    $user_id = (int) $_SESSION['user_id'];

    /* FIND THE USER'S CART, OR CREATE IT ONLY IF THEY HAVE NONE */

    $cart_stmt = mysqli_prepare(
        $conn,
        "SELECT id FROM cart WHERE user_id = ?"
    );

    mysqli_stmt_bind_param($cart_stmt, "i", $user_id);
    mysqli_stmt_execute($cart_stmt);

    $cart_row = mysqli_fetch_assoc(mysqli_stmt_get_result($cart_stmt));

    mysqli_stmt_close($cart_stmt);

    if ($cart_row) {

        $cart_id = (int) $cart_row['id'];

    } else {

        $insert_cart_stmt = mysqli_prepare(
            $conn,
            "INSERT INTO cart (user_id) VALUES (?)"
        );

        mysqli_stmt_bind_param($insert_cart_stmt, "i", $user_id);
        mysqli_stmt_execute($insert_cart_stmt);

        $cart_id = mysqli_insert_id($conn);

        mysqli_stmt_close($insert_cart_stmt);
    }

    /* IS THIS FOOD ALREADY IN THE CART? */

    $check_query = "SELECT id, quantity
                    FROM cart_item
                    WHERE cart_id = ?
                    AND food_id = ?";

    $stmt = mysqli_prepare($conn, $check_query);

    mysqli_stmt_bind_param($stmt, "ii", $cart_id, $food_id);
    mysqli_stmt_execute($stmt);

    $result = mysqli_stmt_get_result($stmt);

    if (mysqli_num_rows($result) > 0) {

        /* YES: INCREASE THE QUANTITY */

        $cart_item = mysqli_fetch_assoc($result);

        $new_quantity = min($cart_item['quantity'] + $quantity, 20);

        $update_stmt = mysqli_prepare(
            $conn,
            "UPDATE cart_item SET quantity = ? WHERE id = ?"
        );

        mysqli_stmt_bind_param(
            $update_stmt,
            "ii",
            $new_quantity,
            $cart_item['id']
        );

        mysqli_stmt_execute($update_stmt);
        mysqli_stmt_close($update_stmt);

    } else {

        /* NO: ADD IT AS A NEW CART ITEM */

        $insert_stmt = mysqli_prepare(
            $conn,
            "INSERT INTO cart_item (cart_id, food_id, quantity)
             VALUES (?, ?, ?)"
        );

        mysqli_stmt_bind_param(
            $insert_stmt,
            "iii",
            $cart_id,
            $food_id,
            $quantity
        );

        mysqli_stmt_execute($insert_stmt);
        mysqli_stmt_close($insert_stmt);
    }

    mysqli_stmt_close($stmt);

}

/* GUEST USER */

else {

    if (!isset($_SESSION['guest_cart'])) {
        $_SESSION['guest_cart'] = [];
    }

    if (isset($_SESSION['guest_cart'][$food_id])) {

        $_SESSION['guest_cart'][$food_id] = min(
            $_SESSION['guest_cart'][$food_id] + $quantity,
            20
        );

    } else {

        $_SESSION['guest_cart'][$food_id] = $quantity;
    }

}

/* AJAX REQUEST */

if (
    isset($_SERVER['HTTP_X_REQUESTED_WITH']) &&
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === "xmlhttprequest"
) {
    http_response_code(204);
    exit();
}

/* Normal request */

header("Location: menu.php");
exit();