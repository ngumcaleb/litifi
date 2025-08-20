<?php
// file: superadmin/reports.php

// Start a session to access user login data
session_start();

// Include your database connection
require_once '../includes/db.php';

// --- Authentication and Authorization Check ---
// Redirect if user is not logged in or not a superadmin
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'superadmin') {
    header('Location: ../auth/login.php');
    exit;
}

// Get the logged-in superadmin's ID and name from the session
$superadminId = $_SESSION['user_id'];
$superadminName = $_SESSION['user_name'];

// --- Initialize variables for sidebar badges (fetched from DB) ---
$pendingApprovalsCount = 0;
$unreadMessages = 0;
$totalReportsGenerated = 0;
$lastReportGenerated = null;

try {
    // Fetch count of pending sub-admin approvals for sidebar badge
    $stmt = $pdo->query("SELECT COUNT(id) AS pending_approvals FROM users WHERE role = 'subadmin' AND verified = 0");
    $pendingApprovalsCount = $stmt->fetch(PDO::FETCH_ASSOC)['pending_approvals'];

    // Fetch count of unread messages for Superadmin
    $stmt = $pdo->prepare("SELECT COUNT(id) AS unread_messages FROM messages WHERE recipient_id = ? AND is_read = 0");
    $stmt->execute([$superadminId]);
    $unreadMessages = $stmt->fetch(PDO::FETCH_ASSOC)['unread_messages'];

    // --- Fetch dynamic data for reports overview ---
    // Fetch total reports generated
    $stmt = $pdo->query("SELECT COUNT(id) AS total_reports FROM report_logs");
    $totalReportsGenerated = $stmt->fetch(PDO::FETCH_ASSOC)['total_reports'];

    // Fetch last report generated timestamp
    $stmt = $pdo->query("SELECT generated_at FROM report_logs ORDER BY generated_at DESC LIMIT 1");
    $lastReportGenerated = $stmt->fetch(PDO::FETCH_ASSOC)['generated_at'] ?? null;

} catch (PDOException $e) {
    error_log("Reports Page DB error: " . $e->getMessage());
    echo "<div class='text-center p-4 bg-red-100 text-red-700'>A database error occurred. Please try again later.</div>";
    exit;
}

// AJAX handler for generating and logging reports
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
    $action = $_POST['action'] ?? '';
    $reportType = $_POST['reportType'] ?? '';
    $response = ['success' => false, 'message' => ''];

    if ($action === 'generateReport' && in_array($reportType, ['User', 'Content', 'Financial'])) {
        try {
            // Simulate report generation process
            sleep(1);

            // Log the report generation to the database
            $stmt = $pdo->prepare("INSERT INTO report_logs (report_type, generated_by) VALUES (?, ?)");
            $stmt->execute([$reportType, $superadminId]);

            $response['success'] = true;
            $response['message'] = "Successfully generated and logged the {$reportType} report.";
        } catch (PDOException $e) {
            error_log("Report generation logging error: " . $e->getMessage());
            $response['message'] = "Database error during logging.";
        }
    } else {
        $response['message'] = "Invalid action or report type.";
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
    <title>Reports | Litify Superadmin</title>
    <script src="https://cdn.tailwindcss.com"></script>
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
        * { box-sizing: border-box; }
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap');
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; display: flex; min-height: 100vh; }
        .sidebar { transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1); }
        .sidebar-item { transition: all 0.2s ease; }
        .sidebar-item:hover { transform: translateX(4px); }
        .card-hover:hover { transform: translateY(-5px); box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04); }
        .floating-btn { box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05); transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1); }
        .floating-btn:hover { transform: scale(1.1) rotate(5deg); }
        .badge-pulse { animation: pulse 2s infinite; }
        @keyframes pulse {
            0% { box-shadow: 0 0 0 0 rgba(79, 70, 229, 0.7); }
            70% { box-shadow: 0 0 0 10px rgba(79, 70, 229, 0); }
            100% { box-shadow: 0 0 0 0 rgba(79, 70, 229, 0); }
        }
        @media (max-width: 768px) {
            body { flex-direction: column; }
            .sidebar { transform: translateX(-100%); z-index: 50; position: fixed; height: 100vh; }
            .sidebar-open { transform: translateX(0); }
            .overlay { display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0, 0, 0, 0.5); z-index: 40; }
            .overlay-open { display: block; }
            .main-content-wrapper { margin-left: 0; width: 100%; }
            .main-scrollable-content { padding-top: 4rem; }
        }
        @media (min-width: 768px) {
            .sidebar { position: fixed; height: 100vh; overflow-y: auto; }
            .main-content-wrapper { margin-left: 16rem; flex-grow: 1; display: flex; flex-direction: column; min-height: 100vh; position: relative; z-index: 1; }
            .desktop-header { position: fixed; top: 0; left: 16rem; width: calc(100% - 16rem); z-index: 30; padding-top: 1rem; padding-bottom: 1rem; }
            .main-scrollable-content { flex-grow: 1; overflow-y: auto; padding-top: 7rem; }
        }
        .modal { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background-color: rgba(0, 0, 0, 0.5); display: flex; justify-content: center; align-items: center; z-index: 1000; }
        .modal-content { background-color: white; padding: 2rem; border-radius: 0.5rem; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05); max-width: 90%; width: 600px; max-height: 90vh; overflow-y: auto; }
        .form-input-field { @apply block w-full rounded-md border-gray-300 shadow-sm focus:border-litify-primary focus:ring-litify-primary sm:text-sm; }
        textarea.form-input-field { @apply min-h-[5rem]; }
    </style>
</head>
<body class="bg-litify-light">
    <div id="overlay" class="overlay"></div>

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
                <a href="reports.php" class="sidebar-item flex items-center px-4 py-3 text-sm font-medium rounded-lg bg-litify-primary bg-opacity-10 text-litify-primary">
                    <i class="fas fa-chart-bar mr-3 text-litify-primary"></i>
                    <span>Reports</span>
                </a>
            </div>
        </nav>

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

        <div class="p-4 hidden md:block">
            <a href="../auth/logout.php" class="block w-full text-center py-2 px-4 rounded-md bg-red-600 hover:bg-red-700 text-white font-medium shadow-sm">
                <i class="fas fa-sign-out-alt mr-2"></i> Log Out
            </a>
        </div>
    </div>

    <div class="main-content-wrapper w-full">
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
                    <div class="flex items-center space-x-2">
                        <img class="w-8 h-8 rounded-full"
                             src="https://placehold.co/256x256/4f46e5/ffffff?text=<?= substr(htmlspecialchars($superadminName), 0, 1) ?>"
                             alt="Admin profile">
                    </div>
                </div>
            </div>
        </div>

        <header class="desktop-header hidden md:block bg-white shadow-sm">
            <div class="max-w-7xl mx-auto px-6 py-4 flex items-center justify-between">
                <h1 class="text-2xl font-bold text-litify-dark">Reports</h1>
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

         <main class="main-scrollable-content max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-0 mt-20 md:mt-15">
            <div class="bg-gradient-to-r from-litify-primary to-litify-secondary rounded-xl shadow-md overflow-hidden mb-8 mt-4">
                <div class="p-6 md:p-8">
                    <div class="flex flex-col md:flex-row md:items-center md:justify-between">
                        <div class="mb-4 md:mb-0">
                            <h2 class="text-2xl font-bold text-white">Platform Reports</h2>
                            <p class="mt-1 text-litify-light text-opacity-90">Generate and analyze key platform data</p>
                        </div>
                        <div class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-litify-primary bg-white">
                            <i class="fas fa-chart-line mr-2"></i> Report Hub
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6 mb-8">
                <div class="card-hover bg-white rounded-xl shadow-sm overflow-hidden transition duration-300">
                    <div class="p-6">
                        <div class="flex items-center">
                            <div class="p-3 rounded-lg bg-blue-100 text-blue-600">
                                <i class="fas fa-file-invoice text-xl"></i>
                            </div>
                            <div class="ml-5">
                                <p class="text-sm font-medium text-gray-500 truncate">Reports Generated</p>
                                <h3 class="text-2xl font-semibold text-litify-dark mt-1"><?= number_format($totalReportsGenerated) ?></h3>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card-hover bg-white rounded-xl shadow-sm overflow-hidden transition duration-300">
                    <div class="p-6">
                        <div class="flex items-center">
                            <div class="p-3 rounded-lg bg-purple-100 text-purple-600">
                                <i class="fas fa-history text-xl"></i>
                            </div>
                            <div class="ml-5">
                                <p class="text-sm font-medium text-gray-500 truncate">Last Report</p>
                                <h3 class="text-md font-semibold text-litify-dark mt-1">
                                    <?php if ($lastReportGenerated): ?>
                                        <?= date('M d, Y \a\t h:i A', strtotime($lastReportGenerated)) ?>
                                    <?php else: ?>
                                        N/A
                                    <?php endif; ?>
                                </h3>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card-hover bg-white rounded-xl shadow-sm overflow-hidden transition duration-300">
                    <div class="p-6">
                        <div class="flex items-center">
                            <div class="p-3 rounded-lg bg-green-100 text-green-600">
                                <i class="fas fa-calendar-alt text-xl"></i>
                            </div>
                            <div class="ml-5">
                                <p class="text-sm font-medium text-gray-500 truncate">Next Scheduled</p>
                                <h3 class="text-md font-semibold text-litify-dark mt-1">Mon, Aug 25, 2025</h3>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8">
                <div class="bg-white rounded-xl shadow-sm overflow-hidden">
                    <div class="px-6 py-5 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-litify-dark">User Reports</h3>
                    </div>
                    <div class="p-6 space-y-4">
                        <p class="text-gray-600 text-sm">Generate comprehensive reports on user registrations, activity, roles, and verification statuses.</p>
                        <button onclick="generateReport('User')" class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-white bg-litify-primary hover:bg-litify-secondary">
                            <i class="fas fa-download mr-2"></i> Generate User Report
                        </button>
                        <div id="userReportMessage" class="hidden mt-3 p-3 rounded text-sm"></div>
                    </div>
                </div>

                <div class="bg-white rounded-xl shadow-sm overflow-hidden">
                    <div class="px-6 py-5 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-litify-dark">Content Reports</h3>
                    </div>
                    <div class="p-6 space-y-4">
                        <p class="text-gray-600 text-sm">Create reports detailing post performance, categories, views, and engagement metrics.</p>
                        <button onclick="generateReport('Content')" class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-white bg-litify-primary hover:bg-litify-secondary">
                            <i class="fas fa-download mr-2"></i> Generate Content Report
                        </button>
                        <div id="contentReportMessage" class="hidden mt-3 p-3 rounded text-sm"></div>
                    </div>
                </div>

                <div class="bg-white rounded-xl shadow-sm overflow-hidden lg:col-span-2">
                    <div class="px-6 py-5 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-litify-dark">Financial Reports</h3>
                    </div>
                    <div class="p-6 space-y-4">
                        <p class="text-gray-600 text-sm">Access detailed financial summaries, including revenue, transactions, and payment statuses.</p>
                        <button onclick="generateReport('Financial')" class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-white bg-litify-primary hover:bg-litify-secondary">
                            <i class="fas fa-download mr-2"></i> Generate Financial Report
                        </button>
                        <div id="financialReportMessage" class="hidden mt-3 p-3 rounded text-sm"></div>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <div class="fixed bottom-6 right-6 z-30">
        <a href="settings.php" class="floating-btn p-5 bg-litify-primary text-white rounded-full shadow-lg hover:bg-litify-secondary">
            <i class="fas fa-cog text-xl"></i>
        </a>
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

        // --- Message Box Function for report sections ---
        function showSectionMessage(messageBoxId, type, message) {
            const messageBox = document.getElementById(messageBoxId);
            messageBox.classList.remove('hidden', 'bg-red-100', 'text-red-700', 'bg-green-100', 'text-green-700', 'bg-blue-100', 'text-blue-700');
            messageBox.innerHTML = `<p>${message}</p>`;

            if (type === 'success') {
                messageBox.classList.add('bg-green-100', 'text-green-700');
            } else if (type === 'error') {
                messageBox.classList.add('bg-red-100', 'text-red-700');
            } else if (type === 'info') {
                messageBox.classList.add('bg-blue-100', 'text-blue-700');
            }
            messageBox.classList.remove('hidden');

            // Hide message after a few seconds
            setTimeout(() => {
                messageBox.classList.add('hidden');
            }, 3000);
        }

        // --- Report Generation Logic (Client-side simulation) ---
        function generateReport(reportType) {
            const messageBoxId = reportType.toLowerCase() + 'ReportMessage';
            showSectionMessage(messageBoxId, 'info', `Requesting ${reportType} report...`);

            const formData = new FormData();
            formData.append('action', 'generateReport');
            formData.append('reportType', reportType);

            fetch('reports.php', {
                method: 'POST',
                body: formData,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    showSectionMessage(messageBoxId, 'success', `Successfully generated ${reportType} report!`);
                    // Reload the page or update the UI to reflect the new data
                    setTimeout(() => window.location.reload(), 1500);
                } else {
                    showSectionMessage(messageBoxId, 'error', `Failed to generate ${reportType} report: ${data.message}`);
                }
            })
            .catch(error => {
                console.error('Error generating report:', error);
                showSectionMessage(messageBoxId, 'error', `An unexpected error occurred while generating ${reportType} report.`);
            });
        }
    </script>
</body>
</html>