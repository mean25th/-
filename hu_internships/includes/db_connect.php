<?php
// ============================================================
// includes/db_connect.php
// ไฟล์สำหรับเชื่อมต่อฐานข้อมูล MySQL ผ่าน PDO
// ใช้ require_once ในทุกไฟล์ที่ต้องการใช้งานฐานข้อมูล
// ============================================================

// กำหนดค่าสำหรับเชื่อมต่อฐานข้อมูล
$host     = "localhost";           // ชื่อ host (ใช้ localhost สำหรับ XAMPP)
$dbname   = "internship_system";  // ชื่อ database ที่สร้างไว้ใน phpMyAdmin / DBeaver
$username = "root";               // username ค่าเริ่มต้นของ XAMPP
$password = "";                   // password ค่าเริ่มต้นของ XAMPP (ไม่มีรหัสผ่าน)

try {
    // สร้างการเชื่อมต่อ PDO พร้อมกำหนด charset เป็น utf8mb4 (รองรับภาษาไทย + emoji)
    $conn = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);

    // ตั้งค่าให้ PDO แสดง Error เป็น Exception เมื่อเกิดข้อผิดพลาด
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

} catch(PDOException $e) {
    // ถ้าเชื่อมต่อไม่ได้ ให้หยุดการทำงานและแสดงข้อความ Error
    die("เชื่อมต่อฐานข้อมูลไม่ได้: " . $e->getMessage());
}
?>