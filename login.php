<?php
session_start();

// 已登录用户直接跳转对应控制台
if (isset($_SESSION['admin_info'])) {
    $adminType = $_SESSION['admin_info']['adminType'];
    $dashboardMap = [
        0 => 'admin0/admin0_dashboard.php',
        1 => 'admin1/admin1_dashboard.php',
        2 => 'admin2/admin2_dashboard.php',
        10 => 'admin10/admin10_dashboard.php',
        11 => 'admin11/admin11_dashboard.php',
		12 => 'admin12/admin12_dashboard.php',
    ];
    $dashboardUrl = $dashboardMap[$adminType] ?? 'logout.php';
    header("Location: " . $dashboardUrl);
    exit();
}

$error = '';

// 处理登录提交
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $loginName = trim($_POST['loginName'] ?? '');
    $loginPassword = trim($_POST['loginPassword'] ?? '');
    
    // 基础验证
    if (empty($loginName) || empty($loginPassword)) {
        $error = '请输入登录名和密码';
    } else {
        include 'db_connection.php'; // 数据库连接
        
        // 安全处理登录名
        $loginName = $conn->real_escape_string($loginName);
        $sql = "SELECT * FROM admin_info WHERE loginName = '$loginName' AND isHide = FALSE";
        $result = $conn->query($sql);
        
        // 登录日志基础信息
        $adminId = 0;
        $loginIp = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '未知设备';
        $loginStatus = 0; // 0-失败，1-成功
        $remark = '';
        
        // 验证用户存在性
        if ($result->num_rows === 1) {
            $admin = $result->fetch_assoc();
            
            // 验证密码
            if ($admin['loginPassword'] === $loginPassword) {
                // 登录成功处理
                $adminId = $admin['id'];
                $loginStatus = 1;
                $remark = "登录成功（" . getAdminTypeName($admin['adminType']) . "）";
                
                // 存储管理员信息到Session
                $_SESSION['admin_info'] = $admin;
                
                // 设置跳转地址
                $dashboardMap = [
                    0 => 'admin0/admin0_dashboard.php',
                    1 => 'admin1/admin1_dashboard.php',
                    2 => 'admin2/admin2_dashboard.php',
                    10 => 'admin10/admin10_dashboard.php',
                    11 => 'admin11/admin11_dashboard.php',
					12 => 'admin12/admin12_dashboard.php',
                ];
                $dashboardUrl = $dashboardMap[$admin['adminType']] ?? 'logout.php';
            } else {
                // 密码错误
                $adminId = $admin['id'];
                $remark = "登录失败：密码错误";
                $error = '密码错误';
            }
        } else {
            // 用户不存在
            $remark = "登录失败：用户名不存在（$loginName）";
            $error = '用户名不存在或已被禁用';
        }
        
        // 记录登录日志
        $logSql = "INSERT INTO admin_login_log 
                   (admin_id, login_ip, login_status, user_agent, remark) 
                   VALUES (?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($logSql);
        $stmt->bind_param("issss", $adminId, $loginIp, $loginStatus, $userAgent, $remark);
        $stmt->execute();
        $stmt->close();
        
        // 获取并存储最后一次登录时间（仅登录成功时）
        if ($loginStatus === 1) {
            $lastLoginTime = "首次登录";
            
            // 查询除本次外的最近一次成功登录
            $lastLoginSql = "SELECT login_time 
                             FROM admin_login_log 
                             WHERE admin_id = ? AND login_status = 1 
                             ORDER BY login_time DESC 
                             LIMIT 1, 1"; // 跳过本次登录记录
            
            $lastStmt = $conn->prepare($lastLoginSql);
            $lastStmt->bind_param("i", $adminId);
            $lastStmt->execute();
            $lastResult = $lastStmt->get_result();
            
            if ($lastResult && $lastRow = $lastResult->fetch_assoc()) {
                $lastLoginTime = date("Y-m-d H:i:s", strtotime($lastRow['login_time']));
            }
            
            // 存储到Session
            $_SESSION['last_login'] = $lastLoginTime;
            $lastStmt->close();
        }
        
        // 关闭数据库连接
        $conn->close();
        
        // 登录成功跳转
        if ($loginStatus === 1) {
            header("Location: " . $dashboardUrl);
            exit();
        }
    }
}

/**
 * 获取管理员类型名称
 * @param int $typeId 类型ID
 * @return string 类型名称
 */
function getAdminTypeName($typeId) {
    $typeMap = [
        0 => '超级管理员',
        1 => '1级管理员',
        2 => '校区负责人',
        10 => '伴学师',
        11 => '咨询师'
    ];
    return $typeMap[$typeId] ?? "未知类型（ID：$typeId）";
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>管理员登录 - 校区管理系统</title>
    <script src="https://cdn.tailwindcss.com"></script>
    
    <!-- 自定义Tailwind配置 -->
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#165DFF',
                        danger: '#FF4D4F',
                    },
                }
            }
        }
    </script>
    
    <style type="text/tailwindcss">
        @layer utilities {
            .login-card {
                @apply bg-white rounded-2xl shadow w-full max-w-md transition-all duration-300;
            }
            .input-field {
                @apply w-full px-4 py-3 rounded-lg border border-gray-300 focus:border-primary focus:ring-2 focus:ring-primary/20 outline-none transition-all;
            }
            .btn-primary {
                @apply w-full bg-primary text-white font-medium py-3 px-4 rounded-lg hover:bg-primary/90 active:bg-primary/80 shadow hover:shadow-md transition-all;
            }
        }
    </style>
</head>
<body class="bg-gray-50 min-h-screen flex items-center justify-center p-4">
    <div class="login-card">
        <!-- 登录卡片头部 -->
        <div class="bg-primary p-6 text-center">
            <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-white/20 mb-4">
                <svg class="w-8 h-8 text-white" fill="currentColor" viewBox="0 0 24 24">
                    <path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm-1 6h2v2h-2V7zm0 4h2v6h-2v-6z"/>
                </svg>
            </div>
            <h2 class="text-white text-2xl font-bold">校区管理系统</h2>
            <p class="text-white/80 mt-1">管理员登录</p>
        </div>
        
        <!-- 登录表单 -->
        <div class="p-6">
            <?php if (!empty($error)): ?>
                <div class="bg-danger/10 border border-danger/20 text-danger text-sm rounded-lg p-3 mb-4 flex items-start">
                    <svg class="w-5 h-5 mt-0.5 mr-2 text-danger" fill="currentColor" viewBox="0 0 24 24">
                        <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/>
                    </svg>
                    <span><?php echo htmlspecialchars($error); ?></span>
                </div>
            <?php endif; ?>
            
            <form method="post" id="loginForm">
                <div class="mb-4">
                    <label for="loginName" class="block text-sm font-medium text-gray-700 mb-1">登录名	</label>
					
                    <div class="relative">
                        
						<div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                            
                        </div>
                        <input type="text" id="loginName" name="loginName" 
                               class="input-field pl-10" 
                               placeholder="请输入登录名或手机号"
                               value="<?php echo htmlspecialchars($_POST['loginName'] ?? ''); ?>"
                               required>
                    </div>
                </div>
                
                <div class="mb-6">
                    <div class="flex items-center justify-between mb-1">
                        <label for="loginPassword" class="block text-sm font-medium text-gray-700">密码</label>
                        <a href="#" class="text-sm text-primary hover:text-primary/80">忘记密码?</a>
                    </div>
                    <div class="relative">
                        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none"></div>
                        <input type="password" id="loginPassword" name="loginPassword" 
                               class="input-field pl-10" 
                               placeholder="请输入密码"
                               required>
                        <button type="button" id="togglePassword" class="absolute inset-y-0 right-0 pr-3 flex items-center text-gray-400 hover:text-gray-600">
                            <svg id="togglePasswordIcon" class="w-5 h-5" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M12 17c4.41 0 8-3.59 8-8s-3.59-8-8-8-8 3.59-8 8 3.59 8 8 8zm0-14c3.31 0 6 2.69 6 6s-2.69 6-6 6-6-2.69-6-6 2.69-6 6-6zm-1 7h2v2h-2zm0-4h2v2h-2zm0-4h2v2h-2z"/>
                            </svg>
                        </button>
                    </div>
                    <p class="text-xs text-gray-500 mt-1">默认密码为123456</p>
                </div>
                
                <button type="submit" class="btn-primary flex items-center justify-center">
                    <span>登录</span>
                    <svg class="w-5 h-5 ml-2" fill="currentColor" viewBox="0 0 24 24">
                        <path d="M12 2l-8 9h6v12h4v-12h6z"/>
                    </svg>
                </button>
            </form>
        </div>
        
        <!-- 底部信息 -->
        <div class="bg-gray-50 px-6 py-4 text-center border-t border-gray-100">
            <p class="text-xs text-gray-500">© 2023 校区管理系统 - 敦成书院(dcsy)</p>
        </div>
    </div>

    <script>
        // 密码显示/隐藏切换
        const togglePassword = document.getElementById('togglePassword');
        const passwordInput = document.getElementById('loginPassword');
        const togglePasswordIcon = document.getElementById('togglePasswordIcon');
        
        togglePassword.addEventListener('click', () => {
            const type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
            passwordInput.setAttribute('type', type);
            
            // 切换图标
            togglePasswordIcon.innerHTML = type === 'password' 
                ? '<path d="M12 17c4.41 0 8-3.59 8-8s-3.59-8-8-8-8 3.59-8 8 3.59 8 8 8zm0-14c3.31 0 6 2.69 6 6s-2.69 6-6 6-6-2.69-6-6 2.69-6 6-6zm-1 7h2v2h-2zm0-4h2v2h-2zm0-4h2v2h-2z"/>'
                : '<path d="M12 15c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0-6c1.1 0 2 .9 2 2s-.9 2-2 2-2-.9-2-2 .9-2 2-2zm0-7c-1.1 0-2 .9-2 2v9c0 1.1.9 2 2 2h6c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2h-6zm2 9H8V4h6v10z"/>';
        });
        
        // 表单提交验证
        const loginForm = document.getElementById('loginForm');
        loginForm.addEventListener('submit', (e) => {
            const loginName = document.getElementById('loginName').value.trim();
            const loginPassword = document.getElementById('loginPassword').value.trim();
            
            if (!loginName || !loginPassword) {
                e.preventDefault();
                alert('请输入登录名和密码');
            }
        });
    </script>
</body>
</html>
