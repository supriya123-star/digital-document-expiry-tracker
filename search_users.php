<?php
require_once 'db_config.php';
session_start();

header('Content-Type: application/json');

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    echo json_encode(['success' => false, 'message' => 'Not logged in', 'users' => []]);
    exit;
}

$query = trim($_GET['q'] ?? '');
$session_user = $_SESSION['user_id'] ?? 0;
$current_user_id = 0;

if (strlen($query) < 1) {
    echo json_encode(['success' => true, 'users' => []]);
    exit;
}

try {
    // Normalize session to numeric users.id
    if (is_numeric($session_user)) {
        $sid = intval($session_user);
        $stmt0 = $conn->prepare("SELECT id FROM users WHERE id = ?");
        $stmt0->bind_param("i", $sid);
        $stmt0->execute();
        $r0 = $stmt0->get_result();
        if ($r0->num_rows > 0) { $current_user_id = $sid; }
        $stmt0->close();
        if (!$current_user_id) {
            $stmt0 = $conn->prepare("SELECT id FROM users WHERE user_id = ?");
            $stmt0->bind_param("s", $session_user);
            $stmt0->execute();
            $r0 = $stmt0->get_result();
            if ($r0->num_rows > 0) { $current_user_id = intval($r0->fetch_assoc()['id']); }
            $stmt0->close();
        }
    } else {
        $stmt0 = $conn->prepare("SELECT id FROM users WHERE user_id = ?");
        $stmt0->bind_param("s", $session_user);
        $stmt0->execute();
        $r0 = $stmt0->get_result();
        if ($r0->num_rows > 0) { $current_user_id = intval($r0->fetch_assoc()['id']); }
        $stmt0->close();
    }
    // Detect name columns
    $columns = [];
    $res = $conn->query("DESCRIBE users");
    while ($row = $res->fetch_assoc()) { $columns[] = $row['Field']; }
    
    $nameExpr = null;
    if (in_array('full_name', $columns)) {
        $nameExpr = 'full_name';
    } elseif (in_array('name', $columns)) {
        $nameExpr = 'name';
    } elseif (in_array('username', $columns)) {
        $nameExpr = 'username';
    } elseif (in_array('first_name', $columns) && in_array('last_name', $columns)) {
        $nameExpr = "CONCAT(first_name, ' ', last_name)";
    } else {
        $nameExpr = 'email';
    }

    $sql = "SELECT id, $nameExpr AS full_name, email, profile_photo FROM users WHERE (email LIKE ? OR $nameExpr LIKE ?) AND id != ? LIMIT 10";
    $stmt = $conn->prepare($sql);
    $like = '%' . $query . '%';
    $stmt->bind_param('ssi', $like, $like, $current_user_id);
    $stmt->execute();
    $result = $stmt->get_result();

    $users = [];
    while ($row = $result->fetch_assoc()) {
        $name = $row['full_name'] ?: $row['email'];
        $initials = strtoupper(substr($name, 0, 1));
        $users[] = [
            'id' => intval($row['id']),
            'full_name' => $name,
            'email' => $row['email'],
            'initials' => $initials,
            'profile_photo' => $row['profile_photo'] ?? ''
        ];
    }
    $stmt->close();

    echo json_encode(['success' => true, 'users' => $users]);

} catch (Exception $e) {
    error_log('Search Users Error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Server error', 'users' => []]);
}

$conn->close();
?>
