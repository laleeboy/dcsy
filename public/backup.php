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

$clientIP = getClientIP(); // 操作IP
$userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '未知设备';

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

// 获取当前校区名称（用于页面显示）
$currentCampusName = "未知校区";
$campusStmt = $conn->prepare("SELECT campusName FROM campus_info WHERE id = ?");
$campusStmt->bind_param("i", $currentCampusId);
$campusStmt->execute();
$campusResult = $campusStmt->get_result();
if ($campusResult->num_rows > 0) {
    $campusRow = $campusResult->fetch_assoc();
    $currentCampusName = $campusRow['campusName'];
}
$campusStmt->close();

// 获取收支类型列表（用于下拉选择）
$paymentTypes = [];
$ptStmt = $conn->query("SELECT id, payType FROM payment_types ORDER BY id");
if ($ptStmt) {
    while ($row = $ptStmt->fetch_assoc()) {
        $paymentTypes[$row['id']] = $row['payType'];
    }
    $ptStmt->close();
}

// 获取付款方式列表（用于下拉选择）
$paymentMethods = [];
$pmStmt = $conn->query("SELECT id, payNames FROM payment_methods ORDER BY id");
if ($pmStmt) {
    while ($row = $pmStmt->fetch_assoc()) {
        $paymentMethods[$row['id']] = $row['payNames'];
    }
    $pmStmt->close();
}

// 图片上传处理函数
function uploadImage($fieldName) {
    $targetDir = '../finpic/';
    $uploadOk = 1;
    
    // 检查目录是否存在，不存在则创建
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }
    
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] != UPLOAD_ERR_OK) {
        return ['success' => false, 'message' => '未选择图片或上传失败'];
    }
    
    $tempFile = $_FILES[$fieldName]['tmp_name'];
    $fileType = strtolower(pathinfo($_FILES[$fieldName]['name'], PATHINFO_EXTENSION));
    
    // 生成唯一文件名
    $fileName = uniqid() . '.' . $fileType;
    $targetFile = $targetDir . $fileName;
    
    // 检查文件类型
    $allowedTypes = ['jpg', 'jpeg', 'png', 'gif', 'pdf'];
    if (!in_array($fileType, $allowedTypes)) {
        return ['success' => false, 'message' => '只允许JPG, JPEG, PNG, GIF, PDF格式的文件'];
    }
    
    // 检查文件大小（限制5MB）
    if ($_FILES[$fieldName]['size'] > 5 * 1024 * 1024) {
        return ['success' => false, 'message' => '文件大小不能超过5MB'];
    }
    
    // 移动上传文件
    if (move_uploaded_file($tempFile, $targetFile)) {
        return ['success' => true, 'path' => 'finpic/' . $fileName];
    } else {
        return ['success' => false, 'message' => '文件上传失败，请检查服务器权限'];
    }
}

// 处理添加杂费收支记录
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_record'])) {
    // 接收表单数据
    $payDate = !empty($_POST['payDate']) ? $_POST['payDate'] : date('Y-m-d');
    $inOrOut = isset($_POST['inOrOut']) ? 1 : 0; // 1=收入，0=支出（默认）
    $paymentTypesId = (int)$_POST['paymentTypesId'];
    $amountOfMoney = trim($_POST['amountOfMoney']);
    $pmid = (int)$_POST['pmid'];
    $details = trim($_POST['details']);
    $remark = trim($_POST['remark']);
    $picturesUrl = '';
    $error = '';
    
    // 处理图片上传
    if (!empty($_FILES['picture']['name'])) {
        $uploadResult = uploadImage('picture');
        if (!$uploadResult['success']) {
            $error = $uploadResult['message'];
        } else {
            $picturesUrl = $uploadResult['path'];
        }
    }
    
    // 验证必填字段
    if (empty($error)) {
        if ($paymentTypesId <= 0) $error = "请选择收支类型";
        elseif (empty($amountOfMoney) || !is_numeric($amountOfMoney) || $amountOfMoney <= 0) $error = "款项数量必须为正数";
        elseif ($pmid <= 0) $error = "请选择付款方式";
        elseif (empty($details)) $error = "请填写付款说明";
    }
    
    if (!empty($error)) {
        recordOperationLog($conn, $currentAdminId, '添加杂费收支记录', "添加失败：{$error}", 0, $clientIP, $userAgent);
    } else {
        // 插入数据（campusId和adminId自动填充当前管理员信息）
        $sql = "INSERT INTO income_expense (
                    campusId, payDate, inOrOut, paymentTypesId, amountOfMoney, 
                    adminId, pmid, picturesUrl, details, remark
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("isididisss", 
            $currentCampusId, $payDate, $inOrOut, $paymentTypesId, $amountOfMoney,
            $currentAdminId, $pmid, $picturesUrl, $details, $remark
        );
        
        if ($stmt->execute()) {
            $newId = $stmt->insert_id;
            $typeText = $inOrOut ? '收入' : '支出';
            $success = "{$typeText}记录添加成功（金额：{$amountOfMoney}元）";
            recordOperationLog($conn, $currentAdminId, '添加杂费收支记录', "添加成功（ID：{$newId}，类型：{$typeText}，金额：{$amountOfMoney}元）", 1, $clientIP, $userAgent);
        } else {
            $error = "添加失败: " . $conn->error;
            recordOperationLog($conn, $currentAdminId, '添加杂费收支记录', "添加失败：{$error}", 0, $clientIP, $userAgent);
        }
        $stmt->close();
    }
}

// 处理编辑杂费收支记录
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_record'])) {
    $id = (int)$_POST['id'];
    $payDate = !empty($_POST['payDate']) ? $_POST['payDate'] : date('Y-m-d');
    $inOrOut = isset($_POST['inOrOut']) ? 1 : 0;
    $paymentTypesId = (int)$_POST['paymentTypesId'];
    $amountOfMoney = trim($_POST['amountOfMoney']);
    $pmid = (int)$_POST['pmid'];
    $details = trim($_POST['details']);
    $remark = trim($_POST['remark']);
    $oldPictureUrl = trim($_POST['old_picture_url']);
    $picturesUrl = $oldPictureUrl; // 默认使用旧图片
    $error = '';
    
    // 处理新图片上传
    if (!empty($_FILES['picture']['name'])) {
        $uploadResult = uploadImage('picture');
        if (!$uploadResult['success']) {
            $error = $uploadResult['message'];
        } else {
            $picturesUrl = $uploadResult['path'];
            // 删除旧图片（如果存在且不是默认值）
            if (!empty($oldPictureUrl) && file_exists('../' . $oldPictureUrl)) {
                unlink('../' . $oldPictureUrl);
            }
        }
    }
    
    // 验证记录是否存在及权限
    $checkStmt = $conn->prepare("SELECT campusId, adminId FROM income_expense WHERE id = ?");
    $checkStmt->bind_param("i", $id);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    
    if ($checkResult->num_rows === 0) {
        $error = "收支记录不存在";
        recordOperationLog($conn, $currentAdminId, '编辑杂费收支记录', "编辑失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        $row = $checkResult->fetch_assoc();
        $recordCampusId = $row['campusId'];
        $recordAdminId = $row['adminId'];
        
        // 权限检查：≤10级可编辑本校区/公共校区；>10级仅可编辑自己的
        $hasPermission = false;
        if ($currentAdminType <= 10) {
            if ($recordCampusId == $currentCampusId || $recordCampusId == 1) {
                $hasPermission = true;
            }
        } else {
            if ($recordAdminId == $currentAdminId) {
                $hasPermission = true;
            }
        }
        
        if (!$hasPermission) {
            $error = "您没有权限编辑此记录";
            recordOperationLog($conn, $currentAdminId, '编辑杂费收支记录', "编辑失败：无权限（ID：{$id}）", 0, $clientIP, $userAgent);
        } else {
            // 验证必填字段
            if ($paymentTypesId <= 0) $error = "请选择收支类型";
            elseif (empty($amountOfMoney) || !is_numeric($amountOfMoney) || $amountOfMoney <= 0) $error = "款项数量必须为正数";
            elseif ($pmid <= 0) $error = "请选择付款方式";
            elseif (empty($details)) $error = "请填写付款说明";
            
            if (!empty($error)) {
                recordOperationLog($conn, $currentAdminId, '编辑杂费收支记录', "编辑失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            } else {
                // 执行更新（不修改campusId和adminId）
                $sql = "UPDATE income_expense SET 
                        payDate = ?, inOrOut = ?, paymentTypesId = ?, amountOfMoney = ?, 
                        pmid = ?, picturesUrl = ?, details = ?, remark = ? 
                        WHERE id = ?";
                $stmt = $conn->prepare($sql);
                $stmt->bind_param("isidisssi", 
                    $payDate, $inOrOut, $paymentTypesId, $amountOfMoney, 
                    $pmid, $picturesUrl, $details, $remark, $id
                );
                
                if ($stmt->execute()) {
                    $typeText = $inOrOut ? '收入' : '支出';
                    $success = "{$typeText}记录更新成功（金额：{$amountOfMoney}元）";
                    recordOperationLog($conn, $currentAdminId, '编辑杂费收支记录', "更新成功（ID：{$id}，类型：{$typeText}）", 1, $clientIP, $userAgent);
                } else {
                    $error = "更新失败: " . $conn->error;
                    recordOperationLog($conn, $currentAdminId, '编辑杂费收支记录', "更新失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
                }
                $stmt->close();
            }
        }
    }
    $checkStmt->close();
}

// 处理删除杂费收支记录
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    
    // 验证记录是否存在及权限
    $checkStmt = $conn->prepare("SELECT campusId, adminId, picturesUrl, inOrOut, amountOfMoney FROM income_expense WHERE id = ?");
    $checkStmt->bind_param("i", $id);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    $error = '';
    
    if ($checkResult->num_rows === 0) {
        $error = "收支记录不存在";
        recordOperationLog($conn, $currentAdminId, '删除杂费收支记录', "删除失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        $row = $checkResult->fetch_assoc();
        $recordCampusId = $row['campusId'];
        $recordAdminId = $row['adminId'];
        $picturesUrl = $row['picturesUrl'];
        $typeText = $row['inOrOut'] ? '收入' : '支出';
        $amount = $row['amountOfMoney'];
        
        // 权限检查：同编辑逻辑
        $hasPermission = false;
        if ($currentAdminType <= 10) {
            if ($recordCampusId == $currentCampusId || $recordCampusId == 1) {
                $hasPermission = true;
            }
        } else {
            if ($recordAdminId == $currentAdminId) {
                $hasPermission = true;
            }
        }
        
        if (!$hasPermission) {
            $error = "您没有权限删除此记录";
            recordOperationLog($conn, $currentAdminId, '删除杂费收支记录', "删除失败：无权限（ID：{$id}）", 0, $clientIP, $userAgent);
        } else {
            // 删除图片文件
            if (!empty($picturesUrl) && file_exists('../' . $picturesUrl)) {
                unlink('../' . $picturesUrl);
            }
            
            // 执行删除
            $delStmt = $conn->prepare("DELETE FROM income_expense WHERE id = ?");
            $delStmt->bind_param("i", $id);
            
            if ($delStmt->execute()) {
                $success = "{$typeText}记录已删除（金额：{$amount}元）";
                recordOperationLog($conn, $currentAdminId, '删除杂费收支记录', "删除成功（ID：{$id}，类型：{$typeText}，金额：{$amount}元）", 1, $clientIP, $userAgent);
            } else {
                $error = "删除失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '删除杂费收支记录', "删除失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            }
            $delStmt->close();
        }
    }
    $checkStmt->close();
    
    // 跳转回列表页（保留筛选条件）
    $redirectUrl = "income_expense.php";
    if (!empty($_GET['search'])) $redirectUrl .= "?search=" . urlencode($_GET['search']);
    if (!empty($_GET['date_from'])) $redirectUrl .= (strpos($redirectUrl, '?') ? '&' : '?') . "date_from=" . urlencode($_GET['date_from']);
    if (!empty($_GET['date_to'])) $redirectUrl .= (strpos($redirectUrl, '?') ? '&' : '?') . "date_to=" . urlencode($_GET['date_to']);
    if (isset($_GET['inOrOut'])) $redirectUrl .= (strpos($redirectUrl, '?') ? '&' : '?') . "inOrOut=" . urlencode($_GET['inOrOut']);
    header("Location: " . $redirectUrl);
    exit();
}

// 分页与筛选处理
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// 筛选条件
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$dateFrom = isset($_GET['date_from']) ? trim($_GET['date_from']) : '';
$dateTo = isset($_GET['date_to']) ? trim($_GET['date_to']) : '';
$inOrOutFilter = isset($_GET['inOrOut']) ? $_GET['inOrOut'] : '';

// 数据权限条件
$conditions = "";
if ($currentAdminType > 10) {
    // ＞10级：仅显示自己的收支记录
    $conditions = "WHERE adminId = {$currentAdminId}";
} else {
    // ≤10级：显示本校区或公共校区（campusId=1）的记录
    $conditions = "WHERE (campusId = {$currentCampusId} OR campusId = 1)";
}

// 搜索条件（匹配付款说明、收支类型）
if (!empty($search)) {
    $search = $conn->real_escape_string($search);
    $conditions .= " AND (details LIKE '%{$search}%' OR payType LIKE '%{$search}%' OR remark LIKE '%{$search}%')";
}

// 日期范围筛选
if (!empty($dateFrom)) {
    $dateFrom = $conn->real_escape_string($dateFrom);
    $conditions .= " AND payDate >= '{$dateFrom}'";
}
if (!empty($dateTo)) {
    $dateTo = $conn->real_escape_string($dateTo);
    $conditions .= " AND payDate <= '{$dateTo}'";
}

// 收支类型筛选
if ($inOrOutFilter !== '') {
    $inOrOutFilter = (int)$inOrOutFilter;
    $conditions .= " AND inOrOut = {$inOrOutFilter}";
}

// 获取总记录数（从视图查询）
$total = 0;
$countSql = "SELECT COUNT(*) AS total FROM income_expense_view {$conditions}";
$countResult = $conn->query($countSql);
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}

// 计算总页数
$totalPages = ceil($total / $limit);

// 获取当前页数据（从视图查询）
$records = [];
$listSql = "SELECT * FROM income_expense_view 
            {$conditions} 
            ORDER BY payDate DESC 
            LIMIT {$limit} OFFSET {$offset}";
$listResult = $conn->query($listSql);
if ($listResult) {
    while ($row = $listResult->fetch_assoc()) {
        // 格式化金额显示
        $row['amount_show'] = number_format($row['amountOfMoney'], 2);
        // 格式化日期显示
        $row['payDate_show'] = $row['payDate'];
        // 格式化收支类型
        $row['inOrOut_show'] = $row['inOrOut'] ? '收入' : '支出';
        $row['inOrOut_class'] = $row['inOrOut'] ? 'text-green-600' : 'text-red-600';
        // 处理图片显示
        $row['has_picture'] = !empty($row['picturesUrl']);
        $records[] = $row;
    }
    $listResult->close();
}

// 关闭数据库连接
$conn->close();

// 生成对应级别控制台链接
$dashboardUrl = "../admin{$currentAdminType}/admin{$currentAdminType}_dashboard.php";
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>杂费收支记录管理</title>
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
            .status-income {
                @apply bg-green-100 text-green-800;
            }
            .status-expense {
                @apply bg-red-100 text-red-800;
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
                max-width: 600px !important;
                width: 90% !important;
            }
            /* 图片预览 */
            .img-preview {
                max-width: 100px;
                max-height: 100px;
                object-fit: contain;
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
                    <i class="fa fa-money text-primary text-2xl ml-4 mr-2"></i>
                    <span class="text-xl font-bold text-gray-800">杂费收支记录管理</span>
                    <span class="ml-3 text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        校区: <?php echo htmlspecialchars($currentCampusName); ?> | 权限: <?php echo $currentAdminType; ?>级管理员
                    </span>
                </div>
                
                <!-- 右侧用户信息 -->
                <div class="relative">
                    <button id="user-menu-button" class="flex items-center">
                        <img class="h-8 w-8 rounded-full" src="https://picsum.photos/id/1005/40/40" alt="管理员头像">
                        <span class="ml-2 hidden md:block text-sm font-medium text-gray-700">
                            <?php echo htmlspecialchars($admin_info['adminName']); ?>（<?php echo $currentAdminType; ?>级管理员）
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
        <!-- 页面标题 + 权限说明 -->
        <div class="mb-6">
            <h1 class="text-xl font-bold text-gray-800">杂费收支记录管理</h1>
            <p class="text-gray-500">
                <?php if ($currentAdminType <= 10): ?>
                    权限说明：您可查看和管理本校区及公共校区的所有杂费收支记录
                <?php else: ?>
                    权限说明：您仅可查看和管理自己经手的杂费收支记录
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
        
        <!-- 功能区：搜索框 + 筛选器 + 添加按钮 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 mb-6">
            <form method="get" class="flex flex-col md:flex-row gap-4 items-center justify-between">
                <!-- 左侧：搜索框和筛选器 -->
                <div class="flex flex-col sm:flex-row gap-4 w-full md:w-auto">
                    <!-- 搜索框 -->
                    <div class="flex items-center flex-1 md:flex-initial max-w-md">
                        <input type="text" name="search" placeholder="搜索收支说明、类型或备注..." 
                               value="<?php echo htmlspecialchars($search); ?>"
                               class="flex-1 px-3 py-2 border border-gray-300 rounded-l focus:outline-none focus:ring-1 focus:ring-primary">
                        <button type="submit" class="bg-primary text-white px-3 py-2 rounded-r hover:bg-primary/90">
                            <i class="fa fa-search"></i>
                        </button>
                    </div>
                    
                    <!-- 收支类型筛选 -->
                    <div class="w-full sm:w-auto">
                        <select name="inOrOut" class="w-full sm:w-auto px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">所有类型</option>
                            <option value="1" <?php echo $inOrOutFilter === '1' ? 'selected' : ''; ?>>收入</option>
                            <option value="0" <?php echo $inOrOutFilter === '0' ? 'selected' : ''; ?>>支出</option>
                        </select>
                    </div>
                    
                    <!-- 日期范围筛选 -->
                    <div class="flex flex-col sm:flex-row gap-2 w-full sm:w-auto">
                        <input type="date" name="date_from" placeholder="开始日期" 
                               value="<?php echo htmlspecialchars($dateFrom); ?>"
                               class="w-full sm:w-auto px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <span class="self-center text-gray-500">至</span>
                        <input type="date" name="date_to" placeholder="结束日期" 
                               value="<?php echo htmlspecialchars($dateTo); ?>"
                               class="w-full sm:w-auto px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <!-- 重置筛选按钮 -->
                    <?php if (!empty($search) || !empty($dateFrom) || !empty($dateTo) || $inOrOutFilter !== ''): ?>
                    <a href="income_expense.php" class="text-gray-500 hover:text-gray-700 self-center">
                        <i class="fa fa-refresh"></i> 重置
                    </a>
                    <?php endif; ?>
                </div>
                
                <!-- 右侧：添加按钮 -->
                <button id="add-record-btn" type="button" class="btn btn-primary self-end md:self-auto">
                    <i class="fa fa-plus mr-1"></i> 添加收支记录
                </button>
            </form>
        </div>
        
        <!-- 收支记录列表 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">ID</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">日期</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">类型</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">收支项目</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">金额(元)</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">付款方式</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">图片凭证</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">经手人</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">说明</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($records)): ?>
                        <tr>
                            <td colspan="10" class="px-4 py-8 text-center text-gray-500">
                                <?php 
                                if ($currentAdminType > 10) {
                                    echo (empty($search) && empty($dateFrom) && empty($dateTo) && $inOrOutFilter === '') ? '暂无您经手的杂费收支记录' : '没有找到您经手的匹配记录';
                                } else {
                                    echo (empty($search) && empty($dateFrom) && empty($dateTo) && $inOrOutFilter === '') ? '暂无杂费收支记录' : '没有找到匹配的杂费收支记录';
                                }
                                ?>
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($records as $record): ?>
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $record['id']; ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo $record['payDate_show']; ?></td>
                            <td class="px-4 py-3 text-sm">
                                <span class="status-tag <?php echo $record['inOrOut'] ? 'status-income' : 'status-expense'; ?>">
                                    <?php echo $record['inOrOut_show']; ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 text-sm font-medium text-gray-900"><?php echo htmlspecialchars($record['payType'] ?? '未知'); ?></td>
                            <td class="px-4 py-3 text-sm font-medium <?php echo $record['inOrOut_class']; ?>"><?php echo $record['amount_show']; ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($record['payNames'] ?? '未知'); ?></td>
                            <td class="px-4 py-3 text-sm">
                                <?php if ($record['has_picture']): ?>
                                <button class="text-primary hover:text-primary/80 view-image" 
                                        data-url="<?php echo htmlspecialchars($record['picturesUrl']); ?>">
                                    <i class="fa fa-image mr-1"></i>查看
                                </button>
                                <?php else: ?>
                                <span class="text-gray-400 text-sm">无图片</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-800 font-medium">
                                <?php echo htmlspecialchars($record['adminName'] ?? '未知'); ?>
                                <?php if ($record['adminId'] == $currentAdminId): ?>
                                    <span class="ml-1 text-xs bg-blue-50 text-blue-600 px-1.5 py-0.5 rounded">自己</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-600">
                                <?php echo htmlspecialchars($record['details'] ?? '无'); ?>
                                <?php if (!empty($record['remark'])): ?>
                                    <div class="text-xs text-gray-400 mt-1">备注：<?php echo htmlspecialchars($record['remark']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <!-- 编辑按钮 -->
                                <button class="edit-record text-primary hover:text-primary/80 mr-3" 
                                        data-id="<?php echo htmlspecialchars($record['id']); ?>"
                                        data-paydate="<?php echo htmlspecialchars($record['payDate']); ?>"
                                        data-inorout="<?php echo htmlspecialchars($record['inOrOut']); ?>"
                                        data-paymenttypesid="<?php echo htmlspecialchars($record['paymentTypesId']); ?>"
                                        data-amount="<?php echo htmlspecialchars($record['amountOfMoney']); ?>"
                                        data-pmid="<?php echo htmlspecialchars($record['pmid']); ?>"
                                        data-picturesurl="<?php echo htmlspecialchars($record['picturesUrl'] ?? ''); ?>"
                                        data-details="<?php echo htmlspecialchars($record['details'] ?? ''); ?>"
                                        data-remark="<?php echo htmlspecialchars($record['remark'] ?? ''); ?>">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </button>
                                
                                <!-- 删除按钮 -->
                                <a href="?delete=<?php echo $record['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo !empty($dateFrom) ? '&date_from=' . urlencode($dateFrom) : ''; ?><?php echo !empty($dateTo) ? '&date_to=' . urlencode($dateTo) : ''; ?><?php echo $inOrOutFilter !== '' ? '&inOrOut=' . $inOrOutFilter : ''; ?>" 
                                   class="text-danger hover:text-danger/80"
                                   onclick="return confirm('确定要删除此收支记录吗？删除后不可恢复！')">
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
                    <?php if ($page > 1): ?>
                    <a href="?page=1<?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo !empty($dateFrom) ? '&date_from=' . urlencode($dateFrom) : ''; ?><?php echo !empty($dateTo) ? '&date_to=' . urlencode($dateTo) : ''; ?><?php echo $inOrOutFilter !== '' ? '&inOrOut=' . $inOrOutFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">首页</a>
                    <a href="?page=<?php echo $page - 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo !empty($dateFrom) ? '&date_from=' . urlencode($dateFrom) : ''; ?><?php echo !empty($dateTo) ? '&date_to=' . urlencode($dateTo) : ''; ?><?php echo $inOrOutFilter !== '' ? '&inOrOut=' . $inOrOutFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">上一页</a>
                    <?php endif; ?>
                    
                    <span class="px-3 py-1 border border-primary bg-primary text-white rounded text-sm"><?php echo $page; ?></span>
                    
                    <?php if ($page < $totalPages): ?>
                    <a href="?page=<?php echo $page + 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo !empty($dateFrom) ? '&date_from=' . urlencode($dateFrom) : ''; ?><?php echo !empty($dateTo) ? '&date_to=' . urlencode($dateTo) : ''; ?><?php echo $inOrOutFilter !== '' ? '&inOrOut=' . $inOrOutFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">下一页</a>
                    <a href="?page=<?php echo $totalPages; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo !empty($dateFrom) ? '&date_from=' . urlencode($dateFrom) : ''; ?><?php echo !empty($dateTo) ? '&date_to=' . urlencode($dateTo) : ''; ?><?php echo $inOrOutFilter !== '' ? '&inOrOut=' . $inOrOutFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">末页</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>
    
    <!-- 添加收支记录弹窗 -->
    <div id="add-record-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">添加杂费收支记录</h3>
                <button id="close-add-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" enctype="multipart/form-data" class="p-4">
                <input type="hidden" name="add_record" value="1">
                
                <!-- 隐藏提示：告知经手人默认自己 -->
                <div class="mb-4 p-2 bg-blue-50 text-blue-700 text-sm rounded">
                    <i class="fa fa-info-circle mr-1"></i> 经手人默认当前管理员（<?php echo htmlspecialchars($admin_info['adminName']); ?>），校区默认当前校区（<?php echo htmlspecialchars($currentCampusName); ?>）
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="payDate" class="block text-sm font-medium text-gray-700 mb-1">日期</label>
                        <input type="date" id="payDate" name="payDate" value="<?php echo date('Y-m-d'); ?>"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">收支类型</label>
                        <div class="flex items-center space-x-4 mt-1">
                            <label class="inline-flex items-center">
                                <input type="radio" name="inOrOut" value="0" checked class="text-primary focus:ring-primary">
                                <span class="ml-2 text-sm text-gray-700">支出</span>
                            </label>
                            <label class="inline-flex items-center">
                                <input type="radio" name="inOrOut" value="1" class="text-primary focus:ring-primary">
                                <span class="ml-2 text-sm text-gray-700">收入</span>
                            </label>
                        </div>
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="paymentTypesId" class="block text-sm font-medium text-gray-700 mb-1">收支项目 <span class="text-danger">*</span></label>
                        <select id="paymentTypesId" name="paymentTypesId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">-- 选择收支项目 --</option>
                            <?php foreach ($paymentTypes as $id => $name): ?>
                            <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="amountOfMoney" class="block text-sm font-medium text-gray-700 mb-1">金额(元) <span class="text-danger">*</span></label>
                        <input type="number" id="amountOfMoney" name="amountOfMoney" step="0.01" min="0.01" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                               placeholder="请输入正数">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="pmid" class="block text-sm font-medium text-gray-700 mb-1">付款方式 <span class="text-danger">*</span></label>
                        <select id="pmid" name="pmid" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">-- 选择付款方式 --</option>
                            <?php foreach ($paymentMethods as $id => $name): ?>
                            <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="picture" class="block text-sm font-medium text-gray-700 mb-1">图片凭证（发票/实物等）</label>
                        <input type="file" id="picture" name="picture" accept="image/jpeg,image/png,image/gif,application/pdf"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <p class="mt-1 text-xs text-gray-500">支持JPG、PNG、GIF、PDF格式，最大5MB</p>
                    </div>
                </div>
                
                <div class="mb-4">
                    <label for="details" class="block text-sm font-medium text-gray-700 mb-1">收支说明 <span class="text-danger">*</span></label>
                    <textarea id="details" name="details" rows="2" required
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                              placeholder="请输入收支相关说明（如：购买办公用品、教材销售收入等）"></textarea>
                </div>
                
                <div class="mb-6">
                    <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                              placeholder="请输入备注信息（选填）"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-add" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">添加记录</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- 编辑收支记录弹窗 -->
    <div id="edit-record-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">编辑杂费收支记录</h3>
                <button id="close-edit-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" enctype="multipart/form-data" class="p-4">
                <input type="hidden" name="edit_record" value="1">
                <input type="hidden" id="edit-id" name="id" value="">
                <input type="hidden" id="edit-old-picture-url" name="old_picture_url" value="">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-payDate" class="block text-sm font-medium text-gray-700 mb-1">日期</label>
                        <input type="date" id="edit-payDate" name="payDate"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">收支类型</label>
                        <div class="flex items-center space-x-4 mt-1">
                            <label class="inline-flex items-center">
                                <input type="radio" name="inOrOut" value="0" class="text-primary focus:ring-primary">
                                <span class="ml-2 text-sm text-gray-700">支出</span>
                            </label>
                            <label class="inline-flex items-center">
                                <input type="radio" name="inOrOut" value="1" class="text-primary focus:ring-primary">
                                <span class="ml-2 text-sm text-gray-700">收入</span>
                            </label>
                        </div>
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-paymentTypesId" class="block text-sm font-medium text-gray-700 mb-1">收支项目 <span class="text-danger">*</span></label>
                        <select id="edit-paymentTypesId" name="paymentTypesId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">-- 选择收支项目 --</option>
                            <?php foreach ($paymentTypes as $id => $name): ?>
                            <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="edit-amountOfMoney" class="block text-sm font-medium text-gray-700 mb-1">金额(元) <span class="text-danger">*</span></label>
                        <input type="number" id="edit-amountOfMoney" name="amountOfMoney" step="0.01" min="0.01" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                               placeholder="请输入正数">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-pmid" class="block text-sm font-medium text-gray-700 mb-1">付款方式 <span class="text-danger">*</span></label>
                        <select id="edit-pmid" name="pmid" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">-- 选择付款方式 --</option>
                            <?php foreach ($paymentMethods as $id => $name): ?>
                            <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="edit-picture" class="block text-sm font-medium text-gray-700 mb-1">图片凭证（重新上传将替换旧图）</label>
                        <input type="file" id="edit-picture" name="picture" accept="image/jpeg,image/png,image/gif,application/pdf"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <p class="mt-1 text-xs text-gray-500">支持JPG、PNG、GIF、PDF格式，最大5MB</p>
                        
                        <!-- 现有图片预览 -->
                        <div id="edit-picture-preview" class="mt-2 hidden">
                            <p class="text-xs text-gray-600 mb-1">现有图片：</p>
                            <button type="button" class="view-image" data-url="">
                                <img src="" class="img-preview border rounded" alt="预览图">
                            </button>
                        </div>
                    </div>
                </div>
                
                <div class="mb-4">
                    <label for="edit-details" class="block text-sm font-medium text-gray-700 mb-1">收支说明 <span class="text-danger">*</span></label>
                    <textarea id="edit-details" name="details" rows="2" required
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                              placeholder="请输入收支相关说明"></textarea>
                </div>
                
                <div class="mb-6">
                    <label for="edit-remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="edit-remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                              placeholder="请输入备注信息（选填）"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-edit" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">保存修改</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- 图片查看弹窗 -->
    <div id="image-viewer-modal" class="fixed inset-0 z-9999 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/80 modal-backdrop" id="close-image-viewer"></div>
        <!-- 内容层 -->
        <div class="relative max-w-3xl w-full max-h-[90vh] p-4">
            <button id="close-image-btn" class="absolute top-2 right-2 bg-black/50 text-white p-2 rounded-full z-10 hover:bg-black/70">
                <i class="fa fa-times"></i>
            </button>
            <img id="viewer-image" src="" alt="图片预览" class="max-w-full max-h-[85vh] object-contain mx-auto">
        </div>
    </div>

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
        
        // 图片查看器
        const imageViewerModal = document.getElementById('image-viewer-modal');
        const viewerImage = document.getElementById('viewer-image');
        const closeImageViewer = document.getElementById('close-image-viewer');
        const closeImageBtn = document.getElementById('close-image-btn');
        const viewImageButtons = document.querySelectorAll('.view-image');
        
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
        
        // 添加收支记录模态框
        addRecordBtn.addEventListener('click', () => showModal(addRecordModal));
        closeAddModal.addEventListener('click', () => hideModal(addRecordModal));
        cancelAdd.addEventListener('click', () => hideModal(addRecordModal));
        
        // 编辑收支记录模态框
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                // 获取记录数据
                const recordData = {
                    id: button.dataset.id,
                    paydate: button.dataset.paydate,
                    inorout: button.dataset.inorout,
                    paymenttypesid: button.dataset.paymenttypesid,
                    amount: button.dataset.amount,
                    pmid: button.dataset.pmid,
                    picturesurl: button.dataset.picturesurl || '',
                    details: button.dataset.details || '',
                    remark: button.dataset.remark || ''
                };
                
                // 填充表单数据
                document.getElementById('edit-id').value = recordData.id;
                document.getElementById('edit-payDate').value = recordData.paydate;
                document.getElementById('edit-paymentTypesId').value = recordData.paymenttypesid;
                document.getElementById('edit-amountOfMoney').value = recordData.amount;
                document.getElementById('edit-pmid').value = recordData.pmid;
                document.getElementById('edit-details').value = recordData.details;
                document.getElementById('edit-remark').value = recordData.remark;
                document.getElementById('edit-old-picture-url').value = recordData.picturesurl;
                
                // 选择收支类型
                const radioButtons = document.querySelectorAll('input[name="inOrOut"]');
                radioButtons.forEach(radio => {
                    radio.checked = radio.value === recordData.inorout;
                });
                
                // 处理图片预览
                const previewContainer = document.getElementById('edit-picture-preview');
                const previewImg = previewContainer.querySelector('img');
                const previewLink = previewContainer.querySelector('.view-image');
                
                if (recordData.picturesurl) {
                    previewImg.src = '../' + recordData.picturesurl;
                    previewLink.dataset.url = recordData.picturesurl;
                    previewContainer.classList.remove('hidden');
                } else {
                    previewContainer.classList.add('hidden');
                }
                
                showModal(editRecordModal);
            });
        });
        
        // 编辑弹窗关闭事件
        closeEditModal.addEventListener('click', () => hideModal(editRecordModal));
        cancelEdit.addEventListener('click', () => hideModal(editRecordModal));
        
        // 图片查看功能
        function showImageViewer(url) {
            viewerImage.src = '../' + url;
            showModal(imageViewerModal);
        }
        
        viewImageButtons.forEach(button => {
            button.addEventListener('click', () => {
                const url = button.dataset.url;
                if (url) {
                    showImageViewer(url);
                }
            });
        });
        
        // 关闭图片查看器
        closeImageViewer.addEventListener('click', () => hideModal(imageViewerModal));
        closeImageBtn.addEventListener('click', () => hideModal(imageViewerModal));
        
        // ESC键关闭弹窗功能
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') { // ESC键
                if (!addRecordModal.classList.contains('hidden')) {
                    hideModal(addRecordModal);
                } else if (!editRecordModal.classList.contains('hidden')) {
                    hideModal(editRecordModal);
                } else if (!imageViewerModal.classList.contains('hidden')) {
                    hideModal(imageViewerModal);
                }
            }
        });
    </script>
</body>
</html>