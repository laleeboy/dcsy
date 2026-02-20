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

// 处理删除操作：仅允许删除adminTypeNo > 1的类型
if (isset($_POST['action']) && $_POST['action'] == 'delete' && isset($_POST['id'])) {
    $id = intval($_POST['id']);
    $response = ['status' => 'error', 'msg' => '删除失败'];

    // 1. 先查询该类型的adminTypeNo，判断是否允许删除
    $checkStmt = $conn->prepare("SELECT adminTypeNo FROM admin_type WHERE id = ?");
    $checkStmt->bind_param("i", $id);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    $typeData = $checkResult->fetch_assoc();
    $checkStmt->close();

    if ($typeData && $typeData['adminTypeNo'] > 1) {
        // 2. 允许删除，执行删除
        $delStmt = $conn->prepare("DELETE FROM admin_type WHERE id = ?");
        $delStmt->bind_param("i", $id);
        if ($delStmt->execute()) {
            $response = ['status' => 'success', 'msg' => '删除成功'];
        } else {
            $response['msg'] = '删除失败：' . $conn->error;
        }
        $delStmt->close();
    } else {
        $response['msg'] = '禁止删除：仅可删除adminTypeNo > 1的类型';
    }

    echo json_encode($response);
    $conn->close();
    exit();
}

// 处理添加操作：仅允许添加adminTypeNo > 1的类型，且保证编号唯一
if (isset($_POST['action']) && $_POST['action'] == 'add') {
    // 从$_POST直接获取参数
    $adminTypeNo = intval($_POST['adminTypeNo']);
    $adminTypeName = trim($_POST['adminTypeName']);
    $remark = trim($_POST['remark']);
    $response = ['status' => 'error', 'msg' => '添加失败'];

    // 1. 基础验证
    if (empty($adminTypeName)) {
        $response['msg'] = '类型名称不能为空';
        echo json_encode($response);
        $conn->close();
        exit();
    }
    if ($adminTypeNo <= 1) {
        $response['msg'] = '禁止添加：adminTypeNo必须大于1';
        echo json_encode($response);
        $conn->close();
        exit();
    }

    // 2. 验证adminTypeNo唯一性
    $checkStmt = $conn->prepare("SELECT id FROM admin_type WHERE adminTypeNo = ?");
    $checkStmt->bind_param("i", $adminTypeNo);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    if ($checkResult->num_rows > 0) {
        $response['msg'] = '添加失败：该管理员编号已存在';
        $checkStmt->close();
        echo json_encode($response);
        $conn->close();
        exit();
    }
    $checkStmt->close();

    // 3. 执行添加
    $addStmt = $conn->prepare("INSERT INTO admin_type (adminTypeNo, adminTypeName, remark) VALUES (?, ?, ?)");
    $addStmt->bind_param("iss", $adminTypeNo, $adminTypeName, $remark);
    if ($addStmt->execute()) {
        $response = ['status' => 'success', 'msg' => '添加成功'];
    } else {
        $response['msg'] = '添加失败：' . $conn->error;
    }
    $addStmt->close();
    $conn->close();
    echo json_encode($response);
    exit();
}

// 处理更新操作：仅允许更新adminTypeNo > 1的类型，且编号唯一
if (isset($_POST['action']) && $_POST['action'] == 'update') {
    // 从$_POST直接获取参数
    $id = intval($_POST['id']);
    $adminTypeNo = intval($_POST['adminTypeNo']);
    $adminTypeName = trim($_POST['adminTypeName']);
    $remark = trim($_POST['remark']);
    $response = ['status' => 'error', 'msg' => '更新失败'];

    // 1. 基础验证
    if (empty($adminTypeName) || $id <= 0) {
        $response['msg'] = '数据不完整';
        echo json_encode($response);
        $conn->close();
        exit();
    }
    if ($adminTypeNo <= 1) {
        $response['msg'] = '禁止更新：adminTypeNo必须大于1';
        echo json_encode($response);
        $conn->close();
        exit();
    }

    // 2. 先查询原类型数据
    $checkStmt = $conn->prepare("SELECT adminTypeNo FROM admin_type WHERE id = ?");
    $checkStmt->bind_param("i", $id);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    $originalData = $checkResult->fetch_assoc();
    $checkStmt->close();

    if (!$originalData) {
        $response['msg'] = '更新失败：该类型不存在';
        echo json_encode($response);
        $conn->close();
        exit();
    }
    if ($originalData['adminTypeNo'] <= 1) {
        $response['msg'] = '禁止更新：0级/1级类型不可修改';
        echo json_encode($response);
        $conn->close();
        exit();
    }

    // 3. 验证adminTypeNo唯一性
    if ($originalData['adminTypeNo'] != $adminTypeNo) {
        $uniqueStmt = $conn->prepare("SELECT id FROM admin_type WHERE adminTypeNo = ? AND id != ?");
        $uniqueStmt->bind_param("ii", $adminTypeNo, $id);
        $uniqueStmt->execute();
        $uniqueResult = $uniqueStmt->get_result();
        if ($uniqueResult->num_rows > 0) {
            $response['msg'] = '更新失败：该管理员编号已存在';
            $uniqueStmt->close();
            echo json_encode($response);
            $conn->close();
            exit();
        }
        $uniqueStmt->close();
    }

    // 4. 执行更新
    $updateStmt = $conn->prepare("UPDATE admin_type SET adminTypeNo = ?, adminTypeName = ?, remark = ? WHERE id = ?");
    $updateStmt->bind_param("issi", $adminTypeNo, $adminTypeName, $remark, $id);
    if ($updateStmt->execute()) {
        $response = ['status' => 'success', 'msg' => '更新成功'];
    } else {
        $response['msg'] = '更新失败：' . $conn->error;
    }
    $updateStmt->close();
    $conn->close();
    echo json_encode($response);
    exit();
}

// 获取单个类型信息（用于编辑）
if (isset($_GET['action']) && $_GET['action'] == 'get' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    $stmt = $conn->prepare("SELECT id, adminTypeNo, adminTypeName, remark FROM admin_type WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $result = $stmt->get_result();
    $data = $result->fetch_assoc();
    $stmt->close();
    $conn->close();
    echo json_encode($data ?: ['status' => 'error', 'msg' => '数据不存在']);
    exit();
}

// 获取所有可管理的类型（仅adminTypeNo > 1）
$adminTypes = [];
$stmt = $conn->prepare("SELECT id, adminTypeNo, adminTypeName, remark FROM admin_type WHERE adminTypeNo > 1 ORDER BY adminTypeNo ASC");
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $adminTypes[] = $row;
}
$stmt->close();
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>管理员类型管理</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    <script>
        // Tailwind配置：复用系统配色
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#165DFF',
                        success: '#52C41A',
                        danger: '#FF4D4F',
                        neutral: '#8C8C8C',
                        light: '#F5F5F5'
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
            .modal-backdrop {
                backdrop-filter: blur(2px);
                z-index: 9998;
            }
            .modal-container {
                z-index: 9999;
            }
            .modal-content {
                position: relative;
                width: 100%;
                max-width: 500px;
                max-height: 90vh;
                overflow-y: auto;
            }
        }
    </style>
</head>
<body class="bg-gray-50 min-h-screen">
    <!-- 顶部导航 -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4 py-3 flex items-center justify-between">
            <div class="flex items-center space-x-4">
                <!-- 返回1级管理员控制台 -->
                <a href="admin1_dashboard.php" class="text-gray-600 hover:text-primary transition-colors duration-200 flex items-center">
                    <i class="fa fa-home mr-1"></i>
                    <span>返回控制台</span>
                </a>
                <!-- 页面标题 -->
                <div class="flex items-center space-x-2">
                    <i class="fa fa-user-tag text-primary text-2xl"></i>
                    <h1 class="text-xl font-semibold text-gray-900">管理员类型管理</h1>
                </div>
            </div>
            <!-- 管理员信息 -->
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
        <!-- 操作按钮区：添加按钮 -->
        <div class="bg-white rounded-lg p-4 mb-6 shadow-sm flex justify-end">
            <button id="addBtn" class="bg-primary hover:bg-primary/90 text-white px-4 py-2 rounded-md transition-all duration-200 flex items-center">
                <i class="fa fa-plus mr-2"></i>
                <span>添加管理员类型</span>
            </button>
        </div>

        <!-- 数据表格：仅展示adminTypeNo > 1的类型 -->
        <div class="bg-white rounded-lg shadow-sm overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">ID</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">管理员编号</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">类型名称</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">备注</th>
                            <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        <?php if (empty($adminTypes)): ?>
                            <tr>
                                <td colspan="5" class="px-6 py-10 text-center text-gray-500">
                                    <i class="fa fa-inbox text-3xl mb-2"></i>
                                    <p>暂无可管理的管理员类型数据</p>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($adminTypes as $type): ?>
                                <tr class="hover:bg-gray-50 transition-colors duration-150">
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo $type['id']; ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo $type['adminTypeNo']; ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900"><?php echo htmlspecialchars($type['adminTypeName']); ?></td>
                                    <td class="px-6 py-4 text-sm text-gray-500"><?php echo htmlspecialchars($type['remark'] ?? '-'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                        <button class="edit-btn text-primary hover:text-primary/80 mr-4 transition-colors duration-200" 
                                                data-id="<?php echo $type['id']; ?>" 
                                                data-no="<?php echo $type['adminTypeNo']; ?>">
                                            <i class="fa fa-pencil mr-1"></i>编辑
                                        </button>
                                        <button class="delete-btn text-danger hover:text-danger/80 transition-colors duration-200" 
                                                data-id="<?php echo $type['id']; ?>" 
                                                data-name="<?php echo htmlspecialchars($type['adminTypeName']); ?>">
                                            <i class="fa fa-trash mr-1"></i>删除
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

    <!-- 添加/编辑弹窗：核心修复 - 确保弹窗内可操作而外部不可操作 -->
    <div id="modal" class="fixed inset-0 z-9999 hidden">
        <!-- 背景遮罩层：阻止点击穿透到背景内容 -->
        <div class="absolute inset-0 bg-black bg-opacity-50 modal-backdrop" onclick="event.stopPropagation();"></div>
        
        <!-- 弹窗容器：居中显示 -->
        <div class="modal-container fixed inset-0 flex items-center justify-center p-4">
            <!-- 弹窗内容：确保可交互 -->
            <div class="bg-white rounded-lg shadow-xl modal-content transform transition-all duration-300 scale-95 opacity-0" id="modalContent">
                <div class="p-5 border-b border-gray-200 flex justify-between items-center">
                    <h3 id="modalTitle" class="text-lg font-semibold text-gray-900">添加管理员类型</h3>
                    <button id="closeModal" class="text-gray-400 hover:text-gray-500">
                        <i class="fa fa-times text-xl"></i>
                    </button>
                </div>
                <div class="p-5">
                    <form id="modalForm">
                        <input type="hidden" id="typeId" name="id">
                        <!-- 管理员编号 -->
                        <div class="mb-4">
                            <label for="adminTypeNo" class="block text-sm font-medium text-gray-700 mb-1">管理员编号 <span class="text-danger">*</span></label>
                            <input type="number" id="adminTypeNo" name="adminTypeNo" min="2" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200" placeholder="请输入大于1的编号（如12、13）">
                            <p class="text-xs text-gray-500 mt-1">提示：编号必须大于1，且不可重复</p>
                        </div>
                        <!-- 类型名称 -->
                        <div class="mb-4">
                            <label for="adminTypeName" class="block text-sm font-medium text-gray-700 mb-1">类型名称 <span class="text-danger">*</span></label>
                            <input type="text" id="adminTypeName" name="adminTypeName" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200" placeholder="如：助教、教务员">
                        </div>
                        <!-- 备注 -->
                        <div class="mb-5">
                            <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                            <textarea id="remark" name="remark" rows="2" class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary transition-colors duration-200" placeholder="请输入备注信息（可选）"></textarea>
                        </div>
                        <!-- 操作按钮 -->
                        <div class="flex justify-end space-x-3">
                            <button type="button" id="cancelBtn" class="px-4 py-2 border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50 transition-colors duration-200">取消</button>
                            <button type="submit" class="px-4 py-2 bg-primary text-white rounded-md hover:bg-primary/90 transition-colors duration-200">保存</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- 提示消息 -->
    <div id="toast" class="fixed top-20 right-4 z-9999 px-4 py-3 rounded-md shadow-lg transform transition-all duration-300 translate-x-full opacity-0 flex items-center">
        <i id="toastIcon" class="mr-2"></i>
        <span id="toastMessage"></span>
    </div>

    <script>
        // DOM元素缓存
        const modal = document.getElementById('modal');
        const modalContent = document.getElementById('modalContent');
        const modalTitle = document.getElementById('modalTitle');
        const modalForm = document.getElementById('modalForm');
        const addBtn = document.getElementById('addBtn');
        const closeModal = document.getElementById('closeModal');
        const cancelBtn = document.getElementById('cancelBtn');
        const toast = document.getElementById('toast');
        const toastIcon = document.getElementById('toastIcon');
        const toastMessage = document.getElementById('toastMessage');
        // 表单元素
        const typeIdInput = document.getElementById('typeId');
        const adminTypeNoInput = document.getElementById('adminTypeNo');
        const adminTypeNameInput = document.getElementById('adminTypeName');
        const remarkInput = document.getElementById('remark');

        // 打开弹窗：确保弹窗内可操作，外部不可操作
        function openModal(isEdit = false, data = null) {
            // 1. 禁止页面滚动
            document.body.style.overflow = 'hidden';
            
            // 2. 弹窗数据回显
            if (isEdit && data) {
                modalTitle.textContent = `编辑管理员类型：${data.adminTypeName}`;
                typeIdInput.value = data.id;
                adminTypeNoInput.value = data.adminTypeNo;
                adminTypeNameInput.value = data.adminTypeName;
                remarkInput.value = data.remark || '';
                
                if (data.adminTypeNo <= 1) {
                    adminTypeNoInput.disabled = true;
                    adminTypeNoInput.placeholder = '该类型编号不可修改';
                } else {
                    adminTypeNoInput.disabled = false;
                    adminTypeNoInput.placeholder = '请输入大于1的编号（如12、13）';
                }
            } else {
                modalTitle.textContent = '添加管理员类型';
                modalForm.reset();
                typeIdInput.value = '';
                adminTypeNoInput.disabled = false;
                adminTypeNoInput.placeholder = '请输入大于1的编号（如12、13）';
            }

            // 3. 显示弹窗并添加动画
            modal.classList.remove('hidden');
            // 强制重绘以确保动画效果
            void modalContent.offsetWidth;
            modalContent.classList.remove('scale-95', 'opacity-0');
            modalContent.classList.add('scale-100', 'opacity-100');

            // 4. 聚焦到第一个输入框
            setTimeout(() => {
                adminTypeNoInput.focus();
            }, 300);
        }

        // 关闭弹窗：恢复页面滚动
        function closeModalFunc() {
            // 弹窗隐藏动画
            modalContent.classList.remove('scale-100', 'opacity-100');
            modalContent.classList.add('scale-95', 'opacity-0');
            
            // 动画结束后完全隐藏弹窗
            setTimeout(() => {
                modal.classList.add('hidden');
                document.body.style.overflow = ''; // 恢复页面滚动
            }, 300);
        }

        // 显示提示消息
        function showToast(message, isSuccess = true) {
            toastMessage.textContent = message;
            if (isSuccess) {
                toast.className = 'fixed top-20 right-4 z-9999 px-4 py-3 bg-success text-white rounded-md shadow-lg transform transition-all duration-300 translate-x-0 opacity-100 flex items-center';
                toastIcon.className = 'fa fa-check-circle mr-2';
            } else {
                toast.className = 'fixed top-20 right-4 z-9999 px-4 py-3 bg-danger text-white rounded-md shadow-lg transform transition-all duration-300 translate-x-0 opacity-100 flex items-center';
                toastIcon.className = 'fa fa-exclamation-circle mr-2';
            }
            
            // 3秒后自动隐藏
            setTimeout(() => {
                toast.classList.remove('translate-x-0', 'opacity-100');
                toast.classList.add('translate-x-full', 'opacity-0');
            }, 3000);
        }

        // 添加按钮点击事件
        addBtn.addEventListener('click', () => openModal());

        // 关闭弹窗事件
        closeModal.addEventListener('click', closeModalFunc);
        cancelBtn.addEventListener('click', closeModalFunc);

        // 编辑按钮点击事件
        document.querySelectorAll('.edit-btn').forEach(btn => {
            btn.addEventListener('click', async function() {
                const id = this.getAttribute('data-id');
                try {
                    const response = await fetch(`admin_type.php?action=get&id=${id}`);
                    const data = await response.json();
                    if (data.id) {
                        openModal(true, data);
                    } else {
                        showToast(data.msg || '获取数据失败', false);
                    }
                } catch (error) {
                    showToast('网络错误，无法获取数据', false);
                    console.error('编辑请求错误：', error);
                }
            });
        });

        // 删除按钮点击事件
        document.querySelectorAll('.delete-btn').forEach(btn => {
            btn.addEventListener('click', async function() {
                const id = this.getAttribute('data-id');
                const name = this.getAttribute('data-name');
                if (confirm(`确定要删除管理员类型"${name}"吗？`)) {
                    try {
                        const formData = new FormData();
                        formData.append('action', 'delete');
                        formData.append('id', id);

                        const response = await fetch('admin_type.php', {
                            method: 'POST',
                            body: formData
                        });
                        const result = await response.json();
                        showToast(result.msg, result.status === 'success');
                        
                        if (result.status === 'success') {
                            setTimeout(() => window.location.reload(), 1000);
                        }
                    } catch (error) {
                        showToast('网络错误，删除失败', false);
                        console.error('删除请求错误：', error);
                    }
                }
            });
        });

        // 表单提交事件
        modalForm.addEventListener('submit', async function(e) {
            e.preventDefault();
            const id = typeIdInput.value;
            const action = id ? 'update' : 'add';

            const formData = new FormData(modalForm);
            formData.append('action', action);

            // 前端基础验证
            const adminTypeNo = parseInt(adminTypeNoInput.value.trim());
            const adminTypeName = adminTypeNameInput.value.trim();
            if (!adminTypeName) {
                showToast('类型名称不能为空', false);
                adminTypeNameInput.focus();
                return;
            }
            if (isNaN(adminTypeNo) || adminTypeNo <= 1) {
                showToast('管理员编号必须是大于1的数字', false);
                adminTypeNoInput.focus();
                return;
            }

            try {
                const response = await fetch('admin_type.php', {
                    method: 'POST',
                    body: formData
                });
                const result = await response.json();
                showToast(result.msg, result.status === 'success');
                
                if (result.status === 'success') {
                    closeModalFunc();
                    setTimeout(() => window.location.reload(), 1000);
                }
            } catch (error) {
                showToast('网络错误，操作失败', false);
                console.error(`${action}请求错误：`, error);
            }
        });

        // 防止事件冒泡到背景层
        modalContent.addEventListener('click', function(e) {
            e.stopPropagation();
        });
    </script>
</body>
</html>
    