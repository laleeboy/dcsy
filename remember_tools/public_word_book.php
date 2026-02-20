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

// 验证管理员级别（仅1~2级、10级可操作）
$allowedAdminTypes = [1, 2, 10];
if (!in_array($currentAdminType, $allowedAdminTypes)) {
    die("无权限访问该页面");
}

// 引入数据库连接
include '../db_connection.php';

// 初始化提示信息
$error = '';
$message = '';

/**
 * 验证记录操作权限
 * @param mysqli $conn 数据库连接
 * @param int $recordId 记录ID
 * @param int $currentAdminId 当前管理员ID
 * @param int $currentAdminType 当前管理员级别
 * @return bool 是否有权限操作
 */
function hasOperationPermission($conn, $recordId, $currentAdminId, $currentAdminType) {
    // 1~2级管理员拥有全部操作权限
    if (in_array($currentAdminType, [1, 2])) {
        return true;
    }
    
    // 10级管理员权限逻辑：
    // 1. 先判断记录是否为公共校区（campusId=1），若是则直接无权限
    // 2. 非公共校区时，仅能操作自己添加的记录
    if ($currentAdminType == 10) {
        $sql = "SELECT adminId, campusId FROM public_word_book WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $recordId);
        $stmt->execute();
        $result = $stmt->get_result();
        $record = $result->fetch_assoc();
        $stmt->close();
        
        // 记录不存在 或 是公共校区单词 → 无权限
        if (!$record || $record['campusId'] == 1) {
            return false;
        }
        
        // 非公共校区，判断是否是自己添加的
        return $record['adminId'] == $currentAdminId;
    }
    
    return false;
}

/**
 * 检查单词唯一性（排除当前编辑ID）
 * @param mysqli $conn 数据库连接
 * @param string $word 英文单词
 * @param int $excludeId 排除的ID（编辑时用）
 * @return bool 是否已存在
 */
function isWordExists($conn, $word, $excludeId = 0) {
    $sql = "SELECT id FROM public_word_book WHERE word = ?";
    if ($excludeId > 0) {
        $sql .= " AND id != ?";
    }
    $stmt = $conn->prepare($sql);
    if ($excludeId > 0) {
        $stmt->bind_param("si", $word, $excludeId);
    } else {
        $stmt->bind_param("s", $word);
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
        if (!hasOperationPermission($conn, $id, $currentAdminId, $currentAdminType)) {
            $error = "无权删除该记录（10级管理员仅可删除自己添加的非公共校区单词）";
        } else {
            // 删除数据库记录
            $sql = "DELETE FROM public_word_book WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            if ($stmt->execute()) {
                $message = "单词已成功删除";
            } else {
                $error = "删除失败：" . $conn->error;
            }
            $stmt->close();
        }
    }
}

// 处理表单提交（新增/编辑）
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $word = trim($_POST['word'] ?? '');
    $phonetic = trim($_POST['phonetic'] ?? '');
    $cnMean = trim($_POST['cnMean'] ?? '');
    $exampleSent = trim($_POST['exampleSent'] ?? '');
    $exampleCn = trim($_POST['exampleCn'] ?? '');
    $isEnable = isset($_POST['isEnable']) ? 1 : 0;
    $remark = trim($_POST['remark'] ?? '');
    $id = intval($_POST['id'] ?? 0);
    $originalCampusId = intval($_POST['originalCampusId'] ?? 0); // 获取原校区ID
    
    // 核心修复：加固校区ID赋值逻辑
    $campusId = $currentCampusId;
    // 编辑模式：优先使用原校区ID（确保取消公共校区时保留原校区）
    if ($id > 0 && $originalCampusId > 0) {
        $campusId = $originalCampusId;
    }
    // 1-2级管理员勾选「公共校区」时，强制设为1（最高优先级）
    if (in_array($currentAdminType, [1, 2]) && isset($_POST['campusId']) && intval($_POST['campusId']) == 1) {
        $campusId = 1;
    }

    // 基础验证
    if (empty($word)) {
        $error = "英文单词不能为空";
    } elseif (strlen($word) > 64) {
        $error = "英文单词不能超过64个字符";
    } elseif (empty($cnMean)) {
        $error = "中文释义不能为空";
    } elseif (strlen($phonetic) > 128) {
        $error = "单词音标不能超过128个字符";
    } elseif (strlen($remark) > 128) {
        $error = "备注信息不能超过128个字符";
    } else {
        // 检查单词唯一性
        if (isWordExists($conn, $word, $id)) {
            $error = "该英文单词已存在，请更换";
        } else {
            try {
                if ($id > 0) {
                    // 编辑操作：验证权限
                    if (!hasOperationPermission($conn, $id, $currentAdminId, $currentAdminType)) {
                        throw new Exception("无权编辑该记录（10级管理员仅可编辑自己添加的非公共校区单词）");
                    }

                    // 更新记录（1-2级可修改校区，10级不可改）
                    $sql = "UPDATE public_word_book SET 
                            word = ?, 
                            phonetic = ?, 
                            cnMean = ?, 
                            exampleSent = ?, 
                            exampleCn = ?, 
                            isEnable = ?, 
                            remark = ?,
                            updateTime = NOW()";
                    // 1-2级管理员可修改校区
                    $bindParams = [$word, $phonetic, $cnMean, $exampleSent, $exampleCn, $isEnable, $remark];
                    $bindType = "sssssis"; // 核心修复：删除空格，正确类型字符串
                    if (in_array($currentAdminType, [1, 2])) {
                        $sql .= ", campusId = ?";
                        $bindParams[] = $campusId;
                        $bindType .= "i"; // campusId(i)
                    }
                    $sql .= " WHERE id = ?";
                    $bindParams[] = $id;
                    $bindType .= "i"; // id(i)
                    
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    
                    // 核心修复：兼容所有PHP版本的参数绑定
                    $params = [];
                    foreach ($bindParams as $key => $value) {
                        $params[$key] = &$bindParams[$key]; // 必须传引用
                    }
                    array_unshift($params, $bindType);
                    call_user_func_array([$stmt, 'bind_param'], $params);
                    
                    if (!$stmt->execute()) {
                        throw new Exception("更新失败：" . $conn->error . " | SQL: " . $sql . " | campusId: " . $campusId);
                    }
                    $stmt->close();
                    $message = "单词信息已成功更新（校区ID：{$campusId}）";

                } else {
                    // 新增操作（adminId自动使用当前管理员ID）
                    $sql = "INSERT INTO public_word_book 
                            (word, phonetic, cnMean, exampleSent, exampleCn, isEnable, adminId, campusId, remark, createTime, updateTime) 
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())";
                    $stmt = $conn->prepare($sql);
                    if (!$stmt) {
                        throw new Exception("数据库错误：" . $conn->error);
                    }
                    $stmt->bind_param("sssssiiis", $word, $phonetic, $cnMean, $exampleSent, $exampleCn, $isEnable, $currentAdminId, $campusId, $remark);
                    if (!$stmt->execute()) {
                        throw new Exception("添加失败：" . $conn->error);
                    }
                    $stmt->close();
                    $message = "单词已成功添加（校区ID：{$campusId}）";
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
        if (!hasOperationPermission($conn, $id, $currentAdminId, $currentAdminType)) {
            $error = "无权编辑该记录（10级管理员仅可编辑自己添加的非公共校区单词）";
        } else {
            // 直接查原表获取真实campusId
            $sql = "SELECT * FROM public_word_book WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows == 1) {
                $editRecord = $result->fetch_assoc();
            } else {
                $error = "单词记录不存在";
            }
            $stmt->close();
        }
    } else {
        $error = "无效的记录ID";
    }
}

// 获取数据列表：1/2级管理员看所有单词，10级看本校区+公共校区
$wordList = [];
$adminTableName = "admin_info";
$campusTableName = "campus_info";

if (in_array($currentAdminType, [1, 2])) {
    // 1/2级管理员：查询所有单词
    $sql = "SELECT w.*, a.adminName, c.campusName 
            FROM public_word_book w
            LEFT JOIN {$adminTableName} a ON w.adminId = a.id
            LEFT JOIN {$campusTableName} c ON w.campusId = c.id
            ORDER BY w.createTime DESC";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $wordList[] = $row;
        }
        $stmt->close();
    } else {
        $error = "获取单词列表失败：" . $conn->error;
    }
} else {
    // 10级管理员：仅查询本校区+公共校区的单词
    $sql = "SELECT w.*, a.adminName, c.campusName 
            FROM public_word_book w
            LEFT JOIN {$adminTableName} a ON w.adminId = a.id
            LEFT JOIN {$campusTableName} c ON w.campusId = c.id
            WHERE w.campusId = ? OR w.campusId = 1 
            ORDER BY w.createTime DESC";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param("i", $currentCampusId);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $wordList[] = $row;
        }
        $stmt->close();
    } else {
        $error = "获取单词列表失败：" . $conn->error;
    }
}

// 提前获取当前管理员可操作的所有ID（优化性能）
$operableIds = [];
if (in_array($currentAdminType, [1, 2])) {
    $operableIds = array_column($wordList, 'id');
} else {
    // 10级管理员可操作ID：自己添加的+非公共校区
    $sql = "SELECT id FROM public_word_book WHERE adminId = ? AND campusId != 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $currentAdminId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $operableIds[] = $row['id'];
    }
    $stmt->close();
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
    <link rel="stylesheet" href="../mystyle.css">
    <title>公共单词表管理</title>
</head>
<body>
    <!-- 顶部导航 -->
    <div class="header">
        <a href="<?php echo $dashboardUrl; ?>">返回控制台</a>
        <span>公共单词表管理</span>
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
        
        <!-- 单词列表 -->
        <div class="section-title">公共单词列表 (共 <?php echo count($wordList); ?> 条记录)</div>
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>英文单词</th>
                        <th>音标</th>
                        <th>中文释义</th>
                        <th>英文例句</th>
                        <th>例句翻译</th>
                        <th>状态</th>
                        <th>创建人</th>
                        <th>校区ID/名称</th>
                        <th>操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($wordList)): ?>
                        <tr>
                            <td colspan="9" style="text-align: center; padding: 30px;">暂无单词数据</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($wordList as $word): ?>
                            <?php 
                            // 核心：权限判断（保留原规则）
                            $canOperate = in_array($word['id'], $operableIds);
                            $campusDisplay = "ID:{$word['campusId']} | " . htmlspecialchars($word['campusName'] ?: '未知');
                            ?>
                            <tr>
                                <td><?php echo htmlspecialchars($word['word']); ?></td>
                                <td><?php echo htmlspecialchars($word['phonetic'] ?: '无'); ?></td>
                                <td><?php echo htmlspecialchars($word['cnMean']); ?></td>
                                <td><?php echo htmlspecialchars($word['exampleSent'] ?: '无'); ?></td>
                                <td><?php echo htmlspecialchars($word['exampleCn'] ?: '无'); ?></td>
                                <td>
                                    <?php if ($word['isEnable']): ?>
                                        <span style="color: green;">启用</span>
                                    <?php else: ?>
                                        <span style="color: red;">禁用</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($word['adminName'] ?? '未知'); ?></td>
                                <td>
                                    <?php echo $campusDisplay; ?>
                                    <?php if ($word['campusId'] == 1): ?>
                                        <span style="background: #e6f7ff; color: #1890ff; padding: 2px 5px; border-radius: 3px; font-size: 12px;">公共</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($canOperate): ?>
                                        <!-- 编辑按钮 -->
                                        <button class="btn edit-btn"
                                            data-id="<?php echo $word['id']; ?>"
                                            data-word="<?php echo htmlspecialchars($word['word']); ?>"
                                            data-phonetic="<?php echo htmlspecialchars($word['phonetic']); ?>"
                                            data-cnmean="<?php echo htmlspecialchars($word['cnMean']); ?>"
                                            data-examplesent="<?php echo htmlspecialchars($word['exampleSent']); ?>"
                                            data-examplecn="<?php echo htmlspecialchars($word['exampleCn']); ?>"
                                            data-isenable="<?php echo $word['isEnable']; ?>"
                                            data-remark="<?php echo htmlspecialchars($word['remark']); ?>"
                                            data-campusid="<?php echo $word['campusId']; ?>">
                                            编辑
                                        </button>
                                        <!-- 删除按钮 -->
                                        <button class="btn btn-danger delete-btn"
                                            data-id="<?php echo $word['id']; ?>"
                                            data-word="<?php echo htmlspecialchars($word['word']); ?>">
                                            删除
                                        </button>
                                    <?php else: ?>
                                        <span style="color: #999; font-size: 12px;">无操作权限</span>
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
    <div class="modal-backdrop" id="wordModal">
        <div class="modal">
            <div class="modal-header">
                <div class="modal-title" id="modalTitle">添加单词</div>
                <div class="modal-close" onclick="closeModal()">&times;</div>
            </div>
            <div class="modal-body">
                <form id="wordForm" method="post">
                    <input type="hidden" name="id" id="wordId">
                    <input type="hidden" name="originalCampusId" id="originalCampusId" value="">
                    
                    <div class="form-row">
                        <div class="form-item">
                            <label for="word">英文单词 <span style="color: #f5222d;">*</span></label>
                            <input type="text" id="word" name="word" maxlength="64" placeholder="例如：apple、computer" required>
                        </div>
                        <div class="form-item">
                            <label for="phonetic">单词音标</label>
                            <input type="text" id="phonetic" name="phonetic" maxlength="128" placeholder="例如：/ˈæpl/（英/美音）">
                        </div>
                    </div>
                    
                    <div class="form-item">
                        <label for="cnMean">中文释义 <span style="color: #f5222d;">*</span></label>
                        <textarea id="cnMean" name="cnMean" rows="2" placeholder="例如：苹果，苹果树；苹果公司" required></textarea>
                    </div>
                    
                    <div class="form-item">
                        <label for="exampleSent">英文例句</label>
                        <textarea id="exampleSent" name="exampleSent" rows="2" placeholder="例如：I have an apple every day."></textarea>
                    </div>
                    
                    <div class="form-item">
                        <label for="exampleCn">例句中文翻译</label>
                        <textarea id="exampleCn" name="exampleCn" rows="2" placeholder="例如：我每天吃一个苹果。"></textarea>
                    </div>
                    
                    <div class="form-row">
                        <?php if (in_array($currentAdminType, [1, 2])): ?>                    
                        <div class="form-item">
                            <label>
                                <input type="checkbox" id="setPublicCampus" name="campusId" value="1">
                                设为公共校区（campusId=1）
                            </label>
                        </div>
                        <?php endif; ?>
                        
                        <div class="form-item">
                            <label>
                                <input type="checkbox" id="isEnable" name="isEnable" checked>
                                是否启用
                            </label>
                        </div>
                    </div>

                    <div class="form-item">
                        <label for="remark">备注信息</label>
                        <textarea id="remark" name="remark" rows="2" maxlength="128"></textarea>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button class="btn" onclick="closeModal()">取消</button>
                <button class="btn btn-primary" onclick="document.getElementById('wordForm').submit()">
                    <span id="submitBtnText">保存单词</span>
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
                <p>您确定要删除单词 <span id="deleteWordName" style="font-weight: bold;"></span> 吗？</p>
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
            const wordModal = document.getElementById('wordModal');
            const deleteModal = document.getElementById('deleteModal');
            const body = document.body;

            // 初始化：确保页面加载时两个弹窗都处于隐藏状态
            wordModal.style.display = 'none';
            deleteModal.style.display = 'none';

            // 打开添加弹窗
            document.getElementById('addBtn').addEventListener('click', function() {
                // 先确保删除弹窗是关闭的
                deleteModal.style.display = 'none';
                
                document.getElementById('modalTitle').textContent = '添加单词';
                document.getElementById('submitBtnText').textContent = '保存单词';
                document.getElementById('wordForm').reset();
                document.getElementById('wordId').value = '';
                document.getElementById('originalCampusId').value = '';
                document.getElementById('isEnable').checked = true;
                <?php if (in_array($currentAdminType, [1, 2])): ?>
                document.getElementById('setPublicCampus').checked = false;
                <?php endif; ?>
                
                wordModal.style.display = 'flex';
                body.classList.add('modal-open');
            });

            // 打开编辑弹窗
            document.querySelectorAll('.edit-btn').forEach(button => {
                button.addEventListener('click', function() {
                    // 先确保删除弹窗是关闭的
                    deleteModal.style.display = 'none';
                    
                    const id = this.getAttribute('data-id');
                    const word = this.getAttribute('data-word');
                    const phonetic = this.getAttribute('data-phonetic');
                    const cnMean = this.getAttribute('data-cnmean');
                    const exampleSent = this.getAttribute('data-examplesent');
                    const exampleCn = this.getAttribute('data-examplecn');
                    const isEnable = this.getAttribute('data-isenable') === '1';
                    const remark = this.getAttribute('data-remark');
                    const campusId = this.getAttribute('data-campusid');
                    
                    document.getElementById('modalTitle').textContent = '编辑单词';
                    document.getElementById('submitBtnText').textContent = '更新单词';
                    document.getElementById('wordId').value = id;
                    document.getElementById('originalCampusId').value = campusId;
                    document.getElementById('word').value = word;
                    document.getElementById('phonetic').value = phonetic;
                    document.getElementById('cnMean').value = cnMean;
                    document.getElementById('exampleSent').value = exampleSent;
                    document.getElementById('exampleCn').value = exampleCn;
                    document.getElementById('isEnable').checked = isEnable;
                    document.getElementById('remark').value = remark;
                    <?php if (in_array($currentAdminType, [1, 2])): ?>
                    document.getElementById('setPublicCampus').checked = campusId == 1;
                    <?php endif; ?>
                    
                    wordModal.style.display = 'flex';
                    body.classList.add('modal-open');
                });
            });

            // 关闭单词弹窗
            window.closeModal = function() {
                wordModal.style.display = 'none';
                body.classList.remove('modal-open');
            }

            // 打开删除弹窗
            document.querySelectorAll('.delete-btn').forEach(button => {
                button.addEventListener('click', function() {
                    // 先确保添加/编辑弹窗是关闭的
                    wordModal.style.display = 'none';
                    
                    const id = this.getAttribute('data-id');
                    const word = this.getAttribute('data-word');
                    
                    document.getElementById('deleteId').value = id;
                    document.getElementById('deleteWordName').textContent = word;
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
                    window.location.href = `public_word_book.php?action=delete&id=${id}`;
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