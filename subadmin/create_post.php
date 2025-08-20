<?php
// file: subadmin/create_post.php
// This page allows a logged-in sub-admin to create a new post with dynamic fields
// based on the selected category, using the provided normalized database schema.
session_start();

// --- Database Connection ---
// Database configuration
define('DB_SERVER', 'localhost');
define('DB_USERNAME', 'root'); // Your database username
define('DB_PASSWORD', ''); // Your database password
define('DB_NAME', 'litify_db'); // Your database name

// Create database connection
$conn = new mysqli(DB_SERVER, DB_USERNAME, DB_PASSWORD, DB_NAME);

// Check the connection
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

// Set character set to UTF-8
$conn->set_charset("utf8mb4");

// --- Helper Functions ---

/**
 * Check if a user is logged in based on session data.
 *
 * @return bool
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

/**
 * Generate a universally unique identifier (UUID).
 *
 * @return string
 */
function generateUUID() {
    // Generate 16 bytes (128 bits) of random data
    $data = openssl_random_pseudo_bytes(16);

    // Set version (4) and variant (2) bits
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40); // set version to 0100
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80); // set variant to 10

    // Format the UUID
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

// Check if user is logged in and is a sub-admin
if (!isLoggedIn() || $_SESSION['user_role'] !== 'subadmin') {
    header('Location: ../auth/login.php');
    exit;
}

$subadminId = $_SESSION['user_id'];
$subadminName = $_SESSION['user_name'];

// --- Fetch subadmin's data for the sidebar UI ---
$isVerified = 0; // Default to not verified
$businessName = '';
$unreadMessagesCount = 0; // Query 'messages' table for unread count
$totalApplicants = 0; // Query 'applications' table for count

try {
    // Fetch user details from the 'users' table based on the logged-in subadmin ID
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

// Initialize variables for user feedback messages
$successMessage = '';
$errorMessage = '';

// --- Handle Form Submission ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Sanitize and validate basic form data
    $categorySlug = filter_input(INPUT_POST, 'category', FILTER_SANITIZE_SPECIAL_CHARS);
    $title = filter_input(INPUT_POST, 'title', FILTER_SANITIZE_SPECIAL_CHARS);
    $location = filter_input(INPUT_POST, 'location', FILTER_SANITIZE_SPECIAL_CHARS);
    $description = filter_input(INPUT_POST, 'description', FILTER_SANITIZE_SPECIAL_CHARS);
    
    // Combine contact email and phone into a single string for the 'contact_info' column
    $contactEmail = filter_input(INPUT_POST, 'contact_email', FILTER_VALIDATE_EMAIL);
    $contactPhone = filter_input(INPUT_POST, 'contact_phone', FILTER_SANITIZE_SPECIAL_CHARS);
    $contactInfo = '';
    if (!empty($contactEmail)) {
        $contactInfo .= "Email: " . $contactEmail;
    }
    if (!empty($contactPhone)) {
        if (!empty($contactInfo)) {
            $contactInfo .= " | ";
        }
        $contactInfo .= "Phone: " . $contactPhone;
    }

    $status = 'available'; // Default status for new posts, can be changed later
    $featured = 0; // Default to not featured, can be set to 1 by superadmin

    // Start a database transaction to ensure all related inserts succeed or fail together
    $conn->begin_transaction();

    try {
        // Step 1: Find the category_id (UUID) from the category slug (e.g., 'jobs', 'real-estate')
        $stmt_category = $conn->prepare("SELECT id FROM categories WHERE slug = ?");
        $stmt_category->bind_param("s", $categorySlug);
        $stmt_category->execute();
        $result = $stmt_category->get_result();
        $categoryData = $result->fetch_assoc();
        
        if (!$categoryData) {
            throw new Exception("Invalid category selected. Please ensure categories exist in your database.");
        }
        $categoryId = $categoryData['id']; // Get the UUID of the selected category
        $stmt_category->close();

        // Step 2: Generate a UUID for the new post
        $newPostId = generateUUID();

        // Step 3: Insert the main post data into the 'posts' table
        // The 'posts' table uses 'category_id' (UUID) and 'contact_info' text column.
        $stmt_post = $conn->prepare("INSERT INTO posts (id, user_id, category_id, title, location, description, status, featured, contact_info) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt_post->bind_param("sssssssis", $newPostId, $subadminId, $categoryId, $title, $location, $description, $status, $featured, $contactInfo);

        if (!$stmt_post->execute()) {
            throw new Exception("Error creating main post entry: " . $stmt_post->error);
        }
        $stmt_post->close();
        
        // Step 4: Handle dynamic fields and insert into 'post_meta' table
        // This table stores key-value pairs for category-specific attributes.
        $dynamicMetaFields = [];
        if ($categorySlug === 'jobs') {
            $dynamicMetaFields['job_type'] = filter_input(INPUT_POST, 'job_type', FILTER_SANITIZE_SPECIAL_CHARS);
            $dynamicMetaFields['salary'] = filter_input(INPUT_POST, 'salary', FILTER_SANITIZE_SPECIAL_CHARS);
            $dynamicMetaFields['deadline'] = filter_input(INPUT_POST, 'deadline', FILTER_SANITIZE_SPECIAL_CHARS);
        } elseif ($categorySlug === 'real-estate') {
            $dynamicMetaFields['real_estate_price'] = filter_input(INPUT_POST, 'real_estate_price', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
            $dynamicMetaFields['real_estate_type'] = filter_input(INPUT_POST, 'real_estate_type', FILTER_SANITIZE_SPECIAL_CHARS);
            $dynamicMetaFields['bedrooms'] = filter_input(INPUT_POST, 'bedrooms', FILTER_VALIDATE_INT);
            $dynamicMetaFields['bathrooms'] = filter_input(INPUT_POST, 'bathrooms', FILTER_VALIDATE_INT);
            $dynamicMetaFields['sqft'] = filter_input(INPUT_POST, 'sqft', FILTER_VALIDATE_INT);
            $dynamicMetaFields['area'] = filter_input(INPUT_POST, 'area', FILTER_SANITIZE_SPECIAL_CHARS); // Store area as string
        } elseif ($categorySlug === 'products') {
            $dynamicMetaFields['product_price'] = filter_input(INPUT_POST, 'product_price', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
            $dynamicMetaFields['product_condition'] = filter_input(INPUT_POST, 'product_condition', FILTER_SANITIZE_SPECIAL_CHARS);
        }

        // Insert each dynamic field as a separate row in the 'post_meta' table
        if (!empty($dynamicMetaFields)) {
            $stmt_meta = $conn->prepare("INSERT INTO post_meta (id, post_id, meta_key, meta_value) VALUES (?, ?, ?, ?)");
            foreach ($dynamicMetaFields as $key => $value) {
                if ($value !== null && $value !== '') { // Only insert meta data if a value exists
                    $newMetaId = generateUUID(); // Generate UUID for each meta entry
                    // Convert non-string values (like int for bedrooms/bathrooms/sqft) to string
                    $stringValue = is_array($value) ? json_encode($value) : (string)$value;
                    $stmt_meta->bind_param("ssss", $newMetaId, $newPostId, $key, $stringValue);
                    if (!$stmt_meta->execute()) {
                        throw new Exception("Error inserting meta data for '$key': " . $stmt_meta->error);
                    }
                }
            }
            $stmt_meta->close();
        }
        
        // Step 5: Handle image uploads and insert into 'media' table
        // All uploaded images will be stored here, linked to the new post's ID.
        $uploadDir = '../uploads/posts/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        if (isset($_FILES['images']) && !empty($_FILES['images']['name'][0])) {
            $stmt_media = $conn->prepare("INSERT INTO media (id, post_id, file_path, file_type) VALUES (?, ?, ?, ?)");
            foreach ($_FILES['images']['tmp_name'] as $key => $tmpName) {
                // Ensure there's no upload error for the current file
                if ($_FILES['images']['error'][$key] === UPLOAD_ERR_OK) {
                    $fileType = mime_content_type($tmpName); // Get actual MIME type (e.g., 'image/jpeg')
                    $originalFileName = basename($_FILES['images']['name'][$key]);
                    $extension = pathinfo($originalFileName, PATHINFO_EXTENSION);
                    $newMediaFileName = generateUUID() . '.' . $extension; // Generate a unique filename (UUID based)
                    $uploadFile = $uploadDir . $newMediaFileName; // Full path to save the file

                    // Basic file type validation for images (ensure it's an image)
                    $allowedImageTypes = ['image/jpeg', 'image/png', 'image/gif'];
                    if (!in_array($fileType, $allowedImageTypes)) {
                        error_log("Attempted to upload disallowed file type: " . $fileType);
                        continue; // Skip this file, but you might want to show a user-facing error
                    }

                    if (move_uploaded_file($tmpName, $uploadFile)) {
                        $newMediaId = generateUUID(); // Generate UUID for each media entry
                        $dbFilePath = 'uploads/posts/' . $newMediaFileName; // Path to store in database
                        $stmt_media->bind_param("ssss", $newMediaId, $newPostId, $dbFilePath, $fileType);
                        if (!$stmt_media->execute()) {
                            throw new Exception("Error inserting media data: " . $stmt_media->error);
                        }
                    } else {
                        throw new Exception("Failed to move uploaded file: " . $originalFileName);
                    }
                } else {
                    // Handle specific upload errors (e.g., file too large, partial upload)
                    $errorCode = $_FILES['images']['error'][$key];
                    $errorMsg = 'Unknown upload error.';
                    switch ($errorCode) {
                        case UPLOAD_ERR_INI_SIZE:
                        case UPLOAD_ERR_FORM_SIZE:
                            $errorMsg = 'Uploaded file is too large.';
                            break;
                        case UPLOAD_ERR_PARTIAL:
                            $errorMsg = 'File upload was incomplete.';
                            break;
                        case UPLOAD_ERR_NO_FILE:
                            $errorMsg = 'No file was uploaded.';
                            break;
                        case UPLOAD_ERR_NO_TMP_DIR:
                            $errorMsg = 'Missing temporary folder for uploads.';
                            break;
                        case UPLOAD_ERR_CANT_WRITE:
                            $errorMsg = 'Failed to write file to disk.';
                            break;
                        case UPLOAD_ERR_EXTENSION:
                            $errorMsg = 'A PHP extension stopped the file upload.';
                            break;
                    }
                    error_log("File upload error for " . $_FILES['images']['name'][$key] . ": " . $errorMsg);
                    // Decide if you want to abort the entire post creation or just skip this file.
                    // For now, we'll throw an exception to roll back the transaction.
                    throw new Exception("Image upload failed for " . htmlspecialchars($originalFileName) . ": " . $errorMsg);
                }
            }
            $stmt_media->close();
        }

        // If all database operations succeeded, commit the transaction
        $conn->commit();
        $successMessage = "Post created successfully! 🎉";
        // Optionally, redirect to a confirmation page or posts list after successful creation
        // header('Location: posts.php?status=success');
        // exit;
    } catch (Exception $e) {
        // If any step failed, rollback the entire transaction
        $conn->rollback();
        $errorMessage = "An error occurred: " . $e->getMessage();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Litify | Create New Post</title>
    <!-- Tailwind CSS via CDN -->
    <script src="https://cdn.tailwindcss.com"></script>
    <!-- Font Awesome for icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        litify: {
                            primary: '#4f46e5',
                            secondary: '#7c3aed',
                            accent: '#10b981',
                            dark: '#1e293b',
                            light: '#f8fafc'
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
        /* Image preview styles */
        .image-preview img {
            max-width: 100%;
            height: auto;
            display: block;
        }
    </style>
</head>
<body class="bg-litify-light flex min-h-screen">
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
                    <p class="text-xs text-gray-500"><?= htmlspecialchars($businessName) ?></p>
                </div>
            </div>
        </div>
        
        <!-- Main Navigation Links in Sidebar -->
        <nav class="p-4 flex-grow overflow-y-auto"> <!-- Added overflow-y-auto for scrollable nav if many items -->
            <div class="space-y-1">
                <a href="dashboard.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-chart-pie mr-3"></i>
                    <span>Dashboard</span>
                </a>
                <a href="create_post.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                    <i class="fas fa-plus-circle mr-3 text-litify-primary"></i>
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
                <h1 class="text-2xl font-bold text-litify-dark">Create New Post</h1>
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
            <div class="max-w-4xl mx-auto bg-white p-8 rounded-lg shadow-soft">
                <h2 class="text-2xl font-bold text-litify-dark mb-6">Create New Post</h2>
                <?php if ($successMessage): ?>
                    <div class="mb-4 p-4 rounded-lg bg-green-100 text-green-700">
                        <?= $successMessage ?>
                    </div>
                <?php endif; ?>
                <?php if ($errorMessage): ?>
                    <div class="mb-4 p-4 rounded-lg bg-red-100 text-red-700">
                        <?= $errorMessage ?>
                    </div>
                <?php endif; ?>
                <form id="create-post-form" action="create_post.php" method="POST" enctype="multipart/form-data">
                    <div class="space-y-6">
                        <!-- Category Selection -->
                        <div>
                            <label for="category" class="block text-sm font-medium text-gray-700">Category</label>
                            <select id="category" name="category" required class="mt-1 block w-full pl-3 pr-10 py-2 text-base border-gray-300 focus:outline-none focus:ring-litify-primary focus:border-litify-primary sm:text-sm rounded-md">
                                <option value="">Select a Category</option>
                                <option value="jobs">Jobs</option>
                                <option value="real-estate">Real Estate</option>
                                <option value="products">Products</option>
                            </select>
                        </div>
        
                        <!-- Post Title -->
                        <div>
                            <label for="title" class="block text-sm font-medium text-gray-700">Post Title</label>
                            <input type="text" id="title" name="title" required class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                        </div>
        
                        <!-- Dynamic Fields Section -->
                        <div id="dynamic-fields" class="space-y-6">
                            <!-- Fields for Jobs -->
                            <div id="jobs-fields" class="hidden space-y-6">
                                <div>
                                    <label for="job_type" class="block text-sm font-medium text-gray-700">Job Type</label>
                                    <select id="job_type" name="job_type" class="mt-1 block w-full pl-3 pr-10 py-2 text-base border-gray-300 focus:outline-none focus:ring-litify-primary focus:border-litify-primary sm:text-sm rounded-md">
                                        <option value="">Select Job Type</option>
                                        <option value="full-time">Full-Time</option>
                                        <option value="part-time">Part-Time</option>
                                        <option value="contract">Contract</option>
                                        <option value="freelance">Freelance</option>
                                    </select>
                                </div>
                                <div>
                                    <label for="salary" class="block text-sm font-medium text-gray-700">Salary</label>
                                    <input type="text" id="salary" name="salary" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md" placeholder="e.g., $50,000 - $60,000">
                                </div>
                                <div>
                                    <label for="deadline" class="block text-sm font-medium text-gray-700">Application Deadline</label>
                                    <input type="date" id="deadline" name="deadline" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                                </div>
                            </div>
        
                            <!-- Fields for Real Estate -->
                            <div id="real-estate-fields" class="hidden space-y-6">
                                <div>
                                    <label for="real_estate_price" class="block text-sm font-medium text-gray-700">Price</label>
                                    <div class="mt-1 relative rounded-md shadow-sm">
                                        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                            <span class="text-gray-500 sm:text-sm">$</span>
                                        </div>
                                        <input type="text" id="real_estate_price" name="real_estate_price" class="focus:ring-litify-primary focus:border-litify-primary block w-full pl-7 pr-12 sm:text-sm border-gray-300 rounded-md" placeholder="100,000">
                                    </div>
                                </div>
                                <div>
                                    <label for="real_estate_type" class="block text-sm font-medium text-gray-700">Property Type</label>
                                    <select id="real_estate_type" name="real_estate_type" class="mt-1 block w-full pl-3 pr-10 py-2 text-base border-gray-300 focus:outline-none focus:ring-litify-primary focus:border-litify-primary sm:text-sm rounded-md">
                                        <option value="">Select Property Type</option>
                                        <option value="house">House</option>
                                        <option value="apartment">Apartment</option>
                                        <option value="condo">Condo</option>
                                        <option value="land">Land</option>
                                    </select>
                                </div>
                                <div>
                                    <label for="bedrooms" class="block text-sm font-medium text-gray-700">Bedrooms</label>
                                    <input type="number" id="bedrooms" name="bedrooms" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                                </div>
                                <div>
                                    <label for="bathrooms" class="block text-sm font-medium text-gray-700">Bathrooms</label>
                                    <input type="number" id="bathrooms" name="bathrooms" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                                </div>
                                <div>
                                    <label for="sqft" class="block text-sm font-medium text-gray-700">Square Footage</label>
                                    <input type="number" id="sqft" name="sqft" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                                </div>
                                <div>
                                    <label for="area" class="block text-sm font-medium text-gray-700">Area (Details/Units)</label>
                                    <input type="text" id="area" name="area" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md" placeholder="e.g. 1,850 sqft or 0.5 acres">
                                </div>
                            </div>
        
                            <!-- Fields for Products -->
                            <div id="products-fields" class="hidden space-y-6">
                                <div>
                                    <label for="product_price" class="block text-sm font-medium text-gray-700">Price</label>
                                    <div class="mt-1 relative rounded-md shadow-sm">
                                        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                            <span class="text-gray-500 sm:text-sm">$</span>
                                        </div>
                                        <input type="text" id="product_price" name="product_price" class="focus:ring-litify-primary focus:border-litify-primary block w-full pl-7 pr-12 sm:text-sm border-gray-300 rounded-md" placeholder="19.99">
                                    </div>
                                </div>
                                <div>
                                    <label for="product_condition" class="block text-sm font-medium text-gray-700">Condition</label>
                                    <select id="product_condition" name="product_condition" class="mt-1 block w-full pl-3 pr-10 py-2 text-base border-gray-300 focus:outline-none focus:ring-litify-primary focus:border-litify-primary sm:text-sm rounded-md">
                                        <option value="">Select Condition</option>
                                        <option value="new">New</option>
                                        <option value="used">Used</option>
                                        <option value="refurbished">Refurbished</option>
                                    </select>
                                </div>
                            </div>
                        </div>
        
                        <!-- Post Description -->
                        <div>
                            <label for="description" class="block text-sm font-medium text-gray-700">Post Description</label>
                            <textarea id="description" name="description" rows="6" required class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md"></textarea>
                        </div>
        
                        <!-- Contact Information -->
                        <div>
                            <h3 class="text-lg font-semibold text-gray-800 mb-4">Contact Information</h3>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div>
                                    <label for="location" class="block text-sm font-medium text-gray-700">Location</label>
                                    <input type="text" id="location" name="location" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                                </div>
                                <div>
                                    <label for="contact_email" class="block text-sm font-medium text-gray-700">Contact Email</label>
                                    <input type="email" id="contact_email" name="contact_email" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                                </div>
                                <div>
                                    <label for="contact_phone" class="block text-sm font-medium text-gray-700">Contact Phone</label>
                                    <input type="tel" id="contact_phone" name="contact_phone" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                                </div>
                            </div>
                        </div>
        
                        <!-- Image Upload -->
                        <div>
                            <label for="file-upload" class="block text-sm font-medium text-gray-700">Post Images</label>
                            <div class="mt-1 flex justify-center px-6 pt-5 pb-6 border-2 border-gray-300 border-dashed rounded-md">
                                <div class="space-y-1 text-center">
                                    <svg class="mx-auto h-12 w-12 text-gray-400" stroke="currentColor" fill="none" viewBox="0 0 48 48" aria-hidden="true">
                                        <path d="M28 8H12a4 4 0 00-4 4v20m32-12v8m0 0v8a4 4 0 01-4 4H12a4 4 0 01-4-4v-4m32-4l-3.172-3.172a4 4 0 00-5.656 0L28 28m0 0l4 4m4-24h8m-4-4v8m-12 4h.02" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                    </svg>
                                    <div class="flex text-sm text-gray-600">
                                        <label for="file-upload" class="relative cursor-pointer bg-white rounded-md font-medium text-litify-primary hover:text-litify-secondary focus-within:outline-none focus-within:ring-2 focus-within:ring-offset-2 focus-within:ring-litify-primary">
                                            <span>Upload files</span>
                                            <input id="file-upload" name="images[]" type="file" multiple class="sr-only" accept="image/jpeg,image/png,image/gif">
                                        </label>
                                        <p class="pl-1">or drag and drop</p>
                                    </div>
                                    <p class="text-xs text-gray-500">PNG, JPG, GIF up to 10MB</p>
                                </div>
                            </div>
                            <!-- Image previews container -->
                            <div id="image-preview" class="mt-4 grid grid-cols-2 md:grid-cols-4 gap-4 hidden"></div>
                        </div>
        
                        <!-- Submit Button -->
                        <div>
                            <button type="submit" class="w-full flex justify-center py-2 px-4 border border-transparent rounded-md shadow-sm text-sm font-medium text-white bg-litify-primary hover:bg-litify-secondary focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-litify-primary">
                                Create Post
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </main>
    </div>

    <!-- JavaScript for dynamic fields and image preview -->
    <script>
        const categorySelect = document.getElementById('category');
        const jobsFields = document.getElementById('jobs-fields');
        const realEstateFields = document.getElementById('real-estate-fields');
        const productsFields = document.getElementById('products-fields');

        // Event listener for category selection change
        categorySelect.addEventListener('change', (event) => {
            // Hide all dynamic fields initially
            jobsFields.classList.add('hidden');
            realEstateFields.classList.add('hidden');
            productsFields.classList.add('hidden');

            // Show the relevant fields based on the selected category value
            const selectedCategory = event.target.value;
            if (selectedCategory === 'jobs') {
                jobsFields.classList.remove('hidden');
            } else if (selectedCategory === 'real-estate') {
                realEstateFields.classList.remove('hidden');
            } else if (selectedCategory === 'products') {
                productsFields.classList.remove('hidden');
            }
        });

        // Image Preview Logic for file uploads
        const fileUpload = document.getElementById('file-upload');
        const imagePreview = document.getElementById('image-preview');

        fileUpload.addEventListener('change', (event) => {
            imagePreview.innerHTML = ''; // Clear existing previews
            const files = event.target.files; // Get selected files
            if (files.length > 0) {
                imagePreview.classList.remove('hidden'); // Show the preview container
                // Iterate over each selected file
                Array.from(files).forEach(file => {
                    const reader = new FileReader(); // Create a new FileReader for each file
                    reader.onload = (e) => {
                        const imgContainer = document.createElement('div');
                        imgContainer.className = 'relative group'; // Add group for potential hover effects
                        const img = document.createElement('img');
                        img.src = e.target.result; // Set image source to the read URL
                        img.className = 'w-full h-32 object-cover rounded-md shadow-sm border border-gray-200';
                        imgContainer.appendChild(img);
                        imagePreview.appendChild(imgContainer); // Append image to preview container
                    };
                    reader.readAsDataURL(file); // Read the file as a Data URL (base64 encoded)
                });
            } else {
                imagePreview.classList.add('hidden'); // Hide container if no files selected
            }
        });

        // Mobile sidebar toggle functionality
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('overlay');
        const sidebarToggle = document.getElementById('sidebar-toggle');
        const sidebarClose = document.getElementById('sidebar-close');

        // Open sidebar on mobile
        sidebarToggle.addEventListener('click', () => {
            sidebar.classList.add('sidebar-open');
            overlay.classList.add('overlay-open');
        });

        // Close sidebar from close button
        sidebarClose.addEventListener('click', () => {
            sidebar.classList.remove('sidebar-open');
            overlay.classList.remove('overlay-open');
        });

        // Close sidebar when clicking outside (on overlay)
        overlay.addEventListener('click', () => {
            sidebar.classList.remove('sidebar-open');
            overlay.classList.remove('overlay-open');
        });

        // Close sidebar when window is resized to desktop size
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
