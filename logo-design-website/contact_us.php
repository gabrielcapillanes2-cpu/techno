<?php
include 'includes/db.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = sanitize($_POST['name']);
    $email = sanitize($_POST['email']);
    $message = sanitize($_POST['message']);

    if (!empty($name) && !empty($email) && !empty($message)) {
        // Here you can:
        // 1. Send email to admin
        // 2. Store in database
        // 3. Display success message

        // For now, just show success
        $_SESSION['contact_success'] = "Thank you! We'll get back to you soon.";
        redirect('index.php#contact');
    } else {
        $_SESSION['contact_error'] = "All fields are required!";
        redirect('index.php#contact');
    }
}
?>