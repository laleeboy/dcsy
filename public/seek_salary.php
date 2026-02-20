<?php
session_start();

// 权限验证-未登录跳转登录页
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

// 获取管理员信息
$admin_info = $_SESSION['admin_info'];
$currentAdminType = $admin_info['adminType']; // 当前管理员级别
$currentAdminId = $admin_info['id']; // 当前管理员ID
$currentCampusId = $admin_info['campusId']; // 当前校区ID

// 验证权限（仅10级及以上可访问）
if ($currentAdminType < 10) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}

// 引入数据库连接
include '../db_connection.php';

/**
 * 获取默认日期范围（上个月1号至月底）
 * @return array 包含start和end的日期数组
 */
function getDefaultDateRange() {
    $lastMonth = strtotime('-1 month');
    return [
        'start' => date('Y-m-01', $lastMonth),
        'end' => date('Y-m-t', $lastMonth)
    ];
}

/**
 * 验证日期范围合法性
 * @param string $startDate 开始日期
 * @param string $endDate 结束日期
 * @return string 错误信息（空表示无错误）
 */
function validateDateRange($startDate, $endDate) {
    if (strtotime($startDate) === false || strtotime($endDate) === false) {
        return "日期格式错误，请使用「年-月-日」格式";
    }
    if (strtotime($startDate) > strtotime($endDate)) {
        return "开始日期不能晚于结束日期";
    }
    if (strtotime($endDate) > strtotime(date('Y-m-d'))) {
        return "结束日期不能超过当前日期";
    }
    return "";
}

/**
 * 获取有权限查看的员工列表
 * @param mysqli $conn 数据库连接
 * @return array 员工列表（id => 姓名）
 */
function getEmployees($conn) {
    global $currentAdminType, $currentAdminId, $currentCampusId;
    $employees = [];
    
    if ($currentAdminType == 10) {
        // 10级管理员：本校区所有未隐藏员工
        $sql = "SELECT id, adminName FROM admin_info WHERE campusId = ? AND isHide = FALSE ORDER BY adminName";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $currentCampusId);
    } else {
        // 10级以上：仅自己
        $sql = "SELECT id, adminName FROM admin_info WHERE id = ? AND isHide = FALSE";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $currentAdminId);
    }
    
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $employees[$row['id']] = $row['adminName'];
    }
    $stmt->close();
    return $employees;
}

/**
 * 计算单个员工的工资明细
 * @param mysqli $conn 数据库连接
 * @param int $adminId 员工ID
 * @param string $startDate 开始日期（Y-m-d）
 * @param string $endDate 结束日期（Y-m-d）
 * @param string $endDateTime 结束日期+时间（Y-m-d 23:59:59）
 * @return array 工资明细
 */
function calculateSalary($conn, $adminId, $startDate, $endDate, $endDateTime) {
    global $currentCampusId;
    $salary = [
        'base' => 0.00,         // 基本工资
        'lesson' => 0.00,       // 课时费
        'trans' => 0.00,        // 接送费
        'reimbursement' => 0.00,// 报销费
        'bonuses' => [],        // 奖金明细
        'bonus_total' => 0.00,  // 奖金总计
        'total' => 0.00         // 总费用
    ];
    $lessonRate = 0.00;       // 课时费单价
    $transRate = 0.00;        // 接送费单价

    // 1. 基本工资及费率（base_salary表）
    $sql = "SELECT baseSalary, lessonFee, studentTransFee FROM base_salary WHERE adminId = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $adminId);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($row = $result->fetch_assoc()) {
        $salary['base'] = round((float)$row['baseSalary'], 2);
        $lessonRate = (float)$row['lessonFee'];
        $transRate = (float)$row['studentTransFee'];
    }
    $stmt->close();

    // 2. 其他奖金（other_bonus表，bornsMonth是日期类型，无需处理时间）
    $sql = "SELECT bonusName, bonusAmount 
            FROM other_bonus 
            WHERE adminId = ? 
              AND STR_TO_DATE(bornsMonth, '%Y%m%d') BETWEEN ? AND ? 
            ORDER BY bornsMonth";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("iss", $adminId, $startDate, $endDate);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $amount = round((float)$row['bonusAmount'], 2);
        $salary['bonuses'][] = [
            'name' => htmlspecialchars($row['bonusName']),
            'amount' => $amount
        ];
        $salary['bonus_total'] += $amount;
    }
    $salary['bonus_total'] = round($salary['bonus_total'], 2);
    $stmt->close();

    // 3. 课时费（class_hour表，startTime和endTime是datetime类型，需包含当天时间）
    $sql = "SELECT SUM(TIMESTAMPDIFF(MINUTE, startTime, endTime)) AS total_minutes 
            FROM class_hour 
            WHERE adminId = ? 
              AND campusId = ? 
              AND startTime BETWEEN ? AND ? 
              AND endTime BETWEEN ? AND ?";
    $stmt = $conn->prepare($sql);
    // 注意：这里结束时间用$endDateTime（带23:59:59）
    $stmt->bind_param("iissss", $adminId, $currentCampusId, $startDate, $endDateTime, $startDate, $endDateTime);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($row = $result->fetch_assoc()) {
        $totalMinutes = (int)($row['total_minutes'] ?? 0);
        $salary['lesson'] = round(($totalMinutes * $lessonRate) / 60, 2);
    }
    $stmt->close();

    // 4. 接送费（student_pd表，pdtime是datetime类型，需包含当天时间）
    $sql = "SELECT COUNT(*) AS total_times 
            FROM student_pd 
            WHERE adminId = ? 
              AND campusId = ? 
              AND pdtime BETWEEN ? AND ?";
    $stmt = $conn->prepare($sql);
    // 结束时间用$endDateTime（带23:59:59）
    $stmt->bind_param("iiss", $adminId, $currentCampusId, $startDate, $endDateTime);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($row = $result->fetch_assoc()) {
        $totalTimes = (int)$row['total_times'];
        $salary['trans'] = round($totalTimes * $transRate, 2);
    }
    $stmt->close();

    // 5. 报销费用（reimbursement表，reimbursementDate是date类型，无需处理时间）
    $sql = "SELECT SUM(amountOfMoney) AS total_reim 
            FROM reimbursement 
            WHERE adminId1 = ? 
              AND campusId = ? 
              AND payDate BETWEEN ? AND ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("iiss", $adminId, $currentCampusId, $startDate, $endDate);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($row = $result->fetch_assoc()) {
        $salary['reimbursement'] = round((float)($row['total_reim'] ?? 0), 2);
    }
    $stmt->close();

    // 6. 总费用计算
    $salary['total'] = round(
        $salary['base'] + $salary['lesson'] + $salary['trans'] + 
        $salary['reimbursement'] + $salary['bonus_total'], 
        2
    );

    return $salary;
}

// 初始化参数
$defaultDate = getDefaultDateRange();
$selectedAdminId = 0;          // 选中的员工ID
$startDate = $defaultDate['start']; // 开始日期（Y-m-d）
$endDate = $defaultDate['end'];     // 结束日期（Y-m-d）
$endDateTime = $endDate . ' 23:59:59'; // 结束日期+时间（用于datetime字段查询）
$dateError = "";               // 日期错误信息
$employees = getEmployees($conn);   // 员工列表
$salaryResults = [];           // 工资结果

// 处理表单提交
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedAdminId = isset($_POST['adminId']) ? (int)$_POST['adminId'] : 0;
    $startDate = trim($_POST['start_date'] ?? $defaultDate['start']);
    $endDate = trim($_POST['end_date'] ?? $defaultDate['end']);
    $endDateTime = $endDate . ' 23:59:59'; // 补充结束时间为23:59:59

    // 日期验证
    $dateError = validateDateRange($startDate, $endDate);

    // 验证通过且有员工数据时计算工资
    if (empty($dateError) && !empty($employees)) {
        $targetIds = [];
        if ($currentAdminType == 10) {
            // 10级管理员：选中单个或所有
            $targetIds = $selectedAdminId > 0 && isset($employees[$selectedAdminId]) 
                ? [$selectedAdminId] 
                : array_keys($employees);
        } else {
            // 10级以上：仅自己
            $targetIds = [$currentAdminId];
            $selectedAdminId = $currentAdminId;
        }

        // 计算每个目标员工的工资（传入处理后的endDateTime）
        foreach ($targetIds as $id) {
            $salary = calculateSalary($conn, $id, $startDate, $endDate, $endDateTime);
            $salaryResults[$id] = [
                'name' => $employees[$id],
                'detail' => $salary
            ];
        }
    }
}

// 关闭数据库连接
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>教职员工月薪查看</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    
    <!-- Tailwind配置 -->
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#165DFF',
                        success: '#36D399',
                        warning: '#FBBD23',
                        danger: '#F87272'
                    }
                }
            }
        }
    </script>
    
    <!-- 自定义样式 -->
    <style type="text/tailwindcss">
        @layer utilities {
            .btn-primary {
                @apply bg-primary text-white px-4 py-2 rounded hover:bg-primary/90 transition;
            }
            .card {
                @apply bg-white border border-gray-200 rounded-lg shadow-sm p-5 mb-6;
            }
            .salary-item {
                @apply flex justify-between p-3 border border-gray-200 rounded-lg bg-gray-50;
            }
            .total-highlight {
                @apply text-2xl font-bold text-primary;
            }
        }
    </style>
</head>
<body class="bg-gray-50 font-sans text-gray-800">
    <!-- 顶部导航 -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <!-- 左侧标题区 -->
                <div class="flex items-center space-x-4">
                    <a href="../admin<?php echo $currentAdminType; ?>/admin<?php echo $currentAdminType; ?>_dashboard.php" 
                       class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-arrow-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-money text-primary text-2xl"></i>
                    <span class="text-xl font-bold">教职员工月薪查看</span>
                    <span class="text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        <?php echo htmlspecialchars($admin_info['adminName']); ?>（<?php echo $currentAdminType; ?>级）
                    </span>
                </div>
                
                <!-- 右侧用户菜单 -->
                <div class="relative">
                    <button id="userMenuBtn" class="flex items-center space-x-2 focus:outline-none">
                        <img src="https://picsum.photos/id/1005/40/40" class="w-8 h-8 rounded-full" alt="头像">
                        <span class="hidden md:inline text-sm font-medium"><?php echo htmlspecialchars($admin_info['adminName']); ?></span>
                        <i class="fa fa-chevron-down text-xs text-gray-500"></i>
                    </button>
                    <div id="userMenu" class="hidden absolute right-0 mt-2 w-48 bg-white shadow-lg rounded py-1 z-50">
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
    <main class="container mx-auto px-4 pt-20 pb-20">
        <!-- 查询表单 -->
        <div class="card">
            <h2 class="text-lg font-semibold mb-4 flex items-center">
                <i class="fa fa-filter text-primary mr-2"></i>查询条件
            </h2>
            <form method="post" class="space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <!-- 员工选择 -->
                    <div>
                        <label for="adminId" class="block text-sm font-medium text-gray-700 mb-1">
                            员工姓名
                            <?php if ($currentAdminType > 10): ?>
                                <span class="text-gray-500 text-xs ml-1">(仅可查看本人)</span>
                            <?php endif; ?>
                        </label>
                        <select id="adminId" name="adminId" 
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                                <?php echo $currentAdminType > 10 ? 'disabled' : ''; ?>>
                            <?php if ($currentAdminType == 10): ?>
                                <option value="0">-- 不选择则显示所有员工 --</option>
                            <?php endif; ?>
                            <?php foreach ($employees as $id => $name): ?>
                                <option value="<?php echo $id; ?>" 
                                    <?php echo $selectedAdminId == $id ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($name); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($currentAdminType > 10 && !empty($employees)): ?>
                            <input type="hidden" name="adminId" value="<?php echo $currentAdminId; ?>">
                        <?php endif; ?>
                    </div>

                    <!-- 开始日期 -->
                    <div>
                        <label for="start_date" class="block text-sm font-medium text-gray-700 mb-1">
                            起始日期
                            <span class="text-gray-500 text-xs ml-1">(默认：上月1号)</span>
                        </label>
                        <input type="date" id="start_date" name="start_date" 
                               value="<?php echo htmlspecialchars($startDate); ?>"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                               required>
                    </div>

                    <!-- 结束日期 -->
                    <div>
                        <label for="end_date" class="block text-sm font-medium text-gray-700 mb-1">
                            截至日期
                            <span class="text-gray-500 text-xs ml-1">(默认：上月月底)</span>
                        </label>
                        <input type="date" id="end_date" name="end_date" 
                               value="<?php echo htmlspecialchars($endDate); ?>"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                               required>
                    </div>
                </div>

                <!-- 错误提示 -->
                <?php if ($dateError): ?>
                    <div class="text-danger text-sm flex items-center">
                        <i class="fa fa-exclamation-circle mr-1"></i><?php echo $dateError; ?>
                    </div>
                <?php endif; ?>

                <!-- 无员工提示 -->
                <?php if (empty($employees)): ?>
                    <div class="text-warning text-sm flex items-center">
                        <i class="fa fa-info-circle mr-1"></i>本校区暂无员工数据，无法查询
                    </div>
                <?php endif; ?>

                <!-- 查询按钮 -->
                <div class="flex justify-end">
                    <button type="submit" class="btn-primary" 
                            <?php echo empty($employees) ? 'disabled opacity-70 cursor-not-allowed' : ''; ?>>
                        <i class="fa fa-search mr-1"></i>查询工资
                    </button>
                </div>
            </form>
        </div>

        <!-- 工资结果展示 -->
        <?php if (!empty($salaryResults) && empty($dateError)): ?>
            <?php foreach ($salaryResults as $id => $data): ?>
                <div class="card">
                    <!-- 员工信息 -->
                    <div class="flex flex-col md:flex-row md:justify-between md:items-center mb-6">
                        <h2 class="text-xl font-bold mb-2 md:mb-0">
                            <i class="fa fa-user-circle text-primary mr-2"></i>员工：<?php echo htmlspecialchars($data['name']); ?>
                        </h2>
                        <div class="text-sm text-gray-500">
                            <i class="fa fa-calendar mr-1"></i>
                            时间范围：<?php echo htmlspecialchars($startDate); ?> 至 <?php echo htmlspecialchars($endDate); ?>
                        </div>
                    </div>

                    <!-- 工资明细 -->
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-6">
                        <div class="salary-item">
                            <span class="font-medium">基本工资</span>
                            <span><?php echo number_format($data['detail']['base'], 2); ?> 元</span>
                        </div>
                        <div class="salary-item">
                            <span class="font-medium">总课时费</span>
                            <span><?php echo number_format($data['detail']['lesson'], 2); ?> 元</span>
                        </div>
                        <div class="salary-item">
                            <span class="font-medium">总接送费</span>
                            <span><?php echo number_format($data['detail']['trans'], 2); ?> 元</span>
                        </div>
                        <div class="salary-item">
                            <span class="font-medium">总报销费</span>
                            <span><?php echo number_format($data['detail']['reimbursement'], 2); ?> 元</span>
                        </div>
                        <div class="salary-item md:col-span-2">
                            <span class="font-medium">其他奖金总计</span>
                            <span><?php echo number_format($data['detail']['bonus_total'], 2); ?> 元</span>
                        </div>
                    </div>

                    <!-- 奖金明细（有数据时显示） -->
                    <?php if (!empty($data['detail']['bonuses'])): ?>
                        <div class="mb-6">
                            <h3 class="font-medium mb-3 flex items-center">
                                <i class="fa fa-gift text-warning mr-2"></i>其他奖金明细
                            </h3>
                            <div class="border border-gray-200 rounded-lg overflow-hidden">
                                <table class="min-w-full">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500">奖励名目</th>
                                            <th class="px-4 py-3 text-right text-xs font-medium text-gray-500">金额（元）</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-200">
                                        <?php foreach ($data['detail']['bonuses'] as $bonus): ?>
                                            <tr>
                                                <td class="px-4 py-3 text-sm"><?php echo $bonus['name']; ?></td>
                                                <td class="px-4 py-3 text-sm text-right"><?php echo number_format($bonus['amount'], 2); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- 总金额（醒目展示） -->
                    <div class="p-4 bg-primary/5 border border-primary/20 rounded-lg">
                        <div class="flex flex-col md:flex-row md:justify-between md:items-center">
                            <span class="font-bold text-lg mb-2 md:mb-0">
                                <i class="fa fa-calculator mr-1"></i>工资总计
                            </span>
                            <span class="total-highlight">
                                <?php echo number_format($data['detail']['total'], 2); ?> 元
                            </span>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php elseif (!empty($startDate) && !empty($endDate) && empty($dateError) && !empty($employees)): ?>
            <!-- 无数据提示 -->
            <div class="card text-center py-8">
                <i class="fa fa-info-circle text-gray-400 text-4xl mb-3"></i>
                <p class="text-gray-500">
                    在 <span class="font-medium"><?php echo htmlspecialchars($startDate); ?></span> 至 <span class="font-medium"><?php echo htmlspecialchars($endDate); ?></span> 期间，未查询到工资数据
                </p>
            </div>
        <?php endif; ?>
    </main>

    <!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
            <?php include '../public/copyright.php'; ?>
        </div>
    </footer>

    <!-- 交互脚本 -->
    <script>
        // 用户菜单切换
        const userMenuBtn = document.getElementById('userMenuBtn');
        const userMenu = document.getElementById('userMenu');
        
        userMenuBtn.addEventListener('click', () => {
            userMenu.classList.toggle('hidden');
        });
        
        // 点击外部关闭菜单
        document.addEventListener('click', (e) => {
            if (!userMenuBtn.contains(e.target) && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
        });

        // 表单提交验证
        document.querySelector('form')?.addEventListener('submit', (e) => {
            const start = document.getElementById('start_date').value;
            const end = document.getElementById('end_date').value;
            
            if (!start || !end) {
                alert('请选择完整的日期范围');
                e.preventDefault();
                return;
            }
            
            if (new Date(start) > new Date(end)) {
                alert('开始日期不能晚于结束日期');
                e.preventDefault();
            }
        });
    </script>
</body>
</html>