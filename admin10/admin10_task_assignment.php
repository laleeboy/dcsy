<?php
session_start();

// 权限验证-是否已经登录
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../logout.php");
    exit();
}

// 获取管理员的信息
$admin_info = $_SESSION['admin_info'];
$adminCampusId = isset($admin_info['campusId']) && is_numeric($admin_info['campusId']) ? intval($admin_info['campusId']) : 0;

// 判断管理员是否是10级管理员（校长）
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

// 处理AJAX请求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    switch ($_POST['action']) {
        // 获取指定管理员已分配的任务ID
        case 'get_assigned_tasks':
            $adminId = intval($_POST['adminId']);
            $assignedTaskIds = [];
            
            if ($adminId > 0) {
                $assignedQuery = "SELECT tasksId FROM task_assignment WHERE adminId = ?";
                $assignedStmt = $conn->prepare($assignedQuery);
                $assignedStmt->bind_param("i", $adminId);
                $assignedStmt->execute();
                $assignedResult = $assignedStmt->get_result();
                
                if ($assignedResult) {
                    while ($row = $assignedResult->fetch_assoc()) {
                        $assignedTaskIds[] = $row['tasksId'];
                    }
                    $assignedResult->free();
                }
                $assignedStmt->close();
            }
            
            echo json_encode($assignedTaskIds);
            $conn->close();
            exit();
            
        // 获取所有可分配任务（本校区+公共）
        case 'get_all_available_tasks':
            $campusId = intval($_POST['campusId']);
            $adminTypeId = intval($_POST['adminTypeId']);
            $tasks = [];
            
            // 构建查询，考虑adminTypeNo，null表示所有人都可以执行
            $tasksQuery = "SELECT t.id, t.taskDescription, tt.taskType, ci.campusName, ci.id as campusId, 
                                 t.taskRank, t.taskDate, t.taskTime, t.adminTypeNo
                          FROM tasks_info t
                          LEFT JOIN tasks_type tt ON t.taskTypeId = tt.id
                          LEFT JOIN campus_info ci ON t.campusId = ci.id
                          WHERE (t.campusId = ? OR t.campusId = 1)
                          AND (t.adminTypeNo IS NULL OR t.adminTypeNo = ?)
                          ORDER BY t.taskDate, t.taskTime, tt.taskType";
            
            $tasksStmt = $conn->prepare($tasksQuery);
            $tasksStmt->bind_param("ii", $campusId, $adminTypeId);
            $tasksStmt->execute();
            $tasksResult = $tasksStmt->get_result();
            
            if ($tasksResult) {
                while ($row = $tasksResult->fetch_assoc()) {
                    // 格式化日期显示
                    $formattedDate = '';
                    $taskType = $row['taskType'];
                    $taskDate = $row['taskDate'];
                    
                    switch ($taskType) {
                        case '每周':
                            $weekMap = ['1' => '周一', '2' => '周二', '3' => '周三', '4' => '周四', '5' => '周五', '6' => '周六', '7' => '周日'];
                            $formattedDate = $weekMap[$taskDate] ?? $taskDate;
                            break;
                        case '每月':
                            $formattedDate = $taskDate . '号';
                            break;
                        case '每年':
                            if (strlen($taskDate) == 4) {
                                $month = substr($taskDate, 0, 2);
                                $day = substr($taskDate, 2, 2);
                                $formattedDate = ltrim($month, '0') . '月' . ltrim($day, '0') . '日';
                            } else {
                                $formattedDate = $taskDate;
                            }
                            break;
                        case '仅一次':
                            if (strlen($taskDate) == 8) {
                                $year = substr($taskDate, 0, 4);
                                $month = substr($taskDate, 4, 2);
                                $day = substr($taskDate, 6, 2);
                                $formattedDate = $year . '-' . $month . '-' . $day;
                            } else {
                                $formattedDate = $taskDate;
                            }
                            break;
                        case '每天':
                            $formattedDate = '每天';
                            break;
                        default:
                            $formattedDate = $taskDate;
                    }
                    
                    // 格式化时间显示
                    $formattedTime = '';
                    if (!empty($row['taskTime'])) {
                        $formattedTime = date('H:i', strtotime($row['taskTime']));
                    }
                    
                    $row['formattedDate'] = $formattedDate;
                    $row['formattedTime'] = $formattedTime;
                    $tasks[] = $row;
                }
                $tasksResult->free();
            }
            $tasksStmt->close();
            
            echo json_encode($tasks);
            $conn->close();
            exit();
    }
}

// 获取当前校区名称
$campusName = '';
$campusResult = $conn->query("SELECT campusName FROM campus_info WHERE id = $adminCampusId");
if ($campusResult && $campusResult->num_rows > 0) {
    $campusRow = $campusResult->fetch_assoc();
    $campusName = $campusRow['campusName'];
    $campusResult->free();
}

// 处理筛选参数
$filter = [
    'adminId' => isset($_POST['filter_adminId']) && is_numeric($_POST['filter_adminId']) ? intval($_POST['filter_adminId']) : 0,
    'selectedDate' => isset($_POST['selectedDate']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['selectedDate']) ? $_POST['selectedDate'] : date('Y-m-d'),
    'taskType' => isset($_POST['filter_taskType']) ? $_POST['filter_taskType'] : ''
];

// 处理筛选提交
if (isset($_POST['apply_filters'])) {
    // 验证并更新筛选条件
    if (isset($_POST['filter_adminId']) && is_numeric($_POST['filter_adminId'])) {
        $filter['adminId'] = intval($_POST['filter_adminId']);
    }
    if (isset($_POST['selectedDate']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['selectedDate'])) {
        $filter['selectedDate'] = $_POST['selectedDate'];
    }
    if (isset($_POST['filter_taskType'])) {
        $filter['taskType'] = $_POST['filter_taskType'];
    }
}

// 清除筛选
if (isset($_POST['clear_filters'])) {
    $filter = [
        'adminId' => 0,
        'selectedDate' => date('Y-m-d'),
        'taskType' => ''
    ];
}

// 处理分页参数
$page = isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? intval($_GET['page']) : 1;
$pageSize = 20; // 每页显示20条
$offset = ($page - 1) * $pageSize;

// 预加载下拉框数据
$adminOptions = []; // 本校区adminType>=10的管理员
$taskTypeOptions = []; // 任务类型选项
$availableTasks = []; // 可分配的任务（本校区和公共任务，排除已分配）

// 获取本校区adminType>=10的管理员
$adminQuery = "SELECT id, adminName, adminType 
               FROM admin_info 
               WHERE campusId = ? AND adminType >= 10 AND isHide = 0 
               ORDER BY adminName ASC";
$adminStmt = $conn->prepare($adminQuery);
if (!$adminStmt) {
    die("SQL准备失败: " . $conn->error);
}
$adminStmt->bind_param("i", $adminCampusId);
$adminStmt->execute();
$adminResult = $adminStmt->get_result();

if ($adminResult) {
    while ($row = $adminResult->fetch_assoc()) {
        $adminOptions[] = $row;
    }
    $adminResult->free();
} else {
    error_log("获取管理员列表失败: " . $conn->error);
}
$adminStmt->close();

// 获取所有任务类型
$taskTypeQuery = "SELECT DISTINCT taskType 
                  FROM tasks_type 
                  ORDER BY 
                      CASE taskType 
                          WHEN '每天' THEN 1 
                          WHEN '每周' THEN 2 
                          WHEN '每月' THEN 3 
                          WHEN '每年' THEN 4 
                          WHEN '仅一次' THEN 5 
                          ELSE 6 
                      END ASC";
$taskTypeResult = $conn->query($taskTypeQuery);

if ($taskTypeResult) {
    while ($row = $taskTypeResult->fetch_assoc()) {
        $taskTypeOptions[] = $row['taskType'];
    }
    $taskTypeResult->free();
} else {
    error_log("获取任务类型失败: " . $conn->error);
}

// 获取目标管理员的adminType（用于筛选任务）
$targetAdminType = 0;
if ($filter['adminId'] > 0) {
    $adminTypeQuery = "SELECT adminType FROM admin_info WHERE id = ?";
    $adminTypeStmt = $conn->prepare($adminTypeQuery);
    $adminTypeStmt->bind_param("i", $filter['adminId']);
    $adminTypeStmt->execute();
    $adminTypeResult = $adminTypeStmt->get_result();
    
    if ($adminTypeResult && $adminTypeResult->num_rows > 0) {
        $adminTypeRow = $adminTypeResult->fetch_assoc();
        $targetAdminType = $adminTypeRow['adminType'];
    }
    $adminTypeStmt->close();
}

// 获取可分配任务时排除已分配任务
// 1. 先获取当前筛选管理员已分配的任务ID
$assignedTaskIds = [];
$targetAdminId = $filter['adminId'] > 0 ? $filter['adminId'] : ($adminOptions[0]['id'] ?? 0); // 目标管理员ID

if ($targetAdminId > 0) {
    $assignedQuery = "SELECT tasksId FROM task_assignment WHERE adminId = ?";
    $assignedStmt = $conn->prepare($assignedQuery);
    $assignedStmt->bind_param("i", $targetAdminId);
    $assignedStmt->execute();
    $assignedResult = $assignedStmt->get_result();
    
    if ($assignedResult) {
        while ($row = $assignedResult->fetch_assoc()) {
            $assignedTaskIds[] = $row['tasksId']; // 收集已分配的任务ID
        }
        $assignedResult->free();
    }
    $assignedStmt->close();
}

// 2. 查询可分配任务（本校区+公共任务，排除已分配的任务ID）
$tasksQuery = "SELECT t.id, t.taskDescription, tt.taskType, ci.campusName, ci.id as campusId, 
                      t.taskRank, t.taskDate, t.taskTime, t.adminTypeNo
               FROM tasks_info t
               LEFT JOIN tasks_type tt ON t.taskTypeId = tt.id
               LEFT JOIN campus_info ci ON t.campusId = ci.id
               WHERE (t.campusId = ? OR t.campusId = 1)
               AND (t.adminTypeNo IS NULL OR t.adminTypeNo = ?)";

// 若有已分配任务ID，追加排除条件
if (!empty($assignedTaskIds)) {
    $tasksQuery .= " AND t.id NOT IN (" . implode(',', array_fill(0, count($assignedTaskIds), '?')) . ")";
}

$tasksQuery .= " ORDER BY t.taskDate, t.taskTime, tt.taskType";

$tasksStmt = $conn->prepare($tasksQuery);
if (!$tasksStmt) {
    die("SQL准备失败: " . $conn->error);
}

// 绑定参数（校区ID + 管理员类型 + 已分配任务ID）
$bindParams = [$adminCampusId, $targetAdminType];
$paramTypes = 'ii';
if (!empty($assignedTaskIds)) {
    $bindParams = array_merge($bindParams, $assignedTaskIds);
    $paramTypes .= str_repeat('i', count($assignedTaskIds)); // 所有任务ID都是int类型
}

// 参数引用转换（解决bind_param引用警告）
$refs = [];
foreach ($bindParams as $key => $value) {
    $refs[$key] = &$bindParams[$key];
}
call_user_func_array([$tasksStmt, 'bind_param'], array_merge([$paramTypes], $refs));

$tasksStmt->execute();
$tasksResult = $tasksStmt->get_result();

if ($tasksResult) {
    while ($row = $tasksResult->fetch_assoc()) {
        // 格式化日期显示
        $formattedDate = '';
        $taskType = $row['taskType'];
        $taskDate = $row['taskDate'];
        
        switch ($taskType) {
            case '每周':
                $weekMap = ['1' => '周一', '2' => '周二', '3' => '周三', '4' => '周四', '5' => '周五', '6' => '周六', '7' => '周日'];
                $formattedDate = $weekMap[$taskDate] ?? $taskDate;
                break;
            case '每月':
                $formattedDate = $taskDate . '号';
                break;
            case '每年':
                if (strlen($taskDate) == 4) {
                    $month = substr($taskDate, 0, 2);
                    $day = substr($taskDate, 2, 2);
                    $formattedDate = ltrim($month, '0') . '月' . ltrim($day, '0') . '日';
                } else {
                    $formattedDate = $taskDate;
                }
                break;
            case '仅一次':
                if (strlen($taskDate) == 8) {
                    $year = substr($taskDate, 0, 4);
                    $month = substr($taskDate, 4, 2);
                    $day = substr($taskDate, 6, 2);
                    $formattedDate = $year . '-' . $month . '-' . $day;
                } else {
                    $formattedDate = $taskDate;
                }
                break;
            case '每天':
                $formattedDate = '每天';
                break;
            default:
                $formattedDate = $taskDate;
        }
        
        // 格式化时间显示
        $formattedTime = '';
        if (!empty($row['taskTime'])) {
            $formattedTime = date('H:i', strtotime($row['taskTime']));
        }
        
        $row['formattedDate'] = $formattedDate;
        $row['formattedTime'] = $formattedTime;
        $availableTasks[] = $row;
    }
    $tasksResult->free();
} else {
    error_log("获取可分配任务失败: " . $conn->error);
}
$tasksStmt->close();

// 处理批量添加任务分配
if (isset($_POST['action']) && $_POST['action'] == 'add_assignment') {
    $adminId = intval($_POST['adminId']);
    $taskIds = isset($_POST['taskIds']) ? array_map('intval', $_POST['taskIds']) : [];
    $remark = trim($_POST['remark']);
    
    // 验证
    if ($adminId <= 0 || empty($taskIds)) {
        echo "请选择有效的管理员和至少一个任务";
        exit();
    }
    
    // 检查管理员是否属于本校区
    $adminCheckStmt = $conn->prepare("SELECT id FROM admin_info WHERE id = ? AND campusId = ? AND adminType >= 10");
    $adminCheckStmt->bind_param("ii", $adminId, $adminCampusId);
    $adminCheckStmt->execute();
    $adminCheckResult = $adminCheckStmt->get_result();
    
    if ($adminCheckResult->num_rows == 0) {
        echo "您只能为本校区管理员分配任务";
        $adminCheckStmt->close();
        exit();
    }
    $adminCheckStmt->close();
    
    // 获取管理员类型，用于验证任务权限
    $adminType = 0;
    $getAdminTypeStmt = $conn->prepare("SELECT adminType FROM admin_info WHERE id = ?");
    $getAdminTypeStmt->bind_param("i", $adminId);
    $getAdminTypeStmt->execute();
    $adminTypeResult = $getAdminTypeStmt->get_result();
    if ($adminTypeResult && $adminTypeResult->num_rows > 0) {
        $adminTypeRow = $adminTypeResult->fetch_assoc();
        $adminType = $adminTypeRow['adminType'];
    }
    $getAdminTypeStmt->close();
    
    // 检查任务是否可分配（本校区或公共任务）并验证是否已分配
    $successCount = 0;
    $errorCount = 0;
    $duplicateCount = 0;
    $noPermissionCount = 0;
    
    foreach ($taskIds as $tasksId) {
        // 检查任务是否有效且当前管理员有权限执行
        $taskCheckStmt = $conn->prepare("SELECT id FROM tasks_info WHERE id = ? AND (campusId = ? OR campusId = 1) AND (adminTypeNo IS NULL OR adminTypeNo = ?)");
        $taskCheckStmt->bind_param("iii", $tasksId, $adminCampusId, $adminType);
        $taskCheckStmt->execute();
        $taskCheckResult = $taskCheckStmt->get_result();
        
        if ($taskCheckResult->num_rows == 0) {
            $noPermissionCount++;
            $taskCheckStmt->close();
            continue;
        }
        $taskCheckStmt->close();
        
        // 检查是否已分配
        $checkStmt = $conn->prepare("SELECT id FROM task_assignment WHERE adminId = ? AND tasksId = ?");
        $checkStmt->bind_param("ii", $adminId, $tasksId);
        $checkStmt->execute();
        $checkResult = $checkStmt->get_result();
        
        if ($checkResult->num_rows > 0) {
            $duplicateCount++;
            $checkStmt->close();
            continue;
        }
        $checkStmt->close();
        
        // 插入分配记录
        $insertStmt = $conn->prepare("INSERT INTO task_assignment (adminId, tasksId, remark) VALUES (?, ?, ?)");
        $insertStmt->bind_param("iis", $adminId, $tasksId, $remark);
        $result = $insertStmt->execute();
        
        if ($result) {
            $successCount++;
        } else {
            $errorCount++;
            error_log("分配任务失败: " . $insertStmt->error);
        }
        
        $insertStmt->close();
    }
    
    // 构建结果消息
    $resultMsg = [];
    if ($successCount > 0) $resultMsg[] = "成功分配 {$successCount} 个任务";
    if ($duplicateCount > 0) $resultMsg[] = "{$duplicateCount} 个任务已分配过，未重复分配";
    if ($noPermissionCount > 0) $resultMsg[] = "{$noPermissionCount} 个任务不适用于该管理员";
    if ($errorCount > 0) $resultMsg[] = "{$errorCount} 个任务分配失败";
    
    echo implode("；", $resultMsg);
    $conn->close();
    exit();
}

// 处理删除任务分配
if (isset($_POST['action']) && $_POST['action'] == 'delete') {
    $id = intval($_POST['id']);
    
    // 检查分配记录是否存在且属于本校区
    $checkStmt = $conn->prepare("
        SELECT ta.id 
        FROM task_assignment ta
        LEFT JOIN admin_info ai ON ta.adminId = ai.id
        WHERE ta.id = ? AND ai.campusId = ?
    ");
    $checkStmt->bind_param("ii", $id, $adminCampusId);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    
    if ($checkResult->num_rows == 0) {
        echo "您没有权限删除此分配记录";
        $checkStmt->close();
        $conn->close();
        exit();
    }
    $checkStmt->close();
    
    // 执行删除
    $deleteStmt = $conn->prepare("DELETE FROM task_assignment WHERE id = ?");
    $deleteStmt->bind_param("i", $id);
    $result = $deleteStmt->execute();
    
    echo $result ? "success" : "删除失败：" . $deleteStmt->error;
    
    $deleteStmt->close();
    $conn->close();
    exit();
}

// 获取指定管理员在指定日期的任务列表
$assignments = [];
$totalRecords = 0;

// 构建查询条件
$whereClauses = [];
$params = [];
$paramTypes = '';

// 校区筛选：只能查看本校区人员的任务分配
$whereClauses[] = "ai.campusId = ?";
$params[] = $adminCampusId;
$paramTypes .= 'i';

// 管理员筛选
if ($filter['adminId'] > 0) {
    $whereClauses[] = "ta.adminId = ?";
    $params[] = $filter['adminId'];
    $paramTypes .= 'i';
}

// 任务类型筛选
if (!empty($filter['taskType'])) {
    $whereClauses[] = "tt.taskType = ?";
    $params[] = $filter['taskType'];
    $paramTypes .= 's';
}

// 日期筛选（根据任务类型判断）
$hasDateFilter = false;
if ($filter['adminId'] > 0) {
    $hasDateFilter = true;
    $selectedDate = $filter['selectedDate'];
    $selectedTimestamp = strtotime($selectedDate);
    $selectedWeekday = date('N', $selectedTimestamp); // 1=周一, 7=周日
    $selectedDay = date('d', $selectedTimestamp);
    $selectedMonthDay = date('md', $selectedTimestamp);
    $selectedYmd = date('Ymd', $selectedTimestamp);
    
    // 构建日期条件子查询
    $whereClauses[] = "
        (
            -- 每天的任务
            (tt.taskType = '每天') OR
            
            -- 每周的任务
            (tt.taskType = '每周' AND ti.taskDate = ?) OR
            
            -- 每月的任务
            (tt.taskType = '每月' AND ti.taskDate = ?) OR
            
            -- 每年的任务
            (tt.taskType = '每年' AND ti.taskDate = ?) OR
            
            -- 一次性任务
            (tt.taskType = '仅一次' AND ti.taskDate = ?)
        )
    ";
    $params[] = $selectedWeekday;
    $params[] = $selectedDay;
    $params[] = $selectedMonthDay;
    $params[] = $selectedYmd;
    $paramTypes .= 'iiii';
}

// 组合WHERE子句
$whereSql = '';
if (!empty($whereClauses)) {
    $whereSql = "WHERE " . implode(" AND ", $whereClauses);
}

// 计算总记录数
$countSql = "
    SELECT COUNT(*) as total 
    FROM task_assignment_view ta
    LEFT JOIN admin_info ai ON ta.adminId = ai.id
    LEFT JOIN tasks_type tt ON ta.taskTypeId = tt.id
    LEFT JOIN tasks_info ti ON ta.tasksId = ti.id
    $whereSql
";

if (empty($params)) {
    $countResult = $conn->query($countSql);
} else {
    $countStmt = $conn->prepare($countSql);
    // 计数查询参数引用转换
    $countRefs = [];
    foreach ($params as $key => $value) {
        $countRefs[$key] = &$params[$key];
    }
    call_user_func_array([$countStmt, 'bind_param'], array_merge([$paramTypes], $countRefs));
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

// 获取任务分配列表
if ($totalRecords > 0) {
    $sql = "
        SELECT ta.*, tt.taskType, ai.adminName, ti.taskDate, ti.taskTime,
               ti.taskDescription, ti.taskRank, ti.campusId, ci.campusName
        FROM task_assignment_view ta
        LEFT JOIN admin_info ai ON ta.adminId = ai.id
        LEFT JOIN tasks_type tt ON ta.taskTypeId = tt.id
        LEFT JOIN tasks_info ti ON ta.tasksId = ti.id
        LEFT JOIN campus_info ci ON ti.campusId = ci.id
        $whereSql
        ORDER BY ti.taskDate, ti.taskTime, tt.taskType, ta.id
        LIMIT ?, ?
    ";
    
    // 单独处理分页参数
    $paginationParams = $params; // 复制原筛选参数
    $paginationParams[] = $offset;
    $paginationParams[] = $pageSize;
    $paginationParamTypes = $paramTypes . 'ii'; // 追加分页参数类型（int）
    
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log("获取任务分配列表SQL预处理失败: " . $conn->error . " SQL: " . $sql);
    } else {
        // 分页查询参数引用转换
        $paginationRefs = [];
        foreach ($paginationParams as $key => $value) {
            $paginationRefs[$key] = &$paginationParams[$key];
        }
        call_user_func_array([$stmt, 'bind_param'], array_merge([$paginationParamTypes], $paginationRefs));
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                // 格式化任务日期显示
                $formattedDate = '';
                $taskType = $row['taskType'];
                $taskDate = $row['taskDate'];
                
                switch ($taskType) {
                    case '每周':
                        $weekMap = ['1' => '周一', '2' => '周二', '3' => '周三', '4' => '周四', '5' => '周五', '6' => '周六', '7' => '周日'];
                        $formattedDate = $weekMap[$taskDate] ?? $taskDate;
                        break;
                    case '每月':
                        $formattedDate = $taskDate . '号';
                        break;
                    case '每年':
                        if (strlen($taskDate) == 4) {
                            $month = substr($taskDate, 0, 2);
                            $day = substr($taskDate, 2, 2);
                            $formattedDate = ltrim($month, '0') . '月' . ltrim($day, '0') . '日';
                        } else {
                            $formattedDate = $taskDate;
                        }
                        break;
                    case '仅一次':
                        if (strlen($taskDate) == 8) {
                            $year = substr($taskDate, 0, 4);
                            $month = substr($taskDate, 4, 2);
                            $day = substr($taskDate, 6, 2);
                            $formattedDate = $year . '-' . $month . '-' . $day;
                        } else {
                            $formattedDate = $taskDate;
                        }
                        break;
                    case '每天':
                        $formattedDate = '每天';
                        break;
                    default:
                        $formattedDate = $taskDate;
                }
                
                // 格式化任务时间显示
                $formattedTime = '';
                if (!empty($row['taskTime'])) {
                    $formattedTime = date('H:i', strtotime($row['taskTime']));
                }
                
                $row['formattedDate'] = $formattedDate;
                $row['formattedTime'] = $formattedTime;
                
                $assignments[] = $row;
            }
            $result->free();
        } else {
            error_log("获取任务分配列表失败: " . $conn->error);
        }
        $stmt->close();
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>任务分配管理</title>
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
            /* 弹窗核心样式 */
            .modal-backdrop {
                z-index: 9998 !important;
                position: absolute !important;
                inset: 0 !important;
                background-color: rgba(0, 0, 0, 0.5) !important;
                backdrop-filter: blur(2px);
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
                width: 100% !important;
                max-width: 768px !important;
            }
            /* 按钮统一样式 */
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
            /* 其他工具类 */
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
            .task-checkbox-item {
                @apply flex items-start p-3 border border-gray-100 rounded-lg mb-2 hover:bg-gray-50 transition-colors;
            }
            .task-checkbox-item:hover {
                @apply border-primary/30;
            }
            .task-checkbox-item.selected {
                @apply bg-primary/5 border-primary/50;
            }
            .task-group-header {
                @apply font-medium text-gray-800 mb-2 mt-4;
            }
            .task-meta {
                @apply text-xs text-gray-500 flex flex-wrap gap-x-3 gap-y-1 mt-1;
            }
            .time-tag {
                @apply inline-flex items-center;
            }
            .time-tag i {
                @apply mr-1 text-gray-400;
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
                <h1 class="text-xl font-semibold text-dark">任务分配管理</h1>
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
        <!-- 筛选区域 -->
        <div class="bg-white rounded-lg p-4 mb-6 shadow-sm">
            <form id="filterForm" method="post" class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div>
                    <label for="filter_adminId" class="block text-sm font-medium text-gray-700 mb-1">管理员 <span class="text-danger">*</span></label>
                    <select id="filter_adminId" name="filter_adminId" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200" required>
                        <option value="">请选择管理员</option>
                        <?php foreach ($adminOptions as $admin): ?>
                        <option value="<?php echo $admin['id']; ?>" <?php echo ($filter['adminId'] == $admin['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($admin['adminName']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div>
                    <label for="selectedDate" class="block text-sm font-medium text-gray-700 mb-1">查询日期 <span class="text-danger">*</span></label>
                    <input type="date" id="selectedDate" name="selectedDate" value="<?php echo htmlspecialchars($filter['selectedDate']); ?>" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200" required>
                </div>
                
                <div>
                    <label for="filter_taskType" class="block text-sm font-medium text-gray-700 mb-1">任务类型</label>
                    <select id="filter_taskType" name="filter_taskType" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200">
                        <option value="">全部类型</option>
                        <?php foreach ($taskTypeOptions as $type): ?>
                        <option value="<?php echo htmlspecialchars($type); ?>" <?php echo ($filter['taskType'] == $type) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($type); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="md:col-span-3 flex justify-end space-x-3 pt-2">
                    <button type="submit" name="apply_filters" class="btn btn-primary flex items-center">
                        <i class="fa fa-filter mr-2"></i>
                        <span>查询任务</span>
                    </button>
                    <button type="submit" name="clear_filters" class="btn btn-secondary flex items-center">
                        <i class="fa fa-refresh mr-2"></i>
                        <span>清除筛选</span>
                    </button>
                    <!-- 添加按钮 -->
                    <button id="addBtn" type="button" class="btn btn-success flex items-center ml-auto" <?php echo empty($adminOptions) || empty($availableTasks) ? 'disabled title="没有可分配的管理员或任务"' : ''; ?>>
                        <i class="fa fa-plus mr-2"></i>
                        <span>分配新任务</span>
                    </button>
                </div>
            </form>
        </div>

        <!-- 当前筛选条件显示 -->
        <div class="mb-4 flex flex-wrap gap-2">
            <?php if ($filter['adminId'] > 0): ?>
                <?php 
                $adminName = '未知管理员';
                foreach ($adminOptions as $admin) {
                    if ($admin['id'] == $filter['adminId']) {
                        $adminName = $admin['adminName'];
                        break;
                    }
                }
                ?>
                <span class="inline-flex items-center px-3 py-1 rounded-full text-sm bg-primary/10 text-primary">
                    管理员: <?php echo htmlspecialchars($adminName); ?>
                    <button class="ml-1 text-primary hover:text-primary/80" onclick="removeFilter('adminId')">
                        <i class="fa fa-times-circle"></i>
                    </button>
                </span>
            <?php endif; ?>
            
            <span class="inline-flex items-center px-3 py-1 rounded-full text-sm bg-primary/10 text-primary">
                查询日期: <?php echo htmlspecialchars($filter['selectedDate']); ?>
                <?php if ($filter['selectedDate']): ?>
                    (<?php 
                    $weekMap = ['1' => '一', '2' => '二', '3' => '三', '4' => '四', '5' => '五', '6' => '六', '7' => '日'];
                    echo '星期' . $weekMap[date('N', strtotime($filter['selectedDate'])) ?? ''];
                    ?>)
                <?php endif; ?>
                <button class="ml-1 text-primary hover:text-primary/80" onclick="resetDate()">
                    <i class="fa fa-times-circle"></i>
                </button>
            </span>
            
            <?php if (!empty($filter['taskType'])): ?>
            <span class="inline-flex items-center px-3 py-1 rounded-full text-sm bg-primary/10 text-primary">
                任务类型: <?php echo htmlspecialchars($filter['taskType']); ?>
                <button class="ml-1 text-primary hover:text-primary/80" onclick="removeFilter('taskType')">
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
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">管理员</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">校区</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">任务类型</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">任务内容</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">日期</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">时间</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">任务等级</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">备注</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($assignments)): ?>
                            <tr>
                                <td colspan="10" class="px-6 py-10 text-center text-gray-500">
                                    <i class="fa fa-inbox text-3xl mb-2"></i>
                                    <p><?php echo ($filter['adminId'] > 0) ? '该管理员在所选日期没有任务' : '请选择管理员和日期查询任务'; ?></p>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($assignments as $assignment): ?>
                                <tr class="hover:bg-gray-50 transition-colors duration-150">
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo $assignment['id']; ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo htmlspecialchars($assignment['adminName'] ?? '-'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <?php 
                                        $campusTagClass = $assignment['campusId'] == 1 ? 'campus-public' : 'campus-own';
                                        $campusText = $assignment['campusId'] == 1 ? '公共任务' : $assignment['campusName'] ?? '本校区';
                                        ?>
                                        <span class="campus-tag <?php echo $campusTagClass; ?>"><?php echo $campusText; ?></span>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo htmlspecialchars($assignment['taskType'] ?? '-'); ?></td>
                                    <td class="px-6 py-4 text-sm text-gray-500 max-w-xs truncate"><?php echo htmlspecialchars($assignment['taskDescription'] ?? '-'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo htmlspecialchars($assignment['formattedDate'] ?? '-'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo htmlspecialchars($assignment['formattedTime'] ?? '-'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <?php 
                                        $rank = $assignment['taskRank'] ?? 0;
                                        $rankColor = 'bg-gray-100 text-gray-800';
                                        if ($rank >= 5) $rankColor = 'bg-danger text-white';
                                        else if ($rank >= 3) $rankColor = 'bg-warning text-white';
                                        else if ($rank >= 1) $rankColor = 'bg-success text-white';
                                        ?>
                                        <span class="rank-badge <?php echo $rankColor; ?>"><?php echo $rank; ?></span>
                                    </td>
                                    <td class="px-6 py-4 text-sm text-gray-500 max-w-xs truncate"><?php echo htmlspecialchars($assignment['remark'] ?? '-'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                        <button class="delete-btn text-danger hover:text-danger/80 transition-colors duration-200" type="button" data-id="<?php echo $assignment['id']; ?>" data-name="<?php echo htmlspecialchars(substr($assignment['taskDescription'], 0, 20) . '...'); ?>">
                                            <i class="fa fa-trash mr-1"></i>删除
                                        </button>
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

    <!-- 分配任务弹窗 -->
    <div id="modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="modal-backdrop"></div>
        <!-- 内容层 -->
        <div id="modalContent" class="relative bg-white rounded-lg shadow-xl modal-content transform transition-all duration-300 scale-95 opacity-0">
            <div class="p-5 border-b border-gray-200 flex justify-between items-center">
                <h3 id="modalTitle" class="text-lg font-semibold text-gray-900">分配新任务</h3>
                <button id="closeModal" type="button" class="text-gray-400 hover:text-gray-500 focus:outline-none transition-colors">
                    <i class="fa fa-times text-xl"></i>
                </button>
            </div>
            <div class="p-5">
                <form id="modalForm">
                    <input type="hidden" id="assignmentId">
                    
                    <div class="mb-4">
                        <label for="adminId" class="block text-sm font-medium text-gray-700 mb-1">管理员 <span class="text-danger">*</span></label>
                        <select id="adminId" name="adminId" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200" required>
                            <option value="">请选择管理员</option>
                            <?php foreach ($adminOptions as $admin): ?>
                            <option value="<?php echo $admin['id']; ?>" <?php echo ($filter['adminId'] == $admin['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($admin['adminName']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-2">
                            选择任务 <span class="text-danger">*</span>
                            <span id="selectedTaskCount" class="ml-2 text-sm text-gray-500">已选择: 0 个任务</span>
                        </label>
                        
                        <!-- 任务过滤 -->
                        <div class="mb-3">
                            <input type="text" id="taskSearch" placeholder="搜索任务..." class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200">
                        </div>
                        
                        <!-- 任务类型分组 -->
                        <div class="max-h-96 overflow-y-auto pr-2" id="taskContainer">
                            <?php 
                            // 按任务类型分组
                            $tasksByType = [];
                            foreach ($availableTasks as $task) {
                                $type = $task['taskType'];
                                if (!isset($tasksByType[$type])) {
                                    $tasksByType[$type] = [];
                                }
                                $tasksByType[$type][] = $task;
                            }
                            
                            // 按任务类型顺序显示
                            $sortedTypes = ['每天', '每周', '每月', '每年', '仅一次'];
                            foreach ($sortedTypes as $type) {
                                if (isset($tasksByType[$type])) {
                            ?>
                                <div class="task-type-group">
                                    <div class="task-group-header">
                                        <i class="fa fa-caret-right mr-1 toggle-icon" data-type="<?php echo htmlspecialchars($type); ?>"></i>
                                        <?php echo htmlspecialchars($type); ?> (<?php echo count($tasksByType[$type]); ?>)
                                    </div>
                                    <div class="task-group-content" data-type="<?php echo htmlspecialchars($type); ?>">
                                        <?php foreach ($tasksByType[$type] as $task): ?>
                                            <div class="task-checkbox-item" data-task-id="<?php echo $task['id']; ?>">
                                                <input type="checkbox" id="task_<?php echo $task['id']; ?>" name="taskIds[]" value="<?php echo $task['id']; ?>" class="mt-1 mr-3 task-checkbox">
                                                <label for="task_<?php echo $task['id']; ?>" class="flex-1 cursor-pointer">
                                                    <div class="flex flex-col">
                                                        <span class="text-sm font-medium text-gray-900"><?php echo htmlspecialchars($task['taskDescription']); ?></span>
                                                        <div class="task-meta">
                                                            <?php 
                                                            $campusTagClass = $task['campusId'] == 1 ? 'campus-public' : 'campus-own';
                                                            $campusText = $task['campusId'] == 1 ? '公共任务' : $task['campusName'] ?? '本校区';
                                                            ?>
                                                            <span class="campus-tag <?php echo $campusTagClass; ?>"><?php echo $campusText; ?></span>
                                                            
                                                            <span class="time-tag">
                                                                <i class="fa fa-calendar-o"></i>
                                                                <span><?php echo htmlspecialchars($task['formattedDate']); ?></span>
                                                            </span>
                                                            
                                                            <span class="time-tag">
                                                                <i class="fa fa-clock-o"></i>
                                                                <span><?php echo htmlspecialchars($task['formattedTime'] ?: '无时间'); ?></span>
                                                            </span>
                                                            
                                                            <?php 
                                                            $rank = $task['taskRank'] ?? 0;
                                                            $rankColor = 'bg-gray-100 text-gray-800';
                                                            if ($rank >= 5) $rankColor = 'bg-danger text-white';
                                                            else if ($rank >= 3) $rankColor = 'bg-warning text-white';
                                                            else if ($rank >= 1) $rankColor = 'bg-success text-white';
                                                            ?>
                                                            <span class="rank-badge <?php echo $rankColor; ?>">等级: <?php echo $rank; ?></span>
                                                        </div>
                                                    </div>
                                                </label>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php 
                                }
                            }
                            
                            // 显示其他类型任务
                            foreach ($tasksByType as $type => $tasks) {
                                if (!in_array($type, $sortedTypes)) {
                            ?>
                                <div class="task-type-group">
                                    <div class="task-group-header">
                                        <i class="fa fa-caret-right mr-1 toggle-icon" data-type="<?php echo htmlspecialchars($type); ?>"></i>
                                        <?php echo htmlspecialchars($type); ?> (<?php echo count($tasks); ?>)
                                    </div>
                                    <div class="task-group-content" data-type="<?php echo htmlspecialchars($type); ?>">
                                        <?php foreach ($tasks as $task): ?>
                                            <div class="task-checkbox-item" data-task-id="<?php echo $task['id']; ?>">
                                                <input type="checkbox" id="task_<?php echo $task['id']; ?>" name="taskIds[]" value="<?php echo $task['id']; ?>" class="mt-1 mr-3 task-checkbox">
                                                <label for="task_<?php echo $task['id']; ?>" class="flex-1 cursor-pointer">
                                                    <div class="flex flex-col">
                                                        <span class="text-sm font-medium text-gray-900"><?php echo htmlspecialchars($task['taskDescription']); ?></span>
                                                        <div class="task-meta">
                                                            <?php 
                                                            $campusTagClass = $task['campusId'] == 1 ? 'campus-public' : 'campus-own';
                                                            $campusText = $task['campusId'] == 1 ? '公共任务' : $task['campusName'] ?? '本校区';
                                                            ?>
                                                            <span class="campus-tag <?php echo $campusTagClass; ?>"><?php echo $campusText; ?></span>
                                                            
                                                            <span class="time-tag">
                                                                <i class="fa fa-calendar-o"></i>
                                                                <span><?php echo htmlspecialchars($task['formattedDate']); ?></span>
                                                            </span>
                                                            
                                                            <span class="time-tag">
                                                                <i class="fa fa-clock-o"></i>
                                                                <span><?php echo htmlspecialchars($task['formattedTime'] ?: '无时间'); ?></span>
                                                            </span>
                                                            
                                                            <?php 
                                                            $rank = $task['taskRank'] ?? 0;
                                                            $rankColor = 'bg-gray-100 text-gray-800';
                                                            if ($rank >= 5) $rankColor = 'bg-danger text-white';
                                                            else if ($rank >= 3) $rankColor = 'bg-warning text-white';
                                                            else if ($rank >= 1) $rankColor = 'bg-success text-white';
                                                            ?>
                                                            <span class="rank-badge <?php echo $rankColor; ?>">等级: <?php echo $rank; ?></span>
                                                        </div>
                                                    </div>
                                                </label>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php 
                                }
                            }
                            
                            // 若无可分配任务，显示提示
                            if (empty($availableTasks)):
                            ?>
                                <div class="text-center py-6 text-gray-500">
                                    <i class="fa fa-inbox text-3xl mb-2"></i>
                                    <p>当前管理员暂无未分配的任务</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <div class="mb-5">
                        <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                        <textarea id="remark" name="remark" rows="3" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200" placeholder="请输入备注信息（将应用于所有选中的任务）"></textarea>
                    </div>
                    
                    <div class="flex justify-end space-x-3">
                        <button type="button" id="cancelBtn" class="btn btn-secondary">
                            取消
                        </button>
                        <button type="submit" class="btn btn-primary" <?php echo empty($availableTasks) ? 'disabled' : ''; ?>>
                            <i class="fa fa-check mr-1"></i>确认分配
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- 提示消息 -->
    <div id="toast" class="fixed top-20 right-4 z-60 px-4 py-3 rounded-md shadow-lg transform transition-all duration-300 translate-x-full opacity-0 flex items-center max-w-xs">
        <i id="toastIcon" class="mr-2"></i>
        <span id="toastMessage"></span>
    </div>

    <script>
        // DOM元素缓存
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
            assignmentIdInput: document.getElementById('assignmentId'),
            adminIdSelect: document.getElementById('adminId'),
            remarkInput: document.getElementById('remark'),
            filterForm: document.getElementById('filterForm'),
            filterAdminId: document.getElementById('filter_adminId'),
            filterTaskType: document.getElementById('filter_taskType'),
            selectedDate: document.getElementById('selectedDate'),
            body: document.body,
            taskSearch: document.getElementById('taskSearch'),
            selectedTaskCount: document.getElementById('selectedTaskCount'),
            taskCheckboxes: document.querySelectorAll('.task-checkbox'),
            taskItems: document.querySelectorAll('.task-checkbox-item'),
            toggleIcons: document.querySelectorAll('.toggle-icon'),
            taskGroups: document.querySelectorAll('.task-group-content'),
            taskContainer: document.getElementById('taskContainer')
        };

        // 初始化任务分组状态（默认折叠）
        function initTaskGroups() {
            // 先移除所有旧的事件监听器
            document.querySelectorAll('.toggle-icon').forEach(icon => {
                const newIcon = icon.cloneNode(true);
                icon.parentNode.replaceChild(newIcon, icon);
            });
            
            dom.taskGroups = document.querySelectorAll('.task-group-content');
            dom.toggleIcons = document.querySelectorAll('.toggle-icon');
            
            dom.taskGroups.forEach(group => {
                group.style.display = 'none';
            });
            
            // 默认展开第一个分组
            if (dom.taskGroups.length > 0) {
                dom.taskGroups[0].style.display = 'block';
                const firstType = dom.taskGroups[0].getAttribute('data-type');
                document.querySelector(`.toggle-icon[data-type="${firstType}"]`).className = 'fa fa-caret-down mr-1 toggle-icon';
            }
            
            // 重新绑定事件
            bindToggleEvents();
        }

        // 绑定任务分组折叠/展开事件
        function bindToggleEvents() {
            dom.toggleIcons.forEach(icon => {
                icon.addEventListener('click', function() {
                    const type = this.getAttribute('data-type');
                    const content = document.querySelector(`.task-group-content[data-type="${type}"]`);
                    
                    if (content.style.display === 'none' || !content.style.display) {
                        content.style.display = 'block';
                        this.className = 'fa fa-caret-down mr-1 toggle-icon';
                    } else {
                        content.style.display = 'none';
                        this.className = 'fa fa-caret-right mr-1 toggle-icon';
                    }
                });
            });
        }

        // 更新选中任务数量
        function updateSelectedTaskCount() {
            const count = document.querySelectorAll('.task-checkbox:checked').length;
            dom.selectedTaskCount.textContent = `已选择: ${count} 个任务`;
        }

        // 过滤任务
        function filterTasks() {
            const searchTerm = dom.taskSearch.value.toLowerCase();
            
            document.querySelectorAll('.task-checkbox-item').forEach(item => {
                const taskText = item.textContent.toLowerCase();
                const matchesSearch = taskText.includes(searchTerm);
                
                if (matchesSearch) {
                    item.style.display = 'flex';
                    // 如果任务所在组被隐藏，显示该组
                    const taskId = item.getAttribute('data-task-id');
                    const label = document.querySelector(`label[for="task_${taskId}"]`).closest('.task-group-content');
                    if (label) {
                        const type = label.getAttribute('data-type');
                        const toggleIcon = document.querySelector(`.toggle-icon[data-type="${type}"]`);
                        if (toggleIcon && toggleIcon.classList.contains('fa-caret-right')) {
                            label.style.display = 'block';
                            toggleIcon.className = 'fa fa-caret-down mr-1 toggle-icon';
                        }
                    }
                } else {
                    item.style.display = 'none';
                }
            });
        }

        // 移除单个筛选条件
        function removeFilter(type) {
            if (type === 'adminId') {
                dom.filterAdminId.value = '';
            } else if (type === 'taskType') {
                dom.filterTaskType.value = '';
            }
            dom.filterForm.submit();
        }

        // 重置日期为今天
        function resetDate() {
            const today = new Date().toISOString().split('T')[0];
            dom.selectedDate.value = today;
            dom.filterForm.submit();
        }

        /**
         * 打开弹窗
         * @param {Event} e - 事件对象
         */
        function openModal(e) {
            e.stopPropagation();
            e.preventDefault();
            
            // 初始化弹窗内容
            dom.modalTitle.textContent = '分配新任务';
            dom.modalForm.reset();
            dom.assignmentIdInput.value = '';
            // 如果已有选中的管理员，默认选中
            if (dom.filterAdminId.value) {
                dom.adminIdSelect.value = dom.filterAdminId.value;
                // 当管理员改变时，加载该管理员可分配的任务
                loadAvailableTasks();
            }
            updateSelectedTaskCount();
            initTaskGroups();
            
            // 显示弹窗并禁止页面滚动
            dom.modal.classList.remove('hidden');
            dom.modal.classList.add('flex');
            dom.body.classList.add('modal-open');
            
            // 触发动画
            requestAnimationFrame(() => {
                dom.modalContent.classList.remove('scale-95', 'opacity-0');
                dom.modalContent.classList.add('scale-100', 'opacity-100');
            });
            
            // 聚焦到第一个必填项
            dom.adminIdSelect.focus();
        }

        /**
         * 关闭弹窗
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

        // 显示提示消息
        function showToast(message, isSuccess = true) {
			dom.toastMessage.textContent = message;
			dom.toastMessage.style.whiteSpace = 'pre-wrap';

			if (isSuccess) {
				dom.toast.className = 'fixed top-20 right-4 z-60 px-4 py-3 bg-success text-white rounded-md shadow-lg transform transition-all duration-300 translate-x-0 opacity-100 flex items-center max-w-xs';
				dom.toastIcon.className = 'fa fa-check-circle mr-2';
			} else {
				dom.toast.className = 'fixed top-20 right-4 z-60 px-4 py-3 bg-danger text-white rounded-md shadow-lg transform transition-all duration-300 translate-x-0 opacity-100 flex items-center max-w-xs';
				dom.toastIcon.className = 'fa fa-exclamation-circle mr-2';
			}
			// 显示提示
			dom.toast.style.display = 'flex';
			// 3秒后隐藏
			setTimeout(() => {
				dom.toast.style.transform = 'translateX(calc(100% + 20px))';
				dom.toast.style.opacity = '0';
				setTimeout(() => {
					dom.toast.style.display = 'none';
					dom.toast.style.transform = 'translateX(0)';
					dom.toast.style.opacity = '100';
				}, 300);
			}, 3000);
		}
        
        // 加载指定管理员的可用任务
        function loadAvailableTasks() {
            const adminId = dom.adminIdSelect.value;
            if (!adminId) {
                dom.taskContainer.innerHTML = '<div class="text-center py-6 text-gray-500"><i class="fa fa-info-circle text-3xl mb-2"></i><p>请先选择管理员</p></div>';
                return;
            }
            
            // 显示加载状态
            dom.taskContainer.innerHTML = '<div class="text-center py-6 text-gray-500"><i class="fa fa-spinner fa-spin text-3xl mb-2"></i><p>加载任务中...</p></div>';
            
            // 获取管理员类型
            let adminType = 0;
            <?php foreach ($adminOptions as $admin): ?>
                if (<?php echo $admin['id']; ?> == adminId) {
                    adminType = <?php echo $admin['adminType']; ?>;
                }
            <?php endforeach; ?>
            
            // 发送AJAX请求
            const xhr = new XMLHttpRequest();
            xhr.open('POST', window.location.href, true);
            xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
            xhr.onload = function() {
                if (xhr.status >= 200 && xhr.status < 300) {
                    try {
                        const tasks = JSON.parse(xhr.responseText);
                        renderAvailableTasks(tasks);
                    } catch (e) {
                        dom.taskContainer.innerHTML = '<div class="text-center py-6 text-gray-500"><i class="fa fa-exclamation-triangle text-3xl mb-2"></i><p>任务加载失败</p></div>';
                        console.error('解析任务数据失败:', e);
                    }
                } else {
                    dom.taskContainer.innerHTML = '<div class="text-center py-6 text-gray-500"><i class="fa fa-exclamation-triangle text-3xl mb-2"></i><p>任务加载失败</p></div>';
                }
            };
            xhr.onerror = function() {
                dom.taskContainer.innerHTML = '<div class="text-center py-6 text-gray-500"><i class="fa fa-exclamation-triangle text-3xl mb-2"></i><p>网络错误，任务加载失败</p></div>';
            };
            
            const params = new URLSearchParams();
            params.append('action', 'get_all_available_tasks');
            params.append('campusId', <?php echo $adminCampusId; ?>);
            params.append('adminTypeId', adminType);
            xhr.send(params.toString());
        }
        
        // 渲染可用任务列表
        function renderAvailableTasks(tasks) {
            if (!tasks || tasks.length === 0) {
                dom.taskContainer.innerHTML = '<div class="text-center py-6 text-gray-500"><i class="fa fa-inbox text-3xl mb-2"></i><p>当前管理员暂无未分配的任务</p></div>';
                return;
            }
            
            // 按任务类型分组
            const tasksByType = {};
            tasks.forEach(task => {
                const type = task.taskType;
                if (!tasksByType[type]) {
                    tasksByType[type] = [];
                }
                tasksByType[type].push(task);
            });
            
            // 按任务类型顺序显示
            const sortedTypes = ['每天', '每周', '每月', '每年', '仅一次'];
            let html = '';
            
            sortedTypes.forEach(type => {
                if (tasksByType[type]) {
                    html += `
                    <div class="task-type-group">
                        <div class="task-group-header">
                            <i class="fa fa-caret-right mr-1 toggle-icon" data-type="${htmlspecialchars(type)}"></i>
                            ${htmlspecialchars(type)} (${tasksByType[type].length})
                        </div>
                        <div class="task-group-content" data-type="${htmlspecialchars(type)}">
                    `;
                    
                    tasksByType[type].forEach(task => {
                        const campusTagClass = task.campusId == 1 ? 'campus-public' : 'campus-own';
                        const campusText = task.campusId == 1 ? '公共任务' : (task.campusName || '本校区');
                        
                        let rankColor = 'bg-gray-100 text-gray-800';
                        if (task.taskRank >= 5) rankColor = 'bg-danger text-white';
                        else if (task.taskRank >= 3) rankColor = 'bg-warning text-white';
                        else if (task.taskRank >= 1) rankColor = 'bg-success text-white';
                        
                        html += `
                        <div class="task-checkbox-item" data-task-id="${task.id}">
                            <input type="checkbox" id="task_${task.id}" name="taskIds[]" value="${task.id}" class="mt-1 mr-3 task-checkbox">
                            <label for="task_${task.id}" class="flex-1 cursor-pointer">
                                <div class="flex flex-col">
                                    <span class="text-sm font-medium text-gray-900">${htmlspecialchars(task.taskDescription)}</span>
                                    <div class="task-meta">
                                        <span class="campus-tag ${campusTagClass}">${campusText}</span>
                                        
                                        <span class="time-tag">
                                            <i class="fa fa-calendar-o"></i>
                                            <span>${htmlspecialchars(task.formattedDate)}</span>
                                        </span>
                                        
                                        <span class="time-tag">
                                            <i class="fa fa-clock-o"></i>
                                            <span>${task.formattedTime || '无时间'}</span>
                                        </span>
                                        
                                        <span class="rank-badge ${rankColor}">等级: ${task.taskRank}</span>
                                    </div>
                                </div>
                            </label>
                        </div>
                        `;
                    });
                    
                    html += `
                        </div>
                    </div>
                    `;
                }
            });
            
            // 显示其他类型任务
            Object.keys(tasksByType).forEach(type => {
                if (!sortedTypes.includes(type)) {
                    html += `
                    <div class="task-type-group">
                        <div class="task-group-header">
                            <i class="fa fa-caret-right mr-1 toggle-icon" data-type="${htmlspecialchars(type)}"></i>
                            ${htmlspecialchars(type)} (${tasksByType[type].length})
                        </div>
                        <div class="task-group-content" data-type="${htmlspecialchars(type)}">
                    `;
                    
                    tasksByType[type].forEach(task => {
                        const campusTagClass = task.campusId == 1 ? 'campus-public' : 'campus-own';
                        const campusText = task.campusId == 1 ? '公共任务' : (task.campusName || '本校区');
                        
                        let rankColor = 'bg-gray-100 text-gray-800';
                        if (task.taskRank >= 5) rankColor = 'bg-danger text-white';
                        else if (task.taskRank >= 3) rankColor = 'bg-warning text-white';
                        else if (task.taskRank >= 1) rankColor = 'bg-success text-white';
                        
                        html += `
                        <div class="task-checkbox-item" data-task-id="${task.id}">
                            <input type="checkbox" id="task_${task.id}" name="taskIds[]" value="${task.id}" class="mt-1 mr-3 task-checkbox">
                            <label for="task_${task.id}" class="flex-1 cursor-pointer">
                                <div class="flex flex-col">
                                    <span class="text-sm font-medium text-gray-900">${htmlspecialchars(task.taskDescription)}</span>
                                    <div class="task-meta">
                                        <span class="campus-tag ${campusTagClass}">${campusText}</span>
                                        
                                        <span class="time-tag">
                                            <i class="fa fa-calendar-o"></i>
                                            <span>${htmlspecialchars(task.formattedDate)}</span>
                                        </span>
                                        
                                        <span class="time-tag">
                                            <i class="fa fa-clock-o"></i>
                                            <span>${task.formattedTime || '无时间'}</span>
                                        </span>
                                        
                                        <span class="rank-badge ${rankColor}">等级: ${task.taskRank}</span>
                                    </div>
                                </div>
                            </label>
                        </div>
                        `;
                    });
                    
                    html += `
                        </div>
                    </div>
                    `;
                }
            });
            
            dom.taskContainer.innerHTML = html;
            
            // 重新绑定事件
            document.querySelectorAll('.task-checkbox').forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    const taskItem = this.closest('.task-checkbox-item');
                    if (this.checked) {
                        taskItem.classList.add('selected');
                    } else {
                        taskItem.classList.remove('selected');
                    }
                    updateSelectedTaskCount();
                });
            });
            
            initTaskGroups();
        }
        
        // 防XSS函数
        function htmlspecialchars(str) {
            if (!str) return '';
            return str.toString()
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        // 页面加载完成后初始化所有事件
        document.addEventListener('DOMContentLoaded', function() {
            // 1. 绑定“分配新任务”按钮点击事件
            if (dom.addBtn) {
                dom.addBtn.addEventListener('click', openModal);
            }

            // 2. 绑定任务复选框选中状态变化事件（更新选中计数）
            document.querySelectorAll('.task-checkbox').forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    const taskItem = this.closest('.task-checkbox-item');
                    if (this.checked) {
                        taskItem.classList.add('selected');
                    } else {
                        taskItem.classList.remove('selected');
                    }
                    updateSelectedTaskCount();
                });
            });

            // 3. 绑定任务搜索框输入事件
            if (dom.taskSearch) {
                dom.taskSearch.addEventListener('input', filterTasks);
            }

            // 4. 绑定弹窗关闭事件
            if (dom.closeModal) {
                dom.closeModal.addEventListener('click', closeModalFunc);
            }
            if (dom.cancelBtn) {
                dom.cancelBtn.addEventListener('click', closeModalFunc);
            }

            // 5. 点击弹窗背景关闭弹窗
            if (dom.modal) {
                dom.modal.addEventListener('click', function(e) {
                    if (e.target === this) {
                        closeModalFunc();
                    }
                });
            }

            // 6. 绑定“分配任务”表单提交事件（AJAX提交逻辑）
            if (dom.modalForm) {
                dom.modalForm.addEventListener('submit', function(e) {
                    e.preventDefault();
                    submitAssignmentForm();
                });
            }

            // 7. 绑定删除按钮点击事件
            document.querySelectorAll('.delete-btn').forEach(btn => {
                btn.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const name = this.getAttribute('data-name');
                    confirmDelete(id, name);
                });
            });
            
            // 8. 当选择不同管理员时，加载对应可分配任务
            if (dom.adminIdSelect) {
                dom.adminIdSelect.addEventListener('change', loadAvailableTasks);
            }

            // 初始化任务分组
            initTaskGroups();
        });

        // 提交任务分配表单（AJAX请求）
        function submitAssignmentForm() {
            const adminId = dom.adminIdSelect.value;
            const taskCheckboxes = document.querySelectorAll('.task-checkbox:checked');
            const remark = dom.remarkInput.value.trim();
            const taskIds = Array.from(taskCheckboxes).map(cb => cb.value);

            // 表单验证
            if (!adminId) {
                showToast('请选择管理员', false);
                return;
            }
            if (taskIds.length === 0) {
                showToast('请至少选择一个任务', false);
                return;
            }

            // 发送AJAX请求
            const xhr = new XMLHttpRequest();
            xhr.open('POST', window.location.href, true);
            xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
            xhr.onload = function() {
                if (xhr.status >= 200 && xhr.status < 300) {
                    const response = xhr.responseText;
                    showToast(response, true);
                    closeModalFunc();
                    // 刷新页面以更新任务列表
                    setTimeout(() => window.location.reload(), 1500);
                } else {
                    showToast('提交失败，请重试', false);
                }
            };
            xhr.onerror = function() {
                showToast('网络错误，请重试', false);
            };
            // 拼接请求参数
            const params = new URLSearchParams();
            params.append('action', 'add_assignment');
            params.append('adminId', adminId);
            taskIds.forEach(id => params.append('taskIds[]', id));
            params.append('remark', remark);
            xhr.send(params.toString());
        }

        // 确认删除任务分配（AJAX请求）
        function confirmDelete(id, name) {
            if (!confirm(`确定要删除任务“${name}”的分配记录吗？`)) {
                return;
            }

            const xhr = new XMLHttpRequest();
            xhr.open('POST', window.location.href, true);
            xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
            xhr.onload = function() {
                if (xhr.status >= 200 && xhr.status < 300) {
                    const response = xhr.responseText;
                    if (response === 'success') {
                        showToast('删除成功', true);
                        // 刷新页面更新列表
                        setTimeout(() => window.location.reload(), 1000);
                    } else {
                        showToast(response, false);
                    }
                } else {
                    showToast('删除失败，请重试', false);
                }
            };
            xhr.onerror = function() {
                showToast('网络错误，请重试', false);
            };
            const params = new URLSearchParams();
            params.append('action', 'delete');
            params.append('id', id);
            xhr.send(params.toString());
        }
    </script>
</body>
</html>
