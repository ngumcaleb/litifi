// ... existing auth functions ...

/**
 * Check if current user is a subadmin
 */
function isSubAdmin(): bool {
    return isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'subadmin';
}

/**
 * Get subadmin's category information
 * @return array<string,mixed>|null
 */
function getSubAdminCategory(string $userId): ?array {
    global $pdo;
    
    try {
        $stmt = $pdo->prepare("SELECT c.id, c.name 
                             FROM users u 
                             JOIN categories c ON u.category_id = c.id 
                             WHERE u.id = ?");
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (PDOException $e) {
        error_log("Error getting subadmin category: " . $e->getMessage());
        return null;
    }
}