<?php
// upload-pan.php
session_start();

// Database configuration
$host = 'localhost';
$dbname = 'govid_tracker';
$username = 'root';
$password = '';

// User session data
$user_id = isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 1;
$user_name = isset($_SESSION['user_name']) ? $_SESSION['user_name'] : 'John Doe';
$profile_photo = isset($_SESSION['profile_photo']) ? $_SESSION['profile_photo'] : '';

// Initialize variables
$upload_success = false;
$error_message = '';

// Create database connection
try {
    $conn = new mysqli($host, $username, $password, $dbname);
    
    // Check connection
    if ($conn->connect_error) {
        throw new Exception("Connection failed: " . $conn->connect_error);
    }
    
    // Create pan_cards table if it doesn't exist
    $createTableSQL = "
    CREATE TABLE IF NOT EXISTS pan_cards (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        pan_number VARCHAR(10) UNIQUE NOT NULL,
        full_name VARCHAR(255) NOT NULL,
        father_name VARCHAR(255),
        date_of_birth DATE,
        document_path VARCHAR(500),
        status ENUM('pending', 'verified', 'rejected') DEFAULT 'pending',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )";
    
    if (!$conn->query($createTableSQL)) {
        throw new Exception("Error creating table: " . $conn->error);
    }
    
} catch(Exception $e) {
    error_log("Database connection failed: " . $e->getMessage());
    $error_message = "Database connection failed. Please try again later.";
}

// Handle OCR processing request FIRST - before any HTML output
if (isset($_GET['action']) && $_GET['action'] === 'process_ocr') {
    processOCRRequest();
    exit;
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($conn)) {
    // Validate PAN number format
    if (isset($_POST['pan_number'])) {
        $pan_number = strtoupper(trim($_POST['pan_number']));
        
        if (!validatePAN($pan_number)) {
            $error_message = "Invalid PAN number format. Must be 10 characters: 5 letters + 4 numbers + 1 letter (e.g., ABCDE1234F)";
        } else {
            // Check if we're in auto extraction mode (has document file) or manual mode
            if (isset($_FILES['document_file']) && $_FILES['document_file']['error'] === UPLOAD_ERR_OK) {
                $upload_success = handleFileUpload($conn, $user_id, $pan_number);
            } else {
                // Handle manual form submission without file
                $upload_success = handleManualSubmission($conn, $user_id, $pan_number);
            }
        }
    }
}

function handleFileUpload($conn, $user_id, $pan_number) {
    global $error_message;
    
    try {
        // Check if PAN already exists
        if (panExists($conn, $pan_number, $user_id)) {
            $error_message = "This PAN number is already registered in the system.";
            return false;
        }
        
        // Handle file upload
        $upload_dir = 'uploads/pan_cards/';
        if (!file_exists($upload_dir)) {
            mkdir($upload_dir, 0777, true);
        }
        
        $file_extension = pathinfo($_FILES['document_file']['name'], PATHINFO_EXTENSION);
        $file_name = 'pan_' . $user_id . '_' . time() . '.' . $file_extension;
        $file_path = $upload_dir . $file_name;
        
        // Validate file type and size
        $allowed_types = ['jpg', 'jpeg', 'png', 'pdf'];
        $max_size = 5 * 1024 * 1024; // 5MB
        
        if (!in_array(strtolower($file_extension), $allowed_types)) {
            $error_message = "Invalid file type. Only JPG, PNG, and PDF files are allowed.";
            return false;
        }
        
        if ($_FILES['document_file']['size'] > $max_size) {
            $error_message = "File size exceeds 5MB limit.";
            return false;
        }
        
        // Move uploaded file
        if (!move_uploaded_file($_FILES['document_file']['tmp_name'], $file_path)) {
            $error_message = "Failed to upload file. Please try again.";
            return false;
        }
        
        // Prepare data for binding
        $full_name = $_POST['full_name'] ?? '';
        $father_name = $_POST['father_name'] ?? null;
        $date_of_birth = !empty($_POST['date_of_birth']) ? $_POST['date_of_birth'] : null;
        
        // Insert into database
        $sql = "INSERT INTO pan_cards (user_id, pan_number, full_name, father_name, date_of_birth, document_path) 
                VALUES (?, ?, ?, ?, ?, ?)";
        
        $stmt = $conn->prepare($sql);
        
        // Bind parameters correctly
        $stmt->bind_param("isssss", 
            $user_id, 
            $pan_number,
            $full_name,
            $father_name,
            $date_of_birth,
            $file_path
        );
        
        $result = $stmt->execute();
        $stmt->close();
        
        return $result;
        
    } catch (Exception $e) {
        error_log("File upload error: " . $e->getMessage());
        $error_message = "An error occurred while processing your request. Please try again.";
        return false;
    }
}

function handleManualSubmission($conn, $user_id, $pan_number) {
    global $error_message;
    
    try {
        // Check if PAN already exists
        if (panExists($conn, $pan_number, $user_id)) {
            $error_message = "This PAN number is already registered in the system.";
            return false;
        }
        
        $document_path = null;
        
        // Handle optional file upload
        if (isset($_FILES['document_file']) && $_FILES['document_file']['error'] === UPLOAD_ERR_OK) {
            $upload_dir = 'uploads/pan_cards/';
            if (!file_exists($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            
            $file_extension = pathinfo($_FILES['document_file']['name'], PATHINFO_EXTENSION);
            $file_name = 'pan_' . $user_id . '_' . time() . '.' . $file_extension;
            $file_path = $upload_dir . $file_name;
            
            // Validate file type and size
            $allowed_types = ['jpg', 'jpeg', 'png', 'pdf'];
            $max_size = 5 * 1024 * 1024; // 5MB
            
            if (!in_array(strtolower($file_extension), $allowed_types)) {
                $error_message = "Invalid file type. Only JPG, PNG, and PDF files are allowed.";
                return false;
            }
            
            if ($_FILES['document_file']['size'] > $max_size) {
                $error_message = "File size exceeds 5MB limit.";
                return false;
            }
            
            if (!move_uploaded_file($_FILES['document_file']['tmp_name'], $file_path)) {
                $error_message = "Failed to upload file. Please try again.";
                return false;
            }
            
            $document_path = $file_path;
        }
        
        // Prepare data for binding
        $full_name = $_POST['full_name'] ?? '';
        $father_name = $_POST['father_name'] ?? null;
        $date_of_birth = !empty($_POST['date_of_birth']) ? $_POST['date_of_birth'] : null;
        
        // Insert into database
        $sql = "INSERT INTO pan_cards (user_id, pan_number, full_name, father_name, date_of_birth, document_path) 
                VALUES (?, ?, ?, ?, ?, ?)";
        
        $stmt = $conn->prepare($sql);
        
        // Bind parameters correctly
        $stmt->bind_param("isssss", 
            $user_id, 
            $pan_number,
            $full_name,
            $father_name,
            $date_of_birth,
            $document_path
        );
        
        $result = $stmt->execute();
        $stmt->close();
        
        return $result;
        
    } catch (Exception $e) {
        error_log("Manual submission error: " . $e->getMessage());
        $error_message = "An error occurred while processing your request: " . $e->getMessage();
        return false;
    }
}

function processOCRRequest() {
    // Set JSON header first
    header('Content-Type: application/json');
    
    if (!isset($_FILES['document_file']) || $_FILES['document_file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'error' => 'No file uploaded']);
        exit;
    }
    
    // Validate file
    $allowed_types = ['image/jpeg', 'image/jpg', 'image/png', 'application/pdf'];
    $max_size = 5 * 1024 * 1024;
    
    $file_type = $_FILES['document_file']['type'];
    $file_size = $_FILES['document_file']['size'];
    
    if (!in_array($file_type, $allowed_types)) {
        echo json_encode(['success' => false, 'error' => 'Invalid file type. Only JPG, PNG, and PDF files are allowed.']);
        exit;
    }
    
    if ($file_size > $max_size) {
        echo json_encode(['success' => false, 'error' => 'File size exceeds 5MB limit.']);
        exit;
    }
    
    // Process OCR
    $ocr_result = simulateOCRProcessing($_FILES['document_file']);
    echo json_encode($ocr_result);
    exit;
}

function simulateOCRProcessing($file) {
    // Simulate processing time
    sleep(2);
    
    // Mock OCR results with different scenarios
    $mock_results = [
        [
            'success' => true,
            'pan_number' => 'ABCDE1234F',
            'full_name' => 'RAJESH KUMAR',
            'father_name' => 'SURESH KUMAR',
            'date_of_birth' => '1990-05-15',
            'confidence' => 'high'
        ],
        [
            'success' => true,
            'pan_number' => 'FGHIJ5678K',
            'full_name' => 'PRIYA SHARMA',
            'father_name' => 'RAJESH SHARMA',
            'date_of_birth' => '1985-12-20',
            'confidence' => 'high'
        ],
        [
            'success' => true,
            'pan_number' => 'MNOPQ9012R',
            'full_name' => 'DIS USER',
            'father_name' => 'FATHER NAME',
            'date_of_birth' => '1995-03-10',
            'confidence' => 'medium'
        ],
        [
            'success' => true,
            'pan_number' => '',
            'full_name' => '',
            'father_name' => '',
            'date_of_birth' => '',
            'confidence' => 'low',
            'message' => 'Could not extract details automatically. Please fill the form manually.'
        ]
    ];
    
    // Return random mock result to simulate different scenarios
    $result = $mock_results[array_rand($mock_results)];
    
    // Add processing info
    $result['processing_time'] = '2.1 seconds';
    $result['document_type'] = 'PAN Card';
    
    return $result;
}

function validatePAN($pan) {
    // PAN format: 5 letters + 4 numbers + 1 letter
    return preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]{1}$/', $pan) === 1;
}

function panExists($conn, $pan_number, $user_id) {
    try {
        $sql = "SELECT id FROM pan_cards WHERE pan_number = ? AND user_id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("ss", $pan_number, $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->num_rows > 0;
    } catch (Exception $e) {
        return false;
    }
}

// Close connection if it exists
if (isset($conn)) {
    $conn->close();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Upload PAN Card - GovID Tracker</title>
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

/* PAN Format Hint */
.pan-format-hint {
    font-size: 0.8rem;
    color: #666;
    margin-top: 0.25rem;
    display: block;
}

.form-input:invalid {
    border-color: #e74c3c;
    box-shadow: 0 0 0 3px rgba(231, 76, 60, 0.1);
}

.form-input:valid {
    border-color: #2ecc71;
    box-shadow: 0 0 0 3px rgba(46, 204, 113, 0.1);
}

/* Manual Entry Emphasis */
.manual-emphasis {
    background: #fff3cd;
    border: 1px solid #ffeaa7;
    border-radius: var(--border-radius-sm);
    padding: 1rem;
    margin-bottom: 1.5rem;
    text-align: center;
}

.manual-emphasis h4 {
    color: #856404;
    margin-bottom: 0.5rem;
}

.manual-emphasis p {
    color: #856404;
    font-size: 0.9rem;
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
        <a href="dashboard.php" class="back-btn">
            <i class="fas fa-arrow-left"></i> Back to Dashboard
        </a>
        <h1>GovID Tracker</h1>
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
                <i class="fas fa-credit-card"></i> Upload PAN Card
            </h1>
            <p class="page-subtitle">Choose your preferred method to add PAN card to your account</p>
        </div>

        <?php if ($upload_success): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i>
                PAN card uploaded successfully! Your document is under verification.
            </div>
        <?php elseif (!empty($error_message)): ?>
            <div class="alert alert-error">
                <i class="fas fa-exclamation-circle"></i>
                <?= htmlspecialchars($error_message); ?>
            </div>
        <?php endif; ?>

        <!-- Option Selection -->
        <div class="options-grid">
            <div class="option-card" data-option="auto">
                <div class="option-icon">
                    <i class="fas fa-camera"></i>
                </div>
                <h3 class="option-title">Auto Extraction</h3>
                <p class="option-description">
                    Upload PAN card image and let our system automatically extract details using OCR technology.
                </p>
            </div>
            
            <div class="option-card manual active" data-option="manual">
                <div class="option-icon">
                    <i class="fas fa-keyboard"></i>
                </div>
                <h3 class="option-title">Manual Entry</h3>
                <p class="option-description">
                    Enter details manually. Use this if OCR doesn't work or you prefer typing.
                </p>
            </div>
        </div>

        <!-- Manual Entry Form - Now active by default -->
        <div class="form-section active" id="manualSection">
            <div class="manual-emphasis">
                <h4><i class="fas fa-info-circle"></i> Manual Entry Recommended</h4>
                <p>If OCR doesn't work properly, you can always enter your PAN details manually below.</p>
            </div>

            <form id="manualForm" method="POST" enctype="multipart/form-data">
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label">PAN Number *</label>
                        <input type="text" name="pan_number" class="form-input" maxlength="10" required 
                               pattern="[A-Z]{5}[0-9]{4}[A-Z]{1}" 
                               title="10-character PAN number: 5 letters + 4 numbers + 1 letter (e.g., ABCDE1234F)" 
                               placeholder="ABCDE1234F"
                               value="<?= isset($_POST['pan_number']) ? htmlspecialchars($_POST['pan_number']) : '' ?>">
                        <small class="pan-format-hint">Format: 5 letters + 4 numbers + 1 letter (e.g., ABCDE1234F)</small>
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Full Name *</label>
                        <input type="text" name="full_name" class="form-input" required 
                               placeholder="As printed on PAN card"
                               value="<?= isset($_POST['full_name']) ? htmlspecialchars($_POST['full_name']) : '' ?>">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Father's Name</label>
                        <input type="text" name="father_name" class="form-input" 
                               placeholder="Father's name as on PAN card"
                               value="<?= isset($_POST['father_name']) ? htmlspecialchars($_POST['father_name']) : '' ?>">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Date of Birth</label>
                        <input type="date" name="date_of_birth" class="form-input"
                               value="<?= isset($_POST['date_of_birth']) ? htmlspecialchars($_POST['date_of_birth']) : '' ?>">
                    </div>
                    
                    <div class="form-group full-width">
                        <label class="form-label">Upload PAN Card Document (Optional)</label>
                        <input type="file" name="document_file" class="form-input" accept=".jpg,.jpeg,.png,.pdf">
                        <small style="color: var(--gray); margin-top: 0.5rem; display: block;">
                            Upload a copy of your PAN card for verification (JPG, PNG, PDF - Max 5MB)
                        </small>
                    </div>
                </div>
                
                <input type="hidden" name="document_name" value="PAN Card">
                
                <div class="form-actions">
                    <button type="button" class="btn btn-secondary" onclick="switchOption('auto')">
                        <i class="fas fa-camera"></i> Try Auto Extraction
                    </button>
                    <button type="submit" class="btn btn-success">
                        <i class="fas fa-save"></i> Save PAN Card
                    </button>
                </div>
            </form>
        </div>

        <!-- Auto Extraction Form -->
        <div class="form-section" id="autoSection">
            <form id="autoForm" method="POST" enctype="multipart/form-data">
                <div class="upload-area" id="uploadArea">
                    <div class="upload-icon">
                        <i class="fas fa-cloud-upload-alt"></i>
                    </div>
                    <div class="upload-text">
                        <h3>Upload PAN Card Document</h3>
                        <p>Supported formats: JPG, PNG, PDF (Max: 5MB)</p>
                        <p><small>Drag & drop or click to select file</small></p>
                    </div>
                    <input type="file" id="panFile" name="document_file" class="file-input" accept=".jpg,.jpeg,.png,.pdf" required>
                    <button type="button" class="upload-btn" onclick="document.getElementById('panFile').click()">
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

                <div id="autoFormFields" style="display: none;">
                    <div class="form-grid">
                        <div class="form-group">
                            <label class="form-label">PAN Number *</label>
                            <input type="text" name="pan_number" id="auto_pan_number" class="form-input" maxlength="10" required 
                                   pattern="[A-Z]{5}[0-9]{4}[A-Z]{1}" 
                                   title="10-character PAN number: 5 letters + 4 numbers + 1 letter (e.g., ABCDE1234F)" 
                                   placeholder="ABCDE1234F">
                            <small class="pan-format-hint">Format: 5 letters + 4 numbers + 1 letter (e.g., ABCDE1234F)</small>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">Full Name *</label>
                            <input type="text" name="full_name" id="auto_full_name" class="form-input" required placeholder="As printed on PAN card">
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">Father's Name</label>
                            <input type="text" name="father_name" id="auto_father_name" class="form-input" placeholder="Father's name as on PAN card">
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">Date of Birth</label>
                            <input type="date" name="date_of_birth" id="auto_date_of_birth" class="form-input">
                        </div>
                    </div>
                    
                    <input type="hidden" name="document_name" value="PAN Card">
                    
                    <div class="form-actions">
                        <button type="button" class="btn btn-secondary" onclick="switchOption('manual')">
                            <i class="fas fa-keyboard"></i> Switch to Manual Entry
                        </button>
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-save"></i> Save PAN Card
                        </button>
                    </div>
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

// File Upload Handling for Auto Extraction
const fileInput = document.getElementById('panFile');
const uploadArea = document.getElementById('uploadArea');
const fileInfo = document.getElementById('fileInfo');
const fileName = document.getElementById('fileName');
const fileSize = document.getElementById('fileSize');

if (fileInput) {
    fileInput.addEventListener('change', handleFileSelect);
    uploadArea.addEventListener('dragover', handleDragOver);
    uploadArea.addEventListener('dragleave', handleDragLeave);
    uploadArea.addEventListener('drop', handleDrop);
}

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
    const validTypes = ['image/jpeg', 'image/jpg', 'image/png', 'application/pdf'];
    const maxSize = 5 * 1024 * 1024; // 5MB
    
    if (!validTypes.includes(file.type)) {
        alert('Please select a valid file type (JPG, PNG, PDF only)');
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

// OCR Processing using Server-side API
function performOCR(file) {
    document.getElementById('loadingSection').style.display = 'block';
    document.getElementById('uploadArea').style.display = 'none';
    document.getElementById('ocrPreview').classList.add('show');
    document.getElementById('ocrText').textContent = 'Starting OCR processing...';
    
    const progressText = document.getElementById('progressText');
    
    // Simulate progress for better UX
    let progress = 0;
    const progressInterval = setInterval(() => {
        progress += 5;
        progressText.innerHTML = `Progress: ${progress}%`;
        document.getElementById('ocrText').textContent = `Processing... ${progress}% complete`;
        
        if (progress >= 90) {
            clearInterval(progressInterval);
        }
    }, 500);
    
    // Upload file to server for OCR processing
    uploadFileToServer(file).then(response => {
        clearInterval(progressInterval);
        progressText.innerHTML = '';
        
        if (response.success) {
            // Show OCR results
            let ocrMessage = `OCR Processing Complete!\n\n`;
            ocrMessage += `Confidence: ${response.confidence || 'medium'}\n`;
            ocrMessage += `Processing Time: ${response.processing_time || '2.1 seconds'}\n\n`;
            
            if (response.pan_number || response.full_name) {
                ocrMessage += "✅ Some details were automatically extracted. Please verify and complete the form.";
                if (response.pan_number) ocrMessage += `\nPAN: ${response.pan_number}`;
                if (response.full_name) ocrMessage += `\nName: ${response.full_name}`;
                if (response.father_name) ocrMessage += `\nFather: ${response.father_name}`;
                if (response.date_of_birth) ocrMessage += `\nDOB: ${response.date_of_birth}`;
            } else {
                ocrMessage += "⚠ Could not automatically extract PAN details. Please fill the form manually or switch to manual entry.";
            }
            
            if (response.message) {
                ocrMessage += `\n\nNote: ${response.message}`;
            }
            
            document.getElementById('ocrText').textContent = ocrMessage;
            
            // Show form with extracted data
            showAutoForm(response, file);
        } else {
            document.getElementById('loadingSection').style.display = 'none';
            document.getElementById('ocrText').textContent = 'OCR Error: ' + (response.error || 'Unknown error') + '\n\nPlease switch to manual entry and fill the form.';
            // Auto-switch to manual form on error
            setTimeout(() => {
                switchOption('manual');
            }, 3000);
        }
    }).catch(error => {
        clearInterval(progressInterval);
        document.getElementById('loadingSection').style.display = 'none';
        document.getElementById('ocrText').textContent = 'OCR Error: ' + error.message + '\n\nPlease switch to manual entry and fill the form.';
        // Auto-switch to manual form on error
        setTimeout(() => {
            switchOption('manual');
        }, 3000);
    });
}

function uploadFileToServer(file) {
    return new Promise((resolve, reject) => {
        const formData = new FormData();
        formData.append('document_file', file);
        
        // Use the same file but with action parameter for OCR
        fetch('upload-pan.php?action=process_ocr', {
            method: 'POST',
            body: formData
        })
        .then(response => {
            if (!response.ok) {
                throw new Error('Network response was not ok');
            }
            return response.json();
        })
        .then(data => {
            resolve(data);
        })
        .catch(error => {
            reject(error);
        });
    });
}

function showAutoForm(data, file) {
    // Auto-uppercase PAN number
    if (data.pan_number) {
        data.pan_number = data.pan_number.toUpperCase();
    }
    
    document.getElementById('auto_pan_number').value = data.pan_number || '';
    document.getElementById('auto_full_name').value = data.full_name || '';
    document.getElementById('auto_father_name').value = data.father_name || '';
    document.getElementById('auto_date_of_birth').value = data.date_of_birth || '';
    
    document.getElementById('loadingSection').style.display = 'none';
    document.getElementById('autoFormFields').style.display = 'block';
}

function resetAutoForm() {
    if (fileInput) {
        fileInput.value = '';
    }
    fileInfo.classList.remove('show');
    document.getElementById('ocrPreview').classList.remove('show');
    document.getElementById('autoFormFields').style.display = 'none';
    document.getElementById('uploadArea').style.display = 'block';
    document.getElementById('loadingSection').style.display = 'none';
    document.getElementById('progressText').innerHTML = '';
}

// Real-time PAN validation
function validatePANInput(input) {
    const value = input.value.toUpperCase();
    const isValid = /^[A-Z]{5}[0-9]{4}[A-Z]{1}$/.test(value);
    
    if (value.length > 0) {
        if (isValid) {
            input.style.borderColor = '#2ecc71';
            input.style.boxShadow = '0 0 0 3px rgba(46, 204, 113, 0.1)';
        } else {
            input.style.borderColor = '#e74c3c';
            input.style.boxShadow = '0 0 0 3px rgba(231, 76, 60, 0.1)';
        }
    } else {
        input.style.borderColor = '';
        input.style.boxShadow = '';
    }
    
    return isValid;
}

// Manual form validation
document.getElementById('manualForm').addEventListener('submit', function(e) {
    const panInput = this.querySelector('input[name="pan_number"]');
    let panValue = panInput.value.trim().toUpperCase();
    
    if (!/^[A-Z]{5}[0-9]{4}[A-Z]{1}$/.test(panValue)) {
        e.preventDefault();
        alert('Invalid PAN number format. Must be 10 characters: 5 letters + 4 numbers + 1 letter (e.g., ABCDE1234F)');
        panInput.focus();
        return;
    }
    
    // Update the value with proper formatting
    panInput.value = panValue;
});

// Auto form validation
document.getElementById('autoForm').addEventListener('submit', function(e) {
    const panInput = this.querySelector('input[name="pan_number"]');
    let panValue = panInput.value.trim().toUpperCase();
    
    if (!/^[A-Z]{5}[0-9]{4}[A-Z]{1}$/.test(panValue)) {
        e.preventDefault();
        alert('Invalid PAN number format. Must be 10 characters: 5 letters + 4 numbers + 1 letter (e.g., ABCDE1234F)');
        panInput.focus();
        return;
    }
    
    // Update the value with proper formatting
    panInput.value = panValue;
});

// Add real-time validation to PAN inputs
document.addEventListener('DOMContentLoaded', function() {
    const panInputs = document.querySelectorAll('input[name="pan_number"]');
    panInputs.forEach(input => {
        input.addEventListener('input', function() {
            validatePANInput(this);
        });
        
        input.addEventListener('blur', function() {
            this.value = this.value.toUpperCase();
            validatePANInput(this);
        });
    });
});
</script>
</body>
</html>
