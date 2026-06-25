<?php
require_once 'db_config.php';
session_start();

$messages = [];

function runQuery($conn, $sql, $label) {
    global $messages;
    if ($conn->query($sql) === TRUE) {
        $messages[] = "$label: OK";
        return true;
    } else {
        $messages[] = "$label: " . $conn->error;
        return false;
    }
}

// Create tables if not exist
$sqls = [
    'chat_conversations' => "
        CREATE TABLE IF NOT EXISTS chat_conversations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user1_id INT NOT NULL,
            user2_id INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_user1 (user1_id),
            INDEX idx_user2 (user2_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ",
    'chat_messages' => "
        CREATE TABLE IF NOT EXISTS chat_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            conversation_id INT NOT NULL,
            sender_id INT NOT NULL,
            message TEXT,
            is_read TINYINT(1) DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_conv (conversation_id),
            INDEX idx_sender (sender_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ",
    'chat_attachments' => "
        CREATE TABLE IF NOT EXISTS chat_attachments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            message_id INT NOT NULL,
            file_path VARCHAR(500) NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            mime_type VARCHAR(100) NOT NULL,
            file_size INT DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_msg (message_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ",
    'chat_message_mentions' => "
        CREATE TABLE IF NOT EXISTS chat_message_mentions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            message_id INT NOT NULL,
            mentioned_user_id INT NULL,
            raw_tag VARCHAR(255) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_msg (message_id),
            INDEX idx_mentioned (mentioned_user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    "
];

foreach ($sqls as $label => $sql) {
    runQuery($conn, $sql, $label);
}

// Optional: add foreign keys if users table exists
$usersExists = $conn->query("SHOW TABLES LIKE 'users'")->num_rows > 0;
if ($usersExists) {
    // Add FKs in best-effort manner (ignore errors if already exist)
    @runQuery($conn, "ALTER TABLE chat_conversations 
        ADD CONSTRAINT fk_conv_user1 FOREIGN KEY (user1_id) REFERENCES users(id) ON DELETE CASCADE", "fk_conv_user1");
    @runQuery($conn, "ALTER TABLE chat_conversations 
        ADD CONSTRAINT fk_conv_user2 FOREIGN KEY (user2_id) REFERENCES users(id) ON DELETE CASCADE", "fk_conv_user2");
    @runQuery($conn, "ALTER TABLE chat_messages 
        ADD CONSTRAINT fk_msg_conv FOREIGN KEY (conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE", "fk_msg_conv");
    @runQuery($conn, "ALTER TABLE chat_messages 
        ADD CONSTRAINT fk_msg_sender FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE", "fk_msg_sender");
    @runQuery($conn, "ALTER TABLE chat_attachments 
        ADD CONSTRAINT fk_attach_msg FOREIGN KEY (message_id) REFERENCES chat_messages(id) ON DELETE CASCADE", "fk_attach_msg");
    @runQuery($conn, "ALTER TABLE chat_message_mentions 
        ADD CONSTRAINT fk_mention_msg FOREIGN KEY (message_id) REFERENCES chat_messages(id) ON DELETE CASCADE", "fk_mention_msg");
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Chat Setup</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: Segoe UI, Tahoma, sans-serif; background: #f5f7fa; color: #343a40; }
        .container { max-width: 800px; margin: 40px auto; background: #fff; border: 1px solid #eaecef; border-radius: 12px; box-shadow: 0 10px 30px rgba(0,0,0,.08); }
        .header { padding: 20px 24px; border-bottom: 1px solid #eee; display:flex; align-items:center; gap:12px; }
        .header h1 { margin:0; font-size: 1.4rem; color: #1a4f8c; }
        .content { padding: 24px; }
        .status { display: grid; gap: 10px; }
        .item { background:#f8fafc; border:1px solid #e9ecef; border-radius:8px; padding:12px 14px; }
        .ok { color:#2ecc71; }
        .err { color:#e74c3c; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <i class="fas fa-database" style="color:#1a4f8c"></i>
            <h1>Chat Tables Setup</h1>
        </div>
        <div class="content">
            <div class="status">
                <?php foreach ($messages as $m): ?>
                    <div class="item"><?= htmlspecialchars($m) ?></div>
                <?php endforeach; ?>
            </div>
            <p style="margin-top:16px">You can now return to <a href="chat.php">Messages</a>.</p>
        </div>
    </div>
</body>
</html>