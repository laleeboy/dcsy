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

// 验证管理员级别（仅10级管理员可操作该页面）
if ($currentAdminType != 10) {
    die("无权限访问该页面（仅10级学管师可操作）");
}

// 引入数据库连接
include '../db_connection.php';

// 初始化提示信息
$error = '';
$message = '';

/**
 * 验证记录操作权限（仅允许操作本校区数据）
 * @param mysqli $conn 数据库连接
 * @param int $recordId 记录ID
 * @param int $currentCampusId 当前管理员校区ID
 * @return bool 是否有权限操作
 */
function hasOperationPermission($conn, $recordId, $currentCampusId) {
    $sql = "SELECT campusId FROM participate_info WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $recordId);
    $stmt->execute();
    $result = $stmt->get_result();
    $record = $result->fetch_assoc();
    $stmt->close();
    
    // 无记录返回false
    if (!$record) return false;
    
    // 仅允许操作本校区数据
    return $record['campusId'] == $currentCampusId;
}

/**
 * 检查登录账号唯一性（排除当前编辑ID）
 * @param mysqli $conn 数据库连接
 * @param string $loginName 登录账号
 * @param int $excludeId 排除的ID（编辑时用）
 * @return bool 是否已存在
 */
function isLoginNameExists($conn, $loginName, $excludeId = 0) {
    $sql = "SELECT id FROM participate_info WHERE loginName = ?";
    if ($excludeId > 0) {
        $sql .= " AND id != ?";
    }
    $stmt = $conn->prepare($sql);
    if ($excludeId > 0) {
        $stmt->bind_param("si", $loginName, $excludeId);
    } else {
        $stmt->bind_param("s", $loginName);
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
        // 验证操作权限
        if (!hasOperationPermission($conn, $id, $currentCampusId)) {
            $error = "无权删除该记录（仅允许操作本校区数据）";
        } else {
            // 删除数据库记录
            $sql = "DELETE FROM participate_info WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            if ($stmt->execute()) {
                $message = "背诵学员信息已成功删除";
            } else {
                $error = "删除失败：" . $conn->error;
            }
            $stmt->close();
        }
    }
}

// 处理表单提交（新增/编辑）
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $loginName = trim($_POST['loginName'] ?? '');
    $password = trim($_POST['password'] ?? '123456'); // 默认密码123456
    $nickName = trim($_POST['nickName'] ?? '');
    $isEnable = isset($_POST['isEnable']) ? 1 : 0;
    $expiredTime = trim($_POST['expiredTime'] ?? '');
    $remark = trim($_POST['remark'] ?? '');
    $id = intval($_POST['id'] ?? 0);

    // 基础验证
    if (empty($loginName)) {
        $error = "登录账号不能为空";
    } elseif (strlen($loginName) > 64) {
        $error = "登录账号不能超过64个字符";
    } elseif (strlen($password) > 16 || strlen($password) < 6) {
        $error = "密码长度需在6-16个字符之间";
    } elseif (strlen($nickName) > 64) {
        $error = "学习者称呼不能超过64个字符";
    } elseif (!empty($expiredTime) && !strtotime($expiredTime)) {
        $error = "到期时间格式无效，请选择正确的日期时间";
    } elseif (strlen($remark) > 128) {
        $error = "备注信息不能超过128个字符";
    } else {
        // 检查登录账号唯一性
        if (isLoginNameExists($conn, $loginName, $id)) {
            $error = "登录账号已存在，请更换";
        } else {
            try {
                if ($id > 0) {
                    // 编辑操作：验证权限
                    if (!hasOperationPermission($conn, $id, $currentCampusId)) {
                        throw new Exception("无权编辑该记录（仅允许操作本校区数据）");
                    }

                    // 更新记录（不修改adminId、campusId）
                    $sql = "UPDATE participate_info SET 
                            loginName = ?, 
                            password = ?, 
                            nickName = ?, 
                            isEnable = ?, 
                            expiredTime = ?, 
                            remark = ? 
                            WHERE id = ?";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("sssissi", $loginName, $password, $nickName, $isEnable, $expiredTime, $remark, $id);
                    if (!$stmt->execute()) {
                        throw new Exception("更新失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "背诵学员信息已成功更新";

                } else {
                    // 新增操作：自动填充adminId和campusId（当前管理员信息）
                    $sql = "INSERT INTO participate_info 
                            (adminId, loginName, password, nickName, campusId, isEnable, expiredTime, createTime, remark) 
                            VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("isssiiss", $currentAdminId, $loginName, $password, $nickName, $currentCampusId, $isEnable, $expiredTime, $remark);
                    if (!$stmt->execute()) {
                        throw new Exception("添加失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "背诵学员信息已成功添加";                   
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
        // 验证操作权限
        if (!hasOperationPermission($conn, $id, $currentCampusId)) {
            $error = "无权编辑该记录（仅允许操作本校区数据）";
        } else {
            $sql = "SELECT * FROM participate_info WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows == 1) {
                $editRecord = $result->fetch_assoc();
            } else {
                $error = "背诵学员记录不存在";
            }
            $stmt->close();
        }
    } else {
        $error = "无效的记录ID";
    }
}

// 获取数据列表（仅本校区数据）
$participateList = [];
$sql = "SELECT * FROM participate_info_view WHERE campusId = ? ORDER BY createTime DESC";
$stmt = $conn->prepare($sql);
if ($stmt) {
    $stmt->bind_param("i", $currentCampusId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $participateList[] = $row;
    }
    $stmt->close();
} else {
    $error = "获取背诵学员列表失败：" . $conn->error;
}

// 关闭数据库连接
$conn->close();

// 生成返回控制台链接（按管理员级别）
$dashboardUrl = "../admin{$currentAdminType}/admin{$currentAdminType}_dashboard.php";
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>背诵学员基本信息管理</title>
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
            .status-enable {
                @apply bg-success/10 text-success px-2 py-1 rounded text-xs;
            }
            .status-disable {
                @apply bg-danger/10 text-danger px-2 py-1 rounded text-xs;
            }
            .form-row {
                @apply grid grid-cols-2 gap-4;
            }
            .form-item {
                @apply space-y-1;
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
                    <a href="<?php echo $dashboardUrl; ?>" 
                       class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-arrow-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-user-circle text-primary text-2xl"></i>
                    <span class="text-xl font-bold">背诵学员基本信息管理</span>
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
        
        <!-- 背诵学员列表 -->
        <?php if (empty($participateList)): ?>
            <div class="text-center py-12 text-gray-500">
                <i class="fa fa-user-o text-5xl mb-4"></i>
                <p class="text-lg">暂无背诵学员数据</p>
                <p class="mt-2">点击下方按钮添加背诵学员</p>
            </div>
        <?php else: ?>
            <div class="card">
                <h2 class="section-title flex items-center">
                    <i class="fa fa-users text-primary mr-2"></i>
                    背诵学员列表
                    <span class="ml-2 text-sm font-normal text-gray-500">(共 <?php echo count($participateList); ?> 条记录)</span>
                </h2>
                
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">编号</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">登录账号</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">密码</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">学习者称呼</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">学管师</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">状态</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">到期时间</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">备注</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php foreach ($participateList as $participate): ?>
                                <tr>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm font-medium text-gray-800">
                                            <?php echo htmlspecialchars($participate['id']); ?>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-800"><?php echo htmlspecialchars($participate['loginName']); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-800"><?php echo htmlspecialchars($participate['password']); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-800"><?php echo htmlspecialchars($participate['nickName'] ?: '无'); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-500"><?php echo htmlspecialchars($participate['adminName']); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <?php if ($participate['isEnable']): ?>
                                            <span class="status-enable"><i class="fa fa-check mr-1"></i>启用</span>
                                        <?php else: ?>
                                            <span class="status-disable"><i class="fa fa-times mr-1"></i>禁用</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-500">
                                            <?php echo !empty($participate['expiredTime']) ? htmlspecialchars($participate['expiredTime']) : '永久有效'; ?>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4">
                                        <div class="text-sm text-gray-500"><?php echo htmlspecialchars($participate['remark'] ?: '无'); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                        <button 
                                            class="edit-btn text-warning hover:text-warning/80 mr-3"
                                            data-id="<?php echo $participate['id']; ?>"
                                            data-loginname="<?php echo htmlspecialchars($participate['loginName']); ?>"
                                            data-password="<?php echo htmlspecialchars($participate['password']); ?>"
                                            data-nickname="<?php echo htmlspecialchars($participate['nickName']); ?>"
                                            data-isenable="<?php echo $participate['isEnable']; ?>"
                                            data-expiredtime="<?php echo htmlspecialchars($participate['expiredTime']); ?>"
                                            data-remark="<?php echo htmlspecialchars($participate['remark']); ?>"
                                        >
                                            <i class="fa fa-edit mr-1"></i>编辑
                                        </button>
                                        <button 
                                            class="delete-btn text-danger hover:text-danger/80"
                                            data-id="<?php echo $participate['id']; ?>"
                                            data-nickname="<?php echo htmlspecialchars($participate['nickName'] ?: $participate['loginName']); ?>"
                                        >
                                            <i class="fa fa-trash mr-1"></i>删除
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
        
        <!-- 添加按钮（固定在底部上方） -->
        <div class="fixed bottom-20 right-6">
            <button id="addBtn" class="btn btn-primary shadow-lg text-lg w-14 h-14 rounded-full flex items-center justify-center">
                <i class="fa fa-plus"></i>
            </button>
        </div>
    </main>

    <!-- 添加/编辑弹窗（每行两个字段） -->
    <div id="participateModal" class="modal-backdrop">
        <div class="modal">
            <div class="modal-header px-6 py-4 border-b border-gray-200 flex justify-between items-center">
                <h3 class="text-lg font-semibold" id="modalTitle">添加背诵学员</h3>
                <button onclick="closeModal()" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            <div class="modal-body p-6">
                <form id="participateForm" method="post" class="space-y-4">
                    <input type="hidden" name="id" id="participateId">
                    
                    <!-- 第一行：登录账号 + 密码 -->
                    <div class="form-row">
                        <div class="form-item">
                            <label for="loginName" class="block text-sm font-medium text-gray-700 mb-1">
                                登录账号 <span class="text-danger">*</span>
                            </label>
                            <input type="text" id="loginName" name="loginName" 
                                   maxlength="64"
                                   placeholder="请输入登录账号（建议手机号）"
                                   class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"
                                   required>
                        </div>
                        <div class="form-item">
                            <label for="password" class="block text-sm font-medium text-gray-700 mb-1">
                                密码 <span class="text-danger">*</span>
                            </label>
                            <input type="text" id="password" name="password" 
                                   maxlength="16"
                                   placeholder="默认：123456"
                                   class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"
                                   required value="123456">
                        </div>
                    </div>
                    
                    <!-- 第二行：学习者称呼 + 到期时间 -->
                    <div class="form-row">
                        <div class="form-item">
                            <label for="nickName" class="block text-sm font-medium text-gray-700 mb-1">
                                学习者称呼
                            </label>
                            <input type="text" id="nickName" name="nickName" 
                                   maxlength="64"
                                   placeholder="请输入学习者称呼"
                                   class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary">
                        </div>
                        <div class="form-item">
                            <label for="expiredTime" class="block text-sm font-medium text-gray-700 mb-1">
                                到期时间
                            </label>
                            <input type="datetime-local" id="expiredTime" name="expiredTime"
                                   class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary">
                        </div>
                    </div>
                    
                    <!-- 第三行：是否启用 + 备注 -->
                    <div class="form-row">
                        <div class="form-item flex items-center pt-5">
                            <label class="flex items-center space-x-2 text-sm font-medium text-gray-700">
                                <input type="checkbox" id="isEnable" name="isEnable" checked
                                       class="w-4 h-4 text-primary focus:ring-primary border-gray-300 rounded">
                                <span>是否启用</span>
                            </label>
                        </div>
                        <div class="form-item">
                            <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">
                                备注信息
                            </label>
                            <textarea id="remark" name="remark" rows="2"
                                      maxlength="128"
                                      placeholder="请输入备注信息（选填）"
                                      class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"></textarea>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer px-6 py-4 border-t border-gray-200 flex justify-end gap-3">
                <button onclick="closeModal()" class="btn btn-secondary">
                    <i class="fa fa-times mr-1"></i>取消
                </button>
                <button onclick="document.getElementById('participateForm').submit()" class="btn btn-primary">
                    <i class="fa fa-save mr-1"></i><span id="submitBtnText">保存学员</span>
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
                <p class="mb-4">您确定要删除背诵学员 <span id="deleteNickName" class="font-medium"></span> 吗？</p>
                <p class="text-sm text-gray-500">删除后数据将无法恢复，请谨慎操作！</p>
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
            const participateModal = document.getElementById('participateModal');
            const deleteModal = document.getElementById('deleteModal');
            
            // 打开添加弹窗
            document.getElementById('addBtn').addEventListener('click', function() {
                document.getElementById('modalTitle').textContent = '添加背诵学员';
                document.getElementById('submitBtnText').textContent = '保存学员';
                document.getElementById('participateForm').reset();
                document.getElementById('participateId').value = '';
                document.getElementById('password').value = '123456';
                document.getElementById('isEnable').checked = true;
                participateModal.style.display = 'flex';
                document.body.style.overflow = 'hidden';
            });
            
            // 打开编辑弹窗
            document.querySelectorAll('.edit-btn').forEach(button => {
                button.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const loginName = this.getAttribute('data-loginname');
                    const password = this.getAttribute('data-password');
                    const nickName = this.getAttribute('data-nickname');
                    const isEnable = this.getAttribute('data-isenable') === '1';
                    const expiredTime = this.getAttribute('data-expiredtime');
                    const remark = this.getAttribute('data-remark');
                    
                    // 填充表单数据
                    document.getElementById('modalTitle').textContent = '编辑背诵学员';
                    document.getElementById('submitBtnText').textContent = '更新学员';
                    document.getElementById('participateId').value = id;
                    document.getElementById('loginName').value = loginName;
                    document.getElementById('password').value = password;
                    document.getElementById('nickName').value = nickName;
                    document.getElementById('isEnable').checked = isEnable;
                    // 处理datetime-local格式（转换为YYYY-MM-DDTHH:MM）
                    document.getElementById('expiredTime').value = expiredTime ? expiredTime.replace(' ', 'T') : '';
                    document.getElementById('remark').value = remark;
                    
                    // 显示弹窗
                    participateModal.style.display = 'flex';
                    document.body.style.overflow = 'hidden';
                });
            });
            
            // 关闭学员弹窗
            window.closeModal = function() {
                participateModal.style.display = 'none';
                document.body.style.overflow = '';
            }
            
            // 点击学员弹窗背景关闭
            participateModal.addEventListener('click', function(e) {
                if (e.target === participateModal) {
                    closeModal();
                }
            });
            
            // 打开删除弹窗
            document.querySelectorAll('.delete-btn').forEach(button => {
                button.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const nickName = this.getAttribute('data-nickname');
                    
                    document.getElementById('deleteId').value = id;
                    document.getElementById('deleteNickName').textContent = nickName;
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
                    window.location.href = `participate_info.php?action=delete&id=${id}`;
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