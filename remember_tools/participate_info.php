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
    <link rel="stylesheet" href="../mystyle.css">
    <title>背诵学员基本信息管理</title>
</head>
<body>
    <!-- 顶部导航 -->
    <div class="header">
        <a href="<?php echo $dashboardUrl; ?>">返回控制台</a>
        <span>背诵学员基本信息管理</span>
        <span class="admin-info"><?php echo htmlspecialchars($admin_info['adminName']); ?>（<?php echo $currentAdminType; ?>级）</span>
        <a href="../logout.php" style="float: right; margin-left: 15px;">退出登录</a>
    </div>

    <!-- 主内容区 -->
    <div class="main">
        <!-- 操作提示 -->
        <?php if ($message): ?>
            <div class="message message-success">
                <?php echo $message; ?>
            </div>
        <?php endif; ?>
        
        <?php if ($error): ?>
            <div class="message message-error">
                <?php echo $error; ?>
            </div>
        <?php endif; ?>
        
        <!-- 背诵学员列表 -->
        <div class="section-title">背诵学员列表 (共 <?php echo count($participateList); ?> 条记录)</div>
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>编号</th>
                        <th>登录账号</th>
                        <th>密码</th>
                        <th>学习者称呼</th>
                        <th>学管师</th>
                        <th>状态</th>
                        <th>到期时间</th>
                        <th>备注</th>
                        <th>操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($participateList)): ?>
                        <tr>
                            <td colspan="9" style="text-align: center; padding: 30px;">暂无背诵学员数据</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($participateList as $participate): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($participate['id']); ?></td>
                                <td><?php echo htmlspecialchars($participate['loginName']); ?></td>
                                <td><?php echo htmlspecialchars($participate['password']); ?></td>
                                <td><?php echo htmlspecialchars($participate['nickName'] ?: '无'); ?></td>
                                <td><?php echo htmlspecialchars($participate['adminName']); ?></td>
                                <td>
                                    <?php if ($participate['isEnable']): ?>
                                        <span style="color: green;">启用</span>
                                    <?php else: ?>
                                        <span style="color: red;">禁用</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo !empty($participate['expiredTime']) ? htmlspecialchars($participate['expiredTime']) : '永久有效'; ?></td>
                                <td><?php echo htmlspecialchars($participate['remark'] ?: '无'); ?></td>
                                <td>
                                    <button class="btn edit-btn"
                                        data-id="<?php echo $participate['id']; ?>"
                                        data-loginname="<?php echo htmlspecialchars($participate['loginName']); ?>"
                                        data-password="<?php echo htmlspecialchars($participate['password']); ?>"
                                        data-nickname="<?php echo htmlspecialchars($participate['nickName']); ?>"
                                        data-isenable="<?php echo $participate['isEnable']; ?>"
                                        data-expiredtime="<?php echo htmlspecialchars($participate['expiredTime']); ?>"
                                        data-remark="<?php echo htmlspecialchars($participate['remark']); ?>">
                                        编辑
                                    </button>
                                    <button class="btn btn-danger delete-btn"
                                        data-id="<?php echo $participate['id']; ?>"
                                        data-nickname="<?php echo htmlspecialchars($participate['nickName'] ?: $participate['loginName']); ?>">
                                        删除
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        
        <!-- 添加按钮 -->
        <div class="add-btn" id="addBtn">+</div>
    </div>

    <!-- 添加/编辑弹窗 -->
    <div class="modal-backdrop" id="participateModal">
        <div class="modal">
            <div class="modal-header">
                <div class="modal-title" id="modalTitle">添加背诵学员</div>
                <div class="modal-close" onclick="closeModal()">&times;</div>
            </div>
            <div class="modal-body">
                <form id="participateForm" method="post">
                    <input type="hidden" name="id" id="participateId">
                    
                    <div class="form-row">
                        <div class="form-item">
                            <label for="loginName">登录账号 <span style="color: #f5222d;">*</span></label>
                            <input type="text" id="loginName" name="loginName" maxlength="64" placeholder="请输入登录账号（建议手机号）" required value="">
                        </div>
                        <div class="form-item">
                            <label for="password">密码 <span style="color: #f5222d;">*</span></label>
                            <input type="text" id="password" name="password" maxlength="16" placeholder="默认：123456" required value="123456">
                        </div>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-item">
                            <label for="nickName">学习者称呼</label>
                            <input type="text" id="nickName" name="nickName" maxlength="64" placeholder="请输入学习者称呼">
                        </div>
                        <div class="form-item">
                            <label for="expiredTime">到期时间</label>
                            <input type="datetime-local" id="expiredTime" name="expiredTime">
                        </div>
                    </div>
                    
                    <div class="form-row">
                        <div class="form-item">
                            <label>
                                <input type="checkbox" id="isEnable" name="isEnable" checked>
                                是否启用
                            </label>
                        </div>
                        <div class="form-item">
                            <label for="remark">备注信息</label>
                            <textarea id="remark" name="remark" rows="2" maxlength="128" placeholder="请输入备注信息（选填）"></textarea>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button class="btn" onclick="closeModal()">取消</button>
                <button class="btn btn-primary" onclick="document.getElementById('participateForm').submit()">
                    <span id="submitBtnText">保存学员</span>
                </button>
            </div>
        </div>
    </div>

    <!-- 删除确认弹窗 -->
    <div class="modal-backdrop" id="deleteModal">
        <div class="modal">
            <div class="modal-header">
                <div class="modal-title" style="color: #F87272;">确认删除</div>
            </div>
            <div class="modal-body">
                <p>您确定要删除背诵学员 <span id="deleteNickName" style="font-weight: bold;"></span> 吗？</p>
                <p style="color: #999; font-size: 12px; margin-top: 10px;">删除后数据将无法恢复，请谨慎操作！</p>
                <input type="hidden" id="deleteId">
            </div>
            <div class="modal-footer">
                <button class="btn" onclick="closeDeleteModal()">取消</button>
                <button class="btn btn-danger" onclick="confirmDelete()">确认删除</button>
            </div>
        </div>
    </div>

    <!-- 页脚 -->
    <div class="footer">
        <?php include '../public/copyright.php'; ?>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const participateModal = document.getElementById('participateModal');
            const deleteModal = document.getElementById('deleteModal');
            const body = document.body;

            // 初始化：确保页面加载时两个弹窗都处于隐藏状态
            participateModal.style.display = 'none';
            deleteModal.style.display = 'none';

            // 打开添加弹窗
            document.getElementById('addBtn').addEventListener('click', function() {
                // 先确保删除弹窗是关闭的
                deleteModal.style.display = 'none';
                
                document.getElementById('modalTitle').textContent = '添加背诵学员';
                document.getElementById('submitBtnText').textContent = '保存学员';
                document.getElementById('participateForm').reset();
                document.getElementById('participateId').value = '';
                document.getElementById('password').value = '123456';
                document.getElementById('isEnable').checked = true;
                
                participateModal.style.display = 'flex';
                body.classList.add('modal-open');
            });

            // 打开编辑弹窗
            document.querySelectorAll('.edit-btn').forEach(button => {
                button.addEventListener('click', function() {
                    // 先确保删除弹窗是关闭的
                    deleteModal.style.display = 'none';
                    
                    const id = this.getAttribute('data-id');
                    const loginName = this.getAttribute('data-loginname');
                    const password = this.getAttribute('data-password');
                    const nickName = this.getAttribute('data-nickname');
                    const isEnable = this.getAttribute('data-isenable') === '1';
                    const expiredTime = this.getAttribute('data-expiredtime');
                    const remark = this.getAttribute('data-remark');
                    
                    document.getElementById('modalTitle').textContent = '编辑背诵学员';
                    document.getElementById('submitBtnText').textContent = '更新学员';
                    document.getElementById('participateId').value = id;
                    document.getElementById('loginName').value = loginName;
                    document.getElementById('password').value = password;
                    document.getElementById('nickName').value = nickName;
                    document.getElementById('isEnable').checked = isEnable;
                    document.getElementById('expiredTime').value = expiredTime ? expiredTime.replace(' ', 'T') : '';
                    document.getElementById('remark').value = remark;
                    
                    participateModal.style.display = 'flex';
                    body.classList.add('modal-open');
                });
            });

            // 关闭学员弹窗
            window.closeModal = function() {
                participateModal.style.display = 'none';
                body.classList.remove('modal-open');
            }

            // 打开删除弹窗
            document.querySelectorAll('.delete-btn').forEach(button => {
                button.addEventListener('click', function() {
                    // 先确保添加/编辑弹窗是关闭的
                    participateModal.style.display = 'none';
                    
                    const id = this.getAttribute('data-id');
                    const nickName = this.getAttribute('data-nickname');
                    
                    document.getElementById('deleteId').value = id;
                    document.getElementById('deleteNickName').textContent = nickName;
                    deleteModal.style.display = 'flex';
                    body.classList.add('modal-open');
                });
            });

            // 关闭删除弹窗
            window.closeDeleteModal = function() {
                deleteModal.style.display = 'none';
                body.classList.remove('modal-open');
            }

            // 确认删除
            window.confirmDelete = function() {
                const id = document.getElementById('deleteId').value;
                if (id) {
                    window.location.href = `participate_info.php?action=delete&id=${id}`;
                }
            }

            // 自动隐藏成功提示
            const successMsg = document.querySelector('.message-success');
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