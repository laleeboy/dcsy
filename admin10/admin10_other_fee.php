<?php
// 开启错误显示（生产环境可关闭）
error_reporting(E_ALL);
ini_set('display_errors', 1);

session_start();

// 权限验证-是否已经登录
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

$admin_info = $_SESSION['admin_info'];

// 判断管理员是否是10级管理员
if ($admin_info['adminType'] != 10) {
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}

// 引入数据库连接文件（检查文件是否存在）
if (!file_exists('../db_connection.php')) {
    die("数据库连接文件不存在: ../db_connection.php");
}
include '../db_connection.php';

// 检查数据库连接是否成功
if (!$conn) {
    die("数据库连接失败: " . mysqli_connect_error());
}

// 处理表单提交
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 普通表单提交处理
    if (isset($_POST['submit_save'])) {
        $response = ['success' => false, 'message' => ''];
        $action = empty($_POST['feeId']) ? 'add' : 'update';
        $campusId = intval($admin_info['campusId']);
        
        try {
            if ($campusId <= 0) {
                throw new Exception("管理员未分配校区，无法操作");
            }
            
            $otherStyle = trim($_POST['otherStyle']);
            $fee = trim($_POST['feeAmount'] ?? '0');
            $remark = trim($_POST['feeRemark'] ?? '');
            
            // 基础验证
            if (empty($otherStyle)) {
                throw new Exception("其他形式名称不能为空");
            }
            if (!preg_match('/^\d+(\.\d{1,2})?$/', $fee)) {
                throw new Exception("费用格式错误，请输入数字（最多保留2位小数）");
            }
            $fee = number_format((float)$fee, 2, '.', '');
            
            if ($action == 'add') {
                // 检查唯一性
                $stmt = $conn->prepare("SELECT id from other_fee where otherStyle = ? and campusId = ? limit 1");
                if (!$stmt) {
                    throw new Exception("SQL准备失败: " . $conn->error);
                }
                $stmt->bind_param("si", $otherStyle, $campusId);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows > 0) {
                    throw new Exception("本校区已存在该其他形式");
                }
                $stmt->close();
                
                // 插入数据
                $stmt = $conn->prepare("insert into other_fee (otherStyle, fee, campusId, remark) values (?, ?, ?, ?)");
                if (!$stmt) {
                    throw new Exception("SQL准备失败: " . $conn->error);
                }
                $stmt->bind_param("sdss", $otherStyle, $fee, $campusId, $remark);
                
                if (!$stmt->execute()) {
                    throw new Exception("添加失败: " . $stmt->error);
                }
                $response['success'] = true;
                $response['message'] = "其他活动费用添加成功";
                $stmt->close();
            } else {
                $id = intval($_POST['feeId']);
                if ($id <= 0) {
                    throw new Exception("无效的记录ID");
                }
                
                // 验证记录归属
                $stmt = $conn->prepare("select id from other_fee where id = ? and campusId = ? limit 1");
                if (!$stmt) {
                    throw new Exception("SQL准备失败: " . $conn->error);
                }
                $stmt->bind_param("ii", $id, $campusId);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows <= 0) {
                    throw new Exception("您只能编辑本校区的记录");
                }
                $stmt->close();
                
                // 检查唯一性（排除当前ID）
                $stmt = $conn->prepare("select id from other_fee where otherStyle = ? and campusId = ? and id != ? limit 1");
                if (!$stmt) {
                    throw new Exception("SQL准备失败: " . $conn->error);
                }
                $stmt->bind_param("sii", $otherStyle, $campusId, $id);
                $stmt->execute();
                $result = $stmt->get_result();

                
                if ($result->num_rows > 0) {
                    throw new Exception("本校区已存在该其他形式");
                }
                $stmt->close();
                
                // 更新数据
                $stmt = $conn->prepare("update other_fee set otherStyle = ?, fee = ?, remark = ? where id = ?");
                if (!$stmt) {
                    throw new Exception("SQL准备失败: " . $conn->error);
                }
                $stmt->bind_param("sdsi", $otherStyle, $fee, $remark, $id);
                
                if (!$stmt->execute()) {
                    throw new Exception("更新失败: " . $stmt->error);
                }
                $response['success'] = true;
                $response['message'] = "其他活动费用更新成功";
                $stmt->close();
            }
        } catch (Exception $e) {
            $response['message'] = $e->getMessage();
        }
        
        $conn->close();
        // 对消息进行JSON转义，避免特殊字符导致JS错误
        $message = json_encode($response['message'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        echo "<script>alert({$message}); window.location.href='admin10_other_fee.php';</script>";
        exit;
    }
    // 删除操作处理
    elseif (isset($_POST['submit_delete'])) {
        $id = intval($_POST['id']);
        $campusId = intval($admin_info['campusId']);
        $message = "删除失败";
        
        if ($id > 0 && $campusId > 0) {
            // 验证记录归属
            $stmt = $conn->prepare("select id from other_fee where id = ? and campusId = ? limit 1");
            if ($stmt) {
                $stmt->bind_param("ii", $id, $campusId);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows > 0) {
                    $stmt = $conn->prepare("delete from other_fee where id = ?");
                    if ($stmt && $stmt->execute()) {
                        $message = "删除成功";
                    } else {
                        $message = "删除失败: " . ($stmt ? $stmt->error : $conn->error);
                    }
                    $stmt->close();
                }
                $stmt->close();
            } else {
                $message = "查询失败: " . $conn->error;
            }
        }
        
        $conn->close();
        $message = json_encode($message, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        echo "<script>alert({$message}); window.location.href='admin10_other_fee.php';</script>";
        exit;
    }
}

// 加载页面数据
$otherFees = [];
$campusName = '';
$error = '';
$currentCampusId = intval($admin_info['campusId']);

try {
    // 获取当前校区名称
    if ($currentCampusId > 0) {
        $stmt = $conn->prepare("select campusName from campus_info where id = ? limit 1");
        if (!$stmt) {
            throw new Exception("获取校区名称SQL准备失败: " . $conn->error);
        }
        $stmt->bind_param("i", $currentCampusId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            $campusData = $result->fetch_assoc();
            $campusName = $campusData['campusName'];
        } else {
            $error = "未找到管理员所属校区信息";
        }
        $stmt->close();
    } else {
        $error = "管理员未分配校区，无法查看费用信息";
    }
    
    // 获取本校区其他活动费用列表
    if ($currentCampusId > 0 && empty($error)) {
        $stmt = $conn->prepare("select id, otherStyle, fee, remark from other_fee where campusId = ? order by id desc");
        if (!$stmt) {
            throw new Exception("获取费用列表SQL准备失败: " . $conn->error);
        }
        $stmt->bind_param("i", $currentCampusId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result) {
            $otherFees = $result->fetch_all(MYSQLI_ASSOC);
            $result->free();
        } else {
            $error = "获取费用列表失败: " . $conn->error;
        }
        $stmt->close();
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
    <title>其他活动事项费用明细管理</title>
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
            .modal-backdrop {
                position: fixed;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background-color: rgba(0, 0, 0, 0.5);
                z-index: 1040;
            }
            .modal {
                position: fixed;
                top: 50%;
                left: 50%;
                transform: translate(-50%, -50%);
                z-index: 1050;
                background-color: #fff;
                border-radius: 0.5rem;
                max-width: 500px;
                width: 100%;
                box-shadow: 0 0.5rem 1rem rgba(0, 0, 0, 0.15);
            }
            .btn {
                @apply px-4 py-2 rounded transition-colors font-medium;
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
<body class="bg-gray-50 font-sans">
    <div class="min-h-screen flex flex-col">
        <!-- 顶部导航 -->
        <header class="bg-white shadow-sm">
            <div class="container mx-auto px-4 py-4 flex justify-between items-center">
                <div class="flex items-center">
                    <a href="admin10_dashboard.php" class="text-neutral hover:text-primary mr-6 transition-base">
                        <i class="fa fa-angle-left mr-1"></i> 返回控制台
                    </a>
                    <h1 class="text-2xl font-bold text-primary flex items-center">
                        <i class="fa fa-money mr-2"></i>其他活动事项费用明细管理
                    </h1>
                </div>
                <div class="flex items-center text-neutral">
                    <span class="mr-4"><i class="fa fa-university"></i> 
                        <?php echo htmlspecialchars($campusName ?? '未分配校区'); ?>
                    </span>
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
        <main class="flex-grow container mx-auto px-4 py-6">
            <div class="bg-white rounded-lg shadow-md p-6 mb-6">
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-xl font-semibold">
                        <?php echo htmlspecialchars($campusName ?? '校区'); ?>其他活动费用列表
                    </h2>
                    <?php if ($currentCampusId > 0 && empty($error)): ?>
                        <button id="addOtherFeeBtn"
                                onclick="document.getElementById('feeModal').style.display='block'" 
                                class="btn btn-primary flex items-center">
                            <i class="fa fa-plus mr-2"></i> 添加费用
                        </button>
                    <?php endif; ?>
                </div>

                <?php if ($error): ?>
                    <div class="bg-danger/10 border border-danger/20 text-danger px-4 py-3 rounded mb-4 flex items-center">
                        <i class="fa fa-exclamation-circle mr-2"></i>
                        <span><?php echo $error; ?></span>
                    </div>
                <?php endif; ?>

                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">ID</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">其他形式</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">费用（元）</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">备注</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">操作</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php if (empty($otherFees)): ?>
                                <tr>
                                    <td colspan="5" class="px-6 py-10 text-center text-neutral">
                                        <div class="flex flex-col items-center">
                                            <i class="fa fa-money text-4xl mb-2"></i>
                                            <p>暂无费用数据</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($otherFees as $fee): ?>
                                    <tr class="hover:bg-gray-50 transition-base">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium"><?php echo $fee['id']; ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm"><?php echo htmlspecialchars($fee['otherStyle']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">¥<?php echo number_format($fee['fee'], 2); ?></td>
                                        <td class="px-6 py-4 text-sm text-neutral"><?php echo htmlspecialchars($fee['remark'] ?? '-'); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <button onclick="editFee(
                                                '<?php echo $fee['id']; ?>',
                                                '<?php echo addslashes(htmlspecialchars($fee['otherStyle'])); ?>',
                                                '<?php echo $fee['fee']; ?>',
                                                '<?php echo addslashes(htmlspecialchars($fee['remark'] ?? '')); ?>'
                                            )" class="text-primary hover:text-primary/80 mr-4">
                                                <i class="fa fa-pencil"></i> 编辑
                                            </button>
                                            <button onclick="deleteFee(
                                                '<?php echo $fee['id']; ?>',
                                                '<?php echo addslashes(htmlspecialchars($fee['otherStyle'])); ?>'
                                            )" class="text-danger hover:text-danger/80">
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
        <footer class="bg-white border-t border-gray-200 py-4">
            <div class="container mx-auto px-4 text-center text-neutral text-sm">
                © 2024 其他活动事项费用管理系统 - 10级管理员专用
            </div>
        </footer>
    </div>

    <!-- 添加/编辑费用弹窗 -->
    <div id="feeModal" class="modal-backdrop" style="display: none;">
        <div class="modal p-6">
            <div class="flex justify-between items-center mb-4">
                <h3 id="modalTitle" class="text-lg font-semibold">添加其他活动费用</h3>
                <button onclick="document.getElementById('feeModal').style.display='none'" 
                        class="text-neutral hover:text-gray-800">
                    <i class="fa fa-times text-xl"></i>
                </button>
            </div>

            <form id="feeForm" method="post" action="admin10_other_fee.php">
                <input type="hidden" id="feeId" name="feeId">
                
                <div class="mb-4">
                    <label for="otherStyle" class="block text-sm font-medium text-gray-700 mb-1">
                        其他形式 <span class="text-danger">*</span>
                    </label>
                    <input type="text" id="otherStyle" name="otherStyle" 
                           class="w-full px-3 py-2 border border-gray-300 rounded-md"
                           placeholder="例如：接学生、活动材料" required>
                </div>
                
                <div class="mb-4">
                    <label for="feeAmount" class="block text-sm font-medium text-gray-700 mb-1">
                        费用（元） <span class="text-danger">*</span>
                    </label>
                    <input type="number" id="feeAmount" name="feeAmount" step="0.01" min="0"
                           class="w-full px-3 py-2 border border-gray-300 rounded-md"
                           placeholder="0.00" required value="0.00">
                </div>
                
                <div class="mb-4">
                    <label class="block text-sm font-medium text-gray-700 mb-1">
                        所属校区
                    </label>
                    <div class="w-full px-3 py-2 border border-gray-300 rounded-md bg-gray-50">
                        <?php echo htmlspecialchars($campusName ?? '未分配校区'); ?>
                    </div>
                </div>
                
                <div class="mb-6">
                    <label for="feeRemark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                    <textarea id="feeRemark" name="feeRemark" rows="3" 
                              class="w-full px-3 py-2 border border-gray-300 rounded-md"
                              placeholder="请输入备注信息（可选）"></textarea>
                </div>
                
                <div class="flex justify-end space-x-3">
                    <button type="button" 
                            onclick="document.getElementById('feeModal').style.display='none'" 
                            class="btn btn-secondary">
                        取消
                    </button>
                    <button type="submit" name="submit_save" class="btn btn-primary">
                        保存
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- 删除确认弹窗 -->
    <div id="deleteModal" class="modal-backdrop" style="display: none;">
        <div class="modal p-6">
            <div class="text-center mb-4">
                <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-danger/10 text-danger mb-4">
                    <i class="fa fa-exclamation-triangle text-3xl"></i>
                </div>
                <h3 class="text-lg font-semibold mb-2">确认删除</h3>
                <p id="deleteMsg" class="text-neutral">您确定要删除该费用记录吗？</p>
            </div>
            
            <form method="post" action="admin10_other_fee.php">
                <input type="hidden" id="deleteId" name="id">
                <div class="flex justify-center space-x-3">
                    <button type="button" 
                            onclick="document.getElementById('deleteModal').style.display='none'" 
                            class="btn btn-secondary">
                        取消
                    </button>
                    <button type="submit" name="submit_delete" class="btn btn-danger">
                        确认删除
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function editFee(id, style, fee, remark) {
            document.getElementById('modalTitle').textContent = '编辑其他活动费用';
            document.getElementById('feeId').value = id;
            document.getElementById('otherStyle').value = style;
            document.getElementById('feeAmount').value = fee;
            document.getElementById('feeRemark').value = remark;
            document.getElementById('feeModal').style.display = 'block';
        }
        
        function deleteFee(id, style) {
            document.getElementById('deleteId').value = id;
            document.getElementById('deleteMsg').textContent = `您确定要删除"${style}"的费用记录吗？`;
            document.getElementById('deleteModal').style.display = 'block';
        }
        
        window.onload = function() {
            const addBtn = document.getElementById('addOtherFeeBtn');
            if (addBtn) {
                addBtn.onclick = function() {
                    document.getElementById('modalTitle').textContent = '添加其他活动费用';
                    document.getElementById('feeForm').reset();
                    document.getElementById('feeId').value = '';
                    document.getElementById('feeAmount').value = '0.00';
                    document.getElementById('feeModal').style.display = 'block';
                };
            }
        };
    </script>
	 <!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
           <?php include '../public/copyright.php'; ?>
        </div>
    </footer>
</body>
</html>
    