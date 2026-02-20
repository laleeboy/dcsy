<?php
session_start();

// 权限验证-未登录跳转登录页
if (!isset($_SESSION['admin_info']) && !isset($_SESSION['participate_info'])) {
    header("Location: participate_login.php");
    exit();
}

// 区分管理员/学员身份
$isAdmin = isset($_SESSION['admin_info']);
$isParticipate = isset($_SESSION['participate_info']);
$currentCampusId = 0;
$currentParticipateId = 0;
$currentAdminType = 0;

// 管理员身份处理
if ($isAdmin) {
    $admin_info = $_SESSION['admin_info'];
    $currentAdminType = $admin_info['adminType']; // 当前管理员级别
    $currentAdminId = $admin_info['id']; // 当前管理员ID
    $currentCampusId = $admin_info['campusId']; // 当前管理员所属校区ID
    
    // 非10级管理员跳转对应控制台
    if ($currentAdminType != 10) {
        $dashboardMap = [
            0 => '../admin0/admin0_dashboard.php',
            1 => '../admin1/admin1_dashboard.php',
            2 => '../admin2/admin2_dashboard.php',
            11 => '../admin11/admin11_dashboard.php',
            12 => '../admin12/admin12_dashboard.php',
        ];
        $dashboardUrl = $dashboardMap[$currentAdminType] ?? 'logout.php';
        header("Location: " . $dashboardUrl);
        exit();
    }
}

// 学员身份处理
if ($isParticipate) {
    $participate_info = $_SESSION['participate_info'];
    $currentParticipateId = $participate_info['id']; // 学员ID
    $currentCampusId = $participate_info['campusId']; // 学员所属校区ID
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
 * @param int $currentCampusId 当前管理员/学员校区ID
 * @param int $currentParticipateId 当前学员ID（学员身份时必填）
 * @return bool 是否有权限操作
 */
function hasOperationPermission($conn, $recordId, $currentCampusId, $currentParticipateId = 0) {
    $sql = "SELECT campusId, participateId FROM participate_config WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $recordId);
    $stmt->execute();
    $result = $stmt->get_result();
    $record = $result->fetch_assoc();
    $stmt->close();
    
    // 无记录返回false
    if (!$record) return false;
    
    // 验证校区权限
    if ($record['campusId'] != $currentCampusId) return false;
    
    // 学员身份需额外验证所属ID
    if ($currentParticipateId > 0 && $record['participateId'] != $currentParticipateId) return false;
    
    return true;
}

/**
 * 获取背诵类别列表
 * @param mysqli $conn 数据库连接
 * @return array 背诵类别列表
 */
function getReciteTypeList($conn) {
    $sql = "SELECT id, reciteType FROM recite_type ORDER BY id ASC";
    $stmt = $conn->prepare($sql);
    $stmt->execute();
    $result = $stmt->get_result();
    $list = [];
    while ($row = $result->fetch_assoc()) {
        $list[] = $row;
    }
    $stmt->close();
    return $list;
}

/**
 * 根据背诵类别ID从stage_info_view获取专属背诵阶段列表（核心修正：改为视图查询）
 * @param mysqli $conn 数据库连接
 * @param int $reciteTypeId 背诵类别ID，0则返回空
 * @return array 对应类别的背诵阶段列表
 */
function getStageListByReciteType($conn, $reciteTypeId = 0) {
    if ($reciteTypeId <= 0) {
        return [];
    }
    // 核心修正：从stage_info_view视图查询，关联reciteTypeId字段
    $sql = "SELECT id, stageCode, stageName FROM stage_info_view WHERE reciteTypeId = ? ORDER BY id ASC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $reciteTypeId);
    $stmt->execute();
    $result = $stmt->get_result();
    $list = [];
    while ($row = $result->fetch_assoc()) {
        $list[] = $row;
    }
    $stmt->close();
    return $list;
}

/**
 * 获取本校区学员列表（仅启用状态）
 * @param mysqli $conn 数据库连接
 * @param int $currentCampusId 当前校区ID
 * @return array 学员列表
 */
function getCampusParticipateList($conn, $currentCampusId) {
    $sql = "SELECT id, loginName, nickName FROM participate_info_view WHERE campusId = ? AND isEnable = 1 ORDER BY nickName ASC, id ASC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $currentCampusId);
    $stmt->execute();
    $result = $stmt->get_result();
    $list = [];
    while ($row = $result->fetch_assoc()) {
        $list[] = $row;
    }
    $stmt->close();
    return $list;
}

// 处理删除操作
if (isset($_GET['action']) && $_GET['action'] == 'delete' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    if ($id <= 0) {
        $error = "无效的记录ID";
    } else {
        // 验证操作权限
        if (!hasOperationPermission($conn, $id, $currentCampusId, $currentParticipateId)) {
            $error = "无权删除该记录（仅允许操作本校区/本人数据）";
        } else {
            // 删除数据库记录
            $sql = "DELETE FROM participate_config WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            if ($stmt->execute()) {
                $message = "背诵参数配置已成功删除";
            } else {
                $error = "删除失败：" . $conn->error;
            }
            $stmt->close();
        }
    }
}

// 处理表单提交（新增/编辑）
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $id = intval($_POST['id'] ?? 0);
    $participateId = intval($_POST['participateId'] ?? 0);
    $reciteTypeId = intval($_POST['reciteTypeId'] ?? 0);
    $defaultStageId = intval($_POST['defaultStageId'] ?? 0);
    $perReciteNum = intval($_POST['perReciteNum'] ?? 10);
    $remark = trim($_POST['remark'] ?? '');

    // 基础验证
    if ($perReciteNum < 1 || $perReciteNum > 100) {
        $error = "每次背诵条目数量需在1-100之间";
    } elseif (empty($reciteTypeId)) {
        $error = "背诵类别不能为空";
    } elseif (empty($defaultStageId)) {
        $error = "默认背诵阶段不能为空";
    } else {
        // 学员身份强制使用自身ID
        if ($isParticipate) {
            $participateId = $currentParticipateId;
        } elseif ($participateId <= 0) {
            $error = "学员ID不能为空";
        }

        if (empty($error)) {
            try {
                if ($id > 0) {
                    // 编辑操作：验证权限
                    if (!hasOperationPermission($conn, $id, $currentCampusId, $currentParticipateId)) {
                        throw new Exception("无权编辑该记录（仅允许操作本校区/本人数据）");
                    }

                    // 更新记录
                    $sql = "UPDATE participate_config SET 
                            reciteTypeId = ?, 
                            defaultStageId = ?, 
                            perReciteNum = ?, 
                            remark = ?, 
                            updateTime = NOW() 
                            WHERE id = ?";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("iiisi", $reciteTypeId, $defaultStageId, $perReciteNum, $remark, $id);
                    if (!$stmt->execute()) {
                        throw new Exception("更新失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "背诵参数配置已成功更新";

                } else {
                    // 新增操作
                    $sql = "INSERT INTO participate_config 
                            (participateId, reciteTypeId, defaultStageId, perReciteNum, campusId, remark, updateTime) 
                            VALUES (?, ?, ?, ?, ?, ?, NOW())";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("iiiiis", $participateId, $reciteTypeId, $defaultStageId, $perReciteNum, $currentCampusId, $remark);
                    if (!$stmt->execute()) {
                        throw new Exception("添加失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "背诵参数配置已成功添加";                   
                }
            } catch (Exception $e) {
                $error = $e->getMessage();
            }
        }
    }
}

// 获取编辑的记录信息
$editRecord = null;
$editStageList = []; // 编辑时存储当前类别的阶段列表
if (isset($_GET['action']) && $_GET['action'] == 'edit' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    if ($id > 0) {
        // 验证操作权限
        if (!hasOperationPermission($conn, $id, $currentCampusId, $currentParticipateId)) {
            $error = "无权编辑该记录（仅允许操作本校区/本人数据）";
        } else {
            $sql = "SELECT * FROM participate_config WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows == 1) {
                $editRecord = $result->fetch_assoc();
                // 根据编辑记录的背诵类别ID，从stage_info_view获取对应阶段列表
                $editStageList = getStageListByReciteType($conn, $editRecord['reciteTypeId']);
            } else {
                $error = "背诵参数配置记录不存在";
            }
            $stmt->close();
        }
    } else {
        $error = "无效的记录ID";
    }
}

// 获取数据列表（仅本校区/本人数据）
$configList = [];
$sql = "SELECT * FROM participate_config_view WHERE campusId = ?";
if ($isParticipate) {
    $sql .= " AND participateId = ?";
}
$sql .= " ORDER BY updateTime DESC";

$stmt = $conn->prepare($sql);
if ($stmt) {
    if ($isParticipate) {
        $stmt->bind_param("ii", $currentCampusId, $currentParticipateId);
    } else {
        $stmt->bind_param("i", $currentCampusId);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $configList[] = $row;
    }
    $stmt->close();
} else {
    $error = "获取背诵参数配置列表失败：" . $conn->error;
}

// 获取下拉列表数据
$reciteTypeList = getReciteTypeList($conn);
// 管理员身份时获取本校区学员列表
$participateList = [];
if ($isAdmin) {
    $participateList = getCampusParticipateList($conn, $currentCampusId);
}

// 预加载所有背诵类别对应的阶段数据（用于前端无AJAX时直接使用）
$allStageData = [];
foreach ($reciteTypeList as $type) {
    $allStageData[$type['id']] = getStageListByReciteType($conn, $type['id']);
}

// 关闭数据库连接
$conn->close();

// 生成返回控制台链接
if ($isAdmin) {
    $dashboardUrl = "../admin{$currentAdminType}/admin{$currentAdminType}_dashboard.php";
} else {
    $dashboardUrl = "participate_dashboard.php";
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="../mystyle.css">
    <title><?php echo $isAdmin ? '学员背诵参数管理' : '我的背诵参数设置'; ?></title>
    <style>       
        /* 学员下拉框样式优化 */
        .participate-select {
            width: 100%;
            padding: 8px;
            border: 1px solid #ddd;
            border-radius: 4px;
            font-size: 14px;
        }
        /* 未选择类别时隐藏背诵阶段 */
        .stage-item {
            display: none;
        }
    </style>
</head>
<body>
    <!-- 顶部导航 -->
    <div class="header">
        <a href="<?php echo $dashboardUrl; ?>">返回控制台</a>
        <span><?php echo $isAdmin ? '学员背诵参数管理' : '我的背诵参数设置'; ?></span>
        <span class="admin-info">
            <?php 
            if ($isAdmin) {
                echo htmlspecialchars($admin_info['adminName']) . "（{$currentAdminType}级）| 当前校区：{$currentCampusId}";
            } else {
                echo htmlspecialchars($participate_info['nickName']) . " | 学员ID：{$currentParticipateId}";
            }
            ?>
        </span>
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
        
        <!-- 背诵参数配置列表 -->
        <div class="section-title">
            <?php echo $isAdmin ? '学员背诵参数列表' : '我的背诵参数列表'; ?>
            (共 <?php echo count($configList); ?> 条记录)
        </div>
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>编号</th>
                        <?php if ($isAdmin): ?><th>学员ID</th><th>学员名称</th><?php endif; ?>
                        <th>背诵类别</th>
                        <th>默认背诵阶段</th>
                        <th>每次背诵数量</th>
                        <th>最后更新时间</th>
                        <th>备注</th>
                        <th>操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($configList)): ?>
                        <tr>
                            <td colspan="<?php echo $isAdmin ? 9 : 8; ?>" style="text-align: center; padding: 30px;">
                                暂无背诵参数配置数据，点击右下角"+"添加
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($configList as $config): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($config['id']); ?></td>
                                <?php if ($isAdmin): ?>
                                    <td><?php echo htmlspecialchars($config['participateId']); ?></td>
                                    <td><?php echo htmlspecialchars($config['nickName'] ?: '无'); ?></td>
                                <?php endif; ?>
                                <td><?php echo htmlspecialchars($config['reciteType']); ?></td>
                                <td><?php echo htmlspecialchars($config['stageCode'] . '-' . $config['stageName']); ?></td>
                                <td><?php echo htmlspecialchars($config['perReciteNum']); ?></td>
                                <td><?php echo htmlspecialchars($config['updateTime']); ?></td>
                                <td><?php echo htmlspecialchars($config['remark'] ?: '无'); ?></td>
                                <td>
                                    <button class="btn edit-btn"
                                        data-id="<?php echo $config['id']; ?>"
                                        data-participateid="<?php echo $config['participateId']; ?>"
                                        data-recitetypeid="<?php echo $config['reciteTypeId']; ?>"
                                        data-defaultstageid="<?php echo $config['defaultStageId']; ?>"
                                        data-perrecitenum="<?php echo $config['perReciteNum']; ?>"
                                        data-remark="<?php echo htmlspecialchars($config['remark']); ?>">
                                        编辑
                                    </button>
                                    <button class="btn btn-danger delete-btn"
                                        data-id="<?php echo $config['id']; ?>"
                                        data-participatename="<?php echo htmlspecialchars($config['nickName'] ?: $config['participateId']); ?>">
                                        删除
                                    </button>
                                    <?php if ($isParticipate): ?>
                                        <a href="recite_content.php?configId=<?php echo $config['id']; ?>" class="btn btn-study">进入学习</a>
                                    <?php endif; ?>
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
    <div class="modal-backdrop" id="configModal">
        <div class="modal">
            <div class="modal-header">
                <div class="modal-title" id="modalTitle">添加背诵参数配置</div>
                <div class="modal-close" onclick="closeModal()">&times;</div>
            </div>
            <div class="modal-body">
                <form id="configForm" method="post">
                    <input type="hidden" name="id" id="configId">
                    
                    <?php if ($isAdmin): ?>
                    <div class="form-row">
                        <div class="form-item">
                            <label for="participateId">选择学员 <span style="color: #f5222d;">*</span></label>
                            <select id="participateId" name="participateId" class="participate-select" required>
                                <option value="">请选择学员</option>
                                <?php if (!empty($participateList)): ?>
                                    <?php foreach ($participateList as $item): ?>
                                        <option value="<?php echo $item['id']; ?>">
                                            <?php echo htmlspecialchars($item['id']) . ' - ' . htmlspecialchars($item['nickName'] ?: $item['loginName']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                            <?php if (empty($participateList)): ?>
                                <div style="color: #999; font-size: 12px; margin-top: 5px;">本校区暂无启用的学员，请先添加学员</div>
                            <?php endif; ?>
                        </div>
                        <div class="form-item">
                            <label for="reciteTypeId">背诵类别 <span style="color: #f5222d;">*</span></label>
                            <select id="reciteTypeId" name="reciteTypeId" required onchange="loadStageByReciteType(this.value)">
                                <option value="">请选择背诵类别</option>
                                <?php foreach ($reciteTypeList as $item): ?>
                                    <option value="<?php echo $item['id']; ?>" <?php echo $editRecord && $editRecord['reciteTypeId'] == $item['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($item['reciteType']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <!-- 管理员视角：背诵阶段（默认隐藏，选类别后显示） -->
                    <div class="form-row stage-item" id="stageRow">
                        <div class="form-item">
                            <label for="defaultStageId">默认背诵阶段 <span style="color: #f5222d;">*</span></label>
                            <select id="defaultStageId" name="defaultStageId" required>
                                <option value="">请选择背诵阶段</option>
                                <?php if (!empty($editStageList)): ?>
                                    <!-- 编辑时：回显当前类别的阶段（来自stage_info_view） -->
                                    <?php foreach ($editStageList as $item): ?>
                                        <option value="<?php echo $item['id']; ?>" <?php echo $editRecord && $editRecord['defaultStageId'] == $item['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($item['stageCode'] . '-' . $item['stageName']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                        </div>
                        <div class="form-item">
                            <label for="perReciteNum">每次背诵条目数量 <span style="color: #f5222d;">*</span></label>
                            <input type="number" id="perReciteNum" name="perReciteNum" min="1" max="100" placeholder="请输入1-100之间的数字" required value="<?php echo $editRecord ? $editRecord['perReciteNum'] : 10; ?>">
                        </div>
                    </div>
                    <?php else: ?>
                        <!-- 学员视角 -->
                        <input type="hidden" name="participateId" value="<?php echo $currentParticipateId; ?>">
                        <div class="form-row">
                            <div class="form-item">
                                <label for="reciteTypeId">背诵类别 <span style="color: #f5222d;">*</span></label>
                                <select id="reciteTypeId" name="reciteTypeId" required onchange="loadStageByReciteType(this.value)">
                                    <option value="">请选择背诵类别</option>
                                    <?php foreach ($reciteTypeList as $item): ?>
                                        <option value="<?php echo $item['id']; ?>" <?php echo $editRecord && $editRecord['reciteTypeId'] == $item['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($item['reciteType']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <!-- 学员视角：背诵阶段（默认隐藏，选类别后显示） -->
                            <div class="form-item stage-item" id="stageItem">
                                <label for="defaultStageId">默认背诵阶段 <span style="color: #f5222d;">*</span></label>
                                <select id="defaultStageId" name="defaultStageId" required>
                                    <option value="">请选择背诵阶段</option>
                                    <?php if (!empty($editStageList)): ?>
                                        <!-- 编辑时：回显当前类别的阶段（来自stage_info_view） -->
                                        <?php foreach ($editStageList as $item): ?>
                                            <option value="<?php echo $item['id']; ?>" <?php echo $editRecord && $editRecord['defaultStageId'] == $item['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($item['stageCode'] . '-' . $item['stageName']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </select>
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-item">
                                <label for="perReciteNum">每次背诵条目数量 <span style="color: #f5222d;">*</span></label>
                                <input type="number" id="perReciteNum" name="perReciteNum" min="1" max="100" placeholder="请输入1-100之间的数字" required value="<?php echo $editRecord ? $editRecord['perReciteNum'] : 10; ?>">
                            </div>
                        </div>
                    <?php endif; ?>
                    
                    <div class="form-row">
                        <div class="form-item" style="flex: 2;">
                            <label for="remark">备注信息</label>
                            <textarea id="remark" name="remark" rows="2" maxlength="128" placeholder="请输入备注信息（选填）"><?php echo $editRecord ? htmlspecialchars($editRecord['remark']) : ''; ?></textarea>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button class="btn" onclick="closeModal()">取消</button>
                <button class="btn btn-primary" onclick="document.getElementById('configForm').submit()" <?php echo $isAdmin && empty($participateList) ? 'disabled' : ''; ?>>
                    <span id="submitBtnText">保存配置</span>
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
                <p>您确定要删除学员 <span id="deleteParticipateName" style="font-weight: bold;"></span> 的背诵参数配置吗？</p>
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
        // 初始化：从PHP后端获取所有背诵类别对应的阶段数据（来自stage_info_view）
        const allStageData = <?php echo json_encode($allStageData, JSON_UNESCAPED_UNICODE); ?>;

        document.addEventListener('DOMContentLoaded', function() {
            // 完全对齐参考文件的变量命名和初始化逻辑
            const configModal = document.getElementById('configModal');
            const deleteModal = document.getElementById('deleteModal');
            const body = document.body;

            // 初始化：确保页面加载时两个弹窗都处于隐藏状态
            configModal.style.display = 'none';
            deleteModal.style.display = 'none';

            // 编辑时，若已选择背诵类别，自动显示背诵阶段行/列
            const reciteTypeId = document.getElementById('reciteTypeId').value;
            if (reciteTypeId > 0) {
                <?php if ($isAdmin): ?>
                    document.getElementById('stageRow').style.display = 'flex';
                <?php else: ?>
                    document.getElementById('stageItem').style.display = 'block';
                <?php endif; ?>
            }

            // 打开添加弹窗
            document.getElementById('addBtn').addEventListener('click', function() {
                // 先确保删除弹窗是关闭的
                deleteModal.style.display = 'none';
                
                document.getElementById('modalTitle').textContent = '添加背诵参数配置';
                document.getElementById('submitBtnText').textContent = '保存配置';
                document.getElementById('configForm').reset();
                document.getElementById('configId').value = '';
                document.getElementById('perReciteNum').value = '10';
                // 重置背诵阶段为隐藏
                <?php if ($isAdmin): ?>
                    document.getElementById('stageRow').style.display = 'none';
                <?php else: ?>
                    document.getElementById('stageItem').style.display = 'none';
                <?php endif; ?>
                document.getElementById('defaultStageId').innerHTML = '<option value="">请选择背诵阶段</option>';
                
                configModal.style.display = 'flex';
                body.classList.add('modal-open');
            });

            // 打开编辑弹窗
            document.querySelectorAll('.edit-btn').forEach(button => {
                button.addEventListener('click', function() {
                    // 先确保删除弹窗是关闭的
                    deleteModal.style.display = 'none';
                    
                    const id = this.getAttribute('data-id');
                    const participateId = this.getAttribute('data-participateid');
                    const reciteTypeId = this.getAttribute('data-recitetypeid');
                    const defaultStageId = this.getAttribute('data-defaultstageid');
                    const perReciteNum = this.getAttribute('data-perrecitenum');
                    const remark = this.getAttribute('data-remark');
                    
                    document.getElementById('modalTitle').textContent = '编辑背诵参数配置';
                    document.getElementById('submitBtnText').textContent = '更新配置';
                    document.getElementById('configId').value = id;
                    
                    <?php if ($isAdmin): ?>
                        // 编辑时选中对应的学员
                        document.getElementById('participateId').value = participateId;
                    <?php endif; ?>
                    
                    document.getElementById('reciteTypeId').value = reciteTypeId;
                    document.getElementById('perReciteNum').value = perReciteNum;
                    document.getElementById('remark').value = remark;
                    
                    // 根据背诵类别ID加载对应阶段（来自stage_info_view）并显示
                    loadStageByReciteType(reciteTypeId, defaultStageId);
                    <?php if ($isAdmin): ?>
                        document.getElementById('stageRow').style.display = 'flex';
                    <?php else: ?>
                        document.getElementById('stageItem').style.display = 'block';
                    <?php endif; ?>
                    
                    configModal.style.display = 'flex';
                    body.classList.add('modal-open');
                });
            });

            // 关闭配置弹窗
            window.closeModal = function() {
                configModal.style.display = 'none';
                body.classList.remove('modal-open');
            }

            // 打开删除弹窗
            document.querySelectorAll('.delete-btn').forEach(button => {
                button.addEventListener('click', function() {
                    // 先确保添加/编辑弹窗是关闭的
                    configModal.style.display = 'none';
                    
                    const id = this.getAttribute('data-id');
                    const participateName = this.getAttribute('data-participatename');
                    
                    document.getElementById('deleteId').value = id;
                    document.getElementById('deleteParticipateName').textContent = participateName;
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
                    window.location.href = `participate_config.php?action=delete&id=${id}`;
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

        /**
         * 核心函数：根据背诵类别ID加载stage_info_view中的专属背诵阶段
         * @param {number} reciteTypeId 背诵类别ID
         * @param {number} selectedStageId 编辑时需要选中的阶段ID（可选）
         */
        function loadStageByReciteType(reciteTypeId, selectedStageId = 0) {
            const stageSelect = document.getElementById('defaultStageId');
            // 清空原有选项
            stageSelect.innerHTML = '<option value="">请选择背诵阶段</option>';
            
            // 类别ID无效时，隐藏阶段并返回
            if (reciteTypeId <= 0 || !allStageData[reciteTypeId]) {
                <?php if ($isAdmin): ?>
                    document.getElementById('stageRow').style.display = 'none';
                <?php else: ?>
                    document.getElementById('stageItem').style.display = 'none';
                <?php endif; ?>
                return;
            }

            // 从预加载的allStageData中获取对应类别的阶段（来自stage_info_view）
            const stages = allStageData[reciteTypeId] || [];

            // 加载阶段选项
            stages.forEach(stage => {
                const option = document.createElement('option');
                option.value = stage.id;
                option.textContent = `${stage.stageCode}-${stage.stageName}`;
                // 编辑时选中指定阶段
                if (stage.id == selectedStageId) {
                    option.selected = true;
                }
                stageSelect.appendChild(option);
            });

            // 显示背诵阶段行/列
            <?php if ($isAdmin): ?>
                document.getElementById('stageRow').style.display = 'flex';
            <?php else: ?>
                document.getElementById('stageItem').style.display = 'block';
            <?php endif; ?>
        }
    </script>
</body>
</html>