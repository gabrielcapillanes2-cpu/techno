<?php
include 'includes/auth.php';
include 'includes/db.php';

requireAdminLogin();

$admin_id = $_SESSION['admin_id'];
$username = $_SESSION['username'];

// Fetch unread messages count
$unread_sql = "SELECT COUNT(*) as unread FROM messages WHERE is_read = 0 AND sender_type = 'client'";
$unread_result = $conn->query($unread_sql)->fetch_assoc();
$unread_count = $unread_result['unread'];

// Fetch all client conversations with their latest status
$conversations_sql = "SELECT DISTINCT m.client_id, c.full_name, c.email, 
                      MAX(m.created_at) as last_message_time,
                      m.service_type as latest_service_type
                     FROM messages m
                     JOIN clients c ON m.client_id = c.id
                     GROUP BY m.client_id, c.full_name, c.email
                     ORDER BY MAX(m.created_at) DESC";
$conversations_result = $conn->query($conversations_sql);
$conversations = $conversations_result->fetch_all(MYSQLI_ASSOC);

// Get selected conversation
$selected_client_id = isset($_GET['client_id']) ? intval($_GET['client_id']) : (count($conversations) > 0 ? $conversations[0]['client_id'] : null);

// Fetch all messages for selected client
$messages_for_client = [];
$conversation_status = null;
$client_full_name = '';
if ($selected_client_id) {
    $messages_sql = "SELECT m.*, c.full_name, c.email, s.title as service_title, s.price as service_price
                     FROM messages m
                     JOIN clients c ON m.client_id = c.id
                     LEFT JOIN services s ON m.service_id = s.id
                     WHERE m.client_id = ?
                     ORDER BY m.created_at ASC";
    $messages_stmt = $conn->prepare($messages_sql);
    $messages_stmt->bind_param("i", $selected_client_id);
    $messages_stmt->execute();
    $messages_result = $messages_stmt->get_result();
    $messages_for_client = $messages_result->fetch_all(MYSQLI_ASSOC);
    
    if (count($messages_for_client) > 0) {
        $client_full_name = $messages_for_client[0]['full_name'];
    }
    
    // Get conversation status - check if there are NEW client messages after final message
    $last_final_sql = "SELECT created_at FROM messages WHERE client_id = ? AND is_final_message = 1 ORDER BY created_at DESC LIMIT 1";
    $last_final_stmt = $conn->prepare($last_final_sql);
    $last_final_stmt->bind_param("i", $selected_client_id);
    $last_final_stmt->execute();
    $last_final_result = $last_final_stmt->get_result();
    $conversation_status = false; // Default to false (active)
    
    if ($last_final_result->num_rows > 0) {
        $final_msg_time = $last_final_result->fetch_assoc();
        
        // Check if there are client messages AFTER the final message
        $new_client_msg_sql = "SELECT COUNT(*) as new_count FROM messages WHERE client_id = ? AND sender_type = 'client' AND created_at > ?";
        $new_client_msg_stmt = $conn->prepare($new_client_msg_sql);
        $new_client_msg_stmt->bind_param("is", $selected_client_id, $final_msg_time['created_at']);
        $new_client_msg_stmt->execute();
        $new_client_msg_result = $new_client_msg_stmt->get_result()->fetch_assoc();
        
        // Only mark as completed if NO new client messages after final message
        $conversation_status = ($new_client_msg_result['new_count'] == 0);
    }
}

// Fetch total clients
$clients_sql = "SELECT COUNT(*) as total FROM clients";
$clients_result = $conn->query($clients_sql)->fetch_assoc();

// Fetch all services for admin
$all_services_sql = "SELECT * FROM services WHERE is_active = 1 ORDER BY title ASC";
$all_services_result = $conn->query($all_services_sql);
$all_services = $all_services_result->fetch_all(MYSQLI_ASSOC);

// Fetch pending transactions for admin review
$pending_transactions_sql = "SELECT t.*, c.full_name, c.email FROM transactions t
                            JOIN clients c ON t.client_id = c.id
                            WHERE t.status = 'processing'
                            ORDER BY t.created_at DESC";
$pending_transactions_result = $conn->query($pending_transactions_sql);
$pending_transactions = $pending_transactions_result->fetch_all(MYSQLI_ASSOC);

// Approve or reject transaction
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_transaction'])) {
    $transaction_id = intval($_POST['transaction_id']);
    $action = sanitize($_POST['action']);
    
    if ($action === 'approve') {
        $update_sql = "UPDATE transactions SET status = 'completed' WHERE id = ?";
        $update_stmt = $conn->prepare($update_sql);
        $update_stmt->bind_param("i", $transaction_id);
        
        if ($update_stmt->execute()) {
            // Get transaction details
            $trans_sql = "SELECT client_id, amount FROM transactions WHERE id = ?";
            $trans_stmt = $conn->prepare($trans_sql);
            $trans_stmt->bind_param("i", $transaction_id);
            $trans_stmt->execute();
            $trans_result = $trans_stmt->get_result()->fetch_assoc();
            $client_id = $trans_result['client_id'];
            $amount = $trans_result['amount'];
            
            // Send completion message to client
            $msg_sql = "INSERT INTO messages (client_id, admin_id, sender_type, message, service_type, is_final_message) VALUES (?, ?, 'admin', ?, 'payment_approved', 1)";
            $msg_stmt = $conn->prepare($msg_sql);
            $approval_msg = "✅ PAYMENT VERIFIED & APPROVED!\n\nThank you for completing your payment of \$$amount. Your payment has been successfully verified.\n\n🎉 YOUR PROJECT IS NOW COMPLETE!\n\nAll your design files are now ready for download. You can access them in the 'Downloads' section of your dashboard.\n\n📋 FILES INCLUDED:\n✓ High-resolution files (300 DPI for print)\n✓ Web-optimized versions (72 DPI for digital)\n✓ Multiple format variations\n✓ Source files for future edits\n\n👋 Thank you for choosing our design services!\n\nThis conversation has been marked as complete. If you need further assistance, feel free to start a new conversation.\n\nBest regards,\nDesign Studio Team";
            $msg_stmt->bind_param("iss", $client_id, $admin_id, $approval_msg);
            $msg_stmt->execute();
            
            header("Location: admin_dashboard.php?client_id=" . $client_id);
            exit();
        }
    } elseif ($action === 'reject') {
        $rejection_reason = sanitize($_POST['rejection_reason']);
        $update_sql = "UPDATE transactions SET status = 'pending', rejection_reason = ? WHERE id = ?";
        $update_stmt = $conn->prepare($update_sql);
        $update_stmt->bind_param("si", $rejection_reason, $transaction_id);
        
        if ($update_stmt->execute()) {
            // Get transaction details
            $trans_sql = "SELECT client_id FROM transactions WHERE id = ?";
            $trans_stmt = $conn->prepare($trans_sql);
            $trans_stmt->bind_param("i", $transaction_id);
            $trans_stmt->execute();
            $trans_result = $trans_stmt->get_result()->fetch_assoc();
            $client_id = $trans_result['client_id'];
            
            // Send rejection message to client
            $msg_sql = "INSERT INTO messages (client_id, admin_id, sender_type, message, service_type) VALUES (?, ?, 'admin', ?, 'payment_rejected')";
            $msg_stmt = $conn->prepare($msg_sql);
            $rejection_text = "❌ PAYMENT VERIFICATION FAILED\n\nWe were unable to verify your payment. Here's why:\n\n" . $rejection_reason . "\n\n📝 NEXT STEPS:\n1. Review the reason above\n2. Resubmit your payment proof\n3. Make sure the proof clearly shows the transaction details\n\nPlease reply to this message with your corrected proof of payment.\n\nThank you for your patience!";
            $msg_stmt->bind_param("iss", $client_id, $admin_id, $rejection_text);
            $msg_stmt->execute();
            
            header("Location: admin_dashboard.php?client_id=" . $client_id);
            exit();
        }
    }
}

// Reply to message
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reply_message'])) {
    $client_id = $_POST['client_id'];
    $msg_id = $_POST['msg_id'];
    $reply_text = sanitize($_POST['reply_text']);
    $service_type = sanitize($_POST['service_type']);
    
    if (!empty($reply_text) && !empty($service_type)) {
        // Insert admin reply
        $insert_sql = "INSERT INTO messages (client_id, admin_id, sender_type, message, service_type) VALUES (?, ?, 'admin', ?, ?)";
        $insert_stmt = $conn->prepare($insert_sql);
        $insert_stmt->bind_param("iiss", $client_id, $admin_id, $reply_text, $service_type);
        
        if ($insert_stmt->execute()) {
            // Mark the original message as read
            $update_sql = "UPDATE messages SET is_read = 1 WHERE id = ?";
            $update_stmt = $conn->prepare($update_sql);
            $update_stmt->bind_param("i", $msg_id);
            $update_stmt->execute();
            
            header("Location: admin_dashboard.php?client_id=" . $client_id);
            exit();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - Logo Design Studio</title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/dashboard.css">
    <style>
        .conversations-container {
            display: grid;
            grid-template-columns: 300px 1fr;
            gap: 20px;
            min-height: 600px;
        }

        .conversations-list {
            background: #f9fafb;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            overflow-y: auto;
            max-height: 600px;
        }

        .conversation-item {
            padding: 15px;
            border-bottom: 1px solid #e5e7eb;
            cursor: pointer;
            transition: all 0.3s;
        }

        .conversation-item:hover {
            background: #f3f4f6;
        }

        .conversation-item.active {
            background: #dbeafe;
            border-left: 4px solid #3b82f6;
        }

        .conversation-item h4 {
            margin: 0 0 5px 0;
            color: #1f2937;
            font-size: 14px;
        }

        .conversation-item p {
            margin: 0;
            color: #6b7280;
            font-size: 12px;
        }

        .conversation-status {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: bold;
            margin-top: 5px;
        }

        .status-active {
            background: #fef3c7;
            color: #92400e;
        }

        .status-completed {
            background: #dcfce7;
            color: #166534;
        }

        .chat-container {
            background: white;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            display: flex;
            flex-direction: column;
        }

        .chat-header {
            padding: 15px;
            border-bottom: 1px solid #e5e7eb;
            background: #f9fafb;
        }

        .chat-messages {
            flex: 1;
            overflow-y: auto;
            padding: 20px;
            display: flex;
            flex-direction: column;
            gap: 15px;
            max-height: 350px;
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

        .chat-input-area {
            padding: 15px;
            border-top: 1px solid #e5e7eb;
            background: #f9fafb;
            max-height: 450px;
            overflow-y: auto;
        }

        .conversation-completed-notice {
            background: #dcfce7;
            border: 2px solid #22c55e;
            border-radius: 8px;
            padding: 20px;
            text-align: center;
            color: #166534;
            margin: 20px 0;
        }

        .message-type-info {
            padding: 12px;
            background: #eff6ff;
            border: 1px solid #bfdbfe;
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
            max-height: 150px;
            overflow-y: auto;
        }

        .preview-box h5 {
            margin: 0 0 10px 0;
            color: #16a34a;
            font-size: 12px;
        }

        .preview-text {
            white-space: pre-wrap;
            color: #166534;
            line-height: 1.4;
            font-size: 11px;
        }

        .admin-reply-note {
            padding: 12px;
            background: #dbeafe;
            border-left: 4px solid #3b82f6;
            border-radius: 6px;
            margin-bottom: 15px;
            color: #1e40af;
            font-size: 13px;
        }

        .new-message-indicator {
            background: #dcfce7;
            border: 2px solid #22c55e;
            border-radius: 6px;
            padding: 10px;
            margin-bottom: 15px;
            color: #166534;
            font-size: 12px;
            text-align: center;
            font-weight: bold;
        }

        .service-selected-info {
            background: #f3e8ff;
            border: 1px solid #a78bfa;
            border-radius: 6px;
            padding: 10px;
            margin-top: 8px;
            font-size: 12px;
            color: #6d28d9;
        }
    </style>
</head>
<body>
    <div class="dashboard-container">
        <!-- Sidebar -->
        <aside class="sidebar">
            <div class="sidebar-header">
                <h3>🔐 Admin Panel</h3>
            </div>
            <nav class="sidebar-nav">
                <a href="admin_dashboard.php" class="nav-link active">💬 Conversations</a>
                <a href="#payments" class="nav-link" onclick="showSection('payments')">💰 Pending Payments <?php if (count($pending_transactions) > 0) echo "<span class='badge'>" . count($pending_transactions) . "</span>"; ?></a>
                <a href="admin_features.php" class="nav-link">🎨 Manage Services</a>
                <a href="logout.php" class="nav-link logout">🚪 Logout</a>
            </nav>
        </aside>

        <!-- Main Content -->
        <main class="dashboard-content">
            <!-- Top Bar -->
            <div class="top-bar">
                <h2>Conversation Management</h2>
                <div class="user-info">
                    <p>Welcome, <strong><?php echo htmlspecialchars($username); ?></strong></p>
                </div>
            </div>

            <!-- Conversations Section -->
            <section class="dashboard-section">
                <div class="conversations-container">
                    <!-- Conversations List -->
                    <div class="conversations-list">
                        <h4 style="padding: 15px; margin: 0; border-bottom: 1px solid #e5e7eb;">Active Conversations</h4>
                        <?php if (count($conversations) > 0): ?>
                            <?php foreach ($conversations as $conv): ?>
                                <?php
                                    // Check conversation status with new client message logic
                                    $last_final_check_sql = "SELECT created_at FROM messages WHERE client_id = ? AND is_final_message = 1 ORDER BY created_at DESC LIMIT 1";
                                    $last_final_check_stmt = $conn->prepare($last_final_check_sql);
                                    $last_final_check_stmt->bind_param("i", $conv['client_id']);
                                    $last_final_check_stmt->execute();
                                    $last_final_check_result = $last_final_check_stmt->get_result();
                                    $is_completed = false;
                                    $has_new_message = false;
                                    
                                    if ($last_final_check_result->num_rows > 0) {
                                        $final_check_time = $last_final_check_result->fetch_assoc();
                                        
                                        // Check if there are NEW client messages after final message
                                        $new_msg_check_sql = "SELECT COUNT(*) as new_count FROM messages WHERE client_id = ? AND sender_type = 'client' AND created_at > ?";
                                        $new_msg_check_stmt = $conn->prepare($new_msg_check_sql);
                                        $new_msg_check_stmt->bind_param("is", $conv['client_id'], $final_check_time['created_at']);
                                        $new_msg_check_stmt->execute();
                                        $new_msg_check_result = $new_msg_check_stmt->get_result()->fetch_assoc();
                                        
                                        // Only completed if NO new messages
                                        $is_completed = ($new_msg_check_result['new_count'] == 0);
                                        $has_new_message = ($new_msg_check_result['new_count'] > 0);
                                    }

                                    // Check if has unread messages
                                    $unread_check_sql = "SELECT COUNT(*) as unread_count FROM messages WHERE client_id = ? AND is_read = 0 AND sender_type = 'client'";
                                    $unread_check_stmt = $conn->prepare($unread_check_sql);
                                    $unread_check_stmt->bind_param("i", $conv['client_id']);
                                    $unread_check_stmt->execute();
                                    $unread_check_result = $unread_check_stmt->get_result()->fetch_assoc();
                                    $has_unread = $unread_check_result['unread_count'] > 0;
                                ?>
                                <a href="admin_dashboard.php?client_id=<?php echo $conv['client_id']; ?>" style="text-decoration: none; color: inherit;">
                                    <div class="conversation-item <?php echo ($selected_client_id == $conv['client_id']) ? 'active' : ''; ?>" style="<?php echo ($has_unread || $has_new_message) ? 'font-weight: bold; background: #f0fdf4;' : ''; ?>">
                                        <h4><?php echo htmlspecialchars($conv['full_name']); ?> <?php echo ($has_unread || $has_new_message) ? '🔴' : ''; ?></h4>
                                        <p><?php echo htmlspecialchars($conv['email']); ?></p>
                                        <small style="color: #9ca3af;">Last: <?php echo date('M d, H:i', strtotime($conv['last_message_time'])); ?></small>
                                        <div class="conversation-status <?php echo $is_completed ? 'status-completed' : 'status-active'; ?>">
                                            <?php echo $is_completed ? '✅ Completed' : '🔄 Active'; ?>
                                            <?php if ($has_new_message): ?>
                                                <span style="margin-left: 5px;">📬 New</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <p style="padding: 15px; color: #9ca3af;">No conversations yet</p>
                        <?php endif; ?>
                    </div>

                    <!-- Chat Area -->
                    <div class="chat-container">
                        <?php if ($selected_client_id && count($messages_for_client) > 0): ?>
                            <?php $client = $messages_for_client[0]; ?>
                            
                            <!-- Chat Header -->
                            <div class="chat-header">
                                <h3 style="margin: 0 0 5px 0;"><?php echo htmlspecialchars($client['full_name']); ?></h3>
                                <small style="color: #6b7280;"><?php echo htmlspecialchars($client['email']); ?></small>
                                <?php if ($conversation_status && !in_array($messages_for_client[count($messages_for_client)-1]['sender_type'], ['client'])): ?>
                                    <div style="margin-top: 10px; padding: 8px; background: #dcfce7; border-radius: 6px; color: #166534; font-weight: bold; font-size: 12px;">
                                        ✅ This conversation is completed
                                    </div>
                                <?php endif; ?>
                            </div>

                            <!-- Messages -->
                            <div class="chat-messages">
                                <?php foreach ($messages_for_client as $msg): ?>
                                    <div class="message <?php echo ($msg['sender_type'] === 'client') ? 'client' : 'admin'; ?>">
                                        <div>
                                            <div class="message-bubble <?php echo isset($msg['is_final_message']) && $msg['is_final_message'] ? 'final-message' : ''; ?>">
                                                <?php echo htmlspecialchars($msg['message']); ?>
                                                <?php if (!empty($msg['service_id'])): ?>
                                                    <div class="service-selected-info" style="margin-top: 8px;">
                                                        📎 Service: <?php echo htmlspecialchars($msg['service_title']); ?> - $<?php echo number_format($msg['service_price'], 2); ?>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                            <div class="message-time"><?php echo date('M d, H:i', strtotime($msg['created_at'])); ?></div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <!-- Input Area -->
                            <div class="chat-input-area">
                                <div class="admin-reply-note">
                                    <strong>💡 Tip:</strong> Select a message type to auto-generate a response template. You can edit it before sending.
                                </div>

                                <?php
                                    // Check if last message is from client with new conversation request
                                    $last_msg = end($messages_for_client);
                                    if ($last_msg && $last_msg['sender_type'] === 'client' && in_array($last_msg['service_type'], ['quote_provided', 'additional_service', 'question', 'revision', 'feedback', 'general_response'])):
                                ?>
                                <div class="new-message-indicator">
                                    ✅ Client started new conversation: <strong><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $last_msg['service_type']))); ?></strong>
                                    <?php if (!empty($last_msg['service_id'])): ?>
                                        | Service: <?php echo htmlspecialchars($last_msg['service_title']); ?>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>

                                <form method="POST">
                                    <input type="hidden" name="client_id" value="<?php echo $selected_client_id; ?>">
                                    <input type="hidden" name="msg_id" value="<?php echo $messages_for_client[count($messages_for_client)-1]['id']; ?>">
                                    <input type="hidden" class="client_name_input" value="<?php echo htmlspecialchars($client_full_name); ?>">
                                    
                                    <div style="margin-bottom: 10px;">
                                        <label style="display: block; margin-bottom: 5px; font-weight: bold; font-size: 13px;">Message Type</label>
                                        <select id="message_type_select" name="service_type" class="message_type_select" required style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 5px; font-size: 13px;">
                                            <option value="">-- Select Message Type --</option>
                                            <option value="quote_provided">📋 Quote Provided</option>
                                            <option value="approved">✅ Project Approved</option>
                                            <option value="in_progress">🎨 Work In Progress</option>
                                            <option value="revision_request">🔄 Requesting Revisions</option>
                                            <option value="completed">🎉 Service Completed</option>
                                            <option value="general_response">💬 General Response</option>
                                        </select>
                                        <div id="message_type_info" class="message-type-info" style="display: none;"></div>
                                    </div>

                                    <label style="display: block; margin-bottom: 5px; font-weight: bold; font-size: 13px;">Your Message</label>
                                    <textarea id="reply_textarea" name="reply_text" placeholder="Your message template will appear here. Edit as needed..." required style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 5px; min-height: 100px; resize: vertical; font-size: 12px;"></textarea>
                                    
                                    <!-- Preview Box -->
                                    <div id="preview_box" class="preview-box" style="display: none;">
                                        <h5>📋 Message Preview</h5>
                                        <div class="preview-text" id="preview_text"></div>
                                    </div>

                                    <button type="submit" name="reply_message" style="margin-top: 10px; width: 100%; padding: 10px; background: #3b82f6; color: white; border: none; border-radius: 5px; cursor: pointer; font-weight: bold; font-size: 13px;">
                                        Send Reply
                                    </button>
                                </form>
                            </div>

                        <?php else: ?>
                            <div style="display: flex; align-items: center; justify-content: center; height: 100%; color: #9ca3af;">
                                <p style="text-align: center; font-size: 14px;">Select a conversation to view messages</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <!-- Pending Payments Section -->
            <section id="payments" class="dashboard-section" style="display: none;">
                <h3>💰 Pending Payment Verification</h3>
                
                <?php if (count($pending_transactions) > 0): ?>
                    <?php foreach ($pending_transactions as $trans): ?>
                    <div style="background: linear-gradient(135deg, #fef3c7 0%, #fef08a 100%); border: 2px solid #f59e0b; border-radius: 8px; padding: 20px; margin-bottom: 20px;">
                        <h4 style="color: #d97706; margin-top: 0;">Payment from <?php echo htmlspecialchars($trans['full_name']); ?></h4>
                        
                        <div style="display: flex; justify-content: space-between; padding: 10px 0; border-bottom: 1px solid #fcd34d; color: #92400e; font-size: 13px;">
                            <strong>Email:</strong>
                            <span><?php echo htmlspecialchars($trans['email']); ?></span>
                        </div>

                        <div style="display: flex; justify-content: space-between; padding: 10px 0; border-bottom: 1px solid #fcd34d; color: #92400e; font-size: 13px;">
                            <strong>Amount:</strong>
                            <span style="font-size: 16px; color: #b45309; font-weight: bold;">$<?php echo number_format($trans['amount'], 2); ?></span>
                        </div>

                        <div style="display: flex; justify-content: space-between; padding: 10px 0; border-bottom: 1px solid #fcd34d; color: #92400e; font-size: 13px;">
                            <strong>Payment Method:</strong>
                            <span>
                                <?php 
                                $payment_icons = [
                                    'gcash' => '💚 GCash',
                                    'paymaya' => '💜 PayMaya',
                                    'cash' => '💵 Cash',
                                    'bank_transfer' => '🏦 Bank Transfer'
                                ];
                                echo isset($payment_icons[$trans['payment_method']]) ? $payment_icons[$trans['payment_method']] : htmlspecialchars($trans['payment_method']);
                                ?>
                            </span>
                        </div>

                        <?php if (!empty($trans['proof_of_payment'])): ?>
                        <div style="margin: 15px 0;">
                            <a href="<?php echo htmlspecialchars($trans['proof_of_payment']); ?>" target="_blank" style="display: inline-block; padding: 8px 16px; background: #3b82f6; color: white; text-decoration: none; border-radius: 6px; font-weight: bold; font-size: 12px;">
                                📸 View Payment Proof
                            </a>
                        </div>
                        <?php endif; ?>

                        <div style="display: flex; gap: 10px; margin-top: 15px;">
                            <form method="POST" style="flex: 1;">
                                <input type="hidden" name="transaction_id" value="<?php echo $trans['id']; ?>">
                                <input type="hidden" name="action" value="approve">
                                <button type="submit" name="approve_transaction" style="width: 100%; padding: 10px; background: #22c55e; color: white; border: none; border-radius: 5px; cursor: pointer; font-weight: bold; font-size: 12px;">
                                    ✓ Approve Payment
                                </button>
                            </form>

                            <button type="button" onclick="toggleReject(<?php echo $trans['id']; ?>)" style="flex: 1; padding: 10px; background: #ef4444; color: white; border: none; border-radius: 5px; cursor: pointer; font-weight: bold; font-size: 12px;">
                                ✗ Reject Payment
                            </button>
                        </div>

                        <div id="reject_<?php echo $trans['id']; ?>" style="display: none; margin-top: 15px; padding: 15px; background: white; border-radius: 6px;">
                            <form method="POST">
                                <input type="hidden" name="transaction_id" value="<?php echo $trans['id']; ?>">
                                <input type="hidden" name="action" value="reject">
                                <label style="display: block; margin-bottom: 8px; font-weight: bold; font-size: 13px;">Rejection Reason:</label>
                                <textarea name="rejection_reason" placeholder="Explain why the payment is being rejected..." required style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; min-height: 70px; font-size: 12px;"></textarea>
                                <div style="display: flex; gap: 10px; margin-top: 10px;">
                                    <button type="submit" name="approve_transaction" style="flex: 1; padding: 8px; background: #ef4444; color: white; border: none; border-radius: 5px; cursor: pointer; font-weight: bold; font-size: 12px;">Send Rejection</button>
                                    <button type="button" onclick="toggleReject(<?php echo $trans['id']; ?>)" style="flex: 1; padding: 8px; background: #999; color: white; border: none; border-radius: 5px; cursor: pointer; font-weight: bold; font-size: 12px;">Cancel</button>
                                </div>
                            </form>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div style="padding: 30px; text-align: center; background: #f0fdf4; border-radius: 8px;">
                        <p style="font-size: 14px; color: #16a34a; margin: 0;">✅ No pending payments to verify!</p>
                        <p style="color: #666; font-size: 12px; margin: 8px 0 0 0;">All client payments have been processed.</p>
                    </div>
                <?php endif; ?>
            </section>
        </main>
    </div>

    <script>
        // Services data from PHP
        const servicesData = <?php echo json_encode($all_services); ?>;

        // Message templates - SYNCED WITH CLIENT
        const messageTemplates = {
            'quote_provided': function(clientName) {
                return `Dear ${clientName},

Thank you for contacting us! I've reviewed your request and would like to gather some additional details about your project.

CLIENT INFORMATION:
• Client Name: ${clientName}
• Project Type: Design Service
• Request Date: ${new Date().toLocaleDateString()}

DETAILS NEEDED:
• What is your company's industry/niche?
• What is your budget range for this project?
• Do you have any specific design preferences or references?
• What is your ideal timeline for completion?
• What are the key messages or values you want your design to convey?
• Target audience for your design?

CONTACT US:
📧 Email: logocraftpro@gmail.com
📱 Phone: +1 (555) 123-4567
💬 Available: Monday - Friday, 9:00 AM - 6:00 PM

NEXT STEPS:
Once you provide these details, our design team will prepare a comprehensive proposal including:
✓ Detailed project timeline
✓ Design concepts and mockups
✓ Pricing breakdown
✓ Revision schedule
✓ Delivery format options

Please reply with the above information at your earliest convenience.

Best regards,
Design Studio Team`;
            },

            'approved': function(clientName) {
                return `Dear ${clientName},

Great news! Your project has been approved and we're excited to move forward. ✅

CLIENT: ${clientName}
PROJECT STATUS: APPROVED
START DATE: ${new Date().toLocaleDateString()}

NEXT STEPS:
1. Our design team will begin creating initial concepts
2. You'll receive a preview within 3-5 business days
3. We'll be available for your feedback and revisions
4. Final delivery will be completed within the agreed timeline

PROJECT TIMELINE:
• Initial Concepts: 3-5 business days
• Client Review: 2-3 business days
• Revisions (if needed): 2-3 business days
• Final Delivery: Within 24 hours of approval

CONTACT US IF YOU HAVE QUESTIONS:
📧 Email: logocraftpro@gmail.com
📱 Phone: +1 (555) 123-4567

WHAT YOU'LL RECEIVE:
✓ High-resolution design files
✓ Multiple format variations
✓ Source files for future edits
✓ Color variations

We're committed to delivering exceptional work that exceeds your expectations. If you have any questions or concerns in the meantime, please don't hesitate to reach out.

Best regards,
Design Studio Team`;
            },

            'in_progress': function(clientName) {
                return `Dear ${clientName},

Your project is currently in progress! Our design team is actively working on your request. 🎨

CLIENT: ${clientName}
PROJECT STATUS: IN DEVELOPMENT
CURRENT DATE: ${new Date().toLocaleDateString()}

STATUS UPDATE:
✓ Project received and reviewed
✓ Design brief analyzed
✓ Initial concepts in development
⏳ Expected completion: Within the next 2-3 business days

WHAT WE'RE WORKING ON:
• Creating multiple design concepts
• Incorporating your brand values and preferences
• Ensuring high-quality and professional output
• Preparing mockups for your review

CONTACT US FOR UPDATES:
📧 Email: logocraftpro@gmail.com
📱 Phone: +1 (555) 123-4567

UPCOMING MILESTONES:
1. Initial designs will be ready by: ${new Date(Date.now() + 3*24*60*60*1000).toLocaleDateString()}
2. Your feedback period: 2-3 business days
3. Revisions (if applicable): 2-3 business days
4. Final delivery: As per agreed timeline

We're committed to delivering high-quality work that meets your expectations. Once we have something to show you, we'll send over the initial designs for your review.

Best regards,
Design Studio Team`;
            },

            'revision_request': function(clientName) {
                return `Dear ${clientName},

Thank you for your valuable feedback! I've reviewed your comments and suggestions regarding your project.

CLIENT: ${clientName}
PROJECT STATUS: REVISION REQUESTED
FEEDBACK RECEIVED: ${new Date().toLocaleDateString()}

To ensure we implement the changes exactly as you envision them, please clarify the following:

REVISION DETAILS:
• Which specific elements would you like revised?
• What changes or improvements are you looking for?
• Are there any new design directions you'd like us to explore?
• Any color, style, or layout preferences?
• Priority level of requested changes?

CONTACT US FOR CLARIFICATIONS:
📧 Email: logocraftpro@gmail.com
📱 Phone: +1 (555) 123-4567

REVISION TIMELINE:
Once we receive your clarification, we will:
1. Review and prioritize all requested changes
2. Implement revisions within 2-3 business days
3. Send you updated designs for final approval

REVISION POLICY:
• Unlimited minor revisions included
• Major design direction changes: Discussed separately
• Timeline may adjust based on revision scope

Please provide as much detail as possible so our team can deliver exactly what you're looking for.

Best regards,
Design Studio Team`;
            },

            'completed': function(clientName) {
                return `Dear ${clientName},

Excellent! Your project is now complete! 🎉

═══════════════════════════════════════════════════════════════════
                      SERVICE COMPLETION DETAILS
═══════════════════════════════════════════════════════════════════

CLIENT: ${clientName}
PROJECT STATUS: COMPLETED ✅
COMPLETION DATE: ${new Date().toLocaleDateString()}

YOUR FINAL DESIGN PACKAGE INCLUDES:
✓ High-resolution files (300 DPI for print)
✓ Web-optimized versions (72 DPI for digital)
✓ Multiple format variations (PNG, JPG, PDF, SVG)
✓ Color variations and alternate versions
✓ Source files for future edits
✓ Brand guidelines document (if applicable)

DELIVERABLES:
• Logo files in all requested formats
• Design mockups and presentations
• Color palette reference guide
• Font specifications
• Usage guidelines

═══════════════════════════════════════════════════════════════════
                         PAYMENT INFORMATION
═══════════════════════════════════════════════════════════════════

To complete your order, please choose one of the following payment methods:

💚 GCASH (Mobile Payment)
   Fast and convenient payment via GCash app
   Perfect for quick transactions
   GCash Number: 0917-123-4567
   Link: https://www.gcash.com/
   Send Money Link: https://www.gcash.com/send

💜 PAYMAYA (Online Payment)
   Secure online payment platform
   Credit/Debit card accepted
   Link: https://www.paymaya.com/
   Pay Now: https://www.paymaya.com/send
   Contact: +1 (555) 123-4567

💵 CASH PAYMENT (Direct Payment)
   Pay in person or via cash on delivery
   No online transaction fees
   📧 Email: logocraftpro@gmail.com
   📱 Phone: +1 (555) 123-4567
   Available: Monday - Friday, 9:00 AM - 6:00 PM

🏦 BANK TRANSFER (Direct Deposit)
   Transfer directly to our account
   Please provide proof of payment
   Bank Name: Philippine National Bank (PNB)
   Account Name: Logo Design Studio
   Account Number: 1234-5678-9012
   Branch Code: 001
   Contact: +1 (555) 123-4567

═══════════════════════════════════════════════════════════════════
                         NEXT STEPS:
════════════════════════════════════════════════════════════════��══

1. Choose your preferred payment method from above
2. Complete the payment
3. Reply to this message with your payment proof
4. Upon payment confirmation, your files will be available for download

HOW TO USE YOUR DESIGNS:
• Print: Use high-resolution versions (300 DPI)
• Digital/Web: Use web-optimized versions (72 DPI)
• Social Media: Use provided square and rectangular formats
• Editing: Use source files with graphics editing software

═══════════════════════════════════════════════════════════════════
                      TECHNICAL SUPPORT
═══════════════════════════════════════════════════════════════════

If you need assistance with:
• Payment methods or payment issues
• Format conversions
• Color adjustments
• Size modifications
• Additional file formats
• Any technical questions

CONTACT US:
📧 Email: logocraftpro@gmail.com
📱 Phone: +1 (555) 123-4567
💬 Available: Monday - Friday, 9:00 AM - 6:00 PM

═══════════════════════════════════════════════════════════════════

Thank you for choosing our design services! We hope you're absolutely pleased with the results and we look forward to working with you again in the future.

Best regards,
Design Studio Team
🎨 Your Partner in Creative Excellence`;
            },

            'general_response': function(clientName) {
                return `Dear ${clientName},

Thank you for reaching out to us! We appreciate your message and your interest in our design services.

CLIENT: ${clientName}
INQUIRY DATE: ${new Date().toLocaleDateString()}

We've received your inquiry and will review the details you've provided. Our team is committed to understanding your needs and delivering the best possible solution for your project.

NEXT STEPS:
1. We will analyze your requirements thoroughly
2. Our design director will contact you within 24 hours
3. We'll discuss your vision, budget, and timeline
4. A customized proposal will be prepared for you

CONTACT US:
📧 Email: logocraftpro@gmail.com
📱 Phone: +1 (555) 123-4567
💬 Available: Monday - Friday, 9:00 AM - 6:00 PM

If you have any immediate questions or would like to provide additional information, please feel free to reply to this message.

We look forward to collaborating with you and creating something amazing!

Best regards,
Design Studio Team`;
            }
        };

        const typeDescriptions = {
            'quote_provided': '📋 Quote Provided - Send project requirements inquiry to client',
            'approved': '✅ Project Approved - Confirm project is approved and starting',
            'in_progress': '🎨 Work In Progress - Update client on current progress',
            'revision_request': '🔄 Requesting Revisions - Ask client for feedback and revisions',
            'completed': '🎉 Service Completed - Announce project completion with payment options',
            'general_response': '💬 General Response - Send a general message to client'
        };

        // Get elements
        const selectElement = document.getElementById('message_type_select');
        const textareaElement = document.getElementById('reply_textarea');
        const infoElement = document.getElementById('message_type_info');
        const previewBox = document.getElementById('preview_box');
        const previewText = document.getElementById('preview_text');
        const clientNameInput = document.querySelector('.client_name_input');
        const clientName = clientNameInput ? clientNameInput.value : 'Client';

        // Listen to select change
        if (selectElement) {
            selectElement.addEventListener('change', function() {
                const selectedType = this.value;
                
                if (selectedType && messageTemplates[selectedType]) {
                    // Generate message
                    const generatedMessage = messageTemplates[selectedType](clientName);
                    textareaElement.value = generatedMessage;

                    // Show info
                    infoElement.textContent = typeDescriptions[selectedType];
                    infoElement.style.display = 'block';

                    // Show preview
                    previewText.textContent = generatedMessage;
                    previewBox.style.display = 'block';
                } else {
                    textareaElement.value = '';
                    infoElement.style.display = 'none';
                    previewBox.style.display = 'none';
                }
            });
        }

        // Update preview when textarea changes
        textareaElement.addEventListener('input', function() {
            previewText.textContent = this.value;
        });

        function toggleReject(transactionId) {
            const form = document.getElementById(`reject_${transactionId}`);
            form.style.display = form.style.display === 'none' ? 'block' : 'none';
        }

        function showSection(sectionId) {
            document.querySelectorAll('section').forEach(section => {
                section.style.display = 'none';
            });
            document.getElementById(sectionId).style.display = 'block';
        }

        // Auto-scroll to bottom of messages
        const chatMessages = document.querySelector('.chat-messages');
        if (chatMessages) {
            chatMessages.scrollTop = chatMessages.scrollHeight;
        }
    </script>
    
</body>
</html>