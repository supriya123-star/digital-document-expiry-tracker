<?php
// login.php
require_once 'db_config.php';

header('Content-Type: application/json');

// Initialize response array
$response = [
    'success' => false,
    'message' => '',
    'errors' => [],
    'redirect' => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Get form data
    $login = trim($_POST['login'] ?? '');
    $password = $_POST['password'] ?? '';
    $rememberMe = isset($_POST['rememberMe']) && $_POST['rememberMe'] === '1';

    // Validation
    $errors = [];

    // Check required fields
    if (empty($login)) {
        $errors['login'] = 'Email or phone number is required';
    }
    
    if (empty($password)) {
        $errors['password'] = 'Password is required';
    }

    // If no validation errors, proceed with login
    if (empty($errors)) {
        try {
            // Check if login is email or phone
            $isEmail = filter_var($login, FILTER_VALIDATE_EMAIL);
            
            if ($isEmail) {
                $stmt = $conn->prepare("SELECT user_id, full_name, email, phone, password, status FROM users WHERE email = ?");
            } else {
                $phoneDigits = preg_replace('/\D/', '', $login);
                if (strpos($phoneDigits, '91') === 0 && strlen($phoneDigits) >= 12) {
                    $phoneDigits = substr($phoneDigits, 2);
                }
                $phoneDigits = substr($phoneDigits, 0, 10);
                $stmt = $conn->prepare("SELECT user_id, full_name, email, phone, password, status FROM users WHERE phone = ?");
                $login = $phoneDigits;
            }
            
            if ($stmt) {
                $stmt->bind_param("s", $login);
                $stmt->execute();
                $result = $stmt->get_result();

                if ($result->num_rows === 1) {
                    $user = $result->fetch_assoc();
                    
                    // Verify password
                    if (password_verify($password, $user['password'])) {
                        
                        // Check if user is active
                        if ($user['status'] !== 'active') {
                            $response['message'] = 'Your account is not active. Please contact support.';
                            echo json_encode($response);
                            exit;
                        }
                        
                        // Start session
                        if (session_status() === PHP_SESSION_NONE) {
                            session_start();
                        }
                        
                        // Create user session
                        $_SESSION['user_id'] = $user['user_id'];
                        $_SESSION['full_name'] = $user['full_name'];
                        $_SESSION['email'] = $user['email'];
                        $_SESSION['phone'] = $user['phone'];
                        $_SESSION['logged_in'] = true;
                        $_SESSION['login_time'] = time();

                        // Set remember me cookie if requested (30 days)
                        if ($rememberMe) {
                            $token = bin2hex(random_bytes(32));
                            $expiry = time() + (30 * 24 * 60 * 60); // 30 days
                            
                            // Store token in database
                            $tokenStmt = $conn->prepare("INSERT INTO remember_tokens (user_id, token, expires_at) VALUES (?, ?, ?)");
                            if ($tokenStmt) {
                                $tokenStmt->bind_param("sss", $user['user_id'], $token, date('Y-m-d H:i:s', $expiry));
                                $tokenStmt->execute();
                                $tokenStmt->close();
                                
                                setcookie('remember_token', $token, $expiry, '/', '', true, true);
                            }
                        }

                        // Update last login
                        $updateStmt = $conn->prepare("UPDATE users SET last_login = NOW() WHERE user_id = ?");
                        if ($updateStmt) {
                            $updateStmt->bind_param("s", $user['user_id']);
                            $updateStmt->execute();
                            $updateStmt->close();
                        }

                        $response['success'] = true;
                        $response['message'] = 'Login successful! Redirecting...';
                        $response['redirect'] = 'dashboard.php';
                        
                    } else {
                        $response['message'] = 'Invalid password';
                        $response['errors']['password'] = 'The password you entered is incorrect';
                    }
                } else {
                    $response['message'] = 'No account found with this email or phone number';
                    $response['errors']['login'] = 'No account found with this email or phone number';
                }
                $stmt->close();
            } else {
                $response['message'] = 'Database error. Please try again.';
            }
        } catch (Exception $e) {
            error_log("Login error: " . $e->getMessage());
            $response['message'] = 'An error occurred during login. Please try again.';
        }
    } else {
        $response['message'] = 'Please fix the form errors';
        $response['errors'] = $errors;
    }
} else {
    $response['message'] = 'Invalid request method';
}

echo json_encode($response);
$conn->close();
?>
