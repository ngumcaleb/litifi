<?php
// file: auth/login.php
// This file handles user login, authenticates credentials, and redirects to the appropriate dashboard.

// Start a session to manage user login state
session_start();

// Include your database connection
require_once '../includes/db.php';


// Initialize response array to send back to JavaScript
$response = ['success' => false, 'errors' => [], 'redirectUrl' => ''];

// Only process POST requests for login attempts
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Initialize variables from POST data
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    // $rememberMe = isset($_POST['rememberMe']); // Future: Implement 'remember me' functionality

    // --- Server-side Validation ---
    if (empty($email)) {
        $response['errors'][] = "Email address is required.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $response['errors'][] = "Please enter a valid email address.";
    }

    if (empty($password)) {
        $response['errors'][] = "Password is required.";
    }

    // If no initial validation errors, attempt to authenticate
    if (empty($response['errors'])) {
        try {
            // Prepare and execute statement to fetch user by email
            $stmt = $pdo->prepare("SELECT id, role, name, password, email_verified, verified FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            // Check if user exists and password is correct
            if ($user && password_verify($password, $user['password'])) {
                // Check if email is verified (if applicable, currently always 1 as per non-verification signup)
                if ($user['email_verified'] == 0) {
                    $response['errors'][] = "Your email address has not been verified. Please check your inbox.";
                } 
                // For sub-admins, check if they are approved by superadmin
                elseif ($user['role'] === 'subadmin' && $user['verified'] == 0) {
                    $response['errors'][] = "Your business account is pending approval by an administrator. Please wait for verification.";
                }
                else {
                    // Login successful!
                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['user_role'] = $user['role'];
                    $_SESSION['user_name'] = $user['name'];

                    $response['success'] = true;
                    $response['message'] = "Login successful!";

                    // Determine redirect URL based on user role
                    switch ($user['role']) {
                        case 'superadmin':
                            $response['redirectUrl'] = '../superadmin/dashboard.php';
                            break;
                        case 'subadmin':
                            $response['redirectUrl'] = '../subadmin/dashboard.php';
                            break;
                        case 'user':
                        default:
                            $response['redirectUrl'] = '../user/dashboard.php'; // Or main index.php
                            break;
                    }
                }
            } else {
                $response['errors'][] = "Invalid email or password. Please try again.";
            }

        } catch (PDOException $e) {
            // Log database errors for debugging
            error_log("Login database error: " . $e->getMessage());
            $response['errors'][] = "A database error occurred. Please try again.";
        }
    }

    // Send the JSON response back to the client-side JavaScript and exit
    echo json_encode($response);
    exit; 
}

// --- HTML structure for the login form ---
// This part only runs if the request method is GET (i.e., first loading the page)
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | Litify</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        /* Custom styles for form inputs */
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
    <!-- Header section with site logo and signup link -->
    <header class="bg-white shadow-sm py-4">
        <div class="container mx-auto px-4 flex justify-between items-center">
            <a href="../index.php" class="flex items-center">
                <i class="fas fa-cube text-blue-600 text-2xl mr-2"></i>
                <span class="text-xl font-bold text-gray-800">Litify</span>
            </a>
            <a href="signup.php" class="text-blue-600 hover:text-blue-800">Sign Up</a>
        </div>
    </header>

    <!-- Main content area for the login form -->
    <main class="flex-grow flex items-center justify-center">
        <div class="container mx-auto px-4 py-8 max-w-md">
            <div class="text-center mb-8">
                <h1 class="text-3xl font-bold text-gray-900 mb-2">Welcome Back!</h1>
                <p class="text-gray-600">Sign in to your Litify account</p>
            </div>

            <div class="bg-white shadow rounded-lg overflow-hidden">
                <div class="p-6 sm:p-8">

                    <!-- Message Box for displaying success or error messages -->
                    <div id="messageBox" class="hidden mb-4 p-4 rounded"></div>

                    <form id="loginForm" method="POST" action="login.php">

                        <!-- Email Address Input -->
                        <div class="mb-4">
                            <label for="email" class="block text-sm font-medium text-gray-700">Email address</label>
                            <div class="mt-1">
                                <input type="email" name="email" id="email" autocomplete="email" required
                                       class="form-input">
                            </div>
                        </div>

                        <!-- Password Input -->
                        <div class="mb-6">
                            <label for="password" class="block text-sm font-medium text-gray-700">Password</label>
                            <div class="mt-1">
                                <input type="password" name="password" id="password" autocomplete="current-password" required
                                       class="form-input">
                            </div>
                        </div>

                        <!-- Remember Me & Forgot Password Links -->
                        <div class="flex items-center justify-between mb-6">
                            <div class="flex items-center">
                                <input id="rememberMe" name="rememberMe" type="checkbox"
                                       class="h-4 w-4 text-blue-600 focus:ring-blue-500 border-gray-300 rounded">
                                <label for="rememberMe" class="ml-2 block text-sm text-gray-900">
                                    Remember me
                                </label>
                            </div>
                            <div class="text-sm">
                                <a href="forgot_password.php" class="font-medium text-blue-600 hover:text-blue-500">
                                    Forgot your password?
                                </a>
                            </div>
                        </div>

                        <!-- Login Button -->
                        <div>
                            <button type="submit"
                                    class="w-full flex justify-center py-3 px-4 border border-transparent rounded-md shadow-sm text-sm font-medium text-white bg-blue-600 hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500">
                                Sign In
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Link to Signup page -->
            <div class="mt-6 text-center text-sm text-gray-600">
                <p>
                    Don't have an account? 
                    <a href="signup.php" class="font-medium text-blue-600 hover:text-blue-500">Sign up here</a>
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

    // Event listener for when the DOM content is fully loaded
    document.addEventListener('DOMContentLoaded', function() {
        // Event listener for the form submission
        document.getElementById('loginForm').addEventListener('submit', function(e) {
            e.preventDefault(); // Prevent the browser's default form submission

            const formData = new FormData(this); // Collect all form data

            // Send form data to the server using Fetch API
            fetch('login.php', { 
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
                    // Redirect to the appropriate URL after a short delay
                    setTimeout(() => {
                        window.location.href = data.redirectUrl; 
                    }, 1500); // 1.5-second delay before redirecting
                } else if (data.errors) {
                    showMessage('error', data.errors); // Display error messages
                }
            })
            .catch(error => {
                console.error('Fetch Error:', error); // Log any network or parsing errors
                showMessage('error', ['An unexpected error occurred during login. Please try again.']); // Display a generic error
            });
        });
    });
</script>

</body>
</html>
