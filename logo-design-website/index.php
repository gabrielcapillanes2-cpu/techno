<?php
session_start();
include 'includes/db.php';

// Fetch active services
$sql = "SELECT * FROM services WHERE is_active = 1 ORDER BY created_at DESC";
$services_result = $conn->query($sql);
$services = $services_result->fetch_all(MYSQLI_ASSOC);

// Fetch recent reviews
$sql = "SELECT c.full_name, r.rating, r.review_text FROM reviews r 
        JOIN clients c ON r.client_id = c.id 
        ORDER BY r.created_at DESC LIMIT 6";
$reviews_result = $conn->query($sql);
$reviews = $reviews_result->fetch_all(MYSQLI_ASSOC);

// Handle contact messages
$contact_message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['contact_submit'])) {
    $name = sanitize($_POST['contact_name']);
    $email = sanitize($_POST['contact_email']);
    $message_text = sanitize($_POST['contact_message']);

    if (!empty($name) && !empty($email) && !empty($message_text)) {
        // Store contact message in database
        $insert_sql = "INSERT INTO contact_messages (name, email, message, is_read) VALUES (?, ?, ?, 0)";
        $insert_stmt = $conn->prepare($insert_sql);
        $insert_stmt->bind_param("sss", $name, $email, $message_text);

        if ($insert_stmt->execute()) {
            $contact_message = '<div class="alert alert-success">Thank you! We\'ll get back to you soon.</div>';
        } else {
            $contact_message = '<div class="alert alert-error">Error sending message. Please try again.</div>';
        }
    } else {
        $contact_message = '<div class="alert alert-error">All fields are required!</div>';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Creative Logo Design Studio</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
    <!-- Navigation Bar -->
    <nav class="navbar">
        <div class="navbar-container">
            <div class="logo">
                <h1>🎨 LogoDesign Studio</h1>
            </div>
            <ul class="nav-menu">
                <li><a href="#services">Services</a></li>
                <li><a href="#reviews">Reviews</a></li>
                <li><a href="#contact">Contact Us</a></li>
                <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'client'): ?>
                    <li><a href="client_dashboard.php" class="btn-primary">Dashboard</a></li>
                    <li><a href="logout.php" class="btn-danger">Logout</a></li>
                <?php elseif (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
                    <li><a href="admin_dashboard.php" class="btn-primary">Admin Panel</a></li>
                    <li><a href="logout.php" class="btn-danger">Logout</a></li>
                <?php else: ?>
                    <li><a href="login.php" class="btn-primary">Client Login</a></li>
                    <li><a href="signup.php" class="btn-secondary">Client Sign Up</a></li>
                    <li><a href="admin_login.php" class="btn-admin">Admin Login</a></li>
                <?php endif; ?>
            </ul>
        </div>
    </nav>

    <!-- Hero Section -->
    <section class="hero">
        <div class="hero-content">
            <h2>Your Brand, Our Art</h2>
            <p>Professional Logo Design & Branding Services</p>
            <button onclick="document.getElementById('services').scrollIntoView({behavior: 'smooth'});" class="cta-button">Explore Services</button>
        </div>
    </section>

    <!-- Features Section -->
    <section class="features">
        <div class="container">
            <h2>Why Choose Us?</h2>
            <div class="features-grid">
                <div class="feature-card">
                    <div class="feature-icon">✨</div>
                    <h3>Creative Design</h3>
                    <p>Unique and professional designs tailored to your brand</p>
                </div>
                <div class="feature-card">
                    <div class="feature-icon">⚡</div>
                    <h3>Fast Delivery</h3>
                    <p>Quick turnaround time without compromising quality</p>
                </div>
                <div class="feature-card">
                    <div class="feature-icon">🛡️</div>
                    <h3>Full Support</h3>
                    <p>24/7 customer support and unlimited revisions</p>
                </div>
                <div class="feature-card">
                    <div class="feature-icon">💰</div>
                    <h3>Affordable Pricing</h3>
                    <p>Competitive prices for premium quality designs</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Services Section -->
    <section id="services" class="services">
        <div class="container">
            <h2>Our Services</h2>
            <div class="services-grid">
                <?php foreach ($services as $service): ?>
                <div class="service-card">
                    <div class="service-icon">🎯</div>
                    <h3><?php echo htmlspecialchars($service['title']); ?></h3>
                    <p><?php echo htmlspecialchars($service['description']); ?></p>
                    <div class="service-price">$<?php echo number_format($service['price'], 2); ?></div>
                    <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'client'): ?>
                        <button class="btn-service" onclick="location.href='client_dashboard.php#messages'">Message Now</button>
                    <?php else: ?>
                        <button class="btn-service" onclick="location.href='signup.php'">Get Started</button>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- Reviews Section -->
    <section id="reviews" class="reviews">
        <div class="container">
            <h2>Client Reviews</h2>
            <div class="reviews-grid">
                <?php if (count($reviews) > 0): ?>
                    <?php foreach ($reviews as $review): ?>
                    <div class="review-card">
                        <div class="review-rating">
                            <?php for ($i = 0; $i < $review['rating']; $i++): ?>
                                ⭐
                            <?php endfor; ?>
                        </div>
                        <p class="review-text">"<?php echo htmlspecialchars($review['review_text']); ?>"</p>
                        <p class="review-author">— <?php echo htmlspecialchars($review['full_name']); ?></p>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p>No reviews yet. Be the first to review us!</p>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- Contact Section -->
    <section id="contact" class="contact">
        <div class="container">
            <h2>Get In Touch</h2>
            
            <?php echo $contact_message; ?>

            <div class="contact-content">
                <div class="contact-info">
                    <div class="info-item">
                        <h4>📧 Email</h4>
                        <p>logocraftpro@gmail.com</p>
                    </div>
                    <div class="info-item">
                        <h4>📞 Phone</h4>
                        <p>+1 (555) 123-4567</p>
                    </div>
                    <div class="info-item">
                        <h4>📍 Location</h4>
                        <p>Samson Ville, Dau, Mabalacat City, Pampanga</p>
                    </div>
                </div>
                <form class="contact-form" method="POST" action="">
                    <input type="text" name="contact_name" placeholder="Your Name" required>
                    <input type="email" name="contact_email" placeholder="Your Email" required>
                    <textarea name="contact_message" placeholder="Your Message" rows="5" required></textarea>
                    <button type="submit" name="contact_submit" class="btn-submit">Send Message</button>
                </form>
            </div>
        </div>
    </section>

    <!-- Footer -->
    <footer class="footer">
        <p>&copy; 2026 LogoDesign Studio. All rights reserved.</p>
    </footer>

    <script src="js/script.js"></script>
</body>
</html>