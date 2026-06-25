<?php
require_once 'db_config.php';
session_start();
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.html');
    exit;
}

$session_id = $_SESSION['user_id'] ?? '';
$session_email = $_SESSION['email'] ?? '';
$session_name = $_SESSION['full_name'] ?? 'User';
$user = [
    'id' => '',
    'full_name' => $session_name,
    'email' => $session_email,
    'profile_photo' => ''
];

try {
    // Ensure profile_photo column exists
    $colCheck = $conn->query("SHOW COLUMNS FROM users LIKE 'profile_photo'");
    if (!$colCheck || $colCheck->num_rows === 0) {
        $conn->query("ALTER TABLE users ADD COLUMN profile_photo VARCHAR(255) NULL AFTER password");
    }

    $idInt = is_numeric($session_id) ? intval($session_id) : 0;
    if ($stmt = $conn->prepare("SELECT id, full_name, email, profile_photo FROM users WHERE id = ? OR user_id = ? OR email = ? LIMIT 1")) {
        $stmt->bind_param("iss", $idInt, $session_id, $session_email);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res && $row = $res->fetch_assoc()) {
            $user['id'] = $row['id'] ?? '';
            $user['full_name'] = $row['full_name'] ?? $session_name;
            $user['email'] = $row['email'] ?? $session_email;
            $user['profile_photo'] = $row['profile_photo'] ?? '';
        }
        $stmt->close();
    }
} catch (Exception $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['profile_photo'])) {
    $file = $_FILES['profile_photo'];
    if ($file['error'] === UPLOAD_ERR_OK) {
        $allowed = ['image/jpeg','image/png','image/gif','image/webp'];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        $sizeOk = $file['size'] <= 3 * 1024 * 1024;
        if (in_array($mime, $allowed) && $sizeOk) {
            $ext = pathinfo($file['name'], PATHINFO_EXTENSION);
            $safeExt = strtolower($ext);
            if (!in_array($safeExt, ['jpg','jpeg','png','gif','webp'])) { $safeExt = 'jpg'; }
            $dir = __DIR__ . '/uploads/profile_photos';
            if (!is_dir($dir)) { mkdir($dir, 0777, true); }
            $base = $user['id'] ? $user['id'] : preg_replace('/[^a-zA-Z0-9]/','', (string)$session_id);
            $name = $base . '_' . time() . '.' . $safeExt;
            $path = $dir . '/' . $name;
            if (move_uploaded_file($file['tmp_name'], $path)) {
                $rel = 'uploads/profile_photos/' . $name;
                if ($stmt = $conn->prepare("UPDATE users SET profile_photo = ? WHERE id = ? OR user_id = ? OR email = ?")) {
                    $stmt->bind_param("siss", $rel, $idInt, $session_id, $session_email);
                    $stmt->execute();
                    $stmt->close();
                }
                $user['profile_photo'] = $rel;
                $_SESSION['profile_photo'] = $rel;
            }
        }
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Profile</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
:root { --primary:#6366f1; --dark:#1e293b; --light:#f8fafc; --gray:#94a3b8; --accent:#ef4444; --sidebar-width:280px; --header-height:65px; --radius:14px; }
* { box-sizing:border-box; margin:0; padding:0; font-family: Inter, Segoe UI, Tahoma, sans-serif; }
body { background: linear-gradient(135deg,#f8fafc,#eef2ff); color: var(--dark); min-height:100vh; }
.sidebar { position:fixed; top:0; left:0; width:var(--sidebar-width); height:100vh; background:#fff; border-right:1px solid #e5e7eb; box-shadow: 0 8px 24px rgba(0,0,0,.08); padding:16px 0; z-index:1001; }
.logo { display:flex; align-items:center; gap:10px; padding:0 24px 16px; border-bottom:1px solid #e5e7eb; }
.logo-icon { width:36px; height:36px; border-radius:10px; display:flex; align-items:center; justify-content:center; background:rgba(99,102,241,.12); color:#4f46e5; font-weight:700; }
.logo-text { font-weight:700; }
.nav { list-style:none; padding:8px 10px; }
.nav a { display:flex; align-items:center; gap:10px; padding:10px 14px; margin:6px 12px; border:1px solid #e5e7eb; border-radius:12px; background:#fff; color:var(--dark); text-decoration:none; font-weight:600; box-shadow:0 2px 10px rgba(0,0,0,.06); }
.nav a .icon { width:28px; height:28px; display:flex; align-items:center; justify-content:center; border-radius:8px; background:rgba(99,102,241,.12); color:#4f46e5; }
.header { position:fixed; top:0; left:var(--sidebar-width); right:0; height:var(--header-height); background:#fff; border-bottom:1px solid #e5e7eb; box-shadow:0 3px 12px rgba(0,0,0,.06); display:flex; align-items:center; justify-content:space-between; padding:0 32px; z-index:1000; }
.header-left h1 { font-size:1.4rem; font-weight:700; color:#6366f1; }
.header-right { display:flex; align-items:center; gap:14px; }
.avatar { width:36px; height:36px; border-radius:50%; display:flex; align-items:center; justify-content:center; background:linear-gradient(135deg,#6366f1,#818cf8); color:#fff; font-weight:700; border:2px solid #fff; box-shadow:0 4px 12px rgba(0,0,0,.12); }
.logout { background:linear-gradient(135deg,#ef4444,#f87171); color:#fff; border:none; padding:8px 12px; border-radius:10px; font-weight:600; cursor:pointer; display:flex; align-items:center; gap:8px; }
.main { margin-left:var(--sidebar-width); margin-top:var(--header-height); padding:32px; }
.card { max-width:720px; background:#fff; border:1px solid #e5e7eb; border-radius:16px; box-shadow:0 6px 18px rgba(0,0,0,.08); padding:24px; }
.card-title { display:flex; align-items:center; gap:12px; font-weight:800; font-size:1.3rem; color:var(--dark); }
.fields { margin-top:16px; display:grid; grid-template-columns:1fr 1fr; gap:16px; }
.field { background:#f9fafb; border:1px solid #e5e7eb; border-radius:12px; padding:14px; }
.label { font-size:.75rem; color:var(--gray); font-weight:600; text-transform:uppercase; letter-spacing:.4px; margin-bottom:6px; }
.value { font-size:1rem; font-weight:600; color:var(--dark); }
.actions { margin-top:20px; display:flex; gap:12px; }
.btn { border:none; border-radius:10px; padding:10px 14px; font-weight:600; cursor:pointer; }
.btn.primary { background:linear-gradient(135deg,#6366f1,#4f46e5); color:#fff; }
.btn.secondary { background:#fff; border:1px solid #e5e7eb; color:var(--dark); }
@media (max-width: 768px){ .sidebar{transform:translateX(-100%);} .header{left:0;padding:0 24px;} .main{margin-left:0;padding:24px;} .fields{grid-template-columns:1fr;} }
</style>
</head>
<body>
<div class="sidebar">
    <div class="logo">
        <div class="logo-icon">GID</div>
        <div class="logo-text">GovID Tracker</div>
    </div>
    <ul class="nav">
        <li><a href="dashboard.php"><span class="icon"><i class="fas fa-home"></i></span>Dashboard</a></li>
        <li><a href="profile.php" class="active"><span class="icon"><i class="fas fa-user"></i></span>Profile</a></li>
        <li><a href="chat.php"><span class="icon"><i class="fas fa-comments"></i></span>Messages</a></li>
    </ul>
</div>

<header class="header">
    <div class="header-left"><h1>Profile</h1></div>
    <div class="header-right">
        <div class="avatar"><?php if(!empty($user['profile_photo'])){ ?><img src="<?php echo htmlspecialchars($user['profile_photo']); ?>" alt="" style="width:100%;height:100%;border-radius:50%;object-fit:cover;" /><?php } else { echo strtoupper(substr($user['full_name'],0,1)); } ?></div>
        <form action="logout.php" method="POST"><button class="logout"><i class="fas fa-sign-out-alt"></i>Logout</button></form>
    </div>
</header>

<main class="main">
    <div class="card">
        <div class="card-title"><i class="fas fa-user-circle" style="color:#6366f1"></i>Profile Details</div>
        <div class="fields">
            <div class="field">
                <div class="label">Full Name</div>
                <div class="value"><?php echo htmlspecialchars($user['full_name']); ?></div>
            </div>
            <div class="field">
                <div class="label">Email</div>
                <div class="value"><?php echo htmlspecialchars($user['email']); ?></div>
            </div>
            <div class="field">
                <div class="label">User ID</div>
                <div class="value"><?php echo htmlspecialchars($user['id']); ?></div>
            </div>
            <div class="field">
                <div class="label">Profile Photo</div>
                <div class="value"><?php if(!empty($user['profile_photo'])){ ?><img src="<?php echo htmlspecialchars($user['profile_photo']); ?>" alt="" style="width:64px;height:64px;border-radius:50%;object-fit:cover;" /><?php } else { echo 'Not set'; } ?></div>
            </div>
        </div>
        <div class="actions">
            <form action="profile.php" method="POST" enctype="multipart/form-data">
                <input type="file" name="profile_photo" accept="image/*" required />
                <button class="btn primary" type="submit">Upload Photo</button>
            </form>
            <a class="btn secondary" href="dashboard.php">Back to Dashboard</a>
        </div>
    </div>
</main>
</body>
</html>
