<?php
$servername = "127.0.0.1";
$username = "root";
$password = "";
$dbname = "dcsy";

// 创建连接
$conn = new mysqli($servername, $username, $password, $dbname);
$conn->set_charset("utf8mb4");
// 检查连接是否成功
if ($conn->connect_error) {
    die("连接失败: " . $conn->connect_error);
}
?>