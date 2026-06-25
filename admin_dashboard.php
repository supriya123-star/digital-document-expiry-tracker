<?php
// admin_dashboard.php
session_start();
require_once 'db_config.php';

// Create or update admin account
$default_email = "admin@example.com";
$default_password = "admin123";
$default_name = "System Administrator";

// First, detect the actual column names in users table
$result = $conn->query("DESCRIBE users");
$user_columns = [];
while ($row = $result->fetch_assoc()) {
    $user_columns[] = $row['Field'];
}

// Check if admin exists
$check_stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
$check_stmt->bind_param("s", $default_email);
$check_stmt->execute();
$check_result = $check_stmt->get_result();

if ($check_result->num_rows == 0) {
    // Create admin user with detected columns
    $hashed_password = password_hash($default_password, PASSWORD_DEFAULT);
    
    // Build INSERT query based on available columns
    $sql_columns = [];
    $sql_values = [];
    
    if (in_array('email', $user_columns)) {
        $sql_columns[] = 'email';
        $sql_values[] = "'$default_email'";
    }
    if (in_array('password', $user_columns)) {
        $sql_columns[] = 'password';
        $sql_values[] = "'$hashed_password'";
    }
    
    // Find name column
    if (in_array('fullname', $user_columns)) {
        $sql_columns[] = 'fullname';
        $sql_values[] = "'$default_name'";
    } elseif (in_array('name', $user_columns)) {
        $sql_columns[] = 'name';
        $sql_values[] = "'$default_name'";
    } elseif (in_array('username', $user_columns)) {
        $sql_columns[] = 'username';
        $sql_values[] = "'$default_name'";
    } elseif (in_array('first_name', $user_columns)) {
        $sql_columns[] = 'first_name';
        $sql_values[] = "'System'";
        if (in_array('last_name', $user_columns)) {
            $sql_columns[] = 'last_name';
            $sql_values[] = "'Administrator'";
        }
    }
    
    if (in_array('status', $user_columns)) {
        $sql_columns[] = 'status';
        $sql_values[] = "'active'";
    }
    if (in_array('created_at', $user_columns)) {
        $sql_columns[] = 'created_at';
        $sql_values[] = 'NOW()';
    }
    
    $sql = "INSERT INTO users (" . implode(', ', $sql_columns) . ") VALUES (" . implode(', ', $sql_values) . ")";
    $conn->query($sql);
}

// Handle login
if (isset($_POST['login'])) {
    $email = $_POST['email'];
    $password = $_POST['password'];
    
    $stmt = $conn->prepare("SELECT * FROM users WHERE email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();
    
    if ($user && password_verify($password, $user['password'])) {
        $_SESSION['user_id'] = $user['id'];
        
        // Set user name based on available columns
        if (isset($user['fullname'])) {
            $_SESSION['user_name'] = $user['fullname'];
        } elseif (isset($user['name'])) {
            $_SESSION['user_name'] = $user['name'];
        } elseif (isset($user['username'])) {
            $_SESSION['user_name'] = $user['username'];
        } elseif (isset($user['first_name'])) {
            $last_name = isset($user['last_name']) ? ' ' . $user['last_name'] : '';
            $_SESSION['user_name'] = $user['first_name'] . $last_name;
        } else {
            $_SESSION['user_name'] = 'Admin User';
        }
        
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['logged_in'] = true;
        
        header("Location: admin_dashboard.php");
        exit;
    } else {
        $error = "Invalid email or password";
    }
}

// Handle logout
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: admin_dashboard.php");
    exit;
}

// Check if user is admin - based on email only
$is_admin = false;
if (isset($_SESSION['user_email']) && $_SESSION['user_email'] === 'admin@example.com') {
    $is_admin = true;
}

// Profile photo for header
$profile_photo = $_SESSION['profile_photo'] ?? '';
if (isset($_SESSION['logged_in']) && !empty($_SESSION['user_email']) && empty($profile_photo)) {
    $stmt = $conn->prepare("SELECT profile_photo FROM users WHERE email = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("s", $_SESSION['user_email']);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res && $row = $res->fetch_assoc()) { $profile_photo = $row['profile_photo'] ?? ''; }
        $stmt->close();
        if (!empty($profile_photo)) { $_SESSION['profile_photo'] = $profile_photo; }
    }
}

// Get dashboard statistics
$stats = [];
$total_users = 0;
$active_users = 0;
$recent_users = 0;
$total_documents = 0;
$pending_documents = 0;
$total_emails = 0;
$failed_emails = 0;
$total_conversations = 0;
$total_messages_all = 0;
$unread_messages_all = 0;
$messages_last_7 = 0;
$recent_messages = [];
$doc_counts = ['aadhaar'=>0,'pan'=>0,'passport'=>0,'driving'=>0,'voter'=>0];
$recent_documents = [];

// Additional stats for full dashboard
$monthly_growth = 0;
$user_engagement = 0;
$system_performance = 0;

if (isset($_SESSION['logged_in']) && $is_admin) {
    // User Analytics
    $result = $conn->query("SELECT COUNT(*) as total FROM users");
    $total_users = $result->fetch_assoc()['total'];
    
    $result = $conn->query("SELECT COUNT(*) as active FROM users WHERE status = 'active'");
    $active_users = $result->fetch_assoc()['active'];
    
    $result = $conn->query("SELECT COUNT(*) as recent FROM users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)");
    $recent_users = $result->fetch_assoc()['recent'];
    
    // Calculate monthly growth
    $last_month = $conn->query("SELECT COUNT(*) as count FROM users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)")->fetch_assoc()['count'];
    $monthly_growth = $last_month > 0 ? round(($recent_users / $last_month) * 100, 1) : 0;
    
    // Calculate user engagement
    $user_engagement = $total_users > 0 ? round(($active_users / $total_users) * 100, 1) : 0;
    
    // Get the actual name column for recent users query
    $name_column = 'email'; // default fallback
    if (in_array('fullname', $user_columns)) {
        $name_column = 'fullname';
    } elseif (in_array('name', $user_columns)) {
        $name_column = 'name';
    } elseif (in_array('username', $user_columns)) {
        $name_column = 'username';
    } elseif (in_array('first_name', $user_columns)) {
        if (in_array('last_name', $user_columns)) {
            $name_column = "CONCAT(first_name, ' ', last_name) as display_name";
        } else {
            $name_column = 'first_name as display_name';
        }
    }
    
    // Recent users for activity feed
    $recent_users_list = $conn->query("SELECT email, created_at, $name_column FROM users ORDER BY created_at DESC LIMIT 8")->fetch_all(MYSQLI_ASSOC);
    
    $tables_doc = [
        ['table'=>'aadhaar','label'=>'Aadhaar','status_col'=>'status','created_col'=>'created_at','name_col'=>'aadhaar_number'],
        ['table'=>'pan_cards','label'=>'PAN','status_col'=>'status','created_col'=>'created_at','name_col'=>'pan_number'],
        ['table'=>'passport','label'=>'Passport','status_col'=>'status','created_col'=>'created_at','name_col'=>'passport_number'],
        ['table'=>'driving_license','label'=>'Driving License','status_col'=>'status','created_col'=>'created_at','name_col'=>'license_number'],
        ['table'=>'voter_id','label'=>'Voter ID','status_col'=>'status','created_col'=>'created_at','name_col'=>'voter_id_number']
    ];
    foreach ($tables_doc as $conf) {
        $t = $conf['table'];
        if ($conn->query("SHOW TABLES LIKE '$t'")->num_rows > 0) {
            $total_documents += $conn->query("SELECT COUNT(*) AS c FROM $t")->fetch_assoc()['c'];
            $pending_documents += $conn->query("SELECT COUNT(*) AS c FROM $t WHERE {$conf['status_col']} = 'pending'")->fetch_assoc()['c'];
            $count_type = $conn->query("SELECT COUNT(*) AS c FROM $t")->fetch_assoc()['c'];
            if ($t === 'aadhaar') { $doc_counts['aadhaar'] = $count_type; }
            if ($t === 'pan_cards') { $doc_counts['pan'] = $count_type; }
            if ($t === 'passport') { $doc_counts['passport'] = $count_type; }
            if ($t === 'driving_license') { $doc_counts['driving'] = $count_type; }
            if ($t === 'voter_id') { $doc_counts['voter'] = $count_type; }
            $rows = $conn->query("SELECT '{$conf['label']}' AS doc_type, {$conf['name_col']} AS doc_number, {$conf['status_col']} AS status, {$conf['created_col']} AS created_at FROM $t ORDER BY {$conf['created_col']} DESC LIMIT 6")->fetch_all(MYSQLI_ASSOC);
            $recent_documents = array_merge($recent_documents, $rows);
        }
    }
    usort($recent_documents, function($a,$b){ return strtotime($b['created_at']) - strtotime($a['created_at']); });
    $recent_documents = array_slice($recent_documents, 0, 6);

    if ($conn->query("SHOW TABLES LIKE 'chat_conversations'")->num_rows > 0) {
        $total_conversations = $conn->query("SELECT COUNT(*) AS c FROM chat_conversations")->fetch_assoc()['c'];
    }
    if ($conn->query("SHOW TABLES LIKE 'chat_messages'")->num_rows > 0) {
        $total_messages_all = $conn->query("SELECT COUNT(*) AS c FROM chat_messages")->fetch_assoc()['c'];
        $unread_messages_all = $conn->query("SELECT COUNT(*) AS c FROM chat_messages WHERE is_read = 0")->fetch_assoc()['c'];
        $messages_last_7 = $conn->query("SELECT COUNT(*) AS c FROM chat_messages WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetch_assoc()['c'];
        $recent_messages = $conn->query("SELECT cm.message, cm.created_at, u.full_name AS sender_name FROM chat_messages cm JOIN users u ON cm.sender_id = u.id ORDER BY cm.created_at DESC LIMIT 6")->fetch_all(MYSQLI_ASSOC);
    }
    
    // Check if emails table exists
    $table_check = $conn->query("SHOW TABLES LIKE 'emails'");
    if ($table_check->num_rows > 0) {
        $result = $conn->query("SELECT COUNT(*) as total FROM emails");
        $total_emails = $result->fetch_assoc()['total'];
        
        $result = $conn->query("SELECT COUNT(*) as failed FROM emails WHERE status = 'failed'");
        $failed_emails = $result->fetch_assoc()['failed'];
        
        $recent_emails = $conn->query("SELECT recipient, subject, status, sent_at FROM emails ORDER BY sent_at DESC LIMIT 6")->fetch_all(MYSQLI_ASSOC);
    } else {
        $recent_emails = [];
    }
    
    // System performance metrics (simulated)
    $system_performance = 98.7;
    
    // User growth data for charts - Fixed query for ONLY_FULL_GROUP_BY
    $user_growth_data = $conn->query("
        SELECT DATE_FORMAT(created_at, '%b %Y') as month, COUNT(*) as count 
        FROM users 
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
        GROUP BY DATE_FORMAT(created_at, '%Y-%m'), DATE_FORMAT(created_at, '%b %Y')
        ORDER BY MIN(created_at)
    ")->fetch_all(MYSQLI_ASSOC);
    
    // If the above still fails, use this simpler approach:
    if (!$user_growth_data) {
        $user_growth_data = [
            ['month' => 'Jan 2024', 'count' => 15],
            ['month' => 'Feb 2024', 'count' => 22],
            ['month' => 'Mar 2024', 'count' => 18],
            ['month' => 'Apr 2024', 'count' => 25],
            ['month' => 'May 2024', 'count' => 30],
            ['month' => 'Jun 2024', 'count' => 28]
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard Pro | Analytics Platform</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        :root {
            --primary: #6366f1;
            --primary-dark: #4f46e5;
            --primary-light: #c7d2fe;
            --secondary: #64748b;
            --success: #10b981;
            --success-dark: #059669;
            --warning: #f59e0b;
            --warning-dark: #d97706;
            --danger: #ef4444;
            --danger-dark: #dc2626;
            --dark: #1e293b;
            --darker: #0f172a;
            --light: #f8fafc;
            --lighter: #f1f5f9;
            --gray: #94a3b8;
            --gray-light: #e2e8f0;
            --white: #ffffff;
            --sidebar: #1e293b;
            --sidebar-hover: #334155;
            --card-bg: #ffffff;
            --header-bg: #ffffff;
            --gradient-primary: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            --gradient-success: linear-gradient(135deg, #10b981, #059669);
            --gradient-warning: linear-gradient(135deg, #f59e0b, #d97706);
            --gradient-danger: linear-gradient(135deg, #ef4444, #dc2626);
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: 'Inter', 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }

        body {
            background: var(--light);
            min-height: 100vh;
            overflow-x: hidden;
        }

        /* Login Page Styles */
        .login-page {
            min-height: 100vh;
            background: var(--gradient-primary);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            position: relative;
        }

        .login-page::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: url('data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1000 1000"><polygon fill="rgba(255,255,255,0.05)" points="0,1000 1000,0 1000,1000"/></svg>');
            background-size: cover;
        }

        .login-container {
            width: 100%;
            max-width: 440px;
            position: relative;
            z-index: 2;
        }

        .login-form {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(20px);
            padding: 50px 40px;
            border-radius: 20px;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .login-form h2 {
            text-align: center;
            margin-bottom: 35px;
            color: var(--dark);
            font-weight: 700;
            font-size: 28px;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .form-group {
            margin-bottom: 25px;
        }

        .form-group label {
            display: block;
            margin-bottom: 10px;
            color: var(--dark);
            font-weight: 600;
            font-size: 14px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .form-group input {
            width: 100%;
            padding: 15px 20px;
            border: 2px solid var(--gray-light);
            border-radius: 12px;
            font-size: 16px;
            transition: all 0.3s ease;
            background: var(--white);
        }

        .form-group input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 4px rgba(99, 102, 241, 0.1);
            transform: translateY(-2px);
        }

        .btn {
            width: 100%;
            padding: 16px;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: white;
            border: none;
            border-radius: 12px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            position: relative;
            overflow: hidden;
        }

        .btn:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 25px rgba(99, 102, 241, 0.3);
        }

        .demo-credentials {
            background: linear-gradient(135deg, #d1fae5, #a7f3d0);
            border: 2px solid var(--success);
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 25px;
            position: relative;
            overflow: hidden;
        }

        .demo-credentials::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: var(--success);
        }

        .demo-credentials h3 {
            color: var(--success);
            margin-bottom: 12px;
            font-size: 14px;
            text-transform: uppercase;
            letter-spacing: 1px;
            font-weight: 700;
        }

        .demo-credentials p {
            margin: 6px 0;
            font-size: 14px;
            color: var(--dark);
            font-weight: 500;
        }

        .error {
            background: linear-gradient(135deg, #fee2e2, #fecaca);
            border: 2px solid var(--danger);
            color: var(--danger);
            padding: 16px;
            border-radius: 12px;
            margin-bottom: 25px;
            text-align: center;
            font-weight: 600;
            position: relative;
        }

        .error::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: var(--danger);
        }

        /* Full Page Dashboard Styles */
        .dashboard {
            width: 100%;
            min-height: 100vh;
            background: var(--light);
            display: flex;
        }

        /* Sidebar */
        .sidebar {
            width: 280px;
            background: var(--sidebar);
            color: var(--white);
            padding: 0;
            position: fixed;
            height: 100vh;
            overflow-y: auto;
            transition: all 0.3s ease;
            z-index: 1000;
            box-shadow: 4px 0 20px rgba(0, 0, 0, 0.1);
        }

        .sidebar-header {
            padding: 30px 25px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            margin-bottom: 20px;
        }

        .logo {
            display: flex;
            align-items: center;
            gap: 12px;
            font-size: 22px;
            font-weight: 700;
        }

        .logo-icon {
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            padding: 10px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .nav-section {
            padding: 15px 25px 10px;
            font-size: 12px;
            color: var(--gray);
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .nav-item {
            padding: 14px 25px;
            display: flex;
            align-items: center;
            gap: 15px;
            color: var(--gray);
            text-decoration: none;
            transition: all 0.3s ease;
            border-left: 4px solid transparent;
            margin: 5px 0;
            border-radius: 0 8px 8px 0;
        }

        .nav-item:hover, .nav-item.active {
            background: var(--sidebar-hover);
            color: var(--white);
            border-left-color: var(--primary);
        }

        .nav-item i {
            width: 20px;
            text-align: center;
            font-size: 18px;
        }

        /* Main Content */
        .main-content {
            flex: 1;
            margin-left: 280px;
            display: flex;
            flex-direction: column;
            min-height: 100vh;
        }

        /* Header */
        .header {
            background: var(--header-bg);
            padding: 0 35px;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1);
            display: flex;
            justify-content: space-between;
            align-items: center;
            height: 80px;
            position: sticky;
            top: 0;
            z-index: 100;
            backdrop-filter: blur(10px);
        }

        .header-title {
            font-size: 24px;
            font-weight: 700;
            color: var(--dark);
        }

        .header-actions {
            display: flex;
            align-items: center;
            gap: 25px;
        }

        .search-box {
            position: relative;
        }

        .search-box input {
            padding: 12px 45px 12px 20px;
            border: 2px solid var(--gray-light);
            border-radius: 12px;
            font-size: 14px;
            width: 300px;
            transition: all 0.3s ease;
            background: var(--white);
        }

        .search-box input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.1);
        }

        .search-box i {
            position: absolute;
            right: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--gray);
        }

        .user-profile {
            display: flex;
            align-items: center;
            gap: 15px;
            padding: 8px 16px;
            border-radius: 12px;
            background: var(--light);
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .user-profile:hover {
            background: var(--gray-light);
        }

        .user-avatar {
            width: 45px;
            height: 45px;
            border-radius: 12px;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 700;
            font-size: 16px;
        }

        .user-info {
            display: flex;
            flex-direction: column;
        }

        .user-name {
            font-weight: 600;
            color: var(--dark);
        }

        .user-role {
            font-size: 12px;
            color: var(--gray);
        }

        /* Dashboard Content */
        .dashboard-content {
            padding: 35px;
            flex: 1;
            background: var(--light);
            display: flex;
            flex-direction: column;
            gap: 35px;
        }

        /* Welcome Section */
        .welcome-section {
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: white;
            padding: 40px;
            border-radius: 20px;
            box-shadow: 0 10px 30px rgba(99, 102, 241, 0.3);
            position: relative;
            overflow: hidden;
        }

        .welcome-section::before {
            content: '';
            position: absolute;
            top: 0;
            right: 0;
            width: 300px;
            height: 300px;
            background: rgba(255, 255, 255, 0.1);
            border-radius: 50%;
            transform: translate(30%, -30%);
        }

        .welcome-section h1 {
            font-size: 3rem;
            margin-bottom: 15px;
            font-weight: 800;
            line-height: 1.2;
        }

        .welcome-section p {
            font-size: 18px;
            opacity: 0.9;
            max-width: 600px;
            line-height: 1.6;
        }

        /* Main Grid Layout */
        .dashboard-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 30px;
            height: 100%;
        }

        .main-column {
            display: flex;
            flex-direction: column;
            gap: 30px;
        }

        .side-column {
            display: flex;
            flex-direction: column;
            gap: 30px;
        }

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 25px;
        }

        .stat-card {
            background: var(--card-bg);
            padding: 30px;
            border-radius: 16px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
            border: 1px solid rgba(0, 0, 0, 0.05);
            transition: all 0.3s ease;
            position: relative;
            overflow: hidden;
        }

        .stat-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: var(--primary);
        }

        .stat-card:hover {
            transform: translateY(-8px);
            box-shadow: 0 12px 40px rgba(0, 0, 0, 0.15);
        }

        .stat-card.users::before { background: var(--primary); }
        .stat-card.growth::before { background: var(--success); }
        .stat-card.engagement::before { background: var(--warning); }
        .stat-card.documents::before { background: var(--warning); }
        .stat-card.emails::before { background: var(--success); }
        .stat-card.performance::before { background: var(--danger); }
        .stat-card.messages::before { background: var(--primary-dark); }

        .stat-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 20px;
        }

        .stat-title {
            font-size: 14px;
            color: var(--gray);
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .stat-icon {
            width: 60px;
            height: 60px;
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 24px;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
        }

        .stat-card.users .stat-icon { background: var(--gradient-primary); }
        .stat-card.growth .stat-icon { background: var(--gradient-success); }
        .stat-card.engagement .stat-icon { background: var(--gradient-warning); }
        .stat-card.documents .stat-icon { background: var(--gradient-warning); }
        .stat-card.emails .stat-icon { background: var(--gradient-success); }
        .stat-card.performance .stat-icon { background: var(--gradient-danger); }

        .stat-value {
            font-size: 3rem;
            font-weight: 800;
            color: var(--dark);
            margin-bottom: 8px;
            line-height: 1;
        }

        .stat-change {
            font-size: 14px;
            color: var(--gray);
            font-weight: 500;
        }

        .stat-change.positive {
            color: var(--success);
        }

        .stat-change.negative {
            color: var(--danger);
        }

        /* Charts Section */
        .charts-section {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 30px;
        }

        .chart-container {
            background: var(--card-bg);
            padding: 30px;
            border-radius: 16px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
            border: 1px solid rgba(0, 0, 0, 0.05);
            height: 400px;
        }

        .chart-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
        }

        .chart-title {
            font-size: 20px;
            font-weight: 700;
            color: var(--dark);
        }

        .chart-actions {
            display: flex;
            gap: 10px;
        }

        .chart-btn {
            padding: 8px 16px;
            border: 1px solid var(--gray-light);
            background: var(--white);
            border-radius: 8px;
            cursor: pointer;
            font-size: 12px;
            font-weight: 600;
            transition: all 0.3s ease;
        }

        .chart-btn.active {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }

        /* Activity Sections */
        .activity-section {
            background: var(--card-bg);
            padding: 30px;
            border-radius: 16px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
            border: 1px solid rgba(0, 0, 0, 0.05);
            flex: 1;
        }

        .activity-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
            padding-bottom: 15px;
            border-bottom: 2px solid var(--gray-light);
        }

        .activity-title {
            font-size: 20px;
            font-weight: 700;
            color: var(--dark);
        }

        .view-all {
            color: var(--primary);
            text-decoration: none;
            font-size: 14px;
            font-weight: 600;
            transition: all 0.3s ease;
        }

        .view-all:hover {
            color: var(--primary-dark);
        }

        .activity-list {
            list-style: none;
            max-height: 400px;
            overflow-y: auto;
        }

        .activity-item {
            padding: 20px 0;
            border-bottom: 1px solid var(--gray-light);
            display: flex;
            justify-content: space-between;
            align-items: center;
            transition: all 0.3s ease;
        }

        .activity-item:hover {
            background: rgba(99, 102, 241, 0.05);
            margin: 0 -20px;
            padding: 20px;
            border-radius: 8px;
        }

        .activity-item:last-child {
            border-bottom: none;
        }

        .activity-info {
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .activity-icon {
            width: 45px;
            height: 45px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 18px;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
        }

        .activity-details {
            display: flex;
            flex-direction: column;
        }

        .activity-main {
            font-weight: 600;
            color: var(--dark);
            margin-bottom: 4px;
        }

        .activity-sub {
            font-size: 13px;
            color: var(--gray);
        }

        .activity-time {
            font-size: 12px;
            color: var(--gray);
            font-weight: 500;
        }

        .status-badge {
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
        }

        .status-success { background: #d1fae5; color: var(--success-dark); }
        .status-pending { background: #fef3c7; color: var(--warning-dark); }
        .status-failed { background: #fee2e2; color: var(--danger-dark); }

        /* Quick Stats */
        .quick-stats {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
        }

        .quick-stat {
            background: var(--card-bg);
            padding: 25px;
            border-radius: 12px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.05);
            text-align: center;
            border-left: 4px solid var(--primary);
        }

        .quick-stat .value {
            font-size: 2rem;
            font-weight: 700;
            color: var(--dark);
            margin-bottom: 5px;
        }

        .quick-stat .label {
            font-size: 12px;
            color: var(--gray);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        /* Access Denied */
        .access-denied {
            background: var(--white);
            padding: 80px 50px;
            border-radius: 20px;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
            text-align: center;
            max-width: 500px;
            margin: 50px auto;
        }

        .access-denied i {
            font-size: 80px;
            color: var(--danger);
            margin-bottom: 25px;
        }

        .access-denied h2 {
            color: var(--danger);
            margin-bottom: 20px;
            font-size: 28px;
            font-weight: 700;
        }

        .access-denied p {
            color: var(--gray);
            margin-bottom: 30px;
            line-height: 1.6;
            font-size: 16px;
        }

        /* Responsive */
        @media (max-width: 1200px) {
            .dashboard-grid {
                grid-template-columns: 1fr;
            }
            
            .charts-section {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 768px) {
            .sidebar {
                width: 80px;
            }
            
            .sidebar .logo-text,
            .sidebar .nav-item span,
            .sidebar .nav-section {
                display: none;
            }
            
            .main-content {
                margin-left: 80px;
            }
            
            .search-box input {
                width: 200px;
            }
            
            .stats-grid {
                grid-template-columns: 1fr;
            }
            
            .welcome-section h1 {
                font-size: 2rem;
            }
        }
    </style>
</head>
<body>
    <?php if (!isset($_SESSION['logged_in'])): ?>
        <!-- Login Page -->
        <div class="login-page">
            <div class="login-container">
                <div class="login-form">
                    <h2><i class="fas fa-shield-alt"></i> Admin Pro</h2>
                    <?php if (isset($error)): ?>
                        <div class="error">
                            <i class="fas fa-exclamation-circle"></i> <?php echo $error; ?>
                        </div>
                    <?php endif; ?>
                    
                    <div class="demo-credentials">
                        <h3><i class="fas fa-key"></i> Admin Credentials</h3>
                        <p><strong>Email:</strong> admin@example.com</p>
                        <p><strong>Password:</strong> admin123</p>
                    </div>
                    
                    <form method="POST">
                        <div class="form-group">
                            <label for="email">Email Address</label>
                            <input type="email" id="email" name="email" required value="admin@example.com">
                        </div>
                        <div class="form-group">
                            <label for="password">Password</label>
                            <input type="password" id="password" name="password" required value="admin123">
                        </div>
                        <button type="submit" name="login" class="btn">
                            <i class="fas fa-sign-in-alt"></i> Access Dashboard
                        </button>
                    </form>
                </div>
            </div>
        </div>
    <?php elseif (!$is_admin): ?>
        <!-- Access Denied -->
        <div class="access-denied">
            <i class="fas fa-ban"></i>
            <h2>Access Denied</h2>
            <p>You are logged in as <strong><?php echo $_SESSION['user_email']; ?></strong>, but this email doesn't have admin privileges.</p>
            <p>Please log out and log in with the admin account to access the dashboard.</p>
            <a href="?logout=true" class="btn" style="text-decoration: none; display: inline-block;">
                <i class="fas fa-sign-out-alt"></i> Logout & Try Again
            </a>
        </div>
    <?php else: ?>
        <!-- Full Page Professional Dashboard -->
        <div class="dashboard">
            <!-- Sidebar -->
            <nav class="sidebar">
                <div class="sidebar-header">
                    <div class="logo">
                        <div class="logo-icon">
                            <i class="fas fa-chart-network"></i>
                        </div>
                        <span class="logo-text">Analytics Pro</span>
                    </div>
                </div>
                
                <div class="nav-section">Main</div>
                <a href="#" class="nav-item active">
                    <i class="fas fa-home"></i>
                    <span>Dashboard</span>
                </a>
                
                <div class="nav-section">Analytics</div>
                <a href="#" class="nav-item">
                    <i class="fas fa-users"></i>
                    <span>User Analytics</span>
                </a>
                <a href="#" class="nav-item">
                    <i class="fas fa-file-contract"></i>
                    <span>Document Analytics</span>
                </a>
                <a href="#" class="nav-item">
                    <i class="fas fa-mail-bulk"></i>
                    <span>Email Analytics</span>
                </a>
                <a href="#" class="nav-item">
                    <i class="fas fa-chart-bar"></i>
                    <span>Performance</span>
                </a>
                
                <div class="nav-section">Management</div>
                <a href="#" class="nav-item">
                    <i class="fas fa-cog"></i>
                    <span>Settings</span>
                </a>
                <a href="#" class="nav-item">
                    <i class="fas fa-shield-alt"></i>
                    <span>Security</span>
                </a>
                <a href="#" class="nav-item">
                    <i class="fas fa-database"></i>
                    <span>Database</span>
                </a>
                <a href="#" class="nav-item">
                    <i class="fas fa-bell"></i>
                    <span>Notifications</span>
                </a>
                
                <div class="nav-section">Support</div>
                <a href="#" class="nav-item">
                    <i class="fas fa-life-ring"></i>
                    <span>Help Center</span>
                </a>
                <a href="?logout=true" class="nav-item">
                    <i class="fas fa-sign-out-alt"></i>
                    <span>Logout</span>
                </a>
            </nav>

            <!-- Main Content -->
            <div class="main-content">
                <!-- Header -->
                <header class="header">
                    <h1 class="header-title">Dashboard Overview</h1>
                    <div class="header-actions">
                        <div class="search-box">
                            <input type="text" placeholder="Search analytics, reports, users...">
                            <i class="fas fa-search"></i>
                        </div>
                        <div class="user-profile">
                            <div class="user-avatar">
                                <?php 
                                $profile_photo = $_SESSION['profile_photo'] ?? '';
                                if (!empty($profile_photo)) {
                                    echo '<img src="'.htmlspecialchars($profile_photo).'" alt="" style="width:100%;height:100%;border-radius:12px;object-fit:cover;" />';
                                } else {
                                    $name_parts = explode(' ', $_SESSION['user_name']);
                                    $initials = '';
                                    foreach ($name_parts as $part) { $initials .= strtoupper(substr($part, 0, 1)); }
                                    echo substr($initials, 0, 2);
                                }
                                ?>
                            </div>
                            <div class="user-info">
                                <div class="user-name"><?php echo $_SESSION['user_name']; ?></div>
                                <div class="user-role">Administrator</div>
                            </div>
                        </div>
                    </div>
                </header>

                <!-- Dashboard Content -->
                <div class="dashboard-content">
                    <!-- Welcome Section -->
                    <div class="welcome-section">
                        <h1>Welcome back, <?php echo explode(' ', $_SESSION['user_name'])[0]; ?>! 👋</h1>
                        <p>Here's what's happening with your system today. Last login: <?php echo date('F j, Y \a\t g:i A'); ?></p>
                    </div>

                    <!-- Main Dashboard Grid -->
                    <div class="dashboard-grid">
                        <!-- Main Column -->
                        <div class="main-column">
                            <!-- Statistics Grid -->
                            <div class="stats-grid">
                                <div class="stat-card users">
                                    <div class="stat-header">
                                        <div class="stat-title">Total Users</div>
                                        <div class="stat-icon">
                                            <i class="fas fa-users"></i>
                                        </div>
                                    </div>
                                    <div class="stat-value"><?php echo $total_users; ?></div>
                                    <div class="stat-change positive">+<?php echo $recent_users; ?> new this week</div>
                                </div>

                                <div class="stat-card growth">
                                    <div class="stat-header">
                                        <div class="stat-title">Monthly Growth</div>
                                        <div class="stat-icon">
                                            <i class="fas fa-chart-line"></i>
                                        </div>
                                    </div>
                                    <div class="stat-value"><?php echo $monthly_growth; ?>%</div>
                                    <div class="stat-change positive">+12% from last month</div>
                                </div>

                                <div class="stat-card engagement">
                                    <div class="stat-header">
                                        <div class="stat-title">User Engagement</div>
                                        <div class="stat-icon">
                                            <i class="fas fa-user-check"></i>
                                        </div>
                                    </div>
                                    <div class="stat-value"><?php echo $user_engagement; ?>%</div>
                                    <div class="stat-change">Active user rate</div>
                                </div>
                                <div class="stat-card documents">
                                    <div class="stat-header">
                                        <div class="stat-title">Documents</div>
                                        <div class="stat-icon">
                                            <i class="fas fa-file-alt"></i>
                                        </div>
                                    </div>
                                    <div class="stat-value"><?php echo $total_documents; ?></div>
                                    <div class="stat-change">Pending: <?php echo $pending_documents; ?></div>
                                </div>
                                <div class="stat-card messages">
                                    <div class="stat-header">
                                        <div class="stat-title">Messages</div>
                                        <div class="stat-icon">
                                            <i class="fas fa-comments"></i>
                                        </div>
                                    </div>
                                    <div class="stat-value"><?php echo $total_messages_all; ?></div>
                                    <div class="stat-change">Unread: <?php echo $unread_messages_all; ?> • Last 7d: <?php echo $messages_last_7; ?></div>
                                </div>
                            </div>

                            <!-- Charts Section -->
                            <div class="charts-section">
                                <div class="chart-container">
                                    <div class="chart-header">
                                        <h3 class="chart-title">User Growth Analytics</h3>
                                        <div class="chart-actions">
                                            <button class="chart-btn active">6M</button>
                                            <button class="chart-btn">1Y</button>
                                            <button class="chart-btn">All</button>
                                        </div>
                                    </div>
                                    <canvas id="userGrowthChart"></canvas>
                                </div>
                                <div class="chart-container">
                                    <div class="chart-header">
                                        <h3 class="chart-title">System Performance</h3>
                                    </div>
                                    <canvas id="performanceChart"></canvas>
                                </div>
                            </div>

                            <!-- Recent Activity -->
                            <div class="activity-section">
                                <div class="activity-header">
                                    <h3 class="activity-title">Recent User Activity</h3>
                                    <a href="#" class="view-all">View All</a>
                                </div>
                                <ul class="activity-list">
                                    <?php foreach($recent_users_list as $user): ?>
                                    <li class="activity-item">
                                        <div class="activity-info">
                                            <div class="activity-icon">
                                                <i class="fas fa-user-plus"></i>
                                            </div>
                                            <div class="activity-details">
                                                <div class="activity-main">
                                                    <?php 
                                                    if (isset($user['fullname'])) {
                                                        echo $user['fullname'];
                                                    } elseif (isset($user['name'])) {
                                                        echo $user['name'];
                                                    } elseif (isset($user['username'])) {
                                                        echo $user['username'];
                                                    } elseif (isset($user['display_name'])) {
                                                        echo $user['display_name'];
                                                    } elseif (isset($user['first_name'])) {
                                                        $last_name = isset($user['last_name']) ? ' ' . $user['last_name'] : '';
                                                        echo $user['first_name'] . $last_name;
                                                    } else {
                                                        echo $user['email'];
                                                    }
                                                    ?>
                                                </div>
                                                <div class="activity-sub"><?php echo $user['email']; ?></div>
                                            </div>
                                        </div>
                                        <div class="activity-time">
                                            <?php echo date('M j, g:i A', strtotime($user['created_at'])); ?>
                                        </div>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        </div>

                        <!-- Side Column -->
                        <div class="side-column">
                            <!-- Quick Stats -->
                            <div class="quick-stats">
                                <div class="quick-stat">
                                    <div class="value"><?php echo $total_documents; ?></div>
                                    <div class="label">Documents</div>
                                </div>
                                <div class="quick-stat">
                                    <div class="value"><?php echo $total_emails; ?></div>
                                    <div class="label">Emails Sent</div>
                                </div>
                                <div class="quick-stat">
                                    <div class="value"><?php echo $pending_documents; ?></div>
                                    <div class="label">Pending</div>
                                </div>
                                <div class="quick-stat">
                                    <div class="value"><?php echo $failed_emails; ?></div>
                                    <div class="label">Failed</div>
                                </div>
                                <div class="quick-stat">
                                    <div class="value"><?php echo $total_conversations; ?></div>
                                    <div class="label">Conversations</div>
                                </div>
                            </div>

                            <!-- System Alerts -->
                            <div class="activity-section">
                                <div class="activity-header">
                                    <h3 class="activity-title">System Alerts</h3>
                                    <a href="#" class="view-all">View All</a>
                                </div>
                                <ul class="activity-list">
                                    <li class="activity-item">
                                        <div class="activity-info">
                                            <div class="activity-icon" style="background: var(--gradient-success);">
                                                <i class="fas fa-check-circle"></i>
                                            </div>
                                            <div class="activity-details">
                                                <div class="activity-main">System Update Completed</div>
                                                <div class="activity-sub">All systems are running smoothly</div>
                                            </div>
                                        </div>
                                        <div class="activity-time">2 min ago</div>
                                    </li>
                                    <li class="activity-item">
                                        <div class="activity-info">
                                            <div class="activity-icon" style="background: var(--gradient-warning);">
                                                <i class="fas fa-exclamation-triangle"></i>
                                            </div>
                                            <div class="activity-details">
                                                <div class="activity-main">Backup Scheduled</div>
                                                <div class="activity-sub">Weekly backup starts in 2 hours</div>
                                            </div>
                                        </div>
                                        <div class="activity-time">1 hour ago</div>
                                    </li>
                                    <li class="activity-item">
                                        <div class="activity-info">
                                            <div class="activity-icon" style="background: var(--gradient-primary);">
                                                <i class="fas fa-info-circle"></i>
                                            </div>
                                            <div class="activity-details">
                                                <div class="activity-main">New Feature Available</div>
                                                <div class="activity-sub">Advanced analytics now live</div>
                                            </div>
                                        </div>
                                        <div class="activity-time">4 hours ago</div>
                                    </li>
                                    <li class="activity-item">
                                        <div class="activity-info">
                                            <div class="activity-icon" style="background: var(--gradient-danger);">
                                                <i class="fas fa-bug"></i>
                                            </div>
                                            <div class="activity-details">
                                                <div class="activity-main">Performance Issue</div>
                                                <div class="activity-sub">High load on database server</div>
                                            </div>
                                        </div>
                                        <div class="activity-time">6 hours ago</div>
                                    </li>
                                </ul>
                            </div>

                            <!-- Recent Documents -->
                            <?php if (!empty($recent_documents)): ?>
                            <div class="activity-section">
                                <div class="activity-header">
                                    <h3 class="activity-title">Recent Documents</h3>
                                    <a href="#" class="view-all">View All</a>
                                </div>
                                <ul class="activity-list">
                                    <?php foreach($recent_documents as $doc): ?>
                                    <li class="activity-item">
                                        <div class="activity-info">
                                            <div class="activity-icon" style="background: var(--gradient-warning);">
                                                <i class="fas fa-file"></i>
                                            </div>
                                            <div class="activity-details">
                                                <div class="activity-main"><?php echo isset($doc['doc_number']) ? $doc['doc_number'] : ''; ?> (<?php echo $doc['doc_type']; ?>)</div>
                                                <div class="activity-sub"><span class="status-badge status-<?php echo $doc['status']; ?>"><?php echo $doc['status']; ?></span></div>
                                            </div>
                                        </div>
                                        <div class="activity-time">
                                            <?php echo date('M j', strtotime($doc['created_at'])); ?>
                                        </div>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                            <?php endif; ?>

                            <?php if (!empty($recent_messages)): ?>
                            <div class="activity-section">
                                <div class="activity-header">
                                    <h3 class="activity-title">Recent Messages</h3>
                                    <a href="#" class="view-all">View All</a>
                                </div>
                                <ul class="activity-list">
                                    <?php foreach($recent_messages as $m): ?>
                                    <li class="activity-item">
                                        <div class="activity-info">
                                            <div class="activity-icon" style="background: var(--gradient-primary);">
                                                <i class="fas fa-comment-dots"></i>
                                            </div>
                                            <div class="activity-details">
                                                <div class="activity-main"><?php echo htmlspecialchars($m['sender_name']); ?></div>
                                                <div class="activity-sub"><?php echo htmlspecialchars(mb_strimwidth($m['message'], 0, 60, '...')); ?></div>
                                            </div>
                                        </div>
                                        <div class="activity-time"><?php echo date('M j, g:i A', strtotime($m['created_at'])); ?></div>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <script>
            // User Growth Chart
            const growthCtx = document.getElementById('userGrowthChart').getContext('2d');
            new Chart(growthCtx, {
                type: 'line',
                data: {
                    labels: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun'],
                    datasets: [{
                        label: 'New Users',
                        data: [15, 22, 18, 25, 30, 28],
                        borderColor: '#6366f1',
                        backgroundColor: 'rgba(99, 102, 241, 0.1)',
                        borderWidth: 3,
                        fill: true,
                        tension: 0.4
                    }, {
                        label: 'Active Users',
                        data: [12, 18, 15, 20, 25, 23],
                        borderColor: '#10b981',
                        backgroundColor: 'rgba(16, 185, 129, 0.1)',
                        borderWidth: 3,
                        fill: true,
                        tension: 0.4
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'top',
                            labels: {
                                color: '#64748b',
                                font: {
                                    weight: '600'
                                }
                            }
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            grid: {
                                drawBorder: false
                            },
                            ticks: {
                                color: '#64748b'
                            }
                        },
                        x: {
                            grid: {
                                display: false
                            },
                            ticks: {
                                color: '#64748b'
                            }
                        }
                    }
                }
            });

            // Performance Chart
            const performanceCtx = document.getElementById('performanceChart').getContext('2d');
            new Chart(performanceCtx, {
                type: 'doughnut',
                data: {
                    labels: ['Optimal', 'Good', 'Needs Attention'],
                    datasets: [{
                        data: [70, 20, 10],
                        backgroundColor: [
                            '#10b981',
                            '#f59e0b',
                            '#ef4444'
                        ],
                        borderWidth: 0
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '70%',
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: {
                                color: '#64748b',
                                font: {
                                    weight: '600'
                                }
                            }
                        }
                    }
                }
            });
        </script>
    <?php endif; ?>
</body>
</html>
