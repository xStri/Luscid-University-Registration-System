<?php
session_start();
require_once __DIR__ . '/../db.php';

function facultyEscape($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

if (($_SESSION['logged_in'] ?? false) !== true || !isset($_SESSION['user_id'])) {
    header('Location: ../account/login.php');
    exit;
}

$facultyId = filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($facultyId === false) {
    http_response_code(403);
    exit('Access denied.');
}

$facultyStmt = $pdo->prepare(
    'SELECT f.Faculty_ID,u.First_Name,u.Last_Name
     FROM Faculty f JOIN User u ON u.User_ID=f.Faculty_ID
     WHERE f.Faculty_ID=:faculty_id'
);
$facultyStmt->execute([':faculty_id' => $facultyId]);
$faculty = $facultyStmt->fetch();
if (!$faculty) {
    http_response_code(403);
    exit('Access denied.');
}

$sectionsStmt = $pdo->prepare(
    'SELECT cs.CRN,cs.Section_No,cs.Avail_Seats,c.Course_Name,c.Course_Credits,
            d.Dept_Name,s.Semester_Name,s.Year,s.Start_Date,s.End_Date,
            r.Room_No,r.Room_Type,b.Bldg_Name,
            (SELECT GROUP_CONCAT(day.Week_Day ORDER BY day.Day_ID SEPARATOR ", ")
             FROM Time_Slot_Day tsd JOIN Day day ON day.Day_ID=tsd.Day_ID
             WHERE tsd.Time_Slot_ID=cs.Time_Slot_ID) AS Meeting_Days,
            (SELECT GROUP_CONCAT(CONCAT(DATE_FORMAT(period.Start_Time,"%h:%i %p")," - ",DATE_FORMAT(period.End_Time,"%h:%i %p"))
                    ORDER BY period.Start_Time SEPARATOR ", ")
             FROM Time_Slot_Period tsp JOIN Period period ON period.Period_ID=tsp.Period_ID
             WHERE tsp.Time_Slot_ID=cs.Time_Slot_ID) AS Meeting_Periods
     FROM Course_Section cs
     JOIN Course c ON c.Course_ID=cs.Course_ID
     JOIN Department d ON d.Dept_ID=c.Dept_ID
     JOIN Semester s ON s.Semester_ID=cs.Semester_ID
     JOIN Room r ON r.Room_ID=cs.Lecture_ID
     JOIN Building b ON b.Bldg_ID=r.Bldg_ID
     WHERE cs.Instructor_ID=:faculty_id
     ORDER BY s.Start_Date DESC,c.Course_Name,cs.Section_No'
);
$sectionsStmt->execute([':faculty_id' => $facultyId]);
$sections = $sectionsStmt->fetchAll();

$adviseesStmt = $pdo->prepare(
    'SELECT s.Student_ID,s.Student_Type,s.Student_Status,u.First_Name,u.Last_Name,l.Email
     FROM Advisor a
     JOIN Student s ON s.Student_ID=a.Student_ID
     JOIN User u ON u.User_ID=s.Student_ID
     LEFT JOIN Login l ON l.User_ID=s.Student_ID
     WHERE a.Faculty_ID=:faculty_id
     ORDER BY u.Last_Name,u.First_Name,s.Student_ID'
);
$adviseesStmt->execute([':faculty_id' => $facultyId]);
$advisees = $adviseesStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Faculty Dashboard</title>
    <link rel="stylesheet" href="dashboard.css">
    <link rel="stylesheet" href="faculty.css">
    <link rel="stylesheet" href="../styles.css">
</head>
<body>
<header class="banner">
    <div class="logo">Luscid University Portal</div>
    <nav class="menu"><a href="../account/logout.php">Log Out</a></nav>
</header>
<div class="dashboard-container">
    <aside class="sidebar">
        <h2>Faculty Menu</h2>
        <nav>
            <ul>
                <li><a href="account_settings.php">Account Settings</a></li>
                <li><a href="../catalog/course_search.php">View Course Sections</a></li>
                <li><a href="#advising">Advisees</a></li>
            </ul>
        </nav>
    </aside>
    <main class="main-content">
        <h1 class="welcome-header">Welcome, <?= facultyEscape($faculty['First_Name'] . ' ' . $faculty['Last_Name']) ?></h1>

        <section class="student-dashboard-panel">
            <h2 class="section-title">Assigned Course Sections</h2>
            <?php if (!$sections): ?>
                <p class="student-empty">No course sections are assigned to you.</p>
            <?php else: ?>
                <div class="student-table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>CRN</th><th>Course</th><th>Section</th><th>Department</th>
                                <th>Semester</th><th>Meeting Times</th><th>Location</th><th>Seats</th><th>Roster</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sections as $section): ?>
                                <?php
                                $days = [];
                                foreach (explode(', ', (string)$section['Meeting_Days']) as $day) {
                                    if ($day !== '') {
                                        $days[] = substr($day, 0, 3);
                                    }
                                }
                                $meetingTimes = $days && $section['Meeting_Periods']
                                    ? implode('/', $days) . ' ' . $section['Meeting_Periods']
                                    : 'TBA';
                                ?>
                                <tr>
                                    <td><?= facultyEscape(str_pad((string)$section['CRN'], 5, '0', STR_PAD_LEFT)) ?></td>
                                    <td><?= facultyEscape($section['Course_Name']) ?></td>
                                    <td><?= facultyEscape($section['Section_No']) ?></td>
                                    <td><?= facultyEscape($section['Dept_Name']) ?></td>
                                    <td><?= facultyEscape($section['Semester_Name'] . ' ' . $section['Year']) ?></td>
                                    <td><?= facultyEscape($meetingTimes) ?></td>
                                    <td><?= facultyEscape($section['Bldg_Name'] . ' ' . $section['Room_No']) ?></td>
                                    <td><?= facultyEscape($section['Avail_Seats']) ?></td>
                                    <td><a class="button-link" href="roster.php?crn=<?= facultyEscape($section['CRN']) ?>">View Roster</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section id="advising" class="student-dashboard-panel">
            <h2 class="section-title">Advising</h2>
            <?php if (!$advisees): ?>
                <p class="student-empty">No students are currently assigned to you.</p>
            <?php else: ?>
                <div class="student-table-wrap">
                    <table>
                        <thead>
                            <tr><th>Student ID</th><th>First Name</th><th>Last Name</th><th>Email</th><th>Enrollment</th><th></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($advisees as $advisee): ?>
                                <tr>
                                    <td><?= facultyEscape($advisee['Student_ID']) ?></td>
                                    <td><?= facultyEscape($advisee['First_Name']) ?></td>
                                    <td><?= facultyEscape($advisee['Last_Name']) ?></td>
                                    <td>
                                        <?php if ($advisee['Email']): ?>
                                            <a href="mailto:<?= facultyEscape($advisee['Email']) ?>"><?= facultyEscape($advisee['Email']) ?></a>
                                        <?php else: ?>
                                            Not available
                                        <?php endif; ?>
                                    </td>
                                    <td><?= facultyEscape($advisee['Student_Type'] . ' - ' . $advisee['Student_Status']) ?></td>
                                    <td><a class="button-link" href="unofficial_transcript.php?view_transcript=<?= facultyEscape($advisee['Student_ID']) ?>" target="_blank" rel="noopener">View Transcript</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>
</div>
</body>
</html>
