<?php
// file: subadmin/payments.php
// This page allows a logged-in sub-admin to view their payment history
// and submit new payment proofs for verification, subscription, or featured ads.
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
$totalApplicants = 0; // Placeholder: In a real application, this would be queried from the 'applications' table
$subscriptionStatus = 'inactive'; // Default subscription status

try {
    // Fetch sub-admin details (business name, verification status, subscription status) for sidebar UI
    $stmt_user = $conn->prepare("SELECT business_name, verified, subscription_status FROM users WHERE id = ?");
    $stmt_user->bind_param("s", $subadminId);
    $stmt_user->execute();
    $result_user = $stmt_user->get_result();

    if ($result_user->num_rows > 0) {
        $userData = $result_user->fetch_assoc();
        $businessName = htmlspecialchars($userData['business_name'] ?? 'Business Owner');
        $isVerified = $userData['verified'];
        $subscriptionStatus = htmlspecialchars($userData['subscription_status']);
    }
    $stmt_user->close();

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
    error_log("Error fetching subadmin profile data or counts: " . $e->getMessage());
}

// Initialize message for user feedback (e.g., success/error after an action)
$message = '';
$message_type = '';

// --- Handle Payment Proof Submission Request (POST method) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_payment_proof') {
    $purpose = filter_input(INPUT_POST, 'purpose', FILTER_SANITIZE_SPECIAL_CHARS);
    $amount = filter_input(INPUT_POST, 'amount', FILTER_VALIDATE_FLOAT);

    // Validate inputs
    if (!in_array($purpose, ['verification', 'subscription', 'featured_ad'])) {
        $message = 'Invalid payment purpose selected.';
        $message_type = 'error';
    } elseif ($amount <= 0) {
        $message = 'Invalid amount provided.';
        $message_type = 'error';
    } elseif (!isset($_FILES['proof_file']) || $_FILES['proof_file']['error'] !== UPLOAD_ERR_OK) {
        $message = 'Payment proof file is required.';
        $message_type = 'error';
    } else {
        $uploadDir = '../uploads/payments/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true); // Create directory if it doesn't exist
        }

        $fileTmpPath = $_FILES['proof_file']['tmp_name'];
        $fileName = $_FILES['proof_file']['name'];
        $fileSize = $_FILES['proof_file']['size'];
        $fileType = $_FILES['proof_file']['type'];
        $fileNameCmps = explode(".", $fileName);
        $fileExtension = strtolower(end($fileNameCmps));
        $newFileName = uniqid('proof_') . '.' . $fileExtension;
        $destPath = $uploadDir . $newFileName;
        $dbFilePath = 'uploads/payments/' . $newFileName; // Path to store in DB

        // Allowed file types (you might want to restrict these further)
        $allowedFileTypes = ['jpg', 'jpeg', 'png', 'pdf'];
        if (!in_array($fileExtension, $allowedFileTypes)) {
            $message = 'Invalid file type. Only JPG, PNG, and PDF are allowed.';
            $message_type = 'error';
        } elseif ($fileSize > 5 * 1024 * 1024) { // 5MB limit
            $message = 'File size exceeds 5MB limit.';
            $message_type = 'error';
        } else {
            if (move_uploaded_file($fileTmpPath, $destPath)) {
                try {
                    // Insert payment record into the 'payments' table
                    $paymentId = uniqid('pay_'); // Simple unique ID for payment, UUID is also an option
                    $stmt_insert = $conn->prepare("INSERT INTO payments (id, user_id, amount, purpose, proof_file, status) VALUES (?, ?, ?, ?, ?, 'pending')");
                    $stmt_insert->bind_param("ssdss", $paymentId, $subadminId, $amount, $purpose, $dbFilePath);
                    
                    if ($stmt_insert->execute()) {
                        $message = 'Payment proof submitted successfully! It is now pending Superadmin approval.';
                        $message_type = 'success';
                    } else {
                        $message = 'Failed to record payment in database: ' . $stmt_insert->error;
                        $message_type = 'error';
                    }
                    $stmt_insert->close();
                } catch (Exception $e) {
                    $message = 'Database error: ' . $e->getMessage();
                    $message_type = 'error';
                    error_log("Payment submission DB error: " . $e->getMessage());
                }
            } else {
                $message = 'Failed to upload file. Check directory permissions.';
                $message_type = 'error';
            }
        }
    }
}

// --- Fetch Payment History for Display ---
$payments = []; // Initialize an empty array
try {
    // Fetch all payment records for the logged-in sub-admin
    $stmt_payments = $conn->prepare("
        SELECT 
            id, amount, purpose, status, proof_file, created_at, updated_at
        FROM 
            payments
        WHERE 
            user_id = ?
        ORDER BY 
            created_at DESC
    ");
    $stmt_payments->bind_param("s", $subadminId);
    $stmt_payments->execute();
    $result_payments = $stmt_payments->get_result();

    while ($payment = $result_payments->fetch_assoc()) {
        $payments[] = $payment;
    }
    $stmt_payments->close();

} catch (Exception $e) {
    $message = "Failed to load payment history: " . $e->getMessage();
    $message_type = 'error';
    error_log("Error loading payments: " . $e->getMessage());
}

// Close database connection at the end of the script execution
$conn->close();

// --- Helper Functions for HTML Rendering ---

/**
 * Determines the Tailwind CSS class for a payment's status badge.
 *
 * @param string $status The payment status (e.g., 'pending', 'approved', 'rejected').
 * @return string The appropriate CSS class.
 */
function getPaymentStatusClass($status) {
    switch ($status) {
        case 'pending':   return 'bg-yellow-100 text-yellow-800';
        case 'approved':  return 'bg-green-100 text-green-800';
        case 'rejected':  return 'bg-red-100 text-red-800';
        case 'active':    return 'bg-green-100 text-green-800'; // For subscription status
        case 'inactive':  return 'bg-red-100 text-red-800';   // For subscription status
        default:          return 'bg-gray-100 text-gray-700';
    }
}

/**
 * Formats a date string into a readable format.
 *
 * @param string $dateString The date string from the database.
 * @return string Formatted date.
 */
function formatDateTime($dateString) {
    if (!$dateString) return 'N/A';
    return date('M d, Y \a\t h:i A', strtotime($dateString));
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Litify | Payments</title>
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

            /* Table responsiveness - converts to stacked cards on mobile */
            .payments-table thead {
                display: none; /* Hide table headers on mobile */
            }
            .payments-table tbody, .payments-table tr, .payments-table td {
                display: block; /* Make rows and cells behave like block elements */
                width: 100%; /* Ensure they take full width */
            }
            .payments-table tr {
                margin-bottom: 1rem;
                border: 1px solid #e5e7eb; /* Add a border to separate rows */
                border-radius: 0.5rem;
                overflow: hidden; /* Ensure rounded corners clip content */
                background-color: #fff;
                box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            }
            .payments-table td {
                text-align: right; /* Align content to the right */
                padding: 0.75rem 1rem; /* Adjust padding */
                position: relative; /* For pseudo-elements */
                padding-left: 50%; /* Make space for pseudo-element label */
                font-size: 0.875rem; /* Smaller font size for mobile table cells */
                white-space: normal; /* Allow text to wrap */
            }
            .payments-table td::before {
                content: attr(data-label); /* Use data-label for content */
                position: absolute;
                left: 1rem;
                width: calc(50% - 1.5rem); /* Adjust width for label */
                text-align: left;
                font-weight: 500;
                color: #4b5563; /* Gray-700 */
            }
            .payments-table td:first-child { /* Purpose cell */
                text-align: left; /* Keep text left-aligned for first cell */
                padding-left: 1rem; /* Adjust padding */
            }
            .payments-table td:first-child .flex {
                flex-direction: column; /* Stack purpose and timestamp */
                align-items: flex-start;
            }
            .payments-table td:first-child::before {
                content: none; /* No label for first column on mobile */
            }
            .payments-table td:last-child { /* Proof cell */
                text-align: center;
                border-top: 1px solid #e5e7eb;
                padding-top: 1rem;
                padding-bottom: 1rem;
                padding-left: 1rem; /* Reset padding for center alignment */
            }
            .payments-table td:last-child::before {
                content: none; /* No label for actions */
            }
            .payments-table .flex-col.sm\\:flex-row {
                flex-direction: column; /* Ensure action buttons stack on mobile */
                align-items: center;
            }
            .payments-table .w-full.sm\\:w-auto {
                width: 100%; /* Make buttons full width on mobile */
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

        /* Modal specific styles */
        .modal {
            display: none; /* Hidden by default */
            position: fixed;
            z-index: 100; /* Ensure modals are on top */
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            overflow: auto; /* For overall modal scroll if content is too large */
            background-color: rgba(0,0,0,0.4);
            justify-content: center;
            align-items: center;
            padding: 1rem; /* Add padding for small screens */
            box-sizing: border-box; /* Include padding in width/height calculation */
        }
        .modal-content {
            background-color: #fefefe;
            margin: auto;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
            width: 90%; /* Default width for modal content */
            max-width: 600px; /* Limit max width for larger screens */
            position: relative;
            max-height: 95vh; /* Limit height to viewport height */
            overflow-y: auto; /* Enable vertical scrolling for modal content */
            box-sizing: border-box; /* Include padding in width/height calculation */
        }
        @media (max-width: 640px) { /* Adjust modal content for very small screens */
            .modal-content {
                width: 95%;
                padding: 15px;
            }
        }
        .modal-close {
            color: #aaa;
            float: right;
            font-size: 28px;
            font-weight: bold;
        }
        .modal-close:hover,
        .modal-close:focus {
            color: black;
            text-decoration: none;
            cursor: pointer;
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
                    <span class="absolute bottom-0 right-0 w-3 h-3 <?= $isVerified ? 'bg-litify-accent' : 'bg-yellow-500' ?> rounded-full border-2 border-white"></span>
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
                        <span class="ml-auto inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800 badge-pulse"><?= $unreadMessagesCount ?></span>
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
                <a href="payments.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                    <i class="fas fa-credit-card mr-3 text-litify-primary"></i>
                    <span>Payments</span>
                </a>
                <a href="settings.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-cog mr-3"></i>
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
                           <span class="absolute bottom-0 right-0 w-2 h-2 <?= $isVerified ? 'bg-litify-accent' : 'bg-yellow-500' ?> rounded-full border-2 border-white"></span>
                    </div>
                </div>
                <!-- Logout Button for mobile header -->
                <a href="../auth/logout.php" class="text-gray-500 hover:text-red-600 text-sm flex items-center ml-2">
                    <i class="fas fa-sign-out-alt mr-1"></i>
                    <span class="sr-only">Log Out</span> <!-- Screen reader only text -->
                </a>
            </div>
        </div>

        <!-- Desktop Header: Fixed at the top for larger screens -->
        <header class="desktop-header hidden md:block bg-white shadow-sm py-4">
            <div class="max-w-7xl mx-auto px-6 flex items-center justify-between">
                <h1 class="text-2xl font-bold text-litify-dark">Payments</h1>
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

            <!-- Current Subscription Status -->
            <div class="bg-white rounded-xl shadow-sm overflow-hidden p-6 mb-8">
                <div class="flex items-center justify-between flex-wrap gap-4">
                    <div>
                        <h3 class="text-xl font-semibold text-litify-dark">Your Subscription Status</h3>
                        <p class="text-sm text-gray-500 mt-1">Keep your subscription active to ensure full access to all features.</p>
                    </div>
                    <span class="inline-block px-3 py-1 text-sm font-semibold rounded-full <?= getPaymentStatusClass($subscriptionStatus) ?>">
                        <?= ucfirst(htmlspecialchars($subscriptionStatus)) ?>
                    </span>
                </div>
                <?php if ($subscriptionStatus !== 'active'): ?>
                    <div class="mt-4 p-3 bg-yellow-50 text-yellow-700 rounded-md text-sm">
                        <i class="fas fa-exclamation-triangle mr-2"></i> Your subscription is currently **<?= htmlspecialchars($subscriptionStatus) ?>**. Please make a payment to activate or renew.
                    </div>
                <?php endif; ?>
            </div>

            <!-- Payment Submission Section -->
            <div class="bg-white rounded-xl shadow-sm overflow-hidden mb-8">
                <div class="px-6 py-5 border-b border-gray-100">
                    <h3 class="text-lg font-semibold text-litify-dark">Submit New Payment Proof</h3>
                    <p class="text-sm text-gray-500 mt-1">Upload a screenshot or PDF of your payment for verification.</p>
                </div>
                <div class="p-6">
                    <form action="payments.php" method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="submit_payment_proof">
                        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <div>
                                <label for="purpose" class="block text-sm font-medium text-gray-700">Payment Purpose</label>
                                <select id="purpose" name="purpose" required class="mt-1 block w-full pl-3 pr-10 py-2 text-base border-gray-300 focus:outline-none focus:ring-litify-primary focus:border-litify-primary sm:text-sm rounded-md">
                                    <option value="">Select Purpose</option>
                                    <option value="verification">Account Verification Fee</option>
                                    <option value="subscription">Subscription Renewal/Upgrade</option>
                                    <option value="featured_ad">Featured Ad Payment</option>
                                </select>
                            </div>
                            <div>
                                <label for="amount" class="block text-sm font-medium text-gray-700">Amount Paid ($)</label>
                                <input type="number" id="amount" name="amount" step="0.01" min="0.01" required class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md" placeholder="e.g., 25.00">
                            </div>
                        </div>
                        <div class="mt-6">
                            <label for="proof_file" class="block text-sm font-medium text-gray-700">Payment Proof (Image/PDF)</label>
                            <div class="mt-1 flex justify-center px-6 pt-5 pb-6 border-2 border-gray-300 border-dashed rounded-md">
                                <div class="space-y-1 text-center">
                                    <svg class="mx-auto h-12 w-12 text-gray-400" stroke="currentColor" fill="none" viewBox="0 0 48 48" aria-hidden="true">
                                        <path d="M28 8H12a4 4 0 00-4 4v20m32-12v8m0 0v8a4 4 0 01-4 4H12a4 4 0 01-4-4v-4m32-4l-3.172-3.172a4 4 0 00-5.656 0L28 28m0 0l4 4m4-24h8m-4-4v8m-12 4h.02" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                    </svg>
                                    <div class="flex text-sm text-gray-600">
                                        <label for="proof_file" class="relative cursor-pointer bg-white rounded-md font-medium text-litify-primary hover:text-litify-secondary focus-within:outline-none focus-within:ring-2 focus-within:ring-offset-2 focus-within:ring-litify-primary">
                                            <span>Upload a file</span>
                                            <input id="proof_file" name="proof_file" type="file" required class="sr-only" accept="image/jpeg,image/png,application/pdf">
                                        </label>
                                        <p class="pl-1">or drag and drop</p>
                                    </div>
                                    <p class="text-xs text-gray-500">PNG, JPG, PDF up to 5MB</p>
                                </div>
                            </div>
                            <div id="file-preview" class="mt-4 hidden">
                                <img id="image-preview" class="max-w-xs max-h-48 object-contain rounded-md shadow-sm border border-gray-200" src="#" alt="File preview" style="display:none;">
                                <p id="file-name" class="text-sm text-gray-700 mt-2"></p>
                            </div>
                        </div>
                        <div class="mt-6">
                            <button type="submit" class="w-full inline-flex justify-center py-2 px-4 border border-transparent shadow-sm text-sm font-medium rounded-md text-white bg-litify-primary hover:bg-litify-secondary focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-litify-primary">
                                Submit Payment Proof
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Payment History Section -->
            <div class="bg-white rounded-xl shadow-sm overflow-hidden">
                <div class="px-6 py-5 border-b border-gray-100">
                    <h3 class="text-lg font-semibold text-litify-dark">Payment History</h3>
                    <p class="text-sm text-gray-500 mt-1">Review all your past payment submissions and their statuses.</p>
                </div>

                <?php if (empty($payments)): ?>
                    <div class="p-6 text-center text-gray-500">
                        <i class="fas fa-history text-4xl mb-3"></i>
                        <p class="text-lg font-medium">No payment history yet!</p>
                        <p class="mt-2 text-md">Your payment records will appear here after you submit proof.</p>
                    </div>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 payments-table">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                        Purpose
                                    </th>
                                    <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                        Amount
                                    </th>
                                    <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                        Date
                                    </th>
                                    <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                        Status
                                    </th>
                                    <th scope="col" class="relative px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">
                                        Proof
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                <?php foreach ($payments as $payment): ?>
                                    <tr class="hover:bg-gray-50 transition duration-150">
                                        <td class="px-6 py-4 whitespace-nowrap" data-label="Purpose">
                                            <div class="text-sm font-medium text-gray-900"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $payment['purpose']))) ?></div>
                                            <div class="text-xs text-gray-500"><?= formatDateTime($payment['created_at']) ?></div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900" data-label="Amount">
                                            $<?= number_format($payment['amount'], 2) ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500" data-label="Date">
                                            <?= formatDateTime($payment['created_at']) ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap" data-label="Status">
                                            <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full <?= getPaymentStatusClass($payment['status']) ?>">
                                                <?= ucfirst(htmlspecialchars($payment['status'])) ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium" data-label="Proof">
                                            <?php if ($payment['proof_file']): ?>
                                                <a href="../<?= htmlspecialchars($payment['proof_file']) ?>" target="_blank" class="text-blue-600 hover:text-blue-800 px-3 py-1 rounded-md border border-blue-600 sm:border-transparent w-full sm:w-auto text-center" title="View Proof">
                                                    <i class="fas fa-file-alt"></i> <span class="sm:hidden">View Proof</span>
                                                </a>
                                            <?php else: ?>
                                                <span class="text-gray-400">N/A</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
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

        // --- File Upload Preview (for Payment Proof) ---
        const proofFileInput = document.getElementById('proof_file');
        const filePreviewContainer = document.getElementById('file-preview');
        const imagePreview = document.getElementById('image-preview');
        const fileNameDisplay = document.getElementById('file-name');

        proofFileInput.addEventListener('change', function() {
            const file = this.files[0];
            if (file) {
                filePreviewContainer.classList.remove('hidden');
                fileNameDisplay.textContent = file.name;

                // Check if it's an image to show image preview
                if (file.type.startsWith('image/')) {
                    const reader = new FileReader();
                    reader.onload = function(e) {
                        imagePreview.src = e.target.result;
                        imagePreview.style.display = 'block';
                    };
                    reader.readAsDataURL(file);
                } else {
                    // Hide image preview for non-image files (e.g., PDF)
                    imagePreview.style.display = 'none';
                }
            } else {
                filePreviewContainer.classList.add('hidden');
                imagePreview.src = '';
                imagePreview.style.display = 'none';
                fileNameDisplay.textContent = '';
            }
        });
    </script>
</body>
</html>
