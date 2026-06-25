<?php
// aadhaar.php
require_once 'db_config.php';

session_start();
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.html');
    exit;
}

$user_name = $_SESSION['full_name'] ?? 'User';
$user_id = $_SESSION['user_id'] ?? '';
$profile_photo = $_SESSION['profile_photo'] ?? '';

$aadhaar_documents = [];
$total_aadhaar_count = 0;
$verified_count = 0;
$pending_count = 0;
$rejected_count = 0;

try {
    $count_stmt = $conn->prepare("SELECT COUNT(*) as count FROM aadhaar WHERE user_id = ?");
    $count_stmt->bind_param("s", $user_id);
    $count_stmt->execute();
    $result = $count_stmt->get_result();
    $total_aadhaar_count = $result->fetch_assoc()['count'] ?? 0;
    $count_stmt->close();

    $status_stmt = $conn->prepare("SELECT status, COUNT(*) as count FROM aadhaar WHERE user_id = ? GROUP BY status");
    $status_stmt->bind_param("s", $user_id);
    $status_stmt->execute();
    $status_result = $status_stmt->get_result();
    
    while ($row = $status_result->fetch_assoc()) {
        if ($row['status'] === 'verified') $verified_count = $row['count'];
        if ($row['status'] === 'pending') $pending_count = $row['count'];
        if ($row['status'] === 'rejected') $rejected_count = $row['count'];
    }
    $status_stmt->close();

    $stmt = $conn->prepare("SELECT id, aadhaar_number, full_name, date_of_birth, gender, file_path, document_name, status, created_at 
                            FROM aadhaar WHERE user_id = ? ORDER BY created_at DESC");
    $stmt->bind_param("s", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $aadhaar_documents[] = $row;
    }
    $stmt->close();
} catch (Exception $e) {
    error_log("Error fetching Aadhaar documents: " . $e->getMessage());
    $error_message = "Unable to load documents. Please try again later.";
}
$conn->close();

// ✅ Renewal Logic - Show reminder at 17 years 9 months (3 months before 18th birthday)
function getRenewalInfo($dob) {
    if (!$dob) return null;
    
    try {
        $birthDate = new DateTime($dob);
        $today = new DateTime();
        
        // Calculate 17 years 9 months date
        $seventeenYearsNineMonths = (clone $birthDate)->modify('+17 years +9 months');
        
        // Calculate 18th birthday
        $eighteenthBirthday = (clone $birthDate)->modify('+18 years');
        
        // Check if today is at or after 17 years 9 months but before 18th birthday
        if ($today >= $seventeenYearsNineMonths && $today < $eighteenthBirthday) {
            $days_remaining = (int)$today->diff($eighteenthBirthday)->format('%r%a');
            return [
                'status' => 'approaching', 
                'days' => $days_remaining, 
                'renew_date' => $eighteenthBirthday->format('Y-m-d'),
                'message' => 'Renewal required at age 18',
                'current_age' => '17 years 9 months'
            ];
        }
    } catch (Exception $e) {
        error_log("Error calculating renewal info: " . $e->getMessage());
    }
    
    return null;
}

// ✅ Renewal reminder list - Only documents needing renewal
$renewal_docs = [];
foreach ($aadhaar_documents as $doc) {
    $info = getRenewalInfo($doc['date_of_birth']);
    if ($info) {
        $renewal_docs[] = array_merge($doc, $info);
    }
}

// Calculate upcoming renewals (within next 6 months)
$upcoming_renewals = [];
foreach ($aadhaar_documents as $doc) {
    if ($doc['date_of_birth']) {
        try {
            $birthDate = new DateTime($doc['date_of_birth']);
            $eighteenthBirthday = (clone $birthDate)->modify('+18 years');
            $today = new DateTime();
            $sixMonthsFromNow = (clone $today)->modify('+6 months');
            
            if ($eighteenthBirthday > $today && $eighteenthBirthday <= $sixMonthsFromNow) {
                $days_remaining = (int)$today->diff($eighteenthBirthday)->format('%r%a');
                $upcoming_renewals[] = array_merge($doc, [
                    'renew_date' => $eighteenthBirthday->format('Y-m-d'),
                    'days_remaining' => $days_remaining,
                    'type' => 'upcoming'
                ]);
            }
        } catch (Exception $e) {
            error_log("Error calculating upcoming renewal: " . $e->getMessage());
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Upload Aadhaar - GovID Tracker</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<script src="https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js"></script>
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
    --warning: #f39c12;
    --info: #3498db;
    --light: #f8f9fa;
    --dark: #2d3748;
    --gray: #718096;
    --light-gray: #e9ecef;
    --sidebar-width: 280px;
    --sidebar-collapsed: 70px;
    --header-height: 65px;
    --shadow: 0 3px 15px rgba(0, 0, 0, 0.08);
    --shadow-lg: 0 8px 25px rgba(0, 0, 0, 0.12);
    --border-radius: 12px;
    --border-radius-sm: 8px;
    --transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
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
    min-height: 100vh;
}

/* Header Styles */
.header {
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    height: var(--header-height);
    background: rgba(255, 255, 255, 0.95);
    box-shadow: var(--shadow);
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 2rem;
    z-index: 1000;
    backdrop-filter: blur(15px);
    border-bottom: 1px solid rgba(255, 255, 255, 0.9);
}

.header-left {
    display: flex;
    align-items: center;
    gap: 1rem;
}

.header-left h1 {
    font-size: 1.4rem;
    font-weight: 700;
    color: var(--primary);
    background: linear-gradient(135deg, var(--primary), var(--primary-light));
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
    background-clip: text;
}

.header-right {
    display: flex;
    align-items: center;
    gap: 1.2rem;
}

.user-info {
    display: flex;
    align-items: center;
    gap: 1rem;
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

.back-btn {
    background: var(--primary);
    color: white;
    border: none;
    padding: 0.6rem 1.2rem;
    border-radius: var(--border-radius-sm);
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 0.5rem;
    transition: var(--transition);
    font-weight: 500;
    font-size: 0.85rem;
    text-decoration: none;
}

.back-btn:hover {
    background: var(--primary-dark);
    transform: translateY(-2px);
}

/* Main Content */
.main-content {
    margin-top: var(--header-height);
    padding: 2rem;
    min-height: calc(100vh - var(--header-height));
    display: flex;
    justify-content: center;
    align-items: flex-start;
}

.container {
    background: white;
    border-radius: var(--border-radius);
    padding: 2.5rem;
    box-shadow: var(--shadow-lg);
    width: 100%;
    max-width: 800px;
    position: relative;
    overflow: hidden;
}

.container::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 4px;
    background: linear-gradient(90deg, var(--primary), var(--secondary));
}

.page-header {
    text-align: center;
    margin-bottom: 2rem;
}

.page-title {
    font-size: 2rem;
    font-weight: 800;
    color: var(--dark);
    margin-bottom: 0.5rem;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 1rem;
}

.page-subtitle {
    color: var(--gray);
    font-size: 1rem;
}

/* Option Cards */
.options-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 2rem;
    margin-bottom: 2rem;
}

.option-card {
    background: var(--light);
    border: 2px solid var(--light-gray);
    border-radius: var(--border-radius);
    padding: 2rem;
    text-align: center;
    cursor: pointer;
    transition: var(--transition);
    position: relative;
    overflow: hidden;
}

.option-card:hover {
    transform: translateY(-5px);
    border-color: var(--primary-light);
    box-shadow: var(--shadow-lg);
}

.option-card.active {
    border-color: var(--primary);
    background: var(--primary-ultralight);
}

.option-icon {
    width: 70px;
    height: 70px;
    background: var(--primary);
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 auto 1.5rem;
    color: white;
    font-size: 1.8rem;
    transition: var(--transition);
}

.option-card:hover .option-icon {
    transform: scale(1.1);
}

.option-card.manual .option-icon {
    background: var(--info);
}

.option-title {
    font-size: 1.3rem;
    font-weight: 700;
    color: var(--dark);
    margin-bottom: 0.5rem;
}

.option-description {
    color: var(--gray);
    font-size: 0.9rem;
    line-height: 1.5;
}

/* Form Styles */
.form-section {
    display: none;
    animation: fadeIn 0.5s ease;
}

.form-section.active {
    display: block;
}

@keyframes fadeIn {
    from { opacity: 0; transform: translateY(20px); }
    to { opacity: 1; transform: translateY(0); }
}

.upload-area {
    border: 2px dashed var(--light-gray);
    border-radius: var(--border-radius);
    padding: 3rem 2rem;
    text-align: center;
    margin-bottom: 2rem;
    transition: var(--transition);
    background: var(--light);
}

.upload-area:hover {
    border-color: var(--primary-light);
    background: var(--primary-ultralight);
}

.upload-area.dragover {
    border-color: var(--primary);
    background: var(--primary-ultralight);
}

.upload-icon {
    font-size: 3rem;
    color: var(--primary);
    margin-bottom: 1rem;
}

.upload-text {
    margin-bottom: 1.5rem;
}

.upload-text h3 {
    color: var(--dark);
    margin-bottom: 0.5rem;
}

.upload-text p {
    color: var(--gray);
    font-size: 0.9rem;
}

.file-input {
    display: none;
}

.upload-btn {
    background: var(--primary);
    color: white;
    border: none;
    padding: 0.8rem 2rem;
    border-radius: var(--border-radius-sm);
    cursor: pointer;
    font-weight: 600;
    transition: var(--transition);
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
}

.upload-btn:hover {
    background: var(--primary-dark);
    transform: translateY(-2px);
}

.upload-btn:disabled {
    background: var(--gray);
    cursor: not-allowed;
    transform: none;
}

.file-info {
    margin-top: 1rem;
    padding: 1rem;
    background: var(--light);
    border-radius: var(--border-radius-sm);
    display: none;
}

.file-info.show {
    display: block;
}

.file-name {
    font-weight: 600;
    color: var(--dark);
}

.file-size {
    color: var(--gray);
    font-size: 0.85rem;
}

/* Form Styles */
.form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 1.5rem;
}

.form-group {
    margin-bottom: 1.5rem;
}

.form-group.full-width {
    grid-column: 1 / -1;
}

.form-label {
    display: block;
    font-weight: 600;
    color: var(--dark);
    margin-bottom: 0.5rem;
}

.form-input, .form-select, .form-textarea {
    width: 100%;
    padding: 0.8rem 1rem;
    border: 1px solid var(--light-gray);
    border-radius: var(--border-radius-sm);
    font-size: 0.9rem;
    transition: var(--transition);
    background: white;
}

.form-input:focus, .form-select:focus, .form-textarea:focus {
    outline: none;
    border-color: var(--primary-light);
    box-shadow: 0 0 0 3px rgba(74, 144, 226, 0.1);
}

.form-textarea {
    resize: vertical;
    min-height: 100px;
}

/* Loading and Status */
.loading {
    text-align: center;
    padding: 2rem;
    display: none;
}

.loading-spinner {
    width: 40px;
    height: 40px;
    border: 4px solid var(--light-gray);
    border-top: 4px solid var(--primary);
    border-radius: 50%;
    animation: spin 1s linear infinite;
    margin: 0 auto 1rem;
}

@keyframes spin {
    0% { transform: rotate(0deg); }
    100% { transform: rotate(360deg); }
}

.ocr-preview {
    background: var(--light);
    border-radius: var(--border-radius-sm);
    padding: 1.5rem;
    margin-top: 1.5rem;
    display: none;
}

.ocr-preview.show {
    display: block;
}

.ocr-preview h4 {
    color: var(--dark);
    margin-bottom: 1rem;
    display: flex;
    align-items: center;
    gap: 0.5rem;
}

.ocr-text {
    white-space: pre-wrap;
    background: white;
    padding: 1rem;
    border-radius: 8px;
    border: 1px solid var(--light-gray);
    max-height: 200px;
    overflow-y: auto;
    font-family: monospace;
    font-size: 0.8rem;
    line-height: 1.4;
}

/* Action Buttons */
.form-actions {
    display: flex;
    gap: 1rem;
    justify-content: flex-end;
    margin-top: 2rem;
    padding-top: 2rem;
    border-top: 1px solid var(--light-gray);
}

.btn {
    padding: 0.8rem 2rem;
    border: none;
    border-radius: var(--border-radius-sm);
    font-weight: 600;
    cursor: pointer;
    transition: var(--transition);
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    text-decoration: none;
    font-size: 0.9rem;
}

.btn-primary {
    background: var(--primary);
    color: white;
}

.btn-primary:hover {
    background: var(--primary-dark);
    transform: translateY(-2px);
}

.btn-secondary {
    background: white;
    color: var(--dark);
    border: 1px solid var(--light-gray);
}

.btn-secondary:hover {
    background: var(--light);
    transform: translateY(-2px);
}

.btn-success {
    background: var(--secondary);
    color: white;
}

.btn-success:hover {
    background: var(--secondary-dark);
    transform: translateY(-2px);
}

.btn:disabled {
    opacity: 0.6;
    cursor: not-allowed;
    transform: none;
}

/* Alert Messages */
.alert {
    padding: 1rem 1.5rem;
    border-radius: var(--border-radius-sm);
    margin-bottom: 1.5rem;
    font-weight: 500;
    display: flex;
    align-items: center;
    gap: 0.75rem;
    animation: slideIn 0.3s ease;
}

@keyframes slideIn {
    from { opacity: 0; transform: translateY(-10px); }
    to { opacity: 1; transform: translateY(0); }
}

.alert-error {
    background: #f8d7da;
    color: #721c24;
    border: 1px solid #f5c6cb;
}

.alert-success {
    background: #e8f5e8;
    color: #155724;
    border: 1px solid #c3e6cb;
}

.alert-warning {
    background: #fff3cd;
    color: #856404;
    border: 1px solid #ffeaa7;
}

/* Responsive Design */
@media (max-width: 768px) {
    .header {
        padding: 0 1rem;
    }
    
    .main-content {
        padding: 1rem;
    }
    
    .container {
        padding: 1.5rem;
    }
    
    .options-grid {
        grid-template-columns: 1fr;
        gap: 1rem;
    }
    
    .form-grid {
        grid-template-columns: 1fr;
    }
    
    .form-actions {
        flex-direction: column;
    }
    
    .btn {
        width: 100%;
        justify-content: center;
    }
    
    .user-details {
        display: none;
    }
}

@media (max-width: 480px) {
    .page-title {
        font-size: 1.5rem;
    }
    
    .upload-area {
        padding: 2rem 1rem;
    }
    
    .option-card {
        padding: 1.5rem;
    }
    
    .option-icon {
        width: 60px;
        height: 60px;
        font-size: 1.5rem;
    }
}
</style>
</head>
<body>

<!-- Header -->
<header class="header">
    <div class="header-left">
        <a href="aadhaar.php" class="back-btn">
            <i class="fas fa-arrow-left"></i> Back to Aadhaar
        </a>
        <h1>Upload Aadhaar</h1>
    </div>
    <div class="header-right">
        <div class="user-info">
            <div class="user-avatar">
                <?php if (!empty($profile_photo)) { ?>
                    <img src="<?= htmlspecialchars($profile_photo); ?>" alt="" style="width:100%;height:100%;border-radius:12px;object-fit:cover;" />
                <?php } else { echo strtoupper(substr($user_name, 0, 1)); } ?>
            </div>
            <div class="user-details">
                <span class="user-name"><?= htmlspecialchars($user_name); ?></span>
            </div>
        </div>
    </div>
</header>

<!-- Main Content -->
<main class="main-content">
    <div class="container">
        <div class="page-header">
            <h1 class="page-title">
                <i class="fas fa-id-card"></i> Upload Aadhaar Document
            </h1>
            <p class="page-subtitle">Choose your preferred method to add Aadhaar to your account</p>
        </div>

        <?php if (isset($error_message)): ?>
            <div class="alert alert-error">
                <i class="fas fa-exclamation-circle"></i>
                <?= htmlspecialchars($error_message); ?>
            </div>
        <?php endif; ?>

        <!-- Option Selection -->
        <div class="options-grid">
            <div class="option-card active" data-option="auto">
                <div class="option-icon">
                    <i class="fas fa-camera"></i>
                </div>
                <h3 class="option-title">Auto Extraction</h3>
                <p class="option-description">
                    Upload Aadhaar image and let our system automatically extract details using browser-based OCR.
                </p>
            </div>
            
            <div class="option-card manual" data-option="manual">
                <div class="option-icon">
                    <i class="fas fa-keyboard"></i>
                </div>
                <h3 class="option-title">Manual Entry</h3>
                <p class="option-description">
                    Prefer to enter details manually? Fill in the form with your Aadhaar information.
                </p>
            </div>
        </div>

        <!-- Auto Extraction Form -->
        <div class="form-section active" id="autoSection">
            <div class="upload-area" id="uploadArea">
                <div class="upload-icon">
                    <i class="fas fa-cloud-upload-alt"></i>
                </div>
                <div class="upload-text">
                    <h3>Upload Aadhaar Document</h3>
                    <p>Supported formats: JPG, PNG (Max: 5MB)</p>
                    <p><small>Drag & drop or click to select file</small></p>
                </div>
                <input type="file" id="aadhaarFile" class="file-input" accept=".jpg,.jpeg,.png">
                <button class="upload-btn" onclick="document.getElementById('aadhaarFile').click()">
                    <i class="fas fa-folder-open"></i> Choose File
                </button>
                <div class="file-info" id="fileInfo">
                    <div class="file-name" id="fileName"></div>
                    <div class="file-size" id="fileSize"></div>
                </div>
            </div>

            <div class="loading" id="loadingSection">
                <div class="loading-spinner"></div>
                <p>Processing your document with OCR...</p>
                <p class="page-subtitle">This may take 10-30 seconds depending on image quality</p>
                <div id="progressText" style="margin-top: 1rem; font-size: 0.9rem;"></div>
            </div>

            <div class="ocr-preview" id="ocrPreview">
                <h4><i class="fas fa-file-alt"></i> OCR Results</h4>
                <div class="ocr-text" id="ocrText"></div>
            </div>

            <form id="autoForm" method="POST" style="display: none;">
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label">Aadhaar Number *</label>
                        <input type="text" name="aadhaar_number" id="auto_aadhaar_number" class="form-input" maxlength="12" required pattern="\d{12}" title="12-digit Aadhaar number" placeholder="123456789012">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Full Name *</label>
                        <input type="text" name="full_name" id="auto_full_name" class="form-input" required placeholder="As printed on Aadhaar">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Date of Birth *</label>
                        <input type="date" name="date_of_birth" id="auto_date_of_birth" class="form-input" required>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Gender</label>
                        <select name="gender" id="auto_gender" class="form-select">
                            <option value="">Select Gender</option>
                            <option value="male">Male</option>
                            <option value="female">Female</option>
                            <option value="other">Other</option>
                        </select>
                    </div>
                    
                    <div class="form-group full-width">
                        <label class="form-label">Address</label>
                        <textarea name="address" id="auto_address" class="form-textarea" placeholder="Enter your address (optional)"></textarea>
                    </div>
                </div>
                
                <input type="hidden" name="file_path" id="auto_file_path">
                
                <div class="form-actions">
                    <button type="button" class="btn btn-secondary" onclick="resetAutoForm()">
                        <i class="fas fa-redo"></i> Start Over
                    </button>
                    <button type="submit" name="save_aadhaar" class="btn btn-success">
                        <i class="fas fa-save"></i> Save Aadhaar
                    </button>
                </div>
            </form>
        </div>

        <!-- Manual Entry Form -->
        <div class="form-section" id="manualSection">
            <form id="manualForm" method="POST" enctype="multipart/form-data">
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label">Aadhaar Number *</label>
                        <input type="text" name="aadhaar_number" class="form-input" maxlength="12" required pattern="\d{12}" title="12-digit Aadhaar number" placeholder="123456789012">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Full Name *</label>
                        <input type="text" name="full_name" class="form-input" required placeholder="As printed on Aadhaar">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Date of Birth *</label>
                        <input type="date" name="date_of_birth" class="form-input" required>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Gender</label>
                        <select name="gender" class="form-select">
                            <option value="">Select Gender</option>
                            <option value="male">Male</option>
                            <option value="female">Female</option>
                            <option value="other">Other</option>
                        </select>
                    </div>
                    
                    <div class="form-group full-width">
                        <label class="form-label">Address</label>
                        <textarea name="address" class="form-textarea" placeholder="Enter your complete address as on Aadhaar (optional)"></textarea>
                    </div>
                    
                    <div class="form-group full-width">
                        <label class="form-label">Upload Aadhaar Document (Optional)</label>
                        <input type="file" name="manual_file" class="form-input" accept=".jpg,.jpeg,.png,.pdf">
                        <small style="color: var(--gray); margin-top: 0.5rem; display: block;">
                            Upload a copy of your Aadhaar for verification (JPG, PNG, PDF - Max 5MB)
                        </small>
                    </div>
                </div>
                
                <input type="hidden" name="file_path" value="">
                
                <div class="form-actions">
                    <button type="button" class="btn btn-secondary" onclick="switchOption('auto')">
                        <i class="fas fa-arrow-left"></i> Back to Auto Extraction
                    </button>
                    <button type="submit" name="save_aadhaar" class="btn btn-success">
                        <i class="fas fa-save"></i> Save Aadhaar
                    </button>
                </div>
            </form>
        </div>
    </div>
</main>

<script>
// Option Selection
function switchOption(option) {
    document.querySelectorAll('.option-card').forEach(card => {
        card.classList.remove('active');
    });
    document.querySelectorAll('.form-section').forEach(section => {
        section.classList.remove('active');
    });
    
    document.querySelector(`[data-option="${option}"]`).classList.add('active');
    document.getElementById(option + 'Section').classList.add('active');
    
    // Reset auto form when switching away
    if (option !== 'auto') {
        resetAutoForm();
    }
}

document.querySelectorAll('.option-card').forEach(card => {
    card.addEventListener('click', function() {
        switchOption(this.dataset.option);
    });
});

// File Upload Handling
const fileInput = document.getElementById('aadhaarFile');
const uploadArea = document.getElementById('uploadArea');
const fileInfo = document.getElementById('fileInfo');
const fileName = document.getElementById('fileName');
const fileSize = document.getElementById('fileSize');

fileInput.addEventListener('change', handleFileSelect);
uploadArea.addEventListener('dragover', handleDragOver);
uploadArea.addEventListener('dragleave', handleDragLeave);
uploadArea.addEventListener('drop', handleDrop);

function handleFileSelect(e) {
    const file = e.target.files[0];
    if (file) processFile(file);
}

function handleDragOver(e) {
    e.preventDefault();
    uploadArea.classList.add('dragover');
}

function handleDragLeave(e) {
    e.preventDefault();
    uploadArea.classList.remove('dragover');
}

function handleDrop(e) {
    e.preventDefault();
    uploadArea.classList.remove('dragover');
    const file = e.dataTransfer.files[0];
    if (file) {
        fileInput.files = e.dataTransfer.files;
        processFile(file);
    }
}

function processFile(file) {
    // Validate file type and size
    const validTypes = ['image/jpeg', 'image/jpg', 'image/png'];
    const maxSize = 5 * 1024 * 1024; // 5MB
    
    if (!validTypes.includes(file.type)) {
        alert('Please select a valid file type (JPG, PNG only for OCR)');
        return;
    }
    
    if (file.size > maxSize) {
        alert('File size must be less than 5MB');
        return;
    }
    
    // Show file info
    fileName.textContent = file.name;
    fileSize.textContent = formatFileSize(file.size);
    fileInfo.classList.add('show');
    
    // Start OCR processing
    performOCR(file);
}

function formatFileSize(bytes) {
    if (bytes === 0) return '0 Bytes';
    const k = 1024;
    const sizes = ['Bytes', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
}

// OCR Processing using Tesseract.js
function performOCR(file) {
    document.getElementById('loadingSection').style.display = 'block';
    document.getElementById('uploadArea').style.display = 'none';
    document.getElementById('ocrPreview').classList.add('show');
    document.getElementById('ocrText').textContent = 'Starting OCR processing...';
    
    const progressText = document.getElementById('progressText');
    
    Tesseract.recognize(
        file,
        'eng',
        { 
            logger: info => {
                if (info.status === 'recognizing text') {
                    const progress = Math.round(info.progress * 100);
                    progressText.innerHTML = `Progress: ${progress}%`;
                    document.getElementById('ocrText').textContent = `Processing... ${progress}% complete`;
                }
            }
        }
    ).then(({ data: { text } }) => {
        document.getElementById('loadingSection').style.display = 'none';
        progressText.innerHTML = '';
        
        console.log("OCR Text:", text);
        const clean = text.replace(/\s+/g, ' ').trim();

        // Extract Aadhaar details
        const extractedData = extractAadhaarData(text);
        
        // Show OCR results
        let ocrMessage = `OCR Processing Complete!\n\n`;
        ocrMessage += `Extracted Text:\n${clean}\n\n`;
        
        if (extractedData.aadhaar_number || extractedData.full_name) {
            ocrMessage += "✅ Some details were automatically extracted. Please verify and complete the form.";
        } else {
            ocrMessage += "⚠ Could not automatically extract Aadhaar details. Please fill the form manually.";
        }
        
        document.getElementById('ocrText').textContent = ocrMessage;
        
        // Show form with extracted data
        showAutoForm(extractedData, file);
    }).catch(error => {
        document.getElementById('loadingSection').style.display = 'none';
        document.getElementById('ocrText').textContent = 'OCR Error: ' + error.message + '\n\nPlease fill the form manually.';
        showAutoForm({}, file);
    });
}

function extractAadhaarData(text) {
    const clean = text.replace(/\s+/g, ' ').trim();
    const result = {
        aadhaar_number: '',
        full_name: '',
        date_of_birth: '',
        gender: ''
    };
    
    // ✅ Aadhaar Number
    const aadhaarMatch = clean.match(/\b\d{4}\s?\d{4}\s?\d{4}\b/);
    result.aadhaar_number = aadhaarMatch ? aadhaarMatch[0].replace(/\s+/g, '') : '';

    // ✅ DOB (dd/mm/yyyy or dd-mm-yyyy)
    const dobMatch = clean.match(/\b\d{2}[\/\-]\d{2}[\/\-]\d{4}\b/);
    if (dobMatch) {
        const dob = dobMatch[0];
        // Convert to YYYY-MM-DD format
        const parts = dob.split(/[\/\-]/);
        if (parts.length === 3) {
            result.date_of_birth = `${parts[2]}-${parts[1]}-${parts[0]}`;
        }
    }

    // ✅ Improved Name Extraction
    let name = "";
    const lines = text.split('\n').map(l => l.trim()).filter(l => l.length > 2);

    const genderIndex = lines.findIndex(l => /\bmale\b|\bfemale\b/i.test(l));
    if (genderIndex > 0) {
        for (let i = genderIndex - 1; i >= 0; i--) {
            if (/govt|india|year|DOB|date|address|aadhaar|male|female/i.test(lines[i])) continue;
            if (/[A-Za-z]{3,}/.test(lines[i])) {
                name = lines[i].replace(/[^A-Za-z\s]/g, '').trim();
                break;
            }
        }
    }

    // Fallback: first line with 2–4 words that looks like a name
    if (!name) {
        const nameCandidate = lines.find(l =>
            /^[A-Z][a-zA-Z]+\s+[A-Z][a-zA-Z]+/.test(l)
        );
        if (nameCandidate) name = nameCandidate.trim();
    }

    result.full_name = name;

    // ✅ Gender
    if (/\bmale\b/i.test(text)) result.gender = 'male';
    else if (/\bfemale\b/i.test(text)) result.gender = 'female';

    return result;
}

function showAutoForm(data, file) {
    document.getElementById('auto_aadhaar_number').value = data.aadhaar_number || '';
    document.getElementById('auto_full_name').value = data.full_name || '';
    document.getElementById('auto_date_of_birth').value = data.date_of_birth || '';
    document.getElementById('auto_gender').value = data.gender || '';
    
    // Upload file to server and get file path
    uploadFileToServer(file).then(filePath => {
        document.getElementById('auto_file_path').value = filePath;
    }).catch(error => {
        console.error('File upload failed:', error);
        // Continue without file path
    });
    
    document.getElementById('autoForm').style.display = 'block';
}

function uploadFileToServer(file) {
    return new Promise((resolve, reject) => {
        const formData = new FormData();
        formData.append('aadhaarFile', file);
        
        fetch('upload-aadhaar.php', {
            method: 'POST',
            body: formData
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                resolve(data.file_path);
            } else {
                reject(data.error || 'Upload failed');
            }
        })
        .catch(error => reject(error));
    });
}

function resetAutoForm() {
    fileInput.value = '';
    fileInfo.classList.remove('show');
    document.getElementById('ocrPreview').classList.remove('show');
    document.getElementById('autoForm').style.display = 'none';
    document.getElementById('uploadArea').style.display = 'block';
    document.getElementById('loadingSection').style.display = 'none';
    document.getElementById('progressText').innerHTML = '';
}

// Manual form validation
document.getElementById('manualForm').addEventListener('submit', function(e) {
    const aadhaarInput = this.querySelector('input[name="aadhaar_number"]');
    const aadhaarValue = aadhaarInput.value.replace(/\s/g, '');
    
    if (!/^\d{12}$/.test(aadhaarValue)) {
        e.preventDefault();
        alert('Please enter a valid 12-digit Aadhaar number');
        aadhaarInput.focus();
        return;
    }
    
    // Update the value without spaces for submission
    aadhaarInput.value = aadhaarValue;
});
</script>
</body>
</html>
