<?php
session_start();
include '../config/db.php';

if (!isset($_SESSION['user_id'])) {
    $_SESSION['redirect_after_login'] = "user/checkout.php";
    header("Location: ../register.php");
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$is_ajax = (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
);

$order_placed = false;
$error = "";
$order_id = "";
$token_number = "";
$total_price = 0;
$item_count = 0;
$checkout_items = [];
$total = 0;

$user_stmt = mysqli_prepare($conn, "SELECT phone FROM users WHERE id = ?");
if (!$user_stmt) {
    if ($is_ajax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Unable to load your account.']);
        exit();
    }
    die("User query failed: " . mysqli_error($conn));
}
mysqli_stmt_bind_param($user_stmt, "i", $user_id);
mysqli_stmt_execute($user_stmt);
$user_result = mysqli_stmt_get_result($user_stmt);
$user = mysqli_fetch_assoc($user_result);
mysqli_stmt_close($user_stmt);

$phone_number = $user['phone'] ?? '';

if (isset($_GET['order_placed']) && $_GET['order_placed'] === '1') {
    $confirmation = $_SESSION['last_order_confirmation'] ?? null;
    if ($confirmation) {
        $order_placed = true;
        $order_id = $confirmation['order_id'];
        $token_number = $confirmation['token_number'];
        $total_price = $confirmation['total_price'];
        $item_count = $confirmation['item_count'];
    } else {
        header("Location: checkout.php");
        exit();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['place_order'])) {
    $payment_method = $_POST['payment_method'] ?? '';

    if (!in_array($payment_method, ['Khalti', 'Pay at Restaurant'], true)) {
        $error = "Please select a payment method.";
    } elseif (empty($phone_number)) {
        $error = "Your phone number is not available in your account.";
    } else {
        $cart_query = "SELECT ci.food_id, ci.quantity, food.price
                       FROM cart c
                       JOIN cart_item ci ON c.id = ci.cart_id
                       JOIN food ON ci.food_id = food.id
                       WHERE c.user_id = ?";
        $cart_stmt = mysqli_prepare($conn, $cart_query);

        if (!$cart_stmt) {
            $error = "Unable to load your cart.";
        } else {
            mysqli_stmt_bind_param($cart_stmt, "i", $user_id);
            mysqli_stmt_execute($cart_stmt);
            $cart_result = mysqli_stmt_get_result($cart_stmt);
            $cart_items = [];
            $total_price = 0;
            $item_count = 0;

            while ($item = mysqli_fetch_assoc($cart_result)) {
                $item['quantity'] = (int) $item['quantity'];
                $item['food_id'] = (int) $item['food_id'];
                $item['price'] = (float) $item['price'];
                $total_price += $item['price'] * $item['quantity'];
                $item_count += $item['quantity'];
                $cart_items[] = $item;
            }
            mysqli_stmt_close($cart_stmt);

            if (!$cart_items) {
                $error = "Your cart is empty.";
            } else {
                $token_number = random_int(100, 999);
                mysqli_begin_transaction($conn);

                try {
                    $order_query = "INSERT INTO orders
                                    (user_id, phone_number, token, total_price, status, order_date)
                                    VALUES (?, ?, ?, ?, 'Pending', NOW())";
                    $order_stmt = mysqli_prepare($conn, $order_query);
                    if (!$order_stmt) {
                        throw new Exception("Unable to prepare the order.");
                    }

                    mysqli_stmt_bind_param(
                        $order_stmt,
                        "isid",
                        $user_id,
                        $phone_number,
                        $token_number,
                        $total_price
                    );
                    if (!mysqli_stmt_execute($order_stmt)) {
                        throw new Exception("Could not create your order: " . mysqli_stmt_error($order_stmt));
                    }
                    $order_id = mysqli_insert_id($conn);
                    mysqli_stmt_close($order_stmt);

                    $item_query = "INSERT INTO order_items (order_id, food_id, quantity, price)
                                   VALUES (?, ?, ?, ?)";
                    $item_stmt = mysqli_prepare($conn, $item_query);
                    if (!$item_stmt) {
                        throw new Exception("Unable to prepare order items.");
                    }

                    foreach ($cart_items as $item) {
                        mysqli_stmt_bind_param(
                            $item_stmt,
                            "iiid",
                            $order_id,
                            $item['food_id'],
                            $item['quantity'],
                            $item['price']
                        );
                        if (!mysqli_stmt_execute($item_stmt)) {
                            throw new Exception("Could not save an order item: " . mysqli_stmt_error($item_stmt));
                        }
                    }
                    mysqli_stmt_close($item_stmt);

                    $payment_status = 'Pending';
                    $payment_query = "INSERT INTO payment (order_id, payment_method, payment_status)
                                      VALUES (?, ?, ?)";
                    $payment_stmt = mysqli_prepare($conn, $payment_query);
                    if (!$payment_stmt) {
                        throw new Exception("Unable to prepare payment details.");
                    }
                    mysqli_stmt_bind_param($payment_stmt, "iss", $order_id, $payment_method, $payment_status);
                    if (!mysqli_stmt_execute($payment_stmt)) {
                        throw new Exception("Could not save payment details: " . mysqli_stmt_error($payment_stmt));
                    }
                    mysqli_stmt_close($payment_stmt);

                    if ($payment_method === 'Pay at Restaurant') {
                        $clear_item_query = "DELETE ci
                                             FROM cart_item ci
                                             JOIN cart c ON ci.cart_id = c.id
                                             WHERE c.user_id = ?";
                        $clear_item_stmt = mysqli_prepare($conn, $clear_item_query);
                        if (!$clear_item_stmt) {
                            throw new Exception("Unable to clear cart items.");
                        }
                        mysqli_stmt_bind_param($clear_item_stmt, "i", $user_id);
                        if (!mysqli_stmt_execute($clear_item_stmt)) {
                            throw new Exception("Could not clear cart items.");
                        }
                        mysqli_stmt_close($clear_item_stmt);

                        $clear_cart_stmt = mysqli_prepare($conn, "DELETE FROM cart WHERE user_id = ?");
                        if (!$clear_cart_stmt) {
                            throw new Exception("Unable to clear your cart.");
                        }
                        mysqli_stmt_bind_param($clear_cart_stmt, "i", $user_id);
                        if (!mysqli_stmt_execute($clear_cart_stmt)) {
                            throw new Exception("Could not clear your cart.");
                        }
                        mysqli_stmt_close($clear_cart_stmt);
                    }

                    mysqli_commit($conn);

                    if ($payment_method === 'Khalti') {
                        if ($is_ajax) {
                            header('Content-Type: application/json');
                            echo json_encode([
                                'success' => true,
                                'payment_method' => 'Khalti',
                                'order_id' => $order_id
                            ]);
                            exit();
                        }

                        echo '<form id="khaltiForm" action="../Khalti/khalti_pay.php" method="POST">';
                        echo '<input type="hidden" name="order_id" value="' . htmlspecialchars((string) $order_id, ENT_QUOTES, 'UTF-8') . '">';
                        echo '</form><script>document.getElementById("khaltiForm").submit();</script>';
                        exit();
                    }

                    $_SESSION['last_order_confirmation'] = [
                        'order_id' => $order_id,
                        'token_number' => $token_number,
                        'total_price' => $total_price,
                        'item_count' => $item_count
                    ];

                    if ($is_ajax) {
                        header('Content-Type: application/json');
                        echo json_encode([
                            'success' => true,
                            'payment_method' => 'Pay at Restaurant',
                            'redirect' => 'checkout.php?order_placed=1'
                        ]);
                        exit();
                    }

                    header("Location: checkout.php?order_placed=1");
                    exit();
                } catch (Throwable $e) {
                    mysqli_rollback($conn);
                    $error = "We couldn't place your order. Please try again. " . $e->getMessage();
                }
            }
        }
    }

    if ($is_ajax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $error ?: 'Unable to place your order.']);
        exit();
    }
}

if (!$order_placed) {
    if (empty($phone_number)) {
        $error = "Your phone number is not available in your account.";
    }

    $display_query = "SELECT ci.food_id, ci.quantity, food.food_name AS name, food.price, food.image
                      FROM cart c
                      JOIN cart_item ci ON c.id = ci.cart_id
                      JOIN food ON ci.food_id = food.id
                      WHERE c.user_id = ?";
    $display_stmt = mysqli_prepare($conn, $display_query);
    if (!$display_stmt) {
        die("Cart query failed: " . mysqli_error($conn));
    }
    mysqli_stmt_bind_param($display_stmt, "i", $user_id);
    mysqli_stmt_execute($display_stmt);
    $display_result = mysqli_stmt_get_result($display_stmt);

    while ($row = mysqli_fetch_assoc($display_result)) {
        $total += $row['price'] * $row['quantity'];
        $checkout_items[] = $row;
    }
    mysqli_stmt_close($display_stmt);
}
?>

<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>
        <?php
        echo $order_placed
            ? 'Order Placed | CraveBite'
            : 'Checkout | CraveBite';
        ?>
    </title>

    <link
        rel="stylesheet"
        href="../css/checkout.css"
    >

</head>

<body>

<div class="checkout-page">

<?php if ($order_placed): ?>

    <div class="success-container">

        <div class="success-icon">
            🎉
        </div>

        <h1>
            Order Placed!
        </h1>

        <p>
            <?php echo $item_count; ?>
            item(s) ordered for
            <strong>
                Rs.
                <?php
                echo number_format(
                    $total_price,
                    2
                );
                ?>
            </strong>.
        </p>

        <p>
            Estimated preparation time:
            <strong>
                30–40 mins
            </strong>.
        </p>

        <div class="token-box">

            <div class="token-title">
                Your Token Number
            </div>

            <div class="token-number">
                #
                <?php
                echo htmlspecialchars(
                    $token_number
                );
                ?>
            </div>

        </div>


        <p>
            Please keep your token number.<br>
            We'll contact you when your order is ready.
        </p>

        <a
            href="../menu.php"
            class="continue-btn"
        >
            Continue Shopping
        </a>

        <br>

        <a
            href="../index.php"
            class="exit-btn"
        >
            Exit
        </a>

    </div>

<?php else: ?>

<div class="checkout-header">

    <a
        href="../menu.php"
        class="back-menu"
    >
        ← Continue Shopping
    </a>

    <h1>
        Checkout
    </h1>

    <p class="subtitle">
        Complete your order and choose your payment method.
    </p>

</div>

<?php if (!empty($error)): ?>

    <div class="error-message">

        <?php
        echo htmlspecialchars($error);
        ?>

    </div>

<?php endif; ?>

<?php if (count($checkout_items) == 0): ?>

    <div class="checkout-box">

        <h2>
            Your cart is empty
        </h2>

        <p>
            Please add food to your cart before checking out.
        </p>

        <a
            href="../menu.php"
            class="continue-btn"
        >
            Browse Food
        </a>

        <br>

        <a
            href="../index.php"
            class="exit-btn"
        >
            Exit
        </a>

    </div>

<?php else: ?>

    <div class="checkout-layout">

        <div class="checkout-summary">

            <h2>
                Your Order
            </h2>

            <?php foreach ($checkout_items as $row): ?>

                <div class="checkout-item">

                    <div>

                        <div class="checkout-item-name">

                            <?php
                            echo htmlspecialchars(
                                $row['name']
                            );
                            ?>

                        </div>

                        <div class="checkout-item-quantity">

                            ×
                            <?php
                            echo $row['quantity'];
                            ?>

                        </div>

                    </div>

                    <strong>

                        Rs.

                        <?php
                        echo number_format(
                            $row['price'] *
                            $row['quantity'],
                            2
                        );
                        ?>

                    </strong>

                </div>

            <?php endforeach; ?>

            <div class="summary-line">

                <span>
                    Subtotal
                </span>

                <span>

                    Rs.

                    <?php
                    echo number_format(
                        $total,
                        2
                    );
                    ?>

                </span>

            </div>

            <div class="divider"></div>

            <div class="total-line">

                <span>
                    Total
                </span>

                <strong>

                    Rs.

                    <?php
                    echo number_format(
                        $total,
                        2
                    );
                    ?>

                </strong>

            </div>

            <form
                action="checkout.php"
                method="POST"
                id="checkoutForm"
            >

                <div class="payment-section">

                    <h3>
                        Payment Method
                    </h3>

                    <label class="payment-option">

                        <input
                            type="radio"
                            name="payment_method"
                            value="Khalti"
                            required
                        >

                        <span>
                            Pay with Khalti
                        </span>

                    </label>

                    <label class="payment-option">

                        <input
                            type="radio"
                            name="payment_method"
                            value="Pay at Restaurant"
                            required
                        >

                        <span>
                            Pay at Restaurant
                        </span>

                    </label>

                </div>

                <button
                    type="submit"
                    name="place_order"
                    class="place-order-btn"
                    id="placeOrderButton"
                >
                    Place Pre-Order
                </button>

            </form>

        </div>

    </div>

<?php endif; ?>

<?php endif; ?>

</div>

<script>
const paymentOptions = document.querySelectorAll('input[name="payment_method"]');
const placeOrderButton = document.getElementById('placeOrderButton');
const checkoutForm = document.getElementById('checkoutForm');

paymentOptions.forEach(function(option) {
    option.addEventListener('change', function() {
        if (!placeOrderButton) return;
        placeOrderButton.textContent = this.value === 'Khalti'
            ? 'Place Order / Pay with Khalti'
            : 'Place Pre-Order';
    });
});

if (checkoutForm) {
    checkoutForm.addEventListener('submit', async function(event) {
        event.preventDefault();

        const selectedPayment = checkoutForm.querySelector('input[name="payment_method"]:checked');
        if (!selectedPayment) {
            alert('Please select a payment method.');
            return;
        }

        const originalText = placeOrderButton.textContent;
        placeOrderButton.disabled = true;
        placeOrderButton.textContent = 'Processing...';

        const formData = new FormData(checkoutForm);
        formData.append('place_order', '1');

        try {
            const response = await fetch('checkout.php', {
                method: 'POST',
                body: formData,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });

            const result = await response.json();

            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Unable to place your order.');
            }

            if (result.payment_method === 'Khalti') {
                const khaltiForm = document.createElement('form');
                khaltiForm.method = 'POST';
                khaltiForm.action = '../Khalti/khalti_pay.php';

                const orderInput = document.createElement('input');
                orderInput.type = 'hidden';
                orderInput.name = 'order_id';
                orderInput.value = result.order_id;

                khaltiForm.appendChild(orderInput);
                document.body.appendChild(khaltiForm);
                khaltiForm.submit();
                return;
            }

            window.location.href = result.redirect;
        } catch (error) {
            alert(error.message || 'Something went wrong. Please try again.');
            placeOrderButton.disabled = false;
            placeOrderButton.textContent = originalText;
        }
    });
}
</script>

</body>

</html>