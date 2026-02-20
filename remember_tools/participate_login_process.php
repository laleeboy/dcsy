<?php
/*学员登录控制流程*/
session_start();
header("Content-Type: text/html; charset=UTF-8");

// 引入数据库连接
include '../db_connection.php';

// 初始化错误信息
$error = '';

// 处理登录请求
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $loginName = trim($_POST['loginName'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $rememberMe = isset($_POST['rememberMe']) && $_POST['rememberMe'] == 1;

    // 基础验证
    if (empty($loginName)) {
        $error = "请输入登录名";
    } elseif (empty($password)) {
        $error = "请输入密码";
    } else {
        // 查询学员信息
        $sql = "SELECT id, nickName, password, campusId, isEnable FROM participate_info WHERE loginName = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("s", $loginName);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows == 1) {
            $participate = $result->fetch_assoc();
            
            // 检查账号状态
            if ($participate['isEnable'] != 1) {
                $error = "账号已被禁用，请联系管理员";
            } elseif (!password_verify($password, $participate['password'])) {
                // 验证密码（假设密码已用password_hash加密存储）
                $error = "密码错误，请重新输入";
            } else {
                // 登录成功，设置Session
                $_SESSION['participate_info'] = [
                    'id' => $participate['id'],
                    'loginName' => $loginName,
                    'nickName' => $participate['nickName'],
                    'campusId' => $participate['campusId']
                ];

                // 记住密码：设置Cookie（7天有效期）
                if ($rememberMe) {
                    $cookieExpire = time() + 7 * 24 * 60 * 60;
                    setcookie('participate_loginName', $loginName, $cookieExpire, '/');
                    // 不建议存储明文密码，可存储加密后的标识或使用token
                } else {
                    // 清除记住密码Cookie
                    setcookie('participate_loginName', '', time() - 3600, '/');
                }

                // 跳转至学员控制台
                header("Location: participate_dashboard.php");
                exit();
            }
        } else {
            $error = "登录名不存在，请检查";
        }
        
        $stmt->close();
    }
}

// 关闭数据库连接
$conn->close();

// 有错误则跳转回登录页并携带错误信息
if ($error) {
    header("Location: index.php?login_error=" . urlencode($error));
    exit();
}
?>