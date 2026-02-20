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

//判断管理员是否是10级管理员
if ($admin_info['adminType'] != 10) {
	//非10级管理员登录此页面，则直接退到logout.php并销毁session
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}
// 引入数据库连接文件（使用mysqli连接）
include '../db_connection.php';

// 优先处理AJAX请求（减少数据库连接时间）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $response = ['success' => false, 'message' => ''];
    $action = $_POST['action'];
    // 从管理员信息中获取校区ID，不允许修改
    $campusId = intval($admin_info['campusId']);
    
    try {
        // 验证校区ID有效性
        if ($campusId <= 0) {
            throw new Exception("管理员未分配校区，无法操作");
        }
        
        switch ($action) {
            // 添加教室
            case 'add':
                $classroomName = trim($_POST['classroomName']);
                $availableOrNot = isset($_POST['availableOrNot']) ? 1 : 0;
                $remark = trim($_POST['remark'] ?? '');
                
                if (empty($classroomName)) {
                    throw new Exception("教室名称不能为空");
                }
                
                // 检查名称唯一性（同一校区内）
                $stmt = $conn->prepare("SELECT id from classroom_info where classroomName = ? and campusId = ? limit 1");
                $stmt->bind_param("si", $classroomName, $campusId);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows > 0) {
                    throw new Exception("本校区已存在同名教室");
                }
                $stmt->close();
                
                // 插入数据，校区ID固定为管理员所属校区
                $stmt = $conn->prepare("insert into classroom_info (classroomName, availableOrNot, campusId, remark) values (?, ?, ?, ?)");
                $stmt->bind_param("siss", $classroomName, $availableOrNot, $campusId, $remark);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "教室添加成功";
                } else {
                    throw new Exception("添加失败: " . $stmt->error);
                }
                $stmt->close();
                break;
            
            // 编辑教室
            case 'update':
                $id = intval($_POST['id']);
                $classroomName = trim($_POST['classroomName']);
                $availableOrNot = isset($_POST['availableOrNot']) ? 1 : 0;
                $remark = trim($_POST['remark'] ?? '');
                
                if (empty($classroomName) || $id <= 0) {
                    throw new Exception("无效的参数");
                }
                
                // 验证教室是否属于当前管理员的校区
                $stmt = $conn->prepare("select id from classroom_info where id = ? and campusId = ? limit 1");
                $stmt->bind_param("ii", $id, $campusId);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows <= 0) {
                    throw new Exception("您只能编辑本校区的教室");
                }
                $stmt->close();
                
                // 检查名称唯一性（同一校区内，排除当前ID）
                $stmt = $conn->prepare("select id from classroom_info where classroomName = ? and campusId = ? and id != ? limit 1");
                $stmt->bind_param("sii", $classroomName, $campusId, $id);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows > 0) {
                    throw new Exception("本校区已存在同名教室");
                }
                $stmt->close();
                
                // 更新数据，校区ID保持不变
                $stmt = $conn->prepare("update classroom_info set classroomName = ?, availableOrNot = ?, remark = ? where id = ?");
                $stmt->bind_param("sssi", $classroomName, $availableOrNot, $remark, $id);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "教室更新成功";
                } else {
                    throw new Exception("更新失败: " . $stmt->error);
                }
                $stmt->close();
                break;
            
            // 删除教室
            case 'delete':
                $id = intval($_POST['id']);
                
                if ($id <= 0) {
                    throw new Exception("无效的教室ID");
                }
                
                // 验证教室是否属于当前管理员的校区
                $stmt = $conn->prepare("select id from classroom_info where id = ? and campusId = ? limit 1");
                $stmt->bind_param("ii", $id, $campusId);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows <= 0) {
                    throw new Exception("您只能删除本校区的教室");
                }
                $stmt->close();
                
                $stmt = $conn->prepare("delete from classroom_info where id = ?");
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "教室删除成功";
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
$classrooms = [];
$campusName = '';
$error = '';
$currentCampusId = intval($admin_info['campusId']);

try {
    // 获取当前校区名称
    if ($currentCampusId > 0) {
        $stmt = $conn->prepare("select campusName from campus_info where id = ? limit 1");
        $stmt->bind_param("i", $currentCampusId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            $campusData = $result->fetch_assoc();
            $campusName = $campusData['campusName'];
        } else {
            $error = "未找到管理员所属校区信息";
        }
        $stmt->close();
    } else {
        $error = "管理员未分配校区，无法查看教室信息";
    }
    
    // 获取本校区教室列表（从视图读取）
    if ($currentCampusId > 0 && empty($error)) {
        $stmt = $conn->prepare("select id, classroomName, availableOrNot, campusId, campusName, remark from classroom_info_view where campusId = ? order by id desc");
        $stmt->bind_param("i", $currentCampusId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result) {
            $classrooms = $result->fetch_all(MYSQLI_ASSOC);
            $result->free();
        } else {
            $error = "获取教室列表失败: " . $conn->error;
        }
        $stmt->close();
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
    <title>教室信息管理</title>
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
            /* 弹窗核心样式 */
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
            /* 按钮统一样式 */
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
            /* 状态标签样式 */
            .status-tag {
                @apply px-2 py-1 rounded text-xs font-medium;
            }
            .status-available {
                @apply bg-success/10 text-success;
            }
            .status-unavailable {
                @apply bg-danger/10 text-danger;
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
                    <a href="admin10_dashboard.php" class="text-neutral hover:text-primary mr-6 transition-base">
                        <i class="fa fa-angle-left mr-1"></i> 返回控制台
                    </a>
                    <h1 class="text-2xl font-bold text-primary flex items-center">
                        <i class="fa fa-building-o mr-2"></i>教室信息管理
                    </h1>
                </div>
                <div class="flex items-center text-neutral">
                    <span class="mr-4"><i class="fa fa-university"></i> 
                        <?php echo htmlspecialchars($campusName ?? '未分配校区'); ?>
                    </span>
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
                    <h2 class="text-xl font-semibold">
                        <?php echo htmlspecialchars($campusName ?? '校区'); ?>教室列表
                    </h2>
                    <!-- 添加按钮：仅当校区有效时显示 -->
                    <?php if ($currentCampusId > 0 && empty($error)): ?>
                        <button id="addClassroomBtn" class="btn btn-primary flex items-center">
                            <i class="fa fa-plus mr-2"></i> 添加教室
                        </button>
                    <?php endif; ?>
                </div>

                <!-- 错误提示 -->
                <?php if ($error): ?>
                    <div class="bg-danger/10 border border-danger/20 text-danger px-4 py-3 rounded mb-4 flex items-center">
                        <i class="fa fa-exclamation-circle mr-2"></i>
                        <span><?php echo $error; ?></span>
                    </div>
                <?php endif; ?>

                <!-- 教室表格 -->
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">ID</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">教室名称</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">状态</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">备注</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">操作</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php if (empty($classrooms)): ?>
                                <tr>
                                    <td colspan="5" class="px-6 py-10 text-center text-neutral">
                                        <div class="flex flex-col items-center">
                                            <i class="fa fa-building-o text-4xl mb-2"></i>
                                            <p>暂无教室数据</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($classrooms as $classroom): ?>
                                    <tr class="hover:bg-gray-50 transition-base">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium"><?php echo $classroom['id']; ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm"><?php echo htmlspecialchars($classroom['classroomName']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span class="status-tag <?php echo $classroom['availableOrNot'] ? 'status-available' : 'status-unavailable'; ?>">
                                                <?php echo $classroom['availableOrNot'] ? '可用' : '不可用'; ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-neutral"><?php echo htmlspecialchars($classroom['remark'] ?? '-'); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <button class="edit-classroom-btn text-primary hover:text-primary/80 mr-4 transition-base"
                                                    data-id="<?php echo $classroom['id']; ?>"
                                                    data-name="<?php echo htmlspecialchars($classroom['classroomName']); ?>"
                                                    data-available="<?php echo $classroom['availableOrNot']; ?>"
                                                    data-remark="<?php echo htmlspecialchars($classroom['remark'] ?? ''); ?>">
                                                <i class="fa fa-pencil"></i> 编辑
                                            </button>
                                            <button class="delete-classroom-btn text-danger hover:text-danger/80 transition-base"
                                                    data-id="<?php echo $classroom['id']; ?>"
                                                    data-name="<?php echo htmlspecialchars($classroom['classroomName']); ?>">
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
		<footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
			<div class="container mx-auto px-4 text-center text-gray-500 text-sm">
			   <?php include '../public/copyright.php'; ?>
			</div>
		</footer>
    </div>

    <!-- 1. 添加/编辑教室弹窗 -->
    <div id="classroomModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层：独立遮罩 -->
        <div class="modal-backdrop"></div>
        <!-- 内容层：承载表单 -->
        <div id="modalContent" class="bg-white rounded-lg shadow-xl modal-content transform transition-base scale-95 opacity-0">
            <div class="p-6">
                <div class="flex justify-between items-center mb-4">
                    <h3 id="modalTitle" class="text-lg font-semibold">添加教室</h3>
                    <button id="closeModal" class="text-neutral hover:text-gray-800 transition-base">
                        <i class="fa fa-times text-xl"></i>
                    </button>
                </div>

                <form id="classroomForm">
                    <input type="hidden" id="classroomId">
                    
                    <div class="mb-4">
                        <label for="classroomName" class="block text-sm font-medium text-gray-700 mb-1">
                            教室名称 <span class="text-danger">*</span>
                        </label>
                        <input type="text" id="classroomName" name="classroomName" 
                               class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                               placeholder="例如：一号教室、苹果教室" required>
                    </div>
                    
                    <!-- 校区信息仅展示，不允许修改 -->
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">
                            所属校区
                        </label>
                        <div class="w-full px-3 py-2 border border-gray-300 rounded-md bg-gray-50">
                            <?php echo htmlspecialchars($campusName ?? '未分配校区'); ?>
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <label class="flex items-center">
                            <input type="checkbox" id="availableOrNot" name="availableOrNot" 
                                   class="w-4 h-4 text-primary border-gray-300 rounded focus:ring-primary"
                                   checked>
                            <span class="ml-2 text-sm text-gray-700">教室可用</span>
                        </label>
                    </div>
                    
                    <div class="mb-6">
                        <label for="classroomRemark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                        <textarea id="classroomRemark" name="classroomRemark" rows="3" 
                                  class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                  placeholder="请输入备注信息（可选）"></textarea>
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

    <!-- 2. 删除确认弹窗 -->
    <div id="deleteModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="modal-backdrop"></div>
        <div id="deleteModalContent" class="bg-white rounded-lg shadow-xl modal-content p-6 transform transition-base scale-95 opacity-0">
            <div class="text-center mb-4">
                <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-danger/10 text-danger mb-4">
                    <i class="fa fa-exclamation-triangle text-3xl"></i>
                </div>
                <h3 class="text-lg font-semibold mb-2">确认删除</h3>
                <p id="deleteMsg" class="text-neutral">您确定要删除该教室吗？</p>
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
            addBtn: document.getElementById('addClassroomBtn'),
            classroomModal: document.getElementById('classroomModal'),
            modalContent: document.getElementById('modalContent'),
            closeModal: document.getElementById('closeModal'),
            cancelModal: document.getElementById('cancelModal'),
            classroomForm: document.getElementById('classroomForm'),
            modalTitle: document.getElementById('modalTitle'),
            classroomId: document.getElementById('classroomId'),
            classroomName: document.getElementById('classroomName'),
            availableOrNot: document.getElementById('availableOrNot'),
            classroomRemark: document.getElementById('classroomRemark'),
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
        if (dom.addBtn) {
            dom.addBtn.addEventListener('click', () => {
                dom.modalTitle.textContent = '添加教室';
                dom.classroomForm.reset();
                dom.classroomId.value = '';
                dom.availableOrNot.checked = true; // 默认可用
                showModal(dom.classroomModal, dom.modalContent);
            });
        }
        
        // 2. 关闭添加/编辑弹窗
        dom.closeModal.addEventListener('click', () => {
            hideModal(dom.classroomModal, dom.modalContent);
        });
        dom.cancelModal.addEventListener('click', () => {
            hideModal(dom.classroomModal, dom.modalContent);
        });
        
        // 3. 打开编辑弹窗
        document.addEventListener('click', (e) => {
            if (e.target.closest('.edit-classroom-btn')) {
                const btn = e.target.closest('.edit-classroom-btn');
                dom.classroomId.value = btn.getAttribute('data-id');
                dom.classroomName.value = btn.getAttribute('data-name');
                dom.availableOrNot.checked = btn.getAttribute('data-available') === '1';
                dom.classroomRemark.value = btn.getAttribute('data-remark');
                dom.modalTitle.textContent = '编辑教室';
                showModal(dom.classroomModal, dom.modalContent);
            }
        });
        
        // 4. 打开删除确认弹窗
        document.addEventListener('click', (e) => {
            if (e.target.closest('.delete-classroom-btn')) {
                const btn = e.target.closest('.delete-classroom-btn');
                currentDeleteId = btn.getAttribute('data-id');
                dom.deleteMsg.textContent = `您确定要删除教室"${btn.getAttribute('data-name')}"吗？`;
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
                
                fetch('admin10_classroom_info.php', {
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
        dom.classroomForm.addEventListener('submit', (e) => {
            e.preventDefault();
            
            const id = dom.classroomId.value;
            const name = dom.classroomName.value.trim();
            const available = dom.availableOrNot.checked ? 1 : 0;
            const remark = dom.classroomRemark.value.trim();
            
            if (!name) {
                showToast('教室名称不能为空', false);
                return;
            }
            
            const formData = new FormData();
            formData.append('action', id ? 'update' : 'add');
            formData.append('classroomName', name);
            formData.append('availableOrNot', available);
            formData.append('remark', remark);
            
            if (id) formData.append('id', id);
            
            fetch('admin10_classroom_info.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    hideModal(dom.classroomModal, dom.modalContent);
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
                if (!dom.classroomModal.classList.contains('hidden')) {
                    hideModal(dom.classroomModal, dom.modalContent);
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
    