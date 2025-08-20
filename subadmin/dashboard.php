<?php
// file: subadmin/dashboard.php
// This is the main dashboard for Sub-Admin users, combining layout, dynamic data,
// and fixed/responsive design for sidebar and header.

// Start a session to access user login data
session_start();

// Include your database connection, which now uses PDO and provides $pdo
require_once '../includes/db.php';

// --- Authentication and Authorization Check ---
// Redirect if user is not logged in or not a subadmin
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'subadmin') {
    header('Location: ../auth/login.php'); // Redirect to login page
    exit;
}

// Get the logged-in sub-admin's ID and name from the session
$subadminId = $_SESSION['user_id'];
$subadminName = $_SESSION['user_name'];

// --- Initialize variables with default values to prevent undefined variable errors ---
$subadminData = [];
$totalPosts = 0;
$activePosts = 0;
$totalViews = 0;
$unreadMessages = 0;
$totalApplicants = 0;
$subscriptionStatus = 'inactive';
$businessName = '';
$miniSiteUrl = '';
$isVerified = 0; // Default to not verified
$recentPosts = []; // Initialize as empty array for dynamic content
$recentActivities = []; // Initialize as empty array for dynamic activity log

try {
    // 1. Fetch Sub-Admin Details (business name, subscription, verification status)
    // Using PDO prepare/execute for security
    $stmt = $pdo->prepare("SELECT business_name, subscription_status, verified, category_id FROM users WHERE id = ?");
    $stmt->execute([$subadminId]);
    $subadminData = $stmt->fetch(PDO::FETCH_ASSOC); // Fetch directly from PDOStatement

    if ($subadminData) {
        $businessName = htmlspecialchars($subadminData['business_name'] ?? '');
        $subscriptionStatus = htmlspecialchars($subadminData['subscription_status'] ?? 'inactive');
        $isVerified = $subadminData['verified']; // 0 = pending, 1 = approved

        // Construct mini-site URL
        // IMPORTANT: Replace "http://yourwebsite.com/sites/" with your actual domain
        $miniSiteBase = "http://yourwebsite.com/sites/"; 
        $miniSiteUrl = $miniSiteBase . $subadminId; 

        // 2. Fetch Total Posts by this sub-admin
        $stmt = $pdo->prepare("SELECT COUNT(id) AS total_posts FROM posts WHERE user_id = ?");
        $stmt->execute([$subadminId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $totalPosts = $result['total_posts'];

        // 3. Fetch Active Posts (status = 'available') by this sub-admin
        $stmt = $pdo->prepare("SELECT COUNT(id) AS active_posts FROM posts WHERE user_id = ? AND status = 'available'");
        $stmt->execute([$subadminId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $activePosts = $result['active_posts'];

        // 4. Fetch Total Views (SUM of 'views' from all posts by this sub-admin)
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(views), 0) AS total_views FROM posts WHERE user_id = ?");
        $stmt->execute([$subadminId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $totalViews = $result['total_views'];

        // 5. Fetch Unread Messages for this sub-admin (where sub-admin is the recipient)
        $stmt = $pdo->prepare("SELECT COUNT(id) AS unread_messages FROM messages WHERE recipient_id = ? AND is_read = 0");
        $stmt->execute([$subadminId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $unreadMessages = $result['unread_messages'];

        // 6. Fetch Total Applicants for posts created by this sub-admin
        $stmt = $pdo->prepare("SELECT COUNT(a.id) AS total_applicants 
                               FROM applications a
                               JOIN posts p ON a.post_id = p.id
                               WHERE p.user_id = ?");
        $stmt->execute([$subadminId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $totalApplicants = $result['total_applicants'];

        // 7. Fetch Recent Posts (e.g., last 3 posts) for the "Recent Listings" table
        $stmt = $pdo->prepare("SELECT p.id, p.title, p.description, p.status, p.views, c.name AS category_name
                               FROM posts p
                               JOIN categories c ON p.category_id = c.id
                               WHERE p.user_id = ?
                               ORDER BY p.created_at DESC
                               LIMIT 3");
        $stmt->execute([$subadminId]);
        $recentPosts = $stmt->fetchAll(PDO::FETCH_ASSOC); // Fetch all results

        // 8. Fetch Recent Activities for the "Recent Activity" section
        $allActivities = [];

        // Fetch Recent Messages as Activities
        $stmt = $pdo->prepare("SELECT 
                                CONCAT('New message from ', u.name, ' about \"', SUBSTRING(m.message, 1, 50), IF(LENGTH(m.message) > 50, '...', '')) AS activity_description, 
                                m.created_at AS activity_time, 
                                'message' AS activity_type
                               FROM messages m
                               JOIN users u ON m.sender_id = u.id
                               WHERE m.recipient_id = ?
                               ORDER BY m.created_at DESC
                               LIMIT 5");
        $stmt->execute([$subadminId]);
        $messagesActivities = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $allActivities = array_merge($allActivities, $messagesActivities);

        // Fetch Recent Applications as Activities
        $stmt = $pdo->prepare("SELECT 
                                CONCAT(u.name, ' applied for your post \"', p.title, '\"') AS activity_description, 
                                a.created_at AS activity_time, 
                                'application' AS activity_type
                               FROM applications a
                               JOIN posts p ON a.post_id = p.id
                               JOIN users u ON a.user_id = u.id
                               WHERE p.user_id = ?
                               ORDER BY a.created_at DESC
                               LIMIT 5");
        $stmt->execute([$subadminId]);
        $applicationsActivities = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $allActivities = array_merge($allActivities, $applicationsActivities);
        
        // Sort the combined activities by timestamp in descending order (most recent first)
        usort($allActivities, function($a, $b) {
            return strtotime($b['activity_time']) - strtotime($a['activity_time']);
        });

        // Limit to top 5 recent activities to display
        $recentActivities = array_slice($allActivities, 0, 5);

    } else {
        // If user data can't be fetched (e.g., session invalid or user deleted from DB)
        session_destroy(); // Invalidate the session
        header('Location: ../auth/login.php'); // Redirect to login page
        exit;
    }

} catch (PDOException $e) { // Catch PDOException for database errors
    // Log the database error for debugging purposes (e.g., to a file or monitoring system)
    error_log("Sub-Admin Dashboard DB error: " . $e->getMessage());
    // Display a user-friendly error message to the user
    echo "<div class='text-center p-4 bg-red-100 text-red-700'>A database error occurred. Please try again later.</div>";
    exit; // Stop script execution
} finally {
    // For PDO, the connection is usually closed when the script ends or $pdo goes out of scope.
    // Explicitly setting to null can release resources earlier if needed, but not strictly necessary here.
    $pdo = null;
}

// Helper function to determine badge/status color based on a status string
function getStatusColorClass($status) {
    switch ($status) {
        case 'active':    return 'bg-green-100 text-green-700';
        case 'available': return 'bg-green-100 text-green-800'; // For post status
        case 'pending':   return 'bg-yellow-100 text-yellow-700';
        case 'inactive':  return 'bg-red-100 text-red-700';
        case 'approved':  return 'bg-litify-accent text-litify-accent'; // Used for approval badge
        case 'rejected':  return 'bg-red-100 text-red-800'; // For application/payment status
        case 'submitted': return 'bg-blue-100 text-blue-800'; // For application status
        default:          return 'bg-gray-100 text-gray-700'; // Fallback color
    }
}

// Helper function to get icon for activity type
function getActivityIconClass($type) {
    switch ($type) {
        case 'message': return 'fas fa-comment-dots';
        case 'application': return 'fas fa-user-plus'; // Or 'fas fa-file-alt'
        case 'view': return 'fas fa-eye'; // If you add explicit view logs later
        default: return 'fas fa-info-circle';
    }
}

// Helper function to get color for activity icon
function getActivityIconColorClass($type) {
    switch ($type) {
        case 'message': return 'bg-purple-100 text-purple-600';
        case 'application': return 'bg-green-100 text-green-600';
        case 'view': return 'bg-blue-100 text-blue-600';
        default: return 'bg-gray-100 text-gray-600';
    }
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Litify | Subadmin Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script>
        // Tailwind CSS configuration with custom Litify colors and shadows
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
        
        .card-hover {
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .card-hover:hover {
            transform: translateY(-5px); /* Card lifts on hover */
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
        }
        
        .floating-btn {
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }
        
        .floating-btn:hover {
            transform: scale(1.1) rotate(5deg); /* Fun rotational effect for the Floating Action Button */
        }
        
        .badge-pulse {
            animation: pulse 2s infinite; /* Pulsing animation for notification badges */
        }
        
        @keyframes pulse {
            0% {
                box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); /* litify-accent with opacity */
            }
            70% {
                box-shadow: 0 0 0 10px rgba(16, 185, 129, 0);
            }
            100% {
                box-shadow: 0 0 0 0 rgba(16, 185, 129, 0);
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

            /* Responsive table for Recent Listings */
            .recent-listings-table thead {
                display: none; /* Hide table headers on mobile */
            }
            .recent-listings-table tbody, .recent-listings-table tr, .recent-listings-table td {
                display: block; /* Make rows and cells behave like block elements */
                width: 100%; /* Ensure they take full width */
            }
            .recent-listings-table tr {
                margin-bottom: 1rem;
                border: 1px solid #e5e7eb; /* Add a border to separate rows */
                border-radius: 0.5rem;
                overflow: hidden; /* Ensure rounded corners clip content */
                background-color: #fff;
                box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            }
            .recent-listings-table td {
                text-align: right; /* Align content to the right */
                padding: 0.75rem 1rem; /* Adjust padding */
                position: relative; /* For pseudo-elements */
                padding-left: 50%; /* Make space for pseudo-element label */
                font-size: 0.875rem; /* Smaller font size for mobile table cells */
                white-space: normal; /* Allow text to wrap */
            }
            .recent-listings-table td::before {
                content: attr(data-label); /* Use data-label for content */
                position: absolute;
                left: 1rem;
                width: calc(50% - 1.5rem); /* Adjust width for label */
                text-align: left;
                font-weight: 500;
                color: #4b5563; /* Gray-700 */
            }
            .recent-listings-table td:first-child { /* Listing (title/description) cell */
                text-align: left; /* Keep text left-aligned for first cell */
                padding-left: 1rem; /* Adjust padding */
            }
            .recent-listings-table td:first-child::before {
                content: none; /* No label for first column on mobile */
            }
            .recent-listings-table td:last-child { /* Actions cell */
                text-align: center;
                border-top: 1px solid #e5e7eb;
                padding-top: 1rem;
                padding-bottom: 1rem;
                padding-left: 1rem; /* Reset padding for center alignment */
            }
            .recent-listings-table td:last-child::before {
                content: none; /* No label for actions */
            }
            .recent-listings-table .flex.space-x-2 { /* Adjust action buttons */
                justify-content: center;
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
        <nav class="p-4 flex-grow overflow-y-auto"> <!-- Added overflow-y-auto for scrollable nav if many items -->
            <div class="space-y-1">
                <a href="dashboard.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                    <i class="fas fa-chart-pie mr-3 text-litify-primary"></i>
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
                    <?php if ($unreadMessages > 0): ?>
                        <span class="ml-auto inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800 badge-pulse"><?= $unreadMessages ?></span>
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

    <!-- Main Content Area Wrapper: This div holds the header and the main scrollable content -->
    <div class="main-content-wrapper flex-grow">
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
                        <?php if ($unreadMessages > 0): ?>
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
                <h1 class="text-2xl font-bold text-litify-dark">Dashboard Overview</h1>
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
                              src="https://placehold.co/256x256/4f46e5/ffffff?text=<?= substr(htmlspecialchars($subadminName), 0, 1) ?>" 
                              alt="User profile">
                        <span class="text-sm font-medium text-litify-dark"><?= htmlspecialchars($subadminName) ?></span>
                        <a href="../auth/logout.php" class="text-sm text-gray-500 hover:text-red-600"><i class="fas fa-sign-out-alt ml-1"></i></a>
                    </div>
                </div>
            </div>
        </header>
        <!-- Main Content Area -->
        <main class="main-scrollable-content max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
            <!-- Welcome Banner -->
            <div class="bg-gradient-to-r from-litify-primary to-litify-secondary rounded-xl shadow-md overflow-hidden mb-8">
                <div class="p-6 md:p-8">
                    <div class="flex flex-col md:flex-row md:items-center md:justify-between">
                        <div class="mb-4 md:mb-0">
                            <h2 class="text-2xl font-bold text-white">Welcome back, <?= htmlspecialchars($subadminName) ?>!</h2>
                            <p class="mt-1 text-litify-light text-opacity-90">Here's what's happening with your listings today</p>
                        </div>
                        <a href="create_post.php" class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-litify-primary bg-white hover:bg-gray-50">
                            <i class="fas fa-plus mr-2"></i> New Listing
                        </a>
                    </div>
                </div>
            </div>

            <!-- Stats Grid - Displays dynamic data for total posts, active posts, views, and messages -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6 mb-8">
                <!-- Total Posts Card -->
                <div class="card-hover bg-white rounded-xl shadow-sm overflow-hidden transition duration-300">
                    <div class="p-6">
                        <div class="flex items-center">
                            <div class="p-3 rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                                <i class="fas fa-list text-xl"></i>
                            </div>
                            <div class="ml-5">
                                <p class="text-sm font-medium text-gray-500 truncate">Total Posts</p>
                                <h3 class="text-2xl font-semibold text-litify-dark mt-1"><?= $totalPosts ?></h3>
                            </div>
                        </div>
                        <div class="mt-4 flex items-baseline">
                            <p class="text-xs text-gray-500">
                                <i class="fas fa-info-circle mr-1"></i> Data trends not yet implemented
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Active Posts Card -->
                <div class="card-hover bg-white rounded-xl shadow-sm overflow-hidden transition duration-300">
                    <div class="p-6">
                        <div class="flex items-center">
                            <div class="p-3 rounded-lg bg-litify-accent bg-opacity-10 text-litify-accent">
                                <i class="fas fa-check-circle text-xl"></i>
                            </div>
                            <div class="ml-5">
                                <p class="text-sm font-medium text-gray-500 truncate">Active Posts</p>
                                <h3 class="text-2xl font-semibold text-litify-dark mt-1"><?= $activePosts ?></h3>
                            </div>
                        </div>
                        <div class="mt-4 flex items-baseline">
                            <p class="text-xs text-gray-500">
                                <i class="fas fa-info-circle mr-1"></i> Data trends not yet implemented
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Total Views Card -->
                <div class="card-hover bg-white rounded-xl shadow-sm overflow-hidden transition duration-300">
                    <div class="p-6">
                        <div class="flex items-center">
                            <div class="p-3 rounded-lg bg-purple-100 text-purple-600">
                                <i class="fas fa-eye text-xl"></i>
                            </div>
                            <div class="ml-5">
                                <p class="text-sm font-medium text-gray-500 truncate">Total Views</p>
                                <h3 class="text-2xl font-semibold text-litify-dark mt-1"><?= $totalViews ?></h3>
                            </div>
                        </div>
                        <div class="mt-4 flex items-baseline">
                            <p class="text-xs text-gray-500">
                                <i class="fas fa-info-circle mr-1"></i> Data trends not yet implemented
                            </p>
                            </div>
                        </div>
                    </div>

                <!-- Unread Messages Card -->
                <div class="card-hover bg-white rounded-xl shadow-sm overflow-hidden transition duration-300">
                    <div class="p-6">
                        <div class="flex items-center">
                            <div class="p-3 rounded-lg bg-red-100 text-red-600">
                                <i class="fas fa-envelope text-xl"></i>
                            </div>
                            <div class="ml-5">
                                <p class="text-sm font-medium text-gray-500 truncate">Unread Messages</p>
                                <h3 class="text-2xl font-semibold text-litify-dark mt-1"><?= $unreadMessages ?></h3>
                            </div>
                        </div>
                        <div class="mt-4">
                            <a href="messages.php" class="text-xs font-medium text-litify-primary hover:text-litify-secondary">
                                View messages <i class="fas fa-chevron-right ml-1"></i>
                            </a>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Business Info & Mini-Site Status (Conditionally displays info and links for mini-site) -->
            <div class="bg-white rounded-xl shadow-sm overflow-hidden p-6 mb-8">
                <h3 class="text-xl font-semibold text-litify-dark mb-4">Your Business & Mini-Site</h3>
                <div class="space-y-4">
                    <div>
                        <p class="text-gray-600 font-medium">Business Name:</p>
                        <p class="text-gray-900 text-lg"><?= $businessName ?: 'Not set' ?></p>
                    </div>
                    <div>
                        <p class="text-gray-600 font-medium">Subscription Status:</p>
                        <span class="inline-block px-3 py-1 text-sm font-semibold rounded-full <?= getStatusColorClass($subscriptionStatus) ?>">
                            <?= ucfirst($subscriptionStatus) ?>
                        </span>
                    </div>
                    <div>
                        <p class="text-gray-600 font-medium">Mini-Site Link:</p>
                        <?php if ($isVerified && $subscriptionStatus === 'active' && $miniSiteUrl): ?>
                            <a href="<?= htmlspecialchars($miniSiteUrl) ?>" target="_blank" class="text-blue-600 hover:underline">
                                <?= htmlspecialchars($miniSiteUrl) ?>
                            </a>
                            <p class="text-sm text-gray-500">Share this link to showcase your listings!</p>
                             <div class="px-6 py-4 bg-gray-50 border-t border-gray-100 mt-4 rounded-b-xl">
                                <div class="flex items-center text-xs text-gray-500">
                                    <i class="fas fa-info-circle mr-2 text-litify-accent"></i>
                                    <span>Your mini-site is live and public!</span>
                                </div>
                            </div>
                        <?php else: ?>
                            <p class="text-gray-500">Your mini-site link will be available once your account is approved and subscription is active.</p>
                            <div class="px-6 py-4 bg-gray-50 border-t border-gray-100 mt-4 rounded-b-xl">
                                <div class="flex items-center text-xs text-gray-500">
                                    <i class="fas fa-info-circle mr-2 text-yellow-500"></i>
                                    <span>
                                        <?php if (!$isVerified): ?>
                                            Your account is <strong class="text-yellow-700">pending Superadmin approval</strong>.
                                        <?php elseif ($subscriptionStatus !== 'active'): ?>
                                            Your subscription is <strong class="<?= getStatusColorClass($subscriptionStatus) ?>"><?= ucfirst($subscriptionStatus) ?></strong>. Please activate your subscription via <a href="payments.php" class="text-blue-600 hover:underline">Payments</a>.
                                        <?php endif; ?>
                                    </span>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Recent Activity Block - Now dynamically loaded -->
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8">
                <div class="lg:col-span-2 bg-white rounded-xl shadow-sm overflow-hidden">
                    <div class="px-6 py-5 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-litify-dark">Recent Activity</h3>
                        <a href="#" class="text-sm font-medium text-litify-primary hover:text-litify-secondary">View all</a>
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
                                            <?= htmlspecialchars($activity['activity_description']) ?>
                                        </p>
                                        <p class="text-xs text-gray-500 mt-1">
                                            <time datetime="<?= date('Y-m-d H:i:s', strtotime($activity['activity_time'])) ?>">
                                                <?= date('M d, Y \a\t h:i A', strtotime($activity['activity_time'])) ?>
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

                <!-- Mini-Site Card (Conditional display based on verification/subscription) -->
                <div class="bg-white rounded-xl shadow-sm overflow-hidden">
                    <div class="px-6 py-5 border-b border-gray-100">
                        <h3 class="text-lg font-semibold text-litify-dark">Your Mini-Site</h3>
                    </div>
                    <div class="p-6">
                        <div class="text-center">
                            <div class="mx-auto flex items-center justify-center h-16 w-16 rounded-full bg-litify-primary bg-opacity-10 text-litify-primary">
                                <i class="fas fa-globe text-2xl"></i>
                            </div>
                            <h3 class="mt-4 text-lg font-medium text-litify-dark">Your Public Profile</h3>
                            <p class="mt-2 text-sm text-gray-500">
                                Share your mini-site with potential clients to showcase all your listings in one place.
                            </p>
                            <div class="mt-4">
                                <div class="rounded-lg bg-gray-50 px-4 py-3 flex items-center">
                                    <i class="fas fa-link text-gray-400"></i>
                                    <div class="ml-3 overflow-hidden flex-grow">
                                        <div id="miniSiteLinkDisplay" class="text-sm font-medium text-litify-dark truncate">
                                            <?= htmlspecialchars($miniSiteUrl) ?>
                                        </div>
                                    </div>
                                    <button onclick="copyMiniSiteLink()" class="ml-auto text-litify-primary hover:text-litify-secondary"
                                            title="Copy link to clipboard">
                                        <i class="fas fa-copy"></i>
                                    </button>
                                </div>
                            </div>
                            <div class="mt-6">
                                <?php if ($isVerified && $subscriptionStatus === 'active'): ?>
                                    <a href="<?= htmlspecialchars($miniSiteUrl) ?>" target="_blank" class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-white bg-litify-primary hover:bg-litify-secondary">
                                        <i class="fas fa-external-link-alt mr-2"></i> Visit Site
                                    </a>
                                <?php else: ?>
                                    <button disabled class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-white bg-gray-400 cursor-not-allowed">
                                        <i class="fas fa-external-link-alt mr-2"></i> Visit Site
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Recent Listings (Dynamically loaded from database, section hidden if no posts) -->
            <?php if (!empty($recentPosts)): ?>
            <div class="bg-white rounded-xl shadow-sm overflow-hidden mb-8">
                <div class="px-6 py-5 border-b border-gray-100 flex items-center justify-between">
                    <h3 class="text-lg font-semibold text-litify-dark">Recent Listings</h3>
                    <a href="posts.php" class="text-sm font-medium text-litify-primary hover:text-litify-secondary">View all</a>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 recent-listings-table">
                        <thead class="bg-gray-50">
                            <tr>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                    Listing
                                </th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                    Category
                                </th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                    Status
                                </th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                    Views
                                </th>
                                <th scope="col" class="relative px-6 py-3">
                                    <span class="sr-only">Actions</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php foreach ($recentPosts as $post): ?>
                            <tr class="hover:bg-gray-50 transition duration-150">
                                <td class="px-6 py-4 whitespace-nowrap" data-label="Listing">
                                    <div class="flex items-center">
                                        <div class="flex-shrink-0 h-10 w-10">
                                            <!-- Placeholder image for listing, ideally from media table -->
                                            <img class="h-10 w-10 rounded-md object-cover" 
                                                 src="https://placehold.co/100x100/d1d5db/4b5563?text=Post" 
                                                 alt="Listing image">
                                        </div>
                                        <div class="ml-4">
                                            <div class="text-sm font-medium text-litify-dark"><?= htmlspecialchars($post['title']) ?></div>
                                            <!-- Display truncated description or price/details from post_meta if available -->
                                            <div class="text-sm text-gray-500"><?= htmlspecialchars(substr($post['description'], 0, 50)) . (strlen($post['description']) > 50 ? '...' : '') ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap" data-label="Category">
                                    <div class="text-sm text-gray-900"><?= htmlspecialchars($post['category_name']) ?></div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap" data-label="Status">
                                    <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full <?= getStatusColorClass($post['status']) ?>">
                                        <?= ucfirst(htmlspecialchars($post['status'])) ?>
                                    </span>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500" data-label="Views">
                                    <?= number_format($post['views']) ?>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium" data-label="Actions">
                                    <div class="flex space-x-2 justify-end">
                                        <a href="view_post.php?id=<?= htmlspecialchars($post['id']) ?>" class="text-litify-primary hover:text-litify-secondary" title="View">
                                            <i class="fas fa-eye"></i>
                                        </a>
                                        <a href="edit_post.php?id=<?= htmlspecialchars($post['id']) ?>" class="text-litify-primary hover:text-litify-secondary" title="Edit">
                                            <i class="fas fa-edit"></i>
                                        </a>
                                        <a href="delete_post.php?id=<?= htmlspecialchars($post['id']) ?>" class="text-red-500 hover:text-red-700" title="Delete" onclick="return confirm('Are you sure you want to delete this post?');">
                                            <i class="fas fa-trash"></i>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php else: ?>
                <!-- Message displayed if no posts are found for the sub-admin -->
                <div class="bg-white rounded-xl shadow-sm p-6 mb-8 text-center text-gray-500">
                    <i class="fas fa-info-circle text-2xl mb-3 text-litify-primary"></i>
                    <p class="text-lg font-medium">You haven't created any posts yet.</p>
                    <p class="mt-2 text-md">Start by creating your first listing to showcase your business!</p>
                    <a href="create_post.php" class="mt-4 inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-white bg-litify-primary hover:bg-litify-secondary">
                        <i class="fas fa-plus mr-2"></i> Create Your First Post
                    </a>
                </div>
            <?php endif; ?>

            <!-- Quick Actions Grid - Provides shortcuts to key functionalities -->
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
                <a href="create_post.php" class="card-hover bg-white rounded-lg shadow-sm p-4 flex items-center transition duration-300">
                    <div class="p-3 rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                        <i class="fas fa-plus-circle"></i>
                    </div>
                    <div class="ml-4">
                        <h3 class="text-sm font-medium text-litify-dark">Create Post</h3>
                        <p class="text-xs text-gray-500 mt-1">Add new listing</p>
                    </div>
                </a>
                
                <a href="messages.php" class="card-hover bg-white rounded-lg shadow-sm p-4 flex items-center transition duration-300">
                    <div class="p-3 rounded-lg bg-red-100 text-red-600">
                        <i class="fas fa-envelope"></i>
                    </div>
                    <div class="ml-4">
                        <h3 class="text-sm font-medium text-litify-dark">Messages</h3>
                        <p class="text-xs text-gray-500 mt-1"><?= $unreadMessages ?> unread</p>
                    </div>
                </a>
                
                <a href="applicants.php" class="card-hover bg-white rounded-lg shadow-sm p-4 flex items-center transition duration-300">
                    <div class="p-3 rounded-lg bg-blue-100 text-blue-600">
                        <i class="fas fa-users"></i>
                    </div>
                    <div class="ml-4">
                        <h3 class="text-sm font-medium text-litify-dark">Applicants</h3>
                        <p class="text-xs text-gray-500 mt-1"><?= $totalApplicants ?> new</p>
                    </div>
                </a>
                
                <a href="payments.php" class="card-hover bg-white rounded-lg shadow-sm p-4 flex items-center transition duration-300">
                    <div class="p-3 rounded-lg bg-litify-accent bg-opacity-10 text-litify-accent">
                        <i class="fas fa-credit-card"></i>
                    </div>
                    <div class="ml-4">
                        <h3 class="text-sm font-medium text-litify-dark">Payments</h3>
                        <p class="text-xs text-gray-500 mt-1"><?= ucfirst($subscriptionStatus) ?></p>
                    </div>
                </a>
            </div>
        </main>
    </div>

   <!-- Floating Action Button: Shortcut to create a new post -->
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
        
        // Function to copy the mini-site link to the user's clipboard
        function copyMiniSiteLink() {
            const linkText = document.getElementById('miniSiteLinkDisplay').textContent.trim();
            // Create a temporary textarea element to copy the text programmatically
            const tempInput = document.createElement('textarea');
            tempInput.value = linkText;
            document.body.appendChild(tempInput);
            tempInput.select(); // Select the text in the temporary input
            document.execCommand('copy'); // Execute the copy command
            document.body.removeChild(tempInput); // Remove the temporary input

            // Provide user feedback (consider a custom, non-blocking modal/toast in a real app)
            alert('Mini-site link copied to clipboard!'); 
        }

        // Simulate view count increment on stat cards (retained from your original HTML)
        // This JavaScript provides a client-side visual effect. For real analytics,
        // incrementing views should happen on the server-side upon page load.
        document.querySelectorAll('.card-hover').forEach(card => {
            card.addEventListener('click', function(e) {
                // Prevent incrementing if a link inside the card is clicked,
                // or if it's the "Total Views" card which is now dynamic from PHP.
                if (e.target.tagName === 'A' || e.target.closest('a') || this.querySelector('.fas.fa-eye')) {
                    return;
                }
                
                const statElement = this.querySelector('h3');
                if (statElement) {
                    const currentValue = parseInt(statElement.textContent.replace(',', ''));
                    if (!isNaN(currentValue)) {
                        statElement.textContent = (currentValue + 1).toLocaleString();
                    }
                }
            });
        });
    </script>
</body>
</html>
