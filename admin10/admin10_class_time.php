<?php
session_start();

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

// 权限验证 - 只有10级管理员可以访问
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../login.php");
    exit();
}

$adminInfo = $_SESSION['admin_info'];
$currentAdminId = $adminInfo['id']; // 当前操作人ID
$currentAdminType = $adminInfo['adminType']; // 当前操作人类型
$currentCampusId = $adminInfo['campusId']; // 当前操作人所在校区
$clientIP = getClientIP(); // 操作IP
$userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '未知设备';

// 验证是否为10级管理员
if ($currentAdminType != 10) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='admin10_dashboard.php';</script>";
    exit();
}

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

// 获取校区列表
$campuses = [];
$campusResult = $conn->query("SELECT id, campusName FROM campus_info ORDER BY id");
if ($campusResult) {
    while ($row = $campusResult->fetch_assoc()) {
        $campuses[$row['id']] = $row['campusName'];
    }
    $campusResult->close();
}

// 获取当前校区名称
$currentCampusName = isset($campuses[$currentCampusId]) ? $campuses[$currentCampusId] : "未知校区";

// 处理添加课程时间
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_class_time'])) {
    $classSchedule = trim($_POST['classSchedule']);
    $startTime = trim($_POST['startTime']);
    $endTime = trim($_POST['endTime']);
    $remark = trim($_POST['remark']);
    
    // 验证必填字段
    if (empty($classSchedule) || empty($startTime) || empty($endTime)) {
        $error = "请填写所有必填字段";
        recordOperationLog($conn, $currentAdminId, '添加课程时间', "添加课程时间失败：{$error}", 0, $clientIP, $userAgent);
    } else {
        // 验证时间有效性
        if (strtotime($endTime) <= strtotime($startTime)) {
            $error = "结束时间必须晚于开始时间";
            recordOperationLog($conn, $currentAdminId, '添加课程时间', "添加课程时间失败：{$error}（{$classSchedule}）", 0, $clientIP, $userAgent);
        } else {
            // 检查是否存在相同的班次
            $checkStmt = $conn->prepare("SELECT id FROM class_time WHERE classSchedule = ? AND campusId = ?");
            $checkStmt->bind_param("si", $classSchedule, $currentCampusId);
            $checkStmt->execute();
            $checkResult = $checkStmt->get_result();
            
            if ($checkResult->num_rows > 0) {
                $error = "当前校区已存在同名班次，请使用其他名称";
                recordOperationLog($conn, $currentAdminId, '添加课程时间', "添加课程时间失败：{$error}（{$classSchedule}）", 0, $clientIP, $userAgent);
            } else {
                // 插入新课程时间
                $sql = "INSERT INTO class_time (classSchedule, startTime, endTime, campusId, remark) 
                        VALUES (?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($sql);
                $stmt->bind_param("sssis", $classSchedule, $startTime, $endTime, $currentCampusId, $remark);
                
                if ($stmt->execute()) {
                    $newTimeId = $stmt->insert_id;
                    $success = "课程时间添加成功";
                    recordOperationLog($conn, $currentAdminId, '添加课程时间', "添加课程时间成功（ID：{$newTimeId}，班次：{$classSchedule}，校区：{$currentCampusId}）", 1, $clientIP, $userAgent);
                } else {
                    $error = "添加课程时间失败: " . $conn->error;
                    recordOperationLog($conn, $currentAdminId, '添加课程时间', "添加课程时间失败：{$error}（{$classSchedule}）", 0, $clientIP, $userAgent);
                }
                $stmt->close();
            }
            $checkStmt->close();
        }
    }
}

// 处理修改课程时间
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_class_time'])) {
    // 验证并获取表单数据
    $id = isset($_POST['id']) && is_numeric($_POST['id']) ? (int)$_POST['id'] : 0;
    $classSchedule = trim($_POST['classSchedule'] ?? '');
    $startTime = trim($_POST['startTime'] ?? '');
    $endTime = trim($_POST['endTime'] ?? '');
    $remark = trim($_POST['remark'] ?? '');
    
    // 基础验证
    if ($id <= 0) {
        $error = "无效的课程时间ID";
        recordOperationLog($conn, $currentAdminId, '编辑课程时间', "编辑课程时间失败：{$error}", 0, $clientIP, $userAgent);
    } else {
        // 获取被编辑课程时间的信息
        $getStmt = $conn->prepare("SELECT campusId, classSchedule FROM class_time WHERE id = ?");
        $getStmt->bind_param("i", $id);
        $getStmt->execute();
        $getResult = $getStmt->get_result();
        
        if ($getResult->num_rows === 0) {
            $error = "课程时间不存在";
            recordOperationLog($conn, $currentAdminId, '编辑课程时间', "编辑课程时间失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
        } else {
            $row = $getResult->fetch_assoc();
            $campusId = $row['campusId'];
            $originalSchedule = $row['classSchedule'];
            
            // 权限检查：只能修改自己校区的数据
            if ($campusId != $currentCampusId) {
                $error = "您没有权限编辑此课程时间";
                recordOperationLog($conn, $currentAdminId, '编辑课程时间', "编辑课程时间失败：无权限（ID：{$id}，班次：{$originalSchedule}，校区：{$campusId}）", 0, $clientIP, $userAgent);
            } else {
                // 验证必填字段
                if (empty($classSchedule) || empty($startTime) || empty($endTime)) {
                    $error = "请填写所有必填字段";
                    recordOperationLog($conn, $currentAdminId, '编辑课程时间', "编辑课程时间失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
                } else {
                    // 验证时间有效性
                    if (strtotime($endTime) <= strtotime($startTime)) {
                        $error = "结束时间必须晚于开始时间";
                        recordOperationLog($conn, $currentAdminId, '编辑课程时间', "编辑课程时间失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
                    } else {
                        // 检查是否存在相同的班次（排除当前记录）
                        $checkStmt = $conn->prepare("SELECT id FROM class_time WHERE classSchedule = ? AND campusId = ? AND id != ?");
                        $checkStmt->bind_param("sii", $classSchedule, $currentCampusId, $id);
                        $checkStmt->execute();
                        $checkResult = $checkStmt->get_result();
                        
                        if ($checkResult->num_rows > 0) {
                            $error = "当前校区已存在同名班次，请使用其他名称";
                            recordOperationLog($conn, $currentAdminId, '编辑课程时间', "编辑课程时间失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
                        } else {
                            // 更新课程时间 - 修复参数绑定错误
                            $sql = "UPDATE class_time SET classSchedule = ?, startTime = ?, endTime = ?, remark = ? WHERE id = ?";
                            $stmt = $conn->prepare($sql);
                            
                            // 确保参数数量和类型匹配
                            // s: string, i: integer
                            $stmt->bind_param("ssssi", $classSchedule, $startTime, $endTime, $remark, $id);
                            
                            if ($stmt->execute()) {
                                $affectedRows = $stmt->affected_rows;
                                if ($affectedRows > 0) {
                                    $success = "课程时间更新成功";
                                    recordOperationLog($conn, $currentAdminId, '编辑课程时间', "编辑课程时间成功（ID：{$id}，班次：{$classSchedule}）", 1, $clientIP, $userAgent);
                                } else if ($affectedRows == 0) {
                                    $success = "未检测到信息变化，无需更新";
                                } else {
                                    $error = "更新执行失败: 受影响行数异常";
                                    recordOperationLog($conn, $currentAdminId, '编辑课程时间', "更新异常：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
                                }
                            } else {
                                $error = "更新课程时间失败: " . $stmt->error;
                                recordOperationLog($conn, $currentAdminId, '编辑课程时间', "编辑课程时间失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
                            }
                            $stmt->close();
                        }
                        $checkStmt->close();
                    }
                }
            }
        }
        $getStmt->close();
    }
}

// 处理删除课程时间
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    
    // 获取课程时间信息
    $getStmt = $conn->prepare("SELECT campusId, classSchedule FROM class_time WHERE id = ?");
    $getStmt->bind_param("i", $id);
    $getStmt->execute();
    $getResult = $getStmt->get_result();
    
    if ($getResult->num_rows === 0) {
        $error = "课程时间不存在";
        recordOperationLog($conn, $currentAdminId, '删除课程时间', "删除课程时间失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        $row = $getResult->fetch_assoc();
        $campusId = $row['campusId'];
        $classSchedule = $row['classSchedule'];
        
        // 权限检查：只能删除自己校区的数据
        if ($campusId != $currentCampusId) {
            $error = "您没有权限删除此课程时间";
            recordOperationLog($conn, $currentAdminId, '删除课程时间', "删除课程时间失败：无权限（ID：{$id}，班次：{$classSchedule}，校区：{$campusId}）", 0, $clientIP, $userAgent);
        } else {
            $stmt = $conn->prepare("DELETE FROM class_time WHERE id = ?");
            $stmt->bind_param("i", $id);
            
            if ($stmt->execute()) {
                $success = "课程时间已成功删除";
                recordOperationLog($conn, $currentAdminId, '删除课程时间', "删除课程时间成功（ID：{$id}，班次：{$classSchedule}）", 1, $clientIP, $userAgent);
            } else {
                $error = "删除失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '删除课程时间', "删除课程时间失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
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

// 搜索功能
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

// 权限过滤：可以看到自己校区和campusId=1的数据，看不到其他校区的数据
$conditions = [];
$conditions[] = "(campusId = {$currentCampusId} OR campusId = 1)";

// 搜索
if (!empty($search)) {
    $search = $conn->real_escape_string($search);
    $conditions[] = "(classSchedule LIKE '%{$search}%' OR remark LIKE '%{$search}%')";
}

$whereClause = "WHERE " . implode(" AND ", $conditions);

// 获取总数
$countResult = $conn->query("SELECT COUNT(*) AS total FROM class_time {$whereClause}");
$total = 0;
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}

// 计算总页数 - 确保变量始终被定义
$totalPages = 0; // 初始化变量
if ($total > 0) {
    $totalPages = ceil($total / $limit);
}

// 获取当前页的课程时间列表
$classTimes = [];
// 明确指定需要查询的字段，包括id
$timeResult = $conn->query("SELECT id, classSchedule, startTime, endTime, campusId, remark 
                           FROM class_time 
                           {$whereClause} 
                           ORDER BY campusId, startTime 
                           LIMIT {$limit} OFFSET {$offset}");
if ($timeResult) {
    while ($row = $timeResult->fetch_assoc()) {
        // 确保id字段存在
        $row['id'] = isset($row['id']) ? $row['id'] : 0;
        
        // 格式化显示字段
        $row['campusName'] = isset($campuses[$row['campusId']]) ? $campuses[$row['campusId']] : "未知校区";
        $row['startTime_show'] = date('H:i', strtotime($row['startTime']));
        $row['endTime_show'] = date('H:i', strtotime($row['endTime']));
        
        // 判断是否可以编辑或删除（只能操作自己校区的数据）
        $row['can_edit'] = ($row['campusId'] == $currentCampusId);
        $row['can_delete'] = ($row['campusId'] == $currentCampusId);
        $row['is_system'] = ($row['campusId'] == 1); // 标识系统校区数据
        
        $classTimes[] = $row;
    }
    $timeResult->close();
}

// 关闭数据库连接
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>课程时间管理</title>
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
                        success: '#52C41A',
                        system: '#8B5CF6' // 系统校区数据颜色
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
					<a href="admin10_dashboard.php" class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-clock-o text-primary text-2xl ml-4 mr-2"></i>
                    <span class="text-xl font-bold text-gray-800">课程时间管理</span>
                    <span class="ml-3 text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        校区: <?php echo htmlspecialchars($currentCampusName); ?>
                    </span>
                </div>
                
                <!-- 右侧用户信息 -->
                <div class="relative">
                    <button id="user-menu-button" class="flex items-center">
                        <img class="h-8 w-8 rounded-full" src="https://picsum.photos/id/1005/40/40" alt="管理员头像">
                        <span class="ml-2 hidden md:block text-sm font-medium text-gray-700"><?php echo htmlspecialchars($adminInfo['adminName']); ?></span>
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
            <h1 class="text-xl font-bold text-gray-800">课程时间管理</h1>
            <p class="text-gray-500">管理各班次的时间设置，您可以查看系统校区(校区ID=1)的时间但不能修改，只能管理自己校区的时间</p>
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
            <form method="get" class="flex flex-col md:flex-row gap-4 items-center justify-between">
                <!-- 左侧：搜索框 -->
                <div class="flex items-center flex-1 max-w-md">
                    <input type="text" name="search" placeholder="搜索班次名称或备注..." 
                           value="<?php echo htmlspecialchars($search); ?>"
                           class="flex-1 px-3 py-2 border border-gray-300 rounded-l focus:outline-none focus:ring-1 focus:ring-primary">
                    <button type="submit" class="bg-primary text-white px-3 py-2 rounded-r hover:bg-primary/90">
                        <i class="fa fa-search"></i>
                    </button>
                </div>
                
                <!-- 重置筛选按钮 -->
                <?php if (!empty($search)): ?>
                <a href="admin10_class_time.php" class="text-gray-500 hover:text-gray-700 self-center">
                    <i class="fa fa-refresh"></i> 重置
                </a>
                <?php endif; ?>
                
                <!-- 右侧：添加按钮 -->
                <button id="add-time-btn" type="button" class="btn btn-primary self-end md:self-auto">
                    <i class="fa fa-plus mr-1"></i> 添加课程时间
                </button>
            </form>
        </div>
        
        <!-- 课程时间列表 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">ID</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">班次名称</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">开始时间</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">结束时间</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">所属校区</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">备注</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($classTimes)): ?>
                        <tr>
                            <td colspan="7" class="px-4 py-8 text-center text-gray-500">
                                <?php 
                                echo empty($search) ? '暂无课程时间数据' : '没有找到匹配的课程时间'; 
                                ?>
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($classTimes as $time): ?>
                        <tr class="hover:bg-gray-50 <?php echo $time['is_system'] ? 'bg-purple-50' : ''; ?>">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $time['id']; ?></td>
                            <td class="px-4 py-3 text-sm font-medium <?php echo $time['is_system'] ? 'text-system' : 'text-gray-900'; ?>">
                                <?php echo htmlspecialchars($time['classSchedule']); ?>
                                <?php if ($time['is_system']): ?>
                                <span class="ml-2 status-tag bg-system/20 text-system">系统数据</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo $time['startTime_show']; ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo $time['endTime_show']; ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($time['campusName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($time['remark'] ?: '-'); ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <!-- 编辑按钮 - 增加安全检查 -->
                                <?php if ($time['can_edit'] && !empty($time['id'])): ?>
                                <button class="edit-time text-primary hover:text-primary/80 mr-3" 
                                        data-id="<?php echo htmlspecialchars((string)$time['id']); ?>"
                                        data-classschedule="<?php echo htmlspecialchars($time['classSchedule'] ?? ''); ?>"
                                        data-starttime="<?php echo htmlspecialchars($time['startTime'] ?? ''); ?>"
                                        data-endtime="<?php echo htmlspecialchars($time['endTime'] ?? ''); ?>"
                                        data-remark="<?php echo htmlspecialchars($time['remark'] ?? ''); ?>">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </button>
                                <?php else: ?>
                                <span class="text-gray-400 cursor-not-allowed mr-3" title="无权限编辑或数据不完整"><i class="fa fa-pencil mr-1"></i>编辑</span>
                                <?php endif; ?>
                                
                                <!-- 删除按钮 - 增加安全检查 -->
                                <?php if ($time['can_delete'] && !empty($time['id'])): ?>
                                    <a href="?delete=<?php echo urlencode($time['id']); ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                                       class="text-danger hover:text-danger/80"
                                       onclick="return confirm('确定要删除该课程时间吗？')">
                                        <i class="fa fa-trash mr-1"></i>删除
                                    </a>
                                <?php else: ?>
                                    <span class="text-gray-400 cursor-not-allowed" title="无权限操作或数据不完整"><i class="fa fa-trash mr-1"></i>删除</span>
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
                    <a href="?page=1<?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">首页</a>
                    <a href="?page=<?php echo $page - 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">上一页</a>
                    <?php endif; ?>
                    
                    <span class="px-3 py-1 border border-primary bg-primary text-white rounded text-sm"><?php echo $page; ?></span>
                    
                    <?php if ($page < $totalPages): ?>
                    <a href="?page=<?php echo $page + 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">下一页</a>
                    <a href="?page=<?php echo $totalPages; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">末页</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>
     <!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
           <?php include '../public/copyright.php'; ?>
        </div>
    </footer>
    <!-- 添加课程时间弹窗 -->
    <div id="add-time-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg max-w-md w-full mx-4 shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">添加课程时间</h3>
                <button id="close-add-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="add_class_time" value="1">
                
                <div class="mb-4">
                    <label for="classSchedule" class="block text-sm font-medium text-gray-700 mb-1">班次名称 <span class="text-danger">*</span></label>
                    <input type="text" id="classSchedule" name="classSchedule" required
                           placeholder="例如：上午第一节课"
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="startTime" class="block text-sm font-medium text-gray-700 mb-1">开始时间 <span class="text-danger">*</span></label>
                        <input type="time" id="startTime" name="startTime" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>

                    
                    <div>
                        <label for="endTime" class="block text-sm font-medium text-gray-700 mb-1">结束时间 <span class="text-danger">*</span></label>
                        <input type="time" id="endTime" name="endTime" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="mb-4">
                    <label for="add-campusId" class="block text-sm font-medium text-gray-700 mb-1">所属校区</label>
                    <input type="text" id="add-campusId" value="<?php echo htmlspecialchars($currentCampusName); ?>" readonly
                           class="w-full px-3 py-2 border border-gray-300 rounded bg-gray-50 focus:outline-none">
                </div>
                
                <div class="mb-6">
                    <label for="add-remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="add-remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-add" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">添加课程时间</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- 编辑课程时间弹窗 -->
    <div id="edit-time-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg max-w-md w-full mx-4 shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">编辑课程时间</h3>
                <button id="close-edit-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="edit_class_time" value="1">
                <input type="hidden" id="edit-id" name="id" value="">
                
                <div class="mb-4">
                    <label for="edit-classSchedule" class="block text-sm font-medium text-gray-700 mb-1">班次名称 <span class="text-danger">*</span></label>
                    <input type="text" id="edit-classSchedule" name="classSchedule" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-startTime" class="block text-sm font-medium text-gray-700 mb-1">开始时间 <span class="text-danger">*</span></label>
                        <input type="time" id="edit-startTime" name="startTime" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="edit-endTime" class="block text-sm font-medium text-gray-700 mb-1">结束时间 <span class="text-danger">*</span></label>
                        <input type="time" id="edit-endTime" name="endTime" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="mb-4">
                    <label for="edit-campusId" class="block text-sm font-medium text-gray-700 mb-1">所属校区</label>
                    <input type="text" id="edit-campusId" value="<?php echo htmlspecialchars($currentCampusName); ?>" readonly
                           class="w-full px-3 py-2 border border-gray-300 rounded bg-gray-50 focus:outline-none">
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

    <script>
        // DOM元素
        const userMenuButton = document.getElementById('user-menu-button');
        const userMenu = document.getElementById('user-menu');
        
        // 模态框元素
        const addTimeBtn = document.getElementById('add-time-btn');
        const addTimeModal = document.getElementById('add-time-modal');
        const closeAddModal = document.getElementById('close-add-modal');
        const cancelAdd = document.getElementById('cancel-add');
        
        const editTimeModal = document.getElementById('edit-time-modal');
        const closeEditModal = document.getElementById('close-edit-modal');
        const cancelEdit = document.getElementById('cancel-edit');
        const editButtons = document.querySelectorAll('.edit-time');
        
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
        
        // 添加课程时间模态框
        addTimeBtn.addEventListener('click', () => showModal(addTimeModal));
        closeAddModal.addEventListener('click', () => hideModal(addTimeModal));
        cancelAdd.addEventListener('click', () => hideModal(addTimeModal));
        
        // 编辑课程时间模态框
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                // 获取课程时间数据
                const timeData = {
                    id: button.dataset.id,
                    classschedule: button.dataset.classschedule,
                    starttime: button.dataset.starttime,
                    endtime: button.dataset.endtime,
                    remark: button.dataset.remark || ''
                };
                
                // 填充表单数据
                document.getElementById('edit-id').value = timeData.id;
                document.getElementById('edit-classSchedule').value = timeData.classschedule;
                document.getElementById('edit-startTime').value = timeData.starttime;
                document.getElementById('edit-endTime').value = timeData.endtime;
                document.getElementById('edit-remark').value = timeData.remark;
                
                showModal(editTimeModal);
            });
        });
        
        // 编辑弹窗关闭事件
        closeEditModal.addEventListener('click', () => hideModal(editTimeModal));
        cancelEdit.addEventListener('click', () => hideModal(editTimeModal));
        
        // ESC键关闭弹窗功能
        document.addEventListener('keydown', (e) => {
            if (e.keyCode === 27) { // ESC键
                if (!addTimeModal.classList.contains('hidden')) {
                    hideModal(addTimeModal);
                } else if (!editTimeModal.classList.contains('hidden')) {
                    hideModal(editTimeModal);
                }
            }
        });
        
        // 表单验证：结束时间必须大于开始时间
        const forms = document.querySelectorAll('form');
        forms.forEach(form => {
            form.addEventListener('submit', function(e) {
                const startTime = this.querySelector('[name="startTime"]').value;
                const endTime = this.querySelector('[name="endTime"]').value;
                
                if (startTime && endTime && startTime >= endTime) {
                    e.preventDefault();
                    alert('结束时间必须晚于开始时间');
                    return false;
                }
            });
        });
    </script>
</body>
</html>
    