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
if (!$conn) {
    die("数据库连接失败: " . mysqli_connect_error());
}
$currentCampusId = intval($admin_info['campusId']);
$currentAdminId = intval($admin_info['id']);
$error = '';
$success = '';


// 新增：计算按天收费剩余款项函数
function calculateDailyRemaining($conn, $currentCampusId) {
    $today = date('Y-m-d');
    $remainingTotal = 0.00;
    
    // 查询本校区的按天收费记录
    $sql = "SELECT studentId, amountOfMoney, startDate, endDate FROM income_date_view 
            WHERE campusId = ?";
    
    // 准备SQL语句并检查错误
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log("SQL Prepare Error (daily): " . $conn->error);
        return number_format(0, 2);
    }
    
    $stmt->bind_param("i", $currentCampusId);
    if (!$stmt->execute()) {
        error_log("SQL Execute Error (daily): " . $stmt->error);
        $stmt->close();
        return number_format(0, 2);
    }
    
    $result = $stmt->get_result();
    if (!$result) {
        error_log("SQL Get Result Error (daily): " . $stmt->error);
        $stmt->close();
        return number_format(0, 2);
    }
    
    while ($row = $result->fetch_assoc()) {
        // 检查必要字段是否存在
        if (!isset($row['startDate']) || !isset($row['endDate']) || !isset($row['amountOfMoney'])) {
            continue;
        }
        
        // 检查日期格式
        if (!strtotime($row['startDate']) || !strtotime($row['endDate'])) {
            continue;
        }
        
        $startDate = new DateTime($row['startDate']);
        $endDate = new DateTime($row['endDate']);
        $todayDt = new DateTime($today);
        
        // 计算总服务天数（包含首尾日期）
        $totalDays = $endDate->diff($startDate)->days + 1;
        if ($totalDays <= 0) continue;
        
        // 计算剩余天数
        if ($todayDt > $endDate) {
            // 课程已结束：剩余天数为0
            $remainingDays = 0;
        } elseif ($todayDt < $startDate) {
            // 课程未开始（提前付款）：剩余天数为总天数（全款）
            $remainingDays = $totalDays;  // 关键修改：新增未开始课程的判断
        } else {
            // 课程进行中：剩余天数为结束日到今日的天数（包含今日）
            $remainingDays = $endDate->diff($todayDt)->days + 1;
        }
        
        // 计算当前记录的剩余款项
        $remainingAmount = ($remainingDays / $totalDays) * floatval($row['amountOfMoney']);
        $remainingTotal += $remainingAmount;
    }
    
    $stmt->close();
    return number_format($remainingTotal, 2, '.','');
}

// 新增：计算按课时收费剩余款项函数
function calculateHourlyRemaining($conn, $currentCampusId) {
    $today = date('Y-m-d');
    $remainingTotal = 0.00;
    
    // 查询本校区未完成的按课时收费记录（使用更新后的income_time_view，直接获取关联字段）
    $sql = "SELECT id, studentId, studentName, amountOfMoney, startDate, buyTime, giftedTime, otherTime 
            FROM income_time_view 
            WHERE campusId = ? AND isFinished = 0
            AND studentId IS NOT NULL AND amountOfMoney > 0 AND (buyTime + giftedTime + otherTime) > 0";
    
    // 准备SQL（利用视图已关联的studentName，无需额外关联student_info表）
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log("SQL Prepare Error (hourly): " . $conn->error);
        return number_format(0, 2);
    }
    
    $stmt->bind_param("i", $currentCampusId);
    if (!$stmt->execute()) {
        error_log("SQL Execute Error (hourly): " . $stmt->error);
        $stmt->close();
        return number_format(0, 2);
    }
    
    $result = $stmt->get_result();
    if (!$result) {
        error_log("SQL Get Result Error (hourly): " . $stmt->error);
        $stmt->close();
        return number_format(0, 2);
    }
    
    while ($row = $result->fetch_assoc()) {
        // 提取字段（直接从视图获取，无需二次关联）
        $studentId = intval($row['studentId']);
        $studentName = htmlspecialchars($row['studentName']);
        $startDate = $row['startDate'];
        $buyTime = intval($row['buyTime'] ?? 0);
        $giftedTime = intval($row['giftedTime'] ?? 0);
        $otherTime = intval($row['otherTime'] ?? 0);
        $totalAmount = floatval($row['amountOfMoney'] ?? 0);
        
        // 计算总课时（过滤无效值）
        $totalClassHours = $buyTime + $giftedTime + $otherTime;
        if ($totalClassHours <= 0 || $totalAmount <= 0) {
            error_log("无效数据：学生[$studentName, ID:$studentId] - 总课时:$totalClassHours, 总金额:$totalAmount");
            continue;
        }
        
        // 验证开始日期有效性
        if (!strtotime($startDate)) {
            error_log("无效开始日期：学生[$studentName, ID:$studentId] - 日期:$startDate");
            continue;
        }
        
        // 查询课时消耗（关联class_hour_view，利用studentId索引）
        $sqlClass = "SELECT startTime, endTime FROM class_hour_view 
                    WHERE studentId = ? 
                    AND subjectName != '作业班' 
                    AND DATE(startTime) BETWEEN ? AND ? 
                    AND campusId = ?";
        
        $stmtClass = $conn->prepare($sqlClass);
        if (!$stmtClass) {
            error_log("SQL Prepare Error (class): " . $conn->error . " - 学生[$studentName, ID:$studentId]");
            continue;
        }
        
        // 绑定参数（严格匹配字段类型：int+string+string+int）
        $stmtClass->bind_param("issi", $studentId, $startDate, $today, $currentCampusId);
        if (!$stmtClass->execute()) {
            error_log("SQL Execute Error (class): " . $stmtClass->error . " - 学生[$studentName, ID:$studentId]");
            $stmtClass->close();
            continue;
        }
        
        $classResult = $stmtClass->get_result();
        if (!$classResult) {
            error_log("SQL Get Result Error (class): " . $stmtClass->error . " - 学生[$studentName, ID:$studentId]");
            $stmtClass->close();
            continue;
        }
        
        $consumedHours = 0.00;
        while ($classRow = $classResult->fetch_assoc()) {
            // 验证时间字段完整性和有效性
            if (!isset($classRow['startTime']) || !isset($classRow['endTime']) ||
                !strtotime($classRow['startTime']) || !strtotime($classRow['endTime'])) {
                error_log("无效课时时间：学生[$studentName, ID:$studentId] - 开始时间:" . ($classRow['startTime'] ?? 'null'));
                continue;
            }
            
            // 计算单次课时消耗（小时）
            $start = new DateTime($classRow['startTime']);
            $end = new DateTime($classRow['endTime']);
            if ($end <= $start) {
                error_log("课时时间异常：学生[$studentName, ID:$studentId] - 开始:$classRow[startTime], 结束:$classRow[endTime]");
                continue;
            }
            
            $diff = $end->diff($start);
            $hours = $diff->h + ($diff->i / 60); // 1小时30分 = 1.5小时
            $consumedHours += round($hours, 2);
        }
        $stmtClass->close();
        
        // 计算剩余课时（确保非负）
        $remainingClassHours = max(0, $totalClassHours - $consumedHours);
        // 按比例计算剩余款项（保留2位小数）
        $remainingAmount = round(($remainingClassHours / $totalClassHours) * $totalAmount, 2);
        $remainingTotal += $remainingAmount;
        
        // 调试日志（可选开启，便于核对）
        // error_log("学生[$studentName, ID:$studentId] - 总课时:$totalClassHours, 已消耗:$consumedHours, 剩余金额:$remainingAmount");
    }
    
    $stmt->close();
    return number_format($remainingTotal, 2, '.', '');
}

// 处理查询参数
$startDate = $_GET['start_date'] ?? date('Y-m-d', strtotime('-1 month'));
$endDate = $_GET['end_date'] ?? date('Y-m-d');
$adminFilter = $_GET['admin_id'] ?? '';
// 验证日期格式
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
    $startDate = date('Y-m-d', strtotime('-1 month'));
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
    $endDate = date('Y-m-d');
}
// 处理表单提交
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 统一确认核查（批量添加记录）
    if (isset($_POST['submit_batch_confirm'])) {
        $paymentIds = $_POST['payment_ids'] ?? [];
        $balances = $_POST['balances'] ?? [];
        $remarks = $_POST['remarks'] ?? [];
        
        try {
            if (empty($paymentIds)) {
                throw new Exception("没有可确认的支付方式");
            }
            
            // 开启事务
            $conn->begin_transaction();
            
            foreach ($paymentIds as $index => $pmId) {
                $pmId = intval($pmId);
                $balance = trim($balances[$index] ?? '');
                
                if ($pmId <= 0) {
                    throw new Exception("存在无效的支付方式ID");
                }
                if (!preg_match('/^\d+(\.\d{1,2})?$/', $balance)) {
                    throw new Exception("第".($index+1)."条支付方式余额格式错误");
                }
                $balance = number_format((float)$balance, 2, '.', '');
                $remark = trim($remarks[$index] ?? '');
                
                // 验证支付方式归属
                $stmt = $conn->prepare("SELECT id FROM payment_methods WHERE id = ? AND campusId = ?  LIMIT 1");
                if (!$stmt) {
                    throw new Exception("数据库准备错误: " . $conn->error);
                }
                $stmt->bind_param("ii", $pmId, $currentCampusId);
                $stmt->execute();
                $result = $stmt->get_result();
                if ($result->num_rows <= 0) {
                    throw new Exception("无权操作ID为{$pmId}的支付方式");
                }
                $stmt->close();
                
                // 插入核查记录
                $stmt = $conn->prepare("INSERT INTO financial_confirmation (adminId, date1, paymentMethodsId, accountBalance, remark) 
                                       VALUES (?, CURRENT_TIMESTAMP, ?, ?, ?)");
                if (!$stmt) {
                    throw new Exception("数据库准备错误: " . $conn->error);
                }
                $stmt->bind_param("iids", $currentAdminId, $pmId, $balance, $remark);
                if (!$stmt->execute()) {
                    throw new Exception("添加ID为{$pmId}的支付方式记录失败: " . $stmt->error);
                }
                $stmt->close();
            }
            
            // 提交事务
            $conn->commit();
            $success = "所有支付方式余额核查确认成功，共".count($paymentIds)."条记录";
        } catch (Exception $e) {
            // 回滚事务
            $conn->rollback();
            $error = $e->getMessage();
        }
    }
    // 编辑记录
    elseif (isset($_POST['submit_edit'])) {
        $id = intval($_POST['id']);
        $accountBalance = trim($_POST['accountBalance']);
        $remark = trim($_POST['remark'] ?? '');
        
        try {
            if ($id <= 0) {
                throw new Exception("无效的记录ID");
            }
            if (!preg_match('/^\d+(\.\d{1,2})?$/', $accountBalance)) {
                throw new Exception("余额格式错误，请输入数字（最多保留2位小数）");
            }
            $accountBalance = number_format((float)$accountBalance, 2, '.', '');
            
            // 验证记录归属及时效（一周内）
            $stmt = $conn->prepare("SELECT fc.date1, fcv.campusId 
                                   FROM financial_confirmation fc
                                   JOIN financial_confirmation_view fcv ON fc.id = fcv.id
                                   WHERE fc.id = ? AND fcv.campusId = ? LIMIT 1");
            if (!$stmt) {
                throw new Exception("数据库准备错误: " . $conn->error);
            }
            $stmt->bind_param("ii", $id, $currentCampusId);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows <= 0) {
                throw new Exception("无权编辑该记录");
            }
            $record = $result->fetch_assoc();
            $stmt->close();
            
            // 检查是否超过一周
            $recordDate = strtotime($record['date1']);
            $weekAgo = strtotime('-7 days');
            if ($recordDate < $weekAgo) {
                throw new Exception("超过一周的记录不能修改");
            }
            
            // 更新记录
            $stmt = $conn->prepare("UPDATE financial_confirmation SET accountBalance = ?, remark = ? WHERE id = ?");
            if (!$stmt) {
                throw new Exception("数据库准备错误: " . $conn->error);
            }
            $stmt->bind_param("sdi", $accountBalance, $remark, $id);
            
            if (!$stmt->execute()) {
                throw new Exception("更新记录失败: " . $stmt->error);
            }
            $success = "记录更新成功";
            $stmt->close();
        } catch (Exception $e) {
            $error = $e->getMessage();
        }
    }
    // 删除记录
    elseif (isset($_POST['submit_delete'])) {
        $id = intval($_POST['id']);
        
        try {
            if ($id <= 0) {
                throw new Exception("无效的记录ID");
            }
            
            // 验证记录归属及时效（一周内）
            $stmt = $conn->prepare("SELECT fc.date1, fcv.campusId 
                                   FROM financial_confirmation fc
                                   JOIN financial_confirmation_view fcv ON fc.id = fcv.id
                                   WHERE fc.id = ? AND fcv.campusId = ? LIMIT 1");
            if (!$stmt) {
                throw new Exception("数据库准备错误: " . $conn->error);
            }
            $stmt->bind_param("ii", $id, $currentCampusId);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows <= 0) {
                throw new Exception("无权删除该记录");
            }
            $record = $result->fetch_assoc();
            $stmt->close();
            
            // 检查是否超过一周
            $recordDate = strtotime($record['date1']);
            $weekAgo = strtotime('-7 days');
            if ($recordDate < $weekAgo) {
                throw new Exception("超过一周的记录不能删除");
            }
            
            // 删除记录
            $stmt = $conn->prepare("DELETE FROM financial_confirmation WHERE id = ?");
            if (!$stmt) {
                throw new Exception("数据库准备错误: " . $conn->error);
            }
            $stmt->bind_param("i", $id);
            
            if (!$stmt->execute()) {
                throw new Exception("删除记录失败: " . $stmt->error);
            }
            $success = "记录删除成功";
            $stmt->close();
        } catch (Exception $e) {
            $error = $e->getMessage();
        }
    }
}
// 获取所有可用支付方式（本校区）
$paymentMethods = [];
$stmt = $conn->prepare("SELECT id, payNames, remark FROM payment_methods 
                       WHERE campusId = ?  ORDER BY payNames ASC");
if ($stmt) {
    $stmt->bind_param("i", $currentCampusId);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result) {
        $paymentMethods = $result->fetch_all(MYSQLI_ASSOC);
    }
    $stmt->close();
}

// 计算各支付方式的当前余额及总计
$paymentBalances = [];
$totalBalance = 0.00;
foreach ($paymentMethods as $method) {
    $pmId = $method['id'];
    $balance = 0.00;
    
    // 1. 计算income_date_view中的收入
    $stmt = $conn->prepare("SELECT SUM(amountOfMoney) AS total 
                           FROM income_date_view 
                           WHERE pmid = ? AND campusId = ?");
    if ($stmt) {
        $stmt->bind_param("ii", $pmId, $currentCampusId);
        $stmt->execute();
        $result = $stmt->get_result();
        $incomeDate = $result->fetch_assoc()['total'] ?? 0;
        $balance += (float)$incomeDate;
        $stmt->close();
    }
    
    // 2. 计算income_time_view中的收入
    $stmt = $conn->prepare("SELECT SUM(amountOfMoney) AS total 
                           FROM income_time_view 
                           WHERE pmid = ? AND campusId = ?");
    if ($stmt) {
        $stmt->bind_param("ii", $pmId, $currentCampusId);
        $stmt->execute();
        $result = $stmt->get_result();
        $incomeTime = $result->fetch_assoc()['total'] ?? 0;
        $balance += (float)$incomeTime;
        $stmt->close();
    }
    
    // 3. 计算income_expense_view中的收支（收入+，支出-）
    // 收入总和
    $stmt = $conn->prepare("SELECT SUM(amountOfMoney) AS total 
                           FROM income_expense_view 
                           WHERE pmid = ? AND inOrOut = 1 AND campusId = ?");
    if ($stmt) {
        $stmt->bind_param("ii", $pmId, $currentCampusId);
        $stmt->execute();
        $result = $stmt->get_result();
        $expenseIncome = $result->fetch_assoc()['total'] ?? 0;
        $balance += (float)$expenseIncome;
        $stmt->close();
    }
    
    // 支出总和
    $stmt = $conn->prepare("SELECT SUM(amountOfMoney) AS total 
                           FROM income_expense_view 
                           WHERE pmid = ? AND inOrOut = 0 AND campusId = ?");
    if ($stmt) {
        $stmt->bind_param("ii", $pmId, $currentCampusId);
        $stmt->execute();
        $result = $stmt->get_result();
        $expenseOut = $result->fetch_assoc()['total'] ?? 0;
        $balance -= (float)$expenseOut;
        $stmt->close();
    }
    
    $formattedBalance = number_format($balance, 2, '.', '');
    $paymentBalances[$pmId] = $formattedBalance;
    $totalBalance += (float)$formattedBalance;
}
$formattedTotalBalance = number_format($totalBalance, 2, '.', '');

// 新增：计算剩余款项（添加错误处理）
try {
    $dailyRemaining = calculateDailyRemaining($conn, $currentCampusId);
} catch (Exception $e) {
    error_log("Daily Remaining Calculation Error: " . $e->getMessage());
    $dailyRemaining = "0.00";
}

try {
    $hourlyRemaining = calculateHourlyRemaining($conn, $currentCampusId);
} catch (Exception $e) {
    error_log("Hourly Remaining Calculation Error: " . $e->getMessage());
    $hourlyRemaining = "0.00";
}

$totalRemaining = (float)$dailyRemaining + (float)$hourlyRemaining;


// 获取可用的核查人列表（同校区+公共校区）
$adminList = [];
$stmt = $conn->prepare("SELECT id, adminName FROM admin_info 
                       WHERE campusId = ? ORDER BY adminName ASC");
if ($stmt) {
    $stmt->bind_param("i", $currentCampusId);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result) {
        $adminList = $result->fetch_all(MYSQLI_ASSOC);
    }
    $stmt->close();
}

// 获取已核查记录（带查询条件）并按天分组
$confirmationRecords = [];
$whereClauses = [];
$params = [];
$paramTypes = '';
// 基础条件：校区权限
$whereClauses[] = "(fcv.campusId = ? OR fcv.campusId = 1)";
$params[] = $currentCampusId;
$paramTypes .= 'i';
// 日期范围条件
$whereClauses[] = "DATE(fcv.date1) BETWEEN ? AND ?";
$params[] = $startDate;
$params[] = $endDate;
$paramTypes .= 'ss';
// 核查人条件
if (!empty($adminFilter)) {
    $adminFilter = intval($adminFilter);
    $whereClauses[] = "fcv.adminId = ?";
    $params[] = $adminFilter;
    $paramTypes .= 'i';
}
// 构建查询SQL
$sql = "SELECT id, adminId, adminName, date1, payNames, accountBalance, remark, paymentMethodsId 
        FROM financial_confirmation_view fcv 
        WHERE " . implode(' AND ', $whereClauses) . " 
        ORDER BY date1 DESC";

$stmt = $conn->prepare($sql);
// 绑定参数并执行
if ($stmt) {
    if (!empty($params)) {
        // 使用动态参数绑定
        $stmt->bind_param($paramTypes, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    // 按日期分组并计算每日总余额
    $dailyRecords = []; // 按日期分组的记录
    $dailyTotals = [];  // 每日总余额
    if ($result) {
        while ($record = $result->fetch_assoc()) {
            $recordDate = date('Y-m-d', strtotime($record['date1']));
            // 加入分组数组
            $dailyRecords[$recordDate][] = $record;
            // 累加当日总余额
            $dailyTotals[$recordDate] = isset($dailyTotals[$recordDate]) 
                ? $dailyTotals[$recordDate] + (float)$record['accountBalance'] 
                : (float)$record['accountBalance'];
        }
    }
    $stmt->close();
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>财务核查确认管理</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#165DFF',
                        success: '#52C41A',
                        danger: '#FF4D4F',
                        neutral: '#8C8C8C'
                    }
                }
            }
        }
    </script>
    <style type="text/tailwindcss">
        @layer utilities {
            .transition-base {
                transition: all 300ms ease-in-out;
            }
            .modal-backdrop {
                position: fixed;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background-color: rgba(0, 0, 0, 0.5);
                z-index: 1040;
            }
            .modal {
                position: fixed;
                top: 50%;
                left: 50%;
                transform: translate(-50%, -50%);
                z-index: 1050;
                background-color: #fff;
                border-radius: 0.5rem;
                max-width: 500px;
                width: 100%;
                box-shadow: 0 0.5rem 1rem rgba(0, 0, 0, 0.15);
            }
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
            .date-group-header {
                @apply bg-primary/5 px-6 py-3 border-b border-primary/20 font-semibold text-primary;
            }
            .daily-total {
                @apply bg-gray-50 font-bold text-right;
            }
            .stat-card {
                @apply border border-gray-200 rounded-lg p-4 hover:shadow-md transition-shadow;
            }
        }
    </style>
</head>
<body class="bg-gray-50 font-sans">
    <div class="min-h-screen flex flex-col">
        <!-- 顶部导航 -->
        <header class="bg-white shadow-sm">
            <div class="container mx-auto px-4 py-4 flex justify-between items-center">
                <div class="flex items-center">
                    <a href="admin10_dashboard.php" class="text-neutral hover:text-primary mr-6 transition-base">
                        <i class="fa fa-angle-left mr-1"></i> 返回控制台
                    </a>
                    <h1 class="text-2xl font-bold text-primary flex items-center">
                        <i class="fa fa-check-circle mr-2"></i>财务核查确认管理
                    </h1>
                </div>
                <div class="flex items-center text-neutral">
                    <span class="mr-4"><i class="fa fa-university"></i> 
                        <?php echo htmlspecialchars($admin_info['campusName'] ?? '未分配校区'); ?>
                    </span>
                    <span class="mr-2"><i class="fa fa-user-circle"></i> 
                        <?php echo htmlspecialchars($admin_info['adminName'] ?? '管理员'); ?>
                    </span>
                    <a href="../logout.php" class="hover:text-primary transition-base">
                        <i class="fa fa-sign-out"></i> 退出
                    </a>
                </div>
            </div>
        </header>
        <!-- 主要内容 -->
        <main class="flex-grow container mx-auto px-4 py-6">
            <!-- 状态提示 -->
            <?php if ($error): ?>
                <div class="bg-danger/10 border border-danger/20 text-danger px-4 py-3 rounded mb-6 flex items-center">
                    <i class="fa fa-exclamation-circle mr-2"></i>
                    <span><?php echo htmlspecialchars($error); ?></span>
                </div>
            <?php endif; ?>
            
            <?php if ($success): ?>
                <div class="bg-success/10 border border-success/20 text-success px-4 py-3 rounded mb-6 flex items-center">
                    <i class="fa fa-check-circle mr-2"></i>
                    <span><?php echo htmlspecialchars($success); ?></span>
                </div>
            <?php endif; ?>
            
            <!-- 支付方式余额核查区 -->
            <div class="bg-white rounded-lg shadow-md p-6 mb-6">
                <h2 class="text-xl font-semibold mb-6 flex items-center">
                    <i class="fa fa-calculator text-primary mr-2"></i>支付方式余额核查
                </h2>
                
                <form id="batchConfirmForm" method="post" action="admin10_financial_confirmation.php">
                    <div class="overflow-x-auto mb-4">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="w-20 px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">序号</th>
                                    <th class="w-40 px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">支付方式</th>
                                    <th class="w-40 px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">系统计算余额（元）</th>
                                    <th class="w-40 px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">确认余额（元）</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">备注</th>
                                </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                <?php if (empty($paymentMethods)): ?>
                                    <tr>
                                        <td colspan="5" class="px-6 py-10 text-center text-neutral">
                                            <div class="flex flex-col items-center">
                                                <i class="fa fa-credit-card text-4xl mb-2"></i>
                                                <p>暂无可用支付方式</p>
                                            </div>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($paymentMethods as $index => $method): ?>
                                        <tr class="hover:bg-gray-50 transition-base">
                                            <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                                <?php echo $index + 1; ?>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                                <?php echo htmlspecialchars($method['payNames']); ?>
                                                <input type="hidden" name="payment_ids[]" value="<?php echo $method['id']; ?>">
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm">
                                                ¥<?php echo $paymentBalances[$method['id']] ?? '0.00'; ?>
                                            </td>
                                            <td class="px-6 py-4 whitespace-nowrap">
                                                <input type="number" name="balances[]" step="0.01" min="0"
                                                       value="<?php echo $paymentBalances[$method['id']] ?? '0.00'; ?>"
                                                       class="w-32 px-3 py-2 border border-gray-300 rounded-md"
                                                       required>
                                            </td>
                                            <td class="px-6 py-4">
                                                <textarea name="remarks[]" rows="1" 
                                                          class="w-full px-3 py-2 border border-gray-300 rounded-md"
                                                          placeholder="备注（可选）"><?php echo htmlspecialchars($method['remark'] ?? ''); ?></textarea>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <!-- 余额总计行 -->
                                    <tr class="bg-gray-50 font-bold">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm" colspan="2">账上余额总计</td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-primary">
                                            ¥<?php echo $formattedTotalBalance; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm"></td>
                                        <td class="px-6 py-4 text-sm"></td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <!-- 统一确认按钮 -->
                    <?php if (!empty($paymentMethods)): ?>
                        <div class="flex justify-center mt-6">
                            <button type="submit" name="submit_batch_confirm" class="btn btn-primary text-lg px-8">
                                <i class="fa fa-check-circle mr-2"></i>确认所有支付方式余额
                            </button>
                        </div>
                    <?php endif; ?>
                </form>
            </div>
			<!-- 新增：剩余款项统计区域 -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-6">
                <div class="stat-card">
                    <h3 class="text-sm font-medium text-gray-500 mb-2 flex items-center">
                        <i class="fa fa-calendar-check-o mr-1 text-primary"></i>按天收费还剩余款项
                    </h3>
                    <p class="text-2xl font-bold text-primary">¥<?php echo number_format($dailyRemaining,2); ?></p>
                </div>
                <div class="stat-card">
                    <h3 class="text-sm font-medium text-gray-500 mb-2 flex items-center">
                        <i class="fa fa-clock-o mr-1 text-primary"></i>按课时收费还剩余款项
                    </h3>
                    <p class="text-2xl font-bold text-primary">¥<?php echo number_format($hourlyRemaining,2); ?></p>
                </div>
                <div class="stat-card">
                    <h3 class="text-sm font-medium text-gray-500 mb-2 flex items-center">
                        <i class="fa fa-sum mr-1 text-primary"></i>还未核销总款项
                    （即学生未消耗的学费）</h3>
                    <p class="text-2xl font-bold text-danger">¥<?php echo number_format($totalRemaining,2); ?></p>
                </div>
            </div>
            <!-- 已核查记录区 -->
            <div class="bg-white rounded-lg shadow-md p-6">
                <div class="mb-6">
                    <h2 class="text-xl font-semibold flex items-center mb-4">
                        <i class="fa fa-history text-primary mr-2"></i>已核查记录列表
                    </h2>
                    
                    <!-- 查询表单 -->
                    <form method="get" action="admin10_financial_confirmation.php" class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
                        <div>
                            <label for="start_date" class="block text-sm font-medium text-gray-700 mb-1">
                                起始日期
                            </label>
                            <input type="date" id="start_date" name="start_date" 
                                   value="<?php echo htmlspecialchars($startDate); ?>"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md">
                            <p class="text-xs text-neutral mt-1">默认：一个月前</p>
                        </div>
                        <div>
                            <label for="end_date" class="block text-sm font-medium text-gray-700 mb-1">
                                结束日期
                            </label>
                            <input type="date" id="end_date" name="end_date" 
                                   value="<?php echo htmlspecialchars($endDate); ?>"
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md">
                            <p class="text-xs text-neutral mt-1">默认：当天</p>
                        </div>
                        <div>
                            <label for="admin_id" class="block text-sm font-medium text-gray-700 mb-1">
                                核查人
                            </label>
                            <select id="admin_id" name="admin_id" 
                                    class="w-full px-3 py-2 border border-gray-300 rounded-md">
                                <option value="">全部核查人</option>
                                <?php foreach ($adminList as $admin): ?>
                                    <option value="<?php echo $admin['id']; ?>" 
                                        <?php echo $adminFilter == $admin['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($admin['adminName']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="flex items-end">
                            <button type="submit" class="btn btn-primary w-full">
                                <i class="fa fa-search mr-1"></i> 查询
                            </button>
                        </div>
                    </form>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">ID</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">核查人</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">核查时间</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">支付方式</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">确认余额（元）</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">备注</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">操作</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php if (empty($dailyRecords)): ?>
                                <tr>
                                    <td colspan="7" class="px-6 py-10 text-center text-neutral">
                                        <div class="flex flex-col items-center">
                                            <i class="fa fa-file-text-o text-4xl mb-2"></i>
                                            <p>暂无符合条件的核查记录</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($dailyRecords as $date => $records): ?>
                                    <!-- 日期分组标题 -->
                                    <tr>
                                        <td colspan="7" class="date-group-header">
                                            <div class="flex justify-between items-center">
                                                <span><?php echo $date; ?> 核查记录</span>
                                                <span class="text-sm">共 <?php echo count($records); ?> 条记录</span>
                                            </div>
                                        </td>
                                    </tr>
                                    
                                    <!-- 当日记录 -->
                                    <?php foreach ($records as $record): ?>
                                        <?php 
                                        // 判断是否超过一周（7天）
                                        $recordDate = strtotime($record['date1']);
                                        $weekAgo = strtotime('-7 days');
                                        $isExpired = $recordDate < $weekAgo;
                                        ?>
                                        <tr class="hover:bg-gray-50 transition-base">
                                            <td class="px-6 py-4 whitespace-nowrap text-sm font-medium"><?php echo $record['id']; ?></td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm"><?php echo htmlspecialchars($record['adminName']); ?></td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm"><?php echo date('H:i', strtotime($record['date1'])); ?></td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm"><?php echo htmlspecialchars($record['payNames']); ?></td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm">¥<?php echo $record['accountBalance']; ?></td>
                                            <td class="px-6 py-4 text-sm text-neutral"><?php echo htmlspecialchars($record['remark'] ?? '-'); ?></td>
                                            <td class="px-6 py-4 whitespace-nowrap text-sm">
                                                <?php if (!$isExpired): ?>
                                                    <button onclick="editRecord(
                                                        '<?php echo $record['id']; ?>',
                                                        '<?php echo $record['paymentMethodsId']; ?>',
                                                        '<?php echo addslashes(htmlspecialchars($record['payNames'])); ?>',
                                                        '<?php echo $record['accountBalance']; ?>',
                                                        '<?php echo addslashes(htmlspecialchars($record['remark'] ?? '')); ?>'
                                                    )" class="text-primary hover:text-primary/80 mr-4">
                                                        <i class="fa fa-pencil"></i> 编辑
                                                    </button>
                                                    <button onclick="deleteRecord(
                                                        '<?php echo $record['id']; ?>',
                                                        '<?php echo addslashes(htmlspecialchars($record['payNames'])); ?>',
                                                        '<?php echo $date; ?>'
                                                    )" class="text-danger hover:text-danger/80">
                                                        <i class="fa fa-trash"></i> 删除
                                                    </button>
                                                <?php else: ?>
                                                    <span class="text-neutral text-xs">超过一周不可操作</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    
                                    <!-- 当日总余额行 -->
                                    <tr class="daily-total">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm" colspan="4">
                                            <span class="text-primary">当日总余额：</span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-primary">
                                            ¥<?php echo number_format($dailyTotals[$date], 2); ?>
                                        </td>
                                        <td class="px-6 py-4 text-sm"></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm"></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
         <!-- 页脚 -->
		<br>
		<br>
		<footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
			<div class="container mx-auto px-4 text-center text-gray-500 text-sm">
			   <?php include '../public/copyright.php'; ?>
			</div>
		</footer>
    </div>
    <!-- 编辑记录弹窗 -->
    <div id="editModal" class="modal-backdrop" style="display: none;">
        <div class="modal p-6">
            <div class="flex justify-between items-center mb-4">
                <h3 class="text-lg font-semibold">编辑核查记录</h3>
                <button onclick="document.getElementById('editModal').style.display='none'" 
                        class="text-neutral hover:text-gray-800">
                    <i class="fa fa-times text-xl"></i>
                </button>
            </div>
            <form id="editForm" method="post" action="admin10_financial_confirmation.php">
                <input type="hidden" id="editId" name="id">
                <input type="hidden" id="editPaymentMethodsId" name="paymentMethodsId">
                
                <div class="mb-4">
                    <label class="block text-sm font-medium text-gray-700 mb-1">支付方式</label>
                    <div id="editPayName" class="w-full px-3 py-2 border border-gray-300 rounded-md bg-gray-50">
                        <!-- 支付方式名称将通过JS填充 -->
                    </div>
                </div>
                
                <div class="mb-4">
                    <label for="editAccountBalance" class="block text-sm font-medium text-gray-700 mb-1">
                        确认余额（元） <span class="text-danger">*</span>
                    </label>
                    <input type="number" id="editAccountBalance" name="accountBalance" step="0.01" min="0"
                           class="w-full px-3 py-2 border border-gray-300 rounded-md"
                           required>
                </div>
                
                <div class="mb-6">
                    <label for="editRemark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="editRemark" name="remark" rows="3" 
                              class="w-full px-3 py-2 border border-gray-300 rounded-md"
                              placeholder="请输入核查备注（可选）"></textarea>
                </div>
                
                <div class="flex justify-end space-x-3">
                    <button type="button" 
                            onclick="document.getElementById('editModal').style.display='none'" 
                            class="btn btn-secondary">
                        取消
                    </button>
                    <button type="submit" name="submit_edit" class="btn btn-primary">
                        <i class="fa fa-save mr-1"></i> 保存修改
                    </button>
                </div>
            </form>
        </div>
    </div>
    <!-- 删除确认弹窗 -->
    <div id="deleteModal" class="modal-backdrop" style="display: none;">
        <div class="modal p-6">
            <div class="text-center mb-4">
                <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-danger/10 text-danger mb-4">
                    <i class="fa fa-exclamation-triangle text-3xl"></i>
                </div>
                <h3 class="text-lg font-semibold mb-2">确认删除</h3>
                <p id="deleteMsg" class="text-neutral">您确定要删除该核查记录吗？</p>
            </div>
            
            <form method="post" action="admin10_financial_confirmation.php">
                <input type="hidden" id="deleteId" name="id">
                <div class="flex justify-center space-x-3">
                    <button type="button" 
                            onclick="document.getElementById('deleteModal').style.display='none'" 
                            class="btn btn-secondary">
                        取消
                    </button>
                    <button type="submit" name="submit_delete" class="btn btn-danger">
                        确认删除
                    </button>
                </div>
            </form>
        </div>
    </div>
    <script>
        // 编辑记录
        function editRecord(id, pmId, payName, balance, remark) {
            document.getElementById('editId').value = id;
            document.getElementById('editPaymentMethodsId').value = pmId;
            document.getElementById('editPayName').textContent = payName;
            document.getElementById('editAccountBalance').value = balance;
            document.getElementById('editRemark').value = remark;
            document.getElementById('editModal').style.display = 'block';
        }
        
        // 删除记录
        function deleteRecord(id, payName, date) {
            document.getElementById('deleteId').value = id;
            document.getElementById('deleteMsg').textContent = `您确定要删除"${payName}"（${date}）的核查记录吗？`;
            document.getElementById('deleteModal').style.display = 'block';
        }
        // 页面加载时初始化
        document.addEventListener('DOMContentLoaded', function() {
            const today = new Date().toISOString().split('T')[0];
            document.getElementById('end_date').max = today;
        });
    </script>
</body>
</html>