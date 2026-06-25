Here's the `voter.php` file for Voter ID management:

```php
<?php
// voter.php
require_once 'db_config.php';

session_start();
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.html');
    exit;
}

$user_name = $_SESSION['full_name'] ?? 'User';
$user_id = $_SESSION['user_id'] ?? '';
$profile_photo = $_SESSION['profile_photo'] ?? '';

$voter_documents = [];
$total_voter_count = 0;
$verified_count = 0;
$pending_count = 0;
$rejected_count = 0;

try {
    $count_stmt = $conn->prepare("SELECT COUNT(*) as count FROM voter_id WHERE user_id = ?");
    $count_stmt->bind_param("s", $user_id);
    $count_stmt->execute();
    $result = $count_stmt->get_result();
    $total_voter_count = $result->fetch_assoc()['count'] ?? 0;
    $count_stmt->close();

    $status_stmt = $conn->prepare("SELECT status, COUNT(*) as count FROM voter_id WHERE user_id = ? GROUP BY status");
    $status_stmt->bind_param("s", $user_id);
    $status_stmt->execute();
    $status_result = $status_stmt->get_result();
    
    while ($row = $status_result->fetch_assoc()) {
        if ($row['status'] === 'verified') $verified_count = $row['count'];
        if ($row['status'] === 'pending') $pending_count = $row['count'];
        if ($row['status'] === 'rejected') $rejected_count = $row['count'];
    }
    $status_stmt->close();

    $stmt = $conn->prepare("SELECT id, voter_number, epic_number, full_name, date_of_birth, gender, 
                           father_name, mother_name, address, constituency, assembly_constituency, 
                           part_number, serial_number, date_of_issue, issuing_authority, 
                           file_path, document_name, status, created_at 
                           FROM voter_id WHERE user_id = ? ORDER BY created_at DESC");
    $stmt->bind_param("s", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $voter_documents[] = $row;
    }
    $stmt->close();
    if (!$profile_photo) {
        try {
            $stmt = $conn->prepare("SELECT profile_photo FROM users WHERE user_id = ? LIMIT 1");
            $stmt->bind_param("s", $user_id);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res && $row = $res->fetch_assoc()) { $profile_photo = $row['profile_photo'] ?? ''; }
            $stmt->close();
        } catch (Exception $e2) {}
    }
} catch (Exception $e) {
    error_log("Error fetching voter ID documents: " . $e->getMessage());
    $error_message = "Unable to load documents. Please try again later.";
}

// ✅ Voter ID Update Check - Show reminder for address/constituency changes
function getVoterUpdateInfo($createdAt, $address) {
    if (!$createdAt) return null;
    
    try {
        $createDate = new DateTime($createdAt);
        $today = new DateTime();
        
        // Check if voter ID is older than 2 years (suggest review)
        $twoYearsLater = (clone $createDate)->modify('+2 years');
        
        if ($today >= $twoYearsLater) {
            $days_since_update = (int)$today->diff($twoYearsLater)->format('%r%a');
            return [
                'status' => 'review_due', 
                'days' => $days_since_update, 
                'review_date' => $twoYearsLater->format('Y-m-d'),
                'message' => 'Review voter details for updates',
                'reason' => 'Voter ID details should be reviewed every 2 years'
            ];
        }
    } catch (Exception $e) {
        error_log("Error calculating voter ID update info: " . $e->getMessage());
    }
    
    return null;
}

// ✅ Review reminder list
$review_docs = [];
foreach ($voter_documents as $doc) {
    $info = getVoterUpdateInfo($doc['created_at'], $doc['address']);
    if ($info) {
        $review_docs[] = array_merge($doc, $info);
    }
}

// Calculate upcoming reviews (documents created 1.5+ years ago)
$upcoming_reviews = [];
foreach ($voter_documents as $doc) {
    if ($doc['created_at']) {
        try {
            $createDate = new DateTime($doc['created_at']);
            $today = new DateTime();
            $eighteenMonthsAgo = (clone $today)->modify('-18 months');
            
            if ($createDate <= $eighteenMonthsAgo) {
                $twoYearMark = (clone $createDate)->modify('+2 years');
                $days_remaining = (int)$today->diff($twoYearMark)->format('%r%a');
                $upcoming_reviews[] = array_merge($doc, [
                    'review_date' => $twoYearMark->format('Y-m-d'),
                    'days_remaining' => $days_remaining,
                    'type' => 'review_due'
                ]);
            }
        } catch (Exception $e) {
            error_log("Error calculating upcoming review: " . $e->getMessage());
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
<title>Voter ID Documents - GovID Tracker</title>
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
    --warning-light: #fef5e7;
    --info: #3498db;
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
    --gradient-warning: linear-gradient(135deg, #f39c12, #e67e22);
    --gradient-success: linear-gradient(135deg, var(--secondary), var(--secondary-dark));
    --voter-color: #9b59b6;
    --voter-light: #f4ecf7;
    --voter-dark: #8e44ad;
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

/* Voter ID Specific Styles */
.voter-gradient {
    background: linear-gradient(135deg, var(--voter-color), var(--voter-dark)) !important;
}

.voter-light {
    background: var(--voter-light) !important;
}

.badge-voter {
    background: var(--voter-light);
    color: var(--voter-color);
    border: 1px solid #d2b4de;
}

.constituency-badge {
    background: linear-gradient(135deg, #e74c3c, #c0392b);
    color: white;
    padding: 0.2rem 0.6rem;
    border-radius: 12px;
    font-size: 0.7rem;
    font-weight: 600;
    margin: 0.1rem;
    display: inline-block;
}

.election-badge {
    background: linear-gradient(135deg, #27ae60, #229954);
    color: white;
    padding: 0.3rem 0.8rem;
    border-radius: 15px;
    font-size: 0.75rem;
    font-weight: 700;
    display: inline-block;
    margin-left: 0.5rem;
}

/* Enhanced Scrollbar */
::-webkit-scrollbar {
    width: 6px;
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

/* ===== ENHANCED PROFESSIONAL SIDEBAR ===== */
.sidebar {
    position: fixed;
    top: 0;
    left: 0;
    width: var(--sidebar-width);
    height: 100vh;
    background: var(--gradient-sidebar);
    color: white;
    padding: 1.25rem 0;
    z-index: 1001;
    transition: var(--transition-smooth);
    overflow: hidden;
    box-shadow: var(--shadow-xl);
    display: flex;
    flex-direction: column;
    backdrop-filter: blur(15px);
    border-right: 1px solid rgba(255, 255, 255, 0.1);
}

.sidebar::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    background: 
        radial-gradient(circle at 20% 80%, rgba(74, 144, 226, 0.1) 0%, transparent 50%),
        radial-gradient(circle at 80% 20%, rgba(42, 157, 244, 0.08) 0%, transparent 50%);
    pointer-events: none;
}

/* Collapsed State */
.sidebar.collapsed {
    width: var(--sidebar-collapsed);
}

.sidebar.collapsed .logo-text,
.sidebar.collapsed .nav-text,
.sidebar.collapsed .doc-count,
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

/* Sidebar Header - Fixed Alignment */
.sidebar-header {
    padding: 0 1.5rem 1.25rem;
    border-bottom: 1px solid rgba(255, 255, 255, 0.15);
    margin-bottom: 1rem;
    position: relative;
    flex-shrink: 0;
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
    padding: 0.5rem 0;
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
    background: linear-gradient(135deg, #ffffff, #e3f2fd);
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
    background-clip: text;
    letter-spacing: -0.3px;
    white-space: nowrap;
    overflow: hidden;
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
    flex-shrink: 0;
}

.toggle-sidebar:hover {
    background: rgba(255, 255, 255, 0.2);
    transform: rotate(180deg) scale(1.05);
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
}

/* Navigation Sections - Fixed Alignment */
.nav-section {
    margin-bottom: 1.5rem;
    flex-shrink: 0;
}

.section-label {
    font-size: 0.7rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.8px;
    color: rgba(255, 255, 255, 0.6);
    margin: 0 1.5rem 0.75rem;
    transition: var(--transition);
    white-space: nowrap;
    overflow: hidden;
}

.nav-links {
    list-style: none;
    padding: 0 0.75rem;
    flex-grow: 1;
    overflow-y: auto;
    overflow-x: hidden;
}

.nav-links::-webkit-scrollbar {
    width: 3px;
}

.nav-links::-webkit-scrollbar-thumb {
    background: rgba(255, 255, 255, 0.2);
    border-radius: 3px;
}

.nav-links li {
    margin-bottom: 0.3rem;
    position: relative;
}

.nav-links a {
    color: white;
    text-decoration: none;
    display: flex;
    align-items: center;
    padding: 0.75rem 1rem;
    border-radius: var(--border-radius-sm);
    background: rgba(255, 255, 255, 0.05);
    transition: var(--transition-smooth);
    position: relative;
    overflow: hidden;
    border: 1px solid transparent;
    margin: 0 0.25rem;
    font-size: 0.85rem;
    min-height: 44px;
}

.nav-links a::before {
    content: '';
    position: absolute;
    top: 0;
    left: -100%;
    width: 100%;
    height: 100%;
    background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.12), transparent);
    transition: var(--transition);
}

.nav-links a:hover::before {
    left: 100%;
}

.nav-links a:hover {
    background: rgba(255, 255, 255, 0.09);
    transform: translateX(6px);
    border-color: rgba(255, 255, 255, 0.2);
    box-shadow: 
        0 4px 12px rgba(0, 0, 0, 0.1),
        inset 0 1px 0 rgba(255, 255, 255, 0.08);
}

.nav-links a.active {
    background: rgba(255, 255, 255, 0.15);
    box-shadow: 
        0 6px 18px rgba(0, 0, 0, 0.15),
        inset 0 1px 0 rgba(255, 255, 255, 0.15);
    border-color: rgba(255, 255, 255, 0.25);
    transform: translateX(6px);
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
    width: 20px;
    text-align: center;
    flex-shrink: 0;
    font-size: 1rem;
    transition: var(--transition);
    filter: drop-shadow(0 1px 2px rgba(0, 0, 0, 0.2));
}

.nav-links a:hover .nav-icon {
    transform: scale(1.1);
}

.nav-text {
    flex-grow: 1;
    margin-left: 0.75rem;
    transition: var(--transition-smooth);
    font-weight: 500;
    font-size: 0.85rem;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.doc-count {
    background: rgba(255, 255, 255, 0.18);
    padding: 0.2rem 0.5rem;
    border-radius: 10px;
    font-size: 0.7rem;
    min-width: 20px;
    text-align: center;
    transition: var(--transition);
    font-weight: 600;
    backdrop-filter: blur(12px);
    border: 1px solid rgba(255, 255, 255, 0.2);
    box-shadow: 0 1px 4px rgba(0, 0, 0, 0.1);
    flex-shrink: 0;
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

.nav-tooltip .doc-count {
    background: rgba(255, 255, 255, 0.22);
    font-size: 0.65rem;
}

/* Sidebar Footer - Fixed Alignment */
.sidebar-footer {
    padding: 1rem 1.5rem 0;
    border-top: 1px solid rgba(255, 255, 255, 0.15);
    margin-top: auto;
    position: relative;
    flex-shrink: 0;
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
    min-height: 60px;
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
    min-width: 0;
}

.user-name {
    font-weight: 600;
    font-size: 0.85rem;
    white-space: nowrap;
    margin-bottom: 0.15rem;
    overflow: hidden;
    text-overflow: ellipsis;
}

.user-email {
    font-size: 0.7rem;
    opacity: 0.8;
    white-space: nowrap;
    font-weight: 400;
    overflow: hidden;
    text-overflow: ellipsis;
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

.header-left {
    display: flex;
    align-items: center;
    gap: 1rem;
}

.menu-toggle {
    display: none;
    background: none;
    border: none;
    color: var(--primary);
    font-size: 1.3rem;
    cursor: pointer;
    padding: 0.5rem;
    border-radius: 6px;
    transition: var(--transition);
}

.menu-toggle:hover {
    background: var(--primary-ultralight);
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

.logout-btn {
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

.logout-btn:hover {
    background: linear-gradient(135deg, var(--accent-light), var(--accent));
    transform: translateY(-2px);
    box-shadow: 0 6px 16px rgba(231, 76, 60, 0.35);
}

/* Search Bar */
.search-container {
    position: relative;
    flex: 1;
    max-width: 400px;
}

.search-box {
    width: 100%;
    padding: 0.7rem 1rem 0.7rem 2.5rem;
    border: 1px solid var(--light-gray);
    border-radius: var(--border-radius-sm);
    background: white;
    font-size: 0.85rem;
    transition: var(--transition);
    box-shadow: var(--shadow);
}

.search-box:focus {
    outline: none;
    border-color: var(--primary-light);
    box-shadow: 0 0 0 3px rgba(74, 144, 226, 0.1);
}

.search-icon {
    position: absolute;
    left: 0.8rem;
    top: 50%;
    transform: translateY(-50%);
    color: var(--gray);
    font-size: 0.9rem;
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

/* Page Header */
.page-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 2rem;
    animation: slideDown 0.6s ease;
}

@keyframes slideDown {
    from {
        opacity: 0;
        transform: translateY(-20px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

.page-title {
    font-size: 1.8rem;
    font-weight: 800;
    color: var(--dark);
    display: flex;
    align-items: center;
    gap: 0.8rem;
}

.page-title::before {
    content: '';
    width: 4px;
    height: 28px;
    background: var(--gradient-primary);
    border-radius: 2px;
}

.page-actions {
    display: flex;
    gap: 1rem;
}

.action-btn {
    background: var(--gradient-primary);
    color: white;
    border: none;
    padding: 0.8rem 1.5rem;
    border-radius: var(--border-radius-sm);
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 0.5rem;
    transition: var(--transition);
    font-weight: 600;
    font-size: 0.9rem;
    box-shadow: var(--shadow);
}

.action-btn:hover {
    transform: translateY(-3px);
    box-shadow: var(--shadow-lg);
}

.action-btn.success {
    background: var(--gradient-success);
}

.action-btn.voter {
    background: linear-gradient(135deg, var(--voter-color), var(--voter-dark));
}

.action-btn.voter:hover {
    background: linear-gradient(135deg, var(--voter-dark), var(--voter-color));
}

.action-btn.outline {
    background: white;
    color: var(--primary);
    border: 2px solid var(--primary);
}

.action-btn.outline:hover {
    background: var(--primary-ultralight);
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

.stat-card.success::before {
    background: var(--gradient-success);
}

.stat-card.warning::before {
    background: var(--gradient-warning);
}

.stat-card.info::before {
    background: linear-gradient(135deg, var(--info), #2980b9);
}

.stat-card.danger::before {
    background: var(--gradient-accent);
}

.stat-card.voter::before {
    background: linear-gradient(135deg, var(--voter-color), var(--voter-dark));
}

.stat-card.review::before {
    background: var(--gradient-warning);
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

.stat-card.voter .stat-icon {
    background: linear-gradient(135deg, var(--voter-color), var(--voter-dark));
}

.stat-card.review .stat-icon {
    background: var(--gradient-warning);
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

.stat-card.voter .stat-content h3 {
    background: linear-gradient(135deg, var(--voter-color), var(--voter-dark));
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
}

.stat-card.review .stat-content h3 {
    background: var(--gradient-warning);
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
}

.stat-content p {
    color: var(--gray);
    font-size: 0.9rem;
    font-weight: 500;
}

/* Enhanced Review Box */
.review-box {
    background: linear-gradient(135deg, #fff9e6, #fff3cd);
    border-left: 5px solid var(--warning);
    padding: 1.5rem;
    border-radius: var(--border-radius);
    box-shadow: var(--shadow);
    margin-bottom: 2rem;
    position: relative;
    overflow: hidden;
    animation: pulseGlow 2s infinite;
}

@keyframes pulseGlow {
    0%, 100% { box-shadow: var(--shadow); }
    50% { box-shadow: 0 0 20px rgba(243, 156, 18, 0.3); }
}

.review-box::before {
    content: "";
    position: absolute;
    top: -50%;
    right: -50%;
    width: 100%;
    height: 200%;
    background: linear-gradient(45deg, transparent, rgba(255, 255, 255, 0.4), transparent);
    transform: rotate(45deg);
    animation: shine 3s infinite;
}

@keyframes shine {
    0% { transform: translateX(-100%) rotate(45deg); }
    100% { transform: translateX(100%) rotate(45deg); }
}

.review-header {
    display: flex;
    align-items: center;
    gap: 1rem;
    margin-bottom: 1rem;
}

.review-icon {
    width: 50px;
    height: 50px;
    background: var(--warning);
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    font-size: 1.5rem;
    animation: pulse 2s infinite;
    box-shadow: 0 4px 15px rgba(243, 156, 18, 0.3);
}

@keyframes pulse {
    0%, 100% { transform: scale(1); }
    50% { transform: scale(1.1); }
}

.review-content h3 {
    color: var(--warning);
    margin-bottom: 0.3rem;
    font-size: 1.3rem;
    font-weight: 700;
}

.review-content p {
    color: #856404;
    font-size: 0.9rem;
}

.review-list {
    margin-top: 1rem;
}

.review-item {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 1rem;
    background: rgba(255, 255, 255, 0.8);
    border-radius: 8px;
    margin-bottom: 0.8rem;
    border: 1px solid #ffeaa7;
    transition: var(--transition);
    backdrop-filter: blur(10px);
}

.review-item:hover {
    transform: translateX(5px);
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
}

.review-info {
    flex: 1;
}

.review-name {
    font-weight: 700;
    color: var(--dark);
    margin-bottom: 0.3rem;
    display: flex;
    align-items: center;
    gap: 0.5rem;
}

.review-details {
    color: var(--gray);
    font-size: 0.85rem;
    display: flex;
    flex-wrap: wrap;
    gap: 1rem;
}

.review-timer {
    text-align: right;
}

.timer-badge {
    background: var(--warning);
    color: white;
    padding: 0.6rem 1.2rem;
    border-radius: 20px;
    font-weight: 700;
    font-size: 0.9rem;
    display: inline-block;
    box-shadow: 0 3px 10px rgba(243, 156, 18, 0.3);
}

.timer {
    font-weight: 800;
}

/* Upcoming Reviews Section */
.upcoming-section {
    background: white;
    border-radius: var(--border-radius);
    padding: 1.5rem;
    box-shadow: var(--shadow);
    margin-bottom: 2rem;
    border-left: 4px solid var(--info);
}

.upcoming-header {
    display: flex;
    align-items: center;
    gap: 0.8rem;
    margin-bottom: 1rem;
}

.upcoming-icon {
    width: 40px;
    height: 40px;
    background: var(--info);
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    font-size: 1.2rem;
}

.upcoming-header h3 {
    color: var(--info);
    font-size: 1.2rem;
    font-weight: 700;
}

.upcoming-list {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
    gap: 1rem;
}

.upcoming-item {
    padding: 1rem;
    background: var(--primary-ultralight);
    border-radius: 8px;
    border: 1px solid var(--primary-light);
    transition: var(--transition);
}

.upcoming-item:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow);
}

.upcoming-name {
    font-weight: 600;
    color: var(--dark);
    margin-bottom: 0.5rem;
}

.upcoming-details {
    font-size: 0.85rem;
    color: var(--gray);
    margin-bottom: 0.5rem;
}

.upcoming-timer {
    font-size: 0.8rem;
    color: var(--info);
    font-weight: 600;
}

/* Enhanced Documents Grid */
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
    border-top: 4px solid var(--voter-color);
    overflow: hidden;
}

.document-card::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 4px;
    background: linear-gradient(135deg, var(--voter-color), var(--voter-dark));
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
    background: linear-gradient(135deg, var(--voter-color), var(--voter-dark));
    flex-shrink: 0;
    box-shadow: 0 4px 12px rgba(155, 89, 182, 0.3);
}

.doc-info {
    flex: 1;
}

.doc-info h3 {
    color: var(--dark);
    margin-bottom: 0.5rem;
    font-size: 1.2rem;
    font-weight: 700;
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

.constituency-info {
    display: flex;
    flex-wrap: wrap;
    gap: 0.3rem;
    margin: 0.5rem 0;
}

.badge {
    display: inline-block;
    padding: 0.4rem 0.8rem;
    border-radius: 20px;
    font-size: 0.75rem;
    font-weight: 700;
    text-transform: capitalize;
    box-shadow: 0 2px 5px rgba(0, 0, 0, 0.1);
}

.badge-verified {
    background: #e8f5e8;
    color: var(--secondary);
    border: 1px solid #c3e6cb;
}

.badge-pending {
    background: #fff3cd;
    color: var(--warning);
    border: 1px solid #ffeaa7;
}

.badge-rejected {
    background: #f8d7da;
    color: var(--accent);
    border: 1px solid #f5c6cb;
}

.badge-review_due {
    background: #fff0cc;
    color: #d68910;
    border: 1px solid #f7dc6f;
    animation: blink 2s infinite;
}

.badge-voter {
    background: var(--voter-light);
    color: var(--voter-color);
    border: 1px solid #d2b4de;
}

@keyframes blink {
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
    border-radius: 6px;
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
    font-weight: 500;
}

.doc-btn:hover {
    background: var(--light);
    transform: translateY(-1px);
}

.doc-btn.primary {
    background: var(--gradient-primary);
    color: white;
    border: none;
    box-shadow: 0 2px 8px rgba(26, 79, 140, 0.3);
}

.doc-btn.primary:hover {
    box-shadow: 0 4px 12px rgba(26, 79, 140, 0.4);
}

.doc-btn.success {
    background: var(--gradient-success);
    color: white;
    border: none;
    box-shadow: 0 2px 8px rgba(46, 204, 113, 0.3);
}

.doc-btn.success:hover {
    box-shadow: 0 4px 12px rgba(46, 204, 113, 0.4);
}

.doc-btn.voter {
    background: linear-gradient(135deg, var(--voter-color), var(--voter-dark));
    color: white;
    border: none;
    box-shadow: 0 2px 8px rgba(155, 89, 182, 0.3);
}

.doc-btn.voter:hover {
    box-shadow: 0 4px 12px rgba(155, 89, 182, 0.4);
}

.doc-btn.danger {
    background: linear-gradient(135deg, var(--accent), var(--accent-light));
    color: white;
    border: none;
    box-shadow: 0 2px 8px rgba(231, 76, 60, 0.3);
}

.doc-btn.danger:hover {
    box-shadow: 0 4px 12px rgba(231, 76, 60, 0.4);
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
    background: linear-gradient(90deg, var(--voter-color), var(--primary));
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
    background: linear-gradient(135deg, var(--voter-color), var(--voter-dark));
    color: white;
}

.quick-actions .secondary {
    background: white;
    color: var(--dark);
    border: 1px solid var(--light-gray);
}

.quick-actions .primary:hover {
    background: linear-gradient(135deg, var(--voter-dark), var(--voter-color));
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
}

.quick-actions .secondary:hover {
    background: var(--light);
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
}

/* Modal Styles */
.modal {
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    background: rgba(0, 0, 0, 0.5);
    display: none;
    justify-content: center;
    align-items: center;
    z-index: 2000;
    backdrop-filter: blur(5px);
}

.modal-content {
    background: white;
    padding: 2rem;
    border-radius: var(--border-radius);
    box-shadow: var(--shadow-xl);
    max-width: 500px;
    width: 90%;
    position: relative;
    animation: modalSlideIn 0.3s ease;
}

@keyframes modalSlideIn {
    from {
        opacity: 0;
        transform: translateY(-50px) scale(0.9);
    }
    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

.modal-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 1.5rem;
    padding-bottom: 1rem;
    border-bottom: 1px solid var(--light-gray);
}

.modal-header h3 {
    color: var(--dark);
    font-size: 1.3rem;
    font-weight: 700;
}

.close {
    background: none;
    border: none;
    font-size: 1.5rem;
    cursor: pointer;
    color: var(--gray);
    transition: var(--transition);
    width: 32px;
    height: 32px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
}

.close:hover {
    color: var(--dark);
    background: var(--light-gray);
}

.doc-details {
    display: flex;
    flex-direction: column;
    gap: 1rem;
}

.detail-item {
    padding: 0.8rem 0;
    border-bottom: 1px solid var(--light-gray);
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.detail-item:last-child {
    border-bottom: none;
}

.detail-label {
    font-weight: 600;
    color: var(--dark);
}

.detail-value {
    color: var(--gray);
    text-align: right;
}

.modal-actions {
    display: flex;
    gap: 1rem;
    margin-top: 1.5rem;
    padding-top: 1rem;
    border-top: 1px solid var(--light-gray);
}

/* Loading States */
.loading {
    opacity: 0.7;
    pointer-events: none;
    position: relative;
}

.loading::after {
    content: '';
    position: absolute;
    top: 0;
    left: -100%;
    width: 100%;
    height: 100%;
    background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.4), transparent);
    animation: loading 1.5s infinite;
}

@keyframes loading {
    0% { left: -100%; }
    100% { left: 100%; }
}

.loading-spinner {
    display: inline-block;
    width: 20px;
    height: 20px;
    border: 2px solid #f3f3f3;
    border-top: 2px solid var(--primary);
    border-radius: 50%;
    animation: spin 1s linear infinite;
}

@keyframes spin {
    0% { transform: rotate(0deg); }
    100% { transform: rotate(360deg); }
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
    .sidebar .doc-count,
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
    
    .search-container {
        max-width: 300px;
    }
}

@media (max-width: 768px) {
    .sidebar {
        transform: translateX(-100%);
        width: 280px;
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
    
    .documents-grid {
        grid-template-columns: 1fr;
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
    
    .page-header {
        flex-direction: column;
        align-items: flex-start;
        gap: 1rem;
    }
    
    .page-actions {
        width: 100%;
        justify-content: space-between;
    }
    
    .review-item {
        flex-direction: column;
        align-items: flex-start;
        gap: 0.8rem;
    }
    
    .review-timer {
        text-align: left;
        width: 100%;
    }
    
    .upcoming-list {
        grid-template-columns: 1fr;
    }
    
    .search-container {
        max-width: 100%;
        order: -1;
        width: 100%;
        margin-bottom: 1rem;
    }
    
    .header-right {
        flex-wrap: wrap;
        justify-content: flex-end;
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
    
    .user-details {
        display: none;
    }
    
    .page-actions {
        flex-direction: column;
        width: 100%;
    }
    
    .action-btn {
        width: 100%;
        justify-content: center;
    }
    
    .doc-actions {
        flex-direction: column;
    }
    
    .modal-content {
        padding: 1.5rem;
        width: 95%;
    }
    
    .modal-actions {
        flex-direction: column;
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

/* Filter and Search Section */
.filter-section {
    background: white;
    border-radius: var(--border-radius);
    padding: 1.5rem;
    box-shadow: var(--shadow);
    margin-bottom: 2rem;
    display: flex;
    gap: 1rem;
    flex-wrap: wrap;
    align-items: center;
}

.filter-group {
    display: flex;
    gap: 0.5rem;
    align-items: center;
}

.filter-label {
    font-weight: 600;
    color: var(--dark);
    font-size: 0.85rem;
}

.filter-select {
    padding: 0.5rem 1rem;
    border: 1px solid var(--light-gray);
    border-radius: var(--border-radius-sm);
    background: white;
    font-size: 0.85rem;
    transition: var(--transition);
}

.filter-select:focus {
    outline: none;
    border-color: var(--primary-light);
}

/* No Results State */
.no-results {
    text-align: center;
    padding: 3rem 2rem;
    color: var(--gray);
}

.no-results i {
    font-size: 3rem;
    margin-bottom: 1rem;
    opacity: 0.5;
}

.no-results h3 {
    margin-bottom: 0.5rem;
    color: var(--dark);
}

/* Success/Error Messages */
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
    from {
        opacity: 0;
        transform: translateY(-10px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

.alert-success {
    background: #e8f5e8;
    color: #155724;
    border: 1px solid #c3e6cb;
}

.alert-error {
    background: #f8d7da;
    color: #721c24;
    border: 1px solid #f5c6cb;
}

.alert-warning {
    background: #fff3cd;
    color: #856404;
    border: 1px solid #ffeaa7;
}
</style>
</head>
<body>

<!-- Sidebar Backdrop -->
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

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
    
    <div class="nav-section">
        <div class="section-label">Main Navigation</div>
        <ul class="nav-links">
            <li><a href="dashboard.php">
                <i class="fas fa-home nav-icon"></i>
                <span class="nav-text">Dashboard</span>
            </a></li>
            <li><a href="aadhaar.php">
                <i class="fas fa-id-card nav-icon"></i>
                <span class="nav-text">Aadhaar</span>
                <span class="doc-count">0</span>
            </a></li>
            <li><a href="pan.php">
                <i class="fas fa-credit-card nav-icon"></i>
                <span class="nav-text">PAN</span>
                <span class="doc-count">0</span>
            </a></li>
            <li><a href="passport.php">
                <i class="fas fa-passport nav-icon"></i>
                <span class="nav-text">Passport</span>
                <span class="doc-count">0</span>
            </a></li>
            <li><a href="driving.php">
                <i class="fas fa-id-card-alt nav-icon"></i>
                <span class="nav-text">Driving License</span>
                <span class="doc-count">0</span>
            </a></li>
            <li><a href="voter.php" class="active">
                <i class="fas fa-vote-yea nav-icon"></i>
                <span class="nav-text">Voter ID</span>
                <span class="doc-count"><?= $total_voter_count ?></span>
            </a></li>
        </ul>
    </div>
    
    <div class="sidebar-footer">
        <div class="user-info">
            <div class="user-avatar-small">
                <?php if (!empty($profile_photo)) { ?>
                    <img src="<?= htmlspecialchars($profile_photo); ?>" alt="" style="width:100%;height:100%;border-radius:50%;object-fit:cover;" />
                <?php } else { echo strtoupper(substr($user_name, 0, 1)); } ?>
            </div>
            <div class="user-details">
                <div class="user-name"><?= htmlspecialchars($user_name); ?></div>
                <div class="user-email">Verified User</div>
            </div>
        </div>
    </div>
</div>

<!-- Header -->
<header class="header" id="header">
    <div class="header-left">
        <button class="mobile-menu-toggle" id="mobileMenuToggle">
            <i class="fas fa-bars"></i>
        </button>
        <h1>Voter ID Documents</h1>
    </div>
    
    <div class="search-container">
        <i class="fas fa-search search-icon"></i>
        <input type="text" class="search-box" id="searchInput" placeholder="Search voter ID documents..." onkeyup="searchDocuments()">
    </div>
    
    <div class="header-right">
        <div class="user-info">
            <div class="user-avatar">
                <?php if (!empty($profile_photo)) { ?>
                    <img src="<?= htmlspecialchars($profile_photo); ?>" alt="" style="width:100%;height:100%;border-radius:50%;object-fit:cover;" />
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
<main class="main-content" id="mainContent">
    <?php if (isset($error_message)): ?>
        <div class="alert alert-error">
            <i class="fas fa-exclamation-circle"></i>
            <?= htmlspecialchars($error_message); ?>
        </div>
    <?php endif; ?>
    
    <?php if (isset($_GET['success']) && $_GET['success'] == 'uploaded'): ?>
        <div class="alert alert-success">
            <i class="fas fa-check-circle"></i>
            Voter ID document uploaded successfully!
        </div>
    <?php endif; ?>
    
    <?php if (isset($_GET['success']) && $_GET['success'] == 'deleted'): ?>
        <div class="alert alert-success">
            <i class="fas fa-check-circle"></i>
            Voter ID document deleted successfully!
        </div>
    <?php endif; ?>

    <div class="page-header">
        <h1 class="page-title">Your Voter ID Documents</h1>
        <div class="page-actions">
            <button class="action-btn voter" onclick="window.location.href='upload-voter.php'">
                <i class="fas fa-plus"></i> Add Voter ID
            </button>
            <button class="action-btn outline" onclick="refreshPage()">
                <i class="fas fa-sync-alt"></i> Refresh
            </button>
        </div>
    </div>

    <!-- Filter Section -->
    <div class="filter-section">
        <div class="filter-group">
            <span class="filter-label">Status:</span>
            <select class="filter-select" id="statusFilter" onchange="filterDocuments()">
                <option value="all">All Status</option>
                <option value="verified">Verified</option>
                <option value="pending">Pending</option>
                <option value="rejected">Rejected</option>
                <option value="review_due">Review Due</option>
            </select>
        </div>
        <div class="filter-group">
            <span class="filter-label">Constituency:</span>
            <select class="filter-select" id="constituencyFilter" onchange="filterDocuments()">
                <option value="all">All Constituencies</option>
                <?php
                $constituencies = array_unique(array_column($voter_documents, 'constituency'));
                foreach ($constituencies as $constituency):
                    if (!empty($constituency)):
                ?>
                <option value="<?= htmlspecialchars($constituency) ?>"><?= htmlspecialchars($constituency) ?></option>
                <?php endif; endforeach; ?>
            </select>
        </div>
        <div class="filter-group">
            <span class="filter-label">Sort by:</span>
            <select class="filter-select" id="sortFilter" onchange="sortDocuments()">
                <option value="newest">Newest First</option>
                <option value="oldest">Oldest First</option>
                <option value="name">Name A-Z</option>
                <option value="constituency">Constituency</option>
                <option value="status">Status</option>
            </select>
        </div>
    </div>

    <!-- Stats Section -->
    <section class="stats-section">
        <div class="stat-card voter">
            <div class="stat-icon">
                <i class="fas fa-vote-yea"></i>
            </div>
            <div class="stat-content">
                <h3><?= $total_voter_count ?></h3>
                <p>Total Voter IDs</p>
            </div>
        </div>
        <div class="stat-card success">
            <div class="stat-icon">
                <i class="fas fa-check-circle"></i>
            </div>
            <div class="stat-content">
                <h3><?= $verified_count ?></h3>
                <p>Verified Documents</p>
            </div>
        </div>
        <div class="stat-card review">
            <div class="stat-icon">
                <i class="fas fa-exclamation-triangle"></i>
            </div>
            <div class="stat-content">
                <h3><?= count($review_docs) ?></h3>
                <p>Need Review</p>
            </div>
        </div>
        <div class="stat-card info">
            <div class="stat-icon">
                <i class="fas fa-landmark"></i>
            </div>
            <div class="stat-content">
                <h3><?= count(array_unique(array_column($voter_documents, 'constituency'))) ?></h3>
                <p>Constituencies</p>
            </div>
        </div>
    </section>

    <!-- Review Reminder -->
    <?php if (count($review_docs) > 0): ?>
    <div class="review-box">
        <div class="review-header">
            <div class="review-icon">
                <i class="fas fa-clock"></i>
            </div>
            <div class="review-content">
                <h3>Voter ID Details Review Recommended</h3>
                <p>These voter IDs were added more than 2 years ago. Review your details to ensure they are current, especially if you have changed your address.</p>
            </div>
        </div>
        <div class="review-list">
            <?php foreach ($review_docs as $doc): ?>
                <div class="review-item">
                    <div class="review-info">
                        <div class="review-name">
                            <i class="fas fa-user"></i>
                            <?= htmlspecialchars($doc['full_name']); ?>
                        </div>
                        <div class="review-details">
                            <span><i class="fas fa-hashtag"></i> EPIC: <?= htmlspecialchars($doc['epic_number']); ?></span>
                            <span><i class="fas fa-map-marker-alt"></i> Constituency: <?= htmlspecialchars($doc['constituency']); ?></span>
                            <span><i class="fas fa-calendar"></i> Added: <?= date('M j, Y', strtotime($doc['created_at'])); ?></span>
                        </div>
                    </div>
                    <div class="review-timer">
                        <div class="timer-badge">
                            Review Due
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Upcoming Reviews Section -->
    <?php if (count($upcoming_reviews) > 0): ?>
    <section class="upcoming-section">
        <div class="upcoming-header">
            <div class="upcoming-icon">
                <i class="fas fa-calendar-alt"></i>
            </div>
            <h3>Upcoming Reviews</h3>
        </div>
        <div class="upcoming-list">
            <?php foreach ($upcoming_reviews as $review): ?>
                <div class="upcoming-item">
                    <div class="upcoming-name"><?= htmlspecialchars($review['full_name']); ?></div>
                    <div class="upcoming-details">
                        EPIC: <?= htmlspecialchars($review['epic_number']); ?> | 
                        Constituency: <?= htmlspecialchars($review['constituency']); ?>
                    </div>
                    <div class="upcoming-timer">
                        <i class="fas fa-hourglass-half"></i>
                        Review in <span class="timer" data-date="<?= $review['review_date']; ?>"></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <!-- Voter ID Documents List -->
    <?php if (empty($voter_documents)): ?>
        <section class="empty-state">
            <div class="empty-icon">
                <i class="fas fa-vote-yea"></i>
            </div>
            <h3>No Voter ID Documents Found</h3>
            <p>You haven't added any voter ID documents yet. Start by adding your first voter ID to keep it secure and easily accessible for elections and verification purposes.</p>
            <div class="quick-actions">
                <button class="action-btn voter" onclick="window.location.href='upload-voter.php'">
                    <i class="fas fa-plus"></i
                                        <i class="fas fa-plus"></i> Add Your First Voter ID
                </button>
                <button class="action-btn outline" onclick="showHelp()">
                    <i class="fas fa-question-circle"></i> Learn More
                </button>
            </div>
        </section>
    <?php else: ?>
        <section class="documents-section">
            <h2 class="section-title">Your Voter ID Documents</h2>
            <div class="documents-grid" id="documentsGrid">
                <?php foreach ($voter_documents as $doc): 
                    $update_info = getVoterUpdateInfo($doc['created_at'], $doc['address']);
                    $status_class = 'badge-' . $doc['status'];
                    if ($update_info) {
                        $status_class = 'badge-review_due';
                    }
                ?>
                    <div class="document-card" data-status="<?= $doc['status'] ?>" data-constituency="<?= htmlspecialchars($doc['constituency']) ?>" data-name="<?= htmlspecialchars(strtolower($doc['full_name'])) ?>">
                        <div class="doc-header">
                            <div class="doc-icon">
                                <i class="fas fa-vote-yea"></i>
                            </div>
                            <div class="doc-info">
                                <h3><?= htmlspecialchars($doc['full_name']); ?></h3>
                                <div class="doc-meta">
                                    <div class="meta-item">
                                        <i class="fas fa-hashtag"></i>
                                        <span>EPIC: <?= htmlspecialchars($doc['epic_number']); ?></span>
                                    </div>
                                    <div class="meta-item">
                                        <i class="fas fa-id-badge"></i>
                                        <span>Voter No: <?= htmlspecialchars($doc['voter_number']); ?></span>
                                    </div>
                                    <div class="meta-item">
                                        <i class="fas fa-birthday-cake"></i>
                                        <span>DOB: <?= date('M j, Y', strtotime($doc['date_of_birth'])); ?></span>
                                    </div>
                                </div>
                                <div class="constituency-info">
                                    <span class="constituency-badge"><?= htmlspecialchars($doc['constituency']); ?></span>
                                    <?php if (!empty($doc['assembly_constituency'])): ?>
                                        <span class="constituency-badge"><?= htmlspecialchars($doc['assembly_constituency']); ?></span>
                                    <?php endif; ?>
                                    <span class="election-badge">Voter ID</span>
                                </div>
                            </div>
                        </div>
                        
                        <div class="doc-status">
                            <span class="badge <?= $status_class ?>">
                                <?php if ($update_info): ?>
                                    <i class="fas fa-exclamation-triangle"></i> Review Due
                                <?php else: ?>
                                    <i class="fas fa-<?= $doc['status'] === 'verified' ? 'check' : ($doc['status'] === 'pending' ? 'clock' : 'times') ?>"></i>
                                    <?= ucfirst($doc['status']) ?>
                                <?php endif; ?>
                            </span>
                            <?php if ($update_info): ?>
                                <span class="badge badge-warning">
                                    <i class="fas fa-clock"></i> Added <?= date('M Y', strtotime($doc['created_at'])); ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        
                        <?php if (!empty($doc['address'])): ?>
                        <div class="doc-address">
                            <i class="fas fa-map-marker-alt"></i>
                            <span><?= htmlspecialchars(substr($doc['address'], 0, 100)); ?><?= strlen($doc['address']) > 100 ? '...' : '' ?></span>
                        </div>
                        <?php endif; ?>
                        
                        <div class="doc-actions">
                            <button class="doc-btn primary" onclick="viewDocument(<?= $doc['id'] ?>)">
                                <i class="fas fa-eye"></i> View
                            </button>
                            <button class="doc-btn success" onclick="downloadDocument(<?= $doc['id'] ?>)">
                                <i class="fas fa-download"></i> Download
                            </button>
                            <button class="doc-btn voter" onclick="editDocument(<?= $doc['id'] ?>)">
                                <i class="fas fa-edit"></i> Edit
                            </button>
                            <button class="doc-btn danger" onclick="deleteDocument(<?= $doc['id'] ?>)">
                                <i class="fas fa-trash"></i> Delete
                            </button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</main>

<!-- Document Details Modal -->
<div class="modal" id="documentModal">
    <div class="modal-content">
        <div class="modal-header">
            <h3>Voter ID Details</h3>
            <button class="close" onclick="closeModal()">&times;</button>
        </div>
        <div class="doc-details" id="modalContent">
            <!-- Content will be loaded via AJAX -->
        </div>
        <div class="modal-actions">
            <button class="doc-btn primary" onclick="downloadCurrentDocument()">
                <i class="fas fa-download"></i> Download
            </button>
            <button class="doc-btn" onclick="closeModal()">
                <i class="fas fa-times"></i> Close
            </button>
        </div>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal" id="deleteModal">
    <div class="modal-content">
        <div class="modal-header">
            <h3>Confirm Deletion</h3>
            <button class="close" onclick="closeDeleteModal()">&times;</button>
        </div>
        <div class="doc-details">
            <p>Are you sure you want to delete this voter ID document? This action cannot be undone.</p>
        </div>
        <div class="modal-actions">
            <button class="doc-btn danger" id="confirmDeleteBtn">
                <i class="fas fa-trash"></i> Delete
            </button>
            <button class="doc-btn" onclick="closeDeleteModal()">
                <i class="fas fa-times"></i> Cancel
            </button>
        </div>
    </div>
</div>

<script>
// Sidebar functionality
const sidebar = document.getElementById('sidebar');
const mainContent = document.getElementById('mainContent');
const header = document.getElementById('header');
const toggleSidebar = document.getElementById('toggleSidebar');
const mobileMenuToggle = document.getElementById('mobileMenuToggle');
const sidebarBackdrop = document.getElementById('sidebarBackdrop');

// Toggle sidebar
toggleSidebar.addEventListener('click', function() {
    sidebar.classList.toggle('collapsed');
    mainContent.classList.toggle('sidebar-collapsed');
    header.classList.toggle('sidebar-collapsed');
});

// Mobile menu toggle
mobileMenuToggle.addEventListener('click', function() {
    sidebar.classList.add('active');
    sidebarBackdrop.classList.add('active');
});

// Close sidebar when clicking on backdrop
sidebarBackdrop.addEventListener('click', function() {
    sidebar.classList.remove('active');
    sidebarBackdrop.classList.remove('active');
});

// Document search functionality
function searchDocuments() {
    const searchTerm = document.getElementById('searchInput').value.toLowerCase();
    const documents = document.querySelectorAll('.document-card');
    
    documents.forEach(doc => {
        const docName = doc.getAttribute('data-name');
        const docText = doc.textContent.toLowerCase();
        
        if (docName.includes(searchTerm) || docText.includes(searchTerm)) {
            doc.style.display = 'block';
        } else {
            doc.style.display = 'none';
        }
    });
}

// Document filtering
function filterDocuments() {
    const statusFilter = document.getElementById('statusFilter').value;
    const constituencyFilter = document.getElementById('constituencyFilter').value;
    const documents = document.querySelectorAll('.document-card');
    
    documents.forEach(doc => {
        const docStatus = doc.getAttribute('data-status');
        const docConstituency = doc.getAttribute('data-constituency').toLowerCase();
        const filterConstituency = constituencyFilter.toLowerCase();
        
        const statusMatch = statusFilter === 'all' || 
                           (statusFilter === 'review_due' && doc.querySelector('.badge-review_due')) ||
                           docStatus === statusFilter;
        
        const constituencyMatch = constituencyFilter === 'all' || 
                                docConstituency === filterConstituency;
        
        if (statusMatch && constituencyMatch) {
            doc.style.display = 'block';
        } else {
            doc.style.display = 'none';
        }
    });
}

// Document sorting
function sortDocuments() {
    const sortBy = document.getElementById('sortFilter').value;
    const grid = document.getElementById('documentsGrid');
    const documents = Array.from(grid.querySelectorAll('.document-card'));
    
    documents.sort((a, b) => {
        switch (sortBy) {
            case 'newest':
                return new Date(b.getAttribute('data-created')) - new Date(a.getAttribute('data-created'));
            case 'oldest':
                return new Date(a.getAttribute('data-created')) - new Date(b.getAttribute('data-created'));
            case 'name':
                return a.getAttribute('data-name').localeCompare(b.getAttribute('data-name'));
            case 'constituency':
                return a.getAttribute('data-constituency').localeCompare(b.getAttribute('data-constituency'));
            case 'status':
                return a.getAttribute('data-status').localeCompare(b.getAttribute('data-status'));
            default:
                return 0;
        }
    });
    
    // Reappend sorted documents
    documents.forEach(doc => grid.appendChild(doc));
}

// Modal functions
function viewDocument(docId) {
    // In a real application, this would fetch document details via AJAX
    fetch(`get_voter_details.php?id=${docId}`)
        .then(response => response.json())
        .then(data => {
            const modalContent = document.getElementById('modalContent');
            modalContent.innerHTML = `
                <div class="detail-item">
                    <span class="detail-label">Full Name:</span>
                    <span class="detail-value">${data.full_name}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">EPIC Number:</span>
                    <span class="detail-value">${data.epic_number}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Voter Number:</span>
                    <span class="detail-value">${data.voter_number}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Date of Birth:</span>
                    <span class="detail-value">${new Date(data.date_of_birth).toLocaleDateString()}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Gender:</span>
                    <span class="detail-value">${data.gender}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Father's Name:</span>
                    <span class="detail-value">${data.father_name}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Constituency:</span>
                    <span class="detail-value">${data.constituency}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Assembly Constituency:</span>
                    <span class="detail-value">${data.assembly_constituency || 'N/A'}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Status:</span>
                    <span class="detail-value badge badge-${data.status}">${data.status}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Date of Issue:</span>
                    <span class="detail-value">${new Date(data.date_of_issue).toLocaleDateString()}</span>
                </div>
            `;
            document.getElementById('documentModal').style.display = 'flex';
            currentDocumentId = docId;
        })
        .catch(error => {
            console.error('Error fetching document details:', error);
            alert('Error loading document details. Please try again.');
        });
}

function closeModal() {
    document.getElementById('documentModal').style.display = 'none';
}

function closeDeleteModal() {
    document.getElementById('deleteModal').style.display = 'none';
}

let currentDocumentId = null;

function deleteDocument(docId) {
    currentDocumentId = docId;
    document.getElementById('deleteModal').style.display = 'flex';
    
    // Set up confirmation button
    document.getElementById('confirmDeleteBtn').onclick = function() {
        // In a real application, this would send a delete request
        window.location.href = `delete_voter.php?id=${docId}`;
    };
}

function downloadDocument(docId) {
    // In a real application, this would trigger a download
    window.location.href = `download_voter.php?id=${docId}`;
}

function downloadCurrentDocument() {
    if (currentDocumentId) {
        downloadDocument(currentDocumentId);
    }
}

function editDocument(docId) {
    window.location.href = `edit_voter.php?id=${docId}`;
}

function refreshPage() {
    window.location.reload();
}

function showHelp() {
    alert('Voter ID management helps you keep track of your voter identification documents. You can add, view, and manage your voter IDs for different constituencies.');
}

// Update timers for upcoming reviews
function updateTimers() {
    const timers = document.querySelectorAll('.timer');
    timers.forEach(timer => {
        const targetDate = new Date(timer.getAttribute('data-date'));
        const now = new Date();
        const diff = targetDate - now;
        
        if (diff > 0) {
            const days = Math.floor(diff / (1000 * 60 * 60 * 24));
            timer.textContent = `${days} days`;
        } else {
            timer.textContent = 'Due now';
            timer.style.color = 'var(--accent)';
        }
    });
}

// Initialize timers
updateTimers();
setInterval(updateTimers, 60000); // Update every minute

// Close modals when clicking outside
window.addEventListener('click', function(event) {
    const documentModal = document.getElementById('documentModal');
    const deleteModal = document.getElementById('deleteModal');
    
    if (event.target === documentModal) {
        closeModal();
    }
    if (event.target === deleteModal) {
        closeDeleteModal();
    }
});

// Add data attributes for sorting
document.addEventListener('DOMContentLoaded', function() {
    const documents = document.querySelectorAll('.document-card');
    documents.forEach(doc => {
        const name = doc.querySelector('h3').textContent.toLowerCase();
        const created = doc.querySelector('.doc-meta span:last-child')?.textContent;
        doc.setAttribute('data-name', name);
        if (created) {
            // Extract date from text like "Added: Jan 15, 2023"
            const dateMatch = created.match(/[A-Za-z]{3} \d{1,2}, \d{4}/);
            if (dateMatch) {
                doc.setAttribute('data-created', new Date(dateMatch[0]).toISOString());
            }
        }
    });
});

// Enhanced responsive behavior
function handleResize() {
    if (window.innerWidth <= 768) {
        sidebar.classList.remove('collapsed');
        mainContent.classList.remove('sidebar-collapsed');
        header.classList.remove('sidebar-collapsed');
    }
}

window.addEventListener('resize', handleResize);

// Initialize tooltips for collapsed sidebar
document.addEventListener('DOMContentLoaded', function() {
    const navLinks = document.querySelectorAll('.nav-links a');
    
    navLinks.forEach(link => {
        link.addEventListener('mouseenter', function() {
            if (sidebar.classList.contains('collapsed')) {
                const tooltip = document.createElement('div');
                tooltip.className = 'nav-tooltip';
                tooltip.innerHTML = `
                    ${link.querySelector('.nav-text').textContent}
                    ${link.querySelector('.doc-count') ? link.querySelector('.doc-count').outerHTML : ''}
                `;
                link.appendChild(tooltip);
            }
        });
        
        link.addEventListener('mouseleave', function() {
            const tooltip = link.querySelector('.nav-tooltip');
            if (tooltip) {
                tooltip.remove();
            }
        });
    });
});
</script>
</body>
</html>
