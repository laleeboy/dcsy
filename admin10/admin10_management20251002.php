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

// 获取管理员类型列表
$adminTypes = [];
$typeResult = $conn->query("SELECT adminTypeNo, adminTypeName FROM admin_type ORDER BY adminTypeNo");
if ($typeResult) {
    while ($row = $typeResult->fetch_assoc()) {
        $adminTypes[$row['adminTypeNo']] = $row['adminTypeName'];
    }
    $typeResult->close();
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

// 处理添加管理员
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_admin'])) {
    $loginName = trim($_POST['loginName']);
    $loginPassword = trim($_POST['loginPassword']);
    $adminName = trim($_POST['adminName']);
    $adminType = (int)$_POST['adminType'];
    $campusId = (int)$_POST['campusId'];
    $idCard = trim($_POST['id_card']);
    $phoneNumber = trim($_POST['phoneNumber']);
    $formalEmployee = isset($_POST['formalEmployee']) ? 1 : 0;
    $expirationDate = !empty($_POST['expirationDate']) ? $_POST['expirationDate'] : NULL;
    $remark = trim($_POST['remark']);
    
    // 密码处理 - 如果未填写则使用默认密码123456
    if (empty($loginPassword)) {
        $loginPassword = '123456';
    }
    // 加密密码（实际应用中应使用更安全的加密方式）
    //$encryptedPassword = md5($loginPassword);
	$encryptedPassword = $loginPassword;
    
    // 验证必填字段
    if (empty($loginName) || empty($adminName) || $adminType <= 0) {
        $error = "请填写所有必填字段";
        recordOperationLog($conn, $currentAdminId, '添加管理员', "添加管理员失败：{$error}（登录名：{$loginName}）", 0, $clientIP, $userAgent);
    } else {
        // 检查登录名是否已存在
        $checkStmt = $conn->prepare("SELECT id FROM admin_info WHERE loginName = ?");
        $checkStmt->bind_param("s", $loginName);
        $checkStmt->execute();
        $checkResult = $checkStmt->get_result();
        
        if ($checkResult->num_rows > 0) {
            $error = "登录名已存在，请使用其他登录名";
            recordOperationLog($conn, $currentAdminId, '添加管理员', "添加管理员失败：{$error}（登录名：{$loginName}）", 0, $clientIP, $userAgent);
        } else {
            // 权限检查：只能添加adminTypeNo大于10的管理员
            if ($adminType <= 10) {
                $error = "您只能只能添加权限级别大于10的管理员";
                recordOperationLog($conn, $currentAdminId, '添加管理员', "添加管理员失败：{$error}（登录名：{$loginName}，权限级别：{$adminType}）", 0, $clientIP, $userAgent);
            } else {
                // 插入新管理员
                $sql = "INSERT INTO admin_info (loginName, loginPassword, adminName, adminType, isHide, campusId, 
                        id_card, phoneNumber, formalEmployee, createTime, expirationDate, remark) 
                        VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, NOW(), ?, ?)";
                $stmt = $conn->prepare($sql);
                $stmt->bind_param("ssssississ", $loginName, $encryptedPassword, $adminName, $adminType, $campusId,
                                $idCard, $phoneNumber, $formalEmployee, $expirationDate, $remark);
                
                if ($stmt->execute()) {
                    $newAdminId = $stmt->insert_id;
                    $success = "管理员信息添加成功";
                    recordOperationLog($conn, $currentAdminId, '添加管理员', "添加管理员成功（ID：{$newAdminId}，登录名：{$loginName}，姓名：{$adminName}）", 1, $clientIP, $userAgent);
                } else {
                    $error = "添加管理员失败: " . $conn->error;
                    recordOperationLog($conn, $currentAdminId, '添加管理员', "添加管理员失败：{$error}（登录名：{$loginName}）", 0, $clientIP, $userAgent);
                }
                $stmt->close();
            }
        }
        $checkStmt->close();
    }
}

// 处理修改管理员
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_admin'])) {
    $id = (int)$_POST['id'];
    $adminName = trim($_POST['adminName']);
    $adminType = (int)$_POST['adminType'];
    $idCard = trim($_POST['id_card']);
    $phoneNumber = trim($_POST['phoneNumber']);
    $formalEmployee = isset($_POST['formalEmployee']) ? 1 : 0;
    $expirationDate = !empty($_POST['expirationDate']) ? $_POST['expirationDate'] : NULL;
    $remark = trim($_POST['remark']);
    $newPassword = trim($_POST['newPassword']);
    
    // 获取被编辑管理员的信息
    $getStmt = $conn->prepare("SELECT loginName, adminType, campusId FROM admin_info WHERE id = ?");
    $getStmt->bind_param("i", $id);
    $getStmt->execute();
    $getResult = $getStmt->get_result();
    
    if ($getResult->num_rows === 0) {
        $error = "管理员不存在";
        recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        $row = $getResult->fetch_assoc();
        $loginName = $row['loginName'];
        $originalAdminType = $row['adminType'];
        $adminCampusId = $row['campusId'];
        
        // 权限检查
        $canEdit = false;
        
        // 检查是否是自己
        if ($id == $currentAdminId) {
            $canEdit = true;
        } 
        // 检查是否是adminTypeNo大于10且是本校区的管理员
        elseif ($originalAdminType > 10 && $adminCampusId == $currentCampusId) {
            $canEdit = true;
        }
        
        if (!$canEdit) {
            $error = "您没有权限编辑此管理员信息";
            recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员失败：无权限（ID：{$id}，登录名：{$loginName}）", 0, $clientIP, $userAgent);
        } else {
            // 验证必填字段
            if (empty($adminName) || $adminType <= 0) {
                $error = "请填写所有必填字段";
                recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            } else {
                // 权限检查：只能修改为adminTypeNo大于10的管理员
                if ($adminType <= 10) {
                    $error = "您只能设置权限级别大于10的管理员";
                    recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员失败：{$error}（ID：{$id}，权限级别：{$adminType}）", 0, $clientIP, $userAgent);
                } else {
                    // 构建更新SQL和参数
                    $updateFields = [
                        "adminName = ?",
                        "adminType = ?",
                        "id_card = ?",
                        "phoneNumber = ?",
                        "formalEmployee = ?",
                        "expirationDate = ?",
                        "remark = ?"
                    ];
                    
                    $params = [
                        &$adminName,
                        &$adminType,
                        &$idCard,
                        &$phoneNumber,
                        &$formalEmployee,
                        &$expirationDate,
                        &$remark
                    ];
                    
                    $paramTypes = "sississ";
                    
                    // 如果填写了新密码，则更新密码
                    if (!empty($newPassword)) {
                        $updateFields[] = "loginPassword = ?";
                        $params[] = &$newPassword; // 直接使用明文密码，不加密
                        $paramTypes .= "s";
                    }
                    
                    // 添加WHERE条件参数
                    $params[] = &$id;
                    $paramTypes .= "i";
                    
                    // 构建完整SQL
                    $sql = "UPDATE admin_info SET " . implode(', ', $updateFields) . " WHERE id = ?";
                    
                    $stmt = $conn->prepare($sql);
                    
                    // 使用call_user_func_array确保参数正确绑定
                    call_user_func_array([$stmt, 'bind_param'], array_merge([$paramTypes], $params));
                    
                    if ($stmt->execute()) {
                        $affectedRows = $stmt->affected_rows;
                        if ($affectedRows > 0) {
                            $success = "管理员信息更新成功";
                            recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员成功（ID：{$id}，登录名：{$loginName}，姓名：{$adminName}）", 1, $clientIP, $userAgent);
                        } else if ($affectedRows == 0) {
                            $success = "未检测到信息变化，无需更新";
                        } else {
                            $error = "更新执行失败: 受影响行数异常";
                            recordOperationLog($conn, $currentAdminId, '编辑管理员', "更新异常：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
                        }
                    } else {
                        $error = "更新管理员信息失败: " . $stmt->error;
                        recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
                    }
                    $stmt->close();
                }
            }
        }
    }
    $getStmt->close();
}


// 处理删除管理员（逻辑删除，修改isHide字段）
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    
    // 不能删除自己
    if ($id == $currentAdminId) {
        $error = "不能删除当前登录的管理员";
        recordOperationLog($conn, $currentAdminId, '删除管理员', "删除管理员失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        $getStmt = $conn->prepare("SELECT loginName, adminName, adminType, campusId FROM admin_info WHERE id = ?");
        $getStmt->bind_param("i", $id);
        $getStmt->execute();
        $getResult = $getStmt->get_result();
        
        if ($getResult->num_rows === 0) {
            $error = "管理员不存在";
        } else {
            $row = $getResult->fetch_assoc();
            $loginName = $row['loginName'];
            $adminName = $row['adminName'];
            $adminType = $row['adminType'];
            $adminCampusId = $row['campusId'];
            
            // 权限检查：只能删除adminTypeNo大于10且是本校区的管理员
            if ($adminType > 10 && $adminCampusId == $currentCampusId) {
                $stmt = $conn->prepare("UPDATE admin_info SET isHide = 1 WHERE id = ?");
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    $success = "管理员已成功删除";
                    recordOperationLog($conn, $currentAdminId, '删除管理员', "删除管理员成功（ID：{$id}，登录名：{$loginName}，姓名：{$adminName}）", 1, $clientIP, $userAgent);
                } else {
                    $error = "操作失败: " . $conn->error;
                    recordOperationLog($conn, $currentAdminId, '删除管理员', "删除管理员失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
                }
                $stmt->close();
            } else {
                $error = "您没有权限删除此管理员";
                recordOperationLog($conn, $currentAdminId, '删除管理员', "删除管理员失败：无权限（ID：{$id}，登录名：{$loginName}）", 0, $clientIP, $userAgent);
            }
        }
        $getStmt->close();
    }
    
    // 跳转回列表页
    header("Location: " . $_SERVER['PHP_SELF'] . (isset($_GET['search']) ? "?search=" . urlencode($_GET['search']) : ""));
    exit();
}

// 处理恢复管理员（取消逻辑删除）
if (isset($_GET['restore']) && is_numeric($_GET['restore'])) {
    $id = (int)$_GET['restore'];
    
    $getStmt = $conn->prepare("SELECT loginName, adminName, adminType, campusId FROM admin_info WHERE id = ?");
    $getStmt->bind_param("i", $id);
    $getStmt->execute();
    $getResult = $getStmt->get_result();
    
    if ($getResult->num_rows === 0) {
        $error = "管理员不存在";
    } else {
        $row = $getResult->fetch_assoc();
        $loginName = $row['loginName'];
        $adminName = $row['adminName'];
        $adminType = $row['adminType'];
        $adminCampusId = $row['campusId'];
        
        // 权限检查：只能恢复adminTypeNo大于10且是本校区的管理员
        if ($adminType > 10 && $adminCampusId == $currentCampusId) {
            $stmt = $conn->prepare("UPDATE admin_info SET isHide = 0 WHERE id = ?");
            $stmt->bind_param("i", $id);
            
            if ($stmt->execute()) {
                $success = "管理员已成功恢复";
                recordOperationLog($conn, $currentAdminId, '恢复管理员', "恢复管理员成功（ID：{$id}，登录名：{$loginName}，姓名：{$adminName}）", 1, $clientIP, $userAgent);
            } else {
                $error = "操作失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '恢复管理员', "恢复管理员失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            }
            $stmt->close();
        } else {
            $error = "您没有权限恢复此管理员";
            recordOperationLog($conn, $currentAdminId, '恢复管理员', "恢复管理员失败：无权限（ID：{$id}，登录名：{$loginName}）", 0, $clientIP, $userAgent);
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
$typeFilter = isset($_GET['type']) ? (int)$_GET['type'] : 0;
$statusFilter = isset($_GET['status']) ? $_GET['status'] : '';
$campusFilter = isset($_GET['campus']) ? (int)$_GET['campus'] : 0;

$conditions = [];

// 权限过滤：只能看到自己和adminTypeNo大于10的管理员，且只能看到本校区和campusId=1的管理员
$adminCondition = [];
// 自己
$adminCondition[] = "id = {$currentAdminId}";
// adminTypeNo大于10且是本校区
$adminCondition[] = "adminType > 10 AND campusId = {$currentCampusId}";
// adminTypeNo大于10且是校区1（但可能没有权限修改）
$adminCondition[] = "adminType > 10 AND campusId = 1";

$conditions[] = "(" . implode(" OR ", $adminCondition) . ")";

// 状态筛选
if ($statusFilter !== '') {
    $conditions[] = "isHide = " . ($statusFilter == 1 ? 0 : 1);
}

// 类型筛选
if ($typeFilter > 0) {
    $conditions[] = "adminType = {$typeFilter}";
}

// 校区筛选
if ($campusFilter > 0) {
    $conditions[] = "campusId = {$campusFilter}";
}

// 搜索
if (!empty($search)) {
    $search = $conn->real_escape_string($search);
    $conditions[] = "(loginName LIKE '%{$search}%' OR adminName LIKE '%{$search}%' OR phoneNumber LIKE '%{$search}%' OR id_card LIKE '%{$search}%')";
}

$whereClause = "WHERE " . implode(" AND ", $conditions);

// 获取管理员总数
$countResult = $conn->query("SELECT COUNT(*) AS total FROM admin_info {$whereClause}");
$total = 0;
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}

// 计算总页数
$totalPages = ceil($total / $limit);

// 获取当前页的管理员列表
$admins = [];
$adminResult = $conn->query("SELECT * FROM admin_info 
                           {$whereClause} 
                           ORDER BY id DESC 
                           LIMIT {$limit} OFFSET {$offset}");
if ($adminResult) {
    while ($row = $adminResult->fetch_assoc()) {
        // 格式化显示字段
        $row['adminType_show'] = isset($adminTypes[$row['adminType']]) ? $adminTypes[$row['adminType']] : "未知（{$row['adminType']}）";
        $row['isHide_show'] = $row['isHide'] ? '已删除' : '正常';
        $row['isHide_class'] = $row['isHide'] ? 'bg-gray-100 text-gray-800' : 'bg-green-100 text-green-800';
        $row['campusName'] = isset($campuses[$row['campusId']]) ? $campuses[$row['campusId']] : "未知校区";
        $row['formalEmployee_show'] = $row['formalEmployee'] ? '正式员工' : '试用期';
        $row['formalEmployee_class'] = $row['formalEmployee'] ? 'bg-blue-100 text-blue-800' : 'bg-yellow-100 text-yellow-800';
        $row['expirationDate_show'] = $row['expirationDate'] ? $row['expirationDate'] : '无';
        $row['createTime_show'] = $row['createTime'] ? date('Y-m-d', strtotime($row['createTime'])) : '未知';
        
        // 判断是否可以编辑或删除
        $row['can_edit'] = false;
        $row['can_delete'] = false;
        $row['can_restore'] = false;
        
        // 自己可以编辑，但不能删除自己
        if ($row['id'] == $currentAdminId) {
            $row['can_edit'] = true;
        } 
        // 本校区且adminType>10的可以编辑和删除
        elseif ($row['adminType'] > 10 && $row['campusId'] == $currentCampusId) {
            $row['can_edit'] = true;
            $row['can_delete'] = !$row['isHide'];
            $row['can_restore'] = $row['isHide'];
        }
        // 校区1且adminType>10的不能编辑和删除
        elseif ($row['adminType'] > 10 && $row['campusId'] == 1) {
            // 只读权限
        }
        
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
    <title>管理员信息管理</title>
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
					<a href="admin10_dashboard.php" class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-user-circle text-primary text-2xl ml-4 mr-2"></i>
                    <span class="text-xl font-bold text-gray-800">管理员信息管理</span>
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
            <h1 class="text-xl font-bold text-gray-800">管理员信息管理</h1>
            <p class="text-gray-500">管理管理员账户信息，您可以管理自己和本校区权限级别大于10的管理员</p>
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
                        <input type="text" name="search" placeholder="搜索登录名、姓名、电话或身份证..." 
                               value="<?php echo htmlspecialchars($search); ?>"
                               class="flex-1 px-3 py-2 border border-gray-300 rounded-l focus:outline-none focus:ring-1 focus:ring-primary">
                        <button type="submit" class="bg-primary text-white px-3 py-2 rounded-r hover:bg-primary/90">
                            <i class="fa fa-search"></i>
                        </button>
                    </div>
                    
                    <!-- 类型筛选 -->
                    <div class="w-full sm:w-auto">
                        <select name="type" class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                                onchange="this.form.submit()">
                            <option value="">所有类型</option>
                            <?php 
                            foreach ($adminTypes as $typeNo => $typeName):
                                if ($typeNo == 10 || $typeNo > 10):
                            ?>
                            <option value="<?php echo $typeNo; ?>" 
                                <?php echo $typeFilter == $typeNo ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($typeName); ?>（<?php echo $typeNo; ?>）
                            </option>
                            <?php
                                endif;
                            endforeach;
                            ?>
                        </select>
                    </div>
                    
                    <!-- 校区筛选 -->
                    <div class="w-full sm:w-auto">
                        <select name="campus" class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                                onchange="this.form.submit()">
                            <option value="">所有校区</option>
                            <?php
                            foreach ($campuses as $campusId => $campusName):
                                if ($campusId == $currentCampusId || $campusId == 1):
                            ?>
                            <option value="<?php echo $campusId; ?>" 
                                <?php echo $campusFilter == $campusId ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($campusName); ?>
                            </option>
                            <?php
                                endif;
                            endforeach;
                            ?>
                        </select>
                    </div>
                    
                    <!-- 状态筛选 -->
                    <div class="w-full sm:w-auto">
                        <select name="status" class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                                onchange="this.form.submit()">
                            <option value="">所有状态</option>
                            <option value="1" <?php echo $statusFilter == '1' ? 'selected' : ''; ?>>正常</option>
                            <option value="0" <?php echo $statusFilter == '0' ? 'selected' : ''; ?>>已删除</option>
                        </select>
                    </div>
                    
                    <!-- 重置筛选按钮 -->
                    <?php if (!empty($search) || $typeFilter > 0 || $campusFilter > 0 || $statusFilter !== ''): ?>
                    <a href="admin10_management.php" class="text-gray-500 hover:text-gray-700 self-center">
                        <i class="fa fa-refresh"></i> 重置
                    </a>
                    <?php endif; ?>
                </div>
                
                <!-- 右侧：添加按钮 -->
                <button id="add-admin-btn" type="button" class="btn btn-primary self-end md:self-auto">
                    <i class="fa fa-plus mr-1"></i> 添加管理员
                </button>
            </form>
        </div>
        
        <!-- 管理员列表 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">ID</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">登录名</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">管理员姓名</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">权限类型</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">所属校区</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">员工类型</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">联系电话</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">创建日期</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">到期日</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">状态</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($admins)): ?>
                        <tr>
                            <td colspan="11" class="px-4 py-8 text-center text-gray-500">
                                <?php 
                                echo (empty($search) && $typeFilter == 0 && $campusFilter == 0 && $statusFilter === '') 
                                    ? '暂无管理员数据' 
                                    : '没有找到匹配的管理员'; 
                                ?>
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($admins as $admin): ?>
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $admin['id']; ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-gray-900"><?php echo htmlspecialchars($admin['loginName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($admin['adminName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($admin['adminType_show']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($admin['campusName']); ?></td>
                            <td class="px-4 py-3 text-sm">
                                <span class="status-tag <?php echo $admin['formalEmployee_class']; ?>">
                                    <?php echo $admin['formalEmployee_show']; ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($admin['phoneNumber']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo $admin['createTime_show']; ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($admin['expirationDate_show']); ?></td>
                            <td class="px-4 py-3 text-sm">
                                <span class="status-tag <?php echo $admin['isHide_class']; ?>">
                                    <?php echo $admin['isHide_show']; ?>
                                </span>
                            </td>

                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <!-- 编辑按钮 -->
                                <?php if ($admin['can_edit']): ?>
                                <button class="edit-admin text-primary hover:text-primary/80 mr-3" 
                                        data-id="<?php echo htmlspecialchars($admin['id']); ?>"
                                        data-loginname="<?php echo htmlspecialchars($admin['loginName']); ?>"
                                        data-adminname="<?php echo htmlspecialchars($admin['adminName']); ?>"
                                        data-admintype="<?php echo htmlspecialchars($admin['adminType']); ?>"
                                        data-campusid="<?php echo htmlspecialchars($admin['campusId']); ?>"
                                        data-idcard="<?php echo htmlspecialchars($admin['id_card']); ?>"
                                        data-phonenumber="<?php echo htmlspecialchars($admin['phoneNumber']); ?>"
                                        data-formalemployee="<?php echo htmlspecialchars($admin['formalEmployee']); ?>"
                                        data-expirationdate="<?php echo htmlspecialchars($admin['expirationDate'] ? $admin['expirationDate'] : ''); ?>"
                                        data-remark="<?php echo htmlspecialchars($admin['remark'] ? $admin['remark'] : ''); ?>">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </button>
                                <?php else: ?>
                                <span class="text-gray-400 cursor-not-allowed mr-3" title="无权限编辑"><i class="fa fa-pencil mr-1"></i>编辑</span>
                                <?php endif; ?>
                                
                                <!-- 删除/恢复按钮 -->
                                <?php if ($admin['can_delete']): ?>
                                    <a href="?delete=<?php echo $admin['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo $typeFilter > 0 ? '&type=' . $typeFilter : ''; ?><?php echo $campusFilter > 0 ? '&campus=' . $campusFilter : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                                       class="text-danger hover:text-danger/80"
                                       onclick="return confirm('确定要删除该管理员吗？')">
                                        <i class="fa fa-trash mr-1"></i>删除
                                    </a>
                                <?php elseif ($admin['can_restore']): ?>
                                    <a href="?restore=<?php echo $admin['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo $typeFilter > 0 ? '&type=' . $typeFilter : ''; ?><?php echo $campusFilter > 0 ? '&campus=' . $campusFilter : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                                       class="text-success hover:text-success/80"
                                       onclick="return confirm('确定要恢复该管理员吗？')">
                                        <i class="fa fa-undo mr-1"></i>恢复
                                    </a>
                                <?php else: ?>
                                    <span class="text-gray-400 cursor-not-allowed" title="无权限操作"><i class="fa fa-trash mr-1"></i>删除</span>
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
                    <a href="?page=1<?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo $typeFilter > 0 ? '&type=' . $typeFilter : ''; ?><?php echo $campusFilter > 0 ? '&campus=' . $campusFilter : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">首页</a>
                    <a href="?page=<?php echo $page - 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo $typeFilter > 0 ? '&type=' . $typeFilter : ''; ?><?php echo $campusFilter > 0 ? '&campus=' . $campusFilter : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">上一页</a>
                    <?php endif; ?>
                    
                    <span class="px-3 py-1 border border-primary bg-primary text-white rounded text-sm"><?php echo $page; ?></span>
                    
                    <?php if ($page < $totalPages): ?>
                    <a href="?page=<?php echo $page + 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo $typeFilter > 0 ? '&type=' . $typeFilter : ''; ?><?php echo $campusFilter > 0 ? '&campus=' . $campusFilter : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">下一页</a>
                    <a href="?page=<?php echo $totalPages; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo $typeFilter > 0 ? '&type=' . $typeFilter : ''; ?><?php echo $campusFilter > 0 ? '&campus=' . $campusFilter : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">末页</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>
    
    <!-- 添加管理员弹窗 -->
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
                               placeholder="建议使用手机号码"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="loginPassword" class="block text-sm font-medium text-gray-700 mb-1">登录密码</label>
                        <input type="password" id="loginPassword" name="loginPassword" 
                               placeholder="不填默认123456"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="adminName" class="block text-sm font-medium text-gray-700 mb-1">管理员姓名 <span class="text-danger">*</span></label>
                        <input type="text" id="adminName" name="adminName" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="adminType" class="block text-sm font-medium text-gray-700 mb-1">权限类型 <span class="text-danger">*</span></label>
                        <select id="adminType" name="adminType" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">请选择权限类型</option>
                            <?php
                            foreach ($adminTypes as $typeNo => $typeName):
                                if ($typeNo > 10): // 只能添加大于10级的管理员
                            ?>
                            <option value="<?php echo $typeNo; ?>"><?php echo htmlspecialchars($typeName); ?>（<?php echo $typeNo; ?>）</option>
                            <?php
                                endif;
                            endforeach;
                            ?>
                        </select>
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="campusId" class="block text-sm font-medium text-gray-700 mb-1">所属校区 <span class="text-danger">*</span></label>
                        <select id="campusId" name="campusId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="<?php echo $currentCampusId; ?>"><?php echo htmlspecialchars($currentCampusName); ?></option>
                        </select>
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
                        <label for="expirationDate" class="block text-sm font-medium text-gray-700 mb-1">到期日</label>
                        <input type="date" id="expirationDate" name="expirationDate"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="mb-4">
                    <label class="flex items-center">
                        <input type="checkbox" name="formalEmployee" value="1" checked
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
    
    <!-- 编辑管理员弹窗 -->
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
                        <label for="edit-loginName" class="block text-sm font-medium text-gray-700 mb-1">登录名</label>
                        <input type="text" id="edit-loginName" name="loginName" readonly
                               class="w-full px-3 py-2 border border-gray-300 rounded bg-gray-50 focus:outline-none focus:ring-1 focus:ring-primary"
                               title="登录名不可修改">
                    </div>
                    
                    <div>
                        <label for="newPassword" class="block text-sm font-medium text-gray-700 mb-1">
                            新密码（不填则不修改）
                        </label>
                        <input type="password" id="newPassword" name="newPassword"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-adminName" class="block text-sm font-medium text-gray-700 mb-1">管理员姓名 <span class="text-danger">*</span></label>
                        <input type="text" id="edit-adminName" name="adminName" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="edit-adminType" class="block text-sm font-medium text-gray-700 mb-1">权限类型 <span class="text-danger">*</span></label>
                        <select id="edit-adminType" name="adminType" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">请选择权限类型</option>
                            <?php
                            foreach ($adminTypes as $typeNo => $typeName):
                                if ($typeNo == 10 || $typeNo > 10):
                            ?>
                            <option value="<?php echo $typeNo; ?>"><?php echo htmlspecialchars($typeName); ?>（<?php echo $typeNo; ?>）</option>
                            <?php
                                endif;
                            endforeach;
                            ?>
                        </select>
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-campusId" class="block text-sm font-medium text-gray-700 mb-1">所属校区</label>
                        <select id="edit-campusId" name="campusId" disabled
                                class="w-full px-3 py-2 border border-gray-300 rounded bg-gray-50 focus:outline-none focus:ring-1 focus:ring-primary">
                            <?php
                            foreach ($campuses as $campusId => $campusName):
                            ?>
                            <option value="<?php echo $campusId; ?>"><?php echo htmlspecialchars($campusName); ?></option>
                            <?php
                            endforeach;
                            ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="edit-phoneNumber" class="block text-sm font-medium text-gray-700 mb-1">
                            联系电话
                        </label>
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
                        <label for="edit-expirationDate" class="block text-sm font-medium text-gray-700 mb-1">到期日</label>
                        <input type="date" id="edit-expirationDate" name="expirationDate"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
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
        
        // 添加管理员模态框
        addAdminBtn.addEventListener('click', () => showModal(addAdminModal));
        closeAddModal.addEventListener('click', () => hideModal(addAdminModal));
        cancelAdd.addEventListener('click', () => hideModal(addAdminModal));
        
        // 编辑管理员模态框
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                // 获取管理员数据
                const adminData = {
                    id: button.dataset.id,
                    loginname: button.dataset.loginname,
                    adminname: button.dataset.adminname,
                    admintype: button.dataset.admintype,
                    campusid: button.dataset.campusid,
                    idcard: button.dataset.idcard || '',
                    phonenumber: button.dataset.phonenumber || '',
                    formalemployee: button.dataset.formalemployee || '0',
                    expirationdate: button.dataset.expirationdate || '',
                    remark: button.dataset.remark || ''
                };
                
                // 填充表单数据
                document.getElementById('edit-id').value = adminData.id;
                document.getElementById('edit-loginName').value = adminData.loginname;
                document.getElementById('edit-adminName').value = adminData.adminname;
                document.getElementById('edit-adminType').value = adminData.admintype;
                document.getElementById('edit-campusId').value = adminData.campusid;
                document.getElementById('edit-id_card').value = adminData.idcard;
                document.getElementById('edit-phoneNumber').value = adminData.phonenumber;
                document.getElementById('edit-expirationDate').value = adminData.expirationdate;
                document.getElementById('edit-formalEmployee').checked = adminData.formalemployee == 1;
                document.getElementById('edit-remark').value = adminData.remark;
                
                showModal(editAdminModal);
            });
        });
        
        // 编辑弹窗关闭事件
        closeEditModal.addEventListener('click', () => hideModal(editAdminModal));
        cancelEdit.addEventListener('click', () => hideModal(editAdminModal));
        
        // ESC键关闭弹窗功能
        document.addEventListener('keydown', (e) => {
            if (e.keyCode === 27) { // ESC键
                if (!addAdminModal.classList.contains('hidden')) {
                    hideModal(addAdminModal);
                } else if (!editAdminModal.classList.contains('hidden')) {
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
    