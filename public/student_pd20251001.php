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
$currentCampusId = $admin_info['campusId']; // 当前管理员所在校区ID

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

// 获取客户端信息
$clientIP = getClientIP();
$userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '未知设备';

// 获取所有学生信息（用于下拉选择）
$students = [];
$studentStmt = $conn->prepare("SELECT studentId, studentName, pinyin FROM student_info WHERE campusId = ? OR campusId = 1 ORDER BY pinyin");
$studentStmt->bind_param("i", $currentCampusId);
$studentStmt->execute();
$studentResult = $studentStmt->get_result();
while ($row = $studentResult->fetch_assoc()) {
    $students[] = $row;
}
$studentStmt->close();

// 处理添加接送记录
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_record'])) {
    $studentId = trim($_POST['studentId']);
    $pdtime = $_POST['pdtime'];
    $theAction = trim($_POST['theAction']);
    $remark = trim($_POST['remark']);
    
    // 验证必填字段
    if (empty($studentId) || empty($pdtime) || empty($theAction)) {
        $error = "请填写所有必填字段（学生、时间、行为描述）";
        recordOperationLog($conn, $currentAdminId, '添加接送记录', "添加失败：{$error}", 0, $clientIP, $userAgent);
    } else {
        // 插入新记录
        $sql = "INSERT INTO student_pd (
                    adminId, studentId, pdtime, theAction, campusId, remark
                ) VALUES (?, ?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param(
            "isssis", 
            $currentAdminId, $studentId, $pdtime, $theAction, $currentCampusId, $remark
        );
        
        if ($stmt->execute()) {
            $newId = $stmt->insert_id;
            $success = "接送记录添加成功";
            recordOperationLog(
                $conn, $currentAdminId, '添加接送记录', 
                "添加成功（ID：{$newId}，学生ID：{$studentId}，行为：{$theAction}）", 
                1, $clientIP, $userAgent
            );
        } else {
            $error = "添加失败: " . $conn->error;
            recordOperationLog($conn, $currentAdminId, '添加接送记录', "添加失败：{$error}", 0, $clientIP, $userAgent);
        }
        $stmt->close();
    }
}

// 处理编辑接送记录
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_record'])) {
    $id = (int)$_POST['id'];
    $studentId = trim($_POST['studentId']);
    $pdtime = $_POST['pdtime'];
    $theAction = trim($_POST['theAction']);
    $remark = trim($_POST['remark']);
    
    // 验证记录是否存在且属于当前校区或公共校区
    $checkStmt = $conn->prepare("SELECT id FROM student_pd WHERE id = ? AND (campusId = ? OR campusId = 1)");
    $checkStmt->bind_param("ii", $id, $currentCampusId);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    
    if ($checkResult->num_rows === 0) {
        $error = "接送记录不存在或您没有权限编辑";
        recordOperationLog($conn, $currentAdminId, '编辑接送记录', "编辑失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
        $checkStmt->close();
    } else {
        $checkStmt->close();
        
        // 验证必填字段
        if (empty($studentId) || empty($pdtime) || empty($theAction)) {
            $error = "请填写所有必填字段（学生、时间、行为描述）";
            recordOperationLog($conn, $currentAdminId, '编辑接送记录', "编辑失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
        } else {
            // 更新记录
            $editSql = "UPDATE student_pd SET 
                    studentId = ?, 
                    pdtime = ?, 
                    theAction = ?, 
                    remark = ? 
                    WHERE id = ?";
            
            $editStmt = $conn->prepare($editSql);
            $editStmt->bind_param(
                "ssssi", 
                $studentId, $pdtime, $theAction, $remark, $id
            );
            
            if ($editStmt->execute()) {
                $success = "接送记录更新成功";
                recordOperationLog(
                    $conn, $currentAdminId, '编辑接送记录', 
                    "编辑成功（ID：{$id}，学生ID：{$studentId}）", 
                    1, $clientIP, $userAgent
                );
            } else {
                $error = "更新失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '编辑接送记录', "编辑失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
            }
            $editStmt->close();
        }
    }
}

// 处理删除接送记录
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    
    // 验证记录是否存在且属于当前校区
    $delCheckSql = "SELECT id, studentId FROM student_pd WHERE id = ? AND campusId = ?";
    $delCheckStmt = $conn->prepare($delCheckSql);
    $delCheckStmt->bind_param("ii", $id, $currentCampusId);
    $delCheckStmt->execute();
    $delCheckResult = $delCheckStmt->get_result();
    
    if ($delCheckResult->num_rows === 0) {
        $error = "接送记录不存在或您没有权限删除";
        recordOperationLog($conn, $currentAdminId, '删除接送记录', "删除失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        $row = $delCheckResult->fetch_assoc();
        $studentId = $row['studentId'];
        
        $delSql = "DELETE FROM student_pd WHERE id = ?";
        $delStmt = $conn->prepare($delSql);
        $delStmt->bind_param("i", $id);
        
        if ($delStmt->execute()) {
            $success = "接送记录已删除";
            recordOperationLog(
                $conn, $currentAdminId, '删除接送记录', 
                "删除成功（ID：{$id}，学生ID：{$studentId}）", 
                1, $clientIP, $userAgent
            );
        } else {
            $error = "删除失败: " . $conn->error;
            recordOperationLog($conn, $currentAdminId, '删除接送记录', "删除失败：{$error}（ID：{$id}）", 0, $clientIP, $userAgent);
        }
        $delStmt->close();
    }
    $delCheckStmt->close();
    
    // 跳转回列表页
    header("Location: " . $_SERVER['PHP_SELF'] . (isset($_GET['search']) ? "?search=" . urlencode($_GET['search']) : ""));
    exit();
}

// 分页处理
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// 搜索功能
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

// 查询条件：当前校区或公共校区（campusId=1）
$conditions = "WHERE (campusId = {$currentCampusId} OR campusId = 1)";

if (!empty($search)) {
    $search = $conn->real_escape_string($search);
    $conditions .= " AND (
        studentName LIKE '%{$search}%' OR 
        studentId LIKE '%{$search}%' OR 
        adminName LIKE '%{$search}%' OR 
        theAction LIKE '%{$search}%' OR 
        remark LIKE '%{$search}%'
    )";
}

//echo "我的级别是：".$currentAdminType;
if($currentAdminType>10){
	$conditions .=" AND adminId = {$currentAdminId}";
}

// 获取总记录数
$countSql = "SELECT COUNT(*) AS total FROM student_pd_view {$conditions}";
//echo $countSql;
$countResult = $conn->query($countSql);
$total = 0;
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}

// 计算总页数
$totalPages = ceil($total / $limit);

// 获取当前页的接送记录列表（从视图读取）
$records = [];
$recordSql = "SELECT * FROM student_pd_view 
              {$conditions} 
              ORDER BY pdtime DESC, id DESC 
              LIMIT {$limit} OFFSET {$offset}";
$recordResult = $conn->query($recordSql);
if ($recordResult) {
    while ($row = $recordResult->fetch_assoc()) {
        // 格式化时间显示
        $row['pdtime_show'] = date('Y-m-d H:i', strtotime($row['pdtime']));
        $records[] = $row;
    }
    $recordResult->close();
}

// 关闭数据库连接
$conn->close();

// 生成对应级别的控制台跳转链接
$dashboardUrl = "../admin{$currentAdminType}/admin{$currentAdminType}_dashboard.php";
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>学生接送记录管理</title>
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
                <!-- 左侧Logo和返回 -->
                <div class="flex items-center">
					<a href="<?php echo $dashboardUrl; ?>" class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-car text-primary text-2xl ml-4 mr-2"></i>
                    <span class="text-xl font-bold text-gray-800">学生接送记录管理</span>
                    <span class="ml-3 text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        管理员: <?php echo htmlspecialchars($admin_info['adminName']); ?> (<?php echo $currentAdminType; ?>级)
                    </span>
                </div>
                
                <!-- 右侧用户信息 -->
                <div class="relative">
                    <button id="user-menu-button" class="flex items-center">
                        <img class="h-8 w-8 rounded-full" src="https://picsum.photos/id/1005/40/40" alt="管理员头像">
                        <span class="ml-2 hidden md:block text-sm font-medium text-gray-700">
                            <?php echo htmlspecialchars($admin_info['adminName']); ?>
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
        <!-- 页面标题 -->
        <div class="mb-6">
            <h1 class="text-xl font-bold text-gray-800">学生接送记录管理</h1>
            <p class="text-gray-500">管理学生的接送记录，包括接送时间、行为描述等信息</p>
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
            <form method="get" class="flex flex-col md:flex-row gap-4 items-center justify-between">
                <!-- 左侧：搜索框 -->
                <div class="flex items-center flex-1 md:flex-initial max-w-md">
                    <input type="text" name="search" placeholder="搜索学生姓名、编号、行为描述或备注..." 
                           value="<?php echo htmlspecialchars($search); ?>"
                           class="w-[600px] flex-1 px-3 py-2 border border-gray-300 rounded-l focus:outline-none focus:ring-1 focus:ring-primary">
                    <button type="submit" class="bg-primary text-white px-3 py-2 rounded-r hover:bg-primary/90">
                        <i class="fa fa-search"></i>
                    </button>
                </div>
                
                <!-- 重置筛选按钮 -->
                <?php if (!empty($search)): ?>
                <a href="student_pd.php" class="text-gray-500 hover:text-gray-700 self-center">
                    <i class="fa fa-refresh"></i> 重置
                </a>
                <?php endif; ?>
                
                <!-- 右侧：添加按钮 -->
                <button id="add-record-btn" type="button" class="btn btn-primary self-end md:self-auto">
                    <i class="fa fa-plus mr-1"></i> 添加接送记录
                </button>
            </form>
        </div>
        
        <!-- 接送记录列表 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">ID</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">学生信息</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">接送时间</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">行为描述</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">操作人</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">校区</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">备注</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($records)): ?>
                        <tr>
                            <td colspan="8" class="px-4 py-8 text-center text-gray-500">
                                <?php echo empty($search) ? '暂无接送记录数据' : '没有找到匹配的接送记录'; ?>
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($records as $record): ?>
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $record['id']; ?></td>
                            <td class="px-4 py-3 text-sm">
                                <div class="font-medium text-gray-900"><?php echo htmlspecialchars($record['studentName']); ?></div>
                                <div class="text-gray-500 text-xs">ID: <?php echo $record['studentId']; ?></div>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo $record['pdtime_show']; ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-gray-800"><?php echo htmlspecialchars($record['theAction']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($record['adminName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($record['campusName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($record['remark']); ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <!-- 编辑按钮 -->
                                <button class="edit-record text-primary hover:text-primary/80 mr-3" 
                                        data-id="<?php echo htmlspecialchars($record['id']); ?>"
                                        data-studentid="<?php echo htmlspecialchars($record['studentId']); ?>"
                                        data-studentname="<?php echo htmlspecialchars($record['studentName']); ?>"
                                        data-pdtime="<?php echo htmlspecialchars($record['pdtime']); ?>"
                                        data-theaction="<?php echo htmlspecialchars($record['theAction']); ?>"
                                        data-remark="<?php echo htmlspecialchars($record['remark'] ?? ''); ?>">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </button>
                                
                                <!-- 删除按钮 -->
                                <a href="?delete=<?php echo $record['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" 
                                   class="text-danger hover:text-danger/80"
                                   onclick="return confirm('确定要删除这条接送记录吗？此操作不可恢复！')">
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
    
    <!-- 添加接送记录弹窗 -->
    <div id="add-record-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">添加接送记录</h3>
                <button id="close-add-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="add_record" value="1">
                
                <div class="mb-4">
                    <label for="studentId" class="block text-sm font-medium text-gray-700 mb-1">学生 <span class="text-danger">*</span></label>
                    <select id="studentId" name="studentId" required
                            class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <option value="">请选择学生</option>
                        <?php foreach ($students as $student): ?>
                        <option value="<?php echo $student['studentId']; ?>">
                            <?php echo htmlspecialchars($student['studentName']) . ' (ID: ' . $student['studentId'] . ')'; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="mb-4">
                    <label for="pdtime" class="block text-sm font-medium text-gray-700 mb-1">接送时间 <span class="text-danger">*</span></label>
                    <input type="datetime-local" id="pdtime" name="pdtime" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                </div>
                
                <div class="mb-4">
                    <label for="theAction" class="block text-sm font-medium text-gray-700 mb-1">行为描述 <span class="text-danger">*</span></label>
                    <input type="text" id="theAction" name="theAction" required
                           placeholder="例如：送到火车站，雨天接回家等"
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                </div>
                
                <div class="mb-6">
                    <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                              placeholder="请输入备注信息（可选）"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-add" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">添加记录</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- 编辑接送记录弹窗 -->
    <div id="edit-record-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">编辑接送记录</h3>
                <button id="close-edit-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="edit_record" value="1">
                <input type="hidden" id="edit-id" name="id" value="">
                
                <div class="mb-4">
                    <label for="edit-studentId" class="block text-sm font-medium text-gray-700 mb-1">学生 <span class="text-danger">*</span></label>
                    <select id="edit-studentId" name="studentId" required
                            class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <option value="">请选择学生</option>
                        <?php foreach ($students as $student): ?>
                        <option value="<?php echo $student['studentId']; ?>">
                            <?php echo htmlspecialchars($student['studentName']) . ' (ID: ' . $student['studentId'] . ')'; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="mb-4">
                    <label for="edit-pdtime" class="block text-sm font-medium text-gray-700 mb-1">接送时间 <span class="text-danger">*</span></label>
                    <input type="datetime-local" id="edit-pdtime" name="pdtime" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                </div>
                
                <div class="mb-4">
                    <label for="edit-theAction" class="block text-sm font-medium text-gray-700 mb-1">行为描述 <span class="text-danger">*</span></label>
                    <input type="text" id="edit-theAction" name="theAction" required
                           placeholder="例如：送到火车站，雨天接回家等"
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                </div>
                
                <div class="mb-6">
                    <label for="edit-remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="edit-remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                              placeholder="请输入备注信息（可选）"></textarea>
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
        const addRecordBtn = document.getElementById('add-record-btn');
        const addRecordModal = document.getElementById('add-record-modal');
        const closeAddModal = document.getElementById('close-add-modal');
        const cancelAdd = document.getElementById('cancel-add');
        
        const editRecordModal = document.getElementById('edit-record-modal');
        const closeEditModal = document.getElementById('close-edit-modal');
        const cancelEdit = document.getElementById('cancel-edit');
        const editButtons = document.querySelectorAll('.edit-record');
        
        // 设置默认时间为当前时间
        document.addEventListener('DOMContentLoaded', function() {
            const now = new Date();
            // 格式化时间为YYYY-MM-DDThh:mm
            const formattedNow = now.toISOString().slice(0, 16);
            
            // 设置添加表单的默认时间
            document.getElementById('pdtime').value = formattedNow;
        });
        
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
        
        // 添加接送记录模态框
        addRecordBtn.addEventListener('click', () => showModal(addRecordModal));
        closeAddModal.addEventListener('click', () => hideModal(addRecordModal));
        cancelAdd.addEventListener('click', () => hideModal(addRecordModal));
        
        // 编辑接送记录模态框
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                // 获取记录数据
                const recordData = {
                    id: button.dataset.id,
                    studentid: button.dataset.studentid,
                    studentname: button.dataset.studentname,
                    pdtime: button.dataset.pdtime,
                    theaction: button.dataset.theaction,
                    remark: button.dataset.remark || ''
                };
                
                // 格式化时间显示（移除秒数）
                const formatDateTime = (datetime) => {
                    return datetime ? datetime.slice(0, 16) : '';
                };
                
                // 填充表单数据
                document.getElementById('edit-id').value = recordData.id;
                document.getElementById('edit-studentId').value = recordData.studentid;
                document.getElementById('edit-pdtime').value = formatDateTime(recordData.pdtime);
                document.getElementById('edit-theAction').value = recordData.theaction;
                document.getElementById('edit-remark').value = recordData.remark;
                
                showModal(editRecordModal);
            });
        });
        
        // 编辑弹窗关闭事件
        closeEditModal.addEventListener('click', () => hideModal(editRecordModal));
        cancelEdit.addEventListener('click', () => hideModal(editRecordModal));
        
        // ESC键关闭弹窗功能
        document.addEventListener('keydown', (e) => {
            if (e.keyCode === 27) { // ESC键
                if (!addRecordModal.classList.contains('hidden')) {
                    hideModal(addRecordModal);
                } else if (!editRecordModal.classList.contains('hidden')) {
                    hideModal(editRecordModal);
                }
            }
        });
    </script>
</body>
</html>