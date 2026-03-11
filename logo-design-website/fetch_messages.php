<?php
include 'includes/auth.php';
include 'includes/db.php';

requireAdminLogin();

$admin_id = $_SESSION['admin_id'];
$client_id = isset($_GET['client_id']) ? intval($_GET['client_id']) : null;

if (!$client_id) {
    echo json_encode(['html' => '']);
    exit;
}

// Fetch all messages for selected client
$messages_sql = "SELECT m.*, c.full_name, c.email, s.title as service_title, s.price as service_price
                 FROM messages m
                 JOIN clients c ON m.client_id = c.id
                 LEFT JOIN services s ON m.service_id = s.id
                 WHERE m.client_id = ?
                 ORDER BY m.created_at ASC";
$messages_stmt = $conn->prepare($messages_sql);
$messages_stmt->bind_param("i", $client_id);
$messages_stmt->execute();
$messages_result = $messages_stmt->get_result();
$messages_for_client = $messages_result->fetch_all(MYSQLI_ASSOC);

// Build HTML for messages
$html = '';
if (count($messages_for_client) > 0) {
    foreach ($messages_for_client as $msg) {
        $html .= '<div class="message ' . ($msg['sender_type'] === 'client' ? 'client' : 'admin') . '">';
        $html .= '<div>';
        $html .= '<div class="message-bubble ' . (isset($msg['is_final_message']) && $msg['is_final_message'] ? 'final-message' : '') . '">';
        $html .= htmlspecialchars($msg['message']);
        if (!empty($msg['service_id'])) {
            $html .= '<div class="service-selected-info" style="margin-top: 8px;">📎 Service: ' . htmlspecialchars($msg['service_title']) . ' - $' . number_format($msg['service_price'], 2) . '</div>';
        }
        $html .= '</div>';
        $html .= '<div class="message-time">' . date('M d, H:i', strtotime($msg['created_at'])) . '</div>';
        $html .= '</div>';
        $html .= '</div>';
    }
} else {
    $html = '<div style="display: flex; align-items: center; justify-content: center; height: 100%;"><p style="color: #9ca3af; text-align: center;">No messages yet</p></div>';
}

echo json_encode(['html' => $html]);
exit;
?>