<?php
include 'includes/auth.php';
include 'includes/db.php';

requireClientLogin();

$client_id = $_SESSION['client_id'];
$email = $_SESSION['email'];
$full_name = $_SESSION['full_name'];

// Fetch all messages with conversation status
$messages_sql = "SELECT m.* FROM messages m
                 WHERE m.client_id = ?
                 ORDER BY m.created_at ASC";
$messages_stmt = $conn->prepare($messages_sql);
$messages_stmt->bind_param("i", $client_id);
$messages_stmt->execute();
$messages_result = $messages_stmt->get_result();
$messages = $messages_result->fetch_all(MYSQLI_ASSOC);

// Check if conversation is completed
$conversation_completed_sql = "SELECT COUNT(*) as completed_count FROM transactions WHERE client_id = ? AND status = 'completed'";
$conversation_completed_stmt = $conn->prepare($conversation_completed_sql);
$conversation_completed_stmt->bind_param("i", $client_id);
$conversation_completed_stmt->execute();
$conversation_completed_result = $conversation_completed_stmt->get_result()->fetch_assoc();
$conversation_completed = $conversation_completed_result['completed_count'] > 0;

// Check if there's a final message (conversation ended)
$final_message_sql = "SELECT created_at FROM messages WHERE client_id = ? AND is_final_message = 1 ORDER BY created_at DESC LIMIT 1";
$final_message_stmt = $conn->prepare($final_message_sql);
$final_message_stmt->bind_param("i", $client_id);
$final_message_stmt->execute();
$final_message_result = $final_message_stmt->get_result();
$has_final_message = $final_message_result->num_rows > 0;

// Check if there are NEW client messages AFTER the final message
$has_new_message_after_final = false;
if ($has_final_message) {
    $final_msg_time = $final_message_result->fetch_assoc();
    $new_client_msg_sql = "SELECT COUNT(*) as new_count FROM messages WHERE client_id = ? AND sender_type = 'client' AND created_at > ?";
    $new_client_msg_stmt = $conn->prepare($new_client_msg_sql);
    $new_client_msg_stmt->bind_param("is", $client_id, $final_msg_time['created_at']);
    $new_client_msg_stmt->execute();
    $new_client_msg_result = $new_client_msg_stmt->get_result()->fetch_assoc();
    $has_new_message_after_final = ($new_client_msg_result['new_count'] > 0);
}

// Show start new conversation only if:
// 1. Conversation is completed AND
// 2. There are NO new messages from client after the final message
// Show start new conversation only if:
// 1. Conversation is completed AND
// 2. There are NO new messages from client after the final message
$show_start_new_conversation = ($conversation_completed && $has_final_message && !$has_new_message_after_final);

// DEBUG: Check the values
error_log("conversation_completed: " . ($conversation_completed ? 'true' : 'false'));
error_log("has_final_message: " . ($has_final_message ? 'true' : 'false'));
error_log("has_new_message_after_final: " . ($has_new_message_after_final ? 'true' : 'false'));
error_log("show_start_new_conversation: " . ($show_start_new_conversation ? 'true' : 'false'));

// Fetch all services for selection
$services_sql = "SELECT * FROM services WHERE is_active = 1 ORDER BY title ASC";
$services_result = $conn->query($services_sql);
$services = $services_result->fetch_all(MYSQLI_ASSOC);

// Mark messages as read
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_read'])) {
    $update_sql = "UPDATE messages SET is_read = 1 WHERE client_id = ? AND sender_type = 'admin'";
    $update_stmt = $conn->prepare($update_sql);
    $update_stmt->bind_param("i", $client_id);
    $update_stmt->execute();
}

// Start new conversation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['start_new_conversation'])) {
    $new_message_text = sanitize($_POST['new_message_text']);
    $new_service_type = sanitize($_POST['new_service_type']);
    $new_service_id = isset($_POST['new_service_id']) ? intval($_POST['new_service_id']) : null;
    
    if (!empty($new_message_text) && !empty($new_service_type)) {
        $insert_sql = "INSERT INTO messages (client_id, sender_type, message, service_type, service_id, is_final_message) VALUES (?, 'client', ?, ?, ?, 0)";
        $insert_stmt = $conn->prepare($insert_sql);
        $insert_stmt->bind_param("issi", $client_id, $new_message_text, $new_service_type, $new_service_id);
        
        if ($insert_stmt->execute()) {
            // Reset the show_start_new_conversation flag since a new message was added
            $show_start_new_conversation = false;
            
            $start_new_message = '<div class="alert alert-success" style="margin: 20px 0; padding: 15px; background: #f0fdf4; border: 2px solid #22c55e; border-radius: 8px; color: #16a34a;"><strong>✅ New Conversation Started!</strong> Your message has been sent to the admin.</div>';
            header("Refresh:2");
        }
    }
}

// Handle payment submission
$payment_message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_payment'])) {
    $amount = floatval($_POST['payment_amount']);
    $payment_method = sanitize($_POST['payment_method']);
    $proof_file = '';
    
    if ($amount > 0 && !empty($payment_method)) {
        // Handle proof of payment upload
        if (isset($_FILES['payment_proof']) && $_FILES['payment_proof']['error'] === UPLOAD_ERR_OK) {
            $upload_dir = 'uploads/payment_proofs/';
            
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $file_tmp = $_FILES['payment_proof']['tmp_name'];
            $file_name = $_FILES['payment_proof']['name'];
            $file_size = $_FILES['payment_proof']['size'];
            
            $allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];
            $file_type = mime_content_type($file_tmp);
            
            if ($file_size > 5 * 1024 * 1024) {
                $payment_message = '<div class="alert alert-error" style="margin: 20px 0; padding: 15px; background: #fef2f2; border: 2px solid #ef4444; border-radius: 8px; color: #991b1b;">File size must be less than 5MB!</div>';
            } elseif (!in_array($file_type, $allowed_types)) {
                $payment_message = '<div class="alert alert-error" style="margin: 20px 0; padding: 15px; background: #fef2f2; border: 2px solid #ef4444; border-radius: 8px; color: #991b1b;">Invalid file format!</div>';
            } else {
                $unique_name = uniqid('proof_') . '_' . basename($file_name);
                $file_path = $upload_dir . $unique_name;
                
                if (move_uploaded_file($file_tmp, $file_path)) {
                    $proof_file = $file_path;
                }
            }
        }

        if (empty($payment_message)) {
            // Get admin_id (default to 1)
            $admin_id = 1;
            
            // Create transaction with "processing" status
            $transaction_sql = "INSERT INTO transactions (client_id, admin_id, amount, payment_method, description, status, proof_of_payment) 
                               VALUES (?, ?, ?, ?, ?, 'processing', ?)";
            $transaction_stmt = $conn->prepare($transaction_sql);
            $description = "Payment for completed service via " . ucfirst(str_replace('_', ' ', $payment_method));
            $transaction_stmt->bind_param("iidsss", $client_id, $admin_id, $amount, $payment_method, $description, $proof_file);
            
            if ($transaction_stmt->execute()) {
                $payment_message = '<div class="alert alert-success" style="margin: 20px 0; padding: 20px; background: #f0fdf4; border: 2px solid #22c55e; border-radius: 8px; color: #16a34a;">
                    <strong style="font-size: 18px;">✅ Payment Submitted Successfully!</strong><br>
                    <p style="margin: 10px 0; line-height: 1.6;">Your payment of <strong>$' . number_format($amount, 2) . '</strong> is now being verified by the admin.<br>
                    Status: <strong>🔄 Processing - Awaiting Admin Verification</strong><br>
                    You will receive a confirmation message once your payment is verified.</p>
                </div>';
                header("Refresh:2");
            }
        }
    }
}

// Send new message
$send_message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_message'])) {
    $message_text = sanitize($_POST['message_text']);
    $service_type = sanitize($_POST['service_type']);
    
    if (!empty($message_text) && !empty($service_type)) {
        $insert_sql = "INSERT INTO messages (client_id, sender_type, message, service_type) VALUES (?, 'client', ?, ?)";
        $insert_stmt = $conn->prepare($insert_sql);
        $insert_stmt->bind_param("iss", $client_id, $message_text, $service_type);
        
        if ($insert_stmt->execute()) {
            $send_message = '<div class="alert alert-success">Message sent! Waiting for admin response...</div>';
            header("Refresh:1");
        }
    }
}

// Fetch transactions
$transactions_sql = "SELECT * FROM transactions WHERE client_id = ? ORDER BY created_at DESC";
$transactions_stmt = $conn->prepare($transactions_sql);
$transactions_stmt->bind_param("i", $client_id);
$transactions_stmt->execute();
$transactions_result = $transactions_stmt->get_result();
$transactions = $transactions_result->fetch_all(MYSQLI_ASSOC);

// Calculate total spent
$total_sql = "SELECT SUM(amount) as total FROM transactions WHERE client_id = ? AND status = 'completed'";
$total_stmt = $conn->prepare($total_sql);
$total_stmt->bind_param("i", $client_id);
$total_stmt->execute();
$total_result = $total_stmt->get_result()->fetch_assoc();
$total_spent = $total_result['total'] ?? 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Client Dashboard - Logo Design Studio</title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/dashboard.css">
    <style>
        .conversation-container {
            background: white;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            display: flex;
            flex-direction: column;
            height: 700px;
            margin-bottom: 20px;
        }

        .conversation-header {
            padding: 15px;
            border-bottom: 1px solid #e5e7eb;
            background: #f9fafb;
        }

        .conversation-messages {
            flex: 1;
            overflow-y: auto;
            padding: 20px;
            display: flex;
            flex-direction: column;
            gap: 15px;
        }

        .message {
            display: flex;
            gap: 10px;
            align-items: flex-start;
        }

        .message.client {
            justify-content: flex-end;
        }

        .message.admin {
            justify-content: flex-start;
        }

        .message-bubble {
            max-width: 70%;
            padding: 12px 15px;
            border-radius: 8px;
            word-wrap: break-word;
            white-space: pre-wrap;
            line-height: 1.5;
        }

        .message.client .message-bubble {
            background: #3b82f6;
            color: white;
        }

        .message.admin .message-bubble {
            background: #f3f4f6;
            color: #1f2937;
        }

        .message-time {
            font-size: 11px;
            color: #9ca3af;
            margin-top: 5px;
        }

        .final-message {
            background: #dcfce7 !important;
            border: 2px solid #22c55e;
        }

        .conversation-input {
            padding: 15px;
            border-top: 1px solid #e5e7eb;
            background: #f9fafb;
            max-height: 500px;
            overflow-y: auto;
        }

        .conversation-completed-notice {
            background: #dcfce7;
            border: 2px solid #22c55e;
            border-radius: 8px;
            padding: 20px;
            text-align: center;
            color: #166534;
        }

        .conversation-completed-notice h3 {
            margin-top: 0;
            color: #16a34a;
        }

        .payment-section {
            background: linear-gradient(135deg, #fef3c7 0%, #fef08a 100%);
            border: 2px solid #f59e0b;
            border-radius: 8px;
            padding: 20px;
            margin: 15px 0;
        }

        .new-conversation-section {
            background: linear-gradient(135deg, #dbeafe 0%, #bfdbfe 100%);
            border: 2px solid #3b82f6;
            border-radius: 8px;
            padding: 20px;
            margin: 15px 0;
        }

        .new-conversation-section h4 {
            color: #1e40af;
            margin-top: 0;
        }

        .tab-content {
            display: none;
        }

        .tab-content.active {
            display: block;
        }

        .message-type-info {
            padding: 12px;
            background: #dbeafe;
            border: 1px solid #93c5fd;
            border-radius: 6px;
            margin-top: 10px;
            font-size: 13px;
            color: #1e40af;
        }

        .preview-box {
            background: #f0fdf4;
            border: 2px solid #22c55e;
            border-radius: 8px;
            padding: 15px;
            margin-top: 10px;
            max-height: 200px;
            overflow-y: auto;
        }

        .preview-box h5 {
            margin: 0 0 10px 0;
            color: #16a34a;
        }

        .preview-text {
            white-space: pre-wrap;
            color: #166534;
            line-height: 1.5;
            font-size: 12px;
        }

        .service-cards-container {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
            gap: 15px;
            margin-top: 15px;
        }

        .service-card {
            background: white;
            border: 2px solid #a78bfa;
            border-radius: 8px;
            overflow: hidden;
            transition: all 0.3s;
            cursor: pointer;
        }

        .service-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 4px 12px rgba(167, 139, 250, 0.3);
        }

        .service-card.selected {
            background: #f3e8ff;
            border-color: #7c3aed;
        }

        .service-card-image {
            width: 100%;
            height: 150px;
            object-fit: cover;
            background: #f3f4f6;
        }

        .service-card-image-placeholder {
            width: 100%;
            height: 150px;
            background: #f3f4f6;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #9ca3af;
            font-style: italic;
        }

        .service-card-content {
            padding: 15px;
        }

        .service-card-title {
            font-weight: bold;
            color: #1f2937;
            margin: 0 0 8px 0;
        }

        .service-card-price {
            font-size: 20px;
            color: #7c3aed;
            font-weight: bold;
            margin: 8px 0;
        }

        .service-card-description {
            font-size: 12px;
            color: #6b7280;
            line-height: 1.4;
            margin: 8px 0 0 0;
        }

        .service-card-select-btn {
            width: 100%;
            padding: 8px;
            background: #7c3aed;
            color: white;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-weight: bold;
            margin-top: 10px;
            transition: all 0.3s;
        }

        .service-card-select-btn:hover {
            background: #6d28d9;
        }

        .service-card-select-btn.selected {
            background: #22c55e;
        }

        .selected-service-display {
            background: linear-gradient(135deg, #e0e7ff 0%, #f3e8ff 100%);
            border: 2px solid #a78bfa;
            border-radius: 8px;
            padding: 20px;
            margin-top: 15px;
            display: none;
        }

        .selected-service-display.active {
            display: block;
        }

        .selected-service-header {
            color: #6d28d9;
            font-size: 18px;
            font-weight: bold;
            margin-bottom: 15px;
        }

        .selected-service-content {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
        }

        .selected-service-image {
            text-align: center;
        }

        .selected-service-image img {
            max-width: 100%;
            max-height: 250px;
            border-radius: 8px;
            object-fit: cover;
        }

        .selected-service-info {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .selected-service-info-item {
            background: white;
            padding: 12px;
            border-left: 4px solid #7c3aed;
            border-radius: 4px;
        }

        .selected-service-info-label {
            font-weight: bold;
            color: #6d28d9;
            font-size: 12px;
        }

        .selected-service-info-value {
            color: #374151;
            margin-top: 4px;
        }

        .selected-service-price {
            font-size: 24px;
            color: #7c3aed;
            font-weight: bold;
        }
    </style>
</head>
<body>
    <div class="dashboard-container">
        <!-- Sidebar -->
        <aside class="sidebar">
            <div class="sidebar-header">
                <h3>Client Portal</h3>
            </div>
            <nav class="sidebar-nav">
                <a href="#conversation" class="nav-link active">💬 Conversation</a>
                <a href="#transactions" class="nav-link">💳 Transactions</a>
                <a href="#profile" class="nav-link">👤 Profile</a>
                <a href="logout.php" class="nav-link logout">🚪 Logout</a>
            </nav>
        </aside>

        <!-- Main Content -->
        <main class="dashboard-content">
            <!-- Top Bar -->
            <div class="top-bar">
                <h2>Welcome, <?php echo htmlspecialchars($full_name); ?>!</h2>
            </div>

            <!-- Conversation Section -->
            <section id="conversation" class="dashboard-section">
                <h3>📬 Your Conversation with Admin</h3>
                
                <?php echo $send_message; ?>
                <?php echo isset($start_new_message) ? $start_new_message : ''; ?>
                <?php echo $payment_message; ?>

                <div class="conversation-container">
                    <!-- Conversation Header -->
                    <div class="conversation-header">
                        <h4 style="margin: 0;">Admin Support</h4>
                        <?php if ($conversation_completed && $has_final_message): ?>
                            <span style="display: inline-block; padding: 4px 12px; background: #dcfce7; color: #166534; border-radius: 20px; font-size: 12px; font-weight: bold; margin-top: 8px;">
                                ✅ Completed
                            </span>
                        <?php endif; ?>
                    </div>

                    <!-- Messages -->
                    <div class="conversation-messages">
                        <?php if (count($messages) > 0): ?>
                            <?php foreach ($messages as $msg): ?>
                                <div class="message <?php echo ($msg['sender_type'] === 'client') ? 'client' : 'admin'; ?>">
                                    <div>
                                        <div class="message-bubble <?php echo isset($msg['is_final_message']) && $msg['is_final_message'] ? 'final-message' : ''; ?>">
                                            <?php echo htmlspecialchars($msg['message']); ?>
                                        </div>
                                        <div class="message-time"><?php echo date('M d, H:i', strtotime($msg['created_at'])); ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div style="display: flex; align-items: center; justify-content: center; height: 100%;">
                                <p style="color: #9ca3af; text-align: center;">Start a conversation by sending a message below</p>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Input Area -->
                    <div class="conversation-input">
                        <?php if ($show_start_new_conversation): ?>
                            <!-- Completed Conversation -->
                            <div class="conversation-completed-notice">
                                <h3>✅ Conversation Completed!</h3>
                                <p>Your project is finished and payment has been verified. Thank you for using our service!</p>
                                <p style="color: #166534; font-size: 14px; margin-bottom: 15px;">Would you like to start a new conversation for additional services or questions?</p>
                                
                                <button onclick="switchTab('new-conversation')" style="padding: 10px 20px; background: #3b82f6; color: white; border: none; border-radius: 6px; cursor: pointer; font-weight: bold; margin-right: 10px;">
                                    💬 Start New Conversation
                                </button>
                                <button onclick="switchTab('view-transaction')" style="padding: 10px 20px; background: #6b7280; color: white; border: none; border-radius: 6px; cursor: pointer; font-weight: bold;">
                                    📋 View Transaction Details
                                </button>
                            </div>

                            <!-- New Conversation Tab -->
                            <div id="new-conversation-content" class="tab-content active" style="margin-top: 15px;">
                                <div class="new-conversation-section">
                                    <h4>💬 Start a New Conversation</h4>
                                    <p style="color: #1e40af; margin: 10px 0;">Need additional services or have more questions? Start a new conversation with our admin team.</p>
                                    
                                    <form method="POST" style="display: flex; flex-direction: column; gap: 10px;">
                                        <div>
                                            <label style="display: block; margin-bottom: 5px; font-weight: bold; color: #1e40af;">Message Type</label>
                                            <select id="new_message_type_select" name="new_service_type" class="new_message_type_selector" required style="width: 100%; padding: 8px; border: 1px solid #93c5fd; border-radius: 5px; background: white;">
                                                <option value="">-- Select Type --</option>
                                                <option value="new_project">🆕 New Project Request</option>
                                                <option value="additional_service">➕ Additional Service</option>
                                                <option value="question">❓ Question About Current Project</option>
                                                <option value="revision">🔄 Request Revision</option>
                                                <option value="feedback">⭐ Feedback & Testimonial</option>
                                                <option value="other">💬 Other</option>
                                            </select>
                                            <div id="new_message_type_info" class="message-type-info" style="display: none;"></div>
                                        </div>

                                        <!-- Service Cards Display -->
                                        <div id="service_cards_container" style="display: none;">
                                            <label style="display: block; margin-bottom: 10px; font-weight: bold; color: #1e40af;">Select a Service (Optional)</label>
                                            <div class="service-cards-container" id="services_grid">
                                                <!-- Service cards will be generated here by JavaScript -->
                                            </div>
                                            <input type="hidden" id="new_service_id_select" name="new_service_id" value="">
                                        </div>

                                        <!-- Selected Service Display -->
                                        <div id="selected_service_display" class="selected-service-display">
                                            <div class="selected-service-header">📋 Selected Service Details</div>
                                            <div class="selected-service-content">
                                                <div class="selected-service-image">
                                                    <img id="selected_service_image" src="" alt="Service Image" style="display: none;">
                                                    <p id="selected_service_no_image" style="color: #999; font-style: italic;">No image available</p>
                                                </div>
                                                <div class="selected-service-info">
                                                    <div class="selected-service-info-item">
                                                        <div class="selected-service-info-label">Service Name</div>
                                                        <div class="selected-service-info-value" id="selected_service_title"></div>
                                                    </div>
                                                    <div class="selected-service-info-item">
                                                        <div class="selected-service-info-label">Price</div>
                                                        <div class="selected-service-price" id="selected_service_price"></div>
                                                    </div>
                                                    <div class="selected-service-info-item">
                                                        <div class="selected-service-info-label">Description</div>
                                                        <div class="selected-service-info-value" id="selected_service_description" style="font-size: 12px; line-height: 1.5;"></div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div>
                                            <label style="display: block; margin-bottom: 5px; font-weight: bold; color: #1e40af;">Your Message</label>
                                            <textarea id="new_message_textarea" name="new_message_text" placeholder="Tell us what you need..." required 
                                                      style="width: 100%; padding: 10px; border: 1px solid #93c5fd; border-radius: 5px; min-height: 100px; resize: vertical; background: white;"></textarea>
                                            
                                            <!-- Preview Box -->
                                            <div id="new_preview_box" class="preview-box" style="display: none;">
                                                <h5>📋 Message Preview</h5>
                                                <div class="preview-text" id="new_preview_text"></div>
                                            </div>
                                        </div>

                                        <button type="submit" name="start_new_conversation" style="padding: 10px; background: #3b82f6; color: white; border: none; border-radius: 5px; cursor: pointer; font-weight: bold;">
                                            📤 Send New Message
                                        </button>
                                    </form>
                                </div>
                            </div>

                            <!-- View Transaction Tab -->
                            <div id="view-transaction-content" class="tab-content" style="margin-top: 15px;">
                                <div style="background: #eff6ff; border: 2px solid #bfdbfe; border-radius: 8px; padding: 15px;">
                                    <h4 style="color: #1e40af; margin-top: 0;">📋 Completed Transaction Details</h4>
                                    
                                    <?php 
                                    $last_completed_transaction = null;
                                    foreach ($transactions as $trans) {
                                        if ($trans['status'] === 'completed') {
                                            $last_completed_transaction = $trans;
                                            break;
                                        }
                                    }
                                    
                                    if ($last_completed_transaction):
                                    ?>
                                        <div style="background: white; padding: 15px; border-radius: 6px; margin-top: 10px;">
                                            <div style="display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #e5e7eb; color: #374151;">
                                                <strong>Transaction ID:</strong>
                                                <span><?php echo htmlspecialchars($last_completed_transaction['id']); ?></span>
                                            </div>
                                            <div style="display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #e5e7eb; color: #374151;">
                                                <strong>Description:</strong>
                                                <span><?php echo htmlspecialchars($last_completed_transaction['description']); ?></span>
                                            </div>
                                            <div style="display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #e5e7eb; color: #374151;">
                                                <strong>Amount Paid:</strong>
                                                <span style="color: #3b82f6; font-weight: bold;">$<?php echo number_format($last_completed_transaction['amount'], 2); ?></span>
                                            </div>
                                            <div style="display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #e5e7eb; color: #374151;">
                                                <strong>Payment Method:</strong>
                                                <span>
                                                    <?php 
                                                    $icons = ['gcash' => '💚', 'paymaya' => '💜', 'cash' => '💵', 'bank_transfer' => '🏦'];
                                                    echo (isset($icons[$last_completed_transaction['payment_method']]) ? $icons[$last_completed_transaction['payment_method']] . ' ' : '') . ucfirst(str_replace('_', ' ', $last_completed_transaction['payment_method']));
                                                    ?>
                                                </span>
                                            </div>
                                            <div style="display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #e5e7eb; color: #374151;">
                                                <strong>Status:</strong>
                                                <span style="background: #dcfce7; color: #166534; padding: 2px 8px; border-radius: 12px; font-size: 12px; font-weight: bold;">✅ Completed</span>
                                            </div>
                                            <div style="display: flex; justify-content: space-between; padding: 8px 0; color: #374151;">
                                                <strong>Date:</strong>
                                                <span><?php echo date('M d, Y - H:i', strtotime($last_completed_transaction['created_at'])); ?></span>
                                            </div>
                                        </div>
                                    <?php else: ?>
                                        <p style="color: #666; margin-top: 10px;">No completed transactions yet.</p>
                                    <?php endif; ?>
                                </div>
                            </div>

                        <?php else: ?>
                            <!-- Ongoing Conversation -->
                            <?php 
                                $has_processing_payment = false;
                                foreach ($transactions as $trans) {
                                    if ($trans['status'] === 'processing') {
                                        $has_processing_payment = true;
                                        break;
                                    }
                                }
                            ?>

                            <?php if ($has_processing_payment): ?>
                                <div style="padding: 15px; background: #fef3c7; border: 2px solid #f59e0b; border-radius: 8px; color: #92400e; margin-bottom: 15px;">
                                    <p style="margin: 0; font-weight: bold;">⏳ Your payment is being verified...</p>
                                    <small>The admin is currently reviewing your payment proof. You'll receive a confirmation message shortly.</small>
                                </div>
                            <?php elseif (!$conversation_completed): ?>
                                <!-- Check last admin message for payment request -->
                                <?php 
                                    $last_admin_msg = null;
                                    for ($i = count($messages) - 1; $i >= 0; $i--) {
                                        if ($messages[$i]['sender_type'] === 'admin' && $messages[$i]['service_type'] === 'completed') {
                                            $last_admin_msg = $messages[$i];
                                            break;
                                        }
                                    }
                                ?>

                               
                                <?php if ($last_admin_msg && $last_admin_msg['service_type'] === 'completed'): ?>
                                      <div class="payment-section">
                                               <h4 style="color: #d97706; margin-top: 0;">💳 Payment Verification Needed</h4>
                                               <p style="color: #92400e;">Please review the payment instructions in the conversation above and submit your payment proof.</p>
                                        
                                        <form method="POST" enctype="multipart/form-data" style="display: flex; flex-direction: column; gap: 10px;">
                                            <div>
                                                <label style="display: block; margin-bottom: 5px; font-weight: bold; color: #92400e;">Amount to Pay</label>
                                                <input type="number" name="payment_amount" step="0.01" min="0.01" placeholder="Enter amount" required 
                                                       style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 5px;">
                                            </div>

                                            <div>
                                                <label style="display: block; margin-bottom: 5px; font-weight: bold; color: #92400e;">Payment Method</label>
                                                <select name="payment_method" required style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 5px;">
                                                    <option value="">-- Select Method --</option>
                                                    <option value="gcash">💚 GCash</option>
                                                    <option value="paymaya">💜 PayMaya</option>
                                                    <option value="cash">💵 Cash</option>
                                                    <option value="bank_transfer">🏦 Bank Transfer</option>
                                                </select>
                                            </div>

                                            <div>
                                                <label style="display: block; margin-bottom: 5px; font-weight: bold; color: #92400e;">📸 Upload Proof of Payment</label>
                                                <input type="file" name="payment_proof" accept="image/*,.pdf" required style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 5px;">
                                                <small style="color: #92400e;">JPG, PNG, GIF, WebP, or PDF (Max 5MB)</small>
                                            </div>

                                            <button type="submit" name="submit_payment" style="padding: 10px; background: #f59e0b; color: white; border: none; border-radius: 5px; cursor: pointer; font-weight: bold;">
                                                ✓ Submit Payment
                                            </button>
                                        </form>
                                    </div>
                                <?php else: ?>
                                    <form method="POST" style="display: flex; flex-direction: column; gap: 10px;">
                                        <div>
                                            <label style="display: block; margin-bottom: 5px; font-weight: bold;">Message Type</label>
                                            <select name="service_type" required style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 5px;">
                                                <option value="">-- Select Type --</option>
                                                <option value="general_response">💬 General Message</option>
                                                <option value="revision_request">🔄 Request Revision</option>
                                                <option value="approved">✅ Approve Design</option>
                                            </select>
                                        </div>

                                        <textarea name="message_text" placeholder="Type your message..." required 
                                                  style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; min-height: 80px; resize: vertical;"></textarea>
                                        
                                        <button type="submit" name="send_message" style="padding: 10px; background: #3b82f6; color: white; border: none; border-radius: 5px; cursor: pointer; font-weight: bold;">
                                            Send Message
                                        </button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <!-- Transactions Section -->
            <section id="transactions" class="dashboard-section">
                <h3>💳 Your Transactions</h3>
                <table class="transactions-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Description</th>
                            <th>Amount</th>
                            <th>Method</th>
                            <th>Status</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($transactions) > 0): ?>
                            <?php foreach ($transactions as $trans): ?>
                            <tr>
                                <td><?php echo $trans['id']; ?></td>
                                <td><?php echo htmlspecialchars($trans['description']); ?></td>
                                <td>$<?php echo number_format($trans['amount'], 2); ?></td>
                                <td>
                                    <?php 
                                    $icons = ['gcash' => '💚', 'paymaya' => '💜', 'cash' => '💵', 'bank_transfer' => '🏦'];
                                    echo (isset($icons[$trans['payment_method']]) ? $icons[$trans['payment_method']] . ' ' : '') . ucfirst(str_replace('_', ' ', $trans['payment_method']));
                                    ?>
                                </td>
                                <td>
                                    <span style="padding: 4px 8px; border-radius: 12px; font-size: 12px; font-weight: bold;
                                        <?php if ($trans['status'] === 'completed'): ?>
                                            background: #dcfce7; color: #166534;
                                        <?php elseif ($trans['status'] === 'processing'): ?>
                                            background: #fef3c7; color: #92400e;
                                        <?php else: ?>
                                            background: #fee2e2; color: #991b1b;
                                        <?php endif; ?>
                                    ">
                                        <?php 
                                        $status_text = [
                                            'completed' => '✅ Completed',
                                            'processing' => '🔄 Processing',
                                            'pending' => '⏳ Pending'
                                        ];
                                        echo $status_text[$trans['status']] ?? htmlspecialchars($trans['status']);
                                        ?>
                                    </span>
                                </td>
                                <td><?php echo date('M d, Y', strtotime($trans['created_at'])); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" style="text-align: center; padding: 20px;">No transactions yet.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </section>

            <!-- Profile Section -->
            <section id="profile" class="dashboard-section">
                <h3>👤 Your Profile</h3>
                <div class="profile-info">
                    <div class="profile-field">
                        <label>Full Name</label>
                        <p><?php echo htmlspecialchars($full_name); ?></p>
                    </div>
                    <div class="profile-field">
                        <label>Email</label>
                        <p><?php echo htmlspecialchars($email); ?></p>
                    </div>
                    <div class="profile-field">
                        <label>Total Spent (Completed)</label>
                        <p style="font-size: 20px; color: #3b82f6; font-weight: bold;">$<?php echo number_format($total_spent, 2); ?></p>
                    </div>
                </div>
            </section>
        </main>
    </div>

    <script>
        // Services data from PHP
        const servicesData = <?php echo json_encode($services); ?>;

        // Message templates for new conversations
        const newMessageTemplates = {
            'new_project': function(clientName) {
                return `Hi Admin,

I'm interested in starting a new design project. Could you please help me get started?

PROJECT DETAILS:
• Project Type: Design Service
• Request Date: ${new Date().toLocaleDateString()}
• Client Name: ${clientName}

WHAT I NEED:
I'm looking for professional design services for my business. I would appreciate it if you could:
1. Guide me through the project requirements
2. Provide a quote for the service
3. Explain the timeline and process
4. Answer any questions I may have

I'm excited to work with your team on this project!

Best regards,
${clientName}`;
            },

            'additional_service': function(clientName) {
                return `Hi Admin,

I was very satisfied with my previous project and would like to request an additional service.

CLIENT: ${clientName}
REQUEST DATE: ${new Date().toLocaleDateString()}

DETAILS:
I would like to discuss adding more services to my existing project. This could include:
• Design variations
• Format conversions
• Additional concepts
• Enhanced modifications
• Or other related services

Could you please let me know:
1. What additional services are available?
2. How much would it cost?
3. How long would the turnaround be?
4. What is the process?

Thank you!

Best regards,
${clientName}`;
            },

            'question': function(clientName) {
                return `Hi Admin,

I have some questions about my current project.

CLIENT: ${clientName}
INQUIRY DATE: ${new Date().toLocaleDateString()}

QUESTIONS:
I would like to know more about:
1. The current status of my project
2. Timeline for completion
3. How to request revisions
4. File formats and specifications
5. Any other details about the project

Please provide me with the information at your earliest convenience.

Best regards,
${clientName}`;
            },

            'revision': function(clientName) {
                return `Hi Admin,

I would like to request some revisions to my current project.

CLIENT: ${clientName}
REQUEST DATE: ${new Date().toLocaleDateString()}

REVISION DETAILS:
I have reviewed the current design and would like to request the following changes:

SPECIFIC CHANGES NEEDED:
1. Please specify what elements need revision
2. What improvements you're looking for
3. Any new design directions to explore
4. Color, style, or layout preferences
5. Priority level of changes

REVISION TIMELINE:
I understand that revisions may take 2-3 business days. I'm flexible and happy to work with your schedule.

Please let me know the next steps and timeline for these revisions.

Best regards,
${clientName}`;
            },

            'feedback': function(clientName) {
                return `Hi Admin,

I wanted to share my feedback about the service I received.

CLIENT: ${clientName}
FEEDBACK DATE: ${new Date().toLocaleDateString()}

TESTIMONIAL:
I am very satisfied with the design services provided. The team was professional, responsive, and delivered high-quality work.

POSITIVE ASPECTS:
• Professional and courteous service
• Fast turnaround time
• Quality of work
• Attention to detail
• Clear communication
• Willingness to revise

OVERALL EXPERIENCE:
Working with your design studio has been a pleasure. I would definitely recommend your services to others and look forward to future collaborations.

Thank you for the excellent work!

Best regards,
${clientName}`;
            },

            'other': function(clientName) {
                return `Hi Admin,

I have a general inquiry or message.

CLIENT: ${clientName}
MESSAGE DATE: ${new Date().toLocaleDateString()}

MESSAGE:
[Please provide your message details here]

I'm looking forward to hearing from you soon.

Best regards,
${clientName}`;
            }
        };

        const messageTypeDescriptions = {
            'new_project': '🆕 New Project Request - Start a completely new design project',
            'additional_service': '➕ Additional Service - Request additional work on a new project',
            'question': '❓ Question About Current Project - Ask questions regarding your existing project',
            'revision': '🔄 Request Revision - Request changes to existing designs',
            'feedback': '⭐ Feedback & Testimonial - Share your experience and feedback',
            'other': '💬 Other - General message or inquiry'
        };

        // Get elements
        const selectElement = document.getElementById('new_message_type_select');
        const textareaElement = document.getElementById('new_message_textarea');
        const infoElement = document.getElementById('new_message_type_info');
        const previewBox = document.getElementById('new_preview_box');
        const previewText = document.getElementById('new_preview_text');
        const serviceCardsContainer = document.getElementById('service_cards_container');
        const servicesGrid = document.getElementById('services_grid');
        const serviceIdInput = document.getElementById('new_service_id_select');
        const selectedServiceDisplay = document.getElementById('selected_service_display');
        const clientName = '<?php echo htmlspecialchars($full_name); ?>';

        // Render service cards
        function renderServiceCards() {
            servicesGrid.innerHTML = '';
            servicesData.forEach(service => {
                const card = document.createElement('div');
                card.className = 'service-card';
                card.innerHTML = `
                    <div class="service-card-image-placeholder">
                        ${service.image_path ? '' : '<span>No Image</span>'}
                    </div>
                    ${service.image_path ? `<img src="${service.image_path}" alt="${service.title}" class="service-card-image">` : ''}
                    <div class="service-card-content">
                        <h3 class="service-card-title">${service.title}</h3>
                        <div class="service-card-price">$${parseFloat(service.price).toFixed(2)}</div>
                        <p class="service-card-description">${service.description}</p>
                        <button type="button" class="service-card-select-btn" onclick="selectService(${service.id}, '${service.title}', ${service.price}, '${service.image_path}', '${service.description.replace(/"/g, '\\"')}')">
                            Select Service
                        </button>
                    </div>
                `;
                servicesGrid.appendChild(card);
            });
        }

        // Select service
        function selectService(id, title, price, image, description) {
            serviceIdInput.value = id;
            
            // Update selected service display
            document.getElementById('selected_service_title').textContent = title;
            document.getElementById('selected_service_price').textContent = '$' + parseFloat(price).toFixed(2);
            document.getElementById('selected_service_description').textContent = description;
            
            // Handle image display
            if (image && image.trim() !== '') {
                document.getElementById('selected_service_image').src = image;
                document.getElementById('selected_service_image').style.display = 'block';
                document.getElementById('selected_service_no_image').style.display = 'none';
            } else {
                document.getElementById('selected_service_image').style.display = 'none';
                document.getElementById('selected_service_no_image').style.display = 'block';
            }
            
            selectedServiceDisplay.classList.add('active');
            
            // Update card styling
            document.querySelectorAll('.service-card').forEach(card => card.classList.remove('selected'));
            event.target.closest('.service-card').classList.add('selected');
            document.querySelectorAll('.service-card-select-btn').forEach(btn => btn.classList.remove('selected'));
            event.target.classList.add('selected');
            event.target.textContent = '✓ Selected';
        }

        // Listen to message type change
        if (selectElement) {
            selectElement.addEventListener('change', function() {
                const selectedType = this.value;

                if (selectedType && newMessageTemplates[selectedType]) {
                    // Generate message
                    const generatedMessage = newMessageTemplates[selectedType](clientName);
                    textareaElement.value = generatedMessage;

                    // Show info
                    infoElement.textContent = messageTypeDescriptions[selectedType];
                    infoElement.style.display = 'block';

                    // Show preview
                    previewText.textContent = generatedMessage;
                    previewBox.style.display = 'block';

                    // Show service selection for additional service and new project
                    if (selectedType === 'additional_service' || selectedType === 'new_project') {
                        serviceCardsContainer.style.display = 'block';
                        renderServiceCards();
                    } else {
                        serviceCardsContainer.style.display = 'none';
                        selectedServiceDisplay.classList.remove('active');
                    }
                } else {
                    textareaElement.value = '';
                    infoElement.style.display = 'none';
                    previewBox.style.display = 'none';
                    serviceCardsContainer.style.display = 'none';
                    selectedServiceDisplay.classList.remove('active');
                }
            });
        }

        // Update preview when textarea changes
        textareaElement.addEventListener('input', function() {
            previewText.textContent = this.value;
        });

        function switchTab(tabName) {
            // Hide all tab contents
            document.querySelectorAll('.tab-content').forEach(content => {
                content.classList.remove('active');
            });

            // Show selected tab
            const selectedTab = document.getElementById(tabName + '-content');
            if (selectedTab) {
                selectedTab.classList.add('active');
            }
        }

        // Auto-scroll to bottom of conversation
        const conversationMessages = document.querySelector('.conversation-messages');
        if (conversationMessages) {
            conversationMessages.scrollTop = conversationMessages.scrollHeight;
        }
    </script>
</body>
</html>