<?php
session_start();
require_once __DIR__ . '/../db.php';

if (!isset($_SESSION['logged_in'], $_SESSION['user_id']) || $_SESSION['logged_in'] !== true) {
    header('Location: ../account/login.php');
    exit;
}

$viewerId = filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT);
if ($viewerId === false || $viewerId === null || $viewerId <= 0) {
    http_response_code(403);
    echo 'Access denied.';
    exit;
}

$roleStmt = $pdo->prepare(
    'SELECT
        EXISTS(SELECT 1 FROM Faculty WHERE Faculty_ID=?) AS Is_Faculty,
        EXISTS(SELECT 1 FROM Admin WHERE Admin_ID=?) AS Is_Admin,
        EXISTS(SELECT 1 FROM Student WHERE Student_ID=?) AS Is_Student'
);
$roleStmt->execute([$viewerId, $viewerId, $viewerId]);
$viewerRole = $roleStmt->fetch();
if (!$viewerRole || (!$viewerRole['Is_Faculty'] && !$viewerRole['Is_Admin'] && !$viewerRole['Is_Student'])) {
    http_response_code(403);
    echo 'Access denied.';
    exit;
}

$studentId = filter_input(INPUT_GET, 'view_transcript', FILTER_VALIDATE_INT);
if ($studentId === false || $studentId === null || $studentId <= 0) {
    http_response_code(400);
    echo "A valid student ID is required.";
    exit;
}

if (!$viewerRole['Is_Faculty'] && !$viewerRole['Is_Admin'] && (int)$viewerId !== (int)$studentId) {
    http_response_code(403);
    echo 'You are not allowed to view another student\'s transcript.';
    exit;
}

$userStmt = $pdo->prepare(
    'SELECT u.First_Name,u.Last_Name
     FROM Student s JOIN User u ON u.User_ID=s.Student_ID
     WHERE s.Student_ID=:student_id'
);
$userStmt->execute([':student_id' => $studentId]);
$user = $userStmt->fetch();
if (!$user) {
    http_response_code(404);
    echo "Student not found.";
    exit;
}

// Fetch Grades grouped/ordered by Semester
$sql = "SELECT 
            cs.CRN,
            cs.Section_No,
            c.Course_Name,
            c.Course_Credits,
            e.Grade,
            s.Semester_Name,
            s.Year,
            s.Start_Date
        FROM Enrollment e
        JOIN Course_Section cs ON e.CRN = cs.CRN
        JOIN Course c ON cs.Course_ID = c.Course_ID
        JOIN Semester s ON cs.Semester_ID = s.Semester_ID
        WHERE e.Student_ID = :student_id
        ORDER BY s.Start_Date DESC, c.Course_Name ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute([':student_id' => $studentId]);
$grades = $stmt->fetchAll();

// Group grades by semester
$transcript = [];
foreach ($grades as $row) {
    $semKey = $row['Semester_Name'] . ' ' . $row['Year'];
    $transcript[$semKey][] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Unofficial Transcript</title>
    <link rel="stylesheet" href="dashboard.css">
    <link rel="stylesheet" href="../styles.css">
</head>
<body>
    <header class="banner">
        <div class="logo">Luscid University Portal</div>
        <nav class="menu">
            <a href="redirect.php">Dashboard</a>
            <a href="../account/logout.php">Log Out</a>
        </nav>
    </header>
    <div class="dashboard-container">
        <main class="main-content">
            <h1 class="welcome-header">Unofficial Transcript</h1>
            <p style="margin-bottom: 20px;"><strong>Student:</strong> <?= htmlspecialchars($user['First_Name'] . ' ' . $user['Last_Name']) ?></p>

            <?php if (empty($transcript)): ?>
                <p>No grade records available.</p>
            <?php else: ?>
                <?php foreach ($transcript as $semesterName => $courses): ?>
                    <h2 class="section-title"><?= htmlspecialchars($semesterName) ?></h2>
                    <table>
                        <thead>
                            <tr>
                                <th>CRN</th>
                                <th>Section No</th>
                                <th>Course Name</th>
                                <th>Credits</th>
                                <th>Grade</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($courses as $course): ?>
                                <tr>
                                    <td><?= htmlspecialchars($course['CRN']) ?></td>
                                    <td><?= htmlspecialchars($course['Section_No']) ?></td>
                                    <td><?= htmlspecialchars($course['Course_Name']) ?></td>
                                    <td><?= htmlspecialchars($course['Course_Credits']) ?></td>
                                    <td><strong><?= htmlspecialchars($course['Grade'] ?? 'N/A') ?></strong></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endforeach; ?>
            <?php endif; ?>
        </main>
    </div>
</body>
</html>