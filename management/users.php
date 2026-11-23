<?php
require_once __DIR__ . '/common.php';
$admin = requireAdmin($pdo);
$adminId = (int) $admin['Admin_ID'];
$adminLevel = (int) $admin['Security_Level'];

function findManagedUser(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare(
        'SELECT u.User_ID, s.Student_ID, f.Faculty_ID FROM User u
         LEFT JOIN Student s ON s.Student_ID = u.User_ID
         LEFT JOIN Faculty f ON f.Faculty_ID = u.User_ID WHERE u.User_ID = :id'
    );
    $stmt->execute([':id' => $id]);
    return $stmt->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyAdminCsrf();
    $action = $_POST['action'] ?? '';
    $returnId = positiveInt($_POST['return_user_id'] ?? null);
    try {
        if ($action === 'update_admin_level') {
            $id = positiveInt($_POST['admin_id'] ?? null);
            $level = filter_var($_POST['security_level'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || $id === $adminId || $level === false || $level < 1 || $level >= $adminLevel) {
                throw new RuntimeException('You can only set a lower-priority administrator to a level below your own.');
            }
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT Admin_ID FROM Admin WHERE Admin_ID=:id AND Security_Level<:admin_level FOR UPDATE');
            $stmt->execute([':id' => $id, ':admin_level' => $adminLevel]);
            if (!$stmt->fetchColumn()) {
                throw new RuntimeException('The administrator was not found or no longer has a lower priority.');
            }
            $stmt = $pdo->prepare('UPDATE Admin SET Security_Level = :level WHERE Admin_ID = :id AND Security_Level < :admin_level');
            $stmt->execute([':level' => $level, ':id' => $id, ':admin_level' => $adminLevel]);
            $pdo->commit();
            setAdminFlash('success', 'Administrator priority updated.');
        } elseif ($action === 'update_user') {
            $id = positiveInt($_POST['user_id'] ?? null);
            $target = $id ? findManagedUser($pdo, $id) : null;
            if (!$target || !$target['Student_ID'] && !$target['Faculty_ID']) {
                throw new RuntimeException('Select a valid student or faculty user.');
            }
            $first = trim($_POST['first_name'] ?? '');
            $middle = trim($_POST['middle_name'] ?? '');
            $last = trim($_POST['last_name'] ?? '');
            $email = strtolower(trim($_POST['email'] ?? ''));
            $password = $_POST['password'] ?? '';
            if ($first === '' || $last === '' || strlen($first) > 50 || strlen($middle) > 50 || strlen($last) > 50) {
                throw new RuntimeException('First and last names are required and names must be no longer than 50 characters.');
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 127) {
                throw new RuntimeException('Enter a valid email address (maximum 127 characters).');
            }
            if ($password !== '' && (strlen($password) < 8 || !preg_match('/\d/', $password) || !preg_match('/[^a-zA-Z0-9]/', $password))) {
                throw new RuntimeException('A new password must be at least 8 characters and contain a number and a symbol.');
            }
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                'UPDATE User SET First_Name=:first, Middle_Name=:middle, Last_Name=:last, Street_No=:street_no,
                 Street_Name=:street_name, City=:city, State=:state, Country=:country, Zip_Code=:zip WHERE User_ID=:id'
            );
            $stmt->execute([
                ':first' => $first, ':middle' => $middle ?: null, ':last' => $last,
                ':street_no' => trim($_POST['street_no'] ?? '') ?: null,
                ':street_name' => trim($_POST['street_name'] ?? '') ?: null,
                ':city' => trim($_POST['city'] ?? '') ?: null,
                ':state' => trim($_POST['state'] ?? '') ?: null,
                ':country' => trim($_POST['country'] ?? '') ?: null,
                ':zip' => trim($_POST['zip_code'] ?? '') ?: null, ':id' => $id,
            ]);
            $stmt = $pdo->prepare('UPDATE Login SET Email=:email WHERE User_ID=:id');
            $stmt->execute([':email' => $email, ':id' => $id]);
            if ($password !== '') {
                $stmt = $pdo->prepare('UPDATE Login SET Password=:password WHERE User_ID=:id');
                $stmt->execute([':password' => password_hash($password, PASSWORD_DEFAULT), ':id' => $id]);
            }
            if ($target['Student_ID']) {
                $type = $_POST['student_type'] ?? '';
                $status = trim($_POST['student_status'] ?? '');
                $studentLevel = $_POST['student_level'] ?? '';
                if (!in_array($type, ['Full-Time', 'Part-Time'], true) || $status === '' || strlen($status) > 30) {
                    throw new RuntimeException('Select a valid student type and enter a student status of 30 characters or fewer.');
                }
                $stmt = $pdo->prepare('UPDATE Student SET Student_Type=:type, Student_Status=:status WHERE Student_ID=:id');
                $stmt->execute([':type' => $type, ':status' => $status, ':id' => $id]);
                if ($studentLevel === 'Undergraduate') {
                    $year = $_POST['undergraduate_year'] ?? '';
                    if (!in_array($year, ['Freshman', 'Sophomore', 'Junior', 'Senior'], true)) {
                        throw new RuntimeException('Select a valid undergraduate year.');
                    }
                    $pdo->prepare('DELETE FROM Graduate WHERE Student_ID=:id')->execute([':id' => $id]);
                    $stmt = $pdo->prepare('INSERT INTO Undergraduate (Student_ID, Student_Year) VALUES (:id,:year) ON DUPLICATE KEY UPDATE Student_Year=VALUES(Student_Year)');
                    $stmt->execute([':id' => $id, ':year' => $year]);
                } elseif ($studentLevel === 'Graduate') {
                    $year = filter_var($_POST['graduate_year'] ?? null, FILTER_VALIDATE_INT);
                    $program = trim($_POST['program_type'] ?? '');
                    if ($year === false || $year < 1 || $year > 127 || $program === '' || strlen($program) > 15) {
                        throw new RuntimeException('Enter a graduate year from 1 to 127 and a program name of 15 characters or fewer.');
                    }
                    $pdo->prepare('DELETE FROM Undergraduate WHERE Student_ID=:id')->execute([':id' => $id]);
                    $stmt = $pdo->prepare('INSERT INTO Graduate (Student_ID, Student_Year, Program_Type) VALUES (:id,:year,:program) ON DUPLICATE KEY UPDATE Student_Year=VALUES(Student_Year), Program_Type=VALUES(Program_Type)');
                    $stmt->execute([':id' => $id, ':year' => $year, ':program' => $program]);
                } else {
                    throw new RuntimeException('Choose undergraduate or graduate for the student subtype.');
                }
            } else {
                $type = $_POST['faculty_type'] ?? '';
                $rank = $_POST['faculty_rank'] ?? '';
                $specialty = trim($_POST['specialty'] ?? '');
                $officeValue = $_POST['office_id'] ?? '';
                if (!is_string($officeValue) && !is_int($officeValue)) {
                    throw new RuntimeException('Choose a valid office.');
                }
                $officeId = $officeValue === '' ? null : positiveInt($officeValue);
                if (!in_array($type, ['Full-Time', 'Part-Time'], true) ||
                    !in_array($rank, ['', 'Instructor', 'Assistant Professor', 'Associate Professor', 'Full Professor'], true) ||
                    strlen($specialty) > 40 || ($officeValue !== '' && !$officeId)) {
                    throw new RuntimeException('Select valid faculty details and office; specialty must be 40 characters or fewer.');
                }
                if ($officeId) {
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM Office WHERE Office_ID=:id');
                    $stmt->execute([':id' => $officeId]);
                    if (!(int) $stmt->fetchColumn()) {
                        throw new RuntimeException('Choose an existing office.');
                    }
                }
                $stmt = $pdo->prepare('UPDATE Faculty SET Faculty_Type=:type, Faculty_Rank=:rank, Specialty=:specialty, Office_ID=:office WHERE Faculty_ID=:id');
                $stmt->execute([
                    ':type' => $type,
                    ':rank' => $rank ?: null,
                    ':specialty' => $specialty ?: null,
                    ':office' => $officeId,
                    ':id' => $id,
                ]);
            }
            $pdo->commit();
            setAdminFlash('success', 'User details updated.');
        } elseif ($action === 'assign_advisor' || $action === 'remove_advisor') {
            $studentId = positiveInt($_POST['student_id'] ?? null);
            $facultyId = positiveInt($_POST['faculty_id'] ?? null);
            $student = $studentId ? findManagedUser($pdo, $studentId) : null;
            $faculty = $facultyId ? findManagedUser($pdo, $facultyId) : null;
            if (!$student || !$student['Student_ID'] || !$faculty || !$faculty['Faculty_ID']) {
                throw new RuntimeException('The selected student or faculty member does not exist.');
            }
            if ($action === 'assign_advisor') {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('SELECT Faculty_ID FROM Faculty WHERE Faculty_ID=:id FOR UPDATE');
                $stmt->execute([':id' => $facultyId]);
                if (!$stmt->fetchColumn()) {
                    throw new RuntimeException('The selected faculty member no longer exists.');
                }
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM Advisor WHERE Faculty_ID=:id');
                $stmt->execute([':id' => $facultyId]);
                $count = (int) $stmt->fetchColumn();
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM Advisor WHERE Student_ID=:student AND Faculty_ID=:faculty');
                $stmt->execute([':student' => $studentId, ':faculty' => $facultyId]);
                if (!(int) $stmt->fetchColumn() && $count >= 15) {
                    throw new RuntimeException('That faculty member already has the maximum of 15 advisees.');
                }
                $stmt = $pdo->prepare('INSERT IGNORE INTO Advisor (Student_ID, Faculty_ID) VALUES (:student,:faculty)');
                $stmt->execute([':student' => $studentId, ':faculty' => $facultyId]);
                $pdo->commit();
                setAdminFlash('success', 'Advising assignment saved.');
            } else {
                $stmt = $pdo->prepare('DELETE FROM Advisor WHERE Student_ID=:student AND Faculty_ID=:faculty');
                $stmt->execute([':student' => $studentId, ':faculty' => $facultyId]);
                setAdminFlash('success', 'Advising assignment removed.');
            }
        } elseif ($action === 'add_hold') {
            $studentId = positiveInt($_POST['student_id'] ?? null);
            $holdId = positiveInt($_POST['hold_id'] ?? null);
            $student = $studentId ? findManagedUser($pdo, $studentId) : null;
            if (!$student || !$student['Student_ID'] || !$holdId) {
                throw new RuntimeException('Select a valid student and hold type.');
            }
            $stmt = $pdo->prepare('INSERT INTO Student_Hold (Student_ID, Hold_ID, Date_Given) VALUES (:student,:hold,CURRENT_DATE())');
            $stmt->execute([':student' => $studentId, ':hold' => $holdId]);
            setAdminFlash('success', 'Hold added to student.');
        } elseif ($action === 'remove_hold') {
            $holdEntryId = positiveInt($_POST['student_hold_id'] ?? null);
            if (!$holdEntryId) {
                throw new RuntimeException('Select a valid hold.');
            }
            $stmt = $pdo->prepare('DELETE FROM Student_Hold WHERE Student_Hold_ID=:id');
            $stmt->execute([':id' => $holdEntryId]);
            setAdminFlash('success', 'Student hold removed.');
        } elseif ($action === 'delete_user') {
            $id = positiveInt($_POST['user_id'] ?? null);
            $target = $id ? findManagedUser($pdo, $id) : null;
            if (!$target || !$target['Student_ID'] && !$target['Faculty_ID']) {
                throw new RuntimeException('Only a student or faculty account can be deleted here.');
            }
            $pdo->beginTransaction();
            if ($target['Student_ID']) {
                foreach (['Student_Hold', 'Advisor', 'Student_Major', 'Enrollment', 'Student_History', 'Undergraduate', 'Graduate', 'Student'] as $table) {
                    $stmt = $pdo->prepare("DELETE FROM `$table` WHERE Student_ID=:id");
                    $stmt->execute([':id' => $id]);
                }
            } else {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM Course_Section WHERE Instructor_ID=:id');
                $stmt->execute([':id' => $id]);
                if ((int) $stmt->fetchColumn()) {
                    throw new RuntimeException('Reassign or remove this faculty member\'s course sections before deleting the account.');
                }
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM Department WHERE Chair_ID=:id');
                $stmt->execute([':id' => $id]);
                if ((int) $stmt->fetchColumn()) {
                    throw new RuntimeException('Assign another department chair before deleting this account.');
                }
                $pdo->prepare('DELETE FROM Advisor WHERE Faculty_ID=:id')->execute([':id' => $id]);
                $pdo->prepare('DELETE FROM Faculty_History WHERE Faculty_ID=:id')->execute([':id' => $id]);
                $pdo->prepare('DELETE FROM Faculty_Department WHERE Faculty_ID=:id')->execute([':id' => $id]);
                $pdo->prepare('DELETE FROM Faculty WHERE Faculty_ID=:id')->execute([':id' => $id]);
            }
            $pdo->prepare('DELETE FROM Login WHERE User_ID=:id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM User WHERE User_ID=:id')->execute([':id' => $id]);
            $pdo->commit();
            setAdminFlash('success', 'User account and dependent records deleted.');
            redirectManagement('users.php');
        } else {
            throw new RuntimeException('Unknown user management action.');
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
        setAdminFlash('error', 'The database rejected the change. Check for duplicate email addresses or related records.');
    }
    redirectManagement('users.php', $returnId ? ['user_id' => $returnId] : []);
}

$filter = $_GET['type'] ?? 'all';
if (!in_array($filter, ['all', 'student', 'faculty'], true)) {
    $filter = 'all';
}
$search = trim($_GET['q'] ?? '');
$where = ["LOWER(u.User_Type) IN ('student','faculty')"];
$params = [];
if ($filter !== 'all') {
    $where[] = 'LOWER(u.User_Type)=:type';
    $params[':type'] = $filter;
}
if ($search !== '') {
    $where[] = '(u.First_Name LIKE :first_query OR u.Middle_Name LIKE :middle_query OR u.Last_Name LIKE :last_query OR l.Email LIKE :email_query OR CAST(u.User_ID AS CHAR)=:id)';
    $params[':first_query'] = '%' . $search . '%';
    $params[':middle_query'] = '%' . $search . '%';
    $params[':last_query'] = '%' . $search . '%';
    $params[':email_query'] = '%' . $search . '%';
    $params[':id'] = $search;
}
$stmt = $pdo->prepare('SELECT u.User_ID,u.First_Name,u.Middle_Name,u.Last_Name,u.User_Type,l.Email
    FROM User u JOIN Login l ON l.User_ID=u.User_ID WHERE ' . implode(' AND ', $where) . '
    ORDER BY u.Last_Name,u.First_Name');
$stmt->execute($params);
$users = $stmt->fetchAll();
$admins = $pdo->query('SELECT a.Admin_ID,a.Security_Level,u.First_Name,u.Last_Name FROM Admin a JOIN User u ON u.User_ID=a.Admin_ID ORDER BY a.Security_Level DESC,u.Last_Name,u.First_Name')->fetchAll();
$officeOptions = $pdo->query(
    'SELECT o.Office_ID,r.Room_No,b.Bldg_Name
     FROM Office o
     JOIN Room r ON r.Room_ID=o.Office_ID
     JOIN Building b ON b.Bldg_ID=r.Bldg_ID
     ORDER BY b.Bldg_Name,r.Room_No'
)->fetchAll();

$selectedId = positiveInt($_GET['user_id'] ?? null);
$selected = null;
$advisors = $advisees = $holds = $holdTypes = $facultyList = [];
if ($selectedId) {
    $stmt = $pdo->prepare(
        'SELECT u.*,l.Email,s.Student_ID,s.Student_Type,s.Student_Status,
                ug.Student_Year AS Undergraduate_Year,g.Student_Year AS Graduate_Year,g.Program_Type,
                f.Faculty_ID,f.Faculty_Type,f.Faculty_Rank,f.Specialty,f.Office_ID
         FROM User u JOIN Login l ON l.User_ID=u.User_ID
         LEFT JOIN Student s ON s.Student_ID=u.User_ID
         LEFT JOIN Undergraduate ug ON ug.Student_ID=u.User_ID
         LEFT JOIN Graduate g ON g.Student_ID=u.User_ID
         LEFT JOIN Faculty f ON f.Faculty_ID=u.User_ID
         WHERE u.User_ID=:id AND (s.Student_ID IS NOT NULL OR f.Faculty_ID IS NOT NULL)'
    );
    $stmt->execute([':id' => $selectedId]);
    $selected = $stmt->fetch() ?: null;
    if ($selected && $selected['Student_ID']) {
        $stmt = $pdo->prepare('SELECT a.Faculty_ID,u.First_Name,u.Last_Name FROM Advisor a JOIN User u ON u.User_ID=a.Faculty_ID WHERE a.Student_ID=:id ORDER BY u.Last_Name,u.First_Name');
        $stmt->execute([':id' => $selectedId]);
        $advisors = $stmt->fetchAll();
        $stmt = $pdo->prepare(
            'SELECT f.Faculty_ID,u.First_Name,u.Last_Name
             FROM Faculty f JOIN User u ON u.User_ID=f.Faculty_ID
             LEFT JOIN Advisor a ON a.Faculty_ID=f.Faculty_ID
             GROUP BY f.Faculty_ID,u.First_Name,u.Last_Name
             HAVING COUNT(a.Student_ID)<15 OR f.Faculty_ID IN
                 (SELECT Faculty_ID FROM Advisor WHERE Student_ID=:student_id)
             ORDER BY u.Last_Name,u.First_Name'
        );
        $stmt->execute([':student_id' => $selectedId]);
        $facultyList = $stmt->fetchAll();
        $stmt = $pdo->prepare('SELECT sh.Student_Hold_ID,sh.Date_Given,ht.Hold_Type,ht.Hold_Description FROM Student_Hold sh JOIN Hold_Type ht ON ht.Hold_Type_ID=sh.Hold_ID WHERE sh.Student_ID=:id ORDER BY sh.Date_Given DESC');
        $stmt->execute([':id' => $selectedId]);
        $holds = $stmt->fetchAll();
        $holdTypes = $pdo->query('SELECT Hold_Type_ID,Hold_Type FROM Hold_Type ORDER BY Hold_Type')->fetchAll();
    } elseif ($selected && $selected['Faculty_ID']) {
        $stmt = $pdo->prepare('SELECT a.Student_ID,u.First_Name,u.Last_Name FROM Advisor a JOIN User u ON u.User_ID=a.Student_ID WHERE a.Faculty_ID=:id ORDER BY u.Last_Name,u.First_Name');
        $stmt->execute([':id' => $selectedId]);
        $advisees = $stmt->fetchAll();
    }
}
$flash = getAdminFlash();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>User Management</title>
    <link rel="stylesheet" href="../dashboard/dashboard.css"><link rel="stylesheet" href="../styles.css"><link rel="stylesheet" href="management.css">
</head>
<body>
<header class="banner"><div class="logo">Luscid University Portal</div><nav class="menu"><a href="../dashboard/admin.php">Dashboard</a><a href="../account/logout.php">Log Out</a></nav></header>
<main class="management-page">
    <h1 class="welcome-header">User Management</h1>
    <?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?>"><?= h($flash['message']) ?></div><?php endif; ?>
    <section>
        <h2 class="section-title">Administrator Priority</h2>
        <p>Higher numbers have higher priority. Your level is <?= h($adminLevel) ?>; only lower-priority administrators can be changed.</p>
        <div class="table-wrap"><table><thead><tr><th>Administrator</th><th>ID</th><th>Priority</th><th>Update</th></tr></thead><tbody>
        <?php foreach ($admins as $other): ?><tr>
            <td><?= h($other['First_Name'] . ' ' . $other['Last_Name']) ?></td><td><?= h($other['Admin_ID']) ?></td><td><?= h($other['Security_Level']) ?></td><td>
            <?php if ((int) $other['Admin_ID'] !== $adminId && (int) $other['Security_Level'] < $adminLevel): ?>
                <form method="post" class="inline-form"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="update_admin_level"><input type="hidden" name="admin_id" value="<?= h($other['Admin_ID']) ?>"><label class="sr-only">New priority</label><input type="number" name="security_level" min="1" max="<?= $adminLevel - 1 ?>" value="<?= h($other['Security_Level']) ?>" required><button class="btn-submit">Save</button></form>
            <?php else: ?>Not editable<?php endif; ?>
            </td></tr><?php endforeach; ?>
        </tbody></table></div>
    </section>
    <section>
        <h2 class="section-title">Students &amp; Faculty</h2>
        <form method="get" class="filter-form"><label>User type<select name="type"><option value="all" <?= $filter === 'all' ? 'selected' : '' ?>>All</option><option value="student" <?= $filter === 'student' ? 'selected' : '' ?>>Students</option><option value="faculty" <?= $filter === 'faculty' ? 'selected' : '' ?>>Faculty</option></select></label><label>Search name, email, or ID<input type="search" name="q" value="<?= h($search) ?>"></label><button class="btn-submit">Search</button></form>
        <p>Showing all matching accounts.</p>
        <div class="table-wrap"><table><thead><tr><th>User ID</th><th>Name</th><th>Type</th><th>Email</th><th>Details</th></tr></thead><tbody>
        <?php foreach ($users as $user): ?><tr><td><?= h($user['User_ID']) ?></td><td><?= h(trim($user['First_Name'] . ' ' . ($user['Middle_Name'] ?? '') . ' ' . $user['Last_Name'])) ?></td><td><?= h(ucfirst(strtolower($user['User_Type']))) ?></td><td><?= h($user['Email']) ?></td><td><a class="button-link" href="?<?= h(http_build_query(['type' => $filter, 'q' => $search, 'user_id' => $user['User_ID']])) ?>">Manage</a></td></tr><?php endforeach; ?>
        <?php if (!$users): ?><tr><td colspan="5">No users match those filters.</td></tr><?php endif; ?>
        </tbody></table></div>
    </section>
</main>
<?php if ($selected): ?>
<dialog id="user-dialog" class="management-dialog">
    <div class="dialog-header"><h2><?= h($selected['First_Name'] . ' ' . $selected['Last_Name']) ?> (ID <?= h($selectedId) ?>)</h2><a class="button-link secondary" href="users.php?<?= h(http_build_query(['type' => $filter, 'q' => $search])) ?>">Close</a></div>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="update_user"><input type="hidden" name="user_id" value="<?= h($selectedId) ?>"><input type="hidden" name="return_user_id" value="<?= h($selectedId) ?>">
        <h3>Account information</h3><div class="form-grid">
            <label>First name<input name="first_name" maxlength="50" value="<?= h($selected['First_Name']) ?>" required></label><label>Middle name<input name="middle_name" maxlength="50" value="<?= h($selected['Middle_Name']) ?>"></label>
            <label>Last name<input name="last_name" maxlength="50" value="<?= h($selected['Last_Name']) ?>" required></label><label>Email<input type="email" name="email" maxlength="127" value="<?= h($selected['Email']) ?>" required></label>
            <label>New password (leave blank to keep current)<input type="password" name="password" autocomplete="new-password"></label><label>Street number<input name="street_no" maxlength="10" value="<?= h($selected['Street_No']) ?>"></label>
            <label>Street name<input name="street_name" maxlength="100" value="<?= h($selected['Street_Name']) ?>"></label><label>City<input name="city" maxlength="50" value="<?= h($selected['City']) ?>"></label>
            <label>State<input name="state" maxlength="50" value="<?= h($selected['State']) ?>"></label><label>Country<input name="country" maxlength="50" value="<?= h($selected['Country']) ?>"></label><label>Zip code<input name="zip_code" maxlength="5" value="<?= h($selected['Zip_Code']) ?>"></label>
        </div>
        <?php if ($selected['Student_ID']): ?>
        <h3>Student details</h3><div class="form-grid">
            <label>Enrollment type<select name="student_type" required><?php foreach (['Full-Time','Part-Time'] as $option): ?><option <?= $selected['Student_Type'] === $option ? 'selected' : '' ?>><?= h($option) ?></option><?php endforeach; ?></select></label>
            <label>Status<input name="student_status" maxlength="30" value="<?= h($selected['Student_Status']) ?>" required></label>
            <label>Student level<select name="student_level" id="student-level" required><option value="Undergraduate" <?= $selected['Graduate_Year'] === null ? 'selected' : '' ?>>Undergraduate</option><option value="Graduate" <?= $selected['Graduate_Year'] !== null ? 'selected' : '' ?>>Graduate</option></select></label>
        </div>
        <div class="form-grid" id="undergraduate-fields" <?= $selected['Graduate_Year'] !== null ? 'hidden' : '' ?>>
            <label>Undergraduate year<select name="undergraduate_year" id="undergraduate-year" <?= $selected['Graduate_Year'] === null ? 'required' : '' ?>><?php foreach (['Freshman','Sophomore','Junior','Senior'] as $option): ?><option <?= $selected['Undergraduate_Year'] === $option ? 'selected' : '' ?>><?= h($option) ?></option><?php endforeach; ?></select></label>
        </div>
        <div class="form-grid" id="graduate-fields" <?= $selected['Graduate_Year'] === null ? 'hidden' : '' ?>>
            <label>Graduate year<input type="number" name="graduate_year" id="graduate-year" min="1" max="127" value="<?= h($selected['Graduate_Year'] ?? 1) ?>" <?= $selected['Graduate_Year'] !== null ? 'required' : '' ?>></label>
            <label>Graduate program<input name="program_type" id="graduate-program" maxlength="15" value="<?= h($selected['Program_Type'] ?? '') ?>" <?= $selected['Graduate_Year'] !== null ? 'required' : '' ?>></label>
        </div>
        <?php else: ?>
        <h3>Faculty details</h3><div class="form-grid">
            <label>Employment type<select name="faculty_type" required><?php foreach (['Full-Time','Part-Time'] as $option): ?><option <?= $selected['Faculty_Type'] === $option ? 'selected' : '' ?>><?= h($option) ?></option><?php endforeach; ?></select></label>
            <label>Rank<select name="faculty_rank"><option value="">Not specified</option><?php foreach (['Instructor','Assistant Professor','Associate Professor','Full Professor'] as $option): ?><option <?= $selected['Faculty_Rank'] === $option ? 'selected' : '' ?>><?= h($option) ?></option><?php endforeach; ?></select></label>
            <label>Specialty<input name="specialty" maxlength="40" value="<?= h($selected['Specialty']) ?>"></label>
            <label>Office<select name="office_id"><option value="">Not assigned</option><?php foreach ($officeOptions as $office): ?><option value="<?= h($office['Office_ID']) ?>" <?= (int)$selected['Office_ID'] === (int)$office['Office_ID'] ? 'selected' : '' ?>><?= h($office['Bldg_Name'] . ' ' . $office['Room_No']) ?></option><?php endforeach; ?></select></label>
        </div>
        <?php endif; ?><button class="btn-submit">Save user details</button>
    </form>

    <?php if ($selected['Student_ID']): ?>
    <section class="dialog-section">
        <a class="button-link" href="../dashboard/unofficial_transcript.php?view_transcript=<?= h($selectedId) ?>" target="_blank" rel="noopener">View unofficial transcript</a>
    </section>
    <section class="dialog-section"><h3>Advisors</h3>
        <?php foreach ($advisors as $advisor): ?><div class="management-row"><span><?= h($advisor['First_Name'] . ' ' . $advisor['Last_Name']) ?> (ID <?= h($advisor['Faculty_ID']) ?>)</span><form method="post"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="remove_advisor"><input type="hidden" name="student_id" value="<?= h($selectedId) ?>"><input type="hidden" name="faculty_id" value="<?= h($advisor['Faculty_ID']) ?>"><input type="hidden" name="return_user_id" value="<?= h($selectedId) ?>"><button class="button-link danger">Remove</button></form></div><?php endforeach; ?>
        <form method="post" class="inline-form"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="assign_advisor"><input type="hidden" name="student_id" value="<?= h($selectedId) ?>"><input type="hidden" name="return_user_id" value="<?= h($selectedId) ?>"><label>Assign faculty advisor<select name="faculty_id" required><option value="">Choose faculty</option><?php foreach ($facultyList as $faculty): ?><option value="<?= h($faculty['Faculty_ID']) ?>"><?= h($faculty['Last_Name'] . ', ' . $faculty['First_Name'] . ' (ID ' . $faculty['Faculty_ID'] . ')') ?></option><?php endforeach; ?></select></label><button class="btn-submit">Assign</button></form>
    </section>
    <section class="dialog-section"><h3>Holds</h3>
        <?php foreach ($holds as $hold): ?><div class="management-row"><span><?= h($hold['Hold_Type']) ?> - <?= h($hold['Hold_Description']) ?> (<?= h($hold['Date_Given']) ?>)</span><form method="post"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="remove_hold"><input type="hidden" name="student_hold_id" value="<?= h($hold['Student_Hold_ID']) ?>"><input type="hidden" name="return_user_id" value="<?= h($selectedId) ?>"><button class="button-link danger">Remove</button></form></div><?php endforeach; ?>
        <form method="post" class="inline-form"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="add_hold"><input type="hidden" name="student_id" value="<?= h($selectedId) ?>"><input type="hidden" name="return_user_id" value="<?= h($selectedId) ?>"><label>Add hold<select name="hold_id" required><option value="">Choose hold</option><?php foreach ($holdTypes as $type): ?><option value="<?= h($type['Hold_Type_ID']) ?>"><?= h($type['Hold_Type']) ?></option><?php endforeach; ?></select></label><button class="btn-submit">Add hold</button></form>
    </section>
    <?php else: ?>
    <section class="dialog-section"><h3>Advisees (maximum 15)</h3>
        <?php foreach ($advisees as $advisee): ?><div class="management-row"><span><?= h($advisee['First_Name'] . ' ' . $advisee['Last_Name']) ?> (ID <?= h($advisee['Student_ID']) ?>)</span><form method="post"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="remove_advisor"><input type="hidden" name="student_id" value="<?= h($advisee['Student_ID']) ?>"><input type="hidden" name="faculty_id" value="<?= h($selectedId) ?>"><input type="hidden" name="return_user_id" value="<?= h($selectedId) ?>"><button class="button-link danger">Remove</button></form></div><?php endforeach; ?>
        <form method="post" class="inline-form"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="assign_advisor"><input type="hidden" name="faculty_id" value="<?= h($selectedId) ?>"><input type="hidden" name="return_user_id" value="<?= h($selectedId) ?>"><label>Assign student by ID<input type="number" name="student_id" min="1" required></label><button class="btn-submit">Assign</button></form>
    </section>
    <?php endif; ?>
    <form method="post" class="dialog-section delete-form" onsubmit="return confirm('Delete this account and its dependent records? This cannot be undone.');"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="delete_user"><input type="hidden" name="user_id" value="<?= h($selectedId) ?>"><button class="button-link danger">Delete user</button><p>Faculty with course sections or department chair duties must be reassigned before deletion.</p></form>
</dialog>
<script>document.getElementById('user-dialog').showModal();</script>
<?php endif; ?>
<script>
const studentLevel = document.getElementById('student-level');
if (studentLevel) {
    const undergraduateFields = document.getElementById('undergraduate-fields');
    const graduateFields = document.getElementById('graduate-fields');
    const undergraduateYear = document.getElementById('undergraduate-year');
    const graduateYear = document.getElementById('graduate-year');
    const graduateProgram = document.getElementById('graduate-program');
    const syncStudentLevelFields = () => {
        const isGraduate = studentLevel.value === 'Graduate';
        undergraduateFields.hidden = isGraduate;
        graduateFields.hidden = !isGraduate;
        undergraduateYear.required = !isGraduate;
        graduateYear.required = isGraduate;
        graduateProgram.required = isGraduate;
    };
    studentLevel.addEventListener('change', syncStudentLevelFields);
    syncStudentLevelFields();
}
</script>
</body>
</html>