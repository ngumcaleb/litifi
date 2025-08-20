<?php
// file: users/real-estate.php
// This page displays a list of real estate listings.

// Start a session to access user login data
session_start();

// Include your database connection
require_once '../includes/db.php'; // Adjust path if your db.php is in a different location

// Check if a user is logged in
$isLoggedIn = isset($_SESSION['user_id']);
$userName = $isLoggedIn ? htmlspecialchars($_SESSION['user_name']) : null;
$userEmail = $isLoggedIn ? htmlspecialchars($_SESSION['user_email']) : null;

// Helper function to format time
function time_elapsed_string($datetime, $full = false) {
    $now = new DateTime;
    $ago = new DateTime($datetime);
    $diff = $now->diff($ago);
    $string = array('y' => 'year', 'm' => 'month', 'w' => 'week', 'd' => 'day', 'h' => 'hour', 'i' => 'minute', 's' => 'second');
    foreach ($string as $k => &$v) {
        if ($diff->$k) {
            $v = $diff->$k . ' ' . $v . ($diff->$k > 1 ? 's' : '');
        } else {
            unset($string[$k]);
        }
    }
    if (!$full) $string = array_slice($string, 0, 1);
    return $string ? implode(', ', $string) . ' ago' : 'just now';
}

// --- Fetch real estate data from the database ---
$properties = [];
$searchQuery = $_GET['q'] ?? '';
$typeFilter = $_GET['type'] ?? '';
$priceFilter = $_GET['price'] ?? '';

// Pagination variables
$itemsPerPage = 10;
$currentPage = $_GET['page'] ?? 1;
$offset = ($currentPage - 1) * $itemsPerPage;

try {
    $sql = "SELECT p.*, c.name as category_name, c.slug as category_slug
            FROM posts p
            LEFT JOIN categories c ON p.category_id = c.id
            WHERE p.is_approved = 1 AND p.post_type = 'real_estate'";
    
    $params = [];

    if (!empty($searchQuery)) {
        $sql .= " AND p.title LIKE ?";
        $params[] = "%" . $searchQuery . "%";
    }

    if (!empty($typeFilter)) {
        $sql .= " AND p.property_type = ?";
        $params[] = $typeFilter;
    }
    
    // Price filter logic
    if (!empty($priceFilter)) {
        switch ($priceFilter) {
            case 'under-100k':
                $sql .= " AND p.price < 100000";
                break;
            case '100k-250k':
                $sql .= " AND p.price >= 100000 AND p.price <= 250000";
                break;
            case '250k-500k':
                $sql .= " AND p.price >= 250000 AND p.price <= 500000";
                break;
            case '500k-1m':
                $sql .= " AND p.price >= 500000 AND p.price <= 1000000";
                break;
            case 'over-1m':
                $sql .= " AND p.price > 1000000";
                break;
        }
    }
    
    $sql .= " ORDER BY p.created_at DESC LIMIT ? OFFSET ?";
    $params[] = $itemsPerPage;
    $params[] = $offset;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $properties = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log("Real estate listings DB error: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Litify | Real Estate Listings</title>
    
    <script src="https://cdn.tailwindcss.com"></script>
    
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Playfair+Display:wght@700&display=swap" rel="stylesheet">
    
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['Inter', 'sans-serif'],
                        serif: ['Playfair Display', 'serif'],
                    },
                    colors: {
                        primary: {
                            50: '#f0f9ff',
                            100: '#e0f2fe',
                            200: '#bae6fd',
                            300: '#7dd3fc',
                            400: '#38bdf8',
                            500: '#0ea5e9',
                            600: '#0284c7',
                            700: '#0369a1',
                            800: '#075985',
                            900: '#0c4a6e',
                        },
                        secondary: {
                            50: '#f5f3ff',
                            100: '#ede9fe',
                            200: '#ddd6fe',
                            300: '#c4b5fd',
                            400: '#a78bfa',
                            500: '#8b5cf6',
                            600: '#7c3aed',
                            700: '#6d28d9',
                            800: '#5b21b6',
                            900: '#4c1d95',
                        },
                        green: {
                            50: '#f0fdf4',
                            100: '#dcfce7',
                            200: '#bbf7d0',
                            300: '#86efac',
                            400: '#4ade80',
                            500: '#22c55e',
                            600: '#16a34a',
                            700: '#15803d',
                            800: '#166534',
                            900: '#14532d',
                        },
                        blue: {
                            50: '#eff6ff',
                            100: '#dbeafe',
                            200: '#bfdbfe',
                            300: '#93c5fd',
                            400: '#60a5fa',
                            500: '#3b82f6',
                            600: '#2563eb',
                            700: '#1d4ed8',
                            800: '#1e40af',
                            900: '#1e3a8a',
                        },
                    }
                }
            }
        }
    </script>
    <style>
        .hero-gradient {
            background: linear-gradient(135deg, rgba(22, 163, 74, 0.1) 0%, rgba(5, 150, 105, 0.1) 100%);
        }
        .property-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1);
        }
        .filter-chip {
            transition: all 0.2s ease;
        }
        .filter-chip:hover {
            transform: scale(1.05);
        }
        .floating-btn {
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
            transition: all 0.3s ease;
        }
        .floating-btn:hover {
            transform: scale(1.1);
        }
        .property-image {
            height: 200px;
            object-fit: cover;
            width: 100%;
        }
        .amenity-icon {
            width: 24px;
            height: 24px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
    </style>
</head>
<body class="bg-gray-50 font-sans antialiased">
    <nav class="bg-white shadow-sm sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex justify-between h-16">
                <div class="flex items-center">
                    <a href="../index.php" class="flex-shrink-0 flex items-center">
                        <svg class="h-8 w-8 text-primary-600" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M12 2L3 7V17L12 22L21 17V7L12 2Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M12 22V12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M7 12L17 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        <span class="ml-2 text-xl font-bold text-gray-900">Litify</span>
                    </a>
                    <div class="hidden sm:ml-6 sm:flex sm:space-x-8">
                        <a href="../index.php" class="border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium">
                            Home
                        </a>
                        <a href="jobs.php" class="border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium">
                            Jobs
                        </a>
                        <a href="products.php" class="border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium">
                            Products
                        </a>
                        <a href="real-estate.php" class="border-green-500 text-gray-900 inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium">
                            Real Estate
                        </a>
                        <a href="businesses.php" class="border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium">
                            Businesses
                        </a>
                        <a href="listings.php" class="border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium">
                            Listings
                        </a>
                        <a href="about.php" class="border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium">
                            About
                        </a>
                        <a href="contact.php" class="border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700 inline-flex items-center px-1 pt-1 border-b-2 text-sm font-medium">
                            Contact
                        </a>
                    </div>
                </div>
                <div class="hidden sm:ml-6 sm:flex sm:items-center">
                    <?php if ($isLoggedIn): ?>
                        <span class="text-gray-700 text-sm font-medium mr-4">Welcome, <?= $userName ?></span>
                        <a href="dashboard.php" class="bg-primary-600 text-white px-4 py-2 rounded-md text-sm font-medium hover:bg-primary-700 transition duration-150 ease-in-out">
                            Dashboard
                        </a>
                    <?php else: ?>
                        <a href="login.php" class="text-gray-500 hover:text-gray-700 px-3 py-2 rounded-md text-sm font-medium hidden md:block">Log In</a>
                        <a href="signup.php" class="ml-4 bg-primary-600 text-white px-4 py-2 rounded-md text-sm font-medium hover:bg-primary-700 transition duration-150 ease-in-out">
                            Get Started
                        </a>
                    <?php endif; ?>
                </div>
                <div class="-mr-2 flex items-center sm:hidden">
                    <button type="button" class="inline-flex items-center justify-center p-2 rounded-md text-gray-400 hover:text-gray-500 hover:bg-gray-100 focus:outline-none focus:ring-2 focus:ring-inset focus:ring-primary-500" aria-controls="mobile-menu" aria-expanded="false" id="mobile-menu-button">
                        <span class="sr-only">Open main menu</span>
                        <svg class="block h-6 w-6" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                        </svg>
                        <svg class="hidden h-6 w-6" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>
            </div>
        </div>
        
        <div class="hidden sm:hidden" id="mobile-menu">
            <div class="pt-2 pb-3 space-y-1">
                <a href="../index.php" class="border-transparent text-gray-500 hover:bg-gray-50 hover:border-gray-300 hover:text-gray-700 block pl-3 pr-4 py-2 border-l-4 text-base font-medium">Home</a>
                <a href="jobs.php" class="border-transparent text-gray-500 hover:bg-gray-50 hover:border-gray-300 hover:text-gray-700 block pl-3 pr-4 py-2 border-l-4 text-base font-medium">Jobs</a>
                <a href="products.php" class="border-transparent text-gray-500 hover:bg-gray-50 hover:border-gray-300 hover:text-gray-700 block pl-3 pr-4 py-2 border-l-4 text-base font-medium">Products</a>
                <a href="real-estate.php" class="bg-green-50 border-green-500 text-green-700 block pl-3 pr-4 py-2 border-l-4 text-base font-medium">Real Estate</a>
                <a href="businesses.php" class="border-transparent text-gray-500 hover:bg-gray-50 hover:border-gray-300 hover:text-gray-700 block pl-3 pr-4 py-2 border-l-4 text-base font-medium">Businesses</a>
                <a href="listings.php" class="border-transparent text-gray-500 hover:bg-gray-50 hover:border-gray-300 hover:text-gray-700 block pl-3 pr-4 py-2 border-l-4 text-base font-medium">Listings</a>
                <a href="about.php" class="border-transparent text-gray-500 hover:bg-gray-50 hover:border-gray-300 hover:text-gray-700 block pl-3 pr-4 py-2 border-l-4 text-base font-medium">About</a>
                <a href="contact.php" class="border-transparent text-gray-500 hover:bg-gray-50 hover:border-gray-300 hover:text-gray-700 block pl-3 pr-4 py-2 border-l-4 text-base font-medium">Contact</a>
            </div>
            <div class="pt-4 pb-3 border-t border-gray-200">
                <?php if ($isLoggedIn): ?>
                    <div class="flex items-center px-4">
                        <div class="flex-shrink-0">
                            <img class="h-10 w-10 rounded-full" src="https://images.unsplash.com/photo-1472099645785-5658abf4ff4e?ixlib=rb-1.2.1&ixid=eyJhcHBfaWQiOjEyMDd9&auto=format&fit=facearea&facepad=2&w=256&h=256&q=80" alt="User profile">
                        </div>
                        <div class="ml-3">
                            <div class="text-base font-medium text-gray-800"><?= $userName ?></div>
                            <div class="text-sm font-medium text-gray-500"><?= $userEmail ?></div>
                        </div>
                    </div>
                    <div class="mt-3 space-y-1">
                        <a href="dashboard.php" class="block px-4 py-2 text-base font-medium text-gray-500 hover:text-gray-800 hover:bg-gray-100">Dashboard</a>
                        <a href="logout.php" class="block px-4 py-2 text-base font-medium text-gray-500 hover:text-gray-800 hover:bg-gray-100">Sign out</a>
                    </div>
                <?php else: ?>
                    <div class="mt-3 space-y-1">
                        <a href="login.php" class="block px-4 py-2 text-base font-medium text-gray-500 hover:text-gray-800 hover:bg-gray-100">Sign in</a>
                        <a href="signup.php" class="block px-4 py-2 text-base font-medium text-gray-500 hover:text-gray-800 hover:bg-gray-100">Get started</a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </nav>
    
    <div class="hero-gradient">
        <div class="max-w-7xl mx-auto py-12 px-4 sm:py-16 sm:px-6 lg:px-8">
            <div class="text-center">
                <h1 class="text-3xl font-extrabold tracking-tight text-gray-900 sm:text-4xl md:text-5xl">
                    <span class="block">Find Your Dream</span>
                    <span class="block text-green-600">Property Today</span>
                </h1>
                <p class="mt-3 max-w-md mx-auto text-base text-gray-600 sm:text-lg md:mt-5 md:text-xl md:max-w-3xl">
                    Browse verified real estate listings from trusted agents and homeowners.
                </p>
            </div>
        </div>
    </div>
    
    <div class="bg-white shadow-sm">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
            <form action="real-estate.php" method="GET" class="flex flex-col md:flex-row md:items-center md:justify-between">
                <div class="w-full md:w-1/3 mb-4 md:mb-0">
                    <div class="relative">
                        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                            <i class="fas fa-search text-gray-400"></i>
                        </div>
                        <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" class="block w-full pl-10 pr-3 py-2 border border-gray-300 rounded-md leading-5 bg-white placeholder-gray-500 focus:outline-none focus:ring-green-500 focus:border-green-500 sm:text-sm" placeholder="Search properties...">
                    </div>
                </div>
                
                <div class="flex flex-wrap items-center space-x-2 mt-2 md:mt-0">
                    <div class="relative">
                        <select name="type" class="appearance-none bg-white border border-gray-300 rounded-md pl-3 pr-8 py-2 text-base focus:outline-none focus:ring-green-500 focus:border-green-500 sm:text-sm">
                            <option value="">Any Type</option>
                            <option value="House" <?= $typeFilter == 'House' ? 'selected' : '' ?>>House</option>
                            <option value="Apartment" <?= $typeFilter == 'Apartment' ? 'selected' : '' ?>>Apartment</option>
                            <option value="Condo" <?= $typeFilter == 'Condo' ? 'selected' : '' ?>>Condo</option>
                            <option value="Land" <?= $typeFilter == 'Land' ? 'selected' : '' ?>>Land</option>
                            <option value="Commercial" <?= $typeFilter == 'Commercial' ? 'selected' : '' ?>>Commercial</option>
                        </select>
                        <div class="pointer-events-none absolute inset-y-0 right-0 flex items-center px-2 text-gray-700">
                            <i class="fas fa-chevron-down"></i>
                        </div>
                    </div>
                    
                    <div class="relative">
                        <select name="price" class="appearance-none bg-white border border-gray-300 rounded-md pl-3 pr-8 py-2 text-base focus:outline-none focus:ring-green-500 focus:border-green-500 sm:text-sm">
                            <option value="">Any Price</option>
                            <option value="under-100k" <?= $priceFilter == 'under-100k' ? 'selected' : '' ?>>Under $100,000</option>
                            <option value="100k-250k" <?= $priceFilter == '100k-250k' ? 'selected' : '' ?>>$100,000 - $250,000</option>
                            <option value="250k-500k" <?= $priceFilter == '250k-500k' ? 'selected' : '' ?>>$250,000 - $500,000</option>
                            <option value="500k-1m" <?= $priceFilter == '500k-1m' ? 'selected' : '' ?>>$500,000 - $1M</option>
                            <option value="over-1m" <?= $priceFilter == 'over-1m' ? 'selected' : '' ?>>Over $1M</option>
                        </select>
                        <div class="pointer-events-none absolute inset-y-0 right-0 flex items-center px-2 text-gray-700">
                            <i class="fas fa-chevron-down"></i>
                        </div>
                    </div>
                    
                    <button type="submit" class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-white bg-green-600 hover:bg-green-700 mt-2 md:mt-0">
                        <i class="fas fa-filter mr-2"></i> Filter
                    </button>
                </div>
            </form>
        </div>
    </div>
    
    <div class="bg-gray-50 py-12">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="lg:text-center mb-10">
                <h2 class="text-base text-green-600 font-semibold tracking-wide uppercase">Featured</h2>
                <p class="mt-2 text-3xl leading-8 font-extrabold tracking-tight text-gray-900 sm:text-4xl">
                    Premium Property Listings
                </p>
                <p class="mt-4 max-w-2xl text-xl text-gray-500 lg:mx-auto">
                    Verified properties from trusted real estate agents
                </p>
            </div>
            
            <div class="mt-10 grid grid-cols-1 gap-8 sm:grid-cols-2 lg:grid-cols-3">
                <?php if (!empty($properties)): ?>
                    <?php foreach ($properties as $property): ?>
                        <div class="property-card bg-white overflow-hidden shadow rounded-lg transition duration-150 ease-in-out">
                            <div class="relative">
                                <img src="<?= htmlspecialchars($property['image_url'] ?? 'https://via.placeholder.com/800x600.png?text=Property') ?>" alt="<?= htmlspecialchars($property['title']) ?>" class="property-image">
                                <div class="absolute top-0 right-0 bg-green-600 text-white text-xs font-bold px-2 py-1 m-2 rounded">
                                    <?= htmlspecialchars($property['property_type']) ?>
                                </div>
                                <div class="absolute bottom-0 left-0 right-0 bg-gradient-to-t from-black to-transparent p-4">
                                    <div class="text-white font-bold text-lg">$<?= number_format($property['price'] ?? 0) ?></div>
                                </div>
                            </div>
                            <div class="px-4 py-5 sm:p-6">
                                <h3 class="text-lg font-medium text-gray-900"><?= htmlspecialchars($property['title']) ?></h3>
                                <div class="mt-2 flex items-center text-sm text-gray-500">
                                    <i class="fas fa-map-marker-alt mr-1.5 flex-shrink-0 text-gray-400"></i>
                                    <span class="truncate"><?= htmlspecialchars($property['location']) ?></span>
                                </div>
                                <div class="mt-4 grid grid-cols-3 gap-2">
                                    <div class="flex items-center text-sm text-gray-500">
                                        <div class="amenity-icon mr-1.5 text-gray-400">
                                            <i class="fas fa-bed"></i>
                                        </div>
                                        <span><?= htmlspecialchars($property['beds'] ?? '-') ?> beds</span>
                                    </div>
                                    <div class="flex items-center text-sm text-gray-500">
                                        <div class="amenity-icon mr-1.5 text-gray-400">
                                            <i class="fas fa-bath"></i>
                                        </div>
                                        <span><?= htmlspecialchars($property['baths'] ?? '-') ?> baths</span>
                                    </div>
                                    <div class="flex items-center text-sm text-gray-500">
                                        <div class="amenity-icon mr-1.5 text-gray-400">
                                            <i class="fas fa-ruler-combined"></i>
                                        </div>
                                        <span><?= htmlspecialchars($property['sqft'] ?? '-') ?> sqft</span>
                                    </div>
                                </div>
                                <div class="mt-4 flex justify-between items-center">
                                    <div class="text-xs text-gray-500">
                                        <i class="fas fa-eye mr-1"></i> <?= htmlspecialchars($property['views'] ?? 0) ?> views • Posted <?= time_elapsed_string($property['created_at']) ?>
                                    </div>
                                    <div class="flex items-center">
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">
                                            Verified
                                        </span>
                                    </div>
                                </div>
                                <div class="mt-4">
                                    <a href="real-estate-detail.php?id=<?= htmlspecialchars($property['id']) ?>" class="w-full inline-flex justify-center items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-white bg-green-600 hover:bg-green-700">
                                        View Details
                                    </a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="col-span-full text-center p-8 bg-gray-100 rounded-lg">
                        <p class="text-gray-500 font-medium">No real estate listings found.</p>
                    </div>
                <?php endif; ?>
            </div>
            
            <div class="mt-10 text-center">
                <a href="#" class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-white bg-green-600 hover:bg-green-700">
                    Load more properties
                    <i class="fas fa-arrow-down ml-2"></i>
                </a>
            </div>
        </div>
    </div>
    
    <div class="bg-white py-12">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="lg:text-center">
                <h2 class="text-base text-green-600 font-semibold tracking-wide uppercase">Why Litify</h2>
                <p class="mt-2 text-3xl leading-8 font-extrabold tracking-tight text-gray-900 sm:text-4xl">
                    The Best Way to Find Your Property
                </p>
                <p class="mt-4 max-w-2xl text-xl text-gray-500 lg:mx-auto">
                    We connect you with verified listings and trusted agents
                </p>
            </div>
            
            <div class="mt-10">
                <div class="space-y-10 md:space-y-0 md:grid md:grid-cols-3 md:gap-x-8 md:gap-y-10">
                    <div class="relative">
                        <div class="absolute flex items-center justify-center h-12 w-12 rounded-md bg-green-500 text-white">
                            <i class="fas fa-check-circle text-xl"></i>
                        </div>
                        <div class="ml-16">
                            <h3 class="text-lg leading-6 font-medium text-gray-900">Verified Listings</h3>
                            <p class="mt-2 text-base text-gray-500">
                                All properties are verified by our team to ensure accuracy and legitimacy.
                            </p>
                        </div>
                    </div>
                    
                    <div class="relative">
                        <div class="absolute flex items-center justify-center h-12 w-12 rounded-md bg-green-500 text-white">
                            <i class="fas fa-shield-alt text-xl"></i>
                        </div>
                        <div class="ml-16">
                            <h3 class="text-lg leading-6 font-medium text-gray-900">Trusted Agents</h3>
                            <p class="mt-2 text-base text-gray-500">
                                Work with verified real estate professionals with proven track records.
                            </p>
                        </div>
                    </div>
                    
                    <div class="relative">
                        <div class="absolute flex items-center justify-center h-12 w-12 rounded-md bg-green-500 text-white">
                            <i class="fas fa-chart-line text-xl"></i>
                        </div>
                        <div class="ml-16">
                            <h3 class="text-lg leading-6 font-medium text-gray-900">Market Insights</h3>
                            <p class="mt-2 text-base text-gray-500">
                                Get access to neighborhood data and pricing trends for informed decisions.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <div class="bg-primary-50">
        <div class="max-w-7xl mx-auto py-12 px-4 sm:px-6 lg:px-8 lg:flex lg:items-center lg:justify-between">
            <h2 class="text-3xl font-extrabold tracking-tight text-gray-900 sm:text-4xl">
                <span class="block">Ready to find your next opportunity?</span>
                <span class="block gradient-text">Create your profile today.</span>
            </h2>
            <div class="mt-8 flex lg:mt-0 lg:flex-shrink-0">
                <div class="inline-flex rounded-md shadow">
                    <a href="signup.php" class="inline-flex items-center justify-center px-5 py-3 border border-transparent text-base font-medium rounded-md text-white bg-primary-600 hover:bg-primary-700">
                        Get Started
                    </a>
                </div>
                <div class="ml-3 inline-flex rounded-md shadow">
                    <a href="about.php" class="inline-flex items-center justify-center px-5 py-3 border border-transparent text-base font-medium rounded-md text-primary-600 bg-white hover:bg-primary-50">
                        Learn more
                    </a>
                </div>
            </div>
        </div>
    </div>
    
    <footer class="bg-gray-800">
        <div class="max-w-7xl mx-auto py-12 px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-2 md:grid-cols-4 gap-8">
                <div>
                    <h3 class="text-sm font-semibold text-gray-400 tracking-wider uppercase">Product</h3>
                    <ul class="mt-4 space-y-4">
                        <li>
                            <a href="#" class="text-base text-gray-300 hover:text-white"> Features </a>
                        </li>
                        <li>
                            <a href="#" class="text-base text-gray-300 hover:text-white"> Pricing </a>
                        </li>
                        <li>
                            <a href="listings.php" class="text-base text-gray-300 hover:text-white"> Listings </a>
                        </li>
                        <li>
                            <a href="businesses.php" class="text-base text-gray-300 hover:text-white"> Businesses </a>
                        </li>
                    </ul>
                </div>
                <div>
                    <h3 class="text-sm font-semibold text-gray-400 tracking-wider uppercase">Company</h3>
                    <ul class="mt-4 space-y-4">
                        <li>
                            <a href="about.php" class="text-base text-gray-300 hover:text-white"> About </a>
                        </li>
                        <li>
                            <a href="blog.php" class="text-base text-gray-300 hover:text-white"> Blog </a>
                        </li>
                        <li>
                            <a href="careers.php" class="text-base text-gray-300 hover:text-white"> Careers </a>
                        </li>
                    </ul>
                </div>
                <div>
                    <h3 class="text-sm font-semibold text-gray-400 tracking-wider uppercase">Legal</h3>
                    <ul class="mt-4 space-y-4">
                        <li>
                            <a href="privacy.php" class="text-base text-gray-300 hover:text-white"> Privacy </a>
                        </li>
                        <li>
                            <a href="terms.php" class="text-base text-gray-300 hover:text-white"> Terms </a>
                        </li>
                        <li>
                            <a href="cookie-policy.php" class="text-base text-gray-300 hover:text-white"> Cookie Policy </a>
                        </li>
                    </ul>
                </div>
                <div>
                    <h3 class="text-sm font-semibold text-gray-400 tracking-wider uppercase">Connect</h3>
                    <ul class="mt-4 space-y-4">
                        <li>
                            <a href="contact.php" class="text-base text-gray-300 hover:text-white"> Contact </a>
                        </li>
                        <li>
                            <a href="#" class="text-base text-gray-300 hover:text-white"> Facebook </a>
                        </li>
                        <li>
                            <a href="#" class="text-base text-gray-300 hover:text-white"> Twitter </a>
                        </li>
                        <li>
                            <a href="#" class="text-base text-gray-300 hover:text-white"> LinkedIn </a>
                        </li>
                    </ul>
                </div>
            </div>
            <div class="mt-8 border-t border-gray-700 pt-8 md:flex md:items-center md:justify-between">
                <div class="flex space-x-6 md:order-2">
                    <a href="#" class="text-gray-400 hover:text-gray-300">
                        <i class="fab fa-facebook-f"></i>
                    </a>
                    <a href="#" class="text-gray-400 hover:text-gray-300">
                        <i class="fab fa-instagram"></i>
                    </a>
                    <a href="#" class="text-gray-400 hover:text-gray-300">
                        <i class="fab fa-twitter"></i>
                    </a>
                    <a href="#" class="text-gray-400 hover:text-gray-300">
                        <i class="fab fa-linkedin-in"></i>
                    </a>
                </div>
                <p class="mt-8 text-base text-gray-400 md:mt-0 md:order-1">
                    &copy; <?= date('Y') ?> Litify. All rights reserved.
                </p>
            </div>
        </div>
    </footer>
    
    <div id="floating-btn" class="fixed bottom-6 right-6 <?php echo $isLoggedIn ? '' : 'hidden'; ?>">
        <button type="button" class="floating-btn p-4 bg-primary-600 text-white rounded-full shadow-lg hover:bg-primary-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-primary-500">
            <i class="fas fa-comment-dots text-xl"></i>
        </button>
    </div>
    
    <div id="message-modal" class="hidden fixed inset-0 overflow-y-auto z-50">
        <div class="flex items-end justify-center min-h-screen pt-4 px-4 pb-20 text-center sm:block sm:p-0">
            <div class="fixed inset-0 transition-opacity" aria-hidden="true">
                <div class="absolute inset-0 bg-gray-500 opacity-75"></div>
            </div>
            <span class="hidden sm:inline-block sm:align-middle sm:h-screen" aria-hidden="true">&#8203;</span>
            <div class="inline-block align-bottom bg-white rounded-lg px-4 pt-5 pb-4 text-left overflow-hidden shadow-xl transform transition-all sm:my-8 sm:align-middle sm:max-w-lg sm:w-full sm:p-6">
                <div>
                    <div class="mx-auto flex items-center justify-center h-12 w-12 rounded-full bg-primary-100">
                        <i class="fas fa-comment-dots text-primary-600"></i>
                    </div>
                    <div class="mt-3 text-center sm:mt-5">
                        <h3 class="text-lg leading-6 font-medium text-gray-900" id="modal-title">
                            Send a message
                        </h3>
                        <div class="mt-2">
                            <p class="text-sm text-gray-500">
                                Contact the business or listing owner directly.
                            </p>
                        </div>
                    </div>
                </div>
                <div class="mt-5 sm:mt-6">
                    <form action="message_handler.php" method="POST">
                        <div class="space-y-4">
                            <div>
                                <label for="name" class="block text-sm font-medium text-gray-700">Your Name</label>
                                <input type="text" name="name" id="name" class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-primary-500 focus:border-primary-500 sm:text-sm" placeholder="John Doe">
                            </div>
                            <div>
                                <label for="email" class="block text-sm font-medium text-gray-700">Email</label>
                                <input type="email" name="email" id="email" class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-primary-500 focus:border-primary-500 sm:text-sm" placeholder="you@example.com">
                            </div>
                            <div>
                                <label for="message" class="block text-sm font-medium text-gray-700">Message</label>
                                <textarea id="message" name="message" rows="3" class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-primary-500 focus:border-primary-500 sm:text-sm" placeholder="Your message here..."></textarea>
                            </div>
                        </div>
                        <div class="mt-5 sm:mt-6 sm:grid sm:grid-cols-2 sm:gap-3 sm:grid-flow-row-dense">
                            <button type="submit" class="w-full inline-flex justify-center rounded-md border border-transparent shadow-sm px-4 py-2 bg-primary-600 text-base font-medium text-white hover:bg-primary-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-primary-500 sm:col-start-2 sm:text-sm">
                                Send Message
                            </button>
                            <button type="button" id="cancel-message" class="mt-3 w-full inline-flex justify-center rounded-md border border-gray-300 shadow-sm px-4 py-2 bg-white text-base font-medium text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-primary-500 sm:mt-0 sm:col-start-1 sm:text-sm">
                                Cancel
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    
    <script>
        // Mobile menu toggle
        document.getElementById('mobile-menu-button').addEventListener('click', function() {
            const menu = document.getElementById('mobile-menu');
            const isHidden = menu.classList.contains('hidden');
            
            if (isHidden) {
                menu.classList.remove('hidden');
            } else {
                menu.classList.add('hidden');
            }
        });
        
        // Message modal toggle
        const floatingBtn = document.getElementById('floating-btn');
        const messageModal = document.getElementById('message-modal');
        const cancelBtn = document.getElementById('cancel-message');
        
        if (floatingBtn) {
            floatingBtn.addEventListener('click', function() {
                messageModal.classList.remove('hidden');
            });
        }
        
        if (cancelBtn) {
            cancelBtn.addEventListener('click', function() {
                messageModal.classList.add('hidden');
            });
        }
    </script>
</body>
</html>
