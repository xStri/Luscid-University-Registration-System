<?php
session_start();
require_once __DIR__ . '/../db.php';

if (!isset($_SESSION['logged_in'], $_SESSION['user_id']) || $_SESSION['logged_in'] !== true) {
    header('Location: ../account/login.php');
    exit;
}

$userID = filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT);
if ($userID === false || $userID === null || $userID <= 0) {
    http_response_code(403);
    exit('Access denied.');
}
$studentCheck = $pdo->prepare('SELECT Student_ID FROM Student WHERE Student_ID=:student_id');
$studentCheck->execute([':student_id' => $userID]);
if (!$studentCheck->fetchColumn()) {
    header('Location: redirect.php');
    exit;
}
$userID = (int)$userID;

function studentEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['student_major_csrf'])) {
    $_SESSION['student_major_csrf'] = bin2hex(random_bytes(32));
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $majorFlash = '';
    $token = $_POST['csrf_token'] ?? null;
    $selectedMajors = $_POST['major_ids'] ?? [];

    if (!is_string($token) || !hash_equals($_SESSION['student_major_csrf'], $token)) {
        $majorFlash = 'Your request could not be verified. Please reload the page and try again.';
    } elseif (($_POST['action'] ?? '') !== 'update_majors' || !is_array($selectedMajors)) {
        $majorFlash = 'The major selection is invalid.';
    } else {
        $majorIds = [];
        foreach ($selectedMajors as $value) {
            if (!is_string($value) && !is_int($value)) {
                $majorFlash = 'The major selection contains an invalid entry.';
                break;
            }
            $majorId = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($majorId === false) {
                $majorFlash = 'The major selection contains an invalid entry.';
                break;
            }
            $majorIds[] = (int)$majorId;
        }
        $majorIds = array_values(array_unique($majorIds));

        if ($majorFlash === '' && !$majorIds) {
            $majorFlash = 'Select at least one major.';
        }
        if ($majorFlash === '') {
            $placeholders = implode(',', array_fill(0, count($majorIds), '?'));
            $validMajorsStmt = $pdo->prepare("SELECT COUNT(*) FROM Major WHERE Major_ID IN ($placeholders)");
            $validMajorsStmt->execute($majorIds);
            if ((int)$validMajorsStmt->fetchColumn() !== count($majorIds)) {
                $majorFlash = 'One or more selected majors are no longer available.';
            } else {
                $pdo->beginTransaction();
                $studentLock = $pdo->prepare('SELECT Student_ID FROM Student WHERE Student_ID=? FOR UPDATE');
                $studentLock->execute([$userID]);
                if (!$studentLock->fetchColumn()) {
                    $pdo->rollBack();
                    $majorFlash = 'The student account could not be found.';
                } else {
                    $studentMinorsLock = $pdo->prepare(
                        "SELECT Major_ID FROM Student_Major
                         WHERE Student_ID=? AND Program_Type='Minor' FOR UPDATE"
                    );
                    $studentMinorsLock->execute([$userID]);
                    $minorIds = array_map('intval', $studentMinorsLock->fetchAll(PDO::FETCH_COLUMN));
                    $maxMajorCount = count($minorIds) === 0 ? 2 : 1;
                    if (count($minorIds) > 1) {
                        $pdo->rollBack();
                        $majorFlash = 'Your account has multiple minors. Contact an administrator to correct your program declarations before changing majors.';
                    } elseif (array_intersect($majorIds, $minorIds)) {
                        $pdo->rollBack();
                        $majorFlash = 'An existing minor cannot also be selected as a major.';
                    } elseif (count($majorIds) > $maxMajorCount) {
                        $pdo->rollBack();
                        $majorFlash = count($minorIds) === 1
                            ? 'With one minor, you may declare no more than one major.'
                            : 'You may declare no more than two majors.';
                    } else {
                        $deleteParams = array_merge([$userID], $majorIds);
                        $deleteStmt = $pdo->prepare(
                            "DELETE FROM Student_Major
                             WHERE Student_ID=? AND Program_Type='Major' AND Major_ID NOT IN ($placeholders)"
                        );
                        $deleteStmt->execute($deleteParams);
                        $saveMajorStmt = $pdo->prepare(
                            "INSERT INTO Student_Major (Student_ID,Major_ID,Program_Type)
                             VALUES (?,?,'Major')
                             ON DUPLICATE KEY UPDATE Program_Type='Major'"
                        );
                        foreach ($majorIds as $majorId) {
                            $saveMajorStmt->execute([$userID, $majorId]);
                        }
                        $pdo->commit();
                        $majorFlash = 'Your major selection has been updated.';
                    }
                }
            }
        }
    }

    $_SESSION['student_major_flash'] = $majorFlash;
    header('Location: student.php#major-program');
    exit;
}

// Fetch Student User Details
$userStmt = $pdo->prepare("SELECT First_Name, Last_Name FROM User WHERE User_ID = :user_id");
$userStmt->execute([':user_id' => $userID]);
$user = $userStmt->fetch();

if (!$user) {
    echo "User profile not found.";
    exit;
}

$majorFlash = $_SESSION['student_major_flash'] ?? '';
unset($_SESSION['student_major_flash']);

$majorOptions = $pdo->query(
    'SELECT m.Major_ID,m.Major_Name,d.Dept_Name
     FROM Major m JOIN Department d ON d.Dept_ID=m.Dept_ID
     ORDER BY d.Dept_Name,m.Major_Name'
)->fetchAll();
$studentMajorsStmt = $pdo->prepare(
    "SELECT sm.Major_ID,m.Major_Name,d.Dept_Name
     FROM Student_Major sm
     JOIN Major m ON m.Major_ID=sm.Major_ID
     JOIN Department d ON d.Dept_ID=m.Dept_ID
     WHERE sm.Student_ID=:student_id AND sm.Program_Type='Major'
     ORDER BY d.Dept_Name,m.Major_Name"
);
$studentMajorsStmt->execute([':student_id' => $userID]);
$studentMajors = $studentMajorsStmt->fetchAll();
$declaredMajorIds = array_fill_keys(array_column($studentMajors, 'Major_ID'), true);

$studentMinorsStmt = $pdo->prepare(
    "SELECT sm.Major_ID,m.Major_Name,d.Dept_Name
     FROM Student_Major sm
     JOIN Major m ON m.Major_ID=sm.Major_ID
     JOIN Department d ON d.Dept_ID=m.Dept_ID
     WHERE sm.Student_ID=:student_id AND sm.Program_Type='Minor'
     ORDER BY d.Dept_Name,m.Major_Name"
);
$studentMinorsStmt->execute([':student_id' => $userID]);
$studentMinors = $studentMinorsStmt->fetchAll();
$minorCount = count($studentMinors);
$maxMajorCount = $minorCount === 0 ? 2 : ($minorCount === 1 ? 1 : 0);
$minorMajorIds = array_fill_keys(array_map('intval', array_column($studentMinors, 'Major_ID')), true);
$majorOptions = array_values(array_filter(
    $majorOptions,
    static function ($major) use ($minorMajorIds) {
        return !isset($minorMajorIds[(int)$major['Major_ID']]);
    }
));

$advisorsStmt = $pdo->prepare(
    'SELECT f.Faculty_ID,u.First_Name,u.Last_Name,l.Email,b.Bldg_Name,r.Room_No
     FROM Advisor a
     JOIN Faculty f ON f.Faculty_ID=a.Faculty_ID
     JOIN User u ON u.User_ID=f.Faculty_ID
     LEFT JOIN Login l ON l.User_ID=f.Faculty_ID
     LEFT JOIN Room r ON r.Room_ID=f.Office_ID
     LEFT JOIN Building b ON b.Bldg_ID=r.Bldg_ID
     WHERE a.Student_ID=:student_id
     ORDER BY u.Last_Name,u.First_Name'
);
$advisorsStmt->execute([':student_id' => $userID]);
$advisors = $advisorsStmt->fetchAll();

$studentHoldsStmt = $pdo->prepare(
    'SELECT ht.Hold_Type,ht.Hold_Description,sh.Date_Given
     FROM Student_Hold sh
     JOIN Hold_Type ht ON ht.Hold_Type_ID=sh.Hold_ID
     WHERE sh.Student_ID=:student_id
     ORDER BY sh.Date_Given DESC,ht.Hold_Type'
);
$studentHoldsStmt->execute([':student_id' => $userID]);
$studentHolds = $studentHoldsStmt->fetchAll();

$waitlistStmt = $pdo->prepare(
    'SELECT w.CRN,w.Joined_At,cs.Section_No,c.Course_Name,s.Semester_Name,s.Year,
        d.Dept_Name,
        (SELECT GROUP_CONCAT(day.Week_Day ORDER BY day.Day_ID SEPARATOR ", ")
         FROM Time_Slot_Day tsd JOIN Day day ON day.Day_ID=tsd.Day_ID
         WHERE tsd.Time_Slot_ID=cs.Time_Slot_ID) AS Meeting_Days,
        (SELECT GROUP_CONCAT(CONCAT(DATE_FORMAT(period.Start_Time,"%h:%i %p")," - ",DATE_FORMAT(period.End_Time,"%h:%i %p"))
                ORDER BY period.Start_Time SEPARATOR ", ")
         FROM Time_Slot_Period tsp JOIN Period period ON period.Period_ID=tsp.Period_ID
         WHERE tsp.Time_Slot_ID=cs.Time_Slot_ID) AS Meeting_Periods
     FROM Waitlist w
     JOIN Course_Section cs ON cs.CRN=w.CRN
     JOIN Course c ON c.Course_ID=cs.Course_ID
     JOIN Department d ON d.Dept_ID=c.Dept_ID
     JOIN Semester s ON s.Semester_ID=cs.Semester_ID
     WHERE w.Student_ID=:student_id
     ORDER BY s.Start_Date DESC,w.Joined_At'
);
$waitlistStmt->execute([':student_id' => $userID]);
$waitlistedCourses = $waitlistStmt->fetchAll();

// Helper function to query courses based on semester timeline
function getCoursesBySemesterTimeline($pdo, $studentID, $timelineCondition) {
    $sql = "SELECT 
                cs.CRN,
                cs.Section_No,
                c.Course_Name,
            c.Course_Description,
                c.Course_Credits,
            c.Course_Type,
                iu.First_Name AS Inst_First,
                iu.Last_Name AS Inst_Last,
            il.Email AS Instructor_Email,
                r.Room_No,
                r.Room_Type,
            b.Bldg_Name,
                s.Semester_Name,
                s.Year,
                (
                    SELECT GROUP_CONCAT(d.Week_Day ORDER BY d.Day_ID SEPARATOR ', ')
                    FROM Time_Slot_Day tsd
                    JOIN Day d ON tsd.Day_ID = d.Day_ID
                    WHERE tsd.Time_Slot_ID = cs.Time_Slot_ID
                ) AS Meeting_Days,
                (
                    SELECT GROUP_CONCAT(
                        CONCAT(
                            DATE_FORMAT(p.Start_Time, '%h:%i %p'),
                            ' - ',
                            DATE_FORMAT(p.End_Time, '%h:%i %p')
                        )
                        ORDER BY p.Start_Time SEPARATOR ', '
                    )
                    FROM Time_Slot_Period tsp
                    JOIN Period p ON tsp.Period_ID = p.Period_ID
                    WHERE tsp.Time_Slot_ID = cs.Time_Slot_ID
                ) AS Meeting_Periods,
                (
                    SELECT GROUP_CONCAT(
                        CONCAT(prerequisite.Course_Name, ' (minimum ', p.Minimum_Grade, ')')
                        ORDER BY prerequisite.Course_Name SEPARATOR '; '
                    )
                    FROM Prerequisite p
                    JOIN Course prerequisite ON prerequisite.Course_ID=p.Prereq_ID
                    WHERE p.Course_ID=c.Course_ID
                ) AS Prerequisites
            FROM Enrollment e
            JOIN Course_Section cs ON e.CRN = cs.CRN
            JOIN Course c ON cs.Course_ID = c.Course_ID
            JOIN User iu ON cs.Instructor_ID = iu.User_ID
            JOIN Login il ON il.User_ID=iu.User_ID
            JOIN Room r ON cs.Lecture_ID = r.Room_ID
            JOIN Building b ON b.Bldg_ID=r.Bldg_ID
            JOIN Semester s ON cs.Semester_ID = s.Semester_ID
            WHERE e.Student_ID = :student_id AND $timelineCondition
            ORDER BY s.Start_Date DESC, c.Course_Name ASC";
            
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':student_id' => $studentID]);
    return $stmt->fetchAll();
}

$currentCourses = getCoursesBySemesterTimeline($pdo, $userID, "CURRENT_DATE() BETWEEN s.Start_Date AND s.End_Date");
$pastCourses    = getCoursesBySemesterTimeline($pdo, $userID, "s.End_Date < CURRENT_DATE()");
$nextCourses    = getCoursesBySemesterTimeline($pdo, $userID, "s.Start_Date > CURRENT_DATE()");

function renderCourseTable($courses) {
    if (empty($courses)) {
        echo "<p>No course registrations found for this period.</p>";
        return;
    }
    ?>
    <table>
        <thead>
            <tr>
                <th>CRN</th>
                <th>Section No.</th>
                <th>Course Name</th>
                <th>Course Credits</th>
                <th>Instructor</th>
                <th>Room No.</th>
                <th>Room Type</th>
                <th>Meeting Times</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($courses as $course): ?>
                <tr>
                    <td><?= studentEscape(str_pad((string)$course['CRN'], 5, '0', STR_PAD_LEFT)) ?></td>
                    <td><?= studentEscape($course['Section_No']) ?></td>
                    <td>
                        <button
                            type="button"
                            class="schedule-course-trigger"
                            aria-haspopup="dialog"
                            aria-controls="schedule-course-modal-<?= studentEscape($course['CRN']) ?>"
                            aria-label="View details for <?= studentEscape($course['Course_Name']) ?>"
                        ><?= studentEscape($course['Course_Name']) ?></button>
                    </td>
                    <td><?= studentEscape($course['Course_Credits']) ?></td>
                    <td><?= studentEscape($course['Inst_Last'] . ', ' . $course['Inst_First']) ?></td>
                    <td><?= studentEscape($course['Room_No']) ?></td>
                    <td><?= studentEscape($course['Room_Type']) ?></td>
                    <td><?= studentEscape(trim(($course['Meeting_Days'] ?? '') . ' ' . ($course['Meeting_Periods'] ?? '')) ?: 'TBA') ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php

    foreach ($courses as $course):
        $meetingDays = [];
        foreach (explode(', ', (string)$course['Meeting_Days']) as $day) {
            if ($day !== '') {
                $meetingDays[] = substr($day, 0, 3);
            }
        }
        $meetingTimes = $meetingDays && $course['Meeting_Periods']
            ? implode('/', $meetingDays) . ' ' . $course['Meeting_Periods']
            : 'TBA';
    ?>
        <dialog
            id="schedule-course-modal-<?= studentEscape($course['CRN']) ?>"
            class="schedule-course-modal"
            aria-labelledby="schedule-course-modal-title-<?= studentEscape($course['CRN']) ?>"
        >
            <div class="schedule-modal-header">
                <h2 id="schedule-course-modal-title-<?= studentEscape($course['CRN']) ?>"><?= studentEscape($course['Course_Name']) ?></h2>
                <button class="schedule-modal-close" type="button" aria-label="Close course details">&times;</button>
            </div>
            <div class="schedule-modal-content">
                <p><?= studentEscape($course['Course_Description'] ?: 'No course description is available.') ?></p>
                <p><strong>Instructor:</strong> <?= studentEscape($course['Inst_First'] . ' ' . $course['Inst_Last']) ?></p>
                <p><strong>Instructor email:</strong> <?= studentEscape($course['Instructor_Email']) ?></p>
                <p><strong>Prerequisites:</strong> <?= studentEscape($course['Prerequisites'] ?: 'None') ?></p>
                <p><strong>Level:</strong> <?= studentEscape($course['Course_Type']) ?>; <strong>Credits:</strong> <?= studentEscape($course['Course_Credits']) ?></p>
                <p><strong>Location:</strong> <?= studentEscape($course['Bldg_Name'] . ' ' . $course['Room_No']) ?> (<?= studentEscape($course['Room_Type']) ?>)</p>
                <p><strong>Meeting times:</strong> <?= studentEscape($meetingTimes) ?></p>
            </div>
        </dialog>
    <?php endforeach;
}
?>
<!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <title>Student Dashboard</title>
        <link rel="stylesheet" href="dashboard.css">
        <link rel="stylesheet" href="../styles.css">
    </head>
    <body>
        <header class="banner">
            <div class="logo">Luscid University Portal</div>
            <nav class="menu">
                <a href="../account/logout.php">Log Out</a>
            </nav>
        </header>
        <div class="dashboard-container">
            <!-- Sidebar Navigation -->
            <aside class="sidebar">
                <h2>Student Menu</h2>
                <nav>
                    <ul>
                        <li><a href="account_settings.php">Account Settings</a></li>
                        <li><a href="unofficial_transcript.php?view_transcript=<?= htmlspecialchars((string) $userID, ENT_QUOTES, 'UTF-8') ?>">View Unofficial Transcript</a></li>
                        <li><a href="degree_audit.php?view_audit=<?= htmlspecialchars((string) $userID, ENT_QUOTES, 'UTF-8') ?>">View Degree Audit</a></li>
                        <li><a href="../catalog/course_search.php">Register for Classes</a></li>
                        <li><a href="#holds">Holds</a></li>
                    </ul>
                </nav>
            </aside>

            <!-- Main Content Area -->
            <main class="main-content">
                <h1 class="welcome-header">Welcome, <?= studentEscape($user['First_Name']) ?> <?= studentEscape($user['Last_Name']) ?></h1>

                <section class="student-dashboard-panel">
                    <h2 class="section-title">Assigned Advisors</h2>
                    <?php if (!$advisors): ?>
                        <p class="student-empty">No advisors are currently assigned.</p>
                    <?php else: ?>
                        <div class="advisor-cards">
                            <?php foreach ($advisors as $advisor): ?>
                                <?php $office = trim(($advisor['Bldg_Name'] ?? '') . ' ' . ($advisor['Room_No'] ?? '')); ?>
                                <article class="advisor-card">
                                    <h3><?= studentEscape($advisor['First_Name'] . ' ' . $advisor['Last_Name']) ?></h3>
                                    <?php if (!empty($advisor['Email'])): ?>
                                        <p><strong>Email:</strong> <a href="mailto:<?= studentEscape($advisor['Email']) ?>"><?= studentEscape($advisor['Email']) ?></a></p>
                                    <?php else: ?>
                                        <p><strong>Email:</strong> Not available</p>
                                    <?php endif; ?>
                                    <p><strong>Office:</strong> <?= studentEscape($office ?: 'Not available') ?></p>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

                <section id="holds" class="student-dashboard-panel">
                    <h2 class="section-title">Holds</h2>
                    <?php if (!$studentHolds): ?>
                        <p class="student-empty">There are no holds on your account.</p>
                    <?php else: ?>
                        <div class="student-table-wrap">
                            <table>
                                <thead>
                                    <tr><th>Hold</th><th>Description</th><th>Date Added</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($studentHolds as $hold): ?>
                                        <tr>
                                            <td><?= studentEscape($hold['Hold_Type']) ?></td>
                                            <td><?= studentEscape($hold['Hold_Description'] ?: 'No description available.') ?></td>
                                            <td>
                                                <?= studentEscape(
                                                    $hold['Date_Given']
                                                        ? date('M j, Y', strtotime($hold['Date_Given']))
                                                        : 'Not recorded'
                                                ) ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>

                <h2 class="section-title">Current Schedule</h2>
                <?php renderCourseTable($currentCourses); ?>

                <h2 class="section-title">Past Courses</h2>
                <?php renderCourseTable($pastCourses); ?>

                <h2 class="section-title">Courses for Next Semester</h2>
                <?php renderCourseTable($nextCourses); ?>

                <section class="student-dashboard-panel">
                    <h2 class="section-title">Waitlisted Sections</h2>
                    <?php if (!$waitlistedCourses): ?>
                        <p class="student-empty">You are not currently on any course waitlists.</p>
                    <?php else: ?>
                        <div class="student-table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>CRN</th>
                                        <th>Course</th>
                                        <th>Section</th>
                                        <th>Department</th>
                                        <th>Semester</th>
                                        <th>Meeting Times</th>
                                        <th>Joined</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($waitlistedCourses as $course): ?>
                                        <?php
                                            $days = [];
                                            foreach (explode(', ', (string)$course['Meeting_Days']) as $day) {
                                                if ($day !== '') {
                                                    $days[] = substr($day, 0, 3);
                                                }
                                            }
                                            $meetingTimes = $days && $course['Meeting_Periods']
                                                ? implode('/', $days) . ' ' . $course['Meeting_Periods']
                                                : 'TBA';
                                        ?>
                                        <tr>
                                            <td><?= studentEscape(str_pad((string)$course['CRN'], 5, '0', STR_PAD_LEFT)) ?></td>
                                            <td><?= studentEscape($course['Course_Name']) ?></td>
                                            <td><?= studentEscape($course['Section_No']) ?></td>
                                            <td><?= studentEscape($course['Dept_Name']) ?></td>
                                            <td><?= studentEscape($course['Semester_Name'] . ' ' . $course['Year']) ?></td>
                                            <td><?= studentEscape($meetingTimes) ?></td>
                                            <td><?= studentEscape(date('M j, Y', strtotime($course['Joined_At']))) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>

                <section id="major-program" class="student-dashboard-panel">
                    <h2 class="section-title">Declare or Change Major</h2>
                    <?php if ($minorCount === 1): ?>
                        <p>You have one minor, so you may declare up to one major.</p>
                    <?php elseif ($minorCount === 0): ?>
                        <p>You may declare up to two majors or one major and one minor.</p>
                    <?php endif; ?>
                    <?php if ($majorFlash !== ''): ?>
                        <p class="student-flash" role="status"><?= studentEscape($majorFlash) ?></p>
                    <?php endif; ?>
                    <?php if ($minorCount > 1): ?>
                        <p class="student-empty">Major declarations cannot be changed while multiple minors are on your account.</p>
                    <?php elseif (!$majorOptions): ?>
                        <p class="student-empty">No majors are currently available to declare.</p>
                    <?php else: ?>
                        <form
                            method="POST"
                            action="student.php#major-program"
                            class="major-selection-form"
                            data-max-majors="<?= studentEscape($maxMajorCount) ?>"
                        >
                            <input type="hidden" name="csrf_token" value="<?= studentEscape($_SESSION['student_major_csrf']) ?>">
                            <input type="hidden" name="action" value="update_majors">
                            <fieldset>
                                <legend>Available majors</legend>
                                <div class="major-options">
                                    <?php foreach ($majorOptions as $major): ?>
                                        <label class="major-option">
                                            <input
                                                type="checkbox"
                                                name="major_ids[]"
                                                value="<?= studentEscape($major['Major_ID']) ?>"
                                                <?= isset($declaredMajorIds[$major['Major_ID']]) ? 'checked' : '' ?>
                                            >
                                            <span>
                                                <strong><?= studentEscape($major['Major_Name']) ?></strong>
                                                <small><?= studentEscape($major['Dept_Name']) ?></small>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </fieldset>
                            <p id="major-selection-limit" class="student-empty" role="status">
                                Select no more than <?= studentEscape($maxMajorCount) ?> major<?= $maxMajorCount === 1 ? '' : 's' ?>.
                            </p>
                            <button type="submit" class="btn-submit">Save Majors</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($studentMinors): ?>
                        <p class="student-current-minors">
                            <strong>Current minors:</strong>
                            <?= studentEscape(implode(', ', array_map(function ($minor) {
                                return $minor['Major_Name'];
                            }, $studentMinors))) ?>
                        </p>
                    <?php endif; ?>
                </section>
            </main>
        </div>
        <script>
            var majorSelectionForm = document.querySelector('.major-selection-form');
            if (majorSelectionForm) {
                var maxMajorCount = Number(majorSelectionForm.dataset.maxMajors);
                var majorCheckboxes = majorSelectionForm.querySelectorAll('input[name="major_ids[]"]');
                var majorSelectionLimit = document.getElementById('major-selection-limit');
                var updateMajorSelection = function () {
                    var selectedCount = Array.prototype.filter.call(majorCheckboxes, function (checkbox) {
                        return checkbox.checked;
                    }).length;
                    majorCheckboxes.forEach(function (checkbox) {
                        checkbox.disabled = !checkbox.checked && selectedCount >= maxMajorCount;
                    });
                    if (majorSelectionLimit) {
                        majorSelectionLimit.textContent = selectedCount + ' of ' + maxMajorCount + ' major selections used.';
                    }
                };
                majorCheckboxes.forEach(function (checkbox) {
                    checkbox.addEventListener('change', updateMajorSelection);
                });
                updateMajorSelection();
            }

            document.querySelectorAll('.schedule-course-trigger').forEach(function (button) {
                button.addEventListener('click', function () {
                    var dialog = document.getElementById(button.getAttribute('aria-controls'));
                    if (dialog) {
                        dialog.showModal();
                    }
                });
            });

            document.querySelectorAll('.schedule-course-modal').forEach(function (dialog) {
                dialog.querySelector('.schedule-modal-close').addEventListener('click', function () {
                    dialog.close();
                });
                dialog.addEventListener('click', function (event) {
                    if (event.target === dialog) {
                        dialog.close();
                    }
                });
            });
        </script>
    </body>
</html>