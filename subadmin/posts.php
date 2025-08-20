<?php
// file: subadmin/posts.php
// This page allows a logged-in sub-admin to view, edit, and delete their posts.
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
$unreadMessagesCount = 0; // Renamed to avoid confusion, using 'Count' suffix
$totalApplicants = 0;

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


// Initialize messages for user feedback
$message = '';
$message_type = '';

// --- Handle DELETE Post Request ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_post') {
    $postIdToDelete = filter_input(INPUT_POST, 'post_id', FILTER_SANITIZE_SPECIAL_CHARS);

    $conn->begin_transaction();
    try {
        // 1. Get image paths from the media table before deleting records
        $stmt_get_media = $conn->prepare("SELECT file_path FROM media WHERE post_id = ?");
        $stmt_get_media->bind_param("s", $postIdToDelete);
        $stmt_get_media->execute();
        $result_media_paths = $stmt_get_media->get_result();
        $imagePathsToDelete = [];
        while ($row = $result_media_paths->fetch_assoc()) {
            $imagePathsToDelete[] = '../' . $row['file_path']; // Prepend ../ to match file system path
        }
        $stmt_get_media->close();

        // 2. Delete entries from 'media' table
        $stmt_delete_media = $conn->prepare("DELETE FROM media WHERE post_id = ?");
        $stmt_delete_media->bind_param("s", $postIdToDelete);
        if (!$stmt_delete_media->execute()) {
            throw new Exception("Error deleting media entries: " . $stmt_delete_media->error);
        }
        $stmt_delete_media->close();

        // 3. Delete entries from 'post_meta' table
        $stmt_delete_meta = $conn->prepare("DELETE FROM post_meta WHERE post_id = ?");
        $stmt_delete_meta->bind_param("s", $postIdToDelete);
        if (!$stmt_delete_meta->execute()) {
            throw new Exception("Error deleting post meta entries: " . $stmt_delete_meta->error);
        }
        $stmt_delete_meta->close();

        // 4. Delete the post from 'posts' table
        // Ensure only the owner can delete their post
        $stmt_delete_post = $conn->prepare("DELETE FROM posts WHERE id = ? AND user_id = ?");
        $stmt_delete_post->bind_param("ss", $postIdToDelete, $subadminId);
        if (!$stmt_delete_post->execute()) {
            throw new Exception("Error deleting post: " . $stmt_delete_post->error);
        }
        $stmt_delete_post->close();

        // 5. If all DB operations are successful, delete physical image files
        foreach ($imagePathsToDelete as $filePath) {
            if (file_exists($filePath)) {
                unlink($filePath); // Delete the actual file
            }
        }

        $conn->commit();
        $message = 'Post deleted successfully! 🎉';
        $message_type = 'success';
    } catch (Exception $e) {
        $conn->rollback();
        $message = 'Error deleting post: ' . $e->getMessage();
        $message_type = 'error';
        error_log("Delete post error: " . $e->getMessage());
    }
}

// --- Handle EDIT Post Request ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_post') {
    $postId = filter_input(INPUT_POST, 'edit_post_id', FILTER_SANITIZE_SPECIAL_CHARS);
    $categorySlug = filter_input(INPUT_POST, 'edit_category', FILTER_SANITIZE_SPECIAL_CHARS);
    $title = filter_input(INPUT_POST, 'edit_title', FILTER_SANITIZE_SPECIAL_CHARS);
    $location = filter_input(INPUT_POST, 'edit_location', FILTER_SANITIZE_SPECIAL_CHARS);
    $description = filter_input(INPUT_POST, 'edit_description', FILTER_SANITIZE_SPECIAL_CHARS);
    $newStatus = filter_input(INPUT_POST, 'edit_status', FILTER_SANITIZE_SPECIAL_CHARS); // New: Get updated status
    
    // Construct contact_info string
    $contactEmail = filter_input(INPUT_POST, 'edit_contact_email', FILTER_VALIDATE_EMAIL);
    $contactPhone = filter_input(INPUT_POST, 'edit_contact_phone', FILTER_SANITIZE_SPECIAL_CHARS);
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

    $conn->begin_transaction();
    try {
        // Get category_id from slug
        $stmt_category = $conn->prepare("SELECT id FROM categories WHERE slug = ?");
        $stmt_category->bind_param("s", $categorySlug);
        $stmt_category->execute();
        $result = $stmt_category->get_result();
        $categoryData = $result->fetch_assoc();
        if (!$categoryData) {
            throw new Exception("Invalid category selected during edit.");
        }
        $categoryId = $categoryData['id'];
        $stmt_category->close();

        // 1. Update main post data in 'posts' table, including status
        $stmt_update_post = $conn->prepare("UPDATE posts SET category_id = ?, title = ?, location = ?, description = ?, contact_info = ?, status = ?, updated_at = NOW() WHERE id = ? AND user_id = ?");
        $stmt_update_post->bind_param("ssssssss", $categoryId, $title, $location, $description, $contactInfo, $newStatus, $postId, $subadminId);
        if (!$stmt_update_post->execute()) {
            throw new Exception("Error updating post: " . $stmt_update_post->error);
        }
        $stmt_update_post->close();

        // 2. Clear existing post_meta for this post and re-insert new ones
        $stmt_delete_meta = $conn->prepare("DELETE FROM post_meta WHERE post_id = ?");
        $stmt_delete_meta->bind_param("s", $postId);
        $stmt_delete_meta->execute();
        $stmt_delete_meta->close();

        $dynamicMetaFields = [];
        if ($categorySlug === 'jobs') {
            $dynamicMetaFields['job_type'] = filter_input(INPUT_POST, 'edit_job_type', FILTER_SANITIZE_SPECIAL_CHARS);
            $dynamicMetaFields['salary'] = filter_input(INPUT_POST, 'edit_salary', FILTER_SANITIZE_SPECIAL_CHARS);
            $dynamicMetaFields['deadline'] = filter_input(INPUT_POST, 'edit_deadline', FILTER_SANITIZE_SPECIAL_CHARS);
        } elseif ($categorySlug === 'real-estate') {
            $dynamicMetaFields['real_estate_price'] = filter_input(INPUT_POST, 'edit_real_estate_price', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
            $dynamicMetaFields['real_estate_type'] = filter_input(INPUT_POST, 'edit_real_estate_type', FILTER_SANITIZE_SPECIAL_CHARS);
            $dynamicMetaFields['bedrooms'] = filter_input(INPUT_POST, 'edit_bedrooms', FILTER_VALIDATE_INT);
            $dynamicMetaFields['bathrooms'] = filter_input(INPUT_POST, 'edit_bathrooms', FILTER_VALIDATE_INT);
            $dynamicMetaFields['sqft'] = filter_input(INPUT_POST, 'edit_sqft', FILTER_VALIDATE_INT);
            $dynamicMetaFields['area'] = filter_input(INPUT_POST, 'edit_area', FILTER_SANITIZE_SPECIAL_CHARS);
        } elseif ($categorySlug === 'products') {
            $dynamicMetaFields['product_price'] = filter_input(INPUT_POST, 'edit_product_price', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
            $dynamicMetaFields['product_condition'] = filter_input(INPUT_POST, 'edit_product_condition', FILTER_SANITIZE_SPECIAL_CHARS);
        }

        if (!empty($dynamicMetaFields)) {
            $stmt_meta = $conn->prepare("INSERT INTO post_meta (id, post_id, meta_key, meta_value) VALUES (?, ?, ?, ?)");
            foreach ($dynamicMetaFields as $key => $value) {
                if ($value !== null && $value !== '') {
                    $newMetaId = generateUUID();
                    $stringValue = is_array($value) ? json_encode($value) : (string)$value;
                    $stmt_meta->bind_param("ssss", $newMetaId, $postId, $key, $stringValue);
                    if (!$stmt_meta->execute()) {
                        throw new Exception("Error re-inserting meta data for '$key': " . $stmt_meta->error);
                    }
                }
            }
            $stmt_meta->close();
        }

        // 3. Handle new image uploads (Existing images will remain unless explicitly removed in a separate feature)
        $uploadDir = '../uploads/posts/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true); // Create directory if it doesn't exist
        }

        if (isset($_FILES['edit_images']) && !empty($_FILES['edit_images']['name'][0])) {
            $stmt_media = $conn->prepare("INSERT INTO media (id, post_id, file_path, file_type) VALUES (?, ?, ?, ?)");
            foreach ($_FILES['edit_images']['tmp_name'] as $key => $tmpName) {
                if ($_FILES['edit_images']['error'][$key] === UPLOAD_ERR_OK) {
                    $fileType = mime_content_type($tmpName);
                    $originalFileName = basename($_FILES['edit_images']['name'][$key]);
                    $extension = pathinfo($originalFileName, PATHINFO_EXTENSION);
                    $newMediaFileName = generateUUID() . '.' . $extension;
                    $uploadFile = $uploadDir . $newMediaFileName;

                    // Basic file type validation for images
                    $allowedImageTypes = ['image/jpeg', 'image/png', 'image/gif'];
                    if (!in_array($fileType, $allowedImageTypes)) {
                        error_log("Attempted to upload disallowed file type: " . $fileType);
                        continue; // Skip this file
                    }

                    if (move_uploaded_file($tmpName, $uploadFile)) {
                        $newMediaId = generateUUID();
                        $dbFilePath = 'uploads/posts/' . $newMediaFileName;
                        $stmt_media->bind_param("ssss", $newMediaId, $postId, $dbFilePath, $fileType);
                        if (!$stmt_media->execute()) {
                            throw new Exception("Error inserting new media data: " . $stmt_media->error);
                        }
                    } else {
                        throw new Exception("Failed to move uploaded file: " . $originalFileName);
                    }
                } else {
                    error_log("File upload error for " . $_FILES['edit_images']['name'][$key] . ": " . $_FILES['edit_images']['error'][$key]);
                    // Consider throwing an exception or setting an error message for individual file failures
                }
            }
            $stmt_media->close();
        }

        $conn->commit();
        $message = 'Post updated successfully! 🎉';
        $message_type = 'success';
    } catch (Exception $e) {
        $conn->rollback();
        $message = 'Error updating post: ' . $e->getMessage();
        $message_type = 'error';
        error_log("Edit post error: " . $e->getMessage());
    }
}


// --- Fetch Posts for Display ---
$posts = [];
try {
    // Fetch all posts by the logged-in subadmin, joining with categories for category name and slug
    $stmt_posts = $conn->prepare("
        SELECT
            p.id, p.title, p.description, p.location, p.status, p.featured, p.views, p.created_at, p.updated_at, p.contact_info,
            c.name as category_name, c.slug as category_slug
        FROM
            posts p
        JOIN
            categories c ON p.category_id = c.id
        WHERE
            p.user_id = ?
        ORDER BY
            p.created_at DESC
    ");
    $stmt_posts->bind_param("s", $subadminId);
    $stmt_posts->execute();
    $result_posts = $stmt_posts->get_result();

    while ($post = $result_posts->fetch_assoc()) {
        $post['media'] = [];
        $post['meta'] = [];

        // Fetch media (images) for the current post
        $stmt_media = $conn->prepare("SELECT file_path FROM media WHERE post_id = ?");
        $stmt_media->bind_param("s", $post['id']);
        $stmt_media->execute();
        $result_media = $stmt_media->get_result();
        while ($media_row = $result_media->fetch_assoc()) {
            $post['media'][] = $media_row['file_path'];
        }
        $stmt_media->close();

        // Fetch meta data for the current post
        $stmt_meta = $conn->prepare("SELECT meta_key, meta_value FROM post_meta WHERE post_id = ?");
        $stmt_meta->bind_param("s", $post['id']);
        $stmt_meta->execute();
        $result_meta = $stmt_meta->get_result();
        while ($meta_row = $result_meta->fetch_assoc()) {
            $post['meta'][$meta_row['meta_key']] = $meta_row['meta_value'];
        }
        $stmt_meta->close();

        $posts[] = $post;
    }
    $stmt_posts->close();
} catch (Exception $e) {
    $errorMessage = "Failed to load posts: " . $e->getMessage();
    error_log("Error loading posts: " . $e->getMessage());
}

// Close database connection
$conn->close();

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Litify | My Posts</title>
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
            background-color: #f8fafc;
            display: flex; /* Use flexbox for main layout */
            min-height: 100vh; /* Ensure body takes full viewport height */
            box-sizing: border-box; /* Crucial for consistent sizing */
        }
        /* Styles for the responsive sidebar */
        .sidebar {
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .sidebar-item {
            transition: all 0.2s ease;
        }
        .sidebar-item:hover {
            transform: translateX(4px);
        }
        .badge-pulse {
            animation: pulse 2s infinite;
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

        /* Table Responsiveness - for small screens */
        @media (max-width: 767px) {
            .posts-table thead {
                display: none; /* Hide table headers on mobile */
            }
            .posts-table tbody, .posts-table tr, .posts-table td {
                display: block; /* Make rows and cells behave like block elements */
                width: 100%; /* Ensure they take full width */
            }
            .posts-table tr {
                margin-bottom: 1rem;
                border: 1px solid #e5e7eb; /* Add a border to separate rows */
                border-radius: 0.5rem;
                overflow: hidden; /* Ensure rounded corners clip content */
                background-color: #fff;
                box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            }
            .posts-table td {
                text-align: right; /* Align content to the right */
                padding: 0.75rem 1rem; /* Adjust padding */
                position: relative; /* For pseudo-elements */
                padding-left: 50%; /* Make space for pseudo-element label */
                font-size: 0.875rem; /* Smaller font size for mobile table cells */
            }
            .posts-table td::before {
                content: attr(data-label); /* Use data-label for content */
                position: absolute;
                left: 1rem;
                width: calc(50% - 1.5rem); /* Adjust width for label */
                text-align: left;
                font-weight: 500;
                color: #4b5563; /* Gray-700 */
            }
            .posts-table td:first-child { /* Image cell */
                text-align: center;
                padding-left: 1rem;
                padding-top: 1rem;
                padding-bottom: 0.5rem;
            }
            .posts-table td:first-child::before {
                content: none; /* No label for image */
            }
            .posts-table td:last-child { /* Actions cell */
                text-align: center;
                border-top: 1px solid #e5e7eb;
                padding-top: 1rem;
                padding-bottom: 1rem;
                padding-left: 1rem; /* Reset padding for center alignment */
            }
             .posts-table td:last-child::before {
                content: none; /* No label for actions */
            }
            .posts-table .flex-shrink-0 { /* For the image in the table cell */
                margin-right: 0;
            }
            .posts-table .h-10.w-10 { /* Ensure image sizing is consistent */
                 height: 4rem; /* Larger image for mobile */
                 width: 4rem;
                 margin: 0 auto; /* Center image */
            }
            .posts-table .flex.items-center {
                justify-content: center; /* Center content in image column */
            }
            .posts-table .ml-4 { /* Margin for text next to image */
                margin-left: 0;
                margin-top: 0.5rem; /* Add top margin */
                text-align: center; /* Center text under image */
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
                <a href="create_post.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg text-gray-600 hover:bg-gray-50 hover:text-litify-primary">
                    <i class="fas fa-plus-circle mr-3"></i>
                    <span>Create Post</span>
                </a>
                <a href="posts.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                    <i class="fas fa-list mr-3 text-litify-primary"></i>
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
                <h1 class="text-2xl font-bold text-litify-dark">My Posts</h1>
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

            <!-- New Banner for Listings -->
            <div class="bg-litify-primary bg-opacity-10 text-litify-dark p-6 rounded-lg shadow-sm mb-8">
                <h2 class="text-lg font-semibold mb-2">Your Current Listings</h2>
                <p class="text-sm text-gray-700">Manage all your posts here. You can edit their details or remove them at any time. Keep your listings up-to-date to attract more views! 👀</p>
            </div>

            <div class="bg-white rounded-xl shadow-sm overflow-hidden">
                <?php if (empty($posts)): ?>
                    <div class="p-6 text-center text-gray-500">
                        You haven't created any posts yet. <a href="create_post.php" class="text-litify-primary hover:underline">Create your first post!</a>
                    </div>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 posts-table">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Image</th>
                                    <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Title</th>
                                    <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Category</th>
                                    <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Views</th>
                                    <th scope="col" class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                <?php foreach ($posts as $post): ?>
                                    <tr>
                                        <td class="px-6 py-4 whitespace-nowrap" data-label="Image">
                                            <?php 
                                            // Fallback to a placeholder image if no media is available
                                            $first_image = !empty($post['media']) ? $post['media'][0] : 'assets/images/default.png'; 
                                            ?>
                                            <img class="h-16 w-16 object-cover rounded-md mx-auto" 
                                                 src="../<?= htmlspecialchars($first_image) ?>" 
                                                 alt="<?= htmlspecialchars($post['title']) ?>"
                                                 onerror="this.onerror=null; this.src='https://placehold.co/64x64/E0E0E0/333333?text=No+Image';">
                                        </td>
                                        <td class="px-6 py-4 whitespace-normal text-sm font-medium text-gray-900" data-label="Title">
                                            <?= htmlspecialchars($post['title']) ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500" data-label="Category">
                                            <?= htmlspecialchars($post['category_name']) ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap" data-label="Status">
                                            <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full 
                                                <?php 
                                                    // Dynamic styling for status based on its value
                                                    if ($post['status'] === 'available') echo 'bg-green-100 text-green-800';
                                                    else if ($post['status'] === 'sold' || $post['status'] === 'closed') echo 'bg-red-100 text-red-800';
                                                    else if ($post['status'] === 'expired') echo 'bg-yellow-100 text-yellow-800';
                                                    else echo 'bg-gray-100 text-gray-700'; // Default for any unhandled status
                                                ?>">
                                                <?= ucfirst(htmlspecialchars($post['status'])) ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500" data-label="Views">
                                            <?= number_format($post['views']) ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium" data-label="Actions">
                                            <div class="flex flex-col sm:flex-row justify-end items-center sm:space-x-3 space-y-2 sm:space-y-0">
                                                <button class="text-litify-primary hover:text-litify-secondary edit-post-btn w-full sm:w-auto px-3 py-1 rounded-md border border-litify-primary sm:border-transparent"
                                                        data-post-id="<?= htmlspecialchars($post['id']) ?>"
                                                        data-post-title="<?= htmlspecialchars($post['title']) ?>"
                                                        data-post-category-slug="<?= htmlspecialchars($post['category_slug']) ?>"
                                                        data-post-location="<?= htmlspecialchars($post['location']) ?>"
                                                        data-post-description="<?= htmlspecialchars($post['description']) ?>"
                                                        data-post-contact-info="<?= htmlspecialchars($post['contact_info']) ?>"
                                                        data-post-meta='<?= json_encode($post['meta']) ?>'
                                                        data-post-media='<?= htmlspecialchars(json_encode($post['media']), ENT_QUOTES, 'UTF-8') ?>'
                                                        data-post-status="<?= htmlspecialchars($post['status']) ?>"
                                                        title="Edit Post">
                                                    <i class="fas fa-edit"></i> <span class="sm:hidden">Edit</span>
                                                </button>
                                                <button class="text-red-600 hover:text-red-900 delete-post-btn w-full sm:w-auto px-3 py-1 rounded-md border border-red-600 sm:border-transparent"
                                                        data-post-id="<?= htmlspecialchars($post['id']) ?>"
                                                        data-post-title="<?= htmlspecialchars($post['title']) ?>"
                                                        title="Delete Post">
                                                    <i class="fas fa-trash-alt"></i> <span class="sm:hidden">Delete</span>
                                                </button>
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

    <!-- Edit Post Modal -->
    <div id="editPostModal" class="modal">
        <div class="modal-content">
            <span class="modal-close">&times;</span>
            <h2 class="text-2xl font-bold text-litify-dark mb-6">Edit Post</h2>
            <form id="edit-post-form" action="posts.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="edit_post">
                <input type="hidden" id="edit_post_id" name="edit_post_id">
                <div class="space-y-6">
                    <div>
                        <label for="edit_category" class="block text-sm font-medium text-gray-700">Category</label>
                        <select id="edit_category" name="edit_category" required class="mt-1 block w-full pl-3 pr-10 py-2 text-base border-gray-300 focus:outline-none focus:ring-litify-primary focus:border-litify-primary sm:text-sm rounded-md">
                            <option value="jobs">Jobs</option>
                            <option value="real-estate">Real Estate</option>
                            <option value="products">Products</option>
                        </select>
                    </div>
                    <div>
                        <label for="edit_title" class="block text-sm font-medium text-gray-700">Post Title</label>
                        <input type="text" id="edit_title" name="edit_title" required class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                    </div>
                    <div id="edit-dynamic-fields" class="space-y-6">
                        <!-- Dynamic fields will be loaded here by JavaScript -->
                        <div id="edit-jobs-fields" class="hidden space-y-6">
                            <div>
                                <label for="edit_job_type" class="block text-sm font-medium text-gray-700">Job Type</label>
                                <select id="edit_job_type" name="edit_job_type" class="mt-1 block w-full pl-3 pr-10 py-2 text-base border-gray-300 focus:outline-none focus:ring-litify-primary focus:border-litify-primary sm:text-sm rounded-md">
                                    <option value="">Select Job Type</option>
                                    <option value="full-time">Full-Time</option>
                                    <option value="part-time">Part-Time</option>
                                    <option value="contract">Contract</option>
                                    <option value="freelance">Freelance</option>
                                </select>
                            </div>
                            <div>
                                <label for="edit_salary" class="block text-sm font-medium text-gray-700">Salary</label>
                                <input type="text" id="edit_salary" name="edit_salary" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md" placeholder="e.g., $50,000 - $60,000">
                            </div>
                            <div>
                                <label for="edit_deadline" class="block text-sm font-medium text-gray-700">Application Deadline</label>
                                <input type="date" id="edit_deadline" name="edit_deadline" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                            </div>
                        </div>
                        <div id="edit-real-estate-fields" class="hidden space-y-6">
                             <div>
                                <label for="edit_real_estate_price" class="block text-sm font-medium text-gray-700">Price</label>
                                <div class="mt-1 relative rounded-md shadow-sm">
                                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                        <span class="text-gray-500 sm:text-sm">$</span>
                                    </div>
                                    <input type="text" id="edit_real_estate_price" name="edit_real_estate_price" class="focus:ring-litify-primary focus:border-litify-primary block w-full pl-7 pr-12 sm:text-sm border-gray-300 rounded-md" placeholder="100,000">
                                </div>
                            </div>
                            <div>
                                <label for="edit_real_estate_type" class="block text-sm font-medium text-gray-700">Property Type</label>
                                <select id="edit_real_estate_type" name="edit_real_estate_type" class="mt-1 block w-full pl-3 pr-10 py-2 text-base border-gray-300 focus:outline-none focus:ring-litify-primary focus:border-litify-primary sm:text-sm rounded-md">
                                    <option value="">Select Property Type</option>
                                    <option value="house">House</option>
                                    <option value="apartment">Apartment</option>
                                    <option value="condo">Condo</option>
                                    <option value="land">Land</option>
                                </select>
                            </div>
                            <div>
                                <label for="edit_bedrooms" class="block text-sm font-medium text-gray-700">Bedrooms</label>
                                <input type="number" id="edit_bedrooms" name="edit_bedrooms" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                            </div>
                            <div>
                                <label for="edit_bathrooms" class="block text-sm font-medium text-gray-700">Bathrooms</label>
                                <input type="number" id="edit_bathrooms" name="edit_bathrooms" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                            </div>
                            <div>
                                <label for="edit_sqft" class="block text-sm font-medium text-gray-700">Square Footage</label>
                                <input type="number" id="edit_sqft" name="edit_sqft" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                            </div>
                            <div>
                                <label for="edit_area" class="block text-sm font-medium text-gray-700">Area (Details/Units)</label>
                                <input type="text" id="edit_area" name="edit_area" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md" placeholder="e.g. 1,850 sqft or 0.5 acres">
                            </div>
                        </div>
                        <div id="edit-products-fields" class="hidden space-y-6">
                            <div>
                                <label for="edit_product_price" class="block text-sm font-medium text-gray-700">Price</label>
                                <div class="mt-1 relative rounded-md shadow-sm">
                                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                        <span class="text-gray-500 sm:text-sm">$</span>
                                    </div>
                                    <input type="text" id="edit_product_price" name="edit_product_price" class="focus:ring-litify-primary focus:border-litify-primary block w-full pl-7 pr-12 sm:text-sm border-gray-300 rounded-md" placeholder="19.99">
                                </div>
                            </div>
                            <div>
                                <label for="edit_product_condition" class="block text-sm font-medium text-gray-700">Condition</label>
                                <select id="edit_product_condition" name="edit_product_condition" class="mt-1 block w-full pl-3 pr-10 py-2 text-base border-gray-300 focus:outline-none focus:ring-litify-primary focus:border-litify-primary sm:text-sm rounded-md">
                                    <option value="">Select Condition</option>
                                    <option value="new">New</option>
                                    <option value="used">Used</option>
                                    <option value="refurbished">Refurbished</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div>
                        <label for="edit_description" class="block text-sm font-medium text-gray-700">Post Description</label>
                        <textarea id="edit_description" name="edit_description" rows="6" required class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md"></textarea>
                    </div>
                    <div>
                        <h3 class="text-lg font-semibold text-gray-800 mb-4">Contact Information</h3>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div>
                                <label for="edit_location" class="block text-sm font-medium text-gray-700">Location</label>
                                <input type="text" id="edit_location" name="edit_location" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                            </div>
                            <div>
                                <label for="edit_contact_email" class="block text-sm font-medium text-gray-700">Contact Email</label>
                                <input type="email" id="edit_contact_email" name="edit_contact_email" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                            </div>
                            <div>
                                <label for="edit_contact_phone" class="block text-sm font-medium text-gray-700">Contact Phone</label>
                                <input type="tel" id="edit_contact_phone" name="edit_contact_phone" class="mt-1 focus:ring-litify-primary focus:border-litify-primary block w-full shadow-sm sm:text-sm border-gray-300 rounded-md">
                            </div>
                        </div>
                    </div>
                    <div>
                        <label for="edit_status" class="block text-sm font-medium text-gray-700">Status</label>
                        <select id="edit_status" name="edit_status" class="mt-1 block w-full pl-3 pr-10 py-2 text-base border-gray-300 focus:outline-none focus:ring-litify-primary focus:border-litify-primary sm:text-sm rounded-md">
                            <option value="available">Available</option>
                            <option value="sold">Sold</option>
                            <option value="expired">Expired</option>
                            <option value="closed">Closed</option>
                        </select>
                    </div>
                    <div>
                        <label for="edit_file_upload" class="block text-sm font-medium text-gray-700">Add More Images</label>
                        <div class="mt-1 flex justify-center px-6 pt-5 pb-6 border-2 border-gray-300 border-dashed rounded-md">
                            <div class="space-y-1 text-center">
                                <svg class="mx-auto h-12 w-12 text-gray-400" stroke="currentColor" fill="none" viewBox="0 0 48 48" aria-hidden="true">
                                    <path d="M28 8H12a4 4 0 00-4 4v20m32-12v8m0 0v8a4 4 0 01-4 4H12a4 4 0 01-4-4v-4m32-4l-3.172-3.172a4 4 0 00-5.656 0L28 28m0 0l4 4m4-24h8m-4-4v8m-12 4h.02" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                                <div class="flex text-sm text-gray-600">
                                    <label for="edit_file_upload" class="relative cursor-pointer bg-white rounded-md font-medium text-litify-primary hover:text-litify-secondary focus-within:outline-none focus-within:ring-2 focus-within:ring-offset-2 focus-within:ring-litify-primary">
                                        <span>Upload files</span>
                                        <input id="edit_file_upload" name="edit_images[]" type="file" multiple class="sr-only" accept="image/jpeg,image/png,image/gif">
                                    </label>
                                    <p class="pl-1">or drag and drop</p>
                                </div>
                                <p class="text-xs text-gray-500">PNG, JPG, GIF up to 10MB</p>
                            </div>
                        </div>
                        <!-- Current images preview in edit modal -->
                        <div id="current-images-preview" class="mt-4 grid grid-cols-2 md:grid-cols-4 gap-4">
                            <!-- Images dynamically loaded here -->
                        </div>
                        <!-- New images preview in edit modal -->
                        <div id="edit-new-image-preview" class="mt-4 grid grid-cols-2 md:grid-cols-4 gap-4 hidden"></div>
                    </div>

                    <div class="mt-6 flex flex-col sm:flex-row justify-end space-y-3 sm:space-y-0 sm:space-x-3">
                        <button type="button" class="w-full sm:w-auto px-4 py-2 bg-gray-200 text-gray-700 rounded-md hover:bg-gray-300 modal-close-btn">Cancel</button>
                        <button type="submit" class="w-full sm:w-auto px-4 py-2 bg-litify-primary text-white rounded-md hover:bg-litify-secondary">Save Changes</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Delete Confirmation Modal -->
    <div id="deleteConfirmModal" class="modal">
        <div class="modal-content max-w-sm text-center">
            <span class="modal-close">&times;</span>
            <h2 class="text-xl font-bold text-red-600 mb-4">Confirm Deletion</h2>
            <p class="text-gray-700 mb-6">Are you sure you want to delete "<strong id="delete-post-title"></strong>"? This action cannot be undone.</p>
            <form id="delete-post-form" action="posts.php" method="POST">
                <input type="hidden" name="action" value="delete_post">
                <input type="hidden" id="delete_post_id" name="post_id">
                <div class="flex flex-col sm:flex-row justify-center space-y-3 sm:space-y-0 sm:space-x-4">
                    <button type="button" class="w-full sm:w-auto px-5 py-2 bg-gray-200 text-gray-700 rounded-md hover:bg-gray-300 modal-close-btn">Cancel</button>
                    <button type="submit" class="w-full sm:w-auto px-5 py-2 bg-red-600 text-white rounded-md hover:bg-red-700">Delete</button>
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
        
        // Function to copy the mini-site link to the user's clipboard (if applicable, though not directly on this page)
        function copyMiniSiteLink() {
            const linkText = document.getElementById('miniSiteLinkDisplay').textContent.trim();
            const tempInput = document.createElement('textarea');
            tempInput.value = linkText;
            document.body.appendChild(tempInput);
            tempInput.select();
            document.execCommand('copy');
            document.body.removeChild(tempInput);
            // Replaced alert with console log for demonstration; consider a custom toast for production
            console.log('Mini-site link copied to clipboard!'); 
        }

        // --- Modal Functionality ---
        const editPostModal = document.getElementById('editPostModal');
        const deleteConfirmModal = document.getElementById('deleteConfirmModal');
        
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
            if (event.target === editPostModal) {
                closeModal(editPostModal);
            }
            if (event.target === deleteConfirmModal) {
                closeModal(deleteConfirmModal);
            }
        });

        // --- Edit Post Logic ---
        document.querySelectorAll('.edit-post-btn').forEach(button => {
            button.addEventListener('click', () => {
                const postId = button.dataset.postId;
                const postTitle = button.dataset.postTitle;
                const postCategorySlug = button.dataset.postCategorySlug;
                const postLocation = button.dataset.postLocation;
                const postDescription = button.dataset.postDescription;
                const postContactInfo = button.dataset.postContactInfo;
                const postMeta = JSON.parse(button.dataset.postMeta);
                const postMedia = JSON.parse(button.dataset.postMedia); // Ensure this is parsed correctly
                const postStatus = button.dataset.postStatus; // Get status from data-attribute

                // Populate the edit form fields
                document.getElementById('edit_post_id').value = postId;
                document.getElementById('edit_title').value = postTitle;
                document.getElementById('edit_location').value = postLocation;
                document.getElementById('edit_description').value = postDescription;
                document.getElementById('edit_status').value = postStatus; // Set the status in the dropdown

                // Populate contact info fields (split from combined string)
                const contactParts = postContactInfo.split(' | ').reduce((acc, part) => {
                    if (part.startsWith('Email:')) acc.email = part.replace('Email:', '').trim();
                    if (part.startsWith('Phone:')) acc.phone = part.replace('Phone:', '').trim();
                    return acc;
                }, { email: '', phone: '' });
                document.getElementById('edit_contact_email').value = contactParts.email;
                document.getElementById('edit_contact_phone').value = contactParts.phone;

                // Set category dropdown
                document.getElementById('edit_category').value = postCategorySlug;
                
                // Hide all dynamic fields first
                document.getElementById('edit-jobs-fields').classList.add('hidden');
                document.getElementById('edit-real-estate-fields').classList.add('hidden');
                document.getElementById('edit-products-fields').classList.add('hidden');

                // Populate dynamic fields based on category and postMeta
                if (postCategorySlug === 'jobs') {
                    document.getElementById('edit-jobs-fields').classList.remove('hidden');
                    document.getElementById('edit_job_type').value = postMeta.job_type || '';
                    document.getElementById('edit_salary').value = postMeta.salary || '';
                    document.getElementById('edit_deadline').value = postMeta.deadline || '';
                } else if (postCategorySlug === 'real-estate') {
                    document.getElementById('edit-real-estate-fields').classList.remove('hidden');
                    document.getElementById('edit_real_estate_price').value = postMeta.real_estate_price || '';
                    document.getElementById('edit_real_estate_type').value = postMeta.real_estate_type || '';
                    document.getElementById('edit_bedrooms').value = postMeta.bedrooms || '';
                    document.getElementById('edit_bathrooms').value = postMeta.bathrooms || '';
                    document.getElementById('edit_sqft').value = postMeta.sqft || '';
                    document.getElementById('edit_area').value = postMeta.area || '';
                } else if (postCategorySlug === 'products') {
                    document.getElementById('edit-products-fields').classList.remove('hidden');
                    document.getElementById('edit_product_price').value = postMeta.product_price || '';
                    document.getElementById('edit_product_condition').value = postMeta.product_condition || '';
                }

                // Populate current images preview
                const currentImagesPreview = document.getElementById('current-images-preview');
                currentImagesPreview.innerHTML = ''; // Clear previous images
                if (postMedia && postMedia.length > 0) {
                    postMedia.forEach(imagePath => {
                        const imgContainer = document.createElement('div');
                        imgContainer.className = 'relative group';
                        imgContainer.innerHTML = `
                            <img src="../${imagePath}" class="w-full h-24 object-cover rounded-md shadow-sm border border-gray-200" alt="Post Image" onerror="this.onerror=null; this.src='https://placehold.co/96x96/E0E0E0/333333?text=No+Image';">
                            <!-- A real app might add a delete button here to remove individual images -->
                        `;
                        currentImagesPreview.appendChild(imgContainer);
                    });
                } else {
                    currentImagesPreview.innerHTML = '<p class="text-gray-500 text-sm">No existing images.</p>';
                }

                // Add event listener for category change within the edit modal
                // This ensures dynamic fields update if category is changed in the modal
                document.getElementById('edit_category').addEventListener('change', (e) => {
                    document.getElementById('edit-jobs-fields').classList.add('hidden');
                    document.getElementById('edit-real-estate-fields').classList.add('hidden');
                    document.getElementById('edit-products-fields').classList.add('hidden');
                    if (e.target.value === 'jobs') {
                        document.getElementById('edit-jobs-fields').classList.remove('hidden');
                    } else if (e.target.value === 'real-estate') {
                        document.getElementById('edit-real-estate-fields').classList.remove('hidden');
                    } else if (e.target.value === 'products') {
                        document.getElementById('edit-products-fields').classList.remove('hidden');
                    }
                });

                // Handle new images upload preview in edit modal
                const editFileUpload = document.getElementById('edit_file_upload');
                const editNewImagePreview = document.getElementById('edit-new-image-preview');
                editFileUpload.addEventListener('change', (event) => {
                    editNewImagePreview.innerHTML = ''; // Clear existing previews
                    const files = event.target.files;
                    if (files.length > 0) {
                        editNewImagePreview.classList.remove('hidden');
                        Array.from(files).forEach(file => {
                            const reader = new FileReader();
                            reader.onload = (e) => {
                                const imgContainer = document.createElement('div');
                                imgContainer.className = 'relative group';
                                const img = document.createElement('img');
                                img.src = e.target.result;
                                img.className = 'w-full h-24 object-cover rounded-md shadow-sm border border-gray-200';
                                imgContainer.appendChild(img);
                                editNewImagePreview.appendChild(imgContainer);
                            };
                            reader.readAsDataURL(file);
                        });
                    } else {
                        editNewImagePreview.classList.add('hidden');
                    }
                });

                openModal(editPostModal);
            });
        });

        // --- Delete Post Logic ---
        document.querySelectorAll('.delete-post-btn').forEach(button => {
            button.addEventListener('click', () => {
                const postId = button.dataset.postId;
                const postTitle = button.dataset.postTitle;
                
                document.getElementById('delete-post-title').textContent = postTitle;
                document.getElementById('delete_post_id').value = postId;
                openModal(deleteConfirmModal);
            });
        });
    </script>
</body>
</html>
