<?php
session_start();

// 权限验证-是否已经登录,如果没有登录去登录页面登录 
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../logout.php");
    exit();
}

//获取管理员的信息
$admin_info = $_SESSION['admin_info'];

//判断管理员是否是1级管理员
if ($admin_info['adminType'] != 1) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}

// 处理AJAX请求（先处理请求再连接数据库，减少连接时间）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    // 引入数据库连接文件
    include '../db_connection.php';
    
    $response = ['success' => false, 'message' => ''];
    $action = $_POST['action'];
    
    try {
        switch ($action) {
            case 'add':
                $textbookVersion = trim($_POST['textbookVersion']);
                $remark = trim($_POST['remark'] ?? '');
                
                if (empty($textbookVersion)) {
                    throw new Exception("学科版本不能为空");
                }
                
                // 检查学科版本是否已存在
                $stmt = $conn->prepare("SELECT id FROM textbook_version_info WHERE textbookVersion = ? LIMIT 1");
                $stmt->bind_param("s", $textbookVersion);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows > 0) {
                    throw new Exception("该学科版本已存在");
                }
                $stmt->close();
                
                // 插入新学科版本
                $stmt = $conn->prepare("INSERT INTO textbook_version_info (textbookVersion, remark) VALUES (?, ?)");
                $stmt->bind_param("ss", $textbookVersion, $remark);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "学科版本添加成功";
                } else {
                    throw new Exception("添加失败: " . $stmt->error);
                }
                $stmt->close();
                break;
                
            case 'update':
                $id = intval($_POST['id']);
                $textbookVersion = trim($_POST['textbookVersion']);
                $remark = trim($_POST['remark'] ?? '');
                
                if (empty($textbookVersion) || $id <= 0) {
                    throw new Exception("无效的参数");
                }
                
                // 检查学科版本是否已存在（排除当前ID）
                $stmt = $conn->prepare("SELECT id FROM textbook_version_info WHERE textbookVersion = ? AND id != ? LIMIT 1");
                $stmt->bind_param("si", $textbookVersion, $id);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows > 0) {
                    throw new Exception("该学科版本已存在");
                }
                $stmt->close();
                
                // 更新学科版本信息
                $stmt = $conn->prepare("UPDATE textbook_version_info SET textbookVersion = ?, remark = ? WHERE id = ?");
                $stmt->bind_param("ssi", $textbookVersion, $remark, $id);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "学科版本更新成功";
                } else {
                    throw new Exception("更新失败: " . $stmt->error);
                }
                $stmt->close();
                break;
                
            case 'delete':
                $id = intval($_POST['id']);
                
                if ($id <= 0) {
                    throw new Exception("无效的学科版本ID");
                }
                
                $stmt = $conn->prepare("DELETE FROM textbook_version_info WHERE id = ?");
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "学科版本删除成功";
                } else {
                    throw new Exception("删除失败: " . $stmt->error);
                }
                $stmt->close();
                break;
                
            default:
                throw new Exception("无效的操作");
        }
    } catch(Exception $e) {
        $response['message'] = $e->getMessage();
    }
    
    // 关闭连接并输出响应
    $conn->close();
    echo json_encode($response);
    exit;
}

// 非AJAX请求，显示页面
// 引入数据库连接文件
include '../db_connection.php';

// 获取学科版本列表（只查询需要的字段）
$versions = [];
$error = '';
try {
    // 使用索引查询，提高效率
    $result = $conn->query("SELECT id, textbookVersion, remark FROM textbook_version_info ORDER BY id DESC");
    
    if ($result) {
        // 一次性获取所有数据，减少内存占用
        $versions = $result->fetch_all(MYSQLI_ASSOC);
        $result->free(); // 释放结果集
    } else {
        $error = "获取学科版本列表失败: " . $conn->error;
    }
} catch(Exception $e) {
    $error = $e->getMessage();
}

// 及时关闭数据库连接
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>学科版本管理</title>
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
                    }
                }
            }
        }
    </script>
    <style type="text/tailwindcss">
        @layer utilities {
            .transition-all-300 {
                transition: all 300ms ease-in-out;
            }
            /* 弹窗核心样式 - 严格遵循规则 */
            .modal-backdrop {
                z-index: 9998 !important; /* 背景层：低于内容层，遮挡底层 */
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
                max-width: 425px !important; /* 匹配原max-w-md，适配小屏 */
            }
            /* 按钮统一样式 - 与其他页面保持一致 */
            .btn {
                @apply px-4 py-2 rounded transition-colors font-medium transition-all-300;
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
                    <a href="admin1_dashboard.php" class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                    </a>
                    <h1 class="text-2xl font-bold text-primary flex items-center ml-4">
                        <i class="fa fa-book mr-2"></i>
                        学科版本管理
                    </h1>
                </div>
                <div class="flex items-center text-neutral">
                    <span class="mr-2"><i class="fa fa-user-circle"></i> <?php echo htmlspecialchars($admin_info['adminName'] ?? '管理员'); ?></span>
                    <button class="hover:text-primary transition-all-300" onclick="window.location.href='../logout.php'">
                        <i class="fa fa-sign-out"></i> 退出
                    </button>
                </div>
            </div>
        </header>

        <!-- 主要内容 -->
        <main class="flex-grow container mx-auto px-4 py-6">
            <div class="bg-white rounded-lg shadow-md p-6 mb-6">
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-xl font-semibold">学科版本列表</h2>
                    <!-- 添加按钮：统一按钮样式 -->
                    <button id="addBtn" class="btn btn-primary flex items-center">
                        <i class="fa fa-plus mr-2"></i> 添加学科版本
                    </button>
                </div>
                
                <!-- 错误提示 -->
                <?php if ($error): ?>
                    <div class="bg-danger/10 border border-danger/20 text-danger px-4 py-3 rounded mb-4 flex items-center">
                        <i class="fa fa-exclamation-circle mr-2"></i>
                        <span><?php echo $error; ?></span>
                    </div>
                <?php endif; ?>
                
                <!-- 学科版本表格 -->
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">ID</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">学科版本</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">备注</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">操作</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php if(empty($versions)): ?>
                                <tr>
                                    <td colspan="4" class="px-6 py-10 text-center text-neutral">
                                        <div class="flex flex-col items-center">
                                            <i class="fa fa-folder-open-o text-4xl mb-2"></i>
                                            <p>暂无学科版本数据</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach($versions as $version): ?>
                                    <tr class="hover:bg-gray-50 transition-all-300">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium"><?php echo $version['id']; ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm"><?php echo htmlspecialchars($version['textbookVersion']); ?></td>
                                        <td class="px-6 py-4 text-sm text-neutral"><?php echo htmlspecialchars($version['remark'] ?? '-'); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <button class="edit-btn text-primary hover:text-primary/80 mr-4 transition-all-300" 
                                                    data-id="<?php echo $version['id']; ?>"
                                                    data-version="<?php echo htmlspecialchars($version['textbookVersion']); ?>"
                                                    data-remark="<?php echo htmlspecialchars($version['remark'] ?? ''); ?>">
                                                <i class="fa fa-pencil"></i> 编辑
                                            </button>
                                            <button class="delete-btn text-danger hover:text-danger/80 transition-all-300" 
                                                    data-id="<?php echo $version['id']; ?>"
                                                    data-version="<?php echo htmlspecialchars($version['textbookVersion']); ?>">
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

    <!-- 1. 添加/编辑学科版本弹窗（按规则拆分：背景层+内容层） -->
    <div id="versionModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层：独立遮罩，仅负责遮挡 -->
        <div class="modal-backdrop"></div>
        <!-- 内容层：承载表单，按规则居中+溢出处理 -->
        <div id="modalContent" class="bg-white rounded-lg shadow-xl modal-content transform transition-all-300 scale-95 opacity-0">
            <div class="p-6">
                <div class="flex justify-between items-center mb-4">
                    <h3 id="modalTitle" class="text-lg font-semibold">添加学科版本</h3>
                    <button id="closeModal" class="text-neutral hover:text-gray-800 transition-all-300">
                        <i class="fa fa-times text-xl"></i>
                    </button>
                </div>
                
                <form id="versionForm">
                    <input type="hidden" id="versionId">
                    
                    <div class="mb-4">
                        <label for="textbookVersion" class="block text-sm font-medium text-gray-700 mb-1">学科版本 <span class="text-danger">*</span></label>
                        <input type="text" id="textbookVersion" name="textbookVersion" 
                               class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                               placeholder="请输入学科版本（如人教版、浙教版）" required>
                    </div>
                    
                    <div class="mb-6">
                        <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                        <textarea id="remark" name="remark" rows="3" 
                                  class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                  placeholder="请输入备注信息（可选）"></textarea>
                    </div>
                    
                    <div class="flex justify-end space-x-3">
                        <!-- 取消按钮：统一样式 -->
                        <button type="button" id="cancelBtn" class="btn btn-secondary">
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

    <!-- 2. 确认删除弹窗（按规则拆分：背景层+内容层） -->
    <div id="confirmModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层：独立遮罩 -->
        <div class="modal-backdrop"></div>
        <!-- 内容层：承载确认逻辑 -->
        <div id="confirmContent" class="bg-white rounded-lg shadow-xl modal-content p-6 transform transition-all-300 scale-95 opacity-0">
            <div class="text-center mb-4">
                <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-danger/10 text-danger mb-4">
                    <i class="fa fa-exclamation-triangle text-3xl"></i>
                </div>
                <h3 class="text-lg font-semibold mb-2">确认删除</h3>
                <p id="deleteMessage" class="text-neutral">您确定要删除这个学科版本吗？</p>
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

    <!-- 通知提示框（保留原有功能，不修改） -->
    <div id="toast" class="fixed top-4 right-4 px-6 py-3 rounded-md shadow-lg transform transition-all-300 translate-x-full opacity-0 z-50 flex items-center">
        <i id="toastIcon" class="mr-2 text-xl"></i>
        <span id="toastMessage"></span>
    </div>

    <script>
        // 缓存DOM元素引用，避免重复查询
        const dom = {
            addBtn: document.getElementById('addBtn'),
            versionModal: document.getElementById('versionModal'),
            modalContent: document.getElementById('modalContent'),
            closeModal: document.getElementById('closeModal'),
            cancelBtn: document.getElementById('cancelBtn'),
            versionForm: document.getElementById('versionForm'),
            modalTitle: document.getElementById('modalTitle'),
            versionId: document.getElementById('versionId'),
            textbookVersion: document.getElementById('textbookVersion'),
            remark: document.getElementById('remark'),
            editBtns: document.querySelectorAll('.edit-btn'),
            deleteBtns: document.querySelectorAll('.delete-btn'),
            confirmModal: document.getElementById('confirmModal'),
            confirmContent: document.getElementById('confirmContent'),
            cancelDelete: document.getElementById('cancelDelete'),
            confirmDelete: document.getElementById('confirmDelete'),
            deleteMessage: document.getElementById('deleteMessage'),
            toast: document.getElementById('toast'),
            toastIcon: document.getElementById('toastIcon'),
            toastMessage: document.getElementById('toastMessage')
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
            dom.toastMessage.textContent = message;
            dom.toastIcon.className = isSuccess ? 'fa fa-check-circle mr-2 text-xl text-success' : 'fa fa-times-circle mr-2 text-xl text-danger';
            dom.toast.className = `fixed top-4 right-4 px-6 py-3 rounded-md shadow-lg transform transition-all-300 z-50 flex items-center ${isSuccess ? 'bg-success/10 text-success' : 'bg-danger/10 text-danger'}`;
            
            requestAnimationFrame(() => {
                dom.toast.classList.remove('translate-x-full', 'opacity-0');
            });
            
            setTimeout(() => {
                dom.toast.classList.add('translate-x-full', 'opacity-0');
            }, 3000);
        }
        
        // 1. 打开添加弹窗
        dom.addBtn.addEventListener('click', () => {
            dom.modalTitle.textContent = '添加学科版本';
            dom.versionForm.reset();
            dom.versionId.value = '';
            showModal(dom.versionModal, dom.modalContent);
        });
        
        // 2. 关闭添加/编辑弹窗（×按钮 + 取消按钮）
        dom.closeModal.addEventListener('click', () => {
            hideModal(dom.versionModal, dom.modalContent);
        });
        dom.cancelBtn.addEventListener('click', () => {
            hideModal(dom.versionModal, dom.modalContent);
        });
        
        // 3. 打开编辑弹窗（事件委托，适配动态元素）
        document.addEventListener('click', (e) => {
            if (e.target.closest('.edit-btn')) {
                const btn = e.target.closest('.edit-btn');
                const id = btn.getAttribute('data-id');
                const version = btn.getAttribute('data-version');
                const remarkText = btn.getAttribute('data-remark');
                
                dom.modalTitle.textContent = '编辑学科版本';
                dom.versionId.value = id;
                dom.textbookVersion.value = version;
                dom.remark.value = remarkText;
                
                showModal(dom.versionModal, dom.modalContent);
            }
        });
        
        // 4. 打开确认删除弹窗（事件委托）
        document.addEventListener('click', (e) => {
            if (e.target.closest('.delete-btn')) {
                const btn = e.target.closest('.delete-btn');
                currentDeleteId = btn.getAttribute('data-id');
                const version = btn.getAttribute('data-version');
                dom.deleteMessage.textContent = `您确定要删除学科版本"${version}"吗？此操作不可撤销。`;
                
                showModal(dom.confirmModal, dom.confirmContent);
            }
        });
        
        // 5. 关闭确认删除弹窗（取消按钮）
        dom.cancelDelete.addEventListener('click', () => {
            hideModal(dom.confirmModal, dom.confirmContent);
            currentDeleteId = null; // 重置删除ID，避免误操作
        });
        
        // 6. 确认删除（AJAX请求，保留原有逻辑）
        dom.confirmDelete.addEventListener('click', () => {
            if (currentDeleteId) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('id', currentDeleteId);
                
                fetch('textbook_version_info.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    hideModal(dom.confirmModal, dom.confirmContent);
                    if (data.success) {
                        showToast(data.message);
                        setTimeout(() => window.location.reload(), 1000);
                    } else {
                        showToast(data.message, false);
                    }
                    currentDeleteId = null;
                })
                .catch(error => {
                    console.error('删除失败:', error);
                    hideModal(dom.confirmModal, dom.confirmContent);
                    showToast('删除失败，请重试', false);
                    currentDeleteId = null;
                });
            }
        });
        
        // 7. 表单提交（添加/编辑，保留原有逻辑）
        dom.versionForm.addEventListener('submit', (e) => {
            e.preventDefault();
            
            const id = dom.versionId.value;
            const version = dom.textbookVersion.value.trim();
            const remarkText = dom.remark.value.trim();
            
            if (!version) {
                showToast('学科版本不能为空', false);
                return;
            }
            
            const formData = new FormData();
            formData.append('action', id ? 'update' : 'add');
            formData.append('textbookVersion', version);
            formData.append('remark', remarkText);
            
            if (id) {
                formData.append('id', id);
            }
            
            fetch('textbook_version_info.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    hideModal(dom.versionModal, dom.modalContent);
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
                if (!dom.versionModal.classList.contains('hidden')) {
                    hideModal(dom.versionModal, dom.modalContent);
                }
                // 再关闭确认删除弹窗
                else if (!dom.confirmModal.classList.contains('hidden')) {
                    hideModal(dom.confirmModal, dom.confirmContent);
                    currentDeleteId = null;
                }
            }
        });
    </script>
</body>
</html>