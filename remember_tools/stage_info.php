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

// 验证管理员级别（1~12级可操作）
if ($currentAdminType < 1 || $currentAdminType > 12) {
    die("无权限访问该页面");
}

// 引入数据库连接
include '../db_connection.php';

// 初始化提示信息
$error = '';
$message = '';

/**
 * 获取背诵类型列表（适配recite_type表结构：id、reciteType、remark）
 */
function getReciteTypeList($conn) {
    $list = [];
    // 移除isEnable筛选（表中无该字段），直接查询所有背诵类型
    $sql = "SELECT id, reciteType FROM recite_type ORDER BY id ASC";
    $result = $conn->query($sql);
    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $list[] = $row;
        }
    }
    return $list;
}

// 获取背诵类型列表（用于表单下拉框）
$reciteTypeList = getReciteTypeList($conn);

/**
 * 验证记录操作权限
 * @param mysqli $conn 数据库连接
 * @param int $recordId 记录ID
 * @param int $currentCampusId 当前管理员校区ID
 * @return bool 是否有权限操作
 */
function hasOperationPermission($conn, $recordId, $currentCampusId) {
    $sql = "SELECT campusId FROM stage_info WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $recordId);
    $stmt->execute();
    $result = $stmt->get_result();
    $record = $result->fetch_assoc();
    $stmt->close();
    
    // 无记录返回false
    if (!$record) return false;
    
    // 公共校区数据（campusId=1）仅允许campusId=1的管理员操作
    if ($record['campusId'] == 1) {
        return $currentCampusId == 1;
    }
    
    // 非公共数据仅允许本校区管理员操作
    return $record['campusId'] == $currentCampusId;
}

/**
 * 检查编码/名称唯一性（排除当前编辑ID）
 * @param mysqli $conn 数据库连接
 * @param string $value 要检查的值
 * @param string $field 字段名(stageCode/stageName)
 * @param int $excludeId 排除的ID（编辑时用）
 * @return bool 是否已存在
 */
function isValueExists($conn, $value, $field, $excludeId = 0) {
    $sql = "SELECT id FROM stage_info WHERE $field = ?";
    if ($excludeId > 0) {
        $sql .= " AND id != ?";
    }
    $stmt = $conn->prepare($sql);
    if ($excludeId > 0) {
        $stmt->bind_param("si", $value, $excludeId);
    } else {
        $stmt->bind_param("s", $value);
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
            $error = "无权删除该记录（仅允许操作本校区数据，公共数据仅公共校区管理员可操作）";
        } else {
            // 删除数据库记录
            $sql = "DELETE FROM stage_info WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            if ($stmt->execute()) {
                $message = "阶段信息已成功删除";
            } else {
                $error = "删除失败：" . $conn->error;
            }
            $stmt->close();
        }
    }
}

// 处理表单提交（新增/编辑）
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $reciteTypeId = intval($_POST['reciteTypeId'] ?? 0);
    $stageCode = trim($_POST['stageCode'] ?? '');
    $stageName = trim($_POST['stageName'] ?? '');
    $stageDesc = trim($_POST['stageDesc'] ?? '');
    $isEnable = isset($_POST['isEnable']) ? 1 : 0;
    $remark = trim($_POST['remark'] ?? '');
    $id = intval($_POST['id'] ?? 0);

    // 基础验证
    if ($reciteTypeId <= 0) {
        $error = "请选择背诵类型";
    } elseif (empty($stageCode)) {
        $error = "阶段编码不能为空";
    } elseif (strlen($stageCode) > 32) {
        $error = "阶段编码不能超过32个字符";
    } elseif (empty($stageName)) {
        $error = "阶段名称不能为空";
    } elseif (strlen($stageName) > 64) {
        $error = "阶段名称不能超过64个字符";
    } elseif (strlen($stageDesc) > 256) {
        $error = "阶段描述不能超过256个字符";
    } elseif (strlen($remark) > 128) {
        $error = "备注信息不能超过128个字符";
    } else {
        // 检查编码唯一性
        if (isValueExists($conn, $stageCode, 'stageCode', $id)) {
            $error = "阶段编码已存在，请更换";
        }
        // 检查名称唯一性
        elseif (isValueExists($conn, $stageName, 'stageName', $id)) {
            $error = "阶段名称已存在，请更换";
        } else {
            try {
                if ($id > 0) {
                    // 编辑操作：验证权限
                    if (!hasOperationPermission($conn, $id, $currentCampusId)) {
                        throw new Exception("无权编辑该记录（仅允许操作本校区数据，公共数据仅公共校区管理员可操作）");
                    }

                    // 更新记录（不修改campusId、createAdminId、createTime）
                    $sql = "UPDATE stage_info SET 
                            reciteTypeId = ?,
                            stageCode = ?, 
                            stageName = ?, 
                            stageDesc = ?, 
                            isEnable = ?, 
                            remark = ? 
                            WHERE id = ?";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("isssisi", $reciteTypeId, $stageCode, $stageName, $stageDesc, $isEnable, $remark, $id);
                    if (!$stmt->execute()) {
                        throw new Exception("更新失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "阶段信息已成功更新";

                } else {
                    // 新增操作：自动填充校区、创建人、创建时间
                    $sql = "INSERT INTO stage_info 
                            (reciteTypeId, stageCode, stageName, stageDesc, campusId, isEnable, createAdminId, createTime, remark) 
                            VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("isssiiis", $reciteTypeId, $stageCode, $stageName, $stageDesc, $currentCampusId, $isEnable, $currentAdminId, $remark);
                    if (!$stmt->execute()) {
                        throw new Exception("添加失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "阶段信息已成功添加";                   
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
            $error = "无权编辑该记录（仅允许操作本校区数据，公共数据仅公共校区管理员可操作）";
        } else {
            $sql = "SELECT * FROM stage_info WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows == 1) {
                $editRecord = $result->fetch_assoc();
            } else {
                $error = "阶段信息记录不存在";
            }
            $stmt->close();
        }
    } else {
        $error = "无效的记录ID";
    }
}

// 获取数据列表（本校区 + 公共校区）
$stageList = [];
$sql = "SELECT * FROM stage_info_view WHERE campusId = ? OR campusId = 1 ORDER BY createTime DESC";
$stmt = $conn->prepare($sql);
if ($stmt) {
    $stmt->bind_param("i", $currentCampusId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $stageList[] = $row;
    }
    $stmt->close();
} else {
    $error = "获取阶段信息列表失败：" . $conn->error;
}

// 关闭数据库连接
$conn->close();

// 生成返回控制台链接
$dashboardUrl = "../admin{$currentAdminType}/admin{$currentAdminType}_dashboard.php";
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>阶段信息管理</title>
    <!-- 引入外部样式文件 -->
    <link rel="stylesheet" href="../mystyle.css">
    <link href="../font-awesome-4.7.0/css/font-awesome.min.css" rel="stylesheet">
    </style>
</head>
<body>
    <!-- 顶部导航：统一使用div+header类，简化结构 -->
    <div class="header">
        <!-- 返回控制台链接 -->
        <a href="<?php echo $dashboardUrl; ?>">
            <i class="fa fa-arrow-left"></i> 返回控制台
        </a>
        <span>阶段信息管理</span>
        <!-- 管理员信息 -->
        <span class="admin-info">
            <?php echo htmlspecialchars($admin_info['adminName']); ?>（<?php echo $currentAdminType; ?>级）
        </span>
        <!-- 退出登录 -->
        <a href="../logout.php" style="float: right; margin-left: 15px;">
            <i class="fa fa-sign-out"></i> 退出登录
        </a>
    </div>

    <!-- 主内容区：统一使用div+main类 -->
    <div class="main">
        <!-- 操作提示：简化结构，仅保留核心提示 -->
        <?php if ($message): ?>
            <div class="message message-success">
                <i class="fa fa-check-circle"></i> <?php echo $message; ?>
            </div>
        <?php endif; ?>
        
        <?php if ($error): ?>
            <div class="message message-error">
                <i class="fa fa-exclamation-circle"></i> <?php echo $error; ?>
            </div>
        <?php endif; ?>
        
        <!-- 阶段信息列表：统一表格容器结构 -->
        <div class="section-title">
            阶段信息列表 (共 <?php echo count($stageList); ?> 条记录)
        </div>
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>背诵类型</th>
                        <th>阶段编码</th>
                        <th>阶段名称</th>
                        <th>阶段描述</th>
                        <th>所属校区</th>
                        <th>状态</th>
                        <th>创建人</th>
                        <th>创建时间</th>
                        <th>操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($stageList)): ?>
                        <tr>
                            <td colspan="9" class="text-center" style="padding: 30px;">
                                <i class="fa fa-list-alt" style="font-size: 2rem; margin-bottom: 10px; display: block;"></i>
                                <p>暂无阶段信息数据</p>
                                <p style="margin-top: 5px;">点击下方按钮添加阶段信息</p>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($stageList as $stage): ?>
                            <?php 
                            // 判断是否可操作该记录
                            $canOperate = ($stage['campusId'] == $currentCampusId) || ($currentCampusId == 1 && $stage['campusId'] == 1);
                            ?>
                            <tr>
                                <td><?php echo htmlspecialchars($stage['reciteType'] ?: '未知类型'); ?></td>
                                <td><?php echo htmlspecialchars($stage['stageCode']); ?></td>
                                <td><?php echo htmlspecialchars($stage['stageName']); ?></td>
                                <td><?php echo htmlspecialchars($stage['stageDesc'] ?: '无'); ?></td>
                                <td><?php echo $stage['campusId'] == 1 ? '公共校区' : htmlspecialchars($stage['campusName']); ?></td>
                                <td>
                                    <?php if ($stage['isEnable']): ?>
                                        <span style="color: var(--success-color)"><i class="fa fa-check"></i> 启用</span>
                                    <?php else: ?>
                                        <span style="color: var(--danger-color)"><i class="fa fa-times"></i> 禁用</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($stage['adminName']); ?></td>
                                <td><?php echo htmlspecialchars($stage['createTime']); ?></td>
                                <td>
                                    <?php if ($canOperate): ?>
                                        <button class="btn edit-btn"
                                            data-id="<?php echo $stage['id']; ?>"
                                            data-recitetypeid="<?php echo $stage['reciteTypeId']; ?>"
                                            data-stagecode="<?php echo htmlspecialchars($stage['stageCode']); ?>"
                                            data-stagename="<?php echo htmlspecialchars($stage['stageName']); ?>"
                                            data-stagedesc="<?php echo htmlspecialchars($stage['stageDesc']); ?>"
                                            data-isenable="<?php echo $stage['isEnable']; ?>"
                                            data-remark="<?php echo htmlspecialchars($stage['remark']); ?>"
                                        >
                                            <i class="fa fa-edit"></i> 编辑
                                        </button>
                                        <button class="btn btn-danger delete-btn"
                                            data-id="<?php echo $stage['id']; ?>"
                                            data-stagename="<?php echo htmlspecialchars($stage['stageName']); ?>"
                                        >
                                            <i class="fa fa-trash"></i> 删除
                                        </button>
                                    <?php else: ?>
                                        <span class="text-muted" style="font-size: 12px;">无操作权限</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        
        <!-- 添加按钮：统一使用+号，保持和背诵种类管理一致 -->
        <div class="add-btn" id="addBtn">+</div>
    </div>

    <!-- 添加/编辑弹窗：统一弹窗结构，简化自定义样式 -->
    <div class="modal-backdrop" id="stageModal">
        <div class="modal">
            <div class="modal-header">
                <div class="modal-title" id="modalTitle">添加阶段信息</div>
                <div class="modal-close" onclick="closeModal()">&times;</div>
            </div>
            <div class="modal-body">
                <form id="stageForm" method="post">
                    <input type="hidden" name="id" id="stageId">
                    
                    <div class="form-item">
                        <label for="reciteTypeId">背诵类型 <span style="color: var(--error-color)">*</span></label>
                        <select id="reciteTypeId" name="reciteTypeId" required>
                            <option value="">请选择背诵类型</option>
                            <?php foreach ($reciteTypeList as $type): ?>
                                <option value="<?php echo $type['id']; ?>"><?php echo htmlspecialchars($type['reciteType']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-item">
                        <label for="stageCode">阶段编码 <span style="color: var(--error-color)">*</span></label>
                        <input type="text" id="stageCode" name="stageCode" maxlength="32" placeholder="例如：RJ3S、XGNS3X" required>
                    </div>
                    
                    <div class="form-item">
                        <label for="stageName">阶段名称 <span style="color: var(--error-color)">*</span></label>
                        <input type="text" id="stageName" name="stageName" maxlength="64" placeholder="例如：人教三上、新概念三下" required>
                    </div>
                    
                    <div class="form-item">
                        <label for="stageDesc">阶段描述</label>
                        <textarea id="stageDesc" name="stageDesc" rows="2" maxlength="256" placeholder="例如：适用三年级上册、人教版本教材"></textarea>
                    </div>
                    
                    <!-- 替换“是否启用”这一整块代码 -->
					<!-- 直接替换“是否启用”这一整块代码 -->
					<div class="form-item">
						<div style="display: flex; align-items: center; gap: 3px; line-height: 1;">
							<input type="checkbox" id="isEnable" name="isEnable" checked 
								   style="margin: 0; padding: 0; width: auto; height: auto;">
							<label for="isEnable" style="margin: 0; padding: 0; white-space: nowrap;">是否启用</label>
						</div>
					</div>
                    
                    <div class="form-item">
                        <label for="remark">备注信息</label>
                        <textarea id="remark" name="remark" rows="2" maxlength="128"></textarea>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button class="btn" onclick="closeModal()">
                    <i class="fa fa-times"></i> 取消
                </button>
                <button class="btn btn-primary" onclick="document.getElementById('stageForm').submit()">
                    <i class="fa fa-save"></i> <span id="submitBtnText">保存阶段</span>
                </button>
            </div>
        </div>
    </div>

    <!-- 删除确认弹窗：统一弹窗结构，简化样式 -->
    <div class="modal-backdrop" id="deleteModal">
        <div class="modal">
            <div class="modal-header">
                <div class="modal-title" style="color: var(--danger-color)">确认删除</div>
            </div>
            <div class="modal-body">
                <p>您确定要删除阶段信息 <span id="deleteStageName" class="font-medium"></span> 吗？</p>
                <p class="text-sm text-muted" style="margin-top: 10px;">删除后数据将无法恢复，请谨慎操作！</p>
                <input type="hidden" id="deleteId">
            </div>
            <div class="modal-footer">
                <button class="btn" onclick="closeDeleteModal()">
                    <i class="fa fa-times"></i> 取消
                </button>
                <button class="btn btn-danger" onclick="confirmDelete()">
                    <i class="fa fa-trash"></i> 确认删除
                </button>
            </div>
        </div>
    </div>

    <!-- 页脚：统一使用div+footer类 -->
    <div class="footer">
        <?php include '../public/copyright.php'; ?>
    </div>

    <!-- JavaScript：统一编码风格，强化弹窗锁定逻辑 -->
    <script>
        // 页面加载完成后执行
        document.addEventListener('DOMContentLoaded', function() {
            // 核心元素获取
            const stageModal = document.getElementById('stageModal');
            const deleteModal = document.getElementById('deleteModal');
            const body = document.body;

            // 初始化：确保弹窗默认隐藏
            stageModal.style.display = 'none';
            deleteModal.style.display = 'none';

            // 打开添加弹窗
            document.getElementById('addBtn').addEventListener('click', function() {
                // 互斥：关闭其他弹窗
                deleteModal.style.display = 'none';
                
                // 重置表单
                document.getElementById('modalTitle').textContent = '添加阶段信息';
                document.getElementById('submitBtnText').textContent = '保存阶段';
                document.getElementById('stageForm').reset();
                document.getElementById('stageId').value = '';
                document.getElementById('isEnable').checked = true;
                
                // 显示弹窗 + 锁定页面
                stageModal.style.display = 'flex';
                body.classList.add('modal-open');
            });
            
            // 打开编辑弹窗
            document.querySelectorAll('.edit-btn').forEach(button => {
                button.addEventListener('click', function() {
                    // 互斥：关闭其他弹窗
                    deleteModal.style.display = 'none';
                    
                    // 获取数据
                    const id = this.getAttribute('data-id');
                    const reciteTypeId = this.getAttribute('data-recitetypeid');
                    const stageCode = this.getAttribute('data-stagecode');
                    const stageName = this.getAttribute('data-stagename');
                    const stageDesc = this.getAttribute('data-stagedesc');
                    const isEnable = this.getAttribute('data-isenable') === '1';
                    const remark = this.getAttribute('data-remark');
                    
                    // 填充数据
                    document.getElementById('modalTitle').textContent = '编辑阶段信息';
                    document.getElementById('submitBtnText').textContent = '更新阶段';
                    document.getElementById('stageId').value = id;
                    document.getElementById('reciteTypeId').value = reciteTypeId;
                    document.getElementById('stageCode').value = stageCode;
                    document.getElementById('stageName').value = stageName;
                    document.getElementById('stageDesc').value = stageDesc;
                    document.getElementById('isEnable').checked = isEnable;
                    document.getElementById('remark').value = remark;
                    
                    // 显示弹窗 + 锁定页面
                    stageModal.style.display = 'flex';
                    body.classList.add('modal-open');
                });
            });
            
            // 关闭阶段弹窗
            window.closeModal = function() {
                stageModal.style.display = 'none';
                body.classList.remove('modal-open');
            }
            
            // 打开删除弹窗
            document.querySelectorAll('.delete-btn').forEach(button => {
                button.addEventListener('click', function() {
                    // 互斥：关闭其他弹窗
                    stageModal.style.display = 'none';
                    
                    // 获取数据
                    const id = this.getAttribute('data-id');
                    const stageName = this.getAttribute('data-stagename');
                    
                    // 填充数据
                    document.getElementById('deleteId').value = id;
                    document.getElementById('deleteStageName').textContent = stageName;
                    
                    // 显示弹窗 + 锁定页面
                    deleteModal.style.display = 'flex';
                    body.classList.add('modal-open');
                });
            });
            
            // 关闭删除弹窗
            window.closeDeleteModal = function() {
                deleteModal.style.display = 'none';
                body.classList.remove('modal-open');
            }
            
            // 确认删除（修正文件名：stage_info.php）
            window.confirmDelete = function() {
                const id = document.getElementById('deleteId').value;
                if (id) {
                    window.location.href = `stage_info.php?action=delete&id=${id}`;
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