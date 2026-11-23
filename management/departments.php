<?php
require_once __DIR__ . '/common.php';
requireAdmin($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyAdminCsrf();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'add_department') {
            $name = trim($_POST['department_name'] ?? '');
            $chairId = positiveInt($_POST['chair_id'] ?? null);
            $officeId = positiveInt($_POST['office_id'] ?? null);
            $email = strtolower(trim($_POST['email'] ?? ''));
            $phone = trim($_POST['phone_no'] ?? '');
            $manager = trim($_POST['dept_manager'] ?? '');
            $invalidEmail = $email !== '' &&
                (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 127);
            if ($name === '' || strlen($name) > 100 || !$chairId || !$officeId ||
                $invalidEmail || strlen($phone) > 20 || strlen($manager) > 100) {
                throw new RuntimeException('Enter a department name, chair, and office. Optional email, phone, and manager details must fit their field limits.');
            }

            $stmt = $pdo->prepare('SELECT COUNT(*) FROM Faculty WHERE Faculty_ID=:id');
            $stmt->execute([':id' => $chairId]);
            if (!(int)$stmt->fetchColumn()) {
                throw new RuntimeException('Choose an existing faculty member as department chair.');
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM Office WHERE Office_ID=:id');
            $stmt->execute([':id' => $officeId]);
            if (!(int)$stmt->fetchColumn()) {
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
            if (!is_string($nameInput) ||
                (!is_string($departmentInput) && !is_int($departmentInput)) ||
                (!is_string($creditsInput) && !is_int($creditsInput))) {
                throw new RuntimeException('Enter a valid major name, department, and credit requirement.');
            }

            $name = trim($nameInput);
            $departmentId = positiveInt($departmentInput);
            $credits = $creditsInput === '' ? null : filter_var($creditsInput, FILTER_VALIDATE_INT);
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
        } elseif ($action === 'add_major_requirement') {
            $majorId = positiveInt($_POST['major_id'] ?? null);
            $courseId = positiveInt($_POST['course_id'] ?? null);
            if (!$majorId || !$courseId) {
                throw new RuntimeException('Choose a valid major and course.');
            }

            $stmt = $pdo->prepare('SELECT COUNT(*) FROM Major WHERE Major_ID=:id');
            $stmt->execute([':id' => $majorId]);
            if (!(int)$stmt->fetchColumn()) {
                throw new RuntimeException('The selected major no longer exists.');
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM Course WHERE Course_ID=:id');
            $stmt->execute([':id' => $courseId]);
            if (!(int)$stmt->fetchColumn()) {
                throw new RuntimeException('Choose an existing course.');
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM Major_Requirement WHERE Major_ID=:major AND Course_ID=:course');
            $stmt->execute([':major' => $majorId, ':course' => $courseId]);
            if ((int)$stmt->fetchColumn()) {
                throw new RuntimeException('That course is already required for this major.');
            }

            $stmt = $pdo->prepare('INSERT INTO Major_Requirement (Major_ID,Course_ID) VALUES (:major,:course)');
            $stmt->execute([':major' => $majorId, ':course' => $courseId]);
            setAdminFlash('success', 'Required course added to major.');
        } elseif ($action === 'remove_major_requirement') {
            $majorId = positiveInt($_POST['major_id'] ?? null);
            $courseId = positiveInt($_POST['course_id'] ?? null);
            if (!$majorId || !$courseId) {
                throw new RuntimeException('Choose a valid major and course.');
            }

            $stmt = $pdo->prepare(
                'DELETE FROM Major_Requirement
                 WHERE Major_ID=:major AND Course_ID=:course'
            );
            $stmt->execute([':major' => $majorId, ':course' => $courseId]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('That course is not currently required for the selected major.');
            }
            setAdminFlash('success', 'Required course removed from major.');
        } else {
            throw new RuntimeException('Unknown department management action.');
        }
    } catch (RuntimeException $e) {
        setAdminFlash('error', $e->getMessage());
    } catch (PDOException $e) {
        error_log($e->getMessage());
        setAdminFlash('error', 'The database rejected the change. Check for duplicate records and related data.');
    }

    redirectManagement('departments.php');
}

$facultyOptions = $pdo->query(
    'SELECT f.Faculty_ID,u.First_Name,u.Last_Name
     FROM Faculty f JOIN User u ON u.User_ID=f.Faculty_ID
     ORDER BY u.Last_Name,u.First_Name'
)->fetchAll();
$officeOptions = $pdo->query(
    'SELECT o.Office_ID,r.Room_No,b.Bldg_Name
     FROM Office o
     JOIN Room r ON r.Room_ID=o.Office_ID
     JOIN Building b ON b.Bldg_ID=r.Bldg_ID
     ORDER BY b.Bldg_Name,r.Room_No'
)->fetchAll();
$departments = $pdo->query(
    'SELECT d.Dept_ID,d.Dept_Name,m.Major_ID,m.Major_Name,m.Num_Credits_Required
     FROM Department d
     LEFT JOIN Major m ON m.Dept_ID=d.Dept_ID
     ORDER BY d.Dept_Name,m.Major_Name'
)->fetchAll();
$requiredCoursesByMajor = [];
$requiredCourses = $pdo->query(
    'SELECT mr.Major_ID,c.Course_ID,c.Course_Name,d.Dept_Name
     FROM Major_Requirement mr
     JOIN Course c ON c.Course_ID=mr.Course_ID
     JOIN Department d ON d.Dept_ID=c.Dept_ID
     ORDER BY d.Dept_Name,c.Course_Name'
)->fetchAll();
foreach ($requiredCourses as $course) {
    $requiredCoursesByMajor[(int)$course['Major_ID']][] = $course;
}
$departmentGroups = [];
foreach ($departments as $row) {
    $departmentId = (int)$row['Dept_ID'];
    if (!isset($departmentGroups[$departmentId])) {
        $departmentGroups[$departmentId] = [
            'name' => $row['Dept_Name'],
            'majors' => [],
        ];
    }
    if ($row['Major_ID'] !== null) {
        $departmentGroups[$departmentId]['majors'][] = $row;
    }
}
$flash = getAdminFlash();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Departments &amp; Majors</title>
    <link rel="stylesheet" href="../dashboard/dashboard.css">
    <link rel="stylesheet" href="../styles.css">
    <link rel="stylesheet" href="management.css">
</head>
<body>
<header class="banner">
    <div class="logo">Luscid University Portal</div>
    <nav class="menu"><a href="../dashboard/admin.php">Dashboard</a><a href="../account/logout.php">Log Out</a></nav>
</header>
<main class="management-page">
    <h1 class="welcome-header">Departments &amp; Majors</h1>
    <?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?>"><?= h($flash['message']) ?></div><?php endif; ?>

    <section class="form-card">
        <h2 class="section-title">Add department</h2>
        <?php if (!$facultyOptions || !$officeOptions): ?>
            <p>Add at least one faculty member and office before creating a department.</p>
        <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>">
                <input type="hidden" name="action" value="add_department">
                <div class="form-grid">
                    <label>Department name<input name="department_name" maxlength="100" required></label>
                    <label>Department chair<select name="chair_id" required><option value="">Choose faculty</option><?php foreach ($facultyOptions as $faculty): ?><option value="<?= h($faculty['Faculty_ID']) ?>"><?= h($faculty['Last_Name'] . ', ' . $faculty['First_Name'] . ' (ID ' . $faculty['Faculty_ID'] . ')') ?></option><?php endforeach; ?></select></label>
                    <label>Department office<select name="office_id" required><option value="">Choose office</option><?php foreach ($officeOptions as $office): ?><option value="<?= h($office['Office_ID']) ?>"><?= h($office['Bldg_Name'] . ' ' . $office['Room_No']) ?></option><?php endforeach; ?></select></label>
                    <label>Email<input type="email" name="email" maxlength="127"></label>
                    <label>Phone number<input name="phone_no" maxlength="20"></label>
                    <label>Department manager<input name="dept_manager" maxlength="100"></label>
                </div>
                <button class="btn-submit">Add department</button>
            </form>
        <?php endif; ?>
    </section>

    <section class="form-card">
        <h2 class="section-title">Add major</h2>
        <?php if (!$departmentGroups): ?>
            <p>Add a department before creating a major.</p>
        <?php else: ?>
            <form method="post" onsubmit="return confirm('Add this major?');">
                <input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>">
                <input type="hidden" name="action" value="add_major">
                <div class="form-grid">
                    <label>Major name<input name="major_name" maxlength="100" required></label>
                    <label>Department<select name="major_dept_id" required><option value="">Choose department</option><?php foreach ($departmentGroups as $departmentId => $department): ?><option value="<?= h($departmentId) ?>"><?= h($department['name']) ?></option><?php endforeach; ?></select></label>
                    <label>Credits required (optional)<input type="number" name="credits_required" min="1" max="32767"></label>
                </div>
                <button class="btn-submit" type="submit">Add major</button>
            </form>
        <?php endif; ?>
    </section>

    <section>
        <h2 class="section-title">Existing majors by department</h2>
        <?php if (!$departmentGroups): ?>
            <p>No departments have been added.</p>
        <?php else: ?>
            <?php foreach ($departmentGroups as $department): ?>
                <section class="form-card">
                    <h3><?= h($department['name']) ?></h3>
                    <?php if ($department['majors']): ?>
                        <ul class="department-major-list">
                            <?php foreach ($department['majors'] as $major): ?>
                                <?php
                                $majorId = (int)$major['Major_ID'];
                                $majorCourses = $requiredCoursesByMajor[$majorId] ?? [];
                                ?>
                                <li class="department-major">
                                    <strong>
                                        <?= h($major['Major_Name']) ?>
                                        <?php if ($major['Num_Credits_Required'] !== null): ?>
                                            (<?= h($major['Num_Credits_Required']) ?> credits required)
                                        <?php endif; ?>
                                    </strong>
                                    <div class="major-course-requirements">
                                        <strong>Required courses</strong>
                                        <?php if ($majorCourses): ?>
                                            <ul class="major-course-list">
                                                <?php foreach ($majorCourses as $course): ?>
                                                    <li class="major-course-entry">
                                                        <span><?= h($course['Course_Name']) ?> (<?= h($course['Dept_Name']) ?>, ID <?= h($course['Course_ID']) ?>)</span>
                                                        <form method="post" onsubmit="return confirm('Remove this course from the major requirements?');">
                                                            <input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>">
                                                            <input type="hidden" name="action" value="remove_major_requirement">
                                                            <input type="hidden" name="major_id" value="<?= h($majorId) ?>">
                                                            <input type="hidden" name="course_id" value="<?= h($course['Course_ID']) ?>">
                                                            <button class="button-link danger">Remove</button>
                                                        </form>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php else: ?>
                                            <p>No courses are currently required for this major.</p>
                                        <?php endif; ?>
                                        <form method="post" class="inline-form">
                                            <input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>">
                                            <input type="hidden" name="action" value="add_major_requirement">
                                            <input type="hidden" name="major_id" value="<?= h($majorId) ?>">
                                            <label>Add required course by ID<input type="number" name="course_id" min="1" step="1" required></label>
                                            <button class="btn-submit">Add course</button>
                                        </form>
                                        <p>Find course IDs in <a href="courses.php">Course Management</a>.</p>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p>No majors have been added to this department.</p>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
