<?php
session_start();

// 权限验证-是否已经登录,如果没有登录去登录页面登录 
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

//获取管理员的信息（登录的时候会将管理员信息写入$_SESSION['admin_info']中）
$admin_info = $_SESSION['admin_info'];
$currentAdminType = $admin_info['adminType']; // 当前管理员级别
$currentAdminId = $admin_info['id']; // 当前管理员ID
$currentCampusId = $admin_info['campusId']; // 当前管理员所属校区ID

// 验证是否为10级及以上管理员（拒绝10级以下访问）
if ($currentAdminType < 10) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}

// 引入数据库连接文件（使用mysqli连接）
include '../db_connection.php';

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

// 获取所有学生信息（用于下拉选择和多选）
$students = [];
$studentStmt = $conn->prepare("SELECT studentId, studentName FROM student_info WHERE campusId = ? OR campusId = 1 ORDER BY studentName");
$studentStmt->bind_param("i", $currentCampusId);
$studentStmt->execute();
$studentResult = $studentStmt->get_result();
while ($row = $studentResult->fetch_assoc()) {
    $students[] = $row;
}
$studentStmt->close();

// 获取本校区管理员列表（供10级查询伴学师）
$campusAdmins = [];
if ($currentAdminType == 10) {
    $adminStmt = $conn->prepare("SELECT id, adminName FROM admin_info WHERE campusId = ? AND isHide = FALSE ORDER BY adminName");
    $adminStmt->bind_param("i", $currentCampusId);
    $adminStmt->execute();
    $adminResult = $adminStmt->get_result();
    while ($row = $adminResult->fetch_assoc()) {
        $campusAdmins[] = $row;
    }
    $adminStmt->close();
}

// 处理添加接送记录（支持多学生，逐条插入）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_record'])) {
    $studentIds = isset($_POST['studentIds']) ? array_filter(array_map('trim', $_POST['studentIds'])) : [];
    $pdtime = $_POST['pdtime'];
    $theAction = trim($_POST['theAction']);
    $remark = trim($_POST['remark']);
    
    // 验证必填字段
    if (empty($studentIds) || empty($pdtime) || empty($theAction)) {
        $error = "请填写所有必填字段（至少选择1名学生、时间、行为描述）";
        recordOperationLog($conn, $currentAdminId, '添加接送记录', "添加失败：{$error}", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
    } else {
        $successCount = 0;
        $failCount = 0;
        $failReasons = [];
        
        // 循环插入选中的学生（逐条插入）
        foreach ($studentIds as $studentId) {
            // 验证学生是否存在于本校区
            $checkStudentStmt = $conn->prepare("SELECT id FROM student_info WHERE studentId = ? AND (campusId = ? OR campusId = 1)");
            $checkStudentStmt->bind_param("si", $studentId, $currentCampusId);
            $checkStudentStmt->execute();
            $checkResult = $checkStudentStmt->get_result();
            
            if ($checkResult->num_rows === 0) {
                $failCount++;
                $failReasons[] = "学生ID:{$studentId}，原因:学生不存在或不属于本校区";
                $checkStudentStmt->close();
                continue;
            }
            $checkStudentStmt->close();
            
            // 插入记录
            $sql = "INSERT INTO student_pd (
                        adminId, studentId, pdtime, theAction, campusId, remark
                    ) VALUES (?, ?, ?, ?, ?, ?)";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param(
                "isssis", 
                $currentAdminId, $studentId, $pdtime, $theAction, $currentCampusId, $remark
            );
            
            if ($stmt->execute()) {
                $successCount++;
            } else {
                $failCount++;
                $failReasons[] = "学生ID:{$studentId}，原因:{$conn->error}";
            }
            $stmt->close();
        }
        
        // 记录操作日志
        $total = count($studentIds);
        if ($successCount > 0) {
            $success = "成功添加 {$successCount}/{$total} 条接送记录";
            recordOperationLog(
                $conn, $currentAdminId, '添加接送记录', 
                "批量添加成功（成功:{$successCount}，失败:{$failCount}）", 
                1, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知'
            );
        }
        if ($failCount > 0) {
            $error = "添加失败 {$failCount}/{$total} 条记录：" . implode('；', $failReasons);
            recordOperationLog(
                $conn, $currentAdminId, '添加接送记录', 
                "批量添加失败：{$error}", 
                0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知'
            );
        }
    }
}

// 处理编辑接送记录
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_record'])) {
    $id = (int)$_POST['id'];
    $studentId = trim($_POST['studentId']);
    $pdtime = $_POST['pdtime'];
    $theAction = trim($_POST['theAction']);
    $remark = trim($_POST['remark']);
    
    // 验证记录是否存在且属于当前校区
    $checkStmt = $conn->prepare("SELECT id FROM student_pd WHERE id = ? AND campusId = ?");
    $checkStmt->bind_param("ii", $id, $currentCampusId);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    
    // 10级以上管理员只能编辑自己的记录
    if ($currentAdminType > 10) {
        $checkStmt = $conn->prepare("SELECT id FROM student_pd WHERE id = ? AND campusId = ? AND adminId = ?");
        $checkStmt->bind_param("iii", $id, $currentCampusId, $currentAdminId);
        $checkStmt->execute();
        $checkResult = $checkStmt->get_result();
    }
    
    if ($checkResult->num_rows === 0) {
        $error = "接送记录不存在或您没有权限编辑";
        recordOperationLog($conn, $currentAdminId, '编辑接送记录', "编辑失败：{$error}（ID：{$id}）", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
        $checkStmt->close();
    } else {
        $checkStmt->close();
        
        // 验证学生是否属于本校区
        $checkStudentStmt = $conn->prepare("SELECT id FROM student_info WHERE studentId = ? AND (campusId = ? OR campusId = 1)");
        $checkStudentStmt->bind_param("si", $studentId, $currentCampusId);
        $checkStudentStmt->execute();
        $studentCheckResult = $checkStudentStmt->get_result();
        
        if ($studentCheckResult->num_rows === 0) {
            $error = "所选学生不存在或不属于本校区";
            recordOperationLog($conn, $currentAdminId, '编辑接送记录', "编辑失败：{$error}（ID：{$id}）", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
            $checkStudentStmt->close();
        } else {
            $checkStudentStmt->close();
            
            // 验证必填字段
            if (empty($studentId) || empty($pdtime) || empty($theAction)) {
                $error = "请填写所有必填字段（学生、时间、行为描述）";
                recordOperationLog($conn, $currentAdminId, '编辑接送记录', "编辑失败：{$error}（ID：{$id}）", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
            } else {
                // 更新记录
                $editSql = "UPDATE student_pd SET 
                        studentId = ?, 
                        pdtime = ?, 
                        theAction = ?, 
                        remark = ? 
                        WHERE id = ?";
                
                $editStmt = $conn->prepare($editSql);
                $editStmt->bind_param(
                    "ssssi", 
                    $studentId, $pdtime, $theAction, $remark, $id
                );
                
                if ($editStmt->execute()) {
                    $success = "接送记录更新成功";
                    recordOperationLog(
                        $conn, $currentAdminId, '编辑接送记录', 
                        "编辑成功（ID：{$id}，学生ID：{$studentId}）", 
                        1, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知'
                    );
                } else {
                    $error = "更新失败: " . $conn->error;
                    recordOperationLog($conn, $currentAdminId, '编辑接送记录', "编辑失败：{$error}（ID：{$id}）", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
                }
                $editStmt->close();
            }
        }
    }
}

// 处理删除接送记录
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    
    // 验证记录是否存在且属于当前校区
    $delCheckSql = "SELECT id, studentId FROM student_pd WHERE id = ? AND campusId = ?";
    $params = [$id, $currentCampusId];
    
    // 10级以上管理员只能删除自己的记录
    if ($currentAdminType > 10) {
        $delCheckSql .= " AND adminId = ?";
        $params[] = $currentAdminId;
    }
    
    $delCheckStmt = $conn->prepare($delCheckSql);
    if (count($params) == 2) {
        $delCheckStmt->bind_param("ii", ...$params);
    } else {
        $delCheckStmt->bind_param("iii", ...$params);
    }
    
    $delCheckStmt->execute();
    $delCheckResult = $delCheckStmt->get_result();
    
    if ($delCheckResult->num_rows === 0) {
        $error = "接送记录不存在或您没有权限删除";
        recordOperationLog($conn, $currentAdminId, '删除接送记录', "删除失败：{$error}（ID：{$id}）", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
    } else {
        $row = $delCheckResult->fetch_assoc();
        $studentId = $row['studentId'];
        
        $delSql = "DELETE FROM student_pd WHERE id = ?";
        $delStmt = $conn->prepare($delSql);
        $delStmt->bind_param("i", $id);
        
        if ($delStmt->execute()) {
            $success = "接送记录已删除";
            recordOperationLog(
                $conn, $currentAdminId, '删除接送记录', 
                "删除成功（ID：{$id}，学生ID：{$studentId}）", 
                1, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知'
            );
        } else {
            $error = "删除失败: " . $conn->error;
            recordOperationLog($conn, $currentAdminId, '删除接送记录', "删除失败：{$error}（ID：{$id}）", 0, getClientIP(), $_SERVER['HTTP_USER_AGENT'] ?? '未知');
        }
        $delStmt->close();
    }
    $delCheckStmt->close();
    
    // 跳转回列表页（携带查询参数）
    $redirectParams = [];
    if (!empty($_GET['startDate'])) $redirectParams['startDate'] = $_GET['startDate'];
    if (!empty($_GET['endDate'])) $redirectParams['endDate'] = $_GET['endDate'];
    if (!empty($_GET['searchStudentName'])) $redirectParams['searchStudentName'] = $_GET['searchStudentName'];
    if ($currentAdminType == 10 && !empty($_GET['searchAdminName'])) $redirectParams['searchAdminName'] = $_GET['searchAdminName'];
    
    $redirectUrl = "student_pd.php" . (empty($redirectParams) ? "" : "?" . http_build_query($redirectParams));
    header("Location: " . $redirectUrl);
    exit();
}

// 分页处理
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// 查询参数处理（默认日期为当前日期）
$currentDate = date('Y-m-d');
$startDate = isset($_GET['startDate']) ? trim($_GET['startDate']) : $currentDate;
$endDate = isset($_GET['endDate']) ? trim($_GET['endDate']) : $currentDate;
$searchStudentName = isset($_GET['searchStudentName']) ? trim($_GET['searchStudentName']) : '';
$searchAdminName = ($currentAdminType == 10 && isset($_GET['searchAdminName'])) ? trim($_GET['searchAdminName']) : '';

// 构建查询条件：仅本校区数据
$conditions = "WHERE campusId = {$currentCampusId}";

// 日期条件
$startDateTime = $conn->real_escape_string($startDate) . ' 00:00:00';
$endDateTime = $conn->real_escape_string($endDate) . ' 23:59:59';
$conditions .= " AND pdtime BETWEEN '{$startDateTime}' AND '{$endDateTime}'";

// 学生姓名搜索

if (!empty($searchStudentName)) {
    $searchStudentName = $conn->real_escape_string($searchStudentName);
    $conditions .= " AND studentName LIKE '%{$searchStudentName}%'";
}

// 10级管理员：伴学师搜索
if ($currentAdminType == 10 && !empty($searchAdminName)) {
    $searchAdminName = $conn->real_escape_string($searchAdminName);
    $conditions .= " AND adminName LIKE '%{$searchAdminName}%'";
}

// 10级以上管理员：仅自己的记录
if ($currentAdminType > 10) {
    $conditions .= " AND adminId = {$currentAdminId}";
}

// 获取总记录数
$countSql = "SELECT COUNT(*) AS total FROM student_pd_view {$conditions}";
$countResult = $conn->query($countSql);
$total = 0;
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}

// 计算总页数
$totalPages = ceil($total / $limit);

// 获取当前页的接送记录列表（从视图读取）
$records = [];
$recordSql = "SELECT * FROM student_pd_view 
              {$conditions} 
              ORDER BY pdtime DESC, id DESC 
              LIMIT {$limit} OFFSET {$offset}";
$recordResult = $conn->query($recordSql);
if ($recordResult) {
    while ($row = $recordResult->fetch_assoc()) {
        // 格式化时间显示
        $row['pdtime_show'] = date('Y-m-d H:i', strtotime($row['pdtime']));
        $records[] = $row;
    }
    $recordResult->close();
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
    <title>学生接送记录管理</title>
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
                max-height: calc(80vh - 40px) !important;
                overflow-y: auto !important;
                width: 90% !important;
                max-width: 600px !important;
            }
            .search-group {
                @apply w-full md:w-auto mb-4 md:mb-0;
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
                    <i class="fa fa-car text-primary text-2xl ml-4 mr-2"></i>
                    <span class="text-xl font-bold text-gray-800">学生接送记录管理</span>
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
            <h1 class="text-xl font-bold text-gray-800">学生接送记录管理</h1>
            <p class="text-gray-500">
                <?php if ($currentAdminType == 10): ?>
                    管理本校区所有学生接送记录，支持多条件查询
                <?php else: ?>
                    管理您负责的学生接送记录，默认查询当前日期数据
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
        
        <!-- 功能区：搜索框 + 添加按钮 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 mb-6">
            <form method="get" class="flex flex-col md:flex-row gap-4 items-start md:items-center justify-between">
                <!-- 10级管理员：伴学师查询 -->
                <?php if ($currentAdminType == 10): ?>
                    <div class="search-group">
                        <label class="block text-sm font-medium text-gray-700 mb-1">伴学师</label>
                        <select name="searchAdminName" class="w-full md:w-48 px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">全部伴学师</option>
                            <?php foreach ($campusAdmins as $admin): ?>
                                <option value="<?php echo htmlspecialchars($admin['adminName']); ?>" 
                                    <?php echo $searchAdminName == $admin['adminName'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($admin['adminName']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                
                <!-- 学生姓名查询 -->
                <div class="search-group">
                    <label class="block text-sm font-medium text-gray-700 mb-1">学生姓名</label>
                    <input type="text" name="searchStudentName" placeholder="输入学生姓名..." 
                           value="<?php echo htmlspecialchars($searchStudentName); ?>" 
                           class="w-full md:w-48 px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                </div>
                
                <!-- 日期范围查询 -->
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
                    <a href="student_pd.php" class="btn btn-secondary">
                        <i class="fa fa-refresh mr-1"></i> 重置
                    </a>
                </div>
                
                <!-- 添加按钮 -->
                <button id="add-record-btn" type="button" class="btn btn-primary">
                    <i class="fa fa-plus mr-1"></i> 添加接送记录
                </button>
            </form>
        </div>
        
        <!-- 接送记录列表 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">ID</th>
                            <?php if ($currentAdminType == 10): ?>
                                <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">操作人</th>
                            <?php endif; ?>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">学生信息</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">接送时间</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">行为描述</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">备注</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($records)): ?>
                        <tr>
                            <td colspan="<?php echo $currentAdminType == 10 ? 7 : 6; ?>" class="px-4 py-8 text-center text-gray-500">
                                暂无符合条件的接送记录
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($records as $record): ?>
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $record['id']; ?></td>
                            <?php if ($currentAdminType == 10): ?>
                                <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($record['adminName']); ?></td>
                            <?php endif; ?>
                            <td class="px-4 py-3 text-sm">
                                <div class="font-medium text-gray-900"><?php echo htmlspecialchars($record['studentName']); ?></div>
                                <div class="text-gray-500 text-xs">ID: <?php echo $record['studentId']; ?></div>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo $record['pdtime_show']; ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-gray-800"><?php echo htmlspecialchars($record['theAction']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($record['remark'] ?? ''); ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <!-- 编辑按钮 -->
                                <button class="edit-record text-primary hover:text-primary/80 mr-3" 
                                        data-id="<?php echo htmlspecialchars($record['id']); ?>"
                                        data-studentid="<?php echo htmlspecialchars($record['studentId']); ?>"
                                        data-studentname="<?php echo htmlspecialchars($record['studentName']); ?>"
                                        data-pdtime="<?php echo htmlspecialchars($record['pdtime']); ?>"
                                        data-theaction="<?php echo htmlspecialchars($record['theAction']); ?>"
                                        data-remark="<?php echo htmlspecialchars($record['remark'] ?? ''); ?>">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </button>
                                
                                <!-- 删除按钮 -->
                                <a href="?delete=<?php echo $record['id']; ?><?php 
                                    $queryParams = [];
                                    if (!empty($startDate)) $queryParams['startDate'] = $startDate;
                                    if (!empty($endDate)) $queryParams['endDate'] = $endDate;
                                    if (!empty($searchStudentName)) $queryParams['searchStudentName'] = $searchStudentName;
                                    if ($currentAdminType == 10 && !empty($searchAdminName)) $queryParams['searchAdminName'] = $searchAdminName;
                                    echo !empty($queryParams) ? '&' . http_build_query($queryParams) : '';
                                ?>" 
                                   class="text-danger hover:text-danger/80"
                                   onclick="return confirm('确定要删除【<?php echo htmlspecialchars($record['studentName']); ?>】的接送记录吗？此操作不可恢复！')">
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
                    $pageParams = [];
                    if (!empty($startDate)) $pageParams['startDate'] = $startDate;
                    if (!empty($endDate)) $pageParams['endDate'] = $endDate;
                    if (!empty($searchStudentName)) $pageParams['searchStudentName'] = $searchStudentName;
                    if ($currentAdminType == 10 && !empty($searchAdminName)) $pageParams['searchAdminName'] = $searchAdminName;
                    $pageQuery = http_build_query($pageParams);
                    ?>
                    
                    <?php if ($page > 1): ?>
                    <a href="?page=1<?php echo $pageQuery ? '&' . $pageQuery : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">首页</a>
                    <a href="?page=<?php echo $page - 1; ?><?php echo $pageQuery ? '&' . $pageQuery : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">上一页</a>
                    <?php endif; ?>
                    
                    <span class="px-3 py-1 border border-primary bg-primary text-white rounded text-sm"><?php echo $page; ?></span>
                    
                    <?php if ($page < $totalPages): ?>
                    <a href="?page=<?php echo $page + 1; ?><?php echo $pageQuery ? '&' . $pageQuery : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">下一页</a>
                    <a href="?page=<?php echo $totalPages; ?><?php echo $pageQuery ? '&' . $pageQuery : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">末页</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>
    
    <!-- 添加接送记录弹窗（支持多学生勾选） -->
    <div id="add-record-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">添加接送记录</h3>
                <button id="close-add-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4" id="add-form">
                <input type="hidden" name="add_record" value="1">
                
                <div class="mb-4">
                    <label class="block text-sm font-medium text-gray-700 mb-1">学生搜索</label>
                    <input type="text" id="student-search" placeholder="搜索学生姓名或ID..." 
                           class="w-full px-3 py-2 border border-gray-300 rounded text-sm focus:outline-none focus:ring-1 focus:ring-primary mb-2">
                
                    <label class="block text-sm font-medium text-gray-700 mb-1">学生（可多选） <span class="text-danger">*</span></label>
                    <div class="checkbox-group" id="student-checkboxes">
                        <?php foreach ($students as $student): ?>
                        <label class="checkbox-item" data-name="<?php echo strtolower($student['studentName']); ?>" data-id="<?php echo strtolower($student['studentId']); ?>">
                            <input type="checkbox" name="studentIds[]" value="<?php echo $student['studentId']; ?>">
                            <?php echo htmlspecialchars($student['studentName']) . ' (ID: ' . $student['studentId'] . ')'; ?>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="text-xs text-gray-500 mt-1">提示：按住Ctrl键可多选，最多选择20名学生</p>
                </div>
                
                <div class="mb-4">
                    <label for="pdtime" class="block text-sm font-medium text-gray-700 mb-1">接送时间 <span class="text-danger">*</span></label>
                    <input type="datetime-local" id="pdtime" name="pdtime" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                </div>
                
                <div class="mb-4">
                    <label for="theAction" class="block text-sm font-medium text-gray-700 mb-1">行为描述 <span class="text-danger">*</span></label>
                    <div class="flex gap-2">
                        <select id="action-preset" 
                                class="flex-1 px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">请选择常用行为</option>
                            <option value="早上送校">早上送校</option>
                            <option value="下午接回">下午接回</option>
                            <option value="送火车站">送火车站</option>
                            <option value="接高铁站">接高铁站</option>
                            <option value="送机场">送机场</option>
                            <option value="接回家">接回家</option>
                            <option value="其他">其他（自定义）</option>
                        </select>
                        <input type="text" id="theAction" name="theAction" required
                               placeholder="或输入自定义行为"
                               class="flex-1 px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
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
    
    <!-- 编辑接送记录弹窗 -->
    <div id="edit-record-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">编辑接送记录</h3>
                <button id="close-edit-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="edit_record" value="1">
                <input type="hidden" id="edit-id" name="id" value="">
                
                <div class="mb-4">
                    <label for="edit-studentId" class="block text-sm font-medium text-gray-700 mb-1">学生 <span class="text-danger">*</span></label>
                    <select id="edit-studentId" name="studentId" required
                            class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <option value="">请选择学生</option>
                        <?php foreach ($students as $student): ?>
                        <option value="<?php echo $student['studentId']; ?>">
                            <?php echo htmlspecialchars($student['studentName']) . ' (ID: ' . $student['studentId'] . ')'; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="mb-4">
                    <label for="edit-pdtime" class="block text-sm font-medium text-gray-700 mb-1">接送时间 <span class="text-danger">*</span></label>
                    <input type="datetime-local" id="edit-pdtime" name="pdtime" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                </div>
                
                <div class="mb-4">
                    <label for="edit-theAction" class="block text-sm font-medium text-gray-700 mb-1">行为描述 <span class="text-danger">*</span></label>
                    <input type="text" id="edit-theAction" name="theAction" required
                           placeholder="例如：送到火车站，雨天接回家等"
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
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
        const addRecordBtn = document.getElementById('add-record-btn');
        const addRecordModal = document.getElementById('add-record-modal');
        const closeAddModal = document.getElementById('close-add-modal');
        const cancelAdd = document.getElementById('cancel-add');
        
        const editRecordModal = document.getElementById('edit-record-modal');
        const closeEditModal = document.getElementById('close-edit-modal');
        const cancelEdit = document.getElementById('cancel-edit');
        const editButtons = document.querySelectorAll('.edit-record');
        
        // 设置默认时间为当前时间
        document.addEventListener('DOMContentLoaded', function() {
            const now = new Date();
            // 格式化时间为YYYY-MM-DDThh:mm
            const formattedNow = now.toISOString().slice(0, 16);
            
            // 设置添加表单的默认时间
            document.getElementById('pdtime').value = formattedNow;
        });
        
        // 学生搜索过滤功能
        document.getElementById('student-search')?.addEventListener('input', function(e) {
            const keyword = e.target.value.toLowerCase();
            const checkboxes = document.querySelectorAll('#student-checkboxes .checkbox-item');
            checkboxes.forEach(checkbox => {
                const name = checkbox.dataset.name || '';
                const id = checkbox.dataset.id || '';
                const match = name.includes(keyword) || id.includes(keyword);
                checkbox.style.display = match ? 'flex' : 'none';
            });
        });
        
        // 预设行为选择联动
        document.getElementById('action-preset')?.addEventListener('change', function() {
            const input = document.getElementById('theAction');
            if (this.value && this.value !== '其他') {
                input.value = this.value;
            } else {
                input.value = '';
            }
        });
        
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
        }
        
        // 隐藏弹窗（通用函数）
        function hideModal(modal) {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            document.body.classList.remove('overflow-hidden');
        }
        
        // 添加接送记录模态框
        addRecordBtn.addEventListener('click', () => showModal(addRecordModal));
        closeAddModal.addEventListener('click', () => hideModal(addRecordModal));
        cancelAdd.addEventListener('click', () => hideModal(addRecordModal));
        
        // 编辑接送记录模态框
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                // 获取记录数据
                const recordData = {
                    id: button.dataset.id,
                    studentid: button.dataset.studentid,
                    studentname: button.dataset.studentname,
                    pdtime: button.dataset.pdtime,
                    theaction: button.dataset.theaction,
                    remark: button.dataset.remark || ''
                };
                
                // 格式化时间显示（移除秒数）
                const formatDateTime = (datetime) => {
                    return datetime ? datetime.slice(0, 16) : '';
                };
                
                // 填充表单数据
                document.getElementById('edit-id').value = recordData.id;
                document.getElementById('edit-studentId').value = recordData.studentid;
                document.getElementById('edit-pdtime').value = formatDateTime(recordData.pdtime);
                document.getElementById('edit-theAction').value = recordData.theaction;
                document.getElementById('edit-remark').value = recordData.remark;
                
                showModal(editRecordModal);
            });
        });
        
        // 编辑弹窗关闭事件
        closeEditModal.addEventListener('click', () => hideModal(editRecordModal));
        cancelEdit.addEventListener('click', () => hideModal(editRecordModal));
        
        // ESC键关闭弹窗功能
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                if (!addRecordModal.classList.contains('hidden')) {
                    hideModal(addRecordModal);
                } else if (!editRecordModal.classList.contains('hidden')) {
                    hideModal(editRecordModal);
                }
            }
        });

        // 限制多选数量（最多20个）
        document.getElementById('add-form')?.addEventListener('submit', function(e) {
            const checkboxes = document.querySelectorAll('input[name="studentIds[]"]:checked');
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
            return true;
        });
    </script>
</body>
</html>