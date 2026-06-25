<?php
require_once 'db_config.php';
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    echo json_encode(['success' => false, 'messages' => []]);
    exit;
}

$session_user = $_SESSION['user_id'] ?? 0;
$user_id = 0;
$conversation_id = $_GET['conversation_id'] ?? 0;

if (empty($conversation_id)) {
    echo json_encode(['success' => true, 'messages' => []]);
    exit;
}

try {
    if (is_numeric($session_user)) {
        $sid = intval($session_user);
        $stmt0 = $conn->prepare("SELECT id FROM users WHERE id = ?");
        $stmt0->bind_param("i", $sid);
        $stmt0->execute();
        $r0 = $stmt0->get_result();
        if ($r0->num_rows > 0) { $user_id = $sid; }
        $stmt0->close();
        if (!$user_id) {
            $stmt0 = $conn->prepare("SELECT id FROM users WHERE user_id = ?");
            $stmt0->bind_param("s", $session_user);
            $stmt0->execute();
            $r0 = $stmt0->get_result();
            if ($r0->num_rows > 0) { $user_id = intval($r0->fetch_assoc()['id']); }
            $stmt0->close();
        }
        if (!$user_id && !empty($_SESSION['email'])) {
            $em = $_SESSION['email'];
            $stmt0 = $conn->prepare("SELECT id FROM users WHERE email = ?");
            $stmt0->bind_param("s", $em);
            $stmt0->execute();
            $r0 = $stmt0->get_result();
            if ($r0->num_rows > 0) { $user_id = intval($r0->fetch_assoc()['id']); }
            $stmt0->close();
        }
    } else {
        $stmt0 = $conn->prepare("SELECT id FROM users WHERE user_id = ?");
        $stmt0->bind_param("s", $session_user);
        $stmt0->execute();
        $r0 = $stmt0->get_result();
        if ($r0->num_rows > 0) { $user_id = intval($r0->fetch_assoc()['id']); }
        $stmt0->close();
        if (!$user_id && !empty($_SESSION['email'])) {
            $em = $_SESSION['email'];
            $stmt0 = $conn->prepare("SELECT id FROM users WHERE email = ?");
            $stmt0->bind_param("s", $em);
            $stmt0->execute();
            $r0 = $stmt0->get_result();
            if ($r0->num_rows > 0) { $user_id = intval($r0->fetch_assoc()['id']); }
            $stmt0->close();
        }
    }

    if (!$user_id) {
        echo json_encode(['success' => false, 'messages' => []]);
        exit;
    }

    // Ensure read_at column exists
    $col = $conn->query("SHOW COLUMNS FROM chat_messages LIKE 'read_at'");
    if (!$col || $col->num_rows === 0) {
        @$conn->query("ALTER TABLE chat_messages ADD COLUMN read_at TIMESTAMP NULL DEFAULT NULL AFTER is_read");
    }

    // Mark messages from the other user as read and set read_at
    $stmtMark = $conn->prepare("UPDATE chat_messages SET is_read = 1, read_at = IF(read_at IS NULL, NOW(), read_at) WHERE conversation_id = ? AND sender_id != ? AND (is_read = 0 OR read_at IS NULL)");
    if ($stmtMark) { $stmtMark->bind_param("ii", $conversation_id, $user_id); $stmtMark->execute(); $stmtMark->close(); }

    $stmt = $conn->prepare("SELECT cm.id, cm.conversation_id, cm.sender_id, cm.message, cm.created_at, cm.read_at, u.full_name as sender_name FROM chat_messages cm JOIN users u ON cm.sender_id = u.id JOIN chat_conversations c ON cm.conversation_id = c.id WHERE cm.conversation_id = ? AND (c.user1_id = ? OR c.user2_id = ?) ORDER BY cm.created_at ASC");
    $stmt->bind_param("iii", $conversation_id, $user_id, $user_id);
    $stmt->execute();
    $result = $stmt->get_result();

    $messages = [];
    $ids = [];
    while ($row = $result->fetch_assoc()) {
        $messages[] = $row;
        $ids[] = intval($row['id']);
    }
    $stmt->close();

    $attachments = [];
    if (!empty($ids)) {
        $in = implode(',', $ids);
        $q = $conn->query("SELECT message_id, file_path, original_name, mime_type FROM chat_attachments WHERE message_id IN ($in) ORDER BY id ASC");
        if ($q) {
            while ($a = $q->fetch_assoc()) {
                $mid = intval($a['message_id']);
                if (!isset($attachments[$mid])) { $attachments[$mid] = []; }
                $attachments[$mid][] = $a;
            }
        }
    }

    $out = [];
    foreach ($messages as $m) {
        $mid = intval($m['id']);
        $out[] = [
            'id' => $mid,
            'conversation_id' => intval($m['conversation_id']),
            'sender_id' => intval($m['sender_id']),
            'sender_name' => $m['sender_name'],
            'message' => $m['message'],
            'created_at' => $m['created_at'],
            'read_at' => $m['read_at'],
            'attachments' => $attachments[$mid] ?? []
        ];
    }

    echo json_encode(['success' => true, 'messages' => $out]);

} catch (Exception $e) {
    error_log('Get Messages Error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'messages' => []]);
}

$conn->close();
?>
