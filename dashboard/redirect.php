<?php
    require_once '../db.php';
    session_start();

    // TODO: check what kind of user it is for this session using $_SESSION["User_ID"]
    $stmt = $pdo->prepare("SELECT * FROM Student WHERE Student_ID = :user_id");
    $stmt->execute([':user_id' => $_SESSION["user_id"]]);
    if ($stmt->rowCount() > 0) {
        // User is a student
        header("Location: student.php");
        exit;
    }
    else {
        $stmt = $pdo->prepare("SELECT * FROM Faculty WHERE Faculty_ID = :user_id");
        $stmt->execute([':user_id' => $_SESSION["user_id"]]);
        if ($stmt->rowCount() > 0) {
            // User is a faculty
            header("Location: faculty.php");
            exit;
        } else {
            $stmt = $pdo->prepare("SELECT * FROM Admin WHERE Admin_ID = :user_id");
            $stmt->execute([':user_id' => $_SESSION["user_id"]]);
            if ($stmt->rowCount() > 0) {
                // User is an admin
                header("Location: admin.php");
                exit;
            } else {
                // User type not found, redirect to login page
                header("Location: index.html");
                exit;
            }
        }
    }
?>