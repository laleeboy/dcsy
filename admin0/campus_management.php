<?php
session_start();

// 获取客户端IP地址（处理代理场景）
function getClientIP() {
    $ip = '未知IP';
    if (isset($_SERVER['HTTP_X_FORWARDED_FOR']) && $_SERVER['HTTP_X_FORWARDED_FOR']) {
        $ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
    } elseif (isset($_SERVER['HTTP_CLIENT_IP']) && $_SERVER['HTTP_CLIENT_IP']) {
        $ip = $_SERVER['HTTP_CLIENT_IP'];
    } elseif (isset($_SERVER['REMOTE_ADDR']) && $_SERVER['REMOTE_ADDR']) {
        $ip = $_SERVER['REMOTE_ADDR'];
    }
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

// 权限验证 - 仅0级管理员可访问
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../login.php");
    exit();
}

$adminInfo = $_SESSION['admin_info'];
$currentAdminId = $adminInfo['id']; // 当前操作人ID
$clientIP = getClientIP(); // 操作IP
$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '未知设备'; // 设备信息

if ($adminInfo['adminType'] != 0) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../login.php';</script>";
    exit();
}

// 引入数据库连接文件
include '../db_connection.php';

// 日志记录通用函数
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

// 初始化变量
$message = '';
$messageType = 'success'; // success/error
$campuses = []; // 校区列表数据（含已删除）
$editCampus = null; // 待编辑的校区数据
$searchKeyword = ''; // 搜索关键词


// 处理表单提交（添加/编辑/删除/恢复）
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['action'])) {
    $action = $_POST['action'];
    $conn->set_charset("utf8");

    switch ($action) {
        // 添加校区
        case 'add_campus':
            $campusName = $conn->real_escape_string(trim($_POST['campusName']));
            $symbol = $conn->real_escape_string(trim($_POST['symbol']));
            $address = $conn->real_escape_string(trim($_POST['address']));
            $remark = $conn->real_escape_string(trim($_POST['remark']));

            // 验证必填项
            if (empty($campusName) || empty($symbol)) {
                $message = "校区名称和校区字符为必填项！";
                $messageType = 'error';
                // 记录添加失败日志
                $logContent = "添加校区失败：{$message}（名称：{$campusName}，字符：{$symbol}）";
                recordOperationLog($conn, $currentAdminId, '添加', $logContent, 0, $clientIP, $userAgent);
                break;
            }

            // 验证唯一性（仅正常校区不可重复）
            $checkSql = "SELECT id FROM campus_info WHERE (campusName='$campusName' OR symbol='$symbol') AND isHide=false";
            $checkRes = $conn->query($checkSql);
            if ($checkRes->num_rows > 0) {
                $message = "校区名称或校区字符已存在（正常校区不可重复）！";
                $messageType = 'error';
                // 记录添加失败日志
                $logContent = "添加校区失败：{$message}（名称：{$campusName}，字符：{$symbol}）";
                recordOperationLog($conn, $currentAdminId, '添加', $logContent, 0, $clientIP, $userAgent);
                $checkRes->free();
                break;
            }
            $checkRes->free();

            // 插入数据（isHide默认false）
            $insertSql = "INSERT INTO campus_info (campusName, symbol, address, remark) 
                          VALUES ('$campusName', '$symbol', '$address', '$remark')";
            if ($conn->query($insertSql) === TRUE) {
                $newCampusId = $conn->insert_id;
                $message = "校区添加成功！";
                // 记录添加成功日志
                $logContent = "添加校区成功（ID：{$newCampusId}，名称：{$campusName}，字符：{$symbol}，地址：{$address}）";
                recordOperationLog($conn, $currentAdminId, '添加', $logContent, 1, $clientIP, $userAgent);
            } else {
                $message = "添加失败：" . $conn->error;
                $messageType = 'error';
                // 记录添加失败日志
                $logContent = "添加校区失败：{$message}（名称：{$campusName}，字符：{$symbol}）";
                recordOperationLog($conn, $currentAdminId, '添加', $logContent, 0, $clientIP, $userAgent);
            }
            break;

        // 编辑校区
        case 'edit_campus':
            $id = intval($_POST['id']);
            $campusName = $conn->real_escape_string(trim($_POST['campusName']));
            $symbol = $conn->real_escape_string(trim($_POST['symbol']));
            $address = $conn->real_escape_string(trim($_POST['address']));
            $remark = $conn->real_escape_string(trim($_POST['remark']));

            // 获取原校区名称（用于日志）
            $getOldNameSql = "SELECT campusName FROM campus_info WHERE id = $id";
            $getOldNameRes = $conn->query($getOldNameSql);
            $oldCampusName = '未知名称';
            if ($getOldNameRes && $getOldNameRes->num_rows > 0) {
                $oldRow = $getOldNameRes->fetch_assoc();
                $oldCampusName = $oldRow['campusName'];
            }
            $getOldNameRes->free();

            // 验证必填项
            if (empty($campusName) || empty($symbol)) {
                $message = "校区名称和校区字符为必填项！";
                $messageType = 'error';
                // 记录编辑失败日志
                $logContent = "编辑校区失败：{$message}（ID：{$id}，原名称：{$oldCampusName}）";
                recordOperationLog($conn, $currentAdminId, '编辑', $logContent, 0, $clientIP, $userAgent);
                break;
            }

            // 验证唯一性
            $checkSql = "SELECT id FROM campus_info WHERE (campusName='$campusName' OR symbol='$symbol') AND id!=$id AND isHide=false";
            $checkRes = $conn->query($checkSql);
            if ($checkRes->num_rows > 0) {
                $message = "校区名称或校区字符已存在（正常校区不可重复）！";
                $messageType = 'error';
                // 记录编辑失败日志
                $logContent = "编辑校区失败：{$message}（ID：{$id}，原名称：{$oldCampusName}，新名称：{$campusName}）";
                recordOperationLog($conn, $currentAdminId, '编辑', $logContent, 0, $clientIP, $userAgent);
                $checkRes->free();
                break;
            }
            $checkRes->free();

            // 更新数据
            $updateSql = "UPDATE campus_info SET 
                          campusName='$campusName', 
                          symbol='$symbol', 
                          address='$address', 
                          remark='$remark' 
                          WHERE id=$id";
            if ($conn->query($updateSql) === TRUE) {
                $message = "校区编辑成功！";
                // 记录编辑成功日志
                $logContent = "编辑校区成功（ID：{$id}，原名称：{$oldCampusName}，新名称：{$campusName}，新字符：{$symbol}）";
                recordOperationLog($conn, $currentAdminId, '编辑', $logContent, 1, $clientIP, $userAgent);
            } else {
                $message = "编辑失败：" . $conn->error;
                $messageType = 'error';
                // 记录编辑失败日志
                $logContent = "编辑校区失败：{$message}（ID：{$id}，原名称：{$oldCampusName}，新名称：{$campusName}）";
                recordOperationLog($conn, $currentAdminId, '编辑', $logContent, 0, $clientIP, $userAgent);
            }
            break;

        // 逻辑删除校区
        case 'delete_campus':
            $id = intval($_POST['id']);
            
            // 获取被删除校区信息（用于日志）
            $getCampusSql = "SELECT campusName, symbol FROM campus_info WHERE id = $id";
            $getCampusRes = $conn->query($getCampusSql);
            $campusName = '未知名称';
            $symbol = '未知字符';
            if ($getCampusRes && $getCampusRes->num_rows > 0) {
                $campusRow = $getCampusRes->fetch_assoc();
                $campusName = $campusRow['campusName'];
                $symbol = $campusRow['symbol'];
            }
            $getCampusRes->free();

            $deleteSql = "UPDATE campus_info SET isHide=true WHERE id=$id";
            if ($conn->query($deleteSql) === TRUE) {
                $message = "校区已标记为删除！";
                // 记录删除成功日志
                $logContent = "删除校区成功（ID：{$id}，名称：{$campusName}，字符：{$symbol}）";
                recordOperationLog($conn, $currentAdminId, '删除', $logContent, 1, $clientIP, $userAgent);
            } else {
                $message = "删除失败：" . $conn->error;
                $messageType = 'error';
                // 记录删除失败日志
                $logContent = "删除校区失败：{$message}（ID：{$id}，名称：{$campusName}）";
                recordOperationLog($conn, $currentAdminId, '删除', $logContent, 0, $clientIP, $userAgent);
            }
            break;

        // 恢复已删除校区
        case 'restore_campus':
            $id = intval($_POST['id']);
            
            // 获取被恢复校区信息（用于日志）
            $getCampusSql = "SELECT campusName, symbol FROM campus_info WHERE id = $id";
            $getCampusRes = $conn->query($getCampusSql);
            $campusName = '未知名称';
            $symbol = '未知字符';
            if ($getCampusRes && $getCampusRes->num_rows > 0) {
                $campusRow = $getCampusRes->fetch_assoc();
                $campusName = $campusRow['campusName'];
                $symbol = $campusRow['symbol'];
            }
            $getCampusRes->free();

            $restoreSql = "UPDATE campus_info SET isHide=false WHERE id=$id";
            if ($conn->query($restoreSql) === TRUE) {
                $message = "校区已恢复为正常状态！";
                // 记录恢复成功日志
                $logContent = "恢复校区成功（ID：{$id}，名称：{$campusName}，字符：{$symbol}）";
                recordOperationLog($conn, $currentAdminId, '恢复', $logContent, 1, $clientIP, $userAgent);
            } else {
                $message = "恢复失败：" . $conn->error;
                $messageType = 'error';
                // 记录恢复失败日志
                $logContent = "恢复校区失败：{$message}（ID：{$id}，名称：{$campusName}）";
                recordOperationLog($conn, $currentAdminId, '恢复', $logContent, 0, $clientIP, $userAgent);
            }
            break;
    }

    // 操作后刷新页面
    echo "<script>
            alert('$message');
            window.location.href='campus_management.php" . (!empty($searchKeyword) ? "?search=" . urlencode($searchKeyword) : "") . "';
          </script>";
    $conn->close();
    exit();
}


// 处理搜索请求
if (isset($_GET['search']) && !empty(trim($_GET['search']))) {
    $searchKeyword = $conn->real_escape_string(trim($_GET['search']));
}

// 查询校区（含已删除），支持搜索
if (!empty($searchKeyword)) {
    $campusSql = "SELECT * FROM campus_info 
                  WHERE campusName LIKE '%$searchKeyword%' 
                  OR symbol LIKE '%$searchKeyword%' 
                  OR address LIKE '%$searchKeyword%'
                  ORDER BY id DESC";
} else {
    $campusSql = "SELECT * FROM campus_info ORDER BY id DESC";
}

$campusRes = $conn->query($campusSql);
if ($campusRes) {
    while ($row = $campusRes->fetch_assoc()) {
        $campuses[] = $row;
    }
    $campusRes->free();
}


// 处理编辑请求（从URL获取id）
if (isset($_GET['edit_id'])) {
    $editId = intval($_GET['edit_id']);
    $editSql = "SELECT * FROM campus_info WHERE id=$editId";
    $editRes = $conn->query($editSql);
    if ($editRes && $editRes->num_rows > 0) {
        $editCampus = $editRes->fetch_assoc();
    } else {
        echo "<script>alert('未找到指定校区'); window.location.href='campus_management.php" . (!empty($searchKeyword) ? "?search=" . urlencode($searchKeyword) : "") . "';</script>";
        $conn->close();
        exit();
    }
    $editRes->free();
}

// 关闭数据库连接
$conn->close();
?>

<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>校区管理 - 0级管理员</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    
    <!-- Tailwind配置 -->
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#165DFF',
                        secondary: '#36CFC9',
                        accent: '#722ED1',
                        danger: '#FF4D4F',
                        success: '#52C41A',
                        warning: '#FAAD14'
                    },
                }
            }
        }
    </script>
    
    <style type="text/tailwindcss">
        @layer utilities {
            .content-auto {
                content-visibility: auto;
            }
            .btn {
                @apply px-4 py-2 rounded-md transition-all duration-200 font-medium;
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
            .btn-success {
                @apply bg-success text-white hover:bg-success/90;
            }
            .deleted-row {
                @apply bg-gray-50 text-gray-500;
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
                <!-- 返回0级管理员控制台首页链接 -->
				<!-- 左侧Logo -->
                <div class="flex items-center">
					<a href="admin0_dashboard.php" class="text-primary hover:text-primary/80 flex items-center text-sm">
						<i class="fa fa-angle-left mr-1"></i>返回0级管理员控制台首页
					</a>&nbsp;&nbsp;
                    <div class="flex items-center">
                        <i class="fa fa-building-o text-primary text-2xl mr-2"></i>
                        <span class="text-xl font-bold text-gray-800">校区管理系统</span>
                    </div>
                </div>
                
                <!-- 右侧用户信息 -->
                <div class="flex items-center">
                    <div class="relative ml-3">
                        <div>
                            <button id="user-menu-button" class="flex items-center max-w-xs rounded-full text-sm focus:outline-none">
                                <img class="h-8 w-8 rounded-full object-cover" src="https://picsum.photos/id/1005/40/40" alt="管理员头像">
                                <span class="ml-2 hidden md:block text-left">
                                    <span class="block font-medium text-gray-700"><?php echo htmlspecialchars($adminInfo['adminName'] ?? '超级管理员'); ?></span>
                                    <span class="text-xs text-gray-500">0级管理员</span>
                                </span>
                                <i class="fa fa-chevron-down ml-1 text-xs text-gray-500"></i>
                            </button>
                        </div>
                        
                        <!-- 用户菜单 -->
                        <div id="user-menu" class="hidden origin-top-right absolute right-0 mt-2 w-48 rounded-md shadow-lg bg-white ring-1 ring-black ring-opacity-5 py-1 z-50">
                            <a href="#" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                <i class="fa fa-user mr-2"></i>个人资料
                            </a>
                            <a href="#" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                <i class="fa fa-cog mr-2"></i>账户设置
                            </a>
                            <div class="border-t border-gray-100 my-1"></div>
                            <a href="../logout.php" class="block px-4 py-2 text-sm text-danger hover:bg-gray-100">
                                <i class="fa fa-sign-out mr-2"></i>退出登录
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </header>

    <!-- 主内容区 -->
    <main class="flex-1 p-4 sm:p-6 pt-20">
        <!-- 页面标题 -->
        <div class="mb-6">
            <h1 class="text-[clamp(1.5rem,3vw,2rem)] font-bold text-gray-800">校区管理</h1>
            <p class="text-gray-500 mt-1">管理所有校区信息，包括添加、编辑和恢复操作</p>
        </div>
        
        <!-- 消息提示 -->
        <?php if (isset($message) && $message): ?>
        <div class="bg-<?php echo $messageType == 'success' ? 'green' : 'red'; ?>-50 border border-<?php echo $messageType == 'success' ? 'green' : 'red'; ?>-200 text-<?php echo $messageType == 'success' ? 'green' : 'red'; ?>-700 px-4 py-3 rounded mb-6 flex items-center">
            <i class="fa fa-<?php echo $messageType == 'success' ? 'check-circle' : 'exclamation-circle'; ?> mr-2"></i>
            <span><?php echo $message; ?></span>
        </div>
        <?php endif; ?>
        
        <!-- 功能区：返回+搜索+添加 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 mb-6">
            <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                <!-- 左侧：返回链接 + 搜索框 -->
                <div class="flex items-center space-x-4 flex-1 min-w-[300px]">
                    <!-- 搜索框 -->
                    <form method="get" class="flex items-center w-full max-w-md">
                        <input type="text" name="search" placeholder="搜索校区名称、字符或地址..." 
                               value="<?php echo htmlspecialchars($searchKeyword); ?>"
                               class="flex-1 px-4 py-2 border border-gray-300 rounded-l-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                        <!-- 搜索按钮 -->
                        <button type="submit" class="bg-primary text-white px-4 py-2 rounded-r-md hover:bg-primary/90 transition-colors">
                            <i class="fa fa-search mr-1"></i> 搜索
                        </button>
                        <!-- 清除按钮（有搜索内容时显示） -->
                        <?php if (!empty($searchKeyword)): ?>
                        <a href="campus_management.php" class="ml-2 bg-gray-200 text-gray-700 px-3 py-2 rounded-md hover:bg-gray-300 transition-colors">
                            <i class="fa fa-times"></i>
                        </a>
                        <?php endif; ?>
                    </form>
                </div>
                
                <!-- 右侧：添加按钮 -->
                <button id="addModalBtn" class="btn btn-primary self-end md:self-auto">
                    <i class="fa fa-plus mr-1"></i> 添加校区
                </button>
            </div>
        </div>
        
        <!-- 校区列表表格 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">ID</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">校区名称</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">校区字符</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">校区地址</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">状态</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">备注</th>
                            <th scope="col" class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($campuses)): ?>
                        <tr>
                            <td colspan="7" class="px-6 py-10 text-center text-gray-500">
                                <?php echo empty($search) ? '暂无校区数据' : '没有找到匹配的校区'; ?>
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($campuses as $campus): ?>
                        <tr class="<?php echo $campus['isHide'] ? 'deleted-row' : 'hover:bg-gray-50 transition-colors'; ?>">
                            <!-- ID -->
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500"><?php echo $campus['id']; ?></td>
                            <!-- 校区名称 -->
                            <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900"><?php echo htmlspecialchars($campus['campusName']); ?></td>
                            <!-- 校区字符 -->
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-800"><?php echo htmlspecialchars($campus['symbol']); ?></td>
                            <!-- 校区地址 -->
                            <td class="px-6 py-4 text-sm text-gray-800 max-w-xs truncate"><?php echo htmlspecialchars($campus['address'] ?? '未填写'); ?></td>
                            <!-- 状态 -->
                            <td class="px-6 py-4 whitespace-nowrap">
                                <?php if ($campus['isHide']): ?>
                                    <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-gray-100 text-gray-800">已删除</span>
                                <?php else: ?>
                                    <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-success/20 text-success">正常</span>
                                <?php endif; ?>
                            </td>
                            <!-- 备注 -->
                            <td class="px-6 py-4 text-sm text-gray-800 max-w-xs truncate"><?php echo htmlspecialchars($campus['remark'] ?? '无'); ?></td>
                            <!-- 操作 -->
                            <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                <?php if (!$campus['isHide']): ?>
                                    <!-- 编辑按钮 -->
                                    <button class="editBtn text-primary hover:text-primary/80 mr-3" 
                                            data-id="<?php echo $campus['id']; ?>"
                                            data-name="<?php echo htmlspecialchars($campus['campusName']); ?>"
                                            data-symbol="<?php echo htmlspecialchars($campus['symbol']); ?>"
                                            data-address="<?php echo htmlspecialchars($campus['address'] ?? ''); ?>"
                                            data-remark="<?php echo htmlspecialchars($campus['remark'] ?? ''); ?>">
                                        <i class="fa fa-pencil mr-1"></i> 编辑
                                    </button>
                                    <!-- 删除按钮 -->
                                    <form action="campus_management.php<?php echo (!empty($searchKeyword) ? "?search=" . urlencode($searchKeyword) : ""); ?>" method="post" class="inline-block">
                                        <input type="hidden" name="action" value="delete_campus">
                                        <input type="hidden" name="id" value="<?php echo $campus['id']; ?>">
                                        <button type="submit" class="text-danger hover:text-danger/80" 
                                                onclick="return confirm('确定将此校区标记为删除？可通过恢复按钮恢复')">
                                            <i class="fa fa-trash mr-1"></i> 删除
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <!-- 恢复按钮 -->
                                    <form action="campus_management.php<?php echo (!empty($searchKeyword) ? "?search=" . urlencode($searchKeyword) : ""); ?>" method="post" class="inline-block">
                                        <input type="hidden" name="action" value="restore_campus">
                                        <input type="hidden" name="id" value="<?php echo $campus['id']; ?>">
                                        <button type="submit" class="text-success hover:text-success/80"
                                                onclick="return confirm('确定恢复此校区为正常状态？')">
                                            <i class="fa fa-undo mr-1"></i> 恢复
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>

    <!-- 添加校区弹窗 -->
    <div id="addModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="absolute inset-0 bg-gray-900 bg-opacity-50 modal-backdrop"></div>
        <div class="relative bg-white rounded-lg max-w-2xl w-full mx-4 shadow-xl modal-content">
            <div class="p-6">
                <div class="flex justify-between items-center mb-4">
                    <h3 class="text-lg font-medium text-gray-800">添加新校区</h3>
                    <button id="closeAddModal" class="text-gray-400 hover:text-gray-500">
                        <i class="fa fa-times"></i>
                    </button>
                </div>
                
                <form action="campus_management.php<?php echo (!empty($searchKeyword) ? "?search=" . urlencode($searchKeyword) : ""); ?>" method="post">
                    <input type="hidden" name="action" value="add_campus">
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="addCampusName" class="block text-sm font-medium text-gray-700 mb-1">
                                校区名称 <span class="text-danger">*</span>
                            </label>
                            <input type="text" id="addCampusName" name="campusName" required
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                   placeholder="例如：北京海淀校区">
                        </div>
                        <div>
                            <label for="addSymbol" class="block text-sm font-medium text-gray-700 mb-1">
                                校区字符 <span class="text-danger">*</span>
                            </label>
                            <input type="text" id="addSymbol" name="symbol" required
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                   placeholder="例如：HD（2-4个字符）">
                        </div>
                    </div>
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="addAddress" class="block text-sm font-medium text-gray-700 mb-1">
                                校区地址
                            </label>
                            <input type="text" id="addAddress" name="address"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                   placeholder="例如：北京市海淀区中关村大街1号">
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1 invisible">占位</label>
                            <div class="h-10"></div>
                        </div>
                    </div>
                    
                    <div class="mb-6">
                        <label for="addRemark" class="block text-sm font-medium text-gray-700 mb-1">
                            备注
                        </label>
                        <textarea id="addRemark" name="remark" rows="3"
                                  class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                  placeholder="可选，填写校区特色或其他说明"></textarea>
                    </div>
                    
                    <div class="flex justify-end space-x-3">
                        <button type="button" id="cancelAddModal" class="btn btn-secondary">取消</button>
                        <button type="submit" class="btn btn-primary">添加校区</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- 编辑校区弹窗 -->
    <div id="editModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="absolute inset-0 bg-gray-900 bg-opacity-50 modal-backdrop"></div>
        <div class="relative bg-white rounded-lg max-w-2xl w-full mx-4 shadow-xl modal-content">
            <div class="p-6">
                <div class="flex justify-between items-center mb-4">
                    <h3 class="text-lg font-medium text-gray-800">编辑校区</h3>
                    <button id="closeEditModal" class="text-gray-400 hover:text-gray-500">
                        <i class="fa fa-times"></i>
                    </button>
                </div>
                
                <form action="campus_management.php<?php echo (!empty($searchKeyword) ? "?search=" . urlencode($searchKeyword) : ""); ?>" method="post">
                    <input type="hidden" name="action" value="edit_campus">
                    <input type="hidden" id="editId" name="id" value="">
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="editCampusName" class="block text-sm font-medium text-gray-700 mb-1">
                                校区名称 <span class="text-danger">*</span>
                            </label>
                            <input type="text" id="editCampusName" name="campusName" required
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                   placeholder="例如：北京海淀校区">
                        </div>
                        <div>
                            <label for="editSymbol" class="block text-sm font-medium text-gray-700 mb-1">
                                校区字符 <span class="text-danger">*</span>
                            </label>
                            <input type="text" id="editSymbol" name="symbol" required
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                   placeholder="例如：HD（2-4个字符）">
                        </div>
                    </div>
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="editAddress" class="block text-sm font-medium text-gray-700 mb-1">
                                校区地址
                            </label>
                            <input type="text" id="editAddress" name="address"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                   placeholder="例如：北京市海淀区中关村大街1号">
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1 invisible">占位</label>
                            <div class="h-10"></div>
                        </div>
                    </div>
                    
                    <div class="mb-6">
                        <label for="editRemark" class="block text-sm font-medium text-gray-700 mb-1">
                            备注
                        </label>
                        <textarea id="editRemark" name="remark" rows="3"
                                  class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                  placeholder="可选，填写校区特色或其他说明"></textarea>
                    </div>
                    
                    <div class="flex justify-end space-x-3">
                        <button type="button" id="cancelEditModal" class="btn btn-secondary">取消</button>
                        <button type="submit" class="btn btn-primary">保存修改</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        // DOM元素
        const userMenuButton = document.getElementById('user-menu-button');
        const userMenu = document.getElementById('user-menu');
        const addModalBtn = document.getElementById('addModalBtn');
        const addModal = document.getElementById('addModal');
        const closeAddModal = document.getElementById('closeAddModal');
        const cancelAddModal = document.getElementById('cancelAddModal');
        const editModal = document.getElementById('editModal');
        const closeEditModal = document.getElementById('closeEditModal');
        const cancelEditModal = document.getElementById('cancelEditModal');
        const editBtns = document.querySelectorAll('.editBtn');

        // 用户菜单切换
        function toggleUserMenu() {
            userMenu.classList.toggle('hidden');
        }

        // 弹窗控制函数
        function showAddModal() {
            addModal.classList.remove('hidden');
            addModal.classList.add('flex');
            document.body.classList.add('overflow-hidden');
            // 清空表单
            document.getElementById('addCampusName').value = '';
            document.getElementById('addSymbol').value = '';
            document.getElementById('addAddress').value = '';
            document.getElementById('addRemark').value = '';
        }

        function hideAddModal() {
            addModal.classList.add('hidden');
            addModal.classList.remove('flex');
            document.body.classList.remove('overflow-hidden');
        }

        function showEditModal(campusData) {
            document.getElementById('editId').value = campusData.id;
            document.getElementById('editCampusName').value = campusData.name;
            document.getElementById('editSymbol').value = campusData.symbol;
            document.getElementById('editAddress').value = campusData.address || '';
            document.getElementById('editRemark').value = campusData.remark || '';
            
            editModal.classList.remove('hidden');
            editModal.classList.add('flex');
            document.body.classList.add('overflow-hidden');
        }

        function hideEditModal() {
            editModal.classList.add('hidden');
            editModal.classList.remove('flex');
            document.body.classList.remove('overflow-hidden');
        }

        // 事件监听
        userMenuButton.addEventListener('click', toggleUserMenu);

        // 点击外部关闭用户菜单
        document.addEventListener('click', e => {
            if (!userMenuButton.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
        });

        // 添加弹窗事件
        addModalBtn.addEventListener('click', showAddModal);
        closeAddModal.addEventListener('click', hideAddModal);
        cancelAddModal.addEventListener('click', hideAddModal);

        // 编辑弹窗事件
        closeEditModal.addEventListener('click', hideEditModal);
        cancelEditModal.addEventListener('click', hideEditModal);

        // 编辑按钮点击事件
        editBtns.forEach(button => {
            button.addEventListener('click', () => {
                const campusData = {
                    id: button.getAttribute('data-id'),
                    name: button.getAttribute('data-name'),
                    symbol: button.getAttribute('data-symbol'),
                    address: button.getAttribute('data-address'),
                    remark: button.getAttribute('data-remark')
                };
                showEditModal(campusData);
            });
        });

        // 页面加载时自动打开编辑弹窗
        <?php if ($editCampus): ?>
            showEditModal({
                id: '<?php echo $editCampus['id']; ?>',
                name: '<?php echo htmlspecialchars($editCampus['campusName']); ?>',
                symbol: '<?php echo htmlspecialchars($editCampus['symbol']); ?>',
                address: '<?php echo htmlspecialchars($editCampus['address'] ?? ''); ?>',
                remark: '<?php echo htmlspecialchars($editCampus['remark'] ?? ''); ?>'
            });
        <?php endif; ?>

        // 搜索框回车键提交
        document.querySelector('input[name="search"]').addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                this.form.submit();
            }
        });
    </script>
	<?php include '../public/copyright.php'; ?>
</body>
</html>
    