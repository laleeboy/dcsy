<?php
session_start();

// 权限验证-是否已经登录
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../logout.php");
    exit();
}

// 获取管理员信息
$admin_info = $_SESSION['admin_info'];

// 判断是否为1级管理员
if ($admin_info['adminType'] != 1) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}

// 优先处理AJAX请求（减少数据库连接时间）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    include '../db_connection.php';
    $response = ['success' => false, 'message' => ''];
    $action = $_POST['action'];
    
    try {
        switch ($action) {
            // 添加年级
            case 'add':
                $gradeName = trim($_POST['gradeName']);
                $remark = trim($_POST['remark'] ?? '');
                
                if (empty($gradeName)) {
                    throw new Exception("年级名称不能为空");
                }
                
                // 检查名称唯一性
                $stmt = $conn->prepare("SELECT id FROM grade_info WHERE gradeName = ? LIMIT 1");
                $stmt->bind_param("s", $gradeName);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows > 0) {
                    throw new Exception("该年级名称已存在");
                }
                $stmt->close();
                
                // 插入数据
                $stmt = $conn->prepare("INSERT INTO grade_info (gradeName, remark) VALUES (?, ?)");
                $stmt->bind_param("ss", $gradeName, $remark);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "年级添加成功";
                } else {
                    throw new Exception("添加失败: " . $stmt->error);
                }
                $stmt->close();
                break;
            
            // 编辑年级
            case 'update':
                $id = intval($_POST['id']);
                $gradeName = trim($_POST['gradeName']);
                $remark = trim($_POST['remark'] ?? '');
                
                if (empty($gradeName) || $id <= 0) {
                    throw new Exception("无效的参数");
                }
                
                // 检查名称唯一性（排除当前ID）
                $stmt = $conn->prepare("SELECT id FROM grade_info WHERE gradeName = ? AND id != ? LIMIT 1");
                $stmt->bind_param("si", $gradeName, $id);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows > 0) {
                    throw new Exception("该年级名称已存在");
                }
                $stmt->close();
                
                // 更新数据
                $stmt = $conn->prepare("UPDATE grade_info SET gradeName = ?, remark = ? WHERE id = ?");
                $stmt->bind_param("ssi", $gradeName, $remark, $id);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "年级更新成功";
                } else {
                    throw new Exception("更新失败: " . $stmt->error);
                }
                $stmt->close();
                break;
            
            // 删除年级
            case 'delete':
                $id = intval($_POST['id']);
                
                if ($id <= 0) {
                    throw new Exception("无效的年级ID");
                }
                
                $stmt = $conn->prepare("DELETE FROM grade_info WHERE id = ?");
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "年级删除成功";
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

// 加载页面数据
include '../db_connection.php';
$grades = [];
$error = '';

try {
    $result = $conn->query("SELECT id, gradeName, remark FROM grade_info ORDER BY id DESC");
    
    if ($result) {
        $grades = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();
    } else {
        $error = "获取年级列表失败: " . $conn->error;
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
    <title>年级信息管理</title>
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
            /* 弹窗核心样式 - 严格遵循规则 */
            .modal-backdrop {
                z-index: 9998 !important; /* 背景层：遮挡底层，低于内容层 */
                position: absolute !important;
                inset: 0 !important;
                background-color: rgba(0, 0, 0, 0.5) !important;
            }
            .modal-content {
                z-index: 9999 !important; /* 内容层：最顶层，不被遮挡 */
                position: fixed !important;
                top: 50% !important;
                left: 50% !important;
                transform: translate(-50%, -50%) !important; /* 精准居中 */
                margin: 0 !important;
                max-height: 90vh !important; /* 限制高度，避免超出屏幕 */
                overflow-y: auto !important; /* 内容溢出时内部滚动 */
                width: 100% !important;
                max-width: 425px !important; /* 适配小屏，匹配原max-w-md */
            }
            /* 按钮统一样式 - 与其他页面保持一致 */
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
                        <i class="fa fa-sitemap mr-2"></i>年级信息管理
                    </h1>
                </div>
                <div class="flex items-center text-neutral">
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
            <div class="bg-white rounded-lg shadow-md p-6 mb-6">
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-xl font-semibold">年级列表</h2>
                    <!-- 添加按钮：统一按钮样式 -->
                    <button id="addGradeBtn" class="btn btn-primary flex items-center">
                        <i class="fa fa-plus mr-2"></i> 添加年级
                    </button>
                </div>

                <!-- 错误提示 -->
                <?php if ($error): ?>
                    <div class="bg-danger/10 border border-danger/20 text-danger px-4 py-3 rounded mb-4 flex items-center">
                        <i class="fa fa-exclamation-circle mr-2"></i>
                        <span><?php echo $error; ?></span>
                    </div>
                <?php endif; ?>

                <!-- 年级表格 -->
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">ID</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">年级名称</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">备注</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">操作</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php if (empty($grades)): ?>
                                <tr>
                                    <td colspan="4" class="px-6 py-10 text-center text-neutral">
                                        <div class="flex flex-col items-center">
                                            <i class="fa fa-folder-open-o text-4xl mb-2"></i>
                                            <p>暂无年级数据</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($grades as $grade): ?>
                                    <tr class="hover:bg-gray-50 transition-base">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium"><?php echo $grade['id']; ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm"><?php echo htmlspecialchars($grade['gradeName']); ?></td>
                                        <td class="px-6 py-4 text-sm text-neutral"><?php echo htmlspecialchars($grade['remark'] ?? '-'); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <button class="edit-grade-btn text-primary hover:text-primary/80 mr-4 transition-base"
                                                    data-id="<?php echo $grade['id']; ?>"
                                                    data-name="<?php echo htmlspecialchars($grade['gradeName']); ?>"
                                                    data-remark="<?php echo htmlspecialchars($grade['remark'] ?? ''); ?>">
                                                <i class="fa fa-pencil"></i> 编辑
                                            </button>
                                            <button class="delete-grade-btn text-danger hover:text-danger/80 transition-base"
                                                    data-id="<?php echo $grade['id']; ?>"
                                                    data-name="<?php echo htmlspecialchars($grade['gradeName']); ?>">
                                                <i class="fa fa-trash"></i> 删除
                                            </button>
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

    <!-- 1. 添加/编辑年级弹窗（按规则拆分：背景层+内容层） -->
    <div id="gradeModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层：独立遮罩 -->
        <div class="modal-backdrop"></div>
        <!-- 内容层：承载表单 -->
        <div id="modalContent" class="bg-white rounded-lg shadow-xl modal-content transform transition-base scale-95 opacity-0">
            <div class="p-6">
                <div class="flex justify-between items-center mb-4">
                    <h3 id="modalTitle" class="text-lg font-semibold">添加年级</h3>
                    <button id="closeModal" class="text-neutral hover:text-gray-800 transition-base">
                        <i class="fa fa-times text-xl"></i>
                    </button>
                </div>

                <form id="gradeForm">
                    <input type="hidden" id="gradeId">
                    
                    <div class="mb-4">
                        <label for="gradeName" class="block text-sm font-medium text-gray-700 mb-1">
                            年级名称 <span class="text-danger">*</span>
                        </label>
                        <input type="text" id="gradeName" name="gradeName" 
                               class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                               placeholder="例如：一年级、七年级" required>
                    </div>
                    
                    <div class="mb-6">
                        <label for="gradeRemark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                        <textarea id="gradeRemark" name="gradeRemark" rows="3" 
                                  class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                  placeholder="请输入备注信息（可选）"></textarea>
                    </div>
                    
                    <div class="flex justify-end space-x-3">
                        <!-- 取消按钮：统一样式 -->
                        <button type="button" id="cancelModal" class="btn btn-secondary">
                            取消
                        </button>
                        <!-- 保存按钮：统一样式 -->
                        <button type="submit" class="btn btn-primary">
                            保存
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- 2. 删除确认弹窗（按规则拆分：背景层+内容层） -->
    <div id="deleteModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层：独立遮罩 -->
        <div class="modal-backdrop"></div>
        <!-- 内容层：承载确认逻辑 -->
        <div id="deleteModalContent" class="bg-white rounded-lg shadow-xl modal-content p-6 transform transition-base scale-95 opacity-0">
            <div class="text-center mb-4">
                <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-danger/10 text-danger mb-4">
                    <i class="fa fa-exclamation-triangle text-3xl"></i>
                </div>
                <h3 class="text-lg font-semibold mb-2">确认删除</h3>
                <p id="deleteMsg" class="text-neutral">您确定要删除该年级吗？</p>
            </div>
            
            <div class="flex justify-center space-x-3">
                <!-- 取消删除按钮：统一样式 -->
                <button id="cancelDelete" class="btn btn-secondary">
                    取消
                </button>
                <!-- 确认删除按钮：统一样式 -->
                <button id="confirmDelete" class="btn btn-danger">
                    确认删除
                </button>
            </div>
        </div>
    </div>

    <!-- 提示消息框（保留原有功能） -->
    <div id="toast" class="fixed top-4 right-4 px-6 py-3 rounded-md shadow-lg transform transition-base translate-x-full opacity-0 z-50 flex items-center">
        <i id="toastIcon" class="mr-2 text-xl"></i>
        <span id="toastText"></span>
    </div>

    <script>
        // 缓存DOM元素
        const dom = {
            addBtn: document.getElementById('addGradeBtn'),
            gradeModal: document.getElementById('gradeModal'),
            modalContent: document.getElementById('modalContent'),
            closeModal: document.getElementById('closeModal'),
            cancelModal: document.getElementById('cancelModal'),
            gradeForm: document.getElementById('gradeForm'),
            modalTitle: document.getElementById('modalTitle'),
            gradeId: document.getElementById('gradeId'),
            gradeName: document.getElementById('gradeName'),
            gradeRemark: document.getElementById('gradeRemark'),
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
         * 显示弹窗（按规则统一逻辑：显示+禁止页面滚动）
         * @param {HTMLElement} modal - 弹窗容器（含背景层+内容层）
         * @param {HTMLElement} content - 弹窗内容层
         */
        function showModal(modal, content) {
            modal.classList.remove('hidden');
            modal.classList.add('flex'); // 确保内容居中
            document.body.classList.add('overflow-hidden'); // 禁止页面滚动
            // 优化动画：等待DOM更新后执行过渡
            requestAnimationFrame(() => {
                content.classList.remove('scale-95', 'opacity-0');
                content.classList.add('scale-100', 'opacity-100');
            });
        }
        
        /**
         * 隐藏弹窗（按规则统一逻辑：隐藏+恢复页面滚动）
         * @param {HTMLElement} modal - 弹窗容器
         * @param {HTMLElement} content - 弹窗内容层
         */
        function hideModal(modal, content) {
            content.classList.remove('scale-100', 'opacity-100');
            content.classList.add('scale-95', 'opacity-0');
            document.body.classList.remove('overflow-hidden'); // 恢复页面滚动
            // 等待动画结束后隐藏容器
            setTimeout(() => {
                modal.classList.add('hidden');
                modal.classList.remove('flex');
            }, 300);
        }
        
        // 显示提示框（保留原有功能）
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
            dom.modalTitle.textContent = '添加年级';
            dom.gradeForm.reset();
            dom.gradeId.value = '';
            showModal(dom.gradeModal, dom.modalContent);
        });
        
        // 2. 关闭添加/编辑弹窗（×按钮 + 取消按钮）
        dom.closeModal.addEventListener('click', () => {
            hideModal(dom.gradeModal, dom.modalContent);
        });
        dom.cancelModal.addEventListener('click', () => {
            hideModal(dom.gradeModal, dom.modalContent);
        });
        
        // 3. 打开编辑弹窗（事件委托）
        document.addEventListener('click', (e) => {
            if (e.target.closest('.edit-grade-btn')) {
                const btn = e.target.closest('.edit-grade-btn');
                dom.gradeId.value = btn.getAttribute('data-id');
                dom.gradeName.value = btn.getAttribute('data-name');
                dom.gradeRemark.value = btn.getAttribute('data-remark');
                dom.modalTitle.textContent = '编辑年级';
                showModal(dom.gradeModal, dom.modalContent);
            }
        });
        
        // 4. 打开删除确认弹窗（事件委托）
        document.addEventListener('click', (e) => {
            if (e.target.closest('.delete-grade-btn')) {
                const btn = e.target.closest('.delete-grade-btn');
                currentDeleteId = btn.getAttribute('data-id');
                dom.deleteMsg.textContent = `您确定要删除年级"${btn.getAttribute('data-name')}"吗？`;
                showModal(dom.deleteModal, dom.deleteModalContent);
            }
        });
        
        // 5. 关闭删除确认弹窗（取消按钮）
        dom.cancelDelete.addEventListener('click', () => {
            hideModal(dom.deleteModal, dom.deleteModalContent);
            currentDeleteId = null; // 重置删除ID，避免误操作
        });
        
        // 6. 确认删除（AJAX请求，保留原有逻辑）
        dom.confirmDelete.addEventListener('click', () => {
            if (currentDeleteId) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('id', currentDeleteId);
                
                fetch('grade_info.php', {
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
        
        // 7. 表单提交（添加/编辑，保留原有逻辑）
        dom.gradeForm.addEventListener('submit', (e) => {
            e.preventDefault();
            
            const id = dom.gradeId.value;
            const name = dom.gradeName.value.trim();
            const remark = dom.gradeRemark.value.trim();
            
            if (!name) {
                showToast('年级名称不能为空', false);
                return;
            }
            
            const formData = new FormData();
            formData.append('action', id ? 'update' : 'add');
            formData.append('gradeName', name);
            formData.append('remark', remark);
            
            if (id) formData.append('id', id);
            
            fetch('grade_info.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    hideModal(dom.gradeModal, dom.modalContent);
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
        
        // 8. 新增：ESC键关闭弹窗（全局监听，仅弹窗显示时生效）
        document.addEventListener('keydown', (e) => {
            // ESC键keyCode为27
            if (e.keyCode === 27) {
                // 优先关闭添加/编辑弹窗
                if (!dom.gradeModal.classList.contains('hidden')) {
                    hideModal(dom.gradeModal, dom.modalContent);
                }
                // 再关闭删除确认弹窗
                else if (!dom.deleteModal.classList.contains('hidden')) {
                    hideModal(dom.deleteModal, dom.deleteModalContent);
                    currentDeleteId = null;
                }
            }
        });
    </script>
</body>
</html>