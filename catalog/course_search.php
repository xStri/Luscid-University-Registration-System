<?php
session_start();
require_once __DIR__ . '/../db.php';

function courseSearchEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function courseSearchInt($value)
{
    if (is_array($value)) {
        return '';
    }

    $result = filter_var($value, FILTER_VALIDATE_INT);
    return $result === false || $result === null ? '' : $result;
}

function courseSearchCrn($value)
{
    if (is_array($value) || (!is_string($value) && !is_int($value))) {
        return '';
    }

    $value = (string)$value;
    if ($value === '' || !preg_match('/^\d+$/D', $value)) {
        return '';
    }

    $normalized = ltrim($value, '0');
    $result = filter_var(
        $normalized === '' ? '0' : $normalized,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 0, 'max_range' => 2147483647]]
    );
    return $result === false ? '' : $result;
}

function courseSearchGradeMeetsMinimum($grade, $minimum): bool
{
    $grade = strtoupper(trim((string)$grade));
    $minimum = strtoupper(trim((string)$minimum));

    if ($grade === '' || $minimum === '' || in_array($grade, ['F', 'FAIL'], true)) {
        return false;
    }

    if (is_numeric($grade) && is_numeric($minimum)) {
        return (float)$grade >= (float)$minimum;
    }

    $gradePoints = [
        'A+' => 13, 'A' => 12, 'A-' => 11,
        'B+' => 10, 'B' => 9, 'B-' => 8,
        'C+' => 7, 'C' => 6, 'C-' => 5,
        'D+' => 4, 'D' => 3, 'D-' => 2, 'F' => 1,
    ];

    return isset($gradePoints[$grade], $gradePoints[$minimum])
        && $gradePoints[$grade] >= $gradePoints[$minimum];
}

$studentId = null;
$isAdmin = false;
if (isset($_SESSION['logged_in'], $_SESSION['user_id']) && $_SESSION['logged_in'] === true) {
    $viewerId = filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($viewerId !== false) {
        $studentCheck = $pdo->prepare('SELECT Student_ID FROM Student WHERE Student_ID=:id');
        $studentCheck->execute([':id' => $viewerId]);
        $studentId = $studentCheck->fetchColumn();
        $studentId = $studentId === false ? null : (int)$studentId;

        $adminCheck = $pdo->prepare('SELECT Admin_ID FROM Admin WHERE Admin_ID=:id');
        $adminCheck->execute([':id' => $viewerId]);
        $isAdmin = (bool)$adminCheck->fetchColumn();
    }
}

if (empty($_SESSION['course_search_csrf'])) {
    $_SESSION['course_search_csrf'] = bin2hex(random_bytes(32));
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $returnParams = [];
    foreach (['semester_id', 'dept_id', 'crn', 'course_name', 'course_type', 'open_only', 'selected_crn'] as $key) {
        if (array_key_exists($key, $_POST) && !is_array($_POST[$key])) {
            $returnParams[$key] = $_POST[$key];
        }
    }

    $flash = '';
    $action = $_POST['action'] ?? '';
    $requestedCrn = courseSearchInt($_POST['section_crn'] ?? null);
    $validToken = isset($_POST['csrf_token'])
        && is_string($_POST['csrf_token'])
        && hash_equals($_SESSION['course_search_csrf'], $_POST['csrf_token']);

    if (!$validToken) {
        $flash = 'Your request could not be verified. Please try again.';
    } elseif ($studentId === null) {
        $flash = 'Only logged-in students can register, join a waitlist, or drop a course.';
    } elseif (!in_array($action, ['register', 'waitlist', 'drop'], true) || $requestedCrn === '') {
        $flash = 'The requested course section is invalid.';
    } else {
        $pdo->beginTransaction();

        $studentLock = $pdo->prepare('SELECT Student_ID FROM Student WHERE Student_ID=:student_id FOR UPDATE');
        $studentLock->execute([':student_id' => $studentId]);
        $sectionStmt = $pdo->prepare(
            'SELECT cs.CRN,cs.Course_ID,cs.Semester_ID,cs.Time_Slot_ID,cs.Avail_Seats,c.Course_Name,
                    s.End_Date<CURRENT_DATE() AS Is_Past_Section
             FROM Course_Section cs
             JOIN Course c ON c.Course_ID=cs.Course_ID
             JOIN Semester s ON s.Semester_ID=cs.Semester_ID
             WHERE cs.CRN=:crn FOR UPDATE'
        );
        $sectionStmt->execute([':crn' => $requestedCrn]);
        $section = $sectionStmt->fetch();

        if (!$studentLock->fetchColumn() || !$section) {
            $pdo->rollBack();
            $flash = 'The student or course section could not be found.';
        } else {
            if ($action === 'drop') {
                $enrollmentStmt = $pdo->prepare(
                    'SELECT Grade FROM Enrollment WHERE Student_ID=:student_id AND CRN=:crn FOR UPDATE'
                );
                $enrollmentStmt->execute([':student_id' => $studentId, ':crn' => $requestedCrn]);
                $enrollment = $enrollmentStmt->fetch();

                if (!$enrollment) {
                    $pdo->rollBack();
                    $flash = 'You are not registered for this course section.';
                } elseif ($section['Is_Past_Section'] || ($enrollment['Grade'] !== null && trim($enrollment['Grade']) !== '')) {
                    $pdo->rollBack();
                    $flash = 'Completed or graded course registrations cannot be dropped.';
                } else {
                    $historyStmt = $pdo->prepare(
                        'INSERT IGNORE INTO Student_History (Student_ID,CRN) VALUES (:student_id,:crn)'
                    );
                    $historyStmt->execute([':student_id' => $studentId, ':crn' => $requestedCrn]);
                    $deleteEnrollment = $pdo->prepare(
                        'DELETE FROM Enrollment WHERE Student_ID=:student_id AND CRN=:crn'
                    );
                    $deleteEnrollment->execute([':student_id' => $studentId, ':crn' => $requestedCrn]);
                    if ($deleteEnrollment->rowCount() !== 1) {
                        $pdo->rollBack();
                        $flash = 'The course registration could not be dropped.';
                    } else {
                        $restoreSeat = $pdo->prepare(
                            'UPDATE Course_Section SET Avail_Seats=Avail_Seats+1 WHERE CRN=:crn'
                        );
                        $restoreSeat->execute([':crn' => $requestedCrn]);
                        $pdo->commit();
                        $flash = 'You have dropped ' . $section['Course_Name'] . '.';
                    }
                }
            } else {
            $reasons = [];
            $duplicateStmt = $pdo->prepare(
                'SELECT c.Course_Name, e.CRN
                 FROM Enrollment e
                 JOIN Course_Section cs ON cs.CRN=e.CRN
                 JOIN Course c ON c.Course_ID=cs.Course_ID
                 WHERE e.Student_ID=:student_id AND cs.Semester_ID=:semester_id AND cs.Course_ID=:course_id
                 LIMIT 1'
            );
            $duplicateStmt->execute([
                ':student_id' => $studentId,
                ':semester_id' => $section['Semester_ID'],
                ':course_id' => $section['Course_ID'],
            ]);
            $registeredCourse = $duplicateStmt->fetch();
            if ($registeredCourse) {
                $reasons[] = 'You are already registered for ' . $registeredCourse['Course_Name'] . ' this semester.';
            }

            $waitlistStmt = $pdo->prepare(
                'SELECT c.Course_Name
                 FROM Waitlist w
                 JOIN Course_Section cs ON cs.CRN=w.CRN
                 JOIN Course c ON c.Course_ID=cs.Course_ID
                 WHERE w.Student_ID=:student_id AND cs.Semester_ID=:semester_id AND cs.Course_ID=:course_id
                 LIMIT 1'
            );
            $waitlistStmt->execute([
                ':student_id' => $studentId,
                ':semester_id' => $section['Semester_ID'],
                ':course_id' => $section['Course_ID'],
            ]);
            $waitlistedCourse = $waitlistStmt->fetchColumn();
            if ($waitlistedCourse !== false) {
                $reasons[] = 'You are already registered or waitlisted for ' . $waitlistedCourse . ' this semester.';
            }

            $prerequisiteStmt = $pdo->prepare(
                'SELECT p.Prereq_ID,required.Course_Name,p.Minimum_Grade,e.Grade
                 FROM Prerequisite p
                 JOIN Course required ON required.Course_ID=p.Prereq_ID
                 LEFT JOIN Course_Section prior_section ON prior_section.Course_ID=p.Prereq_ID
                 LEFT JOIN Semester prior_semester
                    ON prior_semester.Semester_ID=prior_section.Semester_ID
                    AND prior_semester.End_Date<CURRENT_DATE()
                 LEFT JOIN Enrollment e
                    ON e.CRN=prior_section.CRN
                    AND e.Student_ID=:student_id
                    AND e.Grade IS NOT NULL
                    AND prior_semester.Semester_ID IS NOT NULL
                 WHERE p.Course_ID=:course_id
                 ORDER BY required.Course_Name'
            );
            $prerequisiteStmt->execute([
                ':student_id' => $studentId,
                ':course_id' => $section['Course_ID'],
            ]);
            $prerequisites = [];
            foreach ($prerequisiteStmt->fetchAll() as $prerequisite) {
                $id = (int)$prerequisite['Prereq_ID'];
                if (!isset($prerequisites[$id])) {
                    $prerequisites[$id] = [
                        'name' => $prerequisite['Course_Name'],
                        'minimum' => $prerequisite['Minimum_Grade'],
                        'met' => false,
                    ];
                }
                if (courseSearchGradeMeetsMinimum($prerequisite['Grade'], $prerequisite['Minimum_Grade'])) {
                    $prerequisites[$id]['met'] = true;
                }
            }
            $unmetPrerequisites = [];
            foreach ($prerequisites as $prerequisite) {
                if (!$prerequisite['met']) {
                    $unmetPrerequisites[] = $prerequisite['name'] . ' (minimum grade ' . $prerequisite['minimum'] . ')';
                }
            }
            if ($unmetPrerequisites) {
                $reasons[] = 'Unmet prerequisites: ' . implode(', ', $unmetPrerequisites) . '.';
            }

            $conflictStmt = $pdo->prepare(
                'SELECT DISTINCT c.Course_Name
                 FROM Enrollment e
                 JOIN Course_Section existing_section ON existing_section.CRN=e.CRN
                 JOIN Course c ON c.Course_ID=existing_section.Course_ID
                 JOIN Time_Slot_Day existing_day ON existing_day.Time_Slot_ID=existing_section.Time_Slot_ID
                 JOIN Time_Slot_Period existing_slot_period ON existing_slot_period.Time_Slot_ID=existing_section.Time_Slot_ID
                 JOIN Period existing_period ON existing_period.Period_ID=existing_slot_period.Period_ID
                 JOIN Time_Slot_Day target_day
                    ON target_day.Time_Slot_ID=:target_day_slot AND target_day.Day_ID=existing_day.Day_ID
                 JOIN Time_Slot_Period target_slot_period ON target_slot_period.Time_Slot_ID=:target_period_slot
                 JOIN Period target_period ON target_period.Period_ID=target_slot_period.Period_ID
                 WHERE e.Student_ID=:student_id
                    AND existing_section.Semester_ID=:semester_id
                    AND existing_section.Course_ID<>:course_id
                    AND target_period.Start_Time<existing_period.End_Time
                    AND target_period.End_Time>existing_period.Start_Time'
            );
            $conflictStmt->execute([
                ':target_day_slot' => $section['Time_Slot_ID'],
                ':target_period_slot' => $section['Time_Slot_ID'],
                ':student_id' => $studentId,
                ':semester_id' => $section['Semester_ID'],
                ':course_id' => $section['Course_ID'],
            ]);
            $conflicts = $conflictStmt->fetchAll(PDO::FETCH_COLUMN);
            if ($conflicts) {
                $reasons[] = 'Schedule conflict with: ' . implode(', ', $conflicts) . '.';
            }

            $availableSeats = (int)$section['Avail_Seats'];
            if ($action === 'register' && $availableSeats < 1) {
                $reasons[] = 'This section is full. Choose Join Waitlist instead.';
            } elseif ($action === 'waitlist' && $availableSeats > 0) {
                $reasons[] = 'This section has seats available. Choose Register instead.';
            }

            if ($reasons) {
                $pdo->rollBack();
                $flash = implode(' ', $reasons);
            } elseif ($action === 'register') {
                $clearHistory = $pdo->prepare(
                    'DELETE FROM Student_History WHERE Student_ID=:student_id AND CRN=:crn'
                );
                $clearHistory->execute([':student_id' => $studentId, ':crn' => $requestedCrn]);
                $insertEnrollment = $pdo->prepare(
                    'INSERT INTO Enrollment (Student_ID,CRN,Grade) VALUES (:student_id,:crn,NULL)'
                );
                $insertEnrollment->execute([':student_id' => $studentId, ':crn' => $requestedCrn]);
                $updateSeats = $pdo->prepare(
                    'UPDATE Course_Section SET Avail_Seats=Avail_Seats-1 WHERE CRN=:crn AND Avail_Seats>0'
                );
                $updateSeats->execute([':crn' => $requestedCrn]);
                if ($updateSeats->rowCount() !== 1) {
                    $pdo->rollBack();
                    $flash = 'The last seat was just taken. Please join the waitlist.';
                } else {
                    $pdo->commit();
                    $flash = 'You are registered for ' . $section['Course_Name'] . '.';
                }
            } else {
                $insertWaitlist = $pdo->prepare(
                    'INSERT INTO Waitlist (Student_ID,CRN) VALUES (:student_id,:crn)'
                );
                $insertWaitlist->execute([':student_id' => $studentId, ':crn' => $requestedCrn]);
                $pdo->commit();
                $flash = 'You have joined the waitlist for ' . $section['Course_Name'] . '.';
            }
            }
        }
    }

    $_SESSION['course_search_flash'] = $flash;
    $query = http_build_query($returnParams);
    header('Location: course_search.php' . ($query === '' ? '' : '?' . $query));
    exit;
}

$flash = $_SESSION['course_search_flash'] ?? '';
unset($_SESSION['course_search_flash']);

$semesters = $pdo->query(
    "SELECT Semester_ID,Semester_Name,Year FROM Semester
     ORDER BY Year DESC,FIELD(Semester_Name,'Fall','Summer','Spring','Winter')"
)->fetchAll();
$departments = $pdo->query(
    'SELECT Dept_ID,Dept_Name FROM Department ORDER BY Dept_Name'
)->fetchAll();

$semesterWasSpecified = array_key_exists('semester_id', $_GET);
$semesterId = courseSearchInt($_GET['semester_id'] ?? null);
if (!$semesterWasSpecified) {
    $currentSemester = $pdo->query(
        'SELECT Semester_ID FROM Semester WHERE CURRENT_DATE() BETWEEN Start_Date AND End_Date LIMIT 1'
    )->fetchColumn();
    $semesterId = $currentSemester === false ? '' : (int)$currentSemester;
}
$deptId = courseSearchInt($_GET['dept_id'] ?? null);
$crn = courseSearchCrn($_GET['crn'] ?? null);
$crnFieldValue = $crn === '' ? '' : str_pad((string)$crn, 5, '0', STR_PAD_LEFT);
$courseName = isset($_GET['course_name']) && !is_array($_GET['course_name']) ? trim($_GET['course_name']) : '';
$courseType = isset($_GET['course_type']) && !is_array($_GET['course_type']) ? $_GET['course_type'] : '';
$openOnly = isset($_GET['open_only']) && !is_array($_GET['open_only']);
$selectedCrn = courseSearchInt($_GET['selected_crn'] ?? null);
if (!in_array($courseType, ['Undergraduate', 'Graduate'], true)) {
    $courseType = '';
}

$sql = "
    SELECT cs.CRN,cs.Section_No,cs.Avail_Seats,cs.Semester_ID,c.Course_ID,c.Course_Name,
        c.Course_Description,c.Course_Credits,c.Course_Type,d.Dept_Name,s.Semester_Name,s.Year,
        CONCAT(u.First_Name,' ',u.Last_Name) AS Instructor_Name,l.Email AS Instructor_Email,
        b.Bldg_Name,r.Room_No,
        (SELECT GROUP_CONCAT(day.Week_Day ORDER BY day.Day_ID SEPARATOR ', ')
         FROM Time_Slot_Day tsd JOIN Day day ON day.Day_ID=tsd.Day_ID
         WHERE tsd.Time_Slot_ID=cs.Time_Slot_ID) AS Meeting_Days,
        (SELECT GROUP_CONCAT(CONCAT(DATE_FORMAT(period.Start_Time,'%h:%i %p'),' - ',DATE_FORMAT(period.End_Time,'%h:%i %p'))
                ORDER BY period.Start_Time SEPARATOR ', ')
         FROM Time_Slot_Period tsp JOIN Period period ON period.Period_ID=tsp.Period_ID
         WHERE tsp.Time_Slot_ID=cs.Time_Slot_ID) AS Meeting_Periods
    FROM Course_Section cs
    JOIN Course c ON c.Course_ID=cs.Course_ID
    JOIN Department d ON d.Dept_ID=c.Dept_ID
    JOIN Semester s ON s.Semester_ID=cs.Semester_ID
    JOIN Faculty f ON f.Faculty_ID=cs.Instructor_ID
    JOIN User u ON u.User_ID=f.Faculty_ID
    JOIN Login l ON l.User_ID=f.Faculty_ID
    JOIN Room r ON r.Room_ID=cs.Lecture_ID
    JOIN Building b ON b.Bldg_ID=r.Bldg_ID
    WHERE 1=1";
$params = [];
if ($semesterId !== '') {
    $sql .= ' AND cs.Semester_ID=:semester_id';
    $params[':semester_id'] = $semesterId;
}
if ($deptId !== '') {
    $sql .= ' AND c.Dept_ID=:dept_id';
    $params[':dept_id'] = $deptId;
}
if ($crn !== '') {
    $sql .= ' AND cs.CRN=:crn';
    $params[':crn'] = $crn;
}
if ($courseName !== '') {
    $sql .= ' AND (c.Course_Name LIKE :course_name OR c.Course_Description LIKE :course_description)';
    $params[':course_name'] = '%' . $courseName . '%';
    $params[':course_description'] = '%' . $courseName . '%';
}
if ($courseType !== '') {
    $sql .= ' AND c.Course_Type=:course_type';
    $params[':course_type'] = $courseType;
}
if ($openOnly) {
    $sql .= ' AND cs.Avail_Seats>0';
}
$sql .= " ORDER BY s.Year DESC,FIELD(s.Semester_Name,'Fall','Summer','Spring','Winter'),
    d.Dept_Name,c.Course_Name,cs.Section_No";
$statement = $pdo->prepare($sql);
$statement->execute($params);
$courses = $statement->fetchAll();

$prerequisitesByCourse = [];
$registeredSections = [];
$waitlistedSections = [];
if ($courses) {
    $courseIds = array_values(array_unique(array_column($courses, 'Course_ID')));
    $coursePlaceholders = implode(',', array_fill(0, count($courseIds), '?'));
    $prerequisiteList = $pdo->prepare(
        "SELECT p.Course_ID,required.Course_Name,p.Minimum_Grade
         FROM Prerequisite p JOIN Course required ON required.Course_ID=p.Prereq_ID
         WHERE p.Course_ID IN ($coursePlaceholders) ORDER BY required.Course_Name"
    );
    $prerequisiteList->execute($courseIds);
    foreach ($prerequisiteList->fetchAll() as $prerequisite) {
        $prerequisitesByCourse[$prerequisite['Course_ID']][] = $prerequisite;
    }

    if ($studentId !== null) {
        $crns = array_values(array_column($courses, 'CRN'));
        $crnPlaceholders = implode(',', array_fill(0, count($crns), '?'));
        $registeredStmt = $pdo->prepare(
            "SELECT e.CRN,
                    CASE WHEN s.End_Date>=CURRENT_DATE()
                              AND (e.Grade IS NULL OR TRIM(e.Grade)='')
                         THEN 1 ELSE 0 END AS Can_Drop
             FROM Enrollment e
             JOIN Course_Section cs ON cs.CRN=e.CRN
             JOIN Semester s ON s.Semester_ID=cs.Semester_ID
             WHERE e.Student_ID=? AND e.CRN IN ($crnPlaceholders)"
        );
        $registeredStmt->execute(array_merge([$studentId], $crns));
        foreach ($registeredStmt->fetchAll() as $registration) {
            $registeredSections[$registration['CRN']] = [
                'Can_Drop' => (bool)$registration['Can_Drop'],
            ];
        }

        $waitlistedStmt = $pdo->prepare(
            "SELECT CRN FROM Waitlist WHERE Student_ID=? AND CRN IN ($crnPlaceholders)"
        );
        $waitlistedStmt->execute(array_merge([$studentId], $crns));
        $waitlistedSections = array_fill_keys($waitlistedStmt->fetchAll(PDO::FETCH_COLUMN), true);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Course Section Listing | Luscid University</title>
    <link rel="stylesheet" href="catalog.css">
    <link rel="stylesheet" href="../styles.css">
</head>
<body>
    <header class="banner">
        <div class="logo">Luscid University Portal</div>
        <nav class="menu">
            <?php if (!empty($_SESSION['logged_in'])): ?>
                <a href="../dashboard/redirect.php">Dashboard</a>
                <a href="../account/logout.php">Log Out</a>
            <?php else: ?>
                <a href="../account/login.php">Log In</a>
            <?php endif; ?>
        </nav>
    </header>

    <main class="container">
        <h1>Course Sections</h1>
        <?php if ($flash !== ''): ?>
            <div class="course-flash" role="status"><?= courseSearchEscape($flash) ?></div>
        <?php endif; ?>
        <section class="search-card">
            <form method="GET" action="course_search.php" id="searchForm">
                <div class="filter-grid">
                    <div class="form-group">
                        <label for="semester_id">Semester</label>
                        <select name="semester_id" id="semester_id">
                            <option value="">All Semesters</option>
                            <?php foreach ($semesters as $semester): ?>
                                <option value="<?= courseSearchEscape($semester['Semester_ID']) ?>" <?= (string)$semesterId === (string)$semester['Semester_ID'] ? 'selected' : '' ?>>
                                    <?= courseSearchEscape($semester['Semester_Name'] . ' ' . $semester['Year']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="dept_id">Department</label>
                        <select name="dept_id" id="dept_id">
                            <option value="">All Departments</option>
                            <?php foreach ($departments as $department): ?>
                                <option value="<?= courseSearchEscape($department['Dept_ID']) ?>" <?= (string)$deptId === (string)$department['Dept_ID'] ? 'selected' : '' ?>>
                                    <?= courseSearchEscape($department['Dept_Name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="crn">CRN</label>
                        <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="10" name="crn" id="crn" placeholder="e.g. 01042" value="<?= courseSearchEscape($crnFieldValue) ?>">
                    </div>
                    <div class="form-group">
                        <label for="course_name">Course Name / Keyword</label>
                        <input type="text" name="course_name" id="course_name" placeholder="e.g. Database Systems" value="<?= courseSearchEscape($courseName) ?>">
                    </div>
                    <div class="form-group">
                        <label for="course_type">Course Level</label>
                        <select name="course_type" id="course_type">
                            <option value="">All Levels</option>
                            <option value="Undergraduate" <?= $courseType === 'Undergraduate' ? 'selected' : '' ?>>Undergraduate</option>
                            <option value="Graduate" <?= $courseType === 'Graduate' ? 'selected' : '' ?>>Graduate</option>
                        </select>
                    </div>
                </div>
                <div class="form-actions">
                    <label class="checkbox-group">
                        <input type="checkbox" name="open_only" value="1" <?= $openOnly ? 'checked' : '' ?>>
                        Show only sections with available seats
                    </label>
                    <div class="btn-group">
                        <a href="course_search.php" class="btn btn-secondary">Reset Filters</a>
                        <button type="submit" class="btn btn-primary">Search Courses</button>
                    </div>
                </div>
            </form>
        </section>

        <div class="table-wrapper">
            <?php if ($courses): ?>
                <table>
                    <thead>
                        <tr>
                            <th>CRN</th><th>Course</th><th>Sec</th><th>Department</th>
                            <th>Semester</th><th>Level</th><th>Credits</th><th>Instructor</th>
                            <th>Meeting Times</th><th>Seats</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($courses as $row): ?>
                            <?php
                                $days = [];
                                foreach (explode(', ', (string)$row['Meeting_Days']) as $day) {
                                    if ($day !== '') {
                                        $days[] = substr($day, 0, 3);
                                    }
                                }
                                $meetingTimes = $days && $row['Meeting_Periods']
                                    ? implode('/', $days) . ' ' . $row['Meeting_Periods']
                                    : 'TBA';
                            ?>
                            <tr>
                                <td><strong><?= courseSearchEscape(str_pad((string)$row['CRN'], 5, '0', STR_PAD_LEFT)) ?></strong></td>
                                <td>
                                    <button
                                        type="button"
                                        class="course-details-trigger"
                                        aria-haspopup="dialog"
                                        aria-controls="course-modal-<?= courseSearchEscape($row['CRN']) ?>"
                                        aria-label="View details for <?= courseSearchEscape($row['Course_Name']) ?>"
                                    ><?= courseSearchEscape($row['Course_Name']) ?></button>
                                </td>
                                <td><?= courseSearchEscape($row['Section_No']) ?></td>
                                <td><?= courseSearchEscape($row['Dept_Name']) ?></td>
                                <td><?= courseSearchEscape($row['Semester_Name'] . ' ' . $row['Year']) ?></td>
                                <td><?= courseSearchEscape($row['Course_Type']) ?></td>
                                <td><?= courseSearchEscape($row['Course_Credits']) ?></td>
                                <td><?= courseSearchEscape($row['Instructor_Name']) ?></td>
                                <td><?= courseSearchEscape($meetingTimes) ?></td>
                                <td>
                                    <?php if ((int)$row['Avail_Seats'] > 0): ?>
                                        <span class="badge badge-open"><?= courseSearchEscape($row['Avail_Seats']) ?> Open</span>
                                    <?php else: ?>
                                        <span class="badge badge-closed">Full (0)</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="empty-state">
                    <p><strong>No courses found matching your criteria.</strong></p>
                    <p>Try clearing some filters or selecting a different semester.</p>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($courses): ?>
            <?php foreach ($courses as $row): ?>
                <?php
                    $isRegistered = isset($registeredSections[$row['CRN']]);
                    $isWaitlisted = isset($waitlistedSections[$row['CRN']]);
                ?>
                <dialog
                    id="course-modal-<?= courseSearchEscape($row['CRN']) ?>"
                    class="course-modal"
                    aria-labelledby="course-modal-title-<?= courseSearchEscape($row['CRN']) ?>"
                    data-auto-open="<?= (string)$selectedCrn === (string)$row['CRN'] ? 'true' : 'false' ?>"
                >
                    <div class="course-modal-header">
                        <h2 id="course-modal-title-<?= courseSearchEscape($row['CRN']) ?>"><?= courseSearchEscape($row['Course_Name']) ?></h2>
                        <button class="course-modal-close" type="button" aria-label="Close course details">&times;</button>
                    </div>
                    <div class="course-modal-content">
                        <p><?= courseSearchEscape($row['Course_Description'] ?: 'No course description is available.') ?></p>
                        <p><strong>Instructor email:</strong> <?= courseSearchEscape($row['Instructor_Email']) ?></p>
                        <p><strong>Prerequisites:</strong>
                            <?php if (!empty($prerequisitesByCourse[$row['Course_ID']])): ?>
                                <?= courseSearchEscape(implode('; ', array_map(
                                    function ($prerequisite) {
                                        return $prerequisite['Course_Name'] . ' (minimum ' . $prerequisite['Minimum_Grade'] . ')';
                                    },
                                    $prerequisitesByCourse[$row['Course_ID']]
                                ))) ?>
                            <?php else: ?>
                                None
                            <?php endif; ?>
                        </p>
                        <p><strong>Location:</strong> <?= courseSearchEscape($row['Bldg_Name'] . ' ' . $row['Room_No']) ?></p>
                        <?php if ($isAdmin): ?>
                            <a class="btn btn-secondary" href="../dashboard/roster.php?crn=<?= courseSearchEscape($row['CRN']) ?>">View Roster</a>
                        <?php endif; ?>
                        <?php if ($studentId !== null): ?>
                            <?php if ($isRegistered): ?>
                                <p class="registration-status">You are registered for this section.</p>
                                <?php if ($registeredSections[$row['CRN']]['Can_Drop']): ?>
                                    <form method="POST" class="registration-form" action="course_search.php">
                                        <input type="hidden" name="csrf_token" value="<?= courseSearchEscape($_SESSION['course_search_csrf']) ?>">
                                        <input type="hidden" name="section_crn" value="<?= courseSearchEscape($row['CRN']) ?>">
                                        <input type="hidden" name="selected_crn" value="<?= courseSearchEscape($row['CRN']) ?>">
                                        <input type="hidden" name="semester_id" value="<?= courseSearchEscape($semesterId) ?>">
                                        <input type="hidden" name="dept_id" value="<?= courseSearchEscape($deptId) ?>">
                                        <input type="hidden" name="crn" value="<?= courseSearchEscape($crn) ?>">
                                        <input type="hidden" name="course_name" value="<?= courseSearchEscape($courseName) ?>">
                                        <input type="hidden" name="course_type" value="<?= courseSearchEscape($courseType) ?>">
                                        <?php if ($openOnly): ?><input type="hidden" name="open_only" value="1"><?php endif; ?>
                                        <button class="btn btn-danger" type="submit" name="action" value="drop">Drop Course</button>
                                    </form>
                                <?php endif; ?>
                            <?php elseif ($isWaitlisted): ?>
                                <p class="registration-status">You are on this section's waitlist.</p>
                            <?php else: ?>
                                <form method="POST" class="registration-form" action="course_search.php">
                                    <input type="hidden" name="csrf_token" value="<?= courseSearchEscape($_SESSION['course_search_csrf']) ?>">
                                    <input type="hidden" name="section_crn" value="<?= courseSearchEscape($row['CRN']) ?>">
                                    <input type="hidden" name="selected_crn" value="<?= courseSearchEscape($row['CRN']) ?>">
                                    <input type="hidden" name="semester_id" value="<?= courseSearchEscape($semesterId) ?>">
                                    <input type="hidden" name="dept_id" value="<?= courseSearchEscape($deptId) ?>">
                                    <input type="hidden" name="crn" value="<?= courseSearchEscape($crn) ?>">
                                    <input type="hidden" name="course_name" value="<?= courseSearchEscape($courseName) ?>">
                                    <input type="hidden" name="course_type" value="<?= courseSearchEscape($courseType) ?>">
                                    <?php if ($openOnly): ?><input type="hidden" name="open_only" value="1"><?php endif; ?>
                                    <?php if ((int)$row['Avail_Seats'] > 0): ?>
                                        <button class="btn btn-primary" type="submit" name="action" value="register">Register</button>
                                    <?php else: ?>
                                        <button class="btn btn-primary" type="submit" name="action" value="waitlist">Join Waitlist</button>
                                    <?php endif; ?>
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </dialog>
            <?php endforeach; ?>
        <?php endif; ?>
    </main>
    <script>
        document.querySelectorAll('.course-details-trigger').forEach(function (button) {
            button.addEventListener('click', function () {
                var dialog = document.getElementById(button.getAttribute('aria-controls'));
                if (dialog) {
                    dialog.showModal();
                }
            });
        });

        document.querySelectorAll('.course-modal').forEach(function (dialog) {
            dialog.querySelector('.course-modal-close').addEventListener('click', function () {
                dialog.close();
            });
            dialog.addEventListener('click', function (event) {
                if (event.target === dialog) {
                    dialog.close();
                }
            });
            if (dialog.dataset.autoOpen === 'true') {
                dialog.showModal();
            }
        });
    </script>
</body>
</html>
