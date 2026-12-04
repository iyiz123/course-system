<?php
declare(strict_types=1);
session_start();
$_SESSION = [];
session_destroy();
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['code'=>0]);
