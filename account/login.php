<?php
    require_once '../db.php';
    
    const MAX_LOGIN_ATTEMPTS = 3;

    session_start();

    // LOGIN REQUEST HANDLING //

    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        header("Content-Type: application/json");
        
        // Attempt Login with given parameters
        $userType = $_POST["user-type"];
        $email = $_POST["user-email"];
        $password = $_POST["user-password"];

        if (empty($_POST["user-email"]) || empty($_POST["user-password"])) {
            http_response_code(400);
            echo json_encode([
                "success" => false, 
                "message" => "Email and password are required."
            ]);
            exit;
        }

        $stmt = $pdo->prepare("SELECT User_ID, Password, Is_Locked, Login_Attempts FROM Login WHERE Email = ? LIMIT 1;");
        $stmt->execute([$email]);

        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($result) < 1) {  // account doesn't exist
            echo json_encode([
                "success" => false, 
                "message" => "This account does not exist." 
            ]);
            exit;
        }

        $account = $result[0];

        if ($account["Is_Locked"]) {
            echo json_encode([
                "success" => false,
                "message" => "This account is locked.",
                "accountLocked" => true
            ]);
            exit;
        }

        if (!password_verify($password, $account["Password"])) {
            // Increment Login_Attempts
            $incrStmt = $pdo->prepare("UPDATE Login SET Login_Attempts = Login_Attempts + 1 WHERE User_ID = ?");
            $incrStmt->execute([$account["User_ID"]]);

            // Lock account if attempts reach a threshold
            if (($account["Login_Attempts"] + 1) >= MAX_LOGIN_ATTEMPTS) {
                $lockStmt = $pdo->prepare("UPDATE Login SET Is_Locked = TRUE WHERE User_ID = ?");
                $lockStmt->execute([$account["User_ID"]]);
            }
        
            echo json_encode([
                "success" => false,
                "message" => "Invalid Email or Password."
            ]);
            exit;
        }

        function verifyUserType($subUserTableName, $idColumnName) {
            global $pdo;
            global $account;

            $stmt = $pdo->prepare("SELECT * FROM `$subUserTableName` WHERE `$idColumnName` = ?");
            $stmt->execute([$account["User_ID"]]);
            if (count($stmt->fetchAll(PDO::FETCH_ASSOC)) < 1) {
                echo json_encode([
                    "success" => false,
                    "message" => "This account is not of type " . $subUserTableName . "."
                ]);
                exit;
            }
            else return true;
        }

        // Verify right user type is selected
        $dashboardRedirectType = null;
        switch ($userType) {
            case "student":
                verifyUserType("Student", "Student_ID");
                $dashboardRedirectType = 'student.php';
                break;
            case "faculty":
                verifyUserType("Faculty", "Faculty_ID");
                $dashboardRedirectType = 'faculty.php';
                break;
            case "admin":
                verifyUserType("Admin", "Admin_ID");
                $dashboardRedirectType = 'admin.php';
                break;
            default:
                echo json_encode([
                    "success" => false,
                    "message" => "No user type selected."
                ]);
                exit;
        }

        $_SESSION["user_id"] = $account["User_ID"];
        $_SESSION["logged_in"] = true;

        // Reset login attempts on successful login
        $resetStmt = $pdo->prepare("UPDATE Login SET Login_Attempts = 0 WHERE User_ID = ?");
        $resetStmt->execute([$account["User_ID"]]);

        echo json_encode(["success" => true, "dashboardRedirect" => $dashboardRedirectType]);
        exit;
    }
?>


<!DOCTYPE html>

<html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">

        <title>Login | Luscid University</title>

        <link rel="stylesheet" href="../styles.css">
    </head>

    <body>
        <header class="banner">
            <div class="logo">Luscid University Portal</div>
            <nav class="menu">
                <a href="./register.php">Register</a>
            </nav>
        </header>

        <div class="modal screen-center">
            <h1>Luscid University Portal</h1>
            <p>Welcome back. Please sign in to continue.</p>

            <div id="login-error" class="notif-red" hidden></div>

            <form id="login-form">
                <!-- User Selection -->
                <select name="user" id="user-select">
                    <option value="student">Student</option>
                    <option value="admin">Administrator</option>
                    <option value="faculty">Faculty</option>
                </select>
                
                <!-- Email -->
                <label for="email">Email</label>
                <input type="text" id="email" placeholder="Enter email" required>
                <!-- Password -->
                <label for="password">Password</label>
                <input type="password" id="password" placeholder="Enter password" required>

                <a href="reset_password.php" style="font-size:0.75em;">Forgot Password?</a>

                <!-- Login -->
                <button type="submit" for="login-form">Login</button>
            </form>
        </div>
    </body>

    <script type="module">
        import {xhrPostRequest} from "../index.js";

        // Form Submit
        function submitForm(event) {
            event.preventDefault();
            xhrPostRequest("login.php",
                {
                    "user-type": document.getElementById("user-select").value,
                    "user-email": document.getElementById("email").value,
                    "user-password": document.getElementById("password").value
                },
                (responseObj) => {
                    if (responseObj.success) {
                        window.location.href = "../dashboard/" + responseObj.dashboardRedirect;
                    } else {
                        var errNotif = document.getElementById("login-error")
                        errNotif.hidden = false;
                        errNotif.textContent = responseObj.message;

                        if ("accountLocked" in responseObj)
                            errNotif.innerHTML += ` To perform a password reset, <a href="reset_password.php">click here</a>.`;
                    }
                }
            );
        }

        document.getElementById("login-form").addEventListener("submit", (event) => submitForm(event));
    </script>
</html>
