<?php
session_start();

// 权限验证 - 只有0级管理员可以访问
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

$adminInfo = $_SESSION['admin_info'];

if ($adminInfo['adminType'] != 0) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../login.php';</script>";
    exit();
}

// 引入数据库连接文件（使用mysqli连接）
include '../db_connection.php';

// 初始化变量
$totalAdmins = 0;
$level0Count = 0;    // 超级管理员
$level1Count = 0;    // 1级管理员
$level2Count = 0;    // 校区负责人
$level10Count = 0;   // 伴学师
$level11Count = 0;   // 咨询师
$totalCampuses = 0;  // 总校区数
$loginLogs = [];     // 当前管理员的登录明细
$recentOperations = []; // 最近操作记录（从数据库读取）
$totalOperationCount = 0; // 操作记录总数

// -------------------------- 1. 查询管理员统计数据 --------------------------
// 0级管理员（超级管理员）
$sqlLevel0 = "SELECT COUNT(*) AS count FROM admin_info WHERE adminType = 0 AND isHide = false";
$resultLevel0 = $conn->query($sqlLevel0);
if ($resultLevel0 && $row0 = $resultLevel0->fetch_assoc()) {
    $level0Count = (int)$row0['count'];
}

// 1级管理员
$sqlLevel1 = "SELECT COUNT(*) AS count FROM admin_info WHERE adminType = 1 AND isHide = false";
$resultLevel1 = $conn->query($sqlLevel1);
if ($resultLevel1 && $row1 = $resultLevel1->fetch_assoc()) {
    $level1Count = (int)$row1['count'];
}

// 2级管理员（校区负责人）
$sqlLevel2 = "SELECT COUNT(*) AS count FROM admin_info WHERE adminType = 2 AND isHide = false";
$resultLevel2 = $conn->query($sqlLevel2);
if ($resultLevel2 && $row2 = $resultLevel2->fetch_assoc()) {
    $level2Count = (int)$row2['count'];
}

// 10级（伴学师）
$sqlLevel10 = "SELECT COUNT(*) AS count FROM admin_info WHERE adminType = 10 AND isHide = false";
$resultLevel10 = $conn->query($sqlLevel10);
if ($resultLevel10 && $row10 = $resultLevel10->fetch_assoc()) {
    $level10Count = (int)$row10['count'];
}

// 11级（咨询师）
$sqlLevel11 = "SELECT COUNT(*) AS count FROM admin_info WHERE adminType = 11 AND isHide = false";
$resultLevel11 = $conn->query($sqlLevel11);
if ($resultLevel11 && $row11 = $resultLevel11->fetch_assoc()) {
    $level11Count = (int)$row11['count'];
}

// 计算总管理员数
$totalAdmins = $level0Count + $level1Count + $level2Count + $level10Count + $level11Count;

// -------------------------- 2. 查询总校区数 --------------------------
$sqlCampuses = "SELECT COUNT(*) AS count FROM campus_info WHERE isHide = false";
$resultCampuses = $conn->query($sqlCampuses);
if ($resultCampuses && $rowCampus = $resultCampuses->fetch_assoc()) {
    $totalCampuses = (int)$rowCampus['count'];
}

// -------------------------- 3. 查询当前管理员的登录明细 --------------------------
$currentAdminId = $adminInfo['id'];
$sqlLoginLogs = "SELECT login_time, login_ip, user_agent, login_status 
                 FROM admin_login_log 
                 WHERE admin_id = ? 
                 ORDER BY login_time DESC 
                 LIMIT 5";

$stmt = $conn->prepare($sqlLoginLogs);
$stmt->bind_param("i", $currentAdminId);
$stmt->execute();
$resultLogs = $stmt->get_result();

while ($rowLog = $resultLogs->fetch_assoc()) {
    $rowLog['login_status_text'] = $rowLog['login_status'] == 1 ? '<span class="text-success">成功</span>' : '<span class="text-danger">失败</span>';
    $rowLog['short_user_agent'] = mb_strlen($rowLog['user_agent']) > 50 
        ? mb_substr($rowLog['user_agent'], 0, 50) . '...' 
        : $rowLog['user_agent'];
    $loginLogs[] = $rowLog;
}
$stmt->close(); // 先关闭登录日志的stmt

// -------------------------- 4. 新增：从system_operation_log查询最近操作记录 --------------------------
// 4.1 先查询操作记录总数（用于分页显示）
$sqlTotalOps = "SELECT COUNT(*) AS total FROM system_operation_log";
$resultTotalOps = $conn->query($sqlTotalOps);
if ($resultTotalOps && $rowTotal = $resultTotalOps->fetch_assoc()) {
    $totalOperationCount = (int)$rowTotal['total'];
}

// 4.2 查询最近3条操作记录（保持原页面显示数量），按操作时间降序
$sqlRecentOps = "SELECT operation_time, operation_type, operation_content, operation_status 
                 FROM system_operation_log 
                 ORDER BY operation_time DESC 
                 LIMIT 3";

// 使用预处理语句避免SQL注入（即使无参数，也保持规范）
$stmtOps = $conn->prepare($sqlRecentOps);
$stmtOps->execute();
$resultOps = $stmtOps->get_result();

while ($rowOp = $resultOps->fetch_assoc()) {
    // 转换状态为中文（1=成功，0=失败）
    $rowOp['status_text'] = $rowOp['operation_status'] == 1 ? '成功' : '失败';
    $recentOperations[] = $rowOp;
}
$stmtOps->close(); // 关闭操作记录的stmt

// 关闭数据库连接（所有查询完成后关闭）
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>0级管理员控制台</title>
    <script src="https://cdn.tailwindcss.com"></script>
    
    <!-- 精简Tailwind主题配置（仅保留必要颜色） -->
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
            .log-item-hover {
                @apply hover:bg-gray-50 transition-colors;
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
                        <!-- 菜单图标 -->
                        <svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24">
                            <path d="M3 18h18v-2H3v2zm0-5h18v-2H3v2zm0-7v2h18V6H3z"/>
                        </svg>
                    </button>
                    <div class="flex items-center">
                        <!-- 齿轮图标 -->
                        <svg class="w-6 h-6 text-primary mr-2" fill="currentColor" viewBox="0 0 24 24">
                            <path d="M11 4h1v2h-1V4zm0 10h1v6h-1v-6zm2-6h1v2h-1V8zm2 6h1v6h-1v-6zm2-8v2h1V6h-1zm0 4h1v2h-1v-2zm-8 8h1v2H9v-2zm-6 0h1v2H3v-2zm0-4h1v2H3v-2zm0-4h1v2H3V8zm0-4h1v2H3V4zm4 4h1v2H7V8zm0-4h1v2H7V4zm10 12h1v2h-1v-2zm-2-4h1v2h-1v-2zm2-4h1v2h-1V8zm2-4h1v2h-1V4z"/>
                        </svg>
                        <h1 class="text-xl font-bold text-gray-800 hidden sm:block">校区管理系统</h1>
                    </div>
                </div>
                
                <!-- 右侧管理员信息和操作 -->
                <div class="flex items-center space-x-4">
                    <div class="relative">
                        <button id="user-menu-button" class="flex items-center space-x-2 focus:outline-none">
                            <img src="https://picsum.photos/id/1005/40/40" alt="管理员头像" class="w-8 h-8 rounded-full object-cover border-2 border-primary/20">
                            <div class="hidden md:block text-left">
                                <p class="text-sm font-medium"><?php echo htmlspecialchars($adminInfo['adminName'] ?? '0级管理员'); ?></p>
                                <p class="text-xs text-gray-500"><?php echo htmlspecialchars($adminInfo['loginName']); ?></p>
                            </div>
                            <!-- 下拉箭头 -->
                            <svg class="w-4 h-4 text-gray-500" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M7 10l5 5 5-5z"/>
                            </svg>
                        </button>
                        
                        <!-- 用户下拉菜单 -->
                        <div id="user-menu" class="hidden absolute right-0 mt-2 w-48 bg-white rounded-md shadow-lg py-1 z-50">
                            <a href="#" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                <!-- 用户图标 -->
                                <svg class="w-5 h-5 mr-2" fill="currentColor" viewBox="0 0 24 24">
                                    <path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0-6c1.1 0 2 .9 2 2s-.9 2-2 2-2-.9-2-2 .9-2 2-2zm0 7c-2.67 0-8 1.34-8 4v3h16v-3c0-2.66-5.33-4-8-4zm6 5H6v-.99c.2-.72 3.3-2.01 7-2.01s6.8 1.29 7 2v1z"/>
                                </svg>
                                个人资料
                            </a>
                            <a href="#" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                <!-- 设置图标 -->
                                <svg class="w-5 h-5 mr-2" fill="currentColor" viewBox="0 0 24 24">
                                    <path d="M12 15c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0-6c1.1 0 2 .9 2 2s-.9 2-2 2-2-.9-2-2 .9-2 2-2zm0-7c-1.1 0-2 .9-2 2v9c0 1.1.9 2 2 2h6c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2h-6zm2 9H8V4h6v10z"/>
                                </svg>
                                系统设置
                            </a>
                            <div class="border-t border-gray-100 my-1"></div>
                            <a href="../logout.php" class="block px-4 py-2 text-sm text-danger hover:bg-gray-100">
                                <!-- 退出图标 -->
                                <svg class="w-5 h-5 mr-2" fill="currentColor" viewBox="0 0 24 24">
                                    <path d="M14.08 9.02l.92.92L5.92 19H4v-2h1.92l9.06-9.06zm-.61-1.6L2 16v2h1.92l7.5-7.5-1.03-1.03zM22 3h-8v6h8V3z"/>
                                </svg>
                                退出登录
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
                            <p class="text-sm mt-1"><span class="text-gray-500">权限等级:</span> <span class="font-medium text-primary">0级 (超级管理员)</span></p>
                        </div>
                    </div>
                    
                    <nav class="space-y-1">
                        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider px-3 mb-2">主菜单</p>
                        
                        <a href="#" class="sidebar-item-active group flex items-center px-3 py-3 text-sm font-medium rounded-md">
                            <!-- 仪表盘图标 -->
                            <svg class="w-5 h-5 mr-3 text-primary" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 18a8 8 0 1 1 0-16 8 8 0 0 1 0 16zm-1-10v4h2v-4h-2zm0-6v2h2V4h-2zm0 12v2h2v-2h-2z"/>
                            </svg>
                            <span>控制台首页</span>
                        </a>
                        
                        <a href="admin_management.php" class="text-gray-700 hover:bg-gray-100 group flex items-center px-3 py-3 text-sm font-medium rounded-md transition-colors">
                            <!-- 用户管理图标 -->
                            <svg class="w-5 h-5 mr-3 text-gray-500 group-hover:text-primary transition-colors" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2zm4-6h-2v-4h-4v4H7v-6h4V6h4v2h4v6z"/>
                            </svg>
                            <span>管理员管理</span>
                        </a>
                        
                        <a href="campus_management.php" class="text-gray-700 hover:bg-gray-100 group flex items-center px-3 py-3 text-sm font-medium rounded-md transition-colors">
                            <!-- 校区管理图标 -->
                            <svg class="w-5 h-5 mr-3 text-gray-500 group-hover:text-primary transition-colors" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm-1 6h2v2h-2V7zm0-4h2v2h-2V3z"/>
                            </svg>
                            <span>校区管理</span>
                        </a>
                        
                        <div class="border-t border-gray-200 my-4"></div>
                        
                        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider px-3 mb-2">系统</p>
                        
                        <a href="system_operation_log.php" class="text-gray-700 hover:bg-gray-100 group flex items-center px-3 py-3 text-sm font-medium rounded-md transition-colors">
                            <!-- 日志图标 -->
                            <svg class="w-5 h-5 mr-3 text-gray-500 group-hover:text-primary transition-colors" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M19 2h-4.18C14.4 1.84 14.15 1 13.81 1h-2.4c-.34 0-.59.84-.59 1H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm0 16H5V8h14v10zm-2-7c1.66 0 3-1.34 3-3s-1.34-3-3-3-3 1.34-3 3 1.34 3 3 3zm-3-4c.55 0 1 .45 1 1s-.45 1-1 1-1-.45-1-1 .45-1 1-1z"/>
                            </svg>
                            <span>操作日志</span>
                        </a>
                        
                        <a href="../help_center.php" class="text-gray-700 hover:bg-gray-100 group flex items-center px-3 py-3 text-sm font-medium rounded-md transition-colors">
                            <!-- 帮助图标 -->
                            <svg class="w-5 h-5 mr-3 text-gray-500 group-hover:text-primary transition-colors" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm2.07-7.75l-.9.92c-.55.55-1.39.16-1.39-.57V9c0-.73.84-1.39 1.39-1.39.29 0 .57.11.78.32l1.45 1.45c.21.21.32.49.32.78 0 .63-.44 1.12-.99 1.3l-.9.92z"/>
                            </svg>
                            <span>帮助中心</span>
                        </a>
                    </nav>
                </div>
                
                <!-- 侧边栏底部 -->
                <div class="border-t border-gray-200 p-4">
                    <div class="flex items-center">
                        <div class="flex-shrink-0">
                            <!-- 信息图标 -->
                            <svg class="w-5 h-5 text-primary" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/>
                            </svg>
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
            <!-- 页面标题 -->
            <div class="mb-6">
                <h2 class="text-[clamp(1.5rem,3vw,2rem)] font-bold text-gray-800">0级管理员控制台</h2>
                <p class="text-gray-500 mt-1">欢迎回来，<?php echo htmlspecialchars($adminInfo['adminName'] ?? '管理员'); ?>，您可以在这里管理所有管理员和校区信息</p>
            </div>
            
            <!-- 统计卡片 -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
                <?php
                $stats = [
                    'total_admins' => $totalAdmins,
                    'level0_admins' => $level0Count,
                    'level1_admins' => $level1Count,
                    'level2_admins' => $level2Count,
                    'level10_admins' => $level10Count,
                    'level11_admins' => $level11Count,
                    'total_campuses' => $totalCampuses
                ];
                ?>
                <!-- 管理员统计卡片 -->
                <div class="bg-white rounded-lg shadow-sm p-5 border border-gray-200 card-hover">
                    <div class="flex items-center">
                        <div class="p-3 rounded-full bg-primary/10 text-primary">
                            <!-- 用户统计图标 -->
                            <svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2zm4-6h-2v-4h-4v4H7v-6h4V6h4v2h4v6z"/>
                            </svg>
                        </div>
                        <div class="ml-4">
                            <p class="text-sm text-gray-500">总管理员数</p>
                            <h3 class="text-2xl font-bold text-gray-800 mt-1"><?php echo $stats['total_admins']; ?></h3>
                            
                            <!-- 管理员级别明细 -->
                            <div class="mt-2 space-y-1 text-sm">
                                <div class="flex justify-between">
                                    <span class="text-gray-600">超级管理员 (0级):</span>
                                    <span class="font-medium"><?php echo $stats['level0_admins']; ?></span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-600">1级管理员:</span>
                                    <span class="font-medium"><?php echo $stats['level1_admins']; ?></span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-600">校区负责人 (2级):</span>
                                    <span class="font-medium"><?php echo $stats['level2_admins']; ?></span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-600">伴学师 (10级):</span>
                                    <span class="font-medium"><?php echo $stats['level10_admins']; ?></span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-600">咨询师 (11级):</span>
                                    <span class="font-medium"><?php echo $stats['level11_admins']; ?></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- 校区统计卡片 -->
                <div class="bg-white rounded-lg shadow-sm p-5 border border-gray-200 card-hover">
                    <div class="flex items-center">
                        <div class="p-3 rounded-full bg-secondary/10 text-secondary">
                            <!-- 校区统计图标 -->
                            <svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm-1 6h2v2h-2V7zm0-4h2v2h-2V3z"/>
                            </svg>
                        </div>
                        <div class="ml-4">
                            <p class="text-sm text-gray-500">总校区数</p>
                            <h3 class="text-2xl font-bold text-gray-800 mt-1"><?php echo $stats['total_campuses']; ?></h3>
                        </div>
                    </div>
                </div>
                
                <!-- 登录明细卡片 -->
                <div class="bg-white rounded-lg shadow-sm p-5 border border-gray-200 card-hover">
                    <div class="flex items-center mb-3">
                        <div class="p-3 rounded-full bg-accent/10 text-accent">
                            <!-- 登录统计图标 -->
                            <svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M19 2h-4.18C14.4 1.84 14.15 1 13.81 1h-2.4c-.34 0-.59.84-.59 1H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm0 16H5V8h14v10zm-2-7c1.66 0 3-1.34 3-3s-1.34-3-3-3-3 1.34-3 3 1.34 3 3 3zm-3-4c.55 0 1 .45 1 1s-.45 1-1 1-1-.45-1-1 .45-1 1-1z"/>
                            </svg>
                        </div>
                        <div class="ml-4">
                            <p class="text-sm text-gray-500">最近登录明细</p>
                            <p class="text-xs text-gray-400">显示最近5条记录</p>
                        </div>
                    </div>
                    
                    <!-- 登录明细列表 -->
                    <div class="mt-2 max-h-48 overflow-y-auto pr-1 text-sm">
                        <?php if (empty($loginLogs)): ?>
                            <!-- 无记录时显示 -->
                            <div class="text-center text-gray-500 py-4">
                                <p>暂无登录记录</p>
                            </div>
                        <?php else: ?>
                            <!-- 循环展示登录明细 -->
                            <?php foreach ($loginLogs as $log): ?>
                                <div class="border-b border-gray-100 pb-2 mb-2 log-item-hover px-1">
                                    <div class="flex justify-between items-center">
                                        <p class="font-medium"><?php echo $log['login_time']; ?></p>
                                        <?php echo $log['login_status_text']; ?>
                                    </div>
                                    <p class="text-gray-600 mt-1">IP: <?php echo $log['login_ip']; ?></p>
                                    <p class="text-gray-500 text-xs mt-0.5">设备: <?php echo $log['short_user_agent']; ?></p>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            
            <!-- 管理模块入口 -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
                <!-- 管理员管理模块 -->
                <a href="admin_management.php" class="block">
                    <div class="bg-gradient-to-br from-primary to-primary/80 rounded-xl shadow-md overflow-hidden card-hover h-full">
                        <div class="p-6 text-white">
                            <div class="flex justify-between items-start">
                                <div>
                                    <h3 class="text-xl font-bold mb-2">管理员管理</h3>
                                    <p class="text-white/80 text-sm">管理所有级别的管理员账号，包括添加、编辑、删除和权限分配</p>
                                    <div class="mt-4 inline-flex items-center text-sm font-medium bg-white/20 px-3 py-1.5 rounded-full hover:bg-white/30 transition-colors">
                                        <span>进入管理</span>
                                        <!-- 箭头图标 -->
                                        <svg class="w-4 h-4 ml-2" fill="currentColor" viewBox="0 0 24 24">
                                            <path d="M14.08 9.02l.92.92L5.92 19H4v-2h1.92l9.06-9.06zm-.61-1.6L2 16v2h1.92l7.5-7.5-1.03-1.03zM22 3h-8v6h8V3z"/>
                                        </svg>
                                    </div>
                                </div>
                                <div class="bg-white/20 p-4 rounded-lg">
                                    <!-- 管理员图标 -->
                                    <svg class="w-8 h-8 text-white" fill="currentColor" viewBox="0 0 24 24">
                                        <path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0-6c1.1 0 2 .9 2 2s-.9 2-2 2-2-.9-2-2 .9-2 2-2zm0 7c-2.67 0-8 1.34-8 4v3h16v-3c0-2.66-5.33-4-8-4zm6 5H6v-.99c.2-.72 3.3-2.01 7-2.01s6.8 1.29 7 2v1z"/>
                                    </svg>
                                </div>
                            </div>
                        </div>
                    </div>
                </a>
                
                <!-- 校区管理模块 -->
                <a href="campus_management.php" class="block">
                    <div class="bg-gradient-to-br from-secondary to-secondary/80 rounded-xl shadow-md overflow-hidden card-hover h-full">
                        <div class="p-6 text-white">
                            <div class="flex justify-between items-start">
                                <div>
                                    <h3 class="text-xl font-bold mb-2">校区管理</h3>
                                    <p class="text-white/80 text-sm">管理所有校区信息，包括添加新校区、编辑校区资料和查看校区详情</p>
                                    <div class="mt-4 inline-flex items-center text-sm font-medium bg-white/20 px-3 py-1.5 rounded-full hover:bg-white/30 transition-colors">
                                        <span>进入管理</span>
                                        <!-- 箭头图标 -->
                                        <svg class="w-4 h-4 ml-2" fill="currentColor" viewBox="0 0 24 24">
                                            <path d="M14.08 9.02l.92.92L5.92 19H4v-2h1.92l9.06-9.06zm-.61-1.6L2 16v2h1.92l7.5-7.5-1.03-1.03zM22 3h-8v6h8V3z"/>
                                        </svg>
                                    </div>
                                </div>
                                <div class="bg-white/20 p-4 rounded-lg">
                                    <!-- 校区图标 -->
                                    <svg class="w-8 h-8 text-white" fill="currentColor" viewBox="0 0 24 24">
                                        <path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm-1 6h2v2h-2V7zm0-4h2v2h-2V3z"/>
                                    </svg>
                                </div>
                            </div>
                        </div>
                    </div>
                </a>
            </div>
            
            <!-- 最近操作记录（从数据库读取） -->
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 mb-6">
                <div class="p-5 border-b border-gray-200">
                    <h3 class="font-bold text-lg text-gray-800">最近操作记录</h3>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作时间</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作类型</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作内容</th>
                                <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">状态</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php if (empty($recentOperations)): ?>
                                <!-- 无操作记录时显示 -->
                                <tr>
                                    <td colspan="4" class="px-6 py-8 text-center text-gray-500">
                                        暂无操作记录
                                    </td>
                                </tr>
                            <?php else: ?>
                                <!-- 循环输出数据库中的最近操作记录 -->
                                <?php foreach ($recentOperations as $op): ?>
                                    <?php
                                    // 匹配操作类型对应的样式（与原静态逻辑一致）
                                    $typeClass = 'bg-blue-100 text-blue-800';
                                    if ($op['operation_type'] == '编辑') {
                                        $typeClass = 'bg-yellow-100 text-yellow-800';
                                    } elseif ($op['operation_type'] == '删除') {
                                        $typeClass = 'bg-red-100 text-red-800';
                                    } elseif ($op['operation_type'] == '登录' || $op['operation_type'] == '退出') {
                                        $typeClass = 'bg-purple-100 text-purple-800';
                                    }
                                    ?>
                                    <tr>
                                        <!-- 操作时间（格式化显示，保留原页面格式） -->
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                            <?php echo date('Y-m-d H:i', strtotime($op['operation_time'])); ?>
                                        </td>
                                        <!-- 操作类型 -->
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full <?php echo $typeClass; ?>">
                                                <?php echo htmlspecialchars($op['operation_type']); ?>
                                            </span>
                                        </td>
                                        <!-- 操作内容 -->
                                        <td class="px-6 py-4 text-sm text-gray-800">
                                            <?php echo htmlspecialchars($op['operation_content']); ?>
                                        </td>
                                        <!-- 操作状态 -->
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full 
                                                <?php echo $op['status_text'] == '成功' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'; ?>">
                                                <?php echo $op['status_text']; ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <!-- 分页信息（使用数据库查询的总记录数） -->
                <div class="px-5 py-3 bg-gray-50 border-t border-gray-200 flex items-center justify-between">
                    <p class="text-sm text-gray-500">
                        显示 <?php echo count($recentOperations); ?> 条，共 <?php echo $totalOperationCount; ?> 条记录
                    </p>
                    <a href="system_operation_log.php" class="text-sm text-primary hover:text-primary/80">查看全部</a>
                </div>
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
        
        function toggleSidebar() {
            sidebar.classList.toggle('-translate-x-full');
            sidebarBackdrop.classList.toggle('hidden');
            document.body.classList.toggle('overflow-hidden');
        }
        
        function toggleUserMenu() {
            userMenu.classList.toggle('hidden');
        }
        
        function showLogoutModal(e) {
            e.preventDefault();
            logoutModal.classList.remove('hidden');
            logoutModal.classList.add('flex');
            userMenu.classList.add('hidden');
        }
        
        function hideLogoutModal() {
            logoutModal.classList.add('hidden');
            logoutModal.classList.remove('flex');
        }
        
        function confirmLogoutAction() {
            window.location.href = 'logout.php';
        }
        
        sidebarToggle.addEventListener('click', toggleSidebar);
        sidebarBackdrop.addEventListener('click', toggleSidebar);
        userMenuButton.addEventListener('click', toggleUserMenu);
        document.addEventListener('click', e => {
            if (!userMenuButton.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
        });
        document.querySelector('a[href="logout.php"]').addEventListener('click', showLogoutModal);
        cancelLogout.addEventListener('click', hideLogoutModal);
        confirmLogout.addEventListener('click', confirmLogoutAction);
        
        // 页面加载动画
        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('.card-hover').forEach(card => {
                card.style.opacity = '1';
                card.style.transform = 'translateY(0)';
            });
        });
    </script>
</body>
</html>