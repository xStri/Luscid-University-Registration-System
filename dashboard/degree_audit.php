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

$studentId = filter_input(INPUT_GET, 'view_audit', FILTER_VALIDATE_INT);
if ($studentId === false || $studentId === null || $studentId <= 0) {
    http_response_code(400);
    echo 'A valid student ID is required.';
    exit;
}

if (!$viewerRole['Is_Faculty'] && !$viewerRole['Is_Admin'] && (int)$viewerId !== (int)$studentId) {
    http_response_code(403);
    echo 'You are not allowed to view another student\'s degree audit.';
    exit;
}

$studentStmt = $pdo->prepare(
    'SELECT u.First_Name,u.Last_Name
     FROM Student s JOIN User u ON u.User_ID=s.Student_ID
     WHERE s.Student_ID=:student_id'
);
$studentStmt->execute([':student_id' => $studentId]);
$student = $studentStmt->fetch();
if (!$student) {
    http_response_code(404);
    echo 'Student not found.';
    exit;
}

$auditStmt = $pdo->prepare(
    "SELECT sm.Major_ID,sm.Program_Type,m.Major_Name,m.Num_Credits_Required,d.Dept_Name,
        c.Course_ID,c.Course_Name,c.Course_Credits,
        CASE WHEN c.Course_ID IS NOT NULL AND EXISTS (
            SELECT 1
            FROM Major_Requirement completed_requirement
            JOIN Course_Section completed_section
                ON completed_section.Course_ID=completed_requirement.Course_ID
            JOIN Semester completed_semester
                ON completed_semester.Semester_ID=completed_section.Semester_ID
                AND completed_semester.End_Date<CURRENT_DATE()
            JOIN Enrollment completed_enrollment
                ON completed_enrollment.CRN=completed_section.CRN
            WHERE completed_requirement.Major_ID=sm.Major_ID
                AND completed_requirement.Course_ID=c.Course_ID
                AND completed_enrollment.Student_ID=sm.Student_ID
                AND completed_enrollment.Grade IS NOT NULL
                AND TRIM(completed_enrollment.Grade)<>''
                AND UPPER(TRIM(completed_enrollment.Grade)) NOT IN ('F','FAIL')
        ) THEN 1 ELSE 0 END AS Is_Complete
     FROM Student_Major sm
     JOIN Major m ON m.Major_ID=sm.Major_ID
     JOIN Department d ON d.Dept_ID=m.Dept_ID
     LEFT JOIN Major_Requirement requirement ON requirement.Major_ID=sm.Major_ID
     LEFT JOIN Course c ON c.Course_ID=requirement.Course_ID
     WHERE sm.Student_ID=:student_id
     ORDER BY CASE sm.Program_Type WHEN 'Major' THEN 0 ELSE 1 END,m.Major_Name,c.Course_Name"
);
$auditStmt->execute([':student_id' => $studentId]);
$rows = $auditStmt->fetchAll();

$programs = [];
foreach ($rows as $row) {
    $majorId = (int)$row['Major_ID'];
    if (!isset($programs[$majorId])) {
        $programs[$majorId] = [
            'type' => $row['Program_Type'],
            'name' => $row['Major_Name'],
            'department' => $row['Dept_Name'],
            'credits_required' => $row['Num_Credits_Required'],
            'requirements' => [],
        ];
    }
    if ($row['Course_ID'] !== null) {
        $programs[$majorId]['requirements'][] = [
            'name' => $row['Course_Name'],
            'credits' => $row['Course_Credits'],
            'complete' => (bool)$row['Is_Complete'],
        ];
    }
}

function degreeAuditEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Degree Audit | Luscid University</title>
    <link rel="stylesheet" href="styles.css">
    <link rel="stylesheet" href="../styles.css">
    <style>
        .audit-content { max-width: 1100px; margin: 2rem auto; padding: 0 1rem; }
        .audit-program { margin: 1.5rem 0; padding: 1.25rem; background: #fff; border: 1px solid #cbd5e1; border-radius: 8px; }
        .audit-program h2 { margin-bottom: 0.35rem; color: #1e3a8a; }
        .audit-note, .audit-empty { margin: 1rem 0; color: #475569; }
        .audit-list { list-style: none; padding: 0; }
        .audit-list li { padding: 0.65rem 0; border-top: 1px solid #e2e8f0; }
        .audit-complete { color: #166534; font-weight: 600; }
        .audit-incomplete { color: #991b1b; font-weight: 600; }
    </style>
</head>
<body>
    <header class="banner">
        <div class="logo">Luscid University Portal</div>
        <nav class="menu">
            <a href="redirect.php">Dashboard</a>
            <a href="../account/logout.php">Log Out</a>
        </nav>
    </header>
    <main class="audit-content">
        <h1>Degree Audit</h1>
        <p><strong>Student:</strong> <?= degreeAuditEscape($student['First_Name'] . ' ' . $student['Last_Name']) ?></p>
        <p class="audit-note">This checklist shows required courses for your assigned majors and minors. A requirement is marked complete when a non-failing grade is recorded for that course. Major requirements are informational and do not block course registration.</p>
        <?php if (!$programs): ?>
            <p class="audit-empty">No major or minor programs are currently assigned to your student record.</p>
        <?php else: ?>
            <?php foreach ($programs as $program): ?>
                <?php
                    $completedCount = count(array_filter($program['requirements'], function ($requirement) {
                        return $requirement['complete'];
                    }));
                ?>
                <section class="audit-program">
                    <h2><?= degreeAuditEscape($program['type'] . ': ' . $program['name']) ?></h2>
                    <p><?= degreeAuditEscape($program['department']) ?>
                        <?php if ($program['credits_required'] !== null): ?>
                            - <?= degreeAuditEscape($program['credits_required']) ?> program credits required
                        <?php endif; ?>
                    </p>
                    <?php if (!$program['requirements']): ?>
                        <p class="audit-empty">No required courses have been configured for this program.</p>
                    <?php else: ?>
                        <p class="audit-note"><?= $completedCount ?> of <?= count($program['requirements']) ?> checklist courses completed</p>
                        <ul class="audit-list">
                            <?php foreach ($program['requirements'] as $requirement): ?>
                                <li>
                                    <span class="<?= $requirement['complete'] ? 'audit-complete' : 'audit-incomplete' ?>">
                                        <?= $requirement['complete'] ? 'Complete' : 'Not complete' ?>
                                    </span>
                                    - <?= degreeAuditEscape($requirement['name']) ?>
                                    <?php if ($requirement['credits'] !== null): ?>
                                        (<?= degreeAuditEscape($requirement['credits']) ?> credits)
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        <?php endif; ?>
    </main>
</body>
</html>
