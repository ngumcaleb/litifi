<?php
// file: superadmin/dashboard.php
// This is the main dashboard for Superadmin users, dynamically displaying platform statistics,
// user management oversight, recent activities, and system metrics.

// Start a session to access user login data
session_start();

// Include your database connection
require_once '../includes/db.php'; // Adjust path if your db.php is in a different location

// --- Authentication and Authorization Check ---
// Redirect if user is not logged in or not a superadmin
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'superadmin') {
    header('Location: ../auth/login.php'); // Redirect to login page
    exit;
}

// Get the logged-in superadmin's ID and name from the session
$superadminId = $_SESSION['user_id'];
$superadminName = $_SESSION['user_name'];

// --- Initialize variables with default values to prevent undefined variable errors ---
$totalUsers = 0;
$pendingApprovals = 0;
$totalPosts = 0;
$totalRevenue = 0;
$unreadMessages = 0; // For Superadmin's messages
$totalNormalUsers = 0;
$totalSubAdmins = 0;
$activeTodayUsers = 0; // Placeholder, would need detailed logging
$newUsersThisWeek = 0; // Placeholder, would need detailed logging

$pendingApprovalList = []; // List of sub-admins awaiting approval
$recentActivities = [];    // List of recent platform activities
$recentTransactions = [];  // List of recent payment transactions

// Placeholder for Chart.js data (would come from more complex queries)
$chartLabels = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
$newUsersData = [12, 19, 8, 15, 24, 18, 22]; // Placeholder data for New Users
$newPostsData = [8, 12, 6, 10, 15, 12, 17]; // Placeholder data for New Posts

try {
    // 1. Fetch Overall Statistics
    // Total Users (all roles)
    $stmt = $pdo->query("SELECT COUNT(id) AS total_users FROM users");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $totalUsers = $result['total_users'];

    // Pending Sub-Admin Approvals
    $stmt = $pdo->query("SELECT COUNT(id) AS pending_approvals FROM users WHERE role = 'subadmin' AND verified = 0");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $pendingApprovals = $result['pending_approvals'];

    // Total Posts (all posts)
    $stmt = $pdo->query("SELECT COUNT(id) AS total_posts FROM posts");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $totalPosts = $result['total_posts'];

    // Total Revenue (from approved payments)
    $stmt = $pdo->query("SELECT COALESCE(SUM(amount), 0) AS total_revenue FROM payments WHERE status = 'approved'");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $totalRevenue = $result['total_revenue'];

    // 2. Fetch User Management Breakdown
    $stmt = $pdo->query("SELECT COUNT(id) AS count, role FROM users GROUP BY role");
    $userRoleCounts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR); // Gets ['role' => count]
    $totalNormalUsers = $userRoleCounts['user'] ?? 0;
    $totalSubAdmins = $userRoleCounts['subadmin'] ?? 0;

    // New Users This Week (simple example: last 7 days)
    $stmt = $pdo->query("SELECT COUNT(id) AS new_users_week FROM users WHERE created_at >= CURDATE() - INTERVAL 7 DAY");
    $newUsersThisWeek = $stmt->fetchColumn();


    // 3. Fetch Pending Approvals List (e.g., top 3)
    $stmt = $pdo->prepare("SELECT id, name, business_name, email FROM users WHERE role = 'subadmin' AND verified = 0 ORDER BY created_at ASC LIMIT 3");
    $stmt->execute();
    $pendingApprovalList = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 4. Fetch Recent Activity
    $allActivities = [];

    // New User Registrations (recent)
    $stmt = $pdo->query("SELECT name AS user_name, created_at, 'user_registered' AS activity_type FROM users WHERE created_at >= CURDATE() - INTERVAL 7 DAY ORDER BY created_at DESC LIMIT 5");
    $allActivities = array_merge($allActivities, $stmt->fetchAll(PDO::FETCH_ASSOC));

    // New Posts Created (recent)
    $stmt = $pdo->query("SELECT title AS post_title, created_at, 'post_created' AS activity_type FROM posts WHERE created_at >= CURDATE() - INTERVAL 7 DAY ORDER BY created_at DESC LIMIT 5");
    $allActivities = array_merge($allActivities, $stmt->fetchAll(PDO::FETCH_ASSOC));

    // Approved Payments (recent)
    $stmt = $pdo->query("SELECT p.amount, p.purpose, u.business_name, p.created_at, 'payment_approved' AS activity_type FROM payments p JOIN users u ON p.user_id = u.id WHERE p.status = 'approved' AND p.created_at >= CURDATE() - INTERVAL 7 DAY ORDER BY p.created_at DESC LIMIT 5");
    $allActivities = array_merge($allActivities, $stmt->fetchAll(PDO::FETCH_ASSOC));

    // Sort all activities by timestamp
    usort($allActivities, function ($a, $b) {
        return strtotime($b['created_at']) - strtotime($a['created_at']);
    });
    $recentActivities = array_slice($allActivities, 0, 5); // Limit to top 5

    // 5. Fetch Recent Transactions (e.g., top 3 approved/pending)
    $stmt = $pdo->query("SELECT p.id, u.business_name, p.purpose, p.amount, p.status, p.created_at 
                         FROM payments p 
                         JOIN users u ON p.user_id = u.id 
                         ORDER BY p.created_at DESC LIMIT 3");
    $recentTransactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 6. Fetch Unread Messages for Superadmin (if messaging system allows superadmin to receive)
    // Assuming superadmin can also be a recipient in messages table
    $stmt = $pdo->prepare("SELECT COUNT(id) AS unread_messages FROM messages WHERE recipient_id = ? AND is_read = 0");
    $stmt->execute([$superadminId]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $unreadMessages = $result['unread_messages'];
} catch (PDOException $e) {
    // Log the database error
    error_log("Superadmin Dashboard DB error: " . $e->getMessage());
    // Display a user-friendly error message
    echo "<div class='text-center p-4 bg-red-100 text-red-700'>A database error occurred. Please try again later.</div>";
    exit;
}

// Helper function to determine badge/status color based on a status string
function getStatusColorClass($status)
{
    switch ($status) {
        case 'active':
            return 'bg-green-100 text-green-700';
        case 'available':
            return 'bg-green-100 text-green-800';
        case 'pending':
            return 'bg-yellow-100 text-yellow-700';
        case 'inactive':
            return 'bg-red-100 text-red-700';
        case 'approved':
            return 'bg-litify-accent text-litify-accent';
        case 'rejected':
            return 'bg-red-100 text-red-800';
        case 'submitted':
            return 'bg-blue-100 text-blue-800';
        default:
            return 'bg-gray-100 text-gray-700';
    }
}

// Helper function to get icon for activity type
function getActivityIconClass($type)
{
    switch ($type) {
        case 'user_registered':
            return 'fas fa-user-plus';
        case 'post_created':
            return 'fas fa-file-alt';
        case 'payment_approved':
            return 'fas fa-check-circle';
        case 'user_suspended':
            return 'fas fa-ban'; // Example
        default:
            return 'fas fa-info-circle';
    }
}

// Helper function to get color for activity icon
function getActivityIconColorClass($type)
{
    switch ($type) {
        case 'user_registered':
            return 'bg-blue-100 text-blue-600';
        case 'post_created':
            return 'bg-purple-100 text-purple-600';
        case 'payment_approved':
            return 'bg-green-100 text-green-600';
        case 'user_suspended':
            return 'bg-red-100 text-red-600';
        default:
            return 'bg-gray-100 text-gray-600';
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Litify | Superadmin Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script>
        // Tailwind CSS configuration with custom Litify colors and shadows
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        litify: {
                            primary: '#4f46e5',
                            /* Indigo 600 */
                            secondary: '#7c3aed',
                            /* Purple 600 */
                            accent: '#10b981',
                            /* Emerald 500 */
                            dark: '#1e293b',
                            /* Slate 800 */
                            light: '#f8fafc' /* Slate 50 */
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

        body {
            font-family: 'Inter', sans-serif;
            background-color: #f8fafc;
            /* Tailwind's bg-litify-light */
            display: flex;
            /* Use flexbox for main layout */
            min-height: 100vh;
            /* Ensure body takes full viewport height */
        }

        /* Custom transitions and animations for various UI elements */
        .sidebar {
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        .sidebar-item {
            transition: all 0.2s ease;
        }

        .sidebar-item:hover {
            transform: translateX(4px);
            /* Slight horizontal shift on hover for nav items */
        }

        .card-hover:hover {
            transform: translateY(-5px);
            /* Card lifts on hover */
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
        }

        .floating-btn {
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        .floating-btn:hover {
            transform: scale(1.1) rotate(5deg);
            /* Fun rotational effect for the Floating Action Button */
        }

        .badge-pulse {
            animation: pulse 2s infinite;
            /* Pulsing animation for notification badges */
        }

        @keyframes pulse {
            0% {
                box-shadow: 0 0 0 0 rgba(79, 70, 229, 0.7);
                /* litify-primary with opacity */
            }

            70% {
                box-shadow: 0 0 0 10px rgba(79, 70, 229, 0);
            }

            100% {
                box-shadow: 0 0 0 0 rgba(79, 70, 229, 0);
            }
        }

        /* Mobile specific styles for sidebar and overlay */
        @media (max-width: 768px) {
            body {
                flex-direction: column;
                /* Stack sidebar and content vertically on mobile */
            }

            .sidebar {
                transform: translateX(-100%);
                /* Hidden by default on mobile screens */
                z-index: 50;
                /* Ensures sidebar is above other content when open */
                position: fixed;
                /* Keep it fixed off-screen */
                height: 100vh;
            }

            .sidebar-open {
                transform: translateX(0);
                /* Sidebar becomes visible when 'sidebar-open' class is added */
            }

            .overlay {
                display: none;
                /* Hidden by default */
                position: fixed;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background-color: rgba(0, 0, 0, 0.5);
                /* Semi-transparent black overlay */
                z-index: 40;
                /* Behind sidebar but above main content */
            }

            .overlay-open {
                display: block;
                /* Overlay becomes visible when 'overlay-open' class is added */
            }

            .main-content-wrapper {
                /* Adjust wrapper for mobile to prevent overflow */
                margin-left: 0;
                width: 100%;
            }

            .main-scrollable-content {
                padding-top: 1rem;
                /* Adjust padding for mobile header */
            }
        }

        /* Desktop specific overrides for fixed sidebar and header */
        @media (min-width: 768px) {
            .sidebar {
                position: fixed;
                /* Make sidebar fixed on desktop */
                height: 100vh;
                /* Make sidebar take full viewport height */
                overflow-y: auto;
                /* Allow sidebar content to scroll independently if it overflows */
            }

            .main-content-wrapper {
                margin-left: 16rem;
                /* Equivalent to w-64 for the sidebar */
                flex-grow: 1;
                /* Allow it to take remaining width */
                display: flex;
                flex-direction: column;
                min-height: 100vh;
                /* Ensure it also takes full height */
            }

            .desktop-header {
                position: fixed;
                /* Make header fixed on desktop */
                top: 0;
                left: 16rem;
                /* Starts after the sidebar */
                width: calc(100% - 16rem);
                /* Takes remaining width */
                z-index: 30;
                /* Ensure header is above main content */
                padding-top: 1rem;
                /* Keep header consistent */
                padding-bottom: 1rem;
            }

            /* FIX: Adjusted padding-top to ensure content is pushed down below the fixed header */
            .main-scrollable-content {
                flex-grow: 1;
                /* Allow content to fill remaining space */
                overflow-y: auto;
                /* Make only the main content area scrollable */
                padding-top: 7rem;
                /* Increased to accommodate fixed header and provide clear space */
            }
        }

        .chart-container {
            position: relative;
            height: 250px;
            width: 100%;
        }

        .progress-bar {
            transition: width 0.5s ease-in-out;
        }
    </style>
</head>

<body class="bg-litify-light">
    <!-- Mobile overlay (hidden by default) -->
    <div id="overlay" class="overlay"></div>

    <!-- Sidebar -->
    <div id="sidebar" class="sidebar fixed inset-y-0 left-0 w-64 bg-white shadow-lg z-50 flex-shrink-0 flex flex-col">
        <div class="flex items-center justify-between p-6 border-b border-gray-100">
            <div class="flex items-center space-x-2">
                <div class="w-8 h-8 rounded-lg bg-litify-primary flex items-center justify-center">
                    <i class="fas fa-crown text-white text-lg"></i>
                </div>
                <span class="text-xl font-bold text-litify-dark">Litify Admin</span>
            </div>
            <button id="sidebar-close" class="md:hidden text-gray-400 hover:text-gray-500">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <!-- User Profile -->
        <div class="p-6 border-b border-gray-100">
            <div class="flex items-center space-x-4">
                <div class="relative">
                    <img class="w-12 h-12 rounded-full object-cover"
                        src="https://placehold.co/256x256/4f46e5/ffffff?text=<?= substr(htmlspecialchars($superadminName), 0, 1) ?>"
                        alt="Admin profile">
                    <span class="absolute bottom-0 right-0 w-3 h-3 bg-litify-accent rounded-full border-2 border-white"></span>
                </div>
                <div>
                    <h3 class="text-sm font-semibold text-litify-dark"><?= htmlspecialchars($superadminName) ?></h3>
                    <p class="text-xs text-gray-500">Super Administrator</p>
                </div>
            </div>
        </div>

        <!-- Navigation -->
        <nav class="p-4 flex-grow overflow-y-auto">
            <div class="space-y-1">
                <a href="dashboard.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                    <i class="fas fa-chart-pie mr-3 text-litify-primary"></i>
                    <span>Dashboard</span>
                </a>
                <a href="verify_users.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-users-cog mr-3"></i>
                    <span>User Management</span>
                    <?php if ($pendingApprovals > 0): ?>
                        <span class="ml-auto inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800 badge-pulse"><?= $pendingApprovals ?></span>
                    <?php endif; ?>
                </a>
                <a href="categories.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-layer-group mr-3"></i>
                    <span>Categories</span>
                </a>
                <a href="posts_analytics.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-file-alt mr-3"></i>
                    <span>Posts Analytics</span>
                </a>
                <a href="payments.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-money-check-alt mr-3"></i>
                    <span>Payments</span>
                </a>
                <a href="messages.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-envelope mr-3"></i>
                    <span>Messages</span>
                    <?php if ($unreadMessages > 0): ?>
                        <span class="ml-auto inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800 badge-pulse"><?= $unreadMessages ?></span>
                    <?php endif; ?>
                </a>
                <a href="settings.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-cog mr-3"></i>
                    <span>Settings</span>
                </a>
                <a href="reports.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-chart-bar mr-3"></i>
                    <span>Reports</span>
                </a>
            </div>
        </nav>

        <!-- System Status -->
        <div class="p-4 mt-auto">
            <div class="bg-litify-primary bg-opacity-5 rounded-lg p-4 border border-litify-primary border-opacity-20">
                <div class="flex items-center">
                    <div class="flex-shrink-0">
                        <i class="fas fa-server text-litify-primary"></i>
                    </div>
                    <div class="ml-3">
                        <h4 class="text-sm font-medium text-litify-dark">System Status</h4>
                        <div class="flex items-center mt-1">
                            <div class="h-2 w-full bg-gray-200 rounded-full overflow-hidden">
                                <!-- Dynamic width based on actual system health (placeholder here) -->
                                <div class="h-full bg-litify-accent rounded-full progress-bar" style="width: 75%"></div>
                            </div>
                            <span class="ml-2 text-xs text-gray-500">75%</span> <!-- Placeholder -->
                        </div>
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

    <!-- Main Content Wrapper: This div holds the header and the main scrollable content -->
    <div class="main-content-wrapper">
        <!-- Mobile Header -->
        <div class="md:hidden bg-white shadow-sm sticky top-0 z-40">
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
                        <?php if ($unreadMessages > 0): ?>
                            <span class="absolute top-0 right-0 w-2 h-2 bg-blue-500 rounded-full badge-pulse"></span>
                        <?php endif; ?>
                    </button>
                    <div class="relative">
                        <img class="w-8 h-8 rounded-full"
                            src="https://placehold.co/256x256/4f46e5/ffffff?text=<?= substr(htmlspecialchars($superadminName), 0, 1) ?>"
                            alt="Admin profile">
                    </div>
                </div>
            </div>
        </div>

        <!-- Desktop Header -->
        <header class="desktop-header hidden md:block bg-white shadow-sm">
            <div class="max-w-7xl mx-auto px-6 py-4 flex items-center justify-between">
                <h1 class="text-2xl font-bold text-litify-dark">Superadmin Dashboard</h1>
                <div class="flex items-center space-x-6">
                    <button class="relative text-gray-500 hover:text-gray-600">
                        <i class="fas fa-bell text-xl"></i>
                        <span class="absolute top-0 right-0 w-2 h-2 bg-red-500 rounded-full badge-pulse"></span>
                    </button>
                    <button class="relative text-gray-500 hover:text-gray-600">
                        <i class="fas fa-envelope text-xl"></i>
                        <?php if ($unreadMessages > 0): ?>
                            <span class="absolute top-0 right-0 w-2 h-2 bg-blue-500 rounded-full badge-pulse"></span>
                        <?php endif; ?>
                    </button>
                    <div class="flex items-center space-x-2">
                        <img class="w-8 h-8 rounded-full"
                            src="https://placehold.co/256x256/4f46e5/ffffff?text=<?= substr(htmlspecialchars($superadminName), 0, 1) ?>"
                            alt="Admin profile">
                        <span class="text-sm font-medium text-litify-dark"><?= htmlspecialchars($superadminName) ?></span>
                        <a href="../auth/logout.php" class="text-sm text-gray-500 hover:text-red-600"><i class="fas fa-sign-out-alt ml-1"></i></a>
                    </div>
                </div>
            </div>
        </header>
       <!-- Main Content Area -->
       <main class="main-scrollable-content max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-0 mt-20 md:mt-15">
             <!-- Welcome Banner -->
             <div class="bg-gradient-to-r from-litify-primary to-litify-secondary rounded-xl shadow-md overflow-hidden mb-8 mt-4">
                <div class="p-6 md:p-8">
                    <div class="flex flex-col md:flex-row md:items-center md:justify-between">
                        <div class="mb-4 md:mb-0">
                            <h2 class="text-2xl font-bold text-white">Platform Overview</h2>
                            <p class="mt-1 text-litify-light text-opacity-90">Manage users, content, and platform performance</p>
                        </div>
                        <a href="reports.php" class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-litify-primary bg-white hover:bg-gray-50">
                            <i class="fas fa-download mr-2"></i> Generate Report
                        </a>
                    </div>
                </div>
            </div>



            <!-- Stats Grid -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6 mb-8">
                <!-- Total Users -->
                <div class="card-hover bg-white rounded-xl shadow-sm overflow-hidden transition duration-300">
                    <div class="p-6">
                        <div class="flex items-center">
                            <div class="p-3 rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                                <i class="fas fa-users text-xl"></i>
                            </div>
                            <div class="ml-5">
                                <p class="text-sm font-medium text-gray-500 truncate">Total Users</p>
                                <h3 class="text-2xl font-semibold text-litify-dark mt-1"><?= number_format($totalUsers) ?></h3>
                            </div>
                        </div>
                        <div class="mt-4 flex items-baseline">
                            <p class="text-xs text-green-600 font-medium">
                                <!-- Placeholder for actual percentage change -->
                                <i class="fas fa-arrow-up mr-1"></i> 12.5%
                            </p>
                            <p class="ml-2 text-xs text-gray-500">vs last month</p>
                        </div>
                    </div>
                </div>

                <!-- Pending Approvals -->
                <div class="card-hover bg-white rounded-xl shadow-sm overflow-hidden transition duration-300">
                    <div class="p-6">
                        <div class="flex items-center">
                            <div class="p-3 rounded-lg bg-yellow-100 text-yellow-600">
                                <i class="fas fa-user-clock text-xl"></i>
                            </div>
                            <div class="ml-5">
                                <p class="text-sm font-medium text-gray-500 truncate">Pending Approvals</p>
                                <h3 class="text-2xl font-semibold text-litify-dark mt-1"><?= number_format($pendingApprovals) ?></h3>
                            </div>
                        </div>
                        <div class="mt-4">
                            <a href="verify_users.php?filter=pending" class="text-xs font-medium text-litify-primary hover:text-litify-secondary">
                                Review requests <i class="fas fa-chevron-right ml-1"></i>
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Total Posts -->
                <div class="card-hover bg-white rounded-xl shadow-sm overflow-hidden transition duration-300">
                    <div class="p-6">
                        <div class="flex items-center">
                            <div class="p-3 rounded-lg bg-purple-100 text-purple-600">
                                <i class="fas fa-file-alt text-xl"></i>
                            </div>
                            <div class="ml-5">
                                <p class="text-sm font-medium text-gray-500 truncate">Total Posts</p>
                                <h3 class="text-2xl font-semibold text-litify-dark mt-1"><?= number_format($totalPosts) ?></h3>
                            </div>
                        </div>
                        <div class="mt-4 flex items-baseline">
                            <p class="text-xs text-green-600 font-medium">
                                <!-- Placeholder for actual percentage change -->
                                <i class="fas fa-arrow-up mr-1"></i> 8.3%
                            </p>
                            <p class="ml-2 text-xs text-gray-500">vs last month</p>
                        </div>
                    </div>
                </div>

                <!-- Revenue -->
                <div class="card-hover bg-white rounded-xl shadow-sm overflow-hidden transition duration-300">
                    <div class="p-6">
                        <div class="flex items-center">
                            <div class="p-3 rounded-lg bg-green-100 text-green-600">
                                <i class="fas fa-dollar-sign text-xl"></i>
                            </div>
                            <div class="ml-5">
                                <p class="text-sm font-medium text-gray-500 truncate">Revenue</p>
                                <h3 class="text-2xl font-semibold text-litify-dark mt-1">$<?= number_format($totalRevenue, 2) ?></h3>
                            </div>
                        </div>
                        <div class="mt-4 flex items-baseline">
                            <p class="text-xs text-green-600 font-medium">
                                <!-- Placeholder for actual percentage change -->
                                <i class="fas fa-arrow-up mr-1"></i> 15.7%
                            </p>
                            <p class="ml-2 text-xs text-gray-500">vs last month</p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8">
                <!-- Platform Analytics Chart -->
                <div class="lg:col-span-2 bg-white rounded-xl shadow-sm overflow-hidden">
                    <div class="px-6 py-5 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-litify-dark">Platform Analytics</h3>
                        <div class="flex items-center space-x-2">
                            <button class="text-xs px-2 py-1 rounded-md bg-litify-primary bg-opacity-10 text-litify-primary">Weekly</button>
                            <button class="text-xs px-2 py-1 rounded-md text-gray-500 hover:bg-gray-100">Monthly</button>
                            <button class="text-xs px-2 py-1 rounded-md text-gray-500 hover:bg-gray-100">Yearly</button>
                        </div>
                    </div>
                    <div class="p-6">
                        <div class="chart-container">
                            <canvas id="analyticsChart"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Pending Approvals List -->
                <div class="bg-white rounded-xl shadow-sm overflow-hidden">
                    <div class="px-6 py-5 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-litify-dark">Pending Approvals</h3>
                        <a href="verify_users.php?filter=pending" class="text-sm font-medium text-litify-primary hover:text-litify-secondary">View all</a>
                    </div>
                    <div class="divide-y divide-gray-100">
                        <?php if (!empty($pendingApprovalList)): ?>
                            <?php foreach ($pendingApprovalList as $user): ?>
                                <div class="p-6 hover:bg-gray-50 transition duration-150">
                                    <div class="flex items-start">
                                        <img class="h-10 w-10 rounded-full object-cover"
                                            src="https://placehold.co/100x100/d1d5db/4b5563?text=<?= substr(htmlspecialchars($user['name']), 0, 1) ?>"
                                            alt="User profile">
                                        <div class="ml-4">
                                            <p class="text-sm font-medium text-litify-dark"><?= htmlspecialchars($user['name']) ?></p>
                                            <p class="text-xs text-gray-500 mt-1"><?= htmlspecialchars($user['business_name'] ?: 'N/A') ?></p>
                                            <div class="mt-2 flex space-x-2">
                                                <button onclick="handleApproval('<?= $user['id'] ?>', 'approve')" class="text-xs px-2 py-1 rounded-md bg-green-100 text-green-800 hover:bg-green-200">Approve</button>
                                                <button onclick="handleApproval('<?= $user['id'] ?>', 'reject')" class="text-xs px-2 py-1 rounded-md bg-red-100 text-red-800 hover:bg-red-200">Reject</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="p-6 text-center text-gray-500">
                                <p>No pending approvals.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Recent Activity & System Metrics -->
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8">
                <!-- Recent Activity -->
                <div class="lg:col-span-2 bg-white rounded-xl shadow-sm overflow-hidden">
                    <div class="px-6 py-5 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-litify-dark">Recent Activity</h3>
                        <a href="reports.php?type=activity" class="text-sm font-medium text-litify-primary hover:text-litify-secondary">View all</a>
                    </div>
                    <div class="divide-y divide-gray-100">
                        <?php if (!empty($recentActivities)): ?>
                            <?php foreach ($recentActivities as $activity): ?>
                                <div class="p-6 hover:bg-gray-50 transition duration-150">
                                    <div class="flex">
                                        <div class="flex-shrink-0">
                                            <div class="w-10 h-10 rounded-full <?= getActivityIconColorClass($activity['activity_type']) ?> flex items-center justify-center">
                                                <i class="<?= getActivityIconClass($activity['activity_type']) ?>"></i>
                                            </div>
                                        </div>
                                        <div class="ml-4">
                                            <p class="text-sm font-medium text-litify-dark">
                                                <?php
                                                if ($activity['activity_type'] === 'user_registered') {
                                                    echo "New user registration: <span class='text-litify-primary'>" . htmlspecialchars($activity['user_name']) . "</span>";
                                                } elseif ($activity['activity_type'] === 'post_created') {
                                                    echo "New post created: <span class='text-litify-primary'>" . htmlspecialchars($activity['post_title']) . "</span>";
                                                } elseif ($activity['activity_type'] === 'payment_approved') {
                                                    echo "Payment approved for <span class='text-litify-primary'>" . htmlspecialchars($activity['business_name'] ?? 'N/A') . "</span> (" . htmlspecialchars($activity['purpose']) . ")";
                                                } else {
                                                    echo "System activity: " . htmlspecialchars($activity['activity_type']); // Fallback
                                                }
                                                ?>
                                            </p>
                                            <p class="text-xs text-gray-500 mt-1">
                                                <time datetime="<?= date('Y-m-d H:i:s', strtotime($activity['created_at'])) ?>">
                                                    <?= date('M d, Y \a\t h:i A', strtotime($activity['created_at'])) ?>
                                                </time>
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="p-6 text-center text-gray-500">
                                <p>No recent activity to display.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- System Metrics -->
                <div class="bg-white rounded-xl shadow-sm overflow-hidden">
                    <div class="px-6 py-5 border-b border-gray-100">
                        <h3 class="text-lg font-semibold text-litify-dark">System Metrics</h3>
                    </div>
                    <div class="p-6 space-y-6">
                        <!-- Metric 1 -->
                        <div>
                            <div class="flex justify-between items-center mb-2">
                                <span class="text-sm font-medium text-gray-600">CPU Usage</span>
                                <span class="text-sm font-medium text-litify-dark">42%</span>
                            </div>
                            <div class="h-2 bg-gray-200 rounded-full overflow-hidden">
                                <div class="h-full bg-litify-primary rounded-full progress-bar" style="width: 42%"></div>
                            </div>
                        </div>

                        <!-- Metric 2 -->
                        <div>
                            <div class="flex justify-between items-center mb-2">
                                <span class="text-sm font-medium text-gray-600">Memory Usage</span>
                                <span class="text-sm font-medium text-litify-dark">65%</span>
                            </div>
                            <div class="h-2 bg-gray-200 rounded-full overflow-hidden">
                                <div class="h-full bg-litify-accent rounded-full progress-bar" style="width: 65%"></div>
                            </div>
                        </div>

                        <!-- Metric 3 -->
                        <div>
                            <div class="flex justify-between items-center mb-2">
                                <span class="text-sm font-medium text-gray-600">Disk Space</span>
                                <span class="text-sm font-medium text-litify-dark">78%</span>
                            </div>
                            <div class="h-2 bg-gray-200 rounded-full overflow-hidden">
                                <div class="h-full bg-purple-500 rounded-full progress-bar" style="width: 78%"></div>
                            </div>
                        </div>

                        <!-- Metric 4 -->
                        <div>
                            <div class="flex justify-between items-center mb-2">
                                <span class="text-sm font-medium text-gray-600">Network Traffic</span>
                                <span class="text-sm font-medium text-litify-dark">56%</span>
                            </div>
                            <div class="h-2 bg-gray-200 rounded-full overflow-hidden">
                                <div class="h-full bg-blue-500 rounded-full progress-bar" style="width: 56%"></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- User Management & Recent Transactions -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8">
                <!-- User Management -->
                <div class="bg-white rounded-xl shadow-sm overflow-hidden">
                    <div class="px-6 py-5 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-litify-dark">User Management</h3>
                        <a href="verify_users.php" class="text-sm font-medium text-litify-primary hover:text-litify-secondary">Manage users</a>
                    </div>
                    <div class="p-6">
                        <div class="grid grid-cols-2 gap-4">
                            <div class="bg-litify-primary bg-opacity-5 rounded-lg p-4 text-center">
                                <div class="text-2xl font-bold text-litify-primary"><?= number_format($totalNormalUsers) ?></div>
                                <div class="text-sm text-gray-600 mt-1">Normal Users</div>
                            </div>
                            <div class="bg-litify-accent bg-opacity-10 rounded-lg p-4 text-center">
                                <div class="text-2xl font-bold text-litify-accent"><?= number_format($totalSubAdmins) ?></div>
                                <div class="text-sm text-gray-600 mt-1">Sub-Admins</div>
                            </div>
                            <div class="bg-purple-100 rounded-lg p-4 text-center">
                                <div class="text-2xl font-bold text-purple-600"><?= number_format($activeTodayUsers) ?></div>
                                <div class="text-sm text-gray-600 mt-1">Active Today</div>
                            </div>
                            <div class="bg-blue-100 rounded-lg p-4 text-center">
                                <div class="text-2xl font-bold text-blue-600"><?= number_format($newUsersThisWeek) ?></div>
                                <div class="text-sm text-gray-600 mt-1">New This Week</div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Recent Transactions -->
                <div class="bg-white rounded-xl shadow-sm overflow-hidden">
                    <div class="px-6 py-5 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-litify-dark">Recent Transactions</h3>
                        <a href="payments.php" class="text-sm font-medium text-litify-primary hover:text-litify-secondary">View all</a>
                    </div>
                    <div class="divide-y divide-gray-100">
                        <?php if (!empty($recentTransactions)): ?>
                            <?php foreach ($recentTransactions as $transaction): ?>
                                <div class="p-6 hover:bg-gray-50 transition duration-150">
                                    <div class="flex items-center justify-between">
                                        <div class="flex items-center">
                                            <div class="p-2 rounded-lg <?= getStatusColorClass($transaction['status']) ?>">
                                                <i class="fas <?= $transaction['status'] === 'approved' ? 'fa-check-circle' : ($transaction['status'] === 'pending' ? 'fa-exclamation-circle' : 'fa-times-circle') ?>"></i>
                                            </div>
                                            <div class="ml-4">
                                                <p class="text-sm font-medium text-litify-dark"><?= htmlspecialchars($transaction['business_name'] ?: 'N/A') ?></p>
                                                <p class="text-xs text-gray-500 mt-1"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $transaction['purpose']))) ?></p>
                                            </div>
                                        </div>
                                        <div class="text-right">
                                            <p class="text-sm font-medium <?= $transaction['status'] === 'approved' ? 'text-green-600' : 'text-yellow-600' ?>">$<?= number_format($transaction['amount'], 2) ?></p>
                                            <p class="text-xs text-gray-500 mt-1">
                                                <time datetime="<?= date('Y-m-d H:i:s', strtotime($transaction['created_at'])) ?>">
                                                    <?= date('M d, Y', strtotime($transaction['created_at'])) ?>
                                                </time>
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="p-6 text-center text-gray-500">
                                <p>No recent transactions.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <!-- Floating Action Button -->
    <div class="fixed bottom-6 right-6 z-30">
        <a href="settings.php" class="floating-btn p-5 bg-litify-primary text-white rounded-full shadow-lg hover:bg-litify-secondary">
            <i class="fas fa-cog text-xl"></i>
        </a>
    </div>

    <!-- Chart.js for Analytics -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
        // Mobile sidebar toggle
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('overlay');
        const sidebarToggle = document.getElementById('sidebar-toggle');
        const sidebarClose = document.getElementById('sidebar-close');

        sidebarToggle.addEventListener('click', () => {
            sidebar.classList.add('sidebar-open');
            overlay.classList.add('overlay-open');
        });

        sidebarClose.addEventListener('click', () => {
            sidebar.classList.remove('sidebar-open');
            overlay.classList.remove('overlay-open');
        });

        overlay.addEventListener('click', () => {
            sidebar.classList.remove('sidebar-open');
            overlay.classList.remove('overlay-open');
        });

        // Close sidebar on window resize (for desktop breakpoint)
        window.addEventListener('resize', () => {
            if (window.innerWidth >= 768) { // md breakpoint in Tailwind CSS (768px)
                sidebar.classList.remove('sidebar-open');
                const currentOverlay = document.getElementById('overlay');
                if (currentOverlay) {
                    currentOverlay.classList.remove('overlay-open');
                }
            }
        });

        // Initialize chart with dynamic PHP data
        const ctx = document.getElementById('analyticsChart').getContext('2d');
        const analyticsChart = new Chart(ctx, {
            type: 'line',
            data: {
                labels: <?= json_encode($chartLabels) ?>, // Dynamic labels
                datasets: [{
                        label: 'New Users',
                        data: <?= json_encode($newUsersData) ?>, // Dynamic data
                        borderColor: '#4f46e5',
                        backgroundColor: 'rgba(79, 70, 229, 0.1)',
                        tension: 0.3,
                        fill: true
                    },
                    {
                        label: 'New Posts',
                        data: <?= json_encode($newPostsData) ?>, // Dynamic data
                        borderColor: '#10b981',
                        backgroundColor: 'rgba(16, 185, 129, 0.1)',
                        tension: 0.3,
                        fill: true
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'top',
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true
                    }
                }
            }
        });

        // Animate progress bars on page load
        document.querySelectorAll('.progress-bar').forEach(bar => {
            const width = bar.style.width;
            bar.style.width = '0';
            setTimeout(() => {
                bar.style.width = width;
            }, 500);
        });

        // Function to handle Approve/Reject for pending sub-admins
        function handleApproval(userId, action) {
            // In a real application, you'd send an AJAX request to a backend script
            // (e.g., 'approve_user.php') to update the user's 'verified' status.

            // Example using fetch (assuming 'approve_user.php' handles the logic)
            fetch('approve_user.php', { // You'd need to create this PHP file
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({
                        userId: userId,
                        action: action
                    })
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        // Use a custom modal in a real app, not alert()
                        alert(`User ${userId} ${action}ed successfully!`);
                        // Reload the page or remove the user from the list dynamically
                        location.reload(); // Simple reload for demonstration
                    } else {
                        // Use a custom modal in a real app, not alert()
                        alert(`Failed to ${action} user: ${data.message || 'Unknown error'}`);
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    // Use a custom modal in a real app, not alert()
                    alert(`An error occurred while trying to ${action} the user.`);
                });
        }
    </script>
</body>

</html>