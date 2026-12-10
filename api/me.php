<?php
require_once __DIR__ . '/../includes/auth.php';
$u = current_user();
ok(['user' => $u, 'csrf' => $_SESSION['csrf'], 'venue' => venue()]);
