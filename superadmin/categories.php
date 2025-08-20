<?php
// file: superadmin/categories.php
// This page allows Superadmin users to manage content categories (add, edit, delete).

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

// --- Initialize variables for sidebar badges (fetched from DB) ---
$pendingApprovalsCount = 0;
$unreadMessages = 0;

try {
    // Fetch count of pending sub-admin approvals for sidebar badge
    $stmt = $pdo->query("SELECT COUNT(id) AS pending_approvals FROM users WHERE role = 'subadmin' AND verified = 0");
    $pendingApprovalsCount = $stmt->fetch(PDO::FETCH_ASSOC)['pending_approvals'];

    // Fetch count of unread messages for Superadmin (assuming Superadmin can receive messages)
    $stmt = $pdo->prepare("SELECT COUNT(id) AS unread_messages FROM messages WHERE recipient_id = ? AND is_read = 0");
    $stmt->execute([$superadminId]);
    $unreadMessages = $stmt->fetch(PDO::FETCH_ASSOC)['unread_messages'];

    // Fetch all categories for display
    $categories = $pdo->query("SELECT id, name, slug, description, created_at FROM categories ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log("Categories Management DB error: " . $e->getMessage());
    echo "<div class='text-center p-4 bg-red-100 text-red-700'>A database error occurred. Please try again later.</div>";
    exit;
}

// Helper function to generate a URL-friendly slug
function generateSlug($string) {
    $string = strtolower($string);
    $string = preg_replace('/[^a-z0-9-]+/', '-', $string); // Replace non-alphanumeric with hyphen
    $string = trim($string, '-'); // Trim hyphens from start/end
    return $string;
}

// AJAX handler for category actions (add, edit, delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
    $action = $_POST['action'] ?? '';
    $response = ['success' => false, 'message' => ''];

    try {
        if ($action === 'addCategory') {
            $name = trim($_POST['name'] ?? '');
            $description = trim($_POST['description'] ?? NULL);
            $slug = generateSlug($name); // Auto-generate slug

            if (empty($name)) {
                $response['message'] = "Category name is required.";
            } else {
                // Check if slug already exists to ensure uniqueness
                $stmt = $pdo->prepare("SELECT id FROM categories WHERE slug = ?");
                $stmt->execute([$slug]);
                if ($stmt->rowCount() > 0) {
                    // If slug exists, try appending a number
                    $counter = 1;
                    $originalSlug = $slug;
                    do {
                        $slug = $originalSlug . '-' . $counter++;
                        $stmt->execute([$slug]);
                    } while ($stmt->rowCount() > 0);
                }

                $stmt = $pdo->prepare("INSERT INTO categories (id, name, slug, description, created_at) VALUES (UUID(), ?, ?, ?, NOW())");
                $stmt->execute([$name, $slug, $description]);
                if ($stmt->rowCount() > 0) {
                    $response['success'] = true;
                    $response['message'] = "Category added successfully!";
                } else {
                    $response['message'] = "Failed to add category.";
                }
            }
        } elseif ($action === 'editCategory') {
            $categoryId = $_POST['categoryId'] ?? '';
            $name = trim($_POST['name'] ?? '');
            $description = trim($_POST['description'] ?? NULL);
            $slug = generateSlug($name); // Re-generate slug based on new name

            if (empty($name)) {
                $response['message'] = "Category name is required.";
            } else {
                // Check if new slug conflicts with existing slugs (excluding current category's own slug)
                $stmt = $pdo->prepare("SELECT id FROM categories WHERE slug = ? AND id != ?");
                $stmt->execute([$slug, $categoryId]);
                if ($stmt->rowCount() > 0) {
                    // If conflict, try appending a number
                    $counter = 1;
                    $originalSlug = $slug;
                    do {
                        $slug = $originalSlug . '-' . $counter++;
                        $stmt->execute([$slug, $categoryId]);
                    } while ($stmt->rowCount() > 0);
                }

                $stmt = $pdo->prepare("UPDATE categories SET name = ?, slug = ?, description = ? WHERE id = ?");
                $stmt->execute([$name, $slug, $description, $categoryId]);
                if ($stmt->rowCount() > 0) {
                    $response['success'] = true;
                    $response['message'] = "Category updated successfully!";
                } else {
                    $response['message'] = "Failed to update category. No changes made or category not found.";
                }
            }
        } elseif ($action === 'deleteCategory') {
            $categoryId = $_POST['categoryId'] ?? '';
            $stmt = $pdo->prepare("DELETE FROM categories WHERE id = ?");
            $stmt->execute([$categoryId]);
            if ($stmt->rowCount() > 0) {
                $response['success'] = true;
                $response['message'] = "Category deleted successfully.";
            } else {
                $response['message'] = "Failed to delete category. Category not found.";
            }
        } else {
            $response['message'] = "Invalid action.";
        }
    } catch (PDOException $e) {
        error_log("Category Management AJAX error: " . $e->getMessage());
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
    <title>Category Management | Litify Superadmin</title>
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
        
        body {
            font-family: 'Inter', sans-serif;
            background-color: #f8fafc; /* Tailwind's bg-litify-light */
            display: flex; /* Use flexbox for main layout */
            min-height: 100vh; /* Ensure body takes full viewport height */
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
                box-shadow: 0 0 0 0 rgba(79, 70, 229, 0.7); /* litify-primary with opacity */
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
                flex-direction: column; /* Stack sidebar and content vertically on mobile */
            }
            .sidebar {
                transform: translateX(-100%); /* Hidden by default on mobile screens */
                z-index: 50; /* Ensures sidebar is above other content when open */
                position: fixed; /* Keep it fixed off-screen */
                height: 100vh;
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
            .main-content-wrapper { /* Adjust wrapper for mobile to prevent overflow */
                margin-left: 0;
                width: 100%;
            }
            .main-scrollable-content {
                /* padding-top: 4rem; // This is now handled by mt-20 */
            }
        }

        /* Desktop specific overrides for fixed sidebar and header */
        @media (min-width: 768px) {
            .sidebar {
                position: fixed; /* Make sidebar fixed on desktop */
                height: 100vh;   /* Make sidebar take full viewport height */
                overflow-y: auto; /* Allow sidebar content to scroll independently if it overflows */
            }

            .main-content-wrapper {
                margin-left: 16rem; /* Equivalent to w-64 for the sidebar */
                flex-grow: 1; /* Allow it to take remaining width */
                display: flex;
                flex-direction: column;
                min-height: 100vh; /* Ensure it also takes full height */
                position: relative; /* FIX: Added for z-index to work */
                z-index: 1;        /* FIX: Added to ensure it's above other default layers */
            }

            .desktop-header {
                position: fixed; /* Make header fixed on desktop */
                top: 0;
                left: 16rem; /* Starts after the sidebar */
                width: calc(100% - 16rem); /* Takes remaining width */
                z-index: 30; /* Ensure header is above main content */
                padding-top: 1rem; /* Keep header consistent */
                padding-bottom: 1rem;
            }

            .main-scrollable-content {
                flex-grow: 1; /* Allow content to fill remaining space */
                overflow-y: auto; /* Make only the main content area scrollable */
                /* padding-top: 7rem; // This is now handled by md:mt-28 */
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
            width: 600px; /* Max width for larger modals */
            max-height: 90vh; /* Limit height for scrollable content */
            overflow-y: auto; /* Enable scrolling for modal content */
        }
        /* Form styling */
        .form-input-field {
            @apply block w-full rounded-md border-gray-300 shadow-sm focus:border-litify-primary focus:ring-litify-primary sm:text-sm;
        }
        textarea.form-input-field {
            @apply min-h-[5rem]; /* Adjust as needed for modals */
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
                <a href="verify_users.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-users-cog mr-3"></i>
                    <span>User Management</span>
                    <?php if ($pendingApprovalsCount > 0): ?>
                        <span class="ml-auto inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800 badge-pulse"><?= $pendingApprovalsCount ?></span>
                    <?php endif; ?>
                </a>
                <a href="categories.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                    <i class="fas fa-layer-group mr-3 text-litify-primary"></i>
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
        </header>

        <!-- Desktop Header -->
        <header class="desktop-header hidden md:block bg-white shadow-sm">
            <div class="max-w-7xl mx-auto px-6 py-4 flex items-center justify-between">
                <h1 class="text-2xl font-bold text-litify-dark">Category Management</h1>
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
         <!-- Dynamic Page Banner -->
            <div class="bg-gradient-to-r from-litify-primary to-litify-secondary rounded-xl shadow-md overflow-hidden mb-8">
                <div class="p-6 md:p-8">
                    <div class="flex flex-col md:flex-row md:items-center md:justify-between">
                        <div class="mb-4 md:mb-0">
                            <h2 class="text-2xl font-bold text-white">Category Management Overview</h2>
                            <p class="mt-1 text-litify-light text-opacity-90">Add, edit, and organize content categories</p>
                        </div>
                        <button onclick="openModal('addCategoryModal')" class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-litify-primary bg-white hover:bg-gray-50">
                            <i class="fas fa-plus mr-2"></i> Add New Category
                        </button>
                    </div>
                </div>
            </div>

            <div class="flex justify-between items-center mb-6">
                <h2 class="text-xl font-semibold text-litify-dark">All Categories (<?= number_format(count($categories)) ?>)</h2>
            </div>

            <!-- Message Box for displaying success or error messages -->
            <div id="messageBox" class="hidden mb-4 p-4 rounded text-sm"></div>

            <!-- Categories Table -->
            <div class="bg-white rounded-xl shadow-sm overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Name</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Slug</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Description</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Created At</th>
                            <th scope="col" class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (!empty($categories)): ?>
                            <?php foreach ($categories as $category): ?>
                                <tr class="hover:bg-gray-50 transition duration-150 ease-in-out">
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm font-medium text-litify-dark"><?= htmlspecialchars($category['name']) ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-gray-100 text-gray-800">
                                            <?= htmlspecialchars($category['slug']) ?>
                                        </span>
                                    </td>
                                    <td class="px-6 py-4 text-sm text-gray-500 max-w-xs truncate">
                                        <?= htmlspecialchars($category['description'] ?: 'No description provided.') ?>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                        <?= date('M d, Y', strtotime($category['created_at'])) ?>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                        <button onclick="openEditCategoryModal(<?= htmlspecialchars(json_encode($category)) ?>)" class="text-litify-primary hover:text-litify-secondary mr-3">Edit</button>
                                        <button onclick="openDeleteCategoryModal('<?= $category['id'] ?>', '<?= htmlspecialchars($category['name']) ?>')" class="text-red-600 hover:text-red-800">Delete</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="5" class="px-6 py-4 whitespace-nowrap text-center text-gray-500">No categories found.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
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

    <!-- Add Category Modal -->
    <div id="addCategoryModal" class="modal hidden">
        <div class="modal-content">
            <div class="flex justify-between items-center border-b pb-3 mb-4">
                <h3 class="text-lg font-semibold text-litify-dark">Add New Category</h3>
                <button onclick="closeModal('addCategoryModal')" class="text-gray-400 hover:text-gray-600">&times;</button>
            </div>
            <div id="addCategoryMessageBox" class="hidden mb-4 p-3 rounded text-sm"></div>
            <form id="addCategoryForm">
                <div class="mb-4">
                    <label for="add_name" class="block text-sm font-medium text-gray-700">Category Name <span class="text-red-500">*</span></label>
                    <input type="text" id="add_name" name="name" required class="mt-1 form-input-field">
                </div>
                <div class="mb-4">
                    <label for="add_description" class="block text-sm font-medium text-gray-700">Description</label>
                    <textarea id="add_description" name="description" rows="3" class="mt-1 form-input-field"></textarea>
                </div>
                <div class="flex justify-end pt-4">
                    <button type="button" onclick="closeModal('addCategoryModal')" class="px-4 py-2 mr-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="submit" class="px-4 py-2 border border-transparent rounded-md shadow-sm text-white bg-litify-primary hover:bg-litify-secondary">Add Category</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit Category Modal -->
    <div id="editCategoryModal" class="modal hidden">
        <div class="modal-content">
            <div class="flex justify-between items-center border-b pb-3 mb-4">
                <h3 class="text-lg font-semibold text-litify-dark">Edit Category</h3>
                <button onclick="closeModal('editCategoryModal')" class="text-gray-400 hover:text-gray-600">&times;</button>
            </div>
            <div id="editCategoryMessageBox" class="hidden mb-4 p-3 rounded text-sm"></div>
            <form id="editCategoryForm">
                <input type="hidden" id="edit_category_id" name="categoryId">
                <div class="mb-4">
                    <label for="edit_name" class="block text-sm font-medium text-gray-700">Category Name <span class="text-red-500">*</span></label>
                    <input type="text" id="edit_name" name="name" required class="mt-1 form-input-field">
                </div>
                <div class="mb-4">
                    <label for="edit_slug" class="block text-sm font-medium text-gray-700">Slug (Auto-generated)</label>
                    <input type="text" id="edit_slug" name="slug" class="mt-1 form-input-field bg-gray-50" readonly>
                </div>
                <div class="mb-4">
                    <label for="edit_description" class="block text-sm font-medium text-gray-700">Description</label>
                    <textarea id="edit_description" name="description" rows="3" class="mt-1 form-input-field"></textarea>
                </div>
                <div class="flex justify-end pt-4">
                    <button type="button" onclick="closeModal('editCategoryModal')" class="px-4 py-2 mr-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="submit" class="px-4 py-2 border border-transparent rounded-md shadow-sm text-white bg-litify-primary hover:bg-litify-secondary">Save Changes</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Delete Confirmation Modal -->
    <div id="deleteCategoryModal" class="modal hidden">
        <div class="modal-content max-w-md">
            <div class="flex justify-between items-center border-b pb-3 mb-4">
                <h3 class="text-lg font-semibold text-litify-dark">Confirm Deletion</h3>
                <button onclick="closeModal('deleteCategoryModal')" class="text-gray-400 hover:text-gray-600">&times;</button>
            </div>
            <div id="deleteCategoryMessageBox" class="hidden mb-4 p-3 rounded text-sm"></div>
            <p class="text-gray-700 mb-6">Are you sure you want to delete category <strong id="deleteCategoryName"></strong>? This action cannot be undone and may affect associated posts!</p>
            <input type="hidden" id="confirm_delete_category_id">
            <div class="flex justify-end pt-4">
                <button type="button" onclick="closeModal('deleteCategoryModal')" class="px-4 py-2 mr-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50">Cancel</button>
                <button type="button" onclick="confirmDeleteCategory()" class="px-4 py-2 border border-transparent rounded-md shadow-sm text-white bg-red-600 hover:bg-red-700">Delete</button>
            </div>
        </div>
    </div>


    <script>
        // --- Sidebar & Overlay Toggles ---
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
                messageBox.scrollIntoView({ behavior: 'smooth', block: 'start' });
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

        // --- Add Category Logic ---
        document.getElementById('addCategoryForm').addEventListener('submit', function(e) {
            e.preventDefault();
            const formData = new FormData(this);
            formData.append('action', 'addCategory');

            showMessage('addCategoryMessageBox', 'info', 'Adding category...');

            fetch('categories.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showMessage('addCategoryMessageBox', 'success', data.message);
                    this.reset();
                    setTimeout(() => { 
                        closeModal('addCategoryModal');
                        location.reload(); // Reload page to show new category
                    }, 1500);
                } else {
                    showMessage('addCategoryMessageBox', 'error', data.message);
                }
            })
            .catch(error => {
                console.error('Error adding category:', error);
                showMessage('addCategoryMessageBox', 'error', 'An unexpected error occurred.');
            });
        });

        // --- Edit Category Logic ---
        function openEditCategoryModal(category) {
            document.getElementById('edit_category_id').value = category.id;
            document.getElementById('edit_name').value = category.name;
            document.getElementById('edit_slug').value = category.slug; // Display slug but keep it readonly
            document.getElementById('edit_description').value = category.description;
            
            openModal('editCategoryModal');
        }
        
        document.getElementById('editCategoryForm').addEventListener('submit', function(e) {
            e.preventDefault();
            const formData = new FormData(this);
            formData.append('action', 'editCategory');

            showMessage('editCategoryMessageBox', 'info', 'Saving changes...');

            fetch('categories.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showMessage('editCategoryMessageBox', 'success', data.message);
                    setTimeout(() => {
                        closeModal('editCategoryModal');
                        location.reload(); // Reload to reflect changes
                    }, 1500);
                } else {
                    showMessage('editCategoryMessageBox', 'error', data.message);
                }
            })
            .catch(error => {
                console.error('Error editing category:', error);
                showMessage('editCategoryMessageBox', 'error', 'An unexpected error occurred.');
            });
        });

        // --- Delete Category Logic ---
        function openDeleteCategoryModal(categoryId, categoryName) {
            document.getElementById('confirm_delete_category_id').value = categoryId;
            document.getElementById('deleteCategoryName').textContent = categoryName;
            openModal('deleteCategoryModal');
        }

        function confirmDeleteCategory() {
            const categoryId = document.getElementById('confirm_delete_category_id').value;
            const formData = new FormData();
            formData.append('action', 'deleteCategory');
            formData.append('categoryId', categoryId);

            showMessage('deleteCategoryMessageBox', 'info', 'Deleting category...');

            fetch('categories.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showMessage('deleteCategoryMessageBox', 'success', data.message);
                    setTimeout(() => {
                        closeModal('deleteCategoryModal');
                        location.reload(); // Reload page to reflect deletion
                    }, 1500);
                } else {
                    showMessage('deleteCategoryMessageBox', 'error', data.message);
                }
            })
            .catch(error => {
                console.error('Error deleting category:', error);
                showMessage('deleteCategoryMessageBox', 'error', 'An unexpected error occurred.');
            });
        }
    </script>
</body>
</html>
