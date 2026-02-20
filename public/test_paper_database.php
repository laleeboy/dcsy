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
$currentCampusId = $admin_info['campusId']; // 当前管理员所属校区ID

// 引入数据库连接文件（使用mysqli连接）
include '../db_connection.php';

// 试卷上传处理函数
function uploadPaper($fieldName) {
    $targetDir = '../testpapers/';
    // 检查目录是否存在，不存在则创建
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }
    
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] != UPLOAD_ERR_OK) {
        return ['success' => false, 'message' => '未选择试卷文件或上传失败'];
    }
    
    $tempFile = $_FILES[$fieldName]['tmp_name'];
    $fileType = strtolower(pathinfo($_FILES[$fieldName]['name'], PATHINFO_EXTENSION));
    
    // 生成唯一文件名
    $fileName = uniqid() . '.' . $fileType;
    $targetFile = $targetDir . $fileName;
    
    // 检查文件类型（支持常见文档格式）
    $allowedTypes = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'jpg', 'jpeg', 'png', 'gif'];
    if (!in_array($fileType, $allowedTypes)) {
        return ['success' => false, 'message' => '只允许PDF、Word、Excel、PPT及图片格式的文件'];
    }
    
    // 检查文件大小（限制10MB）
    if ($_FILES[$fieldName]['size'] > 10 * 1024 * 1024) {
        return ['success' => false, 'message' => '文件大小不能超过10MB'];
    }
    
    // 移动上传文件
    if (move_uploaded_file($tempFile, $targetFile)) {
        return ['success' => true, 'path' => 'testpapers/' . $fileName];
    } else {
        return ['success' => false, 'message' => '文件上传失败，请检查服务器权限'];
    }
}

// 获取下拉列表数据（独立表格，不依赖年级）
// 年级列表
$gradeList = [];
$gradeStmt = $conn->query("SELECT id, gradeName FROM grade_info ORDER BY id");
if ($gradeStmt) {
    while ($row = $gradeStmt->fetch_assoc()) {
        $gradeList[$row['id']] = $row['gradeName'];
    }
    $gradeStmt->close();
}

// 教材版本列表（独立表格）
$textbookVersionList = [];
$versionStmt = $conn->query("SELECT id, textbookVersion FROM textbook_version_info ORDER BY textbookVersion");
if ($versionStmt) {
    while ($row = $versionStmt->fetch_assoc()) {
        $textbookVersionList[$row['id']] = $row['textbookVersion'];
    }
    $versionStmt->close();
}

// 科目列表（独立表格）
$subjectList = [];
$subjectStmt = $conn->query("SELECT id, subjectName FROM subject_info ORDER BY subjectName");
if ($subjectStmt) {
    while ($row = $subjectStmt->fetch_assoc()) {
        $subjectList[$row['id']] = $row['subjectName'];
    }
    $subjectStmt->close();
}

// 处理添加试卷记录
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_record'])) {
    // 接收表单数据（自动填充campusId和adminId）
    $gradeId = (int)$_POST['gradeId'];
    $textbookVersionId = (int)$_POST['textbookVersionId'];
    $subjectId = (int)$_POST['subjectId'];
    $unit = trim($_POST['unit']);
    $describe = trim($_POST['describe']);
    $remark = trim($_POST['remark']);
    $tpUrl = '';
    $error = '';
    
    // 处理试卷上传（必传）
    if (!empty($_FILES['tpFile']['name'])) {
        $uploadResult = uploadPaper('tpFile');
        if (!$uploadResult['success']) {
            $error = $uploadResult['message'];
        } else {
            $tpUrl = $uploadResult['path'];
        }
    } else {
        $error = "请上传试卷文件";
    }
    
    // 验证必填字段
    if (empty($error)) {
        if ($gradeId <= 0) $error = "请选择年级";
        elseif ($textbookVersionId <= 0) $error = "请选择教材版本";
        elseif ($subjectId <= 0) $error = "请选择科目";
    }
    
    if (empty($error)) {
        // 插入数据（自动填充campusId和adminId）
        $sql = "INSERT INTO test_paper_database (
                    adminId, campusId, gradeId, textbookVersionId, subjectId,
                    unit, `describe`, tpUrl, remark
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("iiiiissss", 
            $currentAdminId, $currentCampusId, $gradeId, $textbookVersionId, $subjectId,
            $unit, $describe, $tpUrl, $remark
        );
        
        if ($stmt->execute()) {
            $success = "试卷记录添加成功";
        } else {
            $error = "添加失败: " . $conn->error;
        }
        $stmt->close();
    }
}

// 处理编辑试卷记录
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_record'])) {
    $id = (int)$_POST['id'];
    $gradeId = (int)$_POST['gradeId'];
    $textbookVersionId = (int)$_POST['textbookVersionId'];
    $subjectId = (int)$_POST['subjectId'];
    $unit = trim($_POST['unit']);
    $describe = trim($_POST['describe']);
    $remark = trim($_POST['remark']);
    $oldTpUrl = trim($_POST['old_tp_url']);
    $tpUrl = $oldTpUrl; // 默认使用旧文件
    $error = '';
    
    // 处理新文件上传（可选）
    if (!empty($_FILES['tpFile']['name'])) {
        $uploadResult = uploadPaper('tpFile');
        if (!$uploadResult['success']) {
            $error = $uploadResult['message'];
        } else {
            $tpUrl = $uploadResult['path'];
            // 删除旧文件（如果存在）
            if (!empty($oldTpUrl) && file_exists('../' . $oldTpUrl)) {
                unlink('../' . $oldTpUrl);
            }
        }
    }
    
    // 验证记录是否存在及权限
    $checkStmt = $conn->prepare("SELECT campusId, adminId FROM test_paper_database WHERE id = ?");
    $checkStmt->bind_param("i", $id);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    
    if ($checkResult->num_rows === 0) {
        $error = "试卷记录不存在";
    } else {
        $row = $checkResult->fetch_assoc();
        $recordCampusId = $row['campusId'];
        $recordAdminId = $row['adminId'];
        
        // 权限检查1：只能编辑本校区或公共校区（campusId=1）的记录
        if ($recordCampusId != $currentCampusId && $recordCampusId != 1) {
            $error = "您没有权限编辑此记录";
        } 
        // 权限检查2：10级以上管理员只能编辑自己的记录
        elseif ($currentAdminType >= 10 && $recordAdminId != $currentAdminId) {
            $error = "您只能编辑自己上传的试卷";
        } else {
            // 验证必填字段
            if ($gradeId <= 0) $error = "请选择年级";
            elseif ($textbookVersionId <= 0) $error = "请选择教材版本";
            elseif ($subjectId <= 0) $error = "请选择科目";
            elseif (empty($tpUrl)) $error = "试卷文件地址错误";
            
            if (empty($error)) {
                // 执行更新
                $sql = "UPDATE test_paper_database SET 
                        gradeId = ?, textbookVersionId = ?, subjectId = ?, 
                        unit = ?, `describe` = ?, tpUrl = ?, remark = ? 
                        WHERE id = ?";
                $stmt = $conn->prepare($sql);
                $stmt->bind_param("iiissssi", 
                    $gradeId, $textbookVersionId, $subjectId, 
                    $unit, $describe, $tpUrl, $remark, $id
                );
                
                if ($stmt->execute()) {
                    $success = "试卷记录更新成功";
                } else {
                    $error = "更新失败: " . $conn->error;
                }
                $stmt->close();
            }
        }
    }
    $checkStmt->close();
}

// 处理删除试卷记录
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    
    // 验证记录是否存在及权限
    $checkStmt = $conn->prepare("SELECT campusId, adminId, tpUrl FROM test_paper_database WHERE id = ?");
    $checkStmt->bind_param("i", $id);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    $error = '';
    
    if ($checkResult->num_rows === 0) {
        $error = "试卷记录不存在";
    } else {
        $row = $checkResult->fetch_assoc();
        $recordCampusId = $row['campusId'];
        $recordAdminId = $row['adminId'];
        $tpUrl = $row['tpUrl'];
        
        // 权限检查1：只能删除本校区或公共校区（campusId=1）的记录
        if ($recordCampusId != $currentCampusId && $recordCampusId != 1) {
            $error = "您没有权限删除此记录";
        } 
        // 权限检查2：10级以上管理员只能删除自己的记录
        elseif ($currentAdminType >= 10 && $recordAdminId != $currentAdminId) {
            $error = "您只能删除自己上传的试卷";
        } else {
            // 删除文件
            if (!empty($tpUrl) && file_exists('../' . $tpUrl)) {
                unlink('../' . $tpUrl);
            }
            
            // 执行删除
            $delStmt = $conn->prepare("DELETE FROM test_paper_database WHERE id = ?");
            $delStmt->bind_param("i", $id);
            
            if ($delStmt->execute()) {
                $success = "试卷记录已删除";
            } else {
                $error = "删除失败: " . $conn->error;
            }
            $delStmt->close();
        }
    }
    $checkStmt->close();
    
    // 跳转回列表页（保留筛选条件）
    $redirectParams = [];
    if (isset($_GET['gradeId'])) $redirectParams['gradeId'] = $_GET['gradeId'];
    if (isset($_GET['subjectId'])) $redirectParams['subjectId'] = $_GET['subjectId'];
    if (isset($_GET['textbookVersionId'])) $redirectParams['textbookVersionId'] = $_GET['textbookVersionId'];
    if (isset($_GET['keyword'])) $redirectParams['keyword'] = $_GET['keyword'];
    $redirectUrl = "test_paper_database.php" . (empty($redirectParams) ? '' : '?' . http_build_query($redirectParams));
    header("Location: " . $redirectUrl);
    exit();
}

// 分页与筛选处理
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// 筛选条件（四个条件独立联合搜索）
$selectedGradeId = isset($_GET['gradeId']) && is_numeric($_GET['gradeId']) ? (int)$_GET['gradeId'] : 0;
$selectedSubjectId = isset($_GET['subjectId']) && is_numeric($_GET['subjectId']) ? (int)$_GET['subjectId'] : 0;
$selectedVersionId = isset($_GET['textbookVersionId']) && is_numeric($_GET['textbookVersionId']) ? (int)$_GET['textbookVersionId'] : 0;
$keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';

// 数据权限条件：只能查看本校区或公共校区（campusId=1）的记录
$conditions = "WHERE (campusId = {$currentCampusId} OR campusId = 1)";

// 联合搜索条件（四个条件独立生效）
if ($selectedGradeId > 0) {
    $conditions .= " AND gradeId = {$selectedGradeId}";
}
if ($selectedSubjectId > 0) {
    $conditions .= " AND subjectId = {$selectedSubjectId}";
}
if ($selectedVersionId > 0) {
    $conditions .= " AND textbookVersionId = {$selectedVersionId}";
}
if (!empty($keyword)) {
    $keyword = $conn->real_escape_string($keyword);
    $conditions .= " AND (
        unit LIKE '%{$keyword}%' OR 
        `describe` LIKE '%{$keyword}%' OR 
        remark LIKE '%{$keyword}%'
    )";
}

// 获取总记录数（从视图查询）
$total = 0;
$countSql = "SELECT COUNT(*) AS total FROM test_paper_database_view {$conditions}";
$countResult = $conn->query($countSql);
if ($countResult) {
    $rowCount = $countResult->fetch_assoc();
    $total = (int)$rowCount['total'];
    $countResult->close();
}

// 计算总页数
$totalPages = ceil($total / $limit);

// 获取当前页数据（从视图查询）
$records = [];
$listSql = "SELECT * FROM test_paper_database_view 
            {$conditions} 
            ORDER BY id DESC 
            LIMIT {$limit} OFFSET {$offset}";
$listResult = $conn->query($listSql);
if ($listResult) {
    while ($row = $listResult->fetch_assoc()) {
        // 标记是否为当前管理员上传的记录
        $row['is_own'] = ($row['adminId'] == $currentAdminId);
        $records[] = $row;
    }
    $listResult->close();
}

// 关闭数据库连接
$conn->close();

// 生成对应级别控制台链接
$dashboardUrl = "../admin{$currentAdminType}/admin{$currentAdminType}_dashboard.php";
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>试卷库管理</title>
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
                max-width: 600px !important;
                width: 90% !important;
            }
            .file-link {
                @apply text-primary hover:text-primary/80 underline flex items-center;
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
                    <i class="fa fa-book text-primary text-2xl ml-4 mr-2"></i>
                    <span class="text-xl font-bold text-gray-800">试卷库管理</span>
                    <span class="ml-3 text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        权限: <?php echo $currentAdminType; ?>级管理员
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
        <!-- 页面标题 + 权限说明 -->
        <div class="mb-6">
            <h1 class="text-xl font-bold text-gray-800">试卷库管理</h1>
            <p class="text-gray-500">
                权限说明：您可管理本校区及公共校区的试卷，<?php echo $currentAdminType >= 10 ? '且只能修改/删除自己上传的试卷' : ''; ?>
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
        
        <!-- 搜索区：四个条件联合搜索 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 p-4 mb-6">
            <form method="get" class="space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                    <!-- 年级筛选（独立） -->
                    <div>
                        <label for="gradeId" class="block text-sm font-medium text-gray-700 mb-1">年级</label>
                        <select id="gradeId" name="gradeId"
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">-- 全部年级 --</option>
                            <?php foreach ($gradeList as $id => $name): ?>
                            <option value="<?php echo $id; ?>" <?php echo $selectedGradeId == $id ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($name); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <!-- 科目筛选（独立） -->
                    <div>
                        <label for="subjectId" class="block text-sm font-medium text-gray-700 mb-1">科目</label>
                        <select id="subjectId" name="subjectId"
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">-- 全部科目 --</option>
                            <?php foreach ($subjectList as $id => $name): ?>
                            <option value="<?php echo $id; ?>" <?php echo $selectedSubjectId == $id ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($name); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <!-- 教材版本筛选（独立） -->
                    <div>
                        <label for="textbookVersionId" class="block text-sm font-medium text-gray-700 mb-1">教材版本</label>
                        <select id="textbookVersionId" name="textbookVersionId"
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">-- 全部版本 --</option>
                            <?php foreach ($textbookVersionList as $id => $name): ?>
                            <option value="<?php echo $id; ?>" <?php echo $selectedVersionId == $id ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($name); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <!-- 模糊搜索框 -->
                    <div>
                        <label for="keyword" class="block text-sm font-medium text-gray-700 mb-1">模糊搜索</label>
                        <div class="flex">
                            <input type="text" id="keyword" name="keyword" placeholder="单元/描述/备注关键词" 
                                   value="<?php echo htmlspecialchars($keyword); ?>"
                                   class="flex-1 px-3 py-2 border border-gray-300 rounded-l focus:outline-none focus:ring-1 focus:ring-primary">
                            <button type="submit" class="bg-primary text-white px-3 py-2 rounded-r hover:bg-primary/90">
                                <i class="fa fa-search"></i>
                            </button>
                        </div>
                    </div>
                </div>
                
                <!-- 操作按钮 -->
                <div class="flex justify-between items-center">
                    <?php if ($selectedGradeId > 0 || $selectedSubjectId > 0 || $selectedVersionId > 0 || !empty($keyword)): ?>
                    <a href="test_paper_database.php" class="text-gray-500 hover:text-gray-700 text-sm">
                        <i class="fa fa-refresh mr-1"></i> 重置筛选条件
                    </a>
                    <?php endif; ?>
                    
                    <button id="add-record-btn" type="button" class="btn btn-primary">
                        <i class="fa fa-plus mr-1"></i> 添加试卷
                    </button>
                </div>
            </form>
        </div>
        
        <!-- 试卷记录列表 -->
        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">ID</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">年级</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">教材版本</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">科目</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">单元/章节</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">描述信息</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">试卷文件</th>
                            <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">录入人</th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($records)): ?>
                        <tr>
                            <td colspan="9" class="px-4 py-8 text-center text-gray-500">
                                没有找到匹配的试卷记录
                            </td>
                        </tr>
                        <?php else: ?>
                        <?php foreach ($records as $record): ?>
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3 text-sm text-gray-500"><?php echo $record['id']; ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($record['gradeName'] ?? '未知'); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($record['textbookVersion'] ?? '未知'); ?></td>
                            <td class="px-4 py-3 text-sm font-medium text-gray-900"><?php echo htmlspecialchars($record['subjectName'] ?? '未知'); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-800"><?php echo htmlspecialchars($record['unit'] ?? '无'); ?></td>
                            <td class="px-4 py-3 text-sm text-gray-600">
                                <?php echo htmlspecialchars($record['describe'] ?? '无'); ?>
                                <?php if (!empty($record['remark'])): ?>
                                    <div class="text-xs text-gray-400 mt-1">备注：<?php echo htmlspecialchars($record['remark']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 text-sm">
                                <?php if (!empty($record['tpUrl'])): ?>
                                <a href="../<?php echo htmlspecialchars($record['tpUrl']); ?>" target="_blank" class="file-link">
                                    <i class="fa fa-file-text-o mr-1"></i>查看文件
                                </a>
                                <?php else: ?>
                                <span class="text-gray-400 text-sm">无文件</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 text-sm text-gray-800 font-medium">
                                <?php echo htmlspecialchars($record['adminName'] ?? '未知'); ?>
                                <?php if ($record['is_own']): ?>
                                    <span class="ml-1 text-xs bg-blue-50 text-blue-600 px-1.5 py-0.5 rounded">自己</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 text-sm font-medium text-right">
                                <!-- 编辑按钮（权限控制） -->
                                <?php if (($record['is_own']) || ($currentAdminType < 10 && ($record['campusId'] == $currentCampusId || $record['campusId'] == 1))): ?>
                                <button class="edit-record text-primary hover:text-primary/80 mr-3" 
                                        data-id="<?php echo htmlspecialchars($record['id']); ?>"
                                        data-gradeid="<?php echo htmlspecialchars($record['gradeId']); ?>"
                                        data-textbookversionid="<?php echo htmlspecialchars($record['textbookVersionId']); ?>"
                                        data-subjectid="<?php echo htmlspecialchars($record['subjectId']); ?>"
                                        data-unit="<?php echo htmlspecialchars($record['unit'] ?? ''); ?>"
                                        data-describe="<?php echo htmlspecialchars($record['describe'] ?? ''); ?>"
                                        data-tpurl="<?php echo htmlspecialchars($record['tpUrl'] ?? ''); ?>"
                                        data-remark="<?php echo htmlspecialchars($record['remark'] ?? ''); ?>">
                                    <i class="fa fa-pencil mr-1"></i>编辑
                                </button>
                                <?php else: ?>
                                <span class="text-gray-300 mr-3 cursor-not-allowed"><i class="fa fa-pencil mr-1"></i>编辑</span>
                                <?php endif; ?>
                                
                                <!-- 删除按钮（权限控制） -->
                                <?php if (($record['is_own']) || ($currentAdminType < 10 && ($record['campusId'] == $currentCampusId || $record['campusId'] == 1))): ?>
                                <a href="?delete=<?php echo $record['id']; ?><?php 
                                    echo $selectedGradeId ? '&gradeId=' . $selectedGradeId : '';
                                    echo $selectedSubjectId ? '&subjectId=' . $selectedSubjectId : '';
                                    echo $selectedVersionId ? '&textbookVersionId=' . $selectedVersionId : '';
                                    echo $keyword ? '&keyword=' . urlencode($keyword) : '';
                                ?>" class="text-danger hover:text-danger/80"
                                   onclick="return confirm('确定要删除此试卷记录吗？删除后文件将无法恢复！')">
                                    <i class="fa fa-trash mr-1"></i>删除
                                </a>
                                <?php else: ?>
                                <span class="text-gray-300 cursor-not-allowed"><i class="fa fa-trash mr-1"></i>删除</span>
                                <?php endif; ?>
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
                    <a href="?page=1<?php 
                        echo $selectedGradeId ? '&gradeId=' . $selectedGradeId : '';
                        echo $selectedSubjectId ? '&subjectId=' . $selectedSubjectId : '';
                        echo $selectedVersionId ? '&textbookVersionId=' . $selectedVersionId : '';
                        echo $keyword ? '&keyword=' . urlencode($keyword) : '';
                    ?>" class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">首页</a>
                    <a href="?page=<?php echo $page - 1; ?><?php 
                        echo $selectedGradeId ? '&gradeId=' . $selectedGradeId : '';
                        echo $selectedSubjectId ? '&subjectId=' . $selectedSubjectId : '';
                        echo $selectedVersionId ? '&textbookVersionId=' . $selectedVersionId : '';
                        echo $keyword ? '&keyword=' . urlencode($keyword) : '';
                    ?>" class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">上一页</a>
                    <?php endif; ?>
                    
                    <span class="px-3 py-1 border border-primary bg-primary text-white rounded text-sm"><?php echo $page; ?></span>
                    
                    <?php if ($page < $totalPages): ?>
                    <a href="?page=<?php echo $page + 1; ?><?php 
                        echo $selectedGradeId ? '&gradeId=' . $selectedGradeId : '';
                        echo $selectedSubjectId ? '&subjectId=' . $selectedSubjectId : '';
                        echo $selectedVersionId ? '&textbookVersionId=' . $selectedVersionId : '';
                        echo $keyword ? '&keyword=' . urlencode($keyword) : '';
                    ?>" class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">下一页</a>
                    <a href="?page=<?php echo $totalPages; ?><?php 
                        echo $selectedGradeId ? '&gradeId=' . $selectedGradeId : '';
                        echo $selectedSubjectId ? '&subjectId=' . $selectedSubjectId : '';
                        echo $selectedVersionId ? '&textbookVersionId=' . $selectedVersionId : '';
                        echo $keyword ? '&keyword=' . urlencode($keyword) : '';
                    ?>" class="px-3 py-1 border border-gray-300 rounded text-sm hover:bg-gray-100">末页</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </main>
    
    <!-- 添加试卷记录弹窗 -->
    <div id="add-record-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">添加试卷</h3>
                <button id="close-add-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" enctype="multipart/form-data" class="p-4">
                <input type="hidden" name="add_record" value="1">
                
                <!-- 隐藏提示：自动填充信息 -->
                <div class="mb-4 p-2 bg-blue-50 text-blue-700 text-sm rounded">
                    <i class="fa fa-info-circle mr-1"></i> 录入人默认当前管理员（<?php echo htmlspecialchars($admin_info['adminName']); ?>）
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="add-gradeId" class="block text-sm font-medium text-gray-700 mb-1">年级 <span class="text-danger">*</span></label>
                        <select id="add-gradeId" name="gradeId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">-- 选择年级 --</option>
                            <?php foreach ($gradeList as $id => $name): ?>
                            <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="add-textbookVersionId" class="block text-sm font-medium text-gray-700 mb-1">教材版本 <span class="text-danger">*</span></label>
                        <select id="add-textbookVersionId" name="textbookVersionId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">-- 选择教材版本 --</option>
                            <?php foreach ($textbookVersionList as $id => $name): ?>
                            <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="add-subjectId" class="block text-sm font-medium text-gray-700 mb-1">科目 <span class="text-danger">*</span></label>
                        <select id="add-subjectId" name="subjectId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">-- 选择科目 --</option>
                            <?php foreach ($subjectList as $id => $name): ?>
                            <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="add-unit" class="block text-sm font-medium text-gray-700 mb-1">单元/章节</label>
                        <input type="text" id="add-unit" name="unit" 
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                               placeholder="如：第1单元、第3章等">
                    </div>
                </div>
                
                <div class="mb-4">
                    <label for="add-describe" class="block text-sm font-medium text-gray-700 mb-1">描述信息</label>
                    <input type="text" id="add-describe" name="describe" 
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                           placeholder="如：难度系数高、期中测试卷等">
                </div>
                
                <div class="mb-4">
                    <label for="add-tpFile" class="block text-sm font-medium text-gray-700 mb-1">试卷文件 <span class="text-danger">*</span></label>
                    <input type="file" id="add-tpFile" name="tpFile" 
                           accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png,.gif" required
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    <p class="mt-1 text-xs text-gray-500">支持PDF、Word、Excel、PPT及图片格式，最大10MB</p>
                </div>
                
                <div class="mb-6">
                    <label for="add-remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="add-remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                              placeholder="请输入备注信息（选填）"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-add" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">添加试卷</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- 编辑试卷记录弹窗 -->
    <div id="edit-record-modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="absolute inset-0 bg-black/50 modal-backdrop"></div>
        <!-- 内容层 -->
        <div class="relative bg-white rounded-lg shadow-lg modal-content">
            <div class="p-4 border-b flex justify-between items-center">
                <h3 class="font-medium text-lg">编辑试卷</h3>
                <button id="close-edit-modal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            
            <form method="post" enctype="multipart/form-data" class="p-4">
                <input type="hidden" name="edit_record" value="1">
                <input type="hidden" id="edit-id" name="id" value="">
                <input type="hidden" id="edit-old-tp-url" name="old_tp_url" value="">
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-gradeId" class="block text-sm font-medium text-gray-700 mb-1">年级 <span class="text-danger">*</span></label>
                        <select id="edit-gradeId" name="gradeId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">-- 选择年级 --</option>
                            <?php foreach ($gradeList as $id => $name): ?>
                            <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="edit-textbookVersionId" class="block text-sm font-medium text-gray-700 mb-1">教材版本 <span class="text-danger">*</span></label>
                        <select id="edit-textbookVersionId" name="textbookVersionId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">-- 选择教材版本 --</option>
                            <?php foreach ($textbookVersionList as $id => $name): ?>
                            <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="edit-subjectId" class="block text-sm font-medium text-gray-700 mb-1">科目 <span class="text-danger">*</span></label>
                        <select id="edit-subjectId" name="subjectId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                            <option value="">-- 选择科目 --</option>
                            <?php foreach ($subjectList as $id => $name): ?>
                            <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="edit-unit" class="block text-sm font-medium text-gray-700 mb-1">单元/章节</label>
                        <input type="text" id="edit-unit" name="unit" 
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                               placeholder="如：第1单元、第3章等">
                    </div>
                </div>
                
                <div class="mb-4">
                    <label for="edit-describe" class="block text-sm font-medium text-gray-700 mb-1">描述信息</label>
                    <input type="text" id="edit-describe" name="describe" 
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                           placeholder="如：难度系数高、期中测试卷等">
                </div>
                
                <div class="mb-4">
                    <label for="edit-tpFile" class="block text-sm font-medium text-gray-700 mb-1">试卷文件（重新上传将替换旧文件）</label>
                    <input type="file" id="edit-tpFile" name="tpFile" 
                           accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png,.gif"
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    <p class="mt-1 text-xs text-gray-500">支持PDF、Word、Excel、PPT及图片格式，最大10MB</p>
                    
                    <!-- 现有文件预览 -->
                    <div id="edit-file-preview" class="mt-2 hidden">
                        <p class="text-xs text-gray-600 mb-1">现有文件：</p>
                        <a href="" target="_blank" class="file-link" id="edit-file-link">
                            <i class="fa fa-file-text-o mr-1"></i>查看当前文件
                        </a>
                    </div>
                </div>
                
                <div class="mb-6">
                    <label for="edit-remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="edit-remark" name="remark" rows="2"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                              placeholder="请输入备注信息（选填）"></textarea>
                </div>
                
                <div class="flex justify-end gap-3">
                    <button type="button" id="cancel-edit" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">保存修改</button>
                </div>
            </form>
        </div>
    </div>
	<!-- 页脚 -->
	<br><br>
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
           <?php include '../public/copyright.php'; ?>
        </div>
    </footer>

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
        
        // 添加试卷模态框
        addRecordBtn.addEventListener('click', () => showModal(addRecordModal));
        closeAddModal.addEventListener('click', () => hideModal(addRecordModal));
        cancelAdd.addEventListener('click', () => hideModal(addRecordModal));
        
        // 编辑试卷模态框
        editButtons.forEach(button => {
            button.addEventListener('click', () => {
                // 获取记录数据
                const recordData = {
                    id: button.dataset.id,
                    gradeid: button.dataset.gradeid,
                    textbookversionid: button.dataset.textbookversionid,
                    subjectid: button.dataset.subjectid,
                    unit: button.dataset.unit || '',
                    describe: button.dataset.describe || '',
                    tpurl: button.dataset.tpurl || '',
                    remark: button.dataset.remark || ''
                };
                
                // 填充表单数据
                document.getElementById('edit-id').value = recordData.id;
                document.getElementById('edit-gradeId').value = recordData.gradeid;
                document.getElementById('edit-textbookVersionId').value = recordData.textbookversionid;
                document.getElementById('edit-subjectId').value = recordData.subjectid;
                document.getElementById('edit-unit').value = recordData.unit;
                document.getElementById('edit-describe').value = recordData.describe;
                document.getElementById('edit-remark').value = recordData.remark;
                document.getElementById('edit-old-tp-url').value = recordData.tpurl;
                
                // 处理文件预览
                const previewContainer = document.getElementById('edit-file-preview');
                const fileLink = document.getElementById('edit-file-link');
                if (recordData.tpurl) {
                    fileLink.href = '../' + recordData.tpurl;
                    previewContainer.classList.remove('hidden');
                } else {
                    previewContainer.classList.add('hidden');
                }
                
                showModal(editRecordModal);
            });
        });
        
        // 编辑弹窗关闭事件
        closeEditModal.addEventListener('click', () => hideModal(editRecordModal));
        cancelEdit.addEventListener('click', () => hideModal(editRecordModal));
        
        // ESC键关闭弹窗功能
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') { 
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