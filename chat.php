<?php
// chat.php
require_once 'db_config.php';

session_start();
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.html');
    exit;
}

$user_name = $_SESSION['full_name'] ?? 'User';
$user_email = $_SESSION['email'] ?? '';
$session_user = $_SESSION['user_id'] ?? '';
$profile_photo = $_SESSION['profile_photo'] ?? '';

// Initialize variables with proper default values
$conversations = [];
$messages = [];
$conversation_id = null;
$selected_user_id = null;
$error = null;
$tablesExist = false;
$current_conv = null; // Add this variable
$user_id = null; // normalized numeric users.id

// Check if conversation_id is set in GET
if (isset($_GET['conversation_id']) && !empty($_GET['conversation_id'])) {
    $conversation_id = intval($_GET['conversation_id']);
}

if (isset($_GET['user_id']) && !empty($_GET['user_id'])) {
    $selected_user_id = intval($_GET['user_id']);
}

try {
    // Resolve session to numeric users.id
    $user_id = null;
    if (!empty($session_user)) {
        if (is_numeric($session_user)) {
            $sid = intval($session_user);
            $stmt = $conn->prepare("SELECT id FROM users WHERE id = ?");
            $stmt->bind_param("i", $sid);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res->num_rows > 0) { $user_id = $sid; }
            $stmt->close();
            if (!$user_id) {
                $stmt = $conn->prepare("SELECT id FROM users WHERE user_id = ?");
                $stmt->bind_param("s", $session_user);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res->num_rows > 0) { $user_id = intval($res->fetch_assoc()['id']); }
                $stmt->close();
            }
            if (!$user_id && !empty($user_email)) {
                $stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
                $stmt->bind_param("s", $user_email);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res->num_rows > 0) { $user_id = intval($res->fetch_assoc()['id']); }
                $stmt->close();
            }
        } else {
            $stmt = $conn->prepare("SELECT id FROM users WHERE user_id = ? OR email = ?");
            $stmt->bind_param("ss", $session_user, $user_email);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res->num_rows > 0) { $user_id = intval($res->fetch_assoc()['id']); }
            $stmt->close();
        }
    }

    if (empty($profile_photo)) {
        if (!empty($user_id)) {
            $stmt = $conn->prepare("SELECT profile_photo FROM users WHERE id = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("i", $user_id);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res && $row = $res->fetch_assoc()) { $profile_photo = $row['profile_photo'] ?? ''; }
                $stmt->close();
            }
        } else {
            $stmt = $conn->prepare("SELECT profile_photo FROM users WHERE user_id = ? OR email = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("ss", $session_user, $user_email);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res && $row = $res->fetch_assoc()) { $profile_photo = $row['profile_photo'] ?? ''; }
                $stmt->close();
            }
        }
        if (!empty($profile_photo)) { $_SESSION['profile_photo'] = $profile_photo; }
    }

    // Check if chat tables exist
    $table_check = $conn->query("SHOW TABLES LIKE 'chat_conversations'");
    $tablesExist = $table_check->num_rows > 0;

    if (!$tablesExist) {
        $sql1 = "CREATE TABLE IF NOT EXISTS chat_conversations (id INT AUTO_INCREMENT PRIMARY KEY, user1_id INT NOT NULL, user2_id INT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX idx_user1 (user1_id), INDEX idx_user2 (user2_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $sql2 = "CREATE TABLE IF NOT EXISTS chat_messages (id INT AUTO_INCREMENT PRIMARY KEY, conversation_id INT NOT NULL, sender_id INT NOT NULL, message TEXT, is_read TINYINT(1) DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_conv (conversation_id), INDEX idx_sender (sender_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $sql3 = "CREATE TABLE IF NOT EXISTS chat_attachments (id INT AUTO_INCREMENT PRIMARY KEY, message_id INT NOT NULL, file_path VARCHAR(500) NOT NULL, original_name VARCHAR(255) NOT NULL, mime_type VARCHAR(100) NOT NULL, file_size INT DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_msg (message_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $sql4 = "CREATE TABLE IF NOT EXISTS chat_message_mentions (id INT AUTO_INCREMENT PRIMARY KEY, message_id INT NOT NULL, mentioned_user_id INT NULL, raw_tag VARCHAR(255) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_msg (message_id), INDEX idx_mentioned (mentioned_user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        @$conn->query($sql1);
        @$conn->query($sql2);
        @$conn->query($sql3);
        @$conn->query($sql4);
        $table_check = $conn->query("SHOW TABLES LIKE 'chat_conversations'");
        $tablesExist = $table_check->num_rows > 0;
        if (!$tablesExist) { $error = "Chat tables not found. Please run the setup script."; }
    }

    if ($tablesExist) {
        // Fetch conversations only if user_id is valid
        if (!empty($user_id) && is_numeric($user_id)) {
            $stmt = $conn->prepare("
                SELECT c.id, 
                       CASE 
                           WHEN c.user1_id = ? THEN u2.id 
                           ELSE u1.id 
                       END as other_user_id,
                       CASE 
                           WHEN c.user1_id = ? THEN u2.full_name 
                           ELSE u1.full_name 
                       END as other_user_name,
                       CASE 
                           WHEN c.user1_id = ? THEN u2.email 
                           ELSE u1.email 
                       END as other_user_email,
                       CASE 
                           WHEN c.user1_id = ? THEN u2.profile_photo 
                           ELSE u1.profile_photo 
                       END as other_user_photo,
                       (SELECT COUNT(*) FROM chat_messages cm 
                        WHERE cm.conversation_id = c.id AND cm.sender_id != ? AND cm.is_read = 0) as unread_count,
                       (SELECT message FROM chat_messages cm 
                        WHERE cm.conversation_id = c.id 
                        ORDER BY cm.created_at DESC LIMIT 1) as last_message,
                       (SELECT created_at FROM chat_messages cm 
                        WHERE cm.conversation_id = c.id 
                        ORDER BY cm.created_at DESC LIMIT 1) as last_message_time
                FROM chat_conversations c
                LEFT JOIN users u1 ON c.user1_id = u1.id
                LEFT JOIN users u2 ON c.user2_id = u2.id
                WHERE c.user1_id = ? OR c.user2_id = ?
                ORDER BY c.updated_at DESC
            ");
            
            if ($stmt) {
                $stmt->bind_param("iiiiiii", $user_id, $user_id, $user_id, $user_id, $user_id, $user_id, $user_id);
                $stmt->execute();
                $result = $stmt->get_result();
                while ($row = $result->fetch_assoc()) {
                    $conversations[] = $row;
                }
                $stmt->close();
            }
        }

        // Fetch messages for selected conversation
        if ($conversation_id) {
            // Mark messages as read
            $stmt = $conn->prepare("UPDATE chat_messages SET is_read = 1 WHERE conversation_id = ? AND sender_id != ?");
            if ($stmt) {
                $stmt->bind_param("ii", $conversation_id, $user_id);
                $stmt->execute();
                $stmt->close();
            }
            
            // Fetch messages
            $stmt = $conn->prepare("
                SELECT cm.*, u.full_name as sender_name
                FROM chat_messages cm
                JOIN users u ON cm.sender_id = u.id
                WHERE cm.conversation_id = ?
                ORDER BY cm.created_at ASC
            ");
            if ($stmt) {
                $stmt->bind_param("i", $conversation_id);
                $stmt->execute();
                $result = $stmt->get_result();
                while ($row = $result->fetch_assoc()) {
                    $messages[] = $row;
                }
                $stmt->close();
            }
            $attachmentsByMessage = [];
            if (!empty($messages)) {
                $ids = array_map(function($m){ return intval($m['id']); }, $messages);
                $in = implode(',', $ids);
                if (!empty($in)) {
                    $q = $conn->query("SELECT id, message_id, file_path, original_name, mime_type, file_size FROM chat_attachments WHERE message_id IN ($in) ORDER BY id ASC");
                    if ($q) {
                        while ($att = $q->fetch_assoc()) {
                            $mid = intval($att['message_id']);
                            if (!isset($attachmentsByMessage[$mid])) { $attachmentsByMessage[$mid] = []; }
                            $attachmentsByMessage[$mid][] = $att;
                        }
                    }
                }
            }
            
            // Find current conversation for header
            foreach ($conversations as $conv) {
                if ($conv['id'] == $conversation_id) {
                    $current_conv = $conv;
                    break;
                }
            }
        }
    }

} catch (Exception $e) {
    $error = $e->getMessage();
    error_log("Chat Error: " . $e->getMessage());
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Messages - GovID Tracker</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        /* Full Screen CSS Styles */
        :root {
            --primary: #1a4f8c;
            --primary-dark: #0d3a6c;
            --primary-light: #4a90e2;
            --primary-ultralight: #e8f2ff;
            --secondary: #2ecc71;
            --secondary-dark: #27ae60;
            --accent: #e74c3c;
            --accent-light: #ff6b6b;
            --light: #f8f9fa;
            --dark: #2d3748;
            --dark-light: #4a5568;
            --gray: #718096;
            --light-gray: #e9ecef;
            --sidebar-width: 380px;
            --header-height: 70px;
            --shadow: 0 3px 15px rgba(0, 0, 0, 0.08);
            --shadow-lg: 0 8px 25px rgba(0, 0, 0, 0.12);
            --shadow-xl: 0 15px 35px rgba(0, 0, 0, 0.15);
            --transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
            --transition-smooth: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);
            --border-radius: 12px;
            --border-radius-sm: 8px;
            --border-radius-lg: 16px;
            --gradient-primary: linear-gradient(135deg, var(--primary-dark), var(--primary));
            --gradient-accent: linear-gradient(135deg, var(--accent), var(--accent-light));
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        html, body {
            height: 100%;
            width: 100%;
            overflow: hidden;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #ffffff;
            color: var(--dark);
            display: flex;
            flex-direction: column;
        }

        .header {
            background: #ffffff;
            color: var(--dark);
            padding: 0.75rem 1.5rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: var(--shadow);
            border-bottom: 1px solid #e9ecef;
            flex-shrink: 0;
            height: var(--header-height);
        }

        .header-left h1 {
            color: var(--primary);
            font-size: 1.6rem;
            font-weight: 700;
        }

        .header-right {
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .user-avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: var(--gradient-primary);
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 700;
            font-size: 1rem;
        }

        .header-right form button {
            background: var(--gradient-primary);
            color: white;
            border: none;
            padding: 0.6rem 1.2rem;
            border-radius: var(--border-radius);
            cursor: pointer;
            font-weight: 600;
            transition: var(--transition);
            display: flex;
            align-items: center;
            gap: 0.5rem;
            font-size: 0.9rem;
        }

        .new-chat-btn {
            background: white;
            color: var(--primary);
            border: 1px solid rgba(0,0,0,0.08);
            padding: 0.6rem 1rem;
            border-radius: var(--border-radius);
            cursor: pointer;
            font-weight: 600;
            transition: var(--transition);
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
        }
        .new-chat-btn:hover { background: var(--primary-ultralight); }

        .header-right form button:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-lg);
        }

        .main-content {
            flex: 1;
            display: flex;
            padding: 0;
            overflow: hidden;
        }

        .chat-container {
            display: flex;
            flex: 1;
            height: 100%;
            background: white;
            box-shadow: var(--shadow-xl);
            overflow: hidden;
            border: 1px solid rgba(255, 255, 255, 0.9);
            backdrop-filter: blur(20px);
            margin: 0;
        }

        .conversations-sidebar {
            width: var(--sidebar-width);
            border-right: 1px solid #e9ecef;
            background: #ffffff;
            display: flex;
            flex-direction: column;
            position: relative;
            overflow: hidden;
            flex-shrink: 0;
        }

        .conversations-header {
            padding: 1.5rem;
            border-bottom: 1px solid rgba(0, 0, 0, 0.06);
            background: white;
            flex-shrink: 0;
        }

        .conversations-header h2 {
            margin-bottom: 1.25rem;
            color: var(--primary);
            font-size: 1.3rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .conversations-header h2::before {
            content: '';
            width: 4px;
            height: 24px;
            background: var(--gradient-primary);
            border-radius: 2px;
        }

        .search-container {
            position: relative;
        }

        .search-container input {
            width: 100%;
            padding: 0.875rem 1rem 0.875rem 3rem;
            border: 1px solid rgba(0, 0, 0, 0.1);
            border-radius: var(--border-radius);
            font-size: 0.9rem;
            transition: var(--transition-smooth);
            background: var(--light);
        }

        .search-container input:focus {
            outline: none;
            border-color: var(--primary-light);
            box-shadow: 0 0 0 3px rgba(74, 144, 226, 0.15);
            background: white;
        }

        .search-container i {
            position: absolute;
            left: 1.25rem;
            top: 50%;
            transform: translateY(-50%);
            color: var(--gray);
        }

        .conversations-list {
            flex: 1;
            overflow-y: auto;
            padding: 0.5rem 0;
        }

        .conversation-item {
            padding: 1.25rem 1.5rem;
            border-bottom: 1px solid rgba(0, 0, 0, 0.04);
            cursor: pointer;
            transition: var(--transition-smooth);
            background: transparent;
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .conversation-item:hover {
            background: rgba(74, 144, 226, 0.03);
        }

        .conversation-item.active {
            background: linear-gradient(135deg, var(--primary-ultralight), rgba(74, 144, 226, 0.08));
            border-left: 4px solid var(--primary);
        }

        .conversation-avatar {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            background: var(--gradient-primary);
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 700;
            flex-shrink: 0;
        }

        .conversation-info {
            flex: 1;
            min-width: 0;
        }

        .conversation-name {
            font-weight: 600;
            margin-bottom: 0.375rem;
            color: var(--dark);
            font-size: 0.95rem;
        }

        .conversation-preview {
            color: var(--gray);
            font-size: 0.85rem;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .conversation-meta {
            text-align: right;
            flex-shrink: 0;
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 0.5rem;
        }

        .conversation-time {
            font-size: 0.75rem;
            color: var(--gray);
        }

        .unread-badge {
            background: var(--gradient-accent);
            color: white;
            border-radius: 12px;
            min-width: 24px;
            height: 24px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 0.7rem;
            font-weight: 700;
        }

        .chat-area {
            flex: 1;
            display: flex;
            flex-direction: column;
            background: white;
            height: 100%;
        }

        .chat-header {
            padding: 1.25rem 2rem;
            border-bottom: 1px solid rgba(0, 0, 0, 0.06);
            background: white;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-shrink: 0;
        }

        .chat-user-info {
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .chat-user-avatar {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            background: var(--gradient-primary);
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 700;
        }

        .chat-user-details h3 {
            margin-bottom: 0.25rem;
            color: var(--dark);
            font-size: 1.1rem;
            font-weight: 600;
        }

        .chat-actions {
            display: flex;
            gap: 0.5rem;
        }

        .chat-actions button {
            background: rgba(0, 0, 0, 0.03);
            border: 1px solid rgba(0, 0, 0, 0.08);
            padding: 0.75rem;
            border-radius: var(--border-radius-sm);
            cursor: pointer;
            transition: var(--transition-smooth);
            color: var(--gray);
        }

        .chat-actions button:hover {
            background: var(--primary-ultralight);
            color: var(--primary);
        }

        .messages-container {
            flex: 1;
            padding: 2rem;
            overflow-y: auto;
            background: #f8fafc;
            display: flex;
            flex-direction: column;
            gap: 1.25rem;
        }

        .message {
            max-width: 65%;
            padding: 1.25rem;
            border-radius: var(--border-radius-lg);
            position: relative;
            box-shadow: 0 6px 18px rgba(0, 0, 0, 0.08);
            transition: var(--transition-smooth);
        }

        .message.sent {
            align-self: flex-end;
            background: var(--gradient-primary);
            color: white;
            border-bottom-right-radius: 6px;
        }

        .message.received {
            align-self: flex-start;
            background: white;
            border: 1px solid rgba(0, 0, 0, 0.06);
            border-bottom-left-radius: 6px;
        }
        .message:hover { transform: translateY(-2px); }

        .message-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 0.75rem;
            font-size: 0.8rem;
        }

        .message.sent .message-header {
            color: rgba(255, 255, 255, 0.9);
        }

        .message.received .message-header {
            color: var(--gray);
        }

        .sender-name {
            font-weight: 600;
        }

        .message-time {
            opacity: 0.8;
        }

        .message-content {
            line-height: 1.5;
            font-size: 0.95rem;
        }
        .seen-indicator { text-align: right; color: var(--gray); font-size: 0.75rem; margin-top: 4px; }
        .mention { color: var(--primary); font-weight: 600; }
        .attachment-card { margin-top: 0.75rem; padding: 0.75rem; border: 1px solid rgba(0,0,0,0.08); border-radius: var(--border-radius-sm); background: #fff; display: inline-flex; align-items: center; gap: 0.5rem; }
        .attachment-card i { color: var(--gray); }
        .attachment-card a { color: var(--primary); text-decoration: none; font-weight: 600; }
        .attachment-actions { display: flex; flex-wrap: wrap; gap: 0.5rem; margin-top: 0.75rem; }
        .attach-btn { display: inline-flex; align-items: center; gap: 0.35rem; padding: 0.35rem 0.6rem; border-radius: 8px; border: 1px solid rgba(0,0,0,0.08); color: var(--dark); text-decoration: none; font-size: 0.85rem; }
        .attach-btn.view { background: rgba(0,0,0,0.03); }
        .attach-btn.download { background: var(--primary-ultralight); color: var(--primary); }
        .attachment-image { display: block; max-width: 300px; max-height: 220px; border-radius: 10px; border: 1px solid rgba(0,0,0,0.06); margin-top: 0.75rem; box-shadow: 0 2px 12px rgba(0,0,0,0.08); }
        #toast { position: fixed; right: 20px; bottom: 20px; z-index: 9999; display: none; padding: 12px 16px; border-radius: 8px; box-shadow: var(--shadow-lg); background: white; border-left: 4px solid var(--primary); color: var(--dark); }
        #toast.success { border-color: var(--secondary); }
        #toast.error { border-color: var(--accent); }

        .message-input-container {
            padding: 1.5rem 2rem;
            border-top: 1px solid rgba(0, 0, 0, 0.06);
            background: white;
            flex-shrink: 0;
        }

        .message-input-form {
            display: flex;
            gap: 1rem;
            align-items: flex-end;
        }

        .message-input-wrapper {
            flex: 1;
            position: relative;
        }

        .message-input {
            width: 100%;
            border: 1px solid rgba(0, 0, 0, 0.1);
            border-radius: var(--border-radius);
            padding: 1.125rem 1.25rem;
            resize: none;
            font-family: inherit;
            font-size: 0.95rem;
            transition: var(--transition-smooth);
            background: var(--light);
            line-height: 1.5;
        }

        .message-input:focus {
            outline: none;
            border-color: var(--primary-light);
            box-shadow: 0 0 0 3px rgba(74, 144, 226, 0.15);
            background: white;
        }

        .attachment-btn, .send-btn {
            background: white;
            border: 1px solid rgba(0, 0, 0, 0.1);
            padding: 1rem;
            border-radius: var(--border-radius);
            cursor: pointer;
            transition: var(--transition-smooth);
            color: var(--gray);
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .attachment-btn:hover {
            background: var(--primary-ultralight);
            color: var(--primary);
        }

        .send-btn {
            background: var(--gradient-primary);
            color: white;
            border: none;
        }

        .send-btn:hover {
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
        }

        .chat-empty-state {
            flex: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            padding: 3rem 2rem;
            color: var(--gray);
        }

        .chat-empty-icon {
            font-size: 5rem;
            margin-bottom: 2rem;
            opacity: 0.3;
            color: var(--primary);
        }

        .chat-empty-state h3 {
            margin-bottom: 1rem;
            color: var(--dark);
            font-weight: 700;
            font-size: 1.5rem;
        }

        .chat-empty-state p {
            color: var(--gray);
            margin-bottom: 2rem;
            font-size: 1rem;
            max-width: 400px;
            line-height: 1.6;
        }

        .start-chat-cta {
            background: var(--gradient-primary);
            color: white;
            border: none;
            padding: 0.8rem 1.4rem;
            border-radius: var(--border-radius);
            cursor: pointer;
            font-weight: 600;
        }

        .modal-overlay { position: fixed; inset: 0; background: rgba(0,0,0,0.35); display: none; align-items: center; justify-content: center; z-index: 9999; }
        .new-chat-modal { width: 560px; max-width: 95vw; background: #fff; border-radius: 12px; box-shadow: var(--shadow-xl); overflow: hidden; }
        .new-chat-modal .modal-header { padding: 1rem 1.25rem; border-bottom: 1px solid rgba(0,0,0,0.06); display: flex; align-items: center; justify-content: space-between; }
        .new-chat-modal .modal-title { font-weight: 700; color: var(--primary); }
        .new-chat-modal .modal-body { padding: 1rem 1.25rem; }
        .modal-close { background: transparent; border: none; font-size: 1.1rem; cursor: pointer; color: var(--gray); }
        .modal-search { position: relative; margin-bottom: 1rem; }
        .modal-search input { width: 100%; padding: 0.8rem 1rem 0.8rem 2.5rem; border: 1px solid rgba(0,0,0,0.1); border-radius: 10px; background: var(--light); }
        .modal-search i { position: absolute; left: 0.9rem; top: 50%; transform: translateY(-50%); color: var(--gray); }
        #modalResults { border: 1px solid #eee; border-radius: 10px; max-height: 280px; overflow-y: auto; display: none; }
        #modalResults .result-item { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: 0.75rem 1rem; border-bottom: 1px solid #f1f3f5; }
        #modalResults .result-item:last-child { border-bottom: none; }
        .result-meta { display: flex; align-items: center; gap: 0.75rem; }
        .result-avatar { width: 40px; height: 40px; border-radius: 10px; background: var(--gradient-primary); display:flex; align-items:center; justify-content:center; color:#fff; font-weight:700; }
        .result-name { font-weight: 600; }
        .start-btn { background: var(--gradient-primary); color: white; border: none; padding: 0.5rem 0.9rem; border-radius: 8px; cursor: pointer; font-weight: 600; }

        .error-message {
            background: linear-gradient(135deg, #ff6b6b, #ee5a52);
            color: white;
            padding: 1.5rem 2rem;
            border-radius: var(--border-radius);
            margin: 1rem;
            box-shadow: var(--shadow-lg);
            display: flex;
            align-items: center;
            gap: 1.25rem;
        }

        .setup-prompt {
            background: linear-gradient(135deg, #74b9ff, #0984e3);
            color: white;
            padding: 2rem;
            border-radius: var(--border-radius);
            margin: 1rem;
            box-shadow: var(--shadow-lg);
            text-align: center;
        }

        .search-result-item {
            padding: 1rem;
            cursor: pointer;
            border-bottom: 1px solid #eee;
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .search-result-item:hover {
            background: #f5f5f5;
        }

        /* Mobile Responsiveness */
        @media (max-width: 768px) {
            .main-content { padding: 0; }
            .chat-container { flex-direction: column; height: calc(100vh - var(--header-height)); }
            .conversations-sidebar { width: 100%; height: auto; }
            .conversations-sidebar.hidden { display: none; }
            .chat-area { flex: 1; display: flex; flex-direction: column; }
            .messages-container { flex: 1; padding: 1rem; }
            .message { max-width: 88%; }
            .conversations-header, .chat-header, .message-input-container { padding: 1rem 1rem; }
            .message-input-container { position: sticky; bottom: 0; background: white; border-top: 1px solid rgba(0,0,0,0.06); }
            .attachment-btn, .send-btn { padding: 0.9rem; }
            .mobile-back-btn { display: inline-flex !important; }
            .header { padding: 0.75rem 1rem; }
            .header-left h1 { font-size: 1.4rem; }
        }

        /* Scrollbar Styling */
        .conversations-list::-webkit-scrollbar,
        .messages-container::-webkit-scrollbar {
            width: 6px;
        }

        .conversations-list::-webkit-scrollbar-track,
        .messages-container::-webkit-scrollbar-track {
            background: rgba(0, 0, 0, 0.02);
        }

        .conversations-list::-webkit-scrollbar-thumb,
        .messages-container::-webkit-scrollbar-thumb {
            background: var(--primary-light);
            border-radius: 3px;
        }
    </style>
</head>
<body>
    <!-- Header -->
    <header class="header">
        <div class="header-left">
            <h1>Messages</h1>
        </div>
        <div class="header-right">
            <div class="user-avatar">
                <?php if (!empty($profile_photo)) { ?>
                    <img src="<?= htmlspecialchars($profile_photo); ?>" alt="" style="width:100%;height:100%;border-radius:12px;object-fit:cover;" />
                <?php } else { echo strtoupper(substr($user_name, 0, 1)); } ?>
            </div>
            <a href="dashboard.php" class="new-chat-btn" id="backDashboard"><i class="fas fa-home"></i> Dashboard</a>
            <button class="new-chat-btn" id="openNewChat"><i class="fas fa-plus"></i> New Chat</button>
            <form action="logout.php" method="POST">
                <button><i class="fas fa-sign-out-alt"></i> Logout</button>
            </form>
        </div>
    </header>
    <div id="toast"></div>
    <div id="newMessagesPill" class="new-pill"><i class="fas fa-arrow-down"></i> New messages</div>
    <div id="toast"></div>

    <!-- Main Content -->
    <main class="main-content">
        <?php if (isset($error) && $error): ?>
            <div class="error-message">
                <i class="fas fa-exclamation-triangle"></i>
                <div>
                    <strong>Setup Required:</strong> <?= htmlspecialchars($error) ?>
                    <br>
                    <a href="create_chat_tables.php" target="_blank" style="color: white; text-decoration: underline;">Click here to set up the chat system</a>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!$tablesExist): ?>
            <div class="setup-prompt">
                <h3>Chat System Setup Required</h3>
                <p>To use the messaging feature, you need to set up the database tables first.</p>
                <a href="create_chat_tables.php" class="setup-btn" target="_blank" style="color: white; text-decoration: none; background: rgba(255,255,255,0.2); padding: 1rem 2rem; border-radius: var(--border-radius); display: inline-flex; align-items: center; gap: 0.5rem;">
                    <i class="fas fa-database"></i>
                    Set Up Chat System
                </a>
            </div>
        <?php endif; ?>

        <?php if ($tablesExist): ?>
        <div class="chat-container">
            <!-- Conversations Sidebar -->
            <div class="conversations-sidebar" id="conversationsSidebar">
                <div class="conversations-header">
                    <h2>Conversations</h2>
                    <div class="search-container">
                        <i class="fas fa-search"></i>
                        <input type="text" id="userSearch" placeholder="Search users by name or email...">
                        <div class="search-results" id="searchResults" style="display: none; position: absolute; top: 100%; left: 0; right: 0; background: white; border: 1px solid #ddd; border-radius: var(--border-radius); z-index: 1000; max-height: 200px; overflow-y: auto;"></div>
                    </div>
                </div>
                <div class="conversations-list">
                    <?php if (empty($conversations)): ?>
                        <div class="chat-empty-state">
                            <div class="chat-empty-icon">
                                <i class="fas fa-comments"></i>
                            </div>
                            <h3>No conversations yet</h3>
                            <p>Start a conversation by searching for a user above.</p>
                            <button class="start-chat-cta" id="openNewChatEmpty"><i class="fas fa-plus"></i> Start New Chat</button>
                        </div>
                    <?php else: ?>
                        <?php foreach ($conversations as $conv): ?>
                            <div class="conversation-item <?= $conv['id'] == $conversation_id ? 'active' : '' ?>" 
                                 onclick="selectConversation(<?= $conv['id'] ?>, <?= $conv['other_user_id'] ?>)">
                                <div class="conversation-avatar">
                                    <?php if (!empty($conv['other_user_photo'])) { ?>
                                        <img src="<?= htmlspecialchars($conv['other_user_photo']); ?>" alt="" style="width:100%;height:100%;border-radius:12px;object-fit:cover;" />
                                    <?php } else { echo strtoupper(substr($conv['other_user_name'], 0, 1)); } ?>
                                </div>
                                <div class="conversation-info">
                                    <div class="conversation-name">
                                        <?= htmlspecialchars($conv['other_user_name']) ?>
                                    </div>
                                    <div class="conversation-preview">
                                        <?= htmlspecialchars($conv['last_message'] ?? 'No messages yet') ?>
                                    </div>
                                </div>
                                <div class="conversation-meta">
                                    <div class="conversation-time">
                                        <?= $conv['last_message_time'] ? date('H:i', strtotime($conv['last_message_time'])) : '' ?>
                                    </div>
                                    <?php if ($conv['unread_count'] > 0): ?>
                                        <div class="unread-badge"><?= $conv['unread_count'] ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Chat Area -->
            <div class="chat-area">
                <?php if (isset($conversation_id) && $conversation_id): ?>
                    <?php if (isset($current_conv) && $current_conv): ?>
                    <div class="chat-header">
                        <div class="chat-user-info">
                            <button class="mobile-back-btn" onclick="showConversations()" style="display: none; background: var(--gradient-primary); color: white; border: none; width: 40px; height: 40px; border-radius: var(--border-radius-sm); cursor: pointer;">
                                <i class="fas fa-arrow-left"></i>
                            </button>
                            <div class="chat-user-avatar">
                                <?php if (!empty($current_conv['other_user_photo'])) { ?>
                                    <img src="<?= htmlspecialchars($current_conv['other_user_photo']); ?>" alt="" style="width:100%;height:100%;border-radius:12px;object-fit:cover;" />
                                <?php } else { echo strtoupper(substr($current_conv['other_user_name'], 0, 1)); } ?>
                            </div>
                            <div class="chat-user-details">
                                <h3><?= htmlspecialchars($current_conv['other_user_name']) ?></h3>
                                <span class="status" style="color: var(--secondary); font-size: 0.8rem;">Online</span>
                            </div>
                        </div>
                        <div class="chat-actions">
                            <button title="Voice call">
                                <i class="fas fa-phone"></i>
                            </button>
                            <button title="Video call">
                                <i class="fas fa-video"></i>
                            </button>
                            <button title="More options">
                                <i class="fas fa-ellipsis-v"></i>
                            </button>
                        </div>
                    </div>

                    <div class="messages-container" id="messagesContainer">
                        <?php if (empty($messages)): ?>
                            <div class="chat-empty-state">
                                <div class="chat-empty-icon">
                                    <i class="fas fa-comment-dots"></i>
                                </div>
                                <h3>No messages yet</h3>
                                <p>Start the conversation with <?= htmlspecialchars($current_conv['other_user_name'] ?? 'this user') ?> by sending a message below.</p>
                            </div>
                        <?php else: ?>
                            <?php foreach ($messages as $message): ?>
                                <div class="message <?= $message['sender_id'] == $user_id ? 'sent' : 'received' ?>">
                                    <div class="message-header">
                                        <span class="sender-name"><?= htmlspecialchars($message['sender_name']) ?></span>
                                        <span class="message-time"><?= date('H:i', strtotime($message['created_at'])) ?></span>
                                    </div>
                                    <div class="message-content">
                                        <?= preg_replace('/@([A-Za-z0-9._\-]+)/','<span class=\"mention\">@$1</span>', htmlspecialchars($message['message'])) ?>
                                    </div>
                                    <?php if (!empty($attachmentsByMessage[$message['id']] ?? [])): ?>
                                        <?php foreach ($attachmentsByMessage[$message['id']] as $att): ?>
                                            <?php if (strpos($att['mime_type'], 'image/') === 0): ?>
                                                <a href="<?= htmlspecialchars($att['file_path']) ?>" target="_blank"><img class="attachment-image" src="<?= htmlspecialchars($att['file_path']) ?>" alt="attachment"></a>
                                            <?php else: ?>
                                                <div class="attachment-card">
                                                    <i class="fas fa-paperclip"></i>
                                                    <a href="<?= htmlspecialchars($att['file_path']) ?>" target="_blank"><?= htmlspecialchars($att['original_name']) ?></a>
                                                    <span style="color: var(--gray); font-size: 0.85rem;">(<?= htmlspecialchars($att['mime_type']) ?>)</span>
                                                </div>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                        <div class="attachment-actions">
                                            <?php foreach ($attachmentsByMessage[$message['id']] as $att): ?>
                                                <a class="attach-btn view" href="<?= htmlspecialchars($att['file_path']) ?>" target="_blank"><i class="fas fa-eye"></i> View</a>
                                                <a class="attach-btn download" href="<?= htmlspecialchars($att['file_path']) ?>" download="<?= htmlspecialchars($att['original_name']) ?>"><i class="fas fa-download"></i> Download</a>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <div class="message-input-container">
                        <form class="message-input-form" id="messageForm" enctype="multipart/form-data">
                            <input type="hidden" name="conversation_id" value="<?= $conversation_id ?>">
                            <div class="message-input-wrapper">
                                <textarea class="message-input" name="message" placeholder="Type your message..." rows="1" id="messageInput"></textarea>
                                <span id="messageCounter" class="counter"></span>
                            </div>
                            <input type="file" name="attachment" id="attachmentInput" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" style="display:none">
                            <button type="button" class="attachment-btn" id="attachmentBtn" title="Attach document">
                                <i class="fas fa-paperclip"></i>
                            </button>
                            <span class="attachment-name" id="attachmentName" style="color: var(--gray); font-size: 0.85rem;"></span>
                            <button type="submit" class="send-btn" id="sendBtn">
                                <i class="fas fa-paper-plane"></i>
                            </button>
                        </form>
                    </div>
                    <?php else: ?>
                        <div class="chat-empty-state">
                            <div class="chat-empty-icon">
                                <i class="fas fa-exclamation-triangle"></i>
                            </div>
                            <h3>Conversation not found</h3>
                            <p>The selected conversation could not be loaded.</p>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="chat-empty-state">
                        <div class="chat-empty-icon">
                            <i class="fas fa-comments"></i>
                        </div>
                        <h3>Select a conversation</h3>
                        <p>Choose a conversation from the sidebar or start a new one by searching for a user.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </main>

    <div class="modal-overlay" id="modalOverlay">
        <div class="new-chat-modal" role="dialog" aria-modal="true">
            <div class="modal-header">
                <div class="modal-title">Start New Chat</div>
                <button class="modal-close" id="modalClose"><i class="fas fa-times"></i></button>
            </div>
            <div class="modal-body">
                <div class="modal-search">
                    <i class="fas fa-search"></i>
                    <input type="text" id="modalSearchInput" placeholder="Search users by name or email">
                </div>
                <div id="modalResults"></div>
            </div>
        </div>
    </div>

    <script>
document.addEventListener('DOMContentLoaded', function() {
    const userSearch = document.getElementById('userSearch');
    const searchResults = document.getElementById('searchResults');
    const messageForm = document.getElementById('messageForm');
    const messageInput = document.getElementById('messageInput');
    const attachmentBtn = document.getElementById('attachmentBtn');
    const attachmentInput = document.getElementById('attachmentInput');
    const currentUserId = <?= json_encode($user_id ?? 0) ?>;
    const openNewChat = document.getElementById('openNewChat');
    const openNewChatEmpty = document.getElementById('openNewChatEmpty');
    const modalOverlay = document.getElementById('modalOverlay');
    const modalClose = document.getElementById('modalClose');
    const modalSearchInput = document.getElementById('modalSearchInput');
    const modalResults = document.getElementById('modalResults');
    const attachmentName = document.getElementById('attachmentName');
    const isMobile = window.innerWidth <= 768;

    <?php if ($tablesExist): ?>

    // User search functionality
    let searchTimeout;
    if (userSearch) {
        userSearch.addEventListener('input', function() {
            clearTimeout(searchTimeout);
            const query = this.value.trim();
            
            if (query.length < 1) {
                searchResults.style.display = 'none';
                searchResults.innerHTML = '';
                return;
            }
            
            searchTimeout = setTimeout(() => {
                searchUsers(query);
            }, 300);
        });

        // Close results when clicking outside
        document.addEventListener('click', function(e) {
            if (!e.target.closest('.search-container')) {
                searchResults.style.display = 'none';
            }
        });
    }

    // Auto-resize textarea
    if (messageInput) {
        messageInput.addEventListener('input', function() {
            this.style.height = 'auto';
            this.style.height = Math.min(this.scrollHeight, 120) + 'px';
        });
    }

    // Send message
    if (messageForm) {
        messageForm.addEventListener('submit', function(e) {
            e.preventDefault();
            sendMessage();
        });
    }

    if (attachmentBtn && attachmentInput) {
        attachmentBtn.addEventListener('click', function() { attachmentInput.click(); });
        attachmentInput.addEventListener('change', function(){
            attachmentName.textContent = attachmentInput.files && attachmentInput.files.length ? attachmentInput.files[0].name : '';
        });
    }

    function openModal() { modalOverlay.style.display = 'flex'; modalSearchInput.value=''; modalResults.style.display='none'; modalResults.innerHTML=''; modalSearchInput.focus(); }
    function closeModal() { modalOverlay.style.display = 'none'; }
    if (openNewChat) openNewChat.addEventListener('click', openModal);
    if (openNewChatEmpty) openNewChatEmpty.addEventListener('click', openModal);
    if (modalClose) modalClose.addEventListener('click', closeModal);
    modalOverlay.addEventListener('click', function(e){ if(e.target === modalOverlay) closeModal(); });

    let modalSearchTimeout;
    if (modalSearchInput) {
        modalSearchInput.addEventListener('input', function(){
            clearTimeout(modalSearchTimeout);
            const q = this.value.trim();
            if (q.length < 1) { modalResults.style.display='none'; modalResults.innerHTML=''; return; }
            modalSearchTimeout = setTimeout(() => {
                fetch('search_users.php?q=' + encodeURIComponent(q))
                    .then(r=>r.json())
                    .then(data=>{
                        modalResults.innerHTML='';
                        if (!data.success) {
                            const div = document.createElement('div');
                            div.className='result-item';
                            div.textContent = data.message || 'Search failed';
                            modalResults.appendChild(div);
                        } else if (data.users.length === 0) {
                            const div = document.createElement('div');
                            div.className='result-item';
                            div.textContent = 'No users found';
                            modalResults.appendChild(div);
                        } else {
                            data.users.forEach(u=>{
                                const item = document.createElement('div');
                                item.className='result-item';
                                const avatarHtml = (u.profile_photo && u.profile_photo.length > 0)
                                    ? `<img src="${escapeHtml(u.profile_photo)}" alt="" style="width:40px;height:40px;border-radius:10px;object-fit:cover;" />`
                                    : `${u.initials}`;
                                item.innerHTML = `
                                    <div class="result-meta">
                                        <div class="result-avatar">${avatarHtml}</div>
                                        <div>
                                            <div class="result-name">${escapeHtml(u.full_name)}</div>
                                            <div style="color: var(--gray); font-size: 0.85rem;">${escapeHtml(u.email)}</div>
                                        </div>
                                    </div>
                                    <button class="start-btn">Start</button>
                                `;
                                item.querySelector('.start-btn').addEventListener('click', function(){ startConversation(u.id); });
                                modalResults.appendChild(item);
                            });
                        }
                        modalResults.style.display='block';
                    })
                    .catch(()=>{ modalResults.innerHTML='<div class="result-item">Search unavailable</div>'; modalResults.style.display='block'; });
            }, 300);
        });
    }

    // Auto-refresh messages if in a conversation
    <?php if (isset($conversation_id) && $conversation_id): ?>
        setInterval(loadMessages, 4000);
        loadMessages();
    // Poll for message updates (including read receipts)
    let messagesPoll;
    function startMessagesPolling() {
        if (messagesPoll) clearInterval(messagesPoll);
        messagesPoll = setInterval(loadMessages, 3000);
    }
    function stopMessagesPolling() { if (messagesPoll) { clearInterval(messagesPoll); messagesPoll = null; } }

    document.addEventListener('visibilitychange', function() {
        if (document.hidden) { stopMessagesPolling(); } else { startMessagesPolling(); }
    });

    startMessagesPolling();

    <?php endif; ?>

    <?php endif; ?>
});

function searchUsers(query) {
    console.log('Searching for:', query);
    
    fetch('search_users.php?q=' + encodeURIComponent(query))
        .then(response => {
            if (!response.ok) {
                throw new Error('Search service unavailable');
            }
            return response.json();
        })
        .then(data => {
            console.log('Search response:', data);
            
            const resultsContainer = document.getElementById('searchResults');
            resultsContainer.innerHTML = '';
            
            if (!data.success) {
                // Show error message
                const item = document.createElement('div');
                item.className = 'search-result-item';
                item.textContent = data.message || 'Search failed';
                resultsContainer.appendChild(item);
            } else if (data.users.length === 0) {
                // No users found
                const item = document.createElement('div');
                item.className = 'search-result-item';
                item.textContent = 'No users found matching "' + query + '"';
                resultsContainer.appendChild(item);
            } else {
                // Display users
                data.users.forEach(user => {
                    const item = document.createElement('div');
                    item.className = 'search-result-item';
                    const avatarHtml = (user.profile_photo && user.profile_photo.length > 0)
                        ? `<img src="${escapeHtml(user.profile_photo)}" alt="" style="width:48px;height:48px;border-radius:12px;object-fit:cover;" />`
                        : `${user.initials}`;
                    item.innerHTML = `
                        <div class="conversation-avatar">${avatarHtml}</div>
                        <div class="conversation-info">
                            <div class="conversation-name">${escapeHtml(user.full_name)}</div>
                            <div class="conversation-preview">${escapeHtml(user.email)}</div>
                        </div>
                    `;
                    item.addEventListener('click', () => {
                        console.log('Starting conversation with user ID:', user.id);
                        startConversation(user.id);
                    });
                    resultsContainer.appendChild(item);
                });
            }
            
            resultsContainer.style.display = 'block';
        })
        .catch(error => {
            console.error('Search error:', error);
            const resultsContainer = document.getElementById('searchResults');
            resultsContainer.innerHTML = '<div class="search-result-item">Search temporarily unavailable</div>';
            resultsContainer.style.display = 'block';
        });
}

function startConversation(userId) {
    console.log('Attempting to start conversation with user:', userId);
    
    // Show loading state
    const searchResults = document.getElementById('searchResults');
    searchResults.innerHTML = '<div class="search-result-item">Starting conversation...</div>';
    
    fetch('start_conversation.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
        },
        body: JSON.stringify({ user_id: userId })
    })
    .then(response => {
        if (!response.ok) {
            throw new Error('Network response was not ok');
        }
        return response.json();
    })
    .then(data => {
        console.log('Start conversation response:', data);
        if (data.success) {
            // Success - redirect to the conversation
            window.location.href = `chat.php?conversation_id=${data.conversation_id}`;
        } else {
            // Show error message
            alert('Failed to start conversation: ' + data.message);
            searchResults.style.display = 'none';
            document.getElementById('userSearch').value = '';
        }
    })
    .catch(error => {
        console.error('Error starting conversation:', error);
        alert('Error starting conversation. Please try again.');
        searchResults.style.display = 'none';
    });
}

function selectConversation(conversationId, userId) {
    if (window.innerWidth <= 768) {
        document.getElementById('conversationsSidebar').classList.add('hidden');
    }
    window.location.href = `chat.php?conversation_id=${conversationId}&user_id=${userId}`;
}

function showConversations() {
    document.getElementById('conversationsSidebar').classList.remove('hidden');
}

function sendMessage() {
    const form = document.getElementById('messageForm');
    const formData = new FormData(form);
    const messageInput = document.getElementById('messageInput');
    
    // Show loading state
    const sendBtn = document.getElementById('sendBtn');
    const originalHtml = sendBtn.innerHTML;
    sendBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
    sendBtn.disabled = true;
    
    fetch('send_message.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            // Clear input and reset height
            messageInput.value = '';
            messageInput.style.height = 'auto';
            
            // Append the new message immediately
            const c = document.getElementById('messagesContainer');
            const m = data.message;
            if (c && m) {
                const header = `<div class=\"message-header\"><span class=\"sender-name\">${escapeHtml(m.sender_name)}</span><span class=\"message-time\">${new Date(m.created_at).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'})}</span></div>`;
                const msg = escapeHtml(m.message).replace(/@([A-Za-z0-9._\-]+)/g, '<span class=\"mention\">@$1</span>');
                let attachments = '';
                if (m.attachments && m.attachments.length) {
                    let actions = '';
                    m.attachments.forEach(a => {
                        if ((a.mime_type || '').startsWith('image/')) {
                            attachments += `<a href=\"${escapeHtml(a.file_path)}\" target=\"_blank\"><img class=\"attachment-image\" src=\"${escapeHtml(a.file_path)}\" alt=\"attachment\"></a>`;
                        } else {
                            attachments += `<div class=\"attachment-card\"><i class=\"fas fa-paperclip\"></i><a href=\"${escapeHtml(a.file_path)}\" target=\"_blank\">${escapeHtml(a.original_name)}</a><span style=\"color: var(--gray); font-size: 0.85rem;\">(${escapeHtml(a.mime_type)})</span></div>`;
                        }
                        actions += `<a class=\"attach-btn view\" href=\"${escapeHtml(a.file_path)}\" target=\"_blank\"><i class=\"fas fa-eye\"></i> View</a><a class=\"attach-btn download\" href=\"${escapeHtml(a.file_path)}\" download=\"${escapeHtml(a.original_name)}\"><i class=\"fas fa-download\"></i> Download</a>`;
                    });
                    attachments += `<div class=\"attachment-actions\">${actions}</div>`;
                }
                const bubble = document.createElement('div');
                bubble.className = 'message sent';
                bubble.innerHTML = `${header}<div class=\"message-content\">${msg}</div>${attachments}`;
                c.appendChild(bubble);
                scrollToBottom();
            }
            // Refresh via API shortly to sync any server-side formatting
            setTimeout(loadMessages, 500);
            // Clear attachment selection
            if (attachmentInput) { attachmentInput.value = ''; }
            if (attachmentName) { attachmentName.textContent = ''; }
            if (data.attachment_error) {
                alert('Attachment note: ' + data.attachment_error);
            }
        } else {
            alert('Failed to send message: ' + data.message);
        }
    })
    .catch(error => {
        console.error('Error sending message:', error);
        alert('Error sending message. Please try again.');
    })
    .finally(() => {
        // Reset button state
        sendBtn.innerHTML = originalHtml;
        sendBtn.disabled = false;
    });
}

function loadMessages() {
    const conversationId = document.querySelector('input[name="conversation_id"]').value;
    if (!conversationId) return;
    fetch('get_messages.php?conversation_id=' + encodeURIComponent(conversationId) + '&t=' + Date.now(), { cache: 'no-store' })
        .then(r => r.json())
        .then(data => {
            if (!data.success) return;
            const c = document.getElementById('messagesContainer');
            let html = '';
            data.messages.forEach(m => {
                const sent = m.sender_id == currentUserId;
                const header = `<div class=\"message-header\"><span class=\"sender-name\">${escapeHtml(m.sender_name)}</span><span class=\"message-time\">${new Date(m.created_at).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'})}</span></div>`;
                const msg = escapeHtml(m.message).replace(/@([A-Za-z0-9._\-]+)/g, '<span class=\"mention\">@$1</span>');
                let attachments = '';
                if (m.attachments && m.attachments.length) {
                    m.attachments.forEach(a => {
                        attachments += `<div class=\"attachment-card\"><i class=\"fas fa-paperclip\"></i><a href=\"${escapeHtml(a.file_path)}\" target=\"_blank\">${escapeHtml(a.original_name)}</a><span style=\"color: var(--gray); font-size: 0.85rem;\">(${escapeHtml(a.mime_type)})</span></div>`;
                    });
                }
                const seen = (sent && m.read_at) ? `<div class=\"seen-indicator\">Seen ${new Date(m.read_at).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'})}</div>` : '';
                html += `<div class=\"message ${sent ? 'sent' : 'received'}\">${header}<div class=\"message-content\">${msg}</div>${attachments}${seen}</div>`;
            });
            c.innerHTML = html;
            scrollToBottom();
        });
}

function scrollToBottom() {
    const container = document.getElementById('messagesContainer');
    if (container) {
        container.scrollTop = container.scrollHeight;
    }
}

function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}
    </script>
</body>
</html>
