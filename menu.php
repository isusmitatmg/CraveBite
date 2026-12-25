
<?php

session_start();

include "config/db.php";

// Cart count
$cart_count = 0;

if (isset($_SESSION['user_id'])) {

    $user_id = (int)$_SESSION['user_id'];

    $count_stmt = mysqli_prepare(
        $conn,
        "SELECT COALESCE(SUM(ci.quantity), 0) AS total
         FROM cart c
         JOIN cart_item ci ON c.id = ci.cart_id
         WHERE c.user_id = ?"
    );

    if ($count_stmt) {

        mysqli_stmt_bind_param($count_stmt, "i", $user_id);
        mysqli_stmt_execute($count_stmt);

        $count = mysqli_fetch_assoc(mysqli_stmt_get_result($count_stmt));

        $cart_count = (int)($count['total'] ?? 0);

        mysqli_stmt_close($count_stmt);
    }

} elseif (!empty($_SESSION['guest_cart'])) {

    $cart_count = (int)array_sum($_SESSION['guest_cart']);
}

// Get food (only active items)
$result = mysqli_query(
    $conn,
    "SELECT
        food.id,
        food.food_name,
        food.description,
        food.price,
        food.image,
        category.category_name
     FROM food
     LEFT JOIN category ON food.category_id = category.id
     WHERE food.is_active = 1
     ORDER BY food.id DESC"
);

if (!$result) {
    die("Menu query failed: " . mysqli_error($conn));
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Food Menu | CraveBite</title>

    <link rel="stylesheet" href="css/menu.css">

</head>

<body>

<header>

    <nav class="navbar">

        <div class="brand">
            CraveBite
        </div>

        <ul class="nav-links">

            <li><a href="index.php">Home</a></li>
            <li><a href="menu.php">Menu</a></li>

            <?php if (isset($_SESSION['user_id'])): ?>
                <li><a href="user/my_order.php">My Orders</a></li>
            <?php endif; ?>

            <li>
                <a href="cart.php" class="cart-link">

                    Cart 🛒

                    <span
                        id="cart-badge"
                        class="cart-badge"
                        <?php echo $cart_count == 0 ? 'style="display:none;"' : ''; ?>
                    >
                        <?php echo $cart_count; ?>
                    </span>

                </a>
            </li>

            <?php if (isset($_SESSION['user_id'])): ?>

                <li><a href="logout.php">Logout</a></li>

            <?php else: ?>

                <li><a href="login.php">Login</a></li>
                <li><a href="register.php">Register</a></li>

            <?php endif; ?>

        </ul>

    </nav>

</header>

<section class="popular">

    <h2>Our Menu</h2>

    <p class="section-subtitle">
        Choose your favorite food and add it to your cart.
    </p>

    <br>

    <div class="food-container">

        <?php while ($row = mysqli_fetch_assoc($result)): ?>

            <div class="food-card">

                <img
                    src="uploads/<?php echo htmlspecialchars($row['image'] ?? ''); ?>"
                    alt="<?php echo htmlspecialchars($row['food_name']); ?>"
                >

                <h3>
                    <?php echo htmlspecialchars($row['food_name']); ?>
                </h3>

                <p class="food-description">
                    <?php echo htmlspecialchars($row['description'] ?? ''); ?>
                </p>

                <p class="category-name">
                    Category:
                    <?php echo htmlspecialchars($row['category_name'] ?? 'Uncategorized'); ?>
                </p>

                <p class="food-price">
                    <br>
                    <strong>
                        Rs. <?php echo number_format((float)$row['price'], 2); ?>
                    </strong>
                </p>

                <form class="add-cart-form" method="POST">

                    <input
                        type="hidden"
                        name="food_id"
                        value="<?php echo (int)$row['id']; ?>"
                    >

                    <div class="quantity-box">

                        <button
                            type="button"
                            class="quantity-btn"
                            onclick="changeQuantity(<?php echo (int)$row['id']; ?>, -1)"
                        >
                            −
                        </button>

                        <input
                            type="number"
                            id="quantity-<?php echo (int)$row['id']; ?>"
                            name="quantity"
                            value="1"
                            min="1"
                            max="20"
                        >

                        <button
                            type="button"
                            class="quantity-btn"
                            onclick="changeQuantity(<?php echo (int)$row['id']; ?>, 1)"
                        >
                            +
                        </button>

                    </div>

                    <button type="submit" class="main-btn">
                        Add to Cart
                    </button>

                </form>

            </div>

        <?php endwhile; ?>

    </div>

</section>

<script>

function changeQuantity(id, step) {

    const input = document.getElementById("quantity-" + id);

    const current = parseInt(input.value) || 1;

    input.value = Math.min(20, Math.max(1, current + step));
}

document.querySelectorAll(".add-cart-form").forEach(function (form) {

    form.addEventListener("submit", function (e) {

        e.preventDefault();

        const quantityInput = form.querySelector('input[name="quantity"]');
        const button = form.querySelector(".main-btn");

        let qty = Math.min(20, Math.max(1, parseInt(quantityInput.value) || 1));

        quantityInput.value = qty;

        button.disabled = true;

        fetch("add_to_cart.php", {
            method: "POST",
            headers: { "X-Requested-With": "XMLHttpRequest" },
            body: new FormData(form)
        })
        .then(function (response) {

            if (!response.ok) {
                throw new Error("Failed to add item to cart");
            }

            const badge = document.getElementById("cart-badge");

            badge.textContent = (parseInt(badge.textContent) || 0) + qty;
            badge.style.display = "flex";

            button.textContent = "Added ✓";

            setTimeout(function () {
                button.textContent = "Add to Cart";
            }, 1200);
        })
        .catch(function (error) {

            console.error(error);

            button.textContent = "Try again";

            setTimeout(function () {
                button.textContent = "Add to Cart";
            }, 1500);
        })
        .finally(function () {
            button.disabled = false;
        });
    });
});

</script>

</body>
</html>
