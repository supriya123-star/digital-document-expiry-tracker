<?php
require_once 'db_config.php';
session_start();

// ✅ Check if logged in
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.html');
    exit;
}

$user_name = $_SESSION['full_name'] ?? 'User';
$session_user_id = $_SESSION['user_id'] ?? '';
$profile_photo = $_SESSION['profile_photo'] ?? '';

// ✅ Validate and get correct user_id
function getValidUserId($conn, $session_user_id) {
    $stmt = $conn->prepare("SELECT user_id FROM users WHERE user_id = ? OR email = ? OR full_name = ?");
    $stmt->bind_param("sss", $session_user_id, $session_user_id, $session_user_id);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res->num_rows > 0) return $res->fetch_assoc()['user_id'];
    throw new Exception("User not found. Please log in again.");
}

try {
    $user_id = getValidUserId($conn, $session_user_id);
} catch (Exception $e) {
    die("<h3 style='color:red;text-align:center;'>❌ " . htmlspecialchars($e->getMessage()) . "</h3>");
}

// ✅ OCR processing function
function processPassportWithOCR($file_path, $file_type) {
    $apiKey = 'K82674397388957';
    $payload = [
        'apikey' => $apiKey,
        'language' => 'eng',
        'isOverlayRequired' => 'false',
        'OCREngine' => '2',
        'scale' => 'true'
    ];

    $payload['file'] = new CURLFile($file_path, $file_type);
    $ch = curl_init('https://api.ocr.space/parse/image');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => false
    ]);
    $response = curl_exec($ch);
    if (curl_errno($ch)) throw new Exception('OCR API Error: ' . curl_error($ch));
    curl_close($ch);

    $result = json_decode($response, true);
    if (!isset($result['ParsedResults'][0]['ParsedText'])) throw new Exception('OCR failed.');
    return parsePassportText($result['ParsedResults'][0]['ParsedText']);
}

// ✅ Parse text to extract passport details
function parsePassportText($text) {
    $data = [
        'passport_number' => '',
        'full_name' => '',
        'nationality' => '',
        'date_of_birth' => '',
        'issue_date' => '',
        'expiry_date' => ''
    ];

    $text = strtoupper($text);
    $text = preg_replace('/\s+/', ' ', $text);

    // Passport number pattern (common in Indian passports)
    if (preg_match('/[A-Z]\d{7}/', $text, $m)) $data['passport_number'] = $m[0];

    // Extract DOB
    if (preg_match('/\d{2}\/\d{2}\/\d{4}/', $text, $m)) {
        $data['date_of_birth'] = date('Y-m-d', strtotime(str_replace('/', '-', $m[0])));
    }

    // Issue Date
    if (preg_match('/ISSUE[^\d]*(\d{2}\/\d{2}\/\d{4})/', $text, $m)) {
        $data['issue_date'] = date('Y-m-d', strtotime(str_replace('/', '-', $m[1])));
    }

    // Expiry Date
    if (preg_match('/EXPIRY[^\d]*(\d{2}\/\d{2}\/\d{4})/', $text, $m)) {
        $data['expiry_date'] = date('Y-m-d', strtotime(str_replace('/', '-', $m[1])));
    }

    // Nationality
    if (preg_match('/NATIONALITY[:\s]*([A-Z]+)/', $text, $m)) $data['nationality'] = $m[1];

    // Attempt to extract name (based on placement)
    $lines = explode("\n", $text);
    $lines = array_map('trim', array_filter($lines));
    if (count($lines) >= 2) {
        $data['full_name'] = $lines[0]; // crude approximation
    }

    return $data;
}

// ✅ Handle form submission
$upload_success = false;
$error_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $file = $_FILES['document_file'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK) throw new Exception('Please upload a valid passport file.');

        $file_type = mime_content_type($file['tmp_name']);
        $allowed = ['image/jpeg','image/png','application/pdf'];
        if (!in_array($file_type, $allowed)) throw new Exception('Invalid file type.');
        if ($file['size'] > 5 * 1024 * 1024) throw new Exception('File too large (max 5MB).');

        $upload_dir = 'uploads/passport/';
        if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);

        $filename = 'passport_' . $user_id . '_' . time() . '.' . pathinfo($file['name'], PATHINFO_EXTENSION);
        $file_path = $upload_dir . $filename;
        move_uploaded_file($file['tmp_name'], $file_path);

        // OCR process
        $ocr_data = processPassportWithOCR($file_path, $file_type);

        // Fallback to form data
        $passport_number = $_POST['passport_number'] ?: ($ocr_data['passport_number'] ?? '');
        $full_name = $_POST['full_name'] ?: ($ocr_data['full_name'] ?? '');
        $nationality = $_POST['nationality'] ?: ($ocr_data['nationality'] ?? '');
        $dob = $_POST['date_of_birth'] ?: ($ocr_data['date_of_birth'] ?? '');
        $issue_date = $_POST['issue_date'] ?: ($ocr_data['issue_date'] ?? '');
        $expiry_date = $_POST['expiry_date'] ?: ($ocr_data['expiry_date'] ?? '');
        $doc_name = $_POST['document_name'] ?? 'Passport';

        if (empty($passport_number)) throw new Exception('Passport number not found.');
        if (empty($full_name)) throw new Exception('Full name is required.');

        // Prevent duplicate uploads
        $check = $conn->prepare("SELECT id FROM passport WHERE user_id = ? AND passport_number = ?");
        $check->bind_param("ss", $user_id, $passport_number);
        $check->execute();
        if ($check->get_result()->num_rows > 0) throw new Exception('This passport is already uploaded.');
        $check->close();

        // Save record
        $stmt = $conn->prepare("INSERT INTO passport 
        (user_id, passport_number, full_name, nationality, date_of_birth, issue_date, expiry_date, file_path, document_name, ocr_data, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'verified')");
        $ocr_json = json_encode($ocr_data);
        $stmt->bind_param("ssssssssss", $user_id, $passport_number, $full_name, $nationality, $dob, $issue_date, $expiry_date, $file_path, $doc_name, $ocr_json);
        $stmt->execute();
        $stmt->close();

        $upload_success = true;
    } catch (Exception $e) {
        $error_message = $e->getMessage();
    }
}
$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Upload Passport - GovID Tracker</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
body{font-family:Arial,Helvetica,sans-serif;background:#f4f6f9;margin:0;padding:0}
.container{max-width:800px;margin:80px auto;background:#fff;padding:30px;border-radius:10px;box-shadow:0 0 10px rgba(0,0,0,0.1)}
h2{text-align:center;color:#1a4f8c}
.alert{padding:15px;border-radius:6px;margin-bottom:20px}
.alert-success{background:#e8f5e8;color:#155724;border:1px solid #c3e6cb}
.alert-error{background:#fee;color:#721c24;border:1px solid #f5c6cb}
label{font-weight:bold;margin-top:10px;display:block}
input,textarea,select{width:100%;padding:10px;margin-top:5px;margin-bottom:15px;border:1px solid #ddd;border-radius:6px}
button{background:#1a4f8c;color:white;border:none;padding:10px 20px;border-radius:6px;cursor:pointer}
button:hover{background:#0d3a6c}
.header-bar{display:flex;justify-content:space-between;align-items:center;background:#1a4f8c;color:white;padding:10px 20px;}
.header-bar h1{font-size:1.2rem;margin:0}
.header-actions button{background:white;color:#1a4f8c;padding:8px 15px;margin-left:10px;border:none;border-radius:5px;cursor:pointer}
.header-actions button:hover{background:#e74c3c;color:white}
</style>
</head>
<body>
<div class="header-bar">
    <h1><i class="fas fa-passport"></i> Upload Passport</h1>
    <div class="header-actions" style="display:flex;align-items:center;gap:10px;">
        <div style="width:36px;height:36px;border-radius:50%;overflow:hidden;background:#fff;color:#1a4f8c;font-weight:700;display:flex;align-items:center;justify-content:center;">
            <?php if (!empty($profile_photo)) { ?>
                <img src="<?= htmlspecialchars($profile_photo); ?>" alt="" style="width:100%;height:100%;object-fit:cover;" />
            <?php } else { echo strtoupper(substr($user_name,0,1)); } ?>
        </div>
        <button onclick="window.location.href='passport.php'"><i class="fas fa-arrow-left"></i> Back</button>
        <form action="logout.php" method="POST" style="display:inline;">
            <button type="submit"><i class="fas fa-sign-out-alt"></i> Logout</button>
        </form>
    </div>
</div>

<div class="container">
<h2>Upload Passport</h2>

<?php if ($upload_success): ?>
<div class="alert alert-success">✅ Passport uploaded successfully!</div>
<?php elseif (!empty($error_message)): ?>
<div class="alert alert-error">❌ <?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<form method="POST" enctype="multipart/form-data">
    <label>Passport Number *</label>
    <input type="text" name="passport_number" maxlength="9" placeholder="A1234567" required>

    <label>Full Name *</label>
    <input type="text" name="full_name" required>

    <label>Nationality</label>
    <input type="text" name="nationality" placeholder="INDIAN">

    <label>Date of Birth</label>
    <input type="date" name="date_of_birth">

    <label>Issue Date</label>
    <input type="date" name="issue_date">

    <label>Expiry Date</label>
    <input type="date" name="expiry_date">

    <label>Upload Passport File *</label>
    <input type="file" name="document_file" accept=".jpg,.jpeg,.png,.pdf" required>
    <input type="hidden" name="document_name" value="Passport">

    <button type="submit"><i class="fas fa-upload"></i> Upload</button>
</form>
</div>
</body>
</html>
