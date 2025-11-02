<?php
// db.php - Database connection using PDO

$host = 'localhost';
$dbname = 'item_analyzer';   // <-- CHANGE IF YOUR DB NAME IS DIFFERENT
$username = 'root';          // <-- CHANGE TO YOUR DB USER
$password = 'KEITOMySQL@07';              // <-- CHANGE TO YOUR DB PASSWORD

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
    // Set PDO to throw exceptions on errors
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    // Return associative arrays by default
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // In production, log this instead of showing to users
    die("Database connection failed: " . $e->getMessage());
}
?>