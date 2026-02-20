<?php
session_start();

// 错误报告设置（调试用，上线后可关闭）
error_reporting(E_ALL);
ini_set('display_errors', 1);

// 权限验证-是否已经登录
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../logout.php");
    exit();
}

// 获取管理员的信息
$admin_info = $_SESSION['admin_info'];
$adminCampusId = isset($admin_info['campusId']) && is_numeric($admin_info['campusId']) ? intval($admin_info['campusId']) : 0;

// 判断管理员是否是10级管理员
if ($admin_info['adminType'] != 10) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}

// 引入数据库连接文件
include '../db_connection.php';

// 检查数据库连接
if ($conn->connect_error) {
    die("数据库连接失败: " . $conn->connect_error);
}

// 处理分页参数
$page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? intval($_GET['page']) : 1;
$pageSize = 20; // 每页显示20条
$offset = ($page - 1) * $pageSize;

// 处理筛选参数（使用session保持状态）
// 任务类型筛选 - 默认显示全部类型
if (isset($_POST['filter_task_type'])) {
    $_SESSION['filter_task_type'] = $_POST['filter_task_type'];
} elseif (!isset($_SESSION['filter_task_type'])) {
    $_SESSION['filter_task_type'] = '';
}
$current_task_type = $_SESSION['filter_task_type'];

// 等级筛选 - 默认显示全部等级，修复0级筛选问题
if (isset($_POST['filter_rank'])) {
    $_SESSION['filter_rank'] = $_POST['filter_rank'] !== '' ? intval($_POST['filter_rank']) : '';
} elseif (!isset($_SESSION['filter_rank'])) {
    $_SESSION['filter_rank'] = '';
}
$current_rank = $_SESSION['filter_rank'];

// 建议执行人筛选 - 默认显示全部人员
if (isset($_POST['filter_admin_type'])) {
    $_SESSION['filter_admin_type'] = $_POST['filter_admin_type'];
}
$current_admin_type = isset($_SESSION['filter_admin_type']) ? $_SESSION['filter_admin_type'] : '';

// 清除筛选条件
if (isset($_POST['clear_filters'])) {
    $_SESSION['filter_task_type'] = '';
    $_SESSION['filter_rank'] = '';
    unset($_SESSION['filter_admin_type']);
    $current_task_type = '';
    $current_rank = '';
    $current_admin_type = '';
}

// 预加载下拉框数据
$adminTypeOptions = [];
$taskTypeOptions = [];
$taskTypeError = '';
$campusName = '';

// 获取当前管理员所在校区名称
$campusResult = $conn->query("SELECT campusName FROM campus_info WHERE id = $adminCampusId");
if ($campusResult && $campusResult->num_rows > 0) {
    $campusRow = $campusResult->fetch_assoc();
    $campusName = $campusRow['campusName'];
    $campusResult->free();
}

// 获取admin_type中编号>1的类型
$adminTypeResult = $conn->query("SELECT adminTypeNo, adminTypeName FROM admin_type WHERE adminTypeNo > 1 ORDER BY adminTypeNo ASC");
if ($adminTypeResult) {
    while ($row = $adminTypeResult->fetch_assoc()) {
        $adminTypeOptions[] = $row;
    }
    $adminTypeResult->free();
} else {
    error_log("获取管理员类型失败: " . $conn->error);
}

// 获取所有任务类型
$taskTypeQuery = "SELECT id, taskType FROM tasks_type ORDER BY 
                  CASE taskType 
                      WHEN '每天' THEN 1 
                      WHEN '每周' THEN 2 
                      WHEN '每月' THEN 3 
                      WHEN '每年' THEN 4 
                      WHEN '仅一次' THEN 5 
                      ELSE 6 
                  END ASC";
$taskTypeResult = $conn->query($taskTypeQuery);

if (!$taskTypeResult) {
    $taskTypeError = "获取任务类型失败: " . $conn->error . "。查询语句: " . $taskTypeQuery;
    error_log($taskTypeError);
} else {
    // 检查是否有数据
    if ($taskTypeResult->num_rows == 0) {
        $taskTypeError = "tasks_type表中没有数据，请先添加任务类型";
        error_log($taskTypeError);
    } else {
        while ($row = $taskTypeResult->fetch_assoc()) {
            $taskTypeOptions[] = $row;
        }
        $taskTypeResult->free();
    }
}

// 处理删除操作
if (isset($_POST['action']) && $_POST['action'] == 'delete' && isset($_POST['id'])) {
    $id = intval($_POST['id']);
    
    // 先检查任务所属校区
    $checkStmt = $conn->prepare("SELECT campusId FROM tasks_info WHERE id = ?");
    $checkStmt->bind_param("i", $id);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    
    if ($checkResult->num_rows > 0) {
        $taskData = $checkResult->fetch_assoc();
        // 只有自己校区的任务才能删除
        if ($taskData['campusId'] != $adminCampusId) {
            echo "您没有权限删除非本校区的任务";
            $checkStmt->close();
            $conn->close();
            exit();
        }
    } else {
        echo "任务不存在";
        $checkStmt->close();
        $conn->close();
        exit();
    }
    $checkStmt->close();
    
    $stmt = $conn->prepare("DELETE FROM tasks_info WHERE id = ?");
    if (!$stmt) {
        echo "删除SQL预处理失败: " . $conn->error;
        $conn->close();
        exit();
    }
    $stmt->bind_param("i", $id);
    $result = $stmt->execute();
    echo $result ? "success" : "error: " . $stmt->error;
    $stmt->close();
    $conn->close();
    exit();
}

// 处理添加操作
if (isset($_POST['action']) && $_POST['action'] == 'add') {
    $taskTypeId = intval($_POST['taskTypeId']);
    $taskDate = (string)trim($_POST['taskDate']);
    $taskTime = trim($_POST['taskTime']);
    $taskDescription = trim($_POST['taskDescription']);
    $taskRank = intval($_POST['taskRank']);
    $adminTypeNo = empty($_POST['adminTypeNo']) ? null : intval($_POST['adminTypeNo']);
    $toModify = isset($_POST['toModify']) ? 1 : 0;
    $campusId = $adminCampusId; // 添加的任务只能属于自己的校区
    $remark = trim($_POST['remark']);
    
    // 验证必填项
    if ($taskTypeId <= 0 || empty($taskDescription)) {
        echo "任务类型和任务内容不能为空";
        $conn->close();
        exit();
    }
    
    // 根据任务类型获取对应的周期类型，用于日期验证
    $cycleType = '';
    $stmt = $conn->prepare("SELECT taskType FROM tasks_type WHERE id = ?");
    if ($stmt) {
        $stmt->bind_param("i", $taskTypeId);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $cycleType = $row['taskType'];
        }
        $stmt->close();
    }
    
    // 根据实际任务类型验证日期格式
    $dateValid = true;
    switch ($cycleType) {
        case '每天':
            if ($taskDate != '0') $dateValid = false;
            break;
        case '每周':
            if (!preg_match('/^[1-7]$/', $taskDate)) $dateValid = false;
            break;
        case '每月':
            if (!preg_match('/^([1-9]|[12][0-9]|3[01])$/', $taskDate)) $dateValid = false;
            break;
        case '每年':
            if (!preg_match('/^(0[1-9]|1[0-2])(0[1-9]|[12][0-9]|3[01])$/', $taskDate)) $dateValid = false;
            break;
        case '仅一次':
            if (!preg_match('/^\d{8}$/', $taskDate)) $dateValid = false;
            break;
        default:
            $dateValid = false;
            break;
    }
    
    if (!$dateValid) {
        echo "任务日期格式不正确，{$cycleType}任务的日期格式有特定要求";
        $conn->close();
        exit();
    }
    
    // 添加SQL
    $sql = "INSERT INTO tasks_info (taskTypeId, taskDate, taskTime, taskDescription, taskRank, adminTypeNo, toModify, campusId, remark) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        echo "添加SQL预处理失败: " . $conn->error;
        $conn->close();
        exit();
    }
    $stmt->bind_param("isssiisis", $taskTypeId, $taskDate, $taskTime, $taskDescription, $taskRank, $adminTypeNo, $toModify, $campusId, $remark);
    $result = $stmt->execute();
    
    if ($result) {
        echo "success";
    } else {
        echo "添加失败：" . $stmt->error;
    }
    
    $stmt->close();
    $conn->close();
    exit();
}

// 处理更新操作
if (isset($_POST['action']) && $_POST['action'] == 'update') {
    $id = intval($_POST['id']);
    $taskTypeId = intval($_POST['taskTypeId']);
    $taskDate = trim($_POST['taskDate']);
    $taskTime = trim($_POST['taskTime']);
    $taskDescription = trim($_POST['taskDescription']);
    $taskRank = intval($_POST['taskRank']);
    $adminTypeNo = empty($_POST['adminTypeNo']) ? null : intval($_POST['adminTypeNo']);
    $toModify = isset($_POST['toModify']) ? 1 : 0;
    $remark = trim($_POST['remark']);
    
    // 验证必填项
    if ($taskTypeId <= 0 || empty($taskDescription) || $id <= 0) {
        echo "数据不完整";
        $conn->close();
        exit();
    }
    
    // 先检查任务所属校区
    $checkStmt = $conn->prepare("SELECT campusId FROM tasks_info WHERE id = ?");
    $checkStmt->bind_param("i", $id);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    
    if ($checkResult->num_rows > 0) {
        $taskData = $checkResult->fetch_assoc();
        // 只有自己校区的任务才能更新
        if ($taskData['campusId'] != $adminCampusId) {
            echo "您没有权限修改非本校区的任务";
            $checkStmt->close();
            $conn->close();
            exit();
        }
    } else {
        echo "任务不存在";
        $checkStmt->close();
        $conn->close();
        exit();
    }
    $checkStmt->close();
    
    // 获取任务类型用于日期验证
    $cycleType = '';
    $stmt = $conn->prepare("SELECT taskType FROM tasks_type WHERE id = ?");
    if ($stmt) {
        $stmt->bind_param("i", $taskTypeId);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $cycleType = $row['taskType'];
        }
        $stmt->close();
    }
    
    // 日期格式验证
    $dateValid = true;
    switch ($cycleType) {
        case '每天':
            if ($taskDate != '0') $dateValid = false;
            break;
        case '每周':
            if (!preg_match('/^[1-7]$/', $taskDate)) $dateValid = false;
            break;
        case '每月':
            if (!preg_match('/^([1-9]|[12][0-9]|3[01])$/', $taskDate)) $dateValid = false;
            break;
        case '每年':
            if (!preg_match('/^(0[1-9]|1[0-2])(0[1-9]|[12][0-9]|3[01])$/', $taskDate)) $dateValid = false;
            break;
        case '仅一次':
            if (!preg_match('/^\d{8}$/', $taskDate)) $dateValid = false;
            break;
        default:
            $dateValid = false;
            break;
    }
    
    if (!$dateValid) {
        echo "任务日期格式不正确，{$cycleType}任务的日期格式有特定要求";
        $conn->close();
        exit();
    }
    
    // 更新SQL - 不允许修改校区ID
    $sql = "UPDATE tasks_info SET taskTypeId = ?, taskDate = ?, taskTime = ?, taskDescription = ?, taskRank = ?, 
            adminTypeNo = ?, toModify = ?, remark = ? WHERE id = ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        echo "更新SQL预处理失败: " . $conn->error;
        $conn->close();
        exit();
    }
    $stmt->bind_param("isssiiisi", $taskTypeId, $taskDate, $taskTime, $taskDescription, $taskRank, $adminTypeNo, $toModify, $remark, $id);
    $result = $stmt->execute();
    
    if ($result) {
        echo "success";
    } else {
        echo "更新失败：" . $stmt->error;
    }
    
    $stmt->close();
    $conn->close();
    exit();
}

// 获取单个任务信息
if (isset($_GET['action']) && $_GET['action'] == 'get' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    
    // 先检查任务是否属于当前校区或公共任务
    $checkStmt = $conn->prepare("SELECT * FROM tasks_info WHERE id = ? AND (campusId = ? OR campusId = 1)");
    $checkStmt->bind_param("ii", $id, $adminCampusId);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    
    if ($checkResult->num_rows == 0) {
        echo json_encode(['error' => '您没有权限查看此任务']);
        $checkStmt->close();
        $conn->close();
        exit();
    }
    $checkStmt->close();
    
    $sql = "SELECT id, taskTypeId, taskDate, taskTime, taskDescription, taskRank, adminTypeNo, toModify, remark, campusId FROM tasks_info WHERE id = ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        echo json_encode(['error' => '获取任务SQL预处理失败: ' . $conn->error]);
        $conn->close();
        exit();
    }
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $result = $stmt->get_result();
    $data = $result->fetch_assoc() ?: ['error' => '未找到任务数据'];
    echo json_encode($data);
    $stmt->close();
    $conn->close();
    exit();
}

// 构建筛选条件（用于查询数据和计算总数）
$whereClauses = [];
$params = [];
$paramTypes = '';

// 校区权限筛选 - 只能看到公共任务(campusId=1)和自己校区的任务
$whereClauses[] = "(t.campusId = 1 OR t.campusId = ?)";
$params[] = $adminCampusId;
$paramTypes .= 'i';

// 任务类型筛选
if (!empty($current_task_type)) {
    $whereClauses[] = "tt.taskType = ?";
    $params[] = $current_task_type;
    $paramTypes .= 's';
}

// 等级筛选 - 修复0级筛选问题，只有明确选择0级时才筛选
if ($current_rank !== '') {
    $whereClauses[] = "t.taskRank = ?";
    $params[] = $current_rank;
    $paramTypes .= 'i';
}

// 建议执行人筛选
if (!empty($current_admin_type)) {
    // 显示选择的执行人和"所有人"(adminTypeNo为NULL)
    $whereClauses[] = "(t.adminTypeNo = ? OR t.adminTypeNo IS NULL)";
    $params[] = $current_admin_type;
    $paramTypes .= 'i';
}

// 组合WHERE子句
$whereSql = '';
if (!empty($whereClauses)) {
    $whereSql = "WHERE " . implode(" AND ", $whereClauses);
}

// 计算符合条件的总记录数
$totalRecords = 0;
$countSql = "SELECT COUNT(*) as total FROM tasks_info_view t 
             $whereSql";

if (empty($params)) {
    $countResult = $conn->query($countSql);
} else {
    $countStmt = $conn->prepare($countSql);
    $countStmt->bind_param($paramTypes, ...$params);
    $countStmt->execute();
    $countResult = $countStmt->get_result();
}

if ($countResult) {
    $countRow = $countResult->fetch_assoc();
    $totalRecords = intval($countRow['total']);
    $countResult->free();
}

// 计算总页数
$totalPages = max(1, ceil($totalRecords / $pageSize));

// 确保当前页不超过总页数
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $pageSize;
}

// 获取当前页的任务信息（带筛选条件和分页）
$tasks = [];
$sql = "SELECT t.*, tt.taskType, at.adminTypeName, ci.campusName 
        FROM tasks_info t 
        LEFT JOIN tasks_type tt ON t.taskTypeId = tt.id
        LEFT JOIN admin_type at ON t.adminTypeNo = at.adminTypeNo  
        LEFT JOIN campus_info ci ON t.campusId = ci.id
        $whereSql
        ORDER BY 
            CASE tt.taskType 
                WHEN '每天' THEN 1 
                WHEN '每周' THEN 2 
                WHEN '每月' THEN 3 
                WHEN '每年' THEN 4 
                WHEN '仅一次' THEN 5 
                ELSE 6 
            END ASC,
            t.taskDate ASC,
            t.taskTime ASC
        LIMIT ?, ?";

// 添加分页参数
$params[] = $offset;
$params[] = $pageSize;
$paramTypes .= 'ii';

// 准备并执行查询
$stmt = $conn->prepare($sql);
if (!$stmt) {
    error_log("获取任务列表SQL预处理失败: " . $conn->error . " SQL: " . $sql);
    $conn->close();
    exit();
}
// 绑定参数
$stmt->bind_param($paramTypes, ...$params);
$stmt->execute();
$result = $stmt->get_result();

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $row['adminTypeName'] = is_null($row['adminTypeName']) ? '全部人员' : $row['adminTypeName'];
        $tasks[] = $row;
    }
    $result->free();
} else {
    error_log("获取任务列表失败: " . $conn->error . " SQL: " . $sql);
}
$stmt->close();
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>任务信息管理</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#165DFF',
                        secondary: '#36CFC9',
                        success: '#52C41A',
                        warning: '#FAAD14',
                        danger: '#FF4D4F',
                        neutral: '#8C8C8C',
                        light: '#F5F5F5',
                        dark: '#1F2329'
                    },
                    fontFamily: {
                        sans: ['Inter', 'system-ui', 'sans-serif'],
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
            .card-shadow {
                box-shadow: 0 4px 12px rgba(0, 0, 0, 0.05);
            }
            /* 弹窗核心样式 - 严格遵循规则 */
            .modal-backdrop {
                z-index: 9998 !important; /* 背景层：遮挡底层，低于内容层 */
                position: absolute !important;
                inset: 0 !important;
                background-color: rgba(0, 0, 0, 0.5) !important;
                backdrop-filter: blur(2px); /* 保留原有模糊效果 */
            }
            .modal-content {
                z-index: 9999 !important; /* 内容层：最顶层，不被遮挡 */
                position: fixed !important;
                top: 50% !important;
                left: 50% !important;
                transform: translate(-50%, -50%) !important; /* 精准居中 */
                margin: 0 !important;
                max-height: 90vh !important; /* 限制高度，避免超出屏幕 */
                overflow-y: auto !important; /* 内容溢出时内部滚动 */
                width: 100% !important;
                max-width: 768px !important; /* 适配任务表单宽度，比基础弹窗宽 */
            }
            /* 按钮统一样式 - 与其他管理页面保持一致 */
            .btn {
                @apply px-4 py-2 rounded transition-colors font-medium duration-200;
            }
            .btn-primary {
                @apply bg-primary text-white hover:bg-primary/90;
            }
            .btn-secondary {
                @apply bg-gray-200 text-gray-800 hover:bg-gray-300;
            }
            .btn-success {
                @apply bg-success text-white hover:bg-success/90;
            }
            /* 原有工具类保留并兼容 */
            .rank-badge {
                @apply inline-flex items-center justify-center px-2 py-1 text-xs font-bold rounded-full;
            }
            .error-notice {
                @apply bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded mb-4 text-sm;
            }
            .filter-active {
                @apply bg-primary text-white;
            }
            .page-item {
                @apply inline-block mx-0.5;
            }
            .page-link {
                @apply block px-3 py-1 border border-gray-300 rounded hover:bg-gray-50 transition-colors;
            }
            .page-link.active {
                @apply bg-primary text-white border-primary;
            }
            .modal-open {
                overflow: hidden;
            }
            .campus-tag {
                @apply inline-block px-2 py-0.5 rounded text-xs font-medium;
            }
            .campus-public {
                @apply bg-blue-100 text-blue-800;
            }
            .campus-own {
                @apply bg-green-100 text-green-800;
            }
        }
    </style>
</head>
<body class="bg-gray-50 min-h-screen">
    <!-- 顶部导航 -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4 py-3 flex items-center justify-between">
            <div class="flex items-center space-x-2">
				<a href="admin10_dashboard.php" class="text-gray-600 hover:text-primary transition-colors duration-200 flex items-center">
                    <i class="fa fa-home mr-1"></i>
                    <span>返回控制台</span>
                </a>&nbsp;&nbsp;
                <i class="fa fa-tasks text-primary text-2xl"></i>
                <h1 class="text-xl font-semibold text-dark">任务信息管理</h1>
            </div>
            <div class="flex items-center space-x-4">
                <div class="text-gray-600">
                    <span class="mr-2">管理员: <?php echo htmlspecialchars($admin_info['adminName'] ?? ''); ?> (<?php echo htmlspecialchars($campusName ?? '未知校区'); ?>)</span>
                    <i class="fa fa-user-circle-o text-lg"></i>
                </div>
            </div>
        </div>
    </header>

    <!-- 主要内容 -->
    <main class="container mx-auto px-4 pt-20 pb-24">
        <!-- 显示任务类型加载错误 -->
        <?php if (!empty($taskTypeError)): ?>
        <div class="error-notice">
            <i class="fa fa-exclamation-circle mr-2"></i>
            <strong>任务类型加载错误：</strong><?php echo $taskTypeError; ?>
        </div>
        <?php endif; ?>

        <!-- 筛选区域 -->
        <div class="bg-white rounded-lg p-4 mb-6 shadow-sm">
            <form id="filterForm" method="post" class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div>
                    <label for="filter_task_type" class="block text-sm font-medium text-gray-700 mb-1">任务类型</label>
                    <select id="filter_task_type" name="filter_task_type" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200">
                        <option value="">全部类型</option>
                        <?php foreach ($taskTypeOptions as $type): ?>
                        <option value="<?php echo htmlspecialchars($type['taskType']); ?>" <?php echo ($current_task_type == $type['taskType']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($type['taskType']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div>
                    <label for="filter_rank" class="block text-sm font-medium text-gray-700 mb-1">任务等级</label>
                    <select id="filter_rank" name="filter_rank" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200">
                        <option value="">全部等级</option>
                        <?php for ($i = 0; $i <= 10; $i++): ?>
                        <option value="<?php echo $i; ?>" <?php echo ($current_rank !== '' && $current_rank == $i) ? 'selected' : ''; ?>>
                            等级 <?php echo $i; ?>
                        </option>
                        <?php endfor; ?>
                    </select>
                </div>
                
                <div>
                    <label for="filter_admin_type" class="block text-sm font-medium text-gray-700 mb-1">建议执行人</label>
                    <select id="filter_admin_type" name="filter_admin_type" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200">
                        <option value="">全部人员</option>
                        <?php foreach ($adminTypeOptions as $type): ?>
                        <option value="<?php echo $type['adminTypeNo']; ?>" <?php echo ($current_admin_type == $type['adminTypeNo']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($type['adminTypeName']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="md:col-span-3 flex justify-end space-x-3 pt-2">
                    <button type="submit" name="apply_filters" class="btn btn-primary flex items-center">
                        <i class="fa fa-filter mr-2"></i>
                        <span>应用筛选</span>
                    </button>
                    <button type="submit" name="clear_filters" class="btn btn-secondary flex items-center">
                        <i class="fa fa-refresh mr-2"></i>
                        <span>清除筛选</span>
                    </button>
                    <!-- 添加按钮：应用统一成功按钮样式 -->
                    <button id="addBtn" type="button" class="btn btn-success flex items-center ml-auto">
                        <i class="fa fa-plus mr-2"></i>
                        <span>添加任务信息</span>
                    </button>
                </div>
            </form>
        </div>

        <!-- 当前筛选条件显示 -->
        <div class="mb-4 flex flex-wrap gap-2">
            <?php if (!empty($current_task_type)): ?>
            <span class="inline-flex items-center px-3 py-1 rounded-full text-sm bg-primary/10 text-primary">
                任务类型: <?php echo htmlspecialchars($current_task_type); ?>
                <button class="ml-1 text-primary hover:text-primary/80" onclick="removeFilter('task_type')">
                    <i class="fa fa-times-circle"></i>
                </button>
            </span>
            <?php endif; ?>
            
            <?php if ($current_rank !== ''): ?>
            <span class="inline-flex items-center px-3 py-1 rounded-full text-sm bg-primary/10 text-primary">
                任务等级: <?php echo htmlspecialchars($current_rank); ?>
                <button class="ml-1 text-primary hover:text-primary/80" onclick="removeFilter('rank')">
                    <i class="fa fa-times-circle"></i>
                </button>
            </span>
            <?php endif; ?>
            
            <?php if (!empty($current_admin_type)): ?>
            <?php 
            $adminTypeName = '未知';
            foreach ($adminTypeOptions as $type) {
                if ($type['adminTypeNo'] == $current_admin_type) {
                    $adminTypeName = $type['adminTypeName'];
                    break;
                }
            }
            ?>
            <span class="inline-flex items-center px-3 py-1 rounded-full text-sm bg-primary/10 text-primary">
                建议执行人: <?php echo htmlspecialchars($adminTypeName); ?>
                <button class="ml-1 text-primary hover:text-primary/80" onclick="removeFilter('admin_type')">
                    <i class="fa fa-times-circle"></i>
                </button>
            </span>
            <?php endif; ?>
            
            <!-- 显示记录总数和当前页信息 -->
            <span class="inline-flex items-center px-3 py-1 rounded-full text-sm bg-gray-100 text-gray-700 ml-auto">
                共 <?php echo $totalRecords; ?> 条记录，当前第 <?php echo $page; ?>/<?php echo $totalPages; ?> 页
            </span>
        </div>

        <!-- 数据表格 -->
        <div class="bg-white rounded-lg shadow-sm overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">ID</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">校区</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">任务类型</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">日期</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">时间</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">任务内容</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">等级</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">建议执行人</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">可修改</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($tasks)): ?>
                            <tr>
                                <td colspan="10" class="px-6 py-10 text-center text-gray-500">
                                    <i class="fa fa-inbox text-3xl mb-2"></i>
                                    <p>没有符合当前筛选条件的任务信息</p>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($tasks as $task): ?>
                                <tr class="hover:bg-gray-50 transition-colors duration-150">
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo $task['id']; ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <?php 
                                        $campusTagClass = $task['campusId'] == 1 ? 'campus-public' : 'campus-own';
                                        $campusText = $task['campusId'] == 1 ? '公共任务' : $task['campusName'] ?? '本校区';
                                        ?>
                                        <span class="campus-tag <?php echo $campusTagClass; ?>"><?php echo $campusText; ?></span>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo htmlspecialchars($task['taskType'] ?? '-'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo htmlspecialchars($task['taskDate'] ?? '0'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo htmlspecialchars($task['taskTime'] ?? '-'); ?></td>
                                    <td class="px-6 py-4 text-sm text-gray-500 max-w-xs truncate"><?php echo htmlspecialchars($task['taskDescription'] ?? '-'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <?php 
                                        $rank = $task['taskRank'] ?? 0;
                                        $rankColor = 'bg-gray-100 text-gray-800';
                                        if ($rank >= 5) $rankColor = 'bg-danger text-white';
                                        else if ($rank >= 3) $rankColor = 'bg-warning text-white';
                                        else if ($rank >= 1) $rankColor = 'bg-success text-white';
                                        ?>
                                        <span class="rank-badge <?php echo $rankColor; ?>"><?php echo $rank; ?></span>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo htmlspecialchars($task['adminTypeName'] ?? '全部人员'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full <?php echo $task['toModify'] ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'; ?>">
                                            <?php echo $task['toModify'] ? '是' : '否'; ?>
                                        </span>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                        <?php 
                                        // 只有自己校区的任务才能编辑和删除
                                        $isOwnCampus = $task['campusId'] == $adminCampusId;
                                        if ($isOwnCampus && ($task['toModify'] || true)): 
                                        ?>
                                        <button class="edit-btn text-primary hover:text-primary/80 mr-4 transition-colors duration-200" type="button" data-id="<?php echo $task['id']; ?>">
                                            <i class="fa fa-pencil mr-1"></i>编辑
                                        </button>
                                        <?php endif; ?>
                                        
                                        <?php if ($isOwnCampus): ?>
                                        <button class="delete-btn text-danger hover:text-danger/80 transition-colors duration-200" type="button" data-id="<?php echo $task['id']; ?>" data-name="<?php echo htmlspecialchars(substr($task['taskDescription'], 0, 20) . '...'); ?>">
                                            <i class="fa fa-trash mr-1"></i>删除
                                        </button>
                                        <?php else: ?>
                                        <span class="text-gray-400 text-sm cursor-not-allowed">无权限</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- 分页导航 -->
        <?php if ($totalPages > 1): ?>
        <div class="mt-4 flex justify-center">
            <nav aria-label="分页导航">
                <ul class="inline-flex items-center">
                    <!-- 上一页 -->
                    <li class="page-item">
                        <a href="?page=<?php echo max(1, $page - 1); ?>" class="page-link <?php echo $page == 1 ? 'opacity-50 cursor-not-allowed' : ''; ?>" <?php echo $page == 1 ? 'onclick="return false;"' : ''; ?>>
                            <i class="fa fa-chevron-left"></i>
                        </a>
                    </li>
                    
                    <!-- 页码 -->
                    <?php 
                    // 显示的页码范围
                    $startPage = max(1, $page - 2);
                    $endPage = min($totalPages, $page + 2);
                    
                    // 显示第一页
                    if ($startPage > 1) {
                        echo '<li class="page-item"><a href="?page=1" class="page-link ' . ($page == 1 ? 'active' : '') . '">1</a></li>';
                        if ($startPage > 2) {
                            echo '<li class="page-item"><span class="page-link">...</span></li>';
                        }
                    }
                    
                    // 显示中间页码
                    for ($i = $startPage; $i <= $endPage; $i++) {
                        echo '<li class="page-item"><a href="?page=' . $i . '" class="page-link ' . ($page == $i ? 'active' : '') . '">' . $i . '</a></li>';
                    }
                    
                    // 显示最后一页
                    if ($endPage < $totalPages) {
                        if ($endPage < $totalPages - 1) {
                            echo '<li class="page-item"><span class="page-link">...</span></li>';
                        }
                        echo '<li class="page-item"><a href="?page=' . $totalPages . '" class="page-link ' . ($page == $totalPages ? 'active' : '') . '">' . $totalPages . '</a></li>';
                    }
                    ?>
                    
                    <!-- 下一页 -->
                    <li class="page-item">
                        <a href="?page=<?php echo min($totalPages, $page + 1); ?>" class="page-link <?php echo $page == $totalPages ? 'opacity-50 cursor-not-allowed' : ''; ?>" <?php echo $page == $totalPages ? 'onclick="return false;"' : ''; ?>>
                            <i class="fa fa-chevron-right"></i>
                        </a>
                    </li>
                </ul>
            </nav>
        </div>
        <?php endif; ?>
    </main>

    <!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
            <?php include '../public/copyright.php'; ?>
        </div>
    </footer>

    <!-- 添加/编辑弹窗（按规则拆分：背景层+内容层） -->
    <div id="modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层：独立遮罩（应用规则样式） -->
        <div class="modal-backdrop"></div>
        <!-- 内容层：应用规则样式，保留原有表单结构 -->
        <div id="modalContent" class="relative bg-white rounded-lg shadow-xl modal-content transform transition-all duration-300 scale-95 opacity-0">
            <div class="p-5 border-b border-gray-200 flex justify-between items-center">
                <h3 id="modalTitle" class="text-lg font-semibold text-gray-900">添加任务信息</h3>
                <button id="closeModal" type="button" class="text-gray-400 hover:text-gray-500 focus:outline-none transition-colors">
                    <i class="fa fa-times text-xl"></i>
                </button>
            </div>
            <div class="p-5">
                <form id="modalForm">
                    <input type="hidden" id="taskId">
                    <input type="hidden" id="taskCampusId">
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="taskTypeId" class="block text-sm font-medium text-gray-700 mb-1">任务类型 <span class="text-danger">*</span></label>
                            <select id="taskTypeId" name="taskTypeId" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200" required>
                                <option value="">请选择任务类型</option>
                                <?php if (empty($taskTypeOptions) && !empty($taskTypeError)): ?>
                                    <option value="" disabled><?php echo $taskTypeError; ?></option>
                                <?php elseif (empty($taskTypeOptions)): ?>
                                    <option value="" disabled>没有可用的任务类型，请先添加</option>
                                <?php else: ?>
                                    <?php foreach ($taskTypeOptions as $type): ?>
                                    <option value="<?php echo $type['id']; ?>"><?php echo htmlspecialchars($type['taskType']); ?></option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                        </div>
                        <div>
                            <label for="taskDate" class="block text-sm font-medium text-gray-700 mb-1">任务日期 <span class="text-danger">*</span></label>
                            <div class="relative">
                                <input type="text" id="taskDate" name="taskDate" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200" placeholder="根据任务类型填写" required>
                                <div id="dateHint" class="text-xs text-gray-500 mt-1">提示：请先选择任务类型</div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="taskTime" class="block text-sm font-medium text-gray-700 mb-1">任务时间</label>
                            <input type="time" id="taskTime" name="taskTime" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200">
                        </div>
                        <div>
                            <label for="taskRank" class="block text-sm font-medium text-gray-700 mb-1">任务等级</label>
                            <input type="number" id="taskRank" name="taskRank" min="0" max="10" value="0" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200">
                            <div class="text-xs text-gray-500 mt-1">提示：0级最低，数值越高等级越高</div>
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <label for="adminTypeNo" class="block text-sm font-medium text-gray-700 mb-1">建议执行人</label>
                        <select id="adminTypeNo" name="adminTypeNo" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200">
                            <option value="">全部人员（不选择则默认全部）</option>
                            <?php foreach ($adminTypeOptions as $type): ?>
                            <option value="<?php echo $type['adminTypeNo']; ?>"><?php echo htmlspecialchars($type['adminTypeName']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="mb-4">
                        <label for="taskDescription" class="block text-sm font-medium text-gray-700 mb-1">任务内容 <span class="text-danger">*</span></label>
                        <textarea id="taskDescription" name="taskDescription" rows="3" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200" placeholder="请输入任务详细内容" required></textarea>
                    </div>
                    
                    <div class="mb-5">
                        <div class="flex items-center">
                            <input id="toModify" name="toModify" type="checkbox" checked class="h-4 w-4 text-primary focus:ring-primary border-gray-300 rounded">
                            <label for="toModify" class="ml-2 block text-sm text-gray-700">允许修改此任务</label>
                        </div>
                    </div>
                    
                    <div class="mb-5">
                        <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                        <textarea id="remark" name="remark" rows="2" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200" placeholder="请输入备注信息（可选）"></textarea>
                    </div>
                    
                    <div class="flex justify-end space-x-3">
                        <!-- 取消按钮：应用统一次要按钮样式 -->
                        <button type="button" id="cancelBtn" class="btn btn-secondary">
                            取消
                        </button>
                        <!-- 保存按钮：应用统一主要按钮样式 -->
                        <button type="submit" class="btn btn-primary">
                            保存
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- 提示消息（提升z-index避免被弹窗遮挡） -->
    <div id="toast" class="fixed top-20 right-4 z-60 px-4 py-3 rounded-md shadow-lg transform transition-all duration-300 translate-x-full opacity-0 flex items-center max-w-xs">
        <i id="toastIcon" class="mr-2"></i>
        <span id="toastMessage"></span>
    </div>

    <script>
        // DOM元素缓存（统一管理，减少重复查询）
        const dom = {
            modal: document.getElementById('modal'),
            modalContent: document.getElementById('modalContent'),
            modalTitle: document.getElementById('modalTitle'),
            modalForm: document.getElementById('modalForm'),
            addBtn: document.getElementById('addBtn'),
            closeModal: document.getElementById('closeModal'),
            cancelBtn: document.getElementById('cancelBtn'),
            toast: document.getElementById('toast'),
            toastIcon: document.getElementById('toastIcon'),
            toastMessage: document.getElementById('toastMessage'),
            taskIdInput: document.getElementById('taskId'),
            taskCampusIdInput: document.getElementById('taskCampusId'),
            taskTypeIdSelect: document.getElementById('taskTypeId'),
            taskDateInput: document.getElementById('taskDate'),
            dateHint: document.getElementById('dateHint'),
            taskTimeInput: document.getElementById('taskTime'),
            taskDescriptionInput: document.getElementById('taskDescription'),
            taskRankInput: document.getElementById('taskRank'),
            adminTypeNoSelect: document.getElementById('adminTypeNo'),
            toModifyCheckbox: document.getElementById('toModify'),
            remarkInput: document.getElementById('remark'),
            filterForm: document.getElementById('filterForm'),
            body: document.body
        };

        // 移除单个筛选条件
        function removeFilter(type) {
            if (type === 'task_type') {
                document.getElementById('filter_task_type').value = '';
            } else if (type === 'rank') {
                document.getElementById('filter_rank').value = '';
            } else if (type === 'admin_type') {
                document.getElementById('filter_admin_type').value = '';
            }
            dom.filterForm.submit();
        }

        // 任务类型与日期格式映射
        const taskTypeDateRules = {
            '每天': { regex: /^0$/, hint: '提示：每天任务固定填写 0' },
            '每周': { regex: /^[1-7]$/, hint: '提示：请填写 1-7 之间的数字（1表示周一，7表示周日）' },
            '每月': { regex: /^([1-9]|[12][0-9]|3[01])$/, hint: '提示：请填写 1-31 之间的数字（表示每月的几号）' },
            '每年': { regex: /^(0[1-9]|1[0-2])(0[1-9]|[12][0-9]|3[01])$/, hint: '提示：请填写 4 位数字，格式为 MMDD（例如 0518 表示5月18日）' },
            '仅一次': { regex: /^\d{8}$/, hint: '提示：请填写 8 位数字，格式为 YYYYMMDD（例如 20250913）' }
        };

        // 获取任务类型文本
        function getTaskTypeText() {
            const selectedOption = dom.taskTypeIdSelect.options[dom.taskTypeIdSelect.selectedIndex];
            return selectedOption ? selectedOption.text : '';
        }

        // 更新日期输入提示
        function updateDateHint() {
            const taskTypeText = getTaskTypeText();
            if (taskTypeText && taskTypeDateRules[taskTypeText]) {
                dom.dateHint.textContent = taskTypeDateRules[taskTypeText].hint;
            } else {
                dom.dateHint.textContent = '提示：请先选择任务类型';
            }
        }

        /**
         * 打开弹窗（按规则统一逻辑：显示+禁止页面滚动）
         * @param {Event} e - 事件对象（用于阻止冒泡）
         * @param {boolean} isEdit - 是否为编辑模式
         * @param {object|null} data - 编辑数据（仅编辑模式需要）
         */
        function openModal(e, isEdit = false, data = null) {
            // 阻止事件冒泡和默认行为，避免表单误提交
            e.stopPropagation();
            e.preventDefault();
            
            // 初始化弹窗内容
            if (isEdit && data && !data.error) {
                dom.modalTitle.textContent = '编辑任务信息';
                dom.taskIdInput.value = data.id || '';
                dom.taskCampusIdInput.value = data.campusId || '';
                dom.taskTypeIdSelect.value = data.taskTypeId || '';
                dom.taskDateInput.value = data.taskDate || '';
                dom.taskTimeInput.value = data.taskTime || '';
                dom.taskDescriptionInput.value = data.taskDescription || '';
                dom.taskRankInput.value = data.taskRank || 0;
                dom.adminTypeNoSelect.value = data.adminTypeNo === null ? '' : data.adminTypeNo;
                dom.toModifyCheckbox.checked = data.toModify == 1;
                dom.remarkInput.value = data.remark || '';
            } else if (data && data.error) {
                showToast(data.error, false);
                return;
            } else {
                dom.modalTitle.textContent = '添加任务信息';
                dom.modalForm.reset();
                dom.taskIdInput.value = '';
                dom.taskCampusIdInput.value = '';
                dom.taskRankInput.value = 0;
                dom.toModifyCheckbox.checked = true;
            }
            
            // 更新日期提示
            updateDateHint();
            
            // 显示弹窗并禁止页面滚动
            dom.modal.classList.remove('hidden');
            dom.modal.classList.add('flex');
            dom.body.classList.add('modal-open');
            
            // 触发动画（等待DOM更新后执行）
            requestAnimationFrame(() => {
                dom.modalContent.classList.remove('scale-95', 'opacity-0');
                dom.modalContent.classList.add('scale-100', 'opacity-100');
            });
            
            // 聚焦到第一个必填项
            dom.taskTypeIdSelect.focus();
        }

        /**
         * 关闭弹窗（按规则统一逻辑：隐藏+恢复页面滚动）
         */
        function closeModalFunc() {
            // 触发关闭动画
            dom.modalContent.classList.remove('scale-100', 'opacity-100');
            dom.modalContent.classList.add('scale-95', 'opacity-0');
            
            // 动画结束后隐藏弹窗并恢复滚动
            setTimeout(() => {
                dom.modal.classList.add('hidden');
                dom.modal.classList.remove('flex');
                dom.body.classList.remove('modal-open');
            }, 300);
        }

        // 显示提示消息（提升层级，确保可见）
        function showToast(message, isSuccess = true) {
            dom.toastMessage.textContent = message;
            dom.toastMessage.style.whiteSpace = 'pre-wrap'; // 支持换行
            
            if (isSuccess) {
                dom.toast.className = 'fixed top-20 right-4 z-60 px-4 py-3 bg-success text-white rounded-md shadow-lg transform transition-all duration-300 translate-x-0 opacity-100 flex items-center max-w-xs';
                dom.toastIcon.className = 'fa fa-check-circle mr-2';
            } else {
                dom.toast.className = 'fixed top-20 right-4 z-60 px-4 py-3 bg-danger text-white rounded-md shadow-lg transform transition-all duration-300 translate-x-0 opacity-100 flex items-center max-w-xs';
                dom.toastIcon.className = 'fa fa-exclamation-circle mr-2';
            }
            
            // 3秒后自动隐藏
            setTimeout(() => {
                dom.toast.classList.remove('translate-x-0', 'opacity-100');
                dom.toast.classList.add('translate-x-full', 'opacity-0');
            }, 3000);
        }

        // 分页链接处理（保留筛选条件）
        document.querySelectorAll('.page-link[href^="?page="]').forEach(link => {
            link.addEventListener('click', function(e) {
                const formData = new FormData(dom.filterForm);
                let hasFilters = false;
                
                // 检查是否有筛选条件
                formData.forEach((value, key) => {
                    if (value !== '' && key.startsWith('filter_')) {
                        hasFilters = true;
                    }
                });
                
                if (hasFilters) {
                    e.preventDefault();
                    
                    // 提取目标页码
                    const pageMatch = this.href.match(/page=(\d+)/);
                    if (pageMatch && pageMatch[1]) {
                        const tempForm = document.createElement('form');
                        tempForm.method = 'POST';
                        tempForm.action = window.location.pathname;
                        
                        // 传递筛选条件
                        formData.forEach((value, key) => {
                            if (key.startsWith('filter_')) {
                                const input = document.createElement('input');
                                input.type = 'hidden';
                                input.name = key;
                                input.value = value;
                                tempForm.appendChild(input);
                            }
                        });
                        
                        // 传递页码
                        const pageInput = document.createElement('input');
                        pageInput.type = 'hidden';
                        pageInput.name = 'page';
                        pageInput.value = pageMatch[1];
                        tempForm.appendChild(pageInput);
                        
                        // 标记为分页提交
                        const submitInput = document.createElement('input');
                        submitInput.type = 'hidden';
                        submitInput.name = 'pagination_submit';
                        submitInput.value = '1';
                        tempForm.appendChild(submitInput);
                        
                        document.body.appendChild(tempForm);
                        tempForm.submit();
                    }
                }
            });
        });

        // 1. 打开添加弹窗
        dom.addBtn.addEventListener('click', function(e) {
            openModal(e);
        });

        // 2. 关闭弹窗（×按钮 + 取消按钮）
        dom.closeModal.addEventListener('click', closeModalFunc);
        dom.cancelBtn.addEventListener('click', closeModalFunc);

        // 3. 阻止弹窗内容区事件冒泡（避免触发背景关闭）
        dom.modalContent.addEventListener('click', function(e) {
            e.stopPropagation();
        });

        // 4. 表单提交（添加/编辑任务）
        dom.modalForm.addEventListener('submit', async function(e) {
            e.preventDefault();
            e.stopPropagation();
            
            // 获取表单数据
            const id = dom.taskIdInput.value;
            const taskTypeId = dom.taskTypeIdSelect.value;
            const taskDate = dom.taskDateInput.value.trim();
            const taskTime = dom.taskTimeInput.value;
            const taskDescription = dom.taskDescriptionInput.value.trim();
            const taskRank = dom.taskRankInput.value;
            const adminTypeNo = dom.adminTypeNoSelect.value;
            const toModify = dom.toModifyCheckbox.checked ? 1 : 0;
            const remark = dom.remarkInput.value.trim();
            
            // 基础验证
            if (!taskTypeId || taskTypeId <= 0) {
                showToast('请选择任务类型', false);
                dom.taskTypeIdSelect.focus();
                return;
            }
            if (!taskDescription) {
                showToast('任务内容不能为空', false);
                dom.taskDescriptionInput.focus();
                return;
            }
            
            // 日期格式验证
            const taskTypeText = getTaskTypeText();
            let dateValid = false;
            if (taskTypeText && taskTypeDateRules[taskTypeText]) {
                dateValid = taskTypeDateRules[taskTypeText].regex.test(taskDate);
            }
            
            if (!dateValid) {
                showToast(`任务日期格式不正确，${taskTypeText}任务的日期格式有特定要求，请参考提示信息`, false);
                dom.taskDateInput.focus();
                return;
            }
            
            // 构建请求数据
            const action = id ? 'update' : 'add';
            const formData = new URLSearchParams();
            formData.append('action', action);
            formData.append('taskTypeId', taskTypeId);
            formData.append('taskDate', taskDate);
            formData.append('taskTime', taskTime);
            formData.append('taskDescription', taskDescription);
            formData.append('taskRank', taskRank);
            formData.append('adminTypeNo', adminTypeNo);
            formData.append('toModify', toModify);
            formData.append('remark', remark);
            if (id) formData.append('id', id);
            
            // 发送请求
            try {
                const response = await fetch('admin10_tasks_info.php', {
                    method: 'POST',
                    body: formData
                });
                const result = await response.text();
                
                if (result === 'success') {
                    showToast(action === 'add' ? '添加成功' : '更新成功');
                    closeModalFunc();
                    // 刷新页面以更新数据
                    setTimeout(() => window.location.reload(), 1000);
                } else {
                    showToast((action === 'add' ? '添加' : '更新') + '失败：' + result, false);
                }
            } catch (error) {
                showToast('网络错误：' + error.message, false);
                console.error(error);
            }
        });

        // 5. 打开编辑弹窗（事件委托）
        document.addEventListener('click', async function(e) {
            if (e.target.closest('.edit-btn')) {
                const btn = e.target.closest('.edit-btn');
                const id = btn.getAttribute('data-id');
                
                try {
                    const response = await fetch(`admin10_tasks_info.php?action=get&id=${id}`);
                    const data = await response.json();
                    openModal(e, true, data); // 传递事件对象和编辑数据
                } catch (error) {
                    showToast('网络错误：' + error.message, false);
                    console.error(error);
                }
            }
        });

        // 6. 删除任务（事件委托）
        document.addEventListener('click', async function(e) {
            if (e.target.closest('.delete-btn')) {
                e.stopPropagation(); // 阻止事件冒泡
                const btn = e.target.closest('.delete-btn');
                const id = btn.getAttribute('data-id');
                const name = btn.getAttribute('data-name');
                
                if (confirm(`确定要删除任务"${name}"吗？`)) {
                    try {
                        const response = await fetch('admin10_tasks_info.php', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/x-www-form-urlencoded',
                            },
                            body: `action=delete&id=${id}`
                        });
                        const result = await response.text();
                        
                        if (result === 'success') {
                            showToast('删除成功');
                            setTimeout(() => window.location.reload(), 1000);
                        } else {
                            showToast('删除失败：' + result, false);
                        }
                    } catch (error) {
                        showToast('网络错误：' + error.message, false);
                        console.error(error);
                    }
                }
            }
        });

        // 7. 任务类型选择联动日期提示
        dom.taskTypeIdSelect.addEventListener('change', updateDateHint);

        // 8. 新增：ESC键关闭弹窗（全局监听）
        document.addEventListener('keydown', (e) => {
            // ESC键keyCode为27，且弹窗处于显示状态
            if (e.keyCode === 27 && !dom.modal.classList.contains('hidden')) {
                closeModalFunc();
            }
        });
    </script>
</body>
</html>
    