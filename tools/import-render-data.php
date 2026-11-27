<?php
declare(strict_types=1);
require_once __DIR__ . '/../backend/db.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow');

$token = (string)env('DB_REPAIR_TOKEN', '');
$message = 'Select both original XAMPP SQL exports. This page only adds records; it never updates or deletes existing rows.';
$success = false;

function parseDump(string $sql, string $table, int $columnCount): array {
    $prefix = 'INSERT INTO ' . chr(96) . $table . chr(96) . ' VALUES';
    $start = strpos($sql, $prefix);
    if ($start === false) throw new RuntimeException('No data INSERT found for ' . $table . '.');
    $i = $start + strlen($prefix);
    $n = strlen($sql);
    $rows = [];

    while ($i < $n) {
        while ($i < $n && ctype_space($sql[$i])) $i++;
        if ($i >= $n || $sql[$i] === ';') break;
        if ($sql[$i] !== '(') throw new RuntimeException('Unexpected export format for ' . $table . '.');
        $i++;
        $tokens = [];
        $value = '';
        $quoted = false;
        $escaped = false;
        while ($i < $n) {
            $ch = $sql[$i++];
            if ($quoted) {
                $value .= $ch;
                if ($escaped) $escaped = false;
                elseif ($ch === chr(92)) $escaped = true;
                elseif ($ch === "'") $quoted = false;
            } elseif ($ch === "'") {
                $quoted = true;
                $value .= $ch;
            } elseif ($ch === ',') {
                $tokens[] = trim($value);
                $value = '';
            } elseif ($ch === ')') {
                $tokens[] = trim($value);
                $value = '';
                break;
            } else {
                $value .= $ch;
            }
        }
        if ($quoted || count($tokens) !== $columnCount) throw new RuntimeException('Invalid row in ' . $table . ' export.');

        $row = [];
        foreach ($tokens as $v) {
            if (strcasecmp($v, 'NULL') === 0) {
                $row[] = null;
            } elseif (strlen($v) >= 2 && $v[0] === "'" && substr($v, -1) === "'") {
                $s = substr($v, 1, -1);
                $s = str_replace("''", "'", $s);
                $s = preg_replace_callback('/' . chr(92) . chr(92) . '([0bnrtZ' . chr(92) . chr(92) . chr(39) . chr(34) . '])/', static function ($m) {
                    return match ($m[1]) {
                        '0' => chr(0), 'b' => chr(8), 'n' => "\n", 'r' => "\r",
                        't' => "\t", 'Z' => chr(26), default => $m[1]
                    };
                }, $s);
                $row[] = $s;
            } elseif (preg_match('/^-?[0-9]+$/', $v)) {
                $row[] = $v;
            } else {
                throw new RuntimeException('Unsupported value in ' . $table . ' export.');
            }
        }
        $rows[] = $row;
        while ($i < $n && ctype_space($sql[$i])) $i++;
        if ($i < $n && $sql[$i] === ',') { $i++; continue; }
        if ($i < $n && $sql[$i] === ';') break;
        throw new RuntimeException('Unexpected end of ' . $table . ' export.');
    }
    if (!$rows) throw new RuntimeException('The ' . $table . ' export is empty.');
    return $rows;
}

function insertRow(mysqli_stmt $stmt, string $types, array $row): void {
    $args = [$types];
    foreach ($row as $i => $value) {
        $row[$i] = $types[$i] === 'i' ? ($value === null ? null : (int)$value) : ($value === null ? null : (string)$value);
        $args[] = &$row[$i];
    }
    call_user_func_array([$stmt, 'bind_param'], $args);
    $stmt->execute();
}

if (strlen($token) < 32) {
    http_response_code(503);
    $message = 'Importer locked: DB_REPAIR_TOKEN is not configured in Render.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($token, (string)($_POST['repair_token'] ?? ''))) {
        http_response_code(403);
        $message = 'Access denied. Check the Render token.';
    } elseif (!isset($_FILES['users_sql'], $_FILES['technicians_sql']) ||
        $_FILES['users_sql']['error'] !== UPLOAD_ERR_OK ||
        $_FILES['technicians_sql']['error'] !== UPLOAD_ERR_OK ||
        $_FILES['users_sql']['size'] > 2097152 ||
        $_FILES['technicians_sql']['size'] > 2097152) {
        http_response_code(400);
        $message = 'Choose both SQL files. Each must be under 2 MB.';
    } else {
        try {
            $techRows = parseDump((string)file_get_contents($_FILES['technicians_sql']['tmp_name']), 'technicians', 6);
            $userRows = parseDump((string)file_get_contents($_FILES['users_sql']['tmp_name']), 'users', 16);

            $seen = [];
            foreach ($techRows as $row) {
                if (isset($seen['t' . $row[0]])) throw new RuntimeException('Duplicate technician IDs in export.');
                $seen['t' . $row[0]] = true;
            }
            $seen = [];
            foreach ($userRows as $row) {
                if (isset($seen['i' . $row[0]])) throw new RuntimeException('Duplicate user IDs in export.');
                $seen['i' . $row[0]] = true;
                if ($row[2] !== null) {
                    $key = 'e' . strtolower((string)$row[2]);
                    if (isset($seen[$key])) throw new RuntimeException('Duplicate emails in users export.');
                    $seen[$key] = true;
                }
                if ($row[3] !== null) {
                    $key = 'p' . (string)$row[3];
                    if (isset($seen[$key])) throw new RuntimeException('Duplicate phone numbers in users export.');
                    $seen[$key] = true;
                }
            }

            $conn->begin_transaction();

            $checkTech = $conn->prepare('SELECT id FROM technicians WHERE id=? LIMIT 1');
            foreach ($techRows as $row) {
                $id = (int)$row[0];
                $checkTech->bind_param('i', $id);
                $checkTech->execute();
                if ($checkTech->get_result()->fetch_assoc()) throw new RuntimeException('A technician ID already exists in Render. Nothing was imported.');
            }

            $checkId = $conn->prepare('SELECT id FROM users WHERE id=? LIMIT 1');
            $checkEmail = $conn->prepare('SELECT id FROM users WHERE email=? LIMIT 1');
            $checkPhone = $conn->prepare('SELECT id FROM users WHERE phone_number=? LIMIT 1');
            foreach ($userRows as $row) {
                $id = (int)$row[0];
                $checkId->bind_param('i', $id);
                $checkId->execute();
                if ($checkId->get_result()->fetch_assoc()) throw new RuntimeException('A user ID already exists in Render. Nothing was imported.');
                if ($row[2] !== null) {
                    $email = (string)$row[2];
                    $checkEmail->bind_param('s', $email);
                    $checkEmail->execute();
                    if ($checkEmail->get_result()->fetch_assoc()) throw new RuntimeException('A user email already exists in Render. Nothing was imported.');
                }
                if ($row[3] !== null) {
                    $phone = (string)$row[3];
                    $checkPhone->bind_param('s', $phone);
                    $checkPhone->execute();
                    if ($checkPhone->get_result()->fetch_assoc()) throw new RuntimeException('A phone number already exists in Render. Nothing was imported.');
                }
            }

            $techInsert = $conn->prepare('INSERT INTO technicians (id,full_name,specialization,status,created_at,updated_at) VALUES (?,?,?,?,?,?)');
            foreach ($techRows as $row) insertRow($techInsert, 'isssss', $row);

            $userInsert = $conn->prepare('INSERT INTO users (id,full_name,email,phone_number,password_hash,date_of_birth,preferred_technician_id,nail_preferences,allergy_notes,role,account_status,email_verified_at,phone_verified_at,last_login_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($userRows as $row) insertRow($userInsert, 'isssssisssssssss', $row);

            $conn->commit();
            $success = true;
            $message = 'Import complete: ' . count($techRows) . ' technicians and ' . count($userRows) . ' users added. No existing records were changed or deleted.';
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('Render data import failed: ' . $e->getMessage());
            http_response_code(400);
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'Import failed; no records were committed. Check Render logs.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Import Existing Records</title></head>
<body>
<main>
<h1>Import Existing Records</h1>
<p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
<?php if (!$success && strlen($token) >= 32): ?>
<form method="post" enctype="multipart/form-data">
<p><label for="repair_token">One-time Render token</label><br><input id="repair_token" name="repair_token" type="password" minlength="32" required autocomplete="off"></p>
<p><label for="users_sql">omg-users.sql</label><br><input id="users_sql" name="users_sql" type="file" accept=".sql" required></p>
<p><label for="technicians_sql">omg-technicians.sql</label><br><input id="technicians_sql" name="technicians_sql" type="file" accept=".sql" required></p>
<button type="submit">Check and import records</button>
</form>
<?php endif; ?>
</main>
</body>
</html>
