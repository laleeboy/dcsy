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

// 权限验证：仅10级（校长）管理员可访问
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../login.php");
    exit();
}

$adminInfo = $_SESSION['admin_info'];
$currentAdminId = $adminInfo['id'];       // 当前操作人ID
$currentCampusId = $adminInfo['campusId'];// 当前管理员所属校区ID
$clientIP = getClientIP();                // 操作IP
$userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '未知设备';

// 验证是否为10级（校长）管理员
if ($adminInfo['adminType'] != 10) {
    echo "<script>alert('您没有权限访问此页面（仅校长可管理管理员类型）'); window.location.href='admin10_dashboard.php';</script>";
    exit();
}

// 引入数据库连接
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

// 处理添加管理员类型
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_adminType'])) {
    $adminTypeNo = (int)$_POST['adminTypeNo'];
    $adminTypeName = trim($_POST['adminTypeName']);
    $remark = trim($_POST['remark']);
    
    // 验证规则：仅允许添加adminTypeNo>10的类型
    $error = '';
    if (empty($adminTypeNo) || empty($adminTypeName)) {
        $error = "管理员编号和类型名称为必填项";
    } elseif ($adminTypeNo <= 10) {
        $error = "仅允许添加编号>10的管理员类型（如11=伴学师、12=咨询师）";
    } else {
        // 检查管理员编号是否已存在
        $checkStmt = $conn->prepare("SELECT id FROM admin_type WHERE adminTypeNo = ?");
        $checkStmt->bind_param("i", $adminTypeNo);
        $checkStmt->execute();
        $checkResult = $checkStmt->get_result();
        if ($checkResult->num_rows > 0) {
            $error = "管理员编号已存在，请使用其他编号";
        }
        $checkStmt->close();
    }
    
    if (!empty($error)) {
        recordOperationLog($conn, $currentAdminId, '添加管理员类型', "添加失败：{$error}（编号：{$adminTypeNo}）", 0, $clientIP, $userAgent);
    } else {
        // 插入数据（campusId固定为当前校区）
        $sql = "INSERT INTO admin_type (adminTypeNo, adminTypeName, campusId, remark) 
                VALUES (?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("isis", $adminTypeNo, $adminTypeName, $currentCampusId, $remark);
        
        if ($stmt->execute()) {
            $newTypeId = $stmt->insert_id;
            $success = "管理员类型添加成功（编号：{$adminTypeNo}，名称：{$adminTypeName}）";
            recordOperationLog($conn, $currentAdminId, '添加管理员类型', "添加成功（ID：{$newTypeId}，编号：{$adminTypeNo}，名称：{$adminTypeName}）", 1, $clientIP, $userAgent);
        } else {
            $error = "添加失败：" . $conn->error;
            recordOperationLog($conn, $currentAdminId, '添加管理员类型', "添加失败：{$error}（编号：{$adminTypeNo}）", 0, $clientIP, $userAgent);
        }
        $stmt->close();
    }
}

// 处理编辑管理员类型
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_adminType'])) {
    $id = (int)$_POST['id'];
    $adminTypeNo = (int)$_POST['adminTypeNo'];
    $adminTypeName = trim($_POST['adminTypeName']);
    $remark = trim($_POST['remark']);
    
    // 验证规则：仅允许编辑adminTypeNo>10且非campusId=1的类型
    $error = '';
    if (empty($adminTypeNo) || empty($adminTypeName)) {
        $error = "管理员编号和类型名称为必填项";
    } elseif ($adminTypeNo <= 10) {
        $error = "仅允许编辑编号>10的管理员类型";
    } else {
        // 检查当前类型是否属于本校区且不是campusId=1，且编号是否被修改
        $getStmt = $conn->prepare("SELECT adminTypeNo, campusId FROM admin_type WHERE id = ?");
        $getStmt->bind_param("i", $id);
        $getStmt->execute();
        $getResult = $getStmt->get_result();
        
        if ($getResult->num_rows === 0) {
            $error = "管理员类型不存在";
        } else {
            $row = $getResult->fetch_assoc();
            // 验证1：是否为本校区数据
            if ($row['campusId'] != $currentCampusId) {
                $error = "您仅能编辑本校区的管理员类型";
            }
            // 验证2：编号是否被修改（编号唯一，禁止修改）
            if ($row['adminTypeNo'] != $adminTypeNo) {
                $error = "管理员编号不可修改（如需修改请删除后重新添加）";
            }
            // 验证3：是否为campusId=1的数据（禁止修改）
            if ($row['campusId'] == 1) {
                $error = "campusId=1的管理员类型不允许修改";
            }
        }
        $getStmt->close();
    }
    
    if (!empty($error)) {
        recordOperationLog($conn, $currentAdminId, '编辑管理员类型', "编辑失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        // 执行更新（campusId固定为当前校区，不允许修改）
        $sql = "UPDATE admin_type SET 
                adminTypeName = ?, 
                remark = ? 
                WHERE id = ? AND campusId = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("ssii", $adminTypeName, $remark, $id, $currentCampusId);
        
        if ($stmt->execute()) {
            $affectedRows = $stmt->affected_rows;
            if ($affectedRows > 0) {
                $success = "管理员类型更新成功（编号：{$adminTypeNo}，名称：{$adminTypeName}）";
                recordOperationLog($conn, $currentAdminId, '编辑管理员类型', "编辑成功（ID：{$id}，编号：{$adminTypeNo}，名称：{$adminTypeName}）", 1, $clientIP, $userAgent);
            } else {
                $success = "未检测到信息变化，无需更新";
            }
        } else {
            $error = "更新失败：" . $conn->error;
            recordOperationLog($conn, $currentAdminId, '编辑管理员类型', "编辑失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
        }
        $stmt->close();
    }
}

// 处理删除管理员类型
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $error = '';
    
    // 检查是否为本校区数据，且类型编号>10，且不是campusId=1
    $getStmt = $conn->prepare("SELECT adminTypeNo, adminTypeName, campusId FROM admin_type WHERE id = ?");
    $getStmt->bind_param("i", $id);
    $getStmt->execute();
    $getResult = $getStmt->get_result();
    
    if ($getResult->num_rows === 0) {
        $error = "管理员类型不存在";
    } else {
        $row = $getResult->fetch_assoc();
        if ($row['campusId'] != $currentCampusId) {
            $error = "您仅能删除本校区的管理员类型";
        } elseif ($row['adminTypeNo'] <= 10) {
            $error = "禁止删除编号≤10的管理员类型（系统核心类型）";
        } elseif ($row['campusId'] == 1) {
            $error = "campusId=1的管理员类型不允许删除";
        } else {
            // 执行删除
            $delStmt = $conn->prepare("DELETE FROM admin_type WHERE id = ? AND campusId = ?");
            $delStmt->bind_param("ii", $id, $currentCampusId);
            
            if ($delStmt->execute()) {
                $success = "管理员类型删除成功（编号：{$row['adminTypeNo']}，名称：{$row['adminTypeName']}）";
                recordOperationLog($conn, $currentAdminId, '删除管理员类型', "删除成功（ID：{$id}，编号：{$row['adminTypeNo']}，名称：{$row['adminTypeName']}）", 1, $clientIP, $userAgent);
            } else {
                $error = "删除失败：" . $conn->error;
                recordOperationLog($conn, $currentAdminId, '删除管理员类型', "删除失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            }
            $delStmt->close();
        }
    }
    $getStmt->close();
    
    // 跳转回列表页（保留搜索参数）
    $redirectUrl = "admin10_type.php";
    if (isset($_GET['search'])) {
        $redirectUrl .= "?search=" . urlencode($_GET['search']);
    }
    header("Location: " . $redirectUrl);
    exit();
}

// 分页与搜索处理（仅查询本校区+adminTypeNo>10的数据）
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

// 构建查询条件：本校区 + 编号>10 + 搜索关键词（编号/名称）
$conditions = [
    "adminTypeNo > 10"
];

// 只能看到本校区和campusId=1的数据
$conditions[] = "(campusId = {$currentCampusId} OR campusId = 1)";

if (!empty($search)) {
    $search = $conn->real_escape_string($search);
    $conditions[] = "(adminTypeNo LIKE '%{$search}%' OR adminTypeName LIKE '%{$search}%')";
}
$whereClause = "WHERE " . implode(" AND ", $conditions);

// 获取总数
$countResult = $conn->query("SELECT COUNT(*) AS total FROM admin_type {$whereClause}");
$total = 0;
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}
$totalPages = ceil($total / $limit);

// 获取当前页数据（关联校区名称）
$adminTypes = [];
$typeResult = $conn->query("SELECT t.*, c.campusName 
                           FROM admin_type t 
                           LEFT JOIN campus_info c ON t.campusId = c.id 
                           {$whereClause} 
                           ORDER BY t.adminTypeNo ASC 
                           LIMIT {$limit} OFFSET {$offset}");
if ($typeResult) {
    while ($row = $typeResult->fetch_assoc()) {
        $adminTypes[] = $row;
    }
    $typeResult->close();
}

// 关闭数据库连接
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>管理员类型管理</title>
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
            .disabled-action {
                @apply text-gray-400 cursor-not-allowed;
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
                <!-- 左侧：返回+标题+校区 -->
                <div class="flex items-center">
                    <a href="admin10_dashboard.php" class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-user-circle-o text-primary text-2xl ml-4 mr-2"></i>
                    <span class="text-xl font-bold text-gray-800">管理员类型管理</span>
                    <span class="ml-3 text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        校区: <?php echo htmlspecialchars($currentCampusName); ?>
                    </span>
                </div>
                
                <!-- 右侧：用户菜单 -->
                <div class="relative">
                    <button id="user-menu-button" class="flex items-center">
                        <img class="h-8 w-8 rounded-full" src="https://picsum.photos/id/1005/40/40" alt="管理员头像">
                        <span class="ml-2 hidden md:block text-sm font-medium text-gray-700"><?php echo htmlspecialchars($adminInfo['adminName']); ?></span>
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

    <!-- 主内容区 -->
    <main class="p-4 pt-20">
        <!-- 页面标题 -->
        <div class="mb-6">
            <h1 class="text-xl font-bold text-gray-800">管理员类型管理</h1>
            <p class="text-gray-500">敦成书院公用管理员名称不可修改，如果没有必要最好不用创建新的管理员名称/p>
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
        
        <!-- 功能区：搜索+添加按钮 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 mb-6">
            <form method="get" class="flex flex-col md:flex-row gap-4 items-center justify-between">
                <!-- 左侧：搜索框 -->
                <div class="flex items-center flex-1 md:flex-initial max-w-md">
                    <input type="text" name="search" placeholder="搜索管理员编号或类型名称..." 
                           value="<?php echo htmlspecialchars($search); ?>"
                           class="flex-1 px-3 py-2 border border-gray-300 rounded-l focus:outline-none focus:ring-1 focus:ring-primary">
                    <button type="submit" class="bg-primary text-white px-3 py-2 rounded-r hover:bg-primary/90">
                        <i class="fa fa-search"></i>
                    </button>
                </div>
                
                <!-- 右侧：添加按钮 -->
                <button id="add-type-btn" type="button" class="btn btn-primary self-end md:self-auto">
                    <i class="fa fa-plus mr-1"></i> 添加管理员类型
                </button>
            </form>
        </div>
        
        <!-- 管理员类型列表 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">ID</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">管理员编号</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">管理员类型名称</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">所属校区</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">备注</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($adminTypes)): ?>
                        <tr>
                            <td colspan="6" class="px-4 py-8 text-center text-gray-500">
                                <?php echo empty($search) ? '暂无管理员类型数据' : '没有找到匹配的管理员类型'; ?>
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($adminTypes as $type): ?>
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $type['id']; ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-gray-900"><?php echo $type['adminTypeNo']; ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($type['adminTypeName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600">
                                <?php echo htmlspecialchars($type['campusName']); ?>
                                <?php if ($type['campusId'] == 1): ?>
                                <span class="ml-2 status-tag bg-gray-100 text-gray-800">系统默认</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-600">
                                <?php echo empty($type['remark']) ? '无' : htmlspecialchars($type['remark']); ?>
                            </td>
                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <!-- 编辑按钮：campusId=1或非本校区的不可编辑 -->
                                <?php if ($type['campusId'] == 1 || $type['campusId'] != $currentCampusId): ?>
                                <span class="edit-type disabled-action mr-3 cursor-not-allowed" title="该类型不允许编辑">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </span>
                                <?php else: ?>
                                <button class="edit-type text-primary hover:text-primary/80 mr-3" 
                                        data-id="<?php echo $type['id']; ?>"
                                        data-admintypeno="<?php echo $type['adminTypeNo']; ?>"
                                        data-admintypename="<?php echo htmlspecialchars($type['adminTypeName']); ?>"
                                        data-remark="<?php echo htmlspecialchars($type['remark'] ?? ''); ?>">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </button>
                                <?php endif; ?>
                                
                                <!-- 删除按钮：campusId=1或非本校区的不可删除 -->
                                <?php if ($type['campusId'] == 1 || $type['campusId'] != $currentCampusId): ?>
                                <span class="disabled-action cursor-not-allowed" title="该类型不允许删除">
                                    <i class="fa fa-trash mr-1"></i>删除
                                </span>
                                <?php else: ?>
                                <a href="?delete=<?php echo $type['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                                   class="text-danger hover:text-danger/80"
                                   onclick="return confirm('确定要删除该管理员类型吗？删除后不可恢复！')">
                                    <i class="fa fa-trash mr-1"></i>删除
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
    
    <!-- 添加管理员类型弹窗 -->
    <div id="add-type-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <div class="relative bg-white rounded-lg max-w-lg w-full mx-4 shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">添加管理员类型</h3>
                <button id="close-add-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="add_adminType" value="1">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="adminTypeNo" class="block text-sm font-medium text-gray-700 mb-1">
                            管理员编号 <span class="text-danger">*</span>
                            <span class="text-xs text-gray-500 ml-1">(仅允许>10，如11=伴学师)</span>
                        </label>
                        <input type="number" id="adminTypeNo" name="adminTypeNo" required min="11"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    <div>
                        <label for="adminTypeName" class="block text-sm font-medium text-gray-700 mb-1">
                            管理员类型名称 <span class="text-danger">*</span>
                        </label>
                        <input type="text" id="adminTypeName" name="adminTypeName" required
                               placeholder="如：伴学师、咨询师"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="mb-6">
                    <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="remark" name="remark" rows="2" placeholder="可选，如：负责学生日常伴学"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-add" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">添加类型</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- 编辑管理员类型弹窗 -->
    <div id="edit-type-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <div class="relative bg-white rounded-lg max-w-lg w-full mx-4 shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">编辑管理员类型</h3>
                <button id="close-edit-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="edit_adminType" value="1">
                <input type="hidden" id="edit-id" name="id" value="">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-adminTypeNo" class="block text-sm font-medium text-gray-700 mb-1">
                            管理员编号 <span class="text-danger">*</span>
                            <span class="text-xs text-gray-500 ml-1">(不可修改)</span>
                        </label>
                        <input type="number" id="edit-adminTypeNo" name="adminTypeNo" required readonly
                               class="w-full px-3 py-2 border border-gray-300 rounded bg-gray-50 focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    <div>
                        <label for="edit-adminTypeName" class="block text-sm font-medium text-gray-700 mb-1">
                            管理员类型名称 <span class="text-danger">*</span>
                        </label>
                        <input type="text" id="edit-adminTypeName" name="adminTypeName" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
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

    <!-- JS脚本 -->
    <script>
        // 1. 用户菜单切换
        const userMenuButton = document.getElementById('user-menu-button');
        const userMenu = document.getElementById('user-menu');
        userMenuButton.addEventListener('click', () => {
            userMenu.classList.toggle('hidden');
        });
        document.addEventListener('click', e => {
            if (!userMenuButton.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
        });

        // 2. 弹窗通用函数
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

        // 3. 添加弹窗逻辑
        const addTypeBtn = document.getElementById('add-type-btn');
        const addTypeModal = document.getElementById('add-type-modal');
        const closeAddModal = document.getElementById('close-add-modal');
        const cancelAdd = document.getElementById('cancel-add');
        
        addTypeBtn.addEventListener('click', () => showModal(addTypeModal));
        closeAddModal.addEventListener('click', () => hideModal(addTypeModal));
        cancelAdd.addEventListener('click', () => hideModal(addTypeModal));

        // 4. 编辑弹窗逻辑
        const editTypeModal = document.getElementById('edit-type-modal');
        const closeEditModal = document.getElementById('close-edit-modal');
        const cancelEdit = document.getElementById('cancel-edit');
        const editButtons = document.querySelectorAll('.edit-type:not(.disabled-action)');
        
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                const typeData = {
                    id: button.dataset.id,
                    admintypeno: button.dataset.admintypeno,
                    admintypename: button.dataset.admintypename,
                    remark: button.dataset.remark || ''
                };
                
                // 填充表单数据
                document.getElementById('edit-id').value = typeData.id;
                document.getElementById('edit-adminTypeNo').value = typeData.admintypeno;
                document.getElementById('edit-adminTypeName').value = typeData.admintypename;
                document.getElementById('edit-remark').value = typeData.remark;
                
                showModal(editTypeModal);
            });
        });
        closeEditModal.addEventListener('click', () => hideModal(editTypeModal));
        cancelEdit.addEventListener('click', () => hideModal(editTypeModal));

        // 5. ESC键关闭弹窗
        document.addEventListener('keydown', (e) => {
            if (e.keyCode === 27) {
                if (!addTypeModal.classList.contains('hidden')) {
                    hideModal(addTypeModal);
                } else if (!editTypeModal.classList.contains('hidden')) {
                    hideModal(editTypeModal);
                }
            }
        });
    </script>
		<!-- 页脚 -->
	<br>
	<br>
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
            <?php include '../public/copyright.php'; ?>
        </div>
    </footer>
</body>
</html>
    