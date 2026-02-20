<?php
session_start();

// 权限验证 - 只有管理员可以访问
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../login.php");
    exit();
}

$adminInfo = $_SESSION['admin_info'];

// 权限检查：只有0级、1级和2级管理员可以访问操作日志
if (!in_array($adminInfo['adminType'], [0, 1, 2])) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../login.php';</script>";
    exit();
}

// 引入数据库连接文件
include '../db_connection.php';

// 初始化变量
$logs = [];
$totalLogs = 0;
$currentPage = 1;
$pageSize = 10;
$searchParams = [
    'operation_type' => '',
    'operation_status' => '',
    'start_date' => '',
    'end_date' => '',
    'admin_id' => ''
];

// 获取分页参数
if (isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0) {
    $currentPage = (int)$_GET['page'];
}

// 获取搜索参数
foreach ($searchParams as $key => $value) {
    if (isset($_GET[$key]) && $_GET[$key] !== '') {
        $searchParams[$key] = trim($_GET[$key]);
    }
}

// 获取管理员列表（用于筛选下拉框）
$admins = [];
$sqlAdmins = "SELECT id, adminName FROM admin_info WHERE isHide = false ORDER BY adminName";
$resultAdmins = $conn->query($sqlAdmins);
if ($resultAdmins) {
    while ($row = $resultAdmins->fetch_assoc()) {
        $admins[] = $row;
    }
    $resultAdmins->free();
}

// 构建查询条件
$whereClauses = [];
$params = [];
$paramTypes = '';

if (!empty($searchParams['operation_type'])) {
    $whereClauses[] = "operation_type = ?";
    $params[] = $searchParams['operation_type'];
    $paramTypes .= 's';
}

if ($searchParams['operation_status'] !== '') {
    $whereClauses[] = "operation_status = ?";
    $params[] = $searchParams['operation_status'];
    $paramTypes .= 'i';
}

if (!empty($searchParams['start_date'])) {
    $whereClauses[] = "operation_time >= ?";
    $params[] = $searchParams['start_date'] . ' 00:00:00';
    $paramTypes .= 's';
}

if (!empty($searchParams['end_date'])) {
    $whereClauses[] = "operation_time <= ?";
    $params[] = $searchParams['end_date'] . ' 23:59:59';
    $paramTypes .= 's';
}

if (!empty($searchParams['admin_id'])) {
    $whereClauses[] = "admin_id = ?";
    $params[] = $searchParams['admin_id'];
    $paramTypes .= 'i';
}

// 计算总记录数
$sqlCount = "SELECT COUNT(*) AS total FROM system_operation_log";
if (!empty($whereClauses)) {
    $sqlCount .= " WHERE " . implode(" AND ", $whereClauses);
}

$stmtCount = $conn->prepare($sqlCount);
if (!empty($params)) {
    $stmtCount->bind_param($paramTypes, ...$params);
}
$stmtCount->execute();
$resultCount = $stmtCount->get_result();
if ($resultCount && $rowCount = $resultCount->fetch_assoc()) {
    $totalLogs = (int)$rowCount['total'];
}
$stmtCount->close();

// 计算总页数
$totalPages = max(1, ceil($totalLogs / $pageSize));
// 确保当前页不超过总页数
if ($currentPage > $totalPages) {
    $currentPage = $totalPages;
}
$offset = ($currentPage - 1) * $pageSize;

// 查询日志数据
$sqlLogs = "SELECT sol.*, ai.adminName 
            FROM system_operation_log sol
            LEFT JOIN admin_info ai ON sol.admin_id = ai.id
            " . (!empty($whereClauses) ? "WHERE " . implode(" AND ", $whereClauses) : "") . "
            ORDER BY operation_time DESC
            LIMIT ?, ?";

// 添加分页参数
$params[] = $offset;
$params[] = $pageSize;
$paramTypes .= 'ii';

$stmtLogs = $conn->prepare($sqlLogs);
$stmtLogs->bind_param($paramTypes, ...$params);
$stmtLogs->execute();
$resultLogs = $stmtLogs->get_result();

if ($resultLogs) {
    while ($row = $resultLogs->fetch_assoc()) {
        // 转换状态为中文
        $row['operation_status_text'] = $row['operation_status'] == 1 ? '<span class="px-2 py-1 text-xs rounded-full bg-green-100 text-green-800">成功</span>' : '<span class="px-2 py-1 text-xs rounded-full bg-red-100 text-red-800">失败</span>';
        
        // 转换操作类型为带样式的标签
        switch ($row['operation_type']) {
            case '添加':
                $row['operation_type_text'] = '<span class="px-2 py-1 text-xs rounded-full bg-blue-100 text-blue-800">添加</span>';
                break;
            case '编辑':
                $row['operation_type_text'] = '<span class="px-2 py-1 text-xs rounded-full bg-yellow-100 text-yellow-800">编辑</span>';
                break;
            case '删除':
                $row['operation_type_text'] = '<span class="px-2 py-1 text-xs rounded-full bg-red-100 text-red-800">删除</span>';
                break;
            case '登录':
            case '退出':
                $row['operation_type_text'] = '<span class="px-2 py-1 text-xs rounded-full bg-purple-100 text-purple-800">' . $row['operation_type'] . '</span>';
                break;
            default:
                $row['operation_type_text'] = '<span class="px-2 py-1 text-xs rounded-full bg-gray-100 text-gray-800">' . $row['operation_type'] . '</span>';
        }
        
        // 简化user_agent显示
        $row['short_user_agent'] = mb_strlen($row['user_agent']) > 60 
            ? mb_substr($row['user_agent'], 0, 60) . '...' 
            : $row['user_agent'];
            
        $logs[] = $row;
    }
    $resultLogs->free();
}
$stmtLogs->close();
$conn->close();

// 构建分页链接（保留搜索参数）
function buildPageUrl($page) {
    global $searchParams;
    $params = $searchParams;
    $params['page'] = $page;
    return 'system_operation_log.php?' . http_build_query(array_filter($params));
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>系统操作日志管理</title>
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
            .sidebar-item-active {
                @apply bg-primary/10 text-primary border-l-4 border-primary;
            }
            .card-hover {
                @apply transition-all hover:shadow-lg;
            }
            .btn-primary {
                @apply bg-primary text-white px-4 py-2 rounded-md hover:bg-primary/90 transition-colors;
            }
            .btn-secondary {
                @apply bg-gray-200 text-gray-800 px-4 py-2 rounded-md hover:bg-gray-300 transition-colors;
            }
            .btn-danger {
                @apply bg-danger text-white px-4 py-2 rounded-md hover:bg-danger/90 transition-colors;
            }
        }
    </style>
</head>
<body class="font-sans bg-gray-50 text-gray-800 min-h-screen flex flex-col">
    <!-- 顶部导航栏 -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <!-- 左侧Logo和标题 -->
                <div class="flex items-center space-x-3">
                    <button id="sidebar-toggle" class="lg:hidden text-gray-500 hover:text-primary">
                        <i class="fa fa-bars text-xl"></i>
                    </button>
                    <div class="flex items-center">
                        <i class="fa fa-cogs text-primary text-xl mr-2"></i>
                        <h1 class="text-xl font-bold text-gray-800 hidden sm:block">校区管理系统</h1>
                    </div>
                </div>
                
                <!-- 右侧管理员信息和操作 -->
                <div class="flex items-center space-x-4">
                    <div class="relative">
                        <button id="user-menu-button" class="flex items-center space-x-2 focus:outline-none">
                            <img src="https://picsum.photos/id/1005/40/40" alt="管理员头像" class="w-8 h-8 rounded-full object-cover border-2 border-primary/20">
                            <div class="hidden md:block text-left">
                                <p class="text-sm font-medium"><?php echo htmlspecialchars($adminInfo['adminName'] ?? '管理员'); ?></p>
                                <p class="text-xs text-gray-500"><?php echo htmlspecialchars($adminInfo['loginName']); ?></p>
                            </div>
                            <i class="fa fa-chevron-down text-xs text-gray-500"></i>
                        </button>
                        
                        <!-- 用户下拉菜单 -->
                        <div id="user-menu" class="hidden absolute right-0 mt-2 w-48 bg-white rounded-md shadow-lg py-1 z-50">
                            <a href="#" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                <i class="fa fa-user mr-2"></i>个人资料
                            </a>
                            <a href="#" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                <i class="fa fa-cog mr-2"></i>系统设置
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

    <div class="flex flex-1 pt-16">
        <!-- 侧边栏导航 -->
        <aside id="sidebar" class="fixed inset-y-0 left-0 z-20 w-64 bg-white shadow-md transform -translate-x-full lg:translate-x-0 transition-transform duration-300 ease-in-out">
            <div class="h-full flex flex-col">
                <!-- 侧边栏内容 -->
                <div class="flex-1 overflow-y-auto py-4 px-3">
                    <br><br>
                    <div class="mb-6 px-3">
                        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider">管理员信息</p>
                        <div class="mt-2 bg-gray-50 rounded-lg p-3">
                            <p class="text-sm"><span class="text-gray-500">管理员ID:</span> <span class="font-medium"><?php echo htmlspecialchars($adminInfo['id']); ?></span></p>
                            <p class="text-sm mt-1"><span class="text-gray-500">所属校区:</span> <span class="font-medium"><?php echo htmlspecialchars($adminInfo['campusName'] ?? '总部'); ?></span></p>
                            <p class="text-sm mt-1"><span class="text-gray-500">权限等级:</span> 
                                <span class="font-medium text-primary">
                                    <?php 
                                    switch ($adminInfo['adminType']) {
                                        case 0: echo '0级 (超级管理员)'; break;
                                        case 1: echo '1级管理员'; break;
                                        case 2: echo '2级 (校区负责人)'; break;
                                        case 10: echo '10级 (伴学师)'; break;
                                        case 11: echo '11级 (咨询师)'; break;
                                        default: echo $adminInfo['adminType'] . '级';
                                    }
                                    ?>
                                </span>
                            </p>
                        </div>
                    </div>
                    
                    <nav class="space-y-1">
                        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider px-3 mb-2">主菜单</p>
                        
                        <a href="admin0_dashboard.php" class="text-gray-700 hover:bg-gray-100 group flex items-center px-3 py-3 text-sm font-medium rounded-md transition-colors">
                            <i class="fa fa-tachometer mr-3 text-gray-500 group-hover:text-primary transition-colors"></i>
                            <span>控制台首页</span>
                        </a>
                        
                        <a href="admin_management.php" class="text-gray-700 hover:bg-gray-100 group flex items-center px-3 py-3 text-sm font-medium rounded-md transition-colors">
                            <i class="fa fa-users mr-3 text-gray-500 group-hover:text-primary transition-colors"></i>
                            <span>管理员管理</span>
                        </a>
                        
                        <a href="campus_management.php" class="text-gray-700 hover:bg-gray-100 group flex items-center px-3 py-3 text-sm font-medium rounded-md transition-colors">
                            <i class="fa fa-building mr-3 text-gray-500 group-hover:text-primary transition-colors"></i>
                            <span>校区管理</span>
                        </a>
                        
                        <div class="border-t border-gray-200 my-4"></div>
                        
                        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider px-3 mb-2">系统</p>
                        
                        <a href="system_operation_log.php" class="sidebar-item-active group flex items-center px-3 py-3 text-sm font-medium rounded-md">
                            <i class="fa fa-history mr-3 text-primary"></i>
                            <span>操作日志</span>
                        </a>
                        
                        <a href="../help_center.php" class="text-gray-700 hover:bg-gray-100 group flex items-center px-3 py-3 text-sm font-medium rounded-md transition-colors">
                            <i class="fa fa-question-circle mr-3 text-gray-500 group-hover:text-primary transition-colors"></i>
                            <span>帮助中心</span>
                        </a>
                    </nav>
                </div>
                
                <!-- 侧边栏底部 -->
                <div class="border-t border-gray-200 p-4">
                    <div class="flex items-center">
                        <div class="flex-shrink-0">
                            <i class="fa fa-info-circle text-primary text-lg"></i>
                        </div>
                        <div class="ml-3">
                            <?php include '../public/copyright.php'; ?>
                        </div>
                    </div>
                </div>
            </div>
        </aside>

        <!-- 主内容区域 -->
        <main class="flex-1 lg:ml-64 p-4 sm:p-6">
            <!-- 页面标题和操作按钮 -->
            <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-[clamp(1.5rem,3vw,2rem)] font-bold text-gray-800">系统操作日志</h2>
                    <p class="text-gray-500 mt-1">查看和管理系统中所有操作记录，共 <?php echo $totalLogs; ?> 条记录</p>
                </div>
                <div class="mt-4 sm:mt-0 flex space-x-3">
                    <button id="search-toggle" class="btn-secondary flex items-center">
                        <i class="fa fa-filter mr-2"></i> 筛选
                    </button>
                    <button id="export-log" class="btn-secondary flex items-center">
                        <i class="fa fa-download mr-2"></i> 导出
                    </button>
                </div>
            </div>
            
            <!-- 搜索筛选区域 -->
            <div id="search-panel" class="bg-white rounded-xl shadow-sm border border-gray-200 mb-6 p-5 hidden">
                <form id="search-form" method="get" action="system_operation_log.php">
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">操作类型</label>
                            <select name="operation_type" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                                <option value="">全部类型</option>
                                <option value="添加" <?php echo $searchParams['operation_type'] == '添加' ? 'selected' : ''; ?>>添加</option>
                                <option value="编辑" <?php echo $searchParams['operation_type'] == '编辑' ? 'selected' : ''; ?>>编辑</option>
                                <option value="删除" <?php echo $searchParams['operation_type'] == '删除' ? 'selected' : ''; ?>>删除</option>
                                <option value="登录" <?php echo $searchParams['operation_type'] == '登录' ? 'selected' : ''; ?>>登录</option>
                                <option value="退出" <?php echo $searchParams['operation_type'] == '退出' ? 'selected' : ''; ?>>退出</option>
                                <option value="查询" <?php echo $searchParams['operation_type'] == '查询' ? 'selected' : ''; ?>>查询</option>
                            </select>
                        </div>
                        
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">操作状态</label>
                            <select name="operation_status" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                                <option value="">全部状态</option>
                                <option value="1" <?php echo $searchParams['operation_status'] == '1' ? 'selected' : ''; ?>>成功</option>
                                <option value="0" <?php echo $searchParams['operation_status'] == '0' ? 'selected' : ''; ?>>失败</option>
                            </select>
                        </div>
                        
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">操作管理员</label>
                            <select name="admin_id" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                                <option value="">全部管理员</option>
                                <?php foreach ($admins as $admin): ?>
                                    <option value="<?php echo $admin['id']; ?>" <?php echo $searchParams['admin_id'] == $admin['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($admin['adminName']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mt-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">开始日期</label>
                            <input type="date" name="start_date" value="<?php echo htmlspecialchars($searchParams['start_date']); ?>" 
                                class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                        </div>
                        
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">结束日期</label>
                            <input type="date" name="end_date" value="<?php echo htmlspecialchars($searchParams['end_date']); ?>" 
                                class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary">
                        </div>
                    </div>
                    
                    <div class="mt-5 flex justify-end space-x-3">
                        <button type="button" id="reset-search" class="btn-secondary">
                            重置
                        </button>
                        <button type="submit" class="btn-primary">
                            <i class="fa fa-search mr-1"></i> 搜索
                        </button>
                    </div>
                </form>
            </div>
            
            <!-- 日志列表 -->
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 mb-6 overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider w-12">ID</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作时间</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作人</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作类型</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作内容</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">状态</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">IP地址</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">设备信息</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php if (empty($logs)): ?>
                                <tr>
                                    <td colspan="8" class="px-6 py-12 text-center text-gray-500">
                                        <div class="flex flex-col items-center">
                                            <i class="fa fa-folder-open-o text-4xl text-gray-300 mb-3"></i>
                                            <p>没有找到符合条件的操作记录</p>
                                            <?php if (!empty(array_filter($searchParams))): ?>
                                                <button id="clear-filter" class="mt-2 text-primary hover:text-primary/80 text-sm">
                                                    清除筛选条件
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($logs as $log): ?>
                                    <tr class="hover:bg-gray-50 transition-colors">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                            <?php echo $log['id']; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-800">
                                            <?php echo $log['operation_time']; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-800">
                                            <?php echo htmlspecialchars($log['adminName'] ?? '未知'); ?>
                                            <span class="text-gray-500 text-xs block mt-1">ID: <?php echo $log['admin_id']; ?></span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <?php echo $log['operation_type_text']; ?>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-800 max-w-xs">
                                            <?php echo htmlspecialchars($log['operation_content']); ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <?php echo $log['operation_status_text']; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-800">
                                            <?php echo htmlspecialchars($log['ip_address'] ?? '未知'); ?>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-600">
                                            <div class="tooltip relative" title="<?php echo htmlspecialchars($log['user_agent'] ?? ''); ?>">
                                                <?php echo htmlspecialchars($log['short_user_agent'] ?? '未知设备'); ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                
                <!-- 分页控件 -->
                <?php if ($totalPages > 1): ?>
                    <div class="px-5 py-4 bg-gray-50 border-t border-gray-200 flex flex-col sm:flex-row sm:items-center sm:justify-between">
                        <div class="mb-4 sm:mb-0">
                            <p class="text-sm text-gray-700">
                                显示第 <span class="font-medium"><?php echo ($currentPage - 1) * $pageSize + 1; ?></span> 到 
                                <span class="font-medium"><?php echo min($currentPage * $pageSize, $totalLogs); ?></span> 条，
                                共 <span class="font-medium"><?php echo $totalLogs; ?></span> 条记录
                            </p>
                        </div>
                        <div class="flex items-center space-x-1">
                            <a href="<?php echo buildPageUrl(1); ?>" 
                                class="px-3 py-1 border border-gray-300 rounded-md text-sm <?php echo $currentPage == 1 ? 'bg-gray-100 cursor-not-allowed' : 'hover:bg-gray-50'; ?>"
                                <?php echo $currentPage == 1 ? 'disabled' : ''; ?>>
                                首页
                            </a>
                            <a href="<?php echo buildPageUrl($currentPage - 1); ?>" 
                                class="px-3 py-1 border border-gray-300 rounded-md text-sm <?php echo $currentPage == 1 ? 'bg-gray-100 cursor-not-allowed' : 'hover:bg-gray-50'; ?>"
                                <?php echo $currentPage == 1 ? 'disabled' : ''; ?>>
                                上一页
                            </a>
                            
                            <?php 
                            // 显示当前页附近的页码
                            $startPage = max(1, $currentPage - 2);
                            $endPage = min($totalPages, $currentPage + 2);
                            
                            // 如果前面有更多页码，显示省略号
                            if ($startPage > 1) {
                                echo '<span class="px-3 py-1 text-sm text-gray-500">...</span>';
                            }
                            
                            for ($i = $startPage; $i <= $endPage; $i++) {
                                echo '<a href="' . buildPageUrl($i) . '" ';
                                echo 'class="px-3 py-1 border border-gray-300 rounded-md text-sm ';
                                echo $i == $currentPage ? 'bg-primary text-white border-primary' : 'hover:bg-gray-50';
                                echo '">';
                                echo $i;
                                echo '</a>';
                            }
                            
                            // 如果后面有更多页码，显示省略号
                            if ($endPage < $totalPages) {
                                echo '<span class="px-3 py-1 text-sm text-gray-500">...</span>';
                            }
                            ?>
                            
                            <a href="<?php echo buildPageUrl($currentPage + 1); ?>" 
                                class="px-3 py-1 border border-gray-300 rounded-md text-sm <?php echo $currentPage == $totalPages ? 'bg-gray-100 cursor-not-allowed' : 'hover:bg-gray-50'; ?>"
                                <?php echo $currentPage == $totalPages ? 'disabled' : ''; ?>>
                                下一页
                            </a>
                            <a href="<?php echo buildPageUrl($totalPages); ?>" 
                                class="px-3 py-1 border border-gray-300 rounded-md text-sm <?php echo $currentPage == $totalPages ? 'bg-gray-100 cursor-not-allowed' : 'hover:bg-gray-50'; ?>"
                                <?php echo $currentPage == $totalPages ? 'disabled' : ''; ?>>
                                末页
                            </a>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </main>
    </div>
    
    <!-- 遮罩层（移动端侧边栏打开时显示） -->
    <div id="sidebar-backdrop" class="fixed inset-0 bg-gray-900 bg-opacity-50 z-10 hidden lg:hidden"></div>
    
    <!-- 退出登录确认对话框 -->
    <div id="logout-modal" class="fixed inset-0 z-50 hidden items-center justify-center">
        <div class="absolute inset-0 bg-gray-900 bg-opacity-50 transition-opacity"></div>
        <div class="relative bg-white rounded-lg max-w-md w-full mx-4 shadow-xl transform transition-all">
            <div class="p-6">
                <h3 class="text-lg font-medium text-gray-800 mb-2">确认退出登录？</h3>
                <p class="text-sm text-gray-500">您确定要退出当前登录吗？退出后需要重新登录才能访问系统。</p>
            </div>
            <div class="bg-gray-50 px-6 py-3 rounded-b-lg flex justify-end space-x-3">
                <button id="cancel-logout" class="px-4 py-2 border border-gray-300 rounded-md text-sm font-medium text-gray-700 hover:bg-gray-50">取消</button>
                <button id="confirm-logout" class="px-4 py-2 bg-danger text-white rounded-md text-sm font-medium hover:bg-danger/90">确认退出</button>
            </div>
        </div>
    </div>

    <script>
        // 核心交互逻辑
        const sidebarToggle = document.getElementById('sidebar-toggle');
        const sidebar = document.getElementById('sidebar');
        const sidebarBackdrop = document.getElementById('sidebar-backdrop');
        const userMenuButton = document.getElementById('user-menu-button');
        const userMenu = document.getElementById('user-menu');
        const logoutModal = document.getElementById('logout-modal');
        const cancelLogout = document.getElementById('cancel-logout');
        const confirmLogout = document.getElementById('confirm-logout');
        const searchToggle = document.getElementById('search-toggle');
        const searchPanel = document.getElementById('search-panel');
        const resetSearch = document.getElementById('reset-search');
        const clearFilter = document.getElementById('clear-filter');
        const exportLog = document.getElementById('export-log');
        
        // 侧边栏切换
        function toggleSidebar() {
            sidebar.classList.toggle('-translate-x-full');
            sidebarBackdrop.classList.toggle('hidden');
            document.body.classList.toggle('overflow-hidden');
        }
        
        // 用户菜单切换
        function toggleUserMenu() {
            userMenu.classList.toggle('hidden');
        }
        
        // 搜索面板切换
        function toggleSearchPanel() {
            searchPanel.classList.toggle('hidden');
        }
        
        // 显示退出登录对话框
        function showLogoutModal(e) {
            e.preventDefault();
            logoutModal.classList.remove('hidden');
            logoutModal.classList.add('flex');
            userMenu.classList.add('hidden');
        }
        
        // 隐藏退出登录对话框
        function hideLogoutModal() {
            logoutModal.classList.add('hidden');
            logoutModal.classList.remove('flex');
        }
        
        // 确认退出登录
        function confirmLogoutAction() {
            window.location.href = '../logout.php';
        }
        
        // 重置搜索条件
        function resetSearchForm() {
            document.getElementById('search-form').reset();
        }
        
        // 清除筛选条件
        function clearFilterConditions() {
            window.location.href = 'system_operation_log.php';
        }
        
        // 导出日志
        function exportLogs() {
            // 构建包含当前筛选条件的导出URL
            const searchParams = new URLSearchParams(window.location.search);
            searchParams.append('export', '1');
            window.location.href = 'system_operation_log.php?' + searchParams.toString();
        }
        
        // 事件监听
        sidebarToggle.addEventListener('click', toggleSidebar);
        sidebarBackdrop.addEventListener('click', toggleSidebar);
        userMenuButton.addEventListener('click', toggleUserMenu);
        searchToggle.addEventListener('click', toggleSearchPanel);
        resetSearch.addEventListener('click', resetSearchForm);
        exportLog.addEventListener('click', exportLogs);
        
        if (clearFilter) {
            clearFilter.addEventListener('click', clearFilterConditions);
        }
        
        // 点击页面其他地方关闭用户菜单
        document.addEventListener('click', e => {
            if (!userMenuButton.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
        });
        
        // 退出登录链接处理
        document.querySelector('a[href="../logout.php"]').addEventListener('click', showLogoutModal);
        cancelLogout.addEventListener('click', hideLogoutModal);
        confirmLogout.addEventListener('click', confirmLogoutAction);
        
        // 如果有搜索参数，默认展开搜索面板
        <?php if (!empty(array_filter($searchParams))): ?>
            searchPanel.classList.remove('hidden');
        <?php endif; ?>
        
        // 处理导出请求
        <?php if (isset($_GET['export']) && $_GET['export'] == '1'): ?>
            // 这里可以添加导出逻辑，例如生成CSV文件
            alert('日志导出功能已触发，实际项目中会生成并下载CSV文件');
        <?php endif; ?>
    </script>
	
</body>
</html>
    