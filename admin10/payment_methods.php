<?php
session_start();

// 权限验证-是否已经登录,如果没有登录去登录页面登录 
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

//获取管理员的信息（登录的时候会将管理员信息写入$_SESSION['admin_info']中）
$admin_info = $_SESSION['admin_info'];

//判断管理员是否是10级管理员
if ($admin_info['adminType'] != 10) {
	//非10级管理员登录此页面，则直接退到logout.php并销毁session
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

// 当前管理员信息
$currentAdminId = $admin_info['id'];
$currentCampusId = $admin_info['campusId']; // 校区ID从管理员信息获取，不可修改
$clientIP = getClientIP();
$userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '未知设备';

// 操作日志记录函数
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

// 获取当前校区名称（用于页面显示）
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

// 处理添加付款方式
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_payment'])) {
    $payNames = trim($_POST['payNames']);
    $remark = trim($_POST['remark']);
    
    // 验证必填字段
    if (empty($payNames)) {
        $error = "请填写付款方式名称";
        recordOperationLog($conn, $currentAdminId, '添加付款方式', "添加失败：{$error}", 0, $clientIP, $userAgent);
    } else {
        // 插入新付款方式（campusId固定为当前管理员所属校区）
        $addSql = "INSERT INTO payment_methods (payNames, campusId, remark) VALUES (?, ?, ?)";
        $addStmt = $conn->prepare($addSql);
        if (!$addStmt) {
            die("添加付款方式SQL准备失败：" . $conn->error);
        }
        $addStmt->bind_param("sis", $payNames, $currentCampusId, $remark);
        
        if ($addStmt->execute()) {
            $newId = $addStmt->insert_id;
            $success = "付款方式【{$payNames}】添加成功";
            recordOperationLog(
                $conn, $currentAdminId, '添加付款方式', 
                "添加成功（ID：{$newId}，名称：{$payNames}，校区：{$campusName}）", 
                1, $clientIP, $userAgent
            );
        } else {
            $error = "添加失败: " . $conn->error;
            recordOperationLog($conn, $currentAdminId, '添加付款方式', "添加失败：{$error}", 0, $clientIP, $userAgent);
        }
        $addStmt->close();
    }
}

// 处理编辑付款方式
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_payment'])) {
    $id = (int)$_POST['id'];
    $payNames = trim($_POST['payNames']);
    $remark = trim($_POST['remark']);
    
    // 验证记录是否存在且属于当前校区
    $checkSql = "SELECT id, payNames FROM payment_methods WHERE id = ? AND campusId = ?";
    $checkStmt = $conn->prepare($checkSql);
    if (!$checkStmt) {
        die("编辑校验SQL准备失败：" . $conn->error);
    }
    $checkStmt->bind_param("ii", $id, $currentCampusId);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    
    if ($checkResult->num_rows === 0) {
        $error = "付款方式不存在或您没有权限编辑";
        recordOperationLog($conn, $currentAdminId, '编辑付款方式', "编辑失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
        $checkStmt->close();
    } else {
        $checkRow = $checkResult->fetch_assoc();
        $oldName = $checkRow['payNames'];
        $checkStmt->close();
        
        // 验证必填字段
        if (empty($payNames)) {
            $error = "请填写付款方式名称";
            recordOperationLog($conn, $currentAdminId, '编辑付款方式', "编辑失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
        } else {
            // 更新付款方式（campusId不允许修改）
            $editSql = "UPDATE payment_methods SET payNames = ?, remark = ? WHERE id = ?";
            $editStmt = $conn->prepare($editSql);
            if (!$editStmt) {
                die("编辑付款方式SQL准备失败：" . $conn->error);
            }
            $editStmt->bind_param("ssi", $payNames, $remark, $id);
            
            if ($editStmt->execute()) {
                $success = "付款方式【{$payNames}】更新成功";
                recordOperationLog(
                    $conn, $currentAdminId, '编辑付款方式', 
                    "编辑成功（ID：{$id}，原名称：{$oldName}，新名称：{$payNames}）", 
                    1, $clientIP, $userAgent
                );
            } else {
                $error = "更新失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '编辑付款方式', "编辑失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            }
            $editStmt->close();
        }
    }
}

// 处理删除付款方式
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    
    // 验证记录是否存在且属于当前校区
    $delCheckSql = "SELECT id, payNames FROM payment_methods WHERE id = ? AND campusId = ?";
    $delCheckStmt = $conn->prepare($delCheckSql);
    if (!$delCheckStmt) {
        die("删除校验SQL准备失败：" . $conn->error);
    }
    $delCheckStmt->bind_param("ii", $id, $currentCampusId);
    $delCheckStmt->execute();
    $delCheckResult = $delCheckStmt->get_result();
    
    if ($delCheckResult->num_rows === 0) {
        $error = "付款方式不存在或您没有权限删除";
        recordOperationLog($conn, $currentAdminId, '删除付款方式', "删除失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        $delRow = $delCheckResult->fetch_assoc();
        $delName = $delRow['payNames'];
        
        $delSql = "DELETE FROM payment_methods WHERE id = ?";
        $delStmt = $conn->prepare($delSql);
        if (!$delStmt) {
            die("删除付款方式SQL准备失败：" . $conn->error);
        }
        $delStmt->bind_param("i", $id);
        
        if ($delStmt->execute()) {
            $success = "付款方式【{$delName}】已删除";
            recordOperationLog(
                $conn, $currentAdminId, '删除付款方式', 
                "删除成功（ID：{$id}，名称：{$delName}）", 
                1, $clientIP, $userAgent
            );
        } else {
            $error = "删除失败: " . $conn->error;
            recordOperationLog($conn, $currentAdminId, '删除付款方式', "删除失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
        }
        $delStmt->close();
    }
    $delCheckStmt->close();
    
    // 跳转回列表页（保留搜索条件）
    header("Location: " . $_SERVER['PHP_SELF'] . (isset($_GET['search']) ? "?search=" . urlencode($_GET['search']) : ""));
    exit();
}

// 分页处理
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// 搜索功能
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

// 查询条件：仅显示当前校区的付款方式
$conditions = "WHERE campusId = {$currentCampusId}";

if (!empty($search)) {
    $search = $conn->real_escape_string($search);
    $conditions .= " AND (
        payNames LIKE '%{$search}%' OR 
        remark LIKE '%{$search}%'

    )";
}

// 获取总记录数
$countSql = "SELECT COUNT(*) AS total FROM payment_methods {$conditions}";
$countResult = $conn->query($countSql);
if (!$countResult) {
    die("统计总数SQL执行失败：" . $conn->error);
}
$total = 0;
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}

// 计算总页数
$totalPages = ceil($total / $limit);

// 获取当前页的付款方式列表
$paymentMethods = [];
$methodSql = "SELECT * FROM payment_methods 
              {$conditions} 
              ORDER BY id DESC 
              LIMIT {$limit} OFFSET {$offset}";
$methodResult = $conn->query($methodSql);
if (!$methodResult) {
    die("获取付款方式列表SQL执行失败：" . $conn->error);
}
if ($methodResult) {
    while ($row = $methodResult->fetch_assoc()) {
        $paymentMethods[] = $row;
    }
    $methodResult->close();
}

// 关闭数据库连接
$conn->close();

// 10级管理员控制台链接
$dashboardUrl = "../admin{$admin_info['adminType']}/admin{$admin_info['adminType']}_dashboard.php";
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>付款方式管理</title>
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
                width: 90% !important;
                max-width: 600px !important;
            }
        }
    </style>
</head>
<body class="bg-gray-50 font-sans">
    <!-- 顶部导航 -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <!-- 左侧：返回控制台 + 标题 -->
                <div class="flex items-center">
					<a href="<?php echo $dashboardUrl; ?>" class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-credit-card text-primary text-2xl ml-4 mr-2"></i>
                    <span class="text-xl font-bold text-gray-800">付款方式管理</span>
                    <span class="ml-3 text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        管理员: <?php echo htmlspecialchars($admin_info['adminName']); ?> (10级)
                    </span>
                </div>
                
                <!-- 右侧：用户信息菜单 -->
                <div class="relative">
                    <button id="user-menu-button" class="flex items-center">
                        <img class="h-8 w-8 rounded-full" src="https://picsum.photos/id/1005/40/40" alt="管理员头像">
                        <span class="ml-2 hidden md:block text-sm font-medium text-gray-700">
                            <?php echo htmlspecialchars($admin_info['adminName']); ?>
                        </span>
                        <i class="fa fa-chevron-down ml-1 text-xs text-gray-500"></i>
                    </button>
                    
                    <!-- 用户下拉菜单 -->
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
        <!-- 页面标题与描述 -->
        <div class="mb-6">
            <h1 class="text-xl font-bold text-gray-800">付款方式管理</h1>
            <p class="text-gray-500">管理当前校区（<?php echo htmlspecialchars($campusName); ?>）支持的付款方式（如现金、微信支付等）</p>
        </div>
        
        <!-- 操作消息提示 -->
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
        
        <!-- 功能区：搜索 + 添加按钮 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 mb-6">
            <form method="get" class="flex flex-col md:flex-row gap-4 items-center justify-between">
                <!-- 搜索框 -->
                <div class="flex items-center flex-1 md:flex-initial max-w-md">
                    <input type="text" name="search" placeholder="搜索付款方式名称或备注..." 
                           value="<?php echo htmlspecialchars($search); ?>"
                           class="flex-1 px-3 py-2 border border-gray-300 rounded-l focus:outline-none focus:ring-1 focus:ring-primary">
                    <button type="submit" class="bg-primary text-white px-3 py-2 rounded-r hover:bg-primary/90">
                        <i class="fa fa-search"></i>
                    </button>
                </div>
                
                <!-- 重置按钮（搜索时显示） -->
                <?php if (!empty($search)): ?>
                <a href="payment_methods.php" class="text-gray-500 hover:text-gray-700 self-center">
                    <i class="fa fa-refresh"></i> 重置
                </a>
                <?php endif; ?>
                
                <!-- 添加按钮 -->
                <button id="add-payment-btn" type="button" class="btn btn-primary self-end md:self-auto">
                    <i class="fa fa-plus mr-1"></i> 添加付款方式
                </button>
            </form>
        </div>
        
        <!-- 付款方式列表表格 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">ID</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">付款方式名称</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">所属校区</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">备注</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($paymentMethods)): ?>
                        <tr>
                            <td colspan="5" class="px-4 py-8 text-center text-gray-500">
                                <?php echo empty($search) ? '暂无付款方式数据，请点击"添加付款方式"创建' : '没有找到匹配的付款方式'; ?>
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($paymentMethods as $method): ?>
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $method['id']; ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-gray-900"><?php echo htmlspecialchars($method['payNames']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($campusName); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($method['remark'] ?? '无'); ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <!-- 编辑按钮 -->
                                <button class="edit-payment text-primary hover:text-primary/80 mr-3" 
                                        data-id="<?php echo htmlspecialchars($method['id']); ?>"
                                        data-paynames="<?php echo htmlspecialchars($method['payNames']); ?>"
                                        data-remark="<?php echo htmlspecialchars($method['remark'] ?? ''); ?>">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </button>
                                
                                <!-- 删除按钮 -->
                                <a href="?delete=<?php echo $method['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                                   class="text-danger hover:text-danger/80"
                                   onclick="return confirm('确定要删除【<?php echo htmlspecialchars($method['payNames']); ?>】吗？此操作不可恢复！')">
                                    <i class="fa fa-trash mr-1"></i>删除
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            
            <!-- 分页控件 -->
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
    
    <!-- 添加付款方式弹窗 -->
    <div id="add-payment-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景遮罩 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 弹窗内容 -->
        <div class="relative bg-white rounded-lg shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">添加付款方式</h3>
                <button id="close-add-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="add_payment" value="1">
                
                <div class="mb-4">
                    <label for="payNames" class="block text-sm font-medium text-gray-700 mb-1">付款方式名称 <span class="text-danger">*</span></label>
                    <input type="text" id="payNames" name="payNames" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                           placeholder="例如：现金、微信支付、支付宝等">
                </div>
                
                <div class="mb-4">
                    <label for="campus-display" class="block text-sm font-medium text-gray-700 mb-1">所属校区</label>
                    <input type="text" id="campus-display" value="<?php echo htmlspecialchars($campusName); ?>" readonly
                           class="w-full px-3 py-2 border border-gray-300 rounded bg-gray-50 text-gray-700"
                           title="校区不可修改">
                </div>
                
                <div class="mb-6">
                    <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                              placeholder="请输入备注信息（如适用场景等，可选）"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-add" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">添加付款方式</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- 编辑付款方式弹窗 -->
    <div id="edit-payment-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景遮罩 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 弹窗内容 -->
        <div class="relative bg-white rounded-lg shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">编辑付款方式</h3>
                <button id="close-edit-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="edit_payment" value="1">
                <input type="hidden" id="edit-id" name="id" value="">
                
                <div class="mb-4">
                    <label for="edit-payNames" class="block text-sm font-medium text-gray-700 mb-1">付款方式名称 <span class="text-danger">*</span></label>
                    <input type="text" id="edit-payNames" name="payNames" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                           placeholder="例如：现金、微信支付、支付宝等">
                </div>
                
                <div class="mb-4">
                    <label for="edit-campus-display" class="block text-sm font-medium text-gray-700 mb-1">所属校区</label>
                    <input type="text" id="edit-campus-display" value="<?php echo htmlspecialchars($campusName); ?>" readonly
                           class="w-full px-3 py-2 border border-gray-300 rounded bg-gray-50 text-gray-700"
                           title="校区不可修改">
                </div>
                
                <div class="mb-6">
                    <label for="edit-remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="edit-remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                              placeholder="请输入备注信息（如适用场景等，可选）"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-edit" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">保存修改</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        // DOM元素获取
        const userMenuButton = document.getElementById('user-menu-button');
        const userMenu = document.getElementById('user-menu');
        
        // 模态框相关元素
        const addPaymentBtn = document.getElementById('add-payment-btn');
        const addPaymentModal = document.getElementById('add-payment-modal');
        const closeAddModal = document.getElementById('close-add-modal');
        const cancelAdd = document.getElementById('cancel-add');
        
        const editPaymentModal = document.getElementById('edit-payment-modal');
        const closeEditModal = document.getElementById('close-edit-modal');
        const cancelEdit = document.getElementById('cancel-edit');
        const editButtons = document.querySelectorAll('.edit-payment');
        
        // 用户菜单切换显示/隐藏
        userMenuButton.addEventListener('click', () => {
            userMenu.classList.toggle('hidden');
        });
        
        // 点击页面其他区域关闭用户菜单
        document.addEventListener('click', e => {
            if (!userMenuButton.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
        });
        
        // 显示弹窗通用函数
        function showModal(modal) {
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            document.body.classList.add('overflow-hidden'); // 禁止页面滚动
        }
        
        // 隐藏弹窗通用函数
        function hideModal(modal) {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            document.body.classList.remove('overflow-hidden'); // 恢复页面滚动
        }
        
        // 添加付款方式弹窗控制
        addPaymentBtn.addEventListener('click', () => showModal(addPaymentModal));
        closeAddModal.addEventListener('click', () => hideModal(addPaymentModal));
        cancelAdd.addEventListener('click', () => hideModal(addPaymentModal));
        
        // 编辑付款方式弹窗控制
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                // 获取当前付款方式数据
                const methodData = {
                    id: button.dataset.id,
                    paynames: button.dataset.paynames,
                    remark: button.dataset.remark
                };
                
                // 填充表单数据
                document.getElementById('edit-id').value = methodData.id;
                document.getElementById('edit-payNames').value = methodData.paynames;
                document.getElementById('edit-remark').value = methodData.remark;
                
                showModal(editPaymentModal);
            });
        });
        
        // 编辑弹窗关闭事件
        closeEditModal.addEventListener('click', () => hideModal(editPaymentModal));
        cancelEdit.addEventListener('click', () => hideModal(editPaymentModal));
        
        // ESC键关闭弹窗
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') { // ESC键
                if (!addPaymentModal.classList.contains('hidden')) {
                    hideModal(addPaymentModal);
                } else if (!editPaymentModal.classList.contains('hidden')) {
                    hideModal(editPaymentModal);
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