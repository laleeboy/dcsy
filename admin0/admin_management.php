<?php
session_start();

// 新增：获取客户端IP地址（处理代理场景）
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

// 权限验证 - 只有0级管理员可以访问
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../login.php");
    exit();
}

$adminInfo = $_SESSION['admin_info'];
$currentAdminId = $adminInfo['id']; // 当前操作人ID
$clientIP = getClientIP(); // 操作IP
$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '未知设备'; // 设备信息

if ($adminInfo['adminType'] != 0) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='admin0_dashboard.php';</script>";
    exit();
}

// 引入数据库连接文件（使用mysqli连接）
include '../db_connection.php';

// 新增：日志记录通用函数（避免代码重复）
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

// 处理添加管理员
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_admin'])) {
    $loginName = trim($_POST['loginName']);
    $adminName = trim($_POST['adminName']);
    $adminType = (int)$_POST['adminType'];
    $campusId = !empty($_POST['campusId']) ? (int)$_POST['campusId'] : NULL;
    $loginPassword = empty($_POST['password']) ? '123456' : trim($_POST['password']);
    //$loginPassword = password_hash($password, PASSWORD_DEFAULT);
    $isHide = 0; // 默认不删除
    $idCard = trim($_POST['id_card']);
    $phoneNumber = trim($_POST['phoneNumber']);
    $formalEmployee = isset($_POST['formalEmployee']) ? 1 : 0; // 处理布尔值
    $expirationDate = !empty($_POST['expirationDate']) ? $_POST['expirationDate'] : NULL;
    $remark = trim($_POST['remark']);
    
    // 验证输入
    if (empty($loginName) || empty($adminName) || !in_array($adminType, [1, 2, 10, 11])) {
        $error = "请填写所有必填字段，且管理员类型选择有效选项";
        // 新增：记录添加失败日志
        $logContent = "添加管理员失败：{$error}（登录名：{$loginName}，姓名：{$adminName}）";
        recordOperationLog($conn, $currentAdminId, '添加', $logContent, 0, $clientIP, $userAgent);
    } else {
        // 检查登录名是否已存在
        $checkSql = "SELECT id FROM admin_info WHERE loginName = ?";
        $checkStmt = $conn->prepare($checkSql);
        $checkStmt->bind_param("s", $loginName);
        $checkStmt->execute();
        $checkResult = $checkStmt->get_result();
        
        if ($checkResult->num_rows > 0) {
            $error = "登录名已存在，请使用其他登录名";
            $checkStmt->close();
            // 新增：记录添加失败日志
            $logContent = "添加管理员失败：{$error}（登录名：{$loginName}，姓名：{$adminName}）";
            recordOperationLog($conn, $currentAdminId, '添加', $logContent, 0, $clientIP, $userAgent);
        } else {
            $checkStmt->close();
            
            // 插入新管理员
            $sql = "INSERT INTO admin_info (loginName, loginPassword, adminName, adminType, campusId, isHide, 
                    id_card, phoneNumber, formalEmployee, expirationDate, remark, createTime) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("sssiiississ", $loginName, $loginPassword, $adminName, $adminType, $campusId, $isHide,
                            $idCard, $phoneNumber, $formalEmployee, $expirationDate, $remark);
            
            if ($stmt->execute()) {
                $newAdminId = $stmt->insert_id; // 获取新管理员ID
                $success = "管理员添加成功，默认密码为123456";
                $stmt->close();
                // 新增：记录添加成功日志
                $logContent = "添加管理员成功（ID：{$newAdminId}，登录名：{$loginName}，姓名：{$adminName}，类型：{$adminType}）";
                recordOperationLog($conn, $currentAdminId, '添加', $logContent, 1, $clientIP, $userAgent);
            } else {
                $error = "添加管理员失败: " . $conn->error;
                $stmt->close();
                // 新增：记录添加失败日志
                $logContent = "添加管理员失败：{$error}（登录名：{$loginName}，姓名：{$adminName}）";
                recordOperationLog($conn, $currentAdminId, '添加', $logContent, 0, $clientIP, $userAgent);
            }
        }
    }
}

// 处理修改管理员
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_admin'])) {
    $id = (int)$_POST['id'];
    $adminName = trim($_POST['adminName']);
    $adminType = (int)$_POST['adminType'];
    $campusId = !empty($_POST['campusId']) ? (int)$_POST['campusId'] : NULL;
	$loginPassword = empty($_POST['password']) ? '123456' : trim($_POST['password']);
    //$loginPassword = password_hash($password, PASSWORD_DEFAULT);
    $idCard = trim($_POST['id_card']);
    $phoneNumber = trim($_POST['phoneNumber']);
    $formalEmployee = isset($_POST['formalEmployee']) ? 1 : 0; // 处理布尔值
    $expirationDate = !empty($_POST['expirationDate']) ? $_POST['expirationDate'] : NULL;
    $remark = trim($_POST['remark']);
    
    // 新增：先获取被编辑管理员的登录名（用于日志内容）
    $getAdminSql = "SELECT loginName FROM admin_info WHERE id = ?";
    $getAdminStmt = $conn->prepare($getAdminSql);
    $getAdminStmt->bind_param("i", $id);
    $getAdminStmt->execute();
    $getAdminResult = $getAdminStmt->get_result();
    $loginName = '未知登录名';
    if ($getAdminResult->num_rows > 0) {
        $adminRow = $getAdminResult->fetch_assoc();
        $loginName = $adminRow['loginName'];
    }
    $getAdminStmt->close();
    
    // 验证输入
    if (empty($adminName) || !in_array($adminType, [1, 2, 10, 11])) {
        $error = "请填写管理员姓名，且管理员类型选择有效选项";
        // 新增：记录编辑失败日志
        $logContent = "编辑管理员失败：{$error}（ID：{$id}，登录名：{$loginName}）";
        recordOperationLog($conn, $currentAdminId, '编辑', $logContent, 0, $clientIP, $userAgent);
    } else {
        // 构建更新语句
        if (!empty($_POST['password'])) {
            //$loginPassword = password_hash(trim($_POST['password']), PASSWORD_DEFAULT);
            $sql = "UPDATE admin_info SET adminName = ?, adminType = ?, campusId = ?, loginPassword = ?,
                    id_card = ?, phoneNumber = ?, formalEmployee = ?, expirationDate = ?, remark = ? 
                    WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("siisissisi", $adminName, $adminType, $campusId, $loginPassword,
                            $idCard, $phoneNumber, $formalEmployee, $expirationDate, $remark, $id);
        } else {
            $sql = "UPDATE admin_info SET adminName = ?, adminType = ?, campusId = ?,
                    id_card = ?, phoneNumber = ?, formalEmployee = ?, expirationDate = ?, remark = ? 
                    WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("siisissii", $adminName, $adminType, $campusId,
                            $idCard, $phoneNumber, $formalEmployee, $expirationDate, $remark, $id);
        }
        
        if ($stmt->execute()) {
            $success = "管理员信息更新成功";
            $stmt->close();
            // 新增：记录编辑成功日志（包含关键修改项）
            $passwordLog = !empty($_POST['password']) ? "，已重置密码" : "";
            $logContent = "编辑管理员成功（ID：{$id}，登录名：{$loginName}，姓名：{$adminName}，类型：{$adminType}{$passwordLog}）";
            recordOperationLog($conn, $currentAdminId, '编辑', $logContent, 1, $clientIP, $userAgent);
        } else {
            $error = "更新管理员信息失败: " . $conn->error;
            $stmt->close();
            // 新增：记录编辑失败日志
            $logContent = "编辑管理员失败：{$error}（ID：{$id}，登录名：{$loginName}，姓名：{$adminName}）";
            recordOperationLog($conn, $currentAdminId, '编辑', $logContent, 0, $clientIP, $userAgent);
        }
    }
}

// 处理删除管理员（设置isHide为true）
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    
    // 新增：先获取被删除管理员的基本信息（用于日志）
    $getAdminSql = "SELECT loginName, adminName, adminType FROM admin_info WHERE id = ?";
    $getAdminStmt = $conn->prepare($getAdminSql);
    $getAdminStmt->bind_param("i", $id);
    $getAdminStmt->execute();
    $getAdminResult = $getAdminStmt->get_result();
    $loginName = '未知登录名';
    $adminName = '未知姓名';
    $adminType = '未知类型';
    if ($getAdminResult->num_rows > 0) {
        $adminRow = $getAdminResult->fetch_assoc();
        $loginName = $adminRow['loginName'];
        $adminName = $adminRow['adminName'];
        $adminType = $adminRow['adminType'];
    }
    $getAdminStmt->close();
    
    // 不能删除0级管理员
    $checkSql = "SELECT adminType FROM admin_info WHERE id = ?";
    $checkStmt = $conn->prepare($checkSql);
    $checkStmt->bind_param("i", $id);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    
    if ($checkResult->num_rows > 0) {
        $row = $checkResult->fetch_assoc();
        if ($row['adminType'] == 0) {
            $error = "不能删除0级管理员";
            // 新增：记录删除失败日志
            $logContent = "删除管理员失败：{$error}（ID：{$id}，登录名：{$loginName}，姓名：{$adminName}）";
            recordOperationLog($conn, $currentAdminId, '删除', $logContent, 0, $clientIP, $userAgent);
        } else {
            // 执行删除（设置isHide为1）
            $sql = "UPDATE admin_info SET isHide = 1 WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            
            if ($stmt->execute()) {
                $success = "管理员已成功删除";
                $stmt->close();
                // 新增：记录删除成功日志
                $logContent = "删除管理员成功（ID：{$id}，登录名：{$loginName}，姓名：{$adminName}，类型：{$adminType}）";
                recordOperationLog($conn, $currentAdminId, '删除', $logContent, 1, $clientIP, $userAgent);
            } else {
                $error = "删除管理员失败: " . $conn->error;
                $stmt->close();
                // 新增：记录删除失败日志
                $logContent = "删除管理员失败：{$error}（ID：{$id}，登录名：{$loginName}，姓名：{$adminName}）";
                recordOperationLog($conn, $currentAdminId, '删除', $logContent, 0, $clientIP, $userAgent);
            }
        }
    } else {
        $error = "管理员不存在";
        // 新增：记录删除失败日志
        $logContent = "删除管理员失败：{$error}（ID：{$id}）";
        recordOperationLog($conn, $currentAdminId, '删除', $logContent, 0, $clientIP, $userAgent);
    }
    $checkStmt->close();
}

// 恢复管理员（设置isHide为false）
if (isset($_GET['restore']) && is_numeric($_GET['restore'])) {
    $id = (int)$_GET['restore'];
    
    // 新增：先获取被恢复管理员的基本信息（用于日志）
    $getAdminSql = "SELECT loginName, adminName, adminType FROM admin_info WHERE id = ?";
    $getAdminStmt = $conn->prepare($getAdminSql);
    $getAdminStmt->bind_param("i", $id);
    $getAdminStmt->execute();
    $getAdminResult = $getAdminStmt->get_result();
    $loginName = '未知登录名';
    $adminName = '未知姓名';
    $adminType = '未知类型';
    if ($getAdminResult->num_rows > 0) {
        $adminRow = $getAdminResult->fetch_assoc();
        $loginName = $adminRow['loginName'];
        $adminName = $adminRow['adminName'];
        $adminType = $adminRow['adminType'];
    }
    $getAdminStmt->close();
    
    $sql = "UPDATE admin_info SET isHide = 0 WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $id);
    
    if ($stmt->execute()) {
        $success = "管理员已成功恢复";
        $stmt->close();
        // 新增：记录恢复成功日志
        $logContent = "恢复管理员成功（ID：{$id}，登录名：{$loginName}，姓名：{$adminName}，类型：{$adminType}）";
        recordOperationLog($conn, $currentAdminId, '恢复', $logContent, 1, $clientIP, $userAgent);
    } else {

        $error = "恢复管理员失败: " . $conn->error;
        $stmt->close();
        // 新增：记录恢复失败日志
        $logContent = "恢复管理员失败：{$error}（ID：{$id}，登录名：{$loginName}，姓名：{$adminName}）";
        recordOperationLog($conn, $currentAdminId, '恢复', $logContent, 0, $clientIP, $userAgent);
    }
}

// 获取所有校区（用于下拉选择）
$campuses = [];
$sqlCampuses = "SELECT id, campusName FROM campus_info WHERE isHide = 0 ORDER BY campusName";
$resultCampuses = $conn->query($sqlCampuses);
if ($resultCampuses) {
    while ($row = $resultCampuses->fetch_assoc()) {
        $campuses[] = $row;
    }
    $resultCampuses->close();
}

// 获取所有管理员类型（从admin_type表）
$adminTypes = [];
$sqlAdminTypes = "SELECT adminTypeNo, adminTypeName FROM admin_type ORDER BY adminTypeNo";
$resultAdminTypes = $conn->query($sqlAdminTypes);
if ($resultAdminTypes) {
    while ($row = $resultAdminTypes->fetch_assoc()) {
        $adminTypes[$row['adminTypeNo']] = $row['adminTypeName'];
    }
    $resultAdminTypes->close();
}

// 分页处理
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// 搜索功能
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$searchCondition = '';
if (!empty($search)) {
    $searchCondition = "AND (loginName LIKE '%$search%' OR adminName LIKE '%$search%' OR phoneNumber LIKE '%$search%')";
}

// 获取管理员总数
$sqlCount = "SELECT COUNT(*) AS total FROM admin_info WHERE 1=1 $searchCondition";
$resultCount = $conn->query($sqlCount);
$total = 0;
if ($resultCount) {
    $rowCount = $resultCount->fetch_assoc();
    $total = (int)$rowCount['total'];
    $resultCount->close();
}

// 计算总页数
$totalPages = ceil($total / $limit);

// 获取当前页的管理员列表
$admins = [];
$sql = "SELECT a.*, c.campusName 
        FROM admin_info a 
        LEFT JOIN campus_info c ON a.campusId = c.id 
        WHERE 1=1 $searchCondition 
        ORDER BY a.id DESC 
        LIMIT $limit OFFSET $offset";
$result = $conn->query($sql);
if ($result) {
    while ($row = $result->fetch_assoc()) {
        // 处理到期状态
        $currentDate = date('Y-m-d');
        if ($row['expirationDate'] === NULL) {
            $row['expire_status_text'] = '永久有效';
            $row['expire_status_class'] = 'bg-green-100 text-green-800';
        } else {
            if ($row['expirationDate'] < $currentDate) {
                $row['expire_status_text'] = '已过期';
                $row['expire_status_class'] = 'bg-red-100 text-red-800';
            } elseif (strtotime($row['expirationDate']) <= strtotime("+30 days", strtotime($currentDate))) {
                $row['expire_status_text'] = '即将过期（30天内）';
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
        $row['admin_type_name'] = $adminTypes[$row['adminType']] ?? '未知类型';
        
        $admins[] = $row;
    }
    $result->close();
}

// 关闭数据库连接
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>管理员管理</title>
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
                <!-- 左侧Logo（移除侧边栏切换按钮） -->
                <div class="flex items-center">
     <!-- 返回0级管理员控制台首页链接 -->
                    <a href="admin0_dashboard.php" class="text-primary hover:text-primary/80 flex items-center text-sm">
                        <i class="fa fa-angle-left mr-1"></i>
                        返回0级管理员控制台首页
                    </a>               <div class="flex items-center">
                        <i class="fa fa-users-cog text-primary text-2xl mr-2"></i>
                        <span class="text-xl font-bold text-gray-800">管理员管理系统</span>
                    </div>
                </div>
                
                <!-- 右侧用户信息 -->
                <div class="flex items-center">
                    <div class="relative ml-3">
                        <div>
                            <button id="user-menu-button" class="flex items-center max-w-xs rounded-full text-sm focus:outline-none">
                                <img class="h-8 w-8 rounded-full object-cover" src="https://picsum.photos/id/1005/40/40" alt="管理员头像">
                                <span class="ml-2 hidden md:block text-left">
                                    <span class="block font-medium text-gray-700"><?php echo htmlspecialchars($adminInfo['adminName']); ?></span>
                                    <span class="text-xs text-gray-500"><?php echo $adminTypes[$adminInfo['adminType']] ?? '管理员'; ?></span>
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

    <!-- 主内容区（移除左侧侧边栏，删除lg:ml-64边距） -->
    <main class="flex-1 p-4 sm:p-6 pt-20">
        <!-- 页面标题 -->
        <div class="mb-6">
            <h1 class="text-[clamp(1.5rem,3vw,2rem)] font-bold text-gray-800">管理员管理</h1>
            <p class="text-gray-500 mt-1">管理所有管理员账号，包括添加、编辑和删除操作</p>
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
        
        <!-- 功能区：添加返回链接 + 搜索框（恢复原样式） + 添加按钮 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 mb-6">
            <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                <!-- 左侧：返回链接 + 搜索框（恢复原设计：输入框+搜索按钮+清除按钮） -->
                <div class="flex items-center space-x-4 flex-1 min-w-[300px]">
                    
                    
                    <!-- 搜索框：恢复原样式（输入框+独立搜索按钮，支持点击提交） -->
                    <form method="get" class="flex items-center w-full max-w-md">
                        <input type="text" name="search" placeholder="搜索登录名、姓名或电话..." 
                               value="<?php echo htmlspecialchars($search); ?>"
                               class="flex-1 px-4 py-2 border border-gray-300 rounded-l-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                        <!-- 搜索按钮（可点击，平板友好） -->
                        <button type="submit" class="bg-primary text-white px-4 py-2 rounded-r-md hover:bg-primary/90 transition-colors">
                            <i class="fa fa-search mr-1"></i> 搜索
                        </button>
                        <!-- 清除按钮（有搜索内容时显示，可点击清除） -->
                        <?php if (!empty($search)): ?>
                        <a href="admin_management.php" class="ml-2 bg-gray-200 text-gray-700 px-3 py-2 rounded-md hover:bg-gray-300 transition-colors">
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
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">ID</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">登录名</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">管理员姓名</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">联系电话</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">所属校区</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">管理员类型</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">员工状态</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">到期时间</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">到期状态</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">账号状态</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">创建时间</th>
                            <th scope="col" class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($admins)): ?>
                        <tr>
                            <td colspan="12" class="px-6 py-10 text-center text-gray-500">
                                <?php echo empty($search) ? '暂无管理员数据' : '没有找到匹配的管理员'; ?>
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($admins as $admin): ?>
                        <tr class="hover:bg-gray-50 transition-colors">
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500"><?php echo $admin['id']; ?></td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900"><?php echo htmlspecialchars($admin['loginName']); ?></td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-800"><?php echo htmlspecialchars($admin['adminName']); ?></td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-800"><?php echo htmlspecialchars($admin['phoneNumber'] ?? ''); ?></td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-800"><?php echo htmlspecialchars($admin['campusName'] ?? '未分配'); ?></td>
                            <td class="px-6 py-4 whitespace-nowrap">
                                <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-blue-100 text-blue-800">
                                    <?php echo htmlspecialchars($admin['admin_type_name']); ?>
                                </span>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap">
                                <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full <?php echo $admin['formal_employee_class']; ?>">
                                    <?php echo $admin['formal_employee_show']; ?>
                                </span>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-800">
                                <?php echo $admin['expire_date_show']; ?>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap">
                                <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full <?php echo $admin['expire_status_class']; ?>">
                                    <?php echo $admin['expire_status_text']; ?>
                                </span>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap">
                                <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full <?php echo $admin['is_hide_class']; ?>">
                                    <?php echo $admin['is_hide_show']; ?>
                                </span>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500"><?php echo $admin['createTime']; ?></td>
                            <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                <?php if (!$admin['isHide']): ?>
                                    <button class="edit-admin text-primary hover:text-primary/80 mr-3" 
                                            data-id="<?php echo $admin['id']; ?>"
                                            data-loginname="<?php echo htmlspecialchars($admin['loginName']); ?>"
                                            data-adminname="<?php echo htmlspecialchars($admin['adminName']); ?>"
                                            data-admintype="<?php echo $admin['adminType']; ?>"
                                            data-campusid="<?php echo $admin['campusId']; ?>"
                                            data-idcard="<?php echo htmlspecialchars($admin['id_card'] ?? ''); ?>"
                                            data-phonenumber="<?php echo htmlspecialchars($admin['phoneNumber'] ?? ''); ?>"
                                            data-formalemployee="<?php echo $admin['formalEmployee']; ?>"
                                            data-expirationdate="<?php echo htmlspecialchars($admin['expirationDate'] ?? ''); ?>"
                                            data-remark="<?php echo htmlspecialchars($admin['remark'] ?? ''); ?>">
                                        <i class="fa fa-pencil mr-1"></i> 编辑
                                    </button>
                                    
                                    <?php if ($admin['adminType'] != 0): ?>
                                    <a href="?page=<?php echo $page; ?>&delete=<?php echo $admin['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                                       class="text-danger hover:text-danger/80"
                                       onclick="return confirm('确定要删除该管理员吗？删除后账号将无法使用！')">
                                        <i class="fa fa-trash mr-1"></i> 删除
                                    </a>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <a href="?page=<?php echo $page; ?>&restore=<?php echo $admin['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                                       class="text-success hover:text-success/80 mr-3"
                                       onclick="return confirm('确定要恢复该管理员吗？')">
                                        <i class="fa fa-undo mr-1"></i> 恢复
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
            <div class="px-5 py-4 bg-gray-50 border-t border-gray-200 flex items-center justify-between">
                <div class="flex-1 flex justify-between sm:hidden">
                    <?php if ($page > 1): ?>
                    <a href="?page=<?php echo $page - 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" class="relative inline-flex items-center px-4 py-2 border border-gray-300 text-sm font-medium rounded-md text-gray-700 bg-white hover:bg-gray-50">
                        上一页
                    </a>
                    <?php endif; ?>
                    
                    <?php if ($page < $totalPages): ?>
                    <a href="?page=<?php echo $page + 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" class="ml-3 relative inline-flex items-center px-4 py-2 border border-gray-300 text-sm font-medium rounded-md text-gray-700 bg-white hover:bg-gray-50">
                        下一页
                    </a>
                    <?php endif; ?>
                </div>
                
                <div class="hidden sm:flex-1 sm:flex sm:items-center sm:justify-between">
                    <div>
                        <p class="text-sm text-gray-700">
                            显示第 <span class="font-medium"><?php echo $offset + 1; ?></span> 到 <span class="font-medium"><?php echo min($offset + $limit, $total); ?></span> 条，共 <span class="font-medium"><?php echo $total; ?></span> 条记录
                        </p>
                    </div>
                    
                    <div>
                        <nav class="relative z-0 inline-flex rounded-md shadow-sm -space-x-px" aria-label="Pagination">
                            <?php if ($page > 1): ?>
                            <a href="?page=1<?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" class="relative inline-flex items-center px-2 py-2 rounded-l-md border border-gray-300 bg-white text-sm font-medium text-gray-500 hover:bg-gray-50">
                                <span class="sr-only">首页</span>
                                <i class="fa fa-angle-double-left"></i>
                            </a>
                            <a href="?page=<?php echo $page - 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" class="relative inline-flex items-center px-2 py-2 border border-gray-300 bg-white text-sm font-medium text-gray-500 hover:bg-gray-50">
                                <span class="sr-only">上一页</span>
                                <i class="fa fa-angle-left"></i>
                            </a>
                            <?php endif; ?>
                            
                            <?php 
                            $startPage = max(1, $page - 2);
                            $endPage = min($totalPages, $startPage + 4);
                            
                            if ($startPage > 1) {
                                echo '<span class="relative inline-flex items-center px-4 py-2 border border-gray-300 bg-white text-sm font-medium text-gray-700">...</span>';
                            }
                            
                            for ($i = $startPage; $i <= $endPage; $i++) {
                                if ($i == $page) {
                                    echo '<a href="?page=' . $i . (!empty($search) ? '&search=' . urlencode($search) : '') . '" aria-current="page" class="z-10 bg-primary text-white relative inline-flex items-center px-4 py-2 border border-primary text-sm font-medium">' . $i . '</a>';
                                } else {
                                    echo '<a href="?page=' . $i . (!empty($search) ? '&search=' . urlencode($search) : '') . '" class="bg-white border-gray-300 text-gray-500 hover:bg-gray-50 relative inline-flex items-center px-4 py-2 border text-sm font-medium">' . $i . '</a>';
                                }
                            }
                            
                            if ($endPage < $totalPages) {
                                echo '<span class="relative inline-flex items-center px-4 py-2 border border-gray-300 bg-white text-sm font-medium text-gray-700">...</span>';
                            }
                            ?>
                            
                            <?php if ($page < $totalPages): ?>
                            <a href="?page=<?php echo $page + 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" class="relative inline-flex items-center px-2 py-2 border border-gray-300 bg-white text-sm font-medium text-gray-500 hover:bg-gray-50">
                                <span class="sr-only">下一页</span>
                                <i class="fa fa-angle-right"></i>
                            </a>
                            <a href="?page=<?php echo $totalPages; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" class="relative inline-flex items-center px-2 py-2 rounded-r-md border border-gray-300 bg-white text-sm font-medium text-gray-500 hover:bg-gray-50">
                                <span class="sr-only">末页</span>
                                <i class="fa fa-angle-double-right"></i>
                            </a>
                            <?php endif; ?>
                        </nav>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>
    
    <!-- 添加管理员弹窗（修改：添加modal-backdrop和modal-content类，确保层级） -->
    <div id="add-admin-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="absolute inset-0 bg-gray-900 bg-opacity-50 modal-backdrop"></div>
        <div class="relative bg-white rounded-lg max-w-2xl w-full mx-4 shadow-xl modal-content">
            <div class="p-6">
                <div class="flex justify-between items-center mb-4">
                    <h3 class="text-lg font-medium text-gray-800">添加管理员</h3>
                    <button id="close-add-modal" class="text-gray-400 hover:text-gray-500">
                        <i class="fa fa-times"></i>
                    </button>
                </div>
                
                <form method="post">
                    <input type="hidden" name="add_admin" value="1">
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="loginName" class="block text-sm font-medium text-gray-700 mb-1">登录名 <span class="text-danger">*</span></label>
                            <input type="text" id="loginName" name="loginName" required
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                   placeholder="建议使用手机号码">
                        </div>
                        
                        <div>
                            <label for="adminName" class="block text-sm font-medium text-gray-700 mb-1">管理员姓名 <span class="text-danger">*</span></label>
                            <input type="text" id="adminName" name="adminName" required
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                        </div>
                    </div>
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="password" class="block text-sm font-medium text-gray-700 mb-1">密码</label>
                            <input type="password" id="password" name="password"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                            <p class="text-xs text-gray-500 mt-1">不填写默认密码为123456</p>
                        </div>
                        
                        <div>
                            <label for="phoneNumber" class="block text-sm font-medium text-gray-700 mb-1">联系电话</label>
                            <input type="text" id="phoneNumber" name="phoneNumber"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                        </div>
                    </div>
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="id_card" class="block text-sm font-medium text-gray-700 mb-1">身份证号码</label>
                            <input type="text" id="id_card" name="id_card"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                        </div>
                        
                        <div>
                            <label for="expirationDate" class="block text-sm font-medium text-gray-700 mb-1">到期时间</label>
                            <input type="date" id="expirationDate" name="expirationDate"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                            <p class="text-xs text-gray-500 mt-1">不填写表示永远不过期</p>
                        </div>
                    </div>
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="adminType" class="block text-sm font-medium text-gray-700 mb-1">管理员类型 <span class="text-danger">*</span></label>
                            <select id="adminType" name="adminType" required
                                    class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                                <?php foreach ($adminTypes as $typeNo => $typeName): ?>
                                    <?php if ($typeNo != 0): // 不允许添加0级管理员 ?>
                                    <option value="<?php echo $typeNo; ?>"><?php echo htmlspecialchars($typeName); ?></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div>
                            <label for="campusId" class="block text-sm font-medium text-gray-700 mb-1">所属校区</label>
                            <select id="campusId" name="campusId"
                                    class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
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
                                   class="form-checkbox h-5 w-5 text-primary rounded focus:ring-primary">
                            <span class="ml-2 text-sm text-gray-700">是否为正式员工（不勾选则为试用期）</span>
                        </label>
                    </div>
                    
                    <div class="mb-6">
                        <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                        <textarea id="remark" name="remark" rows="3"
                                  class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"></textarea>
                    </div>
                    
                    <div class="flex justify-end space-x-3">
                        <button type="button" id="cancel-add" class="btn btn-secondary">取消</button>
                        <button type="submit" class="btn btn-primary">添加管理员</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- 编辑管理员弹窗（修改：添加modal-backdrop和modal-content类，确保层级） -->
    <div id="edit-admin-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="absolute inset-0 bg-gray-900 bg-opacity-50 modal-backdrop"></div>
        <div class="relative bg-white rounded-lg max-w-2xl w-full mx-4 shadow-xl modal-content">
            <div class="p-6">
                <div class="flex justify-between items-center mb-4">
                    <h3 class="text-lg font-medium text-gray-800">编辑管理员</h3>
                    <button id="close-edit-modal" class="text-gray-400 hover:text-gray-500">
                        <i class="fa fa-times"></i>
                    </button>
                </div>
                
                <form method="post">
                    <input type="hidden" name="edit_admin" value="1">
                    <input type="hidden" id="edit-id" name="id" value="">
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">登录名</label>
                            <input type="text" id="edit-loginName" readonly
                                   class="w-full px-3 py-2 border border-gray-300 bg-gray-100 rounded-md focus:outline-none">
                            <p class="text-xs text-gray-500 mt-1">登录名不可修改</p>
                        </div>
                        
                        <div>
                            <label for="edit-adminName" class="block text-sm font-medium text-gray-700 mb-1">管理员姓名 <span class="text-danger">*</span></label>
                            <input type="text" id="edit-adminName" name="adminName" required
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                        </div>
                    </div>
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="edit-password" class="block text-sm font-medium text-gray-700 mb-1">密码</label>
                            <input type="password" id="edit-password" name="password"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                            <p class="text-xs text-gray-500 mt-1">不填写则保持原密码</p>
                        </div>
                        
                        <div>
                            <label for="edit-phoneNumber" class="block text-sm font-medium text-gray-700 mb-1">联系电话</label>
                            <input type="text" id="edit-phoneNumber" name="phoneNumber"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                        </div>
                    </div>
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="edit-id_card" class="block text-sm font-medium text-gray-700 mb-1">身份证号码</label>
                            <input type="text" id="edit-id_card" name="id_card"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                        </div>
                        
                        <div>
                            <label for="edit-expirationDate" class="block text-sm font-medium text-gray-700 mb-1">到期时间</label>
                            <input type="date" id="edit-expirationDate" name="expirationDate"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                            <p class="text-xs text-gray-500 mt-1">不填写表示永远不过期</p>
                        </div>
                    </div>
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="edit-adminType" class="block text-sm font-medium text-gray-700 mb-1">管理员类型 <span class="text-danger">*</span></label>
                            <select id="edit-adminType" name="adminType" required
                                    class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                                <?php foreach ($adminTypes as $typeNo => $typeName): ?>
                                    <?php if ($typeNo != 0 || $adminInfo['adminType'] == 0): // 只有0级管理员可以编辑为0级 ?>
                                    <option value="<?php echo $typeNo; ?>"><?php echo htmlspecialchars($typeName); ?></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div>
                            <label for="edit-campusId" class="block text-sm font-medium text-gray-700 mb-1">所属校区</label>
                            <select id="edit-campusId" name="campusId"
                                    class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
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
                                   class="form-checkbox h-5 w-5 text-primary rounded focus:ring-primary">
                            <span class="ml-2 text-sm text-gray-700">是否为正式员工（不勾选则为试用期）</span>
                        </label>
                    </div>
                    
                    <div class="mb-6">
                        <label for="edit-remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                        <textarea id="edit-remark" name="remark" rows="3"
                                  class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"></textarea>
                    </div>
                    
                    <div class="flex justify-end space-x-3">
                        <button type="button" id="cancel-edit" class="btn btn-secondary">取消</button>
                        <button type="submit" class="btn btn-primary">保存修改</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        // DOM元素（移除侧边栏相关元素）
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
        
        // 用户菜单切换
        function toggleUserMenu() {
            userMenu.classList.toggle('hidden');
        }
        
        // 显示添加模态框
        function showAddModal() {
            addAdminModal.classList.remove('hidden');
            addAdminModal.classList.add('flex');
            document.body.classList.add('overflow-hidden'); // 禁止页面滚动
        }
        
        // 隐藏添加模态框（仅手动触发）
        function hideAddModal() {
            addAdminModal.classList.add('hidden');
            addAdminModal.classList.remove('flex');
            document.body.classList.remove('overflow-hidden'); // 恢复页面滚动
        }
        
        // 显示编辑模态框
        function showEditModal(adminData) {
            document.getElementById('edit-id').value = adminData.id;
            document.getElementById('edit-loginName').value = adminData.loginname;
            document.getElementById('edit-adminName').value = adminData.adminname;
            document.getElementById('edit-adminType').value = adminData.admintype;
            document.getElementById('edit-campusId').value = adminData.campusid || '';
            document.getElementById('edit-id_card').value = adminData.idcard || '';
            document.getElementById('edit-phoneNumber').value = adminData.phonenumber || '';
            document.getElementById('edit-formalEmployee').checked = adminData.formalemployee == 1;
            document.getElementById('edit-expirationDate').value = adminData.expirationdate || '';
            document.getElementById('edit-remark').value = adminData.remark || '';
            
            editAdminModal.classList.remove('hidden');
            editAdminModal.classList.add('flex');
            document.body.classList.add('overflow-hidden'); // 禁止页面滚动
        }
        
        // 隐藏编辑模态框（仅手动触发）
        function hideEditModal() {
            editAdminModal.classList.add('hidden');
            editAdminModal.classList.remove('flex');
            document.body.classList.remove('overflow-hidden'); // 恢复页面滚动
        }
        
        // 事件监听（移除侧边栏相关监听）
        userMenuButton.addEventListener('click', toggleUserMenu);
        
        // 点击外部关闭用户菜单（不影响弹窗）
        document.addEventListener('click', e => {
            if (!userMenuButton.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
            // 【关键修改】删除点击弹窗背景关闭的逻辑，确保弹窗只能手动关闭
            // 原代码中点击模态框背景关闭的逻辑已完全移除
        });
        
        // 添加管理员模态框事件（仅支持“×”和“取消”关闭）
        addAdminBtn.addEventListener('click', showAddModal);
        closeAddModal.addEventListener('click', hideAddModal);
        cancelAdd.addEventListener('click', hideAddModal);
        
        // 编辑管理员模态框事件（仅支持“×”和“取消”关闭）
        closeEditModal.addEventListener('click', hideEditModal);
        cancelEdit.addEventListener('click', hideEditModal);
        
        // 编辑按钮点击事件
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                const adminData = {
                    id: button.getAttribute('data-id'),
                    loginname: button.getAttribute('data-loginname'),
                    adminname: button.getAttribute('data-adminname'),
                    admintype: button.getAttribute('data-admintype'),
                    campusid: button.getAttribute('data-campusid'),
                    idcard: button.getAttribute('data-idcard'),
                    phonenumber: button.getAttribute('data-phonenumber'),
                    formalemployee: button.getAttribute('data-formalemployee'),
                    expirationdate: button.getAttribute('data-expirationdate'),
                    remark: button.getAttribute('data-remark')
                };
                showEditModal(adminData);
            });
        });
        
        // 【关键修改】移除所有自动关闭弹窗的逻辑（如键盘ESC、背景点击等）
        // 确保弹窗只能通过“关闭”或“取消”按钮手动关闭
        
        // 页面加载完成后执行
        document.addEventListener('DOMContentLoaded', () => {
            // 可以添加页面初始化逻辑
        });
    </script>
	<?php include '../public/copyright.php'; ?>
</body>
</html>