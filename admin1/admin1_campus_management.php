<?php
session_start();

// 新增1：获取客户端IP地址（处理代理场景，与管理员管理保持一致）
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

// 1. 权限验证 - 仅1级管理员可访问（原代码0级修正为1级，与业务逻辑一致）
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../login.php"); // 根目录登录页
    exit();
}

$adminInfo = $_SESSION['admin_info'];
$currentAdminId = $adminInfo['id']; // 新增2：当前操作人ID（用于日志）
$clientIP = getClientIP(); // 新增3：客户端IP（用于日志）
$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '未知设备'; // 新增4：设备信息（用于日志）

if ($adminInfo['adminType'] != 1) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../login.php';</script>";
    exit();
}

// 2. 引入根目录的数据库连接文件
include '../db_connection.php';

// 新增5：日志记录通用函数（与管理员管理逻辑一致，支持预处理防注入）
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

// 3. 初始化变量
$message = '';
$messageType = 'success'; // success/error
$campuses = []; // 校区列表数据（含已删除）
$editCampus = null; // 待编辑的校区数据
$searchKeyword = ''; // 搜索关键词


// 4. 处理表单提交（添加/编辑/删除/恢复）
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['action'])) {
    $action = $_POST['action'];
    $conn->set_charset("utf8"); // 确保字符集正确

    switch ($action) {
        // 4.1 添加校区
        case 'add_campus':
            $campusName = $conn->real_escape_string(trim($_POST['campusName']));
            $symbol = $conn->real_escape_string(trim($_POST['symbol']));
            $address = $conn->real_escape_string(trim($_POST['address']));
            $remark = $conn->real_escape_string(trim($_POST['remark']));

            // 验证必填项
            if (empty($campusName) || empty($symbol)) {
                $message = "校区名称和校区字符为必填项！";
                $messageType = 'error';
                // 新增：记录添加失败日志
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
                // 新增：记录添加失败日志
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
                $newCampusId = $conn->insert_id; // 新增：获取新校区ID（用于日志）
                $message = "校区添加成功！";
                // 新增：记录添加成功日志
                $logContent = "添加校区成功（ID：{$newCampusId}，名称：{$campusName}，字符：{$symbol}，地址：{$address}）";
                recordOperationLog($conn, $currentAdminId, '添加', $logContent, 1, $clientIP, $userAgent);
            } else {
                $message = "添加失败：" . $conn->error;
                $messageType = 'error';
                // 新增：记录添加失败日志
                $logContent = "添加校区失败：{$message}（名称：{$campusName}，字符：{$symbol}）";
                recordOperationLog($conn, $currentAdminId, '添加', $logContent, 0, $clientIP, $userAgent);
            }
            break;

        // 4.2 编辑校区
        case 'edit_campus':
            $id = intval($_POST['id']); // ID转整数防注入
            $campusName = $conn->real_escape_string(trim($_POST['campusName']));
            $symbol = $conn->real_escape_string(trim($_POST['symbol']));
            $address = $conn->real_escape_string(trim($_POST['address']));
            $remark = $conn->real_escape_string(trim($_POST['remark']));

            // 新增：先获取原校区名称（用于日志内容完整性）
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
                // 新增：记录编辑失败日志
                $logContent = "编辑校区失败：{$message}（ID：{$id}，原名称：{$oldCampusName}）";
                recordOperationLog($conn, $currentAdminId, '编辑', $logContent, 0, $clientIP, $userAgent);
                break;
            }

            // 验证唯一性（排除当前编辑的校区，仅正常校区）
            $checkSql = "SELECT id FROM campus_info WHERE (campusName='$campusName' OR symbol='$symbol') AND id!=$id AND isHide=false";
            $checkRes = $conn->query($checkSql);
            if ($checkRes->num_rows > 0) {
                $message = "校区名称或校区字符已存在（正常校区不可重复）！";
                $messageType = 'error';
                // 新增：记录编辑失败日志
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
                // 新增：记录编辑成功日志（含关键修改项）
                $logContent = "编辑校区成功（ID：{$id}，原名称：{$oldCampusName}，新名称：{$campusName}，新字符：{$symbol}，新地址：{$address}）";
                recordOperationLog($conn, $currentAdminId, '编辑', $logContent, 1, $clientIP, $userAgent);
            } else {
                $message = "编辑失败：" . $conn->error;
                $messageType = 'error';
                // 新增：记录编辑失败日志
                $logContent = "编辑校区失败：{$message}（ID：{$id}，原名称：{$oldCampusName}，新名称：{$campusName}）";
                recordOperationLog($conn, $currentAdminId, '编辑', $logContent, 0, $clientIP, $userAgent);
            }
            break;

        // 4.3 逻辑删除校区（isHide=true）
        case 'delete_campus':
            $id = intval($_POST['id']);
            
            // 新增：先获取被删除校区的名称和字符（用于日志）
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
                // 新增：记录删除成功日志
                $logContent = "删除校区成功（ID：{$id}，名称：{$campusName}，字符：{$symbol}）";
                recordOperationLog($conn, $currentAdminId, '删除', $logContent, 1, $clientIP, $userAgent);
            } else {
                $message = "删除失败：" . $conn->error;
                $messageType = 'error';
                // 新增：记录删除失败日志
                $logContent = "删除校区失败：{$message}（ID：{$id}，名称：{$campusName}）";
                recordOperationLog($conn, $currentAdminId, '删除', $logContent, 0, $clientIP, $userAgent);
            }
            break;

        // 4.4 恢复已删除校区（isHide=false）
        case 'restore_campus':
            $id = intval($_POST['id']);
            
            // 新增：先获取被恢复校区的名称和字符（用于日志）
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
                // 新增：记录恢复成功日志
                $logContent = "恢复校区成功（ID：{$id}，名称：{$campusName}，字符：{$symbol}）";
                recordOperationLog($conn, $currentAdminId, '恢复', $logContent, 1, $clientIP, $userAgent);
            } else {
                $message = "恢复失败：" . $conn->error;
                $messageType = 'error';
                // 新增：记录恢复失败日志
                $logContent = "恢复校区失败：{$message}（ID：{$id}，名称：{$campusName}）";
                recordOperationLog($conn, $currentAdminId, '恢复', $logContent, 0, $clientIP, $userAgent);
            }
            break;
    }

    // 操作后刷新页面，避免重复提交（修正路径为admin1_campus_management.php）
    echo "<script>
            alert('$message');
            window.location.href='admin1_campus_management.php" . (!empty($searchKeyword) ? "?search=" . urlencode($searchKeyword) : "") . "';
          </script>";
    $conn->close(); // 调整：移至跳转前关闭连接（确保日志已写入）
    exit();
}


// 5. 处理搜索请求
if (isset($_GET['search']) && !empty(trim($_GET['search']))) {
    $searchKeyword = $conn->real_escape_string(trim($_GET['search']));
}

// 6. 查询校区（含已删除），支持搜索，按ID倒序排列
if (!empty($searchKeyword)) {
    // 搜索功能：匹配校区名称、校区字符或地址
    $campusSql = "SELECT * FROM campus_info 
                  WHERE campusName LIKE '%$searchKeyword%' 
                  OR symbol LIKE '%$searchKeyword%' 
                  OR address LIKE '%$searchKeyword%'
                  ORDER BY id DESC";
} else {
    // 无搜索时显示所有校区
    $campusSql = "SELECT * FROM campus_info ORDER BY id DESC";
}

$campusRes = $conn->query($campusSql);
if ($campusRes) {
    while ($row = $campusRes->fetch_assoc()) {
        $campuses[] = $row;
    }
    $campusRes->free(); // 释放结果集
}


// 7. 处理编辑请求（从URL获取id）
if (isset($_GET['edit_id'])) {
    $editId = intval($_GET['edit_id']);
    $editSql = "SELECT * FROM campus_info WHERE id=$editId";
    $editRes = $conn->query($editSql);
    if ($editRes && $editRes->num_rows > 0) {
        $editCampus = $editRes->fetch_assoc();
    } else {
        // 修正跳转路径为admin1_campus_management.php
        echo "<script>alert('未找到指定校区'); window.location.href='admin1_campus_management.php" . (!empty($searchKeyword) ? "?search=" . urlencode($searchKeyword) : "") . "';</script>";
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
    <title>校区管理 - 1级管理员</title>
    <script src="https://cdn.tailwindcss.com"></script>
	<link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    <!-- Tailwind配置：自定义颜色 -->
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#165DFF',
                        success: '#52C41A',
                        danger: '#FF4D4F',
                        warning: '#FAAD14',
                        gray: {
                            100: '#F5F5F5',
                            200: '#E5E5E5',
                            300: '#D4D4D4',
                            500: '#9CA3AF',
                            700: '#4B5563',
                            800: '#1F2937'
                        }
                    }
                }
            }
        }
    </script>
    <!-- 自定义工具类：添加弹窗核心样式 + 保留原有必要样式 -->
    <style type="text/tailwindcss">
        @layer utilities {
            /* 弹窗核心样式（按规则统一） */
            .modal-backdrop {
                z-index: 9998 !important; /* 背景层：遮挡底层，低于内容层 */
            }
            .modal-content {
                z-index: 9999 !important; /* 内容层：最顶层，不被遮挡 */
                position: fixed !important; /* 固定定位，不随滚动偏移 */
                top: 50% !important;
                left: 50% !important;
                transform: translate(-50%, -50%) !important; /* 精准居中 */
                margin: 0 !important; /* 清除默认边距 */
                max-height: 90vh !important; /* 限制最大高度，避免超出屏幕 */
                overflow-y: auto !important; /* 内容溢出时内部滚动 */
                box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05); /* 统一阴影 */
            }
            /* 原有保留样式 */
            .table-hover {
                @apply transition-colors hover:bg-gray-100;
            }
            .deleted-row {
                @apply bg-gray-50 text-gray-500; /* 已删除校区行样式 */
            }
            .btn {
                @apply px-4 py-2 rounded transition-colors font-medium;
            }
            .btn-primary {
                @apply bg-primary text-white hover:bg-primary/90;
            }
            .btn-secondary {
                @apply bg-gray-200 text-gray-800 hover:bg-gray-300;
            }
        }
    </style>
</head>
<body class="bg-gray-100 font-sans text-gray-800 min-h-screen">
    <!-- 页面头部 -->
    <header class="bg-white shadow-sm sticky top-0 z-20">
        <div class="container mx-auto px-4 py-4 flex justify-between items-center">
            <div class="flex items-center space-x-2">
				<a href="admin1_dashboard.php" class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                </a>
				<!-- 校区图标 -->
                <svg class="w-6 h-6 text-primary" fill="currentColor" viewBox="0 0 24 24">
                    <path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm-1 6h2v2h-2V7zm0-4h2v2h-2V3z"/>
                </svg>
                <h1 class="text-xl font-bold">校区管理系统</h1>
            </div>
            <!-- 管理员信息与退出 -->
            <div class="flex items-center space-x-4">
                <span class="text-sm text-gray-700">欢迎，<?php echo htmlspecialchars($adminInfo['adminName'] ?? '超级管理员'); ?></span>
                <a href="../logout.php" class="text-sm text-danger hover:underline" onclick="return confirm('确定退出登录？')">
                    退出登录
                </a>
            </div>
        </div>
    </header>

    <!-- 主内容区 -->
    <main class="container mx-auto px-4 py-6">
        <!-- 操作栏：返回链接 + 搜索框 + 添加按钮 -->
        <div class="flex flex-wrap justify-between items-center mb-6 gap-4">
            <div class="flex items-center space-x-4 flex-1 min-w-[300px]">             
                <!-- 搜索框：保持原有功能 -->
                <form action="admin1_campus_management.php" method="get" class="flex items-center w-full max-w-md">
                    <input type="text" name="search" 
                           placeholder="搜索校区名称、字符或地址..." 
                           value="<?php echo htmlspecialchars($searchKeyword); ?>"
                           class="flex-1 px-4 py-2 border border-gray-300 rounded-l-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                    <button type="submit" class="bg-primary text-white px-4 py-2 rounded-r-md hover:bg-primary/90 transition-colors">
                        <svg class="w-4 h-4 inline-block mr-1" fill="currentColor" viewBox="0 0 24 24">
                            <path d="M15.5 14h-.79l-.28-.27C15.41 12.59 16 11.11 16 9.5 16 5.91 13.09 3 9.5 3S3 5.91 3 9.5 5.91 16 9.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19l-4.99-5zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z"/>
                        </svg>
                        搜索
                    </button>
                    <?php if (!empty($searchKeyword)): ?>
                        <a href="admin1_campus_management.php" class="ml-2 bg-gray-200 text-gray-700 px-3 py-2 rounded-md hover:bg-gray-300 transition-colors">
                            <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12 19 6.41z"/>
                            </svg>
                        </a>
                    <?php endif; ?>
                </form>
            </div>
            
            <!-- 添加校区按钮（打开弹窗） -->
            <button id="addModalBtn" class="btn btn-primary">
                <svg class="w-4 h-4 inline-block mr-1" fill="currentColor" viewBox="0 0 24 24">
                    <path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/>
                </svg>
                添加校区
            </button>
        </div>

        <!-- 搜索结果提示（保留原功能） -->
        <?php if (!empty($searchKeyword)): ?>
            <div class="bg-white p-3 rounded-md mb-6 flex justify-between items-center">
                <div class="text-sm text-gray-700">
                    搜索关键词: <span class="font-medium text-primary"><?php echo htmlspecialchars($searchKeyword); ?></span>，
                    找到 <span class="font-medium"><?php echo count($campuses); ?></span> 个结果
                </div>
                <a href="admin1_campus_management.php" class="text-sm text-primary hover:underline">
                    清除搜索
                </a>
            </div>
        <?php endif; ?>

        <!-- 校区列表表格（显示所有校区） -->
        <div class="bg-white rounded-lg shadow-sm overflow-hidden mb-6">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-100">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">ID</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">校区名称</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">校区字符</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">校区地址</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">状态</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">备注</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">操作</th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-gray-200">
                    <?php if (empty($campuses)): ?>
                        <!-- 无数据时显示 -->
                        <tr>
                            <td colspan="7" class="px-6 py-8 text-center text-gray-500">
                                <?php if (!empty($searchKeyword)): ?>
                                    没有找到匹配"<?php echo htmlspecialchars($searchKeyword); ?>"的校区
                                <?php else: ?>
                                    暂无校区数据（点击"添加校区"创建第一个校区）
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($campuses as $campus): ?>
                            <!-- 已删除校区添加特殊样式（灰色背景+灰色文字） -->
                            <tr class="<?php echo $campus['isHide'] ? 'deleted-row' : ''; ?> table-hover">
                                <!-- ID -->
                                <td class="px-6 py-4 whitespace-nowrap text-sm">
                                    <?php echo htmlspecialchars($campus['id']); ?>
                                </td>
                                <!-- 校区名称 -->
                                <td class="px-6 py-4 whitespace-nowrap text-sm">
                                    <?php echo htmlspecialchars($campus['campusName']); ?>
                                </td>
                                <!-- 校区字符 -->
                                <td class="px-6 py-4 whitespace-nowrap text-sm">
                                    <?php echo htmlspecialchars($campus['symbol']); ?>
                                </td>
                                <!-- 校区地址 -->
                                <td class="px-6 py-4 text-sm max-w-xs truncate">
                                    <?php echo htmlspecialchars($campus['address'] ?? '未填写'); ?>
                                </td>
                                <!-- 状态（明确标注正常/已删除） -->
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <?php if ($campus['isHide']): ?>
                                        <span class="px-2 py-1 text-xs bg-gray-200 text-gray-700 rounded-full">已删除</span>
                                    <?php else: ?>
                                        <span class="px-2 py-1 text-xs bg-success/20 text-success rounded-full">正常</span>
                                    <?php endif; ?>
                                </td>
                                <!-- 备注 -->
                                <td class="px-6 py-4 text-sm max-w-xs truncate">
                                    <?php echo htmlspecialchars($campus['remark'] ?? '无'); ?>
                                </td>
                                <!-- 操作按钮（按状态区分） -->
                                <td class="px-6 py-4 whitespace-nowrap text-sm">
                                    <?php if (!$campus['isHide']): ?>
                                        <!-- 正常校区：编辑 + 删除 -->
                                        <button class="editBtn text-primary hover:underline mr-3" 
                                                data-id="<?php echo $campus['id']; ?>"
                                                data-name="<?php echo htmlspecialchars($campus['campusName']); ?>"
                                                data-symbol="<?php echo htmlspecialchars($campus['symbol']); ?>"
                                                data-address="<?php echo htmlspecialchars($campus['address'] ?? ''); ?>"
                                                data-remark="<?php echo htmlspecialchars($campus['remark'] ?? ''); ?>">
                                            编辑
                                        </button>
                                        <!-- 修正表单action路径为admin1_campus_management.php -->
                                        <form action="admin1_campus_management.php<?php echo (!empty($searchKeyword) ? "?search=" . urlencode($searchKeyword) : ""); ?>" method="post" class="inline-block">
                                            <input type="hidden" name="action" value="delete_campus">
                                            <input type="hidden" name="id" value="<?php echo $campus['id']; ?>">
                                            <button type="submit" class="text-danger hover:underline" 
                                                    onclick="return confirm('确定将此校区标记为删除？可通过恢复按钮恢复')">
                                                删除
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <!-- 已删除校区：仅显示恢复按钮 -->
                                        <!-- 修正表单action路径为admin1_campus_management.php -->
                                        <form action="admin1_campus_management.php<?php echo (!empty($searchKeyword) ? "?search=" . urlencode($searchKeyword) : ""); ?>" method="post" class="inline-block">
                                            <input type="hidden" name="action" value="restore_campus">
                                            <input type="hidden" name="id" value="<?php echo $campus['id']; ?>">
                                            <button type="submit" class="text-warning hover:underline"
                                                    onclick="return confirm('确定恢复此校区为正常状态？')">
                                                恢复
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
    </main>

    <!-- 1. 添加校区弹窗（按规则修改：背景层+内容层分离） -->
    <div id="addModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层：独立div，仅负责遮罩 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层：独立div，承载表单内容 -->
        <div class="relative bg-white rounded-lg w-full max-w-md mx-4 modal-content">
            <!-- 弹窗头部 -->
            <div class="px-6 py-4 border-b border-gray-200 flex justify-between items-center">
                <h3 class="text-lg font-semibold">添加新校区</h3>
                <button id="closeAddModal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times text-base"></i>
                </button>
            </div>
            <!-- 弹窗表单（修正action路径） -->
            <form action="admin1_campus_management.php<?php echo (!empty($searchKeyword) ? "?search=" . urlencode($searchKeyword) : ""); ?>" method="post" class="px-6 py-4">
                <input type="hidden" name="action" value="add_campus">
                
                <!-- 校区名称（必填） -->
                <div class="mb-4">
                    <label for="addCampusName" class="block text-sm font-medium text-gray-700 mb-1">
                        校区名称 <span class="text-danger">*</span>
                    </label>
                    <input type="text" id="addCampusName" name="campusName" 
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                           placeholder="例如：北京海淀校区" required>
                </div>

                <!-- 校区字符（必填，唯一） -->
                <div class="mb-4">
                    <label for="addSymbol" class="block text-sm font-medium text-gray-700 mb-1">
                        校区字符 <span class="text-danger">*</span>
                        <span class="text-xs text-gray-500 ml-1">（例如：HD，用于标识，正常校区不可重复）</span>
                    </label>
                    <input type="text" id="addSymbol" name="symbol" 
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                           placeholder="建议2-4个字符" required>
                </div>

                <!-- 校区地址 -->
                <div class="mb-4">
                    <label for="addAddress" class="block text-sm font-medium text-gray-700 mb-1">
                        校区地址
                    </label>
                    <input type="text" id="addAddress" name="address" 
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                           placeholder="例如：北京市海淀区中关村大街1号">
                </div>

                <!-- 备注 -->
                <div class="mb-6">
                    <label for="addRemark" class="block text-sm font-medium text-gray-700 mb-1">
                        备注
                    </label>
                    <textarea id="addRemark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                              placeholder="可选，填写校区特色或其他说明"></textarea>
                </div>

                <!-- 提交/取消按钮（按规则统一按钮样式） -->
                <div class="flex justify-end space-x-3">
                    <button type="button" id="cancelAddModal" class="btn btn-secondary">
                        取消
                    </button>
                    <button type="submit" class="btn btn-primary">
                        确认添加
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- 2. 编辑校区弹窗（按规则修改：背景层+内容层分离） -->
    <div id="editModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层：独立div，仅负责遮罩 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层：独立div，承载表单内容 -->
        <div class="relative bg-white rounded-lg w-full max-w-md mx-4 modal-content">
            <!-- 弹窗头部 -->
            <div class="px-6 py-4 border-b border-gray-200 flex justify-between items-center">
                <h3 class="text-lg font-semibold">编辑校区</h3>
                <button id="closeEditModal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times text-base"></i>
                </button>
            </div>
            <!-- 弹窗表单（修正action路径） -->
            <form action="admin1_campus_management.php<?php echo (!empty($searchKeyword) ? "?search=" . urlencode($searchKeyword) : ""); ?>" method="post" class="px-6 py-4">
                <input type="hidden" name="action" value="edit_campus">
                <input type="hidden" id="editId" name="id"> <!-- 存储校区ID -->
                
                <!-- 校区名称（必填） -->
                <div class="mb-4">
                    <label for="editCampusName" class="block text-sm font-medium text-gray-700 mb-1">
                        校区名称 <span class="text-danger">*</span>
                    </label>
                    <input type="text" id="editCampusName" name="campusName" 
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                           placeholder="例如：北京海淀校区" required>
                </div>

                <!-- 校区字符（必填，唯一） -->
                <div class="mb-4">
                    <label for="editSymbol" class="block text-sm font-medium text-gray-700 mb-1">
                        校区字符 <span class="text-danger">*</span>
                        <span class="text-xs text-gray-500 ml-1">（例如：HD，用于标识，正常校区不可重复）</span>
                    </label>
                    <input type="text" id="editSymbol" name="symbol" 
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                           placeholder="建议2-4个字符" required>
                </div>

                <!-- 校区地址 -->
                <div class="mb-4">
                    <label for="editAddress" class="block text-sm font-medium text-gray-700 mb-1">
                        校区地址
                    </label>
                    <input type="text" id="editAddress" name="address" 
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                           placeholder="例如：北京市海淀区中关村大街1号">
                </div>

                <!-- 备注 -->
                <div class="mb-6">
                    <label for="editRemark" class="block text-sm font-medium text-gray-700 mb-1">
                        备注
                    </label>
                    <textarea id="editRemark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                              placeholder="可选，填写校区特色或其他说明"></textarea>
                </div>

                <!-- 提交/取消按钮（按规则统一按钮样式） -->
                <div class="flex justify-end space-x-3">
                    <button type="button" id="cancelEditModal" class="btn btn-secondary">
                        取消
                    </button>
                    <button type="submit" class="btn btn-primary">
                        确认更新
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- JS：按规则优化弹窗交互（仅支持×、取消、ESC关闭，禁止背景点击关闭） -->
    <script>
        // 1. 核心DOM元素获取
        // 添加弹窗
        const addModal = document.getElementById('addModal');
        const addModalBtn = document.getElementById('addModalBtn');
        const closeAddModal = document.getElementById('closeAddModal');
        const cancelAddModal = document.getElementById('cancelAddModal');
        // 编辑弹窗
        const editModal = document.getElementById('editModal');
        const closeEditModal = document.getElementById('closeEditModal');
        const cancelEditModal = document.getElementById('cancelEditModal');
        const editBtns = document.querySelectorAll('.editBtn');
        // 页面body（控制滚动）
        const body = document.body;

        // 2. 通用弹窗控制函数（按规则统一）
        /**
         * 显示弹窗
         * @param {HTMLElement} modal - 弹窗容器元素
         */
        function showModal(modal) {
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            body.classList.add('overflow-hidden'); // 禁止页面滚动
        }

        /**
         * 隐藏弹窗
         * @param {HTMLElement} modal - 弹窗容器元素
         */
        function hideModal(modal) {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            body.classList.remove('overflow-hidden'); // 恢复页面滚动
        }

        // 3. 添加弹窗交互
        // 打开添加弹窗
        addModalBtn.addEventListener('click', () => {
            showModal(addModal);
            // 清空表单（防止残留数据）
            document.getElementById('addCampusName').value = '';
            document.getElementById('addSymbol').value = '';
            document.getElementById('addAddress').value = '';
            document.getElementById('addRemark').value = '';
        });
        // 关闭添加弹窗（仅支持×按钮、取消按钮）
        closeAddModal.addEventListener('click', () => hideModal(addModal));
        cancelAddModal.addEventListener('click', () => hideModal(addModal));

        // 4. 编辑弹窗交互
        // 打开编辑弹窗（填充数据）
        editBtns.forEach(btn => {
            btn.addEventListener('click', () => {
                // 从按钮data属性获取校区数据
                const id = btn.getAttribute('data-id');
                const name = btn.getAttribute('data-name');
                const symbol = btn.getAttribute('data-symbol');
                const address = btn.getAttribute('data-address');
                const remark = btn.getAttribute('data-remark');

                // 填充表单数据
                document.getElementById('editId').value = id;
                document.getElementById('editCampusName').value = name;
                document.getElementById('editSymbol').value = symbol;
                document.getElementById('editAddress').value = address;
                document.getElementById('editRemark').value = remark;

                // 显示弹窗
                showModal(editModal);
            });
        });
        // 关闭编辑弹窗（仅支持×按钮、取消按钮）
        closeEditModal.addEventListener('click', () => hideModal(editModal));
        cancelEditModal.addEventListener('click', () => hideModal(editModal));

        // 5. 页面加载时自动打开编辑弹窗（保留原功能，适配新交互）
        <?php if ($editCampus): ?>
            document.getElementById('editId').value = '<?php echo $editCampus['id']; ?>';
            document.getElementById('editCampusName').value = '<?php echo htmlspecialchars($editCampus['campusName']); ?>';
            document.getElementById('editSymbol').value = '<?php echo htmlspecialchars($editCampus['symbol']); ?>';
            document.getElementById('editAddress').value = '<?php echo htmlspecialchars($editCampus['address'] ?? ''); ?>';
            document.getElementById('editRemark').value = '<?php echo htmlspecialchars($editCampus['remark'] ?? ''); ?>';
            // 调用统一显示函数
            showModal(editModal);
        <?php endif; ?>

        // 6. 新增：ESC键关闭弹窗（全局监听，仅弹窗显示时生效）
        document.addEventListener('keydown', (e) => {
            // ESC键keyCode为27
            if (e.keyCode === 27) {
                // 优先关闭添加弹窗，再关闭编辑弹窗（防止同时显示的极端情况）
                if (!addModal.classList.contains('hidden')) {
                    hideModal(addModal);
                } else if (!editModal.classList.contains('hidden')) {
                    hideModal(editModal);
                }
            }
        });

        // 7. 搜索框回车键提交（保留原功能）
        const searchInput = document.querySelector('input[name="search"]');
        if (searchInput) {
            searchInput.addEventListener('keypress', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    this.form.submit();
                }
            });
        }
    </script>
	<!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
            <?php include '../public/copyright.php'; ?>
        </div>
    </footer>
</body>
</html>