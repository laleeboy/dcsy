<?php
session_start();

// 权限验证-是否已经登录
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

//获取管理员的信息
$admin_info = $_SESSION['admin_info'];
$currentAdminType = $admin_info['adminType']; // 当前管理员级别
$currentAdminId = $admin_info['id']; // 当前管理员ID
$currentCampusId = $admin_info['campusId']; // 当前管理员所属校区ID

// 权限验证-仅允许10级及以上管理员访问
if ($currentAdminType < 10) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}

// 引入数据库连接文件
include '../db_connection.php';

// 检查数据库连接
if (!$conn) {
    if (isset($_GET['action']) && $_GET['action'] === 'get_seats') {
        header("Content-Type: application/json");
        echo json_encode(['status' => 0, 'msg' => '数据库连接失败: ' . mysqli_connect_error()]);
        exit();
    }
    die("数据库连接失败: " . mysqli_connect_error());
}

// 获取客户端IP地址
function getClientIP() {
    $ip = '未知IP';
    if (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) $ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
    elseif (isset($_SERVER['HTTP_CLIENT_IP'])) $ip = $_SERVER['HTTP_CLIENT_IP'];
    elseif (isset($_SERVER['REMOTE_ADDR'])) $ip = $_SERVER['REMOTE_ADDR'];
    
    // 处理多IP场景（取第一个非内网IP）
    $ipList = explode(',', $ip);
    foreach ($ipList as $item) {
        $item = trim($item);
        if (!preg_match('/^(10\.|172\.16\.|192\.168\.|127\.)/', $item)) {
            $ip = $item;
            break;
        }
    }
    return $ip;
}

// 操作日志记录函数
function recordOperationLog($conn, $adminId, $opType, $opContent, $opStatus, $ip, $userAgent) {
    $sql = "INSERT INTO system_operation_log (
                admin_id, operation_type, operation_content, operation_status, 
                ip_address, user_agent, operation_time
            ) VALUES (?, ?, ?, ?, ?, ?, NOW())";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ississ", $adminId, $opType, $opContent, $opStatus, $ip, $userAgent);
    $stmt->execute();
    $stmt->close();
}

// 获取本校区管理员列表（供10级管理员查询伴学师使用）
function getCampusAdmins($conn, $currentCampusId) {
    $admins = [];
    $sql = "SELECT id, adminName FROM admin_info WHERE (campusId = ? OR campusId = 1) AND isHide = FALSE ORDER BY adminName";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $currentCampusId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $admins[] = $row;
    }
    $stmt->close();
    return $admins;
}

// 【AJAX接口 - 根据教室ID获取对应座位】
if (isset($_GET['action']) && $_GET['action'] === 'get_seats' && isset($_GET['classroomId'])) {
    $classroomId = (int)$_GET['classroomId'];
    $seats = [];
    
    $sql = "SELECT id, seatNo FROM classroom_seat WHERE classroomId = ? ORDER BY seatNo";
    $stmt = $conn->prepare($sql);
    
    if (!$stmt) {
        header("Content-Type: application/json");
        echo json_encode(['status' => 0, 'msg' => 'SQL准备失败: ' . $conn->error]);
        exit();
    }
    
    $stmt->bind_param("i", $classroomId);
    if (!$stmt->execute()) {
        header("Content-Type: application/json");
        echo json_encode(['status' => 0, 'msg' => '查询执行失败: ' . $stmt->error]);
        $stmt->close();
        exit();
    }
    
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $seats[] = $row;
    }
    $stmt->close();
    
    header("Content-Type: application/json");
    echo json_encode([
        'status' => 1,
        'msg' => '成功加载' . count($seats) . '个座位',
        'data' => $seats
    ]);
    exit();
}

// 处理查询参数（默认起止日期为当前日期）
$currentDate = date('Y-m-d');
$startDate = isset($_GET['startDate']) ? trim($_GET['startDate']) : $currentDate;
$endDate = isset($_GET['endDate']) ? trim($_GET['endDate']) : $currentDate;
$searchAdminName = isset($_GET['searchAdminName']) ? trim($_GET['searchAdminName']) : ''; // 10级查询伴学师
$searchStudentName = isset($_GET['searchStudentName']) ? trim($_GET['searchStudentName']) : ''; // 10级查询学生

// 获取本校区管理员列表（仅10级需要）
$campusAdmins = [];
if ($currentAdminType == 10) {
    $campusAdmins = getCampusAdmins($conn, $currentCampusId);
}

// 获取所有学生信息（用于多选框）
$students = [];
$studentSql = "SELECT id, studentId, studentName, pinyin 
               FROM student_info 
               WHERE campusId = ? OR campusId = 1 
               ORDER BY pinyin";
$studentStmt = $conn->prepare($studentSql);
$studentStmt->bind_param("i", $currentCampusId);
$studentStmt->execute();
$studentResult = $studentStmt->get_result();
while ($row = $studentResult->fetch_assoc()) {
    $students[] = $row;
}
$studentStmt->close();

// 获取所有科目信息（用于下拉选择）
$subjects = [];
$subjectSql = "SELECT id, subjectName FROM subject_info ORDER BY subjectName";
$subjectStmt = $conn->prepare($subjectSql);
$subjectStmt->execute();
$subjectResult = $subjectStmt->get_result();
while ($row = $subjectResult->fetch_assoc()) {
    $subjects[] = $row;
}
$subjectStmt->close();

// 获取所有教室信息（用于下拉选择）
$classrooms = [];
$classroomSql = "SELECT id, classroomName 
                 FROM classroom_info 
                 WHERE campusId = ? OR campusId = 1 
                 ORDER BY classroomName";
$classroomStmt = $conn->prepare($classroomSql);
$classroomStmt->bind_param("i", $currentCampusId);
$classroomStmt->execute();
$classroomResult = $classroomStmt->get_result();
while ($row = $classroomResult->fetch_assoc()) {
    $classrooms[] = $row;
}
$classroomStmt->close();

// 处理添加课时记录（支持多学生，逐条插入）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_class_hour'])) {
    $studentIds = isset($_POST['studentIds']) ? array_filter(array_map('intval', $_POST['studentIds'])) : [];
    $subjectId = (int)$_POST['subjectId'];
    $startTime = $_POST['startTime'];
    $endTime = $_POST['endTime'];
    $classroomId = !empty($_POST['classroomId']) ? (int)$_POST['classroomId'] : 0;
    $seatId = !empty($_POST['seatId']) ? (int)$_POST['seatId'] : 0;
    $remark = trim($_POST['remark']);
    
    // 验证必填字段
    if (empty($studentIds)) {
        $error = "请至少选择一名学生";
        recordOperationLog($conn, $currentAdminId, '添加课时记录', "添加失败：{$error}", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
    } elseif (empty($subjectId) || empty($startTime) || empty($endTime)) {
        $error = "请填写所有必填字段（科目、开始时间、结束时间）";
        recordOperationLog($conn, $currentAdminId, '添加课时记录', "添加失败：{$error}", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
    } elseif (empty($classroomId) || empty($seatId)) {
        $error = "请选择教室和座位";
        recordOperationLog($conn, $currentAdminId, '添加课时记录', "添加失败：{$error}", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
    } elseif (strtotime($startTime) > strtotime($endTime)) {
        $error = "开始时间不能晚于结束时间";
        recordOperationLog($conn, $currentAdminId, '添加课时记录', "添加失败：{$error}", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
    } else {
        $successCount = 0;
        $failCount = 0;
        $failReasons = [];
        
        // 循环插入选中的学生
        foreach ($studentIds as $studentId) {
            $addSql = "INSERT INTO class_hour (
                        studentId, subjectId, adminId, startTime, endTime, 
                        classroomId, seatId, campusId, remark
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $addStmt = $conn->prepare($addSql);
            $addStmt->bind_param(
                "iiissiiis", 
                $studentId, $subjectId, $currentAdminId, $startTime, $endTime,
                $classroomId, $seatId, $currentCampusId, $remark
            );
            
            if ($addStmt->execute()) {
                $successCount++;
            } else {
                $failCount++;
                $failReasons[] = "学生ID:{$studentId}，原因:{$conn->error}";
            }
            $addStmt->close();
        }
        
        // 记录操作日志
        $total = count($studentIds);
        if ($successCount > 0) {
            $success = "成功添加 {$successCount}/{$total} 条课时记录";
            recordOperationLog(
                $conn, $currentAdminId, '添加课时记录', 
                "批量添加成功（成功:{$successCount}，失败:{$failCount}）", 
                1, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知'
            );
        }
        if ($failCount > 0) {
            $error = "添加失败 {$failCount}/{$total} 条记录：" . implode('；', $failReasons);
            recordOperationLog(
                $conn, $currentAdminId, '添加课时记录', 
                "批量添加失败：{$error}", 
                0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知'
            );
        }
    }
}

// 处理编辑课时记录（权限区分）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_class_hour'])) {
    $id = (int)$_POST['id'];
    $studentId = (int)$_POST['studentId'];
    $subjectId = (int)$_POST['subjectId'];
    $startTime = $_POST['startTime'];
    $endTime = $_POST['endTime'];
    $classroomId = !empty($_POST['classroomId']) ? (int)$_POST['classroomId'] : 0;
    $seatId = !empty($_POST['seatId']) ? (int)$_POST['seatId'] : 0;
    $remark = trim($_POST['remark']);
    
    // 验证记录权限（差异化条件）
    $checkSql = "SELECT id FROM class_hour WHERE id = ? AND campusId = ?";
    $params = [$id, $currentCampusId];
    
    // 大于10级管理员需额外验证adminId
    if ($currentAdminType > 10) {
        $checkSql .= " AND adminId = ?";
        $params[] = $currentAdminId;
    }
    
    $checkStmt = $conn->prepare($checkSql);
    // 绑定参数（根据参数数量动态处理）
    if (count($params) == 2) {
        $checkStmt->bind_param("ii", ...$params);
    } else {
        $checkStmt->bind_param("iii", ...$params);
    }
    
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    
    if ($checkResult->num_rows === 0) {
        $error = "课时记录不存在或您没有权限编辑";
        recordOperationLog($conn, $currentAdminId, '编辑课时记录', "编辑失败：{$error}（ID：{$id}）", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
        $checkStmt->close();
    } else {
        $checkStmt->close();
        
        // 验证必填字段
        if (empty($studentId) || empty($subjectId) || empty($startTime) || empty($endTime)) {
            $error = "请填写所有必填字段（学生、科目、开始时间、结束时间）";
            recordOperationLog($conn, $currentAdminId, '编辑课时记录', "编辑失败：{$error}（ID：{$id}）", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
        } elseif (empty($classroomId) || empty($seatId)) {
            $error = "请选择教室和座位";
            recordOperationLog($conn, $currentAdminId, '编辑课时记录', "编辑失败：{$error}（ID：{$id}）", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
        } elseif (strtotime($startTime) > strtotime($endTime)) {
            $error = "开始时间不能晚于结束时间";
            recordOperationLog($conn, $currentAdminId, '编辑课时记录', "编辑失败：{$error}（ID：{$id}）", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
        } else {
            // 更新课时记录
            $editSql = "UPDATE class_hour SET 
                    studentId = ?, 
                    subjectId = ?, 
                    startTime = ?, 
                    endTime = ?, 
                    classroomId = ?, 
                    seatId = ?, 
                    remark = ? 
                    WHERE id = ?";
            
            $editStmt = $conn->prepare($editSql);
            $editStmt->bind_param(
                "iississs", 
                $studentId, $subjectId, $startTime, $endTime,
                $classroomId, $seatId, $remark, $id
            );
            
            if ($editStmt->execute()) {
                $success = "课时记录更新成功";
                recordOperationLog(
                    $conn, $currentAdminId, '编辑课时记录', 
                    "编辑成功（ID：{$id}，学生ID：{$studentId}）", 
                    1, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知'
                );
            } else {
                $error = "更新失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '编辑课时记录', "编辑失败：{$error}（ID：{$id}）", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
            }
            $editStmt->close();
        }
    }
}

// 处理删除课时记录（权限区分）
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    
    // 验证记录权限（差异化条件）
    $delCheckSql = "SELECT id FROM class_hour WHERE id = ? AND campusId = ?";
    $params = [$id, $currentCampusId];
    
    // 大于10级管理员需额外验证adminId
    if ($currentAdminType > 10) {
        $delCheckSql .= " AND adminId = ?";
        $params[] = $currentAdminId;
    }
    
    $delCheckStmt = $conn->prepare($delCheckSql);
    // 绑定参数
    if (count($params) == 2) {
        $delCheckStmt->bind_param("ii", ...$params);
    } else {
        $delCheckStmt->bind_param("iii", ...$params);
    }
    
    $delCheckStmt->execute();
    $delCheckResult = $delCheckStmt->get_result();
    
    if ($delCheckResult->num_rows === 0) {
        $error = "课时记录不存在或您没有权限删除";
        recordOperationLog($conn, $currentAdminId, '删除课时记录', "删除失败：{$error}（ID：{$id}）", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
    } else {
        $delSql = "DELETE FROM class_hour WHERE id = ?";
        $delStmt = $conn->prepare($delSql);
        $delStmt->bind_param("i", $id);
        
        if ($delStmt->execute()) {
            $success = "课时记录已删除";
            recordOperationLog(
                $conn, $currentAdminId, '删除课时记录', 
                "删除成功（ID：{$id}）", 
                1, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知'
            );
        } else {
            $error = "删除失败: " . $conn->error;
            recordOperationLog($conn, $currentAdminId, '删除课时记录', "删除失败：{$error}（ID：{$id}）", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
        }
        $delStmt->close();
    }
    $delCheckStmt->close();
    
    // 跳转回列表页（携带查询参数）
    $redirectUrl = "class_hour.php?startDate=" . urlencode($startDate) . "&endDate=" . urlencode($endDate);
    if ($currentAdminType == 10) {
        $redirectUrl .= "&searchAdminName=" . urlencode($searchAdminName) . "&searchStudentName=" . urlencode($searchStudentName);
    }
    header("Location: " . $redirectUrl);
    exit();
}

// 分页处理
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// 构建查询条件（核心：差异化权限）
$conditions = "WHERE campusId = {$currentCampusId}";

// 1. 时间条件（所有级别通用，默认当前日期）
$startDateTime = $conn->real_escape_string($startDate) . ' 00:00:00';
$endDateTime = $conn->real_escape_string($endDate) . ' 23:59:59';
$conditions .= " AND startTime BETWEEN '{$startDateTime}' AND '{$endDateTime}'";

// 2. 管理员级别条件（>10级仅看自己的记录）
if ($currentAdminType > 10) {
    $conditions .= " AND adminId = {$currentAdminId}";
}

// 3. 10级管理员额外查询条件（伴学师、学生姓名）
if ($currentAdminType == 10) {
    // 伴学师姓名查询
    if (!empty($searchAdminName)) {
        $searchAdminName = $conn->real_escape_string($searchAdminName);
        $conditions .= " AND adminName LIKE '%{$searchAdminName}%'";
    }
    // 学生姓名查询
    if (!empty($searchStudentName)) {
        $searchStudentName = $conn->real_escape_string($searchStudentName);
        $conditions .= " AND studentName LIKE '%{$searchStudentName}%'";
    }
}

// 获取总记录数
$countSql = "SELECT COUNT(*) AS total FROM class_hour_view {$conditions}";
$countResult = $conn->query($countSql);
$total = 0;
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}

// 计算总页数
$totalPages = ceil($total / $limit);

// 获取当前页的课时记录列表（从视图读取）
$classHours = [];
$hourSql = "SELECT * FROM class_hour_view 
                      {$conditions} 
                      ORDER BY startTime DESC, id DESC 
                      LIMIT {$limit} OFFSET {$offset}";
$hourResult = $conn->query($hourSql);
if ($hourResult) {
    while ($row = $hourResult->fetch_assoc()) {
        // 格式化时间显示
        $row['startTime_show'] = date('Y-m-d H:i', strtotime($row['startTime']));
        $row['endTime_show'] = date('Y-m-d H:i', strtotime($row['endTime']));
        // 计算时长
        $startTimestamp = strtotime($row['startTime']);
        $endTimestamp = strtotime($row['endTime']);
        $duration = round(($endTimestamp - $startTimestamp) / 3600, 1); // 小时
        $row['duration_show'] = $duration . '小时';
        
        $classHours[] = $row;
    }
    $hourResult->close();
}

// 关闭数据库连接
$conn->close();

// 生成对应级别的控制台跳转链接
$dashboardUrl = "../admin{$currentAdminType}/admin{$currentAdminType}_dashboard.php";

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>学生课时记录管理</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    
    <!-- Tailwind配置 -->
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#165DFF',
                        danger: '#FF4D4F',
                        success: '#52C41A'
                    },
                }
            }
        }
    </script>
    
    <style type="text/tailwindcss">
        @layer utilities {
            .btn {
                @apply px-4 py-2 rounded transition-colors font-medium;
            }
            .btn-primary {
                @apply bg-primary text-white hover:bg-primary/90;
            }
            .btn-secondary {
                @apply bg-gray-200 text-gray-800 hover:bg-gray-300;
            }
            .btn-danger {
                @apply bg-danger text-white hover:bg-danger/90;
            }
            .checkbox-group {
                @apply max-h-60 overflow-y-auto border border-gray-200 rounded p-2;
            }
            .checkbox-item {
                @apply flex items-center mb-2 last:mb-0;
            }
            .checkbox-item input {
                @apply mr-2 h-4 w-4 text-primary;
            }
            .modal-backdrop {
                z-index: 9998 !important;
            }
            .modal-content {
                z-index: 9999 !important;
                position: fixed !important;
                top: 50% !important;
                left: 50% !important;
                transform: translate(-50%, -50%) !important;
                margin: 0 !important;
                max-height: 80vh !important;
                overflow-y: auto !important;
                width: 90% !important;
                max-width: 600px !important;
            }
            .search-group {
                @apply w-full lg:w-auto mb-4 lg:mb-0;
            }
        }
    </style>
</head>
<body class="bg-gray-50 font-sans">
    <!-- 顶部导航 -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <!-- 左侧Logo和返回 -->
                <div class="flex items-center">
					<a href="<?php echo $dashboardUrl; ?>" class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-clock-o text-primary text-2xl ml-4 mr-2"></i>
                    <span class="text-xl font-bold text-gray-800">学生课时记录管理</span>
                    <span class="ml-3 text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        管理员: <?php echo htmlspecialchars($admin_info['adminName']); ?> (<?php echo $currentAdminType; ?>级)
                    </span>
                </div>
                
                <!-- 右侧用户信息 -->
                <div class="relative">
                    <button id="user-menu-button" class="flex items-center">
                        <img class="h-8 w-8 rounded-full" src="https://picsum.photos/id/1005/40/40" alt="管理员头像">
                        <span class="ml-2 hidden md:block text-sm font-medium text-gray-700">
                            <?php echo htmlspecialchars($admin_info['adminName']); ?>
                        </span>
                        <i class="fa fa-chevron-down ml-1 text-xs text-gray-500"></i>
                    </button>
                    
                    <!-- 用户菜单 -->
                    <div id="user-menu" class="hidden absolute right-0 mt-2 w-48 bg-white shadow-lg rounded py-1 z-50">
                        <a href="#" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                            <i class="fa fa-user mr-2"></i>个人资料
                        </a>
                        <a href="../logout.php" class="block px-4 py-2 text-sm text-danger hover:bg-gray-100">
                            <i class="fa fa-sign-out mr-2"></i>退出登录
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </header>

    <!-- 主内容区 -->
    <main class="p-4 pt-20">
        <!-- 页面标题 -->
        <div class="mb-6">
            <h1 class="text-xl font-bold text-gray-800">学生课时记录管理</h1>
            <p class="text-gray-500">
                <?php if ($currentAdminType == 10): ?>
                    管理本校区所有学生课时记录，支持多条件查询
                <?php else: ?>
                    管理您负责的学生课时记录，默认查询当前日期数据
                <?php endif; ?>
            </p>
        </div>
        
        <!-- 消息提示 -->
        <?php if (isset($success)): ?>
        <div class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded mb-6 flex items-center">
            <i class="fa fa-check-circle mr-2"></i>
            <span><?php echo $success; ?></span>
        </div>
        <?php endif; ?>
        
        <?php if (isset($error)): ?>
        <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded mb-6 flex items-center">
            <i class="fa fa-exclamation-circle mr-2"></i>
            <span><?php echo $error; ?></span>
        </div>
        <?php endif; ?>
        
        <!-- 功能区：差异化查询框 + 添加按钮 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 mb-6">
            <form method="get" class="flex flex-col lg:flex-row gap-4 items-start lg:items-center justify-between">
                <!-- 10级管理员：伴学师查询 -->
                <?php if ($currentAdminType == 10): ?>
                    <div class="search-group">
                        <label class="block text-sm font-medium text-gray-700 mb-1">伴学师</label>
                        <select name="searchAdminName" class="w-full lg:w-48 px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">全部伴学师</option>
                            <?php foreach ($campusAdmins as $admin): ?>
                                <option value="<?php echo htmlspecialchars($admin['adminName']); ?>" 
                                    <?php echo $searchAdminName == $admin['adminName'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($admin['adminName']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <!-- 10级管理员：学生姓名查询 -->
                    <div class="search-group">
                        <label class="block text-sm font-medium text-gray-700 mb-1">学生姓名</label>
                        <input type="text" name="searchStudentName" placeholder="输入学生姓名..." 
                               value="<?php echo htmlspecialchars($searchStudentName); ?>" 
                               class="w-full lg:w-48 px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                <?php endif; ?>
                
                <!-- 所有级别：起止日期查询（默认当前日期） -->
                <div class="search-group grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">开始日期</label>
                        <input type="date" name="startDate" value="<?php echo htmlspecialchars($startDate); ?>" 
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">结束日期</label>
                        <input type="date" name="endDate" value="<?php echo htmlspecialchars($endDate); ?>" 
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <!-- 查询和重置按钮 -->
                <div class="search-group flex gap-2">
                    <button type="submit" class="btn btn-primary">
                        <i class="fa fa-search mr-1"></i> 查询
                    </button>
                    <a href="class_hour.php" class="btn btn-secondary">
                        <i class="fa fa-refresh mr-1"></i> 重置
                    </a>
                </div>
                
                <!-- 添加按钮（所有级别都显示） -->
                <button id="add-class-hour-btn" type="button" class="btn btn-primary ml-auto">
                    <i class="fa fa-plus mr-1"></i> 添加课时记录
                </button>
            </form>
        </div>
        
        <!-- 课时记录列表 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">ID</th>
                            <?php if ($currentAdminType == 10): ?>
                                <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">伴学师</th>
                            <?php endif; ?>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">学生信息</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">学习科目</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">开始时间</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">结束时间</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">时长</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">学习地点</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">备注</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($classHours)): ?>
                        <tr>
                            <td colspan="<?php echo $currentAdminType == 10 ? 10 : 9; ?>" class="px-4 py-8 text-center text-gray-500">
                                暂无符合条件的课时记录
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($classHours as $hour): ?>
                        <?php 
                        // 构建删除参数
                        $deleteParams = [
                            'delete' => $hour['id'],
                            'startDate' => $startDate,
                            'endDate' => $endDate
                        ];
                        if ($currentAdminType == 10) {
                            $deleteParams['searchAdminName'] = $searchAdminName;
                            $deleteParams['searchStudentName'] = $searchStudentName;
                        }
                        $deleteQuery = http_build_query($deleteParams);
                        ?>
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $hour['id']; ?></td>
                            <?php if ($currentAdminType == 10): ?>
                                <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($hour['adminName']); ?></td>
                            <?php endif; ?>
                            <td class="px-4 py-3 text-sm">
                                <div class="font-medium text-gray-900"><?php echo htmlspecialchars($hour['studentName']); ?></div>
                                <div class="text-gray-500 text-xs">ID: <?php echo $hour['studentId']; ?></div>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($hour['subjectName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo $hour['startTime_show']; ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo $hour['endTime_show']; ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo $hour['duration_show']; ?></td>
                            <td class="px-4 py-3 text-sm">
                                <?php if (!empty($hour['classroomName'])): ?>
                                <div><?php echo htmlspecialchars($hour['classroomName']); ?></div>
                                <?php endif; ?>
                                <?php if (!empty($hour['seatNo'])): ?>
                                <div class="text-gray-500 text-xs">座位: <?php echo htmlspecialchars($hour['seatNo']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($hour['remark']); ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <!-- 编辑按钮 -->
                                <button class="edit-class-hour text-primary hover:text-primary/80 mr-3" 
                                        data-id="<?php echo htmlspecialchars($hour['id']); ?>"
                                        data-studentid="<?php echo htmlspecialchars($hour['studentId']); ?>"
                                        data-subjectid="<?php echo htmlspecialchars($hour['subjectId']); ?>"
                                        data-starttime="<?php echo htmlspecialchars($hour['startTime']); ?>"
                                        data-endtime="<?php echo htmlspecialchars($hour['endTime']); ?>"
                                        data-classroomid="<?php echo htmlspecialchars($hour['classroomId'] ?? ''); ?>"
                                        data-seatid="<?php echo htmlspecialchars($hour['seatId'] ?? ''); ?>"
                                        data-seatno="<?php echo htmlspecialchars($hour['seatNo'] ?? ''); ?>"
                                        data-remark="<?php echo htmlspecialchars($hour['remark'] ?? ''); ?>">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </button>
                                
                                <!-- 删除按钮 -->
                                <a href="?<?php echo $deleteQuery; ?>" 
                                   class="text-danger hover:text-danger/80" 
                                   onclick="return confirm('确定要删除【<?php echo htmlspecialchars($hour['studentName']); ?>】在【<?php echo $hour['startTime_show']; ?>】的课时记录吗？此操作不可恢复！')">
                                    <i class="fa fa-trash mr-1"></i>删除
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            
            <!-- 分页 -->
            <?php if ($totalPages > 1): ?>
            <div class="px-4 py-3 bg-gray-50 border-t border-gray-200 flex items-center justify-between">
                <div class="text-sm text-gray-700">
                    显示第 <?php echo $offset + 1; ?>-<?php echo min($offset + $limit, $total); ?> 条，共 <?php echo $total; ?> 条记录
                </div>
                <div class="flex items-center gap-1">
                    <?php 
                    // 分页链接携带所有查询参数
                    $pageParams = "startDate=" . urlencode($startDate) . "&endDate=" . urlencode($endDate);
                    if ($currentAdminType == 10) {
                        $pageParams .= "&searchAdminName=" . urlencode($searchAdminName) . "&searchStudentName=" . urlencode($searchStudentName);
                    }
                    ?>
                    
                    <?php if ($page > 1): ?>
                    <a href="?page=1&<?php echo $pageParams; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">首页</a>
                    <a href="?page=<?php echo $page - 1; ?>&<?php echo $pageParams; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">上一页</a>
                    <?php endif; ?>
                    
                    <span class="px-3 py-1 border border-primary bg-primary text-white rounded text-sm"><?php echo $page; ?></span>
                    
                    <?php if ($page < $totalPages): ?>
                    <a href="?page=<?php echo $page + 1; ?>&<?php echo $pageParams; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">下一页</a>
                    <a href="?page=<?php echo $totalPages; ?>&<?php echo $pageParams; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">末页</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>
    
    <!-- 添加课时记录弹窗（支持多学生勾选） -->
    <div id="add-class-hour-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">添加课时记录</h3>
                <button id="close-add-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4" id="add-form">
                <input type="hidden" name="add_class_hour" value="1">
                
                <div class="mb-4">
                    <label class="block text-sm font-medium text-gray-700 mb-1">学生（可多选） <span class="text-danger">*</span></label>
                    <div class="checkbox-group">
                        <?php foreach ($students as $student): ?>
                        <label class="checkbox-item">
                            <input type="checkbox" name="studentIds[]" value="<?php echo $student['id']; ?>">
                            <?php echo htmlspecialchars($student['studentName']) . ' (ID: ' . $student['studentId'] . ')'; ?>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="text-xs text-gray-500 mt-1">提示：按住Ctrl键可多选，最多选择20名学生</p>
                </div>
                
                <div class="mb-4">
                    <label for="subjectId" class="block text-sm font-medium text-gray-700 mb-1">学习科目 <span class="text-danger">*</span></label>
                    <select id="subjectId" name="subjectId" required
                            class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <option value="">请选择科目</option>
                        <?php foreach ($subjects as $subject): ?>
                        <option value="<?php echo $subject['id']; ?>">
                            <?php echo htmlspecialchars($subject['subjectName']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="startTime" class="block text-sm font-medium text-gray-700 mb-1">开始时间 <span class="text-danger">*</span></label>
                        <input type="datetime-local" id="startTime" name="startTime" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="endTime" class="block text-sm font-medium text-gray-700 mb-1">结束时间 <span class="text-danger">*</span></label>
                        <input type="datetime-local" id="endTime" name="endTime" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="add-classroomId" class="block text-sm font-medium text-gray-700 mb-1">教室 <span class="text-danger">*</span></label>
                        <select id="add-classroomId" name="classroomId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <?php foreach ($classrooms as $index => $classroom): ?>
                                <option value="<?php echo $classroom['id']; ?>" <?php echo $index === 0 ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($classroom['classroomName']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="add-seatId" class="block text-sm font-medium text-gray-700 mb-1">座位 <span class="text-danger">*</span></label>
                        <select id="add-seatId" name="seatId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">加载中...</option>
                        </select>
                    </div>
                </div>
                
                <div class="mb-6">
                    <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                              placeholder="请输入备注信息（可选）"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-add" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">添加记录</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- 编辑课时记录弹窗 -->
    <div id="edit-class-hour-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">编辑课时记录</h3>
                <button id="close-edit-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="edit_class_hour" value="1">
                <input type="hidden" id="edit-id" name="id" value="">
                
                <div class="mb-4">
                    <label for="edit-studentId" class="block text-sm font-medium text-gray-700 mb-1">学生 <span class="text-danger">*</span></label>
                    <select id="edit-studentId" name="studentId" required
                            class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <option value="">请选择学生</option>
                        <?php foreach ($students as $student): ?>
                        <option value="<?php echo $student['id']; ?>">
                            <?php echo htmlspecialchars($student['studentName']) . ' (ID: ' . $student['studentId'] . ')'; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="mb-4">
                    <label for="edit-subjectId" class="block text-sm font-medium text-gray-700 mb-1">学习科目 <span class="text-danger">*</span></label>
                    <select id="edit-subjectId" name="subjectId" required
                            class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <option value="">请选择科目</option>
                        <?php foreach ($subjects as $subject): ?>
                        <option value="<?php echo $subject['id']; ?>">
                            <?php echo htmlspecialchars($subject['subjectName']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-startTime" class="block text-sm font-medium text-gray-700 mb-1">开始时间 <span class="text-danger">*</span></label>
                        <input type="datetime-local" id="edit-startTime" name="startTime" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="edit-endTime" class="block text-sm font-medium text-gray-700 mb-1">结束时间 <span class="text-danger">*</span></label>
                        <input type="datetime-local" id="edit-endTime" name="endTime" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-classroomId" class="block text-sm font-medium text-gray-700 mb-1">教室 <span class="text-danger">*</span></label>
                        <select id="edit-classroomId" name="classroomId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <?php foreach ($classrooms as $classroom): ?>
                            <option value="<?php echo $classroom['id']; ?>">
                                <?php echo htmlspecialchars($classroom['classroomName']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="edit-seatId" class="block text-sm font-medium text-gray-700 mb-1">座位 <span class="text-danger">*</span></label>
                        <select id="edit-seatId" name="seatId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">请先选择教室</option>
                        </select>
                    </div>
                </div>
                
                <div class="mb-6">
                    <label for="edit-remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="edit-remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                              placeholder="请输入备注信息（可选）"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-edit" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">保存修改</button>
                </div>
            </form>
        </div>
    </div>
    <br><br>
    <!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0 mt-6">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
            © <?php echo date('Y'); ?> 学生课时管理系统 - 版权所有
        </div>
    </footer>

    <script>
        // DOM元素
        const userMenuButton = document.getElementById('user-menu-button');
        const userMenu = document.getElementById('user-menu');
        
        // 模态框元素
        const addClassHourBtn = document.getElementById('add-class-hour-btn');
        const addClassHourModal = document.getElementById('add-class-hour-modal');
        const closeAddModal = document.getElementById('close-add-modal');
        const cancelAdd = document.getElementById('cancel-add');
        
        const editClassHourModal = document.getElementById('edit-class-hour-modal');
        const closeEditModal = document.getElementById('close-edit-modal');
        const cancelEdit = document.getElementById('cancel-edit');
        const editButtons = document.querySelectorAll('.edit-class-hour');
        
        // 座位相关元素
        const addClassroomSelect = document.getElementById('add-classroomId');
        const addSeatSelect = document.getElementById('add-seatId');
        const editClassroomSelect = document.getElementById('edit-classroomId');
        const editSeatSelect = document.getElementById('edit-seatId');
        
        // 设置默认时间为当前时间（添加弹窗）
        document.addEventListener('DOMContentLoaded', function() {
            const now = new Date();
            // 格式化时间为YYYY-MM-DDThh:mm（默认当天）
            const formattedNow = now.toISOString().slice(0, 16);
            
            // 设置添加表单的默认时间
            document.getElementById('startTime').value = formattedNow;
            document.getElementById('endTime').value = formattedNow;
            
            // 绑定教室下拉框change事件
            bindClassroomChangeEvent();
            
            // 【核心修改】添加弹窗默认加载第一个教室的座位并选中第一个
            if (addClassroomSelect.options.length > 0) {
                // 触发第一个教室的change事件，加载座位
                addClassroomSelect.dispatchEvent(new Event('change'));
            }
        });
        
        // 绑定教室下拉框change事件（添加/编辑弹窗通用）
        function bindClassroomChangeEvent() {
            // 添加弹窗-教室选择变化
            addClassroomSelect.addEventListener('change', function() {
                const classroomId = this.value;
                // 加载座位时指定默认选中第一个
                loadSeats(classroomId, addSeatSelect, true);
            });
            
            // 编辑弹窗-教室选择变化
            editClassroomSelect.addEventListener('change', function() {
                const classroomId = this.value;
                const currentSeatId = editSeatSelect.dataset.currentSeatId || '';
                loadSeats(classroomId, editSeatSelect, false, currentSeatId);
            });
        }
        
        // AJAX加载座位列表（新增参数：isAddModal-是否为添加弹窗，用于默认选中第一个）
        function loadSeats(classroomId, seatSelect, isAddModal = false, selectedSeatId = '') {
            // 清空座位下拉框
            seatSelect.innerHTML = '';
            
            // 未选择教室：显示提示（但添加弹窗中教室默认有值，这里只是兼容处理）
            if (!classroomId) {
                seatSelect.innerHTML = '<option value="">请先选择教室</option>';
                return;
            }
            
            // 加载中提示
            seatSelect.innerHTML = '<option value="">加载中...</option>';
            
            // AJAX请求获取座位
            fetch(`?action=get_seats&classroomId=${encodeURIComponent(classroomId)}`)
                .then(response => {
                    if (!response.ok) {
                        throw new Error(`HTTP错误: ${response.status}`);
                    }
                    return response.json();
                })
                .then(data => {
                    if (data.status === 1) {
                        // 有可用座位：填充选项
                        if (data.data.length > 0) {
                            seatSelect.innerHTML = '';
                            data.data.forEach((seat, index) => {
                                const option = document.createElement('option');
                                option.value = seat.id;
                                option.textContent = `座位${seat.seatNo}`;
                                
                                // 添加弹窗默认选中第一个座位
                                if (isAddModal && index === 0) {
                                    option.selected = true;
                                }
                                // 编辑弹窗选中原有座位
                                if (!isAddModal && selectedSeatId && seat.id == selectedSeatId) {
                                    option.selected = true;
                                }
                                
                                seatSelect.appendChild(option);
                            });
                        } else {
                            // 无可用座位（实际应确保教室都有座位）
                            seatSelect.innerHTML = '<option value="">当前教室无可用座位，请更换教室</option>';
                        }
                    } else {
                        // 服务器返回错误信息
                        seatSelect.innerHTML = `<option value="">加载失败: ${data.msg || '未知错误'}</option>`;
                    }
                })
                .catch(error => {
                    console.error('加载座位失败：', error);
                    seatSelect.innerHTML = '<option value="">加载座位失败，请刷新页面重试</option>';
                });
        }
        
        // 用户菜单切换
        userMenuButton.addEventListener('click', () => {
            userMenu.classList.toggle('hidden');
        });
        
        // 点击外部关闭用户菜单
        document.addEventListener('click', e => {
            if (!userMenuButton.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
        });
        
        // 显示弹窗（通用函数）
        function showModal(modal) {
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            document.body.classList.add('overflow-hidden');
            
            // 显示添加弹窗时确保座位已加载
            if (modal === addClassHourModal && addClassroomSelect.value) {
                addClassroomSelect.dispatchEvent(new Event('change'));
            }
        }
        
        // 隐藏弹窗（通用函数）
        function hideModal(modal) {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            document.body.classList.remove('overflow-hidden');
        }
        
        // 添加课时记录模态框
        addClassHourBtn.addEventListener('click', () => showModal(addClassHourModal));
        closeAddModal.addEventListener('click', () => hideModal(addClassHourModal));
        cancelAdd.addEventListener('click', () => hideModal(addClassHourModal));
        
        // 编辑课时记录模态框-回显数据
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                // 获取课时记录数据
                const hourData = {
                    id: button.dataset.id,
                    studentid: button.dataset.studentid,
                    subjectid: button.dataset.subjectid,
                    starttime: button.dataset.starttime,
                    endtime: button.dataset.endtime,
                    classroomid: button.dataset.classroomid || '',
                    seatid: button.dataset.seatid || '',
                    remark: button.dataset.remark || ''
                };
                
                // 格式化时间显示（移除秒数）
                const formatDateTime = (datetime) => {
                    return datetime ? datetime.slice(0, 16) : '';
                };
                
                // 填充表单数据
                document.getElementById('edit-id').value = hourData.id;
                document.getElementById('edit-studentId').value = hourData.studentid;
                document.getElementById('edit-subjectId').value = hourData.subjectid;
                document.getElementById('edit-startTime').value = formatDateTime(hourData.starttime);
                document.getElementById('edit-endTime').value = formatDateTime(hourData.endtime);
                document.getElementById('edit-remark').value = hourData.remark;
                
                // 填充教室+加载对应座位
                editClassroomSelect.value = hourData.classroomid;
                editSeatSelect.dataset.currentSeatId = hourData.seatid;
                // 触发教室change事件，加载对应座位
                if (hourData.classroomid) {
                    editClassroomSelect.dispatchEvent(new Event('change'));
                } else {
                    // 未选教室：重置座位（实际编辑时不应出现）
                    editSeatSelect.innerHTML = '<option value="">请先选择教室</option>';
                }
                
                showModal(editClassHourModal);
            });
        });
        
        // 编辑弹窗关闭事件
        closeEditModal.addEventListener('click', () => hideModal(editClassHourModal));
        cancelEdit.addEventListener('click', () => hideModal(editClassHourModal));
        
        // ESC键关闭弹窗功能
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') { // ESC键
                if (!addClassHourModal.classList.contains('hidden')) {
                    hideModal(addClassHourModal);
                } else if (!editClassHourModal.classList.contains('hidden')) {
                    hideModal(editClassHourModal);
                }
            }
        });

        // 限制多选数量（最多20个）
        document.getElementById('add-form')?.addEventListener('submit', function(e) {
            const checkboxes = document.querySelectorAll('input[name="studentIds[]"]:checked');
            const classroomId = document.getElementById('add-classroomId').value;
            const seatId = document.getElementById('add-seatId').value;
            
            if (checkboxes.length === 0) {
                alert('请至少选择一名学生');
                e.preventDefault();
                return false;
            }
            if (checkboxes.length > 20) {
                alert('最多只能选择20名学生');
                e.preventDefault();
                return false;
            }
            if (!classroomId) {
                alert('请选择教室');
                e.preventDefault();
                return false;
            }
            if (!seatId) {
                alert('请选择座位');
                e.preventDefault();
                return false;
            }
            return true;
        });
    </script>
</body>
</html>