<?php
require_once __DIR__ . '/common.php';
requireAdmin($pdo);

function addManagedRoom(PDO $pdo, int $buildingId, string $roomNo, string $type, int $capacity): void
{
    $stmt = $pdo->prepare('INSERT INTO Room (Bldg_ID,Room_No,Room_Type) VALUES (:building,:number,:type)');
    $stmt->execute([':building' => $buildingId, ':number' => $roomNo, ':type' => $type]);
    $roomId = (int) $pdo->lastInsertId();
    if ($type === 'Office') {
        $stmt = $pdo->prepare('INSERT INTO Office (Office_ID,Num_Desks) VALUES (:id,:capacity)');
    } elseif ($type === 'Lecture') {
        $stmt = $pdo->prepare('INSERT INTO Lecture (Lecture_ID,Avail_Seats) VALUES (:id,:capacity)');
    } else {
        $stmt = $pdo->prepare('INSERT INTO Lab (Lab_ID,Num_Workstations) VALUES (:id,:capacity)');
    }
    $stmt->execute([':id' => $roomId, ':capacity' => $capacity]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyAdminCsrf();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'add_building') {
            $name = trim($_POST['building_name'] ?? '');
            $usage = trim($_POST['building_usage'] ?? '');
            if ($name === '' || strlen($name) > 60 || strlen($usage) > 255) {
                throw new RuntimeException('Building name is required (maximum 60 characters); usage may be up to 255 characters.');
            }
            $stmt = $pdo->prepare('INSERT INTO Building (Bldg_Name,Bldg_Usage) VALUES (:name,:usage)');
            $stmt->execute([':name' => $name, ':usage' => $usage ?: null]);
            setAdminFlash('success', 'Building added.');
        } elseif ($action === 'add_room' || $action === 'bulk_rooms') {
            $buildingId = positiveInt($_POST['building_id'] ?? null);
            $type = $_POST['room_type'] ?? '';
            $capacity = filter_var($_POST['capacity'] ?? null, FILTER_VALIDATE_INT);
            if (!$buildingId || !in_array($type, ['Office', 'Lecture', 'Lab'], true) ||
                $capacity === false || $capacity < 0 || $capacity > 32767) {
                throw new RuntimeException('Choose a building and room type, and enter a capacity from 0 to 32767.');
            }
            $pdo->beginTransaction();
            if ($action === 'add_room') {
                $roomNo = trim($_POST['room_no'] ?? '');
                if ($roomNo === '' || strlen($roomNo) > 5) {
                    throw new RuntimeException('Room number is required and must be no longer than 5 characters.');
                }
                addManagedRoom($pdo, $buildingId, $roomNo, $type, $capacity);
                setAdminFlash('success', 'Room added.');
            } else {
                $prefix = trim($_POST['prefix'] ?? '');
                $start = filter_var($_POST['range_start'] ?? null, FILTER_VALIDATE_INT);
                $end = filter_var($_POST['range_end'] ?? null, FILTER_VALIDATE_INT);
                if (strlen($prefix) > 4 || $start === false || $end === false || $start < 0 || $end < $start || $end - $start > 199) {
                    throw new RuntimeException('Enter a prefix of at most 4 characters and a valid range containing no more than 200 rooms.');
                }
                for ($number = $start; $number <= $end; $number++) {
                    $roomNo = $prefix . $number;
                    if (strlen($roomNo) > 5) {
                        throw new RuntimeException('Generated room number "' . $roomNo . '" exceeds the 5-character room number limit.');
                    }
                    addManagedRoom($pdo, $buildingId, $roomNo, $type, $capacity);
                }
                setAdminFlash('success', $end - $start + 1 . ' rooms added.');
            }
            $pdo->commit();
        } else {
            throw new RuntimeException('Unknown building management action.');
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
        setAdminFlash('error', 'The database rejected the change. Check for an existing building or duplicate room number.');
    }
    redirectManagement('buildings.php');
}

$buildings = $pdo->query('SELECT Bldg_ID,Bldg_Name,Bldg_Usage FROM Building ORDER BY Bldg_Name')->fetchAll();
$rooms = $pdo->query(
    'SELECT r.Room_ID,r.Room_No,r.Room_Type,b.Bldg_Name,
            COALESCE(l.Avail_Seats,lab.Num_Workstations,o.Num_Desks) AS Capacity
     FROM Room r JOIN Building b ON b.Bldg_ID=r.Bldg_ID
     LEFT JOIN Lecture l ON l.Lecture_ID=r.Room_ID
     LEFT JOIN Lab lab ON lab.Lab_ID=r.Room_ID
     LEFT JOIN Office o ON o.Office_ID=r.Room_ID
     ORDER BY b.Bldg_Name,r.Room_No'
)->fetchAll();
$flash = getAdminFlash();
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Building &amp; Room Management</title>
<link rel="stylesheet" href="../dashboard/dashboard.css"><link rel="stylesheet" href="../styles.css"><link rel="stylesheet" href="management.css"></head>
<body>
<header class="banner"><div class="logo">Luscid University Portal</div><nav class="menu"><a href="../dashboard/admin.php">Dashboard</a><a href="../account/logout.php">Log Out</a></nav></header>
<main class="management-page">
    <h1 class="welcome-header">Building &amp; Room Management</h1>
    <?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?>"><?= h($flash['message']) ?></div><?php endif; ?>
    <section class="form-card">
        <h2 class="section-title">Add building</h2>
        <form method="post"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="add_building">
            <div class="form-grid"><label>Building name<input name="building_name" maxlength="60" required></label><label>Usage / description<input name="building_usage" maxlength="255"></label></div><button class="btn-submit">Add building</button>
        </form>
    </section>
    <section class="form-card">
        <h2 class="section-title">Add a room</h2>
        <?php if (!$buildings): ?><p>Add a building before adding rooms.</p><?php else: ?>
        <form method="post"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="add_room">
            <div class="form-grid"><label>Building<select name="building_id" required><?php foreach ($buildings as $building): ?><option value="<?= h($building['Bldg_ID']) ?>"><?= h($building['Bldg_Name']) ?></option><?php endforeach; ?></select></label><label>Room number<input name="room_no" maxlength="5" required></label><label>Room type<select name="room_type"><option>Office</option><option>Lecture</option><option>Lab</option></select></label><label>Desks / seats / workstations<input type="number" name="capacity" min="0" max="32767" required></label></div><button class="btn-submit">Add room</button>
        </form><?php endif; ?>
    </section>
    <section class="form-card">
        <h2 class="section-title">Bulk add rooms</h2>
        <?php if (!$buildings): ?><p>Add a building before adding rooms.</p><?php else: ?>
        <form method="post"><input type="hidden" name="csrf_token" value="<?= h(adminCsrfToken()) ?>"><input type="hidden" name="action" value="bulk_rooms">
            <div class="form-grid"><label>Building<select name="building_id" required><?php foreach ($buildings as $building): ?><option value="<?= h($building['Bldg_ID']) ?>"><?= h($building['Bldg_Name']) ?></option><?php endforeach; ?></select></label><label>Room prefix (optional, e.g. A)<input name="prefix" maxlength="4"></label><label>Starting room number<input type="number" name="range_start" min="0" required></label><label>Ending room number<input type="number" name="range_end" min="0" required></label><label>Room type<select name="room_type"><option>Office</option><option>Lecture</option><option>Lab</option></select></label><label>Desks / seats / workstations per room<input type="number" name="capacity" min="0" max="32767" required></label></div><p>Room numbers are generated inclusively from start to end; a batch is limited to 200 rooms and rolls back if any number conflicts.</p><button class="btn-submit">Add room batch</button>
        </form><?php endif; ?>
    </section>
    <section>
        <h2 class="section-title">Buildings</h2>
        <div class="table-wrap"><table><thead><tr><th>Building</th><th>Usage</th></tr></thead><tbody>
        <?php foreach ($buildings as $building): ?><tr><td><?= h($building['Bldg_Name']) ?></td><td><?= h($building['Bldg_Usage']) ?></td></tr><?php endforeach; ?>
        <?php if (!$buildings): ?><tr><td colspan="2">No buildings have been added.</td></tr><?php endif; ?>
        </tbody></table></div>
    </section>
    <section>
        <h2 class="section-title">Rooms</h2>
        <div class="table-wrap"><table><thead><tr><th>Building</th><th>Room</th><th>Type</th><th>Desks / seats / workstations</th></tr></thead><tbody>
        <?php foreach ($rooms as $room): ?><tr><td><?= h($room['Bldg_Name']) ?></td><td><?= h($room['Room_No']) ?></td><td><?= h($room['Room_Type']) ?></td><td><?= h($room['Capacity']) ?></td></tr><?php endforeach; ?>
        <?php if (!$rooms): ?><tr><td colspan="4">No rooms have been added.</td></tr><?php endif; ?>
        </tbody></table></div>
    </section>
</main>
</body>
</html>
