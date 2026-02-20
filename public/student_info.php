<?php
session_start();

// 获取客户端IP地址（精简版）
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

// 权限验证 - 10级及以上管理员可访问（10/11/12...级通用）
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../login.php");
    exit();
}

$adminInfo = $_SESSION['admin_info'];
$currentAdminType = $adminInfo['adminType']; // 当前管理员级别（10/11/12...）
$currentAdminId = $adminInfo['id']; // 当前操作人ID
$clientIP = getClientIP(); // 操作IP
$userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '未知设备';

// 验证是否为10级及以上管理员（拒绝10级以下访问）
if ($currentAdminType < 10) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}

// 获取当前管理员所在校区ID（10级及以上管理员均关联校区）
$currentCampusId = $adminInfo['campusId'];

// 引入数据库连接文件
include '../db_connection.php';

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

// 获取所有年级信息
$grades = [];
$gradeResult = $conn->query("SELECT DISTINCT grade FROM student_info ORDER BY grade");
if ($gradeResult) {
    while ($row = $gradeResult->fetch_assoc()) {
        if (!empty($row['grade'])) {
            $grades[] = $row['grade'];
        }
    }
    $gradeResult->close();
}

// 获取当前校区信息
$currentCampusName = "未知校区";
$currentCampusSymbol = "未知编码";
$campusStmt = $conn->prepare("SELECT campusName,symbol FROM campus_info WHERE id = ?");
$campusStmt->bind_param("i", $currentCampusId);
$campusStmt->execute();
$campusResult = $campusStmt->get_result();
if ($campusResult->num_rows > 0) {
    $campusRow = $campusResult->fetch_assoc();
    $currentCampusName = $campusRow['campusName'];
	$currentCampusSymbol = $campusRow['symbol'];
}
$campusStmt->close();

// 处理添加学生
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_student'])) {
    $studentId = $currentCampusSymbol.($_POST['studentId']);
    $studentName = trim($_POST['studentName']);
    $pinyin = trim($_POST['pinyin']);
    $gender = $_POST['gender'];
    $schoolName = trim($_POST['schoolName']);
    $grade = trim($_POST['grade']);
    $parentsPhone = trim($_POST['parentsPhone']);
    $enrollmentDate = !empty($_POST['enrollmentDate']) ? $_POST['enrollmentDate'] : NULL;
    $studying = isset($_POST['studying']) ? 1 : 0;
    $remark = trim($_POST['remark']);
    
    // 验证必填字段
    if (empty($studentId) || empty($studentName) || empty($grade)) {
        $error = "请填写所有必填字段";
        recordOperationLog($conn, $currentAdminId, '添加学生', "添加学生失败：{$error}（学生编号：{$studentId}）", 0, $clientIP, $userAgent);
    } else {
        // 检查学生编号是否已存在
        $checkStmt = $conn->prepare("SELECT id FROM student_info WHERE studentId = ?");
        $checkStmt->bind_param("s", $studentId);
        $checkStmt->execute();
        $checkResult = $checkStmt->get_result();
        
        if ($checkResult->num_rows > 0) {
            $error = "学生编号已存在，请使用其他编号";
            recordOperationLog($conn, $currentAdminId, '添加学生', "添加学生失败：{$error}（学生编号：{$studentId}）", 0, $clientIP, $userAgent);
        } else {
            // 插入新学生
            $sql = "INSERT INTO student_info (studentId, studentName, pinyin, gender, campusId, 
                    schoolName, grade, parentsPhone, enrollmentDate, studying, remark) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("ssssissssis", $studentId, $studentName, $pinyin, $gender, $currentCampusId,
                            $schoolName, $grade, $parentsPhone, $enrollmentDate, $studying, $remark);
            
            if ($stmt->execute()) {
                $newStudentId = $stmt->insert_id;
                $success = "学生信息添加成功";
                recordOperationLog($conn, $currentAdminId, '添加学生', "添加学生成功（ID：{$newStudentId}，编号：{$studentId}，姓名：{$studentName}）", 1, $clientIP, $userAgent);
            } else {
                $error = "添加学生失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '添加学生', "添加学生失败：{$error}（学生编号：{$studentId}）", 0, $clientIP, $userAgent);
            }
            $stmt->close();
        }
        $checkStmt->close();
    }
}

// 处理修改学生
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_student'])) {
    $id = (int)$_POST['id'];
    $studentId = trim($_POST['studentId']);
    $studentName = trim($_POST['studentName']);
    $pinyin = trim($_POST['pinyin']);
    $gender = $_POST['gender'];
    $schoolName = trim($_POST['schoolName']);
    $grade = trim($_POST['grade']);
    $parentsPhone = trim($_POST['parentsPhone']);
    $enrollmentDate = !empty($_POST['enrollmentDate']) ? $_POST['enrollmentDate'] : NULL;
    $studying = isset($_POST['studying']) ? 1 : 0;
    $remark = trim($_POST['remark']);
	
    // 获取被编辑学生的信息
    $getStmt = $conn->prepare("SELECT studentId, campusId FROM student_info WHERE id = ?");
    $getStmt->bind_param("i", $id);
    $getStmt->execute();
    $getResult = $getStmt->get_result();
    
    if ($getResult->num_rows === 0) {
        $error = "学生不存在";
        recordOperationLog($conn, $currentAdminId, '编辑学生', "编辑学生失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        $row = $getResult->fetch_assoc();
        $originalStudentId = $row['studentId'];
        $studentCampusId = $row['campusId'];
        
        // 权限检查：只能编辑本校区的学生（所有级别管理员通用）
        if ($studentCampusId != $currentCampusId) {
            $error = "您只能编辑本校区的学生信息";
            recordOperationLog($conn, $currentAdminId, '编辑学生', "编辑学生失败：无权限（ID：{$id}，校区不匹配）", 0, $clientIP, $userAgent);
        } else {
            // 验证必填字段
            if (empty($studentId) || empty($studentName) || empty($grade)) {
                $error = "请填写所有必填字段";
                recordOperationLog($conn, $currentAdminId, '编辑学生', "编辑学生失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            } else {
                // 检查学生编号是否已存在（如果有修改）
                if ($studentId != $originalStudentId) {
                    $checkStmt = $conn->prepare("SELECT id FROM student_info WHERE studentId = ? AND id != ?");
                    $checkStmt->bind_param("si", $studentId, $id);
                    $checkStmt->execute();
                    $checkResult = $checkStmt->get_result();
                    
                    if ($checkResult->num_rows > 0) {
                        $error = "学生编号已存在，请使用其他编号";
                        recordOperationLog($conn, $currentAdminId, '编辑学生', "编辑学生失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
                        $checkStmt->close();
                        $getStmt->close();
                    } else {
                        $checkStmt->close();
                        // 执行更新
                        performStudentUpdate($conn, $id, $studentId, $studentName, $pinyin, $gender, $schoolName, 
                                            $grade, $parentsPhone, $enrollmentDate, $studying, $remark, 
                                            $currentAdminId, $clientIP, $userAgent);
                    }
                } else {
                    // 学生编号未修改，直接更新
                    performStudentUpdate($conn, $id, $studentId, $studentName, $pinyin, $gender, $schoolName, 
                                        $grade, $parentsPhone, $enrollmentDate, $studying, $remark, 
                                        $currentAdminId, $clientIP, $userAgent);
                }
            }
        }
    }
    $getStmt->close();
}

// 执行学生信息更新的函数
function performStudentUpdate($conn, $id, $studentId, $studentName, $pinyin, $gender, $schoolName, 
                             $grade, $parentsPhone, $enrollmentDate, $studying, $remark, 
                             $currentAdminId, $clientIP, $userAgent) {
    global $success, $error;
    
    $sql = "UPDATE student_info SET 
            studentId = ?, 
            studentName = ?, 
            pinyin = ?, 
            gender = ?, 
            schoolName = ?, 
            grade = ?, 
            parentsPhone = ?, 
            enrollmentDate = ?, 
            studying = ?, 
            remark = ? 
            WHERE id = ?";
    
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        $error = "SQL准备失败: " . $conn->error;
        recordOperationLog($conn, $currentAdminId, '编辑学生', "SQL准备失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
        return;
    }
    
    // 绑定参数
    $bindResult = $stmt->bind_param(
        "ssssssssisi", 
        $studentId, 
        $studentName, 
        $pinyin, 
        $gender,
        $schoolName, 
        $grade, 
        $parentsPhone, 
        $enrollmentDate, 
        $studying, 
        $remark, 
        $id
    );
    
    if (!$bindResult) {
        $error = "参数绑定失败: " . $stmt->error;
        recordOperationLog($conn, $currentAdminId, '编辑学生', "参数绑定失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
        $stmt->close();
        return;
    }
    
    if ($stmt->execute()) {
        $affectedRows = $stmt->affected_rows;
        if ($affectedRows > 0) {
            $success = "学生信息更新成功";
            $schoolLog = empty($schoolName) ? "（学校：未填写）" : "（学校：{$schoolName}）";
            recordOperationLog($conn, $currentAdminId, '编辑学生', "编辑学生成功（ID：{$id}，编号：{$studentId}，姓名：{$studentName}{$schoolLog}）", 1, $clientIP, $userAgent);
        } else if ($affectedRows == 0) {
            $success = "未检测到信息变化，无需更新";
        } else {
            $error = "更新执行失败: 受影响行数异常";
            recordOperationLog($conn, $currentAdminId, '编辑学生', "更新异常：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
        }
    } else {
        $error = "更新学生信息失败: " . $stmt->error;
        recordOperationLog($conn, $currentAdminId, '编辑学生', "编辑学生失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
    }
    $stmt->close();
}

// 处理删除学生（逻辑删除，修改在学状态）
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $getStmt = $conn->prepare("SELECT studentId, studentName, campusId FROM student_info WHERE id = ?");
    $getStmt->bind_param("i", $id);
    $getStmt->execute();
    $getResult = $getStmt->get_result();
    
    if ($getResult->num_rows === 0) {
        $error = "学生不存在";
    } else {
        $row = $getResult->fetch_assoc();
        $studentId = $row['studentId'];
        $studentName = $row['studentName'];
        $studentCampusId = $row['campusId'];
        
        // 权限检查：只能删除本校区的学生
        if ($studentCampusId != $currentCampusId) {
            $error = "您只能删除本校区的学生";
        } else {
            $stmt = $conn->prepare("UPDATE student_info SET studying = 0 WHERE id = ?");
            $stmt->bind_param("i", $id);
            
            if ($stmt->execute()) {
                $success = "学生已标记为离校状态";
                recordOperationLog($conn, $currentAdminId, '删除学生', "标记学生为离校（ID：{$id}，编号：{$studentId}，姓名：{$studentName}）", 1, $clientIP, $userAgent);
            } else {
                $error = "操作失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '删除学生', "标记学生为离校失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            }
            $stmt->close();
        }
    }
    $getStmt->close();
    
    // 跳转回列表页
    header("Location: " . $_SERVER['PHP_SELF'] . (isset($_GET['search']) ? "?search=" . urlencode($_GET['search']) : ""));
    exit();
}

// 处理恢复学生（恢复在学状态）
if (isset($_GET['restore']) && is_numeric($_GET['restore'])) {
    $id = (int)$_GET['restore'];
    $getStmt = $conn->prepare("SELECT studentId, studentName, campusId FROM student_info WHERE id = ?");
    $getStmt->bind_param("i", $id);
    $getStmt->execute();
    $getResult = $getStmt->get_result();
    
    if ($getResult->num_rows === 0) {
        $error = "学生不存在";
    } else {
        $row = $getResult->fetch_assoc();
        $studentId = $row['studentId'];
        $studentName = $row['studentName'];
        $studentCampusId = $row['campusId'];
        
        // 权限检查：只能恢复本校区的学生
        if ($studentCampusId != $currentCampusId) {
            $error = "您只能恢复本校区的学生";
        } else {
            $stmt = $conn->prepare("UPDATE student_info SET studying = 1 WHERE id = ?");
            $stmt->bind_param("i", $id);
            
            if ($stmt->execute()) {
                $success = "学生已恢复为在学状态";
                recordOperationLog($conn, $currentAdminId, '恢复学生', "恢复学生为在学（ID：{$id}，编号：{$studentId}，姓名：{$studentName}）", 1, $clientIP, $userAgent);
            } else {
                $error = "操作失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '恢复学生', "恢复学生为在学失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            }
            $stmt->close();
        }
    }
    $getStmt->close();
    
    // 跳转回列表页
    header("Location: " . $_SERVER['PHP_SELF'] . (isset($_GET['search']) ? "?search=" . urlencode($_GET['search']) : ""));
    exit();
}

// 分页处理
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// 搜索和筛选功能
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$gradeFilter = isset($_GET['grade']) ? trim($_GET['grade']) : '';
$statusFilter = isset($_GET['status']) ? $_GET['status'] : '';

$conditions = [];
$conditions[] = "campusId = {$currentCampusId}"; // 只显示当前校区的学生

if (!empty($search)) {
    $search = $conn->real_escape_string($search);
    $conditions[] = "(studentId LIKE '%{$search}%' OR studentName LIKE '%{$search}%' OR pinyin LIKE '%{$search}%' OR parentsPhone LIKE '%{$search}%' OR schoolName LIKE '%{$search}%')";
}

if (!empty($gradeFilter)) {
    $gradeFilter = $conn->real_escape_string($gradeFilter);
    $conditions[] = "grade = '{$gradeFilter}'";
}

if ($statusFilter !== '') {
    $conditions[] = "studying = " . ($statusFilter == 1 ? 1 : 0);
}

$whereClause = "WHERE " . implode(" AND ", $conditions);

// 获取学生总数
$countResult = $conn->query("SELECT COUNT(*) AS total FROM student_info {$whereClause}");
$total = 0;
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}

// 计算总页数
$totalPages = ceil($total / $limit);

// 获取当前页的学生列表
$students = [];
$studentResult = $conn->query("SELECT * FROM student_info 
                             {$whereClause} 
                             ORDER BY studentId DESC, studentName ASC 
                             LIMIT {$limit} OFFSET {$offset}");
if ($studentResult) {
    while ($row = $studentResult->fetch_assoc()) {
        // 格式化显示字段
        $row['gender_show'] = $row['gender'] ? ($row['gender'] == '男' ? '男' : '女') : '未知';
        $row['gender_class'] = $row['gender'] ? ($row['gender'] == '男' ? 'bg-blue-100 text-blue-800' : 'bg-pink-100 text-pink-800') : 'bg-gray-100 text-gray-800';
        $row['studying_show'] = $row['studying'] ? '在学' : '离校';
        $row['studying_class'] = $row['studying'] ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-800';
        $row['enrollment_date_show'] = $row['enrollmentDate'] ? $row['enrollmentDate'] : '未知';
        $row['schoolName_show'] = empty($row['schoolName']) ? '未填写' : $row['schoolName'];
        
        $students[] = $row;
    }
    $studentResult->close();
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
    <title>学生基本信息管理</title>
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
            .status-tag {
                @apply px-2 py-1 text-xs font-semibold rounded-full;
            }
            /* 弹窗样式 */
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
                max-height: 90vh !important;
                overflow-y: auto !important;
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
                    <i class="fa fa-graduation-cap text-primary text-2xl ml-4 mr-2"></i>
                    <span class="text-xl font-bold text-gray-800">学生基本信息管理</span>
                    <span class="ml-3 text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        校区: <?php echo htmlspecialchars($currentCampusName); ?> | 权限: <?php echo $currentAdminType; ?>级管理员
                    </span>
                </div>
                
                <!-- 右侧用户信息 -->
                <div class="relative">
                    <button id="user-menu-button" class="flex items-center">
                        <img class="h-8 w-8 rounded-full" src="https://picsum.photos/id/1005/40/40" alt="管理员头像">
                        <span class="ml-2 hidden md:block text-sm font-medium text-gray-700">
                            <?php echo htmlspecialchars($adminInfo['adminName']); ?>（<?php echo $currentAdminType; ?>级管理员）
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
            <h1 class="text-xl font-bold text-gray-800">学生基本信息管理</h1>
            <p class="text-gray-500">管理本校区所有学生的基本信息</p>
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
        
        <!-- 功能区：搜索框 + 筛选器 + 添加按钮 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 mb-6">
            <form method="get" class="flex flex-col md:flex-row gap-4 items-center justify-between">
                <!-- 左侧：搜索框和筛选器 -->
                <div class="flex flex-col sm:flex-row gap-4 w-full md:w-auto">
                    <!-- 搜索框 -->
                    <div class="flex items-center flex-1 md:flex-initial max-w-md">
                        <input type="text" name="search" placeholder="搜索学生编号、姓名、学校或电话..." 
                               value="<?php echo htmlspecialchars($search); ?>"
                               class="flex-1 px-3 py-2 border border-gray-300 rounded-l focus:outline-none focus:ring-1 focus:ring-primary">
                        <button type="submit" class="bg-primary text-white px-3 py-2 rounded-r hover:bg-primary/90">
                            <i class="fa fa-search"></i>
                        </button>
                    </div>
                    
                    <!-- 年级筛选 -->
                    <div class="w-full sm:w-auto">
                        <select name="grade" class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                                onchange="this.form.submit()">
                            <option value="">所有年级</option>
                            <?php foreach ($grades as $grade): ?>
                            <option value="<?php echo htmlspecialchars($grade); ?>" 
                                <?php echo $gradeFilter == $grade ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($grade); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <!-- 状态筛选 -->
                    <div class="w-full sm:w-auto">
                        <select name="status" class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                                onchange="this.form.submit()">
                            <option value="">所有状态</option>
                            <option value="1" <?php echo $statusFilter == '1' ? 'selected' : ''; ?>>在学</option>
                            <option value="0" <?php echo $statusFilter == '0' ? 'selected' : ''; ?>>离校</option>
                        </select>
                    </div>
                    
                    <!-- 重置筛选按钮 -->
                    <?php if (!empty($search) || !empty($gradeFilter) || $statusFilter !== ''): ?>
                    <a href="student_info.php" class="text-gray-500 hover:text-gray-700 self-center">
                        <i class="fa fa-refresh"></i> 重置
                    </a>
                    <?php endif; ?>
                </div>
                
                <!-- 右侧：添加按钮 -->
                <button id="add-student-btn" type="button" class="btn btn-primary self-end md:self-auto">
                    <i class="fa fa-plus mr-1"></i> 添加学生
                </button>
            </form>
        </div>
        
        <!-- 学生列表 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">ID</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">学生编号</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">姓名</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">拼音</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">性别</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">就读学校</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">年级</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">家长电话</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">入学日期</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">状态</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($students)): ?>
                        <tr>
                            <td colspan="11" class="px-4 py-8 text-center text-gray-500">
                                <?php echo (empty($search) && empty($gradeFilter) && $statusFilter === '') ? '暂无学生数据' : '没有找到匹配的学生'; ?>
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($students as $student): ?>
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $student['id']; ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-gray-900"><?php echo htmlspecialchars($student['studentId']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($student['studentName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($student['pinyin']); ?></td>
                            <td class="px-4 py-3 text-sm">
                                <span class="status-tag <?php echo $student['gender_class']; ?>">
                                    <?php echo $student['gender_show']; ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($student['schoolName_show']); ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-gray-800"><?php echo htmlspecialchars($student['grade']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($student['parentsPhone']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo $student['enrollment_date_show']; ?></td>
                            <td class="px-4 py-3 text-sm">
                                <span class="status-tag <?php echo $student['studying_class']; ?>">
                                    <?php echo $student['studying_show']; ?>
                                </span>
                            </td>

                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <!-- 编辑按钮 -->
                                <button class="edit-student text-primary hover:text-primary/80 mr-3" 
                                        data-id="<?php echo htmlspecialchars($student['id']); ?>"
                                        data-studentid="<?php echo htmlspecialchars($student['studentId']); ?>"
                                        data-studentname="<?php echo htmlspecialchars($student['studentName']); ?>"
                                        data-pinyin="<?php echo htmlspecialchars($student['pinyin']); ?>"
                                        data-gender="<?php echo htmlspecialchars($student['gender']); ?>"
                                        data-schoolname="<?php echo htmlspecialchars($student['schoolName']); ?>"
                                        data-grade="<?php echo htmlspecialchars($student['grade']); ?>"
                                        data-parentsphone="<?php echo htmlspecialchars($student['parentsPhone']); ?>"
                                        data-enrollmentdate="<?php echo htmlspecialchars($student['enrollmentDate'] ? $student['enrollmentDate'] : ''); ?>"
                                        data-studying="<?php echo htmlspecialchars($student['studying']); ?>"
                                        data-remark="<?php echo htmlspecialchars($student['remark'] ? $student['remark'] : ''); ?>">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </button>
                                
                                <?php if ($student['studying']): ?>
                                    <!-- 标记为离校按钮 -->
                                    <a href="?delete=<?php echo $student['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo !empty($gradeFilter) ? '&grade=' . urlencode($gradeFilter) : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                                       class="text-danger hover:text-danger/80"
                                       onclick="return confirm('确定要将该学生标记为离校状态吗？')">
                                        <i class="fa fa-graduation-cap mr-1"></i>离校
                                    </a>
                                <?php else: ?>
                                    <!-- 恢复为在学按钮 -->
                                    <a href="?restore=<?php echo $student['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo !empty($gradeFilter) ? '&grade=' . urlencode($gradeFilter) : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                                       class="text-success hover:text-success/80"
                                       onclick="return confirm('确定要将该学生恢复为在学状态吗？')">
                                        <i class="fa fa-undo mr-1"></i>在学
                                    </a>
                                <?php endif; ?>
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
                    <?php if ($page > 1): ?>
                    <a href="?page=1<?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo !empty($gradeFilter) ? '&grade=' . urlencode($gradeFilter) : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">首页</a>
                    <a href="?page=<?php echo $page - 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo !empty($gradeFilter) ? '&grade=' . urlencode($gradeFilter) : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">上一页</a>
                    <?php endif; ?>
                    
                    <span class="px-3 py-1 border border-primary bg-primary text-white rounded text-sm"><?php echo $page; ?></span>
                    
                    <?php if ($page < $totalPages): ?>
                    <a href="?page=<?php echo $page + 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo !empty($gradeFilter) ? '&grade=' . urlencode($gradeFilter) : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">下一页</a>
                    <a href="?page=<?php echo $totalPages; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo !empty($gradeFilter) ? '&grade=' . urlencode($gradeFilter) : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">末页</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>
    
    <!-- 添加学生弹窗 -->
    <div id="add-student-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg max-w-lg w-full mx-4 shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">添加学生</h3>
                <button id="close-add-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="add_student" value="1">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="studentId" class="block text-sm font-medium text-gray-700 mb-1">学生编号 <span class="text-danger">*</span>例：20250921001</label>
                        <input type="text" id="studentId" name="studentId" required
                               placeholder="8位入学日期+4位数"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="studentName" class="block text-sm font-medium text-gray-700 mb-1">学生姓名 <span class="text-danger">*</span></label>
                        <input type="text" id="studentName" name="studentName" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="pinyin" class="block text-sm font-medium text-gray-700 mb-1">姓名拼音</label>
                        <input type="text" id="pinyin" name="pinyin" placeholder="用于排序"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="gender" class="block text-sm font-medium text-gray-700 mb-1">性别</label>
                        <select id="gender" name="gender"
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">未知</option>
                            <option value="男">男</option>
                            <option value="女">女</option>
                        </select>
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="schoolName" class="block text-sm font-medium text-gray-700 mb-1">就读学校</label>
                        <input type="text" id="schoolName" name="schoolName"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="grade" class="block text-sm font-medium text-gray-700 mb-1">年级 <span class="text-danger">*</span></label>
                        <input type="text" id="grade" name="grade" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="parentsPhone" class="block text-sm font-medium text-gray-700 mb-1">家长联系电话</label>
                        <input type="text" id="parentsPhone" name="parentsPhone"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="enrollmentDate" class="block text-sm font-medium text-gray-700 mb-1">入学日期</label>
                        <input type="date" id="enrollmentDate" name="enrollmentDate"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="mb-4">
                    <label class="flex items-center">
                        <input type="checkbox" name="studying" value="1" checked
                               class="mr-2">
                        <span class="text-sm text-gray-700">是否为在学状态</span>
                    </label>
                </div>
                
                <div class="mb-6">
                    <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-add" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">添加学生</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- 编辑学生弹窗 -->
    <div id="edit-student-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg max-w-lg w-full mx-4 shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">编辑学生</h3>
                <button id="close-edit-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="edit_student" value="1">
                <input type="hidden" id="edit-id" name="id" value="">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-studentId" class="block text-sm font-medium text-gray-700 mb-1">学生编号 <span class="text-danger">*</span></label>
                        <input type="text" id="edit-studentId" name="studentId" required readonly
                               class="w-full px-3 py-2 border border-gray-300 rounded bg-gray-50 focus:outline-none focus:ring-1 focus:ring-primary"
                               title="学生编号不可修改">
                    </div>
                    
                    <div>
                        <label for="edit-studentName" class="block text-sm font-medium text-gray-700 mb-1">学生姓名 <span class="text-danger">*</span></label>
                        <input type="text" id="edit-studentName" name="studentName" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-pinyin" class="block text-sm font-medium text-gray-700 mb-1">姓名拼音</label>
                        <input type="text" id="edit-pinyin" name="pinyin" placeholder="用于排序"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="edit-gender" class="block text-sm font-medium text-gray-700 mb-1">性别</label>
                        <select id="edit-gender" name="gender"
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">未知</option>
                            <option value="男">男</option>
                            <option value="女">女</option>
                        </select>
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-schoolName" class="block text-sm font-medium text-gray-700 mb-1">就读学校</label>
                        <input type="text" id="edit-schoolName" name="schoolName"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="edit-grade" class="block text-sm font-medium text-gray-700 mb-1">年级 <span class="text-danger">*</span></label>
                        <input type="text" id="edit-grade" name="grade" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-parentsPhone" class="block text-sm font-medium text-gray-700 mb-1">家长联系电话</label>
                        <input type="text" id="edit-parentsPhone" name="parentsPhone"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="edit-enrollmentDate" class="block text-sm font-medium text-gray-700 mb-1">入学日期</label>
                        <input type="date" id="edit-enrollmentDate" name="enrollmentDate"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="mb-4">
                    <label class="flex items-center">
                        <input type="checkbox" id="edit-studying" name="studying" value="1"
                               class="mr-2">
                        <span class="text-sm text-gray-700">是否为在学状态</span>
                    </label>
                </div>
                
                <div class="mb-6">
                    <label for="edit-remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="edit-remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-edit" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">保存修改</button>
                </div>
            </form>
        </div>
    </div>
	<!-- 页脚 -->
	<br><br>
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
           <?php include '../public/copyright.php'; ?>
        </div>
    </footer>
    <script>

        // DOM元素
        const userMenuButton = document.getElementById('user-menu-button');
        const userMenu = document.getElementById('user-menu');
        
        // 模态框元素
        const addStudentBtn = document.getElementById('add-student-btn');
        const addStudentModal = document.getElementById('add-student-modal');
        const closeAddModal = document.getElementById('close-add-modal');
        const cancelAdd = document.getElementById('cancel-add');
        
        const editStudentModal = document.getElementById('edit-student-modal');
        const closeEditModal = document.getElementById('close-edit-modal');
        const cancelEdit = document.getElementById('cancel-edit');
        const editButtons = document.querySelectorAll('.edit-student');
        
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
            document.body.classList.add('overflow-hidden'); // 禁止页面滚动
        }
        
        // 隐藏弹窗（通用函数）
        function hideModal(modal) {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            document.body.classList.remove('overflow-hidden'); // 恢复页面滚动
        }
        
        // 添加学生模态框
        addStudentBtn.addEventListener('click', () => showModal(addStudentModal));
        closeAddModal.addEventListener('click', () => hideModal(addStudentModal));
        cancelAdd.addEventListener('click', () => hideModal(addStudentModal));
        
        // 编辑学生模态框
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                // 获取学生数据
                const studentData = {
                    id: button.dataset.id,
                    studentid: button.dataset.studentid,
                    studentname: button.dataset.studentname,
                    pinyin: button.dataset.pinyin || '',
                    gender: button.dataset.gender || '',
                    schoolname: button.dataset.schoolname || '',
                    grade: button.dataset.grade,
                    parentsphone: button.dataset.parentsphone || '',
                    enrollmentdate: button.dataset.enrollmentdate || '',
                    studying: button.dataset.studying || '0',
                    remark: button.dataset.remark || ''
                };
                
                // 填充表单数据
                document.getElementById('edit-id').value = studentData.id;
                document.getElementById('edit-studentId').value = studentData.studentid;
                document.getElementById('edit-studentName').value = studentData.studentname;
                document.getElementById('edit-pinyin').value = studentData.pinyin;
                document.getElementById('edit-gender').value = studentData.gender;
                document.getElementById('edit-schoolName').value = studentData.schoolname;
                document.getElementById('edit-grade').value = studentData.grade;
                document.getElementById('edit-parentsPhone').value = studentData.parentsphone;
                document.getElementById('edit-enrollmentDate').value = studentData.enrollmentdate;
                document.getElementById('edit-studying').checked = studentData.studying == 1;
                document.getElementById('edit-remark').value = studentData.remark;
                
                showModal(editStudentModal);
            });
        });
        
        // 编辑弹窗关闭事件
        closeEditModal.addEventListener('click', () => hideModal(editStudentModal));
        cancelEdit.addEventListener('click', () => hideModal(editStudentModal));
        
        // ESC键关闭弹窗功能
        document.addEventListener('keydown', (e) => {
            if (e.keyCode === 27) { // ESC键
                if (!addStudentModal.classList.contains('hidden')) {
                    hideModal(addStudentModal);
                } else if (!editStudentModal.classList.contains('hidden')) {
                    hideModal(editStudentModal);
                }
            }
        });
    </script>
</body>
</html>
    