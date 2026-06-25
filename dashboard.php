<?php
// dashboard.php
require_once 'db_config.php';

// Check if user is logged in
session_start();
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.html');
    exit;
}

$user_name = $_SESSION['full_name'] ?? 'User';
$user_email = $_SESSION['email'] ?? '';
$user_id = $_SESSION['user_id'] ?? '';
$profile_photo = $_SESSION['profile_photo'] ?? '';
$unread_messages_count = 0;
$total_messages_count = 0;

// Normalize session user to numeric users.id for chat queries
try {
    $numeric_user_id = null;
    if (!empty($user_id)) {
        if (is_numeric($user_id)) {
            $sid = intval($user_id);
            if ($stmt = $conn->prepare("SELECT id FROM users WHERE id = ?")) {
                $stmt->bind_param("i", $sid);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res && $res->num_rows > 0) { $numeric_user_id = $sid; }
                $stmt->close();
            }
            if (!$profile_photo) {
                if ($stmt = $conn->prepare("SELECT profile_photo FROM users WHERE id = ? OR user_id = ? OR email = ? LIMIT 1")) {
                    $stmt->bind_param("iss", $sid, $user_id, $user_email);
                    $stmt->execute();
                    $res = $stmt->get_result();
                    if ($res && $row = $res->fetch_assoc()) { $profile_photo = $row['profile_photo'] ?? ''; }
                    $stmt->close();
                }
            }
            if (!$numeric_user_id && ($stmt = $conn->prepare("SELECT id FROM users WHERE user_id = ?"))) {
                $stmt->bind_param("s", $user_id);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res && $res->num_rows > 0) { $numeric_user_id = intval($res->fetch_assoc()['id']); }
                $stmt->close();
            }
            if (!$profile_photo) {
                if ($stmt = $conn->prepare("SELECT profile_photo FROM users WHERE user_id = ? OR email = ? LIMIT 1")) {
                    $stmt->bind_param("ss", $user_id, $user_email);
                    $stmt->execute();
                    $res = $stmt->get_result();
                    if ($res && $row = $res->fetch_assoc()) { $profile_photo = $row['profile_photo'] ?? ''; }
                    $stmt->close();
                }
            }
        } else {
            if ($stmt = $conn->prepare("SELECT id FROM users WHERE user_id = ? OR email = ?")) {
                $stmt->bind_param("ss", $user_id, $user_email);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res && $res->num_rows > 0) { $numeric_user_id = intval($res->fetch_assoc()['id']); }
                $stmt->close();
            }
        }
    }

    // Fetch chat counts if tables exist and user resolved
    if ($numeric_user_id) {
        $tables_ok = $conn->query("SHOW TABLES LIKE 'chat_conversations'");
        if ($tables_ok && $tables_ok->num_rows > 0) {
            // Unread count
            if ($stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM chat_messages cm JOIN chat_conversations c ON cm.conversation_id = c.id WHERE (c.user1_id = ? OR c.user2_id = ?) AND cm.sender_id != ? AND cm.is_read = 0")) {
                $stmt->bind_param("iii", $numeric_user_id, $numeric_user_id, $numeric_user_id);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res) { $unread_messages_count = intval(($res->fetch_assoc()['cnt'] ?? 0)); }
                $stmt->close();
            }
            // Total messages in conversations
            if ($stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM chat_messages cm JOIN chat_conversations c ON cm.conversation_id = c.id WHERE c.user1_id = ? OR c.user2_id = ?")) {
                $stmt->bind_param("ii", $numeric_user_id, $numeric_user_id);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res) { $total_messages_count = intval(($res->fetch_assoc()['cnt'] ?? 0)); }
                $stmt->close();
            }
        }
    }
    // Fallback: fetch profile_photo using any identifier if not set
    if (empty($profile_photo)) {
        $idParam = $numeric_user_id ? $numeric_user_id : 0;
        if ($stmt = $conn->prepare("SELECT profile_photo FROM users WHERE id = ? OR user_id = ? OR email = ? LIMIT 1")) {
            $stmt->bind_param("iss", $idParam, $user_id, $user_email);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res && $row = $res->fetch_assoc()) { $profile_photo = $row['profile_photo'] ?? ''; }
            $stmt->close();
        }
    }
} catch (Exception $e) {
    // Leave counts at 0 on failure
}

// Rehydrate session profile photo if fetched from DB
if (!empty($profile_photo)) {
    $_SESSION['profile_photo'] = $profile_photo;
}

// ------------------------------
// ✅ Fetch document counts
// ------------------------------
$document_counts = [
    'aadhaar' => 0,
    'pan' => 0,
    'passport' => 0,
    'driving' => 0,
    'voter' => 0,
    'health' => 0,
    'education' => 0,
    'property' => 0,
    'other' => 0
];

// ✅ Fetch uploaded documents from all document tables
$uploaded_documents = [];

try {
    $tables = [
        'aadhaar' => [
            'table' => 'aadhaar',
            'label' => 'Aadhaar Card',
            'num_col' => 'aadhaar_number',
            'file_col' => 'file_path'
        ],
        'pan' => [
            'table' => 'pan_cards',
            'label' => 'PAN Card',
            'num_col' => 'pan_number',
            'file_col' => 'document_path'
        ],
        'passport' => [
            'table' => 'passport',
            'label' => 'Passport',
            'num_col' => 'passport_number',
            'file_col' => 'file_path'
        ],
        'driving' => [
            'table' => 'driving_license',
            'label' => 'Driving License',
            'num_col' => 'license_number',
            'file_col' => 'file_path'
        ],
        'voter' => [
            'table' => 'voter_id',
            'label' => 'Voter ID',
            'num_col' => 'voter_id_number',
            'file_col' => 'file_path'
        ]
    ];

    foreach ($tables as $key => $conf) {
        $tableName = $conf['table'];
        $label = $conf['label'];
        $numCol = $conf['num_col'];
        $fileCol = $conf['file_col'];

        if ($conn->query("SHOW TABLES LIKE '$tableName'")->num_rows > 0) {
            $query = "SELECT '$label' AS doc_type, $numCol AS number, full_name, $fileCol AS file_path, created_at, status FROM $tableName WHERE user_id = ?";
            $stmt = $conn->prepare($query);
            $stmt->bind_param("s", $user_id);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $uploaded_documents[] = $row;
                $document_counts[$key]++;
            }
            $stmt->close();
        }
    }
} catch (Exception $e) {
    error_log("Error fetching documents: " . $e->getMessage());
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Dashboard - GovID Tracker</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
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
    --sidebar-width: 280px;
    --sidebar-collapsed: 70px;
    --header-height: 65px;
    --shadow: 0 3px 15px rgba(0, 0, 0, 0.08);
    --shadow-lg: 0 8px 25px rgba(0, 0, 0, 0.12);
    --shadow-xl: 0 15px 35px rgba(0, 0, 0, 0.15);
    --transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
    --transition-smooth: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);
    --transition-fast: all 0.15s ease;
    --border-radius: 12px;
    --border-radius-sm: 8px;
    --border-radius-lg: 16px;
    --gradient-primary: linear-gradient(135deg, var(--primary-dark), var(--primary));
    --gradient-sidebar: linear-gradient(165deg, var(--primary-dark) 0%, var(--primary) 45%, var(--primary-light) 100%);
    --gradient-accent: linear-gradient(135deg, var(--accent), var(--accent-light));
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: 'Inter', 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
}

body {
    background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 100%);
    color: var(--dark);
    line-height: 1.6;
    overflow-x: hidden;
    transition: var(--transition);
    min-height: 100vh;
    font-weight: 400;
    font-size: 14px;
}
/* Professional Dashboard Enhancements */
.section-title { font-size: 1.1rem; font-weight: 700; color: var(--dark); letter-spacing: 0.3px; }
.stats-section { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 20px; padding: 0 35px; }
.stat-card { position: relative; overflow: hidden; }
.stat-card .stat-icon { width: 56px; height: 56px; border-radius: 14px; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 22px; }
.stat-card:hover { transform: translateY(-6px); }
.table-container { margin: 30px 35px; background: #fff; border: 1px solid rgba(0,0,0,0.06); border-radius: 16px; box-shadow: 0 4px 20px rgba(0,0,0,0.08); padding: 20px; }
.table-container h3 { margin-bottom: 12px; }
.table-container table { width: 100%; border-collapse: collapse; }
.table-container thead th { text-align: left; padding: 12px; font-weight: 600; color: var(--dark); background: #f8fafc; border-bottom: 1px solid #e9ecef; }
.table-container tbody td { padding: 12px; border-bottom: 1px solid #f1f5f9; color: var(--dark); }
.quick-actions { display: flex; flex-wrap: wrap; gap: 12px; padding: 0 35px; margin-top: 20px; }
.qa-btn { display: inline-flex; align-items: center; gap: 10px; padding: 12px 16px; border-radius: 12px; border: 1px solid var(--light-gray); background: #fff; color: var(--dark); text-decoration: none; font-weight: 600; box-shadow: 0 2px 12px rgba(0,0,0,0.06); transition: var(--transition); }
.qa-btn i { color: var(--primary); }
.qa-btn:hover { transform: translateY(-2px); box-shadow: 0 6px 18px rgba(0,0,0,0.1); }
@media (max-width: 768px) { .stats-section { padding: 0 20px; } .table-container { margin: 20px; padding: 16px; } .quick-actions { padding: 0 20px; } }

/* Enhanced Scrollbar */
::-webkit-scrollbar {
    width: 4px;
}

::-webkit-scrollbar-track {
    background: rgba(0, 0, 0, 0.03);
    border-radius: 6px;
}

::-webkit-scrollbar-thumb {
    background: linear-gradient(135deg, var(--primary-light), var(--primary));
    border-radius: 6px;
}

::-webkit-scrollbar-thumb:hover {
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
}

/* ===== COMPACT PROFESSIONAL SIDEBAR ===== */
.sidebar {
    position: fixed;
    top: 0;
    left: 0;
    width: var(--sidebar-width);
    height: 100vh;
    background: #ffffff;
    color: var(--dark);
    padding: 1.25rem 0;
    z-index: 1001;
    transition: var(--transition-smooth);
    overflow: hidden;
    box-shadow: var(--shadow-xl);

    flex-direction: column;
    border-right: 1px solid #e9ecef;
}

.sidebar::before { display: none; }

/* Collapsed State */
.sidebar.collapsed {
    width: var(--sidebar-collapsed);
}

.sidebar.collapsed .logo-text,
.sidebar.collapsed .nav-text,
.sidebar.collapsed .nav-count,
.sidebar.collapsed .user-details,
.sidebar.collapsed .section-label {
    opacity: 0;
    visibility: hidden;
    width: 0;
    transform: translateX(-10px);
    margin: 0;
}

.sidebar.collapsed .logo {
    justify-content: center;
    padding: 0 0.5rem;
}

.sidebar.collapsed .nav-links a {
    justify-content: center;
    padding: 0.75rem 0.5rem;
    margin: 0.2rem 0.5rem;
}

.sidebar.collapsed .nav-links a:hover .nav-tooltip {
    display: flex;
    animation: tooltipSlideIn 0.25s cubic-bezier(0.4, 0, 0.2, 1);
}

@keyframes tooltipSlideIn {
    from { 
        opacity: 0; 
        transform: translateX(-8px) translateY(-50%); 
    }
    to { 
        opacity: 1; 
        transform: translateX(0) translateY(-50%); 
    }
}

/* Sidebar Header */
.sidebar-header {
    padding: 0 1.5rem 1.25rem;
    border-bottom: 1px solid #e9ecef;
    margin-bottom: 1rem;
    position: relative;
}

.sidebar-header::after {
    content: '';
    position: absolute;
    bottom: 0;
    left: 1.5rem;
    right: 1.5rem;
    height: 1px;
    background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.4), transparent);
}

.logo {
    display: flex;
    align-items: center;
    gap: 0.8rem;
    transition: var(--transition-smooth);
    position: relative;
}

.logo-icon {
    width: 38px;
    height: 38px;
    background: rgba(255, 255, 255, 0.12);
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    flex-shrink: 0;
    backdrop-filter: blur(12px);
    border: 1px solid rgba(255, 255, 255, 0.2);
    box-shadow: 
        0 4px 12px rgba(0, 0, 0, 0.15),
        inset 0 1px 0 rgba(255, 255, 255, 0.2);
    transition: var(--transition);
    font-size: 1rem;
}

.logo:hover .logo-icon {
    transform: scale(1.05) rotate(3deg);
    background: rgba(255, 255, 255, 0.16);
}

.logo-text {
    font-size: 1.2rem;
    font-weight: 700;
    transition: var(--transition-smooth);
    color: var(--dark);
    letter-spacing: -0.3px;
}

.toggle-sidebar {
    background: rgba(255, 255, 255, 0.12);
    border: 1px solid rgba(255, 255, 255, 0.2);
    color: white;
    width: 28px;
    height: 28px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: var(--transition);
    margin-left: auto;
    backdrop-filter: blur(12px);
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
    font-size: 0.8rem;
}

.toggle-sidebar:hover {
    background: rgba(255, 255, 255, 0.2);
    transform: rotate(180deg) scale(1.05);
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
}

/* Navigation Sections */
.nav-section {
    margin-bottom: 1.5rem;
}

.section-label {
    font-size: 0.7rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.8px;
    color: var(--gray);
    margin: 0 1.5rem 0.75rem;
    transition: var(--transition);
}

.nav-links {
    list-style: none;
    padding: 0 0.75rem;
    flex-grow: 1;
}

.nav-links li {
    margin-bottom: 0.3rem;
    position: relative;
}

.nav-links a {
    color: var(--dark);
    text-decoration: none;
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 0.8rem 1rem;
    border-radius: 14px;
    background: #ffffff;
    transition: var(--transition-smooth);
    position: relative;
    overflow: hidden;
    border: 1px solid var(--light-gray);
    margin: 0.35rem 0.5rem;
    font-size: 0.9rem;
    box-shadow: 0 2px 12px rgba(0,0,0,0.06);
}

.nav-links a::before {
    content: '';
    position: absolute;
    top: 0;
    left: -100%;
    width: 100%;
    height: 100%;
    background: linear-gradient(90deg, transparent, rgba(99,102,241,0.08), transparent);
    transition: var(--transition);
}

.nav-links a:hover::before {
    left: 100%;
}

.nav-links a:hover {
    transform: translateY(-2px);
    border-color: var(--primary-light);
    box-shadow: 0 6px 18px rgba(0,0,0,0.1);
}

.nav-links a.active {
    border-color: var(--primary-light);
}

.nav-links a.active::after {
    content: '';
    position: absolute;
    right: 0;
    top: 50%;
    transform: translateY(-50%);
    width: 3px;
    height: 50%;
    background: linear-gradient(135deg, #ffffff, var(--primary-light));
    border-radius: 2px;
    box-shadow: 0 0 8px rgba(255, 255, 255, 0.4);
}

.nav-icon {
    width: 32px;
    height: 32px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-right: 10px;
    background: rgba(99,102,241,0.12);
    color: var(--primary-dark);
}

.nav-links a:hover .nav-icon {
    transform: scale(1.1);
}

.nav-text {
    flex-grow: 1;
    margin-left: 0.75rem;
    transition: var(--transition-smooth);
    font-weight: 600;
    font-size: 0.9rem;
}

.nav-count {
    background: rgba(99,102,241,0.12);
    color: var(--primary-dark);
    border-radius: 999px;
    padding: 4px 10px;
    font-size: 0.8rem;
    min-width: 24px;
    text-align: center;
    transition: var(--transition);
    font-weight: 700;
}

.nav-tooltip {
    position: absolute;
    left: calc(100% + 8px);
    top: 50%;
    transform: translateY(-50%);
    background: var(--dark);
    color: white;
    padding: 0.5rem 0.8rem;
    border-radius: var(--border-radius-sm);
    font-size: 0.75rem;
    white-space: nowrap;
    z-index: 1002;
    display: none;
    box-shadow: var(--shadow-lg);
    font-weight: 500;
    backdrop-filter: blur(12px);
    border: 1px solid rgba(255, 255, 255, 0.1);
    align-items: center;
    gap: 0.4rem;
}

.nav-tooltip::before {
    content: '';
    position: absolute;
    right: 100%;
    top: 50%;
    transform: translateY(-50%);
    border: 6px solid transparent;
    border-right-color: var(--dark);
}

.nav-tooltip .nav-count {
    background: rgba(255, 255, 255, 0.22);
    font-size: 0.65rem;
}

/* Sidebar Footer */
.sidebar-footer {
    padding: 1rem 1.5rem 0;
    border-top: 1px solid #e9ecef;
    margin-top: auto;
    position: relative;
}

.sidebar-footer::before {
    content: '';
    position: absolute;
    top: 0;
    left: 1.5rem;
    right: 1.5rem;
    height: 1px;
    background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.4), transparent);
}

.user-info {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    padding: 0.75rem;
    transition: var(--transition);
    border-radius: var(--border-radius-sm);
    background: rgba(255, 255, 255, 0.05);
    border: 1px solid transparent;
    cursor: pointer;
}

.user-info:hover {
    background: rgba(255, 255, 255, 0.1);
    border-color: rgba(255, 255, 255, 0.18);
    transform: translateY(-1px);
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.12);
}

.user-avatar-small {
    background: linear-gradient(135deg, var(--primary-light), var(--secondary));
    width: 32px;
    height: 32px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    font-weight: 600;
    flex-shrink: 0;
    box-shadow: 
        0 3px 8px rgba(0, 0, 0, 0.15),
        inset 0 1px 0 rgba(255, 255, 255, 0.25);
    transition: var(--transition);
    font-size: 0.9rem;
}

.user-info:hover .user-avatar-small {
    transform: scale(1.08);
    box-shadow: 
        0 4px 12px rgba(0, 0, 0, 0.2),
        inset 0 1px 0 rgba(255, 255, 255, 0.3);
}

.user-details {
    transition: var(--transition-smooth);
    overflow: hidden;
    flex: 1;
}

.user-name {
    font-weight: 600;
    font-size: 0.85rem;
    white-space: nowrap;
    margin-bottom: 0.15rem;
}

.user-email {
    font-size: 0.7rem;
    opacity: 0.8;
    white-space: nowrap;
    font-weight: 400;
}

/* Compact Header */
.header {
    position: fixed;
    top: 0;
    left: var(--sidebar-width);
    right: 0;
    height: var(--header-height);
    background: rgba(255, 255, 255, 0.95);
    box-shadow: var(--shadow);
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 2rem;
    z-index: 1000;
    transition: var(--transition-smooth);
    backdrop-filter: blur(15px);
    border-bottom: 1px solid rgba(255, 255, 255, 0.9);
}
.header.sidebar-collapsed {
    left: var(--sidebar-collapsed);
}

.header-left h1 {
    font-size: 1.4rem;
    font-weight: 700;
    color: var(--primary);
    background: linear-gradient(135deg, var(--primary), var(--primary-light));
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
    background-clip: text;
    letter-spacing: -0.3px;
}

.header-right {
    display: flex;
    align-items: center;
    gap: 1.2rem;
}

.user-avatar {
    background: linear-gradient(135deg, var(--primary), var(--primary-light));
    width: 38px;
    height: 38px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    font-weight: 600;
    box-shadow: var(--shadow);
    transition: var(--transition);
    border: 2px solid white;
    font-size: 0.9rem;
}

.user-avatar:hover {
    transform: scale(1.08);
    box-shadow: var(--shadow-lg);
}

.header-right form button {
    background: var(--gradient-accent);
    color: white;
    border: none;
    padding: 0.5rem 1rem;
    border-radius: var(--border-radius-sm);
    cursor: pointer;
    transition: var(--transition);
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 6px;
    box-shadow: 0 3px 12px rgba(231, 76, 60, 0.25);
    font-size: 0.8rem;
}

.header-right form button:hover {
    background: linear-gradient(135deg, var(--accent-light), var(--accent));
    transform: translateY(-2px);
    box-shadow: 0 6px 16px rgba(231, 76, 60, 0.35);
}

/* Compact Main Content */
.main-content {
    margin-left: var(--sidebar-width);
    margin-top: var(--header-height);
    padding: 2rem;
    min-height: calc(100vh - var(--header-height));
    transition: var(--transition-smooth);
    animation: contentSlideIn 0.6s cubic-bezier(0.4, 0, 0.2, 1);
}

@keyframes contentSlideIn {
    from { 
        opacity: 0; 
        transform: translateY(20px) translateX(15px); 
    }
    to { 
        opacity: 1; 
        transform: translateY(0) translateX(0); 
    }
}

.main-content.sidebar-collapsed {
    margin-left: var(--sidebar-collapsed);
}

/* Compact Welcome Section */
.welcome-section {
    background: white;
    border-radius: var(--border-radius);
    padding: 2rem;
    box-shadow: var(--shadow);
    margin-bottom: 2rem;
    position: relative;
    overflow: hidden;
    border: 1px solid rgba(255, 255, 255, 0.9);
    backdrop-filter: blur(12px);
}

.welcome-section::before {
    content: "";
    position: absolute;
    top: 0;
    right: 0;
    width: 180px;
    height: 180px;
    background: linear-gradient(135deg, var(--primary-light), transparent);
    border-radius: 0 0 0 100%;
    z-index: 0;
    opacity: 0.7;
}

.welcome-section h2 {
    font-size: 1.8rem;
    margin-bottom: 0.6rem;
    position: relative;
    z-index: 1;
    font-weight: 700;
    background: linear-gradient(135deg, var(--dark), var(--primary));
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
    background-clip: text;
    line-height: 1.2;
}

.welcome-section p {
    color: var(--gray);
    position: relative;
    z-index: 1;
    font-size: 0.95rem;
    max-width: 500px;
    font-weight: 400;
}

/* Compact Stats Cards */
.stats-section {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 1.5rem;
    margin-bottom: 2rem;
}

.stat-card {
    background: white;
    border-radius: var(--border-radius);
    padding: 1.75rem;
    box-shadow: var(--shadow);
    display: flex;
    align-items: center;
    gap: 1.25rem;
    transition: var(--transition-smooth);
    border: 1px solid rgba(255, 255, 255, 0.9);
    backdrop-filter: blur(12px);
    position: relative;
    overflow: hidden;
}

.stat-card::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 3px;
    background: linear-gradient(90deg, var(--primary), var(--secondary));
}

.stat-card:hover {
    transform: translateY(-6px) scale(1.02);
    box-shadow: var(--shadow-xl);
}

.stat-icon {
    width: 50px;
    height: 50px;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.4rem;
    color: white;
    box-shadow: 0 6px 18px rgba(0, 0, 0, 0.15);
    transition: var(--transition-smooth);
    flex-shrink: 0;
}

.stat-card:hover .stat-icon {
    transform: scale(1.1) rotate(5deg);
}

.stat-icon.aadhaar {
    background: linear-gradient(135deg, #3498db, #2980b9);
}

.stat-icon.pan {
    background: linear-gradient(135deg, #2ecc71, #27ae60);
}

.stat-icon.passport {
    background: linear-gradient(135deg, #e74c3c, #c0392b);
}

.stat-icon.driving {
    background: linear-gradient(135deg, #9b59b6, #8e44ad);
}

.stat-content h3 {
    font-size: 2rem;
    font-weight: 800;
    margin-bottom: 0.2rem;
    background: linear-gradient(135deg, var(--primary), var(--dark));
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
    background-clip: text;
    line-height: 1;
}

.stat-content p {
    color: var(--gray);
    font-size: 0.9rem;
    font-weight: 500;
}

/* Compact Table Container */
.table-container {
    background: white;
    padding: 2rem;
    border-radius: var(--border-radius);
    box-shadow: var(--shadow);
    margin-bottom: 2rem;
    border: 1px solid rgba(255, 255, 255, 0.9);
    backdrop-filter: blur(12px);
}

.table-container h3 {
    margin-bottom: 1.5rem;
    font-size: 1.3rem;
    color: var(--primary);
    font-weight: 700;
    display: flex;
    align-items: center;
    gap: 0.75rem;
}

.table-container h3::before {
    content: '';
    width: 4px;
    height: 22px;
    background: linear-gradient(135deg, var(--primary), var(--primary-light));
    border-radius: 2px;
}

table {
    width: 100%;
    border-collapse: collapse;
    margin-top: 1rem;
    border-radius: var(--border-radius-sm);
    overflow: hidden;
    box-shadow: 0 4px 15px rgba(0, 0, 0, 0.06);
}

th, td {
    padding: 1rem 1.25rem;
    text-align: left;
    border-bottom: 1px solid #f5f5f5;
    font-size: 0.85rem;
}

th {
    background: linear-gradient(135deg, var(--primary), var(--primary-light));
    color: white;
    font-weight: 600;
    position: sticky;
    top: 0;
    font-size: 0.8rem;
    text-transform: uppercase;
    letter-spacing: 0.6px;
    border: none;
}

tr {
    transition: var(--transition-fast);
}

tr:hover {
    background-color: var(--primary-ultralight);
    transform: translateX(4px);
}

td a {
    color: var(--primary-dark);
    text-decoration: none;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    transition: var(--transition-fast);
    padding: 0.4rem 0.75rem;
    border-radius: 6px;
    background: rgba(26, 79, 140, 0.1);
    border: 1px solid rgba(26, 79, 140, 0.15);
    font-size: 0.8rem;
}

td a:hover {
    color: var(--primary-light);
    background: rgba(26, 79, 140, 0.2);
    text-decoration: none;
    transform: translateY(-2px);
    box-shadow: 0 2px 8px rgba(26, 79, 140, 0.15);
}

.status {
    padding: 0.4rem 0.8rem;
    border-radius: 16px;
    font-size: 0.75rem;
    text-transform: capitalize;
    font-weight: 600;
    display: inline-block;
    letter-spacing: 0.3px;
    box-shadow: 0 1px 4px rgba(0, 0, 0, 0.1);
}

.status.verified {
    background: linear-gradient(135deg, #e8f5e8, #d4edda);
    color: #155724;
    border: 1px solid #c3e6cb;
}

.status.pending {
    background: linear-gradient(135deg, #fff3cd, #ffeaa7);
    color: #856404;
    border: 1px solid #ffeaa7;
}

.status.rejected {
    background: linear-gradient(135deg, #f8d7da, #f5c6cb);
    color: #721c24;
    border: 1px solid #f5c6cb;
}

/* Compact Empty State */
.empty-state {
    text-align: center;
    background: white;
    border-radius: var(--border-radius);
    padding: 3rem 2.5rem;
    box-shadow: var(--shadow);
    margin-top: 1.5rem;
    border: 1px solid rgba(255, 255, 255, 0.9);
    backdrop-filter: blur(12px);
    position: relative;
    overflow: hidden;
}

.empty-state::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 3px;
    background: linear-gradient(90deg, var(--primary), var(--secondary));
}

.empty-icon {
    font-size: 4rem;
    color: var(--light-gray);
    margin-bottom: 1.5rem;
    opacity: 0.6;
}

.empty-state h3 {
    margin-bottom: 0.75rem;
    color: var(--dark);
    font-weight: 700;
    font-size: 1.5rem;
}

.empty-state p {
    color: var(--gray);
    margin-bottom: 2rem;
    font-size: 0.95rem;
    max-width: 400px;
    margin-left: auto;
    margin-right: auto;
    line-height: 1.5;
}

.quick-actions {
    margin-top: 1.5rem;
    display: flex;
    justify-content: center;
    gap: 1rem;
    flex-wrap: wrap;
}

.quick-actions button {
    padding: 0.8rem 1.5rem;
    border: none;
    border-radius: var(--border-radius-sm);
    font-weight: 600;
    cursor: pointer;
    transition: var(--transition-smooth);
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 0.9rem;
    box-shadow: var(--shadow);
}

.quick-actions .primary {
    background: linear-gradient(135deg, var(--primary), var(--primary-light));
    color: white;
}

.quick-actions .secondary {
    background: white;
    color: var(--dark);
    border: 1px solid var(--light-gray);
}

.quick-actions .primary:hover {
    background: linear-gradient(135deg, var(--primary-dark), var(--primary));
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
}

.quick-actions .secondary:hover {
    background: var(--light);
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
}

/* Compact Mobile Menu Toggle */
.mobile-menu-toggle {
    display: none;
    background: var(--gradient-primary);
    color: white;
    border: none;
    width: 40px;
    height: 40px;
    border-radius: var(--border-radius-sm);
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    margin-right: 1rem;
    box-shadow: var(--shadow);
    transition: var(--transition);
    font-size: 1.1rem;
}

.mobile-menu-toggle:hover {
    transform: scale(1.05);
    box-shadow: var(--shadow-lg);
}

/* Enhanced Responsive Design */
@media (max-width: 1200px) {
    .sidebar {
        width: var(--sidebar-collapsed);
    }
    
    .sidebar .logo-text,
    .sidebar .nav-text,
    .sidebar .nav-count,
    .sidebar .user-details,
    .sidebar .section-label {
        opacity: 0;
        visibility: hidden;
        width: 0;
        transform: translateX(-10px);
        margin: 0;
    }
    
    .sidebar .logo {
        justify-content: center;
        padding: 0 0.5rem;
    }
    
    .sidebar .nav-links a {
        justify-content: center;
        padding: 0.75rem 0.5rem;
        margin: 0.2rem 0.5rem;
    }
    
    .main-content {
        margin-left: var(--sidebar-collapsed);
        padding: 1.75rem;
    }
    
    .header {
        left: var(--sidebar-collapsed);
    }
    
    .stats-section {
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 1.25rem;
    }
}

@media (max-width: 768px) {
    .sidebar {
        transform: translateX(-100%);
        width: 260px;
        box-shadow: var(--shadow-xl);
    }
    
    .sidebar.active {
        transform: translateX(0);
    }
    
    .main-content {
        margin-left: 0;
        padding: 1.5rem 1.25rem;
    }
    
    .header {
        left: 0;
        padding: 0 1.5rem;
    }
    
    .stats-section {
        grid-template-columns: 1fr;
        gap: 1rem;
    }
    
    .table-container {
        padding: 1.25rem;
        overflow-x: auto;
    }
    
    table {
        min-width: 600px;
    }
    
    .quick-actions {
        flex-direction: column;
        align-items: center;
        gap: 0.75rem;
    }
    
    .quick-actions button {
        width: 100%;
        max-width: 250px;
        justify-content: center;
    }
    
    .mobile-menu-toggle {
        display: flex;
    }
    
    .welcome-section {
        padding: 1.5rem;
    }
    
    .welcome-section h2 {
        font-size: 1.5rem;
    }
    
    .header-left h1 {
        font-size: 1.3rem;
    }
}

/* Enhanced Animations */
@keyframes fadeInUp {
    from {
        opacity: 0;
        transform: translateY(25px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

.main-content > * {
    animation: fadeInUp 0.6s cubic-bezier(0.4, 0, 0.2, 1) forwards;
}

.main-content > *:nth-child(1) { animation-delay: 0.1s; }
.main-content > *:nth-child(2) { animation-delay: 0.2s; }
.main-content > *:nth-child(3) { animation-delay: 0.3s; }

/* Additional Professional Enhancements */
.sidebar-backdrop {
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    background: rgba(0, 0, 0, 0.4);
    z-index: 1000;
    opacity: 0;
    transition: opacity 0.25s ease;
    pointer-events: none;
}

.sidebar-backdrop.active {
    opacity: 1;
    pointer-events: all;
}

/* Loading States */
.sidebar.loading * {
    pointer-events: none;
}

.sidebar.loading::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.08), transparent);
    animation: loadingShimmer 1.2s infinite;
    z-index: 1002;
}

@keyframes loadingShimmer {
    0% { transform: translateX(-100%); }
    100% { transform: translateX(100%); }
}
.admin-override :root,
:root {
    --primary: #6366f1;
    --primary-dark: #4f46e5;
    --primary-light: #c7d2fe;
    --secondary: #64748b;
    --accent: #ef4444;
    --light: #f8fafc;
    --dark: #1e293b;
    --gray: #94a3b8;
    --light-gray: #e2e8f0;
}
.header {
    background: #ffffff;
    color: var(--dark);
    height: 80px;
    box-shadow: 0 1px 3px rgba(0,0,0,0.1);
    border-bottom: 1px solid #e9ecef;
}
.header .header-left h1 { color: var(--primary); }
.stat-card {
    background: #ffffff;
    border-radius: 16px;
    box-shadow: 0 4px 20px rgba(0,0,0,0.08);
    border: 1px solid rgba(0,0,0,0.05);
}
.sidebar {
    background: #1e293b;
}
/* Force white sidebar overrides */
.sidebar { background: #ffffff !important; color: var(--dark) !important; }
.sidebar::before { display: none !important; }
.sidebar .logo-text, .sidebar .section-label, .sidebar .nav-text { color: var(--dark) !important; }
.sidebar .logo-icon { background: rgba(99,102,241,0.12) !important; border: 1px solid #e9ecef !important; color: var(--primary-dark) !important; }
.sidebar-header, .sidebar-footer { border-color: #e9ecef !important; }
/* Collapsed sidebar behavior */
.main-content { margin-left: var(--sidebar-width); }
.header { margin-left: var(--sidebar-width); }
.sidebar.collapsed ~ .main-content { margin-left: var(--sidebar-collapsed); }
.sidebar.collapsed ~ .header { margin-left: var(--sidebar-collapsed); }
.sidebar.collapsed .nav-links a {
    width: 50px;
    height: 50px;
    padding: 0;
    margin: 0.5rem auto;
    justify-content: center;
    border-radius: 12px;
}
.sidebar.collapsed .nav-icon { width: 24px; height: 24px; margin: 0; }
.sidebar.collapsed .nav-count, .sidebar.collapsed .nav-text, .sidebar.collapsed .section-label, .sidebar.collapsed .logo-text { display: none; }
.sidebar.collapsed .nav-links a:hover .nav-tooltip { display: flex; }
</style>
</head>
<body>

<!-- Mobile Menu Toggle (visible only on small screens) -->
<button class="mobile-menu-toggle" id="mobileMenuToggle">
    <i class="fas fa-bars"></i>
</button>

<!-- Sidebar -->
<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="logo">
            <div class="logo-icon">GID</div>
            <div class="logo-text">GovID Tracker</div>
            <button class="toggle-sidebar" id="toggleSidebar">
                <i class="fas fa-chevron-left"></i>
            </button>
        </div>
    </div>
    
    <ul class="nav-links">
        <li>
            <a href="aadhaar.php" class="active">
                <div class="nav-icon">
                    <i class="fas fa-id-card"></i>
                </div>
                <span class="nav-text">Aadhaar</span>
                <span class="nav-count"><?= $document_counts['aadhaar'] ?></span>
                <div class="nav-tooltip">Aadhaar</div>
            </a>
        </li>
        <li>
            <a href="pan.php">
                <div class="nav-icon">
                    <i class="fas fa-credit-card"></i>
                </div>
                <span class="nav-text">PAN</span>
                <span class="nav-count"><?= $document_counts['pan'] ?></span>
                <div class="nav-tooltip">PAN</div>
            </a>
        </li>
        <li>
            <a href="passport.php">
                <div class="nav-icon">
                    <i class="fas fa-passport"></i>
                </div>
                <span class="nav-text">Passport</span>
                <span class="nav-count"><?= $document_counts['passport'] ?></span>
                <div class="nav-tooltip">Passport</div>
            </a>
        </li>
        <li>
            <a href="driving.php">
                <div class="nav-icon">
                    <i class="fas fa-id-card-alt"></i>
                </div>
                <span class="nav-text">Driving License</span>
                <span class="nav-count"><?= $document_counts['driving'] ?></span>
                <div class="nav-tooltip">Driving License</div>
            </a>
        </li>
        <li>
            <a href="voter.php">
                <div class="nav-icon">
                    <i class="fas fa-vote-yea"></i>
                </div>
                <span class="nav-text">Voter ID</span>
                <span class="nav-count"><?= $document_counts['voter'] ?></span>
                <div class="nav-tooltip">Voter ID</div>
            </a>
        </li>
        <li>
            <a href="renewals.php">
                <div class="nav-icon">
                    <i class="fas fa-sync-alt"></i>
                </div>
                <span class="nav-text">Renewals</span>
                <span class="nav-count">0</span>
                <div class="nav-tooltip">Renewals</div>
            </a>
        </li>
        <li>
            <a href="profile.php">
                <div class="nav-icon">
                    <i class="fas fa-user"></i>
                </div>
                <span class="nav-text">Profile</span>
                <div class="nav-tooltip">Profile</div>
            </a>
        </li>
        <li>
            <a href="chat.php">
                <div class="nav-icon">
                    <i class="fas fa-comments"></i>
                </div>
                <span class="nav-text">Messages</span>
                <span class="nav-count" id="unreadCount"><?= $unread_messages_count ?></span>
                <div class="nav-tooltip">Messages</div>
            </a>
        </li>
    </ul>
    
    <div class="sidebar-footer">
        <a href="profile.php" class="user-info">
            <div class="user-avatar-small">
                <?php if (!empty($profile_photo)) { ?>
                    <img src="<?= htmlspecialchars($profile_photo); ?>" alt="" style="width:100%;height:100%;border-radius:50%;object-fit:cover;" />
                <?php } else { echo strtoupper(substr($user_name, 0, 1)); } ?>
            </div>
            <div class="user-details">
                <div class="user-name"><?= htmlspecialchars($user_name); ?></div>
                <div class="user-email"><?= htmlspecialchars($user_email); ?></div>
            </div>
        </a>
    </div>
</div>

<!-- Header -->
<header class="header" id="header">
    <div class="header-left">
        <h1>Dashboard</h1>
    </div>
    <div class="header-right">
        <a href="profile.php" class="user-avatar">
            <?php if (!empty($profile_photo)) { ?>
                <img src="<?= htmlspecialchars($profile_photo); ?>" alt="" style="width:100%;height:100%;border-radius:50%;object-fit:cover;" />
            <?php } else { echo strtoupper(substr($user_name, 0, 1)); } ?>
        </a>
        <form action="logout.php" method="POST">
            <button><i class="fas fa-sign-out-alt"></i> Logout</button>
        </form>
    </div>
</header>

<!-- Main Content -->
<main class="main-content" id="mainContent">
    <section class="welcome-section">
        <h2>Welcome back, <?= htmlspecialchars($user_name); ?> 👋</h2>
        <p>Here's a summary of your uploaded government documents.</p>
    </section>

    <section class="quick-actions" aria-label="Quick Actions">
        <a href="chat.php" class="qa-btn"><i class="fas fa-comments"></i> Open Messages</a>
        <a href="aadhaar.php" class="qa-btn"><i class="fas fa-id-card"></i> View Aadhaar</a>
        <a href="pan.php" class="qa-btn"><i class="fas fa-credit-card"></i> View PAN</a>
        <a href="passport.php" class="qa-btn"><i class="fas fa-passport"></i> View Passports</a>
    </section>

    <section class="stats-section">
        <div class="stat-card">
            <div class="stat-icon aadhaar">
                <i class="fas fa-id-card"></i>
            </div>
            <div class="stat-content">
                <h3><?= $document_counts['aadhaar'] ?></h3>
                <p>Aadhaar Cards</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon pan">
                <i class="fas fa-credit-card"></i>
            </div>
            <div class="stat-content">
                <h3><?= $document_counts['pan'] ?></h3>
                <p>PAN Cards</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon passport">
                <i class="fas fa-passport"></i>
            </div>
            <div class="stat-content">
                <h3><?= $document_counts['passport'] ?></h3>
                <p>Passports</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon driving">
                <i class="fas fa-id-card-alt"></i>
            </div>
            <div class="stat-content">
                <h3><?= $document_counts['driving'] ?></h3>
                <p>Driving Licenses</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="background: linear-gradient(135deg,#667eea,#764ba2);">
                <i class="fas fa-comments"></i>
            </div>
            <div class="stat-content">
                <h3><?= $total_messages_count ?></h3>
                <p>Total Messages</p>
            </div>
        </div>
    </section>

    <?php if (count($uploaded_documents) > 0): ?>
    <section class="table-container">
        <h3>Your Uploaded Documents</h3>
        <table>
            <thead>
                <tr>
                    <th>Document Type</th>
                    <th>Document Number</th>
                    <th>Full Name</th>
                    <th>Status</th>
                    <th>Uploaded On</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($uploaded_documents as $doc): ?>
                <tr>
                    <td><?= htmlspecialchars($doc['doc_type']); ?></td>
                    <td><?= htmlspecialchars($doc['number']); ?></td>
                    <td><?= htmlspecialchars($doc['full_name']); ?></td>
                    <td><span class="status <?= htmlspecialchars($doc['status']); ?>"><?= htmlspecialchars($doc['status']); ?></span></td>
                    <td><?= htmlspecialchars(date('d M Y', strtotime($doc['created_at']))); ?></td>
                    <td><a href="<?= htmlspecialchars($doc['file_path']); ?>" target="_blank"><i class="fas fa-eye"></i> View</a></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php else: ?>
    <section class="empty-state">
        <div class="empty-icon"><i class="fas fa-folder-open"></i></div>
        <h3>No Documents Uploaded Yet</h3>
        <p>Start by adding your first document below.</p>
        <div class="quick-actions">
            <button class="primary" onclick="window.location.href='upload-aadhaar.php'"><i class="fas fa-plus"></i> Upload Aadhaar</button>
            <button class="secondary" onclick="window.location.href='help.php'"><i class="fas fa-question-circle"></i> Help</button>
        </div>
    </section>
    <?php endif; ?>
</main>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // DOM Elements
    const sidebar = document.getElementById('sidebar');
    const header = document.getElementById('header');
    const mainContent = document.getElementById('mainContent');
    const toggleSidebar = document.getElementById('toggleSidebar');
    const mobileMenuToggle = document.getElementById('mobileMenuToggle');
    const navLinks = document.querySelectorAll('.nav-links a');
    
    // State Management
    let sidebarState = {
        isCollapsed: false,
        isMobile: window.innerWidth <= 992,
        currentActive: null
    };

    // Initialize sidebar
    function initializeSidebar() {
        // Set initial active state
        setActiveNavigation();
        
        // Add loading state
        sidebar.classList.add('loading');
        setTimeout(() => {
            sidebar.classList.remove('loading');
        }, 800);
        
        // Initialize tooltips
        initializeTooltips();
        
        // Add keyboard navigation
        initializeKeyboardNavigation();
        
        // Add performance monitoring
        initializePerformanceMonitoring();
    }

    // Enhanced sidebar toggle with animations
    function toggleSidebarState() {
        const isCollapsing = !sidebarState.isCollapsed;
        
        // Add transition class for smooth animation
        sidebar.classList.add('transitioning');
        
        // Update state
        sidebarState.isCollapsed = isCollapsing;
        
        // Toggle classes with animation timing
        sidebar.classList.toggle('collapsed');
        header.classList.toggle('sidebar-collapsed');
        mainContent.classList.toggle('sidebar-collapsed');
        
        // Update toggle button icon with animation
        const icon = toggleSidebar.querySelector('i');
        if (isCollapsing) {
            icon.className = 'fas fa-chevron-right';
            toggleSidebar.style.transform = 'rotate(0deg)';
        } else {
            icon.className = 'fas fa-chevron-left';
            toggleSidebar.style.transform = 'rotate(180deg)';
        }
        
        // Add bounce animation
        toggleSidebar.style.animation = 'bounce 0.6s ease';
        setTimeout(() => {
            toggleSidebar.style.animation = '';
        }, 600);
        
        // Save state to localStorage
        saveSidebarState();
        
        // Dispatch custom event
        const event = new CustomEvent('sidebarToggle', {
            detail: { collapsed: isCollapsing }
        });
        document.dispatchEvent(event);
        
        // Remove transitioning class after animation
        setTimeout(() => {
            sidebar.classList.remove('transitioning');
        }, 400);
    }

    // Enhanced mobile sidebar with swipe support
    function toggleMobileSidebar() {
        const isOpening = !sidebar.classList.contains('active');
        
        if (isOpening) {
            sidebar.classList.add('active');
            document.body.style.overflow = 'hidden';
            
            // Add backdrop
            const backdrop = document.createElement('div');
            backdrop.className = 'sidebar-backdrop';
            backdrop.addEventListener('click', closeMobileSidebar);
            document.body.appendChild(backdrop);
            
            // Animate in
            setTimeout(() => {
                backdrop.classList.add('active');
            }, 10);
        } else {
            closeMobileSidebar();
        }
    }

    function closeMobileSidebar() {
        sidebar.classList.remove('active');
        document.body.style.overflow = '';
        
        const backdrop = document.querySelector('.sidebar-backdrop');
        if (backdrop) {
            backdrop.classList.remove('active');
            setTimeout(() => {
                backdrop.remove();
            }, 300);
        }
    }

    // Enhanced navigation with smooth transitions
    function setActiveNavigation() {
        const currentPath = window.location.pathname;
        navLinks.forEach(link => {
            const linkPath = link.getAttribute('href');
            if (currentPath.includes(linkPath) && linkPath !== '#') {
                link.classList.add('active');
                sidebarState.currentActive = link;
            } else {
                link.classList.remove('active');
            }
        });
    }

    // Enhanced tooltip system
    function initializeTooltips() {
        navLinks.forEach(link => {
            const tooltip = link.querySelector('.nav-tooltip');
            if (!tooltip) return;

            let hideTimeout;

            link.addEventListener('mouseenter', function() {
                if (sidebarState.isCollapsed && !sidebarState.isMobile) {
                    clearTimeout(hideTimeout);
                    tooltip.style.display = 'flex';
                    tooltip.style.animation = 'tooltipFadeIn 0.3s ease';
                }
            });

            link.addEventListener('mouseleave', function() {
                if (sidebarState.isCollapsed && !sidebarState.isMobile) {
                    hideTimeout = setTimeout(() => {
                        tooltip.style.animation = 'tooltipFadeOut 0.2s ease';
                        setTimeout(() => {
                            tooltip.style.display = 'none';
                        }, 200);
                    }, 100);
                }
            });

            link.addEventListener('click', function() {
                tooltip.style.display = 'none';
            });
        });
    }

    // Keyboard navigation support
    function initializeKeyboardNavigation() {
        document.addEventListener('keydown', function(e) {
            // Ctrl + B to toggle sidebar
            if (e.ctrlKey && e.key === 'b') {
                e.preventDefault();
                toggleSidebarState();
            }
            
            // Escape to close mobile sidebar
            if (e.key === 'Escape' && sidebarState.isMobile && sidebar.classList.contains('active')) {
                closeMobileSidebar();
            }
            
            // Tab navigation within sidebar
            if (e.key === 'Tab' && document.activeElement.closest('.sidebar')) {
                handleSidebarTabNavigation(e);
            }
        });
    }

    function handleSidebarTabNavigation(e) {
        const focusableElements = sidebar.querySelectorAll('a, button, [tabindex]:not([tabindex="-1"])');
        const firstElement = focusableElements[0];
        const lastElement = focusableElements[focusableElements.length - 1];

        if (e.shiftKey && document.activeElement === firstElement) {
            e.preventDefault();
            lastElement.focus();
        } else if (!e.shiftKey && document.activeElement === lastElement) {
            e.preventDefault();
            firstElement.focus();
        }
    }

    // Enhanced responsive handling
    function handleResize() {
        const wasMobile = sidebarState.isMobile;
        sidebarState.isMobile = window.innerWidth <= 992;

        if (sidebarState.isMobile && !wasMobile) {
            // Switching to mobile
            sidebar.classList.add('collapsed');
            header.classList.add('sidebar-collapsed');
            mainContent.classList.add('sidebar-collapsed');
            mobileMenuToggle.style.display = 'flex';
            sidebarState.isCollapsed = true;
            
            // Update toggle button
            const icon = toggleSidebar.querySelector('i');
            icon.className = 'fas fa-chevron-right';
            
            // Close sidebar if open
            closeMobileSidebar();
            
        } else if (!sidebarState.isMobile && wasMobile) {
            // Switching to desktop
            mobileMenuToggle.style.display = 'none';
            
            // Restore previous state or default to expanded
            const savedState = loadSidebarState();
            if (savedState && !savedState.collapsed) {
                sidebar.classList.remove('collapsed');
                header.classList.remove('sidebar-collapsed');
                mainContent.classList.remove('sidebar-collapsed');
                sidebarState.isCollapsed = false;
                
                const icon = toggleSidebar.querySelector('i');
                icon.className = 'fas fa-chevron-left';
            }
        }

        // Dispatch resize event
        const event = new CustomEvent('sidebarResize', {
            detail: { isMobile: sidebarState.isMobile }
        });
        document.dispatchEvent(event);
    }

    // State persistence
    function saveSidebarState() {
        const state = {
            collapsed: sidebarState.isCollapsed,
            timestamp: Date.now()
        };
        localStorage.setItem('sidebarState', JSON.stringify(state));
    }

    function loadSidebarState() {
        try {
            const saved = localStorage.getItem('sidebarState');
            return saved ? JSON.parse(saved) : null;
        } catch (e) {
            console.warn('Failed to load sidebar state:', e);
            return null;
        }
    }

    // Enhanced hover effects with performance optimization
    function initializeHoverEffects() {
        const statCards = document.querySelectorAll('.stat-card');
        
        statCards.forEach(card => {
            let hoverTimeout;
            
            card.addEventListener('mouseenter', function() {
                clearTimeout(hoverTimeout);
                this.style.transform = 'translateY(-8px) scale(1.02)';
                this.style.zIndex = '10';
            });
            
            card.addEventListener('mouseleave', function() {
                hoverTimeout = setTimeout(() => {
                    this.style.transform = 'translateY(0) scale(1)';
                    this.style.zIndex = '';
                }, 100);
            });
        });

        // Enhanced welcome section animation
        const welcomeSection = document.querySelector('.welcome-section');
        if (welcomeSection) {
            welcomeSection.style.opacity = '0';
            welcomeSection.style.transform = 'translateY(30px)';
            
            setTimeout(() => {
                welcomeSection.style.transition = 'opacity 0.8s cubic-bezier(0.4, 0, 0.2, 1), transform 0.8s cubic-bezier(0.4, 0, 0.2, 1)';
                welcomeSection.style.opacity = '1';
                welcomeSection.style.transform = 'translateY(0)';
            }, 400);
        }
    }

    // Performance monitoring
    function initializePerformanceMonitoring() {
        let resizeTimeout;
        window.addEventListener('resize', function() {
            clearTimeout(resizeTimeout);
            resizeTimeout = setTimeout(handleResize, 100);
        });

        // Monitor sidebar performance
        const observer = new PerformanceObserver((list) => {
            list.getEntries().forEach((entry) => {
                if (entry.name.includes('sidebar')) {
                    console.log('Sidebar performance:', entry);
                }
            });
        });
        
        try {
            observer.observe({ entryTypes: ['measure', 'navigation'] });
        } catch (e) {
            console.warn('Performance Observer not supported');
        }
    }

    // Touch/swipe support for mobile
    function initializeTouchSupport() {
        let startX = 0;
        let currentX = 0;

        document.addEventListener('touchstart', (e) => {
            startX = e.touches[0].clientX;
        }, { passive: true });

        document.addEventListener('touchmove', (e) => {
            if (!sidebarState.isMobile) return;
            
            currentX = e.touches[0].clientX;
            const diff = startX - currentX;

            // Swipe from left edge to open
            if (startX < 50 && diff < -60 && !sidebar.classList.contains('active')) {
                toggleMobileSidebar();
            }
            
            // Swipe to close
            if (sidebar.classList.contains('active') && diff > 60) {
                closeMobileSidebar();
            }
        }, { passive: true });
    }

    // Enhanced event listeners
    function setupEventListeners() {
        // Toggle sidebar
        toggleSidebar.addEventListener('click', toggleSidebarState);
        
        // Mobile menu
        mobileMenuToggle.addEventListener('click', toggleMobileSidebar);
        
        // Navigation links
        navLinks.forEach(link => {
            link.addEventListener('click', function(e) {
                if (sidebarState.isMobile) {
                    closeMobileSidebar();
                }
                
                // Update active state
                navLinks.forEach(l => l.classList.remove('active'));
                this.classList.add('active');
                sidebarState.currentActive = this;
                
                // Add click animation
                this.style.animation = 'navClick 0.3s ease';
                setTimeout(() => {
                    this.style.animation = '';
                }, 300);
            });
        });

        // Prevent body scroll when sidebar is open on mobile
        document.addEventListener('touchmove', function(e) {
            if (sidebarState.isMobile && sidebar.classList.contains('active')) {
                e.preventDefault();
            }
        }, { passive: false });

        // Close sidebar when clicking on main content (mobile)
        mainContent.addEventListener('click', function() {
            if (sidebarState.isMobile && sidebar.classList.contains('active')) {
                closeMobileSidebar();
            }
        });
    }

    // Initialize everything
    function init() {
        initializeSidebar();
        setupEventListeners();
        initializeHoverEffects();
        initializeTouchSupport();
        
        // Load saved state
        const savedState = loadSidebarState();
        if (savedState && savedState.collapsed && !sidebarState.isMobile) {
            toggleSidebarState();
        }
        
        // Initial resize check
        handleResize();
    }

    // Start the application
    init();

    // Add CSS for additional animations
    const style = document.createElement('style');
    style.textContent = `
        .sidebar.transitioning {
            pointer-events: none;
        }
        
        .sidebar-backdrop {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0, 0, 0, 0.5);
            z-index: 1000;
            opacity: 0;
            transition: opacity 0.3s ease;
        }
        
        .sidebar-backdrop.active {
            opacity: 1;
        }
        
        @keyframes bounce {
            0%, 20%, 53%, 80%, 100% {
                transform: translate3d(0,0,0);
            }
            40%, 43% {
                transform: translate3d(0,-8px,0);
            }
            70% {
                transform: translate3d(0,-4px,0);
            }
            90% {
                transform: translate3d(0,-2px,0);
            }
        }
        
        @keyframes navClick {
            0% { transform: scale(1); }
            50% { transform: scale(0.95); }
            100% { transform: scale(1); }
        }
        
        @keyframes tooltipFadeOut {
            from { opacity: 1; transform: translateX(0) translateY(-50%); }
            to { opacity: 0; transform: translateX(-10px) translateY(-50%); }
        }
        
        .stat-card {
            transition: transform 0.4s cubic-bezier(0.4, 0, 0.2, 1), 
                       box-shadow 0.4s cubic-bezier(0.4, 0, 0.2, 1);
        }
    `;
    document.head.appendChild(style);
});
</script>

</body>
</html>


