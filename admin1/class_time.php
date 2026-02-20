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

// 优先处理AJAX请求（减少数据库连接时间，提升性能）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $response = ['success' => false, 'message' => ''];
    $action = $_POST['action'];
    
    try {
        // 通用验证：校区ID与时间格式
        $validateTime = function($start, $end) {
            if (empty($start) || empty($end)) throw new Exception("开始时间和结束时间不能为空");
            if (strtotime($start) >= strtotime($end)) throw new Exception("结束时间必须大于开始时间");
            return true;
        };

        switch ($action) {
            // 添加班次
            case 'add':
                $classSchedule = trim($_POST['classSchedule']);
                $startTime = trim($_POST['startTime']);
                $endTime = trim($_POST['endTime']);
                $campusId = intval($_POST['campusId']);
                $remark = trim($_POST['remark'] ?? '');
                
                // 前端已做非空验证，后端二次确认
                if (empty($classSchedule)) throw new Exception("班次名称不能为空");
                if ($campusId <= 0) throw new Exception("请选择所属校区");
                $validateTime($startTime, $endTime);
                
                // 验证班次名称唯一性（同一校区内不重复）
                $stmt = $conn->prepare("SELECT Id FROM class_time WHERE classSchedule = ? AND campusId = ? LIMIT 1");
                $stmt->bind_param("si", $classSchedule, $campusId);
                $stmt->execute();
                $result = $stmt->get_result();
                if ($result->num_rows > 0) throw new Exception("该校区下已存在同名班次");
                $stmt->close();
                
                // 插入数据
                $stmt = $conn->prepare("INSERT INTO class_time (classSchedule, startTime, endTime, campusId, remark) VALUES (?, ?, ?, ?, ?)");
                $stmt->bind_param("sssis", $classSchedule, $startTime, $endTime, $campusId, $remark);
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "班次添加成功";
                } else {
                    throw new Exception("添加失败：" . $stmt->error);
                }
                $stmt->close();
                break;

            // 修改班次
            case 'update':
                $id = intval($_POST['id']);
                $classSchedule = trim($_POST['classSchedule']);
                $startTime = trim($_POST['startTime']);
                $endTime = trim($_POST['endTime']);
                $campusId = intval($_POST['campusId']);
                $remark = trim($_POST['remark'] ?? '');
                
                if ($id <= 0) throw new Exception("无效的班次ID");
                if (empty($classSchedule)) throw new Exception("班次名称不能为空");
                if ($campusId <= 0) throw new Exception("请选择所属校区");
                $validateTime($startTime, $endTime);
                
                // 验证唯一性（排除当前ID）
                $stmt = $conn->prepare("SELECT Id FROM class_time WHERE classSchedule = ? AND campusId = ? AND Id != ? LIMIT 1");
                $stmt->bind_param("sii", $classSchedule, $campusId, $id);
                $stmt->execute();
                $result = $stmt->get_result();
                if ($result->num_rows > 0) throw new Exception("该校区下已存在同名班次");
                $stmt->close();
                
                // 更新数据
                $stmt = $conn->prepare("UPDATE class_time SET classSchedule = ?, startTime = ?, endTime = ?, campusId = ?, remark = ? WHERE Id = ?");
                $stmt->bind_param("sssisi", $classSchedule, $startTime, $endTime, $campusId, $remark, $id);
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "班次更新成功";
                } else {
                    throw new Exception("更新失败：" . $stmt->error);
                }
                $stmt->close();
                break;

            // 删除班次
            case 'delete':
                $id = intval($_POST['id']);
                if ($id <= 0) throw new Exception("无效的班次ID");
                
                $stmt = $conn->prepare("DELETE FROM class_time WHERE Id = ?");
                $stmt->bind_param("i", $id);
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "班次删除成功";
                } else {
                    throw new Exception("删除失败：" . $stmt->error);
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

// 加载页面数据（仅加载必要数据，提升性能）
$campusList = []; // 校区列表（用于下拉选择）
$classTimeList = []; // 班次列表（用于表格显示）
$error = '';

try {
    // 1. 获取校区列表（关联外键使用）
    $campusStmt = $conn->query("SELECT id, campusName FROM campus_info WHERE isHide = 0 ORDER BY id ASC");
    if ($campusStmt) {
        while ($row = $campusStmt->fetch_assoc()) {
            $campusList[] = $row;
        }
        $campusStmt->free();
    } else {
        throw new Exception("获取校区数据失败：" . $conn->error);
    }

    // 2. 获取班次列表（关联校区名称）
    $classStmt = $conn->query("
        SELECT ct.*, ci.campusName 
        FROM class_time ct 
        LEFT JOIN campus_info ci ON ct.campusId = ci.id 
        ORDER BY ct.campusId ASC, ct.startTime ASC
    ");
    if ($classStmt) {
        while ($row = $classStmt->fetch_assoc()) {
            $classTimeList[] = $row;
        }
        $classStmt->free();
    } else {
        throw new Exception("获取班次数据失败：" . $conn->error);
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
    <title>班次时间管理</title>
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
            /* 弹窗核心样式 - 遵循规则 */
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
                max-width: 500px !important;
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
        }
    </style>
</head>
<body class="bg-gray-50 font-sans min-h-screen flex flex-col">
    <!-- 顶部导航（含返回控制台链接） -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4 py-3 flex items-center justify-between">
            <div class="flex items-center space-x-4">
                <!-- 返回1级管理员控制台 -->
                <a href="admin1_dashboard.php" class="text-neutral hover:text-primary transition-base flex items-center">
                    <i class="fa fa-angle-left mr-1"></i> 返回控制台
                </a>
                <div class="flex items-center">
                    <i class="fa fa-clock-o text-primary text-2xl mr-2"></i>
                    <h1 class="text-xl font-semibold text-dark">班次时间管理</h1>
                </div>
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
    <main class="flex-grow container mx-auto px-4 pt-20 pb-24">
        <!-- 操作区 -->
        <div class="bg-white rounded-lg p-4 mb-6 shadow-sm flex justify-between items-center">
            <h2 class="text-lg font-semibold text-dark">班次列表</h2>
            <button id="addBtn" class="btn btn-primary flex items-center">
                <i class="fa fa-plus mr-2"></i> 添加班次
            </button>
        </div>

        <!-- 错误提示 -->
        <?php if ($error): ?>
            <div class="bg-danger/10 border border-danger/20 text-danger px-4 py-3 rounded mb-6 flex items-center">
                <i class="fa fa-exclamation-circle mr-2"></i>
                <span><?php echo $error; ?></span>
            </div>
        <?php endif; ?>

        <!-- 班次表格 -->
        <div class="bg-white rounded-lg shadow-sm overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">ID</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">所属校区</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">班次名称</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">开始时间</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">结束时间</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">备注</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($classTimeList)): ?>
                            <tr>
                                <td colspan="7" class="px-6 py-10 text-center text-neutral">
                                    <div class="flex flex-col items-center">
                                        <i class="fa fa-calendar-o text-4xl mb-2"></i>
                                        <p>暂无班次数据</p>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($classTimeList as $item): ?>
                                <tr class="hover:bg-gray-50 transition-base">
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium"><?php echo $item['Id']; ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm"><?php echo htmlspecialchars($item['campusName'] ?? '未知校区'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm"><?php echo htmlspecialchars($item['classSchedule']); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm"><?php echo $item['startTime']; ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm"><?php echo $item['endTime']; ?></td>
                                    <td class="px-6 py-4 text-sm text-neutral"><?php echo htmlspecialchars($item['remark'] ?? '-'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm">
                                        <button class="edit-btn text-primary hover:text-primary/80 mr-4 transition-base"
                                                data-id="<?php echo $item['Id']; ?>"
                                                data-campusid="<?php echo $item['campusId']; ?>"
                                                data-schedule="<?php echo htmlspecialchars($item['classSchedule']); ?>"
                                                data-start="<?php echo $item['startTime']; ?>"
                                                data-end="<?php echo $item['endTime']; ?>"
                                                data-remark="<?php echo htmlspecialchars($item['remark'] ?? ''); ?>">
                                            <i class="fa fa-pencil"></i> 编辑
                                        </button>
                                        <button class="delete-btn text-danger hover:text-danger/80 transition-base"
                                                data-id="<?php echo $item['Id']; ?>"
                                                data-schedule="<?php echo htmlspecialchars($item['classSchedule']); ?>">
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
        <div class="container mx-auto px-4 text-center text-neutral text-sm">
            <?php include '../public/copyright.php'; ?>
        </div>
    </footer>

    <!-- 添加/编辑弹窗（遵循规则：背景层+内容层分离） -->
    <div id="classModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <!-- 背景层 -->
        <div class="modal-backdrop"></div>
        <!-- 内容层 -->
        <div id="modalContent" class="bg-white rounded-lg shadow-xl modal-content transform transition-base scale-95 opacity-0">
            <div class="p-6">
                <div class="flex justify-between items-center mb-4">
                    <h3 id="modalTitle" class="text-lg font-semibold">添加班次</h3>
                    <button id="closeModal" class="text-neutral hover:text-gray-800 transition-base">
                        <i class="fa fa-times text-xl"></i>
                    </button>
                </div>

                <form id="classForm">
                    <input type="hidden" id="classId">
                    
                    <!-- 校区选择 -->
                    <div class="mb-4">
                        <label for="campusId" class="block text-sm font-medium text-gray-700 mb-1">
                            所属校区 <span class="text-danger">*</span>
                        </label>
                        <select id="campusId" name="campusId" 
                                class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                required>
                            <option value="">请选择校区</option>
                            <?php foreach ($campusList as $campus): ?>
                                <option value="<?php echo $campus['id']; ?>">
                                    <?php echo htmlspecialchars($campus['campusName']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <!-- 班次名称 -->
                    <div class="mb-4">
                        <label for="classSchedule" class="block text-sm font-medium text-gray-700 mb-1">
                            班次名称 <span class="text-danger">*</span>
                        </label>
                        <input type="text" id="classSchedule" name="classSchedule" 
                               class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                               placeholder="例如：上午第一节课" required>
                    </div>
                    
                    <!-- 时间选择（开始+结束） -->
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div>
                            <label for="startTime" class="block text-sm font-medium text-gray-700 mb-1">
                                开始时间 <span class="text-danger">*</span>
                            </label>
                            <input type="time" id="startTime" name="startTime" 
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                   required>
                        </div>
                        <div>
                            <label for="endTime" class="block text-sm font-medium text-gray-700 mb-1">
                                结束时间 <span class="text-danger">*</span>
                            </label>
                            <input type="time" id="endTime" name="endTime" 
                                   class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                   required>
                            <p id="timeError" class="text-danger text-xs mt-1 hidden">结束时间必须大于开始时间</p>
                        </div>
                    </div>
                    
                    <!-- 备注 -->
                    <div class="mb-6">
                        <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                        <textarea id="remark" name="remark" rows="2" 
                                  class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                  placeholder="请输入备注信息（可选）"></textarea>
                    </div>
                    
                    <!-- 操作按钮 -->
                    <div class="flex justify-end space-x-3">
                        <button type="button" id="cancelModal" class="btn btn-secondary">取消</button>
                        <button type="submit" class="btn btn-primary">保存</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- 提示消息 -->
    <div id="toast" class="fixed top-20 right-4 z-60 px-6 py-3 rounded-md shadow-lg transform transition-base translate-x-full opacity-0 flex items-center max-w-xs">
        <i id="toastIcon" class="mr-2 text-xl"></i>
        <span id="toastText"></span>
    </div>

    <script>
        // DOM元素缓存（减少重复查询，提升性能）
        const dom = {
            addBtn: document.getElementById('addBtn'),
            classModal: document.getElementById('classModal'),
            modalContent: document.getElementById('modalContent'),
            modalTitle: document.getElementById('modalTitle'),
            closeModal: document.getElementById('closeModal'),
            cancelModal: document.getElementById('cancelModal'),
            classForm: document.getElementById('classForm'),
            classId: document.getElementById('classId'),
            campusId: document.getElementById('campusId'),
            classSchedule: document.getElementById('classSchedule'),
            startTime: document.getElementById('startTime'),
            endTime: document.getElementById('endTime'),
            timeError: document.getElementById('timeError'),
            remark: document.getElementById('remark'),
            toast: document.getElementById('toast'),
            toastIcon: document.getElementById('toastIcon'),
            toastText: document.getElementById('toastText')
        };

        let currentDeleteId = null;

        /**
         * 显示弹窗（遵循规则：禁止页面滚动+动画）
         */
        function showModal() {
            dom.classModal.classList.remove('hidden');
            dom.classModal.classList.add('flex');
            document.body.classList.add('overflow-hidden'); // 禁止页面滚动
            requestAnimationFrame(() => {
                dom.modalContent.classList.remove('scale-95', 'opacity-0');
                dom.modalContent.classList.add('scale-100', 'opacity-100');
            });
        }

        /**
         * 关闭弹窗（遵循规则：恢复页面滚动+动画）
         */
        function closeModal() {
            dom.modalContent.classList.remove('scale-100', 'opacity-100');
            dom.modalContent.classList.add('scale-95', 'opacity-0');
            document.body.classList.remove('overflow-hidden'); // 恢复页面滚动
            setTimeout(() => {
                dom.classModal.classList.add('hidden');
                dom.classModal.classList.remove('flex');
                dom.timeError.classList.add('hidden'); // 隐藏时间错误提示
            }, 300);
        }

        /**
         * 显示提示消息
         */
        function showToast(message, isSuccess = true) {
            dom.toastText.textContent = message;
            dom.toastIcon.className = isSuccess 
                ? 'fa fa-check-circle mr-2 text-xl text-success' 
                : 'fa fa-times-circle mr-2 text-xl text-danger';
            
            dom.toast.className = `fixed top-20 right-4 z-60 px-6 py-3 rounded-md shadow-lg transform transition-base flex items-center max-w-xs ${
                isSuccess ? 'bg-success/10 text-success' : 'bg-danger/10 text-danger'
            }`;
            
            requestAnimationFrame(() => {
                dom.toast.classList.remove('translate-x-full', 'opacity-0');
            });
            
            setTimeout(() => {
                dom.toast.classList.add('translate-x-full', 'opacity-0');
            }, 3000);
        }

        /**
         * 验证时间合法性（前端二次验证）
         */
        function validateTime() {
            const start = dom.startTime.value;
            const end = dom.endTime.value;
            if (start && end && new Date(`2000-01-01 ${start}`) >= new Date(`2000-01-01 ${end}`)) {
                dom.timeError.classList.remove('hidden');
                return false;
            }
            dom.timeError.classList.add('hidden');
            return true;
        }

        // 1. 打开添加弹窗
        dom.addBtn.addEventListener('click', () => {
            dom.modalTitle.textContent = '添加班次';
            dom.classForm.reset();
            dom.classId.value = '';
            showModal();
        });

        // 2. 打开编辑弹窗（事件委托）
        document.addEventListener('click', (e) => {
            if (e.target.closest('.edit-btn')) {
                const btn = e.target.closest('.edit-btn');
                dom.modalTitle.textContent = '编辑班次';
                dom.classId.value = btn.getAttribute('data-id');
                dom.campusId.value = btn.getAttribute('data-campusid');
                dom.classSchedule.value = btn.getAttribute('data-schedule');
                dom.startTime.value = btn.getAttribute('data-start');
                dom.endTime.value = btn.getAttribute('data-end');
                dom.remark.value = btn.getAttribute('data-remark');
                showModal();
            }
        });

        // 3. 关闭弹窗（×按钮+取消按钮）
        dom.closeModal.addEventListener('click', closeModal);
        dom.cancelModal.addEventListener('click', closeModal);

        // 4. 时间选择实时验证
        dom.startTime.addEventListener('change', validateTime);
        dom.endTime.addEventListener('change', validateTime);

        // 5. 表单提交（添加/编辑）
        dom.classForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (!validateTime()) return; // 时间验证不通过则不提交

            const id = dom.classId.value;
            const action = id ? 'update' : 'add';
            const formData = new FormData();
            
            // 组装表单数据
            formData.append('action', action);
            formData.append('classSchedule', dom.classSchedule.value.trim());
            formData.append('startTime', dom.startTime.value);
            formData.append('endTime', dom.endTime.value);
            formData.append('campusId', dom.campusId.value);
            formData.append('remark', dom.remark.value.trim());
            if (id) formData.append('id', id);

            try {
                const response = await fetch('class_time.php', {
                    method: 'POST',
                    body: formData
                });
                const res = await response.json();
                
                if (res.success) {
                    showToast(res.message);
                    closeModal();
                    setTimeout(() => window.location.reload(), 1000);
                } else {
                    showToast(res.message, false);
                }
            } catch (error) {
                showToast('网络错误，请重试', false);
                console.error('提交失败：', error);
            }
        });

        // 6. 删除班次（事件委托）
        document.addEventListener('click', async (e) => {
            if (e.target.closest('.delete-btn')) {
                const btn = e.target.closest('.delete-btn');
                currentDeleteId = btn.getAttribute('data-id');
                const schedule = btn.getAttribute('data-schedule');
                
                if (confirm(`确定要删除班次"${schedule}"吗？`)) {
                    try {
                        const response = await fetch('class_time.php', {
                            method: 'POST',
                            body: new URLSearchParams({
                                'action': 'delete',
                                'id': currentDeleteId
                            })
                        });
                        const res = await response.json();
                        
                        if (res.success) {
                            showToast(res.message);
                            setTimeout(() => window.location.reload(), 1000);
                        } else {
                            showToast(res.message, false);
                        }
                    } catch (error) {
                        showToast('网络错误，请重试', false);
                        console.error('删除失败：', error);
                    }
                    currentDeleteId = null;
                }
            }
        });

        // 7. ESC键关闭弹窗（遵循规则：仅弹窗显示时生效）
        document.addEventListener('keydown', (e) => {
            if (e.keyCode === 27 && !dom.classModal.classList.contains('hidden')) {
                closeModal();
            }
        });

        // 8. 阻止弹窗内容区事件冒泡（避免误触背景关闭）
        dom.modalContent.addEventListener('click', (e) => {
            e.stopPropagation();
        });
    </script>
</body>
</html>