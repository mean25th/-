<?php
// ============================================================
// teacher/update_status.php
// ไฟล์รับ POST สำหรับอาจารย์อัปเดตสถานะคำขอฝึกงาน
// ไม่มี HTML เพราะทำหน้าที่เป็น "Backend Handler" เท่านั้น
// รับข้อมูลจากฟอร์มใน view_all.php แล้ว redirect กลับ
// ============================================================

session_start(); // เริ่ม session
require_once '../includes/db_connect.php'; // โหลดการเชื่อมต่อ DB (อยู่ใน folder teacher/ จึงต้องใช้ ../)

// ตรวจสอบว่าเป็น POST request และมี request_id ส่งมาจากฟอร์ม
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['request_id'])) {

    // รับค่าจากฟอร์ม
    $request_id = $_POST['request_id']; // รหัสคำขอที่ต้องการอัปเดต
    $status     = $_POST['status'];     // สถานะใหม่ที่อาจารย์เลือก
    $remark     = $_POST['remark'];     // หมายเหตุจากอาจารย์ (เช่น เหตุผลที่ไม่อนุมัติ)

    try {
        // อัปเดตสถานะและหมายเหตุในตาราง internship_requests
        $sql  = "UPDATE internship_requests SET status = :status, remark = :remark WHERE request_id = :request_id";
        $stmt = $conn->prepare($sql);
        $stmt->execute([
            'status'     => $status,
            'remark'     => $remark,
            'request_id' => $request_id
        ]);

        // อัปเดตสำเร็จ → redirect กลับหน้า view_all.php พร้อม query string แจ้งว่าสำเร็จ
        header("Location: view_all.php?update=success");
        exit();

    } catch (PDOException $e) {
        // ถ้าเกิดข้อผิดพลาดจาก DB ให้หยุดและแสดงข้อความ error
        die("Error: " . $e->getMessage());
    }
}
?>