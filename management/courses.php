<?php
require_once __DIR__ . '/common.php';
requireAdmin($pdo);

function courseValues(array $input): array
{
    $name = trim($input['course_name'] ?? '');
    $description = trim($input['course_description'] ?? '');
    $departmentId = positiveInt($input['dept_id'] ?? null);
    $credits = filter_var($input['credits'] ?? null, FILTER_VALIDATE_INT);
    $type = $input['course_type'] ?? '';
    if (!$departmentId || $name === '' || strlen($name) > 60 || strlen($description) > 255 ||
        $credits === false || $credits < 0 || $credits > 127 ||
        !in_array($type, ['Undergraduate', 'Graduate'], true)) {
        throw new RuntimeException('Enter a course name, valid department, 0-127 credits, course type, and description no longer than 255 characters.');
    }
    return [$departmentId, $name, $description ?: null, $credits, $type];
}

function createsPrerequisiteCycle(PDO $pdo, int $courseId, int $prerequisiteId): bool
{
    $edges = $pdo->query('SELECT Course_ID,Prereq_ID FROM Prerequisite')->fetchAll();
    $prerequisitesByCourse = [];
    foreach ($edges as $edge) {
        $prerequisitesByCourse[(int) $edge['Course_ID']][] = (int) $edge['Prereq_ID'];
    }

    $pending = [$prerequisiteId];
    $visited = [];
    while ($pending) {
        $current = array_pop($pending);
        if ($current === $courseId) {
            return true;
        }
        if (isset($visited[$current])) {
            continue;
        }
        $visited[$current] = true;
        foreach ($prerequisitesByCourse[$current] ?? [] as $next) {
            $pending[] = $next;
        }
    }
    return false;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyAdminCsrf();
    $action = $_POST['action'] ?? '';
    $returnCourse = positiveInt($_POST['return_course_id'] ?? null);
    try {
        if ($action === 'add_semester') {
            $name = $_POST['semester_name'] ?? '';
            $year = filter_var($_POST['year'] ?? null, FILTER_VALIDATE_INT);
            $start = $_POST['start_date'] ?? '';
            $end = $_POST['end_date'] ?? '';
            if (!in_array($name, ['Spring', 'Summer', 'Fall', 'Winter'], true) ||
                $year === false || $year < 1 || $year > 32767 ||
                !validDate($start) || !validDate($end) || $end < $start) {
                throw new RuntimeException('Enter a valid semester, year, and date range (end date must be on or after start date).');
            }
            $stmt = $pdo->prepare('INSERT INTO Semester (Semester_Name,Year,Start_Date,End_Date) VALUES (:name,:year,:start,:end)');
            $stmt->execute([':name' => $name, ':year' => $year, ':start' => $start, ':end' => $end]);
            setAdminFlash('success', 'Semester added.');
        } elseif ($action === 'add_department') {
            $name = trim($_POST['department_name'] ?? '');
            $chairId = positiveInt($_POST['chair_id'] ?? null);
            $officeId = positiveInt($_POST['office_id'] ?? null);
            $email = strtolower(trim($_POST['email'] ?? ''));
            $phone = trim($_POST['phone_no'] ?? '');
            $manager = trim($_POST['dept_manager'] ?? '');
            $invalidEmail = false;
            if ($email !== '') {
                $invalidEmail = !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 127;
            }
            if ($name === '' || strlen($name) > 100 || !$chairId || !$officeId ||
                $invalidEmail || strlen($phone) > 20 || strlen($manager) > 100) {
                throw new RuntimeException('Enter a department name, chair, and office. Optional email, phone, and manager details must fit their field limits.');
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM Faculty WHERE Faculty_ID=:id');
            $stmt->execute([':id' => $chairId]);
            if (!(int) $stmt->fetchColumn()) {
                throw new RuntimeException('Choose an existing faculty member as department chair.');
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM Office WHERE Office_ID=:id');
            $stmt->execute([':id' => $officeId]);
            if (!(int) $stmt->fetchColumn()) {
                throw new RuntimeException('Choose an existing office for the department.');
            }
            $stmt = $pdo->prepare(
                'INSERT INTO Department (Dept_Name,Chair_ID,Email,Phone_No,Office_ID,Dept_Manager)
                 VALUES (:name,:chair,:email,:phone,:office,:manager)'
            );
            $stmt->execute([
                ':name' => $name,
                ':chair' => $chairId,
                ':email' => $email !== '' ? $email : null,
                ':phone' => $phone !== '' ? $phone : null,
                ':office' => $officeId,
                ':manager' => $manager !== '' ? $manager : null,
            ]);
            setAdminFlash('success', 'Department added.');
        } elseif ($action === 'add_major') {
            $nameInput = $_POST['major_name'] ?? '';
            $departmentInput = $_POST['major_dept_id'] ?? null;
            $creditsInput = $_POST['credits_required'] ?? '';
            if (!is_string($nameInput) || (!is_string($departmentInput) && !is_int($departmentInput)) ||
                (!is_string($creditsInput) && !is_int($creditsInput))) {
                throw new RuntimeException('Enter a valid major name, department, and credit requirement.');
            }
            $name = trim($nameInput);
            $departmentId = positiveInt($departmentInput);
            $credits = null;
            if ($creditsInput !== '') {
                $credits = filter_var($creditsInput, FILTER_VALIDATE_INT);
            }
            if ($name === '' || strlen($name) > 100 || !$departmentId ||
                ($creditsInput !== '' && ($credits === false || $credits < 1 || $credits > 32767))) {
                throw new RuntimeException('Enter a major name (100 characters or fewer), choose a department, and provide optional credits from 1 to 32767.');
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM Department WHERE Dept_ID=:id');
            $stmt->execute([':id' => $departmentId]);
            if (!(int)$stmt->fetchColumn()) {
                throw new RuntimeException('Choose an existing department for this major.');
            }
            $stmt = $pdo->prepare(
                'INSERT INTO Major (Dept_ID,Major_Name,Num_Credits_Required)
                 VALUES (:department_id,:name,:credits)'
            );
            $stmt->execute([
                ':department_id' => $departmentId,
                ':name' => $name,
                ':credits' => $credits,
            ]);
            setAdminFlash('success', 'Major added.');
        } elseif ($action === 'add_course' || $action === 'update_course') {
            [$departmentId, $name, $description, $credits, $type] = courseValues($_POST);
            if ($action === 'add_course') {
                $stmt = $pdo->prepare('INSERT INTO Course (Dept_ID,Course_Name,Course_Description,Course_Credits,Course_Type) VALUES (:dept,:name,:description,:credits,:type)');
                $stmt->execute([':dept' => $departmentId, ':name' => $name, ':description' => $description, ':credits' => $credits, ':type' => $type]);
                $newCourseId = (int) $pdo->lastInsertId();
                setAdminFlash('success', 'Course added. Add its sections and prerequisites from the course details.');
                redirectManagement('courses.php', ['course_id' => $newCourseId]);
            }
            $courseId = positiveInt($_POST['course_id'] ?? null);
            if (!$courseId) {
                throw new RuntimeException('Select a valid course to update.');
            }
            $stmt = $pdo->prepare('UPDATE Course SET Dept_ID=:dept,Course_Name=:name,Course_Description=:description,Course_Credits=:credits,Course_Type=:type WHERE Course_ID=:id');
            $stmt->execute([':dept' => $departmentId, ':name' => $name, ':description' => $description, ':credits' => $credits, ':type' => $type, ':id' => $courseId]);
            setAdminFlash('success', 'Course details updated.');
            $returnCourse = $courseId;
        } elseif ($action === 'delete_course') {
            $courseId = positiveInt($_POST['course_id'] ?? null);
            if (!$courseId) {
                throw new RuntimeException('Select a valid course to delete.');
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM Course_Section WHERE Course_ID=:id');
            $stmt->execute([':id' => $courseId]);
            if ((int) $stmt->fetchColumn() > 0) {
                throw new RuntimeException('Remove this course\'s sections before deleting the course.');
            }
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM Prerequisite WHERE Course_ID=:id OR Prereq_ID=:id2')->execute([':id' => $courseId, ':id2' => $courseId]);
            $pdo->prepare('DELETE FROM Major_Requirement WHERE Course_ID=:id')->execute([':id' => $courseId]);
            $stmt = $pdo->prepare('DELETE FROM Course WHERE Course_ID=:id');
            $stmt->execute([':id' => $courseId]);
            $pdo->commit();
            setAdminFlash('success', 'Course deleted.');
            redirectManagement('courses.php');
        } elseif ($action === 'add_prerequisite') {
            $courseId = positiveInt($_POST['course_id'] ?? null);
            $prerequisiteId = positiveInt($_POST['prereq_id'] ?? null);
            $grade = trim($_POST['minimum_grade'] ?? '');
            if (!$courseId || !$prerequisiteId || $courseId === $prerequisiteId || $grade === '' || strlen($grade) > 15) {
                throw new RuntimeException('Choose a different prerequisite course and enter a minimum grade (15 characters or fewer).');
            }
            if (createsPrerequisiteCycle($pdo, $courseId, $prerequisiteId)) {
                throw new RuntimeException('That prerequisite would create a circular prerequisite chain.');
            }
            $stmt = $pdo->prepare('INSERT INTO Prerequisite (Course_ID,Prereq_ID,Minimum_Grade) VALUES (:course,:prereq,:grade)');
            $stmt->execute([':course' => $courseId, ':prereq' => $prerequisiteId, ':grade' => $grade]);
            setAdminFlash('success', 'Prerequisite added.');
            $returnCourse = $courseId;
        } elseif ($action === 'remove_prerequisite') {
            $courseId = positiveInt($_POST['course_id'] ?? null);
            $prerequisiteId = positiveInt($_POST['prereq_id'] ?? null);
            if (!$courseId || !$prerequisiteId) {
                throw new RuntimeException('Select a valid prerequisite.');
            }
            $stmt = $pdo->prepare('DELETE FROM Prerequisite WHERE Course_ID=:course AND Prereq_ID=:prereq');
            $stmt->execute([':course' => $courseId, ':prereq' => $prerequisiteId]);
            setAdminFlash('success', 'Prerequisite removed.');
            $returnCourse = $courseId;
        } elseif ($action === 'add_section') {
            $courseId = positiveInt($_POST['course_id'] ?? null);
            $semesterId = positiveInt($_POST['semester_id'] ?? null);
            $instructorId = positiveInt($_POST['instructor_id'] ?? null);
            $roomId = positiveInt($_POST['room_id'] ?? null);
            $sectionNo = trim($_POST['section_no'] ?? '');
            $seats = filter_var($_POST['avail_seats'] ?? null, FILTER_VALIDATE_INT);
            $crn = trim($_POST['crn'] ?? '');
            $startTimes = $_POST['start_times'] ?? [];
            $endTimes = $_POST['end_times'] ?? [];
            $dayIds = $_POST['day_ids'] ?? [];
            if (!$courseId || !$semesterId || !$instructorId || !$roomId ||
                $sectionNo === '' || strlen($sectionNo) > 5 ||
                $seats === false || $seats < 0 || $seats > 32767 ||
                $crn !== '' && filter_var($crn, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) === false ||
                !is_array($startTimes) || !is_array($endTimes) || count($startTimes) < 1 ||
                count($startTimes) > 8 || count($startTimes) !== count($endTimes) ||
                !is_array($dayIds) || !$dayIds) {
                throw new RuntimeException('Complete the section fields, choose at least one meeting day and period, and enter valid times.');
            }
            $periodRanges = [];
            foreach ($startTimes as $index => $startTime) {
                $endTime = $endTimes[$index] ?? '';
                if (!is_string($startTime) || !is_string($endTime) ||
                    !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $startTime) ||
                    !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $endTime) || $endTime <= $startTime) {
                    throw new RuntimeException('Each meeting period needs a valid start and end time, with the end later than the start.');
                }
                $periodRanges[$startTime . '-' . $endTime] = [$startTime, $endTime];
            }
            $dayIds = array_values(array_unique(array_filter(array_map('intval', $dayIds), static function ($dayId) { return $dayId > 0; })));
            if (!$dayIds) {
                throw new RuntimeException('Choose at least one valid meeting day.');
            }
            $placeholders = [];
            $dayParams = [];
            foreach ($dayIds as $index => $dayId) {
                $placeholders[] = ':day' . $index;
                $dayParams[':day' . $index] = $dayId;
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM Day WHERE Day_ID IN (' . implode(',', $placeholders) . ')');
            $stmt->execute($dayParams);
            if ((int) $stmt->fetchColumn() !== count($dayIds)) {
                throw new RuntimeException('One or more selected meeting days are invalid.');
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM Room r JOIN Lecture l ON l.Lecture_ID=r.Room_ID WHERE r.Room_ID=:id');
            $stmt->execute([':id' => $roomId]);
            if (!(int) $stmt->fetchColumn()) {
                throw new RuntimeException('Select a lecture room.');
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM Faculty WHERE Faculty_ID=:id');
            $stmt->execute([':id' => $instructorId]);
            if (!(int) $stmt->fetchColumn()) {
                throw new RuntimeException('Select an existing faculty instructor.');
            }
            $pdo->beginTransaction();
            $pdo->exec('INSERT INTO Time_Slot () VALUES ()');
            $timeSlotId = (int) $pdo->lastInsertId();
            $stmt = $pdo->prepare('INSERT INTO Time_Slot_Period (Period_ID,Time_Slot_ID) VALUES (:period,:slot)');
            foreach ($periodRanges as [$startTime, $endTime]) {
                $findPeriod = $pdo->prepare('SELECT Period_ID FROM Period WHERE Start_Time=:start AND End_Time=:end LIMIT 1');
                $findPeriod->execute([':start' => $startTime . ':00', ':end' => $endTime . ':00']);
                $periodId = $findPeriod->fetchColumn();
                if (!$periodId) {
                    $insertPeriod = $pdo->prepare('INSERT INTO Period (Start_Time,End_Time) VALUES (:start,:end)');
                    $insertPeriod->execute([':start' => $startTime . ':00', ':end' => $endTime . ':00']);
                    $periodId = (int) $pdo->lastInsertId();
                }
                $stmt->execute([':period' => $periodId, ':slot' => $timeSlotId]);
            }
            $stmt = $pdo->prepare('INSERT INTO Time_Slot_Day (Day_ID,Time_Slot_ID) VALUES (:day,:slot)');
            foreach ($dayIds as $dayId) {
                $stmt->execute([':day' => $dayId, ':slot' => $timeSlotId]);
            }
            if ($crn !== '') {
                $stmt = $pdo->prepare('INSERT INTO Course_Section (CRN,Section_No,Avail_Seats,Course_ID,Instructor_ID,Lecture_ID,Semester_ID,Time_Slot_ID) VALUES (:crn,:section,:seats,:course,:instructor,:room,:semester,:slot)');
                $stmt->execute([':crn' => (int) $crn, ':section' => $sectionNo, ':seats' => $seats, ':course' => $courseId, ':instructor' => $instructorId, ':room' => $roomId, ':semester' => $semesterId, ':slot' => $timeSlotId]);
            } else {
                $stmt = $pdo->prepare('INSERT INTO Course_Section (Section_No,Avail_Seats,Course_ID,Instructor_ID,Lecture_ID,Semester_ID,Time_Slot_ID) VALUES (:section,:seats,:course,:instructor,:room,:semester,:slot)');
                $stmt->execute([':section' => $sectionNo, ':seats' => $seats, ':course' => $courseId, ':instructor' => $instructorId, ':room' => $roomId, ':semester' => $semesterId, ':slot' => $timeSlotId]);
            }
            $pdo->commit();
            setAdminFlash('success', 'Course section and meeting time added.');
            $returnCourse = $courseId;
        } elseif ($action === 'delete_section') {
            $crn = positiveInt($_POST['crn'] ?? null);
            $courseId = positiveInt($_POST['course_id'] ?? null);
            if (!$crn || !$courseId) {
                throw new RuntimeException('Select a valid section to remove.');
            }
            $stmt = $pdo->prepare('SELECT Time_Slot_ID FROM Course_Section WHERE CRN=:crn AND Course_ID=:course');
            $stmt->execute([':crn' => $crn, ':course' => $courseId]);
            $timeSlotId = $stmt->fetchColumn();
            if (!$timeSlotId) {
                throw new RuntimeException('That section was not found for this course.');
            }
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT Period_ID FROM Time_Slot_Period WHERE Time_Slot_ID=:slot');
            $stmt->execute([':slot' => $timeSlotId]);
            $periodIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
            foreach (['Enrollment', 'Student_History', 'Faculty_History'] as $table) {
                $stmt = $pdo->prepare("DELETE FROM `$table` WHERE CRN=:crn");
                $stmt->execute([':crn' => $crn]);
            }
            $stmt = $pdo->prepare('DELETE FROM Course_Section WHERE CRN=:crn AND Course_ID=:course');
            $stmt->execute([':crn' => $crn, ':course' => $courseId]);
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM Course_Section WHERE Time_Slot_ID=:slot');
            $stmt->execute([':slot' => $timeSlotId]);
            if (!(int) $stmt->fetchColumn()) {
                $pdo->prepare('DELETE FROM Time_Slot_Day WHERE Time_Slot_ID=:slot')->execute([':slot' => $timeSlotId]);
                $pdo->prepare('DELETE FROM Time_Slot_Period WHERE Time_Slot_ID=:slot')->execute([':slot' => $timeSlotId]);
                $pdo->prepare('DELETE FROM Time_Slot WHERE Time_Slot_ID=:slot')->execute([':slot' => $timeSlotId]);
                foreach ($periodIds as $periodId) {
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM Time_Slot_Period WHERE Period_ID=:period');
                    $stmt->execute([':period' => $periodId]);
                    if (!(int) $stmt->fetchColumn()) {
                        $pdo->prepare('DELETE FROM Period WHERE Period_ID=:period')->execute([':period' => $periodId]);
                    }
                }
            }
            $pdo->commit();
            setAdminFlash('success', 'Section and its enrollments/history were removed.');
            $returnCourse = $courseId;
        } else {
            throw new RuntimeException('Unknown course management action.');
        }
    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        setAdminFlash('error', $e->getMessage());
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($e->getMessage());
        setAdminFlash('error', 'The database rejected the change. Check for duplicate records and related data.');
    }
    redirectManagement('courses.php', $returnCourse ? ['course_id' => $returnCourse] : []);
}

$semesters = $pdo->query('SELECT Semester_ID,Semester_Name,Year,Start_Date,End_Date FROM Semester ORDER BY Start_Date DESC')->fetchAll();
$departments = $pdo->query('SELECT Dept_ID,Dept_Name FROM Department ORDER BY Dept_Name')->fetchAll();
$facultyOptions = $pdo->query(
    'SELECT f.Faculty_ID,u.First_Name,u.Last_Name
     FROM Faculty f JOIN User u ON u.User_ID=f.Faculty_ID
     ORDER BY u.Last_Name,u.First_Name'
)->fetchAll();
$officeOptions = $pdo->query(
    'SELECT o.Office_ID,r.Room_No,b.Bldg_Name
     FROM Office o JOIN Room r ON r.Room_ID=o.Office_ID
     JOIN Building b ON b.Bldg_ID=r.Bldg_ID
     ORDER BY b.Bldg_Name,r.Room_No'
)->fetchAll();
$semesterFilter = positiveInt($_GET['semester_id'] ?? null);
$search = trim($_GET['q'] ?? '');
$conditions = [];
$params = [];
if ($semesterFilter) {
    $conditions[] = 'cs.Semester_ID=:semester_id';
    $params[':semester_id'] = $semesterFilter;
}
if ($search !== '') {
    $conditions[] = '(c.Course_Name LIKE :course_name OR CAST(cs.CRN AS CHAR)=:crn)';
    $params[':course_name'] = '%' . $search . '%';
    $params[':crn'] = $search;
}
$courseSql = 'SELECT DISTINCT c.Course_ID,c.Course_Name,c.Course_Credits,c.Course_Type,d.Dept_Name,cs.CRN,s.Semester_Name,s.Year,s.Start_Date
    FROM Course c JOIN Department d ON d.Dept_ID=c.Dept_ID
    LEFT JOIN Course_Section cs ON cs.Course_ID=c.Course_ID
    LEFT JOIN Semester s ON s.Semester_ID=cs.Semester_ID';
if ($conditions) {
    $courseSql .= ' WHERE ' . implode(' AND ', $conditions);
}
$courseSql .= ' ORDER BY c.Course_Name,s.Start_Date DESC,cs.CRN';
$stmt = $pdo->prepare($courseSql);
$stmt->execute($params);
$courses = $stmt->fetchAll();
$selectedId = positiveInt($_GET['course_id'] ?? null);
$selected = null;
$sections = $prerequisites = $allCourses = $instructors = $lectureRooms = $days = [];
if ($selectedId) {
    $stmt = $pdo->prepare('SELECT c.*,d.Dept_Name FROM Course c JOIN Department d ON d.Dept_ID=c.Dept_ID WHERE c.Course_ID=:id');
    $stmt->execute([':id' => $selectedId]);
    $selected = $stmt->fetch() ?: null;
    if ($selected) {
        $stmt = $pdo->prepare(
            'SELECT cs.CRN,cs.Section_No,cs.Avail_Seats,s.Semester_Name,s.Year,r.Room_No,b.Bldg_Name,u.First_Name,u.Last_Name,
                    (SELECT GROUP_CONCAT(d.Week_Day ORDER BY d.Day_ID SEPARATOR ", ") FROM Time_Slot_Day tsd JOIN Day d ON d.Day_ID=tsd.Day_ID WHERE tsd.Time_Slot_ID=cs.Time_Slot_ID) AS Meeting_Days,
                    (SELECT GROUP_CONCAT(CONCAT(DATE_FORMAT(p.Start_Time,"%h:%i %p")," - ",DATE_FORMAT(p.End_Time,"%h:%i %p")) ORDER BY p.Start_Time SEPARATOR ", ") FROM Time_Slot_Period tsp JOIN Period p ON p.Period_ID=tsp.Period_ID WHERE tsp.Time_Slot_ID=cs.Time_Slot_ID) AS Meeting_Periods
             FROM Course_Section cs JOIN Semester s ON s.Semester_ID=cs.Semester_ID
             JOIN Room r ON r.Room_ID=cs.Lecture_ID JOIN Building b ON b.Bldg_ID=r.Bldg_ID
             JOIN User u ON u.User_ID=cs.Instructor_ID WHERE cs.Course_ID=:id ORDER BY s.Start_Date DESC,cs.Section_No'
        );
        $stmt->execute([':id' => $selectedId]);
        $sections = $stmt->fetchAll();
        $stmt = $pdo->prepare('SELECT p.Prereq_ID,p.Minimum_Grade,c.Course_Name FROM Prerequisite p JOIN Course c ON c.Course_ID=p.Prereq_ID WHERE p.Course_ID=:id ORDER BY c.Course_Name');
        $stmt->execute([':id' => $selectedId]);
        $prerequisites = $stmt->fetchAll();
        $stmt = $pdo->prepare('SELECT Course_ID,Course_Name FROM Course WHERE Course_ID<>:id ORDER BY Course_Name');
        $stmt->execute([':id' => $selectedId]);
        $allCourses = $stmt->fetchAll();
        $instructors = $pdo->query('SELECT f.Faculty_ID,u.First_Name,u.Last_Name FROM Faculty f JOIN User u ON u.User_ID=f.Faculty_ID ORDER BY u.Last_Name,u.First_Name')->fetchAll();
        $lectureRooms = $pdo->query('SELECT r.Room_ID,r.Room_No,b.Bldg_Name,l.Avail_Seats FROM Room r JOIN Building b ON b.Bldg_ID=r.Bldg_ID JOIN Lecture l ON l.Lecture_ID=r.Room_ID ORDER BY b.Bldg_Name,r.Room_No')->fetchAll();
        $days = $pdo->query('SELECT Day_ID,Week_Day FROM Day ORDER BY Day_ID')->fetchAll();
    }
}
$flash = getAdminFlash();
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Course Management</title>
<link rel="stylesheet" href="../dashboard/dashboard.css"><link rel="stylesheet" href="../styles.css"><link rel="stylesheet" href="management.css"></head>
<body>
<header class="banner"><div class="logo">Luscid University Portal</div><nav class="menu"><a href="../dashboard/admin.php">Dashboard</a><a href="../account/logout.php">Log Out</a></nav></header>
<main class="management-page">
    <h1 class="welcome-header">Course Management</h1>
    <?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?>"><?= h($flash['message']) ?></div><?php endif; ?>
    <section class="form-card">
        <h2 class="section-title">Add semester</h2>
        <form method="post"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="add_semester">
            <div class="form-grid"><label>Semester<select name="semester_name" required><?php foreach (['Spring','Summer','Fall','Winter'] as $name): ?><option><?= h($name) ?></option><?php endforeach; ?></select></label><label>Year<input type="number" name="year" min="1" max="32767" required></label><label>Start date<input type="date" name="start_date" required></label><label>End date<input type="date" name="end_date" required></label></div><button class="btn-submit">Add semester</button>
        </form>
    </section>
    <section class="form-card">
        <h2 class="section-title">Add department</h2>
        <?php if (!$facultyOptions || !$officeOptions): ?><p>Add at least one faculty member and office before creating a department.</p><?php else: ?>
        <form method="post"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="add_department">
            <div class="form-grid">
                <label>Department name<input name="department_name" maxlength="100" required></label>
                <label>Department chair<select name="chair_id" required><option value="">Choose faculty</option><?php foreach ($facultyOptions as $faculty): ?><option value="<?= h($faculty['Faculty_ID']) ?>"><?= h($faculty['Last_Name'] . ', ' . $faculty['First_Name'] . ' (ID ' . $faculty['Faculty_ID'] . ')') ?></option><?php endforeach; ?></select></label>
                <label>Department office<select name="office_id" required><option value="">Choose office</option><?php foreach ($officeOptions as $office): ?><option value="<?= h($office['Office_ID']) ?>"><?= h($office['Bldg_Name'] . ' ' . $office['Room_No']) ?></option><?php endforeach; ?></select></label>
                <label>Email<input type="email" name="email" maxlength="127"></label>
                <label>Phone number<input name="phone_no" maxlength="20"></label>
                <label>Department manager<input name="dept_manager" maxlength="100"></label>
            </div><button class="btn-submit">Add department</button>
        </form><?php endif; ?>
    </section>
    <section class="form-card">
        <h2 class="section-title">Add major</h2>
        <?php if (!$departments): ?><p>Add a department before creating a major.</p><?php else: ?>
        <form method="post" onsubmit="return confirm('Add this major?');">
            <input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>">
            <input type="hidden" name="action" value="add_major">
            <div class="form-grid">
                <label>Major name<input name="major_name" maxlength="100" required></label>
                <label>Department<select name="major_dept_id" required><option value="">Choose department</option><?php foreach ($departments as $department): ?><option value="<?= h($department['Dept_ID']) ?>"><?= h($department['Dept_Name']) ?></option><?php endforeach; ?></select></label>
                <label>Credits required (optional)<input type="number" name="credits_required" min="1" max="32767"></label>
            </div>
            <button class="btn-submit" type="submit">Add major</button>
        </form>
        <?php endif; ?>
    </section>
    <section class="form-card">
        <h2 class="section-title">Add course</h2>
        <?php if (!$departments): ?><p>Add a department before creating a course.</p><?php else: ?>
        <form method="post"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="add_course">
            <div class="form-grid"><label>Course name<input name="course_name" maxlength="60" required></label><label>Department<select name="dept_id" required><?php foreach ($departments as $department): ?><option value="<?= h($department['Dept_ID']) ?>"><?= h($department['Dept_Name']) ?></option><?php endforeach; ?></select></label><label>Credits<input type="number" name="credits" min="0" max="127" required></label><label>Course type<select name="course_type"><option>Undergraduate</option><option>Graduate</option></select></label><label>Description<textarea name="course_description" maxlength="255"></textarea></label></div><button class="btn-submit">Add course</button>
        </form><?php endif; ?>
    </section>
    <section>
        <h2 class="section-title">Courses and sections</h2>
        <form method="get" class="filter-form"><label>Semester<select name="semester_id"><option value="">All semesters</option><?php foreach ($semesters as $semester): ?><option value="<?= h($semester['Semester_ID']) ?>" <?= $semesterFilter === (int) $semester['Semester_ID'] ? 'selected' : '' ?>><?= h($semester['Semester_Name'] . ' ' . $semester['Year']) ?></option><?php endforeach; ?></select></label><label>Search course name or CRN<input type="search" name="q" value="<?= h($search) ?>"></label><button class="btn-submit">Search</button></form>
        <p>Courses without sections appear when no semester filter is selected.</p>
        <div class="table-wrap"><table><thead><tr><th>Course</th><th>Department</th><th>Credits</th><th>Type</th><th>CRN</th><th>Semester</th><th>Manage</th></tr></thead><tbody>
        <?php foreach ($courses as $course): ?><tr><td><?= h($course['Course_Name']) ?></td><td><?= h($course['Dept_Name']) ?></td><td><?= h($course['Course_Credits']) ?></td><td><?= h($course['Course_Type']) ?></td><td><?= h($course['CRN'] ?? '-') ?></td><td><?= h($course['Semester_Name'] ? $course['Semester_Name'] . ' ' . $course['Year'] : '-') ?></td><td><a class="button-link" href="?<?= h(http_build_query(['semester_id' => $semesterFilter, 'q' => $search, 'course_id' => $course['Course_ID']])) ?>">Manage</a></td></tr><?php endforeach; ?>
        <?php if (!$courses): ?><tr><td colspan="7">No courses match those filters.</td></tr><?php endif; ?>
        </tbody></table></div>
    </section>
</main>
<?php if ($selected): ?>
<dialog id="course-dialog" class="management-dialog">
    <div class="dialog-header"><h2><?= h($selected['Course_Name']) ?> (Course ID <?= h($selectedId) ?>)</h2><a class="button-link secondary" href="courses.php?<?= h(http_build_query(['semester_id' => $semesterFilter, 'q' => $search])) ?>">Close</a></div>
    <form method="post"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="update_course"><input type="hidden" name="course_id" value="<?= h($selectedId) ?>"><input type="hidden" name="return_course_id" value="<?= h($selectedId) ?>">
        <h3>Course details</h3><div class="form-grid"><label>Course name<input name="course_name" maxlength="60" value="<?= h($selected['Course_Name']) ?>" required></label><label>Department<select name="dept_id" required><?php foreach ($departments as $department): ?><option value="<?= h($department['Dept_ID']) ?>" <?= (int) $selected['Dept_ID'] === (int) $department['Dept_ID'] ? 'selected' : '' ?>><?= h($department['Dept_Name']) ?></option><?php endforeach; ?></select></label><label>Credits<input type="number" name="credits" min="0" max="127" value="<?= h($selected['Course_Credits']) ?>" required></label><label>Course type<select name="course_type"><option <?= $selected['Course_Type'] === 'Undergraduate' ? 'selected' : '' ?>>Undergraduate</option><option <?= $selected['Course_Type'] === 'Graduate' ? 'selected' : '' ?>>Graduate</option></select></label><label>Description<textarea name="course_description" maxlength="255"><?= h($selected['Course_Description']) ?></textarea></label></div><button class="btn-submit">Save course</button>
    </form>
    <section class="dialog-section"><h3>Prerequisites</h3>
        <?php foreach ($prerequisites as $prereq): ?><div class="management-row"><span><?= h($prereq['Course_Name']) ?> - minimum grade <?= h($prereq['Minimum_Grade']) ?></span><form method="post"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="remove_prerequisite"><input type="hidden" name="course_id" value="<?= h($selectedId) ?>"><input type="hidden" name="prereq_id" value="<?= h($prereq['Prereq_ID']) ?>"><input type="hidden" name="return_course_id" value="<?= h($selectedId) ?>"><button class="button-link danger">Remove</button></form></div><?php endforeach; ?>
        <form method="post" class="inline-form"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="add_prerequisite"><input type="hidden" name="course_id" value="<?= h($selectedId) ?>"><input type="hidden" name="return_course_id" value="<?= h($selectedId) ?>"><label>Prerequisite<select name="prereq_id" required><option value="">Choose course</option><?php foreach ($allCourses as $course): ?><option value="<?= h($course['Course_ID']) ?>"><?= h($course['Course_Name']) ?></option><?php endforeach; ?></select></label><label>Minimum grade<input name="minimum_grade" maxlength="15" required></label><button class="btn-submit">Add prerequisite</button></form>
    </section>
    <section class="dialog-section"><h3>Sections</h3>
        <div class="table-wrap"><table><thead><tr><th>CRN</th><th>Section</th><th>Semester</th><th>Instructor</th><th>Room</th><th>Meeting</th><th>Seats</th><th></th></tr></thead><tbody>
        <?php foreach ($sections as $section): ?><tr><td><?= h($section['CRN']) ?></td><td><?= h($section['Section_No']) ?></td><td><?= h($section['Semester_Name'] . ' ' . $section['Year']) ?></td><td><?= h($section['First_Name'] . ' ' . $section['Last_Name']) ?></td><td><?= h($section['Bldg_Name'] . ' ' . $section['Room_No']) ?></td><td><?= h(trim(($section['Meeting_Days'] ?? '') . ' ' . ($section['Meeting_Periods'] ?? '')) ?: 'TBA') ?></td><td><?= h($section['Avail_Seats']) ?></td><td><form method="post" onsubmit="return confirm('Remove this section and all its enrollments/history?');"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="delete_section"><input type="hidden" name="course_id" value="<?= h($selectedId) ?>"><input type="hidden" name="crn" value="<?= h($section['CRN']) ?>"><input type="hidden" name="return_course_id" value="<?= h($selectedId) ?>"><button class="button-link danger">Remove</button></form></td></tr><?php endforeach; ?>
        <?php if (!$sections): ?><tr><td colspan="8">No sections have been added.</td></tr><?php endif; ?>
        </tbody></table></div>
        <h3>Add course section</h3>
        <?php if (!$semesters || !$instructors || !$lectureRooms || !$days): ?><p>Add at least one semester, faculty member, lecture room, and meeting day before adding a section.</p><?php else: ?>
        <form method="post"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="add_section"><input type="hidden" name="course_id" value="<?= h($selectedId) ?>"><input type="hidden" name="return_course_id" value="<?= h($selectedId) ?>">
            <div class="form-grid"><label>CRN (leave blank to auto-assign)<input type="number" name="crn" min="1" max="2147483647"></label><label>Section number<input name="section_no" maxlength="5" required></label><label>Semester<select name="semester_id" required><?php foreach ($semesters as $semester): ?><option value="<?= h($semester['Semester_ID']) ?>"><?= h($semester['Semester_Name'] . ' ' . $semester['Year']) ?></option><?php endforeach; ?></select></label><label>Instructor<select name="instructor_id" required><?php foreach ($instructors as $instructor): ?><option value="<?= h($instructor['Faculty_ID']) ?>"><?= h($instructor['Last_Name'] . ', ' . $instructor['First_Name'] . ' (ID ' . $instructor['Faculty_ID'] . ')') ?></option><?php endforeach; ?></select></label><label>Lecture room<select name="room_id" required><?php foreach ($lectureRooms as $room): ?><option value="<?= h($room['Room_ID']) ?>"><?= h($room['Bldg_Name'] . ' ' . $room['Room_No'] . ' (' . $room['Avail_Seats'] . ' seats)') ?></option><?php endforeach; ?></select></label><label>Available seats<input type="number" name="avail_seats" min="0" max="32767" value="30" required></label><div class="period-inputs" id="period-inputs"><div class="period-range"><label>Start time<input type="time" name="start_times[]" required></label><label>End time<input type="time" name="end_times[]" required></label></div></div><button type="button" class="button-link secondary" id="add-period">Add another period</button><label>Meeting days<select name="day_ids[]" multiple required size="6"><?php foreach ($days as $day): ?><option value="<?= h($day['Day_ID']) ?>"><?= h($day['Week_Day']) ?></option><?php endforeach; ?></select><small>Use Ctrl/Command to choose multiple days.</small></label></div><button class="btn-submit">Add section</button>
        </form><?php endif; ?>
    </section>
    <form method="post" class="dialog-section delete-form" onsubmit="return confirm('Delete this course? This cannot be undone.');"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="delete_course"><input type="hidden" name="course_id" value="<?= h($selectedId) ?>"><button class="button-link danger">Delete course</button><p>Remove all sections before deleting a course.</p></form>
</dialog>
<script>document.getElementById('course-dialog').showModal();</script>
<?php endif; ?>
<script>
const periodInputs = document.getElementById('period-inputs');
const addPeriodButton = document.getElementById('add-period');
if (periodInputs && addPeriodButton) {
    addPeriodButton.addEventListener('click', () => {
        if (periodInputs.children.length >= 8) return;
        const range = document.createElement('div');
        range.className = 'period-range';
        range.innerHTML = '<label>Start time<input type="time" name="start_times[]" required></label><label>End time<input type="time" name="end_times[]" required></label><button type="button" class="button-link danger remove-period">Remove period</button>';
        periodInputs.appendChild(range);
        range.querySelector('.remove-period').addEventListener('click', () => range.remove());
    });
}
</script>
</body>
</html>
