<?php
// db_config.php
$host = "localhost";
$username = "root";
$password = "";
$database = "govid_tracker"; // This has an underscore at the end

// Create connection
try {
    $conn = new mysqli($host, $username, $password, $database);
    
    // Check connection
    if ($conn->connect_error) {
        throw new Exception("Connection failed: " . $conn->connect_error);
    }
    
    // Show success page if accessed directly
    if (basename($_SERVER['PHP_SELF']) == 'db_config.php') {
        showSuccessPage();
    }
    
} catch (mysqli_sql_exception $e) {
    // Handle MySQL specific errors
    showErrorPage($e->getMessage(), true);
} catch (Exception $e) {
    // Handle general errors
    showErrorPage($e->getMessage(), false);
}

function showErrorPage($error, $isDatabaseError = false) {
    $errorType = $isDatabaseError ? "Database Error" : "Connection Error";
    $suggestions = "";
    
    // Provide specific suggestions based on error type
    if (strpos($error, "Unknown database") !== false) {
        $suggestions = "
        <div style='background: #fff3cd; padding: 15px; border-radius: 5px; border-left: 4px solid #ffc107; margin: 15px 0; text-align: left;'>
            <h4 style='margin-top: 0; color: #856404;'>💡 Quick Fix Suggestions:</h4>
            <ul style='margin-bottom: 0;'>
                <li>The database 'govid_tracker_' doesn't exist</li>
                <li>Check if the database name is correct</li>
                <li>Create the database in your MySQL server</li>
                <li>Remove the underscore if it's a typo</li>
            </ul>
        </div>";
    } elseif (strpos($error, "Access denied") !== false) {
        $suggestions = "
        <div style='background: #fff3cd; padding: 15px; border-radius: 5px; border-left: 4px solid #ffc107; margin: 15px 0; text-align: left;'>
            <h4 style='margin-top: 0; color: #856404;'>💡 Quick Fix Suggestions:</h4>
            <ul style='margin-bottom: 0;'>
                <li>Check your MySQL username and password</li>
                <li>Verify the user has access to the database</li>
                <li>Try using 'root' with no password</li>
            </ul>
        </div>";
    }
    
    echo '<!DOCTYPE html>
    <html>
    <head>
        <title>Database Error - GovID Tracker</title>
        <style>
            body { 
                font-family: Arial, sans-serif; 
                margin: 0; 
                padding: 20px; 
                display: flex; 
                justify-content: center; 
                align-items: center; 
                min-height: 100vh;
            }
            .error-box { 
                background: white; 
                padding: 40px; 
                border-radius: 15px; 
                box-shadow: 0 10px 30px rgba(0,0,0,0.2); 
                text-align: center; 
                max-width: 600px;
                border-left: 5px solid #e74c3c;
            }
            .icon { 
                color: #e74c3c; 
                font-size: 4rem; 
                margin-bottom: 20px;
            }
            h1 { 
                color: #e74c3c; 
                margin-bottom: 10px;
            }
            .error-details {
                background: #f8f9fa;
                padding: 15px;
                border-radius: 8px;
                margin: 20px 0;
                text-align: left;
                border-left: 4px solid #dc3545;
            }
            .error-code {
                font-family: monospace;
                background: #2c3e50;
                color: white;
                padding: 10px;
                border-radius: 5px;
                margin: 10px 0;
                overflow-x: auto;
            }
            .btn { 
                background: #1a4f8c; 
                color: white; 
                padding: 12px 24px; 
                text-decoration: none; 
                border-radius: 6px; 
                display: inline-block;
                margin: 5px;
                border: none;
                cursor: pointer;
                font-size: 16px;
                transition: all 0.3s ease;
            }
            .btn:hover {
                background: #0d3a6c;
                transform: translateY(-2px);
            }
            .btn-secondary {
                background: #6c757d;
            }
            .btn-secondary:hover {
                background: #545b62;
            }
            .connection-info {
                background: #e8f4fd;
                padding: 15px;
                border-radius: 8px;
                margin: 15px 0;
                text-align: left;
                border-left: 4px solid #1a4f8c;
            }
        </style>
    </head>
    <body>
        <div class="error-box">
            <div class="icon">🚫</div>
            <h1>Database Connection Failed</h1>
            <p style="color: #666; font-size: 1.2rem; margin-bottom: 20px;"><strong>Status:</strong> Not Connected</p>
            
            <div class="error-details">
                <h3 style="margin-top: 0; color: #dc3545;">Error Details:</h3>
                <div class="error-code">' . htmlspecialchars($error) . '</div>
            </div>
            
            <div class="connection-info">
                <h4 style="margin-top: 0; color: #1a4f8c;">Connection Attempt:</h4>
                <div><strong>Host:</strong> localhost</div>
                <div><strong>Database:</strong> govid_tracker_</div>
                <div><strong>Username:</strong> root</div>
                <div><strong>Password:</strong> ' . (empty($password) ? 'Empty' : 'Provided') . '</div>
            </div>
            
            ' . $suggestions . '
            
            <div style="margin-top: 25px;">
                <a href="index.html" class="btn">🏠 Go to Homepage</a>
                <button onclick="location.reload()" class="btn btn-secondary">🔄 Retry Connection</button>
            </div>
            
            <div style="margin-top: 20px; padding: 15px; background: #fff3cd; border-radius: 5px;">
                <strong>Need help?</strong> Check your database configuration in db_config.php
            </div>
        </div>
        
        <script>
            // Auto-retry after 10 seconds
            setTimeout(() => {
                console.log("Auto-retrying connection...");
            }, 10000);
        </script>
    </body>
    </html>';
    exit;
}

function showSuccessPage() {
    echo '<!DOCTYPE html>
    <html>
    <head>
        <title>Database Connected - GovID Tracker</title>
        <style>
            body { 
                font-family: Arial, sans-serif; 
                margin: 0; 
                padding: 20px; 
                display: flex; 
                justify-content: center; 
                align-items: center; 
                min-height: 100vh;
            }
            .success-box { 
                background: white; 
                padding: 40px; 
                border-radius: 15px; 
                box-shadow: 0 10px 30px rgba(0,0,0,0.2); 
                text-align: center; 
                max-width: 500px;
                border-left: 5px solid #2ecc71;
            }
            .icon { 
                color: #2ecc71; 
                font-size: 4rem; 
                margin-bottom: 20px;
            }
            h1 { 
                color: #2ecc71; 
                margin-bottom: 10px;
            }
            p { 
                color: #666; 
                margin-bottom: 20px;
                font-size: 1.1rem;
            }
            .btn { 
                background: #1a4f8c; 
                color: white; 
                padding: 12px 24px; 
                text-decoration: none; 
                border-radius: 6px; 
                display: inline-block;
                margin: 5px;
                transition: all 0.3s ease;
            }
            .btn:hover {
                background: #0d3a6c;
                transform: translateY(-2px);
            }
            .details {
                background: #f8f9fa;
                padding: 20px;
                border-radius: 8px;
                margin: 20px 0;
                text-align: left;
            }
            .detail-item {
                margin: 10px 0;
                padding: 8px;
                background: white;
                border-radius: 5px;
            }
            .pulse {
                animation: pulse 2s infinite;
            }
            @keyframes pulse {
                0% { transform: scale(1); }
                50% { transform: scale(1.05); }
                100% { transform: scale(1); }
            }
        </style>
    </head>
    <body>
        <div class="success-box">
            <div class="icon pulse">✅</div>
            <h1>Database Connected Successfully!</h1>
            <p><strong>Status:</strong> Connected and Ready</p>
            
            <div class="details">
                <div class="detail-item"><strong>🔗 Host:</strong> localhost</div>
                <div class="detail-item"><strong>🗃️ Database:</strong> govid_tracker</div>
                <div class="detail-item"><strong>👤 Username:</strong> root</div>
                <div class="detail-item"><strong>✅ Status:</strong> Active Connection</div>
            </div>
            
            <div>
            </div>
        </div>
    </body>
    </html>';
    exit;
}
?>