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
$currentCampusId = $admin_info['campusId']; // 当前管理员所属校区ID

// 验证管理员级别（仅1~2级、10级及以上可操作，根据需求调整）
$allowedAdminTypes = [1, 2, 10, 11, 12];
if (!in_array($currentAdminType, $allowedAdminTypes)) {
    die("无权限访问该页面");
}

// 引入数据库连接
include '../db_connection.php';

// 初始化提示信息
$error = '';
$message = '';

/**
 * 验证记录操作权限
 * @param mysqli $conn 数据库连接
 * @param int $recordId 记录ID
 * @param int $currentAdminId 当前管理员ID
 * @param int $currentAdminType 当前管理员级别
 * @return bool 是否有权限操作
 */
function hasOperationPermission($conn, $recordId, $currentAdminId, $currentAdminType) {
    // 1~2级管理员拥有全部操作权限
    if (in_array($currentAdminType, [1, 2])) {
        return true;
    }
    
    // 10/11/12级管理员权限逻辑：
    // 1. 公共校区记录（campusId=1）→ 无权限
    // 2. 非公共校区时，仅能操作自己添加的记录
    if (in_array($currentAdminType, [10, 11, 12])) {
        $sql = "SELECT createAdminId, createCampusId FROM public_word_stage_relation WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $recordId);
        $stmt->execute();
        $result = $stmt->get_result();
        $record = $result->fetch_assoc();
        $stmt->close();
        
        // 记录不存在 或 是公共校区记录 → 无权限
        if (!$record || $record['createCampusId'] == 1) {
            return false;
        }
        
        // 非公共校区，判断是否是自己添加的
        return $record['createAdminId'] == $currentAdminId;
    }
    
    return false;
}

/**
 * 检查单词-阶段关联唯一性（排除当前编辑ID）
 * @param mysqli $conn 数据库连接
 * @param int $publicWordId 公共单词ID
 * @param int $stageId 阶段ID
 * @param int $excludeId 排除的ID（编辑时用）
 * @return bool 是否已存在
 */
function isRelationExists($conn, $publicWordId, $stageId, $excludeId = 0) {
    $sql = "SELECT id FROM public_word_stage_relation WHERE publicWordId = ? AND stageId = ?";
    if ($excludeId > 0) {
        $sql .= " AND id != ?";
    }
    $stmt = $conn->prepare($sql);
    if ($excludeId > 0) {
        $stmt->bind_param("iii", $publicWordId, $stageId, $excludeId);
    } else {
        $stmt->bind_param("ii", $publicWordId, $stageId);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $exists = $result->num_rows > 0;
    $stmt->close();
    return $exists;
}

// 处理删除操作
if (isset($_GET['action']) && $_GET['action'] == 'delete' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    if ($id <= 0) {
        $error = "无效的记录ID";
    } else {
        // 验证操作权限
        if (!hasOperationPermission($conn, $id, $currentAdminId, $currentAdminType)) {
            $error = "无权删除该记录（仅可删除自己添加的非公共校区关联记录）";
        } else {
            // 删除数据库记录
            $sql = "DELETE FROM public_word_stage_relation WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            if ($stmt->execute()) {
                $message = "单词阶段关联已成功删除";
            } else {
                $error = "删除失败：" . $conn->error;
            }
            $stmt->close();
        }
    }
}

// 处理表单提交（新增/编辑）
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $publicWordId = intval($_POST['publicWordId'] ?? 0);
    $stageId = intval($_POST['stageId'] ?? 0);
    $remark = trim($_POST['remark'] ?? '');
    $id = intval($_POST['id'] ?? 0);
    $originalCampusId = intval($_POST['originalCampusId'] ?? 0); // 原校区ID
    
    // 校区ID赋值逻辑
    $campusId = $currentCampusId;
    // 编辑模式：优先使用原校区ID
    if ($id > 0 && $originalCampusId > 0) {
        $campusId = $originalCampusId;
    }
    // 1-2级管理员可设为公共校区
    if (in_array($currentAdminType, [1, 2]) && isset($_POST['campusId']) && intval($_POST['campusId']) == 1) {
        $campusId = 1;
    }

    // 基础验证
    if ($publicWordId <= 0) {
        $error = "请选择有效的公共单词";
    } elseif ($stageId <= 0) {
        $error = "请选择有效的单词阶段";
    } elseif (strlen($remark) > 128) {
        $error = "备注信息不能超过128个字符";
    } else {
        // 检查关联唯一性
        if (isRelationExists($conn, $publicWordId, $stageId, $id)) {
            $error = "该单词与该阶段的关联已存在，请更换";
        } else {
            try {
                if ($id > 0) {
                    // 编辑操作：验证权限
                    if (!hasOperationPermission($conn, $id, $currentAdminId, $currentAdminType)) {
                        throw new Exception("无权编辑该记录（仅可编辑自己添加的非公共校区关联记录）");
                    }

                    // 更新记录
                    $sql = "UPDATE public_word_stage_relation SET 
                            publicWordId = ?, 
                            stageId = ?, 
                            remark = ?";
                            //updateTime = NOW()";
                    // 1-2级管理员可修改校区
                    $bindParams = [$publicWordId, $stageId, $remark];
                    $bindType = "iis";
                    if (in_array($currentAdminType, [1, 2])) {
                        $sql .= ", createCampusId = ?";
                        $bindParams[] = $campusId;
                        $bindType .= "i";
                    }
                    $sql .= " WHERE id = ?";
                    $bindParams[] = $id;
                    $bindType .= "i";
                    
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    
                    // 参数绑定
                    $params = [];
                    foreach ($bindParams as $key => $value) {
                        $params[$key] = &$bindParams[$key];
                    }
                    array_unshift($params, $bindType);
                    call_user_func_array([$stmt, 'bind_param'], $params);
                    
                    if (!$stmt->execute()) {
                        throw new Exception("更新失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "单词阶段关联已成功更新";

                } else {
                    // 新增操作
                    $sql = "INSERT INTO public_word_stage_relation 
                            (publicWordId, stageId, createAdminId, createCampusId, remark, createTime) 
                            VALUES (?, ?, ?, ?, ?, NOW())";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("iiiis", $publicWordId, $stageId, $currentAdminId, $campusId, $remark);
                    if (!$stmt->execute()) {
                        throw new Exception("添加失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "单词阶段关联已成功添加";
                }
            } catch (Exception $e) {
                $error = $e->getMessage();
            }
        }
    }
}

// 获取编辑的记录信息
$editRecord = null;
if (isset($_GET['action']) && $_GET['action'] == 'edit' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    if ($id > 0) {
        // 验证操作权限
        if (!hasOperationPermission($conn, $id, $currentAdminId, $currentAdminType)) {
            $error = "无权编辑该记录（仅可编辑自己添加的非公共校区关联记录）";
        } else {
            // 从视图查询记录
            $sql = "SELECT * FROM public_word_stage_relation_view WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows == 1) {
                $editRecord = $result->fetch_assoc();
            } else {
                $error = "关联记录不存在";
            }
            $stmt->close();
        }
    } else {
        $error = "无效的记录ID";
    }
}

// 获取数据列表：1/2级看所有，10+级看本校区+公共校区
$relationList = [];
if (in_array($currentAdminType, [1, 2])) {
    // 1/2级管理员：查询所有关联
    $sql = "SELECT * FROM public_word_stage_relation_view ORDER BY createTime DESC";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $relationList[] = $row;
        }
        $stmt->close();
    } else {
        $error = "获取关联列表失败：" . $conn->error;
    }
} else {
    // 10+级管理员：仅查询本校区+公共校区的关联
    $sql = "SELECT * FROM public_word_stage_relation_view WHERE createCampusId = ? OR createCampusId = 1 ORDER BY createTime DESC";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param("i", $currentCampusId);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $relationList[] = $row;
        }
        $stmt->close();
    } else {
        $error = "获取关联列表失败：" . $conn->error;
    }
}

// 提前获取可操作ID列表
$operableIds = [];
if (in_array($currentAdminType, [1, 2])) {
    $operableIds = array_column($relationList, 'id');
} else {
    // 10+级仅可操作自己添加的非公共校区记录
    $sql = "SELECT id FROM public_word_stage_relation WHERE createAdminId = ? AND createCampusId != 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $currentAdminId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $operableIds[] = $row['id'];
    }
    $stmt->close();
}

// 获取公共单词列表（用于下拉选择）
$wordList = [];
$sql = "SELECT id, word FROM public_word_book WHERE isEnable = 1 ORDER BY word ASC";
$result = $conn->query($sql);
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $wordList[] = $row;
    }
}

// ========== 核心修复：从word_stage_info_view读取阶段数据 ==========
// 获取单词阶段列表（用于下拉选择）- 从视图读取，仅展示启用的阶段
$stageList = [];
if (in_array($currentAdminType, [1, 2])) {
    // 1/2级管理员：查询所有启用的阶段
    $sql = "SELECT id, stageCode, stageName FROM word_stage_info_view WHERE isEnable = TRUE ORDER BY stageCode ASC";
    $stmt = $conn->prepare($sql);
    $stmt->execute();
} else {
    // 10+级管理员：仅查询本校区+公共校区的启用阶段
    $sql = "SELECT id, stageCode, stageName FROM word_stage_info_view WHERE isEnable = TRUE AND (campusId = ? OR campusId = 1) ORDER BY stageCode ASC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $currentCampusId);
    $stmt->execute();
}
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $stageList[] = $row;
}
$stmt->close();
// ========== 修复结束 ==========

// 关闭数据库连接
$conn->close();

// 生成返回控制台链接
$dashboardUrl = "../admin{$currentAdminType}/admin{$currentAdminType}_dashboard.php";
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>公共单词阶段关联管理</title>
    <!-- 本地CSS资源（已确认路径） -->
    <link rel="stylesheet" href="../tailwind.min.css">
    <link href="../font-awesome-4.7.0/css/font-awesome.min.css" rel="stylesheet">
    
    <!-- 核心样式：弹窗锁定 + 自定义样式 -->
    <style>
        /* 弹窗锁定页面核心样式 */
        .modal-backdrop {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.5);
            display: none; /* 默认隐藏 */
            justify-content: center;
            align-items: center;
            z-index: 9999; /* 最高层级 */
            overflow-y: auto;
            padding: 20px;
        }
        
        .modal {
            background: #fff;
            border-radius: 8px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.15);
            width: 100%;
            max-width: 700px;
            z-index: 10000; /* 高于遮罩层 */
            pointer-events: auto; /* 弹窗内可操作 */
        }
        
        /* body锁定类 - 禁止滚动和底层点击 */
        .modal-open {
            overflow: hidden !important;
            pointer-events: none !important;
        }
        
        /* 自定义样式补充（确保脱离CDN后样式正常） */
        .btn {
            padding: 8px 16px;
            border-radius: 4px;
            font-weight: 500;
            transition: all 0.2s;
            cursor: pointer;
            border: none;
        }
        
        .btn-primary {
            background: #165DFF;
            color: white;
        }
        
        .btn-primary:hover {
            background: #1452e0;
        }
        
        .btn-danger {
            background: #F87272;
            color: white;
        }
        
        .btn-danger:hover {
            background: #f65c5c;
        }
        
        .btn-secondary {
            background: #e5e7eb;
            color: #1f2937;
        }
        
        .btn-secondary:hover {
            background: #d1d5db;
        }
        
        .card {
            background: white;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1);
            padding: 20px;
            margin-bottom: 24px;
        }
        
        .section-title {
            font-size: 18px;
            font-weight: bold;
            color: #1f2937;
            margin-bottom: 16px;
            padding-bottom: 8px;
            border-bottom: 1px solid #e5e7eb;
            display: flex;
            align-items: center;
        }
        
        .campus-tag {
            background: rgba(22, 93, 255, 0.1);
            color: #165DFF;
            padding: 1px 6px;
            border-radius: 3px;
            font-size: 11px;
        }
        
        /* 颜色变量补充 */
        .text-primary { color: #165DFF; }
        .text-success { color: #36D399; }
        .text-danger { color: #F87272; }
        .text-warning { color: #FBBD23; }
        .text-gray-500 { color: #6b7280; }
        .text-gray-800 { color: #1f2937; }
        
        .bg-success\/10 { background-color: rgba(54, 211, 153, 0.1); }
        .bg-danger\/10 { background-color: rgba(248, 114, 114, 0.1); }
        .border-success\/30 { border: 1px solid rgba(54, 211, 153, 0.3); }
        .border-danger\/30 { border: 1px solid rgba(248, 114, 114, 0.3); }
    </style>
</head>
<body class="bg-gray-50 font-sans text-gray-800">
    <!-- 顶部导航 -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <!-- 左侧标题区 -->
                <div class="flex items-center space-x-4">
                    <!-- 返回控制台链接 -->
                    <a href="<?php echo $dashboardUrl; ?>" 
                       class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-arrow-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-link text-primary text-2xl"></i>
                    <span class="text-xl font-bold">公共单词阶段关联管理</span>
                    <span class="text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        <?php echo htmlspecialchars($admin_info['adminName']); ?>（<?php echo $currentAdminType; ?>级）
                    </span>
                </div>
                
                <!-- 右侧退出按钮 -->
                <div>
                    <a href="../logout.php" class="text-gray-500 hover:text-danger flex items-center">
                        <i class="fa fa-sign-out mr-1"></i>退出登录
                    </a>
                </div>
            </div>
        </div>
    </header>

    <!-- 主内容区 -->
    <main class="container mx-auto px-4 pt-20 pb-24">
        <!-- 操作提示 -->
        <?php if ($message): ?>
            <div class="bg-success/10 border border-success/30 text-success px-4 py-3 rounded mb-6 flex items-center">
                <i class="fa fa-check-circle mr-2"></i>
                <?php echo $message; ?>
            </div>
        <?php endif; ?>
        
        <?php if ($error): ?>
            <div class="bg-danger/10 border border-danger/30 text-danger px-4 py-3 rounded mb-6 flex items-center">
                <i class="fa fa-exclamation-circle mr-2"></i>
                <?php echo $error; ?>
            </div>
        <?php endif; ?>
        
        <!-- 关联列表 -->
        <?php if (empty($relationList)): ?>
            <div class="text-center py-12 text-gray-500">
                <i class="fa fa-link text-5xl mb-4"></i>
                <p class="text-lg">暂无单词阶段关联数据</p>
                <p class="mt-2">点击下方按钮添加关联</p>
            </div>
        <?php else: ?>
            <div class="card">
                <h2 class="section-title flex items-center">
                    <i class="fa fa-list-alt text-primary mr-2"></i>
                    单词阶段关联列表
                    <span class="ml-2 text-sm font-normal text-gray-500">(共 <?php echo count($relationList); ?> 条记录)</span>
                </h2>
                
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">英文单词</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">单词阶段</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">创建人</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">创建校区</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">备注</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php foreach ($relationList as $relation): ?>
                                <?php 
                                $canOperate = in_array($relation['id'], $operableIds);
                                $campusDisplay = htmlspecialchars($relation['campusName'] ?: '未知');
                                $stageDisplay = "{$relation['stageCode']} - {$relation['stageName']}";
                                ?>
                                <tr>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm font-medium text-gray-800">
                                            <?php echo htmlspecialchars($relation['word']); ?>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-500"><?php echo htmlspecialchars($stageDisplay); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-500"><?php echo htmlspecialchars($relation['adminName'] ?? '未知'); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-500">
                                            <?php echo $campusDisplay; ?>
                                            <?php if ($relation['createCampusId'] == 1): ?>
                                                <span class="campus-tag ml-2">公共校区</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4">
                                        <div class="text-sm text-gray-500"><?php echo htmlspecialchars($relation['remark'] ?: '无'); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                        <?php if ($canOperate): ?>
                                            <button 
                                                class="edit-btn text-warning hover:text-warning/80 mr-3"
                                                data-id="<?php echo $relation['id']; ?>"
                                                data-publicwordid="<?php echo $relation['publicWordId']; ?>"
                                                data-word="<?php echo htmlspecialchars($relation['word']); ?>"
                                                data-stageid="<?php echo $relation['stageId']; ?>"
                                                data-stagecode="<?php echo htmlspecialchars($relation['stageCode']); ?>"
                                                data-stagename="<?php echo htmlspecialchars($relation['stageName']); ?>"
                                                data-remark="<?php echo htmlspecialchars($relation['remark']); ?>"
                                                data-campusid="<?php echo $relation['createCampusId']; ?>"
                                            >
                                                <i class="fa fa-edit mr-1"></i>编辑
                                            </button>
                                            <button 
                                                class="delete-btn text-danger hover:text-danger/80"
                                                data-id="<?php echo $relation['id']; ?>"
                                                data-word="<?php echo htmlspecialchars($relation['word']); ?>"
                                                data-stage="<?php echo htmlspecialchars($stageDisplay); ?>"
                                            >
                                                <i class="fa fa-trash mr-1"></i>删除
                                            </button>
                                        <?php else: ?>
                                            <span class="text-gray-400 text-xs">无操作权限</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
        
        <!-- 添加按钮（固定在底部上方） -->
        <div class="fixed bottom-20 right-6">
            <button id="addBtn" class="btn btn-primary shadow-lg text-lg w-14 h-14 rounded-full flex items-center justify-center">
                <i class="fa fa-plus"></i>
            </button>
        </div>
    </main>

    <!-- 添加/编辑弹窗 -->
    <div id="relationModal" class="modal-backdrop">
        <div class="modal">
            <div class="modal-header px-6 py-4 border-b border-gray-200 flex justify-between items-center">
                <h3 class="text-lg font-semibold" id="modalTitle">添加单词阶段关联</h3>
                <button onclick="closeModal()" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            <div class="modal-body p-6">
                <form id="relationForm" method="post" class="space-y-4">
                    <input type="hidden" name="id" id="relationId">
                    <input type="hidden" name="originalCampusId" id="originalCampusId" value="">
                    
                    <!-- 英文单词和单词阶段同一行 -->
                    <div class="grid grid-cols-2 gap-4">
                        <div class="flex flex-col">
                            <label for="publicWordId" class="block text-sm font-medium text-gray-700 mb-1">
                                英文单词 <span class="text-danger">*</span>
                            </label>
                            <select id="publicWordId" name="publicWordId" 
                                    class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"
                                    required>
                                <option value="">请选择单词</option>
                                <?php foreach ($wordList as $word): ?>
                                    <option value="<?php echo $word['id']; ?>"><?php echo htmlspecialchars($word['word']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="flex flex-col">
                            <label for="stageId" class="block text-sm font-medium text-gray-700 mb-1">
                                单词阶段 <span class="text-danger">*</span>
                            </label>
                            <select id="stageId" name="stageId" 
                                    class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"
                                    required>
                                <option value="">请选择阶段</option>
                                <?php foreach ($stageList as $stage): ?>
                                    <option value="<?php echo $stage['id']; ?>">
                                        <?php echo htmlspecialchars("{$stage['stageCode']} - {$stage['stageName']}"); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    
                    <!-- 1-2级管理员可设置公共校区 -->
                    <?php if (in_array($currentAdminType, [1, 2])): ?>                    
                    <div>
                        <label class="flex items-center space-x-2 text-sm font-medium text-gray-700">
                            <input type="checkbox" id="setPublicCampus" name="campusId" value="1"
                                class="w-4 h-4 text-primary focus:ring-primary border-gray-300 rounded">
                            <span>设为公共校区（campusId=1）</span>
                        </label>
                    </div>
                    <?php endif; ?>
                    
                    <div class="flex flex-col">
                        <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">
                            备注信息
                        </label>
                        <textarea id="remark" name="remark" rows="2"
                                  maxlength="128"
                                  placeholder="可选备注信息"
                                  class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"></textarea>
                    </div>
                </form>
            </div>
            <div class="modal-footer px-6 py-4 border-t border-gray-200 flex justify-end gap-3">
                <button onclick="closeModal()" class="btn btn-secondary">
                    <i class="fa fa-times mr-1"></i>取消
                </button>
                <button onclick="document.getElementById('relationForm').submit()" class="btn btn-primary">
                    <i class="fa fa-save mr-1"></i><span id="submitBtnText">保存关联</span>
                </button>
            </div>
        </div>
    </div>

    <!-- 删除确认弹窗 -->
    <div id="deleteModal" class="modal-backdrop">
        <div class="modal max-w-md">
            <div class="modal-header px-6 py-4 border-b border-gray-200">
                <h3 class="text-lg font-semibold text-danger">确认删除</h3>
            </div>
            <div class="modal-body p-6">
                <p class="mb-4">您确定要删除单词 <span id="deleteWordName" class="font-medium"></span> 与阶段 <span id="deleteStageName" class="font-medium"></span> 的关联吗？</p>
                <p class="text-sm text-gray-500">删除后数据将无法恢复，请谨慎操作！</p>
                <input type="hidden" id="deleteId">
            </div>
            <div class="modal-footer px-6 py-4 border-t border-gray-200 flex justify-end gap-3">
                <button onclick="closeDeleteModal()" class="btn btn-secondary">
                    <i class="fa fa-times mr-1"></i>取消
                </button>
                <button onclick="confirmDelete()" class="btn btn-danger">
                    <i class="fa fa-trash mr-1"></i>确认删除
                </button>
            </div>
        </div>
    </div>

    <!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
            <?php include '../public/copyright.php'; ?>
        </div>
    </footer>

    <!-- JavaScript（核心修改：弹窗锁定页面逻辑） -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // 核心元素获取
            const relationModal = document.getElementById('relationModal');
            const deleteModal = document.getElementById('deleteModal');
            const body = document.body;

            // 初始化：确保页面加载时弹窗都隐藏
            relationModal.style.display = 'none';
            deleteModal.style.display = 'none';

            // 打开添加弹窗
            document.getElementById('addBtn').addEventListener('click', function() {
                // 先关闭其他弹窗，避免叠加
                deleteModal.style.display = 'none';
                
                // 重置表单数据
                document.getElementById('modalTitle').textContent = '添加单词阶段关联';
                document.getElementById('submitBtnText').textContent = '保存关联';
                document.getElementById('relationForm').reset();
                document.getElementById('relationId').value = '';
                document.getElementById('originalCampusId').value = '';
                <?php if (in_array($currentAdminType, [1, 2])): ?>
                document.getElementById('setPublicCampus').checked = false;
                <?php endif; ?>
                
                // 显示弹窗 + 锁定body
                relationModal.style.display = 'flex';
                body.classList.add('modal-open');
            });
            
            // 打开编辑弹窗
            document.querySelectorAll('.edit-btn').forEach(button => {
                button.addEventListener('click', function() {
                    // 先关闭其他弹窗
                    deleteModal.style.display = 'none';
                    
                    // 获取并填充数据
                    const id = this.getAttribute('data-id');
                    const publicWordId = this.getAttribute('data-publicwordid');
                    const stageId = this.getAttribute('data-stageid');
                    const remark = this.getAttribute('data-remark');
                    const campusId = this.getAttribute('data-campusid');
                    
                    document.getElementById('modalTitle').textContent = '编辑单词阶段关联';
                    document.getElementById('submitBtnText').textContent = '更新关联';
                    document.getElementById('relationId').value = id;
                    document.getElementById('originalCampusId').value = campusId;
                    document.getElementById('publicWordId').value = publicWordId;
                    document.getElementById('stageId').value = stageId;
                    document.getElementById('remark').value = remark;
                    <?php if (in_array($currentAdminType, [1, 2])): ?>
                    document.getElementById('setPublicCampus').checked = campusId == 1;
                    <?php endif; ?>
                    
                    // 显示弹窗 + 锁定body
                    relationModal.style.display = 'flex';
                    body.classList.add('modal-open');
                });
            });
            
            // 关闭关联弹窗
            window.closeModal = function() {
                relationModal.style.display = 'none';
                body.classList.remove('modal-open');
            }
            
            // 点击弹窗背景关闭（仅点击遮罩层时）
            relationModal.addEventListener('click', function(e) {
                if (e.target === relationModal) {
                    closeModal();
                }
            });
            
            // 打开删除弹窗
            document.querySelectorAll('.delete-btn').forEach(button => {
                button.addEventListener('click', function() {
                    // 先关闭其他弹窗
                    relationModal.style.display = 'none';
                    
                    // 填充删除数据
                    const id = this.getAttribute('data-id');
                    const word = this.getAttribute('data-word');
                    const stage = this.getAttribute('data-stage');
                    
                    document.getElementById('deleteId').value = id;
                    document.getElementById('deleteWordName').textContent = word;
                    document.getElementById('deleteStageName').textContent = stage;
                    
                    // 显示弹窗 + 锁定body
                    deleteModal.style.display = 'flex';
                    body.classList.add('modal-open');
                });
            });
            
            // 关闭删除弹窗
            window.closeDeleteModal = function() {
                deleteModal.style.display = 'none';
                body.classList.remove('modal-open');
            }
            
            // 点击删除弹窗背景关闭
            deleteModal.addEventListener('click', function(e) {
                if (e.target === deleteModal) {
                    closeDeleteModal();
                }
            });
            
            // 确认删除
            window.confirmDelete = function() {
                const id = document.getElementById('deleteId').value;
                if (id) {
                    window.location.href = `public_word_stage_relation.php?action=delete&id=${id}`;
                }
            }
            
            // 自动隐藏成功提示
            const successMsg = document.querySelector('.bg-success\\/10');
            if (successMsg) {
                setTimeout(() => {
                    successMsg.style.transition = 'opacity 0.5s';
                    successMsg.style.opacity = '0';
                    setTimeout(() => successMsg.remove(), 500);
                }, 3000);
            }
        });
    </script>
</body>
</html>