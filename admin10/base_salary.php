<?php
session_start();

// 权限验证-是否已经登录,如果没有登录去登录页面登录 
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

//获取管理员的信息（登录的时候会将管理员信息写入$_SESSION['admin_info']中）
$admin_info = $_SESSION['admin_info'];
$currentAdminType = $admin_info['adminType']; // 获取当前管理员级别（调整顺序：先定义再使用）
$currentAdminId = $admin_info['id']; // 当前管理员ID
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

/**
 * 获取客户端真实IP（过滤内网IP，优先取公网IP）
 * @return string 客户端IP地址
 */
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

/**
 * 记录操作日志（所有CRUD操作必须调用，用于审计）
 * @param mysqli $conn 数据库连接对象
 * @param int $adminId 操作管理员ID
 * @param string $opType 操作类型（如“添加基本工资”“编辑基本工资”）
 * @param string $opContent 操作详情（含关键数据，便于追溯）
 * @param int $opStatus 操作状态（1=成功，0=失败）
 * @param string $ip 客户端IP
 * @param string $userAgent 客户端设备信息
 */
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

/**
 * 获取符合权限的员工列表（当前校区，且未删除）
 * @param mysqli $conn 数据库连接对象
 * @param int $currentCampusId 当前管理员所属校区ID
 * @return array 员工列表（key=员工ID，value=员工姓名）
 */
function getValidEmployees($conn, $currentCampusId) {
    $employees = [];
    $sql = "SELECT id, adminName FROM admin_info 
            WHERE campusId = ?  AND isHide = FALSE 
            ORDER BY adminName ASC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $currentCampusId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $employees[$row['id']] = $row['adminName'];
    }
    $stmt->close();
    return $employees;
}

// 初始化基础数据
$clientIP = getClientIP(); // 客户端IP
$userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '未知设备'; // 客户端设备
$dashboardUrl = "../admin{$currentAdminType}/admin{$currentAdminType}_dashboard.php"; // 控制台跳转路径
$validEmployees = getValidEmployees($conn, $currentCampusId); // 可操作的员工列表
$success = ''; // 成功提示信息
$error = ''; // 错误提示信息


// -------------------------- 业务逻辑：添加基本工资 --------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_base_salary'])) {
    // 接收并过滤表单数据
    $adminId = (int)$_POST['adminId']; // 员工ID（关联admin_info.id）
    $baseSalary = trim($_POST['baseSalary']);
    $lessonFee = trim($_POST['lessonFee']) ?: 0; // 课时费默认0
    $studentTransFee = trim($_POST['studentTransFee']);
    $remark = trim($_POST['remark'] ?? '');

    // 1. 数据验证
    if (empty($validEmployees[$adminId])) {
        $error = "请选择有效的员工（仅支持当前校区及公共校区未删除员工）";
    } elseif (empty($baseSalary) || !is_numeric($baseSalary) || $baseSalary < 0) {
        $error = "每月基本工资不能为空，且必须为大于等于0的数字";
    } else {
        // 2. 防止重复添加：同一员工只能有一条基本工资记录
        $checkDuplicateSql = "SELECT id FROM base_salary WHERE adminId = ?";
        $checkDuplicateStmt = $conn->prepare($checkDuplicateSql);
        $checkDuplicateStmt->bind_param("i", $adminId);
        $checkDuplicateStmt->execute();
        $checkDuplicateResult = $checkDuplicateStmt->get_result();

        if ($checkDuplicateResult->num_rows > 0) {
            $error = "员工【{$validEmployees[$adminId]}】已存在基本工资记录，不可重复添加";
            $checkDuplicateStmt->close();
            recordOperationLog($conn, $currentAdminId, '添加基本工资', "添加失败：{$error}", 0, $clientIP, $userAgent);
        } else {
            $checkDuplicateStmt->close();
            // 3. 执行添加操作
            $addSql = "INSERT INTO base_salary (
                        adminId, baseSalary, lessonFee, studentTransFee, remark
                      ) VALUES (?, ?, ?, ?, ?)";
            $addStmt = $conn->prepare($addSql);
            $addStmt->bind_param(
                "iddss", 
                $adminId, 
                $baseSalary, 
                $lessonFee, 
                $studentTransFee, 
                $remark
            );

            if ($addStmt->execute()) {
                $newId = $addStmt->insert_id;
                $success = "员工【{$validEmployees[$adminId]}】基本工资记录添加成功（记录ID：{$newId}）";
                // 记录成功日志（含关键数据）
                recordOperationLog(
                    $conn, $currentAdminId, '添加基本工资', 
                    "添加成功（记录ID：{$newId}，员工ID：{$adminId}，员工姓名：{$validEmployees[$adminId]}，基本工资：{$baseSalary}元，课时费：{$lessonFee}元）", 
                    1, $clientIP, $userAgent
                );
            } else {
                $error = "添加失败：" . $conn->error;
                recordOperationLog($conn, $currentAdminId, '添加基本工资', "添加失败：{$error}（员工ID：{$adminId}）", 0, $clientIP, $userAgent);
            }
            $addStmt->close();
        }
    }
}


// -------------------------- 业务逻辑：编辑基本工资 --------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_base_salary'])) {
    // 接收并过滤表单数据
    $id = (int)$_POST['id']; // 基本工资记录ID
    $adminId = (int)$_POST['adminId']; // 员工ID（不可修改，隐藏域传递）
    $baseSalary = trim($_POST['baseSalary']);
    $lessonFee = trim($_POST['lessonFee']) ?: 0;
    $studentTransFee = trim($_POST['studentTransFee']);
    $remark = trim($_POST['remark'] ?? '');

    // 1. 验证记录是否存在
    $checkRecordSql = "SELECT * FROM base_salary WHERE id = ?";
    $checkRecordStmt = $conn->prepare($checkRecordSql);
    $checkRecordStmt->bind_param("i", $id);
    $checkRecordStmt->execute();
    $recordResult = $checkRecordStmt->get_result();

    if ($recordResult->num_rows === 0) {
        $error = "基本工资记录不存在（记录ID：{$id}）";
        recordOperationLog($conn, $currentAdminId, '编辑基本工资', "编辑失败：{$error}", 0, $clientIP, $userAgent);
        $checkRecordStmt->close();
    } else {
        $oldRecord = $recordResult->fetch_assoc();
        $checkRecordStmt->close();

        // 2. 验证员工权限（员工必须属于当前校区或公共校区，且未删除）
        $checkEmpSql = "SELECT campusId, adminName FROM admin_info WHERE id = ? AND isHide = FALSE";
        $checkEmpStmt = $conn->prepare($checkEmpSql);
        $checkEmpStmt->bind_param("i", $adminId);
        $checkEmpStmt->execute();
        $empResult = $checkEmpStmt->get_result();

        if ($empResult->num_rows === 0) {
            $error = "关联员工不存在或已被删除（员工ID：{$adminId}）";
            recordOperationLog($conn, $currentAdminId, '编辑基本工资', "编辑失败：{$error}（记录ID：{$id}）", 0, $clientIP, $userAgent);
            $checkEmpStmt->close();
        } else {
            $empData = $empResult->fetch_assoc();
            $empCampusId = $empData['campusId'];
            $empName = $empData['adminName'];
            $checkEmpStmt->close();

            // 3. 验证校区权限（仅允许编辑当前校区或公共校区数据）
            if (!in_array($empCampusId, [$currentCampusId, 1])) {
                $error = "您没有权限编辑非本校区及非公共校区的员工基本工资（员工所属校区ID：{$empCampusId}）";
                recordOperationLog($conn, $currentAdminId, '编辑基本工资', "编辑失败：{$error}（记录ID：{$id}，员工ID：{$adminId}）", 0, $clientIP, $userAgent);
            } else {
                // 4. 验证表单数据合法性
                if (empty($baseSalary) || !is_numeric($baseSalary) || $baseSalary < 0) {
                    $error = "每月基本工资不能为空，且必须为大于等于0的数字";
                    recordOperationLog($conn, $currentAdminId, '编辑基本工资', "编辑失败：{$error}（记录ID：{$id}）", 0, $clientIP, $userAgent);
                } else {
                    // 5. 执行更新操作
                    $editSql = "UPDATE base_salary SET 
                                baseSalary = ?, lessonFee = ?, studentTransFee = ?, remark = ? 
                                WHERE id = ?";
                    $editStmt = $conn->prepare($editSql);
                    $editStmt->bind_param("ddssi", $baseSalary, $lessonFee, $studentTransFee, $remark, $id);

                    if ($editStmt->execute()) {
                        $oldBaseSalary = $oldRecord['baseSalary'];
                        $success = "员工【{$empName}】基本工资记录更新成功（记录ID：{$id}）";
                        // 记录成功日志（含新旧数据对比）
                        recordOperationLog(
                            $conn, $currentAdminId, '编辑基本工资', 
                            "编辑成功（记录ID：{$id}，员工ID：{$adminId}，员工姓名：{$empName}，原基本工资：{$oldBaseSalary}元，新基本工资：{$baseSalary}元）", 
                            1, $clientIP, $userAgent
                        );
                    } else {
                        $error = "更新失败：" . $conn->error;
                        recordOperationLog($conn, $currentAdminId, '编辑基本工资', "编辑失败：{$error}（记录ID：{$id}）", 0, $clientIP, $userAgent);
                    }
                    $editStmt->close();
                }
            }
        }
    }
}


// -------------------------- 业务逻辑：删除基本工资 --------------------------
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];

    // 1. 验证记录及员工权限
    $checkSql = "SELECT bs.adminId, ai.adminName, ai.campusId 
                 FROM base_salary bs 
                 LEFT JOIN admin_info ai ON bs.adminId = ai.id 
                 WHERE bs.id = ? AND ai.isHide = FALSE";
    $checkStmt = $conn->prepare($checkSql);
    $checkStmt->bind_param("i", $id);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();

    if ($checkResult->num_rows === 0) {
        $error = "基本工资记录不存在或关联员工已被删除（记录ID：{$id}）";
        recordOperationLog($conn, $currentAdminId, '删除基本工资', "删除失败：{$error}", 0, $clientIP, $userAgent);
    } else {
        $data = $checkResult->fetch_assoc();
        $empId = $data['adminId'];
        $empName = $data['adminName'];
        $empCampusId = $data['campusId'];
        $checkStmt->close();

        // 2. 验证校区权限
        if (!in_array($empCampusId, [$currentCampusId, 1])) {
            $error = "您没有权限删除非本校区及非公共校区的员工基本工资（员工所属校区ID：{$empCampusId}）";
            recordOperationLog($conn, $currentAdminId, '删除基本工资', "删除失败：{$error}（记录ID：{$id}，员工ID：{$empId}）", 0, $clientIP, $userAgent);
        } else {
            // 3. 执行删除操作
            $delSql = "DELETE FROM base_salary WHERE id = ?";
            $delStmt = $conn->prepare($delSql);
            $delStmt->bind_param("i", $id);

            if ($delStmt->execute()) {
                $success = "员工【{$empName}】基本工资记录已删除（记录ID：{$id}）";
                recordOperationLog(
                    $conn, $currentAdminId, '删除基本工资', 
                    "删除成功（记录ID：{$id}，员工ID：{$empId}，员工姓名：{$empName}）", 
                    1, $clientIP, $userAgent
                );
            } else {
                $error = "删除失败：" . $conn->error;
                recordOperationLog($conn, $currentAdminId, '删除基本工资', "删除失败：{$error}（记录ID：{$id}）", 0, $clientIP, $userAgent);
            }
            $delStmt->close();
        }
    }
    $checkStmt->close();

    // 跳转回列表页（保留搜索条件）
    $redirectUrl = $_SERVER['PHP_SELF'];
    if (isset($_GET['search'])) {
        $redirectUrl .= "?search=" . urlencode($_GET['search']);
    }
    header("Location: " . $redirectUrl);
    exit();
}


// -------------------------- 业务逻辑：列表查询（分页+搜索） --------------------------
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1; // 当前页码
$limit = 20; // 每页显示条数
$offset = ($page - 1) * $limit; // 数据偏移量
$search = isset($_GET['search']) ? trim($_GET['search']) : ''; // 搜索关键词

// 构建查询条件（仅查询当前校区）
$conditions = "WHERE (campusId = {$currentCampusId} )";
if (!empty($search)) {
    $searchEscaped = $conn->real_escape_string($search); // 防SQL注入
    $conditions .= " AND (
        adminName LIKE '%{$searchEscaped}%' OR 
        baseSalary LIKE '%{$searchEscaped}%' OR
        lessonFee LIKE '%{$searchEscaped}%' OR
        studentTransFee LIKE '%{$searchEscaped}%' OR
        remark LIKE '%{$searchEscaped}%'
    )";
}

// 1. 查询总记录数（从视图base_salary_view读取）
$countSql = "SELECT COUNT(*) AS total FROM base_salary_view {$conditions}";
$countResult = $conn->query($countSql);
$total = 0;
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}

// 2. 计算总页数
$totalPages = ceil($total / $limit);

// 3. 查询当前页数据（从视图读取，含关联的员工姓名）
$baseSalaries = [];
$listSql = "SELECT * FROM base_salary_view 
            {$conditions} 
            ORDER BY id DESC 
            LIMIT {$limit} OFFSET {$offset}";
$listResult = $conn->query($listSql);
if ($listResult) {
    while ($row = $listResult->fetch_assoc()) {
        $baseSalaries[] = $row;
    }
    $listResult->close();
}

// 关闭数据库连接
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>基本工资管理</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    
    <!-- Tailwind配置（全局统一颜色体系） -->
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#165DFF', // 主色（蓝）
                        danger: '#FF4D4F',  // 危险色（红）
                        success: '#52C41A'  // 成功色（绿）
                    },
                }
            }
        }
    </script>
    
    <!-- 自定义工具类（全局复用，避免重复代码） -->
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
            /* 弹窗样式（固定层级和定位，确保显示正常） */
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
                box-shadow: 0 4px 20px rgba(0, 0, 0, 0.15) !important;
            }
        }
    </style>
</head>
<body class="bg-gray-50 font-sans text-gray-800">
    <!-- 顶部导航（全局统一布局，仅调整标题和图标） -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <!-- 左侧：返回控制台 + 页面标题 -->
                <div class="flex items-center space-x-4">
                    <a href="<?php echo $dashboardUrl; ?>" class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-money text-primary text-2xl"></i>
                    <span class="text-xl font-bold text-gray-800">基本工资管理</span>
                    <!-- 管理员身份标识 -->
                    <span class="ml-3 text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        管理员: <?php echo htmlspecialchars($admin_info['adminName']); ?> (<?php echo $currentAdminType; ?>级)
                    </span>
                </div>
                
                <!-- 右侧：用户信息菜单（全局统一） -->
                <div class="relative">
                    <button id="user-menu-button" class="flex items-center space-x-2 focus:outline-none">
                        <img class="h-8 w-8 rounded-full object-cover" src="https://picsum.photos/id/1005/40/40" alt="管理员头像">
                        <span class="hidden md:inline-block text-sm font-medium text-gray-700">
                            <?php echo htmlspecialchars($admin_info['adminName']); ?>
                        </span>
                        <i class="fa fa-chevron-down text-xs text-gray-500"></i>
                    </button>
                    
                    <!-- 用户下拉菜单（隐藏状态，点击显示） -->
                    <div id="user-menu" class="hidden absolute right-0 mt-2 w-48 bg-white shadow-lg rounded-md py-1 z-50">
                        <a href="#" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 transition-colors">
                            <i class="fa fa-user mr-2"></i>个人资料
                        </a>
                        <a href="../logout.php" class="block px-4 py-2 text-sm text-danger hover:bg-gray-100 transition-colors">
                            <i class="fa fa-sign-out mr-2"></i>退出登录
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </header>

    <!-- 主内容区（顶部留20px间距，避免被导航遮挡） -->
    <main class="container mx-auto p-4 pt-20">
        <!-- 页面标题与描述 -->
        <div class="mb-6">
            <h1 class="text-xl font-bold text-gray-800">基本工资管理</h1>
            <p class="text-gray-500 mt-1">管理当前校区及公共校区（ID：1）员工的基本工资、课时费及学生接送费用设置</p>
        </div>
        
        <!-- 操作消息提示（成功/失败状态） -->
        <?php if (!empty($success)): ?>
        <div class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-md mb-6 flex items-center">
            <i class="fa fa-check-circle mr-2 text-green-500"></i>
            <span><?php echo htmlspecialchars($success); ?></span>
        </div>
        <?php endif; ?>
        <?php if (!empty($error)): ?>
        <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-md mb-6 flex items-center">
            <i class="fa fa-exclamation-circle mr-2 text-red-500"></i>
            <span><?php echo htmlspecialchars($error); ?></span>
        </div>
        <?php endif; ?>
        
        <!-- 功能区：搜索 + 添加按钮（布局自适应） -->
        <div class="bg-white rounded-md shadow-sm border border-gray-200 p-4 mb-6">
            <form method="get" class="flex flex-col md:flex-row gap-4 items-center justify-between">
                <!-- 搜索框（占满剩余宽度，最大宽度限制） -->
                <div class="flex items-center flex-1 max-w-md">
                    <input type="text" name="search" placeholder="搜索员工姓名、工资金额或备注..." 
                           value="<?php echo htmlspecialchars($search); ?>"
                           class="flex-1 px-3 py-2 border border-gray-300 rounded-l-md focus:outline-none focus:ring-1 focus:ring-primary focus:border-transparent">
                    <button type="submit" class="bg-primary text-white px-3 py-2 rounded-r-md hover:bg-primary/90 transition-colors">
                        <i class="fa fa-search"></i>
                    </button>
                </div>
                
                <!-- 重置按钮（仅搜索时显示） -->
                <?php if (!empty($search)): ?>
                <a href="base_salary.php" class="text-gray-500 hover:text-gray-700 transition-colors self-center">
                    <i class="fa fa-refresh mr-1"></i> 重置
                </a>
                <?php endif; ?>
                
                <!-- 添加按钮（右对齐，自适应时居中） -->
                <button id="add-base-salary-btn" type="button" class="btn btn-primary self-end md:self-auto">
                    <i class="fa fa-plus mr-1"></i> 添加基本工资记录
                </button>
            </form>
        </div>
        
        <!-- 基本工资列表表格（响应式滚动，避免内容溢出） -->
        <div class="bg-white rounded-md shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">记录ID</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">员工姓名</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">每月基本工资(元)</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">课时费单价(元)</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">学生接送费用(元)</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">备注</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($baseSalaries)): ?>
                        <!-- 无数据提示（区分“无数据”和“搜索无结果”） -->
                        <tr>
                            <td colspan="7" class="px-4 py-8 text-center text-gray-500">
                                <?php echo empty($search) ? '暂无基本工资记录，请点击"添加基本工资记录"创建' : '没有找到匹配的基本工资记录'; ?>
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($baseSalaries as $salary): ?>
                        <tr class="hover:bg-gray-50 transition-colors">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $salary['id']; ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-gray-900"><?php echo htmlspecialchars($salary['adminName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo number_format($salary['baseSalary'], 2); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo number_format($salary['lessonFee'], 2); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo number_format($salary['studentTransFee'], 2); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($salary['remark'] ?? '无'); ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <!-- 编辑按钮（通过data-*传递数据给JS） -->
                                <button class="edit-base-salary text-primary hover:text-primary/80 mr-3 transition-colors" 
                                        data-id="<?php echo htmlspecialchars($salary['id']); ?>"
                                        data-adminid="<?php echo htmlspecialchars($salary['adminId']); ?>"
                                        data-adminname="<?php echo htmlspecialchars($salary['adminName']); ?>"
                                        data-basesalary="<?php echo htmlspecialchars($salary['baseSalary']); ?>"
                                        data-lessonfee="<?php echo htmlspecialchars($salary['lessonFee']); ?>"
                                        data-studenttransfee="<?php echo htmlspecialchars($salary['studentTransFee']); ?>"
                                        data-remark="<?php echo htmlspecialchars($salary['remark'] ?? ''); ?>">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </button>
                                
                                <!-- 删除按钮（带确认提示，保留搜索条件） -->
                                <a href="?delete=<?php echo $salary['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                                   class="text-danger hover:text-danger/80 transition-colors"
                                   onclick="return confirm('确定要删除员工【<?php echo htmlspecialchars($salary['adminName']); ?>】的基本工资记录（ID：<?php echo $salary['id']; ?>）吗？此操作不可恢复！')">
                                    <i class="fa fa-trash mr-1"></i>删除
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            
            <!-- 分页控件（仅当总页数>1时显示） -->
            <?php if ($totalPages > 1): ?>
            <div class="px-4 py-3 bg-gray-50 border-t border-gray-200 flex items-center justify-between">
                <div class="text-sm text-gray-700">
                    显示第 <?php echo $offset + 1; ?>-<?php echo min($offset + $limit, $total); ?> 条，共 <?php echo $total; ?> 条记录
                </div>
                <div class="flex items-center gap-1">
                    <!-- 首页/上一页（禁用状态处理） -->
                    <?php if ($page > 1): ?>
                    <a href="?page=1<?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded-md text-sm hover:bg-gray-100 transition-colors">首页</a>
                    <a href="?page=<?php echo $page - 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded-md text-sm hover:bg-gray-100 transition-colors">上一页</a>
                    <?php else: ?>
                    <span class="px-3 py-1 border border-gray-200 rounded-md text-sm text-gray-400 bg-gray-50 cursor-not-allowed">首页</span>
                    <span class="px-3 py-1 border border-gray-200 rounded-md text-sm text-gray-400 bg-gray-50 cursor-not-allowed">上一页</span>
                    <?php endif; ?>
                    
                    <!-- 当前页（高亮显示） -->
                    <span class="px-3 py-1 border border-primary bg-primary text-white rounded-md text-sm"><?php echo $page; ?></span>
                    
                    <!-- 下一页/末页（禁用状态处理） -->
                    <?php if ($page < $totalPages): ?>
                    <a href="?page=<?php echo $page + 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded-md text-sm hover:bg-gray-100 transition-colors">下一页</a>
                    <a href="?page=<?php echo $totalPages; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded-md text-sm hover:bg-gray-100 transition-colors">末页</a>
                    <?php else: ?>
                    <span class="px-3 py-1 border border-gray-200 rounded-md text-sm text-gray-400 bg-gray-50 cursor-not-allowed">下一页</span>
                    <span class="px-3 py-1 border border-gray-200 rounded-md text-sm text-gray-400 bg-gray-50 cursor-not-allowed">末页</span>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>
    
    <!-- 添加基本工资弹窗（默认隐藏） -->
    <div id="add-base-salary-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="modal-backdrop absolute inset-0"></div>
        <div class="modal-content bg-white rounded-md">
            <!-- 弹窗头部 -->
            <div class="p-4 border-b border-gray-200 flex justify-between items-center">
                <h3 class="font-medium text-lg text-gray-800">添加基本工资记录</h3>
                <button id="close-add-modal" class="text-gray-500 hover:text-gray-700 focus:outline-none">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <!-- 弹窗表单 -->
            <form method="post" class="p-4">
                <input type="hidden" name="add_base_salary" value="1">
                
                <div class="mb-4">
                    <label for="adminId" class="block text-sm font-medium text-gray-700 mb-1">员工姓名 <span class="text-danger">*</span></label>
                    <select id="adminId" name="adminId" required
                            class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary focus:border-transparent">
                        <option value="">-- 请选择员工 --</option>
                        <?php foreach ($validEmployees as $empId => $empName): ?>
                        <option value="<?php echo $empId; ?>"><?php echo htmlspecialchars($empName); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="mb-4">
                    <label for="baseSalary" class="block text-sm font-medium text-gray-700 mb-1">每月基本工资（元） <span class="text-danger">*</span></label>
                    <input type="number" step="0.01" min="0" id="baseSalary" name="baseSalary" required
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary focus:border-transparent"
                           placeholder="例如：5000.00">
                </div>
                
                <div class="mb-4">
                    <label for="lessonFee" class="block text-sm font-medium text-gray-700 mb-1">课时费单价（元/课时）</label>
                    <input type="number" step="0.01" min="0" id="lessonFee" name="lessonFee"
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary focus:border-transparent"
                           placeholder="例如：3.00（默认为0）">
                </div>
                
                <div class="mb-4">
                    <label for="studentTransFee" class="block text-sm font-medium text-gray-700 mb-1">学生接送费用（元/位）</label>
                    <input type="number" step="0.01" min="0" id="studentTransFee" name="studentTransFee"
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary focus:border-transparent"
                           placeholder="例如：5.00（可选）">
                </div>
                
                <div class="mb-6">
                    <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary focus:border-transparent"
                              placeholder="请输入备注信息（可选）"></textarea>
                </div>
                
                <!-- 操作按钮 -->
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-add" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">添加基本工资记录</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- 编辑基本工资弹窗（默认隐藏） -->
    <div id="edit-base-salary-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="modal-backdrop absolute inset-0"></div>
        <div class="modal-content bg-white rounded-md">
            <!-- 弹窗头部 -->
            <div class="p-4 border-b border-gray-200 flex justify-between items-center">
                <h3 class="font-medium text-lg text-gray-800">编辑基本工资记录</h3>
                <button id="close-edit-modal" class="text-gray-500 hover:text-gray-700 focus:outline-none">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <!-- 弹窗表单 -->
            <form method="post" class="p-4">
                <input type="hidden" name="edit_base_salary" value="1">
                <input type="hidden" id="edit-id" name="id" value="">
                <input type="hidden" id="edit-adminId" name="adminId" value="">
                
                <div class="mb-4">
                    <label for="edit-adminName" class="block text-sm font-medium text-gray-700 mb-1">员工姓名 <span class="text-danger">*</span></label>
                    <input type="text" id="edit-adminName" readonly
                           class="w-full px-3 py-2 border border-gray-300 rounded-md bg-gray-50 focus:outline-none focus:ring-1 focus:ring-primary focus:border-transparent"
                           placeholder="员工姓名">
                </div>
                
                <div class="mb-4">
                    <label for="edit-baseSalary" class="block text-sm font-medium text-gray-700 mb-1">每月基本工资（元） <span class="text-danger">*</span></label>
                    <input type="number" step="0.01" min="0" id="edit-baseSalary" name="baseSalary" required
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary focus:border-transparent"
                           placeholder="例如：5000.00">
                </div>
                
                <div class="mb-4">
                    <label for="edit-lessonFee" class="block text-sm font-medium text-gray-700 mb-1">课时费单价（元）</label>
                    <input type="number" step="0.01" min="0" id="edit-lessonFee" name="lessonFee"
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary focus:border-transparent"
                           placeholder="例如：50.00">
                </div>
                
                <div class="mb-4">
                    <label for="edit-studentTransFee" class="block text-sm font-medium text-gray-700 mb-1">学生接送费用（元）</label>
                    <input type="number" step="0.01" min="0" id="edit-studentTransFee" name="studentTransFee"
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary focus:border-transparent"
                           placeholder="例如：200.00">
                </div>
                
                <div class="mb-6">
                    <label for="edit-remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="edit-remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-1 focus:ring-primary focus:border-transparent"
                              placeholder="请输入备注信息（可选）"></textarea>
                </div>
                
                <!-- 操作按钮 -->
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-edit" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">保存修改</button>
                </div>
            </form>
        </div>
    </div>

    <!-- JavaScript交互逻辑（弹窗控制、用户菜单等） -->
    <script>
        // DOM元素获取
        const userMenuButton = document.getElementById('user-menu-button');
        const userMenu = document.getElementById('user-menu');
        
        // 添加弹窗相关元素
        const addBaseSalaryBtn = document.getElementById('add-base-salary-btn');
        const addBaseSalaryModal = document.getElementById('add-base-salary-modal');
        const closeAddModal = document.getElementById('close-add-modal');
        const cancelAdd = document.getElementById('cancel-add');
        
        // 编辑弹窗相关元素
        const editBaseSalaryModal = document.getElementById('edit-base-salary-modal');
        const closeEditModal = document.getElementById('close-edit-modal');
        const cancelEdit = document.getElementById('cancel-edit');
        const editButtons = document.querySelectorAll('.edit-base-salary');
        
        /**
         * 显示弹窗（通用函数）
         * @param {HTMLElement} modal 弹窗元素
         */
        function showModal(modal) {
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            document.body.classList.add('overflow-hidden'); // 禁止页面滚动
        }
        
        /**
         * 隐藏弹窗（通用函数）
         * @param {HTMLElement} modal 弹窗元素
         */
        function hideModal(modal) {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            document.body.classList.remove('overflow-hidden'); // 恢复页面滚动
        }
        
        // 1. 用户菜单切换显示/隐藏
        userMenuButton.addEventListener('click', () => {
            userMenu.classList.toggle('hidden');
        });
        // 点击页面其他区域关闭用户菜单
        document.addEventListener('click', (e) => {
            if (!userMenuButton.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
        });
        
        // 2. 添加弹窗控制
        addBaseSalaryBtn.addEventListener('click', () => showModal(addBaseSalaryModal));
        closeAddModal.addEventListener('click', () => hideModal(addBaseSalaryModal));
        cancelAdd.addEventListener('click', () => hideModal(addBaseSalaryModal));
        
        // 3. 编辑弹窗控制（填充数据+显示）
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                // 读取按钮上的data-*数据
                const salaryData = {
                    id: button.dataset.id,
                    adminid: button.dataset.adminid,
                    adminname: button.dataset.adminname,
                    basesalary: button.dataset.basesalary,
                    lessonfee: button.dataset.lessonfee,
                    studenttransfee: button.dataset.studenttransfee,
                    remark: button.dataset.remark
                };
                
                // 填充表单数据
                document.getElementById('edit-id').value = salaryData.id;
                document.getElementById('edit-adminId').value = salaryData.adminid;
                document.getElementById('edit-adminName').value = salaryData.adminname;
                document.getElementById('edit-baseSalary').value = salaryData.basesalary;
                document.getElementById('edit-lessonFee').value = salaryData.lessonfee;
                document.getElementById('edit-studentTransFee').value = salaryData.studenttransfee;
                document.getElementById('edit-remark').value = salaryData.remark;
                
                // 显示弹窗
                showModal(editBaseSalaryModal);
            });
        });
        // 编辑弹窗关闭
        closeEditModal.addEventListener('click', () => hideModal(editBaseSalaryModal));
        cancelEdit.addEventListener('click', () => hideModal(editBaseSalaryModal));
        
        // 4. ESC键关闭弹窗（提升用户体验）
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                if (!addBaseSalaryModal.classList.contains('hidden')) {
                    hideModal(addBaseSalaryModal);
                } else if (!editBaseSalaryModal.classList.contains('hidden')) {
                    hideModal(editBaseSalaryModal);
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