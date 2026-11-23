<!-- Intended for use by student and faculty -->

<!-- TODO

    Features to add:
        - Display a "meeting times" column in the course search results table (e.g., "MWF 10:00-10:50")
        - On course click, show more details (instructor email, course description, etc.)
            - Check currently logged in user. If logged in as a student, show a "Register" button if seats are available, or a "Join Waitlist" button if full.
              Verify that the student is not already registered and that there are no time conflicts before allowing registration.
              Verify that the student has met all prerequisites and major requirements for the course before allowing registration.
              Display reason for preventing registration if any of the above checks fail. List any courses that are causing the issue.
        - Default to filtering by the current semester when the page is first loaded (current semester can be determined using the current date)

-->

<?php
    require_once '../db.php';

    // 1. Fetch dropdown options from the database
    $semesters = $pdo->query("
        SELECT Semester_ID, Semester_Name, Year 
        FROM Semester 
        ORDER BY Year DESC, FIELD(Semester_Name, 'Fall', 'Summer', 'Spring', 'Winter')
    ")->fetchAll();

    $departments = $pdo->query("
        SELECT Dept_ID, Dept_Name 
        FROM Department 
        ORDER BY Dept_Name ASC
    ")->fetchAll();

    // 2. Capture and sanitize search parameters (using GET so search URLs are bookmarkable)
    $semesterId  = filter_input(INPUT_GET, 'semester_id', FILTER_VALIDATE_INT) ?: '';
    $deptId      = filter_input(INPUT_GET, 'dept_id', FILTER_VALIDATE_INT) ?: '';
    $crn         = filter_input(INPUT_GET, 'crn', FILTER_VALIDATE_INT) ?: '';
    $courseName  = trim($_GET['course_name'] ?? '');
    $courseType  = $_GET['course_type'] ?? '';
    $openOnly    = isset($_GET['open_only']) ? true : false;

    // Validate ENUM against schema
    $allowedTypes = ['Undergraduate', 'Graduate'];
    if (!in_array($courseType, $allowedTypes, true)) {
        $courseType = '';
    }

    // 3. Build dynamic query
    $sql = "
        SELECT 
            cs.CRN,
            cs.Section_No,
            cs.Avail_Seats,
            c.Course_ID,
            c.Course_Name,
            c.Course_Description,
            c.Course_Credits,
            c.Course_Type,
            d.Dept_Name,
            s.Semester_Name,
            s.Year,
            CONCAT(u.First_Name, ' ', u.Last_Name) AS Instructor_Name,
            b.Bldg_Name,
            r.Room_No
        FROM Course_Section cs
        INNER JOIN Course c      ON cs.Course_ID = c.Course_ID
        INNER JOIN Department d  ON c.Dept_ID = d.Dept_ID
        INNER JOIN Semester s    ON cs.Semester_ID = s.Semester_ID
        INNER JOIN Faculty f     ON cs.Instructor_ID = f.Faculty_ID
        INNER JOIN User u        ON f.Faculty_ID = u.User_ID
        INNER JOIN Room r        ON cs.Lecture_ID = r.Room_ID
        INNER JOIN Building b    ON r.Bldg_ID = b.Bldg_ID
        WHERE 1=1
    ";

    $params = [];

    if ($semesterId !== '') {
        $sql .= " AND cs.Semester_ID = :semester_id";
        $params[':semester_id'] = $semesterId;
    }

    if ($deptId !== '') {
        $sql .= " AND c.Dept_ID = :dept_id";
        $params[':dept_id'] = $deptId;
    }

    if ($crn !== '') {
        $sql .= " AND cs.CRN = :crn";
        $params[':crn'] = $crn;
    }

    if ($courseName !== '') {
        $sql .= " AND (c.Course_Name LIKE :course_name OR c.Course_Description LIKE :course_desc)";
        $params[':course_name'] = '%' . $courseName . '%';
        $params[':course_desc'] = '%' . $courseName . '%';
    }

    if ($courseType !== '') {
        $sql .= " AND c.Course_Type = :course_type";
        $params[':course_type'] = $courseType;
    }

    if ($openOnly) {
        $sql .= " AND cs.Avail_Seats > 0";
    }

    $sql .= " ORDER BY s.Year DESC, d.Dept_Name ASC, c.Course_Name ASC, cs.Section_No ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $courses = $stmt->fetchAll();

    // Helper for safe HTML output
    function e($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
?>


<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="UTF-8">
        <title>Course Section Listing | Luscid University</title>
        <link rel="stylesheet" href="styles.css">
        <link rel="stylesheet" href="../styles.css">
    </head>

    <body>
        <header class="banner">
            <div class="logo">Luscid University Portal</div>
            <nav class="menu">
                <a href="../dashboard/redirect.php">Dashboard</a>
                <a href="../account/logout.php">Log Out</a>
            </nav>
        </header>

        <div class="container">
            <section class="search-card">
                <form method="GET" action="course_search.php" id="searchForm">
                    <div class="filter-grid">
                        <div class="form-group">
                            <label for="semester_id">Semester</label>
                            <select name="semester_id" id="semester_id">
                                <option value="">All Semesters</option>
                                <?php foreach ($semesters as $sem): ?>
                                    <option value="<?= e($sem['Semester_ID']) ?>" <?= $semesterId == $sem['Semester_ID'] ? 'selected' : '' ?>>
                                        <?= e($sem['Semester_Name'] . ' ' . $sem['Year']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="dept_id">Department</label>
                            <select name="dept_id" id="dept_id">
                                <option value="">All Departments</option>
                                <?php foreach ($departments as $dept): ?>
                                    <option value="<?= e($dept['Dept_ID']) ?>" <?= $deptId == $dept['Dept_ID'] ? 'selected' : '' ?>>
                                        <?= e($dept['Dept_Name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="crn">CRN</label>
                            <input type="number" name="crn" id="crn" placeholder="e.g. 1042" value="<?= e($crn) ?>">
                        </div>

                        <div class="form-group">
                            <label for="course_name">Course Name / Keyword</label>
                            <input type="text" name="course_name" id="course_name" placeholder="e.g. Database Systems" value="<?= e($courseName) ?>">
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
                <?php if (count($courses) > 0): ?>
                    <table>
                        <thead>
                            <tr>
                                <th>CRN</th>
                                <th>Course</th>
                                <th>Sec</th>
                                <th>Department</th>
                                <th>Semester</th>
                                <th>Level</th>
                                <th>Credits</th>
                                <th>Instructor</th>
                                <th>Location</th>
                                <th>Seats</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($courses as $row): ?>
                                <tr>
                                    <td><strong><?= e($row['CRN']) ?></strong></td>
                                    <td>
                                        <div class="course-title"><?= e($row['Course_Name']) ?></div>
                                        <?php if (!empty($row['Course_Description'])): ?>
                                            <div class="course-desc"><?= e($row['Course_Description']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($row['Section_No']) ?></td>
                                    <td><?= e($row['Dept_Name']) ?></td>
                                    <td><?= e($row['Semester_Name'] . ' ' . $row['Year']) ?></td>
                                    <td><?= e($row['Course_Type']) ?></td>
                                    <td><?= e($row['Course_Credits']) ?></td>
                                    <td><?= e($row['Instructor_Name']) ?></td>
                                    <td><?= e($row['Bldg_Name'] . ' ' . $row['Room_No']) ?></td>
                                    <td>
                                        <?php if ((int)$row['Avail_Seats'] > 0): ?>
                                            <span class="badge badge-open"><?= e($row['Avail_Seats']) ?> Open</span>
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
        </div>
    </body>
</html>