<?php
// signup.php
require_once 'db_config.php';

session_start();

// Redirect if already logged in
if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$success = '';
$form_data = [
    'full_name' => '',
    'email' => '',
    'phone' => '',
    'password' => '',
    'confirm_password' => '',
    'agree_terms' => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Get form data
    $form_data['full_name'] = trim($_POST['full_name'] ?? '');
    $form_data['email'] = trim($_POST['email'] ?? '');
    $form_data['phone'] = trim($_POST['phone'] ?? '');
    $form_data['password'] = $_POST['password'] ?? '';
    $form_data['confirm_password'] = $_POST['confirm_password'] ?? '';
    $form_data['agree_terms'] = isset($_POST['agree_terms']);
    
    // Validate form data
    if (empty($form_data['full_name'])) {
        $error = 'Full Name is required';
    } elseif (empty($form_data['email'])) {
        $error = 'Email Address is required';
    } elseif (!filter_var($form_data['email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address';
    } elseif (empty($form_data['phone'])) {
        $error = 'Phone Number is required';
    } elseif (empty($form_data['password'])) {
        $error = 'Password is required';
    } elseif (strlen($form_data['password']) < 8) {
        $error = 'Password must be at least 8 characters long';
    } elseif ($form_data['password'] !== $form_data['confirm_password']) {
        $error = 'Passwords do not match';
    } elseif (!$form_data['agree_terms']) {
        $error = 'You must agree to the Terms of Service and Privacy Policy';
    } else {
        try {
            // Check if email already exists
            $stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
            $stmt->bind_param("s", $form_data['email']);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows > 0) {
                $error = 'Email address is already registered';
            } else {
                // Check if phone number already exists
                $stmt = $conn->prepare("SELECT id FROM users WHERE phone_number = ?");
                $stmt->bind_param("s", $form_data['phone']);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows > 0) {
                    $error = 'Phone number is already registered';
                } else {
                    // Generate unique user ID
                    $user_id = 'USER' . date('Ymd') . substr(uniqid(), -6);
                    
                    // Hash password
                    $hashed_password = password_hash($form_data['password'], PASSWORD_DEFAULT);
                    
                    // Insert new user
                    $stmt = $conn->prepare("INSERT INTO users (user_id, full_name, email, phone_number, password_hash, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
                    $stmt->bind_param("sssss", $user_id, $form_data['full_name'], $form_data['email'], $form_data['phone'], $hashed_password);
                    
                    if ($stmt->execute()) {
                        $success = 'Account created successfully! Redirecting to login...';
                        
                        // Clear form data
                        $form_data = [
                            'full_name' => '',
                            'email' => '',
                            'phone' => '',
                            'password' => '',
                            'confirm_password' => '',
                            'agree_terms' => ''
                        ];
                        
                        // Redirect to login after 2 seconds
                        header("refresh:2;url=login.html");
                    } else {
                        $error = 'Error creating account. Please try again.';
                    }
                }
            }
        } catch (Exception $e) {
            error_log("Signup error: " . $e->getMessage());
            $error = 'Database error. Please try again.';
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
    <title>Create Account - GovID Tracker</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: 'Inter', 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }

        :root {
            --primary: #1a4f8c;
            --primary-dark: #0d3a6c;
            --primary-light: #4a90e2;
            --secondary: #2ecc71;
            --accent: #e74c3c;
            --light: #f8f9fa;
            --dark: #2d3748;
            --gray: #718096;
            --light-gray: #e9ecef;
            --border-radius: 12px;
            --shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
        }

        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .container {
            display: flex;
            max-width: 1000px;
            width: 100%;
            background: white;
            border-radius: var(--border-radius);
            box-shadow: var(--shadow);
            overflow: hidden;
        }

        .left-panel {
            flex: 1;
            background: linear-gradient(135deg, var(--primary-dark), var(--primary));
            color: white;
            padding: 3rem;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        .right-panel {
            flex: 1;
            padding: 3rem;
        }

        .logo {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 2rem;
        }

        .logo-icon {
            width: 40px;
            height: 40px;
            background: rgba(255, 255, 255, 0.2);
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
        }

        .logo-text {
            font-size: 1.5rem;
            font-weight: 700;
        }

        .welcome-text h1 {
            font-size: 2.2rem;
            margin-bottom: 1rem;
            line-height: 1.2;
        }

        .welcome-text p {
            opacity: 0.9;
            line-height: 1.6;
        }

        .features {
            margin-top: 2rem;
        }

        .feature {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 1rem;
        }

        .feature i {
            color: var(--secondary);
        }

        .form-header {
            margin-bottom: 2rem;
        }

        .form-header h2 {
            font-size: 1.8rem;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .form-header p {
            color: var(--gray);
        }

        .form-group {
            margin-bottom: 1.5rem;
        }

        label {
            display: block;
            margin-bottom: 0.5rem;
            font-weight: 600;
            color: var(--dark);
        }

        .input-group {
            position: relative;
        }

        input {
            width: 100%;
            padding: 12px 16px;
            border: 2px solid var(--light-gray);
            border-radius: var(--border-radius);
            font-size: 1rem;
            transition: all 0.3s ease;
        }

        input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(26, 79, 140, 0.1);
        }

        input.error {
            border-color: var(--accent);
        }

        .error-message {
            color: var(--accent);
            font-size: 0.85rem;
            margin-top: 0.25rem;
            display: none;
        }

        .show-error {
            display: block;
        }

        .password-strength {
            margin-top: 0.5rem;
            font-size: 0.85rem;
        }

        .strength-weak { color: var(--accent); }
        .strength-medium { color: #f39c12; }
        .strength-strong { color: var(--secondary); }

        .checkbox-group {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin-bottom: 1.5rem;
        }

        .checkbox-group input {
            width: auto;
            margin-top: 2px;
        }

        .checkbox-group label {
            font-weight: normal;
            margin-bottom: 0;
        }

        .btn {
            width: 100%;
            padding: 14px;
            background: var(--primary);
            color: white;
            border: none;
            border-radius: var(--border-radius);
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .btn:hover {
            background: var(--primary-dark);
            transform: translateY(-2px);
        }

        .btn:disabled {
            background: var(--gray);
            cursor: not-allowed;
            transform: none;
        }

        .divider {
            text-align: center;
            margin: 2rem 0;
            position: relative;
            color: var(--gray);
        }

        .divider::before {
            content: '';
            position: absolute;
            top: 50%;
            left: 0;
            right: 0;
            height: 1px;
            background: var(--light-gray);
        }

        .divider span {
            background: white;
            padding: 0 1rem;
            position: relative;
        }

        .google-btn {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            width: 100%;
            padding: 12px;
            border: 2px solid var(--light-gray);
            background: white;
            border-radius: var(--border-radius);
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .google-btn:hover {
            border-color: var(--primary);
            transform: translateY(-2px);
        }

        .login-link {
            text-align: center;
            margin-top: 2rem;
            color: var(--gray);
        }

        .login-link a {
            color: var(--primary);
            text-decoration: none;
            font-weight: 600;
        }

        .login-link a:hover {
            text-decoration: underline;
        }

        .alert {
            padding: 12px 16px;
            border-radius: var(--border-radius);
            margin-bottom: 1.5rem;
            font-weight: 500;
        }

        .alert-error {
            background: #fee;
            border: 1px solid var(--accent);
            color: var(--accent);
        }

        .alert-success {
            background: #efe;
            border: 1px solid var(--secondary);
            color: var(--secondary);
        }

        @media (max-width: 768px) {
            .container {
                flex-direction: column;
            }
            
            .left-panel {
                padding: 2rem;
            }
            
            .right-panel {
                padding: 2rem;
            }
            
            .welcome-text h1 {
                font-size: 1.8rem;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="left-panel">
            <div class="logo">
                <div class="logo-icon">GID</div>
                <div class="logo-text">GovID Tracker</div>
            </div>
            <div class="welcome-text">
                <h1>Secure Your Digital Identity</h1>
                <p>Join thousands of users who trust GovID Tracker to manage their important government documents securely in one place.</p>
            </div>
            <div class="features">
                <div class="feature">
                    <i class="fas fa-shield-alt"></i>
                    <span>Military-grade encryption</span>
                </div>
                <div class="feature">
                    <i class="fas fa-bolt"></i>
                    <span>Instant document access</span>
                </div>
                <div class="feature">
                    <i class="fas fa-bell"></i>
                    <span>Smart renewal reminders</span>
                </div>
                <div class="feature">
                    <i class="fas fa-mobile-alt"></i>
                    <span>Mobile-friendly interface</span>
                </div>
            </div>
        </div>
        
        <div class="right-panel">
            <div class="form-header">
                <h2>Create Account</h2>
                <p>Sign up to start managing your government IDs securely</p>
            </div>

            <?php if ($error): ?>
                <div class="alert alert-error">
                    <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($success); ?>
                </div>
            <?php endif; ?>

            <form id="signupForm" method="POST" action="">
                <div class="form-group">
                    <label for="full_name">Full Name *</label>
                    <input 
                        type="text" 
                        id="full_name" 
                        name="full_name" 
                        value="<?php echo htmlspecialchars($form_data['full_name']); ?>" 
                        required
                        placeholder="Enter your full name"
                    >
                    <div class="error-message" id="nameError">Please enter your full name</div>
                </div>

                <div class="form-group">
                    <label for="email">Email Address *</label>
                    <input 
                        type="email" 
                        id="email" 
                        name="email" 
                        value="<?php echo htmlspecialchars($form_data['email']); ?>" 
                        required
                        placeholder="Enter your email address"
                    >
                    <div class="error-message" id="emailError">Please enter a valid email address</div>
                </div>

                <div class="form-group">
                    <label for="phone">Phone Number *</label>
                    <input 
                        type="tel" 
                        id="phone" 
                        name="phone" 
                        value="<?php echo htmlspecialchars($form_data['phone']); ?>" 
                        required
                        placeholder="+91 12345 67890"
                    >
                    <div class="error-message" id="phoneError">Please enter a valid phone number</div>
                </div>

                <div class="form-group">
                    <label for="password">Password *</label>
                    <input 
                        type="password" 
                        id="password" 
                        name="password" 
                        required
                        placeholder="Enter your password"
                        minlength="8"
                    >
                    <div class="password-strength" id="passwordStrength"></div>
                    <div class="error-message" id="passwordError">Password must be at least 8 characters long</div>
                </div>

                <div class="form-group">
                    <label for="confirm_password">Confirm Password *</label>
                    <input 
                        type="password" 
                        id="confirm_password" 
                        name="confirm_password" 
                        required
                        placeholder="Confirm your password"
                    >
                    <div class="error-message" id="confirmPasswordError">Passwords do not match</div>
                </div>

                <div class="checkbox-group">
                    <input type="checkbox" id="agree_terms" name="agree_terms" <?php echo $form_data['agree_terms'] ? 'checked' : ''; ?>>
                    <label for="agree_terms">I agree to the <a href="terms.php" target="_blank">Terms of Service</a> and <a href="privacy.php" target="_blank">Privacy Policy</a></label>
                </div>
                <div class="error-message" id="termsError">You must agree to the terms and conditions</div>

                <button type="submit" class="btn" id="submitBtn">
                    <i class="fas fa-user-plus"></i> Create Account
                </button>
            </form>

            <div class="divider">
                <span>Or sign up with</span>
            </div>

            <button type="button" class="google-btn">
                <i class="fab fa-google"></i> Continue with Google
            </button>

            <div class="login-link">
                Already have an account? <a href="login.html">Sign in here</a>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const form = document.getElementById('signupForm');
            const phoneInput = document.getElementById('phone');
            const passwordInput = document.getElementById('password');
            const confirmPasswordInput = document.getElementById('confirm_password');
            const passwordStrength = document.getElementById('passwordStrength');
            const submitBtn = document.getElementById('submitBtn');

            // Phone number formatting with proper backspace handling
            phoneInput.addEventListener('input', function(e) {
                let value = e.target.value.replace(/\D/g, '');
                
                // Store cursor position
                const cursorPosition = e.target.selectionStart;
                
                if (value.startsWith('91')) {
                    value = value.substring(2);
                }
                
                // Limit to 10 digits
                value = value.substring(0, 10);
                
                // Format the number
                let formattedValue = '+91 ';
                if (value.length > 0) {
                    if (value.length <= 5) {
                        formattedValue += value;
                    } else {
                        formattedValue += value.substring(0, 5) + ' ' + value.substring(5);
                    }
                }
                
                e.target.value = formattedValue;
                
                // Adjust cursor position after formatting
                let newCursorPosition = cursorPosition;
                if (cursorPosition === 4 && e.inputType === 'deleteContentBackward') {
                    newCursorPosition = 3;
                }
                e.target.setSelectionRange(newCursorPosition, newCursorPosition);
            });

            // Password strength indicator
            passwordInput.addEventListener('input', function() {
                const password = this.value;
                let strength = '';
                let strengthClass = '';
                
                if (password.length === 0) {
                    strength = '';
                } else if (password.length < 8) {
                    strength = 'Weak';
                    strengthClass = 'strength-weak';
                } else if (password.length < 12) {
                    strength = 'Medium';
                    strengthClass = 'strength-medium';
                } else {
                    // Check for complexity
                    const hasUpper = /[A-Z]/.test(password);
                    const hasLower = /[a-z]/.test(password);
                    const hasNumbers = /\d/.test(password);
                    const hasSpecial = /[!@#$%^&*(),.?":{}|<>]/.test(password);
                    
                    const complexity = [hasUpper, hasLower, hasNumbers, hasSpecial].filter(Boolean).length;
                    
                    if (complexity >= 3) {
                        strength = 'Strong';
                        strengthClass = 'strength-strong';
                    } else {
                        strength = 'Medium';
                        strengthClass = 'strength-medium';
                    }
                }
                
                if (strength) {
                    passwordStrength.textContent = `Password strength: ${strength}`;
                    passwordStrength.className = `password-strength ${strengthClass}`;
                } else {
                    passwordStrength.textContent = '';
                    passwordStrength.className = 'password-strength';
                }
            });

            // Real-time password confirmation check
            confirmPasswordInput.addEventListener('input', function() {
                const password = passwordInput.value;
                const confirmPassword = this.value;
                
                if (confirmPassword && password !== confirmPassword) {
                    this.classList.add('error');
                    document.getElementById('confirmPasswordError').classList.add('show-error');
                } else {
                    this.classList.remove('error');
                    document.getElementById('confirmPasswordError').classList.remove('show-error');
                }
            });

            // Form validation
            form.addEventListener('submit', function(e) {
                let isValid = true;
                
                // Validate full name
                const fullName = document.getElementById('full_name').value.trim();
                if (!fullName) {
                    document.getElementById('nameError').classList.add('show-error');
                    isValid = false;
                } else {
                    document.getElementById('nameError').classList.remove('show-error');
                }
                
                // Validate email
                const email = document.getElementById('email').value;
                const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
                if (!email || !emailRegex.test(email)) {
                    document.getElementById('emailError').classList.add('show-error');
                    isValid = false;
                } else {
                    document.getElementById('emailError').classList.remove('show-error');
                }
                
                // Validate phone
                const phone = document.getElementById('phone').value;
                const phoneRegex = /^\+91 \d{5} \d{5}$/;
                if (!phone || !phoneRegex.test(phone)) {
                    document.getElementById('phoneError').classList.add('show-error');
                    isValid = false;
                } else {
                    document.getElementById('phoneError').classList.remove('show-error');
                }
                
                // Validate password
                const password = document.getElementById('password').value;
                if (!password || password.length < 8) {
                    document.getElementById('passwordError').classList.add('show-error');
                    isValid = false;
                } else {
                    document.getElementById('passwordError').classList.remove('show-error');
                }
                
                // Validate password confirmation
                const confirmPassword = document.getElementById('confirm_password').value;
                if (!confirmPassword || password !== confirmPassword) {
                    document.getElementById('confirmPasswordError').classList.add('show-error');
                    isValid = false;
                } else {
                    document.getElementById('confirmPasswordError').classList.remove('show-error');
                }
                
                // Validate terms agreement
                const agreeTerms = document.getElementById('agree_terms').checked;
                if (!agreeTerms) {
                    document.getElementById('termsError').classList.add('show-error');
                    isValid = false;
                } else {
                    document.getElementById('termsError').classList.remove('show-error');
                }
                
                if (!isValid) {
                    e.preventDefault();
                    // Scroll to first error
                    const firstError = form.querySelector('.show-error');
                    if (firstError) {
                        firstError.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                } else {
                    // Disable submit button to prevent double submission
                    submitBtn.disabled = true;
                    submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Creating Account...';
                }
            });

            // Real-time validation for better UX
            const inputs = form.querySelectorAll('input[required]');
            inputs.forEach(input => {
                input.addEventListener('blur', function() {
                    // Trigger validation for this specific field
                    const event = new Event('input', { bubbles: true });
                    this.dispatchEvent(event);
                });
            });
        });
    </script>
</body>
</html>