<?php
include 'includes/auth.php';
include 'includes/db.php';

requireAdminLogin();

$admin_id = $_SESSION['admin_id'];
$message = '';

// Add new service
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_service'])) {
    $title = sanitize($_POST['title']);
    $description = sanitize($_POST['description']);
    $price = sanitize($_POST['price']);
    $image_path = '';

    // Handle image upload
    if (isset($_FILES['example_image']) && $_FILES['example_image']['error'] === UPLOAD_ERR_OK) {
        $upload_dir = 'uploads/service_images/';
        
        // Create directory if it doesn't exist
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }

        $file_tmp = $_FILES['example_image']['tmp_name'];
        $file_name = $_FILES['example_image']['name'];
        $file_size = $_FILES['example_image']['size'];
        
        // Validate file type
        $allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $file_type = mime_content_type($file_tmp);
        
        // Validate file size (max 5MB)
        if ($file_size > 5 * 1024 * 1024) {
            $message = '<div class="alert alert-error">Image size must be less than 5MB!</div>';
        } elseif (!in_array($file_type, $allowed_types)) {
            $message = '<div class="alert alert-error">Invalid image format! Allowed: JPG, PNG, GIF, WebP</div>';
        } else {
            // Generate unique filename
            $unique_name = uniqid('service_') . '_' . basename($file_name);
            $file_path = $upload_dir . $unique_name;
            
            if (move_uploaded_file($file_tmp, $file_path)) {
                $image_path = $file_path;
            } else {
                $message = '<div class="alert alert-error">Error uploading image!</div>';
            }
        }
    }

    if (!empty($title) && !empty($description) && !empty($price) && empty($message)) {
        $insert_sql = "INSERT INTO services (title, description, price, image_path, is_active) VALUES (?, ?, ?, ?, 1)";
        $insert_stmt = $conn->prepare($insert_sql);
        $insert_stmt->bind_param("ssds", $title, $description, $price, $image_path);

        if ($insert_stmt->execute()) {
            $message = '<div class="alert alert-success">Service added successfully!</div>';
        } else {
            $message = '<div class="alert alert-error">Error adding service!</div>';
        }
    } elseif (empty($message)) {
        $message = '<div class="alert alert-error">Please fill in all required fields!</div>';
    }
}

// Update service
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_service'])) {
    $service_id = intval($_POST['service_id']);
    $title = sanitize($_POST['title']);
    $description = sanitize($_POST['description']);
    $price = floatval($_POST['price']);
    
    // Get current service to check for existing image
    $current_sql = "SELECT image_path FROM services WHERE id = ?";
    $current_stmt = $conn->prepare($current_sql);
    $current_stmt->bind_param("i", $service_id);
    $current_stmt->execute();
    $current_service = $current_stmt->get_result()->fetch_assoc();
    $image_path = $current_service['image_path'];

    // Handle image upload
    if (isset($_FILES['example_image']) && $_FILES['example_image']['error'] === UPLOAD_ERR_OK) {
        $upload_dir = 'uploads/service_images/';
        
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }

        $file_tmp = $_FILES['example_image']['tmp_name'];
        $file_name = $_FILES['example_image']['name'];
        $file_size = $_FILES['example_image']['size'];
        
        $allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $file_type = mime_content_type($file_tmp);
        
        if ($file_size > 5 * 1024 * 1024) {
            $message = '<div class="alert alert-error">Image size must be less than 5MB!</div>';
        } elseif (!in_array($file_type, $allowed_types)) {
            $message = '<div class="alert alert-error">Invalid image format! Allowed: JPG, PNG, GIF, WebP</div>';
        } else {
            // Delete old image if exists
            if (!empty($current_service['image_path']) && file_exists($current_service['image_path'])) {
                unlink($current_service['image_path']);
            }
            
            $unique_name = uniqid('service_') . '_' . basename($file_name);
            $file_path = $upload_dir . $unique_name;
            
            if (move_uploaded_file($file_tmp, $file_path)) {
                $image_path = $file_path;
            } else {
                $message = '<div class="alert alert-error">Error uploading image!</div>';
            }
        }
    }

    if (empty($message)) {
        $update_sql = "UPDATE services SET title = ?, description = ?, price = ?, image_path = ? WHERE id = ?";
        $update_stmt = $conn->prepare($update_sql);
        $update_stmt->bind_param("ssdsi", $title, $description, $price, $image_path, $service_id);

        if ($update_stmt->execute()) {
            $message = '<div class="alert alert-success">Service updated successfully!</div>';
        } else {
            $message = '<div class="alert alert-error">Error updating service!</div>';
        }
    }
}

// Delete service
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $service_id = intval($_GET['delete']);
    
    // Get image path before deleting
    $get_image_sql = "SELECT image_path FROM services WHERE id = ?";
    $get_image_stmt = $conn->prepare($get_image_sql);
    $get_image_stmt->bind_param("i", $service_id);
    $get_image_stmt->execute();
    $service_img = $get_image_stmt->get_result()->fetch_assoc();
    
    $delete_sql = "DELETE FROM services WHERE id = ?";
    $delete_stmt = $conn->prepare($delete_sql);
    $delete_stmt->bind_param("i", $service_id);

    if ($delete_stmt->execute()) {
        // Delete image file if exists
        if (!empty($service_img['image_path']) && file_exists($service_img['image_path'])) {
            unlink($service_img['image_path']);
        }
        $message = '<div class="alert alert-success">Service deleted successfully!</div>';
    }
}

// Toggle service status
if (isset($_GET['toggle']) && is_numeric($_GET['toggle'])) {
    $service_id = intval($_GET['toggle']);
    $toggle_sql = "UPDATE services SET is_active = NOT is_active WHERE id = ?";
    $toggle_stmt = $conn->prepare($toggle_sql);
    $toggle_stmt->bind_param("i", $service_id);
    $toggle_stmt->execute();
    header("Location: admin_features.php");
    exit();
}

// Fetch all services
$services_sql = "SELECT * FROM services ORDER BY created_at DESC";
$services_result = $conn->query($services_sql);
$services = $services_result->fetch_all(MYSQLI_ASSOC);

$edit_service = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $service_id = intval($_GET['edit']);
    $edit_sql = "SELECT * FROM services WHERE id = ?";
    $edit_stmt = $conn->prepare($edit_sql);
    $edit_stmt->bind_param("i", $service_id);
    $edit_stmt->execute();
    $edit_service = $edit_stmt->get_result()->fetch_assoc();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Services - Logo Design Studio</title>
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/dashboard.css">
</head>
<body>
    <div class="dashboard-container">
        <!-- Sidebar -->
        <aside class="sidebar">
            <div class="sidebar-header">
                <h3>🔐 Admin Panel</h3>
            </div>
            <nav class="sidebar-nav">
                <a href="admin_dashboard.php" class="nav-link">📊 Dashboard</a>
                <a href="admin_dashboard.php#messages" class="nav-link">💬 Messages</a>
                <a href="admin_features.php" class="nav-link active">🎨 Manage Services</a>
                <a href="admin_dashboard.php#clients" class="nav-link">👥 Clients</a>
                <a href="logout.php" class="nav-link logout">🚪 Logout</a>
            </nav>
        </aside>

        <!-- Main Content -->
        <main class="dashboard-content">
            <!-- Top Bar -->
            <div class="top-bar">
                <h2>Manage Services</h2>
                <a href="admin_dashboard.php" class="btn-back">← Back to Dashboard</a>
            </div>

            <?php echo $message; ?>

            <div class="manage-services">
                <!-- Add Service Form -->
                <section class="dashboard-section">
                    <h3><?php echo $edit_service ? 'Edit Service' : 'Add New Service'; ?></h3>
                    <form method="POST" class="service-form" enctype="multipart/form-data">
                        <?php if ($edit_service): ?>
                            <input type="hidden" name="service_id" value="<?php echo $edit_service['id']; ?>">
                        <?php endif; ?>

                        <div class="form-group">
                            <label for="title">Service Title *</label>
                            <input type="text" id="title" name="title" required 
                                   value="<?php echo $edit_service ? htmlspecialchars($edit_service['title']) : ''; ?>"
                                   placeholder="e.g., Logo Design">
                        </div>

                        <div class="form-group">
                            <label for="description">Description *</label>
                            <textarea id="description" name="description" required rows="4"
                                      placeholder="Describe the service..."><?php echo $edit_service ? htmlspecialchars($edit_service['description']) : ''; ?></textarea>
                        </div>

                        <div class="form-group">
                            <label for="price">Price ($) *</label>
                            <input type="number" id="price" name="price" required step="0.01" min="0"
                                   value="<?php echo $edit_service ? $edit_service['price'] : ''; ?>"
                                   placeholder="0.00">
                        </div>

                        <div class="form-group">
                            <label for="example_image">Example Design Image (Optional)</label>
                            <input type="file" id="example_image" name="example_image" accept="image/*">
                            <small style="display: block; margin-top: 5px; color: #666;">Accepted formats: JPG, PNG, GIF, WebP (Max 5MB)</small>
                            <?php if ($edit_service && !empty($edit_service['image_path']) && file_exists($edit_service['image_path'])): ?>
                                <div style="margin-top: 10px;">
                                    <p><strong>Current Image:</strong></p>
                                    <img src="<?php echo htmlspecialchars($edit_service['image_path']); ?>" alt="Service Image" style="max-width: 200px; max-height: 200px; border-radius: 5px;">
                                </div>
                            <?php endif; ?>
                        </div>

                        <button type="submit" name="<?php echo $edit_service ? 'update_service' : 'add_service'; ?>" class="btn-submit">
                            <?php echo $edit_service ? 'Update Service' : 'Add Service'; ?>
                        </button>
                        <?php if ($edit_service): ?>
                            <a href="admin_features.php" class="btn-secondary" style="margin-left: 10px;">Cancel</a>
                        <?php endif; ?>
                    </form>
                </section>

                <!-- Services List -->
                <section class="dashboard-section">
                    <h3>All Services (<?php echo count($services); ?>)</h3>
                    <div class="services-admin-list">
                        <?php if (count($services) > 0): ?>
                            <?php foreach ($services as $service): ?>
                            <div class="service-admin-card">
                                <?php if (!empty($service['image_path']) && file_exists($service['image_path'])): ?>
                                    <div class="service-image" style="margin-bottom: 10px;">
                                        <img src="<?php echo htmlspecialchars($service['image_path']); ?>" alt="<?php echo htmlspecialchars($service['title']); ?>" style="max-width: 100%; max-height: 200px; border-radius: 5px;">
                                    </div>
                                <?php endif; ?>
                                <div class="service-header">
                                    <h4><?php echo htmlspecialchars($service['title']); ?></h4>
                                    <span class="service-price">$<?php echo number_format($service['price'], 2); ?></span>
                                </div>
                                <p class="service-desc"><?php echo htmlspecialchars(substr($service['description'], 0, 100)); ?><?php echo strlen($service['description']) > 100 ? '...' : ''; ?></p>
                                <div class="service-status">
                                    Status: 
                                    <span class="status-badge <?php echo $service['is_active'] ? 'status-active' : 'status-inactive'; ?>">
                                        <?php echo $service['is_active'] ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </div>
                                <div class="service-actions">
                                    <a href="?edit=<?php echo $service['id']; ?>" class="btn-small">Edit</a>
                                    <a href="?toggle=<?php echo $service['id']; ?>" class="btn-small-secondary">
                                        <?php echo $service['is_active'] ? 'Deactivate' : 'Activate'; ?>
                                    </a>
                                    <a href="?delete=<?php echo $service['id']; ?>" class="btn-small-danger" onclick="return confirm('Are you sure you want to delete this service?')">Delete</a>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <p>No services yet. Create your first service above!</p>
                        <?php endif; ?>
                    </div>
                </section>
            </div>
        </main>
    </div>

    <script src="js/script.js"></script>
</body>
</html>