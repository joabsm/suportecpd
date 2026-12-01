<?php
require __DIR__ . '/includes/init.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') { $_SESSION = []; session_destroy(); }
go('login.php');
