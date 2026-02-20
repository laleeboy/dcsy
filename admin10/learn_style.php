<?php
/*伴学师学习园地地学习类型管理*/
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

// 权限验证-仅允许10级管理员访问
if ($currentAdminType != 10) {
    die("错误：仅10级管理员可访问此页面<a href='../admin{$currentAdminType}/admin{$currentAdminType}_dashboard.php'>返回控制台</a>");
}

// 引入数据库连接
include '../db_connection.php';

// 初始化提示信息
$error = '';
$message = '';

/**
 * 验证记录是否属于本校区
 */
function isSameCampus($conn, $recordId, $currentCampusId) {
    $sql = "SELECT campusId FROM learn_style WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $recordId);
    $stmt->execute();
    $result = $stmt->get_result();
    $record = $result->fetch_assoc();
    $stmt->close();
    
    return $record && $record['campusId'] == $currentCampusId;
}

/**
 * 检查学习类型是否已存在（同校区内唯一）
 */
function learnTypeExists($conn, $learnType, $currentCampusId, $excludeId = 0) {
    $sql = "SELECT id FROM learn_style WHERE learnType = ? AND campusId = ?";
    if ($excludeId > 0) {
        $sql .= " AND id != ?"; // 编辑时排除自身
    }
    $stmt = $conn->prepare($sql);
    if ($excludeId > 0) {
        $stmt->bind_param("sii", $learnType, $currentCampusId, $excludeId);
    } else {
        $stmt->bind_param("si", $learnType, $currentCampusId);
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
        // 验证记录归属本校区
        if (!isSameCampus($conn, $id, $currentCampusId)) {
            $error = "无权删除该记录（仅允许操作本校区数据）";
        } else {
            // 执行删除
            $sql = "DELETE FROM learn_style WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            if ($stmt->execute()) {
                $message = "学习类型已成功删除";
            } else {
                $error = "删除失败：" . $conn->error;
            }
            $stmt->close();
        }
    }
}

// 处理表单提交（新增/编辑）
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $learnType = trim($_POST['learnType'] ?? '');
    $remark = trim($_POST['remark'] ?? '');
    $id = intval($_POST['id'] ?? 0);

    // 基础验证
    if (empty($learnType)) {
        $error = "学习类型名称不能为空";
    } elseif (strlen($learnType) > 32) {
        $error = "学习类型名称不能超过32个字符";
    } else {
        // 检查同校区内学习类型唯一性
        if (learnTypeExists($conn, $learnType, $currentCampusId, $id)) {
            $error = "该学习类型已存在，请更换名称";
        } else {
            try {
                if ($id > 0) {
                    // 编辑操作：验证记录归属
                    if (!isSameCampus($conn, $id, $currentCampusId)) {
                        throw new Exception("无权编辑该记录（仅允许操作本校区数据）");
                    }

                    // 更新记录
                    $sql = "UPDATE learn_style SET 
                            learnType = ?, 
                            remark = ? 
                            WHERE id = ?";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("ssi", $learnType, $remark, $id);
                    if (!$stmt->execute()) {
                        throw new Exception("更新失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "学习类型已成功更新";

                } else {
                    // 新增操作：自动填充当前校区ID
                    $sql = "INSERT INTO learn_style 
                            (learnType, campusId, remark) 
                            VALUES (?, ?, ?)";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("sis", $learnType, $currentCampusId, $remark);
                    if (!$stmt->execute()) {
                        throw new Exception("添加失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "学习类型已成功添加";
                    // 清空表单
                    $learnType = $remark = '';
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
        // 验证记录归属
        if (!isSameCampus($conn, $id, $currentCampusId)) {
            $error = "无权编辑该记录（仅允许操作本校区数据）";
        } else {
            $sql = "SELECT * FROM learn_style WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows == 1) {
                $editRecord = $result->fetch_assoc();
            } else {
                $error = "学习类型记录不存在";
            }
            $stmt->close();
        }
    } else {
        $error = "无效的记录ID";
    }
}

// 获取本校区学习类型列表
$learnStyles = [];
$sql = "SELECT * FROM learn_style WHERE campusId = ? ORDER BY learnType";
$stmt = $conn->prepare($sql);
if ($stmt) {
    $stmt->bind_param("i", $currentCampusId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $learnStyles[] = $row;
    }
    $stmt->close();
} else {
    $error = "获取学习类型列表失败：" . $conn->error;
}

// 关闭数据库连接
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>学习类型管理</title>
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
                @apply bg-white rounded-lg shadow-lg w-full max-w-md;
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
                    <a href="../admin10/admin10_dashboard.php" 
                       class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-arrow-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-book text-primary text-2xl"></i>
                    <span class="text-xl font-bold">学习类型管理</span>
                    <span class="text-sm text-gray-500 bg-gray-100 px-2 py-1 rounded">
                        <?php echo htmlspecialchars($admin_info['adminName']); ?>（10级管理员）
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
        
        <!-- 学习类型录入表单 -->
        <div class="card">
            <h2 class="text-lg font-semibold mb-4 flex items-center">
                <i class="fa fa-plus-circle text-primary mr-2"></i>添加学习类型
            </h2>
            
            <form method="post" class="space-y-4">
                <div>
                    <label for="learnType" class="block text-sm font-medium text-gray-700 mb-1">
                        学习类型名称 <span class="text-danger">*</span>
                    </label>
                    <input type="text" id="learnType" name="learnType" 
                           value="<?php echo htmlspecialchars($learnType ?? ($editRecord['learnType'] ?? '')); ?>"
                           placeholder="例如：如何带娃、如何管理、如何销售"
                           maxlength="32"
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"
                           required>
                    <p class="text-xs text-gray-500 mt-1">最多32个字符，同校区内不可重复</p>
                </div>
                
                <div>
                    <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">
                        备注信息
                    </label>
                    <textarea id="remark" name="remark" rows="2"
                              placeholder="可选：补充学习类型说明"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"><?php echo htmlspecialchars($remark ?? ($editRecord['remark'] ?? '')); ?></textarea>
                </div>
                
                <div class="flex justify-end">
                    <button type="submit" class="btn btn-primary">
                        <i class="fa fa-save mr-1"></i>保存学习类型
                    </button>
                </div>
            </form>
        </div>
        
        <!-- 学习类型列表 -->
        <div class="card">
            <h2 class="text-lg font-semibold mb-4 flex items-center">
                <i class="fa fa-list text-primary mr-2"></i>学习类型列表
            </h2>
            
            <?php if (empty($learnStyles)): ?>
                <div class="text-center py-8 text-gray-500">
                    <i class="fa fa-folder-open-o text-4xl mb-3"></i>
                    <p>暂无学习类型数据</p>
                </div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">ID</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">学习类型名称</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">备注</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php foreach ($learnStyles as $style): ?>
                                <tr>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-500"><?php echo $style['id']; ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm font-medium text-gray-900"><?php echo htmlspecialchars($style['learnType']); ?></div>
                                    </td>
                                    <td class="px-6 py-4">
                                        <div class="text-sm text-gray-500"><?php echo htmlspecialchars($style['remark'] ?: '无'); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                        <button 
                                            class="edit-btn text-warning hover:text-warning/80 mr-3"
                                            data-id="<?php echo $style['id']; ?>"
                                            data-learntype="<?php echo htmlspecialchars($style['learnType']); ?>"
                                            data-remark="<?php echo htmlspecialchars($style['remark']); ?>"
                                        >
                                            <i class="fa fa-edit mr-1"></i>编辑
                                        </button>
                                        <button 
                                            class="delete-btn text-danger hover:text-danger/80"
                                            data-id="<?php echo $style['id']; ?>"
                                            data-learntype="<?php echo htmlspecialchars($style['learnType']); ?>"
                                        >
                                            <i class="fa fa-trash mr-1"></i>删除
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </main>

    <!-- 编辑弹窗 -->
    <div id="editModal" class="modal-backdrop">
        <div class="modal">
            <div class="modal-header px-6 py-4 border-b border-gray-200 flex justify-between items-center">
                <h3 class="text-lg font-semibold">编辑学习类型</h3>
                <button onclick="closeEditModal()" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            <div class="modal-body p-6">
                <form id="editForm" method="post" class="space-y-4">
                    <input type="hidden" name="id" id="editId">
                    
                    <div>
                        <label for="editLearnType" class="block text-sm font-medium text-gray-700 mb-1">
                            学习类型名称 <span class="text-danger">*</span>
                        </label>
                        <input type="text" id="editLearnType" name="learnType" 
                               maxlength="32"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"
                               required>
                    </div>
                    
                    <div>
                        <label for="editRemark" class="block text-sm font-medium text-gray-700 mb-1">
                            备注信息
                        </label>
                        <textarea id="editRemark" name="remark" rows="2"
                                  class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"></textarea>
                    </div>
                </form>
            </div>
            <div class="modal-footer px-6 py-4 border-t border-gray-200 flex justify-end gap-3">
                <button onclick="closeEditModal()" class="btn btn-secondary">
                    <i class="fa fa-times mr-1"></i>取消
                </button>
                <button onclick="document.getElementById('editForm').submit()" class="btn btn-primary">
                    <i class="fa fa-save mr-1"></i>更新学习类型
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
                <p class="mb-4">您确定要删除学习类型 <span id="deleteLearnTypeName" class="font-medium"></span> 吗？</p>
                <p class="text-sm text-gray-500">删除后将无法恢复，请谨慎操作！</p>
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
            // 编辑弹窗元素
            const editModal = document.getElementById('editModal');
            
            // 打开编辑弹窗
            document.querySelectorAll('.edit-btn').forEach(button => {
                button.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const learnType = this.getAttribute('data-learntype');
                    const remark = this.getAttribute('data-remark');
                    
                    // 填充表单数据
                    document.getElementById('editId').value = id;
                    document.getElementById('editLearnType').value = learnType;
                    document.getElementById('editRemark').value = remark;
                    
                    // 显示弹窗
                    editModal.style.display = 'flex';
                    document.body.style.overflow = 'hidden';
                });
            });
            
            // 关闭编辑弹窗
            window.closeEditModal = function() {
                editModal.style.display = 'none';
                document.body.style.overflow = '';
            }
            
            // 点击编辑弹窗背景关闭
            editModal.addEventListener('click', function(e) {
                if (e.target === editModal) {
                    closeEditModal();
                }
            });
            
            // 删除弹窗元素
            const deleteModal = document.getElementById('deleteModal');
            const deleteIdInput = document.getElementById('deleteId');
            const deleteLearnTypeName = document.getElementById('deleteLearnTypeName');
            
            // 打开删除弹窗
            document.querySelectorAll('.delete-btn').forEach(button => {
                button.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const learnType = this.getAttribute('data-learntype');
                    
                    deleteIdInput.value = id;
                    deleteLearnTypeName.textContent = learnType;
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
                const id = deleteIdInput.value;
                if (id) {
                    window.location.href = `learn_style.php?action=delete&id=${id}`;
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