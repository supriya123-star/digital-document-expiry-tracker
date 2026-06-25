<?php
// renewals.php
require_once 'db_config.php';

// Manual PHPMailer inclusion
require_once 'PHPMailer/src/Exception.php';
require_once 'PHPMailer/src/PHPMailer.php';
require_once 'PHPMailer/src/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

session_start();
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.html');
    exit;
}

$user_name = $_SESSION['full_name'] ?? 'User';
$user_email = $_SESSION['email'] ?? '';
$user_id = $_SESSION['user_id'] ?? '';
$profile_photo = $_SESSION['profile_photo'] ?? '';

$renewal_docs = [];

// Handle manual email trigger
if (isset($_POST['send_test_email'])) {
    sendTestRenewalEmail($user_email, $user_name);
    $_SESSION['email_success'] = "Test email sent successfully to {$user_email}";
}

if (isset($_POST['send_reminder_email'])) {
    // Fetch documents first
    $filtered_docs = getRenewalDocuments($user_id);
    if (count($filtered_docs) > 0) {
        if (sendRenewalEmail($user_email, $user_name, $filtered_docs)) {
            $_SESSION['email_success'] = "Renewal reminder sent successfully to {$user_email}";
            $_SESSION['renewal_email_sent'] = date('Y-m-d H:i:s');
        } else {
            $_SESSION['email_error'] = "Failed to send email. Please check your configuration.";
        }
    } else {
        $_SESSION['email_error'] = "No renewal documents found to send reminders.";
    }
}

try {
    // Fetch Aadhaar documents for this user
    $stmt = $conn->prepare("SELECT id, aadhaar_number, full_name, date_of_birth, gender, file_path, document_name, status, created_at 
                            FROM aadhaar WHERE user_id = ? ORDER BY created_at DESC");
    $stmt->bind_param("s", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $renewal_docs[] = $row;
    }
    $stmt->close();
} catch (Exception $e) {
    error_log("Error fetching Aadhaar renewal documents: " . $e->getMessage());
}

// ✅ Function: Get Renewal Info
function getRenewalInfo($dob) {
    if (!$dob) return null;
    $birthDate = new DateTime($dob);
    $today = new DateTime();
    $eighteenth = (clone $birthDate)->modify('+18 years');
    $days_remaining = (int)$today->diff($eighteenth)->format('%r%a');
    if ($today < $eighteenth && $days_remaining <= 90) {
        return ['status' => 'approaching', 'days' => $days_remaining, 'renew_date' => $eighteenth->format('Y-m-d')];
    } elseif ($today < $eighteenth) {
        return ['status' => 'under18', 'days' => $days_remaining, 'renew_date' => $eighteenth->format('Y-m-d')];
    } else {
        return null;
    }
}

// ✅ Function: Get Renewal Documents
function getRenewalDocuments($user_id) {
    global $conn;
    $renewal_docs = [];
    
    try {
        $stmt = $conn->prepare("SELECT id, aadhaar_number, full_name, date_of_birth, gender, file_path, document_name, status, created_at 
                                FROM aadhaar WHERE user_id = ? ORDER BY created_at DESC");
        $stmt->bind_param("s", $user_id);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $renewal_docs[] = $row;
        }
        $stmt->close();
    } catch (Exception $e) {
        error_log("Error fetching Aadhaar renewal documents: " . $e->getMessage());
    }
    
    // Filter only renewal-needed docs
    $filtered_docs = [];
    foreach ($renewal_docs as $doc) {
        $info = getRenewalInfo($doc['date_of_birth']);
        if ($info) $filtered_docs[] = array_merge($doc, $info);
    }
    
    return $filtered_docs;
}

// Filter only renewal-needed docs
$filtered_docs = [];
foreach ($renewal_docs as $doc) {
    $info = getRenewalInfo($doc['date_of_birth']);
    if ($info) $filtered_docs[] = array_merge($doc, $info);
}

// Count documents by status
$approaching_count = count(array_filter($filtered_docs, function($doc) { return $doc['status'] === 'approaching'; }));
$under18_count = count(array_filter($filtered_docs, function($doc) { return $doc['status'] === 'under18'; }));
$total_renewals = count($filtered_docs);

// ✅ Send email notification if renewals are needed (improved logic)
$shouldSendEmail = count($filtered_docs) > 0 && 
                  (!isset($_SESSION['renewal_email_sent']) || 
                   date('Y-m-d', strtotime($_SESSION['renewal_email_sent'])) !== date('Y-m-d'));

if ($shouldSendEmail) {
    if (sendRenewalEmail($user_email, $user_name, $filtered_docs)) {
        $_SESSION['renewal_email_sent'] = date('Y-m-d H:i:s');
        $_SESSION['auto_email_sent'] = true;
    }
}

$conn->close();

// ✅ Function: Send Renewal Email using PHPMailer
function sendRenewalEmail($user_email, $user_name, $renewal_documents) {
    $mail = new PHPMailer(true);
    
    try {
        // Server settings
        $mail->isSMTP();
        $mail->Host = 'smtp.gmail.com';
        $mail->SMTPAuth = true;
        $mail->Username = 'acethumbstudio@gmail.com';
        $mail->Password = 'mhpn inmz igsy zcpf';
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->SMTPDebug = 0; // Set to 2 for debugging

        // Recipients
        $mail->setFrom('noreply@govidtracker.com', 'GovID Tracker');
        $mail->addAddress($user_email, $user_name);
        $mail->addReplyTo('support@govidtracker.com', 'GovID Tracker Support');

        // Content
        $mail->isHTML(true);
        $mail->Subject = 'Aadhaar Document Renewal Reminder - GovID Tracker';
        
        // Build email body
        $emailBody = buildEmailTemplate($user_name, $renewal_documents);
        $mail->Body = $emailBody;
        
        // Plain text version
        $mail->AltBody = buildPlainTextEmail($user_name, $renewal_documents);

        if ($mail->send()) {
            error_log("Renewal email sent successfully to: " . $user_email);
            return true;
        } else {
            error_log("Email sending failed: " . $mail->ErrorInfo);
            return false;
        }
    } catch (Exception $e) {
        error_log("Email could not be sent. Error: " . $mail->ErrorInfo);
        return false;
    }
}

// ✅ Function: Send Test Email
function sendTestRenewalEmail($user_email, $user_name) {
    $test_documents = [
        [
            'full_name' => 'Test User',
            'aadhaar_number' => 'XXXX-XXXX-1234',
            'status' => 'approaching',
            'days' => 30,
            'renew_date' => date('Y-m-d', strtotime('+30 days'))
        ]
    ];
    
    return sendRenewalEmail($user_email, $user_name, $test_documents);
}

// ✅ Function: Build HTML Email Template
function buildEmailTemplate($user_name, $renewal_documents) {
    $approaching_docs = array_filter($renewal_documents, function($doc) { return $doc['status'] === 'approaching'; });
    $under18_docs = array_filter($renewal_documents, function($doc) { return $doc['status'] === 'under18'; });
    
    $approaching_html = "";
    if (count($approaching_docs) > 0) {
        $approaching_html = "
                <div class='section'>
                    <h3 style='color: #e67e22; margin-bottom: 15px;'>📅 Documents Approaching Renewal</h3>
                    <p style='margin-bottom: 15px;'>The following Aadhaar cards need to be renewed soon:</p>";
        
        foreach ($approaching_docs as $doc) {
            $renewDate = date('F j, Y', strtotime($doc['renew_date']));
            $approaching_html .= "
                        <div class='renewal-item' style='background: white; padding: 15px; margin: 10px 0; border-left: 4px solid #e67e22; border-radius: 5px; box-shadow: 0 2px 5px rgba(0,0,0,0.1);'>
                            <h4 style='margin: 0 0 10px 0; color: #2c3e50;'>📄 {$doc['full_name']}</h4>
                            <p style='margin: 5px 0;'><strong>Aadhaar Number:</strong> {$doc['aadhaar_number']}</p>
                            <p style='margin: 5px 0;'><strong>Renewal Date:</strong> {$renewDate}</p>
                            <p style='margin: 5px 0;'><strong>Days Remaining:</strong> {$doc['days']} days</p>
                            <span class='badge badge-warning' style='display: inline-block; padding: 4px 8px; background: #fff3cd; color: #856404; border-radius: 12px; font-size: 12px; font-weight: bold;'>Renewal Required</span>
                        </div>";
        }
        $approaching_html .= "
                </div>";
    }

    $under18_html = "";
    if (count($under18_docs) > 0) {
        $under18_html = "
                <div class='section'>
                    <h3 style='color: #e74c3c; margin-bottom: 15px;'>👶 Under 18 Documents</h3>
                    <p style='margin-bottom: 15px;'>The following Aadhaar cards belong to individuals under 18 years:</p>";
        
        foreach ($under18_docs as $doc) {
            $renewDate = date('F j, Y', strtotime($doc['renew_date']));
            $under18_html .= "
                        <div class='renewal-item under18-item' style='background: white; padding: 15px; margin: 10px 0; border-left: 4px solid #e74c3c; border-radius: 5px; box-shadow: 0 2px 5px rgba(0,0,0,0.1);'>
                            <h4 style='margin: 0 0 10px 0; color: #2c3e50;'>📄 {$doc['full_name']}</h4>
                            <p style='margin: 5px 0;'><strong>Aadhaar Number:</strong> {$doc['aadhaar_number']}</p>
                            <p style='margin: 5px 0;'><strong>18th Birthday:</strong> {$renewDate}</p>
                            <p style='margin: 5px 0;'><strong>Days Until 18:</strong> {$doc['days']} days</p>
                            <span class='badge badge-danger' style='display: inline-block; padding: 4px 8px; background: #f8d7da; color: #721c24; border-radius: 12px; font-size: 12px; font-weight: bold;'>Under 18</span>
                        </div>";
        }
        $under18_html .= "
                </div>";
    }
    
    $current_year = date('Y');
    
    return "
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset='UTF-8'>
        <style>
            body { font-family: Arial, sans-serif; color: #333; line-height: 1.6; margin: 0; padding: 0; }
            .container { max-width: 600px; margin: 0 auto; background: white; }
            .header { background: linear-gradient(135deg, #1a4f8c, #4a90e2); color: white; padding: 30px; text-align: center; }
            .content { padding: 30px; background: #f9f9f9; }
            .section { margin: 25px 0; }
            .footer { text-align: center; margin-top: 30px; color: #666; font-size: 12px; padding: 20px; background: white; }
            .btn { display: inline-block; padding: 12px 25px; background: #1a4f8c; color: white; text-decoration: none; border-radius: 5px; margin-top: 15px; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h1>🔔 Aadhaar Renewal Reminder</h1>
                <p>GovID Tracker - Document Management System</p>
            </div>
            <div class='content'>
                <h2 style='color: #2c3e50;'>Hello {$user_name},</h2>
                <p>We're writing to inform you about Aadhaar documents in your GovID Tracker account that require attention:</p>
                
                {$approaching_html}
                {$under18_html}

                <div class='section'>
                    <h3 style='color: #2c3e50; margin-bottom: 15px;'>Next Steps</h3>
                    <p>Please log in to your GovID Tracker account to:</p>
                    <ul>
                        <li>Review the renewal requirements</li>
                        <li>Download necessary documents</li>
                        <li>Complete the renewal process</li>
                        <li>Upload updated documents</li>
                    </ul>
                    
                    <a href='http://localhost/govidtracker/renewals.php' class='btn'>Manage Renewals Now</a>
                </div>
                
                <div class='footer'>
                    <p>This is an automated message from GovID Tracker. Please do not reply to this email.</p>
                    <p>If you have any questions or need assistance, please contact our support team.</p>
                    <p>&copy; {$current_year} GovID Tracker. All rights reserved.</p>
                </div>
            </div>
        </div>
    </body>
    </html>";
}

// ✅ Function: Build Plain Text Email
function buildPlainTextEmail($user_name, $renewal_documents) {
    $approaching_docs = array_filter($renewal_documents, function($doc) { return $doc['status'] === 'approaching'; });
    $under18_docs = array_filter($renewal_documents, function($doc) { return $doc['status'] === 'under18'; });
    
    $text = "Aadhaar Renewal Reminder\n";
    $text .= "=======================\n\n";
    $text .= "Hello {$user_name},\n\n";
    $text .= "We're writing to inform you about Aadhaar documents in your GovID Tracker account that require attention:\n\n";
    
    if (count($approaching_docs) > 0) {
        $text .= "DOCUMENTS APPROACHING RENEWAL:\n";
        $text .= "==============================\n";
        foreach ($approaching_docs as $doc) {
            $renewDate = date('F j, Y', strtotime($doc['renew_date']));
            $text .= "• {$doc['full_name']} - Aadhaar: {$doc['aadhaar_number']}\n";
            $text .= "  Renewal Date: {$renewDate}\n";
            $text .= "  Days Remaining: {$doc['days']} days\n\n";
        }
    }
    
    if (count($under18_docs) > 0) {
        $text .= "UNDER 18 DOCUMENTS:\n";
        $text .= "===================\n";
        foreach ($under18_docs as $doc) {
            $renewDate = date('F j, Y', strtotime($doc['renew_date']));
            $text .= "• {$doc['full_name']} - Aadhaar: {$doc['aadhaar_number']}\n";
            $text .= "  18th Birthday: {$renewDate}\n";
            $text .= "  Days Until 18: {$doc['days']} days\n\n";
        }
    }
    
    $text .= "NEXT STEPS:\n";
    $text .= "===========\n";
    $text .= "Please log in to your GovID Tracker account to manage these renewals.\n\n";
    $text .= "Login URL: http://localhost/govidtracker/renewals.php\n\n";
    $text .= "This is an automated message. Please do not reply to this email.\n";
    $text .= "Contact support if you have any questions.\n\n";
    $text .= "Best regards,\n";
    $text .= "GovID Tracker Team\n";
    
    return $text;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Aadhaar Renewals - GovID Tracker</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
:root {
    --primary: #1a4f8c;
    --primary-dark: #0d3a6c;
    --primary-light: #4a90e2;
    --secondary: #2ecc71;
    --accent: #e74c3c;
    --warning: #f39c12;
    --warning-light: #fef5e7;
    --danger-light: #fdeaea;
    --light: #f8f9fa;
    --dark: #343a40;
    --gray: #6c757d;
    --light-gray: #e9ecef;
    --sidebar-width: 280px;
    --header-height: 80px;
    --shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
    --shadow-lg: 0 10px 25px rgba(0, 0, 0, 0.15);
    --transition: all 0.3s ease;
    --border-radius: 12px;
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
}

body {
    background-color: #f5f7fa;
    color: var(--dark);
    line-height: 1.6;
    overflow-x: hidden;
}

/* Sidebar */
.sidebar {
    position: fixed;
    top: 0;
    left: 0;
    width: var(--sidebar-width);
    height: 100vh;
    background: linear-gradient(180deg, var(--primary-dark), var(--primary));
    color: white;
    padding: 2rem 0;
    z-index: 1001;
    overflow-y: auto;
    box-shadow: var(--shadow-lg);
    transition: var(--transition);
}

.logo {
    display: flex;
    align-items: center;
    gap: 1rem;
    padding: 0 1.5rem;
    margin-bottom: 2rem;
}

.logo-icon {
    width: 40px;
    height: 40px;
    background: rgba(255, 255, 255, 0.2);
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: bold;
    font-size: 1.2rem;
}

.logo-text {
    font-size: 1.3rem;
    font-weight: 700;
}

.nav-links {
    list-style: none;
    padding: 0 1rem;
}

.nav-links li {
    margin-bottom: 0.5rem;
}

.nav-links a {
    color: white;
    text-decoration: none;
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 0.8rem 1rem;
    border-radius: var(--border-radius);
    background: rgba(255, 255, 255, 0.1);
    transition: var(--transition);
}

.nav-links a:hover,
.nav-links a.active {
    background: rgba(255, 255, 255, 0.2);
    transform: translateX(5px);
}

.nav-links i {
    width: 20px;
    text-align: center;
}

.doc-count {
    background: rgba(255, 255, 255, 0.2);
    padding: 0.2rem 0.5rem;
    border-radius: 12px;
    font-size: 0.7rem;
    min-width: 25px;
    text-align: center;
}

/* Header */
.header {
    position: fixed;
    top: 0;
    left: var(--sidebar-width);
    right: 0;
    height: var(--header-height);
    background: white;
    box-shadow: var(--shadow);
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 2rem;
    z-index: 1000;
    transition: var(--transition);
}

.header-left {
    display: flex;
    align-items: center;
    gap: 1rem;
}

.header-left h1 {
    font-size: 1.5rem;
    font-weight: 600;
    color: var(--primary);
}

.header-right {
    display: flex;
    align-items: center;
    gap: 1.5rem;
}

.user-info {
    display: flex;
    align-items: center;
    gap: 1rem;
}

.user-avatar {
    width: 45px;
    height: 45px;
    background: linear-gradient(135deg, var(--primary), var(--primary-light));
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    font-weight: bold;
    font-size: 1.1rem;
    box-shadow: var(--shadow);
}

.user-details {
    display: flex;
    flex-direction: column;
}

.user-name {
    font-weight: 600;
    color: var(--dark);
}

.user-role {
    font-size: 0.8rem;
    color: var(--gray);
}

.logout-btn {
    background: var(--accent);
    color: white;
    border: none;
    padding: 0.6rem 1.2rem;
    border-radius: 8px;
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 0.5rem;
    transition: var(--transition);
    font-weight: 500;
}

.logout-btn:hover {
    background: #c0392b;
    transform: translateY(-2px);
}

/* Main Content */
.main-content {
    margin-left: var(--sidebar-width);
    margin-top: var(--header-height);
    padding: 2rem;
    min-height: calc(100vh - var(--header-height));
    transition: var(--transition);
}

.page-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 2rem;
}

.page-title {
    font-size: 1.8rem;
    font-weight: 700;
    color: var(--primary-dark);
}

.page-actions {
    display: flex;
    gap: 1rem;
}

.action-btn {
    background: var(--primary);
    color: white;
    border: none;
    padding: 0.8rem 1.5rem;
    border-radius: 8px;
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 0.5rem;
    transition: var(--transition);
    font-weight: 500;
}

.action-btn:hover {
    background: var(--primary-dark);
    transform: translateY(-2px);
}

.action-btn.secondary {
    background: var(--light-gray);
    color: var(--dark);
}

.action-btn.secondary:hover {
    background: #dee2e6;
}

.action-btn.success {
    background: var(--secondary);
    color: white;
}

.action-btn.success:hover {
    background: #27ae60;
}

.action-btn.warning {
    background: var(--warning);
    color: white;
}

.action-btn.warning:hover {
    background: #e67e22;
}

/* Email Actions Section */
.email-actions {
    background: white;
    border-radius: var(--border-radius);
    padding: 1.5rem;
    box-shadow: var(--shadow);
    margin-bottom: 2rem;
    border-left: 4px solid var(--primary);
}

.email-actions h3 {
    color: var(--primary-dark);
    margin-bottom: 1rem;
    display: flex;
    align-items: center;
    gap: 0.5rem;
}

.email-buttons {
    display: flex;
    gap: 1rem;
    flex-wrap: wrap;
}

.email-btn {
    padding: 0.8rem 1.5rem;
    border: none;
    border-radius: 8px;
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 0.5rem;
    font-weight: 500;
    transition: var(--transition);
    text-decoration: none;
    color: white;
}

.email-btn.test {
    background: var(--warning);
}

.email-btn.test:hover {
    background: #e67e22;
}

.email-btn.reminder {
    background: var(--secondary);
}

.email-btn.reminder:hover {
    background: #27ae60;
}

/* Alert Messages */
.alert {
    padding: 1rem 1.5rem;
    border-radius: var(--border-radius);
    margin-bottom: 1.5rem;
    display: flex;
    align-items: center;
    gap: 1rem;
    animation: slideIn 0.5s ease;
}

.alert-success {
    background: #d4edda;
    color: #155724;
    border-left: 4px solid #28a745;
}

.alert-error {
    background: #f8d7da;
    color: #721c24;
    border-left: 4px solid #dc3545;
}

@keyframes slideIn {
    from { transform: translateY(-20px); opacity: 0; }
    to { transform: translateY(0); opacity: 1; }
}

/* Stats Cards */
.stats-section {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
    gap: 1.5rem;
    margin-bottom: 2rem;
}

.stat-card {
    background: white;
    border-radius: var(--border-radius);
    padding: 1.5rem;
    box-shadow: var(--shadow);
    display: flex;
    align-items: center;
    gap: 1rem;
    transition: var(--transition);
    border-left: 4px solid var(--primary);
}

.stat-card:hover {
    transform: translateY(-5px);
    box-shadow: var(--shadow-lg);
}

.stat-card.warning {
    border-left-color: var(--warning);
}

.stat-card.danger {
    border-left-color: var(--accent);
}

.stat-icon {
    width: 50px;
    height: 50px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.2rem;
    color: white;
}

.stat-icon.primary {
    background: linear-gradient(135deg, var(--primary), var(--primary-light));
}

.stat-icon.warning {
    background: linear-gradient(135deg, var(--warning), #e67e22);
}

.stat-icon.danger {
    background: linear-gradient(135deg, var(--accent), #c0392b);
}

.stat-content h3 {
    font-size: 1.8rem;
    font-weight: 700;
    margin-bottom: 0.2rem;
}

.stat-content p {
    color: var(--gray);         
    font-size: 0.9rem;
}

/* Renewal Status Tabs */
.status-tabs {
    display: flex;
    gap: 1rem;
    margin-bottom: 2rem;
    border-bottom: 1px solid var(--light-gray);
    padding-bottom: 1rem;
}

.status-tab {
    padding: 0.8rem 1.5rem;
    border: none;
    background: none;
    border-radius: 8px;
    cursor: pointer;
    font-weight: 500;
    transition: var(--transition);
    display: flex;
    align-items: center;
    gap: 0.5rem;
}

.status-tab.active {
    background: var(--primary);
    color: white;
}

.status-tab:hover:not(.active) {
    background: var(--light-gray);
}

.tab-badge {
    background: rgba(255, 255, 255, 0.2);
    padding: 0.2rem 0.5rem;
    border-radius: 12px;
    font-size: 0.7rem;
}

/* Documents Grid */
.documents-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(350px, 1fr));
    gap: 1.5rem;
    margin-bottom: 2rem;
}

.document-card {
    background: white;
    border-radius: var(--border-radius);
    padding: 1.5rem;
    box-shadow: var(--shadow);
    transition: var(--transition);
    position: relative;
    border-top: 4px solid var(--warning);
}

.document-card.under18 {
    border-top-color: var(--accent);
}

.document-card:hover {
    transform: translateY(-5px);
    box-shadow: var(--shadow-lg);
}

.doc-header {
    display: flex;
    align-items: flex-start;
    gap: 1rem;
    margin-bottom: 1rem;
}

.doc-icon {
    width: 50px;
    height: 50px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.5rem;
    color: white;
    background: var(--warning);
    flex-shrink: 0;
}

.document-card.under18 .doc-icon {
    background: var(--accent);
}

.doc-info {
    flex: 1;
}

.doc-info h3 {
    color: var(--dark);
    margin-bottom: 0.5rem;
    font-size: 1.2rem;
}

.doc-meta {
    display: flex;
    flex-direction: column;
    gap: 0.3rem;
    margin-bottom: 0.5rem;
}

.meta-item {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    font-size: 0.85rem;
    color: var(--gray);
}

.badge {
    display: inline-block;
    padding: 0.4rem 0.8rem;
    border-radius: 20px;
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: capitalize;
}

.badge-approaching {
    background: var(--warning-light);
    color: #d68910;
    animation: pulse 2s infinite;
}

.badge-under18 {
    background: var(--danger-light);
    color: var(--accent);
}

@keyframes pulse {
    0%, 50% { opacity: 1; }
    51%, 100% { opacity: 0.7; }
}

.doc-actions {
    display: flex;
    gap: 0.5rem;
    margin-top: 1rem;
    flex-wrap: wrap;
}

.doc-btn {
    padding: 0.5rem 1rem;
    border: 1px solid var(--light-gray);
    background: white;
    border-radius: 5px;
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 0.3rem;
    font-size: 0.8rem;
    transition: var(--transition);
    flex: 1;
    justify-content: center;
    text-decoration: none;
    color: inherit;
}

.doc-btn:hover {
    background: var(--light);
}

.doc-btn.primary {
    background: var(--primary);
    color: white;
    border-color: var(--primary);
}

.doc-btn.primary:hover {
    background: var(--primary-dark);
}

.doc-btn.success {
    background: var(--secondary);
    color: white;
    border-color: var(--secondary);
}

.doc-btn.success:hover {
    background: #27ae60;
}

.timer {
    font-weight: bold;
    color: var(--warning);
}

/* Empty State */
.empty-state {
    text-align: center;
    background: white;
    border-radius: var(--border-radius);
    padding: 3rem;
    box-shadow: var(--shadow);
    margin-top: 2rem;
}

.empty-icon {
    font-size: 4rem;
    color: var(--light-gray);
    margin-bottom: 1rem;
}

.empty-state h3 {
    margin-bottom: 0.5rem;
    color: var(--dark);
}

.empty-state p {
    color: var(--gray);
    margin-bottom: 1.5rem;
}

/* Email Notification Style */
.email-notification {
    background: linear-gradient(135deg, #e8f4fd, #d1ecf1);
    border-left: 5px solid #17a2b8;
    padding: 1.5rem;
    border-radius: var(--border-radius);
    box-shadow: var(--shadow);
    margin-bottom: 2rem;
    display: flex;
    align-items: center;
    gap: 1rem;
}

.email-notification i {
    font-size: 2rem;
    color: #17a2b8;
}

.email-notification-content h4 {
    color: #0c5460;
    margin-bottom: 0.5rem;
}

.email-notification-content p {
    color: #0c5460;
    margin: 0;
}

/* Responsive Design */
@media (max-width: 992px) {
    .sidebar {
        width: 70px;
        overflow: hidden;
    }
    
    .sidebar .logo-text,
    .sidebar .nav-links span:first-child {
        display: none;
    }
    
    .main-content {
        margin-left: 70px;
    }
    
    .header {
        left: 70px;
    }
    
    .stats-section {
        grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
    }
}

@media (max-width: 768px) {
    .sidebar {
        transform: translateX(-100%);
    }
    
    .sidebar.active {
        transform: translateX(0);
    }
    
    .main-content {
        margin-left: 0;
    }
    
    .header {
        left: 0;
    }
    
    .documents-grid {
        grid-template-columns: 1fr;
    }
    
    .page-header {
        flex-direction: column;
        align-items: flex-start;
        gap: 1rem;
    }
    
    .page-actions {
        width: 100%;
        justify-content: space-between;
    }
    
    .status-tabs {
        flex-wrap: wrap;
    }
    
    .doc-actions {
        flex-direction: column;
    }
    
    .email-buttons {
        flex-direction: column;
    }
    
    .email-btn {
        justify-content: center;
    }
}

@media (max-width: 480px) {
    .header {
        padding: 0 1rem;
    }
    
    .main-content {
        padding: 1rem;
    }
    
    .document-card,
    .empty-state {
        padding: 1.2rem;
    }
    
    .stats-section {
        grid-template-columns: 1fr;
    }
    
    .doc-meta {
        flex-direction: column;
        gap: 0.5rem;
    }
    
    .user-details {
        display: none;
    }
}

/* Mobile Toggle */
.menu-toggle {
    display: none;
    background: none;
    border: none;
    color: var(--primary);
    font-size: 1.5rem;
    cursor: pointer;
}

@media (max-width: 768px) {
    .menu-toggle {
        display: block;
    }
}
</style>
</head>
<body>

<!-- Sidebar -->
<div class="sidebar" id="sidebar">
    <div class="logo">
        <div class="logo-icon">GID</div>
        <div class="logo-text">GovID Tracker</div>
    </div>
    <ul class="nav-links">
        <li><a href="dashboard.php"><i class="fas fa-home"></i> <span>Dashboard</span></a></li>
        <li><a href="aadhaar.php"><i class="fas fa-id-card"></i> <span>Aadhaar</span></a></li>
        <li><a href="renewals.php" class="active"><i class="fas fa-sync-alt"></i> <span>Renewals</span> <span class="doc-count"><?= $total_renewals ?></span></a></li>
        <li><a href="pan.php"><i class="fas fa-credit-card"></i> <span>PAN</span></a></li>
        <li><a href="passport.php"><i class="fas fa-passport"></i> <span>Passport</span></a></li>
    </ul>
</div>

<!-- Header -->
<header class="header">
    <div class="header-left">
        <button class="menu-toggle" id="menuToggle">
            <i class="fas fa-bars"></i>
        </button>
        <h1>Renewal Dashboard</h1>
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
                <span class="user-role">Verified User</span>
            </div>
        </div>
        <form action="logout.php" method="POST">
            <button type="submit" class="logout-btn">
                <i class="fas fa-sign-out-alt"></i> Logout
            </button>
        </form>
    </div>
</header>

<!-- Main Content -->
<main class="main-content">
    <div class="page-header">
        <h1 class="page-title">Aadhaar Renewal Management</h1>
        <div class="page-actions">
            <button class="action-btn secondary" onclick="refreshPage()">
                <i class="fas fa-sync"></i> Refresh
            </button>
            <button class="action-btn" onclick="window.location.href='aadhaar.php'">
                <i class="fas fa-list"></i> View All Aadhaar
            </button>
        </div>
    </div>

    <!-- Alert Messages -->
    <?php if (isset($_SESSION['email_success'])): ?>
    <div class="alert alert-success">
        <i class="fas fa-check-circle"></i>
        <div><?= $_SESSION['email_success'] ?></div>
    </div>
    <?php unset($_SESSION['email_success']); endif; ?>

    <?php if (isset($_SESSION['email_error'])): ?>
    <div class="alert alert-error">
        <i class="fas fa-exclamation-triangle"></i>
        <div><?= $_SESSION['email_error'] ?></div>
    </div>
    <?php unset($_SESSION['email_error']); endif; ?>

    <!-- Email Actions Section -->
    <section class="email-actions">
        <h3><i class="fas fa-paper-plane"></i> Instant Email Notifications</h3>
        <div class="email-buttons">
            <form method="POST" style="display: inline;">
                <button type="submit" name="send_test_email" class="email-btn test">
                    <i class="fas fa-vial"></i> Send Test Email
                </button>
            </form>
            
            <form method="POST" style="display: inline;">
                <button type="submit" name="send_reminder_email" class="email-btn reminder">
                    <i class="fas fa-bell"></i> Send Renewal Reminder
                </button>
            </form>
            
            <a href="mailto:<?= htmlspecialchars($user_email) ?>?subject=Aadhaar Renewal Reminder" class="email-btn primary">
                <i class="fas fa-envelope"></i> Manual Email
            </a>
        </div>
        <p style="margin-top: 1rem; color: var(--gray); font-size: 0.9rem;">
            <i class="fas fa-info-circle"></i> Test email sends a sample, reminder email sends actual renewal details to <?= htmlspecialchars($user_email) ?>
        </p>
    </section>

    <!-- Auto Email Notification -->
    <?php if (isset($_SESSION['auto_email_sent'])): ?>
    <div class="email-notification">
        <i class="fas fa-paper-plane"></i>
        <div class="email-notification-content">
            <h4>Auto-Reminder Sent Successfully</h4>
            <p>We've automatically sent a renewal reminder to your email address: <?= htmlspecialchars($user_email) ?></p>
        </div>
    </div>
    <?php unset($_SESSION['auto_email_sent']); endif; ?>

    <!-- Stats Section -->
    <section class="stats-section">
        <div class="stat-card">
            <div class="stat-icon primary">
                <i class="fas fa-clock"></i>
            </div>
            <div class="stat-content">
                <h3><?= $total_renewals ?></h3>
                <p>Total Renewals Needed</p>
            </div>
        </div>
        <div class="stat-card warning">
            <div class="stat-icon warning">
                <i class="fas fa-exclamation-triangle"></i>
            </div>
            <div class="stat-content">
                <h3><?= $approaching_count ?></h3>
                <p>Approaching Renewal</p>
            </div>
        </div>
        <div class="stat-card danger">
            <div class="stat-icon danger">
                <i class="fas fa-user-clock"></i>
            </div>
            <div class="stat-content">
                <h3><?= $under18_count ?></h3>
                <p>Under 18 Documents</p>
            </div>
        </div>
    </section>

    <!-- Status Tabs -->
    <div class="status-tabs">
        <button class="status-tab active" data-filter="all">
            <i class="fas fa-layer-group"></i> All Renewals
            <span class="tab-badge"><?= $total_renewals ?></span>
        </button>
        <button class="status-tab" data-filter="approaching">
            <i class="fas fa-hourglass-half"></i> Approaching
            <span class="tab-badge"><?= $approaching_count ?></span>
        </button>
        <button class="status-tab" data-filter="under18">
            <i class="fas fa-user-clock"></i> Under 18
            <span class="tab-badge"><?= $under18_count ?></span>
        </button>
    </div>

    <!-- Renewal Documents List -->
    <?php if (empty($filtered_docs)): ?>
        <section class="empty-state">
            <div class="empty-icon">
                <i class="fas fa-check-circle"></i>
            </div>
            <h3>No Renewals Needed 🎉</h3>
            <p>All your Aadhaar documents are up to date and don't require renewal at this time.</p>
            <button class="action-btn" onclick="window.location.href='aadhaar.php'">
                <i class="fas fa-eye"></i> View All Documents
            </button>
        </section>
    <?php else: ?>
        <div class="documents-grid">
            <?php foreach ($filtered_docs as $doc): ?>
            <div class="document-card <?= $doc['status'] === 'under18' ? 'under18' : '' ?>" data-status="<?= $doc['status'] ?>">
                <div class="doc-header">
                    <div class="doc-icon">
                        <i class="fas fa-address-card"></i>
                    </div>
                    <div class="doc-info">
                        <h3><?= htmlspecialchars($doc['document_name'] ?? 'Aadhaar Card'); ?></h3>
                        <div class="doc-meta">
                            <div class="meta-item">
                                <i class="fas fa-user"></i>
                                <span><?= htmlspecialchars($doc['full_name']); ?></span>
                            </div>
                            <div class="meta-item">
                                <i class="fas fa-hashtag"></i>
                                <span><?= htmlspecialchars($doc['aadhaar_number']); ?></span>
                            </div>
                            <div class="meta-item">
                                <i class="fas fa-calendar"></i>
                                <span>DOB: <?= htmlspecialchars($doc['date_of_birth']); ?></span>
                            </div>
                        </div>
                        <?php if ($doc['status'] === 'approaching'): ?>
                            <span class="badge badge-approaching">Renewal in <span class="timer" data-date="<?= $doc['renew_date']; ?>"></span></span>
                        <?php else: ?>
                            <span class="badge badge-under18">Under 18 (<?= $doc['days'] ?> days until 18)</span>
                        <?php endif; ?>
                    </div>
                </div>
                
                <div class="doc-actions">
                    <a href="<?= htmlspecialchars($doc['file_path']); ?>" target="_blank" class="doc-btn primary">
                        <i class="fas fa-eye"></i> View
                    </a>
                    <a href="<?= htmlspecialchars($doc['file_path']); ?>" download class="doc-btn success">
                        <i class="fas fa-download"></i> Download
                    </a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>

<script>
// Mobile menu toggle
const menuToggle = document.getElementById('menuToggle');
const sidebar = document.getElementById('sidebar');

menuToggle.addEventListener('click', () => {
    sidebar.classList.toggle('active');
});

// Close sidebar when clicking outside on mobile
document.addEventListener('click', (e) => {
    if (window.innerWidth <= 768) {
        if (!sidebar.contains(e.target) && !menuToggle.contains(e.target)) {
            sidebar.classList.remove('active');
        }
    }
});

// Handle window resize
window.addEventListener('resize', () => {
    if (window.innerWidth > 768) {
        sidebar.classList.remove('active');
    }
});

// ✅ Countdown Timer
document.querySelectorAll('.timer').forEach(timer => {
    const targetDate = new Date(timer.dataset.date).getTime();
    
    function updateTimer() {
        const now = new Date().getTime();
        const distance = targetDate - now;
        
        if (distance <= 0) {
            timer.innerHTML = "Now!";
            timer.closest('.badge-approaching').style.background = '#f8d7da';
            timer.closest('.badge-approaching').style.color = '#721c24';
            return;
        }
        
        const days = Math.floor(distance / (1000 * 60 * 60 * 24));
        const months = Math.floor(days / 30);
        const remainingDays = days % 30;
        
        if (months > 0) {
            timer.innerHTML = `${months} month${months > 1 ? 's' : ''} ${remainingDays} day${remainingDays !== 1 ? 's' : ''}`;
        } else {
            timer.innerHTML = `${days} day${days !== 1 ? 's' : ''}`;
            
            // Change color when less than 30 days remain
            if (days <= 30) {
                timer.closest('.badge-approaching').style.background = '#fff0cc';
                timer.closest('.badge-approaching').style.color = '#856404';
            }
        }
    }
    
    updateTimer();
    setInterval(updateTimer, 86400000); // Update daily
});

// Status Tab Filtering
document.querySelectorAll('.status-tab').forEach(tab => {
    tab.addEventListener('click', () => {
        // Update active tab
        document.querySelectorAll('.status-tab').forEach(t => t.classList.remove('active'));
        tab.classList.add('active');
        
        const filter = tab.dataset.filter;
        const cards = document.querySelectorAll('.document-card');
        
        cards.forEach(card => {
            if (filter === 'all') {
                card.style.display = 'block';
            } else {
                if (card.dataset.status === filter) {
                    card.style.display = 'block';
                } else {
                    card.style.display = 'none';
                }
            }
        });
    });
});

// Refresh page
function refreshPage() {
    window.location.reload();
}

// Add some interactive elements
document.addEventListener('DOMContentLoaded', function() {
    // Add hover effects to stat cards
    const statCards = document.querySelectorAll('.stat-card');
    statCards.forEach(card => {
        card.addEventListener('mouseenter', function() {
            this.style.transform = 'translateY(-5px)';
        });
        
        card.addEventListener('mouseleave', function() {
            this.style.transform = 'translateY(0)';
        });
    });
    
    // Add animation to welcome section
    const welcomeSection = document.querySelector('.page-header');
    welcomeSection.style.opacity = '0';
    welcomeSection.style.transform = 'translateY(20px)';
    
    setTimeout(() => {
        welcomeSection.style.transition = 'opacity 0.5s ease, transform 0.5s ease';
        welcomeSection.style.opacity = '1';
        welcomeSection.style.transform = 'translateY(0)';
    }, 300);
    
    // Auto-hide alerts after 5 seconds
    const alerts = document.querySelectorAll('.alert');
    alerts.forEach(alert => {
        setTimeout(() => {
            alert.style.transition = 'opacity 0.5s ease';
            alert.style.opacity = '0';
            setTimeout(() => alert.remove(), 500);
        }, 5000);
    });
});
</script>
</body>
</html>
