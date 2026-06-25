<?php
// validate_session.php
session_start();

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    http_response_code(401);
    echo json_encode(['valid' => false, 'message' => 'Not logged in']);
    exit;
}

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['valid' => false, 'message' => 'User ID not found in session']);
    exit;
}

echo json_encode([
    'valid' => true, 
    'user_id' => $_SESSION['user_id'],
    'user_name' => $_SESSION['full_name'] ?? 'User'
]);
?>