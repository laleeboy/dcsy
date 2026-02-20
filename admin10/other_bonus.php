<?php
session_start();

// 权限验证-是否已经登录,如果没有登录去登录页面登录 
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

//获取管理员的信息（登录的时候会将管理员信息写入$_SESSION['admin_info']中）
$admin_info = $_SESSION['admin_info'];
$currentAdminType = $admin_info['adminType']; // 获取当前管理员级别
$currentAdminId = $admin_info['id']; // 当前管理员ID（操作管理员ID）
$currentCampusId = $admin_info['campusId']; // 当前管理员所属校区ID

// 验证是否为10级及以上管理员（拒绝10级以下访问）
if ($currentAdminType < 10) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}    

// 引入数据库连接文件（使用mysqli连接）
include '../db_connection.php';

// 校验数据库连接是否成功
if (!$conn) {
    die("数据库连接失败：" . mysqli_connect_error());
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

// 当前操作环境信息
$clientIP = getClientIP();
$userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '未知设备';

// 操作日志记录函数（适配其他奖金业务）
function recordOperationLog($conn, $adminId, $opType, $opContent, $opStatus, $ip, $userAgent) {
    $sql = "INSERT INTO system_operation_log (
                admin_id, operation_type, operation_content, operation_status, 
                ip_address, user_agent, operation_time
            ) VALUES (?, ?, ?, ?, ?, ?, NOW())";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        die("日志SQL准备失败：" . $conn->error);
    }
    $stmt->bind_param("ississ", $adminId, $opType, $opContent, $opStatus, $ip, $userAgent);
    $stmt->execute();
    $stmt->close();
}

// 获取当前校区名称（用于页面描述，不显示在表格）
$campusName = "未知校区";
$campusSql = "SELECT campusName FROM campus_info WHERE id = ?";
$campusStmt = $conn->prepare($campusSql);
if ($campusStmt) {
    $campusStmt->bind_param("i", $currentCampusId);
    $campusStmt->execute();
    $campusResult = $campusStmt->get_result();
    if ($campusResult->num_rows > 0) {
        $campusRow = $campusResult->fetch_assoc();
        $campusName = $campusRow['campusName'];
    }
    $campusStmt->close();
}

// 处理添加其他奖金
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_other_bonus'])) {
    $bornsMonth = trim($_POST['bornsMonth']);
    $adminId = (int)$_POST['adminId'];
    $bonusName = trim($_POST['bonusName']);
    $bonusAmount = trim($_POST['bonusAmount']);
    $remark = trim($_POST['remark']);
    $recordAdminId = $currentAdminId; // 操作管理员=当前登录管理员，不允许手动修改
    
    // 1. 字段验证
    $error = '';
    if (empty($bornsMonth) || !preg_match('/^\d{8}$/', $bornsMonth)) {
        $error = "请输入正确的记录时间（格式：YYYYMMDD，如20241009）";
    } elseif (empty($adminId) || $adminId <= 0) {
        $error = "请选择对应的员工";
    } elseif (empty($bonusName)) {
        $error = "请填写奖励名目";
    } elseif (!is_numeric($bonusAmount) || $bonusAmount < 0) {
        $error = "请输入有效的奖励金额（非负数）";
    }
    
    if (!empty($error)) {
        recordOperationLog($conn, $currentAdminId, '添加其他奖金', "添加失败：{$error}", 0, $clientIP, $userAgent);
    } else {
        // 2. 验证员工是否属于当前校区或公共校区（campusId=1）
        $checkAdminSql = "SELECT id, adminName FROM admin_info WHERE id = ? AND (campusId = ? OR campusId = 1)";
        $checkAdminStmt = $conn->prepare($checkAdminSql);
        $checkAdminStmt->bind_param("ii", $adminId, $currentCampusId);
        $checkAdminStmt->execute();
        $checkAdminResult = $checkAdminStmt->get_result();
        
        if ($checkAdminResult->num_rows === 0) {
            $error = "您没有权限为该员工添加奖金（非本校区或公共校区员工）";
            recordOperationLog($conn, $currentAdminId, '添加其他奖金', "添加失败：{$error}", 0, $clientIP, $userAgent);
            $checkAdminStmt->close();
        } else {
            $adminRow = $checkAdminResult->fetch_assoc();
            $adminName = $adminRow['adminName'];
            $checkAdminStmt->close();
            
            // 3. 插入其他奖金记录（recordTime自动取当前时间）
            $addSql = "INSERT INTO other_bonus (
                bornsMonth, adminId, bonusName, bonusAmount, recordTime, recordAdminId, remark
            ) VALUES (?, ?, ?, ?, NOW(), ?, ?)";
            $addStmt = $conn->prepare($addSql);
            if (!$addStmt) {
                die("添加其他奖金SQL准备失败：" . $conn->error);
            }
            $addStmt->bind_param("sissis", $bornsMonth, $adminId, $bonusName, $bonusAmount, $recordAdminId, $remark);
            
            if ($addStmt->execute()) {
                $newId = $addStmt->insert_id;
                $success = "【{$adminName}】的其他奖金（{$bonusName}）添加成功";
                recordOperationLog(
                    $conn, $currentAdminId, '添加其他奖金', 
                    "添加成功（ID：{$newId}，员工：{$adminName}，名目：{$bonusName}，金额：{$bonusAmount}）", 
                    1, $clientIP, $userAgent
                );
            } else {
                $error = "添加失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '添加其他奖金', "添加失败：{$error}", 0, $clientIP, $userAgent);
            }
            $addStmt->close();
        }
    }
}

// 处理编辑其他奖金
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_other_bonus'])) {
    $id = (int)$_POST['id'];
    $bornsMonth = trim($_POST['bornsMonth']);
    $adminId = (int)$_POST['adminId']; // 员工ID不可修改，仅用于验证
    $bonusName = trim($_POST['bonusName']);
    $bonusAmount = trim($_POST['bonusAmount']);
    $remark = trim($_POST['remark']);
    
    // 1. 字段验证
    $error = '';
    if (empty($bornsMonth) || !preg_match('/^\d{8}$/', $bornsMonth)) {
        $error = "请输入正确的记录时间（格式：YYYYMMDD，如20241009）";
    } elseif (empty($bonusName)) {
        $error = "请填写奖励名目";
    } elseif (!is_numeric($bonusAmount) || $bonusAmount < 0) {
        $error = "请输入有效的奖励金额（非负数）";
    }
    
    if (!empty($error)) {
        recordOperationLog($conn, $currentAdminId, '编辑其他奖金', "编辑失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        // 2. 验证记录是否属于当前校区或公共校区，且员工ID匹配
        $checkSql = "SELECT ob.id, ai.adminName 
                     FROM other_bonus ob
                     JOIN admin_info ai ON ob.adminId = ai.id
                     WHERE ob.id = ? AND ob.adminId = ? AND (ai.campusId = ? OR ai.campusId = 1)";
        $checkStmt = $conn->prepare($checkSql);
        $checkStmt->bind_param("iii", $id, $adminId, $currentCampusId);
        $checkStmt->execute();
        $checkResult = $checkStmt->get_result();
        
        if ($checkResult->num_rows === 0) {
            $error = "奖金记录不存在或您没有权限编辑（非本校区或公共校区数据）";
            recordOperationLog($conn, $currentAdminId, '编辑其他奖金', "编辑失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            $checkStmt->close();
        } else {
            $checkRow = $checkResult->fetch_assoc();
            $adminName = $checkRow['adminName'];
            $checkStmt->close();
            
            // 3. 更新奖金记录（不修改adminId、recordAdminId、recordTime）
            $editSql = "UPDATE other_bonus 
                        SET bornsMonth = ?, bonusName = ?, bonusAmount = ?, remark = ? 
                        WHERE id = ?";
            $editStmt = $conn->prepare($editSql);
            if (!$editStmt) {
                die("编辑其他奖金SQL准备失败：" . $conn->error);
            }
            $editStmt->bind_param("ssdis", $bornsMonth, $bonusName, $bonusAmount, $remark, $id);
            
            if ($editStmt->execute()) {
                $success = "【{$adminName}】的其他奖金（{$bonusName}）更新成功";
                recordOperationLog(
                    $conn, $currentAdminId, '编辑其他奖金', 
                    "编辑成功（ID：{$id}，员工：{$adminName}，新名目：{$bonusName}，新金额：{$bonusAmount}）", 
                    1, $clientIP, $userAgent
                );
            } else {
                $error = "更新失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '编辑其他奖金', "编辑失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            }
            $editStmt->close();
        }
    }
}

// 处理删除其他奖金
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    
    // 1. 验证记录是否属于当前校区或公共校区
    $delCheckSql = "SELECT ob.id, ai.adminName, ob.bonusName 
                   FROM other_bonus ob
                   JOIN admin_info ai ON ob.adminId = ai.id
                   WHERE ob.id = ? AND (ai.campusId = ? OR ai.campusId = 1)";
    $delCheckStmt = $conn->prepare($delCheckSql);
    if (!$delCheckStmt) {
        die("删除校验SQL准备失败：" . $conn->error);
    }
    $delCheckStmt->bind_param("ii", $id, $currentCampusId);
    $delCheckStmt->execute();
    $delCheckResult = $delCheckStmt->get_result();
    
    if ($delCheckResult->num_rows === 0) {
        $error = "奖金记录不存在或您没有权限删除（非本校区或公共校区数据）";
        recordOperationLog($conn, $currentAdminId, '删除其他奖金', "删除失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        $delRow = $delCheckResult->fetch_assoc();
        $adminName = $delRow['adminName'];
        $bonusName = $delRow['bonusName'];
        
        // 2. 执行删除
        $delSql = "DELETE FROM other_bonus WHERE id = ?";
        $delStmt = $conn->prepare($delSql);
        if (!$delStmt) {
            die("删除其他奖金SQL准备失败：" . $conn->error);
        }
        $delStmt->bind_param("i", $id);
        
        if ($delStmt->execute()) {
            $success = "【{$adminName}】的其他奖金（{$bonusName}）已删除";
            recordOperationLog(
                $conn, $currentAdminId, '删除其他奖金', 
                "删除成功（ID：{$id}，员工：{$adminName}，名目：{$bonusName}）", 
                1, $clientIP, $userAgent
            );
        } else {
            $error = "删除失败: " . $conn->error;
            recordOperationLog($conn, $currentAdminId, '删除其他奖金', "删除失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
        }
        $delStmt->close();
    }
    $delCheckStmt->close();
    
    // 跳转回列表页（保留搜索条件）
    header("Location: " . $_SERVER['PHP_SELF'] . (isset($_GET['search']) ? "?search=" . urlencode($_GET['search']) : ""));
    exit();
}

// 分页处理（每页20条）
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// 搜索功能（支持员工姓名、奖励名目、金额、备注）
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$conditions = "WHERE obv.campusId = {$currentCampusId} OR obv.campusId = 1"; // 仅查询本校区+公共校区

if (!empty($search)) {
    $search = $conn->real_escape_string($search);
    $conditions .= " AND (
        obv.adminName LIKE '%{$search}%' OR 
        obv.bonusName LIKE '%{$search}%' OR 
        obv.bonusAmount LIKE '%{$search}%' OR 
        obv.remark LIKE '%{$search}%' OR
        obv.bornsMonth LIKE '%{$search}%'
    )";
}

// 获取总记录数（从视图查询）
$countSql = "SELECT COUNT(*) AS total FROM other_bonus_view obv {$conditions}";
$countResult = $conn->query($countSql);
$total = 0;
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}
$totalPages = ceil($total / $limit); // 总页数

// 获取当前页奖金列表（从视图查询，按记录时间倒序）
$otherBonuses = [];
$bonusSql = "SELECT * FROM other_bonus_view obv 
             {$conditions} 
             ORDER BY obv.recordTime DESC 
             LIMIT {$limit} OFFSET {$offset}";
$bonusResult = $conn->query($bonusSql);
if ($bonusResult) {
    while ($row = $bonusResult->fetch_assoc()) {
        $otherBonuses[] = $row;
    }
    $bonusResult->close();
}

// 获取可选员工列表（本校区+公共校区，用于添加/编辑弹窗的下拉选择）
$admins = [];
$adminSql = "SELECT id, adminName FROM admin_info 
             WHERE campusId = ? OR campusId = 1 
             ORDER BY adminName ASC";
$adminStmt = $conn->prepare($adminSql);
$adminStmt->bind_param("i", $currentCampusId);
$adminStmt->execute();
$adminResult = $adminStmt->get_result();
while ($row = $adminResult->fetch_assoc()) {
    $admins[] = $row;
}
$adminStmt->close();

// 关闭数据库连接
$conn->close();

// 10级管理员控制台链接（适配login.php中的dashboardMap）
$dashboardUrl = "../admin{$admin_info['adminType']}/admin{$admin_info['adminType']}_dashboard.php";
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>其他奖金管理</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    
    <!-- Tailwind配置（复用主题色，确保风格统一） -->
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
            /* 弹窗样式（统一层级和定位） */
            .modal-backdrop {
                z-index: 9998 !important;
                background-color: rgba(0, 0, 0, 0.5) !important;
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
                width: 90% !important;
                max-width: 600px !important;
                background-color: #fff !important;
                border-radius: 0.5rem !important;
                box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1) !important;
            }
        }
    </style>
</head>
<body class="bg-gray-50 font-sans">
    <!-- 顶部导航（复用权限管理页面结构，修改标题和图标） -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <!-- 左侧：返回控制台 + 标题 + 管理员信息 -->
                <div class="flex items-center">
					<a href="<?php echo $dashboardUrl; ?>" class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-trophy text-primary text-2xl ml-4 mr-2"></i>
                    <span class="text-xl font-bold text-gray-800">其他奖金管理</span>
                    <span class="ml-3 text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        管理员: <?php echo htmlspecialchars($admin_info['adminName']); ?> (<?php echo $currentAdminType; ?>级)
                    </span>
                </div>
                
                <!-- 右侧：用户信息菜单（完全复用） -->
                <div class="relative">
                    <button id="user-menu-button" class="flex items-center">
                        <img class="h-8 w-8 rounded-full" src="https://picsum.photos/id/1005/40/40" alt="管理员头像">
                        <span class="ml-2 hidden md:block text-sm font-medium text-gray-700">
                            <?php echo htmlspecialchars($admin_info['adminName']); ?>
                        </span>
                        <i class="fa fa-chevron-down ml-1 text-xs text-gray-500"></i>
                    </button>
                    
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

    <!-- 主内容区（pt-20避开顶部导航） -->
    <main class="p-4 pt-20">
        <!-- 页面标题与描述（说明管理范围） -->
        <div class="mb-6">
            <h1 class="text-xl font-bold text-gray-800">其他奖金管理</h1>
            <p class="text-gray-500">管理当前校区（<?php echo htmlspecialchars($campusName); ?>）及公共校区的员工非固定奖金信息（如绩效奖、全勤奖等）</p>
        </div>
        
        <!-- 操作消息提示（成功/错误反馈） -->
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
        
        <!-- 功能区：搜索 + 添加按钮（响应式布局） -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 mb-6">
            <form method="get" class="flex flex-col md:flex-row gap-4 items-center justify-between">
                <!-- 搜索框（支持多字段模糊搜索） -->
                <div class="flex items-center flex-1 md:flex-initial max-w-md">
                    <input type="text" name="search" placeholder="搜索员工姓名、奖励名目、时间（YYYYMMDD）..." 
                           value="<?php echo htmlspecialchars($search); ?>"
                           class="flex-1 px-3 py-2 border border-gray-300 rounded-l focus:outline-none focus:ring-1 focus:ring-primary">
                    <button type="submit" class="bg-primary text-white px-3 py-2 rounded-r hover:bg-primary/90">
                        <i class="fa fa-search"></i>
                    </button>
                </div>
                
                <!-- 重置按钮（仅搜索时显示） -->
                <?php if (!empty($search)): ?>
                <a href="other_bonus.php" class="text-gray-500 hover:text-gray-700 self-center">
                    <i class="fa fa-refresh"></i> 重置
                </a>
                <?php endif; ?>
                
                <!-- 添加按钮（触发弹窗） -->
                <button id="add-bonus-btn" type="button" class="btn btn-primary self-end md:self-auto">
                    <i class="fa fa-plus mr-1"></i> 添加其他奖金
                </button>
            </form>
        </div>
        
        <!-- 其他奖金列表表格（overflow-x-auto适配小屏幕） -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">ID</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">记录时间</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">员工姓名</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">奖励名目</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">奖励金额（元）</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">操作管理员</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">录入时间</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($otherBonuses)): ?>
                        <!-- 空数据提示 -->
                        <tr>
                            <td colspan="8" class="px-4 py-8 text-center text-gray-500">
                                <?php echo empty($search) ? '暂无其他奖金数据，请点击"添加其他奖金"创建' : '没有找到匹配的奖金记录'; ?>
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($otherBonuses as $bonus): ?>
                        <tr class="hover:bg-gray-50 transition-colors">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $bonus['id']; ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600">
                                <?php 
                                // 格式化时间显示（YYYY-MM-DD）
                                echo date('Y-m-d', strtotime($bonus['bornsMonth'])); 
                                ?>
                            </td>
                            <td class="px-4 py-3 text-sm font-medium text-gray-900"><?php echo htmlspecialchars($bonus['adminName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($bonus['bonusName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo number_format($bonus['bonusAmount'], 2); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($bonus['recordAdminName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600">
                                <?php echo date('Y-m-d H:i', strtotime($bonus['recordTime'])); ?>
                            </td>
                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <!-- 编辑按钮（data-*传递完整数据） -->
                                <button class="edit-bonus text-primary hover:text-primary/80 mr-3" 
                                        data-id="<?php echo htmlspecialchars($bonus['id']); ?>"
                                        data-bornsmonth="<?php echo htmlspecialchars($bonus['bornsMonth']); ?>"
                                        data-adminid="<?php echo htmlspecialchars($bonus['adminId']); ?>"
                                        data-adminname="<?php echo htmlspecialchars($bonus['adminName']); ?>"
                                        data-bonusname="<?php echo htmlspecialchars($bonus['bonusName']); ?>"
                                        data-bonusamount="<?php echo htmlspecialchars($bonus['bonusAmount']); ?>"
                                        data-recordadminid="<?php echo htmlspecialchars($bonus['recordAdminId']); ?>"
                                        data-recordadminname="<?php echo htmlspecialchars($bonus['recordAdminName']); ?>"
                                        data-remark="<?php echo htmlspecialchars($bonus['remark'] ?? ''); ?>">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </button>
                                
                                <!-- 删除按钮（带确认提示和搜索条件保留） -->
                                <a href="?delete=<?php echo $bonus['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                                   class="text-danger hover:text-danger/80"
                                   onclick="return confirm('确定要删除【<?php echo htmlspecialchars($bonus['adminName']); ?>】的【<?php echo htmlspecialchars($bonus['bonusName']); ?>】记录吗？此操作不可恢复！')">
                                    <i class="fa fa-trash mr-1"></i>删除
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            
            <!-- 分页控件（仅总页数>1时显示） -->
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
    
    <!-- 添加其他奖金弹窗（默认隐藏） -->
    <div id="add-bonus-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="modal-backdrop"></div>
        <div class="modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg text-gray-800">添加其他奖金</h3>
                <button id="close-add-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="add_other_bonus" value="1">
                
                <!-- 记录时间（YYYYMMDD） -->
                <div class="mb-4">
                    <label for="bornsMonth" class="block text-sm font-medium text-gray-700 mb-1">记录时间 <span class="text-danger">*</span></label>
                    <input type="text" id="bornsMonth" name="bornsMonth" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                           placeholder="格式：YYYYMMDD（如20241009）" maxlength="8">
                    <p class="mt-1 text-xs text-gray-500">提示：填写奖金对应的月份或日期，如“20241001”代表2024年10月</p>
                </div>
                
                <!-- 员工选择（下拉） -->
                <div class="mb-4">
                    <label for="adminId" class="block text-sm font-medium text-gray-700 mb-1">员工姓名 <span class="text-danger">*</span></label>
                    <select id="adminId" name="adminId" required
                            class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <option value="">请选择员工</option>
                        <?php foreach ($admins as $admin): ?>
                        <option value="<?php echo $admin['id']; ?>"><?php echo htmlspecialchars($admin['adminName']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <!-- 奖励名目 -->
                <div class="mb-4">
                    <label for="bonusName" class="block text-sm font-medium text-gray-700 mb-1">奖励名目 <span class="text-danger">*</span></label>
                    <input type="text" id="bonusName" name="bonusName" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                           placeholder="如：绩效奖、全勤奖、项目奖金等">
                </div>
                
                <!-- 奖励金额 -->
                <div class="mb-4">
                    <label for="bonusAmount" class="block text-sm font-medium text-gray-700 mb-1">奖励金额（元） <span class="text-danger">*</span></label>
                    <input type="number" step="0.01" min="0" id="bonusAmount" name="bonusAmount" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                           placeholder="请输入非负金额，保留2位小数">
                </div>
                
                <!-- 备注 -->
                <div class="mb-6">
                    <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                              placeholder="填写奖金说明（如发放原因、适用周期等，可选）"></textarea>
                </div>
                
                <!-- 操作按钮 -->
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-add" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">添加奖金</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- 编辑其他奖金弹窗（默认隐藏） -->
    <div id="edit-bonus-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="modal-backdrop"></div>
        <div class="modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg text-gray-800">编辑其他奖金</h3>
                <button id="close-edit-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="edit_other_bonus" value="1">
                <input type="hidden" id="edit-id" name="id" value="">
                <input type="hidden" id="edit-adminId" name="adminId" value=""> <!-- 员工ID不可修改，隐藏传递 -->
                <input type="hidden" id="edit-recordAdminId" name="recordAdminId" value=""> <!-- 操作管理员ID不可修改 -->
                
                <!-- 记录时间（可修改） -->
                <div class="mb-4">
                    <label for="edit-bornsMonth" class="block text-sm font-medium text-gray-700 mb-1">记录时间 <span class="text-danger">*</span></label>
                    <input type="text" id="edit-bornsMonth" name="bornsMonth" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                           placeholder="格式：YYYYMMDD（如20241009）" maxlength="8">
                </div>
                
                <!-- 员工姓名（不可修改，仅显示） -->
                <div class="mb-4">
                    <label for="edit-adminName" class="block text-sm font-medium text-gray-700 mb-1">员工姓名</label>
                    <input type="text" id="edit-adminName" readonly
                           class="w-full px-3 py-2 border border-gray-300 rounded bg-gray-50 text-gray-700 cursor-not-allowed"
                           title="员工信息不可修改">
                </div>
                
                <!-- 奖励名目（可修改） -->
                <div class="mb-4">
                    <label for="edit-bonusName" class="block text-sm font-medium text-gray-700 mb-1">奖励名目 <span class="text-danger">*</span></label>
                    <input type="text" id="edit-bonusName" name="bonusName" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                </div>
                
                <!-- 奖励金额（可修改） -->
                <div class="mb-4">
                    <label for="edit-bonusAmount" class="block text-sm font-medium text-gray-700 mb-1">奖励金额（元） <span class="text-danger">*</span></label>
                    <input type="number" step="0.01" min="0" id="edit-bonusAmount" name="bonusAmount" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                </div>
                
                <!-- 操作管理员（不可修改，仅显示） -->
                <div class="mb-4">
                    <label for="edit-recordAdminName" class="block text-sm font-medium text-gray-700 mb-1">操作管理员</label>
                    <input type="text" id="edit-recordAdminName" readonly
                           class="w-full px-3 py-2 border border-gray-300 rounded bg-gray-50 text-gray-700 cursor-not-allowed"
                           title="操作管理员不可修改">
                </div>
                
                <!-- 备注（可修改） -->
                <div class="mb-6">
                    <label for="edit-remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="edit-remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"></textarea>
                </div>
                
                <!-- 操作按钮 -->
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-edit" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">保存修改</button>
                </div>
            </form>
        </div>
    </div>

    <!-- JavaScript交互（弹窗控制、菜单控制） -->
    <script>
        // 1. DOM元素获取（按功能分组）
        const userMenuButton = document.getElementById('user-menu-button');
        const userMenu = document.getElementById('user-menu');
        
        // 添加弹窗元素
        const addBonusBtn = document.getElementById('add-bonus-btn');
        const addBonusModal = document.getElementById('add-bonus-modal');
        const closeAddModal = document.getElementById('close-add-modal');
        const cancelAdd = document.getElementById('cancel-add');
        
        // 编辑弹窗元素
        const editBonusModal = document.getElementById('edit-bonus-modal');
        const closeEditModal = document.getElementById('close-edit-modal');
        const cancelEdit = document.getElementById('cancel-edit');
        const editButtons = document.querySelectorAll('.edit-bonus');
        
        // 2. 用户菜单切换（点击显示/隐藏，点击外部关闭）
        userMenuButton.addEventListener('click', () => {
            userMenu.classList.toggle('hidden');
        });
        document.addEventListener('click', (e) => {
            if (!userMenuButton.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
        });
        
        // 3. 弹窗通用函数（显示/隐藏，禁止/恢复页面滚动）
        function showModal(modal) {
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            document.body.classList.add('overflow-hidden');
        }
        function hideModal(modal) {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            document.body.classList.remove('overflow-hidden');
        }
        
        // 4. 添加弹窗控制
        addBonusBtn.addEventListener('click', () => showModal(addBonusModal));
        closeAddModal.addEventListener('click', () => hideModal(addBonusModal));
        cancelAdd.addEventListener('click', () => hideModal(addBonusModal));
        
        // 5. 编辑弹窗控制（填充数据+显示）
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                // 从data-*属性获取奖金数据
                const bonusData = {
                    id: button.dataset.id,
                    bornsmonth: button.dataset.bornsmonth,
                    adminid: button.dataset.adminid,
                    adminname: button.dataset.adminname,
                    bonusname: button.dataset.bonusname,
                    bonusamount: button.dataset.bonusamount,
                    recordadminid: button.dataset.recordadminid,
                    recordadminname: button.dataset.recordadminname,
                    remark: button.dataset.remark || ''
                };
                
                // 填充表单数据
                document.getElementById('edit-id').value = bonusData.id;
                document.getElementById('edit-adminId').value = bonusData.adminid;
                document.getElementById('edit-recordAdminId').value = bonusData.recordadminid;
                document.getElementById('edit-bornsMonth').value = bonusData.bornsmonth;
                document.getElementById('edit-adminName').value = bonusData.adminname;
                document.getElementById('edit-bonusName').value = bonusData.bonusname;
                document.getElementById('edit-bonusAmount').value = bonusData.bonusamount;
                document.getElementById('edit-recordAdminName').value = bonusData.recordadminname;
                document.getElementById('edit-remark').value = bonusData.remark;
                
                // 显示编辑弹窗
                showModal(editBonusModal);
            });
        });
        closeEditModal.addEventListener('click', () => hideModal(editBonusModal));
        cancelEdit.addEventListener('click', () => hideModal(editBonusModal));
        
        // 6. ESC键关闭弹窗（提升用户体验）
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                if (!addBonusModal.classList.contains('hidden')) {
                    hideModal(addBonusModal);
                } else if (!editBonusModal.classList.contains('hidden')) {
                    hideModal(editBonusModal);
                }
            }
        });
    </script>

		<!-- 页脚（按用户要求固定） -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
            <?php include '../public/copyright.php'; ?>
        </div>
</footer>
</body>
</html>