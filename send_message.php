<?php
require_once 'db_config.php';
session_start();

header('Content-Type: application/json');

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit;
}

$session_user = $_SESSION['user_id'] ?? 0;
$user_id = 0;
$conversation_id = intval($_POST['conversation_id'] ?? 0);
$message = trim($_POST['message'] ?? '');

if (empty($conversation_id)) {
    echo json_encode(['success' => false, 'message' => 'Missing conversation']);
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
        echo json_encode(['success' => false, 'message' => 'Your user account not found in database']);
        exit;
    }
    $stmt = $conn->prepare("SELECT id FROM chat_conversations WHERE id = ? AND (user1_id = ? OR user2_id = ?)");
    $stmt->bind_param("iii", $conversation_id, $user_id, $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result->num_rows === 0) {
        echo json_encode(['success' => false, 'message' => 'Conversation not found or access denied']);
        exit;
    }
    $stmt->close();

    $stmt = $conn->prepare("INSERT INTO chat_messages (conversation_id, sender_id, message, created_at) VALUES (?, ?, ?, NOW())");
    $stmt->bind_param("iis", $conversation_id, $user_id, $message);
    if (!$stmt->execute()) {
        echo json_encode(['success' => false, 'message' => 'Failed to send message']);
        exit;
    }
    $message_id = $conn->insert_id;
    $stmt->close();

    $attachment_error = null;
    $attachments_out = [];
    if (isset($_FILES['attachment']) && is_array($_FILES['attachment'])) {
        if ($_FILES['attachment']['error'] !== UPLOAD_ERR_OK && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE) {
            $code = $_FILES['attachment']['error'];
            $map = [
                UPLOAD_ERR_INI_SIZE => 'File exceeds server limit',
                UPLOAD_ERR_FORM_SIZE => 'File exceeds form limit',
                UPLOAD_ERR_PARTIAL => 'File was only partially uploaded',
                UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder',
                UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
                UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the upload'
            ];
            $attachment_error = isset($map[$code]) ? $map[$code] : 'Unknown upload error';
        }
    }

    if (isset($_FILES['attachment']) && is_array($_FILES['attachment']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['attachment'];
        $allowed = ['application/pdf','image/jpeg','image/png','image/jpg','application/msword','application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
        $maxSize = 5 * 1024 * 1024;
        if ($file['size'] > 0 && $file['size'] <= $maxSize) {
            $mime = null;
            if (function_exists('finfo_open')) {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                if ($finfo) { $mime = finfo_file($finfo, $file['tmp_name']); finfo_close($finfo); }
            }
            if (!$mime && !empty($file['type'])) { $mime = $file['type']; }
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $extAllowed = in_array($ext, ['pdf','jpeg','jpg','png','doc','docx']);
            if (($mime && in_array($mime, $allowed)) || $extAllowed) {
                $dir = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'chat' . DIRECTORY_SEPARATOR . $conversation_id;
                if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
                if (is_uploaded_file($file['tmp_name'])) {
                    $safeName = uniqid('att_', true) . ($ext ? ('.' . $ext) : '');
                    $dest = $dir . DIRECTORY_SEPARATOR . $safeName;
                    if (@move_uploaded_file($file['tmp_name'], $dest)) {
                        $relPath = 'uploads/chat/' . $conversation_id . '/' . $safeName;
                        $stmtA = $conn->prepare("INSERT INTO chat_attachments (message_id, file_path, original_name, mime_type, file_size) VALUES (?, ?, ?, ?, ?)");
                        $m = $mime ?: 'application/octet-stream';
                        $stmtA->bind_param("isssi", $message_id, $relPath, $file['name'], $m, $file['size']);
                        $stmtA->execute();
                        $stmtA->close();
                        $attachments_out[] = [
                            'message_id' => $message_id,
                            'file_path' => $relPath,
                            'original_name' => $file['name'],
                            'mime_type' => $m
                        ];
                    } else {
                        $attachment_error = 'Failed to save uploaded file';
                    }
                }
            }
        } else if ($file['size'] > $maxSize) {
            $attachment_error = 'File too large (max 5MB)';
        } else {
            $attachment_error = 'Invalid file';
        }
    }

    if (!empty($message)) {
        preg_match_all('/@([A-Za-z0-9._\-]+)/', $message, $matches);
        if (!empty($matches[1])) {
            foreach ($matches[1] as $tag) {
                $mentioned_id = null;
                if (ctype_digit($tag)) {
                    $id = intval($tag);
                    $stmtU = $conn->prepare("SELECT id FROM users WHERE id = ?");
                    $stmtU->bind_param("i", $id);
                    $stmtU->execute();
                    $r = $stmtU->get_result();
                    if ($r->num_rows > 0) { $mentioned_id = $id; }
                    $stmtU->close();
                } else {
                    $stmtU = $conn->prepare("SELECT id FROM users WHERE email = ?");
                    $stmtU->bind_param("s", $tag);
                    $stmtU->execute();
                    $r = $stmtU->get_result();
                    if ($r->num_rows > 0) { $mentioned_id = intval($r->fetch_assoc()['id']); }
                    $stmtU->close();
                }
                $stmtM = $conn->prepare("INSERT INTO chat_message_mentions (message_id, mentioned_user_id, raw_tag) VALUES (?, ?, ?)");
                if ($mentioned_id) { $stmtM->bind_param("iis", $message_id, $mentioned_id, $tag); }
                else { $null = null; $stmtM->bind_param("iis", $message_id, $null, $tag); }
                $stmtM->execute();
                $stmtM->close();
            }
        }
    }

    $stmt2 = $conn->prepare("UPDATE chat_conversations SET updated_at = NOW() WHERE id = ?");
    $stmt2->bind_param("i", $conversation_id);
    $stmt2->execute();
    $stmt2->close();

    $created_at = null;
    $stmt3 = $conn->prepare("SELECT created_at FROM chat_messages WHERE id = ?");
    $stmt3->bind_param("i", $message_id);
    if ($stmt3->execute()) {
        $r3 = $stmt3->get_result();
        if ($row3 = $r3->fetch_assoc()) { $created_at = $row3['created_at']; }
    }
    $stmt3->close();

    echo json_encode([
        'success' => true,
        'attachment_error' => $attachment_error,
        'message' => [
            'id' => $message_id,
            'conversation_id' => $conversation_id,
            'sender_id' => $user_id,
            'sender_name' => ($_SESSION['full_name'] ?? 'You'),
            'message' => $message,
            'created_at' => $created_at ?? date('Y-m-d H:i:s'),
            'attachments' => $attachments_out
        ]
    ]);

} catch (Exception $e) {
    error_log("Send Message Error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Server error']);
}

$conn->close();
?>
