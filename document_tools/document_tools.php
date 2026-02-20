<?php
session_start();
error_reporting(E_ALL);
ini_set('display_errors', 1);

// 权限验证-未登录跳转登录页
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

// 获取管理员信息
$admin_info = $_SESSION['admin_info'];
$currentAdminType = $admin_info['adminType'];
$currentAdminId = $admin_info['id'];
$currentCampusId = $admin_info['campusId'];

// 引入数据库连接
include '../db_connection.php';

// 文档存储目录
$uploadDir = '../document_tools/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

// 生成带时间戳的文件名
function generateFileName($originalName) {
    $ext = pathinfo($originalName, PATHINFO_EXTENSION);
    $baseName = pathinfo($originalName, PATHINFO_FILENAME);
    $baseName = preg_replace('/[^a-zA-Z0-9_.-]/', '', $baseName);
    return $baseName . '_' . time() . '.' . $ext;
}

// 检查操作权限
function hasPermission($docAdminId) {
    global $currentAdminType, $currentAdminId;
    return $currentAdminType == 10 || $docAdminId == $currentAdminId;
}

// 检查校区归属
function isSameCampus($conn, $adminId) {
    global $currentCampusId;
    $sql = "SELECT campusId FROM admin_info WHERE id = ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return false;
    
    $stmt->bind_param("i", $adminId);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    $stmt->close();
    
    return $row && $row['campusId'] == $currentCampusId;
}

// 处理删除操作（核心删除逻辑）
$error = '';
$message = '';
if (isset($_GET['action']) && $_GET['action'] == 'delete' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    if ($id <= 0) {
        $error = "无效的文档ID";
    } else {
        // 1. 获取文档信息（用于权限验证和文件删除）
        $sql = "SELECT adminId, dtUrl, documentName FROM document_tools WHERE id = ?";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            $error = "数据库错误：" . $conn->error;
        } else {
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows != 1) {
                $error = "文档不存在或已被删除";
            } else {
                $doc = $result->fetch_assoc();
                $stmt->close();

                // 2. 权限验证
                if (!isSameCampus($conn, $doc['adminId'])) {
                    $error = "无权操作其他校区的文档";
                } elseif (!hasPermission($doc['adminId'])) {
                    $error = "无权删除该文档（仅创建者或10级管理员可删除）";
                } else {
                    // 3. 执行数据库删除
                    $deleteSql = "DELETE FROM document_tools WHERE id = ?";
                    $deleteStmt = $conn->prepare($deleteSql);
                    $deleteStmt->bind_param("i", $id);
                    
                    if ($deleteStmt->execute()) {
                        // 4. 删除服务器上的文件
                        $filePath = $uploadDir . basename($doc['dtUrl']);
                        if (file_exists($filePath)) {
                            if (unlink($filePath)) {
                                $message = "文档《" . htmlspecialchars($doc['documentName']) . "》已成功删除（含文件）";
                            } else {
                                $message = "文档《" . htmlspecialchars($doc['documentName']) . "》数据库记录已删除，但文件删除失败（可能权限不足）";
                            }
                        } else {
                            $message = "文档《" . htmlspecialchars($doc['documentName']) . "》已删除（原文件不存在）";
                        }
                    } else {
                        $error = "删除失败：" . $conn->error;
                    }
                    $deleteStmt->close();
                }
            }
        }
    }
}

// 处理表单提交（新增/编辑）
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $documentName = trim($_POST['documentName'] ?? '');
    $describe = trim($_POST['describe'] ?? '');
    $remark = trim($_POST['remark'] ?? '');
    $id = isset($_POST['id']) ? intval($_POST['id']) : 0;

    if (empty($documentName)) {
        $error = "文档名称不能为空";
    } else {
        $fileName = '';
        $fileError = '';
        if ($_FILES['documentFile']['error'] == UPLOAD_ERR_OK) {
            $fileInfo = new finfo(FILEINFO_MIME_TYPE);
            $mimeType = $fileInfo->file($_FILES['documentFile']['tmp_name']);
            
            // 允许的MIME类型（包含所有Office格式及常见文件类型）
            $allowedTypes = [
                // Office文档（新版）
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document', // .docx
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', // .xlsx
                'application/vnd.openxmlformats-officedocument.presentationml.presentation', // .pptx
                // Office文档（旧版）
                'application/msword', // .doc
                'application/vnd.ms-excel', // .xls
                'application/vnd.ms-powerpoint', // .ppt
                // 其他常见格式
                'application/pdf', // .pdf
                'application/zip', // .zip
                'application/x-rar-compressed', // .rar
                'text/plain', // .txt
                'image/jpeg', // .jpg
                'image/png', // .png
                'image/gif', // .gif
                'application/vnd.ms-access', // .mdb
                'application/vnd.visio', // .vsd
                'application/vnd.adobe.acrobat.reader' // .pdf（补充）
            ];

            if (!in_array($mimeType, $allowedTypes)) {
                $fileError = "不支持的文件格式，请上传Office文档、PDF、图片或压缩文件";
            } else {
                $originalName = $_FILES['documentFile']['name'];
                $fileName = generateFileName($originalName);
                $targetPath = $uploadDir . $fileName;
                if (!move_uploaded_file($_FILES['documentFile']['tmp_name'], $targetPath)) {
                    $fileError = "文件上传失败，请检查目录权限";
                }
            }
        } elseif (!$id) {
            $fileError = "请上传文档文件";
        }

        if ($fileError) {
            $error = $fileError;
        } else {
            try {
                if ($id > 0) {
                    $sql = "SELECT adminId, dtUrl FROM document_tools WHERE id = ?";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("i", $id);
                    $stmt->execute();
                    $result = $stmt->get_result();
                    if ($result->num_rows != 1) {
                        throw new Exception("文档不存在");
                    }
                    $doc = $result->fetch_assoc();
                    $stmt->close();

                    if (!isSameCampus($conn, $doc['adminId'])) {
                        throw new Exception("无权操作其他校区的文档");
                    } elseif (!hasPermission($doc['adminId'])) {
                        throw new Exception("无权编辑该文档");
                    }

                    $dtUrl = $fileName ? $fileName : $doc['dtUrl'];
                    $updateSql = "UPDATE document_tools SET 
                                  documentName = ?, 
                                  `describe` = ?, 
                                  dtUrl = ?, 
                                  remark = ? 
                                  WHERE id = ?";
                    $updateStmt = $conn->prepare($updateSql);
                    if (!$updateStmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $updateStmt->bind_param("ssssi", $documentName, $describe, $dtUrl, $remark, $id);
                    if (!$updateStmt->execute()) {
                        throw new Exception("更新失败：" . $conn->error);
                    }
                    $updateStmt->close();

                    if ($fileName && $doc['dtUrl'] != $fileName) {
                        $oldFilePath = $uploadDir . basename($doc['dtUrl']);
                        if (file_exists($oldFilePath)) {
                            unlink($oldFilePath);
                        }
                    }
                    $message = "文档已成功更新";

                } else {
                    if (empty($fileName)) {
                        throw new Exception("文件上传失败");
                    }
                    $creatTime = date('Y-m-d H:i:s');
                    $insertSql = "INSERT INTO document_tools 
                                  (adminId, documentName, `describe`, dtUrl, creatTime, remark) 
                                  VALUES (?, ?, ?, ?, ?, ?)";
                    $insertStmt = $conn->prepare($insertSql);
                    if (!$insertStmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $insertStmt->bind_param("isssss", $currentAdminId, $documentName, $describe, $fileName, $creatTime, $remark);
                    if (!$insertStmt->execute()) {
                        throw new Exception("添加失败：" . $conn->error);
                    }
                    $insertStmt->close();
                    $message = "文档已成功上传";
                    $documentName = $describe = $remark = '';
                }
            } catch (Exception $e) {
                $error = $e->getMessage();
                if ($fileName && file_exists($uploadDir . $fileName)) {
                    unlink($uploadDir . $fileName);
                }
            }
        }
    }
}

// 获取编辑的文档信息
$editDoc = null;
if (isset($_GET['action']) && $_GET['action'] == 'edit' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    if ($id > 0) {
        $sql = "SELECT * FROM document_tools WHERE id = ?";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            $error = "数据库错误：" . $conn->error;
        } else {
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows == 1) {
                $editDoc = $result->fetch_assoc();
                if (!isSameCampus($conn, $editDoc['adminId'])) {
                    $error = "无权操作其他校区的文档";
                    $editDoc = null;
                } elseif (!hasPermission($editDoc['adminId'])) {
                    $error = "无权编辑该文档";
                    $editDoc = null;
                }
            } else {
                $error = "文档不存在";
            }
            $stmt->close();
        }
    } else {
        $error = "无效的文档ID";
    }
}

// 获取本校区文档列表
$documents = [];
$sql = "SELECT * FROM document_tools_view WHERE campusId = ? ORDER BY creatTime DESC";
$stmt = $conn->prepare($sql);
if ($stmt) {
    $stmt->bind_param("i", $currentCampusId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $documents[] = $row;
    }
    $stmt->close();
} else {
    $error = "获取文档列表失败：" . $conn->error;
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>文档工具管理</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    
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
            .upload-icon-container {
                @apply fixed bottom-20 right-6 z-20;
            }
            .upload-icon {
                @apply w-14 h-14 bg-primary text-white rounded-full flex items-center justify-center shadow-lg 
                       cursor-pointer hover:bg-primary/90 transition-all transform hover:scale-105;
            }
            /* 弹窗样式 */
            .modal-backdrop {
                position: fixed;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background: rgba(0,0,0,0.5);
                z-index: 1000;
                display: none;
                align-items: center;
                justify-content: center;
                padding: 1rem;
            }
            .modal {
                background: white;
                border-radius: 0.5rem;
                width: 100%;
                max-width: 500px;
                box-shadow: 0 4px 20px rgba(0,0,0,0.15);
            }
            .delete-modal {
                max-width: 400px;
            }
        }
    </style>
</head>
<body class="bg-gray-50 font-sans">
    <!-- 顶部导航 -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-10">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <div class="flex items-center space-x-4">
                    <a href="../admin<?php echo $currentAdminType; ?>/admin<?php echo $currentAdminType; ?>_dashboard.php" 
                       class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-arrow-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-file-text-o text-primary text-2xl"></i>
                    <span class="text-xl font-bold">文档工具管理</span>
                </div>
                <div class="flex items-center">
                    <span class="text-sm mr-4">
                        <?php echo htmlspecialchars($admin_info['adminName']); ?>（<?php echo $currentAdminType; ?>级）
                    </span>
                    <a href="../logout.php" class="text-gray-500 hover:text-danger">
                        <i class="fa fa-sign-out"></i>
                    </a>
                </div>
            </div>
        </div>
    </header>

    <!-- 主内容区 -->
    <main class="container mx-auto px-4 pt-20 pb-20">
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
        
        <!-- 工具文档（原文档列表）- 放在主要位置 -->
        <div class="card">
            <div class="flex justify-between items-center mb-4">
                <h2 class="text-lg font-semibold">工具文档</h2>
                <p class="text-sm text-gray-500">共 <?php echo count($documents); ?> 个文档</p>
            </div>
            
            <?php if (empty($documents)): ?>
                <div class="text-center py-8 text-gray-500">
                    <i class="fa fa-file-o text-4xl mb-2"></i>
                    <p>暂无文档数据</p>
                    <p class="mt-2 text-sm">点击右下角图标上传新文档</p>
                </div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead>
                            <tr class="bg-gray-50">
                                <th class="px-6 py-3 text-left text-sm font-medium text-gray-500">文档名称</th>
                                <th class="px-6 py-3 text-left text-sm font-medium text-gray-500">文件类型</th>
                                <th class="px-6 py-3 text-left text-sm font-medium text-gray-500">上传人</th>
                                <th class="px-6 py-3 text-left text-sm font-medium text-gray-500">上传时间</th>
                                <th class="px-6 py-3 text-left text-sm font-medium text-gray-500">操作</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php foreach ($documents as $doc): ?>
                                <tr>
                                    <td class="px-6 py-4">
                                        <div class="font-medium"><?php echo htmlspecialchars($doc['documentName']); ?></div>
                                        <div class="text-sm text-gray-500"><?php echo htmlspecialchars($doc['describe'] ?: '无描述'); ?></div>
                                    </td>
                                    <td class="px-6 py-4 text-sm">
                                        <?php 
                                        // 提取文件扩展名并显示
                                        $ext = pathinfo($doc['dtUrl'], PATHINFO_EXTENSION);
                                        echo strtoupper($ext) . '文件'; 
                                        ?>
                                    </td>
                                    <td class="px-6 py-4 text-sm"><?php echo htmlspecialchars($doc['adminName']); ?></td>
                                    <td class="px-6 py-4 text-sm"><?php echo htmlspecialchars($doc['creatTime']); ?></td>
                                    <td class="px-6 py-4 text-sm">
                                        <a href="../document_tools/<?php echo htmlspecialchars($doc['dtUrl']); ?>" target="_blank" 
                                           class="text-primary hover:underline mr-3">查看</a>
                                        <a href="../document_tools/<?php echo htmlspecialchars($doc['dtUrl']); ?>" download 
                                           class="text-success hover:underline mr-3">下载</a>
                                        
                                        <?php if (hasPermission($doc['adminId'])): ?>
                                            <!-- 编辑按钮 -->
                                            <button 
                                                class="edit-btn text-warning hover:underline mr-3"
                                                data-doc-id="<?php echo $doc['id']; ?>"
                                                data-doc-name="<?php echo htmlspecialchars($doc['documentName']); ?>"
                                                data-doc-desc="<?php echo htmlspecialchars($doc['describe'] ?: ''); ?>"
                                                data-doc-remark="<?php echo htmlspecialchars($doc['remark'] ?: ''); ?>"
                                                data-doc-url="<?php echo htmlspecialchars($doc['dtUrl']); ?>"
                                            >
                                                编辑
                                            </button>
                                            
                                            <!-- 删除按钮 -->
                                            <button 
                                                class="delete-btn text-danger hover:underline"
                                                data-doc-id="<?php echo $doc['id']; ?>"
                                                data-doc-name="<?php echo htmlspecialchars($doc['documentName']); ?>"
                                            >
                                                删除
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        
        <!-- 上传图标按钮 -->
        <div class="upload-icon-container">
            <div id="uploadIcon" class="upload-icon">
                <i class="fa fa-plus text-xl"></i>
            </div>
        </div>
    </main>

    <!-- 上传新文档弹窗 -->
    <div id="uploadModal" class="modal-backdrop">
        <div class="modal">
            <div class="p-5 border-b flex justify-between items-center">
                <h3 class="text-lg font-semibold">上传新文档</h3>
                <button id="closeUploadModal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            <form method="post" enctype="multipart/form-data" class="p-5 space-y-4">
                <div>
                    <label class="block text-sm font-medium mb-1">文档名称 <span class="text-danger">*</span></label>
                    <input type="text" name="documentName" required
                           class="w-full px-3 py-2 border border-gray-300 rounded">
                </div>
                <div>
                    <label class="block text-sm font-medium mb-1">文档描述</label>
                    <input type="text" name="describe" 
                           class="w-full px-3 py-2 border border-gray-300 rounded">
                </div>
                <div>
                    <label class="block text-sm font-medium mb-1">文档文件 <span class="text-danger">*</span></label>
                    <!-- 允许所有Office格式及常见文件类型 -->
                    <input type="file" name="documentFile" 
                           accept=".doc,.docx,.xls,.xlsx,.ppt,.pptx,.pdf,.txt,.zip,.rar,.jpg,.jpeg,.png,.gif" 
                           required
                           class="w-full px-3 py-2 border border-gray-300 rounded">
                    <div class="text-xs text-gray-500 mt-1">
                        支持格式：Word(.doc/.docx)、Excel(.xls/.xlsx)、PowerPoint(.ppt/.pptx)、PDF、图片、压缩包等
                    </div>
                </div>
                <div>
                    <label class="block text-sm font-medium mb-1">备注</label>
                    <textarea name="remark" rows="3" 
                              class="w-full px-3 py-2 border border-gray-300 rounded"></textarea>
                </div>
                <div class="flex justify-end space-x-3 pt-3 border-t">
                    <button type="button" id="cancelUpload" class="btn btn-secondary">取消</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fa fa-upload mr-1"></i>上传
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- 编辑弹窗 -->
    <div id="editModal" class="modal-backdrop">
        <div class="modal">
            <div class="p-5 border-b flex justify-between items-center">
                <h3 class="text-lg font-semibold">编辑文档</h3>
                <button id="closeEditModal" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            <form id="editForm" method="post" enctype="multipart/form-data" class="p-5 space-y-4">
                <input type="hidden" name="id" id="editDocId">
                
                <div>
                    <label class="block text-sm font-medium mb-1">文档名称 <span class="text-danger">*</span></label>
                    <input type="text" name="documentName" id="editDocName" required
                           class="w-full px-3 py-2 border border-gray-300 rounded">
                </div>
                
                <div>
                    <label class="block text-sm font-medium mb-1">文档描述</label>
                    <input type="text" name="describe" id="editDocDesc" 
                           class="w-full px-3 py-2 border border-gray-300 rounded">
                </div>
                
                <div>
                    <label class="block text-sm font-medium mb-1">替换文档</label>
                    <input type="file" name="documentFile" 
                           accept=".doc,.docx,.xls,.xlsx,.ppt,.pptx,.pdf,.txt,.zip,.rar,.jpg,.jpeg,.png,.gif"
                           class="w-full px-3 py-2 border border-gray-300 rounded">
                    <div class="text-xs text-gray-500 mt-1">
                        支持格式：Word(.doc/.docx)、Excel(.xls/.xlsx)、PowerPoint(.ppt/.pptx)、PDF、图片、压缩包等
                    </div>
                    <div class="text-sm text-gray-500 mt-1">
                        当前文档：<a id="editCurrentDoc" href="" target="_blank"></a>
                    </div>
                </div>
                
                <div>
                    <label class="block text-sm font-medium mb-1">备注</label>
                    <textarea name="remark" id="editDocRemark" rows="3" 
                              class="w-full px-3 py-2 border border-gray-300 rounded"></textarea>
                </div>
                
                <div class="flex justify-end space-x-3 pt-3 border-t">
                    <button type="button" id="cancelEdit" class="btn btn-secondary">取消</button>
                    <button type="submit" name="submit_edit" class="btn btn-primary">保存修改</button>
                </div>
            </form>
        </div>
    </div>

    <!-- 删除确认弹窗 -->
    <div id="deleteModal" class="modal-backdrop">
        <div class="modal delete-modal">
            <div class="p-5 border-b">
                <h3 class="text-lg font-semibold text-danger">确认删除</h3>
            </div>
            <div class="p-5">
                <p class="mb-4">您确定要删除文档 <span id="deleteDocName" class="font-medium"></span> 吗？</p>
                <p class="text-sm text-gray-500">删除后将无法恢复，请谨慎操作！</p>
                <input type="hidden" id="deleteDocId">
            </div>
            <div class="p-4 border-t flex justify-end space-x-3">
                <button id="cancelDelete" class="btn btn-secondary">取消</button>
                <button id="confirmDelete" class="btn btn-danger">确认删除</button>
            </div>
        </div>
    </div>

    <footer class="bg-white border-t fixed bottom-0 left-0 right-0 py-3">
        <div class="container mx-auto px-4 text-center text-sm text-gray-500">
            <?php include '../public/copyright.php'; ?>
        </div>
    </footer>

    <!-- JavaScript -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // 上传弹窗相关
            const uploadModal = document.getElementById('uploadModal');
            const uploadIcon = document.getElementById('uploadIcon');
            const closeUploadModalBtn = document.getElementById('closeUploadModal');
            const cancelUploadBtn = document.getElementById('cancelUpload');
            
            // 打开上传弹窗
            uploadIcon.addEventListener('click', function() {
                uploadModal.style.display = 'flex';
                document.body.style.overflow = 'hidden';
            });
            
            // 关闭上传弹窗
            [closeUploadModalBtn, cancelUploadBtn].forEach(btn => {
                btn.addEventListener('click', () => {
                    uploadModal.style.display = 'none';
                    document.body.style.overflow = '';
                });
            });
            
            // 点击上传弹窗背景关闭
            uploadModal.addEventListener('click', e => {
                if (e.target === uploadModal) {
                    uploadModal.style.display = 'none';
                    document.body.style.overflow = '';
                }
            });

            // 编辑弹窗相关
            const editModal = document.getElementById('editModal');
            const closeEditModalBtn = document.getElementById('closeEditModal');
            const cancelEditBtn = document.getElementById('cancelEdit');
            
            // 打开编辑弹窗
            document.querySelectorAll('.edit-btn').forEach(button => {
                button.addEventListener('click', function() {
                    const docId = this.getAttribute('data-doc-id');
                    const docName = this.getAttribute('data-doc-name');
                    const docDesc = this.getAttribute('data-doc-desc');
                    const docRemark = this.getAttribute('data-doc-remark');
                    const docUrl = this.getAttribute('data-doc-url');
                    
                    document.getElementById('editDocId').value = docId;
                    document.getElementById('editDocName').value = docName;
                    document.getElementById('editDocDesc').value = docDesc;
                    document.getElementById('editDocRemark').value = docRemark;
                    
                    const currentDocLink = document.getElementById('editCurrentDoc');
                    currentDocLink.href = `../document_tools/${docUrl}`;
                    currentDocLink.textContent = docUrl;
                    
                    editModal.style.display = 'flex';
                    document.body.style.overflow = 'hidden';
                });
            });
            
            // 关闭编辑弹窗
            [closeEditModalBtn, cancelEditBtn].forEach(btn => {
                btn.addEventListener('click', () => {
                    editModal.style.display = 'none';
                    document.body.style.overflow = '';
                });
            });
            
            // 点击编辑弹窗背景关闭
            editModal.addEventListener('click', e => {
                if (e.target === editModal) {
                    editModal.style.display = 'none';
                    document.body.style.overflow = '';
                }
            });

            // 删除弹窗相关
            const deleteModal = document.getElementById('deleteModal');
            const cancelDeleteBtn = document.getElementById('cancelDelete');
            const confirmDeleteBtn = document.getElementById('confirmDelete');
            const deleteDocIdInput = document.getElementById('deleteDocId');
            const deleteDocNameSpan = document.getElementById('deleteDocName');
            
            // 打开删除弹窗
            document.querySelectorAll('.delete-btn').forEach(button => {
                button.addEventListener('click', function() {
                    const docId = this.getAttribute('data-doc-id');
                    const docName = this.getAttribute('data-doc-name');
                    
                    deleteDocIdInput.value = docId;
                    deleteDocNameSpan.textContent = docName;
                    deleteModal.style.display = 'flex';
                    document.body.style.overflow = 'hidden';
                });
            });
            
            // 关闭删除弹窗
            cancelDeleteBtn.addEventListener('click', () => {
                deleteModal.style.display = 'none';
                document.body.style.overflow = '';
            });
            
            // 点击删除弹窗背景关闭
            deleteModal.addEventListener('click', e => {
                if (e.target === deleteModal) {
                    deleteModal.style.display = 'none';
                    document.body.style.overflow = '';
                }
            });
            
            // 确认删除
            confirmDeleteBtn.addEventListener('click', () => {
                const docId = deleteDocIdInput.value;
                if (docId) {
                    window.location.href = `document_tools.php?action=delete&id=${docId}`;
                }
            });
        });
    </script>
</body>
</html>