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

// 权限验证 - 只有1级管理员可以访问
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../login.php");
    exit();
}

$adminInfo = $_SESSION['admin_info'];
$currentAdminId = $adminInfo['id']; // 当前操作人ID
$clientIP = getClientIP(); // 操作IP
$userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '未知设备';

// 验证是否为1级管理员
if ($adminInfo['adminType'] != 1) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='admin1_dashboard.php';</script>";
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

// 从admin_type表动态获取管理员类型
$adminTypes = [];
// 1. 先查询adminTypeNo>1的类型（1级管理员可添加/编辑的类型）
$typeStmt = $conn->prepare("SELECT adminTypeNo, adminTypeName FROM admin_type WHERE adminTypeNo > 1 ORDER BY adminTypeNo ASC");
$typeStmt->execute();
$typeResult = $typeStmt->get_result();
while ($typeRow = $typeResult->fetch_assoc()) {
    $adminTypes[$typeRow['adminTypeNo']] = $typeRow['adminTypeName'];
}
$typeStmt->close();
// 2. 手动添加1级类型（仅用于当前1级管理员编辑自身时显示，不可添加）
$adminTypes[1] = '1级管理员';

// 处理添加管理员
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_admin'])) {
    $loginName = trim($_POST['loginName']);
    $adminName = trim($_POST['adminName']);
    $adminType = (int)$_POST['adminType'];
    $campusId = !empty($_POST['campusId']) ? (int)$_POST['campusId'] : NULL;
    $loginPassword = empty($_POST['password']) ? '123456' : trim($_POST['password']);
    $isHide = 0; // 默认不删除
    $idCard = trim($_POST['id_card']);
    $phoneNumber = trim($_POST['phoneNumber']);
    $formalEmployee = isset($_POST['formalEmployee']) ? 1 : 0;
    $expirationDate = !empty($_POST['expirationDate']) ? $_POST['expirationDate'] : NULL;
    $remark = trim($_POST['remark']);
    
    // 验证类型是否为admin_type表中存在的有效类型（排除1级）
    $allowAdminTypes = array_keys(array_filter($adminTypes, function($key) {
        return $key > 1;
    }, ARRAY_FILTER_USE_KEY));
    
    if (empty($loginName) || empty($adminName) || !in_array($adminType, $allowAdminTypes)) {
        $error = "请填写所有必填字段，且管理员类型必须选择有效选项";
        recordOperationLog($conn, $currentAdminId, '添加', "添加管理员失败：{$error}（登录名：{$loginName}）", 0, $clientIP, $userAgent);
    } else {
        // 检查登录名是否已存在
        $checkStmt = $conn->prepare("SELECT id FROM admin_info WHERE loginName = ?");
        $checkStmt->bind_param("s", $loginName);
        $checkStmt->execute();
        $checkResult = $checkStmt->get_result();
        
        if ($checkResult->num_rows > 0) {
            $error = "登录名已存在，请使用其他登录名";
            recordOperationLog($conn, $currentAdminId, '添加', "添加管理员失败：{$error}（登录名：{$loginName}）", 0, $clientIP, $userAgent);
        } else {
            // 插入新管理员
            $sql = "INSERT INTO admin_info (loginName, loginPassword, adminName, adminType, campusId, isHide, 
                    id_card, phoneNumber, formalEmployee, expirationDate, remark, createTime) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("sssiiississ", $loginName, $loginPassword, $adminName, $adminType, $campusId, $isHide,
                            $idCard, $phoneNumber, $formalEmployee, $expirationDate, $remark);
            
            if ($stmt->execute()) {
                $newAdminId = $stmt->insert_id;
                $success = "管理员添加成功，默认密码为123456";
                $typeName = isset($adminTypes[$adminType]) ? $adminTypes[$adminType] : '未知类型';
                recordOperationLog($conn, $currentAdminId, '添加', "添加管理员成功（ID：{$newAdminId}，类型：{$typeName}）", 1, $clientIP, $userAgent);
            } else {
                $error = "添加管理员失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '添加', "添加管理员失败：{$error}（登录名：{$loginName}）", 0, $clientIP, $userAgent);
            }
            $stmt->close();
        }
        $checkStmt->close();
    }
}

// 处理修改管理员
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_admin'])) {
    $id = (int)$_POST['id'];
    $adminName = trim($_POST['adminName']);
    $adminType = (int)$_POST['adminType'];
    $campusId = !empty($_POST['campusId']) ? (int)$_POST['campusId'] : NULL;
    $loginPassword = empty($_POST['password']) ? '' : trim($_POST['password']);
    $idCard = trim($_POST['id_card']);
    $phoneNumber = trim($_POST['phoneNumber']);
    $formalEmployee = isset($_POST['formalEmployee']) ? 1 : 0;
    $expirationDate = !empty($_POST['expirationDate']) ? $_POST['expirationDate'] : NULL;
    $remark = trim($_POST['remark']);
    
    // 获取被编辑管理员的信息
    $getStmt = $conn->prepare("SELECT loginName, adminType FROM admin_info WHERE id = ?");
    $getStmt->bind_param("i", $id);
    $getStmt->execute();
    $getResult = $getStmt->get_result();
    
    if ($getResult->num_rows === 0) {
        $error = "管理员不存在";
        recordOperationLog($conn, $currentAdminId, '编辑', "编辑管理员失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        $row = $getResult->fetch_assoc();
        $loginName = $row['loginName'];
        $targetAdminType = $row['adminType'];
        
        // 权限检查：只能编辑自身或adminTypeNo>1的类型
        if (!($id == $currentAdminId || $targetAdminType > 1)) {
            $error = "您只能编辑自己或普通管理员";
            $targetTypeName = isset($adminTypes[$targetAdminType]) ? $adminTypes[$targetAdminType] : '未知';
            recordOperationLog($conn, $currentAdminId, '编辑', "编辑管理员失败：无权限（ID：{$id}，类型：{$targetTypeName}）", 0, $clientIP, $userAgent);
        } else {
            // 验证修改的类型是否为admin_type表中存在的有效类型
            if (empty($adminName) || !isset($adminTypes[$adminType])) {
                $error = "请填写管理员姓名，且管理员类型必须选择有效选项";
                recordOperationLog($conn, $currentAdminId, '编辑', "编辑管理员失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            } else {
                // 构建更新语句
                if (!empty($loginPassword)) {
                    $sql = "UPDATE admin_info SET adminName=?, adminType=?, campusId=?, loginPassword=?,
                            id_card=?, phoneNumber=?, formalEmployee=?, expirationDate=?, remark=? WHERE id=?";
                    $stmt = $conn->prepare($sql);
                    $stmt->bind_param("siisissisi", $adminName, $adminType, $campusId, $loginPassword,
                                    $idCard, $phoneNumber, $formalEmployee, $expirationDate, $remark, $id);
                } else {
                    $sql = "UPDATE admin_info SET adminName=?, adminType=?, campusId=?,
                            id_card=?, phoneNumber=?, formalEmployee=?, expirationDate=?, remark=? WHERE id=?";
                    $stmt = $conn->prepare($sql);
                    $stmt->bind_param("siisisisi", $adminName, $adminType, $campusId,
                                    $idCard, $phoneNumber, $formalEmployee, $expirationDate, $remark, $id);
                }
                
                if ($stmt->execute()) {
                    $pwdLog = !empty($loginPassword) ? "，已重置密码" : "";
                    $success = "管理员信息更新成功{$pwdLog}";
                    $typeName = isset($adminTypes[$adminType]) ? $adminTypes[$adminType] : '未知类型';
                    recordOperationLog($conn, $currentAdminId, '编辑', "编辑管理员成功（ID：{$id}，姓名：{$adminName}，类型：{$typeName}）", 1, $clientIP, $userAgent);
                } else {
                    $error = "更新管理员信息失败: " . $conn->error;
                    recordOperationLog($conn, $currentAdminId, '编辑', "编辑管理员失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
                }
                $stmt->close();
            }
        }
    }
    $getStmt->close();
}

// 处理删除管理员
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $getStmt = $conn->prepare("SELECT loginName, adminType FROM admin_info WHERE id = ?");
    $getStmt->bind_param("i", $id);
    $getStmt->execute();
    $getResult = $getStmt->get_result();
    
    if ($getResult->num_rows === 0) {
        $error = "管理员不存在";
    } else {
        $row = $getResult->fetch_assoc();
        $loginName = $row['loginName'];
        $targetAdminType = $row['adminType'];
        
        // 权限检查：只能删除adminTypeNo>1的类型
        if ($targetAdminType <= 1) {
            $error = "您只能删除普通管理员";
        } else {
            $stmt = $conn->prepare("UPDATE admin_info SET isHide = 1 WHERE id = ?");
            $stmt->bind_param("i", $id);
            
            if ($stmt->execute()) {
                $success = "管理员已成功删除";
                $typeName = isset($adminTypes[$targetAdminType]) ? $adminTypes[$targetAdminType] : '未知类型';
                recordOperationLog($conn, $currentAdminId, '删除', "删除管理员成功（ID：{$id}，登录名：{$loginName}，类型：{$typeName}）", 1, $clientIP, $userAgent);
            } else {
                $error = "删除管理员失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '删除', "删除管理员失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            }
            $stmt->close();
        }
    }
    $getStmt->close();
    
    // 跳转回列表页
    header("Location: " . $_SERVER['PHP_SELF'] . (isset($_GET['search']) ? "?search=" . urlencode($_GET['search']) : ""));
    exit();
}

// 处理恢复管理员
if (isset($_GET['restore']) && is_numeric($_GET['restore'])) {
    $id = (int)$_GET['restore'];
    $getStmt = $conn->prepare("SELECT loginName, adminType FROM admin_info WHERE id = ?");
    $getStmt->bind_param("i", $id);
    $getStmt->execute();
    $getResult = $getStmt->get_result();
    
    if ($getResult->num_rows === 0) {
        $error = "管理员不存在";
    } else {
        $row = $getResult->fetch_assoc();
        $targetAdminType = $row['adminType'];
        
        // 权限检查：只能恢复adminTypeNo>1的类型
        if ($targetAdminType <= 1) {
            $error = "您只能恢复普通管理员";
        } else {
            $stmt = $conn->prepare("UPDATE admin_info SET isHide = 0 WHERE id = ?");
            $stmt->bind_param("i", $id);
            
            if ($stmt->execute()) {
                $success = "管理员已成功恢复";
                $typeName = isset($adminTypes[$targetAdminType]) ? $adminTypes[$targetAdminType] : '未知类型';
                recordOperationLog($conn, $currentAdminId, '恢复', "恢复管理员成功（ID：{$id}，类型：{$typeName}）", 1, $clientIP, $userAgent);
            } else {
                $error = "恢复管理员失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '恢复', "恢复管理员失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            }
            $stmt->close();
        }
    }
    $getStmt->close();
    
    // 跳转回列表页
    header("Location: " . $_SERVER['PHP_SELF'] . (isset($_GET['search']) ? "?search=" . urlencode($_GET['search']) : ""));
    exit();
}

// 获取所有校区
$campuses = [];
$campusResult = $conn->query("SELECT id, campusName FROM campus_info WHERE isHide = 0 ORDER BY campusName");
if ($campusResult) {
    while ($row = $campusResult->fetch_assoc()) {
        $campuses[] = $row;
    }
    $campusResult->close();
}

// 分页处理
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// 搜索功能
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$searchCondition = '';
if (!empty($search)) {
    $search = $conn->real_escape_string($search);
    $searchCondition = "AND (loginName LIKE '%{$search}%' OR adminName LIKE '%{$search}%' OR phoneNumber LIKE '%{$search}%')";
}

// 获取管理员总数（仅自身和adminTypeNo>1的类型）
$countResult = $conn->query("SELECT COUNT(*) AS total FROM admin_info WHERE (adminType > 1 OR id = {$currentAdminId}) {$searchCondition}");
$total = 0;
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}

// 计算总页数
$totalPages = ceil($total / $limit);

// 获取当前页的管理员列表（仅自身和adminTypeNo>1的类型）
$admins = [];
$adminResult = $conn->query("SELECT a.*, c.campusName 
                            FROM admin_info a 
                            LEFT JOIN campus_info c ON a.campusId = c.id 
                            WHERE (a.adminType > 1 OR a.id = {$currentAdminId}) {$searchCondition} 
                            ORDER BY a.id DESC 
                            LIMIT {$limit} OFFSET {$offset}");
if ($adminResult) {
    $currentDate = date('Y-m-d');
    while ($row = $adminResult->fetch_assoc()) {
        // 处理到期状态
        if ($row['expirationDate'] === NULL) {
            $row['expire_status_text'] = '永久有效';
            $row['expire_status_class'] = 'bg-green-100 text-green-800';
        } else {
            if ($row['expirationDate'] < $currentDate) {
                $row['expire_status_text'] = '已过期';
                $row['expire_status_class'] = 'bg-red-100 text-red-800';
            } elseif (strtotime($row['expirationDate']) <= strtotime("+30 days", strtotime($currentDate))) {
                $row['expire_status_text'] = '即将过期';
                $row['expire_status_class'] = 'bg-yellow-100 text-yellow-800';
            } else {
                $row['expire_status_text'] = '正常';
                $row['expire_status_class'] = 'bg-green-100 text-green-800';
            }
        }
        
        // 格式化显示字段
        $row['expire_date_show'] = $row['expirationDate'] === NULL ? '永远不过期' : $row['expirationDate'];
        $row['is_hide_show'] = $row['isHide'] ? '已删除' : '正常';
        $row['is_hide_class'] = $row['isHide'] ? 'bg-gray-100 text-gray-800' : 'bg-green-100 text-green-800';
        $row['formal_employee_show'] = $row['formalEmployee'] ? '正式员工' : '试用期';
        $row['formal_employee_class'] = $row['formalEmployee'] ? 'bg-blue-100 text-blue-800' : 'bg-yellow-100 text-yellow-800';
        $row['admin_type_name'] = isset($adminTypes[$row['adminType']]) ? $adminTypes[$row['adminType']] : '未知类型';
        
        $admins[] = $row;
    }
    $adminResult->close();
}

// 关闭数据库连接
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>1级管理员管理</title>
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
            /* 弹窗层级优化：确保最顶层 */
            .modal-backdrop {
                z-index: 9998 !important; /* 背景层 */
            }
            .modal-content {
                z-index: 9999 !important; /* 内容层（高于背景） */
                position: fixed !important; /* 固定定位，不随滚动偏移 */
                top: 50% !important;
                left: 50% !important;
                transform: translate(-50%, -50%) !important; /* 居中显示 */
                margin: 0 !important; /* 清除默认边距 */
                max-height: 90vh !important; /* 限制最大高度，避免超出视口 */
                overflow-y: auto !important; /* 内容溢出时滚动 */
            }
        }
    </style>
</head>
<body class="bg-gray-50 font-sans">
    <!-- 顶部导航 -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <!-- 左侧Logo -->
                <div class="flex items-center">
					<a href="admin1_dashboard.php" class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-users-cog text-primary text-2xl mr-2"></i>
                    <span class="text-xl font-bold text-gray-800">管理员管理</span>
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
            <h1 class="text-xl font-bold text-gray-800">1级管理员管理</h1>
            <p class="text-gray-500">您可以管理自己或低于1级的管理员</p>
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
            <div class="flex flex-col md:flex-row gap-4 items-center justify-between">
                <!-- 左侧：返回链接 + 搜索框 -->
                <div class="flex items-center gap-4 w-full md:w-auto">
                    <!-- 搜索框 -->
                    <form method="get" class="flex items-center flex-1 md:flex-initial max-w-md">
                        <input type="text" name="search" placeholder="搜索登录名、姓名或电话..." 
                               value="<?php echo htmlspecialchars($search); ?>"
                               class="flex-1 px-3 py-2 border border-gray-300 rounded-l focus:outline-none focus:ring-1 focus:ring-primary">
                        <button type="submit" class="bg-primary text-white px-3 py-2 rounded-r hover:bg-primary/90">
                            <i class="fa fa-search"></i>
                        </button>
                        <?php if (!empty($search)): ?>
                        <a href="admin1_management.php" class="ml-2 text-gray-500 hover:text-gray-700">
                            <i class="fa fa-times"></i>
                        </a>
                        <?php endif; ?>
                    </form>
                </div>
                
                <!-- 右侧：添加按钮 -->
                <button id="add-admin-btn" class="btn btn-primary self-end md:self-auto">
                    <i class="fa fa-plus mr-1"></i> 添加管理员
                </button>
            </div>
        </div>
        
        <!-- 管理员列表 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">ID</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">登录名</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">姓名</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">类型</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">校区</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">员工状态</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">到期状态</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">账号状态</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($admins)): ?>
                        <tr>
                            <td colspan="9" class="px-4 py-8 text-center text-gray-500">
                                <?php echo empty($search) ? '暂无管理员数据' : '没有找到匹配的管理员'; ?>
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($admins as $admin): ?>
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $admin['id']; ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-gray-900"><?php echo htmlspecialchars($admin['loginName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($admin['adminName']); ?></td>
                            <td class="px-4 py-3 text-sm">
                                <span class="status-tag bg-blue-100 text-blue-800">
                                    <?php echo htmlspecialchars($admin['admin_type_name']); ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars(isset($admin['campusName']) ? $admin['campusName'] : '未分配'); ?></td>
                            <td class="px-4 py-3 text-sm">
                                <span class="status-tag <?php echo $admin['formal_employee_class']; ?>">
                                    <?php echo $admin['formal_employee_show']; ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 text-sm">
                                <span class="status-tag <?php echo $admin['expire_status_class']; ?>">
                                    <?php echo $admin['expire_status_text']; ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 text-sm">
                                <span class="status-tag <?php echo $admin['is_hide_class']; ?>">
                                    <?php echo $admin['is_hide_show']; ?>
                                </span>
                            </td>

                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <?php if (!$admin['isHide']): ?>
                                    <!-- 编辑按钮 -->
                                    <button class="edit-admin text-primary hover:text-primary/80 mr-3" 
                                            data-id="<?php echo htmlspecialchars($admin['id']); ?>"
                                            data-loginname="<?php echo htmlspecialchars($admin['loginName']); ?>"
                                            data-adminname="<?php echo htmlspecialchars($admin['adminName']); ?>"
                                            data-admintype="<?php echo htmlspecialchars($admin['adminType']); ?>"
                                            data-admintypename="<?php echo htmlspecialchars($admin['admin_type_name']); ?>"
                                            data-campusid="<?php echo htmlspecialchars($admin['campusId'] ? $admin['campusId'] : ''); ?>"
                                            data-idcard="<?php echo htmlspecialchars($admin['id_card'] ? $admin['id_card'] : ''); ?>"
                                            data-phonenumber="<?php echo htmlspecialchars($admin['phoneNumber'] ? $admin['phoneNumber'] : ''); ?>"
                                            data-formalemployee="<?php echo htmlspecialchars($admin['formalEmployee']); ?>"
                                            data-expirationdate="<?php echo htmlspecialchars($admin['expirationDate'] ? $admin['expirationDate'] : ''); ?>"
                                            data-remark="<?php echo htmlspecialchars($admin['remark'] ? $admin['remark'] : ''); ?>">
                                        <i class="fa fa-pencil mr-1"></i>编辑
                                    </button>
                                    
                                    <!-- 删除按钮（仅允许删除adminTypeNo>1的类型） -->
                                    <?php if ($admin['adminType'] > 1): ?>
                                    <a href="?delete=<?php echo $admin['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                                       class="text-danger hover:text-danger/80"
                                       onclick="return confirm('确定要删除该管理员吗？删除后账号将无法使用！')">
                                        <i class="fa fa-trash mr-1"></i>删除
                                    </a>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <!-- 恢复按钮（仅允许恢复adminTypeNo>1的类型） -->
                                    <?php if ($admin['adminType'] > 1): ?>
                                    <a href="?restore=<?php echo $admin['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                                       class="text-success hover:text-success/80"
                                       onclick="return confirm('确定要恢复该管理员吗？')">
                                        <i class="fa fa-undo mr-1"></i>恢复
                                    </a>
                                    <?php endif; ?>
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
                    <a href="?page=1<?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">首页</a>
                    <a href="?page=<?php echo $page - 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">上一页</a>
                    <?php endif; ?>
                    
                    <span class="px-3 py-1 border border-primary bg-primary text-white rounded text-sm"><?php echo $page; ?></span>
                    
                    <?php if ($page < $totalPages): ?>
                    <a href="?page=<?php echo $page + 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">下一页</a>
                    <a href="?page=<?php echo $totalPages; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">末页</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>
    
    <!-- 添加管理员弹窗（修改：背景层+内容层分离，添加指定类） -->
    <div id="add-admin-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg max-w-lg w-full mx-4 shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">添加管理员</h3>
                <button id="close-add-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="add_admin" value="1">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="loginName" class="block text-sm font-medium text-gray-700 mb-1">登录名 <span class="text-danger">*</span></label>
                        <input type="text" id="loginName" name="loginName" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="adminName" class="block text-sm font-medium text-gray-700 mb-1">管理员姓名 <span class="text-danger">*</span></label>
                        <input type="text" id="adminName" name="adminName" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="password" class="block text-sm font-medium text-gray-700 mb-1">密码</label>
                        <input type="password" id="password" name="password"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <p class="text-xs text-gray-500 mt-1">不填写默认密码为123456</p>
                    </div>
                    
                    <div>
                        <label for="phoneNumber" class="block text-sm font-medium text-gray-700 mb-1">联系电话</label>
                        <input type="text" id="phoneNumber" name="phoneNumber"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="id_card" class="block text-sm font-medium text-gray-700 mb-1">身份证号码</label>
                        <input type="text" id="id_card" name="id_card"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="expirationDate" class="block text-sm font-medium text-gray-700 mb-1">到期时间</label>
                        <input type="date" id="expirationDate" name="expirationDate"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <p class="text-xs text-gray-500 mt-1">不填写表示永远不过期</p>
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="adminType" class="block text-sm font-medium text-gray-700 mb-1">管理员类型 <span class="text-danger">*</span></label>
                        <select id="adminType" name="adminType" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <?php foreach ($adminTypes as $typeNo => $typeName): ?>
                                <?php if ($typeNo > 1): ?>
                                    <option value="<?php echo $typeNo; ?>"><?php echo htmlspecialchars($typeName); ?></option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="campusId" class="block text-sm font-medium text-gray-700 mb-1">所属校区</label>
                        <select id="campusId" name="campusId"
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">未分配</option>
                            <?php foreach ($campuses as $campus): ?>
                            <option value="<?php echo $campus['id']; ?>"><?php echo htmlspecialchars($campus['campusName']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <div class="mb-4">
                    <label class="flex items-center">
                        <input type="checkbox" name="formalEmployee" value="1" 
                               class="mr-2">
                        <span class="text-sm text-gray-700">是否为正式员工（不勾选则为试用期）</span>
                    </label>
                </div>
                
                <div class="mb-6">
                    <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-add" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">添加管理员</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- 编辑管理员弹窗（修改：背景层+内容层分离，添加指定类） -->
    <div id="edit-admin-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg max-w-lg w-full mx-4 shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">编辑管理员</h3>
                <button id="close-edit-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="edit_admin" value="1">
                <input type="hidden" id="edit-id" name="id" value="">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">登录名</label>
                        <input type="text" id="edit-loginName" readonly
                               class="w-full px-3 py-2 border border-gray-300 bg-gray-100 rounded">
                        <p class="text-xs text-gray-500 mt-1">登录名不可修改</p>
                    </div>
                    
                    <div>
                        <label for="edit-adminName" class="block text-sm font-medium text-gray-700 mb-1">管理员姓名 <span class="text-danger">*</span></label>
                        <input type="text" id="edit-adminName" name="adminName" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-password" class="block text-sm font-medium text-gray-700 mb-1">密码</label>
                        <input type="password" id="edit-password" name="password"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <p class="text-xs text-gray-500 mt-1">不填写则保持原密码</p>
                    </div>
                    
                    <div>
                        <label for="edit-phoneNumber" class="block text-sm font-medium text-gray-700 mb-1">联系电话</label>
                        <input type="text" id="edit-phoneNumber" name="phoneNumber"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-id_card" class="block text-sm font-medium text-gray-700 mb-1">身份证号码</label>
                        <input type="text" id="edit-id_card" name="id_card"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="edit-expirationDate" class="block text-sm font-medium text-gray-700 mb-1">到期时间</label>
                        <input type="date" id="edit-expirationDate" name="expirationDate"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <p class="text-xs text-gray-500 mt-1">不填写表示永远不过期</p>
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-adminType" class="block text-sm font-medium text-gray-700 mb-1">管理员类型 <span class="text-danger">*</span></label>
                        <select id="edit-adminType" name="adminType" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <?php foreach ($adminTypes as $typeNo => $typeName): ?>
                                <option value="<?php echo $typeNo; ?>"><?php echo htmlspecialchars($typeName); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p id="edit-type-warning" class="text-xs text-orange-500 mt-1 hidden">您不能修改自己的管理员级别</p>
                    </div>
                    
                    <div>
                        <label for="edit-campusId" class="block text-sm font-medium text-gray-700 mb-1">所属校区</label>
                        <select id="edit-campusId" name="campusId"
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">未分配</option>
                            <?php foreach ($campuses as $campus): ?>
                            <option value="<?php echo $campus['id']; ?>"><?php echo htmlspecialchars($campus['campusName']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <div class="mb-4">
                    <label class="flex items-center">
                        <input type="checkbox" id="edit-formalEmployee" name="formalEmployee" value="1" 
                               class="mr-2">
                        <span class="text-sm text-gray-700">是否为正式员工（不勾选则为试用期）</span>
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

    <script>
        // DOM元素
        const userMenuButton = document.getElementById('user-menu-button');
        const userMenu = document.getElementById('user-menu');
        
        // 模态框元素
        const addAdminBtn = document.getElementById('add-admin-btn');
        const addAdminModal = document.getElementById('add-admin-modal');
        const closeAddModal = document.getElementById('close-add-modal');
        const cancelAdd = document.getElementById('cancel-add');
        
        const editAdminModal = document.getElementById('edit-admin-modal');
        const closeEditModal = document.getElementById('close-edit-modal');
        const cancelEdit = document.getElementById('cancel-edit');
        const editButtons = document.querySelectorAll('.edit-admin');
        
        // 当前管理员ID（用于判断是否编辑自身）
        const currentAdminId = <?php echo $currentAdminId; ?>;
        // 动态获取的管理员类型（用于JS验证）
        const adminTypes = <?php echo json_encode($adminTypes); ?>;
        
        // 用户菜单切换
        userMenuButton.addEventListener('click', () => {
            userMenu.classList.toggle('hidden');
        });
        
        // 点击外部关闭用户菜单（不影响弹窗）
        document.addEventListener('click', e => {
            if (!userMenuButton.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
            // 【关键】删除点击弹窗背景关闭的逻辑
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
        
        // 添加管理员模态框：仅支持“×”和“取消”关闭
        addAdminBtn.addEventListener('click', () => showModal(addAdminModal));
        closeAddModal.addEventListener('click', () => hideModal(addAdminModal));
        cancelAdd.addEventListener('click', () => hideModal(addAdminModal));
        
        // 编辑管理员模态框：仅支持“×”和“取消”关闭，保留原业务逻辑
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                const adminData = {
                    id: button.dataset.id,
                    loginname: button.dataset.loginname,
                    adminname: button.dataset.adminname,
                    admintype: parseInt(button.dataset.admintype),
                    admintypename: button.dataset.admintypename,
                    campusid: button.dataset.campusid,
                    idcard: button.dataset.idcard,
                    phonenumber: button.dataset.phonenumber,
                    formalemployee: button.dataset.formalemployee,
                    expirationdate: button.dataset.expirationdate,
                    remark: button.dataset.remark
                };
                
                // 填充表单数据
                document.getElementById('edit-id').value = adminData.id;
                document.getElementById('edit-loginName').value = adminData.loginname;
                document.getElementById('edit-adminName').value = adminData.adminname;
                
                // 处理编辑自身的类型限制（1级管理员不能修改自己的类型）
                const typeSelect = document.getElementById('edit-adminType');
                const typeWarning = document.getElementById('edit-type-warning');
                
                if (adminData.id == currentAdminId) {
                    // 编辑自身：固定类型为1级，禁用下拉框
                    typeSelect.value = 1;
                    typeSelect.disabled = true;
                    typeWarning.classList.remove('hidden');
                } else {
                    // 编辑其他管理员：默认选中当前类型，启用下拉框，仅显示adminTypeNo>1的选项
                    typeSelect.value = adminData.admintype;
                    typeSelect.disabled = false;
                    typeWarning.classList.add('hidden');
                    
                    // 移除1级选项（避免普通管理员被改为1级）
                    Array.from(typeSelect.options).forEach(option => {
                        if (parseInt(option.value) === 1) {
                            option.style.display = 'none';
                        } else {
                            option.style.display = '';
                        }
                    });
                }
                
                // 填充其他表单数据
                document.getElementById('edit-campusId').value = adminData.campusid || '';
                document.getElementById('edit-id_card').value = adminData.idcard || '';
                document.getElementById('edit-phoneNumber').value = adminData.phonenumber || '';
                document.getElementById('edit-formalEmployee').checked = adminData.formalemployee == 1;
                document.getElementById('edit-expirationDate').value = adminData.expirationdate || '';
                document.getElementById('edit-remark').value = adminData.remark || '';
                
                showModal(editAdminModal);
            });
        });
        
        // 编辑弹窗关闭事件：仅支持“×”和“取消”
        closeEditModal.addEventListener('click', () => hideModal(editAdminModal));
        cancelEdit.addEventListener('click', () => hideModal(editAdminModal));
        
        // 【新增】ESC键关闭弹窗功能
        document.addEventListener('keydown', (e) => {
            // ESC键的keyCode为27
            if (e.keyCode === 27) {
                // 检查添加弹窗是否显示（无hidden类则为显示状态）
                if (!addAdminModal.classList.contains('hidden')) {
                    hideModal(addAdminModal);
                }
                // 检查编辑弹窗是否显示（无hidden类则为显示状态）
                else if (!editAdminModal.classList.contains('hidden')) {
                    hideModal(editAdminModal);
                }
            }
        });
    </script>
	<!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
            <?php include '../public/copyright.php'; ?>
        </div>
    </footer>
</body>
</html>