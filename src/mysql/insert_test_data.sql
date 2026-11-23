USE registration_system;

-- All sample accounts use the password: testpass123!
-- These lookup rows are also seeded by init_database.sql.
INSERT INTO Day (Week_Day)
SELECT 'Monday' WHERE NOT EXISTS (SELECT 1 FROM Day WHERE Week_Day='Monday');
INSERT INTO Day (Week_Day)
SELECT 'Tuesday' WHERE NOT EXISTS (SELECT 1 FROM Day WHERE Week_Day='Tuesday');
INSERT INTO Day (Week_Day)
SELECT 'Wednesday' WHERE NOT EXISTS (SELECT 1 FROM Day WHERE Week_Day='Wednesday');
INSERT INTO Day (Week_Day)
SELECT 'Thursday' WHERE NOT EXISTS (SELECT 1 FROM Day WHERE Week_Day='Thursday');
INSERT INTO Day (Week_Day)
SELECT 'Friday' WHERE NOT EXISTS (SELECT 1 FROM Day WHERE Week_Day='Friday');
INSERT INTO Day (Week_Day)
SELECT 'Saturday' WHERE NOT EXISTS (SELECT 1 FROM Day WHERE Week_Day='Saturday');

INSERT IGNORE INTO Hold_Type (Hold_Type, Hold_Description) VALUES
('Probation', 'Academic Probation'),
('Financial', 'Billing or Financial Aid issue'),
('Immunization', 'Immunization needs to be received'),
('Advising', 'Student needs advising');

INSERT INTO Building (Bldg_ID, Bldg_Name, Bldg_Usage) VALUES
(1, 'Luscid Hall', 'Administration and classrooms'),
(2, 'Science Center', 'Science classrooms and laboratories');

INSERT INTO Room (Room_ID, Bldg_ID, Room_No, Room_Type) VALUES
(1, 1, '101', 'Office'),
(2, 1, '102', 'Office'),
(3, 2, '103', 'Office'),
(4, 1, '201', 'Lecture'),
(5, 1, '202', 'Lab'),
(6, 2, '301', 'Lecture'),
(7, 2, '302', 'Lab');

INSERT INTO Office (Office_ID, Num_Desks) VALUES
(1, 2),
(2, 2),
(3, 1);

INSERT INTO Lecture (Lecture_ID, Avail_Seats) VALUES
(4, 30),
(6, 24);

INSERT INTO Lab (Lab_ID, Num_Workstations) VALUES
(5, 20),
(7, 18);

INSERT INTO User
    (User_ID, First_Name, Middle_Name, Last_Name, City, State, Country, Street_No, Street_Name, Zip_Code, User_Type)
VALUES
(1001, 'Ava', NULL, 'Chen', 'Luscid', 'CA', 'USA', '12', 'Oak Street', '90210', 'student'),
(1002, 'Noah', NULL, 'Patel', 'Luscid', 'CA', 'USA', '24', 'Pine Avenue', '90210', 'student'),
(1003, 'Mia', NULL, 'Rivera', 'Luscid', 'CA', 'USA', '36', 'Cedar Road', '90210', 'student'),
(2001, 'Riley', NULL, 'Adams', 'Luscid', 'CA', 'USA', '48', 'Maple Lane', '90210', 'admin'),
(2002, 'Casey', NULL, 'Brooks', 'Luscid', 'CA', 'USA', '52', 'Birch Street', '90210', 'admin'),
(2003, 'Taylor', NULL, 'Morgan', 'Luscid', 'CA', 'USA', '64', 'Elm Avenue', '90210', 'admin'),
(3001, 'Jamie', NULL, 'Lee', 'Luscid', 'CA', 'USA', '76', 'Willow Way', '90210', 'faculty'),
(3002, 'Dana', NULL, 'Kim', 'Luscid', 'CA', 'USA', '88', 'Redwood Drive', '90210', 'faculty'),
(3003, 'Alex', NULL, 'Smith', 'Luscid', 'CA', 'USA', '90', 'Cypress Court', '90210', 'faculty');

INSERT INTO Login (User_ID, Email, Password) VALUES
(1001, 'avachen@luscid.edu', '$2y$10$Jz/HALnVo2xNVw24UrL.vuLj.RP24sJMieZPaTw9gKJwSlwGJrPkq'),
(1002, 'noahpatel@luscid.edu', '$2y$10$Jz/HALnVo2xNVw24UrL.vuLj.RP24sJMieZPaTw9gKJwSlwGJrPkq'),
(1003, 'miarivera@luscid.edu', '$2y$10$Jz/HALnVo2xNVw24UrL.vuLj.RP24sJMieZPaTw9gKJwSlwGJrPkq'),
(2001, 'rileyadams@luscid.edu', '$2y$10$Jz/HALnVo2xNVw24UrL.vuLj.RP24sJMieZPaTw9gKJwSlwGJrPkq'),
(2002, 'caseybrooks@luscid.edu', '$2y$10$Jz/HALnVo2xNVw24UrL.vuLj.RP24sJMieZPaTw9gKJwSlwGJrPkq'),
(2003, 'taylormorgan@luscid.edu', '$2y$10$Jz/HALnVo2xNVw24UrL.vuLj.RP24sJMieZPaTw9gKJwSlwGJrPkq'),
(3001, 'jamielee@luscid.edu', '$2y$10$Jz/HALnVo2xNVw24UrL.vuLj.RP24sJMieZPaTw9gKJwSlwGJrPkq'),
(3002, 'danakim@luscid.edu', '$2y$10$Jz/HALnVo2xNVw24UrL.vuLj.RP24sJMieZPaTw9gKJwSlwGJrPkq'),
(3003, 'alexsmith@luscid.edu', '$2y$10$Jz/HALnVo2xNVw24UrL.vuLj.RP24sJMieZPaTw9gKJwSlwGJrPkq');

INSERT INTO Admin (Admin_ID, Security_Level) VALUES
(2001, 1),
(2002, 2),
(2003, 3);

INSERT INTO Faculty (Faculty_ID, Office_ID, Specialty, Faculty_Rank, Faculty_Type) VALUES
(3001, 1, 'Computer Science', 'Associate Professor', 'Full-Time'),
(3002, 2, 'Biology', 'Assistant Professor', 'Full-Time'),
(3003, 3, 'Mathematics', 'Instructor', 'Part-Time');

INSERT INTO Student (Student_ID, Student_Type, Student_Status) VALUES
(1001, 'Full-Time', 'Active Student'),
(1002, 'Part-Time', 'Active Student'),
(1003, 'Full-Time', 'Active Student');

INSERT INTO Undergraduate (Student_ID, Student_Year) VALUES
(1001, 'Freshman'),
(1002, 'Junior');

INSERT INTO Graduate (Student_ID, Student_Year, Program_Type, Credits_Earned) VALUES
(1003, 2, 'MS', 18);

INSERT INTO Department
    (Dept_ID, Dept_Name, Chair_ID, Email, Phone_No, Office_ID, Dept_Manager)
VALUES
(1, 'Computer Science', 3001, 'computerscience@luscid.edu', '555-0101', 1, 'Jordan Blake'),
(2, 'Biology', 3002, 'biology@luscid.edu', '555-0102', 2, 'Robin Ellis');

INSERT INTO Major (Major_ID, Dept_ID, Major_Name, Num_Credits_Required) VALUES
(1, 1, 'Computer Science', 120),
(2, 2, 'Biology', 120);

INSERT INTO Time_Slot (Time_Slot_ID) VALUES
(1),
(2),
(3);

INSERT INTO Period (Period_ID, Start_Time, End_Time) VALUES
(1, '08:00:00', '09:15:00'),
(2, '09:30:00', '10:45:00'),
(3, '11:00:00', '12:15:00');

INSERT INTO Time_Slot_Period (Period_ID, Time_Slot_ID) VALUES
(1, 1),
(2, 2),
(3, 3);

INSERT INTO Time_Slot_Day (Day_ID, Time_Slot_ID)
SELECT Day_ID, 1 FROM Day WHERE Week_Day IN ('Monday', 'Wednesday');

INSERT INTO Time_Slot_Day (Day_ID, Time_Slot_ID)
SELECT Day_ID, 2 FROM Day WHERE Week_Day IN ('Tuesday', 'Thursday');

INSERT INTO Time_Slot_Day (Day_ID, Time_Slot_ID)
SELECT Day_ID, 3 FROM Day WHERE Week_Day = 'Friday';

INSERT INTO Semester (Semester_ID, Semester_Name, Year, Start_Date, End_Date) VALUES
(1, 'Fall', 2026, '2026-09-01', '2026-12-20'),
(2, 'Spring', 2027, '2027-01-18', '2027-05-15'),
(3, 'Fall', 2025, '2025-09-02', '2025-12-19');

INSERT INTO Student_Hold (Student_ID, Hold_ID, Date_Given) VALUES
(1002, 2, '2026-10-01'),
(1003, 4, '2026-09-15');

INSERT INTO Course
    (Course_ID, Dept_ID, Course_Name, Course_Description, Course_Credits, Course_Type)
VALUES
(1, 1, 'CS 101 - Introduction to Programming', 'Programming fundamentals using a modern language.', 3, 'Undergraduate'),
(2, 1, 'CS 201 - Data Structures', 'Core data structures, algorithms, and analysis.', 3, 'Undergraduate'),
(3, 2, 'BIO 110 - Foundations of Biology', 'An introduction to biological systems and laboratory methods.', 4, 'Undergraduate'),
(4, 1, 'CS 501 - Advanced Computing', 'Graduate topics in software systems and research methods.', 3, 'Graduate');

INSERT INTO Prerequisite (Course_ID, Prereq_ID, Minimum_Grade) VALUES
(2, 1, 'C'),
(4, 2, 'B');

INSERT INTO Major_Requirement (Course_ID, Major_ID) VALUES
(1, 1),
(2, 1),
(3, 2);

INSERT INTO Course_Section
    (CRN, Section_No, Avail_Seats, Course_ID, Instructor_ID, Lecture_ID, Semester_ID, Time_Slot_ID)
VALUES
(51001, '01', 28, 1, 3001, 4, 1, 1),
(51002, '01', 0, 2, 3002, 4, 1, 2),
(52001, '01', 20, 3, 3003, 6, 2, 3),
(52002, '01', 16, 4, 3001, 6, 2, 1);

INSERT INTO Enrollment (Student_ID, CRN, Grade) VALUES
(1001, 51001, NULL),
(1002, 51001, 'B+'),
(1003, 52002, NULL);

INSERT INTO Attendance (CRN, Student_ID, `Date`, Period_ID, Present) VALUES
(51001, 1001, '2026-09-02', 1, TRUE),
(51001, 1002, '2026-09-02', 1, FALSE);

INSERT INTO Waitlist (Student_ID, CRN, Joined_At) VALUES
(1001, 51002, '2026-09-10 09:00:00');

INSERT INTO Advisor (Student_ID, Faculty_ID) VALUES
(1001, 3001),
(1002, 3002),
(1003, 3003);

INSERT INTO Faculty_Department (Faculty_ID, Dept_ID, Percent_Time, Appointed_Date) VALUES
(3001, 1, 100.00, '2020-08-15'),
(3002, 2, 100.00, '2021-08-15'),
(3003, 1, 25.00, '2023-01-10');

INSERT INTO Student_Major (Student_ID, Major_ID, Program_Type) VALUES
(1001, 1, 'Major'),
(1002, 2, 'Major'),
(1002, 1, 'Minor'),
(1003, 1, 'Major');

INSERT INTO Student_History (Student_ID, CRN) VALUES
(1003, 51001);

INSERT INTO Faculty_History (Faculty_ID, CRN) VALUES
(3003, 51001);
