<?php
session_start();

// 权限验证-是否已经登录,如果没有登录去登录页面登录 
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

//获取管理员的信息（登录的时候会将管理员信息写入$_SESSION['admin_info']中）
$admin_info = $_SESSION['admin_info'];
//echo "管理员的级别是：".$admin_info['adminType'];

//判断管理员是否是1级管理员
if ($admin_info['adminType'] != 1) {
	//非1级管理员登录此页面，则直接退到logout.php并销毁session
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}
// 引入数据库连接文件（使用mysqli连接）
include '../db_connection.php';

// 处理AJAX请求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $response = ['success' => false, 'message' => ''];
    $action = $_POST['action'];
    
    try {
        switch ($action) {
            // 添加训练方式
            case 'add':
                $trainingName = trim($_POST['trainingName'] ?? '');
                $remark = trim($_POST['remark'] ?? '');
                
                // 验证参数
                if (empty($trainingName)) {
                    throw new Exception("训练名称不能为空");
                }
                
                if (strlen($trainingName) > 32) {
                    throw new Exception("训练名称不能超过32个字符");
                }
                
                // 检查名称唯一性
                $stmt = $conn->prepare("SELECT id FROM training_style WHERE trainingName = ? LIMIT 1");
                $stmt->bind_param("s", $trainingName);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows > 0) {
                    throw new Exception("该训练方式名称已存在");
                }
                $stmt->close();
                
                // 插入数据
                $stmt = $conn->prepare("INSERT INTO training_style (trainingName, remark) VALUES (?, ?)");
                $stmt->bind_param("ss", $trainingName, $remark);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "训练方式添加成功";
                } else {
                    throw new Exception("添加失败: " . $stmt->error);
                }
                $stmt->close();
                break;
            
            // 编辑训练方式
            case 'update':
                $id = intval($_POST['id']);
                $trainingName = trim($_POST['trainingName'] ?? '');
                $remark = trim($_POST['remark'] ?? '');
                
                // 验证参数
                if ($id <= 0 || empty($trainingName)) {
                    throw new Exception("无效的参数或训练名称不能为空");
                }
                
                if (strlen($trainingName) > 32) {
                    throw new Exception("训练名称不能超过32个字符");
                }
                
                // 检查名称唯一性（排除当前记录）
                $stmt = $conn->prepare("SELECT id FROM training_style WHERE trainingName = ? AND id != ? LIMIT 1");
                $stmt->bind_param("si", $trainingName, $id);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows > 0) {
                    throw new Exception("该训练方式名称已存在");
                }
                $stmt->close();
                
                // 检查记录是否存在
                $stmt = $conn->prepare("SELECT id FROM training_style WHERE id = ? LIMIT 1");
                $stmt->bind_param("i", $id);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows <= 0) {
                    throw new Exception("找不到指定的训练方式");
                }
                $stmt->close();
                
                // 更新数据
                $stmt = $conn->prepare("UPDATE training_style SET trainingName = ?, remark = ? WHERE id = ?");
                $stmt->bind_param("ssi", $trainingName, $remark, $id);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "训练方式更新成功";
                } else {
                    throw new Exception("更新失败: " . $stmt->error);
                }
                $stmt->close();
                break;
            
            // 删除训练方式
            case 'delete':
                $id = intval($_POST['id']);
                
                if ($id <= 0) {
                    throw new Exception("无效的训练方式ID");
                }
                
                // 检查记录是否存在
                $stmt = $conn->prepare("SELECT trainingName FROM training_style WHERE id = ? LIMIT 1");
                $stmt->bind_param("i", $id);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows <= 0) {
                    throw new Exception("找不到指定的训练方式");
                }
                $stmt->close();
                
                // 执行删除
                $stmt = $conn->prepare("DELETE FROM training_style WHERE id = ?");
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "训练方式删除成功";
                } else {
                    throw new Exception("删除失败: " . $stmt->error);
                }
                $stmt->close();
                break;
            
            default:
                throw new Exception("无效的操作类型");
        }
    } catch (Exception $e) {
        $response['message'] = $e->getMessage();
    }
    
    $conn->close();
    echo json_encode($response);
    exit;
}

// 加载训练方式列表
$trainingStyles = [];
$error = '';

try {
    $result = $conn->query("SELECT * FROM training_style ORDER BY id ASC");
    if ($result) {
        $trainingStyles = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();
    } else {
        $error = "获取训练方式列表失败: " . $conn->error;
    }
} catch (Exception $e) {
    $error = $e->getMessage();
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>训练方式管理</title>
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
            /* 弹窗样式 */
            .modal-backdrop {
                z-index: 9998 !important;
                position: absolute !important;
                inset: 0 !important;
                background-color: rgba(0, 0, 0, 0.5) !important;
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
                max-width: 425px !important;
            }
            /* 按钮样式 */
            .btn {
                @apply px-4 py-2 rounded transition-colors font-medium transition-base;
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
        }
    </style>
</head>
<body class="bg-gray-50 font-sans">
    <div class="min-h-screen flex flex-col">
        <!-- 顶部导航 -->
        <header class="bg-white shadow-sm">
            <div class="container mx-auto px-4 py-4 flex justify-between items-center">
                <div class="flex items-center">
                    <!-- 返回控制台链接 -->
                    <a href="admin1_dashboard.php" class="text-neutral hover:text-primary mr-6 transition-base">
                        <i class="fa fa-angle-left mr-1"></i> 返回控制台
                    </a>
                    <h1 class="text-2xl font-bold text-primary flex items-center">
                        <i class="fa fa-graduation-cap mr-2"></i>训练方式管理
                    </h1>
                </div>
                <div class="flex items-center text-neutral">
                    <span class="mr-2"><i class="fa fa-user-circle"></i> 
                        <?php echo htmlspecialchars($admin_info['adminName'] ?? '管理员'); ?>
                    </span>
                    <span class="text-xs bg-primary/10 text-primary px-2 py-1 rounded">1级管理员</span>
                    <a href="../logout.php" class="ml-4 hover:text-primary transition-base">
                        <i class="fa fa-sign-out"></i> 退出
                    </a>
                </div>
            </div>
        </header>

        <!-- 主要内容 -->
        <main class="flex-grow container mx-auto px-4 py-6">
            <div class="bg-white rounded-lg shadow-md p-6 mb-6">
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-xl font-semibold">训练方式列表</h2>
                    <button id="addTrainingBtn" class="btn btn-primary flex items-center">
                        <i class="fa fa-plus mr-2"></i> 添加训练方式
                    </button>
                </div>

                <!-- 错误提示 -->
                <?php if ($error): ?>
                    <div class="bg-danger/10 border border-danger/20 text-danger px-4 py-3 rounded mb-4 flex items-center">
                        <i class="fa fa-exclamation-circle mr-2"></i>
                        <span><?php echo $error; ?></span>
                    </div>
                <?php endif; ?>

                <!-- 训练方式表格 -->
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">ID</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">训练方式名称</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">备注</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">操作</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php if (empty($trainingStyles)): ?>
                                <tr>
                                    <td colspan="4" class="px-6 py-10 text-center text-neutral">
                                        <div class="flex flex-col items-center">
                                            <i class="fa fa-graduation-cap text-4xl mb-2"></i>
                                            <p>暂无训练方式数据</p>
                                            <p class="text-sm mt-2">点击"添加训练方式"按钮创建新的训练方式</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($trainingStyles as $style): ?>
                                    <tr class="hover:bg-gray-50 transition-base">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                            <?php echo isset($style['id']) ? $style['id'] : 'N/A'; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                            <?php echo isset($style['trainingName']) ? htmlspecialchars($style['trainingName']) : 'N/A'; ?>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-neutral">
                                            <?php echo isset($style['remark']) && $style['remark'] ? htmlspecialchars($style['remark']) : '-'; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <?php if (isset($style['id'], $style['trainingName'])): ?>
                                                <button class="edit-style-btn text-primary hover:text-primary/80 mr-4 transition-base"
                                                        data-id="<?php echo $style['id']; ?>"
                                                        data-name="<?php echo htmlspecialchars($style['trainingName']); ?>"
                                                        data-remark="<?php echo isset($style['remark']) ? htmlspecialchars($style['remark']) : ''; ?>">
                                                    <i class="fa fa-pencil"></i> 编辑
                                                </button>
                                                <button class="delete-style-btn text-danger hover:text-danger/80 transition-base"
                                                        data-id="<?php echo $style['id']; ?>"
                                                        data-name="<?php echo htmlspecialchars($style['trainingName']); ?>">
                                                    <i class="fa fa-trash"></i> 删除
                                                </button>
                                            <?php else: ?>
                                                <span class="text-gray-400">数据不完整</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>

        <!-- 页脚 -->
        <footer class="bg-white border-t border-gray-200 py-4">
            <div class="container mx-auto px-4 text-center text-neutral text-sm">
               	<?php include '../public/copyright.php'; ?>
            </div>
        </footer>
    </div>

    <!-- 添加/编辑训练方式弹窗 -->
    <div id="trainingModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="modal-backdrop"></div>
        <div id="modalContent" class="bg-white rounded-lg shadow-xl modal-content transform transition-base scale-95 opacity-0">
            <div class="p-6">
                <div class="flex justify-between items-center mb-4">
                    <h3 id="modalTitle" class="text-lg font-semibold">添加训练方式</h3>
                    <button id="closeModal" class="text-neutral hover:text-gray-800 transition-base">
                        <i class="fa fa-times text-xl"></i>
                    </button>
                </div>

                <form id="trainingForm">
                    <input type="hidden" id="styleId">
                    
                    <div class="mb-4">
                        <label for="trainingName" class="block text-sm font-medium text-gray-700 mb-1">
                            训练方式名称 <span class="text-danger">*</span>
                        </label>
                        <input type="text" id="trainingName" name="trainingName" maxlength="32"
                               class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                               placeholder="例如：基础训练（小步）、提升训练（精准学）等" required>
                        <p class="text-xs text-neutral mt-1">名称不能超过32个字符，且不能重复</p>
                    </div>
                    
                    <div class="mb-6">
                        <label for="styleRemark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                        <textarea id="styleRemark" name="styleRemark" rows="3" maxlength="128"
                                  class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                  placeholder="请输入备注信息（可选）"></textarea>
                        <p class="text-xs text-neutral mt-1">备注不能超过128个字符</p>
                    </div>
                    
                    <div class="flex justify-end space-x-3">
                        <button type="button" id="cancelModal" class="btn btn-secondary">
                            取消
                        </button>
                        <button type="submit" class="btn btn-primary">
                            保存
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- 删除确认弹窗 -->
    <div id="deleteModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="modal-backdrop"></div>
        <div id="deleteModalContent" class="bg-white rounded-lg shadow-xl modal-content p-6 transform transition-base scale-95 opacity-0">
            <div class="text-center mb-4">
                <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-danger/10 text-danger mb-4">
                    <i class="fa fa-exclamation-triangle text-3xl"></i>
                </div>
                <h3 class="text-lg font-semibold mb-2">确认删除</h3>
                <p id="deleteMsg" class="text-neutral">您确定要删除该训练方式吗？</p>
            </div>
            
            <div class="flex justify-center space-x-3">
                <button id="cancelDelete" class="btn btn-secondary">
                    取消
                </button>
                <button id="confirmDelete" class="btn btn-danger">
                    确认删除
                </button>
            </div>
        </div>
    </div>

    <!-- 提示消息框 -->
    <div id="toast" class="fixed top-4 right-4 px-6 py-3 rounded-md shadow-lg transform transition-base translate-x-full opacity-0 z-50 flex items-center">
        <i id="toastIcon" class="mr-2 text-xl"></i>
        <span id="toastText"></span>
    </div>

    <script>
        // 缓存DOM元素
        const dom = {
            addBtn: document.getElementById('addTrainingBtn'),
            trainingModal: document.getElementById('trainingModal'),
            modalContent: document.getElementById('modalContent'),
            closeModal: document.getElementById('closeModal'),
            cancelModal: document.getElementById('cancelModal'),
            trainingForm: document.getElementById('trainingForm'),
            modalTitle: document.getElementById('modalTitle'),
            styleId: document.getElementById('styleId'),
            trainingName: document.getElementById('trainingName'),
            styleRemark: document.getElementById('styleRemark'),
            deleteModal: document.getElementById('deleteModal'),
            deleteModalContent: document.getElementById('deleteModalContent'),
            cancelDelete: document.getElementById('cancelDelete'),
            confirmDelete: document.getElementById('confirmDelete'),
            deleteMsg: document.getElementById('deleteMsg'),
            toast: document.getElementById('toast'),
            toastIcon: document.getElementById('toastIcon'),

            toastText: document.getElementById('toastText')
        };
        
        let currentDeleteId = null;
        
        /**
         * 显示弹窗
         */
        function showModal(modal, content) {
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            document.body.classList.add('overflow-hidden');
            requestAnimationFrame(() => {
                content.classList.remove('scale-95', 'opacity-0');
                content.classList.add('scale-100', 'opacity-100');
            });
        }
        
        /**
         * 隐藏弹窗
         */
        function hideModal(modal, content) {
            content.classList.remove('scale-100', 'opacity-100');
            content.classList.add('scale-95', 'opacity-0');
            document.body.classList.remove('overflow-hidden');
            setTimeout(() => {
                modal.classList.add('hidden');
                modal.classList.remove('flex');
            }, 300);
        }
        
        // 显示提示框
        function showToast(message, isSuccess = true) {
            dom.toastText.textContent = message;
            dom.toastIcon.className = isSuccess 
                ? 'fa fa-check-circle mr-2 text-xl text-success' 
                : 'fa fa-times-circle mr-2 text-xl text-danger';
                
            dom.toast.className = `fixed top-4 right-4 px-6 py-3 rounded-md shadow-lg transform transition-base z-50 flex items-center ${
                isSuccess ? 'bg-success/10 text-success' : 'bg-danger/10 text-danger'
            }`;
            
            requestAnimationFrame(() => {
                dom.toast.classList.remove('translate-x-full', 'opacity-0');
            });
            
            setTimeout(() => {
                dom.toast.classList.add('translate-x-full', 'opacity-0');
            }, 3000);
        }
        
        // 1. 打开添加弹窗
        dom.addBtn.addEventListener('click', () => {
            dom.modalTitle.textContent = '添加训练方式';
            dom.trainingForm.reset();
            dom.styleId.value = '';
            showModal(dom.trainingModal, dom.modalContent);
        });
        
        // 2. 关闭添加/编辑弹窗
        dom.closeModal.addEventListener('click', () => {
            hideModal(dom.trainingModal, dom.modalContent);
        });
        dom.cancelModal.addEventListener('click', () => {
            hideModal(dom.trainingModal, dom.modalContent);
        });
        
        // 3. 打开编辑弹窗
        document.addEventListener('click', (e) => {
            if (e.target.closest('.edit-style-btn')) {
                const btn = e.target.closest('.edit-style-btn');
                dom.styleId.value = btn.getAttribute('data-id');
                dom.trainingName.value = btn.getAttribute('data-name');
                dom.styleRemark.value = btn.getAttribute('data-remark');
                dom.modalTitle.textContent = '编辑训练方式';
                showModal(dom.trainingModal, dom.modalContent);
            }
        });
        
        // 4. 打开删除确认弹窗
        document.addEventListener('click', (e) => {
            if (e.target.closest('.delete-style-btn')) {
                const btn = e.target.closest('.delete-style-btn');
                currentDeleteId = btn.getAttribute('data-id');
                dom.deleteMsg.textContent = `您确定要删除「${btn.getAttribute('data-name')}」这个训练方式吗？`;
                showModal(dom.deleteModal, dom.deleteModalContent);
            }
        });
        
        // 5. 关闭删除确认弹窗
        dom.cancelDelete.addEventListener('click', () => {
            hideModal(dom.deleteModal, dom.deleteModalContent);
            currentDeleteId = null;
        });
        
        // 6. 确认删除
        dom.confirmDelete.addEventListener('click', () => {
            if (currentDeleteId) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('id', currentDeleteId);
                
                fetch('training_style.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    hideModal(dom.deleteModal, dom.deleteModalContent);
                    showToast(data.message, data.success);
                    
                    if (data.success) {
                        setTimeout(() => window.location.reload(), 1000);
                    }
                    currentDeleteId = null;
                })
                .catch(error => {
                    console.error('删除失败:', error);
                    showToast('删除失败，请重试', false);
                    currentDeleteId = null;
                });
            }
        });
        
        // 7. 表单提交（添加/编辑）
        dom.trainingForm.addEventListener('submit', (e) => {
            e.preventDefault();
            
            const id = dom.styleId.value;
            const trainingName = dom.trainingName.value.trim();
            const remark = dom.styleRemark.value.trim();
            
            // 验证
            if (!trainingName) {
                showToast('训练方式名称不能为空', false);
                return;
            }
            
            if (trainingName.length > 32) {
                showToast('训练方式名称不能超过32个字符', false);
                return;
            }
            
            const formData = new FormData();
            formData.append('action', id ? 'update' : 'add');
            formData.append('trainingName', trainingName);
            formData.append('remark', remark);
            
            if (id) formData.append('id', id);
            
            fetch('training_style.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    hideModal(dom.trainingModal, dom.modalContent);
                    showToast(data.message);
                    setTimeout(() => window.location.reload(), 1000);
                } else {
                    showToast(data.message, false);
                }
            })
            .catch(error => {
                console.error('操作失败:', error);
                showToast('操作失败，请重试', false);
            });
        });
        
        // 8. ESC键关闭弹窗
        document.addEventListener('keydown', (e) => {
            if (e.keyCode === 27) {
                if (!dom.trainingModal.classList.contains('hidden')) {
                    hideModal(dom.trainingModal, dom.modalContent);
                }
                else if (!dom.deleteModal.classList.contains('hidden')) {
                    hideModal(dom.deleteModal, dom.deleteModalContent);
                    currentDeleteId = null;
                }
            }
        });
    </script>

</body>
</html>
    