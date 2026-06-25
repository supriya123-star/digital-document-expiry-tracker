<?php
// start_conversation.php
require_once 'db_config.php';
session_start();

header('Content-Type: application/json');

// Validate session and user
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit;
}

$session_user = $_SESSION['user_id'] ?? '';
$user_email = $_SESSION['email'] ?? '';

// Critical: Validate that user exists and user_id is valid
if (empty($session_user) || $session_user === '') {
    echo json_encode(['success' => false, 'message' => 'Your user account not found - invalid session']);
    exit;
}

// Get the input data
$input = json_decode(file_get_contents('php://input'), true);
$other_user_id = $input['user_id'] ?? null;

if (!$other_user_id) {
    echo json_encode(['success' => false, 'message' => 'No user selected']);
    exit;
}

try {
    // Resolve session to numeric users.id
    $current_user_id = null;
    // Inspect available columns to build robust lookups
    $user_columns = [];
    $desc = $conn->query("DESCRIBE users");
    if ($desc) { while ($row = $desc->fetch_assoc()) { $user_columns[] = $row['Field']; } }
    if (is_numeric($session_user)) {
        $sid = intval($session_user);
        if (in_array('id', $user_columns)) {
            $stmt = $conn->prepare("SELECT id, full_name, email FROM users WHERE id = ?");
            $stmt->bind_param("i", $sid);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows > 0) {
                $row = $result->fetch_assoc();
                $current_user_id = intval($row['id']);
                $current_user = $row;
            }
            $stmt->close();
        }
        if (!$current_user_id) {
            if (in_array('user_id', $user_columns)) {
                $stmt = $conn->prepare("SELECT id, full_name, email FROM users WHERE user_id = ?");
                $stmt->bind_param("s", $session_user);
                $stmt->execute();
                $result = $stmt->get_result();
                if ($result->num_rows > 0) { $current_user = $result->fetch_assoc(); $current_user_id = intval($current_user['id']); }
                $stmt->close();
            }
        }
        if (!$current_user_id && in_array('email', $user_columns) && !empty($user_email)) {
            $stmt = $conn->prepare("SELECT id, full_name, email FROM users WHERE email = ?");
            $stmt->bind_param("s", $user_email);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows > 0) { $current_user = $result->fetch_assoc(); $current_user_id = intval($current_user['id']); }
            $stmt->close();
        }
    } else {
        if (in_array('user_id', $user_columns)) {
            $stmt = $conn->prepare("SELECT id, full_name, email FROM users WHERE user_id = ?");
            $stmt->bind_param("s", $session_user);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows > 0) { $current_user = $result->fetch_assoc(); $current_user_id = intval($current_user['id']); }
            $stmt->close();
        }
        if (!$current_user_id && in_array('email', $user_columns) && !empty($user_email)) {
            $stmt = $conn->prepare("SELECT id, full_name, email FROM users WHERE email = ?");
            $stmt->bind_param("s", $user_email);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows > 0) { $current_user = $result->fetch_assoc(); $current_user_id = intval($current_user['id']); }
            $stmt->close();
        }
    }

    if (!$current_user_id) {
        echo json_encode(['success' => false, 'message' => 'Your user account not found in database']);
        exit;
    }

    // Verify the other user exists
    $stmt = $conn->prepare("SELECT id, full_name, email FROM users WHERE id = ?");
    $stmt->bind_param("i", $other_user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 0) {
        echo json_encode(['success' => false, 'message' => 'Selected user not found']);
        exit;
    }
    
    $other_user = $result->fetch_assoc();
    $stmt->close();

    // Check if conversation already exists
    $stmt = $conn->prepare("
        SELECT id FROM chat_conversations 
        WHERE (user1_id = ? AND user2_id = ?) OR (user1_id = ? AND user2_id = ?)
    ");
    $stmt->bind_param("iiii", $current_user_id, $other_user_id, $other_user_id, $current_user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows > 0) {
        $conversation = $result->fetch_assoc();
        $stmt->close();
        echo json_encode(['success' => true, 'conversation_id' => $conversation['id']]);
        exit;
    }
    $stmt->close();

    // Create new conversation
    $stmt = $conn->prepare("INSERT INTO chat_conversations (user1_id, user2_id, created_at, updated_at) VALUES (?, ?, NOW(), NOW())");
    $stmt->bind_param("ii", $current_user_id, $other_user_id);
    
    if ($stmt->execute()) {
        $conversation_id = $conn->insert_id;
        $stmt->close();
        
        echo json_encode(['success' => true, 'conversation_id' => $conversation_id]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Failed to create conversation: ' . $conn->error]);
    }

} catch (Exception $e) {
    error_log("Start Conversation Error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
}

$conn->close();
?>
