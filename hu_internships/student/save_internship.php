<?php
// ============================================================
// student/save_internship.php
// ไฟล์รับ POST สำหรับบันทึกข้อมูลคำขอฝึกงานของนิสิต
// จัดการ: ข้อมูลบริษัท, อัปโหลด PDF, INSERT/UPDATE internship_requests
// ไม่มี HTML เพราะเป็น Backend Handler เมื่อสำเร็จ redirect ไป view_status.php
// ============================================================

session_start(); // เริ่ม session เพื่อดึง u_id ของนิสิตที่ล็อกอินอยู่
require_once '../includes/db_connect.php'; // โหลดการเชื่อมต่อ DB

// ตรวจสอบว่าเป็น POST request และนิสิตล็อกอินอยู่ (มี session u_id)
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_SESSION['u_id'])) {
    $u_id = $_SESSION['u_id']; // ดึง u_id จาก session

    try {
        // ── STEP 1: ดึง student_id จาก u_id (แปลง login id → รหัสนิสิต) ──
        $stmt = $conn->prepare("SELECT student_id FROM students WHERE u_id = :u_id");
        $stmt->execute(['u_id' => $u_id]);
        $student_data = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$student_data) {
            die("ไม่พบข้อมูลนิสิตในระบบ"); // ถ้าไม่พบให้หยุดทำงาน
        }
        $student_id = $student_data['student_id'];

        // ── STEP 2: รับค่าจากฟอร์ม ──
        $student_phone   = $_POST['student_phone']   ?? ''; // เบอร์โทรนิสิต
        $student_address = $_POST['student_address'] ?? ''; // ที่อยู่นิสิต
        $company_name    = trim($_POST['company_name']);     // ชื่อบริษัท (trim ช่องว่าง)
        $company_address = $_POST['company_address'] ?? ''; // ที่อยู่บริษัท
        $company_phone   = $_POST['company_phone']   ?? ''; // เบอร์บริษัท
        $company_email   = $_POST['company_email']   ?? ''; // อีเมลบริษัท
        $position        = $_POST['position']        ?? ''; // ตำแหน่งที่สมัคร

        // ── STEP 3: จัดการข้อมูลบริษัท ──
        // เช็คก่อนว่ามีบริษัทนี้ในระบบแล้วหรือไม่ (เทียบจากชื่อ)
        $stmt_check = $conn->prepare("SELECT company_id FROM companies WHERE name = :name LIMIT 1");
        $stmt_check->execute(['name' => $company_name]);
        $existing_company = $stmt_check->fetch(PDO::FETCH_ASSOC);

        if ($existing_company) {
            // ถ้ามีแล้วให้ดึง company_id มาใช้ต่อ
            $company_id = $existing_company['company_id'];
        } else {
            // ถ้าเป็นบริษัทใหม่ ให้สร้าง company_id โดยใช้ timestamp เป็น suffix
            $company_id = "CORP" . time();
            $stmt_ins_com = $conn->prepare("INSERT INTO companies (company_id, name, address, phone, email) 
                                            VALUES (:id, :name, :addr, :phone, :email)");
            $stmt_ins_com->execute([
                'id'    => $company_id,
                'name'  => $company_name,
                'addr'  => $company_address,
                'phone' => $company_phone,
                'email' => $company_email
            ]);
        }

        // ── STEP 4: จัดการอัปโหลดไฟล์ PDF ──
        $pdf_path = ""; // ค่าเริ่มต้นถ้าไม่มีไฟล์แนบ

        if (isset($_FILES['pdf_file']) && $_FILES['pdf_file']['error'] == 0) {
            // กำหนด path ของโฟลเดอร์ uploads (ใช้ __DIR__ เพื่อได้ path แบบ absolute)
            $target_dir = __DIR__ . "/../uploads/";

            // สร้างโฟลเดอร์ uploads ถ้ายังไม่มี
            if (!is_dir($target_dir)) {
                mkdir($target_dir, 0777, true);
            }

            // ตั้งชื่อไฟล์ใหม่: timestamp_internship_รหัสนิสิต.นามสกุล
            $file_extension = pathinfo($_FILES["pdf_file"]["name"], PATHINFO_EXTENSION);
            $file_name      = time() . "_internship_" . $student_id . "." . $file_extension;
            $target_file    = $target_dir . $file_name;

            // ย้ายไฟล์จาก tmp ไปยัง uploads folder
            if (move_uploaded_file($_FILES["pdf_file"]["tmp_name"], $target_file)) {
                $pdf_path = $file_name; // เก็บแค่ชื่อไฟล์ (ไม่เก็บ full path)
            }
        }

        // ── STEP 5: บันทึกลงตาราง internship_requests ──
        // เช็คก่อนว่านิสิตคนนี้เคยส่งคำขอไว้แล้วหรือไม่
        $check = $conn->prepare("SELECT request_id FROM internship_requests WHERE student_id = :sid LIMIT 1");
        $check->execute(['sid' => $student_id]);
        $existing = $check->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            // ── กรณีเคยส่งแล้ว: UPDATE ข้อมูลเดิม และ reset status กลับเป็น "รับเรื่องเข้าระบบ" ──
            $sql = "UPDATE internship_requests SET company_id=:company_id, position=:position, status='รับเรื่องเข้าระบบ', remark=NULL";
            // ถ้ามีการอัปโหลด PDF ใหม่ ให้เพิ่ม column pdf_path ใน query ด้วย
            if ($pdf_path) $sql .= ", pdf_path=:pdf_path";
            $sql .= " WHERE student_id=:student_id";

            $params = ['company_id' => $company_id, 'position' => $position, 'student_id' => $student_id];
            if ($pdf_path) $params['pdf_path'] = $pdf_path;
            $conn->prepare($sql)->execute($params);

        } else {
            // ── กรณีส่งครั้งแรก: INSERT สร้างแถวใหม่ ──
            $request_id = 'REQ' . strtoupper(uniqid()); // สร้าง request_id แบบ unique
            $sql = "INSERT INTO internship_requests (request_id, student_id, company_id, position, status, pdf_path, request_date) 
                    VALUES (:request_id, :student_id, :company_id, :position, 'รับเรื่องเข้าระบบ', :pdf_path, NOW())";
            $conn->prepare($sql)->execute([
                ':request_id' => $request_id,
                ':student_id' => $student_id,
                ':company_id' => $company_id,
                ':position'   => $position,
                ':pdf_path'   => $pdf_path
            ]);
        }

        // ── STEP 6: อัปเดตเบอร์โทรนิสิตในตาราง students (ถ้ากรอกมาใหม่) ──
        if (!empty($student_phone)) {
            $update_stmt = $conn->prepare("UPDATE students SET phone = :phone WHERE student_id = :sid");
            $update_stmt->execute(['phone' => $student_phone, 'sid' => $student_id]);
        }

        // บันทึกสำเร็จ → redirect กลับหน้าสถานะนิสิต พร้อม query string แจ้งว่าสำเร็จ
        header("Location: view_status.php?success=1");
        exit();

    } catch (PDOException $e) {
        // แสดง error ถ้าเกิดปัญหาจากฐานข้อมูล
        echo "เกิดข้อผิดพลาด: " . $e->getMessage();
    }

} else {
    // ถ้าเข้าถึงโดยไม่ผ่านฟอร์ม (เช่น พิมพ์ URL ตรงๆ) ให้แจ้งว่าไม่มีสิทธิ์
    echo "ไม่มีสิทธิ์เข้าถึงหน้านี้";
}
?>