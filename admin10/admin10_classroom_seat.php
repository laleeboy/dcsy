<?php
session_start();

// 权限验证-是否已经登录,如果没有登录去登录页面登录 
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

//获取管理员的信息（登录登录的时候会将管理员信息写入$_SESSION['admin_info']中）
$admin_info = $_SESSION['admin_info'];
//echo "管理员的级别是：".$admin_info['adminType'];

//判断管理员是否是10级管理员
if ($admin_info['adminType'] != 10) {
	//非10级管理员登录此页面，则直接退到logout.php并销毁session
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}
// 引入数据库连接文件（使用mysqli连接）
include '../db_connection.php';

// 优先处理AJAX请求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $response = ['success' => false, 'message' => ''];
    $action = $_POST['action'];
    $campusId = intval($admin_info['campusId']); // 从管理员信息获取校区ID
    
    try {
        // 验证校区ID有效性
        if ($campusId <= 0) {
            throw new Exception("管理员未分配校区，无法操作");
        }
        
        switch ($action) {
            // 添加单个座位
            case 'add':
                $classroomId = intval($_POST['classroomId']);
                $seatNo = intval($_POST['seatNo']);
                $availableOrNot = isset($_POST['availableOrNot']) ? 1 : 0;
                $remark = trim($_POST['remark'] ?? '');
                
                // 验证参数
                if ($classroomId <= 0 || $seatNo <= 0) {
                    throw new Exception("教室和座位号为必填项且必须为正数");
                }
                
                // 验证教室是否属于当前校区
                $stmt = $conn->prepare("SELECT id FROM classroom_info WHERE id = ? AND campusId = ? LIMIT 1");
                $stmt->bind_param("ii", $classroomId, $campusId);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows <= 0) {
                    throw new Exception("您只能添加本校区教室的座位");
                }
                $stmt->close();
                
                // 检查座位号唯一性
                $stmt = $conn->prepare("SELECT id FROM classroom_seat WHERE classroomId = ? AND seatNo = ? LIMIT 1");
                $stmt->bind_param("ii", $classroomId, $seatNo);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows > 0) {
                    throw new Exception("该教室已存在此座位号");
                }
                $stmt->close();
                
                // 插入数据
                $stmt = $conn->prepare("INSERT INTO classroom_seat (classroomId, seatNo, availableOrNot, remark) VALUES (?, ?, ?, ?)");
                $stmt->bind_param("iiss", $classroomId, $seatNo, $availableOrNot, $remark);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "座位添加成功";
                } else {
                    throw new Exception("添加失败: " . $stmt->error);
                }
                $stmt->close();
                break;
                
            // 批量添加座位
            case 'batchAdd':
                $classroomId = intval($_POST['classroomId']);
                $totalSeats = intval($_POST['totalSeats']);
                $availableOrNot = isset($_POST['availableOrNot']) ? 1 : 0;
                
                // 验证参数
                if ($classroomId <= 0 || $totalSeats <= 0 || $totalSeats > 500) {
                    throw new Exception("教室和座位数为必填项，座位数必须为1-500之间的正数");
                }
                
                // 验证教室是否属于当前校区
                $stmt = $conn->prepare("SELECT id, classroomName FROM classroom_info WHERE id = ? AND campusId = ? LIMIT 1");
                $stmt->bind_param("ii", $classroomId, $campusId);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows <= 0) {
                    throw new Exception("您只能添加本校区教室的座位");
                }
                $classroomData = $result->fetch_assoc();
                $classroomName = $classroomData['classroomName'];
                $stmt->close();
                
                // 检查该教室已存在的最大座位号
                $stmt = $conn->prepare("SELECT MAX(seatNo) as maxSeat FROM classroom_seat WHERE classroomId = ?");
                $stmt->bind_param("i", $classroomId);
                $stmt->execute();
                $result = $stmt->get_result();
                $maxSeatData = $result->fetch_assoc();
                $maxSeat = intval($maxSeatData['maxSeat']);
                $stmt->close();
                
                // 如果已有座位，提示用户
                if ($maxSeat > 0) {
                    throw new Exception("该教室已有座位（最大座位号：{$maxSeat}），请使用单个添加功能补充座位");
                }
                
                // 开始事务，批量插入
                $conn->begin_transaction();
                
                $stmt = $conn->prepare("INSERT INTO classroom_seat (classroomId, seatNo, availableOrNot, remark) VALUES (?, ?, ?, ?)");
                
                $successCount = 0;
                $remark = "批量创建";
                
                for ($i = 1; $i <= $totalSeats; $i++) {
                    $stmt->bind_param("iiss", $classroomId, $i, $availableOrNot, $remark);
                    if ($stmt->execute()) {
                        $successCount++;
                    } else {
                        // 回滚事务
                        $conn->rollback();
                        throw new Exception("添加第{$i}号座位时出错: " . $stmt->error);
                    }
                }
                
                $stmt->close();
                // 提交事务
                $conn->commit();
                
                $response['success'] = true;
                $response['message'] = "成功为「{$classroomName}」添加了{$successCount}个座位";
                break;
            
            // 编辑座位
            case 'update':
                $id = intval($_POST['id']);
                $classroomId = intval($_POST['classroomId']);
                $seatNo = intval($_POST['seatNo']);
                $availableOrNot = isset($_POST['availableOrNot']) ? 1 : 0;
                $remark = trim($_POST['remark'] ?? '');
                
                // 验证参数
                if ($id <= 0 || $classroomId <= 0 || $seatNo <= 0) {
                    throw new Exception("无效的参数");
                }
                
                // 验证教室是否属于当前校区
                $stmt = $conn->prepare("SELECT id FROM classroom_info WHERE id = ? AND campusId = ? LIMIT 1");
                $stmt->bind_param("ii", $classroomId, $campusId);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows <= 0) {
                    throw new Exception("您只能编辑本校区教室的座位");
                }
                $stmt->close();
                
                // 验证座位是否属于当前校区的教室
                $stmt = $conn->prepare("SELECT cs.id FROM classroom_seat cs 
                                      INNER JOIN classroom_info ci ON cs.classroomId = ci.id 
                                      WHERE cs.id = ? AND ci.campusId = ? LIMIT 1");
                $stmt->bind_param("ii", $id, $campusId);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows <= 0) {
                    throw new Exception("您只能编辑本校区的座位信息");
                }
                $stmt->close();
                
                // 检查座位号唯一性（排除当前记录）
                $stmt = $conn->prepare("SELECT id FROM classroom_seat WHERE classroomId = ? AND seatNo = ? AND id != ? LIMIT 1");
                $stmt->bind_param("iii", $classroomId, $seatNo, $id);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows > 0) {
                    throw new Exception("该教室已存在此座位号");
                }
                $stmt->close();
                
                // 更新数据
                $stmt = $conn->prepare("UPDATE classroom_seat SET classroomId = ?, seatNo = ?, availableOrNot = ?, remark = ? WHERE id = ?");
                $stmt->bind_param("iiisi", $classroomId, $seatNo, $availableOrNot, $remark, $id);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "座位更新成功";
                } else {
                    throw new Exception("更新失败: " . $stmt->error);
                }
                $stmt->close();
                break;
            
            // 删除座位
            case 'delete':
                $id = intval($_POST['id']);
                
                if ($id <= 0) {
                    throw new Exception("无效的座位ID");
                }
                
                // 验证座位是否属于当前校区
                $stmt = $conn->prepare("SELECT cs.id FROM classroom_seat cs 
                                      INNER JOIN classroom_info ci ON cs.classroomId = ci.id 
                                      WHERE cs.id = ? AND ci.campusId = ? LIMIT 1");
                $stmt->bind_param("ii", $id, $campusId);
                $stmt->execute();
                $result = $stmt->get_result();
                
                if ($result->num_rows <= 0) {
                    throw new Exception("您只能删除本校区的座位");
                }
                $stmt->close();
                
                $stmt = $conn->prepare("DELETE FROM classroom_seat WHERE id = ?");
                $stmt->bind_param("i", $id);
                
                if ($stmt->execute()) {
                    $response['success'] = true;
                    $response['message'] = "座位删除成功";
                } else {
                    throw new Exception("删除失败: " . $stmt->error);
                }
                $stmt->close();
                break;
            
            default:
                throw new Exception("无效的操作类型");
        }
    } catch (Exception $e) {
        // 如果是批量添加且事务已开启，回滚事务
        if ($action === 'batchAdd' && $conn->in_transaction()) {
            $conn->rollback();
        }
        $response['message'] = $e->getMessage();
    }
    
    $conn->close();
    echo json_encode($response);
    exit;
}

// 加载页面数据
$seats = [];
$classrooms = [];
$campusName = '';
$error = '';
$currentCampusId = intval($admin_info['campusId']);

try {
    // 获取当前校区名称
    if ($currentCampusId > 0) {
        $stmt = $conn->prepare("SELECT campusName FROM campus_info WHERE id = ? LIMIT 1");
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
        $error = "管理员未分配校区，无法查看座位信息";
    }
    
    // 获取本校区的教室列表（用于下拉选择）
    if ($currentCampusId > 0 && empty($error)) {
        $stmt = $conn->prepare("SELECT id, classroomName FROM classroom_info WHERE campusId = ? ORDER BY classroomName ASC");
        $stmt->bind_param("i", $currentCampusId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result) {
            $classrooms = $result->fetch_all(MYSQLI_ASSOC);
            $result->free();
        } else {
            $error = "获取教室列表失败: " . $conn->error;
        }
        $stmt->close();
    }
    
    // 获取本校区的座位列表（从视图读取）
    if ($currentCampusId > 0 && empty($error)) {
        $stmt = $conn->prepare("SELECT * FROM classroom_seat_view WHERE campusId = ? ORDER BY classroomId, seatNo ASC");
        $stmt->bind_param("i", $currentCampusId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result) {
            $seats = $result->fetch_all(MYSQLI_ASSOC);
            $result->free();
        } else {
            $error = "获取座位列表失败: " . $conn->error;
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
    <title>教室座位管理</title>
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
                        neutral: '#8C8C8C',
                        info: '#40A9FF'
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
            /* 弹窗样式 */
            .modal-backdrop {
                z-index: 9998 !important;
                position: absolute !important;
                inset: 0 !important;
                background-color: rgba(0, 0, 0, 0.5) !important;
            }
            .modal-content {
                z-index: 9999 !important;
                position: fixed !important;
                top: 50% !important;
                left: 50% !important;
                transform: translate(-50%, -50%) !important;
                margin: 0 !important;
                max-height: 90vh !important;
                overflow-y: auto !important;
                width: 100% !important;
                max-width: 425px !important;
            }
            /* 按钮样式 */
            .btn {
                @apply px-4 py-2 rounded transition-colors font-medium transition-base;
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
            .btn-info {
                @apply bg-info text-white hover:bg-info/90;
            }
            /* 状态标签 */
            .status-tag {
                @apply px-2 py-1 rounded text-xs font-medium;
            }
            .status-available {
                @apply bg-success/10 text-success;
            }
            .status-unavailable {
                @apply bg-danger/10 text-danger;
            }
            .status-classroom {
                @apply bg-blue-100 text-blue-600;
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
                    <!-- 返回控制台链接 -->
                    <a href="admin10_dashboard.php" class="text-neutral hover:text-primary mr-6 transition-base">
                        <i class="fa fa-angle-left mr-1"></i> 返回控制台
                    </a>
                    <h1 class="text-2xl font-bold text-primary flex items-center">
                        <i class="fa fa-th mr-2"></i>教室座位管理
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
                <div class="flex flex-wrap justify-between items-center mb-6 gap-3">
                    <h2 class="text-xl font-semibold">
                        <?php echo htmlspecialchars($campusName ?? '校区'); ?>教室座位列表
                    </h2>
                    <!-- 操作按钮组 -->
                    <?php if ($currentCampusId > 0 && !empty($classrooms) && empty($error)): ?>
                        <div class="flex gap-3">
                            <button id="addSeatBtn" class="btn btn-primary flex items-center">
                                <i class="fa fa-plus mr-2"></i> 添加单个座位
                            </button>
                            <button id="batchAddSeatBtn" class="btn btn-info flex items-center">
                                <i class="fa fa-list-ol mr-2"></i> 批量添加座位
                            </button>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 错误提示 -->
                <?php if ($error): ?>
                    <div class="bg-danger/10 border border-danger/20 text-danger px-4 py-3 rounded mb-4 flex items-center">
                        <i class="fa fa-exclamation-circle mr-2"></i>
                        <span><?php echo $error; ?></span>
                    </div>
                <?php endif; ?>

                <!-- 教室座位表格 -->
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">ID</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">教室名称</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">座位号</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">座位状态</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">教室状态</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">备注</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-neutral uppercase tracking-wider">操作</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            <?php if (empty($seats)): ?>
                                <tr>
                                    <td colspan="7" class="px-6 py-10 text-center text-neutral">
                                        <div class="flex flex-col items-center">
                                            <i class="fa fa-th text-4xl mb-2"></i>
                                            <p>暂无座位数据</p>
                                            <?php if ($currentCampusId > 0 && !empty($classrooms) && empty($error)): ?>
                                                <p class="text-sm mt-2">可以使用"批量添加座位"功能快速创建座位</p>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($seats as $seat): ?>
                                    <tr class="hover:bg-gray-50 transition-base">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                            <?php echo isset($seat['id']) ? $seat['id'] : 'N/A'; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <?php echo isset($seat['classroomName']) ? htmlspecialchars($seat['classroomName']) : 'N/A'; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <?php echo isset($seat['seatNo']) ? $seat['seatNo'] : 'N/A'; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <?php if (isset($seat['availableOrNot'])): ?>
                                                <span class="status-tag <?php echo $seat['availableOrNot'] ? 'status-available' : 'status-unavailable'; ?>">
                                                    <?php echo $seat['availableOrNot'] ? '可用' : '不可用'; ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="status-tag bg-gray-100 text-gray-500">未知</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <?php if (isset($seat['classroomAvailable'])): ?>
                                                <span class="status-tag <?php echo $seat['classroomAvailable'] ? 'status-classroom' : 'status-unavailable'; ?>">
                                                    <?php echo $seat['classroomAvailable'] ? '正常' : '不可用'; ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="status-tag bg-gray-100 text-gray-500">未知</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-neutral">
                                            <?php echo isset($seat['remark']) ? htmlspecialchars($seat['remark']) : '-'; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <?php if (isset($seat['id'], $seat['classroomId'], $seat['seatNo'], $seat['availableOrNot'])): ?>
                                                <button class="edit-seat-btn text-primary hover:text-primary/80 mr-4 transition-base"
                                                        data-id="<?php echo $seat['id']; ?>"
                                                        data-classroomid="<?php echo $seat['classroomId']; ?>"
                                                        data-seatno="<?php echo $seat['seatNo']; ?>"
                                                        data-available="<?php echo $seat['availableOrNot']; ?>"
                                                        data-remark="<?php echo isset($seat['remark']) ? htmlspecialchars($seat['remark']) : ''; ?>">
                                                    <i class="fa fa-pencil"></i> 编辑
                                                </button>
                                                <button class="delete-seat-btn text-danger hover:text-danger/80 transition-base"
                                                        data-id="<?php echo $seat['id']; ?>"
                                                        data-classroomname="<?php echo isset($seat['classroomName']) ? htmlspecialchars($seat['classroomName']) : ''; ?>"
                                                        data-seatno="<?php echo $seat['seatNo']; ?>">
                                                    <i class="fa fa-trash"></i> 删除
                                                </button>
                                            <?php else: ?>
                                                <span class="text-gray-400">数据不完整</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
		<br>
		<br>
         <!-- 页脚 -->
		<footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
			<div class="container mx-auto px-4 text-center text-gray-500 text-sm">
			   <?php include '../public/copyright.php'; ?>
			</div>
		</footer>
    </div>

    <!-- 1. 添加/编辑单个座位弹窗 -->
    <div id="seatModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="modal-backdrop"></div>
        <div id="modalContent" class="bg-white rounded-lg shadow-xl modal-content transform transition-base scale-95 opacity-0">
            <div class="p-6">
                <div class="flex justify-between items-center mb-4">
                    <h3 id="modalTitle" class="text-lg font-semibold">添加单个座位</h3>
                    <button id="closeModal" class="text-neutral hover:text-gray-800 transition-base">
                        <i class="fa fa-times text-xl"></i>
                    </button>
                </div>

                <form id="seatForm">
                    <input type="hidden" id="seatId">
                    
                    <div class="mb-4">
                        <label for="classroomId" class="block text-sm font-medium text-gray-700 mb-1">
                            所属教室 <span class="text-danger">*</span>
                        </label>
                        <select id="classroomId" name="classroomId" 
                                class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                required>
                            <option value="">请选择教室</option>
                            <?php foreach ($classrooms as $classroom): ?>
                                <option value="<?php echo $classroom['id']; ?>"><?php echo htmlspecialchars($classroom['classroomName']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="mb-4">
                        <label for="seatNo" class="block text-sm font-medium text-gray-700 mb-1">
                            座位号 <span class="text-danger">*</span>
                        </label>
                        <input type="number" id="seatNo" name="seatNo" min="1" 
                               class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                               placeholder="请输入座位号" required>
                    </div>
                    
                    <div class="mb-4">
                        <label class="flex items-center">
                            <input type="checkbox" id="availableOrNot" name="availableOrNot" 
                                   class="w-4 h-4 text-primary border-gray-300 rounded focus:ring-primary"
                                   checked>
                            <span class="ml-2 text-sm text-gray-700">座位可用</span>
                        </label>
                    </div>
                    
                    <div class="mb-6">
                        <label for="seatRemark" class="block text-sm font-medium text-gray-700 mb-1">备注</label>
                        <textarea id="seatRemark" name="seatRemark" rows="3" 
                                  class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-primary/50 focus:border-primary"
                                  placeholder="请输入备注信息（可选）"></textarea>
                    </div>
                    
                    <div class="flex justify-end space-x-3">
                        <button type="button" id="cancelModal" class="btn btn-secondary">
                            取消
                        </button>
                        <button type="submit" class="btn btn-primary">
                            保存
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- 2. 批量添加座位弹窗 -->
    <div id="batchSeatModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="modal-backdrop"></div>
        <div id="batchModalContent" class="bg-white rounded-lg shadow-xl modal-content transform transition-base scale-95 opacity-0">
            <div class="p-6">
                <div class="flex justify-between items-center mb-4">
                    <h3 id="batchModalTitle" class="text-lg font-semibold">批量添加座位</h3>
                    <button id="closeBatchModal" class="text-neutral hover:text-gray-800 transition-base">
                        <i class="fa fa-times text-xl"></i>
                    </button>
                </div>

                <form id="batchSeatForm">
                    <div class="mb-4">
                        <label for="batchClassroomId" class="block text-sm font-medium text-gray-700 mb-1">
                            所属教室 <span class="text-danger">*</span>
                        </label>
                        <select id="batchClassroomId" name="batchClassroomId" 
                                class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-info/50 focus:border-info"
                                required>
                            <option value="">请选择教室</option>
                            <?php foreach ($classrooms as $classroom): ?>
                                <option value="<?php echo $classroom['id']; ?>"><?php echo htmlspecialchars($classroom['classroomName']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="text-xs text-neutral mt-1">提示：仅能为无座位的教室批量添加座位</p>
                    </div>
                    
                    <div class="mb-4">
                        <label for="totalSeats" class="block text-sm font-medium text-gray-700 mb-1">
                            总座位数 <span class="text-danger">*</span>
                        </label>
                        <input type="number" id="totalSeats" name="totalSeats" min="1" max="500" 
                               class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-info/50 focus:border-info"
                               placeholder="请输入总座位数（1-500）" required>
                    </div>
                    
                    <div class="mb-6">
                        <label class="flex items-center">
                            <input type="checkbox" id="batchAvailableOrNot" name="batchAvailableOrNot" 
                                   class="w-4 h-4 text-info border-gray-300 rounded focus:ring-info"
                                   checked>
                            <span class="ml-2 text-sm text-gray-700">所有座位默认可用</span>
                        </label>
                    </div>
                    
                    <div class="flex justify-end space-x-3">
                        <button type="button" id="cancelBatchModal" class="btn btn-secondary">
                            取消
                        </button>
                        <button type="submit" class="btn btn-info">
                            <i class="fa fa-check mr-1"></i> 确认批量添加
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- 3. 删除确认弹窗 -->
    <div id="deleteModal" class="fixed inset-0 z-9998 hidden items-center justify-center">
        <div class="modal-backdrop"></div>
        <div id="deleteModalContent" class="bg-white rounded-lg shadow-xl modal-content p-6 transform transition-base scale-95 opacity-0">
            <div class="text-center mb-4">
                <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-danger/10 text-danger mb-4">
                    <i class="fa fa-exclamation-triangle text-3xl"></i>
                </div>
                <h3 class="text-lg font-semibold mb-2">确认删除</h3>
                <p id="deleteMsg" class="text-neutral">您确定要删除该座位吗？</p>
            </div>
            
            <div class="flex justify-center space-x-3">
                <button id="cancelDelete" class="btn btn-secondary">
                    取消
                </button>
                <button id="confirmDelete" class="btn btn-danger">
                    确认删除
                </button>
            </div>
        </div>
    </div>

    <!-- 提示消息框 -->
    <div id="toast" class="fixed top-4 right-4 px-6 py-3 rounded-md shadow-lg transform transition-base translate-x-full opacity-0 z-50 flex items-center">
        <i id="toastIcon" class="mr-2 text-xl"></i>
        <span id="toastText"></span>
    </div>

    <script>
        // 缓存DOM元素
        const dom = {
            // 单个添加相关
            addBtn: document.getElementById('addSeatBtn'),
            seatModal: document.getElementById('seatModal'),
            modalContent: document.getElementById('modalContent'),
            closeModal: document.getElementById('closeModal'),
            cancelModal: document.getElementById('cancelModal'),
            seatForm: document.getElementById('seatForm'),
            modalTitle: document.getElementById('modalTitle'),
            seatId: document.getElementById('seatId'),
            classroomId: document.getElementById('classroomId'),
            seatNo: document.getElementById('seatNo'),
            availableOrNot: document.getElementById('availableOrNot'),
            seatRemark: document.getElementById('seatRemark'),
            
            // 批量添加相关
            batchAddBtn: document.getElementById('batchAddSeatBtn'),
            batchSeatModal: document.getElementById('batchSeatModal'),
            batchModalContent: document.getElementById('batchModalContent'),
            closeBatchModal: document.getElementById('closeBatchModal'),
            cancelBatchModal: document.getElementById('cancelBatchModal'),
            batchSeatForm: document.getElementById('batchSeatForm'),
            batchModalTitle: document.getElementById('batchModalTitle'),
            batchClassroomId: document.getElementById('batchClassroomId'),
            totalSeats: document.getElementById('totalSeats'),
            batchAvailableOrNot: document.getElementById('batchAvailableOrNot'),
            
            // 删除相关
            deleteModal: document.getElementById('deleteModal'),
            deleteModalContent: document.getElementById('deleteModalContent'),
            cancelDelete: document.getElementById('cancelDelete'),
            confirmDelete: document.getElementById('confirmDelete'),
            deleteMsg: document.getElementById('deleteMsg'),
            
            // 提示框
            toast: document.getElementById('toast'),
            toastIcon: document.getElementById('toastIcon'),
            toastText: document.getElementById('toastText')
        };
        
        let currentDeleteId = null;
        
        /**
         * 显示弹窗
         */
        function showModal(modal, content) {
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            document.body.classList.add('overflow-hidden');
            requestAnimationFrame(() => {
                content.classList.remove('scale-95', 'opacity-0');
                content.classList.add('scale-100', 'opacity-100');
            });
        }
        
        /**
         * 隐藏弹窗
         */
        function hideModal(modal, content) {
            content.classList.remove('scale-100', 'opacity-100');
            content.classList.add('scale-95', 'opacity-0');
            document.body.classList.remove('overflow-hidden');
            setTimeout(() => {
                modal.classList.add('hidden');
                modal.classList.remove('flex');
            }, 300);
        }
        
        // 显示提示框
        function showToast(message, isSuccess = true) {
            dom.toastText.textContent = message;
            dom.toastIcon.className = isSuccess 
                ? 'fa fa-check-circle mr-2 text-xl text-success' 
                : 'fa fa-times-circle mr-2 text-xl text-danger';
                
            dom.toast.className = `fixed top-4 right-4 px-6 py-3 rounded-md shadow-lg transform transition-base z-50 flex items-center ${
                isSuccess ? 'bg-success/10 text-success' : 'bg-danger/10 text-danger'
            }`;
            
            requestAnimationFrame(() => {
                dom.toast.classList.remove('translate-x-full', 'opacity-0');
            });
            
            setTimeout(() => {
                dom.toast.classList.add('translate-x-full', 'opacity-0');
            }, 3000);
        }
        
        // 1. 打开单个添加弹窗
        if (dom.addBtn) {
            dom.addBtn.addEventListener('click', () => {
                dom.modalTitle.textContent = '添加单个座位';
                dom.seatForm.reset();
                dom.seatId.value = '';
                dom.availableOrNot.checked = true; // 默认可用
                showModal(dom.seatModal, dom.modalContent);
            });
        }
        
        // 2. 关闭单个添加/编辑弹窗
        dom.closeModal.addEventListener('click', () => {
            hideModal(dom.seatModal, dom.modalContent);
        });
        dom.cancelModal.addEventListener('click', () => {
            hideModal(dom.seatModal, dom.modalContent);
        });
        
        // 3. 打开批量添加弹窗
        if (dom.batchAddBtn) {
            dom.batchAddBtn.addEventListener('click', () => {
                dom.batchModalTitle.textContent = '批量添加座位';
                dom.batchSeatForm.reset();
                dom.batchAvailableOrNot.checked = true; // 默认可用
                showModal(dom.batchSeatModal, dom.batchModalContent);
            });
        }
        
        // 4. 关闭批量添加弹窗
        dom.closeBatchModal.addEventListener('click', () => {
            hideModal(dom.batchSeatModal, dom.batchModalContent);
        });
        dom.cancelBatchModal.addEventListener('click', () => {
            hideModal(dom.batchSeatModal, dom.batchModalContent);
        });
        
        // 5. 打开编辑弹窗
        document.addEventListener('click', (e) => {
            if (e.target.closest('.edit-seat-btn')) {
                const btn = e.target.closest('.edit-seat-btn');
                dom.seatId.value = btn.getAttribute('data-id');
                dom.classroomId.value = btn.getAttribute('data-classroomid');
                dom.seatNo.value = btn.getAttribute('data-seatno');
                dom.availableOrNot.checked = btn.getAttribute('data-available') === '1';
                dom.seatRemark.value = btn.getAttribute('data-remark');
                dom.modalTitle.textContent = '编辑座位';
                showModal(dom.seatModal, dom.modalContent);
            }
        });
        
        // 6. 打开删除确认弹窗
        document.addEventListener('click', (e) => {
            if (e.target.closest('.delete-seat-btn')) {
                const btn = e.target.closest('.delete-seat-btn');
                currentDeleteId = btn.getAttribute('data-id');
                dom.deleteMsg.textContent = `您确定要删除${btn.getAttribute('data-classroomname')}的第${btn.getAttribute('data-seatno')}号座位吗？`;
                showModal(dom.deleteModal, dom.deleteModalContent);
            }
        });
        
        // 7. 关闭删除确认弹窗
        dom.cancelDelete.addEventListener('click', () => {
            hideModal(dom.deleteModal, dom.deleteModalContent);
            currentDeleteId = null;
        });
        
        // 8. 确认删除
        dom.confirmDelete.addEventListener('click', () => {
            if (currentDeleteId) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('id', currentDeleteId);
                
                fetch('admin10_classroom_seat.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    hideModal(dom.deleteModal, dom.deleteModalContent);
                    showToast(data.message, data.success);
                    
                    if (data.success) {
                        setTimeout(() => window.location.reload(), 1000);
                    }
                    currentDeleteId = null;
                })
                .catch(error => {
                    console.error('删除失败:', error);
                    showToast('删除失败，请重试', false);
                    currentDeleteId = null;
                });
            }
        });
        
        // 9. 单个添加/编辑表单提交
        dom.seatForm.addEventListener('submit', (e) => {
            e.preventDefault();
            
            const id = dom.seatId.value;
            const classroomId = dom.classroomId.value;
            const seatNo = dom.seatNo.value;
            const available = dom.availableOrNot.checked ? 1 : 0;
            const remark = dom.seatRemark.value.trim();
            
            // 验证
            if (!classroomId) {
                showToast('请选择所属教室', false);
                return;
            }
            
            if (!seatNo || seatNo <= 0) {
                showToast('请输入有效的座位号', false);
                return;
            }
            
            const formData = new FormData();
            formData.append('action', id ? 'update' : 'add');
            formData.append('classroomId', classroomId);
            formData.append('seatNo', seatNo);
            formData.append('availableOrNot', available);
            formData.append('remark', remark);
            
            if (id) formData.append('id', id);
            
            fetch('admin10_classroom_seat.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    hideModal(dom.seatModal, dom.modalContent);
                    showToast(data.message);
                    setTimeout(() => window.location.reload(), 1000);
                } else {
                    showToast(data.message, false);
                }
            })
            .catch(error => {
                console.error('操作失败:', error);
                showToast('操作失败，请重试', false);
            });
        });
        
        // 10. 批量添加表单提交
        dom.batchSeatForm.addEventListener('submit', (e) => {
            e.preventDefault();
            
            const classroomId = dom.batchClassroomId.value;
            const totalSeats = dom.totalSeats.value;
            const available = dom.batchAvailableOrNot.checked ? 1 : 0;
            
            // 验证
            if (!classroomId) {
                showToast('请选择所属教室', false);
                return;
            }
            
            if (!totalSeats || totalSeats <= 0 || totalSeats > 500) {
                showToast('请输入1-500之间的有效座位数', false);
                return;
            }
            
            // 二次确认
            if (!confirm(`确定要为选中的教室批量添加${totalSeats}个座位吗？`)) {
                return;
            }
            
            const formData = new FormData();
            formData.append('action', 'batchAdd');
            formData.append('classroomId', classroomId);
            formData.append('totalSeats', totalSeats);
            formData.append('availableOrNot', available);
            
            fetch('admin10_classroom_seat.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    hideModal(dom.batchSeatModal, dom.batchModalContent);
                    showToast(data.message);
                    setTimeout(() => window.location.reload(), 1500);
                } else {
                    showToast(data.message, false);
                }
            })
            .catch(error => {
                console.error('批量添加失败:', error);
                showToast('批量添加失败，请重试', false);
            });
        });
        
        // 11. ESC键关闭弹窗
        document.addEventListener('keydown', (e) => {
            if (e.keyCode === 27) {
                if (!dom.seatModal.classList.contains('hidden')) {
                    hideModal(dom.seatModal, dom.modalContent);
                }
                else if (!dom.batchSeatModal.classList.contains('hidden')) {
                    hideModal(dom.batchSeatModal, dom.batchModalContent);
                }
                else if (!dom.deleteModal.classList.contains('hidden')) {
                    hideModal(dom.deleteModal, dom.deleteModalContent);
                    currentDeleteId = null;
                }
            }
        });
    </script>
</body>
</html>
    