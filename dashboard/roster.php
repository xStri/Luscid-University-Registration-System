<?php
session_start();
require_once __DIR__ . '/../db.php';

function rosterEscape($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function rosterPositiveInt($value): ?int
{
    if (is_array($value) || is_object($value)) {
        return null;
    }

    $result = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $result === false ? null : $result;
}

function rosterSetFlash(string $type, string $message): void
{
    $_SESSION['roster_flash'] = ['type' => $type, 'message' => $message];
}

function rosterRedirect(int $crn): void
{
    header('Location: roster.php?crn=' . $crn);
    exit;
}

function rosterValidDate($value): bool
{
    if (!is_string($value)) {
        return false;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

if (($_SESSION['logged_in'] ?? false) !== true || !isset($_SESSION['user_id'])) {
    header('Location: ../account/login.php');
    exit;
}

$viewerId = rosterPositiveInt($_SESSION['user_id']);
if (!$viewerId) {
    http_response_code(403);
    exit('Access denied.');
}

$roleStmt = $pdo->prepare(
    'SELECT
        EXISTS(SELECT 1 FROM Faculty WHERE Faculty_ID=:faculty_id) AS Is_Faculty,
        EXISTS(SELECT 1 FROM Admin WHERE Admin_ID=:admin_id) AS Is_Admin'
);
$roleStmt->execute([':faculty_id' => $viewerId, ':admin_id' => $viewerId]);
$viewerRole = $roleStmt->fetch();
$isFaculty = $viewerRole && (bool)$viewerRole['Is_Faculty'];
$isAdmin = $viewerRole && (bool)$viewerRole['Is_Admin'];
if (!$isFaculty && !$isAdmin) {
    http_response_code(403);
    exit('Access denied.');
}

$crn = rosterPositiveInt($_GET['crn'] ?? null);
if (!$crn) {
    http_response_code(400);
    exit('A valid course section CRN is required.');
}

$sectionStmt = $pdo->prepare(
    'SELECT cs.CRN,cs.Section_No,cs.Avail_Seats,cs.Instructor_ID,cs.Time_Slot_ID,
            c.Course_Name,c.Course_Description,c.Course_Credits,c.Course_Type,
            d.Dept_Name,s.Semester_Name,s.Year,s.Start_Date,s.End_Date,
            r.Room_No,r.Room_Type,b.Bldg_Name
     FROM Course_Section cs
     JOIN Course c ON c.Course_ID=cs.Course_ID
     JOIN Department d ON d.Dept_ID=c.Dept_ID
     JOIN Semester s ON s.Semester_ID=cs.Semester_ID
     JOIN Room r ON r.Room_ID=cs.Lecture_ID
     JOIN Building b ON b.Bldg_ID=r.Bldg_ID
     WHERE cs.CRN=:crn'
);
$sectionStmt->execute([':crn' => $crn]);
$section = $sectionStmt->fetch();
if (!$section) {
    http_response_code(404);
    exit('Course section not found.');
}

$isAssignedFaculty = $isFaculty && (int)$section['Instructor_ID'] === $viewerId;
if (!$isAdmin && !$isAssignedFaculty) {
    http_response_code(403);
    exit('You are not assigned to this course section.');
}
$canManage = $isAssignedFaculty;

if (empty($_SESSION['roster_csrf'])) {
    $_SESSION['roster_csrf'] = bin2hex(random_bytes(32));
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['roster_csrf'], $token)) {
        http_response_code(400);
        exit('Invalid request token. Reload the roster and try again.');
    }
    if (!$canManage) {
        http_response_code(403);
        exit('You are not allowed to manage this course section.');
    }
    if (rosterPositiveInt($_POST['crn'] ?? null) !== $crn) {
        http_response_code(400);
        exit('The course section does not match the request.');
    }

    $action = $_POST['action'] ?? '';
    if ($action === 'save_grade') {
        $studentId = rosterPositiveInt($_POST['student_id'] ?? null);
        $gradeInput = $_POST['grade'] ?? null;
        if (!$studentId || !is_string($gradeInput) || strlen(trim($gradeInput)) > 15) {
            rosterSetFlash('error', 'Enter a grade no longer than 15 characters.');
        } else {
            try {
                $pdo->beginTransaction();
                $enrollmentStmt = $pdo->prepare(
                    'SELECT Student_ID FROM Enrollment
                     WHERE CRN=:crn AND Student_ID=:student_id FOR UPDATE'
                );
                $enrollmentStmt->execute([':crn' => $crn, ':student_id' => $studentId]);
                if (!$enrollmentStmt->fetchColumn()) {
                    $pdo->rollBack();
                    rosterSetFlash('error', 'That student is no longer enrolled in this section.');
                } else {
                    $gradeStmt = $pdo->prepare(
                        'UPDATE Enrollment SET Grade=:grade
                         WHERE CRN=:crn AND Student_ID=:student_id'
                    );
                    $gradeStmt->execute([
                        ':grade' => trim($gradeInput) === '' ? null : trim($gradeInput),
                        ':crn' => $crn,
                        ':student_id' => $studentId,
                    ]);
                    $pdo->commit();
                    rosterSetFlash('success', 'Grade updated.');
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log($e->getMessage());
                rosterSetFlash('error', 'The grade could not be updated.');
            }
        }
    } elseif ($action === 'save_attendance') {
        $attendanceDate = $_POST['attendance_date'] ?? null;
        $periodId = rosterPositiveInt($_POST['period_id'] ?? null);
        $presentInput = $_POST['present_ids'] ?? [];
        $presentIds = [];
        $invalidPresentIds = !is_array($presentInput);
        if (is_array($presentInput)) {
            foreach ($presentInput as $value) {
                $presentId = rosterPositiveInt($value);
                if (!$presentId) {
                    $invalidPresentIds = true;
                    break;
                }
                $presentIds[] = $presentId;
            }
        }
        $presentIds = array_values(array_unique($presentIds));

        if (!rosterValidDate($attendanceDate) || !$periodId || $invalidPresentIds) {
            rosterSetFlash('error', 'Choose a valid attendance date, period, and roster.');
        } else {
            try {
                $pdo->beginTransaction();
                $weekday = (new DateTimeImmutable($attendanceDate))->format('l');
                $slotStmt = $pdo->prepare(
                    'SELECT COUNT(*)
                     FROM Course_Section cs
                     JOIN Semester s ON s.Semester_ID=cs.Semester_ID
                     JOIN Time_Slot_Day tsd ON tsd.Time_Slot_ID=cs.Time_Slot_ID
                     JOIN Day d ON d.Day_ID=tsd.Day_ID
                     JOIN Time_Slot_Period tsp ON tsp.Time_Slot_ID=cs.Time_Slot_ID
                     WHERE cs.CRN=:crn
                       AND s.Start_Date<=:attendance_start_date
                       AND s.End_Date>=:attendance_end_date
                       AND d.Week_Day=:weekday
                       AND tsp.Period_ID=:period_id'
                );
                $slotStmt->execute([
                    ':crn' => $crn,
                    ':attendance_start_date' => $attendanceDate,
                    ':attendance_end_date' => $attendanceDate,
                    ':weekday' => $weekday,
                    ':period_id' => $periodId,
                ]);
                if (!(int)$slotStmt->fetchColumn()) {
                    $pdo->rollBack();
                    rosterSetFlash('error', 'That date and time are not a meeting slot for this section.');
                } else {
                    $rosterIdsStmt = $pdo->prepare(
                        'SELECT Student_ID FROM Enrollment WHERE CRN=:crn ORDER BY Student_ID FOR UPDATE'
                    );
                    $rosterIdsStmt->execute([':crn' => $crn]);
                    $rosterIds = array_map('intval', $rosterIdsStmt->fetchAll(PDO::FETCH_COLUMN));
                    if (!$rosterIds) {
                        $pdo->rollBack();
                        rosterSetFlash('error', 'Attendance cannot be recorded without enrolled students.');
                    } elseif (array_diff($presentIds, $rosterIds)) {
                        $pdo->rollBack();
                        rosterSetFlash('error', 'The attendance list contains a student who is not enrolled in this section.');
                    } else {
                        $attendanceStmt = $pdo->prepare(
                            'INSERT INTO Attendance (CRN,Student_ID,`Date`,Period_ID,Present)
                             VALUES (:crn,:student_id,:attendance_date,:period_id,:present)
                             ON DUPLICATE KEY UPDATE Present=VALUES(Present)'
                        );
                        foreach ($rosterIds as $studentId) {
                            $attendanceStmt->execute([
                                ':crn' => $crn,
                                ':student_id' => $studentId,
                                ':attendance_date' => $attendanceDate,
                                ':period_id' => $periodId,
                                ':present' => in_array($studentId, $presentIds, true) ? 1 : 0,
                            ]);
                        }
                        $pdo->commit();
                        rosterSetFlash('success', 'Attendance saved.');
                    }
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log($e->getMessage());
                rosterSetFlash('error', 'Attendance could not be saved.');
            }
        }
    } else {
        rosterSetFlash('error', 'Unknown roster action.');
    }

    rosterRedirect($crn);
}

$flash = $_SESSION['roster_flash'] ?? null;
unset($_SESSION['roster_flash']);

$rosterStmt = $pdo->prepare(
    'SELECT s.Student_ID,u.First_Name,u.Last_Name,l.Email,e.Grade
     FROM Enrollment e
     JOIN Student s ON s.Student_ID=e.Student_ID
     JOIN User u ON u.User_ID=s.Student_ID
     LEFT JOIN Login l ON l.User_ID=s.Student_ID
     WHERE e.CRN=:crn
     ORDER BY u.Last_Name,u.First_Name,s.Student_ID'
);
$rosterStmt->execute([':crn' => $crn]);
$roster = $rosterStmt->fetchAll();

$meetingStmt = $pdo->prepare(
    'SELECT d.Week_Day,p.Period_ID,p.Start_Time,p.End_Time
     FROM Time_Slot_Day tsd
     JOIN Day d ON d.Day_ID=tsd.Day_ID
     JOIN Time_Slot_Period tsp ON tsp.Time_Slot_ID=tsd.Time_Slot_ID
     JOIN Period p ON p.Period_ID=tsp.Period_ID
     WHERE tsd.Time_Slot_ID=:time_slot_id
     ORDER BY d.Day_ID,p.Start_Time'
);
$meetingStmt->execute([':time_slot_id' => $section['Time_Slot_ID']]);
$meetingsByDay = [];
foreach ($meetingStmt->fetchAll() as $meeting) {
    $meetingsByDay[$meeting['Week_Day']][] = $meeting;
}

$attendanceSlots = [];
$semesterStart = new DateTimeImmutable($section['Start_Date']);
$semesterEnd = new DateTimeImmutable($section['End_Date']);
if ($semesterStart <= $semesterEnd) {
    for ($date = $semesterStart; $date <= $semesterEnd; $date = $date->modify('+1 day')) {
        $dateValue = $date->format('Y-m-d');
        foreach ($meetingsByDay[$date->format('l')] ?? [] as $meeting) {
            $attendanceSlots[] = [
                'date' => $dateValue,
                'period_id' => (int)$meeting['Period_ID'],
                'start_time' => $meeting['Start_Time'],
                'end_time' => $meeting['End_Time'],
            ];
        }
    }
}

$attendanceStmt = $pdo->prepare(
    'SELECT Student_ID,`Date`,Period_ID,Present
     FROM Attendance
     WHERE CRN=:crn'
);
$attendanceStmt->execute([':crn' => $crn]);
$attendanceBySlot = [];
foreach ($attendanceStmt->fetchAll() as $record) {
    $attendanceBySlot[$record['Date']][(int)$record['Period_ID']][(int)$record['Student_ID']] = (bool)$record['Present'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Course Roster</title>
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
        <h2><?= $isAdmin ? 'Administrator Menu' : 'Faculty Menu' ?></h2>
        <nav>
            <ul>
                <li><a href="<?= $isAdmin ? 'admin.php' : 'faculty.php' ?>">Dashboard</a></li>
                <li><a href="../catalog/course_search.php">View Course Sections</a></li>
            </ul>
        </nav>
    </aside>
    <main class="main-content">
        <h1 class="welcome-header">Course Roster</h1>
        <?php if ($flash): ?>
            <p class="roster-flash roster-flash-<?= rosterEscape($flash['type']) ?>" role="status"><?= rosterEscape($flash['message']) ?></p>
        <?php endif; ?>

        <section class="student-dashboard-panel">
            <h2 class="section-title"><?= rosterEscape($section['Course_Name']) ?> - Section <?= rosterEscape($section['Section_No']) ?></h2>
            <p><strong>CRN:</strong> <?= rosterEscape(str_pad((string)$section['CRN'], 5, '0', STR_PAD_LEFT)) ?></p>
            <p><strong>Department:</strong> <?= rosterEscape($section['Dept_Name']) ?></p>
            <p><strong>Semester:</strong> <?= rosterEscape($section['Semester_Name'] . ' ' . $section['Year']) ?> (<?= rosterEscape($section['Start_Date']) ?> to <?= rosterEscape($section['End_Date']) ?>)</p>
            <p><strong>Location:</strong> <?= rosterEscape($section['Bldg_Name'] . ' ' . $section['Room_No']) ?><?= $section['Room_Type'] ? ' (' . rosterEscape($section['Room_Type']) . ')' : '' ?></p>
            <?php if ($section['Course_Description']): ?>
                <p><?= rosterEscape($section['Course_Description']) ?></p>
            <?php endif; ?>
        </section>

        <section class="student-dashboard-panel">
            <h2 class="section-title">Roster</h2>
            <?php if (!$roster): ?>
                <p class="student-empty">No students are currently enrolled in this section.</p>
            <?php else: ?>
                <div class="student-table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Student ID</th><th>First Name</th><th>Last Name</th><th>Email</th><th>Grade</th>
                                <?php if ($canManage): ?><th>Change Grade</th><?php endif; ?>
                                <th>View Transcript</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($roster as $student): ?>
                                <?php $studentId = (int)$student['Student_ID']; ?>
                                <tr>
                                    <td><?= rosterEscape($studentId) ?></td>
                                    <td><?= rosterEscape($student['First_Name']) ?></td>
                                    <td><?= rosterEscape($student['Last_Name']) ?></td>
                                    <td><?= rosterEscape($student['Email'] ?? 'Not available') ?></td>
                                    <td><?= rosterEscape($student['Grade'] ?? 'N/A') ?></td>
                                    <?php if ($canManage): ?>
                                        <td><button type="button" class="button-link" data-open-dialog="grade-dialog-<?= rosterEscape($studentId) ?>">Change Grade</button></td>
                                    <?php endif; ?>
                                    <td><a class="button-link secondary" href="unofficial_transcript.php?view_transcript=<?= rosterEscape($studentId) ?>" target="_blank" rel="noopener">View Transcript</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($canManage): ?>
                    <?php foreach ($roster as $student): ?>
                        <?php $studentId = (int)$student['Student_ID']; ?>
                        <dialog id="grade-dialog-<?= rosterEscape($studentId) ?>" class="faculty-dialog">
                            <h2>Change Grade</h2>
                            <p><?= rosterEscape($student['First_Name'] . ' ' . $student['Last_Name']) ?></p>
                            <form method="post" action="roster.php?crn=<?= rosterEscape($crn) ?>">
                                <input type="hidden" name="csrf_token" value="<?= rosterEscape($_SESSION['roster_csrf']) ?>">
                                <input type="hidden" name="action" value="save_grade">
                                <input type="hidden" name="crn" value="<?= rosterEscape($crn) ?>">
                                <input type="hidden" name="student_id" value="<?= rosterEscape($studentId) ?>">
                                <label>Grade<input name="grade" maxlength="15" value="<?= rosterEscape($student['Grade'] ?? '') ?>"></label>
                                <div class="roster-dialog-actions">
                                    <button class="btn-submit" type="submit">Save Grade</button>
                                    <button class="button-link secondary" type="button" data-close-dialog>Cancel</button>
                                </div>
                            </form>
                        </dialog>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php endif; ?>
        </section>

        <section class="student-dashboard-panel">
            <h2 class="section-title">Attendance</h2>
            <?php if (!$attendanceSlots): ?>
                <p class="student-empty">No meeting times are defined for this section.</p>
            <?php elseif (!$roster): ?>
                <p class="student-empty">Attendance can be recorded after students enroll in this section.</p>
            <?php else: ?>
                <div class="attendance-slot-list">
                    <?php foreach ($attendanceSlots as $slot): ?>
                        <?php
                        $slotDate = $slot['date'];
                        $slotPeriodId = $slot['period_id'];
                        $slotAttendance = $attendanceBySlot[$slotDate][$slotPeriodId] ?? [];
                        $presentCount = 0;
                        foreach ($roster as $student) {
                            if (!empty($slotAttendance[(int)$student['Student_ID']])) {
                                $presentCount++;
                            }
                        }
                        $dialogId = 'attendance-dialog-' . str_replace('-', '', $slotDate) . '-' . $slotPeriodId;
                        ?>
                        <article class="attendance-slot-card">
                            <button type="button" class="attendance-slot-trigger" data-open-dialog="<?= rosterEscape($dialogId) ?>">
                                <strong><?= rosterEscape(date('l, F j, Y', strtotime($slotDate))) ?></strong>
                                <span><?= rosterEscape(date('g:i A', strtotime($slot['start_time']))) ?> - <?= rosterEscape(date('g:i A', strtotime($slot['end_time']))) ?></span>
                                <small><?= rosterEscape($presentCount) ?> of <?= rosterEscape(count($roster)) ?> present</small>
                            </button>
                        </article>
                        <dialog id="<?= rosterEscape($dialogId) ?>" class="faculty-dialog attendance-dialog">
                            <h2>Attendance</h2>
                            <p><strong><?= rosterEscape(date('l, F j, Y', strtotime($slotDate))) ?></strong>,
                                <?= rosterEscape(date('g:i A', strtotime($slot['start_time']))) ?> -
                                <?= rosterEscape(date('g:i A', strtotime($slot['end_time']))) ?></p>
                            <p>Check each student who is present. Unchecked students will be marked absent.</p>
                            <form method="post" action="roster.php?crn=<?= rosterEscape($crn) ?>">
                                <input type="hidden" name="csrf_token" value="<?= rosterEscape($_SESSION['roster_csrf']) ?>">
                                <input type="hidden" name="action" value="save_attendance">
                                <input type="hidden" name="crn" value="<?= rosterEscape($crn) ?>">
                                <input type="hidden" name="attendance_date" value="<?= rosterEscape($slotDate) ?>">
                                <input type="hidden" name="period_id" value="<?= rosterEscape($slotPeriodId) ?>">
                                <div class="attendance-roster-list">
                                    <?php foreach ($roster as $student): ?>
                                        <?php
                                        $studentId = (int)$student['Student_ID'];
                                        $checked = !empty($slotAttendance[$studentId]);
                                        $checkboxId = $dialogId . '-student-' . $studentId;
                                        ?>
                                        <label for="<?= rosterEscape($checkboxId) ?>">
                                            <input
                                                id="<?= rosterEscape($checkboxId) ?>"
                                                type="checkbox"
                                                name="present_ids[]"
                                                value="<?= rosterEscape($studentId) ?>"
                                                <?= $checked ? 'checked' : '' ?>
                                            >
                                            <?= rosterEscape($student['Last_Name'] . ', ' . $student['First_Name']) ?> (ID <?= rosterEscape($studentId) ?>)
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <div class="roster-dialog-actions">
                                    <button class="btn-submit" type="submit">Save Attendance</button>
                                    <button class="button-link secondary" type="button" data-close-dialog>Cancel</button>
                                </div>
                            </form>
                        </dialog>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>
</div>
<script>
document.querySelectorAll('[data-open-dialog]').forEach(function (button) {
    button.addEventListener('click', function () {
        var dialog = document.getElementById(button.dataset.openDialog);
        if (dialog) {
            dialog.showModal();
        }
    });
});
document.querySelectorAll('[data-close-dialog]').forEach(function (button) {
    button.addEventListener('click', function () {
        var dialog = button.closest('dialog');
        if (dialog) {
            dialog.close();
        }
    });
});
document.querySelectorAll('dialog').forEach(function (dialog) {
    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) {
            dialog.close();
        }
    });
});
</script>
</body>
</html>