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

// 引入数据库连接
include '../db_connection.php';

// 初始化提示信息
$error = '';
$message = '';

/**
 * 验证操作权限（仅本校区数据可操作）
 */
function hasPermission($conn, $recordId, $currentCampusId) {
    $sql = "SELECT campusId FROM score_record WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $recordId);
    $stmt->execute();
    $result = $stmt->get_result();
    $record = $result->fetch_assoc();
    $stmt->close();
    
    return $record && $record['campusId'] == $currentCampusId;
}

/**
 * 获取学生列表（本校区）
 */
function getStudents($conn, $campusId) {
    $students = [];
    $sql = "SELECT id, studentName, pinyin FROM student_info WHERE campusId = ? ORDER BY pinyin";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $campusId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $students[] = $row;
    }
    $stmt->close();
    return $students;
}

/**
 * 获取科目列表
 */
function getSubjects($conn) {
    $subjects = [];
    $sql = "SELECT id, subjectName FROM subject_info ORDER BY subjectName";
    $result = $conn->query($sql);
    while ($row = $result->fetch_assoc()) {
        $subjects[] = $row;
    }
    return $subjects;
}

// 获取学生和科目列表（用于表单下拉框）
$students = getStudents($conn, $currentCampusId);
$subjects = getSubjects($conn);

// 处理删除操作
if (isset($_GET['action']) && $_GET['action'] == 'delete' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    if ($id <= 0) {
        $error = "无效的记录ID";
    } else {
        // 验证权限
        if (!hasPermission($conn, $id, $currentCampusId)) {
            $error = "无权删除该记录（仅允许操作本校区数据）";
        } else {
            // 执行删除
            $sql = "DELETE FROM score_record WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            if ($stmt->execute()) {
                $message = "成绩记录已成功删除";
            } else {
                $error = "删除失败：" . $conn->error;
            }
            $stmt->close();
        }
    }
}

// 处理表单提交（新增/编辑）
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $studentId = intval($_POST['studentId'] ?? 0);
    $subjectId = intval($_POST['subjectId'] ?? 0);
    $recordTime = trim($_POST['recordTime'] ?? '');
    $examDescribe = trim($_POST['examDescribe'] ?? '');
    $score = floatval($_POST['score'] ?? 0);
    $remark = trim($_POST['remark'] ?? '');
    $id = intval($_POST['id'] ?? 0);

    // 基础验证
    if ($studentId <= 0) {
        $error = "请选择学生";
    } elseif ($subjectId <= 0) {
        $error = "请选择科目";
    } elseif (empty($recordTime)) {
        $error = "请选择考试时间";
    } elseif ($score < 0 || $score > 200) {
        $error = "分数必须在0-200之间";
    } else {
        try {
            if ($id > 0) {
                // 编辑操作
                // 验证权限
                if (!hasPermission($conn, $id, $currentCampusId)) {
                    throw new Exception("无权编辑该记录（仅允许操作本校区数据）");
                }

                // 更新记录
                $sql = "UPDATE score_record SET 
                        studentId = ?, 
                        subjectId = ?, 
                        recordTime = ?, 
                        examDescribe = ?, 
                        score = ?, 
                        remark = ? 
                        WHERE id = ?";
                $stmt = $conn->prepare($sql);
                if (!$stmt) {
                    throw new Exception("数据库错误：" . $conn->error);
                }
                $stmt->bind_param("iissdsi", $studentId, $subjectId, $recordTime, $examDescribe, $score, $remark, $id);
                if (!$stmt->execute()) {
                    throw new Exception("更新失败：" . $conn->error);
                }
                $stmt->close();
                $message = "成绩记录已成功更新";

            } else {
                // 新增操作（自动填充adminId和campusId）
                $sql = "INSERT INTO score_record 
                        (studentId, subjectId, adminId, recordTime, examDescribe, score, campusId, remark) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($sql);
                if (!$stmt) {
                    throw new Exception("数据库错误：" . $conn->error);
                }
                $stmt->bind_param("iiissdis", $studentId, $subjectId, $currentAdminId, $recordTime, $examDescribe, $score, $currentCampusId, $remark);
                if (!$stmt->execute()) {
                    throw new Exception("添加失败：" . $conn->error);
                }
                $stmt->close();
                $message = "成绩记录已成功添加";
                // 清空表单
                $studentId = $subjectId = $recordTime = $examDescribe = $score = $remark = '';
            }
        } catch (Exception $e) {
            $error = $e->getMessage();
        }
    }
}

// 获取编辑的记录信息
$editRecord = null;
if (isset($_GET['action']) && $_GET['action'] == 'edit' && isset($_GET['id'])) {
    $id = intval($_GET['id']);
    if ($id > 0) {
        // 验证权限
        if (!hasPermission($conn, $id, $currentCampusId)) {
            $error = "无权编辑该记录（仅允许操作本校区数据）";
        } else {
            $sql = "SELECT * FROM score_record WHERE id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows == 1) {
                $editRecord = $result->fetch_assoc();
            } else {
                $error = "成绩记录不存在";
            }
            $stmt->close();
        }
    } else {
        $error = "无效的记录ID";
    }
}

// 获取本校区成绩记录列表（从视图读取）
$records = [];
$sql = "SELECT * FROM score_record_view WHERE campusId = ? ORDER BY recordTime DESC";
$stmt = $conn->prepare($sql);
if ($stmt) {
    $stmt->bind_param("i", $currentCampusId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $records[] = $row;
    }
    $stmt->close();
} else {
    $error = "获取记录失败：" . $conn->error;
}

// 关闭数据库连接
$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>学生成绩记录管理</title>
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
                    <!-- 返回控制台链接（根据管理员级别动态生成） -->
                    <a href="../admin<?php echo $currentAdminType; ?>/admin<?php echo $currentAdminType; ?>_dashboard.php" 
                       class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-arrow-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-graduation-cap text-primary text-2xl"></i>
                    <span class="text-xl font-bold">学生成绩记录管理</span>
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
    <main class="container mx-auto px-4 pt-20 pb-20">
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
        
        <!-- 成绩录入表单 -->
        <div class="card">
            <h2 class="text-lg font-semibold mb-4 flex items-center">
                <i class="fa fa-plus-circle text-primary mr-2"></i>录入成绩记录
            </h2>
            
            <form method="post" class="space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label for="studentId" class="block text-sm font-medium text-gray-700 mb-1">
                            学生 <span class="text-danger">*</span>
                        </label>
                        <select id="studentId" name="studentId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary">
                            <option value="">-- 请选择学生 --</option>
                            <?php foreach ($students as $student): ?>
                                <option value="<?php echo $student['id']; ?>"
                                    <?php echo (isset($studentId) && $studentId == $student['id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($student['studentName']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="subjectId" class="block text-sm font-medium text-gray-700 mb-1">
                            科目 <span class="text-danger">*</span>
                        </label>
                        <select id="subjectId" name="subjectId" required
                                class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary">
                            <option value="">-- 请选择科目 --</option>
                            <?php foreach ($subjects as $subject): ?>
                                <option value="<?php echo $subject['id']; ?>"
                                    <?php echo (isset($subjectId) && $subjectId == $subject['id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($subject['subjectName']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div>
                        <label for="recordTime" class="block text-sm font-medium text-gray-700 mb-1">
                            考试时间 <span class="text-danger">*</span>
                        </label>
                        <input type="date" id="recordTime" name="recordTime" 
                               value="<?php echo htmlspecialchars($recordTime ?? ''); ?>"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"
                               required>
                    </div>
                    
                    <div>
                        <label for="score" class="block text-sm font-medium text-gray-700 mb-1">
                            考试分数 <span class="text-danger">*</span>
                        </label>
                        <input type="number" id="score" name="score" min="0" max="200" step="0.1"
                               value="<?php echo htmlspecialchars($score ?? ''); ?>"
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"
                               required>
                        <p class="text-xs text-gray-500 mt-1">请输入0-200之间的数值，支持一位小数</p>
                    </div>
                </div>
                
                <div>
                    <label for="examDescribe" class="block text-sm font-medium text-gray-700 mb-1">
                        考试描述 <span class="text-danger">*</span>
                    </label>
                    <input type="text" id="examDescribe" name="examDescribe" 
                           value="<?php echo htmlspecialchars($examDescribe ?? ''); ?>"
                           placeholder="例如：一年级上学期第一单元班级第5名"
                           class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"
                           required>
                </div>
                
                <div>
                    <label for="remark" class="block text-sm font-medium text-gray-700 mb-1">
                        备注信息
                    </label>
                    <textarea id="remark" name="remark" rows="2"
                              placeholder="可选：记录缺考、缓考等特殊情况"
                              class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"><?php echo htmlspecialchars($remark ?? ''); ?></textarea>
                </div>
                
                <div class="flex justify-end">
                    <button type="submit" class="btn btn-primary">
                        <i class="fa fa-save mr-1"></i>保存记录
                    </button>
                </div>
            </form>
        </div>
        
        <!-- 成绩记录列表 -->
        <div class="card">
            <h2 class="text-lg font-semibold mb-4 flex items-center">
                <i class="fa fa-list text-primary mr-2"></i>成绩记录列表
            </h2>
            
            <?php if (empty($records)): ?>
                <div class="text-center py-8 text-gray-500">
                    <i class="fa fa-file-text-o text-4xl mb-3"></i>
                    <p>暂无成绩记录数据</p>
                </div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">学生姓名</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">科目</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">考试时间</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">分数</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">考试描述</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">录入人</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">操作</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php foreach ($records as $record): ?>
                                <tr>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm font-medium text-gray-900"><?php echo htmlspecialchars($record['studentName']); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-500"><?php echo htmlspecialchars($record['subjectName']); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-500"><?php echo htmlspecialchars($record['recordTime']); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm font-medium <?php echo $record['score'] >= 60 ? 'text-primary' : 'text-danger'; ?>">
                                            <?php echo number_format($record['score'], 1); ?>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4">
                                        <div class="text-sm text-gray-500"><?php echo htmlspecialchars($record['examDescribe']); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="text-sm text-gray-500"><?php echo htmlspecialchars($record['adminName']); ?></div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                        <button 
                                            class="edit-btn text-warning hover:text-warning/80 mr-3"
                                            data-id="<?php echo $record['id']; ?>"
                                            data-studentid="<?php echo $record['studentId']; ?>"
                                            data-subjectid="<?php echo $record['subjectId']; ?>"
                                            data-recordtime="<?php echo $record['recordTime']; ?>"
                                            data-examdescribe="<?php echo htmlspecialchars($record['examDescribe']); ?>"
                                            data-score="<?php echo $record['score']; ?>"
                                            data-remark="<?php echo htmlspecialchars($record['remark']); ?>"
                                        >
                                            <i class="fa fa-edit mr-1"></i>编辑
                                        </button>
                                        <button 
                                            class="delete-btn text-danger hover:text-danger/80"
                                            data-id="<?php echo $record['id']; ?>"
                                            data-studentname="<?php echo htmlspecialchars($record['studentName']); ?>"
                                            data-subjectname="<?php echo htmlspecialchars($record['subjectName']); ?>"
                                        >
                                            <i class="fa fa-trash mr-1"></i>删除
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </main>

    <!-- 编辑弹窗 -->
    <div id="editModal" class="modal-backdrop">
        <div class="modal">
            <div class="modal-header px-6 py-4 border-b border-gray-200 flex justify-between items-center">
                <h3 class="text-lg font-semibold">编辑成绩记录</h3>
                <button onclick="closeEditModal()" class="text-gray-500 hover:text-gray-700">
                    <i class="fa fa-times"></i>
                </button>
            </div>
            <div class="modal-body p-6">
                <form id="editForm" method="post" class="space-y-4">
                    <input type="hidden" name="id" id="editId">
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label for="editStudentId" class="block text-sm font-medium text-gray-700 mb-1">
                                学生 <span class="text-danger">*</span>
                            </label>
                            <select id="editStudentId" name="studentId" required
                                    class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary">
                                <option value="">-- 请选择学生 --</option>
                                <?php foreach ($students as $student): ?>
                                    <option value="<?php echo $student['id']; ?>">
                                        <?php echo htmlspecialchars($student['studentName']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div>
                            <label for="editSubjectId" class="block text-sm font-medium text-gray-700 mb-1">
                                科目 <span class="text-danger">*</span>
                            </label>
                            <select id="editSubjectId" name="subjectId" required
                                    class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary">
                                <option value="">-- 请选择科目 --</option>
                                <?php foreach ($subjects as $subject): ?>
                                    <option value="<?php echo $subject['id']; ?>">
                                        <?php echo htmlspecialchars($subject['subjectName']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div>
                            <label for="editRecordTime" class="block text-sm font-medium text-gray-700 mb-1">
                                考试时间 <span class="text-danger">*</span>
                            </label>
                            <input type="date" id="editRecordTime" name="recordTime" required
                                   class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary">
                        </div>
                        
                        <div>
                            <label for="editScore" class="block text-sm font-medium text-gray-700 mb-1">
                                考试分数 <span class="text-danger">*</span>
                            </label>
                            <input type="number" id="editScore" name="score" min="0" max="100" step="0.1" required
                                   class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary">
                        </div>
                    </div>
                    
                    <div>
                        <label for="editExamDescribe" class="block text-sm font-medium text-gray-700 mb-1">
                            考试描述 <span class="text-danger">*</span>
                        </label>
                        <input type="text" id="editExamDescribe" name="examDescribe" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary">
                    </div>
                    
                    <div>
                        <label for="editRemark" class="block text-sm font-medium text-gray-700 mb-1">
                            备注信息
                        </label>
                        <textarea id="editRemark" name="remark" rows="2"
                                  class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary"></textarea>
                    </div>
                </form>
            </div>
            <div class="modal-footer px-6 py-4 border-t border-gray-200 flex justify-end gap-3">
                <button onclick="closeEditModal()" class="btn btn-secondary">
                    <i class="fa fa-times mr-1"></i>取消
                </button>
                <button onclick="document.getElementById('editForm').submit()" class="btn btn-primary">
                    <i class="fa fa-save mr-1"></i>更新记录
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
                <p class="mb-4">您确定要删除 <span id="deleteRecordInfo" class="font-medium"></span> 的成绩记录吗？</p>
                <p class="text-sm text-gray-500">删除后将无法恢复，请谨慎操作！</p>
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
            // 编辑弹窗元素
            const editModal = document.getElementById('editModal');
            const editForm = document.getElementById('editForm');
            
            // 打开编辑弹窗
            document.querySelectorAll('.edit-btn').forEach(button => {
                button.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const studentId = this.getAttribute('data-studentid');
                    const subjectId = this.getAttribute('data-subjectid');
                    const recordTime = this.getAttribute('data-recordtime');
                    const examDescribe = this.getAttribute('data-examdescribe');
                    const score = this.getAttribute('data-score');
                    const remark = this.getAttribute('data-remark');
                    
                    // 填充表单数据
                    document.getElementById('editId').value = id;
                    document.getElementById('editStudentId').value = studentId;
                    document.getElementById('editSubjectId').value = subjectId;
                    document.getElementById('editRecordTime').value = recordTime;
                    document.getElementById('editExamDescribe').value = examDescribe;
                    document.getElementById('editScore').value = score;
                    document.getElementById('editRemark').value = remark;
                    
                    // 显示弹窗
                    editModal.style.display = 'flex';
                    document.body.style.overflow = 'hidden';
                });
            });
            
            // 关闭编辑弹窗
            window.closeEditModal = function() {
                editModal.style.display = 'none';
                document.body.style.overflow = '';
            }
            
            // 点击编辑弹窗背景关闭
            editModal.addEventListener('click', function(e) {
                if (e.target === editModal) {
                    closeEditModal();
                }
            });
            
            // 删除弹窗元素
            const deleteModal = document.getElementById('deleteModal');
            const deleteIdInput = document.getElementById('deleteId');
            const deleteRecordInfo = document.getElementById('deleteRecordInfo');
            
            // 打开删除弹窗
            document.querySelectorAll('.delete-btn').forEach(button => {
                button.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const studentName = this.getAttribute('data-studentname');
                    const subjectName = this.getAttribute('data-subjectname');
                    
                    deleteIdInput.value = id;
                    deleteRecordInfo.textContent = `${studentName}（${subjectName}）`;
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
                const id = deleteIdInput.value;
                if (id) {
                    window.location.href = `score_record.php?action=delete&id=${id}`;
                }
            }
            
            // 自动隐藏提示消息
            const msgEl = document.querySelector('.bg-success\\/10');
            if (msgEl) {
                setTimeout(() => {
                    msgEl.style.transition = 'opacity 0.5s';
                    msgEl.style.opacity = '0';
                    setTimeout(() => msgEl.remove(), 500);
                }, 3000);
            }
        });
    </script>
</body>
</html>