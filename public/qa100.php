<?php
session_start();

// 权限验证-是否已经登录,如果没有登录去登录页面登录 
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

//获取管理员的信息（登录的时候会将管理员信息写入$_SESSION['admin_info']中）
$admin_info = $_SESSION['admin_info'];
$currentAdminType = $admin_info['adminType']; // 当前管理员级别
$currentCampusId = $admin_info['campusId']; // 当前管理员所属校区
$currentAdminId = $admin_info['id']; // 当前管理员ID
$isLevel1Admin = ($currentAdminType == 1); // 判断是否为1级管理员

// 引入数据库连接文件（使用mysqli连接）
include '../db_connection.php';

/**
 * 百问百答系统核心功能类
 */
class QASystem {
    private $conn;
    private $adminType;
    private $campusId;
    private $isLevel1;

    public function __construct($conn, $adminType, $campusId) {
        $this->conn = $conn;
        $this->adminType = $adminType;
        $this->campusId = $campusId;
        $this->isLevel1 = ($adminType == 1);
    }

    /**
     * 获取问题列表（带权限过滤）
     */
    public function getQuestions($search = '') {
        $params = [];
        $sql = "SELECT q.*, a.adminName as creator_name, c.campusName 
                FROM questions q
                LEFT JOIN admin_info a ON q.created_by = a.id
                LEFT JOIN campus_info c ON q.campusId = c.id
                WHERE q.isHide = 0";

        // 非1级管理员只能看本校区和公共问题
        if (!$this->isLevel1) {
            $sql .= " AND (q.campusId = ? OR q.campusId = 1)";
            $params[] = $this->campusId;
        }

        // 搜索条件
        if (!empty($search)) {
            $sql .= " AND (q.title LIKE ? OR q.content LIKE ?)";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        $sql .= " ORDER BY q.createTime DESC";

        $stmt = $this->conn->prepare($sql);
        if (!empty($params)) {
            $types = str_repeat('s', count($params));
            $stmt->bind_param($types, ...$params);
        }

        $stmt->execute();
        $result = $stmt->get_result();
        $questions = [];
        while ($row = $result->fetch_assoc()) {
            $questions[] = $row;
        }
        $stmt->close();
        return $questions;
    }

    /**
     * 获取单个问题详情
     */
    public function getQuestion($questionId) {
        $sql = "SELECT q.*, a.adminName as creator_name, c.campusName 
                FROM questions q
                LEFT JOIN admin_info a ON q.created_by = a.id
                LEFT JOIN campus_info c ON q.campusId = c.id
                WHERE q.id = ? AND q.isHide = 0";

        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("i", $questionId);
        $stmt->execute();
        $question = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        // 权限检查：非1级管理员只能看本校区和公共问题
        if (!$this->isLevel1 && $question && 
            $question['campusId'] != $this->campusId && $question['campusId'] != 1) {
            return null;
        }
        return $question;
    }

    /**
     * 获取问题的回答列表（带权限过滤）
     */
    public function getAnswers($questionId) {
        $params = [$questionId];
        $sql = "SELECT a.*, ad.adminName as answerer_name, c.campusName 
                FROM answers a
                LEFT JOIN admin_info ad ON a.created_by = ad.id
                LEFT JOIN campus_info c ON a.campusId = c.id
                WHERE a.questionId = ? AND a.isHide = 0";

        // 非1级管理员只能看本校区和公共回答
        if (!$this->isLevel1) {
            $sql .= " AND (a.campusId = ? OR a.campusId = 1)";
            $params[] = $this->campusId;
        }

        $sql .= " ORDER BY a.createTime ASC";

        $stmt = $this->conn->prepare($sql);
        $types = count($params) == 1 ? "i" : "ii";
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
    	$result = $stmt->get_result();  // 新增这一行，获取结果集对象
        $answers = [];
        while ($row = $result->fetch_assoc()) {
            $answers[] = $row;
        }
        $stmt->close();
        return $answers;
    }

    /**
     * 添加新问题
     */
    public function addQuestion($title, $content, $creatorId) {
        $sql = "INSERT INTO questions (title, content, campusId, created_by, createTime, isHide)
                VALUES (?, ?, ?, ?, NOW(), 0)";
        
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("ssii", $title, $content, $this->campusId, $creatorId);
        $result = $stmt->execute();
        $stmt->close();
        return $result;
    }

    /**
     * 添加回答
     */
    public function addAnswer($questionId, $content, $answererId) {
        $sql = "INSERT INTO answers (questionId, content, campusId, created_by, createTime, isHide)
                VALUES (?, ?, ?, ?, NOW(), 0)";
        
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("isii", $questionId, $content, $this->campusId, $answererId);
        $result = $stmt->execute();
        $stmt->close();
        return $result;
    }

    /**
     * 将问题设为公共（仅1级管理员可用）
     */
    public function makeQuestionPublic($questionId) {
        if (!$this->isLevel1) return false;

        $sql = "UPDATE questions SET campusId = 1 WHERE id = ?";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("i", $questionId);
        $result = $stmt->execute();
        $stmt->close();
        return $result;
    }

    /**
     * 将回答设为公共（仅1级管理员可用）
     */
    public function makeAnswerPublic($answerId) {
        if (!$this->isLevel1) return false;

        $sql = "UPDATE answers SET campusId = 1 WHERE id = ?";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("i", $answerId);
        $result = $stmt->execute();
        $stmt->close();
        return $result;
    }
}

// 初始化QA系统
$qaSystem = new QASystem($conn, $currentAdminType, $currentCampusId);

// 处理表单提交
$message = '';
$messageType = '';

// 搜索处理
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

// 添加问题
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_question'])) {
    $title = trim($_POST['title']);
    $content = trim($_POST['content']);

    if (empty($title) || empty($content)) {
        $message = "标题和内容不能为空！";
        $messageType = "error";
    } else {
        if ($qaSystem->addQuestion($title, $content, $currentAdminId)) {
            $message = "问题发布成功！";
            $messageType = "success";
        } else {
            $message = "发布失败：" . $conn->error;
            $messageType = "error";
        }
    }
}

// 添加回答
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_answer'])) {
    $questionId = intval($_POST['question_id']);
    $content = trim($_POST['content']);

    if ($questionId <= 0 || empty($content)) {
        $message = "回答内容不能为空！";
        $messageType = "error";
    } else {
        // 验证问题是否存在
        $question = $qaSystem->getQuestion($questionId);
        if (!$question) {
            $message = "问题不存在或已被删除！";
            $messageType = "error";
        } else {
            if ($qaSystem->addAnswer($questionId, $content, $currentAdminId)) {
                $message = "回答成功！";
                $messageType = "success";
            } else {
                $message = "回答失败：" . $conn->error;
                $messageType = "error";
            }
        }
    }
}

// 设为公共问题（1级管理员）
if (isset($_GET['make_question_public']) && $isLevel1Admin) {
    $questionId = intval($_GET['make_question_public']);
    if ($questionId > 0) {
        if ($qaSystem->makeQuestionPublic($questionId)) {
            $message = "问题已设为公共资源！";
            $messageType = "success";
        } else {
            $message = "操作失败：" . $conn->error;
            $messageType = "error";
        }
    }
}

// 设为公共回答（1级管理员）
if (isset($_GET['make_answer_public']) && $isLevel1Admin) {
    $answerId = intval($_GET['make_answer_public']);
    if ($answerId > 0) {
        if ($qaSystem->makeAnswerPublic($answerId)) {
            $message = "回答已设为公共资源！";
            $messageType = "success";
        } else {
            $message = "操作失败：" . $conn->error;
            $messageType = "error";
        }
    }
}

// 获取当前查看的问题
$currentQuestionId = isset($_GET['question_id']) ? intval($_GET['question_id']) : 0;
$currentQuestion = $currentQuestionId > 0 ? $qaSystem->getQuestion($currentQuestionId) : null;
$answers = $currentQuestionId > 0 && $currentQuestion ? $qaSystem->getAnswers($currentQuestionId) : [];

// 获取问题列表
$questions = $qaSystem->getQuestions($search);


?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>百问百答系统</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#165DFF',
                        success: '#52C41A',
                        error: '#FF4D4F',
                        neutral: '#6B7280'
                    }
                }
            }
        }
    </script>
    <style type="text/tailwindcss">
        @layer utilities {
            .card-shadow {
                box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            }
            .btn {
                @apply px-4 py-2 rounded transition-colors font-medium;
            }
            .btn-primary {
                @apply bg-primary text-white hover:bg-primary/90;
            }
            .btn-success {
                @apply bg-success text-white hover:bg-success/90;
            }
            .badge {
                @apply px-2 py-0.5 rounded text-xs font-medium;
            }
        }
    </style>
</head>
<body class="bg-gray-50 font-sans">
    <!-- 顶部导航 -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-10">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <div class="flex items-center">
                    <a href="../admin<?php echo $currentAdminType; ?>/admin<?php echo $currentAdminType; ?>_dashboard.php" 
                       class="text-primary hover:text-primary/80 text-sm flex items-center mr-6">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                    </a>
                    <i class="fa fa-comments text-primary text-2xl mr-2"></i>
                    <h1 class="text-xl font-bold text-gray-800">百问百答系统</h1>
                </div>
                <div class="flex items-center">
                    <span class="text-sm text-gray-600 mr-4">
                        管理员：<?php echo htmlspecialchars($admin_info['adminName']); ?>
                        (<?php echo $isLevel1Admin ? '1级管理员' : $currentAdminType . '级管理员'; ?>)
                    </span>
                    <span class="text-sm text-gray-500 mr-4">
                        校区：<?php 
                            // 获取当前校区名称
                            //$campusConn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
                            $stmt = $conn->prepare("SELECT campusName FROM campus_info WHERE id = ?");
                            $stmt->bind_param("i", $currentCampusId);
                            $stmt->execute();
                            $campusName = $stmt->get_result()->fetch_assoc()['campusName'];
                            echo htmlspecialchars($campusName);
                            //$campusConn->close();
                        ?>
                    </span>
                    <a href="../logout.php" class="text-error hover:text-error/80">
                        <i class="fa fa-sign-out"></i> 退出
                    </a>
                </div>
            </div>
        </div>
    </header>

    <!-- 主内容区 -->
    <main class="container mx-auto px-4 pt-20 pb-20">
        <!-- 消息提示 -->
        <?php if (!empty($message)): ?>
        <div class="mb-6 p-3 rounded-lg flex items-center <?php 
            echo $messageType == 'success' ? 'bg-success/10 text-success border border-success/20' : 
                                           'bg-error/10 text-error border border-error/20';
        ?>">
            <i class="fa <?php echo $messageType == 'success' ? 'fa-check-circle' : 'fa-exclamation-circle'; ?> mr-2"></i>
            <span><?php echo htmlspecialchars($message); ?></span>
        </div>
        <?php endif; ?>

        <!-- 搜索和操作区 -->
        <div class="bg-white rounded-lg p-4 mb-6 card-shadow">
            <div class="flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
                <div>
                    <h2 class="text-lg font-bold text-gray-800">
                        <?php echo $currentQuestionId ? '问题详情' : '问题列表'; ?>
                    </h2>
                    <p class="text-sm text-gray-500 mt-1">
                        <?php echo $isLevel1Admin ? 
                            '您可以查看所有校区问题并管理公共资源' : 
                            '您可以查看本校区和公共问题（公共校区ID=1）'; 
                        ?>
                    </p>
                </div>

                <div class="w-full md:w-auto flex flex-col sm:flex-row gap-3">
                    <!-- 搜索框 -->
                    <form method="get" class="flex w-full sm:w-auto">
                        <input type="text" name="search" 
                               value="<?php echo htmlspecialchars($search); ?>"
                               placeholder="搜索问题标题或内容..."
                               class="flex-1 px-3 py-2 border border-gray-300 rounded-l focus:outline-none focus:ring-1 focus:ring-primary">
                        <button type="submit" class="bg-primary text-white px-3 py-2 rounded-r hover:bg-primary/90">
                            <i class="fa fa-search"></i>
                        </button>
                    </form>

                    <!-- 新增问题按钮（仅在列表页显示） -->
                    <?php if (!$currentQuestionId): ?>
                    <button id="addQuestionBtn" class="btn btn-primary whitespace-nowrap">
                        <i class="fa fa-plus mr-1"></i> 新增问题
                    </button>
                    <?php else: ?>
                    <a href="qa100.php<?php echo !empty($search) ? '?search=' . urlencode($search) : ''; ?>" 
                       class="btn btn-secondary">
                        <i class="fa fa-arrow-left mr-1"></i> 返回列表
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- 新增问题模态框 -->
        <div id="addQuestionModal" class="fixed inset-0 bg-black/50 z-50 hidden items-center justify-center">
            <div class="bg-white rounded-lg w-full max-w-2xl max-h-[85vh] overflow-y-auto">
                <div class="p-4 border-b flex justify-between items-center">
                    <h3 class="font-bold text-lg">新增问题</h3>
                    <button id="closeModalBtn" class="text-gray-500 hover:text-gray-700">
                        <i class="fa fa-times"></i>
                    </button>
                </div>
                <form method="post" class="p-4">
                    <div class="mb-4">
                        <label for="title" class="block text-sm font-medium text-gray-700 mb-1">问题标题 <span class="text-error">*</span></label>
                        <input type="text" id="title" name="title" required
                               class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary">
                    </div>
                    <div class="mb-6">
                        <label for="content" class="block text-sm font-medium text-gray-700 mb-1">问题详情 <span class="text-error">*</span></label>
                        <textarea id="content" name="content" rows="6" required
                                  class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                                  placeholder="请详细描述您的问题..."></textarea>
                    </div>
                    <div class="flex justify-end gap-3">
                        <button type="button" id="cancelBtn" class="btn btn-secondary">取消</button>
                        <button type="submit" name="add_question" class="btn btn-primary">发布问题</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- 内容展示区 -->
        <div class="bg-white rounded-lg card-shadow overflow-hidden">
            <?php if ($currentQuestionId && $currentQuestion): ?>
                <!-- 问题详情 -->
                <div class="p-6 border-b">
                    <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-3 mb-4">
                        <h3 class="text-xl font-bold text-gray-800"><?php echo htmlspecialchars($currentQuestion['title']); ?></h3>
                        <?php if ($isLevel1Admin && $currentQuestion['campusId'] != 1): ?>
                            <a href="?question_id=<?php echo $currentQuestionId; ?>&make_question_public=<?php echo $currentQuestionId; ?><?php 
                                echo !empty($search) ? '&search=' . urlencode($search) : '';
                            ?>" class="btn btn-success text-sm px-3 py-1"
                               onclick="return confirm('确定将此问题设为公共资源吗？所有校区均可查看')">
                                <i class="fa fa-share-alt mr-1"></i> 设为公共问题
                            </a>
                        <?php endif; ?>
                    </div>

                    <div class="text-gray-700 mb-6 leading-relaxed">
                        <?php echo nl2br(htmlspecialchars($currentQuestion['content'])); ?>
                    </div>

                    <div class="flex flex-wrap justify-between items-center text-sm text-gray-500 pt-2 border-t">
                        <div>
                            <span>发布者：<?php echo htmlspecialchars($currentQuestion['creator_name'] ?? '未知'); ?></span>
                            <span class="mx-2">|</span>
                            <span>
                                校区：<?php echo $currentQuestion['campusId'] == 1 ? 
                                    '<span class="badge bg-blue-100 text-blue-800">公共</span>' : 
                                    htmlspecialchars($currentQuestion['campusName']); 
                                ?>
                            </span>
                        </div>
                        <div>
                            发布时间：<?php echo date('Y-m-d H:i', strtotime($currentQuestion['createTime'])); ?>
                        </div>
                    </div>
                </div>

                <!-- 回答列表 -->
                <div class="p-6">
                    <h4 class="text-lg font-semibold text-gray-800 mb-4">
                        回答 (<?php echo count($answers); ?>)
                    </h4>

                    <?php if (count($answers) > 0): ?>
                        <div class="space-y-4 mb-8">
                            <?php foreach ($answers as $answer): ?>
                                <div class="p-4 border border-gray-100 rounded-lg bg-gray-50">
                                    <div class="flex justify-between items-start mb-2">
                                        <div>
                                            <span class="font-medium text-gray-800"><?php echo htmlspecialchars($answer['answerer_name'] ?? '未知'); ?></span>
                                            <span class="ml-2 badge <?php 
                                                echo $answer['campusId'] == 1 ? 'bg-blue-100 text-blue-800' : 'bg-green-100 text-green-800';
                                            ?>">
                                                <?php echo $answer['campusId'] == 1 ? '公共回答' : htmlspecialchars($answer['campusName']); ?>
                                            </span>
                                        </div>
                                        <?php if ($isLevel1Admin && $answer['campusId'] != 1): ?>
                                            <a href="?question_id=<?php echo $currentQuestionId; ?>&make_answer_public=<?php echo $answer['id']; ?><?php 
                                                echo !empty($search) ? '&search=' . urlencode($search) : '';
                                            ?>" class="text-success hover:text-success/80 text-sm"
                                               onclick="return confirm('确定将此回答设为公共资源吗？所有校区均可查看')">
                                                <i class="fa fa-share-alt mr-1"></i> 设为公共
                                            </a>
                                        <?php endif; ?>
                                    </div>

                                    <div class="text-gray-700 mb-3">
                                        <?php echo nl2br(htmlspecialchars($answer['content'])); ?>
                                    </div>

                                    <div class="text-xs text-gray-500">
                                        回答时间：<?php echo date('Y-m-d H:i', strtotime($answer['createTime'])); ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-8 text-gray-500 border border-dashed rounded-lg mb-8">
                            <i class="fa fa-comment-o text-4xl mb-2"></i>
                            <p>暂无回答，快来成为第一个回答的人吧！</p>
                        </div>
                    <?php endif; ?>

                    <!-- 回答表单 -->
                    <div>
                        <h4 class="text-lg font-semibold text-gray-800 mb-4">我要回答</h4>
                        <form method="post">
                            <input type="hidden" name="question_id" value="<?php echo $currentQuestionId; ?>">
                            <div class="mb-4">
                                <textarea name="content" rows="4" required
                                          class="w-full px-3 py-2 border border-gray-300 rounded focus:outline-none focus:ring-1 focus:ring-primary"
                                          placeholder="请输入您的回答..."></textarea>
                            </div>
                            <button type="submit" name="add_answer" class="btn btn-primary">
                                <i class="fa fa-reply mr-1"></i> 提交回答
                            </button>
                        </form>
                    </div>
                </div>
            <?php else: ?>
                <!-- 问题列表 -->
                <?php if (count($questions) > 0): ?>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">问题标题</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">发布者</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">所属校区</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">发布时间</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">操作</th>
                                </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                <?php foreach ($questions as $question): ?>
                                    <tr class="hover:bg-gray-50 transition-colors">
                                        <td class="px-4 py-4">
                                            <div class="font-medium text-gray-900 mb-1">
                                                <?php echo htmlspecialchars($question['title']); ?>
                                            </div>
                                            <div class="text-sm text-gray-600 line-clamp-2">
                                                <?php echo htmlspecialchars($question['content']); ?>
                                            </div>
                                        </td>
                                        <td class="px-4 py-4 text-sm text-gray-800">
                                            <?php echo htmlspecialchars($question['creator_name'] ?? '未知'); ?>
                                        </td>
                                        <td class="px-4 py-4">
                                            <span class="badge <?php 
                                                echo $question['campusId'] == 1 ? 'bg-blue-100 text-blue-800' : 'bg-green-100 text-green-800';
                                            ?>">
                                                <?php echo $question['campusId'] == 1 ? '公共' : htmlspecialchars($question['campusName']); ?>
                                            </span>
                                        </td>
                                        <td class="px-4 py-4 text-sm text-gray-500">
                                            <?php echo date('Y-m-d H:i', strtotime($question['createTime'])); ?>
                                        </td>
                                        <td class="px-4 py-4 text-right text-sm font-medium">
                                            <a href="?question_id=<?php echo $question['id']; ?><?php 
                                                echo !empty($search) ? '&search=' . urlencode($search) : '';
                                            ?>" class="text-primary hover:text-primary/80">
                                                <i class="fa fa-eye mr-1"></i> 查看详情
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="text-center py-16 text-gray-500">
                        <i class="fa fa-question-circle text-5xl mb-4"></i>
                        <p class="text-lg">暂无相关问题</p>
                        <p class="mt-2">点击"新增问题"按钮发布您的问题</p>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </main>

    <!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
            <?php include '../public/copyright.php'; ?>
        </div>
    </footer>

    <script>
        // 模态框控制
        document.addEventListener('DOMContentLoaded', function() {
            const modal = document.getElementById('addQuestionModal');
            const addBtn = document.getElementById('addQuestionBtn');
            const closeBtn = document.getElementById('closeModalBtn');
            const cancelBtn = document.getElementById('cancelBtn');

            // 显示模态框
            if (addBtn) {
                addBtn.addEventListener('click', () => {
                    modal.classList.remove('hidden');
                    modal.classList.add('flex');
                    document.body.style.overflow = 'hidden';
                });
            }

            // 隐藏模态框
            function hideModal() {
                modal.classList.add('hidden');
                modal.classList.remove('flex');
                document.body.style.overflow = '';
            }

            if (closeBtn) closeBtn.addEventListener('click', hideModal);
            if (cancelBtn) cancelBtn.addEventListener('click', hideModal);

            // 点击外部关闭
            modal.addEventListener('click', (e) => {
                if (e.target === modal) hideModal();
            });

            // ESC键关闭
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && !modal.classList.contains('hidden')) {
                    hideModal();
                }
            });
        });
    </script>
	<?php 
		// 关闭数据库连接
		$conn->close();
	?>
</body>
</html>