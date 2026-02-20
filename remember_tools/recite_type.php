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

// 验证管理员级别（仅1、2级管理员可操作该页面）
if (!in_array($currentAdminType, [1, 2])) {
    die("无权限访问该页面（仅1、2级管理员可操作）");
}

// 引入数据库连接
include '../db_connection.php';

// 初始化提示信息
$error = '';
$message = '';

/**
 * 检查背诵种类名称唯一性（排除当前编辑ID）
 * @param mysqli $conn 数据库连接
 * @param string $reciteType 背诵种类名称
 * @param int $excludeId 排除的ID（编辑时用）
 * @return bool 是否已存在
 */
function isReciteTypeExists($conn, $reciteType, $excludeId = 0) {
    $sql = "SELECT id FROM recite_type WHERE reciteType = ?";
    if ($excludeId > 0) {
        $sql .= " AND id != ?";
    }
    $stmt = $conn->prepare($sql);
    if ($excludeId > 0) {
        $stmt->bind_param("si", $reciteType, $excludeId);
    } else {
        $stmt->bind_param("s", $reciteType);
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
        // 删除数据库记录（无adminId/campusId验证）
        $sql = "DELETE FROM recite_type WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $id);
        if ($stmt->execute()) {
            $message = "背诵种类信息已成功删除";
        } else {
            $error = "删除失败：" . $conn->error;
        }
        $stmt->close();
    }
}

// 处理表单提交（新增/编辑）
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $reciteType = trim($_POST['reciteType'] ?? '');
    $remark = trim($_POST['remark'] ?? '');
    $id = intval($_POST['id'] ?? 0);

    // 基础验证
    if (empty($reciteType)) {
        $error = "背诵种类名称不能为空";
    } elseif (strlen($reciteType) > 64) {
        $error = "背诵种类名称不能超过64个字符";
    } elseif (strlen($remark) > 128) {
        $error = "备注信息不能超过128个字符";
    } else {
        // 检查背诵种类名称唯一性（无adminId/campusId筛选）
        if (isReciteTypeExists($conn, $reciteType, $id)) {
            $error = "该背诵种类名称已存在，请更换";
        } else {
            try {
                if ($id > 0) {
                    // 更新记录（无adminId/campusId相关）
                    $sql = "UPDATE recite_type SET 
                            reciteType = ?, 
                            remark = ? 
                            WHERE id = ?";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("ssi", $reciteType, $remark, $id);
                    if (!$stmt->execute()) {
                        throw new Exception("更新失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "背诵种类信息已成功更新";

                } else {
                    // 新增操作（移除adminId/campusId字段插入）
                    $sql = "INSERT INTO recite_type 
                            (reciteType, remark) 
                            VALUES (?, ?)";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("ss", $reciteType, $remark);
                    if (!$stmt->execute()) {
                        throw new Exception("添加失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "背诵种类信息已成功添加";                   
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
        $sql = "SELECT * FROM recite_type WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows == 1) {
            $editRecord = $result->fetch_assoc();
        } else {
            $error = "背诵种类记录不存在";
        }
        $stmt->close();
    } else {
        $error = "无效的记录ID";
    }
}

// 获取数据列表（移除JOIN和所有adminId/campusId筛选）
$reciteTypeList = [];
$sql = "SELECT * FROM recite_type ORDER BY id DESC";
$result = $conn->query($sql);
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $reciteTypeList[] = $row;
    }
    $result->close();
} else {
    $error = "获取背诵种类列表失败：" . $conn->error;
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
    <title>背诵种类管理</title>
</head>
<body>
    <!-- 顶部导航 -->
    <div class="header">
        <a href="<?php echo $dashboardUrl; ?>">返回控制台</a>
        <span>背诵种类管理</span>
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
        
        <!-- 背诵种类列表 -->
        <div class="section-title">背诵种类列表 (共 <?php echo count($reciteTypeList); ?> 条记录)</div>
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>编号</th>
                        <th>背诵种类名称</th>
                        <th>备注</th>
                        <th>操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($reciteTypeList)): ?>
                        <tr>
                            <td colspan="4" style="text-align: center; padding: 30px;">暂无背诵种类数据</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($reciteTypeList as $reciteType): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($reciteType['id']); ?></td>
                                <td><?php echo htmlspecialchars($reciteType['reciteType']); ?></td>
                                <td><?php echo htmlspecialchars($reciteType['remark'] ?: '无'); ?></td>
                                <td>
                                    <button class="btn edit-btn" 
                                        data-id="<?php echo $reciteType['id']; ?>"
                                        data-recitetype="<?php echo htmlspecialchars($reciteType['reciteType']); ?>"
                                        data-remark="<?php echo htmlspecialchars($reciteType['remark']); ?>">
                                        编辑
                                    </button>
                                    <button class="btn btn-danger delete-btn" 
                                        data-id="<?php echo $reciteType['id']; ?>"
                                        data-recitetype="<?php echo htmlspecialchars($reciteType['reciteType']); ?>">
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
    <div class="modal-backdrop" id="reciteTypeModal">
        <div class="modal">
            <div class="modal-header">
                <div class="modal-title" id="modalTitle">添加背诵种类</div>
                <div class="modal-close" onclick="closeModal()">&times;</div>
            </div>
            <div class="modal-body">
                <form id="reciteTypeForm" method="post">
                    <input type="hidden" name="id" id="reciteTypeId">
                    <div class="form-row">
                        <div class="form-item">
                            <label for="reciteType">背诵种类名称 <span style="color: #f5222d;">*</span></label>
                            <input type="text" id="reciteType" name="reciteType" required placeholder="例如：英语单词背诵、考研政治背诵">
                        </div>
                        <div class="form-item">
                            <label for="remark">备注信息</label>
                            <textarea id="remark" name="remark" rows="3" placeholder="请输入备注信息（选填）"></textarea>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button class="btn" onclick="closeModal()">取消</button>
                <button class="btn btn-primary" onclick="document.getElementById('reciteTypeForm').submit()">
                    <span id="submitBtnText">保存种类</span>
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
                <p>您确定要删除背诵种类 <span id="deleteReciteType" style="font-weight: bold;"></span> 吗？</p>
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
            const reciteTypeModal = document.getElementById('reciteTypeModal');
            const deleteModal = document.getElementById('deleteModal');
            const body = document.body;

            // 初始化：确保页面加载时两个弹窗都处于隐藏状态
            reciteTypeModal.style.display = 'none';
            deleteModal.style.display = 'none';

            // 打开添加弹窗
            document.getElementById('addBtn').addEventListener('click', function() {
                // 先确保删除弹窗是关闭的
                deleteModal.style.display = 'none';
                
                document.getElementById('modalTitle').textContent = '添加背诵种类';
                document.getElementById('submitBtnText').textContent = '保存种类';
                document.getElementById('reciteTypeForm').reset();
                document.getElementById('reciteTypeId').value = '';
                reciteTypeModal.style.display = 'flex';
                body.classList.add('modal-open');
            });

            // 打开编辑弹窗
            document.querySelectorAll('.edit-btn').forEach(button => {
                button.addEventListener('click', function() {
                    // 先确保删除弹窗是关闭的
                    deleteModal.style.display = 'none';
                    
                    const id = this.getAttribute('data-id');
                    const reciteType = this.getAttribute('data-recitetype');
                    const remark = this.getAttribute('data-remark');
                    
                    document.getElementById('modalTitle').textContent = '编辑背诵种类';
                    document.getElementById('submitBtnText').textContent = '更新种类';
                    document.getElementById('reciteTypeId').value = id;
                    document.getElementById('reciteType').value = reciteType;
                    document.getElementById('remark').value = remark;
                    
                    reciteTypeModal.style.display = 'flex';
                    body.classList.add('modal-open');
                });
            });

            // 关闭背诵种类弹窗
            window.closeModal = function() {
                reciteTypeModal.style.display = 'none';
                body.classList.remove('modal-open');
            }

            // 打开删除弹窗
            document.querySelectorAll('.delete-btn').forEach(button => {
                button.addEventListener('click', function() {
                    // 先确保添加/编辑弹窗是关闭的
                    reciteTypeModal.style.display = 'none';
                    
                    const id = this.getAttribute('data-id');
                    const reciteType = this.getAttribute('data-recitetype');
                    
                    document.getElementById('deleteId').value = id;
                    document.getElementById('deleteReciteType').textContent = reciteType;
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
                    window.location.href = `recite_type.php?action=delete&id=${id}`;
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