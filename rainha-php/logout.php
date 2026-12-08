<?php
require __DIR__ . '/includes/init.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') { lembrar_esquecer($pdo); $_SESSION = []; session_destroy(); }
go('login.php');
