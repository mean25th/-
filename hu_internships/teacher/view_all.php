<?php
// ============================================================
// teacher/view_all.php
// หน้า Dashboard สำหรับอาจารย์ที่ปรึกษา
// แสดง: ข้อมูลส่วนตัวอาจารย์, สรุปสถิติ, รายชื่อนิสิตในที่ปรึกษา
// อาจารย์สามารถ: ตรวจสอบคำขอฝึกงาน, อนุมัติ/ไม่อนุมัติ, จัดการรายวิชาของนิสิต
// ============================================================
 
// ── เชื่อมต่อ Database โดยตรง (ไม่ได้ใช้ require_once db_connect.php) ──
$host    = "localhost";
$db      = "internship_system";
$user    = "root";
$pass    = "";
$charset = "utf8mb4";
 
$dsn     = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // แสดง error เป็น Exception
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // fetch ผลลัพธ์เป็น array แบบ associative
];
 
try {
    $pdo = new PDO($dsn, $user, $pass, $options);
} catch (\PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}
 
session_start(); // เริ่ม session เพื่อดึงข้อมูลอาจารย์ที่ล็อกอินอยู่
 
// ════════════════════════════════════════════════
// AJAX: ดึงรายวิชาของนิสิตเพื่อแสดงใน Modal
// เรียกผ่าน JS: fetch('view_all.php?ajax=get_courses&student_id=...')
// ════════════════════════════════════════════════
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_courses') {
    $sid  = $_GET['student_id'] ?? '';
    $rows = $pdo->prepare("
        SELECT e.en_id, e.course_id, c.course_name, c.credits, e.semester, e.year
        FROM enrollments e JOIN courses c ON e.course_id = c.course_id
        WHERE e.student_id = :sid ORDER BY e.year, e.semester, e.course_id
    ");
    $rows->execute(['sid' => $sid]);
    header('Content-Type: application/json'); // ส่งผลลัพธ์เป็น JSON
    echo json_encode($rows->fetchAll());
    exit();
}
 
// ════════════════════════════════════════════════
// AJAX: เพิ่มรายวิชาให้นิสิต (POST)
// ════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_add_course'])) {
    $sid       = $_POST['student_id'];
    $course_id = $_POST['course_id'];
    $semester  = $_POST['semester'] ?? '1';
    $year      = $_POST['year']     ?? '2568';
 
    // ตรวจสอบว่านิสิตลงทะเบียนวิชานี้ซ้ำหรือไม่
    $chk = $pdo->prepare("SELECT en_id FROM enrollments WHERE student_id=:s AND course_id=:c");
    $chk->execute(['s' => $sid, 'c' => $course_id]);
 
    if ($chk->fetch()) {
        // ถ้าซ้ำแจ้ง error กลับ
        echo json_encode(['ok' => false, 'msg' => 'นิสิตลงทะเบียนวิชานี้แล้ว']);
    } else {
        // สร้าง enrollment id แบบ unique แล้ว INSERT
        $en_id = 'EN' . strtoupper(uniqid('', true));
        $pdo->prepare("INSERT INTO enrollments (en_id,student_id,course_id,semester,year) VALUES (:en,:s,:c,:sem,:y)")
            ->execute(['en' => $en_id, 's' => $sid, 'c' => $course_id, 'sem' => $semester, 'y' => $year]);
        echo json_encode(['ok' => true]);
    }
    exit();
}
 
// ════════════════════════════════════════════════
// AJAX: ลบรายวิชาออกจาก enrollment (POST)
// ════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_del_course'])) {
    $en_id = $_POST['en_id'];
    $pdo->prepare("DELETE FROM enrollments WHERE en_id=:en")->execute(['en' => $en_id]);
    echo json_encode(['ok' => true]);
    exit();
}
 
// ── ดึงรายวิชาทั้งหมดสำหรับแสดงใน Dropdown เพิ่มวิชา ──
$all_courses = $pdo->query("SELECT course_id, course_name, credits FROM courses ORDER BY course_id")->fetchAll();
 
// ── ดึง teacher uid จาก session (fallback เป็น hardcode เพื่อ dev/demo) ──
$teacher_uid = $_SESSION['u_id'] ?? 'tl94258546742';
 
// ── ดึงข้อมูลอาจารย์จากตาราง teachers ──
$stmt = $pdo->prepare("SELECT * FROM teachers WHERE u_id = ?");
$stmt->execute([$teacher_uid]);
$teacher = $stmt->fetch();
 
if (!$teacher) {
    die("Teacher not found."); // ถ้าไม่พบอาจารย์ให้หยุด
}
 
$teacher_full_name = $teacher['first_name'] . ' ' . $teacher['last_name'];
 
// ── ดึงนิสิตที่อาจารย์คนนี้เป็นที่ปรึกษา ──
// คอลัมน์ advisor ในตาราง students อาจเก็บเป็น teacher_id หรือ first_name (จึง query ทั้งสองแบบ)
$stmt = $pdo->prepare("SELECT * FROM students WHERE advisor = ? OR advisor = ?");
$stmt->execute([$teacher['teacher_id'], $teacher['first_name']]);
$advisees = $stmt->fetchAll();
 
// Fallback: ถ้าไม่เจอนิสิตในที่ปรึกษาเลย ให้แสดงนิสิตทั้งหมด (สำหรับ dev/demo)
if (empty($advisees)) {
    $stmt     = $pdo->query("SELECT * FROM students");
    $advisees = $stmt->fetchAll();
}
 
// ดึง student_id ของนิสิตทั้งหมดในที่ปรึกษา เพื่อใช้ใน query ถัดไป
$advisee_ids = array_column($advisees, 'student_id');
 
// ── นับจำนวนนิสิตตามสถานะคำขอฝึกงาน สำหรับแสดงในการ์ดสรุป ──
$wait_count       = 0;
$incomplete_count = 0;
$approved_count   = 0;
$request_map      = []; // Map: student_id → ข้อมูลคำขอฝึกงาน
 
if (!empty($advisee_ids)) {
    // สร้าง placeholder (?,...,?) สำหรับ IN clause
    $placeholders = implode(',', array_fill(0, count($advisee_ids), '?'));
 
    // นับจำนวนตามแต่ละสถานะ
    $stmt = $pdo->prepare("SELECT status, COUNT(*) as cnt FROM internship_requests WHERE student_id IN ($placeholders) GROUP BY status");
    $stmt->execute($advisee_ids);
    $status_counts = $stmt->fetchAll();
 
    foreach ($status_counts as $row) {
        if ($row['status'] === 'รับเรื่องเข้าระบบ')           $wait_count       = $row['cnt'];
        elseif ($row['status'] === 'อาจารย์ที่ปรึกษาอนุมัติ') $incomplete_count = $row['cnt'];
        elseif ($row['status'] === 'ฝึกงานเสร็จสิ้น')         $approved_count   = $row['cnt'];
    }
 
    // ดึงข้อมูลคำขอฝึกงานทั้งหมดของนิสิตในที่ปรึกษา พร้อมชื่อบริษัท
    $stmt = $pdo->prepare("
        SELECT ir.*, c.name as company_name
        FROM internship_requests ir
        JOIN companies c ON ir.company_id = c.company_id
        WHERE ir.student_id IN ($placeholders)
        ORDER BY ir.request_date DESC
    ");
    $stmt->execute($advisee_ids);
    // จัดเก็บในรูปแบบ Map (student_id เป็น key) เพื่อ lookup ได้เร็วขึ้นใน loop ด้านล่าง
    foreach ($stmt->fetchAll() as $req) {
        $request_map[$req['student_id']] = $req;
    }
}
 
// ดึงชั้นปีของนิสิต เพื่อแสดงในข้อมูลอาจารย์
$year_levels = array_unique(array_column($advisees, 'year_level'));
sort($year_levels);
$max_year = !empty($year_levels) ? implode(', ', $year_levels) : '-';
 
// ── จัดการ POST: อาจารย์อัปเดตสถานะคำขอฝึกงานผ่าน Modal ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_request'])) {
    $req_id    = $_POST['request_id'];
    $new_status = $_POST['status'];
    $remark    = $_POST['remark'] ?? '';
 
    $upd = $pdo->prepare("UPDATE internship_requests SET status = ?, remark = ? WHERE request_id = ?");
    $upd->execute([$new_status, $remark, $req_id]);
 
    // Redirect กลับหน้าเดิมเพื่อป้องกัน duplicate submit เมื่อกด refresh
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>หน้าหลักอาจารย์</title>
<link href="https://fonts.googleapis.com/css2?family=Kanit:wght@300;400;500;600&family=Prompt:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
  :root {
    --bg: #f5ede8;
    --card-green: #c8e6c9;
    --card-green-dark: #a5d6a7;
    --orange: #ffb74d;
    --blue: #90caf9;
    --teal: #4dd0a0;
    --teal-dark: #2ecc8a;
    --purple-btn: #7986cb;
    --purple-btn-dark: #5c6bc0;
    --text: #333;
    --muted: #777;
    --white: #fff;
    --radius: 16px;
    --shadow: 0 4px 16px rgba(0,0,0,0.08);
  }

  * { box-sizing: border-box; margin: 0; padding: 0; }

  body {
    font-family: 'Prompt', sans-serif;
    background: var(--bg);
    color: var(--text);
    min-height: 100vh;
    padding: 30px 20px 60px;
  }

  header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: 15px 5%;
      background-color: #fff;
      box-shadow: 0 4px 15px rgba(0, 0, 0, 0.08);
      margin-bottom: 30px;
      border-radius: 10px;
    }
    .logo-img { 
      height: 50px; 
    }
    
    .nav-links { 
      display: flex; 
      gap: 20px; 
    }

    .nav-links a { 
      text-decoration: none; 
      color: #333; 
      font-weight: 600; 
      transition: color 0.2s; 
      padding-bottom: 4px; 
      border-bottom: 2px solid transparent; 
    }

    .nav-links a:hover { 
      color: #FF3D3D; 
    }

    .nav-links a.active { 
      color: #FF3D3D; 
      border-bottom: 2px solid #FF3D3D; 
    }

    .logout-btn { 
      background-color: #FF3D3D; 
      color: white; 
      border: none; 
      padding: 8px 20px; 
      border-radius: 5px; 
      cursor: pointer; 
      transition: 0.3s; 
    }

    .logout-btn:hover { 
      background-color: #e63535; 
      box-shadow: 0 2px 5px rgba(0,0,0,0.2); 
    }

  html { 
    scroll-behavior: smooth; 
  }

  #home, #stats, #students { 
    scroll-margin-top: 20px; 
  }

  .container {
    max-width: 960px;
    margin: 0 auto;
  }

  /* Profile Card */
  .profile-card {
    background: #E8F5E9;
    border-radius: 24px;
    padding: 35px 40px;
    margin-bottom: 28px;
    box-shadow: 0 8px 25px rgba(0,0,0,0.07);
    display: flex;
    align-items: center;
    gap: 40px;
  }

  .profile-card h2 {
    font-family: 'Kanit', sans-serif;
    font-size: 1.4rem;
    font-weight: 700;
    margin-bottom: 6px;
    color: #1B5E20;
    text-align: center;
  }

  .profile-img-wrap {
    text-align: center;
    min-width: 130px;
    flex-shrink: 0;
  }

  .profile-img-wrap img {
    width: 110px;
    height: 110px;
    border-radius: 50%;
    object-fit: cover;
    border: 4px solid #fff;
    box-shadow: 0 4px 12px rgba(0,0,0,0.12);
    background: #c8e6c9;
  }

  .profile-img-placeholder {
    width: 110px;
    height: 110px;
    border-radius: 50%;
    background: linear-gradient(135deg, #c8e6c9, #a5d6a7);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 2.8rem;
    border: 4px solid #fff;
    box-shadow: 0 4px 12px rgba(0,0,0,0.1);
    margin: 0 auto;
  }

  .profile-welcome {
    font-family: 'Kanit', sans-serif;
    font-size: 13px;
    color: #388E3C;
    font-weight: 600;
    margin-top: 10px;
  }

  .profile-fields {
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 13px;
  }

  .field-row {
    display: flex;
    align-items: center;
    gap: 12px;
  }

  .field-row label {
    font-weight: 600;
    min-width: 180px;
    font-size: 14px;
    color: #555;
  }

  .field-value {
    background: #ffffff;
    border-radius: 20px;
    padding: 10px 22px;
    flex: 1;
    font-size: 15px;
    color: #333;
  }

  /* Stats */
  .stats-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 20px;
    margin-bottom: 32px;
  }

  .stat-card {
    border-radius: var(--radius);
    padding: 28px 16px;
    text-align: center;
    box-shadow: var(--shadow);
    transition: transform 0.15s;
  }
  .stat-card:hover { 
    transform: translateY(-2px); 
  }

  .stat-card.orange { 
    background: var(--orange); 
  }
  .stat-card.blue   { 
    background: var(--blue); 
  }
  .stat-card.teal   { 
    background: var(--teal); 
  }

  .stat-card .stat-label {
    font-size: 1rem;
    font-weight: 600;
    margin-bottom: 14px;
  }

  .stat-card .stat-number {
    font-size: 2.8rem;
    font-weight: 700;
    line-height: 1;
  }

  /* Table Section */
  .table-section h3 {
    text-align: center;
    font-size: 1.2rem;
    font-weight: 700;
    margin-bottom: 16px;
  }

  .table-wrapper {
    background: var(--white);
    border-radius: var(--radius);
    overflow: hidden;
    box-shadow: var(--shadow);
  }

  table {
    width: 100%;
    border-collapse: collapse;
    font-size: 0.9rem;
  }

  thead tr {
    background: #f0f0f0;
  }

  th, td {
    padding: 14px 16px;
    text-align: left;
    border-bottom: 1px solid #eee;
  }

  th {
    font-weight: 600;
    color: #555;
    font-size: 0.85rem;
  }

  td.center { text-align: center; }

  .status-badge {
    font-weight: 600;
    font-size: 0.88rem;
  }
  .status-badge.pending  { color: #e67e22; }
  .status-badge.process  { color: #3498db; }
  .status-badge.approved { color: #27ae60; }
  .status-badge.cancelled { color: #e74c3c; }

  .btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 7px 14px;
    border-radius: 8px;
    font-family: 'Prompt', sans-serif;
    font-size: 0.83rem;
    font-weight: 600;
    cursor: pointer;
    border: none;
    transition: background 0.15s, transform 0.1s;
  }
  .btn:active { transform: scale(0.97); }

  .btn-blue {
    background: var(--purple-btn);
    color: var(--white);
  }
  .btn-blue:hover { background: var(--purple-btn-dark); }

  .btn-green {
    background: var(--teal);
    color: var(--white);
  }
  .btn-green:hover { background: var(--teal-dark); }

  .btn-gray {
    background: #b0bec5;
    color: var(--white);
  }
  .btn-gray:hover { background: #90a4ae; }

  .btn-course { background: #C8E6C9; color: #1B5E20; }
  .btn-course:hover { background: #A5D6A7; }

  /* COURSE MODAL */
  #courseModal .modal { 
    max-width: 620px; 
  }

  .course-table { 
    width:100%; 
    border-collapse:collapse; 
    margin:12px 0; 
    font-size:14px; 
  }

  .course-table th { 
    background:#E8F5E9; 
    padding:10px 12px; 
    text-align:center; 
    font-family:'Kanit',sans-serif; 
    font-weight:600; 
    border-bottom:2px solid #A5D6A7; 
  }

  .course-table td { 
    padding:10px 12px; 
    border-top:1px solid #f0f0f0; 
    text-align:center; 
  }

  .course-table tr:hover td { 
    background:#F9FBE7; 
  }

  .btn-del-course { 
    background:#FFCDD2; 
    border:none; 
    padding:4px 12px; 
    border-radius:12px; 
    font-size:12px; 
    font-weight:600; 
    color:#b71c1c; 
    cursor:pointer; 
    transition:0.2s; 
  }

  .btn-del-course:hover { 
    background:#EF9A9A; 
  }

  .add-course-bar { 
    display:flex; 
    gap:10px; 
    margin-top:16px; 
    align-items:flex-end; 
    flex-wrap:wrap; 
    background:#f9f9f9; 
    padding:14px; 
    border-radius:12px; 
  }

  .add-course-bar select, .add-course-bar input { 
    padding:8px 12px; 
    border:1px solid #ddd; 
    border-radius:8px; 
    font-family:'Prompt',sans-serif; 
    font-size:14px; 
    outline:none; 
  }

  .add-course-bar select:focus, .add-course-bar input:focus { 
    border-color:#A5D6A7; 
  }

  .btn-add-course { 
    background:linear-gradient(135deg,#66BB6A,#43A047); 
    color:#fff; 
    border:none; 
    padding:9px 20px; 
    border-radius:8px; 
    font-family:'Prompt',sans-serif; 
    font-weight:600; 
    font-size:14px; 
    cursor:pointer; 
    transition:0.2s; 
    white-space:nowrap; 
  }

  .btn-add-course:hover { 
    opacity:0.9; 
    transform:translateY(-1px); 
  }

  .course-msg { 
    font-size:13px; 
    color:#e53935; 
    margin-top:8px; 
    min-height:18px; 
  }

  /* Navigation */
  .nav-row {
    display: flex;
    justify-content: space-between;
    margin-top: 28px;
  }

  /* Modal */
  .modal-overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,0.35);
    z-index: 100;
    align-items: center;
    justify-content: center;
  }
  .modal-overlay.active { display: flex; }

  .modal {
    background: #fff0f0;
    border-radius: 16px;
    padding: 36px 32px;
    max-width: 540px;
    width: 95%;
    position: relative;
    box-shadow: 0 8px 40px rgba(0,0,0,0.18);
    animation: fadeIn 0.2s ease;
  }

  @keyframes fadeIn {
    from { opacity: 0; transform: scale(0.97); }
    to   { opacity: 1; transform: scale(1); }
  }

  .modal-close {
    position: absolute;
    top: 14px;
    right: 18px;
    font-size: 1.3rem;
    cursor: pointer;
    color: #e74c3c;
    background: none;
    border: none;
    font-weight: 700;
  }

  .modal h3 {
    font-size: 1.15rem;
    font-weight: 700;
    margin-bottom: 18px;
    padding-bottom: 12px;
    border-bottom: 1px solid #e0c0c0;
  }

  .modal-info p {
    font-size: 0.93rem;
    margin-bottom: 10px;
    line-height: 1.6;
  }

  .modal-info p strong { font-weight: 700; }

  .pdf-btn {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: #00bcd4;
    color: #fff;
    padding: 8px 16px;
    border-radius: 8px;
    font-size: 0.88rem;
    font-weight: 600;
    text-decoration: none;
    margin-bottom: 14px;
    transition: background 0.15s;
  }
  .pdf-btn:hover { background: #0097a7; }

  .modal label {
    font-size: 0.9rem;
    font-weight: 600;
    display: block;
    margin-bottom: 6px;
    margin-top: 12px;
  }

  .modal select,
  .modal textarea {
    width: 100%;
    padding: 10px 14px;
    border: 1px solid #ddd;
    border-radius: 8px;
    font-family: 'Prompt', sans-serif;
    font-size: 0.9rem;
    background: #fff;
    margin-top: 4px;
  }

  .modal textarea {
    height: 110px;
    resize: vertical;
  }

  .modal-footer {
    display: flex;
    justify-content: flex-end;
    gap: 12px;
    margin-top: 20px;
  }

  .no-data {
    text-align: center;
    color: var(--muted);
    padding: 40px;
    font-size: 0.95rem;
  }

  @media (max-width: 600px) {
    .stats-grid { grid-template-columns: 1fr; }
    .profile-row { flex-direction: column; align-items: center; }
    .field-row { flex-direction: column; align-items: flex-start; }
    .field-row label { min-width: unset; }
  }
</style>
</head>
<body>
 
<!-- ── Header: Logo, Nav Links, Logout ── -->
<header>
    <div class="logo">
        <a href="https://swu.ac.th/" target="_blank">
            <img src="../homepage_pic/SWU_Logo_TH_Color.png" alt="SWU" class="logo-img">
        </a>
    </div>
    <div class="nav-links">
        <!-- anchor link เพื่อ scroll ไปยังแต่ละ section -->
        <a href="#home"     class="nav-item">ข้อมูลส่วนตัว</a>
        <a href="#stats"    class="nav-item">ภาพรวม</a>
        <a href="#students" class="nav-item">รายชื่อนิสิต</a>
    </div>
    <a href="../index.html"><button class="logout-btn">LOG OUT</button></a>
</header>
 
<div class="container">
 
  <!-- ── SECTION: ข้อมูลส่วนตัวอาจารย์ ── -->
  <div class="profile-card" id="home">
    <div class="profile-img-wrap">
      <img src="../homepage_pic/teacher_pic.png" alt="teacher photo">
      <p class="profile-welcome">ยินดีต้อนรับนะคะ</p>
    </div>
 
    <div class="profile-fields">
      <!-- แสดงชื่ออาจารย์ที่ดึงจากฐานข้อมูล -->
      <div class="field-row">
        <label>สวัสดี อาจารย์ :</label>
        <div class="field-value" style="font-family:'Kanit'; font-size:16px; font-weight:600; color:#1B5E20;"><?= htmlspecialchars($teacher_full_name) ?></div>
      </div>
      <div class="field-row">
        <label>อีเมล :</label>
        <div class="field-value"><?= htmlspecialchars($teacher['email'] ?? '-') ?></div>
      </div>
      <div class="field-row">
        <label>เบอร์โทร :</label>
        <div class="field-value"><?php
            // เบอร์โทรในฐานข้อมูลอาจเก็บ 9 หลัก → เพิ่ม 0 นำหน้า
            $phone = $teacher['phone'] ?? '-';
            if ($phone !== '-' && strlen($phone) === 9) $phone = '0' . $phone;
            echo htmlspecialchars($phone);
        ?></div>
      </div>
      <div class="field-row">
        <label>อาจารย์ที่ปรึกษาชั้นปี :</label>
        <div class="field-value" style="color:#388E3C; font-weight:600;">ชั้นปีที่ <?= htmlspecialchars($max_year) ?></div>
      </div>
    </div>
  </div>
 
  <!-- ── SECTION: การ์ดสรุปสถิติ 3 ใบ ── -->
  <div class="stats-grid" id="stats">
    <div class="stat-card orange">
      <div class="stat-label">รับเรื่องเข้าระบบ</div>
      <div class="stat-number"><?= $wait_count ?></div>
    </div>
    <div class="stat-card blue">
      <div class="stat-label">อาจารย์อนุมัติแล้ว</div>
      <div class="stat-number"><?= $incomplete_count ?></div>
    </div>
    <div class="stat-card teal">
      <div class="stat-label">ฝึกงานเสร็จสิ้น</div>
      <div class="stat-number"><?= $approved_count ?></div>
    </div>
  </div>
 
  <!-- ── SECTION: ตารางรายชื่อนิสิตในที่ปรึกษา ── -->
  <div class="table-section" id="students">
    <h3>รายชื่อนิสิตที่ปรึกษา</h3>
 
    <?php if (empty($advisees)): ?>
      <div class="no-data">ยังไม่มีนิสิตในที่ปรึกษา</div>
 
    <?php else:
      // จัดกลุ่มนิสิตตามชั้นปี เพื่อแยกแสดงในตารางแต่ละกลุ่ม
      $by_year = [];
      foreach ($advisees as $student) {
          $yr = $student['year_level'] ?? 'ไม่ระบุ';
          $by_year[$yr][] = $student;
      }
      ksort($by_year); // เรียงจากปีน้อยไปมาก
 
      foreach ($by_year as $yr => $students): ?>
 
      <div style="margin-bottom:32px;">
        <!-- หัวข้อกลุ่มชั้นปี พร้อมจำนวนนิสิต -->
        <div style="display:inline-flex; align-items:center; gap:10px; background:linear-gradient(135deg,#E8EAF6,#C5CAE9); border-radius:12px; padding:8px 20px; margin-bottom:14px; font-family:'Kanit',sans-serif; font-weight:700; font-size:16px; color:#283593;">
          🎓 ชั้นปีที่ <?= htmlspecialchars($yr) ?>
          <span style="background:#fff;color:#3949AB;border-radius:20px;padding:2px 12px;font-size:13px;font-weight:600;">
            <?= count($students) ?> คน
          </span>
        </div>
 
        <!-- แจ้งเตือนถ้านิสิตยังไม่ถึงปี 4 (ยังลงทะเบียนฝึกงานไม่ได้) -->
        <?php if ((int)$yr < 4): ?>
        <div style="background:linear-gradient(135deg,#FFF8E1,#FFF3E0); border-left:4px solid #FFB74D; border-radius:12px; padding:12px 20px; margin-bottom:12px; font-size:14px; color:#E65100; display:flex; align-items:center; gap:10px;">
          🔒 นิสิตชั้นปีที่ <?= htmlspecialchars($yr) ?> ยังไม่สามารถลงทะเบียนฝึกงานได้ (เปิดสำหรับชั้นปีที่ 4 เท่านั้น)
        </div>
        <?php endif; ?>
 
        <div class="table-wrapper">
          <table>
            <thead>
              <tr>
                <th>รหัสนิสิต</th>
                <th>ชื่อ – สกุล</th>
                <th>✅ สถานะฝึกงาน</th>
                <th>📄 เอกสารที่ส่ง</th>
                <th>🔥 หมายเหตุ</th>
                <th>ตรวจสอบ</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($students as $student):
                // ดึงข้อมูลคำขอฝึกงานของนิสิตคนนี้จาก request_map (null ถ้ายังไม่ส่ง)
                $req = $request_map[$student['student_id']] ?? null;
 
                // กำหนด CSS class และ text สำหรับแสดงสถานะ
                $status_class = 'no-request';
                $status_text  = '-';
                $company_name = '-';
 
                if ($req) {
                  $company_name = $req['company_name'];
                  if ($req['status'] === 'รับเรื่องเข้าระบบ') {
                    $status_class = 'pending'; $status_text = 'รับเรื่องเข้าระบบ';
                  } elseif ($req['status'] === 'อาจารย์ที่ปรึกษาอนุมัติ') {
                    $status_class = 'process'; $status_text = 'อาจารย์อนุมัติ';
                  } elseif ($req['status'] === 'ออกใบส่งตัวแล้ว') {
                    $status_class = 'approved'; $status_text = 'ออกใบส่งตัวแล้ว';
                  } elseif ($req['status'] === 'ฝึกงานเสร็จสิ้น') {
                    $status_class = 'approved'; $status_text = 'ฝึกงานเสร็จสิ้น';
                  } elseif ($req['status'] === 'ยกเลิก') {
                    $status_class = 'cancelled'; $status_text = 'ยกเลิก';
                  }
                }
 
                // เตรียมข้อมูลสำหรับส่งเข้า Modal (encode เป็น JSON แล้วฝังใน onclick)
                $modal_data = [
                  'request_id'   => $req['request_id'] ?? '',
                  'student_id'   => $student['student_id'],
                  'full_name'    => $student['full_name'],
                  'company_name' => $company_name,
                  'position'     => $req['position'] ?? '',
                  'pdf_path'     => $req['pdf_path'] ?? '',
                  'status'       => $req['status'] ?? '',
                  'remark'       => $req['remark'] ?? '',
                ];
              ?>
              <tr>
                <td><?= htmlspecialchars($student['student_id']) ?></td>
                <td><?= htmlspecialchars($student['full_name']) ?></td>
                <td><?= htmlspecialchars($company_name) ?></td>
                <td class="center">
                  <span class="status-badge <?= $status_class ?>"><?= $status_text ?></span>
                </td>
                <td class="center"><?= ($req && $req['remark']) ? htmlspecialchars($req['remark']) : '-' ?></td>
                <td class="center">
                  <?php if ($req): ?>
                  <!-- ปุ่ม "ตรวจสอบ" เปิด Modal พร้อมข้อมูลนิสิตคนนี้ -->
                  <button class="btn btn-blue"
                    onclick='openModal(<?= htmlspecialchars(json_encode($modal_data), ENT_QUOTES) ?>)'>
                    🔵 ตรวจสอบ
                  </button>
                  <!-- ปุ่ม "วิชา" เปิด Course Modal -->
                  <button class="btn btn-course"
                    onclick="openCourseModal('<?= htmlspecialchars($student['student_id']) ?>','<?= htmlspecialchars($student['full_name']) ?>')">
                    📚 วิชา
                  </button>
                  <?php else: ?>
                  <!-- ถ้านิสิตยังไม่ยื่นคำขอ ให้แสดงเฉพาะปุ่มวิชา -->
                  <button class="btn btn-course"
                    onclick="openCourseModal('<?= htmlspecialchars($student['student_id']) ?>','<?= htmlspecialchars($student['full_name']) ?>')">
                    📚 วิชา
                  </button>
                  <span style="color:#aaa;font-size:0.82rem;display:block;">ยังไม่ยื่นคำขอ</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endforeach; endif; ?>
  </div>
 
</div><!-- end .container -->
 
<!-- ════════════════════════════════════════════════
     Modal: ตรวจสอบใบคำขอฝึกงานและอัปเดตสถานะ
     ════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modalOverlay">
  <div class="modal">
    <button class="modal-close" onclick="closeModal()">✕</button>
    <h3>🔍 ตรวจสอบใบคำขอฝึกงาน</h3>
 
    <!-- แสดงข้อมูลนิสิตและคำขอ (ค่าจะถูก inject โดย JS openModal()) -->
    <div class="modal-info">
      <p><strong>ชื่อ-นามสกุล:</strong> <span id="m_name"></span></p>
      <p><strong>รหัสนิสิต:</strong>    <span id="m_sid"></span></p>
      <p><strong>บริษัท:</strong>        <span id="m_company"></span></p>
      <p><strong>ตำแหน่ง:</strong>       <span id="m_position"></span></p>
      <p>
        <strong>เอกสาร PDF:</strong>
        <!-- ปุ่มเปิด PDF ในแท็บใหม่ -->
        <a href="#" id="m_pdf_link" class="pdf-btn" target="_blank">📁 เปิดในแท็บใหม่</a>
      </p>
      <!-- iframe แสดง PDF Preview -->
      <div id="m_pdf_viewer" style="display:none; margin-top:10px;">
        <iframe id="m_pdf_iframe" src="" width="100%" height="250px" style="border: 1px solid #ddd; border-radius: 8px;"></iframe>
      </div>
      <!-- แสดงถ้าไม่มี PDF แนบ -->
      <div id="m_pdf_none" style="display:none; color:#aaa; font-size:0.85rem; margin-top:6px;">
        ⚠️ นิสิตยังไม่ได้แนบไฟล์ PDF
      </div>
    </div>
 
    <!-- ฟอร์มอัปเดตสถานะ POST ไป PHP ด้านบน -->
    <form method="POST">
      <input type="hidden" name="update_request" value="1">
      <input type="hidden" name="request_id" id="m_req_id">
 
      <label>สถานะการอนุมัติ:</label>
      <select name="status" id="m_status">
        <option value="รับเรื่องเข้าระบบ">รับเรื่องเข้าระบบ</option>
        <option value="อาจารย์ที่ปรึกษาอนุมัติ">อาจารย์ที่ปรึกษาอนุมัติ</option>
        <option value="ออกใบส่งตัวแล้ว">ออกใบส่งตัวแล้ว</option>
        <option value="ฝึกงานเสร็จสิ้น">ฝึกงานเสร็จสิ้น</option>
        <option value="ยกเลิก">ยกเลิก</option>
      </select>
 
      <label>หมายเหตุ (พิมพ์ได้ที่นี่):</label>
      <textarea name="remark" id="m_remark" placeholder="ใส่เหตุผลกรณีไม่อนุมัติ หรือคำแนะนำเพิ่มเติม ..."></textarea>
 
      <div class="modal-footer">
        <button type="button" class="btn btn-gray" onclick="closeModal()">ยกเลิก</button>
        <button type="submit" class="btn btn-green">💾 บันทึกและอนุมัติ</button>
      </div>
    </form>
  </div>
</div>
 
<!-- ════════════════════════════════════════════════
     Modal: จัดการรายวิชาของนิสิต (AJAX-based)
     ════════════════════════════════════════════════ -->
<div class="modal-overlay" id="courseModal">
  <div class="modal" style="max-width:640px;">
    <button class="modal-close" onclick="closeCourseModal()">✕</button>
    <h3>📚 จัดการรายวิชา</h3>
    <!-- ชื่อนิสิตจะถูก inject โดย JS openCourseModal() -->
    <p id="course-student-name" style="font-family:'Kanit',sans-serif;font-size:16px;font-weight:600;color:#333;margin-bottom:16px;"></p>
 
    <!-- ตารางรายวิชาที่ลงทะเบียนอยู่ (โหลดผ่าน AJAX) -->
    <div id="course-list-wrap">
      <table class="course-table">
        <thead>
          <tr><th>รหัสวิชา</th><th>ชื่อวิชา</th><th>หน่วยกิต</th><th>เทอม</th><th>ปี</th><th>ลบ</th></tr>
        </thead>
        <tbody id="course-tbody">
          <tr><td colspan="6" style="color:#bbb;padding:20px;">กำลังโหลด...</td></tr>
        </tbody>
      </table>
    </div>
 
    <!-- Form เพิ่มวิชาใหม่ -->
    <div class="add-course-bar">
      <div>
        <label style="font-size:13px;color:#777;display:block;margin-bottom:4px;">วิชา</label>
        <!-- Dropdown แสดงวิชาทั้งหมดจากตาราง courses -->
        <select id="add-course-select" style="min-width:220px;">
          <?php foreach ($all_courses as $c): ?>
          <option value="<?= htmlspecialchars($c['course_id']) ?>">
            <?= htmlspecialchars($c['course_id']) ?> — <?= htmlspecialchars($c['course_name']) ?> (<?= $c['credits'] ?> หน่วยกิต)
          </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label style="font-size:13px;color:#777;display:block;margin-bottom:4px;">เทอม</label>
        <select id="add-semester">
          <option value="1">1</option>
          <option value="2">2</option>
          <option value="3">3</option>
        </select>
      </div>
      <div>
        <label style="font-size:13px;color:#777;display:block;margin-bottom:4px;">ปีการศึกษา</label>
        <input type="text" id="add-year" value="2568" style="width:80px;">
      </div>
      <button class="btn-add-course" onclick="addCourse()">➕ เพิ่มวิชา</button>
    </div>
    <!-- แสดง error message เมื่อเพิ่มวิชาซ้ำ -->
    <div class="course-msg" id="course-msg"></div>
  </div>
</div>
 
<script>
// ─────────────────────────────────────────────
// openModal(): เปิด Modal ตรวจสอบคำขอ พร้อม inject ข้อมูลนิสิต
// @param req - object ข้อมูลคำขอจาก PHP json_encode
// ─────────────────────────────────────────────
function openModal(req) {
  document.getElementById('m_name').textContent     = req.full_name || '-';
  document.getElementById('m_sid').textContent      = req.student_id || req.sid || '-';
  document.getElementById('m_company').textContent  = req.company_name || '-';
  document.getElementById('m_position').textContent = req.position || '-';
  document.getElementById('m_req_id').value         = req.request_id;
  document.getElementById('m_remark').value         = req.remark || '';
 
  const pdfLink   = document.getElementById('m_pdf_link');
  const pdfViewer = document.getElementById('m_pdf_viewer');
  const pdfIframe = document.getElementById('m_pdf_iframe');
  const pdfNone   = document.getElementById('m_pdf_none');
 
  if (req.pdf_path) {
    // สร้าง URL สำหรับเปิด PDF: ดึงแค่ชื่อไฟล์แล้ว prepend ด้วย path ของ uploads
    const filename = req.pdf_path.split('/').pop();
    const pdfUrl = req.pdf_path.startsWith('http') ? req.pdf_path : '../uploads/' + filename;
    pdfLink.href = pdfUrl;
    pdfLink.style.display = 'inline-flex';
    pdfIframe.src = pdfUrl;
    pdfViewer.style.display = 'block';
    pdfNone.style.display = 'none';
  } else {
    // ถ้าไม่มี PDF ให้ซ่อนปุ่มและแสดงข้อความแจ้ง
    pdfLink.style.display = 'none';
    pdfViewer.style.display = 'none';
    pdfNone.style.display = 'block';
    pdfIframe.src = '';
  }
 
  // Set ค่า select ตามสถานะปัจจุบัน
  const sel = document.getElementById('m_status');
  sel.value = req.status || 'รับเรื่องเข้าระบบ';
 
  document.getElementById('modalOverlay').classList.add('active'); // แสดง Modal
}
 
function closeModal() {
  document.getElementById('modalOverlay').classList.remove('active'); // ซ่อน Modal
}
 
// ปิด Modal เมื่อคลิก overlay (พื้นหลังดำ)
document.getElementById('modalOverlay').addEventListener('click', function(e) {
  if (e.target === this) closeModal();
});
 
// ─────────────────────────────────────────────
// Course Modal Functions
// ─────────────────────────────────────────────
let _currentStudentId = ''; // เก็บ student_id ของนิสิตที่กำลังดูอยู่
 
// เปิด Course Modal และโหลดวิชาของนิสิตที่เลือก
function openCourseModal(studentId, studentName) {
  _currentStudentId = studentId;
  document.getElementById('course-student-name').textContent = '👤 ' + studentName + ' (' + studentId + ')';
  document.getElementById('courseModal').classList.add('active');
  document.getElementById('course-msg').textContent = '';
  loadCourses(studentId); // โหลดรายวิชาผ่าน AJAX
}
 
function closeCourseModal() {
  document.getElementById('courseModal').classList.remove('active');
}
 
// โหลดรายวิชาผ่าน AJAX GET → PHP handler ด้านบน
function loadCourses(studentId) {
  document.getElementById('course-tbody').innerHTML = '<tr><td colspan="6" style="color:#bbb;padding:20px;text-align:center;">กำลังโหลด...</td></tr>';
  fetch('view_all.php?ajax=get_courses&student_id=' + encodeURIComponent(studentId))
    .then(r => r.json())
    .then(data => {
      const tbody = document.getElementById('course-tbody');
      if (!data.length) {
        tbody.innerHTML = '<tr><td colspan="6" style="color:#bbb;padding:20px;text-align:center;">ยังไม่มีรายวิชา</td></tr>';
        return;
      }
      // สร้าง HTML row สำหรับแต่ละวิชา
      tbody.innerHTML = data.map(row => `
        <tr>
          <td><strong>${row.course_id}</strong></td>
          <td style="text-align:left">${row.course_name}</td>
          <td>${row.credits}</td>
          <td>เทอม ${row.semester}</td>
          <td>${row.year}</td>
          <td><button class="btn-del-course" onclick="delCourse('${row.en_id}')">🗑️ ลบ</button></td>
        </tr>
      `).join('');
    });
}
 
// เพิ่มวิชาผ่าน AJAX POST → PHP handler ด้านบน
function addCourse() {
  const courseId = document.getElementById('add-course-select').value;
  const semester = document.getElementById('add-semester').value;
  const year     = document.getElementById('add-year').value;
  const msg      = document.getElementById('course-msg');
  msg.textContent = '';
 
  const fd = new FormData();
  fd.append('ajax_add_course', '1');
  fd.append('student_id', _currentStudentId);
  fd.append('course_id',  courseId);
  fd.append('semester',   semester);
  fd.append('year',       year);
 
  fetch('view_all.php', { method:'POST', body:fd })
    .then(r => r.json())
    .then(res => {
      if (res.ok) {
        loadCourses(_currentStudentId); // reload ตาราง
      } else {
        msg.textContent = '⚠️ ' + (res.msg || 'เกิดข้อผิดพลาด');
      }
    });
}
 
// ลบวิชาผ่าน AJAX POST
function delCourse(enId) {
  if (!confirm('ต้องการลบวิชานี้ออกจากรายการ?')) return;
  const fd = new FormData();
  fd.append('ajax_del_course', '1');
  fd.append('en_id', enId);
  fetch('view_all.php', { method:'POST', body:fd })
    .then(() => loadCourses(_currentStudentId)); // reload ตารางหลังลบ
}
 
// ปิด Course Modal เมื่อคลิก overlay
document.getElementById('courseModal').addEventListener('click', function(e) {
  if (e.target === this) closeCourseModal();
});
 
// ─────────────────────────────────────────────
// Nav Active State: highlight link ของ section ที่กำลัง scroll อยู่
// ─────────────────────────────────────────────
const navItems = document.querySelectorAll('.nav-item');
 
navItems.forEach(link => {
    link.addEventListener('click', function(e) {
        e.preventDefault();
        const targetId = this.getAttribute('href').replace('#', '');
        const target = document.getElementById(targetId);
        if (target) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        navItems.forEach(l => l.classList.remove('active'));
        this.classList.add('active');
    });
});
 
// ใช้ scroll event ตรวจว่า section ไหนอยู่ใน viewport แล้ว highlight nav link นั้น
const sectionIds = ['home', 'stats', 'students'];
window.addEventListener('scroll', () => {
    let current = '';
    sectionIds.forEach(id => {
        const el = document.getElementById(id);
        if (el && el.getBoundingClientRect().top <= 120) current = id;
    });
    navItems.forEach(l => {
        l.classList.toggle('active', !!current && l.getAttribute('href') === '#' + current);
    });
});
</script>
</body>
</html>