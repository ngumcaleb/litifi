<?php
// file: subadmin/settings.php
// This page allows a logged-in sub-admin to manage their account settings,
// including personal information, business details, password, and security question.
// It is designed to be fully responsive for both mobile and desktop devices.

// Start a session to access user login data
session_start();

// --- Database Connection ---
// Database configuration - REPLACE with your actual database credentials
define('DB_SERVER', 'localhost');
define('DB_USERNAME', 'root'); 
define('DB_PASSWORD', ''); 
define('DB_NAME', 'litify_db'); 

// Create database connection using MySQLi
$conn = new mysqli(DB_SERVER, DB_USERNAME, DB_PASSWORD, DB_NAME);

// Check the database connection
if ($conn->connect_error) {
    // Log the connection error and terminate script execution
    error_log("Database Connection Failed: " . $conn->connect_error);
    die("Database connection failed. Please try again later.");
}

// Set character set to UTF-8 for proper handling of various characters
$conn->set_charset("utf8mb4");

// --- Authentication and Authorization Check ---
// Function to check if a user is logged in
function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

// Redirect if user is not logged in or is not a sub-admin
if (!isLoggedIn() || $_SESSION['user_role'] !== 'subadmin') {
    header('Location: ../auth/login.php'); // Redirect to the login page
    exit; // Terminate script execution after redirection
}

// Get the logged-in sub-admin's ID and name from the session
$subadminId = $_SESSION['user_id'];
$subadminName = $_SESSION['user_name'];

// --- Initialize dynamic data variables with default values ---
$isVerified = 0; // Default to not verified (0 = pending, 1 = approved)
$businessName = '';
$unreadMessagesCount = 0; 
$totalApplicants = 0;
$userData = []; // To store all fetched user data

try {
    // Fetch all user details for the logged-in sub-admin
    $stmt_user = $conn->prepare("SELECT name, email, phone, business_name, category_id, location, verified, subscription_status, security_question, security_answer, password FROM users WHERE id = ?");
    $stmt_user->bind_param("s", $subadminId);
    $stmt_user->execute();
    $result_user = $stmt_user->get_result();

    if ($result_user->num_rows > 0) {
        $userData = $result_user->fetch_assoc();
        $subadminName = htmlspecialchars($userData['name']);
        $businessName = htmlspecialchars($userData['business_name'] ?? 'Business Owner');
        $isVerified = $userData['verified'];
        // Re-set session name just in case it was updated in DB
        $_SESSION['user_name'] = $userData['name'];
    } else {
        // User data not found, possibly invalid session or user deleted
        session_destroy();
        header('Location: ../auth/login.php');
        exit;
    }
    $stmt_user->close();

    // Fetch category name if category_id exists
    $categoryName = 'Not Set';
    if (!empty($userData['category_id'])) {
        $stmt_cat = $conn->prepare("SELECT name FROM categories WHERE id = ?");
        $stmt_cat->bind_param("s", $userData['category_id']);
        $stmt_cat->execute();
        $result_cat = $stmt_cat->get_result();
        if ($cat = $result_cat->fetch_assoc()) {
            $categoryName = htmlspecialchars($cat['name']);
        }
        $stmt_cat->close();
    }

    // Fetch unread messages count for sidebar UI
    $stmt_unread_count = $conn->prepare("SELECT COUNT(id) AS unread_count FROM messages WHERE recipient_id = ? AND is_read = 0");
    $stmt_unread_count->bind_param("s", $subadminId);
    $stmt_unread_count->execute();
    $unreadMessagesResult = $stmt_unread_count->get_result()->fetch_assoc();
    $unreadMessagesCount = $unreadMessagesResult['unread_count'];
    $stmt_unread_count->close();

    // Fetch total applicants count for sidebar UI
    $stmt_applicants_count = $conn->prepare("
        SELECT COUNT(a.id) AS total_applicants 
        FROM applications a
        JOIN posts p ON a.post_id = p.id
        WHERE p.user_id = ?
    ");
    $stmt_applicants_count->bind_param("s", $subadminId);
    $stmt_applicants_count->execute();
    $totalApplicantsResult = $stmt_applicants_count->get_result()->fetch_assoc();
    $totalApplicants = $totalApplicantsResult['total_applicants'];
    $stmt_applicants_count->close();

} catch (Exception $e) {
    error_log("Error fetching subadmin data for settings: " . $e->getMessage());
    die("An error occurred while loading your settings. Please try again later.");
}

// Initialize message for user feedback (success/error after an action)
$message = '';
$message_type = '';

// --- Handle Form Submissions (POST requests) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    switch ($action) {
        case 'update_profile':
            $name = filter_input(INPUT_POST, 'name', FILTER_SANITIZE_SPECIAL_CHARS);
            $phone = filter_input(INPUT_POST, 'phone', FILTER_SANITIZE_SPECIAL_CHARS);
            $location = filter_input(INPUT_POST, 'location', FILTER_SANITIZE_SPECIAL_CHARS);

            if (empty($name)) {
                $message = 'Full Name cannot be empty.';
                $message_type = 'error';
            } else {
                try {
                    $stmt_update = $conn->prepare("UPDATE users SET name = ?, phone = ?, location = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
                    $stmt_update->bind_param("ssss", $name, $phone, $location, $subadminId);
                    if ($stmt_update->execute()) {
                        $message = 'Profile updated successfully.';
                        $message_type = 'success';
                        $_SESSION['user_name'] = $name; // Update session name
                        $userData['name'] = $name; // Update local userData array
                        $userData['phone'] = $phone;
                        $userData['location'] = $location;
                    } else {
                        $message = 'Error updating profile: ' . $stmt_update->error;
                        $message_type = 'error';
                    }
                    $stmt_update->close();
                } catch (Exception $e) {
                    $message = 'Database error updating profile: ' . $e->getMessage();
                    $message_type = 'error';
                    error_log("Update profile DB error: " . $e->getMessage());
                }
            }
            break;

        case 'update_business':
            $business_name = filter_input(INPUT_POST, 'business_name', FILTER_SANITIZE_SPECIAL_CHARS);

            if (empty($business_name)) {
                $message = 'Business Name cannot be empty.';
                $message_type = 'error';
            } else {
                try {
                    $stmt_update = $conn->prepare("UPDATE users SET business_name = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
                    $stmt_update->bind_param("ss", $business_name, $subadminId);
                    if ($stmt_update->execute()) {
                        $message = 'Business details updated successfully.';
                        $message_type = 'success';
                        $userData['business_name'] = $business_name; // Update local userData array
                    } else {
                        $message = 'Error updating business details: ' . $stmt_update->error;
                        $message_type = 'error';
                    }
                    $stmt_update->close();
                } catch (Exception $e) {
                    $message = 'Database error updating business details: ' . $e->getMessage();
                    $message_type = 'error';
                    error_log("Update business DB error: " . $e->getMessage());
                }
            }
            break;

        case 'change_password':
            $current_password = $_POST['current_password'] ?? '';
            $new_password = $_POST['new_password'] ?? '';
            $confirm_password = $_POST['confirm_password'] ?? '';

            if (empty($current_password) || empty($new_password) || empty($confirm_password)) {
                $message = 'All password fields are required.';
                $message_type = 'error';
            } elseif (!password_verify($current_password, $userData['password'])) {
                $message = 'Current password is incorrect.';
                $message_type = 'error';
            } elseif ($new_password !== $confirm_password) {
                $message = 'New password and confirm password do not match.';
                $message_type = 'error';
            } elseif (strlen($new_password) < 8) {
                $message = 'New password must be at least 8 characters long.';
                $message_type = 'error';
            } else {
                $hashed_new_password = password_hash($new_password, PASSWORD_DEFAULT);
                try {
                    $stmt_update = $conn->prepare("UPDATE users SET password = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
                    $stmt_update->bind_param("ss", $hashed_new_password, $subadminId);
                    if ($stmt_update->execute()) {
                        $message = 'Password changed successfully.';
                        $message_type = 'success';
                        $userData['password'] = $hashed_new_password; // Update local hash
                    } else {
                        $message = 'Error changing password: ' . $stmt_update->error;
                        $message_type = 'error';
                    }
                    $stmt_update->close();
                } catch (Exception $e) {
                    $message = 'Database error changing password: ' . $e->getMessage();
                    $message_type = 'error';
                    error_log("Change password DB error: " . $e->getMessage());
                }
            }
            break;

        case 'update_security_question':
            $security_question = filter_input(INPUT_POST, 'security_question', FILTER_SANITIZE_SPECIAL_CHARS);
            $security_answer = filter_input(INPUT_POST, 'security_answer', FILTER_SANITIZE_SPECIAL_CHARS);
            $password_for_security = $_POST['password_for_security'] ?? '';

            if (empty($security_question) || empty($security_answer) || empty($password_for_security)) {
                $message = 'All security question fields and password are required.';
                $message_type = 'error';
            } elseif (!password_verify($password_for_security, $userData['password'])) {
                $message = 'Incorrect password for security question update.';
                $message_type = 'error';
            } else {
                $hashed_security_answer = password_hash($security_answer, PASSWORD_DEFAULT);
                try {
                    $stmt_update = $conn->prepare("UPDATE users SET security_question = ?, security_answer = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
                    $stmt_update->bind_param("ssss", $security_question, $hashed_security_answer, $subadminId);
                    if ($stmt_update->execute()) {
                        $message = 'Security question updated successfully.';
                        $message_type = 'success';
                        $userData['security_question'] = $security_question; // Update local array
                        $userData['security_answer'] = $hashed_security_answer;
                    } else {
                        $message = 'Error updating security question: ' . $stmt_update->error;
                        $message_type = 'error';
                    }
                    $stmt_update->close();
                } catch (Exception $e) {
                    $message = 'Database error updating security question: ' . $e->getMessage();
                    $message_type = 'error';
                    error_log("Update security question DB error: " . $e->getMessage());
                }
            }
            break;

        default:
            $message = 'Invalid action requested.';
            $message_type = 'error';
            break;
    }
}

// Close database connection at the end of the script execution
$conn->close();

// --- Helper Functions for HTML Rendering ---

/**
 * Determines the Tailwind CSS class for a status badge.
 * Used for verification status in sidebar.
 *
 * @param int $isVerified 0 for pending/unverified, 1 for verified.
 * @return string The appropriate CSS class.
 */
function getStatusColorClass($isVerified) {
    return $isVerified ? 'bg-litify-accent text-litify-accent' : 'bg-yellow-500 text-yellow-500';
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Litify | Settings</title>
    <!-- Tailwind CSS via CDN for rapid styling -->
    <script src="https://cdn.tailwindcss.com"></script>
    <!-- Font Awesome for scalable vector icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script>
        // Tailwind CSS configuration with custom color palette and shadows
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        litify: {
                            primary: '#4f46e5',   /* Indigo 600 */
                            secondary: '#7c3aed', /* Purple 600 */
                            accent: '#10b981',    /* Emerald 500 */
                            dark: '#1e293b',      /* Slate 800 */
                            light: '#f8fafc'      /* Slate 50 */
                        }
                    },
                    boxShadow: {
                        'soft': '0 10px 30px -15px rgba(0, 0, 0, 0.1)',
                        'hard': '0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06)'
                    }
                }
            }
        }
    </script>
    <style>
        /* Import Inter font from Google Fonts for consistent typography */
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap');
        
        /* Global styles to prevent unwanted horizontal scrolling */
        html, body {
            overflow-x: hidden; /* Prevents horizontal scrolling */
        }

        body {
            font-family: 'Inter', sans-serif;
            background-color: #f8fafc; /* Tailwind's bg-litify-light */
            display: flex; /* Use flexbox for main layout */
            min-height: 100vh; /* Ensure body takes full viewport height */
            box-sizing: border-box; /* Crucial for consistent sizing */
        }
        
        /* Custom transitions and animations for various UI elements */
        .sidebar {
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .sidebar-item {
            transition: all 0.2s ease;
        }
        .sidebar-item:hover {
            transform: translateX(4px); /* Slight horizontal shift on hover for nav items */
        }
        .badge-pulse {
            animation: pulse 2s infinite; /* Pulsing animation for notification badges */
        }
        @keyframes pulse {
            0% {
                box-shadow: 0 0 0 0 rgba(79, 70, 229, 0.7);
            }
            70% {
                box-shadow: 0 0 0 10px rgba(79, 70, 229, 0);
            }
            100% {
                box-shadow: 0 0 0 0 rgba(79, 70, 229, 0);
            }
        }
        
        /* Mobile-specific styles (screens up to 767px wide) */
        @media (max-width: 767px) {
            .sidebar {
                transform: translateX(-100%); /* Hidden by default on mobile screens */
                z-index: 50; /* Ensures sidebar is above other content when open */
                position: fixed; /* Ensures it slides from fixed position */
                height: 100vh; /* Takes full height */
                overflow-y: auto; /* Allows sidebar content to scroll */
            }
            .sidebar-open {
                transform: translateX(0); /* Sidebar becomes visible when 'sidebar-open' class is added */
            }
            .overlay {
                display: none; /* Hidden by default */
                position: fixed;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background-color: rgba(0, 0, 0, 0.5); /* Semi-transparent black overlay */
                z-index: 40; /* Behind sidebar but above main content */
            }
            .overlay-open {
                display: block; /* Overlay becomes visible when 'overlay-open' class is added */
            }

            /* Mobile Header specific styles */
            .mobile-header {
                position: fixed;
                top: 0;
                left: 0;
                width: 100vw; /* Ensure it matches viewport width precisely */
                z-index: 30; /* Ensures mobile header is above content */
                background-color: #fff;
                box-shadow: 0 2px 4px rgba(0,0,0,0.05);
                padding: 0.75rem 1rem; /* Consistent padding */
            }

            /* Adjust main content wrapper padding to account for fixed mobile header */
            .main-content-wrapper {
                padding-top: 5rem; /* Sufficient padding-top for mobile header clearance (approx. 80px) */
            }

            /* Form responsiveness */
            .settings-form-section {
                padding: 1rem;
            }
            .settings-form-section h3 {
                font-size: 1.125rem; /* text-lg */
            }
            .settings-form-section label {
                margin-top: 0.75rem; /* space-y-3 equivalent */
            }
            .settings-form-section .btn-group {
                flex-direction: column;
                gap: 0.75rem; /* space-y-3 */
            }
            .settings-form-section .btn-group > button,
            .settings-form-section .btn-group > a {
                width: 100%;
            }
        }

        /* Desktop specific overrides (screens 768px wide and above) */
        @media (min-width: 768px) {
            .sidebar {
                position: fixed; /* Make sidebar fixed on desktop */
                height: 100vh;   /* Make sidebar take full viewport height */
                overflow-y: auto; /* Allow sidebar content to scroll independently */
            }

            .main-content-wrapper {
                margin-left: 16rem; /* Equivalent to w-64 for the sidebar on desktop */
                padding-top: 0; /* Reset padding-top as main-scrollable-content handles it */
            }
            .desktop-header {
                display: block; /* Ensure desktop header is visible */
                position: fixed; /* Make it fixed */
                top: 0;
                left: 16rem; /* Starts after the fixed sidebar */
                width: calc(100% - 16rem); /* Takes remaining width */
                z-index: 30; /* Ensures desktop header is above content */
                background-color: #fff;
                box-shadow: 0 2px 4px rgba(0,0,0,0.05);
                height: 80px; /* Explicit height for desktop header */
            }
            .mobile-header {
                display: none; /* Hide mobile header on desktop */
            }

            /* Adjust main content area to account for fixed desktop header */
            .main-scrollable-content {
                padding-top: 80px; /* Match desktop header height for clearance */
                flex-grow: 1; /* Ensures content takes available vertical space */
                overflow-y: auto; /* Allow content to scroll if it overflows */
            }
        }
    </style>
</head>
<body class="bg-litify-light">
    <!-- Mobile overlay: Appears when the mobile sidebar is open to dim the main content -->
    <div id="overlay" class="overlay"></div>

    <!-- Sidebar: Fixed on desktop, sliding on mobile -->
    <div id="sidebar" class="sidebar fixed inset-y-0 left-0 w-64 bg-white shadow-lg z-50 flex-shrink-0 flex flex-col">
        <div class="flex items-center justify-between p-6 border-b border-gray-100">
            <div class="flex items-center space-x-2">
                <div class="w-8 h-8 rounded-lg bg-litify-primary flex items-center justify-center">
                    <i class="fas fa-cube text-white text-lg"></i>
                </div>
                <span class="text-xl font-bold text-litify-dark">Litify</span>
            </div>
            <!-- Close button for the sidebar on mobile views -->
            <button id="sidebar-close" class="md:hidden text-gray-400 hover:text-gray-500">
                <i class="fas fa-times"></i>
            </button>
        </div>
        
        <!-- User Profile Section within the Sidebar -->
        <div class="p-6 border-b border-gray-100">
            <div class="flex items-center space-x-4">
                <div class="relative">
                    <!-- User profile avatar: dynamically displays first letter of user's name -->
                    <img class="w-12 h-12 rounded-full object-cover" 
                         src="https://placehold.co/256x256/4f46e5/ffffff?text=<?= substr(htmlspecialchars($subadminName), 0, 1) ?>" 
                         alt="User profile">
                    <!-- Status badge: Green for verified, yellow for pending approval -->
                    <span class="absolute bottom-0 right-0 w-3 h-3 <?= getStatusColorClass($isVerified) ?> rounded-full border-2 border-white"></span>
                </div>
                <div>
                    <h3 class="text-sm font-semibold text-litify-dark"><?= htmlspecialchars($subadminName) ?></h3>
                    <p class="text-xs text-gray-500"><?= htmlspecialchars($businessName) ?: 'Business Owner' ?></p>
                </div>
            </div>
        </div>
        
        <!-- Main Navigation Links in Sidebar -->
        <nav class="p-4 flex-grow overflow-y-auto">
            <div class="space-y-1">
                <a href="dashboard.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-chart-pie mr-3"></i>
                    <span>Dashboard</span>
                </a>
                <a href="create_post.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-plus-circle mr-3"></i>
                    <span>Create Post</span>
                </a>
                <a href="posts.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-list mr-3"></i>
                    <span>My Posts</span>
                </a>
                <a href="messages.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-envelope mr-3"></i>
                    <span>Messages</span>
                    <?php if ($unreadMessagesCount > 0): ?>
                        <span class="ml-auto inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800"><?= $unreadMessagesCount ?></span>
                    <?php endif; ?>
                </a>
                <a href="applicants.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-users mr-3"></i>
                    <span>Applicants</span>
                    <?php if ($totalApplicants > 0): ?>
                        <span class="ml-auto inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800"><?= $totalApplicants ?></span>
                    <?php endif; ?>
                </a>
                <a href="mini_site.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-globe mr-3"></i>
                    <span>Mini-Site</span>
                </a>
                <a href="payments.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-credit-card mr-3"></i>
                    <span>Payments</span>
                </a>
                <a href="settings.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                    <i class="fas fa-cog mr-3 text-litify-primary"></i>
                    <span>Settings</span>
                </a>
            </div>
        </nav>
        
        <!-- Upgrade Banner (static, as per original design) -->
        <div class="p-4 mt-auto">
            <div class="bg-litify-primary bg-opacity-10 rounded-lg p-4">
                <div class="flex items-start">
                    <div class="flex-shrink-0">
                        <i class="fas fa-gem text-litify-primary"></i>
                    </div>
                    <div class="ml-3">
                        <h4 class="text-sm font-medium text-litify-dark">Upgrade to Pro</h4>
                        <p class="text-xs text-gray-500 mt-1">Get premium features and more visibility</p>
                        <button class="mt-2 inline-flex items-center px-3 py-1 border border-transparent text-xs font-medium rounded-md shadow-sm text-white bg-litify-primary hover:bg-litify-secondary">
                            Upgrade Now
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Logout Button for desktop sidebar -->
        <div class="p-4 hidden md:block">
            <a href="../auth/logout.php" class="block w-full text-center py-2 px-4 rounded-md bg-red-600 hover:bg-red-700 text-white font-medium shadow-sm">
                <i class="fas fa-sign-out-alt mr-2"></i> Log Out
            </a>
        </div>
    </div>

    <!-- Main Content Area Wrapper -->
    <div class="main-content-wrapper flex-grow md:ml-64">
        <!-- Mobile Header: Visible only on small screens, fixed at the top -->
        <div class="mobile-header md:hidden bg-white shadow-sm">
            <div class="flex items-center justify-between px-4 py-3">
                <button id="sidebar-toggle" class="text-gray-500 hover:text-gray-600">
                    <i class="fas fa-bars text-xl"></i>
                </button>
                <div class="flex items-center space-x-4">
                    <button class="relative text-gray-500 hover:text-gray-600">
                        <i class="fas fa-bell"></i>
                        <span class="absolute top-0 right-0 w-2 h-2 bg-red-500 rounded-full badge-pulse"></span>
                    </button>
                    <button class="relative text-gray-500 hover:text-gray-600">
                        <i class="fas fa-envelope"></i>
                        <?php if ($unreadMessagesCount > 0): ?>
                            <span class="absolute top-0 right-0 w-2 h-2 bg-blue-500 rounded-full badge-pulse"></span>
                        <?php endif; ?>
                    </button>
                    <div class="relative">
                           <img class="w-8 h-8 rounded-full" 
                                 src="https://placehold.co/256x256/4f46e5/ffffff?text=<?= substr(htmlspecialchars($subadminName), 0, 1) ?>" 
                                 alt="User profile">
                           <span class="absolute bottom-0 right-0 w-2 h-2 <?= getStatusColorClass($isVerified) ?> rounded-full border-2 border-white"></span>
                    </div>
                </div>
                <!-- Logout Button for mobile header (placed here for visibility in compact view) -->
                <a href="../auth/logout.php" class="text-gray-500 hover:text-red-600 text-sm flex items-center ml-2">
                    <i class="fas fa-sign-out-alt mr-1"></i>
                    <span class="sr-only">Log Out</span>
                </a>
            </div>
        </div>

        <!-- Desktop Header: Fixed at the top for larger screens -->
        <header class="desktop-header hidden md:block bg-white shadow-sm py-4">
            <div class="max-w-7xl mx-auto px-6 flex items-center justify-between">
                <h1 class="text-2xl font-bold text-litify-dark">Settings</h1>
                <div class="flex items-center space-x-6">
                    <button class="relative text-gray-500 hover:text-gray-600">
                        <i class="fas fa-bell text-xl"></i>
                        <span class="absolute top-0 right-0 w-2 h-2 bg-red-500 rounded-full badge-pulse"></span>
                    </button>
                    <button class="relative text-gray-500 hover:text-gray-600">
                        <i class="fas fa-envelope text-xl"></i>
                        <?php if ($unreadMessagesCount > 0): ?>
                            <span class="absolute top-0 right-0 w-2 h-2 bg-blue-500 rounded-full badge-pulse"></span>
                        <?php endif; ?>
                    </button>
                    <div class="flex items-center space-x-2">
                           <img class="w-8 h-8 rounded-full" 
                                 src="https://placehold.co/256x256/4f46e5/ffffff?text=<?= substr(htmlspecialchars($subadminName), 0, 1) ?>" 
                                 alt="User profile">
                        <span class="text-sm font-medium text-litify-dark"><?= htmlspecialchars($subadminName) ?></span>
                        <a href="../auth/logout.php" class="text-sm text-gray-500 hover:text-red-600"><i class="fas fa-sign-out-alt ml-1"></i></a>
                    </div>
                </div>
            </div>
        </header>

        <!-- Main Content Area -->
        <main class="main-scrollable-content max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
            <?php if ($message): ?>
                <div class="mb-4 p-4 rounded-lg <?= $message_type === 'success' ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700' ?>">
                    <?= $message ?>
                </div>
            <?php endif; ?>

            <!-- User Profile Settings -->
            <div class="bg-white rounded-xl shadow-sm overflow-hidden mb-8 settings-form-section">
                <div class="px-6 py-5 border-b border-gray-100">
                    <h3 class="text-lg font-semibold text-litify-dark">Personal Information</h3>
                    <p class="text-sm text-gray-500 mt-1">Update your personal details here.</p>
                </div>
                <form action="settings.php" method="POST" class="p-6">
                    <input type="hidden" name="action" value="update_profile">
                    <div class="grid grid-cols-1 gap-y-4 sm:grid-cols-2 sm:gap-x-6">
                        <div>
                            <label for="name" class="block text-sm font-medium text-gray-700">Full Name</label>
                            <input type="text" id="name" name="name" value="<?= htmlspecialchars($userData['name']) ?>" required class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                        </div>
                        <div>
                            <label for="email" class="block text-sm font-medium text-gray-700">Email Address</label>
                            <input type="email" id="email" name="email" value="<?= htmlspecialchars($userData['email']) ?>" readonly disabled class="mt-1 block w-full shadow-sm sm:text-sm border-gray-300 rounded-md bg-gray-100 cursor-not-allowed">
                            <p class="mt-1 text-xs text-gray-500">Email cannot be changed.</p>
                        </div>
                        <div>
                            <label for="phone" class="block text-sm font-medium text-gray-700">Phone Number</label>
                            <input type="tel" id="phone" name="phone" value="<?= htmlspecialchars($userData['phone'] ?? '') ?>" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                        </div>
                        <div>
                            <label for="location" class="block text-sm font-medium text-gray-700">Location</label>
                            <input type="text" id="location" name="location" value="<?= htmlspecialchars($userData['location'] ?? '') ?>" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                        </div>
                    </div>
                    <div class="mt-6 flex justify-end">
                        <button type="submit" class="inline-flex justify-center py-2 px-4 border border-transparent shadow-sm text-sm font-medium rounded-md text-white bg-litify-primary hover:bg-litify-secondary focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-litify-primary">
                            Save Profile
                        </button>
                    </div>
                </form>
            </div>

            <!-- Business Information Settings -->
            <div class="bg-white rounded-xl shadow-sm overflow-hidden mb-8 settings-form-section">
                <div class="px-6 py-5 border-b border-gray-100">
                    <h3 class="text-lg font-semibold text-litify-dark">Business Information</h3>
                    <p class="text-sm text-gray-500 mt-1">Manage your business details and primary category.</p>
                </div>
                <form action="settings.php" method="POST" class="p-6">
                    <input type="hidden" name="action" value="update_business">
                    <div class="grid grid-cols-1 gap-y-4 sm:grid-cols-2 sm:gap-x-6">
                        <div>
                            <label for="business_name" class="block text-sm font-medium text-gray-700">Business Name</label>
                            <input type="text" id="business_name" name="business_name" value="<?= htmlspecialchars($userData['business_name'] ?? '') ?>" required class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                        </div>
                        <div>
                            <label for="category" class="block text-sm font-medium text-gray-700">Primary Business Category</label>
                            <input type="text" id="category" value="<?= $categoryName ?>" readonly disabled class="mt-1 block w-full shadow-sm sm:text-sm border-gray-300 rounded-md bg-gray-100 cursor-not-allowed">
                            <p class="mt-1 text-xs text-gray-500">To change your primary category, please contact support.</p>
                        </div>
                    </div>
                    <div class="mt-6 flex justify-end">
                        <button type="submit" class="inline-flex justify-center py-2 px-4 border border-transparent shadow-sm text-sm font-medium rounded-md text-white bg-litify-primary hover:bg-litify-secondary focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-litify-primary">
                            Save Business Details
                        </button>
                    </div>
                </form>
            </div>

            <!-- Change Password -->
            <div class="bg-white rounded-xl shadow-sm overflow-hidden mb-8 settings-form-section">
                <div class="px-6 py-5 border-b border-gray-100">
                    <h3 class="text-lg font-semibold text-litify-dark">Change Password</h3>
                    <p class="text-sm text-gray-500 mt-1">Update your account password regularly for security.</p>
                </div>
                <form action="settings.php" method="POST" class="p-6">
                    <input type="hidden" name="action" value="change_password">
                    <div class="grid grid-cols-1 gap-y-4 sm:grid-cols-2 sm:gap-x-6">
                        <div>
                            <label for="current_password" class="block text-sm font-medium text-gray-700">Current Password</label>
                            <input type="password" id="current_password" name="current_password" required class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                        </div>
                        <div></div> <!-- Empty div for layout spacing -->
                        <div>
                            <label for="new_password" class="block text-sm font-medium text-gray-700">New Password</label>
                            <input type="password" id="new_password" name="new_password" required class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                            <p class="mt-1 text-xs text-gray-500">Minimum 8 characters.</p>
                        </div>
                        <div>
                            <label for="confirm_password" class="block text-sm font-medium text-gray-700">Confirm New Password</label>
                            <input type="password" id="confirm_password" name="confirm_password" required class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                        </div>
                    </div>
                    <div class="mt-6 flex justify-end">
                        <button type="submit" class="inline-flex justify-center py-2 px-4 border border-transparent shadow-sm text-sm font-medium rounded-md text-white bg-litify-primary hover:bg-litify-secondary focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-litify-primary">
                            Change Password
                        </button>
                    </div>
                </form>
            </div>

            <!-- Security Question & Answer -->
            <div class="bg-white rounded-xl shadow-sm overflow-hidden mb-8 settings-form-section">
                <div class="px-6 py-5 border-b border-gray-100">
                    <h3 class="text-lg font-semibold text-litify-dark">Security Question</h3>
                    <p class="text-sm text-gray-500 mt-1">Set a security question for account recovery purposes.</p>
                </div>
                <form action="settings.php" method="POST" class="p-6">
                    <input type="hidden" name="action" value="update_security_question">
                    <div class="grid grid-cols-1 gap-y-4 sm:grid-cols-2 sm:gap-x-6">
                        <div>
                            <label for="security_question" class="block text-sm font-medium text-gray-700">Your Security Question</label>
                            <input type="text" id="security_question" name="security_question" value="<?= htmlspecialchars($userData['security_question'] ?? '') ?>" required class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md" placeholder="e.g., What was your first pet's name?">
                        </div>
                        <div>
                            <label for="security_answer" class="block text-sm font-medium text-gray-700">Your Answer</label>
                            <input type="password" id="security_answer" name="security_answer" required class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md" placeholder="Enter your answer">
                        </div>
                        <div class="sm:col-span-2">
                            <label for="password_for_security" class="block text-sm font-medium text-gray-700">Your Password (for verification)</label>
                            <input type="password" id="password_for_security" name="password_for_security" required class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md" placeholder="Enter your current password">
                            <p class="mt-1 text-xs text-gray-500">Enter your current password to confirm changes.</p>
                        </div>
                    </div>
                    <div class="mt-6 flex justify-end">
                        <button type="submit" class="inline-flex justify-center py-2 px-4 border border-transparent shadow-sm text-sm font-medium rounded-md text-white bg-litify-primary hover:bg-litify-secondary focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-litify-primary">
                            Save Security Question
                        </button>
                    </div>
                </form>
            </div>
        </main>
    </div>

    <!-- Floating Action Button: Shortcut to create a new post (retained for consistency) -->
    <div class="fixed bottom-6 right-6 z-30">
        <a href="create_post.php" class="floating-btn p-5 bg-litify-primary text-white rounded-full shadow-lg hover:bg-litify-secondary">
            <i class="fas fa-plus text-xl"></i>
        </a>
    </div>

    <script>
        // --- Sidebar Toggles ---
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('overlay');
        const sidebarToggle = document.getElementById('sidebar-toggle'); 
        const sidebarClose = document.getElementById('sidebar-close'); 
        
        // Event listener to open the sidebar when the hamburger icon is clicked
        sidebarToggle.addEventListener('click', () => {
            sidebar.classList.add('sidebar-open');
            overlay.classList.add('overlay-open');
        });
        
        // Event listener to close the sidebar when the close button inside it is clicked
        sidebarClose.addEventListener('click', () => {
            sidebar.classList.remove('sidebar-open');
            overlay.classList.remove('overlay-open');
        });
        
        // Event listener to close the sidebar when the overlay (background) is clicked
        overlay.addEventListener('click', () => {
            sidebar.classList.remove('sidebar-open');
            overlay.classList.remove('overlay-open');
        });

        // Event listener to automatically close the sidebar if the window is resized to desktop size
        window.addEventListener('resize', () => {
            if (window.innerWidth >= 768) { // md breakpoint in Tailwind CSS (768px)
                sidebar.classList.remove('sidebar-open');
                const currentOverlay = document.getElementById('overlay');
                if (currentOverlay) {
                    currentOverlay.classList.remove('overlay-open');
                }
            }
        });
    </script>
</body>
</html>
