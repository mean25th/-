<?php
// ============================================================
// student/submit_request.php
// ไฟล์รับ POST สำหรับนิสิตยื่นคำขอฝึกงาน (เวอร์ชัน simplified)
// คล้ายกับ save_internship.php แต่รับข้อมูลน้อยกว่า (ไม่รับที่อยู่ / ข้อมูลบริษัทแบบละเอียด)
// เมื่อสำเร็จ redirect ไป view_status.php
// ============================================================

session_start(); // เริ่ม session
require_once '../includes/db_connect.php'; // โหลดการเชื่อมต่อ DB

// ตรวจสอบว่าเป็น POST request และนิสิตล็อกอินอยู่
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_SESSION['u_id'])) {
    $u_id = $_SESSION['u_id']; // ดึง u_id จาก session

    try {
        // ── STEP 1: ดึง student_id จาก u_id ──
        $stmt = $conn->prepare("SELECT student_id FROM students WHERE u_id = :u_id LIMIT 1");
        $stmt->execute(['u_id' => $u_id]);
        $student_data = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$student_data) {
            die("ไม่พบข้อมูลนิสิตในระบบ");
        }
        $student_id = $student_data['student_id'];

        // ── STEP 2: รับค่าจากฟอร์ม ──
        $company_name = trim($_POST['company_name'] ?? ''); // ชื่อบริษัท
        $position     = trim($_POST['position']     ?? ''); // ตำแหน่งที่สมัคร

        // ── STEP 3: จัดการข้อมูลบริษัท ──
        // เช็คว่ามีบริษัทนี้ในระบบแล้วหรือไม่
        $stmt_comp = $conn->prepare("SELECT company_id FROM companies WHERE name = :name LIMIT 1");
        $stmt_comp->execute(['name' => $company_name]);
        $comp = $stmt_comp->fetch(PDO::FETCH_ASSOC);

        if ($comp) {
            // ถ้ามีแล้วให้ดึง company_id เดิมมาใช้
            $final_company_id = $comp['company_id'];
        } else {
            // ถ้าเป็นบริษัทใหม่ ให้สร้าง ID ใหม่แบบ random และ INSERT
            $final_company_id = 'COMP' . rand(1000, 9999);
            $stmt_new_comp = $conn->prepare("INSERT INTO companies (company_id, name) VALUES (:cid, :cname)");
            $stmt_new_comp->execute(['cid' => $final_company_id, 'cname' => $company_name]);
        }

        // ── STEP 4: จัดการอัปโหลดไฟล์ PDF ──
        $pdf_path = null; // null = ยังไม่มีไฟล์แนบ

        if (isset($_FILES['pdf_file']) && $_FILES['pdf_file']['error'] == 0) {
            // ตรวจสอบว่าเป็นไฟล์ .pdf จริงๆ
            $file_ext = strtolower(pathinfo($_FILES['pdf_file']['name'], PATHINFO_EXTENSION));

            if ($file_ext === 'pdf') {
                // ตั้งชื่อไฟล์ใหม่: รหัสนิสิต_timestamp.pdf
                $new_filename = $student_id . '_' . time() . '.pdf';
                $upload_dir   = '../uploads/';

                // สร้างโฟลเดอร์ uploads ถ้ายังไม่มี
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0777, true);
                }

                // ย้ายไฟล์จาก tmp ไปยัง uploads folder
                if (move_uploaded_file($_FILES['pdf_file']['tmp_name'], $upload_dir . $new_filename)) {
                    $pdf_path = $new_filename;
                } else {
                    die("ข้อผิดพลาด: อัปโหลดไฟล์ไม่สำเร็จ กรุณาตรวจสอบว่ามีโฟลเดอร์ uploads อยู่จริง");
                }
            } else {
                // ถ้าไม่ใช่ไฟล์ PDF ให้แสดง error
                die("ข้อผิดพลาด: ระบบรองรับเฉพาะไฟล์ .pdf เท่านั้น");
            }
        }

        // ── STEP 5: บันทึกข้อมูลลงตาราง internship_requests ──
        // เช็คก่อนว่านิสิตคนนี้เคยส่งคำขอแล้วหรือไม่
        $check_stmt = $conn->prepare("SELECT request_id FROM internship_requests WHERE student_id = :student_id LIMIT 1");
        $check_stmt->execute(['student_id' => $student_id]);

        if ($check_stmt->rowCount() > 0) {
            // ── กรณีเคยส่งแล้ว (เช่น อาจารย์ตีกลับ): UPDATE ข้อมูลเดิม ──
            $sql = "UPDATE internship_requests SET company_id = :company_id, position = :position, status = 'รับคำขอ', remark = NULL";

            // ถ้ามีการอัปโหลด PDF ใหม่ ให้ update pdf_path ด้วย
            if ($pdf_path) {
                $sql .= ", pdf_path = :pdf_path";
            }
            $sql .= " WHERE student_id = :student_id";

            $update_stmt = $conn->prepare($sql);
            $params = [
                'company_id' => $final_company_id,
                'position'   => $position,
                'student_id' => $student_id
            ];
            if ($pdf_path) {
                $params['pdf_path'] = $pdf_path;
            }
            $update_stmt->execute($params);

        } else {
            // ── กรณีส่งครั้งแรก: INSERT สร้างแถวใหม่ ──
            // ใช้ rand() สุ่ม request_id เพื่อป้องกัน duplicate / empty value
            $request_id = 'REQ' . rand(10000, 99999);

            $sql = "INSERT INTO internship_requests (request_id, student_id, company_id, position, status, pdf_path) 
                    VALUES (:request_id, :student_id, :company_id, :position, 'รับคำขอ', :pdf_path)";
            $insert_stmt = $conn->prepare($sql);
            $insert_stmt->execute([
                'request_id' => $request_id,
                'student_id' => $student_id,
                'company_id' => $final_company_id,
                'position'   => $position,
                'pdf_path'   => $pdf_path
            ]);
        }

        // บันทึกสำเร็จ → redirect กลับหน้าสถานะนิสิต
        header("Location: view_status.php?success=1");
        exit();

    } catch (PDOException $e) {
        // แสดง error จากฐานข้อมูล
        die("เกิดข้อผิดพลาดฐานข้อมูล: " . $e->getMessage());
    }

} else {
    // ถ้าเข้าโดยไม่ผ่านฟอร์ม ให้ redirect กลับ
    header("Location: view_status.php");
    exit();
}
?>