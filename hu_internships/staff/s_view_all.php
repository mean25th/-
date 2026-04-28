<?php
// เริ่ม session เพื่อให้สามารถใช้ตัวแปร $_SESSION ได้
session_start();

// โหลดไฟล์เชื่อมต่อฐานข้อมูล (PDO connection อยู่ในตัวแปร $conn)
require_once '../includes/db_connect.php';

// ตรวจสอบสิทธิ์: ถ้าไม่ได้ login หรือ role ไม่ใช่ 'admin' → redirect ไปหน้า login ทันที
if (!isset($_SESSION['u_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../login.php");
    exit();
}

// เก็บ u_id ของ admin ที่ login อยู่
$u_id = $_SESSION['u_id'];

// ===== AJAX: ดึงรายวิชาของนิสิต =====
// รับ request แบบ GET?ajax=get_courses&student_id=xxx → คืน JSON รายวิชาของนิสิตคนนั้น
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_courses') {
    $sid = $_GET['student_id'] ?? ''; // รหัสนิสิตที่ต้องการดึงวิชา

    // Query ดึง enrollment พร้อม JOIN กับตาราง courses เพื่อได้ชื่อวิชาและหน่วยกิต
    $rows = $conn->prepare("
        SELECT e.en_id, e.course_id, c.course_name, c.credits, e.semester, e.year
        FROM enrollments e JOIN courses c ON e.course_id = c.course_id
        WHERE e.student_id = :sid ORDER BY e.year, e.semester, e.course_id
    ");
    $rows->execute(['sid' => $sid]);

    // ส่งกลับเป็น JSON array
    header('Content-Type: application/json');
    echo json_encode($rows->fetchAll(PDO::FETCH_ASSOC));
    exit();
}

// ===== AJAX: เพิ่มรายวิชา =====
// รับ POST ที่มี field ajax_add_course → เพิ่มวิชาให้นิสิต (เช็คซ้ำก่อน)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_add_course'])) {
    $sid       = $_POST['student_id'];          // รหัสนิสิต
    $course_id = $_POST['course_id'];           // รหัสวิชาที่ต้องการเพิ่ม
    $semester  = $_POST['semester'] ?? '1';     // เทอม (default = 1)
    $year      = $_POST['year'] ?? '2568';      // ปีการศึกษา (default = 2568)

    // ตรวจสอบว่านิสิตลงวิชานี้ไปแล้วหรือยัง
    $chk = $conn->prepare("SELECT en_id FROM enrollments WHERE student_id=:s AND course_id=:c");
    $chk->execute(['s'=>$sid,'c'=>$course_id]);

    if ($chk->fetch()) {
        // ถ้าลงซ้ำ → คืน JSON ok:false พร้อม error message
        echo json_encode(['ok'=>false,'msg'=>'นิสิตลงทะเบียนวิชานี้แล้ว']);
    } else {
        // สร้าง en_id แบบ unique โดยใช้ uniqid() และแปลงเป็นตัวพิมพ์ใหญ่
        $en_id = 'EN' . strtoupper(uniqid('',true));

        // INSERT enrollment ใหม่
        $conn->prepare("INSERT INTO enrollments (en_id,student_id,course_id,semester,year) VALUES (:en,:s,:c,:sem,:y)")
             ->execute(['en'=>$en_id,'s'=>$sid,'c'=>$course_id,'sem'=>$semester,'y'=>$year]);

        // คืน JSON ok:true เมื่อสำเร็จ
        echo json_encode(['ok'=>true]);
    }
    exit();
}

// ===== AJAX: ลบรายวิชา =====
// รับ POST ที่มี field ajax_del_course → ลบ enrollment ตาม en_id
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_del_course'])) {
    $en_id = $_POST['en_id']; // ID ของ enrollment ที่ต้องการลบ
    $conn->prepare("DELETE FROM enrollments WHERE en_id=:en")->execute(['en'=>$en_id]);
    echo json_encode(['ok'=>true]);
    exit();
}

// ดึงวิชาทั้งหมดจากตาราง courses สำหรับใส่ใน dropdown เพิ่มวิชา
$all_courses = $conn->query("SELECT course_id, course_name, credits FROM courses ORDER BY course_id")->fetchAll(PDO::FETCH_ASSOC);

// ===== HANDLE DELETE STUDENT =====
// รับ POST delete_student → ลบนิสิตและ user account ที่เชื่อมกัน
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_student'])) {
    $sid = $_POST['student_id'];

    // ดึง u_id ของนิสิตก่อนลบ (เพื่อลบ user ทีหลัง)
    $stmt = $conn->prepare("SELECT u_id FROM students WHERE student_id=:sid");
    $stmt->execute(['sid'=>$sid]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    // ลบข้อมูลที่เกี่ยวข้องตามลำดับ (FK constraint): internship_requests → students → users
    $conn->prepare("DELETE FROM internship_requests WHERE student_id=:sid")->execute(['sid'=>$sid]);
    $conn->prepare("DELETE FROM students WHERE student_id=:sid")->execute(['sid'=>$sid]);
    if ($row) $conn->prepare("DELETE FROM users WHERE u_id=:uid")->execute(['uid'=>$row['u_id']]);

    // redirect กลับพร้อม query string บอกว่า deleted
    header("Location: s_view_all.php?tab=student&msg=deleted"); exit();
}

// ===== HANDLE DELETE TEACHER =====
// รับ POST delete_teacher → ลบอาจารย์และ user account ที่เชื่อมกัน
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_teacher'])) {
    $tid = $_POST['teacher_id'];

    // ดึง u_id ของอาจารย์ก่อนลบ
    $stmt = $conn->prepare("SELECT u_id FROM teachers WHERE teacher_id=:tid");
    $stmt->execute(['tid'=>$tid]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    // ลบตาราง teachers แล้วลบ users
    $conn->prepare("DELETE FROM teachers WHERE teacher_id=:tid")->execute(['tid'=>$tid]);
    if ($row) $conn->prepare("DELETE FROM users WHERE u_id=:uid")->execute(['uid'=>$row['u_id']]);

    header("Location: s_view_all.php?tab=teacher&msg=deleted"); exit();
}

// ===== HANDLE DELETE STAFF =====
// รับ POST delete_staff → ลบเจ้าหน้าที่และ user account ที่เชื่อมกัน
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_staff'])) {
    $stid = $_POST['staff_id'];

    // ดึง u_id ของเจ้าหน้าที่ก่อนลบ
    $stmt = $conn->prepare("SELECT u_id FROM staffs WHERE staff_id=:stid");
    $stmt->execute(['stid'=>$stid]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    // ลบตาราง staffs แล้วลบ users
    $conn->prepare("DELETE FROM staffs WHERE staff_id=:stid")->execute(['stid'=>$stid]);
    if ($row) $conn->prepare("DELETE FROM users WHERE u_id=:uid")->execute(['uid'=>$row['u_id']]);

    header("Location: s_view_all.php?tab=staff&msg=deleted"); exit();
}

// ===== HANDLE ADD STUDENT =====
// รับ POST add_student → สร้าง user account + ข้อมูลนิสิตใหม่
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_student'])) {
    try {
        // สร้าง u_id โดยใช้ prefix "is" + student_id (เช่น is63123480)
        $u_id_new = 'is' . $_POST['student_id'];

        // INSERT user ก่อน แล้วค่อย INSERT student (เพราะ student.u_id เป็น FK ไปหา users)
        $conn->prepare("INSERT INTO users (u_id, username, password, role) VALUES (:uid,:uname,:pw,'student')")
             ->execute(['uid'=>$u_id_new,'uname'=>$_POST['username'],'pw'=>$_POST['password']]);

        $conn->prepare("INSERT INTO students (student_id, u_id, full_name, year_level, major, gpa, advisor, email, phone) VALUES (:sid,:uid,:n,:y,:m,:g,:a,:e,:p)")
             ->execute(['sid'=>$_POST['student_id'],'uid'=>$u_id_new,'n'=>$_POST['full_name'],'y'=>$_POST['year_level'],'m'=>$_POST['major'],'g'=>$_POST['gpa'],'a'=>$_POST['advisor'],'e'=>$_POST['email'],'p'=>$_POST['phone']]);

        header("Location: s_view_all.php?tab=student&msg=added"); exit();
    } catch (Exception $e) {
        // เก็บ error message ไว้แสดงใน HTML (เช่น กรณี student_id ซ้ำ)
        $add_error = "เกิดข้อผิดพลาด: " . $e->getMessage();
    }
}

// ===== HANDLE ADD TEACHER =====
// รับ POST add_teacher → สร้าง user account + ข้อมูลอาจารย์ใหม่
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_teacher'])) {
    try {
        // สร้าง u_id โดยใช้ prefix "tl" + teacher_id (เช่น tl94258546743)
        $u_id_new = 'tl' . $_POST['teacher_id'];

        $conn->prepare("INSERT INTO users (u_id, username, password, role) VALUES (:uid,:uname,:pw,'teacher')")
             ->execute(['uid'=>$u_id_new,'uname'=>$_POST['username'],'pw'=>$_POST['password']]);

        $conn->prepare("INSERT INTO teachers (teacher_id, u_id, first_name, last_name, email, phone) VALUES (:tid,:uid,:fn,:ln,:e,:p)")
             ->execute(['tid'=>$_POST['teacher_id'],'uid'=>$u_id_new,'fn'=>$_POST['first_name'],'ln'=>$_POST['last_name'],'e'=>$_POST['email'],'p'=>$_POST['phone']]);

        header("Location: s_view_all.php?tab=teacher&msg=added"); exit();
    } catch (Exception $e) {
        $add_error = "เกิดข้อผิดพลาด: " . $e->getMessage();
    }
}

// ===== HANDLE ADD STAFF =====
// รับ POST add_staff → สร้าง user account (role='admin') + ข้อมูลเจ้าหน้าที่ใหม่
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_staff'])) {
    try {
        // สร้าง u_id โดยใช้ prefix "ADM" + staff_id (เช่น ADM69110002)
        $u_id_new = 'ADM' . $_POST['staff_id'];

        // เจ้าหน้าที่จะได้ role 'admin' ในระบบ
        $conn->prepare("INSERT INTO users (u_id, username, password, role) VALUES (:uid,:uname,:pw,'admin')")
             ->execute(['uid'=>$u_id_new,'uname'=>$_POST['username'],'pw'=>$_POST['password']]);

        $conn->prepare("INSERT INTO staffs (staff_id, u_id, first_name, last_name, department, email, phone) VALUES (:stid,:uid,:fn,:ln,:d,:e,:p)")
             ->execute(['stid'=>$_POST['staff_id'],'uid'=>$u_id_new,'fn'=>$_POST['first_name'],'ln'=>$_POST['last_name'],'d'=>$_POST['department'],'e'=>$_POST['email'],'p'=>$_POST['phone']]);

        header("Location: s_view_all.php?tab=staff&msg=added"); exit();
    } catch (Exception $e) {
        $add_error = "เกิดข้อผิดพลาด: " . $e->getMessage();
    }
}

// ===== HANDLE UPDATE STUDENT =====
// รับ POST update_student → อัปเดตข้อมูลนิสิตและ user account
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_student'])) {
    $sid = $_POST['student_id'];

    // อัปเดตตาราง students
    $conn->prepare("UPDATE students SET full_name=:n, year_level=:y, major=:m, gpa=:g, advisor=:a, email=:e, phone=:p WHERE student_id=:sid")
         ->execute(['n'=>$_POST['full_name'],'y'=>$_POST['year_level'],'m'=>$_POST['major'],'g'=>$_POST['gpa'],'a'=>$_POST['advisor'],'e'=>$_POST['email'],'p'=>$_POST['phone'],'sid'=>$sid]);

    // อัปเดต username/password ใน users โดย subquery หา u_id จาก student_id
    $conn->prepare("UPDATE users SET username=:u, password=:pw WHERE u_id=(SELECT u_id FROM students WHERE student_id=:sid)")
         ->execute(['u'=>$_POST['username'],'pw'=>$_POST['password'],'sid'=>$sid]);

    header("Location: s_view_all.php?tab=student&msg=saved"); exit();
}

// ===== HANDLE UPDATE TEACHER =====
// รับ POST update_teacher → อัปเดตข้อมูลอาจารย์และ user account
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_teacher'])) {
    $tid = $_POST['teacher_id'];

    // อัปเดตตาราง teachers
    $conn->prepare("UPDATE teachers SET first_name=:fn, last_name=:ln, email=:e, phone=:p WHERE teacher_id=:tid")
         ->execute(['fn'=>$_POST['first_name'],'ln'=>$_POST['last_name'],'e'=>$_POST['email'],'p'=>$_POST['phone'],'tid'=>$tid]);

    // อัปเดต username/password ใน users โดย subquery หา u_id จาก teacher_id
    $conn->prepare("UPDATE users SET username=:u, password=:pw WHERE u_id=(SELECT u_id FROM teachers WHERE teacher_id=:tid)")
         ->execute(['u'=>$_POST['username'],'pw'=>$_POST['password'],'tid'=>$tid]);

    header("Location: s_view_all.php?tab=teacher&msg=saved"); exit();
}

// ===== HANDLE UPDATE STAFF =====
// รับ POST update_staff → อัปเดตข้อมูลเจ้าหน้าที่และ user account
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_staff'])) {
    $stid = $_POST['staff_id'];

    // อัปเดตตาราง staffs
    $conn->prepare("UPDATE staffs SET first_name=:fn, last_name=:ln, department=:d, email=:e, phone=:p WHERE staff_id=:stid")
         ->execute(['fn'=>$_POST['first_name'],'ln'=>$_POST['last_name'],'d'=>$_POST['department'],'e'=>$_POST['email'],'p'=>$_POST['phone'],'stid'=>$stid]);

    // อัปเดต users โดยใช้ u_id ที่ส่งมาโดยตรง (ต่างจาก student/teacher ที่ใช้ subquery)
    $conn->prepare("UPDATE users SET username=:u, password=:pw WHERE u_id=:uid")
         ->execute(['u'=>$_POST['username'],'pw'=>$_POST['password'],'uid'=>$_POST['u_id']]);

    header("Location: s_view_all.php?tab=staff&msg=saved"); exit();
}

// ===== HANDLE APPROVE INTERNSHIP =====
// รับ POST approve_request → อัปเดตสถานะคำขอฝึกงาน + หมายเหตุ
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_request'])) {
    $conn->prepare("UPDATE internship_requests SET status=:s, remark=:r WHERE request_id=:rid")
         ->execute(['s'=>$_POST['status'],'r'=>$_POST['remark'],'rid'=>$_POST['request_id']]);
    header("Location: s_view_all.php?msg=approved"); exit();
}

// ===== FETCH DATA สำหรับ render หน้า =====

// ดึงข้อมูล staff ของ admin ที่ login อยู่ (แสดงใน welcome card)
$stmt = $conn->prepare("SELECT * FROM staffs WHERE u_id=:u"); $stmt->execute(['u'=>$u_id]);
$staff = $stmt->fetch(PDO::FETCH_ASSOC);

// ดึงนิสิตทั้งหมด พร้อม JOIN กับ users เพื่อได้ username/password
$students = $conn->query("SELECT s.*, u.username, u.password as u_password FROM students s LEFT JOIN users u ON s.u_id=u.u_id ORDER BY s.student_id ASC")->fetchAll(PDO::FETCH_ASSOC);

// ดึงอาจารย์ทั้งหมด พร้อม JOIN กับ users
$teachers = $conn->query("SELECT t.*, u.username, u.password as u_password FROM teachers t LEFT JOIN users u ON t.u_id=u.u_id ORDER BY t.teacher_id ASC")->fetchAll(PDO::FETCH_ASSOC);

// ดึงเจ้าหน้าที่ทั้งหมด พร้อม JOIN กับ users
$staffs   = $conn->query("SELECT s.*, u.username, u.password as u_password FROM staffs s LEFT JOIN users u ON s.u_id=u.u_id ORDER BY s.staff_id ASC")->fetchAll(PDO::FETCH_ASSOC);

// ดึงคำขอฝึกงานทั้งหมด พร้อมชื่อนิสิตและชื่อบริษัท เรียงจากใหม่ไปเก่า
$internships = $conn->query("
    SELECT ir.*, s.full_name, s.major, c.name as company_name
    FROM internship_requests ir
    JOIN students s ON ir.student_id = s.student_id
    JOIN companies c ON ir.company_id = c.company_id
    ORDER BY ir.request_date DESC
")->fetchAll(PDO::FETCH_ASSOC);

// กำหนด tab ที่ active จาก query string (default = 'student')
$active_tab = $_GET['tab'] ?? 'student';
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Dashboard - IS.SWU</title>

    <!-- Google Fonts: Kanit (หัวข้อ) และ Prompt (เนื้อหาทั่วไป) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Kanit:wght@300;400;500;600;700&family=Prompt:wght@300;400;500;600&display=swap" rel="stylesheet">

    <style>
    /* ===== CSS Variables: สีและค่าที่ใช้ซ้ำทั่วหน้า ===== */
    :root {
        --bg: #fdf6ee;              /* สีพื้นหลังหน้า (ครีมอ่อน) */
        --orange: #FFCC80;          /* สีส้มหลัก */
        --orange-dark: #FFB74D;     /* สีส้มเข้ม (hover/border) */
        --orange-shadow: rgba(255,180,0,0.2); /* เงาสีส้ม */
        --red: #FF3D3D;             /* สีแดง (logout, active nav) */
        --text: #333;               /* สีข้อความหลัก */
        --muted: #777;              /* สีข้อความรอง */
        --radius: 16px;             /* ค่า border-radius มาตรฐาน */
        --shadow: 0 4px 16px rgba(0,0,0,0.08); /* เงามาตรฐาน */
        --white: #fff;
    }

    /* Reset margin/padding และ box-sizing ทุก element */
    * { box-sizing: border-box; margin: 0; padding: 0; }

    /* สไตล์ body หลัก */
    body {
        font-family: 'Prompt', sans-serif;
        background: var(--bg);
        color: var(--text);
        min-height: 100vh;
        padding: 30px 20px 60px;
    }

    /* ===== HEADER: แถบด้านบน (โลโก้ + nav + logout) ===== */
    header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 15px 5%;
        background: var(--white);
        box-shadow: var(--shadow);
        margin-bottom: 30px;
        border-radius: 10px;
    }
    .logo-img { 
        height: 48px; /* ขนาดโลโก้ */
    }

    .nav-links { 
        display: flex; 
        gap: 20px; /* ระยะห่างระหว่าง nav link */
    }

    .nav-links a { 
        text-decoration: none; 
        color: #333; 
        font-weight: 600; 
        transition: color 0.2s; 
        padding-bottom: 4px; 
        border-bottom: 2px solid transparent; /* underline ซ่อนอยู่ก่อน */
        font-size: 15px; 
    }

    .nav-links a:hover { 
        color: var(--red); /* hover → เปลี่ยนเป็นแดง */
    }

    .nav-links a.active { 
        color: var(--red); 
        border-bottom: 2px solid var(--red); /* active → มี underline แดง */
    }

    /* ปุ่ม logout สีแดง */
    .logout-btn { 
        background: var(--red); 
        color: #fff; 
        border: none; 
        padding: 8px 22px; 
        border-radius: 6px; 
        font-family: 'Prompt', sans-serif; 
        font-weight: 600; font-size: 14px; 
        cursor: pointer; 
        transition: 0.2s; 
    }
    .logout-btn:hover { 
        background: #e63535; /* hover → เข้มขึ้น */
        box-shadow: 0 2px 5px rgba(0,0,0,0.2); 
    }

    /* ===== PAGE WRAPPER: จำกัดความกว้างเนื้อหา ===== */
    .page-wrapper { 
        max-width: 960px; 
        margin: 0 auto; /* จัดกึ่งกลาง */
    }

    /* ===== WELCOME CARD: การ์ดต้อนรับแสดงข้อมูล admin ===== */
    .welcome-card {
        background: var(--orange);
        border-radius: 24px;
        padding: 35px 45px;
        display: flex;
        justify-content: flex-start;
        align-items: center;
        gap: 40px;
        margin-bottom: 28px;
        box-shadow: 0 8px 25px var(--orange-shadow);
    }
    .welcome-card h1 { 
        font-family: 'Kanit', sans-serif; 
        font-size: 28px; 
        font-weight: 700; 
        margin-bottom: 18px; 
        color: #333; 
    }

    /* แถวแสดงข้อมูล (label + value) ใน welcome card */
    .info-row { 
        display: flex; 
        align-items: center; 
        gap: 12px; 
        margin-bottom: 12px; 
    }

    .info-label { 
        font-family: 'Kanit', sans-serif; 
        font-weight: 700; 
        font-size: 16px; 
        min-width: 130px; /* ความกว้างคงที่เพื่อให้ค่า align ตรงกัน */
        color: #555; 
    }

    /* กล่องแสดงค่าข้อมูล (พื้นหลังขาวโปร่งแสง) */
    .info-value { 
        background: rgba(255,255,255,0.7); 
        padding: 10px 20px; 
        border-radius: 20px; 
        min-width: 220px; 
        font-size: 15px; 
        color: #333; 
    }
    /* รูปประกอบใน welcome card (แมว) */
    .cat-img { 
        width: 200px; 
        opacity: 0.9; 
    }

    /* ===== SUCCESS BANNER: แถบแจ้งผลสำเร็จสีเขียว ===== */
    .success-banner { 
        background: #E8F5E9; 
        color: #2E7D32; 
        padding: 12px 20px; 
        border-radius: 10px; 
        margin-bottom: 20px; 
        font-weight: 600; 
    }

    /* ===== SECTION: กล่องเนื้อหาหลัก ===== */
    .section { }
    .section-title {
        font-family: 'Kanit', sans-serif;
        font-size: 20px; font-weight: 700;
        color: #333;
        margin-bottom: 18px;
        padding-bottom: 12px;
        border-bottom: 2px dashed #e0c8a0; /* เส้นแบ่งแบบประ */
        text-align: center;
    }

    /* ===== TABS: ปุ่มสลับ tab (นิสิต/อาจารย์/เจ้าหน้าที่) ===== */
    .tabs { 
        display: flex; 
        gap: 10px; 
        margin-bottom: 20px; 
        justify-content: center; 
    }

    .tab-btn {
        padding: 9px 28px;
        border: 2px solid #ddd;
        background: var(--white);
        border-radius: 20px; /* มนทั้งสอง */
        font-family: 'Prompt', sans-serif;
        font-size: 14px; font-weight: 600;
        cursor: pointer; color: #666; transition: 0.2s;
    }
    .tab-btn.active { 
        background: var(--orange); /* tab ที่เลือก → พื้นหลังส้ม */
        border-color: var(--orange-dark); 
        color: #333; 
    }

    .tab-btn:hover { 
        border-color: var(--orange-dark); 
    }

    /* ===== TOOLBAR: แถบเครื่องมือเหนือตาราง (ค้นหา, filter, ปุ่มเพิ่ม) ===== */
    .toolbar { 
        display: flex; gap: 10px; 
        margin-bottom: 16px; 
        align-items: center; 
    }

    /* กล่องค้นหา (icon + input) */
    .search-wrap {
        display: flex; align-items: center;
        background: var(--white); border: 1px solid #ddd;
        border-radius: 10px; padding: 0 14px; gap: 8px;
        flex: 1; max-width: 320px;
        transition: border 0.2s;
    }

    .search-wrap:focus-within { 
        border-color: var(--orange-dark); /* focus → border ส้ม */
    }

    .search-wrap input { 
        border: none; 
        outline: none; 
        padding: 10px 0; 
        font-family: 'Prompt', sans-serif; 
        font-size: 14px; 
        width: 100%; 
        background: transparent; 
    }

    /* ปุ่ม "All" รีเซ็ต filter */
    .btn-all { 
        padding: 9px 20px; 
        border: 1px solid #ddd; 
        background: var(--white); 
        border-radius: 10px; 
        font-family: 'Prompt', sans-serif; 
        font-size: 14px; 
        cursor: pointer; 
        transition: 0.2s; 
    }

    .btn-all:hover { 
        background: #fafafa; 
        border-color: var(--orange-dark); 
    }

    /* ปุ่ม filter (dropdown กรองชั้นปี) */
    .btn-filter { 
        padding: 9px 14px; 
        border: 1px solid #ddd; 
        background: var(--white); 
        border-radius: 10px; 
        cursor: pointer; 
        font-size: 15px; 
        transition: 0.2s; 
    }

    /* ปุ่มเพิ่มรายชื่อใหม่ (ชิดขวา) */
    .btn-add { 
        padding: 9px 18px; 
        background: var(--white); 
        border: 1px solid #ccc; 
        border-radius: 10px; 
        font-family: 'Prompt', sans-serif; 
        font-size: 14px; 
        cursor: pointer; 
        color: #555; 
        margin-left: auto; /* ดัน button ไปชิดขวา */
        transition: 0.2s; 
    }

    .btn-add:hover { 
        background: #f5f5f5; 
    }

    /* ===== TABLE: ตารางแสดงข้อมูล ===== */
    .data-table { 
        width: 100%; 
        border-collapse: collapse; 
        border-radius: 14px; 
        overflow: hidden; /* ทำให้ border-radius ครอบ thead ได้ */
        box-shadow: var(--shadow); 
    }

    /* หัวตาราง: พื้นหลังส้มอ่อน */
    .data-table th { 
        background: #FFE0B2; 
        padding: 14px 16px; 
        font-family: 'Kanit', sans-serif; 
        font-weight: 600; font-size: 15px; 
        color: #333; text-align: center; 
        border-bottom: 2px solid #FFCC80; 
    }

    /* เซลล์ข้อมูล */
    .data-table td { 
        padding: 13px 16px; 
        border-top: 1px solid #FFF3E0; /* เส้นแบ่งแถวสีส้มจาง */
        text-align: center; 
        font-size: 14px; 
        background: var(--white); 
    }

    /* hover row → เปลี่ยนสีพื้นหลัง */
    .data-table tr:hover td { 
        background: #FFFDE7; 
    }

    /* ปุ่มแก้ไข (สีส้ม) */
    .btn-edit { 
        background: #FFCC80; 
        border: none; 
        padding: 6px 14px; 
        border-radius: 20px; 
        font-family: 'Prompt', sans-serif; 
        font-size: 13px; 
        font-weight: 600; 
        cursor: pointer; 
        color: #5D4037; /* น้ำตาลเข้ม */
        transition: 0.2s; 
    }

    .btn-edit:hover { 
        background: var(--orange-dark); 
    }

    /* ปุ่มลบ (สีแดงอ่อน) */
    .btn-del  { 
        background: #FFCDD2; 
        border: none; 
        padding: 6px 14px; 
        border-radius: 20px; 
        font-family: 'Prompt', sans-serif; 
        font-size: 13px; 
        font-weight: 600; 
        cursor: pointer; 
        color: #b71c1c; /* แดงเข้ม */
        transition: 0.2s; 
    }

    .btn-del:hover { 
        background: #EF9A9A; 
    }

    /* ปุ่มจัดการวิชา (สีเขียวอ่อน) */
    .btn-course { 
        background: #C8E6C9; 
        border: none; 
        padding: 6px 14px; 
        border-radius: 20px; 
        font-family: 'Prompt', sans-serif; 
        font-size: 13px; 
        font-weight: 600; 
        cursor: pointer; 
        color: #1B5E20; /* เขียวเข้ม */
        transition: 0.2s; 
    }

    .btn-course:hover { 
        background: #A5D6A7; 
    }

    /* ===== COURSE MODAL: ตารางรายวิชาของนิสิต ===== */
    .course-table { 
        width:100%; 
        border-collapse:collapse; 
        margin:12px 0; 
        font-size:14px; 
    }

    .course-table th { 
        background:#E8F5E9; /* เขียวอ่อน */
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
        background:#F9FBE7; /* hover → เหลืองจาง */
    }

    /* ปุ่มลบวิชาในตาราง course */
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

    /* แถบเพิ่มวิชา (select วิชา + เทอม + ปี + ปุ่มเพิ่ม) */
    .add-course-bar { 
        display:flex; 
        gap:10px; 
        margin-top:16px; 
        align-items:flex-end; 
        flex-wrap:wrap; /* wraps ได้เมื่อหน้าจอแคบ */
        background:#f9f9f9; 
        padding:14px; 
        border-radius:12px; 
    }

    /* select และ input ใน add-course-bar */
    .add-course-bar select, .add-course-bar input { 
        padding:8px 12px; 
        border:1px solid #ddd; 
        border-radius:8px; 
        font-family:'Prompt',sans-serif;
        font-size:14px; outline:none; 
    }

    .add-course-bar select:focus, .add-course-bar input:focus { 
        border-color:#A5D6A7; /* focus → border เขียว */
    }

    /* ปุ่มเพิ่มวิชา (gradient เขียว) */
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
        white-space:nowrap; /* ป้องกัน text wrap */
    }

    .btn-add-course:hover { 
        opacity:0.9; 
    }

    /* พื้นที่แสดง error message ใน course modal */
    .course-msg { 
        font-size:13px; 
        color:#e53935; 
        margin-top:8px; 
        min-height:18px; /* กันกระโดดเมื่อ message ปรากฏ */
    }

    /* ===== BOTTOM BUTTON: ปุ่มเปิด modal เอกสารฝึกงาน ===== */
    .bottom-btn { 
        display: block; 
        margin: 30px auto 0; /* จัดกึ่งกลาง */
        background: linear-gradient(135deg, #FFC107, #FF9800); /* gradient เหลือง→ส้ม */
        border: none; 
        padding: 15px 60px; 
        border-radius: 30px; 
        font-family: 'Kanit', sans-serif; 
        font-size: 17px; 
        font-weight: 700; 
        cursor: pointer; 
        color: #333; 
        transition: 0.3s; 
        box-shadow: 0 6px 20px rgba(255,152,0,0.35); 
    }

    .bottom-btn:hover { 
        transform: translateY(-3px); /* ลอยขึ้นเมื่อ hover */
        box-shadow: 0 10px 25px rgba(255,152,0,0.45); 
    }

    /* ===== MODAL OVERLAY: พื้นหลังมืดเมื่อเปิด modal ===== */
    .modal-overlay { 
        display: none; /* ซ่อนอยู่โดย default */
        position: fixed; /* คลุมทั้งหน้าจอ */
        inset: 0;  /* top:0, right:0, bottom:0, left:0 */
        background: rgba(0,0,0,0.5); /* พื้นหลังดำโปร่งแสง 50% */
        z-index: 999; /* อยู่บนสุด */
        justify-content: center; 
        align-items: center; 
        backdrop-filter: blur(4px); /* blur พื้นหลัง */
    }

    /* เมื่อ class 'active' ถูกเพิ่ม → แสดง modal */
    .modal-overlay.active { 
        display: flex; 
    }

    /* ===== POPUP CARD: กล่อง modal หลัก ===== */
    .popup-card {
        background: #FFF8F0; /* ครีมอ่อน */
        border-radius: 24px;
        padding: 35px 40px;
        width: 90%; max-width: 520px;
        max-height: 88vh; overflow-y: auto; /* scroll ได้ถ้าเนื้อหายาว */
        position: relative;
        box-shadow: 0 20px 50px rgba(0,0,0,0.2);
        animation: popIn 0.3s ease; /* animation เปิด */
    }

    /* animation: fade-in + slide-down */
    @keyframes popIn {
        from { opacity: 0; transform: translateY(-16px); }
        to   { opacity: 1; transform: translateY(0); }
    }

    /* ปุ่มปิด modal (✕) ที่มุมขวาบน */
    .popup-close { 
        position: absolute; 
        top: 14px; 
        right: 18px; 
        background: none; 
        border: none; 
        font-size: 1.4rem; 
        color: #e74c3c; 
        font-weight: 700; 
        cursor: pointer; 
        transition: 0.2s; 
    }

    .popup-close:hover { 
        transform: scale(1.1); /* ขยายเมื่อ hover */
    }

    /* หัวข้อ popup (แถบส้ม) */
    .popup-title { 
        background: var(--orange); 
        border-radius: 14px; 
        padding: 14px 24px; 
        text-align: center; 
        font-family: 'Kanit', sans-serif; 
        font-size: 19px; 
        font-weight: 700; 
        color: #333; 
        margin-bottom: 22px; 
    }

    /* หัวข้อย่อยระหว่าง section ใน popup */
    .popup-section-label { 
        font-family: 'Kanit', sans-serif; 
        font-size: 16px; 
        font-weight: 700; 
        text-align: center; 
        margin: 16px 0 12px; 
        color: #555; 
        border-top: 1px solid #FFE0B2; /* เส้นแบ่งส้มจาง */
        padding-top: 14px; 
    }

    /* แถว field (label + input) */
    .popup-field { 
        display: flex; 
        align-items: center; 
        gap: 12px; 
        margin-bottom: 11px; 
    }

    .popup-field label { 
        font-family: 'Kanit', sans-serif; 
        font-weight: 600; 
        font-size: 14px; 
        min-width: 140px; /* ความกว้างคงที่ให้ input align ตรงกัน */
        color: #555; 
    }

    /* input field ใน popup */
    .popup-field input {
        background: #F5F5F5; 
        border: 1px solid #ddd;
        border-radius: 10px; 
        padding: 9px 14px;
        font-family: 'Prompt', sans-serif; 
        font-size: 14px;
        flex: 1; 
        outline: none; 
        transition: 0.2s; color: #333;
    }

    .popup-field input:focus { 
        background: var(--white); 
        border-color: var(--orange-dark); 
        box-shadow: 0 0 0 3px rgba(255,183,77,0.15); /* glow effect */
    }

    /* Layout แบบ 2 คอลัมน์ (fields + รูปแมว) */
    .popup-cat-row { 
        display: flex; 
        gap: 16px; 
        align-items: flex-start; 
    }

    .popup-cat-row .popup-fields { 
        flex: 1; /* fields ขยายเต็มที่ */
    }

    /* รูปแมวใน popup */
    .popup-cat-img { 
        width: 110px; 
        margin-top: 8px; 
        border-radius: 12px; 
    }

    /* ปุ่มบันทึก (gradient เขียว) ขยายเต็มความกว้าง */
    .btn-save { 
        display: block; 
        width: 100%; 
        margin-top: 22px; 
        background: linear-gradient(135deg, #66BB6A, #43A047); 
        border: none; 
        padding: 13px; 
        border-radius: 12px; 
        font-family: 'Kanit', sans-serif; 
        font-size: 16px; 
        font-weight: 700; 
        color: #fff; 
        cursor: pointer; 
        transition: 0.3s; 
        box-shadow: 0 4px 12px rgba(76,175,80,0.3); 
    }

    .btn-save:hover { 
        transform: translateY(-2px); 
        box-shadow: 0 8px 20px rgba(76,175,80,0.4); 
    }

    /* ===== INTERNSHIP MODAL: ตารางคำขอฝึกงาน (กว้างกว่า popup ปกติ) ===== */
    .intern-modal { 
        max-width: 860px; /* ขนาดใหญ่กว่าปกติเพราะมีหลายคอลัมน์ */
        background: var(--white); 
    }

    .intern-table { 
        width: 100%; 
        border-collapse: collapse; 
        margin-top: 10px; 
        border-radius: 10px; 
        overflow: hidden; 
    }

    .intern-table th { 
        background: #FFE0B2; 
        padding: 12px 14px; 
        font-family: 'Kanit', sans-serif; 
        font-size: 14px; 
        font-weight: 600; 
        text-align: center; 
        border-bottom: 2px solid var(--orange); 
    }

    .intern-table td { 
        padding: 11px 14px; 
        border-top: 1px solid #FFF3E0; 
        font-size: 13px; 
        text-align: center; 
        background: var(--white); 
    }

    .intern-table tr:hover td { 
        background: #FFFDE7; 
    }

    /* ===== BADGE: แสดงสถานะคำขอฝึกงาน ===== */
    .badge { 
        display: inline-block; 
        padding: 4px 14px;
        border-radius: 20px; /* pill shape */
        font-size: 12px; 
        font-weight: 600; 
    }

    /* สีตามสถานะ */
    .badge-pending    { background: #FFF3E0; color: #E65100; } /* รอดำเนินการ → ส้ม */
    .badge-processing { background: #E3F2FD; color: #1565C0; } /* กำลังดำเนินการ → น้ำเงิน */
    .badge-approved   { background: #E8F5E9; color: #2E7D32; } /* อนุมัติแล้ว → เขียว */

    /* แถวฟอร์มอนุมัติใน internship table */
    .approve-form { 
        display: flex; 
        gap: 8px; 
        align-items: center; 
        justify-content: center; 
        flex-wrap: wrap; 
    }

    /* dropdown เลือกสถานะ */
    .approve-select { 
        padding: 6px 10px; 
        border: 1px solid #ddd; 
        border-radius: 8px; 
        font-family: 'Prompt', sans-serif; 
        font-size: 12px; 
        outline: none; 
    }

    .approve-select:focus { 
        border-color: var(--orange-dark); 
    }

    /* input หมายเหตุ */
    .approve-remark { 
        padding: 6px 10px; 
        border: 1px solid #ddd; 
        border-radius: 8px; 
        font-family: 'Prompt', sans-serif; 
        font-size: 12px; width: 130px; 
        outline: none; 
    }

    /* ปุ่มบันทึกสถานะ (เขียวอ่อน) */
    .btn-approve { 
        background: #A5D6A7; 
        border: none; 
        padding: 6px 14px; 
        border-radius: 8px; 
        font-family: 'Prompt', sans-serif; 
        font-size: 12px; 
        font-weight: 600; 
        color: #1B5E20; 
        cursor: pointer; 
        transition: 0.2s; 
    }

    .btn-approve:hover { 
        background: #81C784; 
    }

    /* ปุ่มดู PDF (ฟ้าสด) */
    .btn-pdf { 
        background: #00BCD4; 
        color: #fff; 
        border: none; 
        padding: 5px 12px; 
        border-radius: 8px; 
        font-size: 12px; 
        cursor: pointer;
        text-decoration: none; 
        display: inline-block; 
    }

    /* เนื้อหา tab ซ่อนอยู่โดย default */
    .tab-content { 
        display: none; 
    }

    /* tab ที่ active แสดงผล */
    .tab-content.active { 
        display: block; 
    }
    
    </style>
</head>
<body>

<!-- ===== HEADER ===== -->
<header>
    <!-- โลโก้ SWU ลิงก์ไปเว็บหลัก -->
    <div><a href="https://swu.ac.th/" target="_blank"><img src="../homepage_pic/SWU_Logo_TH_Color.png" alt="SWU" class="logo-img"></a></div>

    <!-- Navigation links: หน้าแรก / นิสิต / บุคลากร -->
    <div class="nav-links">
        <a href="#welcome" class="nav-item">หน้าแรก</a>
        <a href="#" onclick="switchTab('student')" class="nav-item">รายชื่อนิสิต</a>
        <a href="#" onclick="switchTab('staff')" class="nav-item">บุคลากร</a>
    </div>

    <!-- ปุ่ม Logout กลับไปหน้า index -->
    <a href="../index.html"><button class="logout-btn">LOG OUT</button></a>
</header>

<div class="page-wrapper">

<!-- ===== SUCCESS / ERROR BANNERS ===== -->
<!-- แสดงข้อความตาม ?msg= ที่ส่งมาหลัง redirect -->
<?php if (isset($_GET['msg']) && $_GET['msg'] == 'saved'): ?>
<div class="success-banner">✅ บันทึกข้อมูลเรียบร้อยแล้ว</div>
<?php elseif (isset($_GET['msg']) && $_GET['msg'] == 'added'): ?>
<div class="success-banner">✅ เพิ่มรายชื่อใหม่เรียบร้อยแล้ว</div>
<?php elseif (isset($_GET['msg']) && $_GET['msg'] == 'deleted'): ?>
<div class="success-banner" style="background:#FFEBEE;color:#b71c1c;">🗑️ ลบรายชื่อเรียบร้อยแล้ว</div>
<?php elseif (isset($_GET['msg']) && $_GET['msg'] == 'approved'): ?>
<div class="success-banner">✅ อนุมัติคำขอเรียบร้อยแล้ว — นิสิตและอาจารย์จะเห็นสถานะที่อัปเดตทันที</div>
<?php endif; ?>

<!-- แสดง error เมื่อ add ไม่สำเร็จ (เช่น รหัสซ้ำ) -->
<?php if (!empty($add_error)): ?>
<div style="background:#FFEBEE;color:#b71c1c;padding:12px 20px;border-radius:10px;margin-bottom:20px;font-weight:600;"><?= htmlspecialchars($add_error) ?></div>
<?php endif; ?>

<!-- ===== WELCOME CARD ===== -->
<!-- การ์ดแสดงข้อมูล admin ที่ login อยู่ -->
<div class="welcome-card" id="welcome">
    <!-- รูปโปรไฟล์ admin (onerror ซ่อนรูปถ้าไม่พบไฟล์) -->
    <div style="text-align:center; min-width:130px; flex-shrink:0;">
        <img src="../homepage_pic/admin_pic.png" alt="staff photo"
             style="width:110px; height:110px; border-radius:50%; object-fit:cover; border:4px solid rgba(255,255,255,0.8); box-shadow:0 4px 12px rgba(0,0,0,0.12);"
             onerror="this.style.display='none'">
        <p style="font-family:'Kanit',sans-serif; font-size:13px; color:#5D4037; font-weight:600; margin-top:10px;">ยินดีต้อนรับค่ะ</p>
    </div>

    <!-- ข้อมูลชื่อและตำแหน่งของ admin ดึงจาก $staff -->
    <div>
        <div class="info-row">
            <span class="info-label">ชื่อ :</span>
            <span class="info-value"><?= htmlspecialchars(($staff['first_name']??'').(' ').($staff['last_name']??'')) ?></span>
        </div>
        <div class="info-row">
            <span class="info-label">ตำแหน่งงาน :</span>
            <span class="info-value"><?= htmlspecialchars($staff['department']??'-') ?></span>
        </div>
    </div>

    <!-- รูปแมวประกอบ (onerror ซ่อนถ้าไม่พบไฟล์) -->
    <img src="../homepage_pic/picturc/cats_group.png" class="cat-img" alt="cats" onerror="this.style.display='none'">
</div>

<!-- ===== MAIN SECTION: ตารางบุคลากร ===== -->
<div class="section">
    <div class="section-title">รายชื่อบุคลากร</div>

    <!-- TAB BUTTONS: สลับระหว่างนิสิต/อาจารย์/เจ้าหน้าที่ -->
    <!-- PHP ใส่ class 'active' ตาม $active_tab ที่ดึงจาก ?tab= -->
    <div class="tabs">
        <button class="tab-btn <?= $active_tab=='student'?'active':'' ?>" onclick="switchTab('student')">🎓 นิสิต</button>
        <button class="tab-btn <?= $active_tab=='teacher'?'active':'' ?>" onclick="switchTab('teacher')">👩‍🏫 อาจารย์</button>
        <button class="tab-btn <?= $active_tab=='staff'  ?'active':'' ?>" onclick="switchTab('staff')">🏢 เจ้าหน้าที่</button>
    </div>

    <!-- ===== STUDENT TAB ===== -->
    <div id="tab-student" class="tab-content <?= $active_tab=='student'?'active':'' ?>">
        <!-- Toolbar: ค้นหา + All + กรองชั้นปี + ปุ่มเพิ่ม -->
        <div class="toolbar">
            <!-- ช่องค้นหา: oninput เรียก filterStudentTable() ทุกครั้งที่พิมพ์ -->
            <div class="search-wrap"><span>🔍</span><input type="text" placeholder="ค้นหา" oninput="filterStudentTable(this.value)"></div>

            <!-- ปุ่ม All: reset ทั้ง search และ year filter -->
            <button class="btn-all" onclick="filterStudentTable('', true)">All</button>

            <!-- dropdown กรองชั้นปี: onchange เรียก filter โดยส่ง search value ปัจจุบันด้วย -->
            <select class="btn-filter" id="year-filter" onchange="filterStudentTable(document.querySelector('#tab-student .search-wrap input').value)" style="padding:9px 12px;border-radius:10px;border:1px solid #ddd;font-family:'Prompt',sans-serif;font-size:14px;outline:none;cursor:pointer;">
                <option value="">ทุกชั้นปี</option>
                <option value="1">ปี 1</option>
                <option value="2">ปี 2</option>
                <option value="3">ปี 3</option>
                <option value="4">ปี 4</option>
            </select>

            <!-- ปุ่มเปิด modal เพิ่มนิสิตใหม่ -->
            <button class="btn-add" onclick="openAddModal('student')">+ เพิ่มรายชื่อใหม่</button>
        </div>

        <!-- ตารางนิสิต -->
        <table class="data-table" id="student-table">
            <thead><tr><th style="width:28%">✍️ จัดการ</th><th style="width:42%">ชื่อ - สกุล</th><th style="width:30%">รหัสนิสิต</th></tr></thead>
            <tbody>
            <?php foreach ($students as $s):
                // แปลง data นิสิตเป็น JSON แบบ escaped เพื่อส่งใน onclick attribute
                $d = htmlspecialchars(json_encode(['student_id'=>$s['student_id'],'full_name'=>$s['full_name'],'year_level'=>$s['year_level'],'major'=>$s['major'],'gpa'=>$s['gpa'],'advisor'=>$s['advisor'],'email'=>$s['email'],'phone'=>$s['phone'],'username'=>$s['username'],'u_password'=>$s['u_password']]),ENT_QUOTES); ?>
            <!-- data-year ใช้สำหรับ JS filter ชั้นปี -->
            <tr data-year="<?= htmlspecialchars($s['year_level'] ?? '') ?>">
                <td>
                    <div style="display:flex; gap:6px; justify-content:center; flex-wrap:wrap;">
                        <!-- ปุ่มแก้ไข: ส่ง data object เข้า openStudentModal() -->
                        <button class="btn-edit" onclick="openStudentModal(<?= $d ?>)">✏️ แก้ไข</button>

                        <!-- ปุ่มลบ: เรียก confirmDelete() พร้อม type, id, name -->
                        <button class="btn-del" onclick="confirmDelete('student','<?= htmlspecialchars($s['student_id']) ?>','<?= htmlspecialchars($s['full_name']) ?>')">🗑️ ลบ</button>

                        <!-- ปุ่มจัดการวิชา: เปิด course modal -->
                        <button class="btn-course" onclick="openCourseModal('<?= htmlspecialchars($s['student_id']) ?>','<?= htmlspecialchars($s['full_name']) ?>')">📚 วิชา</button>
                    </div>
                </td>
                <td style="text-align:left"><?= htmlspecialchars($s['full_name']) ?></td>
                <td><?= htmlspecialchars($s['student_id']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <!-- ===== TEACHER TAB ===== -->
    <div id="tab-teacher" class="tab-content <?= $active_tab=='teacher'?'active':'' ?>">
        <div class="toolbar">
            <!-- ช่องค้นหา: เรียก filterTable() ทั่วไป (ไม่มี year filter) -->
            <div class="search-wrap"><span>🔍</span><input type="text" placeholder="ค้นหา" oninput="filterTable('teacher-table', this.value)"></div>

            <!-- ปุ่ม All: ล้าง search และ reset filter -->
            <button class="btn-all" onclick="document.querySelector('#tab-teacher .search-wrap input').value=''; filterTable('teacher-table','')">All</button>

            <!-- placeholder ปุ่ม filter (ยังไม่ implement) -->
            <button class="btn-filter" style="padding:9px 14px;border:1px solid #ddd;background:#fff;border-radius:10px;cursor:pointer;">—</button>

            <button class="btn-add" onclick="openAddModal('teacher')">+ เพิ่มรายชื่อใหม่</button>
        </div>

        <!-- ตารางอาจารย์ -->
        <table class="data-table" id="teacher-table">
            <thead><tr><th style="width:28%">✍️ จัดการ</th><th style="width:42%">ชื่อ - สกุล</th><th style="width:30%">รหัสอาจารย์</th></tr></thead>
            <tbody>
            <?php foreach ($teachers as $t):
                // แปลง data อาจารย์เป็น JSON escaped สำหรับ onclick
                $d = htmlspecialchars(json_encode(['teacher_id'=>$t['teacher_id'],'first_name'=>$t['first_name'],'last_name'=>$t['last_name'],'email'=>$t['email'],'phone'=>$t['phone'],'username'=>$t['username'],'u_password'=>$t['u_password']]),ENT_QUOTES); ?>
            <tr>
                <td>
                    <button class="btn-edit" onclick="openTeacherModal(<?= $d ?>)">✏️ แก้ไข</button>
                    <button class="btn-del" onclick="confirmDelete('teacher','<?= htmlspecialchars($t['teacher_id']) ?>','<?= htmlspecialchars($t['first_name'].' '.$t['last_name']) ?>')">🗑️ ลบ</button>
                </td>
                <td style="text-align:left"><?= htmlspecialchars($t['first_name'].' '.$t['last_name']) ?></td>
                <td><?= htmlspecialchars($t['teacher_id']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <!-- ===== STAFF TAB ===== -->
    <div id="tab-staff" class="tab-content <?= $active_tab=='staff'?'active':'' ?>">
        <div class="toolbar">
            <div class="search-wrap"><span>🔍</span><input type="text" placeholder="ค้นหา" oninput="filterTable('staff-table', this.value)"></div>
            <button class="btn-all" onclick="document.querySelector('#tab-staff .search-wrap input').value=''; filterTable('staff-table','')">All</button>
            <button class="btn-filter" style="padding:9px 14px;border:1px solid #ddd;background:#fff;border-radius:10px;cursor:pointer;">—</button>
            <button class="btn-add" onclick="openAddModal('staff')">+ เพิ่มรายชื่อใหม่</button>
        </div>

        <!-- ตารางเจ้าหน้าที่ -->
        <table class="data-table" id="staff-table">
            <thead><tr><th style="width:28%">✍️ จัดการ</th><th style="width:42%">ชื่อ - สกุล</th><th style="width:30%">รหัสเจ้าหน้าที่</th></tr></thead>
            <tbody>
            <?php foreach ($staffs as $sf):
                // แปลง data เจ้าหน้าที่เป็น JSON escaped สำหรับ onclick
                $d = htmlspecialchars(json_encode(['staff_id'=>$sf['staff_id'],'u_id'=>$sf['u_id'],'first_name'=>$sf['first_name'],'last_name'=>$sf['last_name'],'department'=>$sf['department'],'email'=>$sf['email'],'phone'=>$sf['phone'],'username'=>$sf['username'],'u_password'=>$sf['u_password']]),ENT_QUOTES); ?>
            <tr>
                <td>
                <button class="btn-edit" onclick="openStaffModal(<?= $d ?>)">✏️ แก้ไข</button>
                    <button class="btn-del" onclick="confirmDelete('staff','<?= htmlspecialchars($sf['staff_id']) ?>','<?= htmlspecialchars($sf['first_name'].' '.$sf['last_name']) ?>')">🗑️ ลบ</button>
                </td>
                <td style="text-align:left"><?= htmlspecialchars($sf['first_name'].' '.$sf['last_name']) ?></td>
                <td><?= htmlspecialchars($sf['staff_id']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <!-- ปุ่มเปิด modal เอกสารฝึกงาน อยู่ด้านล่างสุดของ section -->
    <button class="bottom-btn" onclick="document.getElementById('modal-internship').classList.add('active')">แก้ไข เอกสารฝึกงาน</button>
</div>

</div><!-- end page-wrapper -->

<!-- ===== POPUP: แก้ไขข้อมูลนิสิต ===== -->
<div class="modal-overlay" id="modal-student">
    <div class="popup-card">
        <button class="popup-close" onclick="closeModal('modal-student')">✕</button>
        <div class="popup-title">ข้อมูลส่วนตัวของนิสิต</div>
        <form method="POST">
            <!-- hidden field บอก PHP ว่าเป็น action update_student -->
            <input type="hidden" name="update_student" value="1">
            <!-- hidden field เก็บ student_id (JS จะ set ค่าผ่าน openStudentModal) -->
            <input type="hidden" name="student_id" id="s_student_id">

            <div class="popup-section-label">ข้อมูลส่วนตัว</div>
            <div class="popup-cat-row">
                <div class="popup-fields">
                    <div class="popup-field"><label>ชื่อ :</label><input name="full_name" id="s_full_name"></div>
                    <div class="popup-field"><label>ชั้น ปี :</label><input name="year_level" id="s_year_level"></div>
                    <div class="popup-field"><label>สาขา :</label><input name="major" id="s_major"></div>
                    <div class="popup-field"><label>GPA :</label><input name="gpa" id="s_gpa"></div>
                    <div class="popup-field"><label>อาจารย์ที่ปรึกษา :</label><input name="advisor" id="s_advisor"></div>
                </div>
                <!-- รูปแมวประกอบ popup -->
                <img src="../homepage_pic/picturc/cat_writing.png" class="popup-cat-img" onerror="this.style.display='none'" alt="">
            </div>

            <div class="popup-section-label">USERS</div>
            <div class="popup-field"><label>User ID :</label><input name="username" id="s_username"></div>
            <div class="popup-field"><label>Password :</label><input name="password" id="s_password"></div>

            <div class="popup-section-label">ช่องทางการติดต่อ</div>
            <div class="popup-field"><label>Email ติดต่อ :</label><input name="email" id="s_email" type="email"></div>
            <div class="popup-field"><label>เบอร์โทรติดต่อ :</label><input name="phone" id="s_phone"></div>

            <button type="submit" class="btn-save">บันทึกข้อมูล</button>
        </form>
    </div>
</div>

<!-- ===== POPUP: แก้ไขข้อมูลอาจารย์ ===== -->
<div class="modal-overlay" id="modal-teacher">
    <div class="popup-card">
        <button class="popup-close" onclick="closeModal('modal-teacher')">✕</button>
        <div class="popup-title">ข้อมูลส่วนตัวของอาจารย์</div>
        <form method="POST">
            <input type="hidden" name="update_teacher" value="1">
            <input type="hidden" name="teacher_id" id="t_teacher_id">

            <div class="popup-section-label">ข้อมูลส่วนตัว</div>
            <div class="popup-field"><label>ชื่อ :</label><input name="first_name" id="t_first_name"></div>
            <div class="popup-field"><label>นามสกุล :</label><input name="last_name" id="t_last_name"></div>

            <div class="popup-section-label">USERS</div>
            <div class="popup-field"><label>User ID :</label><input name="username" id="t_username"></div>
            <div class="popup-field"><label>Password :</label><input name="password" id="t_password"></div>

            <div class="popup-section-label">ช่องทางการติดต่อ</div>
            <div class="popup-field"><label>Email ติดต่อ :</label><input name="email" id="t_email" type="email"></div>
            <div class="popup-field"><label>เบอร์โทรติดต่อ :</label><input name="phone" id="t_phone"></div>

            <button type="submit" class="btn-save">บันทึกข้อมูล</button>
        </form>
    </div>
</div>

<!-- ===== POPUP: แก้ไขข้อมูลเจ้าหน้าที่ ===== -->
<div class="modal-overlay" id="modal-staff">
    <div class="popup-card">
        <button class="popup-close" onclick="closeModal('modal-staff')">✕</button>
        <div class="popup-title">ข้อมูลส่วนตัวของเจ้าหน้าที่</div>
        <form method="POST">
            <input type="hidden" name="update_staff" value="1">
            <input type="hidden" name="staff_id" id="sf_staff_id">
            <!-- u_id ของเจ้าหน้าที่ส่งตรง (ต่างจาก student/teacher ที่ใช้ subquery) -->
            <input type="hidden" name="u_id" id="sf_u_id">

            <div class="popup-section-label">ข้อมูลส่วนตัว</div>
            <div class="popup-field"><label>ชื่อ :</label><input name="first_name" id="sf_first_name"></div>
            <div class="popup-field"><label>นามสกุล :</label><input name="last_name" id="sf_last_name"></div>
            <div class="popup-field"><label>ฝ่ายที่สังกัด :</label><input name="department" id="sf_department"></div>

            <div class="popup-section-label">USERS</div>
            <div class="popup-field"><label>User ID :</label><input name="username" id="sf_username"></div>
            <div class="popup-field"><label>Password :</label><input name="password" id="sf_password"></div>

            <div class="popup-section-label">ช่องทางการติดต่อ</div>
            <div class="popup-field"><label>Email ติดต่อ :</label><input name="email" id="sf_email" type="email"></div>
            <div class="popup-field"><label>เบอร์โทรติดต่อ :</label><input name="phone" id="sf_phone"></div>

            <button type="submit" class="btn-save">บันทึกข้อมูล</button>
        </form>
    </div>
</div>

<!-- ===== POPUP: คำขอฝึกงานทั้งหมด ===== -->
<div class="modal-overlay" id="modal-internship">
    <div class="popup-card intern-modal" style="background:#fff; max-width:860px; padding:30px 35px;">
        <button class="popup-close" onclick="closeModal('modal-internship')">✕</button>
        <div class="popup-title" style="background:#FFCC80; color:#333; margin-bottom:20px;">📋 คำขอฝึกงานทั้งหมด</div>
        <p style="font-size:13px; color:#888; margin-bottom:14px;">เมื่ออนุมัติ สถานะจะอัปเดตให้นิสิตและอาจารย์เห็นทันที</p>

        <?php if (empty($internships)): ?>
        <!-- กรณียังไม่มีคำขอ -->
        <p style="text-align:center; color:#aaa; padding:30px;">ยังไม่มีคำขอฝึกงาน</p>
        <?php else: ?>
        <table class="intern-table">
            <thead>
                <tr>
                    <th>นิสิต</th>
                    <th>รหัส</th>
                    <th>บริษัท</th>
                    <th>ตำแหน่ง</th>
                    <th>PDF</th>
                    <th>สถานะปัจจุบัน</th>
                    <th>อนุมัติ / แก้ไข</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($internships as $ir):
                // กำหนด badge HTML ตามสถานะคำขอ
                if ($ir['status'] == 'รับเรื่องเข้าระบบ')          $badge = '<span class="badge badge-pending">รับเรื่องเข้าระบบ</span>';
                elseif ($ir['status'] == 'อาจารย์ที่ปรึกษาอนุมัติ') $badge = '<span class="badge badge-processing">อาจารย์อนุมัติ</span>';
                elseif ($ir['status'] == 'ออกใบส่งตัวแล้ว')          $badge = '<span class="badge badge-approved">ออกใบส่งตัวแล้ว</span>';
                elseif ($ir['status'] == 'ฝึกงานเสร็จสิ้น')          $badge = '<span class="badge badge-approved">ฝึกงานเสร็จสิ้น</span>';
                elseif ($ir['status'] == 'ยกเลิก')                    $badge = '<span class="badge" style="background:#FFCDD2;color:#b71c1c;">9 ยกเลิก</span>';
                else                                                   $badge = '<span class="badge badge-pending">รับเรื่องเข้าระบบ</span>';

                // สร้าง URL ไฟล์ PDF (ถ้ามี) โดย basename ป้องกัน path traversal
                $pdf_url = $ir['pdf_path'] ? '../uploads/' . basename($ir['pdf_path']) : '';
            ?>
            <tr>
                <td style="text-align:left"><?= htmlspecialchars($ir['full_name']) ?></td>
                <td><?= htmlspecialchars($ir['student_id']) ?></td>
                <td style="text-align:left"><?= htmlspecialchars($ir['company_name']) ?></td>
                <td><?= htmlspecialchars($ir['position'] ?? '-') ?></td>
                <td>
                    <!-- ปุ่มดู PDF ถ้ามีไฟล์ -->
                    <?php if ($pdf_url): ?>
                    <a href="<?= htmlspecialchars($pdf_url) ?>" target="_blank" class="btn-pdf">📁 ดู</a>
                    <?php else: ?><span style="color:#ccc">-</span><?php endif; ?>
                </td>
                <td><?= $badge ?></td>
                <td>
                    <!-- ฟอร์มเปลี่ยนสถานะ + หมายเหตุ สำหรับแต่ละคำขอ -->
                    <form method="POST" class="approve-form">
                        <input type="hidden" name="approve_request" value="1">
                        <input type="hidden" name="request_id" value="<?= htmlspecialchars($ir['request_id']) ?>">

                        <!-- dropdown สถานะ: selected ตามสถานะปัจจุบัน -->
                        <select name="status" class="approve-select">
                            <option value="รับเรื่องเข้าระบบ"        <?= $ir['status']=='รับเรื่องเข้าระบบ'?'selected':'' ?>>รับเรื่องเข้าระบบ</option>
                            <option value="อาจารย์ที่ปรึกษาอนุมัติ"  <?= $ir['status']=='อาจารย์ที่ปรึกษาอนุมัติ'?'selected':'' ?>>อาจารย์ที่ปรึกษาอนุมัติ</option>
                            <option value="ออกใบส่งตัวแล้ว"           <?= $ir['status']=='ออกใบส่งตัวแล้ว'?'selected':'' ?>>ออกใบส่งตัวแล้ว</option>
                            <option value="ฝึกงานเสร็จสิ้น"           <?= $ir['status']=='ฝึกงานเสร็จสิ้น'?'selected':'' ?>>ฝึกงานเสร็จสิ้น</option>
                            <option value="ยกเลิก"                    <?= $ir['status']=='ยกเลิก'?'selected':'' ?>>ยกเลิก</option>
                        </select>

                        <!-- input หมายเหตุ: แสดงค่าเดิมถ้ามี -->
                        <input type="text" name="remark" class="approve-remark" placeholder="หมายเหตุ" value="<?= htmlspecialchars($ir['remark']??'') ?>">

                        <button type="submit" class="btn-approve">💾 บันทึก</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<!-- ===== POPUP: เพิ่มนิสิตใหม่ ===== -->
<div class="modal-overlay" id="modal-add-student">
    <div class="popup-card">
        <button class="popup-close" onclick="closeModal('modal-add-student')">✕</button>
        <div class="popup-title" style="background:#FFCC80;">➕ เพิ่มนิสิตใหม่</div>
        <form method="POST">
            <!-- hidden field บอก PHP ว่าเป็น action add_student -->
            <input type="hidden" name="add_student" value="1">
            <div class="popup-section-label">ข้อมูลนิสิต</div>
            <div class="popup-field"><label>รหัสนิสิต :</label><input name="student_id" required placeholder="63123480"></div>
            <div class="popup-field"><label>ชื่อ-นามสกุล :</label><input name="full_name" required></div>
            <div class="popup-field"><label>ชั้นปี :</label><input name="year_level" type="number" min="1" max="4" required></div>
            <div class="popup-field"><label>สาขา :</label><input name="major"></div>
            <div class="popup-field"><label>GPA :</label><input name="gpa" type="number" step="0.01" min="0" max="4"></div>
            <div class="popup-field"><label>อาจารย์ที่ปรึกษา :</label><input name="advisor"></div>
            <div class="popup-section-label">USERS</div>
            <div class="popup-field"><label>Username :</label><input name="username" required placeholder="63123480"></div>
            <div class="popup-field"><label>Password :</label><input name="password" required placeholder="1234"></div>
            <div class="popup-section-label">ติดต่อ</div>
            <div class="popup-field"><label>Email :</label><input name="email" type="email"></div>
            <div class="popup-field"><label>เบอร์โทร :</label><input name="phone"></div>
            <button type="submit" class="btn-save">✅ บันทึก</button>
        </form>
    </div>
</div>

<!-- ===== POPUP: เพิ่มอาจารย์ใหม่ ===== -->
<div class="modal-overlay" id="modal-add-teacher">
    <div class="popup-card">
        <button class="popup-close" onclick="closeModal('modal-add-teacher')">✕</button>
        <div class="popup-title" style="background:#FFCC80;">➕ เพิ่มอาจารย์ใหม่</div>
        <form method="POST">
            <input type="hidden" name="add_teacher" value="1">
            <div class="popup-section-label">ข้อมูลอาจารย์</div>
            <div class="popup-field"><label>รหัสอาจารย์ :</label><input name="teacher_id" required placeholder="94258546743"></div>
            <div class="popup-field"><label>ชื่อ :</label><input name="first_name" required></div>
            <div class="popup-field"><label>นามสกุล :</label><input name="last_name" required></div>
            <div class="popup-section-label">USERS</div>
            <div class="popup-field"><label>Username :</label><input name="username" required></div>
            <div class="popup-field"><label>Password :</label><input name="password" required placeholder="1234"></div>
            <div class="popup-section-label">ติดต่อ</div>
            <div class="popup-field"><label>Email :</label><input name="email" type="email"></div>
            <div class="popup-field"><label>เบอร์โทร :</label><input name="phone"></div>
            <button type="submit" class="btn-save">✅ บันทึก</button>
        </form>
    </div>
</div>

<!-- ===== POPUP: เพิ่มเจ้าหน้าที่ใหม่ ===== -->
<div class="modal-overlay" id="modal-add-staff">
    <div class="popup-card">
        <button class="popup-close" onclick="closeModal('modal-add-staff')">✕</button>
        <div class="popup-title" style="background:#FFCC80;">➕ เพิ่มเจ้าหน้าที่ใหม่</div>
        <form method="POST">
            <input type="hidden" name="add_staff" value="1">
            <div class="popup-section-label">ข้อมูลเจ้าหน้าที่</div>
            <div class="popup-field"><label>รหัสเจ้าหน้าที่ :</label><input name="staff_id" required placeholder="69110002"></div>
            <div class="popup-field"><label>ชื่อ :</label><input name="first_name" required></div>
            <div class="popup-field"><label>นามสกุล :</label><input name="last_name" required></div>
            <div class="popup-field"><label>ฝ่ายที่สังกัด :</label><input name="department"></div>
            <div class="popup-section-label">USERS</div>
            <div class="popup-field"><label>Username :</label><input name="username" required></div>
            <div class="popup-field"><label>Password :</label><input name="password" required placeholder="1234"></div>
            <div class="popup-section-label">ติดต่อ</div>
            <div class="popup-field"><label>Email :</label><input name="email" type="email"></div>
            <div class="popup-field"><label>เบอร์โทร :</label><input name="phone"></div>
            <button type="submit" class="btn-save">✅ บันทึก</button>
        </form>
    </div>
</div>

<!-- ===== CONFIRM DELETE MODAL ===== -->
<!-- modal ยืนยันก่อนลบ แสดงชื่อที่จะถูกลบ -->
<div class="modal-overlay" id="modal-confirm-delete">
    <div class="popup-card" style="max-width:380px; text-align:center;">
        <div style="font-size:48px; margin-bottom:12px;">🗑️</div>
        <div class="popup-title" style="background:#FFCDD2; color:#b71c1c;">ยืนยันการลบ</div>
        <p style="margin:16px 0 8px; font-size:15px; color:#555;">คุณต้องการลบ</p>
        <!-- JS จะ set ชื่อที่ต้องการลบใน span นี้ -->
        <p id="del-name" style="font-family:'Kanit',sans-serif; font-size:17px; font-weight:700; color:#333; margin-bottom:20px;"></p>
        <p style="font-size:13px; color:#e57373; margin-bottom:24px;">⚠️ ข้อมูลจะถูกลบถาวรและไม่สามารถกู้คืนได้</p>
        <div style="display:flex; gap:12px; justify-content:center;">
            <!-- ปุ่มยกเลิก: ปิด modal -->
            <button onclick="closeModal('modal-confirm-delete')" 
                style="padding:10px 28px; border-radius:20px; border:2px solid #ddd; background:#fff; font-family:'Prompt',sans-serif; font-size:14px; font-weight:600; cursor:pointer;">
                ยกเลิก
            </button>
            <!-- ปุ่มลบ: submit hidden form จริง -->
            <button onclick="document.getElementById('delete-form').submit()"
                style="padding:10px 28px; border-radius:20px; border:none; background:#EF5350; color:#fff; font-family:'Prompt',sans-serif; font-size:14px; font-weight:600; cursor:pointer;">
                🗑️ ลบเลย
            </button>
        </div>
    </div>
</div>

<!-- ===== HIDDEN DELETE FORM =====
     ฟอร์มซ่อนที่ JS จะ set ค่าแล้ว submit เพื่อส่ง POST ไป PHP ลบข้อมูล
     มี hidden inputs สำหรับทั้ง 3 ประเภท แต่จะ set name เฉพาะตัวที่ใช้งาน -->
<form id="delete-form" method="POST" style="display:none;">
    <input type="hidden" id="del-type-student" name="delete_student">
    <input type="hidden" id="del-type-teacher" name="delete_teacher">
    <input type="hidden" id="del-type-staff"   name="delete_staff">
    <!-- id ที่จะลบ (name จะถูก set ตาม type ใน JS) -->
    <input type="hidden" id="del-id" name="">
</form>

<!-- ===== POPUP: จัดการรายวิชาของนิสิต ===== -->
<div class="modal-overlay" id="modal-course">
    <div class="popup-card" style="max-width:640px; background:#fff;">
        <button class="popup-close" onclick="closeModal('modal-course')">✕</button>
        <div class="popup-title" style="background:#C8E6C9; color:#1B5E20;">📚 จัดการรายวิชา</div>

        <!-- ชื่อนิสิตที่กำลังจัดการ (JS จะ set) -->
        <p id="course-student-name" style="font-family:'Kanit',sans-serif;font-size:15px;font-weight:600;color:#333;margin-bottom:14px;"></p>

        <!-- ตารางรายวิชา (JS จะ render rows ผ่าน AJAX) -->
        <table class="course-table">
            <thead>
                <tr><th>รหัสวิชา</th><th>ชื่อวิชา</th><th>หน่วยกิต</th><th>เทอม</th><th>ปี</th><th>ลบ</th></tr>
            </thead>
            <tbody id="course-tbody">
                <!-- placeholder loading text ก่อน AJAX โหลดเสร็จ -->
                <tr><td colspan="6" style="color:#bbb;padding:20px;text-align:center;">กำลังโหลด...</td></tr>
            </tbody>
        </table>

        <!-- แถบเพิ่มวิชา -->
        <div class="add-course-bar">
            <div>
                <label style="font-size:13px;color:#777;display:block;margin-bottom:4px;">วิชา</label>
                <!-- dropdown วิชาทั้งหมด (render จาก $all_courses ที่ดึงไว้ตั้งแต่ต้น) -->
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
                <!-- default ปี 2568 -->
                <input type="text" id="add-year" value="2568" style="width:80px;">
            </div>
            <!-- ปุ่มเพิ่มวิชา: เรียก addCourse() ผ่าน AJAX -->
            <button class="btn-add-course" onclick="addCourse()">➕ เพิ่มวิชา</button>
        </div>

        <!-- พื้นที่แสดง error จากการเพิ่มวิชา -->
        <div class="course-msg" id="course-msg"></div>
    </div>
</div>

<script>
// ===== switchTab: สลับแสดง tab content =====
// ซ่อนทุก tab แล้วแสดงเฉพาะ tab ที่เลือก พร้อม highlight ปุ่ม
function switchTab(tab) {
    // ซ่อนทุก tab content
    document.querySelectorAll('.tab-content').forEach(el => el.classList.remove('active'));
    // ลบ active ออกจากทุกปุ่ม
    document.querySelectorAll('.tab-btn').forEach(el => el.classList.remove('active'));
    // แสดง tab ที่เลือก
    document.getElementById('tab-' + tab).classList.add('active');
    // highlight ปุ่มที่ตรงกัน (หา index จาก array)
    document.querySelectorAll('.tab-btn')[['student','teacher','staff'].indexOf(tab)].classList.add('active');
}

// ===== filterTable: ค้นหาทั่วไป (อาจารย์/เจ้าหน้าที่) =====
// กรองแถวตาราง ตาม text ที่พิมพ์ (case-insensitive)
function filterTable(id, q) {
    q = q.toLowerCase();
    // ถ้า q ว่าง ให้ล้าง input ด้วย (กรณีกด All)
    const inp = document.querySelector('#' + id)?.closest('.tab-content')?.querySelector('input[type=text]');
    if (inp && q === '') inp.value = '';
    // แสดง/ซ่อนแต่ละแถวตาม text content
    document.querySelectorAll('#' + id + ' tbody tr').forEach(row => {
        row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
}

// ===== filterStudentTable: ค้นหานิสิต รองรับทั้ง text search และ filter ชั้นปี =====
function filterStudentTable(q, resetAll) {
    if (resetAll) {
        // กด "All" → ล้าง search input และ year dropdown พร้อมกัน
        document.querySelector('#tab-student .search-wrap input').value = '';
        document.getElementById('year-filter').value = '';
        q = '';
    }
    q = (q || '').toLowerCase();
    const year = document.getElementById('year-filter').value; // ชั้นปีที่เลือก

    document.querySelectorAll('#student-table tbody tr').forEach(row => {
        const matchQ    = row.textContent.toLowerCase().includes(q);             // ตรงกับ search
        const matchYear = !year || row.dataset.year === year;                    // ตรงกับชั้นปี (ถ้าเลือก)
        row.style.display = (matchQ && matchYear) ? '' : 'none';                 // แสดงเฉพาะที่ตรงทั้งสองเงื่อนไข
    });
}

// ===== confirmDelete: เปิด confirm modal ก่อนลบ =====
// type = 'student'|'teacher'|'staff', id = รหัส, name = ชื่อที่แสดง
function confirmDelete(type, id, name) {
    // แสดงชื่อใน modal
    document.getElementById('del-name').textContent = name;

    // reset hidden inputs ทั้งหมดก่อน (ล้าง name attribute เพื่อไม่ให้ส่งข้อมูลเกิน)
    const form = document.getElementById('delete-form');
    ['del-type-student','del-type-teacher','del-type-staff'].forEach(el => {
        document.getElementById(el).name = '';
    });

    // map type → element id และ field name ที่ต้องการ
    const fieldMap   = { student:'del-type-student', teacher:'del-type-teacher', staff:'del-type-staff' };
    const idFieldMap = { student:'student_id', teacher:'teacher_id', staff:'staff_id' };

    // set name ให้เฉพาะ hidden field ที่ตรงกับ type
    document.getElementById(fieldMap[type]).name = 'delete_' + type;

    // set ชื่อ field และค่า id ที่จะลบ
    document.getElementById('del-id').name  = idFieldMap[type];
    document.getElementById('del-id').value = id;

    // เปิด confirm modal
    document.getElementById('modal-confirm-delete').classList.add('active');
}

// ===== openAddModal: เปิด modal เพิ่มสมาชิกใหม่ =====
// type = 'student'|'teacher'|'staff'
function openAddModal(type) {
    document.getElementById('modal-add-' + type).classList.add('active');
}

// ===== closeModal: ปิด modal ตาม id =====
function closeModal(id) { document.getElementById(id).classList.remove('active'); }

// ปิด modal เมื่อคลิก overlay (พื้นหลังมืด) — ไม่ปิดเมื่อคลิกใน popup-card
document.querySelectorAll('.modal-overlay').forEach(el => {
    el.addEventListener('click', function(e) { if (e.target === this) this.classList.remove('active'); });
});

// ===== openStudentModal: เปิด popup แก้ไขนิสิต และ inject ข้อมูลลง form =====
// d = object ข้อมูลนิสิต (ส่งมาจาก onclick attribute)
function openStudentModal(d) {
    document.getElementById('s_student_id').value = d.student_id;
    document.getElementById('s_full_name').value  = d.full_name   || '';
    document.getElementById('s_year_level').value = d.year_level  || '';
    document.getElementById('s_major').value      = d.major       || '';
    document.getElementById('s_gpa').value        = d.gpa         || '';
    document.getElementById('s_advisor').value    = d.advisor     || '';
    document.getElementById('s_username').value   = d.username    || '';
    document.getElementById('s_password').value   = d.u_password  || '';
    document.getElementById('s_email').value      = d.email       || '';
    document.getElementById('s_phone').value      = d.phone       || '';
    document.getElementById('modal-student').classList.add('active');
}

// ===== openTeacherModal: เปิด popup แก้ไขอาจารย์ =====
function openTeacherModal(d) {
    document.getElementById('t_teacher_id').value = d.teacher_id;
    document.getElementById('t_first_name').value = d.first_name  || '';
    document.getElementById('t_last_name').value  = d.last_name   || '';
    document.getElementById('t_username').value   = d.username    || '';
    document.getElementById('t_password').value   = d.u_password  || '';
    document.getElementById('t_email').value      = d.email       || '';
    document.getElementById('t_phone').value      = d.phone       || '';
    document.getElementById('modal-teacher').classList.add('active');
}

// ===== openStaffModal: เปิด popup แก้ไขเจ้าหน้าที่ =====
function openStaffModal(d) {
    document.getElementById('sf_staff_id').value   = d.staff_id;
    document.getElementById('sf_u_id').value       = d.u_id;       // ต้องส่ง u_id ด้วยเพราะ update ใช้โดยตรง
    document.getElementById('sf_first_name').value = d.first_name  || '';
    document.getElementById('sf_last_name').value  = d.last_name   || '';
    document.getElementById('sf_department').value = d.department  || '';
    document.getElementById('sf_username').value   = d.username    || '';
    document.getElementById('sf_password').value   = d.u_password  || '';
    document.getElementById('sf_email').value      = d.email       || '';
    document.getElementById('sf_phone').value      = d.phone       || '';
    document.getElementById('modal-staff').classList.add('active');
}

// ===== กลับไป tab ที่ถูกต้องเมื่อ page โหลด =====
// ถ้า URL มี ?tab= → สลับ tab อัตโนมัติ (เช่น หลัง redirect)
const urlTab = new URLSearchParams(window.location.search).get('tab');
if (urlTab) switchTab(urlTab);

// ===== COURSE MODAL =====
// เก็บ student_id ของนิสิตที่กำลังจัดการวิชาอยู่ (ใช้ร่วมระหว่าง functions)
let _currentStudentId = '';

// ===== openCourseModal: เปิด modal จัดการวิชาและโหลดรายวิชา =====
function openCourseModal(studentId, studentName) {
    _currentStudentId = studentId; // บันทึก id ไว้ใช้ใน addCourse / delCourse
    // แสดงชื่อนิสิตใน header ของ modal
    document.getElementById('course-student-name').textContent = '👤 ' + studentName + ' (' + studentId + ')';
    document.getElementById('course-msg').textContent = ''; // ล้าง error message
    document.getElementById('modal-course').classList.add('active');
    loadCourses(studentId); // โหลดรายวิชาผ่าน AJAX ทันที
}

// ===== loadCourses: ดึงรายวิชาของนิสิตผ่าน AJAX และ render ตาราง =====
function loadCourses(studentId) {
    // แสดง loading text ระหว่างรอ
    document.getElementById('course-tbody').innerHTML = '<tr><td colspan="6" style="color:#bbb;padding:20px;text-align:center;">กำลังโหลด...</td></tr>';

    // เรียก AJAX endpoint GET ajax=get_courses
    fetch('s_view_all.php?ajax=get_courses&student_id=' + encodeURIComponent(studentId))
        .then(r => r.json())
        .then(data => {
            const tbody = document.getElementById('course-tbody');
            if (!data.length) {
                // กรณีไม่มีวิชา
                tbody.innerHTML = '<tr><td colspan="6" style="color:#bbb;padding:20px;text-align:center;">ยังไม่มีรายวิชา</td></tr>';
                return;
            }
            // render แถวตาราง ปุ่มลบแต่ละวิชาส่ง en_id ไปยัง delCourse()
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

// ===== addCourse: เพิ่มวิชาให้นิสิตผ่าน AJAX =====
function addCourse() {
    const courseId = document.getElementById('add-course-select').value;
    const semester = document.getElementById('add-semester').value;
    const year     = document.getElementById('add-year').value;
    const msg      = document.getElementById('course-msg');
    msg.textContent = ''; // ล้าง error เดิม

    // สร้าง FormData สำหรับ POST
    const fd = new FormData();
    fd.append('ajax_add_course', '1');      // บอก PHP ว่าเป็น action นี้
    fd.append('student_id', _currentStudentId);
    fd.append('course_id',  courseId);
    fd.append('semester',   semester);
    fd.append('year',       year);

    fetch('s_view_all.php', { method:'POST', body:fd })
        .then(r => r.json())
        .then(res => {
            if (res.ok) {
                loadCourses(_currentStudentId); // reload ตารางวิชา
            } else {
                msg.textContent = '⚠️ ' + (res.msg || 'เกิดข้อผิดพลาด'); // แสดง error
            }
        });
}

// ===== delCourse: ลบวิชาออกจาก enrollment ผ่าน AJAX =====
function delCourse(enId) {
    // ขอ confirm ก่อนลบ
    if (!confirm('ต้องการลบวิชานี้ออกจากรายการ?')) return;

    const fd = new FormData();
    fd.append('ajax_del_course', '1'); // บอก PHP ว่าเป็น action นี้
    fd.append('en_id', enId);

    fetch('s_view_all.php', { method:'POST', body:fd })
        .then(() => loadCourses(_currentStudentId)); // reload ตารางหลังลบ
}
</script>
</body>
</html>