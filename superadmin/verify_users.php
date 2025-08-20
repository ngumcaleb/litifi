<?php
// file: superadmin/verify_users.php
// This page allows Superadmin users to manage user accounts, including verifying, deleting,
// adding, and changing user roles, with pagination and modal interactions.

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
$pendingApprovalsCount = 0; // For sidebar badge
$unreadMessages = 0; // For sidebar badge

// --- Pagination Configuration ---
$itemsPerPage = 10; // Number of users to display per page
$currentPage = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$offset = ($currentPage - 1) * $itemsPerPage;

// --- Filtering for Pending Approvals ---
$filterStatus = $_GET['filter'] ?? 'all'; // 'all', 'pending', 'approved', 'rejected'

// --- Fetch data for the dashboard statistics and lists ---
try {
    // Fetch count of pending sub-admin approvals for sidebar badge
    $stmt = $pdo->query("SELECT COUNT(id) AS pending_approvals FROM users WHERE role = 'subadmin' AND verified = 0");
    $pendingApprovalsCount = $stmt->fetch(PDO::FETCH_ASSOC)['pending_approvals'];

    // Fetch count of unread messages for Superadmin
    $stmt = $pdo->prepare("SELECT COUNT(id) AS unread_messages FROM messages WHERE recipient_id = ? AND is_read = 0");
    $stmt->execute([$superadminId]);
    $unreadMessages = $stmt->fetch(PDO::FETCH_ASSOC)['unread_messages'];

    // --- Build User Query based on Filter ---
    $sqlConditions = [];
    $sqlParams = [];

    if ($filterStatus === 'pending') {
        $sqlConditions[] = "role = 'subadmin' AND verified = 0";
    } elseif ($filterStatus === 'approved') {
        $sqlConditions[] = "verified = 1";
    } elseif ($filterStatus === 'rejected') {
        // Assuming 'verified' could also store a 'rejected' state like 2, if implemented
        // For now, based on schema, 'verified' is 0 or 1. 'rejected' would imply custom logic or a separate field.
        // If a 'rejected' status existed (e.g., verified = 2), you'd use: $sqlConditions[] = "verified = 2";
    }
    // Add conditions for search if implemented later:
    // if (!empty($searchTerm)) { $sqlConditions[] = "(name LIKE ? OR email LIKE ?)"; $sqlParams[] = "%$searchTerm%"; $sqlParams[] = "%$searchTerm%"; }

    $whereClause = !empty($sqlConditions) ? "WHERE " . implode(" AND ", $sqlConditions) : "";

    // Total number of users (for pagination)
    $stmt = $pdo->prepare("SELECT COUNT(id) AS total_users FROM users " . $whereClause);
    $stmt->execute($sqlParams);
    $totalUsers = $stmt->fetch(PDO::FETCH_ASSOC)['total_users'];
    $totalPages = ceil($totalUsers / $itemsPerPage);

    // Fetch users for the current page
    $sql = "SELECT u.id, u.name, u.email, u.role, u.business_name, u.verified, u.subscription_status, u.location, c.name AS category_name 
            FROM users u
            LEFT JOIN categories c ON u.category_id = c.id
            {$whereClause}
            ORDER BY u.created_at DESC
            LIMIT ? OFFSET ?";

    $stmt = $pdo->prepare($sql);
    $finalParams = array_merge($sqlParams, [$itemsPerPage, $offset]);
    $stmt->execute($finalParams);
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch all categories for the "Add User" and "Edit User" modals
    $categories = $pdo->query("SELECT id, name FROM categories ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("User Management DB error: " . $e->getMessage());
    echo "<div class='text-center p-4 bg-red-100 text-red-700'>A database error occurred. Please try again later.</div>";
    exit;
}

// Helper function to determine badge/status color for display
function getStatusColorClass($status)
{
    switch ($status) {
        case 1:
            return 'bg-green-100 text-green-700'; // verified (active)
        case 0:
            return 'bg-yellow-100 text-yellow-700'; // unverified (pending)
            // Add more cases if 'verified' column uses other numeric values for 'rejected' etc.
        default:
            return 'bg-gray-100 text-gray-700';
    }
}

// Helper for subscription status
function getSubscriptionStatusClass($status)
{
    switch ($status) {
        case 'active':
            return 'bg-blue-100 text-blue-700';
        case 'pending':
            return 'bg-yellow-100 text-yellow-700';
        case 'inactive':
            return 'bg-gray-100 text-gray-700';
        default:
            return 'bg-gray-100 text-gray-700';
    }
}

// AJAX handler for user actions (verify, delete, add, change role, edit)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
    $action = $_POST['action'] ?? '';
    $response = ['success' => false, 'message' => ''];

    try {
        if ($action === 'verifyUser') {
            $userId = $_POST['userId'] ?? '';
            $status = $_POST['status'] ?? ''; // 'approve' or 'reject'
            $verifiedValue = ($status === 'approve') ? 1 : 0; // Assuming 0 for rejected/pending, 1 for approved

            $stmt = $pdo->prepare("UPDATE users SET verified = ?, updated_at = NOW() WHERE id = ? AND role = 'subadmin'");
            $stmt->execute([$verifiedValue, $userId]);
            if ($stmt->rowCount() > 0) {
                $response['success'] = true;
                $response['message'] = "User verification status updated successfully.";
            } else {
                $response['message'] = "Failed to update user verification status. User not found or not a subadmin.";
            }
        } elseif ($action === 'deleteUser') {
            $userId = $_POST['userId'] ?? '';
            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            if ($stmt->rowCount() > 0) {
                $response['success'] = true;
                $response['message'] = "User deleted successfully.";
            } else {
                $response['message'] = "Failed to delete user. User not found.";
            }
        } elseif ($action === 'addUser') {
            $name = trim($_POST['name'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $password = password_hash(trim($_POST['password'] ?? ''), PASSWORD_DEFAULT); // Hash password
            $role = $_POST['role'] ?? 'user';
            $business_name = trim($_POST['business_name'] ?? NULL);
            $category_id = trim($_POST['category_id'] ?? NULL);
            $location = trim($_POST['location'] ?? NULL);
            $phone = trim($_POST['phone'] ?? NULL);
            $security_question = trim($_POST['security_question'] ?? NULL);
            $security_answer = trim($_POST['security_answer'] ?? NULL);

            // Hash security answer if provided, for security
            if (!empty($security_answer)) {
                $security_answer = password_hash($security_answer, PASSWORD_DEFAULT);
            }

            // Basic validation
            if (empty($name) || empty($email) || empty($_POST['password'])) {
                $response['message'] = "Name, email, and password are required.";
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $response['message'] = "Invalid email format.";
            } else {
                // Check if email already exists
                $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
                $stmt->execute([$email]);
                if ($stmt->rowCount() > 0) {
                    $response['message'] = "User with this email already exists.";
                } else {
                    $stmt = $pdo->prepare("INSERT INTO users (id, role, name, email, password, business_name, category_id, location, phone, security_question, security_answer, created_at, updated_at) 
                                           VALUES (UUID(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
                    $stmt->execute([
                        $role,
                        $name,
                        $email,
                        $password,
                        $business_name,
                        $category_id,
                        $location,
                        $phone,
                        $security_question,
                        $security_answer // Now security_answer is hashed if present
                    ]);
                    if ($stmt->rowCount() > 0) {
                        $response['success'] = true;
                        $response['message'] = "User added successfully!";
                    } else {
                        $response['message'] = "Failed to add user.";
                    }
                }
            }
        } elseif ($action === 'editUser') {
            $userId = $_POST['userId'] ?? '';
            $name = trim($_POST['name'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $role = $_POST['role'] ?? 'user';
            $business_name = trim($_POST['business_name'] ?? NULL);
            $category_id = trim($_POST['category_id'] ?? NULL);
            $location = trim($_POST['location'] ?? NULL);
            $phone = trim($_POST['phone'] ?? NULL);
            $verified = $_POST['verified'] ?? 0;
            $subscription_status = $_POST['subscription_status'] ?? 'inactive';

            // Collect fields that will be updated using placeholders
            $updateFieldsData = [
                'name' => $name,
                'email' => $email,
                'role' => $role,
                'business_name' => $business_name,
                'category_id' => $category_id,
                'location' => $location,
                'phone' => $phone,
                'verified' => $verified,
                'subscription_status' => $subscription_status
            ];

            // Handle password change only if provided
            if (!empty($_POST['password'])) {
                $updateFieldsData['password'] = password_hash(trim($_POST['password']), PASSWORD_DEFAULT);
            }

            // Construct SET clause and parameters array for PDO
            $setClauses = [];
            $params = [];
            foreach ($updateFieldsData as $field => $value) {
                // Use backticks for field names to prevent issues with reserved keywords
                $setClauses[] = "`$field` = ?";
                $params[] = $value;
            }

            // Add updated_at explicitly to the SET clause, as a direct function call in SQL, NOT as a bound parameter
            $setClauses[] = "updated_at = NOW()";

            // Add userId for the WHERE clause at the end of parameters
            $params[] = $userId;

            $sql = "UPDATE users SET " . implode(', ', $setClauses) . " WHERE id = ?";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            if ($stmt->rowCount() > 0) {
                $response['success'] = true;
                $response['message'] = "User details updated successfully!";
            } else {
                $response['message'] = "Failed to update user details. No changes made or user not found.";
            }
        } else {
            $response['message'] = "Invalid action.";
        }
    } catch (PDOException $e) {
        error_log("User Management AJAX error: " . $e->getMessage());
        $response['message'] = "Database error: " . $e->getMessage();
    }
    header('Content-Type: application/json');
    echo json_encode($response);
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management | Litify Superadmin</title>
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
                padding-top: 4rem;
                /* Adjusted padding for mobile header */
            }
        }


/* Desktop specific overrides for fixed sidebar and header */
@media (min-width: 768px) {
    .sidebar {
        position: fixed;
        height: 100vh;
        overflow-y: auto;
    }

    .main-content-wrapper {
        margin-left: 16rem;
        width: calc(100% - 16rem);
        flex-grow: 1;
        display: flex;
        flex-direction: column;
        min-height: 100vh;
    }

    .desktop-header {
        position: fixed;
        top: 0;
        left: 16rem;
        right: 0;
        width: calc(100% - 16rem);
        z-index: 30;
    }

    .main-scrollable-content {
        flex-grow: 1;
        overflow-y: auto;
        padding-top: 6rem; /* Increased padding to account for fixed header */
        padding-bottom: 2rem;
    }
}



        /* Modal specific styles */
        .modal {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            display: flex;
            justify-content: center;
            align-items: center;
            z-index: 1000;
        }

        .modal-content {
            background-color: white;
            padding: 2rem;
            border-radius: 0.5rem;
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
            max-width: 90%;
            width: 600px;
            /* Max width for larger modals */
            max-height: 90vh;
            /* Limit height for scrollable content */
            overflow-y: auto;
            /* Enable scrolling for modal content */
        }

        /* Form styling inherited from dashboard/create_post */
        .form-input-field {
            @apply block w-full rounded-md border-gray-300 shadow-sm focus:border-litify-primary focus:ring-litify-primary sm:text-sm;
        }

        textarea.form-input-field {
            @apply min-h-[5rem];
            /* Adjust as needed for modals */
        }

        select.form-input-field {
            @apply pr-10;
            /* Space for dropdown arrow */
        }
    </style>
</head>

<body class="bg-litify-light">
    <!-- Mobile overlay -->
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
            <button id="sidebar-close" class="md:hidden text-gray-400 hover:text-gray-600">&times;</button>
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
                <a href="dashboard.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-chart-pie mr-3"></i>
                    <span>Dashboard</span>
                </a>
                <a href="verify_users.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                    <i class="fas fa-users-cog mr-3 text-litify-primary"></i>
                    <span>User Management</span>
                    <?php if ($pendingApprovalsCount > 0): ?>
                        <span class="ml-auto inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800 badge-pulse"><?= $pendingApprovalsCount ?></span>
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
                                <div class="h-full bg-litify-accent rounded-full progress-bar" style="width: 75%"></div>
                            </div>
                            <span class="ml-2 text-xs text-gray-500">75%</span>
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

    <!-- Main Content Wrapper -->
    <div class="main-content-wrapper w-full">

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
                    <h1 class="text-2xl font-bold text-litify-dark">User Management</h1>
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
        <main class="main-scrollable-content max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6 mt-20 md:mt-28">
            <!-- Page Header -->
            <div class="bg-white rounded-xl shadow-md overflow-hidden mb-8">
                <div class="p-6 md:p-8">
                      <div class="p-6 md:p-8">

                        <div class="flex flex-col md:flex-row md:items-center md:justify-between">
                            <div class="mb-4 md:mb-0">
                                <h2 class="text-2xl font-bold text-white">User Management Overview</h2>
                                <p class="mt-1 text-litify-light text-opacity-90">Manage and oversee all platform users</p>
                            </div>
                            <button onclick="openModal('addUserModal')" class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-litify-primary bg-white hover:bg-gray-50">
                                <i class="fas fa-user-plus mr-2"></i> Add New User
                            </button>
                        </div>
                    </div>
                </div>

                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-xl font-semibold text-litify-dark">All Users (<?= number_format($totalUsers) ?>)</h2>
                    <div class="relative inline-block text-left">
                        <div>
                            <button type="button" class="inline-flex justify-center w-full rounded-md border border-gray-300 shadow-sm px-4 py-2 bg-white text-sm font-medium text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-litify-primary" id="options-menu" aria-haspopup="true" aria-expanded="true">
                                Filter: <?= ucfirst($filterStatus) ?>
                                <svg class="-mr-1 ml-2 h-5 w-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                    <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                </svg>
                            </button>
                        </div>
                        <div class="origin-top-right absolute right-0 mt-2 w-56 rounded-md shadow-lg bg-white ring-1 ring-black ring-opacity-5 hidden" role="menu" aria-orientation="vertical" aria-labelledby="options-menu" id="filter-dropdown">
                            <div class="py-1" role="none">
                                <a href="?filter=all" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 hover:text-gray-900" role="menuitem">All Users</a>
                                <a href="?filter=pending" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 hover:text-gray-900" role="menuitem">Pending Approvals</a>
                                <a href="?filter=approved" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 hover:text-gray-900" role="menuitem">Approved Users</a>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Message Box for displaying success or error messages -->
                <div id="messageBox" class="hidden mb-4 p-4 rounded text-sm"></div>

                <!-- Users Table -->
                <div class="bg-white rounded-xl shadow-sm overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">User</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Role</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Subscription</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Location</th>
                                <th scope="col" class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php if (!empty($users)): ?>
                                <?php foreach ($users as $user): ?>
                                    <tr class="hover:bg-gray-50 transition duration-150 ease-in-out">
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="flex items-center">
                                                <div class="flex-shrink-0 h-10 w-10">
                                                    <img class="h-10 w-10 rounded-full"
                                                        src="https://placehold.co/100x100/d1d5db/4b5563?text=<?= substr(htmlspecialchars($user['name']), 0, 1) ?>"
                                                        alt="User avatar">
                                                </div>
                                                <div class="ml-4">
                                                    <div class="text-sm font-medium text-litify-dark"><?= htmlspecialchars($user['name']) ?></div>
                                                    <div class="text-sm text-gray-500"><?= htmlspecialchars($user['email']) ?></div>
                                                    <?php if (!empty($user['business_name'])): ?>
                                                        <div class="text-xs text-gray-400">Business: <?= htmlspecialchars($user['business_name']) ?></div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-blue-100 text-blue-800">
                                                <?= htmlspecialchars(ucfirst($user['role'])) ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full <?= getStatusColorClass($user['verified']) ?>">
                                                <?= $user['verified'] == 1 ? 'Approved' : 'Pending' ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <?php if ($user['role'] === 'subadmin'): ?>
                                                <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full <?= getSubscriptionStatusClass($user['subscription_status']) ?>">
                                                    <?= htmlspecialchars(ucfirst($user['subscription_status'])) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="text-gray-400 text-xs">N/A</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                            <?= htmlspecialchars($user['location'] ?: 'Not provided') ?>
                                            <?php if ($user['role'] === 'subadmin' && !empty($user['category_name'])): ?>
                                                <div class="text-xs text-gray-400">(Category: <?= htmlspecialchars($user['category_name']) ?>)</div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                            <button onclick="openEditUserModal(<?= htmlspecialchars(json_encode($user)) ?>)" class="text-litify-primary hover:text-litify-secondary mr-3">Edit</button>
                                            <?php if ($user['role'] === 'subadmin' && $user['verified'] == 0): ?>
                                                <button onclick="openVerifyUserModal('<?= $user['id'] ?>', 'approve', '<?= htmlspecialchars($user['name']) ?>')" class="text-green-600 hover:text-green-800 mr-3">Verify</button>
                                            <?php elseif ($user['role'] === 'subadmin' && $user['verified'] == 1): ?>
                                                <button onclick="openVerifyUserModal('<?= $user['id'] ?>', 'unapprove', '<?= htmlspecialchars($user['name']) ?>')" class="text-yellow-600 hover:text-yellow-800 mr-3">Unapprove</button>
                                            <?php endif; ?>
                                            <button onclick="openDeleteUserModal('<?= $user['id'] ?>', '<?= htmlspecialchars($user['name']) ?>')" class="text-red-600 hover:text-red-800">Delete</button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="6" class="px-6 py-4 whitespace-nowrap text-center text-gray-500">No users found matching the criteria.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination -->
                <div class="flex justify-between items-center mt-6">
                    <span class="text-sm text-gray-700">
                        Showing <span class="font-medium"><?= $offset + 1 ?></span> to <span class="font-medium"><?= min($offset + $itemsPerPage, $totalUsers) ?></span> of <span class="font-medium"><?= number_format($totalUsers) ?></span> results
                    </span>
                    <nav class="relative z-0 inline-flex rounded-md shadow-sm -space-x-px" aria-label="Pagination">
                        <a href="?page=<?= max(1, $currentPage - 1) ?>&filter=<?= htmlspecialchars($filterStatus) ?>" class="relative inline-flex items-center px-2 py-2 rounded-l-md border border-gray-300 bg-white text-sm font-medium text-gray-500 hover:bg-gray-50">
                            <span class="sr-only">Previous</span>
                            <i class="fas fa-chevron-left h-5 w-5"></i>
                        </a>
                        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                            <a href="?page=<?= $i ?>&filter=<?= htmlspecialchars($filterStatus) ?>" class="relative inline-flex items-center px-4 py-2 border border-gray-300 text-sm font-medium <?= $i === $currentPage ? 'bg-litify-primary text-white z-10' : 'bg-white text-gray-700 hover:bg-gray-50' ?>">
                                <?= $i ?>
                            </a>
                        <?php endfor; ?>
                        <a href="?page=<?= min($totalPages, $currentPage + 1) ?>&filter=<?= htmlspecialchars($filterStatus) ?>" class="relative inline-flex items-center px-2 py-2 rounded-r-md border border-gray-300 bg-white text-sm font-medium text-gray-500 hover:bg-gray-50">
                            <span class="sr-only">Next</span>
                            <i class="fas fa-chevron-right h-5 w-5"></i>
                        </a>
                    </nav>
                </div>
            </main>
        </div>

        <!-- Floating Action Button (Optional, for general settings shortcut) -->
        <div class="fixed bottom-6 right-6 z-30">
            <a href="settings.php" class="floating-btn p-5 bg-litify-primary text-white rounded-full shadow-lg hover:bg-litify-secondary">
                <i class="fas fa-cog text-xl"></i>
            </a>
        </div>

        <!-- Modals -->

        <!-- Add User Modal -->
        <div id="addUserModal" class="modal hidden">
            <div class="modal-content">
                <div class="flex justify-between items-center border-b pb-3 mb-4">
                    <h3 class="text-lg font-semibold text-litify-dark">Add New User</h3>
                    <button onclick="closeModal('addUserModal')" class="text-gray-400 hover:text-gray-600">&times;</button>
                </div>
                <div id="addUserMessageBox" class="hidden mb-4 p-3 rounded text-sm"></div>
                <form id="addUserForm">
                    <div class="mb-4">
                        <label for="add_name" class="block text-sm font-medium text-gray-700">Full Name <span class="text-red-500">*</span></label>
                        <input type="text" id="add_name" name="name" required class="mt-1 form-input-field">
                    </div>
                    <div class="mb-4">
                        <label for="add_email" class="block text-sm font-medium text-gray-700">Email <span class="text-red-500">*</span></label>
                        <input type="email" id="add_email" name="email" required class="mt-1 form-input-field">
                    </div>
                    <div class="mb-4">
                        <label for="add_password" class="block text-sm font-medium text-gray-700">Password <span class="text-red-500">*</span></label>
                        <input type="password" id="add_password" name="password" required class="mt-1 form-input-field">
                    </div>
                    <div class="mb-4">
                        <label for="add_role" class="block text-sm font-medium text-gray-700">Role</label>
                        <select id="add_role" name="role" class="mt-1 form-input-field">
                            <option value="user">Normal User</option>
                            <option value="subadmin">Sub-Admin</option>
                            <option value="superadmin">Superadmin</option>
                        </select>
                    </div>
                    <div id="add_subadmin_fields" class="hidden">
                        <div class="mb-4">
                            <label for="add_business_name" class="block text-sm font-medium text-gray-700">Business Name</label>
                            <input type="text" id="add_business_name" name="business_name" class="mt-1 form-input-field">
                        </div>
                        <div class="mb-4">
                            <label for="add_category_id" class="block text-sm font-medium text-gray-700">Assigned Category</label>
                            <select id="add_category_id" name="category_id" class="mt-1 form-input-field">
                                <option value="">Select Category</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= htmlspecialchars($cat['id']) ?>"><?= htmlspecialchars($cat['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label for="add_phone" class="block text-sm font-medium text-gray-700">Phone</label>
                            <input type="text" id="add_phone" name="phone" class="mt-1 form-input-field">
                        </div>
                        <div class="mb-4">
                            <label for="add_location" class="block text-sm font-medium text-gray-700">Location</label>
                            <input type="text" id="add_location" name="location" class="mt-1 form-input-field">
                        </div>
                        <div class="mb-4">
                            <label for="add_security_question" class="block text-sm font-medium text-gray-700">Security Question</label>
                            <input type="text" id="add_security_question" name="security_question" class="mt-1 form-input-field">
                        </div>
                        <div class="mb-4">
                            <label for="add_security_answer" class="block text-sm font-medium text-gray-700">Security Answer</label>
                            <input type="text" id="add_security_answer" name="security_answer" class="mt-1 form-input-field">
                        </div>
                    </div>
                    <div class="flex justify-end pt-4">
                        <button type="button" onclick="closeModal('addUserModal')" class="px-4 py-2 mr-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50">Cancel</button>
                        <button type="submit" class="px-4 py-2 border border-transparent rounded-md shadow-sm text-white bg-litify-primary hover:bg-litify-secondary">Add User</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Edit User Modal -->
        <div id="editUserModal" class="modal hidden">
            <div class="modal-content">
                <div class="flex justify-between items-center border-b pb-3 mb-4">
                    <h3 class="text-lg font-semibold text-litify-dark">Edit User Details</h3>
                    <button onclick="closeModal('editUserModal')" class="text-gray-400 hover:text-gray-600">&times;</button>
                </div>
                <div id="editUserMessageBox" class="hidden mb-4 p-3 rounded text-sm"></div>
                <form id="editUserForm">
                    <input type="hidden" id="edit_user_id" name="userId">
                    <div class="mb-4">
                        <label for="edit_name" class="block text-sm font-medium text-gray-700">Full Name <span class="text-red-500">*</span></label>
                        <input type="text" id="edit_name" name="name" required class="mt-1 form-input-field">
                    </div>
                    <div class="mb-4">
                        <label for="edit_email" class="block text-sm font-medium text-gray-700">Email <span class="text-red-500">*</span></label>
                        <input type="email" id="edit_email" name="email" required class="mt-1 form-input-field">
                    </div>
                    <div class="mb-4">
                        <label for="edit_password" class="block text-sm font-medium text-gray-700">New Password (leave blank to keep current)</label>
                        <input type="password" id="edit_password" name="password" class="mt-1 form-input-field">
                    </div>
                    <div class="mb-4">
                        <label for="edit_role" class="block text-sm font-medium text-gray-700">Role</label>
                        <select id="edit_role" name="role" class="mt-1 form-input-field">
                            <option value="user">Normal User</option>
                            <option value="subadmin">Sub-Admin</option>
                            <option value="superadmin">Superadmin</option>
                        </select>
                    </div>
                    <div class="mb-4">
                        <label for="edit_verified" class="block text-sm font-medium text-gray-700">Account Status</label>
                        <select id="edit_verified" name="verified" class="mt-1 form-input-field">
                            <option value="0">Pending</option>
                            <option value="1">Approved</option>
                        </select>
                    </div>
                    <div id="edit_subadmin_fields" class="hidden">
                        <div class="mb-4">
                            <label for="edit_business_name" class="block text-sm font-medium text-gray-700">Business Name</label>
                            <input type="text" id="edit_business_name" name="business_name" class="mt-1 form-input-field">
                        </div>
                        <div class="mb-4">
                            <label for="edit_category_id" class="block text-sm font-medium text-gray-700">Assigned Category</label>
                            <select id="edit_category_id" name="category_id" class="mt-1 form-input-field">
                                <option value="">Select Category</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= htmlspecialchars($cat['id']) ?>"><?= htmlspecialchars($cat['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label for="edit_phone" class="block text-sm font-medium text-gray-700">Phone</label>
                            <input type="text" id="edit_phone" name="phone" class="mt-1 form-input-field">
                        </div>
                        <div class="mb-4">
                            <label for="edit_location" class="block text-sm font-medium text-gray-700">Location</label>
                            <input type="text" id="edit_location" name="location" class="mt-1 form-input-field">
                        </div>
                        <div class="mb-4">
                            <label for="edit_subscription_status" class="block text-sm font-medium text-gray-700">Subscription Status</label>
                            <select id="edit_subscription_status" name="subscription_status" class="mt-1 form-input-field">
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                                <option value="pending">Pending</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label for="edit_security_question" class="block text-sm font-medium text-gray-700">Security Question</label>
                            <input type="text" id="edit_security_question" name="security_question" class="mt-1 form-input-field">
                        </div>
                        <div class="mb-4">
                            <label for="edit_security_answer" class="block text-sm font-medium text-gray-700">New Security Answer (leave blank to keep current)</label>
                            <input type="text" id="edit_security_answer" name="security_answer" class="mt-1 form-input-field">
                        </div>
                    </div>
                    <div class="flex justify-end pt-4">
                        <button type="button" onclick="closeModal('editUserModal')" class="px-4 py-2 mr-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50">Cancel</button>
                        <button type="submit" class="px-4 py-2 border border-transparent rounded-md shadow-sm text-white bg-litify-primary hover:bg-litify-secondary">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Delete Confirmation Modal -->
        <div id="deleteUserModal" class="modal hidden">
            <div class="modal-content max-w-md">
                <div class="flex justify-between items-center border-b pb-3 mb-4">
                    <h3 class="text-lg font-semibold text-litify-dark">Confirm Deletion</h3>
                    <button onclick="closeModal('deleteUserModal')" class="text-gray-400 hover:text-gray-600">&times;</button>
                </div>
                <div id="deleteUserMessageBox" class="hidden mb-4 p-3 rounded text-sm"></div>
                <p class="text-gray-700 mb-6">Are you sure you want to delete user <strong id="deleteUserName"></strong>? This action cannot be undone.</p>
                <input type="hidden" id="confirm_delete_user_id">
                <div class="flex justify-end pt-4">
                    <button type="button" onclick="closeModal('deleteUserModal')" class="px-4 py-2 mr-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="button" onclick="confirmDeleteUser()" class="px-4 py-2 border border-transparent rounded-md shadow-sm text-white bg-red-600 hover:bg-red-700">Delete</button>
                </div>
            </div>
        </div>

        <!-- Verify User Modal -->
        <div id="verifyUserModal" class="modal hidden">
            <div class="modal-content max-w-md">
                <div class="flex justify-between items-center border-b pb-3 mb-4">
                    <h3 class="text-lg font-semibold text-litify-dark">Verify User</h3>
                    <button onclick="closeModal('verifyUserModal')" class="text-gray-400 hover:text-gray-600">&times;</button>
                </div>
                <div id="verifyUserMessageBox" class="hidden mb-4 p-3 rounded text-sm"></div>
                <p class="text-gray-700 mb-6" id="verifyUserMessage"></p>
                <input type="hidden" id="confirm_verify_user_id">
                <input type="hidden" id="confirm_verify_action_type">
                <div class="flex justify-end pt-4">
                    <button type="button" onclick="closeModal('verifyUserModal')" class="px-4 py-2 mr-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="button" onclick="confirmVerifyUser()" class="px-4 py-2 border border-transparent rounded-md shadow-sm text-white bg-litify-accent hover:bg-green-700">Confirm</button>
                </div>
            </div>
        </div>


        <script>
            // --- Sidebar & Overlay Toggles (copied from Dashboard) ---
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

            window.addEventListener('resize', () => {
                if (window.innerWidth >= 768) {
                    sidebar.classList.remove('sidebar-open');
                    const currentOverlay = document.getElementById('overlay');
                    if (currentOverlay) {
                        currentOverlay.classList.remove('overlay-open');
                    }
                }
            });

            // --- Filter Dropdown Toggle ---
            document.getElementById('options-menu').addEventListener('click', function() {
                document.getElementById('filter-dropdown').classList.toggle('hidden');
            });
            // Close dropdown if clicked outside
            window.addEventListener('click', function(event) {
                if (!event.target.matches('#options-menu') && !event.target.closest('#options-menu')) {
                    const dropdown = document.getElementById('filter-dropdown');
                    if (!dropdown.classList.contains('hidden')) {
                        dropdown.classList.add('hidden');
                    }
                }
            });

            // --- Global Message Box Function ---
            function showMessage(messageBoxId, type, messages) {
                const messageBox = document.getElementById(messageBoxId);
                messageBox.classList.remove('hidden', 'bg-red-100', 'text-red-700', 'bg-green-100', 'text-green-700', 'bg-blue-100', 'text-blue-700');
                messageBox.innerHTML = ''; // Clear previous content

                if (type === 'success') {
                    messageBox.classList.add('bg-green-100', 'text-green-700');
                    messageBox.innerHTML = `<p>${messages}</p>`;
                } else if (type === 'error') {
                    messageBox.classList.add('bg-red-100', 'text-red-700');
                    const ul = document.createElement('ul');
                    ul.classList.add('list-disc', 'pl-5');
                    if (Array.isArray(messages)) {
                        messages.forEach(msg => {
                            const li = document.createElement('li');
                            li.textContent = msg;
                            ul.appendChild(li);
                        });
                    } else {
                        const li = document.createElement('li');
                        li.textContent = messages;
                        ul.appendChild(li);
                    }
                    messageBox.appendChild(ul);
                } else if (type === 'info') {
                    messageBox.classList.add('bg-blue-100', 'text-blue-700');
                    messageBox.innerHTML = `<p>${messages}</p>`;
                }
                messageBox.classList.remove('hidden');
                // For main message box, scroll to view. For modals, don't auto-scroll outside.
                if (messageBoxId === 'messageBox') {
                    messageBox.scrollIntoView({
                        behavior: 'smooth',
                        block: 'start'
                    });
                }
            }

            // --- Modal Functions ---
            function openModal(modalId) {
                document.getElementById(modalId).classList.remove('hidden');
                document.body.classList.add('overflow-hidden'); // Prevent body scroll
                // Hide any previous message in the modal
                const messageBox = document.getElementById(modalId.replace('Modal', 'MessageBox'));
                if (messageBox) messageBox.classList.add('hidden');
            }

            function closeModal(modalId) {
                document.getElementById(modalId).classList.add('hidden');
                document.body.classList.remove('overflow-hidden'); // Allow body scroll
            }

            // --- Add User Logic ---
            document.getElementById('add_role').addEventListener('change', function() {
                const subadminFields = document.getElementById('add_subadmin_fields');
                if (this.value === 'subadmin') {
                    subadminFields.classList.remove('hidden');
                    // Make category_id required only if subadmin
                    document.getElementById('add_category_id').setAttribute('required', 'required');
                } else {
                    subadminFields.classList.add('hidden');
                    // Remove required attribute if not subadmin
                    document.getElementById('add_category_id').removeAttribute('required');
                }
            });

            document.getElementById('addUserForm').addEventListener('submit', function(e) {
                e.preventDefault();
                const formData = new FormData(this);
                formData.append('action', 'addUser');

                showMessage('addUserMessageBox', 'info', 'Adding user...');

                fetch('verify_users.php', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            showMessage('addUserMessageBox', 'success', data.message);
                            this.reset();
                            document.getElementById('add_subadmin_fields').classList.add('hidden'); // Hide fields after reset
                            // Optionally close modal after a short delay
                            setTimeout(() => {
                                closeModal('addUserModal');
                                location.reload(); // Reload page to show new user
                            }, 1500);
                        } else {
                            showMessage('addUserMessageBox', 'error', data.message);
                        }
                    })
                    .catch(error => {
                        console.error('Error adding user:', error);
                        showMessage('addUserMessageBox', 'error', 'An unexpected error occurred.');
                    });
            });

            // --- Edit User Logic ---
            function openEditUserModal(user) {
                document.getElementById('edit_user_id').value = user.id;
                document.getElementById('edit_name').value = user.name;
                document.getElementById('edit_email').value = user.email;
                document.getElementById('edit_role').value = user.role;
                document.getElementById('edit_verified').value = user.verified;
                document.getElementById('edit_business_name').value = user.business_name;
                document.getElementById('edit_category_id').value = user.category_id || '';
                document.getElementById('edit_phone').value = user.phone;
                document.getElementById('edit_location').value = user.location;
                document.getElementById('edit_subscription_status').value = user.subscription_status;
                // Populate security question and answer (though answer won't be visible/editable for security)
                document.getElementById('edit_security_question').value = user.security_question || '';


                // Show/hide subadmin specific fields
                const editSubadminFields = document.getElementById('edit_subadmin_fields');
                if (user.role === 'subadmin') {
                    editSubadminFields.classList.remove('hidden');
                } else {
                    editSubadminFields.classList.add('hidden');
                }

                openModal('editUserModal');
            }

            document.getElementById('edit_role').addEventListener('change', function() {
                const editSubadminFields = document.getElementById('edit_subadmin_fields');
                if (this.value === 'subadmin') {
                    editSubadminFields.classList.remove('hidden');
                    // Make category_id required only if subadmin
                    document.getElementById('edit_category_id').setAttribute('required', 'required');
                } else {
                    editSubadminFields.classList.add('hidden');
                    // Clear subadmin-specific fields if changing role away from subadmin
                    document.getElementById('edit_business_name').value = '';
                    document.getElementById('edit_category_id').value = '';
                    document.getElementById('edit_phone').value = '';
                    document.getElementById('edit_location').value = '';
                    document.getElementById('edit_subscription_status').value = 'inactive';
                    // Also clear security fields if no longer subadmin
                    document.getElementById('edit_security_question').value = '';
                    document.getElementById('edit_security_answer').value = '';
                    // Remove required attribute if not subadmin
                    document.getElementById('edit_category_id').removeAttribute('required');
                }
            });


            document.getElementById('editUserForm').addEventListener('submit', function(e) {
                e.preventDefault();
                const formData = new FormData(this);
                formData.append('action', 'editUser');

                // Add security_question and security_answer to formData if present
                const securityQuestion = document.getElementById('edit_security_question').value;
                const securityAnswer = document.getElementById('edit_security_answer').value;
                if (securityQuestion) {
                    formData.append('security_question', securityQuestion);
                }
                if (securityAnswer) {
                    // IMPORTANT: Hash the new security answer before sending
                    formData.append('security_answer', securityAnswer); // This will be hashed in PHP
                }

                showMessage('editUserMessageBox', 'info', 'Saving changes...');

                fetch('verify_users.php', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            showMessage('editUserMessageBox', 'success', data.message);
                            setTimeout(() => {
                                closeModal('editUserModal');
                                location.reload(); // Reload to reflect changes
                            }, 1500);
                        } else {
                            showMessage('editUserMessageBox', 'error', data.message);
                        }
                    })
                    .catch(error => {
                        console.error('Error editing user:', error);
                        showMessage('editUserMessageBox', 'error', 'An unexpected error occurred.');
                    });
            });

            // --- Delete User Logic ---
            function openDeleteUserModal(userId, userName) {
                document.getElementById('confirm_delete_user_id').value = userId;
                document.getElementById('deleteUserName').textContent = userName;
                openModal('deleteUserModal');
            }

            function confirmDeleteUser() {
                const userId = document.getElementById('confirm_delete_user_id').value;
                const formData = new FormData();
                formData.append('action', 'deleteUser');
                formData.append('userId', userId);

                showMessage('deleteUserMessageBox', 'info', 'Deleting user...');

                fetch('verify_users.php', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            showMessage('deleteUserMessageBox', 'success', data.message);
                            setTimeout(() => {
                                closeModal('deleteUserModal');
                                location.reload(); // Reload page to reflect deletion
                            }, 1500);
                        } else {
                            showMessage('deleteUserMessageBox', 'error', data.message);
                        }
                    })
                    .catch(error => {
                        console.error('Error deleting user:', error);
                        showMessage('deleteUserMessageBox', 'error', 'An unexpected error occurred.');
                    });
            }

            // --- Verify User Logic ---
            function openVerifyUserModal(userId, actionType, userName) {
                document.getElementById('confirm_verify_user_id').value = userId;
                document.getElementById('confirm_verify_action_type').value = actionType;
                const messageEl = document.getElementById('verifyUserMessage');
                if (actionType === 'approve') {
                    messageEl.innerHTML = `Are you sure you want to <strong>APPROVE</strong> ${userName}'s account? This will activate their sub-admin privileges.`;
                } else { // 'unapprove' or 'reject'
                    messageEl.innerHTML = `Are you sure you want to <strong>UNAPPROVE</strong> ${userName}'s account? This will revert their status to pending.`;
                }
                openModal('verifyUserModal');
            }

            function confirmVerifyUser() {
                const userId = document.getElementById('confirm_verify_user_id').value;
                const actionType = document.getElementById('confirm_verify_action_type').value; // 'approve' or 'unapprove'
                const formData = new FormData();
                formData.append('action', 'verifyUser');
                formData.append('userId', userId);
                formData.append('status', actionType); // Send 'approve' or 'unapprove'

                showMessage('verifyUserMessageBox', 'info', 'Updating verification status...');

                fetch('verify_users.php', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            showMessage('verifyUserMessageBox', 'success', data.message);
                            setTimeout(() => {
                                closeModal('verifyUserModal');
                                location.reload(); // Reload page to reflect changes
                            }, 1500);
                        } else {
                            showMessage('verifyUserMessageBox', 'error', data.message);
                        }
                    })
                    .catch(error => {
                        console.error('Error verifying user:', error);
                        showMessage('verifyUserMessageBox', 'error', 'An unexpected error occurred.');
                    });
            }
        </script>
</body>

</html>