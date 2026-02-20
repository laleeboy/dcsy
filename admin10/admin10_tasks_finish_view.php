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

// 检查数据库连接
if ($conn->connect_error) {
    die("数据库连接失败: " . $conn->connect_error);
}

// 获取当前管理员核心信息
$currentAdminId = $admin_info['id'];
$currentAdminName = $admin_info['adminName'] ?? '未知管理员';
$currentCampusId = isset($admin_info['campusId']) && is_numeric($admin_info['campusId']) ? intval($admin_info['campusId']) : 0;
$today = date('Y-m-d'); // 默认日期：当天

// 处理筛选参数（起止日期+搜索关键词）
$searchParams = [
    'startDate' => isset($_GET['startDate']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['startDate']) ? $_GET['startDate'] : $today,
    'endDate' => isset($_GET['endDate']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['endDate']) ? $_GET['endDate'] : $today,
    'keyword' => isset($_GET['keyword']) ? trim($_GET['keyword']) : ''
];

// 日期合法性修正：若开始日期大于结束日期，强制互换
if (strtotime($searchParams['startDate']) > strtotime($searchParams['endDate'])) {
    $tempDate = $searchParams['startDate'];
    $searchParams['startDate'] = $searchParams['endDate'];
    $searchParams['endDate'] = $tempDate;
}

// 处理分页参数
$page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? intval($_GET['page']) : 1;
$pageSize = 20; // 每页显示20条
$offset = ($page - 1) * $pageSize;

// 构建查询条件
$whereClauses = [];
$params = [];
$paramTypes = '';

// 1. 校区权限过滤：本校区（currentCampusId）+ 公共数据（campusId=1）
$whereClauses[] = "(campusId = ? OR campusId = 1)";
$params[] = $currentCampusId;
$paramTypes .= 'i';

// 2. 日期范围过滤：基于finishDatetime（包含起止日期全天）
$whereClauses[] = "DATE(finishDatetime) BETWEEN ? AND ?";
$params[] = $searchParams['startDate'];
$params[] = $searchParams['endDate'];
$paramTypes .= 'ss';

// 3. 关键词搜索：多字段模糊匹配
if (!empty($searchParams['keyword'])) {
    $whereClauses[] = "(
        adminName LIKE ? OR 
        taskDescription LIKE ? OR 
        finishRecord LIKE ? OR 
        taskType LIKE ? OR 
        remark LIKE ?
    )";
    $keywordParam = "%{$searchParams['keyword']}%";
    $params = array_merge($params, array_fill(0, 5, $keywordParam));
    $paramTypes .= str_repeat('s', 5);
}

// 组合WHERE子句
$whereSql = !empty($whereClauses) ? "WHERE " . implode(" AND ", $whereClauses) : "";

// 计算总记录数
$countSql = "SELECT COUNT(*) AS total FROM tasks_finish_view {$whereSql}";
$countStmt = $conn->prepare($countSql);
if (!$countStmt) {
    die("计数查询SQL准备失败: " . $conn->error);
}
// 绑定计数参数
if (!empty($params)) {
    $countStmt->bind_param($paramTypes, ...$params);
}
$countStmt->execute();
$countResult = $countStmt->get_result();
$countRow = $countResult->fetch_assoc();
$totalRecords = intval($countRow['total']);
$countStmt->close();

// 计算总页数
$totalPages = max(1, ceil($totalRecords / $pageSize));
// 修正当前页（防止超出总页数）
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $pageSize;
}

// 获取任务完成记录列表（按adminName拼音升序、完成时间降序）
$taskRecords = [];
if ($totalRecords > 0) {
    $listSql = "SELECT * FROM tasks_finish_view {$whereSql}
                ORDER BY 
                    CONVERT(adminName USING gbk) ASC,  -- 按管理员姓名拼音排序
                    finishDatetime DESC                -- 按完成时间倒序（最新在前）
                LIMIT ?, ?";
    
    // 追加分页参数
    $params[] = $offset;
    $params[] = $pageSize;
    $paramTypes .= 'ii';
    
    $listStmt = $conn->prepare($listSql);
    if (!$listStmt) {
        die("列表查询SQL准备失败: " . $conn->error);
    }
    // 绑定列表参数
    $listStmt->bind_param($paramTypes, ...$params);
    $listStmt->execute();
    $listResult = $listStmt->get_result();
    
    while ($row = $listResult->fetch_assoc()) {
        // 格式化日期时间显示
        $row['formatted_finishDatetime'] = !empty($row['finishDatetime']) ? date('Y-m-d H:i:s', strtotime($row['finishDatetime'])) : '-';
        $row['formatted_taskDate'] = $row['taskDate'];
        $taskType = $row['taskType'] ?? '';
        
        // 按任务类型格式化taskDate（与业务逻辑对齐）
        switch ($taskType) {
            case '每周':
                $weekMap = ['1' => '周一', '2' => '周二', '3' => '周三', '4' => '周四', '5' => '周五', '6' => '周六', '7' => '周日'];
                $row['formatted_taskDate'] = $weekMap[$row['taskDate']] ?? $row['taskDate'];
                break;
            case '每月':
                $row['formatted_taskDate'] = $row['taskDate'] . '号';
                break;
            case '每年':
                if (strlen($row['taskDate']) == 4) {
                    $month = ltrim(substr($row['taskDate'], 0, 2), '0');
                    $day = ltrim(substr($row['taskDate'], 2, 2), '0');
                    $row['formatted_taskDate'] = "{$month}月{$day}日";
                }
                break;
            case '仅一次':
                if (strlen($row['taskDate']) == 8) {
                    $row['formatted_taskDate'] = substr($row['taskDate'], 0, 4) . '-' . substr($row['taskDate'], 4, 2) . '-' . substr($row['taskDate'], 6, 2);
                }
                break;
            case '每天':
                $row['formatted_taskDate'] = '每天';
                break;
        }
        
        // 格式化任务时间
        $row['formatted_taskTime'] = !empty($row['taskTime']) ? date('H:i', strtotime($row['taskTime'])) : '-';
        
        $taskRecords[] = $row;
    }
    $listResult->free();
    $listStmt->close();
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>任务完成记录查看 - 10级管理员</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#165DFF',
                        success: '#52C41A',
                        warning: '#FAAD14',
                        danger: '#FF4D4F',
                        neutral: '#8C8C8C'
                    }
                }
            }
        }
    </script>
    <style type="text/tailwindcss">
        @layer utilities {
            .content-auto {
                content-visibility: auto;
            }
            .rank-badge {
                @apply inline-flex items-center justify-center px-2 py-1 text-xs font-bold rounded-full;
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
            .filter-item {
                @apply inline-flex items-center px-3 py-1 rounded-full text-sm bg-primary/10 text-primary;
            }
        }
    </style>
</head>
<body class="bg-gray-50 min-h-screen">
    <!-- 顶部导航 -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4 py-3 flex items-center justify-between">
            <div class="flex items-center space-x-3">
                <a href="admin10_dashboard.php" class="text-gray-600 hover:text-primary transition-colors duration-200 flex items-center">
                    <i class="fa fa-home mr-1"></i>
                    <span>返回控制台</span>
                </a>
                <span class="text-gray-400">|</span>
                <i class="fa fa-check-square-o text-primary text-2xl"></i>
                <h1 class="text-xl font-semibold text-gray-800">任务完成记录查看</h1>
            </div>
            <div class="flex items-center space-x-4">
                <div class="text-gray-600 flex items-center">
                    <i class="fa fa-user-circle-o text-lg mr-2"></i>
                    <span>管理员: <?php echo htmlspecialchars($currentAdminName); ?></span>
                    <span class="ml-2 bg-blue-100 text-blue-800 text-xs px-2 py-1 rounded">10级</span>
                </div>
            </div>
        </div>
    </header>

    <!-- 主要内容 -->
    <main class="container mx-auto px-4 pt-20 pb-24">
        <!-- 筛选搜索区域 -->
        <div class="bg-white rounded-lg p-4 mb-6 shadow-sm">
            <form id="filterForm" method="get" class="grid grid-cols-1 md:grid-cols-4 gap-4 items-end">
                <!-- 起止日期 -->
                <div class="md:col-span-1">
                    <label for="startDate" class="block text-sm font-medium text-gray-700 mb-1">开始日期</label>
                    <input type="date" id="startDate" name="startDate" value="<?php echo htmlspecialchars($searchParams['startDate']); ?>" 
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors">
                </div>
                <div class="md:col-span-1">
                    <label for="endDate" class="block text-sm font-medium text-gray-700 mb-1">结束日期</label>
                    <input type="date" id="endDate" name="endDate" value="<?php echo htmlspecialchars($searchParams['endDate']); ?>" 
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors">
                </div>
                <!-- 关键词搜索 -->
                <div class="md:col-span-1">
                    <label for="keyword" class="block text-sm font-medium text-gray-700 mb-1">搜索关键词</label>
                    <input type="text" id="keyword" name="keyword" placeholder="管理员/任务描述/完成记录..." 
                           value="<?php echo htmlspecialchars($searchParams['keyword']); ?>"
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors">
                </div>
                <!-- 操作按钮 -->
                <div class="md:col-span-1 flex gap-3">
                    <button type="submit" class="bg-primary text-white px-4 py-2 rounded transition-colors hover:bg-primary/90 flex-1 flex items-center justify-center">
                        <i class="fa fa-search mr-2"></i>查询
                    </button>
                    <a href="admin10_tasks_finish_view.php" class="bg-gray-200 text-gray-800 px-4 py-2 rounded transition-colors hover:bg-gray-300 flex-1 flex items-center justify-center">
                        <i class="fa fa-refresh mr-2"></i>重置
                    </a>
                </div>
            </form>
        </div>

        <!-- 筛选条件展示 -->
        <div class="mb-4 flex flex-wrap gap-2">
            <span class="filter-item">
                日期范围：<?php echo htmlspecialchars($searchParams['startDate']); ?> 至 <?php echo htmlspecialchars($searchParams['endDate']); ?>
            </span>
            <?php if (!empty($searchParams['keyword'])): ?>
                <span class="filter-item">
                    搜索关键词：<?php echo htmlspecialchars($searchParams['keyword']); ?>
                    <button class="ml-1 text-primary hover:text-primary/80" onclick="removeKeyword()">
                        <i class="fa fa-times-circle"></i>
                    </button>
                </span>
            <?php endif; ?>
            <span class="inline-flex items-center px-3 py-1 rounded-full text-sm bg-gray-100 text-gray-700 ml-auto">
                共 <?php echo $totalRecords; ?> 条记录 | 第 <?php echo $page; ?>/<?php echo $totalPages; ?> 页
            </span>
        </div>

        <!-- 数据表格 -->
        <div class="bg-white rounded-lg shadow-sm overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">ID</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">任务分配ID</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">管理员</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">管理员类型</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">任务类型</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">任务描述</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">任务日期</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">任务时间</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">任务等级</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">完成时间</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">完成记录</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">备注</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($taskRecords)): ?>
                            <tr>
                                <td colspan="12" class="px-6 py-12 text-center text-gray-500">
                                    <i class="fa fa-folder-open-o text-3xl mb-3"></i>
                                    <p class="mb-1">暂无符合条件的任务完成记录</p>
                                    <p class="text-sm text-gray-400">当前查询范围：<?php echo htmlspecialchars($searchParams['startDate']); ?> 至 <?php echo htmlspecialchars($searchParams['endDate']); ?></p>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($taskRecords as $record): ?>
                                <tr class="hover:bg-gray-50 transition-colors duration-150">
                                    <!-- ID -->
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                        <?php echo $record['Id']; ?>
                                    </td>
                                    <!-- 任务分配ID -->
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                        <?php echo $record['taskAssignmentId']; ?>
                                    </td>
                                    <!-- 管理员 -->
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                        <?php echo htmlspecialchars($record['adminName'] ?? '-'); ?>
                                    </td>
                                    <!-- 管理员类型 -->
                                    <td class="px-6 py-4 whitespace-nowrap text-sm">
                                        <span class="px-2 py-1 text-xs rounded-full bg-gray-100 text-gray-800">
                                            <?php echo $record['adminType'] ?? '-'; ?>级
                                        </span>
                                    </td>
                                    <!-- 任务类型 -->
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                        <?php echo htmlspecialchars($record['taskType'] ?? '-'); ?>
                                    </td>
                                    <!-- 任务描述 -->
                                    <td class="px-6 py-4 text-sm text-gray-500 max-w-xs">
                                        <?php echo htmlspecialchars($record['taskDescription'] ?? '-'); ?>
                                    </td>
                                    <!-- 任务日期 -->
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                        <?php echo htmlspecialchars($record['formatted_taskDate']); ?>
                                    </td>
                                    <!-- 任务时间 -->
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                        <?php echo htmlspecialchars($record['formatted_taskTime']); ?>
                                    </td>
                                    <!-- 任务等级 -->
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <?php 
                                        $rank = $record['taskRank'] ?? 0;
                                        // 替换PHP 8.0+的match表达式为兼容的if-elseif-else
                                        if ($rank >= 5) {
                                            $rankClass = 'bg-danger text-white';
                                        } elseif ($rank >= 3) {
                                            $rankClass = 'bg-warning text-white';
                                        } elseif ($rank >= 1) {
                                            $rankClass = 'bg-success text-white';
                                        } else {
                                            $rankClass = 'bg-gray-100 text-gray-800';
                                        }
                                        ?>
                                        <span class="rank-badge <?php echo $rankClass; ?>"><?php echo $rank; ?></span>
                                    </td>
                                    <!-- 完成时间 -->
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600">
                                        <?php echo htmlspecialchars($record['formatted_finishDatetime']); ?>
                                    </td>
                                    <!-- 完成记录 -->
                                    <td class="px-6 py-4 text-sm text-gray-500 max-w-xs">
                                        <?php echo htmlspecialchars($record['finishRecord'] ?? '-'); ?>
                                    </td>
                                    <!-- 备注 -->
                                    <td class="px-6 py-4 text-sm text-gray-500 max-w-xs">
                                        <?php echo htmlspecialchars($record['remark'] ?? '-'); ?>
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
        <div class="mt-6 flex justify-center">
            <nav aria-label="分页导航">
                <ul class="inline-flex items-center">
                    <!-- 上一页 -->
                    <li class="page-item">
                        <a href="<?php 
                            $urlParams = new URLSearchParams();
                            $urlParams.append('page', $page - 1);
                            $urlParams.append('startDate', $searchParams['startDate']);
                            $urlParams.append('endDate', $searchParams['endDate']);
                            if ($searchParams['keyword']) $urlParams.append('keyword', $searchParams['keyword']);
                            echo 'admin10_tasks_finish_view.php?' . $urlParams.toString();
                        ?>" 
                           class="page-link <?php echo $page == 1 ? 'opacity-50 cursor-not-allowed' : ''; ?>" 
                           <?php echo $page == 1 ? 'onclick="return false;"' : ''; ?>>
                            <i class="fa fa-chevron-left"></i>
                        </a>
                    </li>
                    
                    <!-- 页码范围 -->
                    <?php 
                    $startPage = max(1, $page - 2);
                    $endPage = min($totalPages, $page + 2);
                    
                    // 首页省略号
                    if ($startPage > 1) {
                        $urlParams = new URLSearchParams();
                        $urlParams.append('page', 1);
                        $urlParams.append('startDate', $searchParams['startDate']);
                        $urlParams.append('endDate', $searchParams['endDate']);
                        if ($searchParams['keyword']) $urlParams.append('keyword', $searchParams['keyword']);
                        echo '<li class="page-item"><a href="admin10_tasks_finish_view.php?' . $urlParams.toString() . '" class="page-link ' . ($page == 1 ? 'active' : '') . '">1</a></li>';
                        if ($startPage > 2) {
                            echo '<li class="page-item"><span class="page-link">...</span></li>';
                        }
                    }
                    
                    // 中间页码
                    for ($i = $startPage; $i <= $endPage; $i++) {
                        $urlParams = new URLSearchParams();
                        $urlParams.append('page', $i);
                        $urlParams.append('startDate', $searchParams['startDate']);
                        $urlParams.append('endDate', $searchParams['endDate']);
                        if ($searchParams['keyword']) $urlParams.append('keyword', $searchParams['keyword']);
                        echo '<li class="page-item"><a href="admin10_tasks_finish_view.php?' . $urlParams.toString() . '" class="page-link ' . ($page == $i ? 'active' : '') . '">' . $i . '</a></li>';
                    }
                    
                    // 尾页省略号
                    if ($endPage < $totalPages) {
                        if ($endPage < $totalPages - 1) {
                            echo '<li class="page-item"><span class="page-link">...</span></li>';
                        }
                        $urlParams = new URLSearchParams();
                        $urlParams.append('page', $totalPages);
                        $urlParams.append('startDate', $searchParams['startDate']);
                        $urlParams.append('endDate', $searchParams['endDate']);
                        if ($searchParams['keyword']) $urlParams.append('keyword', $searchParams['keyword']);
                        echo '<li class="page-item"><a href="admin10_tasks_finish_view.php?' . $urlParams.toString() . '" class="page-link ' . ($page == $totalPages ? 'active' : '') . '">' . $totalPages . '</a></li>';
                    }
                    ?>
                    
                    <!-- 下一页 -->
                    <li class="page-item">
                        <a href="<?php 
                            $urlParams = new URLSearchParams();
                            $urlParams.append('page', $page + 1);
                            $urlParams.append('startDate', $searchParams['startDate']);
                            $urlParams.append('endDate', $searchParams['endDate']);
                            if ($searchParams['keyword']) $urlParams.append('keyword', $searchParams['keyword']);
                            echo 'admin10_tasks_finish_view.php?' . $urlParams.toString();
                        ?>" 
                           class="page-link <?php echo $page == $totalPages ? 'opacity-50 cursor-not-allowed' : ''; ?>" 
                           <?php echo $page == $totalPages ? 'onclick="return false;"' : ''; ?>>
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

    <!-- 工具函数与事件绑定 -->
    <script>
        // 移除关键词搜索
        function removeKeyword() {
            const startDate = '<?php echo htmlspecialchars($searchParams['startDate']); ?>';
            const endDate = '<?php echo htmlspecialchars($searchParams['endDate']); ?>';
            window.location.href = `admin10_tasks_finish_view.php?startDate=${startDate}&endDate=${endDate}`;
        }

        // 日期选择器联动：开始日期不能大于结束日期
        const startDateEl = document.getElementById('startDate');
        const endDateEl = document.getElementById('endDate');
        
        startDateEl.addEventListener('change', function() {
            if (this.value > endDateEl.value) {
                endDateEl.value = this.value;
            }
            endDateEl.min = this.value;
        });
        
        endDateEl.addEventListener('change', function() {
            if (this.value < startDateEl.value) {
                startDateEl.value = this.value;
            }
            startDateEl.max = this.value;
        });

        // 初始化日期限制
        startDateEl.max = endDateEl.value;
        endDateEl.min = startDateEl.value;
    </script>
</body>
</html>