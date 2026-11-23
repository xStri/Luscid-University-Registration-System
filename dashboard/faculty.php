<!-- TODO

* Implement a dashboard (similar to student.php) for a Faculty user, with the following use cases: 
    - See a list of currently assigned course sections
        - When clicking a course section, display its roster (list of student users that are associated with that course's CRN)
        - Record grades for students from the roster screen
    - See a list of advisees (list of students that the currently logged in faculty is advising.)

Preserve sidebar that is present in student.php, but change / only keep the links that are relevant to a faculty user.

-->


<!-- OUTLINE

* Display schedule of course-sections for the currently logged in faculty (reuse code for student schedule)
* Display the list of advisees below it.

* Create COURSE_DETAILS.PHP - When a course section is clicked, a separate "course details" page should be shown and populated with THE BELOW OUTLINE:

    **"Course Roster" Section**
    ---
        - shows a list of students enrolled in the course (Student ID, First Name, Last Name, Email, Grade)
        - on student click, show a small popup/dropdown menu containing the following options:
            - "Change Grade" button that brings up a modal to change the student's grade when clicked (updates "Grade" column in Enrollment table)
            - "View Transcript" button that opens a new tab to the student's transcript page (unofficial_transcript.php?view_transcript=STUDENT_ID)

    **"Attendance" Section**
    ---
        - generates a list of "attendance slots" [date + time slot] that can be clicked
        - on click, display an attendance marking sheet

-->
