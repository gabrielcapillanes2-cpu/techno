<?php
session_start();

// Function to check if admin is logged in
function requireAdminLogin() {
    if (!isset($_SESSION['admin_id']) || $_SESSION['role'] !== 'admin') {
        redirect('admin_login.php');
    }
}

// Function to check if client is logged in
function requireClientLogin() {
    if (!isset($_SESSION['client_id']) || $_SESSION['role'] !== 'client') {
        redirect('login.php');
    }
}

// Function to check if user is logged in (any role)
function isLoggedIn() {
    return isset($_SESSION['role']);
}

// Function to get current user role
function getCurrentRole() {
    return $_SESSION['role'] ?? null;
}
?>