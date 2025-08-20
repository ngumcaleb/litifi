<?php
// file: subadmin/applicants.php
// This page allows a logged-in sub-admin to view and manage job applications for their posts.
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
$totalApplicants = 0; // Will be updated after fetching applications

try {
    // Fetch sub-admin details (business name, verification status) for sidebar UI
    $stmt_user = $conn->prepare("SELECT business_name, verified FROM users WHERE id = ?");
    $stmt_user->bind_param("s", $subadminId);
    $stmt_user->execute();
    $result_user = $stmt_user->get_result();

    if ($result_user->num_rows > 0) {
        $userData = $result_user->fetch_assoc();
        $businessName = htmlspecialchars($userData['business_name'] ?? 'Business Owner');
        $isVerified = $userData['verified'];
    }
    $stmt_user->close();

    // Fetch unread messages count for sidebar UI
    $stmt_unread_count = $conn->prepare("SELECT COUNT(id) AS unread_count FROM messages WHERE recipient_id = ? AND is_read = 0");
    $stmt_unread_count->bind_param("s", $subadminId);
    $stmt_unread_count->execute();
    $unreadMessagesResult = $stmt_unread_count->get_result()->fetch_assoc();
    $unreadMessagesCount = $unreadMessagesResult['unread_count'];
    $stmt_unread_count->close();

} catch (Exception $e) {
    error_log("Error fetching subadmin profile data or unread messages: " . $e->getMessage());
}

// Initialize message for user feedback (e.g., success/error after an action)
$message = '';
$message_type = '';

// --- Handle Application Status Update Request (POST method) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_status') {
    $applicationId = filter_input(INPUT_POST, 'application_id', FILTER_SANITIZE_SPECIAL_CHARS);
    $newStatus = filter_input(INPUT_POST, 'new_status', FILTER_SANITIZE_SPECIAL_CHARS);

    // Validate status to ensure it's one of the allowed ENUM values
    $allowedStatuses = ['submitted', 'reviewed', 'accepted', 'rejected'];
    if (!in_array($newStatus, $allowedStatuses)) {
        $message = 'Invalid status provided.';
        $message_type = 'error';
    } else {
        try {
            // Update application status, ensuring it belongs to one of the sub-admin's posts
            $stmt_update = $conn->prepare("
                UPDATE applications a
                JOIN posts p ON a.post_id = p.id
                SET a.status = ?
                WHERE a.id = ? AND p.user_id = ?
            ");
            $stmt_update->bind_param("sss", $newStatus, $applicationId, $subadminId);
            
            if ($stmt_update->execute() && $stmt_update->affected_rows > 0) {
                $message = 'Application status updated successfully to ' . htmlspecialchars($newStatus) . '.';
                $message_type = 'success';
            } else {
                $message = 'Failed to update application status or application not found/does not belong to your posts.';
                $message_type = 'error';
            }
            $stmt_update->close();
        } catch (Exception $e) {
            $message = 'Error updating application status: ' . $e->getMessage();
            $message_type = 'error';
            error_log("Error updating application status: " . $e->getMessage());
        }
    }
}

// --- Fetch Applications for Display ---
$applications = []; // Initialize an empty array
try {
    // Fetch all applications for posts belonging to the logged-in sub-admin
    // Join with 'users' to get applicant's name and 'posts' to get post title
    $stmt_applications = $conn->prepare("
        SELECT 
            a.id AS application_id, a.cv_file, a.status AS application_status, a.created_at AS application_date,
            u.name AS applicant_name, u.email AS applicant_email, u.phone AS applicant_phone,
            p.title AS post_title, p.category_id, c.name AS category_name
        FROM 
            applications a
        JOIN 
            users u ON a.user_id = u.id
        JOIN 
            posts p ON a.post_id = p.id
        JOIN
            categories c ON p.category_id = c.id
        WHERE 
            p.user_id = ?
        ORDER BY 
            a.created_at DESC
    ");
    $stmt_applications->bind_param("s", $subadminId);
    $stmt_applications->execute();
    $result_applications = $stmt_applications->get_result();

    while ($app = $result_applications->fetch_assoc()) {
        $applications[] = $app;
    }
    $stmt_applications->close();

    // Update total applicants count
    $totalApplicants = count($applications);

} catch (Exception $e) {
    $message = "Failed to load applications: " . $e->getMessage();
    $message_type = 'error';
    error_log("Error loading applications: " . $e->getMessage());
}

// Close database connection at the end of the script execution
$conn->close();

// --- Helper Functions for HTML Rendering ---

/**
 * Determines the Tailwind CSS class for an application's status badge.
 *
 * @param string $status The application status (e.g., 'submitted', 'reviewed', 'accepted', 'rejected').
 * @return string The appropriate CSS class.
 */
function getApplicationStatusClass($status) {
    switch ($status) {
        case 'submitted': return 'bg-blue-100 text-blue-800';
        case 'reviewed':  return 'bg-yellow-100 text-yellow-800';
        case 'accepted':  return 'bg-green-100 text-green-800';
        case 'rejected':  return 'bg-red-100 text-red-800';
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
    <title>Litify | Job Applicants</title>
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
            .applicants-table thead {
                display: none; /* Hide table headers on mobile */
            }
            .applicants-table tbody, .applicants-table tr, .applicants-table td {
                display: block; /* Make rows and cells behave like block elements */
                width: 100%; /* Ensure they take full width */
            }
            .applicants-table tr {
                margin-bottom: 1rem;
                border: 1px solid #e5e7eb; /* Add a border to separate rows */
                border-radius: 0.5rem;
                overflow: hidden; /* Ensure rounded corners clip content */
                background-color: #fff;
                box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            }
            .applicants-table td {
                text-align: right; /* Align content to the right */
                padding: 0.75rem 1rem; /* Adjust padding */
                position: relative; /* For pseudo-elements */
                padding-left: 50%; /* Make space for pseudo-element label */
                font-size: 0.875rem; /* Smaller font size for mobile table cells */
                white-space: normal; /* Allow text to wrap */
            }
            .applicants-table td::before {
                content: attr(data-label); /* Use data-label for content */
                position: absolute;
                left: 1rem;
                width: calc(50% - 1.5rem); /* Adjust width for label */
                text-align: left;
                font-weight: 500;
                color: #4b5563; /* Gray-700 */
            }
            .applicants-table td:first-child { /* Applicant name/email cell */
                text-align: left; /* Keep text left-aligned for first cell */
                padding-left: 1rem; /* Adjust padding */
            }
            .applicants-table td:first-child .flex {
                flex-direction: column; /* Stack name and email */
                align-items: flex-start;
            }
            .applicants-table td:first-child .flex-shrink-0 {
                margin-right: 0;
                margin-bottom: 0.5rem; /* Add space between avatar and text */
            }
            .applicants-table td:first-child::before {
                content: none; /* No label for first column on mobile */
            }
            .applicants-table td:last-child { /* Actions cell */
                text-align: center;
                border-top: 1px solid #e5e7eb;
                padding-top: 1rem;
                padding-bottom: 1rem;
                padding-left: 1rem; /* Reset padding for center alignment */
            }
            .applicants-table td:last-child::before {
                content: none; /* No label for actions */
            }
            .applicants-table .flex-col.sm\\:flex-row {
                flex-direction: column; /* Ensure action buttons stack on mobile */
                align-items: center;
            }
            .applicants-table .w-full.sm\\:w-auto {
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
                <a href="applicants.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                    <i class="fas fa-users mr-3 text-litify-primary"></i>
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
                <h1 class="text-2xl font-bold text-litify-dark">Job Applicants</h1>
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

            <div class="bg-white rounded-xl shadow-sm overflow-hidden">
                <div class="px-6 py-5 border-b border-gray-100">
                    <h3 class="text-lg font-semibold text-litify-dark">Manage Job Applicants</h3>
                    <p class="text-sm text-gray-500 mt-1">Review and manage applications for your job listings.</p>
                </div>

                <?php if (empty($applications)): ?>
                    <div class="p-6 text-center text-gray-500">
                        <i class="fas fa-user-plus text-4xl mb-3"></i>
                        <p class="text-lg font-medium">No applicants yet!</p>
                        <p class="mt-2 text-md">Applications will appear here as visitors apply to your job posts.</p>
                    </div>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 applicants-table">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                        Applicant
                                    </th>
                                    <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                        Applied For
                                    </th>
                                    <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                        Date
                                    </th>
                                    <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                        Status
                                    </th>
                                    <th scope="col" class="relative px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                <?php foreach ($applications as $app): ?>
                                    <tr class="hover:bg-gray-50 transition duration-150">
                                        <td class="px-6 py-4 whitespace-nowrap" data-label="Applicant">
                                            <div class="flex items-center">
                                                <div class="flex-shrink-0 h-10 w-10">
                                                    <img class="h-10 w-10 rounded-full object-cover" 
                                                         src="https://placehold.co/256x256/4f46e5/ffffff?text=<?= substr(htmlspecialchars($app['applicant_name']), 0, 1) ?>" 
                                                         alt="Applicant profile">
                                                </div>
                                                <div class="ml-4">
                                                    <div class="text-sm font-medium text-gray-900"><?= htmlspecialchars($app['applicant_name']) ?></div>
                                                    <div class="text-xs text-gray-500"><?= htmlspecialchars($app['applicant_email']) ?></div>
                                                    <?php if (!empty($app['applicant_phone'])): ?>
                                                        <div class="text-xs text-gray-500"><?= htmlspecialchars($app['applicant_phone']) ?></div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-normal" data-label="Applied For">
                                            <div class="text-sm font-medium text-gray-900"><?= htmlspecialchars($app['post_title']) ?></div>
                                            <div class="text-xs text-gray-500">Category: <?= htmlspecialchars($app['category_name']) ?></div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500" data-label="Date">
                                            <?= formatDateTime($app['application_date']) ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap" data-label="Status">
                                            <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full <?= getApplicationStatusClass($app['application_status']) ?>">
                                                <?= ucfirst(htmlspecialchars($app['application_status'])) ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium" data-label="Actions">
                                            <div class="flex flex-col sm:flex-row justify-end items-center space-y-2 sm:space-y-0 sm:space-x-2">
                                                <?php if ($app['cv_file']): ?>
                                                    <a href="../<?= htmlspecialchars($app['cv_file']) ?>" target="_blank" class="text-blue-600 hover:text-blue-800 px-3 py-1 rounded-md border border-blue-600 sm:border-transparent w-full sm:w-auto text-center" title="View CV">
                                                        <i class="fas fa-file-alt"></i> <span class="sm:hidden">View CV</span>
                                                    </a>
                                                <?php endif; ?>
                                                <button onclick="openStatusModal('<?= htmlspecialchars($app['application_id']) ?>', '<?= htmlspecialchars($app['application_status']) ?>')" class="text-litify-primary hover:text-litify-secondary px-3 py-1 rounded-md border border-litify-primary sm:border-transparent w-full sm:w-auto text-center" title="Change Status">
                                                    <i class="fas fa-sync-alt"></i> <span class="sm:hidden">Change Status</span>
                                                </button>
                                                <a href="mailto:<?= htmlspecialchars($app['applicant_email']) ?>?subject=Regarding your application for <?= htmlspecialchars($app['post_title']) ?>" class="text-gray-600 hover:text-gray-900 px-3 py-1 rounded-md border border-gray-600 sm:border-transparent w-full sm:w-auto text-center" title="Contact Applicant">
                                                    <i class="fas fa-envelope"></i> <span class="sm:hidden">Contact</span>
                                                </a>
                                            </div>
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

    <!-- Status Update Modal -->
    <div id="statusModal" class="modal">
        <div class="modal-content">
            <span class="modal-close">&times;</span>
            <h2 class="text-xl font-bold text-litify-dark mb-4">Update Application Status</h2>
            <form id="status-update-form" action="applicants.php" method="POST">
                <input type="hidden" name="action" value="update_status">
                <input type="hidden" id="modal_application_id" name="application_id">
                <div class="mb-4">
                    <label for="new_status" class="block text-sm font-medium text-gray-700">Select New Status</label>
                    <select id="new_status" name="new_status" class="mt-1 block w-full pl-3 pr-10 py-2 text-base border-gray-300 focus:outline-none focus:ring-litify-primary focus:border-litify-primary sm:text-sm rounded-md">
                        <option value="submitted">Submitted</option>
                        <option value="reviewed">Reviewed</option>
                        <option value="accepted">Accepted</option>
                        <option value="rejected">Rejected</option>
                    </select>
                </div>
                <div class="flex flex-col sm:flex-row justify-end space-y-3 sm:space-y-0 sm:space-x-3 mt-6">
                    <button type="button" class="w-full sm:w-auto px-4 py-2 bg-gray-200 text-gray-700 rounded-md hover:bg-gray-300 modal-close-btn">Cancel</button>
                    <button type="submit" class="w-full sm:w-auto px-4 py-2 bg-litify-primary text-white rounded-md hover:bg-litify-secondary">Update Status</button>
                </div>
            </form>
        </div>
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

        // --- Modal Functionality (for Status Update Modal) ---
        const statusModal = document.getElementById('statusModal');
        const modalApplicationId = document.getElementById('modal_application_id');
        const newStatusSelect = document.getElementById('new_status');
        
        // Generic function to open a modal
        function openModal(modalElement) {
            modalElement.style.display = 'flex'; // Use flex to center content
        }
        
        // Generic function to close a modal
        function closeModal(modalElement) {
            modalElement.style.display = 'none';
        }
        
        // Close modals when clicking on the close button (x)
        document.querySelectorAll('.modal-close').forEach(button => {
            button.addEventListener('click', (e) => {
                closeModal(e.target.closest('.modal'));
            });
        });

        // Close modals when clicking on the "Cancel" buttons
        document.querySelectorAll('.modal-close-btn').forEach(button => {
            button.addEventListener('click', (e) => {
                closeModal(e.target.closest('.modal'));
            });
        });
        
        // Close modals when clicking outside the modal content
        window.addEventListener('click', (event) => {
            if (event.target === statusModal) {
                closeModal(statusModal);
            }
        });

        // Function to open the status update modal and populate it
        function openStatusModal(applicationId, currentStatus) {
            modalApplicationId.value = applicationId;
            newStatusSelect.value = currentStatus; // Set the current status in the dropdown
            openModal(statusModal);
        }
    </script>
</body>
</html>
