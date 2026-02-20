<?php
session_start();

// 权限验证-是否已经登录,如果没有登录去登录页面登录 
if (!isset($_SESSION['admin_info'])) {
    header("Location: ../logout.php");
    exit();
}

//获取管理员的信息（登录的时候会将管理员信息写入$_SESSION['admin_info']中）
$admin_info = $_SESSION['admin_info'];

//判断管理员是否是1级管理员
if ($admin_info['adminType'] != 1) {
	//非1级管理员登录此页面，则直接退到logout.php并销毁session
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}

// 引入数据库连接文件（使用mysqli连接）
include '../db_connection.php';

// 处理删除操作
if (isset($_POST['action']) && $_POST['action'] == 'delete' && isset($_POST['id'])) {
    $id = intval($_POST['id']);
    $stmt = $conn->prepare("DELETE FROM tasks_type WHERE id = ?");
    $stmt->bind_param("i", $id);
    $result = $stmt->execute();
    echo $result ? "success" : "error";
    $stmt->close();
    $conn->close();
    exit();
}

// 处理添加操作
if (isset($_POST['action']) && $_POST['action'] == 'add') {
    $taskType = trim($_POST['taskType']);
    $remark = trim($_POST['remark']);
    
    // 简单验证
    if (empty($taskType)) {
        echo "任务类型不能为空";
        $conn->close();
        exit();
    }
    
    $stmt = $conn->prepare("INSERT INTO tasks_type (taskType, remark) VALUES (?, ?)");
    $stmt->bind_param("ss", $taskType, $remark);
    $result = $stmt->execute();
    
    if ($result) {
        echo "success";
    } else {
        echo "添加失败：" . $conn->error;
    }
    
    $stmt->close();
    $conn->close();
    exit();
}

// 处理更新操作
if (isset($_POST['action']) && $_POST['action'] == 'update') {
    $id = intval($_POST['id']);
    $taskType = trim($_POST['taskType']);
    $remark = trim($_POST['remark']);
    
    // 简单验证
    if (empty($taskType) || $id <= 0) {
        echo "数据不完整";
        $conn->close();
        exit();
    }
    
    $stmt = $conn->prepare("UPDATE tasks_type SET taskType = ?, remark = ? WHERE id = ?");
    $stmt->bind_param("ssi", $taskType, $remark, $id);
    $result = $stmt->execute();
    
    if ($result) {
        echo "success";
    } else {
        echo "更新失败：" . $conn->error;
    }
    
    $stmt->close();
    $conn->close();
    exit();
}

// 获取单个任务类型信息（用于编辑）
if (isset($_GET['action']) && $_GET['action'] == 'get' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    $stmt = $conn->prepare("SELECT id, taskType, remark FROM tasks_type WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $result = $stmt->get_result();
    $data = $result->fetch_assoc();
    echo json_encode($data);
    $stmt->close();
    $conn->close();
    exit();
}

// 获取所有任务类型
$taskTypes = [];
$result = $conn->query("SELECT id, taskType, remark FROM tasks_type ORDER BY id ASC");
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $taskTypes[] = $row;
    }
    $result->free();
}
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>任务类型管理</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    <script>
        // 配置Tailwind自定义颜色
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
            /* 弹窗核心样式 - 严格遵循规则 */
            .modal-backdrop {
                z-index: 9998 !important; /* 背景层：遮挡底层，低于内容层 */
                position: absolute !important;
                inset: 0 !important;
                background-color: rgba(0, 0, 0, 0.5) !important;
                backdrop-filter: blur(2px); /* 保留原有模糊效果 */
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
                max-width: 425px !important; /* 适配小屏，与其他页面统一 */
            }
            /* 按钮统一样式 - 与其他管理页面保持一致 */
            .btn {
                @apply px-4 py-2 rounded transition-colors font-medium duration-200;
            }
            .btn-primary {
                @apply bg-primary text-white hover:bg-primary/90;
            }
            .btn-secondary {
                @apply bg-gray-200 text-gray-800 hover:bg-gray-300;
            }
        }
    </style>
</head>
<body class="bg-gray-50 min-h-screen">
    <!-- 顶部导航 -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4 py-3 flex items-center justify-between">
            <div class="flex items-center space-x-2">
                <a href="admin1_dashboard.php" class="text-gray-600 hover:text-primary transition-colors duration-200 flex items-center">
                    <i class="fa fa-home mr-1"></i>
                    <span>返回控制台</span>
                </a>&nbsp;&nbsp;
				<i class="fa fa-tasks text-primary text-2xl"></i>
                <h1 class="text-xl font-semibold text-dark">任务类型管理</h1>
            </div>
            <div class="flex items-center space-x-4">
                <div class="text-gray-600">
                    <span class="mr-2">管理员: <?php echo htmlspecialchars($admin_info['adminName'] ?? ''); ?></span>
                    <i class="fa fa-user-circle-o text-lg"></i>
                </div>
            </div>
        </div>
    </header>

    <!-- 主要内容 -->
    <main class="container mx-auto px-4 pt-20 pb-16">
        <!-- 操作按钮区：统一按钮样式 -->
        <div class="bg-white rounded-lg p-4 mb-6 shadow-sm flex justify-end">
            <button id="addBtn" class="btn btn-primary flex items-center">
                <i class="fa fa-plus mr-2"></i>
                <span>添加任务类型</span>
            </button>
        </div>

        <!-- 数据表格 -->
        <div class="bg-white rounded-lg shadow-sm overflow-hidden">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">ID</th>
                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">任务类型</th>
                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">备注</th>
                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作</th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-gray-200">
                    <?php if (empty($taskTypes)): ?>
                        <tr>
                            <td colspan="4" class="px-6 py-10 text-center text-gray-500">
                                <i class="fa fa-inbox text-3xl mb-2"></i>
                                <p>暂无任务类型数据</p>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($taskTypes as $type): ?>
                            <tr class="hover:bg-gray-50 transition-colors duration-150">
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo $type['id']; ?></td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo htmlspecialchars($type['taskType']); ?></td>
                                <td class="px-6 py-4 text-sm text-gray-500"><?php echo htmlspecialchars($type['remark'] ?? '-'); ?></td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                    <button class="edit-btn text-primary hover:text-primary/80 mr-4 transition-colors duration-200" data-id="<?php echo $type['id']; ?>">
                                        <i class="fa fa-pencil mr-1"></i>编辑
                                    </button>
                                    <button class="delete-btn text-danger hover:text-danger/80 transition-colors duration-200" data-id="<?php echo $type['id']; ?>" data-name="<?php echo htmlspecialchars($type['taskType']); ?>">
                                        <i class="fa fa-trash mr-1"></i>删除
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>

    <!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
            <?php include '../public/copyright.php'; ?>
        </div>
    </footer>

    <!-- 添加/编辑弹窗（按规则拆分：背景层+内容层） -->
    <div id="modal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层：独立遮罩（应用规则样式） -->
        <div class="modal-backdrop"></div>
        <!-- 内容层：应用规则样式，保留原有动画 -->
        <div id="modalContent" class="relative bg-white rounded-lg shadow-xl modal-content transform transition-all duration-300 scale-95 opacity-0">
            <div class="p-5 border-b border-gray-200 flex justify-between items-center">
                <h3 id="modalTitle" class="text-lg font-semibold text-gray-900">添加任务类型</h3>
                <button id="closeModal" class="text-gray-400 hover:text-gray-500 transition-colors">
                    <i class="fa fa-times text-xl"></i>
                </button>
            </div>
            <div class="p-5">
                <form id="modalForm">
                    <input type="hidden" id="typeId">
                    <div class="mb-4">
                        <label for="taskType" class="block text-sm font-medium text-gray-700 mb-1">任务类型 <span class="text-danger">*</span></label>
                        <input type="text" id="taskType" name="taskType" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200" placeholder="例如：onlyonce, everyDay" required>
                    </div>
                    <div class="mb-5">
                        <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                        <textarea id="remark" name="remark" rows="3" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200" placeholder="请输入备注信息（可选）"></textarea>
                    </div>
                    <div class="flex justify-end space-x-3">
                        <!-- 取消按钮：应用统一按钮样式 -->
                        <button type="button" id="cancelBtn" class="btn btn-secondary">
                            取消
                        </button>
                        <!-- 保存按钮：应用统一按钮样式 -->
                        <button type="submit" class="btn btn-primary">
                            保存
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- 提示消息（保留原有功能，调整z-index避免被弹窗遮挡） -->
    <div id="toast" class="fixed top-20 right-4 z-60 px-4 py-3 rounded-md shadow-lg transform transition-all duration-300 translate-x-full opacity-0 flex items-center">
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
            typeIdInput: document.getElementById('typeId'),
            taskTypeInput: document.getElementById('taskType'),
            remarkInput: document.getElementById('remark'),
            editBtns: document.querySelectorAll('.edit-btn'),
            deleteBtns: document.querySelectorAll('.delete-btn')
        };

        /**
         * 打开弹窗（按规则统一逻辑：显示+禁止页面滚动）
         * @param {boolean} isEdit - 是否为编辑模式
         * @param {object|null} data - 编辑数据（仅编辑模式需要）
         */
        function openModal(isEdit = false, data = null) {
            // 初始化弹窗内容
            if (isEdit && data) {
                dom.modalTitle.textContent = '编辑任务类型';
                dom.typeIdInput.value = data.id;
                dom.taskTypeInput.value = data.taskType;
                dom.remarkInput.value = data.remark || '';
            } else {
                dom.modalTitle.textContent = '添加任务类型';
                dom.modalForm.reset();
                dom.typeIdInput.value = '';
            }
            
            // 显示弹窗并禁止页面滚动
            dom.modal.classList.remove('hidden');
            dom.modal.classList.add('flex');
            document.body.classList.add('overflow-hidden');
            
            // 触发动画（确保DOM更新后执行）
            requestAnimationFrame(() => {
                dom.modalContent.classList.remove('scale-95', 'opacity-0');
                dom.modalContent.classList.add('scale-100', 'opacity-100');
            });
            
            // 聚焦到第一个输入框
            dom.taskTypeInput.focus();
        }

        /**
         * 关闭弹窗（按规则统一逻辑：隐藏+恢复页面滚动）
         */
        function closeModalFunc() {
            // 触发关闭动画
            dom.modalContent.classList.remove('scale-100', 'opacity-100');
            dom.modalContent.classList.add('scale-95', 'opacity-0');
            
            // 动画结束后隐藏容器并恢复滚动
            setTimeout(() => {
                dom.modal.classList.add('hidden');
                dom.modal.classList.remove('flex');
                document.body.classList.remove('overflow-hidden');
            }, 300);
        }

        // 显示提示消息（保留原有功能，调整z-index）
        function showToast(message, isSuccess = true) {
            dom.toastMessage.textContent = message;
            
            if (isSuccess) {
                dom.toast.className = 'fixed top-20 right-4 z-60 px-4 py-3 bg-success text-white rounded-md shadow-lg transform transition-all duration-300 translate-x-0 opacity-100 flex items-center';
                dom.toastIcon.className = 'fa fa-check-circle mr-2';
            } else {
                dom.toast.className = 'fixed top-20 right-4 z-60 px-4 py-3 bg-danger text-white rounded-md shadow-lg transform transition-all duration-300 translate-x-0 opacity-100 flex items-center';
                dom.toastIcon.className = 'fa fa-exclamation-circle mr-2';
            }
            
            setTimeout(() => {
                dom.toast.classList.remove('translate-x-0', 'opacity-100');
                dom.toast.classList.add('translate-x-full', 'opacity-0');
            }, 3000);
        }

        // 1. 打开添加弹窗
        dom.addBtn.addEventListener('click', () => openModal());

        // 2. 关闭弹窗（×按钮 + 取消按钮）
        dom.closeModal.addEventListener('click', closeModalFunc);
        dom.cancelBtn.addEventListener('click', closeModalFunc);

        // 3. 打开编辑弹窗（事件委托）
        dom.editBtns.forEach(btn => {
            btn.addEventListener('click', async function() {
                const id = this.getAttribute('data-id');
                
                try {
                    const response = await fetch(`tasks_type.php?action=get&id=${id}`);
                    const data = await response.json();
                    
                    if (data) {
                        openModal(true, data);
                    } else {
                        showToast('获取数据失败', false);
                    }
                } catch (error) {
                    showToast('网络错误', false);
                    console.error(error);
                }
            });
        });

        // 4. 删除按钮逻辑（保留原有confirm，不影响规则）
        dom.deleteBtns.forEach(btn => {
            btn.addEventListener('click', async function() {
                const id = this.getAttribute('data-id');
                const name = this.getAttribute('data-name');
                
                if (confirm(`确定要删除任务类型"${name}"吗？`)) {
                    try {
                        const response = await fetch('tasks_type.php', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/x-www-form-urlencoded',
                            },
                            body: `action=delete&id=${id}`
                        });
                        
                        const result = await response.text();
                        
                        if (result === 'success') {
                            showToast('删除成功');
                            // 重新加载页面
                            setTimeout(() => window.location.reload(), 1000);
                        } else {
                            showToast('删除失败', false);
                        }
                    } catch (error) {
                        showToast('网络错误', false);
                        console.error(error);
                    }
                }
            });
        });

        // 5. 表单提交逻辑（添加/编辑，保留原有业务逻辑）
        dom.modalForm.addEventListener('submit', async function(e) {
            e.preventDefault();
            
            const id = dom.typeIdInput.value;
            const taskType = dom.taskTypeInput.value.trim();
            const remark = dom.remarkInput.value.trim();
            
            // 简单验证（补充required属性，增强前端校验）
            if (!taskType) {
                showToast('任务类型不能为空', false);
                dom.taskTypeInput.focus();
                return;
            }
            
            const action = id ? 'update' : 'add';
            const formData = new URLSearchParams();
            formData.append('action', action);
            formData.append('taskType', taskType);
            formData.append('remark', remark);
            
            if (id) {
                formData.append('id', id);
            }
            
            try {
                const response = await fetch('tasks_type.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.text();
                
                if (result === 'success') {
                    showToast(action === 'add' ? '添加成功' : '更新成功');
                    closeModalFunc();
                    // 重新加载页面
                    setTimeout(() => window.location.reload(), 1000);
                } else {
                    showToast(result, false);
                }
            } catch (error) {
                showToast('网络错误', false);
                console.error(error);
            }
        });

        // 6. 新增：ESC键关闭弹窗（全局监听，仅弹窗显示时生效）
        document.addEventListener('keydown', (e) => {
            // ESC键keyCode为27
            if (e.keyCode === 27 && !dom.modal.classList.contains('hidden')) {
                closeModalFunc();
            }
        });
    </script>
</body>
</html>