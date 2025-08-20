<?php
// file: auth/signup.php
// This file handles user registration without email verification.

// Include your database connection
require_once '../includes/db.php';


// Initialize response array to send back to JavaScript
$response = ['success' => false, 'errors' => []];

// Initialize variables from POST data or set defaults
$role = $_POST['role'] ?? 'user';
$email = trim($_POST['email'] ?? '');
$password = $_POST['password'] ?? '';
$confirmPassword = $_POST['confirmPassword'] ?? '';
// 'name' field from the form will be used for both user's full name and sub-admin's name
$name = trim($_POST['name'] ?? ''); 
$businessName = trim($_POST['businessName'] ?? '');
$categoryId = $_POST['categoryId'] ?? ''; // This should be category_id from the DB
$location = trim($_POST['location'] ?? '');
$phone = trim($_POST['phone'] ?? '');
$securityQuestion = trim($_POST['securityQuestion'] ?? '');
$securityAnswer = trim($_POST['securityAnswer'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // --- Server-side Validation ---

    // Common fields validation for all roles
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $response['errors'][] = "Please enter a valid email address.";
    }
    if (strlen($password) < 8) {
        $response['errors'][] = "Password must be at least 8 characters long.";
    }
    if ($password !== $confirmPassword) {
        $response['errors'][] = "Passwords do not match.";
    }
    if (!isset($_POST['terms'])) {
        $response['errors'][] = "You must agree to the Terms of Service and Privacy Policy.";
    }
    if (empty($securityQuestion) || empty($securityAnswer)) {
        $response['errors'][] = "Security question and answer are required.";
    }

    // Role-specific validation
    if ($role === 'user') {
        if (empty($name)) {
            $response['errors'][] = "Your full name is required for Regular User registration.";
        }
    } elseif ($role === 'subadmin') {
        if (empty($name)) {
            $response['errors'][] = "Your full name is required for Business Owner registration.";
        }
        if (empty($businessName)) {
            $response['errors'][] = "Business Name is required for Business Owner registration.";
        }
        if (empty($categoryId)) {
            $response['errors'][] = "Business Category is required for Business Owner registration.";
        }
        if (empty($location)) {
            $response['errors'][] = "Location is required for Business Owner registration.";
        }
        if (empty($phone)) {
            $response['errors'][] = "Phone Number is required for Business Owner registration.";
        }
    } else {
        // This case should ideally not be hit if client-side validation works,
        // but it's a good fallback for invalid role values.
        $response['errors'][] = "Invalid role selected. Please choose 'Regular User' or 'Business Owner'.";
    }

    // Check if email already exists in the database
    if (empty($response['errors'])) {
        try {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
            $stmt->execute([$email]);
            if ($stmt->fetch()) {
                $response['errors'][] = "An account with this email already exists. Please use a different email or log in.";
            }
        } catch (PDOException $e) {
            // Log the error for internal debugging
            error_log("Email existence check error: " . $e->getMessage());
            $response['errors'][] = "A database error occurred during email verification. Please try again.";
        }
    }

    // If no validation errors, proceed with database insertion
    if (empty($response['errors'])) {
        try {
            // Hash the password and security answer for secure storage
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $hashedSecurityAnswer = password_hash($securityAnswer, PASSWORD_DEFAULT);
            
            // Determine 'verified' status based on role as per your project flow:
            // Sub-admins need superadmin approval (0), normal users are auto-verified (1).
            $isVerifiedByAdmin = ($role === 'subadmin') ? 0 : 1;
            
            // Prepare the SQL INSERT statement
            $sql = "INSERT INTO users (role, name, business_name, email, phone, password, verified, subscription_status, category_id, location, security_question, security_answer, email_verified)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            
            $stmt = $pdo->prepare($sql);
            
            // Execute the INSERT statement with corresponding values
            $insertSuccess = $stmt->execute([
                $role, 
                $name, 
                $businessName, 
                $email, 
                $phone, 
                $hashedPassword, 
                $isVerifiedByAdmin,
                'pending', // Initial subscription status is always 'pending'
                ($role === 'subadmin' ? $categoryId : NULL), // category_id only relevant for subadmins
                $location,
                $securityQuestion,
                $hashedSecurityAnswer,
                1 // Email is considered verified since there is no verification step
            ]);

            if ($insertSuccess) {
                $response['success'] = true;
                $response['message'] = "Registration successful! You can now log in.";
                // Clear form data on successful registration (optional, AJAX might handle it)
                $email = $name = $businessName = $categoryId = $location = $phone = $securityQuestion = $securityAnswer = '';
            } else {
                $response['errors'][] = "An error occurred during registration. Please try again.";
            }

        } catch (PDOException $e) {
            // Log database errors for debugging
            error_log("User registration database error: " . $e->getMessage());
            $response['errors'][] = "A database error occurred during registration. Please try again.";
        }
    }

    // Send the JSON response back to the client-side JavaScript
    echo json_encode($response);
    exit; // Terminate script execution after sending JSON
}

// --- HTML structure for the signup form ---
// This part only runs if the request method is GET (i.e., first loading the page)
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register | Litify</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        /* Custom styles for the form elements */
        .role-card { transition: all 0.2s ease; border: 2px solid transparent; }
        .role-card:hover { transform: translateY(-3px); }
        .role-card.selected { border-color: #0ea5e9; background-color: #f0f9ff; }
        .form-input {
            padding: 0.75rem 1rem; /* Consistent padding */
            border: 1px solid #d1d5db; /* border-gray-300 */
            border-radius: 0.375rem; /* rounded-md */
            box-shadow: 0 1px 2px 0 rgba(0, 0, 0, 0.05); /* shadow-sm */
            width: 100%;
        }
        .form-input:focus {
            outline: none;
            border-color: #3b82f6; /* blue-500 */
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.2); /* ring-blue-500 with opacity */
        }
    </style>
</head>
<body class="bg-gray-50 min-h-screen font-sans">
<div class="min-h-screen flex flex-col">
    <!-- Header section with site logo and sign-in link -->
    <header class="bg-white shadow-sm py-4">
        <div class="container mx-auto px-4 flex justify-between items-center">
            <a href="../index.php" class="flex items-center">
                <i class="fas fa-cube text-blue-600 text-2xl mr-2"></i>
                <span class="text-xl font-bold text-gray-800">Litify</span>
            </a>
            <a href="login.php" class="text-blue-600 hover:text-blue-800">Sign In</a>
        </div>
    </header>

    <!-- Main content area for the registration form -->
    <main class="flex-grow">
        <div class="container mx-auto px-4 py-8 max-w-3xl">
            <div class="text-center mb-8">
                <h1 class="text-3xl font-bold text-gray-900 mb-2">Create Your Account</h1>
                <p class="text-gray-600">Join Litify to discover opportunities or grow your business</p>
            </div>

            <div class="bg-white shadow rounded-lg overflow-hidden">
                <div class="p-6 sm:p-8">

                    <!-- Message Box for displaying success or error messages -->
                    <div id="messageBox" class="hidden mb-4 p-4 rounded"></div>

                    <form id="registerForm" method="POST" action="signup.php">

                        <!-- Role Selection Section -->
                        <div class="mb-8">
                            <label class="block text-sm font-medium text-gray-700 mb-3">I want to join as a:</label>
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div class="role-card cursor-pointer p-4 border rounded-lg text-center <?= ($role === 'user' || $role === '') ? 'selected' : '' ?>" 
                                     onclick="selectRole('user')">
                                    <div class="mx-auto flex items-center justify-center h-12 w-12 rounded-full bg-blue-100 text-blue-600 mb-3">
                                        <i class="fas fa-user text-xl"></i>
                                    </div>
                                    <h3 class="text-lg font-medium text-gray-900">Regular User</h3>
                                    <p class="mt-1 text-sm text-gray-600">
                                        Browse listings, save favorites, and message businesses
                                    </p>
                                </div>

                                <div class="role-card cursor-pointer p-4 border rounded-lg text-center <?= $role === 'subadmin' ? 'selected' : '' ?>" 
                                     onclick="selectRole('subadmin')">
                                    <div class="mx-auto flex items-center justify-center h-12 w-12 rounded-full bg-purple-100 text-purple-600 mb-3">
                                        <i class="fas fa-briefcase text-xl"></i>
                                    </div>
                                    <h3 class="text-lg font-medium text-gray-900">Business Owner</h3>
                                    <p class="mt-1 text-sm text-gray-600">
                                        Post listings, get a mini-website, and connect with customers
                                    </p>
                                </div>
                            </div>
                            <input type="hidden" id="role" name="role" value="<?= htmlspecialchars($role) ?>">
                        </div>

                        <!-- Common Fields for all roles -->
                        <div class="grid grid-cols-1 gap-y-6 gap-x-4 sm:grid-cols-2">
                            <div class="sm:col-span-2">
                                <label for="email" class="block text-sm font-medium text-gray-700">Email address</label>
                                <div class="mt-1">
                                    <input type="email" name="email" id="email" autocomplete="email" required
                                           value="<?= htmlspecialchars($email) ?>"
                                           class="form-input">
                                </div>
                            </div>

                            <div>
                                <label for="password" class="block text-sm font-medium text-gray-700">Password</label>
                                <div class="mt-1">
                                    <input type="password" name="password" id="password" autocomplete="new-password" required
                                           class="form-input">
                                </div>
                            </div>

                            <div>
                                <label for="confirmPassword" class="block text-sm font-medium text-gray-700">Confirm Password</label>
                                <div class="mt-1">
                                    <input type="password" name="confirmPassword" id="confirmPassword" autocomplete="new-password" required
                                           class="form-input">
                                </div>
                            </div>
                        </div>

                        <!-- User Specific Fields (Full Name) -->
                        <!-- The 'name' attribute is 'name' as per the database schema.
                             The ID 'user_name' is for JavaScript targeting. -->
                        <div id="userFields" class="<?= ($role === 'user' || $role === '') ? '' : 'hidden' ?> mt-6">
                            <div class="mt-6">
                                <label for="user_name" class="block text-sm font-medium text-gray-700">Full name</label>
                                <div class="mt-1">
                                    <input type="text" name="name" id="user_name" autocomplete="name" 
                                           value="<?= htmlspecialchars($name) ?>"
                                           class="form-input" <?= ($role === 'user' || $role === '') ? 'required' : '' ?>>
                                </div>
                            </div>
                        </div>

                        <!-- Sub-Admin Specific Fields (Business details) -->
                        <!-- The 'name' attribute for subadmin's full name is also 'name' -->
                        <div id="subadminFields" class="<?= $role === 'subadmin' ? '' : 'hidden' ?> mt-6">
                            <div class="grid grid-cols-1 gap-y-6 gap-x-4 sm:grid-cols-2">
                                <div class="sm:col-span-2">
                                    <label for="subadmin_name" class="block text-sm font-medium text-gray-700">Your Full name</label>
                                    <div class="mt-1">
                                        <input type="text" name="name" id="subadmin_name" autocomplete="name"
                                               value="<?= htmlspecialchars($name) ?>"
                                               class="form-input" <?= $role === 'subadmin' ? 'required' : '' ?>>
                                    </div>
                                </div>
                                <div class="sm:col-span-2">
                                    <label for="businessName" class="block text-sm font-medium text-gray-700">Business name</label>
                                    <div class="mt-1">
                                        <input type="text" name="businessName" id="businessName" autocomplete="organization"
                                               value="<?= htmlspecialchars($businessName) ?>"
                                               class="form-input" <?= $role === 'subadmin' ? 'required' : '' ?>>
                                    </div>
                                </div>

                                <div class="sm:col-span-2">
                                    <label for="categoryId" class="block text-sm font-medium text-gray-700">Business category</label>
                                    <div class="mt-1">
                                        <select id="categoryId" name="categoryId" <?= $role === 'subadmin' ? 'required' : '' ?>
                                                class="form-input">
                                            <option value="">Select category</option>
                                            <?php
                                                // Fetch categories dynamically from the database for the dropdown
                                                try {
                                                    $stmt = $pdo->query("SELECT id, name FROM categories ORDER BY name");
                                                    while ($row = $stmt->fetch()) {
                                                        $selected = ($categoryId === $row['id']) ? 'selected' : '';
                                                        echo "<option value='{$row['id']}' {$selected}>" . htmlspecialchars($row['name']) . "</option>";
                                                    }
                                                } catch (PDOException $e) {
                                                    error_log("Category fetch error: " . $e->getMessage());
                                                    echo "<option value=''>Error loading categories</option>";
                                                }
                                            ?>
                                        </select>
                                    </div>
                                </div>
                                
                                <div class="sm:col-span-2">
                                    <label for="location" class="block text-sm font-medium text-gray-700">Location</label>
                                    <div class="mt-1">
                                        <input type="text" name="location" id="location" autocomplete="address-level2"
                                               value="<?= htmlspecialchars($location) ?>"
                                               class="form-input" <?= $role === 'subadmin' ? 'required' : '' ?>>
                                    </div>
                                </div>

                                <div class="sm:col-span-2">
                                    <label for="phone" class="block text-sm font-medium text-gray-700">Phone number</label>
                                    <div class="mt-1">
                                        <input type="tel" name="phone" id="phone" autocomplete="tel"
                                               value="<?= htmlspecialchars($phone) ?>"
                                               class="form-input" <?= $role === 'subadmin' ? 'required' : '' ?>>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Security Question Fields (for all roles) -->
                        <div class="mt-6 border-t border-gray-200 pt-6">
                            <h2 class="text-xl font-semibold text-gray-800 mb-4">Security Question</h2>
                            <p class="text-sm text-gray-600 mb-4">This will be used for account recovery. Choose a question and answer that only you will know.</p>
                            <div class="grid grid-cols-1 gap-y-6">
                                <div>
                                    <label for="securityQuestion" class="block text-sm font-medium text-gray-700">Select a security question</label>
                                    <div class="mt-1">
                                        <select id="securityQuestion" name="securityQuestion" required
                                                class="form-input">
                                            <option value="">Choose a question...</option>
                                            <option value="What is your favorite food?" <?= $securityQuestion === 'What is your favorite food?' ? 'selected' : '' ?>>What is your favorite food?</option>
                                            <option value="What was your first pet's name?" <?= $securityQuestion === "What was your first pet's name?" ? 'selected' : '' ?>>What was your first pet's name?</option>
                                            <option value="In what city were you born?" <?= $securityQuestion === "In what city were you born?" ? 'selected' : '' ?>>In what city were you born?</option>
                                        </select>
                                    </div>
                                </div>
                                <div>
                                    <label for="securityAnswer" class="block text-sm font-medium text-gray-700">Your answer</label>
                                    <div class="mt-1">
                                        <input type="text" name="securityAnswer" id="securityAnswer" required
                                               value="<?= htmlspecialchars($securityAnswer) ?>"
                                               class="form-input">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Terms and Privacy Policy Checkbox -->
                        <div class="mt-8 border-t border-gray-200 pt-6">
                            <div class="flex items-start">
                                <div class="flex items-center h-5">
                                    <input id="terms" name="terms" type="checkbox" required
                                           class="focus:ring-blue-500 h-4 w-4 text-blue-600 border-gray-300 rounded">
                                </div>
                                <div class="ml-3 text-sm">
                                    <label for="terms" class="font-medium text-gray-700">I agree to the</label>
                                    <span class="text-gray-600"> <a href="#" class="text-blue-600 hover:text-blue-500">Terms of Service</a> and <a href="#" class="text-blue-600 hover:text-blue-500">Privacy Policy</a></span>
                                </div>
                            </div>
                        </div>

                        <!-- Submit Button -->
                        <div class="mt-6">
                            <button type="submit"
                                    class="w-full flex justify-center py-3 px-4 border border-transparent rounded-md shadow-sm text-sm font-medium text-white bg-blue-600 hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500">
                                Create Account
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Link to Login page -->
            <div class="mt-6 text-center text-sm text-gray-600">
                <p>
                    Already have an account? 
                    <a href="login.php" class="font-medium text-blue-600 hover:text-blue-500">Sign in</a>
                </p>
            </div>
        </div>
    </main>

    <!-- Footer section -->
    <footer class="bg-white border-t border-gray-200 py-6">
        <div class="container mx-auto px-4 text-center text-sm text-gray-500">
            <p>&copy; 2023 Litify. All rights reserved.</p>
        </div>
    </footer>
</div>

<script>
    // Function to display messages (success or error) in the designated message box
    function showMessage(type, messages) {
        const messageBox = document.getElementById('messageBox');
        // Clear previous classes and content
        messageBox.classList.remove('hidden', 'bg-red-100', 'text-red-700', 'bg-green-100', 'text-green-700');
        messageBox.innerHTML = ''; 

        if (type === 'success') {
            messageBox.classList.add('bg-green-100', 'text-green-700');
            messageBox.innerHTML = `<p>${messages}</p>`;
        } else if (type === 'error') {
            messageBox.classList.add('bg-red-100', 'text-red-700');
            const ul = document.createElement('ul');
            ul.classList.add('list-disc', 'pl-5'); // Add list styling
            messages.forEach(msg => {
                const li = document.createElement('li');
                li.textContent = msg;
                ul.appendChild(li);
            });
            messageBox.appendChild(ul);
        }
        messageBox.classList.remove('hidden'); // Make the message box visible
    }

    // Function to dynamically show/hide fields and set 'required' attributes based on role selection
    function selectRole(role) {
        // Update the hidden input field that sends the selected role to the server
        document.getElementById('role').value = role;
        
        // Remove 'selected' class from all role cards
        document.querySelectorAll('.role-card').forEach(card => {
            card.classList.remove('selected');
        });

        // Add 'selected' class to the clicked role card
        if (role === 'user') {
            document.querySelector('.role-card:nth-child(1)').classList.add('selected');
            document.getElementById('userFields').classList.remove('hidden'); // Show user-specific fields
            document.getElementById('subadminFields').classList.add('hidden'); // Hide sub-admin-specific fields
            
            // Set 'required' for user's full name field
            document.getElementById('user_name').required = true;

            // Remove 'required' from all sub-admin specific fields
            document.getElementById('subadmin_name').required = false;
            document.getElementById('businessName').required = false;
            document.getElementById('categoryId').required = false;
            document.getElementById('location').required = false;
            document.getElementById('phone').required = false;
        } else { // role === 'subadmin'
            document.querySelector('.role-card:nth-child(2)').classList.add('selected');
            document.getElementById('userFields').classList.add('hidden'); // Hide user-specific fields
            document.getElementById('subadminFields').classList.remove('hidden'); // Show sub-admin-specific fields

            // Remove 'required' from user's full name field
            document.getElementById('user_name').required = false;

            // Set 'required' for all sub-admin specific fields
            document.getElementById('subadmin_name').required = true;
            document.getElementById('businessName').required = true;
            document.getElementById('categoryId').required = true;
            document.getElementById('location').required = true;
            document.getElementById('phone').required = true;
        }
    }

    // Event listener for when the DOM content is fully loaded
    document.addEventListener('DOMContentLoaded', function() {
        // Set the initial role state on page load (e.g., if PHP pre-selected a role)
        const initialRole = document.getElementById('role').value;
        selectRole(initialRole);

        // Event listener for the form submission
        document.getElementById('registerForm').addEventListener('submit', function(e) {
            e.preventDefault(); // Prevent the browser's default form submission

            const formData = new FormData(this); // Collect all form data

            // Send form data to the server using Fetch API
            fetch('signup.php', { 
                method: 'POST',
                body: formData
            })
            .then(response => {
                // Check if the HTTP response was successful (status 200-299)
                if (!response.ok) {
                    throw new Error(`HTTP error! status: ${response.status}`);
                }
                return response.json(); // Parse the JSON response body
            })
            .then(data => {
                // Handle the JSON response from the PHP script
                if (data.success) {
                    showMessage('success', data.message); // Display success message
                    // Redirect to the login page after a short delay
                    setTimeout(() => {
                        window.location.href = 'login.php'; 
                    }, 3000); // 3-second delay
                } else if (data.errors) {
                    showMessage('error', data.errors); // Display error messages
                }
            })
            .catch(error => {
                console.error('Fetch Error:', error); // Log any network or parsing errors
                showMessage('error', ['An unexpected error occurred. Please try again.']); // Display a generic error
            });
        });
    });
</script>

</body>
</html>
