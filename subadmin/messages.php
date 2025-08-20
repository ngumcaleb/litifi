<?php
// file: subadmin/messages.php
// This page allows a logged-in sub-admin to view and manage messages they have received.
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

try {
    // Fetch sub-admin details (business name, verification status) from the 'users' table
    // Using prepared statements to prevent SQL injection vulnerabilities
    $stmt_user = $conn->prepare("SELECT business_name, verified FROM users WHERE id = ?");
    $stmt_user->bind_param("s", $subadminId); // 's' for string type
    $stmt_user->execute();
    $result_user = $stmt_user->get_result();

    if ($result_user->num_rows > 0) {
        $userData = $result_user->fetch_assoc();
        $businessName = htmlspecialchars($userData['business_name'] ?? 'Business Owner'); // Default if business_name is null
        $isVerified = $userData['verified'];
    }
    $stmt_user->close(); // Close the statement

    // Fetch total applicants count for sidebar UI (assuming this is needed for the sidebar)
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
    // Log any errors that occur during the database fetch for debugging
    error_log("Error fetching subadmin profile data or counts: " . $e->getMessage());
}

// Initialize message for user feedback (e.g., success/error after an action)
$message = '';
$message_type = '';

// --- Handle Mark as Read Request (POST method) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'mark_read') {
    // Sanitize the input message ID
    $messageId = filter_input(INPUT_POST, 'message_id', FILTER_SANITIZE_SPECIAL_CHARS);

    try {
        // Prepare and execute statement to update message status to read
        // Ensure the message belongs to the current sub-admin for security
        $stmt_update = $conn->prepare("UPDATE messages SET is_read = 1 WHERE id = ? AND recipient_id = ?");
        $stmt_update->bind_param("ss", $messageId, $subadminId); // 's' for string type
        
        if ($stmt_update->execute() && $stmt_update->affected_rows > 0) {
            $message = 'Message marked as read.';
            $message_type = 'success';
        } else {
            $message = 'Failed to mark message as read or message not found/does not belong to you.';
            $message_type = 'error';
        }
        $stmt_update->close(); // Close the statement
    } catch (Exception $e) {
        // Log error and set user feedback message
        $message = 'Error marking message as read: ' . $e->getMessage();
        $message_type = 'error';
        error_log("Error marking message as read: " . $e->getMessage());
    }
}

// --- Fetch Messages for Display ---
$messages = []; // Initialize an empty array to store messages
try {
    // Fetch all messages where the current sub-admin is the recipient
    // Join with 'users' to get the sender's name and LEFT JOIN with 'posts'
    // to get the post title if the message is related to a specific post.
    $stmt_messages = $conn->prepare("
        SELECT 
            m.id, m.message, m.is_read, m.created_at, m.updated_at,
            s.name AS sender_name,
            p.title AS post_title
        FROM 
            messages m
        JOIN 
            users s ON m.sender_id = s.id
        LEFT JOIN
            posts p ON m.post_id = p.id 
        WHERE 
            m.recipient_id = ?
        ORDER BY 
            m.created_at DESC
    ");
    $stmt_messages->bind_param("s", $subadminId); // 's' for string type
    $stmt_messages->execute();
    $result_messages = $stmt_messages->get_result();

    // Fetch all rows into the messages array
    while ($msg = $result_messages->fetch_assoc()) {
        $messages[] = $msg;
    }
    $stmt_messages->close(); // Close the statement

    // Fetch the updated count of unread messages for sidebar display
    $stmt_unread_count = $conn->prepare("SELECT COUNT(id) AS unread_count FROM messages WHERE recipient_id = ? AND is_read = 0");
    $stmt_unread_count->bind_param("s", $subadminId); // 's' for string type
    $stmt_unread_count->execute();
    $unreadMessagesResult = $stmt_unread_count->get_result()->fetch_assoc();
    $unreadMessagesCount = $unreadMessagesResult['unread_count'];
    $stmt_unread_count->close(); // Close the statement

} catch (Exception $e) {
    // Log error and set user feedback message
    $message = "Failed to load messages: " . $e->getMessage();
    $message_type = 'error';
    error_log("Error loading messages: " . $e->getMessage());
}

// Close database connection at the end of the script execution
$conn->close();

// --- Helper Functions for HTML Rendering ---

/**
 * Determines the Tailwind CSS class for a message's read status badge.
 *
 * @param bool $isRead True if the message is read, false otherwise.
 * @return string The appropriate CSS class.
 */
function getMessageStatusClass($isRead) {
    return $isRead ? 'bg-gray-100 text-gray-700' : 'bg-blue-100 text-blue-800 font-semibold';
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Litify | My Messages</title>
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
            overflow-x: hidden;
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

            /* Message card responsiveness for mobile */
            .message-card {
                display: block; /* Make message cards stack */
                width: 100%;
                margin-bottom: 1rem;
                border: 1px solid #e5e7eb;
                border-radius: 0.5rem;
                background-color: #fff;
                box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            }
            .message-card .message-body {
                flex-direction: column; /* Stack elements inside message body */
                align-items: flex-start;
            }
            .message-card .actions {
                border-top: 1px solid #e5e7eb; /* Separator for actions */
                padding-top: 1rem;
                margin-top: 1rem;
                justify-content: center; /* Center action buttons */
            }
            .message-card .flex.items-center.justify-between {
                flex-direction: column; /* Stack sender info and status badge */
                align-items: flex-start;
            }
            .message-card .flex-shrink-0 { /* For the status badge */
                margin-top: 0.5rem;
                align-self: flex-end; /* Align badge to the right */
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
                <a href="messages.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                    <i class="fas fa-envelope mr-3 text-litify-primary"></i>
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
                <h1 class="text-2xl font-bold text-litify-dark">My Messages</h1>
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
                    <h3 class="text-lg font-semibold text-litify-dark">Your Inbox</h3>
                    <p class="text-sm text-gray-500 mt-1">View messages from visitors about your listings or general inquiries.</p>
                </div>

                <?php if (empty($messages)): ?>
                    <div class="p-6 text-center text-gray-500">
                        <i class="fas fa-inbox text-4xl mb-3"></i>
                        <p class="text-lg font-medium">Your inbox is empty!</p>
                        <p class="mt-2 text-md">No messages received yet. Encourage visitors to reach out on your mini-site.</p>
                    </div>
                <?php else: ?>
                    <div class="divide-y divide-gray-100">
                        <?php foreach ($messages as $msg): ?>
                            <div class="p-4 sm:p-6 hover:bg-gray-50 transition duration-150 message-card <?= $msg['is_read'] ? 'opacity-80' : 'bg-blue-50' ?>">
                                <div class="flex items-center justify-between mb-2">
                                    <div class="flex items-center">
                                        <div class="w-8 h-8 rounded-full bg-litify-primary text-white flex items-center justify-center text-sm font-semibold">
                                            <?= substr(htmlspecialchars($msg['sender_name']), 0, 1) ?>
                                        </div>
                                        <div class="ml-3">
                                            <p class="text-sm font-semibold text-gray-900"><?= htmlspecialchars($msg['sender_name']) ?></p>
                                            <?php if ($msg['post_title']): ?>
                                                <p class="text-xs text-gray-600">Regarding: <span class="font-medium"><?= htmlspecialchars($msg['post_title']) ?></span></p>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="flex-shrink-0">
                                        <span class="px-2 py-0.5 rounded-full text-xs font-medium <?= getMessageStatusClass($msg['is_read']) ?>">
                                            <?= $msg['is_read'] ? 'Read' : 'Unread' ?>
                                        </span>
                                    </div>
                                </div>
                                <div class="message-body flex flex-col sm:flex-row sm:items-center sm:justify-between text-sm text-gray-700">
                                    <p class="flex-grow pr-4 mb-2 sm:mb-0"><?= nl2br(htmlspecialchars($msg['message'])) ?></p>
                                    <div class="flex-shrink-0 text-right">
                                        <p class="text-xs text-gray-500 whitespace-nowrap">
                                            <?= date('M d, Y \a\t h:i A', strtotime($msg['created_at'])) ?>
                                        </p>
                                    </div>
                                </div>
                                <div class="actions flex justify-end mt-4 space-x-2">
                                    <?php if (!$msg['is_read']): ?>
                                        <form method="POST" action="messages.php" class="inline-block">
                                            <input type="hidden" name="action" value="mark_read">
                                            <input type="hidden" name="message_id" value="<?= htmlspecialchars($msg['id']) ?>">
                                            <button type="submit" class="px-3 py-1 text-sm font-medium rounded-md text-litify-primary hover:bg-litify-primary hover:text-white transition duration-200">
                                                <i class="fas fa-check-double mr-1"></i> Mark as Read
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <!-- A more complete reply function would involve a reply modal or linking to a chat system -->
                                    <a href="mailto:<?= htmlspecialchars($msg['sender_name']) ?>?subject=RE: Your message about <?= htmlspecialchars($msg['post_title'] ?: 'your inquiry') ?>" class="px-3 py-1 text-sm font-medium rounded-md text-gray-600 hover:bg-gray-200 transition duration-200" title="Reply via Email">
                                        <i class="fas fa-reply mr-1"></i> Reply (Email)
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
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
        // JavaScript for mobile sidebar toggle functionality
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
