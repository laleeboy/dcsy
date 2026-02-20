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

// 引入数据库连接
include '../db_connection.php';

// 初始化提示信息
$error = '';
$message = '';
$uploadDir = '../learn_corner/'; // 文件存储目录

// 确保上传目录存在
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

/**
 * 验证记录是否属于本校区
 */
function isSameCampus($conn, $recordId, $currentCampusId) {
    $sql = "SELECT campusId FROM learn_corner_view WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $recordId);
    $stmt->execute();
    $result = $stmt->get_result();
    $record = $result->fetch_assoc();
    $stmt->close();
    
    return $record && $record['campusId'] == $currentCampusId;
}

/**
 * 验证操作权限（10级可操作本校区所有，>10级仅可操作自己的）
 */
function hasOperationPermission($conn, $recordId, $currentAdminId, $currentAdminType) {
    // 10级管理员拥有本校区全部权限
    if ($currentAdminType == 10) {
        return true;
    }
    
    // >10级管理员仅能操作自己上传的记录
    $sql = "SELECT adminId FROM learn_corner WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $recordId);
    $stmt->execute();
    $result = $stmt->get_result();
    $record = $result->fetch_assoc();
    $stmt->close();
    
    return $record && $record['adminId'] == $currentAdminId;
}

/**
 * 生成带时间戳的文件名
 */
function generateFileName($originalName) {
    $ext = pathinfo($originalName, PATHINFO_EXTENSION);
    $baseName = pathinfo($originalName, PATHINFO_FILENAME);
    return $baseName . '_' . time() . '.' . $ext;
}

/**
 * 获取学习类型列表（本校区）
 */
function getLearnStyles($conn, $currentCampusId) {
    $styles = [];
    $sql = "SELECT ls.id, ls.learnType 
            FROM learn_style ls 
            WHERE ls.campusId = ? 
            ORDER BY ls.learnType";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $currentCampusId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $styles[] = $row;
    }
    $stmt->close();
    return $styles;
}

// 获取学习类型列表（用于表单下拉框）
$learnStyles = getLearnStyles($conn, $currentCampusId);
if (empty($learnStyles)) {
    $error = "请先添加学习类型（<a href='learn_style.php'>点击前往</a>）";
}

// 处理删除操作
if (isset($_GET['action']) && $_GET['action'] == 'delete' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    if ($id <= 0) {
        $error = "无效的记录ID";
    } else {
        // 验证校区归属
        if (!isSameCampus($conn, $id, $currentCampusId)) {
            $error = "无权删除该记录（仅允许操作本校区数据）";
        } 
        // 验证操作权限
        elseif (!hasOperationPermission($conn, $id, $currentAdminId, $currentAdminType)) {
            $error = "无权删除该记录（仅允许操作自己上传的文档）";
        } else {
            // 获取文件路径并删除
            $sql = "SELECT dtUrl FROM learn_corner WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            $record = $result->fetch_assoc();
            $stmt->close();
            
            if ($record && !empty($record['dtUrl']) && file_exists($record['dtUrl'])) {
                unlink($record['dtUrl']); // 删除文件
            }
            
            // 删除数据库记录
            $sql = "DELETE FROM learn_corner WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            if ($stmt->execute()) {
                $message = "文档已成功删除";
            } else {
                $error = "删除失败：" . $conn->error;
            }
            $stmt->close();
        }
    }
}

// 处理表单提交（新增/编辑）
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $learnStyleId = intval($_POST['learnStyleId'] ?? 0);
    $documentName = trim($_POST['documentName'] ?? '');
    $documentDescribe = trim($_POST['documentDescribe'] ?? '');
    $remark = trim($_POST['remark'] ?? '');
    $id = intval($_POST['id'] ?? 0);
    $oldDtUrl = trim($_POST['oldDtUrl'] ?? ''); // 原有文件路径

    // 基础验证
    if (empty($learnStyles)) {
        $error = "请先添加学习类型";
    } elseif ($learnStyleId <= 0) {
        $error = "请选择学习类型";
    } elseif (empty($documentName)) {
        $error = "文档名称不能为空";
    } elseif (strlen($documentName) > 128) {
        $error = "文档名称不能超过128个字符";
    } else {
        $dtUrl = $oldDtUrl;
        $fileUploaded = false;

        // 处理文件上传（新增必须上传，编辑可选）
        if (($id == 0 && isset($_FILES['document']) && $_FILES['document']['error'] == UPLOAD_ERR_OK) || 
            ($id > 0 && isset($_FILES['document']) && $_FILES['document']['error'] == UPLOAD_ERR_OK)) {
            
            $file = $_FILES['document'];
            $allowedTypes = ['application/pdf'];
            $maxSize = 10 * 1024 * 1024; // 10MB

            // 验证文件类型
            if (!in_array($file['type'], $allowedTypes)) {
                $error = "仅支持PDF格式文件";
            }
            // 验证文件大小
            elseif ($file['size'] > $maxSize) {
                $error = "文件大小不能超过10MB";
            } else {
                // 生成带时间戳的文件名
                $fileName = generateFileName($file['name']);
                $targetPath = $uploadDir . $fileName;

                // 移动上传文件
                if (move_uploaded_file($file['tmp_name'], $targetPath)) {
                    $dtUrl = $targetPath;
                    $fileUploaded = true;

                    // 编辑时删除旧文件
                    if ($id > 0 && !empty($oldDtUrl) && file_exists($oldDtUrl) && $oldDtUrl != $dtUrl) {
                        unlink($oldDtUrl);
                    }
                } else {
                    $error = "文件上传失败，请重试";
                }
            }
        } 
        // 新增时必须上传文件
        elseif ($id == 0) {
            $error = "请上传文档文件（PDF格式）";
        }

        if (empty($error)) {
            try {
                if ($id > 0) {
                    // 编辑操作：验证权限
                    if (!isSameCampus($conn, $id, $currentCampusId)) {
                        throw new Exception("无权编辑该记录（仅允许操作本校区数据）");
                    }
                    if (!hasOperationPermission($conn, $id, $currentAdminId, $currentAdminType)) {
                        throw new Exception("无权编辑该记录（仅允许操作自己上传的文档）");
                    }

                    // 更新记录
                    $sql = "UPDATE learn_corner SET 
                            learnStyleId = ?, 
                            documentName = ?, 
                            documentDescribe = ?, 
                            dtUrl = ?, 
                            remark = ? 
                            WHERE id = ?";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("issssi", $learnStyleId, $documentName, $documentDescribe, $dtUrl, $remark, $id);
                    if (!$stmt->execute()) {
                        throw new Exception("更新失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "文档已成功更新";

                } else {
                    // 新增操作：自动填充adminId和创建时间
                    $sql = "INSERT INTO learn_corner 
                            (adminId, learnStyleId, documentName, documentDescribe, dtUrl, creatTime, remark) 
                            VALUES (?, ?, ?, ?, ?, NOW(), ?)";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("iissss", $currentAdminId, $learnStyleId, $documentName, $documentDescribe, $dtUrl, $remark);
                    if (!$stmt->execute()) {
                        throw new Exception("添加失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "文档已成功添加";
                }
            } catch (Exception $e) {
                $error = $e->getMessage();
                // 上传成功但数据库失败时，删除已上传文件
                if ($fileUploaded) {
                    unlink($dtUrl);
                }
            }
        }
    }
}

// 获取编辑的记录信息
$editRecord = null;
if (isset($_GET['action']) && $_GET['action'] == 'edit' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    if ($id > 0) {
        // 验证校区归属
        if (!isSameCampus($conn, $id, $currentCampusId)) {
            $error = "无权编辑该记录（仅允许操作本校区数据）";
        } 
        // 验证操作权限
        elseif (!hasOperationPermission($conn, $id, $currentAdminId, $currentAdminType)) {
            $error = "无权编辑该记录（仅允许操作自己上传的文档）";
        } else {
            $sql = "SELECT * FROM learn_corner WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows == 1) {
                $editRecord = $result->fetch_assoc();
            } else {
                $error = "文档记录不存在";
            }
            $stmt->close();
        }
    } else {
        $error = "无效的记录ID";
    }
}

// 获取本校区文档列表（按学习类型分组）
$docsByType = [];
if (!empty($learnStyles)) {
    $sql = "SELECT * FROM learn_corner_view WHERE campusId = ? ORDER BY learnType, creatTime DESC";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param("i", $currentCampusId);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $typeKey = $row['learnType'];
            if (!isset($docsByType[$typeKey])) {
                $docsByType[$typeKey] = [];
            }
            $docsByType[$typeKey][] = $row;
        }
        $stmt->close();
    } else {
        $error = "获取文档列表失败：" . $conn->error;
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
    <title>学习园地文档管理</title>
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
            .btn {
                @apply px-4 py-2 rounded font-medium transition-colors;
            }
            .btn-primary {
                @apply bg-primary text-white hover:bg-primary/90;
            }
            .btn-danger {
                @apply bg-danger text-white hover:bg-danger/90;
            }
            .btn-secondary {
                @apply bg-gray-200 text-gray-800 hover:bg-gray-300;
            }
            .card {
                @apply bg-white border border-gray-200 rounded-lg shadow-sm p-5 mb-6;
            }
            .modal-backdrop {
                @apply fixed inset-0 bg-black/50 z-50 hidden items-center justify-center p-4;
            }
            .modal {
                @apply bg-white rounded-lg shadow-lg w-full max-w-2xl;
            }
            .section-title {
                @apply text-xl font-bold text-gray-800 mb-4 pb-2 border-b border-gray-200;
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
                    <!-- 返回控制台链接 -->
                    <a href="../admin<?php echo $currentAdminType; ?>/admin<?php echo $currentAdminType; ?>_dashboard.php" 
                       class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-arrow-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-book text-primary text-2xl"></i>
                    <span class="text-xl font-bold">学习园地</span>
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
        
        <!-- 按学习类型分板块展示文档 -->
        <?php if (empty($docsByType) && !empty($learnStyles)): ?>
            <div class="text-center py-12 text-gray-500">
                <i class="fa fa-file-pdf-o text-5xl mb-4"></i>
                <p class="text-lg">暂无文档数据</p>
                <p class="mt-2">点击下方按钮添加学习文档</p>
            </div>
        <?php elseif (!empty($docsByType)): ?>
            <?php foreach ($docsByType as $typeName => $docs): ?>
                <div class="card">
                    <h2 class="section-title flex items-center">
                        <i class="fa fa-folder-open text-primary mr-2"></i>
                        <?php echo htmlspecialchars($typeName); ?>
                        <span class="ml-2 text-sm font-normal text-gray-500">(共 <?php echo count($docs); ?> 个文档)</span>
                    </h2>
                    
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">文档名称</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">补充信息</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">录入人</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">创建时间</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作</th>
                                </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                <?php foreach ($docs as $doc): ?>
                                    <tr>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="text-sm font-medium text-primary hover:underline">
                                                <a href="<?php echo htmlspecialchars($doc['dtUrl']); ?>" target="_blank" rel="noopener">
                                                    <?php echo htmlspecialchars($doc['documentName']); ?>
                                                </a>
                                            </div>
                                            <div class="text-xs text-gray-500 mt-1">
                                                <a href="<?php echo htmlspecialchars($doc['dtUrl']); ?>" download class="flex items-center text-gray-600 hover:text-primary">
                                                    <i class="fa fa-download mr-1"></i>下载文档
                                                </a>
                                            </div>
                                        </td>
                                        <td class="px-6 py-4">
                                            <div class="text-sm text-gray-500"><?php echo htmlspecialchars($doc['documentDescribe'] ?: '无'); ?></div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="text-sm text-gray-500"><?php echo htmlspecialchars($doc['adminName']); ?></div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="text-sm text-gray-500"><?php echo htmlspecialchars($doc['creatTime']); ?></div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                            <?php 
                                            // 权限判断：10级或自己上传的文档可操作
                                            $canOperate = ($currentAdminType == 10) || ($doc['adminId'] == $currentAdminId);
                                            if ($canOperate): 
                                            ?>
                                                <button 
                                                    class="edit-btn text-warning hover:text-warning/80 mr-3"
                                                    data-id="<?php echo $doc['id']; ?>"
                                                    data-learnstyleid="<?php echo $doc['learnStyleId']; ?>"
                                                    data-documentname="<?php echo htmlspecialchars($doc['documentName']); ?>"
                                                    data-documentDescribe="<?php echo htmlspecialchars($doc['documentDescribe']); ?>"
                                                    data-dturl="<?php echo htmlspecialchars($doc['dtUrl']); ?>"
                                                    data-remark="<?php echo htmlspecialchars($doc['remark']); ?>"
                                                >
                                                    <i class="fa fa-edit mr-1"></i>编辑
                                                </button>
                                                <button 
                                                    class="delete-btn text-danger hover:text-danger/80"
                                                    data-id="<?php echo $doc['id']; ?>"
                                                    data-documentname="<?php echo htmlspecialchars($doc['documentName']); ?>"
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
            <?php endforeach; ?>
        <?php endif; ?>
        
        <!-- 添加按钮（固定在底部上方） -->
        <?php if (!empty($learnStyles)): ?>
            <div class="fixed bottom-20 right-6">
                <button id="addBtn" class="btn btn-primary shadow-lg text-lg w-14 h-14 rounded-full flex items-center justify-center">
                    <i class="fa fa-plus"></i>
                </button>
            </div>
        <?php endif; ?>
    </main>

    <!-- 添加/编辑弹窗 -->
    <div id="docModal" class="modal-backdrop">
        <div class="modal">
            <div class="modal-header px-6 py-4 border-b border-gray-200 flex justify-between items-center">
                <h3 class="text-lg font-semibold" id="modalTitle">添加学习文档</h3>
                <button onclick="closeModal()" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            <div class="modal-body p-6">
                <form id="docForm" method="post" enctype="multipart/form-data" class="space-y-4">
                    <input type="hidden" name="id" id="docId">
                    <input type="hidden" name="oldDtUrl" id="oldDtUrl">
                    
                    <div>
                        <label for="learnStyleId" class="block text-sm font-medium text-gray-700 mb-1">
                            学习类型 <span class="text-danger">*</span>
                        </label>
                        <select id="learnStyleId" name="learnStyleId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary">
                            <option value="">-- 请选择学习类型 --</option>
                            <?php foreach ($learnStyles as $style): ?>
                                <option value="<?php echo $style['id']; ?>">
                                    <?php echo htmlspecialchars($style['learnType']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="documentName" class="block text-sm font-medium text-gray-700 mb-1">
                            文档名称 <span class="text-danger">*</span>
                        </label>
                        <input type="text" id="documentName" name="documentName" 
                               maxlength="128"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"
                               required>
                    </div>
                    
                    <div>
                        <label for="documentDescribe" class="block text-sm font-medium text-gray-700 mb-1">
                            补充信息
                        </label>
                        <input type="text" id="documentDescribe" name="documentDescribe" 
                               maxlength="128"
                               placeholder="例如：难度系数高、适合新手等"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary">
                    </div>
                    
                    <div>
                        <label for="document" class="block text-sm font-medium text-gray-700 mb-1">
                            文档文件 <span class="text-danger">*</span>
                        </label>
                        <input type="file" id="document" name="document" accept=".pdf"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary">
                        <p class="text-xs text-gray-500 mt-1" id="fileHint">
                            支持PDF格式，最大10MB（新增必须上传，编辑可选）
                        </p>
                        <div id="currentFile" class="mt-2 text-sm hidden">
                            <span class="text-gray-600">当前文件：</span>
                            <a href="" target="_blank" class="text-primary hover:underline" id="currentFileLink"></a>
                        </div>
                    </div>
                    
                    <div>
                        <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">
                            备注信息
                        </label>
                        <textarea id="remark" name="remark" rows="2"
                                  maxlength="256"
                                  class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"></textarea>
                    </div>
                </form>
            </div>
            <div class="modal-footer px-6 py-4 border-t border-gray-200 flex justify-end gap-3">
                <button onclick="closeModal()" class="btn btn-secondary">
                    <i class="fa fa-times mr-1"></i>取消
                </button>
                <button onclick="document.getElementById('docForm').submit()" class="btn btn-primary">
                    <i class="fa fa-save mr-1"></i><span id="submitBtnText">保存文档</span>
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
                <p class="mb-4">您确定要删除文档 <span id="deleteDocumentName" class="font-medium"></span> 吗？</p>
                <p class="text-sm text-gray-500">删除后文件将无法恢复，请谨慎操作！</p>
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

    <!-- JavaScript -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // 模态框元素
            const docModal = document.getElementById('docModal');
            const deleteModal = document.getElementById('deleteModal');
            
            // 打开添加弹窗
            document.getElementById('addBtn').addEventListener('click', function() {
                document.getElementById('modalTitle').textContent = '添加学习文档';
                document.getElementById('submitBtnText').textContent = '保存文档';
                document.getElementById('docForm').reset();
                document.getElementById('docId').value = '';
                document.getElementById('oldDtUrl').value = '';
                document.getElementById('currentFile').classList.add('hidden');
                document.getElementById('fileHint').textContent = '支持PDF格式，最大10MB（新增必须上传）';
                docModal.style.display = 'flex';
                document.body.style.overflow = 'hidden';
            });
            
            // 打开编辑弹窗
            document.querySelectorAll('.edit-btn').forEach(button => {
                button.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const learnStyleId = this.getAttribute('data-learnstyleid');
                    const documentName = this.getAttribute('data-documentname');
                    const documentDescribe = this.getAttribute('data-documentDescribe');
                    const dtUrl = this.getAttribute('data-dturl');
                    const remark = this.getAttribute('data-remark');
                    
                    // 填充表单数据
                    document.getElementById('modalTitle').textContent = '编辑学习文档';
                    document.getElementById('submitBtnText').textContent = '更新文档';
                    document.getElementById('docId').value = id;
                    document.getElementById('learnStyleId').value = learnStyleId;
                    document.getElementById('documentName').value = documentName;
                    document.getElementById('documentDescribe').value = documentDescribe;
                    document.getElementById('oldDtUrl').value = dtUrl;
                    document.getElementById('remark').value = remark;
                    
                    // 显示当前文件
                    document.getElementById('currentFileLink').href = dtUrl;
                    document.getElementById('currentFileLink').textContent = documentName;
                    document.getElementById('currentFile').classList.remove('hidden');
                    document.getElementById('fileHint').textContent = '支持PDF格式，最大10MB（不修改可不上传）';
                    
                    // 显示弹窗
                    docModal.style.display = 'flex';
                    document.body.style.overflow = 'hidden';
                });
            });
            
            // 关闭文档弹窗
            window.closeModal = function() {
                docModal.style.display = 'none';
                document.body.style.overflow = '';
            }
            
            // 点击文档弹窗背景关闭
            docModal.addEventListener('click', function(e) {
                if (e.target === docModal) {
                    closeModal();
                }
            });
            
            // 打开删除弹窗
            document.querySelectorAll('.delete-btn').forEach(button => {
                button.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const documentName = this.getAttribute('data-documentname');
                    
                    document.getElementById('deleteId').value = id;
                    document.getElementById('deleteDocumentName').textContent = documentName;
                    deleteModal.style.display = 'flex';
                    document.body.style.overflow = 'hidden';
                });
            });
            
            // 关闭删除弹窗
            window.closeDeleteModal = function() {
                deleteModal.style.display = 'none';
                document.body.style.overflow = '';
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
                    window.location.href = `learn_corner.php?action=delete&id=${id}`;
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