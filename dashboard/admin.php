<?php
require_once __DIR__ . '/../management/common.php';
$admin = requireAdmin($pdo);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Administrator Dashboard</title>
    <link rel="stylesheet" href="../styles.css">
    <link rel="stylesheet" href="dashboard.css">
</head>
<body>
    <header class="banner">
        <div class="logo">Luscid University Portal</div>
        <nav class="menu"><a href="../account/logout.php">Log Out</a></nav>
    </header>
    <div class="dashboard-container">
        <aside class="sidebar">
            <h2>Administrator Menu</h2>
            <nav><ul style="width:100%;">
                <li><a href="account_settings.php">Account Settings</a></li>
                <li><a href="../catalog/course_search.php">View Course Sections</a></li>
            </ul></nav>
        </aside>
        <main class="main-content">
            <h1 class="welcome-header">Welcome, <?= h($admin['First_Name'] . ' ' . $admin['Last_Name']) ?></h1>
            <p>Administrator priority level: <strong><?= h($admin['Security_Level']) ?></strong></p>
            <h2 class="section-title">University Administration</h2>
            <div class="admin-links">
                <a class="admin-card" href="../management/users.php">
                    <strong>User Management</strong>
                    <span>Manage accounts, advising, student types, holds, and administrator priority.</span>
                </a>
                <a class="admin-card" href="../management/courses.php">
                    <strong>Course Management</strong>
                    <span>Manage semesters, courses, prerequisites, major requirements, and course sections.</span>
                </a>
                <a class="admin-card" href="../management/departments.php">
                    <strong>Departments &amp; Majors</strong>
                    <span>Manage departments and majors, and review majors by department.</span>
                </a>
                <a class="admin-card" href="../management/buildings.php">
                    <strong>Building &amp; Room Management</strong>
                    <span>Add buildings and rooms, including batches of rooms.</span>
                </a>
            </div>
        </main>
    </div>
</body>
</html>
