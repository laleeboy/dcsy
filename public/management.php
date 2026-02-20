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

// 权限验证 - 10级及以上管理员可访问（10级以下禁止）
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../login.php");
    exit();
}

$adminInfo = $_SESSION['admin_info'];
$currentAdminId = $adminInfo['id']; // 当前操作人ID
$currentAdminType = $adminInfo['adminType']; // 当前操作人类型
$currentCampusId = $adminInfo['campusId']; // 当前操作人所在校区
$clientIP = getClientIP(); // 操作IP
$userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '未知设备';

// 生成动态控制台链接（按管理员级别匹配）
$dashboardUrl = "../admin{$currentAdminType}/admin{$currentAdminType}_dashboard.php";

// 权限验证：10级以下管理员禁止访问
if ($currentAdminType < 10) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='{$dashboardUrl}';</script>";
    exit();
}

// 引入数据库连接文件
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

// 获取管理员类型列表
$adminTypes = [];
$typeResult = $conn->query("SELECT adminTypeNo, adminTypeName FROM admin_type ORDER BY adminTypeNo");
if ($typeResult) {
    while ($row = $typeResult->fetch_assoc()) {
        $adminTypes[$row['adminTypeNo']] = $row['adminTypeName'];
    }
    $typeResult->close();
}

// 获取校区列表
$campuses = [];
$campusResult = $conn->query("SELECT id, campusName FROM campus_info ORDER BY id");
if ($campusResult) {
    while ($row = $campusResult->fetch_assoc()) {
        $campuses[$row['id']] = $row['campusName'];
    }
    $campusResult->close();
}

// 获取当前校区名称
$currentCampusName = isset($campuses[$currentCampusId]) ? $campuses[$currentCampusId] : "未知校区";

// 处理添加管理员（仅10级管理员可操作）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_admin'])) {
    // 权限拦截：仅10级管理员可添加
    if ($currentAdminType != 10) {
        $error = "您没有添加管理员的权限（仅10级管理员可操作）";
        recordOperationLog($conn, $currentAdminId, '添加管理员', "添加管理员失败：{$error}", 0, $clientIP, $userAgent);
    } else {
        $loginName = trim($_POST['loginName']);
        $loginPassword = trim($_POST['loginPassword']);
        $adminName = trim($_POST['adminName']);
        $adminType = (int)$_POST['adminType'];
        $campusId = (int)$_POST['campusId'];
        $idCard = trim($_POST['id_card']);
        $phoneNumber = trim($_POST['phoneNumber']);
        $formalEmployee = isset($_POST['formalEmployee']) ? 1 : 0;
        $expirationDate = !empty($_POST['expirationDate']) ? $_POST['expirationDate'] : NULL;
        $remark = trim($_POST['remark']);
        
        // 密码处理 - 未填写则使用默认密码123456（实际项目建议加密）
        if (empty($loginPassword)) {
            $loginPassword = '123456';
        }
        $encryptedPassword = $loginPassword; // 注：生产环境需用password_hash()加密
        
        // 验证必填字段
        if (empty($loginName) || empty($adminName) || $adminType <= 0) {
            $error = "请填写所有必填字段（登录名、姓名、权限类型）";
            recordOperationLog($conn, $currentAdminId, '添加管理员', "添加管理员失败：{$error}（登录名：{$loginName}）", 0, $clientIP, $userAgent);
        } else if ($adminType <= 10) {
            $error = "只能添加权限级别大于10的管理员（如11级、12级等）";
            recordOperationLog($conn, $currentAdminId, '添加管理员', "添加管理员失败：{$error}（登录名：{$loginName}，权限级别：{$adminType}）", 0, $clientIP, $userAgent);
        } else {
            // 检查登录名是否已存在
            $checkStmt = $conn->prepare("SELECT id FROM admin_info WHERE loginName = ?");
            $checkStmt->bind_param("s", $loginName);
            $checkStmt->execute();
            $checkResult = $checkStmt->get_result();
            
            if ($checkResult->num_rows > 0) {
                $error = "登录名已存在，请使用其他登录名（建议用手机号）";
                recordOperationLog($conn, $currentAdminId, '添加管理员', "添加管理员失败：{$error}（登录名：{$loginName}）", 0, $clientIP, $userAgent);
            } else {
                // 插入新管理员（默认归属当前校区）
                $sql = "INSERT INTO admin_info (loginName, loginPassword, adminName, adminType, isHide, campusId, 
                        id_card, phoneNumber, formalEmployee, createTime, expirationDate, remark) 
                        VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, NOW(), ?, ?)";
                $stmt = $conn->prepare($sql);
                $stmt->bind_param("ssssississ", $loginName, $encryptedPassword, $adminName, $adminType, $campusId,
                                $idCard, $phoneNumber, $formalEmployee, $expirationDate, $remark);
                
                if ($stmt->execute()) {
                    $newAdminId = $stmt->insert_id;
                    $success = "管理员添加成功！初始密码：{$loginPassword}（建议首次登录修改）";
                    recordOperationLog($conn, $currentAdminId, '添加管理员', "添加管理员成功（ID：{$newAdminId}，登录名：{$loginName}，姓名：{$adminName}，级别：{$adminType}）", 1, $clientIP, $userAgent);
                } else {
                    $error = "添加失败: " . $conn->error;
                    recordOperationLog($conn, $currentAdminId, '添加管理员', "添加管理员失败：{$error}（登录名：{$loginName}）", 0, $clientIP, $userAgent);
                }
                $stmt->close();
            }
            $checkStmt->close();
        }
    }
}

// 处理修改管理员（10级可改本校区10级以上，10级以上仅改自己）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_admin'])) {
    $id = (int)$_POST['id'];
    $adminName = trim($_POST['adminName']);
    $adminType = (int)$_POST['adminType']; // 前端提交的新级别
    $idCard = trim($_POST['id_card']);
    $phoneNumber = trim($_POST['phoneNumber']);
    $formalEmployee = isset($_POST['formalEmployee']) ? 1 : 0;
    $expirationDate = !empty($_POST['expirationDate']) ? $_POST['expirationDate'] : NULL;
    $remark = trim($_POST['remark']);
    $newPassword = trim($_POST['newPassword']);
    
    // 权限前置判断：10级以上仅能修改自己
    if ($currentAdminType > 10 && $id != $currentAdminId) {
        $error = "您仅能修改自己的信息";
        recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员失败：{$error}（目标ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        // 获取被编辑管理员的信息（含原权限级别）
        $getStmt = $conn->prepare("SELECT loginName, adminType, campusId, isHide FROM admin_info WHERE id = ?");
        $getStmt->bind_param("i", $id);
        $getStmt->execute();
        $getResult = $getStmt->get_result();
        
        if ($getResult->num_rows === 0) {
            $error = "管理员不存在或已被删除";
            recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员失败：{$error}（目标ID：{$id}）", 0, $clientIP, $userAgent);
        } else {
            $row = $getResult->fetch_assoc();
            $loginName = $row['loginName'];
            $originalAdminType = $row['adminType']; // 原权限级别
            $adminCampusId = $row['campusId'];
            $isHide = $row['isHide'];

            // 关键修改：编辑自己时，强制使用原权限级别，忽略前端提交的新级别
            if ($id == $currentAdminId) {
                $adminType = $originalAdminType; // 锁定为原级别
            }

            // 10级管理员额外权限校验：仅能修改本校区10级以上管理员
            if ($currentAdminType == 10 && ($originalAdminType <= 10 || $adminCampusId != $currentCampusId)) {
                $error = "您仅能修改本校区权限级别大于10的管理员";
                recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员失败：{$error}（目标ID：{$id}，目标级别：{$originalAdminType}，目标校区：{$adminCampusId}）", 0, $clientIP, $userAgent);
            } else if ($isHide == 1) {
                $error = "已删除的管理员无法修改，请先恢复";
                recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员失败：{$error}（目标ID：{$id}）", 0, $clientIP, $userAgent);
            } else {
                // 验证必填字段
                if (empty($adminName) || $adminType <= 0) {
                    $error = "请填写所有必填字段（姓名、权限类型）";
                    recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员失败：{$error}（目标ID：{$id}）", 0, $clientIP, $userAgent);
                } else if ($adminType <= 10) {
                    $error = "只能设置权限级别大于10的管理员类型";
                    recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员失败：{$error}（目标ID：{$id}，设置级别：{$adminType}）", 0, $clientIP, $userAgent);
                } else {
                    // 构建更新SQL和参数
                    $updateFields = [
                        "adminName = ?",
                        "adminType = ?",
                        "id_card = ?",
                        "phoneNumber = ?",
                        "formalEmployee = ?",
                        "expirationDate = ?",
                        "remark = ?"
                    ];
                    $params = [&$adminName, &$adminType, &$idCard, &$phoneNumber, &$formalEmployee, &$expirationDate, &$remark];
                    $paramTypes = "sississ";
                    
                    // 若填写新密码则更新（实际项目建议加密）
                    if (!empty($newPassword)) {
                        $updateFields[] = "loginPassword = ?";
                        $params[] = &$newPassword;
                        $paramTypes .= "s";
                    }
                    
                    // 添加WHERE条件参数
                    $params[] = &$id;
                    $paramTypes .= "i";
                    
                    // 执行更新
                    $sql = "UPDATE admin_info SET " . implode(', ', $updateFields) . " WHERE id = ?";
                    $stmt = $conn->prepare($sql);
                    call_user_func_array([$stmt, 'bind_param'], array_merge([$paramTypes], $params));
                    
                    if ($stmt->execute()) {
                        $affectedRows = $stmt->affected_rows;
                        if ($affectedRows > 0) {
                            $success = "管理员信息更新成功" . (!empty($newPassword) ? "（含密码更新）" : "");
                            recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员成功（目标ID：{$id}，登录名：{$loginName}，姓名：{$adminName}）", 1, $clientIP, $userAgent);
                        } else if ($affectedRows == 0) {
                            $success = "未检测到信息变化，无需更新";
                        } else {
                            $error = "更新异常：受影响行数异常";
                            recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员失败：{$error}（目标ID：{$id}）", 0, $clientIP, $userAgent);
                        }
                    } else {
                        $error = "更新失败: " . $stmt->error;
                        recordOperationLog($conn, $currentAdminId, '编辑管理员', "编辑管理员失败：{$error}（目标ID：{$id}）", 0, $clientIP, $userAgent);
                    }
                    $stmt->close();
                }
            }
        }
        $getStmt->close();
    }
}

// 处理删除管理员（仅10级可删本校区10级以上，10级以上无删除权限）
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $searchParams = isset($_GET['search']) ? "?search=" . urlencode($_GET['search']) : "";
    
    // 权限拦截：10级以上无删除权限
    if ($currentAdminType > 10) {
        $error = "您没有删除管理员的权限（仅10级管理员可操作）";
        recordOperationLog($conn, $currentAdminId, '删除管理员', "删除管理员失败：{$error}（目标ID：{$id}）", 0, $clientIP, $userAgent);
        header("Location: " . $_SERVER['PHP_SELF'] . $searchParams);
        exit();
    }
    
    // 禁止删除自己
    if ($id == $currentAdminId) {
        $error = "不能删除当前登录的管理员（请联系上级管理员操作）";
        recordOperationLog($conn, $currentAdminId, '删除管理员', "删除管理员失败：{$error}（目标ID：{$id}）", 0, $clientIP, $userAgent);
    } else {
        $getStmt = $conn->prepare("SELECT loginName, adminName, adminType, campusId, isHide FROM admin_info WHERE id = ?");
        $getStmt->bind_param("i", $id);
        $getStmt->execute();
        $getResult = $getStmt->get_result();
        
        if ($getResult->num_rows === 0) {
            $error = "管理员不存在或已被删除";
        } else {
            $row = $getResult->fetch_assoc();
            $loginName = $row['loginName'];
            $adminName = $row['adminName'];
            $adminType = $row['adminType'];
            $adminCampusId = $row['campusId'];
            $isHide = $row['isHide'];
            
            // 10级权限校验：仅能删本校区10级以上且未删除的管理员
            if ($adminType <= 10) {
                $error = "仅能删除权限级别大于10的管理员";
            } else if ($adminCampusId != $currentCampusId) {
                $error = "仅能删除本校区的管理员";
            } else if ($isHide == 1) {
                $error = "该管理员已处于删除状态，无需重复操作";
            } else {
                // 逻辑删除（修改isHide=1）
                $stmt = $conn->prepare("UPDATE admin_info SET isHide = 1 WHERE id = ?");
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    $success = "管理员已成功删除（逻辑删除，可通过恢复功能找回）";
                    recordOperationLog($conn, $currentAdminId, '删除管理员', "删除管理员成功（目标ID：{$id}，登录名：{$loginName}，姓名：{$adminName}）", 1, $clientIP, $userAgent);
                } else {
                    $error = "删除失败: " . $conn->error;
                    recordOperationLog($conn, $currentAdminId, '删除管理员', "删除管理员失败：{$error}（目标ID：{$id}）", 0, $clientIP, $userAgent);
                }
                $stmt->close();
            }
        }
        $getStmt->close();
    }
    
    // 跳转回列表页（保留搜索条件）
    header("Location: " . $_SERVER['PHP_SELF'] . $searchParams);
    exit();
}

// 处理恢复管理员（仅10级可恢复本校区10级以上，10级以上无恢复权限）
if (isset($_GET['restore']) && is_numeric($_GET['restore'])) {
    $id = (int)$_GET['restore'];
    $searchParams = isset($_GET['search']) ? "?search=" . urlencode($_GET['search']) : "";
    
    // 权限拦截：10级以上无恢复权限
    if ($currentAdminType > 10) {
        $error = "您没有恢复管理员的权限（仅10级管理员可操作）";
        recordOperationLog($conn, $currentAdminId, '恢复管理员', "恢复管理员失败：{$error}（目标ID：{$id}）", 0, $clientIP, $userAgent);
        header("Location: " . $_SERVER['PHP_SELF'] . $searchParams);
        exit();
    }
    
    $getStmt = $conn->prepare("SELECT loginName, adminName, adminType, campusId, isHide FROM admin_info WHERE id = ?");
    $getStmt->bind_param("i", $id);
    $getStmt->execute();
    $getResult = $getStmt->get_result();
    
    if ($getResult->num_rows === 0) {
        $error = "管理员不存在";
    } else {
        $row = $getResult->fetch_assoc();
        $loginName = $row['loginName'];
        $adminName = $row['adminName'];
        $adminType = $row['adminType'];
        $adminCampusId = $row['campusId'];
        $isHide = $row['isHide'];
        
        // 10级权限校验：仅能恢复本校区10级以上且已删除的管理员
        if ($adminType <= 10) {
            $error = "仅能恢复权限级别大于10的管理员";
        } else if ($adminCampusId != $currentCampusId) {
            $error = "仅能恢复本校区的管理员";
        } else if ($isHide == 0) {
            $error = "该管理员已处于正常状态，无需恢复";
        } else {
            // 恢复（修改isHide=0）
            $stmt = $conn->prepare("UPDATE admin_info SET isHide = 0 WHERE id = ?");
            $stmt->bind_param("i", $id);
            
            if ($stmt->execute()) {
                $success = "管理员已成功恢复（可正常登录使用）";
                recordOperationLog($conn, $currentAdminId, '恢复管理员', "恢复管理员成功（目标ID：{$id}，登录名：{$loginName}，姓名：{$adminName}）", 1, $clientIP, $userAgent);
            } else {
                $error = "恢复失败: " . $conn->error;
                recordOperationLog($conn, $currentAdminId, '恢复管理员', "恢复管理员失败：{$error}（目标ID：{$id}）", 0, $clientIP, $userAgent);
            }
            $stmt->close();
        }
    }
    $getStmt->close();
    
    // 跳转回列表页（保留搜索条件）
    header("Location: " . $_SERVER['PHP_SELF'] . $searchParams);

    exit();
}

// 分页处理
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// 搜索和筛选功能
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$typeFilter = isset($_GET['type']) ? (int)$_GET['type'] : 0;
$statusFilter = isset($_GET['status']) ? $_GET['status'] : '';
$campusFilter = isset($_GET['campus']) ? (int)$_GET['campus'] : 0;

$conditions = [];

// 核心权限筛选：按管理员级别区分可见范围
if ($currentAdminType == 10) {
    // 10级管理员：可见【自己】+【本校区10级以上】+【公共校区（1）10级以上】
    $adminScope = [
        "id = {$currentAdminId}",
        "adminType > 10 AND campusId = {$currentCampusId}",
        "adminType > 10 AND campusId = 1"
    ];
    $conditions[] = "(" . implode(" OR ", $adminScope) . ")";
} else {
    // 10级以上管理员：仅可见【自己】
    $conditions[] = "id = {$currentAdminId}";
}

// 状态筛选（正常/已删除）
if ($statusFilter !== '') {
    $conditions[] = "isHide = " . ($statusFilter == 1 ? 0 : 1);
}

// 类型筛选（仅显示10级及以上，排除10级以下）
if ($typeFilter > 0 && $typeFilter >= 10) {
    $conditions[] = "adminType = {$typeFilter}";
}

// 校区筛选（10级可筛选本校区/公共校区，10级以上仅自己所属校区）
if ($campusFilter > 0) {
    if ($currentAdminType == 10 && ($campusFilter == $currentCampusId || $campusFilter == 1)) {
        $conditions[] = "campusId = {$campusFilter}";
    } else if ($currentAdminType > 10 && $campusFilter == $currentCampusId) {
        $conditions[] = "campusId = {$campusFilter}";
    }
}

// 关键词搜索（登录名、姓名、电话、身份证）
if (!empty($search)) {
    $search = $conn->real_escape_string($search);
    $conditions[] = "(loginName LIKE '%{$search}%' OR adminName LIKE '%{$search}%' OR phoneNumber LIKE '%{$search}%' OR id_card LIKE '%{$search}%')";
}

$whereClause = empty($conditions) ? "" : "WHERE " . implode(" AND ", $conditions);

// 获取管理员总数
$countResult = $conn->query("SELECT COUNT(*) AS total FROM admin_info {$whereClause}");
$total = 0;
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}

// 计算总页数
$totalPages = ceil($total / $limit);

// 获取当前页的管理员列表
$admins = [];
$adminResult = $conn->query("SELECT * FROM admin_info 
                           {$whereClause} 
                           ORDER BY id DESC 
                           LIMIT {$limit} OFFSET {$offset}");
if ($adminResult) {
    while ($row = $adminResult->fetch_assoc()) {
        // 格式化显示字段
        $row['adminType_show'] = isset($adminTypes[$row['adminType']]) ? $adminTypes[$row['adminType']] : "未知（{$row['adminType']}）";
        $row['isHide_show'] = $row['isHide'] ? '已删除' : '正常';
        $row['isHide_class'] = $row['isHide'] ? 'bg-gray-100 text-gray-800' : 'bg-green-100 text-green-800';
        $row['campusName'] = isset($campuses[$row['campusId']]) ? $campuses[$row['campusId']] : "未知校区";
        $row['formalEmployee_show'] = $row['formalEmployee'] ? '正式员工' : '试用期';
        $row['formalEmployee_class'] = $row['formalEmployee'] ? 'bg-blue-100 text-blue-800' : 'bg-yellow-100 text-yellow-800';
        $row['expirationDate_show'] = $row['expirationDate'] ? $row['expirationDate'] : '无';
        $row['createTime_show'] = $row['createTime'] ? date('Y-m-d', strtotime($row['createTime'])) : '未知';
        
        // 操作权限控制（按级别区分）
        $row['can_edit'] = false;
        $row['can_delete'] = false;
        $row['can_restore'] = false;
        
        if ($currentAdminType == 10) {
            // 10级权限：可编辑/删除本校区10级以上（未删除），可恢复本校区10级以上（已删除）
            if ($row['adminType'] > 10 && $row['campusId'] == $currentCampusId) {
                $row['can_edit'] = ($row['isHide'] == 0); // 正常状态可编辑
                $row['can_delete'] = ($row['isHide'] == 0 && $row['id'] != $currentAdminId); // 正常且非自己可删除
                $row['can_restore'] = ($row['isHide'] == 1); // 已删除可恢复
            }
            // 10级可编辑自己（无论状态）
            if ($row['id'] == $currentAdminId) {
                $row['can_edit'] = true;
            }
        } else {
            // 10级以上权限：仅可编辑自己（正常状态），无删除/恢复权限
            $row['can_edit'] = ($row['id'] == $currentAdminId && $row['isHide'] == 0);
        }
        
        $admins[] = $row;
    }
    $adminResult->close();
}

// 关闭数据库连接
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>管理员信息管理</title>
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
            }
        }
    </style>
</head>
<body class="bg-gray-50 font-sans">
    <!-- 顶部导航（动态控制台链接） -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <!-- 左侧Logo和返回（动态控制台链接） -->
                <div class="flex items-center">
					<a href="<?php echo $dashboardUrl; ?>" class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-user-circle text-primary text-2xl ml-4 mr-2"></i>
                    <span class="text-xl font-bold text-gray-800">管理员信息管理</span>
                    <span class="ml-3 text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        权限：<?php echo $adminTypes[$currentAdminType] ?? "{$currentAdminType}级管理员"; ?> | 校区：<?php echo htmlspecialchars($currentCampusName); ?>
                    </span>
                </div>
                
                <!-- 右侧用户信息 -->
                <div class="relative">
                    <button id="user-menu-button" class="flex items-center">
                        <img class="h-8 w-8 rounded-full" src="https://picsum.photos/id/1005/40/40" alt="管理员头像">
                        <span class="ml-2 hidden md:block text-sm font-medium text-gray-700"><?php echo htmlspecialchars($adminInfo['adminName']); ?></span>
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
        <!-- 页面标题 + 权限说明 -->
        <div class="mb-6">
            <h1 class="text-xl font-bold text-gray-800">管理员信息管理</h1>
            <p class="text-gray-500 mt-1">
                <?php if ($currentAdminType == 10): ?>
                    权限说明：可管理【自己】及【本校区10级以上】管理员（添加/编辑/删除/恢复）
                <?php else: ?>
                    权限说明：仅可查看和编辑【自己】的信息（无添加/删除/恢复权限）
                <?php endif; ?>
            </p>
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
        
        <!-- 功能区：搜索框 + 筛选器 + 添加按钮（仅10级显示） -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 mb-6">
            <form method="get" class="flex flex-col md:flex-row gap-4 items-center justify-between">
                <!-- 左侧：搜索框和筛选器 -->
                <div class="flex flex-col sm:flex-row gap-4 w-full md:w-auto">
                    <!-- 搜索框 -->
                    <div class="flex items-center flex-1 md:flex-initial max-w-md">
                        <input type="text" name="search" placeholder="搜索登录名、姓名、电话或身份证..." 
                               value="<?php echo htmlspecialchars($search); ?>"
                               class="flex-1 px-3 py-2 border border-gray-300 rounded-l focus:outline-none focus:ring-1 focus:ring-primary">
                        <button type="submit" class="bg-primary text-white px-3 py-2 rounded-r hover:bg-primary/90">
                            <i class="fa fa-search"></i>
                        </button>
                    </div>
                    
                    <!-- 类型筛选（仅显示10级及以上） -->
                    <div class="w-full sm:w-auto">
                        <select name="type" class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                                onchange="this.form.submit()">
                            <option value="">所有权限类型</option>
                            <?php 
                            foreach ($adminTypes as $typeNo => $typeName):
                                if ($typeNo >= 10): // 仅显示10级及以上类型
                            ?>
                            <option value="<?php echo $typeNo; ?>" 
                                <?php echo $typeFilter == $typeNo ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($typeName); ?>（<?php echo $typeNo; ?>级）
                            </option>
                            <?php
                                endif;
                            endforeach;
                            ?>
                        </select>
                    </div>
                    
                    <!-- 校区筛选（10级可选本校区/公共校区，10级以上仅自己校区） -->
                    <div class="w-full sm:w-auto">
                        <select name="campus" class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                                onchange="this.form.submit()">
                            <option value="">所有校区</option>
                            <?php
                            if ($currentAdminType == 10):
                                // 10级可筛选本校区和公共校区
                                echo "<option value='{$currentCampusId}' " . ($campusFilter == $currentCampusId ? 'selected' : '') . ">";
                                echo htmlspecialchars($currentCampusName) . "</option>";
                                echo "<option value='1' " . ($campusFilter == 1 ? 'selected' : '') . ">公共校区（ID:1）</option>";
                            else:
                                // 10级以上仅显示自己所属校区
                                echo "<option value='{$currentCampusId}' " . ($campusFilter == $currentCampusId ? 'selected' : '') . ">";
                                echo htmlspecialchars($currentCampusName) . "</option>";
                            endif;
                            ?>
                        </select>
                    </div>
                    
                    <!-- 状态筛选 -->
                    <div class="w-full sm:w-auto">
                        <select name="status" class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                                onchange="this.form.submit()">
                            <option value="">所有状态</option>
                            <option value="1" <?php echo $statusFilter == '1' ? 'selected' : ''; ?>>正常</option>
                            <option value="0" <?php echo $statusFilter == '0' ? 'selected' : ''; ?>>已删除</option>
                        </select>
                    </div>
                    
                    <!-- 重置筛选按钮 -->
                    <?php if (!empty($search) || $typeFilter > 0 || $campusFilter > 0 || $statusFilter !== ''): ?>
                    <a href="management.php" class="text-gray-500 hover:text-gray-700 self-center">
                        <i class="fa fa-refresh"></i> 重置
                    </a>
                    <?php endif; ?>
                </div>
                
                <!-- 右侧：添加按钮（仅10级管理员显示） -->
                <?php if ($currentAdminType == 10): ?>
                <button id="add-admin-btn" type="button" class="btn btn-primary self-end md:self-auto">
                    <i class="fa fa-plus mr-1"></i> 添加管理员
                </button>
                <?php endif; ?>
            </form>
        </div>
        
        <!-- 管理员列表 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">ID</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">登录名</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">管理员姓名</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">权限类型</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">所属校区</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">员工类型</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">联系电话</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">创建日期</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">到期日</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">状态</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($admins)): ?>
                        <tr>
                            <td colspan="11" class="px-4 py-8 text-center text-gray-500">
                                <?php 
                                if ($currentAdminType > 10):
                                    echo "仅显示当前登录管理员信息（无其他数据）";
                                else:
                                    echo (empty($search) && $typeFilter == 0 && $campusFilter == 0 && $statusFilter === '') 
                                        ? '暂无符合条件的管理员数据' 
                                        : '没有找到匹配的管理员';
                                endif;
                                ?>
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($admins as $admin): ?>
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $admin['id']; ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-gray-900"><?php echo htmlspecialchars($admin['loginName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($admin['adminName']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($admin['adminType_show']); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($admin['campusName']); ?></td>
                            <td class="px-4 py-3 text-sm">
                                <span class="status-tag <?php echo $admin['formalEmployee_class']; ?>">
                                    <?php echo $admin['formalEmployee_show']; ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($admin['phoneNumber'] ?: '未填写'); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo $admin['createTime_show']; ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($admin['expirationDate_show']); ?></td>
                            <td class="px-4 py-3 text-sm">
                                <span class="status-tag <?php echo $admin['isHide_class']; ?>">
                                    <?php echo $admin['isHide_show']; ?>
                                </span>
                            </td>

                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <!-- 编辑按钮（按权限显示） -->
                                <?php if ($admin['can_edit']): ?>
                                <button class="edit-admin text-primary hover:text-primary/80 mr-3" 
                                        data-id="<?php echo htmlspecialchars($admin['id']); ?>"
                                        data-loginname="<?php echo htmlspecialchars($admin['loginName']); ?>"
                                        data-adminname="<?php echo htmlspecialchars($admin['adminName']); ?>"
                                        data-admintype="<?php echo htmlspecialchars($admin['adminType']); ?>"
                                        data-campusid="<?php echo htmlspecialchars($admin['campusId']); ?>"
                                        data-idcard="<?php echo htmlspecialchars($admin['id_card'] ?: ''); ?>"
                                        data-phonenumber="<?php echo htmlspecialchars($admin['phoneNumber'] ?: ''); ?>"
                                        data-formalemployee="<?php echo htmlspecialchars($admin['formalEmployee']); ?>"
                                        data-expirationdate="<?php echo htmlspecialchars($admin['expirationDate'] ?: ''); ?>"
                                        data-remark="<?php echo htmlspecialchars($admin['remark'] ?: ''); ?>">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </button>
                                <?php else: ?>
                                <span class="text-gray-400 cursor-not-allowed mr-3" title="无权限编辑"><i class="fa fa-pencil mr-1"></i>编辑</span>
                                <?php endif; ?>
                                
                                <!-- 删除/恢复按钮（仅10级按权限显示） -->
                                <?php if ($currentAdminType == 10): ?>
                                    <?php if ($admin['can_delete']): ?>
                                    <a href="?delete=<?php echo $admin['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo $typeFilter > 0 ? '&type=' . $typeFilter : ''; ?><?php echo $campusFilter > 0 ? '&campus=' . $campusFilter : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                                       class="text-danger hover:text-danger/80"
                                       onclick="return confirm('确定要删除该管理员吗？（逻辑删除，可恢复）')">
                                        <i class="fa fa-trash mr-1"></i>删除
                                    </a>
                                    <?php elseif ($admin['can_restore']): ?>
                                    <a href="?restore=<?php echo $admin['id']; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo $typeFilter > 0 ? '&type=' . $typeFilter : ''; ?><?php echo $campusFilter > 0 ? '&campus=' . $campusFilter : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                                       class="text-success hover:text-success/80"
                                       onclick="return confirm('确定要恢复该管理员吗？（恢复后可正常登录）')">
                                        <i class="fa fa-undo mr-1"></i>恢复
                                    </a>
                                    <?php else: ?>
                                    <span class="text-gray-400 cursor-not-allowed" title="无权限操作"><i class="fa fa-trash mr-1"></i>删除</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                <span class="text-gray-400 cursor-not-allowed" title="无权限操作"><i class="fa fa-trash mr-1"></i>删除</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            
            <!-- 分页（仅当总页数>1时显示） -->
            <?php if ($totalPages > 1): ?>
            <div class="px-4 py-3 bg-gray-50 border-t border-gray-200 flex items-center justify-between">
                <div class="text-sm text-gray-700">
                    显示第 <?php echo $offset + 1; ?>-<?php echo min($offset + $limit, $total); ?> 条，共 <?php echo $total; ?> 条记录
                </div>
                <div class="flex items-center gap-1">
                    <?php if ($page > 1): ?>
                    <a href="?page=1<?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo $typeFilter > 0 ? '&type=' . $typeFilter : ''; ?><?php echo $campusFilter > 0 ? '&campus=' . $campusFilter : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">首页</a>
                    <a href="?page=<?php echo $page - 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo $typeFilter > 0 ? '&type=' . $typeFilter : ''; ?><?php echo $campusFilter > 0 ? '&campus=' . $campusFilter : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">上一页</a>
                    <?php endif; ?>
                    
                    <span class="px-3 py-1 border border-primary bg-primary text-white rounded text-sm"><?php echo $page; ?></span>
                    
                    <?php if ($page < $totalPages): ?>
                    <a href="?page=<?php echo $page + 1; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo $typeFilter > 0 ? '&type=' . $typeFilter : ''; ?><?php echo $campusFilter > 0 ? '&campus=' . $campusFilter : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">下一页</a>
                    <a href="?page=<?php echo $totalPages; ?><?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?><?php echo $typeFilter > 0 ? '&type=' . $typeFilter : ''; ?><?php echo $campusFilter > 0 ? '&campus=' . $campusFilter : ''; ?><?php echo $statusFilter !== '' ? '&status=' . $statusFilter : ''; ?>" 
                       class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">末页</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>
    
    <!-- 添加管理员弹窗（仅10级管理员可见） -->
    <?php if ($currentAdminType == 10): ?>
    <div id="add-admin-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg max-w-lg w-full mx-4 shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">添加管理员（仅支持10级以上）</h3>
                <button id="close-add-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="add_admin" value="1">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="loginName" class="block text-sm font-medium text-gray-700 mb-1">登录名 <span class="text-danger">*</span></label>
                        <input type="text" id="loginName" name="loginName" required
                               placeholder="建议使用手机号（唯一不重复）"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="loginPassword" class="block text-sm font-medium text-gray-700 mb-1">登录密码</label>
                        <input type="password" id="loginPassword" name="loginPassword" 
                               placeholder="不填默认123456（建议首次登录修改）"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="adminName" class="block text-sm font-medium text-gray-700 mb-1">管理员姓名 <span class="text-danger">*</span></label>
                        <input type="text" id="adminName" name="adminName" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="adminType" class="block text-sm font-medium text-gray-700 mb-1">权限类型 <span class="text-danger">*</span></label>
                        <select id="adminType" name="adminType" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">请选择权限类型（仅10级以上）</option>
                            <?php
                            foreach ($adminTypes as $typeNo => $typeName):
                                if ($typeNo > 10): // 仅允许添加10级以上
                            ?>
                            <option value="<?php echo $typeNo; ?>"><?php echo htmlspecialchars($typeName); ?>（<?php echo $typeNo; ?>级）</option>
                            <?php
                                endif;
                            endforeach;
                            ?>
                        </select>
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="campusId" class="block text-sm font-medium text-gray-700 mb-1">所属校区 <span class="text-danger">*</span></label>
                        <select id="campusId" name="campusId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="<?php echo $currentCampusId; ?>"><?php echo htmlspecialchars($currentCampusName); ?></option>
                        </select>
                        <p class="text-xs text-gray-500 mt-1">仅能添加到当前管理的校区</p>
                    </div>
                    
                    <div>
                        <label for="phoneNumber" class="block text-sm font-medium text-gray-700 mb-1">联系电话</label>
                        <input type="text" id="phoneNumber" name="phoneNumber"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="id_card" class="block text-sm font-medium text-gray-700 mb-1">身份证号码</label>
                        <input type="text" id="id_card" name="id_card"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="expirationDate" class="block text-sm font-medium text-gray-700 mb-1">到期日</label>
                        <input type="date" id="expirationDate" name="expirationDate"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <p class="text-xs text-gray-500 mt-1">留空表示永久有效</p>
                    </div>
                </div>
                
                <div class="mb-4">
                    <label class="flex items-center">
                        <input type="checkbox" name="formalEmployee" value="1" checked
                               class="mr-2">
                        <span class="text-sm text-gray-700">是否为正式员工（不勾选则为试用期）</span>
                    </label>
                </div>
                
                <div class="mb-6">
                    <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-add" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">添加管理员</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>
    
    <!-- 编辑管理员弹窗 -->
    <div id="edit-admin-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg max-w-lg w-full mx-4 shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">编辑管理员信息</h3>
                <button id="close-edit-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" class="p-4">
                <input type="hidden" name="edit_admin" value="1">
                <input type="hidden" id="edit-id" name="id" value="">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-loginName" class="block text-sm font-medium text-gray-700 mb-1">登录名</label>
                        <input type="text" id="edit-loginName" name="loginName" readonly
                               class="w-full px-3 py-2 border border-gray-300 rounded bg-gray-50 focus:outline-none focus:ring-1 focus:ring-primary"
                               title="登录名不可修改">
                    </div>
                    
                    <div>
                        <label for="newPassword" class="block text-sm font-medium text-gray-700 mb-1">
                            新密码（不填则不修改）
                        </label>
                        <input type="password" id="newPassword" name="newPassword"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-adminName" class="block text-sm font-medium text-gray-700 mb-1">管理员姓名 <span class="text-danger">*</span></label>
                        <input type="text" id="edit-adminName" name="adminName" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="edit-adminType" class="block text-sm font-medium text-gray-700 mb-1">权限类型 <span class="text-danger">*</span></label>
                        <select id="edit-adminType" name="adminType" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">请选择权限类型（仅10级及以上）</option>
                            <?php
                            foreach ($adminTypes as $typeNo => $typeName):
                                if ($typeNo >= 10): // 仅允许选择10级及以上
                            ?>
                            <option value="<?php echo $typeNo; ?>"><?php echo htmlspecialchars($typeName); ?>（<?php echo $typeNo; ?>级）</option>
                            <?php
                                endif;
                            endforeach;
                            ?>
                        </select>
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-campusId" class="block text-sm font-medium text-gray-700 mb-1">所属校区</label>
                        <select id="edit-campusId" name="campusId" disabled
                                class="w-full px-3 py-2 border border-gray-300 rounded bg-gray-50 focus:outline-none focus:ring-1 focus:ring-primary">
                            <?php
                            foreach ($campuses as $campusId => $campusName):
                            ?>
                            <option value="<?php echo $campusId; ?>"><?php echo htmlspecialchars($campusName); ?></option>
                            <?php
                            endforeach;
                            ?>
                        </select>
                        <p class="text-xs text-gray-500 mt-1">校区不可修改</p>
                    </div>
                    
                    <div>
                        <label for="edit-phoneNumber" class="block text-sm font-medium text-gray-700 mb-1">
                            联系电话
                        </label>
                        <input type="text" id="edit-phoneNumber" name="phoneNumber"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-id_card" class="block text-sm font-medium text-gray-700 mb-1">身份证号码</label>
                        <input type="text" id="edit-id_card" name="id_card"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    
                    <div>
                        <label for="edit-expirationDate" class="block text-sm font-medium text-gray-700 mb-1">到期日</label>
                        <input type="date" id="edit-expirationDate" name="expirationDate"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                        <p class="text-xs text-gray-500 mt-1">留空表示永久有效</p>
                    </div>
                </div>
                
                <div class="mb-4">
                    <label class="flex items-center">
                        <input type="checkbox" id="edit-formalEmployee" name="formalEmployee" value="1"
                               class="mr-2">
                        <span class="text-sm text-gray-700">是否为正式员工（不勾选则为试用期）</span>
                    </label>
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

    <script>
        // DOM元素
        const userMenuButton = document.getElementById('user-menu-button');
        const userMenu = document.getElementById('user-menu');
        
        // 模态框元素
        const addAdminBtn = document.getElementById('add-admin-btn');
        const addAdminModal = document.getElementById('add-admin-modal');
        const closeAddModal = document.getElementById('close-add-modal');
        const cancelAdd = document.getElementById('cancel-add');
        
        const editAdminModal = document.getElementById('edit-admin-modal');
        const closeEditModal = document.getElementById('close-edit-modal');
        const cancelEdit = document.getElementById('cancel-edit');
        const editButtons = document.querySelectorAll('.edit-admin');
        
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
        
        // 添加管理员模态框
        if (addAdminBtn) {
            addAdminBtn.addEventListener('click', () => showModal(addAdminModal));
        }
        if (closeAddModal) {
            closeAddModal.addEventListener('click', () => hideModal(addAdminModal));
        }
        if (cancelAdd) {
            cancelAdd.addEventListener('click', () => hideModal(addAdminModal));
        }
        
        // 编辑管理员模态框
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                // 获取管理员数据
                const adminData = {
                    id: button.dataset.id,
                    loginname: button.dataset.loginname,
                    adminname: button.dataset.adminname,
                    admintype: button.dataset.admintype,
                    campusid: button.dataset.campusid,
                    idcard: button.dataset.idcard || '',
                    phonenumber: button.dataset.phonenumber || '',
                    formalemployee: button.dataset.formalemployee || '0',
                    expirationdate: button.dataset.expirationdate || '',
                    remark: button.dataset.remark || ''
                };

                // 关键修改：获取当前登录管理员ID（从PHP传递），判断是否编辑自己
                const currentAdminId = "<?php echo $currentAdminId; ?>"; // 当前登录管理员ID
                const isEditingSelf = adminData.id === currentAdminId; // 是否编辑自己

                // 填充表单数据
                document.getElementById('edit-id').value = adminData.id;
                document.getElementById('edit-loginName').value = adminData.loginname;
                document.getElementById('edit-adminName').value = adminData.adminname;
                
                // 权限类型下拉框：编辑自己时禁用，否则正常启用
                const editAdminType = document.getElementById('edit-adminType');
                editAdminType.value = adminData.admintype;
                if (isEditingSelf) {
                    editAdminType.disabled = true; // 禁用下拉框
                    // 修改标签文本提示不可修改
                    const typeLabel = editAdminType.previousElementSibling;
                    if (typeLabel) {
                        typeLabel.innerHTML = '权限类型（不可修改） <span class="text-danger">*</span>';
                    }
                } else {
                    editAdminType.disabled = false; // 非自己时启用
                    const typeLabel = editAdminType.previousElementSibling;
                    if (typeLabel) {
                        typeLabel.innerHTML = '权限类型 <span class="text-danger">*</span>'; // 恢复原标签
                    }
                }

                // 其他字段正常填充
                document.getElementById('edit-campusId').value = adminData.campusid;
                document.getElementById('edit-id_card').value = adminData.idcard;
                document.getElementById('edit-phoneNumber').value = adminData.phonenumber;
                document.getElementById('edit-expirationDate').value = adminData.expirationdate;
                document.getElementById('edit-formalEmployee').checked = adminData.formalemployee == 1;
                document.getElementById('edit-remark').value = adminData.remark;

                showModal(editAdminModal);
            });
        });
        
        // 编辑弹窗关闭事件
        closeEditModal.addEventListener('click', () => hideModal(editAdminModal));
        cancelEdit.addEventListener('click', () => hideModal(editAdminModal));
        
        // ESC键关闭弹窗功能
        document.addEventListener('keydown', (e) => {
            if (e.keyCode === 27) { // ESC键
                if (!addAdminModal.classList.contains('hidden')) {
                    hideModal(addAdminModal);
                } else if (!editAdminModal.classList.contains('hidden')) {
                    hideModal(editAdminModal);
                }
            }
        });
    </script>
    <!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
           <?php include 'copyright.php'; ?>
        </div>
    </footer>
</body>
</html>